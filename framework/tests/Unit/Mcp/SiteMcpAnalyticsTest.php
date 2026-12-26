<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Closure;
use ErrorException;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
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
use Hilos\Mcp\McpOperationCatalog;
use Hilos\Mcp\McpOperationDefinition;
use Hilos\Mcp\McpOperationKey;
use Hilos\Mcp\McpOutcome;
use Hilos\Mcp\Protocol\McpHttpHeader;
use Hilos\Mcp\Protocol\McpMetaKey;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Site\SiteMcpHttp;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureHilos;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureQuoteAgent;
use Hilos\Tests\Fixtures\Mcp\McpDeliverySiteAgent;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureRequest;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * What the Site MCP server tells analytics about the messages it gets.
 *
 * Requests enter the server the way its worker hands them over, and analytics is a real collector whose
 * receiver keeps the facts. The search is a filter given by the test.
 */
final class SiteMcpAnalyticsTest extends TestCase
{
    private const string CORRELATION_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const int PERSON_ID = 7;

    /** @var list<array<string, mixed>> Fields of the facts analytics received */
    private array $facts = [];

    private McpDeliverySiteAgent $server;

    private string $logDirectory;

    /** @var class-string<Hilos> */
    private string $previousApp;

    private ?SignalRouter $previousRouter = null;

    private ?AnalyticsCollector $previousCollector = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApp = Hilos::appClass();
        $this->previousRouter = Hilos::$sr;
        $this->previousCollector = Hilos::$ac;
        McpAnalyticsHilos::initBrowser(new McpRightsBrowser([]));
        Hilos::$sr = new SignalRouter();
        Hilos::$ac = new AnalyticsCollector(function (AnalyticsMcpCall $call): void {
            $this->facts[] = (array)$call;
        });
        $this->logDirectory = sys_get_temp_dir() . '/hilos-mcp-analytics-' . bin2hex(random_bytes(8));
        mkdir($this->logDirectory);
        Logger::setLogFile($this->logDirectory . '/worker.log');
        $this->server = new McpDeliverySiteAgent();
        $this->server->nowMs = 5_000;
        $this->server->resetSentSignals(1);
    }

    protected function tearDown(): void
    {
        Logger::resetLogFile();
        foreach (glob($this->logDirectory . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->logDirectory);
        Hilos::resetBrowser();
        Hilos::$ac = $this->previousCollector;
        Hilos::$sr = $this->previousRouter;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
        parent::tearDown();
    }

    public function testEverySearchAndTheCallOfWhatItFoundAreFactsOfTheirOwn(): void
    {
        $this->server->caller = McpCaller::person(McpAddress::SITE, self::PERSON_ID);
        $this->server->visitId = 'visit-1';
        $this->server->search = function (McpOperationCatalog $catalog, McpCaller $caller, array $arguments): string {
            $this->server->nowMs += 40;

            return json_encode(array_values(array_filter(
                array_map(static fn (McpOperationDefinition $operation): string => $operation->name, $catalog->visibleTo($caller)),
                static fn (string $name): bool => str_contains($name, $arguments['query']),
            )), JSON_THROW_ON_ERROR);
        };
        $searched = self::fact('find_operation', McpLevel::READ, AnalyticsMcpOutcome::OK, 40);

        self::assertSame('{"status":"ok","outcome":null,"errors":[],"value":[]}', $this->answerTo('find_operation', ['query' => 'parcel']));
        self::assertSame([$searched], $this->facts);
        self::assertSame(
            '{"status":"ok","outcome":null,"errors":[],"value":["fixture_quote"]}',
            $this->answerTo('find_operation', ['query' => 'quote']),
        );
        self::assertSame([$searched, $searched], $this->facts);

        $this->ask(self::tool('run_read', ['operation' => McpDeliveryFixtureHilos::QUOTE, 'arguments' => ['amount' => 12.5]]));
        self::assertInstanceOf(McpOperationRequestSignalData::class, Hilos::$sr->getNextQueuedSignal()?->data->data);
        self::assertSame([$searched, $searched], $this->facts);
        $this->server->nowMs += 300;
        $this->server->onSignalAgent(
            new AgentSignalData(McpOperationReplySignalData::ok(self::CORRELATION_ID, McpDeliveryFixtureHilos::QUOTE, '12.0')),
            'agent/' . McpDeliveryFixtureQuoteAgent::AGENT_TYPE,
            HilosSignalConstants::HILOS_SITE_MCP_REPLY,
        );
        self::assertSame(
            [$searched, $searched, self::fact(McpDeliveryFixtureHilos::QUOTE, McpLevel::READ, AnalyticsMcpOutcome::OK, 300)],
            $this->facts,
        );
    }

    /**
     * @return iterable<string, array{
     *     Closure(McpOperationCatalog, McpCaller, array<string, mixed>): string,
     *     string,
     *     AnalyticsMcpOutcome,
     *     3?: ?string,
     *     4?: list<string>
     * }> Search, result for the client, outcome in analytics, class of the journaled failure and PHP errors as the worker hears them
     */
    public static function failingSearches(): iterable
    {
        $unknown = '{"status":"unknown","outcome":null,"errors":[],"value":null}';
        yield 'its parameters do not match' => [
            static fn (): string => throw new McpCallRefusedException(McpOutcome::INVALID_PARAMETERS, ['Parameter "query" is required.']),
            '{"status":"refused","outcome":"invalid_parameters","errors":["Parameter \"query\" is required."],"value":null}',
            AnalyticsMcpOutcome::INVALID_PARAMETERS,
        ];
        yield 'it refuses without a reason' => [
            static fn (): string => throw new McpCallRefusedException(McpOutcome::NOT_FOUND, []),
            $unknown,
            AnalyticsMcpOutcome::ERROR,
            'Hilos\Core\Exception\InvalidFormatException',
        ];
        yield 'it breaks' => [
            static fn (): string => throw new RuntimeException('search text'),
            $unknown,
            AnalyticsMcpOutcome::ERROR,
            RuntimeException::class,
        ];
        yield 'it raises a PHP error' => [
            static fn (McpOperationCatalog $catalog, McpCaller $caller, array $arguments): string => ['quote' => '[]'][$arguments['text']],
            $unknown,
            AnalyticsMcpOutcome::ERROR,
            ErrorException::class,
            ['MCP operation #' . self::CORRELATION_ID . ' raised a PHP error: ' . ErrorException::class],
        ];
    }

    /**
     * @param Closure(McpOperationCatalog, McpCaller, array<string, mixed>): string $search Search of the server
     * @param string $result Result the client gets
     * @param AnalyticsMcpOutcome $outcome Outcome in the one fact
     * @param ?string $failure Class of the failure in the journal, or null when nothing is written there
     * @param list<string> $phpErrors Messages of PHP errors that reached the worker
     */
    #[DataProvider('failingSearches')]
    public function testASearchThatFailsIsReportedUnderItsOwnName(
        Closure $search,
        string $result,
        AnalyticsMcpOutcome $outcome,
        ?string $failure = null,
        array $phpErrors = [],
    ): void {
        $this->server->search = $search;
        $raised = [];
        set_error_handler(static function (int $severity, string $message) use (&$raised): never {
            $raised[] = $message;

            throw new ErrorException($message, severity: $severity);
        });
        try {
            $answer = $this->answerTo('find_operation', ['text' => 'parcel']);
        } finally {
            restore_error_handler();
        }

        self::assertSame($result, $answer);
        self::assertSame([self::guestFact('find_operation', McpLevel::READ, $outcome)], $this->facts);
        self::assertSame($phpErrors, $raised);
        self::assertSame(
            $failure === null ? [] : ['MCP operation #' . self::CORRELATION_ID . " failed after it started: {$failure}"],
            $this->errors(),
        );
    }

    /**
     * @return iterable<string, array{
     *     string,
     *     array<string, mixed>,
     *     ?string,
     *     ?McpLevel,
     *     AnalyticsMcpOutcome,
     *     5?: ?McpCaller,
     *     6?: class-string<McpAnalyticsHilos>
     * }> Tool, its arguments, operation and level in the fact, outcome, caller and project
     */
    public static function callsThatRunNothing(): iterable
    {
        $quote = McpDeliveryFixtureHilos::QUOTE;
        $change = McpDeliveryFixtureHilos::NOTE_CHANGE;
        $person = McpCaller::person(McpAddress::SITE, self::PERSON_ID);
        $run = static fn (string $operation): array => ['operation' => $operation, 'arguments' => []];

        yield 'mistyped name' => ['fixture_qoute', [], null, null, AnalyticsMcpOutcome::NOT_FOUND];
        yield 'mistyped target' => ['run_read', $run('fixture_qoute'), null, null, AnalyticsMcpOutcome::NOT_FOUND];
        yield 'runner without a target' => ['run_read', ['arguments' => []], null, null, AnalyticsMcpOutcome::INVALID_PARAMETERS];
        yield 'operation of the other address' => ['fixture_audit', [], null, null, AnalyticsMcpOutcome::NOT_FOUND];
        yield 'target of the other address' => ['run_read', $run('fixture_audit'), null, null, AnalyticsMcpOutcome::NOT_FOUND];
        yield 'search as a target' => ['run_read', $run('find_operation'), null, null, AnalyticsMcpOutcome::WRONG_LEVEL];
        yield 'runner as a target' => ['run_read', $run('run_read'), null, null, AnalyticsMcpOutcome::WRONG_LEVEL];
        yield 'invalid declarations' => [$quote, ['amount' => 1], null, null, AnalyticsMcpOutcome::ERROR, null, McpAnalyticsInvalidHilos::class];

        yield 'arguments do not match' => [$quote, ['amount' => 'twelve'], $quote, McpLevel::READ, AnalyticsMcpOutcome::INVALID_PARAMETERS];
        yield 'guest where a person is needed' => ['run_change', $run($change), $change, McpLevel::CHANGE, AnalyticsMcpOutcome::SIGN_IN_REQUIRED];
        yield 'runner of another level' => ['run_read', $run($change), $change, McpLevel::CHANGE, AnalyticsMcpOutcome::WRONG_LEVEL, $person];
        yield 'caller of the other address' => [
            $quote, ['amount' => 1], $quote, McpLevel::READ, AnalyticsMcpOutcome::ERROR, McpCaller::guest(McpAddress::ADMIN),
        ];
        yield 'search without an answer here' => ['find_operation', [], 'find_operation', McpLevel::READ, AnalyticsMcpOutcome::ERROR];
    }

    /**
     * @param string $tool Tool the client names
     * @param array<string, mixed> $arguments Arguments it sends
     * @param ?string $operation Operation in the fact, or null
     * @param ?McpLevel $level Level in the fact, or null
     * @param AnalyticsMcpOutcome $outcome Outcome in the fact
     * @param ?McpCaller $caller Who asks, or null for a guest
     * @param class-string<McpAnalyticsHilos> $project Project of the server
     */
    #[DataProvider('callsThatRunNothing')]
    public function testAFactNamesOnlyADeclaredOperationOfTheSite(
        string $tool,
        array $arguments,
        ?string $operation,
        ?McpLevel $level,
        AnalyticsMcpOutcome $outcome,
        ?McpCaller $caller = null,
        string $project = McpAnalyticsHilos::class,
    ): void {
        $project::initBrowser(new McpRightsBrowser([]));
        $this->server->caller = $caller;

        $this->answerTo($tool, $arguments);

        self::assertSame([[...self::guestFact($operation, $level, $outcome), 'userId' => $caller?->userId]], $this->facts);
    }

    public function testMessagesThatCallNothingAreNotReported(): void
    {
        $call = self::tool(McpDeliveryFixtureHilos::QUOTE, ['amount' => 'twelve']);
        $statuses = [];
        foreach ([
            SiteMcpFixtureRequest::modern(McpRpcMethod::SERVER_DISCOVER),
            SiteMcpFixtureRequest::initialize(),
            SiteMcpFixtureRequest::initialized(),
            SiteMcpFixtureRequest::negotiated(McpRpcMethod::PING),
            SiteMcpFixtureRequest::modern('tools/list'),
            $call->withBody('{"jsonrpc":'),
            $call->withParams(['arguments' => []]),
            $call->withoutHeader(McpHttpHeader::NAME),
            $call->withHeader(McpHttpHeader::NAME, 'another_tool'),
        ] as $request) {
            $this->ask($request);
            $statuses[] = $this->reply()->status;
        }
        self::assertSame([200, 200, 202, 200, 404, 400, 400, 400, 400], $statuses);
        self::assertSame([], $this->facts);

        $this->ask($call);

        self::assertSame(200, $this->reply()->status);
        self::assertSame(
            [self::guestFact(McpDeliveryFixtureHilos::QUOTE, McpLevel::READ, AnalyticsMcpOutcome::INVALID_PARAMETERS)],
            $this->facts,
        );
    }

    /**
     * @param ?string $operation Operation, or null
     * @param ?McpLevel $level Level, or null
     * @param AnalyticsMcpOutcome $outcome Outcome
     * @param int $durationMs Duration
     * @return array<string, mixed> Fields of a fact about the person of the visit
     */
    private static function fact(?string $operation, ?McpLevel $level, AnalyticsMcpOutcome $outcome, int $durationMs): array
    {
        return (array)new AnalyticsMcpCall($operation, $level, $outcome, $durationMs, 'Example', McpAddress::SITE, 'visit-1', self::PERSON_ID);
    }

    /**
     * @param ?string $operation Operation, or null
     * @param ?McpLevel $level Level, or null
     * @param AnalyticsMcpOutcome $outcome Outcome
     * @return array<string, mixed> Fields of a fact about a guest who was answered at once, outside any visit
     */
    private static function guestFact(?string $operation, ?McpLevel $level, AnalyticsMcpOutcome $outcome): array
    {
        return (array)new AnalyticsMcpCall($operation, $level, $outcome, 0, 'Example', McpAddress::SITE, null, null);
    }

    /**
     * @param string $name Tool the client names
     * @param array<string, mixed> $arguments Arguments it sends
     */
    private static function tool(string $name, array $arguments): SiteMcpFixtureRequest
    {
        return SiteMcpFixtureRequest::modern(McpRpcMethod::TOOLS_CALL, [
            'name' => $name,
            'arguments' => $arguments,
            '_meta' => [...SiteMcpFixtureRequest::meta(), McpMetaKey::CLIENT_INFO => ['name' => 'Example', 'version' => '1.0']],
        ]);
    }

    private function ask(SiteMcpFixtureRequest $request): void
    {
        $this->server->onSignalHttpRequest(
            $request->parked(self::CORRELATION_ID),
            SignalSource::DAEMON,
            HttpConstants::METHOD_POST . ' ' . SiteMcpHttp::PATH,
        );
    }

    /**
     * @param string $tool Tool the client names
     * @param array<string, mixed> $arguments Arguments it sends
     * @return string Result in the answer it gets at once
     */
    private function answerTo(string $tool, array $arguments): string
    {
        $this->ask(self::tool($tool, $arguments));
        $body = $this->reply()->body;
        self::assertStringStartsWith('{"jsonrpc":"2.0","id":1,"result":', $body);

        return substr($body, strlen('{"jsonrpc":"2.0","id":1,"result":'), -1);
    }

    /** @return HttpReplyDTO The only signal the server queued */
    private function reply(): HttpReplyDTO
    {
        $reply = Hilos::$sr->getNextQueuedSignal()?->data;
        self::assertInstanceOf(HttpReplyDTO::class, $reply);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $reply;
    }

    /** @return list<string> Errors in the journal of the server, without their moments */
    private function errors(): array
    {
        $file = $this->logDirectory . "/agent-{$this->server->getId()}.error.log";

        return is_file($file)
            ? array_map(static fn (string $line): string => explode('] ', $line, 2)[1], file($file, FILE_IGNORE_NEW_LINES))
            : [];
    }
}

/** The delivery project with the search and one runner of Hilos and an operation of the admin address. */
class McpAnalyticsHilos extends McpDeliveryFixtureHilos
{
    protected const array MCP_OPERATIONS = [
        ...parent::MCP_OPERATIONS,
        [
            McpOperationKey::NAME => 'fixture_audit',
            McpOperationKey::TITLE => 'Read the audit',
            McpOperationKey::DESCRIPTION => 'Read the list of quotes.',
            McpOperationKey::ADDRESS => McpAddress::ADMIN->value,
            McpOperationKey::ACCESS => McpAccess::ADMIN->value,
            McpOperationKey::LEVEL => McpLevel::READ->value,
            McpOperationKey::PARAMETERS => [],
            McpOperationKey::DIRECT => true,
            McpOperationKey::AGENT_TYPE => McpDeliveryFixtureQuoteAgent::AGENT_TYPE,
        ],
    ];

    /** @return list<array<string, mixed>> Service declarations */
    protected static function frameworkMcpOperations(): array
    {
        return array_map(
            static fn (string $name): array => [McpOperationKey::AGENT_TYPE => McpDeliveryFixtureQuoteAgent::AGENT_TYPE]
                + McpTestOperations::service($name, McpLevel::READ),
            ['find_operation', 'run_read'],
        );
    }
}

/** The same project with one operation declared twice. */
final class McpAnalyticsInvalidHilos extends McpAnalyticsHilos
{
    protected const array MCP_OPERATIONS = [...parent::MCP_OPERATIONS, ...parent::MCP_OPERATIONS];
}
