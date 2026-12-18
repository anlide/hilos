<?php

declare(strict_types=1);

namespace Hilos\Pages\ChangeLog;

use Closure;
use Hilos\Constants\HilosPageConstants;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedItemKind;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\WiringRefusal;

/**
 * Publishes what receipts wrote into the open feed and table-history windows, after a worker pass drains its input.
 *
 * The memory is the journal agent's own: its one worker in the cluster serves these windows and
 * receives the receipt frames, nobody else reads it, and a restart may lose it. Windows then come
 * back with a cold read, and a receipt the worker no longer remembers is announced again rather
 * than kept quiet.
 */
final class ChangeLogLiveWindows
{
    /** Receipts whose publication progress is remembered; the least recently written is forgotten first. */
    private const int REMEMBERED_RECEIPTS = 1024;

    /** Watchdog budget for one receipt read past its first portion and published into every open window. */
    private const int LONG_PUBLICATION_SECONDS = 120;

    /** @var array<int, true> Receipts written since the last flush, in arrival order */
    private array $marked = [];

    /**
     * @var array<int, array{int, array<string, true>}> Per receipt, least recently written first: the last journal
     *     row published and the tables the published rows touched under it
     */
    private array $published = [];

    /**
     * @param Closure(string): void $logError Agent log for a receipt whose publication failed
     * @param Closure(string, float, Closure): mixed $longOperation The agent's declared long step, for a receipt whose
     *     new rows take more than one portion
     */
    public function __construct(private readonly Closure $logError, private readonly Closure $longOperation)
    {
    }

    /**
     * Notes a written receipt for the next flush, only while a feed or a table history is open.
     *
     * @param int $receiptId Receipt the write was made under
     */
    public function mark(int $receiptId): void
    {
        if ($this->acceptKeys(HilosPageConstants::HILOS_CHANGE_LOG_FEED) === []
            && $this->acceptKeys(HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY) === []) {
            return;
        }
        $this->marked[$receiptId] = true;
    }

    /**
     * Publishes the journal rows each marked receipt wrote since its last publication.
     *
     * Nothing is read without a mark or once every window has closed. A receipt's new rows are read
     * inside the build of the first window, once for all of them, and no mark outlives the flush. The
     * worker flushes after a pass has handled its incoming frames and delivery outcomes; a receipt
     * whose trigger work has not settled is marked only once it has, and the worker keeps its idle
     * wait short meanwhile. Rows that take more than one portion are read and published as the agent's
     * declared long step. A failed read freezes every window it was built for, is logged, and costs
     * that receipt this flush; the next write under it reads again from what was published.
     *
     * @throws DbCollectionNotReadableException When the worker's wiring does not admit the journal read
     */
    public function flush(): void
    {
        if ($this->marked === []) {
            return;
        }
        $receiptIds = array_keys($this->marked);
        $this->marked = [];
        $feed = $this->acceptKeys(HilosPageConstants::HILOS_CHANGE_LOG_FEED);
        $history = $this->acceptKeys(HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY);
        if ($feed === [] && $history === []) {
            return;
        }
        foreach ($receiptIds as $receiptId) {
            try {
                $this->publishReceipt($receiptId, $feed, $history);
            } catch (WiringRefusal $refusal) {
                throw $refusal;
            } catch (HilosException $failure) {
                ($this->logError)("Cannot publish journal receipt {$receiptId} to live windows: {$failure->getMessage()}");
            }
        }
    }

    /**
     * Publishes one receipt and remembers how far it was published.
     *
     * The first pass reads at most one portion; a receipt with more rows is published again, whole,
     * inside the agent's declared long step, by the same read that goes on from where it stopped.
     *
     * @param int $receiptId Marked receipt
     * @param list<string> $feed Connections holding the feed
     * @param list<string> $history Connections holding a table history
     * @throws HilosException When the journal read fails or the long step cannot be declared
     */
    private function publishReceipt(int $receiptId, array $feed, array $history): void
    {
        [$cursor, $tables] = $this->published[$receiptId] ?? [null, []];
        $read = new ChangeLogReceiptRead($receiptId, $cursor, $tables);
        $this->publishWindows($read, $feed, $history, false);
        if ($read->needsMore()) {
            ($this->longOperation)(
                "publish journal receipt {$receiptId} to live windows",
                self::LONG_PUBLICATION_SECONDS,
                function () use ($read, $feed, $history): void {
                    $this->publishWindows($read, $feed, $history, true);
                },
            );
        }
        $read->throwFailure();
        if (!$read->isComplete()) {
            return;
        }

        unset($this->published[$receiptId]);
        $last = $read->cursor();
        if ($last === null) {
            return;
        }
        $this->published[$receiptId] = [$last, $read->tablesAfter()];
        while (count($this->published) > self::REMEMBERED_RECEIPTS) {
            unset($this->published[array_key_first($this->published)]);
        }
    }

    /**
     * Builds every open window from the one read: a pass that is not whole stops at the first window that finds
     * more than one portion, which then builds nothing.
     *
     * @param ChangeLogReceiptRead $read The receipt's new rows, read by the first window that builds
     * @param list<string> $feed Connections holding the feed
     * @param list<string> $history Connections holding a table history
     * @param bool $whole Whether the read may go past its first portion
     */
    private function publishWindows(ChangeLogReceiptRead $read, array $feed, array $history, bool $whole): void
    {
        $receiptRows = [];
        $bareRows = null;
        $feedBuild = static function (HilosChangeLogFeedTable $table, TableQueryDTO $query) use (
            $read,
            $whole,
            &$receiptRows,
            &$bareRows,
        ): array {
            if ($read->entryIds($whole) === null) {
                return [];
            }
            $rows = [];
            if ($read->touchesReceipt()) {
                $first = $read->entersSetOf(HilosChangeLogFeedTable::feedTable($query));
                $type = $first ? TableMutationType::Create : TableMutationType::Update;
                $rows = $receiptRows[$type->value] ??= $table->publicationMutations(
                    ChangeLogFeedItemKind::RECEIPT,
                    $read->receiptId,
                    $first,
                );
            }
            if ($bareRows === null) {
                $bareRows = [];
                foreach ($read->bareEntryIds() as $entryId) {
                    array_push($bareRows, ...$table->publicationMutations(ChangeLogFeedItemKind::ENTRY, $entryId, true));
                }
            }
            return [...$rows, ...$bareRows];
        };
        $historyRows = [];
        $historyBuild = static function (HilosChangeLogHistoryTable $table, TableQueryDTO $query) use (
            $read,
            $whole,
            &$historyRows,
        ): array {
            $entryIds = $read->entryIds($whole);
            if ($entryIds === null) {
                return [];
            }
            $name = HilosChangeLogHistoryTable::historyTable($query);
            return $name === null
                ? $table->publicationMutations($entryIds, $query)
                : ($historyRows[$name] ??= $table->publicationMutations($entryIds, $query));
        };

        $windows = [
            [HilosPageConstants::HILOS_CHANGE_LOG_FEED, $feed, HilosChangeLogFeedTable::TABLE, $feedBuild],
            [HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY, $history, HilosChangeLogHistoryTable::TABLE, $historyBuild],
        ];
        foreach ($windows as [$page, $acceptKeys, $tableKey, $build]) {
            foreach ($acceptKeys as $acceptKey) {
                Hilos::$browser?->publishTableMutations($page, $acceptKey, $tableKey, $build);
                if (!$whole && $read->needsMore()) {
                    return;
                }
            }
        }
    }

    /**
     * @param string $page Feed or table-history page
     * @return list<string> Connections this worker serves on the page
     */
    private function acceptKeys(string $page): array
    {
        return Hilos::$sr?->getAcceptKeysForPage($page) ?? [];
    }
}
