<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use DateTimeImmutable;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\TruthSource\DbWriteGuard;
use Hilos\Core\TruthSource\Exception\CreateNotAllowedException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\ChangeLogAgedReceipt;
use Hilos\Database\ChangeLog\ChangeLogAgedReceipts;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedAnchor;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedFilter;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedItem;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedItemKind;
use Hilos\Database\ChangeLog\Section\ChangeLogPerson;
use Hilos\Database\ChangeLog\Section\ChangeLogReadCollection;
use Hilos\Database\ChangeLog\Section\ChangeLogReadSnapshot;
use Hilos\Database\ChangeLog\Section\ChangeLogReceipt;
use Hilos\Database\ChangeLog\Section\ChangeLogReceiptHeader;
use Hilos\Database\ChangeLog\Section\ChangeLogTouchedRecord;
use Hilos\Database\ChangeLog\Section\ChangeLogTouchedTable;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseBinding;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Database\Exception\Transaction\NestedTransactionRefusedException;
use Hilos\Database\Entity\Collection\ChangeLogReceipts as EntityChangeLogReceipts;
use Hilos\Database\Entity\Item\ChangeLogChange as EntityChangeLogChange;
use Hilos\Database\Entity\Item\ChangeLogEntry as EntityChangeLogEntry;
use Hilos\Database\Entity\Item\ChangeLogTable as EntityChangeLogTable;
use Hilos\Database\Entity\Item\ChangeLogValue as EntityChangeLogValue;
use Hilos\Database\MysqlClientErrorCode;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\Object\Item\ChangeLogReceipt as ObjectChangeLogReceipt;
use Hilos\Database\Object\Objects;
use Hilos\Database\View\Collection\ChangeLogEntries as ViewChangeLogEntries;
use Hilos\Hilos;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Hilos\HilosException;

/**
 * @extends Objects<ObjectChangeLogReceipt>
 * @method ObjectChangeLogReceipt|null current()
 * @method ObjectChangeLogReceipt|null first()
 * @method ObjectChangeLogReceipt|null last()
 * @method ObjectChangeLogReceipt|null get(int|string $key)
 * @method ObjectChangeLogReceipt|null offsetGet(mixed $offset)
 */
class ChangeLogReceipts extends Objects
{
    public const string OBJECT_CLASS = ObjectChangeLogReceipt::class;
    public const string ENTITY_COLLECTION_CLASS = EntityChangeLogReceipts::class;
    public const string COLLECTION_KEY = HilosDbContext::changeLogReceipts;
    public const bool CACHE_ROWS = false;

    private const string DATABASE_REQUIRED_MESSAGE = 'Journal section reads require a database-backed collection';

    /** @var int Days from the first instant of the month to midnight on the 15th */
    private const int MID_MONTH_DAY_OFFSET = 14;

    /** @var int Hours from midnight on the 15th to noon */
    private const int MID_MONTH_HOUR_OFFSET = 12;

    /** @var int Milliseconds the split receipt sits before the next month */
    private const int SPLIT_BOUNDARY_LEAD_MS = 1;

    /** @var string Result column for the count of journal rows on one receipt */
    private const string ENTRY_COUNT_COLUMN = 'entry_count';

    /** @var int Stored rows a lost-insert search reads: enough to tell one match from several */
    private const int SENT_RECEIPT_SEARCH_LIMIT = 2;

    /**
     * UNION, full-key navigation and summaries cannot be expressed by scalar key/page reads.
     * Every query uses the journal Entities' shared binding; no snapshot enters the ORM map.
     *
     * @param ChangeLogFeedFilter $filter Receipt and bare-entry filters
     * @param ?ChangeLogFeedAnchor $anchor Complete time, kind and row key, or an edge
     * @param TableAnchorDirection $direction Side of the anchor in newest-first order
     * @param int $limit Requested rows, capped at the section window limit
     * @param int $skip Nonnegative edge offset, at most the table count ceiling
     * @param ?array<int, string> $openReceiptMonths Archive facts from the enclosing snapshot
     * @return ChangeLogReadCollection<ChangeLogFeedItem> Dense rows in canonical newest-first order
     * @throws InvalidArgumentException When a skip is used with an anchor
     * @throws HilosException When journal or person SQL fails
     */
    public function feedWindow(
        ChangeLogFeedFilter $filter,
        ?ChangeLogFeedAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        int $skip = 0,
        ?array $openReceiptMonths = null,
    ): ChangeLogReadCollection {
        if ($anchor !== null && $skip !== 0) {
            throw new InvalidArgumentException('Change log skip requires an edge');
        }
        $skip = max(0, $skip);
        $limit = max(0, min(ViewChangeLogEntries::MAX_WINDOW_ROWS, $limit));
        if ($skip > TableConstants::COUNT_CEILING || $limit === 0) {
            return ChangeLogReadCollection::fromArray([]);
        }
        return ChangeLogReadSnapshot::read(
            function (array $months) use ($filter, $anchor, $direction, $limit, $skip): ChangeLogReadCollection {
                $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
                $params = [];
                $sources = $this->feedSources($filter, $params, $months);
                $anchorClause = self::feedAnchorClause($anchor, $direction, $params);
                $order = $direction === TableAnchorDirection::After
                    ? 'created_at DESC, kind ASC, id DESC' : 'created_at ASC, kind DESC, id ASC';
                $rows = Database::sql(
                    "SELECT feed.`created_at`, feed.`kind`, feed.`id` FROM ({$sources}) feed"
                    . " WHERE 1 = 1{$anchorClause} ORDER BY {$order} LIMIT {$limit} OFFSET {$skip}",
                    $params,
                    index: $binding->connectionIndex,
                )->rows();
                if ($direction === TableAnchorDirection::Before) {
                    $rows = array_reverse($rows);
                }
                return $this->feedItems($rows, $months);
            },
            $openReceiptMonths,
        );
    }

    /**
     * @param ChangeLogFeedFilter $filter Receipt and bare-entry filters
     * @param int $ceiling Exact-count ceiling, clamped to the table ceiling
     * @param ?array<int, string> $openReceiptMonths Archive facts from the enclosing snapshot
     * @return int Matching rows, capped at the clamped ceiling plus one without hydrating entries
     * @throws HilosException When journal or person SQL fails
     */
    public function feedCount(
        ChangeLogFeedFilter $filter,
        int $ceiling = TableConstants::COUNT_CEILING,
        ?array $openReceiptMonths = null,
    ): int {
        return ChangeLogReadSnapshot::read(
            fn (array $months): int => $this->boundedFeedCount($filter, null, $ceiling, $months),
            $openReceiptMonths,
        );
    }

    /**
     * @param ChangeLogFeedFilter $filter Receipt and bare-entry filters
     * @param ChangeLogFeedAnchor $anchor Complete row key
     * @param int $ceiling Exact-count ceiling, clamped to the table ceiling
     * @param ?array<int, string> $openReceiptMonths Archive facts from the enclosing snapshot
     * @return int Strictly preceding rows in newest-first order, capped at the ceiling plus one
     * @throws HilosException When journal or person SQL fails
     */
    public function feedCountBefore(
        ChangeLogFeedFilter $filter,
        ChangeLogFeedAnchor $anchor,
        int $ceiling = TableConstants::COUNT_CEILING,
        ?array $openReceiptMonths = null,
    ): int {
        return ChangeLogReadSnapshot::read(
            fn (array $months): int => $this->boundedFeedCount($filter, $anchor, $ceiling, $months),
            $openReceiptMonths,
        );
    }

    /**
     * Selects the key over the unfiltered feed sources and hydrates it the way feedWindow hydrates its rows.
     *
     * @param ChangeLogFeedItemKind $kind Receipt or unattributed entry
     * @param int $id Receipt or journal row number of that kind
     * @param ?array<int, string> $openReceiptMonths Archive facts from the enclosing snapshot
     * @return ?ChangeLogFeedItem The feed row, or null for a missing or empty receipt or an entry that is not bare
     * @throws HilosException When journal or person SQL fails
     */
    public function feedItem(ChangeLogFeedItemKind $kind, int $id, ?array $openReceiptMonths = null): ?ChangeLogFeedItem
    {
        return ChangeLogReadSnapshot::read(
            function (array $months) use ($kind, $id): ?ChangeLogFeedItem {
                $row = $this->feedKeyRow(new ChangeLogFeedFilter(), $kind, $id, $months);
                return $row === null ? null : $this->feedItems([$row], $months)->first();
            },
            $openReceiptMonths,
        );
    }

    /**
     * @param ChangeLogFeedFilter $filter Receipt and bare-entry filters
     * @param ChangeLogFeedItemKind $kind Receipt or unattributed entry
     * @param int $id Receipt or journal row number of that kind
     * @param ?array<int, string> $openReceiptMonths Archive facts from the enclosing snapshot
     * @return bool Whether the row is one of those feedCount counts for the filter, read without hydration
     * @throws HilosException When journal or person SQL fails
     */
    public function feedHolds(
        ChangeLogFeedFilter $filter,
        ChangeLogFeedItemKind $kind,
        int $id,
        ?array $openReceiptMonths = null,
    ): bool {
        return ChangeLogReadSnapshot::read(
            fn (array $months): bool => $this->feedKeyRow($filter, $kind, $id, $months) !== null,
            $openReceiptMonths,
        );
    }

    /**
     * @param int $id Receipt row number
     * @return ?ChangeLogReceipt Full summary, or null for a missing or empty receipt
     * @throws DatabaseException When journal or person SQL fails
     */
    public function sectionReceipt(int $id): ?ChangeLogReceipt
    {
        $receipt = $this->sectionReceiptsByIds([$id])->get($id);
        return $receipt?->entryCount > 0 ? $receipt : null;
    }

    /**
     * Summaries aggregate all entries in SQL for finite receipt ids, independently of feed filters.
     * Scalar page reads cannot supply these groups; trigger-written data is never retained here.
     *
     * @param list<int> $ids Selected receipt ids, read in bounded batches and deduplicated
     * @return ChangeLogReadCollection<ChangeLogReceipt> Full summaries keyed by receipt id, omitting missing ids
     * @throws DatabaseException When journal or person SQL fails
     */
    public function sectionReceiptsByIds(array $ids): ChangeLogReadCollection
    {
        if ($ids === []) {
            return ChangeLogReadCollection::fromArray([]);
        }
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
        $entries = $binding->getSqlTableName(EntityChangeLogEntry::_table);
        $tables = $binding->getSqlTableName(EntityChangeLogTable::_table);
        $receipts = [];
        foreach (array_chunk(array_values(array_unique($ids)), ViewChangeLogEntries::MAX_WINDOW_ROWS) as $batch) {
            $headers = $this->sectionHeadersByIds($batch);
            $placeholders = implode(', ', array_fill(0, count($batch), '?'));
            $rows = Database::sql(
                'SELECT l.`receipt_id`, l.`table_id`, t.`name`, COUNT(*) AS records, MIN(l.`id`) AS first_id'
                . " FROM {$entries} l JOIN {$tables} t ON t.`id` = l.`table_id`"
                . " WHERE l.`receipt_id` IN ({$placeholders})"
                . ' GROUP BY l.`receipt_id`, l.`table_id`, t.`name` ORDER BY l.`receipt_id`, first_id',
                $batch,
                index: $binding->connectionIndex,
            )->rows();
            $groups = [];
            $singleIds = [];
            foreach ($rows as $row) {
                $groups[(int)$row['receipt_id']][] = $row;
                if ((int)$row['records'] === 1) {
                    $singleIds[] = (int)$row['first_id'];
                }
            }
            $singles = $this->singleRecordsByIds($singleIds);
            foreach ($headers as $id => $header) {
                $entryCount = 0;
                $touched = [];
                foreach ($groups[$id] ?? [] as $group) {
                    $records = (int)$group['records'];
                    $entryCount += $records;
                    $touched[] = new ChangeLogTouchedTable(
                        (string)$group['name'],
                        $records,
                        $records === 1 ? $singles->get((int)$group['first_id']) : null,
                    );
                }
                $receipts[$id] = new ChangeLogReceipt(
                    $id,
                    $header->createdAt,
                    $header->actor,
                    $header->subject,
                    $header->sessionId,
                    $header->channel,
                    $header->action,
                    $header->agent,
                    $header->source,
                    $entryCount,
                    $touched,
                );
            }
        }
        return ChangeLogReadCollection::fromArray($receipts);
    }

    /**
     * @param list<int> $ids Selected receipt ids, read in bounded batches and deduplicated
     * @return ChangeLogReadCollection<ChangeLogReceiptHeader> Attribution keyed by receipt id without entry summaries
     * @throws DatabaseException When journal or person SQL fails
     */
    public function sectionHeadersByIds(array $ids): ChangeLogReadCollection
    {
        if ($ids === []) {
            return ChangeLogReadCollection::fromArray([]);
        }
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
        $table = $binding->getSqlTableName($this->getTableName());
        $headers = [];
        foreach (array_chunk(array_values(array_unique($ids)), ViewChangeLogEntries::MAX_WINDOW_ROWS) as $batch) {
            $placeholders = implode(', ', array_fill(0, count($batch), '?'));
            $rows = Database::sql(
                'SELECT r.`id`, r.`created_at`, r.`actor_user_id`, r.`subject_user_id`, r.`session_id`,'
                . " r.`channel`, r.`action`, r.`agent`, r.`source` FROM {$table} r WHERE r.`id` IN ({$placeholders})",
                $batch,
                index: $binding->connectionIndex,
            )->rows();
            $personIds = [];
            foreach ($rows as $row) {
                foreach (['actor_user_id', 'subject_user_id'] as $field) {
                    if ($row[$field] !== null) {
                        $personIds[(int)$row[$field]] = true;
                    }
                }
            }
            $people = $this->peopleByIds(array_keys($personIds));
            foreach ($rows as $row) {
                $id = (int)$row['id'];
                $actorId = $row['actor_user_id'] === null ? null : (int)$row['actor_user_id'];
                $subjectId = $row['subject_user_id'] === null ? null : (int)$row['subject_user_id'];
                $headers[$id] = new ChangeLogReceiptHeader(
                    $id,
                    (int)$row['created_at'],
                    $actorId === null ? null : $people->get($actorId),
                    $subjectId === null ? null : $people->get($subjectId),
                    $row['session_id'] === null ? null : (int)$row['session_id'],
                    (string)$row['channel'],
                    (string)$row['action'],
                    $row['agent'] === null ? null : (string)$row['agent'],
                    $row['source'] === null ? null : (string)$row['source'],
                );
            }
        }
        return ChangeLogReadCollection::fromArray($headers);
    }

    /**
     * Inserts one receipt and returns the object built from the values it sent.
     *
     * The insert is not the generic entity save: a migration receipt omits open_handovers, and a
     * lost reply is resolved here. The handover column is written only when the caller retains a
     * local attempt. Membership is the ordinary collection door.
     * The statement goes once, without a reconnect. A failure that lost the link, or found the slot
     * empty, is followed by a search for the sent row on the same connection; that read may
     * reconnect. One match is this receipt; none sends the same insert once more; anything else
     * refuses with the first failure. Any other failure refuses at once.
     *
     * The mounted changeLogReceipts collection is the door. The statement uses that collection's
     * entity binding and its row connection, which for the journal is the primary connection.
     *
     * @param JournalReceiptData $data Attribution stored on the receipt
     * @param bool $retainLocal Whether the insert keeps one local handover
     * @return ObjectChangeLogReceipt Receipt built from the sent values and the returned id
     * @throws DatabaseException When the binding fails, the insert fails and is not recovered, or no id is returned
     * @throws CreateNotAllowedException When no truth source in this process may add a receipt
     * @throws WriteNotAllowedException When the receipt table is not application-writable
     * @throws InvalidArgumentException When the queued DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException Whatever a subscriber to the announcement raises
     * @throws ObjectGetIdStringNotImplementedException When the built row has no id
     */
    public function insertReceipt(JournalReceiptData $data, bool $retainLocal): ObjectChangeLogReceipt
    {
        $binding = $this->getDatabase() ?? throw new DatabaseException('Journal receipt insert requires a database-backed collection');
        Database::assertCanWrite($binding->connectionIndex);
        $objectClass = static::OBJECT_CLASS;
        DbWriteGuard::guardCreate(static::COLLECTION_KEY, static fn(): array => $objectClass::create()->touchedSetKeys());

        $entityClass = static::entityClass();
        $table = $binding->getSqlTableName($entityClass::_table);
        $columns = '`' . $entityClass::actor_user_id . '`, `' . $entityClass::subject_user_id . '`, `'
            . $entityClass::session_id . '`, `' . $entityClass::channel . '`, `' . $entityClass::action . '`, `'
            . $entityClass::agent . '`, `' . $entityClass::source . '`, `' . $entityClass::created_at . '`';
        $values = '?, ?, ?, ?, ?, ?, ?, ?';
        if ($retainLocal) {
            $columns .= ', `' . $entityClass::open_handovers . '`';
            $values .= ', 1';
        }
        $createdAt = TimeHelper::nowMs();
        $insert = "INSERT INTO {$table} ({$columns}) VALUES ({$values})";
        $params = [
            $data->actorUserId,
            $data->subjectUserId,
            $data->sessionId,
            $data->channel,
            $data->action,
            $data->agent,
            $data->source,
            $createdAt,
        ];
        try {
            $receiptId = $this->sendReceiptInsert($insert, $params, $binding->connectionIndex);
        } catch (DatabaseException $failure) {
            $receiptId = $this->recoverLostReceiptInsert($failure, $binding, $data, $createdAt, $retainLocal, $insert, $params);
        }
        if ($receiptId <= 0) {
            throw new DatabaseException('Journal receipt insert did not return an id');
        }

        $receipt = $objectClass::create();
        $receipt->acceptStoredInsert([
            $entityClass::id => $receiptId,
            $entityClass::created_at => $createdAt,
            $entityClass::actor_user_id => $data->actorUserId,
            $entityClass::subject_user_id => $data->subjectUserId,
            $entityClass::session_id => $data->sessionId,
            $entityClass::channel => $data->channel,
            $entityClass::action => $data->action,
            $entityClass::agent => $data->agent,
            $entityClass::source => $data->source,
            $entityClass::open_handovers => $retainLocal ? 1 : 0,
        ]);
        $this[$receipt->getIdString()] = $receipt;

        return $receipt;
    }

    /**
     * Writes only the agent, without reading or retaining a receipt snapshot.
     * Missing and unchanged rows announce nothing; the previous agent is unknown.
     *
     * @param int $receiptId Global receipt row id
     * @param string $writerAgentId Agent that wrote the journaled business row
     * @throws DatabaseException When the binding or update fails or a foreign transaction forbids the write
     * @throws WriteNotAllowedException When no truth source in this process may update receipts
     * @throws InvalidArgumentException When the queued DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException Whatever a subscriber to the announcement raises
     */
    public function recordWriter(int $receiptId, string $writerAgentId): void
    {
        $binding = $this->getDatabase() ?? throw new DatabaseException('Journal receipt writer requires a database-backed collection');
        Database::assertCanWrite($binding->connectionIndex);
        DbWriteGuard::guardCollectionWrite(static::COLLECTION_KEY, TruthSourceOperation::Update);

        $entityClass = static::entityClass();
        $table = $binding->getSqlTableName($entityClass::_table);
        Database::sql(
            "UPDATE {$table} SET `" . $entityClass::agent . '` = ? WHERE `' . $entityClass::id . '` = ?'
            . ' AND NOT (`' . $entityClass::agent . '` <=> ?)',
            [$writerAgentId, $receiptId, $writerAgentId],
            tryReconnect: false,
            index: $binding->connectionIndex,
        );
        if (Database::affectedRows($binding->connectionIndex) < 1) {
            return;
        }

        $row = [$entityClass::agent => $writerAgentId];
        $currentReceiptId = JournalReceiptScope::currentId();
        Hilos::$sr?->queueDbSyncSignal(
            SignalConstants::DB_SYNC_UPDATED,
            new DbSyncUpdatedSignalData(
                static::COLLECTION_KEY,
                (string)$receiptId,
                $row,
                ExecutionContext::currentAcceptKey(),
                ExecutionContext::currentRequestId(),
                previous: [],
                receiptId: $currentReceiptId,
                writerAgentId: $currentReceiptId === null ? null : ExecutionContext::currentAgentId(),
            ),
            connectionIndex: $binding->connectionIndex,
        );
        SourceChangeBus::publish(SourceChange::dbUpdated(
            static::COLLECTION_KEY,
            (string)$receiptId,
            $row,
            ExecutionContext::currentAcceptKey(),
            ExecutionContext::currentRequestId(),
            previous: [],
        ), connectionIndex: $binding->connectionIndex);
    }

    /**
     * Shifts closed receipts into a month the caller already chose, and announces nothing.
     *
     * Entries, field rows, and long values are external writers, so the shift is one
     * SQL transaction on the journal connection rather than an item update. An empty
     * id list writes nothing. A repeated id is shifted once, at its first occurrence.
     *
     * @param list<int> $receiptIds Receipt ids in request order
     * @param DateTimeImmutable $month First instant of the target month, UTC
     * @param bool $split Whether the receipt lands on the last millisecond of the month
     * @return ChangeLogAgedReceipts One result per distinct id, in request order
     * @throws ValidationException When a receipt is missing or still open
     * @throws WriteNotAllowedException When no truth source in this process may update receipts
     * @throws DatabaseException When the binding, the read, or the shift fails, or a foreign transaction forbids the write
     * @throws NestedTransactionRefusedException When a transaction is already open on the journal connection
     * @throws HilosException When a failed shift is rolled back
     */
    public function ageForTest(array $receiptIds, DateTimeImmutable $month, bool $split): ChangeLogAgedReceipts
    {
        $binding = $this->getDatabase() ?? throw new DatabaseException(
            'Journal receipt aging requires a database-backed collection',
        );
        $index = $binding->connectionIndex;
        Database::assertCanWrite($index);
        DbWriteGuard::guardCollectionWrite(static::COLLECTION_KEY, TruthSourceOperation::Update);

        $receiptEntity = static::entityClass();
        $receipts = $binding->getSqlTableName($receiptEntity::_table);
        $entries = $binding->getSqlTableName(EntityChangeLogEntry::_table);
        $changes = $binding->getSqlTableName(EntityChangeLogChange::_table);
        $values = $binding->getSqlTableName(EntityChangeLogValue::_table);
        $orderedIds = self::firstOccurrenceIds($receiptIds);
        if ($orderedIds === []) {
            return ChangeLogAgedReceipts::fromArray([]);
        }

        $createdAtById = [];
        $openHandoversById = [];
        foreach ($this->receiptRows($receipts, $receiptEntity, $orderedIds, $index) as $row) {
            $receiptId = (int)$row[$receiptEntity::id];
            $createdAtById[$receiptId] = (int)$row[$receiptEntity::created_at];
            $openHandoversById[$receiptId] = (int)$row[$receiptEntity::open_handovers];
        }
        foreach ($orderedIds as $receiptId) {
            if (!isset($createdAtById[$receiptId])) {
                throw new ValidationException('No journal receipt ' . $receiptId);
            }
            if ($openHandoversById[$receiptId] > 0) {
                throw new ValidationException('Journal receipt ' . $receiptId . ' is still open');
            }
        }

        if ($split) {
            $shiftBaseMs = self::epochMs($month->modify('+1 month'));
            $receiptCreatedAtMs = $shiftBaseMs - self::SPLIT_BOUNDARY_LEAD_MS;
        } else {
            $receiptCreatedAtMs = self::epochMs($month) + self::midMonthOffsetMs();
            $shiftBaseMs = $receiptCreatedAtMs;
        }

        Database::transactionStart($index);
        try {
            $entryCounts = $this->entryCounts($entries, $orderedIds, $index);
            $aged = [];
            foreach ($orderedIds as $receiptId) {
                $this->shiftReceipt(
                    $values,
                    $changes,
                    $entries,
                    $receipts,
                    $receiptEntity,
                    $receiptId,
                    $createdAtById[$receiptId],
                    $shiftBaseMs,
                    $receiptCreatedAtMs,
                    $split,
                    $index,
                );
                $aged[] = new ChangeLogAgedReceipt(
                    $receiptId,
                    $receiptCreatedAtMs,
                    $entryCounts[$receiptId] ?? 0,
                );
            }
            Database::transactionCommit($index);
        } catch (HilosException $failure) {
            Database::transactionRollback($index);
            throw $failure;
        }

        return ChangeLogAgedReceipts::fromArray($aged);
    }

    /**
     * The only place a receipt INSERT is sent: once, without a reconnect, for the first insert and
     * for the one repeat after a lost reply.
     *
     * @param string $insert Receipt INSERT statement
     * @param list<mixed> $params Sent values, the creation stamp included
     * @param int $connectionIndex Receipt binding connection
     * @return int Auto-increment id returned for the insert
     * @throws DatabaseException When the statement fails, the slot is empty, or the link is lost
     */
    protected function sendReceiptInsert(string $insert, array $params, int $connectionIndex): int
    {
        Database::sql($insert, $params, tryReconnect: false, index: $connectionIndex);

        return Database::lastInsertId($connectionIndex);
    }

    /**
     * Resolves a failed first send. A lost link or an empty slot is resolved by a search for the
     * sent row and at most one repeat of the same insert; any other failure is final. A refusal
     * drops the dead link and rethrows the first failure, so its class and code reach the caller.
     *
     * @param DatabaseException $failure Failure of the first send
     * @param DatabaseBinding $binding Receipt binding the insert used
     * @param JournalReceiptData $data Attribution the insert sent
     * @param int $createdAt Creation stamp the insert sent
     * @param bool $retainLocal Whether the insert wrote one local handover
     * @param string $insert Receipt INSERT statement
     * @param list<mixed> $params Sent values
     * @return int Id of the stored receipt
     * @throws DatabaseException The first failure, when it did not lose the reply or the receipt cannot be recovered
     */
    private function recoverLostReceiptInsert(
        DatabaseException $failure,
        DatabaseBinding $binding,
        JournalReceiptData $data,
        int $createdAt,
        bool $retainLocal,
        string $insert,
        array $params,
    ): int {
        if (MysqlClientErrorCode::isConnectionLost($failure->getCode()) || $failure instanceof DatabaseConnectionException) {
            try {
                $found = $this->findSentReceiptIds($binding, $data, $createdAt, $retainLocal);
                if (count($found) === 1) {
                    return $found[0];
                }
                if ($found === []) {
                    return $this->sendReceiptInsert($insert, $params, $binding->connectionIndex);
                }
                Logger::error('Cannot recover a lost journal receipt insert: two rows match what was sent');
            } catch (DatabaseException $recovery) {
                Logger::error("Cannot recover a lost journal receipt insert: {$recovery->getMessage()}");
            }
        }
        try {
            // Drop a dead link so the next receipt opens a clean one.
            Database::setJournalReceiptId(JournalReceiptScope::currentId());
        } catch (DatabaseException) {
            // Keep the INSERT failure; setJournalReceiptId has discarded the link.
        }

        throw $failure;
    }

    /**
     * Finds the receipt rows that match every value a lost insert sent. The insert is this
     * collection's own statement, and the search stands in for the read by id: it runs before a
     * receipt object exists, loads nothing into the collection and announces nothing. It is an
     * ordinary read on the binding connection, so it reconnects in place of the dead link.
     *
     * @param DatabaseBinding $binding Receipt binding the insert used
     * @param JournalReceiptData $data Attribution the insert sent
     * @param int $createdAt Creation stamp the insert sent
     * @param bool $retainLocal Whether the insert wrote one local handover
     * @return list<int> Ids of the matching rows, at most two
     * @throws DatabaseException When the search fails
     */
    private function findSentReceiptIds(
        DatabaseBinding $binding,
        JournalReceiptData $data,
        int $createdAt,
        bool $retainLocal,
    ): array {
        $entityClass = static::entityClass();
        $sql = 'SELECT `' . $entityClass::id . '` FROM ' . $binding->getSqlTableName($entityClass::_table)
            . ' WHERE `' . $entityClass::created_at . '` = ? AND `' . $entityClass::channel . '` = ?'
            . ' AND `' . $entityClass::action . '` = ? AND `' . $entityClass::actor_user_id . '` <=> ?'
            . ' AND `' . $entityClass::subject_user_id . '` <=> ? AND `' . $entityClass::session_id . '` <=> ?'
            . ' AND `' . $entityClass::agent . '` <=> ? AND `' . $entityClass::source . '` <=> ?';
        if ($retainLocal) {
            $sql .= ' AND `' . $entityClass::open_handovers . '` = 1';
        }
        $rows = Database::sql(
            $sql . ' LIMIT ' . self::SENT_RECEIPT_SEARCH_LIMIT,
            [
                $createdAt,
                $data->channel,
                $data->action,
                $data->actorUserId,
                $data->subjectUserId,
                $data->sessionId,
                $data->agent,
                $data->source,
            ],
            index: $binding->connectionIndex,
        )->rows();
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row[$entityClass::id];
        }

        return $ids;
    }

    /**
     * @param ChangeLogFeedFilter $filter Source filters
     * @param list<mixed> $params SQL boundary parameters in UNION source order
     * @param array<int, string> $openReceiptMonths Archive facts from the journal snapshot
     * @return string Receipt and optional unattributed-entry SQL sources
     * @throws DatabaseException When the binding or current name projection cannot be read
     */
    private function feedSources(ChangeLogFeedFilter $filter, array &$params, array $openReceiptMonths): string
    {
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
        $receipts = $binding->getSqlTableName($this->getTableName());
        $entries = $binding->getSqlTableName(EntityChangeLogEntry::_table);
        $tables = $binding->getSqlTableName(EntityChangeLogTable::_table);
        $receiptEntries = "SELECT 1 FROM {$entries} l";
        if ($filter->table !== null) {
            $receiptEntries .= " JOIN {$tables} t ON t.`id` = l.`table_id`";
        }
        $receiptEntries .= ' WHERE l.`receipt_id` = r.`id`';
        $params = [];
        if ($filter->table !== null) {
            $receiptEntries .= ' AND t.`name` = ?';
            $params[] = $filter->table;
        }
        $receiptWhere = ["EXISTS ({$receiptEntries})"];
        if ($filter->who !== null) {
            $receiptWhere[] = self::personCondition($filter->who, $params);
        }
        if ($filter->channel !== null) {
            $receiptWhere[] = 'r.`channel` = ?';
            $params[] = $filter->channel;
        }
        self::appendPeriod('r', $filter->since, $filter->until, $receiptWhere, $params);
        $receiptSource = "SELECT r.`created_at`, 'receipt' AS `kind`, r.`id` FROM {$receipts} r WHERE "
            . implode(' AND ', $receiptWhere);
        if ($filter->who !== null || $filter->channel !== null) {
            return $receiptSource;
        }
        $entrySource = "SELECT l.`created_at`, 'entry' AS `kind`, l.`id` FROM {$entries} l";
        $entryWhere = ['l.`receipt_id` IS NULL'];
        if ($openReceiptMonths !== []) {
            $placeholders = implode(', ', array_fill(0, count($openReceiptMonths), '?'));
            $entryWhere = ["(l.`receipt_id` IS NULL OR (l.`receipt_id` IN ({$placeholders})"
                . " AND NOT EXISTS (SELECT 1 FROM {$receipts} r2 WHERE r2.`id` = l.`receipt_id`)))"];
            array_push($params, ...array_keys($openReceiptMonths));
        }
        if ($filter->table !== null) {
            $entrySource .= " JOIN {$tables} t ON t.`id` = l.`table_id`";
            $entryWhere[] = 't.`name` = ?';
            $params[] = $filter->table;
        }
        self::appendPeriod('l', $filter->since, $filter->until, $entryWhere, $params);
        return $receiptSource . ' UNION ALL ' . $entrySource . ' WHERE ' . implode(' AND ', $entryWhere);
    }

    /**
     * The key condition sits over the same sources feedCount counts; each source reaches the row by its primary key.
     *
     * @param ChangeLogFeedFilter $filter Source filters
     * @param ChangeLogFeedItemKind $kind Kind of the selected row
     * @param int $id Row number of that kind
     * @param array<int, string> $openReceiptMonths Archive facts from the journal snapshot
     * @return ?array<string, mixed> Time, kind and number of the row, or null when the filtered sources do not hold it
     * @throws DatabaseException When journal or person SQL fails
     */
    private function feedKeyRow(ChangeLogFeedFilter $filter, ChangeLogFeedItemKind $kind, int $id, array $openReceiptMonths): ?array
    {
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
        $params = [];
        $sources = $this->feedSources($filter, $params, $openReceiptMonths);
        array_push($params, $kind->value, $id);
        return Database::sql(
            "SELECT feed.`created_at`, feed.`kind`, feed.`id` FROM ({$sources}) feed"
            . ' WHERE feed.`kind` = ? AND feed.`id` = ? LIMIT 1',
            $params,
            index: $binding->connectionIndex,
        )->row();
    }

    /**
     * @param list<array<string, mixed>> $rows Selected time, kind and number of each row, in output order
     * @param array<int, string> $openReceiptMonths Archive facts from the journal snapshot
     * @return ChangeLogReadCollection<ChangeLogFeedItem> Dense rows in the order of the selection
     * @throws HilosException When journal or person SQL fails
     */
    private function feedItems(array $rows, array $openReceiptMonths): ChangeLogReadCollection
    {
        $receiptIds = [];
        $entryIds = [];
        foreach ($rows as $row) {
            if ($row['kind'] === ChangeLogFeedItemKind::RECEIPT->value) {
                $receiptIds[] = (int)$row['id'];
            } else {
                $entryIds[] = (int)$row['id'];
            }
        }
        $receipts = $this->sectionReceiptsByIds($receiptIds);
        $entries = Hilos::$db->changeLogEntries->sectionEntriesByIds($entryIds, false, $openReceiptMonths);
        $items = [];
        foreach ($rows as $row) {
            $kind = ChangeLogFeedItemKind::from((string)$row['kind']);
            $id = (int)$row['id'];
            $items[] = new ChangeLogFeedItem(
                $kind,
                (int)$row['created_at'],
                $kind === ChangeLogFeedItemKind::RECEIPT ? $receipts->get($id) : null,
                $kind === ChangeLogFeedItemKind::ENTRY ? $entries->get($id) : null,
            );
        }
        return ChangeLogReadCollection::fromArray($items);
    }

    /**
     * @param ?ChangeLogFeedAnchor $anchor Complete feed key
     * @param TableAnchorDirection $direction Side of the key in newest-first order
     * @param list<mixed> $params Appended SQL boundary parameters
     * @return string SQL predicate including its leading AND, or empty at an edge
     */
    private static function feedAnchorClause(
        ?ChangeLogFeedAnchor $anchor,
        TableAnchorDirection $direction,
        array &$params,
    ): string {
        if ($anchor === null) {
            return '';
        }
        $moment = $anchor->createdAt;
        array_push($params, $moment, $moment, $anchor->kind->value, $anchor->kind->value, $anchor->id);
        $timeOp = $direction === TableAnchorDirection::After ? '<' : '>';
        $kindOp = $direction === TableAnchorDirection::After ? '>' : '<';
        $idOp = $direction === TableAnchorDirection::After ? '<' : '>';
        return " AND (feed.`created_at` {$timeOp} ? OR (feed.`created_at` = ?"
            . " AND (feed.`kind` {$kindOp} ? OR (feed.`kind` = ? AND feed.`id` {$idOp} ?))))";
    }

    /**
     * @param ChangeLogFeedFilter $filter Source filters
     * @param ?ChangeLogFeedAnchor $anchor Count strictly preceding rows when supplied
     * @param int $ceiling Exact-count ceiling
     * @param array<int, string> $openReceiptMonths Archive facts from the journal snapshot
     * @return int SQL count capped at the clamped ceiling plus one
     * @throws DatabaseException When journal or person SQL fails
     */
    private function boundedFeedCount(
        ChangeLogFeedFilter $filter,
        ?ChangeLogFeedAnchor $anchor,
        int $ceiling,
        array $openReceiptMonths,
    ): int {
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
        $params = [];
        $sources = $this->feedSources($filter, $params, $openReceiptMonths);
        $anchorClause = self::feedAnchorClause($anchor, TableAnchorDirection::Before, $params);
        $limit = max(0, min($ceiling, TableConstants::COUNT_CEILING)) + 1;
        return (int)Database::sql(
            "SELECT COUNT(*) AS total_count FROM (SELECT 1 FROM ({$sources}) feed"
            . " WHERE 1 = 1{$anchorClause} LIMIT {$limit}) capped",
            $params,
            index: $binding->connectionIndex,
        )->field('total_count');
    }

    /**
     * @param string $who Trimmed soft person number or current name substring
     * @param list<mixed> $params Appended SQL boundary parameters
     * @return string Predicate over receipt alias r, never a join across database bindings
     * @throws DatabaseException When current matching person ids cannot be read
     */
    private static function personCondition(string $who, array &$params): string
    {
        if (preg_match('/\A#?[0-9]+\z/D', $who) === 1) {
            $digits = ltrim($who, '#0');
            $id = $digits === '' ? 0 : filter_var($digits, FILTER_VALIDATE_INT);
            if ($id === false) {
                return '0 = 1';
            }
            array_push($params, $id, $id);
            return '(r.`actor_user_id` = ? OR r.`subject_user_id` = ?)';
        }
        $ids = Hilos::$db->users->idsMatchingName($who);
        if ($ids === []) {
            return '0 = 1';
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        array_push($params, ...$ids, ...$ids);
        return "(r.`actor_user_id` IN ({$placeholders}) OR r.`subject_user_id` IN ({$placeholders}))";
    }

    /**
     * @param list<int> $ids Person numbers from a finite receipt batch
     * @return ChangeLogReadCollection<ChangeLogPerson> Current names or deleted-person labels keyed by id
     * @throws DatabaseException When the fresh user name projection fails
     */
    private function peopleByIds(array $ids): ChangeLogReadCollection
    {
        $names = Hilos::$db->users->namesByIds($ids);
        $people = [];
        foreach ($ids as $id) {
            $people[$id] = new ChangeLogPerson($id, $names[$id] ?? 'Deleted user #' . $id, !isset($names[$id]));
        }
        return ChangeLogReadCollection::fromArray($people);
    }

    /**
     * @param list<int> $ids Single-record group entry numbers, read in bounded batches
     * @return ChangeLogReadCollection<ChangeLogTouchedRecord> Complete single-record summaries keyed by entry id
     * @throws DatabaseException When journal SQL fails
     */
    private function singleRecordsByIds(array $ids): ChangeLogReadCollection
    {
        if ($ids === []) {
            return ChangeLogReadCollection::fromArray([]);
        }
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
        $entries = $binding->getSqlTableName(EntityChangeLogEntry::_table);
        $changes = $binding->getSqlTableName(EntityChangeLogChange::_table);
        $singles = [];
        foreach (array_chunk(array_values(array_unique($ids)), ViewChangeLogEntries::MAX_WINDOW_ROWS) as $batch) {
            $placeholders = implode(', ', array_fill(0, count($batch), '?'));
            $rows = Database::sql(
                'SELECT l.`id`, l.`record_key`, l.`mutation_type`,'
                . " (SELECT COUNT(*) FROM {$changes} ch"
                . ' WHERE ch.`log_id` = l.`id` AND ch.`created_at` = l.`created_at`) AS changed_fields'
                . " FROM {$entries} l WHERE l.`id` IN ({$placeholders})",
                $batch,
                index: $binding->connectionIndex,
            )->rows();
            foreach ($rows as $row) {
                $singles[(int)$row['id']] = new ChangeLogTouchedRecord(
                    self::recordKey($row['record_key']),
                    (string)$row['mutation_type'],
                    (int)$row['changed_fields'],
                );
            }
        }
        return ChangeLogReadCollection::fromArray($singles);
    }

    /**
     * @param string $alias Journal SQL source alias
     * @param ?DateTimeImmutable $since Inclusive lower bound
     * @param ?DateTimeImmutable $until Exclusive upper bound
     * @param list<string> $where Appended SQL predicates
     * @param list<mixed> $params Appended SQL boundary parameters
     */
    private static function appendPeriod(
        string $alias,
        ?DateTimeImmutable $since,
        ?DateTimeImmutable $until,
        array &$where,
        array &$params,
    ): void {
        if ($since !== null) {
            $where[] = "{$alias}.`created_at` >= ?";
            $params[] = $since->getTimestamp() * TimeConstants::MS_PER_SECOND + (int)$since->format('v');
        }
        if ($until !== null) {
            $where[] = "{$alias}.`created_at` < ?";
            $params[] = $until->getTimestamp() * TimeConstants::MS_PER_SECOND + (int)$until->format('v');
        }
    }

    /**
     * @param mixed $value Stored JSON_ARRAY text or an anonymized key
     * @return ?list<int|string|null> Decoded key, or null for masked or malformed storage
     */
    private static function recordKey(mixed $value): ?array
    {
        $decoded = json_decode((string)$value, true, flags: JSON_BIGINT_AS_STRING);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return null;
        }
        foreach ($decoded as &$part) {
            if (is_float($part)) {
                $part = (string)$part;
            } elseif (is_bool($part)) {
                $part = (int)$part;
            } elseif (!is_int($part) && !is_string($part) && $part !== null) {
                return null;
            }
        }
        unset($part);
        return $decoded;
    }

    /**
     * @param list<int> $receiptIds Receipt ids in request order, repeats included
     * @return list<int> Distinct ids, each kept at its first occurrence
     */
    private static function firstOccurrenceIds(array $receiptIds): array
    {
        $orderedIds = [];
        foreach ($receiptIds as $receiptId) {
            if (isset($orderedIds[$receiptId])) {
                continue;
            }
            $orderedIds[$receiptId] = $receiptId;
        }

        return array_values($orderedIds);
    }

    /**
     * @param DateTimeImmutable $moment Instant whose epoch milliseconds are required
     * @return int Epoch milliseconds, including a fractional second on the instant
     */
    private static function epochMs(DateTimeImmutable $moment): int
    {
        return $moment->getTimestamp() * TimeConstants::MS_PER_SECOND + (int)$moment->format('v');
    }

    /**
     * @return int Milliseconds from the first instant of a month to noon on the 15th
     */
    private static function midMonthOffsetMs(): int
    {
        return (self::MID_MONTH_DAY_OFFSET * TimeConstants::SECONDS_PER_DAY
                + self::MID_MONTH_HOUR_OFFSET * TimeConstants::SECONDS_PER_HOUR)
            * TimeConstants::MS_PER_SECOND;
    }

    /**
     * @param int $count Placeholder count, one per bound id
     * @return string Comma-separated `?` placeholders
     */
    private static function inClause(int $count): string
    {
        return implode(', ', array_fill(0, $count, '?'));
    }

    /**
     * @param string $table Quoted receipt table
     * @param string $entityClass Receipt entity class
     * @param list<int> $receiptIds Distinct receipt ids
     * @param int $index Journal connection
     * @return list<array<string, mixed>> Stored id, created_at, and open_handovers
     */
    private function receiptRows(string $table, string $entityClass, array $receiptIds, int $index): array
    {
        $idColumn = $entityClass::id;
        $createdAtColumn = $entityClass::created_at;
        $openColumn = $entityClass::open_handovers;

        return Database::sql(
            'SELECT `' . $idColumn . '`, `' . $createdAtColumn . '`, `' . $openColumn . '`'
            . " FROM {$table} WHERE `" . $idColumn . '` IN (' . self::inClause(count($receiptIds)) . ')',
            $receiptIds,
            tryReconnect: false,
            index: $index,
        )->rows();
    }

    /**
     * @param string $entries Quoted journal-entry table
     * @param list<int> $receiptIds Distinct receipt ids
     * @param int $index Journal connection
     * @return array<int, int> Journal-row counts keyed by receipt id; a missing id has none
     */
    private function entryCounts(string $entries, array $receiptIds, int $index): array
    {
        $receiptColumn = EntityChangeLogEntry::receipt_id;
        $rows = Database::sql(
            'SELECT `' . $receiptColumn . '`, COUNT(*) AS `' . self::ENTRY_COUNT_COLUMN . '`'
            . " FROM {$entries} WHERE `" . $receiptColumn . '` IN (' . self::inClause(count($receiptIds)) . ')'
            . ' GROUP BY `' . $receiptColumn . '`',
            $receiptIds,
            tryReconnect: false,
            index: $index,
        )->rows();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int)$row[$receiptColumn]] = (int)$row[self::ENTRY_COUNT_COLUMN];
        }

        return $counts;
    }

    /**
     * Values, then changes, then entries, then the receipt. created_at is the partition
     * key, so each child moves while the join can still see the old time.
     *
     * @param string $values Quoted long-value table
     * @param string $changes Quoted field-change table
     * @param string $entries Quoted journal-entry table
     * @param string $receipts Quoted receipt table
     * @param string $receiptEntity Receipt entity class
     * @param int $receiptId Receipt row id
     * @param int $oldCreatedAt Receipt time before the shift, epoch milliseconds
     * @param int $shiftBaseMs Base added to a journal row's offset from the old receipt
     * @param int $receiptCreatedAtMs New receipt time, epoch milliseconds
     * @param bool $split Whether a row is clamped forward to the next month
     * @param int $index Journal connection
     */
    private function shiftReceipt(
        string $values,
        string $changes,
        string $entries,
        string $receipts,
        string $receiptEntity,
        int $receiptId,
        int $oldCreatedAt,
        int $shiftBaseMs,
        int $receiptCreatedAtMs,
        bool $split,
        int $index,
    ): void {
        $params = [$shiftBaseMs, $oldCreatedAt, $receiptId];
        $this->shiftColumn(
            $values,
            EntityChangeLogValue::created_at,
            self::valueWhere($changes, $entries),
            $params,
            $split,
            $index,
        );
        $this->shiftColumn(
            $changes,
            EntityChangeLogChange::created_at,
            self::changeWhere($entries),
            $params,
            $split,
            $index,
        );
        $this->shiftColumn(
            $entries,
            EntityChangeLogEntry::created_at,
            '`' . EntityChangeLogEntry::receipt_id . '` = ?',
            $params,
            $split,
            $index,
        );
        Database::sql(
            "UPDATE {$receipts} SET `" . $receiptEntity::created_at . '` = ?'
            . ' WHERE `' . $receiptEntity::id . '` = ? AND `' . $receiptEntity::created_at . '` = ?',
            [$receiptCreatedAtMs, $receiptId, $oldCreatedAt],
            tryReconnect: false,
            index: $index,
        );
    }

    /**
     * @param string $table Quoted table whose created_at moves
     * @param string $column Created-at column of that table
     * @param string $where Predicate with one receipt-id placeholder after the shift placeholders
     * @param list<int> $params Shift base, old receipt time, and receipt id
     * @param bool $split Whether a row is clamped forward to the next month
     * @param int $index Journal connection
     */
    private static function shiftColumn(
        string $table,
        string $column,
        string $where,
        array $params,
        bool $split,
        int $index,
    ): void {
        $quoted = '`' . $column . '`';
        $assignment = $split
            ? $quoted . ' = ? + GREATEST(0, ' . $quoted . ' - ?)'
            : $quoted . ' = ' . $quoted . ' + (? - ?)';
        Database::sql(
            "UPDATE {$table} SET {$assignment} WHERE {$where}",
            $params,
            tryReconnect: false,
            index: $index,
        );
    }

    /**
     * @param string $entries Quoted journal-entry table
     * @return string Predicate matching field rows of one receipt by the old entry time
     */
    private static function changeWhere(string $entries): string
    {
        return '(`' . EntityChangeLogChange::log_id . '`, `' . EntityChangeLogChange::created_at . '`)'
            . ' IN (SELECT `' . EntityChangeLogEntry::id . '`, `' . EntityChangeLogEntry::created_at . '`'
            . " FROM {$entries} WHERE `" . EntityChangeLogEntry::receipt_id . '` = ?)';
    }

    /**
     * Long values join their field row on the unique (change_id, created_at) key.
     *
     * @param string $changes Quoted field-change table
     * @param string $entries Quoted journal-entry table
     * @return string Predicate matching long values of one receipt by the old field time
     */
    private static function valueWhere(string $changes, string $entries): string
    {
        return '(`' . EntityChangeLogValue::change_id . '`, `' . EntityChangeLogValue::created_at . '`)'
            . ' IN (SELECT ch.`' . EntityChangeLogChange::id . '`, ch.`' . EntityChangeLogChange::created_at . '`'
            . " FROM {$changes} ch"
            . " INNER JOIN {$entries} l"
            . ' ON ch.`' . EntityChangeLogChange::log_id . '` = l.`' . EntityChangeLogEntry::id . '`'
            . ' AND ch.`' . EntityChangeLogChange::created_at . '` = l.`' . EntityChangeLogEntry::created_at . '`'
            . ' WHERE l.`' . EntityChangeLogEntry::receipt_id . '` = ?)';
    }
}
