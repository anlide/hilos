<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Database;
use Hilos\Database\DatabaseBinding;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Database\Exception\NamedDatabaseException;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\PhpType;
use Hilos\Hilos;
use Hilos\Utils\Logger;
use Throwable;
use TypeError;

/** Reconciles custom trigger touches with the final stored rows at their whole-collection owner. */
final class CustomTriggerRowsReread
{
    private const string ID_SEPARATOR = ':';

    /**
     * @param AbstractAgent $owner Agent receiving the journal's delivery
     * @param CustomTriggerRowsSignalData $rows Trigger names and touched keys for one collection
     * @throws DbCollectionNotReadableException When the owner cannot read its mount
     * @throws LogicException When the Object collection's Entity is not configured
     * @throws DatabaseException When resolving the binding or reading a stored row fails
     * @throws InvalidArgumentException When the Entity query or outgoing sync signal is invalid
     * @throws ObjectGetIdStringNotImplementedException When the stored row has no primary key
     * @throws SourceChangeSubscriberException When a local mirror or reaction fails
     */
    public static function apply(AbstractAgent $owner, CustomTriggerRowsSignalData $rows): void
    {
        $key = $rows->collectionKey;
        $operations = OwnershipDeclaration::dbCollectionsOf($owner::class)[$key] ?? null;
        if ($operations === null || !$operations->allows(TruthSourceOperation::Update)) {
            Logger::warning('Custom trigger rows reached an agent without a whole-collection update claim.', [
                'collectionKey' => $key,
                'agentId' => $owner->getId(),
            ]);
            return;
        }

        $collection = Hilos::$db->getObjectCollection($key);
        if ($collection === null) {
            Logger::warning('Custom trigger rows reached an owner without a mounted collection.', ['collectionKey' => $key]);
            return;
        }

        $objectClass = $collection::OBJECT_CLASS;
        $entityClass = $objectClass::ENTITY_CLASS;
        $binding = $entityClass::getDatabase();
        $primary = (array)$entityClass::_primary;
        try {
            $catalog = CustomTriggerWriteColumnSource::forWrite($binding);
        } catch (WriteNotAllowedException) {
            $catalog = null;
        }
        $physicalKey = $catalog?->deliveryKey($binding, $entityClass::_table, $primary) ?? 'physical primary key is unconfirmed';
        $addressing = $collection->customTriggerRowAddressing();
        $keyRefusal = is_string($physicalKey)
            ? $physicalKey
            : $physicalKey->typesRefusal($entityClass::_types, $addressing?->confirmsBooleanDomain === true);

        $created = self::indexKeys($rows->created);
        $updated = self::indexKeys($rows->updated);
        $deleted = self::indexKeys($rows->deleted);
        $columns = null;
        foreach ($created + $updated + $deleted as $recordKey => $values) {
            [$idString, $reason] = $keyRefusal !== null
                ? [null, $keyRefusal]
                : self::rowAddress($physicalKey, $entityClass::_types, $values, $addressing);
            if ($idString === null) {
                Logger::warning('Custom trigger row skipped.', ['collectionKey' => $key, 'reason' => $reason]);
                continue;
            }

            try {
                // A failed read must reach the caller before a new session can replay it.
                $stored = $physicalKey->charWidths === [] ? self::readStored($entityClass, $values)
                    : Database::withoutReconnectRetries(static fn(): ?Entity => self::readStored($entityClass, $values),
                        $binding->connectionIndex);
            } catch (Throwable $failure) {
                Logger::warning('Custom trigger row reread failed.', ['collectionKey' => $key]);
                if ($failure instanceof DatabaseException || $failure instanceof InvalidArgumentException) {
                    throw $failure;
                }
                throw new DatabaseException('Custom trigger row reread failed.', previous: $failure);
            }
            $held = isset($collection[$idString]) ? $collection[$idString] : null;
            if ($stored === null) {
                if (isset($deleted[$recordKey])) {
                    $objectClass::announceStoredDeletion($idString, $held?->toArray() ?? []);
                    unset($collection[$idString]);
                }
                continue;
            }

            if (isset($created[$recordKey])) {
                $object = $held ?? $objectClass::fromEntity($stored);
                $recreated = isset($deleted[$recordKey]);
                $previous = $recreated ? ($held?->toArray() ?? []) : [];
                $held?->acceptStoredRow($stored, announce: !$recreated);
                if ($held === null) {
                    $collection[$idString] = $object;
                }
                $object->announceStoredCreation();
                if ($recreated) {
                    // A reader may still hold the old incarnation. An ordinary create leaves it in place.
                    $objectClass::announceStoredUpdate($idString, $stored->toArray(), $previous);
                }
            } elseif (isset($updated[$recordKey])) {
                if ($held !== null) {
                    $held->acceptStoredRow($stored);
                    continue;
                }
                $columns ??= self::triggerColumns($catalog, $binding, $entityClass::_table, $rows->triggers);
                $objectClass::announceStoredUpdate($idString, array_intersect_key($stored->toArray(), $columns));
            }
        }
    }

    /**
     * Indexes keys for deduplication while preserving component boundaries and types.
     *
     * @param list<list<int|string>> $keys Primary keys in journal order
     * @return array<string, list<int|string>> Keys indexed by their serialized components
     */
    private static function indexKeys(array $keys): array
    {
        $indexed = [];
        foreach ($keys as $values) {
            $indexed[serialize($values)] = $values;
        }

        return $indexed;
    }

    /**
     * @param CustomTriggerDeliveryKey $physicalKey Exact physical key confirmed by the installed catalog
     * @param array<string, ?string> $entityTypes Entity column types already admitted for this frame
     * @param list<int|string> $values Primary key values from the journal
     * @param ?CustomTriggerRowAddress $addressing Address calculation approved by the mounted loader
     * @return array{string, null}|array{null, string} Mount address or refusal reason
     */
    private static function rowAddress(
        CustomTriggerDeliveryKey $physicalKey,
        array $entityTypes,
        array $values,
        ?CustomTriggerRowAddress $addressing,
    ): array {
        $refusal = $physicalKey->valuesRefusal($entityTypes, $values);
        if ($refusal !== null) {
            return [null, $refusal];
        }

        $nonIntegerParts = 0;
        foreach (array_keys($physicalKey->columns) as $column) {
            if (($entityTypes[$column] ?? null) !== PhpType::INTEGER->value) {
                $nonIntegerParts++;
            }
        }
        $parts = [];
        foreach (array_keys($physicalKey->columns) as $position => $column) {
            $part = self::addressPart($entityTypes[$column] ?? null, $values[$position]);
            if ($nonIntegerParts > 1 && str_contains($part, self::ID_SEPARATOR)) {
                return [null, 'composite key contains a separator and has multiple non-integer columns'];
            }
            $parts[] = $part;
        }

        $standardAddress = implode(self::ID_SEPARATOR, $parts);
        if ($standardAddress === '') {
            return [null, 'row address is empty'];
        }
        if (json_encode($values) === false) {
            return [null, 'row key cannot travel unchanged in DB sync'];
        }

        try {
            $address = $addressing === null ? null : ($addressing->calculate)($values, $standardAddress);
        } catch (TypeError) {
            return [null, 'mounted loader encountered a type error while calculating the row address'];
        }
        if ($address === null) {
            return [null, 'mounted loader has no confirmed address for this primary key'];
        }
        if (!is_string($address)) {
            return [null, 'mounted loader returned a non-string address'];
        }
        if ($address === '' || !mb_check_encoding($address, 'UTF-8')) {
            return [null, 'row address cannot travel unchanged in DB sync'];
        }

        return [$address, null];
    }

    /**
     * Standard address part of an admitted component.
     *
     * @param ?string $mapped Entity type of the admitted column
     * @param int|string $value Admitted key component
     * @return string Address part of the component
     */
    private static function addressPart(?string $mapped, int|string $value): string
    {
        // A confirmed boolean stores 0 or 1, and false is the empty address part.
        if ($mapped === PhpType::BOOLEAN->value && $value !== 1) {
            return '';
        }

        return (string)$value;
    }

    /**
     * @param class-string<Entity> $entityClass Entity mounted under the affected collection key
     * @param list<int|string> $values Primary key values in the Entity's declared column order
     * @return ?Entity Stored row with the exact key, or null if that address is absent
     * @throws DatabaseException When the storage read fails
     * @throws InvalidArgumentException When the Entity query has an invalid order
     */
    private static function readStored(string $entityClass, array $values): ?Entity
    {
        $primary = $entityClass::_primary;
        $stored = is_string($primary)
            ? $entityClass::getById($values[0])
            : $entityClass::get(array_combine($primary, $values))->first();
        if ($stored === null) {
            return null;
        }

        // SQL collations may find a replacement row whose text key has a different Object address.
        $columns = $stored->snapshotInitializedColumns();
        foreach ((array)$primary as $position => $column) {
            $actual = $columns[$column] ?? null;
            if (($entityClass::_types[$column] ?? null) === PhpType::BOOLEAN->value && is_bool($actual)) {
                $actual = (int)$actual;
            }
            if ($actual !== $values[$position]) {
                return null;
            }
        }

        return $stored;
    }

    /**
     * @param CustomTriggerWriteColumns $catalog Verified snapshot used to admit the batch
     * @param DatabaseBinding $binding Binding of the affected collection
     * @param string $table Physical table name
     * @param list<string> $triggers Names of the trigger files that touched this table
     * @return array<string, true> Union of their declared written columns
     * @throws NamedDatabaseException When the binding has no physical identity
     */
    private static function triggerColumns(CustomTriggerWriteColumns $catalog, DatabaseBinding $binding, string $table, array $triggers): array
    {
        $columns = [];
        foreach ($triggers as $trigger) {
            foreach ($catalog->writesByTrigger($binding, $trigger, $table) as $column) {
                $columns[$column] = true;
            }
        }

        return $columns;
    }
}
