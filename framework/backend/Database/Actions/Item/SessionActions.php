<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Auth\SecondFactor\SecondFactorPendingMode;
use Hilos\Auth\Session\BrowserTimeZone;
use Hilos\Auth\Session\SessionAck;
use Hilos\Auth\Session\SessionToken;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\DuplicateValueException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ItemNotFoundForDeleteException;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Actions\Collection\SessionsActions;
use Hilos\Database\Actions\Exception\ObjectCollectionNullException;
use Hilos\Database\Object\Collection\Sessions as ObjectSessions;
use Hilos\Database\Object\Item\Session as ObjectSession;
use Hilos\Database\View\Item\Session;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\LanguageChoiceAvailability;
use Hilos\Utils\Helpers\TimeHelper;

/**
 * SessionActions - write operations for a single Session item.
 *
 * @extends DbActions<Session, ObjectSession>
 * @property-read ObjectSession $object
 */
class SessionActions extends DbActions
{
    /**
     * Binds this session to a durable user (login/register), refreshing its expiry.
     *
     * @param int $userId User id to bind the session to
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function bindUser(int $userId): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for bindUser (id is null)');
        }

        $this->object->userId = $userId;
        $this->object->lastSeenAt = TimeHelper::nowMs();
        $this->object->expiresAt = SessionsActions::expiryFromNow();
        $this->object->sync();
    }

    /**
     * Moves this session onto a freshly minted token and binds it to a user in one write (HIL-582).
     *
     * The login half of the session-fixation cure: the row keeps its identity - id,
     * creation time, impersonator marker, and everything the analytics link to - and only
     * its secret name changes, so a token someone knew before the login no longer names
     * this session afterwards. One write rather than a rename beside {@see bindUser()},
     * because a session that is momentarily bound under its old token is the very window
     * being closed.
     *
     * The new token is refused when another session already holds it. The caller mints
     * again rather than proceeding: letting the login continue on the old token would
     * restore the vulnerability in the one place it matters most.
     *
     * @param string $newToken Freshly minted session token to move the row onto
     * @param int $userId User id to bind the session to
     * @throws InvalidFormatException When the new token is not a 32-character lowercase hex string
     * @throws DuplicateValueException When another session already holds the new token
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function rotateTokenAndBindUser(string $newToken, int $userId): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for rotateTokenAndBindUser (id is null)');
        }

        SessionToken::ensureValid($newToken);

        // The unique key on the column is the real guard; asking the collection first turns
        // a collision into the answer the caller can act on - mint again - instead of a
        // database error indistinguishable from every other write failure.
        $sessions = $this->getObjectCollection();
        if ($sessions instanceof ObjectSessions && $sessions->findByToken($newToken) !== null) {
            throw new DuplicateValueException('Session with this token already exists');
        }

        $this->object->token = $newToken;
        $this->object->userId = $userId;
        $this->object->lastSeenAt = TimeHelper::nowMs();
        $this->object->expiresAt = SessionsActions::expiryFromNow();
        $this->object->sync();
    }

    /**
     * Reverts this session to anonymous in place, for browser erasure and the fallback
     * when a sign-out cannot mint a token. Ordinary sign-outs rotate the token (HIL-1126).
     *
     * The pending ack goes with the person, in this write and not beside it (HIL-875). The
     * mark is raised together with {@see bindUser()} and it is about the account, so a session
     * that no longer has one owes nothing: leaving it standing is how a logged-out tab was
     * left holding a panel announcing the end of a flow that had already ended. Written here
     * rather than at the caller because there are four ways a live session loses its
     * identity - the shell sign-out, the expiry drop, the merge force-logout, the recovery
     * drop of the other sessions - and one write cannot be split between them or forgotten by
     * a fifth one written later.
     *
     * The impersonation marker goes with the person too, in the same write (HIL-1061). A
     * sign-out moves the row onto a new token, but a marker left on that row would still
     * hand its next person the administrator behind it. Both this method and
     * {@see rotateTokenAndUnbindUser()} lower it in the same write as the person.
     *
     * The account's language choice stays with the browser, in the same write that takes the
     * person away, for the reason the mark and the marker leave in it: there are many ways out
     * and one write (HIL-2305). The row's language and region become the account's - under an
     * impersonation the account signed in as, whose language the screen was showing - and both
     * empty when the account chose none or its row is gone. The copy is not checked against what
     * is offered: a choice switched off since waits on the row until it is switched on again.
     *
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function unbindUser(): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for unbindUser (id is null)');
        }

        $this->keepAccountLanguage();
        $this->object->userId = null;
        $this->object->pendingAck = null;
        $this->object->impersonatorUserId = null;
        $this->object->lastSeenAt = TimeHelper::nowMs();
        $this->object->sync();
    }

    /**
     * Moves the session onto a fresh token and removes its person in one write (HIL-1126).
     * An anonymous row under the old token would leave the browser's former address alive.
     * The pending ack and impersonator marker leave with the person, as in unbindUser(), and
     * the account's language choice stays on the row, as there too (HIL-2305).
     *
     * @param string $newToken Freshly minted session token to move the row onto
     * @throws InvalidFormatException When the new token is not a 32-character lowercase hex string
     * @throws DuplicateValueException When another session already holds the new token
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function rotateTokenAndUnbindUser(string $newToken): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for rotateTokenAndUnbindUser (id is null)');
        }

        SessionToken::ensureValid($newToken);
        $sessions = $this->getObjectCollection();
        if ($sessions instanceof ObjectSessions && $sessions->findByToken($newToken) !== null) {
            throw new DuplicateValueException('Session with this token already exists');
        }

        $this->object->token = $newToken;
        $this->keepAccountLanguage();
        $this->object->userId = null;
        $this->object->pendingAck = null;
        $this->object->impersonatorUserId = null;
        $this->object->lastSeenAt = TimeHelper::nowMs();
        $this->object->sync();
    }

    /**
     * Records or clears the impersonator marker on this session (HIL-166).
     *
     * The user rebind itself is done through the session host's authenticateSession
     * seam; this writes only the marker that remembers the admin behind the takeover.
     * Pass the admin id when starting an impersonation, or null when stopping. A sign-out
     * does not come here - {@see unbindUser()} lowers the marker with the person.
     *
     * @param ?int $impersonatorUserId Admin id to record, or null to clear the marker
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function setImpersonator(?int $impersonatorUserId): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for setImpersonator (id is null)');
        }

        $this->object->impersonatorUserId = $impersonatorUserId;
        $this->object->sync();
    }

    /**
     * Remembers that this session is waiting on an address's registration code (HIL-612).
     *
     * The durable half of the unfinished-registration memory: the handshake serves the
     * code step from here, which is what lets a reloaded tab, a second tab and another
     * device all come back to it. A second call re-points the same row rather than
     * adding another - a person runs one registration at a time - and always restamps
     * the moment, because a resend renews the wait exactly as the first send opened it.
     *
     * @param string $identifier Normalized identifier this session is waiting on
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function holdPendingRegistration(string $identifier): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for holdPendingRegistration (id is null)');
        }

        $this->object->pendingRegistrationIdentifier = $identifier;
        $this->object->pendingRegistrationSince = TimeHelper::nowMs();
        $this->object->sync();
    }

    /**
     * Forgets what this session was waiting on (HIL-612).
     *
     * The end of a flow as this session experienced it - its code came back, the person
     * said it was the wrong address, or a login made the half-finished registration moot.
     * It says nothing about the address itself: another session may still be waiting on
     * the same one, and the hold on it is released elsewhere or not at all.
     *
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function releasePendingRegistration(): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for releasePendingRegistration (id is null)');
        }

        $this->object->pendingRegistrationIdentifier = null;
        $this->object->pendingRegistrationSince = null;
        $this->object->sync();
    }

    /**
     * Marks this session with the success sentence a finished flow still owes its person (HIL-875).
     *
     * The mark belongs to the session because that is what it is about: a registration that
     * landed, a password that changed. It used to belong to the socket, which is a different
     * lifetime altogether - the socket a rotation replaces, the socket a logged-out tab keeps -
     * and a mark on the wrong lifetime is an announcement the person cannot answer.
     *
     * One field, one value, last writer wins: the surface carries a flag and not a queue, so a
     * second flow finishing before the first was read simply says the newer thing.
     *
     * @param string $ack Ack kind this session owes (a {@see SessionAck} value)
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function holdPendingAck(string $ack): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for holdPendingAck (id is null)');
        }

        $this->object->pendingAck = $ack;
        $this->object->sync();
    }

    /**
     * Forgets the announcement this session owed (HIL-875).
     *
     * What the Continue button ends up writing, and what a second click writes over an
     * already empty field - the mark is a flag, so clearing a cleared one is harmless. Losing
     * the person is the other ending, and that one is not called from outside: it happens
     * inside {@see unbindUser()}, where the identity the sentence was about goes.
     *
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function releasePendingAck(): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for releasePendingAck (id is null)');
        }

        $this->object->pendingAck = null;
        $this->object->sync();
    }

    /**
     * Marks this session with the blocked account it lost or was refused (HIL-289).
     *
     * The "Access closed" card is served from this mark on every handshake, so it is written
     * before the session loses its person: the one state frame the sign-out sends then already
     * carries the card. {@see unbindUser()} leaves the mark alone for the same reason - the
     * sign-out is exactly the moment it is raised, not the moment it ends. A second call over the
     * same account writes the same value.
     *
     * The second half of the mark says how the browser got the card (HIL-1188), and an unblock
     * reads it: a browser that was inside is signed back in at once, one refused at sign-in is
     * walked through the second-factor gate. Both halves go in one write. The flag has no default
     * on purpose - every place that raises a card says which of the two it is, because a silent
     * "was inside" would let a later caller step past the second factor.
     *
     * @param int $userId Blocked account this browser lost or was refused
     * @param bool $signedIn True when the block threw a signed-in browser out, false when it refused a sign-in
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function holdBlockedNotice(int $userId, bool $signedIn): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for holdBlockedNotice (id is null)');
        }

        $this->object->blockedUserId = $userId;
        $this->object->blockedSignedIn = $signedIn;
        $this->object->sync();
    }

    /**
     * Forgets the blocked account this session held a card for (HIL-289).
     *
     * Written by the card's Sign out button, by a sign-in that gives the browser a person again
     * and by an unblock of the account. None of the three is implied by a bind: the sessions
     * library lowers the mark explicitly where the browser gets its person back. Both halves of
     * the mark go down together (HIL-1188): how the card came means nothing without the card.
     *
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function releaseBlockedNotice(): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for releaseBlockedNotice (id is null)');
        }

        $this->object->blockedUserId = null;
        $this->object->blockedSignedIn = false;
        $this->object->sync();
    }

    /**
     * Holds a proven sign-in on this session until the person shows their second factor (HIL-494).
     *
     * The durable half of the second-factor step: the handshake serves the step from here,
     * so a reload, a second tab and a restarted daemon all come back to it. A second call
     * re-points the same row - one sign-in waits at a time - and resets the wrong-code
     * count, because a new proof of the credential opens a new wait.
     *
     * @param int $userId Person whose sign-in is being held
     * @param string $mode Screen the sign-in waits on (a {@see SecondFactorPendingMode} value)
     * @param int $until Moment the wait runs out, in epoch milliseconds
     * @param ?string $ack Success ack to show once the step passes, or null when none is owed
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function holdPendingSecondFactor(int $userId, string $mode, int $until, ?string $ack): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for holdPendingSecondFactor (id is null)');
        }

        $this->object->pendingSecondFactorUserId = $userId;
        $this->object->pendingSecondFactorMode = $mode;
        $this->object->pendingSecondFactorUntil = $until;
        $this->object->pendingSecondFactorAttempts = 0;
        $this->object->pendingSecondFactorAck = $ack;
        $this->object->sync();
    }

    /**
     * Counts one wrong second-factor code against this session's wait and answers the count (HIL-494).
     *
     * The count belongs to the ROW: the increment is one conditional statement, so two tabs
     * of the same browser sending wrong codes at once both land on it. A session with no
     * wait left answers zero and writes nothing - the wait it would count against is gone.
     *
     * @return int Wrong codes the wait has taken after this one, or 0 when the session no longer waits
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function missPendingSecondFactor(): int
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for missPendingSecondFactor (id is null)');
        }

        return $this->object->countSecondFactorMiss();
    }

    /**
     * Moves this session's enrolment on the way in to its last screen (HIL-494).
     *
     * The authenticator is confirmed and the backup codes are being shown. The wait stays -
     * the person is let in only by the Continue under the codes - but a reload now serves
     * the ordinary code step, since the factor exists.
     *
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function markSecondFactorSetupProven(): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for markSecondFactorSetupProven (id is null)');
        }

        $this->object->pendingSecondFactorMode = SecondFactorPendingMode::SETUP_DONE;
        $this->object->sync();
    }

    /**
     * Forgets the second-factor wait of this session (HIL-494).
     *
     * The end of the wait as this session experienced it: the step passed, the person went
     * back to sign in another way, the wait ran out or took too many wrong codes, or the
     * second factor it waited on was switched off. Releasing a released session is harmless.
     *
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function releasePendingSecondFactor(): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for releasePendingSecondFactor (id is null)');
        }

        $this->object->pendingSecondFactorUserId = null;
        $this->object->pendingSecondFactorMode = null;
        $this->object->pendingSecondFactorUntil = null;
        $this->object->pendingSecondFactorAttempts = 0;
        $this->object->pendingSecondFactorAck = null;
        $this->object->sync();
    }

    /**
     * Refreshes last-seen and expiry after activity on this session.
     *
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function touch(): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for touch (id is null)');
        }

        $this->object->lastSeenAt = TimeHelper::nowMs();
        $this->object->expiresAt = SessionsActions::expiryFromNow();
        $this->object->sync();
    }

    /**
     * Stores the best device label known for this browser session.
     *
     * @param ?string $deviceName Browser and platform label, or null when unrecognized
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function setDeviceName(?string $deviceName): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for setDeviceName (id is null)');
        }
        if ($this->object->deviceName === $deviceName) {
            return;
        }

        $this->object->deviceName = $deviceName;
        $this->object->sync();
    }

    /**
     * Stores the IANA time zone the browser of this session named on its last connection (HIL-1582).
     *
     * Writes the one field and leaves lastSeenAt and the expiry to the handshake's own touch. The connection
     * boundary hands over a name already normalized, or null when the browser named none usable.
     *
     * @param ?string $browserTimeZone Exact IANA identifier, or null when the browser named none usable
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws ValidationException When the name is not an identifier of the IANA catalog
     * @throws HilosException On database error
     */
    public function setBrowserTimeZone(?string $browserTimeZone): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for setBrowserTimeZone (id is null)');
        }
        if ($browserTimeZone !== null && !BrowserTimeZone::isValid($browserTimeZone)) {
            throw new ValidationException('The browser time zone is not a valid IANA time zone.');
        }
        if ($this->object->browserTimeZone === $browserTimeZone) {
            return;
        }

        $this->object->browserTimeZone = $browserTimeZone;
        $this->object->sync();
    }

    /**
     * Stores the language a guest of this browser chose and, optionally, a region of it (HIL-2299).
     *
     * Refuses a choice that is not offered to people with the same words as the account's own choice
     * ({@see UserActions::setLanguage()}), and writes nothing when the pair is already the stored one.
     * Writes the two fields only: lastSeenAt and the expiry are the caller's {@see touch()}.
     *
     * @param int $languageId Stored language ID
     * @param ?int $localeId Stored regional dialect ID, or null when only the language is chosen
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws ValidationException When I18N is off, or the language or the region is missing or switched off
     * @throws HilosException On database error
     */
    public function setLanguage(int $languageId, ?int $localeId): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for setLanguage (id is null)');
        }
        LanguageChoiceAvailability::assertChoosable($languageId, $localeId);
        if ($this->object->languageId === $languageId && $this->object->localeId === $localeId) {
            return;
        }

        $this->object->languageId = $languageId;
        $this->object->localeId = $localeId;
        $this->object->sync();
    }

    /**
     * Stores the network address this browser session last connected from (HIL-1174).
     *
     * @param ?string $ipAddress Network address as the transport gave it, or null when unknown
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function setIpAddress(?string $ipAddress): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for setIpAddress (id is null)');
        }
        if ($this->object->ipAddress === $ipAddress) {
            return;
        }

        $this->object->ipAddress = $ipAddress;
        $this->object->sync();
    }

    /**
     * Removes this session row and its in-memory object.
     *
     * @throws ItemNotFoundForDeleteException When the session is not persisted (id is null)
     * @throws ObjectCollectionNullException When the action is detached from its object collection
     * @throws HilosException On database, ownership, or collection failure
     */
    public function delete(): void
    {
        $this->ensureCanWrite(TruthSourceOperation::Remove);

        if ($this->object->id === null) {
            throw new ItemNotFoundForDeleteException('Session not found for delete (id is null)');
        }

        $objectCollection = $this->getObjectCollection()
            ?? throw new ObjectCollectionNullException('Object collection is null');

        $idString = $this->object->getIdString();
        $this->object->delete();
        unset($objectCollection[$idString]);
    }

    /**
     * Ages this session's expiry into the past so the next resolution reads it as expired.
     *
     * Test-only support for the `test:session:expire` CLI (HIL-397): rewrites
     * `expires_at` to just before now through the same guarded write path as
     * {@see touch()}/{@see bindUser()}, so an e2e can drive the session-expiry logout
     * (enforcement is HIL-398) without waiting out the session TTL.
     *
     * @throws ItemNotFoundForUpdateException When the session is not persisted (id is null)
     * @throws HilosException On database error
     */
    public function expire(): void
    {
        $this->ensureCanWrite();

        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Session not found for expire (id is null)');
        }

        $this->object->expiresAt = TimeHelper::nowMs() - TimeConstants::MS_PER_SECOND;
        $this->object->sync();
    }

    /**
     * Copies the signed-in account's language and region onto this row, before the person leaves it.
     *
     * A row without a person keeps the choice it has: nobody signed in here, so its pair is the
     * guest's own. Written past {@see setLanguage()}, which is for a guest's new choice and
     * refuses one that is not offered.
     *
     * @throws HilosException When the person row cannot be read
     */
    private function keepAccountLanguage(): void
    {
        $userId = $this->object->userId;
        if ($userId === null) {
            return;
        }
        $user = Hilos::$db->users->offsetExists($userId) ? Hilos::$db->users[$userId] : null;
        $this->object->languageId = $user?->languageId;
        $this->object->localeId = $user?->localeId;
    }
}
