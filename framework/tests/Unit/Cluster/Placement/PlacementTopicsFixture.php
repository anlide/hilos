<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\LeadershipTerm;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Hilos;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentRemoval;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopic;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopicSession;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PeerTopicPicture;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Cluster\Peer\Topic\PlacementViewPicture;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use Closure;
use ReflectionMethod;
use ReflectionProperty;
use WeakMap;
use WeakReference;

/** Delivers accepted topic frames to isolated placement coordinators without a socket. */
final class PlacementTopicsFixture
{
    /** @var ?WeakMap<ClusterPlacement, WeakReference<self>> Current fixture per isolated coordinator */
    private static ?WeakMap $installed = null;

    private readonly PeerServer $server;
    public readonly PeerPlacementTopic $original;

    /** @var array<string, PeerNodeSession> Exact sources of the prepared copies */
    private array $sources = [];

    /** @var array<string, list<PeerDTO>> Numbered frames admitted for each subscribed destination */
    private array $frames = [];

    public function __construct(
        string $self, private readonly ClusterPlacement $placement, private readonly bool $rejoinStops = false, ?PeerServer $server = null,
    ) {
        $this->server = $server ?? new PeerServer('127.0.0.1', 0, NodeIdentity::of($self, $self, NodeRole::Master, []),
            [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $hosted = $this->server->registerHostedAgentsTopic($placement, rejoinStops: $rejoinStops);
        $mesh = new ReflectionProperty(ClusterPlacement::class, 'mesh')->getValue($placement);
        $placement->bindHostedAgentsTopic(
            $hosted,
            fn (): iterable => $this->sources,
            static fn (PeerNodeSession $held): ?Closure => method_exists($mesh, 'refusalStopRoute') ? $mesh->refusalStopRoute($held->nodeId) : null,
        );
        $this->original = $this->server->registerPlacementViewTopic($placement);
        self::$installed ??= new WeakMap();
        self::$installed[$placement] = WeakReference::create($this);
    }

    public static function forPlacement(ClusterPlacement $placement): self
    {
        $current = (self::$installed[$placement] ?? null)?->get();
        if ($current !== null) {
            return $current;
        }
        $node = new ReflectionProperty(ClusterPlacement::class, 'selfNodeId')->getValue($placement);
        return new self($node, $placement);
    }

    /** Delivers the source's view and advances the follower's ready observation. */
    public static function receiveView(ClusterPlacement $placement, string $node, PlacementView $view): void
    {
        self::forPlacement($placement)->view($node, $view);
        new ReflectionMethod(ClusterPlacement::class, 'confirmPlacementTopicView')->invoke($placement);
    }

    /** Establish the independent leadership knowledge used by a directly driven host. */
    public static function recognize(ClusterPlacement $host, string $leader, int $term): void
    {
        $prior = Hilos::$cluster;
        $context = Hilos::$cluster ??= new ClusterContext();
        $leadership = $context->leadership();
        if ($leadership instanceof MembershipLeadership) {
            $leadership->refresh([$leader => new MembershipLeadershipClaim($term, true)]);
            $host->recognizeHostedPlacementLeader($leader, $term);
            $host->onMembershipLeadershipChanged();
            return;
        }
        if ($leadership instanceof LeadershipTerm) {
            $host->recognizeHostedPlacementLeader($leader, $term);
            $host->onMembershipLeadershipChanged();
            return;
        }
        try {
            $membership = new MembershipLeadership();
            $context->registerLeadership($membership);
            $membership->refresh([$leader => new MembershipLeadershipClaim($term, true)]);
            $host->recognizeHostedPlacementLeader($leader, $term);
        } finally {
            $context->registerLeadership($leadership);
            Hilos::$cluster = $prior;
        }
    }

    /** @param string $node Host supplying its complete local picture */
    public function hosted(string $node, HostedAgentsPicture $picture): void
    {
        $this->receive($node, PeerTopicName::HostedAgents, $picture);
    }

    /** @param string $node Host supplying an exact removal from its current picture */
    public function removed(string $node, HostedAgentRemoval $removal): void
    {
        $this->change($node, new HostedAgentsChange($removal));
    }

    /** Applies the source's next addressed fact to its continuous exact copy. */
    public function change(string $node, HostedAgentsChange $change): void
    {
        $delivery = $this->delivery($node, PeerTopicName::HostedAgents);
        $delivery->receive(new PeerTopicChangeDTO(PeerTopicName::HostedAgents, $delivery->copyVersion() + 1, $change));
    }

    /** @param string $node Source supplying the placement original */
    public function view(string $node, PlacementView $view): void
    {
        $this->receive($node, PeerTopicName::PlacementView, new PlacementViewPicture($view));
    }

    /** @return list<PeerDTO> The real first snapshots admitted for an exact recipient */
    public function subscribe(string $node): array
    {
        $held = $this->session($node);
        $this->frames[$node] = [];
        $held->session->attach(static function (): void {}, 0, function (PeerSession $session, int $first, int $last) use ($node): void {
            while (($envelope = $session->takeNext($last, 0)) !== null) {
                $this->frames[$node][] = PeerDTO::fromWire($envelope->payload);
            }
        });
        $this->server->startPlacementTopic($held, PeerTopicName::HostedAgents);
        $this->server->startPlacementTopic($held, PeerTopicName::PlacementView);
        return $this->frames[$node];
    }

    /** @return list<PeerDTO> All positioned frames since subscribing the recipient */
    public function frames(string $node): array
    {
        return $this->frames[$node];
    }

    /** @param string $node Peer whose exact session and copies ended */
    public function retire(string $node): PeerPlacementTopicSession
    {
        $held = $this->sources[$node];
        $delivery = $held->placementTopic(PeerTopicName::HostedAgents) ?? $this->delivery($node, PeerTopicName::HostedAgents);
        $this->placement->closeHostedSnapshotWait($held);
        $held->retirePlacementTopics();
        unset($this->sources[$node]);
        Closure::bind(static function (PeerServer $server, PeerNodeSession $held): void {
            unset($server->sessions[$held->nodeId]);
            $slot = array_search($held, $server->sessionsBySlot, true);
            if ($slot !== false) {
                unset($server->sessionsBySlot[$slot]);
                $server->sessionIndex->remove($slot);
            }
        }, null, PeerServer::class)($this->server, $held);
        return $delivery;
    }

    /** Opens the new exact generation and drives the ordinary Stop replay position. */
    public function reconnect(string $node, ?Closure $refusedStopRoute = null): PeerNodeSession
    {
        if (isset($this->sources[$node])) {
            $this->retire($node);
        }
        $held = $this->session($node);
        $this->placement->replayHostedStops($held, $refusedStopRoute);
        return $held;
    }

    public function session(string $node): PeerNodeSession
    {
        $registry = new ReflectionProperty(PeerServer::class, 'sessions');
        $sessions = $registry->getValue($this->server);
        $held = $sessions[$node] ?? null;
        if ($held === null) {
            $held = new PeerNodeSession($this->server, $node, $node, $node, static function (): void {});
            Closure::bind(static function (PeerServer $server, PeerNodeSession $held): void {
                $slot = ++$server->sessionSequence;
                $server->sessions[$held->nodeId] = $held;
                $server->sessionsBySlot[$slot] = $held;
                ($server->sessionIndex ??= new SignalHoldIndex())->add($slot);
            }, null, PeerServer::class)($this->server, $held);
        }
        $this->sources[$node] = $held;
        if ($this->rejoinStops) {
            $this->placement->openHostedStopSession($held);
        }
        return $held;
    }

    private function receive(string $node, PeerTopicName $topic, PeerTopicPicture $picture): void
    {
        $delivery = $this->delivery($node, $topic);
        $delivery->receive(new PeerTopicSnapshotDTO($topic, $delivery->copyVersion() + 1, $picture));
    }

    public function delivery(string $node, PeerTopicName $topic): PeerPlacementTopicSession
    {
        return new ReflectionMethod(PeerServer::class, 'placementTopicSession')->invoke($this->server, $this->session($node), $topic);
    }
}
