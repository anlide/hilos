<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;
use Generator;
use Hilos\Cluster\Peer\Topic\FreezeStringIndex;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;
use LogicException;

/** The standalone master's prepared membership for one installed verification window. */
final class StandaloneWindowAccess
{
    public readonly FreezeWindowLocalHashes $passes;
    public readonly FreezeWindowLocalHashes $admissions;

    private readonly FreezeStringIndex $notices;

    private ?RtRowValues $circleBasis = null;
    private ?FreezeWindowLocalHashes $circle = null;
    private readonly ?RtRowValues $generation;
    private readonly ?int $startedAt;

    /**
     * @param ProtectedModeRuntime $view Local verification row
     * @param Closure(Generator<int, ?int>): void $retire Returns the indexes to the same budget after use
     * @throws LogicException When an installed list lease has closed
     */
    public function __construct(public readonly ProtectedModeRuntime $view, private readonly Closure $retire)
    {
        $this->passes = new FreezeWindowLocalHashes($view->windowHashValues(passes: true), $retire);
        $this->admissions = new FreezeWindowLocalHashes($view->windowHashValues(passes: false), $retire);
        $this->generation = $view->generationValue();
        $this->startedAt = $view->startedAt;
        $this->notices = new FreezeStringIndex($retire);
    }

    /**
     * @param string $hash Session whose personalized frame is about to be ordered
     * @param Closure(): bool $isCurrent Whether the same live window still owes the effect
     * @return Generator<int, int, mixed, bool> Whether this source is the first to order that session's frame
     */
    public function claimNotice(string $hash, Closure $isCurrent): Generator
    {
        $claim = $this->notices->include($hash);
        foreach ($claim as $bytes) {
            yield $bytes;
            if (!$isCurrent()) {
                return false;
            }
        }

        return !$claim->getReturn();
    }

    /**
     * @param ?ProtectedModeRuntime $current Live verification row
     * @return bool Whether that row is still the original window
     * @throws LogicException When an installed list lease has closed
     */
    public function describes(?ProtectedModeRuntime $current): bool
    {
        return $current?->getState() === $this->view->getState()
            && $current->phase === StateProtectedModeRuntime::PHASE_VERIFYING && $current->startedAt === $this->startedAt
            && self::sameList($this->generation, $current->generationValue());
    }

    /**
     * @param ?RtRowValues $before Captured list
     * @param ?RtRowValues $after Installed list
     * @return bool Whether both readers have the same immutable basis
     * @throws LogicException When an installed list lease has closed
     */
    public static function sameList(?RtRowValues $before, ?RtRowValues $after): bool
    {
        return $before === $after || ($before !== null && $after !== null && $before->reader()->sharesValueWith($after->reader()));
    }

    /**
     * @param Closure(): bool $isCurrent Whether the original window still holds
     * @return Generator<int, int> Paid portions of the actual installed circle
     * @throws LogicException When an installed list lease has closed
     */
    public function prepareCircle(Closure $isCurrent): Generator
    {
        do {
            yield 0;
            if (!$isCurrent()) {
                return;
            }
            $basis = $this->view->circleHashValues();
            if ($this->circle === null || !self::sameList($this->circleBasis, $basis)) {
                $this->circleBasis = $basis;
                $this->circle = new FreezeWindowLocalHashes($basis, $this->retire);
            }
            yield from $this->circle->seedFor($isCurrent);
        } while ($isCurrent() && !$this->circleIsCurrent());
    }

    /**
     * @return ?Closure(?string, ?string): bool Original membership with an exclusive admission cutoff
     * @throws LogicException When an installed list lease has closed
     */
    public function captureLockoutRule(): ?Closure
    {
        if ($this->admissions->seed !== null) {
            return null;
        }
        $circle = null;
        if ($this->view->circleHashValues()?->isEmptyMap() === false) {
            if (!$this->circleIsCurrent()) {
                return null;
            }
            $circle = $this->circle;
        }
        $admissions = $this->admissions;
        $cutoff = $admissions->count();
        $operator = $this->view->browserInitiatorHash();
        $key = $this->view->initiatorAcceptKey;
        return static fn (?string $acceptKey, ?string $hash): bool => $key !== $acceptKey && ($hash === null
            || (($operator === null || !hash_equals($operator, $hash)) && !$admissions->contains($hash, $cutoff) && !$circle?->contains($hash)));
    }

    /**
     * @param ?string $acceptKey Original accept key, absent for a session-only check
     * @param string $sessionHash Session resolved by the original socket
     * @return ?bool Whether that session is held out, or null while its circle basis needs preparation
     * @throws LogicException When an installed list lease has closed
     */
    public function locksOut(?string $acceptKey, string $sessionHash): ?bool
    {
        if ($this->admissions->seed !== null) {
            return null;
        }
        $operator = $this->view->browserInitiatorHash();
        if (($acceptKey !== null && $this->view->initiatorAcceptKey === $acceptKey)
            || ($operator !== null && hash_equals($operator, $sessionHash)) || $this->admissions->contains($sessionHash)) {
            return false;
        }

        return $this->circleIsCurrent() ? !$this->circle->contains($sessionHash) : null;
    }

    /**
     * @return bool Whether the prepared membership still describes the circle on the row
     * @throws LogicException When an installed list lease has closed
     */
    private function circleIsCurrent(): bool
    {
        return $this->circle !== null && $this->circle->seed === null
            && self::sameList($this->circleBasis, $this->view->circleHashValues());
    }
}
