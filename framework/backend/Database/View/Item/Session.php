<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Database\Actions\Item\SessionActions;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\View\Collection\ActionsClassException;
use Hilos\Database\Exception\View\Item\PropertyNotFoundException;
use Hilos\Database\Object\Item\Session as ObjectSession;
use Hilos\HilosException;

/**
 * Session - Db item with high-level abstraction and lazy loading.
 *
 * Read-only wrapper around ObjectSession.
 *
 * @extends DbItem<ObjectSession>
 * @method __construct(ObjectSession $objectSession)
 *
 * @property-read ?int $id Session ID (primary key)
 * @property-read string $token Session cookie token
 * @property-read ?int $userId Bound user id, or null when the session is anonymous
 * @property-read ?int $impersonatorUserId Admin behind an active impersonation, or null when acting as itself
 * @property-read int $createdAt Creation moment in epoch milliseconds
 * @property-read int $lastSeenAt Last-seen moment in epoch milliseconds
 * @property-read ?int $expiresAt Expiry in epoch milliseconds, or null when open-ended
 * @property-read ?string $pendingRegistrationIdentifier Address whose code this session is waiting on, or null when it waits on none
 * @property-read ?int $pendingRegistrationSince Moment that wait was last written in epoch milliseconds, or null when there is none
 * @property-read ?string $pendingAck Success ack this session still owes its person, or null when it owes none
 * @property-read ?int $pendingSecondFactorUserId Person whose proven sign-in waits on a second factor, or null when none waits
 * @property-read ?string $pendingSecondFactorMode Screen that sign-in waits on (a SecondFactorPendingMode value), or null
 * @property-read ?int $pendingSecondFactorUntil Moment the wait runs out in epoch milliseconds, or null when none waits
 * @property-read int $pendingSecondFactorAttempts Wrong codes the wait has taken so far
 * @property-read ?string $pendingSecondFactorAck Success ack to show once the step passes, or null when none is owed
 * @property-read ?string $deviceName Browser and platform label, or null when unrecognized
 * @property-read ?string $ipAddress Network address of the last connection, or null when unknown or not kept
 * @property-read ?int $blockedUserId Blocked account this browser lost or was refused, or null when it holds no such card
 * @property-read bool $blockedSignedIn Whether that card threw a signed-in browser out (true) or refused a sign-in (false)
 * @property-read ?string $browserTimeZone IANA time zone the browser named on its last connection, or null when it named none usable
 * @property-read ?int $languageId Language a guest of this browser chose, or null when none was chosen
 * @property-read ?int $localeId Region of that language a guest chose, or null when only the language or nothing was
 * @property-read SessionActions $actions Actions for write operations on this session
 */
class Session extends DbItem
{
    /**
     * Property getter (read-only access).
     *
     * @param string $name Property name
     * @return int|string|bool|SessionActions|null Property value or actions
     * @throws ActionsClassException When the actions class for the session collection is not configured
     * @throws PropertyNotFoundException When the property is not exposed by the session item
     * @throws HilosException Whatever the inherited getter raises
     */
    public function __get(string $name): int|string|bool|SessionActions|null
    {
        return match ($name) {
            ObjectSession::id => $this->_object->id,
            ObjectSession::token => $this->_object->token,
            ObjectSession::userId => $this->_object->userId,
            ObjectSession::impersonatorUserId => $this->_object->impersonatorUserId,
            ObjectSession::createdAt => $this->_object->createdAt,
            ObjectSession::lastSeenAt => $this->_object->lastSeenAt,
            ObjectSession::expiresAt => $this->_object->expiresAt,
            ObjectSession::pendingRegistrationIdentifier => $this->_object->pendingRegistrationIdentifier,
            ObjectSession::pendingRegistrationSince => $this->_object->pendingRegistrationSince,
            ObjectSession::pendingAck => $this->_object->pendingAck,
            ObjectSession::pendingSecondFactorUserId => $this->_object->pendingSecondFactorUserId,
            ObjectSession::pendingSecondFactorMode => $this->_object->pendingSecondFactorMode,
            ObjectSession::pendingSecondFactorUntil => $this->_object->pendingSecondFactorUntil,
            ObjectSession::pendingSecondFactorAttempts => $this->_object->pendingSecondFactorAttempts,
            ObjectSession::pendingSecondFactorAck => $this->_object->pendingSecondFactorAck,
            ObjectSession::deviceName => $this->_object->deviceName,
            ObjectSession::ipAddress => $this->_object->ipAddress,
            ObjectSession::blockedUserId => $this->_object->blockedUserId,
            ObjectSession::blockedSignedIn => $this->_object->blockedSignedIn,
            ObjectSession::browserTimeZone => $this->_object->browserTimeZone,
            ObjectSession::languageId => $this->_object->languageId,
            ObjectSession::localeId => $this->_object->localeId,
            default => parent::__get($name),
        };
    }

    /**
     * Returns the person at the keyboard of this session, or null when nobody is.
     *
     * Delegates to the object layer's formula: the administrator behind an impersonation,
     * otherwise the person signed in, and nobody when the session carries no person. The
     * sentence lives in one place so that every reader of it - the login carry-over, the
     * verifier circle and the addressee of a session toast - asks the same question.
     *
     * @return ?int User id of whoever is at the keyboard, or null when the session is anonymous
     * @throws DatabaseException If entity access fails
     */
    public function userAtKeyboard(): ?int
    {
        return $this->_object->userAtKeyboard();
    }
}
