<?php

declare(strict_types=1);

namespace Hilos\Runtime\Stream;

use Hilos\Core\Daemon\RtMetadataMap;
use Hilos\Core\Daemon\RtStalenessBacking;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use SplQueue;
use WeakMap;
use WeakReference;

/**
 * @internal Queued and physically issued thaw positions on a single worker transport.
 * Framework-first: the positions are private to the original stream and end with it.
 */
final class RtWorkerThawTurns
{
    /** @var RtMetadataMap<RtStalenessBacking<int>> Queued stream positions by exact row and notice number */
    private RtMetadataMap $queued;

    /** @var RtMetadataMap<RtWorkerThawWrite> Next write currently watched on each exact row */
    private RtMetadataMap $writes;

    /** @var RtMetadataMap<int> Latest physically admitted thaw notice, while an older cut may need it */
    private readonly RtMetadataMap $written;

    /** @var WeakMap<RtWorkerThawCapture, true> Outstanding readers, owned by their ordinary or exact preparations */
    private readonly WeakMap $captures;

    /**
     * @var RtMetadataMap<array{int, int, RtMetadataMap<array{int, ?int}>}> First and next index and previous positions by row.
     * Each row's changes have consecutive indices, including after a prefix is retired.
     */
    private readonly RtMetadataMap $history;

    /** @var SplQueue<WeakReference<RtWorkerThawCapture>|array{string, int, bool}> Readers and changes in admission order */
    private readonly SplQueue $retirement;

    private int $revision = 0;
    private int $sequence = 0;
    private bool $closed = false;

    /** Starts with an empty ledger for a new worker transport. */
    public function __construct()
    {
        $this->queued = new RtMetadataMap();
        $this->writes = new RtMetadataMap();
        $this->written = new RtMetadataMap();
        $this->captures = new WeakMap();
        $this->history = new RtMetadataMap();
        $this->retirement = new SplQueue();
    }

    /** @return RtWorkerThawCapture Pin of the current positions, without sharing the live maps */
    public function capture(): RtWorkerThawCapture
    {
        $capture = new RtWorkerThawCapture($this, ++$this->revision, $this->sequence);
        if (!$this->closed) {
            $this->captures[$capture] = true;
            $this->retirement->enqueue(WeakReference::create($capture));
        }

        return $capture;
    }

    /**
     * @return bool Whether a confirming turn may precede the loss on this transport
     */
    public function hasQueuedThaws(): bool
    {
        return !$this->closed && !$this->queued->isEmpty();
    }

    /**
     * The first change at or after a reader's revision records the value it saw.
     *
     * @param int $revision Admission revision of a live capture
     * @param string $collection Collection of the confirming write
     * @param string $row Confirmed row
     * @return ?int Original queued position, absent on a row with no thaw or a retired transport
     */
    public function revisionAt(int $revision, string $collection, string $row): ?int
    {
        if ($this->closed) {
            return null;
        }
        $key = self::rowKey($collection, $row);
        $history = $this->history->get($key);
        if ($history !== null) {
            [$first, $end, $changes] = $history;
            $last = $end;
            while ($first < $last) {
                $middle = $first + intdiv($last - $first, 2);
                if ($changes->get((string)$middle)[0] < $revision) {
                    $first = $middle + 1;
                } else {
                    $last = $middle;
                }
            }
            if ($first < $end) {
                return $changes->get((string)$first)[1];
            }
        }

        return $this->queued->get($key)?->lastEntry()[1] ?? null;
    }

    /**
     * @param string $collection Collection of the confirming write
     * @param list<string> $rows Confirmed rows named by this thaw
     * @param int $position Outgoing stream position preceding the thaw
     * @return int Notice number shared by the queued rows
     */
    public function enqueue(string $collection, array $rows, int $position): int
    {
        $notice = ++$this->sequence;
        if (!$this->closed) {
            foreach ($rows as $row) {
                $key = self::rowKey($collection, $row);
                $notices = $this->queued->get($key);
                if ($notices === null) {
                    $notices = new RtStalenessBacking();
                    $this->queued->put($key, $notices);
                }
                $this->rememberPosition($key, $notices->lastEntry()[1] ?? null);
                $notices->write((string)$notice, $position);
            }
        }

        return $notice;
    }

    /**
     * @param string $collection Collection being frozen immediately
     * @param list<string> $rows Rows whose pending thaws would undo the freeze
     */
    public function cancel(string $collection, array $rows): void
    {
        if ($this->closed) {
            return;
        }
        foreach ($rows as $row) {
            $key = self::rowKey($collection, $row);
            $notices = $this->queued->get($key);
            if ($notices !== null) {
                $this->rememberPosition($key, $notices->lastEntry()[1]);
                $this->queued->forget($key);
            }
        }
    }

    /**
     * @param string $collection Collection of the thaw reaching its turn
     * @param list<string> $rows Rows originally named in the notice
     * @param int $notice Original notice number
     * @return list<string> Rows whose thaw was still queued and can now be sent
     */
    public function take(string $collection, array $rows, int $notice): array
    {
        $taken = [];
        if ($this->closed) {
            return $taken;
        }
        foreach ($rows as $row) {
            $key = self::rowKey($collection, $row);
            $notices = $this->queued->get($key);
            $noticeKey = (string)$notice;
            if ($notices?->current($noticeKey) === null) {
                continue;
            }
            [$last, $position] = $notices->lastEntry();
            if ($last === $noticeKey) {
                $this->rememberPosition($key, $position);
            }
            $notices->write($noticeKey, null);
            if ($notices->isEmpty()) {
                $this->queued->forget($key);
            }
            $taken[] = $row;
        }

        return $taken;
    }

    /**
     * @param string $collection Collection of a refused notice
     * @param string $row Row in the original visit
     * @return RtWorkerThawWrite Next successful thaw on this link and row
     */
    public function watchWrite(string $collection, string $row): RtWorkerThawWrite
    {
        $key = self::rowKey($collection, $row);
        $write = $this->writes->get($key);
        if ($write === null) {
            $write = new RtWorkerThawWrite();
            $this->writes->put($key, $write);
        }
        ++$write->visits;

        return $write;
    }

    /**
     * @param string $collection Collection of a settled notice
     * @param string $row Row in the original visit
     * @param RtWorkerThawWrite $write Exact next write observed by that visit
     */
    public function forgetWrite(string $collection, string $row, RtWorkerThawWrite $write): void
    {
        $key = self::rowKey($collection, $row);
        if (--$write->visits === 0 && $this->writes->get($key) === $write) {
            $this->writes->forget($key);
        }
    }

    /**
     * @param string $collection Collection in the thaw that actually left the FIFO
     * @param string $row Row confirmed by the write ahead of that thaw
     * @param ?int $notice Exact notice written at this turn, absent for a direct turn
     */
    public function noteWritten(string $collection, string $row, ?int $notice = null): void
    {
        $key = self::rowKey($collection, $row);
        $write = $this->writes->get($key);
        if ($write !== null) {
            $write->written = true;
            $this->writes->forget($key);
        }
        if (count($this->captures) > 0) {
            $number = $notice ?? ++$this->sequence;
            if ($number > ($this->written->get($key) ?? 0)) {
                $this->written->put($key, $number);
                $this->retirement->enqueue([$key, $number, true]);
            }
        }
    }

    /**
     * @param string $collection Collection affected by an exact loss
     * @param string $row Original row in that loss
     * @param int $through Last thaw admitted when its loss position was reserved
     * @return bool Whether a subsequent thaw for this row already reached this exact transport
     */
    public function hasWrittenAfter(string $collection, string $row, int $through): bool
    {
        return ($this->written->get(self::rowKey($collection, $row)) ?? 0) > $through;
    }

    /** Invalidates original captures at once and leaves storage to the retirement budget. */
    public function close(): void
    {
        $this->closed = true;
    }

    /** @return bool Whether the physical worker's thaw turns have ended */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * @param RtWorkBudget $budget Allowance of the worker stream pass
     * @return bool Whether a later allowance can release more storage
     * @throws InvalidArgumentException Never: retirement spends one structural step at a time
     */
    public function retire(RtWorkBudget $budget): bool
    {
        while (!$this->retirement->isEmpty()) {
            $entry = $this->retirement->bottom();
            if ($entry instanceof WeakReference && !$this->closed && $entry->get() !== null) {
                return false;
            }
            if ($budget->take() === null) {
                return true;
            }
            $this->retirement->dequeue();
            if (is_array($entry)) {
                [$key, $index, $written] = $entry;
                if ($written) {
                    if ($this->written->get($key) === $index) {
                        $this->written->forget($key);
                    }
                    continue;
                }
                [, $end, $changes] = $this->history->get($key);
                $changes->forget((string)$index);
                if ($index + 1 === $end) {
                    $this->history->forget($key);
                } else {
                    $this->history->put($key, [$index + 1, $end, $changes]);
                }
            }
        }

        return $this->closed && $this->retireClosedTurns($budget);
    }

    /**
     * @param string $key Exact row whose queued position changes
     * @param ?int $position Stream position it held before the change
     */
    private function rememberPosition(string $key, ?int $position): void
    {
        if (count($this->captures) === 0) {
            return;
        }
        [$first, $end, $changes] = $this->history->get($key) ?? [0, 0, new RtMetadataMap()];
        if ($end > $first && $changes->get((string)($end - 1))[0] === $this->revision) {
            return;
        }
        $changes->put((string)$end, [$this->revision, $position]);
        $this->history->put($key, [$first, $end + 1, $changes]);
        $this->retirement->enqueue([$key, $end, false]);
    }

    /**
     * @param string $collection Collection of the queued thaw
     * @param string $row Confirmed row
     * @return string Unambiguous history key across collections
     */
    private static function rowKey(string $collection, string $row): string
    {
        return strlen($collection) . ':' . $collection . $row;
    }

    /**
     * @param RtWorkBudget $budget Allowance of the worker stream pass
     * @return bool Whether this closed transport still holds queued turns or write watches
     * @throws InvalidArgumentException Never: retirement spends one structural step at a time
     */
    private function retireClosedTurns(RtWorkBudget $budget): bool
    {
        if ($this->queued->isEmpty() && $this->writes->isEmpty()) {
            return false;
        }
        if ($budget->take() === null) {
            return true;
        }
        $this->queued = new RtMetadataMap();
        $this->writes = new RtMetadataMap();
        return false;
    }
}
