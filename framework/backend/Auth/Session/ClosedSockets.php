<?php

declare(strict_types=1);

namespace Hilos\Auth\Session;

use Hilos\Auth\Library\ConnectingTabs;

/**
 * Sockets whose close has reached the owner of the project's connection rows (HIL-2890).
 *
 * The master sends a close straight to that owner, while a frame about the tab's session comes
 * through the sessions library, so the frame can arrive second. This memory is what tells a socket
 * that is gone from one that has no row yet.
 */
final class ClosedSockets
{
    /** Seconds a close is remembered: the library names a tab without a row for half of it, and the last such frame still has to arrive. */
    private const float LIFETIME_SECONDS = 2 * ConnectingTabs::LIFETIME_SECONDS;

    /** @var array<string, float> Moment each close is forgotten, in seconds, by accept key and in the order of the closes */
    private array $deadlines = [];

    /**
     * Remembers a close.
     *
     * @param string $acceptKey Accept key of the closed socket
     * @param float $now Current time in seconds
     */
    public function remember(string $acceptKey, float $now): void
    {
        $this->dropExpired($now);
        // A repeated key goes to the end, so the deadlines stay in the order of the list.
        unset($this->deadlines[$acceptKey]);
        $this->deadlines[$acceptKey] = $now + self::LIFETIME_SECONDS;
    }

    /**
     * @param string $acceptKey Accept key of a socket
     * @param float $now Current time in seconds
     * @return bool Whether the close of this socket is still remembered
     */
    public function has(string $acceptKey, float $now): bool
    {
        $this->dropExpired($now);

        return isset($this->deadlines[$acceptKey]);
    }

    /**
     * Removes the closes whose time is up. The earliest deadline stands first, so the walk stops at the
     * first close still remembered.
     *
     * @param float $now Current time in seconds
     */
    private function dropExpired(float $now): void
    {
        foreach ($this->deadlines as $acceptKey => $deadline) {
            if ($deadline > $now) {
                return;
            }
            unset($this->deadlines[$acceptKey]);
        }
    }
}
