<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;
use Generator;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Cluster\Peer\Topic\FreezeStringIndex;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\HilosException;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\RtWriteBackpressureException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\RtPreparedDraft;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;
use LogicException;

/** Installed hashes owned by the local window, in RT order. */
final class FreezeWindowLocalHashes
{
    /** @var list<string> Original RT list positions */
    private array $hashes = [];

    /** @var array<int, int> Installed RT positions keyed by prepared index position */
    private array $installed = [];

    private int $nextPosition = 0;
    private readonly FreezeStringIndex $positions;

    /** @var ?Generator<int, int, mixed, void> Preparation of rights already installed on the row */
    public private(set) ?Generator $seed;

    /** @var ?Generator<int, RtWork, int, RtRowValues> Unpublished extension of this list */
    private ?Generator $append = null;

    private ?object $writer = null;
    private ?RtRowValues $previous = null;
    private ?string $added = null;
    private bool $waitingForRt = false;

    /**
     * @param ?RtRowValues $values Existing installed immutable list
     * @param Closure(Generator<int, ?int>): void $retire Releases the index as part of the window budget
     * @throws LogicException When the installed list's lease is unavailable
     */
    public function __construct(?RtRowValues $values, Closure $retire)
    {
        FreezePayloadRetirement::bind($this, $retire);
        $this->positions = new FreezeStringIndex($retire);
        $this->seed = $values === null || $values->isEmptyMap() ? null : $this->seedSteps($values);
    }

    /** Retires the native index and ordered entries in portions. */
    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->installed, $this->hashes);
    }

    /** Drops the completed seeding cursor. */
    public function finishSeed(): void
    {
        $this->seed = null;
    }

    /**
     * @param Closure(): bool $isCurrent Whether the caller can still use this installed list
     * @return Generator<int, int> One part of the shared seeding cursor per paid step
     */
    public function seedFor(Closure $isCurrent): Generator
    {
        while (($seed = $this->seed) !== null && $seed->valid()) {
            $position = $seed->key();
            yield $seed->current();
            if (!$isCurrent()) {
                return;
            }
            if ($this->seed === $seed && $seed->key() === $position) {
                $seed->next();
            }
        }
        $this->finishSeed();
    }

    /**
     * @param string $hash Code or session hash
     * @param ?int $before Exclusive queue-time cutoff, absent for current membership
     * @return bool Whether that fact was installed by the cutoff
     */
    public function contains(string $hash, ?int $before = null): bool
    {
        $lookup = $this->lookup($hash, $before);
        foreach ($lookup as $_) {
        }

        return $lookup->getReturn();
    }

    /** @return int Tail of the installed list for a queue-time lookup */
    public function count(): int
    {
        return count($this->hashes);
    }

    /**
     * @param int $position Next admission notice candidate
     * @return ?string Installed session or end of the list
     */
    public function hashAt(int $position): ?string
    {
        return $this->hashes[$position] ?? null;
    }

    /**
     * @param string $hash Candidate from a validated fact
     * @param ?int $before Exclusive queue-time cutoff, absent for current membership
     * @return Generator<int, int, mixed, bool> Paid exact lookup against installed RT positions
     */
    public function lookup(string $hash, ?int $before = null): Generator
    {
        $position = yield from $this->positions->position($hash);
        $installed = $position === null ? null : ($this->installed[$position] ?? null);

        return $installed !== null && ($before === null || $installed < $before);
    }

    /**
     * @param string $hash Hash whose membership will become visible with the RT write
     * @return Generator<int, int, mixed, int> Paid index insertion, without yet granting membership
     */
    public function preparePosition(string $hash): Generator
    {
        $next = $this->nextPosition++;

        return (yield from $this->positions->rememberPosition($hash, $next)) ?? $next;
    }

    /**
     * @param string $hash Hash installed on the local row
     * @param int $position Its prepared index position
     */
    public function markInstalled(string $hash, int $position): void
    {
        if (!isset($this->installed[$position])) {
            $this->installed[$position] = count($this->hashes);
            $this->hashes[] = $hash;
        }
    }

    /** @param string $hash Hash installed by an immediate local write */
    public function include(string $hash): void
    {
        $position = $this->preparePosition($hash);
        foreach ($position as $_) {
        }
        $this->markInstalled($hash, $position->getReturn());
    }

    /**
     * @param object $writer The local 101 queue or the exact accepted local work
     * @param ?RtRowValues $previous Immutable list that the write will extend
     * @param string $hash One new fact already validated by its source
     * @return ?Generator<int, RtWork, int, RtRowValues> This writer's retained preparation, absent while the other owns the list
     * @throws InvalidFormatException When an installed entry has an invalid shape
     * @throws LogicException When the installed list's lease or writer is unavailable
     */
    public function append(object $writer, ?RtRowValues $previous, string $hash): ?Generator
    {
        if ($this->writer !== null && $this->writer !== $writer) {
            return null;
        }
        $sameBase = $this->previous === $previous
            || ($this->previous !== null && $previous !== null && $this->previous->reader()->sharesValueWith($previous->reader()));
        if ($this->append === null || $this->added !== $hash || !$sameBase) {
            $this->writer = $writer;
            $this->previous = $previous;
            $this->added = $hash;
            $this->append = $this->buildAppend($previous, $hash);
        }
        return $this->append;
    }

    /**
     * @param object $writer The worker that wants to extend the list
     * @return bool Whether a different live writer has a retained append
     */
    public function anotherWriterOwnsAppend(object $writer): bool
    {
        return $this->writer !== null && $this->writer !== $writer;
    }

    /**
     * Drops prepared pages through their arena after publishing or superseding this write.
     *
     * @param ?object $writer Exact departing writer, or null when the window is lifted
     */
    public function cancelAppend(?object $writer = null): void
    {
        if ($writer === null || $this->writer === $writer) {
            $this->append = null;
            $this->writer = null;
            $this->previous = null;
            $this->added = null;
            $this->waitingForRt = false;
        }
    }

    /**
     * @param ProtectedModeRuntime $view Installed row with the list to extend
     * @param bool $passes Whether the hash is a code or an admitted session
     * @param string $hash Validated fact to install
     * @param object $owner Local 101 queue or the exact accepted work
     * @param Closure(): bool $isCurrent The writer's generation and authority check
     * @param bool $retainOnBackpressure Whether to retain the prepared write at the local reader's turn
     * @return Generator<int, int|FreezeWindowWritePause, mixed, ?int> Installed list count after a new right, or null
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws RtWriteBackpressureException When the runtime FIFO is full
     * @throws InvalidArgumentException When the runtime sync cannot be named
     * @throws HilosException When the runtime update cannot be published
     * @throws LogicException When a prepared window list or its page lease is unavailable
     */
    public function install(
        ProtectedModeRuntime $view, bool $passes, string $hash, object $owner, Closure $isCurrent, bool $retainOnBackpressure = false,
    ): Generator {
        while ($isCurrent() && !(yield from $this->lookup($hash))) {
            if (!$isCurrent()) {
                return null;
            }
            $before = $view->windowHashValues($passes);
            $append = $this->append($owner, $before, $hash);
            if ($append === null) {
                yield $retainOnBackpressure && $this->waitingForRt ? FreezeWindowWritePause::RtCapacity : 0;
                continue;
            }

            $preparation = self::payRt($append);
            foreach ($preparation as $bytes) {
                yield $bytes;
                if (!$isCurrent()) {
                    return null;
                }
            }
            $prepared = $preparation->getReturn();
            $position = yield from $this->preparePosition($hash);
            $draft = $prepared;
            yield 0;
            while ($isCurrent()) {
                $current = $view->windowHashValues($passes);
                if ($before !== $current && ($before === null || $current === null
                    || $before->rootIdentity()->get() !== $current->rootIdentity()->get())) {
                    $this->cancelAppend($owner);
                    break;
                }
                if (($retainOnBackpressure || strlen($hash) > FreezePayloadRetirement::BYTES_PER_STEP)
                    && (!$draft instanceof RtPreparedDraft || !$draft->isCurrent())) {
                    $preparation = self::payRt($view->actions->prepareWindowHashesDraft($passes, $prepared));
                    foreach ($preparation as $bytes) {
                        yield $bytes;
                        if (!$isCurrent()) {
                            return null;
                        }
                    }
                    $draft = $preparation->getReturn();
                    yield 0;
                    continue;
                }
                $count = $this->count() + 1;
                try {
                    try {
                        $view->actions->applyPreparedWindowHashes($passes, $draft);
                        return $count;
                    } finally {
                        $installed = $view->windowHashValues($passes)?->rootIdentity()->get() === $prepared->rootIdentity()->get();
                        if ($installed) {
                            $this->markInstalled($hash, $position);
                            $this->cancelAppend($owner);
                        }
                    }
                } catch (RtWriteBackpressureException $failure) {
                    if ($installed || !$retainOnBackpressure) {
                        throw $failure;
                    }
                    $this->waitingForRt = true;
                    yield FreezeWindowWritePause::RtCapacity;
                    $this->waitingForRt = false;
                }
            }
        }

        return null;
    }

    /**
     * @internal Runs an RT storage cursor from a paid freeze walk.
     * @template Value
     * @param Generator<int, RtWork, int, Value> $work Row preparation or read
     * @return Generator<int, int, mixed, Value> Work charged before advancing
     */
    public static function payRt(Generator $work): Generator
    {
        while ($work->valid()) {
            $bytes = $work->current()->bytes;
            yield $bytes;
            $work->send($bytes);
        }
        return $work->getReturn();
    }

    /**
     * @param RtRowValues $values Immutable installed list
     * @return Generator<int, int> Uniquely numbered steps across the nested RT readers
     */
    private function seedSteps(RtRowValues $values): Generator
    {
        foreach ($this->read($values) as $bytes) {
            yield $bytes;
        }
    }

    /**
     * @param RtRowValues $values Immutable installed list
     * @return Generator<int, int, mixed, void> Indexed members in their original order
     * @throws InvalidFormatException When an installed entry has an invalid shape
     * @throws LogicException When an installed lease is unavailable
     */
    private function read(RtRowValues $values): Generator
    {
        yield 0;
        $cursor = $values->reader()->entries();
        while (($entry = yield from self::payRt($cursor->advance())) !== null) {
            $text = $entry->value->reader()->text();
            $hash = '';
            while (($part = yield from self::payRt($text->advance())) !== null) {
                $hash .= $part;
            }
            $this->markInstalled($hash, yield from $this->preparePosition($hash));
        }
    }

    /**
     * @param ?RtRowValues $previous Immutable original list
     * @param string $hash One new entry
     * @return Generator<int, RtWork, int, RtRowValues> Prepared list with the original values shared
     * @throws InvalidFormatException When an installed entry has an invalid shape
     * @throws LogicException When a page lease or writer is unavailable
     */
    private function buildAppend(?RtRowValues $previous, string $hash): Generator
    {
        $arena = RtRowArena::process();
        $writer = new RtRowWriter($arena);
        if ($previous !== null) {
            $cursor = $previous->reader()->entries();
            while (($entry = yield from $cursor->advance()) !== null) {
                yield from $writer->writeEntry($entry->key, $entry->value);
            }
        }
        yield from $writer->write($previous?->reader()->entryCount() ?? 0, yield from RtRowWriter::encode($hash, $arena));

        return yield from $writer->finish();
    }
}
