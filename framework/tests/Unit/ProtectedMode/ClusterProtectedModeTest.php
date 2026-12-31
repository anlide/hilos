<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\ProtectedMode;

use Generator;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Runtime\RtPreparedDraft;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use ReflectionClass;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeWindowRequestDTO;
use Hilos\Socket\Worker\DTO\ProtectedModeWindowOutcomeDTO;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Backup\BackupScope;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\PeerPageAdmission;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Topic\FreezeChange;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeCircle;
use Hilos\Cluster\Peer\Topic\FreezeJsonWriter;
use Hilos\Cluster\Peer\Topic\FreezePeerInput;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezeIntentPosition;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\FreezeProgress;
use Hilos\Cluster\Peer\Topic\FreezeProgressSeen;
use Hilos\Cluster\Peer\Topic\FreezeScannedText;
use Hilos\Cluster\Peer\Topic\FreezeTarget;
use Hilos\Cluster\Peer\Topic\FreezeTopic;
use Hilos\Cluster\Peer\Topic\FreezeWindow;
use Hilos\Cluster\Peer\Topic\FreezeWindowAdmission;
use Hilos\Cluster\Peer\Topic\FreezeWindowInitiator;
use Hilos\Cluster\Peer\Topic\FreezeWindowInput;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use PHPUnit\Framework\Attributes\TestWith;
use WeakMap;
use Closure;
use Hilos\Tests\Unit\Cluster\Peer\PeerFreezeWireFixture;
use Hilos\Auth\Session\SessionCookieName;
use Hilos\Cluster\Peer\Topic\FreezeGeneration;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\SignalDispatcher;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\Page\DTO\PageAccessReassessConnectionsSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Mail\DTO\MailSendSignalData;
use Hilos\Mail\EmailMessage;
use Hilos\Mail\HilosMailer;
use Hilos\Mail\Template\ProtectedModeSlaveAlertMailTemplate;
use Hilos\Mail\Template\ProtectedModeStuckMailTemplate;
use WeakReference;
use Hilos\Database\DTO\ReHydrateVerdict;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\LeadershipTerm;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeReadyDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Hilos;
use Hilos\ProtectedMode\WorkerCirclePhoto;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\ProtectedMode\DaemonProtectedModeExecutor;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeProgressSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeStateSignalData;
use Hilos\ProtectedMode\FreezeWindowReduction;
use Hilos\ProtectedMode\FreezeWindowLocalHashes;
use Hilos\ProtectedMode\FreezeWindowNotification;
use Hilos\ProtectedMode\FreezeWindowSessionAuthority;
use Hilos\ProtectedMode\FreezeWindowProgressPath;
use Hilos\ProtectedMode\LocalFreezeState;
use Hilos\ProtectedMode\ProtectedModeAdmissionConstants;
use Hilos\ProtectedMode\ProtectedModeAgentFreezer;
use Hilos\ProtectedMode\ProtectedModeClientNotifier;
use Hilos\ProtectedMode\ProtectedModeExecutor;
use Hilos\ProtectedMode\ProtectedModeFreezeStore;
use Hilos\ProtectedMode\ProtectedModeInitiatorRelay;
use Hilos\ProtectedMode\ProtectedModeMesh;
use Hilos\ProtectedMode\ProtectedModeRefusalCopy;
use Hilos\ProtectedMode\ProtectedModeWatchdog;
use Hilos\ProtectedMode\ProtectedModeWorkerDispatch;
use Hilos\ProtectedMode\VerifierCircleSnapshot;
use Hilos\Runtime\Exception\Rt\StateCollectionNotFoundException;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Ordinary\RtOrdinaryQueue;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\State\Item\BackupRuntime;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DTO\ProtectedModeRequestOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessConnectionsMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeEnableDTO;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Tests\Unit\Cluster\Peer\ProtectedModePeerFixture;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestAgentManager;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestClient;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestManager;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestServer;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestWorkerServer;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMembership;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Tests\Unit\SessionViewConnection;
use Hilos\Tests\Unit\SessionViewStates;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeDisableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeEnableDTO;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeRefreezeSignalData;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\ProtectedMode\FreezeWindowWritePause;
use Hilos\ProtectedMode\FreezeReassessmentDecision;
use Hilos\ProtectedMode\FreezeWindowReassessment;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Daemon\PendingPageDelivery;
use Hilos\Core\Daemon\PendingPageEntry;
use Hilos\Core\Daemon\PendingPageIndex;
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\Worker\WorkerCircleInput;
use Hilos\Socket\Worker\WorkerCircleOutput;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\ProtectedMode\DTO\ProtectedModeVerifySignalData;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Hilos\Utils\LogLevel;
use ReflectionGenerator;
use ReflectionMethod;
use Socket;
use stdClass;
use Hilos\Tests\Unit\WebSocketClientTestProbe;

require_once __DIR__ . '/../Socket/WebSocket/DaemonManagerDeliveryTest.php';
require_once __DIR__ . '/../HilosConnectionsViewTest.php';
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

    private StateProtectedModeRuntime $freezeRow;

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
        $mode = $this->coordinator;
        $this->mesh->windowChanged = static fn () => $mode->onFreezeTopicChanged(windowChanged: true);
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

    private function receiveDisable(string $nodeId, string $agentType, ?int $agentIndex): void
    {
        $data = new ProtectedModeDisableSignalData($agentType, $agentIndex);
        $held = $this->mesh->freezeSession($nodeId);
        if ($held !== null) {
            $this->receivePeerDisable($held, $this->mesh->term, $data);
        } else {
            $this->coordinator->requestDisable($data);
        }
    }

    private function receivePeerDisable(PeerNodeSession $held, int $term, ProtectedModeDisableSignalData $data): ?PeerRequestOutcome
    {
        $result = null;
        $reply = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use (&$result): void {
            $result = $outcome;
        });
        $reply->handle(fn (PeerRequestReply $answer) => $this->coordinator->onPeerDisable($held, $term, $data, $answer));
        return $result;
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
        ?FreezeWindow $window = null,
    ): FreezeTarget {
        return new FreezeTarget(
            $phase,
            $direct ? StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW : StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
            $closed, ['node-b', self::SELF], $freeze,
            $window ?? ($phase === StateProtectedModeRuntime::PHASE_VERIFYING ? new FreezeWindow([], [], null) : null),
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
                reportFreshness: static function (bool $verdict) use (&$fresh): void {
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
            $this->receiveDisable(self::SELF, 'backup', 0);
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
            ));
            self::assertNull($view->freezeAttemptId);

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
            self::assertSame([
                'enterActivating', 'catchUpLocalDatabase', 'importLocalFreeze', 'enterVerifying', 'finishVerifying', 'notifyWindowSession',
            ], $this->executor->calls);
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
            $this->receiveDisable('node-b', 'backup', 0);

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
            $this->receiveDisable(self::SELF, 'backup', 0);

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
    public function testAFullVerifyingTargetWaitsForDatabaseAndRosterAndAppliesRightsInBothRoles(NodeRole $role): void
    {
        $this->withDaemonTruthSource(function () use ($role): void {
            $this->mesh->role = $role;
            $this->executor->delayDatabase = true;
            $window = new FreezeWindow(['pass'], ['admitted'], new FreezeCircle(2, ['circle']));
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
            self::assertSame([], $view->passHashes);
            self::assertSame([], $view->admittedSessionTokenHashes);
            self::assertSame(0, $view->circleNamedCount);
            self::assertSame([], $view->circleSessionTokenHashes);
            $this->coordinator->onRosterResumed();
            $this->step();
            self::assertSame($window->passHashes, $view->passHashes);
            self::assertSame($window->admittedSessionTokenHashes, $view->admittedSessionTokenHashes);
            self::assertSame($window->circle->namedCount, $view->circleNamedCount);
            self::assertSame($window->circle->sessionTokenHashes, $view->circleSessionTokenHashes);
            self::assertSame(1, array_count_values($this->executor->calls)['finishVerifying']);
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

    public function testTheNativeFullLeaderPersistsLongActivationAndClosureBeforeTheirEffects(): void
    {
        $directory = (string) tempnam(sys_get_temp_dir(), 'hilos-freeze-native');
        unlink($directory);
        mkdir($directory);
        $logFile = EnvConstants::DAEMON_LOG_FILE->name;
        $previousLogFile = getenv($logFile);
        putenv($logFile . '=' . $directory . '/daemon.log');
        $store = new ProtectedModeFreezeStore();
        $loop = new EventLoop();
        try {
            $this->withDaemonTruthSource(function () use ($store, $loop): void {
                $this->coordinator = new ClusterProtectedMode(self::SELF, $this->mesh, new DaemonProtectedModeExecutor($store));
                $this->mesh->location = AgentLocation::here();
                $this->promote();
                $this->coordinator->attachSlaveSyncEventLoop($loop);
                $shares = new FreezeDispatchBudget();
                $view = Hilos::$rt->hilosProtectedModeRuntime;
                $operation = str_repeat('restore from backup / ', intdiv(FreezeDispatchBudget::BYTES, 16));
                $freezer = $this->createMock(ProtectedModeAgentFreezer::class);
                $freezer->expects(self::once())->method('stopAgentsForProtectedMode')
                    ->willReturnCallback(static function () use ($view, $store, $operation): void {
                        self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $view->phase);
                        self::assertSame($view->phase, $store->load()?->phase);
                        self::assertSame($operation, $store->load()?->operation);
                    });
                Hilos::$cluster->registerProtectedModeAgentFreezer($freezer);
                $relay = $this->createMock(ProtectedModeInitiatorRelay::class);
                $relay->expects(self::once())->method('deliverProtectedModeReady')
                    ->willReturnCallback(static function () use ($view, $store, $operation): void {
                        self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $view->phase);
                        self::assertSame($view->phase, $store->load()?->phase);
                        self::assertSame($operation, $store->load()?->operation);
                    });
                Hilos::$cluster->registerProtectedModeInitiatorRelay($relay);

                $this->coordinator->onEnable(
                    self::SELF, new ProtectedModeEnableSignalData($operation, null, null, 'backup', 0, self::SELF),
                );
                self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $view->phase);
                for ($turn = 0; $turn < 4096 && $view->phase === StateProtectedModeRuntime::PHASE_INACTIVE; ++$turn) {
                    $loop->tick();
                    $this->coordinator->dispatchSlaveSyncReady(100.0, $shares->reduction($loop));
                }
                self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $view->phase);
                $this->coordinator->onRosterStopped();
                for ($turn = 0; $turn < 4096 && !$this->mesh->intent->target?->barrierClosed; ++$turn) {
                    $loop->tick();
                    $this->coordinator->dispatchSlaveSyncReady(101.0, $shares->reduction($loop));
                }
                self::assertTrue($this->mesh->intent->target?->barrierClosed);
                for ($turn = 0; $turn < 64; ++$turn) {
                    $loop->tick();
                    $this->coordinator->dispatchSlaveSyncReady(101.0, $shares->reduction($loop));
                }
                self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $this->mesh->applied->phase);
                self::assertSame($operation, $view->operation);
            });
        } finally {
            $this->coordinator->detachSlaveSyncEventLoop();
            $loop->close();
            $store->forget();
            rmdir($directory);
            putenv($previousLogFile === false ? $logFile : $logFile . '=' . $previousLogFile);
        }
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

                $this->receiveDisable(self::SELF, $data->initiatorAgentType, $data->initiatorAgentIndex);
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
                $notifier->method('queueProtectedModeWindowSession')->willReturnCallback(
                    static function (ProtectedModeStateSignalData $state, string $hash, Closure $isCurrent) use (&$announcements): void {
                        if ($isCurrent()) {
                            $announcements[] = $hash;
                        }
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
                $target = $target->withWindow(new FreezeWindow([], [], new FreezeCircle($snapshot->namedCount, $snapshot->sessionTokenHashes)),
                    null, []);
                $this->follow($target, (new FreezeIntent(1, $target, []))->withRelease($old->freezeId, $target));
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

                $target = $target->withWindow(new FreezeWindow([], [], new FreezeCircle($snapshot->namedCount, $snapshot->sessionTokenHashes)),
                    null, []);
                $this->follow($target, (new FreezeIntent(1, $target, []))->withRelease($old->freezeId, $target));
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
                $target = $target->withWindow(new FreezeWindow([], [], new FreezeCircle(0, [])), null, []);
                $this->follow($target, (new FreezeIntent(1, $target, []))->withRelease($old->freezeId, $target));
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
                $this->receiveInput($peer, new FreezeWindowInput($direct->freezeId, new FreezeWindowInitiator(
                    'backup', 0, false, false, [], new FreezeCircle(1, ['circle-member']), null,
                ), []));
                $this->step();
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
            self::assertSame($freeze->freezeId, $this->executor->readyFreezeId);
        });
    }

    #[TestWith([NodeRole::Master], 'master')]
    #[TestWith([NodeRole::Slave], 'slave')]
    public function testARepeatedDirectTargetKeepsTheLocalKeyAndCurrentAdmission(NodeRole $role): void
    {
        $this->withDaemonTruthSource(function () use ($role): void {
            $this->mesh->role = $role;
            $window = new FreezeWindow(['pass'], [], null);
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
            self::assertEquals([new FreezeWindowAdmission('pass', 'locally-admitted')], $this->mesh->windowInput?->admissions);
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

    public function testADeferredFullPhotographKeepsReadyBehindItsLocalWrite(): void
    {
        $this->withNativeWindowWork(function (EventLoop $loop): void {
            $freeze = $this->freeze()->withFreezeAttemptId('original-attempt');
            $target = $this->target($freeze, StateProtectedModeRuntime::PHASE_ACTIVE, closed: true);
            $held = $this->follow($target);
            $this->coordinator->onRosterStopped();
            $this->step();
            $request = new ProtectedModeEnableSignalData(
                'restore', null, null, $freeze->initiatorAgentType, $freeze->initiatorAgentIndex, self::SELF,
                freezeAttemptId: $freeze->freezeAttemptId,
            );
            $this->coordinator->requestEnable($request);
            $ready = new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerProtectedModeReadyDTO($freeze->freezeId));
            $photographed = $target->withWindow(new FreezeWindow([], [], new FreezeCircle(0, [])), null, []);
            $budget = new FreezeDispatchBudget();
            $this->withFullWindowRtFifo(function (Closure $release) use ($loop, $budget, $held, $ready, $photographed): void {
                $this->mesh->receive($held, new FreezeIntent($this->mesh->term, $photographed, []));
                $this->coordinator->onFreezeTopicChanged();
                $this->mesh->answerEnable($held, $ready);
                for ($turn = 0; $turn < 16; ++$turn) {
                    $loop->tick();
                    $this->coordinator->dispatchSlaveSyncReady(budget: $budget->reduction($loop));
                }
                self::assertFalse(Hilos::$rt->hilosProtectedModeRuntime->circlePhotographed);
                self::assertNotContains('notifyInitiatorReady', $this->executor->calls);
                $release();
                $this->drainNative($loop, budget: $budget);
            });
            self::assertTrue(Hilos::$rt->hilosProtectedModeRuntime->circlePhotographed);
            self::assertSame(0, Hilos::$rt->hilosProtectedModeRuntime->circleNamedCount);
            self::assertSame([], Hilos::$rt->hilosProtectedModeRuntime->circleSessionTokenHashes);
            self::assertSame(1, array_count_values($this->executor->calls)['notifyInitiatorReady']);

            $repeat = $request->withExpectedFreezeId($freeze->freezeId);
            $this->coordinator->requestEnable($repeat);
            $this->mesh->answerEnable($held, $ready);
            $this->drainNative($loop, budget: $budget);
            self::assertSame(2, array_count_values($this->executor->calls)['notifyInitiatorReady']);
            self::assertTrue(Hilos::$rt->hilosProtectedModeRuntime->circlePhotographed);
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
            $now = 100;
            $acceptedWhenAnswered = false;
            $this->mesh->onEnableOutcome = function (PeerRequestOutcome $outcome) use ($earlier, &$now, &$acceptedWhenAnswered): void {
                self::assertSame(DeliveryRefusalReason::FreezeCanceledByDisable, $outcome->reason);
                $acceptedWhenAnswered = $this->mesh->intent->allowsRelease($earlier);
                ++$now;
                $this->mesh->onEnableOutcome = null;
                $this->receiveDisable(self::SELF, 'index', null);
                $this->receiveEnable('node-b', $this->directWindowData(freezeAttemptId: 'later-attempt'));
            };

            $data = new ProtectedModeDisableSignalData('index', null, 'earlier-attempt', $earlier, 'attempt');
            $outcomes = [];
            $reply = new PeerRequestReply(
                static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                    $outcomes[] = $outcome->outcome;
                },
                deadlineAtMs: $now + 1,
                nowMs: static function () use (&$now): int {
                    return $now;
                },
            );
            $reply->handle(fn (PeerRequestReply $answer) => $this->coordinator->onPeerDisable($held, $this->mesh->term, $data, $answer));

            self::assertSame([DeliveryOutcome::Done], $outcomes);
            self::assertTrue($acceptedWhenAnswered);
            self::assertCount(1, $this->mesh->receivedEnableOutcomes);
            $later = $this->mesh->intent->target->descriptor;
            self::assertNotSame($earlier, $later->freezeId);
            self::assertSame('later-attempt', $later->freezeAttemptId);
            self::assertFalse($this->mesh->intent->allowsRelease($later->freezeId));
            self::assertSame($later->freezeId, Hilos::$rt->hilosProtectedModeRuntime->freezeId);

            $data = new ProtectedModeDisableSignalData('index', null, 'later-attempt', $later->freezeId, 'attempt');
            $outcome = $this->receivePeerDisable($held, $this->mesh->term, $data);
            self::assertSame(DeliveryOutcome::Done, $outcome->outcome);
            self::assertTrue($this->mesh->intent->allowsRelease($later->freezeId));
            self::assertCount(2, $this->mesh->receivedEnableOutcomes);
            self::assertSame(DeliveryRefusalReason::FreezeCanceledByDisable, $this->mesh->receivedEnableOutcomes[1]->reason);
        });
    }

    public function testExpiringAttemptReleaseLeavesTheFullEnableWaiting(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote(['node-b']);
            $held = $this->mesh->freezeSession('node-b');
            $this->receiveEnable('node-b', new ProtectedModeEnableSignalData(
                'restore', 'accept-9', null, 'backup', 0, 'node-b', freezeAttemptId: 'original-attempt',
            ));
            $before = $this->mesh->intent;
            $generation = $before->target->descriptor->freezeId;
            $data = new ProtectedModeDisableSignalData('backup', 0, 'original-attempt', $generation, 'attempt');
            $outcomes = [];
            $now = 100;
            $reply = new PeerRequestReply(
                static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                    $outcomes[] = $outcome->outcome;
                },
                deadlineAtMs: $now + 1,
                nowMs: static function () use (&$now): int {
                    return $now;
                },
            );
            $loop = new EventLoop();
            $this->coordinator->attachSlaveSyncEventLoop($loop);
            try {
                $reply->handle(fn (PeerRequestReply $answer) => $this->coordinator->onPeerDisable($held, $this->mesh->term, $data, $answer));
                self::assertSame([], $outcomes);
                self::assertSame([], $this->mesh->receivedEnableOutcomes);
                self::assertSame($before, $this->mesh->intent);
                ++$now;
                $loop->tick();
                $this->coordinator->dispatchSlaveSyncReady($now);
                self::assertSame([DeliveryOutcome::Expired], $outcomes);
                self::assertSame([], $this->mesh->receivedEnableOutcomes);
                self::assertSame($before, $this->mesh->intent);
            } finally {
                $this->coordinator->detachSlaveSyncEventLoop();
                $loop->close();
            }

            $this->coordinator->onRosterStopped();
            $this->report($held, $generation, StateProtectedModeRuntime::PHASE_ACTIVATING);
            self::assertSame(['node-b'], $this->mesh->ready);
            self::assertCount(1, $this->mesh->receivedEnableOutcomes);
            self::assertSame(DeliveryOutcome::Done, $this->mesh->receivedEnableOutcomes[0]->outcome);
        });
    }

    #[TestWith([false], 'the publisher completes after the deadline')]
    #[TestWith([true], 'the publisher throws after assigning the version')]
    public function testReleaseFanOutRunsAfterAcceptanceBeforeTheOldEnableAnswers(bool $interrupted): void
    {
        $this->withDaemonTruthSource(function () use ($interrupted): void {
            $this->promote(['node-b']);
            $held = $this->mesh->freezeSession('node-b');
            $this->receiveEnable('node-b', $this->directWindowData(freezeAttemptId: 'original-attempt'));
            $generation = $this->mesh->intent->target->descriptor->freezeId;
            $now = 100;
            $publication = null;
            $enableOutcomesAtPublication = null;
            $this->mesh->observeIntentPublication($held, function (FreezeIntent $intent) use (
                $interrupted, &$publication, &$enableOutcomesAtPublication, &$now,
            ): void {
                if ($intent->target !== null) {
                    return;
                }
                $publication = $intent;
                $enableOutcomesAtPublication = $this->mesh->receivedEnableOutcomes;
                ++$now;
                if ($interrupted) {
                    throw new PeerTransportException('The publication visit did not finish');
                }
            });
            $outcomes = [];
            $reply = new PeerRequestReply(
                static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                    $outcomes[] = $outcome->outcome;
                },
                deadlineAtMs: $now + 1,
                nowMs: static function () use (&$now): int {
                    return $now;
                },
            );
            $data = new ProtectedModeDisableSignalData('index', null, 'original-attempt', $generation, 'attempt');
            $reply->handle(fn (PeerRequestReply $answer) => $this->coordinator->onPeerDisable($held, $this->mesh->term, $data, $answer));

            self::assertTrue($publication?->allowsRelease($generation));
            self::assertSame([], $enableOutcomesAtPublication);
            self::assertSame([$interrupted ? DeliveryOutcome::Unknown : DeliveryOutcome::Done], $outcomes);
            self::assertCount(1, $this->mesh->receivedEnableOutcomes);
            self::assertSame(DeliveryRefusalReason::FreezeCanceledByDisable, $this->mesh->receivedEnableOutcomes[0]->reason);
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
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
            $outcome = $this->receivePeerDisable(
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

            $this->receiveDisable('node-c', 'backup', 1);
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
            $this->receiveDisable('node-c', 'backup', 0);
            self::assertTrue($this->mesh->intent->allowsRelease($freeze->freezeId));
        });
    }

    public function testLeaderStampsTheProgressOfItsCurrentFreezeLocally(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote();
            $this->mesh->location = AgentLocation::here();
            $this->coordinator->onEnable(self::SELF, $this->enableDataFrom(self::SELF));
            $this->coordinator->onRosterStopped();
            $this->step();
            $this->step();
            $target = $this->mesh->intent->target;
            self::assertNotNull($target->progressEpoch);
            $this->setWindowProgressTime(100);

            $this->coordinator->requestProgress(new ProtectedModeProgressSignalData('backup', 0,
                $target->descriptor->freezeId, $target->progressEpoch));
            $this->step();

            self::assertGreaterThan(100, Hilos::$rt->hilosProtectedModeRuntime->progressAt);
            self::assertEquals([new FreezeProgressSeen(self::SELF, $this->mesh->localStart(), 1)],
                $this->mesh->intent->target->progressSeen);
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
            $this->follow($target->withWindow(new FreezeWindow([], [], new FreezeCircle(0, [])), null, []));
            self::assertSame(1, array_count_values($this->executor->calls)['finishVerifying']);
            $this->follow($target->withWindow(new FreezeWindow([], [], new FreezeCircle(0, [])), null, []));
            self::assertSame(0, Hilos::$rt->hilosProtectedModeRuntime->circleNamedCount);
            self::assertSame(1, array_count_values($this->executor->calls)['finishVerifying']);
            self::assertNotContains('enterActivating', $this->executor->calls);
        });
    }

    #[TestWith([false], 'current generation')]
    #[TestWith([true], 'prior generation')]
    public function testFreezeWindowIpcAnswersOnceForTheExactLocalGenerationDuringACut(bool $old): void
    {
        Hilos::$cluster->registerProtectedMode($this->coordinator);
        $client = new ReflectionClass(WorkerClient::class)->newInstanceWithoutConstructor();
        $receive = new ReflectionMethod(WorkerClient::class, 'processMessage');
        $this->withDaemonTruthSource(function () use ($client, $receive, $old): void {
            $freeze = $this->freeze();
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $view->actions->enterVerificationWindow($freeze, null);
            $generation = $old ? $this->freeze('f1:earlier:1')->freezeId : $freeze->freezeId;
            $frame = WorkerProtectedModeWindowRequestDTO::forSignal(new ProtectedModePassSignalData('backup', 0, 'pass', $generation), 1);
            $receive->invoke($client, $frame->toJson());
            $receive->invoke($client, $frame->toJson());
        });

        $bytes = new ReflectionProperty(WorkerClient::class, 'writeBuffer')->getValue($client);
        $replies = array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", trim($bytes)));
        self::assertCount(1, $replies);
        self::assertInstanceOf(ProtectedModeWindowOutcomeDTO::class, $replies[0]);
        self::assertSame(1, $replies[0]->requestId);
        self::assertSame($old ? DeliveryOutcome::Refused : DeliveryOutcome::Done, $replies[0]->outcome);
        self::assertSame($old ? DeliveryRefusalReason::HandlerFailed : null, $replies[0]->refusal?->reason);
        self::assertSame($old ? null : ['pass'], $this->mesh->windowInput?->initiator?->passHashes);
        self::assertSame([], Hilos::$rt->hilosProtectedModeRuntime->passHashes);
    }

    public function testProgressHeldBehindWorkerRtKeepsItsEpochAcrossPlacementChanges(): void
    {
        Hilos::$cluster->registerProtectedMode($this->coordinator);
        $this->withDaemonTruthSource(function (): void {
            $this->mesh->location = AgentLocation::here();
            $this->promote();
            $this->coordinator->onEnable(self::SELF, $this->directWindowData(initiatorNodeId: self::SELF));
            $this->step();
            $this->step();
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $generation = $view->freezeId;
            $oldEpoch = $view->progressEpoch;
            self::assertNotNull($oldEpoch);
            $this->setWindowProgressTime(100);

            $client = new ReflectionClass(WorkerClient::class)->newInstanceWithoutConstructor();
            $client->setRtSyncStreamWake(static function (): void {});
            $receive = new ReflectionMethod(WorkerClient::class, 'processMessage');
            $stream = new WorkerRtSyncStreamDTO(RtSyncStreamFrame::skip(str_repeat('a', 32), 1));
            $receive->invoke($client, $stream->toJson());
            $old = WorkerProtectedModeWindowRequestDTO::forSignal(new ProtectedModeProgressSignalData('index', null, $generation, $oldEpoch), 1);
            $receive->invoke($client, $old->toJson());
            self::assertTrue($client->rtSyncStream()->isReading());
            self::assertNull($this->mesh->windowInput);

            $this->mesh->location = AgentLocation::unknown();
            $this->coordinator->onWindowInitiatorPlacementChanged('index');
            $this->step();
            self::assertNull($view->progressEpoch);
            $this->mesh->location = AgentLocation::here();
            $this->coordinator->onWindowInitiatorPlacementChanged('index');
            $this->step();
            $epoch = $view->progressEpoch;
            self::assertNotNull($epoch);
            self::assertNotSame($oldEpoch, $epoch);

            $client->rtSyncStream()->pump(new RtWorkBudget());
            new ReflectionMethod(WorkerClient::class, 'processReadBuffer')->invoke($client);
            $this->step();
            self::assertSame(100, $view->progressAt);
            self::assertSame(1, $this->mesh->intent->target->progressSeen[0]->seq);

            $next = WorkerProtectedModeWindowRequestDTO::forSignal(new ProtectedModeProgressSignalData('index', null, $generation, $epoch), 2);
            $receive->invoke($client, $next->toJson());
            $this->step();
            self::assertGreaterThan(100, $view->progressAt);
            self::assertSame(2, $this->mesh->intent->target->progressSeen[0]->seq);
            $this->setWindowProgressTime(200);
            $receive->invoke($client, $next->toJson());
            $this->step();
            self::assertSame(200, $view->progressAt);
            self::assertSame(2, $this->mesh->intent->target->progressSeen[0]->seq);
        });
    }

    public function testFreezeWindowRetainsContributionsWithoutALeaderAndRefusesAnEarlierRound(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze();
            $generation = $freeze->freezeId;
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterActivating($freeze, null);
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterActive();
            $verify = new ProtectedModeVerifySignalData('backup', 0, $generation);
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution($verify));
            $verified = $this->mesh->windowInput;
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution($verify));
            self::assertSame($verified, $this->mesh->windowInput);
            self::assertTrue($verified->initiator->verify);
            self::assertNull($verified->initiator->circle);

            $photo = new FreezeCircle(0, []);
            $circle = new WorkerCirclePhoto('backup', 0, $generation, $photo);
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWorkerCircle($circle, null, false));
            self::assertSame($photo, $this->mesh->windowInput->initiator->circle);
            self::assertTrue($this->mesh->windowInput->initiator->verify);
            $verifiedWithCircle = $this->mesh->windowInput;
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWorkerCircle($circle, $photo, true));
            self::assertSame($verifiedWithCircle, $this->mesh->windowInput);
            $progress = new ProtectedModeProgressSignalData('backup', 0, $generation, 'earlier-epoch');
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution($progress));
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                new ProtectedModeProgressSignalData('backup', 0, $generation, 'earlier-epoch'),
            ));
            self::assertEquals(new FreezeProgress(2, 'earlier-epoch'), $this->mesh->windowInput->initiator->progress);
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);

            $next = $this->freeze('f1:issuer:2');
            $this->coordinator->retireLocalWindowInput($generation);
            self::assertNotNull($this->mesh->windowInput);
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterActivating($next, null);
            $this->coordinator->retireLocalWindowInput($next->freezeId);
            self::assertNull($this->mesh->windowInput);
            self::assertSame(DeliveryOutcome::Refused, $this->coordinator->acceptWorkerCircle($circle, null, false));
            self::assertSame(DeliveryOutcome::Refused, $this->coordinator->acceptWindowContribution($progress));
            $nextProgress = new ProtectedModeProgressSignalData('backup', 0, $next->freezeId);
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution($nextProgress));
            self::assertEquals(new FreezeProgress(1, null), $this->mesh->windowInput->initiator->progress);
        });
    }

    public function testFreezeWindowRevisitsTwoIndependentAdmissionsWhenTheirPassesArrive(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote(['node-b', 'node-c', 'node-d']);
            $this->receiveEnable('node-b', $this->directWindowData());
            $generation = $this->mesh->intent->target->descriptor->freezeId;
            $initiator = $this->mesh->freezeSession('node-b');
            $browser = $this->mesh->freezeSession('node-c');
            $otherBrowser = $this->mesh->freezeSession('node-d');
            foreach ([$initiator, $browser, $otherBrowser] as $peer) {
                $this->report($peer, $generation, StateProtectedModeRuntime::PHASE_VERIFYING);
            }
            $firstAdmission = new FreezeWindowInput($generation, null, [new FreezeWindowAdmission('pass-one', 'session-one')]);
            $secondAdmission = new FreezeWindowInput($generation, null, [new FreezeWindowAdmission('pass-two', 'session-two')]);
            $this->receiveInput($browser, $firstAdmission);
            $this->receiveInput($otherBrowser, $secondAdmission);
            $this->step();
            self::assertEquals(new FreezeWindow([], [], null), $this->mesh->intent->target->window);
            self::assertSame([], Hilos::$rt->hilosProtectedModeRuntime->admittedSessionTokenHashes);

            $input = new FreezeWindowInput($generation, new FreezeWindowInitiator(
                'index', null, false, false, ['pass-two', 'pass-one'], new FreezeCircle(0, []), new FreezeProgress(1, 'earlier-epoch'),
            ), []);
            $this->receiveInput($initiator, $input);
            $this->step();
            $this->step();
            $accepted = $this->mesh->intent->target;
            self::assertEquals(
                new FreezeWindow(['pass-two', 'pass-one'], ['session-one', 'session-two'], new FreezeCircle(0, [])),
                $accepted->window,
            );
            self::assertEquals([new FreezeProgressSeen('node-b', $initiator->remoteStart, 1)], $accepted->progressSeen);
            self::assertSame(['session-one', 'session-two'], Hilos::$rt->hilosProtectedModeRuntime->admittedSessionTokenHashes);
            self::assertSame(DeliveryOutcome::Refused, $this->coordinator->acceptWindowContribution(
                new ProtectedModeRefreezeSignalData('index', null, $generation),
            ));

            $this->receiveInput($initiator, $input);
            $this->receiveInput($browser, $firstAdmission);
            $this->step();
            self::assertSame($accepted, $this->mesh->intent->target);
            $this->mesh->disconnect($initiator);
            $this->mesh->receive($browser, null);
            $this->mesh->location = AgentLocation::onNode('node-d');
            $this->coordinator->onWindowInitiatorPlacementChanged('index');
            $this->coordinator->onFreezeTopicChanged(revoked: true);
            $this->step();
            self::assertSame($accepted->window, $this->mesh->intent->target->window);
            self::assertSame($accepted->progressSeen, $this->mesh->intent->target->progressSeen);
            self::assertSame(1, array_count_values($this->executor->calls)['announcePassIssued']);
            self::assertSame(1, array_count_values($this->executor->calls)['finishVerifying']);
        });
    }

    public function testFreezeWindowReducesItsLocalInitiatorAndRetainsLocal101Admissions(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote();
            $this->mesh->location = AgentLocation::here();
            $this->coordinator->onEnable(self::SELF, $this->enableDataFrom(self::SELF));
            $this->coordinator->onRosterStopped();
            $this->step();
            $active = $this->mesh->intent;
            $generation = $active->target->descriptor->freezeId;
            self::assertNull($this->reduceFreezeWindow($active)->window);
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                new ProtectedModeCircleSignalData('backup', 0, 1, ['circle-session'], $generation),
            ));
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                new ProtectedModeVerifySignalData('backup', 0, $generation),
            ));
            $reduction = $this->reduceFreezeWindow($active);
            self::assertEquals(new FreezeCircle(1, ['circle-session']), $reduction->window->circle);
            self::assertTrue($reduction->verify);
            self::assertTrue($this->coordinator->hasCurrentWindowTransition($reduction));
            $this->mesh->location = AgentLocation::unknown();
            self::assertFalse($this->coordinator->hasCurrentWindowTransition($reduction));
            self::assertNull($this->reduceFreezeWindow($active)->window);
            $this->mesh->location = AgentLocation::here();

            $this->step();
            $this->coordinator->onRosterResumed();
            $this->step();
            $this->coordinator->requestPass(new ProtectedModePassSignalData('backup', 0, 'local-pass', $generation));
            $this->step();
            $this->step();
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->recordWindowAdmission($generation, 'local-pass', 'local-session'));
            $input = $this->coordinator->localWindowInputFor($generation);
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->recordWindowAdmission($generation, 'local-pass', 'local-session'));
            self::assertSame($input, $this->coordinator->localWindowInputFor($generation));
            self::assertCount(1, $input->admissions);
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                new ProtectedModePassSignalData('backup', 0, 'local-pass', $generation),
            ));
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                new ProtectedModeRefreezeSignalData('backup', 0, $generation),
            ));
            $verifying = $this->reduceFreezeWindow($this->mesh->intent);
            self::assertFalse($verifying->verify);
            self::assertTrue($verifying->refreeze);
            self::assertSame(['local-session'], $verifying->window->admittedSessionTokenHashes);
            self::assertSame(['local-session'], Hilos::$rt->hilosProtectedModeRuntime->admittedSessionTokenHashes);
            $this->coordinator->onFreezeAuthorityLost();
            self::assertFalse($this->coordinator->isCurrentWindowReduction($verifying));
        });
    }

    public function testFreezeWindowProgressSurvivesWriterReplacementWithoutRenewingTheWatchdog(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote(['node-b', 'node-c']);
            $source = $this->mesh->freezeSession('node-b');
            $other = $this->mesh->freezeSession('node-c');
            $this->installWindowWriter($source);
            $this->mesh->receive($source, null);
            $this->receiveEnable('node-b', $this->directWindowData());
            $this->step();
            $first = $this->mesh->intent;
            $epoch = $first->target->progressEpoch;
            $generation = $first->target->descriptor->freezeId;
            self::assertNotNull($epoch);
            self::assertNull(Hilos::$rt->hilosProtectedModeRuntime->progressEpoch);

            $this->installWindowWriter($other);
            $this->coordinator->onFreezeSessionReady($other);
            $this->step();
            self::assertSame($epoch, $this->mesh->intent->target->progressEpoch);
            $this->setWindowProgressTime(100);
            $this->receiveWindowProgress($source, $generation, 1, $epoch);
            $prepared = $this->reduceFreezeWindow($this->mesh->intent);
            self::assertTrue($this->coordinator->hasWorkingWindowProgressSource($prepared));

            // The new connection took over the same numbered session before its wake reached freeze work.
            $this->installWindowWriter($source);
            self::assertSame($source, $this->mesh->freezeSession('node-b'));
            self::assertFalse($this->coordinator->hasWorkingWindowProgressSource($prepared));
            $this->coordinator->applyWindowReduction($prepared);
            $replacement = $this->mesh->intent;
            self::assertEquals([new FreezeProgressSeen('node-b', $source->remoteStart, 1)], $replacement->target->progressSeen);
            self::assertNotSame($epoch, $replacement->target->progressEpoch);
            self::assertSame(100, Hilos::$rt->hilosProtectedModeRuntime->progressAt);

            $this->receiveWindowProgress($source, $generation, 2, $epoch);
            $this->coordinator->applyWindowReduction($this->reduceFreezeWindow($replacement));
            self::assertSame(100, Hilos::$rt->hilosProtectedModeRuntime->progressAt);
            self::assertSame(2, $this->mesh->intent->target->progressSeen[0]->seq);
            $this->receiveWindowProgress($source, $generation, 3, $replacement->target->progressEpoch);
            $fresh = $this->reduceFreezeWindow($this->mesh->intent);
            $this->coordinator->applyWindowReduction($fresh);
            self::assertGreaterThan(100, Hilos::$rt->hilosProtectedModeRuntime->progressAt);
            self::assertSame(3, $this->mesh->intent->target->progressSeen[0]->seq);
            $this->setWindowProgressTime(200);
            $this->coordinator->applyWindowReduction($fresh);
            $this->coordinator->applyWindowReduction($this->reduceFreezeWindow($this->mesh->intent));
            self::assertSame(200, Hilos::$rt->hilosProtectedModeRuntime->progressAt);
            $this->receiveWindowProgress($source, $this->freeze()->freezeId, 4, $replacement->target->progressEpoch);
            $this->coordinator->applyWindowReduction($this->reduceFreezeWindow($this->mesh->intent));
            self::assertSame(3, $this->mesh->intent->target->progressSeen[0]->seq);
            self::assertSame(200, Hilos::$rt->hilosProtectedModeRuntime->progressAt);

            $this->mesh->location = AgentLocation::here();
            $this->coordinator->onWindowInitiatorPlacementChanged('index');
            $this->step();
            $localEpoch = $this->mesh->intent->target->progressEpoch;
            self::assertNotSame($replacement->target->progressEpoch, $localEpoch);
            self::assertSame($localEpoch, Hilos::$rt->hilosProtectedModeRuntime->progressEpoch);
            $this->mesh->leader = null;
            $this->coordinator->onFreezeAuthorityLost();
            $this->step();
            self::assertNull(Hilos::$rt->hilosProtectedModeRuntime->progressEpoch);
        });
    }

    #[TestWith([NodeRole::Master])]
    #[TestWith([NodeRole::Slave])]
    public function testFreezeWindowAppliesAnEmptyPhotographAndKeepsTheAdmissionEarnedHere(NodeRole $role): void
    {
        $this->withDaemonTruthSource(function () use ($role): void {
            $this->mesh->role = $role;
            $freeze = $this->freeze();
            $target = $this->target($freeze, StateProtectedModeRuntime::PHASE_VERIFYING, direct: true, closed: true);
            $this->follow($target->withWindow(new FreezeWindow(['first-pass'], [], null), null, []));
            self::assertNotContains('finishVerifying', $this->executor->calls);
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->recordWindowAdmission($freeze->freezeId, 'first-pass', 'local-session'));
            $this->setWindowProgressTime(100);

            $pictured = new FreezeWindow(['first-pass'], ['remote-session'], new FreezeCircle(0, []));
            $this->follow($target->withWindow($pictured, null, []));
            $this->follow($target->withWindow($pictured, null, []));

            self::assertSame(['local-session', 'remote-session'], Hilos::$rt->hilosProtectedModeRuntime->admittedSessionTokenHashes);
            self::assertSame(100, Hilos::$rt->hilosProtectedModeRuntime->progressAt);
            self::assertSame(
                ['importLocalFreeze', 'announcePassIssued', 'notifyWindowSession', 'finishVerifying', 'notifyWindowSession', 'notifyWindowSession'],
                $this->executor->calls,
            );
        });
    }

    public function testFreezeWindowKeepsAcceptedEvidenceAcrossPromotionAndReassignsTheEpoch(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->mesh->location = AgentLocation::here();
            $leader = $this->mesh->connect('node-b', NodeRole::Master);
            $this->installWindowWriter($leader);
            $freeze = $this->freeze();
            $window = new FreezeWindow(['accepted-pass'], ['accepted-session'], new FreezeCircle(0, []));
            $seen = [new FreezeProgressSeen('node-c', 'earlier-start', 7)];
            $epoch = FreezeWindowProgressPath::recipientPrefix(self::SELF, $this->mesh->localStart(), NodeRole::Master, $leader->id) . 'old';
            $target = $this->target($freeze, StateProtectedModeRuntime::PHASE_VERIFYING, direct: true, closed: true)
                ->withWindow($window, $epoch, $seen);
            $this->follow($target);
            self::assertSame($epoch, Hilos::$rt->hilosProtectedModeRuntime->progressEpoch);
            $this->installWindowWriter($leader);
            $this->coordinator->onFreezeSessionReady($leader);
            $this->follow($target);
            self::assertNull(Hilos::$rt->hilosProtectedModeRuntime->progressEpoch);
            $elsewhere = FreezeWindowProgressPath::recipientPrefix('node-c', 'earlier-start', NodeRole::Master, 'other-session') . 'moved';
            $this->follow($target->withWindow($window, $elsewhere, $seen));
            self::assertNull(Hilos::$rt->hilosProtectedModeRuntime->progressEpoch);

            $this->mesh->leader = self::SELF;
            ++$this->mesh->term;
            $this->coordinator->onBecameLeader();
            $this->step();
            $this->step();
            $promoted = $this->mesh->intent->target;
            self::assertSame($window, $promoted->window);
            self::assertSame($seen, $promoted->progressSeen);
            self::assertNotSame($epoch, $promoted->progressEpoch);
            self::assertNotNull($promoted->progressEpoch);
            self::assertSame($promoted->progressEpoch, Hilos::$rt->hilosProtectedModeRuntime->progressEpoch);
            self::assertSame(1, array_count_values($this->executor->calls)['finishVerifying']);
        });
    }

    public function testFreezeWindowWaitsForDatabaseAndRosterBeforeApplyingOnTheLeader(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote();
            $this->mesh->location = AgentLocation::here();
            $this->coordinator->onEnable(self::SELF, $this->enableDataFrom(self::SELF));
            $this->coordinator->onRosterStopped();
            $this->step();
            $this->step();
            $active = $this->mesh->intent;
            $generation = $active->target->descriptor->freezeId;
            $this->executor->delayDatabase = true;
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                new ProtectedModeVerifySignalData('backup', 0, $generation),
            ));
            $this->coordinator->applyWindowReduction($this->reduceFreezeWindow($active));
            $this->step();
            self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $this->mesh->intent->target->phase);
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertCount(1, $this->executor->databaseContinuations);
            ($this->executor->databaseContinuations[0])(new ReHydrateVerdict(null, null, true, []));
            $this->step();
            self::assertContains('enterVerifying', $this->executor->calls);
            self::assertNotContains('finishVerifying', $this->executor->calls);
            self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                new ProtectedModePassSignalData('backup', 0, 'first-pass', $generation),
            ));
            $this->coordinator->applyWindowReduction($this->reduceFreezeWindow($this->mesh->intent));
            $this->step();
            self::assertSame([], Hilos::$rt->hilosProtectedModeRuntime->passHashes);
            $this->coordinator->onRosterResumed();
            $this->step();
            self::assertSame(['first-pass'], Hilos::$rt->hilosProtectedModeRuntime->passHashes);
            self::assertSame(1, array_count_values($this->executor->calls)['finishVerifying']);

            self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                new ProtectedModeRefreezeSignalData('backup', 0, $generation),
            ));
            $refreeze = $this->reduceFreezeWindow($this->mesh->intent);
            $this->coordinator->applyWindowReduction($refreeze);
            $next = $this->mesh->intent;
            self::assertNotSame($generation, $next->target->descriptor->freezeId);
            self::assertTrue($next->allowsRelease($generation));
            self::assertNull($next->target->window);
            $this->coordinator->applyWindowReduction($refreeze);
            self::assertSame($next, $this->mesh->intent);
        });
    }

    public function testFullWindowRetriesVerifyAndRefreezeWhenTheRuntimeFifoFills(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote();
            $this->mesh->location = AgentLocation::here();
            $this->coordinator->onEnable(self::SELF, $this->enableDataFrom(self::SELF));
            $this->coordinator->onRosterStopped();
            $this->step();
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $generation = $view->freezeId;
            $this->executor->delayDatabase = true;
            $resumes = 0;
            $this->executor->onVerifying = static function () use (&$resumes): void {
                ++$resumes;
            };
            $stops = 0;
            $this->executor->onActivating = static function () use (&$stops): void {
                ++$stops;
            };

            self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                new ProtectedModeVerifySignalData('backup', 0, $generation),
            ));
            $this->step();
            $this->withFullWindowRtFifo(function (Closure $release) use ($view, &$resumes): void {
                ($this->executor->databaseContinuations[0])(new ReHydrateVerdict(null, null, true, []));
                $this->step();
                self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $view->phase);
                self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $this->mesh->intent->target->phase);
                self::assertSame(0, $resumes);
                $release();
                $this->step();
                self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $view->phase);
                self::assertSame(1, $resumes);
            });
            self::assertCount(1, $this->executor->databaseContinuations);
            $this->coordinator->onRosterResumed();
            $this->step();

            $this->withFullWindowRtFifo(function (Closure $release) use ($view, $generation, &$stops): void {
                self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                    new ProtectedModeRefreezeSignalData('backup', 0, $generation),
                ));
                $this->step();
                self::assertSame($generation, $view->freezeId);
                self::assertSame($generation, $this->mesh->intent->target->descriptor->freezeId);
                self::assertSame(0, $stops);
                $release();
                $this->step();
                self::assertNotSame($generation, $view->freezeId);
                self::assertSame($view->freezeId, $this->mesh->intent->target->descriptor->freezeId);
                self::assertTrue($this->mesh->intent->allowsRelease($generation));
                $this->step();
                self::assertSame(1, $stops);
            });
        });
    }

    public function testLocalAdmissionRetriesOnTheNativeQueueAfterLeaderDisconnects(): void
    {
        $this->withNativeWindowWork(function (EventLoop $loop): void {
            $freeze = $this->freeze();
            $target = $this->target($freeze, StateProtectedModeRuntime::PHASE_VERIFYING, direct: true, closed: true,
                window: new FreezeWindow(['code'], [], new FreezeCircle(0, [])));
            $held = $this->follow($target);
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $this->withFullWindowRtFifo(function (Closure $release) use ($loop, $held, $view): void {
                self::assertSame(DeliveryOutcome::Done, $this->coordinator->recordWindowAdmission($view->freezeId, 'code', 'local'));
                self::assertFalse($view->admits('local'));
                $this->mesh->disconnect($held);
                $this->coordinator->onFreezeTopicChanged(revoked: true);
                self::assertSame(DeliveryOutcome::Done, $this->coordinator->recordWindowAdmission($view->freezeId, 'code', 'local'));
                self::assertCount(1, $this->mesh->windowInput->admissions);
                $loop->tick();
                $this->coordinator->dispatchSlaveSyncReady();
                $release();
                for ($step = 0; $step < 3; ++$step) {
                    $loop->tick();
                    $this->coordinator->dispatchSlaveSyncReady();
                }
                self::assertTrue($view->admits('local'));
                self::assertSame(['operator', 'local'], $this->executor->windowSessionNotices);
            });
        });
    }

    #[TestWith(['installed'])]
    #[TestWith(['window ended'])]
    #[TestWith(['socket closed'])]
    #[TestWith(['publish to current authority'])]
    #[TestWith(['authority ends while identity waits'])]
    public function testNativeVerifierWelcomeWaitsForItsLocalAdmission(string $transition): void
    {
        $this->withNativeWindowWork(function (EventLoop $loop) use ($transition): void {
            $freeze = $this->freeze();
            $code = 'verification code';
            $pass = hash(ProtectedModeAdmissionConstants::PASS_HASH_ALGO, $code);
            $target = $this->target($freeze, StateProtectedModeRuntime::PHASE_VERIFYING, direct: true, closed: true,
                window: new FreezeWindow([$pass], [], new FreezeCircle(0, [])));
            $held = $this->follow($target);
            Hilos::$cluster->registerProtectedMode($this->coordinator);
            $previousRouter = Hilos::$sr;
            Hilos::$sr = new SignalRouter();
            self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
            [$socket, $wire] = $sockets;
            self::assertTrue(socket_set_nonblock($socket));
            $client = new WebSocketClientTestProbe($socket);
            $manager = new DeliveryTestManager();
            $workers = new DeliveryTestWorkerServer();
            $manager->registerServer($workers);
            $workers->circleWork()->bind($loop);
            $client->setProtectedModeAdmissionRecorder($manager);
            $client->attachEventLoop($loop, static function () use ($client): void {
                $client->read();
                $client->write();
            });
            try {
                $this->withFullWindowRtFifo(function (Closure $release) use (
                    $transition, $loop, $held, $client, $wire, $code, $workers, $manager,
                ): void {
                    $token = 'fedcba9876543210fedcba9876543210';
                    $session = StateProtectedModeRuntime::hashSessionToken($token);
                    $query = ProtectedModeAdmissionConstants::HILOS_PASS_QUERY_PARAM . '=' . rawurlencode($code);
                    $cookie = SessionCookieName::resolve() . '=' . $token;
                    $upgrade = "GET /ws?{$query} HTTP/1.1\r\nHost: localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
                        . "Cookie: {$cookie}\r\nSec-WebSocket-Key: " . base64_encode('0123456789abcdef') . "\r\nSec-WebSocket-Version: 13\r\n\r\n";
                    self::assertSame(strlen($upgrade), socket_write($wire, $upgrade));
                    $shared = new ReflectionProperty(DaemonManager::class, 'freezeDispatchBudget')->getValue($manager);
                    $waits = new ReflectionProperty(WorkerCircleWork::class, 'windowWritesWaitingForRt');
                    $work = $workers->circleWork();
                    for ($turn = 0; $turn < 128 && $waits->getValue($work) === []; ++$turn) {
                        $loop->tick();
                        $this->coordinator->dispatchSlaveSyncReady(budget: $shared->reduction($loop));
                    }
                    self::assertCount(1, $waits->getValue($work));
                    self::assertFalse($work->hasWork());
                    self::assertFalse($client->handshakeDone());
                    self::assertFalse($this->freezeRow->admits($session));
                    self::assertSame('', $client->capturedAcceptKey);

                    if ($transition === 'socket closed') {
                        $client->markShouldClose();
                    }
                    $release();
                    $authorityEnds = $transition === 'authority ends while identity waits';
                    $publish = $transition === 'publish to current authority' || $authorityEnds;
                    if (!$publish) {
                        $this->mesh->disconnect($held);
                        $this->coordinator->onFreezeTopicChanged(revoked: true);
                    }
                    if ($transition === 'window ended') {
                        Hilos::$rt->hilosProtectedModeRuntime->actions->enterDeactivating();
                    }
                    for ($turn = 0; $turn < 24 && !$client->handshakeDone(); ++$turn) {
                        $loop->tick();
                        $this->coordinator->dispatchSlaveSyncReady(budget: $shared->reduction($loop));
                    }
                    if ($transition === 'socket closed') {
                        self::assertFalse($client->handshakeDone());
                        self::assertFalse($this->freezeRow->admits($session));
                        return;
                    }
                    self::assertTrue($client->handshakeDone());
                    self::assertSame($client->acceptKey, $client->capturedAcceptKey);
                    self::assertSame($session, $client->sessionTokenHash);
                    $admitted = $transition === 'installed' || $publish;
                    self::assertSame($admitted, $this->freezeRow->admits($session));
                    if ($publish) {
                        $current = $this->coordinator->localWindowAdmissionGuard($held, $session);
                        self::assertNotNull($current);
                        self::assertTrue($current());
                        self::assertNull($this->coordinator->localWindowAdmissionGuard($held,
                            StateProtectedModeRuntime::hashSessionToken('another session'),
                        ));
                        $this->assertVerifierSubscribeWaitsForIdentity($client, $manager, $authorityEnds ? function () use (
                            $held, $loop, $shared,
                        ): void {
                            $this->mesh->disconnect($held);
                            $this->coordinator->onFreezeTopicChanged(revoked: true);
                            $this->drainNative($loop, budget: $shared);
                        } : null);
                        if (!$authorityEnds) {
                            $this->mesh->disconnect($held);
                        }
                        self::assertFalse($current());
                    }

                    $read = [$wire];
                    $write = $except = [];
                    self::assertSame(1, socket_select($read, $write, $except, 0));
                    $outbound = socket_read($wire, 4096);
                    self::assertStringStartsWith('HTTP/1.1 101', $outbound);
                    [, $frame] = explode("\r\n\r\n", $outbound, 2);
                    $header = ord($frame[1]) === 126 ? 4 : 2;
                    $welcome = json_decode(substr($frame, $header), true, flags: JSON_THROW_ON_ERROR);
                    self::assertSame(SignalTypeConstants::HANDSHAKE, $welcome['type']);
                    self::assertSame(!$admitted, $welcome['data']['protectedMode']['active']);
                });
            } finally {
                $client->close();
                socket_close($wire);
                $workers->circleWork()->bind(null);
                Hilos::$sr = $previousRouter;
            }
        });
    }

    /**
     * @param WebSocketClientTestProbe $client Socket that completed its 101 with a valid code
     * @param DeliveryTestManager $manager Original socket master
     * @param ?Closure(): void $endAuthority Ends the original authority while the request is parked
     */
    private function assertVerifierSubscribeWaitsForIdentity(
        WebSocketClientTestProbe $client, DeliveryTestManager $manager, ?Closure $endAuthority,
    ): void {
        $server = new DeliveryTestServer();
        $server->attach($client);
        $manager->registerServer($server);
        $previousBrowser = Hilos::$browser;
        Hilos::$browser = new class extends BrowserContext {
            public ConnectionIdentity $identity;

            protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
            {
                return $this->identity;
            }
        };
        try {
            Hilos::$browser->identity = ConnectionIdentity::pending();
            $page = HilosPageConstants::HILOS_MAINTENANCE;
            $client->acceptJson(json_encode(['type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page], JSON_THROW_ON_ERROR));
            $subscribe = $client->pendingPageSubscribe();
            self::assertNotNull($subscribe?->deliveryId);
            do {
                $request = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($request);
            } while ($request->data !== $subscribe);
            $park = new ReflectionMethod(DaemonManager::class, 'parkUntilIdentified');
            self::assertTrue($park->invoke($manager, $request), 'The admitted socket can subscribe before its RT identity is visible.');
            self::assertNull(Hilos::$sr->pageSubscription($client->acceptKey));
            $dispatcher = SignalDispatcherFixture::owner($manager);
            $parked = $dispatcher->identitySignals()->firstParkedId();
            self::assertNotNull($parked);
            $probe = new ReflectionMethod(SignalDispatcher::class, 'probeIdentitySignals');
            iterator_to_array($probe->invoke($dispatcher));
            self::assertSame($parked, $dispatcher->identitySignals()->firstParkedId());
            if ($endAuthority === null) {
                Hilos::$browser->identity = ConnectionIdentity::resolved(7);
                iterator_to_array($probe->invoke($dispatcher));
            } else {
                $endAuthority();
            }
            self::assertNull($dispatcher->identitySignals()->firstParkedId());
            $entry = $dispatcher->identitySignals()->get($parked);
            self::assertNotNull($entry->releaseId);
            self::assertSame($endAuthority === null, ($entry->windowCurrent)());
            self::assertNull($entry->stopWindowWatch);

            // A later identity observation cannot release the same original browser request again.
            iterator_to_array($probe->invoke($dispatcher));
            self::assertSame([$entry->releaseId => $request], $dispatcher->signalDispatchState()->identities);
            $dispatch = SignalDispatcherFixture::direct($request);
            $dispatch->windowSubscribeCurrent = $entry->windowCurrent;
            $refuse = new ReflectionMethod(DaemonManager::class, 'refuseUnreadyWindowSubscribe');
            self::assertSame($endAuthority !== null, $refuse->invoke($manager, $dispatch, $request));
            if ($endAuthority !== null) {
                $error = Hilos::$sr->getNextQueuedSignal();
                self::assertSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $error?->signalName->getName());
                self::assertSame($subscribe->deliveryId, $error->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
                $completion = Hilos::$sr->getNextQueuedSignal();
                self::assertSame(SignalConstants::DELIVERY_COMPLETE, $completion?->signalName->getName());
                self::assertSame($subscribe->deliveryId, $completion->data->data->deliveryId);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
            }
        } finally {
            Hilos::$browser = $previousBrowser;
        }
    }

    public function testFirstClusterWelcomeReadsTheRestoredGenerationInPortions(): void
    {
        $shared = new FreezeDispatchBudget();
        $workers = new WorkerCircleWork($shared);
        $this->coordinator = new ClusterProtectedMode(self::SELF, $this->mesh, $this->executor, $workers);
        $this->withNativeWindowWork(function (EventLoop $loop) use ($shared, $workers): void {
            $workers->bind($loop);
            $generation = str_repeat('restored-generation/', 2000);
            $session = StateProtectedModeRuntime::hashSessionToken('operator-token');
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $view->actions->restoreFromDisk(StateProtectedModeRuntime::fromRow([
                StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_VERIFYING,
                StateProtectedModeRuntime::entryMode => StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
                StateProtectedModeRuntime::freezeId => $generation,
                StateProtectedModeRuntime::operation => 'restore',
                StateProtectedModeRuntime::initiatorAgentType => 'backup',
                StateProtectedModeRuntime::initiatorSessionTokenHash => $session,
                StateProtectedModeRuntime::passHashes => [],
                StateProtectedModeRuntime::admittedSessionTokenHashes => [],
                StateProtectedModeRuntime::circleSessionTokenHashes => [],
                StateProtectedModeRuntime::circleNamedCount => 0,
                StateProtectedModeRuntime::enteredFromBrowser => true,
            ]));
            $verdict = null;
            self::assertNotNull($this->coordinator->prepareWindowWelcome(
                $workers, 'reconnected-tab', $session, null, static fn (): bool => true,
                static function (Closure $answer) use (&$verdict): void {
                    $verdict = $answer;
                },
            ));

            $share = new RtWorkBudget(FreezeDispatchBudget::STEPS, PeerFreezePartDTO::MAX_PART_BYTES);
            $workers->advance($share);
            self::assertNull($verdict);
            self::assertTrue($workers->hasWork());
            $this->drainNative($loop, budget: $shared, turns: 128);
            self::assertInstanceOf(Closure::class, $verdict);
            self::assertFalse($verdict());
            self::assertSame($generation, $view->freezeId);
            self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $view->phase);
        });
    }

    #[TestWith([false], 'terminal decision from the leader')]
    #[TestWith([true], 'explicit disable during promotion')]
    public function testRestoredGenerationStaysInstalledUntilItsReleaseHasBeenProved(bool $promote): void
    {
        $this->withNativeWindowWork(function (EventLoop $loop) use ($promote): void {
            $generation = str_repeat('restored-generation/', 2000);
            $operation = str_repeat('scheduled-maintenance/', 1600);
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $view->actions->restoreFromDisk(StateProtectedModeRuntime::fromRow([
                StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_VERIFYING,
                StateProtectedModeRuntime::entryMode => StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
                StateProtectedModeRuntime::freezeId => $generation,
                StateProtectedModeRuntime::operation => $operation,
                StateProtectedModeRuntime::initiatorAgentType => 'index',
                StateProtectedModeRuntime::passHashes => [],
                StateProtectedModeRuntime::admittedSessionTokenHashes => [],
                StateProtectedModeRuntime::circleSessionTokenHashes => [],
                StateProtectedModeRuntime::circleNamedCount => 0,
                StateProtectedModeRuntime::enteredFromBrowser => false,
            ]));
            if ($promote) {
                $this->mesh->leader = self::SELF;
                $this->coordinator->onBecameLeader();
                $this->receiveDisable(self::SELF, 'index', null);
            } else {
                $held = $this->mesh->connect('node-b', NodeRole::Master);
                $this->mesh->leader = $held->nodeId;
                $intent = new FreezeIntent($this->mesh->term, null, [])->withRelease($generation, null);
                $this->mesh->receive($held, $intent);
                $this->coordinator->onFreezeIntentAccepted($held, $intent);
                $this->coordinator->onFreezeTopicChanged();
            }

            $small = new RtWorkBudget(FreezeDispatchBudget::STEPS, PeerFreezePartDTO::MAX_PART_BYTES);
            $loop->tick();
            $this->coordinator->dispatchSlaveSyncReady(100, $small);
            self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $view->phase);
            self::assertSame($generation, $view->freezeId);
            self::assertSame([], $this->mesh->ready);

            $this->drainNative($loop, 100, new FreezeDispatchBudget(), turns: 160);
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $view->phase);
            self::assertNull($view->freezeId);
            self::assertEquals(new FreezeApplied($generation, StateProtectedModeRuntime::PHASE_INACTIVE, false), $this->mesh->applied);
            self::assertSame(1, array_count_values($this->executor->calls)['enterInactive']);
        });
    }

    #[TestWith([true], 'direct barrier')]
    #[TestWith([false], 'full verifying catch-up')]
    public function testASeparateLongPeerFactSettlesOnlyAfterItsPaidComparison(bool $direct): void
    {
        $this->withNativeWindowWork(function (EventLoop $loop) use ($direct): void {
            $freeze = $this->freeze(str_repeat('peer-generation/', 2400), 'index', null);
            $phase = StateProtectedModeRuntime::PHASE_VERIFYING;
            $target = $this->target($freeze, $phase, direct: $direct, closed: !$direct);
            $earlier = $this->follow($target);
            if (!$direct) {
                $this->coordinator->onRosterStopped();
                $this->step();
                $this->coordinator->onRosterResumed();
                $this->step();
            }
            $this->mesh->disconnect($earlier);
            $this->coordinator->onFreezeAuthorityLost();
            ++$this->mesh->term;
            $this->promote(['node-c']);
            $peer = $this->mesh->connect('node-b', NodeRole::Master);
            $this->coordinator->onFreezeSessionReady($peer);
            $shared = new FreezeDispatchBudget();
            $this->drainNative($loop, 100, $shared);
            self::assertArrayHasKey($freeze->freezeId, $this->catchUpRequests($this->coordinator)[$peer->nodeId]);

            $received = substr(' ' . $freeze->freezeId, 1);
            $fact = new FreezeApplied(new FreezeScannedText($received, true), $phase, $direct);
            $this->mesh->receive($peer, null, $fact);
            $this->coordinator->onFreezeAppliedAccepted($peer, $fact);
            $this->coordinator->onFreezeTopicChanged();
            $small = new RtWorkBudget(FreezeDispatchBudget::STEPS, PeerFreezePartDTO::MAX_PART_BYTES);
            $loop->tick();
            $this->coordinator->dispatchSlaveSyncReady(100, $small);
            self::assertSame(!$direct, $this->mesh->intent->target->barrierClosed);
            self::assertArrayHasKey($received, $this->catchUpRequests($this->coordinator)[$peer->nodeId]);
            self::assertLessThanOrEqual(PeerFreezePartDTO::MAX_PART_BYTES, $small->usedBytes());

            $this->drainNative($loop, 100, $shared, turns: 128);
            self::assertTrue($this->mesh->intent->target->barrierClosed);
            self::assertArrayNotHasKey($received, $this->catchUpRequests($this->coordinator)[$peer->nodeId] ?? []);
        });
    }

    #[TestWith([NodeRole::Master])]
    #[TestWith([NodeRole::Slave])]
    public function testClosedFullFollowerInstallsThePhotographBeforeVerification(NodeRole $role): void
    {
        $this->withDaemonTruthSource(function () use ($role): void {
            $this->mesh->role = $role;
            $freeze = $this->freeze();
            $this->follow($this->target($freeze, StateProtectedModeRuntime::PHASE_ACTIVATING));
            $this->coordinator->onRosterStopped();
            $active = $this->target($freeze, StateProtectedModeRuntime::PHASE_ACTIVE, closed: true);
            $this->follow($active);
            $window = new FreezeWindow([], [], new FreezeCircle(1, ['named']));
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $this->withFullWindowRtFifo(function (Closure $release) use ($active, $window, $view): void {
                $this->follow($active->withWindow($window, null, []));
                self::assertSame(0, $view->circleNamedCount);
                $release();
                $this->step();
                self::assertSame(1, $view->circleNamedCount);
                self::assertFalse($view->admitsCircle('named'));
                self::assertSame([], $this->executor->windowSessionNotices);
            });
            self::assertSame(['named'], $view->circleSessionTokenHashes);
            $verifying = $this->target($freeze, StateProtectedModeRuntime::PHASE_VERIFYING, closed: true, window: $window);
            $this->withFullWindowRtFifo(function (Closure $release) use ($verifying, $view): void {
                $this->follow($verifying);
                self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $view->phase);
                self::assertSame(['named'], $view->circleSessionTokenHashes);
                $release();
                $this->step();
                self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $view->phase);
                self::assertSame(1, $view->circleNamedCount);
                self::assertSame([], $view->circleSessionTokenHashes);
                self::assertFalse($view->admitsCircle('named'));
                self::assertSame([], $this->executor->windowSessionNotices);
            });
            $this->withFullWindowRtFifo(function (Closure $release) use ($view): void {
                $this->coordinator->onRosterResumed();
                $this->step();
                self::assertSame(1, $view->circleNamedCount);
                self::assertFalse($view->admitsCircle('named'));
                self::assertSame([], $this->executor->windowSessionNotices);
                $release();
                $this->step();
            });
            self::assertTrue($view->admitsCircle('named'));
            self::assertSame(['named'], $view->circleSessionTokenHashes);
            self::assertSame(['operator', 'named'], $this->executor->windowSessionNotices);
        });
    }

    public function testClosedFullLeaderInstallsThePhotographBeforeVerification(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote();
            $this->mesh->location = AgentLocation::here();
            $this->coordinator->onEnable(self::SELF, $this->enableDataFrom(self::SELF));
            $this->coordinator->onRosterStopped();
            $this->step();
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $this->withFullWindowRtFifo(function (Closure $release) use ($view): void {
                self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                    new ProtectedModeCircleSignalData('backup', 0, 1, ['named'], $view->freezeId),
                ));
                $this->step();
                self::assertEquals(new FreezeCircle(1, ['named']), $this->mesh->intent->target->window->circle);
                self::assertSame(0, $view->circleNamedCount);
                $release();
                $this->step();
                self::assertSame(1, $view->circleNamedCount);
                self::assertFalse($view->admitsCircle('named'));
                self::assertSame([], $this->executor->windowSessionNotices);
            });
        });
    }

    public function testLocalRepeatWaitsForTheAcceptedPhotographOnItsOriginatingIpc(): void
    {
        $this->withNativeWindowWork(function (EventLoop $loop): void {
            $this->promote();
            $this->mesh->location = AgentLocation::here();
            $enable = $this->enableDataFrom(self::SELF);
            $budget = new FreezeDispatchBudget();
            $this->coordinator->onEnable(self::SELF, $enable);
            $this->drainNative($loop, budget: $budget);
            $this->coordinator->onRosterStopped();
            $this->drainNative($loop, budget: $budget);
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $members = array_map(static fn (int $number): string => hash('sha256', "named-{$number}"), range(1, 40));

            self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
            [$socket, $wire] = $sockets;
            self::assertTrue(socket_set_nonblock($socket));
            self::assertTrue(socket_set_nonblock($wire));
            $worker = new WorkerClient($socket, new DeliveryTestAgentManager(), new DeliveryTestWorkerServer());
            Hilos::$cluster->registerProtectedMode($this->coordinator);
            $previousRouter = Hilos::$sr;
            $router = Hilos::$sr = new SignalRouter();
            try {
                $this->withFullWindowRtFifo(function (Closure $release) use (
                    $loop, $budget, $view, $members, $enable, $worker, $wire, $router,
                ): void {
                    self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                        new ProtectedModeCircleSignalData('backup', 0, count($members), $members, $view->freezeId),
                    ));
                    $this->step();
                    self::assertNotNull($this->mesh->intent->target->window?->circle);
                    self::assertSame($members, $this->mesh->intent->target->window->circle->sessionTokenHashes);
                    self::assertFalse($view->circlePhotographed);

                    $request = new WorkerProtectedModeEnableDTO(
                        $enable->withExpectedFreezeId($view->freezeId),
                        1,
                        TimeHelper::nowMs() + TimeConstants::MS_PER_SECOND,
                    );
                    $line = $request->toJson() . "\n";
                    self::assertSame(strlen($line), socket_write($wire, $line));
                    $worker->read();
                    for ($turn = 0; $turn < 16; ++$turn) {
                        $loop->tick();
                        $this->coordinator->dispatchSlaveSyncReady(budget: $budget->reduction($loop));
                    }
                    while (($entry = $router->getNextQueuedSignal()) !== null) {
                        self::assertNotInstanceOf(ProtectedModeWorkerDispatch::class, $entry);
                    }
                    self::assertFalse($worker->hasPendingWrite());
                    $release();
                    $this->drainNative($loop, budget: $budget, turns: 128);
                });

                $worker->setRtSyncStreamWake(static function (): void {});
                $stream = $worker->rtSyncStream();
                $photos = [];
                while (($entry = $router->getNextQueuedSignal()) !== null) {
                    if ($entry->data instanceof RtSyncUpdatedSignalData
                        && isset($entry->data->row[StateProtectedModeRuntime::circlePhotographed])) {
                        $photos[] = $entry->data->row;
                        $stream->send($entry->data);
                    } elseif ($entry instanceof ProtectedModeWorkerDispatch) {
                        self::assertCount(1, $photos);
                        $entry->send();
                    }
                }
                self::assertCount(1, $photos);
                self::assertTrue($photos[0][StateProtectedModeRuntime::circlePhotographed]);
                self::assertSame($members, $photos[0][StateProtectedModeRuntime::circleSessionTokenHashes]);
                while ($stream->pump(new RtWorkBudget())) {
                }
                $wireText = '';
                for ($turn = 0; $turn < 16 && $worker->hasPendingWrite(); ++$turn) {
                    $worker->write();
                    $chunk = socket_read($wire, 65536);
                    self::assertIsString($chunk);
                    $wireText .= $chunk;
                }
                self::assertFalse($worker->hasPendingWrite());
                $frames = array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", trim($wireText)));
                $outcome = array_pop($frames);
                self::assertInstanceOf(ProtectedModeRequestOutcomeDTO::class, $outcome);
                self::assertSame(1, $outcome->requestId);
                self::assertSame(DeliveryOutcome::Done, $outcome->result->outcome);
                self::assertSame($view->freezeId, $outcome->result->freezeId);
                self::assertNotEmpty($frames);
                foreach ($frames as $part) {
                    self::assertInstanceOf(WorkerRtSyncStreamDTO::class, $part);
                }
                self::assertTrue($part->frame->final);
            } finally {
                $worker->close();
                socket_close($wire);
                Hilos::$sr = $previousRouter;
            }
        });
    }

    public function testFirstPassNoticeUsesTheAcceptedRightsAndA101CanFinishTheCircleNotice(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze();
            $members = array_map(static fn (int $number): string => 'named-' . $number, range(1, 80));
            $lastMember = $members[array_key_last($members)];
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $this->executor->onAnnouncePass = static function () use ($view, $lastMember): void {
                self::assertTrue($view->admitsCircle($lastMember));
                self::assertTrue($view->admits('remote'));
            };
            $window = new FreezeWindow(['code'], ['remote'], new FreezeCircle(count($members), $members));
            $this->follow($this->target($freeze, StateProtectedModeRuntime::PHASE_VERIFYING, true, true, $window));
            self::assertNotContains($lastMember, $this->executor->windowSessionNotices);

            self::assertSame(DeliveryOutcome::Done, $this->coordinator->recordWindowAdmission($freeze->freezeId, 'code', $lastMember));
            self::assertContains($lastMember, $this->executor->windowSessionNotices);
            $this->step();
            self::assertSame(1, array_count_values($this->executor->windowSessionNotices)[$lastMember]);
            self::assertCount(count($members) + 2, $this->executor->windowSessionNotices);
            self::assertSame(1, array_count_values($this->executor->calls)['announcePassIssued']);
        });
    }

    public function testProgressTargetsDoNotDelayARemoteRightBehindLocalAdmissions(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze();
            $phase = StateProtectedModeRuntime::PHASE_VERIFYING;
            $circle = new FreezeCircle(0, []);
            $this->follow($this->target($freeze, $phase, true, true, new FreezeWindow(['code'], [], $circle)));
            foreach (range(1, 80) as $number) {
                self::assertSame(DeliveryOutcome::Done, $this->coordinator->recordWindowAdmission($freeze->freezeId, 'code', "local-{$number}"));
            }
            $target = $this->target($freeze, $phase, true, true, new FreezeWindow(['code'], ['remote'], $circle));
            foreach (range(1, 4) as $seq) {
                $this->follow($target->withWindow($target->window, null, [new FreezeProgressSeen('node-b', 'start', $seq)]));
            }
            self::assertTrue(Hilos::$rt->hilosProtectedModeRuntime->admits('remote'));
            self::assertSame(1, array_count_values($this->executor->windowSessionNotices)['remote']);
        });
    }

    public function testAnAcceptedAdmissionOwesTheSessionANoticeAcrossLeaderHandover(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $phase = StateProtectedModeRuntime::PHASE_VERIFYING;
            $window = new FreezeWindow(['code'], [], new FreezeCircle(0, []));
            $target = $this->target($this->freeze(), $phase, true, true, $window);
            $held = $this->follow($target);
            $queued = [];
            $effects = [];
            $this->executor->onWindowNotice = static function (FreezeWindowNotification $notice) use (&$queued, &$effects): void {
                $queued[$notice->sessionTokenHash] = static function () use ($notice, &$effects): void {
                    if (($notice->isCurrent)()) {
                        $effects[] = 'state:' . $notice->sessionTokenHash;
                        $effects[] = 'reassess:' . $notice->sessionTokenHash;
                    }
                };
            };
            $sessions = array_map(static fn (int $number): string => "remote-{$number}", range(1, 80));
            $this->mesh->receive($held, new FreezeIntent($this->mesh->term, $target->withWindow(
                new FreezeWindow($window->passHashes, $sessions, $window->circle), null, [],
            ), []));
            $this->coordinator->onFreezeTopicChanged();
            $this->coordinator->tickSlaveSync(100);
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            self::assertTrue($view->admits($sessions[0]));
            self::assertFalse($view->admits($sessions[array_key_last($sessions)]));
            self::assertArrayHasKey($sessions[0], $queued);

            $this->mesh->disconnect($held);
            $this->mesh->leader = 'node-c';
            ++$this->mesh->term;
            $successor = $this->mesh->connect('node-c', NodeRole::Master);
            $this->mesh->receive($successor, new FreezeIntent($this->mesh->term, $target, []));
            $this->coordinator->onFreezeTopicChanged(revoked: true);
            $obsolete = $queued;
            $queued = [];
            $this->step();
            foreach ($obsolete as $notice) {
                $notice();
            }
            self::assertSame([], $effects);
            self::assertTrue($view->admits($sessions[0]));
            $this->step();
            self::assertArrayHasKey($sessions[0], $queued);
            $queued[$sessions[0]]();
            self::assertSame(['state:remote-1', 'reassess:remote-1'], $effects);
            unset($queued[$sessions[0]]);
            $this->coordinator->onFreezeTopicChanged();
            $this->step();
            self::assertArrayNotHasKey($sessions[0], $queued);
        });
    }

    #[TestWith(['same window'])]
    #[TestWith(['refreeze'])]
    #[TestWith(['successor'])]
    public function testWindowPairsAtThePhysicalBrowserAndWorkerQueues(string $transition): void
    {
        $this->withWindowDelivery(function (ClusterWindowDelivery $delivery) use ($transition): void {
            $freeze = $this->freeze()->withInitiatorSessionTokenHash(null);
            $phase = StateProtectedModeRuntime::PHASE_VERIFYING;
            $window = new FreezeWindow(['code'], [], new FreezeCircle(0, []));
            $target = $this->target($freeze, $phase, closed: true, window: $window);
            $held = $this->follow($target);
            $this->coordinator->onRosterStopped();
            $this->step();
            $this->coordinator->onRosterResumed();
            $this->step();

            $tabs = [];
            foreach (range(1, 40) as $number) {
                $tabs[] = $delivery->connect('verifier');
            }
            $admission = $target->withWindow(new FreezeWindow(['code'], ['verifier'], $window->circle), null, []);
            $this->follow($admission);
            self::assertTrue(Hilos::$rt->hilosProtectedModeRuntime->admits('verifier'));
            self::assertSame([], $tabs[0]->prepared);
            $late = $delivery->connect('verifier');

            // Let the master move the source obligation into the local signal FIFO and
            // complete some tabs. Advance that same FIFO cursor to just after another frame.
            $delivery->dispatch();
            $first = $tabs[0]->acceptKey;
            self::assertContains($first, $delivery->reassessed);
            self::assertSame([], $tabs[array_key_last($tabs)]->prepared);
            $between = $delivery->pauseAfterNextFrame($tabs);

            if ($transition === 'refreeze') {
                $next = $freeze->withFreezeId('f1:issuer:2');
                $this->follow($this->target($next));
                self::assertSame($next->freezeId, Hilos::$rt->hilosProtectedModeRuntime->freezeId);
            } elseif ($transition === 'successor') {
                $this->mesh->disconnect($held);
                $this->mesh->leader = 'node-c';
                $successor = $this->mesh->connect('node-c', NodeRole::Master);
                ++$this->mesh->term;
                $this->mesh->receive($successor, new FreezeIntent($this->mesh->term, $target, []));
                $this->coordinator->onFreezeTopicChanged(revoked: true);
                $this->step();
                $delivery->dispatch();
                self::assertNotContains($between->acceptKey, $delivery->reassessed);
                $this->step();
            }
            for ($step = 0; $step < 12; ++$step) {
                $delivery->dispatch();
            }

            $expected = $transition === 'refreeze' ? array_slice($tabs, 0, array_search($between, $tabs, true) + 1) : $tabs;
            self::assertSame(
                array_map(static fn (DeliveryTestClient $tab): string => $tab->acceptKey,
                    $transition === 'refreeze' ? array_slice($expected, 0, -1) : $expected),
                $delivery->reassessed,
            );
            foreach ($tabs as $tab) {
                self::assertCount(in_array($tab, $expected, true) ? 1 : 0, $tab->prepared);
            }
            self::assertSame([], $late->prepared);
        });
    }

    public function testLocal101CompletesAQueuedRemoteWindowPairAfterTheLeaderDisconnects(): void
    {
        $this->withWindowDelivery(function (ClusterWindowDelivery $delivery): void {
            $freeze = $this->freeze()->withInitiatorSessionTokenHash(null);
            $phase = StateProtectedModeRuntime::PHASE_VERIFYING;
            $circle = new FreezeCircle(0, []);
            $oldTab = $delivery->connect('verifier');
            $held = $this->follow($this->target($freeze, $phase, true, true, new FreezeWindow(['code'], [], $circle)));
            $this->follow($this->target($freeze, $phase, true, true, new FreezeWindow(['code'], ['verifier'], $circle)));
            self::assertTrue(Hilos::$rt->hilosProtectedModeRuntime->admits('verifier'));
            self::assertSame([], $oldTab->prepared);

            $delivery->manager->admitProtectedModeSession('code', 'verifier', $freeze->freezeId);
            $welcome = $delivery->connect('verifier');
            $this->mesh->disconnect($held);
            $this->coordinator->onFreezeTopicChanged(revoked: true);
            $this->step();
            $delivery->dispatch();
            $delivery->manager->admitProtectedModeSession('code', 'verifier', $freeze->freezeId);
            $this->step();
            $delivery->dispatch();

            self::assertTrue(Hilos::$rt->hilosProtectedModeRuntime->admits('verifier'));
            self::assertEquals([new FreezeWindowAdmission('code', 'verifier')], $this->mesh->windowInput?->admissions);
            self::assertCount(2, $oldTab->prepared);
            self::assertTrue(json_decode($oldTab->prepared[0]->json, true)['data']['active']);
            self::assertFalse(json_decode($oldTab->prepared[1]->json, true)['data']['active']);
            self::assertSame([$oldTab->acceptKey], $delivery->reassessed);
            self::assertSame([], $welcome->prepared);
        });
    }

    public function testReadyReassessmentsRetainTheirRtPlacesUntilTheNativeBudgetWakesBothLinks(): void
    {
        $loop = new EventLoop();
        $peers = $this->protectedModePeerServer();
        Hilos::$cluster->registerClientConnections(new ClusterClientLocation(self::SELF));
        $peer = $this->protectedModePeerLink($peers, 'page-owner', NodeRole::Slave);
        $held = $peer[0]->nodeSession();
        self::assertNotNull($held);
        $workers = new DeliveryTestWorkerServer();
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        [$socket, $wire] = $sockets;
        socket_set_nonblock($wire);
        $worker = new WorkerClient($socket, new DeliveryTestAgentManager(), $workers);
        $shared = new FreezeDispatchBudget();
        $workers->shareFreezeWorkBudget($shared);
        $peers->shareFreezeWorkBudget($shared);
        $peers->attachEventLoop($loop);
        $workers->circleWork()->bind($loop);
        try {
            $wake = false;
            $pump = static function (RtSyncStreamChannel $stream) use (&$wake): void {
                if ($wake) {
                    while ($stream->pump(new RtWorkBudget())) {
                    }
                }
            };
            $peers->setRtSyncStreamWake($pump);
            $worker->setRtSyncStreamWake($pump);
            $workerRt = $worker->rtSyncStream();
            $peerRt = $held->rtSyncStream();
            $earlier = new RtSyncCreatedSignalData('streamRows', 'row-1', ['owner' => null]);
            $workerRt->send($earlier);
            $peerRt->send($earlier, self::SELF);
            $position = $held->session->nextPosition();
            $checks = [];
            $wake = true;
            $budget = $peers->freezeTransportBudget();
            self::assertSame(FreezeDispatchBudget::BYTES, $budget->takeExact(FreezeDispatchBudget::BYTES));
            $blockedSteps = $budget->usedSteps();
            self::assertGreaterThan(0, $budget->availableSteps());
            $preparationBytes = strlen('page-owner') + strlen($held->remoteStart) + strlen('first');
            $loop->createReadyWork(static function () use ($shared, $loop, $preparationBytes, $peerRt, $pump): void {
                $peer = $shared->peer($loop);
                $peer->takeExact($peer->availableBytes() - $preparationBytes);
                $pump($peerRt);
                self::assertSame(0, $peer->availableBytes());
                $worker = $shared->worker($loop);
                while ($worker->availableSteps() > 2) {
                    $worker->takeExact();
                }
            })->markReady();
            foreach (['first', 'second', 'withdrawn', 'third'] as $key) {
                $permission = new FreezeWindowReassessment(
                    static function () use (&$checks, $key): FreezeReassessmentDecision {
                        $checks[] = $key;
                        return $key === 'withdrawn' ? FreezeReassessmentDecision::Revoke : FreezeReassessmentDecision::Release;
                    },
                    static fn () => self::fail('The already-applied window cannot park for application'),
                );
                $worker->sendWindowReassessmentInTurn(new WorkerPageAccessReassessConnectionsMessageDTO([$key])->toJson(), $permission);
                $signal = new SignalDTO(
                    new SignalSource(SignalSource::DAEMON),
                    new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS),
                    new SignalName(SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS),
                    new PageAccessReassessConnectionsSignalData([$key]),
                );
                foreach ($peers->pageAccessReassessDelivery($signal, $permission) as $_) {
                }
            }
            $ordinary = [];
            $workerRt->writeInTurn(static function () use (&$ordinary, &$checks): void {
                $ordinary['worker'] = $checks;
            });
            $peerRt->writeInTurn(static function () use (&$ordinary, &$checks): void {
                $ordinary['peer'] = $checks;
            });
            $pump($workerRt);
            $pump($peerRt);
            self::assertSame($blockedSteps, $budget->usedSteps());
            self::assertSame([], $checks);
            self::assertSame([], $ordinary);
            self::assertSame($position, $held->session->nextPosition());
            self::assertSame([], $this->workerReassessedKeys($worker, $wire));
            self::assertSame([], $this->peerReassessedKeys($this->protectedModePeerFrames($peer)));

            $loop->tick();
            self::assertSame(0, $peers->freezeTransportBudget()->availableBytes());
            self::assertSame($position, $held->session->nextPosition());
            self::assertGreaterThan(0, count($checks));
            self::assertLessThan(8, count($checks));
            self::assertSame([], $ordinary);
            for ($turn = 0; $turn < 12 && count($ordinary) < 2; ++$turn) {
                $loop->tick();
            }
            self::assertCount(2, $ordinary);
            self::assertSame($position + 3, $held->session->nextPosition());
            self::assertSame(['first', 'second', 'third'], $this->workerReassessedKeys($worker, $wire));
            self::assertSame(['first', 'second', 'third'], $this->peerReassessedKeys($this->protectedModePeerFrames($peer)));
            self::assertSame(2, count(array_keys($checks, 'withdrawn', true)));
            self::assertCount(11, $checks);
        } finally {
            $workers->circleWork()->bind(null);
            $peers->detachEventLoop();
            $worker->close();
            socket_close($wire);
            $loop->close();
        }
    }

    #[TestWith(['leader left', false])]
    #[TestWith(['local 101', true])]
    #[TestWith(['progress accepted', true])]
    #[TestWith(['progress pending at worker', true])]
    #[TestWith(['progress pending at peer', true])]
    #[TestWith(['progress pending with many rights', true])]
    #[TestWith(['progress pending then leader left', false])]
    #[TestWith(['progress pending then local 101', true])]
    #[TestWith(['progress pending then tab closed', false])]
    #[TestWith(['refreeze', false])]
    #[TestWith(['tab closed', false])]
    #[TestWith(['transports ended', false])]
    public function testWindowReassessmentWaitsForTheWorkerAndPeerRtTurns(string $transition, bool $send): void
    {
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        [$socket, $workerWire] = $sockets;
        socket_set_nonblock($workerWire);
        $worker = new WorkerClient($socket, new DeliveryTestAgentManager(), new DeliveryTestWorkerServer());
        try {
            $this->withWindowDelivery(function (ClusterWindowDelivery $delivery) use ($worker, $workerWire, $transition, $send): void {
                $peers = $this->protectedModePeerServer();
                Hilos::$cluster->registerClientConnections(new ClusterClientLocation(self::SELF));
                $delivery->manager->registerServer($peers);
                $peers->setRtSyncStreamWake(static function (): void {});
                $readyPeer = $this->protectedModePeerLink($peers, 'page-owner', NodeRole::Slave);
                $waitingPeer = $this->protectedModePeerLink($peers, 'waiting-page-owner', NodeRole::Slave);
                $waitingLink = $waitingPeer[0];
                $session = $waitingLink->nodeSession();
                self::assertNotNull($session);
                $freeze = $this->freeze()->withInitiatorSessionTokenHash(null);
                $phase = StateProtectedModeRuntime::PHASE_VERIFYING;
                $circle = new FreezeCircle(0, []);
                $direct = $transition !== 'refreeze';
                $admissions = $transition === 'progress pending with many rights'
                    ? array_map(static fn (int $number): string => hash('sha256', "already-admitted-{$number}"), range(1, 96))
                    : [];
                if ($admissions !== []) {
                    $view = Hilos::$rt->hilosProtectedModeRuntime;
                    $view->actions->enterVerificationWindow($freeze, null);
                    $view->actions->applyPreparedWindowHashes(false, RtRowValues::fromNative($admissions));
                }
                $initial = $this->target($freeze, $phase, $direct, true, new FreezeWindow(['code'], $admissions, $circle));
                $wireProgress = str_starts_with($transition, 'progress pending');
                $publish = $wireProgress ? $this->wireWindowAuthority($peers, $delivery->loop()) : null;
                if ($publish === null) {
                    $held = $this->follow($initial);
                } else {
                    $publish($initial);
                    $held = $this->mesh->freezeSession('node-b');
                    $applied = new ReflectionProperty(ClusterProtectedMode::class, 'appliedWindowIntent');
                    for ($turn = 0; $turn < 24 && $applied->getValue($this->coordinator)?->get() === null; ++$turn) {
                        $this->step();
                    }
                }
                if (!$direct) {
                    $this->coordinator->onRosterStopped();
                    $this->step();
                    $this->coordinator->onRosterResumed();
                    $this->step();
                }
                $delivery->dispatch();

                $worker->setRtSyncStreamWake(static function (): void {});
                $workerRt = $worker->rtSyncStream();
                $peerRt = $session->rtSyncStream();
                $earlier = new RtSyncCreatedSignalData('streamRows', 'row-1', ['owner' => null]);
                $workerRt->send($earlier);
                $peerRt->send($earlier, self::SELF);
                $tab = $delivery->connect('verifier');
                $admissions[] = 'verifier';
                $admitted = $this->target($freeze, $phase, $direct, true, new FreezeWindow(['code'], $admissions, $circle));
                if ($publish === null) {
                    $this->follow($admitted);
                } else {
                    $publish($admitted);
                    for ($turn = 0; $turn < 8 && !$this->freezeRow->admits('verifier'); ++$turn) {
                        $this->step();
                    }
                }
                $this->step();
                $delivery->dispatch();
                for ($turn = 0; $turn < 32 && $delivery->reassessed === []; ++$turn) {
                    $delivery->dispatch();
                }
                $delivery->dispatch();
                self::assertCount(1, $tab->prepared);
                self::assertSame([$tab->acceptKey], $delivery->reassessed);
                self::assertSame([$tab->acceptKey], $this->peerReassessedKeys($this->protectedModePeerFrames($readyPeer), 'page-owner'));
                self::assertSame([], $this->peerReassessedKeys($this->protectedModePeerFrames($waitingPeer), 'waiting-page-owner'));
                $position = $session->session->nextPosition();
                self::assertTrue($session->hasUnsentTurns());
                self::assertSame([], $this->workerReassessedKeys($worker, $workerWire));

                if ($publish !== null) {
                    if ($transition !== 'progress pending at peer') {
                        while ($workerRt->pump(new RtWorkBudget())) {
                        }
                        self::assertTrue($worker->hasPendingWrite());
                    }
                    $publish($admitted->withWindow(
                        new FreezeWindow(['code'], $admissions, new FreezeCircle(0, [])),
                        'epoch',
                        [new FreezeProgressSeen($held->nodeId, $held->remoteStart, 1)],
                    ));
                    $beforeAdmissionReads = $this->mesh->pictureReads;
                    if ($transition === 'progress pending at peer') {
                        while ($peerRt->pump(new RtWorkBudget())) {
                        }
                        while ($workerRt->pump(new RtWorkBudget())) {
                        }
                    }
                    self::assertSame([], $this->workerReassessedKeys($worker, $workerWire));
                    while ($peerRt->pump(new RtWorkBudget())) {
                    }
                    self::assertSame($position, $session->session->nextPosition());
                    self::assertFalse($session->hasUnsentTurns());
                    self::assertSame(2, $this->mesh->pictureReads - $beforeAdmissionReads);
                    $parkedReads = $this->mesh->pictureReads;
                    // Independent RT writes on the worker run while both visits are parked.
                    $workerRt->send(new RtSyncCreatedSignalData('streamRows', 'row-2', ['owner' => null]));
                    while ($workerRt->pump(new RtWorkBudget())) {
                    }
                    self::assertTrue($worker->hasPendingWrite());
                    self::assertSame([], $this->workerReassessedKeys($worker, $workerWire));
                    self::assertSame($position, $session->session->nextPosition());
                    self::assertSame($parkedReads, $this->mesh->pictureReads);

                    if ($transition === 'progress pending then tab closed') {
                        $delivery->drop($tab);
                    }
                    if ($transition === 'progress pending then leader left' || $transition === 'progress pending then local 101') {
                        $this->mesh->disconnect($held);
                        $this->coordinator->onFreezeTopicChanged(revoked: true);
                    }
                    if ($transition === 'progress pending then local 101') {
                        $delivery->manager->admitProtectedModeSession('code', 'verifier', $freeze->freezeId);
                    }
                    $this->step();
                } elseif ($transition === 'progress accepted') {
                    $window = new FreezeWindow(['code'], ['verifier'], new FreezeCircle(0, []));
                    $progress = $admitted->withWindow($window, 'epoch', [new FreezeProgressSeen($held->nodeId, $held->remoteStart, 1)]);
                    self::assertSame($held, $this->follow($progress));
                    $delivery->dispatch();
                    self::assertSame([], $this->workerReassessedKeys($worker, $workerWire));
                    self::assertSame($position, $session->session->nextPosition());
                } elseif ($transition === 'refreeze') {
                    $next = $freeze->withFreezeId('f1:issuer:2');
                    $this->follow($this->target($next));
                    self::assertSame($next->freezeId, Hilos::$rt->hilosProtectedModeRuntime->freezeId);
                } elseif ($transition === 'tab closed') {
                    $delivery->drop($tab);
                } elseif ($transition === 'transports ended') {
                    $worker->close();
                    $this->dropProtectedModePeer($peers, $waitingLink);
                    $session->session->end(PeerSessionEndReason::Left);
                } else {
                    $this->mesh->disconnect($held);
                    $this->coordinator->onFreezeTopicChanged(revoked: true);
                    $this->step();
                    if ($transition === 'local 101') {
                        $delivery->manager->admitProtectedModeSession('code', 'verifier', $freeze->freezeId);
                    }
                }

                while ($workerRt->pump(new RtWorkBudget())) {
                }
                while ($peerRt->pump(new RtWorkBudget())) {
                }
                for ($step = 0; $step < 4; ++$step) {
                    $delivery->dispatch();
                }
                $expected = $send ? [$tab->acceptKey] : [];
                self::assertSame(
                    ['worker' => $expected, 'peer' => $expected],
                    [
                        'worker' => $this->workerReassessedKeys($worker, $workerWire),
                        'peer' => $transition === 'transports ended' ? []
                            : $this->peerReassessedKeys($this->protectedModePeerFrames($waitingPeer), 'waiting-page-owner'),
                    ],
                );
                self::assertSame($position + count($expected), $session->session->nextPosition());
                if ($transition !== 'transports ended') {
                    self::assertFalse($session->hasUnsentTurns());
                }
                self::assertSame([], $this->peerReassessedKeys($this->protectedModePeerFrames($readyPeer), 'page-owner'));
                self::assertSame([$tab->acceptKey], $delivery->reassessed);
                self::assertCount(1, $tab->prepared);
            }, $worker);
        } finally {
            $worker->close();
            socket_close($workerWire);
        }
    }

    /**
     * @param PeerServer $peers Receiver of a live freeze snapshot and subsequent intent changes
     * @param EventLoop $loop Native loop that parses the peer parts without applying the coordinator target
     * @return Closure(FreezeTarget): void Completes the next peer version, leaving local application pending
     */
    private function wireWindowAuthority(PeerServer $peers, EventLoop $loop): Closure
    {
        [$leader] = $this->protectedModePeerLink($peers, 'node-b', NodeRole::Master);
        $held = $leader->nodeSession();
        self::assertNotNull($held);
        $this->mesh->followWire($peers, $held);
        $peers->registerProtectedMode($this->coordinator);
        $topic = (new ReflectionProperty(PeerServer::class, 'freezeTopic'))->getValue($peers);
        $topic->bindDeliveryLoop($loop);
        $version = 0;
        return function (FreezeTarget $target) use ($peers, $leader, $held, $loop, &$version): void {
            $intent = new FreezeIntent($this->mesh->term, $target, []);
            $message = $version === 0 ? new FreezePicture($intent, null) : new FreezeChange(FreezeChange::KIND_INTENT, $intent);
            $kind = $version === 0 ? PeerFreezePartDTO::SNAPSHOT : PeerFreezePartDTO::CHANGE;
            ++$version;
            $parts = str_split($message->toJson(), PeerFreezePartDTO::MAX_PART_BYTES);
            foreach ($parts as $index => $bytes) {
                $part = new PeerFreezePartDTO($version, $kind, $index, $index === array_key_last($parts), base64_encode($bytes));
                $peers->onFreezePartReceived($leader, $part);
                for ($turn = 0; $turn < 128 && $peers->holdsFreezeRead($held); ++$turn) {
                    $loop->tick();
                }
                self::assertFalse($peers->holdsFreezeRead($held));
            }
            self::assertEquals($target, $peers->freezePicture($held)?->intent?->target);
        };
    }

    /**
     * @param list<PeerDTO> $frames Numbered frames that crossed the real peer link
     * @param string $recipient Address of the orders to observe
     * @return list<string> Exact tab addresses in those orders
     */
    private function peerReassessedKeys(array $frames, string $recipient = 'page-owner'): array
    {
        $keys = [];
        foreach ($frames as $frame) {
            if ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof ConnectionsChange) {
                foreach ($frame->change->putOrders as $order) {
                    if ($order->to === $recipient && $order->kind === ConnectionsOrderKind::ReassessConnection) {
                        $keys[] = $order->acceptKey;
                    }
                }
            }
        }
        return $keys;
    }

    /**
     * @param WorkerClient $worker Worker link that owns the RT and byte queues
     * @param Socket $wire Receiving end of the worker socket
     * @return list<string> Exact tab addresses carried by IPC
     */
    private function workerReassessedKeys(WorkerClient $worker, Socket $wire): array
    {
        $bytes = '';
        while ($worker->hasPendingWrite()) {
            $worker->write();
            $chunk = socket_read($wire, 65536);
            if ($chunk !== false) {
                $bytes .= $chunk;
            }
        }
        $keys = [];
        foreach (explode("\n", trim($bytes)) as $line) {
            if ($line === '') {
                continue;
            }
            $frame = WorkerDTO::factoryWorkerDTO($line);
            if ($frame instanceof WorkerPageAccessReassessConnectionsMessageDTO) {
                array_push($keys, ...$frame->acceptKeys);
            }
        }
        return $keys;
    }

    /**
     * @param Closure(ClusterWindowDelivery): void $exercise Window scenario with the actual daemon FIFO
     * @param ?WorkerClient $waitingWorker Additional real worker whose RT turn the scenario controls
     */
    private function withWindowDelivery(Closure $exercise, ?WorkerClient $waitingWorker = null): void
    {
        $this->withDaemonTruthSource(function () use ($exercise, $waitingWorker): void {
            $worker = $this->createMock(WorkerClient::class);
            $workers = $this->createMock(WorkerServer::class);
            $workers->method('circleWork')->willReturn(new WorkerCircleWork());
            $workers->method('clientCandidates')->willReturnCallback(static function () use ($worker, $waitingWorker): Generator {
                yield $worker;
                if ($waitingWorker !== null) {
                    yield $waitingWorker;
                }
            });
            $delivery = new ClusterWindowDelivery($workers);
            $worker->method('sendInTurn')->willReturnCallback($delivery->recordWorkerDelivery(...));
            $worker->method('sendWindowReassessmentInTurn')->willReturnCallback($delivery->recordWorkerDelivery(...));
            Hilos::$cluster->registerProtectedMode($this->coordinator);
            Hilos::$cluster->registerProtectedModeClientNotifier($delivery->manager);
            $this->executor->onWindowNotice = new DaemonProtectedModeExecutor()->finishVerifying(...);
            try {
                $exercise($delivery);
            } finally {
                $delivery->close();
            }
        });
    }

    public function testWindowInputsDoNotRestartTheLeadersAppliedScan(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $followers = array_map(static fn (int $number): string => 'follower-' . $number, range(1, 50));
            $this->promote($followers);
            $this->mesh->location = AgentLocation::here();
            $this->coordinator->onEnable(self::SELF, $this->directWindowData(initiatorNodeId: self::SELF));
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $generation = $view->freezeId;
            foreach ($followers as $node) {
                $held = $this->mesh->freezeSession($node);
                $this->coordinator->onFreezeIntentPositioned($held, $this->mesh->intent->position);
                $this->mesh->receive($held, null, new FreezeApplied($generation, StateProtectedModeRuntime::PHASE_VERIFYING, true));
            }
            $this->coordinator->onFreezeTopicChanged();
            for ($step = 0; $step < 16; ++$step) {
                $previous = $this->mesh->intent;
                self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                    new ProtectedModeProgressSignalData('index', null, $generation, $view->progressEpoch),
                ));
                $this->coordinator->tickSlaveSync(100);
                if ($this->mesh->intent !== $previous) {
                    foreach ($followers as $node) {
                        $this->coordinator->onFreezeIntentPositioned($this->mesh->freezeSession($node), $this->mesh->intent->position);
                    }
                }
            }
            self::assertTrue($this->mesh->intent->target->barrierClosed);
            self::assertNotEmpty($this->mesh->intent->target->progressSeen);
            self::assertGreaterThan(1, $this->mesh->intent->target->progressSeen[0]->seq);
        });
    }

    public function testLeaderRouteAndGenerationVisitsWaitForTheSharedAllowance(): void
    {
        $this->withNativeWindowWork(function (EventLoop $loop): void {
            $followers = array_map(static fn (int $number): string => "follower-{$number}", range(1, 40));
            $this->mesh->leader = self::SELF;
            foreach ($followers as $node) {
                $this->mesh->connect($node, NodeRole::Master);
            }
            $this->coordinator->onBecameLeader();
            $this->coordinator->dispatchSlaveSyncReady(100, new RtWorkBudget(0));
            self::assertSame(0, $this->mesh->workingSessionReads);
            self::assertSame(0, $this->mesh->pictureReads);
            self::assertNull($this->mesh->intent);

            for ($turn = 0; $turn < 100 && $this->coordinator->hasSlaveSyncReadyWork(includeQueued: true); ++$turn) {
                $loop->tick();
                $reads = $this->mesh->workingSessionReads + $this->mesh->pictureReads;
                $budget = new RtWorkBudget(2);
                $this->coordinator->dispatchSlaveSyncReady(100, $budget);
                self::assertLessThanOrEqual($budget->usedSteps(), $this->mesh->workingSessionReads + $this->mesh->pictureReads - $reads);
            }
            self::assertSame(count($followers), $this->mesh->workingSessionReads);
            self::assertSame(count($followers), $this->mesh->pictureReads);
            self::assertFalse($this->coordinator->hasSlaveSyncReadyWork(includeQueued: true));

            $this->mesh->location = AgentLocation::here();
            $this->coordinator->onEnable(self::SELF, $this->directWindowData(initiatorNodeId: self::SELF));
            $this->drainNative($loop);
            $generation = $this->mesh->intent->target->descriptor->freezeId;
            foreach ($followers as $node) {
                $held = $this->mesh->freezeSession($node);
                $this->coordinator->onFreezeIntentPositioned($held, $this->mesh->intent->position);
                $this->mesh->receive($held, null, new FreezeApplied($generation, StateProtectedModeRuntime::PHASE_VERIFYING, true));
            }
            $this->coordinator->onFreezeTopicChanged();
            $pictures = $this->mesh->pictureReads;
            $loop->tick();
            $this->coordinator->dispatchSlaveSyncReady(100, new RtWorkBudget(0));
            self::assertSame($pictures, $this->mesh->pictureReads);
            self::assertFalse($this->mesh->intent->target->barrierClosed);

            for ($turn = 0; $turn < 100 && !$this->mesh->intent->target->barrierClosed; ++$turn) {
                $loop->tick();
                $before = $this->mesh->pictureReads;
                $budget = new RtWorkBudget(3);
                $this->coordinator->dispatchSlaveSyncReady(100, $budget);
                self::assertLessThanOrEqual($budget->usedSteps(), $this->mesh->pictureReads - $before);
            }
            self::assertGreaterThanOrEqual($pictures + 2 * count($followers), $this->mesh->pictureReads);
            self::assertTrue($this->mesh->intent->target->barrierClosed);
            self::assertSame($generation, $this->mesh->intent->target->descriptor->freezeId);
        });
    }

    #[TestWith([false], 'full entry')]
    #[TestWith([true], 'direct entry')]
    public function testFirstEntrySharesTheDispatchWithPeerAndWorkerPreparation(bool $direct): void
    {
        $this->withNativeWindowWork(function (EventLoop $loop) use ($direct): void {
            $this->promote();
            $this->mesh->location = AgentLocation::here();
            $followers = array_map(static fn (int $number): string => "selected-{$number}", range(1, 40));
            foreach ($followers as $node) {
                $this->mesh->connect($node, NodeRole::Slave);
            }
            $data = $direct ? $this->directWindowData(initiatorNodeId: self::SELF) : $this->enableDataFrom(self::SELF);
            $this->coordinator->onEnable(self::SELF, $data);
            self::assertNull($this->mesh->intent->target);
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $this->freezeRow->phase);
            $shared = new FreezeDispatchBudget();
            $shared->peerDemand = static fn (): bool => true;
            $shared->workerDemand = static fn (): bool => true;
            $shared->reductionDemand = static fn (): bool => true;
            $dispatch = function (int $remaining) use ($loop, $shared): void {
                $loop->tick();
                $peer = $shared->peer($loop);
                $worker = $shared->worker($loop);
                $local = $shared->reduction($loop);
                for ($step = 0; $step < FreezeDispatchBudget::STEPS - $remaining; ++$step) {
                    $lane = $step % 2 === 0 ? $peer : $worker;
                    $spent = $lane->takeExact() ?? ($lane === $peer ? $worker : $peer)->takeExact() ?? $local->takeExact();
                    self::assertNotNull($spent);
                }
                $reads = $this->mesh->workingSessionReads;
                $stepsBefore = $local->usedSteps();
                $this->coordinator->dispatchSlaveSyncReady(budget: $local);
                self::assertLessThanOrEqual($local->usedSteps() - $stepsBefore, $this->mesh->workingSessionReads - $reads);
                self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $peer->usedSteps() + $worker->usedSteps() + $local->usedSteps());
            };

            $dispatch(0);
            self::assertNull($this->mesh->intent->target);
            self::assertNull($this->freezeRow->freezeId);
            $dispatch(4);
            self::assertNull($this->mesh->intent->target);
            self::assertGreaterThan(0, $this->mesh->workingSessionReads);

            $selected = $this->mesh->freezeSession($followers[0]);
            $this->mesh->disconnect($selected);
            $late = $this->mesh->connect('after-request', NodeRole::Slave);
            $this->coordinator->onFreezeSessionReady($late);
            for ($turn = 0; $turn < count($followers) && $this->mesh->intent->target === null; ++$turn) {
                $dispatch(6);
            }
            self::assertNotNull($this->mesh->intent->target);
            self::assertSame($this->freezeRow->freezeId, $this->mesh->intent->target->descriptor->freezeId);
            self::assertFalse($this->mesh->intent->target->barrierClosed);
            $this->drainNative($loop);
            $expected = $direct ? $followers : [...$followers, self::SELF, $late->nodeId];
            self::assertSame($expected, $this->mesh->intent->target->barrierNodeIds);
            self::assertNotContains('notifyInitiatorReady', $this->executor->calls);
        });
    }

    #[TestWith([false], 'refreeze keeps its original initiator')]
    #[TestWith([true], 'repeat enable owes a new ready')]
    public function testAContinuedFullRoundPreparesItsCohortAndReleaseBeforeOrderingTheStop(bool $repeat): void
    {
        $this->withNativeWindowWork(function (EventLoop $loop) use ($repeat): void {
            $issuers = array_map(static fn (int $number): string => "released-{$number}", range(1, 60));
            $history = array_fill_keys($issuers, 4);
            $previous = $this->follow(null, new FreezeIntent($this->mesh->term, null, $history));
            $this->mesh->disconnect($previous);
            ++$this->mesh->term;
            $this->promote();
            $this->mesh->location = AgentLocation::here();
            $this->coordinator->onEnable(self::SELF, $this->enableDataFrom(self::SELF));
            $this->drainNative($loop);
            $prior = $this->mesh->intent->target->descriptor->freezeId;
            $this->coordinator->onRosterStopped();
            $this->drainNative($loop);
            $this->coordinator->requestVerify(new ProtectedModeVerifySignalData('backup', 0, $prior));
            $this->drainNative($loop);
            $this->coordinator->onRosterResumed();
            $this->drainNative($loop);
            $verifying = $this->mesh->intent;
            self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $this->freezeRow->phase);
            self::assertSame(1, array_count_values($this->executor->calls)['notifyInitiatorReady']);

            $participants = array_map(static fn (int $number): string => "peer-{$number}", range(1, 40));
            foreach ($participants as $peer) {
                $this->mesh->connect($peer, NodeRole::Slave);
            }
            if ($repeat) {
                $this->coordinator->onEnable(self::SELF, $this->enableDataFrom(self::SELF));
            } else {
                $this->coordinator->requestRefreeze(new ProtectedModeRefreezeSignalData('backup', 0, $prior));
                $this->coordinator->applyWindowReduction($this->reduceFreezeWindow($verifying));
            }
            $turns = 0;
            $visited = $this->mesh->workingSessionReads;
            while ($this->mesh->intent->target->descriptor->freezeId === $prior && $turns++ < 40) {
                $loop->tick();
                $budget = new RtWorkBudget(5);
                $this->coordinator->dispatchSlaveSyncReady(budget: $budget);
                self::assertLessThanOrEqual(5, $budget->usedSteps());
            }
            $next = $this->mesh->intent;
            self::assertGreaterThan(20, $turns);
            self::assertSame(count($participants), $this->mesh->workingSessionReads - $visited);
            self::assertSame([...$participants, self::SELF], $next->target->barrierNodeIds);
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $next->target->phase);
            self::assertNotSame($prior, $next->target->descriptor->freezeId);
            self::assertSame($issuers, array_slice(array_keys($next->releasedThrough), 0, count($issuers)));
            self::assertSame(array_values($history), array_slice(array_values($next->releasedThrough), 0, count($issuers)));
            self::assertTrue($next->allowsRelease($prior));
            self::assertFalse($next->allowsRelease($next->target->descriptor->freezeId));

            $this->coordinator->onRosterStopped();
            foreach ($participants as $peer) {
                $this->mesh->receive($this->mesh->freezeSession($peer), null,
                    new FreezeApplied($next->target->descriptor->freezeId, StateProtectedModeRuntime::PHASE_ACTIVATING, true));
            }
            $this->coordinator->onFreezeTopicChanged();
            $this->drainNative($loop);
            self::assertTrue($this->mesh->intent->target->barrierClosed);
            self::assertSame($repeat ? 2 : 1, array_count_values($this->executor->calls)['notifyInitiatorReady']);

            $closed = $this->mesh->intent;
            $this->receiveDisable(self::SELF, 'backup', 0);
            $loop->tick();
            $budget = new RtWorkBudget(5);
            $this->coordinator->dispatchSlaveSyncReady(budget: $budget);
            self::assertSame(5, $budget->usedSteps());
            self::assertSame($closed, $this->mesh->intent);
            $this->drainNative($loop);
            self::assertNull($this->mesh->intent->target);
            self::assertTrue($this->mesh->intent->allowsRelease($prior));
            self::assertTrue($this->mesh->intent->allowsRelease($next->target->descriptor->freezeId));
            $this->coordinator->onRosterResumed();
            $this->drainNative($loop);
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $this->freezeRow->phase);
        });
    }

    public function testTheLeadersWindowWorkSharesOneTurnWithAppliedAndProgress(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $followers = array_map(static fn (int $number): string => "follower-{$number}", range(1, 50));
            $this->promote($followers);
            $this->mesh->location = AgentLocation::here();
            $this->coordinator->onEnable(self::SELF, $this->directWindowData(initiatorNodeId: self::SELF));
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $generation = $view->freezeId;
            foreach ($followers as $node) {
                $held = $this->mesh->freezeSession($node);
                $this->coordinator->onFreezeIntentPositioned($held, $this->mesh->intent->position);
                $this->mesh->receive($held, null, new FreezeApplied($generation, StateProtectedModeRuntime::PHASE_VERIFYING, true));
            }
            $this->coordinator->onFreezeTopicChanged();
            for ($step = 0; $step < 12; ++$step) {
                $this->step();
            }
            self::assertTrue($this->mesh->intent->target->barrierClosed);
            $this->coordinator->acceptWindowContribution(new ProtectedModeCircleSignalData('index', null, 0, [], $generation));
            $this->coordinator->acceptWindowContribution(new ProtectedModePassSignalData('index', null, 'code', $generation));
            $this->coordinator->applyWindowReduction($this->reduceFreezeWindow($this->mesh->intent));
            $this->step();
            self::assertSame(['code'], $view->passHashes);

            $budget = 32;
            $diagnostics = 0;
            $retire = (new ReflectionProperty(ClusterProtectedMode::class, 'deferFreezeRelease'))->getValue($this->coordinator);
            $retire((static function () use (&$diagnostics, $budget): Generator {
                yield;
                while ($diagnostics < $budget) {
                    ++$diagnostics;
                    yield;
                }
            })());
            $queue = new ReflectionProperty(ClusterProtectedMode::class, 'diagnosticWork')->getValue($this->coordinator);
            $queue->unshift($queue->pop());
            $remote = $this->mesh->freezeSession($followers[0]);
            $admissions = array_map(static fn (int $number): FreezeWindowAdmission => new FreezeWindowAdmission('code', "remote-{$number}"),
                range(1, 80));
            $this->receiveInput($remote, new FreezeWindowInput($generation, null, $admissions));
            $this->coordinator->applyWindowReduction($this->reduceFreezeWindow($this->mesh->intent));
            $this->withFullWindowRtFifo(function (Closure $release) use ($view, $generation, $budget, &$diagnostics): void {
                foreach (range(1, 80) as $number) {
                    self::assertSame(DeliveryOutcome::Done, $this->coordinator->recordWindowAdmission($generation, 'code', "local-{$number}"));
                }
                self::assertSame([], $view->admittedSessionTokenHashes);
                $release();
                $this->coordinator->onFreezeTopicChanged();
                self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                    new ProtectedModeProgressSignalData('index', null, $generation, $view->progressEpoch),
                ));
                $applied = new ReflectionProperty(ClusterProtectedMode::class, 'slaveSyncScan');
                $progress = new ReflectionProperty(ClusterProtectedMode::class, 'windowReduction');
                for ($step = 0; $step < 3; ++$step) {
                    $before = count($view->admittedSessionTokenHashes);
                    $appliedAt = $applied->getValue($this->coordinator)?->key() ?? 0;
                    $progressAt = $progress->getValue($this->coordinator)?->key() ?? 0;
                    $diagnosticsAt = $diagnostics;
                    $this->coordinator->tickSlaveSync(100);
                    $installed = array_slice($view->admittedSessionTokenHashes, $before);
                    self::assertNotEmpty(array_filter($installed, static fn (string $hash): bool => str_starts_with($hash, 'local-')));
                    self::assertNotEmpty(array_filter($installed, static fn (string $hash): bool => str_starts_with($hash, 'remote-')));
                    $appliedSteps = ($applied->getValue($this->coordinator)?->key() ?? 0) - $appliedAt;
                    $progressSteps = ($progress->getValue($this->coordinator)?->key() ?? 0) - $progressAt;
                    self::assertGreaterThan(0, $appliedSteps);
                    self::assertGreaterThan(0, $progressSteps);
                    $diagnosticSteps = $diagnostics - $diagnosticsAt;
                    self::assertGreaterThan(0, $diagnosticSteps);
                    self::assertLessThanOrEqual($budget, count($installed) + $appliedSteps + $progressSteps + $diagnosticSteps);
                }
            });
            for ($step = 0; $step < 20; ++$step) {
                $this->step();
            }
            self::assertCount(160, $view->admittedSessionTokenHashes);
            self::assertSame(1, $this->mesh->intent->target->progressSeen[0]->seq);
        });
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true], 'existing admissions are still being indexed')]
    #[TestWith([false, false, true], 'accepted code has not been installed')]
    #[TestWith([false, false, true, true], 'replacement while the accepted code is unapplied')]
    #[TestWith([false, false, false, false, true], 'accepted verifying target precedes its local phase')]
    #[TestWith([false, false, false, false, false, 'tab stays open'], 'open tab at the worker write')]
    #[TestWith([false, false, false, false, false, 'tab closes'], 'tab closes before the worker write')]
    public function testPeerMaintenanceSubscribeWaitsForItsLocalAdmission(
        bool $authorityEnds, bool $indexPreparing, bool $codePending = false, bool $replace = false, bool $targetPending = false,
        ?string $tabAtWrite = null,
    ): void {
        $peers = $tabAtWrite === null ? null : $this->protectedModePeerServer();
        $link = $peers === null ? null : $this->protectedModePeerLink($peers, 'node-b', NodeRole::Master)[0];
        $budget = new FreezeDispatchBudget();
        $workers = new WorkerCircleWork($budget);
        $this->coordinator = new ClusterProtectedMode(self::SELF, $this->mesh, $this->executor, $workers);
        $mode = $this->coordinator;
        $this->mesh->windowChanged = static fn () => $mode->onFreezeTopicChanged(windowChanged: true);
        $code = hash(ProtectedModeAdmissionConstants::PASS_HASH_ALGO, 'verification code');
        $this->withDaemonTruthSource(function () use ($mode, $code, $indexPreparing, $codePending, $targetPending, $link): void {
            $this->promote(['node-b']);
            if ($link !== null) {
                new ReflectionProperty(FakeProtectedModeMesh::class, 'sessions')->setValue($this->mesh, ['node-b' => $link->nodeSession()]);
            }
            $this->mesh->location = AgentLocation::here();
            if ($targetPending) {
                $mode->onEnable(self::SELF, $this->enableDataFrom(self::SELF));
                $mode->onRosterStopped();
                $this->step();
                $this->report($this->mesh->freezeSession('node-b'), $this->freezeRow->freezeId, StateProtectedModeRuntime::PHASE_ACTIVATING);
                self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $this->freezeRow->phase);
                return;
            }
            $mode->onEnable(self::SELF, $this->directWindowData(initiatorNodeId: self::SELF));
            self::assertNotNull($this->mesh->intent->target);
            $generation = $this->mesh->intent->target->descriptor->freezeId;
            $peer = $this->mesh->freezeSession('node-b');
            $mode->onFreezeIntentPositioned($peer, $this->mesh->intent->position);
            $this->report($peer, $generation, StateProtectedModeRuntime::PHASE_VERIFYING);
            self::assertTrue($this->mesh->intent->target->barrierClosed);
            $mode->acceptWindowContribution(new ProtectedModeCircleSignalData('index', null, 0, [], $generation));
            $mode->acceptWindowContribution(new ProtectedModePassSignalData('index', null, $code, $generation));
            $mode->applyWindowReduction($this->reduceFreezeWindow($this->mesh->intent));
            if ($codePending) {
                self::assertSame([$code], $this->mesh->intent->target->window->passHashes);
                self::assertSame([], $this->freezeRow->passHashes);
                return;
            }
            $this->step();
            self::assertSame([$code], $this->freezeRow->passHashes);
            if ($indexPreparing) {
                $alreadyAdmitted = StateProtectedModeRuntime::hashSessionToken('earlier browser session');
                self::assertSame(DeliveryOutcome::Done, $mode->recordWindowAdmission($generation, $code, $alreadyAdmitted));
                self::assertTrue($this->freezeRow->admits($alreadyAdmitted));
                $index = new FreezeWindowLocalHashes($this->freezeRow->windowHashValues(false),
                    new ReflectionProperty(ClusterProtectedMode::class, 'deferFreezeRelease')->getValue($mode),
                );
                self::assertNotNull($index->seed);
                new ReflectionProperty(ClusterProtectedMode::class, 'installedWindowAdmissions')->setValue($mode, $index);
            }
        });
        $this->withNativeWindowWork(function (EventLoop $loop) use (
            $mode, $workers, $budget, $code, $authorityEnds, $replace, $targetPending, $tabAtWrite, $peers,
        ): void {
            $workers->bind($loop);
            $generation = $this->freezeRow->freezeId;
            $peer = $this->mesh->freezeSession('node-b');
            $session = StateProtectedModeRuntime::hashSessionToken('browser session');
            $dispatchUntil = static function (Closure $reached) use ($loop, $mode, $budget): void {
                for ($turn = 0; $turn < 128 && !$reached(); ++$turn) {
                    $loop->tick();
                    $mode->dispatchSlaveSyncReady(budget: $budget->reduction($loop));
                }
                self::assertTrue($reached());
            };
            $this->withFullWindowRtFifo(function (Closure $release) use (
                $mode, $peer, $generation, $code, $session, $authorityEnds, $dispatchUntil, $replace, $targetPending, $tabAtWrite, $peers, $loop,
            ): void {
                if ($targetPending) {
                    $before = $this->mesh->intent;
                    $target = new FreezeTarget(StateProtectedModeRuntime::PHASE_VERIFYING, $before->target->entryMode,
                        $before->target->barrierClosed, $before->target->roster, $before->target->preparedDescriptor,
                        new FreezeWindow([$code], [], new FreezeCircle(0, [])));
                    new ReflectionMethod(ClusterProtectedMode::class, 'publishIntent')->invoke($mode,
                        new FreezeIntent($before->term, $target, $before->releases));
                    self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $this->freezeRow->phase);
                }
                $this->receiveInput($peer, new FreezeWindowInput($generation, null, [new FreezeWindowAdmission($code, $session)]));
                if ($tabAtWrite !== null) {
                    $this->exerciseMaintenanceSubscribeWrite($peers, $peer, $loop, $dispatchUntil, $release, $session, $tabAtWrite === 'tab closes');
                    return;
                }
                $wait = $mode->peerWindowAdmissionWait($peer, $session);
                self::assertNotNull($wait);
                $resumed = [];
                $withdrawn = [];
                $permitted = null;
                $stop = $wait(static fn (): bool => true, function (?Closure $current, bool $revoked) use (&$resumed, &$permitted, $session): void {
                    $permitted = $current;
                    $resumed[] = [$revoked, $current?->__invoke(), $this->freezeRow->admits($session)];
                }, static function (bool $report) use (&$withdrawn): void {
                    $withdrawn[] = $report;
                });
                $waits = new ReflectionProperty(ClusterProtectedMode::class, 'peerWindowAdmissionWaits')->getValue($mode);
                $sleeping = new ReflectionProperty($waits, 'waiting');
                $dispatchUntil(static function () use ($sleeping, $waits, &$resumed): bool {
                    return $sleeping->getValue($waits) !== [] || $resumed !== [];
                });
                self::assertSame([], $resumed);
                self::assertFalse($this->freezeRow->admits($session));
                if ($replace) {
                    $this->cancelSleepingMaintenanceSubscribe($peer, $stop);
                    self::assertSame([], $sleeping->getValue($waits));
                    self::assertSame([], $resumed);
                    return;
                }
                if ($authorityEnds) {
                    $this->mesh->leader = 'node-b';
                    $mode->onLostLeadership();
                }
                $release();
                if (!$authorityEnds) {
                    if ($targetPending) {
                        $dispatchUntil(fn (): bool => $this->freezeRow->phase === StateProtectedModeRuntime::PHASE_VERIFYING);
                        self::assertSame([], $resumed);
                        self::assertFalse($this->freezeRow->admits($session));
                        $mode->onRosterResumed();
                    }
                    $dispatchUntil(fn (): bool => $this->freezeRow->admits($session));
                    self::assertSame([], $resumed);
                    $mode->onWindowAdmissionsStreamed($this->freezeRow->windowHashValues(false));
                }
                $dispatchUntil(static function () use (&$resumed): bool {
                    return $resumed !== [];
                });
                self::assertSame([$authorityEnds ? [true, null, false] : [false, true, true]], $resumed);
                if (!$authorityEnds) {
                    $this->receiveInput($peer, new FreezeWindowInput($generation, null, [
                        new FreezeWindowAdmission($code, $session),
                        new FreezeWindowAdmission($code, StateProtectedModeRuntime::hashSessionToken('another browser session')),
                    ]));
                    self::assertTrue($permitted());
                    $this->mesh->disconnect($peer);
                    $mode->onFreezeTopicChanged(revoked: true);
                    self::assertFalse($permitted());
                    $dispatchUntil(static function () use (&$withdrawn): bool {
                        return $withdrawn !== [];
                    });
                    self::assertSame([true], $withdrawn);
                }
            });
        });
    }

    /**
     * @param PeerServer $peers Serving peer receiver for the browser connections topic
     * @param PeerNodeSession $peer Original socket master
     * @param EventLoop $loop Shared dispatch steps for the verified window
     * @param Closure(Closure(): bool): void $dispatchUntil Advance native and window work
     * @param Closure(): void $release Free the ordinary RT FIFO for the window admission
     * @param string $session Hash of the session presenting the verification code
     * @param bool $closes Whether the socket master closes the tab before IPC starts
     */
    private function exerciseMaintenanceSubscribeWrite(
        PeerServer $peers, PeerNodeSession $peer, EventLoop $loop, Closure $dispatchUntil, Closure $release, string $session, bool $closes,
    ): void {
        $previousRouter = Hilos::$sr;
        $manager = new DeliveryTestManager();
        $workers = new DeliveryTestWorkerServer();
        $agents = $manager->getAgentManagerDaemon();
        new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($workers, $agents);
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($manager, $loop);
        $manager->registerServer($workers);
        $manager->registerServer($peers);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($manager);
        Hilos::$cluster->registerClientSignalSink($manager);
        Hilos::$cluster->registerAgentSignalSink($manager);
        Hilos::$cluster->registerProtectedMode($this->coordinator);
        $locations = new ClusterClientLocation(self::SELF);
        Hilos::$cluster->registerClientConnections($locations);

        $acceptKey = 'maintenance-tab';
        $page = HilosPageConstants::HILOS_MAINTENANCE;
        $type = 'index';
        $token = $acceptKey . ':1';
        $sessions = SessionViewStates::init();
        $sessions->add(SessionViewConnection::create($acceptKey, null, 'browser session'));
        $collections = new ReflectionProperty(RtContext::class, '_stateCollections');
        $collections->setValue(Hilos::$rt, [...$collections->getValue(Hilos::$rt), 'connections' => $sessions]);
        $peers->onTopicSnapshotReceived($peer,
            new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture([$acceptKey])),
        );
        self::assertSame($peer->nodeId, $locations->announcingNode($acceptKey));

        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        [$socket, $wire] = $sockets;
        socket_set_nonblock($wire);
        $worker = new WorkerClient($socket, $agents, $workers);
        $agent = $this->createStub(AgentDaemonInterface::class);
        $agent->method('hasWorkerClient')->willReturn(true);
        $agent->method('getWorkerClient')->willReturn($worker);
        $agents->addAgent($type, $agent, 2, false);
        $agents->handleAgentStarted(new WorkerAgentStartedDTO($type, $type));
        $workers->circleWork()->bind($loop);
        try {
            $signal = new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                new SignalName($page), new WebSocketPageSubscribeSignalDTO($acceptKey, $page, deliveryId: $token),
            );
            $frame = new PeerSignalDTO($peer->nodeId, self::SELF, $type, null, $signal, pageAdmissionId: 'first-opening');
            $received = PeerDTO::fromWire($frame->toJson());
            self::assertInstanceOf(PeerSignalDTO::class, $received);
            $peers->onSignalReceived($peer->writer(), $received, bytes: strlen($frame->toJson()));
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
            $pages = SignalDispatcherFixture::owner($manager)->pendingPageIndex();
            $dispatchUntil(static function () use ($dispatch, $manager, $pages, $acceptKey, $token): bool {
                $dispatch->invoke($manager);
                return $pages->get($acceptKey, $token) !== null;
            });
            $pending = $pages->get($acceptKey, $token);
            self::assertNotNull($pending->peerOpening);
            self::assertFalse($worker->hasPendingWrite());

            $release();
            $dispatchUntil(fn (): bool => $this->freezeRow->admits($session));
            $this->coordinator->onWindowAdmissionsStreamed($this->freezeRow->windowHashValues(false));
            $dispatchUntil(static function () use ($worker, $dispatch, $manager): bool {
                $dispatch->invoke($manager);
                return $worker->hasPendingWrite();
            });
            if ($closes) {
                $peers->onTopicChangeReceived($peer,
                    new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange([], [$acceptKey])),
                );
                self::assertNull($locations->announcingNode($acceptKey));
                self::assertTrue($pending->peerOpening->isRevoked());
            }
            self::assertSame($pending, $pages->get($acceptKey, $token));
            self::assertTrue($this->freezeRow->admits($session));
            self::assertSame('browser session', $sessions->get($acceptKey)?->sessionToken);

            $worker->write();
            $bytes = (new PlainSocketTransport($wire))->read(65536);
            if ($closes) {
                self::assertSame('', $bytes, 'The closed tab must leave the worker IPC empty');
                self::assertNull($pages->get($acceptKey, $token));
            } else {
                self::assertSame((new DaemonAgentMessageDTO($type, $signal))->toJson() . "\n", $bytes);
            }
        } finally {
            $workers->circleWork()->bind(null);
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($manager);
            socket_close($socket);
            socket_close($wire);
            Hilos::$sr = $previousRouter;
        }
    }

    /**
     * @param PeerNodeSession $peer Original requesting master
     * @param Closure(): void $stop Addressable cancellation of the sleeping cursor
     */
    private function cancelSleepingMaintenanceSubscribe(PeerNodeSession $peer, Closure $stop): void
    {
        $page = HilosPageConstants::HILOS_MAINTENANCE;
        $acceptKey = 'maintenance-tab';
        $deliveryId = $acceptKey . ':1';
        $signal = new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName($page), new WebSocketPageSubscribeSignalDTO($acceptKey, $page, deliveryId: $deliveryId),
        );
        $bytes = strlen($signal->toJson());
        $pending = new PendingPageDelivery($acceptKey, $page, $deliveryId, ['section' => 'maintenance'], 'index', null,
            pageAdmission: new PeerPageAdmission('first-opening', $peer, $bytes));
        $pages = new PendingPageIndex(static fn () => $pending, static function (PendingPageEntry $entry): void {}, new DeliveryCleanup());
        $pages->record($pending);
        $hold = $pages->holdMaintenanceSubscribe($pages->sourceId($pending), $signal);
        self::assertNotNull($hold);
        $hold->watchWindow($stop);
        $payload = WeakReference::create($signal);
        unset($signal);
        $charge = new ReflectionProperty(PendingPageIndex::class, 'maintenanceSubscribeBytes');
        self::assertNotNull($payload->get());
        self::assertSame($bytes, $charge->getValue($pages));

        $pages->cancelConnection($acceptKey, $page);
        self::assertNull($payload->get());
        self::assertSame(0, $charge->getValue($pages));
        self::assertSame([], $pending->params);
    }

    /** @param Closure(Closure(): void): void $work Effects tested while the ordinary FIFO holds one committed write */
    private function withFullWindowRtFifo(Closure $work): void
    {
        RtOrdinaryAdmission::bindSourceQueue(new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1));
        $room = false;
        RtOrdinaryAdmission::consumeBy(static function () use (&$room): bool {
            return $room;
        });
        try {
            $this->setWindowProgressTime(100);
            Hilos::$rt->hilosProtectedModeRuntime->actions->markProgress();
            $work(static function () use (&$room): void {
                $room = true;
                RtOrdinaryAdmission::handOnCommitted();
            });
        } finally {
            RtOrdinaryAdmission::reset();
        }
    }

    /** @param Closure(EventLoop): void $work Native ready turns run alongside the coordinator's dispatch */
    private function withNativeWindowWork(Closure $work): void
    {
        $this->withDaemonTruthSource(function () use ($work): void {
            $loop = new EventLoop();
            $this->coordinator->attachSlaveSyncEventLoop($loop);
            try {
                $work($loop);
            } finally {
                $this->coordinator->detachSlaveSyncEventLoop();
                $loop->close();
            }
        });
    }

    #[TestWith([false], 'same follower path')]
    #[TestWith([true], 'follower writer replaced before the wake')]
    public function testFollowerProgressEpochWaitsForOrdinaryRtCapacity(bool $replace): void
    {
        $budget = new FreezeDispatchBudget();
        $workers = new WorkerCircleWork($budget);
        $this->coordinator = new ClusterProtectedMode(self::SELF, $this->mesh, $this->executor, $workers);
        $this->withNativeWindowWork(function (EventLoop $loop) use ($budget, $workers, $replace): void {
            $workers->bind($loop);
            $this->mesh->location = AgentLocation::here();
            $held = $this->mesh->connect('node-b', NodeRole::Master);
            $this->installWindowWriter($held);
            $target = $this->target($this->freeze(), StateProtectedModeRuntime::PHASE_VERIFYING, direct: true, closed: true);
            $this->follow($target);
            $this->drainNative($loop, budget: $budget);
            $epoch = FreezeWindowProgressPath::recipientPrefix(self::SELF, $this->mesh->localStart(), NodeRole::Master, $held->id) . 'current';

            $this->withFullWindowRtFifo(function (Closure $release) use ($budget, $loop, $held, $target, $epoch, $replace): void {
                $next = $target->withWindow($target->window, $epoch, $target->progressPositions);
                $this->mesh->receive($held, new FreezeIntent($this->mesh->term, $next, []));
                $this->coordinator->onFreezeTopicChanged();
                $this->drainNative($loop, budget: $budget);
                self::assertNull($this->freezeRow->progressEpoch);
                self::assertFalse($this->coordinator->hasSlaveSyncReadyWork(includeQueued: true));

                if ($replace) {
                    $this->installWindowWriter($held);
                    $this->coordinator->onFreezeSessionReady($held);
                    $this->drainNative($loop, budget: $budget);
                }
                $release();
                $this->drainNative($loop, budget: $budget);
                self::assertSame($replace ? null : $epoch, $this->freezeRow->progressEpoch);
            });

            if (!$replace) {
                $this->withFullWindowRtFifo(function (Closure $release) use ($budget, $loop, $held, $epoch): void {
                    $this->installWindowWriter($held);
                    $this->coordinator->onFreezeSessionReady($held);
                    $this->drainNative($loop, budget: $budget);
                    self::assertSame($epoch, $this->freezeRow->progressEpoch);
                    self::assertFalse($this->coordinator->hasSlaveSyncReadyWork(includeQueued: true));
                    $release();
                    $this->drainNative($loop, budget: $budget);
                    self::assertNull($this->freezeRow->progressEpoch);
                });
            }
        });
    }

    #[TestWith([false], 'same leader path')]
    #[TestWith([true], 'leader revokes the prepared source')]
    public function testLeaderProgressMarkWaitsWithOtherOrdinaryRtWork(bool $revoke): void
    {
        $budget = new FreezeDispatchBudget();
        $workers = new WorkerCircleWork($budget);
        $this->coordinator = new ClusterProtectedMode(self::SELF, $this->mesh, $this->executor, $workers);
        $this->withNativeWindowWork(function (EventLoop $loop) use ($budget, $workers, $revoke): void {
            $workers->bind($loop);
            $this->promote(['node-b']);
            $source = $this->mesh->freezeSession('node-b');
            $this->installWindowWriter($source);
            $this->mesh->receive($source, null);
            $this->receiveEnable('node-b', $this->directWindowData());
            $this->drainNative($loop, budget: $budget);
            $target = $this->mesh->intent->target;
            self::assertNotNull($target->progressEpoch);

            $this->withFullWindowRtFifo(function (Closure $release) use ($budget, $loop, $workers, $source, $target, $revoke): void {
                $this->setWindowProgressTime(100);
                $otherWork = new stdClass();
                $wakes = 0;
                $workers->waitForRtCapacity($otherWork, static function () use (&$wakes): void {
                    ++$wakes;
                });
                $this->receiveWindowProgress($source, $target->descriptor->freezeId, 1, $target->progressEpoch);
                $this->coordinator->onFreezeTopicChanged(windowChanged: true);
                $this->drainNative($loop, budget: $budget);
                self::assertSame(100, $this->freezeRow->progressAt);
                self::assertSame([], $this->mesh->intent->target->progressSeen);
                self::assertSame(0, $wakes);
                self::assertFalse($this->coordinator->hasSlaveSyncReadyWork(includeQueued: true));

                if ($revoke) {
                    $this->installWindowWriter($source);
                    $this->coordinator->onFreezeSessionReady($source);
                }
                $release();
                $this->drainNative($loop, budget: $budget);
                self::assertSame(1, $wakes);
                if ($revoke) {
                    self::assertSame(100, $this->freezeRow->progressAt);
                    self::assertNotSame($target->progressEpoch, $this->mesh->intent->target->progressEpoch);
                } else {
                    self::assertGreaterThan(100, $this->freezeRow->progressAt);
                    self::assertSame(1, $this->mesh->intent->target->progressSeen[0]->seq);
                    $this->setWindowProgressTime(100);
                    $this->receiveWindowProgress($source, $target->descriptor->freezeId, 1, $target->progressEpoch);
                    $this->coordinator->onFreezeTopicChanged(windowChanged: true);
                    $this->drainNative($loop, budget: $budget);
                    self::assertSame(100, $this->freezeRow->progressAt);
                }
            });
        });
    }

    public function testFollowerPhaseWaitsForOrdinaryRtCapacity(): void
    {
        $budget = new FreezeDispatchBudget();
        $workers = new WorkerCircleWork($budget);
        $this->coordinator = new ClusterProtectedMode(self::SELF, $this->mesh, $this->executor, $workers);
        $this->withNativeWindowWork(function (EventLoop $loop) use ($budget, $workers): void {
            $workers->bind($loop);
            $freeze = $this->freeze(str_repeat('generation/', 3000));
            $this->mesh->leader = 'node-b';
            $held = $this->mesh->connect('node-b', NodeRole::Master);
            $row = Hilos::$rt->hilosProtectedModeRuntime;

            $this->drainNative($loop, budget: $budget);
            $this->withFullWindowRtFifo(function (Closure $release) use ($loop, $budget, $freeze, $held, $row): void {
                $target = $this->target($freeze, StateProtectedModeRuntime::PHASE_VERIFYING, direct: true, closed: true);
                $this->mesh->receive($held, new FreezeIntent($this->mesh->term, $target, []));
                $this->coordinator->onFreezeTopicChanged();
                $this->drainNative($loop, budget: $budget, turns: 128);

                $attempt = new ReflectionProperty(ClusterProtectedMode::class, 'slaveSyncLocalWork')->getValue($this->coordinator);
                self::assertNotNull($attempt->phaseDraft);
                self::assertFalse($attempt->phaseDraft->valid());
                self::assertTrue($attempt->phaseDraft->getReturn()->isCurrent());
                self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $row->phase);
                self::assertFalse($this->coordinator->hasSlaveSyncReadyWork(includeQueued: true));
                $release();
                $this->drainNative($loop, budget: $budget, turns: 128);
                self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $row->phase);
                self::assertSame($freeze->freezeId, $row->freezeId);
            });
        });
    }

    #[TestWith([false], 'space returns')]
    #[TestWith([true], 'authority ends first')]
    public function testPreparedAcceptedRightsWaitForOrdinaryRtCapacity(bool $revoked): void
    {
        $budget = new FreezeDispatchBudget();
        $workers = new WorkerCircleWork($budget);
        $this->coordinator = new ClusterProtectedMode(self::SELF, $this->mesh, $this->executor, $workers);
        $this->withNativeWindowWork(function (EventLoop $loop) use ($budget, $workers, $revoked): void {
            $workers->bind($loop);
            try {
                $generation = $this->freeze()->freezeId;
                $target = $this->target($this->freeze(), StateProtectedModeRuntime::PHASE_VERIFYING, direct: true, closed: true);
                $held = $this->follow($target);
                $this->drainNative($loop, budget: $budget);
                $hash = str_repeat('verifier-session', 3000);
                $next = $target->withWindow(new FreezeWindow([], [$hash], new FreezeCircle(0, [])), null, []);
                $waits = new ReflectionProperty(ClusterProtectedMode::class, 'rtWaits');
                $effects = new ReflectionProperty(ClusterProtectedMode::class, 'localWindowEffects');
                $this->withFullWindowRtFifo(function (Closure $release) use (
                    $loop, $budget, $held, $next, $hash, $generation, $revoked, $waits, $effects,
                ): void {
                    $this->mesh->receive($held, new FreezeIntent($this->mesh->term, $next, []));
                    $this->coordinator->onFreezeTopicChanged();
                    for ($turn = 0; $turn < 128 && count($waits->getValue($this->coordinator)) === 0; ++$turn) {
                        $loop->tick();
                        $this->coordinator->dispatchSlaveSyncReady(budget: $budget->reduction($loop));
                    }
                    self::assertCount(1, $waits->getValue($this->coordinator));
                    $pending = $effects->getValue($this->coordinator);
                    self::assertSame(FreezeWindowWritePause::RtCapacity, $pending->current());
                    $this->drainNative($loop, budget: $budget);
                    self::assertSame($pending, $effects->getValue($this->coordinator));
                    self::assertFalse($this->coordinator->hasSlaveSyncReadyWork(includeQueued: true));
                    self::assertSame([], $this->freezeRow->admittedSessionTokenHashes);

                    if ($revoked) {
                        $this->mesh->disconnect($held);
                        $this->coordinator->onFreezeTopicChanged(revoked: true);
                        $this->drainNative($loop, budget: $budget);
                        self::assertCount(0, $waits->getValue($this->coordinator));
                    }
                    $release();
                    if (!$revoked) {
                        $this->setWindowProgressTime(200);
                    }
                    $this->drainNative($loop, budget: $budget, turns: 128);
                    self::assertSame($generation, $this->freezeRow->freezeId);
                    self::assertSame($revoked ? [] : [$hash], $this->freezeRow->admittedSessionTokenHashes);
                    self::assertCount(0, $waits->getValue($this->coordinator));
                });
            } finally {
                $workers->bind(null);
            }
        });
    }

    #[TestWith([false], 'follower')]
    #[TestWith([true], 'leader')]
    public function testWindowApplicationAndRetirementShareThePeerAndWorkerDispatchAllowance(bool $leader): void
    {
        $this->withNativeWindowWork(function (EventLoop $loop) use ($leader): void {
            $members = array_map(static fn (int $number): string => hash('sha256', "member-{$number}"), range(1, 96));
            $circle = new FreezeCircle(count($members), $members);
            if ($leader) {
                $this->promote();
                $this->mesh->location = AgentLocation::here();
                $this->coordinator->onEnable(self::SELF, $this->directWindowData(initiatorNodeId: self::SELF));
                $this->drainNative($loop);
                $freeze = $this->mesh->intent->target->descriptor;
                self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                    new ProtectedModeCircleSignalData('index', null, $circle->namedCount, $members, $freeze->freezeId),
                ));
                self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                    new ProtectedModePassSignalData('index', null, 'code', $freeze->freezeId),
                ));
                $remote = $this->mesh->connect('node-b', NodeRole::Master);
                $this->receiveInput($remote, new FreezeWindowInput($freeze->freezeId, null, [new FreezeWindowAdmission('code', 'accepted')]));
            } else {
                $freeze = $this->freeze();
                $phase = StateProtectedModeRuntime::PHASE_VERIFYING;
                $target = $this->target($freeze, $phase, direct: true, closed: true, window: new FreezeWindow(['code'], ['accepted'], $circle));
                $this->mesh->leader = 'node-b';
                $held = $this->mesh->connect('node-b', NodeRole::Master);
                $this->mesh->receive($held, new FreezeIntent($this->mesh->term, $target, []));
                $this->coordinator->onFreezeTopicChanged();
            }

            $shared = new FreezeDispatchBudget();
            $topic = new FreezeTopic(
                static fn (): bool => true,
                static fn (): bool => true,
                hasSyncDemand: fn (): bool => $this->coordinator->hasSlaveSyncReadyWork(includeQueued: true),
            );
            $workers = new WorkerCircleWork($shared);
            $topic->shareWorkBudget($shared);
            $topic->bindDeliveryLoop($loop);
            $workers->bind($loop);
            $released = 0;
            $topic->queueRetirement((static function () use (&$released): Generator {
                for ($part = 0; $part < 32; ++$part) {
                    yield PeerFreezePartDTO::MAX_PART_BYTES;
                    $released += PeerFreezePartDTO::MAX_PART_BYTES;
                }
            })());
            $photo = new ProtectedModeCircleSignalData('backup', 0, $circle->namedCount, $members, $freeze->freezeId);
            $output = new WorkerCircleOutput(1, $photo);
            do {
                $part = $output->advance(new RtWorkBudget());
            } while ($part === null);
            $workerPhoto = new WorkerCircleInput($part->deadlineAtMs, $workers->deferRelease);
            $workers->enqueue($workerPhoto->receive($part));

            $allLanes = 0;
            $localBytes = 0;
            try {
                for ($turn = 0; $turn < 160 && ($topic->hasDelivery() || $workers->hasWork()
                    || $this->coordinator->hasSlaveSyncReadyWork(includeQueued: true)); ++$turn) {
                    $before = $released;
                    $loop->tick();
                    $local = $topic->syncBudget();
                    $this->coordinator->dispatchSlaveSyncReady(budget: $local);
                    $peers = $shared->peer($loop);
                    $worker = $shared->worker($loop);
                    $peerSteps = $peers->usedSteps();
                    $peerBytes = $peers->usedBytes();
                    self::assertLessThanOrEqual(32, $peerSteps + $worker->usedSteps() + $local->usedSteps());
                    self::assertLessThanOrEqual(32768, $peerBytes + $worker->usedBytes() + $local->usedBytes());
                    if ($released > $before) {
                        self::assertSame($released - $before, $peerBytes);
                    }
                    $localBytes += $local->usedBytes();
                    if ($peerSteps > 0 && $worker->usedSteps() > 0 && $local->usedSteps() > 0) {
                        ++$allLanes;
                        self::assertSame([], $this->freezeRow->circleSessionTokenHashes);
                    }
                }
                self::assertGreaterThan(0, $allLanes);
                self::assertGreaterThanOrEqual(count($members) * strlen($members[0]), $localBytes);
                self::assertSame($members, $this->freezeRow->circleSessionTokenHashes);
                self::assertSame(['accepted'], $this->freezeRow->admittedSessionTokenHashes);
                self::assertFalse($this->coordinator->hasSlaveSyncReadyWork(includeQueued: true));

                self::assertSame(DeliveryOutcome::Done, $this->coordinator->recordWindowAdmission($freeze->freezeId, 'code', 'earned-here'));
                self::assertFalse($this->freezeRow->admits('earned-here'));
                for ($turn = 0; $turn < 12 && !$this->freezeRow->admits('earned-here'); ++$turn) {
                    $loop->tick();
                    $this->coordinator->dispatchSlaveSyncReady(budget: $topic->syncBudget());
                }
                self::assertTrue($this->freezeRow->admits('earned-here'));

                $this->coordinator->prepareSlaveSyncShutdown();
                $retiredBytes = 0;
                for ($turn = 0; $turn < 20 && $this->coordinator->hasSlaveSyncReadyWork(includeQueued: true); ++$turn) {
                    $loop->tick();
                    $local = $topic->syncBudget();
                    $this->coordinator->dispatchSlaveSyncReady(budget: $local);
                    self::assertLessThanOrEqual(32, $local->usedSteps());
                    $retiredBytes += $local->usedBytes();
                }
                self::assertGreaterThan(0, $retiredBytes);
                self::assertFalse($this->coordinator->hasSlaveSyncReadyWork(includeQueued: true));
            } finally {
                $workers->bind(null);
                $topic->retireDelivery();
            }
        });
    }

    #[TestWith([false], 'follower')]
    #[TestWith([true], 'leader')]
    public function testSuccessiveProgressKeepsTheWindowCursorUnderTheSharedAllowance(bool $leader): void
    {
        $this->withNativeWindowWork(function (EventLoop $loop) use ($leader): void {
            $phase = StateProtectedModeRuntime::PHASE_VERIFYING;
            $circle = new FreezeCircle(0, []);
            $window = new FreezeWindow(['code'], [], $circle);
            $releases = array_map(static fn (int $number): string => "released-window-{$number}", range(1, 48));
            if ($leader) {
                $this->promote();
                $this->mesh->location = AgentLocation::here();
                $this->coordinator->onEnable(self::SELF, $this->directWindowData(initiatorNodeId: self::SELF));
                $this->drainNative($loop);
                $freeze = $this->mesh->intent->target->descriptor;
                $this->coordinator->acceptWindowContribution(new ProtectedModeCircleSignalData('index', null, 0, [], $freeze->freezeId));
                $this->coordinator->acceptWindowContribution(new ProtectedModePassSignalData('index', null, 'code', $freeze->freezeId));
                $this->coordinator->applyWindowReduction($this->reduceFreezeWindow($this->mesh->intent));
                $this->step();
                $held = $this->mesh->connect('node-b', NodeRole::Master);
                $this->receiveInput($held, new FreezeWindowInput($freeze->freezeId, null, [new FreezeWindowAdmission('code', 'admitted')]));
                $this->coordinator->applyWindowReduction($this->reduceFreezeWindow($this->mesh->intent));
                $target = $this->mesh->intent->target;
            } else {
                $freeze = $this->freeze(type: 'index', index: null);
                $initial = new FreezeIntent($this->mesh->term, $this->target($freeze, $phase, true, true, $window), [], $releases);
                $held = $this->follow($initial->target, $initial);
                $target = $this->target($freeze, $phase, true, true, new FreezeWindow(['code'], ['admitted'], $circle));
                $this->mesh->receive($held, new FreezeIntent($this->mesh->term, $target, [], $releases));
                $this->coordinator->onFreezeTopicChanged();
            }

            $shared = new FreezeDispatchBudget();
            $remaining = 4;
            $dispatch = function () use ($loop, $shared, $remaining): void {
                $loop->tick();
                $peer = $shared->peer($loop);
                $worker = $shared->worker($loop);
                for ($step = 0; $step < FreezeDispatchBudget::STEPS - $remaining; ++$step) {
                    $lane = $step % 2 === 0 ? $peer : $worker;
                    $lane->takeExact($step < 7 ? PeerFreezePartDTO::MAX_PART_BYTES : 0);
                }
                $local = $shared->reduction($loop);
                self::assertSame($remaining, $local->availableSteps());
                $this->coordinator->dispatchSlaveSyncReady(budget: $local);
                self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $peer->usedSteps() + $worker->usedSteps() + $local->usedSteps());
                self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $peer->usedBytes() + $worker->usedBytes() + $local->usedBytes());
            };
            $cursor = new ReflectionProperty(ClusterProtectedMode::class, 'localWindowEffects');
            $applied = new ReflectionProperty(ClusterProtectedMode::class, 'appliedWindowIntent');
            $prefix = new ReflectionProperty(ClusterProtectedMode::class, 'slaveSyncLocalWork');
            $epoch = $this->freezeRow->progressEpoch;
            $first = null;
            for ($turn = 0; $turn < 12 && $first === null; ++$turn) {
                $dispatch();
                $first = $cursor->getValue($this->coordinator);
            }
            self::assertInstanceOf(Generator::class, $first);
            self::assertTrue($this->mesh->applied->barrierReady);
            self::assertFalse($this->freezeRow->admits('admitted'));
            $work = $prefix->getValue($this->coordinator);

            $seen = 0;
            do {
                ++$seen;
                if ($leader) {
                    self::assertNotNull($epoch);
                    self::assertSame(DeliveryOutcome::Done, $this->coordinator->acceptWindowContribution(
                        new ProtectedModeProgressSignalData('index', null, $freeze->freezeId, $epoch),
                    ));
                    $this->coordinator->applyWindowReduction($this->reduceFreezeWindow($this->mesh->intent));
                    $intent = $this->mesh->intent;
                } else {
                    $progress = new FreezeProgressSeen($held->nodeId, $held->remoteStart, $seen);
                    $intent = new FreezeIntent($this->mesh->term, $target->withWindow($target->window, null, [$progress]), [], $releases);
                    $this->mesh->receive($held, $intent);
                    $this->coordinator->onFreezeTopicChanged();
                }
                self::assertSame($seen, $intent->target->progressSeen[0]->seq);
                $dispatch();
                self::assertSame($work, $prefix->getValue($this->coordinator));
                if ($applied->getValue($this->coordinator)?->get() === $intent) {
                    break;
                }
                self::assertSame($first, $cursor->getValue($this->coordinator));
            } while ($seen < 48);

            self::assertGreaterThan(1, $seen);
            self::assertSame($intent, $applied->getValue($this->coordinator)?->get(), "Accepted cursor stopped at step {$first->key()}");
            self::assertTrue($this->freezeRow->admits('admitted'));
            for ($turn = 0; $turn < 12 && $this->coordinator->hasSlaveSyncReadyWork(includeQueued: true); ++$turn) {
                $dispatch();
            }
            self::assertSame(1, array_count_values($this->executor->windowSessionNotices)['admitted'] ?? 0);
        });
    }

    #[TestWith([false], 'different operation revokes the queued visit')]
    #[TestWith([true], 'successor retains the long installed basis')]
    public function testLongAcceptedValuesReachRuntimeAndAnAddressedReassessment(bool $promote): void
    {
        $this->withNativeWindowWork(function (EventLoop $loop) use ($promote): void {
            $operation = str_repeat('r', FreezeDispatchBudget::BYTES + 3);
            $longHash = str_repeat('a', FreezeDispatchBudget::BYTES + 5);
            $generation = str_repeat('generation/', 3000);
            $window = new FreezeWindow(['code'], [$longHash, 'admitted'], new FreezeCircle(0, []));
            $makeTarget = fn (string $name): FreezeTarget => $this->target(
                new ProtectedModeQuiesceData($name, 'index', null, 'node-b', 'operator', $generation),
                StateProtectedModeRuntime::PHASE_VERIFYING, direct: true, closed: true, window: $window,
            );
            $held = $this->mesh->connect('node-b', NodeRole::Master);
            $this->mesh->leader = $held->nodeId;
            $reader = new FreezePeerInput(static function (Generator $release): void {});
            $publish = function (?FreezeTarget $target, int $version, ?string $released = null) use ($held, $reader): FreezeIntent {
                $intent = new FreezeIntent($this->mesh->term, $target, []);
                if ($released !== null) {
                    $intent = $intent->withRelease($released, $target);
                }
                $picture = $version === 1;
                $writer = new FreezeJsonWriter($picture ? new FreezePicture($intent, null) : new FreezeChange(FreezeChange::KIND_INTENT, $intent),
                    PeerFreezePartDTO::MAX_PART_BYTES);
                $part = 0;
                $accepted = null;
                while (!$writer->isFinished()) {
                    $bytes = $writer->advance(new RtWorkBudget());
                    if ($bytes === null) {
                        continue;
                    }
                    $reader->enqueue(new PeerFreezePartDTO($version, $picture ? PeerFreezePartDTO::SNAPSHOT : PeerFreezePartDTO::CHANGE,
                        $part++, $writer->isFinished(), base64_encode($bytes)));
                    while ($reader->hasPendingPart()) {
                        $accepted = $reader->advance(new RtWorkBudget());
                    }
                }
                $decoded = $accepted instanceof FreezePicture ? $accepted->intent : $accepted->value;
                if ($target !== null) {
                    self::assertNotSame($target->descriptor, $decoded->target->descriptor);
                }
                $this->mesh->receive($held, $decoded);
                $this->coordinator->onFreezeIntentAccepted($held, $decoded);
                $this->coordinator->onFreezeTopicChanged();
                return $decoded;
            };
            $authority = null;
            $this->executor->onWindowNotice = static function (FreezeWindowNotification $notice) use (&$authority): void {
                if ($notice->sessionTokenHash === 'admitted' && $authority === null) {
                    $authority = $notice->sessionNotice->authority->get();
                }
            };
            $dispatch = function (int $steps = FreezeDispatchBudget::STEPS) use ($loop): int {
                $loop->tick();
                $budget = new RtWorkBudget($steps, FreezeDispatchBudget::BYTES);
                $this->coordinator->dispatchSlaveSyncReady(100, $budget);
                self::assertLessThanOrEqual($steps, $budget->usedSteps());
                self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $budget->usedBytes());
                return $budget->usedBytes();
            };
            $settle = function () use ($dispatch): int {
                $bytes = 0;
                // The merged RT row has two more fields to visit while preparing a write.
                for ($turn = 0; $turn < 192 && $this->coordinator->hasSlaveSyncReadyWork(includeQueued: true); ++$turn) {
                    $bytes += $dispatch();
                }
                self::assertFalse($this->coordinator->hasSlaveSyncReadyWork(includeQueued: true));
                return $bytes;
            };

            $target = $makeTarget($operation);
            $publish($target, 1);
            $dispatch(3);
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $this->freezeRow->phase);
            self::assertGreaterThan(strlen($operation) + strlen($longHash), $settle());
            self::assertSame($generation, $this->freezeRow->freezeId);
            self::assertSame($operation, $this->freezeRow->operation);
            self::assertSame([$longHash, 'admitted'], $this->freezeRow->admittedSessionTokenHashes);
            self::assertInstanceOf(FreezeWindowSessionAuthority::class, $authority);
            self::assertSame(FreezeReassessmentDecision::Release, $authority->decide(true));

            $progress = $target->withWindow($window, null, [new FreezeProgressSeen($held->nodeId, $held->remoteStart, 1)]);
            $publish($progress, 2);
            self::assertSame(FreezeReassessmentDecision::Wait, $authority->decide(true));
            $dispatch(0);
            self::assertSame(FreezeReassessmentDecision::Wait, $authority->decide(true));
            $dispatch(4);
            self::assertSame(FreezeReassessmentDecision::Wait, $authority->decide(true));
            self::assertGreaterThan(strlen($operation) + strlen($generation), $settle());
            self::assertSame(FreezeReassessmentDecision::Release, $authority->decide(true));

            if ($promote) {
                $this->mesh->disconnect($held);
                $this->mesh->leader = self::SELF;
                ++$this->mesh->term;
                $this->coordinator->onBecameLeader();
                $settle();
                self::assertSame($operation, $this->mesh->intent->target->descriptor->operation);
                self::assertSame([$longHash, 'admitted'], $this->mesh->intent->target->window->admittedSessionTokenHashes);
                self::assertSame(1, $this->mesh->intent->target->progressSeen[0]->seq);
            } else {
                $publish($makeTarget(substr_replace($operation, 's', -1)), 3);
                self::assertSame(FreezeReassessmentDecision::Wait, $authority->decide(true));
                $settle();
                $publish(null, 4, $generation);
                $dispatch(0);
                self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $this->freezeRow->phase);
                self::assertGreaterThanOrEqual(strlen($generation), $settle());
                self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $this->freezeRow->phase);
                self::assertNull($this->freezeRow->freezeId);
            }
            self::assertSame(FreezeReassessmentDecision::Revoke, $authority->decide(true));
        });
    }

    public function testAReplacementAuthorityDiscardsAnUnfinishedWindowPhotograph(): void
    {
        $this->withNativeWindowWork(function (EventLoop $loop): void {
            $freeze = $this->freeze();
            $phase = StateProtectedModeRuntime::PHASE_VERIFYING;
            $members = array_map(static fn (int $number): string => hash('sha256', "member-{$number}"), range(1, 96));
            $initial = $this->target($freeze, $phase, direct: true, closed: true, window: new FreezeWindow([], [], new FreezeCircle(96, $members)));
            $held = $this->mesh->connect('node-b', NodeRole::Master);
            $this->mesh->leader = $held->nodeId;
            $this->mesh->receive($held, new FreezeIntent($this->mesh->term, $initial, []));
            $this->coordinator->onFreezeTopicChanged();
            $shared = new FreezeDispatchBudget();
            $preparation = new ReflectionProperty(ClusterProtectedMode::class, 'windowCirclePreparation');

            $loop->tick();
            $this->coordinator->dispatchSlaveSyncReady(budget: $shared->reduction($loop));
            self::assertSame([], $this->freezeRow->circleSessionTokenHashes);
            $firstPreparation = WeakReference::create($preparation->getValue($this->coordinator));
            $progress = $initial->withWindow(
                new FreezeWindow([], [], new FreezeCircle(96, $members)), null, [new FreezeProgressSeen($held->nodeId, $held->remoteStart, 1)],
            );
            $this->mesh->receive($held, new FreezeIntent($this->mesh->term, $progress, []));
            $this->coordinator->onFreezeTopicChanged();
            $loop->tick();
            $this->coordinator->dispatchSlaveSyncReady(budget: $shared->reduction($loop));
            self::assertSame($firstPreparation->get(), $preparation->getValue($this->coordinator));

            $this->mesh->disconnect($held);
            $fresh = $this->mesh->connect('node-c', NodeRole::Master);
            $this->mesh->leader = $fresh->nodeId;
            ++$this->mesh->term;
            $successor = $this->target($freeze, $phase, direct: true, closed: true,
                window: new FreezeWindow([], [], new FreezeCircle(1, ['successor-member'])));
            $this->mesh->receive($fresh, new FreezeIntent($this->mesh->term, $successor, []));
            $this->coordinator->onFreezeTopicChanged(revoked: true);
            unset($initial, $progress, $held);
            $released = 0;
            for ($turn = 0; $turn < 32 && $this->coordinator->hasSlaveSyncReadyWork(includeQueued: true); ++$turn) {
                $loop->tick();
                $local = $shared->reduction($loop);
                $this->coordinator->dispatchSlaveSyncReady(budget: $local);
                $released += $local->usedBytes();
                self::assertNotContains($members[0], $this->freezeRow->circleSessionTokenHashes);
            }
            self::assertNull($firstPreparation->get());
            self::assertSame(['successor-member'], $this->freezeRow->circleSessionTokenHashes);
            self::assertGreaterThan(strlen('successor-member'), $released);
            self::assertFalse($this->coordinator->hasSlaveSyncReadyWork(includeQueued: true));
        });
    }

    public function testFreezeWindowDropsQueuedEffectsWhenItsPictureStopsBeingFresh(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze();
            $window = new FreezeWindow(
                array_map(static fn (int $number): string => 'pass-' . $number, range(1, 80)),
                ['accepted-session'],
                new FreezeCircle(0, []),
            );
            $target = $this->target($freeze, StateProtectedModeRuntime::PHASE_VERIFYING, direct: true, closed: true)->withWindow($window, null, []);
            $held = $this->follow($target);
            $installed = Hilos::$rt->hilosProtectedModeRuntime->passHashes;
            self::assertNotEmpty($installed);
            self::assertLessThan(count($window->passHashes), count($installed));
            self::assertNotContains('finishVerifying', $this->executor->calls);

            $this->mesh->receive($held, null);
            $this->coordinator->onFreezeTopicChanged();
            $this->step();
            self::assertSame($installed, Hilos::$rt->hilosProtectedModeRuntime->passHashes);
            self::assertSame([], Hilos::$rt->hilosProtectedModeRuntime->admittedSessionTokenHashes);
            self::assertNotContains('finishVerifying', $this->executor->calls);

            $this->follow($target);
            $this->step();
            self::assertSame($window->passHashes, Hilos::$rt->hilosProtectedModeRuntime->passHashes);
            self::assertSame(['accepted-session'], Hilos::$rt->hilosProtectedModeRuntime->admittedSessionTokenHashes);
            self::assertSame(1, array_count_values($this->executor->calls)['announcePassIssued']);
            self::assertSame(1, array_count_values($this->executor->calls)['finishVerifying']);
        });
    }

    private function installWindowWriter(PeerNodeSession $held): void
    {
        [$writer] = $this->protectedModePeerLink($this->protectedModePeerServer(), $held->nodeId, $held->identity->role, hello: false);
        new ReflectionProperty(PeerNodeSession::class, 'link')->setValue($held, $writer);
    }

    private function receiveWindowProgress(PeerNodeSession $held, string $generation, int $seq, string $epoch): void
    {
        $this->mesh->receive($held, null, input: new FreezeWindowInput($generation, new FreezeWindowInitiator(
            'index', null, false, false, [], null, new FreezeProgress($seq, $epoch),
        ), []));
    }

    private function receiveInput(PeerNodeSession $held, FreezeWindowInput $input): void
    {
        $previous = $this->mesh->freezePicture($held);
        $this->mesh->receive($held, $previous?->intent, $previous?->applied, $input);
        $this->coordinator->onFreezeTopicChanged(windowChanged: true);
    }

    private function setWindowProgressTime(int $at): void
    {
        $this->freezeRow->applyDiff([StateProtectedModeRuntime::progressAt => $at]);
    }

    private function reduceFreezeWindow(FreezeIntent $intent): FreezeWindowReduction
    {
        $steps = $this->coordinator->reduceWindowInputs($intent);
        foreach ($steps as $_) {
        }
        return $steps->getReturn();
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
            $this->coordinator->requestVerify(new ProtectedModeVerifySignalData('backup', 0, $first));
            $this->step();
            $this->coordinator->onRosterResumed();
            $this->step();
            $this->coordinator->requestRefreeze(new ProtectedModeRefreezeSignalData('backup', 0, $first));
            $this->step();
            $second = $this->mesh->intent->target->descriptor->freezeId;
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $this->mesh->intent->target->phase);
            $this->coordinator->onRosterStopped();
            $this->step();
            self::assertSame(1, array_count_values($this->executor->calls)['notifyInitiatorReady']);
            $this->receiveDisable('moved-initiator', 'backup', 0);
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
                $this->coordinator->requestRefreeze(new ProtectedModeRefreezeSignalData('backup', 0, $old->freezeId));
                $this->step();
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

            $this->receiveDisable(self::SELF, 'backup', 0);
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
            $this->follow($target->withWindow(new FreezeWindow([], [], new FreezeCircle(0, [])), null, []));
            $this->follow(null, new FreezeIntent(1, null, [], ['opaque']));
            self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, Hilos::$rt->hilosProtectedModeRuntime->phase);
            $this->follow(null, new FreezeIntent(1, null, [], ['opaque-1']));
            self::assertSame(
                ['importLocalFreeze', 'finishVerifying', 'notifyWindowSession', 'enterInactive', 'finishLift'],
                $this->executor->calls,
            );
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

    public function testSourceVerifyDoesNotReplaceTheAcceptedLocalTarget(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->follow($this->target($this->freeze(), StateProtectedModeRuntime::PHASE_ACTIVE, closed: true));
            $this->coordinator->onRosterStopped();
            $this->step();
            $this->coordinator->requestVerify(new ProtectedModeVerifySignalData('backup', 0, $this->freeze()->freezeId));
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
            $source = $this->mesh->freezeSession('node-b');
            $this->receiveInput($source, new FreezeWindowInput($first, new FreezeWindowInitiator(
                'backup', 0, true, false, [], null, null,
            ), []));
            $this->step();
            $this->coordinator->onRosterResumed();
            $this->step();
            $this->receiveInput($source, new FreezeWindowInput($first, new FreezeWindowInitiator(
                'backup', 0, true, true, [], null, null,
            ), []));
            $this->step();
            $second = $this->mesh->intent->target->descriptor->freezeId;
            $this->coordinator->onRosterStopped();
            $this->step();
            self::assertSame(['node-b'], $this->coordinator->pendingNodeIds());
            $this->report($this->mesh->freezeSession('node-b'), $second, StateProtectedModeRuntime::PHASE_ACTIVATING);
            self::assertTrue($this->mesh->intent->target->barrierClosed);
            self::assertSame(['node-b'], $this->mesh->ready);
        });
    }

    public function testWindowFactsRefreshThePictureAndAnnounceOnlyTheFirstPass(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->promote(['node-b', 'node-c']);
            $this->receiveEnable('node-b', $this->directWindowData());
            $generation = $this->mesh->intent->target->descriptor->freezeId;
            $source = $this->mesh->freezeSession('node-b');
            $admission = $this->mesh->freezeSession('node-c');
            $this->report($source, $generation, StateProtectedModeRuntime::PHASE_VERIFYING);
            $this->report($admission, $generation, StateProtectedModeRuntime::PHASE_VERIFYING);
            self::assertEquals(new FreezeWindow([], [], null), $this->mesh->intent->target->window);

            $circle = new FreezeCircle(2, ['circle']);
            $this->receiveInput($source, new FreezeWindowInput($generation, new FreezeWindowInitiator(
                'index', null, false, false, ['first-pass'], $circle, null,
            ), []));
            $this->step();
            $this->receiveInput($admission, new FreezeWindowInput($generation, null, [new FreezeWindowAdmission('second-pass', 'admitted')]));
            $this->receiveInput($source, new FreezeWindowInput($generation, new FreezeWindowInitiator(
                'index', null, false, false, ['first-pass', 'second-pass'], $circle, null,
            ), []));
            $this->step();
            $this->step();

            self::assertSame($generation, $this->mesh->intent->target->descriptor->freezeId);
            self::assertEquals(new FreezeWindow(['first-pass', 'second-pass'], ['admitted'], $circle), $this->mesh->intent->target->window);
            self::assertSame(1, array_count_values($this->executor->calls)['announcePassIssued']);
            self::assertSame(1, array_count_values($this->executor->calls)['finishVerifying']);
        });
    }

    public function testNewWindowRightsDoNotRestartTheRosterOrDrawTheWindowAgain(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $this->mesh->role = NodeRole::Slave;
            $freeze = $this->freeze();
            $phase = StateProtectedModeRuntime::PHASE_VERIFYING;
            $first = $this->target($freeze, $phase, true, true, new FreezeWindow(['first'], ['a'], new FreezeCircle(1, ['circle'])));
            $this->follow($first);
            $next = $this->target($freeze, $phase, true, true, new FreezeWindow(['first', 'second'], ['a', 'b'], new FreezeCircle(1, ['circle'])));
            $this->follow($next);
            $this->follow($next);
            self::assertSame([
                'importLocalFreeze', 'announcePassIssued', 'finishVerifying',
                'notifyWindowSession', 'notifyWindowSession', 'notifyWindowSession', 'notifyWindowSession',
            ], $this->executor->calls);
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
                $this->preparePositionedDecision();
                $setupSteps = PHP_INT_MAX;
                new ReflectionMethod(ClusterProtectedMode::class, 'advanceObservationSetup')->invokeArgs($this->coordinator, [
                    $this->mesh->intent, &$setupSteps, null,
                ]);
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

    public function testAParkedNativeProjectionReleasesItsSourcesAfterRegistryAndPendingWritersAdvance(): void
    {
        $loop = new EventLoop();
        $server = $this->protectedModePeerServer();
        $shares = new FreezeDispatchBudget();
        $server->shareFreezeWorkBudget($shares);
        RtTruthSourceRegistry::registerDaemon(HilosClusterNode::RT_COLLECTION);
        try {
            $this->withDaemonTruthSource(function () use ($loop, $server, $shares): void {
                $leadership = $this->createMockForIntersectionOfInterfaces([Leadership::class, ConsensusInspection::class]);
                $leadership->method('amLeader')->willReturn(true);
                $leadership->method('leaderId')->willReturn(self::SELF);
                $leadership->method('term')->willReturn($this->mesh->term);
                Hilos::$cluster->registerLeadership($leadership);
                $cohort = ['node-b', 'node-c', ...array_map(
                    static fn (int $number): string => 'participant-' . $number . str_repeat('p', 160), range(1, 84),
                )];
                $this->promote($cohort);
                $this->receiveEnable('node-b', $this->directWindowData());
                $generation = $this->mesh->intent->target->descriptor->freezeId;
                $this->report($this->mesh->freezeSession('node-b'), $generation, StateProtectedModeRuntime::PHASE_VERIFYING);
                for ($turn = 0; $turn < count($cohort); ++$turn) {
                    $this->step();
                }
                $pending = $this->coordinator->pendingRoster();
                self::assertNotNull($pending);
                self::assertSame(count($cohort) - 1, $pending->count());
                $pendingReader = $pending->participants();
                self::assertSame('node-c', $pendingReader->current());
                $oldPending = WeakReference::create($pending);
                unset($pending);

                $registry = Hilos::$cluster->registry();
                foreach ($cohort as $id) {
                    $registry->recordPeer(NodeIdentity::of($id, $id, NodeRole::Master, []), 100.0);
                }
                $names = Hilos::$rt->hilosClusterNodes;
                $longZulu = 'Zulu ' . str_repeat('z', FreezeDispatchBudget::BYTES + 1);
                $longAlpha = 'Alpha ' . str_repeat('a', FreezeDispatchBudget::BYTES + 1);
                $names->actions->publish('node-b', $longZulu, NodeRole::Master->value, [], null, true, 100.0);
                $names->actions->publish('node-c', $longZulu, NodeRole::Master->value, [], null, true, 100.0);
                $server->registerProtectedMode($this->coordinator);
                $server->attachEventLoop($loop);

                $tick = new ReflectionMethod(PeerServer::class, 'tickProtectedModeNodeReports');
                $projection = new ReflectionProperty(PeerServer::class, 'nodeReportProjection');
                $view = Hilos::$rt->hilosProtectedModeRuntime;
                $parked = null;
                for ($turn = 0; $turn < 2048; ++$turn) {
                    $loop->tick();
                    $budget = $server->freezeTransportBudget();
                    while ($budget->availableSteps() > 5 && $budget->takeExact(1024) !== null) {
                    }
                    $competingBytes = $budget->usedBytes();
                    $tick->invoke($server, 100.0);
                    $write = $projection->getValue($server);
                    $cursor = $write === null ? null : new ReflectionProperty($write, 'cursor')->getValue($write);
                    unset($write);
                    if ($cursor !== null && $cursor->key() > 5) {
                        $parked = WeakReference::create($cursor);
                        unset($cursor);
                        break;
                    }
                }
                self::assertNotNull($parked?->get());
                self::assertNull($view->maintenanceNodes);
                self::assertGreaterThan($competingBytes, $budget->usedBytes());
                self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $budget->usedSteps());
                self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $budget->usedBytes());

                $revision = $registry->version();
                $members = $registry->visitNodes();
                $members->rewind();
                $members->next();
                self::assertSame('node-b', $members->current()->nodeId);
                self::assertTrue($registry->mergeMembership(NodeIdentity::of('node-b', 'Alpha', NodeRole::Master, []), 101.0));
                self::assertTrue($registry->markOffline('node-c', 101.0));
                self::assertTrue($registry->merge(NodeIdentity::of('node-added', 'Zulu', NodeRole::Master, []), true, 101.0));
                $names->actions->publish('node-b', $longAlpha, NodeRole::Master->value, [], null, true, 101.0);
                $names->actions->publish('node-added', $longZulu, NodeRole::Master->value, [], null, true, 101.0);
                self::assertSame($revision + 3, $registry->version());
                $members->next();
                self::assertFalse($members->valid());
                self::assertFalse($registry->isOnline('node-c'));
                unset($members);

                $previousPending = $this->coordinator->pendingNodesRevision();
                $this->mesh->receive($this->mesh->freezeSession('node-c'), null,
                    new FreezeApplied($generation, StateProtectedModeRuntime::PHASE_VERIFYING, true));
                $this->coordinator->onFreezeTopicChanged();
                $this->mesh->pictureReads = 0;
                for ($turn = 0; $turn < 512 && $this->coordinator->pendingNodesRevision() === $previousPending; ++$turn) {
                    $loop->tick();
                    $this->coordinator->dispatchSlaveSyncReady(101.0, $shares->reduction($loop));
                }
                self::assertGreaterThanOrEqual(count($cohort), $this->mesh->pictureReads);
                self::assertSame($previousPending + 1, $this->coordinator->pendingNodesRevision());
                self::assertSame(count($cohort) - 2, $this->coordinator->pendingRoster()?->count());
                self::assertNotNull($parked->get());
                self::assertSame('node-c', $pendingReader->current());

                $bytes = 0;
                for ($turn = 0; $turn < 2048 && $view->maintenanceNodes === null; ++$turn) {
                    $loop->tick();
                    $tick->invoke($server, 101.0);
                    $budget = $server->freezeTransportBudget();
                    $bytes += $budget->usedBytes();
                    self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $budget->usedSteps());
                    self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $budget->usedBytes());
                }
                self::assertNull($parked->get());
                self::assertGreaterThan(FreezeDispatchBudget::BYTES, $bytes);
                $rows = $view->maintenanceNodes;
                self::assertCount(count($cohort) + 2, $rows);
                self::assertSame(['node-b', 'node-added', 'node-c'], array_column(array_slice($rows, 0, 3), 'nodeId'));
                $byId = array_column($rows, null, 'nodeId');
                self::assertSame($longAlpha, $byId['node-b']['nodeName']);
                self::assertSame($longZulu, $byId['node-added']['nodeName']);
                self::assertSame($longZulu, $byId['node-c']['nodeName']);
                self::assertSame('silent', $byId['node-c']['reportState']);
                self::assertTrue($byId['node-c']['quiesced']);
                self::assertFalse($byId[$cohort[2]]['quiesced']);
                self::assertNull($byId['node-added']['quiesced']);
                self::assertNotNull($oldPending->get());
                unset($pendingReader);
                self::assertNull($oldPending->get());

                $retirements = new ReflectionProperty(ClusterProtectedMode::class, 'diagnosticWork')->getValue($this->coordinator);
                $retiringPending = $retirements->top();
                $releasedBytes = 0;
                for ($turn = 0; $turn < 512 && $retiringPending->valid(); ++$turn) {
                    $loop->tick();
                    $budget = $shares->reduction($loop);
                    $this->coordinator->dispatchSlaveSyncReady(101.0, $budget);
                    $releasedBytes += $budget->usedBytes();
                    self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $budget->usedSteps());
                    self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $budget->usedBytes());
                }
                self::assertFalse($retiringPending->valid());
                self::assertGreaterThan(0, $releasedBytes);
            });
        } finally {
            $server->detachEventLoop();
            $loop->close();
            RtTruthSourceRegistry::unregisterDaemon(HilosClusterNode::RT_COLLECTION);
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
                $this->preparePositionedDecision();
                $setupSteps = PHP_INT_MAX;
                new ReflectionMethod(ClusterProtectedMode::class, 'advanceObservationSetup')->invokeArgs($this->coordinator, [
                    $this->mesh->intent, &$setupSteps, null,
                ]);
                $loop->tick();
                $this->coordinator->dispatchSlaveSyncReady(budget: new RtWorkBudget($remaining));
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
            $alerts = $this->captureProtectedModeAlerts(function () use ($loop): void {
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
                $this->receiveDisable(self::SELF, 'index', null);
                for ($turn = 0; $turn < 12 && $this->mesh->intent->target !== null; ++$turn) {
                    $this->preparePositionedDecision();
                }
                self::assertNull($this->mesh->intent->target);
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
                $this->receiveDisable(self::SELF, $freeze->initiatorAgentType, $freeze->initiatorAgentIndex);
                $loop->tick();
                $this->coordinator->dispatchSlaveSyncReady();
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
            $alerts = $this->captureProtectedModeAlerts(function (Closure $queued) use ($loop): void {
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
            $this->receiveDisable('node-b', 'index', null);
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
        $alerts = $this->captureProtectedModeAlerts(function (): void {
            $this->withDaemonTruthSource(function (): void {
                $phase = StateProtectedModeRuntime::PHASE_VERIFYING;
                $target = new FreezeTarget($phase, StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW, true,
                    ['node-c'], $this->freeze(), new FreezeWindow([], [], null));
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

    public function testEndingTheSessionBeforeItSeesThePhotographKeepsItsOriginalCatchUpDeadline(): void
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
            $this->receiveInput($selected, new FreezeWindowInput($generation, new FreezeWindowInitiator(
                'index', null, false, false, [], new FreezeCircle(0, []), null,
            ), []));
            $this->mesh->disconnect($late);
            $this->coordinator->onFreezeTopicChanged(revoked: true);
            $this->step(102);

            self::assertNull($this->mesh->freezeSession('node-c'));
            self::assertSame($original, $this->catchUpRequests($this->coordinator)['node-c'] ?? null);
            self::assertEquals(new FreezeCircle(0, []), $this->mesh->intent->target->window->circle);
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
            $alerts = $this->captureProtectedModeAlerts(function () use ($role, $loop, $rebound): void {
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
            $this->receiveDisable('node-b', 'index', null);
            $this->report($held, $first, StateProtectedModeRuntime::PHASE_INACTIVE, false);

            $this->receiveEnable('node-b', $this->directWindowData());
            $second = $this->mesh->intent->target->descriptor->freezeId;
            $this->report($held, $second, StateProtectedModeRuntime::PHASE_VERIFYING);
            self::assertSame([], $this->catchUpRequests($this->coordinator));

            $this->mesh->disconnect($held);
            $fresh = $this->mesh->connect('node-b', NodeRole::Slave);
            $this->coordinator->onFreezeSessionReady($fresh);
            $this->receiveDisable('node-b', 'index', null);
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
                $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
                $timeout = Hilos::$env[EnvConstants::HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT]->int();
                $this->coordinator->dispatchSlaveSyncReady($now);
                $generation = $this->mesh->intent->target->descriptor->freezeId;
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
            $alerts = $this->captureProtectedModeAlerts(function () use ($loop, $firstAlreadyWarned): void {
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
        $this->coordinator->dispatchSlaveSyncReady($now);
        $generation = $this->mesh->intent->target->descriptor->freezeId;
        $this->receiveDisable(self::SELF, 'index', null);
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
        $this->preparePositionedDecision();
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
        $this->receiveDisable(self::SELF, 'index', null);
        $this->preparePositionedDecision();
        self::assertNull($this->mesh->intent->target);
        self::assertTrue($this->mesh->intent->allowsRelease($generation));
        $this->mesh->disconnect($held);
        $this->coordinator->onFreezeTopicChanged();
        return $generation;
    }

    /** Advances decision preparation while leaving observations on their own fixture clock. */
    private function preparePositionedDecision(): void
    {
        $steps = PHP_INT_MAX;
        new ReflectionMethod(ClusterProtectedMode::class, 'advanceLeaderChanges')->invokeArgs($this->coordinator, [
            $this->mesh->term, &$steps, null,
        ]);
    }

    public function testMissedBarrierEmailPrecedesTheNewLocalGeneration(): void
    {
        $alerts = $this->captureProtectedModeAlerts(function (): void {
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
        $this->receiveDisable('node-b', 'index', null);
        $this->report($held, $first, StateProtectedModeRuntime::PHASE_INACTIVE, false);

        $this->coordinator->attachSlaveSyncEventLoop($loop);
        $this->receiveEnable('node-b', $this->directWindowData());
        $timeout = Hilos::$env[EnvConstants::HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT]->int();
        // Stage both rounds on the observation clock, with both native deadlines already due to libevent.
        $deadline = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND - $timeout - 4;
        $this->coordinator->dispatchSlaveSyncReady($deadline - $timeout);
        $second = $this->mesh->intent->target->descriptor->freezeId;
        self::assertNotSame($first, $second);
        $timer = $this->catchUpTimer();
        self::assertSame($deadline, $timer->getDeadline());

        $this->receiveDisable('node-b', 'index', null);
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
        $this->coordinator->dispatchSlaveSyncReady($deadline + 3);
        $third = $this->mesh->intent->target->descriptor->freezeId;
        self::assertNotSame($second, $third);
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
     * @param ?FreezeDispatchBudget $budget Shared allowance for worker and reduction work
     * @param int $turns Maximum passes allowed for finite cursor work
     */
    private function drainNative(EventLoop $loop, ?float $now = null, ?FreezeDispatchBudget $budget = null, int $turns = 20): void
    {
        for ($pass = 0; $pass < $turns; ++$pass) {
            $loop->tick();
            $this->coordinator->dispatchSlaveSyncReady($now, $budget?->reduction($loop));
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
    private function captureProtectedModeAlerts(callable $work, string $recipients = 'ops@example.com'): array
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

    #[TestWith(['pending'], 'another node confirmed')]
    #[TestWith(['link'], 'a peer link changed')]
    #[TestWith(['term'], 'the authority term changed')]
    #[TestWith(['role'], 'this node lost eligibility')]
    public function testUnsentWatchdogReminderRechecksTheCurrentBarrier(string $change): void
    {
        $loop = new EventLoop();
        $watchdog = new ProtectedModeWatchdog();
        $recipients = ['ops@example.com', 'backup-ops@example.com'];
        $leader = true;
        $term = $this->mesh->term;
        $leadership = $this->createMockForIntersectionOfInterfaces([Leadership::class, LeadershipTerm::class]);
        $leadership->method('amLeader')->willReturnCallback(static function () use (&$leader): bool { return $leader; });
        $leadership->method('term')->willReturnCallback(static function () use (&$term): int { return $term; });
        Hilos::$cluster->registerLeadership($leadership);
        Hilos::$cluster->registerProtectedMode($this->coordinator);
        $watchdog->attachEventLoop(
            $loop,
            static fn (): bool => Hilos::$cluster->amLeader(),
            static fn () => null,
            static function (): Generator { yield 0; },
        );
        $wake = $watchdog->noteChanged(...);
        $this->coordinator->setChangeWake($wake);
        try {
            $alerts = $this->captureProtectedModeAlerts(function (Closure $queued) use ($loop, $watchdog, $change, &$leader, &$term): void {
                $this->withDaemonTruthSource(function () use ($loop, $watchdog, $change, &$leader, &$term, $queued): void {
                    $this->promote(['node-b', 'node-c', 'node-d']);
                    $this->receiveEnable('node-b', $this->directWindowData());
                    $generation = $this->mesh->intent->target->descriptor->freezeId;
                    self::assertSame(['node-b', 'node-c', 'node-d'], $this->coordinator->pendingNodeIds());

                    $wall = (float)time();
                    $mono = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
                    $advance = static function (float $offset, int $steps = FreezeDispatchBudget::STEPS) use ($watchdog, $loop, $wall, $mono): void {
                        $loop->tick();
                        $allowance = new RtWorkBudget($steps, $steps === 0 ? 0 : FreezeDispatchBudget::BYTES);
                        $watchdog->dispatchReady($wall + $offset, $mono + $offset, $allowance);
                    };
                    $drain = static function (float $offset) use ($watchdog, $advance): void {
                        for ($turn = 0; $turn < 128 && $watchdog->hasReadyWork(); ++$turn) {
                            $advance($offset);
                        }
                        self::assertFalse($watchdog->hasReadyWork());
                    };
                    $deadline = new ReflectionProperty($watchdog, 'reminderDeadline');
                    $timer = new ReflectionProperty($watchdog, 'timer')->getValue($watchdog);
                    $drain(0);
                    $quiesceDue = $timer->getDeadline() - $mono;
                    $watchdog->noteChanged();
                    $drain($quiesceDue);
                    self::assertSame(2, $queued());
                    $reminderDue = $deadline->getValue($watchdog) - $mono;
                    $beforeHandoff = new ReflectionProperty($watchdog, 'reminder');
                    $watchdog->noteChanged();
                    for ($turn = 0; $turn < 128 && !($beforeHandoff->getValue($watchdog)?->valid()
                        && $beforeHandoff->getValue($watchdog)->current() === null); ++$turn) {
                        $advance($reminderDue, 1);
                    }
                    self::assertTrue($beforeHandoff->getValue($watchdog)?->valid());
                    self::assertNull($beforeHandoff->getValue($watchdog)->current());
                    $advance($reminderDue, 0);
                    self::assertSame(2, $queued());
                    self::assertSame($mono + $reminderDue, $deadline->getValue($watchdog));

                    match ($change) {
                        'pending' => $this->report($this->mesh->freezeSession('node-b'), $generation, StateProtectedModeRuntime::PHASE_VERIFYING),
                        'link' => $this->coordinator->onFreezeTopicChanged(revoked: true),
                        'term' => ++$term,
                        'role' => $leader = false,
                    };
                    $watchdog->noteChanged();
                    $advance($reminderDue, 1);
                    self::assertSame(2, $queued(), 'The obsolete handoff is never reached');
                    self::assertSame($mono + $reminderDue, $deadline->getValue($watchdog));
                    if ($change === 'role') {
                        self::assertFalse($watchdog->hasReadyWork());
                        $leader = true;
                    }
                    if ($change !== 'pending') {
                        $this->report($this->mesh->freezeSession('node-b'), $generation, StateProtectedModeRuntime::PHASE_VERIFYING);
                    }
                    self::assertSame(['node-c', 'node-d'], $this->coordinator->pendingNodeIds());

                    $watchdog->noteChanged();
                    for ($turn = 0; $turn < 128 && $queued() === 2; ++$turn) {
                        $advance($reminderDue, 1);
                    }
                    self::assertSame(3, $queued(), 'The original deadline now issues the freshly prepared reminder');

                    $this->report($this->mesh->freezeSession('node-c'), $generation, StateProtectedModeRuntime::PHASE_VERIFYING);
                    self::assertSame(['node-d'], $this->coordinator->pendingNodeIds());
                    $leader = false;
                    $watchdog->noteChanged();
                    $drain($reminderDue);
                    self::assertSame(4, $queued());
                });
            }, implode(',', $recipients));
        } finally {
            $this->coordinator->removeChangeWake($wake);
            $watchdog->detachEventLoop();
            $loop->close();
        }
        self::assertSame([...$recipients, ...$recipients], array_column($alerts, 'to'));
        foreach (array_slice($alerts, 2) as $alert) {
            self::assertTrue($alert['params'][ProtectedModeStuckMailTemplate::PARAM_STILL]);
            self::assertSame(
                'these nodes never confirmed the freeze: node-c, node-d',
                $alert['params'][ProtectedModeStuckMailTemplate::PARAM_PROBLEM],
            );
        }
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

    public function testInitiatorFollowerKeepsItsProgressMarkWhileTheLeaderIsUnreachable(): void
    {
        $this->withDaemonTruthSource(function (): void {
            $freeze = $this->freeze();
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $view->actions->enterActivating($freeze, null);
            $view->actions->enterActive();
            $this->coordinator->requestProgress(new ProtectedModeProgressSignalData('backup', 0, $freeze->freezeId));

            self::assertEquals(new FreezeProgress(1, null), $this->mesh->windowInput?->initiator?->progress);
            self::assertSame([], $this->mesh->calls);
        });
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
        $this->coordinator->requestProgress($this->progressData());

        $this->assertNull(Hilos::$rt?->hilosProtectedModeRuntime?->progressAt);
    }

    public function testACircleOfferedUnderNoFreezeWithNoKnownLeaderIsDropped(): void
    {
        // Run without the truth source on purpose: reaching the row here would throw.
        $this->coordinator->requestCircle($this->circleData());

        $this->assertSame([], Hilos::$rt?->hilosProtectedModeRuntime?->circleSessionTokenHashes);
        $this->assertSame([], $this->mesh->calls);
    }

    public function testSlaveInitiatorAddressesEnableAndDisableAndPublishesItsWindowInput(): void
    {
        $server = $this->usePlacementPeerMesh();
        $leader = $this->protectedModePeerLink($server, 'leader', NodeRole::Master);
        $other = $this->protectedModePeerLink($server, 'other', NodeRole::Master);
        socket_write($leader[1], $this->peerSession->lines($leader[0],
            PeerTestMembership::snapshot(leadership: new MembershipLeadershipClaim(1, true), master: 'leader')));
        $leader[0]->read();
        $this->protectedModePeerFrames($leader);
        $this->protectedModePeerFrames($other);
        $this->assertSame('leader', Hilos::$cluster->leadership()->leaderId());
        $this->assertSame('leader', $server->leaderNodeId());

        $this->coordinator->requestEnable($this->enableDataFrom(self::SELF));
        $this->coordinator->requestDisable($this->disableData());
        $freeze = $this->freeze();
        $this->withDaemonTruthSource(function () use ($freeze): void {
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterActivating($freeze, null);
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterActive();
            $this->coordinator->requestProgress(new ProtectedModeProgressSignalData('backup', 0, $freeze->freezeId));
        });

        $frames = $this->protectedModePeerFrames($leader);
        $this->assertSame([
            PeerProtectedModeEnableDTO::MESSAGE_TYPE,
            PeerProtectedModeDisableDTO::MESSAGE_TYPE,
            PeerFreezePartDTO::MESSAGE_TYPE,
        ], array_map(static fn (PeerDTO $frame): string => $frame->getType(), $frames));
        $this->assertSame(self::SELF, $frames[0]->data->initiatorNodeId);
        $this->assertSame('backup', $frames[0]->data->initiatorAgentType);
        $this->assertSame(0, $frames[0]->data->initiatorAgentIndex);
        $this->assertSame('backup', $frames[1]->data->initiatorAgentType);
        $this->assertSame(0, $frames[1]->data->initiatorAgentIndex);
        $part = $frames[2];
        $change = PeerFreezeWireFixture::publication($part, $part->bytes());
        self::assertSame('backup', $change->change->value->initiator->agentType);
        self::assertSame(0, $change->change->value->initiator->agentIndex);
        $otherFrames = $this->protectedModePeerFrames($other);
        self::assertCount(1, $otherFrames);
        self::assertInstanceOf(PeerFreezePartDTO::class, $otherFrames[0]);

        $this->withDaemonTruthSource(function () use ($leader, $other): void {
            $target = $this->target(
                $this->freeze(), StateProtectedModeRuntime::PHASE_ACTIVE, closed: true,
            );
            $picture = new FreezePicture(new FreezeIntent(1, $target, [], []), null);
            $part = new PeerFreezePartDTO(1, PeerFreezePartDTO::SNAPSHOT, 0, true, base64_encode($picture->toJson()));
            socket_write($leader[1], $this->peerSession->lines($leader[0], $part));
            $leader[0]->read();
            $this->step();
            $this->coordinator->onRosterStopped();
            $this->step();
            $this->protectedModePeerFrames($leader);
            $this->protectedModePeerFrames($other);

            $this->coordinator->requestVerify(new ProtectedModeVerifySignalData('backup', 0, $target->descriptor->freezeId));
            $frames = $this->protectedModePeerFrames($leader);
            self::assertCount(1, $frames);
            self::assertInstanceOf(PeerFreezePartDTO::class, $frames[0]);
            $change = PeerFreezeWireFixture::publication($frames[0], $frames[0]->bytes());
            self::assertTrue($change->change->value->initiator->verify);
            self::assertSame('backup', $change->change->value->initiator->agentType);
            self::assertSame(0, $change->change->value->initiator->agentIndex);
        });
        $otherFrames = $this->protectedModePeerFrames($other);
        self::assertCount(1, $otherFrames);
        self::assertInstanceOf(PeerFreezePartDTO::class, $otherFrames[0]);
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
            PeerTestMembership::snapshot(leadership: new MembershipLeadershipClaim(1, true), master: 'old')));
        $old[0]->read();
        $this->assertSame('old', $server->leaderNodeId());
        socket_write($next[1], $this->peerSession->lines($next[0],
            PeerTestMembership::snapshot(leadership: new MembershipLeadershipClaim(0, false), master: 'next')));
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
            PeerTestMembership::snapshot(leadership: new MembershipLeadershipClaim(1, true), master: 'leader')));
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
        $this->freezeRow = StateProtectedModeRuntime::create();
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, $this->freezeRow);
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
    public ?FreezeWindowInput $windowInput {
        get => $this->topic->localWindowInput();
    }
    public ?Closure $windowChanged = null;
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

    private ?PeerServer $wireSource = null;
    private readonly FreezeTopic $topic;
    /** @var ?Closure(FreezeIntent): void Observer called inside the publisher fan-out */
    private ?Closure $onIntentPublication = null;
    private int $sessionNumber = 0;

    public function __construct(private readonly PeerServer $server)
    {
        $this->location = AgentLocation::onNode('node-b');
        $this->pictures = new WeakMap();
        $mesh = WeakReference::create($this);
        $this->topic = new FreezeTopic(
            static fn (PeerNodeSession $held): bool => $mesh->get()?->freezeSession($held->nodeId) === $held,
            static function (PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame) use ($mesh): bool {
                if ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof FreezeChange
                    && $frame->change->value instanceof FreezeIntent) {
                    $mesh->get()?->onIntentPublication?->__invoke($frame->change->value);
                }
                return true;
            },
        );
    }

    /**
     * @param PeerNodeSession $held Actual recipient for the publisher fixture
     * @param Closure(FreezeIntent): void $observer Visitor called while the sender still owns the publication stack
     */
    public function observeIntentPublication(PeerNodeSession $held, Closure $observer): void
    {
        $this->topic->subscribe($held);
        $this->onIntentPublication = $observer;
    }

    public function connect(string $nodeId, NodeRole $role): PeerNodeSession
    {
        $held = new PeerNodeSession($this->server, $nodeId, 'session-' . ++$this->sessionNumber, 'start', static function (): void {});
        new ReflectionProperty(PeerNodeSession::class, 'identity')->setValue($held, NodeIdentity::of($nodeId, $nodeId, $role, []));
        return $this->sessions[$nodeId] = $held;
    }

    public function followWire(PeerServer $peers, PeerNodeSession $leader): void
    {
        $this->wireSource = $peers;
        $this->leader = $leader->nodeId;
        $this->sessions[$leader->nodeId] = $leader;
    }

    public function disconnect(PeerNodeSession $held): void
    {
        if (($this->sessions[$held->nodeId] ?? null) === $held) {
            unset($this->sessions[$held->nodeId]);
        }
    }

    public function receive(
        PeerNodeSession $held,
        ?FreezeIntent $intent,
        ?FreezeApplied $applied = null,
        ?FreezeWindowInput $input = null,
    ): void {
        $this->pictures[$held] = new FreezePicture($intent, $applied, $input);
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

    /** @return iterable<string> Working fixture sessions as of entry */
    public function freezeEntryCandidates(Closure $retire): iterable
    {
        return $this->visitWorkingEntries($this->hasWorkingWriter ? $this->sessions : []);
    }

    /**
     * @param array<string, PeerNodeSession> $sessions Working fixture sessions captured at entry
     * @return Generator<int, string> Original fixture slots in admission order
     */
    private function visitWorkingEntries(array $sessions): Generator
    {
        foreach ($sessions as $held) {
            ++$this->workingSessionReads;
            yield $held->nodeId;
        }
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
        return ($this->sessions[$held->nodeId] ?? null) === $held
            ? ($this->wireSource?->freezePicture($held) ?? $this->pictures[$held] ?? null)
            : null;
    }

    public function publishFreezeIntent(?FreezeIntent $intent, ?Closure $onAccepted = null): void
    {
        $this->intent = $intent;
        $this->topic->publishIntent($intent, $onAccepted);
    }

    public function publishFreezeApplied(?FreezeApplied $applied): void
    {
        $this->applied = $applied;
    }

    public function localStart(): string
    {
        return $this->server->localStart();
    }

    public function localFreezeWindowInput(): ?FreezeWindowInput
    {
        return $this->windowInput;
    }

    public function retainLocalFreezeWindowInput(?FreezeWindowInput $input): void
    {
        $this->topic->retainLocalWindowInput($input);
        $this->windowChanged?->__invoke();
    }

    public function hasPositionedFreezeIntent(PeerNodeSession $held, FreezeIntent $intent): bool
    {
        return $this->positioned && $this->intent === $intent && $this->freezeSession($held->nodeId) === $held;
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

    /** @var ?Closure(?Closure, ?Closure): void Fixture holding a terminal write at the executor */
    public ?Closure $writeInactive = null;

    public ?Closure $onAnnouncePass = null;

    /** @var ?Closure(FreezeWindowNotification): void Fixture queue for a deferred addressed notice */
    public ?Closure $onWindowNotice = null;

    /** @var list<string> Sessions that received a first admission notice */
    public array $windowSessionNotices = [];
    public ?Closure $onFinishVerifying = null;

    /** @var bool Whether a case will deliver the local barrier's result explicitly */
    public bool $delayDatabase = false;

    /** @var list<Closure(ReHydrateVerdict): void> Local barrier continuations in request order */
    public array $databaseContinuations = [];

    public ?ProtectedModeQuiesceData $freeze = null;

    public ?string $readyFreezeId = null;

    public function bootstrapFreezeId(string $freezeId): void
    {
        if (Hilos::$rt?->hilosProtectedModeRuntime?->freezeId !== null) {
            return;
        }
        $this->calls[] = 'bootstrapFreezeId';
        Hilos::$rt?->hilosProtectedModeRuntime?->actions->bootstrapFreezeId($freezeId);
    }

    /** @param ?LocalFreezeState $target Locally earned freeze state */
    public function importLocalFreeze(?LocalFreezeState $target, ?RtPreparedDraft $prepared = null): void
    {
        $this->calls[] = 'importLocalFreeze';
        Hilos::$rt?->hilosProtectedModeRuntime?->actions->importLocalFreeze($target, $prepared);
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
        ?RtPreparedDraft $prepared = null,
    ): void {
        $this->calls[] = 'enterActivating';
        $this->activatingAcceptKey = $initiatorAcceptKey;
        $this->activatingSessionTokenHash = $freeze->initiatorSessionTokenHash;
        $this->freeze = $freeze;
        if ($this->applyRuntime) {
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterActivating($freeze, $initiatorAcceptKey, $prepared);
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

    /** @param bool $deferCircleAccess Withhold the clustered circle hashes until the roster returns */
    public function enterVerifying(bool $deferCircleAccess = false): void
    {
        $this->calls[] = 'enterVerifying';
        if ($this->applyRuntime) {
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerifying($deferCircleAccess);
        }
        $this->onVerifying?->__invoke();
    }

    /** Records a roster replay after the direct phase was imported. */
    public function resumeStoppedRoster(): void
    {
        $this->calls[] = 'resumeStoppedRoster';
    }

    public function finishVerifying(?FreezeWindowNotification $notification = null): void
    {
        $this->calls[] = $notification?->sessionTokenHash === null ? 'finishVerifying' : 'notifyWindowSession';
        if ($notification !== null && $this->onWindowNotice !== null) {
            ($this->onWindowNotice)($notification);
        } elseif ($notification?->sessionTokenHash !== null) {
            $this->windowSessionNotices[] = $notification->sessionTokenHash;
        }
    }

    public function announcePassIssued(): void
    {
        $this->calls[] = 'announcePassIssued';
        $this->onAnnouncePass?->__invoke();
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
        if ($this->writeInactive !== null) {
            ($this->writeInactive)($canLift, $onApplied);
        } elseif ($this->applyRuntime) {
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterInactive($canLift, $onApplied);
        } elseif ($canLift === null || $canLift()) {
            $onApplied?->__invoke();
        }
    }

    public function finishLift(): void
    {
        $this->calls[] = 'finishLift';
    }

    public function notifyInitiatorReady(?string $freezeId = null): void
    {
        $this->calls[] = 'notifyInitiatorReady';
        $this->readyFreezeId = $freezeId;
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

    public function deliverProtectedModeReady(string $agentType, ?string $agentIndex, ?string $freezeId): void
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

/** Real browser admission and the master's ordinary FIFO, with the worker wire observed at enqueue. */
final class ClusterWindowDelivery
{
    public readonly DeliveryTestManager $manager;

    /** @var list<string> Exact connection keys carried by the worker frames */
    public array $reassessed = [];

    private readonly DeliveryTestServer $server;

    private readonly EventLoop $loop;

    private readonly ?SignalRouter $previousRouter;

    /** @var array<string, array{DeliveryTestClient, Socket}> Observed browser transports */
    private array $tabs = [];

    public function __construct(WorkerServer $workers)
    {
        $this->previousRouter = Hilos::$sr;
        $this->manager = new DeliveryTestManager();
        $this->server = new DeliveryTestServer();
        $this->manager->registerServer($this->server);
        $this->manager->registerServer($workers);
        $this->loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->manager, $this->loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->manager);
    }

    public function connect(string $session): DeliveryTestClient
    {
        TestCase::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        [$socket, $peer] = $sockets;
        $tab = new DeliveryTestClient($socket);
        new ReflectionProperty(WebSocketClient::class, 'sessionTokenHashValue')->setValue($tab, $session);
        $this->server->attach($tab);
        $this->tabs[$tab->acceptKey] = [$tab, $peer];
        return $tab;
    }

    /** @param DeliveryTestClient $tab Original tab leaving the actual server roster */
    public function drop(DeliveryTestClient $tab): void
    {
        $this->server->dropClient($tab);
    }

    public function dispatch(): void
    {
        new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);
    }

    public function loop(): EventLoop
    {
        return $this->loop;
    }

    /** @param list<DeliveryTestClient> $tabs Original session tabs in roster order */
    public function pauseAfterNextFrame(array $tabs): DeliveryTestClient
    {
        $owner = SignalDispatcherFixture::owner($this->manager);
        $active = $owner->retainedState()?->active;
        TestCase::assertNotNull($active);
        foreach ($tabs as $tab) {
            if ($tab->prepared !== []) {
                continue;
            }
            for ($step = 0; $step < 16 && $tab->prepared === []; ++$step) {
                $owner->runSignalPortion($active, 1);
            }
            TestCase::assertCount(1, $tab->prepared);
            TestCase::assertNotContains($tab->acceptKey, $this->reassessed);
            return $tab;
        }
        TestCase::fail('The ordinary portion left no browser frame pending.');
    }

    public function recordWorkerDelivery(string $json): void
    {
        $frame = WorkerDTO::factoryWorkerDTO($json);
        if ($frame instanceof WorkerPageAccessReassessConnectionsMessageDTO) {
            foreach ($frame->acceptKeys as $acceptKey) {
                TestCase::assertArrayHasKey($acceptKey, $this->tabs);
                $tab = $this->tabs[$acceptKey][0];
                TestCase::assertNotEmpty($tab->prepared);
                $notice = json_decode($tab->prepared[array_key_last($tab->prepared)]->json, true);
                TestCase::assertSame(SignalTypeConstants::PROTECTED_MODE, $notice['type']);
                TestCase::assertFalse($notice['data']['active']);
                $this->reassessed[] = $acceptKey;
            }
        }
    }

    public function close(): void
    {
        new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->manager);
        $this->loop->close();
        foreach ($this->tabs as [$tab, $peer]) {
            $tab->close();
            socket_close($peer);
        }
        Hilos::$sr = $this->previousRouter;
    }
}
