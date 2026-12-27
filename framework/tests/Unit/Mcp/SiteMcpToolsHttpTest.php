<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\SentSignalOutcome;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsMcpCall;
use Hilos\Core\Analytics\AnalyticsMcpOutcome;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Hilos;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\DTO\McpOperationRequestSignalData;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationKey;
use Hilos\Mcp\McpOutcome;
use Hilos\Mcp\Protocol\McpMetaKey;
use Hilos\Mcp\Protocol\McpProtocolVersion;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Site\SiteMcpHttp;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureHilos;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureQuoteAgent;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureRequest;
use Hilos\Tests\Fixtures\Mcp\SiteMcpHttpFixtureAgent;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/** Tool messages at the production Site entry, with controllable delivery and analytics receivers. */
final class SiteMcpToolsHttpTest extends TestCase
{
    private const string FIRST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string SECOND = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private SiteMcpHttpFixtureAgent $agent;
    private ?SignalRouter $previousRouter;
    private ?AnalyticsCollector $previousCollector;
    /** @var class-string<Hilos> */
    private string $previousApp;
    private string $logDirectory;
    /** @var list<AnalyticsMcpCall> */
    private array $facts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApp = Hilos::appClass();
        $this->previousRouter = Hilos::$sr;
        $this->previousCollector = Hilos::$ac;
        SiteMcpToolsHttpHilos::initBrowser(new McpRightsBrowser([]));
        Hilos::$sr = new SignalRouter();
        Hilos::$ac = new AnalyticsCollector(function (AnalyticsMcpCall $call): void {
            $this->facts[] = $call;
        });
        $this->logDirectory = sys_get_temp_dir() . '/hilos-mcp-tools-' . bin2hex(random_bytes(8));
        mkdir($this->logDirectory);
        Logger::setLogFile($this->logDirectory . '/worker.log');
        $this->agent = new SiteMcpHttpFixtureAgent();
        $this->agent->resetSentSignals(1);
    }

    protected function tearDown(): void
    {
        Logger::resetLogFile();
        foreach (glob($this->logDirectory . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->logDirectory);
        Hilos::resetBrowser();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
        Hilos::$sr = $this->previousRouter;
        Hilos::$ac = $this->previousCollector;
        parent::tearDown();
    }

    #[DataProviderExternal(SiteMcpToolsTest::class, 'revisions')]
    public function testTheCursorAndOuterCallShapeAreCheckedBeforeObservation(string $version, int|string $id): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, SiteMcpToolsInvalidHilos::class);
        $quote = McpDeliveryFixtureHilos::QUOTE;
        foreach ([
            self::message($version, $id, McpRpcMethod::TOOLS_LIST, ['cursor' => null]),
            self::message($version, $id, McpRpcMethod::TOOLS_CALL, ['name' => $quote, 'arguments' => []]),
            self::message($version, $id, McpRpcMethod::TOOLS_CALL, ['name' => $quote, 'arguments' => null]),
        ] as $message) {
            $this->ask($message);
            self::assertSame(-32602, $this->reply(400, $id)->error->code);
        }
        $this->ask(self::message($version, $id, McpRpcMethod::TOOLS_LIST, []));
        self::assertSame(['code' => -32603, 'message' => 'The tool list could not be built.'], (array)$this->reply(500, $id)->error);
        self::assertSame([], $this->facts);

        $this->ask(self::message($version, $id, McpRpcMethod::TOOLS_CALL, ['name' => $quote]));
        self::assertSame('not_delivered', $this->reply(500, $id)->error->data->status);
        $this->assertFact(AnalyticsMcpOutcome::ERROR);
    }

    #[DataProviderExternal(SiteMcpToolsTest::class, 'revisions')]
    public function testTheExternalNameAndRunnerTargetHaveDifferentRefusals(string $version, int|string $id): void
    {
        foreach (['fixture_qoute', SiteMcpToolsHttpHilos::AUDIT] as $name) {
            $this->ask(self::message($version, $id, McpRpcMethod::TOOLS_CALL, ['name' => $name]));
            self::assertSame(-32602, $this->reply(400, $id)->error->code);
            $this->assertFact(AnalyticsMcpOutcome::NOT_FOUND);

            $this->call($version, $id, 'run_read', (object)['operation' => $name]);
            $this->assertResult($version, $id, '{"outcome":"not_found","errors":["The requested operation or object was not found."]}', true);
            $this->assertFact(AnalyticsMcpOutcome::NOT_FOUND);
        }

        $this->call($version, $id, 'run_read', (object)['operation' => 'find_operation']);
        $this->assertResult($version, $id, '{"outcome":"wrong_level","errors":["The operation cannot be called this way."]}', true);
        $this->assertFact(AnalyticsMcpOutcome::WRONG_LEVEL);
    }

    #[DataProviderExternal(SiteMcpToolsTest::class, 'revisions')]
    public function testPrematureRunnerRefusalsAreAttributedOnlyToKnownSiteTargets(string $version, int|string $id): void
    {
        $quote = McpDeliveryFixtureHilos::QUOTE;
        foreach ([$quote, 'fixture_qoute', SiteMcpToolsHttpHilos::AUDIT, 'find_operation', 'run_read', 7, null] as $target) {
            $arguments = (object)($target === null ? ['params' => []] : ['operation' => $target, 'params' => []]);
            $this->call($version, $id, 'run_read', $arguments);
            $reply = $this->reply(200, $id);
            self::assertSame('invalid_parameters', $reply->result->structuredContent->outcome);
            self::assertContains('Parameter "params" must be of type object.', $reply->result->structuredContent->errors);
            $this->assertFact(
                AnalyticsMcpOutcome::INVALID_PARAMETERS,
                $target === $quote ? $quote : null,
                $target === $quote ? McpLevel::READ : null,
            );
        }
        $this->call($version, $id, 'run_change', (object)['operation' => $quote, 'params' => null]);
        $this->assertResult($version, $id, '{"outcome":"invalid_parameters","errors":["Parameter \\"params\\" must be of type object."]}', true);
        $this->assertFact(AnalyticsMcpOutcome::INVALID_PARAMETERS, $quote, McpLevel::READ);

        $this->call($version, $id, 'find_operation', new stdClass());
        $this->assertResult($version, $id, '{"outcome":"invalid_parameters","errors":["Parameter \\"query\\" is required."]}', true);
        $this->assertFact(AnalyticsMcpOutcome::INVALID_PARAMETERS, 'find_operation', McpLevel::READ);
    }

    #[DataProviderExternal(SiteMcpToolsTest::class, 'revisions')]
    public function testRunnerChecksTargetLevelBeforeItsNumberedParameterName(string $version, int|string $id): void
    {
        $quote = McpDeliveryFixtureHilos::QUOTE;
        $arguments = (object)['operation' => $quote, 'params' => (object)['0' => 'first']];
        $this->call($version, $id, 'run_change', $arguments);
        $this->assertResult($version, $id, '{"outcome":"wrong_level","errors":["The operation cannot be called this way."]}', true);
        $this->assertFact(AnalyticsMcpOutcome::WRONG_LEVEL, $quote, McpLevel::READ);

        $this->call($version, $id, 'run_read', $arguments);
        $this->assertResult(
            $version,
            $id,
            '{"outcome":"invalid_parameters","errors":["Arguments must be an object with named values, not a list."]}',
            true,
        );
        $this->assertFact(AnalyticsMcpOutcome::INVALID_PARAMETERS, $quote, McpLevel::READ);
    }

    #[DataProviderExternal(SiteMcpToolsTest::class, 'revisions')]
    public function testGuestAccessIsCheckedOnTheTargetBeforeItsLevelAndParameters(string $version, int|string $id): void
    {
        $change = SiteMcpToolsHttpHilos::GUEST_CHANGE;
        foreach ([
            [$change, new stdClass()],
            ['run_change', (object)['operation' => $change]],
            ['run_read', (object)['operation' => $change]],
            [McpDeliveryFixtureHilos::NOTE_CHANGE, new stdClass()],
        ] as [$name, $arguments]) {
            $this->call($version, $id, $name, $arguments);
            $this->assertResult($version, $id, '{"outcome":"sign_in_required","errors":["Sign in to call this operation."]}', true);
            $this->assertFact(AnalyticsMcpOutcome::SIGN_IN_REQUIRED, $arguments->operation ?? $name, McpLevel::CHANGE);
        }

        $person = McpCaller::person(McpAddress::SITE, 7);
        $this->call($version, $id, 'run_read', (object)['operation' => $change], $person);
        $this->assertResult($version, $id, '{"outcome":"wrong_level","errors":["The operation cannot be called this way."]}', true);
        $this->assertFact(AnalyticsMcpOutcome::WRONG_LEVEL, $change, McpLevel::CHANGE, $person->userId);

        $this->call($version, $id, McpDeliveryFixtureHilos::NOTE_CHANGE, new stdClass(), $person);
        $this->assertResult($version, $id, '{"outcome":"wrong_level","errors":["The operation cannot be called this way."]}', true);
        $this->assertFact(AnalyticsMcpOutcome::WRONG_LEVEL, McpDeliveryFixtureHilos::NOTE_CHANGE, McpLevel::CHANGE, $person->userId);
    }

    #[DataProviderExternal(SiteMcpToolsTest::class, 'revisions')]
    public function testSearchUsesThisCallsRightsAndRecordsItsOwnRead(string $version, int|string $id): void
    {
        $arguments = (object)['query' => 'note'];
        $this->call($version, $id, 'find_operation', $arguments);
        $this->assertResult($version, $id, '{"operations":[]}', false);
        $this->assertFact(AnalyticsMcpOutcome::OK, 'find_operation', McpLevel::READ);

        $person = McpCaller::person(McpAddress::SITE, 7);
        $this->call($version, $id, 'find_operation', $arguments, $person);
        $reply = $this->reply(200, $id);
        self::assertFalse($reply->result->isError);
        self::assertSame(
            [McpDeliveryFixtureHilos::NOTE_CHANGE, SiteMcpToolsHttpHilos::GUEST_CHANGE],
            array_column($reply->result->structuredContent->operations, 'name'),
        );
        $this->assertFact(AnalyticsMcpOutcome::OK, 'find_operation', McpLevel::READ, $person->userId);
    }

    #[DataProviderExternal(SiteMcpToolsTest::class, 'revisions')]
    public function testTargetAdmissionUsesTheOriginalJsonObjectAndKeepsLocalParameterErrors(string $version, int|string $id): void
    {
        $quote = McpDeliveryFixtureHilos::QUOTE;
        $this->call($version, $id, 'run_read', (object)[
            'operation' => $quote,
            'params' => (object)['amount' => 2.0, 'copies' => 2.0, 'options' => [], 'extra' => false],
        ]);
        $this->assertResult(
            $version,
            $id,
            '{"outcome":"invalid_parameters","errors":["Parameter \\"copies\\" must be of type integer.",'
                . '"Parameter \\"options\\" must be of type object.","Parameter \\"extra\\" is not declared."]}',
            true,
        );
        $this->assertFact(AnalyticsMcpOutcome::INVALID_PARAMETERS, $quote, McpLevel::READ);

        foreach ([
            ['name' => $quote],
            ['name' => $quote, 'arguments' => new stdClass()],
            ['name' => 'run_read', 'arguments' => (object)['operation' => $quote]],
        ] as $params) {
            $this->ask(self::message($version, $id, McpRpcMethod::TOOLS_CALL, $params));
            $this->assertResult($version, $id, '{"outcome":"invalid_parameters","errors":["Parameter \\"amount\\" is required."]}', true);
            $this->assertFact(AnalyticsMcpOutcome::INVALID_PARAMETERS, $quote, McpLevel::READ);
        }
        $this->call($version, $id, $quote, (object)['0' => 'first']);
        $this->assertResult(
            $version,
            $id,
            '{"outcome":"invalid_parameters","errors":["Arguments must be an object with named values, not a list."]}',
            true,
        );
        $this->assertFact(AnalyticsMcpOutcome::INVALID_PARAMETERS, $quote, McpLevel::READ);
    }

    public function testReversedRepliesKeepBothRevisionsAndEndOnce(): void
    {
        $modern = McpProtocolVersion::REVISION_2026_07_28;
        $legacy = McpProtocolVersion::REVISION_2025_11_25;
        $quote = McpDeliveryFixtureHilos::QUOTE;
        $first = self::message($modern, 0, McpRpcMethod::TOOLS_CALL, ['name' => $quote, 'arguments' => (object)['amount' => 2.0]]);
        $this->ask($first);
        $this->assertSend(new McpOperationRequestSignalData(self::FIRST, $quote, McpAddress::SITE, null, null, '{"amount":2.0}'));

        $this->agent->nowMs += 15;
        $second = self::message($legacy, '0', McpRpcMethod::TOOLS_CALL, [
            'name' => 'run_read',
            'arguments' => (object)['operation' => $quote, 'params' => (object)['amount' => 3, 'options' => new stdClass()]],
        ]);
        $this->ask($second, self::SECOND, 'node-2');
        $this->assertSend(new McpOperationRequestSignalData(
            self::SECOND,
            $quote,
            McpAddress::SITE,
            null,
            McpLevel::READ,
            '{"amount":3,"options":[]}',
        ));

        $this->ask($first);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame([], $this->facts);

        $this->agent->nowMs += 10;
        $later = McpOperationReplySignalData::ok(self::SECOND, $quote, '{"parts":[{},[],0,false,2.0,null]}');
        $this->receive($later);
        $this->assertResult($legacy, '0', '{"value":{"parts":[{},[],0,false,2.0,null]}}', false, self::SECOND, 'node-2');
        $this->assertFact(AnalyticsMcpOutcome::OK, $quote, McpLevel::READ, durationMs: 10);

        $earlier = McpOperationReplySignalData::refused(self::FIRST, $quote, new McpCallRefusedException(
            McpOutcome::NOT_FOUND,
            ['Quote 17 was not found.'],
        ));
        $this->receive($earlier);
        $this->assertResult($modern, 0, '{"outcome":"not_found","errors":["The requested operation or object was not found."]}', true);
        $this->assertFact(AnalyticsMcpOutcome::NOT_FOUND, $quote, McpLevel::READ, durationMs: 25);
        $this->receive($earlier);
        $this->receive($later);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame([], $this->facts);
    }

    #[DataProviderExternal(SiteMcpToolsTest::class, 'revisions')]
    public function testDeliveryAndPackingFailuresAnswerOnceWithTheirTechnicalStatus(string $version, int|string $id): void
    {
        $quote = McpDeliveryFixtureHilos::QUOTE;
        $request = self::message($version, $id, McpRpcMethod::TOOLS_CALL, ['name' => $quote, 'arguments' => (object)['amount' => 2]]);
        $this->ask($request, self::FIRST, 'node-1');
        $sendId = $this->assertSend(new McpOperationRequestSignalData(self::FIRST, $quote, McpAddress::SITE, null, null, '{"amount":2}'));
        $this->agent->handleSentSignalOutcome(new SentSignalOutcome(
            $sendId,
            HilosSignalConstants::HILOS_MCP_OPERATION,
            null,
            DeliveryOutcome::NotDelivered,
        ));
        self::assertSame(
            ['code' => -32603, 'message' => 'The operation did not start.', 'data' => ['status' => 'not_delivered']],
            self::errorFields($this->reply(500, $id, self::FIRST, 'node-1')),
        );
        $this->assertFact(AnalyticsMcpOutcome::ERROR, $quote, McpLevel::READ);

        $this->ask($request, self::SECOND, 'node-2');
        $this->assertSend(new McpOperationRequestSignalData(self::SECOND, $quote, McpAddress::SITE, null, null, '{"amount":2}'));
        $broken = McpOperationReplySignalData::ok(self::SECOND, $quote, '{');
        $this->receive($broken);
        self::assertSame(
            [
                'code' => -32603,
                'message' => 'The operation outcome is unknown. Repeating the call may repeat its effects.',
                'data' => ['status' => 'unknown'],
            ],
            self::errorFields($this->reply(500, $id, self::SECOND, 'node-2')),
        );
        $this->assertFact(AnalyticsMcpOutcome::ERROR, $quote, McpLevel::READ);
        $this->receive($broken);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame([], $this->facts);
    }

    /** @param array<string, mixed> $params Parameters of this request */
    private static function message(string $version, int|string $id, string $method, array $params): SiteMcpFixtureRequest
    {
        $client = [McpMetaKey::CLIENT_INFO => ['name' => 'Fixture', 'version' => '1.0']];

        return $version === McpProtocolVersion::REVISION_2026_07_28
            ? SiteMcpFixtureRequest::modern($method, $params + ['_meta' => SiteMcpFixtureRequest::meta() + $client], $id)
            : SiteMcpFixtureRequest::negotiated($method, $params + ['_meta' => $client], $id);
    }

    private function call(string $version, int|string $id, string $name, stdClass $arguments, ?McpCaller $caller = null): void
    {
        $this->ask(self::message($version, $id, McpRpcMethod::TOOLS_CALL, ['name' => $name, 'arguments' => $arguments]), caller: $caller);
    }

    private function ask(
        SiteMcpFixtureRequest $message,
        string $correlationId = self::FIRST,
        ?string $node = null,
        ?McpCaller $caller = null,
    ): void {
        $http = $message->parked($correlationId, $node);
        if ($caller !== null) {
            $this->agent->answerFor($http, $caller);
        } else {
            $this->agent->onSignalHttpRequest($http, SignalSource::DAEMON, HttpConstants::METHOD_POST . ' ' . SiteMcpHttp::PATH);
        }
    }

    private function receive(McpOperationReplySignalData $reply): void
    {
        $this->agent->onSignalAgent(
            new AgentSignalData($reply),
            'agent/' . McpDeliveryFixtureQuoteAgent::AGENT_TYPE,
            HilosSignalConstants::HILOS_SITE_MCP_REPLY,
        );
    }

    private function assertSend(McpOperationRequestSignalData $expected): int
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertSame(SignalTypeConstants::AGENT_SIGNAL, $signal?->signalType->getType());
        self::assertSame(HilosSignalConstants::HILOS_MCP_OPERATION, $signal->signalName->getName());
        self::assertEquals($expected, $signal->data->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame([], $this->facts);

        return $signal->localSend->sendId;
    }

    private function reply(int $status, int|string $id, string $correlationId = self::FIRST, ?string $node = null): stdClass
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertSame(SignalTypeConstants::HTTP_REPLY, $signal?->signalType->getType());
        self::assertInstanceOf(HttpReplyDTO::class, $signal->data);
        self::assertSame($correlationId, $signal->data->correlationId);
        self::assertSame($node, $signal->data->originNodeId);
        self::assertSame($status, $signal->data->status);
        self::assertSame(['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], $signal->data->headers);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        $rpc = json_decode($signal->data->body, flags: JSON_THROW_ON_ERROR);
        self::assertSame('2.0', $rpc->jsonrpc);
        self::assertSame($id, $rpc->id);

        return $rpc;
    }

    private function assertResult(
        string $version,
        int|string $id,
        string $content,
        bool $isError,
        string $correlationId = self::FIRST,
        ?string $node = null,
    ): void {
        $reply = $this->reply(200, $id, $correlationId, $node);
        self::assertSame(['jsonrpc', 'id', 'result'], array_keys((array)$reply));
        $result = $reply->result;
        self::assertSame($content, json_encode($result->structuredContent, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        self::assertSame(
            [['type' => 'text', 'text' => $content]],
            array_map(static fn (stdClass $block): array => (array)$block, $result->content),
        );
        self::assertSame($isError, $result->isError);
        $keys = ['content', 'structuredContent', 'isError'];
        if ($version === McpProtocolVersion::REVISION_2026_07_28) {
            $keys[] = 'resultType';
            self::assertSame('complete', $result->resultType);
        }
        self::assertSame($keys, array_keys((array)$result));
    }

    /** @return array{code: int, message: string, data: array{status: string}} Error fields without object identity */
    private static function errorFields(stdClass $reply): array
    {
        self::assertSame(['jsonrpc', 'id', 'error'], array_keys((array)$reply));

        return [...(array)$reply->error, 'data' => (array)$reply->error->data];
    }

    private function assertFact(
        AnalyticsMcpOutcome $outcome,
        ?string $operation = null,
        ?McpLevel $level = null,
        ?int $userId = null,
        int $durationMs = 0,
    ): void {
        self::assertEquals(
            [new AnalyticsMcpCall($operation, $level, $outcome, $durationMs, 'Fixture', McpAddress::SITE, null, $userId)],
            $this->facts,
        );
        $this->facts = [];
    }
}

/** Adds a declared guest mutation and an operation offered at the other address. */
class SiteMcpToolsHttpHilos extends McpDeliveryFixtureHilos
{
    public const string GUEST_CHANGE = 'fixture_guest_note_change';
    public const string AUDIT = 'fixture_audit';

    protected const array MCP_OPERATIONS = [
        ...parent::MCP_OPERATIONS,
        [
            ...parent::MCP_OPERATIONS[1],
            McpOperationKey::NAME => self::GUEST_CHANGE,
            McpOperationKey::ACCESS => McpAccess::GUEST->value,
            McpOperationKey::DIRECT => true,
        ],
        [
            ...parent::MCP_OPERATIONS[0],
            McpOperationKey::NAME => self::AUDIT,
            McpOperationKey::ADDRESS => McpAddress::ADMIN->value,
            McpOperationKey::ACCESS => McpAccess::ADMIN->value,
        ],
    ];
}

/** Duplicate declarations make catalog construction fail. */
final class SiteMcpToolsInvalidHilos extends SiteMcpToolsHttpHilos
{
    protected const array MCP_OPERATIONS = [...parent::MCP_OPERATIONS, ...parent::MCP_OPERATIONS];
}
