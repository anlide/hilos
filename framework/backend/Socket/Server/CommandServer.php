<?php

declare(strict_types=1);

namespace Hilos\Socket\Server;

use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\CLI\DTO\DaemonStatusDTO;
use Hilos\Core\Daemon\AbandonedCommandSink;
use Hilos\Core\Daemon\LocalRequestSource;
use Hilos\Core\Daemon\AgentRestartDoor;
use Hilos\Core\Daemon\ConnectionDropper;
use Hilos\Core\Daemon\ConnectionLivenessTestDoor;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\CronFireTestDoor;
use Hilos\Core\Daemon\AccountOperationProbeTestDoor;
use Hilos\Core\Daemon\DaemonNodeReportTestDoor;
use Hilos\Core\Daemon\DaemonStatusSource;
use Hilos\Core\Daemon\ProtectedModeSnapshotSource;
use Hilos\Environment\Exception\EnvException;
use Hilos\HilosException;
use Hilos\Core\Exception\LogicException;
use Hilos\Files\Upload\UploadMemoryTestDoor;
use Hilos\ProtectedMode\ProtectedModeCommandConstants;
use Hilos\Socket\Client\CommandClient;
use Hilos\Socket\Client\Interface\CommandClientInterface;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\SocketException;
use Hilos\Utils\Logger;
use Hilos\Core\Daemon\TestOrmForgetDoor;

/**
 * CommandServer - socket server for the CLI command channel.
 *
 * Accepts CLI connections that speak newline-delimited JSON
 * {@see CommandRequestDTO} /
 * {@see CommandReplyDTO}. A dedicated control-plane transport, separate from the
 * HTTP status endpoint and the WebSocket server, so CLI traffic never rides a web
 * protocol. Registered like any other server via
 * {@see DaemonManager::registerServer()}.
 *
 * Agent commands and cordon park their {@see CommandClient} under a master-issued
 * attempt until {@see deliverAttempt()} answers it. Other master-owned commands can
 * park by correlation and use {@see deliver()}.
 *
 * @extends AbstractServer<CommandClientInterface>
 */
class CommandServer extends AbstractServer
{
    /** @var array<string, array{client: CommandClient, source: LocalRequestSource}> Parked client and exact return address by correlation */
    private array $heldRequests = [];

    /** @var array<string, array{client: CommandClient, source: LocalRequestSource}> Agent commands keyed by attempt */
    private array $heldAgentRequests = [];

    /** @var ?ConnectionDropper Master seam that force-closes a WebSocket connection, wired at registration */
    private ?ConnectionDropper $connectionDropper = null;

    /** @var ?AbandonedCommandSink Master seam told of a request nobody waits on any more, wired at registration */
    private ?AbandonedCommandSink $abandonedCommandSink = null;

    /** @var ?ProtectedModeSnapshotSource Master seam that reports the protected-mode state, wired at registration */
    private ?ProtectedModeSnapshotSource $protectedModeSnapshotSource = null;

    /** @var ?DaemonStatusSource Master seam that samples this daemon's runtime status, wired at registration */
    private ?DaemonStatusSource $daemonStatusSource = null;

    /** @var ?AgentRestartDoor Master seam that restarts an agent */
    private ?AgentRestartDoor $agentRestartDoor = null;

    /** Master seam for the test-only ORM command. */
    private ?TestOrmForgetDoor $testOrmForgetDoor = null;

    /** Master seam for the test-only command that has this node's Daemon agent report now. */
    private ?DaemonNodeReportTestDoor $daemonNodeReportTestDoor = null;

    /** Master seam for the test-only command that fires one cron rule once now. */
    private ?CronFireTestDoor $cronFireTestDoor = null;

    /** Local master entrance for the account operation probe. */
    private ?AccountOperationProbeTestDoor $accountOperationProbeTestDoor = null;

    private ?UploadMemoryTestDoor $uploadMemoryTestDoor = null;

    /** Master seam for the test-only command that brings a socket liveness moment to now. */
    private ?ConnectionLivenessTestDoor $connectionLivenessTestDoor = null;


    /** @param UploadMemoryTestDoor $door The real master owning the node pool */
    public function setUploadMemoryTestDoor(UploadMemoryTestDoor $door): void
    {
        $this->uploadMemoryTestDoor = $door;
    }

    /** @param ConnectionLivenessTestDoor $door Master holding the sockets whose liveness moment is brought to now */
    public function setConnectionLivenessTestDoor(ConnectionLivenessTestDoor $door): void
    {
        $this->connectionLivenessTestDoor = $door;
    }

    /** @return ?ConnectionLivenessTestDoor Master entrance, or null before wiring */
    public function connectionLivenessTestDoor(): ?ConnectionLivenessTestDoor
    {
        return $this->connectionLivenessTestDoor;
    }

    /**
     * @param CommandRequestDTO $request Already environment-gated test request
     * @return CommandReplyDTO The master's snapshot or refusal
     * @throws LogicException When the command server has no master pool door
     */
    public function answerUploadPoolTest(CommandRequestDTO $request): CommandReplyDTO
    {
        return ($this->uploadMemoryTestDoor ?? throw new LogicException('Command server has no upload pool owner'))
            ->answerUploadPoolTest($request);
    }

    /**
     * Called when a new command client connection is accepted.
     *
     * @param resource $socket Client socket
     * @return CommandClientInterface Client instance
     * @throws EnvException When socket read buffer env value is missing or invalid
     */
    protected function onCreateClient($socket): CommandClientInterface
    {
        return new CommandClient($socket, $this);
    }

    /**
     * Get server name for logging.
     *
     * @return string Server name
     */
    public function getServerName(): string
    {
        return 'Command Server';
    }

    /**
     * Parks a command client awaiting a master-owned reply, keyed by correlation id.
     *
     * @param string $correlationId Correlation id of the pending request
     * @param CommandClient $client Held client
     */
    public function hold(string $correlationId, CommandClient $client): void
    {
        $this->heldRequests[$correlationId] = ['client' => $client, 'source' => new LocalRequestSource($this)];
    }

    /**
     * @param string $attemptId Master-issued parking identity
     * @param CommandClient $client Socket waiting for this attempt's reply
     * @return LocalRequestSource Address retained by the request and its original FIFO
     */
    public function holdAttempt(string $attemptId, CommandClient $client): LocalRequestSource
    {
        $source = new LocalRequestSource($this, $attemptId);
        $this->heldAgentRequests[$attemptId] = ['client' => $client, 'source' => $source];
        return $source;
    }

    /**
     * @param string $attemptId Parking identity obtained before dispatch
     * @param CommandReplyDTO $reply Answer on the original external correlation
     * @throws EventLoopException When the socket deadline cannot be released
     */
    public function deliverAttempt(string $attemptId, CommandReplyDTO $reply): void
    {
        $slot = $this->heldAgentRequests[$attemptId] ?? null;
        if ($slot === null) {
            Logger::warning("Command channel: reply to #{$reply->correlationId} arrived with nobody holding it");
            return;
        }
        unset($this->heldAgentRequests[$attemptId]);
        $slot['source']->forget();
        $slot['client']->writeReply($reply);
    }

    /**
     * @param string $correlationId External tracing identity
     * @param string $attemptId Exact socket attempt that timed out or closed
     * @throws EventLoopException When the master cannot rearm remaining deadlines
     */
    public function abandonAttempt(string $correlationId, string $attemptId): void
    {
        $slot = $this->heldAgentRequests[$attemptId] ?? null;
        if ($slot !== null) {
            unset($this->heldAgentRequests[$attemptId]);
            $slot['source']->forget();
            $slot['source']->abandon($this->abandonedCommandSink)?->onAgentCommandAbandoned($correlationId, $attemptId);
        }
    }

    /**
     * @internal
     * @param string $correlationId Request just parked on this server
     * @return ?LocalRequestSource Return address while this exact local hold is live
     */
    public function heldRequestSource(string $correlationId): ?LocalRequestSource
    {
        return $this->heldRequests[$correlationId]['source'] ?? null;
    }

    /**
     * Drops a held command client without delivering (timeout or disconnect).
     *
     * @param string $correlationId Correlation id to drop
     */
    public function forget(string $correlationId): void
    {
        unset($this->heldRequests[$correlationId]);
    }

    /**
     * Drops a held command client and tells the master nobody is waiting on it any more.
     *
     * The door for the two events that mean the CALLER is gone - the socket closed, or the
     * channel's own window ran out - as opposed to {@see forget()}, which a delivered reply also
     * goes through. Only these two let the master drop a frame it holds for a starting agent
     * (HIL-1040); calling it on a delivery would drop a hold for a request that was answered.
     *
     * @param string $correlationId Correlation id nobody is waiting on any more
     * @throws EventLoopException When the master cannot rearm remaining command deadlines
     */
    public function abandon(string $correlationId): void
    {
        $this->forget($correlationId);
        $this->abandonedCommandSink?->onCommandAbandoned($correlationId);
    }

    /**
     * Delivers a master-owned reply to the held command client and drops it.
     *
     * A reply for a correlation id nobody holds is written down rather than dropped in silence
     * (HIL-1000). It is not an error here - the request was dropped by {@see abandon()} when its
     * caller gave up or its window ran out - but it is the far end of exactly the trip that
     * ended in silence for whoever asked, and without this line that trip has no last entry at
     * all: the answer arrived, and the account of it stopped where the holder used to be.
     *
     * @param string $correlationId Correlation id of the originating request
     * @param CommandReplyDTO $reply Agent reply to write
     * @throws EventLoopException When releasing a held client cannot cancel its native deadline
     */
    public function deliver(string $correlationId, CommandReplyDTO $reply): void
    {
        $client = $this->heldRequests[$correlationId]['client'] ?? null;
        if ($client === null) {
            Logger::warning("Command channel: reply to #{$correlationId} arrived with nobody holding it");

            return;
        }

        unset($this->heldRequests[$correlationId]);
        $client->writeReply($reply);
    }

    /**
     * Wires the master seam used to force-close a WebSocket connection.
     *
     * Set by {@see DaemonManager::registerServer()} so the test-only drop command can reach
     * the master-owned WebSocket clients through the command channel.
     *
     * @param ConnectionDropper $connectionDropper Master seam that force-closes a connection
     */
    public function setConnectionDropper(ConnectionDropper $connectionDropper): void
    {
        $this->connectionDropper = $connectionDropper;
    }

    /**
     * Wires the master seam told of a request whose caller stopped waiting.
     *
     * Set by {@see DaemonManager::registerServer()} so the channel's two departure events can
     * reach the frames the master holds for a starting agent (HIL-1040).
     *
     * @param AbandonedCommandSink $sink Master seam told of an abandoned correlation id
     */
    public function setAbandonedCommandSink(AbandonedCommandSink $sink): void
    {
        $this->abandonedCommandSink = $sink;
    }

    /**
     * Force-closes the live WebSocket connection with the given acceptKey through the master seam.
     *
     * Returns false when no dropper is wired, so a command handler can report the request
     * as a no-op rather than fail when the daemon exposes no WebSocket server.
     *
     * @param string $acceptKey Daemon-minted identifier of the connection to close
     * @return bool True when a matching live connection was found and closed, false otherwise
     * @throws SocketException When closing the matched connection's socket fails
     * @throws HilosException When the matched connection fails to announce its close
     */
    public function dropWebSocketConnection(string $acceptKey): bool
    {
        return $this->connectionDropper?->dropWebSocketConnection($acceptKey) ?? false;
    }

    /**
     * Wires the master seam used to report this node's protected-mode state.
     *
     * Set by {@see DaemonManager::registerServer()} so the test-only inspect command can read
     * the master-owned freeze state through the command channel.
     *
     * @param ProtectedModeSnapshotSource $protectedModeSnapshotSource Master seam reporting the freeze state
     */
    public function setProtectedModeSnapshotSource(ProtectedModeSnapshotSource $protectedModeSnapshotSource): void
    {
        $this->protectedModeSnapshotSource = $protectedModeSnapshotSource;
    }

    /**
     * Reports this node's protected-mode state through the master seam.
     *
     * Answers an empty snapshot when no source is wired, so a daemon that exposes no such
     * seam reads as "nothing to report" rather than failing the command: the caller then
     * sees the absent {@see ProtectedModeCommandConstants::FIELD_RT_MOUNTED} flag and knows
     * the subsystem is not there, which is the same distinction the flag draws inside a
     * wired snapshot.
     *
     * @return array<string, mixed> Snapshot keyed by {@see ProtectedModeCommandConstants} fields
     */
    public function protectedModeSnapshot(): array
    {
        return $this->protectedModeSnapshotSource?->protectedModeSnapshot() ?? [];
    }

    /**
     * Wires the master seam used to sample this daemon's runtime status.
     *
     * Set by {@see DaemonManager::registerServer()} so the `daemon:status` command can read the
     * master-owned uptime, last measurement and worker counts through the command channel.
     *
     * @param DaemonStatusSource $daemonStatusSource Master seam sampling the daemon status
     */
    public function setDaemonStatusSource(DaemonStatusSource $daemonStatusSource): void
    {
        $this->daemonStatusSource = $daemonStatusSource;
    }

    /**
     * Samples this daemon's runtime status through the master seam.
     *
     * Answers null when no source is wired, so the command branch can refuse in words instead of
     * inventing a status. This is where it parts from {@see protectedModeSnapshot()}, whose empty
     * array reads as "this installation has no such subsystem": a daemon always has an uptime and
     * a memory figure, so an empty status would not be a verdict but a lie.
     *
     * @return ?DaemonStatusDTO Last measurement with current counters, or null when no source is wired
     */
    public function daemonStatusSnapshot(): ?DaemonStatusDTO
    {
        return $this->daemonStatusSource?->daemonStatusSnapshot();
    }

    /** @param TestOrmForgetDoor $door Master handling ORM forget requests */
    public function setTestOrmForgetDoor(TestOrmForgetDoor $door): void
    {
        $this->testOrmForgetDoor = $door;
    }

    /** @return ?TestOrmForgetDoor Master entrance, or null before wiring */
    public function testOrmForgetDoor(): ?TestOrmForgetDoor
    {
        return $this->testOrmForgetDoor;
    }

    /** @param DaemonNodeReportTestDoor $door Master handling the asks for a node report now */
    public function setDaemonNodeReportTestDoor(DaemonNodeReportTestDoor $door): void
    {
        $this->daemonNodeReportTestDoor = $door;
    }

    /** @return ?DaemonNodeReportTestDoor Master entrance, or null before wiring */
    public function daemonNodeReportTestDoor(): ?DaemonNodeReportTestDoor
    {
        return $this->daemonNodeReportTestDoor;
    }

    /** @param CronFireTestDoor $door Master handling test cron firing and schedule mutations */
    public function setCronFireTestDoor(CronFireTestDoor $door): void
    {
        $this->cronFireTestDoor = $door;
    }

    /** @return ?CronFireTestDoor Master entrance, or null before wiring */
    public function cronFireTestDoor(): ?CronFireTestDoor
    {
        return $this->cronFireTestDoor;
    }

    /** @param AccountOperationProbeTestDoor $door Master owning local probe waits */
    public function setAccountOperationProbeTestDoor(AccountOperationProbeTestDoor $door): void
    {
        $this->accountOperationProbeTestDoor = $door;
    }

    /** @return ?AccountOperationProbeTestDoor Local master entrance, or null before wiring */
    public function accountOperationProbeTestDoor(): ?AccountOperationProbeTestDoor
    {
        return $this->accountOperationProbeTestDoor;
    }

    /** @param AgentRestartDoor $door Master handling the restart request */
    public function setAgentRestartDoor(AgentRestartDoor $door): void
    {
        $this->agentRestartDoor = $door;
    }

    /** @return ?AgentRestartDoor Master restart seam, or null if unavailable */
    public function agentRestartDoor(): ?AgentRestartDoor
    {
        return $this->agentRestartDoor;
    }

    /**
     * Check if server is ready to shutdown.
     *
     * Ready once all command clients have disconnected.
     *
     * @return bool True when no clients are connected
     */
    public function isReadyToShutdown(): bool
    {
        return empty($this->clients);
    }

    /**
     * Called when server is started.
     */
    protected function onStart(): void
    {
        // Command server has no specific startup logic
    }
}
