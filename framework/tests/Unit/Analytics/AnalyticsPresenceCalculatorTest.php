<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Core\Analytics\AnalyticsPresenceBoundary;
use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsPresenceEnd;
use Hilos\Core\Analytics\AnalyticsPresenceTimeline;
use Hilos\Core\Analytics\AnalyticsWsConnectionEvidence;
use Hilos\Core\Analytics\AnalyticsWsConnectionState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Presence derived from connection evidence on given milliseconds.
 *
 * Every case compares the whole result, and is calculated with its evidence in both orders. An expected
 * part is [startedTs, lastPresentTs, endedByTs, closedTs, live, incomplete], an expected span is
 * [boundary, end, startedTs, lastPresentTs, endedByTs, closedTs, incomplete, parts].
 */
final class AnalyticsPresenceCalculatorTest extends TestCase
{
    private const int SESSION_ID = 7;

    /** 2026-12-24 00:00 UTC. */
    private const int MIDNIGHT = 1_798_070_400_000;

    private const int MINUTE = 60_000;

    public function testNothingProvenLeavesNoSpan(): void
    {
        self::assertPresence(null, false, []);
        self::assertPresence(500, false, []);
        self::assertPresence(null, true, [], self::unopened(1, 50_000));

        // The close without an opening lies between two spans: it neither joins them nor marks them.
        self::assertPresence(
            null,
            true,
            [
                self::closedSpan(AnalyticsPresenceBoundary::FIRST, AnalyticsPresenceEnd::CLOSED, 0, 1000),
                self::closedSpan(AnalyticsPresenceBoundary::SEPARATE, AnalyticsPresenceEnd::PROVISIONAL, 100_000, 110_000),
            ],
            self::closed(3, 0, 1000),
            self::unopened(1, 50_000),
            self::closed(2, 100_000, 110_000),
        );
    }

    /** The live tab spans later proof, the unknown tab stops at its own last presence. */
    public function testCombinedPartKeepsTheProofOfEachOpening(): void
    {
        $timeline = (new AnalyticsPresenceCalculator())->calculate(
            self::SESSION_ID, null,
            self::closed(4, 20, 30), self::unknown(3, 0, 12), self::unopened(1, 10), self::live(2, 0, 5),
        );
        $parts = iterator_to_array(iterator_to_array($timeline)[0]);
        self::assertCount(1, $parts);
        self::assertSame([2, 3, 4], array_column($parts[0]->segments, 'connectionId'));
        self::assertSame([0, 0, 20], array_column($parts[0]->segments, 'startedTs'));
        self::assertSame([30, 12, 30], array_column($parts[0]->segments, 'lastPresentTs'));
    }

    public function testOverlappingNestedAndTouchingConnectionsAreOnePart(): void
    {
        $nine = self::MIDNIGHT + 540 * self::MINUTE;
        $ten = self::MIDNIGHT + 600 * self::MINUTE;

        // 09:00-09:58 and 09:55-10:00.
        self::assertPresence(
            null,
            false,
            [self::closedSpan(AnalyticsPresenceBoundary::FIRST, AnalyticsPresenceEnd::PROVISIONAL, $nine, $ten)],
            self::closed(1, $nine, $nine + 58 * self::MINUTE),
            self::closed(2, $nine + 55 * self::MINUTE, $ten),
        );

        // 09:00-10:00 around 09:15-09:20, then 10:01-10:10: the minute runs from the outer close.
        self::assertPresence(
            null,
            false,
            [
                self::closedSpan(
                    AnalyticsPresenceBoundary::FIRST,
                    AnalyticsPresenceEnd::PROVISIONAL,
                    $nine,
                    $ten + 10 * self::MINUTE,
                    self::closedPart($nine, $ten),
                    self::closedPart($ten + self::MINUTE, $ten + 10 * self::MINUTE),
                ),
            ],
            self::closed(1, $nine, $ten),
            self::closed(2, $nine + 15 * self::MINUTE, $nine + 20 * self::MINUTE),
            self::closed(3, $ten + self::MINUTE, $ten + 10 * self::MINUTE),
        );

        // Three equal openings, one of them closed at once, and an opening at the very moment of the last close.
        self::assertPresence(
            null,
            false,
            [self::closedSpan(AnalyticsPresenceBoundary::FIRST, AnalyticsPresenceEnd::PROVISIONAL, 0, 9000)],
            self::closed(4, 0, 0),
            self::closed(1, 0, 6000),
            self::closed(3, 0, 2000),
            self::closed(2, 6000, 9000),
        );
    }

    /**
     * @param int $endTs Last disconnect, or the last proven presence where no close is known
     * @param int $returnTs Next opening
     * @param int $spanCount Spans the two connections make
     * @param int $partCount Parts they make in all
     */
    #[DataProvider('returns')]
    public function testTheGapAfterTheLastDisconnectDecidesAReturn(int $endTs, int $returnTs, int $spanCount, int $partCount): void
    {
        $startTs = $endTs - 5000;
        $finishTs = $returnTs + 5000;
        $first = self::closedPart($startTs, $endTs);
        $second = self::closedPart($returnTs, $finishTs);
        self::assertPresence(
            null,
            false,
            match (true) {
                $spanCount === 2 => [
                    self::closedSpan(AnalyticsPresenceBoundary::FIRST, AnalyticsPresenceEnd::CLOSED, $startTs, $endTs),
                    self::closedSpan(AnalyticsPresenceBoundary::SEPARATE, AnalyticsPresenceEnd::PROVISIONAL, $returnTs, $finishTs),
                ],
                $partCount === 2 => [
                    self::closedSpan(
                        AnalyticsPresenceBoundary::FIRST,
                        AnalyticsPresenceEnd::PROVISIONAL,
                        $startTs,
                        $finishTs,
                        $first,
                        $second,
                    ),
                ],
                default => [
                    self::closedSpan(AnalyticsPresenceBoundary::FIRST, AnalyticsPresenceEnd::PROVISIONAL, $startTs, $finishTs),
                ],
            },
            self::closed(2, $startTs, $endTs),
            self::closed(1, $returnTs, $finishTs),
        );

        // The same gap after an end nobody recorded: a longer one no longer proves a separation.
        $unknown = [$startTs, $endTs, null, null, false, true];
        $joined = [$startTs, $finishTs, null, null, false, true];
        self::assertPresence(
            null,
            true,
            $spanCount === 2
                ? [
                    [
                        AnalyticsPresenceBoundary::FIRST,
                        AnalyticsPresenceEnd::UNCERTAIN,
                        $startTs,
                        $endTs,
                        null,
                        null,
                        true,
                        [$unknown],
                    ],
                    self::closedSpan(AnalyticsPresenceBoundary::UNDECIDED, AnalyticsPresenceEnd::PROVISIONAL, $returnTs, $finishTs),
                ]
                : [
                    [
                        AnalyticsPresenceBoundary::FIRST,
                        AnalyticsPresenceEnd::UNCERTAIN,
                        $startTs,
                        $finishTs,
                        null,
                        null,
                        true,
                        $partCount === 2 ? [$unknown, $second] : [$joined],
                    ],
                ],
            self::unknown(2, $startTs, $endTs),
            self::closed(1, $returnTs, $finishTs),
        );
    }

    /** @return iterable<string, array{int, int, int, int}> Last disconnect, next opening, spans, parts */
    public static function returns(): iterable
    {
        foreach ([-100_000, -20_000, 0, self::MIDNIGHT] as $endTs) {
            yield 'at once after ' . $endTs => [$endTs, $endTs, 1, 1];
            yield '1 ms after ' . $endTs => [$endTs, $endTs + 1, 1, 2];
            yield '20 000 ms after ' . $endTs => [$endTs, $endTs + 20_000, 1, 2];
            yield '59 999 ms after ' . $endTs => [$endTs, $endTs + 59_999, 1, 2];
            yield '60 000 ms after ' . $endTs => [$endTs, $endTs + 60_000, 1, 2];
            yield '60 001 ms after ' . $endTs => [$endTs, $endTs + 60_001, 2, 2];
        }
        yield 'a gap wider than an integer' => [PHP_INT_MIN + 5000, PHP_INT_MAX - 5000, 2, 2];
    }

    public function testSeveralReturnsKeepTheirGaps(): void
    {
        // Gaps of 20 000, 60 000 and 500 ms together outlast the window; each is measured from the disconnect before it.
        // The gap of 60 001 ms ends the span, and the next one collects its own return.
        self::assertPresence(
            null,
            true,
            [
                self::closedSpan(
                    AnalyticsPresenceBoundary::FIRST,
                    AnalyticsPresenceEnd::CLOSED,
                    0,
                    150_000,
                    self::closedPart(0, 1000),
                    self::closedPart(21_000, 30_000),
                    self::closedPart(90_000, 100_000),
                    self::closedPart(100_500, 150_000),
                ),
                [
                    AnalyticsPresenceBoundary::SEPARATE,
                    AnalyticsPresenceEnd::PROVISIONAL,
                    210_001,
                    260_000,
                    260_000,
                    260_000,
                    true,
                    [
                        self::closedPart(210_001, 220_000),
                        [250_000, 260_000, 260_000, 260_000, false, true],
                    ],
                ],
            ],
            self::closed(5, 0, 1000),
            self::closed(2, 21_000, 30_000),
            self::closed(6, 90_000, 100_000),
            self::closed(1, 100_500, 150_000),
            self::closed(4, 210_001, 220_000),
            self::closed(3, 250_000, 260_000, true),
        );

        // The last return is still connected.
        self::assertPresence(
            null,
            false,
            [
                [
                    AnalyticsPresenceBoundary::FIRST,
                    AnalyticsPresenceEnd::LIVE,
                    0,
                    35_000,
                    null,
                    null,
                    false,
                    [self::closedPart(0, 1000), [31_000, 35_000, null, null, true, false]],
                ],
            ],
            self::closed(1, 0, 1000),
            self::live(2, 31_000, 35_000),
        );
    }

    public function testOnlyASettledMinuteWithoutAReturnClosesAnExactEnd(): void
    {
        foreach ([null, 0, 10_000, 69_999] as $coveredThroughTs) {
            self::assertPresence(
                $coveredThroughTs,
                false,
                [self::closedSpan(AnalyticsPresenceBoundary::FIRST, AnalyticsPresenceEnd::PROVISIONAL, 0, 10_000)],
                self::closed(1, 0, 10_000),
            );
        }
        foreach ([70_000, 70_001, PHP_INT_MAX] as $coveredThroughTs) {
            self::assertPresence(
                $coveredThroughTs,
                false,
                [self::closedSpan(AnalyticsPresenceBoundary::FIRST, AnalyticsPresenceEnd::CLOSED, 0, 10_000)],
                self::closed(1, 0, 10_000),
            );
        }
        self::assertPresence(
            PHP_INT_MAX,
            false,
            [self::closedSpan(AnalyticsPresenceBoundary::FIRST, AnalyticsPresenceEnd::CLOSED, PHP_INT_MIN, PHP_INT_MIN + 1000)],
            self::closed(1, PHP_INT_MIN, PHP_INT_MIN + 1000),
        );

        // A return at the settled moment itself still continues the span.
        self::assertPresence(
            70_000,
            false,
            [
                self::closedSpan(
                    AnalyticsPresenceBoundary::FIRST,
                    AnalyticsPresenceEnd::PROVISIONAL,
                    0,
                    80_000,
                    self::closedPart(0, 10_000),
                    self::closedPart(70_000, 80_000),
                ),
            ],
            self::closed(1, 0, 10_000),
            self::closed(2, 70_000, 80_000),
        );

        // An incomplete history does not make a credible close less exact.
        self::assertPresence(
            70_000,
            true,
            [
                [
                    AnalyticsPresenceBoundary::FIRST,
                    AnalyticsPresenceEnd::CLOSED,
                    0,
                    10_000,
                    10_000,
                    10_000,
                    true,
                    [[0, 10_000, 10_000, 10_000, false, true]],
                ],
            ],
            self::evidence(1, 0, 10_000, 10_000, AnalyticsWsConnectionState::Closed, true),
        );

        // No settled moment gives an end to a connection without a credible close.
        foreach ([
            self::unknown(1, 0, 10_000),
            self::unknown(1, 10_000, null),
            self::evidence(1, 0, 10_000, 9999, AnalyticsWsConnectionState::Closed, true),
        ] as $connection) {
            $startedTs = $connection->openedTs;
            self::assertPresence(
                PHP_INT_MAX,
                true,
                [
                    [
                        AnalyticsPresenceBoundary::FIRST,
                        AnalyticsPresenceEnd::UNCERTAIN,
                        $startedTs,
                        10_000,
                        null,
                        null,
                        true,
                        [[$startedTs, 10_000, null, null, false, true]],
                    ],
                ],
                $connection,
            );
        }
    }

    public function testALiveTabKeepsPresenceThroughIdleTimeAndMidnight(): void
    {
        $evening = self::MIDNIGHT - 10 * self::MINUTE;
        $night = self::MIDNIGHT + 10 * self::MINUTE;

        // Connected from 23:50 to 00:10.
        self::assertPresence(
            $night + 60_000,
            false,
            [self::closedSpan(AnalyticsPresenceBoundary::FIRST, AnalyticsPresenceEnd::CLOSED, $evening, $night)],
            self::closed(1, $evening, $night),
        );

        // Still connected and silent since 23:50, however far the events are settled.
        foreach ([null, $night, PHP_INT_MAX] as $coveredThroughTs) {
            self::assertPresence(
                $coveredThroughTs,
                false,
                [
                    [
                        AnalyticsPresenceBoundary::FIRST,
                        AnalyticsPresenceEnd::LIVE,
                        $evening,
                        $evening,
                        null,
                        null,
                        false,
                        [[$evening, $evening, null, null, true, false]],
                    ],
                ],
                self::live(1, $evening, $evening),
            );
        }

        // The silent tab covers the tabs that come and go around it, far more than a minute apart.
        self::assertPresence(
            null,
            false,
            [
                [
                    AnalyticsPresenceBoundary::FIRST,
                    AnalyticsPresenceEnd::LIVE,
                    $evening - self::MINUTE,
                    $night + 5000,
                    null,
                    null,
                    false,
                    [[$evening - self::MINUTE, $night + 5000, null, null, true, false]],
                ],
            ],
            self::closed(4, $evening - self::MINUTE, $evening + 1000),
            self::live(3, $evening, $evening),
            self::closed(1, self::MIDNIGHT, self::MIDNIGHT + 1000),
            self::closed(2, $night, $night + 5000),
        );
    }

    public function testALostCloseIsJudgedByItsEarliestAndLatestPossibleEnd(): void
    {
        $opened = self::MIDNIGHT + 540 * self::MINUTE; // 09:00
        $seen = self::MIDNIGHT + 599 * self::MINUTE; // 09:59
        $ended = self::MIDNIGHT + 600 * self::MINUTE; // 10:00
        $finish = self::MIDNIGHT + 610 * self::MINUTE; // 10:10
        $lostSpan = self::uncertainSpan(AnalyticsPresenceBoundary::FIRST, $opened, $seen, $ended);

        foreach ([null, PHP_INT_MAX] as $coveredThroughTs) {
            self::assertPresence($coveredThroughTs, true, [$lostSpan], self::incomplete(1, $opened, $seen, $ended));
        }

        // Even the earliest possible end leaves no more than a minute: 60 000 ms, then the 50 seconds of a refined 09:59:40.
        foreach ([[$seen, $ended], [$seen + 40_000, $ended + 30_000]] as [$lastPresentTs, $returnTs]) {
            self::assertPresence(
                null,
                true,
                [
                    [
                        AnalyticsPresenceBoundary::FIRST,
                        AnalyticsPresenceEnd::PROVISIONAL,
                        $opened,
                        $finish,
                        $finish,
                        $finish,
                        true,
                        [[$opened, $lastPresentTs, $ended, null, false, true], self::closedPart($returnTs, $finish)],
                    ],
                ],
                self::incomplete(1, $opened, $lastPresentTs, $ended),
                self::closed(2, $returnTs, $finish),
            );
        }

        // Further on both answers fit, until even the latest possible end leaves more than a minute.
        foreach ([
            [$ended + 1, AnalyticsPresenceBoundary::UNDECIDED],
            [$ended + 30_000, AnalyticsPresenceBoundary::UNDECIDED],
            [$ended + 60_000, AnalyticsPresenceBoundary::UNDECIDED],
            [$ended + 60_001, AnalyticsPresenceBoundary::SEPARATE],
        ] as [$returnTs, $boundary]) {
            self::assertPresence(
                null,
                true,
                [$lostSpan, self::closedSpan($boundary, AnalyticsPresenceEnd::PROVISIONAL, $returnTs, $finish)],
                self::incomplete(1, $opened, $seen, $ended),
                self::closed(2, $returnTs, $finish),
            );
        }
    }

    public function testOnlyACloseThatCoversEveryPossibleEndIsTheEndOfTheGroup(): void
    {
        $opened = self::MIDNIGHT + 540 * self::MINUTE; // 09:00
        $seen = self::MIDNIGHT + 599 * self::MINUTE; // 09:59
        $ended = self::MIDNIGHT + 600 * self::MINUTE; // 10:00
        $finish = self::MIDNIGHT + 610 * self::MINUTE; // 10:10
        $lost = self::incomplete(1, $opened, $seen, $ended);

        // A second tab 09:58-10:02 bridges the lost end and the return at 10:01:00.001.
        self::assertPresence(
            null,
            true,
            [
                [
                    AnalyticsPresenceBoundary::FIRST,
                    AnalyticsPresenceEnd::PROVISIONAL,
                    $opened,
                    $finish,
                    $finish,
                    $finish,
                    true,
                    [[$opened, $finish, $finish, $finish, false, true]],
                ],
            ],
            $lost,
            self::closed(2, $seen - self::MINUTE, $ended + 2 * self::MINUTE),
            self::closed(3, $ended + 60_001, $finish),
        );

        // The second tab closes exactly at the latest possible end of the lost one, or past it.
        foreach ([$ended, $ended + 1] as $closedTs) {
            self::assertPresence(
                null,
                true,
                [
                    [
                        AnalyticsPresenceBoundary::FIRST,
                        AnalyticsPresenceEnd::PROVISIONAL,
                        $opened,
                        $closedTs,
                        $closedTs,
                        $closedTs,
                        true,
                        [[$opened, $closedTs, $closedTs, $closedTs, false, true]],
                    ],
                ],
                $lost,
                self::closed(2, $seen, $closedTs),
            );
        }

        // One millisecond earlier the lost tab can have outlasted it.
        self::assertPresence(
            PHP_INT_MAX,
            true,
            [self::uncertainSpan(AnalyticsPresenceBoundary::FIRST, $opened, $ended - 1, $ended)],
            $lost,
            self::closed(2, $seen, $ended - 1),
        );

        // So it can across a gap: the later part ends exactly, their span does not.
        self::assertPresence(
            PHP_INT_MAX,
            true,
            [
                self::uncertainSpan(
                    AnalyticsPresenceBoundary::FIRST,
                    0,
                    30_000,
                    50_000,
                    [0, 1000, 50_000, null, false, true],
                    self::closedPart(20_000, 30_000),
                ),
            ],
            self::incomplete(1, 0, 1000, 50_000),
            self::closed(2, 20_000, 30_000),
        );

        // Bounds that meet are still no close, in one tab and in two.
        self::assertPresence(
            PHP_INT_MAX,
            true,
            [self::uncertainSpan(AnalyticsPresenceBoundary::FIRST, $opened, $ended, $ended)],
            self::incomplete(1, $opened, $ended, $ended),
        );
        self::assertPresence(
            PHP_INT_MAX,
            true,
            [self::uncertainSpan(AnalyticsPresenceBoundary::FIRST, $opened, $ended, $ended)],
            self::incomplete(1, $opened, $ended, $ended),
            self::incomplete(2, $seen, $ended, $ended),
        );

        // A recorded close outweighs the end of the launch on either side of it.
        foreach ([$ended - 1, $ended + 1] as $endedByTs) {
            self::assertPresence(
                PHP_INT_MAX,
                false,
                [self::closedSpan(AnalyticsPresenceBoundary::FIRST, AnalyticsPresenceEnd::CLOSED, $opened, $ended)],
                self::evidence(1, $opened, $seen, $ended, AnalyticsWsConnectionState::Closed, false, $endedByTs),
            );
        }
    }

    public function testAnUnknownContradictedOrEarlierEndKeepsBoundariesUndecided(): void
    {
        // Presence is proven at 10 000, and a return follows 60 001 ms after 12 000.
        foreach ([
            [self::unknown(1, 0, 10_000), null],
            [self::incomplete(1, 0, 10_000, 9999), null],
            [self::incomplete(1, 10_000, null, 9999), null],
            [self::evidence(1, 0, 10_000, 9999, AnalyticsWsConnectionState::Closed, true), null],
            [self::evidence(1, 0, 10_000, 9999, AnalyticsWsConnectionState::Closed, true, 9999), null],
            [self::evidence(1, 0, 10_000, 9999, AnalyticsWsConnectionState::Closed, true, 12_000), 12_000],
        ] as [$connection, $endedByTs]) {
            self::assertPresence(
                null,
                true,
                [
                    self::uncertainSpan(AnalyticsPresenceBoundary::FIRST, $connection->openedTs, 10_000, $endedByTs),
                    self::closedSpan(
                        $endedByTs === null ? AnalyticsPresenceBoundary::UNDECIDED : AnalyticsPresenceBoundary::SEPARATE,
                        AnalyticsPresenceEnd::PROVISIONAL,
                        72_001,
                        80_000,
                    ),
                ],
                $connection,
                self::closed(2, 72_001, 80_000),
            );
        }

        // The first tab can have lasted until 200 000, past two short tabs with exact ends more than a minute apart.
        // An opening over a minute after 200 000 is a separation, and the boundary after it knows nothing of that tab.
        foreach ([
            [260_000, AnalyticsPresenceBoundary::UNDECIDED],
            [260_001, AnalyticsPresenceBoundary::SEPARATE],
        ] as [$returnTs, $boundary]) {
            self::assertPresence(
                null,
                true,
                [
                    self::uncertainSpan(AnalyticsPresenceBoundary::FIRST, 0, 1000, 200_000),
                    self::closedSpan(AnalyticsPresenceBoundary::UNDECIDED, AnalyticsPresenceEnd::CLOSED, 100_000, 101_000),
                    self::closedSpan(AnalyticsPresenceBoundary::UNDECIDED, AnalyticsPresenceEnd::CLOSED, 170_000, 171_000),
                    self::closedSpan($boundary, AnalyticsPresenceEnd::CLOSED, $returnTs, 270_000),
                    self::closedSpan(AnalyticsPresenceBoundary::SEPARATE, AnalyticsPresenceEnd::PROVISIONAL, 330_001, 340_000),
                ],
                self::incomplete(1, 0, 1000, 200_000),
                self::closed(2, 100_000, 101_000),
                self::closed(3, 170_000, 171_000),
                self::closed(4, $returnTs, 270_000),
                self::closed(5, 330_001, 340_000),
            );
        }

        // An unknown end stays possible at any distance. One lost after a separation leaves the boundary before it alone.
        self::assertPresence(
            null,
            true,
            [
                self::closedSpan(AnalyticsPresenceBoundary::FIRST, AnalyticsPresenceEnd::CLOSED, 0, 1000),
                self::uncertainSpan(AnalyticsPresenceBoundary::SEPARATE, 100_000, 101_000, null),
                self::closedSpan(AnalyticsPresenceBoundary::UNDECIDED, AnalyticsPresenceEnd::CLOSED, 200_000, 201_000),
                self::closedSpan(AnalyticsPresenceBoundary::UNDECIDED, AnalyticsPresenceEnd::PROVISIONAL, self::MIDNIGHT, self::MIDNIGHT + 1000),
            ],
            self::closed(1, 0, 1000),
            self::unknown(2, 100_000, 101_000),
            self::closed(3, 200_000, 201_000),
            self::closed(4, self::MIDNIGHT, self::MIDNIGHT + 1000),
        );
    }

    public function testTheAnswerDependsOnTheFactsAloneAndFollowsTheirRefinement(): void
    {
        $lostSpan = self::uncertainSpan(AnalyticsPresenceBoundary::FIRST, 0, 1000, 200_000);

        // Two equal openings, one of them lost, two tabs that touch and a last one: every order, with the ids dealt anew in each.
        foreach (self::orders([
            [0, 1000, null, AnalyticsWsConnectionState::Incomplete, true, 200_000],
            [0, 0, 500, AnalyticsWsConnectionState::Closed, false, null],
            [100_000, 100_000, 101_000, AnalyticsWsConnectionState::Closed, false, null],
            [101_000, 101_000, 102_000, AnalyticsWsConnectionState::Closed, false, null],
            [170_000, 170_000, 171_000, AnalyticsWsConnectionState::Closed, false, null],
        ]) as $order) {
            $connections = [];
            foreach ($order as $index => $facts) {
                $connections[] = self::evidence($index + 1, ...$facts);
            }
            self::assertPresence(
                null,
                true,
                [
                    $lostSpan,
                    self::closedSpan(AnalyticsPresenceBoundary::UNDECIDED, AnalyticsPresenceEnd::CLOSED, 100_000, 102_000),
                    self::closedSpan(AnalyticsPresenceBoundary::UNDECIDED, AnalyticsPresenceEnd::PROVISIONAL, 170_000, 171_000),
                ],
                ...$connections,
            );
        }

        // The close of the first tab is loaded late, at one moment or another. It decides both boundaries,
        // and the first facts given again still get the first answer.
        $lost = self::incomplete(1, 0, 1000, 200_000);
        $undecided = [
            $lostSpan,
            self::closedSpan(AnalyticsPresenceBoundary::UNDECIDED, AnalyticsPresenceEnd::CLOSED, 100_000, 101_000),
            self::closedSpan(AnalyticsPresenceBoundary::UNDECIDED, AnalyticsPresenceEnd::PROVISIONAL, 170_000, 171_000),
        ];
        foreach ([
            [$lost, $undecided],
            [$lost, $undecided],
            [
                self::closedLate(1, 0, 1000, 39_999, 200_000),
                [
                    self::closedSpan(AnalyticsPresenceBoundary::FIRST, AnalyticsPresenceEnd::CLOSED, 0, 39_999),
                    self::closedSpan(AnalyticsPresenceBoundary::SEPARATE, AnalyticsPresenceEnd::CLOSED, 100_000, 101_000),
                    self::closedSpan(AnalyticsPresenceBoundary::SEPARATE, AnalyticsPresenceEnd::PROVISIONAL, 170_000, 171_000),
                ],
            ],
            [
                self::closedLate(1, 0, 1000, 40_000, 200_000),
                [
                    self::closedSpan(
                        AnalyticsPresenceBoundary::FIRST,
                        AnalyticsPresenceEnd::CLOSED,
                        0,
                        101_000,
                        self::closedPart(0, 40_000),
                        self::closedPart(100_000, 101_000),
                    ),
                    self::closedSpan(AnalyticsPresenceBoundary::SEPARATE, AnalyticsPresenceEnd::PROVISIONAL, 170_000, 171_000),
                ],
            ],
            [
                self::closedLate(1, 0, 1000, 120_000, 200_000),
                [
                    self::closedSpan(
                        AnalyticsPresenceBoundary::FIRST,
                        AnalyticsPresenceEnd::PROVISIONAL,
                        0,
                        171_000,
                        self::closedPart(0, 120_000),
                        self::closedPart(170_000, 171_000),
                    ),
                ],
            ],
            [$lost, $undecided],
        ] as [$first, $spans]) {
            self::assertPresence(
                null,
                $first === $lost,
                $spans,
                $first,
                self::closed(2, 100_000, 101_000),
                self::closed(3, 170_000, 171_000),
            );
        }
    }

    /**
     * One calculator answers every case, so an answer kept between calls would show in a later one.
     *
     * @param ?int $coveredThroughTs Inclusive settled moment
     * @param bool $incomplete Expected mark of the whole timeline
     * @param list<array<int, mixed>> $spans Expected spans
     * @param AnalyticsWsConnectionEvidence ...$connections Evidence of the session
     */
    private static function assertPresence(
        ?int $coveredThroughTs,
        bool $incomplete,
        array $spans,
        AnalyticsWsConnectionEvidence ...$connections,
    ): void {
        static $calculator = new AnalyticsPresenceCalculator();
        $expected = [self::SESSION_ID, $coveredThroughTs, $incomplete, count($spans), $spans];
        foreach ([$connections, array_reverse($connections)] as $evidence) {
            self::assertSame($expected, self::facts($calculator->calculate(self::SESSION_ID, $coveredThroughTs, ...$evidence)));
        }
    }

    /**
     * Spells a timeline out as scalars, so that a missing moment and the moment 0 stay different.
     *
     * @return array<int, mixed> Session, settled moment, mark, number of spans and the spans
     */
    private static function facts(AnalyticsPresenceTimeline $timeline): array
    {
        $spans = [];
        foreach ($timeline as $span) {
            $parts = [];
            foreach ($span as $part) {
                $parts[] = [
                    $part->startedTs,
                    $part->lastPresentTs,
                    $part->endedByTs,
                    $part->closedTs,
                    $part->live,
                    $part->incomplete,
                ];
            }
            self::assertCount(count($parts), $span);
            $spans[] = [
                $span->boundary,
                $span->end,
                $span->startedTs,
                $span->lastPresentTs,
                $span->endedByTs,
                $span->closedTs,
                $span->incomplete,
                $parts,
            ];
        }

        return [$timeline->browserSessionId, $timeline->coveredThroughTs, $timeline->incomplete, count($timeline), $spans];
    }

    /**
     * @param array<int, mixed> ...$parts Expected parts, one over the whole span when none is given
     * @return array<int, mixed> Expected span with an exact end and a complete history
     */
    private static function closedSpan(
        AnalyticsPresenceBoundary $boundary,
        AnalyticsPresenceEnd $end,
        int $startedTs,
        int $closedTs,
        array ...$parts,
    ): array {
        return [
            $boundary,
            $end,
            $startedTs,
            $closedTs,
            $closedTs,
            $closedTs,
            false,
            $parts === [] ? [self::closedPart($startedTs, $closedTs)] : $parts,
        ];
    }

    /** @return array<int, mixed> Expected part with an exact end and a complete history */
    private static function closedPart(int $startedTs, int $closedTs): array
    {
        return [$startedTs, $closedTs, $closedTs, $closedTs, false, false];
    }

    /**
     * @param array<int, mixed> ...$parts Expected parts, one over the whole span when none is given
     * @return array<int, mixed> Expected span of an incomplete history without an exact end
     */
    private static function uncertainSpan(
        AnalyticsPresenceBoundary $boundary,
        int $startedTs,
        int $lastPresentTs,
        ?int $endedByTs,
        array ...$parts,
    ): array {
        return [
            $boundary,
            AnalyticsPresenceEnd::UNCERTAIN,
            $startedTs,
            $lastPresentTs,
            $endedByTs,
            null,
            true,
            $parts === [] ? [[$startedTs, $lastPresentTs, $endedByTs, null, false, true]] : $parts,
        ];
    }

    /**
     * @param list<list<mixed>> $rows Rows to put in every order
     * @return iterable<list<list<mixed>>> All orders of the rows
     */
    private static function orders(array $rows): iterable
    {
        if (count($rows) < 2) {
            yield $rows;
            return;
        }
        foreach ($rows as $index => $row) {
            $others = $rows;
            array_splice($others, $index, 1);
            foreach (self::orders($others) as $order) {
                yield [$row, ...$order];
            }
        }
    }

    /** A connection whose close is recorded and whose last other sign of presence is its opening. */
    private static function closed(int $id, int $openedTs, int $closedTs, bool $incomplete = false): AnalyticsWsConnectionEvidence
    {
        return self::evidence($id, $openedTs, $openedTs, $closedTs, AnalyticsWsConnectionState::Closed, $incomplete);
    }

    /** A connection whose close is recorded beside the later end of its launch. */
    private static function closedLate(
        int $id,
        int $openedTs,
        int $lastPresentTs,
        int $closedTs,
        int $endedByTs,
    ): AnalyticsWsConnectionEvidence {
        return self::evidence($id, $openedTs, $lastPresentTs, $closedTs, AnalyticsWsConnectionState::Closed, false, $endedByTs);
    }

    /** A connection without a close whose launch has ended. */
    private static function incomplete(int $id, int $openedTs, ?int $lastPresentTs, int $endedByTs): AnalyticsWsConnectionEvidence
    {
        return self::evidence($id, $openedTs, $lastPresentTs, null, AnalyticsWsConnectionState::Incomplete, true, $endedByTs);
    }

    /** A connection the registry holds now. */
    private static function live(int $id, int $openedTs, int $lastPresentTs): AnalyticsWsConnectionEvidence
    {
        return self::evidence($id, $openedTs, $lastPresentTs, null, AnalyticsWsConnectionState::Live, false);
    }

    /** A connection that neither proves to live nor to have ended. */
    private static function unknown(int $id, int $openedTs, ?int $lastPresentTs): AnalyticsWsConnectionEvidence
    {
        return self::evidence($id, $openedTs, $lastPresentTs, null, AnalyticsWsConnectionState::Unknown, true);
    }

    /** A close whose opening is not loaded. */
    private static function unopened(int $id, int $closedTs): AnalyticsWsConnectionEvidence
    {
        return self::evidence($id, null, null, $closedTs, AnalyticsWsConnectionState::Closed, true);
    }

    private static function evidence(
        int $id,
        ?int $openedTs,
        ?int $lastPresentTs,
        ?int $closedTs,
        AnalyticsWsConnectionState $state,
        bool $incomplete,
        ?int $endedByTs = null,
    ): AnalyticsWsConnectionEvidence {
        return new AnalyticsWsConnectionEvidence($id, $openedTs, $lastPresentTs, $closedTs, $endedByTs, $state, $incomplete);
    }
}
