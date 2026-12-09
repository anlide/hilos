<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Auth\Session\SessionCarrier;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;

/**
 * The verifier circle as it was when the initiator was told the mode was ready (HIL-643).
 *
 * Photographed by the worker that hosts the initiator, on the ready relay and
 * before the initiator's own hook runs ({@see WorkerManager::handleProtectedModeOutcome()}), because
 * that is the first settled moment for an ordinary freeze - the set of live connections has
 * stopped growing - and, for a restore, the last one it exists at all: the circle table is about
 * to be overwritten by the archive's own. The hall ({@see SessionCarrier::capture()}) is
 * photographed later, by a restore's hook, and that is a pass of its own. A direct window does not
 * stop the roster; its photograph is a chosen moment on the same ready relay.
 *
 * Two numbers come out of it and both are needed, which is why this is an object rather than a
 * bare list. The hashes are what the verification window lets in; the count of named members is
 * what says whether an empty intersection means "nobody was named" or "nobody named was online"
 * - a distinction the freeze cannot recover later, since by then the circle table belongs to the
 * restored database.
 */
final class VerifierCircleSnapshot
{
    /** @var list<string> Session token hashes of the named people who were online */
    public array $sessionTokenHashes {
        get => FreezePayloadRetirement::copy($this->hashes);
    }

    /** @var list<string> Owned photograph storage */
    private readonly array $hashes;

    /**
     * @param int $namedCount How many people the circle named at the photograph
     * @param list<string> $sessionTokenHashes Session token hashes of the named people who were online
     * @param ?string $freezeId Generation the source worker photographed
     */
    public function __construct(
        public readonly int $namedCount,
        array $sessionTokenHashes,
        public readonly ?string $freezeId = null,
    ) {
        $this->hashes = FreezePayloadRetirement::copy($sessionTokenHashes);
    }

    /** Releases the photograph through its cluster owner, if bound. */
    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->hashes);
    }

    /**
     * Photographs the circle against the hall at the initiator's ready relay.
     *
     * Asked of every installation, backup or not: the circle belongs to the mode, and every
     * installation that can freeze migrates its table (HIL-1118). A project with no
     * session-carrying connections yields an empty photograph for the reason
     * {@see SessionCarrier::capture()} does - there are no browsers to recognize.
     *
     * The owner of a session is read the way the carry-over reads it: the impersonator when
     * there is one, because the right to look at somebody else's account was granted in a
     * database that is about to stop existing, and the person at the keyboard is who the circle
     * named. A guest session has no owner and can be in no circle.
     *
     * Duplicates are removed by session token rather than by hash, so two tabs of one browser
     * count once - the same key {@see SessionCarrier::capture()} deduplicates by.
     *
     * @return self The circle as it stood, with the hashes of the members who were online
     * @throws DatabaseException When the circle, identity or session lookup fails
     * @throws LogicException When a collection's class constants are not configured
     * @throws InvalidArgumentException When a loaded object type does not match its collection
     */
    public static function capture(): self
    {
        $namedUserIds = [];
        $namedCount = 0;
        foreach (Hilos::$db->verifierCircle->listAll() as $member) {
            $namedCount++;
            $identity = Hilos::$db->identities->findByIdentity($member->identityType, $member->identifier);
            if ($identity !== null) {
                $namedUserIds[$identity->userId] = true;
            }
        }

        $connections = Hilos::$rt?->sessionConnectionsSource();
        if ($namedUserIds === [] || $connections === null) {
            return new self($namedCount, []);
        }

        $snapshot = [];
        foreach ($connections->findAuthenticated() as $connection) {
            $token = $connection->sessionToken;
            if ($token === null || isset($snapshot[$token])) {
                continue;
            }

            $session = Hilos::$db->sessions->findByToken($token);
            if ($session === null) {
                continue;
            }

            $userId = $session->userAtKeyboard();
            if ($userId === null || !isset($namedUserIds[$userId])) {
                continue;
            }

            $snapshot[$token] = ProtectedModeRuntime::hashSessionToken($token);
        }

        return new self($namedCount, array_values($snapshot));
    }
}
