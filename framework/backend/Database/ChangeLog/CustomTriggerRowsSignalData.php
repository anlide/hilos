<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\ReceiptFreeSignalData;

/** The keys a receipt's custom triggers touched in one collection. */
final class CustomTriggerRowsSignalData extends BaseDTO implements ReceiptFreeSignalData
{
    private const string collectionKey = 'collectionKey';
    private const string triggers = 'triggers';
    private const string created = 'created';
    private const string updated = 'updated';
    private const string deleted = 'deleted';

    /**
     * @param string $collectionKey Key of the affected object collection
     * @param list<string> $triggers Names of the trigger files that touched the table
     * @param list<list<int|string>> $created Primary key values of rows recorded as created
     * @param list<list<int|string>> $updated Primary key values of rows recorded as updated
     * @param list<list<int|string>> $deleted Primary key values of rows recorded as deleted
     */
    public function __construct(
        public readonly string $collectionKey,
        public readonly array $triggers,
        public readonly array $created,
        public readonly array $updated,
        public readonly array $deleted,
    ) {
    }

    /** @return array<string, mixed> Collection, trigger names and keys grouped by recorded mutation */
    public function toArray(): array
    {
        return [
            self::collectionKey => $this->collectionKey,
            self::triggers => $this->triggers,
            self::created => $this->created,
            self::updated => $this->updated,
            self::deleted => $this->deleted,
        ];
    }

    /**
     * @param array<string, mixed> $data Serialized delivery
     * @return static Restored collection, trigger names and keys
     * @throws InvalidFormatException When the collection or a list is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireString($data, self::collectionKey),
            self::optionalStringList($data, self::triggers) ?? throw new InvalidFormatException('Payload needs a list of trigger names'),
            self::requireList($data, self::created),
            self::requireList($data, self::updated),
            self::requireList($data, self::deleted),
        );
    }

    /**
     * @param array<string, mixed> $data Serialized delivery
     * @param string $key Required list field
     * @return list<list<int|string>> Primary key values in their recorded order
     * @throws InvalidFormatException When the list is missing or malformed
     */
    private static function requireList(array $data, string $key): array
    {
        $rows = self::requireArray($data, $key);
        if (!array_is_list($rows)) {
            throw new InvalidFormatException("Payload needs a list of row keys under key {$key}");
        }
        foreach ($rows as $values) {
            if (!is_array($values) || !array_is_list($values)) {
                throw new InvalidFormatException("Payload needs each row key under {$key} to be a list");
            }
            foreach ($values as $value) {
                if (!is_int($value) && !is_string($value)) {
                    throw new InvalidFormatException("Payload needs each row key value under {$key} to be an integer or string");
                }
            }
        }

        return $rows;
    }
}
