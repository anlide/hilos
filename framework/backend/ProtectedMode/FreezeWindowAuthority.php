<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;

/** The part of a decision that authorizes one queued window action. */
final readonly class FreezeWindowAuthority
{
    /**
     * @param int $term Term that authorized the action
     * @param string $generation Window whose rights the action changes
     * @param string $phase Phase in which the action was accepted
     * @param string $entryMode Full freeze or direct window
     * @param bool $barrierClosed Whether the action already relied on closure
     */
    private function __construct(
        public int $term,
        public string $generation,
        public string $phase,
        public string $entryMode,
        public bool $barrierClosed,
    ) {
    }

    /**
     * @param ?FreezeIntent $intent Current decision on the action's side of the session order
     * @return ?self Guard for the occupied generation, if any
     */
    public static function fromIntent(?FreezeIntent $intent): ?self
    {
        $target = $intent?->target;
        if ($target?->descriptor->freezeId === null
            || ($target->phase !== ProtectedModeRuntime::PHASE_ACTIVE && $target->phase !== ProtectedModeRuntime::PHASE_VERIFYING)) {
            return null;
        }
        return new self($intent->term, $target->descriptor->freezeId, $target->phase, $target->entryMode, $target->barrierClosed);
    }

    /**
     * @param ?FreezeIntent $intent Latest authoritative decision
     * @return bool Whether the action still belongs to this phase and generation, including after rights updates
     */
    public function matches(?FreezeIntent $intent): bool
    {
        $target = $intent?->target;
        return $intent?->term === $this->term && $target?->descriptor->freezeId === $this->generation
            && $target->entryMode === $this->entryMode && (!$this->barrierClosed || $target->barrierClosed)
            // A full freeze can photograph its circle at ready, before the same generation enters verification.
            && ($target->phase === $this->phase || ($this->phase === ProtectedModeRuntime::PHASE_ACTIVE
                && $target->phase === ProtectedModeRuntime::PHASE_VERIFYING));
    }
}
