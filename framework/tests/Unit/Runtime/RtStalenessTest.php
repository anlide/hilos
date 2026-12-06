<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Runtime;

use Hilos\Core\Daemon\RtNativeRetirement;
use Hilos\Core\Daemon\RtStalenessBacking;
use Hilos\Core\Daemon\RtStalenessCheckpoints;
use Hilos\Core\Daemon\RtStalenessRead;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\TruthSource\RtReplicaOriginMap;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WeakReference;

/**
 * What this process holds a frozen copy of, and since when (HIL-711).
 *
 * A replica whose owner became unreachable is still served — an empty answer is no truer than a
 * stale one — so what changes is that the row now answers "is my source still reachable". The
 * store is where that answer lives, in the master and in every worker alike, and it is the only
 * way to ask: the mark is kept BESIDE the rows, since a housekeeping field inside one would
 * travel into the browser's projection and into every snapshot diff.
 */
final class RtStalenessTest extends TestCase
{
    /** @var string Collection the cases freeze rows of */
    private const string COLLECTION = 'workerStatuses';

    /** @var string A second collection, for the cases about what the whole process holds */
    private const string OTHER_COLLECTION = 'jobs';

    /** @var float Microtime a link is lost at */
    private const float EARLIER = 1000.0;

    /** @var float Microtime a second link is lost at, later */
    private const float LATER = 2000.0;

    protected function tearDown(): void
    {
        RtStaleness::reset();

        parent::tearDown();
    }

    public function testAnUnmarkedRowIsFresh(): void
    {
        $this->assertNull(RtStaleness::staleSince(self::COLLECTION, 'row-1'));
    }

    public function testOverlappingReadsLeaveOnlyPositionsThatTheYoungerReadCanSee(): void
    {
        $marks = new RtStalenessBacking();
        $marks->write('first', 1.0);
        $id = 'first';
        $previous = $marks->capture();
        for ($position = 2; $position <= 160; ++$position) {
            $next = 'row-' . $position;
            $marks->write($id, null);
            $marks->write($next, (float)$position);
            $current = $marks->capture();
            self::assertSame((float)($position - 1), $previous->value($id));
            self::assertNull($previous->value($next));
            $previous = $current;
            $budget = new RtWorkBudget(1);
            RtNativeRetirement::advance($budget);
            self::assertSame(1, $budget->usedSteps());
            while (RtNativeRetirement::hasPending()) {
                RtNativeRetirement::advance(new RtWorkBudget());
            }
            self::assertSame([[$next, (float)$position]], iterator_to_array($current->entries()));
            $id = $next;
        }
    }

    public function testOverlappingLossesReleaseUnreachableCheckpointHistoryByPosition(): void
    {
        $checkpoints = new RtStalenessCheckpoints();
        $marks = new RtStalenessBacking();
        $covers = static fn (string $collection): bool => $collection === self::COLLECTION;
        $marks->write('row', 1.0);
        $older = $checkpoints->open(1, $covers);
        $original = new RtStalenessRead($marks->capture(), null, 0);
        $released = WeakReference::create($original);
        $checkpoints->save(self::COLLECTION, $original);
        unset($original);
        $marks->write('row', 2.0);
        $younger = $checkpoints->open(2, $covers);
        $checkpoints->save(self::COLLECTION, new RtStalenessRead($marks->capture(), null, 0));
        self::assertSame(1.0, $checkpoints->at(self::COLLECTION, 1)?->since('row'));
        self::assertSame(2.0, $checkpoints->at(self::COLLECTION, 2)?->since('row'));
        unset($older);
        while (RtNativeRetirement::hasPending()) {
            RtNativeRetirement::advance(new RtWorkBudget(1));
        }
        self::assertNull($released->get());
        self::assertSame(2.0, $checkpoints->at(self::COLLECTION, 2)?->since('row'));
        unset($younger);
    }

    public function testAYoungerLossOfAnotherOriginDoesNotRetainTheOriginalCheckpoint(): void
    {
        $checkpoints = new RtStalenessCheckpoints();
        $marks = new RtStalenessBacking();
        $marks->write('row', self::EARLIER);
        $older = $checkpoints->open(1, static fn (string $collection): bool => $collection === self::COLLECTION);
        $younger = $checkpoints->open(2, static fn (string $collection): bool => $collection === self::OTHER_COLLECTION);
        $original = new RtStalenessRead($marks->capture(), null, 0);
        $released = WeakReference::create($original);
        $checkpoints->save(self::COLLECTION, $original);
        unset($original);
        $marks->write('row', self::LATER);
        self::assertSame(self::EARLIER, $checkpoints->at(self::COLLECTION, 1)?->since('row'));

        unset($older);
        while (RtNativeRetirement::hasPending()) {
            RtNativeRetirement::advance(new RtWorkBudget(1));
        }
        self::assertNull($released->get(), 'The remaining loss cannot read from this collection');
        self::assertTrue($checkpoints->isOpen());
        unset($younger);
    }

    public function testTheRetainedLossesCanReleaseACollectionWithOnlyOtherSources(): void
    {
        $origins = new RtReplicaOriginMap();
        $origins->note('first', self::COLLECTION, ['first-row']);
        $origins->note('second', self::COLLECTION, ['second-row']);
        $origins->note('still-linked', self::OTHER_COLLECTION, ['live-row']);
        $first = RtStaleness::beginReplicaLoss($origins, 'first', self::EARLIER, $origins->captureCohort('first')->contains(...));
        $second = RtStaleness::beginReplicaLoss($origins, 'second', self::LATER, $origins->captureCohort('second')->contains(...));
        RtStaleness::mark(self::OTHER_COLLECTION, ['live-row'], self::LATER);
        $checkpoints = new ReflectionProperty(RtStaleness::class, 'checkpoints')->getValue();
        $saved = WeakReference::create($checkpoints->at(self::OTHER_COLLECTION, $first->revision));
        while (RtNativeRetirement::hasPending()) {
            RtNativeRetirement::advance(new RtWorkBudget(1));
        }

        self::assertNull($saved->get());
        self::assertFalse($checkpoints->needs(self::OTHER_COLLECTION));
        self::assertSame(self::EARLIER, $first->since(self::COLLECTION, 'first-row'));
        self::assertSame(self::LATER, $second->since(self::COLLECTION, 'second-row'));
    }

    public function testYoungerCheckpointIntervalsRetireWhileTheFirstLossStillReads(): void
    {
        $origins = new RtReplicaOriginMap();
        $origins->note('old', self::COLLECTION, ['old-row']);
        $origins->note('late', self::COLLECTION, ['late-row']);
        RtStaleness::mark(self::COLLECTION, ['old-row'], self::EARLIER);
        $old = RtStaleness::beginReplicaLoss($origins, 'old', self::LATER, $origins->captureCohort('old')->contains(...));
        RtStaleness::install(self::COLLECTION, ['old-row' => 900.0]);
        $checkpoints = new ReflectionProperty(RtStaleness::class, 'checkpoints')->getValue();
        $released = [];
        for ($change = 1; $change <= 8; ++$change) {
            $node = 'unrelated-' . $change;
            $origins->note($node, self::OTHER_COLLECTION, ['other-row-' . $change]);
            $unrelated = RtStaleness::beginReplicaLoss(
                $origins, $node, self::LATER, $origins->captureCohort($node)->contains(...),
            );
            RtStaleness::install(self::COLLECTION, ['old-row' => (float)$change]);
            $released[] = WeakReference::create($checkpoints->at(self::COLLECTION, $unrelated->revision));
            unset($unrelated);
        }
        $late = RtStaleness::beginReplicaLoss($origins, 'late', self::LATER, $origins->captureCohort('late')->contains(...));
        RtStaleness::install(self::COLLECTION, ['old-row' => 800.0]);
        $originalLate = WeakReference::create($checkpoints->at(self::COLLECTION, $late->revision));

        $budget = new RtWorkBudget(1);
        RtNativeRetirement::advance($budget);
        self::assertSame(1, $budget->usedSteps());
        self::assertNotNull($released[7]->get());
        while (RtNativeRetirement::hasPending()) {
            RtNativeRetirement::advance(new RtWorkBudget(1));
        }

        foreach ($released as $read) {
            self::assertNull($read->get());
        }
        self::assertSame(self::EARLIER, $old->since(self::COLLECTION, 'old-row'));
        self::assertSame(8.0, $late->since(self::COLLECTION, 'old-row'));
        self::assertSame(self::LATER, $late->since(self::COLLECTION, 'late-row'));
        unset($late);
        while (RtNativeRetirement::hasPending()) {
            RtNativeRetirement::advance(new RtWorkBudget(1));
        }
        self::assertNull($originalLate->get());
        self::assertSame(self::EARLIER, $old->since(self::COLLECTION, 'old-row'));
    }

    public function testPointMarksReleaseLaterValuesAndSlotsDuringAnOlderCut(): void
    {
        $frozen = new ReflectionProperty(RtStaleness::class, 'frozen');
        $histories = new ReflectionProperty(RtStalenessBacking::class, 'history');
        $retired = new ReflectionProperty(RtStalenessBacking::class, 'retiredSlots');
        RtStaleness::mark(self::COLLECTION, ['first', 'second'], self::EARLIER);
        $backing = $frozen->getValue()[self::COLLECTION];
        $older = $backing->capture();
        $history = $histories->getValue($backing);
        $slots = $retired->getValue($backing);
        while (RtNativeRetirement::hasPending()) {
            RtNativeRetirement::advance(new RtWorkBudget());
        }

        $retire = static function (int $visits): void {
            for ($step = 0; $step < $visits; ++$step) {
                $budget = new RtWorkBudget(1);
                RtNativeRetirement::advanceProcessShare($budget);
                self::assertSame(1, $budget->usedSteps());
            }
            self::assertFalse(RtNativeRetirement::hasPending());
        };

        for ($round = 1; $round <= 4; ++$round) {
            $intermediate = self::LATER + $round;
            RtStaleness::clear(self::COLLECTION, ['first']);
            RtStaleness::mark(self::COLLECTION, ['first'], $intermediate);
            $middle = $backing->capture();
            RtStaleness::mark(self::COLLECTION, ['extra'], $intermediate);
            $latest = $backing->capture();
            RtStaleness::clear(self::COLLECTION, ['first', 'extra']);
            RtStaleness::mark(self::COLLECTION, ['first'], self::LATER);

            $ends = $history->get('first')->ends;
            self::assertCount(2, iterator_to_array($ends->candidates()));
            self::assertFalse($slots->isEmpty());
            unset($latest);
            $budget = new RtWorkBudget(1);
            RtNativeRetirement::advanceProcessShare($budget);
            self::assertSame(1, $budget->usedSteps());
            self::assertTrue(RtNativeRetirement::hasPending());

            $retire(3);
            self::assertNull($history->get('extra'));
            self::assertSame($intermediate, $middle->value('first'));
            self::assertSame([['second', self::EARLIER], ['first', $intermediate]], array_values(array_filter(
                iterator_to_array($middle->entries()),
            )));

            unset($middle);
            $retire(2);
            self::assertCount(1, iterator_to_array($ends->candidates()));
            self::assertCount(1, iterator_to_array($slots->candidates()));
            self::assertSame(self::EARLIER, $older->value('first'));
            self::assertSame([['first', self::EARLIER], ['second', self::EARLIER]], iterator_to_array($older->entries()));
            self::assertSame(['second' => self::EARLIER, 'first' => self::LATER], $backing->rows());
        }

        unset($older);
        $retire(2);
        self::assertNull($history->get('first'));
        self::assertTrue($slots->isEmpty());
    }

    public function testAMarkedRowAnswersWithTheMomentItFroze(): void
    {
        RtStaleness::mark(self::COLLECTION, ['row-1'], self::EARLIER);

        $this->assertSame(self::EARLIER, RtStaleness::staleSince(self::COLLECTION, 'row-1'));
    }

    public function testCapturedRevisionsSurvivePointChangesAndWholeReplacements(): void
    {
        RtStaleness::install(self::COLLECTION, ['older' => self::LATER, 'cleared' => self::EARLIER, 'unchanged' => self::LATER]);
        $before = RtStaleness::capture(self::COLLECTION);
        RtStaleness::mark(self::COLLECTION, ['older', 'new'], self::EARLIER);
        RtStaleness::clear(self::COLLECTION, ['cleared']);
        RtStaleness::mark(self::COLLECTION, ['cleared'], self::LATER);
        $changed = RtStaleness::capture(self::COLLECTION);
        RtStaleness::install(self::COLLECTION, ['older' => 0.0]);
        $installed = RtStaleness::capture(self::COLLECTION);
        $empty = RtStaleness::capture(self::OTHER_COLLECTION);
        RtStaleness::reset();
        RtStaleness::mark(self::COLLECTION, ['older'], self::LATER);
        RtStaleness::mark(self::OTHER_COLLECTION, ['older'], self::LATER);
        $current = RtStaleness::capture(self::COLLECTION);

        $this->assertSame(self::LATER, $before('older'));
        $this->assertSame(self::EARLIER, $before('cleared'));
        $this->assertNull($before('new'));
        $this->assertSame(self::LATER, $before('unchanged'));
        $this->assertSame(self::EARLIER, $changed('older'));
        $this->assertSame(self::LATER, $changed('cleared'));
        $this->assertSame(self::EARLIER, $changed('new'));
        $this->assertSame(0.0, $installed('older'));
        $this->assertNull($installed('unchanged'));
        $this->assertNull($empty('older'));
        $this->assertSame(self::LATER, $current('older'));
    }

    public function testTheImportReadVisitsOriginalLogicalAndPhysicalMarksOnce(): void
    {
        $origin = 'node-b';
        $map = new RtReplicaOriginMap();
        $map->note($origin, self::COLLECTION, ['prior-hold', 'loss-only']);
        $map->note('node-c', self::OTHER_COLLECTION, ['unaffected']);
        RtStaleness::mark(self::COLLECTION, ['prior-hold'], self::EARLIER);
        $otherRevision = RtStaleness::revision(self::OTHER_COLLECTION);
        $cohort = $map->captureCohort($origin);
        $checkpoint = RtStaleness::beginReplicaLoss($map, $origin, self::LATER, $cohort->contains(...));
        $cut = RtStaleness::cut(self::COLLECTION);
        self::assertSame($checkpoint->revision, RtStaleness::revision(self::COLLECTION));
        self::assertSame($otherRevision, RtStaleness::revision(self::OTHER_COLLECTION));

        $original = [];
        $visit = $cut->visit(static function (string $id, float $since) use (&$original): void {
            $original[] = [$id, $since];
        });
        $visit->rewind();
        RtStaleness::clear(self::COLLECTION, ['loss-only']);
        RtStaleness::install(self::COLLECTION, ['installed' => self::LATER]);
        foreach ($visit as $_) {
        }

        self::assertSame([['prior-hold', self::EARLIER], ['loss-only', self::LATER]], $original);
        self::assertSame(self::EARLIER, $checkpoint->since(self::COLLECTION, 'prior-hold'));
        self::assertSame(self::LATER, $checkpoint->since(self::COLLECTION, 'loss-only'));
        self::assertNull(RtStaleness::staleSince(self::COLLECTION, 'loss-only'));
    }

    /**
     * The mark is per row because one collection has several remote owners (HIL-589), so
     * freezing one owner's rows must leave its neighbours' rows alone.
     */
    public function testMarkingSomeRowsLeavesTheOthersFresh(): void
    {
        RtStaleness::mark(self::COLLECTION, ['row-1'], self::EARLIER);

        $this->assertNull(RtStaleness::staleSince(self::COLLECTION, 'row-2'));
    }

    /**
     * Asked about the collection, the answer is the OLDEST moment among its frozen rows: what a
     * reader of a collection wants to know is how out of date the worst of it may be.
     */
    public function testACollectionAnswersWithTheEarliestOfItsFrozenRows(): void
    {
        RtStaleness::mark(self::COLLECTION, ['row-1'], self::LATER);
        RtStaleness::mark(self::COLLECTION, ['row-2'], self::EARLIER);

        $this->assertSame(self::EARLIER, RtStaleness::staleSince(self::COLLECTION));
    }

    public function testACollectionWithNothingFrozenIsFresh(): void
    {
        $this->assertNull(RtStaleness::staleSince(self::COLLECTION));
    }

    /**
     * A second link dropping cannot make a row younger: the reader stopped hearing about it when
     * the FIRST of its sources went away, and that is the age it has been out of date for.
     */
    public function testARowAlreadyFrozenKeepsTheMomentItFirstFroze(): void
    {
        RtStaleness::mark(self::COLLECTION, ['row-1'], self::EARLIER);

        RtStaleness::mark(self::COLLECTION, ['row-1'], self::LATER);

        $this->assertSame(self::EARLIER, RtStaleness::staleSince(self::COLLECTION, 'row-1'));
    }

    public function testAClearedRowIsFreshAgain(): void
    {
        RtStaleness::mark(self::COLLECTION, ['row-1', 'row-2'], self::EARLIER);

        RtStaleness::clear(self::COLLECTION, ['row-1']);

        $this->assertNull(RtStaleness::staleSince(self::COLLECTION, 'row-1'));
        $this->assertSame(self::EARLIER, RtStaleness::staleSince(self::COLLECTION, 'row-2'));
    }

    public function testTheFrozenRowsOfACollectionAreNamedWithTheirMoments(): void
    {
        RtStaleness::mark(self::COLLECTION, ['row-1'], self::EARLIER);
        RtStaleness::mark(self::COLLECTION, ['row-2'], self::LATER);

        $this->assertSame(
            ['row-1' => self::EARLIER, 'row-2' => self::LATER],
            RtStaleness::staleRows(self::COLLECTION),
        );
    }

    public function testACollectionWithNothingFrozenNamesNoRows(): void
    {
        $this->assertSame([], RtStaleness::staleRows(self::COLLECTION));
    }

    /**
     * What a page is answered with is built over every collection it reads, so the store has to
     * be able to name them all at once rather than one lookup at a time.
     */
    public function testEveryFrozenCollectionIsNamedWithItsEarliestMoment(): void
    {
        RtStaleness::mark(self::COLLECTION, ['row-1'], self::LATER);
        RtStaleness::mark(self::COLLECTION, ['row-2'], self::EARLIER);
        RtStaleness::mark(self::OTHER_COLLECTION, ['row-9'], self::LATER);

        $this->assertSame(
            [self::COLLECTION => self::EARLIER, self::OTHER_COLLECTION => self::LATER],
            RtStaleness::staleCollections(),
        );
    }

    /**
     * A collection whose last frozen row was cleared drops out of the answer entirely, rather
     * than staying in it as an empty entry that reads as "something here is frozen".
     */
    public function testACollectionLeavesTheAnswerWhenItsLastFrozenRowIsCleared(): void
    {
        RtStaleness::mark(self::COLLECTION, ['row-1'], self::EARLIER);

        RtStaleness::clear(self::COLLECTION, ['row-1']);

        $this->assertSame([], RtStaleness::staleCollections());
    }
}
