<?php

declare(strict_types=1);

namespace Hilos\Auth\Library\Command;

use Hilos\Auth\AccountOperation\AccountMergeAccess;
use Hilos\Auth\StepUp\StepUpMethod;
use Hilos\Auth\Exception\PasswordTooCommonException;
use Hilos\Auth\Flow\AuthFlowIntent;
use Hilos\Auth\Flow\AuthFlowOutcome;
use Hilos\Auth\Flow\AuthFlowStep;
use Hilos\Auth\Library\DTO\CancelRegistrationActionDTO;
use Hilos\Auth\Library\DTO\CompleteRegistrationActionDTO;
use Hilos\Auth\Library\DTO\CompleteRegistrationPasswordlessActionDTO;
use Hilos\Auth\Library\DTO\ConfirmRegisterActionDTO;
use Hilos\Auth\Library\DTO\LoginActionDTO;
use Hilos\Auth\Library\DTO\RegisterActionDTO;
use Hilos\Auth\Library\DTO\RequestRegisterConfirmActionDTO;
use Hilos\Auth\PasswordPolicy;
use Hilos\Auth\Registration\RegistrationReservationService;
use Hilos\Auth\Registration\RegistrationConsent;
use Hilos\Auth\Verification\VerificationService;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Exception\EmptyValueException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Exception\ValueTooShortException;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Verification\VerificationType;
use Hilos\Fs\FsException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\State\Item\HilosCodeSendAttempt as StateHilosCodeSendAttempt;
use Hilos\Users\DTO\UserPasswordRehashSignalData;
use JsonException;
use Random\RandomException;

/**
 * The password door: signing in with one, and the registration that mints one (HIL-622).
 *
 * One group because they are one ceremony seen from two sides - the address either has a
 * password identity behind it or is about to get one - and because both of them read the
 * same "is this address somebody's" before deciding anything.
 *
 * Registration is THREE submits and only the last of them writes the account (HIL-825). The
 * first reserves the address for this browser and asks for a code; the code proves the
 * address and leaves that proof on the hold; the password saved afterwards is what mints
 * the user, its verified identity and the credential all at once. So nothing half-made
 * exists at any point between them - no account without a way in, and no stored secret for
 * an account that was never created.
 */
final class PasswordCommands extends AbstractLibraryCommands
{
    /**
     * Signs a session in with an email and a password.
     *
     * Three sentences instead of one generic refusal (HIL-414): no account, an account
     * with no password, a wrong password. The generic one was there to hide which
     * addresses have accounts, and the live lookup in front of this form answers exactly
     * that question now - so vagueness withheld nothing and only left the person guessing
     * which half of what they typed was wrong.
     *
     * The address names the PERSON and the secret is theirs, not the address's (HIL-692).
     * It used to ask for "the password of this address", which meant a second address -
     * one that arrived by a merge, say - showed a password field that always answered
     * "this account has no password", with nothing the person could type to change that.
     * The three sentences are unchanged; what moved is what each is computed from.
     *
     * The hash is re-computed when the cost parameters have moved on, which is the one
     * write a successful login asks for - and it is not written here: the person's agent
     * writes it (HIL-1405), handed the new hash rather than the password, and the sign-in
     * goes on when it answers ({@see finishLogin()}). A hash already current - nearly every
     * login - wakes no agent. Everything else about becoming that user - the rotated token,
     * the re-pointed sockets, the answer to this action - belongs to the session holder and
     * leaves in the grant frame.
     *
     * @param string $acceptKey Accept key the action arrived on
     * @param LoginActionDTO $dto Parsed login payload (email, password)
     * @throws ItemNotFoundForUpdateException When the acting connection has no session
     * @throws ValidationException When the address, the account or the password refuses, or the person cannot be addressed
     * @throws InvalidArgumentException When the grant or the ask frame cannot be named or queued
     * @throws HilosException When the identity lookup fails
     * @throws JsonException When a saved merge result cannot be decoded
     */
    public function login(string $acceptKey, LoginActionDTO $dto): void
    {
        $acting = $this->acting($acceptKey);

        $email = strtolower($dto->email);
        $userId = $email !== ''
            ? Hilos::$db->identities->findAccountIdByEmail($email)
            : null;

        if ($userId === null) {
            throw new ValidationException(AuthMessages::UNKNOWN_EMAIL);
        }

        AccountMergeAccess::requireSignIn($userId);
        $identity = Hilos::$db->identities->findPasswordByUser($userId);
        if ($identity === null) {
            throw new ValidationException(AuthMessages::NO_PASSWORD);
        }

        if (!$identity->verifyPassword($dto->password)) {
            throw new ValidationException(AuthMessages::WRONG_PASSWORD);
        }

        if (AccountMergeAccess::reservation($userId) === null && $identity->passwordNeedsRehash()) {
            $this->library->askPersonAgent($userId, HilosSignalConstants::HILOS_USER_PASSWORD_REHASH, new UserPasswordRehashSignalData(
                userId: $userId,
                identityId: (int)$identity->id,
                passwordHash: Hilos::$db->identities->hashPassword($dto->password),
                replySignal: HilosSignalConstants::HILOS_USER_PASSWORD_REHASH_DONE,
                acceptKey: $acceptKey,
                requestId: $this->library->currentActionRequestId(),
                action: $this->library->runningAction(),
                successMessage: null,
            ));

            return;
        }

        $this->library->grantSession($acting, $userId, provenBy: StepUpMethod::PASSWORD);
    }

    /**
     * Signs the session in once the person's agent has stored the fresh hash (HIL-1405).
     *
     * The continuation of {@see login()} on the agent's answer; the session is read again off
     * the connection, which may have gone in between.
     *
     * @param UserPasswordRehashSignalData $ask The ask the agent answered
     * @throws ItemNotFoundForUpdateException When the asking connection has no session any more
     * @throws InvalidArgumentException When the grant frame cannot be named or queued
     * @throws HilosException When the merge reservation cannot be read or refuses the operation
     * @throws JsonException When a saved merge result cannot be decoded
     */
    public function finishLogin(UserPasswordRehashSignalData $ask): void
    {
        AccountMergeAccess::requireSignIn($ask->userId);
        $this->library->grantSession($this->acting($ask->acceptKey), $ask->userId, provenBy: StepUpMethod::PASSWORD);
    }

    /**
     * Reserves an email for a new account and sends the code that will create it.
     *
     * The submit registers nobody (HIL-415), and since HIL-825 it does not even carry a
     * password: the address is all it asks for. It validates, then holds the address for
     * THIS BROWSER for a TTL and asks for one confirmation code. What the surface is told
     * back is where to go next:
     * - the address is free: the code step, with the moment a re-send is allowed. That
     *   holds whether or not somebody else is registering the same address - this browser
     *   gets a hold of its own (HIL-608) and the first to SAVE A PASSWORD wins the account
     *   (HIL-825), while the send gate decides whether a second letter is owed;
     * - the address belongs to an account: not an error the person has to read and
     *   retype, but a move to the identifier step under the sign-in intent. Registration
     *   legitimately reveals a taken address (that is a login concern, not one here).
     *
     * The gate's verdict is passed on rather than hidden. A cooldown answers the honest
     * seconds - it is the same letter, already in the inbox - and only the window cap
     * refuses out loud. Silence here is what stranded the second person to start on a
     * code screen with nothing coming.
     *
     * The connection is parked as a waiter before returning, so it is reachable by the
     * converge broadcast whoever finishes the registration first.
     *
     * @param string $acceptKey Accept key the action arrived on
     * @param RegisterActionDTO $dto Parsed register payload (email)
     * @return AuthFlowOutcome Where the surface goes next
     * @throws ItemNotFoundForUpdateException When the acting connection has no session
     * @throws EmptyValueException When the email is empty
     * @throws InvalidFormatException When the email is not a valid address
     * @throws RandomException When the platform CSPRNG cannot produce a code
     * @throws InvalidArgumentException When the hand-off frame cannot be named or queued
     * @throws HilosException When identity lookup, the reservation, or the runtime write fails
     */
    public function register(string $acceptKey, RegisterActionDTO $dto): AuthFlowOutcome
    {
        $acting = $this->acting($acceptKey);

        $email = strtolower($dto->email);
        if ($email === '') {
            throw new EmptyValueException('Email is required');
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidFormatException('Enter a valid email address');
        }

        if ($this->emailBelongsToAccount($email)) {
            return AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_IDENTIFIER_TAKEN,
                AuthFlowStep::IDENTIFIER,
                AuthFlowIntent::LOGIN,
                AuthMessages::IDENTIFIER_TAKEN,
            );
        }

        $service = new RegistrationReservationService();
        $accepted = $dto->acceptedRevisions ?? $service->ownAcceptance($acting->sessionToken, $email);
        $refusal = RegistrationConsent::refusal($accepted);
        if ($refusal !== null) {
            return $refusal;
        }

        $ticket = $this->openCodeSendLine($acting, StateHilosCodeSendAttempt::CHANNEL_EMAIL);
        $outcome = $service->reserve(
            IdentityType::PASSWORD,
            $acting->sessionToken,
            $email,
            $ticket,
            $accepted,
        );
        $this->closeRefusedCodeSendLine($ticket, StateHilosCodeSendAttempt::CHANNEL_EMAIL, $outcome);

        $this->parkRegistrationWait($acting, $email);

        if ($outcome->capReached) {
            return AuthFlowOutcome::refuse(AuthFlowOutcome::CODE_SEND_CAP_REACHED, AuthMessages::SEND_CAP);
        }

        $verification = new VerificationService();

        return AuthFlowOutcome::moveTo(
            AuthFlowStep::CODE,
            AuthFlowIntent::REGISTER,
            $verification->resendAllowedAt(VerificationType::REGISTER_CONFIRM, $email),
            $verification->activeExpiresAt(VerificationType::REGISTER_CONFIRM, $email),
        );
    }

    /**
     * Re-sends the confirmation code of a pending registration.
     *
     * The resend button on the code screen (HIL-415). It is not a second registration:
     * THIS BROWSER's hold on the address is what decides whether there is anything to
     * re-send (HIL-608), and when it is gone the surface is sent to the screen that says
     * the code is dead and offers a new one (HIL-828), under a code of its own rather than
     * told "no". Unless the ADDRESS is what has gone, which this method asks before
     * anything else and answers as a move to sign-in (HIL-833): a code screen offering
     * another code for an address somebody else now owns is a circle, not a way out. It
     * is not sent BACK to the address field: the way out of a code that ran out is one
     * button, and the address is still the one the person came with. A resend inside the
     * cooldown sends nothing and answers with the seconds still to wait - the countdown
     * the screen draws.
     *
     * The hold is pushed out only when a code actually went out, so a button mashed
     * inside the cooldown moves nothing. What stops the patient caller - the one that
     * presses once per cooldown, forever, keeping the address held and its owner mailed -
     * is the window cap inside the send gate (HIL-421). It refuses out loud here rather
     * than counting down, because no wait short enough to draw would bring the button back.
     *
     * Any browser holding the address may press it: the cooldown belongs to the address,
     * not to the session, so a second registering browser presses into the same countdown
     * - and pressing re-parks the presser so a converge reaches it either way.
     *
     * @param string $acceptKey Accept key the action arrived on
     * @param RequestRegisterConfirmActionDTO $dto Parsed resend payload (email)
     * @return AuthFlowOutcome Where the surface goes next
     * @throws ItemNotFoundForUpdateException When the acting connection has no session
     * @throws RandomException When the platform CSPRNG cannot produce a code
     * @throws InvalidArgumentException When the hand-off frame cannot be named or queued
     * @throws HilosException When an identity lookup, the reservation, verification, or runtime write fails
     */
    public function requestRegisterConfirm(string $acceptKey, RequestRegisterConfirmActionDTO $dto): AuthFlowOutcome
    {
        $acting = $this->acting($acceptKey);

        $email = strtolower($dto->email);

        // The same question the code submit asks first, for the same reason (HIL-833): a
        // resend pressed the moment somebody else finished registering this address would
        // otherwise answer "the registration expired" and offer a new code for an address
        // that can never be registered again. Asked before the send gate, so no letter
        // goes out for it either.
        if ($this->emailBelongsToAccount($email)) {
            return AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_IDENTIFIER_TAKEN,
                AuthFlowStep::IDENTIFIER,
                AuthFlowIntent::LOGIN,
                AuthMessages::IDENTIFIER_TAKEN,
            );
        }

        $reservations = new RegistrationReservationService();
        if ($reservations->findActiveForSession($acting->sessionToken)?->identifier !== $email) {
            return $this->registrationMovedOutcome($acting, $email) ?? AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_RESERVATION_EXPIRED,
                AuthFlowStep::CODE_EXPIRED,
                AuthFlowIntent::REGISTER,
                AuthMessages::RESERVATION_EXPIRED,
            );
        }

        $verification = new VerificationService();
        $ticket = $this->openCodeSendLine($acting, StateHilosCodeSendAttempt::CHANNEL_EMAIL);
        $outcome = $verification->issue(
            VerificationType::REGISTER_CONFIRM,
            $email,
            null,
            $ticket,
        );
        $this->closeRefusedCodeSendLine($ticket, StateHilosCodeSendAttempt::CHANNEL_EMAIL, $outcome);
        if ($outcome->sent) {
            $reservations->extendTo($acting->sessionToken);
        }

        // Parked before the cap is answered, unlike the expired hold above: a capped
        // resend leaves the person ON the code screen, so the converge still has to
        // reach them when somebody else redeems the address.
        $this->parkRegistrationWait($acting, $email);

        if ($outcome->capReached) {
            return AuthFlowOutcome::refuse(AuthFlowOutcome::CODE_SEND_CAP_REACHED, AuthMessages::SEND_CAP);
        }

        return AuthFlowOutcome::moveTo(
            AuthFlowStep::CODE,
            AuthFlowIntent::REGISTER,
            $verification->resendAllowedAt(VerificationType::REGISTER_CONFIRM, $email),
            $verification->activeExpiresAt(VerificationType::REGISTER_CONFIRM, $email),
        );
    }

    /**
     * Confirms a reserved registration: proves the address and opens the password step.
     *
     * The moment the address becomes provably this person's (HIL-415, HIL-825). It does
     * NOT create the account: between the code and a chosen password there would stand a
     * real account with a proven address and no way to sign into it. So what the accepted
     * code produces is a mark on the hold and a move to the password screen, and the user,
     * the verified identity and the credential are all written together when that screen
     * is submitted ({@see completeRegistration()}).
     *
     * The code is still spent, single-use as ever. It can be, precisely because the proof
     * moved off it and onto the hold, where it outlives a reload and a closed tab; the
     * hold is pushed out to a full TTL in the same breath, since from here it holds an
     * address while somebody invents a password rather than a letter in transit.
     *
     * Four answers, and the difference between the middle two is the whole point of the
     * design: a wrong code is an inline error that leaves the person on the code screen
     * to try again, while a hold that ran out is not their mistake at all and moves the
     * surface to the screen that says so and offers a new code (HIL-828), with a reason
     * of its own.
     *
     * The hold that has to be there is THIS BROWSER's, on THIS address (HIL-608). A code
     * typed where no such hold stands proves nothing, whoever is registering the address
     * elsewhere: the letter went to the inbox, so the person reading it can register the
     * address in their own browser, but they cannot finish somebody else's attempt.
     *
     * The fourth is the address having become somebody's while it was held, and it is asked
     * FIRST (HIL-833). The hold keeps a SECOND registration off the address, not an account
     * arriving by another road - an OAuth sign-in mints one from a verified email of its own
     * type (HIL-405), and that identity does not collide with the password one written
     * later. So the question the submit asked is asked again, and answered the same way: not
     * an error to retype, but a move to sign-in. Without it a person would be sent to choose
     * a password for an address that is already somebody's.
     *
     * Its place at the top is what the browser that lost the race by a fraction of a second
     * hears. The winner's landing takes the loser's hold away, so asking the hold first
     * answered every such person "the registration expired" and offered them a new code -
     * a sentence that is wrong about the letter they are holding and a button that walks
     * them back to the same taken address. Whichever of the two records noticed it, an
     * address that is somebody's is answered as somebody's.
     *
     * The OTHER browsers racing this address are not touched here, and that is the whole
     * of what moved with the password: the address belongs to nobody yet, so there is
     * nothing to take from them. The race is settled at the save instead, by whoever
     * finishes first ({@see AbstractLibraryCommands::landRegistration()}).
     *
     * Nothing is answered from here: the proof is a fact about the BROWSER, so the session
     * holder moves this browser's other tabs onto the password step and answers the
     * submitting one LAST.
     *
     * @param string $acceptKey Accept key the action arrived on
     * @param ConfirmRegisterActionDTO $dto Parsed confirm payload (email, code)
     * @return ?AuthFlowOutcome Where the surface goes next, or null when the session holder answers
     * @throws ItemNotFoundForUpdateException When the acting connection has no session
     * @throws ValidationException When the code is wrong, expired, or exhausted
     * @throws InvalidArgumentException When the hand-off frame cannot be named or queued
     * @throws HilosException When the reservation write or an identity lookup fails
     */
    public function confirmRegister(string $acceptKey, ConfirmRegisterActionDTO $dto): ?AuthFlowOutcome
    {
        $acting = $this->acting($acceptKey);

        $email = strtolower($dto->email);

        // Asked here too, not only at the submit: the hold blocks another registration
        // on the address, not an account that arrived by another road while it stood.
        // Asked BEFORE the hold since HIL-833, and the order is the answer this browser
        // gets when it lost the race by a fraction of a second. Its own hold is gone by
        // then - the winner's landing released it - so the hold check answered first and
        // said the registration had expired, which is untrue twice over: the code in the
        // letter is alive, and the new one that screen offers would walk the same circle
        // back to the same taken address. An address that has become somebody's is
        // somebody's whichever record noticed it, so that is what is said.
        if ($this->emailBelongsToAccount($email)) {
            return AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_IDENTIFIER_TAKEN,
                AuthFlowStep::IDENTIFIER,
                AuthFlowIntent::LOGIN,
                AuthMessages::IDENTIFIER_TAKEN,
            );
        }

        $reservations = new RegistrationReservationService();
        if ($reservations->findActiveForSession($acting->sessionToken)?->identifier !== $email) {
            return $this->registrationMovedOutcome($acting, $email) ?? AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_RESERVATION_EXPIRED,
                AuthFlowStep::CODE_EXPIRED,
                AuthFlowIntent::REGISTER,
                AuthMessages::RESERVATION_EXPIRED,
            );
        }

        if (!$reservations->verifyCode($email, $dto->code)) {
            throw new ValidationException(AuthMessages::INVALID_CODE);
        }

        if (!$reservations->markProven($acting->sessionToken, $email)) {
            // The hold was checked at the top of this method and went away since - swept,
            // or evicted by another socket of this browser submitting a different address.
            // A hold taken on another address answers as the move it was; one that is simply
            // gone gets the answer an expired hold gets.
            return $this->registrationMovedOutcome($acting, $email) ?? AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_RESERVATION_EXPIRED,
                AuthFlowStep::CODE_EXPIRED,
                AuthFlowIntent::REGISTER,
                AuthMessages::RESERVATION_EXPIRED,
            );
        }

        $this->library->announceRegistrationProven(
            $acting,
            $email,
            AuthFlowOutcome::moveTo(AuthFlowStep::SET_PASSWORD, AuthFlowIntent::REGISTER),
        );

        return null;
    }

    /**
     * Saves the first password of a proved registration, which is what creates the account.
     *
     * The submit the whole leaf exists for (HIL-825). The user, its VERIFIED password
     * identity and whatever the project writes about a new member are all written here, in
     * one transaction, from a plaintext that has never been stored anywhere: until this
     * moment a registration is a held address and a mark saying its code came back.
     *
     * The address comes off the proved hold and never off the payload, exactly as in
     * {@see RecoveryCommands::completePasswordReset()} - a password screen that could name
     * an address would be a way to take one somebody else proved.
     *
     * Five answers, in the order they are asked. No proved hold - it ran out, it was
     * evicted, or this browser never had one - is not the person's mistake and rolls the
     * surface back to the address field. A password under the minimum is an ordinary
     * error on the field; the check lives here now because before this leaf there was no
     * password to check at the submit. A common password is refused by an ordinary reply,
     * leaving the proved hold intact. The address having become somebody's while the
     * password was being chosen is a move to sign-in, not an error to retype. Everything
     * else lands.
     *
     * This is also where the race between browsers is settled, and it moved here with the
     * account (HIL-608 settled it at the code). Several browsers may prove one address -
     * the letter reaches the inbox, not the browser - and the one that saves a password
     * first takes it; the rest are answered exactly as a taken address is, by
     * {@see AbstractLibraryCommands::landRegistration()} catching the duplicate identity.
     *
     * @param string $acceptKey Accept key the action arrived on
     * @param CompleteRegistrationActionDTO $dto Parsed complete payload (password)
     * @return ?AuthFlowOutcome Where the surface goes next, or null when the session holder answers
     * @throws ItemNotFoundForUpdateException When the acting connection has no session
     * @throws ValueTooShortException When the password is too short
     * @throws FsException When the framework password list cannot be read
     * @throws EmptyValueException When the display name the new account is created with is empty
     * @throws ValidationException When the project registers nobody, or the theme choice is outside the theme catalog
     * @throws InvalidFormatException When the proved address is not a valid identifier
     * @throws InvalidArgumentException When the landing frame cannot be named or queued
     * @throws HilosException When the account, identity, project bookkeeping, or reservation write fails
     */
    public function completeRegistration(string $acceptKey, CompleteRegistrationActionDTO $dto): ?AuthFlowOutcome
    {
        $acting = $this->acting($acceptKey);

        $email = new RegistrationReservationService()->findProvenForSession($acting->sessionToken)?->identifier;
        if ($email === null) {
            return AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_RESERVATION_EXPIRED,
                AuthFlowStep::IDENTIFIER,
                AuthFlowIntent::REGISTER,
                AuthMessages::RESERVATION_EXPIRED,
            );
        }

        // Nothing to be unchanged from: this submit mints a NEW account, so there is no
        // current password of its own for the new one to already be. Whether the ADDRESS
        // gained an account meanwhile is a different question, and the block below is the
        // one that asks it.
        try {
            PasswordPolicy::assertValid($dto->password, false);
        } catch (PasswordTooCommonException $exception) {
            return AuthFlowOutcome::refuse(AuthFlowOutcome::CODE_PASSWORD_TOO_COMMON, $exception->getMessage());
        }

        // Asked once more, for the reason it is asked at the code: the hold keeps a second
        // REGISTRATION off the address, not an account that arrived by another road while
        // somebody was choosing a password.
        if ($this->emailBelongsToAccount($email)) {
            return AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_IDENTIFIER_TAKEN,
                AuthFlowStep::IDENTIFIER,
                AuthFlowIntent::LOGIN,
                AuthMessages::IDENTIFIER_TAKEN,
            );
        }

        return $this->landRegistration(
            $acting,
            $email,
            $this->displayNameFromEmail($email),
            $dto->themePick,
            $dto->password,
        );
    }

    /**
     * Creates the account of a proved registration with no password at all.
     *
     * The second ending of the same screen (HIL-1008). The choice between a password and
     * none belongs here and not at the address field: at the address field both roads
     * mail the same address, and the difference between them only exists once the address
     * is proved. The surface offers this exit only where the new account would have a way
     * back in - a passwordless method the project mounted, and an installation that can
     * mail it.
     *
     * No second letter is spent, and none is needed: the address was proved by the code
     * this screen was reached with.
     *
     * The account lands as a MAGIC-LINK identity, and the landing is told so rather than
     * left to read it off the hold: this hold was taken for a password
     * ({@see register()}), and a secret-less landing that trusted its type would refuse
     * itself. Which identity it is, is not a choice made here - it is the one the surface
     * gated the exit on, since an account with no way back in is the thing that gate
     * exists to prevent.
     *
     * The same answers as {@see completeRegistration()}, minus the one about a password
     * that is not there. No proved hold rolls the surface back to the address field; the
     * address having become somebody's while the person was reading the screen is a move
     * to sign-in, and the race between browsers is settled where it is settled for the
     * password road, by {@see AbstractLibraryCommands::landRegistration()} catching the
     * duplicate identity.
     *
     * @param string $acceptKey Accept key the action arrived on
     * @param CompleteRegistrationPasswordlessActionDTO $dto Parsed complete payload (theme choice only)
     * @return ?AuthFlowOutcome Where the surface goes next, or null when the session holder answers
     * @throws ItemNotFoundForUpdateException When the acting connection has no session
     * @throws EmptyValueException When the display name the new account is created with is empty
     * @throws ValidationException When the project registers nobody, or the theme choice is outside the theme catalog
     * @throws InvalidFormatException When the proved address is not a valid identifier
     * @throws InvalidArgumentException When the landing frame cannot be named or queued
     * @throws HilosException When the account, identity, project bookkeeping, or reservation write fails
     */
    public function completeRegistrationPasswordless(
        string $acceptKey,
        CompleteRegistrationPasswordlessActionDTO $dto,
    ): ?AuthFlowOutcome {
        $acting = $this->acting($acceptKey);

        $email = new RegistrationReservationService()->findProvenForSession($acting->sessionToken)?->identifier;
        if ($email === null) {
            return AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_RESERVATION_EXPIRED,
                AuthFlowStep::IDENTIFIER,
                AuthFlowIntent::REGISTER,
                AuthMessages::RESERVATION_EXPIRED,
            );
        }

        // Asked once more, for the reason it is asked at the code: the hold keeps a second
        // REGISTRATION off the address, not an account that arrived by another road while
        // somebody was choosing between a password and none.
        if ($this->emailBelongsToAccount($email)) {
            return AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_IDENTIFIER_TAKEN,
                AuthFlowStep::IDENTIFIER,
                AuthFlowIntent::LOGIN,
                AuthMessages::IDENTIFIER_TAKEN,
            );
        }

        return $this->landRegistration(
            $acting,
            $email,
            $this->displayNameFromEmail($email),
            $dto->themePick,
            landAs: IdentityType::MAGIC_LINK,
        );
    }

    /**
     * Ends what this session was waiting on, and frees the identifier it was holding.
     *
     * The way off a code screen (HIL-486), whichever intent opened it. It forgets the wait -
     * the durable memory and the parked sockets alike - so this session's tabs go to the
     * identifier field together, and a reconnect is answered with no step at all. The holder
     * forgets the session's wait on a password recovery too, grant included (HIL-1319).
     *
     * The hold goes with it (HIL-829), and the two events that used to share this door are
     * why. PRESSING the way out says the registration is not wanted, so the address is freed
     * and typing it again starts a fresh one. Walking away in SILENCE says nothing and sends
     * nothing: that hold stands, the returning browser is put back on its own code screen by
     * the lookup alone without spending a second letter (HIL-608), and the sweep collects it
     * when the time runs out.
     *
     * Freed HERE rather than in the holder, because the reservations are this library's to
     * write and the holder declares no ownership of them at all. And BEFORE the hand-off,
     * because a hold that outlives the return to the identifier field answers the very next
     * lookup with the code screen again - which reads as a cancel that did not work.
     *
     * Only this browser's own hold is touched: another session waiting on the same identifier
     * is still waiting on it, and a session holding nothing is a no-op.
     *
     * @param string $acceptKey Accept key the action arrived on
     * @param CancelRegistrationActionDTO $dto Parsed cancel payload (no fields)
     * @throws ItemNotFoundForUpdateException When the acting connection has no session
     * @throws InvalidArgumentException When the hand-off frame cannot be named or queued
     * @throws HilosException When the reservation delete or the durable release fails
     */
    public function cancelRegistration(string $acceptKey, CancelRegistrationActionDTO $dto): void
    {
        $acting = $this->acting($acceptKey);

        new RegistrationReservationService()->release($acting->sessionToken);

        $this->library->announceRegistrationCanceled(
            $acting,
            AuthFlowOutcome::moveTo(AuthFlowStep::IDENTIFIER, AuthFlowIntent::REGISTER),
        );
    }

    /**
     * Parks this browser on an address it is registering - by telling the session holder so.
     *
     * One wait with two halves: the parked socket is what a converge reaches while the tab is
     * open, and the row on the session is what answers a reconnect with the code screen it left.
     * Both are the holder's to write since HIL-1044 - it is the one that writes what a browser
     * waits on - so this library sends the frame and writes neither. It used to add the waiter
     * row and write the session column itself (HIL-685), under a co-ownership of the waiters and
     * a borrowed claim on sessions that are both gone now. Two callers do this identically and a
     * third would have.
     *
     * @param ActingSession $acting Browser being parked
     * @param string $identifier Normalized address it is registering
     * @throws InvalidArgumentException When the hand-off frame cannot be named or queued
     */
    private function parkRegistrationWait(ActingSession $acting, string $identifier): void
    {
        $this->library->announceRegistrationWaitMoved($acting, $identifier);
    }
}
