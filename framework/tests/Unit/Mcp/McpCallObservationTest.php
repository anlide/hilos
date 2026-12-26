<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Closure;
use ErrorException;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsMcpCall;
use Hilos\Core\Analytics\AnalyticsMcpOutcome;
use Hilos\Hilos;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOutcome;
use Hilos\Mcp\Protocol\McpMetaKey;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Protocol\McpRpcRequest;
use Hilos\Mcp\Site\McpCallContext;
use Hilos\Mcp\Site\McpCallObservation;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureRequest;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** One observed call: what its fact is made of, and that it leaves once whatever happens to analytics. */
final class McpCallObservationTest extends TestCase
{
    private const int RECEIVED_AT_MS = 5_000;
    private const string CORRELATION_ID = 'cccccccccccccccccccccccccccccccc';

    /** @var list<AnalyticsMcpCall> Facts analytics received */
    private array $facts = [];

    private string $logFile;

    private ?AnalyticsCollector $previousCollector = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousCollector = Hilos::$ac;
        $this->receive(function (AnalyticsMcpCall $call): void {
            $this->facts[] = $call;
        });
        $this->logFile = tempnam(sys_get_temp_dir(), 'hilos-mcp-observation-');
        Logger::setLogFile($this->logFile);
    }

    protected function tearDown(): void
    {
        Logger::resetLogFile();
        unlink($this->logFile);
        Hilos::$ac = $this->previousCollector;
        parent::tearDown();
    }

    public function testOnlyTheFirstEndIsReportedWithTheTimeSinceTheReceipt(): void
    {
        $observation = self::observation();
        $observation->finish(AnalyticsMcpOutcome::OK, self::RECEIVED_AT_MS + 120);
        $observation->finish(AnalyticsMcpOutcome::ERROR, self::RECEIVED_AT_MS + 900);
        self::observation()->finish(AnalyticsMcpOutcome::OK, self::RECEIVED_AT_MS);
        self::observation()->finish(AnalyticsMcpOutcome::OK, self::RECEIVED_AT_MS - 1);

        self::assertSame(
            [[AnalyticsMcpOutcome::OK, 120], [AnalyticsMcpOutcome::OK, 0], [AnalyticsMcpOutcome::OK, 0]],
            array_map(static fn (AnalyticsMcpCall $fact): array => [$fact->outcome, $fact->durationMs], $this->facts),
        );
    }

    /** @return iterable<string, array{SiteMcpFixtureRequest, ?string}> Request of the client and the name taken from it */
    public static function clients(): iterable
    {
        yield 'ordinary name' => [self::from(['name' => 'Example Desktop', 'version' => '1.0']), 'Example Desktop'];
        yield 'name nobody has heard of' => [self::from(['name' => 'Зошит ✨']), 'Зошит ✨'];
        yield 'package name' => [self::from(['name' => '@example/inspector']), '@example/inspector'];
        yield 'letter case and spaces as sent' => [self::from(['name' => ' EXAMPLE cli ']), ' EXAMPLE cli '];
        yield '255 characters' => [self::from(['name' => str_repeat('界', 255)]), str_repeat('界', 255)];
        yield '256 characters' => [self::from(['name' => str_repeat('界', 256)]), null];
        yield 'empty name' => [self::from(['name' => '']), null];
        yield 'blank name' => [self::from(['name' => " \u{2003}"]), null];
        yield 'name with a line break' => [self::from(['name' => "Example\nDesktop"]), null];
        yield 'address in place of a name' => [self::from(['name' => 'https://client.example/app']), null];
        yield 'number in place of a name' => [self::from(['name' => 7]), null];
        yield 'client without a name' => [self::from(['version' => '1.0']), null];
        yield 'text in place of the client' => [self::from('Example'), null];
        yield 'no client' => [SiteMcpFixtureRequest::modern(McpRpcMethod::TOOLS_CALL, ['name' => 'tool']), null];
        yield 'negotiated request that names the client itself' => [
            SiteMcpFixtureRequest::negotiated(
                McpRpcMethod::TOOLS_CALL,
                ['name' => 'tool', '_meta' => [McpMetaKey::CLIENT_INFO => ['name' => 'Example']]],
            ),
            'Example',
        ];
        yield 'negotiated request without metadata' => [
            SiteMcpFixtureRequest::negotiated(McpRpcMethod::TOOLS_CALL, ['name' => 'tool']), null,
        ];
        yield 'metadata of another kind' => [
            SiteMcpFixtureRequest::negotiated(McpRpcMethod::TOOLS_CALL, ['name' => 'tool', '_meta' => 'Example']), null,
        ];
        yield 'name told in initialize only' => [SiteMcpFixtureRequest::initialize(), null];
    }

    /**
     * @param SiteMcpFixtureRequest $request Request of the client
     * @param ?string $clientName Name in the fact, or null
     */
    #[DataProvider('clients')]
    public function testTheClientsNameComesFromItsOwnRequest(SiteMcpFixtureRequest $request, ?string $clientName): void
    {
        $context = McpCallContext::fromRequest(self::parsed($request), self::RECEIVED_AT_MS);

        McpCallObservation::begin($context, McpCaller::guest(McpAddress::SITE), null)->finish(AnalyticsMcpOutcome::OK, self::RECEIVED_AT_MS);

        self::assertSame([$clientName], array_column($this->facts, 'clientName'));
    }

    public function testTheOperationThePersonAndTheVisitComeFromTheServer(): void
    {
        $catalog = McpTestOperations::catalog([
            McpTestOperations::operation('note.delete', McpAddress::SITE, McpAccess::USER, McpLevel::DELETE),
            McpTestOperations::operation('audit.read', McpAddress::ADMIN, McpAccess::ADMIN),
        ]);
        $request = self::parsed(self::from(['name' => 'Example'], ['visit' => 'visit-of-the-client']));
        $calls = [
            [McpCallContext::fromRequest($request, self::RECEIVED_AT_MS, 'visit-1'), McpCaller::person(McpAddress::SITE, 7), 'note.delete'],
            [McpCallContext::fromRequest($request, self::RECEIVED_AT_MS), McpCaller::guest(McpAddress::SITE), 'audit.read'],
            [McpCallContext::fromRequest($request, self::RECEIVED_AT_MS), McpCaller::guest(McpAddress::ADMIN), 'note.remove'],
        ];

        foreach ($calls as [$context, $caller, $operation]) {
            McpCallObservation::begin($context, $caller, $catalog->find($operation))->finish(AnalyticsMcpOutcome::OK, self::RECEIVED_AT_MS);
        }

        self::assertSame(
            [
                (array)new AnalyticsMcpCall('note.delete', McpLevel::DELETE, AnalyticsMcpOutcome::OK, 0, 'Example', McpAddress::SITE, 'visit-1', 7),
                (array)new AnalyticsMcpCall(null, null, AnalyticsMcpOutcome::OK, 0, 'Example', McpAddress::SITE, null, null),
                (array)new AnalyticsMcpCall(null, null, AnalyticsMcpOutcome::OK, 0, 'Example', McpAddress::SITE, null, null),
            ],
            array_map(static fn (AnalyticsMcpCall $fact): array => (array)$fact, $this->facts),
        );
    }

    /** @return iterable<string, array{McpOperationReplySignalData, string}> End of a call and its outcome in analytics */
    public static function ends(): iterable
    {
        foreach (['[]', 'false', '0', 'null'] as $result) {
            yield "result {$result}" => [McpOperationReplySignalData::ok(self::CORRELATION_ID, 'tool', $result), 'ok'];
        }
        foreach (McpOutcome::cases() as $refusal) {
            yield "refusal {$refusal->value}" => [
                McpOperationReplySignalData::refused(self::CORRELATION_ID, 'tool', new McpCallRefusedException($refusal, ['Reason.'])),
                $refusal->value,
            ];
        }
        yield 'not delivered' => [McpOperationReplySignalData::notDelivered(self::CORRELATION_ID, 'tool'), 'error'];
        yield 'unknown' => [McpOperationReplySignalData::unknown(self::CORRELATION_ID, 'tool'), 'error'];
    }

    /**
     * @param McpOperationReplySignalData $reply End of the call
     * @param string $outcome Value of its outcome in analytics
     */
    #[DataProvider('ends')]
    public function testARefusalKeepsItsReasonAndAnyFailureIsOneError(McpOperationReplySignalData $reply, string $outcome): void
    {
        self::observation()->finish(McpCallObservation::outcomeOf($reply), self::RECEIVED_AT_MS);

        self::assertSame([$outcome], array_map(static fn (AnalyticsMcpCall $fact): string => $fact->outcome->value, $this->facts));
    }

    public function testMissingOrFailingAnalyticsStopsNothingAndIsNotAskedAgain(): void
    {
        $unheard = self::observation();
        Hilos::$ac = null;
        $unheard->finish(AnalyticsMcpOutcome::OK, self::RECEIVED_AT_MS);
        self::assertSame('', file_get_contents($this->logFile));

        $attempts = 0;
        $this->receive(static function (AnalyticsMcpCall $call) use (&$attempts): void {
            $attempts++;

            throw new RuntimeException("cannot store {$call->clientName}");
        });
        $refused = self::observation();
        $refused->finish(AnalyticsMcpOutcome::OK, self::RECEIVED_AT_MS);
        $refused->finish(AnalyticsMcpOutcome::ERROR, self::RECEIVED_AT_MS);
        $unheard->finish(AnalyticsMcpOutcome::OK, self::RECEIVED_AT_MS);
        self::assertSame(1, $attempts);

        $this->receive(static function (AnalyticsMcpCall $call): void {
            ['known' => true][$call->clientName];
        });
        $raised = [];
        set_error_handler(static function (int $severity, string $message) use (&$raised): never {
            $raised[] = $message;

            throw new ErrorException($message, severity: $severity);
        });
        try {
            self::observation()->finish(AnalyticsMcpOutcome::OK, self::RECEIVED_AT_MS);
        } finally {
            restore_error_handler();
        }

        self::assertSame(['MCP operation raised a PHP error: ' . ErrorException::class], $raised);
        self::assertSame(
            [
                'An MCP call was not reported to analytics: ' . RuntimeException::class,
                'An MCP call was not reported to analytics: ' . ErrorException::class,
            ],
            array_map(
                static fn (string $line): string => explode('ERROR: ', $line, 2)[1],
                file($this->logFile, FILE_IGNORE_NEW_LINES),
            ),
        );
        self::assertSame([], $this->facts);
    }

    /** @param Closure(AnalyticsMcpCall): void $receiver Takes the facts from now on */
    private function receive(Closure $receiver): void
    {
        Hilos::$ac = new AnalyticsCollector($receiver);
    }

    /** @return McpCallObservation Observation of a guest's call that names a client and no operation */
    private static function observation(): McpCallObservation
    {
        return McpCallObservation::begin(
            McpCallContext::fromRequest(self::parsed(self::from(['name' => 'Example'])), self::RECEIVED_AT_MS),
            McpCaller::guest(McpAddress::SITE),
            null,
        );
    }

    /**
     * @param mixed $client What the client says about itself in the metadata of the request
     * @param array<string, mixed> $arguments Arguments of the tool
     */
    private static function from(mixed $client, array $arguments = []): SiteMcpFixtureRequest
    {
        return SiteMcpFixtureRequest::modern(McpRpcMethod::TOOLS_CALL, [
            'name' => 'tool',
            'arguments' => $arguments,
            '_meta' => [...SiteMcpFixtureRequest::meta(), McpMetaKey::CLIENT_INFO => $client],
        ]);
    }

    private static function parsed(SiteMcpFixtureRequest $request): McpRpcRequest
    {
        $parsed = McpRpcRequest::fromHttp($request->parked(self::CORRELATION_ID));
        self::assertInstanceOf(McpRpcRequest::class, $parsed);

        return $parsed;
    }
}
