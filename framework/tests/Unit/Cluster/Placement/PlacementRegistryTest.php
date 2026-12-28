<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Placement\HostedPlacementBasis;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRefusal;
use Hilos\Cluster\Placement\PlacementRegistry;
use Hilos\Cluster\Placement\PlacementState;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WeakReference;

/**
 * Unit tests for the leader's placement view and its revision (HIL-447): a record replaces the one
 * before it only when it says something else, the diagnosis of a failure included, and equality
 * is by value, never by object identity.
 */
final class PlacementRegistryTest extends TestCase
{
    /** Repeated values stay quiet; address changes and released capacity announce their actual scope. */
    public function testLocalCuesDescribeOnlyActualRegistryChanges(): void
    {
        $facts = [];
        $registry = new PlacementRegistry(static function (?string $agentId) use (&$facts): void {
            $facts[] = $agentId;
        });
        $record = new PlacementRecord('worker', '7', 'node', PlacementState::Started);
        $registry->put($record);
        $registry->put(new PlacementRecord('worker', '7', 'node', PlacementState::Started));
        $registry->forget('missing');
        self::assertSame(['worker:7'], $facts);
        $registry->forget('worker:7');
        self::assertSame(['worker:7', 'worker:7', null], $facts);
        $registry->put($record);
        $registry->clear();
        $registry->clear();
        self::assertSame(['worker:7', 'worker:7', null, 'worker:7', null], $facts);
    }

    public function testAHeldInventoryReadsLiveRecordsThroughItsOriginalTail(): void
    {
        $registry = new PlacementRegistry();
        for ($i = 0; $i < 80; ++$i) {
            $registry->put(new PlacementRecord('worker', (string)$i, 'host', PlacementState::Placing));
        }
        $walk = $registry->walk();
        self::assertSame('worker:0', $walk->current()->agentId());
        $registry->forget('worker:1');
        $registry->put(new PlacementRecord('worker', '1', 'other', PlacementState::Started));
        $registry->put(new PlacementRecord('worker', '2', 'other', PlacementState::Started));
        $registry->put(new PlacementRecord('worker', '80', 'host', PlacementState::Started));

        $removed = [];
        for ($i = 40; $i < 80; ++$i) {
            $removed[] = WeakReference::create($registry->get("worker:$i"));
            $registry->forget("worker:$i");
        }
        foreach ($removed as $reference) {
            self::assertNull($reference->get(), 'The held inventory does not retain the removed registry records');
        }

        $walk->next();
        self::assertSame($registry->get('worker:2'), $walk->current());
        $seen = 1;
        for (; $walk->valid(); $walk->next()) {
            self::assertNotContains($walk->current()?->agentId(), ['worker:1', 'worker:80']);
            ++$seen;
        }
        self::assertSame(39, $seen);

        $held = $registry->walk('host');
        $held->current();
        $registry->clear();
        $registry->put(new PlacementRecord('worker', '0', 'host', PlacementState::Started));
        $held->next();
        self::assertFalse($held->valid(), 'The next generation cannot inherit the old positions');
        self::assertSame([$registry->get('worker:0')], iterator_to_array($registry->walk('host')));
    }

    public function testDroppingAWalkDoesNotReleaseItsRemovedTailOnTheCallerStack(): void
    {
        $cleanup = new PeerCleanup();
        $registry = new PlacementRegistry(release: $cleanup);
        for ($i = 0; $i < 160; ++$i) {
            $registry->put(new PlacementRecord('worker', (string)$i, 'host', PlacementState::Started));
        }
        $index = new ReflectionProperty($registry, 'addresses')->getValue($registry);
        $positions = array_map(WeakReference::create(...), new ReflectionProperty($index, 'positions')->getValue($index));
        $walk = $registry->walk();
        $continuing = $registry->walk();
        self::assertSame('worker:0', $walk->current()->agentId());
        self::assertSame('worker:0', $continuing->current()->agentId());
        for ($i = 0; $i < 159; ++$i) {
            $registry->forget("worker:$i");
        }
        $registry->put(new PlacementRecord('worker', '1', 'host', PlacementState::Started));
        self::assertNull($registry->get('worker:0'));
        self::assertNotNull($positions['worker:0']->get());
        self::assertNotNull($positions['worker:158']->get());
        unset($walk);

        $visited = 1;
        $remaining = [];
        for ($continuing->next(); $continuing->valid(); $continuing->next()) {
            if (($record = $continuing->current()) !== null) {
                $remaining[] = $record->agentId();
            }
            ++$visited;
        }
        self::assertSame(160, $visited);
        self::assertSame(['worker:159'], $remaining);
        $live = static fn (): int => count(array_filter($positions, static fn (WeakReference $ref): bool => $ref->get() !== null));
        self::assertSame(160, $live(), 'The abandoned walk gave disposal to the peer cleanup owner');
        self::assertTrue($cleanup->hasPending());
        $cleanup->advance();
        self::assertSame(160 - PeerCleanup::STEPS_PER_TURN, $live());
        $cleanup->advance();
        $cleanup->advance();
        self::assertSame(1, $live());
        self::assertFalse($cleanup->hasPending());
    }

    /** @param bool $readAhead Whether the live proof consumes the later facts before cleanup runs */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testParkedHolderProofReleasesOnlyItsSurrenderedPrefix(bool $readAhead): void
    {
        $cleanup = new PeerCleanup();
        $basis = new HostedPlacementBasis($cleanup);
        $journal = new ReflectionProperty($basis, 'holderJournal');
        $waiting = $basis->beginDrainProof('plain', false);
        $prefix = [WeakReference::create($journal->getValue($basis)->tail)];
        for ($i = 1; $i < PeerCleanup::STEPS_PER_TURN; ++$i) {
            $basis->noteHolderChange($i % 2 === 0 ? 'quiet' : 'quiet-other');
            $prefix[] = WeakReference::create($journal->getValue($basis)->tail);
        }
        $continuing = $basis->beginDrainProof('worker:7', false);
        $basis->noteAddressEvidence('plain', 'former');
        self::assertSame('former', $waiting->nextHost());
        $basis->parkDrainProof($waiting);
        self::assertTrue($waiting->isParked());
        self::assertTrue($cleanup->hasPending());
        $originalRelease = WeakReference::create(new ReflectionProperty($cleanup, 'work')->getValue($cleanup)->bottom());

        // The newest prefix position gets a newer fact before any new position is appended.
        $basis->noteHolderChange('quiet-other');
        self::assertSame($prefix[array_key_last($prefix)]->get(), $journal->getValue($basis)->tail);
        $expected = ['quiet-other'];
        $suffix = [];
        for ($i = 0; $i < 2 * PeerCleanup::STEPS_PER_TURN; ++$i) {
            $expected[] = $i % 2 === 0 ? 'quiet' : 'quiet-other';
            $basis->noteHolderChange($expected[array_key_last($expected)]);
            $suffix[] = WeakReference::create($journal->getValue($basis)->tail);
        }
        $live = static fn (array $refs): int => count(array_filter($refs, static fn (WeakReference $ref): bool => $ref->get() !== null));
        $read = static function () use ($continuing, $expected): void {
            $facts = [];
            for ($i = 0; $i < count($expected); ++$i) {
                $facts[] = $continuing->nextHost();
            }
            self::assertSame($expected, $facts);
            self::assertNull($continuing->nextHost());
            self::assertTrue($continuing->isClear());
        };

        if ($readAhead) {
            $read();
        }
        self::assertSame(PeerCleanup::STEPS_PER_TURN, $live($prefix));
        self::assertSame(count($suffix), $live($suffix));
        $cleanup->advance();
        self::assertSame($readAhead ? 0 : 1, $live($prefix));
        self::assertSame(count($suffix), $live($suffix));
        self::assertNull($originalRelease->get(), 'Later work uses a separate continuation');
        if ($readAhead) {
            self::assertTrue($cleanup->hasPending());
            $cleanup->advance();
            self::assertSame(count($suffix) - PeerCleanup::STEPS_PER_TURN, $live($suffix));
            $cleanup->advance();
        } else {
            self::assertFalse($cleanup->hasPending(), 'The retired reader cannot spend another turn on later changes');
            $read();
        }
        self::assertSame(0, $live($prefix));
        self::assertSame(1, $live($suffix));
        self::assertFalse($cleanup->hasPending());
    }

    public function testTheLastHolderReaderReleasesAnOldJournalAfterTheBasisIsGone(): void
    {
        $cleanup = new PeerCleanup();
        $basis = new HostedPlacementBasis($cleanup);
        $journal = new ReflectionProperty($basis, 'holderJournal');
        $parked = $basis->beginDrainProof('plain', false);
        $continuing = $basis->beginDrainProof('worker:7', false);
        $old = [WeakReference::create($journal->getValue($basis)->tail)];
        for ($i = 0; $i < PeerCleanup::STEPS_PER_TURN; ++$i) {
            $basis->noteHolderChange($i % 2 === 0 ? 'quiet' : 'quiet-other');
            $old[] = WeakReference::create($journal->getValue($basis)->tail);
        }
        $basis->parkDrainProof($parked);
        self::assertFalse($cleanup->hasPending(), 'The continuing reader still owns the original path');
        $owner = WeakReference::create($basis);
        unset($basis, $parked);
        self::assertNull($owner->get());
        self::assertSame('quiet', $continuing->nextHost());
        self::assertNull($old[0]->get());
        unset($continuing);
        self::assertTrue($cleanup->hasPending());
        self::assertNotNull($old[array_key_last($old)]->get());
        $cleanup->advance();
        foreach ($old as $position) {
            self::assertNull($position->get());
        }
        self::assertFalse($cleanup->hasPending());
    }

    public function testWakingAHeldProofKeepsItsPrefixOnlyInTheCheckedRevision(): void
    {
        $cleanup = new PeerCleanup();
        $basis = new HostedPlacementBasis($cleanup);
        $basis->rememberHost('former');
        $basis->rememberHost('quiet');
        $proof = $basis->beginDrainProof('plain', false);
        $journal = new ReflectionProperty($basis, 'holderJournal');
        $first = WeakReference::create($journal->getValue($basis)->tail);
        self::assertSame('former', $proof->nextHost());
        $basis->parkDrainProof($proof);
        $basis->parkDrainProof($proof);
        self::assertNull($first->get());
        $basis->resumeDrainProof($proof);
        $basis->resumeDrainProof($proof);
        self::assertSame('quiet', $proof->nextHost());
        $basis->noteHolderChange('quiet');
        self::assertSame('quiet', $proof->nextHost());
        $basis->noteHolderChange('quiet');
        $basis->parkDrainProof($proof);
        self::assertNull($journal->getValue($basis)->tail);
        $basis->resumeDrainProof($proof);
        self::assertSame('former', $proof->nextHost(), 'An unread version of the same tail invalidates the prefix');

        $basis->parkDrainProof($proof);
        $basis->rememberHost('new');
        $basis->resumeDrainProof($proof);
        self::assertSame(['former', 'quiet', 'new', null], [
            $proof->nextHost(), $proof->nextHost(), $proof->nextHost(), $proof->nextHost(),
        ]);
        self::assertTrue($proof->isClear());

        $basis->noteHolderChange('former');
        $oldTail = WeakReference::create($journal->getValue($basis)->tail);
        $basis->parkDrainProof($proof);
        self::assertTrue($cleanup->hasPending());
        $basis->resumeDrainProof($proof);
        $basis->noteHolderChange('quiet');
        $cleanup->advance();
        self::assertNull($oldTail->get());
        self::assertFalse($cleanup->hasPending());
        self::assertSame('quiet', $proof->nextHost());
        self::assertSame('former', $proof->nextHost());
    }

    public function testAFailureForAnotherReasonReplacesTheFirst(): void
    {
        $registry = new PlacementRegistry();
        $registry->put($this->failed('node is not linked', []));
        $revision = $registry->revision();

        $second = $this->failed('no room', [PlacementRefusal::insufficientCapacity('s1', ['slots' => ['cost' => 1.0, 'free' => 0.0]])]);
        $registry->put($second);

        $this->assertSame($revision + 1, $registry->revision(), 'A second Failed with another reason is news');
        $this->assertSame($second, $registry->get('worker:7'));
    }

    public function testAFailureWithOtherRefusalsReplacesTheFirst(): void
    {
        $registry = new PlacementRegistry();
        $registry->put($this->failed('no room', [PlacementRefusal::insufficientCapacity('s1', ['slots' => ['cost' => 1.0, 'free' => 0.0]])]));
        $revision = $registry->revision();

        $registry->put($this->failed('no room', [PlacementRefusal::insufficientCapacity('s1', ['ram' => ['cost' => 2.0, 'free' => 1.0]])]));

        $this->assertSame($revision + 1, $registry->revision(), 'The same text over other refusals is a different failure');
        $record = $registry->get('worker:7');
        $this->assertNotNull($record);
        $this->assertSame(['ram'], array_keys($record->refusals[0]->shortfalls));
    }

    public function testTheSameStructureBuiltApartChangesNothing(): void
    {
        $registry = new PlacementRegistry();
        $first = $this->failed('no room', [
            PlacementRefusal::insufficientCapacity('s1', ['slots' => ['cost' => 1.0, 'free' => 0.0]]),
            PlacementRefusal::unmetCapabilities('s2', ['gpu']),
        ]);
        $registry->put($first);
        $revision = $registry->revision();

        $registry->put($this->failed('no room', [
            PlacementRefusal::insufficientCapacity('s1', ['slots' => ['cost' => 1.0, 'free' => 0.0]]),
            PlacementRefusal::unmetCapabilities('s2', ['gpu']),
        ]));

        $this->assertSame($revision, $registry->revision(), 'Equal by value is equal, whatever the objects');
        $this->assertSame($first, $registry->get('worker:7'), 'The record held is the first one');
    }

    public function testARecordWithoutDiagnosisStillComparesOnNodeAndState(): void
    {
        $registry = new PlacementRegistry();
        $registry->put(new PlacementRecord('worker', '7', 's1', PlacementState::Started));
        $revision = $registry->revision();

        $registry->put(new PlacementRecord('worker', '7', 's1', PlacementState::Started));
        $this->assertSame($revision, $registry->revision());

        $registry->put(new PlacementRecord('worker', '7', 's2', PlacementState::Started));
        $this->assertSame($revision + 1, $registry->revision());
    }

    /** A null node is part of value equality, distinct from a last attempted node. */
    public function testNullableNodesCompareByValueAndReviseOnlyWhenTheRecordChanges(): void
    {
        $registry = new PlacementRegistry();
        $first = new PlacementRecord('worker', '7', null, PlacementState::Unplaced, 'no nodes', [PlacementRefusal::noOnlineNodes()]);
        $same = new PlacementRecord('worker', '7', null, PlacementState::Unplaced, 'no nodes', [PlacementRefusal::noOnlineNodes()]);
        $registry->put($first);
        $revision = $registry->revision();

        $this->assertTrue($first->sameAs($same));
        $registry->put($same);
        $this->assertSame($revision, $registry->revision());
        $this->assertSame($first, $registry->get('worker:7'));

        $lastAttempt = new PlacementRecord('worker', '7', 's1', PlacementState::Unplaced, 'no nodes', [PlacementRefusal::noOnlineNodes()]);
        $this->assertFalse($first->sameAs($lastAttempt));
        $registry->put($lastAttempt);
        $this->assertSame($revision + 1, $registry->revision());
        $this->assertFalse($first->sameAs($first->withState(PlacementState::Failed)));
        $registry->put($first);
        $this->assertSame($revision + 2, $registry->revision());
        $this->assertCount(1, $registry->all());
    }

    /** State changes preserve absence of a node while dropping diagnosis on stop. */
    public function testWithStatePreservesANullNodeAndKeepsOnlyFailureDiagnosis(): void
    {
        $refusals = [PlacementRefusal::noOnlineNodes()];
        $failed = new PlacementRecord('worker', '7', null, PlacementState::Failed, 'no nodes', $refusals);

        foreach ([PlacementState::Failed, PlacementState::Unplaced] as $state) {
            $changed = $failed->withState($state);
            $this->assertNull($changed->nodeId);
            $this->assertSame($state, $changed->state);
            $this->assertSame('no nodes', $changed->reason);
            $this->assertSame($refusals, $changed->refusals);
        }

        $stopped = $failed->withState(PlacementState::Stopped);
        $this->assertNull($stopped->nodeId);
        $this->assertSame(PlacementState::Stopped, $stopped->state);
        $this->assertNull($stopped->reason);
        $this->assertSame([], $stopped->refusals);
    }

    /** Every state answers the same host question in both predicates. */
    public function testOnlyPlacingAndStartedHaveAHost(): void
    {
        foreach ([PlacementState::Placing, PlacementState::Started] as $state) {
            $this->assertTrue($state->hostsAgent());
            $this->assertFalse($state->runsNowhere());
        }
        foreach ([PlacementState::Failed, PlacementState::Unplaced, PlacementState::Stopped, PlacementState::Refused] as $state) {
            $this->assertFalse($state->hostsAgent());
            $this->assertTrue($state->runsNowhere());
        }
    }

    public function testWithStateKeepsTheDiagnosisOnlyWhileNothingRuns(): void
    {
        $refusals = [PlacementRefusal::noDeclaredCapacity('s1')];
        $failed = $this->failed('no capacity', $refusals);

        $unplaced = $failed->withState(PlacementState::Unplaced);
        $this->assertSame('no capacity', $unplaced->reason);
        $this->assertSame($refusals, $unplaced->refusals);

        foreach ([PlacementState::Placing, PlacementState::Started, PlacementState::Refused] as $state) {
            $moved = $failed->withState($state);
            $this->assertNull($moved->reason, "{$state->value} carries no reason");
            $this->assertSame([], $moved->refusals, "{$state->value} carries no refusals");
        }
    }

    public function testOnlyReleasingLiveReservationsChangesTheReleaseRevision(): void
    {
        $registry = new PlacementRegistry();
        $registry->put(new PlacementRecord('worker', '1', 's1', PlacementState::Placing));
        $this->assertSame(0, $registry->capacityReleaseRevision());
        $registry->put(new PlacementRecord('worker', '1', 's1', PlacementState::Started));
        $this->assertSame(0, $registry->capacityReleaseRevision());
        $registry->put(new PlacementRecord('worker', '1', 's2', PlacementState::Started));
        $this->assertSame(1, $registry->capacityReleaseRevision(), 'Moving frees the old host');
        $registry->put(new PlacementRecord('worker', '1', 's2', PlacementState::Failed, 'no worker'));
        $this->assertSame(2, $registry->capacityReleaseRevision());
        $registry->put(new PlacementRecord('worker', '1', 's2', PlacementState::Failed, 'another reason'));
        $registry->put(new PlacementRecord('worker', '1', null, PlacementState::Unplaced, 'no fit'));
        $registry->forget('worker:1');
        $this->assertSame(2, $registry->capacityReleaseRevision(), 'Diagnosis and non-host removal release nothing');
        $registry->put(new PlacementRecord('worker', '2', 's1', PlacementState::Started));
        $registry->forget('worker:2');
        $this->assertSame(3, $registry->capacityReleaseRevision());
        $registry->put(new PlacementRecord('worker', '3', null, PlacementState::Unplaced, 'no fit'));
        $registry->clear();
        $this->assertSame(3, $registry->capacityReleaseRevision());
        $registry->put(new PlacementRecord('worker', '4', 's1', PlacementState::Placing));
        $registry->clear();
        $this->assertSame(4, $registry->capacityReleaseRevision());
        $registry->clear();
        $this->assertSame(4, $registry->capacityReleaseRevision());
    }

    public function testDeclinedOrderOnlyNotifiesItsOwnAddress(): void
    {
        $changed = [];
        $registry = new PlacementRegistry(static function (?string $agentId) use (&$changed): void {
            $changed[] = $agentId;
        });
        $first = new PlacementRecord('worker', '1', 's1', PlacementState::Started, placementId: new PlacementId('leader', 1, 1),
            workerStarted: true);
        $pending = new PlacementRecord('worker', '1', 's1', PlacementState::Placing, placementId: new PlacementId('leader', 1, 2));
        $registry->put($first);
        $registry->put($pending);
        $changed = [];
        $capacity = $registry->capacityReleaseRevision();

        $registry->restoreUnadmittedOrder($pending, $first);
        $registry->restoreUnadmittedOrder($pending, null);

        self::assertSame($first, $registry->get('worker:1'));
        self::assertSame(['worker:1'], $changed);
        self::assertSame($capacity, $registry->capacityReleaseRevision());
    }

    public function testDeclinedOrderWithALostReservationNotifiesCapacityOnce(): void
    {
        $changed = [];
        $registry = new PlacementRegistry(static function (?string $agentId) use (&$changed): void {
            $changed[] = $agentId;
        });
        $previous = new PlacementRecord('worker', '1', 's1', PlacementState::Started, placementId: new PlacementId('leader', 1, 1));
        $pending = new PlacementRecord('worker', '1', 's1', PlacementState::Placing, placementId: new PlacementId('leader', 1, 2));
        $failed = new PlacementRecord('worker', '1', 's1', PlacementState::Failed, 'admission expired', placementId: $pending->placementId);
        $registry->put($previous);
        $registry->put($pending);
        $changed = [];
        $capacity = $registry->capacityReleaseRevision();

        $registry->restoreUnadmittedOrder($pending, $failed, reservationLost: true);
        $registry->restoreUnadmittedOrder($pending, $failed, reservationLost: true);

        self::assertSame($failed, $registry->get('worker:1'));
        self::assertSame(['worker:1', null], $changed);
        self::assertSame($capacity + 1, $registry->capacityReleaseRevision());
    }

    /**
     * Builds a failed record of the same agent on the same node with the given diagnosis.
     *
     * @param string $reason Failure text
     * @param list<PlacementRefusal> $refusals Gate refusals
     * @return PlacementRecord Failed record
     */
    private function failed(string $reason, array $refusals): PlacementRecord
    {
        return new PlacementRecord('worker', '7', 's1', PlacementState::Failed, $reason, $refusals);
    }
}
