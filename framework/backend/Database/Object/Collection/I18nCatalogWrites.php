<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Collection\EntityCollection;
use Hilos\Database\Entity\Collection\I18nCatalogWrites as EntityI18nCatalogWrites;
use Hilos\Database\Entity\Item\I18nCatalogWrite as EntityI18nCatalogWrite;
use Hilos\Database\Object\Item\I18nCatalogWrite as ObjectI18nCatalogWrite;
use Hilos\Database\Object\Objects;
use Hilos\Database\SqlSortDirection;
use Hilos\Database\Transaction\CatalogHistoryCommit;
use Throwable;

/**
 * Catalog history write evidence, loaded by primary id.
 *
 * @extends Objects<ObjectI18nCatalogWrite>
 * @method ObjectI18nCatalogWrite|null first()
 * @method ObjectI18nCatalogWrite|null last()
 * @method ObjectI18nCatalogWrite|null get(int|string|null $key)
 * @method ObjectI18nCatalogWrite|null offsetGet(mixed $offset)
 */
class I18nCatalogWrites extends Objects
{
    public const string OBJECT_CLASS = ObjectI18nCatalogWrite::class;
    public const string ENTITY_COLLECTION_CLASS = EntityI18nCatalogWrites::class;
    public const string COLLECTION_KEY = HilosDbContext::i18nCatalogWrites;

    /**
     * @internal Reads the current tail on the history writer's transaction.
     *
     * @return ?EntityI18nCatalogWrite Locked predecessor or null before the first write
     * @throws DatabaseException When the tail cannot be locked or its position is out of range
     */
    public function lockTail(): ?EntityI18nCatalogWrite
    {
        return $this->readTail(lock: true);
    }

    /**
     * @internal Nonlocking primary read when the agent establishes or checks its holder.
     * @return ?string Current holder or null before the first claim
     * @throws DatabaseException When the tail cannot be read or its position is out of range
     */
    public function currentHolder(): ?string
    {
        return $this->readTail(lock: false)?->holder_id;
    }

    /**
     * A single read sees both the assigned positions and any misplaced operation keys.
     *
     * @internal Reads committed evidence without using the lazy key cache.
     * @param CatalogHistoryCommit $commit Ordered operations of one physical commit
     * @return EntityCollection<EntityI18nCatalogWrite> Visible witnesses in position order
     * @throws DatabaseException When the evidence does not belong to a fresh primary read
     * @throws Throwable When the read fails
     */
    public function readWitnesses(CatalogHistoryCommit $commit): EntityCollection
    {
        $entity = static::entityClass();
        $binding = $entity::getDatabase();
        $index = $binding->connectionIndex;
        if ($binding->name !== DatabaseNames::PRIMARY) {
            throw new DatabaseException('A catalog commit requires a fresh primary read.');
        }
        Database::assertCanReadCatalogWitnesses($index);

        $writes = $commit->writes;
        $keys = array_column($writes, 'operationId');
        $slots = implode(', ', array_fill(0, count($keys), '?'));

        return Database::withoutReconnectRetries(static fn () => $entity::get( // fresh-sql: a cached key cannot settle a lost COMMIT.
            "`id` BETWEEN ? AND ? OR `operation_id` IN ({$slots})",
            [$writes[0]->id, $writes[array_key_last($writes)]->id, ...$keys],
            [$entity::id => SqlSortDirection::ASC],
        ), $index);
    }

    /**
     * @param bool $lock Whether to lock the tail within the writer's transaction
     * @return ?EntityI18nCatalogWrite Tail on the current primary connection
     * @throws DatabaseException When the binding or tail read fails
     */
    private function readTail(bool $lock): ?EntityI18nCatalogWrite
    {
        $entity = static::entityClass();
        $binding = $entity::getDatabase();
        $index = $binding->connectionIndex;
        if ($binding->name !== DatabaseNames::PRIMARY) {
            throw new DatabaseException('Catalog history requires the primary connection.');
        }
        if (!$lock) {
            Database::assertCanReadCatalogHolder($index);
        }
        $query = 'SELECT * FROM ' . $entity::getSqlTableName() . ' ORDER BY `id` DESC LIMIT 1';
        $sql = $lock ? $query . ' FOR UPDATE NOWAIT' : $query;
        try {
            $row = Database::withoutReconnectRetries(static fn () => Database::sql($sql, index: $index)->firstRow(), $index);
        } catch (DatabaseException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new DatabaseException('The catalog write tail could not be read.', previous: $failure);
        }
        if ($row === null) {
            return null;
        }
        $tail = $entity::fromRow($row);
        if ($tail->id < 1 || (string)$tail->id !== (string)$row[$entity::id]) {
            throw new DatabaseException('Invalid catalog history position.');
        }

        return $tail;
    }
}
