<?php

declare(strict_types=1);

namespace Hilos\Pages\ChangeLog;

use Hilos\Database\ChangeLog\Section\ChangeLogEntry;
use Hilos\Database\View\Collection\ChangeLogEntries;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\WiringRefusal;
use Throwable;

/**
 * The rows one receipt wrote since its last publication, read once in a flush for every window built from them.
 *
 * The first window that builds reads, inside its own build, so a failed read reaches that window through the door
 * that builds it; the failure is kept and given to every later window as well, and nothing is read for a receipt
 * no window builds. Without the whole receipt asked for, the read stops after one full portion: the flush then
 * declares a long step and asks again, and the read goes on from where it stopped.
 */
final class ChangeLogReceiptRead
{
    /** @var list<ChangeLogEntry> Rows read so far, in source order */
    private array $entries = [];

    /** @var array<string, true> Tables the rows read so far touched under their receipt */
    private array $tables = [];

    private bool $complete = false;

    /** The failed read, given again to every later window and to the flush */
    private ?Throwable $failure = null;

    /**
     * @param int $receiptId Receipt whose rows are read
     * @param ?int $cursor Last row already published, or null for a receipt not remembered
     * @param array<string, true> $publishedTables Tables the rows already published touched under their receipt
     */
    public function __construct(
        public readonly int $receiptId,
        private ?int $cursor,
        private array $publishedTables,
    ) {
    }

    /**
     * Reads the receipt's new rows on the first call and answers every later call from that read.
     *
     * A cursor whose row has left the journal (Clear, aging) reads as nothing new, as a write of noisy columns alone
     * does. So an empty read past a cursor asks whether the cursor row is still there; when it is gone, the receipt is
     * forgotten and read once more from its start, as a receipt not remembered.
     *
     * @param bool $whole Whether the read may go past one full portion
     * @return ?list<int> New journal row numbers in source order, or null while more than one portion remains and the
     *     whole receipt was not asked for
     * @throws HilosException When the journal read fails, now or in an earlier window
     */
    public function entryIds(bool $whole): ?array
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if (!$this->complete) {
            try {
                if ($this->entries === []) {
                    $this->readFirstPortion();
                }
                if (!$whole && !$this->complete) {
                    return null;
                }
                while (!$this->complete) {
                    $this->readPortion();
                }
            } catch (WiringRefusal $refusal) {
                $this->failure = $refusal;
                throw $refusal;
            } catch (HilosException $failure) {
                $this->failure = $failure;
                throw $failure;
            }
        }

        return array_map(static fn (ChangeLogEntry $entry): int => $entry->id, $this->entries);
    }

    /** @return bool Whether the first portion was full and the whole receipt is still to be read */
    public function needsMore(): bool
    {
        return $this->failure === null && !$this->complete && $this->entries !== [];
    }

    /** @return bool Whether the read has reached the receipt's last row */
    public function isComplete(): bool
    {
        return $this->complete;
    }

    /**
     * @return ?int Last row read, the remembered cursor when nothing new was read, or null for a receipt with no row
     *     left to remember
     */
    public function cursor(): ?int
    {
        return $this->cursor;
    }

    /** @return list<int> New rows whose receipt the journal no longer holds; each is a feed row of its own */
    public function bareEntryIds(): array
    {
        $ids = [];
        foreach ($this->entries as $entry) {
            if ($entry->receiptId === null) {
                $ids[] = $entry->id;
            }
        }
        return $ids;
    }

    /** @return bool Whether the new rows change the receipt's own feed row */
    public function touchesReceipt(): bool
    {
        return $this->tables !== [];
    }

    /**
     * Answers whether the receipt's feed row enters a window's set with this read.
     *
     * It enters every set while none of its rows was published, and the set of a window cut to one table when this
     * read is the first to touch that table; elsewhere the row was in the set already, and the read changes it in place.
     *
     * @param ?string $windowTable Table the window is cut to, or null for every table
     * @return bool Whether the receipt row is new to the window
     */
    public function entersSetOf(?string $windowTable): bool
    {
        return $this->publishedTables === []
            || ($windowTable !== null && isset($this->tables[$windowTable]) && !isset($this->publishedTables[$windowTable]));
    }

    /** @return array<string, true> Tables every published row touched once this read is published */
    public function tablesAfter(): array
    {
        return $this->publishedTables + $this->tables;
    }

    /**
     * Gives the flush the failure every window was given.
     *
     * @throws HilosException When the journal read failed
     */
    public function throwFailure(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    /** @throws HilosException When the journal read fails */
    private function readFirstPortion(): void
    {
        $after = $this->cursor;
        $this->readPortion();
        if ($this->entries === [] && $after !== null
            && Hilos::$db->changeLogEntries->sectionEntriesByIds([$after], false)->get($after) === null) {
            $this->cursor = null;
            $this->publishedTables = [];
            $this->readPortion();
        }
    }

    /** @throws HilosException When the journal read fails */
    private function readPortion(): void
    {
        $portion = Hilos::$db->changeLogEntries->receiptEntries($this->receiptId, $this->cursor, ChangeLogEntries::MAX_WINDOW_ROWS);
        foreach ($portion as $entry) {
            $this->entries[] = $entry;
            if ($entry->receiptId !== null) {
                $this->tables[$entry->table] = true;
            }
            $this->cursor = $entry->id;
        }
        $this->complete = count($portion) < ChangeLogEntries::MAX_WINDOW_ROWS;
    }
}
