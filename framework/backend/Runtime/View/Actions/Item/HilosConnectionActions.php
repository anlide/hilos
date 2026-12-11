<?php

declare(strict_types=1);

namespace Hilos\Runtime\View\Actions\Item;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Group\GroupMembership;
use Hilos\Database\Database;
use Hilos\HilosException;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Item\RtItemParentCollectionNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\State\Item\HilosConnection as StateHilosConnection;
use Hilos\Runtime\View\Item\HilosConnection;
use Hilos\Runtime\Exception\RtWriteBackpressureException;

/**
 * Write operations for a single connection (HIL-509).
 *
 * The three writes a live socket takes: it closes, the user behind it changes, and
 * it falls silent or is heard from again (HIL-1566). All are on the presence stage,
 * because the session token is written when the row is created and never after — so
 * there is no session-stage twin of this class. A project subclasses this and adds
 * its own per-socket writes.
 *
 * @template TItem of HilosConnection
 * @extends RtActions<TItem, StateHilosConnection>
 * @property-read StateHilosConnection $state
 */
abstract class HilosConnectionActions extends RtActions
{
    /**
     * Removes this connection from the runtime collection on socket close.
     *
     * Mandatory cleanup: a closed socket's row must go even while the source's ordinary FIFO is
     * full, so the removal takes the bounded service reserve and, when even that is taken, is owed
     * and retried as the FIFO frees rather than refused or lost ({@see RtActions::removeAsCleanup()}).
     *
     * @throws RtActionsCollectionNameNullException When the collection name is unavailable
     * @throws RtActionsStateCollectionNullException When the runtime state collection is unavailable
     * @throws RtItemParentCollectionNullException When this connection is not attached to a collection
     * @throws RtTruthSourceWriteNotAllowedException When the caller is not the truth source
     * @throws HilosException Whatever the project's own close-time cleanup raises
     */
    public function unregister(): void
    {
        $this->removeAsCleanup();
    }

    /**
     * Re-points this connection to an authenticated user, or back to anonymous.
     *
     * The RT side of the session upgrade/downgrade seam: authenticating a session
     * binds its live connections to the logged-in user id, logout reverts them to
     * null.
     *
     * The person behind a connection changing ends every group membership it held
     * (HIL-1284, {@see GroupMembership::leaveAll()}): the next person in the same tab
     * must not be handed the previous person's group frames. Writing the same person
     * again is not a change and leaves the groups alone.
     *
     * @param ?int $userId Authenticated user id, or null for anonymous
     * @param bool $resetMemberships Whether the owner's session or group scope independently changed
     * @throws RtActionsCollectionNameNullException When the collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When the caller is not the truth source
     * @throws InvalidArgumentException When the group leave-all announcement cannot be named
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     */
    public function bindUser(?int $userId, bool $resetMemberships = false): void
    {
        $this->writeConnectionIdentity(
            [StateHilosConnection::userId => $userId],
            $resetMemberships || $this->state->userId !== $userId,
        );
    }

    /**
     * @param array<string, mixed> $identity Fields of the accepted connection identity
     * @param bool $resetMemberships Whether this write ends the previous memberships
     * @throws HilosException When the runtime write or a group announcement is refused
     * @throws InvalidArgumentException When the group leave-all announcement cannot be named
     */
    protected function writeConnectionIdentity(array $identity, bool $resetMemberships): void
    {
        $this->ensureCanWrite();
        $previousGeneration = $this->state->membershipGeneration;
        if ($resetMemberships) {
            $identity[StateHilosConnection::membershipGeneration] = $previousGeneration + 1;
        }
        $this->applyDiffWithSync($identity);
        if ($resetMemberships) {
            $acceptKey = $this->state->acceptKey;
            Database::afterCommit(static fn () => GroupMembership::leaveAll($acceptKey, $previousGeneration));
        }
    }

    /**
     * Raises or lowers the doubt that the person behind this connection is still there.
     *
     * The socket stays registered and counted either way; the flag only qualifies it for
     * presence. Writing the value the row already holds is not a change and sends nothing, so
     * a liveness report repeated about a socket still in the same state costs no sync.
     *
     * @param bool $probablyOffline Whether the socket went silent past its liveness window
     * @throws RtActionsCollectionNameNullException When the collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When the caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function setProbablyOffline(bool $probablyOffline): void
    {
        $this->ensureCanWrite();

        if ($this->state->probablyOffline === $probablyOffline) {
            return;
        }
        $this->applyDiffWithSync([
            StateHilosConnection::probablyOffline => $probablyOffline,
        ]);
    }
}
