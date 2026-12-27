<?php

declare(strict_types=1);

namespace Hilos\Auth\Library\Command;

use JsonException;
use Closure;
use Hilos\Auth\Code\CodeSendTicket;
use Hilos\Auth\Code\AuthCodeAgent;
use Hilos\Auth\Code\DTO\CodeSendStepSignalData;
use Hilos\Auth\Code\DTO\CodeSendReplyDTO;
use Hilos\Auth\CodeChannel\SmsCodeChannel;
use Hilos\Auth\Detection\IdentifierDetection;
use Hilos\Auth\Flow\AuthFlowIntent;
use Hilos\Auth\Flow\AuthFlowOutcome;
use Hilos\Auth\Flow\AuthFlowStep;
use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Auth\Method\AuthMethodGate;
use Hilos\Auth\Registration\RegistrationReservationService;
use Hilos\Auth\Session\SessionAck;
use Hilos\Auth\StepUp\StepUpGate;
use Hilos\Auth\StepUp\StepUpMessages;
use Hilos\Auth\Verification\CodeDeliveryAvailability;
use Hilos\Auth\Verification\VerificationSendOutcome;
use Hilos\Auth\Verification\VerificationService;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Exception\DuplicateValueException;
use Hilos\Core\Exception\EmptyValueException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\Database;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Object\Collection\Identities;
use Hilos\Database\Verification\VerificationType;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\DTO\LanguageChoice;
use Hilos\I18n\LanguageChoiceAvailability;
use Hilos\Runtime\State\Item\HilosCodeSendAttempt;
use Hilos\Runtime\State\Item\HilosProfileFlow as StateHilosProfileFlow;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Item\HilosProfileFlow;
use Random\RandomException;

/**
 * Base of the seven groups the sign-in commands are split into (HIL-622).
 *
 * The groups exist because the commands do: a password, a mailed link, a phone code, a
 * passkey and a provider are five ceremonies that share an ending and nothing else, and
 * keeping each one whole is what lets a project read the one it cares about. They are
 * classes rather than methods of the agent for the plainest of reasons - together they
 * are some fifteen hundred lines, and an agent that also held them would be a file nobody
 * opens on purpose.
 *
 * What a group is given is its library ({@see AbstractUsersLibraryAgent}) and nothing
 * else. The library is where the project's seams are - what a user of this project is
 * made of, which methods it offers, which channels it can reach - and where the frames to
 * the session holder go out from. A group therefore never touches a session, and cannot:
 * the writes that raise one are not on anything it holds.
 *
 * A group is reached only through a project that declares {@see HilosFeature::AUTH} and
 * registers a library agent; the chat demo is the first one that does.
 */
abstract class AbstractLibraryCommands
{
    private const string GENERATED_ACCOUNT_NAME_PREFIX = 'User';

    private const int GENERATED_ACCOUNT_NAME_MIN_NUMBER = 100000;

    private const int GENERATED_ACCOUNT_NAME_NUMBER_RANGE = 900000;

    /**
     * @param AbstractUsersLibraryAgent $library Library whose seams and frames this group runs on
     */
    public function __construct(protected readonly AbstractUsersLibraryAgent $library)
    {
    }

    /**
     * Resolves the browser behind one accept key, refusing a socket that has no session.
     *
     * The prologue every command shares. A command is dispatched with an accept key and
     * needs the session behind it, because that is what a hold, a wait and a grant are
     * written under; a socket without one has nothing a sign-in could be about, and
     * saying so here keeps every command below free of the check.
     *
     * @param string $acceptKey Accept key the action arrived on
     * @return ActingSession The socket, its browser session, and whoever is signed in on it
     * @throws ItemNotFoundForUpdateException When no live connection carries the key, or it has no session
     */
    protected function acting(string $acceptKey): ActingSession
    {
        $connection = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey);
        if ($connection?->sessionToken === null) {
            throw new ItemNotFoundForUpdateException('User session not found');
        }

        return new ActingSession($acceptKey, $connection->sessionToken, $connection->userId, $connection->sessionId);
    }

    /**
     * Opens the send-progress line of this browser and names the send it will follow (HIL-826).
     *
     * The first state of the line is reported over the same frame every later one travels on,
     * rather than drawn into the action reply: one path for all five states and one place that
     * fans out. The cost is that the line arrives a tick after the code screen does, which is
     * the shape the ticket asks for - two sources of truth on the first frame is what it avoids.
     *
     * The ticket goes back to the caller because the caller is what hands it to the transport;
     * from there it comes back untouched with every step, and matching it against the line is
     * the whole of the resend race.
     *
     * The session is named by the HASH of its token, which is what the line is keyed by and
     * what a sender is allowed to know: whoever reports a step never holds the token itself.
     *
     * @param ActingSession $acting Browser that is about to be sent a code
     * @param string $channel Channel the code travels over - `email` or a code channel key
     * @param ?string $purpose Profile operation, or null for a guest send
     * @return string Ticket of this send, to be handed to whoever carries it
     * @throws RandomException When the platform CSPRNG cannot mint the ticket
     * @throws InvalidArgumentException When the step frame cannot be named or queued
     */
    protected function openCodeSendLine(ActingSession $acting, string $channel, ?string $purpose = null): string
    {
        $ticket = CodeSendTicket::mint();

        $this->library->sendToAgent(
            HilosSignalConstants::HILOS_CODE_SEND_STEP,
            CodeSendStepSignalData::queued(
                $ticket,
                StateProtectedModeRuntime::hashSessionToken($acting->sessionToken),
                $channel,
                $purpose,
            ),
        );

        return $ticket;
    }

    /**
     * Orders a profile code and carries the gate's timing into the session's send line.
     *
     * The gate stamps the line even when a transport reports its state later. Keeping the
     * moments there lets another tab and a reloaded tab read the same resend countdown.
     *
     * @param ActingSession $acting Browser and person requesting the code
     * @param string $purpose Profile operation owning the line
     * @param string $type Verification type to issue
     * @param string $address Normalized email address or phone number
     * @return CodeSendReplyDTO Gate outcome and server moments
     * @throws ValidationException When the send cap is reached or delivery refuses the target
     * @throws EmptyValueException When the identifier is empty
     * @throws RandomException When the platform CSPRNG cannot mint a ticket or code
     * @throws InvalidArgumentException When a step or transport frame cannot be queued
     * @throws HilosException When a verification query or delivery fails
     */
    protected function sendProfileCode(ActingSession $acting, string $purpose, string $type, string $address): CodeSendReplyDTO
    {
        $channel = match ($type) {
            VerificationType::SMS_LOGIN,
            VerificationType::SMS_ADD,
            VerificationType::STEP_UP_SMS,
            VerificationType::ACCOUNT_DELETION_SMS,
            VerificationType::PASSWORD_CHANGE_SMS => SmsCodeChannel::NAME,
            default => HilosCodeSendAttempt::CHANNEL_EMAIL,
        };
        $ticket = $this->openCodeSendLine($acting, $channel, $purpose);
        $verifications = new VerificationService();
        $outcome = $verifications->issue($type, $address, $acting->userId, $ticket);
        if ($outcome->capReached) {
            $this->closeRefusedCodeSendLine($ticket, $channel, $outcome);
            throw new ValidationException(AuthMessages::SEND_CAP);
        }

        $expiresAt = $verifications->activeExpiresAt($type, $address);
        $resendAt = $outcome->resendAt();
        $state = $outcome->sent
            ? null
            : ($expiresAt === null ? HilosCodeSendAttempt::STATE_HELD : $this->refusedLineState($channel, $outcome));
        $this->library->sendToAgent(
            HilosSignalConstants::HILOS_CODE_SEND_STEP,
            CodeSendStepSignalData::stamp(
                $ticket,
                $state,
                $outcome->sent ? null : HilosCodeSendAttempt::REASON_RATE_LIMITED,
                $resendAt,
                $expiresAt,
            ),
        );

        return new CodeSendReplyDTO($outcome->sent, $resendAt, $expiresAt);
    }

    /**
     * Says what the send gate did to a code the line is already following (HIL-826).
     *
     * The line opens when the code is ORDERED, which is honest - at that moment it is queued -
     * but a send the gate refuses never reaches a transport, so nothing would ever move it
     * again. A person who pressed resend one second early would sit on the code screen reading
     * "queued" about a letter nobody wrote.
     *
     * The mapping is the phone path's, and for its reasons ({@see AuthCodeAgent}): a cooldown
     * hold means an earlier code went out and IS what the screen is waiting for, so the line
     * says `sent` - unless this installation writes its letters instead of mailing them, where
     * it closes with `not_sent` (HIL-1003); a cap refusal means nothing is travelling at all, so
     * it stops promising. A send that really went out is left alone - the transport carrying it
     * reports the rest.
     *
     * @param string $ticket Ticket the line is following
     * @param string $channel Channel the line belongs to
     * @param VerificationSendOutcome $outcome What the send gate answered
     * @throws InvalidArgumentException When the step frame cannot be named or queued
     */
    protected function closeRefusedCodeSendLine(string $ticket, string $channel, VerificationSendOutcome $outcome): void
    {
        if ($outcome->sent) {
            return;
        }

        $this->library->sendToAgent(
            HilosSignalConstants::HILOS_CODE_SEND_STEP,
            CodeSendStepSignalData::step($ticket, $this->refusedLineState($channel, $outcome)),
        );
    }

    /**
     * Which state a refused send leaves on the line.
     *
     * A cap refusal means nothing is travelling and no waiting fixes it, so the line stops
     * promising. A cooldown hold means an earlier code went out and IS what the screen is
     * waiting for - unless this installation writes its letters instead of mailing them, in
     * which case the earlier code went nowhere either, and the line says so with the state
     * HIL-827 added for exactly that installation.
     *
     * Only the mail channel is asked: the expert answers for mail, and a phone code held by
     * the cooldown really did go out ({@see AuthCodeAgent::lineStateFor()}).
     *
     * @param string $channel Channel the line belongs to ({@see HilosCodeSendAttempt::CHANNEL_EMAIL} or a code channel key)
     * @param VerificationSendOutcome $outcome What the send gate answered
     * @return string State the line is closed with
     */
    private function refusedLineState(string $channel, VerificationSendOutcome $outcome): string
    {
        if ($outcome->capReached) {
            return HilosCodeSendAttempt::STATE_FAILED;
        }

        if ($channel === HilosCodeSendAttempt::CHANNEL_EMAIL && new CodeDeliveryAvailability()->mailIsKeptAtHome()) {
            return HilosCodeSendAttempt::STATE_NOT_SENT;
        }

        return HilosCodeSendAttempt::STATE_SENT;
    }

    /**
     * Resolves the browser behind one accept key and refuses it while it is anonymous.
     *
     * For the commands that add to an account rather than open one - linking a provider,
     * enrolling a passkey. They are in the library's AUTH_ACTIONS as well, so the
     * dispatcher has already turned an anonymous caller away; this is the same fact read
     * off the row the command is about to act on, which is what makes the user id below
     * an `int` instead of something every line has to re-check.
     *
     * @param string $acceptKey Accept key the action arrived on
     * @return ActingSession The socket, its browser session, and the user signed in on it
     * @throws ItemNotFoundForUpdateException When no live connection carries the key, it has no session, or it is anonymous
     */
    protected function actingUser(string $acceptKey): ActingSession
    {
        $acting = $this->acting($acceptKey);
        if ($acting->userId === null) {
            throw new ItemNotFoundForUpdateException('User session not found');
        }

        return $acting;
    }

    /**
     * Reads what an earlier step of a profile window proved in this session, or refuses the step
     * that needs it (HIL-1182).
     *
     * The proof a window carries from step to step is the session's record, written by the session
     * holder each time a step lands ({@see AbstractUsersLibraryAgent::announceProfileFlowStep()}). It
     * stands only while all of it is still true: the record is this person's, the window is on one
     * of the steps the caller continues from, the account's address is the one the proof was given
     * for, and the live code of that address dies at the moment the record copied - which is what
     * says it is the very code that matched, and not a newer one sent from another browser or after
     * the first one died. Every failure is the confirmation's start-over sentence: none of them is a
     * typo the person can fix on the spot.
     *
     * Read off this process's replica of the holder's collection. The holder syncs the row before
     * it answers the step that wrote it, so the person's next submit does not overtake it.
     *
     * @param ActingSession $acting Browser and person submitting the step
     * @param string $operation Operation key of the window
     * @param list<string> $steps Steps the caller continues from ({@see StateHilosProfileFlow}'s STEP_* constants)
     * @param string $codeType Verification type of the code the proof stands on
     * @param string $address The account's address the proof must stand on now
     * @return HilosProfileFlow The record the step continues from
     * @throws ValidationException When there is no such proof, or it is no longer alive
     * @throws HilosException When the runtime collection or a verification query fails
     */
    protected function requireProfileFlow(
        ActingSession $acting,
        string $operation,
        array $steps,
        string $codeType,
        string $address,
    ): HilosProfileFlow {
        $flow = Hilos::$rt->hilosProfileFlows[StateHilosProfileFlow::idFor(
            StateProtectedModeRuntime::hashSessionToken($acting->sessionToken),
            $operation,
        )];
        if (
            $flow === null
            || $flow->userId !== $acting->userId
            || !in_array($flow->step, $steps, true)
            || $flow->address !== $address
            || new VerificationService()->activeExpiresAt($codeType, $address) !== $flow->expiresAt
        ) {
            throw new ValidationException(StepUpMessages::EXPIRED);
        }

        return $flow;
    }

    /**
     * Resolves the signed-in person behind one accept key and requires their live confirmation of an operation.
     *
     * The prologue of every command that opens a protected operation (HIL-1138): the acting user,
     * then the gate before a line of the operation's own work - and again at the start of every
     * later step of it, because a confirmation can run out while a dialog stands open. What the
     * gate lets through without a confirmation is its own decision: an operation the administrator
     * switched off, an account with nothing to confirm with where the operation admits it, a proof
     * the operation's own step is about to ask for.
     *
     * @param string $acceptKey Accept key the action arrived on
     * @param string $operation Declared operation key the command belongs to
     * @return ActingSession The socket, its browser session, and the user signed in on it
     * @throws ItemNotFoundForUpdateException When no live connection carries the key, it has no session, or it is anonymous
     * @throws ValidationException When impersonation is active or the confirmation is absent or expired
     * @throws InvalidArgumentException When the operation is not declared
     * @throws HilosException When settings, account proofs, or confirmation storage cannot be read
     */
    protected function confirmedUser(string $acceptKey, string $operation): ActingSession
    {
        $acting = $this->actingUser($acceptKey);
        new StepUpGate()->require($acting->sessionToken, (int)$acting->userId, $operation);

        return $acting;
    }

    /**
     * Resolves a signed-in person, or the person of a block notice for an operation that permits it.
     *
     * @param string $acceptKey Connection asking for confirmation
     * @param string $operation Operation whose declaration chooses the allowed identity source
     * @return ActingSession Browser and person entitled to confirm the operation
     * @throws HilosException When the session is missing, the operation is unknown, or the session lookup fails
     */
    protected function actingPerson(string $acceptKey, string $operation): ActingSession
    {
        $acting = $this->acting($acceptKey);
        if ($acting->userId !== null) {
            return $acting;
        }
        $directory = Hilos::stepUpOperationDirectoryClass();
        if ($directory::get($operation)->opensOnBlockedCard) {
            $blockedUserId = Hilos::$db->sessions->findByToken($acting->sessionToken)?->blockedUserId;
            if ($blockedUserId !== null) {
                return new ActingSession($acceptKey, $acting->sessionToken, $blockedUserId);
            }
        }

        throw new ItemNotFoundForUpdateException('User session not found');
    }

    /**
     * Whether an email already belongs to an account, by any method.
     *
     * The question the identifier-first surface asks before reserving: not "is there a
     * password identity" but "is this address somebody's". An account created through
     * OAuth carries the address as a verified identity of another type (HIL-405), and
     * offering to register it would either fail at the identity write or quietly build a
     * second account for the same person; the surface sends them to sign-in instead, and
     * the profile owns adding a password to an account that has none (HIL-406).
     *
     * The pair it used to spell out is the framework's one definition of a taken address
     * now ({@see Identities::findAccountIdByEmail()}, HIL-608), and this reads it
     * rather than repeating it: while there were several spellings of the question they
     * disagreed on an address carrying an unverified password identity, and the
     * disagreement built a second account for the same person.
     *
     * @param string $email Lowercased submitted email
     * @return bool True when an account already holds the address
     * @throws HilosException When the identity lookup fails
     */
    protected function emailBelongsToAccount(string $email): bool
    {
        return Hilos::$db->identities->findAccountIdByEmail($email) !== null;
    }

    /**
     * The refusal a submit on an address gets when its session went on to hold another (HIL-2560).
     *
     * A session holds one registration, so another tab of the browser starting one on a
     * different address takes the hold away from this one. The sessions holder sends this
     * tab back to the address field when that happens; a tab that missed the frame learns it
     * here instead, at its next submit, and hears the same answer rather than "expired". A
     * hold that is gone with nothing in its place, or one on the same address, is not a move:
     * the caller's own refusal stands for those.
     *
     * @param ActingSession $acting Browser that submitted on the address
     * @param string $identifier Normalized address the submit names
     * @return ?AuthFlowOutcome The move back to the address field, or null when the session holds no other address
     * @throws HilosException When the reservation lookup fails
     */
    protected function registrationMovedOutcome(ActingSession $acting, string $identifier): ?AuthFlowOutcome
    {
        $held = new RegistrationReservationService()->findActiveForSession($acting->sessionToken);
        if ($held === null || $held->identifier === $identifier) {
            return null;
        }

        return AuthFlowOutcome::rejectTo(
            AuthFlowOutcome::CODE_REGISTRATION_MOVED,
            AuthFlowStep::IDENTIFIER,
            AuthFlowIntent::REGISTER,
            AuthMessages::REGISTRATION_MOVED,
        );
    }

    /**
     * Whether an identifier of either kind already belongs to an account (HIL-1104).
     *
     * The same question as {@see emailBelongsToAccount()}, asked by the first door that meets
     * both kinds before any code: the passkey door takes whatever stands in the field. A number
     * belongs to an account when it is somebody's phone identity - the answer the identifier
     * lookup gives for a number, and the only one a phone registration could collide with.
     *
     * @param string $kind Classification of the identifier (see IdentifierDetection::KIND_*)
     * @param string $normalized Identifier in its canonical form (lowercased address or E.164 number)
     * @return bool True when an account already holds the identifier
     * @throws HilosException When the identity lookup fails
     */
    protected function identifierBelongsToAccount(string $kind, string $normalized): bool
    {
        if ($kind === IdentifierDetection::KIND_PHONE) {
            return Hilos::$db->identities->findByIdentity(IdentityType::SMS, $normalized) !== null;
        }

        return $this->emailBelongsToAccount($normalized);
    }

    /**
     * Derives the default display name from an email address.
     *
     * Uses the local part (everything before the first `@`); the name is not an
     * identifier and stays editable later in Profile.
     *
     * @param string $email Lowercased account email
     * @return string Display name (email local part, or the whole string when no `@`)
     */
    protected function displayNameFromEmail(string $email): string
    {
        $atPosition = strpos($email, '@');

        return $atPosition === false ? $email : substr($email, 0, $atPosition);
    }

    /**
     * Names an account whose sign-in has no name fit to show: a passkey without an
     * address (HIL-1106) or a phone code (HIL-1176). The name is not unique and can
     * be changed in Profile.
     *
     * @param int $draw Non-negative number from which the six digits are derived
     * @return string Generated account name
     */
    protected function generatedAccountName(int $draw): string
    {
        return self::GENERATED_ACCOUNT_NAME_PREFIX
            . (self::GENERATED_ACCOUNT_NAME_MIN_NUMBER + $draw % self::GENERATED_ACCOUNT_NAME_NUMBER_RANGE);
    }

    /**
     * Mints the account a proven identifier earns, lands its hold and tells everyone else.
     *
     * The one ending the three proofs share - a typed registration code, a clicked link,
     * a phone code - because what a proof buys is the same whichever arrived: an account,
     * the identity this browser's hold earns, whatever the project writes about a new
     * member, a signed-in session, and a word to every other browser that was on the
     * identifier. Three copies of that order would eventually mean three different kinds
     * of member (HIL-608), which is why it is on the base of all three groups.
     *
     * The mint and the landing go in ONE transaction. They are two writes about a person
     * who does not exist yet, and the race this opens - several browsers proving one
     * address - is settled by the identity's unique key: the loser must leave no user
     * behind, since nothing has been announced yet and an orphan account nobody can sign
     * into would be the only trace of it. The loser is answered exactly as a taken address
     * is, which is what it now is.
     *
     * WHAT the account signs in with is the caller's to say (HIL-825). A password
     * registration ends on a password screen and hands the plaintext through to be hashed
     * into the identity here, at the moment the account comes into being; a link and a
     * phone code carry none, and the hold's own type names the secret-less identity they
     * earn. A caller whose hold does not name it says so itself: the way past the password
     * screen (HIL-1008) leaves a hold taken for a password and earns the mailed link.
     *
     * WHICH language and region the account is born with is read off the browser, before the
     * transaction opens (HIL-2305, {@see registrationLanguage()}): the language the tab shows and,
     * when the guest chose a variant of that language, the variant - each only while it is
     * switched on. Without one the account is born without a choice and keeps following the
     * browser's ladder; the sign-up goes through either way.
     *
     * An ending may owe the account more than its address, and then says so with
     * `$withAccount` (HIL-1104): the passkey ending writes the key the account signs in with.
     * It is called with the new user's id INSIDE the transaction, after the address landed
     * and before the commit, because an account whose key failed to store is an account
     * nobody can sign into - it has to go the way the loser of the race goes, leaving nothing.
     * What it throws rolls the landing back and reaches the caller as it was thrown.
     *
     * The sign-in, the marks on the sockets and the word to the losers are all one frame to
     * the session holder ({@see AbstractUsersLibraryAgent::announceRegistrationLanded()}):
     * the library has no session to raise and no parked socket to reach.
     *
     * A project that registers nobody (HIL-2185) is refused first, before anything is read
     * or written. The hold of each road already refuses a free identifier there
     * ({@see RegistrationReservationService::hold()}); this is the backstop for a proof that
     * reaches the landing all the same - one standing on a hold made before the project
     * closed registration.
     *
     * @param ActingSession $acting Browser the proof arrived on
     * @param string $identifier Normalized identifier the proof just settled (lowercased email or E.164)
     * @param string $displayName Name the new account is created with
     * @param ?string $themePick Guest browser's theme choice, or null when they never picked
     * @param ?string $plainPassword Password the account signs in with, or null for a way in that carries none
     * @param ?string $landAs Identity a secret-less landing earns (see IdentityType), or null to take the hold's own type
     * @param ?Closure(int): void $withAccount What else the new account is written with, given its user id, or null for nothing
     * @return ?AuthFlowOutcome Missing-consent or taken-address refusal, or null when the holder answers
     * @throws EmptyValueException When the display name is empty
     * @throws ValidationException When the project registers nobody, or the theme choice is outside the theme catalog
     * @throws InvalidFormatException When the proven identifier is neither an address nor a number
     * @throws InvalidArgumentException When the hand-off frame cannot be named or queued
     * @throws HilosException When the account, identity, project bookkeeping, or reservation write fails,
     *     or whatever `$withAccount` throws
     */
    protected function landRegistration(
        ActingSession $acting,
        string $identifier,
        string $displayName,
        ?string $themePick,
        ?string $plainPassword = null,
        ?string $landAs = null,
        ?Closure $withAccount = null,
    ): ?AuthFlowOutcome {
        if (!Hilos::authMethodDirectoryClass()::opensRegistration()) {
            throw new ValidationException(AuthMessages::REGISTRATION_CLOSED);
        }

        $acceptance = new RegistrationReservationService()->acceptanceForLanding($acting->sessionToken, $identifier);
        if ($acceptance === null || $acceptance === []) {
            return AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_CONSENT_REQUIRED,
                AuthFlowStep::CONSENT,
                AuthFlowIntent::REGISTER,
            );
        }

        $language = $this->registrationLanguage($acting);
        Database::transactionStart();
        try {
            $userId = $this->library->createUser($displayName, $themePick, $language?->languageId, $language?->localeId);
            $this->library->legalAcceptanceCommands()->record($userId, $acceptance);
            $losers = new RegistrationReservationService()
                ->confirmProvenAddress($acting->sessionToken, $identifier, $userId, $plainPassword, $landAs);
            if ($withAccount !== null) {
                $withAccount($userId);
            }
            Database::transactionCommit();
        } catch (DuplicateValueException) {
            $this->endFailedLanding();

            return AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_IDENTIFIER_TAKEN,
                AuthFlowStep::IDENTIFIER,
                AuthFlowIntent::LOGIN,
                AuthMessages::IDENTIFIER_TAKEN,
            );
        } catch (HilosException $failure) {
            $this->endFailedLanding();

            throw $failure;
        }

        $this->library->afterUserCreated($userId, $identifier);
        $this->library->announceRegistrationLanded(
            $acting,
            $identifier,
            $userId,
            $losers,
            AuthFlowOutcome::moveTo(AuthFlowStep::DONE, AuthFlowIntent::REGISTER),
        );

        return null;
    }

    /**
     * Mints an account without landing an address hold, with the way in the caller writes (HIL-1104, HIL-1235).
     *
     * The ending of the passkey door without a code or a provider's first sign-in.
     * The passkey road has no address; the provider road may write its reported address
     * through `$withAccount`, but neither road lands an address hold.
     *
     * So this is {@see landRegistration()} without the address. The mint and the way in go in ONE
     * transaction for the same reason the landing's do: an account without its key is an account
     * nobody will ever sign into. No other browser is told anything - the address was not taken,
     * so whoever else is registering it is still registering it - and only this browser's own
     * hold, if it had one on an address it never proved, is dropped: it names a registration this
     * browser is no longer running.
     *
     * The sign-in is a grant rather than a landing: there is no address for the holder to settle
     * and no loser to tell. It carries the same registered mark and done outcome as the landing.
     *
     * The account is born with the language and region the landing gives it - the paragraph
     * "WHICH language" of {@see landRegistration()}.
     *
     * A project that registers nobody (HIL-2185) is refused first, before anything is read or
     * written, as the landing refuses it. Here it is no backstop: a provider's first sign-in
     * holds nothing and passes no action the lock refuses, so this is the one place that closes
     * a provider the project declared without wiring it - the start refuses only a wired one
     * ({@see Hilos::refuseClosedRegistrationWithSelfRegisteringMethods()}). The passkey road
     * without a code is refused earlier, by the lock ({@see AuthMethodGate}).
     *
     * @param ActingSession $acting Browser that asked for the account
     * @param string $identifier Sign-in method identifier, handed to the project's new-member bookkeeping
     * @param string $displayName Name the new account is created with
     * @param ?string $themePick Guest browser's theme choice, or null when they never picked
     * @param Closure(int): void $withAccount The way in the new account is written with, given its user id
     * @param array<string, string> $acceptedRevisions Accepted boundary map from the final passkey action
     * @throws EmptyValueException When the display name is empty
     * @throws ValidationException When the project registers nobody, or the theme choice is outside the theme catalog
     * @throws InvalidArgumentException When the grant frame cannot be named or queued
     * @throws HilosException When the account, project bookkeeping, or reservation write fails, or whatever
     *     `$withAccount` throws
     * @throws JsonException When a saved merge result cannot be decoded
     */
    protected function landAccountWithoutHold(
        ActingSession $acting,
        string $identifier,
        string $displayName,
        ?string $themePick,
        Closure $withAccount,
        array $acceptedRevisions,
    ): void {
        if (!Hilos::authMethodDirectoryClass()::opensRegistration()) {
            throw new ValidationException(AuthMessages::REGISTRATION_CLOSED);
        }

        $language = $this->registrationLanguage($acting);
        Database::transactionStart();
        try {
            $userId = $this->library->createUser($displayName, $themePick, $language?->languageId, $language?->localeId);
            $this->library->legalAcceptanceCommands()->record($userId, $acceptedRevisions);
            $withAccount($userId);
            Database::transactionCommit();
        } catch (HilosException $failure) {
            $this->endFailedLanding();

            throw $failure;
        }

        $this->library->afterUserCreated($userId, $identifier);
        new RegistrationReservationService()->release($acting->sessionToken);
        $this->library->grantSession(
            $acting,
            $userId,
            SessionAck::REGISTERED,
            AuthFlowOutcome::moveTo(AuthFlowStep::DONE, AuthFlowIntent::REGISTER),
        );
    }

    /**
     * Names the language and the region a new account is born with (HIL-2305).
     *
     * The language is the one on the screen: the active language of the tab the landing arrived
     * on, whichever step of the ladder gave it - a choice, the browser, the country, the address,
     * the default language. The region is only a variant the guest chose of that same language;
     * one chosen for another language does not follow a language the screen no longer shows.
     *
     * What is not offered right now is not written: {@see AbstractUsersLibraryAgent::createUser()}
     * refuses an unavailable pair inside the landing transaction (HIL-2300), and a registration is
     * never turned away over its language. A switched-off region drops to the language alone; a
     * switched-off language - or a project without I18N - gives the account no choice at all.
     *
     * @param ActingSession $acting Browser the landing arrived on
     * @return ?LanguageChoice Pair the account is created with, or null when it is born without one
     * @throws HilosException When the browser session or the reference collections cannot be read
     */
    private function registrationLanguage(ActingSession $acting): ?LanguageChoice
    {
        if (!Hilos::hasFeature(HilosFeature::I18N)) {
            return null;
        }
        $languageId = Hilos::$rt?->sessionConnectionsSource()?->get($acting->acceptKey)?->languageId;
        if ($languageId === null) {
            return null;
        }
        $session = Hilos::$db->sessions->findByToken($acting->sessionToken);
        $localeId = $session?->languageId === $languageId ? $session->localeId : null;
        if ($localeId !== null && !LanguageChoiceAvailability::isChoosable($languageId, $localeId)) {
            $localeId = null;
        }
        if (!LanguageChoiceAvailability::isChoosable($languageId, null)) {
            return null;
        }

        return new LanguageChoice($languageId, $localeId);
    }

    /**
     * Ends the landing transaction after a failure, whichever failure it was.
     *
     * Every way out of {@see landRegistration()} and {@see landAccountWithoutHold()} that is
     * not a commit goes through here, because the connection under it belongs to the WORKER and
     * outlives the action: the router answers the caller and keeps the worker running, so a
     * transaction left open
     * would quietly take in every later write that worker makes and would in the end be
     * committed by an unrelated BEGIN - together with the orphan account that has no
     * identity, which is the very thing this transaction exists to prevent.
     *
     * A rollback that fails on its own is written to the log, and the failure that
     * ended the landing is not replaced by it.
     */
    private function endFailedLanding(): void
    {
        Database::transactionRollbackSilent();
    }
}
