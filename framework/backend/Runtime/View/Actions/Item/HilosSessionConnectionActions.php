<?php

declare(strict_types=1);

namespace Hilos\Runtime\View\Actions\Item;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\HilosException;
use Hilos\Runtime\State\Item\HilosSessionConnection as StateHilosSessionConnection;
use Hilos\Runtime\View\Item\HilosSessionConnection;

/**
 * Writes the accepted session identity on an existing connection.
 *
 * @template TItem of HilosSessionConnection
 * @extends HilosConnectionActions<TItem>
 * @property-read StateHilosSessionConnection $state
 */
abstract class HilosSessionConnectionActions extends HilosConnectionActions
{
    /**
     * Applies the session fields in one ordinary RT write. A change of person or an
     * explicit reset advances the membership generation in that same write and ends
     * the previous generation's memberships after commit.
     *
     * @param ?int $sessionId Database row id of the accepted session
     * @param ?int $userId Accepted user id, or null for anonymous
     * @param string $token Accepted session token
     * @param bool $resetMemberships Whether the owner's session or group scope independently changed
     * @throws HilosException When the runtime write or a group announcement is refused
     * @throws InvalidArgumentException When the group leave-all announcement cannot be named
     */
    public function applySessionIdentity(?int $sessionId, ?int $userId, string $token, bool $resetMemberships = false): void
    {
        $this->writeConnectionIdentity([
            StateHilosSessionConnection::sessionId => $sessionId,
            StateHilosSessionConnection::sessionToken => $token,
            StateHilosSessionConnection::userId => $userId,
        ], $resetMemberships || $this->state->userId !== $userId);
    }
}
