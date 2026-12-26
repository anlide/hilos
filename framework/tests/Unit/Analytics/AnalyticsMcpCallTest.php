<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsMcpCall;
use Hilos\Core\Analytics\AnalyticsMcpOutcome;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpLevel;
use Hilos\Runtime\View\Context\RtContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The collector's entry for MCP calls: what its receiver gets, and that nothing of it reaches the journal. */
final class AnalyticsMcpCallTest extends TestCase
{
    private ?SignalRouter $previousRouter = null;

    private ?RtContext $previousRuntime = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousRouter = Hilos::$sr;
        $this->previousRuntime = Hilos::$rt;
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = null;
    }

    protected function tearDown(): void
    {
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt = $this->previousRuntime;
        parent::tearDown();
    }

    /** @return iterable<string, array{AnalyticsMcpCall, array<string, mixed>}> Fact and every field its receiver finds in it */
    public static function facts(): iterable
    {
        yield 'everything is known' => [
            new AnalyticsMcpCall('note.change', McpLevel::CHANGE, AnalyticsMcpOutcome::OK, 1_250, 'Example', McpAddress::SITE, 'visit-1', 7),
            [
                'operation' => 'note.change',
                'level' => McpLevel::CHANGE,
                'outcome' => AnalyticsMcpOutcome::OK,
                'durationMs' => 1_250,
                'clientName' => 'Example',
                'address' => McpAddress::SITE,
                'visitId' => 'visit-1',
                'userId' => 7,
            ],
        ];
        $unknown = [
            'operation' => null,
            'level' => null,
            'outcome' => AnalyticsMcpOutcome::ERROR,
            'durationMs' => 0,
            'clientName' => null,
            'address' => McpAddress::SITE,
            'visitId' => null,
            'userId' => null,
        ];
        yield 'nothing but the end is known' => [new AnalyticsMcpCall(...$unknown), $unknown];
        foreach (['clientName' => 'Example', 'visitId' => 'visit-1', 'userId' => 7] as $field => $value) {
            $known = [...$unknown, $field => $value];
            yield "only {$field} is known" => [new AnalyticsMcpCall(...$known), $known];
        }
        foreach (['ok', 'error', 'sign_in_required', 'forbidden', 'wrong_level', 'invalid_parameters', 'not_found'] as $outcome) {
            $ended = [...$unknown, 'outcome' => AnalyticsMcpOutcome::from($outcome)];
            yield "outcome {$outcome}" => [new AnalyticsMcpCall(...$ended), $ended];
        }
    }

    /**
     * @param AnalyticsMcpCall $fact Fact given to the collector
     * @param array<string, mixed> $fields Every field of it with its value
     */
    #[DataProvider('facts')]
    public function testTheReceiverGetsTheWholeFactOnce(AnalyticsMcpCall $fact, array $fields): void
    {
        $received = [];
        $collector = new AnalyticsCollector(static function (AnalyticsMcpCall $call) use (&$received): void {
            $received[] = (array)$call;
        });

        $collector->logMcpCall($fact);

        self::assertSame([$fields], $received);
        self::assertOnlyThePersonEventIsJournaled($collector);
    }

    public function testWithoutAReceiverTheFactGoesNoFurther(): void
    {
        $collector = new AnalyticsCollector();

        $collector->logMcpCall(self::fact(1));

        self::assertFalse($collector->hasPendingData());
        self::assertOnlyThePersonEventIsJournaled($collector);
    }

    public function testEachCollectorHandsItsFactsToItsOwnReceiver(): void
    {
        $first = [];
        $second = [];
        $firstCollector = new AnalyticsCollector(static function (AnalyticsMcpCall $call) use (&$first): void {
            $first[] = $call->durationMs;
        });
        $secondCollector = new AnalyticsCollector(static function (AnalyticsMcpCall $call) use (&$second): void {
            $second[] = $call->durationMs;
        });

        $firstCollector->logMcpCall(self::fact(1));
        $secondCollector->logMcpCall(self::fact(2));
        $firstCollector->logMcpCall(self::fact(3));

        self::assertSame([[1, 3], [2]], [$first, $second]);
    }

    /** @param int $durationMs Duration that tells one fact from another */
    private static function fact(int $durationMs): AnalyticsMcpCall
    {
        return new AnalyticsMcpCall(null, null, AnalyticsMcpOutcome::OK, $durationMs, null, McpAddress::SITE, null, null);
    }

    /** @param AnalyticsCollector $collector Collector whose journal gets one ordinary record now and must hold no other */
    private static function assertOnlyThePersonEventIsJournaled(AnalyticsCollector $collector): void
    {
        $collector->logPersonEvent(
            new AnalyticsPersonEvent(null, 7, null, null, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, 1_000),
        );
        $collector->flush();

        $batch = Hilos::$sr->getNextQueuedSignal()?->data->data;
        self::assertInstanceOf(AnalyticsJournalAppendSignalData::class, $batch);
        self::assertSame([AnalyticsJournalRecord::TYPE_PERSON_EVENT], array_map(
            static fn (string $line): string => json_decode($line, true, flags: JSON_THROW_ON_ERROR)[AnalyticsJournalRecord::KEY_TYPE],
            $batch->lines,
        ));
        self::assertSame([], $batch->losses);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }
}
