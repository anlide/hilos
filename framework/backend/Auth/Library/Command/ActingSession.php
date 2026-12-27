<?php

declare(strict_types=1);

namespace Hilos\Auth\Library\Command;

use Hilos\Auth\Library\AbstractUsersLibraryAgent;

/**
 * The browser a sign-in command is acting for, resolved once at the top of it (HIL-622).
 *
 * The accept key answers the socket that asked. A hold, wait or grant belongs to the
 * browser session. Its row id lets a command check the stored binding, and the user id
 * identifies the person for commands that act on their account.
 *
 * It exists because the library is not the page the commands came off. A page had the
 * acting connection handed to it and could read the facts off that row; an agent is given
 * an accept key and looks the row up ({@see AbstractLibraryCommands::acting()}), which is
 * one place to fail rather than one per command - and it fails BEFORE the command runs,
 * which is what keeps a half-done sign-in from being possible at all.
 *
 * A snapshot of the connection. The writes that move a session belong to its holder.
 */
final class ActingSession
{
    /**
     * @param string $acceptKey WebSocket accept key of the socket that submitted
     * @param string $sessionToken Session cookie token of the browser behind it
     * @param ?int $userId Signed-in user of that session, or null while it is anonymous
     * @param ?int $sessionId Stored session id, if supplied by the connection
     */
    public function __construct(
        public readonly string $acceptKey,
        public readonly string $sessionToken,
        public readonly ?int $userId,
        public readonly ?int $sessionId = null,
    ) {
    }
}
