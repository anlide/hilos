<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Generator;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Database;
use Hilos\Database\Object\Item\Object_;
use Hilos\Database\View\Item\DbItem;
use Hilos\HilosException;

/** Bounded inserts for the uncached visit tables in the publisher's group transaction. */
trait InsertsVisitRows
{
    private const int INSERT_ROWS = 500;

    /**
     * Preserve even the nullable fields of old records, events and anchors. The caller rebinds the parent.
     *
     * @param DbItem $source Published row from this collection
     * @return Object_ Unsaved draft without the old primary key
     * @throws HilosException When the draft or its scalar fields cannot be bound
     */
    private function copyVisitRow(DbItem $source): Object_
    {
        $class = $this->objectCollection::OBJECT_CLASS;
        $draft = $class::create();
        foreach ($source->toArray(withId: false) as $field => $value) {
            $draft->$field = $value;
        }
        return $draft;
    }

    /**
     * @param Generator<int, Object_> $drafts Fresh rows of this collection
     * @param ?string $keyColumn Session or visit number for binding children, absent on leaves
     * @return array<int, int> Generated ids indexed by the requested column
     * @throws HilosException When the grant, insert or announcement fails
     */
    private function insertVisitRows(Generator $drafts, ?string $keyColumn = null): array
    {
        $ids = [];
        while ($drafts->valid()) {
            $page = [];
            do {
                $page[] = $drafts->current();
                $drafts->next();
            } while (count($page) < self::INSERT_ROWS && $drafts->valid());

            foreach ($this->insertPage(...$page) as $stored) {
                $this->addObjectToCollection($stored);
                if ($keyColumn !== null) {
                    $ids[$stored->valueForColumn($keyColumn)] = (int)$stored->getIdString();
                }
            }
        }
        return $ids;
    }

    /**
     * Read back the actual generated ids, including on a server with a non-unit increment.
     *
     * @param Object_ ...$page One bounded batch in this collection
     * @return Generator<int, Object_> Inserted rows for the regular collection announcements
     * @throws HilosException When the grant, insert or announcement fails
     */
    private function insertPage(Object_ ...$page): Generator
    {
        $this->ensureCanWrite(TruthSourceOperation::Add);
        if (count($page) === 1) {
            $page[0]->sync();
            yield $page[0];
            return;
        }

        $object = $this->objectCollection::OBJECT_CLASS;
        $entity = $object::ENTITY_CLASS;
        $columns = array_diff($entity::_columns, [$entity::_primary]);
        $tuple = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $values = [];
        foreach ($page as $draft) {
            foreach ($columns as $column) {
                $value = $draft->valueForColumn($column);
                $values[] = is_bool($value) ? (int)$value : $value;
            }
        }
        $rows = Database::sql(
            'INSERT INTO ' . $entity::getSqlTableName() . ' (`' . implode('`, `', $columns) . '`) VALUES '
            . implode(', ', array_fill(0, count($page), $tuple)) . ' RETURNING *',
            $values,
            index: $entity::getDatabase()->connectionIndex,
        )->rows();
        if (count($rows) !== count($page)) {
            throw new ValidationException('The visit insert returned an incomplete batch.');
        }
        foreach ($rows as $row) {
            $stored = $object::fromEntity($entity::fromRow($row));
            $stored->announceStoredCreation();
            yield $stored;
        }
    }
}
