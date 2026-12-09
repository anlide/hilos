<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\ProtectedMode;

use Hilos\Backup\BackupScope;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeCirclePosition;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezeIntentPosition;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\FreezeTarget;
use Hilos\Cluster\Peer\Topic\FreezeTopic;
use Hilos\Cluster\Peer\Topic\FreezeWindowSnapshot;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use PHPUnit\Framework\Attributes\TestWith;
use WeakMap;
use Closure;
use Hilos\Cluster\Peer\Topic\FreezeGeneration;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Mail\DTO\MailSendSignalData;
use Hilos\Mail\EmailMessage;
use Hilos\Mail\HilosMailer;
use Hilos\Mail\Template\ProtectedModeSlaveAlertMailTemplate;
use WeakReference;
use Hilos\Database\DTO\ReHydrateVerdict;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeReadyDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Hilos;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\ProtectedMode\DaemonProtectedModeExecutor;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeProgressSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeStateSignalData;
use Hilos\ProtectedMode\LocalFreezeState;
use Hilos\ProtectedMode\ProtectedModeAgentFreezer;
use Hilos\ProtectedMode\ProtectedModeClientNotifier;
use Hilos\ProtectedMode\ProtectedModeExecutor;
use Hilos\ProtectedMode\ProtectedModeFreezeStore;
use Hilos\ProtectedMode\ProtectedModeInitiatorRelay;
use Hilos\ProtectedMode\ProtectedModeMesh;
use Hilos\ProtectedMode\ProtectedModeRefusalCopy;
use Hilos\ProtectedMode\VerifierCircleSnapshot;
use Hilos\Runtime\Exception\Rt\StateCollectionNotFoundException;
use Hilos\Runtime\Exception\RtWriteBackpressureException;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Ordinary\RtOrdinaryQueue;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\State\Item\BackupRuntime;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Tests\Unit\Cluster\Peer\ProtectedModePeerFixture;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMembership;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeAdmitDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeCircleDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeDisableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeEnableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModePassDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeProgressDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeRefreezeDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeVerifyDTO;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeRefreezeSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeVerifySignalData;
use Hilos\Utils\Logger;
use Hilos\Utils\LogLevel;
use ReflectionGenerator;
use ReflectionMethod;
use RuntimeException;

/** Exercises the cluster freeze against owned topic facts, real RT actions and recorded local effects. */
final class ClusterProtectedModeTest extends TestCase
{
    use ProtectedModePeerFixture;
    use ProtectedModeCatchUpRequests;

    private const string SELF = 'node-a';

    private FakeProtectedModeMesh $mesh;

    private FakeProtectedModeExecutor $executor;

    private ClusterProtectedMode $coordinator;

    private FakeClusterInitiatorRelay $relay;

    protected function setUp(): void
    {
        $this->mountProtectedModePeers();
        $this->mesh = new FakeProtectedModeMesh($this->protectedModePeerServer());
        $this->executor = new FakeProtectedModeExecutor();
        $this->executor->applyRuntime = true;
        $this->executor->writeWindow = static function (ProtectedModeQuiesceData $freeze, ?string $acceptKey): void {
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerificationWindow($freeze, $acceptKey);
        };
        $this->coordinator = new ClusterProtectedMode(self::SELF, $this->mesh, $this->executor);
        $this->relay = new FakeClusterInitiatorRelay();
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerProtectedModeInitiatorRelay($this->relay);
        $this->mount();
    }

    protected function tearDown(): void
    {
        Hilos::$cluster = null;
        Hilos::$rt = null;

        $this->restoreProtectedModePeers();
        parent::tearDown();
    }

    /** Dispatch a peer enable with an answer bound to the fixture's original session. */
    private function receiveEnable(string $nodeId, ProtectedModeEnableSignalData $data): void
    {
        $held = $this->mesh->freezeSession($nodeId);
        if ($held === null) {
            $this->coordinator->onEnable($nodeId, $data);
            return;
        }

        $reply = new PeerRequestReply(function (PeerRequestOutcome $outcome, ?Closure $mayAdmit) use ($held): void {
            if ($this->mesh->freezeSession($held->nodeId) !== $held) {
                return;
            }
            $this->mesh->receivedEnableOutcomes[] = $outcome;
            $this->mesh->onEnableOutcome?->__invoke($outcome);
            if ($outcome->outcome === DeliveryOutcome::Done && ($mayAdmit === null || $mayAdmit())) {
                $this->mesh->ready[] = $held->nodeId;
            } elseif ($outcome->outcome === DeliveryOutcome::Refused) {
                $this->mesh->calls[] = ['sendRefused', $held->nodeId, ProtectedModeRefusalCopy::forOutcome($outcome)];
            }
        }, $held->deferredReplies);
        $reply->handle(fn (PeerRequestReply $answer) => $this->coordinator->onEnable($nodeId, $data, $held, $answer));
    }

    private function promote(array $followers = []): void
    {
        $this->mesh->leader = self::SELF;
        foreach ($followers as $node) {
            $this->mesh->connect($node, NodeRole::Master);
        }
        $this->coordinator->onBecameLeader();
        $this->step();
    }

    private function step(int $now = 100): void
    {
        $this->coordinator->tickSlaveSync($now);
        $this->coordinator->tickSlaveSync($now);
    }

    private function freeze(string $id = 'f1:issuer:1', string $type = 'backup', ?int $index = 0): ProtectedModeQuiesceData
    {
        return new ProtectedModeQuiesceData('restore', $type, $index, 'node-b', 'operator', $id);
    }

    private function target(
        ProtectedModeQuiesceData $freeze,
        string $phase = StateProtectedModeRuntime::PHASE_ACTIVATING,
        bool $direct = false,
        bool $closed = false,
        ?FreezeWindowSnapshot $window = null,
    ): FreezeTarget {
        return new FreezeTarget(
            $phase,
            $direct ? StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW : StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
            $closed, ['node-b', self::SELF], $freeze, $window,
        );
    }

    private function follow(?FreezeTarget $target, ?FreezeIntent $evidence = null): PeerNodeSession
    {
        $this->mesh->leader = 'node-b';
        $held = $this->mesh->freezeSession('node-b') ?? $this->mesh->connect('node-b', NodeRole::Master);
        $this->mesh->receive($held, $evidence ?? new FreezeIntent($this->mesh->term, $target, [], []));
        $this->coordinator->onFreezeTopicChanged();
        $this->step();
        return $held;
    }

    private function report(PeerNodeSession $held, ?string $generation, string $phase, bool $ready = true): void
    {
        $this->mesh->receive($held, null, new FreezeApplied($generation, $phase, $ready));
        $this->coordinator->onFreezeTopicChanged();
        $this->step();
    }

    public function testTheSameInstalledFreezeNeedsFreshAuthorityAfterTheLeaderSessionEnds(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $fresh = false;
            $this->coordinator = new ClusterProtectedMode(self::SELF, $this->mesh, $this->executor,
                static function (bool $verdict) use (&$fresh): void {
                    $fresh = $verdict;
                });
            $target = $this->target($this->freeze()->withFreezeAttemptId('restore-attempt'),
                StateProtectedModeRuntime::PHASE_ACTIVE, closed: true);
            $held = $this->follow($target);
            $this->assertFalse($fresh, 'The leader target arrived, but the follower has only started stopping its roster');
            $this->coordinator->onRosterStopped();
            $this->step();
            $this->assertTrue($fresh);
            $this->assertSame($target->descriptor->freezeId, Hilos::$rt->hilosProtectedModeRuntime->freezeId);

            $this->mesh->disconnect($held);
            $this->coordinator->onFreezeTopicChanged();
            $this->assertFalse($fresh, 'The receipt of session loss revokes freshness before a state-machine pass');
            $this->assertSame('restore-attempt', Hilos::$rt->hilosProtectedModeRuntime->freezeAttemptId);
            $this->coordinator->onFreezeAuthorityLost();
            $this->step();
            $this->assertFalse($fresh);

            ++$this->mesh->term;
            $effects = $this->executor->calls;
            $renewed = $this->follow($target);
            $this->assertNotSame($held, $renewed);
            $this->assertTrue($fresh);
            $this->assertSame($effects, $this->executor->calls, 'Confirming the same installed target needs no RT write');
        });
    }

    #[TestWith([false], 'full stop')]
    #[TestWith([true], 'direct window')]
    public function testTheLeaderWaitsForEverySelectedPeerAndTheActualLocalEffect(bool $direct): void
    {
        $this->withDaemonTruthSource(function () use ($direct): void {
            $this->promote(['node-b', 'node-c']);
            $this->receiveEnable('node-b', $direct ? $this->directWindowData() : $this->enableData());
            $phase = $direct ? StateProtectedModeRuntime::PHASE_VERIFYING : StateProtectedModeRuntime::PHASE_ACTIVATING;
            $target = $this->mesh->intent->target;
            self::assertSame($phase, $target->phase);
            self::assertFalse($target->barrierClosed);
            self::assertSame($direct ? ['node-b', 'node-c'] : ['node-b', 'node-c', self::SELF], $target->barrierNodeIds);
            $generation = $target->descriptor->freezeId;
            $this->mesh->positioned = false;
            $this->report($this->mesh->freezeSession('node-b'), $generation, $phase);
            self::assertFalse($this->mesh->intent->target->barrierClosed);
            $this->report($this->mesh->freezeSession('node-c'), $generation, $phase);
            if (!$direct) {
                self::assertSame([self::SELF], $this->coordinator->pendingNodeIds());
                self::assertFalse($this->mesh->intent->target->barrierClosed);
                $this->coordinator->onRosterStopped();
                $this->step();
            }
            $this->step();
            self::assertTrue($this->mesh->intent->target->barrierClosed);
            self::assertSame($direct ? StateProtectedModeRuntime::PHASE_VERIFYING : StateProtectedModeRuntime::PHASE_ACTIVE,
                $this->mesh->intent->target->phase);
            self::assertSame([], $this->mesh->ready);
            $this->mesh->positioned = true;
            $this->coordinator->onFreezeTopicChanged();
            $this->step();
            self::assertSame(['node-b'], $this->mesh->ready);
            self::assertSame($this->mesh->intent->target->phase, $this->mesh->applied->phase);
            self::assertSame($direct ? ['enterVerificationWindow'] : ['enterActivating', 'enterActive'], $this->executor->calls);
        });
    }

    public function testSelectedSessionEndRevokesTheReportAndKeepsTheParticipant(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote(['node-b', 'node-c']);
            $this->receiveEnable('node-b', $this->enableData());
            $generation = $this->mesh->intent->target->descriptor->freezeId;
            $old = $this->mesh->freezeSession('node-c');
            $this->report($old, $generation, StateProtectedModeRuntime::PHASE_ACTIVATING);
            $this->mesh->disconnect($old);
            $this->coordinator->onFreezeTopicChanged();
            $this->coordinator->onRosterStopped();
            $this->step();
            $this->report($this->mesh->freezeSession('node-b'), $generation, StateProtectedModeRuntime::PHASE_ACTIVATING);
            self::assertSame(['node-c'], $this->coordinator->pendingNodeIds());
            self::assertContains('node-c', $this->mesh->intent->target->barrierNodeIds);
            self::assertSame([], $this->mesh->ready);
            $fresh = $this->mesh->connect('node-c', NodeRole::Master);
            $this->coordinator->onFreezeSessionReady($fresh);
            $this->report($old, $generation, StateProtectedModeRuntime::PHASE_ACTIVATING);
            self::assertFalse($this->mesh->intent->target->barrierClosed);
            $this->report($fresh, $generation, StateProtectedModeRuntime::PHASE_ACTIVATING);
            self::assertTrue($this->mesh->intent->target->barrierClosed);
        });
    }

    #[TestWith([false], 'open full freeze')]
    #[TestWith([true], 'direct window')]
    public function testOnlyAnOpenFullBarrierAddsALateSlave(bool $direct): void
    {
        $this->withDaemonTruthSource(function () use ($direct): void {
            $this->promote(['node-b']);
            $this->receiveEnable('node-b', $direct ? $this->directWindowData() : $this->enableData());
            $before = $this->mesh->intent->target->descriptor->freezeId;
            $slave = $this->mesh->connect('node-c', NodeRole::Slave);
            $this->coordinator->onFreezeSessionReady($slave);
            $this->mesh->disconnect($slave);
            if (!$direct) {
                $this->coordinator->onRosterStopped();
                $this->step();
            }
            $this->report($this->mesh->freezeSession('node-b'), $before,
                $direct ? StateProtectedModeRuntime::PHASE_VERIFYING : StateProtectedModeRuntime::PHASE_ACTIVATING);
            $this->step();
            self::assertSame($before, $this->mesh->intent->target->descriptor->freezeId);
            self::assertSame($direct, $this->mesh->intent->target->barrierClosed);
            self::assertSame(!$direct, in_array('node-c', $this->mesh->intent->target->barrierNodeIds, true));
        });
    }

    #[TestWith([false], 'local completion missing')]
    #[TestWith([true], 'prior local completion')]
    public function testPromotionDoesNotRebuildTheOldBarrierFromItsRowOrConnectedPeers(bool $stopped): void
    {
        $this->withDaemonTruthSource(function () use ($stopped): void {
            $freeze = $this->freeze();
            $held = $this->follow($this->target($freeze));
            if ($stopped) {
                $this->coordinator->onRosterStopped();
                $this->step();
            }
            $this->mesh->receive($held, $this->mesh->freezePicture($held)->intent,
                new FreezeApplied($freeze->freezeId, StateProtectedModeRuntime::PHASE_ACTIVATING, true));
            $this->mesh->term = 2;
            $this->promote(['node-c']);
            self::assertNull($this->mesh->intent->target);
            self::assertSame([], $this->mesh->ready);
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertSame($stopped, $this->mesh->applied?->barrierReady === true);
            self::assertSame(['enterActivating'], $this->executor->calls);
        });
    }

    public function testPromotionKeepsReplacementEvidenceWithTheUnprovenFullTarget(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $old = $this->freeze();
            $next = $this->target($this->freeze('f1:successor:1'));
            $this->follow($next, (new FreezeIntent(1, $next, [], []))->withRelease($old->freezeId, $next));
            $this->coordinator->onRosterStopped();
            $this->step();
            ++$this->mesh->term;
            $this->promote();

            self::assertNull($this->mesh->intent->target);
            self::assertFalse($this->mesh->intent->allowsRelease($old->freezeId));
            self::assertSame($next->descriptor->freezeId, Hilos::$rt->hilosProtectedModeRuntime->freezeId);
            $this->coordinator->onDisable(self::SELF, 'backup', 0);
            self::assertTrue($this->mesh->intent->allowsRelease($old->freezeId));
            self::assertTrue($this->mesh->intent->allowsRelease($next->descriptor->freezeId));
        });
    }

    public function testPromotionClosesTheFixedDirectBarrierWithFreshFactsAndAnswersOnlyTheLiveRetry(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze('opaque-window', 'index', null);
            $target = $this->target($freeze, StateProtectedModeRuntime::PHASE_VERIFYING, direct: true);
            $held = $this->follow($target);
            $retry = $this->directWindowData(operation: $freeze->operation);
            $this->coordinator->requestEnable($retry);
            Hilos::$rt->hilosProtectedModeRuntime->actions->issuePass('local-pass');
            $this->mesh->disconnect($held);
            $this->coordinator->onFreezeAuthorityLost();
            ++$this->mesh->term;
            $this->promote(['node-c']);

            self::assertSame($target->barrierNodeIds, $this->coordinator->quiesceNodeIds());
            self::assertSame(['node-b'], $this->coordinator->pendingNodeIds());
            self::assertFalse($this->mesh->intent->target->barrierClosed);
            $fresh = $this->mesh->connect('node-b', NodeRole::Master);
            $this->coordinator->onFreezeSessionReady($fresh);
            $this->report($held, $freeze->freezeId, StateProtectedModeRuntime::PHASE_VERIFYING);
            self::assertFalse($this->mesh->intent->target->barrierClosed);
            $this->report($fresh, $freeze->freezeId, StateProtectedModeRuntime::PHASE_VERIFYING);

            self::assertTrue($this->mesh->intent->target->barrierClosed);
            self::assertSame([], $this->mesh->ready);
            $this->receiveEnable('node-b', $this->directWindowData());
            $this->step();
            self::assertSame([], $this->mesh->ready);
            self::assertSame(['sendRefused', 'node-b', ProtectedModeRefusalCopy::ANOTHER_OPERATION], end($this->mesh->calls));
            $this->receiveEnable('node-b', $retry);
            $this->step();
            self::assertSame(['node-b'], $this->mesh->ready);
            self::assertSame(['local-pass'], Hilos::$rt->hilosProtectedModeRuntime->passHashes);
            self::assertSame(['importLocalFreeze'], $this->executor->calls);
        });
    }

    public function testPromotionCatchesUpToAProvenFullClosureAfterItsOutstandingStop(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze();
            $target = $this->target($freeze, StateProtectedModeRuntime::PHASE_ACTIVE, closed: true);
            $this->follow($target);
            ++$this->mesh->term;
            $this->promote();
            self::assertNull($this->mesh->intent?->target);
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, Hilos::$rt->hilosProtectedModeRuntime->phase);
            $this->coordinator->onRosterStopped();
            $this->step();
            self::assertEquals($target, $this->mesh->intent?->target);
            self::assertSame($this->mesh->term, $this->mesh->intent->term);
            self::assertSame([], $this->mesh->ready);
            $this->receiveEnable('node-b', $this->enableData());
            $this->step();
            self::assertSame(['node-b'], $this->mesh->ready);
            self::assertSame(['enterActivating', 'importLocalFreeze'], $this->executor->calls);
        });
    }

    public function testAnAbsentSelectedPeerStillOwesCatchUpWhenTheSuccessorInheritsAClosedTarget(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze();
            $target = $this->target($freeze, StateProtectedModeRuntime::PHASE_ACTIVE, closed: true);
            $held = $this->follow($target);
            $this->coordinator->onRosterStopped();
            $this->step();
            $this->mesh->disconnect($held);
            ++$this->mesh->term;
            $this->promote();

            self::assertEquals($target, $this->mesh->intent->target);
            self::assertSame([], $this->coordinator->pendingNodeIds());
            $requests = $this->catchUpRequests($this->coordinator);
            self::assertSame([$freeze->freezeId], array_keys($requests[$held->nodeId] ?? []));
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $requests[$held->nodeId][$freeze->freezeId]['phase'] ?? null);
        });
    }

    public function testPromotionReconcilesTheAttemptWithoutRepeatingAnInstalledFullStop(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze()->withFreezeAttemptId('attempt-a');
            $target = $this->target($freeze, StateProtectedModeRuntime::PHASE_ACTIVE, closed: true);
            $held = $this->follow($target);
            $this->coordinator->onRosterStopped();
            $this->step();
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            self::assertSame('attempt-a', $view->freezeAttemptId);
            $view->actions->importLocalFreeze(new LocalFreezeState(
                $freeze->withFreezeAttemptId(null),
                $target->entryMode,
                $target->phase,
                new FreezeWindowSnapshot([], [], 0, []),
            ));

            $this->executor->calls = [];
            $this->mesh->disconnect($held);
            ++$this->mesh->term;
            $this->promote();
            self::assertEquals($target, $this->mesh->intent->target);
            self::assertSame('attempt-a', $view->freezeAttemptId);
            self::assertSame(['importLocalFreeze'], $this->executor->calls);
            self::assertSame([], $this->mesh->ready);
        });
    }

    public function testPromotionFinishesAFullWindowAfterResumeWithoutRepeatingItsDatabaseWork(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze();
            $target = $this->target($freeze, StateProtectedModeRuntime::PHASE_VERIFYING, closed: true);
            $this->follow($target);
            $this->coordinator->onRosterStopped();
            $this->step();
            self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertSame(['enterActivating', 'catchUpLocalDatabase', 'importLocalFreeze', 'enterVerifying'], $this->executor->calls);

            ++$this->mesh->term;
            $this->promote();
            self::assertNull($this->mesh->intent?->target);
            $this->coordinator->onRosterResumed();
            $this->step();
            self::assertTrue($this->mesh->intent->target->barrierClosed);
            self::assertSame($this->mesh->term, $this->mesh->intent->term);
            self::assertEquals(new FreezeApplied($freeze->freezeId, StateProtectedModeRuntime::PHASE_VERIFYING, false), $this->mesh->applied);
            self::assertSame(['enterActivating', 'catchUpLocalDatabase', 'importLocalFreeze', 'enterVerifying', 'finishVerifying'],
                $this->executor->calls);
            self::assertSame([], $this->mesh->ready);
        });
    }

    #[TestWith([true], 'accepted explicit release')]
    #[TestWith([false], 'release was never observed')]
    public function testPromotionRepublishesOnlyKnownReleaseAndRevalidatesTheDatabaseCallback(bool $accepted): void
    {
        $this->withDaemonTruthSource(function () use ($accepted): void {
            $this->executor->delayDatabase = true;
            $freeze = $this->freeze();
            $held = $this->follow($this->target($freeze, StateProtectedModeRuntime::PHASE_ACTIVE, closed: true));
            $this->coordinator->onRosterStopped();
            $this->step();
            $this->follow(null, new FreezeIntent(1, null, $accepted ? ['issuer' => 3] : ['other-issuer' => 3], ['opaque-exact']));
            $this->mesh->disconnect($held);
            $this->coordinator->onFreezeAuthorityLost();
            ++$this->mesh->term;
            $this->promote();

            self::assertSame($accepted, $this->mesh->intent->allowsRelease($freeze->freezeId));
            self::assertTrue($this->mesh->intent->allowsRelease('opaque-exact'));
            self::assertFalse($this->mesh->intent->allowsRelease('opaque'));
            self::assertFalse($this->mesh->intent->allowsRelease('f1:issuer:4'));
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
            if ($accepted) {
                ($this->executor->databaseContinuations[0])(new ReHydrateVerdict(null, null, true, []));
                $this->step();
                self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
                self::assertCount(2, $this->executor->databaseContinuations);
                ($this->executor->databaseContinuations[1])(new ReHydrateVerdict(null, null, true, []));
                $this->step();
                $this->coordinator->onRosterResumed();
                $this->step();
                self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
                self::assertEquals(new FreezeApplied($freeze->freezeId, StateProtectedModeRuntime::PHASE_INACTIVE, false), $this->mesh->applied);
            } else {
                self::assertSame([], $this->executor->databaseContinuations);
                self::assertNotContains('enterInactive', $this->executor->calls);
            }
        });
    }

    public function testTheReturningOwnerKeepsItsOwnOpenFullRosterEvenBeforeItsLastPublication(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote(['node-b']);
            $this->receiveEnable('node-b', $this->enableData());
            $generation = $this->mesh->intent->target->descriptor->freezeId;
            $this->coordinator->onRosterStopped();
            $this->step();
            $slave = $this->mesh->connect('node-c', NodeRole::Slave);
            $this->coordinator->onFreezeSessionReady($slave);
            self::assertNotContains('node-c', $this->mesh->intent->target->barrierNodeIds);
            $this->mesh->disconnect($slave);
            $this->coordinator->onLostLeadership();
            ++$this->mesh->term;
            $this->promote();
            $this->report($this->mesh->freezeSession('node-b'), $generation, StateProtectedModeRuntime::PHASE_ACTIVATING);
            self::assertSame(['node-c'], $this->coordinator->pendingNodeIds());
            self::assertFalse($this->mesh->intent->target->barrierClosed);
            $fresh = $this->mesh->connect('node-c', NodeRole::Slave);
            $this->coordinator->onFreezeSessionReady($fresh);
            $this->report($fresh, $generation, StateProtectedModeRuntime::PHASE_ACTIVATING);
            self::assertTrue($this->mesh->intent->target->barrierClosed);
            self::assertSame($generation, $this->mesh->intent->target->descriptor->freezeId);
            self::assertSame(['enterActivating', 'enterActive'], $this->executor->calls);
            self::assertSame([], $this->mesh->ready);
        });
    }

    public function testTheSuccessorPublishesDisableBeforeItsOwnDatabaseCatchUpFinishes(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze();
            $this->follow($this->target($freeze, StateProtectedModeRuntime::PHASE_ACTIVE, closed: true));
            $this->coordinator->onRosterStopped();
            $this->step();
            $this->executor->delayDatabase = true;
            $this->follow($this->target($freeze, StateProtectedModeRuntime::PHASE_VERIFYING, closed: true));
            self::assertCount(1, $this->executor->databaseContinuations);
            ++$this->mesh->term;
            $this->promote();
            $this->coordinator->onDisable('node-b', 'backup', 0);

            self::assertTrue($this->mesh->intent->allowsRelease($freeze->freezeId));
            self::assertNull($this->mesh->intent->target);
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertNotContains('enterInactive', $this->executor->calls);

            ($this->executor->databaseContinuations[0])(new ReHydrateVerdict(null, null, true, []));
            $this->step();
            self::assertCount(2, $this->executor->databaseContinuations);
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertNotContains('enterInactive', $this->executor->calls);

            ($this->executor->databaseContinuations[1])(new ReHydrateVerdict(null, null, true, []));
            $this->step();
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertEquals(new FreezeApplied($freeze->freezeId, StateProtectedModeRuntime::PHASE_ACTIVE, true), $this->mesh->applied);
            self::assertNotContains('finishLift', $this->executor->calls);
            $this->coordinator->onRosterResumed();
            $this->step();
            self::assertEquals(new FreezeApplied($freeze->freezeId, StateProtectedModeRuntime::PHASE_INACTIVE, false), $this->mesh->applied);
            self::assertSame('finishLift', end($this->executor->calls));
        });
    }

    #[TestWith(['earlier term'])]
    #[TestWith(['other initiator'])]
    #[TestWith(['no predecessor release'])]
    public function testTheSuccessorLimitsDisableToTheLocallyAuthorizedGeneration(string $change): void
    {
        $this->withDaemonTruthSource(function () use ($change): void {
            $old = $this->freeze();
            $this->follow($this->target($old));
            $next = $this->target($this->freeze('f1:replacement:1', $change === 'other initiator' ? 'different' : 'backup'));
            $term = $this->mesh->term;
            if ($change === 'earlier term') {
                ++$this->mesh->term;
            }
            $intent = new FreezeIntent($term, $next, [], []);
            $this->follow($next, $change === 'no predecessor release' ? $intent : $intent->withRelease($old->freezeId, $next));
            ++$this->mesh->term;
            $this->promote();
            $this->coordinator->onDisable(self::SELF, 'backup', 0);

            self::assertTrue($this->mesh->intent->allowsRelease($old->freezeId));
            self::assertFalse($this->mesh->intent->allowsRelease($next->descriptor->freezeId));
            self::assertSame($old->freezeId, Hilos::$rt->hilosProtectedModeRuntime->freezeId);
            self::assertNull($this->mesh->applied);
        });
    }

    #[TestWith([false], 'release from the earlier term')]
    #[TestWith([true], 'release on an ended session')]
    public function testAnUnacceptedReleaseCannotLiftARestoredWindowOnPromotion(bool $ended): void
    {
        $this->withDaemonTruthSource(function () use ($ended): void {
            $freeze = $this->freeze('opaque-window', 'index', null);
            $row = Hilos::$rt->hilosProtectedModeRuntime;
            $row->actions->enterVerificationWindow($freeze, 'local-key');
            $this->mesh->leader = 'node-b';
            $held = $this->mesh->connect('node-b', NodeRole::Master);
            $term = $this->mesh->term;
            if ($ended) {
                $this->mesh->disconnect($held);
                $this->mesh->connect('node-b', NodeRole::Master);
            } else {
                ++$this->mesh->term;
            }
            $this->mesh->receive($held, new FreezeIntent($term, null, [], [$freeze->freezeId]));
            $this->coordinator->onFreezeTopicChanged();
            $this->step();
            $this->coordinator->onFreezeAuthorityLost();
            ++$this->mesh->term;
            ob_start();
            try {
                $this->promote();
            } finally {
                $diagnostic = ob_get_clean();
            }
            self::assertFalse($this->mesh->intent->allowsRelease($freeze->freezeId));
            self::assertNull($this->mesh->intent->target);
            self::assertNull($this->mesh->applied);
            self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $row->phase);
            self::assertSame('local-key', $row->initiatorAcceptKey);
            self::assertStringContainsString("remains closed without release evidence for '{$freeze->freezeId}'", $diagnostic);
            self::assertSame([], $this->executor->calls);
            self::assertSame([], $this->mesh->ready);
        });
    }

    public function testLateMasterStopsOnceAndOnlyThenAppliesTheClosedTarget(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $target = $this->target($this->freeze(), StateProtectedModeRuntime::PHASE_ACTIVE, closed: true);
            $this->follow($target);
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertNull($this->mesh->applied);
            $this->follow($target);
            self::assertSame(['enterActivating'], $this->executor->calls);
            $this->coordinator->onRosterStopped();
            $this->step();
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertEquals(new FreezeApplied($target->descriptor->freezeId, StateProtectedModeRuntime::PHASE_ACTIVE, true),
                $this->mesh->applied);
            $before = $this->executor->calls;
            $this->follow($target);
            self::assertSame($before, $this->executor->calls);
        });
    }

    #[TestWith([NodeRole::Master], 'late master')]
    #[TestWith([NodeRole::Slave], 'late slave')]
    public function testAFullVerifyingTargetWaitsForDatabaseAndRosterAndOnlyTheSlaveImportsRights(NodeRole $role): void
    {
        $this->withDaemonTruthSource(function () use ($role): void {
            $this->mesh->role = $role;
            $this->executor->delayDatabase = true;
            $window = new FreezeWindowSnapshot(['pass'], ['admitted'], 2, ['circle']);
            $target = $this->target($this->freeze(), StateProtectedModeRuntime::PHASE_VERIFYING, closed: true, window: $window);
            $this->follow($target);
            $this->coordinator->onRosterStopped();
            $this->step();
            self::assertSame(['enterActivating', 'catchUpLocalDatabase'], $this->executor->calls);
            self::assertNull($this->mesh->applied);
            ($this->executor->databaseContinuations[0])(new ReHydrateVerdict(null, null, true, []));
            $this->step();
            self::assertNull($this->mesh->applied);
            self::assertNotContains('finishVerifying', $this->executor->calls);
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $view->phase);
            self::assertSame($role === NodeRole::Slave ? $window->passHashes : [], $view->passHashes);
            self::assertSame($role === NodeRole::Slave ? $window->admittedSessionTokenHashes : [], $view->admittedSessionTokenHashes);
            self::assertSame($role === NodeRole::Slave ? $window->circleNamedCount : 0, $view->circleNamedCount);
            self::assertSame($role === NodeRole::Slave ? $window->circleSessionTokenHashes : [], $view->circleSessionTokenHashes);
            $this->coordinator->onRosterResumed();
            $this->step();
            self::assertSame('finishVerifying', end($this->executor->calls));
            self::assertEquals(new FreezeApplied($target->descriptor->freezeId, StateProtectedModeRuntime::PHASE_VERIFYING, false),
                $this->mesh->applied);
        });
    }

    #[TestWith([false], 'unknown release')]
    #[TestWith([true], 'same issuer release')]
    public function testFullLiftRequiresExplicitEvidenceThenReportsTheRemovedGeneration(bool $known): void
    {
        $this->withDaemonTruthSource(function () use ($known): void {
            $target = $this->target($this->freeze());
            $this->follow($target);
            $this->coordinator->onRosterStopped();
            $this->step();
            $evidence = new FreezeIntent(1, null, $known ? ['issuer' => 3] : ['another-issuer' => 3], []);
            $this->follow(null, $evidence);
            if (!$known) {
                self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, Hilos::$rt->hilosProtectedModeRuntime->phase);
                self::assertNotContains('enterInactive', $this->executor->calls);
                return;
            }
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $this->mesh->applied->phase);
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
            $this->coordinator->onRosterResumed();
            $this->step();
            self::assertEquals(new FreezeApplied($target->descriptor->freezeId, StateProtectedModeRuntime::PHASE_INACTIVE, false),
                $this->mesh->applied);
            self::assertSame('finishLift', end($this->executor->calls));
        });
    }

    #[TestWith([false, false], 'direct terminal write')]
    #[TestWith([true, false], 'full terminal write and resume')]
    #[TestWith([false, true], 'authority moves before the reserve drains')]
    public function testLiftEffectsWaitForTheTerminalWriteInTheServiceReserve(bool $full, bool $authorityMoves): void
    {
        $directory = (string) tempnam(sys_get_temp_dir(), 'hilos-freeze-lift');
        unlink($directory);
        mkdir($directory);
        $logFile = EnvConstants::DAEMON_LOG_FILE->name;
        $previousLogFile = getenv($logFile);
        putenv($logFile . '=' . $directory . '/daemon.log');
        $store = new ProtectedModeFreezeStore();
        RtTruthSourceRegistry::registerDaemon(BackupRuntime::RT_ITEM);
        try {
            $this->withDaemonTruthSource(function () use ($store, $full, $authorityMoves): void {
                $this->coordinator = new ClusterProtectedMode(self::SELF, $this->mesh, new DaemonProtectedModeExecutor($store));
                $view = Hilos::$rt->hilosProtectedModeRuntime;
                $effects = [];
                $freezer = $this->createStub(ProtectedModeAgentFreezer::class);
                $freezer->method('resumeAgentsForProtectedMode')->willReturnCallback(static function () use (&$effects, $view, $store): void {
                    $effects[] = ['resume', $view->phase, $store->load()?->freezeId];
                });
                $notifier = $this->createStub(ProtectedModeClientNotifier::class);
                $notifier->method('notifyProtectedModeState')->willReturnCallback(
                    static function (ProtectedModeStateSignalData $state) use (&$effects, $view, $store): void {
                        if (!$state->active) {
                            $effects[] = ['announce', $view->phase, $store->load()?->freezeId];
                        }
                    },
                );
                Hilos::$cluster->registerProtectedModeAgentFreezer($freezer);
                Hilos::$cluster->registerProtectedModeClientNotifier($notifier);
                $this->promote();
                $data = $full ? $this->enableData() : $this->directWindowData();
                $this->coordinator->onEnable(self::SELF, $data);
                if ($full) {
                    $this->coordinator->onRosterStopped();
                }
                $this->step();
                $generation = $view->freezeId;
                $priorFact = $this->mesh->applied;
                self::assertNotNull($priorFact);
                self::assertSame($generation, $store->load()?->freezeId);

                Hilos::$rt->mountFeatureItem(BackupRuntime::RT_ITEM, BackupRuntime::create());
                $backup = Hilos::$rt->hilosBackupRuntime;
                $backup->actions->markRunning('finished-backup', BackupScope::FULL);
                RtOrdinaryAdmission::bindSourceQueue(new RtOrdinaryQueue(RtRowArena::process(), maxCleanupOperations: 1));
                $room = false;
                RtOrdinaryAdmission::consumeBy(static function () use (&$room): bool {
                    return $room;
                });
                $backup->actions->clearRunning();
                self::assertFalse($backup->running);

                $this->coordinator->onDisable(self::SELF, $data->initiatorAgentType, $data->initiatorAgentIndex);
                $this->step();
                self::assertSame(1, RtOrdinaryAdmission::owedRemovals());
                self::assertSame($full ? StateProtectedModeRuntime::PHASE_DEACTIVATING : StateProtectedModeRuntime::PHASE_VERIFYING,
                    $view->phase);
                self::assertSame($generation, $store->load()?->freezeId);
                self::assertSame([], $effects);
                self::assertSame($priorFact, $this->mesh->applied);

                if ($authorityMoves) {
                    $this->mesh->leader = 'node-b';
                    ++$this->mesh->term;
                }
                $room = true;
                RtOrdinaryAdmission::handOnCommitted();
                self::assertSame(0, RtOrdinaryAdmission::owedRemovals());
                if ($authorityMoves) {
                    self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $view->phase);
                    self::assertSame($generation, $store->load()?->freezeId);
                    self::assertSame([], $effects);
                    self::assertSame($priorFact, $this->mesh->applied);

                    $this->coordinator->onLostLeadership();
                    $next = $this->target($this->freeze('f1:successor:1'), StateProtectedModeRuntime::PHASE_VERIFYING, direct: true);
                    $this->follow($next, (new FreezeIntent($this->mesh->term, $next, [], []))->withRelease($generation, $next));
                    self::assertSame($next->descriptor->freezeId, $store->load()?->freezeId);
                    self::assertSame([], $effects);
                    self::assertEquals(new FreezeApplied($next->descriptor->freezeId, StateProtectedModeRuntime::PHASE_VERIFYING, true),
                        $this->mesh->applied);
                    return;
                }
                $this->step();
                self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $view->phase);
                self::assertNull($store->load());
                $resumed = ['resume', StateProtectedModeRuntime::PHASE_INACTIVE, null];
                if ($full) {
                    self::assertSame([$resumed], $effects);
                    self::assertSame($priorFact, $this->mesh->applied);
                    $this->coordinator->onRosterResumed();
                    $this->step();
                }
                $announced = ['announce', StateProtectedModeRuntime::PHASE_INACTIVE, null];
                self::assertSame($full ? [$resumed, $announced] : [$announced], $effects);
                self::assertEquals(new FreezeApplied($generation, StateProtectedModeRuntime::PHASE_INACTIVE, false), $this->mesh->applied);
            });
        } finally {
            RtOrdinaryAdmission::reset();
            RtTruthSourceRegistry::unregisterDaemon(BackupRuntime::RT_ITEM);
            $store->forget();
            rmdir($directory);
            putenv($previousLogFile === false ? $logFile : $logFile . '=' . $previousLogFile);
        }
    }

    #[TestWith([false], 'continuous authority')]
    #[TestWith([true], 'same authority after quorum returns')]
    public function testReplacingAStoppedFullFreezeWithDirectWaitsForRosterAndCircleBeforeNotifyingTabs(bool $loseQuorum): void
    {
        $directory = (string) tempnam(sys_get_temp_dir(), 'hilos-freeze-direct');
        unlink($directory);
        mkdir($directory);
        $logFile = EnvConstants::DAEMON_LOG_FILE->name;
        $previousLogFile = getenv($logFile);
        putenv($logFile . '=' . $directory . '/daemon.log');
        $store = new ProtectedModeFreezeStore();
        try {
            $this->withDaemonTruthSource(function () use ($store, $loseQuorum): void {
                $this->coordinator = new ClusterProtectedMode(self::SELF, $this->mesh, new DaemonProtectedModeExecutor($store));
                $database = null;
                $sink = $this->createMock(DbSyncSink::class);
                $sink->expects($this->once())->method('catchUpProtectedModeDatabase')
                    ->willReturnCallback(static function (Closure $onComplete) use (&$database): void {
                        $database = $onComplete;
                    });
                Hilos::$cluster->registerDbSyncSink($sink);
                $resume = null;
                $freezer = $this->createMock(ProtectedModeAgentFreezer::class);
                $freezer->expects($this->once())->method('stopAgentsForProtectedMode');
                $freezer->expects($this->once())->method('resumeAgentsForProtectedMode')
                    ->willReturnCallback(function () use (&$resume): void {
                        $resume = $this->coordinator->onRosterResumed(...);
                    });
                Hilos::$cluster->registerProtectedModeAgentFreezer($freezer);
                $announcements = [];
                $notifier = $this->createMock(ProtectedModeClientNotifier::class);
                $notifier->method('notifyProtectedModeState')->willReturnCallback(
                    static function (ProtectedModeStateSignalData $state) use (&$announcements): void {
                        $announcements[] = $state->acceptsPass ? 'early-pass' : 'frozen';
                    },
                );
                $notifier->method('notifyProtectedModeLockedOutState')->willReturnCallback(
                    static function () use (&$announcements): void {
                        $announcements[] = 'locked';
                    },
                );
                $notifier->method('reassessPagesOfSession')->willReturnCallback(
                    static function (string $hash) use (&$announcements): void {
                        $announcements[] = $hash;
                    },
                );
                Hilos::$cluster->registerProtectedModeClientNotifier($notifier);

                $old = $this->freeze();
                $this->follow($this->target($old, StateProtectedModeRuntime::PHASE_ACTIVE, closed: true));
                $this->coordinator->onRosterStopped();
                $this->step();
                $oldFact = $this->mesh->applied;
                $direct = $this->freeze('f1:issuer:2', 'index', null);
                $target = $this->target($direct, StateProtectedModeRuntime::PHASE_VERIFYING, direct: true, closed: true);
                $this->follow($target, (new FreezeIntent(1, $target, [], []))->withRelease($old->freezeId, $target));
                $view = Hilos::$rt->hilosProtectedModeRuntime;
                self::assertInstanceOf(Closure::class, $database);
                self::assertNull($resume);
                self::assertSame($old->freezeId, $view->freezeId);
                self::assertSame(['frozen'], $announcements);

                $database(new ReHydrateVerdict(null, null, true, []));
                $this->step();
                self::assertSame($direct->freezeId, $view->freezeId);
                self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $view->phase);
                self::assertInstanceOf(Closure::class, $resume);
                self::assertSame($oldFact, $this->mesh->applied);
                self::assertSame(['frozen'], $announcements);

                $snapshot = new VerifierCircleSnapshot(1, ['circle-member']);
                $this->coordinator->onCircle($this->mesh->freezeSession('node-b'), 'index', null, $snapshot);
                $this->step();
                self::assertSame([], $view->circleSessionTokenHashes);
                self::assertSame(['frozen'], $announcements);
                if ($loseQuorum) {
                    $this->mesh->term = null;
                    $this->coordinator->onFreezeAuthorityLost();
                    $resume();
                    $this->step();
                    self::assertSame($oldFact, $this->mesh->applied);
                    self::assertSame(['frozen'], $announcements);
                    $this->mesh->term = 1;
                    $this->coordinator->onFreezeTopicChanged();
                } else {
                    $resume();
                }
                $this->step();
                self::assertEquals(new FreezeApplied($direct->freezeId, StateProtectedModeRuntime::PHASE_VERIFYING, true),
                    $this->mesh->applied);
                self::assertSame($snapshot->sessionTokenHashes, $view->circleSessionTokenHashes);
                self::assertSame(['frozen', 'locked', 'operator', 'circle-member'], $announcements);

                $this->coordinator->onCircle($this->mesh->freezeSession('node-b'), 'index', null, $snapshot);
                $this->step();
                self::assertSame(['frozen', 'locked', 'operator', 'circle-member'], $announcements);
            });
        } finally {
            $store->forget();
            rmdir($directory);
            putenv($previousLogFile === false ? $logFile : $logFile . '=' . $previousLogFile);
        }
    }

    #[TestWith([false], 'photograph arrives after promotion')]
    #[TestWith([true], 'empty photograph accepted before resume')]
    public function testTheSuccessorFinishesOnlyTheDirectWindowWithAnAcceptedPhotograph(bool $emptyPhotoBeforeResume): void
    {
        $this->withDaemonTruthSource(function () use ($emptyPhotoBeforeResume): void {
            $old = $this->freeze();
            $this->follow($this->target($old, StateProtectedModeRuntime::PHASE_ACTIVE, closed: true));
            $this->coordinator->onRosterStopped();
            $this->step();
            if (!$emptyPhotoBeforeResume) {
                $this->follow($this->target($old, StateProtectedModeRuntime::PHASE_VERIFYING, closed: true));
                $this->executor->databaseContinuations[0](new ReHydrateVerdict(null, null, true, []));
                $this->step();
                self::assertContains('enterVerifying', $this->executor->calls);
            }

            $direct = $this->freeze('f1:issuer:2');
            $target = $this->target($direct, StateProtectedModeRuntime::PHASE_VERIFYING, direct: true, closed: $emptyPhotoBeforeResume);
            $held = $this->follow($target, (new FreezeIntent(1, $target, [], []))->withRelease($old->freezeId, $target));
            if ($emptyPhotoBeforeResume) {
                $this->executor->databaseContinuations[0](new ReHydrateVerdict(null, null, true, []));
                $this->step();
                self::assertContains('resumeStoppedRoster', $this->executor->calls);
                $this->coordinator->onCircle($this->mesh->freezeSession('node-b'), 'backup', 0, new VerifierCircleSnapshot(0, []));
            }
            self::assertNotContains('finishVerifying', $this->executor->calls);

            $this->mesh->disconnect($held);
            ++$this->mesh->term;
            $this->promote(['node-c']);
            $this->coordinator->onRosterResumed();
            $this->step();
            self::assertEquals(new FreezeApplied($direct->freezeId, StateProtectedModeRuntime::PHASE_VERIFYING, true), $this->mesh->applied);
            self::assertSame((int)$emptyPhotoBeforeResume, array_count_values($this->executor->calls)['finishVerifying'] ?? 0);

            if (!$emptyPhotoBeforeResume) {
                $peer = $this->mesh->connect('node-b', NodeRole::Master);
                $this->coordinator->onFreezeSessionReady($peer);
                $this->report($peer, $direct->freezeId, StateProtectedModeRuntime::PHASE_VERIFYING);
                self::assertTrue($this->mesh->intent->target->barrierClosed);
                $this->coordinator->onCircle($this->mesh->freezeSession('node-b'), 'backup', 0, new VerifierCircleSnapshot(1, ['circle-member']));
                self::assertSame(['circle-member'], Hilos::$rt->hilosProtectedModeRuntime->circleSessionTokenHashes);
            }
            $this->step();
            self::assertSame(1, array_count_values($this->executor->calls)['finishVerifying']);
        });
    }

    public function testConfirmedReleaseAndNextTargetNeverEnterInactiveBetweenGenerations(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $local = $this->freeze();
            $this->follow($this->target($local));
            $this->coordinator->onRosterStopped();
            $this->step();
            $next = $this->target($this->freeze('f1:other:1', 'different'));
            $this->follow($next, (new FreezeIntent(1, $next, [], []))->withRelease($local->freezeId, $next));
            self::assertSame(['enterActivating', 'enterActivating'], $this->executor->calls);
            self::assertSame('different', Hilos::$rt->hilosProtectedModeRuntime->initiatorAgentType);
            self::assertNull($this->mesh->applied);
            $this->coordinator->onRosterStopped();
            $this->step();
            self::assertSame($next->descriptor->freezeId, $this->mesh->applied->freezeId);
        });
    }

    public function testReleaseWaitsForTheOutstandingStopOnACatchingUpNode(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze();
            $this->follow($this->target($freeze));
            $this->follow(null, (new FreezeIntent(1, null, [], []))->withRelease($freeze->freezeId, null));
            self::assertSame(['enterActivating'], $this->executor->calls);
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertNull($this->mesh->applied);

            $this->coordinator->onRosterStopped();
            $this->step();
            self::assertSame(['enterActivating', 'catchUpLocalDatabase', 'enterInactive'], $this->executor->calls);
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertNull($this->mesh->applied);
            $this->coordinator->onRosterResumed();
            $this->step();
            self::assertEquals(new FreezeApplied($freeze->freezeId, StateProtectedModeRuntime::PHASE_INACTIVE, false), $this->mesh->applied);
        });
    }

    public function testTheNextFreezeWaitsForTheOutstandingResumeOnACatchingUpNode(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze();
            $this->follow($this->target($freeze, StateProtectedModeRuntime::PHASE_VERIFYING, closed: true));
            $this->coordinator->onRosterStopped();
            $this->step();
            $before = ['enterActivating', 'catchUpLocalDatabase', 'importLocalFreeze', 'enterVerifying'];
            self::assertSame($before, $this->executor->calls);
            $next = $this->target($this->freeze('f1:issuer:2'));
            $this->follow($next);
            self::assertSame($before, $this->executor->calls);
            self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertSame($freeze->freezeId, Hilos::$rt->hilosProtectedModeRuntime->freezeId);
            self::assertNull($this->mesh->applied);

            $this->coordinator->onRosterResumed();
            $this->step();
            self::assertSame([...$before, 'enterActivating'], $this->executor->calls);
            self::assertSame($next->descriptor->freezeId, Hilos::$rt->hilosProtectedModeRuntime->freezeId);
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertNull($this->mesh->applied);
            $this->coordinator->onRosterStopped();
            $this->step();
            self::assertEquals(new FreezeApplied($next->descriptor->freezeId, StateProtectedModeRuntime::PHASE_ACTIVATING, true),
                $this->mesh->applied);
        });
    }

    #[TestWith(['term'])]
    #[TestWith(['replacement session'])]
    #[TestWith(['superseded target'])]
    public function testACompletedDatabaseCallbackOnlyReturnsItsOwnAttempt(string $change): void
    {
        $this->withDaemonTruthSource(function () use ($change): void {
            $this->executor->delayDatabase = true;
            $freeze = $this->freeze();
            $target = $this->target($freeze, StateProtectedModeRuntime::PHASE_VERIFYING, closed: true);
            $held = $this->follow($target);
            $this->coordinator->onRosterStopped();
            $this->step();
            self::assertCount(1, $this->executor->databaseContinuations);
            if ($change === 'term') {
                ++$this->mesh->term;
                $this->coordinator->onFreezeAuthorityLost();
            } elseif ($change === 'replacement session') {
                $this->mesh->disconnect($held);
                $this->mesh->connect('node-b', NodeRole::Master);
            } else {
                $this->follow($this->target($freeze, StateProtectedModeRuntime::PHASE_ACTIVE, closed: true));
            }
            ($this->executor->databaseContinuations[0])(new ReHydrateVerdict(null, null, true, []));
            $this->step();
            self::assertNotContains('enterVerifying', $this->executor->calls);
            self::assertNotContains('finishVerifying', $this->executor->calls);
            self::assertNotSame(StateProtectedModeRuntime::PHASE_VERIFYING, $this->mesh->applied?->phase);
        });
    }

    #[TestWith([false], 'full stop')]
    #[TestWith([true], 'direct window')]
    public function testTheInitiatorRelaysReadyOnceForTheInstalledClosedTarget(bool $direct): void
    {
        $this->withDaemonTruthSource(function () use ($direct): void {
            $phase = $direct ? StateProtectedModeRuntime::PHASE_VERIFYING : StateProtectedModeRuntime::PHASE_ACTIVE;
            $freeze = $direct ? $this->freeze('f1:issuer:1', 'index', null) : $this->freeze();
            $open = $this->target($freeze, $direct ? $phase : StateProtectedModeRuntime::PHASE_ACTIVATING, $direct);
            $held = $this->follow($open);
            $this->coordinator->requestEnable($direct ? $this->directWindowData() : $this->enableData());
            self::assertNotContains('notifyInitiatorReady', $this->executor->calls);
            $closed = $this->target($freeze, $phase, $direct, true);
            $this->follow($closed);
            $this->mesh->answerEnable($held, new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerProtectedModeReadyDTO($freeze->freezeId)));
            if (!$direct) {
                self::assertNotContains('notifyInitiatorReady', $this->executor->calls);
                $this->coordinator->onRosterStopped();
                $this->step();
            }
            $this->step();
            $this->mesh->answerEnable($held, new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerProtectedModeReadyDTO($freeze->freezeId)));
            $this->step();
            self::assertSame(1, array_count_values($this->executor->calls)['notifyInitiatorReady']);
        });
    }

    #[TestWith([NodeRole::Master], 'master')]
    #[TestWith([NodeRole::Slave], 'slave')]
    public function testARepeatedDirectTargetKeepsTheLocalKeyAndCurrentAdmission(NodeRole $role): void
    {
        $this->withDaemonTruthSource(function () use ($role): void {
            $this->mesh->role = $role;
            $window = new FreezeWindowSnapshot(['pass'], [], 0, []);
            $target = $this->target($this->freeze(), StateProtectedModeRuntime::PHASE_VERIFYING, true, true, $window);
            $row = Hilos::$rt->hilosProtectedModeRuntime;
            $row->actions->enterVerificationWindow($target->descriptor, 'local-key');
            $row->actions->issuePass('pass');
            $this->follow($target);

            $this->coordinator->requestAdmit('pass', 'locally-admitted');
            $calls = $this->executor->calls;
            $this->follow($target);

            self::assertSame($calls, $this->executor->calls);
            self::assertSame('local-key', $row->initiatorAcceptKey);
            self::assertSame(['pass'], $row->passHashes);
            self::assertSame(['locally-admitted'], $row->admittedSessionTokenHashes);
            self::assertSame([['sendAdmit', 'node-b']], $this->mesh->calls);
            self::assertTrue($this->mesh->applied->barrierReady);
        });
    }

    public function testFullVerifyingRevokesAnAlreadyReceivedReadyBeforeItsLocalEffect(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze();
            $held = $this->follow($this->target($freeze));
            $this->coordinator->requestEnable($this->enableDataFrom(self::SELF));
            $this->coordinator->onRosterStopped();

            $active = $this->target($freeze, StateProtectedModeRuntime::PHASE_ACTIVE, closed: true);
            $this->mesh->receive($held, new FreezeIntent(1, $active, [], []));
            $this->mesh->answerEnable($held, new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerProtectedModeReadyDTO($freeze->freezeId)));
            $verifying = $this->target($freeze, StateProtectedModeRuntime::PHASE_VERIFYING, closed: true);
            $this->mesh->receive($held, new FreezeIntent(1, $verifying, [], []));
            $this->step();
            $this->executor->databaseContinuations[0](new ReHydrateVerdict(null, null, true, []));
            $this->step();
            $this->coordinator->onRosterResumed();
            $this->step();
            self::assertNotContains('notifyInitiatorReady', $this->executor->calls);
            self::assertSame([ProtectedModeRefusalCopy::UNKNOWN], array_column($this->relay->refusedCalls, 'reason'));

            $this->coordinator->requestEnable($this->enableDataFrom(self::SELF));
            self::assertCount(2, $this->mesh->sentEnables);
            $next = $this->freeze('f1:issuer:2');
            $closed = $this->target($next, StateProtectedModeRuntime::PHASE_ACTIVE, closed: true);
            $this->follow($closed, (new FreezeIntent(1, $closed, [], []))->withRelease($freeze->freezeId, $closed));
            $this->mesh->answerEnable($held, new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerProtectedModeReadyDTO($next->freezeId)));
            $this->coordinator->onRosterStopped();
            $this->step();
            self::assertSame(1, array_count_values($this->executor->calls)['notifyInitiatorReady']);
        });
    }

    public function testFullPhotographWriteRefusalSettlesTheOriginalAttemptAndAReadyArrivingLater(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze()->withFreezeAttemptId('original-attempt');
            $held = $this->follow($this->target($freeze, StateProtectedModeRuntime::PHASE_ACTIVE, closed: true));
            $this->coordinator->onRosterStopped();
            $this->step();
            $request = new ProtectedModeEnableSignalData(
                'restore', null, null, $freeze->initiatorAgentType, $freeze->initiatorAgentIndex, self::SELF,
                freezeAttemptId: $freeze->freezeAttemptId,
            );
            $this->coordinator->requestEnable($request);
            $ready = new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerProtectedModeReadyDTO($freeze->freezeId));
            $snapshot = new VerifierCircleSnapshot(0, [], $freeze->freezeId);
            RtOrdinaryAdmission::bindSourceQueue(new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1));
            $writeAhead = RtOrdinaryAdmission::reserve(1);
            try {
                $this->coordinator->onCircle($held, $freeze->initiatorAgentType, $freeze->initiatorAgentIndex, $snapshot);
                self::fail('The ordinary queue still holds its preceding write');
            } catch (RtWriteBackpressureException) {
                self::assertFalse(Hilos::$rt->hilosProtectedModeRuntime->circlePhotographed);
                self::assertSame([ProtectedModeRefusalCopy::UNKNOWN], array_column($this->relay->refusedCalls, 'reason'));
            } finally {
                unset($writeAhead);
                RtOrdinaryAdmission::reset();
            }

            $this->mesh->answerEnable($held, $ready);
            $this->coordinator->requestEnable($request);
            $this->mesh->answerEnable($held, $ready);
            $this->step();
            self::assertSame([ProtectedModeRefusalCopy::UNKNOWN, ProtectedModeRefusalCopy::UNKNOWN],
                array_column($this->relay->refusedCalls, 'reason'));
            self::assertNotContains('notifyInitiatorReady', $this->executor->calls);

            $this->coordinator->onCircle($held, $freeze->initiatorAgentType, $freeze->initiatorAgentIndex, $snapshot);
            $this->coordinator->requestEnable($request);
            $this->mesh->answerEnable($held, $ready);
            $this->step();
            self::assertTrue(Hilos::$rt->hilosProtectedModeRuntime->circlePhotographed);
            self::assertSame(1, array_count_values($this->executor->calls)['notifyInitiatorReady']);
        });
    }

    public function testARepeatedEnableSendsReadyToTheCurrentPlacement(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote();
            $this->mesh->location = AgentLocation::unknown();
            $this->receiveEnable('node-b', $this->enableData());
            $this->coordinator->onRosterStopped();
            $this->step();
            $closed = $this->mesh->intent;
            self::assertTrue($closed->target->barrierClosed);
            self::assertSame([], $this->mesh->ready);

            $moved = $this->mesh->connect('node-c', NodeRole::Master);
            $this->coordinator->onFreezeSessionReady($moved);
            $this->mesh->location = AgentLocation::onNode('node-c');
            $this->receiveEnable('node-c', $this->enableDataFrom('node-c'));
            $this->step();

            self::assertSame(['node-c'], $this->mesh->ready);
            self::assertSame($closed, $this->mesh->intent);
            self::assertSame(['enterActivating', 'enterActive'], $this->executor->calls);
        });
    }

    public function testTheLocalLeaderRefusesANewAttemptWhileTheEarlierDirectWindowStands(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote();
            $this->mesh->location = AgentLocation::here();
            $first = $this->directWindowData(initiatorNodeId: self::SELF, freezeAttemptId: 'earlier-attempt');
            $this->coordinator->onEnable(self::SELF, $first);
            $this->step();
            $intent = $this->mesh->intent;
            self::assertTrue($intent->target->barrierClosed);

            $outcomes = [];
            $reply = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                $outcomes[] = $outcome;
            });
            $next = $this->directWindowData(initiatorNodeId: self::SELF, freezeAttemptId: 'later-attempt');
            $reply->handle(fn (PeerRequestReply $reply) => $this->coordinator->onEnable(self::SELF, $next, reply: $reply));
            $this->step();

            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::FreezeConflict)], $outcomes);
            self::assertSame($intent, $this->mesh->intent);
            self::assertSame('earlier-attempt', Hilos::$rt->hilosProtectedModeRuntime->freezeAttemptId);
        });
    }

    #[TestWith([false], 'placement moves before ready can be sent')]
    #[TestWith([true], 'new host requests enable before the old ready is revisited')]
    public function testPlacementChangeRefusesOnlyThePendingReplyToTheOldHost(bool $newRequestFirst): void
    {
        $this->withDaemonTruthSource(function () use ($newRequestFirst): void {
            $this->promote(['node-b']);
            $this->receiveEnable('node-b', $this->enableData());
            $this->coordinator->onRosterStopped();
            $this->mesh->positioned = false;
            $this->report($this->mesh->freezeSession('node-b'), $this->mesh->intent->target->descriptor->freezeId,
                StateProtectedModeRuntime::PHASE_ACTIVATING);
            self::assertTrue($this->mesh->intent->target->barrierClosed);
            $this->coordinator->onFreezeSessionReady($this->mesh->connect('node-c', NodeRole::Master));
            $this->mesh->location = AgentLocation::onNode('node-c');
            if (!$newRequestFirst) {
                $this->step();
            }
            $this->receiveEnable('node-c', $this->enableDataFrom('node-c'));
            $this->mesh->positioned = true;
            $this->step();

            self::assertSame([['sendRefused', 'node-b', $newRequestFirst
                ? ProtectedModeRefusalCopy::ENABLE_CANCELED_BY_REPLACEMENT
                : ProtectedModeRefusalCopy::ENABLE_CANCELED_BY_PLACEMENT]], $this->mesh->calls);
            self::assertSame(['node-c'], $this->mesh->ready);
        });
    }

    public function testLossOfLeadershipSettlesAnUnpositionedReplyOnItsLiveSession(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote(['node-b']);
            $held = $this->mesh->freezeSession('node-b');
            $this->receiveEnable('node-b', $this->directWindowData());
            $this->mesh->leader = 'node-b';
            ++$this->mesh->term;
            $this->coordinator->onLostLeadership();
            $this->step();

            self::assertSame($held, $this->mesh->freezeSession('node-b'));
            self::assertSame([], $this->mesh->calls);
            self::assertSame([], $this->mesh->ready);
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->mesh->receivedEnableOutcomes);
        });
    }

    public function testDisablingAnUnansweredLocalEnableRefusesItThroughTheLocalRelay(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote();
            $this->mesh->location = AgentLocation::here();
            $this->coordinator->requestEnable($this->directWindowData(initiatorNodeId: self::SELF));
            $this->coordinator->requestDisable(new ProtectedModeDisableSignalData('index', null));
            $this->step();

            self::assertSame([[
                'agentType' => 'index',
                'agentIndex' => null,
                'reason' => ProtectedModeRefusalCopy::ENABLE_CANCELED_BY_DISABLE,
            ]], $this->relay->refusedCalls);
            self::assertSame([], $this->mesh->calls);
            self::assertNotContains('notifyInitiatorReady', $this->executor->calls);
        });
    }

    public function testAttemptReleaseRechecksTheGenerationAfterCompletingTheOldEnable(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote(['node-b']);
            $held = $this->mesh->freezeSession('node-b');
            $this->receiveEnable('node-b', $this->directWindowData(freezeAttemptId: 'earlier-attempt'));
            $earlier = $this->mesh->intent->target->descriptor->freezeId;
            $this->mesh->onEnableOutcome = function (PeerRequestOutcome $outcome): void {
                self::assertSame(DeliveryRefusalReason::FreezeCanceledByDisable, $outcome->reason);
                $this->mesh->onEnableOutcome = null;
                $this->coordinator->onDisable(self::SELF, 'index', null);
                $this->receiveEnable('node-b', $this->directWindowData(freezeAttemptId: 'later-attempt'));
            };

            $data = new ProtectedModeDisableSignalData('index', null, 'earlier-attempt', $earlier, 'attempt');
            $outcome = $this->coordinator->onPeerDisable($held, $this->mesh->term, $data);

            self::assertEquals(new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::FreezeMismatch), $outcome);
            $later = $this->mesh->intent->target->descriptor;
            self::assertNotSame($earlier, $later->freezeId);
            self::assertSame('later-attempt', $later->freezeAttemptId);
            self::assertFalse($this->mesh->intent->allowsRelease($later->freezeId));
            self::assertSame($later->freezeId, Hilos::$rt->hilosProtectedModeRuntime->freezeId);

            $data = new ProtectedModeDisableSignalData('index', null, 'later-attempt', $later->freezeId, 'attempt');
            $outcome = $this->coordinator->onPeerDisable($held, $this->mesh->term, $data);
            self::assertSame(DeliveryOutcome::Done, $outcome->outcome);
            self::assertTrue($this->mesh->intent->allowsRelease($later->freezeId));
        });
    }

    public function testPublishedReleaseReportsDoneWhenTheLocalWriteFails(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote(['node-b']);
            $this->coordinator->onEnable(self::SELF, $this->enableDataFrom(self::SELF));
            $generation = $this->mesh->intent->target->descriptor->freezeId;
            $this->coordinator->onRosterStopped();
            $this->step();

            $this->executor->failEnterDeactivating = true;
            $outcome = $this->coordinator->onPeerDisable(
                $this->mesh->freezeSession('node-b'),
                $this->mesh->term,
                new ProtectedModeDisableSignalData('backup', 0, expectedFreezeId: $generation),
            );

            self::assertSame(DeliveryOutcome::Done, $outcome->outcome);
            self::assertTrue($this->mesh->intent->allowsRelease($generation));
            self::assertSame($generation, Hilos::$rt->hilosProtectedModeRuntime->freezeId);
            $this->executor->failEnterDeactivating = false;
            $this->step();
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
        });
    }

    public function testThePromotedLeaderKeepsTheFreezeWhenAnotherAgentIndexActs(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze();
            $this->follow($this->target($freeze, StateProtectedModeRuntime::PHASE_ACTIVE, closed: true));
            $this->coordinator->onRosterStopped();
            $this->step();
            ++$this->mesh->term;
            $this->promote(['node-c']);
            $this->mesh->location = AgentLocation::onNode('node-c');
            $intent = $this->mesh->intent;
            self::assertTrue($intent->target->barrierClosed);
            $row = Hilos::$rt->hilosProtectedModeRuntime->toArray();
            $effects = $this->executor->calls;

            $this->coordinator->onDisable('node-c', 'backup', 1);
            $this->receiveEnable('node-c', $this->enableDataFrom('node-c', agentIndex: 1));
            $this->step();

            self::assertSame($intent, $this->mesh->intent);
            self::assertSame($row, Hilos::$rt->hilosProtectedModeRuntime->toArray());
            self::assertSame($effects, $this->executor->calls);
            self::assertSame([], $this->mesh->ready);
            self::assertSame([['sendRefused', 'node-c', ProtectedModeRefusalCopy::ANOTHER_OPERATION]], $this->mesh->calls);

            $this->receiveEnable('node-c', $this->enableDataFrom('node-c'));
            $this->step();
            self::assertSame(['node-c'], $this->mesh->ready);
            $this->coordinator->onDisable('node-c', 'backup', 0);
            self::assertTrue($this->mesh->intent->allowsRelease($freeze->freezeId));
        });
    }

    public function testLeaderStampsTheProgressOfItsCurrentFreezeLocally(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote();
            $this->receiveEnable('node-b', $this->enableData());
            $this->coordinator->onRosterStopped();
            $this->step();
            $intent = $this->mesh->intent;
            $before = time();

            $this->coordinator->onProgress('node-b', 'backup', 0);

            self::assertGreaterThanOrEqual($before, Hilos::$rt->hilosProtectedModeRuntime->progressAt);
            self::assertSame($intent, $this->mesh->intent);
            self::assertSame([], $this->mesh->calls);
        });
    }

    public function testADirectWindowPhotographIncludingEmptyIsAppliedOnce(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $target = $this->target($this->freeze(), StateProtectedModeRuntime::PHASE_VERIFYING, true, true);
            $this->follow($target);
            self::assertTrue($this->mesh->applied->barrierReady);
            self::assertNotContains('finishVerifying', $this->executor->calls);
            $this->coordinator->onCircle($this->mesh->freezeSession('node-b'), 'backup', 0, new VerifierCircleSnapshot(0, []));
            self::assertSame(1, array_count_values($this->executor->calls)['finishVerifying']);
            $this->coordinator->onCircle($this->mesh->freezeSession('node-b'), 'backup', 0, new VerifierCircleSnapshot(1, ['late']));
            self::assertSame(0, Hilos::$rt->hilosProtectedModeRuntime->circleNamedCount);
            self::assertSame(1, array_count_values($this->executor->calls)['finishVerifying']);
            self::assertNotContains('enterActivating', $this->executor->calls);
        });
    }

    public function testTheNewEntryModesAndRefreezeShareOneProcessIssuer(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote();
            $this->mesh->location = AgentLocation::here();
            $this->coordinator->onEnable(self::SELF, $this->enableDataFrom(self::SELF));
            $first = $this->mesh->intent->target->descriptor->freezeId;
            $this->coordinator->onRosterStopped();
            $this->step();
            $this->coordinator->onVerify('moved-initiator', 'backup', 0);
            $this->coordinator->onRosterResumed();
            $this->step();
            $this->coordinator->onRefreeze('moved-initiator', 'backup', 0);
            $second = $this->mesh->intent->target->descriptor->freezeId;
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $this->mesh->intent->target->phase);
            $this->coordinator->onRosterStopped();
            $this->step();
            self::assertSame(1, array_count_values($this->executor->calls)['notifyInitiatorReady']);
            $this->coordinator->onDisable('moved-initiator', 'backup', 0);
            $this->coordinator->onRosterResumed();
            $this->step();
            self::assertTrue($this->mesh->intent->allowsRelease($first));
            self::assertTrue($this->mesh->intent->allowsRelease($second));
            self::assertSame($second, $this->mesh->applied->freezeId);
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $this->mesh->applied->phase);

            $this->coordinator->onEnable(self::SELF, $this->directWindowData(initiatorNodeId: self::SELF));
            $third = $this->mesh->intent->target->descriptor->freezeId;
            $parts = array_map(FreezeGeneration::parse(...), [$first, $second, $third]);
            self::assertSame([1, 2, 3], array_column($parts, 'ordinal'));
            self::assertCount(1, array_unique(array_column($parts, 'issuer')));
            self::assertFalse($this->mesh->intent->allowsRelease($third));
        });
    }

    #[TestWith([false], 'close the inherited window')]
    #[TestWith([true], 'enable again with a new browser session')]
    public function testTheSuccessorContinuesAnInheritedFullWindowWithExplicitEvidence(bool $enable): void
    {
        $this->withDaemonTruthSource(function () use ($enable): void {
            $old = $this->freeze()->withFreezeAttemptId('attempt-old');
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $view->actions->enterActivating($old, 'old-accept-key');
            $held = $this->follow($this->target($old, StateProtectedModeRuntime::PHASE_VERIFYING, closed: true));
            $this->coordinator->onRosterStopped();
            $this->step();
            $this->coordinator->onRosterResumed();
            $this->step();
            $this->mesh->disconnect($held);
            ++$this->mesh->term;
            $this->promote(['node-c']);
            $this->mesh->location = AgentLocation::here();

            self::assertSame('attempt-old', $this->mesh->intent->target->descriptor->freezeAttemptId);
            self::assertSame('attempt-old', $view->freezeAttemptId);
            if ($enable) {
                $this->coordinator->onEnable(self::SELF, new ProtectedModeEnableSignalData(
                    'restore', 'new-accept-key', 'new-session', 'backup', 0, self::SELF, freezeAttemptId: 'attempt-new',
                ));
            } else {
                $this->coordinator->onRefreeze(self::SELF, 'backup', 0);
            }
            $intent = $this->mesh->intent;
            $next = $intent->target->descriptor;
            self::assertNotSame(FreezeGeneration::parse($old->freezeId)['issuer'], FreezeGeneration::parse($next->freezeId)['issuer']);
            self::assertTrue($intent->allowsRelease($old->freezeId));
            self::assertFalse($intent->allowsRelease('f1:issuer:2'));
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $view->phase);
            self::assertSame($enable ? 'attempt-new' : null, $next->freezeAttemptId);
            self::assertSame($next->freezeAttemptId, $view->freezeAttemptId);
            self::assertSame($enable ? 'new-session' : $old->initiatorSessionTokenHash, $next->initiatorSessionTokenHash);
            self::assertSame($next->initiatorSessionTokenHash, $view->initiatorSessionTokenHash);
            self::assertSame($enable ? 'new-accept-key' : 'old-accept-key', $view->initiatorAcceptKey);
            self::assertNull($this->mesh->applied);
            self::assertNotContains('notifyInitiatorReady', $this->executor->calls);
            $this->coordinator->onRosterStopped();
            $this->step();
            self::assertFalse($this->mesh->intent->target->barrierClosed);
            self::assertNotContains('notifyInitiatorReady', $this->executor->calls);
            $this->report($this->mesh->freezeSession('node-c'), $next->freezeId, StateProtectedModeRuntime::PHASE_ACTIVATING);
            self::assertTrue($this->mesh->intent->target->barrierClosed);
            self::assertSame($enable, in_array('notifyInitiatorReady', $this->executor->calls, true));

            $this->coordinator->onDisable(self::SELF, 'backup', 0);
            $this->coordinator->onRosterResumed();
            $this->step();
            self::assertTrue($this->mesh->intent->allowsRelease($old->freezeId));
            self::assertTrue($this->mesh->intent->allowsRelease($next->freezeId));
        });
    }

    public function testRefusedEnableLeavesNoIntentOrLocalEffect(): void
    {
        $this->promote(['node-b']);
        Hilos::$rt = null;
        $this->receiveEnable('node-b', $this->enableData());
        self::assertNull($this->mesh->intent->target);
        self::assertNull($this->mesh->applied);
        self::assertSame([], $this->executor->calls);
        self::assertSame([['sendRefused', 'node-b', ProtectedModeRefusalCopy::NO_RUNTIME_ROW]], $this->mesh->calls);
    }

    public function testDirectReleaseUsesTheExactLegacyIdAndNoRosterWalk(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $target = $this->target($this->freeze('opaque-1'), StateProtectedModeRuntime::PHASE_VERIFYING, true, true);
            $this->follow($target);
            self::assertNotContains('finishVerifying', $this->executor->calls);
            $this->coordinator->onCircle($this->mesh->freezeSession('node-b'), 'backup', 0, new VerifierCircleSnapshot(0, []));
            $this->follow(null, new FreezeIntent(1, null, [], ['opaque']));
            self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, Hilos::$rt->hilosProtectedModeRuntime->phase);
            $this->follow(null, new FreezeIntent(1, null, [], ['opaque-1']));
            self::assertSame(['importLocalFreeze', 'finishVerifying', 'enterInactive', 'finishLift'], $this->executor->calls);
            self::assertEquals(new FreezeApplied('opaque-1', StateProtectedModeRuntime::PHASE_INACTIVE, false), $this->mesh->applied);
        });
    }

    public function testAFullTargetWithNoMountedRowCannotPublishALocalFact(): void
    {
        Hilos::$rt = null;
        $this->follow($this->target($this->freeze(), StateProtectedModeRuntime::PHASE_ACTIVE, closed: true));
        $this->coordinator->onRosterStopped();
        $this->step();
        self::assertNull($this->mesh->applied);
        self::assertSame([], $this->executor->calls);
    }

    public function testTheOldVerifyActionDoesNotAdvanceTheLocalTarget(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->follow($this->target($this->freeze(), StateProtectedModeRuntime::PHASE_ACTIVE, closed: true));
            $this->coordinator->onRosterStopped();
            $this->step();
            $this->coordinator->onVerify('node-b', 'backup', 0);
            $this->step();
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertNotContains('enterVerifying', $this->executor->calls);
        });
    }

    public function testOlderAcceptedStopIsNotAConfirmationForRefreeze(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote(['node-b']);
            $this->receiveEnable('node-b', $this->enableData());
            $first = $this->mesh->intent->target->descriptor->freezeId;
            $this->coordinator->onRosterStopped();
            $this->report($this->mesh->freezeSession('node-b'), $first, StateProtectedModeRuntime::PHASE_ACTIVATING);
            $this->coordinator->onVerify('node-b', 'backup', 0);
            $this->coordinator->onRosterResumed();
            $this->step();
            $this->coordinator->onRefreeze('node-b', 'backup', 0);
            $second = $this->mesh->intent->target->descriptor->freezeId;
            $this->coordinator->onRosterStopped();
            $this->step();
            self::assertSame(['node-b'], $this->coordinator->pendingNodeIds());
            $this->report($this->mesh->freezeSession('node-b'), $second, StateProtectedModeRuntime::PHASE_ACTIVATING);
            self::assertTrue($this->mesh->intent->target->barrierClosed);
            self::assertSame(['node-b'], $this->mesh->ready);
        });
    }

    public function testWindowActionsRetainTheirAuthorizationAndRefreshTheSlavePicture(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote(['node-b']);
            $this->receiveEnable('node-b', $this->directWindowData());
            $generation = $this->mesh->intent->target->descriptor->freezeId;
            $this->report($this->mesh->freezeSession('node-b'), $generation, StateProtectedModeRuntime::PHASE_VERIFYING);
            $this->coordinator->onPass('node-b', 'foreign', null, 'unused');
            $this->coordinator->onAdmit('node-c', 'unused', 'rejected');
            $this->coordinator->onCircle($this->mesh->freezeSession('node-b'), 'foreign', null, new VerifierCircleSnapshot(1, ['rejected']));
            self::assertEquals(new FreezeWindowSnapshot([], [], 0, []), $this->mesh->intent->target->slaveWindow);
            $this->coordinator->onCircle($this->mesh->freezeSession('node-b'), 'index', null, new VerifierCircleSnapshot(2, ['circle']));
            $this->coordinator->onCircle($this->mesh->freezeSession('node-b'), 'index', null, new VerifierCircleSnapshot(3, ['later']));
            $this->step();
            $this->coordinator->onPass('node-b', 'index', null, 'first-pass');
            $this->coordinator->onPass('node-b', 'index', null, 'second-pass');
            $this->coordinator->onAdmit('node-c', 'second-pass', 'admitted');
            self::assertSame($generation, $this->mesh->intent->target->descriptor->freezeId);
            self::assertEquals(new FreezeWindowSnapshot(['first-pass', 'second-pass'], ['admitted'], 2, ['circle']),
                $this->mesh->intent->target->slaveWindow);
            self::assertSame(1, array_count_values($this->executor->calls)['announcePassIssued']);
            self::assertSame(1, array_count_values($this->executor->calls)['finishVerifying']);
            self::assertSame([
                ['sendDirectCircle', 'node-b', '2'],
                ['broadcastPass', 'first-pass'],
                ['broadcastPass', 'second-pass'],
                ['broadcastAdmit', 'second-pass'],
            ], $this->mesh->calls);
        });
    }

    public function testNewSlaveWindowRightsDoNotRestartTheRosterOrDrawTheWindowAgain(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->mesh->role = NodeRole::Slave;
            $freeze = $this->freeze();
            $phase = StateProtectedModeRuntime::PHASE_VERIFYING;
            $first = $this->target($freeze, $phase, true, true, new FreezeWindowSnapshot(['first'], ['a'], 1, ['circle']));
            $this->follow($first);
            $next = $this->target($freeze, $phase, true, true, new FreezeWindowSnapshot(['first', 'second'], ['a', 'b'], 1, ['circle']));
            $this->follow($next);
            $this->follow($next);
            self::assertSame(['importLocalFreeze', 'finishVerifying', 'importLocalFreeze'], $this->executor->calls);
            self::assertSame(['a', 'b'], Hilos::$rt->hilosProtectedModeRuntime->admittedSessionTokenHashes);
            self::assertSame($freeze->freezeId, $this->mesh->applied->freezeId);
        });
    }

    #[TestWith([false], 'superseded failure')]
    #[TestWith([true], 'superseded success')]
    public function testSupersededCallbackFreesTheSingleSlotForTheCurrentTarget(bool $complete): void
    {
        $loop = new EventLoop();
        $this->coordinator->attachSlaveSyncEventLoop($loop);
        try {
            $this->withDaemonTruthSource(function () use ($complete, $loop): void {
                $this->executor->delayDatabase = true;
                $this->mesh->leader = 'node-b';
                $held = $this->mesh->connect('node-b', NodeRole::Master);
                $freeze = $this->freeze();
                $first = $this->target($freeze, StateProtectedModeRuntime::PHASE_VERIFYING, closed: true);
                $this->mesh->receive($held, new FreezeIntent($this->mesh->term, $first, [], []));
                $this->coordinator->onFreezeTopicChanged();
                $this->drainNative($loop);
                $this->coordinator->onRosterStopped();
                $this->drainNative($loop);
                self::assertCount(1, $this->executor->databaseContinuations);

                $new = $this->target($freeze->withFreezeId('f1:issuer:2'), StateProtectedModeRuntime::PHASE_VERIFYING, closed: true);
                $this->mesh->receive($held, new FreezeIntent($this->mesh->term, $new, [], []));
                $this->coordinator->onFreezeTopicChanged();
                $this->drainNative($loop);
                self::assertCount(1, $this->executor->databaseContinuations);
                self::assertFalse($loop->hasReadyWork());
                self::assertFalse($this->coordinator->hasSlaveSyncReadyWork());

                ($this->executor->databaseContinuations[0])(new ReHydrateVerdict(null, null, $complete, $complete ? [] : ['refusal']));
                self::assertCount(1, $this->executor->databaseContinuations);
                self::assertTrue($loop->hasReadyWork());
                self::assertTrue($this->coordinator->hasSlaveSyncReadyWork());
                $this->drainNative($loop);
                self::assertCount(2, $this->executor->databaseContinuations);
                self::assertNotContains('enterVerifying', $this->executor->calls);
                self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, Hilos::$rt->hilosProtectedModeRuntime->phase);
                self::assertNull($this->mesh->applied);

                ($this->executor->databaseContinuations[1])(new ReHydrateVerdict(null, null, true, []));
                $this->drainNative($loop);
                self::assertNull($this->mesh->applied);
                $this->coordinator->onRosterResumed();
                $this->drainNative($loop);
                self::assertSame($new->descriptor->freezeId, $this->mesh->applied->freezeId);
                self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $this->mesh->applied->phase);
                self::assertSame(1, array_count_values($this->executor->calls)['enterActivating']);
            });
        } finally {
            $this->coordinator->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    public function testFailedCurrentDatabaseAttemptStaysClosedAndQuiet(): void
    {
        $loop = new EventLoop();
        $this->coordinator->attachSlaveSyncEventLoop($loop);
        try {
            $this->withDaemonTruthSource(function () use ($loop): void {
                $this->executor->delayDatabase = true;
                $target = $this->target($this->freeze(), StateProtectedModeRuntime::PHASE_VERIFYING, closed: true);
                $this->follow($target);
                $this->coordinator->onRosterStopped();
                $this->drainNative($loop);
                ($this->executor->databaseContinuations[0])(new ReHydrateVerdict(null, null, false, ['refusal']));
                $this->drainNative($loop);
                self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, Hilos::$rt->hilosProtectedModeRuntime->phase);
                self::assertSame(['enterActivating', 'catchUpLocalDatabase'], $this->executor->calls);
                self::assertNull($this->mesh->applied);
                self::assertFalse($this->coordinator->hasSlaveSyncReadyWork());
            });
        } finally {
            $this->coordinator->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    public function testNativeCatchUpVisitsOnlyOnePortionThenRunsAgainWithoutAnotherFrame(): void
    {
        $loop = new EventLoop();
        $this->coordinator->attachSlaveSyncEventLoop($loop);
        try {
            $this->withDaemonTruthSource(function () use ($loop): void {
                $this->mesh->leader = self::SELF;
                for ($i = 1; $i <= 70; ++$i) {
                    $this->mesh->connect("slave-{$i}", NodeRole::Slave);
                }
                $this->coordinator->onBecameLeader();
                $this->receiveEnable('node-b', $this->enableData());
                $this->mesh->pictureReads = 0;
                $this->coordinator->dispatchSlaveSyncReady();
                $pending = new ReflectionProperty(ClusterProtectedMode::class, 'scanPending')->getValue($this->coordinator);
                self::assertArrayHasKey(self::SELF, $pending);
                self::assertCount(17, $pending);
                self::assertSame(31, $this->mesh->pictureReads);
                self::assertCount(15, $this->catchUpRequests($this->coordinator));
                self::assertTrue($loop->hasReadyWork());
                $this->drainNative($loop);
                self::assertSame(140, $this->mesh->pictureReads);
                self::assertCount(70, $this->catchUpRequests($this->coordinator));
                self::assertFalse($this->coordinator->hasSlaveSyncReadyWork());
                self::assertCount(71, $this->coordinator->pendingNodeIds());
                self::assertSame([], $this->mesh->ready);
            });
        } finally {
            $this->coordinator->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    /** @param int $remaining Steps left after the existing route preparation finishes */
    #[TestWith([0])]
    #[TestWith([1])]
    public function testFullBarrierScanStartsWithTheLeaderWhenRoutePreparationFinishes(int $remaining): void
    {
        $loop = new EventLoop();
        $this->coordinator->attachSlaveSyncEventLoop($loop);
        try {
            $this->withDaemonTruthSource(function () use ($loop, $remaining): void {
                $this->mesh->leader = self::SELF;
                // The second portion pays for the remaining routes and completion of the preparation.
                for ($i = 1; $i <= 63 - $remaining; ++$i) {
                    $this->mesh->connect("slave-{$i}", NodeRole::Slave);
                }
                $this->coordinator->onBecameLeader();
                $this->coordinator->dispatchSlaveSyncReady();
                self::assertSame(32, $this->mesh->workingSessionReads);

                $this->coordinator->onEnable(self::SELF, $this->enableDataFrom(self::SELF));
                $loop->tick();
                $this->coordinator->dispatchSlaveSyncReady();
                $pending = new ReflectionProperty(ClusterProtectedMode::class, 'scanPending')->getValue($this->coordinator);
                self::assertSame($remaining === 0 ? [] : [self::SELF => true], $pending);
                self::assertSame(0, $this->mesh->pictureReads);

                $this->drainNative($loop);
                self::assertEqualsCanonicalizing($this->mesh->intent->target->barrierNodeIds, $this->coordinator->pendingNodeIds());
            });
        } finally {
            $this->coordinator->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    public function testOneSlavesPositionedGenerationsShareTheNativeWorkBudget(): void
    {
        $loop = new EventLoop();
        $this->coordinator->attachSlaveSyncEventLoop($loop);
        try {
            $alerts = $this->captureSlaveAlerts(function () use ($loop): void {
                $this->withDaemonTruthSource(function () use ($loop): void {
                    $this->promote();
                    $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
                    $timeout = Hilos::$env[EnvConstants::HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT]->int();
                    for ($index = 1; $index <= 40; ++$index) {
                        $this->releaseWithLatePosition("window-{$index}");
                    }
                    $this->drainNative($loop, $now);
                    $timer = $this->catchUpTimer();
                    self::assertSame($now + $timeout, $timer->getDeadline());

                    $later = $this->releaseWithLatePosition('later-window');
                    $this->drainNative($loop, $now + 1);
                    $warned = fn (): int => count(array_filter(
                        $this->catchUpRequests($this->coordinator)['node-b'],
                        static fn (array $request): bool => $request['alerted'],
                    ));
                    self::assertCount(41, $this->catchUpRequests($this->coordinator)['node-b']);

                    $seenByOtherOwner = null;
                    $other = $loop->createReadyWork(static function () use (&$seenByOtherOwner, $warned): void {
                        $seenByOtherOwner = $warned();
                    });
                    $other->markReady();
                    $this->coordinator->onFreezeTopicChanged();
                    $this->coordinator->dispatchSlaveSyncReady($now + $timeout);
                    $firstPortion = $warned();
                    self::assertSame(31, $firstPortion);
                    $this->coordinator->dispatchSlaveSyncReady($now + $timeout);
                    self::assertSame($firstPortion, $warned());
                    self::assertNull($seenByOtherOwner);
                    self::assertTrue($loop->hasReadyWork());

                    $loop->tick();
                    self::assertSame($firstPortion, $seenByOtherOwner);
                    $this->drainNative($loop, $now + $timeout);
                    self::assertSame(40, $warned());
                    self::assertFalse($this->catchUpRequests($this->coordinator)['node-b'][$later]['alerted']);
                    self::assertSame($now + 1 + $timeout, $timer->getDeadline());

                    $this->coordinator->onFreezeTopicChanged();
                    $this->drainNative($loop, $now + 1 + $timeout);
                    self::assertSame(41, $warned());
                    self::assertNull($timer->getDeadline());
                });
            });
        } finally {
            $this->coordinator->detachSlaveSyncEventLoop();
            $loop->close();
        }
        self::assertSame(
            [...array_map(static fn (int $index): string => "window-{$index}", range(1, 40)), 'later-window'],
            array_column(array_column($alerts, 'params'), ProtectedModeSlaveAlertMailTemplate::PARAM_OPERATION),
        );
    }

    #[TestWith([false, false], 'proof completes last')]
    #[TestWith([true, false], 'authority ends with the last proof')]
    #[TestWith([false, true], 'copy survives the proof')]
    public function testTheLastEvidenceOfAnAcceptedProofRetiresOnTheNativeBudget(bool $revoke, bool $copySurvives): void
    {
        $loop = new EventLoop();
        $this->coordinator->attachSlaveSyncEventLoop($loop);
        $topic = new FreezeTopic(
            fn (PeerNodeSession $held): bool => $this->mesh->freezeSession($held->nodeId) === $held,
            static fn (): bool => true,
        );
        $topic->bindDeliveryLoop($loop);
        try {
            $this->withDaemonTruthSource(function () use ($loop, $revoke, $copySurvives, $topic): void {
                $issuers = array_map(static fn (int $number): string => "issuer-{$number}", range(1, 70));
                $incoming = new FreezeIntent($this->mesh->term, null, array_fill_keys($issuers, 1));
                $source = $this->mesh->connect('node-b', NodeRole::Master);
                $copy = $topic->copyFor($source);
                $copy->applySnapshot($source, new PeerTopicSnapshotDTO(PeerTopicName::Freeze, 1, new FreezePicture($incoming, null)));
                $historical = WeakReference::create($incoming->releases);
                $this->follow(null, $topic->freshPictureFor($source)->intent);
                unset($incoming);
                $this->mesh->receive($source, null);
                $this->mesh->disconnect($source);
                ++$this->mesh->term;
                $this->promote();
                $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;

                $this->coordinator->onEnable(self::SELF, $this->directWindowData(initiatorNodeId: self::SELF));
                $this->drainNative($loop, $now);
                $successor = $this->mesh->intent->target;
                self::assertTrue($successor->barrierClosed);
                self::assertSame($historical->get(), $this->mesh->intent->releases);
                $topic->publishIntent($this->mesh->intent);
                $held = $this->mesh->connect('node-c', NodeRole::Slave);
                $this->coordinator->onFreezeSessionReady($held);
                $previous = 'f1:issuer-1:1';
                $later = 'f1:issuer-2:1';
                $unreleased = 'f1:issuer-1:2';
                foreach ([$previous, $unreleased] as $generation) {
                    $this->coordinator->onFreezeIntentPositioned($held, new FreezeIntentPosition($this->mesh->term, $generation, 'earlier'));
                }
                $peers = new ReflectionProperty(ClusterProtectedMode::class, 'catchUpPeers')->getValue($this->coordinator);
                self::assertNotNull($peers->peer($held->nodeId)->generation($previous));
                $fact = new FreezeApplied($successor->descriptor->freezeId, $successor->phase, true);
                $this->mesh->receive($held, null, $fact);
                $this->coordinator->onFreezeAppliedAccepted($held, $fact);
                $this->coordinator->onFreezeIntentPositioned($held, new FreezeIntentPosition($this->mesh->term, $later, 'later'));
                $this->coordinator->onDisable(self::SELF, 'index', null);
                $topic->publishIntent($this->mesh->intent);
                $restarted = $this->mesh->connect('node-b', NodeRole::Master);
                self::assertSame($copy, $topic->copyFor($restarted));
                $replacement = new PeerTopicSnapshotDTO(PeerTopicName::Freeze, 1, new FreezePicture(null, null));
                if (!$copySurvives) {
                    $copy->applySnapshot($restarted, $replacement);
                }
                self::assertNotNull($historical->get());
                if ($revoke) {
                    $this->coordinator->onLostLeadership();
                }

                $loop->tick();
                $this->coordinator->dispatchSlaveSyncReady($now);
                if (!$revoke) {
                    $peer = $peers->peer($held->nodeId);
                    self::assertNull($peer->generation($previous));
                    self::assertNotNull($peer->generation($unreleased));
                    self::assertNotNull($peer->generation($later));
                }
                self::assertFalse($topic->hasDelivery());
                if ($copySurvives) {
                    self::assertNotNull($historical->get());
                    $copy->applySnapshot($restarted, $replacement);
                    self::assertNull($historical->get());
                    $work = new ReflectionProperty(FreezeTopic::class, 'retirements')->getValue($topic);
                    $retirement = $work->bottom();
                    foreach ([32, 64] as $position) {
                        $loop->tick();
                        self::assertSame($position, $retirement->key());
                    }
                    $loop->tick();
                    self::assertFalse($retirement->valid());
                    return;
                }
                self::assertNull($historical->get());
                $work = new ReflectionProperty(ClusterProtectedMode::class, 'diagnosticWork')->getValue($this->coordinator);
                $retirement = $work->bottom();
                $first = $retirement->key();
                self::assertGreaterThan(0, $first);
                self::assertLessThan(32, $first);

                $seen = null;
                $loop->createReadyWork(static function () use (&$seen, $retirement): void {
                    $seen = $retirement->key();
                })->markReady();
                $loop->tick();
                $this->coordinator->dispatchSlaveSyncReady($now);
                self::assertSame($first, $seen);
                self::assertTrue($retirement->valid());
                self::assertGreaterThan($first, $retirement->key());
                self::assertLessThanOrEqual(32, $retirement->key() - $first);
                $this->drainNative($loop, $now);
                self::assertFalse($retirement->valid());
            });
        } finally {
            $topic->retireDelivery();
            $this->coordinator->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    public function testLateSlaveAdmissionPreparesTheExpandedOpenRosterAcrossDispatches(): void
    {
        $loop = new EventLoop();
        $this->coordinator->attachSlaveSyncEventLoop($loop);
        try {
            $this->withDaemonTruthSource(function () use ($loop): void {
                $this->mesh->leader = self::SELF;
                for ($i = 1; $i <= 70; ++$i) {
                    $this->mesh->connect("slave-{$i}", NodeRole::Slave);
                }
                $this->coordinator->onBecameLeader();
                $this->coordinator->onEnable(self::SELF, $this->enableDataFrom(self::SELF));
                $this->drainNative($loop);
                $original = $this->mesh->intent;
                $late = $this->mesh->connect('late-slave', NodeRole::Slave);
                $this->coordinator->onFreezeSessionReady($late);
                $this->coordinator->onFreezeSessionReady($late);
                self::assertSame($original, $this->mesh->intent);

                $this->mesh->pictureReads = 0;
                $this->coordinator->dispatchSlaveSyncReady();
                self::assertSame($original, $this->mesh->intent);
                $loop->tick();
                $this->coordinator->dispatchSlaveSyncReady();
                self::assertSame($original, $this->mesh->intent);
                self::assertSame(0, $this->mesh->pictureReads);

                $this->drainNative($loop);
                self::assertSame([...$original->target->barrierNodeIds, 'late-slave'], $this->mesh->intent->target->barrierNodeIds);
                self::assertFalse($this->mesh->intent->target->barrierClosed);
                self::assertContains('late-slave', $this->coordinator->pendingNodeIds());

                // An unchanged result needs one visit per peer and generation, with no second comparison walk.
                $changes = 0;
                $this->coordinator->setChangeWake(static function () use (&$changes): void {
                    ++$changes;
                });
                $this->mesh->pictureReads = 0;
                $this->coordinator->onFreezeTopicChanged();
                $this->drainNative($loop);
                self::assertSame(142, $this->mesh->pictureReads);
                self::assertSame(0, $changes);
            });
        } finally {
            $this->coordinator->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    public function testCancelingAnOpenExpansionRetiresTheLastOriginalRosterInPortions(): void
    {
        $loop = new EventLoop();
        $this->coordinator->attachSlaveSyncEventLoop($loop);
        try {
            $this->withDaemonTruthSource(function () use ($loop): void {
                $this->mesh->leader = self::SELF;
                $this->mesh->connect('node-b', NodeRole::Master);
                $slaves = [];
                for ($i = 1; $i <= 70; ++$i) {
                    $slaves[] = $this->mesh->connect("slave-{$i}", NodeRole::Slave);
                }
                $this->coordinator->onBecameLeader();
                $this->coordinator->onEnable(self::SELF, $this->enableDataFrom(self::SELF));
                $this->drainNative($loop);
                $positioned = $this->mesh->intent;
                $freeze = $positioned->target->descriptor;
                $original = WeakReference::create($positioned->target->roster);
                $late = $this->mesh->connect('late-slave', NodeRole::Slave);
                $this->coordinator->onFreezeSessionReady($late);
                $this->coordinator->dispatchSlaveSyncReady();
                $extension = new ReflectionProperty(ClusterProtectedMode::class, 'rosterExtension')->getValue($this->coordinator);
                self::assertTrue($extension->valid());
                self::assertSame(32, $extension->key());

                foreach ([...$slaves, $late] as $slave) {
                    $this->mesh->disconnect($slave);
                }
                $this->coordinator->onDisable(self::SELF, $freeze->initiatorAgentType, $freeze->initiatorAgentIndex);
                self::assertNull($this->mesh->intent->target);
                self::assertTrue($this->mesh->intent->allowsRelease($freeze->freezeId));
                self::assertNull($this->coordinator->quiesceNodeIds());
                unset($positioned, $extension);
                self::assertNotNull($original->get());

                $work = new ReflectionProperty(ClusterProtectedMode::class, 'diagnosticWork')->getValue($this->coordinator);
                for ($pass = 0; $pass < 20 && $original->get() !== null; ++$pass) {
                    $loop->tick();
                    $this->coordinator->dispatchSlaveSyncReady();
                }
                self::assertNull($original->get());
                self::assertFalse($work->isEmpty());
                $retirement = $work->top();
                self::assertSame('releaseNodes', (new ReflectionGenerator($retirement))->getFunction()->getName());
                $before = $retirement->key();
                self::assertLessThan(32, $before);
                $loop->tick();
                $this->coordinator->dispatchSlaveSyncReady();
                self::assertTrue($retirement->valid());
                self::assertGreaterThan($before, $retirement->key());
                self::assertLessThanOrEqual(32, $retirement->key() - $before);
                $this->drainNative($loop);
                self::assertFalse($retirement->valid());
            });
        } finally {
            $this->coordinator->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    public function testOverdueSlaveMailUsesTheOfflineNameAndPortionsTheConfiguredRecipients(): void
    {
        $loop = new EventLoop();
        $recipients = array_map(static fn (int $number): string => "operator-{$number}@example.com", range(1, 40));
        try {
            $alerts = $this->captureSlaveAlerts(function (Closure $queued) use ($loop): void {
                $this->withDaemonTruthSource(function () use ($loop, $queued): void {
                    $registry = Hilos::$cluster->registry();
                    for ($i = 1; $i <= 70; ++$i) {
                        $registry->recordPeer(NodeIdentity::of("node-{$i}", "Node {$i}", NodeRole::Master, []), 100);
                    }
                    $registry->merge(NodeIdentity::of('node-b', 'Offline slave', NodeRole::Slave, []), false, 100);
                    $this->coordinator->attachSlaveSyncEventLoop($loop);
                    $this->promote();
                    $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
                    $generation = $this->releaseWithLatePosition('site_reopening');
                    $this->drainNative($loop, $now);
                    $due = $this->catchUpTimer()->getDeadline();
                    $this->coordinator->onFreezeTopicChanged();
                    $this->coordinator->dispatchSlaveSyncReady($due);
                    self::assertTrue($this->catchUpRequests($this->coordinator)['node-b'][$generation]['alerted']);
                    self::assertGreaterThan(0, $queued());
                    self::assertLessThanOrEqual(32, $queued());
                    self::assertTrue($loop->hasReadyWork());
                    $this->drainNative($loop, $due);
                });
            }, implode(',', $recipients));
        } finally {
            $this->coordinator->detachSlaveSyncEventLoop();
            $loop->close();
        }
        self::assertSame($recipients, array_column($alerts, 'to'));
        foreach ($alerts as $alert) {
            self::assertSame('Offline slave', $alert['params'][ProtectedModeSlaveAlertMailTemplate::PARAM_NODE_NAME]);
            self::assertSame(
                ProtectedModeSlaveAlertMailTemplate::REASON_SYNC_OVERDUE,
                $alert['params'][ProtectedModeSlaveAlertMailTemplate::PARAM_REASON],
            );
        }
    }

    public function testPromotionPaysForWorkingRoutesBeforeReadingTheirPictures(): void
    {
        $loop = new EventLoop();
        $this->coordinator->attachSlaveSyncEventLoop($loop);
        try {
            $this->withDaemonTruthSource(function () use ($loop): void {
                $this->mesh->leader = self::SELF;
                for ($i = 1; $i <= 70; ++$i) {
                    $this->mesh->connect("peer-{$i}", NodeRole::Master);
                }
                $this->coordinator->onBecameLeader();
                self::assertSame(0, $this->mesh->workingSessionReads);
                $this->coordinator->dispatchSlaveSyncReady();
                self::assertSame(32, $this->mesh->workingSessionReads);
                self::assertSame(0, $this->mesh->pictureReads);

                $this->drainNative($loop);
                self::assertSame(70, $this->mesh->workingSessionReads);
                self::assertSame(70, $this->mesh->pictureReads);
            });
        } finally {
            $this->coordinator->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    public function testTheNextGenerationDoesNotInheritAnUnvisitedPeerFromTheOldPortion(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->mesh->leader = self::SELF;
            for ($i = 1; $i <= 32; ++$i) {
                $this->mesh->connect("peer-{$i}", NodeRole::Master);
            }
            $absent = $this->mesh->connect('node-b', NodeRole::Master);
            $this->coordinator->onBecameLeader();
            $this->receiveEnable('node-b', $this->directWindowData());
            $first = $this->mesh->intent->target->descriptor->freezeId;
            $this->report($absent, $first, StateProtectedModeRuntime::PHASE_VERIFYING);

            $this->mesh->disconnect($absent);
            $this->coordinator->onFreezeTopicChanged();
            $this->coordinator->tickSlaveSync(101);
            $this->coordinator->onDisable('node-b', 'index', null);
            $this->coordinator->onEnable(self::SELF, $this->directWindowData(initiatorNodeId: self::SELF));
            self::assertNotContains('node-b', $this->mesh->intent->target->barrierNodeIds);
            $this->step(101);

            $this->mesh->positioned = false;
            $fresh = $this->mesh->connect('node-b', NodeRole::Master);
            $this->coordinator->onFreezeSessionReady($fresh);
            $this->report($fresh, $first, StateProtectedModeRuntime::PHASE_INACTIVE, false);
            $requests = $this->catchUpRequests($this->coordinator);
            self::assertArrayNotHasKey('node-b', $requests);
        });
    }

    public function testTheCatchUpWarningUsesTheSlaveRoleLearnedAfterTheFirstPortion(): void
    {
        $alerts = $this->captureSlaveAlerts(function (): void {
            $this->withDaemonTruthSource(function (): void {
                $phase = StateProtectedModeRuntime::PHASE_VERIFYING;
                $target = new FreezeTarget($phase, StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW, true,
                    ['node-c'], $this->freeze(), new FreezeWindowSnapshot([], [], 0, []));
                $this->follow($target);
                $this->mesh->disconnect($this->mesh->freezeSession('node-b'));
                ++$this->mesh->term;
                $this->promote(array_map(static fn (int $i): string => "peer-{$i}", range(1, 32)));
                $this->step();
                $now = 200 + Hilos::$env[EnvConstants::HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT]->int();
                $this->coordinator->tickSlaveSync($now);
                $this->coordinator->onFreezeSessionReady($this->mesh->connect('node-c', NodeRole::Slave));
                $this->step($now);
                $this->step($now);
            });
        });
        self::assertCount(1, $alerts);
        self::assertSame('node-c', $alerts[0]['params'][ProtectedModeSlaveAlertMailTemplate::PARAM_NODE_ID]);
    }

    public function testEndingTheSessionDuringCircleSendKeepsItsOriginalCatchUpDeadline(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote(['node-b']);
            $this->receiveEnable('node-b', $this->directWindowData());
            $selected = $this->mesh->freezeSession('node-b');
            $generation = $this->mesh->intent->target->descriptor->freezeId;
            $phase = StateProtectedModeRuntime::PHASE_VERIFYING;
            $this->report($selected, $generation, $phase);
            $late = $this->mesh->connect('node-c', NodeRole::Master);
            $this->coordinator->onFreezeSessionReady($late);
            $this->coordinator->onFreezeIntentPositioned($late, $this->mesh->intent->position);
            $this->step(101);

            $original = $this->catchUpRequests($this->coordinator)['node-c'] ?? null;
            self::assertIsArray($original);
            self::assertSame([$generation], array_keys($original));
            $this->coordinator->onCircle($this->mesh->freezeSession('node-b'), 'index', null, new VerifierCircleSnapshot(0, []));
            $this->mesh->receive($late, null, new FreezeApplied($generation, $phase, true));
            $this->mesh->onDirectCircle = function (PeerNodeSession $held) use ($late): void {
                if ($held === $late) {
                    $this->mesh->disconnect($held);
                    $this->coordinator->onFreezeTopicChanged();
                }
            };
            $this->step(102);
            self::assertNull($this->mesh->freezeSession('node-c'));
            self::assertSame($original, $this->catchUpRequests($this->coordinator)['node-c'] ?? null);
        });
    }

    #[TestWith([NodeRole::Slave], 'slave mail and warning')]
    #[TestWith([NodeRole::Master], 'master warning')]
    public function testReleaseRetainsThePendingGenerationAcrossOldAppliedAndFreshSessions(NodeRole $role): void
    {
        $loop = new EventLoop();
        $rebound = new EventLoop();
        $previousLogFile = new ReflectionProperty(Logger::class, 'logFile')->getValue();
        $previousLevel = Logger::writeLevel();
        Logger::resetLogFile();
        Logger::setWriteLevel(LogLevel::Warning);
        ob_start();
        try {
            $alerts = $this->captureSlaveAlerts(function () use ($role, $loop, $rebound): void {
                $this->withDaemonTruthSource(function () use ($role, $loop, $rebound): void {
                    $this->exercisePendingRelease($role, $loop, $rebound);
                });
            });
        } finally {
            ob_end_clean();
            if ($previousLogFile !== null) {
                Logger::setLogFile($previousLogFile);
            }
            Logger::setWriteLevel($previousLevel);
            $this->coordinator->detachSlaveSyncEventLoop();
            $loop->close();
            $rebound->close();
        }
        if ($role === NodeRole::Master) {
            self::assertSame([], $alerts);
            return;
        }
        self::assertCount(2, $alerts);
        $release = $alerts[0]['params'];
        self::assertSame('node-b', $release[ProtectedModeSlaveAlertMailTemplate::PARAM_NODE_ID]);
        self::assertSame('sync-overdue', $release[ProtectedModeSlaveAlertMailTemplate::PARAM_REASON]);
        self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $release[ProtectedModeSlaveAlertMailTemplate::PARAM_PHASE]);
        self::assertSame('manual_maintenance', $release[ProtectedModeSlaveAlertMailTemplate::PARAM_OPERATION]);
        self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $alerts[1]['params'][ProtectedModeSlaveAlertMailTemplate::PARAM_PHASE]);
    }

    public function testAnOldInactiveFactLeavesAnObservedOccupiedGenerationAvailableForRelease(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->mesh->leader = self::SELF;
            $held = $this->mesh->connect('node-b', NodeRole::Slave);
            $this->coordinator->onBecameLeader();
            $this->receiveEnable('node-b', $this->directWindowData());
            $first = $this->mesh->intent->target->descriptor->freezeId;
            $this->report($held, $first, StateProtectedModeRuntime::PHASE_VERIFYING);
            $this->coordinator->onDisable('node-b', 'index', null);
            $this->report($held, $first, StateProtectedModeRuntime::PHASE_INACTIVE, false);

            $this->receiveEnable('node-b', $this->directWindowData());
            $second = $this->mesh->intent->target->descriptor->freezeId;
            $this->report($held, $second, StateProtectedModeRuntime::PHASE_VERIFYING);
            self::assertSame([], $this->catchUpRequests($this->coordinator));

            $this->mesh->disconnect($held);
            $fresh = $this->mesh->connect('node-b', NodeRole::Slave);
            $this->coordinator->onFreezeSessionReady($fresh);
            $this->coordinator->onDisable('node-b', 'index', null);
            $this->report($fresh, $first, StateProtectedModeRuntime::PHASE_INACTIVE, false);
            self::assertSame([$second], array_keys($this->catchUpRequests($this->coordinator)['node-b'] ?? []));
            $this->report($fresh, $second, StateProtectedModeRuntime::PHASE_INACTIVE, false);
            self::assertSame([], $this->catchUpRequests($this->coordinator));
        });
    }

    public function testNativeAppliedCancelsTheNearestThenTheLastDeadline(): void
    {
        $loop = new EventLoop();
        $this->coordinator->attachSlaveSyncEventLoop($loop);
        try {
            $this->withDaemonTruthSource(function () use ($loop): void {
                $this->mesh->leader = self::SELF;
                $first = $this->mesh->connect('node-b', NodeRole::Slave);
                $this->coordinator->onBecameLeader();
                $this->receiveEnable('node-b', $this->directWindowData());
                $generation = $this->mesh->intent->target->descriptor->freezeId;
                $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
                $timeout = Hilos::$env[EnvConstants::HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT]->int();
                $this->coordinator->dispatchSlaveSyncReady($now);
                $timer = $this->catchUpTimer();
                self::assertSame($now + $timeout, $timer->getDeadline());

                $last = $this->mesh->connect('node-c', NodeRole::Master);
                $this->coordinator->onFreezeSessionReady($last);
                $this->coordinator->onFreezeIntentPositioned($last, $this->mesh->intent->position);
                $this->coordinator->dispatchSlaveSyncReady($now + 1);
                self::assertSame($now + $timeout, $timer->getDeadline());

                $this->mesh->receive($first, null, new FreezeApplied($generation, StateProtectedModeRuntime::PHASE_VERIFYING, true));
                $this->coordinator->onFreezeTopicChanged();
                $this->coordinator->dispatchSlaveSyncReady($now + 2);
                self::assertSame($now + 1 + $timeout, $timer->getDeadline());

                $this->mesh->receive($last, null, new FreezeApplied($generation, StateProtectedModeRuntime::PHASE_VERIFYING, true));
                $this->coordinator->onFreezeTopicChanged();
                $this->drainNative($loop);
                self::assertNull($timer->getDeadline());
                self::assertFalse($this->coordinator->hasSlaveSyncReadyWork());
            });
        } finally {
            $this->coordinator->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    /**
     * @param bool $firstAlreadyWarned Whether the first release warned before the next position
     */
    #[TestWith([false], 'original deadline still pending')]
    #[TestWith([true], 'original warning already sent')]
    public function testPositionedReleasesWarnAtTheirOwnDeadlines(bool $firstAlreadyWarned): void
    {
        $loop = new EventLoop();
        $previousLogFile = new ReflectionProperty(Logger::class, 'logFile')->getValue();
        $previousLevel = Logger::writeLevel();
        Logger::resetLogFile();
        Logger::setWriteLevel(LogLevel::Warning);
        ob_start();
        try {
            $alerts = $this->captureSlaveAlerts(function () use ($loop, $firstAlreadyWarned): void {
                $this->withDaemonTruthSource(function () use ($loop, $firstAlreadyWarned): void {
                    $this->coordinator->attachSlaveSyncEventLoop($loop);
                    $timeout = Hilos::$env[EnvConstants::HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT]->int();
                    $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND - 3 * $timeout;
                    $first = $this->releaseWithPendingSlave($now);
                    $firstDeadline = $now + $timeout;
                    $timer = $this->catchUpTimer();
                    self::assertSame($firstDeadline, $timer->getDeadline());

                    if ($firstAlreadyWarned) {
                        $loop->tick();
                        $this->coordinator->dispatchSlaveSyncReady($firstDeadline);
                        self::assertNull($timer->getDeadline());
                    }
                    $nextVisit = $firstAlreadyWarned ? $firstDeadline + 3 : $now + 4;
                    $next = $this->releaseWithLatePosition('site_reopening', $nextVisit - 1);
                    $nextDeadline = $nextVisit + $timeout;
                    $this->coordinator->dispatchSlaveSyncReady($nextVisit);
                    self::assertSame($firstAlreadyWarned ? $nextDeadline : $firstDeadline, $timer->getDeadline());

                    if (!$firstAlreadyWarned) {
                        $loop->tick();
                        $this->coordinator->dispatchSlaveSyncReady($firstDeadline);
                        self::assertSame($nextDeadline, $timer->getDeadline());
                    }
                    self::assertSame(1, substr_count((string) ob_get_contents(), 'sync-overdue'));
                    self::assertStringContainsString(
                        "node 'node-b' generation '{$first}' phase 'inactive': sync-overdue",
                        (string) ob_get_contents(),
                    );

                    $loop->tick();
                    self::assertTrue($this->coordinator->hasSlaveSyncReadyWork());
                    $this->coordinator->dispatchSlaveSyncReady($nextDeadline);
                    self::assertNull($timer->getDeadline());
                    self::assertStringContainsString(
                        "node 'node-b' generation '{$next}' phase 'inactive': sync-overdue",
                        (string) ob_get_contents(),
                    );
                    $this->coordinator->onFreezeTopicChanged();
                    $this->coordinator->dispatchSlaveSyncReady($nextDeadline + 1);
                    self::assertSame(2, substr_count((string) ob_get_contents(), 'sync-overdue'));
                });
            });
        } finally {
            ob_end_clean();
            if ($previousLogFile !== null) {
                Logger::setLogFile($previousLogFile);
            }
            Logger::setWriteLevel($previousLevel);
            $this->coordinator->detachSlaveSyncEventLoop();
            $loop->close();
        }
        self::assertSame(
            ['manual_maintenance', 'site_reopening'],
            array_column(array_column($alerts, 'params'), ProtectedModeSlaveAlertMailTemplate::PARAM_OPERATION),
        );
    }

    /**
     * @param bool $positionThird Whether the same peer gets another position before the first visit
     */
    #[TestWith([false], 'two releases')]
    #[TestWith([true], 'three releases')]
    public function testFreshInactiveSettlesOnlyItsReleasedGeneration(bool $positionThird): void
    {
        $loop = new EventLoop();
        $this->coordinator->attachSlaveSyncEventLoop($loop);
        try {
            $this->withDaemonTruthSource(function () use ($loop, $positionThird): void {
                $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
                $timeout = Hilos::$env[EnvConstants::HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT]->int();
                $first = $this->releaseWithPendingSlave($now);
                $timer = $this->catchUpTimer();
                self::assertSame($now + $timeout, $timer->getDeadline());
                $next = $this->releaseWithLatePosition('site_reopening', $now + 2);
                $third = $positionThird ? $this->releaseWithLatePosition('site_maintenance') : null;

                $fresh = $this->mesh->connect('node-b', NodeRole::Slave);
                $this->coordinator->onFreezeSessionReady($fresh);
                $this->mesh->receive($fresh, null, new FreezeApplied($first, StateProtectedModeRuntime::PHASE_INACTIVE, false));
                $this->coordinator->onFreezeTopicChanged();
                $this->coordinator->dispatchSlaveSyncReady($now + 3);
                self::assertSame($now + 3 + $timeout, $timer->getDeadline());

                $this->mesh->receive($fresh, null, new FreezeApplied($next, StateProtectedModeRuntime::PHASE_INACTIVE, false));
                $this->coordinator->onFreezeTopicChanged();
                $this->coordinator->dispatchSlaveSyncReady($now + 4);
                if ($third !== null) {
                    self::assertSame($now + 3 + $timeout, $timer->getDeadline());
                    $this->mesh->receive($fresh, null, new FreezeApplied($third, StateProtectedModeRuntime::PHASE_INACTIVE, false));
                    $this->coordinator->onFreezeTopicChanged();
                    $this->coordinator->dispatchSlaveSyncReady($now + 5);
                }
                self::assertNull($timer->getDeadline());
                self::assertFalse($this->coordinator->hasSlaveSyncReadyWork());
                self::assertFalse($loop->hasReadyWork());
            });
        } finally {
            $this->coordinator->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    /**
     * @param float $now First observation of the selected slave
     * @return string Released generation still owed by the slave
     */
    private function releaseWithPendingSlave(float $now): string
    {
        $this->mesh->leader = self::SELF;
        $held = $this->mesh->connect('node-b', NodeRole::Slave);
        $this->coordinator->onBecameLeader();
        $this->coordinator->onEnable(self::SELF, $this->directWindowData(initiatorNodeId: self::SELF));
        $generation = $this->mesh->intent->target->descriptor->freezeId;
        $this->coordinator->dispatchSlaveSyncReady($now);
        $this->coordinator->onDisable(self::SELF, 'index', null);
        $this->mesh->disconnect($held);
        $this->coordinator->onFreezeTopicChanged();
        $this->coordinator->dispatchSlaveSyncReady($now + 1);
        return $generation;
    }

    /**
     * @param string $operation Operation protected by the next direct window
     * @param ?float $closeAt Optional pass to close the target before the late peer arrives
     * @return string Released generation whose position was assigned to the returning slave
     */
    private function releaseWithLatePosition(string $operation, ?float $closeAt = null): string
    {
        $this->coordinator->onEnable(self::SELF, $this->directWindowData($operation, initiatorNodeId: self::SELF));
        if ($closeAt !== null) {
            $this->coordinator->dispatchSlaveSyncReady($closeAt);
            self::assertTrue($this->mesh->intent->target->barrierClosed);
        }
        $intent = $this->mesh->intent;
        $generation = $intent->target->descriptor->freezeId;
        self::assertNotContains('node-b', $intent->target->barrierNodeIds);
        $held = $this->mesh->connect('node-b', NodeRole::Slave);
        $this->coordinator->onFreezeSessionReady($held);
        $this->coordinator->onFreezeIntentPositioned($held, $intent->position);
        $this->coordinator->onDisable(self::SELF, 'index', null);
        self::assertNull($this->mesh->intent->target);
        self::assertTrue($this->mesh->intent->allowsRelease($generation));
        $this->mesh->disconnect($held);
        $this->coordinator->onFreezeTopicChanged();
        return $generation;
    }

    public function testMissedBarrierEmailPrecedesTheNewLocalGeneration(): void
    {
        $alerts = $this->captureSlaveAlerts(function (): void {
            $this->withDaemonTruthSource(function (): void {
                $this->mesh->role = NodeRole::Slave;
                $target = $this->target($this->freeze(), StateProtectedModeRuntime::PHASE_ACTIVE, closed: true);
                $this->follow($target);
                $this->follow($target);
                $this->coordinator->onRosterStopped();
                $this->step();
                self::assertSame($target->descriptor->freezeId, Hilos::$rt->hilosProtectedModeRuntime->freezeId);
            });
        });
        self::assertCount(1, $alerts);
        self::assertSame('missed-barrier', $alerts[0]['params']['reason']);
        self::assertNull($alerts[0]['freezeId']);
    }

    /**
     * @param NodeRole $role Peer whose release is outstanding
     * @param EventLoop $loop Original native binding
     * @param EventLoop $rebound Binding that must keep the original clock
     */
    private function exercisePendingRelease(NodeRole $role, EventLoop $loop, EventLoop $rebound): void
    {
        $this->mesh->leader = self::SELF;
        $held = $this->mesh->connect('node-b', $role);
        $this->coordinator->onBecameLeader();
        $this->receiveEnable('node-b', $this->directWindowData());
        $first = $this->mesh->intent->target->descriptor->freezeId;
        $this->report($held, $first, StateProtectedModeRuntime::PHASE_VERIFYING);
        $this->coordinator->onDisable('node-b', 'index', null);
        $this->report($held, $first, StateProtectedModeRuntime::PHASE_INACTIVE, false);

        $this->coordinator->attachSlaveSyncEventLoop($loop);
        $this->receiveEnable('node-b', $this->directWindowData());
        $second = $this->mesh->intent->target->descriptor->freezeId;
        self::assertNotSame($first, $second);
        $timeout = Hilos::$env[EnvConstants::HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT]->int();
        // Stage both rounds on the observation clock, with both native deadlines already due to libevent.
        $deadline = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND - $timeout - 4;
        $this->coordinator->dispatchSlaveSyncReady($deadline - $timeout);
        $timer = $this->catchUpTimer();
        self::assertSame($deadline, $timer->getDeadline());

        $this->coordinator->onDisable('node-b', 'index', null);
        $this->coordinator->dispatchSlaveSyncReady($deadline - 3);
        self::assertNull($this->mesh->intent->target);
        self::assertSame($first, $this->mesh->freezePicture($held)?->applied?->freezeId);
        self::assertSame($deadline, $timer->getDeadline(), 'The older applied cannot settle this release');
        $this->mesh->disconnect($held);
        $this->coordinator->onFreezeTopicChanged();
        $this->coordinator->dispatchSlaveSyncReady($deadline - 2);
        self::assertSame($deadline, $timer->getDeadline());
        $reconnected = $this->mesh->connect('node-b', $role);
        $this->coordinator->onFreezeSessionReady($reconnected);
        $this->mesh->receive($reconnected, null, new FreezeApplied($first, StateProtectedModeRuntime::PHASE_INACTIVE, false));
        $this->coordinator->dispatchSlaveSyncReady($deadline - 2);
        self::assertSame($deadline, $timer->getDeadline());
        $this->mesh->disconnect($reconnected);

        $this->coordinator->attachSlaveSyncEventLoop($rebound);
        $this->coordinator->dispatchSlaveSyncReady($deadline - 1);
        self::assertNull($timer->getDeadline());
        self::assertSame($deadline, $this->catchUpTimer()->getDeadline());
        self::assertStringNotContainsString('sync-overdue', (string) ob_get_contents());
        $loop->tick();
        self::assertFalse($this->coordinator->hasSlaveSyncReadyWork());
        $rebound->tick();
        self::assertTrue($this->coordinator->hasSlaveSyncReadyWork());
        self::assertStringNotContainsString('sync-overdue', (string) ob_get_contents());
        $this->coordinator->dispatchSlaveSyncReady($deadline);
        self::assertStringContainsString("node 'node-b' generation '{$second}' phase 'inactive': sync-overdue", (string) ob_get_contents());
        self::assertSame(1, substr_count((string) ob_get_contents(), 'sync-overdue'));
        self::assertNull($this->catchUpTimer()->getDeadline());

        $fresh = $this->mesh->connect('node-b', $role);
        $this->coordinator->onFreezeSessionReady($fresh);
        $this->mesh->receive($held, null, new FreezeApplied($second, StateProtectedModeRuntime::PHASE_INACTIVE, false));
        $this->mesh->receive($fresh, null, new FreezeApplied($first, StateProtectedModeRuntime::PHASE_INACTIVE, false));
        $this->coordinator->dispatchSlaveSyncReady($deadline + 1);
        self::assertSame([$second], array_keys($this->catchUpRequests($this->coordinator)['node-b'] ?? []));
        self::assertNull($this->catchUpTimer()->getDeadline());
        self::assertSame(1, substr_count((string) ob_get_contents(), 'sync-overdue'));

        $this->mesh->receive($fresh, null, new FreezeApplied($second, StateProtectedModeRuntime::PHASE_INACTIVE, false));
        $this->coordinator->onFreezeTopicChanged();
        $this->coordinator->dispatchSlaveSyncReady($deadline + 2);
        self::assertSame([], $this->catchUpRequests($this->coordinator));
        self::assertNull($this->catchUpTimer()->getDeadline());

        $this->receiveEnable('node-b', $this->directWindowData());
        $third = $this->mesh->intent->target->descriptor->freezeId;
        self::assertNotSame($second, $third);
        $this->coordinator->dispatchSlaveSyncReady($deadline + 3);
        $nextDeadline = $deadline + 3 + $timeout;
        self::assertSame($nextDeadline, $this->catchUpTimer()->getDeadline());
        self::assertFalse($this->coordinator->hasSlaveSyncReadyWork());
        $rebound->tick();
        self::assertTrue($this->coordinator->hasSlaveSyncReadyWork());
        $this->coordinator->dispatchSlaveSyncReady($nextDeadline);
        self::assertStringContainsString("node 'node-b' generation '{$third}' phase 'verifying': sync-overdue", (string) ob_get_contents());
        self::assertSame(2, substr_count((string) ob_get_contents(), 'sync-overdue'));
    }

    /** @return EventLoopTimer Native handle for the current catch-up binding */
    private function catchUpTimer(): EventLoopTimer
    {
        return new ReflectionProperty(ClusterProtectedMode::class, 'slaveSyncTimer')->getValue($this->coordinator);
    }

    /**
     * @param EventLoop $loop Native ready queue without a real-time expiry wait
     * @param ?float $now Explicit monotonic time for the portions, or null for the process clock
     */
    private function drainNative(EventLoop $loop, ?float $now = null): void
    {
        for ($pass = 0; $pass < 20; ++$pass) {
            $loop->tick();
            $this->coordinator->dispatchSlaveSyncReady($now);
            if (!$loop->hasReadyWork() && !$this->coordinator->hasSlaveSyncReadyWork()) {
                return;
            }
        }
        self::fail('Finite freeze work did not settle into an external wait');
    }

    /**
     * @param callable(Closure(): int): void $work Machine path with a counter for real raw-mail calls
     * @param string $recipients Raw configured alert recipient list
     * @return list<array{params: array<string, mixed>, freezeId: ?string, to: string}> Mail and identity at each send
     */
    private function captureSlaveAlerts(callable $work, string $recipients = 'ops@example.com'): array
    {
        $previousMail = Hilos::$mail;
        $previousDatabase = Hilos::$db;
        $previousRecipients = getenv(EnvConstants::HILOS_PROTECTED_MODE_ALERT_EMAILS->name);
        putenv(EnvConstants::HILOS_PROTECTED_MODE_ALERT_EMAILS->name . '=' . $recipients);
        $sent = [];
        $mailer = $this->getMockBuilder(HilosMailer::class)->onlyMethods(['send'])->getMock();
        $mailer->method('send')->willReturnCallback(static function (EmailMessage|MailSendSignalData $message) use (&$sent): void {
            $sent[] = ['params' => $message->params, 'freezeId' => Hilos::$rt->hilosProtectedModeRuntime->freezeId, 'to' => $message->to];
        });
        Hilos::$mail = $mailer;
        Hilos::$db = null;
        try {
            $work(static function () use (&$sent): int {
                return count($sent);
            });
            $this->assertNull(Hilos::$db);
        } finally {
            Hilos::$mail = $previousMail;
            Hilos::$db = $previousDatabase;
            putenv($previousRecipients === false ? EnvConstants::HILOS_PROTECTED_MODE_ALERT_EMAILS->name
                : EnvConstants::HILOS_PROTECTED_MODE_ALERT_EMAILS->name . '=' . $previousRecipients);
        }
        return $sent;
    }

    public function testNativeQueuedCallbacksDoNotRetainADiscardedCoordinator(): void
    {
        $loop = new EventLoop();
        $sync = new ClusterProtectedMode(self::SELF, $this->mesh, $this->executor);
        $sync->attachSlaveSyncEventLoop($loop);
        $weak = WeakReference::create($sync);
        unset($sync);
        try {
            self::assertNull($weak->get());
            $loop->tick();
            self::assertFalse($loop->hasReadyWork());
        } finally {
            $loop->close();
        }
    }

    public function testFollowerRequestEnableWithoutKnownLeaderDeliversRefusalLocally(): void
    {
        $this->mesh->leader = null;

        $this->coordinator->requestEnable($this->enableDataFrom(self::SELF));

        $this->assertSame([], $this->mesh->calls);
        $this->assertSame([
            [
                'agentType' => 'backup',
                'agentIndex' => '0',
                'reason' => ProtectedModeRefusalCopy::NOT_DELIVERED,
            ],
        ], $this->relay->refusedCalls);
    }

    public function testFollowerInitiatorNodeRelaysRefusedFromLeaderToLocalRelay(): void
    {
        $this->mesh->leader = 'node-x';
        $held = $this->mesh->connect('node-x', NodeRole::Master);

        $this->coordinator->requestEnable($this->enableDataFrom(self::SELF));
        $this->assertSame([['sendEnable', 'node-x']], $this->mesh->calls);

        $this->mesh->answerEnable($held, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::FreezeConflict));
        $this->mesh->answerEnable($held, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::FreezeConflict));

        $this->assertSame([
            [
                'agentType' => 'backup',
                'agentIndex' => '0',
                'reason' => ProtectedModeRefusalCopy::ANOTHER_OPERATION,
            ],
        ], $this->relay->refusedCalls);
    }

    #[TestWith([false], 'leader route survives quorum loss')]
    #[TestWith([true], 'logical session has no working writer')]
    public function testFollowerRequiresAWorkingLeaderSessionAndTermForEnable(bool $withoutWriter): void
    {
        $this->mesh->leader = 'node-x';
        $this->mesh->connect('node-x', NodeRole::Master);
        if ($withoutWriter) {
            $this->mesh->hasWorkingWriter = false;
        } else {
            $this->mesh->term = null;
        }

        $this->coordinator->requestEnable($this->enableDataFrom(self::SELF));

        self::assertSame([], $this->mesh->calls);
        self::assertSame([ProtectedModeRefusalCopy::NOT_DELIVERED], array_column($this->relay->refusedCalls, 'reason'));
    }

    #[TestWith([false], 'previous leader')]
    #[TestWith([true], 'previous session to the same leader')]
    public function testAnEarlierRefusalDoesNotConsumeTheNextEnable(bool $sameLeader): void
    {
        $this->mesh->leader = 'node-x';
        $earlier = $this->mesh->connect('node-x', NodeRole::Master);
        $this->coordinator->requestEnable($this->enableDataFrom(self::SELF));

        if ($sameLeader) {
            $this->mesh->disconnect($earlier);
        } else {
            $this->mesh->leader = 'node-y';
            ++$this->mesh->term;
        }
        $current = $this->mesh->connect($this->mesh->leader, NodeRole::Master);
        $this->coordinator->requestEnable($this->enableDataFrom(self::SELF));
        $retired = ProtectedModeRefusalCopy::UNKNOWN;
        $this->mesh->answerEnable($earlier, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::FreezeConflict));
        self::assertSame([$retired], array_column($this->relay->refusedCalls, 'reason'));

        $this->mesh->answerEnable($current, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::FreezeConflict));
        self::assertSame([$retired, ProtectedModeRefusalCopy::ANOTHER_OPERATION], array_column($this->relay->refusedCalls, 'reason'));
    }

    #[TestWith([false], 'two initiators in one term')]
    #[TestWith([true], 'same session with a new term')]
    public function testTheNextEnableWaitsForTheOutstandingReplyOnTheSameSession(bool $newTerm): void
    {
        $this->mesh->leader = 'node-x';
        $held = $this->mesh->connect('node-x', NodeRole::Master);
        $first = $this->enableDataFrom(self::SELF);
        $second = $this->enableDataFrom(self::SELF, agentIndex: 1);
        $this->coordinator->requestEnable($first);

        if ($newTerm) {
            ++$this->mesh->term;
            $this->coordinator->onFreezeAuthorityLost();
        }
        $this->coordinator->requestEnable($second);
        self::assertSame([$first], $this->mesh->sentEnables);
        $secondRefusal = ['agentType' => 'backup', 'agentIndex' => '1', 'reason' => ProtectedModeRefusalCopy::ANOTHER_OPERATION];
        self::assertSame([$secondRefusal], $this->relay->refusedCalls);

        $result = $newTerm ? new PeerRequestOutcome(DeliveryOutcome::Unknown)
            : new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::FreezeConflict);
        $this->mesh->answerEnable($held, $result);
        $expected = $this->relay->refusedCalls;
        self::assertSame([
            $secondRefusal,
            ['agentType' => 'backup', 'agentIndex' => '0', 'reason' => $newTerm
                ? ProtectedModeRefusalCopy::UNKNOWN : ProtectedModeRefusalCopy::ANOTHER_OPERATION],
        ], $expected);
        $this->mesh->answerEnable($held, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::FreezeConflict));
        self::assertSame($expected, $this->relay->refusedCalls);

        $this->coordinator->requestEnable($second);
        self::assertSame([$first, $second], $this->mesh->sentEnables);
        $this->mesh->answerEnable($held, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::FreezeUnavailable));
        self::assertSame([
            ...$expected,
            ['agentType' => 'backup', 'agentIndex' => '1', 'reason' => ProtectedModeRefusalCopy::NO_RUNTIME_ROW],
        ], $this->relay->refusedCalls);
    }

    public function testInitiatorDropsEnableRequestWhenNoLeaderIsKnown(): void
    {
        $this->mesh->leader = null;

        $this->coordinator->requestEnable($this->enableDataFrom(self::SELF));

        $this->assertSame([], $this->executor->calls);
        $this->assertSame([], $this->mesh->calls);
    }

    public function testInitiatorFollowerSendsEnableRequestToLeader(): void
    {
        $this->mesh->leader = 'node-z';
        $this->mesh->connect('node-z', NodeRole::Master);

        $this->coordinator->requestEnable($this->enableDataFrom(self::SELF));

        $this->assertSame([], $this->executor->calls);
        $this->assertSame([['sendEnable', 'node-z']], $this->mesh->calls);
    }

    public function testInitiatorFollowerSendsDisableRequestToLeader(): void
    {
        $this->mesh->leader = 'node-z';
        $this->mesh->connect('node-z', NodeRole::Master);

        $this->coordinator->requestDisable($this->disableData());

        $this->assertSame([], $this->executor->calls);
        $this->assertSame([['sendDisable', 'node-z']], $this->mesh->calls);
    }

    public function testInitiatorFollowerSendsItsProgressMarkToTheLeader(): void
    {
        $this->mesh->leader = 'node-z';

        $this->coordinator->requestProgress($this->progressData());

        $this->assertSame([], $this->executor->calls);
        $this->assertSame([['sendProgress', 'node-z']], $this->mesh->calls);
    }

    public function testInitiatorDropsItsProgressMarkWhenNoLeaderIsKnown(): void
    {
        $this->coordinator->requestProgress($this->progressData());

        $this->assertSame([], $this->mesh->calls);
    }

    public function testAProgressMarkForAFreezeThisNodeDoesNotLeadIsDropped(): void
    {
        // The ordinary tail of an operation whose last marks outlived its freeze; run without the
        // truth source on purpose, because reaching the row here would throw.
        $this->coordinator->onProgress('node-b', 'backup', 0);

        $this->assertNull(Hilos::$rt?->hilosProtectedModeRuntime?->progressAt);
    }

    public function testACircleOfferedUnderNoFreezeWithNoKnownLeaderIsDropped(): void
    {
        // Run without the truth source on purpose: reaching the row here would throw.
        $this->coordinator->requestCircle($this->circleData());

        $this->assertSame([], Hilos::$rt?->hilosProtectedModeRuntime?->circleSessionTokenHashes);
        $this->assertSame([], $this->mesh->calls);
    }

    public function testSlaveInitiatorAddressesItsMembershipLeaderForEveryFreezeRequest(): void
    {
        $server = $this->usePlacementPeerMesh();
        $leader = $this->protectedModePeerLink($server, 'leader', NodeRole::Master);
        $other = $this->protectedModePeerLink($server, 'other', NodeRole::Master);
        socket_write($leader[1], $this->peerSession->lines($leader[0],
            PeerTestMembership::snapshot(leadership: new MembershipLeadershipClaim(1, true))));
        $leader[0]->read();
        $this->protectedModePeerFrames($leader);
        $this->protectedModePeerFrames($other);
        $this->assertSame('leader', Hilos::$cluster->leadership()->leaderId());
        $this->assertSame('leader', $server->leaderNodeId());

        $this->coordinator->requestEnable($this->enableDataFrom(self::SELF));
        $this->coordinator->requestVerify(new ProtectedModeVerifySignalData('backup', 0));
        $this->coordinator->requestDisable($this->disableData());
        $this->coordinator->requestProgress($this->progressData());
        $this->coordinator->requestPass(new ProtectedModePassSignalData('backup', 0, 'pass-hash'));
        $this->withDaemonTruthSource(fn () => $this->coordinator->requestAdmit('pass-hash', 'session-hash'));
        $this->coordinator->requestCircle($this->circleData());
        $this->coordinator->requestRefreeze(new ProtectedModeRefreezeSignalData('backup', 0));

        $frames = $this->protectedModePeerFrames($leader);
        $this->assertSame([
            PeerProtectedModeEnableDTO::MESSAGE_TYPE,
            PeerProtectedModeDisableDTO::MESSAGE_TYPE,
            PeerProtectedModeProgressDTO::MESSAGE_TYPE,
            PeerProtectedModePassDTO::MESSAGE_TYPE,
            PeerProtectedModeAdmitDTO::MESSAGE_TYPE,
            PeerProtectedModeCircleDTO::MESSAGE_TYPE,
            PeerProtectedModeRefreezeDTO::MESSAGE_TYPE,
        ], array_map(static fn(PeerDTO $frame): string => $frame->getType(), $frames));
        $this->assertSame(self::SELF, $frames[0]->data->initiatorNodeId);
        $this->assertSame('backup', $frames[0]->data->initiatorAgentType);
        $this->assertSame(0, $frames[0]->data->initiatorAgentIndex);
        $this->assertSame('backup', $frames[1]->data->initiatorAgentType);
        $this->assertSame(0, $frames[1]->data->initiatorAgentIndex);
        foreach ([2, 3, 5, 6] as $index) {
            $this->assertSame('backup', $frames[$index]->initiatorAgentType);
            $this->assertSame(0, $frames[$index]->initiatorAgentIndex);
        }
        $this->assertSame('pass-hash', $frames[3]->passHash);
        $this->assertSame('session-hash', $frames[4]->sessionTokenHash);
        $this->assertSame(['hash-a'], $frames[5]->snapshot->sessionTokenHashes);
        $this->assertSame([], $this->protectedModePeerFrames($other));

        $this->withDaemonTruthSource(function () use ($leader, $other): void {
            $target = $this->target(
                $this->freeze(), StateProtectedModeRuntime::PHASE_ACTIVE, closed: true,
            );
            $picture = new FreezePicture(new FreezeIntent(1, $target, [], []), null);
            socket_write($leader[1], $this->peerSession->lines($leader[0], new PeerTopicSnapshotDTO(PeerTopicName::Freeze, 1, $picture)));
            $leader[0]->read();
            $this->step();
            $this->coordinator->onRosterStopped();
            $this->step();
            $this->protectedModePeerFrames($leader);
            $this->protectedModePeerFrames($other);

            $this->coordinator->requestVerify(new ProtectedModeVerifySignalData('backup', 0));
            $frames = $this->protectedModePeerFrames($leader);
            self::assertCount(1, $frames);
            self::assertInstanceOf(PeerProtectedModeVerifyDTO::class, $frames[0]);
            self::assertSame('backup', $frames[0]->initiatorAgentType);
            self::assertSame(0, $frames[0]->initiatorAgentIndex);
        });
        $this->assertSame([], $this->protectedModePeerFrames($other));
        $this->assertSame([], $this->relay->refusedCalls);
    }

    public function testSlaveWithoutMembershipLeaderRefusesDespiteAuthenticatedMasters(): void
    {
        $server = $this->usePlacementPeerMesh();
        $master = $this->protectedModePeerLink($server, 'master', NodeRole::Master);
        $this->protectedModePeerFrames($master);

        $this->coordinator->requestEnable($this->enableDataFrom(self::SELF));

        $this->assertNull($server->leaderNodeId());
        $this->assertSame([], $this->protectedModePeerFrames($master));
        $this->assertSame([
            ['agentType' => 'backup', 'agentIndex' => '0', 'reason' => ProtectedModeRefusalCopy::NOT_DELIVERED],
        ], $this->relay->refusedCalls);
    }

    public function testSlaveForgetsTheMasterThatWithdrewItsClaimAndAddressesTheSuccessor(): void
    {
        $server = $this->usePlacementPeerMesh();
        $old = $this->protectedModePeerLink($server, 'old', NodeRole::Master);
        $next = $this->protectedModePeerLink($server, 'next', NodeRole::Master);
        socket_write($old[1], $this->peerSession->lines($old[0],
            PeerTestMembership::snapshot(leadership: new MembershipLeadershipClaim(1, true))));
        $old[0]->read();
        $this->assertSame('old', $server->leaderNodeId());
        socket_write($next[1], $this->peerSession->lines($next[0],
            PeerTestMembership::snapshot(leadership: new MembershipLeadershipClaim(0, false))));
        $next[0]->read();
        $this->assertSame('old', $server->leaderNodeId());

        socket_write($old[1], $this->peerSession->lines($old[0], PeerTestMembership::change(2, new MembershipLeadershipClaim(1, false))));
        $old[0]->read();
        $this->assertNull($server->leaderNodeId());
        $this->coordinator->requestEnable($this->enableDataFrom(self::SELF));
        $this->assertSame(ProtectedModeRefusalCopy::NOT_DELIVERED, $this->relay->refusedCalls[0]['reason']);

        socket_write($next[1], $this->peerSession->lines($next[0], PeerTestMembership::change(2, new MembershipLeadershipClaim(2, true))));
        $next[0]->read();
        socket_write($old[1], $this->peerSession->lines($old[0], PeerTestMembership::change(3, new MembershipLeadershipClaim(1, false))));
        $old[0]->read();
        $this->protectedModePeerFrames($old);
        $this->protectedModePeerFrames($next);
        $this->assertSame('next', $server->leaderNodeId());
        $this->coordinator->requestEnable($this->enableDataFrom(self::SELF));

        $this->assertSame([], $this->protectedModePeerFrames($old));
        $frames = $this->protectedModePeerFrames($next);
        $this->assertCount(1, $frames);
        $this->assertInstanceOf(PeerProtectedModeEnableDTO::class, $frames[0]);
    }

    public function testSlaveDoesNotAddressAMembershipLeaderWhoseWorkingLinkWasLost(): void
    {
        $server = $this->usePlacementPeerMesh();
        $leader = $this->protectedModePeerLink($server, 'leader', NodeRole::Master);
        $other = $this->protectedModePeerLink($server, 'other', NodeRole::Master);
        socket_write($leader[1], $this->peerSession->lines($leader[0],
            PeerTestMembership::snapshot(leadership: new MembershipLeadershipClaim(1, true))));
        $leader[0]->read();
        $this->assertSame('leader', $server->leaderNodeId());
        $this->protectedModePeerFrames($leader);
        $this->protectedModePeerFrames($other);

        $leader[0]->markShouldClose();
        $this->assertNull($server->leaderNodeId());
        $this->assertSame('leader', $server->freezeAuthorityId(), 'The current logical session still owns the claim');
        $server->onLinkClosed($leader[0]);
        $this->assertNull($server->leaderNodeId());
        $this->coordinator->requestEnable($this->enableDataFrom(self::SELF));

        $this->assertSame(ProtectedModeRefusalCopy::NOT_DELIVERED, $this->relay->refusedCalls[0]['reason']);
        $this->assertSame([], $this->protectedModePeerFrames($leader));
        $this->assertSame([], $this->protectedModePeerFrames($other));
    }

    /**
     * Wires the real peer and placement adapters without starting listeners or workers.
     *
     * @param NodeRole $role Local cluster role
     * @return PeerServer Mesh driven by authenticated socket-pair frames
     */
    private function usePlacementPeerMesh(NodeRole $role = NodeRole::Slave): PeerServer
    {
        $server = $this->protectedModePeerServer($role);
        if ($role === NodeRole::Slave) {
            new ReflectionMethod($server, 'onStart')->invoke($server);
        }
        $placement = new ClusterPlacement(self::SELF, $server, $this->createStub(PlacementExecutor::class));
        Closure::bind(static function () use ($server, $placement): void {
            $server->placement = $placement;
        }, null, PeerServer::class)();
        Hilos::$cluster->registerPlacement($placement);
        Hilos::$cluster->registerWorkerPlacement($placement);
        $this->coordinator = new ClusterProtectedMode(self::SELF, $server, $this->executor);
        $server->registerProtectedMode($this->coordinator);

        return $server;
    }

    /**
     * @param string $operation Operation named by the window
     * @param string $agentType Initiating agent type
     * @param ?int $agentIndex Initiating agent index, or null for a singleton
     * @param ?string $initiatorNodeId Entry node, or null for a malformed cluster request
     * @return ProtectedModeEnableSignalData Direct-window request
     */
    private function directWindowData(
        string $operation = 'manual_maintenance',
        string $agentType = 'index',
        ?int $agentIndex = null,
        ?string $initiatorNodeId = 'node-b',
        ?string $freezeAttemptId = null,
    ): ProtectedModeEnableSignalData {
        return new ProtectedModeEnableSignalData(
            $operation, 'operator-accept', 'operator-hash', $agentType, $agentIndex, $initiatorNodeId,
            StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW, $freezeAttemptId,
        );
    }

    /**
     * Runs a write with the daemon registered as the runtime truth source, and drops it after.
     *
     * The row refuses a write from anyone else, and the registration is process-wide, so it is
     * held for exactly the length of the write rather than for the length of the test.
     *
     * @param callable(): void $write Write to run as the truth source
     */
    private function withDaemonTruthSource(callable $write): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        try {
            $write();
        } finally {
            RtTruthSourceRegistry::unregisterDaemon(StateProtectedModeRuntime::RT_ITEM);
        }
    }

    /**
     * Mounts the framework-owned protected mode runtime row, as a real project boot does.
     *
     * @throws StateCollectionNotFoundException When a feature definition names a collection it did not mount
     */
    private function mount(): void
    {
        Hilos::$rt = new ClusterProtectedModeTestRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
    }

    private function enableData(): ProtectedModeEnableSignalData
    {
        return $this->enableDataFrom('node-b');
    }

    private function enableDataFrom(?string $initiatorNodeId, int $agentIndex = 0): ProtectedModeEnableSignalData
    {
        return new ProtectedModeEnableSignalData(
            operation: 'restore',
            initiatorAcceptKey: 'accept-9',
            initiatorSessionTokenHash: null,
            initiatorAgentType: 'backup',
            initiatorAgentIndex: $agentIndex,
            initiatorNodeId: $initiatorNodeId,
        );
    }

    private function circleData(): ProtectedModeCircleSignalData
    {
        return new ProtectedModeCircleSignalData(
            initiatorAgentType: 'backup',
            initiatorAgentIndex: 0,
            namedCount: 1,
            sessionTokenHashes: ['hash-a'],
        );
    }

    private function circleSnapshot(): VerifierCircleSnapshot
    {
        return new VerifierCircleSnapshot(1, ['hash-a']);
    }

    private function progressData(): ProtectedModeProgressSignalData
    {
        return new ProtectedModeProgressSignalData(
            initiatorAgentType: 'backup',
            initiatorAgentIndex: 0,
        );
    }

    private function disableData(): ProtectedModeDisableSignalData
    {
        return new ProtectedModeDisableSignalData(
            initiatorAgentType: 'backup',
            initiatorAgentIndex: 0,
        );
    }

}

/**
 * Project context that registers no runtime state of its own: the framework mount supplies the
 * freeze row.
 *
 * Named apart from its standalone counterpart on purpose - both test files share the namespace, so
 * one context name could not carry two classes and the suite would not load.
 */
final class ClusterProtectedModeTestRtContext extends RtContext
{
    /**
     * Registers no project runtime state: the framework mount supplies the freeze row.
     */
    public function configure(): void
    {
    }
}

trait ProtectedModeCatchUpRequests
{
    /** @return array<string, array<string, array{phase: string, alerted: bool, deadline: float}>> Current diagnostic requests */
    private function catchUpRequests(ClusterProtectedMode $mode): array
    {
        $peers = new ReflectionProperty(ClusterProtectedMode::class, 'catchUpPeers')->getValue($mode);
        $requests = [];
        foreach ($peers->inOrder as $peer) {
            $cursor = '';
            while (($generation = $peer->next($cursor)) !== null) {
                $cursor = $generation->position;
                if ($generation->deadline !== null) {
                    $requests[$peer->id][$generation->id] = [
                        'phase' => $generation->phase,
                        'alerted' => $generation->alerted,
                        'deadline' => $generation->deadline,
                    ];
                }
            }
        }
        return $requests;
    }
}

/** Recording fake of the outbound peer port: captures each send and the roster it advertises. */
final class FakeProtectedModeMesh implements ProtectedModeMesh
{
    public ?string $leader = null;
    public ?int $term = 1;
    public bool $hasWorkingWriter = true;
    public NodeRole $role = NodeRole::Master;
    public ?FreezeIntent $intent = null;
    public ?FreezeApplied $applied = null;
    public bool $positioned = true;
    public int $pictureReads = 0;
    public int $workingSessionReads = 0;
    public ?Closure $onDirectCircle = null;
    public ?Closure $onEnableOutcome = null;
    /** @var list<string> Recipients of ready */
    public array $ready = [];
    /** @var list<ProtectedModeEnableSignalData> Enables handed to the numbered transport */
    public array $sentEnables = [];
    /** @var list<PeerRequestOutcome> Terminal outcomes from the leader */
    public array $receivedEnableOutcomes = [];
    /** @var array<int, Closure(PeerRequestOutcome): void> Pending sender callbacks by exact session */
    private array $enableCallbacks = [];
    /** @var list<array{0: string, 1: ?string, 2?: string}> Preserved window and initiator frames */
    public array $calls = [];
    public AgentLocation $location;
    /** @var array<string, PeerNodeSession> Current peer sessions */
    private array $sessions = [];
    /** @var WeakMap<PeerNodeSession, FreezePicture> Topic facts of each exact owner */
    private readonly WeakMap $pictures;
    /** @var WeakMap<PeerNodeSession, FreezeCirclePosition> Addressed full photographs */
    private readonly WeakMap $circlePositions;
    private int $sessionNumber = 0;

    public function __construct(private readonly PeerServer $server)
    {
        $this->location = AgentLocation::onNode('node-b');
        $this->pictures = new WeakMap();
        $this->circlePositions = new WeakMap();
    }

    public function connect(string $nodeId, NodeRole $role): PeerNodeSession
    {
        $held = new PeerNodeSession($this->server, $nodeId, 'session-' . ++$this->sessionNumber, 'start', static function (): void {});
        new ReflectionProperty(PeerNodeSession::class, 'identity')->setValue($held, NodeIdentity::of($nodeId, $nodeId, $role, []));
        return $this->sessions[$nodeId] = $held;
    }

    public function disconnect(PeerNodeSession $held): void
    {
        if (($this->sessions[$held->nodeId] ?? null) === $held) {
            unset($this->sessions[$held->nodeId]);
        }
    }

    public function receive(PeerNodeSession $held, ?FreezeIntent $intent, ?FreezeApplied $applied = null): void
    {
        $this->pictures[$held] = new FreezePicture($intent, $applied);
    }

    public function followerNodeIds(): array
    {
        return array_keys($this->sessions);
    }

    /** @return iterable<PeerNodeSession> Exact fixture sessions at discovery */
    public function freezeObserverCandidates(): iterable
    {
        return $this->sessions;
    }

    public function freezeTerm(): ?int
    {
        return $this->leader === null ? null : $this->term;
    }

    public function freezeSession(string $nodeId): ?PeerNodeSession
    {
        return $this->sessions[$nodeId] ?? null;
    }

    public function workingFreezeSession(string $nodeId): ?PeerNodeSession
    {
        ++$this->workingSessionReads;
        return $this->hasWorkingWriter ? $this->freezeSession($nodeId) : null;
    }

    public function localFreezeNodeRole(): NodeRole
    {
        return $this->role;
    }

    public function freezePicture(PeerNodeSession $held): ?FreezePicture
    {
        ++$this->pictureReads;
        return ($this->sessions[$held->nodeId] ?? null) === $held ? ($this->pictures[$held] ?? null) : null;
    }

    public function publishFreezeIntent(?FreezeIntent $intent): void
    {
        $this->intent = $intent;
    }

    public function publishFreezeApplied(?FreezeApplied $applied): void
    {
        $this->applied = $applied;
    }

    public function hasPositionedFreezeIntent(PeerNodeSession $held, FreezeIntent $intent): bool
    {
        return $this->positioned && $this->intent === $intent && $this->freezeSession($held->nodeId) === $held;
    }

    public function freezeCirclePosition(PeerNodeSession $held, int $term, string $generation): ?FreezeCirclePosition
    {
        $position = $this->circlePositions[$held] ?? null;
        return $position?->term === $term && $position->generation === $generation ? $position : null;
    }

    public function freezeAuthorityId(): ?string
    {
        return $this->leader;
    }

    public function leaderNodeId(): ?string
    {
        return $this->leader;
    }

    public function locateAgent(string $agentType, ?int $agentIndex): AgentLocation
    {
        return $this->location;
    }

    public function sendEnable(
        PeerNodeSession $held, int $term, ProtectedModeEnableSignalData $data, Closure $onOutcome, ?int $deadlineAtMs = null,
    ): void {
        $this->calls[] = ['sendEnable', $held->nodeId];
        $this->sentEnables[] = $data;
        $this->enableCallbacks[spl_object_id($held)] = $onOutcome;
    }

    public function sendDisable(
        PeerNodeSession $held, int $term, ProtectedModeDisableSignalData $data, Closure $onOutcome, ?int $deadlineAtMs = null,
    ): void {
        $this->calls[] = ['sendDisable', $held->nodeId];
    }

    public function answerEnable(PeerNodeSession $held, PeerRequestOutcome $result): void
    {
        $key = spl_object_id($held);
        $callback = $this->enableCallbacks[$key] ?? null;
        unset($this->enableCallbacks[$key]);
        $callback?->__invoke($result);
    }

    public function sendVerify(PeerNodeSession $held, string $agentType, ?int $agentIndex, string $freezeId, Closure $isCurrent): void
    {
        if ($isCurrent()) {
            $this->calls[] = ['sendVerify', $held->nodeId];
        }
    }

    public function sendProgress(string $leaderNodeId, string $agentType, ?int $agentIndex): void
    {
        $this->calls[] = ['sendProgress', $leaderNodeId];
    }

    public function broadcastVerify(string $agentType, ?int $agentIndex, ?string $freezeId, Closure $isCurrent): void
    {
        if ($isCurrent()) {
            $this->calls[] = ['broadcastVerify', null];
        }
    }

    public function sendPass(string $leaderNodeId, string $agentType, ?int $agentIndex, string $passHash): void
    {
        $this->calls[] = ['sendPass', $leaderNodeId];
    }

    public function broadcastPass(string $agentType, ?int $agentIndex, string $passHash, Closure $isCurrent): void
    {
        $this->calls[] = ['broadcastPass', $passHash];
    }

    public function sendAdmit(string $leaderNodeId, string $passHash, string $sessionTokenHash): void
    {
        $this->calls[] = ['sendAdmit', $leaderNodeId];
    }

    public function broadcastAdmit(string $passHash, string $sessionTokenHash, Closure $isCurrent): void
    {
        $this->calls[] = ['broadcastAdmit', $passHash];
    }

    public function sendCircle(
        string $leaderNodeId, string $agentType, ?int $agentIndex, VerifierCircleSnapshot $snapshot, ?Closure $isCurrent = null,
    ): void {
        if ($isCurrent === null || $isCurrent()) {
            $this->calls[] = ['sendCircle', $leaderNodeId];
        }
    }

    public function broadcastCircle(
        string $agentType, ?int $agentIndex, VerifierCircleSnapshot $snapshot, Closure $isCurrent, ?Closure $afterFanOut = null,
    ): void {
        $this->calls[] = ['broadcastCircle', (string)$snapshot->namedCount];
        $afterFanOut?->__invoke();
    }

    public function sendCircleToSession(
        PeerNodeSession $held, ProtectedModeQuiesceData $freeze, VerifierCircleSnapshot $snapshot, Closure $isCurrent,
    ): void {
        if ($snapshot->freezeId !== null) {
            $position = $this->circlePositions[$held] = new FreezeCirclePosition($this->term, $snapshot->freezeId);
            $position->offer();
            $accepted = $isCurrent();
            $position->settle($accepted ? 1 : false);
            if ($accepted) {
                $this->calls[] = ['sendCircle', $held->nodeId];
            }
            return;
        }
        if ($isCurrent()) {
            $this->calls[] = ['sendDirectCircle', $held->nodeId, (string)$snapshot->namedCount];
            $this->onDirectCircle?->__invoke($held);
        }
    }

    public function sendRefreeze(string $leaderNodeId, string $agentType, ?int $agentIndex): void
    {
        $this->calls[] = ['sendRefreeze', $leaderNodeId];
    }

}

/**
 * Recording fake of the local-node port: captures the phase transitions the coordinator drives.
 */
final class FakeProtectedModeExecutor implements ProtectedModeExecutor
{
    public bool $applyRuntime = false;
    public bool $failEnterDeactivating = false;

    /** @var array<string> Ordered method names invoked */
    public array $calls = [];

    /** @var ?string Accept key passed to the most recent enterActivating call */
    public ?string $activatingAcceptKey = null;

    /** @var ?string Session token hash passed to the most recent enterActivating call */
    public ?string $activatingSessionTokenHash = null;

    /** @var ?string Accept key passed to the most recent direct window call */
    public ?string $windowAcceptKey = 'not-called';

    /** @var ?Closure(ProtectedModeQuiesceData, ?string): void Optional synchronous window write */
    public ?Closure $writeWindow = null;

    public ?Closure $onActivating = null;

    public ?Closure $onVerifying = null;

    public ?Closure $onFinishVerifying = null;

    /** @var bool Whether a case will deliver the local barrier's result explicitly */
    public bool $delayDatabase = false;

    /** @var list<Closure(ReHydrateVerdict): void> Local barrier continuations in request order */
    public array $databaseContinuations = [];

    public ?ProtectedModeQuiesceData $freeze = null;

    public function bootstrapFreezeId(string $freezeId): void
    {
        if (Hilos::$rt?->hilosProtectedModeRuntime?->freezeId !== null) {
            return;
        }
        $this->calls[] = 'bootstrapFreezeId';
        Hilos::$rt?->hilosProtectedModeRuntime?->actions->bootstrapFreezeId($freezeId);
    }

    /** @param ?LocalFreezeState $target Locally earned freeze state */
    public function importLocalFreeze(?LocalFreezeState $target): void
    {
        $this->calls[] = 'importLocalFreeze';
        Hilos::$rt?->hilosProtectedModeRuntime?->actions->importLocalFreeze($target);
    }

    /**
     * @param Closure(ReHydrateVerdict): void $onComplete Local round continuation
     */
    public function catchUpLocalDatabase(Closure $onComplete): void
    {
        $this->calls[] = 'catchUpLocalDatabase';
        $this->databaseContinuations[] = $onComplete;
        if (!$this->delayDatabase) {
            $onComplete(new ReHydrateVerdict(null, null, true, []));
        }
    }

    public function enterActivating(
        ProtectedModeQuiesceData $freeze,
        ?string $initiatorAcceptKey,
    ): void {
        $this->calls[] = 'enterActivating';
        $this->activatingAcceptKey = $initiatorAcceptKey;
        $this->activatingSessionTokenHash = $freeze->initiatorSessionTokenHash;
        $this->freeze = $freeze;
        if ($this->applyRuntime) {
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterActivating($freeze, $initiatorAcceptKey);
        }
        $this->onActivating?->__invoke();
    }

    /**
     * @param ProtectedModeQuiesceData $freeze Window descriptor to record
     * @param ?string $initiatorAcceptKey Initiating connection, or null on a follower
     */
    public function enterVerificationWindow(
        ProtectedModeQuiesceData $freeze,
        ?string $initiatorAcceptKey,
    ): void {
        $this->calls[] = 'enterVerificationWindow';
        $this->windowAcceptKey = $initiatorAcceptKey;
        $this->freeze = $freeze;
        $this->writeWindow?->__invoke($freeze, $initiatorAcceptKey);
    }

    public function enterActive(): void
    {
        $this->calls[] = 'enterActive';
        if ($this->applyRuntime) {
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterActive();
        }
    }

    public function enterDeactivating(): void
    {
        $this->calls[] = 'enterDeactivating';
        if ($this->failEnterDeactivating) {
            throw new RuntimeException('Deactivating write failed');
        }
        if ($this->applyRuntime) {
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterDeactivating();
        }
    }

    public function enterVerifying(): void
    {
        $this->calls[] = 'enterVerifying';
        if ($this->applyRuntime) {
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerifying();
        }
        $this->onVerifying?->__invoke();
    }

    /** Records a roster replay after the direct phase was imported. */
    public function resumeStoppedRoster(): void
    {
        $this->calls[] = 'resumeStoppedRoster';
    }

    public function finishVerifying(): void
    {
        $this->calls[] = 'finishVerifying';
        $this->onFinishVerifying?->__invoke();
    }

    public function announceVerifierCircle(string $freezeId): void
    {
        $this->calls[] = 'announceVerifierCircle';
    }

    public function announcePassIssued(): void
    {
        $this->calls[] = 'announcePassIssued';
    }

    public function admitVerifier(string $sessionTokenHash): void
    {
        $this->calls[] = 'admitVerifier';
        if ($this->applyRuntime) {
            Hilos::$rt->hilosProtectedModeRuntime->actions->admitSession($sessionTokenHash);
        }
    }

    public function enterInactive(?Closure $canLift = null, ?Closure $onApplied = null, ?Closure $onRejected = null): void
    {
        $this->calls[] = 'enterInactive';
        if ($this->applyRuntime) {
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterInactive($canLift, $onApplied);
        } elseif ($canLift === null || $canLift()) {
            $onApplied?->__invoke();
        }
    }

    public function finishLift(): void
    {
        $this->calls[] = 'finishLift';
    }

    public function notifyInitiatorReady(): void
    {
        $this->calls[] = 'notifyInitiatorReady';
    }
}

/**
 * Recording fake of the initiator relay port: captures ready and refusal notices.
 */
final class FakeClusterInitiatorRelay implements ProtectedModeInitiatorRelay
{
    /** @var list<array{agentType: string, agentIndex: ?string}> */
    public array $readyCalls = [];

    /** @var list<array{agentType: string, agentIndex: ?string, reason: string}> */
    public array $refusedCalls = [];

    public function deliverProtectedModeReady(string $agentType, ?string $agentIndex): void
    {
        $this->readyCalls[] = [
            'agentType' => $agentType,
            'agentIndex' => $agentIndex,
        ];
    }

    public function deliverProtectedModeRefused(string $agentType, ?string $agentIndex, string $reason): void
    {
        $this->refusedCalls[] = [
            'agentType' => $agentType,
            'agentIndex' => $agentIndex,
            'reason' => $reason,
        ];
    }
}
