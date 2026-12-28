<?php

declare(strict_types=1);

namespace Hilos\Auth\Session;

use Closure;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Runtime\View\Item\HilosSessionConnection;
use WeakReference;

/** Handshake result shared by pending replies for the same socket and target identity. */
final class SessionStateVisit
{
    public bool $ended = false;

    /** @var ?HilosSessionConnection Socket row that received the session write */
    public ?HilosSessionConnection $connection = null;

    /** @var bool Whether that write replaced the session or the author of a row that existed before it */
    public bool $changedComposer = false;

    private ?int $generation = null;
    private ?bool $confirmed = null;

    /** @var ?WeakReference<Closure> Handshake continuation while the router or the worker owns it */
    private ?WeakReference $handshake = null;

    /**
     * @param int $generation Membership generation after the session write
     * @return Closure(bool): void Confirmation shared by the effects of this visit
     */
    public function awaitHandshake(int $generation): Closure
    {
        $this->generation = $generation;
        $visit = WeakReference::create($this);
        $complete = static function (bool $applied) use ($visit): void {
            $current = $visit->get();
            if ($current !== null) {
                $current->confirmed = $applied;
            }
        };
        $this->handshake = WeakReference::create($complete);
        return $complete;
    }

    /**
     * @param int $generation Current membership generation of the original connection
     * @return bool Whether the handshake still belongs to this generation
     */
    public function matchesGeneration(int $generation): bool
    {
        return $this->generation === $generation;
    }

    /**
     * @param ?HilosSessionConnection $current Connection read from the live registry
     * @param SessionStateSignalData $frame Identity the visit applied
     * @return bool Whether the original row still carries that identity and generation
     */
    public function matchesConnection(?HilosSessionConnection $current, SessionStateSignalData $frame): bool
    {
        return $current !== null && $this->connection?->sameIncarnation($current) && !$current->isUnregisterOwed()
            && $current->staleSince() === null && $current->sessionId === $frame->sessionId && $current->userId === $frame->userId
            && $current->sessionToken === $frame->sessionToken && $this->matchesGeneration($current->membershipGeneration);
    }

    /**
     * Worker retirement may drop a group continuation without calling it.
     *
     * @return ?bool Handshake outcome, or null while the continuation is still owed
     */
    public function handshakeConfirmation(): ?bool
    {
        return $this->confirmed ?? ($this->handshake?->get() === null ? false : null);
    }
}
