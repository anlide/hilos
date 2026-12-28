<?php

declare(strict_types=1);

namespace Demo\OnlineTesting\Tests\Integration;

use Demo\OnlineTesting\Agents\Hilos\SessionsLibraryAgent;
use Demo\OnlineTesting\Agents\Hilos\UserAgent;
use Demo\OnlineTesting\Agents\Hilos\UsersLibraryAgent;
use Demo\OnlineTesting\Agents\OnlineTestingAgent;
use Demo\OnlineTesting\Database\Database;
use Demo\OnlineTesting\Hilos;
use Demo\OnlineTesting\Runtime\View\Context\OnlineTestingRtContext;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\HilosException;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Users\DTO\UserAdminCommandDoneSignalData;
use Hilos\Users\DTO\UserAdminCreateSignalData;
use Hilos\Users\DTO\UserAdminCreateDoneSignalData;
use Hilos\Users\DTO\UserAdminCommandSignalData;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Base class for integration tests.
 *
 * Requires the MySQL test container running and the test DB reset
 * (composer run test:db-reset).
 */
abstract class IntegrationTestCase extends TestCase
{
    private const string TEST_AGENT_ID = 'test-agent';

    /** @var bool Whether the database has been initialized for this test process */
    protected static bool $dbInitialized = false;

    /** @var ?SessionsLibraryAgent Library the sessions themselves live in, built on first use */
    private ?SessionsLibraryAgent $sessionsLibrary = null;

    /** @var ?UsersLibraryAgent Users library, started on first use */
    private ?UsersLibraryAgent $usersLibrary = null;

    /** @var array<int, UserAgent> Agents of the people a case's frames reached, by person */
    private array $personAgents = [];

    /**
     * Initializes the database once and registers test truth-source ownership.
     */
    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$dbInitialized) {
            Database::initialize(initHilos: true);
            self::$dbInitialized = true;
        }
        TruthSourceRegistry::register(HilosDbContext::users, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::userRenames, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        // Framework tables these cases write through their real writers - a login, a code - and
        // not through the library that owns them. The guard asks on every table since HIL-716,
        // while a test process runs the writers under this harness id rather than under a
        // library's, so the harness claims them once for everybody.
        TruthSourceRegistry::register(HilosDbContext::sessions, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::identities, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::verifications, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::registrationReservations, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::passkeyCredentials, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::authBlocks, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::legalAcceptances, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::accessLogEntries, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        Database::handlerStart();
    }

    /**
     * Builds the sessions library the session set lives in, once per case.
     *
     * The handshake and the operator's admin:create are addressed to it since HIL-710, and
     * what they conclude reaches the project agent in a frame. Started on first use because
     * {@see SessionsLibraryAgent::onStart()} claims the session set and the users table it
     * mints into.
     *
     * @return SessionsLibraryAgent Library under test, started
     * @throws HilosException When the library's own startup fails
     */
    protected function sessionsLibrary(): SessionsLibraryAgent
    {
        if ($this->sessionsLibrary === null) {
            $this->sessionsLibrary = new SessionsLibraryAgent();
            $this->startAgent($this->sessionsLibrary);
        }

        return $this->sessionsLibrary;
    }

    /**
     * Opens one socket's session the way a node does: in the library, then told to the
     * project.
     *
     * A case calling the project agent directly would find no connection row at all - the
     * handshake is no longer its callback (HIL-710).
     *
     * @param OnlineTestingAgent $holder Agent that holds this project's connections
     * @param WebSocketHandshakeSignalDTO $data Accept key and the daemon-resolved session token
     * @throws HilosException When the handshake or the frame that follows it fails
     * @throws AgentUnknownSignalException When an agent does not know a frame it is handed
     * @throws InvalidArgumentException When a signal put back on the queue has no name
     * @throws InvalidFormatException When a frame's outcome cannot be read back
     */
    protected function deliverHandshake(OnlineTestingAgent $holder, WebSocketHandshakeSignalDTO $data): void
    {
        $library = $this->sessionsLibrary();
        $this->underAgent($library, static fn () => $library->onSignalHandshake($data, '', ''));
        $this->deliverLibraryFrames($holder);
    }

    /**
     * Runs every frame the library queued through the agent it is addressed to.
     *
     * In a node the hop is two workers taking their turn; in a case it is this call, and a
     * case that omits it will find no connection registered.
     * Everything that is not a session frame goes back on the queue in the order it was
     * taken off, so a case can still read the command replies and browser pushes the run
     * produced.
     *
     * @param OnlineTestingAgent $holder Agent that holds this project's connections
     * @throws HilosException When a frame's handler fails
     * @throws AgentUnknownSignalException When an agent does not know a frame it is handed
     * @throws InvalidArgumentException When a signal put back on the queue has no name
     * @throws InvalidFormatException When a frame's outcome cannot be read back
     */
    protected function deliverLibraryFrames(OnlineTestingAgent $holder): void
    {
        $rest = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) instanceof SignalDTO) {
            $data = $signal->data;
            if ($data instanceof AgentSignalData && $data->data instanceof SessionStateSignalData) {
                $holder->onSignalAgent($data, '', $signal->signalName->getName());

                continue;
            }
            if (($data instanceof RtSyncCreatedSignalData || $data instanceof RtSyncUpdatedSignalData
                    || $data instanceof RtSyncDeletedSignalData)
                && $data->collectionKey === OnlineTestingRtContext::connections) {
                $this->relayConnectionRow($data);
            }

            $rest[] = $signal;
        }

        foreach ($rest as $signal) {
            Hilos::$sr?->queueSignalEnvelope($signal);
        }
    }

    /**
     * Tells the sessions library a connection row changed, as its worker does once its copy holds the change.
     *
     * The library remembers a tab from its handshake until the tab's row arrives (HIL-3030). A case has
     * one process and no worker to announce the row.
     *
     * @param RtSyncCreatedSignalData|RtSyncUpdatedSignalData|RtSyncDeletedSignalData $change Announced change
     * @throws HilosException When the library's handler fails
     */
    private function relayConnectionRow(RtSyncCreatedSignalData|RtSyncUpdatedSignalData|RtSyncDeletedSignalData $change): void
    {
        $library = $this->sessionsLibrary();
        $this->underAgent($library, static fn () => match (true) {
            $change instanceof RtSyncCreatedSignalData
                => $library->onSignalRtSyncCreated($change, SignalSource::RT, SignalConstants::RT_SYNC_CREATED),
            $change instanceof RtSyncUpdatedSignalData
                => $library->onSignalRtSyncUpdated($change, SignalSource::RT, SignalConstants::RT_SYNC_UPDATED),
            $change instanceof RtSyncDeletedSignalData
                => $library->onSignalRtSyncDeleted($change, SignalSource::RT, SignalConstants::RT_SYNC_DELETED),
        });
    }

    /**
     * Empties the signal-router queue, so a later read observes only what came after.
     *
     * The setup of a case queues frames of its own - a handshake, a sign-in - and they carry
     * the same shape the case is about to assert on. Without this, the assertion could be
     * answered by the arrangement instead of by the act.
     */
    protected function drainSignals(): void
    {
        while (Hilos::$sr?->getNextQueuedSignal() !== null) {
            // discard
        }
    }

    /**
     * Drains the queue and returns the last handshake response addressed to one connection.
     *
     * The LAST one rather than the first: a single act can re-send the greeting more than once,
     * and what a tab ends up showing is the one that arrived last.
     *
     * @param string $acceptKey Target connection accept key
     * @return ?HandshakeResponseSignalData Last handshake response for the connection, or null when none was sent
     */
    protected function lastHandshakeResponseFor(string $acceptKey): ?HandshakeResponseSignalData
    {
        $found = null;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $data = $signal->data;
            if ($data instanceof WebSocketSignalData
                && $data->targetAcceptKey === $acceptKey
                && $data->data instanceof HandshakeResponseSignalData) {
                $found = $data->data;
            }
        }

        return $found;
    }

    /**
     * Carries an edit of one person to that person's agent, and its answer back to the sessions library (HIL-1404).
     *
     * The library asks the agent to write and finishes on its answer; both hops are a worker taking
     * its turn in a node and this one call in a case, each under its own agent's id. Everything
     * else goes back on the queue in the order it was taken off.
     *
     * @throws HilosException When a frame's handler fails
     * @throws AgentUnknownSignalException When an agent does not know a frame it is handed
     * @throws InvalidArgumentException When a signal put back on the queue has no name
     */
    protected function deliverPersonAgentFrames(): void
    {
        $rest = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) instanceof SignalDTO) {
            $name = $signal->signalName->getName();
            $data = $signal->data;
            $person = $data instanceof AgentSignalData ? $data->data : null;
            if ($person instanceof UserAdminCommandSignalData) {
                $agent = $this->personAgent($person->userId);
                $this->underAgent($agent, static fn () => $agent->onSignalAgent($data, '', $name));
            } elseif ($person instanceof UserAdminCreateSignalData) {
                $library = $this->usersLibrary();
                $this->underAgent($library, static fn () => $library->onSignalAgent($data, '', $name));
            } elseif ($person instanceof UserAdminCommandDoneSignalData || $person instanceof UserAdminCreateDoneSignalData) {
                $library = $this->sessionsLibrary();
                $this->underAgent($library, static fn () => $library->onSignalAgent($data, '', $name));
            } else {
                $rest[] = $signal;
            }
        }

        foreach ($rest as $signal) {
            Hilos::$sr?->queueSignal($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data);
        }
    }

    /** @return UsersLibraryAgent Account creator, started once per case */
    protected function usersLibrary(): UsersLibraryAgent
    {
        if ($this->usersLibrary === null) {
            $this->usersLibrary = new UsersLibraryAgent();
            $this->startAgent($this->usersLibrary);
        }

        return $this->usersLibrary;
    }

    /**
     * Raises the agent of one person the way a node does on the first frame to it.
     *
     * @param int $userId Person the frame is addressed to
     * @return UserAgent The person's agent, started
     * @throws HilosException When the agent's own startup fails
     */
    protected function personAgent(int $userId): UserAgent
    {
        if (!isset($this->personAgents[$userId])) {
            $this->personAgents[$userId] = new UserAgent((string)$userId);
            $this->startAgent($this->personAgents[$userId]);
        }

        return $this->personAgents[$userId];
    }

    /**
     * Starts one agent the way a node does: its declared claims first, then the hook.
     *
     * @see OwnershipDeclaration::claimAll()
     *
     * @param AbstractAgent $agent Agent to claim for and start
     * @throws HilosException When the agent's own startup fails
     */
    protected function startAgent(AbstractAgent $agent): void
    {
        OwnershipDeclaration::claimAll($agent);

        $agent->onStart();
    }

    /**
     * Runs one dispatch under the execution context of the agent it is addressed to.
     *
     * A node takes the context from the id the message carries
     * ({@see WorkerManager::handleDaemonMessage()}), and the truth-source guard reads that id
     * to decide who may write. A case calling a handler straight leaves whatever context the
     * previous step set, so the library's own writes were being judged as the holder's - which
     * a running node never does, and which the guard of HIL-716 made visible. The previous id
     * is put back because a case is usually inside one when it calls here.
     *
     * Used on the LIBRARY dispatches only. The holder's own handlers keep running under the
     * harness id, because that is who holds this project's runtime claims in a case; moving
     * them onto the holder's id is a change to the runtime half and belongs with it.
     *
     * @template TReturn
     * @param AgentInterface $agent Agent the dispatch is addressed to
     * @param callable(): TReturn $dispatch The handler call
     * @return TReturn Whatever the handler returned
     * @throws HilosException When the handler fails
     */
    protected function underAgent(AgentInterface $agent, callable $dispatch): mixed
    {
        $previous = ExecutionContext::currentAgentId();
        ExecutionContext::setCurrentAgentId($agent->getId());
        try {
            return $dispatch();
        } finally {
            ExecutionContext::setCurrentAgentId($previous);
        }
    }

    /**
     * Ends the case's handler and unregisters test truth-source ownership.
     *
     * The case fails for what it owes at its end: a failed announcement of its commits, and a
     * transaction it left open - left on the connection, that one would refuse every later case
     * its start.
     */
    protected function tearDown(): void
    {
        $owed = Database::handlerEnd();
        TruthSourceRegistry::unregisterAgent(self::TEST_AGENT_ID);
        RtTruthSourceRegistry::unregisterAgent(self::TEST_AGENT_ID);
        parent::tearDown();

        if ($owed !== []) {
            self::fail(implode("\n", array_map(static fn (Throwable $failure): string => $failure->getMessage(), $owed)));
        }
    }
}
