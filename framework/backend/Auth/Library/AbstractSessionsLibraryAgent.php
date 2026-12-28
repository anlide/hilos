<?php

declare(strict_types=1);

namespace Hilos\Auth\Library;

use JsonException;
use Hilos\Auth\AccountOperation\AccountMergeAccess;
use Hilos\Auth\AccountOperation\AccountErasureCoordinator;
use Hilos\Auth\AccountOperation\AccountErasureOpening;
use Hilos\Auth\AccountOperation\AccountErasureParticipantCatalog;
use Hilos\Auth\AccountOperation\AccountErasureSessionsResult;
use Hilos\Auth\AccountOperation\AccountMergeCancellationState;
use Hilos\Auth\AccountOperation\AccountMergeChoice;
use Hilos\Auth\AccountOperation\AccountMergeCommandReply;
use Hilos\Auth\AccountOperation\AccountMergeCoordinator;
use Hilos\Auth\AccountOperation\AccountMergeDuty;
use Hilos\Auth\AccountOperation\AccountMergeEnd;
use Hilos\Auth\AccountOperation\AccountMergeGiveResult;
use Hilos\Auth\AccountOperation\AccountMergeOpening;
use Hilos\Auth\AccountOperation\AccountMergeProjectStep;
use Hilos\Auth\AccountOperation\AccountMergeReceiveResult;
use Hilos\Auth\AccountOperation\AccountMergeRefusal;
use Hilos\Auth\AccountOperation\AccountMergeSessionsResult;
use Hilos\Auth\AccountOperation\AccountMergeStage;
use Hilos\Auth\AccountOperation\AccountOperationAssignmentPayload;
use Hilos\Auth\AccountOperation\AccountOperationOwnerAddress;
use Hilos\Auth\AccountOperation\AccountOperationStepRefusal;
use Hilos\Auth\AccountOperation\AccountOperationAnswerKind;
use Hilos\Auth\AccountOperation\AccountOperationAsks;
use Hilos\Auth\AccountOperation\AccountOperationExpectation;
use Hilos\Auth\AccountOperation\AccountOperationKind;
use Hilos\Auth\AccountOperation\AccountOperationOutcome;
use Hilos\Auth\AccountOperation\AccountOperationParticipantStep;
use Hilos\Auth\AccountOperation\AccountOperationResultPayload;
use Hilos\Auth\AccountOperation\DTO\AccountOperationAnswerSignalData;
use Hilos\Auth\AccountOperation\DTO\AccountOperationAskSignalData;
use Hilos\Auth\AccountOperation\Exception\AccountMergedSignInException;
use Hilos\Auth\AccountOperation\Exception\AccountOperationStepRefusedException;
use Hilos\Auth\Library\DTO\AuthRegistrationHoldExpiredSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationHoldMovedSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationHoldReleaseSignalData;
use Hilos\DataExport\DTO\DataExportStateSignalData;
use Hilos\DataExport\DataExportStateProjector;
use Hilos\Auth\StepUp\StepUpSettings;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Auth\StepUp\StepUpMethodResolver;
use Hilos\Auth\StepUp\StepUpConfirmations;
use Hilos\Auth\AccessLog\AccessLogEvent;
use Hilos\Auth\AccessLog\AccessLogPolicy;
use Hilos\Auth\AccountDeletion\AccountDeletionCommandConstants;
use Hilos\Auth\AccountDeletion\ForcePurgeReply;
use Hilos\Auth\Impersonation\ImpersonationMessages;
use Hilos\Auth\Impersonation\ImpersonationSettings;
use Hilos\Auth\Code\DTO\CodeSendProgressSignalData;
use Hilos\Auth\Code\DTO\CodeSendStepSignalData;
use Hilos\Auth\Detection\IdentifierDetection;
use Hilos\Auth\Detection\IdentifierDetector;
use Hilos\Auth\Flow\AuthFlowIntent;
use Hilos\Auth\Flow\AuthFlowOutcome;
use Hilos\Auth\Flow\AuthFlowStep;
use Hilos\Auth\Flow\DTO\AuthConvergeSignalData;
use Hilos\Auth\Library\Command\AuthMessages;
use Hilos\Auth\Library\Command\PhoneCodeCommands;
use Hilos\Auth\Library\Command\RecoveryCommands;
use Hilos\Auth\TestUserCommandConstants;
use Hilos\Auth\Library\DTO\AuthImpersonationOffApplySignalData;
use Hilos\Auth\Library\DTO\AuthOtherSessionsEndSignalData;
use Hilos\Auth\Library\DTO\AuthPasswordChangedSignalData;
use Hilos\Auth\Library\DTO\AuthRecoveryGrantedSignalData;
use Hilos\Auth\Library\DTO\AuthRecoveryWaitMovedSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationCanceledSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationLandedSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationProvenSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationWaitHeldSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationWaitMovedSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorCancelSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorDisableApplySignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorMissedSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorOffSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorTrustDaysApplySignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorSetupProvenSignalData;
use Hilos\Auth\Library\DTO\AuthSessionGrantSignalData;
use Hilos\Auth\Library\DTO\ProfileFlowStepSignalData;
use Hilos\Auth\Library\DTO\ProfileNameBeginSignalData;
use Hilos\Auth\Library\DTO\ProfileNameAdvanceSignalData;
use Hilos\Auth\Library\DTO\ProfileNameContinueSignalData;
use Hilos\Auth\StepUp\StepUpGate;
use Hilos\Auth\Session\DTO\ProfileNameStateSignalData;
use Hilos\Moderation\ModerationSettingsCatalog;
use Hilos\Moderation\ModerationReason;
use Hilos\Moderation\ModerationKindKey;
use Hilos\Moderation\DTO\ModerationCheckSignalData;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Action\ActionFailureReason;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Database\Entity\Item\Session as EntitySession;
use Hilos\Auth\StepUp\StepUpMessages;
use Hilos\Users\ProfileNameRefusal;
use Hilos\Runtime\State\Item\HilosProfileNameChange as StateHilosProfileNameChange;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\View\Item\HilosProfileNameChange;
use Hilos\Users\DTO\UserSessionsRestateSignalData;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Users\DTO\UserAdminCreateSignalData;
use Hilos\Users\DTO\UserAdminCreateDoneSignalData;
use Hilos\Users\DTO\UserAdminCommandDoneSignalData;
use Hilos\Users\DTO\UserAdminCommandSignalData;
use Hilos\Users\DTO\UserAdminWriteDoneSignalData;
use Hilos\Users\DTO\UserAdminWriteSignalData;
use Hilos\Users\DTO\UserBlockWriteDoneSignalData;
use Hilos\Users\DTO\UserBlockWriteSignalData;
use Hilos\Users\DTO\UserBrowserTrustRenewDoneSignalData;
use Hilos\Users\DTO\UserBrowserTrustRenewSignalData;
use Hilos\Users\DTO\UserBrowserTrustRevokeDoneSignalData;
use Hilos\Users\DTO\UserBrowserTrustRevokeSignalData;
use Hilos\Users\DTO\UserSecondFactorTrustRestrictDoneSignalData;
use Hilos\Users\DTO\UserLastBrowserTimeZoneWriteSignalData;
use Hilos\Users\DTO\UserStepUpCreditDoneSignalData;
use Hilos\Users\DTO\UserStepUpCreditSignalData;
use Hilos\Auth\OAuth\Agent\AbstractOAuthAgent;
use Hilos\Auth\OAuth\DTO\OAuthResultSignalData;
use Hilos\Auth\OAuth\DTO\OAuthTripEndedSignalData;
use Hilos\Auth\OAuth\DTO\OAuthTripOpenedSignalData;
use Hilos\Auth\Recovery\PasswordRecoveryService;
use Hilos\Auth\Registration\RegistrationReservationService;
use Hilos\Auth\SecondFactor\DTO\SecondFactorStepData;
use Hilos\Auth\SecondFactor\SecondFactorGate;
use Hilos\Auth\SecondFactor\SecondFactorPendingMode;
use Hilos\Auth\SecondFactor\SecondFactorPolicy;
use Hilos\Auth\SecurityNotice\SecurityNotifier;
use Hilos\Auth\Session\AbstractSessionConnectionsAgent;
use Hilos\Auth\Session\BrowserTimeZone;
use Hilos\Auth\Session\DTO\AccountBlockChangedSignalData;
use Hilos\Auth\Session\DTO\BrowserEraseActionDTO;
use Hilos\Auth\Session\DTO\DeferredSessionCarryoverHandoverSignalData;
use Hilos\Auth\Session\DTO\DismissAccountBlockedActionDTO;
use Hilos\Auth\Session\DTO\DismissSessionAckActionDTO;
use Hilos\Auth\Session\DTO\DismissSessionToastActionDTO;
use Hilos\Auth\Session\DTO\GuestLanguageChoiceActionDTO;
use Hilos\Auth\Session\DTO\ImpersonateRequestSignalData;
use Hilos\Auth\Session\DTO\ImpersonateStopActionDTO;
use Hilos\Auth\Session\DTO\LogoutActionDTO;
use Hilos\Auth\Session\DTO\OAuthResumeActionDTO;
use Hilos\Auth\Session\DTO\OAuthResumeReplyDTO;
use Hilos\Auth\Session\DTO\ProfileFlowCancelActionDTO;
use Hilos\Auth\Session\DTO\ProfileFlowsSignalData;
use Hilos\Auth\Session\DTO\RaiseSessionToastSignalData;
use Hilos\Auth\Session\DTO\SessionEndActionDTO;
use Hilos\Auth\Session\DTO\SessionRebindSignalData;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Session\DTO\SessionToastExpiredActionDTO;
use Hilos\Auth\Session\DTO\SessionToastReadingActionDTO;
use Hilos\Auth\Session\DTO\SessionToastsSignalData;
use Hilos\Auth\Session\DTO\SessionsEndOthersActionDTO;
use Hilos\Auth\Session\DTO\SessionsSweptSignalData;
use Hilos\Auth\Session\DTO\TabSessionsRestateSignalData;
use Hilos\Auth\Session\DTO\UserSessionsEndRequestSignalData;
use Hilos\Auth\Session\DeferredSessionCarryoverQueue;
use Hilos\Auth\Session\Exception\SessionNotOnConnectionException;
use Hilos\Auth\Session\Exception\SessionTokenExhaustedException;
use Hilos\Auth\Session\HandshakeSession;
use Hilos\Auth\Session\SessionAck;
use Hilos\Auth\Session\SessionAccessLossReason;
use Hilos\Auth\Session\SessionCarrier;
use Hilos\Auth\Session\SessionCookieName;
use Hilos\Auth\Session\SessionRebindConstants;
use Hilos\Auth\Session\SessionRotationTicket;
use Hilos\Auth\Session\SessionToastSeverity;
use Hilos\Auth\Session\SessionToken;
use Hilos\Auth\Throttle\ThrottleGate;
use Hilos\Auth\Verification\VerificationService;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\DTO\DeferredSessionsCarriedSignalData;
use Hilos\Constants\CliCommands;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Action\ActionRefusal;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Agent\DTO\AgentsGoneSignalData;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Daemon\Cron\CronRule;
use Hilos\Core\Daemon\Cron\CronRuleOrigin;
use Hilos\Core\Daemon\Cron\Exception\CronRuleNameException;
use Hilos\Core\Exception\DuplicateValueException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Feature\Definition\AuthFeature;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Http\DeviceName;
use Hilos\Core\Page\PageAccessReassessment;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\Exception\InvalidActionPayloadException;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\Actions\Item\SessionActions;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Identity\PasswordFate;
use Hilos\Database\Object\Item\Session as ObjectSession;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Database\Verification\VerificationType;
use Hilos\Database\View\Item\AccountDeletion;
use Hilos\Database\View\Item\AccountOperation;
use Hilos\Database\View\Item\AccountOperationAssignment;
use Hilos\Database\View\Item\AccountOperationResult;
use Hilos\Database\View\Item\Session;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\Country\IpCountryFile;
use Hilos\I18n\I18nTestCommandConstants;
use Hilos\I18n\LanguageChoiceAvailability;
use Hilos\Legal\Exception\LegalException;
use Hilos\Notification\Library\AbstractNotificationsLibraryAgent;
use Hilos\Pages\Users\AbstractHilosUserPage;
use Hilos\Runtime\State\Item\HilosCodeSendAttempt as StateHilosCodeSendAttempt;
use Hilos\Runtime\State\Item\HilosOAuthTrip as StateHilosOAuthTrip;
use Hilos\Runtime\State\Item\HilosSessionRotation as StateHilosSessionRotation;
use Hilos\Runtime\State\Item\HilosSessionToastStack as StateHilosSessionToastStack;
use Hilos\Runtime\State\Item\OAuthPendingLogin;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Actions\Collection\RecoveryWaitersActions;
use Hilos\Runtime\View\Collection\HilosSessionConnections;
use Hilos\Runtime\View\Item\HilosOAuthTrip;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Users\AccountStanding;
use Hilos\Users\AccountStandingResolver;
use Hilos\Users\AddressablePerson;
use Hilos\Users\AskingAdministrator;
use Hilos\Users\DTO\AccountAdminSetSignalData;
use Hilos\Users\DTO\AccountBlockSetSignalData;
use Hilos\Users\AccountMergeCommandConstants;
use Hilos\Users\AccountMergeProgressResolver;
use Hilos\Users\AccountMergeRefusalText;
use Hilos\Users\SecondFactorFate;
use Hilos\Auth\SecondFactor\SecondFactorGroup;
use Hilos\Auth\SecondFactor\SecondFactorStateProjector;
use Hilos\Auth\SecondFactor\SecondFactorTrustRestrictionSweep;
use Hilos\Users\AdminCommandConstants;
use Hilos\Users\DTO\AccountMergeAcceptedReplyDTO;
use Hilos\Users\DTO\AccountMergeCancelSignalData;
use Hilos\Users\DTO\AccountMergeSignalData;
use Hilos\Utils\Helpers\HttpHeaderHelper;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\WiringRefusal;
use Random\RandomException;
use Throwable;

/**
 * The sessions library: the one owner of the session set and of the handshake that opens it.
 *
 * An entity library in the sense of docs/agents/architecture/entity-libraries.md, and the
 * second one in code (HIL-710). What it owns is a SET - the session rows, the token
 * rotations, and the sign-in surfaces parked on a confirmation code - together with the
 * ceremonies that write them: resolving a handshake cookie to a session, raising a session
 * to a user, reverting it to anonymous, and settling every tab that was waiting.
 *
 * It used to be a TRAIT mixed into whichever project agent happened to accept handshakes,
 * and that was the defect the split closes. Sessions belonged to a project agent only
 * historically: until HIL-622 the sign-in page lived in its worker. Once the sign-in
 * commands left for {@see AbstractUsersLibraryAgent}, the sessions stayed behind, and the
 * seam between the two became the place defects were born. A separate library rather than a
 * corner of the users one, because one entity is one library: sessions are hot - every
 * handshake touches them - and users are cold, so the two have to be placed independently.
 *
 * WHAT IT DOES NOT OWN: the connection rows. Who is on the wire is the truth of the project
 * that accepted the socket, its row carries project fields, and the close that ends it stays
 * there too. So everything this library concludes about a session is SAID to that project in
 * one frame ({@see HilosSignalConstants::HILOS_SESSION_STATE}), and everything a project
 * wants written on a session is asked for in the one going back
 * ({@see HilosSignalConstants::HILOS_SESSION_REBIND}). The tab is answered by the project,
 * which is what makes the order in that answer hold: it writes the connection row and sends
 * the identity from one queue.
 *
 * It is ABSTRACT by convention alone, like {@see AbstractNotificationsLibraryAgent} and
 * {@see AbstractUsersLibraryAgent}: every Hilos agent is mounted through a concrete class in the
 * project's registry. The operations over the person are the framework's over `hilos_user` in
 * every project (HIL-1197) - requesting the first administrator from the users library, judging the
 * admin flag and the block and doing what follows them once the person's agent has written them
 * (HIL-1404, {@see AbstractUserAgent}), and whether one person may take another over
 * ({@see assertImpersonationAllowed()}). So is whether two accounts may be
 * merged and the tombstone of the loser (HIL-1199, {@see assertMergeable()}). The framework also
 * removes the person, their rename journal and the accounts folded into them on erasure
 * (HIL-1200). What a project adds is the claims over its own way in - the sign-in waits and the
 * registration holds, declared where a sign-in surface exists - and its own rows in account
 * operations, carried by its account-data owner.
 *
 * A session is anonymous (user id null) until {@see authenticateSession()} binds a user;
 * {@see deauthenticateSession()} is the symmetric downgrade that keeps the row and moves it
 * onto a new token (HIL-1126). The session-expiry drop (HIL-398) is enforced in
 * {@see resolveSession()}: a cookie that resolves to an authenticated but expired
 * session is downgraded to anonymous before it is handed back, so a stale cookie can never
 * resume an authenticated identity, and a cookie naming no session is replaced rather than
 * adopted (HIL-1126). The same door drops the session of a blocked person and
 * leaves the "Access closed" card on it (HIL-289), catching a tab the block's own sign-out could
 * not reach, and signs a browser whose block was lifted while it was away back in (HIL-1188).
 * A session row is removed only by this library's sweep,
 * after its cookie lifetime ends or after an anonymous browser never returns.
 *
 * It also brings the restrictions of browser trust to the people whose agents sleep (HIL-1901):
 * {@see SecondFactorTrustRestrictionSweep} sends them the restriction frame from this library's
 * schedule and takes the answers here, and this library writes no trust for it.
 */
abstract class AbstractSessionsLibraryAgent extends AbstractAgent
{
    /** Browser refusal when two passwords need a choice the action did not carry (HIL-411). */
    public const string ACCOUNT_MERGE_PASSWORD_FATE_REQUIRED_MESSAGE =
        'Both accounts have a password: choose which one stays';

    /** Refusal of a write over an account folded into another one (HIL-1199). */
    public const string MERGED_ACCOUNT_REFUSED_MESSAGE = 'This account was merged into another one';

    /** Refusal of a guest's language choice from a signed-in tab: the account keeps that one (HIL-2299). */
    public const string GUEST_LANGUAGE_SIGNED_IN_MESSAGE = 'A signed-in person chooses the language for the account';

    /** Refusal of sign-in and ordinary actions of an account whose erasure has begun (HIL-1939). */
    public const string ERASING_ACCOUNT_REFUSED_MESSAGE = 'This account is being deleted.';

    /** Refusal when the account being folded was already merged (HIL-1294). */
    public const string ACCOUNT_MERGE_ALREADY_MERGED_MESSAGE = '%s was already merged into %s';

    /** Refusal when the account that would absorb the other was itself merged (HIL-1294). */
    public const string ACCOUNT_MERGE_SURVIVOR_MERGED_MESSAGE = '%s was itself merged into %s';

    /** Refusal when an account of the merge is in the circle of an open erasure, from preparation on (HIL-1960). */
    public const string ACCOUNT_MERGE_BEING_DELETED_MESSAGE = '%s is being deleted';

    /**
     * Refusal when another open merge holds the account reservation (HIL-1988).
     * The request judge uses the same sentence (HIL-2000).
     */
    public const string ACCOUNT_MERGE_OCCUPIED_MESSAGE = '%s is already being merged';

    /** Named end of a merge chain when that chain has no live account (HIL-1294). */
    public const string ACCOUNT_MERGE_ANOTHER_ACCOUNT = 'another account';

    /** Refusal once the merge has a transfer fact or completed. */
    public const string ACCOUNT_MERGE_CANCEL_TOO_LATE_MESSAGE = 'The merge can no longer be canceled';

    /** Refusal when cancellation names no merge. */
    public const string ACCOUNT_MERGE_CANCEL_MISSING_MESSAGE = 'This merge no longer exists';

    /**
     * Sessions and the coordinator's immutable work records belong to this holder. Its own
     * operation parts release sessions and move or remove access-log rows. Every personal and
     * project part writes through its owner in that participant's execution frame.
     *
     * @var array<string, list<TruthSourceOperation>>
     */
    public const array OWNS_DB = [
        HilosDbContext::sessions => TruthSourceOperation::BY_KIND,
        HilosDbContext::accountOperations => [TruthSourceOperation::Add, TruthSourceOperation::Update],
        HilosDbContext::accountOperationAssignments => [TruthSourceOperation::Add],
        HilosDbContext::accessLogEntries => TruthSourceOperation::ALL,
    ];

    /**
     * The results of the holder's own steps in an account operation are added here and never
     * changed (HIL-1943): their set is keyed by the holder's full id, the owner their assignment
     * names ({@see self::ownedDbSetKey()}). See docs/agents/architecture/account-operations.md,
     * "The participant result claim".
     *
     * @var array<string, list<TruthSourceOperation>>
     */
    public const array OWNS_DB_SET = [
        HilosDbContext::accountOperationResults => [TruthSourceOperation::Add],
    ];

    /**
     * @var list<string> Personal records read by sign-in and merge preflight, now written by their
     *     owners. Stored trust restrictions count at the sign-in door before the person's agent has
     *     applied them (HIL-1900). A project subclass keeps this list with `[...parent::READS_DB, …]`.
     */
    public const array READS_DB = [
        HilosDbContext::users,
        HilosDbContext::identities,
        HilosDbContext::passkeyCredentials,
        HilosDbContext::secondFactors,
        HilosDbContext::secondFactorBackupCodes,
        HilosDbContext::secondFactorResets,
        HilosDbContext::secondFactorSettings,
        HilosDbContext::secondFactorTrusts,
        HilosDbContext::userMerges,
        HilosDbContext::secondFactorTrustRestrictions,
        HilosDbContext::accountDeletions,
        HilosDbContext::legalAcceptances,
        HilosDbContext::stepUps,
        HilosDbContext::notificationDeliveries,
        HilosDbContext::verifications,
        HilosDbContext::dataExports,
        HilosDbContext::legalAcceptanceExports,
        HilosDbContext::accountMergeCopies,
    ];

    /**
     * The runtime halves of a session: where it is being rotated, and what it is being shown.
     *
     * Both are claimed unconditionally and for the same reason the session set is: what a browser
     * is being shown is decided by its session, which every project carrying this agent has
     * (HIL-768).
     *
     * The two WAIT collections are NOT here. They are mounted by {@see AuthFeature::mount()} and
     * by nothing else, so in a project with no sign-in surface there is no collection to own - and
     * a library that claimed one anyway would go on to read it every tick and raise on every pass.
     * A constant has no way to ask {@see hasSignInSurface()}, so the project subclass that has the
     * surface declares them - alone since HIL-1044: the users library, a declared add/remove
     * co-owner of both since HIL-685, asks for every park by frame now.
     *
     * @var array<string, list<TruthSourceOperation>>
     */
    public const array OWNS_RT = [
        StateHilosSessionRotation::RT_COLLECTION => TruthSourceOperation::BY_KIND,
        StateHilosSessionToastStack::RT_COLLECTION => TruthSourceOperation::BY_KIND,
    ];

    public const string AGENT_TYPE = HilosAgentType::HILOS_SESSIONS_LIBRARY;

    /**
     * The frames this library is addressed by: eight from the users library, two from the
     * project holding the sockets, one from anybody with something to say to a browser, and
     * one from a page of the framework's own. A password change adds the request to end the
     * other ordinary sessions (HIL-300), sent by the users library after the password write.
     *
     * Routing takes the destination from whoever declares a name here, so this list IS the
     * move: the frames the users library has always sent to "the holder" now arrive at an
     * agent of the framework's own, and nothing about their senders changed (HIL-710).
     * {@see HilosSignalConstants::HILOS_SESSION_STATE} is deliberately absent - it is the
     * frame this library SENDS, and the project declares it. So is
     * {@see HilosSignalConstants::HILOS_ACCOUNT_MERGE_DONE}, the answer to the ninth.
     * The user card also asks to cancel an existing merge preparation here; its acceptance
     * returns to that page, while the saved release facts supply the observed end.
     *
     * The eleventh has no fixed sender at all (HIL-768): a toast addressed to a session may be
     * raised by any agent that finished something a person is waiting on, and it arrives here
     * because the stack it lands on is the session's.
     *
     * The twelfth is sent by {@see AbstractHilosUserPage} (HIL-824, HIL-1170), which holds the
     * impersonation action because an ADMIN level is a thing only a page carries, and forwards
     * the write here. {@see HilosSignalConstants::HILOS_IMPERSONATE_DONE} is absent for the
     * same reason the two above are: it is the frame this library sends BACK, and the page
     * declares it.
     *
     * The thirteenth has no fixed sender either (HIL-826): a step of a code send is reported by
     * whoever is carrying it - a sign-in command placing the order, the per-channel mail queue,
     * the code agent - and it arrives here because the line it moves is the session's.
     * {@see HilosSignalConstants::HILOS_CODE_SEND_PROGRESS} is absent for the usual reason: it
     * is what this library sends on to the browser.
     *
     * The fourteenth is sent by {@see BackupAgent} (HIL-846): the logins a restore photographed,
     * offered from the backup directory they were left in, because in a cluster that directory
     * need not be on this library's node. {@see HilosSignalConstants::BACKUP_AGENT_SESSIONS_CARRIED}
     * is absent for the usual reason: it is the receipt this library sends back.
     *
     * The last two are a provider sign-in, opened and ended (HIL-1044): the users library opens
     * it when it accepts the callback, and whichever of it and {@see AbstractOAuthAgent} reaches
     * an ending that is not a session grant reports it here. They arrive here because what a
     * tab is waiting on is this library's to keep - it is the one process that knows which
     * connection the tab is on now, and whether a sign-in may be handed to it.
     * {@see HilosSignalConstants::HILOS_OAUTH_RESULT} is absent for the usual reason: it is what
     * this library sends on to the tab.
     *
     * The very last is the master's (HIL-1044): which agents are gone, when a worker died, a start
     * failed or the leader placed an agent nowhere. It is declared here because this library is the
     * one answering browsers on behalf of the agents a sign-in goes through - and so the one that
     * has to end what they will never answer. Beside it, the code agent's word that a code went out
     * to a free number: what a browser waits on is written here and nowhere else.
     *
     * Four more are the second factor's (HIL-494): a proven sign-in waits on it on the session
     * row, which is this library's, so the users library that checks the codes asks for every move
     * of the wait by frame - a wrong code counted, an enrolment on the way in confirmed, a factor
     * gone, a wait to let go.
     *
     * A block-change frame has no fixed sender (HIL-289): whoever wrote a person's flag asks
     * this library to enforce it. Two requests from the admin card (HIL-304) ask for rights and
     * block flags here; their answer names belong to the page that deferred the submit. This
     * library judges them and the person's agent writes them (HIL-1404), so three answers of that
     * agent are here too - the card's admin flag, the command's admin flag and the block - each
     * carrying back what this library needs to finish: tell the tabs, bind the session, end the
     * sessions, answer whoever waits. Two more answers of that agent finish nothing (HIL-1407): a
     * data copy credited to a refused sign-in of a blocked person, and the trust of browsers whose
     * sessions were ended taken away. This library answered the browser before it asked, so it only
     * logs a refusal.
     *
     * One more is the users library's (HIL-1182): a profile window of a session reached a step or
     * finished. The record of how far it got is the session's, so it is written here, and
     * {@see HilosSignalConstants::HILOS_PROFILE_FLOWS} is absent for the usual reason: it is what
     * this library sends on to the tabs.
     * The users library reports expired registration holds so this holder clears only the
     * named session's wait and tells its tabs (HIL-1411).
     *
     * The settings library hands impersonation switched off here (HIL-1308): the takeovers under
     * way are this library's sessions, so it returns every one of them to its administrator before
     * the write that switched it off is answered.
     *
     * The Sessions tab of a person's card hands an administrator ending one or every session of
     * that person here (HIL-1662), beside the takeover it sits next to: the page keeps the ADMIN
     * level, and the sessions it ends are this library's. The name it is answered under is absent
     * for the usual reason - the page declares what this library sends back.
     */
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_AUTH_SESSION_GRANT => AuthSessionGrantSignalData::class,
        HilosSignalConstants::HILOS_AUTH_REGISTRATION_PROVEN => AuthRegistrationProvenSignalData::class,
        HilosSignalConstants::HILOS_AUTH_REGISTRATION_LANDED => AuthRegistrationLandedSignalData::class,
        HilosSignalConstants::HILOS_AUTH_RECOVERY_GRANTED => AuthRecoveryGrantedSignalData::class,
        HilosSignalConstants::HILOS_AUTH_PASSWORD_CHANGED => AuthPasswordChangedSignalData::class,
        HilosSignalConstants::HILOS_AUTH_REGISTRATION_CANCELED => AuthRegistrationCanceledSignalData::class,
        HilosSignalConstants::HILOS_AUTH_REGISTRATION_WAIT_MOVED => AuthRegistrationWaitMovedSignalData::class,
        HilosSignalConstants::HILOS_AUTH_RECOVERY_WAIT_MOVED => AuthRecoveryWaitMovedSignalData::class,
        HilosSignalConstants::HILOS_SESSION_REBIND => SessionRebindSignalData::class,
        HilosSignalConstants::HILOS_ACCOUNT_MERGE => AccountMergeSignalData::class,
        HilosSignalConstants::HILOS_ACCOUNT_MERGE_CANCEL => AccountMergeCancelSignalData::class,
        HilosSignalConstants::HILOS_ACCOUNT_OPERATION_ANSWER => AccountOperationAnswerSignalData::class,
        HilosSignalConstants::HILOS_ACCOUNT_ADMIN_SET => AccountAdminSetSignalData::class,
        HilosSignalConstants::HILOS_ACCOUNT_BLOCK_SET => AccountBlockSetSignalData::class,
        HilosSignalConstants::HILOS_SESSION_TOAST_RAISE => RaiseSessionToastSignalData::class,
        HilosSignalConstants::HILOS_IMPERSONATE_REQUEST => ImpersonateRequestSignalData::class,
        HilosSignalConstants::HILOS_USER_SESSIONS_END_REQUEST => UserSessionsEndRequestSignalData::class,
        HilosSignalConstants::HILOS_CODE_SEND_STEP => CodeSendStepSignalData::class,
        HilosSignalConstants::HILOS_SESSION_CARRYOVER_HANDOVER => DeferredSessionCarryoverHandoverSignalData::class,
        HilosSignalConstants::HILOS_OAUTH_TRIP_OPENED => OAuthTripOpenedSignalData::class,
        HilosSignalConstants::HILOS_OAUTH_TRIP_ENDED => OAuthTripEndedSignalData::class,
        HilosSignalConstants::HILOS_AGENTS_GONE => AgentsGoneSignalData::class,
        HilosSignalConstants::HILOS_AUTH_REGISTRATION_WAIT_HELD => AuthRegistrationWaitHeldSignalData::class,
        HilosSignalConstants::HILOS_AUTH_REGISTRATION_HOLD_MOVED => AuthRegistrationHoldMovedSignalData::class,
        HilosSignalConstants::HILOS_AUTH_REGISTRATION_HOLD_EXPIRED => AuthRegistrationHoldExpiredSignalData::class,
        HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_MISSED => AuthSecondFactorMissedSignalData::class,
        HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_SETUP_PROVEN => AuthSecondFactorSetupProvenSignalData::class,
        HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_OFF => AuthSecondFactorOffSignalData::class,
        HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_TRUST_DAYS_APPLY => AuthSecondFactorTrustDaysApplySignalData::class,
        HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_DISABLE_APPLY => AuthSecondFactorDisableApplySignalData::class,
        HilosSignalConstants::HILOS_AUTH_IMPERSONATION_OFF_APPLY => AuthImpersonationOffApplySignalData::class,
        HilosSignalConstants::HILOS_AUTH_OTHER_SESSIONS_END => AuthOtherSessionsEndSignalData::class,
        HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_CANCEL => AuthSecondFactorCancelSignalData::class,
        HilosSignalConstants::HILOS_ACCOUNT_BLOCK_CHANGED => AccountBlockChangedSignalData::class,
        HilosSignalConstants::HILOS_PROFILE_FLOW_STEP => ProfileFlowStepSignalData::class,
        HilosSignalConstants::HILOS_PROFILE_NAME_BEGIN => ProfileNameBeginSignalData::class,
        HilosSignalConstants::HILOS_PROFILE_NAME_ADVANCE => ProfileNameAdvanceSignalData::class,
        HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE => UserSessionsRestateSignalData::class,
        HilosSignalConstants::HILOS_TAB_SESSIONS_RESTATE => TabSessionsRestateSignalData::class,
        HilosSignalConstants::HILOS_USER_ADMIN_WRITE_DONE => UserAdminWriteDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_ADMIN_COMMAND_DONE => UserAdminCommandDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_ADMIN_CREATE_DONE => UserAdminCreateDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_BLOCK_WRITE_DONE => UserBlockWriteDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_STEP_UP_CREDIT_DONE => UserStepUpCreditDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_BROWSER_TRUST_REVOKE_DONE => UserBrowserTrustRevokeDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_BROWSER_TRUST_RENEW_DONE => UserBrowserTrustRenewDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_TRUST_RESTRICT_DONE => UserSecondFactorTrustRestrictDoneSignalData::class,
    ];

    /**
     * The page-independent controls a browser has over its own session set, by wire name.
     *
     * Every one resolves the acting session from the connection, so any target session is
     * constrained to the same signed-in user. They are the library's rather than a project's
     * because what they write is a session (HIL-710, HIL-729), and a name may sit here at all
     * only when both halves hold: the right is no stronger than "you have a session", and no
     * page could own the control.
     *
     * {@see HilosSignalConstants::HILOS_IMPERSONATE_STOP} is the one that has to argue the
     * second half, and argues it plainly - while a takeover is on, the effective user is the
     * non-admin target, so no admin page is guaranteed to be under the control. What keeps a
     * guest from pressing it is not a right but the session's own state - a session with
     * nobody signed in is inside no takeover, and the core refuses it as such (HIL-1061).
     * Its start left in HIL-824 for failing the FIRST half: only an administrator may take a
     * person over, which is more than "you have a session". It now stands on the person's card,
     * {@see AbstractHilosUserPage}, and the write comes back here on
     * {@see HilosSignalConstants::HILOS_IMPERSONATE_REQUEST}. The check
     * {@see self::assertImpersonationAllowed()} stays either way: the command line is a second
     * entrance with no page at all, and there the check is the only judge.
     *
     * The last three are the tabs of one session answering about the toasts the server raised
     * for it (HIL-768): closed, counted down, being read. They sit here for the plainest
     * version of the same reason - the stack they answer about is stored on the session, and
     * an answer given in one tab has to reach the others.
     *
     * {@see HilosSignalConstants::HILOS_BROWSER_ERASE} passes both halves the way the sign-out
     * does, and its page could not own it for a third reason besides: /privacy is public, so
     * the person clicking may have no account at all - and the session it ends they have
     * regardless (HIL-839).
     *
     * {@see HilosSignalConstants::HILOS_DISMISS_ACCOUNT_BLOCKED} is the Sign out button of the
     * "Access closed" card (HIL-289), and it passes both halves the way the erase does: the browser
     * pressing it has nobody in it any more, and the mark it clears stands on its own session.
     *
     * {@see HilosSignalConstants::HILOS_OAUTH_RESUME} is a tab presenting the key of its provider
     * sign-in after a reconnect (HIL-1044). It passes both halves as plainly as the sign-out: the
     * person presenting it is usually nobody yet, and the trip it presents is this library's row.
     * It is not throttled - the key is 128 random bits and presenting one spends nothing.
     * Ending one other session or all others is authenticated rather than merely
     * session-bound: both operations act on the signed-in user's session set.
     *
     * {@see HilosSignalConstants::HILOS_PROFILE_FLOW_CANCEL} is the Discard of a profile window
     * (HIL-1182), and authenticated for the same reason: the flow it ends was started by the
     * signed-in person, and the record it takes away is this session's.
     *
     * {@see HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE} is a guest choosing the language of
     * this browser (HIL-2299), and it passes both halves the way the erase does: the right it needs
     * is no stronger than having a session - the person choosing is nobody yet - and what it writes
     * is the session row this library holds. A signed-in tab is refused here: its choice is the
     * account's.
     */
    public const array AGENT_ACTIONS = [
        HilosSignalConstants::HILOS_LOGOUT => LogoutActionDTO::class,
        HilosSignalConstants::HILOS_SESSION_END => SessionEndActionDTO::class,
        HilosSignalConstants::HILOS_SESSIONS_END_OTHERS => SessionsEndOthersActionDTO::class,
        HilosSignalConstants::HILOS_BROWSER_ERASE => BrowserEraseActionDTO::class,
        HilosSignalConstants::HILOS_DISMISS_SESSION_ACK => DismissSessionAckActionDTO::class,
        HilosSignalConstants::HILOS_DISMISS_ACCOUNT_BLOCKED => DismissAccountBlockedActionDTO::class,
        HilosSignalConstants::HILOS_IMPERSONATE_STOP => ImpersonateStopActionDTO::class,
        HilosSignalConstants::HILOS_TOAST_DISMISS => DismissSessionToastActionDTO::class,
        HilosSignalConstants::HILOS_TOAST_EXPIRED => SessionToastExpiredActionDTO::class,
        HilosSignalConstants::HILOS_TOAST_READING => SessionToastReadingActionDTO::class,
        HilosSignalConstants::HILOS_OAUTH_RESUME => OAuthResumeActionDTO::class,
        HilosSignalConstants::HILOS_PROFILE_FLOW_CANCEL => ProfileFlowCancelActionDTO::class,
        HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE => GuestLanguageChoiceActionDTO::class,
    ];

    /** Actions that require an authenticated user in the acting session. */
    public const array AUTH_ACTIONS = [
        HilosSignalConstants::HILOS_SESSION_END,
        HilosSignalConstants::HILOS_SESSIONS_END_OTHERS,
        HilosSignalConstants::HILOS_PROFILE_FLOW_CANCEL,
    ];

    /**
     * The six operator paths that end in a SESSION being told who it is now, mounted here
     * because sessions are this library's.
     *
     * {@see CliCommands::ADMIN_CREATE} (HIL-609) names a browser by its cookie and binds it.
     * The grant pair (HIL-553, moved here by HIL-729) names a user id and flips a flag - and
     * it belongs beside its sibling rather than on the index agent, because the flag changes
     * what the person's open tabs may show, and only this library knows which sockets those
     * are and how to make it say so ({@see self::publishSessionState()}). While the pair
     * stood on the index agent every project wrote that announcement itself, and the three
     * copies said three different things: chat's carried the server clock and the pending
     * ack, the other two carried neither.
     *
     * The impersonation pair (HIL-166, moved here by HIL-729) is the third path and the
     * only one that does not write a flag: it writes the session itself, naming another
     * person as who it acts for, and the administrator it may go back to on the row behind
     * that. It shares its whole body with the browser control of the same name - one core,
     * two ways in - which is why the wire name is one on both sides.
     *
     * The merge ({@see CliCommands::ACCOUNT_MERGE}) opens or observes a durable operation.
     * The browser enters through {@see HilosSignalConstants::HILOS_ACCOUNT_MERGE}; both ways
     * use the same coordinator and each owner records its own part. The browser receives the
     * opening's operation id, while the command waits for its saved outcome or a live snapshot.
     *
     * The seventh name, {@see CliCommands::ACCOUNT_TEST_FORCE_PURGE}, is test-only:
     * the command socket's non-production gate refuses it on production. This holder
     * already has the request's update right and owns the erasure and session sign-out.
     *
     * The fixture bind also runs here: this holder owns the anonymous session it authenticates.
     *
     * {@see CliCommands::I18N_TEST_CONNECTION_COUNTRY} is answered here: this holder looks up a
     * connection's country at the handshake (HIL-2311), and the substitute has to live in that
     * same lookup object.
     *
     * Every AUTH project that registers the library answers these names. They operate on the
     * framework's account records, with project data supplied by the account-data owner directory.
     */
    public const array AGENT_COMMANDS = [
        CliCommands::ADMIN_CREATE,
        CliCommands::ADMIN_GRANT,
        CliCommands::ADMIN_REVOKE,
        CliCommands::IMPERSONATE_START,
        CliCommands::IMPERSONATE_STOP,
        CliCommands::ACCOUNT_MERGE,
        CliCommands::ACCOUNT_TEST_FORCE_PURGE,
        CliCommands::SESSION_TEST_BIND,
        CliCommands::I18N_TEST_CONNECTION_COUNTRY,
    ];

    /**
     * Times a rotation re-mints a token another session already holds before giving up.
     *
     * Protected rather than private for the framework's test stands, which set 0 to reach
     * the in-place sign-out fallback without mocking the random token minting.
     *
     * @var int
     */
    protected const int TOKEN_MINT_ATTEMPTS = 3;

    /**
     * @var int Byte length of a session toast's name; the name is these bytes in hex
     *
     * Not a secret - a browser only ever answers about the cards its own session's row holds -
     * but drawn on the rotation ticket's form for want of a reason to invent a second one.
     */
    private const int TOAST_KEY_RANDOM_BYTES = 16;

    /** Name of the cron rule that clears abandoned registrations off session rows. */
    private const string PENDING_REGISTRATION_SWEEP_RULE = CronRule::FRAMEWORK_NAME_PREFIX . 'sweep_pending_registrations';

    /** Name of the cron rule that removes ended session rows. */
    private const string SESSION_SWEEP_RULE = CronRule::FRAMEWORK_NAME_PREFIX . 'sessions_expire';

    /** Every 15 minutes, matching the daemon cron catalog. */
    private const string SESSION_SWEEP_CRON = '*/15 * * * *';

    /** Maximum session rows considered by one tick. */
    private const int SESSION_SWEEP_BATCH = 500;

    /** Random bytes behind a secure 32-hex name-change request id. */
    private const int PROFILE_NAME_REQUEST_BYTES = 16;

    /** Maintenance cadence; no separate lifetime is introduced for name changes. */
    private const float PROFILE_NAME_SWEEP_INTERVAL_SECONDS = 1.0;

    /** Age after which an anonymous browser with one handshake is considered abandoned. */
    private const int NEVER_RETURNED_GRACE_SECONDS = 7 * TimeConstants::SECONDS_PER_DAY;

    /** Name of the cron rule that erases the accounts whose deletion fell due (HIL-302). */
    private const string ACCOUNT_DELETION_SWEEP_RULE = CronRule::FRAMEWORK_NAME_PREFIX . 'account_deletion_sweep';

    /**
     * Once a minute: an account is erased within a minute of its moment, and an erasure that
     * failed and rolled back is tried again a minute later.
     */
    private const string ACCOUNT_DELETION_SWEEP_CRON = '* * * * *';

    /** Name of the cron rule that enters every open account erasure again (HIL-1951). */
    private const string ACCOUNT_ERASURE_RECOVERY_RULE = CronRule::FRAMEWORK_NAME_PREFIX . 'account_erasure_recovery';

    /**
     * Once an hour: a duty whose frame or answer was lost is sent again within the hour. The first
     * tick after the holder starts runs a pass at once, so a new holder takes up what its
     * predecessor left without waiting for the hour.
     */
    private const string ACCOUNT_ERASURE_RECOVERY_CRON = '0 * * * *';

    /** Open erasures one tick of the recovery pass enters. */
    private const int ACCOUNT_ERASURE_RECOVERY_PORTION = 10;

    /** Name of the cron rule that removes access log rows past their life (HIL-1174). */
    private const string ACCESS_LOG_SWEEP_RULE = CronRule::FRAMEWORK_NAME_PREFIX . 'access_log_expire';

    /** Once an hour: a row is kept 12 months, and an hour more over that is not worth a tick a minute. */
    private const string ACCESS_LOG_SWEEP_CRON = '0 * * * *';

    /** Name of the cron rule that brings the trust restrictions to the trusts of sleeping agents (HIL-1901). */
    private const string TRUST_RESTRICTION_SWEEP_RULE = CronRule::FRAMEWORK_NAME_PREFIX . 'second_factor_trust_restriction_sweep';

    /**
     * Every minute: a frame unanswered for a minute is dropped on the next tick. A quiet minute reads
     * nothing - the sweep itself decides when a pass is due.
     */
    private const string TRUST_RESTRICTION_SWEEP_CRON = '* * * * *';

    /** Maximum access log rows removed by one tick. */
    private const int ACCESS_LOG_SWEEP_BATCH = 500;

    /**
     * People whose standing one tick compares with what their tabs were sent (HIL-945). A pass over
     * everyone with a live tab spreads over as many ticks as it takes: a comparison costs nothing
     * while the standing is remembered, but after a new epoch each one reads the person's facts.
     */
    private const int STANDING_CHECKS_PER_TICK = 20;

    /** @var string What a browser is told when its connection carries no session to act on */
    private const string SESSION_NOT_ON_CONNECTION_MESSAGE
        = 'The session behind this tab could not be found; reload the page and try again';

    /** @var string Why a session named to be ended is not ended: it no longer stands for the person it was listed under */
    private const string SESSION_ALREADY_ENDED_MESSAGE = 'This session has already ended';

    /** Refusal shared by browser and command requests to remove the last administrator's rights. */
    private const string LAST_ADMINISTRATOR_REVOKE_MESSAGE = 'The last active administrator cannot lose the rights';

    /** Why turning the second factor off is answered with a refusal: some owners have not forgotten their trusts yet (HIL-1909) */
    private const string SECOND_FACTOR_OFF_TRUSTS_LEFT_MESSAGE
        = 'Two-step verification is turned off, but some trusted browsers are not forgotten yet. They will be forgotten automatically.';

    /** Why a shorter trust term is answered with a refusal: %d trusted browsers are not cut to it yet (HIL-1908) */
    private const string TRUST_TERM_TRUSTS_LEFT_MESSAGE = 'The trust term is saved, but %d trusted browsers are not cut to it yet.'
        . ' Sign-in holds them to it already; save the same term again to finish.';

    /** Last private maintenance pass; attempts themselves live in the holder's RT collection. */
    private float $lastProfileNameSweepAt = 0.0;

    /** @var ?CronRule Schedule of the abandoned-registration sweep, or null when it is switched off */
    private ?CronRule $pendingRegistrationSweepRule = null;

    /** @var ?CronRule Schedule that removes ended session rows */
    private ?CronRule $sessionSweepRule = null;

    /** @var ?CronRule Schedule of the account erasure, or null when this project has no sign-in (HIL-302) */
    private ?CronRule $accountDeletionSweepRule = null;

    /** @var ?CronRule Schedule of the account erasure recovery pass, or null when this project has no sign-in (HIL-1951) */
    private ?CronRule $accountErasureRecoveryRule = null;

    /** @var ?CronRule Schedule of the access log sweep, or null when this project has no sign-in (HIL-1174) */
    private ?CronRule $accessLogSweepRule = null;

    /** @var ?CronRule Schedule of the trust restriction sweep, or null when this project has no sign-in (HIL-1901) */
    private ?CronRule $trustRestrictionSweepRule = null;

    /** The trust restriction sweep, built on first use; its passes live as long as this holder (HIL-1901). */
    private ?SecondFactorTrustRestrictionSweep $trustRestrictionSweep = null;

    /**
     * The IP-to-country lookup, built on the first ask; its file lives as long as this holder (HIL-2311).
     * Not in Hilos::$rt: the bytes are an unchanging file's, a resource of this process, not shared data.
     * A test substitute lives on this same object, so the handshake and the command share it.
     */
    private ?IpCountryFile $ipCountryFile = null;

    /** Whether a full sweep batch with removals asks the next tick to continue immediately */
    private bool $sessionSweepBacklog = false;

    /** Receipt of this unfinished local sweep, separate from every other job. */
    private ?int $sessionSweepReceiptId = null;

    /** Whether a full access log batch asks the next tick to continue immediately */
    private bool $accessLogSweepBacklog = false;

    /** Receipt of this unfinished local sweep, separate from every other job. */
    private ?int $accessLogSweepReceiptId = null;

    /**
     * Last open erasure the running recovery pass entered; the next portion starts after it. Held
     * by this instance alone, with the backlog flag and the receipt below: a pass never outlives
     * its holder, and a new holder walks again from the start of the database's open erasures.
     */
    private int $accountErasureRecoveryAfterId = 0;

    /**
     * Whether the next tick goes on with a recovery pass without waiting for the hour: the start of
     * this holder owes a pass at once, and a full portion asks for the rest of the running one.
     */
    private bool $accountErasureRecoveryBacklog = false;

    /** Receipt of the unfinished recovery pass, separate from every other job. */
    private ?int $accountErasureRecoveryReceiptId = null;

    /** @var array<int, AccountStanding> Standing last sent to every tab of each person with a live tab here (HIL-945) */
    private array $publishedStanding = [];

    /** @var list<int> People the running pass has still to compare, in the order it takes them */
    private array $standingQueue = [];

    /**
     * @var array<int, true> Administrators whose rights or block are sent to their agent and not yet
     *     answered (HIL-1404): the last-administrator check counts them as gone already
     */
    private array $adminRemovalsInFlight = [];

    /** @var ?AdminCreateWaits Creation commands parked in this process */
    private ?AdminCreateWaits $adminCreateWaits = null;

    /** @var ?ForcePurgeWaits Force-purge commands parked in this process until their erasure ends */
    private ?ForcePurgeWaits $forcePurgeWaits = null;

    /** @var ?AccountMergeCommandWaits Merge commands parked in this process until their merge ends */
    private ?AccountMergeCommandWaits $accountMergeCommandWaits = null;

    /**
     * Tabs whose handshake this holder accepted and whose connection row has not reached it yet (HIL-3030).
     * Not in Hilos::$rt: this instance alone writes and reads it, for the moments until the row, which
     * the project owns, arrives. A replaced holder starts with none.
     */
    private ?ConnectingTabs $connectingTabs = null;

    /**
     * The results of the holder's account operation steps are keyed by its full id, the owner
     * their assignment names (HIL-1943); any other set is the base's refusal.
     *
     * @param string $collection Collection whose set claim is being resolved
     * @return string The holder's full id for the results, the base's answer otherwise
     */
    public function ownedDbSetKey(string $collection): string
    {
        if ($collection === HilosDbContext::accountOperationResults) {
            return $this->getId();
        }

        return parent::ownedDbSetKey($collection);
    }

    /**
     * Arms the scheduled sweeps, and ends what a predecessor left open.
     *
     * A restore's logins are not replayed here any more (HIL-846): they arrive as a frame from the
     * agent holding them ({@see carryOverHandedOverSessions()}), and they arrive after this hook has
     * returned, so the claim on the rows is in place before the first one is written.
     *
     * An instance that starts to find sign-ins still going is the heir of one that fell (HIL-1044):
     * the rows outlive the worker - the master keeps them and hands them to the next one before
     * this hook runs - but the frames that could have ended them died with it. So every provider
     * sign-in with no ending and every code send not yet over and not carried by the mail queue is
     * ended here with a refusal. A mailed code is spared because this library cannot tell whether
     * its mail shard is alive; the raw letter dies with that shard, and the wait ends when the code
     * expires or the person asks to send it again (HIL-1135).
     * A library that stops in order ends them itself on the way out ({@see self::onStop()},
     * HIL-1207); what an heir finds is what a fall left.
     *
     * The trust restriction sweep is armed to run on the first tick (HIL-1901): the passes of a
     * predecessor died with it, and what they left is found again in the data. So is the account
     * erasure recovery pass (HIL-1951): the frames and answers a predecessor was waiting on may
     * have died with it, and every open erasure is entered again from its saved facts.
     *
     * @throws EnvException When the sweep schedule key is missing, outside the catalog, or of the wrong type
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When a result or progress frame cannot be named or queued
     * @throws CronRuleNameException When a sweep rule name does not match framework origin
     */
    public function onStart(): void
    {
        $this->armPendingRegistrationSweep();
        $this->armSessionSweep();
        $this->armAccountDeletionSweep();
        $this->armAccountErasureRecovery();
        $this->armAccessLogSweep();
        $this->armTrustRestrictionSweep();
        if ($this->hasSignInSurface()) {
            $this->endOpenSignIns(null);
        }
    }

    /**
     * Re-creates the logins a restore photographed before it replaced the database (HIL-771), from
     * the batch the agent holding them handed over (HIL-846).
     *
     * The restore runs with this agent stopped by the freeze, so it cannot ask - it leaves the
     * picture in {@see DeferredSessionCarryoverQueue}, and {@see BackupAgent} offers it here, again
     * and again, until this library answers. The library never reads that file itself: it lies on
     * the disk of the node that ran the restore, and in a cluster this library may run on another.
     * Applying the batch WRITES the rows this library owns, which {@see self::OWNS_DB} granted before
     * any frame could reach it.
     *
     * Contained like everything else about a finished restore: a login that cannot be re-created is
     * logged and counted, and the batch is answered all the same.
     *
     * The answer goes back on every branch and means "the batch is mine now", not "every login came
     * back": the holder removes the batch and lets go of the freeze-lift it parked until it heard
     * so - the backup agent that ran the restore holds the lift, not a master (HIL-969). A batch
     * offered twice is survived by construction, because a token that already holds a row is
     * neither carried nor lost.
     *
     * @param DeferredSessionCarryoverHandoverSignalData $handover The batch and the id its receipt names
     * @throws InvalidArgumentException When the receipt cannot be named
     */
    private function carryOverHandedOverSessions(DeferredSessionCarryoverHandoverSignalData $handover): void
    {
        try {
            $result = SessionCarrier::carryOver($handover->sessions);
        } catch (Throwable $e) {
            $this->logAgentError('Deferred session carry-over failed: ' . $e->getMessage());
            // Answered all the same, with nothing carried: unanswered, the batch would be offered
            // forever, and the backup agent holding the lift is waiting to hear whether anything
            // more is coming - after this catch the answer is no. Nothing was kept either - a pass
            // that broke on a row never reached the branch that leaves one untouched.
            $this->sendToAgent(
                HilosSignalConstants::BACKUP_AGENT_SESSIONS_CARRIED,
                new DeferredSessionsCarriedSignalData($handover->batch, 0, count($handover->sessions), 0),
            );

            return;
        }

        $this->logAgentInfo("Carried over {$result->carried} restored session(s), kept {$result->kept}, dropped {$result->dropped}");
        $this->sendToAgent(
            HilosSignalConstants::BACKUP_AGENT_SESSIONS_CARRIED,
            new DeferredSessionsCarriedSignalData($handover->batch, $result->carried, $result->dropped, $result->kept),
        );
    }

    /**
     * Whether this project draws a sign-in surface, and therefore has the rows to sweep.
     *
     * The one question three of the sweeps below have to ask, named once so they ask it the
     * same way. Sessions are NOT a feature - the tasks and polls demos carry them with
     * no login at all - but the browsers parked on a confirmation code are: the collections
     * holding them are mounted by {@see AuthFeature::mount()}. Asked of the registry rather
     * than of an artifact, because the registry is what a project actually declares.
     *
     * @return bool True when {@see HilosFeature::AUTH} is declared by this project
     */
    private function hasSignInSurface(): bool
    {
        return Hilos::hasFeature(HilosFeature::AUTH);
    }

    /**
     * Whether this project enforces account blocks at all (HIL-289).
     *
     * Only a project that declares {@see HilosFeature::HILOS_USERS} carries the fact: the block is
     * written by that feature's people section alone. Without it nothing is read and nothing is
     * refused - a project with no users administration has no way to block anybody - and the
     * block column of `hilos_user` is never asked about.
     *
     * @return bool True when {@see HilosFeature::HILOS_USERS} is declared by this project
     */
    private function enforcesAccountBlock(): bool
    {
        return Hilos::hasFeature(HilosFeature::HILOS_USERS);
    }

    /**
     * Ends every sign-in still going on the way out (HIL-1207): nothing this instance holds open
     * will be answered by it any more, and the agents that would have ended it may be leaving in
     * the same wave of a node's stop - their reports find this library gone. Its heir would end
     * them on its start anyway ({@see self::onStart()}); ending them here tells the tabs still on
     * the wire while they are. The rest of its state is the database and the collections above,
     * which outlive the process that owns them - save the pass of the trust restriction sweep,
     * which closes its receipt here and drops the requests waiting on it unanswered (HIL-1901),
     * and the account erasure recovery pass, which closes its receipt and drops its place: the
     * heir walks the open erasures again from the start (HIL-1951).
     *
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When a result or progress frame cannot be named or queued
     */
    public function onStop(): void
    {
        try {
            if ($this->hasSignInSurface()) {
                $this->endOpenSignIns(null);
            }
        } finally {
            try {
                $this->finishSessionSweep();
            } finally {
                try {
                    $this->finishAccessLogSweep();
                } finally {
                    try {
                        $this->finishAccountErasureRecovery();
                    } finally {
                        $this->trustRestrictionSweep?->stop();
                    }
                }
            }
        }
    }

    /**
     * Cleans a name attempt from the session's committed source fact, including local writes.
     * Ordinary touches and a socket closing keep the last result. Unrelated collections are ignored.
     *
     * @param DbSyncUpdatedSignalData $data Committed session diff
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused)
     * @throws HilosException When the session, attempt or clearing frame cannot be read or written
     */
    public function onSignalDbSyncUpdated(DbSyncUpdatedSignalData $data, string $source, string $name): void
    {
        if (!$this->hasSignInSurface() || $data->collectionKey !== HilosDbContext::sessions
            || array_intersect_key($data->row, array_flip([
                EntitySession::token, EntitySession::user_id, EntitySession::impersonator_user_id, EntitySession::expires_at,
            ])) === []
        ) {
            return;
        }
        $previousToken = $data->previous[EntitySession::token] ?? null;
        if (is_string($previousToken)) {
            $previousChange = Hilos::$rt->hilosProfileNameChanges[StateProtectedModeRuntime::hashSessionToken($previousToken)];
            if ($previousChange !== null && $previousChange->staleSince() === null) {
                $this->forgetProfileNameChange($previousToken);
            }
        }
        $session = Hilos::$db->sessions[$data->idString] ?? null;
        if ($session === null) {
            return;
        }
        $change = Hilos::$rt->hilosProfileNameChanges[StateProtectedModeRuntime::hashSessionToken($session->token)];
        if ($change !== null && $change->staleSince() === null
            && ($session->userId !== $change->userId || $session->impersonatorUserId !== null
            || ($session->expiresAt !== null && $session->expiresAt <= TimeHelper::nowMs()))
        ) {
            $this->forgetProfileNameChange($session->token);
        }
    }

    /**
     * Observes deletion through the same source path; normal owner lifecycle also clears before deleting.
     *
     * @param DbSyncDeletedSignalData $data Deleted session's previous row
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused)
     * @throws HilosException When the attempt or clearing frame cannot be read or written
     */
    public function onSignalDbSyncDeleted(DbSyncDeletedSignalData $data, string $source, string $name): void
    {
        if (!$this->hasSignInSurface() || $data->collectionKey !== HilosDbContext::sessions) {
            return;
        }
        $token = $data->row[EntitySession::token] ?? null;
        if (!is_string($token)) {
            return;
        }
        $change = Hilos::$rt->hilosProfileNameChanges[StateProtectedModeRuntime::hashSessionToken($token)];
        if ($change !== null && $change->staleSince() === null) {
            $this->forgetProfileNameChange($token);
        }
    }

    /**
     * Lets a connecting tab go once its connection row has arrived (HIL-3030). Unrelated collections are ignored.
     *
     * @param RtSyncCreatedSignalData $data Created runtime row
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused)
     */
    public function onSignalRtSyncCreated(RtSyncCreatedSignalData $data, string $source, string $name): void
    {
        $this->noteConnectionRow($data->collectionKey, $data->stateId);
    }

    /**
     * Lets a connecting tab go once its connection row has moved onto the token it was last told (HIL-3030).
     * Unrelated collections are ignored.
     *
     * @param RtSyncUpdatedSignalData $data Updated runtime row
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused)
     */
    public function onSignalRtSyncUpdated(RtSyncUpdatedSignalData $data, string $source, string $name): void
    {
        $this->noteConnectionRow($data->collectionKey, $data->stateId);
    }

    /**
     * Forgets a connecting tab whose connection row is gone (HIL-3030). Unrelated collections are ignored.
     *
     * @param RtSyncDeletedSignalData $data Deleted runtime row
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused)
     */
    public function onSignalRtSyncDeleted(RtSyncDeletedSignalData $data, string $source, string $name): void
    {
        if ($data->collectionKey === Hilos::$rt?->sessionConnectionsSource()?->getCollectionName()) {
            $this->connectingTabs()->forget($data->stateId);
        }
    }

    /**
     * Reclaims what nobody came back for, and rolls back the browsers waiting on it.
     *
     * The in-memory walks are bounded by short-lived auth work and skipped outright while
     * nobody is registering or recovering. Database walks are behind cron rules instead of
     * running every pass.
     *
     * The session-row sweep joins the rotations and toast stacks before the sign-in gate: every
     * project carrying this library has sessions. Everything else is behind the sign-in surface,
     * because those rows are made by that surface. A project without one reaches this method just
     * as often, and the later walks would be over a collection that was never mounted, which
     * raises rather than answering empty. That is the runtime collections doing their job: an
     * unmounted collection is not an empty one.
     *
     * The account erasure recovery pass follows the erasure sweep (HIL-1951): a tick with no pass
     * running and no hour struck reads nothing.
     *
     * The trust restriction sweep goes last (HIL-1901): a tick of its schedule a minute, which
     * reads nothing between passes and sends the frames of a pass to the people who still owe a
     * restriction.
     *
     * Parked merge commands are answered on this same early pass, and only when their own
     * deadline has passed. A tick with nothing parked reads no merge.
     *
     * @throws HilosException On database or runtime failure
     * @throws EnvException When the verification TTL key is missing, outside the catalog, or of the wrong type
     * @throws InvalidArgumentException When a converge signal of the rollback cannot be named
     */
    public function onTick(): void
    {
        $this->sweepSessionRotations();
        $this->sweepSessionToasts();
        $this->sweepEndedSessions();
        $this->republishChangedStanding();
        // Before the sign-in surface check: this command is the way out of an installation with every sign-in method off.
        $this->sweepAdminCreates(microtime(true));
        $this->sweepForcePurges(microtime(true));
        $this->sweepAccountMergeCommands(microtime(true));
        if (!$this->hasSignInSurface()) {
            return;
        }

        $this->sweepPendingRegistrations();
        $this->sweepRegistrationWaiters();
        $this->sweepRecoveryWaiters();
        $this->sweepCodeSendAttempts();
        $this->sweepProfileFlows();
        $this->sweepProfileNameChanges();
        $this->sweepOAuthTrips();
        $this->sweepAccountDeletions();
        $this->sweepAccountErasureRecovery();
        $this->sweepAccessLog();
        $this->sweepTrustRestrictions();
    }

    /** @return list<CronRule> Current session and account maintenance schedules */
    protected function cronRules(): array
    {
        return array_values(array_filter([
            $this->pendingRegistrationSweepRule,
            $this->sessionSweepRule,
            $this->accountDeletionSweepRule,
            $this->accountErasureRecoveryRule,
            $this->accessLogSweepRule,
            $this->trustRestrictionSweepRule,
        ]));
    }

    /**
     * Arms the schedule of the abandoned-registration sweep (HIL-612).
     *
     * An empty expression arms nothing, which is the whole switch a project needs - one that
     * never sets the key sweeps nothing and pays no tick for it.
     *
     * @throws EnvException When the schedule key is missing, outside the catalog, or of the wrong type
     */
    private function armPendingRegistrationSweep(): void
    {
        $env = Hilos::$env;
        if ($env === null) {
            return;
        }

        $expression = $env[EnvConstants::HILOS_PENDING_REGISTRATION_SWEEP_CRON]->string();
        if (trim($expression) === '') {
            return;
        }

        $this->pendingRegistrationSweepRule = new CronRule(
            self::PENDING_REGISTRATION_SWEEP_RULE,
            $expression,
            CronRuleOrigin::FRAMEWORK,
        );
    }

    /**
     * Arms the fixed schedule that removes ended session rows.
     */
    private function armSessionSweep(): void
    {
        $this->sessionSweepRule = new CronRule(
            self::SESSION_SWEEP_RULE,
            self::SESSION_SWEEP_CRON,
            CronRuleOrigin::FRAMEWORK,
        );
    }

    /**
     * Removes one bounded batch of sessions no browser can present any more.
     *
     * Expiry is safe without a connection roster because the cookie dies with the row.
     * The never-returned criterion needs that roster: without it an old open tab and an
     * abandoned one are indistinguishable. A row reached by both queries is removed once.
     *
     * @throws HilosException On database or runtime failure
     * @throws InvalidArgumentException When the project notification cannot be named
     */
    private function sweepEndedSessions(): void
    {
        if (!$this->sessionSweepBacklog && $this->sessionSweepRule?->shouldRun() !== true) {
            return;
        }

        if (!$this->sessionSweepBacklog) {
            $this->sessionSweepReceiptId = JournalReceiptScope::start(
                JournalReceiptData::cron(self::SESSION_SWEEP_RULE, $this->sessionSweepRule->expression, $this->getId()),
            );
        }
        try {
            JournalReceiptScope::runPart($this->sessionSweepReceiptId, $this->getId(), function (): void {
                $connections = Hilos::$rt?->sessionConnectionsSource();
                $liveSessionTokens = [];
                if ($connections !== null) {
                    foreach ($connections as $connection) {
                        $sessionToken = $connection->sessionToken;
                        if ($sessionToken !== null && $sessionToken !== '') {
                            $liveSessionTokens[$sessionToken] = true;
                        }
                    }
                }

                $expired = Hilos::$db->sessions->findExpired(self::SESSION_SWEEP_BATCH);
                $neverReturned = $connections === null
                    ? []
                    : Hilos::$db->sessions->findNeverReturned(
                        TimeHelper::nowMs() - self::NEVER_RETURNED_GRACE_SECONDS * TimeConstants::MS_PER_SECOND,
                        self::SESSION_SWEEP_BATCH,
                    );
                $deletedSessionIds = [];
                $deletedSessionTokens = [];
                $expiredCount = 0;
                $neverReturnedCount = 0;

                try {
                    foreach ($expired as $session) {
                        if ($session->id === null
                            || isset($deletedSessionIds[$session->id])
                            || isset($liveSessionTokens[$session->token])
                        ) {
                            continue;
                        }

                        $sessionId = $session->id;
                        $sessionToken = $session->token;
                        $this->forgetProfileNameChange($sessionToken);
                        $session->actions->delete();
                        $deletedSessionIds[$sessionId] = true;
                        $deletedSessionTokens[] = $sessionToken;
                        $expiredCount++;
                    }

                    foreach ($neverReturned as $session) {
                        if ($session->id === null
                            || isset($deletedSessionIds[$session->id])
                            || isset($liveSessionTokens[$session->token])
                        ) {
                            continue;
                        }

                        $sessionId = $session->id;
                        $sessionToken = $session->token;
                        $this->forgetProfileNameChange($sessionToken);
                        $session->actions->delete();
                        $deletedSessionIds[$sessionId] = true;
                        $deletedSessionTokens[] = $sessionToken;
                        $neverReturnedCount++;
                    }
                } finally {
                    $this->announceSweptSessions($deletedSessionTokens, array_keys($deletedSessionIds));
                }

                $deletedCount = $expiredCount + $neverReturnedCount;
                $this->sessionSweepBacklog = (
                    count($expired) === self::SESSION_SWEEP_BATCH
                    || count($neverReturned) === self::SESSION_SWEEP_BATCH
                ) && $deletedCount > 0;

                if ($deletedCount > 0) {
                    $this->logAgentInfo(
                        "Session sweep: removed {$expiredCount} expired, {$neverReturnedCount} never returned",
                    );
                }
            });
        } catch (Throwable $failure) {
            $this->sessionSweepBacklog = false;
            throw $failure;
        } finally {
            if (!$this->sessionSweepBacklog) {
                $this->finishSessionSweep();
            }
        }
    }

    /** @throws DatabaseException When receipt finalization cannot resolve its connection */
    private function finishSessionSweep(): void
    {
        $receiptId = $this->sessionSweepReceiptId;
        $this->sessionSweepReceiptId = null;
        $this->sessionSweepBacklog = false;
        JournalReceiptScope::finish($receiptId);
    }

    /** @throws DatabaseException When receipt finalization cannot resolve its connection */
    private function finishAccessLogSweep(): void
    {
        $receiptId = $this->accessLogSweepReceiptId;
        $this->accessLogSweepReceiptId = null;
        $this->accessLogSweepBacklog = false;
        JournalReceiptScope::finish($receiptId);
    }

    /**
     * Ends the account erasure recovery pass: its receipt closes and its place is dropped, so the
     * next pass walks the open erasures from the first (HIL-1951).
     *
     * @throws DatabaseException When receipt finalization cannot resolve its connection
     */
    private function finishAccountErasureRecovery(): void
    {
        $receiptId = $this->accountErasureRecoveryReceiptId;
        $this->accountErasureRecoveryReceiptId = null;
        $this->accountErasureRecoveryAfterId = 0;
        $this->accountErasureRecoveryBacklog = false;
        JournalReceiptScope::finish($receiptId);
    }

    /**
     * Tells a project that declares the cleanup frame which browser sessions went away, by token and
     * by row id.
     *
     * @param list<string> $sessionTokens Removed session tokens
     * @param list<int> $sessionIds Ids of the same removed rows, in the order of the tokens
     * @throws InvalidArgumentException When the signal name cannot be queued
     */
    private function announceSweptSessions(array $sessionTokens, array $sessionIds): void
    {
        if ($sessionTokens === []
            || !isset(Hilos::appClass()::getAgentSignalRoutes()[HilosSignalConstants::HILOS_SESSIONS_SWEPT])
        ) {
            return;
        }

        $this->sendToAgent(
            HilosSignalConstants::HILOS_SESSIONS_SWEPT,
            new SessionsSweptSignalData($sessionTokens, $sessionIds),
        );
    }

    /**
     * Clears the registrations nobody came back to finish (HIL-612).
     *
     * Called from the owning agent's `onTick()`; the rule inside decides whether this
     * tick is the one. Unlike the event-driven releases - a code that came back, a
     * canceled registration, an expiring hold - nothing here answers a person: this is
     * what closes the case where the person simply left. Without it a browser returning
     * days later would be served the code screen of a code that expired long ago.
     *
     * The age of the WAIT is the whole criterion, and the reservation table is
     * deliberately not consulted: a project with no registration has no such table and
     * must still be swept, and the guard is exact anyway - a resend restamps the wait on
     * the same path that extends the hold.
     *
     * @throws HilosException On database or runtime failure
     * @throws EnvException When the verification TTL key is missing, outside the catalog, or of the wrong type
     */
    private function sweepPendingRegistrations(): void
    {
        if ($this->pendingRegistrationSweepRule?->shouldRun() !== true) {
            return;
        }

        JournalReceiptScope::run(
            JournalReceiptData::cron(self::PENDING_REGISTRATION_SWEEP_RULE, $this->pendingRegistrationSweepRule->expression, $this->getId()),
            function (): void {
                $released = Hilos::$db?->sessions->actions->sweepStalePendingRegistrations(
                    Hilos::$env[EnvConstants::HILOS_VERIFICATION_TTL_SEC]->int(),
                );
                if ($released !== null && $released > 0) {
                    $this->logAgentInfo("Pending registration sweep: cleared {$released} abandoned registration(s)");
                }
            },
        );
    }

    /**
     * Drops rotations whose ticket is past its moment.
     *
     * Called from the owning agent's `onTick()`. Expired rows are already refused on the
     * handshake, so this reclaims memory rather than closing a hole: without it, every
     * login whose browser never came back to trade its ticket - a tab closed in between -
     * would stay in the collection for the life of the process.
     *
     * @throws HilosException On runtime failure
     */
    private function sweepSessionRotations(): void
    {
        Hilos::$rt?->hilosSessionRotations->actions->forgetExpired();
    }

    /**
     * Re-decides every session's toast stack once a tick, and tells the tabs when one changed.
     *
     * The third of the three entrances to the removal rule, and the only one nobody asks for.
     * The other two are a tab speaking - a countdown finished, a cursor left - and both leave
     * a case they cannot close: the tab that was HOLDING the stack simply closes. Nothing
     * arrives to say so, its hold would veto for the life of the process, and a card burned
     * down in the other window would hang on screen under nobody's eyes. Here the hold stops
     * counting because it is intersected with the sockets that are actually there.
     *
     * The same pass takes away the row of a session with no live socket left. A toast lives
     * only while somebody may be looking at it, and the next tab to open is a person arriving
     * after the fact rather than the person who was told.
     *
     * The live sockets are grouped ONCE for the whole pass rather than asked for per row: the
     * question is answered by hashing the token of every live connection, and doing that per
     * row would repeat the whole walk for each session being shown something.
     *
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When the toast frame cannot be named
     */
    private function sweepSessionToasts(): void
    {
        $stacks = Hilos::$rt?->hilosSessionToastStacks;
        if ($stacks === null || count($stacks) === 0) {
            return;
        }

        $sessionTokenHashes = [];
        foreach ($stacks as $sessionTokenHash => $stack) {
            $sessionTokenHashes[] = $sessionTokenHash;
        }

        $liveByHash = $this->liveAcceptKeysBySessionTokenHash();
        foreach ($sessionTokenHashes as $sessionTokenHash) {
            $liveAcceptKeys = $liveByHash[$sessionTokenHash] ?? [];
            if (!$stacks->actions->settle($sessionTokenHash, $liveAcceptKeys)) {
                continue;
            }
            if ($liveAcceptKeys === []) {
                // The row went because the session has no socket left: there is nobody to tell.
                continue;
            }

            $this->publishSessionToasts($sessionTokenHash);
        }
    }

    /**
     * Groups the live connections by the hash of the session token they carry.
     *
     * The lookup the toast stacks need and the session rows do not: a stack is addressed by the
     * HASH of a token, because whoever raised it never held the token itself
     * ({@see AbstractAgent::resolveInitiatorSessionTokenHash()}), and a hash cannot be turned
     * back into the token {@see self::sessionConnectionKeys()} asks by. So the walk goes the
     * other way - every live connection's token is hashed and the keys collected under it.
     *
     * A project with no session-stage connections answers empty, which is the same
     * nothing-to-do as a project with no sockets at all.
     *
     * @return array<string, list<string>> Session token hash => accept keys of its live connections
     */
    private function liveAcceptKeysBySessionTokenHash(): array
    {
        $connections = Hilos::$rt?->sessionConnectionsSource();
        if ($connections === null) {
            return [];
        }

        $byHash = [];
        foreach ($connections as $acceptKey => $connection) {
            $sessionToken = $connection->sessionToken;
            if ($sessionToken === null || $sessionToken === '') {
                continue;
            }

            $byHash[StateProtectedModeRuntime::hashSessionToken($sessionToken)][] = $acceptKey;
        }

        return $byHash;
    }

    /**
     * Sends one session's whole toast stack to every tab of it.
     *
     * Addressed by hash through {@see AbstractAgent::sendToSession()}, so the master matches it
     * against the connections it holds and this library needs no roster of sockets to write the
     * address with. The frame carries the LIST rather than the change: a reconnect, a second
     * tab and an ordinary removal are then one sentence, and an empty list is the legal frame
     * that takes the last card away.
     *
     * Every handshake gets one, INCLUDING the empty one, and that is not a waste to optimize
     * away. A session whose last socket dropped loses its row to the tick; the tab that comes
     * back is then owed nothing, and it is still showing the card it had - with its countdown
     * already reported, so nothing would ever take it off. Silence and "you are owed nothing"
     * look the same from here and mean opposite things to the browser.
     *
     * The list is read now and leaves after the commit, as {@see self::publishSessionState()} explains.
     *
     * @param string $sessionTokenHash Hash of the session cookie token being told
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When the frame cannot be named or queued outside a transaction
     */
    private function publishSessionToasts(string $sessionTokenHash): void
    {
        $stacks = Hilos::$rt?->hilosSessionToastStacks;
        if ($stacks === null) {
            return;
        }

        $frame = SessionToastsSignalData::fromStack($stacks[$sessionTokenHash]);
        Database::afterCommit(fn () => $this->sendToSession(HilosSignalConstants::HILOS_SESSION_TOASTS, $sessionTokenHash, $frame));
    }

    /**
     * Opens a socket's session and tells the project what that socket now is.
     *
     * The handshake is addressed HERE and nowhere else since HIL-710: it is the one moment
     * a session is resolved or created, and routing it to the library is what saves a hop
     * on every page load. What the library cannot do is register the connection row - who
     * is on the wire is the project's truth - so the whole of its answer is the state frame
     * below, and the project registers the row, sends its own identity response and
     * releases the page subscribe the browser is holding.
     *
     * The parked wait is written here rather than in the project because it is the
     * library's own row (HIL-486): a socket that opens into a session with an unfinished
     * registration joins the converge broadcast without having submitted anything itself.
     *
     * The ack the frame carries is the SESSION's (HIL-875). A handshake used to be told it by
     * the rotation ticket it spent, because the mark lived on the socket the rotation had just
     * killed; it lives on the session row now, so every socket of a session - the initiator's
     * replacement, a sibling the rotation dropped, a tab opened a minute later - reads the
     * same answer out of the same place.
     *
     * The toast stack rides beside the frame rather than on it (HIL-768), because it is a
     * sentence to a different audience: the state frame is read by the project holding the
     * socket, and the stack is read by the browser. A tab opened after a card was raised is a
     * legitimate reader of it and starts its own countdown from the full time - it has only
     * now come into view.
     *
     * Beside it, in a project with a sign-in surface, ride the send line, the profile windows and
     * the operations the session has a live identity confirmation of - the last to this tab alone
     * and only when there are any ({@see self::publishStepUpConfirmations()}, HIL-1330).
     *
     * If expiry, block or a dead cookie moves the session onto a new token (HIL-1126),
     * this same handshake frame carries the ticket and the browser reconnects on its new cookie.
     *
     * The browser names its time zone on the socket address (HIL-1582). Every connection writes
     * onto the session what it named - a guest's too, and a name that is not a usable zone as none -
     * and a signed-in browser hands it to the person at the keyboard ({@see self::reportBrowserTimeZone()}).
     *
     * The browser names the languages it asks for in its Accept-Language header (HIL-2309). The
     * handshake frame carries that header raw, for the connected socket alone
     * ({@see SessionStateSignalData::$acceptLanguage}): the library reads no language out of it, the
     * project decides the tab's language and region from it, and a missing or malformed header is
     * never a reason to refuse the handshake.
     *
     * The country of the connection is looked up here (HIL-2311), by the address the transport handed
     * the handshake, and leaves as a code on the frame, for the connected socket alone
     * ({@see SessionStateSignalData::$connectionCountry}): the address stays with the library. The
     * lookup's file is read once in this process, and a new one after a restart
     * ({@see IpCountryFile::countryOf()}); when the browser's time zone for this connection names a
     * different known country (HIL-2917), the IP country is dropped to null. An unknown or dropped
     * country is null and never refuses the handshake.
     *
     * The address of the page leaves raw too (HIL-2313): the browser names it in the Origin header, and
     * the frame carries that header for the connected socket alone ({@see SessionStateSignalData::$pageOrigin}).
     * The library reads no language out of it - the project's agent reads the language of the address -
     * and a missing or malformed header never refuses the handshake.
     *
     * The library remembers the tab from here until its connection row arrives (HIL-3030), so an
     * identity change of the session in between reaches it too. It is remembered only after the
     * session is resolved: a session found expired or blocked here tells its siblings before this
     * tab's own frame, and the tab is not a sibling of itself.
     *
     * @param WebSocketHandshakeSignalDTO $data Accept key and the daemon-resolved session token
     * @param string $source Framework signal source identifier (unused)
     * @param string $name Framework signal name (unused)
     * @throws InvalidFormatException When the session token is not a 32-character lowercase hex string
     * @throws DuplicateValueException When a concurrent create already claimed a new token
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws HilosException On database or runtime failure
     * @throws EnvException When the installation's session cookie name cannot be resolved
     */
    public function onSignalHandshake(WebSocketHandshakeSignalDTO $data, string $source, string $name): void
    {
        // The daemon resolved the session token on the 101 (the client's cookie or a freshly
        // issued one) and carried it on the handshake DTO. Validate inside the
        // ValidationException family so the worker dispatcher contains a bad token instead
        // of crashing.
        $sessionToken = $data->sessionToken;
        SessionToken::ensureValid($sessionToken);

        $cookieName = SessionCookieName::resolve();
        $cookieReplaceable = ($data->cookies[$cookieName] ?? null) === $sessionToken
            && !isset($data->cookies[SessionRotationTicket::cookieName($cookieName)]);
        $resolved = $this->resolveSession($sessionToken, $cookieReplaceable, atHandshake: true);
        $session = $resolved->session;
        $deviceName = DeviceName::fromUserAgent(
            HttpHeaderHelper::get($data->headers, HttpConstants::HEADER_USER_AGENT),
        );
        if ($session->deviceName !== $deviceName) {
            $session->actions->setDeviceName($deviceName);
        }
        $this->keepConnectionAddress($session, $data->clientIp);
        $browserTimeZone = BrowserTimeZone::normalize($data->queryParams->getString(BrowserTimeZone::QUERY_PARAM));
        $session->actions->setBrowserTimeZone($browserTimeZone);
        $this->reportBrowserTimeZone($session);
        $this->parkPendingAuthStep($data->acceptKey, $session);

        $pendingAuthStep = $this->pendingAuthStepFor($session);
        if ($session->pendingSecondFactorUserId !== null && $this->secondFactorStepFor($session) === null) {
            // Described above as run out, and let go here, once it has been reported (HIL-494).
            $session->actions->releasePendingSecondFactor();
        }

        $acceptLanguage = HttpHeaderHelper::get($data->headers, HttpConstants::HEADER_ACCEPT_LANGUAGE);
        $connectionCountry = $this->connectionCountryForHandshake($data->clientIp, $browserTimeZone);
        $pageOrigin = HttpHeaderHelper::get($data->headers, HttpConstants::HEADER_ORIGIN);
        if (Hilos::$rt?->sessionConnectionsSource() !== null) {
            $this->connectingTabs()->accept(
                $data->acceptKey,
                $session->token,
                $acceptLanguage,
                $connectionCountry,
                $pageOrigin,
                microtime(true),
            );
        }
        $this->publishSessionState(new SessionStateSignalData(
            sessionToken: $session->token,
            sessionId: $session->id,
            userId: $session->userId,
            acceptKeys: [$data->acceptKey],
            pendingAck: $this->sessionPendingAck($session),
            pendingAuthStep: $pendingAuthStep,
            rotationTicket: $resolved->rotationTicket,
            acceptLanguage: $acceptLanguage,
            connectionCountry: $connectionCountry,
            pageOrigin: $pageOrigin,
        ));
        $sessionTokenHash = StateProtectedModeRuntime::hashSessionToken($session->token);
        $this->publishSessionToasts($sessionTokenHash);
        if ($this->hasSignInSurface()) {
            $this->publishCodeSendProgress($sessionTokenHash);
            $this->publishProfileFlows($sessionTokenHash);
            $this->publishProfileNameChange($sessionTokenHash, $session->userId);
            $this->publishStepUpConfirmations($data->acceptKey, $session, $sessionTokenHash);
        }
    }

    /**
     * Sends one frame of session state to the project holding the sockets.
     *
     * The library's only way to reach a browser, and the reason it needs no hooks: what it
     * knows is the session, what the project knows is the person and the socket, and this
     * is the sentence between them (HIL-710). A frame that answers a tracked action carries
     * the answer with it and the dispatcher is told to keep quiet - the ack has to leave
     * behind the identity it announces, and from now on it leaves from the other process.
     *
     * Every frame is stamped here with the "Access closed" card the session holds (HIL-289), and
     * nowhere else. A frame is built in more than a dozen places, and a card left off one of them
     * would be taken down by it; stamped at the one door they all leave through, no ending - a
     * sign-out, a handshake, a refused sign-in, the card's own dismissal - can leave without it.
     * The standing of the person the session acts as is stamped at the same door, for the same
     * reason (HIL-945), and recorded as what that person's tabs were told unless a pass is
     * already on its way to telling all of them something newer.
     *
     * The frame is built now - its card and standing are read as the session stands at this
     * moment - but it leaves through {@see Database::afterCommit()} (HIL-1943). Outside a
     * transaction that is at once, as before; inside one the tabs are told only once the writes
     * stand, and a rollback drops the frame, so no tab hears of a sign-out the database never
     * kept. The answer to a tracked action is still held back at once: the frame carries it. So a
     * frame that answers an action must not be sent inside a transaction that may roll back - the
     * dropped frame would leave the action with no answer at all. Every call inside a transaction
     * today answers none.
     *
     * One call may leave as several frames ({@see self::sendSessionState()}, HIL-3030): the card and
     * the standing are stamped once, before the split.
     *
     * @param SessionStateSignalData $state What the session is now, and whom to answer
     * @throws InvalidArgumentException When the frame cannot be named or queued outside a transaction; inside one the
     *     failure surfaces at its commit, as an AnnouncementFailedException held to the end of the handler
     * @throws HilosException When the session or its confirmed address cannot be read
     */
    private function publishSessionState(SessionStateSignalData $state): void
    {
        $card = $this->accountBlockedNotice($state->sessionToken);
        $standing = $state->userId === null ? null : AccountStandingResolver::of($state->userId);
        if ($standing !== null) {
            $this->publishedStanding[$state->userId] ??= $standing;
        }
        $frame = $state->withAccountBlocked($card)->withAccountStanding($standing?->toArray());
        Database::afterCommit(fn () => $this->sendSessionState($frame));
        if ($state->requestId !== null) {
            $this->deferActionReply();
        }
    }

    /**
     * Sends a stamped frame, naming every tab still waiting for its connection row alone (HIL-3030).
     *
     * The shared connection owner ({@see AbstractSessionConnectionsAgent}) registers a tab's row only
     * from a frame that names it alone and answers no action, and only while the frame still tells the
     * truth about the session. The first frame of a connecting tab may have stopped doing so, and then
     * this one brings the row into being: hence the tab's own three values on it, which the row keeps.
     * The other sockets share one frame. The token is noted together with the send, so a rolled-back
     * write changes nothing here.
     *
     * @param SessionStateSignalData $frame Frame stamped with the card and the standing
     * @throws InvalidArgumentException When a frame cannot be named or queued
     */
    private function sendSessionState(SessionStateSignalData $frame): void
    {
        $now = microtime(true);
        $registered = [];
        foreach ($frame->acceptKeys as $acceptKey) {
            $tab = $this->connectingTabs()->find($acceptKey, $now);
            if ($tab === null) {
                $registered[] = $acceptKey;

                continue;
            }

            $this->sendToAgent(HilosSignalConstants::HILOS_SESSION_STATE, $frame->addressedTo(
                [$acceptKey],
                $tab->acceptLanguage,
                $tab->connectionCountry,
                $tab->pageOrigin,
            ));
            $this->connectingTabs()->told($acceptKey, $frame->sessionToken);
        }
        if ($registered !== [] || $frame->acceptKeys === []) {
            $this->sendToAgent(HilosSignalConstants::HILOS_SESSION_STATE, $frame->addressedTo($registered));
        }
    }

    /**
     * Answers the tabs still connecting on a token the session has just left as guests of it (HIL-3030).
     *
     * A sign-in tells the session's other tabs nothing: they stay as they are until they are dropped.
     * A tab without a row has nothing to stay as - the first frame of its handshake names a session
     * that has moved on, and the project does not apply it - so it would wait for its handshake
     * response until the drop. It is told what it is on that token, nobody, and gets no person here
     * for the reason its registered neighbors get none ({@see self::authenticateSession()}).
     *
     * @param string $sessionToken Token the session has left
     * @param list<string> $acceptKeys Tabs of that token to be dropped after the cookie exchange
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws HilosException When the frame's card cannot be read
     */
    private function answerConnectingTabsAsGuests(string $sessionToken, array $acceptKeys): void
    {
        $now = microtime(true);
        foreach ($acceptKeys as $acceptKey) {
            if ($this->connectingTabs()->find($acceptKey, $now) === null) {
                continue;
            }

            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $sessionToken,
                sessionId: null,
                userId: null,
                acceptKeys: [$acceptKey],
            ));
        }
    }

    /**
     * Lets a connecting tab go when its connection row names the token it was last told (HIL-3030).
     *
     * The token is read off this process's copy of the row, which the worker has already brought up
     * to date, and not off the announcement: a diff names only the fields that changed.
     *
     * @param string $collectionKey Runtime collection the announcement is about
     * @param string $stateId Key of the row it is about
     */
    private function noteConnectionRow(string $collectionKey, string $stateId): void
    {
        $connections = Hilos::$rt?->sessionConnectionsSource();
        if ($connections === null || $connections->getCollectionName() !== $collectionKey) {
            return;
        }

        $sessionToken = $connections->get($stateId)?->sessionToken;
        if ($sessionToken !== null) {
            $this->connectingTabs()->rowArrived($stateId, $sessionToken);
        }
    }

    /** @return ConnectingTabs Accepted tabs without a row, private to this holder process */
    private function connectingTabs(): ConnectingTabs
    {
        return $this->connectingTabs ??= new ConnectingTabs();
    }

    /**
     * Tells the tabs of a person whose standing moved what it is now, a few people a tick (HIL-945).
     *
     * Nobody announces a standing: a block, a deletion request and an acceptance are written by
     * whoever writes them, and a deadline passes on its own. Every such change drops the verdict
     * the resolver remembers ({@see AccountStandingResolver}), so comparing what each person's tabs
     * were sent with what the resolver answers now finds every change - and costs nothing while
     * nothing changed. The people compared are those with a live tab on this node; whoever is left
     * without one leaves the record with the next pass. A person seen for the first time is
     * recorded, not told: their tabs were given the standing with the frame that brought them.
     *
     * A change reaches every session of the person, the ones where an administrator represents
     * them included - the impersonation strip turns with it. A freeze that set in or lifted also
     * sends the person's open pages back through the gate, as a change of rights does.
     *
     * @throws HilosException When a standing, a session or its state cannot be read, or a frame cannot be queued
     */
    private function republishChangedStanding(): void
    {
        $connections = Hilos::$rt?->sessionConnectionsSource();
        if ($connections === null) {
            return;
        }
        if ($this->standingQueue === []) {
            $people = [];
            foreach ($connections->findAuthenticated() as $connection) {
                $people[(int)$connection->userId] = true;
            }
            $this->publishedStanding = array_intersect_key($this->publishedStanding, $people);
            $this->standingQueue = array_keys($people);
        }

        foreach (array_splice($this->standingQueue, 0, self::STANDING_CHECKS_PER_TICK) as $userId) {
            $standing = AccountStandingResolver::of($userId);
            $published = $this->publishedStanding[$userId] ?? null;
            $this->publishedStanding[$userId] = $standing;
            if ($published === null || $published->toArray() === $standing->toArray()) {
                continue;
            }

            $tokens = [];
            foreach ($connections->findByUser($userId) as $connection) {
                if ($connection->sessionToken !== null) {
                    $tokens[$connection->sessionToken] = true;
                }
            }
            foreach (array_keys($tokens) as $token) {
                $session = Hilos::$db->sessions->findByToken((string)$token);
                if ($session !== null) {
                    $this->publishBlockedCardState($session, null, null, null, null);
                }
            }
            if ($published->frozen !== $standing->frozen) {
                PageAccessReassessment::forUser($userId);
            }
        }
    }

    /**
     * Describes the "Access closed" card one session holds, or null when it holds none (HIL-289).
     *
     * Read off the session row the token names now, so a frame about a session that lost its
     * account says so whatever its builder knew. The account is named by its confirmed address -
     * the email, else the number - and by nothing when it has neither: the card still stands,
     * it only cannot say whose account it was. A project that enforces no block reads nothing.
     *
     * @param string $sessionToken Session cookie token the frame is about
     * @return ?array{identifier: ?string, dataExport: ?array<string, mixed>} Card, or null when the session holds none
     * @throws HilosException When the session or the identity lookup fails
     */
    private function accountBlockedNotice(string $sessionToken): ?array
    {
        if (!$this->enforcesAccountBlock()) {
            return null;
        }

        $blockedUserId = Hilos::$db->sessions->findByToken($sessionToken)?->blockedUserId;
        if ($blockedUserId === null) {
            return null;
        }

        return [
            HandshakeResponseSignalData::identifier => Hilos::$db->identities->findConfirmedAddressByUser($blockedUserId),
            DataExportStateSignalData::dataExport => DataExportStateProjector::nodeFor(Hilos::$db->dataExports->ofUser($blockedUserId)),
        ];
    }

    /**
     * Names the person an "Access closed" card can give its browser back to, or null when it can give it to nobody (HIL-1188).
     *
     * The card is about an account that is no longer blocked by the time this is asked. It still
     * gives nothing back when the account is gone, when it is blocked again - a merged loser stays
     * blocked for good, {@see AbstractUserAgent::writeBlockFlag()} refuses to lift it - when its
     * erasure has begun (HIL-1939), when somebody is already signed in on the row, or when the row
     * has outlived its own expiry: the limit of a return is the life of the session, not the length
     * of the block. The deletion requests are read only for a session that holds a card.
     *
     * @param Session $session Session holding the card
     * @return ?int Person to sign back in, or null when the card can only be lowered
     * @throws HilosException When the account or its deletion requests cannot be read
     */
    private function returningBlockedUserId(Session $session): ?int
    {
        $blockedUserId = $session->blockedUserId;
        if ($blockedUserId === null || $session->userId !== null) {
            return null;
        }

        $user = Hilos::$db->users[$blockedUserId] ?? null;
        if ($user === null || $user->block === true) {
            return null;
        }
        if (Hilos::$db->accountDeletions->startedOf($blockedUserId) !== null) {
            return null;
        }

        $expiresAt = $session->expiresAt;
        if ($expiresAt !== null && $expiresAt <= TimeHelper::nowMs()) {
            return null;
        }

        return $blockedUserId;
    }

    /**
     * Reads the announcement one session still owes its person (HIL-875).
     *
     * One field off the session row, asked exactly as {@see pendingAuthStepFor()} asks for the
     * unfinished step beside it. It used to be a walk over the session's live sockets, because
     * that is where the mark was written - and the walk was the shape of the defect rather
     * than a detail of it: a mark whose owner is a socket outlives the session on every path
     * where the two part company, and the panel it raises is then answered by nobody.
     *
     * @param Session $session Session whose mark is read
     * @return ?string Ack the session owes (a {@see SessionAck} value), or null for none
     */
    private function sessionPendingAck(Session $session): ?string
    {
        return $session->pendingAck;
    }

    /**
     * Describes the auth step a session stands on and has not finished (HIL-486, HIL-648).
     *
     * The step the surface comes back to, served from the server rather than kept in
     * the tab: a reload, a second tab and another device all ask the same question at
     * their handshake and get the same answer. A session standing on neither flow
     * answers null - the flow completed or ran out, and the person belongs on the
     * identifier field, not on a code screen for a code that can no longer be
     * confirmed.
     *
     * RECOVERY IS ASKED FIRST, and the reason is what each record survives (HIL-648).
     * A recovery row exists only while the flow is open in a live tab, so its presence
     * is evidence the person is on it now; a registration wait is durable and may have
     * been abandoned a week ago. A session cannot honestly stand on both, and when the
     * two records disagree the fresher one is the truthful answer.
     *
     * TWO records have to agree, and they answer different questions (HIL-608). The WAIT
     * on the session row says this browser is sitting on a code screen: it is written by
     * the flows that put it there and dropped when the registration is canceled, so a hold
     * with no wait beside it is a registration nobody is watching a code field for - a
     * mailed sign-in link, or an attempt its owner walked away from - and resuming either
     * onto a code screen would ask for a code that was never issued. The HOLD says WHICH
     * registration and until when, and the address is taken off it rather than off the
     * wait, because a hold made on another address after the wait was written would
     * otherwise be described with the wait's stale identifier.
     *
     * The channel is asked for a number only: a code sent to an address goes by mail
     * whatever else is registered, and naming a channel there would be inventing a
     * choice nobody made.
     *
     * A WAIT WITH NO HOLD BEHIND IT IS AN ANSWER OF ITS OWN (HIL-833). It used to be
     * silence, and the silence is what lost the news: the browser that was offline in the
     * second somebody else registered its address never received the live converge, and a
     * handshake that said "no step" sent it back to the code screen it was already on, to
     * finish a registration that had stopped being winnable. The address the session
     * remembers is still on its row - the converge no longer wipes it - so the question
     * "did this end because somebody else won it" can be asked, and it is asked of the one
     * definition of a taken address. It has become somebody's: the session is told so, on
     * the identifier step under the sign-in intent, with the same reason the live converge
     * carries. Nobody's: null, as before, because the hold was simply swept and the
     * address is free to register again.
     *
     * A number never reaches that branch and needs no clause for it: the browser that
     * loses a race for a NUMBER is signed in rather than refused
     * ({@see PhoneCodeCommands::confirmPhoneCode()}), so there is no loser to tell.
     *
     * A SECOND-FACTOR WAIT IS ASKED BEFORE BOTH (HIL-494). It stands on a sign-in already
     * proven, so it is the latest thing the person did, and it names no address: the step is
     * the code screen (or enrolment on the way in), with the moment the wait runs out. A wait
     * whose moment has passed is reported once as the address field with the reason, and the
     * handshake that reports it lets it go.
     *
     * @param ?Session $session Session to describe, or null for an anonymous response
     * @return ?array{identifier: ?string, kind: ?string, intent: string, step: string,
     *     channel: ?string, expiresAt: ?int, code: ?string, message: ?string, resendAt?: int,
     *     acceptedRevisions?: array<string, string>,
     *     secondFactor?: array{trustDeviceDays: ?int, resetEffectiveAt: ?int}} Step, or null when there is none
     * @throws HilosException When the reservation, runtime, verification or identity query fails
     */
    private function pendingAuthStepFor(?Session $session): ?array
    {
        if ($session === null) {
            return null;
        }

        if ($session->pendingSecondFactorUserId !== null) {
            return $this->secondFactorStepFor($session)
                ?? $this->secondFactorGoneStep(AuthFlowOutcome::CODE_SECOND_FACTOR_EXPIRED);
        }

        $recovery = $this->recoveryStepFor($session);
        if ($recovery !== null) {
            return $recovery;
        }

        $waited = $session->pendingRegistrationIdentifier;
        if ($waited === null) {
            return null;
        }

        $reservation = new RegistrationReservationService()->findActiveForSession($session->token);
        // The address comes off the HOLD while there is one, because a hold made on
        // another address after the wait was written would otherwise be described with
        // the wait's stale identifier. With the hold gone the wait is all there is, and
        // it names the address this browser was racing for.
        $identifier = $reservation?->identifier ?? $waited;
        try {
            $kind = IdentifierDetector::kindOf($identifier);
        } catch (InvalidFormatException $e) {
            // A hold is only ever written for an identifier this same classifier
            // accepted, so a row that no longer classifies is corrupt rather than
            // unusual. The session is told it has no step - which is the truthful
            // answer about a registration nobody can finish - and the row is named in
            // the log rather than taken out on the handshake, which every socket of
            // every session depends on.
            $this->logAgentWarning('Registration hold carries an unusable identifier: ' . $e->getMessage());

            return null;
        }

        if ($reservation === null) {
            return $this->lostRegistrationStepFor($identifier, $kind);
        }

        $step = [
            HandshakeResponseSignalData::identifier => $identifier,
            HandshakeResponseSignalData::kind => $kind,
            HandshakeResponseSignalData::intent => AuthFlowIntent::REGISTER,
            HandshakeResponseSignalData::step => $reservation->isProven()
                ? AuthFlowStep::SET_PASSWORD
                : AuthFlowStep::CODE,
            HandshakeResponseSignalData::channel => $kind === IdentifierDetection::KIND_PHONE
                ? new VerificationService()->activeChannel(VerificationType::SMS_LOGIN, $identifier)
                : null,
            HandshakeResponseSignalData::expiresAt => $reservation->expiresAt,
            HandshakeResponseSignalData::code => null,
            HandshakeResponseSignalData::message => null,
        ];
        if ($step[HandshakeResponseSignalData::step] === AuthFlowStep::CODE) {
            $step[HandshakeResponseSignalData::resendAt] = new VerificationService()->resendAllowedAt(
                $kind === IdentifierDetection::KIND_PHONE
                    ? VerificationType::SMS_LOGIN
                    : VerificationType::REGISTER_CONFIRM,
                $identifier,
            );
        }
        $acceptedRevisions = $reservation->acceptedRevisions();
        if ($acceptedRevisions !== null) {
            $step[HandshakeResponseSignalData::acceptedRevisions] = $acceptedRevisions;
        }

        return $step;
    }

    /**
     * Describes the race a session lost while it was away, or nothing when it lost none (HIL-833).
     *
     * The other half of {@see pendingAuthStepFor()}, kept apart because it answers a
     * different question: not "where did this browser stop" but "why is it not there any
     * more". The step it names is where the person belongs now - the address field, under
     * the sign-in intent, because the address has an account and signing in is the honest
     * way forward - and the reason rides with it so the surface says which of the several
     * ways off a code screen this was.
     *
     * No moment travels with it. An identifier step counts down to nothing, and the
     * handshake promising an expiry there would be promising the death of a code that is
     * not in play.
     *
     * @param string $identifier Address the session was registering
     * @param string $kind Classification of that address (see IdentifierDetection::KIND_*)
     * @return ?array{identifier: string, kind: string, intent: string, step: string,
     *     channel: ?string, expiresAt: ?int, code: ?string, message: ?string} Step, or null when the address is free
     * @throws HilosException When the identity lookup fails
     */
    private function lostRegistrationStepFor(string $identifier, string $kind): ?array
    {
        if (Hilos::$db->identities->findAccountIdByEmail($identifier) === null) {
            return null;
        }

        return [
            HandshakeResponseSignalData::identifier => $identifier,
            HandshakeResponseSignalData::kind => $kind,
            HandshakeResponseSignalData::intent => AuthFlowIntent::LOGIN,
            HandshakeResponseSignalData::step => AuthFlowStep::IDENTIFIER,
            HandshakeResponseSignalData::channel => null,
            HandshakeResponseSignalData::expiresAt => null,
            HandshakeResponseSignalData::code => AuthFlowOutcome::CODE_IDENTIFIER_TAKEN,
            HandshakeResponseSignalData::message => AuthMessages::forNoticeCode(AuthFlowOutcome::CODE_IDENTIFIER_TAKEN),
        ];
    }

    /**
     * Describes the password recovery a session stands on, or null when it stands on none (HIL-648).
     *
     * The recovery half of {@see pendingAuthStepFor()}, and the reason a tab opened after
     * the code was accepted lands on the password screen instead of typing the code again:
     * the grant belongs to the SESSION, so a connection that never submitted anything still
     * inherits the step its siblings reached.
     *
     * The address is the session's one ({@see self::sessionRecoveryAddress()}): a session
     * recovers a single address, its rows all name it (HIL-2562), so there is no row to
     * choose between. The step is the password one when any row of the session carries the
     * grant - the same rows the saving step reads its address off
     * ({@see RecoveryCommands::grantedRecoveryIdentifier()}) - and the code one otherwise.
     *
     * Answered only while the code behind it is still alive, because the grant is worth
     * exactly what the code is: a dead code makes the password step a screen that refuses
     * on submit, and the honest place for that person is the identifier field. The kind is
     * email and the channel is null without asking, since recovery accepts nothing else.
     *
     * The sign-in surface is asked about FIRST, and this is the one gate that has to be
     * here: the waiter collection is mounted by {@see AuthFeature::mount()}, so a project
     * that carries sessions without a login (tasks, polls) holds no such collection,
     * and reading it would fail every handshake of a project that has no recovery to
     * describe. Registration's half needs no such gate - it asks the session row, which
     * every project has.
     *
     * @param Session $session Session to describe
     * @return ?array{identifier: string, kind: string, intent: string, step: string,
     *     channel: ?string, expiresAt: ?int, code: ?string, message: ?string, resendAt?: int}
     *     Step, or null when the session stands on no live recovery
     * @throws HilosException When the runtime read or a verification query fails
     */
    private function recoveryStepFor(Session $session): ?array
    {
        if (!$this->hasSignInSurface()) {
            return null;
        }

        $identifier = $this->sessionRecoveryAddress($session->token);
        if ($identifier === null) {
            return null;
        }

        $step = AuthFlowStep::CODE;
        foreach (Hilos::$rt?->hilosRecoveryWaiters->forSessionToken($session->token) ?? [] as $parked) {
            if ($parked->codeAccepted) {
                $step = AuthFlowStep::SET_PASSWORD;
                break;
            }
        }

        if (!new PasswordRecoveryService()->hasLiveCode($identifier)) {
            return null;
        }

        $expiresAt = new VerificationService()->activeExpiresAt(VerificationType::PASSWORD_RESET, $identifier);
        if ($expiresAt === null) {
            // The live-code check and this read are two queries, and a challenge that
            // died between them leaves nothing to count down to. Telling the session it
            // stands on no step is the same answer a dead code gets one line above.
            return null;
        }

        $node = [
            HandshakeResponseSignalData::identifier => $identifier,
            HandshakeResponseSignalData::kind => IdentifierDetection::KIND_EMAIL,
            HandshakeResponseSignalData::intent => AuthFlowIntent::RECOVERY,
            HandshakeResponseSignalData::step => $step,
            HandshakeResponseSignalData::channel => null,
            HandshakeResponseSignalData::expiresAt => $expiresAt,
            HandshakeResponseSignalData::code => null,
            HandshakeResponseSignalData::message => null,
        ];
        if ($step === AuthFlowStep::CODE) {
            $node[HandshakeResponseSignalData::resendAt] = new VerificationService()->resendAllowedAt(
                VerificationType::PASSWORD_RESET,
                $identifier,
            );
        }

        return $node;
    }

    /**
     * The one address a session recovers, or null when it recovers none (HIL-2562).
     *
     * A session recovers one address at a time: the rows of an address it leaves are released
     * when it moves ({@see self::leaveRecoveryAddress()}), so every row it still has names the
     * same address and the first one answers for all. The runtime is read null-safe because the
     * handshake reaches here too, where a project without recovery may carry no runtime.
     *
     * @param string $sessionToken Session token whose recovery address is wanted
     * @return ?string Address the session's recovery rows name, or null when it has no row
     * @throws HilosException When the runtime read fails
     */
    private function sessionRecoveryAddress(string $sessionToken): ?string
    {
        return (Hilos::$rt?->hilosRecoveryWaiters->forSessionToken($sessionToken) ?? [])[0]->identifier ?? null;
    }

    /**
     * Parks a connection on the auth step its session left unfinished (HIL-486, HIL-648).
     *
     * The runtime waiter list stops being state of its own and becomes a projection
     * of the durable wait: a socket that opens into a session with a wait joins the
     * converge broadcast without having submitted anything itself. That is what makes
     * a second tab react as though the code had been typed in it - which the flow
     * requires, and which no amount of per-connection memory could give it, because
     * the connection asking is new.
     *
     * Recovery is parked for the same reason and by the same existing actions: a fresh
     * tab told which step it stands on would otherwise stand there deaf, and never hear
     * that the password was already changed from another device - converge travels the
     * parked rows. Its grant is copied along with it, because the step the tab was just
     * told is exactly the step its row has to buy; {@see RecoveryWaitersActions::acceptCodeForSession()}
     * is idempotent and grants the address the session already proved.
     *
     * Both flows are parked rather than the one that won the response: which step is
     * SHOWN is a question about now, and which broadcasts a connection belongs to is a
     * question about what it must not miss.
     *
     * Registration is parked only behind a LIVE HOLD of this session (HIL-833). The wait on
     * the row stopped meaning "still racing" when the losers were allowed to keep it: a
     * browser that lost the address earlier still remembers which address it was, and parking
     * it on that name would join it to the next stranger's registration of the same address
     * and roll its surface back on somebody else's news. The hold is the record that says a
     * browser is still in the race, so it is the one asked.
     *
     * Called by the project's handshake handler, which is the only place holding both
     * the accept key and the moment: the response builder above is also used for
     * broadcasts to sockets that are already parked or deliberately are not.
     *
     * @param string $acceptKey Accept key of the connection that just handshook
     * @param ?Session $session Session the connection resolved to, or null when it has none
     * @throws HilosException When the runtime read, a reservation or verification query, or the runtime write fails
     */
    private function parkPendingAuthStep(string $acceptKey, ?Session $session): void
    {
        if ($session === null) {
            return;
        }

        $recovery = $this->recoveryStepFor($session);
        if ($recovery !== null) {
            $recovered = $recovery[HandshakeResponseSignalData::identifier];
            Hilos::$rt?->hilosRecoveryWaiters->actions->park($acceptKey, $recovered, $session->token);
            if ($recovery[HandshakeResponseSignalData::step] === AuthFlowStep::SET_PASSWORD) {
                Hilos::$rt?->hilosRecoveryWaiters->actions->acceptCodeForSession($session->token, $recovered);
            }
        }

        $identifier = $session->pendingRegistrationIdentifier;
        if ($identifier === null || new RegistrationReservationService()->findActiveForSession($session->token) === null) {
            return;
        }

        Hilos::$rt?->hilosRegistrationWaiters->actions->park($acceptKey, $identifier, $session->token);
    }

    /**
     * Returns the accept keys of the live connections belonging to a session token.
     *
     * Framework-owned since HIL-509: the connection rows stand on a framework base
     * whose session stage carries the token, so the registry is found by type
     * rather than named by the project. A project whose connections do not reach
     * that stage — or which keeps none — has no connections to re-point, and gets
     * the empty list that says exactly that.
     *
     * The registry is not the whole answer (HIL-3030): a tab whose handshake was accepted
     * has no row until the project applies its first frame and the row travels back. Such
     * tabs are added from this library's own memory, behind the registered ones. Where the
     * two disagree the memory wins, because it holds the token the tab was told last: a row
     * still on an earlier token is not listed under it.
     *
     * @param string $sessionToken Session cookie token
     * @return list<string> Accept keys of the token's live connections (empty for an unknown token)
     */
    private function sessionConnectionKeys(string $sessionToken): array
    {
        $connections = Hilos::$rt?->sessionConnectionsSource();
        if ($connections === null) {
            return [];
        }

        $now = microtime(true);
        $acceptKeys = [];
        foreach (array_keys($connections->findAllBySessionToken($sessionToken)) as $acceptKey) {
            $tab = $this->connectingTabs()->find($acceptKey, $now);
            if ($tab === null || $tab->sessionToken === $sessionToken) {
                $acceptKeys[] = $acceptKey;
            }
        }

        return array_values(array_unique([...$acceptKeys, ...$this->connectingTabs()->acceptKeysOf($sessionToken, $now)]));
    }

    /**
     * Resolves the operator's session through the handshake door, preserving expiry rotation.
     * An existing person is flagged by their agent; an anonymous session asks the users library
     * to create an administrator. Each answer finishes the bind and the parked command.
     *
     * The lookup by token stays in front of the door: the door mints an anonymous session for a
     * token it does not know, so without the lookup an operator's typo would create both a session
     * and an account.
     *
     * The block flag is deliberately not consulted: it judges a browser presenting a cookie by
     * itself, while this is an operator naming a session on purpose, and whoever reaches this
     * socket can already grant any user id.
     *
     * @param CommandRequestDTO $data Command request carrying the session cookie token
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function handleAdminCreateCommand(CommandRequestDTO $data): void
    {
        // The command socket authenticates nobody, so the payload is whatever was typed at
        // it; an absent token is refused by the shape check on the very next line.
        // external-boundary: an operator's command line, refused a line below
        $sessionToken = (string)($data->payload[AdminCommandConstants::FIELD_SESSION_TOKEN] ?? '');

        $request = null;
        $ask = null;
        try {
            SessionToken::ensureValid($sessionToken);
            $session = Hilos::$db->sessions->findByToken($sessionToken);
            if ($session === null) {
                $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'No session for that token'));

                return;
            }

            // What the row carried BEFORE the door, which is the only thing that tells an
            // expiry drop from a session that was anonymous all along.
            $userIdBeforeDoor = $session->userId;
            $session = $this->resolveSession($sessionToken, cookieReplaceable: false, atHandshake: false)->session;

            // The door unbinds a user for exactly one reason - the expiry - so the two reads
            // around it name it without repeating the TTL comparison that lives inside.
            $expired = $userIdBeforeDoor !== null && $session->userId === null;
            if ($session->userId !== null) {
                AddressablePerson::require($session->userId);
                $request = new UserAdminCommandSignalData(
                    userId: $session->userId,
                    admin: true,
                    replySignal: HilosSignalConstants::HILOS_USER_ADMIN_COMMAND_DONE,
                    correlationId: $data->correlationId,
                    command: $data->command,
                    sessionToken: $session->token,
                    expired: $expired,
                );
            } else {
                if ($this->adminCreateWaits()->isWaiting($session->token)) {
                    $this->replyToCommand(CommandReplyDTO::error(
                        $data->correlationId,
                        'An administrator is already being created for this session',
                    ));

                    return;
                }
                $ask = new UserAdminCreateSignalData($data->correlationId, $session->token, $expired, $data->commandAttemptId);
            }
        } catch (WiringRefusal $refusal) {
            // Answered rather than raised: the command socket parks its caller until a reply
            // arrives ({@see self::onSignalCommand()}), so a throw would hang the operator at
            // their prompt. What the reply says is the difference - the wiring, not the session,
            // so nobody goes looking for a token that was never read.
            $this->logAgentError("Admin create could not read the sessions here: {$refusal->getMessage()}");
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                'This process does not read the sessions collection: ' . $refusal->getMessage(),
            ));

            return;
        } catch (Throwable $e) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $e->getMessage()));

            return;
        }

        if ($request !== null) {
            $this->sendToAgent(HilosSignalConstants::HILOS_USER_ADMIN_COMMAND, $request, $data->commandAttemptId);

            return;
        }

        if ($ask !== null) {
            $this->adminCreateWaits()->park($ask, microtime(true));
            $this->sendToAgent(HilosSignalConstants::HILOS_USER_ADMIN_CREATE, $ask, $data->commandAttemptId);
        }
    }

    /**
     * @param UserAdminCreateDoneSignalData $done Users library's creation outcome
     * @param ?string $attemptId Master-issued parking identity for this continuation
     * @throws InvalidArgumentException When the command correlation id is empty
     */
    private function finishAdminCreate(UserAdminCreateDoneSignalData $done, ?string $attemptId): void
    {
        $ask = $done->request;
        $waiting = $this->adminCreateWaits()->settle($ask, $attemptId) !== null;
        if ($done->userId === null) {
            if ($waiting) {
                $this->replyToCommand(CommandReplyDTO::error($ask->correlationId, $done->errorDetail ?? $done->error)->forAttempt($attemptId));
            } else {
                $this->logAgentError('Late administrator creation refusal: ' . ($done->errorDetail ?? $done->error));
            }

            return;
        }

        try {
            $session = Hilos::$db->sessions->findByToken($ask->sessionToken);
            if ($session === null || $session->userId !== null) {
                $message = $session === null
                    ? "User #{$done->userId} was created as an administrator, but the session no longer exists"
                    : "User #{$done->userId} was created as an administrator,"
                        . ' but the session was signed in meanwhile and stays as it is';
                if ($waiting) {
                    $this->replyToCommand(CommandReplyDTO::error($ask->correlationId, $message)->forAttempt($attemptId));
                } else {
                    $this->logAgentError($message);
                }

                return;
            }
            $this->authenticateSession($ask->sessionToken, $done->userId, null, announceSignIn: false);
        } catch (WiringRefusal $refusal) {
            $this->logAgentError("Admin create could not read the sessions here: {$refusal->getMessage()}");
            if ($waiting) {
                $this->replyToCommand(CommandReplyDTO::error(
                    $ask->correlationId,
                    'This process does not read the sessions collection: ' . $refusal->getMessage(),
                )->forAttempt($attemptId));
            }

            return;
        } catch (Throwable $e) {
            if ($waiting) {
                $this->replyToCommand(CommandReplyDTO::error($ask->correlationId, $e->getMessage())->forAttempt($attemptId));
            } else {
                $this->logAgentError('Late administrator creation could not bind the session: ' . $e->getMessage());
            }

            return;
        }

        if ($waiting) {
            $this->replyToCommand(CommandReplyDTO::ok($ask->correlationId, [
                AdminCommandConstants::FIELD_USER_ID => $done->userId,
                AdminCommandConstants::FIELD_ADMIN => true,
                AdminCommandConstants::FIELD_CREATED => true,
                AdminCommandConstants::FIELD_EXPIRED => $ask->expired,
            ])->forAttempt($attemptId));
        } else {
            $this->logAgentWarning("User #{$done->userId} was created as an administrator and bound after the command timed out");
        }
    }

    /**
     * @param float $now Current time in seconds; tests can bring the deadline forward
     * @throws InvalidArgumentException When a parked command's correlation id is empty
     */
    protected function sweepAdminCreates(float $now): void
    {
        foreach ($this->adminCreateWaits()->expired($now) as $ask) {
            $seconds = (int)CommandChannelWindows::AGENT_WAIT_SECONDS;
            $this->replyToCommand(CommandReplyDTO::error(
                $ask->correlationId,
                "The users library did not answer within {$seconds}s, so the session was not bound; run the command again",
            )->forAttempt($ask->commandAttemptId));
        }
    }

    /** @return AdminCreateWaits Parked commands private to this holder process */
    private function adminCreateWaits(): AdminCreateWaits
    {
        return $this->adminCreateWaits ??= new AdminCreateWaits();
    }

    /**
     * Answers every parked force-purge command whose deadline passed with the stage its erasure
     * reached now; each command gets exactly one answer, here or when its erasure ends.
     *
     * @param float $now Current time in seconds; tests can bring the deadline forward
     * @throws InvalidArgumentException When a parked command's correlation id is empty
     */
    protected function sweepForcePurges(float $now): void
    {
        foreach ($this->forcePurgeWaits()->expired($now) as [$correlationId, $operationId, $attemptId]) {
            try {
                $operation = Hilos::$db->accountOperations[$operationId] ?? null;
                $reply = $operation === null
                    ? CommandReplyDTO::error($correlationId, "The erasure operation {$operationId} no longer exists")
                    : ForcePurgeReply::of($correlationId, $operation);
            } catch (WiringRefusal $refusal) {
                $this->logAgentError("Force purge could not read its erasure here: {$refusal->getMessage()}");
                $reply = CommandReplyDTO::error($correlationId, $refusal->getMessage());
            } catch (Throwable $e) {
                $reply = CommandReplyDTO::error($correlationId, $e->getMessage());
            }
            $this->replyToAccountOperationWait($reply, $attemptId);
        }
    }

    /**
     * Answers every parked merge command whose deadline passed with the merge as it stands now.
     * Each command gets exactly one answer, here or when its merge ends. An open merge, including
     * a refusal that has not finished releasing, is still an ok snapshot without a summary.
     *
     * @param float $now Current time in seconds; tests can bring the deadline forward
     * @throws InvalidArgumentException When a parked command's correlation id is empty
     */
    protected function sweepAccountMergeCommands(float $now): void
    {
        foreach ($this->accountMergeCommandWaits()->expired($now) as [$correlationId, $operationId, $attemptId]) {
            try {
                $operation = Hilos::$db->accountOperations->fresh($operationId);
                $reply = $operation === null
                    ? CommandReplyDTO::error($correlationId, "The merge operation {$operationId} no longer exists.")
                    : AccountMergeCommandReply::of($correlationId, $operation);
            } catch (WiringRefusal $refusal) {
                $this->logAgentError("Account merge command could not read its merge here: {$refusal->getMessage()}");
                $reply = CommandReplyDTO::error($correlationId, $refusal->getMessage());
            } catch (Throwable $failure) {
                $reply = CommandReplyDTO::error($correlationId, $failure->getMessage());
            }
            $this->replyToAccountOperationWait($reply, $attemptId);
        }
    }

    /**
     * Answers the commands parked on this erasure once it has ended; an open one keeps them parked.
     * Reads nothing while no command watches the erasure.
     *
     * @param int $operationId Erasure the coordinator just moved
     * @throws InvalidArgumentException When a parked command's correlation id is empty
     */
    private function settleForcePurges(int $operationId): void
    {
        if (!$this->forcePurgeWaits()->isWaitingOn($operationId)) {
            return;
        }
        try {
            $operation = Hilos::$db->accountOperations[$operationId];
            if ($operation->finishedAt === null) {
                return;
            }
        } catch (WiringRefusal $refusal) {
            $this->logAgentError("Force purge could not read its erasure here: {$refusal->getMessage()}");
            foreach ($this->forcePurgeWaits()->settle($operationId) as [$correlationId, $attemptId]) {
                $this->replyToAccountOperationWait(CommandReplyDTO::error($correlationId, $refusal->getMessage()), $attemptId);
            }

            return;
        } catch (Throwable $e) {
            foreach ($this->forcePurgeWaits()->settle($operationId) as [$correlationId, $attemptId]) {
                $this->replyToAccountOperationWait(CommandReplyDTO::error($correlationId, $e->getMessage()), $attemptId);
            }

            return;
        }
        foreach ($this->forcePurgeWaits()->settle($operationId) as [$correlationId, $attemptId]) {
            try {
                $reply = ForcePurgeReply::of($correlationId, $operation);
            } catch (Throwable $e) {
                $reply = CommandReplyDTO::error($correlationId, $e->getMessage());
            }
            $this->replyToAccountOperationWait($reply, $attemptId);
        }
    }

    /**
     * Answers the commands parked on this merge once it has a saved end.
     * Reads nothing while no command watches the merge. An open merge, including a refusal
     * whose outcome is still unset, stays parked. A read failure is one error for each waiter.
     *
     * @param int $operationId Merge the coordinator just moved
     * @throws InvalidArgumentException When a parked command's correlation id is empty
     */
    private function settleAccountMergeCommands(int $operationId): void
    {
        if (!$this->accountMergeCommandWaits()->isWaitingOn($operationId)) {
            return;
        }
        try {
            $progress = AccountMergeProgressResolver::forOperation($operationId);
            if ($progress !== null && $progress->outcome === null) {
                return;
            }
            $operation = $progress === null ? null : Hilos::$db->accountOperations->fresh($operationId);
        } catch (WiringRefusal $refusal) {
            $this->logAgentError("Account merge command could not read its merge here: {$refusal->getMessage()}");
            foreach ($this->accountMergeCommandWaits()->settle($operationId) as [$correlationId, $attemptId]) {
                $this->replyToAccountOperationWait(CommandReplyDTO::error($correlationId, $refusal->getMessage()), $attemptId);
            }

            return;
        } catch (Throwable $failure) {
            foreach ($this->accountMergeCommandWaits()->settle($operationId) as [$correlationId, $attemptId]) {
                $this->replyToAccountOperationWait(CommandReplyDTO::error($correlationId, $failure->getMessage()), $attemptId);
            }

            return;
        }
        foreach ($this->accountMergeCommandWaits()->settle($operationId) as [$correlationId, $attemptId]) {
            try {
                $reply = $operation === null
                    ? CommandReplyDTO::error($correlationId, "The merge operation {$operationId} no longer exists.")
                    : AccountMergeCommandReply::of($correlationId, $operation);
            } catch (Throwable $failure) {
                $reply = CommandReplyDTO::error($correlationId, $failure->getMessage());
            }
            $this->replyToAccountOperationWait($reply, $attemptId);
        }
    }

    /**
     * @param CommandReplyDTO $reply End or deadline snapshot for an already released wait
     * @param ?string $attemptId Original socket attempt, absent for a direct command
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function replyToAccountOperationWait(CommandReplyDTO $reply, ?string $attemptId): void
    {
        if ($attemptId !== null) {
            $this->replyToCommand($reply->forAttempt($attemptId));
            return;
        }
        $previous = $this->exchangeActiveCommand(null);
        try {
            $this->replyToCommand($reply);
        } finally {
            $this->exchangeActiveCommand($previous);
        }
    }

    /** @return ForcePurgeWaits Parked force-purge commands private to this holder process */
    private function forcePurgeWaits(): ForcePurgeWaits
    {
        return $this->forcePurgeWaits ??= new ForcePurgeWaits();
    }

    /** @return AccountMergeCommandWaits Parked merge commands private to this holder process */
    private function accountMergeCommandWaits(): AccountMergeCommandWaits
    {
        return $this->accountMergeCommandWaits ??= new AccountMergeCommandWaits();
    }

    /**
     * Writes one user's admin flag and tells that user's open tabs - the agent half of
     * {@see CliCommands::ADMIN_GRANT} and {@see CliCommands::ADMIN_REVOKE} (HIL-553).
     *
     * Both wire names land here and the flag comes from the payload rather than from the
     * command name, so the two commands are one handler: grant and revoke differ in nothing
     * but the boolean, and a second copy of the lookup would be a second place to get it
     * wrong.
     *
     * The write is the person's agent's (HIL-1404), where an unknown or merged user is refused;
     * this library checks the last administrator first and answers on the agent's answer
     * ({@see self::finishAdminCommand()}). Any failure - an unknown user, a merged one, a
     * database error - becomes one error reply, because a CLI parked on the command socket must
     * learn the outcome rather than time out.
     *
     * The ANNOUNCEMENT is not the write's, and that is what the move to this library
     * bought (HIL-729): a flag written in silence reaches the browser only on the next
     * reload, and until then a fresh administrator is shown no way in. Saying it out loud
     * needs the person's sockets and the session behind each of them, which is exactly what
     * this library holds - so the flag is followed by one state frame per unexpired session, the
     * same frame every other ending of a session travels on. The shared connection owner
     * ({@see AbstractSessionConnectionsAgent}) re-sends the identity from it and re-asks the
     * open pages the access question ({@see PageAccessReassessment}), once per frame, as it
     * already does for a sign-in.
     *
     * That announcement can no longer eat the reply (HIL-849). It used to stand outside any
     * try with the ok reply behind it, so a failure in it left the operator with a written
     * flag and no answer at all, until his CLI gave up waiting. It now hands back what it
     * managed to do, and the reply stays ok - the write really did happen, and calling it an
     * error would be the more misleading of the two lies - carrying the announcement's
     * outcome as three keys of its own, and it runs only once the agent answered that the flag
     * is written.
     *
     * @param CommandRequestDTO $data Command request carrying the target user id and admin flag
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function handleAdminGrantCommand(CommandRequestDTO $data): void
    {
        // The command socket authenticates nobody, so the payload is whatever was typed at
        // it; a missing id must not fall through to a user id of 0.
        // external-boundary: an operator's command line, refused a line below
        $userId = $data->payload[AdminCommandConstants::FIELD_USER_ID] ?? null;
        if (!is_int($userId) || $userId <= 0) {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                'Admin grant needs a positive userId',
            ));

            return;
        }

        // external-boundary: an operator's command line; absent reads as a revoke, which is
        // the safe half of the pair to default to
        $admin = (bool)($data->payload[AdminCommandConstants::FIELD_ADMIN] ?? false);

        try {
            if (!$admin) {
                $this->refuseLastAdministrator($userId, self::LAST_ADMINISTRATOR_REVOKE_MESSAGE);
            }
            AddressablePerson::require($userId);
            $request = new UserAdminCommandSignalData(
                userId: $userId,
                admin: $admin,
                replySignal: HilosSignalConstants::HILOS_USER_ADMIN_COMMAND_DONE,
                correlationId: $data->correlationId,
                command: $data->command,
                sessionToken: null,
                expired: false,
            );
        } catch (Throwable $e) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $e->getMessage()));

            return;
        }

        if (!$admin) {
            $this->adminRemovalsInFlight[$userId] = true;
        }
        $this->sendToAgent(HilosSignalConstants::HILOS_USER_ADMIN_COMMAND, $request, $data->commandAttemptId);
    }

    /**
     * Finishes an operator's admin command once the person's agent answered (HIL-1404).
     *
     * A refusal is the command's error, in the words the write raised. A create command binds its
     * session to the person if it still exists. Once that path succeeds, the person is told of
     * the rights change across their sessions, just as on a grant or revoke.
     *
     * @param UserAdminCommandDoneSignalData $done The agent's answer, carrying the request back
     * @param ?string $attemptId Master-issued parking identity for this continuation
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function finishAdminCommand(UserAdminCommandDoneSignalData $done, ?string $attemptId): void
    {
        $request = $done->request;
        unset($this->adminRemovalsInFlight[$request->userId]);
        if ($done->error !== null) {
            $this->replyToCommand(CommandReplyDTO::error($request->correlationId, $done->errorDetail ?? $done->error)->forAttempt($attemptId));

            return;
        }

        // The bind carries the rights change for the named session if it still exists.
        if ($request->sessionToken !== null) {
            try {
                $this->authenticateSession($request->sessionToken, $request->userId, null, reassessUserPages: true);
            } catch (WiringRefusal $refusal) {
                $this->logAgentError("Admin create could not read the sessions here: {$refusal->getMessage()}");
                $this->replyToCommand(CommandReplyDTO::error(
                    $request->correlationId,
                    'This process does not read the sessions collection: ' . $refusal->getMessage(),
                )->forAttempt($attemptId));

                return;
            } catch (Throwable $e) {
                $this->replyToCommand(CommandReplyDTO::error($request->correlationId, $e->getMessage())->forAttempt($attemptId));

                return;
            }

            $this->announceAdminGrant($request->userId, exceptSessionToken: $request->sessionToken);

            $this->replyToCommand(CommandReplyDTO::ok($request->correlationId, [
                AdminCommandConstants::FIELD_USER_ID => $request->userId,
                AdminCommandConstants::FIELD_ADMIN => true,
                AdminCommandConstants::FIELD_CREATED => false,
                AdminCommandConstants::FIELD_EXPIRED => $request->expired,
            ])->forAttempt($attemptId));

            return;
        }

        $announcement = $this->announceAdminGrant($request->userId);

        $this->replyToCommand(CommandReplyDTO::ok($request->correlationId, [
            AdminCommandConstants::FIELD_USER_ID => $request->userId,
            AdminCommandConstants::FIELD_ADMIN => $request->admin,
            AdminCommandConstants::FIELD_ANNOUNCED => $announcement->error === null,
            AdminCommandConstants::FIELD_ANNOUNCED_SESSIONS => $announcement->sessions,
            AdminCommandConstants::FIELD_ANNOUNCE_ERROR => $announcement->error,
        ])->forAttempt($attemptId));
    }

    /**
     * Restates every unexpired session of one user, so their open tabs learn the flag changed.
     *
     * A restatement rather than a change: the frame carries the session as it is now, and
     * the shared connection owner on the other end re-sends the identity and re-decides the
     * pages from it. Nothing about the session itself moved, which is why no rotation is named and
     * no action is answered - what the frame does carry is the ack the session is holding,
     * because a response that left it out would clear an announcement the person has not read
     * yet (HIL-422). Since HIL-875 that ack is a field of the session row, so the row behind
     * each token is read here for that field. A process that answers this command without
     * a session table to read states no mark, which is the only answer it has.
     *
     * The connection copy names the known tabs first and supplies the session and tab counts.
     * Every unexpired session row then gets a frame too, even when that copy names no sockets:
     * the project resolves the session's sockets through its own register, where a replacement
     * socket may already be present before this copy learns of it. A dormant session costs one
     * frame; a project with no sockets for it returns before identity work or a page sweep.
     *
     * The registration step is null throughout, and truthfully so: the frame reaches sockets
     * that carry a signed-in person, and signing in is what releases that step.
     *
     * Nothing here throws, and that is the point (HIL-849): the flag is already written by the
     * time this runs, so a failure to say it out loud must not swallow the operator's reply.
     * The whole pass is caught instead and reported as a result - a count of what got through
     * plus the reason it stopped - which an exception could not carry. The catch stands
     * OUTSIDE the loop because a failure on this path is a failure of the runtime or of the
     * signal router rather than of one session, so carrying on would meet it again once per
     * tab and write the log line as many times, for the same one answer to the operator.
     *
     * An empty connection copy is not a failure: the counts stay zero even when a session
     * frame reaches a socket only the project knows, and the reason stays null.
     *
     * @param int $userId User whose sessions are restated
     * @param ?string $exceptSessionToken Token handled by the create bind, even if it has since rotated
     * @return AdminGrantAnnouncement Sessions and tabs visible in the connection copy, and any failure reason
     */
    private function announceAdminGrant(int $userId, ?string $exceptSessionToken = null): AdminGrantAnnouncement
    {
        return $this->restateSessionsOf($userId, reassessUserPages: true, exceptSessionToken: $exceptSessionToken);
    }

    /**
     * Restates known open sessions and all unexpired stored sessions after a change to the person.
     *
     * @param int $userId Person whose sessions need fresh state
     * @param bool $reassessUserPages Whether the person's rights were written and open pages need a fresh verdict
     * @param ?string $exceptSessionToken Session token already handled by the caller
     * @return AdminGrantAnnouncement Sessions and tabs visible in the connection copy, and any failure reason
     */
    private function restateSessionsOf(
        int $userId,
        bool $reassessUserPages = false,
        ?string $exceptSessionToken = null,
    ): AdminGrantAnnouncement {
        $connections = Hilos::$rt?->sessionConnectionsSource();
        if ($connections === null) {
            return new AdminGrantAnnouncement(0, null, 0);
        }

        $sessions = 0;
        $tabs = 0;

        try {
            $keysByToken = [];
            foreach ($connections->findByUser($userId) as $acceptKey => $connection) {
                $sessionToken = $connection->sessionToken;
                if ($sessionToken !== null) {
                    $keysByToken[$sessionToken][] = $acceptKey;
                }
            }

            foreach (Hilos::$db?->sessions->findByUserId($userId) ?? [] as $session) {
                if ($session->expiresAt === null || $session->expiresAt > TimeHelper::nowMs()) {
                    $keysByToken[$session->token] ??= [];
                }
            }

            foreach ($keysByToken as $sessionToken => $acceptKeys) {
                if ($sessionToken === $exceptSessionToken) {
                    continue;
                }

                $session = Hilos::$db?->sessions->findByToken((string)$sessionToken);
                $this->publishSessionState(new SessionStateSignalData(
                    sessionToken: (string)$sessionToken,
                    sessionId: $session?->id,
                    userId: $userId,
                    acceptKeys: $acceptKeys,
                    pendingAck: $session === null ? null : $this->sessionPendingAck($session),
                    reassessUserPages: $reassessUserPages,
                ));
                if ($acceptKeys !== []) {
                    $sessions++;
                    $tabs += count($acceptKeys);
                }
            }
        } catch (WiringRefusal $refusal) {
            // Told apart and written down as its own thing, then reported like any other reason:
            // the caller answers a parked CLI with this announcement, so there is nowhere to
            // raise it to. The line is what says this process was never going to announce.
            $this->logAgentError("Session restate for user #{$userId} cannot be announced here: {$refusal->getMessage()}");

            return new AdminGrantAnnouncement($sessions, $refusal->getMessage(), $tabs);
        } catch (Throwable $e) {
            $this->logAgentError("Session restate for user #{$userId} was not announced: {$e->getMessage()}");

            return new AdminGrantAnnouncement($sessions, $e->getMessage(), $tabs);
        }

        return new AdminGrantAnnouncement($sessions, null, $tabs);
    }

    /**
     * Restates the sessions of the tabs the i18n library names, after a reference switch moved their language or region.
     *
     * One frame goes per session, not per tab: a session's state reaches every tab of that session anyway, and the
     * project adds the sockets this copy does not list yet ({@see HilosSessionConnections::acceptKeysForSessionFrame()}).
     * The ask names tabs and not tokens, so that a session token never leaves for the reference library, and so that
     * a tab whose token rotated meanwhile is read here as it stands now. No action is answered.
     *
     * Nothing is thrown: the signal expects no reply, so a failure has nowhere to be raised to and is only logged.
     *
     * @param list<string> $acceptKeys Tabs whose sessions are restated
     */
    private function restateSessionsOfTabs(array $acceptKeys): void
    {
        $connections = Hilos::$rt?->sessionConnectionsSource();
        if ($connections === null) {
            return;
        }

        try {
            $sessionTokens = [];
            foreach ($acceptKeys as $acceptKey) {
                $sessionToken = $connections->get($acceptKey)?->sessionToken;
                if ($sessionToken !== null && $sessionToken !== '') {
                    $sessionTokens[$sessionToken] = $sessionToken;
                }
            }

            foreach ($sessionTokens as $sessionToken) {
                $session = Hilos::$db->sessions->findByToken($sessionToken);
                if ($session === null) {
                    continue;
                }
                $sessionKeys = $this->sessionConnectionKeys($sessionToken);
                if ($sessionKeys === []) {
                    continue;
                }
                $this->publishSessionState(new SessionStateSignalData(
                    sessionToken: $sessionToken,
                    sessionId: $session->id,
                    userId: $session->userId,
                    acceptKeys: $sessionKeys,
                    pendingAck: $this->sessionPendingAck($session),
                    pendingAuthStep: $this->pendingAuthStepFor($session),
                ));
            }
        } catch (WiringRefusal $refusal) {
            $this->logAgentError("Session restate for tabs cannot be announced here: {$refusal->getMessage()}");
        } catch (Throwable $e) {
            $this->logAgentError("Session restate for tabs was not announced: {$e->getMessage()}");
        }
    }

    /**
     * Resolves a browser or operator's session token to a live session row.
     *
     * Finds the session for the daemon-carried cookie token, creating an anonymous
     * one when the cookie is new. An authenticated session that has outlived its
     * expiry is downgraded to anonymous (the HIL-398 drop) before it is returned;
     * otherwise the session is touched to refresh its last-seen and expiry. A handshake
     * then registers the connection and emits its response through the project.
     *
     * A session whose person at the keyboard is blocked is marked with the account and
     * dropped to anonymous the same way (HIL-289), and a mark whose account has been
     * unblocked since gives the browser back to its person at a handshake (HIL-1188): signed in
     * on a new token whose ticket rides this frame, or held on the second-factor step. An operator,
     * or a mark that can give nothing back, only lowers it - all only in a project that enforces blocks.
     *
     * A presented cookie naming no row is replaced (HIL-1126). A handshake carrying a
     * ticket cookie is exempt: a lost or raced ticket must not trigger another rotation
     * and reconnect forever. Expiry and block keep the row on a new token; the ticket
     * travels on this connection's handshake frame, after its siblings learn they are guests.
     * Token or ticket mint failure keeps the old token and still removes the person.
     * An operator has no arriving socket: its expiry or block uses the remote sign-out
     * path, which hands a ticket to a live tab or rotates without one when none is alive.
     *
     * @param string $sessionToken Validated token presented by a browser or named by an operator
     * @param bool $cookieReplaceable Whether a presented session cookie may be replaced when its row is gone
     * @param bool $atHandshake Whether a connecting socket will carry the ticket in its handshake frame
     * @return HandshakeSession Resolved session and any ticket owed to the connecting socket
     * @throws InvalidFormatException When a new token is not a 32-character hex string
     * @throws DuplicateValueException When a concurrent create already claimed the token
     * @throws InvalidArgumentException When a state frame cannot be named
     * @throws HilosException On database or runtime failure
     */
    private function resolveSession(string $sessionToken, bool $cookieReplaceable, bool $atHandshake): HandshakeSession
    {
        $session = Hilos::$db->sessions->findByToken($sessionToken);
        if ($session === null) {
            if ($cookieReplaceable) {
                try {
                    $ticket = SessionRotationTicket::mint();
                    $fresh = $this->mintAnonymousSession();
                    Hilos::$ac?->renameBrowserSession($sessionToken, $fresh->token);
                    $this->logAgentInfo('session_cookie_replaced ' . json_encode([
                        'event' => 'session_cookie_replaced',
                        'session' => $fresh->id,
                    ]));
                    $this->registerRotation($ticket, $fresh->token, $this->sessionConnectionKeys($sessionToken));

                    return new HandshakeSession($fresh, $ticket);
                } catch (SessionTokenExhaustedException | RandomException $e) {
                    $this->logAgentError('Dead session cookie kept: ' . $e->getMessage());
                }
            }

            return new HandshakeSession(Hilos::$db->sessions->actions->createAnonymous($sessionToken), null);
        }

        $expiresAt = $session->expiresAt;
        if ($session->userId !== null
            && $expiresAt !== null
            && $expiresAt <= TimeHelper::nowMs()
        ) {
            // The cookie resolved to an authenticated session that has outlived its
            // expiry: drop it to anonymous before handing it back, then slide the row
            // the replacement cookie will name. Otherwise the sweep could delete the row
            // before this browser returns. A null expiry is open-ended.
            $this->logAgentInfo('session_expired ' . json_encode([
                'event' => 'session_expired',
                'session' => $session->id,
                'user' => $session->userId,
            ]));
            $resolved = $this->vacateSession($session, $sessionToken, $atHandshake);
            $resolved->session->actions->touch();

            return $resolved;
        }

        if ($this->enforcesAccountBlock()) {
            // The block door (HIL-289), taken the way the expiry above is: a sign-out reaches the
            // tabs of its own node only, so a tab held open elsewhere is caught when it comes back.
            // The person asked about is whoever is at the keyboard - an administrator taking over a
            // blocked account is not the blocked person, and a blocked administrator taking over
            // somebody else is.
            $atKeyboard = $session->userAtKeyboard();
            if ($atKeyboard !== null && isset(Hilos::$db->users[$atKeyboard]) && Hilos::$db->users[$atKeyboard]->block === true) {
                $session->actions->holdBlockedNotice($atKeyboard, true);
                $this->logAgentInfo('account_block_enforced ' . json_encode([
                    'event' => 'account_block_enforced',
                    'user' => $atKeyboard,
                    'sessions' => [$session->id],
                ]));
                $resolved = $this->vacateSession($session, $sessionToken, $atHandshake);
                $resolved->session->actions->touch();

                return $resolved;
            } elseif (
                $session->blockedUserId !== null
                && (!isset(Hilos::$db->users[$session->blockedUserId]) || Hilos::$db->users[$session->blockedUserId]->block !== true)
            ) {
                // The account was unblocked while this browser was away (HIL-1188). A handshake gives it
                // back to its person the way the unblock frame would have: in at once, or through the
                // second-factor step. An operator names the session to bind its own person right after,
                // so there the card is only lowered - as is a card that can give nothing back.
                $returning = $atHandshake ? $this->returningBlockedUserId($session) : null;
                if ($returning === null) {
                    $session->actions->releaseBlockedNotice();
                } else {
                    $verdict = $session->blockedSignedIn
                        ? SecondFactorGate::PASS
                        : $this->secondFactorVerdict($session, $returning);
                    if ($verdict === SecondFactorGate::PASS) {
                        return $this->returnAtHandshake($session, $sessionToken, $returning);
                    }

                    $session->actions->releaseBlockedNotice();
                    $this->holdSecondFactorWait($session, $returning, $verdict, null, null, null, null);
                    $this->logAccountBlockLifted($returning, [], [$session->id], []);
                }
            }
        }

        $session->actions->touch();

        return new HandshakeSession($session, null);
    }

    /**
     * Signs out a session found expired or blocked while resolving it. A handshake owes
     * its ticket to the connecting socket; an operator uses the remote sign-out path.
     * Both mints precede the write so their failure can still sign out on the old token.
     *
     * @param Session $session Authenticated session being resolved
     * @param string $sessionToken Token the browser or operator named
     * @param bool $atHandshake Whether a connecting socket will receive the ticket
     * @return HandshakeSession Anonymous session and any ticket owed to the connecting socket
     * @throws HilosException On database or runtime failure
     * @throws InvalidArgumentException When the state frame cannot be named
     */
    private function vacateSession(Session $session, string $sessionToken, bool $atHandshake): HandshakeSession
    {
        if (!$atHandshake) {
            $liveToken = $this->deauthenticateSession($sessionToken) ?? $sessionToken;

            return new HandshakeSession(Hilos::$db->sessions->findByToken($liveToken) ?? $session, null);
        }

        $liveKeys = $this->sessionConnectionKeys($sessionToken);
        $impersonatorId = $session->impersonatorUserId;
        $vacatedUserId = $session->userId;
        try {
            $ticket = SessionRotationTicket::mint();
            $newToken = $this->rotateSessionTokenAndUnbindUser($session);
        } catch (SessionTokenExhaustedException | RandomException $e) {
            $this->logAgentError('Sign-out kept the old session token: ' . $e->getMessage());
            $this->signOutInPlace($sessionToken);

            return new HandshakeSession(Hilos::$db->sessions->findByToken($sessionToken) ?? $session, null);
        }

        $this->forgetSessionToasts($sessionToken);
        $this->forgetProfileFlows($sessionToken);
        $this->forgetProfileNameChange($sessionToken);
        $this->dropCodeSendProgress($sessionToken);
        Hilos::$ac?->renameBrowserSession($sessionToken, $newToken);
        if ($impersonatorId !== null) {
            $this->logAgentInfo('impersonate_stop ' . json_encode([
                'event' => 'impersonate_stop',
                'admin' => $impersonatorId,
                'restoredUser' => null,
                'vacatedUser' => $vacatedUserId,
                'session' => $session->id,
            ]));
        }
        if ($liveKeys !== []) {
            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $newToken,
                sessionId: $session->id,
                userId: null,
                acceptKeys: $liveKeys,
                pendingAck: $this->sessionPendingAck($session),
            ));
        }
        $this->registerRotation($ticket, $newToken, $liveKeys);
        $this->recordSessionExit($session, $sessionToken, $impersonatorId, $vacatedUserId);

        return new HandshakeSession(Hilos::$db->sessions->findByToken($newToken) ?? $session, $ticket);
    }

    /**
     * Signs a browser whose block was lifted while it was away back in at its handshake (HIL-1188).
     *
     * The mirror of {@see vacateSession()}: the row moves onto a new token bound to the person, and
     * the ticket rides this connection's handshake frame - a second frame answering the same tab
     * would give it two states at once. The token rotates for the reason a sign-in rotates it
     * (HIL-582): the card may have been raised by a refused sign-in on a planted cookie. Live
     * siblings on the old token are dropped after the exchange and come back signed in; one still
     * without a connection row is answered as a guest first (HIL-3030). A failed mint keeps the
     * card and the old token - a sign-in on a token that was never rotated is not allowed - and the
     * next handshake tries again. A merged account leaves an anonymous session with no card to
     * return to.
     *
     * @param Session $session Anonymous session holding the card
     * @param string $sessionToken Token the browser presented
     * @param int $userId Person to sign back in
     * @return HandshakeSession Resolved session and the ticket owed if the account returned
     * @throws InvalidArgumentException When the throttle signal cannot be named
     * @throws HilosException On database or runtime failure
     */
    private function returnAtHandshake(Session $session, string $sessionToken, int $userId): HandshakeSession
    {
        $liveKeys = $this->sessionConnectionKeys($sessionToken);
        try {
            $ticket = SessionRotationTicket::mint();
            $newToken = $this->rotateSessionToken($session, $userId);
        } catch (AccountMergedSignInException) {
            $session->actions->releaseBlockedNotice();
            $session->actions->touch();

            return new HandshakeSession($session, null);
        } catch (SessionTokenExhaustedException | RandomException $e) {
            $this->logAgentError('Unblock kept the Access closed card at the handshake: ' . $e->getMessage());
            $session->actions->touch();

            return new HandshakeSession($session, null);
        }
        (new ThrottleGate())->reportAuthenticated($sessionToken);
        $this->logSignIn($session, $userId);

        $session->actions->releasePendingRegistration();
        $session->actions->releaseBlockedNotice();
        if ($session->pendingSecondFactorUserId !== null) {
            $session->actions->releasePendingSecondFactor();
        }
        Hilos::$ac?->renameBrowserSession($sessionToken, $newToken);
        Hilos::$ac?->identifyBrowserSessionUser($newToken, $userId);
        $this->registerRotation($ticket, $newToken, $liveKeys);
        $this->answerConnectingTabsAsGuests($sessionToken, $liveKeys);
        $this->logAccountBlockLifted($userId, [$session->id], [], []);
        $this->recordSessionPersonEvent($session, $newToken, $userId, AnalyticsPersonEvent::SIGN_IN);

        return new HandshakeSession(Hilos::$db->sessions->findByToken($newToken) ?? $session, $ticket);
    }

    /**
     * Authenticates a live session: rotates it onto a fresh token, binds it to a user,
     * authenticates the connection that initiated the login, and hands that connection
     * the ticket its browser trades for the new cookie.
     *
     * The upgrade seam login and register call to promote a session; the symmetric
     * downgrade is {@see deauthenticateSession()}. A no-op when the token has no
     * session row.
     *
     * Two things changed here in HIL-582, and both close the same session-fixation
     * attack. The token is ROTATED rather than kept, so a value someone planted in the
     * browser before the login stops naming this session the moment it succeeds; the
     * row itself is untouched, so its id, creation time, impersonator marker and
     * everything the analytics link to survive. And only the INITIATING connection is
     * authenticated, where every live connection of the session used to be: without
     * that, an attacker who had planted the cookie did not even need the cookie back -
     * opening a socket with the planted token beforehand and waiting was enough, since
     * the victim's login would have promoted his socket too. A tab of the old token that has
     * no connection row yet is answered as a guest of that token and dropped with the rest
     * (HIL-3030, {@see self::answerConnectingTabsAsGuests()}).
     *
     * The rotation is announced but not delivered here, and since HIL-710 not even sent
     * here: the row is registered by this library and the ticket rides the state frame to
     * the project, which hands it to the browser behind the identity. The new token then
     * reaches the browser through the master's Set-Cookie on the next handshake, traded for
     * that one-time ticket; see {@see SessionRotationTicket}.
     *
     * A caller with no initiating connection passes null and gets no rotation - there is
     * no channel to deliver the ticket on, and nothing to rotate away from, since a token
     * nobody was handed was never planted. That path keeps the old behavior whole: it
     * authenticates EVERY live connection of the session, a tab still waiting for its
     * connection row included, because without a rotation they all still belong to it, and
     * the impersonation CLI acting on somebody else's session must reach the tabs that
     * session actually has. The parameter is required so that saying "no initiator" is
     * deliberate: a silent default would put the hole back for every future caller that forgot.
     *
     * The ack a flow just earned is written on the session row and stated in the same step
     * (HIL-710, HIL-875). The write lands on a row this library owns, which is what lets it
     * happen here at all; what it must not do is travel by being read back, as it did before
     * HIL-710 - the caller marked sockets living in another process, and this frame, built
     * before that process had applied anything, would have answered with the ack of a moment
     * ago and stated it away. So one frame carries the identity and the sentence about it,
     * and the row behind it answers every tab this frame does not name.
     *
     * The access log gets its sign-in row here, once the session holds the person ({@see logSignIn()}).
     * The zone the browser named on its handshake goes to the person at the keyboard here too
     * (HIL-1582, {@see reportBrowserTimeZone()}), so a sign-in without a reconnect fills the memory.
     *
     * The person is told of the sign-in here too, once the writes commit (HIL-294,
     * {@see announceSignIn()}), and not in the access log, which the privacy text can switch
     * off. Told only of a sign-in: not of a takeover rebind or an impersonation, not of a session
     * that already held this person, not of an ending that created the account (`auth_registered`)
     * or recovered it (`auth_password_changed`), and not when the caller signs the browser in by
     * itself and says so with `$announceSignIn`.
     *
     * @param string $sessionToken Session cookie token to authenticate
     * @param int $userId Durable user id to bind the session to
     * @param ?string $initiatorAcceptKey Accept key of the connection that logged in, or null when there is none
     * @param ?string $ack Ack this ending earns (a {@see SessionAck} value), or null to restate what the sockets carry
     * @param ?string $requestId Request id of the action waiting on this ending, or null when nobody waits
     * @param ?string $action Action name the state frame answers, or null when it answers none
     * @param ?array<string, mixed> $outcome Reply the answer carries, or null for no domain reply
     * @param bool $recordPersonSignIn Whether this is a sign-in rather than a takeover rebind
     * @param bool $announceSignIn Whether the person is told of the sign-in; false when no person signed in -
     *     a new account an operator minted, a browser let back in after a block was lifted
     * @param bool $reassessUserPages Whether an admin command changed rights before this bind without rotation
     * @return ?string Token the session answers to now, or null when the token named no session
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws HilosException On database or runtime failure
     * @throws RandomException When the platform's secure random source refuses a mint
     * @throws SessionTokenExhaustedException When three minted tokens in a row were already taken
     */
    private function authenticateSession(
        string $sessionToken,
        int $userId,
        ?string $initiatorAcceptKey,
        ?string $ack = null,
        ?string $requestId = null,
        ?string $action = null,
        ?array $outcome = null,
        bool $recordPersonSignIn = true,
        bool $announceSignIn = true,
        bool $reassessUserPages = false,
    ): ?string {
        $session = Hilos::$db->sessions->findByToken($sessionToken);
        if ($session === null) {
            return null;
        }
        // Read before the bind below: a session that already held this person is not signed in now.
        $heldThisPerson = $session->userId === $userId;

        $rotated = $initiatorAcceptKey === null ? null : $this->rotateSessionToken($session, $userId);
        if ($rotated === null) {
            $session->actions->bindUser($userId);
        }
        $liveToken = $rotated ?? $sessionToken;
        // The throttle tracks attempts under the token the browser presented (HIL-420).
        (new ThrottleGate())->reportAuthenticated($sessionToken);
        $this->logSignIn($session, $userId);
        $this->reportBrowserTimeZone($session);

        // This session belongs to somebody now, so whatever registration it left
        // half-finished is over - by having just completed, or by having been abandoned
        // for a sign-in. Before HIL-612 this fell out by accident: the wait was keyed by
        // the token, and the rotation above orphaned it on a name nothing presented
        // again. The memory moved onto the row and now travels with it, so the release
        // has to be said out loud - and said HERE, above the state frame built below,
        // which would otherwise hand the freshly authenticated browser back the code
        // screen it just left.
        $session->actions->releasePendingRegistration();

        // A browser that gets a person back owes no card about the account it lost before (HIL-289).
        // Every way in passes here - a sign-in, an operator's command, a takeover - and none of
        // them is refused by the block of an account this session merely remembers.
        if ($session->blockedUserId !== null) {
            $session->actions->releaseBlockedNotice();
        }

        // A sign-in that waited on its second factor is through now, by the code that ended the
        // wait or by an operator who needs none (HIL-494). The sentence the wait was holding - the
        // password changed on the way here - is the one this ending owes, unless it earned its own.
        if ($session->pendingSecondFactorUserId !== null) {
            $ack ??= $session->pendingSecondFactorAck;
            $session->actions->releasePendingSecondFactor();
        }

        // The announcement this ending earned is written on the session before any frame
        // states it (HIL-875). The row owes it from here on, so a tab that is not on the frame
        // below - a sibling the rotation is about to drop, a device that reconnects a minute
        // later - is answered by the session rather than by a socket that no longer exists.
        if ($ack !== null) {
            $session->actions->holdPendingAck($ack);
        }

        if (
            $announceSignIn
            && $recordPersonSignIn
            && $session->impersonatorUserId === null
            && !$heldThisPerson
            && $ack !== SessionAck::REGISTERED
            && $ack !== SessionAck::PASSWORD_CHANGED
        ) {
            $this->announceSignIn($session, $userId);
        }

        if ($rotated !== null) {
            // Analytics names a browser session by the token, not by the session row, so
            // the rotation has to be told - exactly as the runtime connection rows are.
            // Without it the visit before the login stays under a token nobody presents
            // again, and the identify below opens a second session for the same person.
            Hilos::$ac?->renameBrowserSession($sessionToken, $rotated);
        }
        Hilos::$ac?->identifyBrowserSessionUser($liveToken, $userId);

        if ($rotated === null) {
            // Nothing was rotated, so the session still answers to the token every one of
            // its connections named, and every one of them still belongs to it. Re-point
            // them all, exactly as this seam always did: the caller with no initiator is
            // acting on somebody else's session (the impersonation CLI), and the tabs of
            // that session have to learn who they are now.
            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $sessionToken,
                sessionId: $session->id,
                userId: $userId,
                acceptKeys: $this->sessionConnectionKeys($sessionToken),
                pendingAck: $ack ?? $this->sessionPendingAck($session),
                pendingAuthStep: $this->pendingAuthStepFor($session),
                requestId: $requestId,
                action: $action,
                outcome: $outcome,
                reassessUserPages: $reassessUserPages,
            ));
            if ($recordPersonSignIn) {
                $this->recordSessionPersonEvent($session, $liveToken, $userId, AnalyticsPersonEvent::SIGN_IN);
            }

            return $liveToken;
        }

        // The session's other connections are left anonymous on purpose: they are dropped
        // once the browser holds the new cookie, and they come back into the rotated
        // session by themselves. Authenticating them here is the second half of the attack
        // HIL-582 closes - a socket opened with a planted token would ride the victim's
        // login into her account. So the frame names the initiator alone, which is also
        // what makes it the rightful holder of the one-time ticket it carries.
        $keysToDrop = array_values(array_filter(
            $this->sessionConnectionKeys($sessionToken),
            static fn(string $acceptKey): bool => $acceptKey !== $initiatorAcceptKey,
        ));

        $this->publishSessionState(new SessionStateSignalData(
            sessionToken: $rotated,
            sessionId: $session->id,
            userId: $userId,
            acceptKeys: [$initiatorAcceptKey],
            pendingAck: $ack ?? $this->sessionPendingAck($session),
            pendingAuthStep: $this->pendingAuthStepFor($session),
            rotationTicket: $this->announceRotation($rotated, $keysToDrop),
            requestId: $requestId,
            action: $action,
            outcome: $outcome,
        ));
        // Behind the frame above: a project may apply a frame to every row of its token, and the row
        // of the tab signing in leaves the old token only by that tab's own frame.
        $this->answerConnectingTabsAsGuests($sessionToken, $keysToDrop);
        if ($recordPersonSignIn) {
            $this->recordSessionPersonEvent($session, $liveToken, $userId, AnalyticsPersonEvent::SIGN_IN);
        }

        return $liveToken;
    }

    /**
     * Writes the access log row for a session that just got its person (HIL-1174).
     *
     * Every way in reaches this - {@see authenticateSession()} and the return of a browser whose
     * block was lifted while it was away - so the log is written in one place for all of them,
     * with the address the session has at that moment: the handshake of the tab signing in put
     * it there. An impersonation is not the person's use of the account, and the marker the
     * takeover writes before this keeps it out; an administrator's return to themselves has no
     * marker left and is logged for them.
     *
     * @param Session $session Session that got the person
     * @param int $userId Person the session is bound to now
     * @throws LegalException When the legal catalog declaration is faulty or a text file it names is missing
     * @throws HilosException On database or truth-source failure
     */
    private function logSignIn(Session $session, int $userId): void
    {
        if ($session->impersonatorUserId !== null || !AccessLogPolicy::keepsLog()) {
            return;
        }

        Hilos::$db->accessLogEntries->actions->record(
            $userId,
            AccessLogEvent::SIGN_IN,
            $session->ipAddress,
            TimeHelper::nowMs(),
        );
    }

    /**
     * Tells the person a browser was signed in to the account, once the writes commit (HIL-294).
     *
     * Kept apart from {@see logSignIn()}: the access log is switched off by the privacy text, and
     * the notice is not. The device and the address are the ones the session has at that moment. A
     * notice that cannot be queued is written to this agent's log; the sign-in stands.
     *
     * @param Session $session Session that got the person
     * @param int $userId Person the session is bound to now
     */
    private function announceSignIn(Session $session, int $userId): void
    {
        $deviceName = $session->deviceName;
        $address = $session->ipAddress;
        Database::afterCommit(function () use ($userId, $deviceName, $address): void {
            try {
                SecurityNotifier::signedIn($userId, $deviceName, $address);
            } catch (HilosException $e) {
                $this->logAgentError("Sign-in notice for #{$userId} failed: {$e->getMessage()}");
            }
        });
    }

    /**
     * Hands the usable zone a session's browser named to the agent of the person at its keyboard (HIL-1582).
     *
     * The one seam of both moments the person gets it: a signed-in browser connecting
     * ({@see onSignalHandshake()}), and a browser signed in without reconnecting
     * ({@see authenticateSession()}). Sent every time, a repeat included - an earlier frame may not
     * have arrived - and the person's agent writes nothing for a zone it already holds. The zone is
     * the browser's, so it goes to the person at the keyboard: an administrator taking over somebody
     * else's account keeps it, and the target never gets it. A guest and a browser that named no
     * usable zone send nothing. A frame that cannot be queued is written to this agent's log, without
     * the zone; the connection or the sign-in stands. The person's row is the person's agent's to
     * write, never this library's.
     *
     * @param Session $session Session whose browser zone and person at the keyboard are read
     */
    private function reportBrowserTimeZone(Session $session): void
    {
        $atKeyboard = $session->userAtKeyboard();
        $browserTimeZone = $session->browserTimeZone;
        if ($atKeyboard === null || $browserTimeZone === null) {
            return;
        }

        try {
            $this->sendToAgent(
                HilosSignalConstants::HILOS_USER_LAST_BROWSER_TIME_ZONE_WRITE,
                new UserLastBrowserTimeZoneWriteSignalData($atKeyboard, $browserTimeZone),
            );
        } catch (HilosException $e) {
            $this->logAgentError("Browser time zone report for #{$atKeyboard} failed: {$e->getMessage()}");
        }
    }

    /**
     * Records a session event only after any transaction containing the identity write commits.
     *
     * @param Session $session Session whose id and address belong to the event
     * @param string $sessionToken Token at the event moment
     * @param int $actorId Person at the keyboard
     * @param string $kind One of the authenticated event kinds
     * @param ?int $subjectUserId Account under takeover, or null
     */
    private function recordSessionPersonEvent(
        Session $session,
        string $sessionToken,
        int $actorId,
        string $kind,
        ?int $subjectUserId = null,
    ): void {
        $event = new AnalyticsPersonEvent(
            $sessionToken,
            $actorId,
            $subjectUserId,
            $session->id,
            $kind,
            null,
            null,
            null,
            $session->ipAddress,
            (int)floor(microtime(true) * TimeConstants::MS_PER_SECOND),
        );
        Database::afterCommit(static function () use ($event): void {
            Hilos::$ac?->logPersonEvent($event);
        });
    }

    /**
     * Records a sign-out and, when needed, the end of a takeover before the session is forgotten.
     *
     * @param Session $session Session just unbound
     * @param string $sessionToken Token used while signed in
     * @param ?int $impersonatorId Administrator behind the takeover, or null
     * @param ?int $vacatedUserId Account left by the sign-out, or null for a guest
     */
    private function recordSessionExit(Session $session, string $sessionToken, ?int $impersonatorId, ?int $vacatedUserId): void
    {
        if ($vacatedUserId === null) {
            return;
        }
        if ($impersonatorId !== null) {
            $this->recordSessionPersonEvent(
                $session, $sessionToken, $impersonatorId, AnalyticsPersonEvent::TAKEOVER_STOP, $vacatedUserId,
            );
        }
        $this->recordSessionPersonEvent(
            $session, $sessionToken, $impersonatorId ?? $vacatedUserId,
            AnalyticsPersonEvent::SIGN_OUT, $impersonatorId === null ? null : $vacatedUserId,
        );
    }

    /**
     * Keeps the address a session connected from, and logs a signed-in session's new one (HIL-1174).
     *
     * The session keeps the address of its last connection, rewritten as its device label is. A
     * signed-in session acting as its own person that arrives from an address it did not have
     * gives the access log a row; one signed in before addresses were kept gives it on its first
     * handshake - the first thing known of its address. A transport that gave no address changes
     * nothing, and a privacy text that deviates from standard.session_data keeps none.
     *
     * @param Session $session Session the handshake resolved
     * @param ?string $clientIp Address the transport gave, or null when it gave none
     * @throws LegalException When the legal catalog declaration is faulty or a text file it names is missing
     * @throws HilosException On database or truth-source failure
     */
    private function keepConnectionAddress(Session $session, ?string $clientIp): void
    {
        if ($clientIp === null || $session->ipAddress === $clientIp || !AccessLogPolicy::keepsSessionAddress()) {
            return;
        }

        $session->actions->setIpAddress($clientIp);
        if ($session->userId === null || $session->impersonatorUserId !== null || !AccessLogPolicy::keepsLog()) {
            return;
        }

        Hilos::$db->accessLogEntries->actions->record(
            $session->userId,
            AccessLogEvent::NEW_ADDRESS,
            $clientIp,
            TimeHelper::nowMs(),
        );
    }

    /**
     * Moves a session onto a freshly minted token and binds it to the user in one write.
     *
     * Retries on a token another session already holds, which a 128-bit value makes a
     * theoretical event rather than an expected one - and that is exactly why the retry
     * is bounded and its exhaustion is an exception. Letting the login proceed on the old
     * token "so the user gets in" would restore the vulnerability in the one place where
     * it matters, so the login fails instead.
     *
     * @param Session $session Live session to rotate
     * @param int $userId Durable user id to bind the session to
     * @return string The token the session now answers to
     * @throws HilosException On database or runtime failure
     * @throws RandomException When the platform's secure random source refuses a mint
     * @throws SessionTokenExhaustedException When every attempt hit a token already in use
     */
    private function rotateSessionToken(Session $session, int $userId): string
    {
        for ($attempt = 0; $attempt < static::TOKEN_MINT_ATTEMPTS; $attempt++) {
            $candidate = SessionToken::mint();
            try {
                $session->actions->rotateTokenAndBindUser($candidate, $userId);

                return $candidate;
            } catch (DuplicateValueException) {
                // Another session holds the minted value; mint again.
            }
        }

        throw new SessionTokenExhaustedException(
            'Session token rotation failed: ' . static::TOKEN_MINT_ATTEMPTS . ' minted tokens were already in use'
        );
    }

    /**
     * Moves a session onto a fresh token and removes its person in one write (HIL-1126).
     * The bounded retry follows the sign-in mint; its caller keeps a failed mint from
     * preventing a sign-out.
     *
     * @param Session $session Live session to rotate
     * @return string Token the session now answers to
     * @throws HilosException On database or runtime failure
     * @throws RandomException When the platform's secure random source refuses a mint
     * @throws SessionTokenExhaustedException When every attempt hit a token already in use
     */
    private function rotateSessionTokenAndUnbindUser(Session $session): string
    {
        for ($attempt = 0; $attempt < static::TOKEN_MINT_ATTEMPTS; $attempt++) {
            $candidate = SessionToken::mint();
            try {
                $session->actions->rotateTokenAndUnbindUser($candidate);

                return $candidate;
            } catch (DuplicateValueException) {
                // Another session holds the minted value; mint again.
            }
        }

        throw new SessionTokenExhaustedException(
            'Session token rotation failed: ' . static::TOKEN_MINT_ATTEMPTS . ' minted tokens were already in use'
        );
    }

    /**
     * Registers the pending rotation and returns the ticket the browser will trade for it.
     *
     * Order matters and is the mechanism, not a detail: the row has to exist before the
     * ticket is on the wire, or a browser fast enough to reconnect first would present a
     * ticket the master cannot find and lose the session. Returning the ticket instead of
     * sending it is how that order survives the split (HIL-710): the row is written here,
     * where the collection lives, and the frame carrying the ticket leaves after it.
     *
     * The rotation carries the token and nothing else (HIL-875). It used to carry the mark
     * the initiating connection still owed, because the mark lived on that connection and the
     * rotation was what killed it; now the mark lives on the session, which the rotation
     * renames rather than replaces, so there is nothing left for the ticket to rescue.
     *
     * @param string $newToken Token the session was rotated onto
     * @param list<string> $keysToDrop Accept keys of the session's other connections
     * @return string One-time ticket the initiating browser trades for the rotated cookie
     * @throws HilosException On runtime failure
     * @throws RandomException When the platform's secure random source refuses a mint
     */
    private function announceRotation(string $newToken, array $keysToDrop): string
    {
        $ticket = SessionRotationTicket::mint();
        $this->registerRotation($ticket, $newToken, $keysToDrop);

        return $ticket;
    }

    /**
     * Publishes a ticket minted before a sign-out writes its new token. Keeping the mint
     * before that write lets a random-source failure still sign out on the old token.
     *
     * @param string $ticket One-time ticket already minted for the browser
     * @param string $newToken Token the session was rotated onto
     * @param list<string> $keysToDrop Accept keys to drop after the cookie exchange
     * @throws HilosException On runtime failure
     */
    private function registerRotation(string $ticket, string $newToken, array $keysToDrop): void
    {
        Hilos::$rt?->hilosSessionRotations->actions->register(
            $ticket,
            $newToken,
            $keysToDrop,
            SessionRotationTicket::expiryFromNow(),
        );
    }

    /**
     * Reverts a live session to anonymous on a new token and tells its sockets (HIL-1126).
     * The row survives, but its old hash loses its sockets after the cookie exchange, so
     * late frames addressed by sendToSession() cannot follow the person out.
     *
     * The shell sign-out, ending sessions remotely, password recovery and change, account
     * block, merge and erasure all pass here. Expiry and block found at handshake use
     * the same rotation with a ticket on that connection's handshake frame. A guest is a no-op.
     * The requesting tab, or the first live tab when there is none, receives the ticket;
     * its siblings learn they are anonymous first and reconnect after the cookie is set.
     * With no live tab the row moves without a ticket. A failed token mint signs out in place.
     *
     * The pending ack (HIL-875) and impersonator marker (HIL-1061) leave with the person
     * in the same write. No later sign-in can inherit the administrator behind a takeover.
     * Its end is logged without restoring anyone. The toast stack under the OLD token is
     * forgotten (HIL-916) while its sockets can still receive the empty list.
     *
     * @param string $sessionToken Session cookie token to revert to anonymous
     * @param ?string $requestId Request id of the action waiting on this ending, or null when nobody waits
     * @param ?string $action Action name the state frame answers, or null when it answers none
     * @param ?string $holderAcceptKey Tab to receive the ticket, or null to choose the first live tab
     * @param ?string $accessLossReason Live reason the session lost access, or null for an ending without one
     * @return ?string Token the session now answers to, or null when no authenticated session was named
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws HilosException On database or runtime failure
     */
    private function deauthenticateSession(
        string $sessionToken,
        ?string $requestId = null,
        ?string $action = null,
        ?string $holderAcceptKey = null,
        ?string $accessLossReason = null,
    ): ?string {
        $session = Hilos::$db->sessions->findByToken($sessionToken);
        if ($session === null || $session->userId === null) {
            return null;
        }

        $liveKeys = $this->sessionConnectionKeys($sessionToken);
        $impersonatorId = $session->impersonatorUserId;
        $vacatedUserId = $session->userId;
        $holder = $holderAcceptKey ?? ($liveKeys[0] ?? null);
        try {
            $ticket = $holder === null ? null : SessionRotationTicket::mint();
            $newToken = $this->rotateSessionTokenAndUnbindUser($session);
        } catch (SessionTokenExhaustedException | RandomException $e) {
            $this->logAgentError('Sign-out kept the old session token: ' . $e->getMessage());
            $this->signOutInPlace($sessionToken, $requestId, $action, $holderAcceptKey, $accessLossReason);

            return $sessionToken;
        }

        $this->forgetSessionToasts($sessionToken);
        $this->forgetProfileFlows($sessionToken);
        $this->forgetProfileNameChange($sessionToken);
        $this->dropCodeSendProgress($sessionToken);
        Hilos::$ac?->renameBrowserSession($sessionToken, $newToken);
        if ($impersonatorId !== null) {
            $this->logAgentInfo('impersonate_stop ' . json_encode([
                'event' => 'impersonate_stop',
                'admin' => $impersonatorId,
                'restoredUser' => null,
                'vacatedUser' => $vacatedUserId,
                'session' => $session->id,
            ]));
        }

        $siblings = array_values(array_filter(
            $liveKeys,
            static fn(string $acceptKey): bool => $acceptKey !== $holder,
        ));
        if ($siblings !== []) {
            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $newToken,
                sessionId: $session->id,
                userId: null,
                acceptKeys: $siblings,
                pendingAck: $this->sessionPendingAck($session),
                accessLossReason: $accessLossReason,
            ));
        }
        if ($holder !== null && $ticket !== null) {
            $this->registerRotation($ticket, $newToken, $siblings);
            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $newToken,
                sessionId: $session->id,
                userId: null,
                acceptKeys: [$holder],
                pendingAck: $this->sessionPendingAck($session),
                accessLossReason: $accessLossReason,
                rotationTicket: $ticket,
                requestId: $requestId,
                action: $action,
            ));
        }
        $this->recordSessionExit($session, $sessionToken, $impersonatorId, $vacatedUserId);

        return $newToken;
    }

    /**
     * Reverts a live session to anonymous WITHOUT moving it off its token.
     * Browser erasure owns a replacement row and ticket, so it must not issue a second
     * ticket here; a sign-out whose token mint failed uses this fallback as well.
     *
     * The pending ack (HIL-875) and impersonator marker (HIL-1061) leave with the person
     * in unbindUser(). The old toast stack is forgotten (HIL-916), the takeover end is
     * logged without restoring anyone, and state frames tell every live socket: sibling
     * tabs without an answer, and the pressing connection with one (HIL-1237).
     * An already anonymous session keeps its stack and publishes nothing.
     *
     * @param string $sessionToken Session cookie token to revert to anonymous
     * @param ?string $requestId Request id of the action waiting on this ending, or null when nobody waits
     * @param ?string $action Action name the state frame answers, or null when it answers none
     * @param ?string $answeredAcceptKey Connection whose press is answered, or null when nobody waits
     * @param ?string $accessLossReason Live reason the session lost access, preserved when token rotation failed
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws HilosException On database or runtime failure
     */
    private function signOutInPlace(
        string $sessionToken,
        ?string $requestId = null,
        ?string $action = null,
        ?string $answeredAcceptKey = null,
        ?string $accessLossReason = null,
    ): void {
        $session = Hilos::$db->sessions->findByToken($sessionToken);
        if ($session === null || $session->userId === null) {
            return;
        }

        $impersonatorId = $session->impersonatorUserId;
        $vacatedUserId = $session->userId;
        $session->actions->unbindUser();
        $this->forgetSessionToasts($sessionToken);
        $this->forgetProfileFlows($sessionToken);
        $this->forgetProfileNameChange($sessionToken);
        $this->dropCodeSendProgress($sessionToken);
        if ($impersonatorId !== null) {
            $this->logAgentInfo('impersonate_stop ' . json_encode([
                'event' => 'impersonate_stop',
                'admin' => $impersonatorId,
                'restoredUser' => null,
                'vacatedUser' => $vacatedUserId,
                'session' => $session->id,
            ]));
        }

        $answered = $requestId !== null && $action !== null ? $answeredAcceptKey : null;
        $others = array_values(array_filter(
            $this->sessionConnectionKeys($sessionToken),
            static fn (string $acceptKey): bool => $acceptKey !== $answered,
        ));
        if ($others !== []) {
            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $sessionToken,
                sessionId: $session->id,
                userId: null,
                acceptKeys: $others,
                pendingAck: $this->sessionPendingAck($session),
                accessLossReason: $accessLossReason,
            ));
        }
        if ($answered !== null) {
            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $sessionToken,
                sessionId: $session->id,
                userId: null,
                acceptKeys: [$answered],
                pendingAck: $this->sessionPendingAck($session),
                accessLossReason: $accessLossReason,
                requestId: $requestId,
                action: $action,
            ));
        }
        $this->recordSessionExit($session, $sessionToken, $impersonatorId, $vacatedUserId);
    }

    /**
     * Ends this browser's session and hands it a new one: the server half of the erase (HIL-839).
     *
     * Three moves: sign out in place first, because erasure replaces the row and issues its
     * own ticket, and a browser has only one ticket cookie. Then the
     * half-finished registration this browser was holding, if it was holding one - and that
     * is its own memory write and a release frame to the users library, because the flow
     * and the hold on the address are separate records (HIL-1411):
     * {@see SessionActions::releasePendingRegistration()} says nothing about the address by
     * its own contract, and the address is what somebody else is waiting for. A browser that
     * has just asked to be forgotten must not go on reserving one.
     *
     * Last, the replacement. A NEW row rather than a renamed one: a rename would carry this
     * row's memory onto the new cookie - when the browser first appeared, what it was last
     * doing, the address it started a registration with - and clearing that memory would mean
     * a hand-written list of columns to blank, which is the very failure the leaf exists to
     * remove one level up. A fresh row cannot go stale. What becomes of the old one is
     * nothing, deliberately: it is anonymous, no browser holds its token any more, and it
     * ages out on its own expiry. Erasing what the SERVER remembers is a different promise
     * with a different owner (HIL-302).
     *
     * The ANSWER rides the rotation frame rather than the sign-out one, and it has to: a guest
     * session is signed out by a no-op that publishes no frame at all, so an answer left on
     * that half would never reach the browser most likely to have pressed the button.
     *
     * @param string $sessionToken Session cookie token of the browser being erased
     * @param string $acceptKey Accept key of the connection that pressed the button
     * @param ?string $requestId Request id of the action waiting on this ending, or null when nobody waits
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws RandomException When the platform's secure random source refuses a mint
     * @throws SessionTokenExhaustedException When every attempt hit a token already in use
     * @throws HilosException On database or runtime failure
     */
    private function eraseBrowser(string $sessionToken, string $acceptKey, ?string $requestId): void
    {
        $this->signOutInPlace($sessionToken);

        $session = Hilos::$db->sessions->findByToken($sessionToken);
        if ($session !== null && $session->pendingRegistrationIdentifier !== null) {
            $session->actions->releasePendingRegistration();
            $this->sendToAgent(
                HilosSignalConstants::HILOS_AUTH_REGISTRATION_HOLD_RELEASE,
                new AuthRegistrationHoldReleaseSignalData($sessionToken),
            );
        }

        $session = $this->mintAnonymousSession();

        // The connection that acted is left out of the drops for the reason a sign-in leaves
        // it out: it is the rightful holder of the one-time ticket and reconnects itself once
        // it has written the cookie. Its siblings are dropped and come back anonymous on that
        // same new cookie, which is what the copy on the page promises them.
        $keysToDrop = array_values(array_filter(
            $this->sessionConnectionKeys($sessionToken),
            static fn(string $key): bool => $key !== $acceptKey,
        ));

        $this->publishSessionState(new SessionStateSignalData(
            sessionToken: $session->token,
            sessionId: $session->id,
            userId: null,
            acceptKeys: [$acceptKey],
            rotationTicket: $this->announceRotation($session->token, $keysToDrop),
            requestId: $requestId,
            action: HilosSignalConstants::HILOS_BROWSER_ERASE,
        ));
    }

    /**
     * Creates the anonymous session an erased browser is handed.
     *
     * Retried on a token another session already holds, bounded and exhausting into an
     * exception, exactly as {@see self::rotateSessionToken()} is and for the same reason: a
     * 128-bit collision is a theoretical event, and carrying on with the old token "so the
     * person gets something" would hand back the identifier the erase was asked to change.
     *
     * @return Session New anonymous session row
     * @throws RandomException When the platform's secure random source refuses a mint
     * @throws SessionTokenExhaustedException When every attempt hit a token already in use
     * @throws HilosException On database or runtime failure
     */
    private function mintAnonymousSession(): Session
    {
        for ($attempt = 0; $attempt < static::TOKEN_MINT_ATTEMPTS; $attempt++) {
            $candidate = SessionToken::mint();
            try {
                return Hilos::$db->sessions->actions->createAnonymous($candidate);
            } catch (DuplicateValueException) {
                // Another session holds the minted value; mint again.
            }
        }

        throw new SessionTokenExhaustedException(
            'Anonymous session mint failed: ' . static::TOKEN_MINT_ATTEMPTS . ' minted tokens were already in use'
        );
    }

    /**
     * Ends one other ordinary session owned by the acting user.
     *
     * The ended browser's trust to skip the second factor is the person's, so the person's agent
     * takes it away, asked once the session is ended (HIL-1407).
     *
     * @param string $actingSessionToken Session token of the connection that asked
     * @param int $targetSessionId Database id of the session to end
     * @throws ValidationException When the acting or target session cannot be ended
     * @throws InvalidArgumentException When a state frame or the ask to the person's agent cannot be named or queued
     * @throws HilosException On database or runtime failure
     */
    private function endSession(string $actingSessionToken, int $targetSessionId): void
    {
        $actingSession = Hilos::$db->sessions->findByToken($actingSessionToken);
        if ($actingSession === null || $actingSession->userId === null) {
            throw new ValidationException(self::SESSION_ALREADY_ENDED_MESSAGE);
        }

        $targetSession = null;
        foreach (Hilos::$db->sessions->findByUserId($actingSession->userId) as $session) {
            if ($session->id === $targetSessionId) {
                $targetSession = $session;
                break;
            }
        }
        if ($targetSession === null) {
            throw new ValidationException(self::SESSION_ALREADY_ENDED_MESSAGE);
        }
        if ($targetSession->token === $actingSessionToken) {
            throw new ValidationException('This is the session you are using — sign out instead');
        }
        if ($targetSession->impersonatorUserId !== null) {
            throw new ValidationException("An administrator's session cannot be ended from here");
        }

        $this->deauthenticateSession($targetSession->token, accessLossReason: SessionAccessLossReason::ENDED_FROM_ANOTHER_BROWSER);
        $this->setActionSuccessMessage("Session #{$targetSessionId} ended");
        $this->askPersonAgent($actingSession->userId, HilosSignalConstants::HILOS_USER_BROWSER_TRUST_REVOKE, new UserBrowserTrustRevokeSignalData(
            $actingSession->userId,
            $targetSessionId,
            false,
            HilosSignalConstants::HILOS_USER_BROWSER_TRUST_REVOKE_DONE,
        ));
    }

    /**
     * Ends every other ordinary or outgoing impersonating session owned by the acting user.
     *
     * The trust of every other browser of the person to skip the second factor is taken away by the
     * person's agent, asked once the sessions are ended (HIL-1407).
     *
     * @param string $actingSessionToken Session token of the connection that asked
     * @throws ValidationException When the acting session no longer names a signed-in user
     * @throws InvalidArgumentException When a state frame or the ask to the person's agent cannot be named or queued
     * @throws HilosException On database or runtime failure
     */
    private function endOtherSessions(string $actingSessionToken): void
    {
        $actingSession = Hilos::$db->sessions->findByToken($actingSessionToken);
        if ($actingSession === null || $actingSession->userId === null) {
            throw new ValidationException(self::SESSION_ALREADY_ENDED_MESSAGE);
        }

        $ended = $this->deauthenticateOtherSessions(
            $actingSession->userId,
            $actingSessionToken,
            SessionAccessLossReason::ENDED_FROM_ANOTHER_BROWSER,
        );
        $this->setActionSuccessMessage(match ($ended) {
            0 => 'No other sessions were signed in',
            1 => 'Signed out of 1 session',
            default => "Signed out of {$ended} sessions",
        });
        $this->askPersonAgent($actingSession->userId, HilosSignalConstants::HILOS_USER_BROWSER_TRUST_REVOKE, new UserBrowserTrustRevokeSignalData(
            $actingSession->userId,
            $actingSession->id ?? 0,
            true,
            HilosSignalConstants::HILOS_USER_BROWSER_TRUST_REVOKE_DONE,
        ));
    }

    /**
     * Reverts every ordinary or outgoing impersonating session of a user to anonymous EXCEPT one (HIL-416).
     *
     * What a finished password recovery owes the account. A password is reset when
     * access to it has leaked, so returning the account means returning it whole: the
     * sessions someone else may be holding go, and the one that just proved the
     * mailbox stays. Doing it the other way round - dropping everything and asking the
     * person to sign in again with the password they typed thirty seconds ago - throws
     * away the proof they just gave.
     *
     * Each session goes through {@see deauthenticateSession()}, the same seam logout
     * and the merge force-logout use, so the session row survives as
     * anonymous on a new token and the live connections learn about it. The kept token does not have
     * to be one of the user's sessions - a token that is not among them simply keeps
     * nothing, which is the honest answer for a caller that has none.
     * Incoming impersonations are skipped: a person may not end another administrator's work
     * through password recovery or the profile controls. The person's outgoing impersonations
     * end completely. The profile password change uses this same operation when the person
     * asks to end other sessions (HIL-300).
     *
     * Reaches the connections of THIS node only, exactly like the logout it is built
     * from; a session held open on another node of a cluster keeps its socket until
     * that node hears about the row. That limit belongs to the seam and is not
     * recovery's to fix.
     *
     * A browser waiting on the "Access closed" card to be given back to this person is one of
     * the sessions that go (HIL-1188): an unblock signs it in, so a password changed after a
     * break-in would otherwise let the intruder back in at the next handshake. Its card is
     * lowered and its tabs are told they are guests; it was signed out already, so the count
     * does not include it. The kept session keeps its own card.
     *
     * The trust of the other browsers to skip the second factor is not taken here: it is the
     * person's, and their agent takes it away (HIL-1407) - in the write of the new password when the
     * password is changed or recovered, and on the frame {@see endOtherSessions()} sends when the
     * person ends the other sessions from the profile.
     *
     * @param int $userId User whose other sessions are dropped
     * @param string $keepSessionToken Session token that stays signed in
     * @param string $accessLossReason Live reason given by the operation ending the sessions
     * @return int Number of ordinary and outgoing impersonating sessions reverted to anonymous
     * @throws InvalidArgumentException When a state frame cannot be named
     * @throws HilosException On database or runtime failure
     */
    private function deauthenticateOtherSessions(int $userId, string $keepSessionToken, string $accessLossReason): int
    {
        $sessions = Hilos::$db->sessions->findByUserId($userId)
            ->filter(static fn(Session $session): bool => $session->impersonatorUserId === null)
            ->mergeWith(Hilos::$db->sessions->findByImpersonator($userId));
        $ended = 0;
        foreach ($sessions as $session) {
            if ($session->token === $keepSessionToken) {
                continue;
            }

            $this->deauthenticateSession($session->token, accessLossReason: $accessLossReason);
            $ended++;
        }

        $this->lowerBlockedCardsOf($userId, $keepSessionToken);

        return $ended;
    }

    /**
     * Lowers every "Access closed" card still waiting to give a browser back to this person (HIL-1188).
     *
     * A pass that ends the person's sessions ends these browsers too: an unblock would sign each
     * of them in. They were signed out already, so the caller does not count them. The kept
     * session, when there is one, keeps its own card.
     *
     * @param int $userId Person the cards would give the browsers back to
     * @param ?string $keepSessionToken Session token that keeps its card, or null when none does
     * @throws InvalidArgumentException When a state frame cannot be named
     * @throws HilosException On database or runtime failure
     */
    private function lowerBlockedCardsOf(int $userId, ?string $keepSessionToken): void
    {
        foreach (Hilos::$db->sessions->findByBlockedUserId($userId) as $session) {
            if ($session->token === $keepSessionToken) {
                continue;
            }

            $session->actions->releaseBlockedNotice();
            $this->publishBlockedCardState($session, null, null, null, null);
        }
    }

    /**
     * Clears the pending ack from every live socket of a session (HIL-422).
     *
     * What the Continue button ends up calling. The truth is the row, so the surface
     * disappears when the cleared mark comes back through the projection rather than on
     * the click — which is also what makes the second tab close its copy, and what makes
     * a double click harmless: the second one marks rows that already carry null.
     * The mark is cleared for all sockets, and the answer is returned to the pressing
     * connection as a dedicated frame (HIL-1237).
     *
     * @param string $sessionToken Session cookie token whose sockets are cleared
     * @param string $acceptKey Accept key of the connection that pressed
     * @param ?string $requestId Request id of the action waiting on this ending, or null when nobody waits
     * @param ?string $action Action name the state frame answers, or null when it answers none
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws HilosException On database or runtime failure
     */
    private function clearSessionAck(
        string $sessionToken,
        string $acceptKey,
        ?string $requestId = null,
        ?string $action = null,
    ): void {
        $this->republishSessionAck($sessionToken, null, $acceptKey, $requestId, $action);
    }

    /**
     * Remembers the language a guest chose for this browser, and moves every tab of it there (HIL-2299).
     *
     * The pair goes onto the session row, which this library alone writes; whose row it is comes from
     * the pressing tab's own session, never from the payload. A signed-in session is refused - its
     * choice is the account's - and so is a pair nobody may choose now, with the words of
     * {@see LanguageChoiceAvailability}: the row stays as it was and no tab is told anything. The same
     * pair again writes nothing, but is still answered, so a second press is harmless.
     *
     * A choice is activity of the session: the row is touched as on a handshake, so a browser that
     * chose its language on its only visit is not swept as one that never came back. Then the session
     * is re-published the way {@see republishSessionAck()} does it - the other tabs without an answer,
     * the pressing one with it - and each tab receives a new handshake response that carries the choice
     * and the tab language built from it. There is no transaction: one row is written, and the frame
     * leaves through {@see Database::afterCommit()} at once. A token no session answers to has no tab to
     * tell; the dispatcher's own acknowledgement answers the press then.
     *
     * @param string $sessionToken Session cookie token of the browser that chose
     * @param string $acceptKey Accept key of the connection that pressed
     * @param GuestLanguageChoiceActionDTO $dto Chosen language and, optionally, its region
     * @param ?string $requestId Request id of the action waiting on this ending, or null when nobody waits
     * @param string $action Action name the state frame answers
     * @throws ValidationException When the session is signed in, or the choice is not available
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws HilosException On database or runtime failure
     */
    private function chooseGuestLanguage(
        string $sessionToken,
        string $acceptKey,
        GuestLanguageChoiceActionDTO $dto,
        ?string $requestId,
        string $action,
    ): void {
        $session = Hilos::$db->sessions->findByToken($sessionToken);
        if ($session === null) {
            return;
        }
        if ($session->userId !== null) {
            throw new ValidationException(self::GUEST_LANGUAGE_SIGNED_IN_MESSAGE);
        }

        $session->actions->setLanguage($dto->languageId, $dto->localeId);
        $session->actions->touch();

        $ack = $this->sessionPendingAck($session);
        $step = $this->pendingAuthStepFor($session);
        $answered = $requestId !== null ? $acceptKey : null;
        $others = array_values(array_filter(
            $this->sessionConnectionKeys($sessionToken),
            static fn (string $key): bool => $key !== $answered,
        ));
        if ($others !== []) {
            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $sessionToken,
                sessionId: $session->id,
                userId: $session->userId,
                acceptKeys: $others,
                pendingAck: $ack,
                pendingAuthStep: $step,
            ));
        }
        if ($answered !== null) {
            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $sessionToken,
                sessionId: $session->id,
                userId: $session->userId,
                acceptKeys: [$answered],
                pendingAck: $ack,
                pendingAuthStep: $step,
                requestId: $requestId,
                action: $action,
            ));
        }
    }

    /**
     * Takes the "Access closed" card down in every tab of a browser: its Sign out button (HIL-289).
     *
     * Shaped like {@see clearSessionAck()}: the mark on the row is lowered and the frame that
     * re-publishes the session carries the card away, in the other tabs and, with the answer, in
     * the tab that pressed. The press is always answered and never refused - a second press, or one
     * from a tab whose card another tab already closed, finds no mark and writes nothing, and still
     * gets its reply. A token no session answers to has no tab to tell; the dispatcher's own
     * acknowledgement answers the press then.
     *
     * @param string $sessionToken Session cookie token of the browser that pressed
     * @param string $acceptKey Accept key of the connection that pressed
     * @param ?string $requestId Request id of the action waiting on the answer, or null when nobody waits
     * @param ?string $action Action name the state frame answers, or null when it answers none
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws HilosException On database or runtime failure
     */
    private function dismissAccountBlocked(string $sessionToken, string $acceptKey, ?string $requestId, ?string $action): void
    {
        $session = Hilos::$db->sessions->findByToken($sessionToken);
        if ($session === null) {
            return;
        }

        if ($session->blockedUserId !== null) {
            $session->actions->releaseBlockedNotice();
        }

        $this->publishBlockedCardState($session, $acceptKey, $requestId, $action, null);
    }

    /**
     * Writes one ack on the session row and states it in the frames that re-publish it (HIL-1237).
     *
     * The write and the re-publish are one step on purpose: the frontend draws from the
     * projection alone, so a mark nobody published is a mark nobody sees, and the two
     * drifting apart is the only way this mechanism can fail silently. Since HIL-875 the row
     * being written is the session's, so a tab that was not on this frame is answered by the
     * session the next time it asks. Sibling tabs receive the state frame without an answer,
     * while the pressing connection receives the answer in its own frame.
     *
     * A token no session answers to is a no-op, the same guard {@see deauthenticateSession()}
     * takes and for a sharper reason: sockets CAN outlive their token. The login rotation
     * re-points only the connection that initiated it, so the session's other sockets go on
     * naming a token the row no longer has — and building the response anyway would resolve
     * that token to no session and publish `currentUser: null`, signing those tabs out of
     * their own shell to tell them an announcement was dismissed. Nothing is left behind by
     * the refusal: the mark belongs to the session, which is still holding it under the name
     * it answers to now, and the tab that dismissed it is dropped by the rotation moments
     * later and comes back to a session that owes nothing.
     *
     * @param string $sessionToken Session cookie token whose sockets are written
     * @param ?string $ack Ack kind to show (a {@see SessionAck} value), or null to clear it
     * @param ?string $answeredAcceptKey Connection whose press is answered, or null when nobody waits
     * @param ?string $requestId Request id of the action waiting on this ending, or null when nobody waits
     * @param ?string $action Action name the state frame answers, or null when it answers none
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws HilosException On database or runtime failure
     */
    private function republishSessionAck(
        string $sessionToken,
        ?string $ack,
        ?string $answeredAcceptKey = null,
        ?string $requestId = null,
        ?string $action = null,
    ): void {
        $session = Hilos::$db->sessions->findByToken($sessionToken);
        if ($session === null) {
            return;
        }

        if ($ack === null) {
            $session->actions->releasePendingAck();
        } else {
            $session->actions->holdPendingAck($ack);
        }

        $step = $this->pendingAuthStepFor($session);
        $answered = $requestId !== null && $action !== null ? $answeredAcceptKey : null;
        $others = array_values(array_filter(
            $this->sessionConnectionKeys($sessionToken),
            static fn (string $acceptKey): bool => $acceptKey !== $answered,
        ));
        if ($others !== []) {
            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $sessionToken,
                sessionId: $session->id,
                userId: $session->userId,
                acceptKeys: $others,
                pendingAck: $ack,
                pendingAuthStep: $step,
            ));
        }
        if ($answered !== null) {
            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $sessionToken,
                sessionId: $session->id,
                userId: $session->userId,
                acceptKeys: [$answered],
                pendingAck: $ack,
                pendingAuthStep: $step,
                requestId: $requestId,
                action: $action,
            ));
        }
    }

    /**
     * Ends every browser's wait on a just-registered identifier, each in its own way (HIL-415).
     *
     * The converge half of reserve-on-submit registration, and the place where the
     * ownership rule becomes visible (HIL-608). Several sessions can legitimately have
     * been waiting on one identifier, and they are NOT the same to it: the tabs of the
     * browser that won are the same person finishing what they started, so they are
     * signed into the new account and moved to the done step; every other browser was
     * racing for the identifier and lost it, so it is told the address is taken and sent
     * back to the identifier field under the sign-in intent - never subscribed into an
     * account it has no claim to. That subscription, made to whoever happened to be
     * parked, was the second door of the same capture the reservation key closed. If the
     * bind refused a merged account, the winner's tabs receive the merge refusal instead.
     *
     * NOBODY is signed in here, and the winner's own tabs are no exception (HIL-649). They
     * are moved to the done step and nothing more: the rotation the confirmation ran is what
     * puts them back into the session, and the sentence it earned reaches them on their own
     * handshake. Signing them in from here was tried and never once ran - the call was handed
     * the pre-rotation token and returned at its first line from HIL-582 onward - and it
     * could not be repaired by passing the live one either, since that would have rotated the
     * token once per neighbouring tab. The confirming connection is skipped entirely: its
     * caller signed it in on the ordinary path and answered it with the action reply.
     *
     * The losing SESSIONS are named as well as parked ones, because a browser can hold an
     * identifier without ever having been parked on it: a magic-link ask writes a hold and
     * no wait, and its check-your-inbox screen would otherwise sit there until the link it
     * is waiting for turned out to be worthless.
     *
     * THE LOSERS KEEP THEIR MEMORY OF THE REGISTRATION, and that is what makes the news
     * survive a closed lid (HIL-833). Until then this cleared the wait of every session on
     * the address at once, winner and losers together, so the frame above was the only copy
     * of the news: a browser that was offline in this second came back to a session that
     * remembered nothing, was told it stood on no step, and sat on its code screen finishing
     * a registration that no longer existed. Left standing, the wait is what the handshake
     * reads the loss off ({@see pendingAuthStepFor()}) - the address it names has an account
     * now, and no hold of this session's is behind it. The winner needs no line here either:
     * its own sign-in clears its wait a moment later, where a session that belongs to
     * somebody stops standing on anything.
     *
     * The waiting sockets are still read off the durable waits BEFORE anything is released
     * (HIL-486): they are half of who is waiting, so a caller that started from the runtime
     * list alone would converge to whoever happened to be parked and silently miss the rest.
     *
     * @param string $identifier Normalized identifier that was just confirmed (lowercased email)
     * @param string $initiatorAcceptKey Accept key of the connection that submitted the proof
     * @param string $winnerSessionToken Session cookie token of the browser whose registration this was
     * @param list<string> $losingSessionTokens Session tokens whose hold on the identifier was dropped
     * @param bool $bindingRefused Whether the session writer refused the new account
     * @throws HilosException On runtime, database, or session failure
     */
    private function convergeRegistration(
        string $identifier,
        string $initiatorAcceptKey,
        string $winnerSessionToken,
        array $losingSessionTokens,
        bool $bindingRefused,
    ): void {
        $parked = $this->parkedAcceptKeys($identifier);
        foreach ($losingSessionTokens as $sessionToken) {
            foreach ($this->sessionConnectionKeys($sessionToken) as $acceptKey) {
                $parked[$acceptKey] = $sessionToken;
            }
        }

        foreach ($parked as $acceptKey => $sessionToken) {
            Hilos::$rt->hilosRegistrationWaiters->actions->release($acceptKey);
            if ($acceptKey === $initiatorAcceptKey) {
                continue;
            }

            $isWinner = $sessionToken === $winnerSessionToken;
            if (!$isWinner || $bindingRefused) {
                $notice = $isWinner ? AuthFlowOutcome::CODE_ACCOUNT_MERGING : AuthFlowOutcome::CODE_IDENTIFIER_TAKEN;
                $this->sendToUser(
                    HilosSignalConstants::HILOS_AUTH_CONVERGE,
                    $acceptKey,
                    new AuthConvergeSignalData(
                        $acceptKey,
                        $identifier,
                        AuthFlowStep::IDENTIFIER,
                        AuthFlowIntent::LOGIN,
                        AuthMessages::forNoticeCode($notice),
                        $notice,
                    ),
                );

                continue;
            }

            $this->sendToUser(
                HilosSignalConstants::HILOS_AUTH_CONVERGE,
                $acceptKey,
                new AuthConvergeSignalData($acceptKey, $identifier, AuthFlowStep::DONE, AuthFlowIntent::REGISTER, null),
            );
        }
    }

    /**
     * Ends one session's wait on a registration, in every tab of it (HIL-486).
     *
     * The session half of the way off a code screen: the session forgets the address it was
     * on, the sockets parked on it are dropped, and the other tabs of the same session are
     * told to go back to the identifier field. The initiator is skipped because its own
     * action reply already moves it - a second order for the same move would race the first.
     *
     * Both halves happen HERE because both are the session's (HIL-622). Until the sign-in
     * commands moved to the users library, the durable half was dropped by the page that
     * took the action; the library that took its place owns no session and cannot.
     *
     * The HOLD on the identifier is not among them and never was: it belongs to the users
     * library, which drops this browser's own before it hands off (HIL-829).
     *
     * Only sockets of THIS session are touched. Another session waiting on the same
     * identifier is still waiting on it.
     *
     * The tabs told are the session's, by the same two sources as the grant
     * ({@see self::registrationConvergeAcceptKeys()}, HIL-1065): the rows of the session,
     * each named by the address it carries, plus every other live connection of it. A tab
     * with no row is named by the session's own registration address, read before the
     * durable wait is released. Without it, a tab the grant moved onto the password step
     * would stay there after a sibling pressed "Cancel registration".
     *
     * The session's wait on a password recovery goes with it, grant of the password step
     * included - pressing the way off a code screen says the wait is not needed (HIL-829),
     * whichever code it was. The handshake asks about recovery FIRST
     * ({@see self::pendingAuthStepFor()}), so a recovery row left standing put a second tab
     * of the same session back on the code just left (HIL-1319). Its tabs are found the same
     * two ways and sent to the identifier field under sign-in, the address having an account.
     *
     * @param string $sessionToken Session cookie token canceling its registration
     * @param string $initiatorAcceptKey Accept key that asked, answered by its own action reply
     * @throws HilosException On runtime or database failure
     */
    private function cancelRegistration(string $sessionToken, string $initiatorAcceptKey): void
    {
        $session = Hilos::$db->sessions->findByToken($sessionToken);

        // Two passes for the ordering below, not for the walk: the durable release has to
        // land between reading the waiters and telling them, so the reading finishes first.
        $parked = [];
        foreach (Hilos::$rt->hilosRegistrationWaiters as $waiter) {
            if ($waiter->sessionToken === $sessionToken) {
                $parked[$waiter->acceptKey] = $waiter->identifier;
            }
        }

        // The address has to be read here, before the release below clears it.
        $identifier = $session?->pendingRegistrationIdentifier;
        if ($identifier !== null) {
            foreach ($this->sessionConnectionKeys($sessionToken) as $acceptKey) {
                $parked[$acceptKey] ??= $identifier;
            }
        }

        // The recovery half is read by SESSION, never by address: another session recovering
        // the same address is still recovering it. A tab with no row of its own is named by the
        // session's one recovery address, the one the handshake would describe (HIL-2562).
        $recovering = [];
        foreach (Hilos::$rt->hilosRecoveryWaiters->forSessionToken($sessionToken) as $waiter) {
            $recovering[$waiter->acceptKey] = $waiter->identifier;
        }

        $recoveryAddress = $this->sessionRecoveryAddress($sessionToken);
        if ($recoveryAddress !== null) {
            foreach ($this->sessionConnectionKeys($sessionToken) as $acceptKey) {
                $recovering[$acceptKey] ??= $recoveryAddress;
            }
        }

        // The durable memory goes ahead of the signals, for the reason the expiry sweep
        // drops it in the same order: a tab reconnecting a moment later must be told the
        // identifier step by the handshake, not parked again on a screen this call closes.
        $session?->actions->releasePendingRegistration();
        $this->dropCodeSendProgress($sessionToken);

        foreach ($recovering as $acceptKey => $recoveredIdentifier) {
            Hilos::$rt->hilosRecoveryWaiters->actions->release($acceptKey);
            if ($acceptKey === $initiatorAcceptKey) {
                continue;
            }

            $this->sendToUser(
                HilosSignalConstants::HILOS_AUTH_CONVERGE,
                $acceptKey,
                new AuthConvergeSignalData($acceptKey, $recoveredIdentifier, AuthFlowStep::IDENTIFIER, AuthFlowIntent::LOGIN, null),
            );
        }

        foreach ($parked as $acceptKey => $waitedIdentifier) {
            Hilos::$rt->hilosRegistrationWaiters->actions->release($acceptKey);
            if ($acceptKey === $initiatorAcceptKey) {
                continue;
            }

            $this->sendToUser(
                HilosSignalConstants::HILOS_AUTH_CONVERGE,
                $acceptKey,
                new AuthConvergeSignalData(
                    $acceptKey,
                    $waitedIdentifier,
                    AuthFlowStep::IDENTIFIER,
                    AuthFlowIntent::REGISTER,
                    null,
                ),
            );
        }
    }

    /**
     * Sends back to the address field the tabs of a session left on an address it no longer
     * registers (HIL-2560).
     *
     * A session holds one registration at a time, so the hold it just took on a new address
     * has already evicted the older one - silently, and the tabs still standing on the older
     * address would meet an expired registration at their next code. They are found the two
     * ways {@see self::cancelRegistration()} finds them: a parked row naming another address,
     * and a tab with no row at all, named by the address the session was waiting on. A tab
     * whose row already names the new address is this registration's own and is left alone.
     *
     * Unlike a cancel, the send-progress line and the recovery rows are not touched: the line
     * belongs to the attempt that moved the hold, and a recovery is not a registration.
     *
     * @param string $sessionToken Session token whose registration hold moved
     * @param string $identifier Normalized identifier the hold stands on now
     * @param string $initiatorAcceptKey Accept key that moved it, answered by its own action reply
     * @throws HilosException On runtime or database failure
     */
    private function leaveRegistrationAddress(string $sessionToken, string $identifier, string $initiatorAcceptKey): void
    {
        $session = Hilos::$db->sessions->findByToken($sessionToken);

        // Read in full before the release below, as in a cancel: the durable memory has to
        // be let go between reading who waits and telling them.
        $left = [];
        foreach (Hilos::$rt->hilosRegistrationWaiters as $waiter) {
            if ($waiter->sessionToken === $sessionToken && $waiter->identifier !== $identifier) {
                $left[$waiter->acceptKey] = $waiter->identifier;
            }
        }

        // The address has to be read here, before the release below clears it.
        $waited = $session?->pendingRegistrationIdentifier;
        if ($waited !== null && $waited !== $identifier) {
            foreach ($this->sessionConnectionKeys($sessionToken) as $acceptKey) {
                if (!isset(Hilos::$rt->hilosRegistrationWaiters[$acceptKey])) {
                    $left[$acceptKey] = $waited;
                }
            }

            // Ahead of the signals, so a tab reconnecting a moment later is not handed back
            // the code screen of the address it was just sent away from.
            $session->actions->releasePendingRegistration();
        }

        foreach ($left as $acceptKey => $leftIdentifier) {
            Hilos::$rt->hilosRegistrationWaiters->actions->release($acceptKey);
            if ($acceptKey === $initiatorAcceptKey) {
                continue;
            }

            $this->sendToUser(
                HilosSignalConstants::HILOS_AUTH_CONVERGE,
                $acceptKey,
                new AuthConvergeSignalData(
                    $acceptKey,
                    $leftIdentifier,
                    AuthFlowStep::IDENTIFIER,
                    AuthFlowIntent::REGISTER,
                    AuthMessages::forNoticeCode(AuthFlowOutcome::CODE_REGISTRATION_MOVED),
                    AuthFlowOutcome::CODE_REGISTRATION_MOVED,
                ),
            );
        }
    }

    /**
     * Sends back to the address field the tabs of a session left on an address it no longer
     * recovers (HIL-2562).
     *
     * A session recovers one address at a time, as it registers one. A tab that asks a code
     * for another address, or proves one, moves the whole recovery there, and the tabs still
     * standing on the older address would otherwise keep a code screen - or a password screen
     * whose grant the move took away - that ends in a refusal. They are found the two ways
     * {@see self::leaveRegistrationAddress()} finds its tabs: a row of the session naming
     * another address, and a tab with no row at all, named by that address - it may have
     * opened its code screen off the session's step frame without ever parking. A tab whose
     * row already names the new address is this recovery's own and is left alone, so asking
     * the same address again moves nobody.
     *
     * Everything is read before anything is released, so the left address is known even when
     * the only row naming it is the initiator's. The initiator's row is not released: the
     * caller re-points it next, and its own action reply answers it. The registration wait,
     * its hold and the send-progress line are not touched - a registration is not a recovery.
     *
     * @param string $sessionToken Session token whose recovery moves
     * @param string $identifier Normalized address the recovery moves to (lowercased email)
     * @param string $initiatorAcceptKey Accept key that moved it, answered by its own action reply
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When a converge frame cannot be named
     */
    private function leaveRecoveryAddress(string $sessionToken, string $identifier, string $initiatorAcceptKey): void
    {
        $left = [];
        $leftAddress = null;
        foreach (Hilos::$rt->hilosRecoveryWaiters->forSessionToken($sessionToken) as $waiter) {
            if ($waiter->identifier !== $identifier) {
                $left[$waiter->acceptKey] = $waiter->identifier;
                $leftAddress ??= $waiter->identifier;
            }
        }

        if ($leftAddress !== null) {
            foreach ($this->sessionConnectionKeys($sessionToken) as $acceptKey) {
                if (!isset(Hilos::$rt->hilosRecoveryWaiters[$acceptKey])) {
                    $left[$acceptKey] ??= $leftAddress;
                }
            }
        }

        foreach ($left as $acceptKey => $leftIdentifier) {
            if ($acceptKey === $initiatorAcceptKey) {
                continue;
            }

            Hilos::$rt->hilosRecoveryWaiters->actions->release($acceptKey);
            $this->sendToUser(
                HilosSignalConstants::HILOS_AUTH_CONVERGE,
                $acceptKey,
                new AuthConvergeSignalData(
                    $acceptKey,
                    $leftIdentifier,
                    AuthFlowStep::IDENTIFIER,
                    AuthFlowIntent::RECOVERY,
                    AuthMessages::forNoticeCode(AuthFlowOutcome::CODE_RECOVERY_MOVED),
                    AuthFlowOutcome::CODE_RECOVERY_MOVED,
                ),
            );
        }
    }

    /**
     * Opens the password step in the other tabs of a session that just proved its address (HIL-825).
     *
     * The registration twin of {@see grantRecoveryToSession()}. A code accepted in one tab
     * is accepted for the session, so the tabs sitting on the code screen of the same
     * address move forward with it - otherwise two windows of one browser would disagree
     * about which screen they are on, and typing the code again in the second would spend
     * an attempt for nothing.
     *
     * Nothing is written on the rows here, unlike the recovery half: the proof of a
     * registration lives on the hold in the database, so there is no grant to mark on a
     * socket and nothing to lose when one reconnects. The rows stay parked, nor is a row
     * parked for a tab the second source below reached, and the answering connection is
     * skipped - its caller answers it with the action reply.
     *
     * The tabs are the SESSION's, not the parked rows' (HIL-1065). The runtime list is a
     * projection and not the truth, exactly as {@see self::parkedAcceptKeys()} says: a row
     * is written only when a socket asks for a code or handshakes into a live hold, so a
     * tab that was open before the registration began holds none, and neither does one
     * that reached the code screen locally. Every live socket of the session is entitled
     * to the step whether or not it was ever parked - the handshake derives it from the
     * session ({@see self::pendingAuthStepFor()}), which is why a reload always cured such
     * a tab - so the push reads the same two sources. The address is judged by the
     * surface that receives the frame: it drops it unless that is the address on screen.
     *
     * @param string $identifier Normalized address that was proved (lowercased email)
     * @param string $sessionToken Session token that proved the code
     * @param string $initiatorAcceptKey Accept key of the connection that submitted the code
     * @throws HilosException On runtime failure
     */
    private function grantRegistrationToSession(
        string $identifier,
        string $sessionToken,
        string $initiatorAcceptKey,
    ): void {
        foreach ($this->registrationConvergeAcceptKeys($identifier, $sessionToken) as $acceptKey) {
            if ($acceptKey === $initiatorAcceptKey) {
                continue;
            }

            $this->sendToUser(
                HilosSignalConstants::HILOS_AUTH_CONVERGE,
                $acceptKey,
                new AuthConvergeSignalData($acceptKey, $identifier, AuthFlowStep::SET_PASSWORD, AuthFlowIntent::REGISTER, null),
            );
        }
    }

    /**
     * Opens the password step in the other tabs of a session that just proved a code (HIL-416).
     *
     * The push half of session-binding. A code accepted in one tab is accepted for the
     * session, so its other tabs are moved forward with it - otherwise the person would be
     * looking at two windows of one browser disagreeing about which screen they are on,
     * and typing the code again in the second would cost an attempt for nothing.
     *
     * The tabs are the SESSION's, not the parked rows' (HIL-915). The runtime list is a
     * projection and not the truth, exactly as {@see self::parkedAcceptKeys()} says of the
     * registration half: a row is written only when a socket asks for a code or handshakes
     * into a live recovery, so a tab that was open before the recovery began holds none.
     * A row naming an address the session has since left is not among them any more: the
     * move released it and sent its tab to the address field (HIL-2562). Every live socket
     * of the session is entitled to the step whether or not it was ever parked - the
     * handshake derives it from the session, which is why a reload always cured such a
     * tab - so the push reads the same two sources.
     *
     * No row is tested for the address: a socket read off the connection registry carries
     * none. The frame names the proven address and the surface that receives it drops it
     * unless that is the address on screen. Moving a screen is not granting a right - the
     * grant stays on the rows of this address, and the save reads the address off it.
     *
     * The rows stay parked: the grant is written on them and the wait is not over yet.
     * The answering connection is skipped - its caller answered it with the action reply.
     *
     * @param string $identifier Normalized address being recovered (lowercased email)
     * @param string $sessionToken Session token that just proved the code
     * @param string $initiatorAcceptKey Accept key of the connection that submitted the code
     * @throws HilosException On runtime failure
     */
    private function grantRecoveryToSession(
        string $identifier,
        string $sessionToken,
        string $initiatorAcceptKey,
    ): void {
        foreach ($this->recoveryConvergeAcceptKeys($sessionToken) as $acceptKey) {
            if ($acceptKey === $initiatorAcceptKey) {
                continue;
            }

            $this->sendToUser(
                HilosSignalConstants::HILOS_AUTH_CONVERGE,
                $acceptKey,
                new AuthConvergeSignalData($acceptKey, $identifier, AuthFlowStep::SET_PASSWORD, AuthFlowIntent::RECOVERY, null),
            );
        }
    }

    /**
     * Settles an address for everyone the moment one session saves its new password (HIL-416).
     *
     * The converge half of recovery, and the reason nobody has to be refused a code:
     * two devices may both reach the password screen, and what ends the race is the
     * save, not the code. The code is single-use, so the first save spends it and every
     * other waiter is now holding a grant that buys nothing - they are told so rather
     * than left to discover it by typing a password into a refusal.
     *
     * Where they are sent depends on whose they are, and the split is the whole of
     * session-binding seen from the other end: the tabs of the session that saved are
     * signed in along with it, so they get the done step under recovery, exactly like
     * the tab that submitted; the sessions of other devices get the identifier step
     * under sign-in, with the news that the password is already the new one. Every row
     * goes either way - the wait is over for all of them.
     *
     * No ack is marked here, and the asymmetry with {@see convergeRegistration()} is the
     * mechanism rather than an omission (HIL-422). The waiters that go to done are on the
     * saving session itself, whose sockets were all marked before it was signed in, so
     * they already carry the announcement; the waiters on OTHER sessions must NOT get one
     * - nothing was achieved on their device, and what they are owed is the inline
     * "already changed" line this method sends them.
     *
     * Every other session that waited on the address is then told the step it stands on now
     * (HIL-2561); the saving session is not, because it signs in or its second factor holds it,
     * and the frame of either follows. Nor is it when its sign-in was refused - blocked, deleted
     * or merged ({@see settleRefusedRecovery()}): the refusal frame already went to every tab of it
     * ({@see publishBlockedCardState()} and its neighbors), and the step in that frame is null,
     * because the code was spent before the PASSWORD_CHANGED frame.
     *
     * @param string $identifier Normalized address whose password was just saved (lowercased email)
     * @param string $sessionToken Session token that saved it, whose tabs go to done
     * @param string $initiatorAcceptKey Accept key of the connection that submitted the password
     * @param bool $sameSessionHeld Whether the saving session is held on its second factor, so its own tabs are
     *     released without a word - the frame that holds them follows (HIL-494)
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When a state frame cannot be named
     */
    private function convergeRecovery(
        string $identifier,
        string $sessionToken,
        string $initiatorAcceptKey,
        bool $sameSessionHeld = false,
    ): void {
        $otherSessionTokens = [];
        foreach ($this->parkedRecoveryAcceptKeys($identifier) as $acceptKey => $parkedSessionToken) {
            Hilos::$rt->hilosRecoveryWaiters->actions->release($acceptKey);
            if ($parkedSessionToken !== $sessionToken && !in_array($parkedSessionToken, $otherSessionTokens, true)) {
                $otherSessionTokens[] = $parkedSessionToken;
            }
            if ($acceptKey === $initiatorAcceptKey) {
                continue;
            }

            $isSameSession = $parkedSessionToken === $sessionToken;
            if ($isSameSession && $sameSessionHeld) {
                // The session was held on its second factor, and the frame that says so reaches
                // this tab next; a "done" in between would flash a screen it never stays on.
                continue;
            }

            $this->sendToUser(
                HilosSignalConstants::HILOS_AUTH_CONVERGE,
                $acceptKey,
                new AuthConvergeSignalData(
                    $acceptKey,
                    $identifier,
                    $isSameSession ? AuthFlowStep::DONE : AuthFlowStep::IDENTIFIER,
                    $isSameSession ? AuthFlowIntent::RECOVERY : AuthFlowIntent::LOGIN,
                    $isSameSession ? null : AuthMessages::forNoticeCode(AuthFlowOutcome::CODE_PASSWORD_ALREADY_CHANGED),
                    $isSameSession ? null : AuthFlowOutcome::CODE_PASSWORD_ALREADY_CHANGED,
                ),
            );
        }
        foreach ($otherSessionTokens as $otherSessionToken) {
            $this->publishAuthStep($otherSessionToken);
        }
    }

    /**
     * Routes one frame addressed to this library - seven from the users library, two back
     * over the project seam (HIL-622, HIL-710, HIL-729), one from whoever has something to
     * say to a browser (HIL-768), one from the framework's own Hilos users page, which holds
     * the takeover's name and forwards its write here (HIL-824), one from a person's Sessions
     * tab ending that person's sessions (HIL-1662), one from whoever is carrying
     * a code, each time the send moves (HIL-826), one from the agent holding the logins a
     * restore left (HIL-846), two about a provider sign-in a tab is waiting on and one from the
     * master about agents that are gone (HIL-1044), one from whoever wrote a block flag (HIL-289),
     * two from the admin card asking to write rights or a block (HIL-304), the password
     * change's request to end other sessions (HIL-300), a profile window's step (HIL-1182), and
     * three answers of a person's agent that wrote what this library judged (HIL-1404), and two
     * more of that agent that are only logged when refused - a credit to a refused sign-in and a
     * trust taken from ended sessions (HIL-1407). One more of that agent answers a frame of the
     * trust restriction sweep, and the master's word about agents that are gone reaches the sweep
     * too, so a person whose agent fell is not waited for (HIL-1901). The last of that agent
     * answers a trust renewal: a refusal is logged, and a pair the agent no longer found is
     * written again while the confirmation still holds (HIL-1907).
     * Account-operation answers advance correlated open erasures and prepared merges; participant
     * results remain the durable evidence of completion. A merge command parked in this process
     * is answered when that end is saved, and an open merge, including a refusal whose outcome
     * is still unset, keeps the command parked.
     *
     * The switch is the framework's rather than a project's because what each frame means
     * is: the users library ends a ceremony by saying what happened, and the order this
     * library then acts in - mark the sockets, raise the session, settle the tabs, answer -
     * is the mechanism itself (HIL-422). A project that re-implemented it could only ever
     * re-implement it differently.
     *
     * @param AgentSignalData $data Wrapped agent-signal payload
     * @param string $sender Sender in full - source, then agent type, then index, as {@see SignalSource::describe()} spells it
     * @param string $name Routed agent-signal name
     * @throws AgentUnknownSignalException When the name is not one of this library's frames
     * @throws InvalidAgentSignalPayloadException When the payload is not the one its name promises
     * @throws HilosException On database, runtime, or session failure
     * @throws RandomException When the platform CSPRNG cannot mint a rotated session token
     * @throws InvalidArgumentException When a frame or a reply cannot be named
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::HILOS_AUTH_SESSION_GRANT:
                $grant = $data->data;
                if (!$grant instanceof AuthSessionGrantSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthSessionGrantSignalData::class, $grant);
                }

                $this->grantSessionToUser($grant);

                return;

            case HilosSignalConstants::HILOS_AUTH_REGISTRATION_LANDED:
                $landed = $data->data;
                if (!$landed instanceof AuthRegistrationLandedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthRegistrationLandedSignalData::class, $landed);
                }

                $this->settleLandedRegistration($landed);

                return;

            case HilosSignalConstants::HILOS_AUTH_REGISTRATION_PROVEN:
                $proven = $data->data;
                if (!$proven instanceof AuthRegistrationProvenSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthRegistrationProvenSignalData::class, $proven);
                }

                $this->openRegistrationPasswordStep($proven);

                return;

            case HilosSignalConstants::HILOS_AUTH_RECOVERY_GRANTED:
                $recovery = $data->data;
                if (!$recovery instanceof AuthRecoveryGrantedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthRecoveryGrantedSignalData::class, $recovery);
                }

                $this->openRecoveryPasswordStep($recovery);

                return;

            case HilosSignalConstants::HILOS_PROFILE_NAME_BEGIN:
                $begin = $data->data;
                if (!$begin instanceof ProfileNameBeginSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ProfileNameBeginSignalData::class, $begin);
                }
                $this->beginProfileNameChange($begin);

                return;

            case HilosSignalConstants::HILOS_PROFILE_NAME_ADVANCE:
                $advance = $data->data;
                if (!$advance instanceof ProfileNameAdvanceSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ProfileNameAdvanceSignalData::class, $advance);
                }
                $this->advanceProfileNameChange($advance);

                return;

            case HilosSignalConstants::HILOS_PROFILE_FLOW_STEP:
                $step = $data->data;
                if (!$step instanceof ProfileFlowStepSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ProfileFlowStepSignalData::class, $step);
                }

                $this->applyProfileFlowStep($step);

                return;

            case HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE:
                $restate = $data->data;
                if (!$restate instanceof UserSessionsRestateSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserSessionsRestateSignalData::class, $restate);
                }
                $this->restateSessionsOf($restate->userId);

                return;

            case HilosSignalConstants::HILOS_TAB_SESSIONS_RESTATE:
                $tabs = $data->data;
                if (!$tabs instanceof TabSessionsRestateSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, TabSessionsRestateSignalData::class, $tabs);
                }
                $this->restateSessionsOfTabs($tabs->acceptKeys);

                return;

            case HilosSignalConstants::HILOS_AUTH_PASSWORD_CHANGED:
                $changed = $data->data;
                if (!$changed instanceof AuthPasswordChangedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthPasswordChangedSignalData::class, $changed);
                }

                $this->settleChangedPassword($changed);

                return;

            case HilosSignalConstants::HILOS_AUTH_REGISTRATION_CANCELED:
                $canceled = $data->data;
                if (!$canceled instanceof AuthRegistrationCanceledSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthRegistrationCanceledSignalData::class, $canceled);
                }

                $this->dropCanceledRegistration($canceled);

                return;

            case HilosSignalConstants::HILOS_AUTH_REGISTRATION_WAIT_MOVED:
                $registrationMoved = $data->data;
                if (!$registrationMoved instanceof AuthRegistrationWaitMovedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthRegistrationWaitMovedSignalData::class, $registrationMoved);
                }

                $this->moveRegistrationWait($registrationMoved);

                return;

            case HilosSignalConstants::HILOS_AUTH_RECOVERY_WAIT_MOVED:
                $recoveryMoved = $data->data;
                if (!$recoveryMoved instanceof AuthRecoveryWaitMovedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthRecoveryWaitMovedSignalData::class, $recoveryMoved);
                }

                $this->moveRecoveryWait($recoveryMoved);

                return;

            case HilosSignalConstants::HILOS_SESSION_REBIND:
                $rebind = $data->data;
                if (!$rebind instanceof SessionRebindSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, SessionRebindSignalData::class, $rebind);
                }

                $this->settleRequestedRebind($rebind);

                return;

            case HilosSignalConstants::HILOS_ACCOUNT_BLOCK_CHANGED:
                $blockChanged = $data->data;
                if (!$blockChanged instanceof AccountBlockChangedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AccountBlockChangedSignalData::class, $blockChanged);
                }

                $this->enforceAccountBlock($blockChanged->userId);

                return;

            case HilosSignalConstants::HILOS_SESSION_CARRYOVER_HANDOVER:
                $handover = $data->data;
                if (!$handover instanceof DeferredSessionCarryoverHandoverSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, DeferredSessionCarryoverHandoverSignalData::class, $handover);
                }

                $this->carryOverHandedOverSessions($handover);

                return;

            case HilosSignalConstants::HILOS_ACCOUNT_MERGE:
                $merge = $data->data;
                if (!$merge instanceof AccountMergeSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AccountMergeSignalData::class, $merge);
                }

                $this->handleAccountMergeRequest($merge);

                return;

            case HilosSignalConstants::HILOS_ACCOUNT_MERGE_CANCEL:
                $cancel = $data->data;
                if (!$cancel instanceof AccountMergeCancelSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AccountMergeCancelSignalData::class, $cancel);
                }
                $this->handleAccountMergeCancelRequest($cancel);

                return;

            case HilosSignalConstants::HILOS_ACCOUNT_OPERATION_ANSWER:
                $answer = $data->data;
                if (!$answer instanceof AccountOperationAnswerSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AccountOperationAnswerSignalData::class, $answer);
                }
                $this->askAccountOperation($this->afterAccountOperationAnswer($answer, $sender));
                $kind = (Hilos::$db->accountOperations[$answer->operationId] ?? null)?->kind;
                if ($kind === AccountOperationKind::Erasure) {
                    $this->settleForcePurges($answer->operationId);
                }
                if ($kind === AccountOperationKind::Merge) {
                    $this->settleAccountMergeCommands($answer->operationId);
                }

                return;

            case HilosSignalConstants::HILOS_ACCOUNT_ADMIN_SET:
                $adminSet = $data->data;
                if (!$adminSet instanceof AccountAdminSetSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AccountAdminSetSignalData::class, $adminSet);
                }

                $this->handleAdminSetRequest($adminSet);

                return;

            case HilosSignalConstants::HILOS_ACCOUNT_BLOCK_SET:
                $blockSet = $data->data;
                if (!$blockSet instanceof AccountBlockSetSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AccountBlockSetSignalData::class, $blockSet);
                }

                $this->handleBlockSetRequest($blockSet);

                return;

            case HilosSignalConstants::HILOS_USER_ADMIN_WRITE_DONE:
                $adminWritten = $data->data;
                if (!$adminWritten instanceof UserAdminWriteDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserAdminWriteDoneSignalData::class, $adminWritten);
                }

                $this->finishAdminWrite($adminWritten);

                return;

            case HilosSignalConstants::HILOS_USER_ADMIN_CREATE_DONE:
                $created = $data->data;
                if (!$created instanceof UserAdminCreateDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserAdminCreateDoneSignalData::class, $created);
                }

                $this->finishAdminCreate($created, $data->commandAttemptId);

                return;

            case HilosSignalConstants::HILOS_USER_ADMIN_COMMAND_DONE:
                $commandDone = $data->data;
                if (!$commandDone instanceof UserAdminCommandDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserAdminCommandDoneSignalData::class, $commandDone);
                }

                $this->finishAdminCommand($commandDone, $data->commandAttemptId);

                return;

            case HilosSignalConstants::HILOS_USER_BLOCK_WRITE_DONE:
                $blockWritten = $data->data;
                if (!$blockWritten instanceof UserBlockWriteDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserBlockWriteDoneSignalData::class, $blockWritten);
                }

                $this->finishBlockWrite($blockWritten);

                return;

            case HilosSignalConstants::HILOS_USER_STEP_UP_CREDIT_DONE:
                $credited = $data->data;
                if (!$credited instanceof UserStepUpCreditDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserStepUpCreditDoneSignalData::class, $credited);
                }
                if ($credited->error !== null) {
                    $this->logAgentError(
                        "Step-up credit for #{$credited->request->userId} refused: " . ($credited->errorDetail ?? $credited->error),
                    );
                }

                return;

            case HilosSignalConstants::HILOS_USER_BROWSER_TRUST_REVOKE_DONE:
                $revoked = $data->data;
                if (!$revoked instanceof UserBrowserTrustRevokeDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserBrowserTrustRevokeDoneSignalData::class, $revoked);
                }
                if ($revoked->error !== null) {
                    $this->logAgentError(
                        "Browser trust revoke for #{$revoked->request->userId} refused: " . ($revoked->errorDetail ?? $revoked->error),
                    );
                }

                return;

            case HilosSignalConstants::HILOS_USER_BROWSER_TRUST_RENEW_DONE:
                $renewal = $data->data;
                if (!$renewal instanceof UserBrowserTrustRenewDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserBrowserTrustRenewDoneSignalData::class, $renewal);
                }
                if ($renewal->error !== null) {
                    $this->logAgentError(
                        "Browser trust renewal for #{$renewal->request->userId} refused: " . ($renewal->errorDetail ?? $renewal->error),
                    );
                } elseif (!$renewal->renewed) {
                    $this->logAgentInfo("Browser trust grant for #{$renewal->request->userId} no longer applies");
                }

                return;

            case HilosSignalConstants::HILOS_USER_SECOND_FACTOR_TRUST_RESTRICT_DONE:
                $restricted = $data->data;
                if (!$restricted instanceof UserSecondFactorTrustRestrictDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserSecondFactorTrustRestrictDoneSignalData::class, $restricted);
                }

                $this->trustRestrictionSweep()->answered($restricted);

                return;

            case HilosSignalConstants::HILOS_IMPERSONATE_REQUEST:
                $impersonation = $data->data;
                if (!$impersonation instanceof ImpersonateRequestSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ImpersonateRequestSignalData::class, $impersonation);
                }

                $this->handleImpersonateRequest($impersonation);

                return;

            case HilosSignalConstants::HILOS_USER_SESSIONS_END_REQUEST:
                $endRequest = $data->data;
                if (!$endRequest instanceof UserSessionsEndRequestSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserSessionsEndRequestSignalData::class, $endRequest);
                }

                $this->handleUserSessionsEndRequest($endRequest);

                return;

            case HilosSignalConstants::HILOS_SESSION_TOAST_RAISE:
                $toast = $data->data;
                if (!$toast instanceof RaiseSessionToastSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, RaiseSessionToastSignalData::class, $toast);
                }

                $this->raiseSessionToast($toast);

                return;

            case HilosSignalConstants::HILOS_CODE_SEND_STEP:
                $sendStep = $data->data;
                if (!$sendStep instanceof CodeSendStepSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, CodeSendStepSignalData::class, $sendStep);
                }

                $this->applyCodeSendStep($sendStep);

                return;

            case HilosSignalConstants::HILOS_OAUTH_TRIP_OPENED:
                $tripOpened = $data->data;
                if (!$tripOpened instanceof OAuthTripOpenedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, OAuthTripOpenedSignalData::class, $tripOpened);
                }

                $this->openOAuthTrip($tripOpened);

                return;

            case HilosSignalConstants::HILOS_OAUTH_TRIP_ENDED:
                $tripEnded = $data->data;
                if (!$tripEnded instanceof OAuthTripEndedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, OAuthTripEndedSignalData::class, $tripEnded);
                }

                $this->endOAuthTrip($tripEnded);

                return;

            case HilosSignalConstants::HILOS_AUTH_REGISTRATION_HOLD_EXPIRED:
                $holdExpired = $data->data;
                if (!$holdExpired instanceof AuthRegistrationHoldExpiredSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthRegistrationHoldExpiredSignalData::class, $holdExpired);
                }

                $this->rollBackRegistrationWaiters($holdExpired->sessionToken, $holdExpired->identifier);

                return;

            case HilosSignalConstants::HILOS_AUTH_REGISTRATION_WAIT_HELD:
                $waitHeld = $data->data;
                if (!$waitHeld instanceof AuthRegistrationWaitHeldSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthRegistrationWaitHeldSignalData::class, $waitHeld);
                }

                $this->holdRegistrationWait($waitHeld);

                return;

            case HilosSignalConstants::HILOS_AUTH_REGISTRATION_HOLD_MOVED:
                $holdMoved = $data->data;
                if (!$holdMoved instanceof AuthRegistrationHoldMovedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthRegistrationHoldMovedSignalData::class, $holdMoved);
                }

                $this->leaveRegistrationAddress($holdMoved->sessionToken, $holdMoved->identifier, $holdMoved->initiatorAcceptKey);
                $this->publishAuthStep($holdMoved->sessionToken);

                return;

            case HilosSignalConstants::HILOS_AGENTS_GONE:
                $gone = $data->data;
                if (!$gone instanceof AgentsGoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AgentsGoneSignalData::class, $gone);
                }

                if ($this->hasSignInSurface()) {
                    $this->endOpenSignIns($this->agentTypesOf($gone->agentIds));
                    $this->trustRestrictionSweep()->gone($gone);
                }

                return;

            case HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_MISSED:
                $missed = $data->data;
                if (!$missed instanceof AuthSecondFactorMissedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthSecondFactorMissedSignalData::class, $missed);
                }

                $this->countSecondFactorMiss($missed->sessionToken);

                return;

            case HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_SETUP_PROVEN:
                $setupProven = $data->data;
                if (!$setupProven instanceof AuthSecondFactorSetupProvenSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthSecondFactorSetupProvenSignalData::class, $setupProven);
                }

                Hilos::$db->sessions->findByToken($setupProven->sessionToken)?->actions->markSecondFactorSetupProven();

                return;

            case HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_OFF:
                $secondFactorOff = $data->data;
                if (!$secondFactorOff instanceof AuthSecondFactorOffSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthSecondFactorOffSignalData::class, $secondFactorOff);
                }

                $this->forgetSecondFactor($secondFactorOff->userId);

                return;

            case HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_TRUST_DAYS_APPLY:
                $trustDays = $data->data;
                if (!$trustDays instanceof AuthSecondFactorTrustDaysApplySignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthSecondFactorTrustDaysApplySignalData::class, $trustDays);
                }

                $this->applyTrustDays($trustDays, $data->commandAttemptId);

                return;

            case HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_DISABLE_APPLY:
                $disable = $data->data;
                if (!$disable instanceof AuthSecondFactorDisableApplySignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthSecondFactorDisableApplySignalData::class, $disable);
                }

                $this->applySecondFactorDisable($disable, $data->commandAttemptId);

                return;

            case HilosSignalConstants::HILOS_AUTH_IMPERSONATION_OFF_APPLY:
                $impersonationOff = $data->data;
                if (!$impersonationOff instanceof AuthImpersonationOffApplySignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthImpersonationOffApplySignalData::class, $impersonationOff);
                }

                $this->applyImpersonationOff($impersonationOff, $data->commandAttemptId);

                return;

            case HilosSignalConstants::HILOS_AUTH_OTHER_SESSIONS_END:
                $othersEnd = $data->data;
                if (!$othersEnd instanceof AuthOtherSessionsEndSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthOtherSessionsEndSignalData::class, $othersEnd);
                }

                $this->deauthenticateOtherSessions($othersEnd->userId, $othersEnd->sessionToken, SessionAccessLossReason::PASSWORD_CHANGED);

                return;

            case HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_CANCEL:
                $cancel = $data->data;
                if (!$cancel instanceof AuthSecondFactorCancelSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthSecondFactorCancelSignalData::class, $cancel);
                }

                $this->cancelSecondFactorWait($cancel);

                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * Puts one card on a session's stack and shows it to every tab of that session (HIL-768).
     *
     * The card's name is minted HERE, which is what stops a sender from addressing one that
     * already exists: the sender says what to show and to whom, and everything about which
     * card that becomes - a new one, or one more count on the identical one already up - is
     * decided where the stack is stored. The form is the rotation ticket's, for want of a
     * reason to invent a second one.
     *
     * A session with no live socket is told NOTHING, and no row is made for it. A toast lives
     * only while somebody may be looking at it, so a card for a browser that has closed would
     * be a row waiting for a reader who, by the time they arrive, is being told about
     * something that finished long ago.
     *
     * A card is for a PERSON and not for a browser. A sign-out abandons the token (HIL-1126),
     * but a command-line takeover changes the person without rotating it. The frame therefore
     * names who it is for and compares that name with whoever is at the keyboard NOW; a
     * mismatch drops the card silently (HIL-1062).
     *
     * @param RaiseSessionToastSignalData $frame Session to tell, who it is for, and what to say
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When the toast frame cannot be named or queued
     * @throws RandomException When the platform CSPRNG cannot mint the card's name
     */
    private function raiseSessionToast(RaiseSessionToastSignalData $frame): void
    {
        $stacks = Hilos::$rt?->hilosSessionToastStacks;
        if ($stacks === null) {
            return;
        }

        $liveAcceptKeys = $this->liveAcceptKeysBySessionTokenHash()[$frame->sessionTokenHash] ?? [];
        if ($liveAcceptKeys === []) {
            return;
        }

        if ($this->resolveUserAtKeyboard($liveAcceptKeys[0]) !== $frame->addresseeUserId) {
            return;
        }

        $stacks->actions->raise(
            $frame->sessionTokenHash,
            RandomHelper::secureHex(self::TOAST_KEY_RANDOM_BYTES),
            $frame->message,
            $frame->severity,
            $frame->source,
            $frame->destination,
        );
        $this->publishSessionToasts($frame->sessionTokenHash);
    }

    /**
     * Moves one session's send-progress line, or drops the report on the floor (HIL-826).
     *
     * The one place a state of the line is written, whoever reported it. The report that OPENS
     * the line is the one carrying a session and a channel; every later one carries the ticket
     * alone, and the row it belongs to is found by that ticket - so a step of a send that has
     * since been replaced, or of an attempt that died and spoke late, moves nothing and tells
     * nobody.
     *
     * Which branch a frame takes is decided by what it CARRIES and not by its state, and the
     * difference is not academic: `queued` is reported twice over one send's life - once by the
     * caller ordering the code, and again by the mail queue when a retryable refusal puts the
     * letter back in it (Flow F2). Reading the state instead would send that second report down
     * the create path, where it names no session and is dropped, and the line would sit on
     * `sending` for the rest of the wait.
     *
     * A report for a session with no live socket still opens the line, unlike a toast: the
     * person is on the code screen, and a tab that reconnects a second later is told the line
     * by its handshake. What has no reader is a toast about something already finished; this is
     * about something still happening.
     *
     * @param CodeSendStepSignalData $frame The send that moved, and where it moved to
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When the progress frame cannot be named or queued
     */
    private function applyCodeSendStep(CodeSendStepSignalData $frame): void
    {
        $attempts = Hilos::$rt?->hilosCodeSendAttempts;
        if ($attempts === null) {
            return;
        }

        if ($frame->sessionTokenHash !== null && $frame->channel !== null) {
            $attempts->actions->start($frame->sessionTokenHash, $frame->ticket, $frame->channel, $frame->purpose);
            $this->publishCodeSendProgress($frame->sessionTokenHash);

            return;
        }

        $sessionTokenHash = $attempts->actions->advance(
            $frame->ticket,
            $frame->state,
            $frame->detail,
            $frame->reason,
            $frame->resendAt,
            $frame->expiresAt,
        );
        if ($sessionTokenHash === null) {
            return;
        }

        $this->publishCodeSendProgress($sessionTokenHash);
    }

    /**
     * Writes onto a session that it waits on registering the number a code just went to (HIL-486,
     * HIL-1044).
     *
     * The code agent learns the code went out; this library owns the session row the wait is a
     * column of, so the agent says it and the write happens here. The policy on a failure is the
     * one the agent kept while it wrote the row itself: the code DID go out, so nothing is raised -
     * a wiring refusal is logged as the error it is, and anything else as a lost wait.
     *
     * Once the wait stands, the step goes to every tab of the session (HIL-2561), under the same
     * policy: nothing is raised, a wiring refusal is logged as the error it is, and anything else
     * as tabs that could not be told.
     *
     * @param AuthRegistrationWaitHeldSignalData $frame Session and the number it waits on
     */
    private function holdRegistrationWait(AuthRegistrationWaitHeldSignalData $frame): void
    {
        $this->writeRegistrationWait($frame->sessionToken, $frame->identifier);
        try {
            $this->publishAuthStep($frame->sessionToken);
        } catch (WiringRefusal $refusal) {
            $this->logAgentError('No registration step could be told to the tabs: ' . $refusal->getMessage());
        } catch (HilosException $e) {
            $this->logAgentWarning('The registration step could not be told to the tabs: ' . $e->getMessage());
        }
    }

    /**
     * Writes onto a session row the address it waits on registering, never raising (HIL-1044).
     *
     * Both callers write it after the browser was already told its code went out, so a failure
     * here has nobody to answer and must not break the frame loop: a wiring refusal is logged as
     * the error it is, anything else as a lost wait - the policy the code agent kept while it wrote
     * the row itself.
     *
     * @param string $sessionToken Session cookie token of the waiting browser
     * @param string $identifier Normalized identifier it waits on
     */
    private function writeRegistrationWait(string $sessionToken, string $identifier): void
    {
        try {
            Hilos::$db->sessions->findByToken($sessionToken)?->actions->holdPendingRegistration($identifier);
        } catch (WiringRefusal $refusal) {
            $this->logAgentError('No registration wait could be written: ' . $refusal->getMessage());
        } catch (Throwable $e) {
            $this->logAgentWarning('A registration wait was lost: ' . $e->getMessage());
        }
    }

    /**
     * Sends one session's whole send-progress line to every tab of it (HIL-826).
     *
     * Addressed by hash through {@see AbstractAgent::sendToSession()}, exactly as the toast
     * stack is, and carrying the LINE rather than the step: a reconnect, a second tab and an
     * ordinary move are then one sentence.
     *
     * Every handshake gets one, INCLUDING the empty one, for the reason
     * {@see self::publishSessionToasts()} spells out - silence and "there is nothing on its
     * way" look the same from here and mean opposite things to a browser. A tab that comes back
     * to a registration whose send was let go must be told the line is gone, or it will sit
     * under "sending" that nothing will ever move.
     *
     * The line is read now and leaves after the commit, as {@see self::publishSessionState()} explains.
     *
     * @param string $sessionTokenHash Hash of the session cookie token being told
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When the frame cannot be named or queued outside a transaction
     */
    private function publishCodeSendProgress(string $sessionTokenHash): void
    {
        $attempts = Hilos::$rt?->hilosCodeSendAttempts;
        if ($attempts === null) {
            return;
        }

        $frame = CodeSendProgressSignalData::fromAttempt($attempts[$sessionTokenHash]);
        Database::afterCommit(fn () => $this->sendToSession(HilosSignalConstants::HILOS_CODE_SEND_PROGRESS, $sessionTokenHash, $frame));
    }

    /**
     * Takes one session's send-progress line away, and says so (HIL-826).
     *
     * Called wherever the registration wait it belongs to is let go - the hold expiring and the
     * person cancelling - because the line describes a code that the same movement has just
     * made pointless. Called too wherever the person behind the session changes - a sign-out, a
     * vacated or deauthenticated session, a takeover begun or ended (HIL-1186) - beside
     * {@see self::forgetProfileFlows()}: a profile window's line belongs to the person who asked.
     * The empty frame goes out to the tabs that are still there; a session with none loses the
     * row to {@see self::sweepCodeSendAttempts()} instead, with nobody to tell.
     *
     * Only the sign-in feature mounts the line ({@see AuthFeature::mount()}), so a project without
     * the surface has none to drop - and the sign-out paths that call this run there too.
     *
     * @param string $sessionToken Session cookie token whose line is over
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When the progress frame cannot be named or queued
     */
    private function dropCodeSendProgress(string $sessionToken): void
    {
        $attempts = $this->hasSignInSurface() ? Hilos::$rt?->hilosCodeSendAttempts : null;
        if ($attempts === null) {
            return;
        }

        $sessionTokenHash = StateProtectedModeRuntime::hashSessionToken($sessionToken);
        if (!$attempts->actions->drop($sessionTokenHash)) {
            return;
        }

        $this->publishCodeSendProgress($sessionTokenHash);
    }

    /**
     * Writes how far one profile window of a session has got, tells every tab, and answers the
     * tab that submitted (HIL-1182).
     *
     * Three steps, and the order is the mechanism - the one {@see self::openRecoveryPasswordStep()}
     * keeps. The record is written first, so a step that reads it next finds it. The whole list
     * goes to every tab of the session next, so the window open in any of them moves to the step
     * just reached. The answer to the tab that submitted goes LAST: it moves on the same frame its
     * neighbours move on, and an answer overtaking that frame would leave it with nothing to
     * move to.
     *
     * A frame that reaches no step - the flow finished, or a step naming no address or moment,
     * which the frame refuses off the wire - takes the window's record away instead.
     *
     * @param ProfileFlowStepSignalData $frame Session, window, the step reached, and the answer to give
     * @throws HilosException On database or runtime failure
     * @throws InvalidArgumentException When the list frame or the answer cannot be named or queued
     */
    private function applyProfileFlowStep(ProfileFlowStepSignalData $frame): void
    {
        $flows = Hilos::$rt?->hilosProfileFlows;
        if ($flows !== null) {
            $sessionTokenHash = StateProtectedModeRuntime::hashSessionToken($frame->sessionToken);
            if ($frame->step === null || $frame->address === null || $frame->expiresAt === null) {
                $flows->actions->drop($sessionTokenHash, $frame->operation);
            } else {
                $flows->actions->put(
                    $sessionTokenHash,
                    $frame->operation,
                    $frame->userId,
                    $frame->step,
                    $frame->address,
                    $frame->target,
                    $frame->expiresAt,
                );
            }
            $this->publishProfileFlows($sessionTokenHash);
        }

        $this->answerLibraryAction(
            $frame->initiatorAcceptKey,
            $frame->sessionToken,
            $frame->action,
            $frame->requestId,
            $frame->reply,
        );
    }

    /**
     * Ends one profile window's flow because the person discarded it (HIL-1182).
     *
     * A flow already gone - finished or discarded in another tab a moment earlier - is a quiet
     * success: what the person asked for is true, and saying "failed" would leave the window open
     * over a flow that no longer exists. So is a project with no sign-in surface, which mounts no
     * flows at all: the action is declared everywhere this library is, the windows only there.
     *
     * The list goes to the session EVEN WHEN nothing was dropped. The tick reclaims a flow whose
     * code died without a frame ({@see self::sweepProfileFlows()}), so a tab that stayed connected
     * still holds it, opens its window on it, and is refused there; the Discard that refusal asks
     * for is the moment that tab learns the flow is gone. Answering it with silence would reopen
     * the window on the same dead step until the next reconnect.
     *
     * @param string $sessionToken Session cookie token of the acting connection
     * @param string $operation Operation key of the window being discarded
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When the list frame cannot be named or queued
     */
    private function cancelProfileFlow(string $sessionToken, string $operation): void
    {
        $flows = $this->hasSignInSurface() ? Hilos::$rt?->hilosProfileFlows : null;
        if ($flows === null) {
            return;
        }

        $sessionTokenHash = StateProtectedModeRuntime::hashSessionToken($sessionToken);
        $flows->actions->drop($sessionTokenHash, $operation);
        $this->publishProfileFlows($sessionTokenHash);
    }

    /**
     * Sends one session's whole list of profile flows to every tab of it (HIL-1182).
     *
     * Addressed by hash through {@see AbstractAgent::sendToSession()}, exactly as the send-progress
     * line is, and carrying the LIST rather than the step, so a handshake, a second tab and an
     * ordinary step are one sentence. Every handshake gets one, INCLUDING the empty one, for the
     * reason {@see self::publishCodeSendProgress()} gives: a tab that comes back to a flow finished
     * while it was away must be told there is nothing left, or its window would wait on a step
     * nothing will ever move.
     *
     * The list is read now and leaves after the commit, as {@see self::publishSessionState()} explains.
     *
     * @param string $sessionTokenHash Hash of the session cookie token being told
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When the frame cannot be named or queued outside a transaction
     */
    private function publishProfileFlows(string $sessionTokenHash): void
    {
        $flows = Hilos::$rt?->hilosProfileFlows;
        if ($flows === null) {
            return;
        }

        $frame = ProfileFlowsSignalData::fromFlows($flows->forSessionTokenHash($sessionTokenHash), TimeHelper::nowMs());
        Database::afterCommit(fn () => $this->sendToSession(HilosSignalConstants::HILOS_PROFILE_FLOWS, $sessionTokenHash, $frame));
    }

    /**
     * Reserves a browser's attempt only while the validated request still names its person.
     * A second tab joins a pending attempt without moving its id or checking deadline.
     *
     * @param ProfileNameBeginSignalData $frame Validated request from the users library
     * @throws HilosException When the session, setting, attempt or frame cannot be read or written
     * @throws RandomException When the secure source cannot mint an attempt id
     */
    private function beginProfileNameChange(ProfileNameBeginSignalData $frame): void
    {
        if (!$this->hasSignInSurface()) {
            return;
        }
        try {
            $session = Hilos::$db->sessions->findByToken($frame->sessionToken);
            if ($session?->userId !== $frame->userId) {
                return;
            }
            if ($session->impersonatorUserId !== null) {
                $this->refuseProfileNameAdmission($frame, StepUpMessages::IMPERSONATED);

                return;
            }
            if ($session->expiresAt !== null && $session->expiresAt <= TimeHelper::nowMs()) {
                $this->refuseProfileNameAdmission($frame, self::SESSION_NOT_ON_CONNECTION_MESSAGE);

                return;
            }
            $standing = AccountStandingResolver::of($frame->userId);
            if ($standing->blocked || $standing->frozen) {
                $this->refuseProfileNameAdmission($frame, SignalConstants::ACTION_FAILED_REASON);

                return;
            }
            AddressablePerson::require($frame->userId);
            new StepUpGate()->require($frame->sessionToken, $frame->userId, StepUpOperationKey::CHANGE_NAME);
        } catch (ValidationException $failure) {
            $this->refuseProfileNameAdmission($frame, ActionFailureReason::forClient($failure));

            return;
        } catch (WiringRefusal $failure) {
            $this->logAgentError('Name admission could not read its sources: ' . $failure->getMessage());
            $this->refuseProfileNameAdmission($frame, SignalConstants::ACTION_FAILED_REASON);

            return;
        } catch (HilosException $failure) {
            $this->logAgentError('Name admission failed: ' . $failure->getMessage());
            $this->refuseProfileNameAdmission($frame, ActionFailureReason::forClient($failure));

            return;
        }

        $hash = StateProtectedModeRuntime::hashSessionToken($frame->sessionToken);
        $change = Hilos::$rt->hilosProfileNameChanges[$hash];
        if (RtStaleness::staleSince(StateHilosProfileNameChange::RT_COLLECTION, $hash) !== null) {
            $this->refuseProfileNameAdmission($frame, SignalConstants::ACTION_FAILED_REASON);

            return;
        }
        if ($change !== null && $change->userId === $frame->userId
            && in_array($change->phase, [StateHilosProfileNameChange::PHASE_CHECKING, StateHilosProfileNameChange::PHASE_APPLYING], true)
        ) {
            $this->publishProfileNameChange($hash, $frame->userId);

            return;
        }
        $now = TimeHelper::nowMs();
        $deadline = Hilos::hasFeature(HilosFeature::MODERATION)
            ? $now + Hilos::$setting[ModerationSettingsCatalog::CHECK_TIMEOUT_SEC]->int() * TimeConstants::MS_PER_SECOND
            : null;
        Hilos::$rt->hilosProfileNameChanges->actions->open(
            $hash, $frame->userId, RandomHelper::secureHex(self::PROFILE_NAME_REQUEST_BYTES),
            $frame->originAcceptKey, $frame->name, $now, $deadline,
        );
        if ($frame->name === Hilos::$db->users[$frame->userId]->name) {
            Hilos::$rt->hilosProfileNameChanges[$hash]->actions->complete();
        } elseif (!Hilos::hasFeature(HilosFeature::MODERATION)) {
            ExecutionContext::withOrigin($frame->originAcceptKey, Hilos::$rt->hilosProfileNameChanges[$hash]->requestId,
                fn () => Hilos::$rt->hilosProfileNameChanges[$hash]->actions->markApplying());
        }
        $this->publishProfileNameChange($hash, $frame->userId);
        if (Hilos::$rt->hilosProfileNameChanges[$hash]->phase !== StateHilosProfileNameChange::PHASE_DONE) {
            $this->sendToAgent(HilosSignalConstants::HILOS_PROFILE_NAME_CONTINUE, new ProfileNameContinueSignalData(
                $hash, Hilos::$rt->hilosProfileNameChanges[$hash]->requestId,
            ));
        }
    }

    /**
     * Answers a refused BEGIN only to the live requester, without creating or clearing an attempt.
     *
     * @param ProfileNameBeginSignalData $frame Request not yet admitted by this holder
     * @param string $reason Safe backend refusal sentence
     * @throws HilosException When the connection or refusal frame cannot be read or queued
     */
    private function refuseProfileNameAdmission(ProfileNameBeginSignalData $frame, string $reason): void
    {
        $connections = Hilos::$rt->sessionConnectionsSource();
        $connection = $connections?->get($frame->originAcceptKey);
        if ($connection?->sessionToken === $frame->sessionToken && $connection->userId === $frame->userId
            && ($collection = $connections->getCollectionName()) !== null
            && RtStaleness::staleSince($collection, $frame->originAcceptKey) === null
        ) {
            $this->sendToUser(SignalConstants::ACTION_ERROR, $frame->originAcceptKey, new PageActionErrorSignalData(
                HilosSignalConstants::PROFILE_NAME_SET, $reason,
            ));
        }
    }

    /**
     * @param ProfileNameAdvanceSignalData $frame Correlated report from the users library
     * @throws HilosException When the current attempt, session or frame cannot be read or written
     */
    private function advanceProfileNameChange(ProfileNameAdvanceSignalData $frame): void
    {
        if (!$this->hasSignInSurface()) {
            return;
        }
        $change = Hilos::$rt->hilosProfileNameChanges[$frame->sessionTokenHash];
        if ($change === null || $change->staleSince() !== null || $change->requestId !== $frame->requestId
            || !in_array($change->phase, [StateHilosProfileNameChange::PHASE_CHECKING, StateHilosProfileNameChange::PHASE_APPLYING], true)
        ) {
            return;
        }
        if (($frame->phase === StateHilosProfileNameChange::PHASE_APPLYING
                && $change->phase !== StateHilosProfileNameChange::PHASE_CHECKING)
            || ($frame->phase === StateHilosProfileNameChange::PHASE_DONE
                && $change->phase !== StateHilosProfileNameChange::PHASE_APPLYING)
        ) {
            return;
        }
        if ($this->profileNameSession($change) === null) {
            $change->actions->drop();
            $this->publishProfileNameChange($frame->sessionTokenHash, null);

            return;
        }
        if ($frame->phase === StateHilosProfileNameChange::PHASE_APPLYING) {
            if ($change->deadlineAt !== null && $change->deadlineAt <= TimeHelper::nowMs()) {
                $change->actions->refuse(ProfileNameRefusal::forReason(ModerationReason::SERVICE_UNAVAILABLE));
            } else {
                ExecutionContext::withOrigin($change->originAcceptKey, $change->requestId, fn () => $change->actions->markApplying());
                $this->sendToAgent(HilosSignalConstants::HILOS_PROFILE_NAME_CONTINUE, new ProfileNameContinueSignalData(
                    $change->sessionTokenHash, $change->requestId,
                ));
            }
        } elseif ($frame->phase === StateHilosProfileNameChange::PHASE_DONE) {
            $change->actions->complete();
        } else {
            $change->actions->refuse($frame->refusal);
        }
        $this->publishProfileNameChange($frame->sessionTokenHash, $change->userId);
        if ($change->phase === StateHilosProfileNameChange::PHASE_REFUSED) {
            $this->refuseProfileNameOrigin($change);
        }
    }

    /**
     * @param HilosProfileNameChange $change Current refused attempt
     * @param bool $stopChecking Whether the holder itself ended a pending moderation wait
     * @throws HilosException When the connection or refusal frame cannot be read or queued
     */
    private function refuseProfileNameOrigin(HilosProfileNameChange $change, bool $stopChecking = false): void
    {
        $connection = Hilos::$rt->sessionConnectionsSource()?->get($change->originAcceptKey);
        if ($connection?->sessionToken !== null && $connection->userId === $change->userId
            && StateProtectedModeRuntime::hashSessionToken($connection->sessionToken) === $change->sessionTokenHash
            && ($collection = Hilos::$rt->sessionConnectionsSource()->getCollectionName()) !== null
            && RtStaleness::staleSince($collection, $change->originAcceptKey) === null
        ) {
            if ($stopChecking) {
                $this->sendToUser(HilosSignalConstants::HILOS_MODERATION_CHECK, $change->originAcceptKey,
                    new ModerationCheckSignalData(ModerationKindKey::PROFILE_NAME, false));
            }
            $this->sendToUser(SignalConstants::ACTION_ERROR, $change->originAcceptKey, new PageActionErrorSignalData(
                HilosSignalConstants::PROFILE_NAME_SET, $change->refusal,
            ));
        }
    }

    /**
     * A public projection is addressed only to this browser's session, never the person's group.
     *
     * The snapshot is read now and leaves after the commit, as {@see self::publishSessionState()} explains.
     *
     * @param string $sessionTokenHash Browser whose snapshot is sent
     * @param ?int $userId Current person, or null when clearing an identity
     * @throws HilosException When the attempt or frame cannot be read, or queued outside a transaction
     */
    private function publishProfileNameChange(string $sessionTokenHash, ?int $userId): void
    {
        $change = Hilos::$rt->hilosProfileNameChanges[$sessionTokenHash];
        if (RtStaleness::staleSince(StateHilosProfileNameChange::RT_COLLECTION, $sessionTokenHash) !== null) {
            return;
        }
        $public = $change !== null && $change->userId === $userId ? [
            ProfileNameStateSignalData::REQUEST_ID => $change->requestId,
            ProfileNameStateSignalData::NAME => $change->name,
            ProfileNameStateSignalData::PHASE => $change->phase,
            ProfileNameStateSignalData::REFUSAL => $change->refusal,
        ] : null;
        $frame = new ProfileNameStateSignalData($userId, $public);
        Database::afterCommit(fn () => $this->sendToSession(HilosSignalConstants::HILOS_PROFILE_NAME_STATE, $sessionTokenHash, $frame));
    }

    /**
     * @param string $sessionToken Session ending or changing person
     * @throws HilosException When the attempt or clearing frame cannot be written
     */
    private function forgetProfileNameChange(string $sessionToken): void
    {
        if (!$this->hasSignInSurface()) {
            return;
        }
        $hash = StateProtectedModeRuntime::hashSessionToken($sessionToken);
        Hilos::$rt->hilosProfileNameChanges[$hash]?->actions->drop();
        $this->publishProfileNameChange($hash, null);
    }

    /**
     * Uses the existing user's session query, including a browser whose last socket closed.
     *
     * @param HilosProfileNameChange $change Attempt whose session must still belong to its person
     * @return ?Session Live, ordinary session, or null after expiry or identity loss
     * @throws HilosException When the person's sessions cannot be read
     */
    private function profileNameSession(HilosProfileNameChange $change): ?Session
    {
        foreach (Hilos::$db->sessions->findByUserId($change->userId) as $session) {
            if (StateProtectedModeRuntime::hashSessionToken($session->token) === $change->sessionTokenHash
                && $session->impersonatorUserId === null
                && ($session->expiresAt === null || $session->expiresAt > TimeHelper::nowMs())
            ) {
                return $session;
            }
        }

        return null;
    }

    /**
     * Only checking has a moderation clock. Applying waits on the existing person owner's reply.
     * Session loss is handled by owner lifecycle and session source facts, never by idle DB polling.
     *
     * @throws HilosException When an attempt or snapshot cannot be read or written
     */
    private function sweepProfileNameChanges(): void
    {
        $now = microtime(true);
        if ($now - $this->lastProfileNameSweepAt < self::PROFILE_NAME_SWEEP_INTERVAL_SECONDS) {
            return;
        }
        $this->lastProfileNameSweepAt = $now;
        foreach (Hilos::$rt->hilosProfileNameChanges as $change) {
            if ($change->staleSince() !== null) {
                continue;
            }
            if ($change->phase === StateHilosProfileNameChange::PHASE_CHECKING
                && $change->deadlineAt !== null && $change->deadlineAt <= TimeHelper::nowMs()
            ) {
                $change->actions->refuse(ProfileNameRefusal::forReason(ModerationReason::SERVICE_UNAVAILABLE));
                $this->publishProfileNameChange($change->sessionTokenHash, $change->userId);
                $this->refuseProfileNameOrigin($change, stopChecking: true);
            }
        }
    }

    /**
     * Tells the one tab that connected which operations its session has a live identity
     * confirmation of, when it has any (HIL-1330).
     *
     * Only this tab: the others heard of every confirmation the moment it was written
     * ({@see StepUpConfirmations::record()}), and this one may have been away then - a background
     * tab of a phone - and still be standing on the step. Never the empty frame: the browser keeps
     * no list to take anything away from, so an empty one would say nothing. A session with nobody
     * in it - neither a signed-in person nor a blocked one on the card - is not asked at all.
     *
     * @param string $acceptKey Connection that has just connected
     * @param Session $session Session the connection presented
     * @param string $sessionTokenHash Hash of that session's cookie token
     * @throws DatabaseException When the confirmations cannot be read
     * @throws InvalidArgumentException When the query is invalid, or the frame cannot be named or queued
     */
    private function publishStepUpConfirmations(string $acceptKey, Session $session, string $sessionTokenHash): void
    {
        if ($session->userId === null && $session->blockedUserId === null) {
            return;
        }

        $frame = StepUpConfirmations::frameFor($sessionTokenHash);
        if ($frame->operations === []) {
            return;
        }

        $this->sendToUser(HilosSignalConstants::HILOS_STEP_UP_CONFIRMED, $acceptKey, $frame);
    }

    /**
     * Takes every profile flow of a session away because the session has changed person, and
     * says so (HIL-1182).
     *
     * Called wherever the toast stack is forgotten and where a takeover starts or ends: a proof
     * belongs to the person who gave it, and whoever the session is now gave none. Nothing is sent
     * for a session that had nothing going. Those places run in a project with no sign-in surface
     * too, where the flows are not mounted at all, and there is nothing to forget.
     *
     * @param string $sessionToken Session cookie token whose person changed
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When the list frame cannot be named or queued
     */
    private function forgetProfileFlows(string $sessionToken): void
    {
        $flows = $this->hasSignInSurface() ? Hilos::$rt?->hilosProfileFlows : null;
        if ($flows === null) {
            return;
        }

        $sessionTokenHash = StateProtectedModeRuntime::hashSessionToken($sessionToken);
        if ($flows->actions->forget($sessionTokenHash)) {
            $this->publishProfileFlows($sessionTokenHash);
        }
    }

    /**
     * Takes one card off a session's stack because a person closed it.
     *
     * @param string $sessionToken Session cookie token of the acting connection
     * @param string $key Name of the card being closed
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When the toast frame cannot be named or queued
     */
    private function dismissSessionToast(string $sessionToken, string $key): void
    {
        $stacks = Hilos::$rt?->hilosSessionToastStacks;
        if ($stacks === null) {
            return;
        }

        $sessionTokenHash = StateProtectedModeRuntime::hashSessionToken($sessionToken);
        if ($stacks->actions->dismiss($sessionTokenHash, $key)) {
            $this->publishSessionToasts($sessionTokenHash);
        }
    }

    /**
     * Takes a session's whole stack away because the session has lost its person (HIL-916).
     *
     * @param string $sessionToken Session cookie token of the session reverted to anonymous
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When the toast frame cannot be named or queued
     */
    private function forgetSessionToasts(string $sessionToken): void
    {
        $stacks = Hilos::$rt?->hilosSessionToastStacks;
        if ($stacks === null) {
            return;
        }

        $sessionTokenHash = StateProtectedModeRuntime::hashSessionToken($sessionToken);
        if ($stacks->actions->forget($sessionTokenHash)) {
            $this->publishSessionToasts($sessionTokenHash);
        }
    }

    /**
     * Notes that one tab's countdown for a card has finished, then re-decides the stack.
     *
     * The write and the judgement are two steps because they answer different questions, and
     * the second one has to weigh what the first tab cannot see: a cursor resting on the stack
     * in another window holds every card in it, so a countdown that finished here waits.
     *
     * @param string $sessionToken Session cookie token of the acting connection
     * @param string $key Name of the card whose countdown finished
     * @param string $acceptKey Accept key of the tab reporting it
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When the toast frame cannot be named or queued
     */
    private function reportSessionToastExpired(string $sessionToken, string $key, string $acceptKey): void
    {
        $stacks = Hilos::$rt?->hilosSessionToastStacks;
        if ($stacks === null) {
            return;
        }

        $sessionTokenHash = StateProtectedModeRuntime::hashSessionToken($sessionToken);
        $stacks->actions->markExpired($sessionTokenHash, $key, $acceptKey);
        if ($stacks->actions->settle($sessionTokenHash, $this->sessionConnectionKeys($sessionToken))) {
            $this->publishSessionToasts($sessionTokenHash);
        }
    }

    /**
     * Notes whether the stack is being read in one tab, and lets go of what was waiting on it.
     *
     * A hold ending is re-decided at once rather than left to the next tick: the ticket says a
     * neighbour's finished countdown WAITS instead of firing, so the moment the last reader
     * leaves is the moment it fires. Taking a hold changes nothing by itself - nothing can go
     * away while somebody is reading - so only the releasing edge asks for a judgement.
     *
     * @param string $sessionToken Session cookie token of the acting connection
     * @param string $acceptKey Accept key of the tab that started or stopped reading
     * @param bool $reading Whether that tab is reading the stack now
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When the toast frame cannot be named or queued
     */
    private function setSessionToastReading(string $sessionToken, string $acceptKey, bool $reading): void
    {
        $stacks = Hilos::$rt?->hilosSessionToastStacks;
        if ($stacks === null) {
            return;
        }

        $sessionTokenHash = StateProtectedModeRuntime::hashSessionToken($sessionToken);
        $stacks->actions->setReading($sessionTokenHash, $acceptKey, $reading);
        if ($reading) {
            return;
        }

        if ($stacks->actions->settle($sessionTokenHash, $this->sessionConnectionKeys($sessionToken))) {
            $this->publishSessionToasts($sessionTokenHash);
        }
    }

    /**
     * Makes one session say what a project asked it to say (HIL-710).
     *
     * The whole of the way back over the seam. The frame names the TARGET state, so the
     * operation falls out of it rather than being carried beside it: a null user is a
     * sign-out, any other is a bind. The impersonation marker is written FIRST, exactly
     * where the single-process version wrote it, because the identity that goes out on the
     * frame below reads it - a marker set afterwards would announce the takeover one frame
     * late, and a marker cleared afterwards would announce it one frame too long.
     *
     * The marker is written only on a bind, and only when it actually changes. A sign-out
     * lowers it with the person inside {@see SessionActions::rotateTokenAndUnbindUser()} (HIL-1061), so
     * whatever marker a sign-out frame names is not written - and must not be, because
     * signing out an already anonymous session is a no-op that would never lower it; a row
     * re-synced for nothing would fan out to every reader of it.
     *
     * The operator is answered from HERE and not by the project that asked, which is the
     * point of carrying a correlation id at all: after the split nobody else can see what
     * happened, so the project would have had to answer "accepted" and leave a mistyped
     * token looking like a success.
     *
     * A browser action that ends in a rebind - Stop, leaving a takeover (HIL-1064) - hands its
     * request id and name here beside the frame, and the answer then rides the state frame the
     * bind publishes, behind the identity it announces, exactly as a sign-out's does. They stay
     * off the frame itself: {@see SessionRebindSignalData} is the wire frame a project sends,
     * and a browser's request id is not the project's to carry.
     *
     * @param SessionRebindSignalData $frame Session, the state it must reach, and whom to answer
     * @param ?string $requestId Request id of the action waiting on this ending, or null when nobody waits
     * @param ?string $action Action name the state frame answers, or null when it answers none
     * @throws HilosException On database or runtime failure
     * @throws RandomException When the platform CSPRNG cannot mint a rotated session token
     * @throws InvalidArgumentException When the state frame or the reply cannot be named
     */
    private function rebindSession(SessionRebindSignalData $frame, ?string $requestId = null, ?string $action = null): void
    {
        $session = Hilos::$db->sessions->findByToken($frame->sessionToken);
        if ($session === null) {
            $this->replyToRebind($frame, 'No session for that token');

            return;
        }

        $wasImpersonating = $session->impersonatorUserId !== null;
        if ($frame->userId !== null && $session->impersonatorUserId !== $frame->impersonatorUserId) {
            $session->actions->setImpersonator($frame->impersonatorUserId);
        }

        $liveToken = $frame->userId === null
            ? $this->deauthenticateSessionAndNameToken($frame->sessionToken, $frame->initiatorAcceptKey)
            : $this->authenticateSession(
                $frame->sessionToken,
                $frame->userId,
                $frame->initiatorAcceptKey,
                requestId: $requestId,
                action: $action,
                recordPersonSignIn: !$wasImpersonating && $frame->impersonatorUserId === null,
            );

        $this->replyToRebind($frame, null, $liveToken ?? $frame->sessionToken);
    }

    /**
     * Answers a project's rebind request on the channel that is waiting for it.
     *
     * @param SessionRebindSignalData $frame Requested binding and reply address
     * @throws HilosException When the session cannot be read or written or the answer cannot be sent
     * @throws RandomException When the platform CSPRNG cannot mint a rotated session token
     */
    private function settleRequestedRebind(SessionRebindSignalData $frame): void
    {
        try {
            $this->rebindSession($frame);
        } catch (AccountMergedSignInException $refusal) {
            if ($frame->correlationId !== null) {
                $this->replyToRebind($frame, $refusal->getMessage());

                return;
            }
            $this->publishMergingSignInRefusal(
                Hilos::$db->sessions->findByToken($frame->sessionToken),
                $frame->initiatorAcceptKey,
                null,
                null,
            );
        }
    }

    /**
     * Names the token a sign-out moved the session onto, for the rebind reply.
     * An already anonymous session still answers to the token that came in.
     *
     * @param string $sessionToken Session cookie token to revert to anonymous
     * @param ?string $holderAcceptKey Tab to receive the ticket, or null to choose a live tab
     * @return string Token the session answers to after the sign-out
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws HilosException On database or runtime failure
     */
    private function deauthenticateSessionAndNameToken(string $sessionToken, ?string $holderAcceptKey): string
    {
        return $this->deauthenticateSession($sessionToken, holderAcceptKey: $holderAcceptKey) ?? $sessionToken;
    }

    /**
     * Tells the operator behind a rebind what became of the session, when one is waiting.
     *
     * Nothing is sent for a frame carrying no correlation id: the same rebind is asked for
     * by a browser action, whose answer is the identity frame itself.
     *
     * @param SessionRebindSignalData $frame Rebind that was carried out or refused
     * @param ?string $error Why it was refused, or null when it was carried out
     * @param ?string $liveToken Token the session answers to now, or null when it was refused
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     * @throws HilosException When the session read-back fails
     */
    private function replyToRebind(SessionRebindSignalData $frame, ?string $error, ?string $liveToken = null): void
    {
        $correlationId = $frame->correlationId;
        if ($correlationId === null) {
            return;
        }

        if ($error !== null) {
            $this->replyToCommand(CommandReplyDTO::error($correlationId, $error));

            return;
        }

        $session = $liveToken === null ? null : Hilos::$db->sessions->findByToken($liveToken);
        $this->replyToCommand(CommandReplyDTO::ok($correlationId, [
            SessionRebindConstants::FIELD_SESSION_TOKEN => $liveToken,
            SessionRebindConstants::FIELD_USER_ID => $session?->userId,
            SessionRebindConstants::FIELD_IMPERSONATOR_USER_ID => $session?->impersonatorUserId,
        ]));
    }

    /**
     * Runs one of the page-independent controls a browser has over its own session.
     *
     * Every one of them takes its session from the ACTING connection, read off the project's
     * own connection rows - which this library may read but never write. A connection carrying
     * no session is refused for every control, because there is nothing to end, dismiss, vacate or
     * answer about, and returning was read by the browser as having done it (HIL-730). Signing
     * out is not the exception it looks like: the token is gone from the runtime but the cookie
     * is still in the browser, so "you are signed out" would be undone by the next reload.
     *
     * One sentence covers them all, because the reason is not about the action: the connection
     * does not carry a session.
     *
     * Most do not answer here. Logout, erase, dismissing an ack and ending a takeover finish
     * in a state frame which the project puts on the wire, so the answer leaves behind the
     * identity it announces (HIL-622). Ending a takeover reaches that frame through the rebind,
     * and its request id travels with it (HIL-1064); the correlation id it hands the core is
     * still null for a browser, and only an operator on the command socket has one (HIL-729).
     * The three toast controls finish in a toast frame instead (HIL-768), and it goes to the
     * whole SESSION rather than to the tab that spoke: the tabs agreeing is the answer, and a
     * tab that only heard about its own click would be the disagreement again.
     *
     * The erase on /privacy (HIL-839) is the fourth of the frame-answered kind, and the one
     * that needs the frame most: it ends this browser's session and mints a replacement, so
     * the answer travels with the ticket the browser trades for its new cookie.
     *
     * STARTING a takeover is no longer among them (HIL-824): it is closed by more than "you
     * have a session", so the name stands on {@see AbstractHilosUserPage} and only the write
     * arrives here, on {@see HilosSignalConstants::HILOS_IMPERSONATE_REQUEST}.
     *
     * The presentation of a provider sign-in's key (HIL-1044) is the one that DOES answer here,
     * and only with whether the key is known: the outcome it hands over leaves on its own frame
     * - the result signal, or the state frame of a sign-in - exactly as it would have without a
     * reconnect, and the tab reads it the same way.
     * Ending one other session or all others is the exception: the target sessions receive
     * their state frames, while the acting tab receives the ordinary tracked action ack. So does
     * the Discard of a profile window (HIL-1182); the windows of the other tabs close on the list
     * frame it sends the whole session.
     *
     * @param string $acceptKey Accept key of the connection that submitted
     * @param string $action Owned action name from {@see AGENT_ACTIONS}
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO Null except for the trip presentation's domain reply
     * @throws SessionNotOnConnectionException When the acting connection carries no session
     * @throws AgentUnknownActionException When the action is not one this library owns
     * @throws InvalidActionPayloadException When the payload does not match the action name
     * @throws ValidationException When the session asked to leave a takeover is in none
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws RandomException When the platform CSPRNG cannot mint a rotated session token
     * @throws HilosException When ending the session exposes database or runtime failure
     */
    public function onAgentAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        $sessionToken = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey)?->sessionToken;
        if ($sessionToken === null || $sessionToken === '') {
            throw new SessionNotOnConnectionException(self::SESSION_NOT_ON_CONNECTION_MESSAGE);
        }

        switch ($action) {
            case HilosSignalConstants::HILOS_LOGOUT:
                if (!$dto instanceof LogoutActionDTO) {
                    throw new InvalidActionPayloadException($action, LogoutActionDTO::class, $dto);
                }
                $this->deauthenticateSession($sessionToken, $this->currentActionRequestId(), $action, $acceptKey);

                return null;

            case HilosSignalConstants::HILOS_SESSION_END:
                if (!$dto instanceof SessionEndActionDTO) {
                    throw new InvalidActionPayloadException($action, SessionEndActionDTO::class, $dto);
                }
                $this->endSession($sessionToken, $dto->sessionId);

                return null;

            case HilosSignalConstants::HILOS_SESSIONS_END_OTHERS:
                if (!$dto instanceof SessionsEndOthersActionDTO) {
                    throw new InvalidActionPayloadException($action, SessionsEndOthersActionDTO::class, $dto);
                }
                $this->endOtherSessions($sessionToken);

                return null;

            case HilosSignalConstants::HILOS_BROWSER_ERASE:
                if (!$dto instanceof BrowserEraseActionDTO) {
                    throw new InvalidActionPayloadException($action, BrowserEraseActionDTO::class, $dto);
                }
                $this->eraseBrowser($sessionToken, $acceptKey, $this->currentActionRequestId());

                return null;

            case HilosSignalConstants::HILOS_DISMISS_SESSION_ACK:
                if (!$dto instanceof DismissSessionAckActionDTO) {
                    throw new InvalidActionPayloadException($action, DismissSessionAckActionDTO::class, $dto);
                }
                $this->clearSessionAck($sessionToken, $acceptKey, $this->currentActionRequestId(), $action);

                return null;

            case HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE:
                if (!$dto instanceof GuestLanguageChoiceActionDTO) {
                    throw new InvalidActionPayloadException($action, GuestLanguageChoiceActionDTO::class, $dto);
                }
                $this->chooseGuestLanguage($sessionToken, $acceptKey, $dto, $this->currentActionRequestId(), $action);

                return null;

            case HilosSignalConstants::HILOS_DISMISS_ACCOUNT_BLOCKED:
                if (!$dto instanceof DismissAccountBlockedActionDTO) {
                    throw new InvalidActionPayloadException($action, DismissAccountBlockedActionDTO::class, $dto);
                }
                $this->dismissAccountBlocked($sessionToken, $acceptKey, $this->currentActionRequestId(), $action);

                return null;

            case HilosSignalConstants::HILOS_IMPERSONATE_STOP:
                if (!$dto instanceof ImpersonateStopActionDTO) {
                    throw new InvalidActionPayloadException($action, ImpersonateStopActionDTO::class, $dto);
                }
                $this->stopImpersonation($sessionToken, $acceptKey, null, $this->currentActionRequestId(), $action);

                return null;

            case HilosSignalConstants::HILOS_TOAST_DISMISS:
                if (!$dto instanceof DismissSessionToastActionDTO) {
                    throw new InvalidActionPayloadException($action, DismissSessionToastActionDTO::class, $dto);
                }
                $this->dismissSessionToast($sessionToken, $dto->key);

                return null;

            case HilosSignalConstants::HILOS_TOAST_EXPIRED:
                if (!$dto instanceof SessionToastExpiredActionDTO) {
                    throw new InvalidActionPayloadException($action, SessionToastExpiredActionDTO::class, $dto);
                }
                $this->reportSessionToastExpired($sessionToken, $dto->key, $acceptKey);

                return null;

            case HilosSignalConstants::HILOS_TOAST_READING:
                if (!$dto instanceof SessionToastReadingActionDTO) {
                    throw new InvalidActionPayloadException($action, SessionToastReadingActionDTO::class, $dto);
                }
                $this->setSessionToastReading($sessionToken, $acceptKey, $dto->reading);

                return null;

            case HilosSignalConstants::HILOS_OAUTH_RESUME:
                if (!$dto instanceof OAuthResumeActionDTO) {
                    throw new InvalidActionPayloadException($action, OAuthResumeActionDTO::class, $dto);
                }

                return $this->resumeOAuthTrip($sessionToken, $acceptKey, $dto->tripKey);

            case HilosSignalConstants::HILOS_PROFILE_FLOW_CANCEL:
                if (!$dto instanceof ProfileFlowCancelActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileFlowCancelActionDTO::class, $dto);
                }
                $this->cancelProfileFlow($sessionToken, $dto->operation);

                return null;

            default:
                throw new AgentUnknownActionException("Unknown action: {$action}");
        }
    }

    /**
     * Routes a CLI command sent to this library.
     *
     * The names of {@see self::AGENT_COMMANDS}; anything else gets an error reply
     * rather than silence, because the socket parks the caller until it is answered.
     *
     * @param CommandRequestDTO $data Command request payload
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused)
     * @throws InvalidArgumentException When the reply carries an empty correlation id, or a substituted country is not two uppercase letters
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        if ($data->command === CliCommands::I18N_TEST_CONNECTION_COUNTRY) {
            $this->handleConnectionCountryCommand($data);

            return;
        }

        if ($data->command === CliCommands::SESSION_TEST_BIND) {
            $this->handleTestSessionBindCommand($data);

            return;
        }

        if ($data->command === CliCommands::ADMIN_CREATE) {
            $this->handleAdminCreateCommand($data);

            return;
        }

        if ($data->command === CliCommands::ADMIN_GRANT || $data->command === CliCommands::ADMIN_REVOKE) {
            $this->handleAdminGrantCommand($data);

            return;
        }

        if ($data->command === CliCommands::IMPERSONATE_START) {
            $this->handleImpersonateStartCommand($data);

            return;
        }

        if ($data->command === CliCommands::IMPERSONATE_STOP) {
            $this->handleImpersonateStopCommand($data);

            return;
        }

        if ($data->command === CliCommands::ACCOUNT_MERGE) {
            $this->handleAccountMergeCommand($data);

            return;
        }

        if ($data->command === CliCommands::ACCOUNT_TEST_FORCE_PURGE) {
            $this->handleForcePurgeCommand($data);

            return;
        }

        $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown command: {$data->command}"));
    }

    /**
     * The one IP-to-country lookup of this holder, built on the first ask.
     *
     * The handshake and {@see CliCommands::I18N_TEST_CONNECTION_COUNTRY} share it, so a substitute
     * set by the command is what the next handshake reads.
     *
     * @return IpCountryFile Lookup held for the life of this agent
     */
    private function ipCountryFile(): IpCountryFile
    {
        return $this->ipCountryFile ??= new IpCountryFile();
    }

    /**
     * Resolves the connection country for a handshake, dropping it when the IP country and the
     * browser time zone's country are both known and differ (HIL-2917).
     *
     * Uses only the normalized browser time zone of this connection; an unknown IP country or a
     * missing or countryless time zone never refuses the handshake and never synthesizes a country
     * from the time zone.
     *
     * @param ?string $clientIp Client address from the transport, or null when absent
     * @param ?string $browserTimeZone Normalized browser time zone of this connection, or null
     * @return ?string ISO 3166-1 alpha-2 country code for the connection, or null when unknown or skipped
     */
    private function connectionCountryForHandshake(?string $clientIp, ?string $browserTimeZone): ?string
    {
        $ipCountry = $this->ipCountryFile()->countryOf($clientIp);
        if ($ipCountry === null) {
            return null;
        }

        $timeZoneCountry = BrowserTimeZone::countryCode($browserTimeZone);
        if ($timeZoneCountry !== null && $timeZoneCountry !== $ipCountry) {
            return null;
        }

        return $ipCountry;
    }

    /**
     * Sets or clears the connection-country substitute on this holder's lookup.
     *
     * Test-only: {@see CliCommands::I18N_TEST_CONNECTION_COUNTRY}. The payload is one key, a
     * two-letter country or null. Anything else is refused and the lookup is left as it was.
     *
     * @param CommandRequestDTO $data Command request carrying the country
     * @throws InvalidArgumentException When the reply carries an empty correlation id, or the country is not two uppercase letters
     */
    private function handleConnectionCountryCommand(CommandRequestDTO $data): void
    {
        $country = $data->payload[I18nTestCommandConstants::FIELD_COUNTRY] ?? null;
        $accepted = count($data->payload) === 1
            && array_key_exists(I18nTestCommandConstants::FIELD_COUNTRY, $data->payload)
            && (
                $country === null
                || (is_string($country) && preg_match('/^[A-Z]{2}$/D', $country) === 1)
            );
        if (!$accepted) {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                'Connection country must be two uppercase letters or null',
            ));

            return;
        }

        $previous = $this->ipCountryFile()->overrideCountryForTest(is_string($country) ? $country : null);
        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            I18nTestCommandConstants::FIELD_COUNTRY => $country,
            I18nTestCommandConstants::FIELD_PREVIOUS => $previous,
        ]));
    }

    /**
     * @param CommandRequestDTO $data Idle browser and existing person to bind
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function handleTestSessionBindCommand(CommandRequestDTO $data): void
    {
        $token = $data->payload[TestUserCommandConstants::FIELD_SESSION_TOKEN] ?? null;
        $userId = $data->payload[TestUserCommandConstants::FIELD_USER_ID] ?? null;
        if (!is_string($token) || !is_int($userId) || $userId <= 0) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Fixture bind requires a token and positive integer user id'));

            return;
        }

        try {
            SessionToken::ensureValid($token);
            $session = Hilos::$db->sessions->findByToken($token);
            if ($session === null) {
                throw new ValidationException('No session for that token');
            }
            if ($session->userId !== null || $session->impersonatorUserId !== null
                || $session->pendingRegistrationIdentifier !== null || $session->pendingSecondFactorUserId !== null
                || $session->pendingAck !== null || $session->blockedUserId !== null) {
                throw new ValidationException('Fixture bind requires an idle anonymous session');
            }
            AddressablePerson::require($userId);
            if (Hilos::$db->users[$userId]->block !== false) {
                throw new ValidationException('Cannot bind a blocked user');
            }

            $liveToken = $this->authenticateSession($token, $userId, null, recordPersonSignIn: true, announceSignIn: false);
            $liveSession = $liveToken === null ? null : Hilos::$db->sessions->findByToken($liveToken);
            if ($liveSession === null || $liveToken !== $token || $liveSession->userId !== $userId) {
                throw new ValidationException('Fixture session was not bound');
            }
            $sessionId = $liveSession->id;
        } catch (WiringRefusal $refusal) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Cannot read fixture data here: ' . $refusal->getMessage()));

            return;
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            TestUserCommandConstants::FIELD_SESSION_ID => $sessionId,
            TestUserCommandConstants::FIELD_USER_ID => $userId,
        ]));
    }

    /**
     * Runs {@see CliCommands::IMPERSONATE_START} for an operator: reads the session token and
     * the target off the command payload and hands the core the correlation id to answer on.
     *
     * Only a REFUSAL is answered here. What the session actually became is reported from
     * where it was written ({@see self::replyToRebind()}), which carries the token the
     * session answers to afterwards - a rotated one, when the bind rotated it. Answering
     * "accepted" from here instead would make a mistyped token look like a success.
     *
     * Every failure is caught, including the refusal of
     * {@see self::assertImpersonationAllowed()}: a command failure that reached the worker
     * loop would leave the operator parked on the socket with nothing coming back.
     *
     * @param CommandRequestDTO $data Command request carrying the session token and target user id
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function handleImpersonateStartCommand(CommandRequestDTO $data): void
    {
        // The command socket authenticates nobody, so the payload is whatever was typed at
        // it; an absent token names no session and an absent target no user, and the guards
        // below refuse both rather than reading them as a blank session and a user id of 0.
        // external-boundary: an operator's command line, refused by the guards below
        $sessionToken = (string)($data->payload[AdminCommandConstants::FIELD_SESSION_TOKEN] ?? '');
        $targetUserId = (int)($data->payload[AdminCommandConstants::FIELD_TARGET_USER_ID] ?? 0);

        try {
            $this->startImpersonation($sessionToken, $targetUserId, null, $data->correlationId);
        } catch (Throwable $e) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $e->getMessage()));
        }
    }

    /**
     * Runs {@see CliCommands::IMPERSONATE_STOP} for an operator: reads the session token off
     * the command payload and hands the core the correlation id to answer on.
     *
     * Answers a refusal only, for the reason {@see self::handleImpersonateStartCommand()}
     * gives; the administrator the session goes back to is read off the row and reported
     * from there.
     *
     * @param CommandRequestDTO $data Command request carrying the session token
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function handleImpersonateStopCommand(CommandRequestDTO $data): void
    {
        // external-boundary: an operator's command line, refused by the guards below
        $sessionToken = (string)($data->payload[AdminCommandConstants::FIELD_SESSION_TOKEN] ?? '');

        try {
            $this->stopImpersonation($sessionToken, null, $data->correlationId);
        } catch (Throwable $e) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $e->getMessage()));
        }
    }

    /**
     * Runs one takeover for the admin page that forwarded it, and answers that page (HIL-824).
     *
     * The write half of the browser entrance. The page carries the ADMIN level and has already
     * spent it, so what is left here is the work and the guards only the owner of a session can
     * run. Who is ASKING is still read off the connection that submitted, exactly as it was
     * while the action stood on this library: the payload names whom to become and never who
     * wants it.
     *
     * A refusal comes back on the answering frame rather than as a throw. Outside a page there
     * is no dispatcher hook to turn a throw into an ack, so a throw here would leave the admin's
     * deferred submit waiting for its own timeout with nothing to show. Everything is caught for
     * that reason, a database failure among it - the one failure that is not a guard refusing
     * and would otherwise be the silent case. A guard's sentence travels whole; any
     * other failure travels as the placeholder with its class and text beside it, through the
     * same door a page action's failure passes, and is logged here.
     *
     * A success says nothing beyond the frame: what the person sees is the rebound session's
     * own state, published from where it was written.
     *
     * Before the guards, the administrator is re-checked and their fresh confirmation of the
     * takeover is asked when an administrator switched the operation on
     * ({@see AskingAdministrator::confirmed()}, HIL-1170): it is declared off, because "Stop"
     * returns everything in one action. The command-line way stands outside it - the operator at
     * the console has nothing to confirm with.
     *
     * @param ImpersonateRequestSignalData $request Whom to become, and the admin waiting on the answer
     * @throws InvalidArgumentException When the answering frame cannot be named
     */
    private function handleImpersonateRequest(ImpersonateRequestSignalData $request): void
    {
        $sessionToken = Hilos::$rt?->sessionConnectionsSource()?->get($request->acceptKey)?->sessionToken;
        if ($sessionToken === null || $sessionToken === '') {
            $this->answerImpersonate($request, ActionRefusal::said(self::SESSION_NOT_ON_CONNECTION_MESSAGE));

            return;
        }

        try {
            AskingAdministrator::confirmed($request->acceptKey, StepUpOperationKey::IMPERSONATE);
            $this->startImpersonation($sessionToken, $request->targetUserId, $request->acceptKey, null);
        } catch (Throwable $e) {
            $refusal = ActionRefusal::fromThrowable($e);
            if ($refusal->isInternal()) {
                $this->logAgentError("Impersonation of user #{$request->targetUserId} failed: {$e->getMessage()}");
            }
            $this->answerImpersonate($request, $refusal);

            return;
        }

        $this->answerImpersonate($request, null);
    }

    /**
     * Sends one takeover outcome back over the seam it arrived on, under the name the request named.
     *
     * @param ImpersonateRequestSignalData $request The request being answered, for whom to answer
     * @param ?ActionRefusal $refusal Why the takeover was refused, or null when it happened
     * @throws InvalidArgumentException When the frame cannot be named
     */
    private function answerImpersonate(ImpersonateRequestSignalData $request, ?ActionRefusal $refusal): void
    {
        $this->sendToAgent($request->replySignal, HandoverAnswerSignalData::to($request, $refusal));
    }

    /**
     * Ends one or every session of a person for the administrator on that person's card, and answers the card (HIL-1662).
     *
     * The write half of the Sessions tab's two buttons. The page carries the ADMIN level and has
     * spent it, so the administrator is re-checked here, on the connection that pressed, and their
     * fresh confirmation of {@see StepUpOperationKey::END_USER_SESSIONS} is asked before anything
     * else ({@see AskingAdministrator::confirmed()}); a person gone or folded into another account is
     * refused next ({@see AddressablePerson::require()}). Rights lost or a confirmation run out while
     * the frame travelled come back as the refusal, and nothing is ended.
     *
     * A refusal comes back on the answering frame rather than as a throw, as it does for the
     * takeover ({@see self::handleImpersonateRequest()}): outside a page no dispatcher turns a throw
     * into the card's ack. A sentence written for the person travels whole, any other failure as the
     * placeholder with its class and text beside it, logged here. A wiring refusal is not answered
     * but left to the source recovery, as the card's other writes leave it.
     *
     * The answer leaves only once the sessions are ended, with a sentence composed here, because the
     * number ended is known only now. An administrator ending their own sessions ends the tab that
     * pressed too; that tab learns it first from its own session state.
     *
     * @param UserSessionsEndRequestSignalData $request Whose sessions, which one, and the administrator waiting
     * @throws WiringRefusal When this worker cannot access a required source
     * @throws InvalidArgumentException When the answer frame cannot be named or queued
     */
    private function handleUserSessionsEndRequest(UserSessionsEndRequestSignalData $request): void
    {
        try {
            AskingAdministrator::confirmed($request->acceptKey, StepUpOperationKey::END_USER_SESSIONS);
            AddressablePerson::require($request->userId);
            $successMessage = $request->sessionId === null
                ? $this->endEverySessionOf($request->userId, $request->acceptKey)
                : $this->endOneSessionOf($request->userId, $request->sessionId);
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $e) {
            $refusal = ActionRefusal::fromThrowable($e);
            if ($refusal->isInternal()) {
                $this->logAgentError("Ending sessions of #{$request->userId} failed: {$e->getMessage()}");
            }
            $this->sendToAgent($request->replySignal, HandoverAnswerSignalData::to($request, $refusal));

            return;
        }

        $this->sendToAgent($request->replySignal, self::handoverAnswer($request, $successMessage, null, null, null));
    }

    /**
     * Ends an ordinary or outgoing session completely and asks away the person's browser trust.
     * Incoming impersonations return to their administrators with trust intact. A row no longer
     * bound to the person in either direction is refused as already ended: the id the card listed
     * must not reach whoever holds that row now.
     *
     * @param int $userId Person the session has to stand for
     * @param int $sessionId Session row to end
     * @return string Sentence the administrator is answered with
     * @throws ValidationException When the session no longer stands for the person
     * @throws InvalidArgumentException When a state frame or the ask to the person's agent cannot be named or queued
     * @throws RandomException When the platform CSPRNG cannot mint a rotated session token
     * @throws HilosException On database or runtime failure
     */
    private function endOneSessionOf(int $userId, int $sessionId): string
    {
        $session = Hilos::$db->sessions[$sessionId] ?? null;
        if ($session === null || ($session->userId !== $userId && $session->impersonatorUserId !== $userId)) {
            throw new ValidationException(self::SESSION_ALREADY_ENDED_MESSAGE);
        }

        // Read before the end: giving a takeover back clears the marker this asks about.
        $returnsToAdministrator = $session->impersonatorUserId !== null && $session->impersonatorUserId !== $userId;
        $this->endSessionOfPerson($session, $userId);
        if (!$returnsToAdministrator) {
            $this->askPersonAgent($userId, HilosSignalConstants::HILOS_USER_BROWSER_TRUST_REVOKE, new UserBrowserTrustRevokeSignalData(
                $userId,
                $sessionId,
                false,
                HilosSignalConstants::HILOS_USER_BROWSER_TRUST_REVOKE_DONE,
            ));
        }

        return "Session #{$sessionId} ended";
    }

    /**
     * Reads both directions once: ordinary and outgoing sessions end, incoming takeovers return.
     * The asking ordinary session goes last when included, so a failure on the way is answered to
     * a tab still signed in. Blocked cards are lowered and the person's agent is asked to revoke
     * all their browser trust; other administrators keep theirs.
     *
     * @param int $userId Person whose sessions end
     * @param string $actingAcceptKey Connection of the administrator who pressed
     * @return string Sentence the administrator is answered with, naming how many sessions ended
     * @throws ValidationException When a session of the set is no longer inside the takeover it was read with
     * @throws InvalidArgumentException When a state frame or the ask to the person's agent cannot be named or queued
     * @throws RandomException When the platform CSPRNG cannot mint a rotated session token
     * @throws HilosException On database or runtime failure
     */
    private function endEverySessionOf(int $userId, string $actingAcceptKey): string
    {
        $actingSessionId = Hilos::$rt?->sessionConnectionsSource()?->get($actingAcceptKey)?->sessionId;
        $sessions = Hilos::$db->sessions->findByUserId($userId)
            ->mergeWith(Hilos::$db->sessions->findByImpersonator($userId));
        $ended = count($sessions);
        $actingSession = null;
        foreach ($sessions as $session) {
            if ($session->id === $actingSessionId) {
                $actingSession = $session;
                continue;
            }

            $this->endSessionOfPerson($session, $userId);
        }
        if ($actingSession !== null) {
            $this->endSessionOfPerson($actingSession, $userId);
        }

        $this->lowerBlockedCardsOf($userId, null);
        $this->askPersonAgent($userId, HilosSignalConstants::HILOS_USER_BROWSER_TRUST_REVOKE, new UserBrowserTrustRevokeSignalData(
            $userId,
            0,
            true,
            HilosSignalConstants::HILOS_USER_BROWSER_TRUST_REVOKE_DONE,
        ));

        return $ended === 1 ? 'Ended 1 session' : "Ended {$ended} sessions";
    }

    /**
     * Signs out ordinary and outgoing sessions; only another administrator's incoming takeover returns.
     *
     * @param Session $session Session bound to the person in either direction
     * @param int $userId Person whose sessions the administrator is ending
     * @throws ValidationException When the session is no longer inside the takeover it was read with
     * @throws InvalidArgumentException When a state frame cannot be named
     * @throws RandomException When the platform CSPRNG cannot mint a rotated session token
     * @throws HilosException On database or runtime failure
     */
    private function endSessionOfPerson(Session $session, int $userId): void
    {
        if ($session->impersonatorUserId !== null && $session->impersonatorUserId !== $userId) {
            $this->stopImpersonation($session->token, null, null);

            return;
        }

        $this->deauthenticateSession($session->token, accessLossReason: SessionAccessLossReason::ENDED_BY_ADMINISTRATOR);
    }

    /**
     * Makes one admin session act as another user - the core behind both ways in (HIL-166).
     *
     * Guards, in order: the session must exist; it must carry a user at all; that user must
     * be allowed to take the target over, which is the framework's check
     * ({@see self::assertImpersonationAllowed()}); the session must not already be
     * impersonating (no nesting); and the target must differ from the person asking.
     *
     * The order is what keeps the refusals honest rather than an accident of writing. The
     * check stands where the admin check stood before the move, so a session that is
     * already impersonating still fails as "not an admin session" - its current user is the
     * non-admin target, not the administrator behind it - and never gets far enough to learn
     * whether some other user id exists.
     *
     * The write is {@see self::rebindSession()}, called rather than signalled: before HIL-729
     * the guards ran in a project agent and had to ASK for the bind over a frame, and the
     * whole of what this move buys is that the two halves are now one process. The frame it
     * builds is unchanged, marker and all, which is why the ordering that frame documents -
     * the impersonator written before the bind - still holds.
     *
     * The session's profile windows are let go after the bind (HIL-1182): what was proven in them
     * was proven by the administrator, and the person the session acts as now proved nothing.
     *
     * @param string $sessionToken Session cookie token of the acting admin session
     * @param int $targetUserId User id to impersonate
     * @param ?string $initiatorAcceptKey Accept key of the admin's connection, or null for the CLI path
     * @param ?string $correlationId Command correlation id to answer the operator on, or null for a browser
     * @throws ValidationException When a guard rejects the request
     * @throws InvalidArgumentException When the state frame or the reply cannot be named
     * @throws RandomException When the platform CSPRNG cannot mint a rotated session token
     * @throws HilosException On database or runtime failure
     */
    private function startImpersonation(
        string $sessionToken,
        int $targetUserId,
        ?string $initiatorAcceptKey,
        ?string $correlationId,
    ): void {
        $session = Hilos::$db->sessions->findByToken($sessionToken);
        if ($session === null) {
            throw new ValidationException('No such session');
        }

        $adminId = $session->userId;
        if ($adminId === null) {
            throw new ValidationException('Session is not an admin session');
        }

        $this->assertImpersonationAllowed($adminId, $targetUserId);

        if ($session->impersonatorUserId !== null) {
            throw new ValidationException('Already impersonating; stop impersonating first');
        }

        if ($targetUserId === $adminId) {
            throw new ValidationException('Cannot impersonate yourself');
        }

        $this->rebindSession(new SessionRebindSignalData(
            sessionToken: $sessionToken,
            userId: $targetUserId,
            impersonatorUserId: $adminId,
            initiatorAcceptKey: $initiatorAcceptKey,
            correlationId: $correlationId,
        ));
        $this->forgetProfileFlows($sessionToken);
        $this->forgetProfileNameChange($sessionToken);
        $this->dropCodeSendProgress($sessionToken);

        $this->logAgentInfo('impersonate_start ' . json_encode([
            'event' => 'impersonate_start',
            'admin' => $adminId,
            'target' => $targetUserId,
            'session' => $session->id,
        ]));
        $this->recordSessionPersonEvent(
            $session, $sessionToken, $adminId, AnalyticsPersonEvent::TAKEOVER_START, $targetUserId,
        );
    }

    /**
     * Returns one impersonating session to the administrator behind it - the inverse of
     * {@see self::startImpersonation()} and the core behind both ways in (HIL-166).
     *
     * No seam and no project field: the administrator to go back to is on the session's own
     * marker, so nobody has to be asked whether this is allowed. Ending a takeover is
     * allowed to whoever is inside it, exactly as signing out is. A session with nobody
     * signed in is inside no takeover, whatever its row says, and is refused as one
     * (HIL-1061). No sign-out leaves a marker behind any more, but this lock does not rest
     * on every writer keeping that promise, and a row the old code left - a marker on an
     * anonymous session - would otherwise hand a guest the administrator's account through
     * this door.
     *
     * The session's profile windows are let go after the bind, as they are when a takeover starts
     * (HIL-1182): a proof belongs to the person who gave it.
     *
     * @param string $sessionToken Session cookie token of the impersonating session
     * @param ?string $initiatorAcceptKey Accept key of the requesting connection, or null for the CLI path
     * @param ?string $correlationId Command correlation id to answer the operator on, or null for a browser
     * @param ?string $requestId Request id of the action waiting on this ending, or null when nobody waits
     * @param ?string $action Action name the state frame answers, or null when it answers none
     * @throws ValidationException When the session is missing or not impersonating
     * @throws InvalidArgumentException When the state frame or the reply cannot be named
     * @throws RandomException When the platform CSPRNG cannot mint a rotated session token
     * @throws HilosException On database or runtime failure
     */
    private function stopImpersonation(
        string $sessionToken,
        ?string $initiatorAcceptKey,
        ?string $correlationId,
        ?string $requestId = null,
        ?string $action = null,
    ): void {
        $session = Hilos::$db->sessions->findByToken($sessionToken);
        if ($session === null) {
            throw new ValidationException('No such session');
        }

        $impersonatorId = $session->impersonatorUserId;
        if ($impersonatorId === null || $session->userId === null) {
            throw new ValidationException('Session is not impersonating');
        }

        // The identity being vacated, read before the rebind restores the administrator.
        $vacatedUserId = $session->userId;

        $this->rebindSession(new SessionRebindSignalData(
            sessionToken: $sessionToken,
            userId: $impersonatorId,
            impersonatorUserId: null,
            initiatorAcceptKey: $initiatorAcceptKey,
            correlationId: $correlationId,
        ), $requestId, $action);
        $this->forgetProfileFlows($sessionToken);
        $this->forgetProfileNameChange($sessionToken);
        $this->dropCodeSendProgress($sessionToken);

        $this->logAgentInfo('impersonate_stop ' . json_encode([
            'event' => 'impersonate_stop',
            'admin' => $impersonatorId,
            'restoredUser' => $impersonatorId,
            'vacatedUser' => $vacatedUserId,
            'session' => $session->id,
        ]));
        $this->recordSessionPersonEvent(
            $session, $sessionToken, $impersonatorId, AnalyticsPersonEvent::TAKEOVER_STOP, $vacatedUserId,
        );
    }

    /**
     * Decides whether one user may take another over, from their `hilos_user` rows and the impersonation settings.
     *
     * Every half is refused by throwing. The first two keep the order the chat demo ran them in
     * before the check moved here (HIL-1197): the asker must be an administrator, and only then is
     * the target looked up at all, so an unprivileged caller never learns from this whether the id
     * it named exists. A target folded into another account is refused next (HIL-1292), before any
     * setting is asked: a tombstone is nobody to act as, whatever the settings allow. A target
     * whose erasure has begun is refused the same way (HIL-1939), in the erasing words. Then the
     * administrator's settings (HIL-1170, {@see ImpersonationSettings}):
     * impersonation must exist in the product, and the target must not be a blocked person, a
     * frozen person or another administrator whose row of the settings is switched off. The
     * refusal reaches an operator as the command's error reply and a browser as the action's fail
     * ack, in the words the card shows under its switched-off button ({@see ImpersonationMessages}).
     *
     * The settings are judged here, at the start. A takeover under way is ended by one switch
     * alone, impersonation itself switched off ({@see self::applyImpersonationOff()}); the rows of
     * whom - blocked, frozen, equal - judge only the start, the way a sign-in method switched off
     * signs nobody out. What may be done inside is judged on every action instead, by the action
     * dispatcher. The asker naming their own user is not "another administrator": that one the
     * library refuses on its own, after. Not final: test stands replace this check to isolate the command route.
     *
     * @param int $adminUserId User the acting session currently carries
     * @param int $targetUserId User that session asks to act as
     * @throws ValidationException When the asker is not an administrator, the target is unknown, merged into another
     *     account or being erased, or a setting closes the takeover
     * @throws DatabaseException When reading the user collection, the target's merge row, deletion requests or standing,
     *     or a setting fails
     * @throws SettingException When a setting catalog or value is invalid
     * @throws InvalidArgumentException When a loaded user object does not match the collection
     * @throws LogicException When the user collection is not configured
     * @throws ObjectGetIdStringNotImplementedException When a row read for the target's standing lacks its primary key
     */
    protected function assertImpersonationAllowed(int $adminUserId, int $targetUserId): void
    {
        $admin = Hilos::$db->users[$adminUserId] ?? null;
        if ($admin === null || !$admin->admin) {
            throw new ValidationException('Session is not an admin session');
        }

        $target = Hilos::$db->users[$targetUserId] ?? null;
        if ($target === null) {
            throw new ValidationException("No such user: {$targetUserId}");
        }
        if (isset(Hilos::$db->userMerges[$targetUserId])) {
            throw new ValidationException(self::MERGED_ACCOUNT_REFUSED_MESSAGE);
        }
        if (Hilos::$db->accountDeletions->startedOf($targetUserId) !== null) {
            throw new ValidationException(self::ERASING_ACCOUNT_REFUSED_MESSAGE);
        }

        if (!ImpersonationSettings::isAllowed()) {
            throw new ValidationException(ImpersonationMessages::SWITCHED_OFF);
        }

        $standing = AccountStandingResolver::of($targetUserId);
        if ($standing->blocked && !ImpersonationSettings::allowsBlocked()) {
            throw new ValidationException(ImpersonationMessages::BLOCKED_OFF);
        }
        if ($standing->frozen && !ImpersonationSettings::allowsFrozen()) {
            throw new ValidationException(ImpersonationMessages::FROZEN_OFF);
        }
        if ($target->admin && $targetUserId !== $adminUserId && !ImpersonationSettings::allowsEqual()) {
            throw new ValidationException(ImpersonationMessages::EQUAL_OFF);
        }
    }

    /**
     * Runs the test-only account purge and answers the parked socket exactly once.
     *
     * @param CommandRequestDTO $data Command request carrying the user id
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function handleForcePurgeCommand(CommandRequestDTO $data): void
    {
        // external-boundary: an operator or e2e command payload, refused by forcePurge()
        $userId = (int)($data->payload[AccountDeletionCommandConstants::FIELD_USER_ID] ?? 0);

        try {
            $this->answerForcePurge($data, $this->forcePurge($userId));
        } catch (Throwable $e) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $e->getMessage()));
        }
    }

    /**
     * Enters the erasure a force-purge command watches and answers it once that erasure ends;
     * a still open one parks the command until its end or its deadline.
     *
     * @param CommandRequestDTO $command Command waiting for the erasure
     * @param AccountOperation $operation Erasure of the command's request
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    protected function answerForcePurge(CommandRequestDTO $command, AccountOperation $operation): void
    {
        try {
            if ($operation->finishedAt === null) {
                $this->driveAccountErasure($operation);
            }
            $current = Hilos::$db->accountOperations[$operation->id];
            if ($current->finishedAt !== null) {
                $this->replyToCommand(ForcePurgeReply::of($command->correlationId, $current));

                return;
            }
            $this->forcePurgeWaits()->park($command->correlationId, $operation->id, microtime(true), $command->commandAttemptId);
        } catch (WiringRefusal $refusal) {
            $this->logAgentError("Force purge could not read its erasure here: {$refusal->getMessage()}");
            $this->replyToCommand(CommandReplyDTO::error($command->correlationId, $refusal->getMessage()));
        } catch (Throwable $e) {
            $this->replyToCommand(CommandReplyDTO::error($command->correlationId, $e->getMessage()));
        }
    }

    /**
     * Start opens through openAccountMerge, and an exact open pair keeps that operation.
     * A completed pair is answered as it stands; a not-started pair may open a new operation.
     * Observation only reads. Every path answers once or parks the command.
     *
     * @param CommandRequestDTO $data Prepared start or observe request
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    protected function handleAccountMergeCommand(CommandRequestDTO $data): void
    {
        try {
            $mode = $data->payload[AccountMergeCommandConstants::FIELD_MODE] ?? null;
            if ($mode === AccountMergeCommandConstants::MODE_START) {
                $this->startPreparedAccountMerge($data);
            } elseif ($mode === AccountMergeCommandConstants::MODE_OBSERVE) {
                $this->observePreparedAccountMerge($data);
            } else {
                throw new ValidationException('The account merge command requires mode start or observe.');
            }
        } catch (WiringRefusal $refusal) {
            $this->logAgentError("Account merge command could not read its merge here: {$refusal->getMessage()}");
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $refusal->getMessage()));
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));
        }
    }

    /**
     * Answers from the merge as it stands now. A saved end is one ok reply. An open merge,
     * including a refusal whose outcome is still unset, parks the command without blocking.
     *
     * @param CommandRequestDTO $command Command waiting for this merge
     * @param AccountOperation $operation Merge the command addresses, as read now
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    protected function answerAccountMergeCommand(CommandRequestDTO $command, AccountOperation $operation): void
    {
        try {
            $operationId = $operation->id;
            if ($operationId === null) {
                throw new InvalidFormatException('A merge reply requires a saved merge.');
            }
            $progress = AccountMergeProgressResolver::forOperation($operationId);
            if ($progress === null) {
                throw new InvalidFormatException('A merge reply requires a saved merge.');
            }
            if ($progress->outcome !== null) {
                $this->replyToCommand(AccountMergeCommandReply::of($command->correlationId, $operation));

                return;
            }
            $this->accountMergeCommandWaits()->park($command->correlationId, $operationId, microtime(true), $command->commandAttemptId);
        } catch (WiringRefusal $refusal) {
            $this->logAgentError("Account merge command could not read its merge here: {$refusal->getMessage()}");
            $this->replyToCommand(CommandReplyDTO::error($command->correlationId, $refusal->getMessage()));
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($command->correlationId, $failure->getMessage()));
        }
    }

    /**
     * @param CommandRequestDTO $data Start request
     * @throws Throwable When the request is refused or the merge cannot be opened
     */
    private function startPreparedAccountMerge(CommandRequestDTO $data): void
    {
        $payload = $data->payload;
        $this->refuseUnexpectedMergeFields($payload, [
            AccountMergeCommandConstants::FIELD_MODE,
            AccountMergeCommandConstants::FIELD_SURVIVOR_USER_ID,
            AccountMergeCommandConstants::FIELD_LOSER_USER_ID,
            AccountMergeCommandConstants::FIELD_PASSWORD_FATE,
            AccountMergeCommandConstants::FIELD_SECOND_FACTOR_FATE,
        ]);
        $survivorUserId = $this->positiveAccountId($payload, AccountMergeCommandConstants::FIELD_SURVIVOR_USER_ID);
        $loserUserId = $this->positiveAccountId($payload, AccountMergeCommandConstants::FIELD_LOSER_USER_ID);
        if ($survivorUserId === $loserUserId) {
            throw new ValidationException('The merge requires two different positive account ids.');
        }
        $completed = $this->savedCompletedMerge($survivorUserId, $loserUserId);
        $this->answerAccountMergeCommand($data, $completed ?? $this->openAccountMerge(
            $survivorUserId,
            $loserUserId,
            new AccountMergeChoice($this->passwordFate($payload), $this->secondFactorFate($payload), null, null),
        ));
    }

    /**
     * @param CommandRequestDTO $data Observe request
     * @throws Throwable When the request is refused or the saved merge cannot be read
     */
    private function observePreparedAccountMerge(CommandRequestDTO $data): void
    {
        $payload = $data->payload;
        if (array_key_exists(AccountMergeCommandConstants::FIELD_PASSWORD_FATE, $payload)
            || array_key_exists(AccountMergeCommandConstants::FIELD_SECOND_FACTOR_FATE, $payload)) {
            throw new ValidationException('An account merge observation does not choose a password or a second factor.');
        }
        $hasOperation = array_key_exists(AccountMergeCommandConstants::FIELD_OPERATION_ID, $payload);
        $hasPair = array_key_exists(AccountMergeCommandConstants::FIELD_SURVIVOR_USER_ID, $payload)
            || array_key_exists(AccountMergeCommandConstants::FIELD_LOSER_USER_ID, $payload);
        if ($hasOperation === $hasPair) {
            throw new ValidationException(
                'The account merge command needs exactly one address: an operation id, or a survivor and a loser.',
            );
        }
        if ($hasOperation) {
            $this->refuseUnexpectedMergeFields($payload, [
                AccountMergeCommandConstants::FIELD_MODE,
                AccountMergeCommandConstants::FIELD_OPERATION_ID,
            ]);
            $operationId = $this->positiveAccountId($payload, AccountMergeCommandConstants::FIELD_OPERATION_ID);
            $operation = AccountMergeProgressResolver::forOperation($operationId) === null
                ? null
                : Hilos::$db->accountOperations->fresh($operationId);
            if ($operation === null) {
                throw new ValidationException('No saved merge has that operation id.');
            }
            $this->answerAccountMergeCommand($data, $operation);

            return;
        }
        if (!array_key_exists(AccountMergeCommandConstants::FIELD_SURVIVOR_USER_ID, $payload)
            || !array_key_exists(AccountMergeCommandConstants::FIELD_LOSER_USER_ID, $payload)) {
            throw new ValidationException(
                'The account merge command needs exactly one address: an operation id, or a survivor and a loser.',
            );
        }
        $this->refuseUnexpectedMergeFields($payload, [
            AccountMergeCommandConstants::FIELD_MODE,
            AccountMergeCommandConstants::FIELD_SURVIVOR_USER_ID,
            AccountMergeCommandConstants::FIELD_LOSER_USER_ID,
        ]);
        $survivorUserId = $this->positiveAccountId($payload, AccountMergeCommandConstants::FIELD_SURVIVOR_USER_ID);
        $loserUserId = $this->positiveAccountId($payload, AccountMergeCommandConstants::FIELD_LOSER_USER_ID);
        if ($survivorUserId === $loserUserId) {
            throw new ValidationException('The merge requires two different positive account ids.');
        }
        $latest = Hilos::$db->accountOperations->latestMergeNaming($loserUserId);
        if ($latest === null) {
            throw new ValidationException(
                'No recorded merge was found for this pair. The outcome of the earlier request is unknown.',
            );
        }
        if ($latest->kind !== AccountOperationKind::Merge || $latest->survivorUserId !== $survivorUserId
            || $latest->loserUserId !== $loserUserId) {
            throw new ValidationException(
                'The latest recorded merge names a different pair. Use --operation to observe an earlier operation.',
            );
        }
        $this->answerAccountMergeCommand($data, $latest);
    }

    /**
     * @param array<string, mixed> $payload Prepared command payload
     * @param list<string> $allowed Keys this address form accepts
     * @throws ValidationException When the payload carries any other key
     */
    private function refuseUnexpectedMergeFields(array $payload, array $allowed): void
    {
        if (array_diff(array_keys($payload), $allowed) !== []) {
            throw new ValidationException('The account merge command has an unexpected field.');
        }
    }

    /**
     * @param array<string, mixed> $payload Prepared command payload
     * @param string $field Account id key
     * @return int Positive account id
     * @throws ValidationException When the field is missing or not a positive integer
     */
    private function positiveAccountId(array $payload, string $field): int
    {
        if (!array_key_exists($field, $payload) || !is_int($payload[$field]) || $payload[$field] <= 0) {
            throw new ValidationException('The account merge command requires a positive integer account id.');
        }

        return $payload[$field];
    }

    /**
     * @param array<string, mixed> $payload Prepared command payload
     * @return ?PasswordFate Named password choice, or null when the request leaves it unnamed
     * @throws ValidationException When the named choice is not one of the password fates
     */
    private function passwordFate(array $payload): ?PasswordFate
    {
        if (!array_key_exists(AccountMergeCommandConstants::FIELD_PASSWORD_FATE, $payload)
            || $payload[AccountMergeCommandConstants::FIELD_PASSWORD_FATE] === null) {
            return null;
        }
        $named = $payload[AccountMergeCommandConstants::FIELD_PASSWORD_FATE];
        if (!is_string($named) || PasswordFate::tryFrom($named) === null) {
            throw new ValidationException('Unknown account-merge password fate');
        }

        return PasswordFate::from($named);
    }

    /**
     * @param array<string, mixed> $payload Prepared command payload
     * @return ?SecondFactorFate Named second-factor choice, or null when the request leaves it unnamed
     * @throws ValidationException When the named choice is not one of the second-factor fates
     */
    private function secondFactorFate(array $payload): ?SecondFactorFate
    {
        if (!array_key_exists(AccountMergeCommandConstants::FIELD_SECOND_FACTOR_FATE, $payload)
            || $payload[AccountMergeCommandConstants::FIELD_SECOND_FACTOR_FATE] === null) {
            return null;
        }
        $named = $payload[AccountMergeCommandConstants::FIELD_SECOND_FACTOR_FATE];
        if (!is_string($named) || SecondFactorFate::tryFrom($named) === null) {
            throw new ValidationException('Unknown account-merge second-factor fate');
        }

        return SecondFactorFate::from($named);
    }

    /**
     * @param int $survivorUserId Survivor the start names
     * @param int $loserUserId Loser the start names
     * @return ?AccountOperation Latest completed merge of this exact pair
     * @throws HilosException When the latest merge cannot be read
     */
    private function savedCompletedMerge(int $survivorUserId, int $loserUserId): ?AccountOperation
    {
        $latest = Hilos::$db->accountOperations->latestMergeNaming($loserUserId);
        if ($latest === null || $latest->kind !== AccountOperationKind::Merge || $latest->survivorUserId !== $survivorUserId
            || $latest->loserUserId !== $loserUserId || $latest->outcome !== AccountOperationOutcome::Completed->value) {
            return null;
        }

        return $latest;
    }

    /**
     * The erasure a force-purge command for this account watches: the standing request's, else
     * the erased request's, whose saved results still answer it.
     *
     * @param int $userId Account the command names
     * @return ?AccountOperation The request's erasure, or null when no request or no erasure exists yet
     * @throws DatabaseException When a request lookup fails
     * @throws HilosException When the storage reader, validation or item wrapper refuses the request
     */
    protected function forcePurgeOperation(int $userId): ?AccountOperation
    {
        $request = Hilos::$db->accountDeletions->liveOf($userId) ?? Hilos::$db->accountDeletions->erasedOf($userId);

        return $request === null ? null : Hilos::$db->accountOperations->byRequest($request->id);
    }

    /**
     *
     * Acceptance names the durable opening, including an exact repeat recovered after a drive
     * failure. The operation's later outcome is independent of this action reply.
     *
     * @param AccountMergeSignalData $request Both accounts, immutable choices and the waiting browser
     * @throws HilosException When the holder cannot read the collections needed to judge the request
     * @throws InvalidArgumentException When the answering frame cannot be named
     */
    protected function handleAccountMergeRequest(AccountMergeSignalData $request): void
    {
        try {
            AskingAdministrator::confirmed($request->acceptKey, StepUpOperationKey::MERGE_ACCOUNTS);
            $passwordFate = $request->passwordFate === null ? null : PasswordFate::tryFrom($request->passwordFate);
            if ($request->passwordFate !== null && $passwordFate === null) {
                throw new ValidationException('Unknown account-merge password fate');
            }
            $secondFactorFate = $request->secondFactorFate === null
                ? null : SecondFactorFate::tryFrom($request->secondFactorFate);
            if ($request->secondFactorFate !== null && $secondFactorFate === null) {
                throw new ValidationException('Unknown account-merge second-factor fate');
            }
            if (
                $passwordFate === null
                && Hilos::$db->identities->passwordFateNeeded($request->loserUserId, $request->survivorUserId)
            ) {
                throw new ValidationException(self::ACCOUNT_MERGE_PASSWORD_FATE_REQUIRED_MESSAGE);
            }
            $choice = new AccountMergeChoice(
                $passwordFate,
                $secondFactorFate,
                $request->expectedSurvivorHasSecondFactor,
                $request->expectedLoserHasSecondFactor,
            );
            try {
                $operation = $this->openAccountMerge($request->survivorUserId, $request->loserUserId, $choice);
            } catch (Throwable $e) {
                $operation = Hilos::$db->accountOperations->openMergeOfLoser($request->loserUserId);
                if ($operation === null || $operation->survivorUserId !== $request->survivorUserId || !$operation->mergeChoice->equals($choice)) {
                    throw $e;
                }
                $this->logAgentError(
                    "Accepted account merge #{$operation->id} could not be driven: {$e->getMessage()}",
                );
            }
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $e) {
            $refusal = ActionRefusal::fromThrowable($e);
            if ($refusal->isInternal()) {
                $this->logAgentError(
                    "Account merge #{$request->loserUserId} into #{$request->survivorUserId} failed: {$e->getMessage()}",
                );
            }
            $this->sendToAgent($request->replySignal, HandoverAnswerSignalData::to($request, $refusal));

            return;
        }

        $this->sendToAgent($request->replySignal, HandoverAnswerSignalData::accepted($request, new AccountMergeAcceptedReplyDTO($operation->id)));
    }

    /**
     * Accepts cancellation under the holder's durable no-give gate; release ends independently.
     *
     * @param AccountMergeCancelSignalData $request Existing merge and waiting administrator
     * @throws InvalidArgumentException When the answering frame cannot be named
     */
    private function handleAccountMergeCancelRequest(AccountMergeCancelSignalData $request): void
    {
        try {
            AskingAdministrator::of($request->acceptKey);
            $operation = Hilos::$db->accountOperations->fresh($request->operationId);
            if ($operation === null || $operation->kind !== AccountOperationKind::Merge) {
                throw new ValidationException(self::ACCOUNT_MERGE_CANCEL_MISSING_MESSAGE);
            }
            $state = $this->cancelAccountMerge($operation);
            if ($state === AccountMergeCancellationState::TooLate) {
                throw new ValidationException(self::ACCOUNT_MERGE_CANCEL_TOO_LATE_MESSAGE);
            }
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $e) {
            $refusal = ActionRefusal::fromThrowable($e);
            if ($refusal->isInternal()) {
                $this->logAgentError("Account merge #{$request->operationId} cancellation failed: {$e->getMessage()}");
            }
            $this->sendToAgent($request->replySignal, HandoverAnswerSignalData::to($request, $refusal));

            return;
        }

        $this->sendToAgent($request->replySignal, new HandoverAnswerSignalData(
            acceptKey: $request->acceptKey,
            requestId: $request->requestId,
            action: $request->action,
            successMessage: null,
            error: null,
            errorType: null,
            errorDetail: null,
        ));
    }

    /**
     * Signs out every live session of a merged loser (HIL-378) or of an erased account (HIL-302).
     *
     * A tombstoned loser must not keep acting through an open tab. Each of its sessions is
     * reverted to anonymous through {@see self::rebindSession()}, called rather than
     * signalled, because since HIL-729 the merge already runs in the process that owns them.
     * The loser is deactivated by the tombstone, so re-authentication is impossible.
     *
     * Every session the person stands in goes (HIL-302), not only the ones signed in as them:
     * the one where they take over somebody else's account is signed out the same way, and a
     * sign-in waiting there on their second factor is released and sent back to the address
     * field ({@see self::releaseSecondFactorWait()}) - signing out an anonymous session would
     * leave that wait naming them.
     *
     * The marker is not named - the sign-out lowers it with the person (HIL-1061). It used
     * to be carried through as "signed out, not un-impersonated", which left the
     * administrator's way back on a session nobody was in.
     *
     * Runs after a merge commits, but inside an account erasure's transaction before the person
     * row goes (HIL-1202). Inside a transaction the tabs are told after the commit
     * ({@see self::publishSessionState()}).
     *
     * @param int $loserId Merged loser or erased user id whose sessions are closed
     * @return list<int> Keys of the sessions changed, each one the person stood in
     * @throws InvalidArgumentException When a state frame cannot be named
     * @throws RandomException When the platform CSPRNG cannot mint a rotated session token
     * @throws HilosException When reading or reverting the person's sessions fails
     */
    private function killUserSessions(int $loserId): array
    {
        $changed = [];
        foreach (Hilos::$db->sessions->findTouchingUser($loserId) as $session) {
            if ($session->pendingSecondFactorUserId === $loserId) {
                $this->releaseSecondFactorWait($session, null, null, null, null, null);
            }
            if ($session->userId === $loserId || $session->impersonatorUserId === $loserId) {
                $this->rebindSession(new SessionRebindSignalData(
                    sessionToken: $session->token,
                    userId: null,
                ));
            }
            $changed[] = $session->id;
        }

        return $changed;
    }

    /**
     * Brings every session of one person in line with the person's block flag (HIL-289).
     *
     * The flag is read here rather than taken from the frame that asked, so the frame only says
     * whom to look at. Blocked: every session where the person is at the keyboard goes - their
     * own, and the ones where they take over somebody else - and each is marked with the account
     * BEFORE its sign-out, so the one frame the sign-out sends already carries the "Access closed"
     * card. A session where an administrator takes the blocked person over is not theirs to lose
     * (HIL-304). The trust of the person's browsers to skip the second factor is not taken here: the
     * person's agent took it away in the transaction that wrote the flag (HIL-1407). Either way a
     * second frame finds nothing left to do and writes nothing.
     *
     * Not blocked: every browser still holding a card about the account is given back to the
     * person it lost (HIL-1188). A card that can give nothing back ({@see returningBlockedUserId()})
     * is lowered and its tabs are told, as before. A card with no live tab is left alone - a new
     * cookie has nobody to go to, and a rotation without a ticket would kill the browser's cookie;
     * the handshake door signs that browser in when it comes back. A browser that was inside when
     * the block hit, or one refused at sign-in that the second-factor gate lets through, is signed
     * in: the row rotates, the first live tab gets the ticket and its siblings follow after the
     * exchange, as after a password. One refused at sign-in that the gate holds waits on its second
     * factor, and every tab moves to that step. A failed token mint keeps the card; the door tries
     * again at the next handshake.
     *
     * The sign-out reaches the tabs of this node; a tab of another node is caught at its next
     * handshake ({@see self::resolveSession()}). {@see self::killUserSessions()} is left
     * as it is: a merged loser is not a punished person, and its tabs get the plain sign-in form.
     *
     * @param int $userId Person whose block flag was written
     * @return int Sessions ended by this enforcement pass
     * @throws InvalidArgumentException When a state frame cannot be named
     * @throws HilosException When the flag, the sessions or the identities cannot be read or written
     */
    private function enforceAccountBlock(int $userId): int
    {
        if (!$this->enforcesAccountBlock()) {
            return 0;
        }

        if (!isset(Hilos::$db->users[$userId]) || Hilos::$db->users[$userId]->block !== true) {
            $returned = [];
            $secondFactor = [];
            $lowered = [];
            foreach (Hilos::$db->sessions->findByBlockedUserId($userId) as $session) {
                if ($this->returningBlockedUserId($session) === null) {
                    $session->actions->releaseBlockedNotice();
                    $this->publishBlockedCardState($session, null, null, null, null);
                    $lowered[] = $session->id;
                    continue;
                }

                $liveKeys = $this->sessionConnectionKeys($session->token);
                if ($liveKeys === []) {
                    continue;
                }

                $verdict = $session->blockedSignedIn ? SecondFactorGate::PASS : $this->secondFactorVerdict($session, $userId);
                if ($verdict !== SecondFactorGate::PASS) {
                    $session->actions->releaseBlockedNotice();
                    $this->holdSecondFactorWait($session, $userId, $verdict, null, null, null, null);
                    $secondFactor[] = $session->id;
                    continue;
                }

                try {
                    // The browser comes back on its own, not by the person signing in (HIL-294).
                    $this->authenticateSession($session->token, $userId, $liveKeys[0], announceSignIn: false);
                    $returned[] = $session->id;
                } catch (AccountMergedSignInException) {
                    $session->actions->releaseBlockedNotice();
                    $this->publishBlockedCardState($session, null, null, null, null);
                    $lowered[] = $session->id;
                } catch (SessionTokenExhaustedException | RandomException $e) {
                    $this->logAgentError('Unblock kept the Access closed card on a session: ' . $e->getMessage());
                }
            }

            if ($returned !== [] || $secondFactor !== [] || $lowered !== []) {
                $this->logAccountBlockLifted($userId, $returned, $secondFactor, $lowered);
            }

            return 0;
        }

        $sessions = Hilos::$db->sessions->findByUserId($userId)
            ->filter(static fn(Session $session): bool => $session->impersonatorUserId === null)
            ->mergeWith(Hilos::$db->sessions->findByImpersonator($userId));
        if (count($sessions) === 0) {
            return 0;
        }

        $ended = [];
        foreach ($sessions as $session) {
            $session->actions->holdBlockedNotice($userId, true);
            $this->deauthenticateSession(
                $session->token,
                accessLossReason: $session->impersonatorUserId === null ? SessionAccessLossReason::ACCOUNT_BLOCKED : null,
            );
            $ended[] = $session->id;
        }

        $this->logAgentInfo('account_block_enforced ' . json_encode([
            'event' => 'account_block_enforced',
            'user' => $userId,
            'sessions' => $ended,
        ]));

        return count($ended);
    }

    /**
     * Writes the one log line an unblock leaves, naming the sessions by what it did to them (HIL-1188).
     *
     * The mirror of `account_block_enforced`: the unblock frame writes it once for every card it
     * found, the handshake door once for the one browser it met.
     *
     * @param int $userId Person whose block was lifted
     * @param list<?int> $returned Sessions signed back in
     * @param list<?int> $secondFactor Sessions sent to their second-factor step
     * @param list<?int> $lowered Sessions whose card was only taken down
     */
    private function logAccountBlockLifted(int $userId, array $returned, array $secondFactor, array $lowered): void
    {
        $this->logAgentInfo('account_block_lifted ' . json_encode([
            'event' => 'account_block_lifted',
            'user' => $userId,
            'returned' => $returned,
            'secondFactor' => $secondFactor,
            'lowered' => $lowered,
        ]));
    }

    /**
     * Decides whether these two accounts may be merged at all (HIL-1199).
     *
     * Both accounts are vouched for here, in the framework, because both questions are asked of
     * its own tables: whether a user id names anybody, and whether that account has already been
     * folded into a third ({@see HilosDbContext::userMerges}). The survivor is asked first, then
     * the loser; the order is the one the chat demo refused in before the merge table was the
     * framework's. The words name both accounts by name and number, and a merged account by the
     * live end of its chain, so the console and the window receive one sentence (HIL-1294). It is
     * asked before the passwords are weighed, so an id that names nobody is refused as such
     * rather than as a password question.
     *
     * A third question is asked of the framework's own tables: whether either account is in the
     * circle of an open erasure, from its preparation on (owner's decision of 12.11.2026,
     * HIL-1938/HIL-1960). It is asked after existence and folding, so the earlier refusals keep
     * their precedence. This is the opening's preflight; each personal owner rechecks its own
     * account while preparing, before the coordinator can authorize the loser's give.
     *
     * A project with a refusal of its own overrides this and calls the parent FIRST, so the
     * framework's refusals keep their order and the project only adds to them.
     *
     * @param int $survivorUserId Survivor user id that would absorb the loser
     * @param int $loserUserId Loser user id that would be folded in
     * @throws ValidationException When either id names nobody, or either account is already merged or in the circle of an open erasure
     * @throws HilosException On database failure while reading the two accounts or a merge chain
     */
    protected function assertMergeable(int $survivorUserId, int $loserUserId): void
    {
        if (!isset(Hilos::$db->users[$survivorUserId])) {
            throw new ValidationException("No such user: {$survivorUserId}");
        }
        if (isset(Hilos::$db->userMerges[$survivorUserId])) {
            throw new ValidationException(sprintf(
                self::ACCOUNT_MERGE_SURVIVOR_MERGED_MESSAGE,
                AccountMergeRefusalText::accountLabel($survivorUserId),
                AccountMergeRefusalText::targetLabel($survivorUserId),
            ));
        }

        if (!isset(Hilos::$db->users[$loserUserId])) {
            throw new ValidationException("No such user: {$loserUserId}");
        }
        if (isset(Hilos::$db->userMerges[$loserUserId])) {
            throw new ValidationException(sprintf(
                self::ACCOUNT_MERGE_ALREADY_MERGED_MESSAGE,
                AccountMergeRefusalText::accountLabel($loserUserId),
                AccountMergeRefusalText::targetLabel($loserUserId),
            ));
        }

        foreach ([$survivorUserId, $loserUserId] as $userId) {
            if (Hilos::$db->accountOperations->openErasureCovering($userId) !== null) {
                throw new ValidationException(sprintf(
                    self::ACCOUNT_MERGE_BEING_DELETED_MESSAGE,
                    AccountMergeRefusalText::accountLabel($userId),
                ));
            }
        }
    }

    /**
     * Arms the schedule of the account erasure (HIL-302).
     *
     * Only where a sign-in surface exists: an account deletion is asked for from a signed-in
     * profile, and a project without one has no request table to read. Never run rather than
     * just run: the first tick of a restarted holder catches up with what fell due while
     * nobody held it.
     */
    private function armAccountDeletionSweep(): void
    {
        if (!$this->hasSignInSurface()) {
            return;
        }

        $rule = new CronRule(
            self::ACCOUNT_DELETION_SWEEP_RULE,
            self::ACCOUNT_DELETION_SWEEP_CRON,
            CronRuleOrigin::FRAMEWORK,
        );
        $rule->lastRun = 0.0;
        $this->accountDeletionSweepRule = $rule;
    }

    /**
     * Erases every account whose deletion fell due (HIL-302).
     *
     * Each request opens and drives its own operation. A deferred request stays due for the next
     * sweep, and one refused opening does not hold up the others. Participant transactions keep
     * their own committed results; the due-query failure leaves the tick as other sweep failures do.
     *
     * @throws HilosException When the due requests cannot be read
     */
    private function sweepAccountDeletions(): void
    {
        if ($this->accountDeletionSweepRule?->shouldRun() !== true) {
            return;
        }

        JournalReceiptScope::run(
            JournalReceiptData::cron(self::ACCOUNT_DELETION_SWEEP_RULE, $this->accountDeletionSweepRule->expression, $this->getId()),
            function (): void {
                foreach (Hilos::$db->accountDeletions->dueBy(TimeHelper::nowMs()) as $deletion) {
                    try {
                        $opening = AccountErasureOpening::open($deletion, AccountErasureParticipantCatalog::installation(), false);
                        if ($opening->operation !== null) {
                            $this->driveAccountErasure($opening->operation);
                        }
                    } catch (Throwable $e) {
                        $this->logAgentError("Account erasure of user {$deletion->userId} failed, retried next minute: {$e->getMessage()}");
                    }
                }
            },
        );
    }

    /**
     * Arms the schedule of the account erasure recovery pass (HIL-1951), and owes the first pass to
     * the first tick.
     *
     * Only where a sign-in surface exists, as the account erasure is armed: an erasure is asked for
     * from a signed-in profile. The first tick of a new holder enters every open erasure whose
     * frames or answers may have died with its predecessor. An hourly rule does not fire at a
     * holder's start whatever its last run says - it fires only in the first minute of an hour -
     * so the pass is owed here, as a full portion owes the rest of one, and the rule keeps the
     * passes of the hours after.
     *
     * @throws CronRuleNameException When the rule name does not match framework origin
     */
    private function armAccountErasureRecovery(): void
    {
        if (!$this->hasSignInSurface()) {
            return;
        }

        $this->accountErasureRecoveryRule = new CronRule(
            self::ACCOUNT_ERASURE_RECOVERY_RULE,
            self::ACCOUNT_ERASURE_RECOVERY_CRON,
            CronRuleOrigin::FRAMEWORK,
        );
        $this->accountErasureRecoveryBacklog = true;
    }

    /**
     * Enters one portion of the open account erasures and merges again (HIL-1951, HIL-2002).
     *
     * A pass starts on the first tick of this holder and every hour after, and walks the open
     * operations in id order, {@see self::ACCOUNT_ERASURE_RECOVERY_PORTION} a tick: a full portion asks
     * the next tick to go on without waiting for the hour, and a short one ends the pass. Each entry
     * is the holder's own ({@see self::driveAccountErasure()}, {@see self::driveAccountMerge()}): it
     * sends ready duties and advances from their saved results. Each entry is on its own: one
     * that fails is logged and the pass goes on, and the next pass reads the same facts again. A
     * tick with no pass running and no hour struck reads nothing. The pass runs under one receipt,
     * opened by its first portion - the one that starts from no place - and closed by its end or by
     * the holder's stop.
     *
     * @throws HilosException When the open operations cannot be read or the receipt cannot be opened
     */
    private function sweepAccountErasureRecovery(): void
    {
        if (!$this->accountErasureRecoveryBacklog && $this->accountErasureRecoveryRule?->shouldRun() !== true) {
            return;
        }

        if ($this->accountErasureRecoveryAfterId === 0) {
            $this->accountErasureRecoveryReceiptId = JournalReceiptScope::start(
                JournalReceiptData::cron(self::ACCOUNT_ERASURE_RECOVERY_RULE, $this->accountErasureRecoveryRule?->expression, $this->getId()),
            );
        }
        try {
            JournalReceiptScope::runPart($this->accountErasureRecoveryReceiptId, $this->getId(), function (): void {
                $page = Hilos::$db->accountOperations->openPage(
                    null,
                    $this->accountErasureRecoveryAfterId,
                    self::ACCOUNT_ERASURE_RECOVERY_PORTION,
                );
                foreach ($page as $operation) {
                    try {
                        match ($operation->kind) {
                            AccountOperationKind::Erasure => $this->driveAccountErasure($operation),
                            AccountOperationKind::Merge => $this->driveAccountMerge($operation),
                        };
                    } catch (Throwable) {
                        $this->logAgentError(
                            "Account erasure recovery of operation {$operation->id} failed, retried by the next pass: "
                                . "kind={$operation->kind->value}; entry failed",
                        );
                    }
                    $this->accountErasureRecoveryAfterId = $operation->id;
                }
                $this->accountErasureRecoveryBacklog = count($page) === self::ACCOUNT_ERASURE_RECOVERY_PORTION;
            });
        } catch (WiringRefusal $failure) {
            $this->accountErasureRecoveryBacklog = false;
            throw $failure;
        } catch (Throwable $failure) {
            $this->accountErasureRecoveryBacklog = false;
            throw $failure;
        } finally {
            if (!$this->accountErasureRecoveryBacklog) {
                $this->finishAccountErasureRecovery();
            }
        }
    }

    /**
     * Arms the schedule of the access log sweep (HIL-1174).
     *
     * Only where a sign-in surface exists, as the account erasure is armed: the log is written by
     * signing in, and a project without that surface owes no log table to sweep.
     */
    private function armAccessLogSweep(): void
    {
        if (!$this->hasSignInSurface()) {
            return;
        }

        $this->accessLogSweepRule = new CronRule(
            self::ACCESS_LOG_SWEEP_RULE,
            self::ACCESS_LOG_SWEEP_CRON,
            CronRuleOrigin::FRAMEWORK,
        );
    }

    /**
     * Removes one bounded batch of access log rows past their life (HIL-1174).
     *
     * A row lives {@see AccessLogPolicy::RETENTION_MONTHS} months. A privacy text that keeps no
     * access log owes no row at all, so then every row goes, by the same steps - the log a project
     * kept before its text changed is not kept on after it. A full batch asks the next tick to go
     * on, as the session sweep does.
     *
     * @throws LegalException When the legal catalog declaration is faulty or a text file it names is missing
     * @throws HilosException On database or truth-source failure
     */
    private function sweepAccessLog(): void
    {
        if (!$this->accessLogSweepBacklog && $this->accessLogSweepRule?->shouldRun() !== true) {
            return;
        }

        if (!$this->accessLogSweepBacklog) {
            $this->accessLogSweepReceiptId = JournalReceiptScope::start(
                JournalReceiptData::cron(self::ACCESS_LOG_SWEEP_RULE, $this->accessLogSweepRule->expression, $this->getId()),
            );
        }
        try {
            JournalReceiptScope::runPart($this->accessLogSweepReceiptId, $this->getId(), function (): void {
                $before = AccessLogPolicy::keepsLog() ? AccessLogPolicy::cutoff(TimeHelper::nowMs()) : TimeHelper::nowMs();
                $removed = Hilos::$db->accessLogEntries->actions->deleteOlderThan($before, self::ACCESS_LOG_SWEEP_BATCH);
                $this->accessLogSweepBacklog = $removed === self::ACCESS_LOG_SWEEP_BATCH;
                if ($removed > 0) {
                    $this->logAgentInfo("Access log sweep: removed {$removed}");
                }
            });
        } catch (Throwable $failure) {
            $this->accessLogSweepBacklog = false;
            throw $failure;
        } finally {
            if (!$this->accessLogSweepBacklog) {
                $this->finishAccessLogSweep();
            }
        }
    }

    /**
     * Arms the schedule of the trust restriction sweep (HIL-1901).
     *
     * Only where a sign-in surface exists, as the account erasure is armed: a browser is trusted by
     * signing in past the second factor. Never run rather than just run: the first tick of a
     * restarted holder starts a pass, since the passes of the one before it died with it.
     *
     * @throws CronRuleNameException When the rule name does not match framework origin
     */
    private function armTrustRestrictionSweep(): void
    {
        if (!$this->hasSignInSurface()) {
            return;
        }

        $rule = new CronRule(
            self::TRUST_RESTRICTION_SWEEP_RULE,
            self::TRUST_RESTRICTION_SWEEP_CRON,
            CronRuleOrigin::FRAMEWORK,
        );
        $rule->lastRun = 0.0;
        $this->trustRestrictionSweepRule = $rule;
    }

    /**
     * Runs a tick of the trust restriction sweep when its schedule fires (HIL-1901).
     *
     * @throws HilosException When a lookup, a frame or the receipt of the sweep fails
     */
    private function sweepTrustRestrictions(): void
    {
        if ($this->trustRestrictionSweepRule?->shouldRun() !== true) {
            return;
        }

        $this->trustRestrictionSweep()->cron(TimeHelper::nowMs(), $this->trustRestrictionSweepRule);
    }

    /** @return SecondFactorTrustRestrictionSweep The sweep of this holder, built on the first ask (HIL-1901) */
    private function trustRestrictionSweep(): SecondFactorTrustRestrictionSweep
    {
        return $this->trustRestrictionSweep ??= new SecondFactorTrustRestrictionSweep($this);
    }

    /**
     * Opens the standing request or returns the same erasure a repeated command watches.
     *
     * @param int $userId User whose account is erased
     * @return AccountOperation Open or finished erasure of this account's request
     * @throws ValidationException When deletion is unavailable, absent or waiting on another operation
     * @throws Throwable When the request or operation cannot be read or opened
     */
    private function forcePurge(int $userId): AccountOperation
    {
        if (!$this->hasSignInSurface()) {
            throw new ValidationException('Account deletion is not part of this installation');
        }
        if ($userId <= 0) {
            throw new ValidationException("No scheduled deletion for user {$userId}");
        }
        $existing = $this->forcePurgeOperation($userId);
        if ($existing !== null) {
            return $existing;
        }
        $deletion = Hilos::$db->accountDeletions->liveOf($userId);
        if ($deletion === null) {
            throw new ValidationException("No scheduled deletion for user {$userId}");
        }
        $opening = AccountErasureOpening::open($deletion, AccountErasureParticipantCatalog::installation(), true);

        return $opening->operation
            ?? throw new ValidationException("The deletion of user {$userId} is waiting for another account operation.");
    }

    /**
     * Signs out the person, releases factor waits and lowers cards about their closed access.
     *
     * @param int $userId Person being erased
     * @return int Different sessions changed: signed out, released from a wait or with a card lowered
     * @throws InvalidArgumentException When a browser state frame cannot be named
     * @throws RandomException When a session token cannot be rotated
     * @throws HilosException When a session cannot be read or changed
     */
    private function releaseSessionsOf(int $userId): int
    {
        $changed = $this->killUserSessions($userId);
        foreach (Hilos::$db->sessions->findByBlockedUserId($userId) as $session) {
            $session->actions->releaseBlockedNotice();
            $this->publishBlockedCardState($session, null, null, null, null);
            $changed[] = $session->id;
        }

        return count(array_unique($changed));
    }

    /**
     * Enters an open erasure and sends every ready duty without a saved result.
     * Called by scheduled and forced openings and by the recovery pass on the holder's first tick and hourly.
     *
     * @param AccountOperation $operation Already opened erasure
     * @throws Throwable When the coordinator cannot read or commit the operation's facts
     */
    protected function driveAccountErasure(AccountOperation $operation): void
    {
        $this->askAccountOperation(AccountErasureCoordinator::begin($operation, AccountErasureParticipantCatalog::installation()));
        $this->settleForcePurges($operation->id);
    }

    /**
     * Exact repeats precede preflight so a committed give continues under the same operation id.
     *
     * @param int $survivorUserId Immutable survivor
     * @param int $loserUserId Immutable loser and open-operation identity
     * @param AccountMergeChoice $choice Immutable fates and protection snapshot
     * @return AccountOperation The new merge or its exact open predecessor
     * @throws Throwable When authority, preflight, overlap or transactional work refuses opening
     */
    protected function openAccountMerge(int $survivorUserId, int $loserUserId, AccountMergeChoice $choice): AccountOperation
    {
        if (ExecutionContext::currentAgentId() !== HilosAgentType::HILOS_SESSIONS_LIBRARY) {
            throw new InvalidFormatException('Only the canonical session holder can open a prepared merge.');
        }
        if (Database::hasOpenTransactions()) {
            throw new LogicException('Merge opening must enter outside an application transaction.');
        }
        $existing = Hilos::$db->accountOperations->openMergeOfLoser($loserUserId);
        if ($existing !== null) {
            if ($existing->survivorUserId !== $survivorUserId || !$existing->mergeChoice->equals($choice)) {
                throw new ValidationException(sprintf(self::ACCOUNT_MERGE_OCCUPIED_MESSAGE, AccountMergeRefusalText::accountLabel($loserUserId)));
            }
            $this->driveAccountMerge($existing);

            return $existing;
        }
        if ($survivorUserId === $loserUserId) {
            throw new ValidationException('The merge requires two different positive account ids.');
        }
        $this->assertMergeable($survivorUserId, $loserUserId);
        foreach ([$survivorUserId, $loserUserId] as $userId) {
            if (count(Hilos::$db->accountOperations->openMergesNaming($userId)) !== 0) {
                throw new ValidationException(sprintf(self::ACCOUNT_MERGE_OCCUPIED_MESSAGE, AccountMergeRefusalText::accountLabel($userId)));
            }
        }
        if ($choice->passwordFate === null && Hilos::$db->identities->passwordFateNeeded($loserUserId, $survivorUserId)) {
            throw new ValidationException(AccountMergeRefusal::PasswordFateRequired->template());
        }
        $operation = AccountMergeOpening::open($survivorUserId, $loserUserId, $choice);
        $this->driveAccountMerge($operation);

        return $operation;
    }

    /**
     * Enters or resumes a prepared merge, then answers a command parked on it once that merge has ended.
     * The settle observes the saved end and does not write it.
     *
     * @param AccountOperation $operation Prepared merge to enter or resume
     * @throws Throwable When authority, proofs or transactional work refuses progress
     * @throws InvalidArgumentException When a parked command's correlation id is empty
     */
    protected function driveAccountMerge(AccountOperation $operation): void
    {
        $this->askAccountOperation(AccountMergeCoordinator::begin($operation));
        if ($operation->id !== null) {
            $this->settleAccountMergeCommands($operation->id);
        }
    }

    /**
     * Serves the user card cancellation handover through the existing coordinator and release drive.
     *
     * @param AccountOperation $operation Prepared merge whose no-give gate decides cancellation
     * @return AccountMergeCancellationState Durable cancellation verdict, followed by release or forward duties
     * @throws Throwable When authority, proofs or transactional work refuses progress
     */
    protected function cancelAccountMerge(AccountOperation $operation): AccountMergeCancellationState
    {
        $state = AccountMergeCoordinator::cancel($operation);
        $this->driveAccountMerge($operation);

        return $state;
    }

    /**
     * Rejects stale or foreign frames before considering their outcome. A done frame is only
     * a notification: the participant must already have committed its result.
     *
     * @param AccountOperationAnswerSignalData $answer Participant's correlated address and outcome
     * @param string $sender Canonical transport source, including the agent type and optional index
     * @return list<AccountOperationAssignment> Ready direct successors, or none for an unusable answer
     * @throws HilosException When the transition cannot read or commit its facts, preserving framework refusals
     */
    private function afterAccountOperationAnswer(AccountOperationAnswerSignalData $answer, string $sender): array
    {
        try {
            $assignment = Hilos::$db->accountOperationAssignments[$answer->assignmentId] ?? null;
            $operation = Hilos::$db->accountOperations->fresh($answer->operationId);
            if ($assignment === null || $operation === null || $assignment->operationId !== $operation->id
                || !in_array($operation->kind, [AccountOperationKind::Erasure, AccountOperationKind::Merge], true)
                || $operation->finishedAt !== null || $answer->stage !== $assignment->stage
                || $sender !== SignalSource::describe(new SignalSource(SignalSource::AGENT, $assignment->ownerType, $assignment->ownerIndex))
                || ($answer->stage !== $operation->stage && ($operation->kind !== AccountOperationKind::Merge
                    || !AccountMergeProjectStep::isCarriedAssignment($assignment)))) {
                $this->logAgentWarning("Ignored account operation answer {$answer->operationId}/{$answer->stage}/{$answer->assignmentId}.");

                return [];
            }
            $result = $answer->answer === AccountOperationAnswerKind::Done
                ? Hilos::$db->accountOperationResults->byAssignment($assignment->id) : null;
            if (in_array($answer->answer, [AccountOperationAnswerKind::Refused, AccountOperationAnswerKind::Failed], true)
                || ($answer->answer === AccountOperationAnswerKind::Done && ($result === null
                    || $result->assignmentId !== $assignment->id || $result->ownerAgentId !== $assignment->owner->agentId()))) {
                $this->logAgentWarning("Unfinished account operation assignment {$assignment->id}: {$answer->answer->value}.");

                return [];
            }

            if ($operation->kind === AccountOperationKind::Merge) {
                return AccountMergeCoordinator::afterAnswer($operation, $assignment, $answer);
            }

            return AccountErasureCoordinator::afterAnswer($operation, $assignment, $answer, AccountErasureParticipantCatalog::installation());
        } catch (HilosException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new AgentException('The account operation transition failed.', previous: $failure);
        }
    }

    /**
     * The queue lasts only for this frame; durable duties and results live in the DB collections.
     * The holder executes its own part inline, while every other owner receives its declared signal.
     *
     * @param list<AccountOperationAssignment> $assignments Ready duties selected by a coordinator transition
     * @throws HilosException When an inline answer or a coordinator transition cannot be processed
     */
    private function askAccountOperation(array $assignments): void
    {
        while (($assignment = array_shift($assignments)) !== null) {
            $ask = new AccountOperationAskSignalData(
                $assignment->operationId,
                $assignment->stage,
                $assignment->id,
                $assignment->owner->ownerIndex,
            );
            if ($assignment->owner->ownerType === HilosAgentType::HILOS_SESSIONS_LIBRARY) {
                $answer = AccountOperationAsks::answer(
                    $ask,
                    fn (AccountOperationAssignment $a): AccountOperationResult => $this->applyAccountSessionsPart($a->id),
                    $this->getId(),
                );
                array_push($assignments, ...$this->afterAccountOperationAnswer($answer, SignalSource::describe(
                    new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_SESSIONS_LIBRARY),
                )));

                continue;
            }
            $type = $assignment->owner->ownerType;
            $config = Hilos::appClass()::AGENTS[$type] ?? null;
            $worker = $config === null ? null : AgentRegistry::workerClass($config);
            if ($worker === null || $worker::ACCOUNT_OPERATION_SIGNAL === '') {
                $this->logAgentWarning("No account operation signal for owner {$type}, assignment {$assignment->id}.");

                continue;
            }
            $this->sendToAgent($worker::ACCOUNT_OPERATION_SIGNAL, $ask);
        }
    }

    /**
     * Selects the participant by operation kind; the common answer judge advances its coordinator.
     *
     * @param int $assignmentId Immutable erasure part or canonical merge duty
     * @return AccountOperationResult Committed counts or the exact saved result
     * @throws Throwable When the address, validation or transactional work refuses the step
     */
    protected function applyAccountSessionsPart(int $assignmentId): AccountOperationResult
    {
        $assignment = Hilos::$db->accountOperationAssignments[$assignmentId] ?? null;
        if ($assignment === null) {
            throw new AccountOperationStepRefusedException(AccountOperationStepRefusal::UnknownAssignment);
        }

        return match ($assignment->operation?->kind) {
            AccountOperationKind::Erasure => $this->eraseAccountSessionsPart($assignmentId),
            AccountOperationKind::Merge => match ($assignment->assignmentKey) {
                AccountMergeDuty::Sessions->value => $this->mergeAccountSessionsPart($assignmentId),
                AccountMergeDuty::SurvivorSessions->value => $this->finishMergeSurvivorSessions($assignmentId),
                default => throw new AccountOperationStepRefusedException(AccountOperationStepRefusal::ForeignAssignment),
            },
            default => throw new AccountOperationStepRefusedException(AccountOperationStepRefusal::ForeignAssignment),
        };
    }

    /**
     * The session holder's part of an account erasure, carried as its participant step (HIL-1943).
     *
     * Called by the holder in its own frame with the assignment the coordinator gave it. Before any
     * work the assignment must be an erasure's, the holder's own expected part, and name its
     * account; each refusal writes nothing. Inside the step's transaction the person leaves every
     * session they stand in - signed in, taking over another account, waiting on a second factor,
     * or shown the "Access closed" card - their access log goes, and the two counts are recorded as
     * the result in the same transaction. The tabs are told only once it commits
     * ({@see self::publishSessionState()}). A repeated call returns the saved result without doing
     * the work again.
     * The coordinator runs this part inline in the holder's frame.
     *
     * @param int $assignmentId Assignment the coordinator gave the holder
     * @return AccountOperationResult Committed result or the saved outcome of an earlier attempt
     * @throws AccountOperationStepRefusedException When the caller, assignment or current stage refuses new work
     * @throws ValidationException When the assignment is not the holder's erasure part or names no account
     * @throws Throwable When storage or the release fails, preserving the original failure
     */
    protected function eraseAccountSessionsPart(int $assignmentId): AccountOperationResult
    {
        return AccountOperationParticipantStep::run(
            $assignmentId,
            function (AccountOperationAssignment $assignment): AccountOperationResultPayload {
                if ($assignment->operation?->kind !== AccountOperationKind::Erasure) {
                    throw new ValidationException('An account erasure part must belong to an erasure.');
                }
                if (!AccountOperationExpectation::isExpectKey($assignment->assignmentKey)
                    || AccountOperationExpectation::participantOf($assignment->payload) !== AccountErasureParticipantCatalog::SESSIONS_HOLDER) {
                    throw new ValidationException('This assignment is not the session holder\'s erasure part.');
                }
                $userId = $assignment->userId;
                if ($userId === null) {
                    throw new ValidationException('An account erasure part must name its account.');
                }
                $sessions = $this->releaseSessionsOf($userId);
                $accessLog = Hilos::$db->accessLogEntries->actions->deleteForUser($userId);

                return (new AccountErasureSessionsResult($sessions, $accessLog))->payload();
            },
        );
    }

    /**
     * Transfers the loser's access log and ends touching sessions after its committed give.
     * The coordinator dispatches this entry inline under the holder's own claim.
     *
     * @param int $assignmentId Canonical go/sessions assignment
     * @return AccountOperationResult Committed counts or the exact saved result
     * @throws Throwable When validation or transactional work fails, preserving the original failure
     */
    protected function mergeAccountSessionsPart(int $assignmentId): AccountOperationResult
    {
        return $this->runMergeSessionsPart($assignmentId, AccountMergeDuty::Sessions);
    }

    /**
     * Ends survivor sessions only when the committed give kept the loser's factor, after receipt.
     * The coordinator dispatches this entry inline under the holder's own claim.
     *
     * @param int $assignmentId Canonical go/survivor_sessions assignment
     * @return AccountOperationResult Committed counts or the exact saved result
     * @throws Throwable When validation or transactional work fails, preserving the original failure
     */
    protected function finishMergeSurvivorSessions(int $assignmentId): AccountOperationResult
    {
        return $this->runMergeSessionsPart($assignmentId, AccountMergeDuty::SurvivorSessions);
    }

    /**
     *
     * @param AccountOperation $operation Merge considered outside an application transaction
     * @return bool Whether the merge has its confirmed Completed outcome
     * @throws Throwable When the canonical holder, proofs or transactional storage refuse the end
     */
    protected function advanceMergeEnd(AccountOperation $operation): bool
    {
        return AccountMergeEnd::advance($operation);
    }

    /**
     * @param int $assignmentId Immutable holder obligation
     * @param AccountMergeDuty $duty One of the two holder duties
     * @return AccountOperationResult Strict committed or replayed counts
     * @throws Throwable When validation or participant work fails
     */
    private function runMergeSessionsPart(int $assignmentId, AccountMergeDuty $duty): AccountOperationResult
    {
        $executor = ExecutionContext::currentAgentId();
        if ($executor === null) {
            throw new AccountOperationStepRefusedException(AccountOperationStepRefusal::NoParticipant);
        }
        if ($executor !== $this->getId()) {
            throw new AccountOperationStepRefusedException(AccountOperationStepRefusal::ForeignAssignment);
        }
        $assignment = Hilos::$db->accountOperationAssignments[$assignmentId] ?? null;
        if ($assignment === null) {
            throw new AccountOperationStepRefusedException(AccountOperationStepRefusal::UnknownAssignment);
        }
        $this->requireMergeSessionsAssignment($assignment, $assignment->operation, $duty);
        $saved = Hilos::$db->accountOperationResults->byAssignment($assignmentId);
        if ($saved !== null) {
            return $this->checkedMergeSessionsResult($assignment, $saved, $duty);
        }
        $result = AccountOperationParticipantStep::run($assignmentId, function (
            AccountOperationAssignment $assignment,
        ) use ($duty): AccountOperationResultPayload {
            $operation = Hilos::$db->accountOperations->fresh($assignment->operationId);
            $this->requireMergeSessionsAssignment($assignment, $operation, $duty);
            if ($operation->finishedAt !== null || $operation->stage !== AccountMergeStage::Go->value) {
                throw new AccountOperationStepRefusedException(AccountOperationStepRefusal::ClosedStage);
            }
            $give = $this->mergeSessionsGive($operation);
            if ($duty === AccountMergeDuty::Sessions) {
                $accessLog = Hilos::$db->accessLogEntries->actions->rePointToUser($operation->loserUserId, $operation->survivorUserId);
                $sessions = count(array_unique($this->killUserSessions($operation->loserUserId)));
            } else {
                if (AccountMergeReceiveResult::forOperation($operation) === null) {
                    throw new ValidationException('The merge is waiting for confirmed acceptance.');
                }
                $accessLog = 0;
                $sessions = $give->secondFactorKept === AccountMergeGiveResult::SECOND_FACTOR_LOSER
                    ? count(array_unique($this->killUserSessions($operation->survivorUserId))) : 0;
                $survivorId = $operation->survivorUserId;
                Database::afterCommit(function () use ($survivorId): void {
                    $this->sendToGroup(
                        HilosSignalConstants::HILOS_SECOND_FACTOR_STATE,
                        SecondFactorGroup::forUser($survivorId),
                        SecondFactorStateProjector::stateFor($survivorId),
                    );
                });
            }

            return (new AccountMergeSessionsResult($sessions, $accessLog))->toPayload();
        });

        return $this->checkedMergeSessionsResult($assignment, $result, $duty);
    }

    /**
     * @param AccountOperationAssignment $assignment Immutable address to check
     * @param ?AccountOperation $operation Recorded merge, independent of current stage
     * @param AccountMergeDuty $duty Required holder duty
     */
    private function requireMergeSessionsAssignment(
        AccountOperationAssignment $assignment, ?AccountOperation $operation, AccountMergeDuty $duty,
    ): void
    {
        $owner = new AccountOperationOwnerAddress(HilosAgentType::HILOS_SESSIONS_LIBRARY);
        if ($operation === null || $operation->kind !== AccountOperationKind::Merge
            || $operation->loserUserId === null || $operation->loserUserId <= 0
            || $operation->survivorUserId === null || $operation->survivorUserId <= 0
            || $operation->loserUserId === $operation->survivorUserId
            || $assignment->operationId !== $operation->id || $assignment->stage !== AccountMergeStage::Go->value
            || $assignment->assignmentKey !== $duty->value || !$assignment->owner->equals($owner)
            || $owner->agentId() !== $this->getId()
            || $assignment->userId !== ($duty === AccountMergeDuty::Sessions ? $operation->loserUserId : $operation->survivorUserId)
            || !$assignment->payload->equals(AccountOperationAssignmentPayload::fromJson('{}'))) {
            throw new AccountOperationStepRefusedException(AccountOperationStepRefusal::ForeignAssignment);
        }
    }

    /**
     * @param AccountOperationAssignment $assignment Checked canonical address
     * @param AccountOperationResult $result Saved or newly committed result
     * @param AccountMergeDuty $duty Required holder duty
     * @return AccountOperationResult Same strict result
     */
    private function checkedMergeSessionsResult(
        AccountOperationAssignment $assignment, AccountOperationResult $result, AccountMergeDuty $duty,
    ): AccountOperationResult
    {
        if ($result->assignmentId !== $assignment->id || $result->ownerAgentId !== $assignment->owner->agentId()) {
            throw new InvalidFormatException('The merge session result must belong to its exact assigned owner.');
        }
        $counts = AccountMergeSessionsResult::of($result->payload);
        if ($duty === AccountMergeDuty::SurvivorSessions && $counts->accessLog !== 0) {
            throw new InvalidFormatException('The survivor session result cannot transfer access log rows.');
        }

        return $result;
    }

    /**
     * @param AccountOperation $operation Canonical merge whose committed source fact is needed
     * @return AccountMergeGiveResult Exact nonsecret source fact
     */
    private function mergeSessionsGive(AccountOperation $operation): AccountMergeGiveResult
    {
        $assignment = Hilos::$db->accountOperationAssignments->byIdentity(
            $operation->id, AccountMergeStage::Go->value, AccountMergeDuty::Give->value,
        );
        if ($assignment === null) {
            throw new ValidationException('The merge is waiting for the account handover.');
        }
        $owner = new AccountOperationOwnerAddress(HilosAgentType::HILOS_USER, (string)$operation->loserUserId);
        if ($assignment->operationId !== $operation->id || $assignment->stage !== AccountMergeStage::Go->value
            || $assignment->assignmentKey !== AccountMergeDuty::Give->value || $assignment->userId !== $operation->loserUserId
            || !$assignment->owner->equals($owner) || !$assignment->payload->equals(AccountOperationAssignmentPayload::fromJson('{}'))) {
            throw new InvalidFormatException('The merge handover must belong to its canonical source owner.');
        }
        $result = Hilos::$db->accountOperationResults->byAssignment($assignment->id);
        if ($result === null) {
            throw new ValidationException('The merge is waiting for the account handover.');
        }
        if ($result->assignmentId !== $assignment->id || $result->ownerAgentId !== $owner->agentId()) {
            throw new InvalidFormatException('The merge handover result must belong to its exact assigned owner.');
        }
        $give = AccountMergeGiveResult::of($result->payload);
        if (($operation->mergeChoice->secondFactorFate === SecondFactorFate::BOTH) !== ($give->effectiveWaitDays !== null)) {
            throw new InvalidFormatException('The merge handover wait must match its operation choice.');
        }

        return $give;
    }

    /**
     * Handles the users library's expired-hold frame for one browser (HIL-1411).
     *
     * What an expired hold owes the person waiting on it. They are about to type a code
     * into a registration that no longer exists, and "invalid code" would read as their
     * mistake - so the step is named for them rather than the code being refused, and the
     * reason travels with it so the surface can say what actually happened.
     *
     * The step used to go BACK to the address field, and since HIL-828 it goes FORWARD to
     * the screen that says the code is dead and offers a new one. Without that this
     * converge would undo the feature inside its own first minute: the browser flips to
     * the expired screen the moment its own countdown reaches zero, and a frame arriving
     * seconds later on the cron rule would sweep it off that screen, button and all.
     * Landing both on ONE state is what makes the order of the two stop mattering.
     *
     * Only the owning session is rolled back (HIL-608). The identifier may still be held
     * by another browser whose own code is perfectly good, and taking that browser off its
     * code screen because a stranger's attempt ran out would be somebody else's timer
     * ending this person's registration.
     *
     * Last, the session's tabs are told the step it stands on now (HIL-2561), so a tab with its
     * window closed opens it on the address field rather than on the code it no longer has.
     *
     * @param string $sessionToken Session cookie token whose hold just expired
     * @param string $identifier Normalized identifier that hold was on
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When a state frame cannot be named
     */
    private function rollBackRegistrationWaiters(string $sessionToken, string $identifier): void
    {
        // Read before the durable row goes, since the live sockets are found through it.
        $acceptKeys = $this->sessionConnectionKeys($sessionToken);
        foreach (Hilos::$rt->hilosRegistrationWaiters->forIdentifier($identifier) as $waiter) {
            if ($waiter->sessionToken === $sessionToken) {
                $acceptKeys[] = $waiter->acceptKey;
            }
        }

        // The durable memory goes next, still ahead of the first signal: the hold is
        // gone, so a tab reconnecting a second later must be told the identifier step by
        // the handshake, not parked again on a code screen this very sweep is closing.
        // Cleared on THIS session's row alone, not on every session waiting on the
        // address - the narrowing HIL-608 made, kept when the memory moved onto the row.
        Hilos::$db->sessions->findByToken($sessionToken)?->actions->releasePendingRegistration();
        $this->dropCodeSendProgress($sessionToken);

        foreach (array_unique($acceptKeys) as $acceptKey) {
            Hilos::$rt->hilosRegistrationWaiters->actions->release($acceptKey);

            $this->sendToUser(
                HilosSignalConstants::HILOS_AUTH_CONVERGE,
                $acceptKey,
                new AuthConvergeSignalData(
                    $acceptKey,
                    $identifier,
                    AuthFlowStep::CODE_EXPIRED,
                    AuthFlowIntent::REGISTER,
                    AuthMessages::forNoticeCode(AuthFlowOutcome::CODE_RESERVATION_EXPIRED),
                    AuthFlowOutcome::CODE_RESERVATION_EXPIRED,
                ),
            );
        }
        $this->publishAuthStep($sessionToken);
    }

    /**
     * Drops registration waiters whose connection is no longer live (HIL-415).
     *
     * A waiter is released when its identifier resolves, and a browser closed on the code
     * screen never resolves anything - so without this the collection would only grow, and
     * a converge would be broadcast to sockets that are gone. The walk is over the waiters
     * and not over the connections, because there are at most a handful of the former and
     * as many of the latter as the chat has readers; while nobody is registering it costs
     * one count().
     *
     * @throws HilosException On runtime failure
     */
    private function sweepRegistrationWaiters(): void
    {
        if (count(Hilos::$rt->hilosRegistrationWaiters) === 0) {
            return;
        }

        // A project with no session-stage connections has nothing to compare a waiter
        // against, and dropping every one of them on that ignorance would be worse than
        // keeping them: the same nothing-to-do sessionConnectionKeys() answers with.
        $connections = Hilos::$rt?->sessionConnectionsSource();
        if ($connections === null) {
            return;
        }

        foreach (Hilos::$rt->hilosRegistrationWaiters as $waiter) {
            $acceptKey = $waiter->acceptKey;
            if ($connections->get($acceptKey) === null) {
                Hilos::$rt->hilosRegistrationWaiters->actions->release($acceptKey);
            }
        }
    }

    /**
     * Drops the provider sign-ins that ended long enough ago that nobody is coming back for them
     * (HIL-1044).
     *
     * Only ended trips: one still going is ended by a fact and never by the clock. The age is
     * the one the send-progress line goes by ({@see self::sweepCodeSendAttempts()}) - past a
     * code's lifetime nobody is waiting on a sign-in screen any more either - and a trip that
     * ended while its tab was away and is reclaimed here was never applied, so nobody signed in.
     *
     * @throws EnvException When the verification TTL key is missing, outside the catalog, or of the wrong type
     * @throws HilosException On runtime failure
     */
    private function sweepOAuthTrips(): void
    {
        $trips = Hilos::$rt->hilosOAuthTrips;
        if (count($trips) === 0) {
            return;
        }

        $trips->actions->forgetEnded(
            Hilos::$env[EnvConstants::HILOS_VERIFICATION_TTL_SEC]->int() * TimeConstants::MS_PER_SECOND,
        );
    }

    /**
     * Drops the send-progress lines that have outlived their codes (HIL-826).
     *
     * The line's own reclamation, and it is deliberately NOT the rule the toast stacks settle
     * by ({@see self::sweepSessionToasts()}): a toast lives only while somebody may be looking
     * at it, so a session with no socket loses it, while the line has to SURVIVE having no
     * socket. A reload drops every tab of a browser for a moment, and coming back to the same
     * line is half of what the leaf is for. The waiter sweep beside this one is no model
     * either - waits are parked per CONNECTION and the line is the session's, so releasing it
     * with the first waiter of a two-tab browser would take the line off the second tab's
     * screen mid-send.
     *
     * What is left is time. Past the challenge's own lifetime there is no code to enter any
     * more, so a line still describing one is describing nothing; the same number the pending
     * registrations are swept by ({@see self::sweepPendingRegistrations()}).
     *
     * Nothing is published for the rows it drops: a line that old belongs to a screen nobody
     * is on, and a tab that comes back is told by its handshake - which is exactly why the
     * empty frame is sent there.
     *
     * @throws EnvException When the verification TTL key is missing, outside the catalog, or of the wrong type
     * @throws HilosException On runtime failure
     */
    private function sweepCodeSendAttempts(): void
    {
        $attempts = Hilos::$rt?->hilosCodeSendAttempts;
        if ($attempts === null || count($attempts) === 0) {
            return;
        }

        $attempts->actions->forgetStale(
            Hilos::$env[EnvConstants::HILOS_VERIFICATION_TTL_SEC]->int() * TimeConstants::MS_PER_SECOND,
        );
    }

    /**
     * Drops the profile flows whose code has died (HIL-1182).
     *
     * By the code's own moment and by no clock of this library's: a flow lives exactly as long as
     * the code its proof stands on, and the moment that code dies is written on the row.
     *
     * Nothing is published, for the reason {@see self::sweepCodeSendAttempts()} gives: the next
     * step of a window over a dead flow is refused anyway, a tab that comes back is told by its
     * handshake, and the list sent there already leaves a dead flow out.
     *
     * @throws HilosException On runtime failure
     */
    private function sweepProfileFlows(): void
    {
        $flows = Hilos::$rt?->hilosProfileFlows;
        if ($flows === null || count($flows) === 0) {
            return;
        }

        $flows->actions->forgetExpired(TimeHelper::nowMs());
    }

    /**
     * Drops recovery waiters whose connection is no longer live (HIL-416).
     *
     * The same reclamation the registration waiters get, and needed for the same reason:
     * a browser closed on the code or password screen resolves nothing, so without this
     * the collection would only grow and a converge would be broadcast to sockets that
     * are gone. It is a second walk rather than a shared one because the two collections
     * are two: they are parked by different flows, and a sweep that knew about both
     * would have to be told which is which anyway.
     *
     * @throws HilosException On runtime failure
     */
    private function sweepRecoveryWaiters(): void
    {
        if (count(Hilos::$rt->hilosRecoveryWaiters) === 0) {
            return;
        }

        // A project with no session-stage connections has nothing to compare a waiter
        // against, and dropping every one of them on that ignorance would be worse than
        // keeping them: the same nothing-to-do sessionConnectionKeys() answers with.
        $connections = Hilos::$rt?->sessionConnectionsSource();
        if ($connections === null) {
            return;
        }

        foreach (Hilos::$rt->hilosRecoveryWaiters as $waiter) {
            $acceptKey = $waiter->acceptKey;
            if ($connections->get($acceptKey) === null) {
                Hilos::$rt->hilosRecoveryWaiters->actions->release($acceptKey);
            }
        }
    }

    /**
     * Holds a proven sign-in on its second factor when the gate says so (HIL-494).
     *
     * The gate ({@see SecondFactorGate}) is asked on every path that ends a proof; a sign-in it
     * lets through is left to the caller, which signs it in as before.
     *
     * @param Session $session Session the proof arrived on
     * @param int $userId Person the proof resolved to
     * @param ?string $initiatorAcceptKey Connection whose submit is answered, or null when nobody is waiting on one
     * @param ?string $ack Sentence to show once the step passes, or null when none is owed
     * @param ?string $requestId Request id of the submit waiting on the answer, or null
     * @param ?string $action Action name the answer is for, or null
     * @return bool True when the sign-in was held, false when it passes
     * @throws HilosException On database, runtime, or settings failure
     * @throws InvalidArgumentException When a state frame cannot be named
     */
    private function holdForSecondFactor(
        Session $session,
        int $userId,
        ?string $initiatorAcceptKey,
        ?string $ack,
        ?string $requestId,
        ?string $action,
    ): bool {
        $verdict = $this->secondFactorVerdict($session, $userId);
        if ($verdict === SecondFactorGate::PASS) {
            return false;
        }

        $this->holdSecondFactorWait($session, $userId, $verdict, $initiatorAcceptKey, $ack, $requestId, $action);

        return true;
    }

    /**
     * Refuses a proven sign-in into an account whose erasure has begun (HIL-1939).
     *
     * Asked on every path that ends a proof, ahead of the block and of the second-factor gate: the
     * person proved who they are, and the account they proved is on its way out, so nothing is
     * bound and no code is asked for. It is a door of its own and not a kind of block - a project
     * that enforces no block closes it all the same, and no "Access closed" card goes up, because
     * there is nobody left to give the browser back to. The answer to the submit rolls the surface
     * back to the address field with the erasing words; every tab is told the session as it is. A
     * second-factor wait the proof arrived on is let go, as the block lets it go.
     *
     * No confirmation is credited and the throttle is not told: neither has anyone left to serve.
     *
     * @param Session $session Session the proof arrived on
     * @param int $userId Person the proof resolved to
     * @param ?string $initiatorAcceptKey Connection whose submit is answered, or null when nobody is waiting on one
     * @param ?string $requestId Request id of the submit waiting on the answer, or null
     * @param ?string $action Action name the answer is for, or null
     * @return bool True when the sign-in was refused, false when no erasure of the account has begun
     * @throws HilosException When the deletion requests or the session cannot be read or written
     * @throws InvalidArgumentException When a state frame cannot be named
     */
    private function refuseErasingSignIn(
        Session $session,
        int $userId,
        ?string $initiatorAcceptKey,
        ?string $requestId,
        ?string $action,
    ): bool {
        if (Hilos::$db->accountDeletions->startedOf($userId) === null) {
            return false;
        }

        if ($session->pendingSecondFactorUserId !== null) {
            $session->actions->releasePendingSecondFactor();
        }
        $this->logAgentInfo('account_erasing_refused ' . json_encode([
            'event' => 'account_erasing_refused',
            'user' => $userId,
            'session' => $session->id,
        ]));

        $this->publishBlockedCardState(
            $session,
            $initiatorAcceptKey,
            $requestId,
            $action,
            AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_ACCOUNT_ERASING,
                AuthFlowStep::IDENTIFIER,
                AuthFlowIntent::LOGIN,
            )->toArray(),
        );

        return true;
    }

    /**
     * Refuses a sign-in into an account a merge holds: the survivor while it runs, or the
     * account already folded into another.
     *
     * The account's own merge mark is read past the local mirror: a merge committed while the
     * sign-in travelled may not have reached it yet, and the mirrored block or second-factor
     * policy would then answer in its place.
     *
     * @param ?Session $session Session the proof arrived on, if still present
     * @param int $userId Account resolved by the proof
     * @param ?string $initiatorAcceptKey Submitting connection, if present
     * @param ?string $requestId Submit being answered
     * @param ?string $action Action being answered
     * @return bool Whether the saved merge fact refused the sign-in
     * @throws HilosException When the merge or session cannot be read or written
     */
    private function refuseMergingSignIn(
        ?Session $session,
        int $userId,
        ?string $initiatorAcceptKey,
        ?string $requestId,
        ?string $action,
    ): bool {
        try {
            $blocked = AccountMergeAccess::blocksSignIn($userId)
                || Hilos::$db->userMerges->isMergedInDatabase($userId);
        } catch (JsonException $failure) {
            throw new DatabaseException('Could not decode the saved account merge result', previous: $failure);
        }
        if (!$blocked) {
            return false;
        }

        $this->publishMergingSignInRefusal($session, $initiatorAcceptKey, $requestId, $action);

        return true;
    }

    /**
     * Delivers the existing merge refusal after the account was found closed.
     *
     * @param ?Session $session Session waiting for sign-in, if still present
     * @param ?string $initiatorAcceptKey Submitting connection, if present
     * @param ?string $requestId Submit being answered
     * @param ?string $action Action being answered
     * @throws HilosException When the pending sign-in cannot be released or the refusal cannot be published
     */
    private function publishMergingSignInRefusal(
        ?Session $session,
        ?string $initiatorAcceptKey,
        ?string $requestId,
        ?string $action,
    ): void {
        if ($session === null) {
            return;
        }
        if ($session->pendingSecondFactorUserId !== null) {
            $session->actions->releasePendingSecondFactor();
        }
        $outcome = AuthFlowOutcome::rejectTo(
            AuthFlowOutcome::CODE_ACCOUNT_MERGING,
            AuthFlowStep::IDENTIFIER,
            AuthFlowIntent::LOGIN,
            AccountMergeAccess::REFUSED_MESSAGE,
        )->toArray();
        $this->publishBlockedCardState($session, $initiatorAcceptKey, $requestId, $action, $outcome);
        if ($initiatorAcceptKey !== null && ($requestId === null || $action === null)) {
            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $session->token,
                sessionId: $session->id,
                userId: $session->userId,
                acceptKeys: [$initiatorAcceptKey],
                pendingAck: $this->sessionPendingAck($session),
                pendingAuthStep: $this->pendingAuthStepFor($session),
                outcome: $outcome,
            ));
        }
    }

    /**
     * Refuses a proven sign-in into a blocked account, and leaves the "Access closed" card instead (HIL-289).
     *
     * Asked on every path that ends a proof, BEFORE the second-factor gate: a person whose account
     * is blocked is not asked for a code only to be turned away after it. Nothing is bound, so the
     * session stays what it was, and it is marked with the account - every tab of the browser
     * shows the card, the reply to the submit rolls the surface back to the address field under it.
     * A second-factor wait the proof arrived on is let go: nothing it could lead to is allowed.
     *
     * The throttle is not told ({@see ThrottleGate::reportAuthenticated()} is reached only by the
     * sign-in itself): the password was right, and the session did not come up either.
     *
     * A fresh proof by the very method the data copy would ask for counts as its confirmation. The
     * confirmation is the person's, so their agent records it and tells every tab of the browser
     * through the one door every confirmation takes ({@see StepUpConfirmations::record()}, HIL-1330),
     * on a frame this library sends without waiting (HIL-1407): the card and the answer go at once.
     * An account folded into another one is credited nothing.
     *
     * @param Session $session Session the proof arrived on
     * @param int $userId Person the proof resolved to
     * @param ?string $initiatorAcceptKey Connection whose submit is answered, or null when nobody is waiting on one
     * @param ?string $requestId Request id of the submit waiting on the answer, or null
     * @param ?string $action Action name the answer is for, or null
     * @param ?string $provenBy Fresh sign-in proof eligible to credit export confirmation
     * @return bool True when the sign-in was refused, false when the account is not blocked
     * @throws HilosException When the flag, the session, the identities or the confirmations cannot be read or written
     * @throws InvalidArgumentException When a state frame or the credit cannot be named or queued
     */
    private function refuseBlockedSignIn(
        Session $session,
        int $userId,
        ?string $initiatorAcceptKey,
        ?string $requestId,
        ?string $action,
        ?string $provenBy = null,
    ): bool {
        if (!$this->enforcesAccountBlock() || !isset(Hilos::$db->users[$userId]) || Hilos::$db->users[$userId]->block !== true) {
            return false;
        }

        // A browser the block already threw out of this same account stays "was inside": proving the
        // password again lowers nothing (HIL-1188). A card about another account is rewritten whole.
        $session->actions->holdBlockedNotice($userId, $session->blockedUserId === $userId && $session->blockedSignedIn);
        if ($provenBy !== null && StepUpSettings::isEnabled(StepUpOperationKey::EXPORT_DATA)
            && (new StepUpMethodResolver())->resolve($userId)?->method === $provenBy
        ) {
            $this->askPersonAgent($userId, HilosSignalConstants::HILOS_USER_STEP_UP_CREDIT, new UserStepUpCreditSignalData(
                $userId,
                StateProtectedModeRuntime::hashSessionToken($session->token),
                StepUpOperationKey::EXPORT_DATA,
                HilosSignalConstants::HILOS_USER_STEP_UP_CREDIT_DONE,
            ));
        }
        if ($session->pendingSecondFactorUserId !== null) {
            $session->actions->releasePendingSecondFactor();
        }
        $this->logAgentInfo('account_block_refused ' . json_encode([
            'event' => 'account_block_refused',
            'user' => $userId,
            'session' => $session->id,
        ]));

        $this->publishBlockedCardState(
            $session,
            $initiatorAcceptKey,
            $requestId,
            $action,
            AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_ACCOUNT_BLOCKED,
                AuthFlowStep::IDENTIFIER,
                AuthFlowIntent::LOGIN,
            )->toArray(),
        );

        return true;
    }

    /**
     * Hands one person's write to the person's agent, unless the person can no longer be addressed (HIL-1407).
     *
     * A person erased or folded into someone else gets no frame: the erasure and the merge took
     * their confirmations and their trust away already, and there is nothing left to write. Nobody
     * waits on the answer: this library answered the browser before it asked, and only logs a
     * refusal when the answer comes back under the name the request carries.
     *
     * @param int $userId Person whose agent writes, the index of the frame
     * @param string $signalName Frame name the person's agent declared
     * @param SignalDataInterface $request The request the agent writes and answers
     * @throws LogicException When a collection's class constants are not configured
     * @throws InvalidArgumentException When a stored row is not the collection's object type, or the frame cannot be named or queued
     * @throws DatabaseException When the person or the merges cannot be loaded
     */
    private function askPersonAgent(int $userId, string $signalName, SignalDataInterface $request): void
    {
        try {
            AddressablePerson::require($userId);
        } catch (ValidationException) {
            return;
        }

        $this->sendToAgent($signalName, $request);
    }

    /**
     * Tells every tab of a browser what its session is now that its card went up or down, answering one submit (HIL-289).
     *
     * The shape {@see publishSecondFactorStep()} gives its step: the tabs that did not act get the
     * state, the one whose submit is waiting gets the same state with the answer, in a frame of its
     * own - an answer names a single connection, and the project answers the first one a frame names.
     * The card itself is not passed: {@see publishSessionState()} reads it off the row for both.
     *
     * @param Session $session Session whose tabs are told
     * @param ?string $initiatorAcceptKey Connection whose submit is answered, or null when nobody is waiting on one
     * @param ?string $requestId Request id of the submit waiting on the answer, or null
     * @param ?string $action Action name the answer is for, or null
     * @param ?array<string, mixed> $outcome Answer to give that submit, or null for a plain acknowledgement
     * @throws InvalidArgumentException When a state frame cannot be named
     * @throws HilosException When the session's step, its connections or its card cannot be read
     */
    private function publishBlockedCardState(
        Session $session,
        ?string $initiatorAcceptKey,
        ?string $requestId,
        ?string $action,
        ?array $outcome,
    ): void {
        $step = $this->pendingAuthStepFor($session);
        $answered = $requestId !== null && $action !== null ? $initiatorAcceptKey : null;
        $others = array_values(array_filter(
            $this->sessionConnectionKeys($session->token),
            static fn (string $acceptKey): bool => $acceptKey !== $answered,
        ));
        if ($others !== []) {
            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $session->token,
                sessionId: $session->id,
                userId: $session->userId,
                acceptKeys: $others,
                pendingAck: $this->sessionPendingAck($session),
                pendingAuthStep: $step,
            ));
        }
        if ($answered !== null) {
            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $session->token,
                sessionId: $session->id,
                userId: $session->userId,
                acceptKeys: [$answered],
                pendingAck: $this->sessionPendingAck($session),
                pendingAuthStep: $step,
                requestId: $requestId,
                action: $action,
                outcome: $outcome,
            ));
        }
    }

    /**
     * Asks the second-factor gate about one person on one browser (HIL-494).
     *
     * @param Session $session Session the proof arrived on
     * @param int $userId Person the proof resolved to
     * @return string A {@see SecondFactorGate} verdict
     * @throws HilosException On database or settings failure
     */
    private function secondFactorVerdict(Session $session, int $userId): string
    {
        $sessionId = $session->id;
        if ($sessionId === null) {
            return SecondFactorGate::PASS;
        }

        return SecondFactorGate::verdict($sessionId, $userId, SecondFactorPolicy::current());
    }

    /**
     * Writes the second-factor wait on the session row and moves every tab of the browser to its step.
     *
     * The wait lives on the row, not on a socket, which is what lets a reload, a second tab and a
     * restarted daemon come back to it. Every tab of the session is told; the one whose submit
     * is waiting is told with the answer, in a frame of its own, because an answer names a single
     * connection.
     *
     * @param Session $session Session to hold
     * @param int $userId Person the proof resolved to
     * @param string $verdict Gate verdict that holds it (VERIFY or SETUP)
     * @param ?string $initiatorAcceptKey Connection whose submit is answered, or null when nobody is waiting on one
     * @param ?string $ack Sentence to show once the step passes, or null when none is owed
     * @param ?string $requestId Request id of the submit waiting on the answer, or null
     * @param ?string $action Action name the answer is for, or null
     * @throws HilosException On database, runtime, or settings failure
     * @throws InvalidArgumentException When a state frame cannot be named
     */
    private function holdSecondFactorWait(
        Session $session,
        int $userId,
        string $verdict,
        ?string $initiatorAcceptKey,
        ?string $ack,
        ?string $requestId,
        ?string $action,
    ): void {
        $mode = $verdict === SecondFactorGate::SETUP ? SecondFactorPendingMode::SETUP : SecondFactorPendingMode::VERIFY;
        $until = TimeHelper::nowMs() + Hilos::$env[EnvConstants::HILOS_VERIFICATION_TTL_SEC]->int() * TimeConstants::MS_PER_SECOND;
        $session->actions->holdPendingSecondFactor($userId, $mode, $until, $ack);

        $step = $this->secondFactorStep($userId, $mode, $until);
        $this->publishSecondFactorStep($session, $step, $initiatorAcceptKey, $requestId, $action, $this->secondFactorOutcome($step));
    }

    /**
     * Counts one wrong code against a browser's wait, and lets the wait go at the ceiling (HIL-494).
     *
     * @param string $sessionToken Session cookie token of the browser that sent the code
     * @throws HilosException On database, runtime, or settings failure
     * @throws InvalidArgumentException When a state frame cannot be named
     */
    private function countSecondFactorMiss(string $sessionToken): void
    {
        $session = Hilos::$db->sessions->findByToken($sessionToken);
        if ($session === null) {
            return;
        }

        $misses = $session->actions->missPendingSecondFactor();
        if ($misses === 0 || $misses < Hilos::$env[EnvConstants::HILOS_VERIFICATION_MAX_ATTEMPTS]->int()) {
            return;
        }

        $this->releaseSecondFactorWait($session, null, AuthFlowOutcome::CODE_SECOND_FACTOR_ATTEMPTS, null, null, null);
    }

    /**
     * Lets a browser's wait go on the users library's word, and answers the submit that asked (HIL-494).
     *
     * @param AuthSecondFactorCancelSignalData $frame Browser, the submit to answer and why
     * @throws HilosException On database or runtime failure
     * @throws InvalidArgumentException When a state frame cannot be named
     */
    private function cancelSecondFactorWait(AuthSecondFactorCancelSignalData $frame): void
    {
        $session = Hilos::$db->sessions->findByToken($frame->sessionToken);
        if ($session === null) {
            $this->answerLibraryAction(
                $frame->acceptKey,
                $frame->sessionToken,
                $frame->action,
                $frame->requestId,
                $frame->outcome,
            );

            return;
        }

        $this->releaseSecondFactorWait(
            $session,
            $frame->acceptKey,
            $frame->code,
            $frame->requestId,
            $frame->action,
            $frame->outcome ?? AuthFlowOutcome::moveTo(AuthFlowStep::IDENTIFIER, AuthFlowIntent::LOGIN)->toArray(),
        );
    }

    /**
     * Takes away what a person's second factor let this library keep, once the factor is gone (HIL-494).
     *
     * Every browser still waiting on a code from that factor is sent back to the address field:
     * nothing can produce the code any more. The browsers trusted to skip the step are not this
     * library's to forget: the person's agent took their trust away with the factor, in the same
     * transaction (HIL-1407).
     *
     * @param int $userId Person whose second factor is gone
     * @throws HilosException On database or runtime failure
     * @throws InvalidArgumentException When a state frame cannot be named
     */
    private function forgetSecondFactor(int $userId): void
    {
        foreach (Hilos::$db->sessions->whereColumnIs(ObjectSession::pendingSecondFactorUserId, $userId) as $session) {
            $this->releaseSecondFactorWait($session, null, null, null, null, null);
        }
    }

    /**
     * Waits for the owners to cut their trusts to a shorter term, then answers the original setting action (HIL-1908).
     *
     * The holder writes nothing here: every trusted browser belongs to its owner, and the settings
     * library recorded the shorter term as a trust restriction in the same commit as the setting.
     * The holder waits on the trust restriction sweep for that restriction
     * ({@see SecondFactorTrustRestrictionSweep::await()}) and answers once, when the pass ends - with
     * success when nothing is owed, with a refusal naming how many trusts still stand. The term itself
     * is not taken back: sign-in holds every trust to it already. A first portion that fails is logged
     * and answered at the end of the pass, the way the sweep promises. A holder that stops before the
     * pass ends leaves the administrator unanswered.
     *
     * @param AuthSecondFactorTrustDaysApplySignalData $ask Restriction to wait on and the original handover address
     * @param ?string $attemptId Master-issued parking identity for this continuation
     */
    private function applyTrustDays(AuthSecondFactorTrustDaysApplySignalData $ask, ?string $attemptId): void
    {
        try {
            $this->trustRestrictionSweep()->await($ask->restrictionId, function (int $owing) use ($ask, $attemptId): void {
                $this->sendToAgent(
                    $ask->replySignal,
                    HandoverAnswerSignalData::to(
                        $ask,
                        $owing === 0 ? null : ActionRefusal::said(sprintf(self::TRUST_TERM_TRUSTS_LEFT_MESSAGE, $owing)),
                    ),
                    $attemptId,
                );
            });
        } catch (HilosException $e) {
            // The request stays with the sweep, which answers it when the pass ends.
            $this->logAgentWarning("Second-factor trust term: trusted browsers not asked yet: {$e->getMessage()}");
        }
    }

    /**
     * Applies a second factor turned off for the installation, then answers the original setting action (HIL-1303).
     *
     * Every sign-in still waiting on a code or on enrolment is let go back to the address field with
     * no reason given, the way it is when a person's last app goes ({@see forgetSecondFactor()}):
     * nothing will ask for that code any more, and the next proof walks through the gate. A failure
     * here is answered at once and asks the owners for nothing: the restriction already holds at the
     * door, and the next pass of the sweep, or the owner's own start, forgets the trusts.
     *
     * When the switch-off recorded a trust restriction, the trusted browsers are forgotten by their
     * owners, not here (HIL-1909): the holder waits on the trust restriction sweep for that
     * restriction ({@see SecondFactorTrustRestrictionSweep::await()}) and answers when the pass ends -
     * with success when nothing is owed, with a refusal when some trusts still stand. The switch-off
     * itself is not taken back. A first portion that fails is logged and answered at the end of the
     * pass, the way the sweep promises.
     *
     * @param AuthSecondFactorDisableApplySignalData $ask Restriction to wait on, if any, and the original handover address
     * @param ?string $attemptId Master-issued parking identity for this continuation
     * @throws InvalidArgumentException When the handover answer cannot be routed
     */
    private function applySecondFactorDisable(AuthSecondFactorDisableApplySignalData $ask, ?string $attemptId): void
    {
        try {
            foreach (Hilos::$db->sessions->findAwaitingSecondFactor() as $session) {
                $this->releaseSecondFactorWait($session, null, null, null, null, null);
            }
        } catch (WiringRefusal $refusal) {
            $this->logAgentError("Second factor turned off is not wired: {$refusal->getMessage()}");
            $this->sendToAgent(
                $ask->replySignal,
                HandoverAnswerSignalData::to($ask, ActionRefusal::fromThrowable($refusal)),
                $attemptId,
            );

            return;
        } catch (Throwable $e) {
            $refusal = ActionRefusal::fromThrowable($e);
            if ($refusal->isInternal()) {
                $this->logAgentError("Second factor turned off apply failed: {$e->getMessage()}");
            }
            $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal), $attemptId);

            return;
        }

        if ($ask->restrictionId === null) {
            $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, null), $attemptId);

            return;
        }

        try {
            $this->trustRestrictionSweep()->await($ask->restrictionId, function (int $owing) use ($ask, $attemptId): void {
                $this->sendToAgent(
                    $ask->replySignal,
                    HandoverAnswerSignalData::to($ask, $owing === 0 ? null : ActionRefusal::said(self::SECOND_FACTOR_OFF_TRUSTS_LEFT_MESSAGE)),
                    $attemptId,
                );
            });
        } catch (HilosException $e) {
            // The request stays with the sweep, which answers it when the pass ends.
            $this->logAgentWarning("Second factor turned off: trusted browsers not asked yet: {$e->getMessage()}");
        }
    }

    /**
     * Returns every takeover to its administrator once impersonation is switched off, then answers the setting action (HIL-1308).
     *
     * Each session with an administrator behind it goes back the way the command line's Stop sends
     * it ({@see self::stopImpersonation()} with no initiator): the token is not rotated, every live
     * tab of the session is told who it is now, and the ending is logged and counted as any Stop
     * is. The administrator is then told why on that session's toast; a session with no live tab
     * is told nothing ({@see self::raiseSessionToast()}). The rows are read when the frame
     * arrives, and a takeover asked for after it is refused at its own start by this same holder.
     *
     * A session already out of its takeover - a Stop that got there first, a row that is gone - is
     * passed over without a word. Any other failure of one session is logged and the walk goes on:
     * the switch is off for everybody, and one broken row must not keep the rest inside somebody
     * else's account. The write is then refused with the first such failure.
     *
     * @param AuthImpersonationOffApplySignalData $ask The original handover address
     * @param ?string $attemptId Master-issued parking identity for this continuation
     * @throws InvalidArgumentException When the handover answer cannot be routed
     */
    private function applyImpersonationOff(AuthImpersonationOffApplySignalData $ask, ?string $attemptId): void
    {
        try {
            $sessions = Hilos::$db->sessions->findImpersonating();
        } catch (WiringRefusal $refusal) {
            $this->logAgentError("Impersonation switched off is not wired: {$refusal->getMessage()}");
            $this->sendToAgent(
                $ask->replySignal,
                HandoverAnswerSignalData::to($ask, ActionRefusal::fromThrowable($refusal)),
                $attemptId,
            );

            return;
        } catch (Throwable $e) {
            $refusal = ActionRefusal::fromThrowable($e);
            if ($refusal->isInternal()) {
                $this->logAgentError("Impersonation switched off apply failed: {$e->getMessage()}");
            }
            $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal), $attemptId);

            return;
        }

        $returned = [];
        $failure = null;
        foreach ($sessions as $session) {
            // Read before the return: the rebind writes the administrator into the person's place.
            $adminUserId = $session->impersonatorUserId;
            $sessionToken = $session->token;
            try {
                $this->stopImpersonation($sessionToken, null, null);
                $returned[] = $session->id;
                $this->raiseSessionToast(new RaiseSessionToastSignalData(
                    sessionTokenHash: StateProtectedModeRuntime::hashSessionToken($sessionToken),
                    addresseeUserId: $adminUserId,
                    message: ImpersonationMessages::ENDED_SWITCHED_OFF,
                    severity: SessionToastSeverity::INFO,
                    source: ImpersonationMessages::TOAST_SOURCE,
                    destination: ImpersonationMessages::TOAST_DESTINATION,
                ));
            } catch (ValidationException) {
                continue;
            } catch (Throwable $e) {
                $this->logAgentError("Impersonation switched off could not return session {$session->id}: {$e->getMessage()}");
                $failure ??= $e;
            }
        }

        if ($returned !== []) {
            $this->logAgentInfo('impersonation_switched_off ' . json_encode([
                'event' => 'impersonation_switched_off',
                'sessions' => $returned,
            ]));
        }

        $this->sendToAgent(
            $ask->replySignal,
            HandoverAnswerSignalData::to($ask, $failure === null ? null : ActionRefusal::fromThrowable($failure)),
            $attemptId,
        );
    }

    /**
     * Releases a browser's second-factor wait and sends its tabs back to the address field (HIL-494).
     *
     * @param Session $session Session whose wait ends
     * @param ?string $initiatorAcceptKey Connection whose submit is answered, or null when nobody is waiting on one
     * @param ?string $code Why the tabs go back (an AuthFlowOutcome::CODE_* value), or null when nobody was refused
     * @param ?string $requestId Request id of the submit waiting on the answer, or null
     * @param ?string $action Action name the answer is for, or null
     * @param ?array<string, mixed> $outcome Answer to give that submit, or null when there is none
     * @throws HilosException On database or runtime failure
     * @throws InvalidArgumentException When a state frame cannot be named
     */
    private function releaseSecondFactorWait(
        Session $session,
        ?string $initiatorAcceptKey,
        ?string $code,
        ?string $requestId,
        ?string $action,
        ?array $outcome,
    ): void {
        $session->actions->releasePendingSecondFactor();
        $this->publishSecondFactorStep(
            $session,
            $this->secondFactorGoneStep($code),
            $initiatorAcceptKey,
            $requestId,
            $action,
            $outcome,
        );
    }

    /**
     * Tells every tab of a browser which second-factor step it is on, answering one submit on the way (HIL-494).
     *
     * @param Session $session Session whose tabs are told
     * @param array<string, mixed> $step Step node every tab is told
     * @param ?string $initiatorAcceptKey Connection whose submit is answered, or null when nobody is waiting on one
     * @param ?string $requestId Request id of the submit waiting on the answer, or null
     * @param ?string $action Action name the answer is for, or null
     * @param ?array<string, mixed> $outcome Answer to give that submit, or null for none
     * @throws InvalidArgumentException When a state frame cannot be named
     */
    private function publishSecondFactorStep(
        Session $session,
        array $step,
        ?string $initiatorAcceptKey,
        ?string $requestId,
        ?string $action,
        ?array $outcome,
    ): void {
        $answered = $requestId !== null && $action !== null ? $initiatorAcceptKey : null;
        $others = array_values(array_filter(
            $this->sessionConnectionKeys($session->token),
            static fn (string $acceptKey): bool => $acceptKey !== $answered,
        ));

        if ($others !== []) {
            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $session->token,
                sessionId: $session->id,
                userId: $session->userId,
                acceptKeys: $others,
                pendingAck: $this->sessionPendingAck($session),
                pendingAuthStep: $step,
            ));
        }
        if ($answered !== null) {
            $this->publishSessionState(new SessionStateSignalData(
                sessionToken: $session->token,
                sessionId: $session->id,
                userId: $session->userId,
                acceptKeys: [$answered],
                pendingAck: $this->sessionPendingAck($session),
                pendingAuthStep: $step,
                requestId: $requestId,
                action: $action,
                outcome: $outcome,
            ));
        }
    }

    /**
     * Tells every live tab of a session the registration or recovery step it waits on now (HIL-2561).
     *
     * The same state frame a handshake answers with, carrying {@see pendingAuthStepFor()} - the
     * answer a reload would get. Sent when the session takes up or lets go of a step, so a tab
     * that connected before the address was taken opens its window on the code instead of empty,
     * and a window already open goes to the step at once when it has nothing to lose: an empty
     * field, an address the session wrote in, or the same address on a screen of the flow
     * (HIL-2563). The tab that started the step is not left out: the project widens the frame to
     * every socket of the session anyway, and the frame does not know which tab started it.
     *
     * A step with a reason is not sent live: the frame carries null in its place. Such a step comes
     * from one of two places. A race for the address that the session lost
     * ({@see lostRegistrationStepFor()}, identifier_taken) has its live news delivered as a
     * converge, filtered by the address; the browser would apply the step to an open window
     * whatever address is typed in it (the auth surface's applyReportedStep()), so sending it here
     * too would carry the reason to windows about a different address. A second-factor wait that
     * is gone ({@see secondFactorGoneStep()}) has no converge; the second factor speaks in a frame
     * of its own ({@see publishSecondFactorStep()}). A registration hold that ran out is not among
     * them: it answers null rather than a step with a reason, and that frame goes as it is.
     *
     * Null is sent rather than nothing because a tab that was told a code step before must lose it:
     * its closed window then opens empty, as it would on a reload, instead of on a dead code screen.
     * An open window does not move on null - it only stops holding off a step it called off itself
     * (HIL-2563) - so the reason still reaches nobody here.
     *
     * @param string $sessionToken Session cookie token whose tabs are told
     * @throws InvalidArgumentException When the state frame cannot be named, or the loaded session
     *     object type does not match the collection
     * @throws HilosException When the session, its step or its connections cannot be read
     */
    private function publishAuthStep(string $sessionToken): void
    {
        $session = Hilos::$db->sessions->findByToken($sessionToken);
        if ($session === null) {
            return;
        }

        $step = $this->pendingAuthStepFor($session);
        if ($step !== null && ($step[HandshakeResponseSignalData::code] ?? null) !== null) {
            $step = null;
        }

        $acceptKeys = $this->sessionConnectionKeys($sessionToken);
        if ($acceptKeys === []) {
            return;
        }

        $this->publishSessionState(new SessionStateSignalData(
            sessionToken: $session->token,
            sessionId: $session->id,
            userId: $session->userId,
            acceptKeys: $acceptKeys,
            pendingAck: $this->sessionPendingAck($session),
            pendingAuthStep: $step,
        ));
    }

    /**
     * Describes the second-factor step a session waits on, or null when it waits on none (HIL-494).
     *
     * A wait whose moment has passed answers null here: it is released by the handshake that
     * reports it ({@see pendingAuthStepFor()}), not by a read.
     *
     * @param Session $session Session to describe
     * @return ?array<string, mixed> Step node, or null when no live wait stands
     * @throws HilosException On database or settings failure
     */
    private function secondFactorStepFor(Session $session): ?array
    {
        $userId = $session->pendingSecondFactorUserId;
        $mode = $session->pendingSecondFactorMode;
        $until = $session->pendingSecondFactorUntil;
        if ($userId === null || $mode === null || $until === null || $until <= TimeHelper::nowMs()) {
            return null;
        }

        return $this->secondFactorStep($userId, $mode, $until);
    }

    /**
     * Builds the step node of a second-factor wait (HIL-494).
     *
     * The code step and the last screen of an enrolment on the way in are served alike: the
     * factor exists once the enrolment is confirmed, and the codes it showed are not kept
     * anywhere a reload reads - they stay reachable from the profile.
     *
     * @param int $userId Person the wait is for
     * @param string $mode Screen the wait is on (a {@see SecondFactorPendingMode} value)
     * @param int $until Moment the wait runs out, in epoch milliseconds
     * @return array<string, mixed> Step node
     * @throws HilosException On database or settings failure
     */
    private function secondFactorStep(int $userId, string $mode, int $until): array
    {
        $reset = Hilos::$db->secondFactorResets->liveOf($userId);

        return [
            HandshakeResponseSignalData::identifier => null,
            HandshakeResponseSignalData::kind => null,
            HandshakeResponseSignalData::intent => AuthFlowIntent::LOGIN,
            HandshakeResponseSignalData::step => $mode === SecondFactorPendingMode::SETUP
                ? AuthFlowStep::SECOND_FACTOR_SETUP
                : AuthFlowStep::SECOND_FACTOR,
            HandshakeResponseSignalData::channel => null,
            HandshakeResponseSignalData::expiresAt => $until,
            HandshakeResponseSignalData::code => null,
            HandshakeResponseSignalData::message => null,
            HandshakeResponseSignalData::secondFactor => [
                HandshakeResponseSignalData::trustDeviceDays => SecondFactorPolicy::current()->trustDeviceDays(),
                HandshakeResponseSignalData::resetEffectiveAt => $reset === null
                    ? null
                    : $reset->effectiveAt,
            ],
        ];
    }

    /**
     * Builds the step node a released wait sends its tabs to: the address field (HIL-494).
     *
     * @param ?string $code Why (an AuthFlowOutcome::CODE_* value), or null when nobody was refused
     * @return array<string, mixed> Step node naming no address
     */
    private function secondFactorGoneStep(?string $code): array
    {
        return [
            HandshakeResponseSignalData::identifier => null,
            HandshakeResponseSignalData::kind => null,
            HandshakeResponseSignalData::intent => AuthFlowIntent::LOGIN,
            HandshakeResponseSignalData::step => AuthFlowStep::IDENTIFIER,
            HandshakeResponseSignalData::channel => null,
            HandshakeResponseSignalData::expiresAt => null,
            HandshakeResponseSignalData::code => $code,
            HandshakeResponseSignalData::message => $code === null ? null : AuthMessages::forNoticeCode($code),
        ];
    }

    /**
     * The answer a submit that ended in a second-factor wait is given (HIL-494).
     *
     * @param array<string, mixed> $step Step node of the wait
     * @return array<string, mixed> Wire form of the outcome
     */
    private function secondFactorOutcome(array $step): array
    {
        $data = $step[HandshakeResponseSignalData::secondFactor];

        return AuthFlowOutcome::moveToSecondFactor(
            $step[HandshakeResponseSignalData::step],
            new SecondFactorStepData(
                $data[HandshakeResponseSignalData::trustDeviceDays],
                $data[HandshakeResponseSignalData::resetEffectiveAt],
            ),
            $step[HandshakeResponseSignalData::expiresAt],
        )->toArray();
    }

    /**
     * Trusts a browser for a person after the second factor was shown on it (HIL-494).
     *
     * The confirmation is the trust's grant; the person's agent grants or renews the pair.
     *
     * @param int $sessionId Session row of the browser
     * @param int $userId Person who asked not to be asked again
     */
    private function trustBrowser(int $sessionId, int $userId): void
    {
        try {
            $days = SecondFactorPolicy::current()->trustDeviceDays();
            if ($days === null) {
                return;
            }

            $grantedAt = TimeHelper::nowMs();
            $this->grantTrust(
                $sessionId,
                $userId,
                $grantedAt + $days * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
                $grantedAt,
            );
        } catch (WiringRefusal) {
            $this->logAgentError("Optional browser trust grant for #{$userId} has unavailable source wiring");
        } catch (Throwable) {
            $this->logAgentError("Optional browser trust grant for #{$userId} could not be requested");
        }
    }

    /**
     * Asks the person's agent to grant or renew trust after the successful sign-in.
     * A refused or lost optional grant never starts a fallback write in this library.
     *
     * @param int $sessionId Session row of the browser
     * @param int $userId Person the browser is trusted for
     * @param int $until Moment the trust runs out (epoch milliseconds)
     * @param int $grantedAt Moment the second factor was confirmed with the trust asked for (epoch milliseconds)
     * @throws HilosException On database failure, or when the renewal cannot be asked for
     * @throws InvalidArgumentException When the renewal frame cannot be named or queued
     */
    private function grantTrust(int $sessionId, int $userId, int $until, int $grantedAt): void
    {
        $this->askPersonAgent($userId, HilosSignalConstants::HILOS_USER_BROWSER_TRUST_RENEW, new UserBrowserTrustRenewSignalData(
            $userId,
            $sessionId,
            $until,
            $grantedAt,
            HilosSignalConstants::HILOS_USER_BROWSER_TRUST_RENEW_DONE,
        ));
    }

    /**
     * Signs one session in on the library's word and answers the surface that asked.
     *
     * The ending shared by every ceremony that proves who somebody is against an account
     * that already exists. The mark goes on the sockets BEFORE the sign-in, because the
     * surface closes on the identity coming up and would otherwise take the sentence with
     * it (HIL-422); the reply goes last, after the session is really up.
     *
     * A first proof meets the second-factor gate before anything is bound (HIL-494): a person
     * with a factor to show, or one an administrator requires to enrol, is held on the session
     * row instead, and the surface is moved to that step. A grant that says the factor was just
     * shown passes the gate, and writes the browser's trust if the person asked for it.
     *
     * Ahead of both, a blocked account is refused outright ({@see refuseBlockedSignIn()}, HIL-289),
     * and ahead of the block an account whose erasure has begun ({@see refuseErasingSignIn()},
     * HIL-1939) - a grant that says the factor was just shown included: the code may have been
     * typed after the erasure began.
     *
     * @param AuthSessionGrantSignalData $frame Session, user, and the answer to give
     * @throws HilosException On database, runtime, or session failure
     * @throws RandomException When the platform CSPRNG cannot mint a rotated session token
     * @throws InvalidArgumentException When the reply frame cannot be named
     */
    private function grantSessionToUser(AuthSessionGrantSignalData $frame): void
    {
        if ($frame->tripKeyHash !== null) {
            $this->grantOAuthTrip($frame, $frame->tripKeyHash);

            return;
        }

        $session = Hilos::$db->sessions->findByToken($frame->sessionToken);
        if ($this->refuseMergingSignIn(
            $session,
            $frame->userId,
            $frame->acceptKey,
            $frame->requestId,
            $frame->action,
        )) {
            return;
        }
        if ($session !== null && $this->refuseErasingSignIn(
            $session,
            $frame->userId,
            $frame->acceptKey,
            $frame->requestId,
            $frame->action,
        )) {
            return;
        }
        if ($session !== null && $this->refuseBlockedSignIn(
            $session,
            $frame->userId,
            $frame->acceptKey,
            $frame->requestId,
            $frame->action,
            $frame->provenBy,
        )) {
            return;
        }
        if (!$frame->secondFactorProven && $session !== null && $this->holdForSecondFactor(
            $session,
            $frame->userId,
            $frame->acceptKey,
            $frame->ack,
            $frame->requestId,
            $frame->action,
        )) {
            return;
        }

        try {
            $this->authenticateSession(
                $frame->sessionToken,
                $frame->userId,
                $frame->acceptKey,
                ack: $frame->ack,
                requestId: $frame->requestId,
                action: $frame->action,
                outcome: $frame->outcome,
            );
        } catch (AccountMergedSignInException) {
            $this->publishMergingSignInRefusal($session, $frame->acceptKey, $frame->requestId, $frame->action);

            return;
        }
        if ($frame->secondFactorProven && $frame->trustDevice && $session?->id !== null) {
            $this->trustBrowser($session->id, $frame->userId);
        }
    }

    /**
     * Puts a provider sign-in a tab is now waiting on on record (HIL-1044).
     *
     * @param OAuthTripOpenedSignalData $frame The trip, the session and connection it started from
     * @throws HilosException On runtime failure
     */
    private function openOAuthTrip(OAuthTripOpenedSignalData $frame): void
    {
        Hilos::$rt->hilosOAuthTrips->actions->open(
            $frame->tripKeyHash,
            $frame->sessionTokenHash,
            $frame->acceptKey,
            $frame->mode,
            $frame->provider,
        );
    }

    /**
     * Records how a provider sign-in ended without a sign-in, and tells the tab if it can hear
     * (HIL-1044).
     *
     * The first ending wins: one that arrives for a trip that already has one is a sentence in
     * the log and nothing else, because the tab has been told - or will be told on presenting
     * its key - the ending that came first.
     *
     * A trip with no record at all is still answered, on the connection the frame names: the
     * record was reclaimed or never arrived, and an order this library did not expect must not
     * become a spinner nobody ends.
     *
     * @param OAuthTripEndedSignalData $frame The trip and how it ended
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When the result signal cannot be named or queued
     */
    private function endOAuthTrip(OAuthTripEndedSignalData $frame): void
    {
        $trip = Hilos::$rt->hilosOAuthTrips[$frame->tripKeyHash];
        if ($trip === null) {
            $this->logAgentWarning(
                "OAuth trip ended with no record ({$frame->reason}); answering {$frame->acceptKey} directly",
            );
            $this->sendToUser(
                HilosSignalConstants::HILOS_OAUTH_RESULT,
                $frame->acceptKey,
                new OAuthResultSignalData(
                    $frame->acceptKey,
                    $frame->provider,
                    $frame->reason,
                    $frame->email,
                    $frame->linkToken,
                    $frame->accountToken,
                    AuthMessages::forOAuthReason($frame->reason),
                ),
            );

            return;
        }

        if (!$trip->actions->end($frame->reason, $frame->email, $frame->linkToken, $frame->accountToken)) {
            $this->logAgentInfo("OAuth trip already ended ({$trip->ending}); late ending {$frame->reason} dropped");

            return;
        }

        $this->deliverOAuthTripResult($trip, $frame->reason);
    }

    /**
     * Tells the tab how its trip ended, when the connection it is owed to is alive.
     *
     * A dead one is not an error: the ending stays on the record, and the tab asks for it with
     * its key once it is back on a new connection ({@see self::resumeOAuthTrip()}).
     *
     * @param HilosOAuthTrip $trip Trip that ended
     * @param string $reason How it ended, the reason the trip records
     * @throws InvalidArgumentException When the result signal cannot be named or queued
     * @throws HilosException On runtime failure
     */
    private function deliverOAuthTripResult(HilosOAuthTrip $trip, string $reason): void
    {
        $acceptKey = $trip->acceptKey;
        if (!$this->isConnectionLive($acceptKey)) {
            return;
        }

        $this->sendToUser(
            HilosSignalConstants::HILOS_OAUTH_RESULT,
            $acceptKey,
            new OAuthResultSignalData(
                $acceptKey,
                $trip->provider,
                $reason,
                $trip->email,
                $trip->linkToken,
                $trip->accountToken,
                AuthMessages::forOAuthReason($reason),
            ),
        );
    }

    /**
     * Signs a session in on the word of a provider sign-in - when the tab that started it can be
     * handed the rotation (HIL-1044).
     *
     * The sign-in rotates the session token and hands the ticket for the new cookie to the
     * initiating connection alone (HIL-582). Applied while that connection is dead, the ticket
     * would reach nobody and the browser, coming back with its old cookie, would land in a fresh
     * anonymous session while the signed-in one belonged to no browser at all. So a grant whose
     * tab is not on the wire right now is HELD: nothing is bound and nothing rotated, and the tab
     * presenting its key applies it then.
     *
     * The initiator is the connection the trip is owed to, which is not necessarily the one the
     * callback came from - the tab may have reconnected and presented its key already.
     *
     * @param AuthSessionGrantSignalData $frame Session, user, and the connection the callback came from
     * @param string $tripKeyHash Hash of the key of the trip the grant ends
     * @throws HilosException On runtime failure
     * @throws RandomException When the platform CSPRNG cannot mint a rotated session token
     * @throws InvalidArgumentException When a result frame cannot be named or queued
     */
    private function grantOAuthTrip(AuthSessionGrantSignalData $frame, string $tripKeyHash): void
    {
        $trip = Hilos::$rt->hilosOAuthTrips[$tripKeyHash];
        if ($trip === null) {
            $session = Hilos::$db->sessions->findByToken($frame->sessionToken);
            if ($this->refuseMergingSignIn(
                $session,
                $frame->userId,
                $frame->acceptKey,
                $frame->requestId,
                $frame->action,
            )) {
                return;
            }
            if ($session !== null && $this->refuseErasingSignIn(
                $session,
                $frame->userId,
                $frame->acceptKey,
                $frame->requestId,
                $frame->action,
            )) {
                return;
            }
            if ($session !== null && $this->refuseBlockedSignIn(
                $session,
                $frame->userId,
                $frame->acceptKey,
                $frame->requestId,
                $frame->action,
            )) {
                return;
            }
            if ($session !== null && $this->holdForSecondFactor(
                $session,
                $frame->userId,
                $frame->acceptKey,
                $frame->ack,
                $frame->requestId,
                $frame->action,
            )) {
                return;
            }

            $this->logAgentWarning("OAuth sign-in granted with no trip on record; signing {$frame->acceptKey} in directly");
            try {
                $this->authenticateSession(
                    $frame->sessionToken,
                    $frame->userId,
                    $frame->acceptKey,
                    ack: $frame->ack,
                    requestId: $frame->requestId,
                    action: $frame->action,
                    outcome: $frame->outcome,
                );
            } catch (AccountMergedSignInException) {
                $this->publishMergingSignInRefusal($session, $frame->acceptKey, $frame->requestId, $frame->action);
            }

            return;
        }
        if ($trip->ending !== null) {
            $this->logAgentInfo("OAuth trip already ended ({$trip->ending}); late sign-in of user {$frame->userId} dropped");

            return;
        }

        $session = Hilos::$db->sessions->findByToken($frame->sessionToken);
        if ($this->refuseMergingSignIn($session, $frame->userId, null, null, null)) {
            $trip->actions->end(OAuthResultSignalData::REASON_ACCOUNT_MERGING);
            $this->deliverOAuthTripResult($trip, OAuthResultSignalData::REASON_ACCOUNT_MERGING);

            return;
        }

        $initiator = $trip->acceptKey;
        if (!$this->isConnectionLive($initiator)) {
            $trip->actions->end(StateHilosOAuthTrip::ENDING_GRANTED, userId: $frame->userId);
            $this->logAgentInfo("OAuth sign-in of user {$frame->userId} held until its tab presents the key");

            return;
        }

        // A grant whose tab is on the wire meets the second-factor gate here (HIL-494); one held
        // for an absent tab meets it when the tab presents its key ({@see applyHeldOAuthGrant()}).
        // Held, the trip ends in the second-factor step instead of a sign-in: nothing is bound,
        // and the tab learns where to go from the ending and from the frame the hold sent.
        $session = Hilos::$db->sessions->findByToken($frame->sessionToken);
        if ($session !== null && $this->refuseErasingSignIn($session, $frame->userId, null, null, null)) {
            // The trip ends in its own reason, as for a block (HIL-1939); no card reaches the tab.
            $trip->actions->end(OAuthResultSignalData::REASON_ACCOUNT_ERASING);
            $this->deliverOAuthTripResult($trip, OAuthResultSignalData::REASON_ACCOUNT_ERASING);

            return;
        }
        if ($session !== null && $this->refuseBlockedSignIn($session, $frame->userId, null, null, null)) {
            // Refused like the second factor holds it (HIL-289): the trip ends in its own reason, and
            // the card reaches the tab on the frame the refusal sent.
            $trip->actions->end(OAuthResultSignalData::REASON_ACCOUNT_BLOCKED);
            $this->deliverOAuthTripResult($trip, OAuthResultSignalData::REASON_ACCOUNT_BLOCKED);

            return;
        }
        if ($session !== null && $this->holdForSecondFactor($session, $frame->userId, null, $frame->ack, null, null)) {
            $trip->actions->end(OAuthResultSignalData::REASON_SECOND_FACTOR);
            $this->deliverOAuthTripResult($trip, OAuthResultSignalData::REASON_SECOND_FACTOR);

            return;
        }

        try {
            $sessionId = Hilos::$db->sessions->findByToken($frame->sessionToken)?->id;
            $liveToken = $sessionId === null ? null : $this->authenticateSession(
                $frame->sessionToken,
                $frame->userId,
                $initiator,
                ack: $frame->ack,
                requestId: $frame->requestId,
                action: $frame->action,
                outcome: $frame->outcome,
            );
        } catch (AccountMergedSignInException) {
            $this->publishMergingSignInRefusal($session, null, null, null);
            $trip->actions->end(OAuthResultSignalData::REASON_ACCOUNT_MERGING);
            $this->deliverOAuthTripResult($trip, OAuthResultSignalData::REASON_ACCOUNT_MERGING);

            return;
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $e) {
            $this->logAgentError("OAuth sign-in of user {$frame->userId} failed: " . $e->getMessage());
            $liveToken = null;
            $sessionId = null;
        }

        if ($liveToken === null || $sessionId === null) {
            $trip->actions->end(OAuthResultSignalData::REASON_LOGIN_FAILED);
            $this->deliverOAuthTripResult($trip, OAuthResultSignalData::REASON_LOGIN_FAILED);

            return;
        }

        $trip->actions->markSignedIn($sessionId);
    }

    /**
     * Makes the connection that presented a trip's key the one the trip is owed to, and hands it
     * whatever already arrived (HIL-1044).
     *
     * The key alone opens nothing: the connection presenting it has to carry the cookie the
     * trip was started under, so a key that leaked without the session is worth nothing, and a
     * browser with the same cookie that never saw the key - another tab of it - has nothing to
     * present.
     *
     * What is handed over depends on how far the trip got:
     * - still going: nothing yet, the ending will come to this connection;
     * - ended without a sign-in: the result, as it would have been delivered;
     * - a sign-in held because nobody was listening: applied now, with this connection as the
     *   initiator of the rotation;
     * - a sign-in applied but whose answer was lost with the old connection: a fresh ticket for
     *   the token the session row answers to now, handed to this connection.
     *
     * @param string $sessionToken Session cookie token of the connection presenting the key
     * @param string $acceptKey Accept key of that connection
     * @param string $tripKey Key the tab minted, in the clear
     * @return OAuthResumeReplyDTO Whether a trip is kept under that key for this session
     * @throws HilosException On database or runtime failure
     * @throws RandomException When the platform CSPRNG cannot mint a rotated session token or ticket
     * @throws InvalidArgumentException When a result or state frame cannot be named or queued
     */
    private function resumeOAuthTrip(string $sessionToken, string $acceptKey, string $tripKey): OAuthResumeReplyDTO
    {
        $trip = Hilos::$rt->hilosOAuthTrips[StateHilosOAuthTrip::hashKey($tripKey)];
        if ($trip === null || $trip->sessionTokenHash !== StateProtectedModeRuntime::hashSessionToken($sessionToken)) {
            return new OAuthResumeReplyDTO(false, AuthMessages::OAUTH_LOGIN_FAILED);
        }

        $trip->actions->readdress($acceptKey);

        $ending = $trip->ending;
        if ($ending === StateHilosOAuthTrip::ENDING_GRANTED) {
            $this->applyHeldOAuthGrant($trip, $trip->userId, $sessionToken, $acceptKey);
        } elseif ($ending === StateHilosOAuthTrip::ENDING_SIGNED_IN) {
            $this->reissueOAuthSignIn($trip, $trip->sessionId, $acceptKey);
        } elseif ($ending !== null) {
            $this->deliverOAuthTripResult($trip, $ending);
        }

        return new OAuthResumeReplyDTO(true, null);
    }

    /**
     * Applies a sign-in that was held while its tab was away, now that the tab is back (HIL-1044).
     *
     * The session is the one the presenting connection carries - the same one the trip was
     * started under, since the cookie was checked on the way in, and still unrotated, since
     * nothing was applied.
     *
     * A failure here cannot rewrite the ending - the grant stays held - so the tab is told
     * directly that the sign-in did not go through; presenting the key again tries once more.
     *
     * @param HilosOAuthTrip $trip Trip holding the grant
     * @param ?int $userId User the held grant signs in, or null when the record lost it
     * @param string $sessionToken Session cookie token of the presenting connection
     * @param string $acceptKey Accept key of the presenting connection, the initiator of the rotation
     * @throws InvalidArgumentException When the result signal cannot be named or queued
     * @throws HilosException On runtime failure
     */
    private function applyHeldOAuthGrant(HilosOAuthTrip $trip, ?int $userId, string $sessionToken, string $acceptKey): void
    {
        if ($userId === null) {
            $this->sendOAuthLoginFailed($trip, $acceptKey);

            return;
        }

        // Asked again at the moment the grant is applied (HIL-494): the person may have enrolled a
        // second factor, or had it required, while the grant was waiting for its tab.
        $session = Hilos::$db->sessions->findByToken($sessionToken);
        if ($this->refuseMergingSignIn($session, $userId, null, null, null)) {
            $trip->actions->end(OAuthResultSignalData::REASON_ACCOUNT_MERGING);
            $this->deliverOAuthTripResult($trip, OAuthResultSignalData::REASON_ACCOUNT_MERGING);

            return;
        }
        if ($session !== null && $this->refuseErasingSignIn($session, $userId, null, null, null)) {
            $trip->actions->end(OAuthResultSignalData::REASON_ACCOUNT_ERASING);
            $this->deliverOAuthTripResult($trip, OAuthResultSignalData::REASON_ACCOUNT_ERASING);

            return;
        }
        if ($session !== null && $this->refuseBlockedSignIn($session, $userId, null, null, null)) {
            $trip->actions->end(OAuthResultSignalData::REASON_ACCOUNT_BLOCKED);
            $this->deliverOAuthTripResult($trip, OAuthResultSignalData::REASON_ACCOUNT_BLOCKED);

            return;
        }
        if ($session !== null && $this->holdForSecondFactor($session, $userId, null, null, null, null)) {
            $trip->actions->end(OAuthResultSignalData::REASON_SECOND_FACTOR);
            $this->deliverOAuthTripResult($trip, OAuthResultSignalData::REASON_SECOND_FACTOR);

            return;
        }

        try {
            $sessionId = Hilos::$db->sessions->findByToken($sessionToken)?->id;
            $liveToken = $sessionId === null ? null : $this->authenticateSession($sessionToken, $userId, $acceptKey);
        } catch (AccountMergedSignInException) {
            $this->publishMergingSignInRefusal($session, null, null, null);
            $this->deliverOAuthTripResult($trip, OAuthResultSignalData::REASON_ACCOUNT_MERGING);

            return;
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $e) {
            $this->logAgentError("Held OAuth sign-in of user {$userId} failed: " . $e->getMessage());
            $liveToken = null;
            $sessionId = null;
        }

        if ($liveToken === null || $sessionId === null) {
            $this->sendOAuthLoginFailed($trip, $acceptKey);

            return;
        }

        $trip->actions->markSignedIn($sessionId);
    }

    /**
     * Hands a fresh rotation ticket for an applied sign-in whose answer was lost (HIL-1044).
     *
     * The session row was rotated onto a new token and the ticket for it went to a connection
     * that died before it could trade it; the browser came back with its old cookie and holds a
     * connection on nothing. The row is found by its id - a rotation keeps it - and a new ticket
     * for the token it answers to now is registered and handed to this connection in the same
     * frame shape a sign-in ends in ({@see self::authenticateSession()}). Nothing is rotated a
     * second time: the token was already fresh, and nobody but this tab was ever handed it.
     *
     * A row that has gone, or lost its person since, has no sign-in left to hand over.
     *
     * @param HilosOAuthTrip $trip Trip whose sign-in was applied
     * @param ?int $sessionId Session row the sign-in was applied to, or null when the record lost it
     * @param string $acceptKey Accept key of the presenting connection
     * @throws HilosException On database or runtime failure
     * @throws RandomException When the platform CSPRNG cannot mint the ticket
     * @throws InvalidArgumentException When a result or state frame cannot be named or queued
     */
    private function reissueOAuthSignIn(HilosOAuthTrip $trip, ?int $sessionId, string $acceptKey): void
    {
        if ($sessionId === null || !isset(Hilos::$db->sessions[$sessionId]) || Hilos::$db->sessions[$sessionId]->userId === null) {
            $this->sendOAuthLoginFailed($trip, $acceptKey);

            return;
        }

        $session = Hilos::$db->sessions[$sessionId];
        $userId = $session->userId;
        $this->publishSessionState(new SessionStateSignalData(
            sessionToken: $session->token,
            sessionId: $session->id,
            userId: $userId,
            acceptKeys: [$acceptKey],
            pendingAck: $this->sessionPendingAck($session),
            pendingAuthStep: $this->pendingAuthStepFor($session),
            rotationTicket: $this->announceRotation($session->token, []),
        ));
    }

    /**
     * Tells one connection its provider sign-in did not go through, without touching the record.
     *
     * @param HilosOAuthTrip $trip Trip the failure is about
     * @param string $acceptKey Accept key of the connection to tell
     * @throws InvalidArgumentException When the result signal cannot be named or queued
     */
    private function sendOAuthLoginFailed(HilosOAuthTrip $trip, string $acceptKey): void
    {
        $this->sendToUser(
            HilosSignalConstants::HILOS_OAUTH_RESULT,
            $acceptKey,
            new OAuthResultSignalData(
                $acceptKey,
                $trip->provider,
                OAuthResultSignalData::REASON_LOGIN_FAILED,
                message: AuthMessages::OAUTH_LOGIN_FAILED,
            ),
        );
    }

    /**
     * Ends with a refusal every sign-in still going through agents that are gone (HIL-1044).
     *
     * A provider sign-in goes through the OAuth agent, and a login also through the users library
     * that turns the answer into an account; a link settles in the OAuth agent alone. A code send
     * not yet over is carried by the code agent - unless it is a letter carried by a mail shard,
     * or a profile code (HIL-1186), which goes through the delivery channels - a mail or an SMS
     * shard - whatever its channel. This library cannot tell whether that shard is alive, so it
     * says nothing about either; if the shard died, the raw send died with it and the wait ends
     * at code expiry or resend (HIL-1135).
     *
     * Null stands for "all of them": the start of this library, which cannot tell what went with
     * its predecessor and knows only that nothing it left open will be answered, and its stop,
     * after which nothing it holds open will be.
     *
     * @param ?list<string> $goneTypes Types of the agents that are gone, or null when every sign-in is to end
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When a result or progress frame cannot be named or queued
     */
    private function endOpenSignIns(?array $goneTypes): void
    {
        $oauthGone = $goneTypes === null || in_array(HilosAgentType::HILOS_OAUTH, $goneTypes, true);
        $usersGone = $goneTypes === null || in_array(HilosAgentType::HILOS_USERS_LIBRARY, $goneTypes, true);
        $codesGone = $goneTypes === null || in_array(HilosAgentType::HILOS_AUTH_CODE, $goneTypes, true);

        if ($oauthGone || $usersGone) {
            $this->endOpenOAuthTrips($oauthGone, $usersGone);
        }
        if ($codesGone) {
            $this->failOpenCodeSends();
        }
    }

    /**
     * Ends every provider sign-in with no ending whose exchange went through a gone agent.
     *
     * The trips are read out before any is ended: ending one writes the row, and a walk that wrote
     * the collection it was walking would be judged by what it had just written.
     *
     * @param bool $oauthGone Whether the OAuth agent is among the gone
     * @param bool $usersGone Whether the users library is among the gone
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When a result frame cannot be named or queued
     */
    private function endOpenOAuthTrips(bool $oauthGone, bool $usersGone): void
    {
        $ending = [];
        foreach (Hilos::$rt->hilosOAuthTrips as $trip) {
            if ($trip->ending !== null) {
                continue;
            }
            $isLink = $trip->mode === OAuthPendingLogin::MODE_LINK;
            if ($oauthGone || (!$isLink && $usersGone)) {
                $ending[] = $trip;
            }
        }

        foreach ($ending as $trip) {
            $reason = $trip->mode === OAuthPendingLogin::MODE_LINK
                ? OAuthResultSignalData::REASON_LINK_FAILED
                : OAuthResultSignalData::REASON_LOGIN_FAILED;
            if ($trip->actions->end($reason)) {
                $this->deliverOAuthTripResult($trip, $reason);
            }
        }
    }

    /**
     * Ends every code send not yet over whose carrier is gone, and tells its tabs so.
     *
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When a progress frame cannot be named or queued
     */
    private function failOpenCodeSends(): void
    {
        $attempts = Hilos::$rt->hilosCodeSendAttempts;
        $tickets = [];
        foreach ($attempts as $attempt) {
            $open = $attempt->state === StateHilosCodeSendAttempt::STATE_QUEUED
                || $attempt->state === StateHilosCodeSendAttempt::STATE_SENDING;
            if ($open && $attempt->channel !== StateHilosCodeSendAttempt::CHANNEL_EMAIL && $attempt->purpose === null) {
                $tickets[] = $attempt->ticket;
            }
        }

        foreach ($tickets as $ticket) {
            $sessionTokenHash = $attempts->actions->advance(
                $ticket,
                StateHilosCodeSendAttempt::STATE_FAILED,
                null,
                StateHilosCodeSendAttempt::REASON_SEND_FAILED,
            );
            if ($sessionTokenHash !== null) {
                $this->publishCodeSendProgress($sessionTokenHash);
            }
        }
    }

    /**
     * @param list<string> $agentIds Ids of agents
     * @return list<string> Their types, one per id
     */
    private function agentTypesOf(array $agentIds): array
    {
        return array_map(static fn(string $agentId): string => AgentId::fromId($agentId)->type, $agentIds);
    }

    /**
     * Whether a connection is on the wire right now, as the connection rows say.
     *
     * A project whose connections do not reach the session stage has nothing to compare
     * against, and is answered "alive" - which is what every delivery did before anybody asked,
     * the same nothing-to-do {@see self::sweepRecoveryWaiters()} settles on.
     *
     * @param string $acceptKey Accept key to look for
     * @return bool True unless the connection rows say the connection is gone
     */
    private function isConnectionLive(string $acceptKey): bool
    {
        $connections = Hilos::$rt?->sessionConnectionsSource();
        if ($connections === null) {
            return true;
        }

        return $connections->get($acceptKey) !== null;
    }

    /**
     * Ends a registration for the browser that won it and for the ones that were racing it.
     *
     * The order is the mechanism (HIL-415, HIL-422): mark the winner's sockets, raise its
     * session, drop the wait of the socket that submitted the proof - its caller is
     * answered by the reply below rather than by a converge - and only then settle every
     * other surface standing on the identifier.
     *
     * @param AuthRegistrationLandedSignalData $frame Identifier, account, winner, and losers
     * @throws HilosException On runtime, database, or session failure
     * @throws RandomException When the platform CSPRNG cannot mint a rotated session token
     * @throws InvalidArgumentException When a converge or reply frame cannot be named
     */
    private function settleLandedRegistration(AuthRegistrationLandedSignalData $frame): void
    {
        // The mark rides the sign-in rather than going ahead of it: the surface closes on
        // the session coming up, so the two have to reach the browser together (HIL-422).
        $bindingRefused = false;
        try {
            $this->authenticateSession(
                $frame->winnerSessionToken,
                $frame->userId,
                $frame->initiatorAcceptKey,
                ack: SessionAck::REGISTERED,
                requestId: $frame->requestId,
                action: $frame->action,
                outcome: $frame->outcome,
            );
        } catch (AccountMergedSignInException) {
            $bindingRefused = true;
            $session = Hilos::$db->sessions->findByToken($frame->winnerSessionToken);
            if ($session?->pendingRegistrationIdentifier === $frame->identifier) {
                $session->actions->releasePendingRegistration();
            }
            $this->publishMergingSignInRefusal($session, $frame->initiatorAcceptKey, $frame->requestId, $frame->action);
        }

        Hilos::$rt->hilosRegistrationWaiters->actions->release($frame->initiatorAcceptKey);
        $this->convergeRegistration(
            $frame->identifier,
            $frame->initiatorAcceptKey,
            $frame->winnerSessionToken,
            $frame->losingSessionTokens,
            $bindingRefused,
        );
    }

    /**
     * Opens the password step for a browser whose registration address was just proved.
     *
     * The registration twin of {@see openRecoveryPasswordStep()} (HIL-825), and the order
     * is the mechanism there too. The initiator's row is made to say THIS address first: a
     * browser that reconnected between asking for the code and proving it lost the row it
     * was parked on, and one whose wait-moved frame never arrived has a row naming the
     * address it walked away from - and the account-made converge
     * ({@see self::parkedAcceptKeys()}) and the expiry rollback
     * ({@see self::rollBackRegistrationWaiters()}) read the rows by that very address.
     * Then the neighbouring tabs are moved onto the password step - the session's tabs,
     * not only its rows (HIL-1065). The answer to the tab that submitted goes LAST,
     * because it is what opens that step, and a converge arriving after it would move the
     * siblings past a screen this one has not reached.
     *
     * There is no `acceptCodeForSession()` here and there will not be one: the proof of a
     * registration is DURABLE, written on the hold in the database, so a socket carries
     * nothing about it and a reconnect inherits it from the row rather than from a mark.
     * Recovery keeps its runtime grant because what it grants is a right over an EXISTING
     * account, which no hold of ours stands for.
     *
     * @param AuthRegistrationProvenSignalData $frame Address, session, and the answer to give
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When a converge or reply frame cannot be named
     */
    private function openRegistrationPasswordStep(AuthRegistrationProvenSignalData $frame): void
    {
        Hilos::$rt->hilosRegistrationWaiters->actions->repoint(
            $frame->initiatorAcceptKey,
            $frame->identifier,
            $frame->sessionToken,
        );
        $this->grantRegistrationToSession($frame->identifier, $frame->sessionToken, $frame->initiatorAcceptKey);
        $this->answerLibraryAction(
            $frame->initiatorAcceptKey,
            $frame->sessionToken,
            $frame->action,
            $frame->requestId,
            $frame->outcome,
        );
    }

    /**
     * Opens the password step for a browser whose recovery code was just accepted.
     *
     * Five steps, and the order is the mechanism (HIL-416, HIL-685, HIL-2562). The tabs of
     * the session standing on another address are sent to the address field first
     * ({@see self::leaveRecoveryAddress()}): a code proven for an address the session has
     * since left takes the recovery back to it, the last action of the session deciding, as
     * the grant below already decides by the last proven code. That is read before the
     * initiator's row moves, so a session whose only row is the initiator's still knows
     * which address it left. The initiator's row
     * is made to say THIS address next - a browser that reconnected between asking for
     * the code and proving it lost the row its grant is written on, and one whose
     * wait-moved frame never arrived has a row naming the address it walked away from.
     * Re-pointing rather than parking is what makes this handler answer for itself: the
     * frame that carries a moved wait is best-effort, and the grant below is written by
     * matching that very address, so a stale row would silently un-grant the person who
     * just proved a code. Then the grant itself is written - on every row of this session
     * standing on this address, and taken off every row of it standing on another, since a
     * session is on one recovery at a time. Then the neighbouring tabs are moved onto the
     * password step. The answer to the tab that submitted goes LAST, because it is what
     * opens that step, and a grant that arrived after it would be a password screen with
     * nothing behind it.
     *
     * The grant moved here from the library with the write it needs (HIL-685): it edits
     * rows, the library may only add and remove them, and the holder was already touching
     * these very rows one line below.
     *
     * @param AuthRecoveryGrantedSignalData $frame Address, session, and the answer to give
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When a converge or reply frame cannot be named
     */
    private function openRecoveryPasswordStep(AuthRecoveryGrantedSignalData $frame): void
    {
        $this->leaveRecoveryAddress($frame->sessionToken, $frame->identifier, $frame->initiatorAcceptKey);
        Hilos::$rt->hilosRecoveryWaiters->actions->repoint(
            $frame->initiatorAcceptKey,
            $frame->identifier,
            $frame->sessionToken,
        );
        Hilos::$rt->hilosRecoveryWaiters->actions->acceptCodeForSession($frame->sessionToken, $frame->identifier);
        $this->grantRecoveryToSession($frame->identifier, $frame->sessionToken, $frame->initiatorAcceptKey);
        $this->answerLibraryAction(
            $frame->initiatorAcceptKey,
            $frame->sessionToken,
            $frame->action,
            $frame->requestId,
            $frame->outcome,
        );
    }

    /**
     * Returns an account to the browser that reset its password, and takes it from everyone else.
     *
     * A reset happens when access has leaked, so it ends with one live session and not with
     * one more: the saving browser is signed in, the surfaces waiting on the address are
     * settled, and every OTHER session of the account is dropped to anonymous. The session
     * that stays is named by the token it holds NOW - the sign-in above rotated it, and the
     * frame carries the one the browser presented before that (HIL-582). The rotated name
     * comes back from the sign-in itself rather than being read off the connection row: the
     * row is re-pointed by the project on the frame that has only just left here, so asking
     * it would answer with the token the session no longer has (HIL-710).
     *
     * @param AuthPasswordChangedSignalData $frame Account, session, address, and the answer to give
     * @throws HilosException On database, runtime, or session failure
     * @throws RandomException When the platform CSPRNG cannot mint a rotated session token
     * @throws InvalidArgumentException When a converge or reply frame cannot be named
     */
    private function settleChangedPassword(AuthPasswordChangedSignalData $frame): void
    {
        // A blocked account keeps the password it was just given - the users library wrote it before
        // this frame, and the person did prove the mailbox - but not the session (HIL-289): the
        // browser gets the card where the "password changed" panel would have been, and every other
        // session still goes, as a reset promises. An account whose erasure has begun is refused the
        // same way, without the card (HIL-1939), and so is an account a merge holds.
        $session = Hilos::$db->sessions->findByToken($frame->sessionToken);
        if ($this->refuseMergingSignIn(
            $session,
            $frame->userId,
            $frame->acceptKey,
            $frame->requestId,
            $frame->action,
        )) {
            $this->settleRefusedRecovery($frame);

            return;
        }
        if ($session !== null && $this->refuseErasingSignIn(
            $session,
            $frame->userId,
            $frame->acceptKey,
            $frame->requestId,
            $frame->action,
        )) {
            $this->settleRefusedRecovery($frame);

            return;
        }
        if ($session !== null && $this->refuseBlockedSignIn(
            $session,
            $frame->userId,
            $frame->acceptKey,
            $frame->requestId,
            $frame->action,
        )) {
            $this->settleRefusedRecovery($frame);

            return;
        }

        // A mailbox is exactly what a second factor stands against, so recovering the password
        // by mail does not sign in past it (HIL-494): the password is saved and every other
        // session still goes, but this browser waits on the code step, holding the sentence
        // about the new password for the moment it is let through.
        $verdict = $session === null ? SecondFactorGate::PASS : $this->secondFactorVerdict($session, $frame->userId);
        if ($session !== null && $verdict !== SecondFactorGate::PASS) {
            $this->convergeRecovery($frame->identifier, $frame->sessionToken, $frame->acceptKey, sameSessionHeld: true);
            $this->holdSecondFactorWait(
                $session,
                $frame->userId,
                $verdict,
                $frame->acceptKey,
                SessionAck::PASSWORD_CHANGED,
                $frame->requestId,
                $frame->action,
            );
            $this->deauthenticateOtherSessions($frame->userId, $frame->sessionToken, SessionAccessLossReason::PASSWORD_RECOVERED);

            return;
        }

        // The mark rides the sign-in rather than going ahead of it: the surface closes on
        // the session coming up, so the two have to reach the browser together (HIL-422).
        try {
            $liveToken = $this->authenticateSession(
                $frame->sessionToken,
                $frame->userId,
                $frame->acceptKey,
                ack: SessionAck::PASSWORD_CHANGED,
                requestId: $frame->requestId,
                action: $frame->action,
                outcome: $frame->outcome,
            );
        } catch (AccountMergedSignInException) {
            $this->publishMergingSignInRefusal($session, $frame->acceptKey, $frame->requestId, $frame->action);
            $this->settleRefusedRecovery($frame);

            return;
        }
        $this->convergeRecovery($frame->identifier, $frame->sessionToken, $frame->acceptKey);
        $this->deauthenticateOtherSessions($frame->userId, $liveToken ?? $frame->sessionToken, SessionAccessLossReason::PASSWORD_RECOVERED);
    }

    /**
     * Ends a reset whose sign-in was refused as the reset promises all the same: the other
     * surfaces waiting on the address are let go, and every other session of the account is
     * dropped. The saving session's own tabs keep the refusal they were just shown.
     *
     * @param AuthPasswordChangedSignalData $frame Account, session and address of the reset
     * @throws HilosException On database or runtime failure
     * @throws InvalidArgumentException When a state frame cannot be named
     */
    private function settleRefusedRecovery(AuthPasswordChangedSignalData $frame): void
    {
        $this->convergeRecovery($frame->identifier, $frame->sessionToken, $frame->acceptKey, sameSessionHeld: true);
        $this->deauthenticateOtherSessions($frame->userId, $frame->sessionToken, SessionAccessLossReason::PASSWORD_RECOVERED);
    }

    /**
     * Forgets the registration one browser canceled, in every tab of it, then publishes the
     * cleared step once: on the action reply when one is waiting, and on its own when none is.
     *
     * @param AuthRegistrationCanceledSignalData $frame Session that canceled and the answer to give
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When a converge or reply frame cannot be named
     */
    private function dropCanceledRegistration(AuthRegistrationCanceledSignalData $frame): void
    {
        $this->cancelRegistration($frame->sessionToken, $frame->initiatorAcceptKey);
        if ($frame->action !== null && $frame->requestId !== null) {
            $this->answerLibraryAction(
                $frame->initiatorAcceptKey,
                $frame->sessionToken,
                $frame->action,
                $frame->requestId,
                $frame->outcome,
            );
        } else {
            $this->publishAuthStep($frame->sessionToken);
        }
    }

    /**
     * Parks one browser on the address it is registering, or re-points it there (HIL-685,
     * HIL-1044).
     *
     * The whole of parking, and this library's alone since HIL-1044: the waiter row - brought
     * into being when it is missing, made to say the new address when the browser submitted a
     * second one - and the wait on the session row that answers a reconnect with the code screen
     * it left. The users library used to add the row and write the column itself and only asked
     * for the edit; now it asks for all of it, and one writer of what a browser waits on is what
     * the move bought.
     *
     * Nothing is answered. The browser that asked was told its code went out by the
     * library itself, because that answer never stood on the wait: the row is what a
     * converge reaches the OTHER tabs of the session through. The tabs of the session still
     * standing on the address it left are sent back to the address field between the two
     * writes, while the session row still names that address (HIL-2560). Once both writes
     * stand, the step the session now waits on goes to every tab of it (HIL-2561).
     *
     * @param AuthRegistrationWaitMovedSignalData $frame Connection, address, and session it waits on now
     * @throws HilosException On runtime or database failure
     * @throws InvalidArgumentException When a state frame cannot be named
     */
    private function moveRegistrationWait(AuthRegistrationWaitMovedSignalData $frame): void
    {
        Hilos::$rt->hilosRegistrationWaiters->actions->repoint(
            $frame->acceptKey,
            $frame->identifier,
            $frame->sessionToken,
        );
        $this->leaveRegistrationAddress($frame->sessionToken, $frame->identifier, $frame->acceptKey);
        $this->writeRegistrationWait($frame->sessionToken, $frame->identifier);
        $this->publishAuthStep($frame->sessionToken);
    }

    /**
     * Parks one browser on the address it recovers, or re-points it there un-granted (HIL-685,
     * HIL-1044).
     *
     * The recovery twin of {@see moveRegistrationWait()} - the whole park, this library's alone -
     * and it takes one thing more away:
     * re-pointing clears the grant, because a proven code buys the password step of the
     * address it was proven for and of no other. A person who asks for a second code from
     * the same tab has left the first address, and the grant does not follow them.
     *
     * The move is the whole session's (HIL-2562): a session recovers one address, so before the
     * row is re-pointed the tabs left on the older address are released and sent to the address
     * field ({@see self::leaveRecoveryAddress()}) - read first, while the rows still say which
     * address that was. The step the session now recovers on goes to every tab of it last, once
     * the row stands (HIL-2561).
     *
     * @param AuthRecoveryWaitMovedSignalData $frame Connection, address, and session it recovers now
     * @throws HilosException On runtime failure
     * @throws InvalidArgumentException When a state frame cannot be named
     */
    private function moveRecoveryWait(AuthRecoveryWaitMovedSignalData $frame): void
    {
        $this->leaveRecoveryAddress($frame->sessionToken, $frame->identifier, $frame->acceptKey);
        Hilos::$rt->hilosRecoveryWaiters->actions->repoint(
            $frame->acceptKey,
            $frame->identifier,
            $frame->sessionToken,
        );
        $this->publishAuthStep($frame->sessionToken);
    }

    /**
     * Answers the sign-in or profile action a frame finished, when there is a caller waiting on it.
     *
     * The users library deferred its own reply so that the answer would leave from behind
     * the identity it announces (HIL-622), and since HIL-710 that identity is sent by the
     * project - so the answer travels there too, on a frame that states what the session is
     * and names the one socket that asked. Nothing is sent when the frame carries no
     * request id: the session grant is also the ending of an OAuth login, whose action was
     * acked as "accepted, working on it" the moment the browser was sent to the provider.
     * A profile window's step is answered the same way (HIL-1182), and its code request carries
     * its send reply in the outcome slot (HIL-1186) - the project relays the slot as it is.
     *
     * The frame restates an identity that has not changed, which is the price of having one
     * frame rather than two: the alternative is a second kind of frame whose only content
     * is an answer, and a project reading it would have to know which of the two it holds.
     *
     * @param string $acceptKey Accept key of the connection that submitted the action
     * @param string $sessionToken Session cookie token the answering socket belongs to
     * @param ?string $action Action name the frame finished, or null when it finished none
     * @param ?string $requestId Request id of the waiting caller, or null when nobody waits
     * @param ?array<string, mixed> $outcome Domain reply in its wire form - where a sign-in surface goes next, or a
     *     profile code request's send reply - or null for none
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws HilosException When the session or its unfinished registration cannot be read
     */
    private function answerLibraryAction(
        string $acceptKey,
        string $sessionToken,
        ?string $action,
        ?string $requestId,
        ?array $outcome,
    ): void {
        if ($action === null || $requestId === null) {
            return;
        }

        $session = Hilos::$db->sessions->findByToken($sessionToken);
        $this->publishSessionState(new SessionStateSignalData(
            sessionToken: $sessionToken,
            sessionId: $session?->id,
            userId: $session?->userId,
            acceptKeys: [$acceptKey],
            pendingAck: $session === null ? null : $this->sessionPendingAck($session),
            pendingAuthStep: $this->pendingAuthStepFor($session),
            requestId: $requestId,
            action: $action,
            outcome: $outcome,
        ));
    }

    /**
     * Reads the connections waiting on one identifier before any of them is released.
     *
     * The list is materialized first on purpose: releasing a waiter mutates the collection
     * a foreach over it would be walking, and the session token has to be read while the
     * row is still there.
     *
     * TWO sources, because the runtime list is a projection and not the truth (HIL-486):
     * a socket is parked when its session handshakes, so the socket that ASKED for the
     * code is not in it - it has not handshaken since. The session rows close that gap;
     * they name the sessions waiting on the address, and every live socket of such a
     * session is waiting whether or not it was ever parked. Sessions with no live socket
     * contribute nothing and cost nothing: their tabs are told at the handshake, by the
     * step the response carries.
     *
     * A wait is no longer proof of standing in the race, so the second source is narrowed
     * by the HOLD (HIL-833). A browser that lost an earlier race keeps its wait - that is
     * the copy of the news the handshake reads - and would otherwise be pulled into the
     * converge of the NEXT registration of the same address, and told a second time about
     * a race it was never in. What says somebody is still in one is a live hold of that
     * session's own, which is the record the race is settled on.
     *
     * @param string $identifier Normalized identifier being converged
     * @return array<string, string> Session token by waiting connection accept key
     * @throws HilosException On runtime or reservation failure
     */
    private function parkedAcceptKeys(string $identifier): array
    {
        $parked = [];
        foreach (Hilos::$rt->hilosRegistrationWaiters->forIdentifier($identifier) as $waiter) {
            $parked[$waiter->acceptKey] = $waiter->sessionToken;
        }

        $reservations = new RegistrationReservationService();
        foreach (Hilos::$db->sessions->findAwaitingRegistration($identifier) as $session) {
            if ($reservations->findActiveForSession($session->token) === null) {
                continue;
            }

            foreach ($this->sessionConnectionKeys($session->token) as $acceptKey) {
                $parked[$acceptKey] = $session->token;
            }
        }

        return $parked;
    }

    /**
     * Names the connections a session's registration step must reach (HIL-1065).
     *
     * TWO sources, in the shape of {@see self::recoveryConvergeAcceptKeys()} (HIL-915) and
     * {@see self::parkedAcceptKeys()} (HIL-486): the rows this session parked on the
     * address, and every live connection of it. The parked source stays first and is not
     * dropped - a row can outlive the connection registry's view of a socket for the
     * length of one tick - and the set makes the overlap free. The rows are filtered by
     * session because the collection is indexed by address, not by session.
     *
     * There is NO hold test here: the session asking is the one that just proved its own
     * hold. The narrowing by the hold in {@see self::parkedAcceptKeys()} (HIL-833) is about
     * OTHER sessions. A project that keeps no session-stage connection rows adds nothing
     * through the second source.
     *
     * @param string $identifier Normalized address the session is registering (lowercased email)
     * @param string $sessionToken Session token whose registration step moved
     * @return list<string> Accept keys of the connections this session's registration step must reach
     * @throws HilosException On runtime failure
     */
    private function registrationConvergeAcceptKeys(string $identifier, string $sessionToken): array
    {
        $keys = [];
        foreach (Hilos::$rt->hilosRegistrationWaiters->forIdentifier($identifier) as $waiter) {
            if ($waiter->sessionToken === $sessionToken) {
                $keys[$waiter->acceptKey] = true;
            }
        }

        foreach ($this->sessionConnectionKeys($sessionToken) as $acceptKey) {
            $keys[$acceptKey] = true;
        }

        return array_keys($keys);
    }

    /**
     * Names the connections a session's recovery step must reach (HIL-915).
     *
     * TWO sources, in the shape of {@see self::parkedAcceptKeys()}: the rows parked by the
     * session, and every live connection of it. The parked source stays first and is not
     * dropped - a row can outlive the connection registry's view of a socket for the
     * length of one tick - and the set makes the overlap free. A project that keeps no
     * session-stage connection rows adds nothing through the second source.
     *
     * @param string $sessionToken Session token whose recovery step moved
     * @return list<string> Accept keys of the connections this session's recovery step must reach
     * @throws HilosException On runtime failure
     */
    private function recoveryConvergeAcceptKeys(string $sessionToken): array
    {
        $keys = [];
        foreach (Hilos::$rt->hilosRecoveryWaiters->forSessionToken($sessionToken) as $waiter) {
            $keys[$waiter->acceptKey] = true;
        }

        foreach ($this->sessionConnectionKeys($sessionToken) as $acceptKey) {
            $keys[$acceptKey] = true;
        }

        return array_keys($keys);
    }

    /**
     * Reads the connections parked on one recovery before any of them is released.
     *
     * The list is materialized first on purpose: releasing a waiter mutates the collection
     * a foreach over it would be walking, and the session token has to be read while the
     * row is still there - it is what tells the saver's own tabs from another device's.
     *
     * @param string $identifier Normalized identifier being converged
     * @return array<string, string> Session token by waiting connection accept key
     * @throws HilosException On runtime failure
     */
    private function parkedRecoveryAcceptKeys(string $identifier): array
    {
        $parked = [];
        foreach (Hilos::$rt->hilosRecoveryWaiters->forIdentifier($identifier) as $waiter) {
            $parked[$waiter->acceptKey] = $waiter->sessionToken;
        }

        return $parked;
    }

    /**
     * Refuses a rights removal or a block that would leave no active administrator.
     *
     * The rights and blocks already sent to a person's agent and not yet answered count as taken
     * (HIL-1404): the check and the write are two hops now, and two removals crossing each other
     * would otherwise both see a second administrator. The mark is in this library's memory alone,
     * so a restart forgets it - which can only let through what the database already decides.
     *
     * @param int $userId Account losing active administration through a rights removal or a block
     * @param string $message Refusal sentence for the requested operation
     * @throws ValidationException When it is the last active administrator
     * @throws HilosException When the project's administrator list cannot be read
     */
    private function refuseLastAdministrator(int $userId, string $message): void
    {
        $all = array_values(array_diff(Hilos::adminAudienceClass()::all(), array_keys($this->adminRemovalsInFlight)));
        if (in_array($userId, $all, true) && count($all) === 1) {
            throw new ValidationException($message);
        }
    }

    /**
     * Judges the card's request for administrator rights and asks the person's agent to write it (HIL-1404).
     *
     * The confirmation step, the own rights and the last administrator are checked here, and a
     * refusal answers the card at once, without raising the agent. A removal is marked in flight
     * until the agent answers ({@see self::refuseLastAdministrator()}).
     *
     * @param AccountAdminSetSignalData $request Target rights and waiting administrator
     * @throws WiringRefusal When this worker cannot access a required source
     * @throws InvalidArgumentException When the ask or the answer frame cannot be named or queued
     * @throws InvalidFormatException When the owner write names a nonpositive person id
     */
    private function handleAdminSetRequest(AccountAdminSetSignalData $request): void
    {
        try {
            $by = AskingAdministrator::confirmed(
                $request->acceptKey,
                $request->admin ? StepUpOperationKey::GRANT_ADMIN : StepUpOperationKey::REVOKE_ADMIN,
            );
            if (!$request->admin) {
                if ($request->userId === $by) {
                    throw new ValidationException('You cannot remove your own admin rights');
                }
                $this->refuseLastAdministrator($request->userId, self::LAST_ADMINISTRATOR_REVOKE_MESSAGE);
            }
            AddressablePerson::require($request->userId);
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $e) {
            $refusal = ActionRefusal::fromThrowable($e);
            if ($refusal->isInternal()) {
                $this->logAgentError("Admin rights for #{$request->userId} failed: {$e->getMessage()}");
            }
            $this->sendToAgent($request->replySignal, HandoverAnswerSignalData::to($request, $refusal));

            return;
        }

        if (!$request->admin) {
            $this->adminRemovalsInFlight[$request->userId] = true;
        }
        $this->sendToAgent(HilosSignalConstants::HILOS_USER_ADMIN_WRITE, new UserAdminWriteSignalData(
            userId: $request->userId,
            admin: $request->admin,
            replySignal: HilosSignalConstants::HILOS_USER_ADMIN_WRITE_DONE,
            acceptKey: $request->acceptKey,
            requestId: $request->requestId,
            action: $request->action,
            successMessage: $request->successMessage,
            answerSignal: $request->replySignal,
        ));
    }

    /**
     * Tells the person's tabs their rights changed and answers the card, once the agent wrote them.
     *
     * @param UserAdminWriteDoneSignalData $done The agent's answer, carrying the ask back
     * @throws InvalidArgumentException When the answer frame cannot be named or queued
     */
    private function finishAdminWrite(UserAdminWriteDoneSignalData $done): void
    {
        $ask = $done->ask;
        unset($this->adminRemovalsInFlight[$ask->userId]);
        if ($done->error !== null) {
            $this->sendToAgent(
                $ask->answerSignal,
                self::handoverAnswer($ask, $ask->successMessage, $done->error, $done->errorType, $done->errorDetail),
            );

            return;
        }

        $announcement = $this->announceAdminGrant($ask->userId);
        if ($announcement->error !== null) {
            $message = $ask->admin
                ? "Admin rights granted, but not every tab was told: {$announcement->tabs} updated, the rest learn on reconnect"
                : "Admin rights removed, but not every tab was told: {$announcement->tabs} updated, the rest learn on reconnect";
        } elseif ($announcement->tabs > 0) {
            $message = $ask->admin
                ? "Admin rights granted. Open tabs updated: {$announcement->tabs}"
                : "Admin rights removed. Open tabs updated: {$announcement->tabs}";
        } else {
            $message = $ask->admin
                ? 'Admin rights granted. No open tabs: they apply at the next sign-in'
                : 'Admin rights removed. No open tabs: it applies at the next sign-in';
        }

        $this->sendToAgent($ask->answerSignal, self::handoverAnswer($ask, $message, null, null, null));
    }

    /**
     * Judges the card's request for a block and asks the person's agent to write it (HIL-1404).
     *
     * The confirmation step, the own account and the last active administrator are checked here,
     * and a refusal answers the card at once. Blocking an administrator is marked in flight until
     * the agent answers, so the last-administrator check counts them gone already ({@see self::refuseLastAdministrator()}).
     *
     * @param AccountBlockSetSignalData $request Target block and waiting administrator
     * @throws WiringRefusal When this worker cannot access a required source
     * @throws InvalidArgumentException When the ask or the answer frame cannot be named or queued
     * @throws InvalidFormatException When the owner write names a nonpositive person id
     */
    private function handleBlockSetRequest(AccountBlockSetSignalData $request): void
    {
        try {
            // Lifting a block gives back rather than takes away, so it is no operation to confirm (HIL-1275).
            $by = $request->block
                ? AskingAdministrator::confirmed($request->acceptKey, StepUpOperationKey::BLOCK_ACCOUNT)
                : AskingAdministrator::of($request->acceptKey);
            if ($request->userId === $by) {
                throw new ValidationException('You cannot block yourself');
            }
            if ($request->block) {
                $this->refuseLastAdministrator($request->userId, 'The last active administrator cannot be blocked');
            }
            $blocksAdministrator = $request->block && in_array($request->userId, Hilos::adminAudienceClass()::all(), true);
            AddressablePerson::require($request->userId);
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $e) {
            $refusal = ActionRefusal::fromThrowable($e);
            if ($refusal->isInternal()) {
                $this->logAgentError("Account block for #{$request->userId} failed: {$e->getMessage()}");
            }
            $this->sendToAgent($request->replySignal, HandoverAnswerSignalData::to($request, $refusal));

            return;
        }

        if ($blocksAdministrator) {
            $this->adminRemovalsInFlight[$request->userId] = true;
        }
        $this->sendToAgent(HilosSignalConstants::HILOS_USER_BLOCK_WRITE, new UserBlockWriteSignalData(
            userId: $request->userId,
            block: $request->block,
            by: $by,
            replySignal: HilosSignalConstants::HILOS_USER_BLOCK_WRITE_DONE,
            acceptKey: $request->acceptKey,
            requestId: $request->requestId,
            action: $request->action,
            successMessage: $request->successMessage,
            answerSignal: $request->replySignal,
        ));
    }

    /**
     * Ends or gives back the person's sessions and answers the card, once the agent wrote the block.
     *
     * The sessions are dealt with only now, because the pass reads the flag from the row
     * ({@see self::enforceAccountBlock()}) and before the write it would find nothing to do.
     *
     * @param UserBlockWriteDoneSignalData $done The agent's answer, carrying the ask back
     * @throws WiringRefusal When this worker cannot access a required source
     * @throws InvalidArgumentException When the answer frame cannot be named or queued
     */
    private function finishBlockWrite(UserBlockWriteDoneSignalData $done): void
    {
        $ask = $done->ask;
        unset($this->adminRemovalsInFlight[$ask->userId]);
        if ($done->error !== null) {
            $this->sendToAgent(
                $ask->answerSignal,
                self::handoverAnswer($ask, $ask->successMessage, $done->error, $done->errorType, $done->errorDetail),
            );

            return;
        }

        try {
            $ended = $this->enforceAccountBlock($ask->userId);
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $e) {
            $refusal = ActionRefusal::fromThrowable($e);
            if ($refusal->isInternal()) {
                $this->logAgentError("Account block for #{$ask->userId} failed: {$e->getMessage()}");
            }
            $this->sendToAgent($ask->answerSignal, HandoverAnswerSignalData::to($ask, $refusal));

            return;
        }

        $this->logAgentInfo('account_block_set ' . json_encode([
            'event' => 'account_block_set',
            'user' => $ask->userId,
            'by' => $ask->by,
            'block' => $ask->block,
        ]));

        $this->sendToAgent($ask->answerSignal, self::handoverAnswer(
            $ask,
            $ask->block ? "Account blocked. Sessions ended: {$ended}" : 'Block lifted. The person can sign in again',
            null,
            null,
            null,
        ));
    }

    /**
     * Builds the card's answer off an ask the person's agent carried back.
     *
     * @param HandoverAskInterface $ask The ask the agent answered
     * @param ?string $successMessage Sentence to speak on success, or null where the gesture has none
     * @param ?string $error Why the write was refused, or null when it went through
     * @param ?string $errorType Class name of the failure the refusal stands for, or null when nothing was held back
     * @param ?string $errorDetail Original message of that failure, or null when nothing was held back
     * @return HandoverAnswerSignalData Answer addressed to whoever the ask names
     */
    private static function handoverAnswer(
        HandoverAskInterface $ask,
        ?string $successMessage,
        ?string $error,
        ?string $errorType,
        ?string $errorDetail,
    ): HandoverAnswerSignalData {
        return new HandoverAnswerSignalData(
            acceptKey: $ask->acceptKey,
            requestId: $ask->requestId,
            action: $ask->action,
            successMessage: $successMessage,
            error: $error,
            errorType: $errorType,
            errorDetail: $errorDetail,
        );
    }
}
