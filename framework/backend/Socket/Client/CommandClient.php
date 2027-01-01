<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

use Closure;
use Hilos\Cluster\Admission\NodeAdmissionOutcome;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\ClusterLeaderCommandEnd;
use Hilos\Cluster\ClusterLeaderCommands;
use Hilos\Cluster\Consensus\VoterChangeOutcome;
use Hilos\Cluster\Consensus\VoterChangeRefusal;
use Hilos\Cluster\Consensus\VoterChangeResult;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Cluster\Placement\NodePlacementModeRefusal;
use Hilos\Cluster\Placement\NodePlacementModeResult;
use Hilos\Cluster\Placement\NodeUncordonOutcome;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\CLI\Exception\TestOnlyCommandOnProductionException;
use Hilos\Core\Daemon\CronFireTestRequests;
use Hilos\Auth\AccountOperation\Testing\AccountOperationProbeRequest;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\NonProductionGate;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Socket\Client\Interface\CommandClientInterface;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\CommandReplyOrigins;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Command\TestOnlyCommandRegistry;
use Hilos\Socket\Server\CommandServer;
use Hilos\Socket\SocketException;
use Hilos\Socket\Exception\SocketTlsHandshakeException;
use Hilos\Socket\WebSocket\Liveness\WebSocketLivenessMoment;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Random\RandomException;
use Throwable;

/**
 * CommandClient - daemon-side representation of a CLI command connection.
 *
 * Parses newline-delimited JSON {@see CommandRequestDTO} messages from the CLI.
 * The built-in `ping` is answered SYNCHRONOUSLY in the master (a transport health
 * check). An agent-owned command parks in the {@see CommandServer} under a fresh
 * attempt id and reaches its owning agent as a COMMAND_REQUEST. The daemon writes
 * the agent's COMMAND_REPLY back here through {@see writeReply()} once it arrives.
 * A held request that gets no reply within {@see CommandChannelWindows::CHANNEL_HELD_SECONDS}
 * reaches the channel's outermost window. The channel answers "Command timed out" for
 * ordinary requests and an unknown outcome for leader commands that can outlive the socket.
 *
 * Ahead of all of that stands the test-only gate: this is the only place a
 * {@see CommandRequestDTO} enters the backend, so it is the only place from which a
 * production node can refuse the commands that exist to manipulate a test one.
 */
class CommandClient extends AbstractClient implements CommandClientInterface
{
    private const int MAX_CLOCK_TEST_SHIFT_MS = 86_400_000;

    /** @var CommandServer Owning server holding the held-request registry */
    private CommandServer $server;

    /** @var ?string Correlation id of the held request, or null when not held */
    private ?string $heldCorrelationId = null;

    private ?string $heldAttemptId = null;

    /** @var ?string Target to name if the held leader command expires */
    private ?string $heldLeaderNodeId = null;

    /** @var float Monotonic seconds when the held request began */
    private float $heldSince = 0.0;

    /** @var string Command name of the held request, so the trace of a mute one can name it */
    private string $heldCommand = '';

    private ?float $heldDeadline = null;

    private ?EventLoopTimer $heldTimer = null;

    /**
     * Create command client with socket and owning server.
     *
     * @param resource|object $socket Client socket
     * @param CommandServer $server Owning command server
     * @throws EnvException When socket read buffer env value is missing or invalid
     */
    public function __construct($socket, CommandServer $server)
    {
        parent::__construct($socket);
        $this->server = $server;
    }

    /**
     * Rebinding preserves the original hold; the timer only cues the guarded client portion.
     *
     * @param EventLoop $loop Owning master's native loop
     * @param Closure(): void $wake Existing guarded read/tick/write portion
     * @throws EventLoopException When the original held deadline cannot be armed
     * @throws SocketTlsHandshakeException When a transport refuses binding to the native base
     */
    public function attachEventLoop(EventLoop $loop, Closure $wake): void
    {
        parent::attachEventLoop($loop, $wake);
        if ($this->socket === null) {
            return;
        }
        $this->heldTimer = $loop->createTimer($this->markReady(...));
        $this->heldTimer->armAt($this->heldDeadline);
    }

    /** Releases native and queued timer work without abandoning a live held request. */
    public function detachEventLoop(): void
    {
        $this->heldTimer?->close();
        $this->heldTimer = null;
        parent::detachEventLoop();
    }

    /**
     * Write a reply to the held connection and clear the held state.
     *
     * Says how long the round trip took, because that is the one number that separates the two
     * ways this channel goes wrong: an agent that answered late and an agent that never answered
     * at all look identical from the far end, where both arrive as silence (HIL-1000).
     *
     * @param CommandReplyDTO $reply Reply to write
     * @throws EventLoopException When the held timer cannot be canceled
     */
    public function writeReply(CommandReplyDTO $reply): void
    {
        // The server has taken the exact attempt. Its reply can run ahead of the due timer.
        if ($this->heldCommand === CliCommands::CLUSTER_JOIN) {
            $reply = $this->expiredHoldReply() ?? $reply;
        }
        $this->finishReply($reply);
    }

    /**
     * Fail a held request that has waited longer than {@see CommandChannelWindows::CHANNEL_HELD_SECONDS}.
     *
     * Given up on rather than forgotten: the caller stops waiting here, and a frame the master
     * holds for a starting agent on this request's behalf is dropped with it (HIL-1040).
     *
     * @throws EventLoopException When releasing the held request cannot cancel its native deadline
     */
    public function onTick(): void
    {
        $reply = $this->expiredHoldReply();
        if ($reply !== null) {
            $this->abandonHeldRequest($reply->correlationId);
            $this->finishReply($reply);
        }
    }

    /**
     * Drop the held request from the server registry on disconnect.
     *
     * A disconnect with a request still held is the caller having given up first, and it is
     * written down for that reason: from here on the reply, whenever it arrives, has nowhere to
     * go, and the only account of the request that ever existed is this line. It is also the
     * moment a frame held for a starting agent on this request's behalf stops being owed to
     * anybody, which the master is told through the same door (HIL-1040).
     *
     * @throws EventLoopException When the master cannot rearm remaining command deadlines
     */
    protected function onClose(): void
    {
        if ($this->heldCorrelationId !== null) {
            Logger::warning("Command channel: the caller left while holding {$this->traceOfHeldRequest()}");
            $this->abandonHeldRequest($this->heldCorrelationId);
            $this->heldAttemptId = null;
            $this->heldCorrelationId = null;
            $this->heldLeaderNodeId = null;
            $this->heldCommand = '';
            $this->heldDeadline = null;
        }
    }

    /**
     * Parse a bounded portion of requests; a held command blocks every following request.
     *
     * @throws SocketException When the read buffer or JSON depth exceeds limits
     * @throws HilosException When a decoded command line refuses to become a DTO at all
     * @throws InvalidArgumentException When the parked request carries a command that cannot be named
     * @throws RandomException When a cron pause, command parking, a leader command or probe release cannot obtain entropy
     * @throws EventLoopException When a held command's native deadline cannot be armed or released
     */
    protected function processReadBuffer(): void
    {
        // While a request is parked awaiting a reply, do not parse more.
        if ($this->heldCorrelationId !== null) {
            return;
        }

        for ($processed = 0; $this->readBuffer !== ''; ++$processed) {
            $message = $this->extractReadBufferJsonMessage($processed);
            if ($message === null) {
                // Incomplete input waits for bytes; a complete remainder already owes a portion.
                break;
            }

            // A request that names nothing is refused here, the same way the WebSocket
            // boundary refuses an empty action, page or group. Left through, an empty
            // command reaches new SignalName() and throws where nothing on the read
            // path catches it, and an empty correlation id parks a request no reply
            // can be addressed to. The refusal arrives in three shapes and all are
            // answered rather than rethrown: the reader refuses a line that does not
            // decode or decodes into something other than an object, fromArray()
            // refuses one that omits a field, and the check below refuses one that
            // carries the field empty. What the answer cannot do is address itself:
            // a line too broken to carry a correlation id is replied to with an empty
            // one, and the sender matches it to its request only because
            // AsyncCommandClient reads the first line that arrives.
            try {
                $request = CommandRequestDTO::fromJson($message);
            } catch (InvalidFormatException) {
                $this->queueWrite(CommandReplyDTO::error(
                    self::correlationIdOf($message),
                    'Command request must carry a correlation id and a command name',
                )->toJson() . "\n");
                continue;
            }

            if ($request->correlationId === '' || $request->command === '') {
                $this->queueWrite(CommandReplyDTO::error(
                    $request->correlationId,
                    'Command request must carry a correlation id and a command name',
                )->toJson() . "\n");
                continue;
            }

            // The environment gate, and deliberately ABOVE every branch below it: several
            // of the test-only commands are answered by the master itself and appear in no
            // agent registry, while the rest are parked and leave as a signal - a gate
            // placed after the split would have to be written twice and would still miss
            // whichever half a later command lands in. What it judges is the command, not
            // the connection: a `ping` and a test-only command down one socket get
            // different answers.
            if (TestOnlyCommandRegistry::isTestOnly($request->command) && !NonProductionGate::admitted()) {
                Logger::warning("Refused test-only command {$request->command}: APP_ENV is production-like or unset");
                $this->queueWrite(CommandReplyDTO::error(
                    $request->correlationId,
                    TestOnlyCommandOnProductionException::message($request->command),
                )->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::ANALYTICS_TEST_BROWSER_ENTRY) {
                // The shared DTO decoder turns JSON objects into arrays. Read the original
                // list shape here and leave entry keys and source values to worker hydration.
                $wireRequest = json_decode($message);
                if (!is_array($wireRequest->{CommandConstants::FIELD_PAYLOAD}->{AnalyticsCommandConstants::FIELD_ENTRY_KEYS} ?? null)) {
                    $this->queueWrite(CommandReplyDTO::error(
                        $request->correlationId,
                        'Analytics browser entry keys must be a JSON array',
                    )->toJson() . "\n");
                    continue;
                }
            }

            if ($request->command === AnalyticsCommandConstants::TEST_VISIT) {
                // The shared DTO decoder turns JSON objects into arrays. Read the original
                // list shape here and leave action items and generation bounds to worker hydration.
                $wireRequest = json_decode($message);
                if (!is_array($wireRequest->{CommandConstants::FIELD_PAYLOAD}->{AnalyticsCommandConstants::FIELD_ACTIONS} ?? null)) {
                    $this->queueWrite(CommandReplyDTO::error(
                        $request->correlationId,
                        'Analytics visit probe actions must be a JSON array',
                    )->toJson() . "\n");
                    continue;
                }
            }

            if ($request->command === CommandConstants::COMMAND_PING) {
                $this->queueWrite(CommandReplyDTO::ok($request->correlationId, $request->payload)->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::DAEMON_STATUS) {
                // Answered here and not parked, for the same reason ping is: uptime, the last
                // measurement and worker counts are the master's own, an agent holds none, and in
                // a cluster the agent that would answer may be reporting from another node.
                $snapshot = $this->server->daemonStatusSnapshot();
                $reply = $snapshot === null
                    ? CommandReplyDTO::error($request->correlationId, 'This daemon reports no status')
                    : CommandReplyDTO::ok($request->correlationId, $snapshot->toArray());
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CLUSTER_NODES) {
                // A misconfigured cluster must reply an error, not throw inside the master loop.
                try {
                    $reply = CommandReplyDTO::ok($request->correlationId, Hilos::$cluster?->snapshot() ?? []);
                } catch (HilosException $e) {
                    $reply = CommandReplyDTO::error($request->correlationId, $e->getMessage());
                }
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CLUSTER_RELOAD) {
                // Rare operator action: re-read config and re-announce on the master.
                // A bad config or disabled cluster must reply an error, not throw here.
                try {
                    $result = Hilos::$cluster?->reloadWithResult();
                    $payload = Hilos::$cluster?->snapshot() ?? [];
                    $payload[ClusterCommandConstants::FIELD_CHANGED] = $result?->changed ?? false;
                    $payload[ClusterCommandConstants::FIELD_RESTART_REQUIRED_KEYS] = $result?->restartRequiredKeys ?? [];
                    $reply = CommandReplyDTO::ok($request->correlationId, $payload);
                } catch (HilosException $e) {
                    $reply = CommandReplyDTO::error($request->correlationId, $e->getMessage());
                }
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CommandConstants::COMMAND_TEST_UPLOAD_POOL) {
                try {
                    $reply = $this->server->answerUploadPoolTest($request);
                } catch (HilosException $e) {
                    $reply = CommandReplyDTO::error($request->correlationId, $e->getMessage());
                }
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CLUSTER_TEST_INSPECT) {
                // Test-only read of the master's cluster/consensus/placement view.
                // A misconfigured cluster must reply an error, not throw inside the master loop.
                try {
                    $reply = CommandReplyDTO::ok($request->correlationId, Hilos::$cluster?->inspect() ?? []);
                } catch (HilosException $e) {
                    $reply = CommandReplyDTO::error($request->correlationId, $e->getMessage());
                }
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CLUSTER_TEST_CLOCK_SHIFT) {
                // Test-only: change the local clock probe answer, held by the master process.
                $reply = $this->answerClockShift($request);
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CLUSTER_TEST_CLIENT_ATTACH
                || $request->command === CliCommands::CLUSTER_TEST_CLIENT_DETACH
            ) {
                // Test-only: put an accept key in this node's own set, or take it back out,
                // with no socket behind it (HIL-668). A scenario opens no browser, so this
                // is the only way to give the mesh a browser to argue about; everything past
                // the socket - the announcement, the lookup, the forward - is the real path.
                $reply = $this->answerClientAttachment($request);
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CLUSTER_TEST_CLIENT_SEND
                || $request->command === CliCommands::CLUSTER_TEST_CLIENT_FANOUT
            ) {
                // Test-only: raise the signal an agent would raise for a browser - addressed at
                // one, or fanned out to all - and let the ordinary routing pass decide which
                // node it belongs to. Answered here rather than parked, because the point is the
                // master's own routing and no agent stands behind these commands to park them at.
                $reply = $this->answerClientSignal($request);
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CLUSTER_TEST_DB_ANNOUNCE) {
                // Test-only: raise the DB sync fact a worker raises after writing a row, and let
                // the dispatch pass carry it to the mesh (HIL-670). Answered here for the same
                // reason the client signals above are - what is being exercised is the master's
                // own dispatch, and no agent stands behind these commands to park them at.
                $reply = $this->answerDbAnnounce($request);
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CLUSTER_TEST_AGENT_PLACE) {
                // Test-only: raise the placement request an addressed frame raises for an agent
                // nobody has placed yet (HIL-696), and let the on-demand path pick the node.
                // Answered here rather than parked for the plainest of reasons: the agent it asks
                // for is not running, so there is nobody to park it at.
                $reply = $this->answerAgentPlace($request);
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CLUSTER_TEST_AGENT_CANCEL) {
                // Test-only: cancel one placement through the leader's own cancellation (HIL-2795).
                // Answered here for the reason the placement above is: the registry is the master's,
                // and a request that still waits for a node has no agent to park this at.
                $reply = $this->answerAgentCancel($request);
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CLUSTER_TEST_LINK_CUT) {
                $reply = $this->answerLinkCut($request);
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CLUSTER_TEST_SIGNAL_GATE) {
                $reply = Hilos::$cluster?->probeSignalGate()?->answer($request)
                    ?? CommandReplyDTO::error($request->correlationId, 'This node has no probe signal gate');
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CLUSTER_TEST_PAGE_GATE) {
                $reply = Hilos::$cluster?->probePageGate()?->answer($request)
                    ?? CommandReplyDTO::error($request->correlationId, 'This node has no probe page gate');
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CLUSTER_TEST_HOSTED_GATE) {
                $reply = Hilos::$cluster?->probeHostedGate()?->answer($request)
                    ?? CommandReplyDTO::error($request->correlationId, 'This node has no probe hosted gate');
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CLUSTER_TEST_MCP_GATE) {
                $reply = Hilos::$cluster?->probeMcpGate()?->answer($request)
                    ?? CommandReplyDTO::error($request->correlationId, 'This node has no probe MCP gate');
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::PROTECTED_MODE_INSPECT) {
                // Production read of the master's own view and the answer a lost-reply re-ask
                // consumes. Answered here and not parked, because parking routes to an agent and
                // a freeze stops every agent but the initiator - the inspector would go silent
                // in the one phase it exists to report on. A subsystem failure must reply an
                // error, not throw in the loop.
                try {
                    $reply = CommandReplyDTO::ok($request->correlationId, $this->server->protectedModeSnapshot());
                } catch (HilosException $e) {
                    $reply = CommandReplyDTO::error($request->correlationId, $e->getMessage());
                }
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CONNECTION_TEST_DROP) {
                // Test-only: the master force-closes the live WebSocket connection with the
                // given acceptKey (simulating an unplanned drop). A socket-close failure must
                // reply an error, not throw inside the master loop.
                $acceptKey = $request->payload[CommandConstants::FIELD_ACCEPT_KEY] ?? null;
                if (!is_string($acceptKey) || $acceptKey === '') {
                    $reply = CommandReplyDTO::error($request->correlationId, 'Missing acceptKey');
                } else {
                    try {
                        $dropped = $this->server->dropWebSocketConnection($acceptKey);
                        $reply = CommandReplyDTO::ok($request->correlationId, [
                            CommandConstants::FIELD_ACCEPT_KEY => $acceptKey,
                            CommandConstants::FIELD_DROPPED => $dropped,
                        ]);
                    } catch (HilosException $e) {
                        $reply = CommandReplyDTO::error($request->correlationId, $e->getMessage());
                    }
                }
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::CONNECTION_TEST_LIVENESS) {
                // Test-only: the master brings one liveness moment of a browser's sockets to now and
                // keeps their liveness on the spot. Answered here rather than parked, because the
                // sockets and their clocks are the master's own and no agent holds them.
                $reply = $this->answerConnectionLiveness($request);
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::TABLE_TEST_LAG) {
                // Test-only: put an artificial lag on this node's table windows and facet counts
                // (HIL-1020). Answered here rather than parked, because the lag is a row of the
                // master's own runtime state and no agent owns it.
                $reply = $this->answerTableLag($request);
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::TABLE_TEST_REFUSE) {
                // Test-only: refuse the windows of one table on this node (HIL-1131). Answered here
                // rather than parked, because the refused table is a row of the master's own runtime
                // state and no agent owns it.
                $reply = $this->answerTableRefusal($request);
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::ADMIN_VIEW_MODE_TEST) {
                // Test-only: turn this node's admin view mode on or off until it restarts (HIL-1249).
                // Answered here rather than parked, because the mode is a row of the master's own
                // runtime state and no agent owns it; refused on a node of a cluster (HIL-1274).
                $reply = $this->answerAdminViewMode($request);
                $this->queueWrite($reply->toJson() . "\n");
                continue;
            }

            if ($request->command === CliCommands::ORM_TEST_FORGET) {
                $door = $this->server->testOrmForgetDoor();
                if ($door === null) {
                    $this->queueWrite(CommandReplyDTO::error(
                        $request->correlationId,
                        'This daemon has no ORM forget door',
                    )->toJson() . "\n");
                    continue;
                }
                $this->hold($request);
                $door->requestOrmForget($request);
                return;
            }

            if ($request->command === CliCommands::DAEMON_TEST_NODE_REPORT) {
                // Test-only: held rather than parked for an agent, because the master forces its own
                // frames first and asks its node agent only once the process roster has gone out.
                $door = $this->server->daemonNodeReportTestDoor();
                if ($door === null) {
                    $this->queueWrite(CommandReplyDTO::error(
                        $request->correlationId,
                        'This daemon has no Daemon node report door',
                    )->toJson() . "\n");
                    continue;
                }
                $this->hold($request);
                $door->requestNodeReport($request);
                return;
            }

            if ($request->command === CliCommands::CRON_TEST_PAUSE || $request->command === CliCommands::CRON_TEST_CANCEL_PAUSE) {
                $door = $this->server->cronFireTestDoor();
                if ($door === null) {
                    $this->queueWrite(CommandReplyDTO::error(
                        $request->correlationId,
                        'This daemon has no cron schedule door',
                    )->toJson() . "\n");
                    continue;
                }
                $this->hold($request);
                $door->requestCronSchedule($request);
                return;
            }

            if ($request->command === CliCommands::CRON_TEST_FIRE) {
                // Test-only: held rather than parked for an agent, because the master answers for its
                // own rule at once and hands an agent's rule to the worker running the agent, whose
                // answer comes after the tick that fired it.
                $door = $this->server->cronFireTestDoor();
                if ($door === null) {
                    $this->queueWrite(CommandReplyDTO::error(
                        $request->correlationId,
                        'This daemon has no cron fire door',
                    )->toJson() . "\n");
                    continue;
                }
                $agentId = $request->payload[CommandConstants::FIELD_AGENT_ID] ?? null;
                $ruleName = $request->payload[CommandConstants::FIELD_RULE_NAME] ?? null;
                if (!array_key_exists(CommandConstants::FIELD_AGENT_ID, $request->payload)
                    || ($agentId !== null && (!is_string($agentId) || $agentId === ''))
                    || !is_string($ruleName) || $ruleName === '') {
                    $this->queueWrite(CommandReplyDTO::error(
                        $request->correlationId,
                        CronFireTestRequests::INVALID_PAYLOAD,
                    )->toJson() . "\n");
                    continue;
                }
                $this->hold($request);
                $door->requestCronFire($request);
                return;
            }

            if ($request->command === CliCommands::ACCOUNT_TEST_OPERATION_PROBE) {
                try {
                    AccountOperationProbeRequest::fromArray($request->payload);
                } catch (InvalidFormatException $failure) {
                    $this->queueWrite(CommandReplyDTO::error($request->correlationId, $failure->getMessage())->toJson() . "\n");
                    continue;
                }
                $door = $this->server->accountOperationProbeTestDoor();
                if ($door === null) {
                    $this->queueWrite(CommandReplyDTO::error(
                        $request->correlationId,
                        'This daemon has no account operation probe door',
                    )->toJson() . "\n");
                    continue;
                }
                $this->hold($request);
                $door->requestAccountOperationProbe($request);
                return;
            }

            if ($request->command === CliCommands::AGENT_RESTART) {
                $door = $this->server->agentRestartDoor();
                if ($door === null) {
                    $this->queueWrite(CommandReplyDTO::error(
                        $request->correlationId,
                        'This daemon restarts no agents',
                    )->toJson() . "\n");
                    continue;
                }

                $this->hold($request);
                $door->requestAgentRestart($request->withOriginNodeId(
                    Hilos::$cluster?->isEnabled() === true ? Hilos::$cluster->localNodeId() : null,
                ));

                return;
            }

            if (in_array($request->command, ClusterLeaderCommands::COMMANDS, true)) {
                $refusal = $this->startLeaderCommand($request);
                if ($refusal === null) {
                    return;
                }
                $this->queueWrite($refusal->toJson() . "\n");
                continue;
            }

            // Publish the exact socket address before the FIFO can wake a reader.
            $nodeId = Hilos::$cluster?->isEnabled() === true ? Hilos::$cluster->localNodeId() : null;
            $attemptId = CommandReplyOrigins::issueAttempt($nodeId);
            $request = $request->withOriginNodeId($nodeId)->forAttempt($attemptId);
            $source = $this->server->holdAttempt($attemptId, $this);
            $this->hold($request);
            Logger::info("Command channel: parked {$request->command} #{$request->correlationId} for its agent");
            Hilos::$sr->queueSignal(
                signalSource: $source,
                signalType: new SignalType(SignalTypeConstants::COMMAND_REQUEST),
                signalName: new SignalName($request->command),
                signalData: $request,
            );

            return;
        }
    }

    /**
     * Holds the caller before entering the leader's decision, which may answer inline.
     *
     * @param CommandRequestDTO $request Operator request naming the target node
     * @return ?CommandReplyDTO Refusal before parking, or null once the attempt owns the reply
     * @throws ClusterDisabledException When the local node identity is unavailable outside a cluster
     * @throws ClusterConfigurationException When the local node identity cannot be read
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When parking or executing the command cannot obtain entropy
     * @throws EventLoopException When a native deadline cannot be armed or released
     */
    private function startLeaderCommand(CommandRequestDTO $request): ?CommandReplyDTO
    {
        $correlationId = $request->correlationId;
        $nodeId = $request->payload[CommandConstants::FIELD_NODE_ID] ?? null;
        $nodeId = is_string($nodeId) ? trim($nodeId) : null;
        if ($nodeId === null || $nodeId === '') {
            return CommandReplyDTO::error($correlationId, 'Node id is missing or invalid (invalid_node_id)');
        }
        $cancelDrain = false;
        if ($request->command === CliCommands::CLUSTER_UNCORDON
            && array_key_exists(ClusterCommandConstants::FIELD_CANCEL_DRAIN, $request->payload)) {
            $cancelDrain = $request->payload[ClusterCommandConstants::FIELD_CANCEL_DRAIN];
            if (!is_bool($cancelDrain)) {
                return CommandReplyDTO::error($correlationId, 'Consent to cancel a drain must be true or false (invalid_cancel_drain)');
            }
        }
        $voterSetNumber = $request->payload[ClusterCommandConstants::FIELD_VOTER_SET_NUMBER] ?? null;
        $changeId = $request->payload[ClusterCommandConstants::FIELD_CHANGE_ID] ?? null;
        if (in_array($request->command, ClusterLeaderCommands::VOTE_COMMANDS, true) && !self::namesChange($request)) {
            return CommandReplyDTO::error($correlationId, 'Voter set number or change id is missing or invalid (invalid_change)');
        }

        if (Hilos::$cluster?->isEnabled() !== true) {
            return CommandReplyDTO::error($correlationId, "Node {$nodeId}: cluster_disabled");
        }
        $command = $request->command;
        $commands = Hilos::$cluster->leaderCommands();
        if ($commands === null) {
            return self::leaderReply($command, $correlationId, $nodeId, ClusterLeaderCommandEnd::NoLeader);
        }

        $deadlineAtMs = TimeHelper::nowMs() + PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS;
        $attemptId = CommandReplyOrigins::issueAttempt(Hilos::$cluster->localNodeId());
        $request = $request->forAttempt($attemptId);
        $server = $this->server;
        $deliver = static fn (
            NodeAdmissionOutcome|NodePlacementModeOutcome|NodeUncordonOutcome|VoterChangeOutcome|ClusterLeaderCommandEnd $outcome,
        ) => $server->deliverAttempt($attemptId, self::leaderReply($command, $correlationId, $nodeId, $outcome));
        $starting = true;
        $finished = null;
        $onOutcome = static function (
            NodeAdmissionOutcome|NodePlacementModeOutcome|NodeUncordonOutcome|VoterChangeOutcome|ClusterLeaderCommandEnd $outcome,
        ) use ($deliver, &$starting, &$finished): void {
            if ($finished !== null) {
                return;
            }
            $finished = $outcome;
            if (!$starting) {
                $deliver($outcome);
            }
        };

        $server->holdAttempt($attemptId, $this);
        $this->heldLeaderNodeId = $nodeId;
        $this->hold($request);
        try {
            match ($command) {
                CliCommands::CLUSTER_JOIN => $commands->join($nodeId, $deadlineAtMs, $onOutcome),
                CliCommands::CLUSTER_CORDON => $commands->cordon($nodeId, $deadlineAtMs, $onOutcome),
                CliCommands::CLUSTER_UNCORDON => $commands->uncordon($nodeId, $cancelDrain, $deadlineAtMs, $onOutcome),
                CliCommands::CLUSTER_VOTE_GRANT => $commands->grantVote($nodeId, $voterSetNumber, $changeId, $deadlineAtMs, $onOutcome),
                CliCommands::CLUSTER_VOTE_REVOKE => $commands->revokeVote($nodeId, $voterSetNumber, $changeId, $deadlineAtMs, $onOutcome),
                ClusterCommandConstants::VOTE_STATUS_COMMAND =>
                    $commands->voteStatus($nodeId, $voterSetNumber, $changeId, $deadlineAtMs, $onOutcome),
            };
        } catch (RandomException | EventLoopException $failure) {
            // The client I/O guard owns cleanup. Keep inline and later outcomes off this socket.
            throw $failure;
        } catch (Throwable $failure) {
            Logger::error("Command channel: {$command} for node {$nodeId} #{$correlationId}: {$failure->getMessage()}");
            $finished = ClusterLeaderCommandEnd::Unknown;
        }
        // Local execution can report a write from a finally block and still throw.
        $starting = false;
        if ($finished !== null) {
            $deliver($finished);
        }

        return null;
    }

    /**
     * @param string $command Held leader command
     * @param string $correlationId Operator's socket correlation
     * @param string $nodeId Validated target node id
     * @param NodeAdmissionOutcome|NodePlacementModeOutcome|NodeUncordonOutcome|VoterChangeOutcome|ClusterLeaderCommandEnd $outcome End of the
     *        operation or its delivery
     * @return CommandReplyDTO Terminal result for the command socket
     */
    private static function leaderReply(
        string $command,
        string $correlationId,
        string $nodeId,
        NodeAdmissionOutcome|NodePlacementModeOutcome|NodeUncordonOutcome|VoterChangeOutcome|ClusterLeaderCommandEnd $outcome,
    ): CommandReplyDTO {
        if ($outcome instanceof ClusterLeaderCommandEnd && $outcome !== ClusterLeaderCommandEnd::Unknown) {
            return CommandReplyDTO::error($correlationId, "Node {$nodeId}: {$outcome->value}");
        }

        if ($command === CliCommands::CLUSTER_JOIN) {
            $admission = $outcome instanceof NodeAdmissionOutcome && $outcome->nodeId === $nodeId ? $outcome : null;
            return self::joinReply($correlationId, $nodeId, $admission);
        }
        if (in_array($command, ClusterLeaderCommands::VOTE_COMMANDS, true)) {
            return self::voteReply($command, $correlationId, $nodeId, $outcome instanceof VoterChangeOutcome ? $outcome : null);
        }

        $uncordon = $outcome instanceof NodeUncordonOutcome ? $outcome : null;
        $placement = $outcome instanceof NodePlacementModeOutcome ? $outcome : $uncordon?->placement;
        if ($placement?->refusal !== null) {
            return CommandReplyDTO::error($correlationId, self::placementRefusal($nodeId, $placement, $uncordon?->drain));
        }

        $payload = [
            ClusterCommandConstants::FIELD_NODE_ID => $nodeId,
            ClusterCommandConstants::FIELD_RESULT => ($placement?->result ?? NodePlacementModeResult::Unknown)->value,
            ClusterCommandConstants::FIELD_MODE => $placement?->mode?->value,
            ClusterCommandConstants::FIELD_REVISION => $placement?->revision,
            ClusterCommandConstants::FIELD_CONFIRMED => $placement?->confirmed ?? false,
        ];
        if ($command === CliCommands::CLUSTER_UNCORDON) {
            $payload += [
                ClusterCommandConstants::FIELD_DRAIN => $uncordon?->drain,
                ClusterCommandConstants::FIELD_WORK_READINESS => $uncordon?->workReadiness?->value,
                ClusterCommandConstants::FIELD_NODE_BROWSER_ENTRANCE => $uncordon?->browserEntrance?->value,
            ];
        }
        return CommandReplyDTO::ok($correlationId, $payload);
    }

    /**
     * @param string $nodeId Target of the cordon or uncordon
     * @param NodePlacementModeOutcome $placement Refused change of its placement mode
     * @param ?string $drain Status of its drain record, null when it was not read
     * @return string Reason with what the leader knows of the node, and the way on when a drain holds the block
     */
    private static function placementRefusal(string $nodeId, NodePlacementModeOutcome $placement, ?string $drain): string
    {
        $known = $placement->refusal === NodePlacementModeRefusal::DrainActive ? ["drain {$drain}"] : [];
        if ($placement->confirmed) {
            array_push($known, "placement {$placement->mode->value}", "revision {$placement->revision}");
        }
        $message = "Node {$nodeId}: {$placement->refusal->value}" . ($known === [] ? '' : ' (' . implode(', ', $known) . ')');
        return in_array($placement->refusal, [NodePlacementModeRefusal::DrainActive, NodePlacementModeRefusal::DrainUnconfirmed], true)
            ? $message . '. To cancel the drain and reopen the node, repeat with --cancel-drain'
            : $message;
    }

    /**
     * @param string $correlationId Original command socket correlation
     * @param string $nodeId Target of this attempt
     * @param ?NodeAdmissionOutcome $admission Leader's decision, absent on lost confirmation
     * @return CommandReplyDTO Only an acceptance carries the run and its readiness
     */
    private static function joinReply(string $correlationId, string $nodeId, ?NodeAdmissionOutcome $admission): CommandReplyDTO
    {
        if ($admission?->refusal !== null) {
            $message = "Node {$nodeId}: {$admission->refusal->value}";
            if ($admission->refusalDetail !== null) {
                $message .= " ({$admission->refusalDetail})";
            }
            return CommandReplyDTO::error($correlationId, $message);
        }

        $payload = [
            ClusterCommandConstants::FIELD_NODE_ID => $nodeId,
            ClusterCommandConstants::FIELD_RESULT => ($admission?->result ?? ClusterLeaderCommandEnd::Unknown)->value,
        ];
        if ($admission?->isAccepted()) {
            $payload += [
                ClusterCommandConstants::FIELD_NODE_NAME => $admission->nodeName,
                ClusterCommandConstants::FIELD_NODE_ROLE => $admission->role->value,
                ClusterCommandConstants::FIELD_ACCEPTED_START => $admission->acceptedStart,
                ClusterCommandConstants::FIELD_HAS_VOTE => $admission->hasVote,
                ClusterCommandConstants::FIELD_WORK_READINESS => $admission->workReadiness->value,
            ];
        }
        return CommandReplyDTO::ok($correlationId, $payload);
    }

    /**
     * @param CommandRequestDTO $request Vote command read from the socket
     * @return bool Whether it carries the identifier of its change and the voter set number that change starts
     *     from. A status request says null for a number that is not chosen yet.
     */
    private static function namesChange(CommandRequestDTO $request): bool
    {
        $changeId = $request->payload[ClusterCommandConstants::FIELD_CHANGE_ID] ?? null;
        $number = $request->payload[ClusterCommandConstants::FIELD_VOTER_SET_NUMBER] ?? null;
        $numbered = $number === null
            ? $request->command === ClusterCommandConstants::VOTE_STATUS_COMMAND
                && array_key_exists(ClusterCommandConstants::FIELD_VOTER_SET_NUMBER, $request->payload)
            : is_int($number) && $number >= VoterSetRecord::FIRST_RECORD_NUMBER;
        return $numbered && is_string($changeId) && preg_match(ClusterCommandConstants::CHANGE_ID_PATTERN, $changeId) === 1;
    }

    /**
     * Three refusals of the leader are an answer here and not an error, because the caller reads the voter set from
     * them: a grant finds that the master has its vote, a removal finds that it has none, and a status request finds
     * that the number has moved on.
     *
     * @param string $command Grant, removal or status request
     * @param string $correlationId Original command socket correlation
     * @param string $nodeId Target of this attempt
     * @param ?VoterChangeOutcome $outcome Leader's answer about the change, absent on lost confirmation
     * @return CommandReplyDTO Result with the accepted voter set, or the reason of a refusal
     */
    private static function voteReply(string $command, string $correlationId, string $nodeId, ?VoterChangeOutcome $outcome): CommandReplyDTO
    {
        $answers = match ($command) {
            CliCommands::CLUSTER_VOTE_GRANT => VoterChangeRefusal::AlreadyVoter,
            CliCommands::CLUSTER_VOTE_REVOKE => VoterChangeRefusal::NotVoter,
            ClusterCommandConstants::VOTE_STATUS_COMMAND => VoterChangeRefusal::StaleNumber,
        };
        if ($outcome?->refusal !== null && $outcome->refusal !== $answers) {
            return CommandReplyDTO::error($correlationId, self::voteRefusal($nodeId, $outcome, $outcome->refusal));
        }

        $accepted = $outcome === null ? null : self::acceptedVoterSet($outcome);
        return CommandReplyDTO::ok($correlationId, [
            ClusterCommandConstants::FIELD_NODE_ID => $nodeId,
            ClusterCommandConstants::FIELD_RESULT => ($outcome?->refusal ?? $outcome?->result ?? VoterChangeResult::Unknown)->value,
            ClusterCommandConstants::FIELD_VOTER_SET => $accepted?->toArray(),
            ClusterCommandConstants::FIELD_QUORUM_SIZE => $accepted?->quorumSize(),
        ]);
    }

    /**
     * @param string $nodeId Target of the vote command
     * @param VoterChangeOutcome $outcome Refused command with what the leader knows of the voter set
     * @param VoterChangeRefusal $refusal Why it was refused
     * @return string Reason, the voter set the operator can rely on if the answer gives one, and what the operator can do
     */
    private static function voteRefusal(string $nodeId, VoterChangeOutcome $outcome, VoterChangeRefusal $refusal): string
    {
        $message = "Node {$nodeId}: {$refusal->value}";
        $accepted = self::acceptedVoterSet($outcome);
        if ($accepted !== null) {
            $message .= " (voter set {$accepted->number}: " . implode(', ', array_column($accepted->voters, 'nodeId'))
                . "; majority {$accepted->quorumSize()})";
        }
        $revoke = CliCommands::CLUSTER_VOTE_REVOKE;
        $wayOn = match ($refusal) {
            VoterChangeRefusal::LeaderUnconfirmed => 'The leader has just been elected. Repeat the command.',
            VoterChangeRefusal::ChangeInFlight => 'Another change is on its way. Repeat the command after it ends.',
            VoterChangeRefusal::StaleNumber => 'The voter set has changed since this command was given.',
            VoterChangeRefusal::LastVote => 'It is the only voter. Give a vote to another master first.',
            VoterChangeRefusal::ActingLeader => 'It leads the cluster now, and a leader does not remove its own vote. While the other voters have'
                . ' a majority without it, restart its daemon so that another master takes the lead, then repeat the command.',
            VoterChangeRefusal::VoterUnavailable =>
                'It is in the voter set, but the leader has no working voter link to it. Check its role, link and log.',
            VoterChangeRefusal::VoterFileReplaced =>
                "Its vote belongs to its former voter file. Remove that vote first with {$revoke}, then repeat the command.",
            VoterChangeRefusal::NoMajority => 'Too few voters of the new set are linked to the leader. Restore their links, or first remove'
                . " the vote of a voter that is gone with {$revoke}.",
            VoterChangeRefusal::CandidateNotReady => 'It must run as a master, have a working link to the leader and have saved this voter set.'
                . ' Check its role, link and log, then repeat the command.',
            VoterChangeRefusal::CandidateNotLinked => 'It has no link to ' . implode(', ', $outcome->unlinked)
                . ". Restore these links. The vote of a voter that is gone has to be removed first with {$revoke}.",
            default => null,
        };
        return $wayOn === null ? $message : "{$message}. {$wayOn}";
    }

    /**
     * An answer that a change is on its way gives no voter set, also while the candidate is only being asked and
     * the accepted record still stands.
     *
     * @param VoterChangeOutcome $outcome Leader's answer about one change
     * @return ?VoterSetRecord Voter set the operator can rely on, or null when the answer names no record, comes
     *     from a leader that is not confirmed in its term, or says that a change is on its way
     */
    private static function acceptedVoterSet(VoterChangeOutcome $outcome): ?VoterSetRecord
    {
        $open = $outcome->result === VoterChangeResult::InFlight
            || in_array($outcome->refusal, [VoterChangeRefusal::LeaderUnconfirmed, VoterChangeRefusal::ChangeInFlight], true);
        return $open ? null : $outcome->record;
    }

    /** @return ?CommandReplyDTO Timeout for the current hold, or null while no deadline is due */
    private function expiredHoldReply(): ?CommandReplyDTO
    {
        if ($this->heldCorrelationId === null
            || hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND < $this->heldDeadline) {
            return null;
        }

        Logger::warning("Command channel: gave up holding {$this->traceOfHeldRequest()}");
        return $this->heldLeaderNodeId === null
            ? CommandReplyDTO::error($this->heldCorrelationId, 'Command timed out')
            : self::leaderReply($this->heldCommand, $this->heldCorrelationId, $this->heldLeaderNodeId, ClusterLeaderCommandEnd::Unknown);
    }

    /**
     * @param CommandReplyDTO $reply Terminal answer after delivery or abandonment removed the server entry
     * @throws EventLoopException When the held timer cannot be canceled
     */
    private function finishReply(CommandReplyDTO $reply): void
    {
        Logger::info("Command channel: answered {$this->traceOfHeldRequest()}");
        $this->queueWrite($reply->toJson() . "\n");
        $wasHeld = $this->heldCorrelationId !== null;
        $this->heldCorrelationId = null;
        $this->heldAttemptId = null;
        $this->heldLeaderNodeId = null;
        $this->heldCommand = '';
        $this->heldDeadline = null;
        $this->heldTimer?->armAt(null);
        if ($wasHeld) {
            // A real release is one new parsing opportunity, even without another peer write.
            $this->continueReadBuffer();
        }
    }

    /**
     * @param string $correlationId External identity of the caller leaving
     * @throws EventLoopException When rearming remaining requests fails
     */
    private function abandonHeldRequest(string $correlationId): void
    {
        if ($this->heldAttemptId === null) {
            $this->server->abandon($correlationId);
        } else {
            $this->server->abandonAttempt($correlationId, $this->heldAttemptId);
        }
    }

    /**
     * Install the hold before a door can answer synchronously.
     *
     * @param CommandRequestDTO $request Newly held command
     * @throws EventLoopException When the original channel deadline cannot be armed
     */
    private function hold(CommandRequestDTO $request): void
    {
        $this->heldCorrelationId = $request->correlationId;
        $this->heldSince = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $this->heldDeadline = $this->heldSince + CommandChannelWindows::CHANNEL_HELD_SECONDS;
        $this->heldCommand = $request->command;
        $this->heldAttemptId = $request->commandAttemptId;
        if ($this->heldAttemptId === null) {
            $this->server->hold($request->correlationId, $this);
        }
        $this->heldTimer?->armAt($this->heldDeadline);
    }

    /**
     * Attaches or detaches a browser connection on this node's index (HIL-668).
     *
     * @param CommandRequestDTO $request Attach or detach request naming the accept key
     * @return CommandReplyDTO Reply naming the key, or the error to answer instead
     */
    private function answerClientAttachment(CommandRequestDTO $request): CommandReplyDTO
    {
        // external-boundary: a test harness's command line, checked on the very next line
        $acceptKey = $request->payload[CommandConstants::FIELD_ACCEPT_KEY] ?? null;
        if (!is_string($acceptKey) || $acceptKey === '') {
            return CommandReplyDTO::error($request->correlationId, 'Missing acceptKey');
        }

        try {
            $connections = Hilos::$cluster?->clientConnections();
            if ($connections === null) {
                return CommandReplyDTO::error($request->correlationId, 'No cluster connection index on this node');
            }

            if ($request->command === CliCommands::CLUSTER_TEST_CLIENT_ATTACH) {
                $connections->attachLocal($acceptKey);
            } else {
                $connections->detachLocal($acceptKey);
            }
        } catch (HilosException $e) {
            return CommandReplyDTO::error($request->correlationId, $e->getMessage());
        }

        return CommandReplyDTO::ok($request->correlationId, [
            CommandConstants::FIELD_ACCEPT_KEY => $acceptKey,
        ]);
    }

    /**
     * Brings the liveness moment this request names to now on the sockets of one browser on this master.
     *
     * The browser is named by its session token and the sockets are found by its hash, the form
     * a socket holds it in. A count of zero is an answer, not a refusal: the caller decides what
     * no live socket of that browser here means. A tick that fails is answered as an error rather
     * than thrown, because this runs inside the master loop.
     *
     * @param CommandRequestDTO $request Liveness request naming the session token and the moment
     * @return CommandReplyDTO Reply carrying how many sockets took the moment, or the error to answer instead
     */
    private function answerConnectionLiveness(CommandRequestDTO $request): CommandReplyDTO
    {
        // external-boundary: a test harness's command line, checked on the very next line
        $sessionToken = $request->payload[CommandConstants::FIELD_SESSION_TOKEN] ?? null;
        if (!is_string($sessionToken) || $sessionToken === '') {
            return CommandReplyDTO::error($request->correlationId, 'Missing sessionToken');
        }

        // external-boundary: the same command line, checked on the very next lines
        $momentName = $request->payload[CommandConstants::FIELD_MOMENT] ?? null;
        $moment = is_string($momentName) ? WebSocketLivenessMoment::tryFrom($momentName) : null;
        if ($moment === null) {
            return CommandReplyDTO::error($request->correlationId, 'moment must be probably-offline, close or check');
        }

        $door = $this->server->connectionLivenessTestDoor();
        if ($door === null) {
            return CommandReplyDTO::error($request->correlationId, 'This daemon has no connection liveness door');
        }

        try {
            $sockets = $door->bringLivenessMomentToNow(ProtectedModeRuntime::hashSessionToken($sessionToken), $moment);
        } catch (HilosException $e) {
            return CommandReplyDTO::error($request->correlationId, $e->getMessage());
        }

        return CommandReplyDTO::ok($request->correlationId, [CommandConstants::FIELD_SOCKETS => $sockets]);
    }

    /**
     * Writes the test-only table lag this request names and answers with the row as written (HIL-1020).
     *
     * Every request names the whole state: a lag it leaves out is a lag it wants off, so a bare
     * request takes both off. Each value is refused unless it is a whole number of milliseconds -
     * a negative or fractional lag has no meaning to the queue that reads it. The reply is read
     * back from the row rather than echoed from the request, so what the caller is told is what
     * the workers of this node will read.
     *
     * @param CommandRequestDTO $request Lag request naming the window and facet lags in milliseconds
     * @return CommandReplyDTO Reply carrying both lags after the write, or the error to answer instead
     */
    private function answerTableLag(CommandRequestDTO $request): CommandReplyDTO
    {
        $lags = [];
        foreach ([CommandConstants::FIELD_WINDOW_MS, CommandConstants::FIELD_FACETS_MS] as $field) {
            // external-boundary: a test harness's command line, checked on the very next line
            $lag = $request->payload[$field] ?? 0;
            if (!is_int($lag) || $lag < 0) {
                return CommandReplyDTO::error(
                    $request->correlationId,
                    "{$field} must be a whole number of milliseconds, 0 or more",
                );
            }

            $lags[$field] = $lag;
        }

        $row = Hilos::$rt?->hilosTableLagRuntime;
        if ($row === null) {
            return CommandReplyDTO::error($request->correlationId, 'This node holds no runtime state for a table lag');
        }

        try {
            $row->actions->set($lags[CommandConstants::FIELD_WINDOW_MS], $lags[CommandConstants::FIELD_FACETS_MS]);
        } catch (HilosException $e) {
            return CommandReplyDTO::error($request->correlationId, $e->getMessage());
        }

        return CommandReplyDTO::ok($request->correlationId, [
            CommandConstants::FIELD_WINDOW_MS => $row->windowMs,
            CommandConstants::FIELD_FACETS_MS => $row->facetsMs,
        ]);
    }

    /**
     * Sets the master-local test shift used in cluster clock probe answers.
     *
     * @param CommandRequestDTO $request Request carrying the signed shift in milliseconds
     * @return CommandReplyDTO Reply carrying the shift read from the clock, or the refusal
     */
    private function answerClockShift(CommandRequestDTO $request): CommandReplyDTO
    {
        $shiftMs = array_key_exists(CommandConstants::FIELD_SHIFT_MS, $request->payload)
            ? $request->payload[CommandConstants::FIELD_SHIFT_MS]
            : 0;
        if (!is_int($shiftMs) || abs($shiftMs) > self::MAX_CLOCK_TEST_SHIFT_MS) {
            return CommandReplyDTO::error(
                $request->correlationId,
                'shiftMs must be a whole number of milliseconds within one day',
            );
        }

        $clock = Hilos::$cluster?->clock();
        if ($clock === null) {
            return CommandReplyDTO::error(
                $request->correlationId,
                'This node is not in a cluster: there is no clock check to shift',
            );
        }

        $clock->setTestShift($shiftMs);

        return CommandReplyDTO::ok($request->correlationId, [
            CommandConstants::FIELD_SHIFT_MS => $clock->testShiftMs(),
        ]);
    }

    /**
     * Writes the table whose windows this request refuses and answers with the row as written (HIL-1131).
     *
     * Every request names the whole state: a request without a table takes the refusal off. The key
     * is not checked against the tables this node serves - the master serves none, and a key no
     * table wears simply refuses nothing. The reply is read back from the row rather than echoed
     * from the request, so what the caller is told is what the workers of this node will read.
     *
     * @param CommandRequestDTO $request Refusal request naming the table by its wire key
     * @return CommandReplyDTO Reply carrying the refused table after the write, or the error to answer instead
     */
    private function answerTableRefusal(CommandRequestDTO $request): CommandReplyDTO
    {
        // external-boundary: a test harness's command line, checked on the very next line; absent means off
        $tableKey = $request->payload[CommandConstants::FIELD_TABLE_KEY] ?? '';
        if (!is_string($tableKey)) {
            return CommandReplyDTO::error($request->correlationId, 'tableKey must be a string');
        }

        $row = Hilos::$rt?->hilosTableRefusalRuntime;
        if ($row === null) {
            return CommandReplyDTO::error($request->correlationId, 'This node holds no runtime state for a table refusal');
        }

        try {
            $row->actions->set($tableKey);
        } catch (HilosException $e) {
            return CommandReplyDTO::error($request->correlationId, $e->getMessage());
        }

        return CommandReplyDTO::ok($request->correlationId, [
            CommandConstants::FIELD_TABLE_KEY => $row->tableKey,
        ]);
    }

    /**
     * Writes the admin view mode this request names and answers with the row as written (HIL-1249).
     *
     * The request must say on or off outright: a mode it leaves out or names as anything but a
     * boolean is refused and the row is left as it was, since guessing a direction would flip a
     * stand's mode under the case that asked. The latch is not touched - a stand has none, and
     * the socket refuses this command on production. The reply is read back from the row rather
     * than echoed from the request, so what the caller is told is what the workers of this node
     * will read.
     *
     * On a cluster the lever is refused: it would change one node, while the peer handshake
     * marker is read only at startup, so the nodes would diverge silently (HIL-1274).
     *
     * @param CommandRequestDTO $request Mode request naming on or off
     * @return CommandReplyDTO Reply carrying the mode after the write, or the error to answer instead
     */
    private function answerAdminViewMode(CommandRequestDTO $request): CommandReplyDTO
    {
        try {
            if (Hilos::$cluster?->isEnabled() === true) {
                return CommandReplyDTO::error(
                    $request->correlationId,
                    'On a cluster the admin view mode is what HILOS_ADMIN_VIEW_MODE_ENABLED says on every node,'
                    . ' and a node that says otherwise is refused by the rest: set the variable on every node and restart them.',
                );
            }
        } catch (HilosException $e) {
            return CommandReplyDTO::error($request->correlationId, $e->getMessage());
        }

        // external-boundary: a test harness's command line, checked on the very next line
        $enabled = $request->payload[CommandConstants::FIELD_ENABLED] ?? null;
        if (!is_bool($enabled)) {
            return CommandReplyDTO::error($request->correlationId, 'enabled must be true or false');
        }

        $row = Hilos::$rt?->hilosAdminViewModeRuntime;
        if ($row === null) {
            return CommandReplyDTO::error($request->correlationId, 'This node holds no runtime state for the admin view mode');
        }

        try {
            $row->actions->set($enabled);
        } catch (HilosException $e) {
            return CommandReplyDTO::error($request->correlationId, $e->getMessage());
        }

        return CommandReplyDTO::ok($request->correlationId, [
            CommandConstants::FIELD_ENABLED => $row->enabled,
        ]);
    }

    /**
     * Raises the signal a test asks this node to send a browser, addressed or fanned out.
     *
     * The addressed one needs its target; the fan-out names nobody by design, so it takes no
     * accept key at all rather than an ignored one.
     *
     * @param CommandRequestDTO $request Send or fanout request
     * @return CommandReplyDTO Reply naming what was raised, or the error to answer instead
     */
    private function answerClientSignal(CommandRequestDTO $request): CommandReplyDTO
    {
        $addressed = $request->command === CliCommands::CLUSTER_TEST_CLIENT_SEND;
        // external-boundary: a test harness's command line, checked on the very next lines
        $acceptKey = $request->payload[CommandConstants::FIELD_ACCEPT_KEY] ?? null;
        if ($addressed && (!is_string($acceptKey) || $acceptKey === '')) {
            return CommandReplyDTO::error($request->correlationId, 'Missing acceptKey');
        }

        $text = $request->payload[CommandConstants::FIELD_TEXT] ?? null;
        if (!is_string($text) || $text === '') {
            return CommandReplyDTO::error($request->correlationId, 'Missing text');
        }

        try {
            Hilos::$sr->queueSignal(
                signalSource: new SignalSource(SignalSource::DAEMON),
                signalType: new SignalType(
                    $addressed ? SignalTypeConstants::WS_USER : SignalTypeConstants::WS_ALL_CONNECTED,
                ),
                signalName: new SignalName(ClusterCommandConstants::SIGNAL_CLIENT_TEST),
                signalData: new WebSocketSignalData(
                    data: new SignalData([CommandConstants::FIELD_TEXT => $text]),
                    targetAcceptKey: $addressed && is_string($acceptKey) ? $acceptKey : null,
                ),
            );
        } catch (HilosException $e) {
            return CommandReplyDTO::error($request->correlationId, $e->getMessage());
        }

        return CommandReplyDTO::ok($request->correlationId, [
            CommandConstants::FIELD_TEXT => $text,
        ]);
    }

    /**
     * Raises the DB sync fact a worker raises after writing a row, so it travels the mesh.
     *
     * The row id is expected to name nothing: the drill is about the frame crossing, and a stand
     * whose nodes carry different schemas cannot ask whether a row landed anyway. Naming a real
     * row would let the drill overwrite a neighbour's copy of somebody's settings, which is a
     * price no acceptance check should pay.
     *
     * The payload is an ordinary update fact, so nothing downstream knows this came from a
     * command line: the announce filter, the frame, the seam check and the apply are the ones
     * production uses.
     *
     * @param CommandRequestDTO $request Announce request naming a collection and a row id
     * @return CommandReplyDTO Reply naming what was raised, or the error to answer instead
     */
    private function answerDbAnnounce(CommandRequestDTO $request): CommandReplyDTO
    {
        // external-boundary: a test harness's command line, checked on the very next lines
        $collection = $request->payload[CommandConstants::FIELD_COLLECTION] ?? null;
        if (!is_string($collection) || $collection === '') {
            return CommandReplyDTO::error($request->correlationId, 'Missing collection');
        }

        // external-boundary: the same command line, checked on the very next lines
        $rowId = $request->payload[CommandConstants::FIELD_ROW_ID] ?? null;
        if (!is_string($rowId) || $rowId === '') {
            return CommandReplyDTO::error($request->correlationId, 'Missing rowId');
        }

        try {
            Hilos::$sr->queueSignal(
                signalSource: new SignalSource(SignalSource::DAEMON),
                signalType: new SignalType(SignalTypeConstants::DB_SYNC_UPDATED),
                signalName: new SignalName(SignalConstants::DB_SYNC_UPDATED),
                signalData: new DbSyncUpdatedSignalData(
                    $collection,
                    $rowId,
                    [ClusterCommandConstants::FIELD_DB_ANNOUNCE_COLUMN => $rowId],
                ),
            );
        } catch (HilosException $e) {
            return CommandReplyDTO::error($request->correlationId, $e->getMessage());
        }

        return CommandReplyDTO::ok($request->correlationId, [
            CommandConstants::FIELD_COLLECTION => $collection,
            CommandConstants::FIELD_ROW_ID => $rowId,
        ]);
    }

    /**
     * Asks for an agent to be placed, the way a frame addressed at an unplaced one does.
     *
     * The whole body of it is one call, and that is the point: what the harness needs staged is
     * an agent on a node of the leader's choosing, and the production answer to that already
     * exists. A placement of its own here would be a second placer — the very thing the leader
     * owns the view to prevent — and would also skip the guards the on-demand path carries: an
     * agent already placed, being placed, or refused is left exactly as it is.
     *
     * The index is optional and travels as null for a singleton agent, which is how every other
     * placement API spells the same thing.
     *
     * @param CommandRequestDTO $request Placement request naming an agent type and optional index
     * @return CommandReplyDTO Reply naming what was asked for, or the error to answer instead
     */
    private function answerAgentPlace(CommandRequestDTO $request): CommandReplyDTO
    {
        // external-boundary: a test harness's command line, checked on the very next lines
        $agentType = $request->payload[CommandConstants::FIELD_AGENT_TYPE] ?? null;
        if (!is_string($agentType) || $agentType === '') {
            return CommandReplyDTO::error($request->correlationId, 'Missing agentType');
        }

        // external-boundary: the same command line; absent or null means a singleton agent
        $agentIndex = $request->payload[CommandConstants::FIELD_AGENT_INDEX] ?? null;
        if ($agentIndex !== null && (!is_string($agentIndex) || $agentIndex === '')) {
            return CommandReplyDTO::error($request->correlationId, 'agentIndex must be a non-empty string');
        }

        try {
            $placement = Hilos::$cluster?->placement();
            if ($placement === null) {
                return CommandReplyDTO::error($request->correlationId, 'No placement coordinator on this node');
            }

            $placement->requirePlacement($agentType, $agentIndex);
        } catch (HilosException $e) {
            return CommandReplyDTO::error($request->correlationId, $e->getMessage());
        }

        return CommandReplyDTO::ok($request->correlationId, [
            CommandConstants::FIELD_AGENT_TYPE => $agentType,
            CommandConstants::FIELD_AGENT_INDEX => $agentIndex,
        ]);
    }

    /**
     * Cancels the placement of one agent, wherever its record says it runs or while it still waits.
     *
     * Only the leader answers, because the registry is the leader's, and nothing forwards the
     * request to it. The node is read off the record and not asked of the caller: an agent whose
     * record names none runs nowhere, and its cancellation has nobody to send a stop to.
     *
     * The cancellation declares whatever its ports raise, and an exception out of here would take
     * the master down, so every failure becomes the reply. By then the placement may already be
     * canceled: the error says that a port failed and not that nothing happened.
     *
     * @param CommandRequestDTO $request Cancellation request naming an agent type and optional index
     * @return CommandReplyDTO Reply naming what was canceled and the node that held it, or the error to answer instead
     */
    private function answerAgentCancel(CommandRequestDTO $request): CommandReplyDTO
    {
        // external-boundary: a test harness's command line, checked on the very next lines
        $agentType = $request->payload[CommandConstants::FIELD_AGENT_TYPE] ?? null;
        if (!is_string($agentType) || $agentType === '') {
            return CommandReplyDTO::error($request->correlationId, 'Missing agentType');
        }

        // external-boundary: the same command line; absent or null means a singleton agent
        $agentIndex = $request->payload[CommandConstants::FIELD_AGENT_INDEX] ?? null;
        if ($agentIndex !== null && (!is_string($agentIndex) || $agentIndex === '')) {
            return CommandReplyDTO::error($request->correlationId, 'agentIndex must be a non-empty string');
        }

        try {
            $cluster = Hilos::$cluster;
            $placement = $cluster?->placement();
            if ($placement === null) {
                return CommandReplyDTO::error($request->correlationId, 'No placement coordinator on this node');
            }

            if (!$cluster->amLeader()) {
                return CommandReplyDTO::error($request->correlationId, 'Not the leader');
            }

            $record = $placement->registry()->get(
                $agentIndex === null ? $agentType : $agentType . AgentConstants::ID_SEPARATOR . $agentIndex,
            );
            if ($record === null) {
                return CommandReplyDTO::error($request->correlationId, 'No placement to cancel');
            }

            $placement->stopAgentOnNode($agentType, $agentIndex, $record->nodeId);
        } catch (Throwable $e) {
            return CommandReplyDTO::error($request->correlationId, $e->getMessage());
        }

        return CommandReplyDTO::ok($request->correlationId, [
            CommandConstants::FIELD_AGENT_TYPE => $agentType,
            CommandConstants::FIELD_AGENT_INDEX => $agentIndex,
            CommandConstants::FIELD_NODE_ID => $record->nodeId,
        ]);
    }

    /**
     * Schedules the ordinary transport close of a peer's working link on the master's loop.
     *
     * @param CommandRequestDTO $request Request naming the peer node
     * @return CommandReplyDTO Reply naming the peer and session, or the refusal
     */
    private function answerLinkCut(CommandRequestDTO $request): CommandReplyDTO
    {
        $nodeId = $request->payload[CommandConstants::FIELD_NODE_ID] ?? null;
        if (!is_string($nodeId) || $nodeId === '') {
            return CommandReplyDTO::error($request->correlationId, 'Missing nodeId');
        }

        try {
            $cluster = Hilos::$cluster;
            $inspector = $cluster?->isEnabled() ? $cluster->peerSessionInspector() : null;
            if ($inspector === null) {
                return CommandReplyDTO::error(
                    $request->correlationId,
                    'This node is not in a cluster: there is no peer link to cut',
                );
            }

            $sessionId = $inspector->cutPeerLink($nodeId);
        } catch (HilosException $e) {
            return CommandReplyDTO::error($request->correlationId, $e->getMessage());
        }

        if ($sessionId === null) {
            return CommandReplyDTO::error($request->correlationId, "No working link to {$nodeId}");
        }

        return CommandReplyDTO::ok($request->correlationId, [
            CommandConstants::FIELD_NODE_ID => $nodeId,
            ClusterCommandConstants::FIELD_SESSION_ID => $sessionId,
        ]);
    }

    /**
     * Names the held request the way every line of the channel's trace names one.
     *
     * One spelling for all of them, so a mute command is read by grepping its correlation id and
     * getting the whole journey in order rather than four phrasings of the same fact.
     *
     * @return string Command, correlation id and how long it has been held, in milliseconds
     */
    private function traceOfHeldRequest(): string
    {
        $heldMs = (int)round((hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND
            - $this->heldSince) * TimeConstants::MS_PER_SECOND);

        return "{$this->heldCommand} #{$this->heldCorrelationId} after {$heldMs}ms";
    }

    /**
     * Reads the correlation id out of a line that could not be hydrated.
     *
     * The refusal still has to be answered, and the CLI on the other end is
     * waiting on this connection: a request refused for a missing command may
     * well carry the id its reply should be addressed to.
     *
     * @param string $message Raw request line
     * @return string Correlation id the line carries, or the empty string when it carries none
     */
    private static function correlationIdOf(string $message): string
    {
        $fields = json_decode($message, true);
        $correlationId = is_array($fields) ? ($fields[CommandConstants::FIELD_CORRELATION_ID] ?? null) : null;

        // external-boundary: the CLI sent a line naming no correlation id, so the reply is unaddressed
        return is_string($correlationId) ? $correlationId : '';
    }
}
