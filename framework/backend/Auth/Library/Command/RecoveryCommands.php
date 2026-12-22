<?php

declare(strict_types=1);

namespace Hilos\Auth\Library\Command;

use Hilos\Auth\AccountOperation\AccountMergeAccess;
use Hilos\Auth\Exception\PasswordTooCommonException;
use Hilos\Auth\Exception\PasswordUnchangedException;
use Hilos\Auth\Flow\AuthFlowIntent;
use Hilos\Auth\Flow\AuthFlowOutcome;
use Hilos\Auth\Flow\AuthFlowStep;
use Hilos\Auth\Library\DTO\CompletePasswordResetActionDTO;
use Hilos\Auth\Library\DTO\ConfirmPasswordResetActionDTO;
use Hilos\Auth\Library\DTO\RequestPasswordResetActionDTO;
use Hilos\Auth\Recovery\PasswordRecoveryService;
use Hilos\Auth\Verification\VerificationService;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Exception\ValueTooShortException;
use Hilos\Database\Verification\VerificationType;
use Hilos\Fs\FsException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\State\Item\HilosCodeSendAttempt as StateHilosCodeSendAttempt;
use Hilos\Users\DTO\UserPasswordResetSignalData;
use JsonException;
use Random\RandomException;

/**
 * Getting an account back when its password is gone (HIL-416, HIL-622).
 *
 * THREE submits and the split between them is the design: ask for a code, prove the
 * code, save the password. The middle one deliberately does not spend the code and does
 * not set anything - the password is not on the wire yet - it hands out a grant, and the
 * last one is the only step that writes a secret.
 *
 * The grant is written on the SESSION rather than on the socket that earned it, which is
 * what makes every tab of the browser move to the password step together and no other
 * device move at all.
 */
final class RecoveryCommands extends AbstractLibraryCommands
{
    /**
     * Issues a password-reset code, or says there is no password to reset.
     *
     * The second anti-enumeration stub the identifier-first epic removed (HIL-414): an
     * address with no password used to be answered with the same silent success as a real
     * one, so somebody whose account was built by a link, a provider or a phone waited for
     * a letter that was never sent. It refuses out loud now, and the constant-time dummy
     * hash that hid the difference went with it. Nothing is disclosed by that which the
     * lookup in front of the form does not already answer.
     *
     * It answers the send gate's verdict (HIL-421): the moment the button comes back, or a
     * refusal when too many codes already went to this address. The surface moves nowhere
     * either way - the person is on the screen the code belongs to.
     *
     * The connection is parked as a recovery waiter before returning, and that is also
     * what makes a second device cheap: the cooldown answers it with a countdown off the
     * code that is already in the inbox rather than mailing another, and the same call
     * puts it where the converge broadcast can reach it. Nothing is parked for a send the
     * cap refused - no code went out for that session to wait on.
     *
     * @param string $acceptKey Accept key the action arrived on
     * @param RequestPasswordResetActionDTO $dto Parsed request payload (email)
     * @return AuthFlowOutcome Moments the resend gate opens and the code dies, or the cap refusal
     * @throws ItemNotFoundForUpdateException When the acting connection has no session
     * @throws ValidationException When no account at the address has a password
     * @throws RandomException When the platform CSPRNG cannot produce a code
     * @throws InvalidArgumentException When the hand-off frame cannot be named or queued
     * @throws HilosException When identity lookup, code issuing, or the runtime write fails
     * @throws JsonException When a saved merge result cannot be decoded
     */
    public function requestPasswordReset(string $acceptKey, RequestPasswordResetActionDTO $dto): AuthFlowOutcome
    {
        $acting = $this->acting($acceptKey);

        $email = strtolower($dto->email);
        $userId = Hilos::$db->identities->findAccountIdByEmail($email);
        if ($userId !== null) {
            AccountMergeAccess::requireProtectionChange($userId);
        }
        $ticket = $this->openCodeSendLine($acting, StateHilosCodeSendAttempt::CHANNEL_EMAIL);
        $outcome = new PasswordRecoveryService()->requestCode($email, $ticket);
        if ($outcome === null) {
            throw new ValidationException(AuthMessages::NO_PASSWORD_TO_RESET);
        }
        $this->closeRefusedCodeSendLine($ticket, StateHilosCodeSendAttempt::CHANNEL_EMAIL, $outcome);

        if ($outcome->capReached) {
            return AuthFlowOutcome::refuse(AuthFlowOutcome::CODE_SEND_CAP_REACHED, AuthMessages::SEND_CAP);
        }

        // The wait is the session holder's to write (HIL-1044), so the frame parks the tab or
        // re-points the one that asked for a second code on another address. The answer below
        // is still the library's - it never stood on the row, which exists for the OTHER tabs
        // of this session.
        $this->library->announceRecoveryWaitMoved($acting, $email);

        $verification = new VerificationService();

        return AuthFlowOutcome::sent(
            $verification->resendAllowedAt(VerificationType::PASSWORD_RESET, $email),
            $verification->activeExpiresAt(VerificationType::PASSWORD_RESET, $email),
        );
    }

    /**
     * Accepts a password-reset code and opens the password step for that session.
     *
     * It proves the code WITHOUT spending it, so the grant it hands out has something
     * behind it when the second submit arrives ({@see completePasswordReset()}).
     *
     * Three answers, and the middle one is why the code screen is not a dead end: a
     * recovery whose code is no longer live moves the surface to the screen that says the
     * code expired and offers a new one (HIL-828), while a wrong code is an inline error
     * that leaves the person exactly where they are to try again. A recovery code behaves
     * here like every other code; the expired GRANT of the new-password screen below does
     * not, there being no code and no code screen to stand on. The order matters - a
     * challenge that is already gone is answered before a code is judged against it, so a
     * stale screen is never told it made a typo.
     *
     * The grant is written for THIS address only, and it is written by the session holder
     * rather than here (HIL-685): it edits parked rows, which this library may add and
     * remove but not amend, and the holder is already walking those very rows to converge
     * the session's other tabs. A session recovers one address (HIL-2562), so a code proven
     * here for an address the session has since left takes the recovery back to it: the
     * holder sends the tabs of the other address to the address field before it grants, the
     * last proven code being the session's last word. Making sure the initiator has a row
     * at all, which a browser that reconnected between the code and this submit would have
     * lost, moved with it.
     *
     * @param string $acceptKey Accept key the action arrived on
     * @param ConfirmPasswordResetActionDTO $dto Parsed confirm payload (email, code)
     * @return ?AuthFlowOutcome The rollback to the address field, or null when the session holder answers
     * @throws ItemNotFoundForUpdateException When the acting connection has no session
     * @throws ValidationException When the submitted code does not match the live one
     * @throws InvalidArgumentException When the hand-off frame cannot be named or queued
     * @throws HilosException When verification or the runtime write fails
     * @throws JsonException When a saved merge result cannot be decoded
     */
    public function confirmPasswordReset(string $acceptKey, ConfirmPasswordResetActionDTO $dto): ?AuthFlowOutcome
    {
        $acting = $this->acting($acceptKey);

        $email = strtolower($dto->email);
        $userId = Hilos::$db->identities->findAccountIdByEmail($email);
        if ($userId !== null) {
            AccountMergeAccess::requireProtectionChange($userId);
        }
        $recovery = new PasswordRecoveryService();

        if (!$recovery->hasLiveCode($email)) {
            return AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_RESET_CODE_EXPIRED,
                AuthFlowStep::CODE_EXPIRED,
                AuthFlowIntent::RECOVERY,
                AuthMessages::RESET_CODE_EXPIRED,
            );
        }

        if (!$recovery->acceptCode($email, $dto->code)) {
            throw new ValidationException(AuthMessages::INVALID_CODE);
        }

        $this->library->announceRecoveryGranted(
            $acting,
            $email,
            AuthFlowOutcome::moveTo(AuthFlowStep::SET_PASSWORD, AuthFlowIntent::RECOVERY),
        );

        return null;
    }

    /**
     * Saves the new password of an accepted recovery and returns the account whole.
     *
     * The address comes off the grant and never off the payload - a password screen that
     * could name an account would be a way to reset somebody else's - then the code is
     * spent and the secret is written by the person's agent (HIL-1405), handed the hash of
     * the new password rather than the password. Everything after that waits for its answer
     * ({@see finishReset()}) and is the session holder's: signing this browser in, telling
     * the tabs that were waiting on the address, and logging the account's OTHER sessions
     * out. An agent that refuses - the account erased or merged in the meantime, a database
     * fault - fails the action with the code already spent, and the person starts over.
     *
     * Two ways it does not go through, both answered by a move rather than an error: no
     * grant on this session - the code expired, or the browser came back to a screen whose
     * recovery is long over - and a grant that lost the race, which is what the single-use
     * code makes of a second device saving second. The winner has already changed the
     * password by then, so the loser is sent to sign in with it.
     *
     * A third way, refused without a next step: the password typed is
     * the one the account already has (HIL-654). It is refused rather than accepted with a
     * "password changed" nobody's password changed for, and the person stays on the screen
     * they are on to type a different one - their code is still unspent, because the seam
     * judges the password before the spend. That is why this catches the refusal instead
     * of letting the family through as the length refusal does: this one is an ordinary
     * answer of the form, and a form the frontend cannot pre-check, since only the server
     * can compare against a hash. The length it can and does pre-check, so reaching it at
     * all means a client that ignored its own contract.
     *
     * A fourth way uses the same reply: the password is in the framework's common-password
     * list (HIL-650). That list lives only on the server, and this refusal also precedes
     * the code spend, preserving the recovery grant for another submit.
     *
     * A fifth way splits the missing grant in two (HIL-2562): a session that still has rows
     * of a recovery and no grant on them took its recovery onto another address in another
     * tab, which un-granted this one. That tab is told the recovery moved, the same words
     * the holder sent it when it happened ({@see recoveryMovedOutcome()}), rather than that a
     * code it may well have proven expired. Only a session with no rows at all hears "expired".
     *
     * The force-logout is the point of resetting a password at all: it is done when access
     * has leaked, so the reset takes the account back rather than adding one more live
     * session to it. The trust of the person's other browsers goes with it: the person's agent
     * takes it away before it writes the password (HIL-1407), keeping only this browser's.
     *
     * @param string $acceptKey Accept key the action arrived on
     * @param CompletePasswordResetActionDTO $dto Parsed complete payload (password)
     * @return ?AuthFlowOutcome The rollback the losing session gets, or null when the person's agent answers
     * @throws ItemNotFoundForUpdateException When the acting connection has no session
     * @throws ValueTooShortException When the new password is too short
     * @throws FsException When the framework password list cannot be read
     * @throws ValidationException When the account's person cannot be addressed
     * @throws InvalidArgumentException When the ask frame cannot be named or queued
     * @throws HilosException When the code spend, the identity lookup, the session lookup or the runtime read fails
     * @throws JsonException When a saved merge result cannot be decoded
     */
    public function completePasswordReset(string $acceptKey, CompletePasswordResetActionDTO $dto): ?AuthFlowOutcome
    {
        $acting = $this->acting($acceptKey);

        $email = $this->grantedRecoveryIdentifier($acting->sessionToken);
        if ($email === null) {
            return $this->recoveryMovedOutcome($acting) ?? AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_RESET_CODE_EXPIRED,
                AuthFlowStep::IDENTIFIER,
                AuthFlowIntent::RECOVERY,
                AuthMessages::RESET_CODE_EXPIRED,
            );
        }

        $userId = Hilos::$db->identities->findAccountIdByEmail($email);
        if ($userId !== null) {
            AccountMergeAccess::requireProtectionChange($userId);
        }

        try {
            $password = new PasswordRecoveryService()->complete($email, $dto->password);
        } catch (PasswordUnchangedException $exception) {
            return AuthFlowOutcome::refuse(AuthFlowOutcome::CODE_PASSWORD_UNCHANGED, $exception->getMessage());
        } catch (PasswordTooCommonException $exception) {
            return AuthFlowOutcome::refuse(AuthFlowOutcome::CODE_PASSWORD_TOO_COMMON, $exception->getMessage());
        }

        if ($password === null) {
            return AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_PASSWORD_ALREADY_CHANGED,
                AuthFlowStep::IDENTIFIER,
                AuthFlowIntent::LOGIN,
                AuthMessages::PASSWORD_ALREADY_CHANGED,
            );
        }

        $userId = (int)$password->userId;
        $this->library->askPersonAgent($userId, HilosSignalConstants::HILOS_USER_PASSWORD_RESET, new UserPasswordResetSignalData(
            userId: $userId,
            identityId: (int)$password->id,
            passwordHash: Hilos::$db->identities->hashPassword($dto->password),
            email: $email,
            keepSessionId: Hilos::$db->sessions->findByToken($acting->sessionToken)?->id ?? 0,
            replySignal: HilosSignalConstants::HILOS_USER_PASSWORD_RESET_DONE,
            acceptKey: $acceptKey,
            requestId: $this->library->currentActionRequestId(),
            action: $this->library->runningAction(),
            successMessage: null,
        ));

        return null;
    }

    /**
     * Tells the session holder the password changed, once the person's agent has written it (HIL-1405).
     *
     * The continuation of {@see completePasswordReset()} on the agent's answer; the session is read
     * again off the connection, which may have gone in between.
     *
     * @param UserPasswordResetSignalData $ask The ask the agent answered, carrying the granted address
     * @throws ItemNotFoundForUpdateException When the asking connection has no session any more
     * @throws InvalidArgumentException When the hand-off frame cannot be named or queued
     */
    public function finishReset(UserPasswordResetSignalData $ask): void
    {
        // The ack goes on the sockets BEFORE the sign-in, and the sign-in rotates the token
        // the force-logout must keep - both of which are the holder's to order (HIL-422,
        // HIL-582). It is told what happened, not what to do in which order.
        $this->library->announcePasswordChanged(
            $this->acting($ask->acceptKey),
            $ask->userId,
            $ask->email,
            AuthFlowOutcome::moveTo(AuthFlowStep::DONE, AuthFlowIntent::RECOVERY),
        );
    }

    /**
     * The address a session may currently set a password for, if any.
     *
     * The whole of what the password screen is allowed to act on. A session holds a grant
     * only after one of its tabs proved the code, and the address is read off that row
     * rather than off the submit, so the payload carries a password and nothing that could
     * point it at another account.
     *
     * @param string $sessionToken Session token asking to save a password
     * @return ?string Address whose recovery this session may finish, or null when it holds no grant
     * @throws HilosException When the runtime read fails
     */
    private function grantedRecoveryIdentifier(string $sessionToken): ?string
    {
        foreach (Hilos::$rt->hilosRecoveryWaiters->forSessionToken($sessionToken) as $waiter) {
            if ($waiter->codeAccepted) {
                return $waiter->identifier;
            }
        }

        return null;
    }

    /**
     * The refusal a password save gets when its session went on to recover another address (HIL-2562).
     *
     * The recovery twin of {@see AbstractLibraryCommands::registrationMovedOutcome()}. A session
     * recovers one address, so another tab of the browser asking a code for a different one
     * takes the recovery away from this tab, grant included. The sessions holder sends this
     * tab back to the address field when that happens; a tab that missed the frame learns it
     * here instead, at its save. The rows the session still has are the sign: a session with
     * none has no recovery that could have moved, and the caller's "expired" stands for it.
     *
     * @param ActingSession $acting Browser that submitted the password
     * @return ?AuthFlowOutcome The move back to the address field, or null when the session has no recovery rows
     * @throws HilosException When the runtime read fails
     */
    private function recoveryMovedOutcome(ActingSession $acting): ?AuthFlowOutcome
    {
        if (Hilos::$rt->hilosRecoveryWaiters->forSessionToken($acting->sessionToken) === []) {
            return null;
        }

        return AuthFlowOutcome::rejectTo(
            AuthFlowOutcome::CODE_RECOVERY_MOVED,
            AuthFlowStep::IDENTIFIER,
            AuthFlowIntent::RECOVERY,
            AuthMessages::RECOVERY_MOVED,
        );
    }
}
