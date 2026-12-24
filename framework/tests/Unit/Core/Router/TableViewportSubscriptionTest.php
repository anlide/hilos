<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\Router;

use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Router\TableViewportSubscription;
use Hilos\Core\Table\DTO\TableAnchorDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\DTO\TableWindowFrameDTO;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for what a viewport descriptor knows about the edges of its set, and what it still knows once its count has
 * stopped at a ceiling, and for the two ways it compares a delivered row: whole, and cut down to what the tab draws.
 *
 * A window whose source reported its frame reads both edges off it (HIL-1037); the cases without a frame are the
 * fallback reading every window used before, and they stay as its guard.
 *
 * The words a window travels with - whether rows of the set stand before it and after it - are read off the same
 * memory in a fixed order of sources, and the cases here give two sources different answers wherever the order
 * between them is what is being held.
 */
final class TableViewportSubscriptionTest extends TestCase
{
    private const int PAGE_SIZE = 20;

    public function testAWindowStartsOutTrustingItsCount(): void
    {
        $this->assertTrue(new TableViewportSubscription(tableKey: 'deliveries')->totalExact());
    }

    public function testTheLastNumberedPageOfAnExactCountReachesTheEnd(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE, pageIndex: 2);
        $viewport->recordWindow(self::windowOf(['a', 'b']), 42, true);

        $this->assertTrue($viewport->reachesEnd());
    }

    public function testANumberedPageOfACountStoppedAtItsCeilingReachesNoEnd(): void
    {
        // The same window under the same numbers, told only that the count stopped early: the end
        // of the set is not at the ceiling, so answering yes off it would end every larger set at 500.
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE, pageIndex: 24);
        $viewport->recordWindow(self::windowOf(['a', 'b']), TableConstants::COUNT_CEILING, false);

        $this->assertFalse($viewport->totalExact());
        $this->assertFalse($viewport->reachesEnd());
    }

    public function testAnAnchoredWindowStillReadsItsOwnSizeWhenTheCountStoppedEarly(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE);
        $viewport->recordWindow(self::windowOf(['a', 'b']), TableConstants::COUNT_CEILING, false);

        $this->assertTrue($viewport->reachesEnd());
    }

    public function testAWindowWithNoLimitReachesTheStart(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'deliveries');
        $viewport->recordWindow(self::windowOf(['a', 'b']), 2, true);

        $this->assertTrue($viewport->reachesStart());
    }

    public function testOnlyTheFirstNumberedPageReachesTheStart(): void
    {
        // Page zero is the start however far the count got, so a count stopped at its ceiling changes nothing here.
        $first = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE, pageIndex: 0);
        $first->recordWindow(self::windowOf(['a', 'b']), TableConstants::COUNT_CEILING, false);
        $second = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE, pageIndex: 1);
        $second->recordWindow(self::windowOf(['a', 'b']), 42, true);

        $this->assertTrue($first->reachesStart());
        $this->assertFalse($second->reachesStart());
    }

    public function testAWindowPagedBackReachesTheStartOnlyWhenItRanShort(): void
    {
        $short = new TableViewportSubscription(
            tableKey: 'deliveries',
            limit: self::PAGE_SIZE,
            anchor: new TableAnchorDTO(['id' => 7]),
            anchorDirection: TableAnchorDirection::Before,
        );
        $short->recordWindow(self::windowOf(['a', 'b']), 42, true);
        $full = new TableViewportSubscription(
            tableKey: 'deliveries',
            limit: 2,
            anchor: new TableAnchorDTO(['id' => 7]),
            anchorDirection: TableAnchorDirection::Before,
        );
        $full->recordWindow(self::windowOf(['a', 'b']), 42, true);

        $this->assertTrue($short->reachesStart());
        $this->assertFalse($full->reachesStart());
    }

    public function testAWindowAskedForwardReachesTheStartOnlyFromTheEdgeOfTheSet(): void
    {
        $fromEdge = new TableViewportSubscription(tableKey: 'deliveries', limit: 2);
        $fromEdge->recordWindow(self::windowOf(['a', 'b']), 42, true);
        $fromAnchor = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE, anchor: new TableAnchorDTO(['id' => 7]));
        $fromAnchor->recordWindow(self::windowOf(['a', 'b']), 42, true);

        $this->assertTrue($fromEdge->reachesStart());
        $this->assertFalse($fromAnchor->reachesStart());
    }

    public function testRemovingARowFromAFullAnchoredWindowDoesNotMakeItReachTheEnd(): void
    {
        $viewport = new TableViewportSubscription(
            tableKey: 'deliveries',
            limit: 3,
            anchor: new TableAnchorDTO(['id' => 7]),
        );
        $viewport->recordWindow(self::windowOf(['a', 'b', 'c']), 42, true);

        $this->assertFalse($viewport->reachesEnd());

        $viewport->forgetRow('a');

        $this->assertFalse($viewport->reachesEnd());
    }

    public function testRemovingARowFromAFullWindowPagedBackDoesNotMakeItReachTheStart(): void
    {
        $viewport = new TableViewportSubscription(
            tableKey: 'deliveries',
            limit: 3,
            anchor: new TableAnchorDTO(['id' => 7]),
            anchorDirection: TableAnchorDirection::Before,
        );
        $viewport->recordWindow(self::windowOf(['a', 'b', 'c']), 42, true);

        $this->assertFalse($viewport->reachesStart());

        $viewport->forgetRow('a');

        $this->assertFalse($viewport->reachesStart());
    }

    public function testAppendingToAShortAnchoredWindowDoesNotTakeAwayTheEnd(): void
    {
        $viewport = new TableViewportSubscription(
            tableKey: 'deliveries',
            limit: 3,
            anchor: new TableAnchorDTO(['id' => 7]),
        );
        $viewport->recordWindow(self::windowOf(['a', 'b']), 2, true);

        $this->assertTrue($viewport->reachesEnd());

        $viewport->recordRow('c', self::windowOf(['c'])['c']);

        $this->assertTrue($viewport->reachesEnd());
    }

    public function testRemovingFromAShortAnchoredWindowDoesNotTakeAwayTheEnd(): void
    {
        $viewport = new TableViewportSubscription(
            tableKey: 'deliveries',
            limit: 3,
            anchor: new TableAnchorDTO(['id' => 7]),
        );
        $viewport->recordWindow(self::windowOf(['a', 'b']), 2, true);

        $this->assertTrue($viewport->reachesEnd());

        $viewport->forgetRow('a');

        $this->assertTrue($viewport->reachesEnd());
    }

    public function testRebuildingAWindowReplacesWhetherItReachedTheEnd(): void
    {
        $viewport = new TableViewportSubscription(
            tableKey: 'deliveries',
            limit: 3,
            anchor: new TableAnchorDTO(['id' => 7]),
        );
        $viewport->recordWindow(self::windowOf(['a', 'b']), 2, true);

        $this->assertTrue($viewport->reachesEnd());

        $viewport->recordWindow(self::windowOf(['a', 'b', 'c']), 42, true);

        $this->assertFalse($viewport->reachesEnd());
    }

    public function testDeclaringRenderedFieldsCarriesWhetherTheWindowReachedTheEnd(): void
    {
        $viewport = new TableViewportSubscription(
            tableKey: 'deliveries',
            limit: 3,
            anchor: new TableAnchorDTO(['id' => 7]),
        );
        $viewport->recordWindow(self::windowOf(['a', 'b', 'c']), 42, true);
        $viewport->forgetRow('a');

        $declared = $viewport->withRendered(['label'], []);

        $this->assertFalse($declared->reachesEnd());
    }

    public function testANumberedPageReadsItsEndFromTheLiveRowsAndTotal(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: 3, pageIndex: 2);
        $viewport->recordWindow(self::windowOf(['a', 'b', 'c']), 9, true);

        $this->assertTrue($viewport->reachesEnd());

        $viewport->recordRow('d', self::windowOf(['d'])['d']);
        $viewport->recordTotal(10, true);

        $this->assertTrue($viewport->reachesEnd());
    }

    public function testRecordingANewTotalCarriesTheWordOnItAlong(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE);
        $viewport->recordWindow(self::windowOf(['a']), 3, true);
        $viewport->recordTotal(TableConstants::COUNT_CEILING, false);

        $this->assertSame(TableConstants::COUNT_CEILING, $viewport->totalCount());
        $this->assertFalse($viewport->totalExact());
    }

    public function testAnAnchoredWindowInTheMiddleOfTheSetReadsBothEdgesOffItsFrame(): void
    {
        $anchor = new TableAnchorDTO(['id' => 7]);
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: 3, anchor: $anchor);
        $viewport->recordWindow(
            self::windowOf(['a', 'b']),
            42,
            true,
            frame: new TableWindowFrameDTO($anchor, new TableAnchorDTO(['id' => 11])),
        );

        // The build came back short, which read alone says the set ends here; the frame says a
        // row stands right after it.
        $this->assertFalse($viewport->reachesStart());
        $this->assertFalse($viewport->reachesEnd());
    }

    public function testAWindowFramedByNothingOnASideHoldsThatEdge(): void
    {
        $viewport = new TableViewportSubscription(
            tableKey: 'deliveries',
            limit: 3,
            anchor: new TableAnchorDTO(['id' => 7]),
            anchorDirection: TableAnchorDirection::Before,
        );
        $viewport->recordWindow(
            self::windowOf(['a', 'b', 'c']),
            42,
            true,
            frame: new TableWindowFrameDTO(null, new TableAnchorDTO(['id' => 7])),
        );

        // A full window paged back is not recognized as the start by its size; the frame knows.
        $this->assertTrue($viewport->reachesStart());
        $this->assertFalse($viewport->reachesEnd());
    }

    public function testANumberedPagePastTheCountCeilingReadsItsEndOffItsFrame(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE, pageIndex: 24);
        $viewport->recordWindow(
            self::windowOf(['a', 'b']),
            TableConstants::COUNT_CEILING,
            false,
            frame: new TableWindowFrameDTO(new TableAnchorDTO(['id' => 480]), null),
        );

        $this->assertTrue($viewport->reachesEnd());
        $this->assertFalse($viewport->reachesStart());
    }

    public function testAFramedWindowThatLostARowKeepsItsEdges(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: 3, pageIndex: 1);
        $viewport->recordWindow(
            self::windowOf(['a', 'b', 'c']),
            42,
            true,
            frame: new TableWindowFrameDTO(new TableAnchorDTO(['id' => 3]), new TableAnchorDTO(['id' => 7])),
        );

        $viewport->forgetRow('c');

        $this->assertFalse($viewport->reachesStart());
        $this->assertFalse($viewport->reachesEnd());
    }

    public function testAWindowRecordedWithoutAFrameReadsItsEdgesAsBefore(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE, pageIndex: 2);
        $viewport->recordWindow(self::windowOf(['a', 'b']), 42, true);

        $this->assertNull($viewport->frame());
        $this->assertTrue($viewport->reachesEnd());
        $this->assertFalse($viewport->reachesStart());
    }

    public function testDeclaringRenderedFieldsCarriesTheFrame(): void
    {
        $frame = new TableWindowFrameDTO(new TableAnchorDTO(['id' => 3]), null);
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: 3, pageIndex: 1);
        $viewport->recordWindow(self::windowOf(['a']), 4, true, frame: $frame);

        $declared = $viewport->withRendered(['label'], []);

        $this->assertSame($frame, $declared->frame());
    }

    public function testRebuildingAWindowReplacesItsFrame(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: 3, pageIndex: 1);
        $viewport->recordWindow(
            self::windowOf(['a']),
            4,
            true,
            frame: new TableWindowFrameDTO(new TableAnchorDTO(['id' => 3]), null),
        );

        $viewport->recordWindow(self::windowOf(['a', 'b', 'c']), 9, true);

        $this->assertNull($viewport->frame());
    }

    public function testAWindowOverAnEmptySetHasNoRowOnEitherSide(): void
    {
        // The address alone would say rows stand before the fourth page; the set has none at all.
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE, pageIndex: 3);
        $viewport->recordWindow([], 0, true, rowsBefore: 60);

        $this->assertFalse($viewport->windowHasRowsBefore());
        $this->assertFalse($viewport->windowHasRowsAfter());
    }

    /**
     * @param ?TableAnchorDTO $anchor Place the empty window was asked from
     * @param TableAnchorDirection $direction Side of that place it was asked on
     * @param ?int $pageIndex Numbered page it jumped to instead
     * @param ?int $rowsBefore Rows the build reported before the window
     * @param bool $before Whether rows stand before the window
     * @param bool $after Whether rows stand after the window
     */
    #[DataProvider('windowsBuiltEmptyOverRows')]
    public function testAWindowBuiltEmptyOverRowsIsReadOffItsAddress(
        ?TableAnchorDTO $anchor,
        TableAnchorDirection $direction,
        ?int $pageIndex,
        ?int $rowsBefore,
        bool $before,
        bool $after,
    ): void {
        $viewport = new TableViewportSubscription(
            tableKey: 'deliveries',
            limit: self::PAGE_SIZE,
            anchor: $anchor,
            anchorDirection: $direction,
            pageIndex: $pageIndex,
        );
        $viewport->recordWindow([], 5, true, rowsBefore: $rowsBefore);

        $this->assertSame($before, $viewport->windowHasRowsBefore());
        $this->assertSame($after, $viewport->windowHasRowsAfter());
    }

    /**
     * @return array<string, array{?TableAnchorDTO, TableAnchorDirection, ?int, ?int, bool, bool}> Addresses of a
     *     window that came back empty over a set of five rows, with the words each one leaves
     */
    public static function windowsBuiltEmptyOverRows(): array
    {
        $place = new TableAnchorDTO(['id' => 7]);

        return [
            'asked forward from a place' => [$place, TableAnchorDirection::After, null, 5, true, false],
            'asked back from a place' => [$place, TableAnchorDirection::Before, null, 0, false, true],
            'a numbered page past the first' => [null, TableAnchorDirection::After, 2, 40, true, false],
            // The count alone - no row before the window, none in it, five in the set - would say rows follow.
            'the first numbered page' => [null, TableAnchorDirection::After, 0, 0, false, false],
            'the start of the set' => [null, TableAnchorDirection::After, null, 0, false, false],
        ];
    }

    public function testAFramedWindowReadsItsWordsOffTheFrameAndNotOffTheCount(): void
    {
        // The count says the opposite on both sides: three rows before the window, and three plus two is all five.
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE, pageIndex: 1);
        $viewport->recordWindow(
            self::windowOf(['a', 'b']),
            5,
            true,
            frame: new TableWindowFrameDTO(null, new TableAnchorDTO(['id' => 11])),
            rowsBefore: 3,
        );

        $this->assertFalse($viewport->windowHasRowsBefore());
        $this->assertTrue($viewport->windowHasRowsAfter());
    }

    public function testAWindowWithoutAFrameReadsItsWordsOffAnExactCountAndItsPlace(): void
    {
        $middle = new TableViewportSubscription(tableKey: 'deliveries', limit: 3, pageIndex: 1);
        $middle->recordWindow(self::windowOf(['a', 'b', 'c']), 7, true, rowsBefore: 3);
        $last = new TableViewportSubscription(tableKey: 'deliveries', limit: 3, pageIndex: 2);
        $last->recordWindow(self::windowOf(['a']), 7, true, rowsBefore: 6);

        $this->assertTrue($middle->windowHasRowsBefore());
        $this->assertTrue($middle->windowHasRowsAfter());
        $this->assertTrue($last->windowHasRowsBefore());
        $this->assertFalse($last->windowHasRowsAfter());
    }

    public function testAFullLastPageAskedForwardSaysNoRowsFollowByItsCount(): void
    {
        // Read off its address and size, a full window asked forward cannot tell the last page from the middle.
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: 3, anchor: new TableAnchorDTO(['id' => 7]));
        $viewport->recordWindow(self::windowOf(['a', 'b', 'c']), 9, true, rowsBefore: 6);

        $this->assertFalse($viewport->reachesEnd());
        $this->assertFalse($viewport->windowHasRowsAfter());
        $this->assertTrue($viewport->windowHasRowsBefore());
    }

    public function testAFullFirstPageAskedBackSaysNoRowsStandBeforeItByItsCount(): void
    {
        $viewport = new TableViewportSubscription(
            tableKey: 'deliveries',
            limit: 3,
            anchor: new TableAnchorDTO(['id' => 7]),
            anchorDirection: TableAnchorDirection::Before,
        );
        $viewport->recordWindow(self::windowOf(['a', 'b', 'c']), 9, true, rowsBefore: 0);

        $this->assertFalse($viewport->reachesStart());
        $this->assertFalse($viewport->windowHasRowsBefore());
        $this->assertTrue($viewport->windowHasRowsAfter());
    }

    public function testAWindowWithNeitherFrameNorExactCountFallsBackOnWhetherItHoldsTheEdges(): void
    {
        $numbered = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE, pageIndex: 24);
        $numbered->recordWindow(self::windowOf(['a', 'b']), TableConstants::COUNT_CEILING, false);
        $shortForward = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE, anchor: new TableAnchorDTO(['id' => 7]));
        $shortForward->recordWindow(self::windowOf(['a', 'b']), TableConstants::COUNT_CEILING, false);
        $fullFromEdge = new TableViewportSubscription(tableKey: 'deliveries', limit: 2);
        $fullFromEdge->recordWindow(self::windowOf(['a', 'b']), TableConstants::COUNT_CEILING, false);

        // A numbered page past the ceiling knows no end, so it cannot say that nothing follows.
        $this->assertTrue($numbered->windowHasRowsBefore());
        $this->assertTrue($numbered->windowHasRowsAfter());
        $this->assertTrue($shortForward->windowHasRowsBefore());
        $this->assertFalse($shortForward->windowHasRowsAfter());
        $this->assertFalse($fullFromEdge->windowHasRowsBefore());
        $this->assertTrue($fullFromEdge->windowHasRowsAfter());
    }

    public function testAnExactCountWithoutThePlaceOfTheWindowFallsBackToo(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: 2, anchor: new TableAnchorDTO(['id' => 7]));
        $viewport->recordWindow(self::windowOf(['a', 'b']), 42, true);

        $this->assertTrue($viewport->windowHasRowsBefore());
        $this->assertTrue($viewport->windowHasRowsAfter());
    }

    public function testAWindowWithNoLimitHoldsItsSetAndHasNoRowOnEitherSide(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'deliveries');
        $viewport->recordWindow(self::windowOf(['a', 'b']), 2, true);

        $this->assertFalse($viewport->windowHasRowsBefore());
        $this->assertFalse($viewport->windowHasRowsAfter());
    }

    public function testACopyTakesTheBuildAndTheWindowTakesItOverLater(): void
    {
        $frame = new TableWindowFrameDTO(new TableAnchorDTO(['id' => 3]), null);
        $place = new TableAnchorDTO(['id' => 4]);
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: 3, pageIndex: 1, rendered: ['label']);
        $viewport->recordWindow(self::windowOf(['old']), 1, true);

        $built = clone $viewport;
        $built->recordWindow(self::windowOf(['a', 'b']), 5, true, ['a' => $place, 'b' => null], $frame, 3);

        // The build is on the copy only: the window still answers by what it was given before.
        $this->assertSame(['old'], $viewport->rowIds());
        $this->assertSame(1, $viewport->totalCount());
        $this->assertTrue($built->windowHasRowsBefore());
        $this->assertFalse($built->windowHasRowsAfter());
        $this->assertTrue($built->isSameWindow($viewport));

        $viewport->adoptRecord($built);

        $this->assertSame(['a', 'b'], $viewport->rowIds());
        $this->assertSame(5, $viewport->totalCount());
        $this->assertTrue($viewport->totalExact());
        $this->assertSame($frame, $viewport->frame());
        $this->assertSame($place, $viewport->firstAnchor());
        $this->assertTrue($viewport->matchesRow('a', self::windowOf(['a'])['a']));
        $this->assertTrue($viewport->matchesRenderedRow('b', self::windowOf(['b'])['b']));
        $this->assertFalse($viewport->hasRow('old'));
        $this->assertTrue($viewport->windowHasRowsBefore());
        $this->assertFalse($viewport->windowHasRowsAfter());
    }

    public function testAWindowWithNoOrderCountsARowPastItsPageAsRowsAfterIt(): void
    {
        $first = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE);
        $first->recordWindow(self::windowOf(['a']), 20, true, rowsBefore: 0);
        $second = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE, pageIndex: 1);
        $second->recordWindow(self::windowOf(['a']), 40, true, rowsBefore: 20);

        // A set that fits the window has no page after it; the twenty-first row is one.
        $this->assertFalse($first->hasRowsAfterByCount(20, true));
        $this->assertTrue($first->hasRowsAfterByCount(21, true));
        $this->assertFalse($second->hasRowsAfterByCount(40, true));
        $this->assertTrue($second->hasRowsAfterByCount(41, true));
    }

    public function testTheCountSaysNothingOfRowsAfterAWindowItCannotCountPagesFor(): void
    {
        $ordered = new TableViewportSubscription(
            tableKey: 'deliveries',
            sort: TableSortOrderDTO::of(new TableSortDTO('id', TableConstants::ORDER_ASC)),
            limit: self::PAGE_SIZE,
        );
        $ordered->recordWindow(self::windowOf(['a']), 21, true, rowsBefore: 0);
        $unlimited = new TableViewportSubscription(tableKey: 'deliveries');
        $unlimited->recordWindow(self::windowOf(['a']), 21, true, rowsBefore: 0);
        $unplaced = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE);
        $unplaced->recordWindow(self::windowOf(['a']), 21, true);
        $placed = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE);
        $placed->recordWindow(self::windowOf(['a']), 21, true, rowsBefore: 0);

        $this->assertNull($ordered->hasRowsAfterByCount(21, true));
        $this->assertNull($unlimited->hasRowsAfterByCount(21, true));
        $this->assertNull($unplaced->hasRowsAfterByCount(21, true));
        $this->assertNull($placed->hasRowsAfterByCount(TableConstants::COUNT_CEILING, false));
        $this->assertNull($placed->hasRowsAfterByCount(0, true));
    }

    public function testBuildingAWindowWithNoOrderRecordsTheWordItsCountWouldBring(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: 2);
        $viewport->recordWindow(self::windowOf(['a', 'b']), 3, true, rowsBefore: 0);

        $this->assertTrue($viewport->hasRowsAfter());

        // The page past the end of the set is built empty, and the count still answers for it.
        $pastTheEnd = new TableViewportSubscription(tableKey: 'deliveries', limit: 2, pageIndex: 2);
        $pastTheEnd->recordWindow([], 3, true, rowsBefore: 4);

        $this->assertFalse($pastTheEnd->hasRowsAfter());
    }

    public function testDeclaringRenderedFieldsCarriesThePlaceOfTheWindow(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'deliveries', limit: self::PAGE_SIZE);
        $viewport->recordWindow(self::windowOf(['a']), 20, true, rowsBefore: 0);

        $declared = $viewport->withRendered(['label'], []);

        // Without the place the count could not say anything of a window with no order.
        $this->assertTrue($declared->hasRowsAfterByCount(21, true));
    }

    public function testTheEdgesFollowAShownRowThatMovedToTheTail(): void
    {
        [$ann, $bob, $cid] = [new TableAnchorDTO(['name' => 'Ann']), new TableAnchorDTO(['name' => 'Bob']), new TableAnchorDTO(['name' => 'Cid'])];
        $viewport = new TableViewportSubscription(tableKey: 'users', limit: self::PAGE_SIZE);
        $viewport->recordWindow(self::windowOf(['a', 'b', 'c']), 3, true, ['a' => $ann, 'b' => $bob, 'c' => $cid]);

        $renamed = new TableAnchorDTO(['name' => 'Zoe']);
        $viewport->recordRow('a', self::windowOf(['a'])['a'], $renamed, position: 2);

        $this->assertSame(['b', 'c', 'a'], $viewport->rowIds());
        $this->assertSame($bob, $viewport->firstAnchor());
        $this->assertSame($renamed, $viewport->lastAnchor());
    }

    public function testTheEdgesOfAWindowThatLostItsOutermostRowsAreTheRowsLeft(): void
    {
        [$ann, $bob, $cid, $dan] = [
            new TableAnchorDTO(['name' => 'Ann']),
            new TableAnchorDTO(['name' => 'Bob']),
            new TableAnchorDTO(['name' => 'Cid']),
            new TableAnchorDTO(['name' => 'Dan']),
        ];
        $viewport = new TableViewportSubscription(tableKey: 'users', limit: self::PAGE_SIZE);
        $viewport->recordWindow(self::windowOf(['a', 'b', 'c', 'd']), 4, true, ['a' => $ann, 'b' => $bob, 'c' => $cid, 'd' => $dan]);

        $viewport->forgetRow('a');
        $viewport->forgetRow('d');

        $this->assertSame($bob, $viewport->firstAnchor());
        $this->assertSame($cid, $viewport->lastAnchor());

        $viewport->forgetRow('b');
        $viewport->forgetRow('c');

        $this->assertNull($viewport->firstAnchor());
        $this->assertNull($viewport->lastAnchor());
    }

    public function testAWindowDeclaringNoDrawnFieldsComparesTheRowWhole(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'users');
        $viewport->recordWindow(['7' => self::userRow(false, 'Ann')], 1, true);

        $this->assertTrue($viewport->matchesRenderedRow('7', self::userRow(false, 'Ann')));
        $this->assertFalse($viewport->matchesRenderedRow('7', self::userRow(true, 'Ann')));
    }

    public function testARowThatChangedOnlyInAnUndrawnFieldDrawsTheSame(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'users', rendered: ['id', 'name', 'presence']);
        $viewport->recordWindow(['7' => self::userRow(false, 'Ann')], 1, true);

        // The whole row did change, and that answer is untouched: only the drawn part matches.
        $this->assertFalse($viewport->matchesRow('7', self::userRow(true, 'Ann')));
        $this->assertTrue($viewport->matchesRenderedRow('7', self::userRow(true, 'Ann')));
    }

    public function testARowThatChangedInADrawnFieldDoesNotDrawTheSame(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'users', rendered: ['id', 'name', 'presence']);
        $viewport->recordWindow(['7' => self::userRow(false, 'Ann')], 1, true);

        $this->assertFalse($viewport->matchesRenderedRow('7', self::userRow(false, 'Anna')));
    }

    public function testAFieldDrawnFromAnySlotIsComparedInEverySlot(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'users', rendered: ['id', 'name', 'presence']);
        $viewport->recordWindow(['7' => self::userRow(false, 'Ann')], 1, true);

        $this->assertFalse($viewport->matchesRenderedRow('7', self::userRow(false, 'Ann', 'offline')));
    }

    public function testTheOrderTheFieldsAreDeclaredInDoesNotMatter(): void
    {
        // Declared in reverse of the order the row carries them: the cut keeps the row's order, so
        // a column moved in the declaration does not read as a change of every row.
        $declared = new TableViewportSubscription(tableKey: 'users', rendered: ['presence', 'name', 'id']);
        $declared->recordRow('7', self::userRow(false, 'Ann'));

        $this->assertTrue($declared->matchesRenderedRow('7', self::userRow(true, 'Ann')));
    }

    public function testASlotThatIsNotARecordIsComparedWhole(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'users', rendered: ['id']);
        $viewport->recordRow('7', [PagePayload::rowKey => '7', PagePayload::slots => ['tags' => ['a', 'b']]]);

        // A list names no fields, so there is nothing to cut it down to.
        $this->assertFalse($viewport->matchesRenderedRow('7', [PagePayload::rowKey => '7', PagePayload::slots => ['tags' => ['a']]]));
    }

    public function testAForgottenRowNeverDrawsTheSame(): void
    {
        $viewport = new TableViewportSubscription(tableKey: 'users', rendered: ['id', 'name']);
        $viewport->recordRow('7', self::userRow(false, 'Ann'));
        $viewport->forgetRow('7');

        $this->assertFalse($viewport->matchesRenderedRow('7', self::userRow(false, 'Ann')));
    }

    public function testAWindowServedBeforeItsFieldsWereDeclaredLearnsThemAfterwards(): void
    {
        // The cold entry: served from the table's declaration, before the tab could say what it draws.
        $cold = new TableViewportSubscription(tableKey: 'users', limit: 10);
        $cold->recordWindow(['7' => self::userRow(false, 'Ann')], 1, true);

        $declared = $cold->withRendered(['id', 'name', 'presence'], ['7' => self::userRow(false, 'Ann')]);

        $this->assertSame(['id', 'name', 'presence'], $declared->rendered);
        $this->assertTrue($declared->matchesRenderedRow('7', self::userRow(true, 'Ann')));
        $this->assertFalse($declared->matchesRenderedRow('7', self::userRow(true, 'Anna')));
    }

    public function testTheDeclaredWindowIsStillTheWindowThatWasDelivered(): void
    {
        $first = new TableAnchorDTO(['name' => 'Ann', 'id' => 7]);
        $last = new TableAnchorDTO(['name' => 'Bob', 'id' => 8]);
        $cold = new TableViewportSubscription(tableKey: 'users', filter: ['search' => 'a'], limit: 2, pageIndex: 3);
        $cold->recordWindow(
            ['7' => self::userRow(false, 'Ann'), '8' => self::userRow(false, 'Bob')],
            40,
            false,
            ['7' => $first, '8' => $last],
        );

        $declared = $cold->withRendered(['name'], []);

        $this->assertSame(['search' => 'a'], $declared->filter);
        $this->assertSame(2, $declared->limit);
        $this->assertSame(3, $declared->pageIndex);
        $this->assertSame(['7', '8'], $declared->rowIds());
        $this->assertSame(['7' => $first, '8' => $last], $declared->rowAnchors());
        $this->assertSame(40, $declared->totalCount());
        $this->assertFalse($declared->totalExact());
        $this->assertSame($first, $declared->firstAnchor());
        $this->assertSame($last, $declared->lastAnchor());
        $this->assertTrue($declared->matchesRow('7', self::userRow(false, 'Ann')));
    }

    public function testARowThatChangedBeforeTheFieldsArrivedIsStillComparedWhole(): void
    {
        $cold = new TableViewportSubscription(tableKey: 'users', limit: 10);
        $cold->recordWindow(['7' => self::userRow(false, 'Ann')], 1, true);

        // Read again after a rename the connection has not been told of yet. Taking the drawn part
        // off that read would record "Anna" as delivered, and the rename's own delta would then be
        // silenced as a change of nothing drawn.
        $declared = $cold->withRendered(['id', 'name', 'presence'], ['7' => self::userRow(false, 'Anna')]);

        $this->assertFalse($declared->matchesRenderedRow('7', self::userRow(true, 'Anna')));
        $this->assertFalse($declared->matchesRenderedRow('7', self::userRow(true, 'Ann')));
    }

    public function testARowTheSecondReadDidNotReturnIsStillComparedWhole(): void
    {
        $cold = new TableViewportSubscription(tableKey: 'users', limit: 10);
        $cold->recordWindow(['7' => self::userRow(false, 'Ann')], 1, true);

        $declared = $cold->withRendered(['id', 'name', 'presence'], []);

        $this->assertTrue($declared->hasRow('7'));
        $this->assertFalse($declared->matchesRenderedRow('7', self::userRow(true, 'Ann')));
    }

    public function testARowDeliveredAfterTheDeclarationIsComparedByWhatIsDrawn(): void
    {
        $declared = new TableViewportSubscription(tableKey: 'users', limit: 10)->withRendered(['id', 'name', 'presence'], []);
        $declared->recordRow('7', self::userRow(false, 'Ann'));

        $this->assertTrue($declared->matchesRenderedRow('7', self::userRow(true, 'Ann')));
    }

    /**
     * Builds a wire row of the users table: a record per slot, and a flag no cell draws.
     *
     * @param bool $admin Flag the row carries and no cell draws
     * @param string $name Name the row is drawn with
     * @param string $presence Presence the connections slot carries
     * @return array{rowKey: int|string, slots: array<string, mixed>} Wire row of user 7
     */
    private static function userRow(bool $admin, string $name, string $presence = 'online'): array
    {
        return [
            PagePayload::rowKey => '7',
            PagePayload::slots => [
                'users' => ['id' => 7, 'name' => $name, 'admin' => $admin],
                'connections' => ['presence' => $presence, 'onlineSessionCount' => 1],
            ],
        ];
    }

    /**
     * Builds a delivered window of placeholder rows under the given keys.
     *
     * @param list<string> $rowIds Row-id keys the window delivered, in display order
     * @return array<string, array{rowKey: int|string, slots: array<string, mixed>}> Window of placeholder rows
     */
    private static function windowOf(array $rowIds): array
    {
        $window = [];
        foreach ($rowIds as $rowId) {
            $window[$rowId] = [PagePayload::rowKey => $rowId, PagePayload::slots => []];
        }

        return $window;
    }
}
