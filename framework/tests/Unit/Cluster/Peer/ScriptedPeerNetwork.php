<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Peer\PeerDial;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerMarkers;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Server\AbstractServer;
use ReflectionProperty;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use Throwable;

/**
 * A cut after a chosen frame or a hold in one direction needs a window shorter than a stand tick.
 * Stand scenarios exercise the whole chain; here real peer servers take turns on scripted pipes.
 */
final class ScriptedPeerNetwork
{
    public const int MAX_ROUNDS = 1000;

    private readonly ?EnvAccessor $previousEnv;
    private readonly ?ClusterContext $previousCluster;
    private readonly ?SignalRouter $previousRouter;
    private readonly ?RtContext $previousRt;
    /** @var array<string, string|false> Process values displaced by the shared test environment */
    private array $previousSettings = [];
    /** @var array<string, ScriptedPeerNode> Nodes in tick order */
    private array $nodes = [];
    /** @var array<int, ScriptedPeerPipe> Pipes in creation order, starting at one */
    private array $pipes = [];
    /** @var list<string> */
    private array $events = [];
    private bool $closed = false;

    /**
     * @param int $readBufferBytes Bytes a scripted peer can read in one turn
     * @param bool $useConfiguredLiveness Keep the configured keepalive and session deadlines for timer scenarios
     * @param list<EnvConstants> $catalogDefaults Settings to read from the catalog until this network closes
     */
    public function __construct(
        int $readBufferBytes = ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES,
        bool $useConfiguredLiveness = false,
        array $catalogDefaults = [],
    ) {
        $this->previousEnv = Hilos::$env;
        $this->previousCluster = Hilos::$cluster;
        $this->previousRouter = Hilos::$sr;
        $this->previousRt = Hilos::$rt;
        Hilos::$env = new EnvAccessor();
        $settings = [
            'SOCKET_READ_BUFFER_SIZE' => (string)$readBufferBytes,
            'CLUSTER_ENABLED' => 'true',
        ];
        if (!$useConfiguredLiveness) {
            $settings['CLUSTER_LINK_KEEPALIVE_INTERVAL_MS'] = '60000';
            $settings['CLUSTER_LINK_TIMEOUT_MS'] = '60000';
        }
        foreach ($catalogDefaults as $setting) {
            $settings[$setting->name] = null;
        }
        foreach ($settings as $key => $value) {
            $this->previousSettings[$key] = getenv($key);
            putenv($value === null ? $key : $key . '=' . $value);
        }
    }

    /**
     * @param string $nodeId Unique id within this network
     * @param NodeRole $role Role to announce
     * @param list<string> $capabilities Tags to announce
     * @param ?SignalRouter $router Router for this incarnation
     * @param ?RtContext $rt Runtime for this incarnation
     * @param ?Closure(): int $requestNowMs Request clock for this node
     * @param ?Closure(): float $rtSnapshotNow Monotonic RT answer clock for this node
     * @param ?int $resendWindowBytes Override for this node's configured resend window
     * @param array<string, string> $startupSettings Process settings for constructing this node's server and links
     * @param ?string $logFile File receiving this node's logger output during its turns
     * @param ?string $stateDirectory Directory of this node's daemon log, kept across its restarts
     * @param ?PeerMarkers $markers Markers of this node, kept across its restarts, or null for the ones the test mesh shares
     * @param ?list<string> $initialVoters Use the real voter file and this list for a master, or the synthetic voting fixture when null
     */
    public function addNode(
        string $nodeId,
        NodeRole $role = NodeRole::Master,
        array $capabilities = [],
        ?SignalRouter $router = null,
        ?RtContext $rt = null,
        ?Closure $requestNowMs = null,
        ?Closure $rtSnapshotNow = null,
        ?int $resendWindowBytes = null,
        array $startupSettings = [],
        ?string $logFile = null,
        ?string $stateDirectory = null,
        ?PeerMarkers $markers = null,
        ?array $initialVoters = null,
    ): void {
        if (isset($this->nodes[$nodeId])) {
            throw new InvalidArgumentException("Node '{$nodeId}' already exists");
        }
        $this->nodes[$nodeId] = new ScriptedPeerNode(
            $nodeId, $role, $capabilities, $router, $rt, $requestNowMs, $rtSnapshotNow, $resendWindowBytes, $startupSettings, $logFile,
            $stateDirectory, $markers, $initialVoters,
        );
    }

    /**
     * @param string $dialerNodeId Node opening the link
     * @param string $acceptorNodeId Node answering the hello
     * @param int $capacityBytes Maximum unread bytes per direction
     * @param bool $delayDialerTls Whether the dialer waits for manual TLS completion
     * @param bool $delayAcceptorTls Whether the acceptor waits for manual TLS completion
     * @param ?PeerAddress $knownDialAddress Target address for a dial that already knows the acceptor's id
     * @param ?PeerAddress $seedAddress Target address for a seed that learns the acceptor's id from TLS
     * @param bool $held Whether both directions are held from the first byte
     * @return ScriptedPeerPipe Connection the scenario can hold or cut
     */
    public function link(
        string $dialerNodeId,
        string $acceptorNodeId,
        int $capacityBytes = ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES,
        bool $delayDialerTls = false,
        bool $delayAcceptorTls = false,
        ?PeerAddress $knownDialAddress = null,
        ?PeerAddress $seedAddress = null,
        bool $held = false,
    ): ScriptedPeerPipe {
        $dialer = $this->node($dialerNodeId);
        $acceptor = $this->node($acceptorNodeId);
        $number = count($this->pipes) + 1;
        $pipe = new ScriptedPeerPipe($dialerNodeId, $acceptorNodeId, $capacityBytes, $delayDialerTls, $delayAcceptorTls);
        if ($held) {
            $pipe->hold($dialerNodeId);
            $pipe->hold($acceptorNodeId);
        }
        $this->pipes[$number] = $pipe;
        $this->events[] = "p{$number} open {$dialerNodeId}>{$acceptorNodeId}";
        $pipe->afterCut(function () use ($number): void {
            $this->events[] = "p{$number} cut";
        });
        $pipe->onVanish = function (string $nodeId) use ($number): void {
            $this->events[] = "p{$number} vanished {$nodeId}";
        };
        $dial = null;
        if ($knownDialAddress !== null) {
            $dial = new PeerDial($knownDialAddress);
            $dial->remoteNodeId = $acceptorNodeId;
        } elseif ($seedAddress !== null) {
            $dial = new PeerDial($seedAddress);
        }
        foreach ([$dialer, $acceptor] as $node) {
            $isDialer = $node === $dialer;
            $end = $pipe->endFor($node->id);
            $from = $isDialer ? $acceptorNodeId : $dialerNodeId;
            $end->onFrameRead = function (string $line) use ($number, $from, $node): void {
                $frameType = ScriptedPeerTransport::frameType($line);
                if ($frameType !== null) {
                    $this->events[] = "p{$number} {$from}>{$node->id} {$frameType}";
                }
            };
            $onDrop = function () use ($node, $number, $end): void {
                $end->onFrameRead = null;
                $this->events[] = "{$node->id} closed p{$number}";
            };
            $node->within(fn () => $node->attach($pipe, $isDialer, $onDrop, $isDialer ? $dial : null));
        }

        return $pipe;
    }

    /**
     * @param string $nodeId Node whose process-local state and connections to discard
     * @param bool $silently Whether neighbors keep their old links open
     * @param ?RtContext $rt Runtime mounted for the replacement process
     * @param ?Closure(): int $requestNowMs Request clock for this incarnation
     * @param ?list<string> $capabilities Changed startup tags, or null to reuse the original configuration
     * @param ?PeerMarkers $markers Changed markers, or null to reuse the original configuration
     */
    public function restart(
        string $nodeId, bool $silently = false, ?RtContext $rt = null, ?Closure $requestNowMs = null, ?array $capabilities = null,
        ?PeerMarkers $markers = null,
    ): void {
        $old = $this->node($nodeId);
        $replacement = new ScriptedPeerNode(
            $nodeId, $old->role, $capabilities ?? $old->capabilities, null, $rt, $requestNowMs,
            resendWindowBytes: $old->resendWindowBytes, startupSettings: $old->startupSettings, logFile: $old->logFile,
            stateDirectory: $old->stateDirectory, markers: $markers ?? $old->markers, initialVoters: $old->initialVoters,
        );
        try {
            $old->within($silently ? $old->vanish(...) : $old->disconnect(...));
        } finally {
            $this->nodes[$nodeId] = $replacement;
            $this->events[] = "{$nodeId} restarted";
        }
    }

    /**
     * Tick each server once per round until buffered reads, traffic and connection changes settle.
     *
     * @param string ...$nodeIds Nodes that take the turns, or none for every node
     */
    public function run(string ...$nodeIds): void
    {
        $nodes = $nodeIds === [] ? $this->nodes : array_map($this->node(...), $nodeIds);
        $readBufferReady = Closure::bind(static fn (PeerLink $link): bool => $link->readBufferReady, null, AbstractClient::class);
        $reportWaiting = Closure::bind(static fn (PeerLink $link): bool => $link->nodeReportRead !== null
            || ($link->inputCursor->scanDeferred && $link->inputCursor->markedType() === PeerProtectedModeNodeReportDTO::MESSAGE_TYPE),
            null, PeerLink::class);
        $runnableRead = static fn (PeerLink $link): bool => $readBufferReady($link) && !$reportWaiting($link);
        $outcomesPending = Closure::bind(
            static fn (PeerServer $server): bool => $server->dialLoop === null
                && ($server->sessionOutcomes->hasPending() || $server->requests->hasPending()),
            null, PeerServer::class,
        );
        for ($round = 0; $round < self::MAX_ROUNDS; ++$round) {
            $bytes = $this->movedBytes();
            $events = count($this->events);
            $continuedRead = false;
            $continuedOutcomes = false;
            foreach ($nodes as $node) {
                $node->within(static function () use ($node, $runnableRead, &$continuedRead): void {
                    // A buffered read can find bytes or EOF. A native report waits for its next dispatch allowance.
                    $continuedRead = $continuedRead || array_any($node->server->getClients(), $runnableRead);
                    $node->server->onTick();
                });
                $continuedOutcomes = $continuedOutcomes || $outcomesPending($node->server);
            }
            if (!$continuedRead && !$continuedOutcomes && $this->movedBytes() === $bytes && count($this->events) === $events) {
                return;
            }
        }
        Assert::fail("Peer network did not settle after " . self::MAX_ROUNDS . " rounds.\n" . implode("\n", array_slice($this->events, -20)));
    }

    /**
     * Drives a live resume without running the old sockets' pending close portions.
     *
     * @param ScriptedPeerPipe $pipe Replacement connection
     * @param string $dialerId Node dialing the replacement
     * @param string $acceptorId Node accepting the replacement
     */
    public function settleResumeBeforeOldClose(ScriptedPeerPipe $pipe, string $dialerId, string $acceptorId): void
    {
        $dialer = array_find($this->server($dialerId)->getClients(), static fn ($link): bool => $link->getSocket() === $pipe->dialerEnd());
        $acceptor = array_find($this->server($acceptorId)->getClients(), static fn ($link): bool => $link->getSocket() === $pipe->acceptorEnd());
        Assert::assertInstanceOf(PeerLink::class, $dialer);
        Assert::assertInstanceOf(PeerLink::class, $acceptor);
        for ($round = 0; $round < 2; ++$round) {
            $this->within($dialerId, $dialer->write(...));
            $this->within($acceptorId, $acceptor->read(...));
            $this->within($acceptorId, $acceptor->write(...));
            $this->within($dialerId, $dialer->read(...));
        }
        Assert::assertNotNull($dialer->remoteIdentity());
        if ($acceptor->candidateIdentity() !== null) {
            $this->within($dialerId, static fn () => $dialer->sendFrame(new PeerPongDTO()));
            for ($turn = 0; $turn < self::MAX_ROUNDS && $acceptor->candidateIdentity() !== null; ++$turn) {
                $this->within($dialerId, $dialer->write(...));
                $this->within($acceptorId, $acceptor->read(...));
            }
        }
        Assert::assertNotNull($acceptor->remoteIdentity());
    }

    /**
     * @template T
     * @param string $nodeId Node to enter
     * @param Closure(): T $work Work to run with that node's facade
     * @return T Result of the work
     */
    public function within(string $nodeId, Closure $work): mixed
    {
        return $this->node($nodeId)->within($work);
    }

    /**
     * @param string $nodeId Node to inspect in its own turn
     * @return PeerServer Current incarnation's server
     */
    public function server(string $nodeId): PeerServer
    {
        return $this->node($nodeId)->server;
    }

    /**
     * @param string $nodeId Scripted process that continues to own its pipe lifecycle
     * @param DaemonManager $master Master registering the production peer callbacks
     */
    public function registerMaster(string $nodeId, DaemonManager $master): void
    {
        $node = $this->node($nodeId);
        $node->within(fn () => $master->registerServer($node->server));
        $node->server->setClientSocketDetacher($node);
        // A native socket attacher disables the manual I/O pass the scripted network drives.
        new ReflectionProperty(AbstractServer::class, 'clientSocketAttacher')->setValue($node->server, null);
    }

    /**
     * @param string $nodeId Node holding the session
     * @param string $peerId Node whose session waits without a writer there
     */
    public function outlast(string $nodeId, string $peerId): void
    {
        $server = $this->node($nodeId)->server;
        $this->within($nodeId, static fn () => PeerTestSession::outlast($server, $peerId));
    }

    /**
     * @param string $nodeId Node whose transitions to inspect
     * @return RecordingMembershipObserver Observer for the current incarnation
     */
    public function membership(string $nodeId): RecordingMembershipObserver
    {
        return $this->node($nodeId)->membership;
    }

    /** @return list<string> Connection events and delivered frame types in occurrence order */
    public function journal(): array
    {
        return $this->events;
    }

    /** Discard the network and put every facade and process setting back as found. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $failure = null;
        try {
            foreach ($this->pipes as $pipe) {
                $pipe->cut();
            }
            foreach ($this->nodes as $node) {
                try {
                    $node->within($node->disconnect(...));
                } catch (Throwable $raised) {
                    $failure ??= $raised;
                }
            }
        } finally {
            $this->nodes = [];
            $this->pipes = [];
            $this->events = [];
            Hilos::$cluster = $this->previousCluster;
            Hilos::$sr = $this->previousRouter;
            Hilos::$rt = $this->previousRt;
            Hilos::$env = $this->previousEnv;
            foreach ($this->previousSettings as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
            $this->closed = true;
            // The loop variables still own the last pipe and node. Their cycles can retain a full resend window between tests.
            unset($pipe, $node);
            gc_collect_cycles();
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param string $nodeId Node named by the scenario
     * @return ScriptedPeerNode Current incarnation
     */
    private function node(string $nodeId): ScriptedPeerNode
    {
        return $this->nodes[$nodeId] ?? throw new InvalidArgumentException("Unknown node '{$nodeId}'");
    }

    /** @return int Bytes accepted and read since the first connection */
    private function movedBytes(): int
    {
        $bytes = 0;
        foreach ($this->pipes as $pipe) {
            $bytes += $pipe->movedBytes();
        }
        return $bytes;
    }
}
