<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\Daemon;

use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotRequestDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerRtSnapshotDeadlines;
use Hilos\Cluster\Peer\Session\PeerRtSnapshotOutcome;
use Hilos\Cluster\Peer\Session\PeerRtSnapshotWait;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Core\Daemon\RtCopyConfirmation;
use Hilos\Core\Daemon\RtReplicaCohort;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class RtCopyConfirmationTest extends TestCase
{
    private const string ROWS = 'rows';
    private const string OTHER = 'other';

    private RtCopyConfirmation $confirmation;
    private PeerServer $server;
    private float $now = 10.0;

    protected function setUp(): void
    {
        $this->confirmation = new RtCopyConfirmation();
        $identity = NodeIdentity::of('local', 'Local', NodeRole::Master, []);
        $this->server = new PeerServer(
            '127.0.0.1',
            0,
            $identity,
            [],
            PeerTestTls::unread(),
            PeerTestMarkers::shared(),
            rtSnapshotNow: fn (): float => $this->now,
        );
    }

    public function testOffTheMeshEveryWorkerIsAdmittedAtOnce(): void
    {
        self::assertTrue($this->confirmation->admits(self::ROWS, 1, 1));
        self::assertSame([], $this->confirmation->takeWaitingWorkers(self::ROWS));
    }

    public function testSynchronousAnswerAndEndCannotReleaseTheAddressingBarrier(): void
    {
        $confirmation = $this->confirmation;
        $first = $this->session('first');
        $second = $this->session('second');
        $confirmation->awaitPeers(true);
        self::assertFalse($confirmation->admits(self::ROWS, 1, 1));
        $confirmation->announce([self::ROWS], [self::ROWS], 2);

        $confirmation->address($first, 2, [self::ROWS], false);
        self::assertSame([], $confirmation->noteAnswered($first, 2, []));
        $confirmation->address($second, 2, [self::ROWS], false);
        self::assertSame([], $confirmation->noteUnreachable($second));
        self::assertTrue($confirmation->isAwaited(self::ROWS));
        self::assertSame([self::ROWS], $confirmation->addressed(2));
        self::assertSame([1 => 1], array_map(static fn ($request): int => $request->announcement, $confirmation->takeWaitingWorkers(self::ROWS)));
        self::assertTrue($confirmation->admits(self::ROWS, 2, 1));
    }

    public function testAnUnaddressedVersionConfirmsOnlyAfterTheWalkFinishes(): void
    {
        $confirmation = $this->confirmation;
        $confirmation->awaitPeers(true);
        $confirmation->announce([self::ROWS], [self::ROWS], 2);

        self::assertTrue($confirmation->isAwaited(self::ROWS));
        self::assertSame([self::ROWS], $confirmation->addressed(2));
        self::assertSame([], $confirmation->takeFirstConfirmed([self::ROWS]));
    }

    public function testOnlyTheVersionThatAddedACollectionClosesItsWait(): void
    {
        $confirmation = $this->confirmation;
        $peer = $this->session('peer');
        $confirmation->awaitPeers(true);
        $confirmation->announce([self::ROWS], [self::ROWS], 2);
        $confirmation->address($peer, 2, [self::ROWS], false);
        self::assertSame([], $confirmation->addressed(2));

        $confirmation->announce([self::ROWS, self::OTHER], [self::OTHER], 3);
        $confirmation->address($peer, 3, [self::ROWS, self::OTHER], false);
        self::assertSame([], $confirmation->addressed(3));
        self::assertSame([], $confirmation->noteAnswered($peer, 1, []));
        self::assertSame([self::OTHER], $confirmation->noteAnswered($peer, 3, []));
        self::assertTrue($confirmation->isAwaited(self::ROWS));
        self::assertSame([self::ROWS], $confirmation->noteAnswered($peer, 2, []));
    }

    public function testTheNewGenerationOwnsItsSnapshotWaitEvenWhileAnOldVersionIsBeingAddressed(): void
    {
        $confirmation = $this->confirmation;
        $old = $this->session('peer');
        $new = $this->session('peer');
        $confirmation->awaitPeers(true);
        $confirmation->announce([self::ROWS], [self::ROWS], 2);
        $confirmation->address($old, 2, [self::ROWS], false);
        $confirmation->address($new, 3, [self::ROWS], true);
        self::assertSame([], $confirmation->noteUnreachable($old));
        self::assertSame([], $confirmation->addressed(2));
        self::assertSame([], $confirmation->noteAnswered($old, 3, []));
        self::assertSame([self::ROWS], $confirmation->noteAnswered($new, 3, []));
    }

    public function testReplicaFreezeGatesOnlyTheAffectedRemoteCopy(): void
    {
        $confirmation = $this->confirmation;
        $old = $this->session('peer');
        $new = $this->session('peer');
        $ownsRows = false;
        $confirmation->observeLocalOwnership(static function (string $key) use (&$ownsRows): bool {
            return $key === self::ROWS && $ownsRows;
        }, null);
        $confirmation->awaitPeers(true);
        $confirmation->announce([self::ROWS, self::OTHER], [], null);
        $confirmation->observeReplicaFreezeReadiness(static function (string $collection, int $through) use ($confirmation): void {
            foreach ($confirmation->checkReplicaFreezeReadiness($collection, $through, queued: true) as $_) {
            }
        });
        $cohort = new RtReplicaCohort();
        $cohort->add(self::ROWS, 'row');
        $confirmation->holdReplicaFreeze($old, $cohort->capture());
        $confirmation->holdReplicaFreeze($new, $cohort->capture());

        self::assertSame([self::OTHER], $confirmation->availableForQuery([self::ROWS, self::OTHER]));
        $ownsRows = true;
        self::assertTrue($confirmation->admits(self::ROWS, 1, 1));
        $ownsRows = false;
        self::assertFalse($confirmation->admits(self::ROWS, 2, 1));
        $finished = $confirmation->finishReplicaFreeze($old);
        foreach ($finished as $_) {
        }
        self::assertSame([], $finished->getReturn());
        self::assertTrue($confirmation->isAwaited(self::ROWS));
        $finished = $confirmation->finishReplicaFreeze($new);
        foreach ($finished as $_) {
        }
        self::assertSame([self::ROWS], $finished->getReturn());
        self::assertTrue($confirmation->admits(self::ROWS, 2, 1));
    }

    #[TestWith([4, false])]
    #[TestWith([512, false])]
    #[TestWith([512, true])]
    public function testTheFirstCopyWaitsForItsFiniteLossReadinessCheck(int $losses, bool $tailHoldsCopy): void
    {
        $gate = $this->confirmation;
        $gate->awaitPeers(true);
        $gate->announce([self::ROWS, self::OTHER], [], null);
        $checks = [];
        $gate->observeReplicaFreezeReadiness(static function (string $collection, int $through) use (&$checks, $gate): void {
            $checks[] = $gate->checkReplicaFreezeReadiness($collection, $through, queued: true);
        });
        $unrelated = new RtReplicaCohort();
        $unrelated->add(self::OTHER, 'row');
        $related = new RtReplicaCohort();
        $related->add(self::ROWS, 'row');
        $sessions = [];
        for ($position = 1; $position <= $losses; ++$position) {
            $session = $this->session('unrelated-' . $position);
            $sessions[] = $session;
            $gate->holdReplicaFreeze($session, ($tailHoldsCopy && $position === $losses ? $related : $unrelated)->capture());
        }

        self::assertFalse($gate->admits(self::ROWS, 1, 1), 'The request takes its place before any loss is visited');
        self::assertCount(1, $checks);
        [$check] = $checks;
        $visits = 0;
        while ($check->valid()) {
            self::assertFalse($gate->admits(self::ROWS, 1, 2));
            self::assertCount(1, $checks, 'A repeated admission shares the outstanding check');
            $check->next();
            ++$visits;
        }
        self::assertSame($losses, $visits);
        self::assertSame(!$tailHoldsCopy, $gate->admits(self::ROWS, 1, 2));
        if ($tailHoldsCopy) {
            $release = $gate->finishReplicaFreeze($session);
            foreach ($release as $_) {
            }
            self::assertSame([self::ROWS], $release->getReturn());
            self::assertTrue($gate->admits(self::ROWS, 1, 2));
        }
        self::assertSame(2, $gate->takeWaitingWorkers(self::ROWS)[1]->announcement);
    }

    public function testAnAlreadyCuedCopyCheckKeepsTheBlockerFoundByAnEarlierOffer(): void
    {
        $gate = $this->confirmation;
        $gate->awaitPeers(true);
        $gate->announce([self::ROWS], [], null);
        $first = $this->session('first');
        $second = $this->session('second');
        $cohort = new RtReplicaCohort();
        $cohort->add(self::ROWS, 'row');
        $gate->holdReplicaFreeze($first, $cohort->capture());
        $gate->holdReplicaFreeze($second, $cohort->capture());
        $queued = null;
        $gate->observeReplicaFreezeReadiness(static function (string $collection, int $through) use ($gate, &$queued): void {
            $queued = $gate->checkReplicaFreezeReadiness($collection, $through, queued: true);
        });
        self::assertFalse($gate->admits(self::ROWS, 1, 1));

        $through = $gate->uncheckedReplicaFreezeTail(self::ROWS);
        foreach ($gate->checkReplicaFreezeReadiness(self::ROWS, $through) as $_) {
        }
        foreach ($queued as $_) {
        }
        $released = $gate->finishReplicaFreeze($second);
        foreach ($released as $_) {
        }
        self::assertSame([], $released->getReturn());
        self::assertFalse($gate->admits(self::ROWS, 1, 1), 'The first exact loss still holds the copy');
        $released = $gate->finishReplicaFreeze($first);
        foreach ($released as $_) {
        }
        self::assertSame([self::ROWS], $released->getReturn());
    }

    public function testLiveRefusalRemainsIncompleteUntilTheSessionEnds(): void
    {
        $confirmation = $this->confirmation;
        $peer = $this->session('peer');
        $confirmation->awaitPeers(true);
        $confirmation->announce([self::ROWS, self::OTHER], [self::ROWS, self::OTHER], 2);
        $confirmation->address($peer, 2, [self::ROWS, self::OTHER], false);
        self::assertSame([], $confirmation->noteAnswered($peer, 2, [self::ROWS]));
        self::assertSame([self::OTHER], $confirmation->addressed(2));
        self::assertTrue($confirmation->isAwaited(self::ROWS));
        self::assertSame([self::ROWS], $confirmation->noteUnreachable($peer));
    }

    public function testLiveAdmissionRefusalCannotLookLikeAnEmptyRoster(): void
    {
        $confirmation = $this->confirmation;
        $peer = $this->session('peer');
        $confirmation->awaitPeers(true);
        $confirmation->announce([self::ROWS], [self::ROWS], 2);
        $confirmation->address($peer, 2, [self::ROWS], false);
        $confirmation->noteAnswered($peer, 2, [self::ROWS], admissionRefused: true);

        self::assertSame([], $confirmation->addressed(2));
        self::assertFalse($confirmation->admits(self::ROWS, 1, 1));
        self::assertSame([self::ROWS], $confirmation->noteUnreachable($peer));
    }

    #[TestWith([39.0, PeerRtSnapshotOutcome::AdmissionRefused])]
    #[TestWith([40.0, PeerRtSnapshotOutcome::TimedOut])]
    #[TestWith([41.0, PeerRtSnapshotOutcome::TimedOut])]
    public function testRefusalIsKnownBeforeItsPortionedWalkAndAfterAClaimRelease(float $at, PeerRtSnapshotOutcome $outcome): void
    {
        $gate = $this->confirmation;
        $peer = $this->session('peer');
        $gate->awaitPeers(true);
        $gate->announce([self::ROWS, self::OTHER, 'local'], [self::ROWS], 2);
        $gate->beginInitialAddress($peer);
        $attempt = $peer->beginSourceInterestAdmission(2, snapshot: true);
        foreach ($gate->readCollections() as $key) {
            $peer->visitSourceInterest($key);
            $gate->address($peer, 2, [$key], snapshot: true);
        }
        $first = $this->waitFor($peer, self::ROWS);
        $this->now = $at;
        $this->deadlines()->refuseAdmission($attempt);
        $walk = $gate->noteAnsweredDelivery($peer, 2, [self::ROWS, self::OTHER, 'local'], admissionRefused: true);
        $walk->current();
        $this->now = 45.0;
        $this->deadlines()->advance();
        self::assertSame($outcome, $first->outcome);

        $gate->requireRemoteCopies([self::OTHER]);
        $during = $this->waitFor($peer, self::OTHER);
        self::assertSame($outcome, $during->outcome);
        foreach ($walk as $_) {
        }
        foreach ($gate->finishInitialAddress($peer) as $_) {
        }
        $gate->requireRemoteCopies(['local']);
        self::assertTrue($gate->versionCoversRelease($peer, 'local'));
        self::assertSame($outcome, $this->waitFor($peer, 'local')->outcome);
        self::assertFalse($gate->admits('local', 8, 1));
    }

    #[TestWith([39.0, null])]
    #[TestWith([40.0, PeerRtSnapshotOutcome::TimedOut])]
    #[TestWith([41.0, PeerRtSnapshotOutcome::TimedOut])]
    public function testFirstPictureUnderLocalClaimKeepsItsVisitDeadline(float $at, ?PeerRtSnapshotOutcome $silent): void
    {
        $gate = $this->confirmation;
        $peer = $this->session('peer');
        $gate->awaitPeers(true);
        $gate->announce([self::ROWS, self::OTHER], [], 2);
        $attempt = $peer->beginSourceInterestAdmission(2, snapshot: true);
        foreach ([self::ROWS, self::OTHER] as $key) {
            $peer->visitSourceInterest($key);
            $gate->address($peer, 2, [$key], snapshot: true);
        }
        $peer->acceptSourceInterest($attempt);
        $gate->addressed(2);
        $answered = $this->waitFor($peer, self::ROWS);
        $unanswered = $this->waitFor($peer, self::OTHER);
        self::assertTrue($gate->admits(self::ROWS, 1, 1));
        self::assertTrue($gate->admits(self::OTHER, 1, 1));
        $this->now = $at;
        $gate->requireRemoteCopies([self::ROWS, self::OTHER]);
        self::assertSame($silent, $unanswered->outcome);
        self::assertSame([self::ROWS], $gate->noteAnswered($peer, 2, [self::OTHER]));
        self::assertSame($silent ?? PeerRtSnapshotOutcome::Answered, $answered->outcome);
        self::assertTrue($gate->admits(self::ROWS, 2, 1));
        self::assertFalse($gate->admits(self::OTHER, 2, 1));
    }

    #[TestWith([39.0, PeerRtSnapshotOutcome::AdmissionRefused])]
    #[TestWith([40.0, PeerRtSnapshotOutcome::TimedOut])]
    public function testChangeAddressedUnderLocalOwnershipKeepsItsOriginalDisposition(float $at, PeerRtSnapshotOutcome $outcome): void
    {
        $gate = $this->confirmation;
        $peer = $this->session('peer');
        $gate->awaitPeers(true);
        $gate->announce([self::ROWS], [], 2);
        $attempt = $peer->beginSourceInterestAdmission(2, snapshot: false);
        $gate->address($peer, 2, [self::ROWS], snapshot: false);
        self::assertTrue($gate->admits(self::ROWS, 1, 1));
        $wait = $this->waitFor($peer, self::ROWS);

        $this->now = $at;
        $this->deadlines()->refuseAdmission($attempt);
        $gate->addressed(2);
        $this->now = 45.0;
        $gate->requireRemoteCopies([self::ROWS]);
        self::assertSame($wait, $this->waitFor($peer, self::ROWS));
        self::assertSame($outcome, $wait->outcome);
        self::assertFalse($gate->admits(self::ROWS, 2, 1));
        self::assertSame([self::ROWS], $gate->noteUnreachable($peer));
        self::assertTrue($gate->admits(self::ROWS, 2, 1));
    }

    public function testAnExpiredFirstPictureSurvivesTwoFullLocalClaims(): void
    {
        $gate = $this->confirmation;
        $peer = $this->session('peer');
        $local = false;
        $gate->observeLocalOwnership(static function () use (&$local): bool {
            return $local;
        }, static fn (): bool => true);
        $gate->awaitPeers(true);
        $gate->announce([self::ROWS], [self::ROWS], 2);
        $gate->beginInitialAddress($peer);
        $attempt = $peer->beginSourceInterestAdmission(2, snapshot: true);
        $peer->visitSourceInterest(self::ROWS);
        $gate->address($peer, 2, [self::ROWS], snapshot: true);
        $peer->acceptSourceInterest($attempt);
        foreach ($gate->finishInitialAddress($peer) as $_) {
        }
        $gate->addressed(2);
        $wait = $this->waitFor($peer, self::ROWS);

        $this->now = 40.0;
        $this->deadlines()->advance();
        self::assertSame(PeerRtSnapshotOutcome::TimedOut, $wait->outcome);
        for ($claim = 0; $claim < 2; ++$claim) {
            $local = true;
            $gate->useLocalCopies([self::ROWS]);
            self::assertTrue($gate->admits(self::ROWS, 1, 1));
            $local = false;
            $gate->requireRemoteCopies([self::ROWS]);
            self::assertFalse($gate->admits(self::ROWS, 2, 1));
        }
        self::assertSame([self::ROWS], $gate->noteAnswered($peer, 2, []));
        self::assertSame([], $gate->noteAnswered($peer, 2, []));
        self::assertSame(PeerRtSnapshotOutcome::TimedOut, $wait->outcome);
    }

    #[TestWith([39.0, PeerRtSnapshotOutcome::SessionEnded])]
    #[TestWith([40.0, PeerRtSnapshotOutcome::TimedOut])]
    public function testAnExactEndAndItsCleanupCanStraddleTheDeadline(float $endAt, PeerRtSnapshotOutcome $expected): void
    {
        $gate = $this->confirmation;
        $peer = $this->session('peer');
        $gate->awaitPeers(true);
        $gate->announce([self::ROWS], [self::ROWS], 2);
        $gate->address($peer, 2, [self::ROWS], snapshot: false);
        $gate->addressed(2);
        $wait = $this->waitFor($peer, self::ROWS);

        $this->now = $endAt;
        $peer->session->end(PeerSessionEndReason::Silence);
        $this->now = 41.0;
        $this->deadlines()->advance();
        self::assertSame($expected, $wait->outcome);
        self::assertFalse($gate->admits(self::ROWS, 1, 1));
        self::assertSame([self::ROWS], $gate->noteUnreachable($peer));
        self::assertSame($expected, $wait->outcome);
    }

    #[TestWith([2])]
    #[TestWith([3])]
    public function testOnlyANewPhysicalInitialAdmissionRefreshesTheWaitThroughAClaim(int $version): void
    {
        $gate = $this->confirmation;
        $peer = $this->session('peer');
        $gate->awaitPeers(true);
        $gate->announce([self::ROWS], [self::ROWS], 2);
        $first = $peer->beginSourceInterestAdmission(2, snapshot: true);
        $peer->visitSourceInterest(self::ROWS);
        $gate->address($peer, 2, [self::ROWS], snapshot: true);
        $refused = $this->waitFor($peer, self::ROWS);
        $this->deadlines()->refuseAdmission($first);
        $gate->noteAnswered($peer, 2, [self::ROWS], admissionRefused: true);
        self::assertSame(PeerRtSnapshotOutcome::AdmissionRefused, $refused->outcome);
        $gate->addressed(2);
        $gate->useLocalCopies([self::ROWS]);
        self::assertTrue($gate->admits(self::ROWS, 1, 1));

        $this->now = 25.0;
        $second = $peer->beginSourceInterestAdmission($version, snapshot: true);
        $peer->visitSourceInterest(self::ROWS);
        $gate->address($peer, $version, [self::ROWS], snapshot: true);
        $peer->acceptSourceInterest($second);
        $wait = $this->waitFor($peer, self::ROWS);
        self::assertNotSame($refused, $wait);
        self::assertNull($wait->outcome);
        self::assertSame(55.0, $wait->deadline);
        self::assertTrue($gate->admits(self::ROWS, 1, 1));
        $gate->requireRemoteCopies([self::ROWS]);
        self::assertFalse($gate->admits(self::ROWS, 1, 2));

        $this->now = 40.0;
        $gate->address($peer, $version, [self::ROWS], snapshot: true);
        self::assertSame($wait, $this->waitFor($peer, self::ROWS));
        $this->deadlines()->advance();
        self::assertNull($wait->outcome);
        $this->now = 55.0;
        self::assertSame([self::ROWS], $gate->noteAnswered($peer, $version, []));
        self::assertSame(PeerRtSnapshotOutcome::TimedOut, $wait->outcome);
        self::assertSame(PeerRtSnapshotOutcome::AdmissionRefused, $refused->outcome);
    }

    public function testAnAcceptedChangeAcrossAGapCannotAdmitNewInterest(): void
    {
        $peer = $this->session('peer');
        $initial = $peer->beginSourceInterestAdmission(2, snapshot: true);
        $peer->visitSourceInterest(self::ROWS);
        $peer->acceptSourceInterest($initial);

        $missed = $peer->beginSourceInterestAdmission(3, snapshot: false);
        $peer->visitSourceInterest(self::ROWS);
        $peer->visitSourceInterest(self::OTHER);
        $this->deadlines()->refuseAdmission($missed);
        self::assertTrue($peer->hasAdmittedRtInterest(self::ROWS, 2));
        self::assertFalse($peer->hasAdmittedRtInterest(self::OTHER, 3));

        $afterGap = $peer->beginSourceInterestAdmission(4, snapshot: false);
        $peer->visitSourceInterest(self::ROWS);
        $peer->visitSourceInterest(self::OTHER);
        $peer->acceptSourceInterest($afterGap);
        self::assertFalse($peer->hasAdmittedRtInterest(self::ROWS, 2));
        self::assertFalse($peer->hasAdmittedRtInterest(self::OTHER, 3));
    }

    public function testTheAnswerAtTheDeadlineRecordsTimeoutBeforeConfirmingTheCopy(): void
    {
        $confirmation = $this->confirmation;
        $peer = $this->session('peer');
        $confirmation->awaitPeers(true);
        $confirmation->announce([self::ROWS], [self::ROWS], 2);
        $confirmation->address($peer, 2, [self::ROWS], false);
        $confirmation->addressed(2);
        self::assertFalse($confirmation->admits(self::ROWS, 1, 1));

        $this->now += 30.0;
        $loop = new EventLoop();
        $this->deadlines()->bind($loop);
        $confirmed = null;
        $loop->createReadyWork(static function () use ($peer, $confirmation, &$confirmed): void {
            $confirmed = $confirmation->noteAnswered($peer, 2, []);
        })->markReady();
        ob_start();
        try {
            $loop->runOnce();
            $this->deadlines()->advance();
            self::assertSame([self::ROWS], $confirmed);
            self::assertSame([], $confirmation->noteAnswered($peer, 2, []));
            self::assertSame([], $confirmation->noteUnreachable($peer));
            self::assertSame([1 => 1], array_map(
                static fn ($request): int => $request->announcement, $confirmation->takeWaitingWorkers(self::ROWS),
            ));
            self::assertSame([], $confirmation->takeWaitingWorkers(self::ROWS));
            $log = (string)ob_get_contents();
            self::assertSame(1, substr_count($log, 'RT snapshot answer from peer, session same-id, version 2, rows:'));
            self::assertStringContainsString('rows: timed out', $log);
        } finally {
            ob_end_clean();
            $this->deadlines()->bind(null);
            $loop->close();
        }
    }

    public function testTheNewReaderPictureIsUsableBeforeAnOldPeriodFinishesRetiring(): void
    {
        $gate = $this->confirmation;
        $peer = $this->session('peer');
        $gate->awaitPeers(true);
        $gate->announce([self::ROWS], [self::ROWS], 2);
        $gate->address($peer, 2, [self::ROWS], snapshot: false);
        $reading = $gate->readInterest(self::ROWS);
        $wait = $this->waitFor($peer, self::ROWS);
        $reply = $gate->noteAnsweredDelivery($peer, 2, []);
        $reply->current();

        $next = $gate->prepareAnnouncement([self::OTHER], [self::OTHER => true]);
        $next->current();
        self::assertTrue($gate->isRead(self::ROWS));
        self::assertFalse($gate->isRead(self::OTHER));
        $next->next();
        ($next->getReturn())(3, false);

        self::assertFalse($gate->isRead(self::ROWS));
        self::assertTrue($gate->admits(self::OTHER, 1, 1));
        self::assertFalse($gate->admits(self::ROWS, 1, 7));
        foreach ($reply as $_) {
        }
        self::assertSame([], $reply->getReturn());
        self::assertNull($wait->outcome);
        foreach ($gate->retireReading(self::ROWS, $reading) as $_) {
        }
        self::assertSame(PeerRtSnapshotOutcome::InterestRemoved, $wait->outcome);
        $gate->announce([self::ROWS, self::OTHER], [self::ROWS], 4);
        self::assertSame([1 => 7], array_map(static fn ($request): int => $request->announcement, $gate->takeWaitingWorkers(self::ROWS)));
        self::assertSame([], $gate->takeWaitingWorkers(self::ROWS));
    }

    public function testAnOldTimerAndOldSessionLeaveTheNextGenerationsWaitIntact(): void
    {
        $confirmation = $this->confirmation;
        $old = $this->session('peer');
        $new = $this->session('peer');
        $confirmation->awaitPeers(true);
        $confirmation->announce([self::ROWS], [self::ROWS], 2);
        $confirmation->address($old, 2, [self::ROWS], false);
        $armAt = $this->now + 30.0;
        $this->now = $armAt;
        $loop = new EventLoop();
        $this->deadlines()->bind($loop);
        $newWait = null;
        $loop->createReadyWork(function () use ($confirmation, $old, $new, &$newWait): void {
            $confirmation->address($new, 2, [self::ROWS], true);
            self::assertSame([], $confirmation->noteUnreachable($old));
            [$newWait] = array_values(new ReflectionProperty(PeerRtSnapshotDeadlines::class, 'active')->getValue($this->deadlines()));
        })->markReady();

        ob_start();
        try {
            $loop->runOnce();
            $this->deadlines()->advance();
            self::assertSame([], $confirmation->addressed(2));
            self::assertSame([], $confirmation->noteAnswered($old, 2, []));
            self::assertFalse($confirmation->admits(self::ROWS, 1, 1));
            self::assertNull($newWait->outcome);
            self::assertSame([self::ROWS], $confirmation->noteAnswered($new, 2, []));
            self::assertSame(PeerRtSnapshotOutcome::Answered, $newWait->outcome);
            self::assertSame([], $confirmation->noteAnswered($new, 2, []));
            self::assertSame([], new ReflectionProperty(PeerRtSnapshotDeadlines::class, 'active')->getValue($this->deadlines()));
            self::assertSame(1, substr_count((string)ob_get_contents(), 'session same-id, version 2, rows: answered'));
        } finally {
            ob_end_clean();
            $this->deadlines()->bind(null);
            $loop->close();
        }
    }

    public function testOneTimerPortionLeavesTheRemainingDueAttemptsForItsNextCallback(): void
    {
        $loop = new EventLoop();
        $peer = $this->session('peer');
        $waits = [];
        for ($index = 0; $index < 128; ++$index) {
            $waits[] = $peer->startRtSnapshotWait('rows-' . $index, version: 2);
        }
        $this->now += 30.0;
        $this->deadlines()->bind($loop);
        try {
            $loop->runOnce();
            self::assertSame(PeerRtSnapshotOutcome::TimedOut, $waits[0]->outcome);
            self::assertNull($waits[array_key_last($waits)]->outcome);
            $loop->runOnce();
            self::assertSame(PeerRtSnapshotOutcome::TimedOut, $waits[array_key_last($waits)]->outcome);
        } finally {
            $this->deadlines()->bind(null);
            $loop->close();
        }
    }

    public function testTwoRepairsOfTheSameSessionKeepTheirOwnWaits(): void
    {
        $confirmation = $this->confirmation;
        $peer = $this->session('peer');
        $confirmation->awaitPeers(true);
        $confirmation->announce([self::ROWS, self::OTHER], [self::ROWS, self::OTHER], 2);
        $confirmation->address($peer, 2, [self::ROWS, self::OTHER], false);
        $confirmation->addressed(2);

        $original = $peer->startRtSnapshotWait(self::ROWS, repairId: 1);
        $other = $peer->startRtSnapshotWait(self::OTHER, repairId: 2);
        $replacement = $peer->startRtSnapshotWait(self::ROWS, repairId: 3);
        $confirmation->reopen($peer, $original);
        $confirmation->reopen($peer, $other);
        $confirmation->reopen($peer, $replacement);
        $confirmation->notePublished(self::ROWS, $peer->nodeId);
        self::assertSame([], $confirmation->noteAnswered($peer, 2, []));
        self::assertSame([], $confirmation->noteRepairAnswered($peer, $original, false));
        self::assertSame([self::OTHER], $confirmation->noteRepairAnswered($peer, $other, false));
        self::assertTrue($confirmation->isAwaited(self::ROWS));
        self::assertSame([self::ROWS], $confirmation->noteRepairAnswered($peer, $replacement, false));
    }

    public function testOnlyTheFirstConfirmationAsksHoldersAndUnreadCollectionsForgetTheirWorkers(): void
    {
        $confirmation = $this->confirmation;
        $peer = $this->session('peer');
        $confirmation->awaitPeers(true);
        $confirmation->announce([self::ROWS], [self::ROWS], 2);
        $confirmation->address($peer, 2, [self::ROWS], false);
        $confirmation->addressed(2);
        $confirmation->notePublished(self::ROWS, $peer->nodeId);
        $confirmation->notePublished(self::OTHER, $peer->nodeId);
        self::assertFalse($confirmation->wasHandedOver(self::OTHER, $peer->nodeId));

        self::assertSame([self::ROWS], $confirmation->takeFirstConfirmed($confirmation->noteAnswered($peer, 2, [])));
        $repair = $peer->startRtSnapshotWait(self::ROWS, repairId: 1);
        $confirmation->reopen($peer, $repair);
        self::assertSame([], $confirmation->takeFirstConfirmed($confirmation->noteRepairAnswered($peer, $repair, false)));
        self::assertTrue($confirmation->wasHandedOver(self::ROWS, $peer->nodeId));
        new ReflectionProperty(PeerServer::class, 'sessions')->setValue($this->server, [$peer->nodeId => $peer]);
        $firstId = PeerRtSnapshotRequestDTO::FIRST_REPAIR_ID;
        $peer->requestRtSnapshot(self::ROWS);
        $first = $peer->rtSnapshotRepair($firstId);
        self::assertNotNull($first);
        $confirmation->reopen($peer, $first);
        self::assertFalse($confirmation->admits(self::ROWS, 1, 2));

        $confirmation->announce([], [], 3);
        self::assertFalse($confirmation->isAwaited(self::ROWS));
        self::assertFalse($confirmation->isRead(self::ROWS));
        self::assertSame([], $confirmation->takeWaitingWorkers(self::ROWS));
        self::assertSame(PeerRtSnapshotOutcome::InterestRemoved, $first->outcome);
        self::assertNull($peer->rtSnapshotRepair($firstId));
        $confirmation->announce([self::ROWS], [self::ROWS], 4);
        self::assertFalse($confirmation->wasHandedOver(self::ROWS, $peer->nodeId));
        $peer->requestRtSnapshot(self::ROWS);
        $next = $peer->rtSnapshotRepair($firstId + 1);
        self::assertNotNull($next);
        self::assertNull($next->outcome);
        self::assertNull($peer->rtSnapshotRepair($firstId));
    }

    private function session(string $nodeId): PeerNodeSession
    {
        return new PeerNodeSession($this->server, $nodeId, 'same-id', 'same-start', static fn () => null);
    }

    private function waitFor(PeerNodeSession $peer, string $key): PeerRtSnapshotWait
    {
        $incomplete = new ReflectionProperty(RtCopyConfirmation::class, 'incomplete')->getValue($this->confirmation);

        return $incomplete[$key][$peer];
    }

    /** @return PeerRtSnapshotDeadlines Active wait owner of the test server */
    private function deadlines(): PeerRtSnapshotDeadlines
    {
        return new ReflectionProperty(PeerServer::class, 'rtSnapshotDeadlines')->getValue($this->server);
    }
}
