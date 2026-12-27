<?php

declare(strict_types=1);

namespace Hilos\Auth\Library;

use JsonException;
use Hilos\Auth\AccountOperation\AccountMergeAccess;
use Hilos\Auth\AccountOperation\AccountOperationAsks;
use Hilos\Auth\AccountOperation\DTO\AccountOperationAskSignalData;
use Hilos\Auth\Registration\RegistrationReservationService;
use Hilos\Auth\AccountOperation\AccountErasurePersonalCaptureResult;
use Hilos\Auth\AccountOperation\AccountErasureVerificationsResult;
use Hilos\Auth\AccountOperation\AccountOperationKind;
use Hilos\Auth\AccountOperation\AccountOperationParticipantStep;
use Hilos\Auth\AccountOperation\AccountOperationResultPayload;
use Hilos\Auth\AccountOperation\Exception\AccountOperationStepRefusedException;
use Hilos\Database\View\Item\AccountOperationAssignment;
use Hilos\Database\View\Item\AccountOperationResult;
use Hilos\Auth\Code\DTO\AuthCodeMintSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationHoldExpiredSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationHoldMovedSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationHoldReleaseSignalData;
use Hilos\Auth\Registration\RegistrationReservationSweeper;
use Hilos\Database\Object\Item\RegistrationReservation as ObjectRegistrationReservation;
use Closure;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionCancelActionDTO;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionCodeActionDTO;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionOpenActionDTO;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionStartActionDTO;
use Hilos\Auth\Code\DTO\CodeSendStepSignalData;
use Hilos\Auth\Detection\IdentifierDetector;
use Hilos\Auth\Flow\AuthFlowOutcome;
use Hilos\Auth\Library\Command\AbstractLibraryCommands;
use Hilos\Auth\Library\Command\AccountDeletionCommands;
use Hilos\Auth\Library\Command\LegalAcceptanceCommands;
use Hilos\Auth\Library\Command\ActingSession;
use Hilos\Auth\Library\Command\AuthMessages;
use Hilos\Auth\Library\Command\DetectionCommands;
use Hilos\Auth\Library\Command\EmailChangeCommands;
use Hilos\Auth\Library\Command\IdentityCommands;
use Hilos\Auth\Library\Command\MagicLinkCommands;
use Hilos\Auth\Library\Command\OAuthCommands;
use Hilos\Auth\Library\Command\PasskeyCommands;
use Hilos\Auth\Library\Command\PasswordChangeCommands;
use Hilos\Auth\Library\Command\PasswordCommands;
use Hilos\Auth\Library\Command\PhoneCodeCommands;
use Hilos\Auth\Library\Command\ProfileNameCommands;
use Hilos\Auth\Library\Command\TestUserCommands;
use Hilos\Auth\TestUserCommandConstants;
use Hilos\Auth\Library\Command\ProfilePhotoCommands;
use Hilos\Auth\Library\Command\RecoveryCommands;
use Hilos\Auth\Library\Command\SecondFactorCommands;
use Hilos\Auth\Library\Command\StepUpCommands;
use Hilos\Auth\Library\Command\UserRenameCommands;
use Hilos\Auth\Library\DTO\LanguageChoiceActionDTO;
use Hilos\Auth\Library\DTO\ThemeAdoptActionDTO;
use Hilos\Auth\Library\DTO\ThemePickActionDTO;
use Hilos\Auth\Library\DTO\TimeZonePickActionDTO;
use Hilos\I18n\LanguageChoiceAvailability;
use Hilos\Auth\Library\DTO\AuthOtherSessionsEndSignalData;
use Hilos\Auth\Library\DTO\AuthPasswordChangedSignalData;
use Hilos\Auth\Library\DTO\AuthRecoveryGrantedSignalData;
use Hilos\Auth\Library\DTO\AuthRecoveryWaitMovedSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationCanceledSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationLandedSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationProvenSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationWaitMovedSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorCancelSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorMissedSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorOffSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorSetupProvenSignalData;
use Hilos\Auth\Library\DTO\AuthSessionGrantSignalData;
use Hilos\Auth\Library\DTO\CancelRegistrationActionDTO;
use Hilos\Auth\Library\DTO\CancelSecondFactorActionDTO;
use Hilos\Auth\Library\DTO\CompletePasswordResetActionDTO;
use Hilos\Auth\Library\DTO\CompleteRegistrationActionDTO;
use Hilos\Auth\Library\DTO\CompleteRegistrationPasskeyActionDTO;
use Hilos\Auth\Library\DTO\CompleteRegistrationPasswordlessActionDTO;
use Hilos\Auth\Library\DTO\ConfirmMagicLinkActionDTO;
use Hilos\Auth\Library\DTO\ConfirmMagicLinkCodeActionDTO;
use Hilos\Auth\Library\DTO\ConfirmPasswordResetActionDTO;
use Hilos\Auth\Library\DTO\ConfirmPhoneCodeActionDTO;
use Hilos\Auth\Library\DTO\ConfirmRegisterActionDTO;
use Hilos\Auth\Library\DTO\ConfirmSecondFactorActionDTO;
use Hilos\Auth\Library\DTO\DetectIdentifierActionDTO;
use Hilos\Auth\Library\DTO\LegalAcceptActionDTO;
use Hilos\Auth\Library\DTO\LegalConsentActionDTO;
use Hilos\Auth\Library\DTO\LegalConsentReplyDTO;
use Hilos\Auth\Library\DTO\LegalReconsentActionDTO;
use Hilos\Auth\Library\DTO\LegalReconsentPreviewActionDTO;
use Hilos\Auth\Library\DTO\LegalReconsentPreviewReplyDTO;
use Hilos\Legal\LegalCatalogResolver;
use Hilos\Legal\LegalConsentProjector;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalHoldCommandConstants;
use Hilos\Legal\LegalReconsentProjector;
use Hilos\Legal\LegalSettings;
use Hilos\Legal\LegalStandingResolver;
use Hilos\Auth\Library\DTO\LinkOAuthAfterReauthActionDTO;
use Hilos\Auth\Library\DTO\LoginActionDTO;
use Hilos\Auth\Library\DTO\OAuthCallbackActionDTO;
use Hilos\Auth\Library\DTO\OAuthCreateAccountActionDTO;
use Hilos\Auth\Library\DTO\OAuthLoginReadySignalData;
use Hilos\Auth\Library\DTO\OAuthReturnTargetActionDTO;
use Hilos\Auth\Library\DTO\OAuthStartActionDTO;
use Hilos\Auth\Library\DTO\PasskeyDiscoverableLoginOptionsActionDTO;
use Hilos\Auth\Library\DTO\PasskeyLoginConfirmActionDTO;
use Hilos\Auth\Library\DTO\PasskeyRegisterConfirmActionDTO;
use Hilos\Auth\Library\DTO\PasskeyRegisterOptionsActionDTO;
use Hilos\Auth\Library\DTO\ProfileAddPasswordConfirmActionDTO;
use Hilos\Auth\Library\DTO\ProfileAddPasswordRequestActionDTO;
use Hilos\Auth\Library\DTO\ProfileAddSmsConfirmActionDTO;
use Hilos\Auth\Library\DTO\ProfileAddSmsRequestActionDTO;
use Hilos\Auth\Library\DTO\ProfileChangePasswordActionDTO;
use Hilos\Auth\Library\DTO\ProfileChangePasswordCodeConfirmActionDTO;
use Hilos\Auth\Library\DTO\ProfileChangePasswordCodeRequestActionDTO;
use Hilos\Auth\Library\DTO\ProfileChangePasswordOpenActionDTO;
use Hilos\Auth\Library\DTO\ProfileEmailChangeCurrentConfirmActionDTO;
use Hilos\Auth\Library\DTO\ProfileEmailChangeCurrentRequestActionDTO;
use Hilos\Auth\Library\DTO\ProfileEmailChangeNewConfirmActionDTO;
use Hilos\Auth\Library\DTO\ProfileEmailChangeNewRequestActionDTO;
use Hilos\Auth\Library\DTO\ProfileFlowStepSignalData;
use Hilos\Auth\Library\DTO\ProfileNameSetActionDTO;
use Hilos\Auth\Library\DTO\ProfileNameContinueSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Runtime\State\Item\HilosProfileNameChange;
use Hilos\Auth\Library\DTO\ProfilePhotoRemoveActionDTO;
use Hilos\Auth\Library\DTO\ProfilePhotoSetActionDTO;
use Hilos\Auth\Library\DTO\ProfilePasswordUpdatedSignalData;
use Hilos\Auth\Library\DTO\ProfileSetPasswordActionDTO;
use Hilos\Auth\Library\DTO\ProfileUnlinkIdentityActionDTO;
use Hilos\Auth\Library\DTO\RegisterActionDTO;
use Hilos\Auth\Library\DTO\RegistrationPasskeyOptionsActionDTO;
use Hilos\Auth\Library\DTO\RequestMagicLinkActionDTO;
use Hilos\Auth\Library\DTO\RequestPasswordResetActionDTO;
use Hilos\Auth\Library\DTO\RequestPhoneCodeActionDTO;
use Hilos\Auth\Library\DTO\RequestRegisterConfirmActionDTO;
use Hilos\Auth\Library\DTO\SecondFactorResetCancelLinkActionDTO;
use Hilos\Auth\Library\DTO\SecondFactorResetRequestActionDTO;
use Hilos\Auth\Library\DTO\SecondFactorSetupConfirmActionDTO;
use Hilos\Auth\Library\DTO\SecondFactorSetupFinishActionDTO;
use Hilos\Auth\Library\DTO\SecondFactorSetupStartActionDTO;
use Hilos\Auth\Method\AuthMethodGate;
use Hilos\Auth\Method\EnabledAuthMethods;
use Hilos\Auth\OAuth\Agent\AbstractOAuthAgent;
use Hilos\Auth\OAuth\DTO\OAuthResultSignalData;
use Hilos\Auth\OAuth\DTO\OAuthTripEndedSignalData;
use Hilos\Auth\OAuth\Exception\OAuthLinkStateExpiredException;
use Hilos\Auth\OAuth\OAuthService;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorCodesRenewActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorCodesShowActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorEnrollConfirmActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorEnrollStartActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorRemoveActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorResetCancelActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorResetRequestActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorResetWaitSetActionDTO;
use Hilos\Auth\SecondFactor\SecondFactorMessages;
use Hilos\Auth\SecondFactor\SecondFactorResetSweeper;
use Hilos\Auth\SecondFactor\SecondFactorUnlockCommandConstants;
use Hilos\Auth\Session\SessionAck;
use Hilos\Auth\StepUp\DTO\StepUpConfirmActionDTO;
use Hilos\Auth\StepUp\DTO\StepUpStartActionDTO;
use Hilos\Auth\StepUp\StepUpMessages;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Auth\Throttle\DTO\ThrottleVerdictSignalData;
use Hilos\Auth\Verification\VerificationSweepCommandConstants;
use Hilos\Auth\Verification\VerificationEndPauseCommandConstants;
use Hilos\Auth\Verification\VerificationSweepSettings;
use Hilos\Auth\Verification\VerificationSweeper;
use Hilos\Auth\WebAuthn\WebAuthnRpIdResolver;
use Hilos\Constants\CliCommands;
use Hilos\Constants\ErrorConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Daemon\Cron\CronRule;
use Hilos\Core\Daemon\Cron\CronRuleOrigin;
use Hilos\Core\Daemon\Cron\Exception\CronRuleNameException;
use Hilos\Core\Execution\Exception\FramePopOrderException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Exception\EmptyValueException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\Exception\InvalidActionPayloadException;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceOperations;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\Object\Collection\UserVerifications as ObjectUserVerifications;
use Hilos\Database\View\Item\UserRename;
use Hilos\Database\Schema\EntitySchemaAxis;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Files\DTO\FilesPublishedSignalData;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Moderation\DTO\ModerationVerdictSignalData;
use Hilos\Moderation\ModerationKindKey;
use Hilos\Notification\Library\AbstractNotificationsLibraryAgent;
use Hilos\Runtime\State\Item\HilosModerationCheck;
use Hilos\Runtime\State\Item\HilosProfileFlow;
use Hilos\Runtime\State\Item\HilosUpload;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Auth\AccountDeletion\AccountDeletionMessages;
use Hilos\Auth\AccountDeletion\AccountDeletionSettings;
use Hilos\Core\Action\ActionFailureReason;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Action\ActionRefusal;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Users\DTO\UserAdminCreateSignalData;
use Hilos\Users\DTO\UserAdminCreateDoneSignalData;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Users\AccountStandingResolver;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Users\AddressablePerson;
use Hilos\Users\AskingAdministrator;
use Hilos\Users\DTO\AccountDeletionSetSignalData;
use Hilos\Users\DTO\AdminRenameSignalData;
use Hilos\Users\DTO\UserAccountDeletionCancelDoneSignalData;
use Hilos\Users\DTO\UserAccountDeletionCancelSignalData;
use Hilos\Users\DTO\UserAddressVerifyDoneSignalData;
use Hilos\Users\DTO\UserEmailChangeDoneSignalData;
use Hilos\Users\DTO\UserIdentityUnlinkDoneSignalData;
use Hilos\Users\DTO\UserPasskeyUseDoneSignalData;
use Hilos\Users\DTO\UserPasswordChangeDoneSignalData;
use Hilos\Users\DTO\UserIdentityAddDoneSignalData;
use Hilos\Users\DTO\UserPasswordRehashDoneSignalData;
use Hilos\Users\DTO\UserPasswordResetDoneSignalData;
use Hilos\Users\DTO\UserPhotoPutDoneSignalData;
use Hilos\Users\DTO\UserPhotoRemoveDoneSignalData;
use Hilos\Users\DTO\UserRenameDoneSignalData;
use Hilos\Users\DTO\UserRenameSignalData;
use Hilos\Users\DTO\UserSecondFactorResetRequestDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorCodesIssueDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorEnrollConfirmDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorEnrollStartDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorProveDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorRemoveDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorResetCancelDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorResetDueDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorResetRemindDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorUnlockDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorUnlockSignalData;
use Hilos\Users\DTO\UserLegalHoldForgetDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorWaitWriteDoneSignalData;
use Hilos\Users\DTO\UserStepUpRecordDoneSignalData;
use Hilos\Users\DTO\UserThemePickWriteDoneSignalData;
use Hilos\Users\DTO\UserThemePickWriteSignalData;
use Hilos\Users\DTO\UserLanguageWriteDoneSignalData;
use Hilos\Users\DTO\UserLanguageWriteSignalData;
use Hilos\Users\DTO\UserTimeZoneWriteDoneSignalData;
use Hilos\Users\DTO\UserTimeZoneWriteSignalData;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Hilos\WiringRefusal;
use Random\RandomException;
use Throwable;

/**
 * The users library: the one owner of the user set and of every command that writes it.
 *
 * An entity library in the sense of docs/agents/architecture/entity-libraries.md, and the
 * first one in code (HIL-622). What it owns is a SET - users, identities, registration
 * reservations, verifications, passkey credentials - and every sign-in command over that
 * set: detecting an identifier, passwords, codes, magic links, passkeys, OAuth account
 * resolution. Before this agent existed those commands sat on one project's page, which
 * made the door into a framework only that project had.
 *
 * WHAT IT DOES NOT OWN, and cannot: sessions and the parked sign-in surfaces. They belong
 * to a library of their own ({@see AbstractSessionsLibraryAgent}), because one entity is one
 * library and the two are placed differently - sessions are touched by every handshake,
 * users only by a sign-in. A truth source is not handed to a second process either, so a
 * command that ends in a signed-in person ends in a frame to that library, never in a
 * session write of its own.
 *
 * It is ABSTRACT by convention alone, like {@see AbstractNotificationsLibraryAgent}: every
 * Hilos agent is mounted through a concrete class in the project's registry. The person is
 * the framework's (HIL-1194) - created in `hilos_user` ({@see createUser()}), named from it
 * ({@see displayNameOf()}), renamed by its own agent on this library's word, with the news of
 * the rename told from here ({@see askRename()}, HIL-1195, HIL-1404), and refused deletion while
 * an administrator
 * ({@see assertAdministratorMayDelete()}). What a project adds is its providers
 * ({@see buildOAuthService()}), whatever it does when an account is born
 * ({@see afterUserCreated()}) or renamed ({@see afterUserRenamed()}) and the claims over its
 * own tables; the methods it offers for an
 * identifier are its method directory narrowed by the admin ({@see EnabledAuthMethods}).
 * Everything else - the commands, their guards, their answers - stays here and is the same for
 * every project that declares {@see HilosFeature::AUTH}.
 */
abstract class AbstractUsersLibraryAgent extends AbstractAgent
{
    /**
     * The account set, and the proofs an account is reached by: its ways in, the codes that check
     * them, the holds a registration takes, the credentials a passkey enrols.
     *
     * The codes and the holds a registration takes are claimed OUTRIGHT and with every operation.
     * They used to be described as needing no claim of their own, and that sentence held on nothing
     * but the guard's silence: the right was asked only of the eagerly loaded collections, and these
     * are lazy (HIL-716). Every write to them goes through a command of this library - a code is
     * issued and spent, a hold is taken and released - so the operation set is spelled out per entry
     * rather than left to {@see self::defaultTruthSourceOperations()}: that default is what a
     * library does to a row it SHARES, and these rows are edited in place. Since HIL-1411 this
     * library is their only full writer: it issues a phone code on the code agent's frame after
     * the channel probe, and takes, releases and sweeps registration holds here. This library
     * deletes an erased person's codes itself, by their user id and by the captured addresses, as
     * its participant step of the erasure ({@see self::runErasurePart()}).
     *
     * The ways in and the passkey credentials are claimed for creation alone (HIL-1405). A
     * registration, an added password, phone or key is born here, and born whole - the secret and
     * the verified mark of a password, the first counter of a key ride with the insert. Every later
     * edit of one - a fresh hash, a password verified by a letter, a key's counter, a new password,
     * an address moved, a method unlinked - is written by the person's agent
     * ({@see AbstractUserAgent}) on a frame this library sends ({@see askPersonAgent()}), the
     * library having judged it first and doing what follows on the answer.
     *
     * The account set is claimed for creation alone (HIL-1404). The table and its key are the
     * framework's (`hilos_user`, HIL-1192), so the claim does not wait for a project to name the
     * collection. Creating a person is an operation over the set and stays here; an edit of one
     * person - the name, and the admin and block flags the session holder judges - is written by
     * that person's agent ({@see AbstractUserAgent}), which this library asks by frame
     * ({@see askRename()}).
     *
     * The rename journal is only read here (HIL-1896). Its row is written by the person's agent,
     * in one transaction with the name it records. This library reads the row on the answer to
     * tell the person and call the project's hook ({@see afterUserRenamed()}); any link the hook
     * needs is written by the person's agent too. An erased person's rows leave with the erasure,
     * which is the session holder's.
     *
     * The personal owner creates and changes its second factor, including enrollment replacement,
     * backup-code replacement and delayed resets. This library reads their state and resumes the
     * requesting action from the owner's committed result. The session holder creates browser
     * trust on sign-in, and the personal owner removes trust from its own set (HIL-1407).
     *
     * A step-up confirmation is checked here (HIL-495) and recorded by the confirming person's agent
     * on a frame of this library (HIL-1407): it is the mark of the person's own proof in one
     * browser. This library only reads the confirmations ({@see self::READS_DB}).
     *
     * A person's own request to delete their account is here too (HIL-302): this library's
     * commands start it. Calling it off - the person's own and an administrator's - is written
     * by the person's agent on a frame of this library (HIL-1409). The session holder carries
     * it out, and marks it done under a borrowed right of its own - it is the one that erases
     * the account.
     *
     * The person's one photo row is written by the person's agent whole, the first one too
     * (owner's decision, 2026-10-10). This library judges the upload and the file, and finishes
     * after the write.
     *
     * The domain passkeys are registered under is one row of the whole installation (HIL-2819).
     * This library mints the keys, so it records the domain, and records another one when the
     * database is opened in another environment ({@see ensureStoredWebAuthnRpId()}). It never
     * removes the row.
     *
     * @var array<string, list<TruthSourceOperation>>
     */
    public const array OWNS_DB = [
        HilosDbContext::users => [TruthSourceOperation::Add],
        HilosDbContext::identities => [TruthSourceOperation::Add],
        HilosDbContext::verifications => TruthSourceOperation::ALL,
        HilosDbContext::registrationReservations => TruthSourceOperation::ALL,
        HilosDbContext::passkeyCredentials => [TruthSourceOperation::Add],
        HilosDbContext::webauthnRps => [TruthSourceOperation::Add, TruthSourceOperation::Update],
        HilosDbContext::accountDeletions => [TruthSourceOperation::Add],
        HilosDbContext::legalAcceptances => [TruthSourceOperation::Add],
    ];

    /**
     * The results of the library's own steps in an account erasure are added here and never
     * changed (HIL-1944): their set is keyed by the library's full id, the owner their assignment
     * names ({@see self::ownedDbSetKey()}). See docs/agents/architecture/account-operations.md,
     * "The participant result claim".
     * Merge guards read the saved participant results under this claim (HIL-1989).
     *
     * @var array<string, list<TruthSourceOperation>>
     */
    public const array OWNS_DB_SET = [
        HilosDbContext::accountOperationResults => [TruthSourceOperation::Add],
    ];

    /**
     * The moderation checks whose verdicts come to this library, as one set of the shared queue
     * (HIL-1625): it opens them and ends them, and nothing edits a check in between. The set is
     * named by {@see self::ownedRtSetKey()}; the moderator only reads the checks.
     *
     * @var array<string, list<TruthSourceOperation>>
     */
    public const array OWNS_RT_SET = [
        HilosModerationCheck::RT_COLLECTION => TruthSourceOperation::BY_KIND,
    ];

    /** @var list<string> */
    public const array READS_RT = [HilosUpload::RT_COLLECTION, HilosProfileNameChange::RT_COLLECTION];

    /**
     * The files library owns the registry row whose owner decides a published photo's person. The
     * person's agent owns their second-factor settings (HIL-1406): the wait in force dates a new
     * removal, and the section shows the wait and the lock. It owns their step-up confirmations too
     * (HIL-1407): the gate's verdict and the choice of a way to confirm read them.
     * The person's agent writes the rename journal (HIL-1896); this library reads the completed row
     * for the notification and the project's afterUserRenamed hook.
     * Its erasure step reads its own assignment and that assignment's operation (HIL-1944).
     */
    public const array READS_DB = [
        HilosDbContext::secondFactorResets,
        HilosDbContext::secondFactorBackupCodes,
        HilosDbContext::secondFactors,
        HilosDbContext::files,
        HilosDbContext::secondFactorSettings,
        HilosDbContext::stepUps,
        HilosDbContext::userRenames,
        HilosDbContext::accountOperationAssignments,
        HilosDbContext::accountOperations,
    ];

    public const string AGENT_TYPE = HilosAgentType::HILOS_USERS_LIBRARY;

    public const string ACCOUNT_OPERATION_SIGNAL = HilosSignalConstants::HILOS_USERS_LIBRARY_ACCOUNT_OPERATION_STEP;

    /**
     * This library owns its throttle verdict name: its dispatcher parks the sign-in commands
     * and waits for that answer. Other parking agents declare their own verdict names so
     * routing returns each answer to the pool that is waiting (HIL-420).
     * The admin card also hands deletion requests here, because this library owns their rows
     * and publishes the account's state after scheduling or canceling them (HIL-304). It hands
     * a rename here too (HIL-771): this library asks the person's agent to write it, and tells
     * the news once the agent answers on {@see HilosSignalConstants::HILOS_USER_RENAME_DONE}
     * (HIL-1404). The person's agent answers here too for every edit of a way in this library asks
     * of it (HIL-1405): the browser action waiting on the edit is resumed on the answer
     * ({@see resumeAction()}). It answers here for every edit of the second factor as well
     * (HIL-1406): a browser action is resumed the same way, the sweep mails on the answer, and the
     * operator's unlock command is answered from it. And it answers here for a step-up confirmation
     * this library handed over (HIL-1407): the browser action is answered on it. It answers here
     * for a deletion called off and for a photo set or removed (HIL-1409): the person's own action
     * is resumed, an administrator's card is answered, and a published file is bound once the row
     * is written.
     * Code mint requests reach the writer of the code and hold after a reachable probe.
     * Hold releases reach that same writer when the session holder forgets a browser (HIL-1411).
     */
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_USERS_LIBRARY_ACCOUNT_OPERATION_STEP => AccountOperationAskSignalData::class,
        HilosSignalConstants::HILOS_PROFILE_NAME_CONTINUE => ProfileNameContinueSignalData::class,
        HilosSignalConstants::HILOS_AUTH_CODE_MINT => AuthCodeMintSignalData::class,
        HilosSignalConstants::HILOS_AUTH_REGISTRATION_HOLD_RELEASE => AuthRegistrationHoldReleaseSignalData::class,
        HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT => ThrottleVerdictSignalData::class,
        HilosSignalConstants::HILOS_USER_THEME_PICK_ADOPT_DONE => UserThemePickWriteDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_THEME_PICK_DONE => UserThemePickWriteDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE_DONE => UserTimeZoneWriteDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE => UserLanguageWriteDoneSignalData::class,
        HilosSignalConstants::HILOS_OAUTH_LOGIN_READY => OAuthLoginReadySignalData::class,
        HilosSignalConstants::HILOS_ACCOUNT_DELETION_SET => AccountDeletionSetSignalData::class,
        HilosSignalConstants::HILOS_USER_ADMIN_RENAME => AdminRenameSignalData::class,
        HilosSignalConstants::HILOS_USER_ADMIN_CREATE => UserAdminCreateSignalData::class,
        HilosSignalConstants::HILOS_USER_RENAME_DONE => UserRenameDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_PASSWORD_REHASH_DONE => UserPasswordRehashDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_ADDRESS_VERIFY_DONE => UserAddressVerifyDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_PASSKEY_USE_DONE => UserPasskeyUseDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_PASSWORD_RESET_DONE => UserPasswordResetDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_IDENTITY_ADD_DONE => UserIdentityAddDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_PASSWORD_CHANGE_DONE => UserPasswordChangeDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_EMAIL_CHANGE_DONE => UserEmailChangeDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_IDENTITY_UNLINK_DONE => UserIdentityUnlinkDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_PROVE_DONE => UserSecondFactorProveDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_ENROLL_CONFIRM_DONE => UserSecondFactorEnrollConfirmDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_REMOVE_DONE => UserSecondFactorRemoveDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_CANCEL_DONE => UserSecondFactorResetCancelDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_WAIT_WRITE_DONE => UserSecondFactorWaitWriteDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_ENROLL_START_DONE => UserSecondFactorEnrollStartDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_CODES_ISSUE_DONE => UserSecondFactorCodesIssueDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_REQUEST_DONE => UserSecondFactorResetRequestDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_DUE_DONE => UserSecondFactorResetDueDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_REMIND_DONE => UserSecondFactorResetRemindDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_UNLOCK_DONE => UserSecondFactorUnlockDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET_DONE => UserLegalHoldForgetDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_STEP_UP_RECORD_DONE => UserStepUpRecordDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_ACCOUNT_DELETION_CANCEL_DONE => UserAccountDeletionCancelDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_PHOTO_PUT_DONE => UserPhotoPutDoneSignalData::class,
        HilosSignalConstants::HILOS_USER_PHOTO_REMOVE_DONE => UserPhotoRemoveDoneSignalData::class,
        HilosSignalConstants::HILOS_PROFILE_PHOTO_PUBLISHED => FilesPublishedSignalData::class,
    ];

    /**
     * The sign-in commands this library owns, by wire name.
     *
     * The list is the door: an action named here is routed to this agent by
     * {@see Hilos::getAgentActionRoutes()} and parsed into the DTO beside it. It grows one
     * command group at a time as the groups land, and every name in it has a branch in
     * {@see onAgentAction()} - a name without one is an action the router accepts and the
     * handler then refuses, which is worse than an action nobody declared.
     */
    public const array AGENT_ACTIONS = [
        HilosSignalConstants::HILOS_DETECT_IDENTIFIER => DetectIdentifierActionDTO::class,
        HilosSignalConstants::HILOS_THEME_ADOPT => ThemeAdoptActionDTO::class,
        HilosSignalConstants::HILOS_THEME_PICK => ThemePickActionDTO::class,
        HilosSignalConstants::HILOS_TIME_ZONE_PICK => TimeZonePickActionDTO::class,
        HilosSignalConstants::HILOS_LANGUAGE_CHOICE => LanguageChoiceActionDTO::class,
        HilosSignalConstants::HILOS_LEGAL_CONSENT => LegalConsentActionDTO::class,
        HilosSignalConstants::HILOS_LEGAL_RECONSENT => LegalReconsentActionDTO::class,
        HilosSignalConstants::HILOS_LEGAL_ACCEPT => LegalAcceptActionDTO::class,
        HilosSignalConstants::HILOS_LEGAL_RECONSENT_PREVIEW => LegalReconsentPreviewActionDTO::class,
        HilosSignalConstants::HILOS_LOGIN => LoginActionDTO::class,
        HilosSignalConstants::HILOS_REGISTER => RegisterActionDTO::class,
        HilosSignalConstants::HILOS_REQUEST_PASSWORD_RESET => RequestPasswordResetActionDTO::class,
        HilosSignalConstants::HILOS_CONFIRM_PASSWORD_RESET => ConfirmPasswordResetActionDTO::class,
        HilosSignalConstants::HILOS_COMPLETE_PASSWORD_RESET => CompletePasswordResetActionDTO::class,
        HilosSignalConstants::HILOS_REQUEST_REGISTER_CONFIRM => RequestRegisterConfirmActionDTO::class,
        HilosSignalConstants::HILOS_CONFIRM_REGISTER => ConfirmRegisterActionDTO::class,
        HilosSignalConstants::HILOS_COMPLETE_REGISTRATION => CompleteRegistrationActionDTO::class,
        HilosSignalConstants::HILOS_COMPLETE_REGISTRATION_PASSWORDLESS =>
            CompleteRegistrationPasswordlessActionDTO::class,
        HilosSignalConstants::HILOS_COMPLETE_REGISTRATION_PASSKEY => CompleteRegistrationPasskeyActionDTO::class,
        HilosSignalConstants::HILOS_CANCEL_REGISTRATION => CancelRegistrationActionDTO::class,
        HilosSignalConstants::HILOS_REQUEST_PHONE_CODE => RequestPhoneCodeActionDTO::class,
        HilosSignalConstants::HILOS_CONFIRM_PHONE_CODE => ConfirmPhoneCodeActionDTO::class,
        HilosSignalConstants::HILOS_REQUEST_MAGIC_LINK => RequestMagicLinkActionDTO::class,
        HilosSignalConstants::HILOS_CONFIRM_MAGIC_LINK => ConfirmMagicLinkActionDTO::class,
        HilosSignalConstants::HILOS_CONFIRM_MAGIC_LINK_CODE => ConfirmMagicLinkCodeActionDTO::class,
        HilosSignalConstants::HILOS_OAUTH_START => OAuthStartActionDTO::class,
        HilosSignalConstants::HILOS_OAUTH_CALLBACK => OAuthCallbackActionDTO::class,
        HilosSignalConstants::HILOS_OAUTH_RETURN_TARGET => OAuthReturnTargetActionDTO::class,
        HilosSignalConstants::HILOS_LINK_OAUTH_AFTER_REAUTH => LinkOAuthAfterReauthActionDTO::class,
        HilosSignalConstants::HILOS_OAUTH_CREATE_ACCOUNT => OAuthCreateAccountActionDTO::class,
        HilosSignalConstants::HILOS_PASSKEY_REGISTER_OPTIONS => PasskeyRegisterOptionsActionDTO::class,
        HilosSignalConstants::HILOS_PASSKEY_REGISTER_CONFIRM => PasskeyRegisterConfirmActionDTO::class,
        HilosSignalConstants::HILOS_REGISTRATION_PASSKEY_OPTIONS => RegistrationPasskeyOptionsActionDTO::class,
        HilosSignalConstants::HILOS_PASSKEY_DISCOVERABLE_LOGIN_OPTIONS =>
            PasskeyDiscoverableLoginOptionsActionDTO::class,
        HilosSignalConstants::HILOS_PASSKEY_LOGIN_CONFIRM => PasskeyLoginConfirmActionDTO::class,
        HilosSignalConstants::HILOS_CONFIRM_SECOND_FACTOR => ConfirmSecondFactorActionDTO::class,
        HilosSignalConstants::HILOS_CANCEL_SECOND_FACTOR => CancelSecondFactorActionDTO::class,
        HilosSignalConstants::HILOS_SECOND_FACTOR_SETUP_START => SecondFactorSetupStartActionDTO::class,
        HilosSignalConstants::HILOS_SECOND_FACTOR_SETUP_CONFIRM => SecondFactorSetupConfirmActionDTO::class,
        HilosSignalConstants::HILOS_SECOND_FACTOR_SETUP_FINISH => SecondFactorSetupFinishActionDTO::class,
        HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_REQUEST => SecondFactorResetRequestActionDTO::class,
        HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_CANCEL_LINK => SecondFactorResetCancelLinkActionDTO::class,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START => ProfileSecondFactorEnrollStartActionDTO::class,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_CONFIRM => ProfileSecondFactorEnrollConfirmActionDTO::class,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_REMOVE => ProfileSecondFactorRemoveActionDTO::class,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_SHOW => ProfileSecondFactorCodesShowActionDTO::class,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_RENEW => ProfileSecondFactorCodesRenewActionDTO::class,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_WAIT_SET => ProfileSecondFactorResetWaitSetActionDTO::class,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST => ProfileSecondFactorResetRequestActionDTO::class,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_CANCEL => ProfileSecondFactorResetCancelActionDTO::class,
        HilosSignalConstants::HILOS_STEP_UP_START => StepUpStartActionDTO::class,
        HilosSignalConstants::HILOS_STEP_UP_CONFIRM => StepUpConfirmActionDTO::class,
        HilosSignalConstants::PROFILE_SET_PASSWORD => ProfileSetPasswordActionDTO::class,
        HilosSignalConstants::PROFILE_UNLINK_IDENTITY => ProfileUnlinkIdentityActionDTO::class,
        HilosSignalConstants::PROFILE_ADD_SMS_REQUEST => ProfileAddSmsRequestActionDTO::class,
        HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM => ProfileAddSmsConfirmActionDTO::class,
        HilosSignalConstants::PROFILE_ADD_PASSWORD_REQUEST => ProfileAddPasswordRequestActionDTO::class,
        HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM => ProfileAddPasswordConfirmActionDTO::class,
        HilosSignalConstants::PROFILE_CHANGE_EMAIL_CURRENT_REQUEST => ProfileEmailChangeCurrentRequestActionDTO::class,
        HilosSignalConstants::PROFILE_CHANGE_EMAIL_CURRENT_CONFIRM => ProfileEmailChangeCurrentConfirmActionDTO::class,
        HilosSignalConstants::PROFILE_CHANGE_EMAIL_NEW_REQUEST => ProfileEmailChangeNewRequestActionDTO::class,
        HilosSignalConstants::PROFILE_CHANGE_EMAIL_NEW_CONFIRM => ProfileEmailChangeNewConfirmActionDTO::class,
        HilosSignalConstants::PROFILE_NAME_SET => ProfileNameSetActionDTO::class,
        HilosSignalConstants::PROFILE_PHOTO_SET => ProfilePhotoSetActionDTO::class,
        HilosSignalConstants::PROFILE_PHOTO_REMOVE => ProfilePhotoRemoveActionDTO::class,
        HilosSignalConstants::PROFILE_CHANGE_PASSWORD_OPEN => ProfileChangePasswordOpenActionDTO::class,
        HilosSignalConstants::PROFILE_CHANGE_PASSWORD_CODE_REQUEST => ProfileChangePasswordCodeRequestActionDTO::class,
        HilosSignalConstants::PROFILE_CHANGE_PASSWORD_CODE_CONFIRM => ProfileChangePasswordCodeConfirmActionDTO::class,
        HilosSignalConstants::PROFILE_CHANGE_PASSWORD => ProfileChangePasswordActionDTO::class,
        HilosSignalConstants::HILOS_ACCOUNT_DELETION_OPEN => AccountDeletionOpenActionDTO::class,
        HilosSignalConstants::HILOS_ACCOUNT_DELETION_CODE => AccountDeletionCodeActionDTO::class,
        HilosSignalConstants::HILOS_ACCOUNT_DELETION_START => AccountDeletionStartActionDTO::class,
        HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL => AccountDeletionCancelActionDTO::class,
    ];

    /**
     * Every anonymous-reachable door into an account is throttled (HIL-420), and the list
     * is exactly that: the ones that guess a secret and the ones that make the server spend
     * something on a stranger's say-so - an email, an SMS, a password hash, a registration
     * reservation, an account. Reads are absent, with the one exception that proves the rule:
     * DETECT_IDENTIFIER answers whether an account exists, which is precisely what an
     * enumerator wants, and this list is the whole of what keeps that answer expensive
     * (HIL-414). Canceling a registration is absent because it spends nothing and can only
     * ever undo the caller's own registration - its wait and the hold it took (HIL-829).
     *
     * The second factor adds the doors that guess a secret (HIL-494): a code on the way in, the
     * first code of an enrolment, the token of a cancel link, and the five profile submits that
     * start with a code. Its other submits spend nothing and only move the caller's own wait or
     * the caller's own choice - all but one: a removal asked from the code step guesses nothing
     * but announces itself on every channel the owner has (HIL-1285, P-400), so whoever knows
     * the password could flood them, and it passes the throttle too. The same request from the
     * profile stays out: it needs a live signed-in session.
     *
     * Operation step-up adds its confirm submit: it guesses a password, authenticator,
     * delivered code, or device-key assertion, so it passes the same throttle before work.
     *
     * The profile's own ways in and the email change add theirs by the same rule (HIL-1137):
     * the password submit, which guesses the current password on a change; the second step of
     * a phone and of a password by mail, which guess a code; and the three email-change steps
     * that carry the current address's code. The submits that only send a code are absent -
     * the code carries its own send cap - and so are the unlink and the provider link start.
     *
     * Password-change confirmation and save are throttled too (HIL-300): they guess a code
     * and can reach the password policy's unchanged-password answer.
     *
     * Account deletion adds its start by the same rule (HIL-302): it guesses the code the
     * address received. Opening the window, sending the code and calling it off guess nothing.
     *
     * The passkey door of a new account adds both its submits (HIL-1104): the first answers
     * whether an identifier is somebody's, which is what the lookup is throttled for, and the
     * second creates an account.
     */
    public const array THROTTLED_ACTIONS = [
        HilosSignalConstants::HILOS_DETECT_IDENTIFIER,
        HilosSignalConstants::HILOS_LOGIN,
        HilosSignalConstants::HILOS_REGISTER,
        HilosSignalConstants::HILOS_REQUEST_PASSWORD_RESET,
        HilosSignalConstants::HILOS_CONFIRM_PASSWORD_RESET,
        HilosSignalConstants::HILOS_COMPLETE_PASSWORD_RESET,
        HilosSignalConstants::HILOS_REQUEST_REGISTER_CONFIRM,
        HilosSignalConstants::HILOS_CONFIRM_REGISTER,
        HilosSignalConstants::HILOS_COMPLETE_REGISTRATION,
        HilosSignalConstants::HILOS_COMPLETE_REGISTRATION_PASSWORDLESS,
        HilosSignalConstants::HILOS_REGISTRATION_PASSKEY_OPTIONS,
        HilosSignalConstants::HILOS_COMPLETE_REGISTRATION_PASSKEY,
        HilosSignalConstants::HILOS_OAUTH_CREATE_ACCOUNT,
        HilosSignalConstants::HILOS_REQUEST_PHONE_CODE,
        HilosSignalConstants::HILOS_CONFIRM_PHONE_CODE,
        HilosSignalConstants::HILOS_REQUEST_MAGIC_LINK,
        HilosSignalConstants::HILOS_CONFIRM_MAGIC_LINK,
        HilosSignalConstants::HILOS_CONFIRM_MAGIC_LINK_CODE,
        HilosSignalConstants::HILOS_PASSKEY_LOGIN_CONFIRM,
        HilosSignalConstants::HILOS_CONFIRM_SECOND_FACTOR,
        HilosSignalConstants::HILOS_SECOND_FACTOR_SETUP_CONFIRM,
        HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_CANCEL_LINK,
        HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_REQUEST,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_CONFIRM,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_REMOVE,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_SHOW,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_RENEW,
        HilosSignalConstants::HILOS_STEP_UP_CONFIRM,
        HilosSignalConstants::PROFILE_SET_PASSWORD,
        HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM,
        HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM,
        HilosSignalConstants::PROFILE_CHANGE_EMAIL_CURRENT_CONFIRM,
        HilosSignalConstants::PROFILE_CHANGE_EMAIL_NEW_REQUEST,
        HilosSignalConstants::PROFILE_CHANGE_EMAIL_NEW_CONFIRM,
        HilosSignalConstants::PROFILE_CHANGE_PASSWORD_CODE_CONFIRM,
        HilosSignalConstants::PROFILE_CHANGE_PASSWORD,
        HilosSignalConstants::HILOS_ACCOUNT_DELETION_START,
    ];

    /**
     * The commands that add to an account rather than open one, and so need a signed-in
     * session. Everything else here is a guest's way in and must stay open to one. The
     * profile's second-factor commands are here whole (HIL-494): they act on the person the
     * session belongs to and on nobody else. Step-up start and confirm stay outside this list:
     * actingPerson also admits a blocked card for an operation that declares that entrance (HIL-303).
     * The profile's own ways in and the email change are here whole (HIL-1137): each reads its person
     * from the acting session, which an anonymous one has none of. So are the four submits of
     * account deletion (HIL-302) and password change (HIL-300), for the same reason, and the
     * re-consent read and the acceptance (HIL-500): both are about the documents the person holds.
     * The exits from a freeze are declared alongside this list in FROZEN_EXIT_ACTIONS.
     */
    public const array AUTH_ACTIONS = [
        HilosSignalConstants::HILOS_LINK_OAUTH_AFTER_REAUTH,
        HilosSignalConstants::HILOS_THEME_ADOPT,
        HilosSignalConstants::HILOS_THEME_PICK,
        HilosSignalConstants::HILOS_TIME_ZONE_PICK,
        HilosSignalConstants::HILOS_LANGUAGE_CHOICE,
        HilosSignalConstants::HILOS_PASSKEY_REGISTER_OPTIONS,
        HilosSignalConstants::HILOS_PASSKEY_REGISTER_CONFIRM,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_CONFIRM,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_REMOVE,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_SHOW,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_RENEW,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_WAIT_SET,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST,
        HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_CANCEL,
        HilosSignalConstants::PROFILE_SET_PASSWORD,
        HilosSignalConstants::PROFILE_UNLINK_IDENTITY,
        HilosSignalConstants::PROFILE_ADD_SMS_REQUEST,
        HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM,
        HilosSignalConstants::PROFILE_ADD_PASSWORD_REQUEST,
        HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM,
        HilosSignalConstants::PROFILE_CHANGE_EMAIL_CURRENT_REQUEST,
        HilosSignalConstants::PROFILE_CHANGE_EMAIL_CURRENT_CONFIRM,
        HilosSignalConstants::PROFILE_CHANGE_EMAIL_NEW_REQUEST,
        HilosSignalConstants::PROFILE_CHANGE_EMAIL_NEW_CONFIRM,
        HilosSignalConstants::PROFILE_NAME_SET,
        HilosSignalConstants::PROFILE_PHOTO_SET,
        HilosSignalConstants::PROFILE_PHOTO_REMOVE,
        HilosSignalConstants::PROFILE_CHANGE_PASSWORD_OPEN,
        HilosSignalConstants::PROFILE_CHANGE_PASSWORD_CODE_REQUEST,
        HilosSignalConstants::PROFILE_CHANGE_PASSWORD_CODE_CONFIRM,
        HilosSignalConstants::PROFILE_CHANGE_PASSWORD,
        HilosSignalConstants::HILOS_ACCOUNT_DELETION_OPEN,
        HilosSignalConstants::HILOS_ACCOUNT_DELETION_CODE,
        HilosSignalConstants::HILOS_ACCOUNT_DELETION_START,
        HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL,
        HilosSignalConstants::HILOS_LEGAL_RECONSENT,
        HilosSignalConstants::HILOS_LEGAL_ACCEPT,
    ];

    /**
     * The commands of this library a frozen person still runs (HIL-945). Calling off their own
     * deletion: closing it would build a trap - to keep the account one would first have to accept
     * the terms of an account one is leaving. Accepting the new terms lifts the freeze (HIL-500);
     * reading them is a reading action and needs no exit. The step-up gate passes start and
     * confirm, and the confirmation library decides by the operation's own mark (HIL-1290).
     * The second-factor reset cancel link lets the person stop a removal they did not request.
     */
    public const array FROZEN_EXIT_ACTIONS = [
        HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL,
        HilosSignalConstants::HILOS_LEGAL_ACCEPT,
        HilosSignalConstants::HILOS_STEP_UP_START,
        HilosSignalConstants::HILOS_STEP_UP_CONFIRM,
        HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_CANCEL_LINK,
    ];

    /**
     * Legal document and OAuth return target reads, open in every look-only state (HIL-1290).
     * Under a takeover the re-consent identifier is already null.
     */
    public const array READING_ACTIONS = [
        HilosSignalConstants::HILOS_LEGAL_CONSENT,
        HilosSignalConstants::HILOS_LEGAL_RECONSENT,
        HilosSignalConstants::HILOS_LEGAL_RECONSENT_PREVIEW,
        HilosSignalConstants::HILOS_OAUTH_RETURN_TARGET,
    ];

    /**
     * The commands answered by the users library.
     *
     * The test: prefix enforces the production ban via NonProductionGate.
     * Routed here because this library creates people, identities and acceptances and owns verification rows
     * ({@see self::OWNS_DB}). The operator's {@see CliCommands::SECOND_FACTOR_UNLOCK} runs on
     * production (HIL-1285): it is answered here because this library coordinates the second
     * factor, and the person's agent lifts the lock on its frame (HIL-1406).
     */
    public const array AGENT_COMMANDS = [
        CliCommands::LEGAL_TEST_HOLD,
        CliCommands::VERIFICATION_TEST_SWEEP,
        CliCommands::VERIFICATION_TEST_END_PAUSE,
        CliCommands::SECOND_FACTOR_UNLOCK,
        CliCommands::USER_TEST_CREATE,
    ];

    /** Name of the cron rule that frees the registration holds whose deadline passed. */
    private const string RESERVATION_SWEEP_RULE = CronRule::FRAMEWORK_NAME_PREFIX . 'sweep_registration_reservations';

    /** Once a minute: expired holds notify the sessions waiting on them and cannot be left unswept. */
    private const string RESERVATION_SWEEP_CRON = '* * * * *';

    /** Name of the cron rule of the second-factor removal sweep (HIL-494). */
    private const string SECOND_FACTOR_RESET_SWEEP_RULE = CronRule::FRAMEWORK_NAME_PREFIX . 'second_factor_reset_sweep';

    /** Name of the live verification sweep rule (HIL-1163). */
    private const string VERIFICATION_SWEEP_RULE = CronRule::FRAMEWORK_NAME_PREFIX . 'verification_sweep';

    /** Once a minute: a removal is carried out within a minute of its moment. */
    private const string SECOND_FACTOR_RESET_SWEEP_CRON = '* * * * *';

    /** Refusal of adopting the browser's theme choice without the caller's current signed-in session. */
    private const string THEME_ADOPT_SESSION_REFUSAL = 'Theme adoption requires your current signed-in session';

    /** Refusal of a theme choice without the caller's current signed-in session. */
    private const string THEME_PICK_SESSION_REFUSAL = 'Theme choice requires your current signed-in session';

    /** Refusal of a time zone choice without the caller's current signed-in session. */
    private const string TIME_ZONE_PICK_SESSION_REFUSAL = 'Time zone choice requires your current signed-in session';

    /** Refusal of a language choice without the caller's current signed-in session. */
    private const string LANGUAGE_CHOICE_SESSION_REFUSAL = 'Language choice requires your current signed-in session';

    /**
     * Action name of the dispatch running right now, or null outside one.
     *
     * Kept because a frame that hands an answer to the session holder has to name the
     * action being answered, and the command building that frame is three calls deep from
     * where the name was passed in. Threading it through every one of them would put a
     * parameter nothing but the last line reads on a dozen signatures.
     */
    private ?string $currentAction = null;

    /** The identifier lookup, built on first use. */
    private ?DetectionCommands $detectionCommands = null;

    /** The password door and the registration it mints, built on first use. */
    private ?PasswordCommands $passwordCommands = null;

    /** Both halves of the mailed letter, built on first use. */
    private ?MagicLinkCommands $magicLinkCommands = null;

    /** The two submits of a code sent to a phone, built on first use. */
    private ?PhoneCodeCommands $phoneCodeCommands = null;

    /** Both ends of a provider login, built on first use. */
    private ?OAuthCommands $oauthCommands = null;

    /** Enrolling a passkey and signing in with one, built on first use. */
    private ?PasskeyCommands $passkeyCommands = null;

    /** The three submits of a password recovery, built on first use. */
    private ?RecoveryCommands $recoveryCommands = null;

    /** The person's own ways in, added and taken off, built on first use. */
    private ?IdentityCommands $identityCommands = null;

    /** The four steps of changing the account's email, built on first use. */
    private ?EmailChangeCommands $emailChangeCommands = null;

    /** The existing-password change, built on first use. */
    private ?PasswordChangeCommands $passwordChangeCommands = null;

    /** The second factor's commands, built on first use. */
    private ?SecondFactorCommands $secondFactorCommands = null;

    /** Operation-level confirmation commands, built on first use. */
    private ?StepUpCommands $stepUpCommands = null;

    /** A person's own account deletion, built on first use. */
    private ?AccountDeletionCommands $accountDeletionCommands = null;

    /** What follows a rename the person's agent committed, built on first use. */
    private ?UserRenameCommands $userRenameCommands = null;

    /** Profile photo commands, built on first use. */
    private ?ProfilePhotoCommands $profilePhotoCommands = null;

    /** Profile name commands, built on first use. */
    private ?ProfileNameCommands $profileNameCommands = null;

    /** @var ?CronRule Schedule of the expired-hold sweep, or null when this project has no registration */
    private ?CronRule $reservationSweepRule = null;

    /** Schedule of the second-factor removal sweep, armed on start (HIL-494). */
    private ?CronRule $secondFactorResetSweepRule = null;

    /** Schedule rebuilt when its setting changes. */
    private ?CronRule $verificationSweepRule = null;

    /** A full batch means another pass is due on the next tick. */
    private bool $verificationSweepBacklog = false;

    /** Receipt retained only while this verification sweep has more batches. */
    private ?int $verificationSweepReceiptId = null;

    /** Minute in which the schedule setting was last checked. */
    private int $verificationSweepCheckedMinute = -1;

    /**
     * What a library does to a row it shares with another owner: bring it into being, take it away.
     *
     * The default covers the claims made through the seam, and those are the co-owned ones -
     * whatever a project adds beside the framework's own. The two parked-surface collections
     * used to be the framework's example; since HIL-1044 the session holder writes them alone and
     * this library asks for every change by frame. A fact another holder is keeping is not this
     * library's to reword, which is why updating is absent and why a pair is not two writers of
     * one row.
     *
     * The account set is deliberately not among them: its claim is declared in this class's own
     * `OWNS_DB` with creation alone, because an edit of one person is that person's agent's to
     * write (HIL-1404).
     *
     * @return TruthSourceOperations Adding and removing, never updating
     */
    public static function defaultTruthSourceOperations(): TruthSourceOperations
    {
        return TruthSourceOperations::of(TruthSourceOperation::Add, TruthSourceOperation::Remove);
    }

    /**
     * Releases the unfinished local verification attempt; queued handovers finish at their recipients.
     *
     * @throws DatabaseException When receipt finalization cannot resolve its connection
     */
    public function onStop(): void
    {
        $this->finishVerificationSweep();
    }

    /**
     * Arms the second-factor removal and registration-hold sweeps (HIL-494, HIL-1411) and records
     * the passkey domain this installation has none on record for (HIL-2819).
     *
     * Never run rather than just run: removals whose time came while no library held the table
     * are the ones waiting longest, and the first tick carries them out.
     *
     * @throws CronRuleNameException When a sweep rule name does not match framework origin
     * @throws HilosException When the passkey domain cannot be resolved or recorded
     */
    public function onStart(): void
    {
        $rule = new CronRule(
            self::SECOND_FACTOR_RESET_SWEEP_RULE,
            self::SECOND_FACTOR_RESET_SWEEP_CRON,
            CronRuleOrigin::FRAMEWORK,
        );
        $rule->lastRun = 0.0;
        $this->secondFactorResetSweepRule = $rule;
        $this->armReservationSweep();
        $this->ensureStoredWebAuthnRpId();
    }

    /**
     * Records the domain passkeys are registered under, when this environment has none on record.
     *
     * Does nothing in a project without the AUTH feature, which is what brings the table, in a process
     * without a database or an environment, or where this library holds no claim on the record.
     *
     * @throws HilosException When the domain cannot be resolved, or the database refuses the write
     */
    public function ensureStoredWebAuthnRpId(): void
    {
        if (!Hilos::hasFeature(HilosFeature::AUTH) || Hilos::$db === null || Hilos::$env === null
            || !TruthSourceRegistry::hasCreateSource(HilosDbContext::webauthnRps)) {
            return;
        }

        WebAuthnRpIdResolver::ensureStored();
    }

    /**
     * Hands due second-factor removals and reminders to the people's agents, and runs a bounded
     * verification-code sweep, expired registration holds and abandoned moderation checks.
     *
     * @throws HilosException When a lookup, a write, a frame or an announcement fails
     */
    public function onTick(): void
    {
        if ($this->secondFactorResetSweepRule?->shouldRun() === true) {
            JournalReceiptScope::run(
                JournalReceiptData::cron(self::SECOND_FACTOR_RESET_SWEEP_RULE, $this->secondFactorResetSweepRule->expression, $this->getId()),
                fn () => new SecondFactorResetSweeper($this)->sweep(),
            );
        }

        $this->sweepRegistrationReservations();
        $this->sweepVerifications();
        if (Hilos::hasFeature(HilosFeature::PROFILE_PHOTO)) {
            $this->profilePhotoCommands()->sweepChecks();
        }
        if (Hilos::hasFeature(HilosFeature::MODERATION)) {
            $this->profileNameCommands()->sweepChecks();
        }
    }

    /**
     * Starts checking after the accepted row lands; unrelated runtime collections are ignored.
     *
     * @param RtSyncCreatedSignalData $data Runtime creation
     * @param string $source Source identifier (unused)
     * @param string $name Runtime signal name
     * @throws HilosException When the accepted attempt, check or frame fails
     */
    public function onSignalRtSyncCreated(RtSyncCreatedSignalData $data, string $source, string $name): void
    {
        switch ($name) {
            case SignalConstants::RT_SYNC_CREATED:
                if ($data->collectionKey === HilosProfileNameChange::RT_COLLECTION && Hilos::hasFeature(HilosFeature::AUTH)) {
                    $change = Hilos::$rt->hilosProfileNameChanges[$data->stateId];
                    if ($change !== null && $change->requestId === ($data->row[HilosProfileNameChange::requestId] ?? null)) {
                        $this->profileNameCommands()->resumeChange($data->stateId, $change->requestId, HilosProfileNameChange::PHASE_CHECKING);
                    }
                }

                return;
        }
    }

    /**
     * Hands applying to the person only on the holder's transition; wake-up frames cannot repeat it.
     * Unrelated runtime updates are ignored.
     *
     * @param RtSyncUpdatedSignalData $data Runtime phase change
     * @param string $source Source identifier (unused)
     * @param string $name Runtime signal name
     * @throws HilosException When the accepted attempt, guard or owner request fails
     */
    public function onSignalRtSyncUpdated(RtSyncUpdatedSignalData $data, string $source, string $name): void
    {
        switch ($name) {
            case SignalConstants::RT_SYNC_UPDATED:
                if ($data->collectionKey === HilosProfileNameChange::RT_COLLECTION
                    && ($data->row[HilosProfileNameChange::phase] ?? null) === HilosProfileNameChange::PHASE_APPLYING
                    && Hilos::hasFeature(HilosFeature::AUTH)
                ) {
                    $change = Hilos::$rt->hilosProfileNameChanges[$data->stateId];
                    if ($change !== null && $change->requestId === $data->originRequestId) {
                        $this->profileNameCommands()->resumeChange($data->stateId, $change->requestId, HilosProfileNameChange::PHASE_APPLYING);
                    }
                }

                return;
        }
    }

    /**
     * Names the set of the moderation checks this library holds: the checks whose verdicts come
     * to it, which every kind names by its recipient's agent type (HIL-1625).
     *
     * @param string $collection Collection the resolver is asking about, as named in the map
     * @return string This library's agent type for the moderation checks, the base answer otherwise
     */
    public function ownedRtSetKey(string $collection): string
    {
        return $collection === HilosModerationCheck::RT_COLLECTION ? self::AGENT_TYPE : parent::ownedRtSetKey($collection);
    }

    /**
     * The results of the library's account erasure steps are keyed by its full id, the owner their
     * assignment names (HIL-1944); any other set is the base's refusal.
     *
     * @param string $collection Collection whose set claim is being resolved
     * @return string The library's full id for the results, the base's answer otherwise
     */
    public function ownedDbSetKey(string $collection): string
    {
        if ($collection === HilosDbContext::accountOperationResults) {
            return $this->getId();
        }

        return parent::ownedDbSetKey($collection);
    }

    /**
     * The users library's part of an account erasure, carried as its participant step (HIL-1944).
     *
     * Called by the library in its own frame with the assignment the coordinator gave it. Before any
     * work the assignment must be an erasure's, name its account, and that account's personal capture
     * must be recorded; each refusal writes nothing. Inside the step's transaction the codes on the
     * captured addresses are deleted, whatever user id they carry or none, then the codes carrying the
     * person's user id, and their count is recorded as the result in the same transaction, so a failure
     * rolls back both. The addresses never enter the result. A repeated call returns the saved result
     * without deleting again.
     *
     * @param int $assignmentId Assignment the coordinator gave the library
     * @return AccountOperationResult Committed result or the saved outcome of an earlier attempt
     * @throws AccountOperationStepRefusedException When the caller, assignment or current stage refuses new work
     * @throws ValidationException When the assignment is not an erasure's, names no account, or its capture is missing
     * @throws Throwable When storage or the deletion fails, preserving the original failure
     */
    final public function runErasurePart(int $assignmentId): AccountOperationResult
    {
        return AccountOperationParticipantStep::run(
            $assignmentId,
            static function (AccountOperationAssignment $assignment): AccountOperationResultPayload {
                if ($assignment->operation?->kind !== AccountOperationKind::Erasure) {
                    throw new ValidationException('A users library erasure part must belong to an erasure.');
                }
                $userId = $assignment->userId;
                if ($userId === null) {
                    throw new ValidationException('A users library erasure part must name its account.');
                }
                $capture = AccountErasurePersonalCaptureResult::of($assignment->operationId, $userId);
                if ($capture === null) {
                    throw new ValidationException('A users library erasure part waits for the personal capture of its account.');
                }
                $deleted = Hilos::$db->verifications->deleteForIdentifiers($capture->addresses)
                    + Hilos::$db->verifications->deleteForUser($userId);

                return AccountErasureVerificationsResult::payloadOf($deleted);
            },
        );
    }

    /** @return list<CronRule> Current verification, second-factor and registration-hold sweep schedules */
    protected function cronRules(): array
    {
        return array_values(array_filter([
            $this->secondFactorResetSweepRule,
            $this->verificationSweepRule,
            $this->reservationSweepRule,
        ]));
    }

    /**
     * Arms the hold sweep only where AUTH mounts the reservation table (HIL-1411).
     * The first tick handles holds that expired while the library was stopped.
     */
    private function armReservationSweep(): void
    {
        if (!Hilos::hasFeature(HilosFeature::AUTH)) {
            return;
        }

        $rule = new CronRule(
            self::RESERVATION_SWEEP_RULE,
            self::RESERVATION_SWEEP_CRON,
            CronRuleOrigin::FRAMEWORK,
        );
        // Never run rather than just run, which is what a fresh rule claims by default. That
        // default guards a BOOTING DAEMON from firing every rule it holds at once; this is
        // one rule in one agent, and the holds that ran out while nobody held the collection
        // are exactly the ones nobody answered - the browsers waiting on them have been
        // waiting longest, and asking them to wait out the rest of the minute is backwards.
        $rule->lastRun = 0.0;
        $this->reservationSweepRule = $rule;
    }

    /**
     * Frees expired holds and names each owning session to its holder (HIL-1411).
     * Other sessions holding the same address keep their own live reservation.
     *
     * @throws HilosException When the reservation sweep fails
     */
    private function sweepRegistrationReservations(): void
    {
        if ($this->reservationSweepRule?->shouldRun() !== true) {
            return;
        }

        JournalReceiptScope::run(
            JournalReceiptData::cron(self::RESERVATION_SWEEP_RULE, $this->reservationSweepRule->expression, $this->getId()),
            function (): void {
                foreach (new RegistrationReservationSweeper()->sweep() as $freed) {
                    try {
                        $this->sendToAgent(
                            HilosSignalConstants::HILOS_AUTH_REGISTRATION_HOLD_EXPIRED,
                            new AuthRegistrationHoldExpiredSignalData(
                                $freed[ObjectRegistrationReservation::sessionToken],
                                $freed[ObjectRegistrationReservation::identifier],
                            ),
                        );
                    } catch (InvalidArgumentException $failure) {
                        $this->logAgentWarning('Expired registration hold could not be reported: ' . $failure->getMessage());
                    }
                }
            },
        );
    }

    /**
     * Sweeps one batch on schedule, then drains a full batch on subsequent ticks.
     * A changed schedule takes effect at the next minute without restarting the library.
     *
     * @throws HilosException When settings or verification persistence fails
     */
    private function sweepVerifications(): void
    {
        try {
            $minute = intdiv(time(), 60);
            if ($minute !== $this->verificationSweepCheckedMinute) {
                $this->verificationSweepCheckedMinute = $minute;
                $expression = VerificationSweepSettings::sweepCron();
                if ($this->verificationSweepRule === null || $this->verificationSweepRule->expression !== $expression) {
                    $this->verificationSweepRule = new CronRule(
                        self::VERIFICATION_SWEEP_RULE,
                        $expression,
                        CronRuleOrigin::FRAMEWORK,
                    );
                }
            }

            if (!$this->verificationSweepBacklog && $this->verificationSweepRule?->shouldRun() !== true) {
                return;
            }

            if (!$this->verificationSweepBacklog) {
                $this->verificationSweepReceiptId = JournalReceiptScope::start(
                    JournalReceiptData::cron(self::VERIFICATION_SWEEP_RULE, $this->verificationSweepRule->expression, $this->getId()),
                );
            }
            JournalReceiptScope::runPart($this->verificationSweepReceiptId, $this->getId(), function (): void {
                $removed = new VerificationSweeper()->sweep();
                $this->verificationSweepBacklog = $removed === VerificationSweeper::BATCH;
                if ($removed > 0) {
                    $retention = VerificationSweepSettings::retentionSeconds();
                    $this->logAgentInfo("Verification sweep: removed {$removed} spent or expired codes older than {$retention} s");
                }
            });
        } catch (Throwable $failure) {
            $this->verificationSweepBacklog = false;
            throw $failure;
        } finally {
            if (!$this->verificationSweepBacklog) {
                $this->finishVerificationSweep();
            }
        }
    }

    /** @throws DatabaseException When receipt finalization cannot resolve its connection */
    private function finishVerificationSweep(): void
    {
        $receiptId = $this->verificationSweepReceiptId;
        $this->verificationSweepReceiptId = null;
        $this->verificationSweepBacklog = false;
        JournalReceiptScope::finish($receiptId);
    }

    /**
     * Runs one sign-in command and answers the surface that submitted it.
     *
     * The whole of the routing this agent does: a name, the group that owns it, the reply
     * that group produced. A command whose ending is a session does not answer here at all -
     * it hands the answer to the session holder ({@see grantSession()} and its siblings) and
     * returns null, and the dispatcher then sends nothing.
     *
     * @param string $acceptKey Accept key of the connection that submitted
     * @param string $action Owned action name from {@see AGENT_ACTIONS}
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO What the surface is told, or null when the holder answers instead
     * @throws AgentUnknownActionException When the action is not one this library owns
     * @throws InvalidActionPayloadException When the payload does not match the action name
     * @throws ValidationException When the command refuses what was submitted
     * @throws RandomException When issuing a verification code cannot draw from the CSPRNG
     * @throws HilosException When a command exposes database, runtime, or settings failure
     */
    public function onAgentAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        $this->currentAction = $action;
        try {
            return $this->runOwnedAction($acceptKey, $action, $dto);
        } finally {
            $this->currentAction = null;
        }
    }

    /**
     * Handles the frames addressed to this library.
     *
     * An OAuth provider answered, and turning that answer into an account is this library's
     * half of the login ({@see OAuthCommands::completeLogin()}).
     * The throttle verdict is addressed here only to reach the router underneath, which is
     * what holds the parked action waiting on it; the library itself has nothing to do
     * with it.
     *
     * A completion that breaks is answered, not only logged (HIL-1044): a tab is waiting on
     * this login, and an exception that went to the log alone left it waiting for good. It
     * learns the login failed through the session holder, like every other ending of a trip.
     *
     * The person's card hands an administrator's rename here (HIL-1195), and this library hands
     * it on to the person's agent (HIL-1404). The agent's answer comes back here, the news of the
     * rename is told, and the card is answered on the frame it named, a refusal included: a modal
     * is waiting on it.
     *
     * The person's agent answers here for the edits of a way in this library asked of it, too
     * (HIL-1405), and each answer resumes the browser action that asked ({@see resumeAction()}):
     * a refusal fails it, and a write goes on to the command's own continuation. A passkey refusal
     * is the generic word of the ceremony whatever the agent said, as every passkey failure is.
     *
     * The edits of the second factor are answered here the same way (HIL-1406). Before a browser
     * action resumes, what follows the agent's answer whatever it was is done first - a wrong code
     * told to the session holder, the letter of a lock this miss put or of a removal this proof
     * canceled. The sweep's answers mail the person, and the operator's unlock command is answered.
     *
     * A step-up confirmation is recorded by the confirming person's agent (HIL-1407) - on a frame of
     * its own after a password or a code, in the turn that writes a device key's use or a
     * second-factor code - and nothing follows it here: the answer resumes the action with the
     * success ack, or fails it.
     *
     * A deletion the person calls off, and a photo they remove, are written by their agent and
     * resumed here (HIL-1409). An administrator's cancel is answered to the card once the agent
     * has written. A published photo is bound on the agent's answer; that action was already
     * answered when the upload was sent.
     * A moderation verdict comes here for every kind that names this library as its recipient,
     * though no declaration says so: the router reads the recipient off the kind (HIL-1625). It
     * is applied by the command of its kind - the profile photo alone today.
     * Account operation steps erase captured verifications and queue the correlated answer.
     * Code mint requests write the hold and challenge after the code agent's probe; release
     * requests remove only the forgotten browser's hold (HIL-1411).
     *
     * @param AgentSignalData $data Wrapped agent-signal payload
     * @param string $sender Sender in full - source, then agent type, then index, as {@see SignalSource::describe()} spells it
     * @param string $name Routed agent-signal name
     * @throws AgentUnknownSignalException When the name is not one this library declared
     * @throws InvalidAgentSignalPayloadException When the payload is not the one its name promises
     * @throws InvalidArgumentException When the failure frame cannot be named or queued
     * @throws FramePopOrderException When a resumed action leaves the execution frame stack imbalanced
     * @throws HilosException Whatever a project library that takes frames of its own raises on them
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::HILOS_USERS_LIBRARY_ACCOUNT_OPERATION_STEP:
                $ask = $data->data;
                if (!$ask instanceof AccountOperationAskSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AccountOperationAskSignalData::class, $ask);
                }

                $this->sendToAgent(HilosSignalConstants::HILOS_ACCOUNT_OPERATION_ANSWER, AccountOperationAsks::answer(
                    $ask,
                    fn (AccountOperationAssignment $assignment): AccountOperationResult => $this->runErasurePart($assignment->id),
                    $this->getId(),
                ));

                return;

            case HilosSignalConstants::HILOS_PROFILE_NAME_CONTINUE:
                $continuation = $data->data;
                if (!$continuation instanceof ProfileNameContinueSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ProfileNameContinueSignalData::class, $continuation);
                }
                $this->profileNameCommands()->continueChange($continuation);

                return;

            case HilosSignalConstants::HILOS_AUTH_CODE_MINT:
                $mint = $data->data;
                if (!$mint instanceof AuthCodeMintSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthCodeMintSignalData::class, $mint);
                }

                $this->phoneCodeCommands()->mintForSend($mint);

                return;

            case HilosSignalConstants::HILOS_AUTH_REGISTRATION_HOLD_RELEASE:
                $release = $data->data;
                if (!$release instanceof AuthRegistrationHoldReleaseSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AuthRegistrationHoldReleaseSignalData::class, $release);
                }

                new RegistrationReservationService()->release($release->sessionToken);

                return;

            case HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT:
                return;

            case HilosSignalConstants::HILOS_ACCOUNT_DELETION_SET:
                $deletion = $data->data;
                if (!$deletion instanceof AccountDeletionSetSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AccountDeletionSetSignalData::class, $deletion);
                }

                $this->handleDeletionSetRequest($deletion);

                return;

            case HilosSignalConstants::HILOS_USER_ADMIN_CREATE:
                $creation = $data->data;
                if (!$creation instanceof UserAdminCreateSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserAdminCreateSignalData::class, $creation);
                }

                $this->handleAdminCreate($creation, $data->commandAttemptId);

                return;

            case HilosSignalConstants::HILOS_USER_ADMIN_RENAME:
                $rename = $data->data;
                if (!$rename instanceof AdminRenameSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AdminRenameSignalData::class, $rename);
                }
                $this->handleAdminRename($rename);

                return;

            case HilosSignalConstants::HILOS_USER_RENAME_DONE:
                $renamed = $data->data;
                if (!$renamed instanceof UserRenameDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserRenameDoneSignalData::class, $renamed);
                }
                $this->finishRename($renamed);

                return;

            case HilosSignalConstants::HILOS_USER_THEME_PICK_ADOPT_DONE:
            case HilosSignalConstants::HILOS_USER_THEME_PICK_DONE:
                $picked = $data->data;
                if (!$picked instanceof UserThemePickWriteDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserThemePickWriteDoneSignalData::class, $picked);
                }
                $this->resumeAction($picked->ask, $picked->error, static fn () => null);

                return;

            case HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE_DONE:
                $zoneWritten = $data->data;
                if (!$zoneWritten instanceof UserTimeZoneWriteDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserTimeZoneWriteDoneSignalData::class, $zoneWritten);
                }
                $this->resumeAction($zoneWritten->ask, $zoneWritten->error, static fn () => null);

                return;

            case HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE:
                $languageWritten = $data->data;
                if (!$languageWritten instanceof UserLanguageWriteDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserLanguageWriteDoneSignalData::class, $languageWritten);
                }
                $this->resumeAction($languageWritten->ask, $languageWritten->error, static fn () => null);

                return;

            case HilosSignalConstants::HILOS_USER_PASSWORD_REHASH_DONE:
                $rehashed = $data->data;
                if (!$rehashed instanceof UserPasswordRehashDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserPasswordRehashDoneSignalData::class, $rehashed);
                }
                $this->resumeAction(
                    $rehashed->ask,
                    $rehashed->error === AccountMergeAccess::REFUSED_MESSAGE ? null : $rehashed->error,
                    fn () => $this->passwordCommands()->finishLogin($rehashed->ask),
                );

                return;

            case HilosSignalConstants::HILOS_USER_ADDRESS_VERIFY_DONE:
                $verified = $data->data;
                if (!$verified instanceof UserAddressVerifyDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserAddressVerifyDoneSignalData::class, $verified);
                }
                $this->resumeAction(
                    $verified->ask,
                    $verified->error === AccountMergeAccess::REFUSED_MESSAGE ? null : $verified->error,
                    fn () => $this->magicLinkCommands()->finishSignIn($verified->ask),
                );

                return;

            case HilosSignalConstants::HILOS_USER_PASSKEY_USE_DONE:
                $used = $data->data;
                if (!$used instanceof UserPasskeyUseDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserPasskeyUseDoneSignalData::class, $used);
                }
                if ($used->ask->operation === null) {
                    $this->resumeAction(
                        $used->ask,
                        $used->error === null || $used->erasing || $used->error === AccountMergeAccess::REFUSED_MESSAGE
                            ? $used->error : AuthMessages::INVALID_PASSKEY,
                        fn () => $this->passkeyCommands()->finishLogin($used->ask),
                    );

                    return;
                }
                $this->resumeAction(
                    $used->ask,
                    $used->error === null || $used->error === AccountMergeAccess::REFUSED_MESSAGE
                        ? $used->error : StepUpMessages::PASSKEY_NOT_CONFIRMED,
                    static fn () => null,
                );

                return;

            case HilosSignalConstants::HILOS_USER_PASSWORD_RESET_DONE:
                $reset = $data->data;
                if (!$reset instanceof UserPasswordResetDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserPasswordResetDoneSignalData::class, $reset);
                }
                $this->resumeAction(
                    $reset->ask,
                    $reset->error,
                    fn () => $this->recoveryCommands()->finishReset($reset->ask),
                );

                return;

            case HilosSignalConstants::HILOS_USER_IDENTITY_ADD_DONE:
                $added = $data->data;
                if (!$added instanceof UserIdentityAddDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserIdentityAddDoneSignalData::class, $added);
                }
                $this->resumeAction(
                    $added->ask,
                    $added->ask->action === HilosSignalConstants::HILOS_LINK_OAUTH_AFTER_REAUTH && $added->error !== null
                        && $added->error !== AccountMergeAccess::REFUSED_MESSAGE ? AuthMessages::INVALID_LINK : $added->error,
                    fn () => $this->identityCommands()->finishAdd($added->ask),
                );

                return;

            case HilosSignalConstants::HILOS_USER_PASSWORD_CHANGE_DONE:
                $changed = $data->data;
                if (!$changed instanceof UserPasswordChangeDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserPasswordChangeDoneSignalData::class, $changed);
                }
                $this->resumeAction(
                    $changed->ask,
                    $changed->error,
                    fn () => $this->passwordChangeCommands()->finishChange($changed->ask),
                );

                return;

            case HilosSignalConstants::HILOS_USER_EMAIL_CHANGE_DONE:
                $moved = $data->data;
                if (!$moved instanceof UserEmailChangeDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserEmailChangeDoneSignalData::class, $moved);
                }
                $this->resumeAction(
                    $moved->ask,
                    $moved->error,
                    fn () => $this->emailChangeCommands()->finishChange($moved->ask),
                );

                return;

            case HilosSignalConstants::HILOS_USER_IDENTITY_UNLINK_DONE:
                $unlinked = $data->data;
                if (!$unlinked instanceof UserIdentityUnlinkDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserIdentityUnlinkDoneSignalData::class, $unlinked);
                }
                $this->resumeAction(
                    $unlinked->ask,
                    $unlinked->error,
                    fn () => $this->identityCommands()->finishUnlink($unlinked->ask),
                );

                return;

            case HilosSignalConstants::HILOS_USER_SECOND_FACTOR_PROVE_DONE:
                $proven = $data->data;
                if (!$proven instanceof UserSecondFactorProveDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserSecondFactorProveDoneSignalData::class, $proven);
                }
                $this->secondFactorCommands()->afterProof($proven);
                $this->resumeAction(
                    $proven->ask,
                    $proven->error,
                    fn () => $proven->ask->action === HilosSignalConstants::HILOS_STEP_UP_CONFIRM
                        ? null
                        : $this->secondFactorCommands()->finishProof($proven->ask),
                );

                return;

            case HilosSignalConstants::HILOS_USER_SECOND_FACTOR_ENROLL_CONFIRM_DONE:
                $enrolled = $data->data;
                if (!$enrolled instanceof UserSecondFactorEnrollConfirmDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserSecondFactorEnrollConfirmDoneSignalData::class, $enrolled);
                }
                $this->secondFactorCommands()->afterEnrollConfirm($enrolled);
                $this->resumeAction(
                    $enrolled->ask,
                    $enrolled->error,
                    fn () => $this->secondFactorCommands()->finishEnrollConfirm($enrolled),
                );

                return;

            case HilosSignalConstants::HILOS_USER_SECOND_FACTOR_REMOVE_DONE:
                $removed = $data->data;
                if (!$removed instanceof UserSecondFactorRemoveDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserSecondFactorRemoveDoneSignalData::class, $removed);
                }
                $this->secondFactorCommands()->afterRemove($removed);
                $this->resumeAction(
                    $removed->ask,
                    $removed->error,
                    fn () => $this->secondFactorCommands()->finishRemove($removed),
                );

                return;

            case HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_CANCEL_DONE:
                $canceled = $data->data;
                if (!$canceled instanceof UserSecondFactorResetCancelDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserSecondFactorResetCancelDoneSignalData::class, $canceled);
                }
                // A link that canceled nothing named a removal no longer standing; the profile is
                // answered the same either way, as it always was.
                $linkDead = !$canceled->canceled && $canceled->ask->action === HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_CANCEL_LINK;
                $this->resumeAction(
                    $canceled->ask,
                    $canceled->error ?? ($linkDead ? SecondFactorMessages::LINK_DEAD : null),
                    fn () => $this->secondFactorCommands()->finishResetCancel($canceled),
                );

                return;

            case HilosSignalConstants::HILOS_USER_SECOND_FACTOR_WAIT_WRITE_DONE:
                $waitWritten = $data->data;
                if (!$waitWritten instanceof UserSecondFactorWaitWriteDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserSecondFactorWaitWriteDoneSignalData::class, $waitWritten);
                }
                $this->resumeAction(
                    $waitWritten->ask,
                    $waitWritten->error,
                    fn () => $this->secondFactorCommands()->finishWaitWrite($waitWritten->ask),
                );

                return;

            case HilosSignalConstants::HILOS_USER_SECOND_FACTOR_ENROLL_START_DONE:
                $enrollmentStarted = $data->data;
                if (!$enrollmentStarted instanceof UserSecondFactorEnrollStartDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserSecondFactorEnrollStartDoneSignalData::class, $enrollmentStarted);
                }
                $this->resumeAction(
                    $enrollmentStarted->ask,
                    $enrollmentStarted->error,
                    fn () => $this->secondFactorCommands()->finishEnrollStart($enrollmentStarted),
                );

                return;

            case HilosSignalConstants::HILOS_USER_SECOND_FACTOR_CODES_ISSUE_DONE:
                $codesIssued = $data->data;
                if (!$codesIssued instanceof UserSecondFactorCodesIssueDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserSecondFactorCodesIssueDoneSignalData::class, $codesIssued);
                }
                $this->resumeAction(
                    $codesIssued->ask,
                    $codesIssued->error,
                    fn () => $this->secondFactorCommands()->finishCodesIssue($codesIssued),
                );

                return;

            case HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_REQUEST_DONE:
                $resetRequested = $data->data;
                if (!$resetRequested instanceof UserSecondFactorResetRequestDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserSecondFactorResetRequestDoneSignalData::class, $resetRequested);
                }
                $this->resumeAction(
                    $resetRequested->ask,
                    $resetRequested->error,
                    fn () => $this->secondFactorCommands()->finishResetRequest($resetRequested),
                );

                return;

            case HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_DUE_DONE:
                $due = $data->data;
                if (!$due instanceof UserSecondFactorResetDueDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserSecondFactorResetDueDoneSignalData::class, $due);
                }
                $this->secondFactorCommands()->finishResetDue($due);

                return;

            case HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_REMIND_DONE:
                $reminded = $data->data;
                if (!$reminded instanceof UserSecondFactorResetRemindDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserSecondFactorResetRemindDoneSignalData::class, $reminded);
                }
                $this->secondFactorCommands()->finishResetRemind($reminded);

                return;

            case HilosSignalConstants::HILOS_USER_SECOND_FACTOR_UNLOCK_DONE:
                $unlocked = $data->data;
                if (!$unlocked instanceof UserSecondFactorUnlockDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserSecondFactorUnlockDoneSignalData::class, $unlocked);
                }
                $this->finishSecondFactorUnlock($unlocked, $data->commandAttemptId);

                return;

            case HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET_DONE:
                $done = $data->data;
                if (!$done instanceof UserLegalHoldForgetDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserLegalHoldForgetDoneSignalData::class, $done);
                }
                $this->finishLegalHold($done, $data->commandAttemptId);

                return;

            case HilosSignalConstants::HILOS_USER_STEP_UP_RECORD_DONE:
                $recorded = $data->data;
                if (!$recorded instanceof UserStepUpRecordDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserStepUpRecordDoneSignalData::class, $recorded);
                }
                $this->resumeAction($recorded->ask, $recorded->error, static fn () => null);

                return;

            case HilosSignalConstants::HILOS_USER_ACCOUNT_DELETION_CANCEL_DONE:
                $deletionDone = $data->data;
                if (!$deletionDone instanceof UserAccountDeletionCancelDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserAccountDeletionCancelDoneSignalData::class, $deletionDone);
                }
                if ($deletionDone->ask->answerSignal === null) {
                    $this->resumeAction(
                        $deletionDone->ask,
                        $deletionDone->error,
                        function () use ($deletionDone): ?ActionReplyDTO {
                            if ($deletionDone->canceled) {
                                $this->accountDeletionCommands()->publishState($deletionDone->ask->userId);
                            }

                            return null;
                        },
                    );
                } else {
                    $this->finishAdminDeletionCancel($deletionDone);
                }

                return;

            case HilosSignalConstants::HILOS_USER_PHOTO_PUT_DONE:
                $photoPut = $data->data;
                if (!$photoPut instanceof UserPhotoPutDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserPhotoPutDoneSignalData::class, $photoPut);
                }
                $this->profilePhotoCommands()->afterPut($photoPut);

                return;

            case HilosSignalConstants::HILOS_USER_PHOTO_REMOVE_DONE:
                $photoRemoved = $data->data;
                if (!$photoRemoved instanceof UserPhotoRemoveDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserPhotoRemoveDoneSignalData::class, $photoRemoved);
                }
                $this->resumeAction(
                    $photoRemoved->ask,
                    $photoRemoved->error,
                    fn () => $this->profilePhotoCommands()->afterRemove($photoRemoved),
                );

                return;

            case HilosSignalConstants::HILOS_MODERATION_VERDICT:
                $verdict = $data->data;
                if (!$verdict instanceof ModerationVerdictSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ModerationVerdictSignalData::class, $verdict);
                }
                $this->applyModerationVerdict($verdict);

                return;

            case HilosSignalConstants::HILOS_PROFILE_PHOTO_PUBLISHED:
                $published = $data->data;
                if (!$published instanceof FilesPublishedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, FilesPublishedSignalData::class, $published);
                }
                $this->profilePhotoCommands()->published($published);

                return;

            case HilosSignalConstants::HILOS_OAUTH_LOGIN_READY:
                $ready = $data->data;
                if (!$ready instanceof OAuthLoginReadySignalData) {
                    throw new InvalidAgentSignalPayloadException($name, OAuthLoginReadySignalData::class, $ready);
                }
                $this->handleOAuthLoginReady($ready);

                return;

            default:
                throw new AgentUnknownSignalException($name);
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
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        if ($data->command === CliCommands::USER_TEST_CREATE) {
            $this->handleTestUserCreateCommand($data);

            return;
        }

        if ($data->command === CliCommands::LEGAL_TEST_HOLD) {
            $this->handleLegalHoldCommand($data);

            return;
        }

        if ($data->command === CliCommands::VERIFICATION_TEST_SWEEP) {
            $this->handleVerificationSweepCommand($data);

            return;
        }

        if ($data->command === CliCommands::VERIFICATION_TEST_END_PAUSE) {
            $this->handleVerificationEndPauseCommand($data);

            return;
        }

        if ($data->command === CliCommands::SECOND_FACTOR_UNLOCK) {
            $this->handleSecondFactorUnlockCommand($data);

            return;
        }

        $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown command: {$data->command}"));
    }

    /**
     * @param CommandRequestDTO $data Fixture account request
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function handleTestUserCreateCommand(CommandRequestDTO $data): void
    {
        $email = $data->payload[TestUserCommandConstants::FIELD_EMAIL] ?? null;
        $passwordHash = $data->payload[TestUserCommandConstants::FIELD_PASSWORD_HASH] ?? null;
        $themePick = $data->payload[TestUserCommandConstants::FIELD_THEME_PICK] ?? null;
        $phone = $data->payload[TestUserCommandConstants::FIELD_PHONE] ?? null;
        $languageCode = $data->payload[TestUserCommandConstants::FIELD_LANGUAGE_CODE] ?? null;
        $localeCode = $data->payload[TestUserCommandConstants::FIELD_LOCALE_CODE] ?? null;
        if (!is_string($email)
            || !array_key_exists(TestUserCommandConstants::FIELD_PASSWORD_HASH, $data->payload)
            || ($passwordHash !== null && !is_string($passwordHash))
            || !array_key_exists(TestUserCommandConstants::FIELD_THEME_PICK, $data->payload)
            || ($themePick !== null && !is_string($themePick))
            || ($phone !== null && !is_string($phone))
            || ($languageCode !== null && (!is_string($languageCode) || $languageCode === ''))
            || ($localeCode !== null && (!is_string($localeCode) || $localeCode === ''))
            || ($localeCode !== null && $languageCode === null)) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Invalid fixture user payload'));

            return;
        }

        $email = strtolower(trim($email));
        try {
            $userId = new TestUserCommands($this)->create(
                $email,
                $passwordHash,
                $themePick,
                $phone,
                $languageCode,
                $localeCode,
            );
            $displayName = Hilos::$db->users[$userId]->name;
        } catch (WiringRefusal $refusal) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Cannot read fixture data here: ' . $refusal->getMessage()));

            return;
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            TestUserCommandConstants::FIELD_USER_ID => $userId,
            TestUserCommandConstants::FIELD_EMAIL => $email,
            TestUserCommandConstants::FIELD_NAME => $displayName,
        ]));
    }

    /**
     * Validates the test hold and parks its command until the personal owner answers.
     *
     * @param CommandRequestDTO $data Command request carrying user id, document and revision id
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function handleLegalHoldCommand(CommandRequestDTO $data): void
    {
        $rawUserId = $data->payload[LegalHoldCommandConstants::FIELD_USER_ID] ?? null;
        $userId = is_int($rawUserId) ? $rawUserId : (is_numeric($rawUserId) ? (int)$rawUserId : 0);
        $documentKey = $data->payload[LegalHoldCommandConstants::FIELD_DOCUMENT] ?? null;
        $revisionId = $data->payload[LegalHoldCommandConstants::FIELD_REVISION_ID] ?? null;

        if (!is_string($documentKey) || !is_string($revisionId)) {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                'Legal hold requires document and revision id as strings',
            ));

            return;
        }

        try {
            $this->legalAcceptanceCommands()->beginHold($userId, $documentKey, $revisionId, $data->correlationId, $data->commandAttemptId);
        } catch (Throwable $e) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $e->getMessage()));
        }
    }

    /**
     * Prepares the whole hold result in one local read transaction after the owner's removal.
     *
     * @param UserLegalHoldForgetDoneSignalData $done Removal outcome carrying the original command
     * @param ?string $attemptId Master-issued parking identity for this continuation
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function finishLegalHold(UserLegalHoldForgetDoneSignalData $done, ?string $attemptId): void
    {
        if ($done->error !== null) {
            $this->replyToCommand(CommandReplyDTO::error($done->request->correlationId, $done->errorDetail ?? $done->error)->forAttempt($attemptId));

            return;
        }

        try {
            $acceptanceEntity = Hilos::$db->getMountedEntities()[HilosDbContext::legalAcceptances];
            $reply = Database::transaction($acceptanceEntity::getDatabaseName(), function () use ($done): CommandReplyDTO {
                $document = LegalDocument::from($done->request->document);
                LegalCatalogResolver::revision($document, $done->request->revisionId);
                $acceptedRevisionIds = [];
                foreach (Hilos::$db->legalAcceptances->ofUser($done->request->userId) as $acceptance) {
                    if ($acceptance->document === $document->value) {
                        $acceptedRevisionIds[] = $acceptance->revisionId;
                    }
                }
                if (LegalStandingResolver::standingOf($document, $acceptedRevisionIds, LegalStandingResolver::today())->held?->id
                    !== $done->request->revisionId) {
                    throw new ValidationException('Legal hold overlapped another command; please retry');
                }

                AccountStandingResolver::forget($done->request->userId);
                Database::onRollback(static fn () => AccountStandingResolver::forget($done->request->userId));
                $frozen = AccountStandingResolver::isFrozen($done->request->userId);
                $standing = $this->legalAcceptanceCommands()->finishHold(
                    $done->request->userId,
                    $done->request->document,
                    $done->request->revisionId,
                );

                return CommandReplyDTO::ok($done->request->correlationId, [
                    LegalHoldCommandConstants::FIELD_USER_ID => $done->request->userId,
                    LegalHoldCommandConstants::FIELD_DOCUMENT => $standing->document->value,
                    LegalHoldCommandConstants::FIELD_REVISION_ID => $done->request->revisionId,
                    LegalHoldCommandConstants::FIELD_STANDING => $standing->standing->value,
                    LegalHoldCommandConstants::FIELD_DEADLINE => $standing->deadline,
                    LegalHoldCommandConstants::FIELD_FROZEN => $frozen,
                ]);
            });
        } catch (WiringRefusal $refusal) {
            $this->replyToCommand(CommandReplyDTO::error($done->request->correlationId, $refusal->getMessage())->forAttempt($attemptId));

            return;
        } catch (Throwable $e) {
            $this->replyToCommand(CommandReplyDTO::error($done->request->correlationId, $e->getMessage())->forAttempt($attemptId));

            return;
        }

        $this->replyToCommand($reply->forAttempt($attemptId));
    }

    /**
     * Runs {@see CliCommands::SECOND_FACTOR_UNLOCK} and has the person's agent lift the lock (HIL-1285, HIL-1406).
     *
     * The id is read here, and a person who does not exist is refused by name, as before; one who
     * was erased or folded into someone else is refused in the words of
     * {@see AddressablePerson::require()}. Then the person's agent lifts the lock with its step, the
     * miss count and its window, and the parked socket is answered on its answer
     * ({@see finishSecondFactorUnlock()}). One without a lock is not an error - the count is cleared
     * all the same. Every way out answers the socket exactly once: the operator's terminal is
     * parked on it.
     *
     * @param CommandRequestDTO $data Command request carrying the person id
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function handleSecondFactorUnlockCommand(CommandRequestDTO $data): void
    {
        $rawUserId = $data->payload[SecondFactorUnlockCommandConstants::FIELD_USER_ID] ?? null;
        $userId = is_int($rawUserId) || (is_string($rawUserId) && ctype_digit($rawUserId)) ? (int)$rawUserId : null;
        if ($userId === null || $userId <= 0) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Second-factor unlock requires a positive user id'));

            return;
        }

        try {
            $known = isset(Hilos::$db->users[$userId]);
        } catch (WiringRefusal $refusal) {
            // Named apart, though answered the same way: the operator's terminal is parked on
            // the one reply, and a missing read of the people is a wiring fault, not their absence.
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Cannot read the people here: ' . $refusal->getMessage()));

            return;
        } catch (Throwable $e) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $e->getMessage()));

            return;
        }

        if (!$known) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "No user #{$userId}"));

            return;
        }

        try {
            AddressablePerson::require($userId);
            $this->sendToAgent(
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_UNLOCK,
                new UserSecondFactorUnlockSignalData(
                    $userId,
                    HilosSignalConstants::HILOS_USER_SECOND_FACTOR_UNLOCK_DONE,
                    $data->correlationId,
                ),
                $data->commandAttemptId,
            );
        } catch (Throwable $e) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $e->getMessage()));
        }
    }

    /**
     * Answers the parked unlock command from the person's agent's answer (HIL-1406).
     *
     * The fields are the ones the command always answered with; a refusal of the agent is the
     * command's error, its detail when it held one back.
     *
     * @param UserSecondFactorUnlockDoneSignalData $done The agent's answer, carrying the command back
     * @param ?string $attemptId Master-issued parking identity for this continuation
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function finishSecondFactorUnlock(UserSecondFactorUnlockDoneSignalData $done, ?string $attemptId): void
    {
        if ($done->error !== null) {
            $this->replyToCommand(CommandReplyDTO::error($done->request->correlationId, $done->errorDetail ?? $done->error)->forAttempt($attemptId));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($done->request->correlationId, [
            SecondFactorUnlockCommandConstants::FIELD_USER_ID => $done->request->userId,
            SecondFactorUnlockCommandConstants::FIELD_WAS_LOCKED => $done->lockedUntil !== null,
            SecondFactorUnlockCommandConstants::FIELD_LOCKED_UNTIL => $done->lockedUntil,
        ])->forAttempt($attemptId));
    }

    /**
     * Ages one address and sweeps once for the test-only command.
     *
     * @param CommandRequestDTO $data Command request carrying a non-empty identifier
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function handleVerificationSweepCommand(CommandRequestDTO $data): void
    {
        $identifier = $data->payload[VerificationSweepCommandConstants::FIELD_IDENTIFIER] ?? null;
        if (!is_string($identifier) || trim($identifier) === '') {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                'Verification sweep requires a non-empty identifier',
            ));

            return;
        }

        try {
            $sweeper = new VerificationSweeper();
            $sweeper->age($identifier);
            $removed = $sweeper->sweep();
            $kept = $sweeper->countFor($identifier);
        } catch (Throwable $e) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $e->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            VerificationSweepCommandConstants::FIELD_IDENTIFIER => $identifier,
            VerificationSweepCommandConstants::FIELD_REMOVED => $removed,
            VerificationSweepCommandConstants::FIELD_KEPT => $kept,
        ]));
    }

    /**
     * Ages one address past the resend cooldown and moves this browser's line to now.
     *
     * @param CommandRequestDTO $data Address and session cookie token from the test command
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function handleVerificationEndPauseCommand(CommandRequestDTO $data): void
    {
        $address = $data->payload[VerificationEndPauseCommandConstants::FIELD_ADDRESS] ?? null;
        $sessionToken = $data->payload[VerificationEndPauseCommandConstants::FIELD_SESSION_TOKEN] ?? null;
        if (!is_string($address) || trim($address) === '' || !is_string($sessionToken) || trim($sessionToken) === '') {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Address and session token are required'));

            return;
        }

        try {
            $collection = Hilos::$db?->getObjectCollection(HilosDbContext::verifications);
            if (!$collection instanceof ObjectUserVerifications) {
                throw new LogicException('Verifications collection is unavailable');
            }
            $cooldown = Hilos::$env[EnvConstants::HILOS_VERIFICATION_RESEND_COOLDOWN_SEC]->int();
            $aged = $collection->backdateIdentifier($address, TimeHelper::nowMs() - ($cooldown + 1) * TimeConstants::MS_PER_SECOND);

            $attempts = Hilos::$rt?->hilosCodeSendAttempts;
            $line = $attempts === null ? null : $attempts[ProtectedModeRuntime::hashSessionToken($sessionToken)];
            if ($line !== null) {
                $this->sendToAgent(
                    HilosSignalConstants::HILOS_CODE_SEND_STEP,
                    CodeSendStepSignalData::stamp($line->ticket, null, $line->reason, TimeHelper::nowMs(), $line->expiresAt),
                );
            }
        } catch (WiringRefusal $refusal) {
            $this->logAgentError('Verification end-pause is not wired: ' . $refusal->getMessage());
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Verification end-pause is not wired'));

            return;
        } catch (Throwable $e) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $e->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            VerificationEndPauseCommandConstants::FIELD_ADDRESS => $address,
            VerificationEndPauseCommandConstants::FIELD_AGED => $aged,
        ]));
    }

    /**
     * @param OAuthLoginReadySignalData $ready Provider login to complete or report as failed
     * @throws InvalidArgumentException When the failure frame cannot be named or queued
     */
    private function handleOAuthLoginReady(OAuthLoginReadySignalData $ready): void
    {
        try {
            $this->oauthCommands()->completeLogin($ready);
        } catch (WiringRefusal $refusal) {
            // Told apart from an ordinary failure: nothing about this login is wrong, the process
            // is not wired to what it reads, and every login will fail the same way until it is.
            // The tab is still answered - it cannot be raised to.
            $this->logAgentError("OAuth login completion is not wired in this process: {$refusal->getMessage()}");
            $this->reportOAuthLoginFailed($ready);
        } catch (Throwable $e) {
            $this->logAgentError("OAuth login completion failed for {$ready->acceptKey}: " . $e->getMessage());
            $this->reportOAuthLoginFailed($ready);
        }
    }

    /**
     * Tells the session holder a provider sign-in ended in a failure here (HIL-1044).
     *
     * @param OAuthLoginReadySignalData $ready The answer whose completion failed
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    private function reportOAuthLoginFailed(OAuthLoginReadySignalData $ready): void
    {
        $this->sendToAgent(
            HilosSignalConstants::HILOS_OAUTH_TRIP_ENDED,
            new OAuthTripEndedSignalData(
                $ready->tripKeyHash,
                $ready->acceptKey,
                $ready->provider,
                OAuthResultSignalData::REASON_LOGIN_FAILED,
            ),
        );
    }

    /**
     * Returns the methods this project is willing to offer for an identifier.
     *
     * Public because the command groups are separate classes and PHP has no visibility
     * between a class and its own collaborators; the same note covers everything below
     * that a group calls. Nothing outside {@see AbstractLibraryCommands} is meant to.
     *
     * Built for every lookup and not once on start: the set is what an administrator switched
     * on (HIL-427), read from settings every process holds locally, so a detector held from
     * the start would go on naming the methods this process started with until the daemon
     * restarted.
     *
     * @return IdentifierDetector Detector over the installation's enabled method keys, as set now
     * @throws DatabaseException When the stored method setting cannot be read
     * @throws SettingException When the method setting's catalog entry or stored value is invalid
     */
    public function authMethods(): IdentifierDetector
    {
        return new IdentifierDetector(EnabledAuthMethods::keys());
    }

    /**
     * Returns the project's OAuth wiring, or null when it signs nobody in through a provider.
     *
     * @return ?OAuthService Service the project's providers are configured on, or null when it has none
     * @throws HilosException When the provider registry cannot be built
     */
    public function oauthService(): ?OAuthService
    {
        return $this->buildOAuthService();
    }

    /** @return LegalAcceptanceCommands Shared write entry for registration and re-consent */
    public function legalAcceptanceCommands(): LegalAcceptanceCommands
    {
        return new LegalAcceptanceCommands($this);
    }

    /**
     * Refuses an administrator's deletion of an account that is missing, is an administrator, or
     * was merged into another one.
     *
     * What the framework checks on its own tables, in that order: the `hilos_user` row, then the
     * merge table (HIL-1199) - a folded account's deletion is the account it became's to ask for.
     * A project with a refusal of its own overrides this and calls the parent first.
     *
     * @param int $userId Account an administrator wants to schedule for deletion
     * @throws ItemNotFoundForUpdateException When the account does not exist
     * @throws ValidationException When the account is an administrator, or was merged into another one
     * @throws HilosException When the account cannot be read
     */
    protected function assertAdministratorMayDelete(int $userId): void
    {
        $user = Hilos::$db->users[$userId] ?? null;
        if ($user === null) {
            throw new ItemNotFoundForUpdateException("No such user: {$userId}");
        }
        if ($user->admin === true) {
            throw new ValidationException('Remove the admin rights first');
        }
        if (isset(Hilos::$db->userMerges[$userId])) {
            throw new ValidationException(AbstractSessionsLibraryAgent::MERGED_ACCOUNT_REFUSED_MESSAGE);
        }
    }

    /**
     * Requires a live confirmation before a project-owned protected action runs.
     *
     * @param string $acceptKey Accept key of the connection that submitted
     * @param string $operation Protected operation key
     * @throws ValidationException When impersonation is active or confirmation is absent or expired
     * @throws HilosException When the acting session, settings, proofs, or confirmation cannot be read
     */
    protected function requireStepUp(string $acceptKey, string $operation): void
    {
        $this->stepUpCommands()->require($acceptKey, $operation);
    }

    /**
     * Asks the session holder to sign one session in, and hands it the answer to give.
     *
     * The ending of every ceremony that proves who somebody is against an account that
     * already exists: a password, a phone code on a known number, a clicked link on a
     * taken address, a passkey. The library got as far as "this is user N" and stops
     * there - the session, its rotated token and its live sockets belong to the holder.
     *
     * The answer goes WITH the request rather than out from here (HIL-622). Both halves
     * arrive at the browser as frames, and the surface closes on the identity coming up;
     * an "you are in" sent from this side would race the currentUser it announces, and on
     * a loaded box would win about as often as not.
     *
     * @param ActingSession $acting Browser that proved the credential
     * @param int $userId Account it proved itself to be
     * @param ?string $ack Mark to show on the session's sockets (a {@see SessionAck} value), or null for none
     * @param ?AuthFlowOutcome $outcome Where the surface goes next, answered by the holder
     * @param ?string $tripKeyHash Hash of the key of the provider sign-in this grant ends, or null for every other
     *     ceremony (HIL-1044)
     * @param bool $secondFactorProven Whether the second factor was just shown, so the holder does not ask for it
     *     again (HIL-494); every first proof leaves it false and meets the holder's second-factor gate
     * @param bool $trustDevice Whether the person asked not to be asked again on this browser (HIL-494)
     * @param ?string $provenBy Step-up method just proved, or null when it cannot credit an operation
     * @throws InvalidArgumentException When the frame cannot be named or queued
     * @throws HilosException When the saved merge reservation cannot be read or refuses sign-in
     * @throws JsonException When a saved merge result cannot be decoded
     */
    public function grantSession(
        ActingSession $acting,
        int $userId,
        ?string $ack = null,
        ?AuthFlowOutcome $outcome = null,
        ?string $tripKeyHash = null,
        bool $secondFactorProven = false,
        bool $trustDevice = false,
        ?string $provenBy = null,
    ): void {
        AccountMergeAccess::requireSignIn($userId);
        $this->handOff(
            HilosSignalConstants::HILOS_AUTH_SESSION_GRANT,
            new AuthSessionGrantSignalData(
                $acting->sessionToken,
                $userId,
                $acting->acceptKey,
                $this->currentActionRequestId(),
                $this->currentAction,
                $outcome?->toArray(),
                $ack,
                $tripKeyHash,
                $secondFactorProven,
                $trustDevice,
                $provenBy,
            ),
        );
    }

    /**
     * Tells the session holder a registration has landed, naming the winner and the losers.
     *
     * One frame for the whole ending because the holder does it in one order and the
     * order is the mechanism: mark the sockets, raise the winner's session, drop its wait,
     * then tell the browsers that were racing the same identifier that it is taken.
     *
     * @param ActingSession $acting Browser whose proof created the account
     * @param string $identifier Normalized identifier that was confirmed
     * @param int $userId Account the confirmation created
     * @param list<string> $losingSessionTokens Sessions whose hold on the identifier is dropped
     * @param ?AuthFlowOutcome $outcome Where the winner's surface goes next, answered by the holder
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    public function announceRegistrationLanded(
        ActingSession $acting,
        string $identifier,
        int $userId,
        array $losingSessionTokens,
        ?AuthFlowOutcome $outcome = null,
    ): void {
        $this->handOff(
            HilosSignalConstants::HILOS_AUTH_REGISTRATION_LANDED,
            new AuthRegistrationLandedSignalData(
                $identifier,
                $userId,
                $acting->sessionToken,
                $acting->acceptKey,
                $losingSessionTokens,
                $this->currentActionRequestId(),
                $this->currentAction,
                $outcome?->toArray(),
            ),
        );
    }

    /**
     * Tells the session holder that one session may now set a password for an address.
     *
     * The grant is a fact about the BROWSER, not about the socket that proved the code,
     * so the holder is the one that can act on it: it moves the session's other tabs onto
     * the password step, and nobody in them submitted anything to be answered.
     *
     * @param ActingSession $acting Browser that proved the recovery code
     * @param string $identifier Normalized address being recovered
     * @param ?AuthFlowOutcome $outcome Where the submitting surface goes next, answered by the holder
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    public function announceRecoveryGranted(
        ActingSession $acting,
        string $identifier,
        ?AuthFlowOutcome $outcome = null,
    ): void {
        $this->handOff(
            HilosSignalConstants::HILOS_AUTH_RECOVERY_GRANTED,
            new AuthRecoveryGrantedSignalData(
                $identifier,
                $acting->sessionToken,
                $acting->acceptKey,
                [],
                $this->currentActionRequestId(),
                $this->currentAction,
                $outcome?->toArray(),
            ),
        );
    }

    /**
     * Tells the session holder that one browser proved the address it is registering.
     *
     * The registration counterpart of {@see announceRecoveryGranted()} (HIL-825), and it
     * carries no account because there is none yet: the proof is a fact about the BROWSER,
     * so the holder is the one that can act on it. It moves the session's other tabs onto
     * the password step and answers the submitting one last.
     *
     * @param ActingSession $acting Browser that proved the registration code
     * @param string $identifier Normalized address that was proved
     * @param ?AuthFlowOutcome $outcome Where the submitting surface goes next, answered by the holder
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    public function announceRegistrationProven(
        ActingSession $acting,
        string $identifier,
        ?AuthFlowOutcome $outcome = null,
    ): void {
        $this->handOff(
            HilosSignalConstants::HILOS_AUTH_REGISTRATION_PROVEN,
            new AuthRegistrationProvenSignalData(
                $identifier,
                $acting->sessionToken,
                $acting->acceptKey,
                [],
                $this->currentActionRequestId(),
                $this->currentAction,
                $outcome?->toArray(),
            ),
        );
    }

    /**
     * Tells the session holder a recovery finished: the secret is written, take the account back.
     *
     * What the holder then does is the point of resetting a password at all - it signs
     * this browser in, settles the tabs that were waiting on the address, and logs every
     * OTHER session of the account out. A reset happens when access has leaked, so it
     * ends with one live session and not with one more.
     *
     * @param ActingSession $acting Browser that saved the new password
     * @param int $userId Account whose password was saved
     * @param string $identifier Normalized address whose recovery this was
     * @param ?AuthFlowOutcome $outcome Where the surface goes next, answered by the holder
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    public function announcePasswordChanged(
        ActingSession $acting,
        int $userId,
        string $identifier,
        ?AuthFlowOutcome $outcome = null,
    ): void {
        $this->handOff(
            HilosSignalConstants::HILOS_AUTH_PASSWORD_CHANGED,
            new AuthPasswordChangedSignalData(
                $userId,
                $acting->sessionToken,
                $acting->acceptKey,
                $identifier,
                $this->currentActionRequestId(),
                $this->currentAction,
                $outcome?->toArray(),
            ),
        );
    }

    /**
     * Tells the session holder one browser canceled the registration it was on.
     *
     * The holder forgets the wait - the parked sockets and the durable memory alike - so
     * this session's tabs go back to the identifier field together. The hold on the address
     * is already gone by then, and dropping it is this library's own move rather than the
     * holder's: the reservations are declared here and written nowhere else (HIL-829).
     * What a person who leaves in SILENCE keeps is that same hold, which is why walking
     * away sends no frame at all and this one means "it was pressed".
     *
     * @param ActingSession $acting Browser canceling its registration
     * @param ?AuthFlowOutcome $outcome Where the surface goes next, answered by the holder
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    public function announceRegistrationCanceled(
        ActingSession $acting,
        ?AuthFlowOutcome $outcome = null,
    ): void {
        $this->handOff(
            HilosSignalConstants::HILOS_AUTH_REGISTRATION_CANCELED,
            new AuthRegistrationCanceledSignalData(
                $acting->sessionToken,
                $acting->acceptKey,
                $this->currentActionRequestId(),
                $this->currentAction,
                $outcome?->toArray(),
            ),
        );
    }

    /**
     * Tells the session holder which address one browser is now waiting to confirm.
     *
     * Sent beside every park, and it is not a hand-off: the browser that submitted is
     * answered by the library itself, here and now, because the answer never stood on the
     * parked row. What the row is for is the OTHER tabs of that session, which a converge
     * reaches through it, and those are the holder's.
     *
     * It exists for the one case parking cannot serve alone (HIL-685): the row is already
     * there and points at another address. Editing this collection belongs to its one full
     * truth source, so the library adds what is missing and says the rest in this frame.
     *
     * @param ActingSession $acting Browser being parked
     * @param string $identifier Normalized identifier it waits on now
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    public function announceRegistrationWaitMoved(ActingSession $acting, string $identifier): void
    {
        $this->sendToAgent(
            HilosSignalConstants::HILOS_AUTH_REGISTRATION_WAIT_MOVED,
            new AuthRegistrationWaitMovedSignalData($acting->acceptKey, $identifier, $acting->sessionToken),
        );
    }

    /**
     * Tells the session holder that one session's registration hold now stands on another address (HIL-2560).
     *
     * Taking the hold has already evicted the session's older one, silently. The tabs still
     * standing on the older address are the holder's to send back to the address field, and
     * the connection that took the hold is named so it is not told twice: its own action reply
     * answers it. Sent by the number and the sign-in link; a password registration says the
     * same thing through {@see announceRegistrationWaitMoved()}.
     *
     * @param string $sessionToken Session token whose hold moved
     * @param string $identifier Normalized identifier the hold stands on now
     * @param string $initiatorAcceptKey Accept key of the connection that took the hold
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    public function announceRegistrationHoldMoved(string $sessionToken, string $identifier, string $initiatorAcceptKey): void
    {
        $this->sendToAgent(
            HilosSignalConstants::HILOS_AUTH_REGISTRATION_HOLD_MOVED,
            new AuthRegistrationHoldMovedSignalData($sessionToken, $identifier, $initiatorAcceptKey),
        );
    }

    /**
     * Tells the session holder which address one browser is now recovering.
     *
     * The recovery twin of {@see announceRegistrationWaitMoved()}, and it carries one
     * consequence more: re-pointing a recovery waiter drops the grant on it, so a second
     * code asked for from the same tab cannot open the password step of the address the
     * person just left. Not a hand-off either - the library answers the send itself.
     *
     * @param ActingSession $acting Browser being parked
     * @param string $identifier Normalized address it recovers now
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    public function announceRecoveryWaitMoved(ActingSession $acting, string $identifier): void
    {
        $this->sendToAgent(
            HilosSignalConstants::HILOS_AUTH_RECOVERY_WAIT_MOVED,
            new AuthRecoveryWaitMovedSignalData($acting->acceptKey, $identifier, $acting->sessionToken),
        );
    }

    /**
     * Asks the session holder to count a wrong second-factor code against this browser's wait (HIL-494).
     *
     * Not a hand-off: the submit is answered here, with the refusal the command throws after
     * this frame is queued.
     *
     * @param ActingSession $acting Browser that sent the code
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    public function announceSecondFactorMissed(ActingSession $acting): void
    {
        $this->sendToAgent(
            HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_MISSED,
            new AuthSecondFactorMissedSignalData($acting->sessionToken),
        );
    }

    /**
     * Tells the session holder the enrolment on the way in is confirmed (HIL-494).
     *
     * @param ActingSession $acting Browser that enrolled
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    public function announceSecondFactorSetupProven(ActingSession $acting): void
    {
        $this->sendToAgent(
            HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_SETUP_PROVEN,
            new AuthSecondFactorSetupProvenSignalData($acting->sessionToken),
        );
    }

    /**
     * Tells the session holder a person's second factor is gone (HIL-494).
     *
     * @param int $userId Person whose factor is gone
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    public function announceSecondFactorOff(int $userId): void
    {
        $this->sendToAgent(HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_OFF, new AuthSecondFactorOffSignalData($userId));
    }

    /**
     * Fans the password-updated signal to every socket the person has open.
     *
     * Every tab, not only the one that saved: a change moves nothing the other tabs can see,
     * and any of them may show the confirmation.
     *
     * @param int $userId Account whose secret changed
     * @param string $mode Whether the password was added or changed, a {@see ProfilePasswordUpdatedSignalData} mode
     * @throws InvalidArgumentException When the signal cannot be named or queued
     */
    public function announcePasswordUpdated(int $userId, string $mode): void
    {
        foreach (Hilos::$rt?->sessionConnectionsSource()?->findByUser($userId) ?? [] as $connection) {
            $this->sendToUser(
                HilosSignalConstants::PROFILE_PASSWORD_UPDATED,
                $connection->acceptKey,
                new ProfilePasswordUpdatedSignalData($mode),
            );
        }
    }

    /**
     * Asks the session holder to end the person's other ordinary sessions (HIL-300).
     * The holder processes this frame independently of the answer to the password action: that
     * answer is the dispatcher's, or - when a code proved the change - the holder's own, handed
     * over by the frame that ends the flow and so sent after this one (HIL-1182).
     *
     * @param ActingSession $acting Person and acting session to preserve
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    public function announceOtherSessionsEnd(ActingSession $acting): void
    {
        $this->sendToAgent(
            HilosSignalConstants::HILOS_AUTH_OTHER_SESSIONS_END,
            new AuthOtherSessionsEndSignalData($acting->userId, $acting->sessionToken),
        );
    }

    /**
     * Tells the session holder how far a profile window of this browser has got, and hands it the
     * answer (HIL-1182).
     *
     * The step is a fact about the SESSION, not about the tab that submitted it: every tab of the
     * browser opens the window on it, and a reloaded one does too. So the holder writes it, tells
     * those tabs, and answers this one last - the counterpart of {@see announceRecoveryGranted()}
     * for a person who is already signed in. A null step ends the flow and takes the record away.
     *
     * @param ActingSession $acting Browser and person the step was run for
     * @param string $operation Operation key of the window
     * @param ?string $step Step reached ({@see HilosProfileFlow}'s STEP_* constants), or null when the flow is over
     * @param ?string $address The account's address the proof stands on, or null when the flow is over
     * @param ?string $target New email on STEP_NEW_SENT, added address or number on STEP_PHONE_SENT or STEP_EMAIL_SENT, null otherwise
     * @param ?int $expiresAt Epoch milliseconds the code of the proof dies at, or null when the flow is over
     * @param ?ActionReplyDTO $reply Answer to return after the holder publishes the step
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    public function announceProfileFlowStep(
        ActingSession $acting,
        string $operation,
        ?string $step,
        ?string $address = null,
        ?string $target = null,
        ?int $expiresAt = null,
        ?ActionReplyDTO $reply = null,
    ): void {
        $this->handOff(
            HilosSignalConstants::HILOS_PROFILE_FLOW_STEP,
            new ProfileFlowStepSignalData(
                $acting->sessionToken,
                $acting->userId,
                $operation,
                $step,
                $address,
                $target,
                $expiresAt,
                $acting->acceptKey,
                $this->currentActionRequestId(),
                $this->currentAction,
                $reply?->toArray(),
            ),
        );
    }

    /**
     * Asks the session holder to let this browser's second-factor wait go, and hands it the answer (HIL-494).
     *
     * @param ActingSession $acting Browser whose wait ends
     * @param ?AuthFlowOutcome $outcome Answer to the submit, or null for the address field
     * @param ?string $code Why the other tabs go back (an AuthFlowOutcome::CODE_* value), or null
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    public function announceSecondFactorCanceled(
        ActingSession $acting,
        ?AuthFlowOutcome $outcome = null,
        ?string $code = null,
    ): void {
        $this->handOff(
            HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_CANCEL,
            new AuthSecondFactorCancelSignalData(
                $acting->sessionToken,
                $acting->acceptKey,
                $this->currentActionRequestId(),
                $this->currentAction,
                $outcome?->toArray(),
                $code,
            ),
        );
    }

    /**
     * Creates one person row in the framework's `hilos_user` table.
     *
     * Called inside the landing transaction, and {@see afterUserCreated()} after it commits:
     * the row and the identity that makes it reachable stand or fall together, while what a
     * project writes ABOUT a new member is news and must not be rolled back into existence.
     *
     * Not final: the framework's test stands replace it with a table of their own to look inside
     * the landing transaction. A project has nothing to override here - the columns a subclass of
     * the person adds must be insertable ({@see EntitySchemaAxis::COLUMN_NOT_INSERTABLE}).
     *
     * @param string $displayName Name to show for the new account
     * @param ?string $themePick Guest browser's theme choice, or null when they never picked
     * @param ?int $languageId Stored language ID; null when not chosen
     * @param ?int $localeId Stored regional dialect ID; null when not chosen
     * @return int Durable id of the created user
     * @throws EmptyValueException When the display name is empty
     * @throws ValidationException When the theme choice is outside the theme catalog or language choice is invalid
     * @throws HilosException When the insert fails
     */
    public function createUser(
        string $displayName,
        ?string $themePick,
        ?int $languageId = null,
        ?int $localeId = null,
    ): int {
        return (int)Hilos::$db->users->actions->createWithName($displayName, $themePick, $languageId, $localeId)->id;
    }

    /**
     * Names one account by the `hilos_user.name` it carries.
     *
     * Asked for by the passkey enrollment, whose options carry a name the OS picker draws
     * beside the key - a person with two accounts sees only this to tell them apart.
     *
     * Null when there is nothing to show - a deleted row, or an account never named - and the
     * caller then draws its own placeholder rather than an empty label. Not final, for the
     * reason {@see createUser()} gives.
     *
     * @param int $userId Account to name
     * @return ?string Name to show, or null when there is none for this account
     * @throws HilosException When the lookup fails
     */
    public function displayNameOf(int $userId): ?string
    {
        if (!isset(Hilos::$db->users[$userId])) {
            return null;
        }

        $name = Hilos::$db->users[$userId]->name;

        return $name === null || $name === '' ? null : $name;
    }

    /**
     * Asks the person's agent to rename them; the rest happens on its answer (HIL-1404).
     *
     * The agent writes the name and its journal row in one transaction ({@see AbstractUserAgent})
     * and answers on {@see HilosSignalConstants::HILOS_USER_RENAME_DONE} with the ask untouched.
     * This library then tells the person when somebody else renamed them, runs
     * {@see afterUserRenamed()}, and answers whoever waits: the page under the ask's answer
     * name, or - for an ask that names none, a person renaming themselves - their own connection,
     * and only with a refusal, because what they wait for on success is the new name itself.
     * Called for an administrator's rename from the person's card, and by a project that renames
     * a person on its own terms - the chat demo's moderated rename of oneself (HIL-1196).
     *
     * @param UserRenameSignalData $ask Whom to rename, to what, on whose word, and whom to answer
     * @throws InvalidArgumentException When the ask cannot be named or queued
     */
    protected function askRename(UserRenameSignalData $ask): void
    {
        $this->sendToAgent(HilosSignalConstants::HILOS_USER_RENAME, $ask);
    }

    /**
     * Asks the person's agent to write an edit of one of their ways in, and stops owing the
     * browser an answer (HIL-1405).
     *
     * The command judged the edit - the password, the code, the signature - and the write is the
     * agent's: this library may only create a way in. The answer comes back here under the ask's
     * reply name, and the action is resumed on it ({@see resumeAction()}), so nothing is held
     * between the hops. A person who cannot be addressed - erased, or folded into someone else -
     * is refused here in the words of {@see AddressablePerson::require()}, and their agent is not
     * woken.
     *
     * @param int $userId Person whose agent writes, the index of the frame
     * @param string $signalName Frame name the person's agent declared
     * @param HandoverAskInterface $ask The ask, carrying the connection, the request id and the action to resume
     * @throws ValidationException When the person was erased or merged into another account
     * @throws LogicException When a collection's class constants are not configured
     * @throws InvalidArgumentException When a stored row is not the collection's object type, or the frame cannot be named or queued
     * @throws DatabaseException When the person or the merges cannot be loaded
     */
    public function askPersonAgent(int $userId, string $signalName, HandoverAskInterface $ask): void
    {
        AddressablePerson::require($userId);
        $this->handOff($signalName, $ask);
    }

    /**
     * Names the browser action this library is answering right now.
     *
     * What a command writes into an ask to the person's agent, so the answer resumes that very
     * action: the request id is {@see currentActionRequestId()}, and this is the other half.
     *
     * @return string Action name of the running dispatch
     * @throws LogicException When no action is being dispatched
     */
    public function runningAction(): string
    {
        return $this->currentAction ?? throw new LogicException('No action is being dispatched');
    }

    /**
     * Adds the expired-link code to the tracked refusal of an OAuth target read.
     *
     * @param string $acceptKey Connection requesting the action
     * @param string $action Action that failed
     * @param string $requestId Correlation id of the request
     * @param Throwable $e Failure reported by the handler
     * @param bool $detailAllowed Whether diagnostic details may be shown
     * @throws InvalidArgumentException When the action-error signal cannot be named
     */
    public function sendActionFailure(
        string $acceptKey,
        string $action,
        string $requestId,
        Throwable $e,
        bool $detailAllowed,
    ): void {
        if ($action === HilosSignalConstants::HILOS_OAUTH_RETURN_TARGET && $e instanceof OAuthLinkStateExpiredException) {
            $this->sendActionFail($acceptKey, $action, $requestId, $e->getMessage(), $e::ERROR_CODE);

            return;
        }

        parent::sendActionFailure($acceptKey, $action, $requestId, $e, $detailAllowed);
    }

    /**
     * Runs whatever else the project does when a person is renamed.
     *
     * Called after the rename committed, with its journal row. Default does nothing: the chat
     * demo writes the rename into its feed here (HIL-1196), and a project without a feed has
     * nothing to write. What a project writes ABOUT a rename is news - its failure is logged and
     * does not undo the rename, which the administrator is then told succeeded.
     * The project writes its own rows and asks the person's agent for any journal change;
     * only that agent edits the journal (HIL-1896).
     *
     * @param UserRename $rename Journal row of the rename just committed
     * @throws HilosException When the project's own bookkeeping fails
     */
    public function afterUserRenamed(UserRename $rename): void
    {
    }

    /**
     * Runs whatever else the project does when an account is born.
     *
     * Default does nothing, because most projects do nothing: the chat demo writes its
     * registration event here, and a project without an event log has nothing to write.
     *
     * @param int $userId User that was just created
     * @param string $identifier Normalized identifier the account was created for
     * @throws HilosException When the project's own bookkeeping fails
     */
    public function afterUserCreated(int $userId, string $identifier): void
    {
    }

    /**
     * Builds the OAuth service the provider commands run on.
     *
     * Default is null: signing in through a provider is optional, and a project that
     * offers none has no client pair to configure a service with. The provider commands
     * then refuse rather than half-work.
     *
     * The same service the project hands its {@see AbstractOAuthAgent} - the state signer
     * and the link signer both live on it, and a callback verified against one signer and
     * exchanged under another would fail every login.
     *
     * @return ?OAuthService Configured service, or null when the project enables no providers
     * @throws HilosException When the provider registry cannot be built
     */
    protected function buildOAuthService(): ?OAuthService
    {
        return null;
    }

    /**
     * Runs the group that owns one action name and returns what it answered.
     *
     * Split from {@see onAgentAction()} so the name of the running dispatch is set and
     * cleared in one place: a frame built by a command reads that name to say which action
     * it is handing an answer for, and a name left standing after the dispatch would be
     * read by the next frame this library sends outside one - an OAuth login finishing
     * minutes later, on no action at all.
     *
     * @param string $acceptKey Accept key of the connection that submitted
     * @param string $action Owned action name from {@see AGENT_ACTIONS}
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO What the surface is told, or null when the holder answers instead
     * @throws AgentUnknownActionException When the action is not one this library owns
     * @throws InvalidActionPayloadException When the payload does not match the action name
     * @throws ValidationException When the action's sign-in method is switched off, or the command refuses what was submitted
     * @throws RandomException When issuing a verification code cannot draw from the CSPRNG
     * @throws HilosException When a command exposes database, runtime, or settings failure
     */
    private function runOwnedAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        // Before anything else, a flow begun before the switch included: a method switched
        // off is closed on the server, not only hidden on the surface (HIL-427).
        AuthMethodGate::assertActionOpen($action);

        switch ($action) {
            case HilosSignalConstants::HILOS_THEME_ADOPT:
                if (!$dto instanceof ThemeAdoptActionDTO) {
                    throw new InvalidActionPayloadException($action, ThemeAdoptActionDTO::class, $dto);
                }
                $this->adoptThemePick($acceptKey, $dto);

                return null;

            case HilosSignalConstants::HILOS_THEME_PICK:
                if (!$dto instanceof ThemePickActionDTO) {
                    throw new InvalidActionPayloadException($action, ThemePickActionDTO::class, $dto);
                }
                $this->pickTheme($acceptKey, $dto);

                return null;

            case HilosSignalConstants::HILOS_TIME_ZONE_PICK:
                if (!$dto instanceof TimeZonePickActionDTO) {
                    throw new InvalidActionPayloadException($action, TimeZonePickActionDTO::class, $dto);
                }
                $this->pickTimeZone($acceptKey, $dto);

                return null;

            case HilosSignalConstants::HILOS_LANGUAGE_CHOICE:
                if (!$dto instanceof LanguageChoiceActionDTO) {
                    throw new InvalidActionPayloadException($action, LanguageChoiceActionDTO::class, $dto);
                }
                $this->chooseLanguage($acceptKey, $dto);

                return null;

            case HilosSignalConstants::HILOS_DETECT_IDENTIFIER:
                if (!$dto instanceof DetectIdentifierActionDTO) {
                    throw new InvalidActionPayloadException($action, DetectIdentifierActionDTO::class, $dto);
                }

                return $this->detectionCommands()->detectIdentifier($acceptKey, $dto);

            case HilosSignalConstants::HILOS_LEGAL_CONSENT:
                return new LegalConsentReplyDTO(
                    LegalSettings::consentForm(),
                    LegalConsentProjector::documents(),
                    AuthMessages::TERMS_UNPUBLISHED,
                    AuthMessages::CONSENT_REVISED,
                );

            case HilosSignalConstants::HILOS_LEGAL_RECONSENT:
                return $this->legalAcceptanceCommands()->reconsent($acceptKey);

            case HilosSignalConstants::HILOS_LEGAL_ACCEPT:
                if (!$dto instanceof LegalAcceptActionDTO) {
                    throw new InvalidActionPayloadException($action, LegalAcceptActionDTO::class, $dto);
                }
                $this->legalAcceptanceCommands()->acceptCurrent($acceptKey, $dto->acceptedRevisions);

                return null;

            case HilosSignalConstants::HILOS_LEGAL_RECONSENT_PREVIEW:
                if (!$dto instanceof LegalReconsentPreviewActionDTO) {
                    throw new InvalidActionPayloadException($action, LegalReconsentPreviewActionDTO::class, $dto);
                }
                $document = LegalDocument::tryFrom($dto->document);
                if ($document === null) {
                    throw new ValidationException('No such legal document');
                }

                return new LegalReconsentPreviewReplyDTO(...LegalReconsentProjector::preview($document, LegalStandingResolver::today()));

            case HilosSignalConstants::HILOS_LOGIN:
                if (!$dto instanceof LoginActionDTO) {
                    throw new InvalidActionPayloadException($action, LoginActionDTO::class, $dto);
                }
                $this->passwordCommands()->login($acceptKey, $dto);

                return null;

            case HilosSignalConstants::HILOS_REGISTER:
                if (!$dto instanceof RegisterActionDTO) {
                    throw new InvalidActionPayloadException($action, RegisterActionDTO::class, $dto);
                }

                return $this->passwordCommands()->register($acceptKey, $dto);

            case HilosSignalConstants::HILOS_REQUEST_PASSWORD_RESET:
                if (!$dto instanceof RequestPasswordResetActionDTO) {
                    throw new InvalidActionPayloadException($action, RequestPasswordResetActionDTO::class, $dto);
                }

                return $this->recoveryCommands()->requestPasswordReset($acceptKey, $dto);

            case HilosSignalConstants::HILOS_CONFIRM_PASSWORD_RESET:
                if (!$dto instanceof ConfirmPasswordResetActionDTO) {
                    throw new InvalidActionPayloadException($action, ConfirmPasswordResetActionDTO::class, $dto);
                }

                return $this->recoveryCommands()->confirmPasswordReset($acceptKey, $dto);

            case HilosSignalConstants::HILOS_COMPLETE_PASSWORD_RESET:
                if (!$dto instanceof CompletePasswordResetActionDTO) {
                    throw new InvalidActionPayloadException($action, CompletePasswordResetActionDTO::class, $dto);
                }

                return $this->recoveryCommands()->completePasswordReset($acceptKey, $dto);

            case HilosSignalConstants::HILOS_REQUEST_REGISTER_CONFIRM:
                if (!$dto instanceof RequestRegisterConfirmActionDTO) {
                    throw new InvalidActionPayloadException($action, RequestRegisterConfirmActionDTO::class, $dto);
                }

                return $this->passwordCommands()->requestRegisterConfirm($acceptKey, $dto);

            case HilosSignalConstants::HILOS_CONFIRM_REGISTER:
                if (!$dto instanceof ConfirmRegisterActionDTO) {
                    throw new InvalidActionPayloadException($action, ConfirmRegisterActionDTO::class, $dto);
                }

                return $this->passwordCommands()->confirmRegister($acceptKey, $dto);

            case HilosSignalConstants::HILOS_COMPLETE_REGISTRATION:
                if (!$dto instanceof CompleteRegistrationActionDTO) {
                    throw new InvalidActionPayloadException($action, CompleteRegistrationActionDTO::class, $dto);
                }

                return $this->passwordCommands()->completeRegistration($acceptKey, $dto);

            case HilosSignalConstants::HILOS_COMPLETE_REGISTRATION_PASSWORDLESS:
                if (!$dto instanceof CompleteRegistrationPasswordlessActionDTO) {
                    throw new InvalidActionPayloadException(
                        $action,
                        CompleteRegistrationPasswordlessActionDTO::class,
                        $dto,
                    );
                }

                return $this->passwordCommands()->completeRegistrationPasswordless($acceptKey, $dto);

            case HilosSignalConstants::HILOS_REGISTRATION_PASSKEY_OPTIONS:
                if (!$dto instanceof RegistrationPasskeyOptionsActionDTO) {
                    throw new InvalidActionPayloadException($action, RegistrationPasskeyOptionsActionDTO::class, $dto);
                }

                return $this->passkeyCommands()->registrationOptions($acceptKey, $dto);

            case HilosSignalConstants::HILOS_COMPLETE_REGISTRATION_PASSKEY:
                if (!$dto instanceof CompleteRegistrationPasskeyActionDTO) {
                    throw new InvalidActionPayloadException($action, CompleteRegistrationPasskeyActionDTO::class, $dto);
                }

                return $this->passkeyCommands()->completeRegistration($acceptKey, $dto);

            case HilosSignalConstants::HILOS_CANCEL_REGISTRATION:
                if (!$dto instanceof CancelRegistrationActionDTO) {
                    throw new InvalidActionPayloadException($action, CancelRegistrationActionDTO::class, $dto);
                }
                $this->passwordCommands()->cancelRegistration($acceptKey, $dto);

                return null;

            case HilosSignalConstants::HILOS_REQUEST_PHONE_CODE:
                if (!$dto instanceof RequestPhoneCodeActionDTO) {
                    throw new InvalidActionPayloadException($action, RequestPhoneCodeActionDTO::class, $dto);
                }
                return $this->phoneCodeCommands()->requestPhoneCode($acceptKey, $dto);

            case HilosSignalConstants::HILOS_CONFIRM_PHONE_CODE:
                if (!$dto instanceof ConfirmPhoneCodeActionDTO) {
                    throw new InvalidActionPayloadException($action, ConfirmPhoneCodeActionDTO::class, $dto);
                }

                return $this->phoneCodeCommands()->confirmPhoneCode($acceptKey, $dto);

            case HilosSignalConstants::HILOS_REQUEST_MAGIC_LINK:
                if (!$dto instanceof RequestMagicLinkActionDTO) {
                    throw new InvalidActionPayloadException($action, RequestMagicLinkActionDTO::class, $dto);
                }

                return $this->magicLinkCommands()->requestMagicLink($acceptKey, $dto);

            case HilosSignalConstants::HILOS_CONFIRM_MAGIC_LINK:
                if (!$dto instanceof ConfirmMagicLinkActionDTO) {
                    throw new InvalidActionPayloadException($action, ConfirmMagicLinkActionDTO::class, $dto);
                }

                return $this->magicLinkCommands()->confirmMagicLink($acceptKey, $dto);

            case HilosSignalConstants::HILOS_CONFIRM_MAGIC_LINK_CODE:
                if (!$dto instanceof ConfirmMagicLinkCodeActionDTO) {
                    throw new InvalidActionPayloadException($action, ConfirmMagicLinkCodeActionDTO::class, $dto);
                }

                return $this->magicLinkCommands()->confirmMagicLinkCode($acceptKey, $dto);

            case HilosSignalConstants::HILOS_OAUTH_START:
                if (!$dto instanceof OAuthStartActionDTO) {
                    throw new InvalidActionPayloadException($action, OAuthStartActionDTO::class, $dto);
                }
                $this->oauthCommands()->startOAuth($acceptKey, $dto);

                return null;

            case HilosSignalConstants::HILOS_OAUTH_CALLBACK:
                if (!$dto instanceof OAuthCallbackActionDTO) {
                    throw new InvalidActionPayloadException($action, OAuthCallbackActionDTO::class, $dto);
                }
                $this->oauthCommands()->callbackOAuth($acceptKey, $dto);

                return null;

            case HilosSignalConstants::HILOS_OAUTH_RETURN_TARGET:
                if (!$dto instanceof OAuthReturnTargetActionDTO) {
                    throw new InvalidActionPayloadException($action, OAuthReturnTargetActionDTO::class, $dto);
                }

                return $this->oauthCommands()->returnTargetOAuth($acceptKey, $dto);

            case HilosSignalConstants::HILOS_LINK_OAUTH_AFTER_REAUTH:
                if (!$dto instanceof LinkOAuthAfterReauthActionDTO) {
                    throw new InvalidActionPayloadException($action, LinkOAuthAfterReauthActionDTO::class, $dto);
                }
                $this->oauthCommands()->linkAfterReauth($acceptKey, $dto);

                return null;

            case HilosSignalConstants::HILOS_OAUTH_CREATE_ACCOUNT:
                if (!$dto instanceof OAuthCreateAccountActionDTO) {
                    throw new InvalidActionPayloadException($action, OAuthCreateAccountActionDTO::class, $dto);
                }

                return $this->oauthCommands()->createAccount($acceptKey, $dto);

            case HilosSignalConstants::HILOS_PASSKEY_REGISTER_OPTIONS:
                if (!$dto instanceof PasskeyRegisterOptionsActionDTO) {
                    throw new InvalidActionPayloadException($action, PasskeyRegisterOptionsActionDTO::class, $dto);
                }
                $this->passkeyCommands()->registerOptions($acceptKey, $dto);

                return null;

            case HilosSignalConstants::HILOS_PASSKEY_REGISTER_CONFIRM:
                if (!$dto instanceof PasskeyRegisterConfirmActionDTO) {
                    throw new InvalidActionPayloadException($action, PasskeyRegisterConfirmActionDTO::class, $dto);
                }
                $this->passkeyCommands()->registerConfirm($acceptKey, $dto);

                return null;

            case HilosSignalConstants::HILOS_PASSKEY_DISCOVERABLE_LOGIN_OPTIONS:
                if (!$dto instanceof PasskeyDiscoverableLoginOptionsActionDTO) {
                    throw new InvalidActionPayloadException(
                        $action,
                        PasskeyDiscoverableLoginOptionsActionDTO::class,
                        $dto,
                    );
                }
                $this->passkeyCommands()->discoverableLoginOptions($acceptKey, $dto);

                return null;

            case HilosSignalConstants::HILOS_PASSKEY_LOGIN_CONFIRM:
                if (!$dto instanceof PasskeyLoginConfirmActionDTO) {
                    throw new InvalidActionPayloadException($action, PasskeyLoginConfirmActionDTO::class, $dto);
                }
                $this->passkeyCommands()->loginConfirm($acceptKey, $dto);

                return null;

            default:
                return $this->runStepUpAction($acceptKey, $action, $dto);
        }
    }

    /**
     * Runs operation-level confirmation actions, then delegates the other names to the profile's.
     *
     * @param string $acceptKey Accept key of the connection that submitted
     * @param string $action Owned action name from {@see AGENT_ACTIONS}
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO Opening reply, or null after confirmation
     * @throws AgentUnknownActionException When the action is not one this library owns
     * @throws InvalidActionPayloadException When the payload does not match the action name
     * @throws ValidationException When the command refuses what was submitted
     * @throws RandomException When a code, challenge, secret, backup code, or token cannot be drawn
     * @throws HilosException When a command exposes database, runtime, env, or settings failure
     */
    private function runStepUpAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        switch ($action) {
            case HilosSignalConstants::HILOS_STEP_UP_START:
                if (!$dto instanceof StepUpStartActionDTO) {
                    throw new InvalidActionPayloadException($action, StepUpStartActionDTO::class, $dto);
                }

                return $this->stepUpCommands()->start($acceptKey, $dto);

            case HilosSignalConstants::HILOS_STEP_UP_CONFIRM:
                if (!$dto instanceof StepUpConfirmActionDTO) {
                    throw new InvalidActionPayloadException($action, StepUpConfirmActionDTO::class, $dto);
                }
                $this->stepUpCommands()->confirm($acceptKey, $dto);

                return null;

            default:
                return $this->runProfileAction($acceptKey, $action, $dto);
        }
    }

    /**
     * Runs one of the profile's sign-in-method or email-change submits, or hands the name on (HIL-1137).
     *
     * Opening a password change answers with its code destination. Writes announce identity
     * changes through the projection and password changes through the person's own sockets.
     *
     * @param string $acceptKey Accept key of the connection that submitted
     * @param string $action Owned action name from {@see AGENT_ACTIONS}
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO Opening or code-send answer, null for other writes, or a delegated reply
     * @throws AgentUnknownActionException When the action is not one this library owns
     * @throws InvalidActionPayloadException When the payload does not match the action name
     * @throws ValidationException When the command refuses what was submitted
     * @throws RandomException When a code, a secret, a backup code or a token cannot be drawn
     * @throws HilosException When a command exposes database, runtime, env, or settings failure
     */
    private function runProfileAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        switch ($action) {
            case HilosSignalConstants::PROFILE_NAME_SET:
                if (!$dto instanceof ProfileNameSetActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileNameSetActionDTO::class, $dto);
                }
                $this->profileNameCommands()->set($acceptKey, $dto->name);

                return null;

            case HilosSignalConstants::PROFILE_PHOTO_SET:
                if (!$dto instanceof ProfilePhotoSetActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfilePhotoSetActionDTO::class, $dto);
                }
                $this->profilePhotoCommands()->set($acceptKey, $dto->clientUploadId);

                return null;

            case HilosSignalConstants::PROFILE_PHOTO_REMOVE:
                if (!$dto instanceof ProfilePhotoRemoveActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfilePhotoRemoveActionDTO::class, $dto);
                }
                $this->profilePhotoCommands()->remove($acceptKey);

                return null;

            case HilosSignalConstants::PROFILE_SET_PASSWORD:
                if (!$dto instanceof ProfileSetPasswordActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileSetPasswordActionDTO::class, $dto);
                }
                $this->identityCommands()->setPassword($acceptKey, $dto);

                return null;

            case HilosSignalConstants::PROFILE_UNLINK_IDENTITY:
                if (!$dto instanceof ProfileUnlinkIdentityActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileUnlinkIdentityActionDTO::class, $dto);
                }
                if (!$dto->isValid()) {
                    throw new ValidationException(AuthMessages::IDENTITY_ID_REQUIRED);
                }
                $this->identityCommands()->unlink($acceptKey, $dto->identityId);

                return null;

            case HilosSignalConstants::PROFILE_ADD_SMS_REQUEST:
                if (!$dto instanceof ProfileAddSmsRequestActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileAddSmsRequestActionDTO::class, $dto);
                }
                return $this->identityCommands()->requestSmsAdd($acceptKey, $dto);

            case HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM:
                if (!$dto instanceof ProfileAddSmsConfirmActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileAddSmsConfirmActionDTO::class, $dto);
                }
                $this->identityCommands()->confirmSmsAdd($acceptKey, $dto);

                return null;

            case HilosSignalConstants::PROFILE_ADD_PASSWORD_REQUEST:
                if (!$dto instanceof ProfileAddPasswordRequestActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileAddPasswordRequestActionDTO::class, $dto);
                }
                return $this->identityCommands()->requestPasswordAdd($acceptKey, $dto);

            case HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM:
                if (!$dto instanceof ProfileAddPasswordConfirmActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileAddPasswordConfirmActionDTO::class, $dto);
                }
                $this->identityCommands()->confirmPasswordAdd($acceptKey, $dto);

                return null;

            case HilosSignalConstants::PROFILE_CHANGE_EMAIL_CURRENT_REQUEST:
                if (!$dto instanceof ProfileEmailChangeCurrentRequestActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileEmailChangeCurrentRequestActionDTO::class, $dto);
                }
                return $this->emailChangeCommands()->requestCurrentCode($acceptKey);

            case HilosSignalConstants::PROFILE_CHANGE_EMAIL_CURRENT_CONFIRM:
                if (!$dto instanceof ProfileEmailChangeCurrentConfirmActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileEmailChangeCurrentConfirmActionDTO::class, $dto);
                }
                $this->emailChangeCommands()->confirmCurrentCode($acceptKey, $dto);

                return null;

            case HilosSignalConstants::PROFILE_CHANGE_EMAIL_NEW_REQUEST:
                if (!$dto instanceof ProfileEmailChangeNewRequestActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileEmailChangeNewRequestActionDTO::class, $dto);
                }
                return $this->emailChangeCommands()->requestNewCode($acceptKey, $dto);

            case HilosSignalConstants::PROFILE_CHANGE_EMAIL_NEW_CONFIRM:
                if (!$dto instanceof ProfileEmailChangeNewConfirmActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileEmailChangeNewConfirmActionDTO::class, $dto);
                }
                $this->emailChangeCommands()->confirmNewCode($acceptKey, $dto);

                return null;

            case HilosSignalConstants::PROFILE_CHANGE_PASSWORD_OPEN:
                if (!$dto instanceof ProfileChangePasswordOpenActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileChangePasswordOpenActionDTO::class, $dto);
                }
                return $this->passwordChangeCommands()->open($acceptKey);

            case HilosSignalConstants::PROFILE_CHANGE_PASSWORD_CODE_REQUEST:
                if (!$dto instanceof ProfileChangePasswordCodeRequestActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileChangePasswordCodeRequestActionDTO::class, $dto);
                }
                return $this->passwordChangeCommands()->requestCode($acceptKey);

            case HilosSignalConstants::PROFILE_CHANGE_PASSWORD_CODE_CONFIRM:
                if (!$dto instanceof ProfileChangePasswordCodeConfirmActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileChangePasswordCodeConfirmActionDTO::class, $dto);
                }
                $this->passwordChangeCommands()->confirmCode($acceptKey, $dto);

                return null;

            case HilosSignalConstants::PROFILE_CHANGE_PASSWORD:
                if (!$dto instanceof ProfileChangePasswordActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileChangePasswordActionDTO::class, $dto);
                }
                $this->passwordChangeCommands()->change($acceptKey, $dto);

                return null;

            default:
                return $this->runAccountDeletionAction($acceptKey, $action, $dto);
        }
    }

    /**
     * Runs one of the four submits of a person's own account deletion, or hands the name on (HIL-302).
     *
     * Opening the window and requesting its code answer with replies; a start or cancel also
     * reaches every tab through the person's state.
     *
     * @param string $acceptKey Accept key of the connection that submitted
     * @param string $action Owned action name from {@see AGENT_ACTIONS}
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO Opening or code-send reply, null for the other writes, or a delegated reply
     * @throws AgentUnknownActionException When the action is not one this library owns
     * @throws InvalidActionPayloadException When the payload does not match the action name
     * @throws ValidationException When the command refuses what was submitted
     * @throws RandomException When a code, a secret, a backup code or a token cannot be drawn
     * @throws HilosException When a command exposes database, runtime, env, or settings failure
     */
    private function runAccountDeletionAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        switch ($action) {
            case HilosSignalConstants::HILOS_ACCOUNT_DELETION_OPEN:
                if (!$dto instanceof AccountDeletionOpenActionDTO) {
                    throw new InvalidActionPayloadException($action, AccountDeletionOpenActionDTO::class, $dto);
                }

                return $this->accountDeletionCommands()->open($acceptKey);

            case HilosSignalConstants::HILOS_ACCOUNT_DELETION_CODE:
                if (!$dto instanceof AccountDeletionCodeActionDTO) {
                    throw new InvalidActionPayloadException($action, AccountDeletionCodeActionDTO::class, $dto);
                }
                return $this->accountDeletionCommands()->sendCode($acceptKey);

            case HilosSignalConstants::HILOS_ACCOUNT_DELETION_START:
                if (!$dto instanceof AccountDeletionStartActionDTO) {
                    throw new InvalidActionPayloadException($action, AccountDeletionStartActionDTO::class, $dto);
                }
                $this->accountDeletionCommands()->start($acceptKey, $dto);

                return null;

            case HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL:
                if (!$dto instanceof AccountDeletionCancelActionDTO) {
                    throw new InvalidActionPayloadException($action, AccountDeletionCancelActionDTO::class, $dto);
                }
                $this->accountDeletionCommands()->cancel($acceptKey);

                return null;

            default:
                return $this->runSecondFactorAction($acceptKey, $action, $dto);
        }
    }

    /**
     * Runs one of the second factor's sign-in commands (HIL-494).
     *
     * Split off {@see runOwnedAction()} only for its length: the routing is the same - a name,
     * the group that owns it, the reply that group produced, or null when the holder or, after
     * the person's agent answers, this library answers later (HIL-1406).
     *
     * @param string $acceptKey Accept key of the connection that submitted
     * @param string $action Owned action name from {@see AGENT_ACTIONS}
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO What the surface is told, or null when the holder answers instead
     * @throws AgentUnknownActionException When the action is not one this library owns
     * @throws InvalidActionPayloadException When the payload does not match the action name
     * @throws ValidationException When the command refuses what was submitted
     * @throws RandomException When a secret, a backup code or a token cannot be drawn
     * @throws HilosException When a command exposes database, runtime, or settings failure
     */
    private function runSecondFactorAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        switch ($action) {
            case HilosSignalConstants::HILOS_CONFIRM_SECOND_FACTOR:
                if (!$dto instanceof ConfirmSecondFactorActionDTO) {
                    throw new InvalidActionPayloadException($action, ConfirmSecondFactorActionDTO::class, $dto);
                }
                $this->secondFactorCommands()->confirm($acceptKey, $dto);

                return null;

            case HilosSignalConstants::HILOS_CANCEL_SECOND_FACTOR:
                if (!$dto instanceof CancelSecondFactorActionDTO) {
                    throw new InvalidActionPayloadException($action, CancelSecondFactorActionDTO::class, $dto);
                }
                $this->secondFactorCommands()->cancel($acceptKey);

                return null;

            case HilosSignalConstants::HILOS_SECOND_FACTOR_SETUP_START:
                if (!$dto instanceof SecondFactorSetupStartActionDTO) {
                    throw new InvalidActionPayloadException($action, SecondFactorSetupStartActionDTO::class, $dto);
                }

                return $this->secondFactorCommands()->setupStart($acceptKey);

            case HilosSignalConstants::HILOS_SECOND_FACTOR_SETUP_CONFIRM:
                if (!$dto instanceof SecondFactorSetupConfirmActionDTO) {
                    throw new InvalidActionPayloadException($action, SecondFactorSetupConfirmActionDTO::class, $dto);
                }
                $this->secondFactorCommands()->setupConfirm($acceptKey, $dto);

                return null;

            case HilosSignalConstants::HILOS_SECOND_FACTOR_SETUP_FINISH:
                if (!$dto instanceof SecondFactorSetupFinishActionDTO) {
                    throw new InvalidActionPayloadException($action, SecondFactorSetupFinishActionDTO::class, $dto);
                }
                $this->secondFactorCommands()->setupFinish($acceptKey);

                return null;

            case HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_REQUEST:
                if (!$dto instanceof SecondFactorResetRequestActionDTO) {
                    throw new InvalidActionPayloadException($action, SecondFactorResetRequestActionDTO::class, $dto);
                }
                $this->secondFactorCommands()->resetRequest($acceptKey);

                return null;

            case HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_CANCEL_LINK:
                if (!$dto instanceof SecondFactorResetCancelLinkActionDTO) {
                    throw new InvalidActionPayloadException($action, SecondFactorResetCancelLinkActionDTO::class, $dto);
                }
                $this->secondFactorCommands()->resetCancelLink($acceptKey, $dto);

                return null;

            case HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START:
                if (!$dto instanceof ProfileSecondFactorEnrollStartActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileSecondFactorEnrollStartActionDTO::class, $dto);
                }

                return $this->secondFactorCommands()->profileEnrollStart($acceptKey, $dto);

            case HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_CONFIRM:
                if (!$dto instanceof ProfileSecondFactorEnrollConfirmActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileSecondFactorEnrollConfirmActionDTO::class, $dto);
                }
                $this->secondFactorCommands()->profileEnrollConfirm($acceptKey, $dto);

                return null;

            case HilosSignalConstants::PROFILE_SECOND_FACTOR_REMOVE:
                if (!$dto instanceof ProfileSecondFactorRemoveActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileSecondFactorRemoveActionDTO::class, $dto);
                }
                $this->secondFactorCommands()->profileRemove($acceptKey, $dto);

                return null;

            case HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_SHOW:
                if (!$dto instanceof ProfileSecondFactorCodesShowActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileSecondFactorCodesShowActionDTO::class, $dto);
                }
                $this->secondFactorCommands()->profileCodesShow($acceptKey, $dto);

                return null;

            case HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_RENEW:
                if (!$dto instanceof ProfileSecondFactorCodesRenewActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileSecondFactorCodesRenewActionDTO::class, $dto);
                }
                $this->secondFactorCommands()->profileCodesRenew($acceptKey, $dto);

                return null;

            case HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_WAIT_SET:
                if (!$dto instanceof ProfileSecondFactorResetWaitSetActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileSecondFactorResetWaitSetActionDTO::class, $dto);
                }
                $this->secondFactorCommands()->profileResetWaitSet($acceptKey, $dto);

                return null;

            case HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST:
                if (!$dto instanceof ProfileSecondFactorResetRequestActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileSecondFactorResetRequestActionDTO::class, $dto);
                }
                $this->secondFactorCommands()->profileResetRequest($acceptKey);

                return null;

            case HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_CANCEL:
                if (!$dto instanceof ProfileSecondFactorResetCancelActionDTO) {
                    throw new InvalidActionPayloadException($action, ProfileSecondFactorResetCancelActionDTO::class, $dto);
                }
                $this->secondFactorCommands()->profileResetCancel($acceptKey);

                return null;

            default:
                throw new AgentUnknownActionException("Unknown action: {$action}");
        }
    }

    /**
     * Uses the same Add right as registration, with no registration hooks afterward.
     * Not final for the test-stand substitution described by createUser().
     *
     * @return int Id of the created administrator
     * @throws HilosException When the insert fails
     * @throws SourceChangeSubscriberException When a store announcement subscriber fails
     */
    protected function createAdministrator(): int
    {
        return (int)Hilos::$db->users->actions->registerAdmin()->id;
    }

    /**
     * @return SecondFactorCommands The second factor's commands, built once per process
     */
    protected function secondFactorCommands(): SecondFactorCommands
    {
        return $this->secondFactorCommands ??= new SecondFactorCommands($this);
    }

    /**
     * @return StepUpCommands Operation-level confirmation commands, built once per process
     */
    protected function stepUpCommands(): StepUpCommands
    {
        return $this->stepUpCommands ??= new StepUpCommands($this, $this->passkeyCommands());
    }

    /**
     * @param UserAdminCreateSignalData $ask Command's creation request
     * @param ?string $attemptId Master-issued parking identity for this continuation
     * @throws InvalidFormatException When the created id cannot form a valid answer
     */
    private function handleAdminCreate(UserAdminCreateSignalData $ask, ?string $attemptId): void
    {
        try {
            $userId = $this->createAdministrator();
        } catch (Throwable $e) {
            $refusal = ActionRefusal::fromThrowable($e);
            if ($refusal->isInternal()) {
                $this->logAgentError('Administrator creation failed: ' . $e->getMessage());
            }
            $this->sendToAgent(
                HilosSignalConstants::HILOS_USER_ADMIN_CREATE_DONE,
                UserAdminCreateDoneSignalData::refused($ask, $refusal),
                $attemptId,
            );

            return;
        }

        $this->sendToAgent(HilosSignalConstants::HILOS_USER_ADMIN_CREATE_DONE, UserAdminCreateDoneSignalData::created($ask, $userId), $attemptId);
    }

    /**
     * @return IdentityCommands The person's own ways in, added and taken off, built once per process
     */
    private function identityCommands(): IdentityCommands
    {
        return $this->identityCommands ??= new IdentityCommands($this);
    }

    /**
     * @return EmailChangeCommands The four steps of changing the account's email, built once per process
     */
    private function emailChangeCommands(): EmailChangeCommands
    {
        return $this->emailChangeCommands ??= new EmailChangeCommands($this, $this->stepUpCommands());
    }

    /**
     * @return PasswordChangeCommands Existing-password change, built once per process
     */
    private function passwordChangeCommands(): PasswordChangeCommands
    {
        return $this->passwordChangeCommands ??= new PasswordChangeCommands($this, $this->stepUpCommands());
    }

    /**
     * @return AccountDeletionCommands A person's own account deletion, built once per process
     */
    private function accountDeletionCommands(): AccountDeletionCommands
    {
        return $this->accountDeletionCommands ??= new AccountDeletionCommands($this, $this->stepUpCommands());
    }

    /**
     * @return UserRenameCommands What follows a rename the person's agent committed, built once per process
     */
    private function userRenameCommands(): UserRenameCommands
    {
        return $this->userRenameCommands ??= new UserRenameCommands($this);
    }

    /**
     * Hands a moderation verdict to the command of its kind.
     *
     * The verdict comes here because its kind names this library as the recipient, and every
     * kind applies its own: the profile photo and name. A verdict of any other kind
     * is not applied as one, and is only logged.
     *
     * @param ModerationVerdictSignalData $verdict The moderator's verdict
     * @throws HilosException When state, a publication frame or a refusal frame fails
     */
    private function applyModerationVerdict(ModerationVerdictSignalData $verdict): void
    {
        if ($verdict->kind === ModerationKindKey::PROFILE_NAME && Hilos::hasFeature(HilosFeature::MODERATION)) {
            $this->profileNameCommands()->verdict($verdict);

            return;
        }
        if ($verdict->kind === ModerationKindKey::PROFILE_PHOTO && Hilos::hasFeature(HilosFeature::PROFILE_PHOTO)) {
            $this->profilePhotoCommands()->verdict($verdict);

            return;
        }
        Logger::logAgentWarning($this->getId(), "Moderation verdict of kind {$verdict->kind} has no command here");
    }

    /** @return ProfilePhotoCommands Profile photo workflow, built once per process */
    private function profilePhotoCommands(): ProfilePhotoCommands
    {
        return $this->profilePhotoCommands ??= new ProfilePhotoCommands($this);
    }

    /** @return ProfileNameCommands Profile name workflow, built once per process */
    private function profileNameCommands(): ProfileNameCommands
    {
        return $this->profileNameCommands ??= new ProfileNameCommands($this, $this->stepUpCommands());
    }

    /**
     * @return DetectionCommands The identifier lookup, built once per process
     */
    private function detectionCommands(): DetectionCommands
    {
        return $this->detectionCommands ??= new DetectionCommands($this);
    }

    /**
     * @return PasswordCommands The password door and the registration it mints, built once per process
     */
    private function passwordCommands(): PasswordCommands
    {
        return $this->passwordCommands ??= new PasswordCommands($this);
    }

    /**
     * @return PhoneCodeCommands The two submits of a code sent to a phone, built once per process
     */
    private function phoneCodeCommands(): PhoneCodeCommands
    {
        return $this->phoneCodeCommands ??= new PhoneCodeCommands($this);
    }

    /**
     * @return MagicLinkCommands Both halves of the mailed letter, built once per process
     */
    private function magicLinkCommands(): MagicLinkCommands
    {
        return $this->magicLinkCommands ??= new MagicLinkCommands($this);
    }

    /**
     * @return OAuthCommands Both ends of a provider login, built once per process
     */
    private function oauthCommands(): OAuthCommands
    {
        return $this->oauthCommands ??= new OAuthCommands($this);
    }

    /**
     * @return PasskeyCommands Enrolling a passkey and signing in with one, built once per process
     */
    private function passkeyCommands(): PasskeyCommands
    {
        return $this->passkeyCommands ??= new PasskeyCommands($this);
    }

    /**
     * @return RecoveryCommands The three submits of a password recovery, built once per process
     */
    private function recoveryCommands(): RecoveryCommands
    {
        return $this->recoveryCommands ??= new RecoveryCommands($this);
    }

    /**
     * @param string $acceptKey Live connection requesting adoption
     * @param ThemeAdoptActionDTO $dto Browser choice, with no client-supplied identity
     * @throws ValidationException When the connection has no ordinary current session, or the person is gone or merged
     * @throws LogicException When a collection's class constants are not configured
     * @throws InvalidArgumentException When a loaded row has the wrong type, or the ask cannot be queued
     * @throws DatabaseException When the session, person or merge cannot be read
     */
    private function adoptThemePick(string $acceptKey, ThemeAdoptActionDTO $dto): void
    {
        $connection = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey);
        if ($connection?->sessionToken === null || $connection->userId === null) {
            throw new ValidationException(self::THEME_ADOPT_SESSION_REFUSAL);
        }

        $session = Hilos::$db->sessions->findByToken($connection->sessionToken);
        if ($session?->userId === null || $session->userId !== $connection->userId
            || $session->impersonatorUserId !== null
            || ($session->expiresAt !== null && $session->expiresAt <= TimeHelper::nowMs())
        ) {
            throw new ValidationException(self::THEME_ADOPT_SESSION_REFUSAL);
        }

        $this->askPersonAgent($session->userId, HilosSignalConstants::HILOS_USER_THEME_PICK_WRITE, new UserThemePickWriteSignalData(
            userId: $session->userId,
            themePick: $dto->themePick,
            replySignal: HilosSignalConstants::HILOS_USER_THEME_PICK_ADOPT_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: HilosSignalConstants::HILOS_THEME_ADOPT,
            successMessage: null,
            adoptOnly: true,
        ));
    }

    /**
     * @param string $acceptKey Live connection submitting an explicit choice
     * @param ThemePickActionDTO $dto Theme choice, with no client-supplied identity
     * @throws ValidationException When the connection has no ordinary current session, or the person is gone or merged
     * @throws LogicException When a collection's class constants are not configured
     * @throws InvalidArgumentException When a loaded row has the wrong type, or the ask cannot be queued
     * @throws DatabaseException When the session, person or merge cannot be read
     */
    private function pickTheme(string $acceptKey, ThemePickActionDTO $dto): void
    {
        $connection = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey);
        if ($connection?->sessionToken === null || $connection->userId === null) {
            throw new ValidationException(self::THEME_PICK_SESSION_REFUSAL);
        }

        $session = Hilos::$db->sessions->findByToken($connection->sessionToken);
        if ($session?->userId === null || $session->userId !== $connection->userId
            || $session->impersonatorUserId !== null
            || ($session->expiresAt !== null && $session->expiresAt <= TimeHelper::nowMs())
        ) {
            throw new ValidationException(self::THEME_PICK_SESSION_REFUSAL);
        }

        $this->askPersonAgent($session->userId, HilosSignalConstants::HILOS_USER_THEME_PICK_WRITE, new UserThemePickWriteSignalData(
            userId: $session->userId,
            themePick: $dto->themePick,
            replySignal: HilosSignalConstants::HILOS_USER_THEME_PICK_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: HilosSignalConstants::HILOS_THEME_PICK,
            successMessage: null,
            adoptOnly: false,
        ));
    }

    /**
     * @param string $acceptKey Live connection submitting an explicit choice
     * @param TimeZonePickActionDTO $dto Time zone choice, with no client-supplied identity
     * @throws ValidationException When the connection has no ordinary current session, or the person is gone or merged
     * @throws LogicException When a collection's class constants are not configured
     * @throws InvalidArgumentException When a loaded row has the wrong type, or the ask cannot be queued
     * @throws DatabaseException When the session, person or merge cannot be read
     */
    private function pickTimeZone(string $acceptKey, TimeZonePickActionDTO $dto): void
    {
        $connection = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey);
        if ($connection?->sessionToken === null || $connection->userId === null) {
            throw new ValidationException(self::TIME_ZONE_PICK_SESSION_REFUSAL);
        }

        $session = Hilos::$db->sessions->findByToken($connection->sessionToken);
        if ($session?->userId === null || $session->userId !== $connection->userId
            || $session->impersonatorUserId !== null
            || ($session->expiresAt !== null && $session->expiresAt <= TimeHelper::nowMs())
        ) {
            throw new ValidationException(self::TIME_ZONE_PICK_SESSION_REFUSAL);
        }

        $this->askPersonAgent($session->userId, HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE, new UserTimeZoneWriteSignalData(
            userId: $session->userId,
            timeZone: $dto->timeZone,
            replySignal: HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: HilosSignalConstants::HILOS_TIME_ZONE_PICK,
            successMessage: null,
        ));
    }

    /**
     * Hands an authenticated language choice to the person's agent.
     *
     * @param string $acceptKey Live connection submitting an explicit choice
     * @param LanguageChoiceActionDTO $dto Language choice, with no client-supplied identity
     * @throws ValidationException When I18N is not enabled, or the connection has no ordinary current session, or the person is gone or merged
     * @throws LogicException When a collection's class constants are not configured
     * @throws InvalidArgumentException When a loaded row has the wrong type, or the ask cannot be queued
     * @throws DatabaseException When the session, person or merge cannot be read
     */
    private function chooseLanguage(string $acceptKey, LanguageChoiceActionDTO $dto): void
    {
        if (!Hilos::hasFeature(HilosFeature::I18N)) {
            throw new ValidationException(LanguageChoiceAvailability::UNAVAILABLE_REFUSAL);
        }

        $connection = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey);
        if ($connection?->sessionToken === null || $connection->userId === null) {
            throw new ValidationException(self::LANGUAGE_CHOICE_SESSION_REFUSAL);
        }

        $session = Hilos::$db->sessions->findByToken($connection->sessionToken);
        if ($session?->userId === null || $session->userId !== $connection->userId
            || $session->impersonatorUserId !== null
            || ($session->expiresAt !== null && $session->expiresAt <= TimeHelper::nowMs())
        ) {
            throw new ValidationException(self::LANGUAGE_CHOICE_SESSION_REFUSAL);
        }

        $this->askPersonAgent($session->userId, HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE, new UserLanguageWriteSignalData(
            userId: $session->userId,
            languageId: $dto->languageId,
            localeId: $dto->localeId,
            replySignal: HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: HilosSignalConstants::HILOS_LANGUAGE_CHOICE,
            successMessage: null,
        ));
    }

    /**
     * Sends one hand-off frame and stops owing the caller an answer.
     *
     * The pair is what a hand-off IS, which is why it is one call: the frame carries the
     * request id away, and the dispatcher must not ack behind it.
     *
     * @param string $signalName Frame name the holder declared
     * @param SignalDataInterface $data Frame payload, carrying the request id and the answer
     * @throws InvalidArgumentException When the frame cannot be named or queued
     */
    private function handOff(string $signalName, SignalDataInterface $data): void
    {
        $this->sendToAgent($signalName, $data);
        $this->deferActionReply();
    }

    /**
     * Resumes a browser action on the answer of the person's agent, and answers it as the
     * dispatcher would have (HIL-1405).
     *
     * The action left the dispatcher deferred ({@see askPersonAgent()}), and the ask comes back
     * whole: its action name and request id make this dispatch the one that left, and the
     * connection that asked is put back on the execution frame, so every write and every frame of
     * the continuation reads as that press of that button - {@see grantSession()} and its siblings
     * name the action and the request they hand over. A refusal fails the action. A write goes on
     * to the continuation, and then the action is answered as the dispatcher answers one: nothing
     * when the continuation handed the answer to the session holder, the success ack otherwise,
     * carrying what the continuation returned - the codes, the secret or the next screen a handler
     * would have returned (HIL-1406). A continuation that breaks fails the action and leaves an
     * error line, as a handler that breaks does. A refusal given as a closure is judged under the
     * same guard (HIL-1903): one that breaks fails the action like a continuation that breaks, and
     * one that comes to words refuses it as a refusal does, with no error line. An untracked action
     * is told only of a failure, the way the dispatcher tells it.
     *
     * @param HandoverAskInterface $ask The ask the agent answered, untouched
     * @param string|(Closure(): ?string)|null $refusal Words the action is refused in, or null when the agent wrote; a closure
     *     judges that on the answer's arrival, where reading the database may fail
     * @param Closure(): ?ActionReplyDTO $finish The command's continuation after the write, returning what the surface is told
     * @throws InvalidArgumentException When an answer frame cannot be named or queued
     * @throws FramePopOrderException When the continuation leaves the execution frame stack imbalanced
     */
    private function resumeAction(HandoverAskInterface $ask, string|Closure|null $refusal, Closure $finish): void
    {
        $this->currentAction = $ask->action;
        $this->beginActionDispatch($ask->requestId);
        try {
            ExecutionContext::withOrigin($ask->acceptKey, $ask->requestId, function () use ($ask, $refusal, $finish): void {
                try {
                    $words = $refusal instanceof Closure ? $refusal() : $refusal;
                    $reply = $words === null ? $finish() : null;
                } catch (Throwable $e) {
                    Logger::error(
                        "Action failed: host={$this->actionHostName()}, action={$ask->action}, "
                            . 'exception=' . $e::class . ', message=' . $e->getMessage(),
                        [
                            ErrorConstants::CONTEXT_KEY_FILE => $e->getFile(),
                            ErrorConstants::CONTEXT_KEY_LINE => $e->getLine(),
                            ErrorConstants::CONTEXT_KEY_TRACE => $e->getTraceAsString(),
                        ],
                    );
                    if ($ask->requestId === null) {
                        $this->refuseResumedAction($ask, ActionFailureReason::forClient($e));
                    } else {
                        $this->sendActionFailure($ask->acceptKey, $ask->action, $ask->requestId, $e, detailAllowed: false);
                    }

                    return;
                }

                if ($words !== null) {
                    $this->refuseResumedAction($ask, $words);

                    return;
                }

                if (!$this->actionReplyDeferred() && $ask->requestId !== null) {
                    $this->sendActionSuccess($ask->acceptKey, $ask->action, $ask->requestId, $reply);
                }
            });
        } finally {
            $this->endActionDispatch();
            $this->currentAction = null;
        }
    }

    /**
     * Fails a resumed action in the words given: the fail ack of a tracked one, the error frame of an untracked one.
     *
     * @param HandoverAskInterface $ask The ask of the action that failed
     * @param string $reason Words the client reads
     * @throws InvalidArgumentException When the failure frame cannot be named or queued
     */
    private function refuseResumedAction(HandoverAskInterface $ask, string $reason): void
    {
        if ($ask->requestId !== null) {
            $this->sendActionFail($ask->acceptKey, $ask->action, $ask->requestId, $reason);

            return;
        }

        $this->sendToUser(SignalConstants::ACTION_ERROR, $ask->acceptKey, new PageActionErrorSignalData($ask->action, $reason));
    }

    /**
     * Schedules a deletion here, and hands a cancel to the person's agent (HIL-1409).
     *
     * Calling a deletion off gives back rather than takes away, so it asks no confirmation. The
     * card waits on a signal, not on an action of this library, so the cancel is
     * {@see sendToAgent()} and the card is answered from {@see finishAdminDeletionCancel()} once
     * the agent has written. A person who is gone, was merged, or whose erasure has begun ("This
     * account is being deleted.", HIL-1939) is refused before the hop in the words of
     * {@see AddressablePerson::require()}, and the agent is not raised. A start that overtakes the
     * cancel on the hop is refused by the agent in the same words (HIL-1959).
     *
     * @param AccountDeletionSetSignalData $request Target deletion and waiting administrator
     * @throws WiringRefusal When this worker cannot access a required source
     * @throws InvalidArgumentException When the answer frame cannot be named or queued
     */
    private function handleDeletionSetRequest(AccountDeletionSetSignalData $request): void
    {
        try {
            // Calling a deletion off gives back rather than takes away, so it is no operation to confirm (HIL-1275).
            $by = $request->scheduled
                ? AskingAdministrator::confirmed($request->acceptKey, StepUpOperationKey::DELETE_OTHER_ACCOUNT)
                : AskingAdministrator::of($request->acceptKey);
            if ($request->scheduled) {
                if ($request->userId === $by) {
                    throw new ValidationException('Delete your own account from your profile');
                }
                $this->assertAdministratorMayDelete($request->userId);
                $this->accountDeletionCommands()->scheduleFor($request->userId);
                $this->logAgentInfo('account_deletion_scheduled ' . json_encode([
                    'event' => 'account_deletion_scheduled', 'user' => $request->userId, 'by' => $by,
                ]));
                $days = AccountDeletionSettings::graceDays();
                $message = $days === 1
                    ? 'Deletion scheduled: the account is erased in 1 day'
                    : "Deletion scheduled: the account is erased in {$days} days";
            } else {
                AddressablePerson::require($request->userId);
                $this->sendToAgent(
                    HilosSignalConstants::HILOS_USER_ACCOUNT_DELETION_CANCEL,
                    new UserAccountDeletionCancelSignalData(
                        userId: $request->userId,
                        by: $by,
                        replySignal: HilosSignalConstants::HILOS_USER_ACCOUNT_DELETION_CANCEL_DONE,
                        acceptKey: $request->acceptKey,
                        requestId: $request->requestId,
                        action: $request->action,
                        successMessage: null,
                        answerSignal: $request->replySignal,
                    ),
                );

                return;
            }
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $e) {
            $refusal = ActionRefusal::fromThrowable($e);
            if ($refusal->isInternal()) {
                $this->logAgentError("Account deletion for #{$request->userId} failed: {$e->getMessage()}");
            }
            $this->sendToAgent($request->replySignal, HandoverAnswerSignalData::to($request, $refusal));

            return;
        }

        $this->sendToAgent($request->replySignal, new HandoverAnswerSignalData(
            acceptKey: $request->acceptKey,
            requestId: $request->requestId,
            action: $request->action,
            successMessage: $message,
            error: null,
            errorType: null,
            errorDetail: null,
        ));
    }

    /**
     * Answers the administrator's card once the person's agent has looked at the cancel (HIL-1409).
     *
     * A refusal or a failure of the write is said in the agent's words, an erasure that has begun
     * among them, and no state is fanned. A request that no longer stood is the sentence the card
     * has always shown, and nothing is fanned. A cancel that landed tells the person's tabs and
     * then the card.
     *
     * @param UserAccountDeletionCancelDoneSignalData $done The agent's answer, carrying the ask back
     * @throws InvalidArgumentException When the answer frame cannot be named or queued
     * @throws HilosException When the person's state cannot be built or sent
     */
    private function finishAdminDeletionCancel(UserAccountDeletionCancelDoneSignalData $done): void
    {
        $ask = $done->ask;
        if ($done->error !== null) {
            $this->sendToAgent($ask->answerSignal, new HandoverAnswerSignalData(
                acceptKey: $ask->acceptKey,
                requestId: $ask->requestId,
                action: $ask->action,
                successMessage: $ask->successMessage,
                error: $done->error,
                errorType: $done->errorType,
                errorDetail: $done->errorDetail,
            ));

            return;
        }

        if (!$done->canceled) {
            $this->sendToAgent(
                $ask->answerSignal,
                HandoverAnswerSignalData::to($ask, ActionRefusal::said(AccountDeletionMessages::NOTHING_SCHEDULED)),
            );

            return;
        }

        $this->logAgentInfo('account_deletion_canceled ' . json_encode([
            'event' => 'account_deletion_canceled', 'user' => $ask->userId, 'by' => $ask->by,
        ]));
        $this->accountDeletionCommands()->publishState($ask->userId);
        $this->sendToAgent($ask->answerSignal, new HandoverAnswerSignalData(
            acceptKey: $ask->acceptKey,
            requestId: $ask->requestId,
            action: $ask->action,
            successMessage: 'Deletion canceled',
            error: null,
            errorType: null,
            errorDetail: null,
        ));
    }

    /**
     * Hands an administrator's rename to the person's agent, under the admin's name.
     *
     * The card's answer name rides on the ask, so the agent's answer comes back here able to reach
     * the card without this library remembering the press. An ask naming no person cannot be
     * built, and is answered at once with the sentence a missing person always got: the modal is
     * waiting on it.
     *
     * @param AdminRenameSignalData $rename Whom to rename, to what, and on whose word
     * @throws InvalidArgumentException When the ask or the refusal cannot be named or queued, or a stored row is not the collection's object type
     * @throws LogicException When a collection's class constants are not configured
     * @throws DatabaseException When the person or the merges cannot be loaded
     */
    private function handleAdminRename(AdminRenameSignalData $rename): void
    {
        try {
            AddressablePerson::require($rename->userId);
            $ask = new UserRenameSignalData(
                userId: $rename->userId,
                name: $rename->name,
                renamedByUserId: $rename->adminUserId,
                replySignal: HilosSignalConstants::HILOS_USER_RENAME_DONE,
                acceptKey: $rename->acceptKey,
                requestId: $rename->requestId,
                action: $rename->action,
                successMessage: $rename->successMessage,
                answerSignal: $rename->replySignal,
            );
        } catch (ValidationException $e) {
            $this->sendToAgent(
                $rename->replySignal,
                HandoverAnswerSignalData::to(
                    $rename,
                    ActionRefusal::said(AbstractUserAgent::renameRefusalWords($rename->userId, $e)),
                ),
            );

            return;
        }

        $this->askRename($ask);
    }

    /**
     * Tells the news of a rename the person's agent answered, then answers whoever waits.
     *
     * The journal row is read back by its id: it was committed in the agent's process. Telling the
     * person and the project's hook are news - they cannot take the rename back, so a row this
     * process cannot read is logged and the answer still goes, because a modal or a chat window is
     * waiting on it.
     *
     * @param UserRenameDoneSignalData $done The agent's answer, carrying the ask back
     * @throws HilosException When the current own-name operation cannot be read or advanced
     * @throws InvalidArgumentException When the answer frame cannot be named or queued
     */
    private function finishRename(UserRenameDoneSignalData $done): void
    {
        $ask = $done->ask;
        if ($ask->action === HilosSignalConstants::PROFILE_NAME_SET && $ask->requestId !== null
            && $this->profileNameCommands()->acceptedRename($ask) === null
        ) {
            return;
        }
        if ($done->renameId !== null) {
            try {
                $rename = null;
                if (isset(Hilos::$db->userRenames[$done->renameId])) {
                    $rename = Hilos::$db->userRenames[$done->renameId];
                }
            } catch (WiringRefusal $refusal) {
                // Told apart and answered rather than raised: the rename stands, and somebody waits on it.
                $this->logAgentError("Rename #{$done->renameId} cannot be read here: {$refusal->getMessage()}");
                $rename = null;
            } catch (HilosException $e) {
                $this->logAgentError("Rename #{$done->renameId} could not be read: {$e->getMessage()}");
                $rename = null;
            }
            if ($rename !== null) {
                $this->userRenameCommands()->afterRename($rename);
            }
        }

        if ($ask->action === HilosSignalConstants::PROFILE_NAME_SET && $ask->requestId !== null) {
            $this->profileNameCommands()->renamed($done);

            return;
        }

        if ($ask->answerSignal !== null) {
            $this->sendToAgent($ask->answerSignal, new HandoverAnswerSignalData(
                acceptKey: $ask->acceptKey,
                requestId: $ask->requestId,
                action: $ask->action,
                successMessage: $ask->successMessage,
                error: $done->error,
                errorType: $done->errorType,
                errorDetail: $done->errorDetail,
            ));

            return;
        }

        if ($done->error !== null) {
            $this->sendToUser(
                SignalConstants::ACTION_ERROR,
                $ask->acceptKey,
                new PageActionErrorSignalData($ask->action, $done->error),
            );
        }
    }
}
