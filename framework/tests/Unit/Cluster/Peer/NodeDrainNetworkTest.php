<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Admission\NodeWorkReadiness;
use Hilos\Cluster\BrowserEntrance;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\ClusterLeaderCommandEnd;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\RtSyncSink;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\MoveEnd;
use Hilos\Cluster\Placement\NodeDrainControl;
use Hilos\Cluster\Placement\NodeDrainEntry;
use Hilos\Cluster\Placement\NodeDrainReport;
use Hilos\Cluster\Placement\NodeDrainSource;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Cluster\Placement\NodePlacementModeRefusal;
use Hilos\Cluster\Placement\NodePlacementModeResult;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Cluster\Placement\NodeUncordonOutcome;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Hilos;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Tests\Unit\Cluster\Placement\ControlTestLeadership;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementExecutor;
use Hilos\Tests\Unit\Cluster\Placement\MoveRuleTestHilos;
use Hilos\TruthSource\RtNodeSourceMap;
use Hilos\TruthSource\RtReplicaOriginMap;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** Real peer handlers with a manual request clock and separate source processes. */
final class NodeDrainNetworkTest extends TestCase
{
    private string $previousApp;

    /** @var array<string, FakePlacementExecutor> Local workers on the scripted nodes */
    private array $executors = [];

    private ScriptedPeerNetwork $network;
    private ScriptedPeerPipe $pipe;
    private ScriptedPeerPipe $firstTarget;
    private ScriptedPeerPipe $nextTarget;
    private string $root;
    private int $nowMs = 1_798_000_000_000;

    /** @var ?Closure(): void Runs once when the leader next takes its request clock */
    private ?Closure $onLeaderRequestClock = null;

    /** @var list<NodeDrainReport> Answers in callback order */
    private array $reports = [];

    protected function setUp(): void
    {
        $this->previousApp = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, MoveRuleTestHilos::class);
        $this->root = (string)tempnam(sys_get_temp_dir(), 'hilos-node-drain');
        unlink($this->root);
        $this->network = new ScriptedPeerNetwork();
        $this->add('a', NodeRole::Master);
        $this->add('s', NodeRole::Slave);
        $this->pipe = $this->network->link('s', 'a');
        $this->network->run();
    }

    protected function tearDown(): void
    {
        try {
            $this->network->close();
        } finally {
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
            foreach (array_keys($this->executors) as $id) {
                $directory = $this->root . '/' . $id;
                array_map(unlink(...), glob($directory . '/*') ?: []);
                rmdir($directory);
            }
            rmdir($this->root);
        }
    }

    public function testLocalBeginAndReadUseThePublishedModeEvenWithoutAConnection(): void
    {
        $this->pipe->cut();
        $this->network->run();
        $this->network->within('a', function (): void {
            $control = Hilos::$cluster->nodeDrainControl();
            Hilos::$cluster->placementModeControl()->change('a', NodePlacementMode::Blocked, static function (NodePlacementModeOutcome $mode): void {
                self::assertSame(NodePlacementModeResult::Applied, $mode->result);
            });
            $control->status('a', $this->answer(...));
            self::assertSame('blocked', $this->reports[0]->mode);
            $control->request('a', $this->answer(...));
            $control->status('a', $this->answer(...));
            self::assertCount(3, $this->reports);
            self::assertSame('none', $this->reports[0]->status);
            self::assertSame('in_progress', $this->reports[1]->status);
            self::assertSame($this->network->server('a')->localStart(), $this->reports[1]->start);
            self::assertSame(1, $this->reports[1]->version);
            self::assertEquals($this->reports[1], $this->reports[2]);
            Hilos::$cluster->registerLocalPlacementMode(new NodePlacementModeState(NodePlacementMode::Blocked, 2));
            $control->status('a', $this->answer(...), $this->reports[1]->start, 1);
            $control->status('a', $this->answer(...));
            self::assertSame('unknown', $this->reports[3]->status);
            self::assertSame(2, $this->reports[3]->revision);
            self::assertSame('none', $this->reports[4]->status);
        });
    }

    public function testRemoteBlockPrecedesBeginAndRepeatsOnlyReadTheRecord(): void
    {
        $this->advance(3);
        $this->placeOnSource('plain');
        self::assertSame([['plain', null]], $this->executors['s']->executed);
        $this->network->within('s', function (): void {
            Hilos::$cluster->nodeDrainControl()->request('s', $this->answer(...));
        });
        self::assertSame('not_leader', $this->reports[0]->reason);
        $this->network->within('a', function (): void {
            $control = Hilos::$cluster->nodeDrainControl();
            $control->request('s', $this->answer(...));
            $control->request('s', $this->answer(...));
        });
        self::assertCount(1, $this->reports);
        $this->network->run();
        self::assertCount(3, $this->reports);
        $first = $this->reports[1];
        self::assertSame('in_progress', $first->status);
        self::assertSame($this->network->server('s')->localStart(), $first->start);
        self::assertSame('blocked', $first->mode);
        self::assertTrue($first->confirmed);
        self::assertSame(1, $first->revision);
        self::assertSame(1, $first->version);
        self::assertSame([null, null, null, null], [$first->total, $first->moved, $first->remaining, $first->withdrawn]);
        self::assertSame($first, $this->reports[2]);
        $this->network->within('a', function () use ($first): void {
            $control = Hilos::$cluster->nodeDrainControl();
            $control->status('s', $this->answer(...), $first->start, $first->revision);
            $control->request('s', $this->answer(...));
        });
        $this->network->run();
        self::assertCount(3, $this->reports);
        $this->network->within('s', function (): void {
            $source = $this->drainSource();
            $source->advance(8);
            $source->advance(8);
        });
        $this->network->run();
        self::assertCount(5, $this->reports);
        $read = $this->reports[3];
        self::assertSame([$first->start, $first->revision, 'in_progress'], [$read->start, $read->revision, $read->status]);
        self::assertSame([1, 0, ['plain'], []], [$read->total, $read->moved, array_column($read->remaining, 'agentType'), $read->withdrawn]);
        self::assertEquals($read, $this->reports[4]);
        self::assertSame(['blocked', 'begin', 'read', 'read'], $this->operations());
    }

    public function testLossOfQuorumBeforeNumberingKeepsTheProofOfRefusal(): void
    {
        $leader = new ControlTestLeadership(1);
        $this->network->within('a', fn () => Hilos::$cluster->registerLeadership($leader));
        $this->advance(1);
        $this->onLeaderRequestClock = static function () use ($leader): void {
            $leader->quorum = false;
        };
        $this->network->within('a', fn () => Hilos::$cluster->nodeDrainControl()->request('s', $this->answer(...)));
        $this->network->run();
        self::assertFalse($leader->quorum);
        self::assertSame([], $this->operations());
        self::assertCount(1, $this->reports);
        $report = $this->reports[0];
        self::assertSame(['refused', 'no_quorum', 'open', true], [$report->status, $report->reason, $report->mode, $report->confirmed]);

        $leader->quorum = true;
        $this->network->within('a', static function (): void {
            Hilos::$cluster->placementModeControl()->change('s', NodePlacementMode::Blocked, static function (NodePlacementModeOutcome $mode): void {
                self::assertSame(NodePlacementModeResult::Applied, $mode->result);
            });
        });
        $this->network->run();
        $this->onLeaderRequestClock = static function () use ($leader): void {
            $leader->quorum = false;
        };
        $outcomes = [];
        $this->network->within('a', function () use ($leader, &$outcomes): void {
            $server = $this->network->server('a');
            $begin = new PeerNodeDrainDTO($leader->term(), $server->drainStart('s'), 1, PeerNodeDrainDTO::BEGIN);
            $server->requestDrain('s', $begin, static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                $outcomes[] = $outcome->outcome;
            }, $leader->hasQuorum(...));
        });
        $this->network->run();
        self::assertSame([DeliveryOutcome::NotDelivered], $outcomes);
        self::assertSame(['blocked'], $this->operations());
        $leader->quorum = true;
        $this->advance(1);
        self::assertSame('none', $this->progressOf('a')->status);
    }

    public function testAReadAcceptedDuringCollectionExpiresBeforeTheSourceBuildsItsPage(): void
    {
        $this->advance(3);
        $this->placeOnSource('plain');
        $this->beginDrain();
        $key = $this->reports[0];
        $outcomes = [];
        $this->network->within('a', function () use ($key, &$outcomes): void {
            $server = $this->network->server('a');
            $leader = Hilos::$cluster->leadership();
            $read = new PeerNodeDrainDTO($leader->term(), $key->start, $key->revision, PeerNodeDrainDTO::READ);
            $server->requestDrain('s', $read, static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                $outcomes[] = $outcome->outcome;
            }, $leader->hasQuorum(...));
        });
        $this->network->run();
        self::assertSame(['blocked', 'begin', 'read'], $this->operations());
        self::assertSame([], $outcomes);
        $line = array_find($this->pipe->deliveredFrames('a'), static function (string $line): bool {
            $fields = json_decode($line, true);
            return $fields[PeerDTO::TYPE] === PeerNodeDrainDTO::MESSAGE_TYPE
                && $fields[PeerNodeDrainDTO::FIELD_ACTION] === PeerNodeDrainDTO::READ;
        });
        $wire = PeerRequestWire::envelopeOf(json_decode($line, true));
        $source = $this->drainSource();
        self::assertTrue($source->collecting());
        self::assertCount(1, new ReflectionProperty(NodeDrainSource::class, 'reads')->getValue($source));
        $pages = 0;
        new ReflectionProperty(NodeDrainSource::class, 'nowNs')->setValue($source, static function () use (&$pages): int {
            return ++$pages;
        });
        $this->nowMs = $wire->deadlineAtMs + 1;
        $this->network->within('s', static fn () => $source->advance(8));
        $this->network->run();
        self::assertSame(0, $pages);
        self::assertSame([DeliveryOutcome::Expired], $outcomes);
        self::assertCount(0, $this->network->server('s')->placementModeSession('a')->deferredReplies);
        $status = $this->progressOf('a', $key);
        self::assertGreaterThan(0, $pages);
        self::assertSame(['in_progress', 1], [$status->status, $status->total]);
    }

    public function testAnEndedSessionWithdrawsItsWaitingReadBeforeCollectionReleasesIt(): void
    {
        $this->advance(3);
        $this->placeOnSource('plain');
        $this->beginDrain();
        $this->network->within('a', fn () => Hilos::$cluster->nodeDrainControl()->status('s', $this->answer(...)));
        $this->network->run();
        self::assertSame(['blocked', 'begin', 'read'], $this->operations());
        $source = $this->drainSource();
        $session = $this->network->server('s')->placementModeSession('a');
        self::assertCount(1, new ReflectionProperty(NodeDrainSource::class, 'reads')->getValue($source));
        $this->network->within('s', static function () use ($source): void {
            while ($source->collecting()) {
                self::assertSame(0, $source->advance(1));
            }
        });
        $this->pipe->cut();
        $this->network->run();
        $this->network->outlast('s', 'a');
        $this->network->run();
        self::assertCount(0, $session->deferredReplies);
        self::assertSame(1, $this->network->within('s', static fn () => $source->advance(1)));
    }

    public function testLostBeginAnswerIsReadBackOnceAndTheLateAnswerCannotSettleItAgain(): void
    {
        $receiver = $this->pipe->endFor('s');
        $record = $receiver->onFrameRead;
        $receiver->onFrameRead = function (string $line) use ($record): void {
            $record($line);
            if (ScriptedPeerTransport::frameType($line) === PeerNodeDrainDTO::MESSAGE_TYPE
                && json_decode($line, true)[PeerNodeDrainDTO::FIELD_ACTION] === PeerNodeDrainDTO::BEGIN) {
                $this->pipe->hold('s');
            }
        };
        $this->network->within('a', fn () => Hilos::$cluster->nodeDrainControl()->request('s', $this->answer(...)));
        $this->network->run();
        self::assertSame([], $this->reports);
        self::assertSame(['blocked', 'begin'], $this->operations());
        self::assertStringContainsString(PeerNodeDrainStatusDTO::MESSAGE_TYPE, $this->pipe->endFor('a')->heldInput());

        $this->nowMs += 1_000_000;
        $this->network->run();
        // Expiry delivers the callback after the socket pass. Its new read leaves on the next pass.
        $this->network->run();
        self::assertSame(['blocked', 'begin', 'read'], $this->operations());
        self::assertSame([], $this->reports);
        $this->pipe->release('s');
        $this->network->run();
        self::assertCount(1, $this->reports);
        self::assertSame('in_progress', $this->reports[0]->status);
        self::assertSame(1, $this->reports[0]->version);

        $this->pipe->cut();
        $this->network->run();
        $this->pipe = $this->network->link('s', 'a');
        $this->network->run();
        $this->network->within('a', fn () => Hilos::$cluster->nodeDrainControl()->status('s', $this->answer(...)));
        $this->network->run();
        self::assertEquals($this->reports[0], $this->reports[1]);
        self::assertSame(['read'], $this->operations());
    }

    public function testTheRemoteHolderAddsItsOrdersAndRefusesOnlyTheBusyStop(): void
    {
        $this->advance(3);
        $this->placeOnSource('busy');
        $this->placeOnSource('plain');
        self::assertSame([['busy', null], ['plain', null]], $this->executors['s']->executed);
        $this->executors['s']->busyUntilMs = 321;
        $this->network->within('a', fn () => Hilos::$cluster->nodeDrainControl()->request('s', $this->answer(...)));
        $this->network->run();
        for ($turn = 0; $turn < 12 && count(array_keys($this->operations(), 'put', true)) < 2; ++$turn) {
            $this->advance(1);
        }
        self::assertSame(['blocked', 'begin', 'read', 'put', 'put'], $this->operations());
        $this->executors['s']->busyUntilMs = null;
        $this->advance(6);
        self::assertSame([['plain', null]], $this->executors['s']->revoked);
        self::assertSame([['plain', null]], $this->executors['a']->executed);
        $this->network->within('a', static function (): void {
            $placement = Hilos::$cluster->placement();
            $placement->noteAgentStarted('plain', null, placementId: $placement->localPlacementId('plain'));
        });
        $this->advance(6);
        $this->network->within('a', fn () => Hilos::$cluster->nodeDrainControl()->status('s', $this->answer(...)));
        $this->network->run();
        $report = $this->reports[1];
        self::assertSame(['partial', 2, 1], [$report->status, $report->total, $report->moved]);
        self::assertSame(['busy'], array_column($report->remaining, 'reason'));
        self::assertSame(321, $report->remaining[0]->busyUntilMs);
        self::assertSame(['blocked', 'begin', 'read', 'put', 'put', 'put', 'put', 'finish', 'read'], $this->operations());
    }

    /** A failed earlier move returns another worker after the source confirms moving. */
    public function testALateReturnRequiresAnotherMovingConfirmationBeforeTheRemoteStop(): void
    {
        $before = $this->startDrainWhileOwnerWaitsOnDestination();
        $after = $this->returnOwner();
        self::assertSame([$before->start, $before->revision, $before->version + 1, 2, 0],
            [$after->start, $after->revision, $after->version, $after->total, $after->moved]);
        self::assertEquals($before->remaining[0], $after->remaining[0]);

        $receiver = $this->pipe->endFor('s');
        $record = $receiver->onFrameRead;
        $confirmation = null;
        $receiver->onFrameRead = function (string $line) use ($record, $after, &$confirmation): void {
            $record($line);
            if (ScriptedPeerTransport::frameType($line) !== PeerNodeDrainDTO::MESSAGE_TYPE) {
                return;
            }
            $data = json_decode($line, true);
            $put = PeerNodeDrainDTO::fromArray($data);
            if ($put->entry?->state === NodeDrainEntry::MOVING && $put->version === $after->version) {
                $confirmation = [$put, PeerRequestWire::envelopeOf($data)->requestId];
                $this->pipe->hold('s');
            }
        };

        $this->advance(1);
        self::assertSame([['owner', null]], $this->executors['s']->revoked);
        $stops = $this->delivered($this->pipe, 'a', PeerStopAgentDTO::class);
        self::assertSame(['owner', 'plain'], array_column($stops, 'agentType'));
        self::assertTrue($stops[0]->planned);
        self::assertNull($stops[0]->drain);
        self::assertSame(['start' => $before->start, 'revision' => $before->revision, 'version' => $before->version],
            $stops[1]->toArray()['drain']);
        $this->assertStopRefused($stops[1], DeliveryRefusalReason::DrainMismatch);
        $this->advance(8);
        self::assertNotNull($confirmation);
        $this->assertHeldDrainReceipt($this->pipe, 'a', ...$confirmation);
        self::assertEquals($before->remaining[0], $confirmation[0]->entry);
        self::assertSame([['owner', null]], $this->executors['s']->revoked);
        self::assertSame([['owner', null]], $this->executors['a']->executed);

        $receiver->onFrameRead = $record;
        $this->pipe->release('s');
        $this->advance(4);
        $stops = $this->delivered($this->pipe, 'a', PeerStopAgentDTO::class);
        self::assertSame(['owner', 'plain', 'plain'], array_column($stops, 'agentType'));
        self::assertNotSame($stops[1]->stopId, $stops[2]->stopId);
        self::assertEquals($stops[1]->placementId, $stops[2]->placementId);
        self::assertSame($after->version + 1, $stops[2]->drain->version);
        self::assertSame([['owner', null], ['plain', null]], $this->executors['s']->revoked);

        $this->started('a', 'plain');
        $put = $this->untilPut(NodeDrainEntry::MOVED)[0];
        self::assertSame('plain', $put->entry->agentId());
        self::assertSame(1, $this->progressOf('a')->moved);
        $this->advance(6);
        $this->started('a', 'owner');
        $this->advance(8);
        $this->assertComplete('a', 2);
        self::assertSame([['owner', null], ['plain', null], ['owner', null]], $this->executors['s']->revoked);
    }

    public function testReblockingDoesNotAdmitAStopFromThePreviousDrain(): void
    {
        $this->advance(3);
        $this->placeOnSource('plain');
        $this->executors['s']->busyUntilMs = 321;
        $this->beginDrain();
        $this->untilPut(NodeDrainEntry::MOVING);
        $before = $this->progressOf('a');
        $this->advance(1);
        [$stop] = $this->delivered($this->pipe, 'a', PeerStopAgentDTO::class);
        $this->assertStopRefused($stop, DeliveryRefusalReason::Busy, 321);

        $this->changeSourceMode(NodePlacementMode::Open);
        $this->changeSourceMode(NodePlacementMode::Blocked);
        $this->executors['s']->busyUntilMs = null;
        $this->repeatStop($stop, static function (PeerRequestOutcome $outcome): void {
            self::assertEquals(new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::DrainMismatch), $outcome);
        });
        $this->advance(8);
        $after = $this->progressOf('a');
        self::assertSame([$before->start, $before->revision + 2, 'none'], [$after->start, $after->revision, $after->status]);
        self::assertSame([], $this->executors['s']->revoked);
        self::assertSame([], $this->executors['a']->executed);
    }

    public function testAnExactStopRepeatJoinsAnAcceptedStopAfterTheRecordChanges(): void
    {
        $before = $this->startDrainWhileOwnerWaitsOnDestination();
        $this->executors['s']->holdStopped = true;
        $this->advance(1);
        $stops = $this->delivered($this->pipe, 'a', PeerStopAgentDTO::class);
        self::assertSame(['owner', 'plain'], array_column($stops, 'agentType'));
        $stop = $stops[1];
        self::assertSame([['owner', null], ['plain', null]], $this->executors['s']->revoked);
        self::assertSame($before->version + 1, $this->returnOwner()->version);

        $answers = [];
        $remember = static function (PeerRequestOutcome $outcome) use (&$answers): void {
            $answers[] = $outcome;
        };
        $this->repeatStop($stop, $remember);
        self::assertSame([], $answers);
        self::assertSame([['owner', null]], $this->executors['a']->executed);
        $this->network->within('s', $this->executors['s']->releaseStopped(...));
        $this->network->run();
        $done = new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus());
        self::assertEquals([$done], $answers);
        $this->advance(2);
        self::assertSame([['owner', null], ['plain', null]], $this->executors['a']->executed);

        $this->changeSourceMode(NodePlacementMode::Open);
        $this->repeatStop($stop, $remember);
        self::assertEquals([$done, $done], $answers);
        self::assertSame([['owner', null], ['plain', null]], $this->executors['s']->revoked);
    }

    public function testAnUnknownStopHoldsTheSourceQueueEvenAfterALateRefusal(): void
    {
        $this->startDrainWhileOwnerWaitsOnDestination();
        $this->returnOwner();
        $this->pipe->hold('s');
        $this->advance(1);
        $stops = $this->delivered($this->pipe, 'a', PeerStopAgentDTO::class);
        self::assertSame(['owner', 'plain'], array_column($stops, 'agentType'));
        self::assertStringContainsString('drain_mismatch', $this->pipe->endFor('a')->heldInput());
        $operations = $this->operations();
        $this->nowMs += 1_000_000;
        $this->advance(5);
        $this->pipe->release('s');
        $this->advance(8);

        self::assertEquals($stops, $this->delivered($this->pipe, 'a', PeerStopAgentDTO::class));
        $this->assertStopRefused($stops[1], DeliveryRefusalReason::DrainMismatch);
        self::assertSame($operations, $this->operations());
        self::assertSame([['owner', null]], $this->executors['s']->revoked);
        self::assertSame([['owner', null]], $this->executors['a']->executed);
        self::assertSame(['moving', 'pending'], array_column($this->progressOf('a')->remaining, 'state'));
    }

    #[TestWith(['unread'])]
    #[TestWith(['settling'])]
    #[TestWith(['stopped'])]
    #[TestWith(['no target'])]
    #[TestWith(['changed reservations'])]
    #[TestWith(['opened'])]
    public function testNumberedDrainStopAcrossFreshSessions(string $window): void
    {
        $this->add('t', NodeRole::Slave);
        $target = $this->network->link('t', 'a');
        $this->network->run();
        $this->changeMode('a', NodePlacementMode::Blocked);
        $this->placeOnSource('plain');
        $this->placeOnSource('owner');
        $this->beginDrain();
        $this->untilPut(NodeDrainEntry::MOVING);
        $before = $this->progressOf('a');
        $address = $before->remaining[0]->agentId();
        $next = $before->remaining[1]->agentId();
        $opened = $window === 'opened';
        $accepted = $opened || in_array($window, ['settling', 'stopped'], true);
        $write = $opened || $window === 'settling' ? $this->holdSourceWrite() : null;
        if (!$opened) {
            $this->pipe->hold($accepted ? 's' : 'a');
        }
        $this->advance(2);
        $original = $this->stopFields($this->pipe, $accepted ? null : 's');
        $stop = PeerStopAgentDTO::fromArray($original);
        self::assertGreaterThan(0, $original[PeerSessionWire::FIELD_SEQUENCE]);
        self::assertSame($address, $stop->agentType);
        self::assertEquals($before->remaining[0]->placementId, $stop->placementId);
        self::assertSame([$before->start, $before->revision, $before->version],
            [$stop->drain->start, $stop->drain->revision, $stop->drain->version]);
        self::assertSame($accepted ? [[$address, null]] : [], $this->executors['s']->revoked);
        self::assertSame([], $this->executors['t']->executed);

        $leader = $this->network->server('a');
        $oldSession = $leader->sessionClaimFor('s')->id;
        $oldMembership = $this->network->within('a', static fn () => Hilos::$cluster->registry()->version());
        $placement = $this->network->within('a', static fn () => Hilos::$cluster->placement());
        $stopDuties = new ReflectionProperty(ClusterPlacement::class, 'peerStops');
        $duty = $stopDuties->getValue($placement)[$address];
        self::assertTrue($duty->sent);
        self::assertSame(1, $duty->unsettledDrainSends);
        $earlierStarts = [];
        if ($window === 'changed reservations') {
            $revision = $placement->registry()->reservationRevision('t');
            $this->network->within('a', static fn () => Hilos::$cluster->placement()->placeAgentOnNode('busy', null, 't'));
            $this->advance(3);
            $this->started('t', 'busy');
            self::assertGreaterThan($revision, $placement->registry()->reservationRevision('t'));
            $earlierStarts = [['busy', null]];
        }
        if ($opened) {
            $this->changeSourceMode(NodePlacementMode::Open);
            $this->changeMode('t', NodePlacementMode::Blocked);
            $this->changeMode('a', NodePlacementMode::Open);
        }
        $this->pipe->cut();
        $this->network->run();
        $this->network->outlast('a', 's');
        $this->network->outlast('s', 'a');
        self::assertNull($leader->sessionClaimFor('s'));
        self::assertSame($duty, $stopDuties->getValue($placement)[$address]);
        self::assertSame(1, $duty->unsettledDrainSends, 'Session end left the numbered send without proof of admission');
        if ($window === 'no target') {
            $target->cut();
            $this->network->run();
            $this->network->outlast('a', 't');
            $this->network->outlast('t', 'a');
        }
        ++$this->nowMs;
        $this->pipe = $this->network->link('s', 'a');
        $this->network->run();
        self::assertNotSame($oldSession, $leader->sessionClaimFor('s')->id);
        self::assertGreaterThan($oldMembership, $this->network->within('a', static fn () => Hilos::$cluster->registry()->version()));
        if ($window === 'changed reservations') {
            self::assertSame([], $this->delivered($this->pipe, 'a', PeerStopAgentDTO::class));
        }
        if ($opened) {
            $node = $this->network->within('a', static fn () => Hilos::$cluster->registry()->node('s'));
            self::assertTrue($node->placementConfirmed());
            self::assertSame([$before->start, $before->revision + 1, NodePlacementMode::Open],
                [$node->start, $node->placementRevision, $node->placementMode]);
        } else {
            $after = $this->progressOf('a');
            self::assertSame([$before->start, $before->revision, $before->version, 'blocked'],
                [$after->start, $after->revision, $after->version, $after->mode]);
        }
        $this->advance(6);

        if ($window === 'no target') {
            self::assertSame([], $this->delivered($this->pipe, 'a', PeerStopAgentDTO::class));
            self::assertSame([], $this->executors['s']->revoked);
            self::assertSame([], $this->executors['t']->executed);
            self::assertEquals($stop->placementId, $this->onlyCopy($address, 's'));
            self::assertSame(['moving', 'pending'], array_column($this->progressOf('a')->remaining, 'state'));
            return;
        }

        $replay = $this->stopFields($this->pipe);
        self::assertEquals($stop, PeerStopAgentDTO::fromArray($replay));
        self::assertGreaterThan(0, $replay[PeerSessionWire::FIELD_SEQUENCE]);
        self::assertNotSame($original[PeerRequestWire::FIELD_REQUEST_ID], $replay[PeerRequestWire::FIELD_REQUEST_ID]);
        self::assertGreaterThan($original[PeerRequestWire::FIELD_DEADLINE_AT_MS], $replay[PeerRequestWire::FIELD_DEADLINE_AT_MS]);
        self::assertSame([[$address, null]], $this->executors['s']->revoked);
        if ($write !== null) {
            self::assertSame([], $this->executors['t']->executed);
            self::assertSame([], $this->delivered($target, 'a', PeerPlaceAgentDTO::class));
            self::assertSame([], array_filter($this->delivered($this->pipe, 's', PeerRequestOutcomeDTO::class),
                static fn (PeerRequestOutcomeDTO $answer): bool => $answer->requestId === $replay[PeerRequestWire::FIELD_REQUEST_ID]));
            $write->release('s');
            $this->advance(6);
        }
        $answers = array_values(array_filter($this->delivered($this->pipe, 's', PeerRequestOutcomeDTO::class),
            static fn (PeerRequestOutcomeDTO $answer): bool => $answer->requestId === $replay[PeerRequestWire::FIELD_REQUEST_ID]));
        self::assertCount(1, $answers);
        self::assertSame(DeliveryOutcome::Done, $answers[0]->outcome);
        self::assertEquals($stop->stoppedStatus(), $answers[0]->reply);
        if ($opened) {
            self::assertSame([[$address, null]], $this->executors['s']->revoked);
            self::assertSame([[$address, null]], $this->executors['a']->executed);
            self::assertSame([], $this->executors['t']->executed);
            self::assertSame([$address], array_column($this->delivered($this->pipe, 'a', PeerStopAgentDTO::class), 'agentType'));
            return;
        }
        self::assertSame([...$earlierStarts, [$address, null]], $this->executors['t']->executed);
        self::assertSame([...array_column($earlierStarts, 0), $address],
            array_column($this->delivered($target, 'a', PeerPlaceAgentDTO::class), 'agentType'));
        self::assertSame([$address], array_column($this->delivered($this->pipe, 'a', PeerStopAgentDTO::class), 'agentType'));

        $this->started('t', $address);
        $this->pipe->hold('s');
        [$put, $number] = $this->untilPut(NodeDrainEntry::MOVED);
        $this->assertHeldDrainReceipt($this->pipe, 'a', $put, $number);
        $this->advance(6);
        self::assertSame([[$address, null]], $this->executors['s']->revoked);
        $this->pipe->release('s');
        $this->advance(6);
        self::assertSame([[$address, null], [$next, null]], $this->executors['s']->revoked);
        self::assertSame([...array_column($earlierStarts, 0), $address, $next],
            array_column($this->delivered($target, 'a', PeerPlaceAgentDTO::class), 'agentType'));
        $this->started('t', $next);
        $this->advance(8);
        $this->assertComplete('a', 2);
    }

    /** Keeps one real RT stream answer owed across the replacement of the leader's session. */
    private function holdSourceWrite(): ScriptedPeerPipe
    {
        $source = $this->network->server('s');
        $reader = $this->network->server('t');
        $sink = $this->createMock(RtSyncSink::class);
        $sink->method('captureRtSyncReceipt')->willReturn(new RtReplicaOriginMap()->captureConfirmation('s', new RtNodeSourceMap()));
        $sink->expects(self::once())->method('applyRemoteRtSync')->willReturnCallback(static function (
            string $nodeId, string $signalType, SignalDTO $signal,
        ): void {
            self::assertSame('s', $nodeId);
            self::assertSame(SignalTypeConstants::RT_SYNC_CREATED, $signalType);
            RtSyncStreamSettle::settle($signal->data, true);
        });
        $this->network->within('t', static function () use ($sink, $reader): void {
            Hilos::$cluster->registerRtSyncSink($sink);
            PeerSourceInterestFrames::publish($reader, ['unitRows'], []);
        });
        $write = $this->network->link('s', 't');
        $this->network->run();
        $write->hold('s');
        $this->network->within('s', static function () use ($source): void {
            $source->broadcastRtSync(SignalTypeConstants::RT_SYNC_CREATED, new SignalDTO(
                new SignalSource(SignalSource::RT),
                new SignalType(SignalTypeConstants::RT_SYNC_CREATED),
                new SignalName(SignalConstants::RT_SYNC_CREATED),
                new RtSyncCreatedSignalData('unitRows', 'progress', ['id' => 'progress']),
            ));
        });
        $this->network->run();
        self::assertStringContainsString(PeerRtSyncStreamDTO::MESSAGE_TYPE, $write->endFor('t')->heldInput());
        return $write;
    }

    public function testALostMovingAnswerNeverAuthorizesTheStop(): void
    {
        $this->advance(3);
        $this->placeOnSource('plain');
        $receiver = $this->pipe->endFor('s');
        $record = $receiver->onFrameRead;
        $receiver->onFrameRead = function (string $line) use ($record): void {
            $record($line);
            if (ScriptedPeerTransport::frameType($line) === PeerNodeDrainDTO::MESSAGE_TYPE
                && (json_decode($line, true)[PeerNodeDrainDTO::FIELD_ENTRY][NodeDrainEntry::FIELD_STATE] ?? null) === NodeDrainEntry::MOVING) {
                $this->pipe->hold('s');
            }
        };
        $this->network->within('a', fn () => Hilos::$cluster->nodeDrainControl()->request('s', $this->answer(...)));
        $this->advance(10);
        self::assertSame(['blocked', 'begin', 'read', 'put'], $this->operations());
        self::assertStringContainsString(PeerNodeDrainStatusDTO::MESSAGE_TYPE, $this->pipe->endFor('a')->heldInput());
        $this->nowMs += 1_000_000;
        $this->advance(3);
        self::assertSame(['blocked', 'begin', 'read', 'put', 'read'], $this->operations());
        $this->pipe->release('s');
        $this->network->run();
        $this->network->within('a', fn () => Hilos::$cluster->nodeDrainControl()->request('s', $this->answer(...)));
        $this->advance(4);
        self::assertSame('moving', $this->reports[1]->remaining[0]->state);
        self::assertSame(['blocked', 'begin', 'read', 'put', 'read', 'read', 'put'], $this->operations());
        self::assertSame([], $this->executors['s']->revoked);
        self::assertSame([], $this->executors['a']->executed);
        $this->pipe->release('s');
        $this->advance(4);
        self::assertSame([['plain', null]], $this->executors['s']->revoked);
        self::assertSame([['plain', null]], $this->executors['a']->executed);
    }

    /** The old Stop has left its leader but cannot reach the source until it follows the successor. */
    public function testElectionBeforeStopRequiresTheSameLiveOrderAndANewConfirmation(): void
    {
        $successor = $this->prepareElection();
        $this->placeOnSource('plain');
        $this->beginDrain();
        $this->untilPut(NodeDrainEntry::MOVING);
        $before = $this->progressOf('a');
        self::assertSame('moving', $before->remaining[0]->state);
        $old = $this->onlyCopy('plain', 's');
        self::assertEquals($old, $before->remaining[0]->placementId);
        $this->pipe->hold('a');
        $this->advance(2);
        self::assertStringContainsString(PeerStopAgentDTO::MESSAGE_TYPE, $this->pipe->endFor('s')->heldInput());
        self::assertSame([], $this->executors['s']->revoked);
        $this->electSuccessor();
        $this->pipe->release('a');
        $this->network->run();
        self::assertSame([], $this->executors['s']->revoked);
        self::assertEquals($before, $this->progressOf('b'));
        $this->advance(10);
        $stops = $this->delivered($successor, 'b', PeerStopAgentDTO::class);
        self::assertCount(1, $stops);
        self::assertEquals($old, $stops[0]->placementId);
        self::assertSame(2, $stops[0]->authorityTerm);
        self::assertSame([['plain', null]], $this->executors['s']->revoked);
        $this->started('t', 'plain');
        $this->advance(8);
        $this->assertComplete('b', 1);
        $this->onlyCopy('plain', 't');
        self::assertSame([1], array_column($this->delivered($this->pipe, 'a', PeerStopAgentDTO::class), 'authorityTerm'));
        self::assertSame(['plain'], $this->targetOrders());
        self::assertSame([['plain', null]], $this->executors['t']->executed);
    }

    /** The successor first sees the old moving entry, then its committed result, before ordering a second stop. */
    public function testElectionAfterWorkerConfirmationRecoversTheResultBeforeTheNextAddress(): void
    {
        $successor = $this->prepareElection();
        $this->placeOnSource('plain');
        $this->placeOnSource('owner');
        $this->beginDrain();
        $this->advance(9);
        $old = $this->progressOf('a');
        self::assertSame(['moving', 'pending'], array_column($old->remaining, 'state'));
        self::assertSame(0, $old->moved);
        $new = $this->onlyCopy('plain', 't');
        self::assertTrue($old->remaining[0]->placementId->precedes($new));
        self::assertNull($this->confirmed('a', 'plain', 't'));
        $this->started('t', 'plain');
        self::assertEquals($new, $this->confirmed('a', 'plain', 't'));
        self::assertEquals($old, $this->progressOf('a'));

        $this->electSuccessor();
        self::assertEquals($old, $this->progressOf('b'));
        $receiver = $successor->endFor('s');
        $record = $receiver->onFrameRead;
        $receiver->onFrameRead = static function (string $line) use ($record, $successor): void {
            $record($line);
            if (ScriptedPeerTransport::frameType($line) === PeerNodeDrainDTO::MESSAGE_TYPE
                && PeerNodeDrainDTO::fromArray(json_decode($line, true))->entry?->state === NodeDrainEntry::MOVED) {
                $successor->hold('s');
            }
        };
        [$put, $number] = $this->untilPut(NodeDrainEntry::MOVED, $successor, 'b');
        $receiver->onFrameRead = $record;
        self::assertSame(
            [$old->start, $old->revision, $old->version, 'plain'], [$put->start, $put->revision, $put->version, $put->entry->agentId()],
        );
        self::assertEquals($new, $put->entry->placementId);
        $this->assertHeldDrainReceipt($successor, 'b', $put, $number);
        $this->advance(5);
        self::assertTrue($this->network->within('b', static fn (): bool => Hilos::$cluster->leadership()->hasQuorum()));
        $updates = array_filter($this->delivered($successor, 'b', PeerNodeDrainDTO::class),
            static fn (PeerNodeDrainDTO $frame): bool => $frame->action === PeerNodeDrainDTO::PUT);
        self::assertCount(1, $updates);
        self::assertSame([], $this->delivered($successor, 'b', PeerStopAgentDTO::class));
        $this->assertHeldDrainReceipt($successor, 'b', $put, $number);
        $successor->release('s');
        $this->network->run();
        $first = $this->progressOf('b');
        self::assertSame([$old->start, $old->revision, $old->version + 1, 1], [$first->start, $first->revision, $first->version, $first->moved]);
        self::assertSame(['owner'], array_column($first->remaining, 'agentType'));
        self::assertSame([], $this->delivered($successor, 'b', PeerStopAgentDTO::class));
        self::assertSame([['plain', null]], $this->executors['s']->revoked);
        $this->advance(6);
        [$nextPut] = $this->untilPut(NodeDrainEntry::MOVING, $successor, 'b');
        self::assertSame([$first->version, 'owner'], [$nextPut->version, $nextPut->entry->agentId()]);
        self::assertEquals($old->remaining[1]->placementId, $nextPut->entry->placementId);
        $stops = $this->delivered($successor, 'b', PeerStopAgentDTO::class);
        self::assertCount(1, $stops);
        self::assertEquals($nextPut->entry->placementId, $stops[0]->placementId);
        $this->started('t', 'owner');
        $this->advance(9);
        $this->assertComplete('b', 2);
        self::assertSame(['plain'], array_column($this->delivered($this->pipe, 'a', PeerStopAgentDTO::class), 'agentType'));
        self::assertSame(['owner'], array_column($this->delivered($successor, 'b', PeerStopAgentDTO::class), 'agentType'));
        self::assertSame(['plain', 'owner'], $this->targetOrders());
        self::assertSame([['plain', null], ['owner', null]], $this->executors['s']->revoked);
        $this->onlyCopy('plain', 't');
        $this->onlyCopy('owner', 't');
    }

    /** A replacement has a seat on the target but has not reported its worker start at the election. */
    public function testTheSuccessorWaitsForTheReplacementWorker(): void
    {
        $successor = $this->prepareElection();
        $this->placeOnSource('plain');
        $this->beginDrain();
        $this->advance(9);
        $order = $this->onlyCopy('plain', 't');
        $before = $this->progressOf('a');
        self::assertSame('moving', $before->remaining[0]->state);
        self::assertNull($this->confirmed('a', 'plain', 't'));
        $this->electSuccessor();
        $this->advance(10);
        self::assertSame(['read'], array_column($this->delivered($successor, 'b', PeerNodeDrainDTO::class), 'action'));
        self::assertEquals($before, $this->progressOf('b'));
        self::assertNull($this->confirmed('b', 'plain', 't'));
        $pass = $this->inspection('b')['drainPasses']['passes'][0];
        self::assertSame(['recovering', 'plain'], [$pass['stage'], $pass['agentId']]);
        $this->started('t', 'plain');
        $this->advance(8);
        self::assertEquals($order, $this->confirmed('b', 'plain', 't'));
        $this->assertComplete('b', 1);
        self::assertSame([], $this->delivered($successor, 'b', PeerStopAgentDTO::class));
        self::assertSame([['plain', null]], $this->executors['s']->revoked);
        self::assertSame(['plain'], $this->targetOrders());
    }

    /** The finish reached the source. Its expired reply and the read that followed cannot finish twice. */
    public function testACommittedFinishIsReadBackAfterTheReceiptExpires(): void
    {
        $this->advance(3);
        $this->beginDrain();
        $this->pipe->hold('s');
        $this->advance(6);
        self::assertSame(['blocked', 'begin', 'read'], $this->operations());
        $this->pipe->release('s');
        $this->network->run();
        $this->pipe->hold('s');
        $this->advance(6);
        self::assertSame(['blocked', 'begin', 'read', 'finish'], $this->operations());
        self::assertStringContainsString(PeerNodeDrainStatusDTO::MESSAGE_TYPE, $this->pipe->endFor('a')->heldInput());
        $this->nowMs += 1_000_000;
        $this->advance(3);
        self::assertSame(['blocked', 'begin', 'read', 'finish', 'read'], $this->operations());
        $this->pipe->release('s');
        $this->advance(7);
        self::assertSame(2, $this->assertComplete('a', 0)->version);
        self::assertSame(1, count(array_keys($this->operations(), 'finish', true)));
    }

    /** A quorum edge need not change the readable role, node or term. The delayed receipt belongs to the old pass. */
    public function testQuorumReturnInTheSameTermReadsTheCommittedMoveBeforeContinuing(): void
    {
        $role = new ControlTestLeadership(1);
        $this->network->within('a', static fn () => Hilos::$cluster->registerLeadership($role));
        $this->advance(3);
        $this->placeOnSource('plain');
        $this->placeOnSource('owner');
        $this->beginDrain();
        $this->advance(9);
        $old = $this->progressOf('a');
        $this->started('a', 'plain');
        $this->pipe->hold('s');
        [$put, $number] = $this->untilPut(NodeDrainEntry::MOVED);
        self::assertSame(
            [$old->start, $old->revision, $old->version, 'plain'], [$put->start, $put->revision, $put->version, $put->entry->agentId()],
        );
        self::assertEquals($this->onlyCopy('plain', 'a'), $put->entry->placementId);
        $this->assertHeldDrainReceipt($this->pipe, 'a', $put, $number);
        $pass = $this->inspection('a')['drainPasses']['passes'][0];
        self::assertSame(['recording', 'plain', $put->version], [$pass['stage'], $pass['agentId'], $pass['version']]);
        $beforeLoss = $this->operations();
        $this->advance(5);
        self::assertTrue($role->hasQuorum());
        self::assertSame($beforeLoss, $this->operations());
        self::assertSame(['plain'], array_column($this->delivered($this->pipe, 'a', PeerStopAgentDTO::class), 'agentType'));
        $this->assertHeldDrainReceipt($this->pipe, 'a', $put, $number);

        $role->quorum = false;
        $this->advance(6);
        $stalled = $this->operations();
        self::assertSame($beforeLoss, $stalled);
        self::assertSame([['plain', null]], $this->executors['s']->revoked);
        $role->quorum = true;
        $this->pipe->release('s');
        $this->advance(1);
        self::assertSame([...$stalled, 'read'], $this->operations());
        self::assertSame(1, $this->progressOf('a')->moved);
        $this->advance(6);
        $stops = $this->delivered($this->pipe, 'a', PeerStopAgentDTO::class);
        self::assertSame(['plain', 'owner'], array_column($stops, 'agentType'));
        self::assertEquals($old->remaining[0]->placementId, $stops[0]->placementId);
        self::assertEquals($old->remaining[1]->placementId, $stops[1]->placementId);
        $this->started('a', 'owner');
        $this->advance(8);
        $this->assertComplete('a', 2);
        self::assertSame([['plain', null], ['owner', null]], $this->executors['s']->revoked);
        self::assertSame($this->executors['s']->revoked, $this->executors['a']->executed);
        $this->onlyCopy('plain', 'a');
        $this->onlyCopy('owner', 'a');
    }

    /**
     * @param ?string $earlier Another capacity subscriber on the source, already returned
     * @param bool $targetStaysOpen Whether the offer can still be used after the receipt
     */
    #[TestWith([null, true])]
    #[TestWith(['busy', true])]
    #[TestWith([null, false])]
    public function testAnIndependentReleaseSurvivesAHeldReturnedReceipt(?string $earlier, bool $targetStaysOpen): void
    {
        $this->advance(3);
        $this->network->within('a', static fn () => Hilos::$cluster->placement()->placeAgentOnNode('owner', null, 'a'));
        $this->started('a', 'owner');
        if ($earlier !== null) {
            $this->placeOnSource($earlier);
        }
        $this->placeOnSource('plain');
        $this->beginDrain();
        $addresses = $earlier === null ? ['plain'] : [$earlier, 'plain'];
        foreach ($addresses as $address) {
            $this->advance(8);
            $failed = $this->onlyCopy($address, 'a');
            $this->network->within('a', static fn () =>
                Hilos::$cluster->placement()->noteAgentStartFailed($address, null, 'worker unavailable', placementId: $failed));
            $this->network->run();
            $this->advance(1);
            $this->started('s', $address);
        }

        $returned = $this->onlyCopy('plain', 's');
        $this->pipe->hold('s');
        $confirmation = null;
        $receiver = $this->pipe->endFor('s');
        $record = $receiver->onFrameRead;
        $receiver->onFrameRead = static function (string $line) use ($record, &$confirmation): void {
            $record($line);
            if (ScriptedPeerTransport::frameType($line) === PeerNodeDrainDTO::MESSAGE_TYPE) {
                $fields = json_decode($line, true);
                $put = PeerNodeDrainDTO::fromArray($fields);
                if ($put->entry?->agentId() === 'plain' && $put->entry->reason === NodeDrainEntry::RETURNED) {
                    $confirmation = [$put, PeerRequestWire::envelopeOf($fields)->requestId];
                }
            }
        };
        $this->advance(4);
        self::assertNotNull($confirmation);
        [$put, $number] = $confirmation;
        self::assertEquals($returned, $put->entry->placementId);
        $this->assertHeldDrainReceipt($this->pipe, 'a', $put, $number);
        $operations = $this->operations();

        $this->network->within('a', static fn () => Hilos::$cluster->placement()->stopAgentOnNode('owner', null, 'a'));
        $this->advance(8);
        self::assertNull($this->confirmed('a', 'owner', 'a'));
        self::assertSame($operations, $this->operations());
        self::assertSame($addresses, array_column($this->delivered($this->pipe, 'a', PeerStopAgentDTO::class), 'agentType'));
        $this->assertHeldDrainReceipt($this->pipe, 'a', $put, $number);

        if (!$targetStaysOpen) {
            $this->network->within('a', static function (): void {
                Hilos::$cluster->placementModeControl()->change('a', NodePlacementMode::Blocked, static function (
                    NodePlacementModeOutcome $mode,
                ): void {
                    self::assertSame(NodePlacementModeResult::Applied, $mode->result);
                });
            });
        }
        $receiver->onFrameRead = $record;
        $this->pipe->release('s');
        if (!$targetStaysOpen) {
            $this->advance(8);
            $final = $this->progressOf('a');
            self::assertSame([$put->start, $put->revision, $put->version + 2, 'partial', 0],
                [$final->start, $final->revision, $final->version, $final->status, $final->moved]);
            self::assertEquals([$put->entry], $final->remaining);
            self::assertSame($addresses, array_column($this->delivered($this->pipe, 'a', PeerStopAgentDTO::class), 'agentType'));
            return;
        }
        foreach ($addresses as $index => $address) {
            $this->advance(8);
            self::assertSame([...$addresses, ...array_slice($addresses, 0, $index + 1)],
                array_column($this->delivered($this->pipe, 'a', PeerStopAgentDTO::class), 'agentType'));
            $this->started('a', $address);
        }
        $this->advance(8);
        $final = $this->assertComplete('a', count($addresses));
        self::assertSame([$put->start, $put->revision], [$final->start, $final->revision]);
        $stops = $this->delivered($this->pipe, 'a', PeerStopAgentDTO::class);
        self::assertSame([...$addresses, ...$addresses], array_column($stops, 'agentType'));
        self::assertEquals($returned, end($stops)->placementId);
    }

    /** Leader, source and target name the same order, and the versions and the outcome agree with the leader's log. */
    public function testInspectionFollowsOneMoveThroughTheLeaderTheSourceAndTheTarget(): void
    {
        $this->prepareElection();
        $this->placeOnSource('plain');
        $old = $this->onlyCopy('plain', 's')->toArray();
        $this->beginDrain();
        [$leader, $source, $target] = array_map($this->inspection(...), ['a', 's', 't']);
        self::assertSame(['in_progress', 1, null, null],
            [$source['drain']['status'], $source['drain']['version'], $source['drain']['total'], $source['drain']['remaining']]);
        self::assertSame([[
            'nodeId' => 's', 'start' => $source['drain']['start'], 'revision' => 1, 'version' => 0,
            'stage' => 'reading', 'agentId' => null, 'held' => [], 'noDestination' => [],
        ]], $leader['drainPasses']['passes']);
        self::assertSame(1, $leader['drainPasses']['term']);
        self::assertSame(['none', 'none'], [$leader['drain']['status'], $target['drain']['status']]);
        self::assertSame([['singleton'], [], []], array_column([$leader['drain'], $source['drain'], $target['drain']], 'leaderDuties'));
        self::assertSame([null, null], [$source['drainPasses'], $target['drainPasses']]);
        self::assertSame([$old, $old], [$leader['placements'][0]['placementId'], $source['hostedAgents'][0]['placementId']]);

        $this->advance(9);
        $new = $this->onlyCopy('plain', 't')->toArray();
        [$leader, $source, $target] = array_map($this->inspection(...), ['a', 's', 't']);
        $pass = $leader['drainPasses']['passes'][0];
        self::assertSame(['moving', 'plain', $source['drain']['version']], [$pass['stage'], $pass['agentId'], $pass['version']]);
        self::assertSame(['s', 't', 'starting'],
            [$leader['moves'][0]['fromNodeId'], $leader['moves'][0]['toNodeId'], $leader['moves'][0]['stage']]);
        self::assertSame(['moving', $old], [$source['drain']['remaining'][0]['state'], $source['drain']['remaining'][0]['placementId']]);
        self::assertSame([], $source['hostedAgents']);
        self::assertSame([$new, false], [$target['hostedAgents'][0]['placementId'], $target['hostedAgents'][0]['workerStarted']]);
        self::assertSame([$new, false], [$leader['placements'][0]['placementId'], $leader['placements'][0]['workerStarted']]);
        self::assertStringContainsString("Drain of 's' confirmed 'plain' as moving at version {$pass['version']}", $this->leaderLog());
        self::assertStringNotContainsString("Drain of 's' confirmed complete", $this->leaderLog());

        $this->started('t', 'plain');
        $this->advance(8);
        [$leader, $source, $target] = array_map($this->inspection(...), ['a', 's', 't']);
        self::assertSame(['term' => 1, 'scanning' => false, 'passes' => []], $leader['drainPasses']);
        self::assertSame([], $leader['moves']);
        $drain = $source['drain'];
        self::assertSame(['complete', 1, 1, [], []],
            [$drain['status'], $drain['total'], $drain['moved'], $drain['remaining'], $drain['withdrawn']]);
        self::assertSame([$new, true], [$target['hostedAgents'][0]['placementId'], $target['hostedAgents'][0]['workerStarted']]);
        self::assertSame([$new, true], [$leader['placements'][0]['placementId'], $leader['placements'][0]['workerStarted']]);
        $moved = $drain['version'] - 1;
        self::assertStringContainsString("Drain of 's' confirmed 'plain' as moved at version {$moved}", $this->leaderLog());
        self::assertStringContainsString("Drain of 's' confirmed complete at version {$drain['version']}", $this->leaderLog());
    }

    /** The record stays at the source: a new leader first says that it has not looked everywhere, then names the same drain. */
    public function testAfterAnElectionTheFormerLeaderKnowsNoDrainsAndTheNewOneFindsTheSameRecord(): void
    {
        $this->prepareElection();
        $this->placeOnSource('plain');
        $this->beginDrain();
        $this->untilPut(NodeDrainEntry::MOVING);
        $record = $this->inspection('s')['drain'];
        $pass = $this->inspection('a')['drainPasses']['passes'][0];
        self::assertSame(['choosing', 'plain', $record['version']], [$pass['stage'], $pass['agentId'], $pass['version']]);
        self::assertNull($this->inspection('b')['drainPasses']);

        $this->electSuccessor();
        self::assertNull($this->inspection('a')['drainPasses']);
        self::assertSame(['term' => 2, 'scanning' => true, 'passes' => []], $this->inspection('b')['drainPasses']);
        self::assertSame($record, $this->inspection('s')['drain'], 'The source needs no leader for its answer');

        $this->advance(4);
        $found = $this->inspection('b')['drainPasses'];
        self::assertSame([2, false, 1], [$found['term'], $found['scanning'], count($found['passes'])]);
        self::assertSame([$record['nodeId'], $record['start'], $record['revision']],
            [$found['passes'][0]['nodeId'], $found['passes'][0]['start'], $found['passes'][0]['revision']]);
        self::assertSame($this->inspection('s')['drain']['version'], $found['passes'][0]['version']);
        self::assertSame('plain', $found['passes'][0]['agentId']);
        self::assertNull($this->inspection('a')['drainPasses']);
    }

    /** Rejoin renews the route to a live record. A restart restores just the block. */
    public function testAReconnectedSourceResumesButARestartNeedsExplicitIntent(): void
    {
        $this->advance(3);
        $this->placeOnSource('plain');
        $this->beginDrain();
        $this->untilPut(NodeDrainEntry::MOVING);
        $old = $this->progressOf('a');
        self::assertSame('moving', $old->remaining[0]->state);
        $this->pipe->cut();
        $this->network->run();
        self::assertNull($this->network->within('a', fn () => $this->network->server('a')->drainStart('s')));
        $this->advance(4);
        self::assertSame([], $this->executors['s']->revoked);
        $this->pipe = $this->network->link('s', 'a');
        $this->network->run();
        $this->advance(8);
        self::assertSame(['read', 'put'], $this->operations());
        self::assertSame([['plain', null]], $this->executors['s']->revoked);
        $this->started('a', 'plain');
        $this->advance(8);
        $final = $this->assertComplete('a', 1);
        self::assertSame($old->start, $final->start);

        $this->network->restart('s', requestNowMs: fn (): int => $this->nowMs);
        $this->mount('s');
        $this->pipe = $this->network->link('s', 'a');
        $this->network->run();
        $this->advance(8);
        self::assertSame(['read'], $this->operations());
        self::assertSame('unknown', $this->progressOf('a', $old)->status);
        $empty = $this->progressOf('a');
        self::assertNotSame($old->start, $empty->start);
        self::assertSame(['none', 'blocked', $old->revision], [$empty->status, $empty->mode, $empty->revision]);
        $this->beginDrain();
        $this->advance(8);
        $this->assertComplete('a', 0);
        self::assertSame(1, count(array_keys($this->operations(), 'begin', true)));
        self::assertSame([], $this->executors['s']->revoked);
        self::assertSame([['plain', null]], $this->executors['a']->executed);
    }

    /** The follower master learns the new term before the first heartbeat identifies its leader. */
    public function testTheFirstReadCanPrecedeTheHeartbeatToABlockedMaster(): void
    {
        $this->add('m', NodeRole::Master);
        $pipe = $this->network->link('m', 'a');
        $this->network->run();
        $this->network->within('a', static fn () => Hilos::$cluster->leadership()->tick(1002.2));
        $this->network->run();
        $this->network->within('a', fn () => Hilos::$cluster->nodeDrainControl()->request('m', $this->answer(...)));
        $this->network->run();
        self::assertSame('in_progress', $this->reports[0]->status);
        $this->network->within('a', static function (): void {
            $leader = Hilos::$cluster->leadership();
            $leader->noteTermSeen(2, 'm');
            $leader->triggerDesignatedElection();
            $leader->tick(1003.0);
            self::assertSame(3, $leader->term());
        });
        $this->network->run();
        $this->advance(6);
        self::assertSame(['begin', 'read'], array_column($this->delivered($pipe, 'a', PeerNodeDrainDTO::class), 'action'));
        $pass = $this->inspection('a')['drainPasses']['passes'][0];
        self::assertSame(['m', 'waiting', 0], [$pass['nodeId'], $pass['stage'], $pass['version']], 'It waits for the heartbeat, not for a reply');
        $this->network->within('a', static fn () => Hilos::$cluster->leadership()->tick(1003.1));
        $this->network->run();
        $this->advance(8);
        self::assertSame(['begin', 'read', 'read', 'finish'], array_column($this->delivered($pipe, 'a', PeerNodeDrainDTO::class), 'action'));
        $this->network->within('a', fn () => Hilos::$cluster->nodeDrainControl()->status('m', $this->answer(...)));
        $this->network->run();
        self::assertSame('complete', $this->reports[1]->status);
    }

    /** The source keeps its browsers through the whole drain: the pass sleeps, and the finish follows their leaving. */
    public function testTheDrainIsCompleteOnlyAfterTheBrowsersLeftTheSource(): void
    {
        $this->advance(3);
        $entrance = $this->entrance('s', BrowserEntranceState::Leaving);
        $this->openEntrance('a');
        $this->beginDrain();
        self::assertSame(['withdraw'], $entrance->calls);
        self::assertSame('leaving', $this->entranceSeenBy('a', 's'));
        $this->advance(8);
        self::assertNotContains('finish', $this->operations());
        $this->beginDrain();
        self::assertSame(['withdraw'], $entrance->calls, 'A repeated begin leaves the entrance alone');
        self::assertSame(['in_progress', 'leaving'], [end($this->reports)->status, end($this->reports)->browserEntrance]);

        $this->network->within('s', static fn () => Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Closed));
        $this->network->run();
        $this->advance(6);
        self::assertSame('closed', $this->assertComplete('a', 0)->browserEntrance);
        self::assertSame(1, count(array_keys($this->operations(), 'finish', true)));
        self::assertSame(['withdraw'], $entrance->calls);
    }

    /** The leader held a stale word, so the source itself refused the finish. Its closed entrance reopens the pass. */
    public function testAFinishRefusedForLeavingBrowsersIsSentAgainAfterTheyLeft(): void
    {
        $this->advance(3);
        $this->entrance('s', BrowserEntranceState::Leaving);
        $this->openEntrance('a');
        $this->beginDrain();
        $this->network->within('a', static fn () => Hilos::$cluster->registry()->noteBrowserEntrance('s', BrowserEntranceState::Open));
        $this->advance(12);
        self::assertSame(1, count(array_keys($this->operations(), 'finish', true)));
        self::assertSame('in_progress', $this->progressOf('a')->status);

        $this->network->within('s', static fn () => Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Closed));
        $this->network->run();
        $this->advance(8);
        $this->assertComplete('a', 0);
        self::assertSame(2, count(array_keys($this->operations(), 'finish', true)));
    }

    /** The word that browsers are leaving crosses the finish on the wire, so the pass sleeps on a finish refused once. */
    public function testAFinishThatCrossedTheWordOfLeavingBrowsersIsSentAgainAfterTheyLeft(): void
    {
        $this->advance(3);
        $this->entrance('s', null);
        $this->openEntrance('a');
        $this->beginDrain();
        $receiver = $this->pipe->endFor('s');
        $record = $receiver->onFrameRead;
        $receiver->onFrameRead = static function (string $line) use ($record): void {
            $record($line);
            if (ScriptedPeerTransport::frameType($line) === PeerNodeDrainDTO::MESSAGE_TYPE
                && json_decode($line, true)[PeerNodeDrainDTO::FIELD_ACTION] === PeerNodeDrainDTO::FINISH
                && Hilos::$cluster->localBrowserEntrance() === BrowserEntranceState::Open) {
                Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Leaving);
            }
        };
        $this->advance(12);
        self::assertSame(['blocked', 'begin', 'read', 'finish', 'read'], $this->operations(), 'The refused finish is read back and not repeated');
        self::assertSame('leaving', $this->entranceSeenBy('a', 's'));
        self::assertSame('in_progress', $this->progressOf('a')->status);

        $this->network->within('s', static fn () => Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Closed));
        $this->network->run();
        $this->advance(8);
        self::assertSame('closed', $this->assertComplete('a', 0)->browserEntrance);
        self::assertSame(2, count(array_keys($this->operations(), 'finish', true)));
    }

    /** The entrance is closed exactly while the drain record lives: a cordon alone never touches it. */
    public function testLiftingTheBlockOpensTheEntranceOfABegunDrain(): void
    {
        $this->advance(3);
        $entrance = $this->entrance('s', BrowserEntranceState::Leaving);
        $this->openEntrance('a');
        $this->beginDrain();
        self::assertSame(['withdraw'], $entrance->calls);
        $this->changeSourceMode(NodePlacementMode::Open);
        self::assertSame(['withdraw', 'restore'], $entrance->calls);
        self::assertSame('open', $this->entranceSeenBy('a', 's'));
        self::assertSame('none', $this->progressOf('a')->status);

        $this->changeSourceMode(NodePlacementMode::Blocked);
        $this->changeSourceMode(NodePlacementMode::Open);
        self::assertSame(['withdraw', 'restore'], $entrance->calls);

        $this->beginDrain();
        self::assertSame(['withdraw', 'restore', 'withdraw'], $entrance->calls);
    }

    public function testARefusedUncordonDoesNotKeepTheDrainFromItsEnd(): void
    {
        $this->prepareElection();
        $this->placeOnSource('plain');
        $this->beginDrain();
        $this->untilPut(NodeDrainEntry::MOVING);
        $before = $this->progressOf('a');

        self::assertEquals($this->drainActive(), $this->uncordon('t'));

        self::assertEquals($before, $this->progressOf('a'));
        $this->advance(9);
        $this->started('t', 'plain');
        $this->advance(8);
        $this->assertComplete('a', 1);
        $this->onlyCopy('plain', 't');
        self::assertCount(1, $this->delivered($this->pipe, 'a', PeerPlacementModeDTO::class), 'The source got no order after its block');
    }

    /** The move under way has left the source already, so it ends on its target; the next one was never ordered. */
    public function testAnUncordonWithConsentEndsTheDrainAfterTheMoveUnderWay(): void
    {
        $this->prepareElection();
        $entrance = $this->entrance('s', BrowserEntranceState::Leaving);
        $this->openEntrance('a');
        $this->placeOnSource('plain');
        $this->placeOnSource('owner');
        $this->beginDrain();
        $this->advance(9);
        self::assertSame(['moving', 'pending'], array_column($this->progressOf('a')->remaining, 'state'));
        self::assertSame([['plain', null]], $this->executors['s']->revoked);
        $order = $this->onlyCopy('plain', 't');

        self::assertEquals($this->reopened('in_progress', BrowserEntranceState::Open), $this->uncordon('t', cancelDrain: true));

        self::assertSame(['withdraw', 'restore'], $entrance->calls);
        $this->started('t', 'plain');
        $this->advance(12);
        self::assertEquals($order, $this->confirmed('a', 'plain', 't'));
        self::assertSame(['plain'], $this->targetOrders());
        self::assertSame([['plain', null]], $this->executors['t']->executed);
        self::assertSame([['plain', null]], $this->executors['s']->revoked);
        $this->onlyCopy('owner', 's');
        self::assertSame('none', $this->progressOf('a')->status);
    }

    /** The port of the node does not come back with its mode, and the answer does not promise that it did. */
    public function testAnUncordonNamesAnEntranceThatStayedClosed(): void
    {
        $this->prepareElection();
        $entrance = $this->entrance('s', BrowserEntranceState::Closed, returns: false);
        $this->openEntrance('a');
        $this->advance(3);
        $this->beginDrain();
        $this->advance(8);
        $this->assertComplete('a', 0);

        self::assertEquals($this->reopened('complete', BrowserEntranceState::Closed), $this->uncordon('t'));
        self::assertSame(['withdraw', 'restore'], $entrance->calls);
    }

    /** The successor has not walked the nodes yet, so nothing but the record of the source tells it of the drain. */
    public function testANewLeaderRefusesAnUncordonByTheRecordOfTheNode(): void
    {
        $successor = $this->prepareElection();
        $this->placeOnSource('plain');
        $this->beginDrain();
        $this->untilPut(NodeDrainEntry::MOVING);
        $this->electSuccessor();
        self::assertSame('b', $this->network->within('t', static fn () => Hilos::$cluster->leadership()->leaderId()));
        self::assertSame([], $this->delivered($successor, 'b', PeerNodeDrainDTO::class));

        self::assertEquals($this->drainActive(), $this->uncordon('t'));

        self::assertSame(['read'], array_column($this->delivered($successor, 'b', PeerNodeDrainDTO::class), 'action'));
        self::assertSame([], $this->delivered($successor, 'b', PeerPlacementModeDTO::class));
        self::assertSame('in_progress', $this->progressOf('b')->status);
    }

    /** No order has left the former leader, so its refusal is final even for a node that follows the successor by now. */
    public function testAuthorityLostDuringTheReadRefusesTheUncordonForGood(): void
    {
        $this->prepareElection();
        $this->beginDrain();
        $this->pipe->hold('s');
        $answers = [];
        $this->sendUncordon('t', true, $answers);
        self::assertSame([], $answers);
        self::assertStringContainsString(PeerNodeDrainStatusDTO::MESSAGE_TYPE, $this->pipe->endFor('a')->heldInput());
        $this->electSuccessor();
        self::assertSame('b', $this->network->within('t', static fn () => Hilos::$cluster->leadership()->leaderId()));

        $this->pipe->release('s');
        $this->network->run();

        $placement = new NodePlacementModeOutcome(
            NodePlacementModeResult::Refused, NodePlacementModeRefusal::NotLeader, NodePlacementMode::Blocked, 1, true,
        );
        self::assertEquals([new NodeUncordonOutcome($placement, null, null, null)], $answers);
        self::assertCount(1, $this->delivered($this->pipe, 'a', PeerPlacementModeDTO::class), 'The source got no order after its block');
    }

    /** The source leads its own closing, so a leader elected meanwhile reads the entrance in the source's message. */
    public function testANewLeaderKnowsTheEntranceOfTheSourceFromItsOwnMessage(): void
    {
        $successor = $this->prepareElection();
        $this->entrance('s', BrowserEntranceState::Leaving);
        $this->openEntrance('a');
        $this->network->within('a', fn () => Hilos::$cluster->nodeDrainControl()->request('s', $this->answer(...)));
        self::assertSame('no_browser_entrance', end($this->reports)->reason, 'The blocked leader has yet to read its own record');
        $this->advance(3);
        $this->beginDrain();
        $this->advance(8);
        $this->electSuccessor();
        $this->advance(10);
        self::assertSame('leaving', $this->entranceSeenBy('b', 's'));
        self::assertSame(['in_progress', 'leaving'], [$this->progressOf('b')->status, end($this->reports)->browserEntrance]);
        $finishes = fn (ScriptedPeerPipe $pipe, string $leader): array => array_keys(
            array_column($this->delivered($pipe, $leader, PeerNodeDrainDTO::class), 'action'), 'finish', true,
        );
        self::assertSame([], $finishes($successor, 'b'));

        $this->network->within('s', static fn () => Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Closed));
        $this->network->run();
        $this->advance(8);
        self::assertSame('closed', $this->assertComplete('b', 0)->browserEntrance);
        self::assertCount(1, $finishes($successor, 'b'));
        self::assertSame([], $finishes($this->pipe, 'a'));
    }

    /** A source that has begun still names its entrance open for a moment, and its drain already counts. */
    public function testARunningDrainIsNoReplacementAndTheLossOfTheLastEntranceIsLoggedOncePerLoss(): void
    {
        $this->add('m', NodeRole::Master);
        $link = $this->network->link('m', 'a');
        $this->network->run();
        $this->network->within('a', static fn () => Hilos::$cluster->leadership()->tick(1002.2));
        $this->network->run();
        $this->entrance('m', null);
        $this->openEntrance('a');
        $this->advance(3);
        $request = function (string $node): NodeDrainReport {
            $this->network->within('a', fn () => Hilos::$cluster->nodeDrainControl()->request($node, $this->answer(...)));
            $this->network->run();
            return end($this->reports);
        };
        self::assertSame('in_progress', $request('m')->status);
        self::assertSame('open', $this->entranceSeenBy('a', 'm'));
        // The leader has checked the source by now: of all that keeps 'm' from replacing 'a', only the open pass is left.
        $this->advance(1);
        $control = $this->network->within('a', static fn (): NodeDrainControl => Hilos::$cluster->nodeDrainControl());
        $held = static fn (string $field): mixed => new ReflectionProperty(NodeDrainControl::class, $field)->getValue($control);
        self::assertSame([['m'], [], [], null], [array_keys($held('passes')), $held('waiting'), $held('sources'), $held('scan')]);
        self::assertSame('open', $this->entranceSeenBy('a', 'm'));
        $refused = $request('a');
        self::assertSame(['a', 'refused', 'no_browser_entrance', 'open'], [$refused->nodeId, $refused->status, $refused->reason, $refused->mode]);

        $name = function (BrowserEntranceState $state): void {
            $this->network->within('a', static fn () => Hilos::$cluster->noteBrowserEntrance($state));
            $this->network->run();
        };
        $name(BrowserEntranceState::Closed);
        self::assertSame(0, $this->entranceLossesLogged());
        $link->cut();
        $this->network->run();
        $this->network->outlast('a', 'm');
        self::assertSame(1, $this->entranceLossesLogged(), 'The departure of the node with the last open entrance is a loss');
        $name(BrowserEntranceState::Leaving);
        self::assertSame(1, $this->entranceLossesLogged());
        $name(BrowserEntranceState::Open);
        $name(BrowserEntranceState::Closed);
        self::assertSame(2, $this->entranceLossesLogged());
    }

    /** A planned departure takes the entrance at the word of the leaving master, while its session is still alive. */
    public function testTheAnnouncedLeaveOfTheMasterWithTheLastOpenEntranceIsALossForARunningDrain(): void
    {
        $this->add('m', NodeRole::Master);
        $this->network->link('m', 'a');
        $this->network->run();
        $this->entrance('s', BrowserEntranceState::Leaving);
        $this->openEntrance('m');
        $this->advance(3);
        $this->beginDrain();
        self::assertSame(['leaving', 'open'], [$this->entranceSeenBy('a', 's'), $this->entranceSeenBy('a', 'm')]);
        self::assertSame(0, $this->entranceLossesLogged());

        $leaving = $this->network->server('m');
        $this->network->within('m', static fn () => $leaving->prepareShutdown());
        $this->network->run();
        $held = Closure::bind(fn (): PeerNodeSession => $this->sessions['m'], $this->network->server('a'), PeerServer::class)();
        self::assertTrue($held->announcedLeave, 'The session outlives the announcement');
        self::assertNull($held->session->endReason());
        self::assertNull($this->entranceSeenBy('a', 'm'));
        self::assertSame(1, $this->entranceLossesLogged());
        self::assertSame('leaving', $this->entranceSeenBy('a', 's'), 'The leader leaves the entrances as they are');
    }

    /**
     * @param string $node Node that gets a browser entrance behind the port
     * @param ?BrowserEntranceState $withdrawn State the entrance names when it is withdrawn, null for no word yet
     * @param bool $returns Whether the port comes back as soon as it is restored
     * @return object{calls: list<string>} Stand-in for the master behind the port, with the calls it took
     */
    private function entrance(string $node, ?BrowserEntranceState $withdrawn, bool $returns = true): object
    {
        $entrance = new class ($withdrawn, $returns) implements BrowserEntrance {
            /** @var list<string> Calls in order */
            public array $calls = [];

            public function __construct(private readonly ?BrowserEntranceState $withdrawn, private readonly bool $returns)
            {
            }

            public function withdraw(): void
            {
                $this->calls[] = 'withdraw';
                if ($this->withdrawn !== null) {
                    Hilos::$cluster->noteBrowserEntrance($this->withdrawn);
                }
            }

            public function restore(): void
            {
                $this->calls[] = 'restore';
                if ($this->returns) {
                    Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Open);
                }
            }
        };
        $this->network->within($node, static fn () => Hilos::$cluster->registerBrowserEntrance($entrance));
        $this->openEntrance($node);
        return $entrance;
    }

    /** @param string $node Scripted peer, which starts without the listener that registers its announcer */
    private function openEntrance(string $node): void
    {
        $server = $this->network->server($node);
        $this->network->within($node, static function () use ($server): void {
            Hilos::$cluster->registerLocalAnnouncer($server);
            Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Open);
        });
        $this->network->run();
    }

    private function entranceSeenBy(string $observer, string $node): ?string
    {
        return $this->network->within($observer, static fn (): ?string => Hilos::$cluster->registry()->node($node)?->browserEntrance?->value);
    }

    /** @return int Lines node 'a' wrote about the loss of the last open browser entrance */
    private function entranceLossesLogged(): int
    {
        return substr_count((string)file_get_contents($this->root . '/a/daemon.log'), 'No master takes browsers');
    }

    private function add(string $id, NodeRole $role): void
    {
        $directory = $this->root . '/' . $id;
        mkdir($directory, recursive: true);
        file_put_contents($directory . '/daemon.log', '');
        $clock = function () use ($id): int {
            if ($id === 'a' && $this->onLeaderRequestClock !== null) {
                $read = $this->onLeaderRequestClock;
                $this->onLeaderRequestClock = null;
                $read();
            }
            return $this->nowMs;
        };
        $this->network->addNode($id, $role, $id === 'b' ? [] : ['slots=10'], requestNowMs: $clock,
            logFile: $directory . '/daemon.log', stateDirectory: $directory);
        $this->mount($id);
    }

    private function prepareElection(): ScriptedPeerPipe
    {
        $this->add('b', NodeRole::Master);
        $this->add('t', NodeRole::Slave);
        $successor = $this->network->link('s', 'b');
        $this->firstTarget = $this->network->link('t', 'a');
        $this->nextTarget = $this->network->link('t', 'b');
        $this->network->link('s', 't');
        $this->network->run();
        $this->network->within('a', static function (): void {
            Hilos::$cluster->placementModeControl()->change('a', NodePlacementMode::Blocked, static function (NodePlacementModeOutcome $mode): void {
                self::assertSame(NodePlacementModeResult::Applied, $mode->result);
            });
        });
        $this->advance(3);
        return $successor;
    }

    private function electSuccessor(): void
    {
        $this->network->within('a', static function (): void {
            Hilos::$cluster->leadership()->noteTermSeen(2, 'b');
            self::assertFalse(Hilos::$cluster->leadership()->amLeader());
        });
        $this->network->within('b', static function (): void {
            $leader = Hilos::$cluster->leadership();
            $leader->noteTermSeen(1, 'a');
            $leader->tick(1000.0);
            $leader->tick(1002.0);
            self::assertSame([true, 'b', 2], [$leader->hasQuorum(), $leader->leaderId(), $leader->term()]);
        });
        $this->network->run();
        self::assertSame('b', $this->network->within('s', static fn () => Hilos::$cluster->leadership()->leaderId()));
    }

    private function startDrainWhileOwnerWaitsOnDestination(): NodeDrainReport
    {
        $this->advance(3);
        $this->placeOnSource('plain');
        $this->placeOnSource('owner');
        $this->network->within('a', static fn () =>
            Hilos::$cluster->placement()->movePlanned('owner', null, static function (MoveEnd $end): void {}));
        $this->advance(3);
        $this->onlyCopy('owner', 'a');
        $this->beginDrain();
        $this->untilPut(NodeDrainEntry::MOVING);
        $before = $this->progressOf('a');
        self::assertSame(['plain'], array_column($before->remaining, 'agentType'));
        self::assertSame([['owner', null]], $this->executors['s']->revoked);
        return $before;
    }

    private function returnOwner(): NodeDrainReport
    {
        $destination = $this->onlyCopy('owner', 'a');
        $this->network->within('a', static fn () =>
            Hilos::$cluster->placement()->noteAgentStartFailed('owner', null, 'worker unavailable', placementId: $destination));
        $this->network->run();
        $this->started('s', 'owner');
        return $this->progressOf('a');
    }

    /** @param NodePlacementMode $mode Next mode requested by the current leader */
    private function changeSourceMode(NodePlacementMode $mode): void
    {
        $this->changeMode('s', $mode);
    }

    private function changeMode(string $node, NodePlacementMode $mode): void
    {
        $this->network->within('a', static function () use ($node, $mode): void {
            Hilos::$cluster->placementModeControl()->change($node, $mode, static function (NodePlacementModeOutcome $outcome) use ($mode): void {
                self::assertSame($mode, $outcome->mode);
                self::assertTrue($outcome->confirmed);
            });
        });
        $this->network->run();
    }

    /**
     * @param PeerStopAgentDTO $stop Previously issued exact order
     * @param Closure(PeerRequestOutcome): void $reply Observes the new transport request's outcome
     */
    /** @return array<string, mixed> The one Stop positioned on the pipe, including its transport envelope */
    private function stopFields(ScriptedPeerPipe $pipe, ?string $heldAt = null): array
    {
        $held = $heldAt === null ? null : $pipe->endFor($heldAt)->heldInput();
        $lines = $held === null ? $pipe->deliveredFrames('a') : explode("\n", $held);
        $stops = array_values(array_filter($lines, static fn (string $line): bool =>
            ScriptedPeerTransport::frameType($line) === PeerStopAgentDTO::MESSAGE_TYPE));
        self::assertCount(1, $stops, 'The sender must position exactly one Stop in this session');
        return json_decode($stops[0], true);
    }

    private function repeatStop(PeerStopAgentDTO $stop, Closure $reply): void
    {
        $this->network->within('a', fn () => $this->network->server('a')->request('s', $stop, $reply));
        $this->network->run();
    }

    private function assertStopRefused(PeerStopAgentDTO $stop, DeliveryRefusalReason $reason, ?int $until = null): void
    {
        $request = array_find($this->pipe->deliveredFrames('a'), static function (string $line) use ($stop): bool {
            return ScriptedPeerTransport::frameType($line) === PeerStopAgentDTO::MESSAGE_TYPE
                && PeerStopAgentDTO::fromWire($line)->stopId === $stop->stopId;
        });
        self::assertNotNull($request);
        $number = PeerRequestWire::envelopeOf(json_decode($request, true))->requestId;
        $outcomes = $this->delivered($this->pipe, 's', PeerRequestOutcomeDTO::class);
        $outcome = array_find($outcomes, static fn (PeerRequestOutcomeDTO $answer): bool => $answer->requestId === $number);
        self::assertEquals(new PeerRequestOutcomeDTO($number, DeliveryOutcome::Refused, $reason, until: $until), $outcome);
    }

    private function beginDrain(): void
    {
        $this->network->within('a', fn () => Hilos::$cluster->nodeDrainControl()->request('s', $this->answer(...)));
        $this->network->run();
        self::assertSame('in_progress', end($this->reports)->status);
    }

    /** @return array<string, mixed> This node's own answer to an inspection, the same twice in a row */
    private function inspection(string $node): array
    {
        return $this->network->within($node, static function (): array {
            $inspection = Hilos::$cluster->inspect();
            self::assertEquals($inspection, Hilos::$cluster->inspect());
            return $inspection;
        });
    }

    private function leaderLog(): string
    {
        return (string)file_get_contents($this->root . '/a/daemon.log');
    }

    /**
     * @param string $origin Node the operator gives the command to
     * @param bool $cancelDrain Consent to end the drain of the source
     * @return NodeUncordonOutcome|ClusterLeaderCommandEnd The one answer that node got
     */
    private function uncordon(string $origin, bool $cancelDrain = false): NodeUncordonOutcome|ClusterLeaderCommandEnd
    {
        $answers = [];
        $this->sendUncordon($origin, $cancelDrain, $answers);
        self::assertCount(1, $answers);
        return $answers[0];
    }

    /**
     * @param string $origin Node the operator gives the command to, never the leader
     * @param bool $cancelDrain Consent to end the drain of the source
     * @param list<NodeUncordonOutcome|ClusterLeaderCommandEnd> $answers Receives every answer of the command
     */
    private function sendUncordon(string $origin, bool $cancelDrain, array &$answers): void
    {
        $deadlineAtMs = $this->nowMs + PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS;
        $this->network->within($origin, static function () use ($cancelDrain, $deadlineAtMs, &$answers): void {
            Hilos::$cluster->leaderCommands()->uncordon('s', $cancelDrain, $deadlineAtMs,
                static function (NodeUncordonOutcome|ClusterLeaderCommandEnd $outcome) use (&$answers): void {
                    $answers[] = $outcome;
                });
        });
        self::assertSame([], $answers, 'The command goes to another node');
        $this->network->run();
    }

    /** @return NodeUncordonOutcome Refusal for the first drain of the source, still blocked at revision 1 */
    private function drainActive(): NodeUncordonOutcome
    {
        $placement = new NodePlacementModeOutcome(
            NodePlacementModeResult::Refused, NodePlacementModeRefusal::DrainActive, NodePlacementMode::Blocked, 1, true,
        );
        return new NodeUncordonOutcome($placement, 'in_progress', null, null);
    }

    /** @return NodeUncordonOutcome Success after the first drain of the source, which declares room for work */
    private function reopened(string $drain, BrowserEntranceState $entrance): NodeUncordonOutcome
    {
        $placement = new NodePlacementModeOutcome(NodePlacementModeResult::Applied, null, NodePlacementMode::Open, 2, true);
        return new NodeUncordonOutcome($placement, $drain, NodeWorkReadiness::Ready, $entrance);
    }

    private function progressOf(string $leader, ?NodeDrainReport $key = null): NodeDrainReport
    {
        $before = count($this->reports);
        $this->network->within($leader, fn () => Hilos::$cluster->nodeDrainControl()->status('s', $this->answer(...), $key?->start, $key?->revision));
        $this->network->run();
        self::assertCount($before + 1, $this->reports);
        return end($this->reports);
    }

    private function assertComplete(string $leader, int $total): NodeDrainReport
    {
        $final = $this->progressOf($leader);
        self::assertSame(['complete', $total, $total, [], []], [$final->status, $final->total, $final->moved, $final->remaining, $final->withdrawn]);
        $this->advance(5);
        self::assertEquals($final, $this->progressOf($leader, $final));
        return $final;
    }

    /**
     * @param string $state Entry state to observe
     * @param ?ScriptedPeerPipe $pipe Source connection of the leader, defaulting to the original
     * @param string $sender Leader issuing the write
     * @return array{PeerNodeDrainDTO, int} Delivered update and its request number on that connection
     */
    private function untilPut(string $state, ?ScriptedPeerPipe $pipe = null, string $sender = 'a'): array
    {
        for ($turn = 0; $turn < 15; ++$turn) {
            $this->advance(1);
            foreach (($pipe ?? $this->pipe)->deliveredFrames($sender) as $line) {
                if (ScriptedPeerTransport::frameType($line) !== PeerNodeDrainDTO::MESSAGE_TYPE) {
                    continue;
                }
                $fields = json_decode($line, true);
                $request = PeerNodeDrainDTO::fromArray($fields);
                if ($request->entry?->state === $state) {
                    return [$request, PeerRequestWire::envelopeOf($fields)->requestId];
                }
            }
        }
        self::fail("No drain update for {$state}");
    }

    private function assertHeldDrainReceipt(ScriptedPeerPipe $pipe, string $leader, PeerNodeDrainDTO $put, int $number): void
    {
        $held = $pipe->endFor($leader)->heldInput();
        self::assertNotNull($held);
        $receipt = array_find(explode("\n", $held), static function (string $line) use ($number): bool {
            return ScriptedPeerTransport::frameType($line) === PeerRequestOutcomeDTO::MESSAGE_TYPE
                && json_decode($line, true)[PeerRequestOutcomeDTO::FIELD_REQUEST_ID] === $number;
        });
        self::assertNotNull($receipt);
        $outcome = PeerRequestOutcomeDTO::fromArray(json_decode($receipt, true));
        self::assertSame(DeliveryOutcome::Done, $outcome->outcome);
        self::assertInstanceOf(PeerNodeDrainStatusDTO::class, $outcome->reply);
        self::assertTrue($outcome->reply->matchesRequest($put));
        self::assertSame($put->version + 1, $outcome->reply->version);
        self::assertTrue($this->drainSource()->stillCurrent($outcome->reply));
    }

    private function started(string $node, string $type): void
    {
        $order = $this->onlyCopy($type, $node);
        $this->network->within($node, static fn () => Hilos::$cluster->placement()->noteAgentStarted($type, null, placementId: $order));
        $this->network->run();
    }

    private function confirmed(string $node, string $type, string $host): ?PlacementId
    {
        return $this->network->within($node, static fn () => Hilos::$cluster->placement()->confirmedWorkerOrder($type, $host));
    }

    private function onlyCopy(string $type, string $host): PlacementId
    {
        $copies = [];
        foreach (array_keys($this->executors) as $node) {
            $id = $this->network->within($node, static fn () => Hilos::$cluster->placement()->localPlacementId($type));
            if ($id !== null) {
                $copies[$node] = $id;
            }
        }
        self::assertSame([$host], array_keys($copies));
        return $copies[$host];
    }

    /** @return list<string> Agent types sent to the destination by the two successive leaders */
    private function targetOrders(): array
    {
        return array_column([
            ...$this->delivered($this->firstTarget, 'a', PeerPlaceAgentDTO::class),
            ...$this->delivered($this->nextTarget, 'b', PeerPlaceAgentDTO::class),
        ], 'agentType');
    }

    /**
     * @template T of PeerDTO
     * @param ScriptedPeerPipe $pipe Connection to inspect
     * @param string $from Sender
     * @param class-string<T> $class Frame type
     * @return list<T> Matching frames in delivery order
     */
    private function delivered(ScriptedPeerPipe $pipe, string $from, string $class): array
    {
        return array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames($from)),
            static fn (PeerDTO $frame): bool => $frame instanceof $class));
    }

    private function placeOnSource(string $type): void
    {
        $this->network->within('a', static fn () => Hilos::$cluster->placement()->placeAgentOnNode($type, null, 's'));
        $this->advance(3);
        $this->network->within('s', static function () use ($type): void {
            $placement = Hilos::$cluster->placement();
            $placement->noteAgentStarted($type, null, placementId: $placement->localPlacementId($type));
        });
        $this->advance(3);
    }

    private function advance(int $turns): void
    {
        for ($turn = 0; $turn < $turns; ++$turn) {
            foreach (array_keys($this->executors) as $node) {
                $this->network->within($node, static fn () => Hilos::$cluster->placement()->tick(1002.1));
            }
            $this->network->run();
        }
    }

    private function mount(string $id): void
    {
        $server = $this->network->server($id);
        $this->network->within($id, function () use ($id, $server): void {
            self::assertNull(Hilos::$cluster->nodeDrainControl());
            $this->executors[$id] = new FakePlacementExecutor();
            $placement = new ClusterPlacement($id, $server, $this->executors[$id]);
            $voters = $id === 'm' ? ['a'] : [$id];
            $leadership = in_array($id, ['a', 'b', 'm'], true)
                ? PeerTestVoting::coordinator(
                    new ClusterConsensusConfig($id, $voters, 1, 1000, 1000, 100), $server, new PlacementEvents($placement),
                )
                : new MembershipLeadership();
            Closure::bind(static function () use ($server, $placement, $leadership): void {
                $server->placement = $placement;
                if ($leadership instanceof ClusterCoordinator) {
                    $server->coordinator = $leadership;
                } else {
                    $server->membershipLeadership = $leadership;
                }
            }, null, PeerServer::class)();
            Hilos::$cluster->registerLeadership($leadership);
            Hilos::$cluster->registerPlacement($placement);
            $server->registerHostedAgentsTopic($placement, rejoinStops: true);
            $server->registerPlacementViewTopic($placement);
            $server->bindLeaderCommands();
            self::assertNotNull(Hilos::$cluster->nodeDrainControl());
            self::assertNotNull(Hilos::$cluster->leaderCommands());
            if ($id === 'a') {
                $leadership->tick(1000.0);
                $leadership->tick(1002.0);
            }
        });
    }

    private function answer(NodeDrainReport $report): void
    {
        $this->reports[] = $report;
    }

    /** @return NodeDrainSource Remote process's owner of the deferred read and collection */
    private function drainSource(): NodeDrainSource
    {
        return new ReflectionProperty(PeerServer::class, 'drainSource')->getValue($this->network->server('s'));
    }

    /** @return list<string> Mode and drain operations delivered to the remote source */
    private function operations(): array
    {
        $operations = [];
        foreach ($this->pipe->deliveredFrames('a') as $line) {
            $type = ScriptedPeerTransport::frameType($line);
            if ($type === PeerPlacementModeDTO::MESSAGE_TYPE) {
                $operations[] = json_decode($line, true)[PeerPlacementModeDTO::FIELD_MODE];
            } elseif ($type === PeerNodeDrainDTO::MESSAGE_TYPE) {
                $operations[] = json_decode($line, true)[PeerNodeDrainDTO::FIELD_ACTION];
            }
        }
        return $operations;
    }
}
