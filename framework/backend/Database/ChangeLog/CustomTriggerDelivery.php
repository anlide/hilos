<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Closure;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\WholeCollectionOwner;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Database\Exception\DatabaseParamsException;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Database\Exception\InvalidMountedCollectionException;
use Hilos\Database\Exception\NamedDatabaseException;
use Hilos\Database\Exception\View\CollectionNotFoundException;
use Hilos\Database\Schema\JournaledTables;
use Hilos\Database\View\Collection\ChangeLogEntries;
use Hilos\Hilos;
use Hilos\Utils\Logger;

/** Looks up the recorded effects of a committed write and asks their owners to reread. */
final class CustomTriggerDelivery
{
    /**
     * @param CustomTriggerFiredSignalData $fired Committed ORM write and original receipt
     * @param AbstractAgent $from Journal agent sending one notification per affected table
     * @param Closure(int, ?string): void $recordWriter Journal agent's best-effort attribution for a logged result
     * @param Closure(int): void $trackDelivery Records each send number against its receipt as it is queued
     * @throws InvalidMountedCollectionException When a mounted collection has no valid Entity
     * @throws NamedDatabaseException When a database binding or its physical identity is invalid
     * @throws WriteNotAllowedException When the primary trigger catalog is unconfirmed
     * @throws DatabaseException When the journal has no database binding
     * @throws DatabaseConnectionException When the journal connection is unavailable
     * @throws DatabaseParamsException When the journal query parameters are invalid
     * @throws DatabaseRuntimeException When the journal query fails
     * @throws CollectionNotFoundException When the journal collection is not mounted
     * @throws DbCollectionNotReadableException When the journal collection is unreadable in this worker
     * @throws InvalidArgumentException When the outgoing signal cannot be named
     */
    public static function forward(
        CustomTriggerFiredSignalData $fired,
        AbstractAgent $from,
        Closure $recordWriter,
        Closure $trackDelivery,
    ): void {
        $source = Hilos::$db->getMountedEntities()[$fired->collectionKey] ?? null;
        if ($source === null) {
            return;
        }

        $binding = $source::getDatabase();
        $catalog = CustomTriggerWriteColumnSource::forWrite($binding);
        if ($catalog === null) {
            return;
        }

        $targets = $catalog->touchedBy($binding, $source::_table, $fired->event);
        if ($targets === []) {
            return;
        }

        $touches = Hilos::$db->changeLogEntries->receiptTouches($fired->receiptId, array_keys($targets), $catalog);
        if ($touches[ChangeLogEntries::HAS_TARGET_ENTRIES]) {
            $recordWriter($fired->receiptId, $fired->writerAgentId);
        }

        $rowsByTable = $touches[ChangeLogEntries::ROWS_BY_TABLE];
        if ($rowsByTable === []) {
            return;
        }

        foreach (JournaledTables::mounted() as $collectionKey => $entity) {
            $table = $entity::_table;
            if (!isset($rowsByTable[$table]) || !$catalog->matchesDatabase($entity::getDatabase())) {
                continue;
            }

            if (WholeCollectionOwner::typeOf($collectionKey) === null) {
                $names = implode(', ', $targets[$table]);
                Logger::error("Custom trigger {$names} changed {$table}: no single whole owner, nothing delivered");
                continue;
            }

            $keys = [];
            foreach ($rowsByTable[$table] as $touch) {
                // The journal stores key values in the declared primary-key order.
                $keys[$touch[ChangeLogEntry::mutation_type]][] = $touch[ChangeLogEntry::record_key];
            }

            $trackDelivery($from->sendToAgent(HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS, new CustomTriggerRowsSignalData(
                $collectionKey,
                $targets[$table],
                $keys['create'] ?? [],
                $keys['update'] ?? [],
                $keys['delete'] ?? [],
            )));
        }
    }
}
