<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use SplQueue;

/** Native snapshot metadata that has left its last reader, disposed on the process RT pass. */
final class RtNativeRetirement
{
    /** @var ?SplQueue<Closure(): bool> One bounded visit per job */
    private static ?SplQueue $pending = null;

    /** @var ?Closure(): void Existing process wake */
    private static ?Closure $wake = null;

    /** @param ?Closure(): void $wake Existing dispatch wake, absent on a polling worker or a detached runtime */
    public static function bindWake(?Closure $wake): void
    {
        self::$wake = $wake;
        if (self::hasPending()) {
            $wake?->__invoke();
        }
    }

    /** @param Closure(): void $wake Exact dispatch binding that is leaving */
    public static function unbindWake(Closure $wake): void
    {
        if (self::$wake === $wake) {
            self::$wake = null;
        }
    }

    /**
     * @param array $entries Native metadata to transfer from its last owner
     */
    public static function detach(array &$entries): void
    {
        if ($entries === []) {
            return;
        }
        $owned = $entries;
        $entries = [];
        self::schedule(static function () use (&$owned): bool {
            $entry = array_pop($owned);
            if (is_array($entry)) {
                self::detach($entry);
            }
            return $owned !== [];
        });
    }

    /** @param SplQueue<mixed> $queue Detached structural positions whose effects already ended */
    public static function retireQueue(SplQueue $queue): void
    {
        if (!$queue->isEmpty()) {
            self::schedule(static function () use ($queue): bool {
                $queue->dequeue();
                return !$queue->isEmpty();
            });
        }
    }

    /** @param SignalHoldIndex $index Detached ordered positions */
    public static function retireIndex(SignalHoldIndex $index): void
    {
        if (!$index->isEmpty()) {
            self::schedule(static function () use ($index): bool {
                $position = $index->successor(null);
                if ($position !== null) {
                    $index->remove($position);
                }
                return !$index->isEmpty();
            });
        }
    }

    /** @param Closure(): bool $step One bounded visit, true while another can run */
    public static function schedule(Closure $step): void
    {
        self::$pending ??= new SplQueue();
        self::$pending->enqueue($step);
        self::$wake?->__invoke();
    }

    /** @return bool Whether a later retirement allowance can remove more storage */
    public static function hasPending(): bool
    {
        return self::$pending !== null && !self::$pending->isEmpty();
    }

    /**
     * @param RtWorkBudget $budget Process allowance shared with the arena
     * @throws InvalidArgumentException Never: each metadata entry charges one structural step
     */
    public static function advance(RtWorkBudget $budget): void
    {
        while (self::hasPending() && $budget->take() !== null) {
            self::advanceOne();
        }
    }

    /**
     * Keeps the native queue moving even if the arena needs the rest of the share every round.
     * @param RtWorkBudget $budget Process allowance shared with the arena
     * @throws InvalidArgumentException Never: each metadata entry charges one structural step
     */
    public static function advanceProcessShare(RtWorkBudget $budget): void
    {
        if (self::hasPending() && $budget->take() !== null) {
            self::advanceOne();
        }
        RtRowArena::process()->advanceRetirement($budget);
        self::advance($budget);
    }

    /** @return bool Whether either root or native metadata retirement still owes the process */
    public static function processHasPending(): bool
    {
        return self::hasPending() || RtRowArena::process()->hasPendingRetirement();
    }

    private static function advanceOne(): void
    {
        $step = self::$pending->dequeue();
        if ($step()) {
            self::$pending->enqueue($step);
        }
    }
}
