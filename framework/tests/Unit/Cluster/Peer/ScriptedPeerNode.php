<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\LocalVoterSet;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerDial;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerMarkers;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Placement\NodePlacementModeStore;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Daemon\ClientSocketDetacher;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\NodeMemoryCeilingsStartupGuard;
use Hilos\Hilos;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Client\ClientInterface;
use Hilos\Utils\Logger;
use ReflectionProperty;

/** A peer server and the process-local state it reads while the network gives it a turn. */
final class ScriptedPeerNode implements ClientSocketDetacher
{
    public readonly ClusterContext $cluster;
    public readonly PeerServer $server;
    public readonly RecordingMembershipObserver $membership;

    /** Caller log destination during a node log override. Null means normal output, false means no active override. */
    private static string|false|null $sharedLogFile = false;

    private readonly NodeIdentity $identity;
    /** @var array<int, array{ScriptedPeerPipe, Closure(): void}> Pipe and drop notification for each live local PeerLink */
    private array $connections = [];

    /**
     * @param string $id Stable node id
     * @param NodeRole $role Role announced to peers
     * @param list<string> $capabilities Tags announced to peers
     * @param ?SignalRouter $router Router installed during this node's turns
     * @param ?RtContext $rt Runtime installed during this node's turns
     * @param ?Closure(): int $requestNowMs Request clock for this incarnation
     * @param ?Closure(): float $rtSnapshotNow Monotonic RT answer clock for this incarnation
     * @param ?int $resendWindowBytes Override for this node's configured resend window
     * @param array<string, string> $startupSettings Process settings for constructing this node's server and links
     * @param ?string $logFile File receiving this node's logger output during its turns
     * @param ?string $stateDirectory Directory of this node's daemon log during its turns, where its placement mode is kept
     * @param ?PeerMarkers $markers Markers this node names on its handshakes, or null for the ones the test mesh shares
     * @param ?list<string> $initialVoters Use the real voter file and this list for a master, or the synthetic voting fixture when null
     */
    public function __construct(
        public readonly string $id,
        public readonly NodeRole $role,
        public readonly array $capabilities,
        private readonly ?SignalRouter $router,
        private readonly ?RtContext $rt,
        ?Closure $requestNowMs = null,
        ?Closure $rtSnapshotNow = null,
        public readonly ?int $resendWindowBytes = null,
        public readonly array $startupSettings = [],
        public readonly ?string $logFile = null,
        public readonly ?string $stateDirectory = null,
        public readonly ?PeerMarkers $markers = null,
        public readonly ?array $initialVoters = null,
    ) {
        $name = 'Node ' . $id;
        $settings = $startupSettings + [
            EnvConstants::CLUSTER_NODE_ID->name => $id,
            EnvConstants::CLUSTER_NODE_NAME->name => $name,
            EnvConstants::CLUSTER_NODE_ROLE->name => $role->value,
            EnvConstants::CLUSTER_NODE_CAPABILITIES->name => implode(',', $capabilities),
            EnvConstants::CLUSTER_PEER_ADVERTISE->name => '',
            EnvConstants::CLUSTER_PEER_HOST->name => '127.0.0.1',
            EnvConstants::CLUSTER_PEER_PORT->name => '0',
        ];
        if ($resendWindowBytes !== null) {
            $settings[EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name] = (string)$resendWindowBytes;
        }
        $this->withSettings($settings, function () use ($id, $name, $role, $capabilities, $requestNowMs, $rtSnapshotNow): void {
            if ($this->startupSettings !== []) {
                NodeMemoryCeilingsStartupGuard::read(Hilos::$env);
            }
            $this->cluster = new ClusterContext();
            $this->within(function () use ($id, $name, $role, $capabilities, $requestNowMs, $rtSnapshotNow): void {
                $this->cluster->identity();
                // The node is built past the peer module, so the mode it was left with is read here.
                $left = $this->stateDirectory === null ? null : new NodePlacementModeStore()->load();
                if ($left !== null) {
                    $this->cluster->registerLocalPlacementMode($left);
                }
                $this->membership = new RecordingMembershipObserver();
                $this->cluster->registerMembershipObserver($this->membership);
                $this->identity = NodeIdentity::of($id, $name, $role, $capabilities);
                $local = $this->initialVoters === null || $role !== NodeRole::Master ? null : LocalVoterSet::restore();
                $voting = $local === null ? PeerTestVoting::startup($this->identity) : [
                    'localVoterSet' => $local,
                    'initialVoters' => $this->initialVoters,
                ];
                $this->server = new PeerServer(
                    '127.0.0.1', 0, $this->identity, [], PeerTestTls::unread(), $this->markers ?? PeerTestMarkers::shared(),
                    ...$voting,
                    requestNowMs: $requestNowMs, rtSnapshotNow: $rtSnapshotNow,
                );
                if ($local !== null) {
                    $this->bindVoterCoordinator($local);
                    // The start of a listener would give the facade the command that changes the voter set.
                    $this->server->bindVoterSetControl();
                }
                $this->server->setClientSocketDetacher($this);
                // A listener never starts here, and what its start gives the facade for admissions is given by hand.
                $this->server->bindNodeAdmission();
            });
        });
    }

    /** @param LocalVoterSet $local Confirmed file and identity shared by this master and its peer server */
    private function bindVoterCoordinator(LocalVoterSet $local): void
    {
        $names = $this->initialVoters;
        $config = new ClusterConsensusConfig($this->id, $names, intdiv(count($names), 2) + 1, 1000, 1000, 100);
        $coordinator = new ClusterCoordinator($config, $this->server, $this->cluster->leadershipObserver(), $local, static function (): void {
            // The test observes the failed coordinator before the scripted process is torn down.
        });
        new ReflectionProperty(PeerServer::class, 'coordinator')->setValue($this->server, $coordinator);
        $this->cluster->registerLeadership($coordinator);
        $this->server->reconcileVoterSet();
    }

    /**
     * @template T
     * @param Closure(): T $work Work for this node, possibly nested inside another node's turn
     * @return T Result from the node
     */
    public function within(Closure $work): mixed
    {
        $cluster = Hilos::$cluster;
        $router = Hilos::$sr;
        $rt = Hilos::$rt;
        $sharedLogFile = self::$sharedLogFile;
        $switchLogFile = $this->logFile !== null || $sharedLogFile !== false;
        $previousLogFile = null;
        if ($switchLogFile) {
            $previousLogFile = new ReflectionProperty(Logger::class, 'logFile')->getValue();
            if ($sharedLogFile === false) {
                self::$sharedLogFile = $previousLogFile;
            }
            self::setMainLogFile($this->logFile ?? self::$sharedLogFile);
        }
        Hilos::$cluster = $this->cluster;
        Hilos::$sr = $this->router;
        Hilos::$rt = $this->rt;
        $daemonLog = getenv(EnvConstants::DAEMON_LOG_FILE->name);
        if ($this->stateDirectory !== null) {
            putenv(EnvConstants::DAEMON_LOG_FILE->name . '=' . $this->stateDirectory . '/daemon.log');
        }
        try {
            return $work();
        } finally {
            if ($this->stateDirectory !== null) {
                putenv($daemonLog === false ? EnvConstants::DAEMON_LOG_FILE->name : EnvConstants::DAEMON_LOG_FILE->name . '=' . $daemonLog);
            }
            Hilos::$cluster = $cluster;
            Hilos::$sr = $router;
            Hilos::$rt = $rt;
            if ($switchLogFile) {
                self::setMainLogFile($previousLogFile);
                self::$sharedLogFile = $sharedLogFile;
            }
        }
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection to register as accepted or promoted from a dial
     * @param bool $dialer Whether to send the opening hello
     * @param Closure(): void $onDrop Records this end leaving the server
     * @param ?PeerDial $dial Optional owner of this outgoing link
     */
    public function attach(ScriptedPeerPipe $pipe, bool $dialer, Closure $onDrop, ?PeerDial $dial = null): void
    {
        $end = $pipe->endFor($this->id);
        $link = $this->withSettings($this->startupSettings, fn () => new PeerLink($end, $this->server, $this->identity, $dialer, $end));
        $attach = Closure::bind(
            static function (PeerServer $server, PeerLink $link, ?PeerDial $dial): void {
                if ($dial !== null) {
                    $dial->link = $link;
                    $server->seedDials[] = $dial;
                }
                $server->addClient($link);
                $server->attachClient($link);
            },
            null,
            PeerServer::class,
        );
        $attach($this->server, $link, $dial);
        $this->connections[spl_object_id($link)] = [$pipe, $onDrop];
        if ($dialer) {
            $link->startHandshake();
        }
    }

    /** @param ClientInterface $client Link that dropClient is about to close */
    public function detachClientSocket(ClientInterface $client): void
    {
        $id = spl_object_id($client);
        if (isset($this->connections[$id])) {
            [$pipe, $onDrop] = $this->connections[$id];
            unset($this->connections[$id]);
            if ($pipe->endFor($this->id)->vanished) {
                $onDrop();
            } else {
                // When the server initiates the cut, transport close follows this detach in the same drop.
                $pipe->afterCut($onDrop);
            }
        }
    }

    /** Let every peer keep its link while this incarnation drops its local ends. */
    public function vanish(): void
    {
        foreach ($this->connections as [$pipe]) {
            $pipe->vanish($this->id);
        }
        $this->server->stop();
    }

    /** Cut every connection before dropping the local ends of this incarnation. */
    public function disconnect(): void
    {
        foreach ($this->connections as [$pipe]) {
            $pipe->cut();
        }
        $this->server->stop();
    }

    /** @param ?string $logFile Main log file, or null for normal output */
    private static function setMainLogFile(?string $logFile): void
    {
        if ($logFile === null) {
            Logger::resetLogFile();
        } else {
            Logger::setLogFile($logFile);
        }
    }

    /**
     * @template T
     * @param array<string, string> $settings Process settings displaced for construction
     * @param Closure(): T $work Construction using those settings
     * @return T Result of construction
     */
    private function withSettings(array $settings, Closure $work): mixed
    {
        $previous = [];
        try {
            foreach ($settings as $key => $value) {
                $previous[$key] = getenv($key);
                putenv($key . '=' . $value);
            }
            return $work();
        } finally {
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

}
