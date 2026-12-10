<?php

declare(strict_types=1);

namespace Hilos\Auth\Library\Command;

use Hilos\Auth\AccountOperation\AccountMergeAccess;
use Hilos\Auth\Flow\AuthFlowOutcome;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\OAuth\DTO\OAuthResultSignalData;
use Hilos\Core\Action\ActionMessages;
use Hilos\Core\Page\Exception\ActionRateLimitedException;

/**
 * The sentences a sign-in command puts in front of a person, in one place (HIL-622).
 *
 * They came off a project's page together with the commands that print them. They are
 * gathered rather than scattered one-per-handler because most of them are shared: the
 * send cap refuses a registration code, a reset code and a magic link with the same
 * sentence, and one refusal said three ways is three chances to drift apart.
 *
 * What is NOT here is as deliberate. Every sentence below is either a redirection the
 * surface acts on or a fact the person can do something about; nothing here names which
 * check failed on a path where that would answer "does this account exist" for free. The
 * generic ones say so in their own note, because a later reader's instinct is to make
 * them more helpful.
 */
final class AuthMessages
{
    /**
     * Login failure for an address nobody has an account at.
     *
     * One of the three sentences that replaced the single generic "invalid email or
     * password" (HIL-414). The generic one was there to hide which addresses have
     * accounts; the live lookup in front of this form answers exactly that question
     * now, so keeping the login vague no longer withheld anything - it only left
     * the person guessing which half of what they typed was wrong.
     */
    public const string UNKNOWN_EMAIL = 'No account found for this email';

    /**
     * Login failure for an address whose account was never given a password.
     *
     * An account built by a sign-in link, a provider or a phone has none, and
     * telling somebody their password is wrong when there is no password to be
     * wrong sends them to a recovery flow that cannot help them either.
     */
    public const string NO_PASSWORD = 'This account has no password';

    /**
     * Login failure for a password that did not match the account's.
     */
    public const string WRONG_PASSWORD = 'Incorrect password';

    /**
     * Password-reset refusal for an address with no password to reset.
     *
     * Covers both an unknown address and an account that has no password: the
     * distinction changes nothing the person can act on here, and what they can act
     * on - that this form is not their way in - is the same sentence either way.
     */
    public const string NO_PASSWORD_TO_RESET = 'No password to reset for this email';

    /**
     * Generic failure message for every verification-code path (unknown, expired,
     * wrong, exhausted) so a response never discloses which case occurred.
     */
    public const string INVALID_CODE = 'Invalid or expired code';

    /**
     * Message for a send refused by the window cap (HIL-421). It says nothing about
     * whose address it is - the same sentence answers a mailbox that has an account
     * and one that does not - and it deliberately quotes no number, because the
     * window it would name is the one thing worth knowing to pace a script by.
     */
    public const string SEND_CAP = 'Too many codes have been sent to this address. Please try again later.';

    /**
     * Message for a registration submit on an address that already has an account.
     * It rides an outcome that moves the surface to sign-in, so it reads as a
     * redirection rather than a rejection; there is no anti-enumeration concern here
     * (registration legitimately reveals a taken address - login is where it matters).
     */
    public const string IDENTIFIER_TAKEN = 'This email already has an account';

    /**
     * The same redirection for a phone number (HIL-1104). The passkey door is the first
     * registration submit that can meet a taken NUMBER - the phone road lands on its code,
     * where a taken number signs in instead - and telling a number it is an email would be
     * the one wrong word on the screen.
     */
    public const string PHONE_TAKEN = 'This phone number already has an account';

    /**
     * Message for a code submitted against a registration hold that has run out.
     * Deliberately distinct from {@see self::INVALID_CODE}: the code may well
     * have been right, and telling the person it was invalid would send them looking
     * for a mistake they did not make.
     */
    public const string RESERVATION_EXPIRED = 'That registration expired, please start again';

    /**
     * Message for a tab whose registration the session moved onto another address (HIL-2560).
     * One sentence for the converge and the action reply alike: both say the same thing to
     * the same person, unlike the two wordings of an expired hold.
     */
    public const string REGISTRATION_MOVED = 'You started another registration in another tab, so this one was closed.';

    /**
     * Message for a tab whose password recovery the session moved onto another address (HIL-2562).
     * One sentence for the converge and the action reply alike, as {@see self::REGISTRATION_MOVED}.
     */
    public const string RECOVERY_MOVED = 'You started another password recovery in another tab, so this one was closed.';

    public const string CONSENT_REVISED =
        'The terms were updated while you were reading. Review the differences and accept again.';
    public const string TERMS_UNPUBLISHED =
        'This project has not published its terms yet, so an account cannot be created here.';

    /**
     * Message for a sign-in link that no longer opens anything - expired, already
     * clicked, or mangled in the mail client. Distinct from
     * {@see self::INVALID_CODE} because nothing was typed: it rides an outcome
     * whose code lets the return screen offer a fresh link instead of a form.
     */
    public const string MAGIC_LINK_INVALID = 'This sign-in link is invalid or expired';

    /**
     * Message for a recovery whose code is no longer live - never issued, expired, or
     * spent while the person was still typing. Distinct from
     * {@see self::INVALID_CODE} for the same reason the registration one is: it
     * rides an outcome that rolls the surface back to the address field, so it has to
     * explain a move rather than accuse a typo.
     */
    public const string RESET_CODE_EXPIRED = 'That reset code is no longer valid, please start again';

    /**
     * Message for the losing save of a two-device recovery. The code is single-use, so
     * the second device is not wrong about anything - the password it was about to set
     * is simply not the one the account has now, and signing in is what is left to do.
     */
    public const string PASSWORD_ALREADY_CHANGED = 'The password was already changed, please sign in';

    /**
     * Generic failure message for a malformed phone number. A format error is not
     * an enumeration concern (it reveals nothing about who has an account), so the
     * SMS-request path can surface it directly rather than answering generically.
     */
    public const string INVALID_PHONE = 'Enter a valid phone number';

    /**
     * Failure message for a code channel this project does not offer for a phone
     * (HIL-492). Reaching it means the payload named a channel the surface never
     * drew, so it is a malformed request rather than something a person did - and,
     * like the phone format above, it discloses nothing about any account.
     */
    public const string UNKNOWN_CHANNEL = 'That code channel is not available';

    /**
     * Generic failure message for an OAuth account link (HIL-282). A bad, expired,
     * foreign-owned, or already-linked token all answer the same way so the wire
     * discloses nothing about the matched account beyond the collision it implies.
     */
    public const string INVALID_LINK = 'This account link is invalid or has expired';

    /**
     * Generic failure message for the passkey login path (HIL-284). A bad
     * challenge token, an unknown credential, a failed assertion, or a
     * counter regression all answer the same way so the wire discloses nothing
     * about which account exists or which check failed.
     */
    public const string INVALID_PASSKEY = 'Passkey sign-in could not be completed';

    /**
     * A registration payload whose base64url parts do not decode: the browser sent
     * something the ceremony cannot even start on, which is not a ceremony failure and
     * must not read as one.
     */
    public const string MALFORMED_PASSKEY_REGISTRATION = 'Malformed passkey registration payload';

    /**
     * Prefix of a refused enrollment, the one place a WebAuthn reason is passed through:
     * the person is signed in already, so nothing is disclosed by saying what the
     * authenticator objected to, and without it an enrollment that cannot work is
     * undebuggable.
     */
    public const string PASSKEY_REGISTRATION_FAILED = 'Passkey registration failed';

    /** The same authenticator, enrolled twice on one account. */
    public const string PASSKEY_ALREADY_REGISTERED = 'This passkey is already registered';

    /**
     * A passkey asked to start an account on an address nobody proved, where the installation
     * allows that only after a code (HIL-1104). It rides the outcome that takes the surface back
     * to the address step, so it says what to do there rather than what went wrong.
     */
    public const string PASSKEY_ADDRESS_UNPROVEN =
        'Confirm your address with a code first — a passkey can start an account here only after that.';

    /**
     * Refusal for an unknown OAuth provider named by a start payload (HIL-281).
     */
    public const string UNKNOWN_PROVIDER = 'Unknown authentication provider';

    /**
     * Generic failure for an OAuth callback whose provider or state did not verify
     * (HIL-281). One sentence for both, because the difference between them is only
     * ever interesting to somebody probing the callback.
     */
    public const string OAUTH_VERIFICATION_FAILED = 'OAuth verification failed';

    /** Safe refusal shared by failed exchanges and unknown resumed trips. */
    public const string OAUTH_LOGIN_FAILED = 'OAuth login failed. Please try again.';

    /**
     * Refusal of an action whose sign-in method an administrator switched off (HIL-427).
     *
     * An ordinary action error on purpose: the surface drops the method's button as soon as
     * the new set reaches it, and this is what a submit already under way hears in between.
     * It names no account and no identifier, only the way in.
     */
    public const string METHOD_TURNED_OFF = 'This sign-in method is turned off';

    /**
     * Refusal of an action that opens an account in a project that registers nobody (HIL-2185).
     *
     * An ordinary action error, for the same reason as {@see METHOD_TURNED_OFF}: the surface of
     * such a project offers no way to register, so only a submit sent by hand hears this. It is
     * said before anything is written - no address is held and no code is sent.
     */
    public const string REGISTRATION_CLOSED = 'Registration is closed';

    /**
     * Refusal of a password change whose current password is missing or wrong (HIL-1137).
     *
     * Asked BEFORE the password policy, and the order is the security property (HIL-654): the
     * policy can answer "that is already your password", which would hand the password to
     * whoever guessed it in the new field.
     */
    public const string CURRENT_PASSWORD_INCORRECT = 'Current password is incorrect';

    /**
     * Refusal of a profile flow that starts from the account's confirmed address when there is none.
     *
     * Adding a password without a code and changing the address both stand on a mailbox the
     * account already proved; an account without one is sent to the flow that proves it first.
     */
    public const string CONFIRM_EMAIL_FIRST = 'Confirm an email address first';

    /** Refusal of an address that is not one - a format error, which says nothing about any account. */
    public const string INVALID_EMAIL = 'Enter a valid email address';

    /**
     * Refusal of an address another account holds, in a profile flow of a signed-in person.
     *
     * Said before anything is sent: a stranger's address is never mailed (HIL-406). The person is
     * signed in, so naming the collision discloses no more than the flow needs to.
     */
    public const string EMAIL_IN_USE = 'That email is already in use';

    /**
     * Refusal of a phone another account holds, said only after the code proved the number.
     *
     * The first step never checks it, so a number that is not the person's does not give its
     * owner away before possession is shown.
     */
    public const string PHONE_IN_USE = 'That phone number is already in use';

    /**
     * Refusal of adding a password to an account that has one (HIL-692).
     *
     * Asked before the code, because the answer does not depend on the address typed and a code
     * spent to find it out would be burned over a question already settled.
     */
    public const string ALREADY_HAS_PASSWORD = 'This account already has a password';

    /** Refusal of an email change onto the address the account already holds. */
    public const string ALREADY_YOUR_ADDRESS = 'That is already your address';

    /** Refusal of an unlink that names no sign-in method. */
    public const string IDENTITY_ID_REQUIRED = 'Identity id is required';

    /**
     * Composes the sentence each delivery or replay owes without storing words in the trip.
     *
     * @param string $reason Stable OAuth result reason
     * @return ?string Safe refusal sentence, or null for a silent transition
     */
    public static function forOAuthReason(string $reason): ?string
    {
        return match ($reason) {
            OAuthResultSignalData::REASON_REAUTH_REQUIRED,
            OAuthResultSignalData::REASON_CONSENT_REQUIRED,
            OAuthResultSignalData::REASON_LINK_OK,
            OAuthResultSignalData::REASON_SECOND_FACTOR,
            OAuthResultSignalData::REASON_ACCOUNT_BLOCKED => null,
            OAuthResultSignalData::REASON_ACCOUNT_MERGING => AccountMergeAccess::REFUSED_MESSAGE,
            OAuthResultSignalData::REASON_ACCOUNT_ERASING => AbstractSessionsLibraryAgent::ERASING_ACCOUNT_REFUSED_MESSAGE,
            OAuthResultSignalData::REASON_LINK_DUPLICATE => 'That account is already linked to another user.',
            OAuthResultSignalData::REASON_LINK_FAILED => 'Could not link the account. Please try again.',
            default => self::OAUTH_LOGIN_FAILED,
        };
    }

    /**
     * Supplies the former client fallback only when a refusal has no explicit sentence.
     * Codes for silent transitions and unknown codes have no fallback.
     *
     * @param string $code Refusal code
     * @return ?string Fallback sentence, or null when the code has no words
     */
    public static function forFallbackCode(string $code): ?string
    {
        return match ($code) {
            AuthFlowOutcome::CODE_OAUTH_SIGN_IN_EXPIRED => 'Your sign-in has expired. Continue with your provider again.',
            default => self::forNoticeCode($code),
        };
    }

    /**
     * Preserves the former converge/resume wording, independently of explicit command messages.
     * A taken-address notice, for example, differs from the synchronous email refusal.
     *
     * @param string $code Convergence or resume reason
     * @return ?string Notice sentence, or null when the code has no notice
     */
    public static function forNoticeCode(string $code): ?string
    {
        return match ($code) {
            AuthFlowOutcome::CODE_IDENTIFIER_TAKEN => 'That address already has an account — sign in instead.',
            AuthFlowOutcome::CODE_RESERVATION_EXPIRED => 'That registration expired. Ask for a new code.',
            AuthFlowOutcome::CODE_REGISTRATION_MOVED => self::REGISTRATION_MOVED,
            AuthFlowOutcome::CODE_RECOVERY_MOVED => self::RECOVERY_MOVED,
            AuthFlowOutcome::CODE_RESET_CODE_EXPIRED => 'That reset code has expired. Ask for a new one.',
            AuthFlowOutcome::CODE_PASSWORD_ALREADY_CHANGED =>
                'The password was already changed on another device. Sign in with the new one.',
            AuthFlowOutcome::CODE_MAGIC_LINK_INVALID => 'That sign-in link is no longer valid. Ask for a new one.',
            AuthFlowOutcome::CODE_SEND_CAP_REACHED => 'Too many codes have gone out. Please try again later.',
            ActionRateLimitedException::ERROR_CODE => ActionMessages::RATE_LIMITED,
            'challenge_required' => 'Please confirm you are not a robot and try again.',
            AuthFlowOutcome::CODE_SECOND_FACTOR_EXPIRED => 'Your sign-in step expired. Sign in again.',
            AuthFlowOutcome::CODE_SECOND_FACTOR_ATTEMPTS => 'Too many wrong codes. Sign in again.',
            AuthFlowOutcome::CODE_ACCOUNT_BLOCKED => 'This account has been blocked by the project administration.',
            AuthFlowOutcome::CODE_ACCOUNT_MERGING => AccountMergeAccess::REFUSED_MESSAGE,
            AuthFlowOutcome::CODE_ACCOUNT_ERASING => AbstractSessionsLibraryAgent::ERASING_ACCOUNT_REFUSED_MESSAGE,
            default => null,
        };
    }
}
