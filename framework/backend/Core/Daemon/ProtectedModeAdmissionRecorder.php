<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Server\WebSocketServer;

/**
 * ProtectedModeAdmissionRecorder - master-side seam that records a verifier as let in.
 *
 * The mirror of {@see ConnectionDropper} in role and in wiring. A connection that presented a
 * valid pass on its upgrade request has to be written onto the freeze row, because that row is
 * what the worker reads over RT sync: page_subscribe reaches the same verdict as the master
 * without asking the master anything. The connection code cannot write that row itself - it runs
 * on the master's accept path, where the runtime is the daemon's to write - so it asks through
 * here, and the {@see DaemonManager} implements it and is wired into the {@see WebSocketServer}
 * at registration.
 *
 * Unregistered the whole admission is inert: a project that mounts no runtime row has no freeze
 * to be let into, and a null seam simply leaves the connection on the stub.
 */
interface ProtectedModeAdmissionRecorder
{
    /**
     * @param string $acceptKey Exact upgrade awaiting its 101 and welcome
     * @param string $sessionHash Session settled from that upgrade
     * @param ?string $passHash Hash of the submitted code, if any
     * @param Closure(): bool $isLive Whether the original upgrade is still waiting
     * @param Closure(Closure(): ?bool): void $ready Cues the upgrade with its live lockout rule
     * @return ?Closure(): void Cancellation wake when a native window owns the answer
     */
    public function prepareProtectedModeWelcome(
        string $acceptKey, string $sessionHash, ?string $passHash, Closure $isLive, Closure $ready,
    ): ?Closure;

    /**
     * Records the browser session behind this connection as admitted for the verification in flight.
     *
     * Passes the code hash and session hash to the protected-mode switch on this master. The
     * switch writes this node's row and routes admission through the leader (HIL-1305).
     *
     * The caller has already checked the pass ({@see WebSocketClient}); this seam records a
     * decision, it does not make one.
     *
     * @param string $passHash Hash of the pass that admitted the browser
     * @param string $sessionTokenHash Hash of the admitted browser session
     * @param ?string $generation The matched window generation, possibly absent in standalone mode
     */
    public function admitProtectedModeSession(string $passHash, string $sessionTokenHash, ?string $generation): void;
}
