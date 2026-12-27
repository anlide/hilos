<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Closure;
use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Demo\Chat\Agents\ChatAgent;
use Demo\Chat\Agents\Hilos\NotificationsLibraryAgent;
use Demo\Chat\Agents\Hilos\SessionsLibraryAgent;
use Demo\Chat\Agents\Hilos\UserAgent;
use Demo\Chat\Agents\Hilos\UsersLibraryAgent;
use Demo\Chat\Core\Router\DTO\UserRenameFeedLinkSignalData;
use Demo\Chat\Core\Router\DTO\UserRenameFeedUnlinkSignalData;
use Demo\Chat\Database\Database;
use Demo\Chat\Database\View\Item\Event;
use Hilos\Constants\TimeConstants;
use Hilos\Database\View\Item\UserRename;
use Demo\Chat\Hilos;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Hilos\Auth\Flow\AuthFlowOutcome;
use Hilos\Auth\Library\DTO\ProfileNameSetActionDTO;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Moderation\ModerationKindKey;
use Hilos\Runtime\State\Item\HilosProfileNameChange as StateHilosProfileNameChange;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Item\HilosProfileNameChange;
use Hilos\Runtime\View\Item\HilosModerationCheck;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Auth\Session\DTO\SessionRebindSignalData;
use Hilos\Auth\Session\DTO\ProfileNameStateSignalData;
use Hilos\Database\Object\Item\UserRename as ObjectUserRename;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\Migration;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\View\Item\File;
use Hilos\Database\View\Item\Session;
use Hilos\DataExport\DataExportGroup;
use Hilos\Files\FileVisibility;
use Hilos\Core\Exception\LogicException;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerCatalog;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\HilosException;
use Hilos\Runtime\State\Item\HilosSessionRotation as StateHilosSessionRotation;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\DTO\UserAddressVerifyDoneSignalData;
use Hilos\Users\DTO\UserAddressVerifySignalData;
use Hilos\Users\DTO\UserAdminCommandDoneSignalData;
use Hilos\Users\DTO\UserAdminCreateSignalData;
use Hilos\Users\DTO\UserAdminCreateDoneSignalData;
use Hilos\Users\DTO\UserAdminCommandSignalData;
use Hilos\Users\DTO\UserAdminWriteDoneSignalData;
use Hilos\Users\DTO\UserAdminWriteSignalData;
use Hilos\Users\DTO\UserBlockWriteDoneSignalData;
use Hilos\Users\DTO\UserBlockWriteSignalData;
use Hilos\Users\DTO\UserBrowserTrustRenewDoneSignalData;
use Hilos\Users\DTO\UserBrowserTrustRenewSignalData;
use Hilos\Users\DTO\UserBrowserTrustRevokeDoneSignalData;
use Hilos\Users\DTO\UserBrowserTrustRevokeSignalData;
use Hilos\Users\DTO\UserEmailChangeDoneSignalData;
use Hilos\Users\DTO\UserEmailChangeSignalData;
use Hilos\Users\DTO\UserIdentityUnlinkDoneSignalData;
use Hilos\Users\DTO\UserIdentityUnlinkSignalData;
use Hilos\Users\DTO\UserPasskeyUseDoneSignalData;
use Hilos\Users\DTO\UserPasskeyUseSignalData;
use Hilos\Users\DTO\UserIdentityAddDoneSignalData;
use Hilos\Users\DTO\UserPasswordChangeDoneSignalData;
use Hilos\Users\DTO\UserIdentityAddSignalData;
use Hilos\Users\DTO\UserPasswordChangeSignalData;
use Hilos\Users\DTO\UserPasswordRehashDoneSignalData;
use Hilos\Users\DTO\UserPasswordRehashSignalData;
use Hilos\Users\DTO\UserPasswordResetDoneSignalData;
use Hilos\Users\DTO\UserPasswordResetSignalData;
use Hilos\Users\DTO\UserRenameDoneSignalData;
use Hilos\Users\DTO\UserRenameSignalData;
use Hilos\Users\DTO\UserSecondFactorCodesIssueDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorResetRequestDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorCodesIssueSignalData;
use Hilos\Users\DTO\UserSecondFactorResetRequestSignalData;
use Hilos\Users\DTO\UserSecondFactorEnrollConfirmDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorEnrollConfirmSignalData;
use Hilos\Users\DTO\UserSecondFactorEnrollStartDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorEnrollStartSignalData;
use Hilos\Users\DTO\UserSecondFactorProveDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorProveSignalData;
use Hilos\Users\DTO\UserSecondFactorRemoveDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorRemoveSignalData;
use Hilos\Users\DTO\UserSecondFactorResetCancelDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorResetCancelSignalData;
use Hilos\Users\DTO\UserSecondFactorResetDueDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorResetDueSignalData;
use Hilos\Users\DTO\UserSecondFactorResetRemindDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorResetRemindSignalData;
use Hilos\Users\DTO\UserSecondFactorUnlockDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorUnlockSignalData;
use Hilos\Users\DTO\UserSecondFactorWaitWriteDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorWaitWriteSignalData;
use Hilos\Users\DTO\UserStepUpCreditDoneSignalData;
use Hilos\Users\DTO\UserStepUpCreditSignalData;
use Hilos\Users\DTO\UserStepUpRecordDoneSignalData;
use Hilos\Users\DTO\UserStepUpRecordSignalData;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use ReflectionProperty;
use SplQueue;
use Throwable;

/**
 * Base class for integration tests.
 *
 * Requires MySQL test container running.
 */
abstract class IntegrationTestCase extends TestCase
{
    protected const string INTEGRATION_WRITER = 'test-agent';

    /** @var bool Whether the database has been initialized for this test process */
    protected static bool $dbInitialized = false;

    /** @var ?Closure(): void Restores a project trigger catalog acquired for this test */
    private ?Closure $releaseProjectTriggers = null;

    /** @var ?UsersLibraryAgent Library the sign-in commands are dispatched on, built on first use */
    private ?UsersLibraryAgent $usersLibrary = null;

    /** @var ?SessionsLibraryAgent Library the sessions themselves live in, built on first use */
    private ?SessionsLibraryAgent $sessionsLibrary = null;

    /** @var array<int, UserAgent> Agents of the people a case's frames reached, by person */
    private array $personAgents = [];

    /** @var ?NotificationsLibraryAgent Library the notification tables live in, built on first use */
    private ?NotificationsLibraryAgent $notificationsLibrary = null;

    /** @var ?ChatAgent Socket holder used by the session-name fixture in this case */
    private ?ChatAgent $profileNameHolder = null;

    /** @return string Root password from the environment, or the chat stand's compose default */
    protected function rootPassword(): string
    {
        return ChatDatabasePair::rootPassword();
    }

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
        TruthSourceRegistry::register(ChatDbContext::users, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(ChatDbContext::events, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(ChatDbContext::eventMessages, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(ChatDbContext::eventUserRegistrations, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(HilosDbContext::userRenames, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(ChatDbContext::eventAttachments, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(ChatDbContext::bots, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        // Framework tables these cases write through their real writers - a login, a code, a
        // notification, a merge - and not through the library that owns them. The guard asks on every
        // table since HIL-716, while a test process runs the writers under this harness id
        // rather than under a library's, so the harness claims them once for everybody.
        TruthSourceRegistry::register(HilosDbContext::sessions, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(HilosDbContext::identities, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(HilosDbContext::verifications, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(HilosDbContext::registrationReservations, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(HilosDbContext::passkeyCredentials, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(HilosDbContext::webauthnRps, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(HilosDbContext::authBlocks, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(HilosDbContext::notifications, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(HilosDbContext::notificationDeliveries, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(HilosDbContext::notificationPreferences, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(HilosDbContext::legalAcceptances, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(HilosDbContext::accessLogEntries, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(HilosDbContext::stepUps, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        TruthSourceRegistry::register(HilosDbContext::userMerges, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        // The registry rows a case attaches to a message, as the files library would have published them (HIL-144).
        TruthSourceRegistry::register(HilosDbContext::files, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        RtTruthSourceRegistry::register(ChatRtContext::userStates, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        // Owned by the framework rather than the project (HIL-582), and written by any case
        // that drives a login, so the harness claims it once for everybody.
        RtTruthSourceRegistry::register(StateHilosSessionRotation::RT_COLLECTION, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        Database::handlerStart();
    }

    /** Installs the real column owners for fixtures that create bots through the ORM. */
    protected function installProjectTriggers(): void
    {
        $state = new TriggerFixtureState();
        $original = TriggerCatalog::read();
        $baseline = TriggerFixtureState::journalBaseline();
        $this->releaseProjectTriggers = static fn () => FixtureCleanup::run(
            static fn () => TriggerFixtureState::removeJournalRows($baseline),
            static fn () => $state->restoreAfter(static fn () => TriggerCatalog::replace($original)),
        );
        $path = dirname(__DIR__, 2) . '/backend/Database/Migration';
        Migration::setMigrationListPath($path);
        Migration::setMigrationName('Schema');
        JournalTriggerFiles::setPath($path . '/Triggers');
        JournalTriggerInstaller::apply();
    }

    /**
     * Resolves the session a live connection currently belongs to.
     *
     * The token a case opened its session with is no longer a stable handle: a login
     * rotates the session onto a fresh one (HIL-582), and the pre-login value then names
     * no session at all. The connection row follows the rotation, so asking it is the way
     * to reach "the session this tab is in" whether or not anything rotated.
     *
     * @param string $acceptKey Accept key of the connection to resolve through
     * @return ?Session Session the connection belongs to, or null when it has none
     * @throws HilosException When the runtime or database lookup fails
     */
    protected function sessionOf(string $acceptKey): ?Session
    {
        $sessionToken = Hilos::$rt->connections[$acceptKey]?->sessionToken;

        return $sessionToken === null ? null : Hilos::$db->sessions->findByToken($sessionToken);
    }

    /**
     * Builds the users library the sign-in commands live in, once per case.
     *
     * The commands stopped being page handlers in HIL-622: they belong to an agent of their
     * own, and a case that drives one dispatches it here rather than through the chat's main
     * page. Started on first use because the library resolves
     * the project's seams - which methods an identifier may be offered, which providers are
     * wired - in {@see UsersLibraryAgent::onStart()}, and a command asks for them.
     *
     * @return UsersLibraryAgent Library under test, started
     * @throws HilosException When the library's own startup fails
     */
    protected function usersLibrary(): UsersLibraryAgent
    {
        if ($this->usersLibrary === null) {
            $this->usersLibrary = new UsersLibraryAgent();
            $this->startAgent($this->usersLibrary);
        }

        return $this->usersLibrary;
    }

    /**
     * Builds the sessions library the session set lives in, once per case.
     *
     * The third agent of the sign-in surface since HIL-710, and the one that owns what used
     * to be a trait in the chat agent: a case drives a handshake, a bind or a sign-out here
     * and reads its consequences off the chat agent, which is told in a frame. Started on
     * first use because {@see SessionsLibraryAgent::onStart()} claims the session set and
     * arms the sweeps, and a case driving either needs both.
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
     * Opens one socket's session the way a node does: in the library, then told to the project.
     *
     * The handshake stopped being the chat agent's in HIL-710 - it is addressed to the
     * sessions library, which resolves the cookie and answers with the state frame this
     * hands on. A case calling the chat agent directly would find no connection row at all.
     *
     * @param ChatAgent $holder Agent that holds this project's connections
     * @param WebSocketHandshakeSignalDTO $data Accept key and the daemon-resolved session token
     * @throws HilosException When the handshake or the frame that follows it fails
     * @throws AgentUnknownSignalException When an agent does not know a frame it is handed
     * @throws RandomException When rotating a session token cannot draw from the CSPRNG
     * @throws InvalidArgumentException When a signal put back on the queue has no name
     * @throws InvalidFormatException When a frame's outcome cannot be read back
     */
    protected function deliverHandshake(ChatAgent $holder, WebSocketHandshakeSignalDTO $data): void
    {
        $library = $this->sessionsLibrary();
        $this->underAgent($library, static fn () => $library->onSignalHandshake($data, '', ''));
        $this->deliverLibraryFrames($holder);
    }

    /**
     * Raises one live session to a user, the way a project asks for it.
     *
     * The rebind frame is the only way in since HIL-710: binding a session is the library's
     * write, and what a project may do is name the state the session must reach. Naming a
     * user is a sign-in; {@see self::deauthenticateSession()} names nobody.
     *
     * @param ChatAgent $holder Agent that holds this project's connections
     * @param string $sessionToken Session cookie token to authenticate
     * @param int $userId Durable user id to bind the session to
     * @param ?string $initiatorAcceptKey Accept key of the connection that logged in, or null when there is none
     * @throws HilosException When the bind or the frame that follows it fails
     * @throws AgentUnknownSignalException When an agent does not know a frame it is handed
     * @throws RandomException When rotating a session token cannot draw from the CSPRNG
     * @throws InvalidArgumentException When a signal put back on the queue has no name
     * @throws InvalidFormatException When a frame's outcome cannot be read back
     */
    protected function authenticateSession(
        ChatAgent $holder,
        string $sessionToken,
        int $userId,
        ?string $initiatorAcceptKey,
    ): void {
        $this->rebindSession($holder, new SessionRebindSignalData(
            sessionToken: $sessionToken,
            userId: $userId,
            initiatorAcceptKey: $initiatorAcceptKey,
        ));
    }

    /**
     * Reverts one live session to anonymous - the inverse of {@see self::authenticateSession()}.
     *
     * @param ChatAgent $holder Agent that holds this project's connections
     * @param string $sessionToken Session cookie token to revert to anonymous
     * @throws HilosException When the unbind or the frame that follows it fails
     * @throws AgentUnknownSignalException When an agent does not know a frame it is handed
     * @throws RandomException When rotating a session token cannot draw from the CSPRNG
     * @throws InvalidArgumentException When a signal put back on the queue has no name
     * @throws InvalidFormatException When a frame's outcome cannot be read back
     */
    protected function deauthenticateSession(ChatAgent $holder, string $sessionToken): void
    {
        $this->rebindSession($holder, new SessionRebindSignalData(sessionToken: $sessionToken, userId: null));
    }

    /**
     * Hands one rebind frame to the library and delivers what it answers with.
     *
     * @param ChatAgent $holder Agent that holds this project's connections
     * @param SessionRebindSignalData $frame Session and the state it must reach
     * @throws HilosException When the rebind or the frame that follows it fails
     * @throws AgentUnknownSignalException When an agent does not know a frame it is handed
     * @throws RandomException When rotating a session token cannot draw from the CSPRNG
     * @throws InvalidArgumentException When a signal put back on the queue has no name
     * @throws InvalidFormatException When a frame's outcome cannot be read back
     */
    protected function rebindSession(ChatAgent $holder, SessionRebindSignalData $frame): void
    {
        $library = $this->sessionsLibrary();
        $this->underAgent($library, static fn () => $library->onSignalAgent(
            new AgentSignalData($frame),
            '',
            HilosSignalConstants::HILOS_SESSION_REBIND,
        ));
        $this->deliverLibraryFrames($holder);
    }

    /**
     * Runs every frame the sign-in surface queued through the agent it is addressed to.
     *
     * Three agents share one sign-in in a running node and two hops between them: a command
     * that ends in a signed-in person hands the ending to the sessions library (HIL-622),
     * and the library hands what the session became to the agent holding the sockets
     * (HIL-710). In a node those hops are three workers taking their turn; in a case they
     * are this call, and a case that omits it will find neither the session raised, nor the
     * connection re-pointed, nor the action answered.
     *
     * Everything that is not one of those frames goes back on the queue in the order it was
     * taken off, so a case can still read the converge signals and browser pushes the run
     * produced. Frames an agent queues while handling one are picked up by the same loop,
     * which is what carries a login across both hops in a single call.
     *
     * The library is told of every connection row the run changed ({@see self::relayConnectionRow()}),
     * and the announcement goes back on the queue with the rest.
     *
     * What comes back is where the surface is sent next - the outcome the state frame
     * carried and the project answered the action with. A command that answered for itself
     * returns it from the dispatch instead and this is null; a case that can be reached
     * either way takes whichever of the two it got.
     *
     * @param ChatAgent $holder Agent that holds this project's connections
     * @return ?AuthFlowOutcome Outcome the last frame handed over, or null when none carried one
     * @throws HilosException When a frame's handler fails
     * @throws AgentUnknownSignalException When an agent does not know a frame it is handed
     * @throws RandomException When rotating a session token cannot draw from the CSPRNG
     * @throws InvalidArgumentException When a signal put back on the queue has no name
     * @throws InvalidFormatException When a frame's outcome cannot be read back
     */
    protected function deliverLibraryFrames(ChatAgent $holder): ?AuthFlowOutcome
    {
        $rest = [];
        $outcome = null;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) instanceof SignalDTO) {
            $name = $signal->signalName->getName();
            $data = $signal->data;
            if (!$data instanceof AgentSignalData) {
                if (($data instanceof RtSyncCreatedSignalData || $data instanceof RtSyncUpdatedSignalData
                        || $data instanceof RtSyncDeletedSignalData)
                    && $data->collectionKey === ChatRtContext::connections) {
                    $this->relayConnectionRow($data);
                }
                $rest[] = $signal;

                continue;
            }

            $isStateFrame = $data->data instanceof SessionStateSignalData;
            if (!$isStateFrame && !array_key_exists($name, SessionsLibraryAgent::AGENT_SIGNALS)) {
                $rest[] = $signal;

                continue;
            }

            // Read off the wire form rather than the frame class: a frame that ends a
            // tracked action carries the answer under the same key whichever of the two
            // hops it belongs to, and this is the shape the other process sees. The ones
            // that end nothing - a moved wait, say - carry no such key and hand nothing
            // over. Taking the last non-null is what makes a dispatch driven straight at a
            // library, without a request id behind it, still say where the surface goes.
            $handedOver = $data->data->toArray()['outcome'] ?? null;
            $outcome = is_array($handedOver) ? AuthFlowOutcome::fromArray($handedOver) : $outcome;

            if ($isStateFrame) {
                $holder->onSignalAgent($data, '', $name);
            } else {
                $library = $this->sessionsLibrary();
                $this->underAgent($library, static fn () => $library->onSignalAgent($data, '', $name));
            }
        }

        $this->restoreQueuedSignals($rest);

        return $outcome;
    }

    /**
     * Tells the sessions library a runtime row changed, as its worker does once its copy holds the change.
     *
     * The library remembers a tab from its handshake until the tab's row arrives (HIL-3030). A case has
     * one process and no worker to announce the row, so without this the library would go on naming
     * tabs whose rows have long come and gone. A case that built no library has nobody to tell.
     *
     * @param RtSyncCreatedSignalData|RtSyncUpdatedSignalData|RtSyncDeletedSignalData $change Announced change
     * @throws HilosException When the library's handler fails
     */
    protected function relayConnectionRow(RtSyncCreatedSignalData|RtSyncUpdatedSignalData|RtSyncDeletedSignalData $change): void
    {
        $library = $this->sessionsLibrary;
        if ($library === null) {
            return;
        }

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
     * Completes the guest handshakes for sockets without an export membership in this fixture.
     *
     * @param string ...$acceptKeys Addresses whose group outcomes the fixture is delivering
     */
    protected function confirmGuestSessionHandshakes(string ...$acceptKeys): void
    {
        $rest = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal instanceof GroupOperationDispatch && $signal->socketReplies !== null
                && $signal->operation->kind === ConnectionsOrderKind::LeaveGroupFamily
                && $signal->operation->family === DataExportGroup::NAME && in_array($signal->acceptKey, $acceptKeys, true)) {
                $signal->complete?->__invoke(ConnectionOrderResult::Absent, null);
            } else {
                $rest[] = $signal;
            }
        }
        $this->restoreQueuedSignals($rest);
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
     * Builds the notifications library the notification tables live in, once per case.
     *
     * An emit stopped being a write in the calling worker in HIL-771: it is a frame addressed
     * to this agent, which persists the row and fans it. So a case that produces a notification
     * - a mention, a moderation refusal, a rename - reads nothing back until the frame has been
     * run through here.
     *
     * @return NotificationsLibraryAgent Library under test, started
     * @throws HilosException When the library's own startup fails
     */
    protected function notificationsLibrary(): NotificationsLibraryAgent
    {
        if ($this->notificationsLibrary === null) {
            $this->notificationsLibrary = new NotificationsLibraryAgent();
            $this->startAgent($this->notificationsLibrary);
        }

        return $this->notificationsLibrary;
    }

    /**
     * Runs every notification the case raised through the library that writes it.
     *
     * The sibling of {@see self::deliverLibraryFrames()} for the other hop: in a node the emit
     * frame is a worker taking its turn, in a case it is this call. Everything that is not an
     * emit goes back on the queue in the order it was taken off, so a case can still read the
     * browser pushes the run produced.
     *
     * The loop re-reads the queue rather than walking a snapshot of it, because writing one
     * notification queues the live frame to its recipient - and that frame belongs to the
     * pushes this hands back.
     *
     * @return int Notifications the library persisted
     * @throws HilosException When the emit fails
     * @throws AgentUnknownSignalException When the library does not know a frame it is handed
     * @throws InvalidArgumentException When a signal put back on the queue has no name
     */
    protected function deliverNotificationFrames(): int
    {
        $rest = [];
        $written = 0;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) instanceof SignalDTO) {
            $name = $signal->signalName->getName();
            if (
                !$signal->data instanceof AgentSignalData
                || $name !== HilosSignalConstants::HILOS_NOTIFICATION_EMIT
            ) {
                $rest[] = $signal;

                continue;
            }

            $this->notificationsLibrary()->onSignalAgent($signal->data, '', $name);
            $written++;
        }

        $this->restoreQueuedSignals($rest);

        return $written;
    }

    /**
     * Carries every edit of one person to that person's agent, and its answer back to the library
     * that asked (HIL-1404) - the edits of their ways in and passkeys (HIL-1405), of their second
     * factor (HIL-1406), and their step-up confirmations and browser trust (HIL-1407) included.
     *
     * A library judges an edit and asks the person's agent to write it; the agent answers and the
     * library finishes - tells the tabs, ends the sessions, writes the feed line, answers whoever
     * waits. Each hop is a worker taking its turn in a node and this one call in a case, under the
     * id of the agent it is addressed to. The loop re-reads the queue, so a chain is carried in one
     * pass; everything else goes back in the order it was taken off.
     *
     * Session-name admission, source callbacks and completion are carried as well when that
     * fixture is active. They do not count as person frames: checking must still return zero.
     *
     * @return int Person ask/reply frames carried
     * @throws HilosException When a frame's handler fails
     * @throws AgentUnknownSignalException When an agent does not know a frame it is handed
     * @throws InvalidArgumentException When a signal put back on the queue has no name
     */
    protected function deliverPersonAgentFrames(): int
    {
        $rest = [];
        $carried = 0;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) instanceof SignalDTO) {
            $name = $signal->signalName->getName();
            $data = $signal->data;
            $frame = $data instanceof AgentSignalData ? $data->data : null;
            if ($this->profileNameHolder !== null) {
                if ($data instanceof AgentSignalData && in_array($name, [
                    HilosSignalConstants::HILOS_PROFILE_NAME_BEGIN,
                    HilosSignalConstants::HILOS_PROFILE_NAME_ADVANCE,
                    HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE,
                ], true)) {
                    $library = $this->sessionsLibrary();
                    $this->underAgent($library, static fn () => $library->onSignalAgent($data, '', $name));

                    continue;
                }
                if ($data instanceof AgentSignalData && $name === HilosSignalConstants::HILOS_PROFILE_NAME_CONTINUE) {
                    $library = $this->usersLibrary();
                    $this->underAgent($library, static fn () => $library->onSignalAgent($data, '', $name));

                    continue;
                }
                if ($frame instanceof SessionStateSignalData) {
                    $this->profileNameHolder->onSignalAgent($data, '', $name);

                    continue;
                }
                if (($data instanceof DbSyncUpdatedSignalData || $data instanceof DbSyncDeletedSignalData)
                    && $data->collectionKey === HilosDbContext::sessions) {
                    $library = $this->sessionsLibrary();
                    $this->underAgent($library, static fn () => $data instanceof DbSyncUpdatedSignalData
                        ? $library->onSignalDbSyncUpdated($data, SignalSource::DB, SignalConstants::DB_SYNC_UPDATED)
                        : $library->onSignalDbSyncDeleted($data, SignalSource::DB, SignalConstants::DB_SYNC_DELETED));

                    continue;
                }
                // Like WorkerManager::dispatchSyncToLocalAgents(), deliver the local source
                // fact without applying its own echo. The protocol runs from these callbacks.
                if (($data instanceof RtSyncCreatedSignalData || $data instanceof RtSyncUpdatedSignalData)
                    && $data->collectionKey === StateHilosProfileNameChange::RT_COLLECTION) {
                    $library = $this->usersLibrary();
                    $this->underAgent($library, static fn () => $data instanceof RtSyncCreatedSignalData
                        ? $library->onSignalRtSyncCreated($data, SignalSource::RT, SignalConstants::RT_SYNC_CREATED)
                        : $library->onSignalRtSyncUpdated($data, SignalSource::RT, SignalConstants::RT_SYNC_UPDATED));

                    continue;
                }
            }
            if (
                $frame instanceof UserRenameSignalData
                || $frame instanceof UserRenameFeedLinkSignalData
                || $frame instanceof UserRenameFeedUnlinkSignalData
                || $frame instanceof UserAdminWriteSignalData
                || $frame instanceof UserAdminCommandSignalData
                || $frame instanceof UserBlockWriteSignalData
                || $frame instanceof UserPasswordRehashSignalData
                || $frame instanceof UserAddressVerifySignalData
                || $frame instanceof UserPasskeyUseSignalData
                || $frame instanceof UserPasswordResetSignalData
                || $frame instanceof UserIdentityAddSignalData
                || $frame instanceof UserPasswordChangeSignalData
                || $frame instanceof UserEmailChangeSignalData
                || $frame instanceof UserIdentityUnlinkSignalData
                || $frame instanceof UserSecondFactorProveSignalData
                || $frame instanceof UserSecondFactorEnrollConfirmSignalData
                || $frame instanceof UserSecondFactorRemoveSignalData
                || $frame instanceof UserSecondFactorResetCancelSignalData
                || $frame instanceof UserSecondFactorWaitWriteSignalData
                || $frame instanceof UserSecondFactorEnrollStartSignalData
                || $frame instanceof UserSecondFactorCodesIssueSignalData
                || $frame instanceof UserSecondFactorResetRequestSignalData
                || $frame instanceof UserSecondFactorResetDueSignalData
                || $frame instanceof UserSecondFactorResetRemindSignalData
                || $frame instanceof UserSecondFactorUnlockSignalData
                || $frame instanceof UserStepUpRecordSignalData
                || $frame instanceof UserStepUpCreditSignalData
                || $frame instanceof UserBrowserTrustRevokeSignalData
                || $frame instanceof UserBrowserTrustRenewSignalData
            ) {
                $agent = $this->personAgent($frame->userId);
                $this->underAgent($agent, static fn () => $agent->onSignalAgent($data, '', $name));
            } elseif (
                $frame instanceof UserAdminCreateSignalData
                || $frame instanceof UserRenameDoneSignalData
                || $frame instanceof UserPasswordRehashDoneSignalData
                || $frame instanceof UserAddressVerifyDoneSignalData
                || $frame instanceof UserPasskeyUseDoneSignalData
                || $frame instanceof UserPasswordResetDoneSignalData
                || $frame instanceof UserIdentityAddDoneSignalData
                || $frame instanceof UserPasswordChangeDoneSignalData
                || $frame instanceof UserEmailChangeDoneSignalData
                || $frame instanceof UserIdentityUnlinkDoneSignalData
                || $frame instanceof UserSecondFactorProveDoneSignalData
                || $frame instanceof UserSecondFactorEnrollConfirmDoneSignalData
                || $frame instanceof UserSecondFactorRemoveDoneSignalData
                || $frame instanceof UserSecondFactorResetCancelDoneSignalData
                || $frame instanceof UserSecondFactorWaitWriteDoneSignalData
                || $frame instanceof UserSecondFactorEnrollStartDoneSignalData
                || $frame instanceof UserSecondFactorCodesIssueDoneSignalData
                || $frame instanceof UserSecondFactorResetRequestDoneSignalData
                || $frame instanceof UserSecondFactorResetDueDoneSignalData
                || $frame instanceof UserSecondFactorResetRemindDoneSignalData
                || $frame instanceof UserSecondFactorUnlockDoneSignalData
                || $frame instanceof UserStepUpRecordDoneSignalData
            ) {
                $library = $this->usersLibrary();
                $this->underAgent($library, static fn () => $library->onSignalAgent($data, '', $name));
            } elseif (
                $frame instanceof UserAdminCreateDoneSignalData
                || $frame instanceof UserAdminWriteDoneSignalData
                || $frame instanceof UserAdminCommandDoneSignalData
                || $frame instanceof UserBlockWriteDoneSignalData
                || $frame instanceof UserStepUpCreditDoneSignalData
                || $frame instanceof UserBrowserTrustRevokeDoneSignalData
                || $frame instanceof UserBrowserTrustRenewDoneSignalData
            ) {
                $library = $this->sessionsLibrary();
                $this->underAgent($library, static fn () => $library->onSignalAgent($data, '', $name));
            } else {
                $rest[] = $signal;

                continue;
            }
            $carried++;
        }

        $this->restoreQueuedSignals($rest);

        return $carried;
    }

    /**
     * Submits an own-name action from a real authenticated browser with CHANGE_NAME proof.
     *
     * @param int $userId Person submitting their own name
     * @param string $acceptKey Origin connection
     * @param string $name Requested name, including an equal-name no-op
     * @return HilosProfileNameChange Attempt admitted by the sessions holder
     */
    protected function submitProfileNameChange(int $userId, string $acceptKey, string $name): HilosProfileNameChange
    {
        $this->profileNameHolder ??= new ChatAgent();
        Hilos::initBrowser();
        $token = RandomHelper::hex(16);
        $this->deliverHandshake($this->profileNameHolder, new WebSocketHandshakeSignalDTO(
            headers: [], acceptKey: $acceptKey, cookies: [], clientIp: '127.0.0.1',
            queryParams: RequestQueryParams::empty(), sessionToken: $token,
        ));
        $this->authenticateSession($this->profileNameHolder, $token, $userId, null);
        $session = $this->sessionOf($acceptKey);
        self::assertNotNull($session);
        $hash = ProtectedModeRuntime::hashSessionToken($session->token);
        Hilos::$db->stepUps->actions->confirm(
            $hash, $userId, StepUpOperationKey::CHANGE_NAME, TimeHelper::nowMs() + 3600 * TimeConstants::MS_PER_SECOND,
        );
        $this->drainSignals();
        $oldName = Hilos::$db->users[$userId]->name;
        $events = count(Hilos::$db->events);
        $renames = count(Hilos::$db->userRenames->whereColumnIs(ObjectUserRename::userId, $userId));
        $library = $this->usersLibrary();
        $previousAcceptKey = ExecutionContext::currentAcceptKey();
        ExecutionContext::setCurrentAcceptKey($acceptKey);
        try {
            $this->underAgent($library, static fn () => $library->onAgentAction(
                $acceptKey, HilosSignalConstants::PROFILE_NAME_SET, new ProfileNameSetActionDTO($name),
            ));
            self::assertSame(0, $this->deliverPersonAgentFrames(), 'Admission sends no person-owner ask');
        } finally {
            ExecutionContext::setCurrentAcceptKey($previousAcceptKey);
        }
        self::assertSame($oldName, Hilos::$db->users[$userId]->name);
        self::assertCount($events, Hilos::$db->events);
        self::assertCount($renames, Hilos::$db->userRenames->whereColumnIs(ObjectUserRename::userId, $userId));
        $change = Hilos::$rt->hilosProfileNameChanges[$hash];
        self::assertNotNull($change);
        self::assertSame($userId, $change->userId);
        self::assertSame($acceptKey, $change->originAcceptKey);
        self::assertSame($name, $change->name);

        return $change;
    }

    /**
     * Reaches the checking boundary through admission and its committed RT source callback.
     *
     * @param int $userId Person submitting their own name
     * @param string $acceptKey Origin connection
     * @param string $name Requested different name
     * @return HilosModerationCheck Actual queue row correlated with the holder's accepted attempt
     */
    protected function beginProfileNameCheck(int $userId, string $acceptKey, string $name): HilosModerationCheck
    {
        $change = $this->submitProfileNameChange($userId, $acceptKey, $name);
        self::assertSame(StateHilosProfileNameChange::PHASE_CHECKING, $change->phase);
        $check = Hilos::$rt->hilosModerationChecks->find($acceptKey, ModerationKindKey::PROFILE_NAME);
        self::assertNotNull($check);
        self::assertSame($name, $check->text);
        self::assertSame($userId, $check->userId);
        self::assertSame(HilosAgentType::HILOS_USERS_LIBRARY, $check->verdictTo);
        self::assertSame($change->sessionTokenHash, $check->sessionTokenHash);
        self::assertSame($change->requestId, $check->requestId);
        self::assertNotNull($check->deadlineAt);
        self::assertSame($change->deadlineAt, $check->deadlineAt);
        $this->assertProfileNamePhase($acceptKey, StateHilosProfileNameChange::PHASE_CHECKING);

        return $check;
    }

    /**
     * @param string $acceptKey Connection whose current session owns the attempt
     * @param string $phase Expected accepted phase, also delivered to the browser session
     */
    protected function assertProfileNamePhase(string $acceptKey, string $phase): void
    {
        $session = $this->sessionOf($acceptKey);
        self::assertNotNull($session);
        $change = Hilos::$rt->hilosProfileNameChanges[ProtectedModeRuntime::hashSessionToken($session->token)];
        self::assertNotNull($change);
        self::assertSame($phase, $change->phase);
        $signals = [];
        $lastState = null;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $signals[] = $signal;
            if ($signal->signalName->getName() === HilosSignalConstants::HILOS_PROFILE_NAME_STATE
                && $signal->data instanceof WebSocketSignalData
                && $signal->data->targetSessionTokenHash === $change->sessionTokenHash) {
                $lastState = $signal->data->data;
            }
        }
        $this->restoreQueuedSignals($signals);
        self::assertInstanceOf(ProfileNameStateSignalData::class, $lastState);
        self::assertSame($change->userId, $lastState->userId);
        self::assertSame([
            ProfileNameStateSignalData::REQUEST_ID => $change->requestId,
            ProfileNameStateSignalData::NAME => $change->name,
            ProfileNameStateSignalData::PHASE => $phase,
            ProfileNameStateSignalData::REFUSAL => $change->refusal,
        ], $lastState->change);
    }

    /**
     * Completes the feed link explicitly for fixtures that do not dispatch the rename protocol.
     *
     * @param UserRename $row Persisted journal row
     * @return Event Feed line linked to the row
     */
    protected function feedLineFor(UserRename $row): Event
    {
        $event = Hilos::$db->events->actions->addUserRenamed($row);
        Hilos::$db->userRenames[(int)$row->id]->actions->linkEvent((int)$event->id);

        return $event;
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
     * Runs one dispatch under the execution context of the agent it is addressed to.
     *
     * A node takes the context from the id the message carries
     * ({@see WorkerManager::handleDaemonMessage()}), and the truth-source guard reads that id
     * to decide who may write. A case calling a handler straight leaves whatever context the
     * previous step set, so the library's own writes were being judged as the holder's - which
     * a running node never does, and which the guard of HIL-716 made visible. The previous id
     * is put back because a case is usually inside one when it calls here.
     *
     * Used on the library dispatches and on the actions of admin pages, which reach the guard by
     * the same road: a page action arrives as a message addressed to the agent that serves the
     * page, and that agent's id is what the guard reads. A case calling such an action without
     * this wrapper is judged as nobody, which is the permissive branch of the guard - it is how
     * the apply of a logging mode passed five integration cases while failing in every browser
     * (HIL-888). What is NOT wrapped is the holder's own handlers: they keep running under the
     * harness id, because that is who holds this project's runtime claims in a case, and moving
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
     * Keeps a registry file in its storage, optionally already bound by its consumer.
     *
     * @param int $ownerUserId Person who sent it
     * @param string $filename Name the person gave it
     * @param string $content Its bytes
     * @param bool $bound Whether the consumer has already bound the file
     * @return File The registry row
     * @throws HilosException When the file or the row cannot be written
     */
    protected function keepRegistryFile(int $ownerUserId, string $filename, string $content, bool $bound = true): File
    {
        $storedName = RandomHelper::hex(16) . '.txt';
        (Hilos::$fs ?? throw new LogicException('The FS context is not configured'))->files->create($storedName)->append($content);
        $file = Hilos::$db->files->actions->create(
            $storedName,
            $filename,
            'text/plain',
            strlen($content),
            hash('sha256', $content),
            $ownerUserId,
            FileVisibility::AUTHENTICATED,
        );
        if ($bound) {
            $file->actions->markBound();
        }

        return $file;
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
        FixtureCleanup::run(
            $this->releaseProfileNameFixtures(...),
            function (): void {
                $stops = [];
                foreach ([$this->usersLibrary, $this->sessionsLibrary, $this->notificationsLibrary, ...$this->personAgents] as $agent) {
                    if ($agent !== null) {
                        $stops[] = fn () => $this->stopFixtureAgent($agent);
                    }
                }
                FixtureCleanup::run(...$stops);
            },
            static function (): void {
                $owed = Database::handlerEnd();
                if ($owed !== []) {
                    self::fail(implode("\n", array_map(static fn (Throwable $failure): string => $failure->getMessage(), $owed)));
                }
            },
            static fn () => TruthSourceRegistry::unregisterAgent(self::INTEGRATION_WRITER),
            static fn () => RtTruthSourceRegistry::unregisterAgent(self::INTEGRATION_WRITER),
            fn () => $this->releaseProjectTriggers?->__invoke(),
            fn () => parent::tearDown(),
        );
    }

    /** Removes the runtime rows while their fixture contexts and libraries remain active. */
    private function releaseProfileNameFixtures(): void
    {
        if ($this->profileNameHolder !== null) {
            $sessions = $this->sessionsLibrary();
            $this->underAgent($sessions, static function (): void {
                foreach (Hilos::$rt->hilosProfileNameChanges as $change) {
                    $change->actions->drop();
                }
            });
            $users = $this->usersLibrary();
            $this->underAgent($users, static function (): void {
                foreach (Hilos::$rt->hilosModerationChecks as $check) {
                    if ($check->kind === ModerationKindKey::PROFILE_NAME) {
                        $check->actions->forget();
                    }
                }
            });
        }
    }

    /** @param AbstractAgent $agent Fixture agent whose start may have acquired claims before failing */
    protected function stopFixtureAgent(AbstractAgent $agent): void
    {
        FixtureCleanup::run(
            fn () => $this->underAgent($agent, $agent->onStop(...)),
            static fn () => self::releaseFixtureClaims($agent->getId()),
        );
    }

    /** @param string $id Owner id used by the fixture when it acquired its claims */
    protected static function releaseFixtureClaims(string $id): void
    {
        FixtureCleanup::run(
            static fn () => TruthSourceRegistry::unregisterAgent($id),
            static fn () => RtTruthSourceRegistry::unregisterAgent($id),
            static fn () => SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($id)),
        );
    }

    /**
     * Restores untouched envelopes in order, including analytics metadata and receipt stamps.
     *
     * @param list<SignalDTO> $signals Frames this carrier did not consume
     */
    private function restoreQueuedSignals(array $signals): void
    {
        if ($signals === []) {
            return;
        }
        // The public queueSignal API constructs a new envelope from the current context;
        // this test harness must put back the original envelope with its original metadata.
        $queue = new ReflectionProperty(SignalRouter::class, 'queuedSignals')->getValue(Hilos::$sr);
        self::assertInstanceOf(SplQueue::class, $queue);
        foreach ($signals as $signal) {
            $queue->enqueue($signal);
        }
    }
}
