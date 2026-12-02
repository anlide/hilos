<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

use Hilos\Database\ChangeLog\ChangeLogPartitions;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Files\ContentHash;
use JsonException;

/**
 * Persisted description of one return portion. No journal values are retained.
 *
 * @phpstan-type Key array{string, string, string}
 * @phpstan-type SqlRow array<string, int|string|null>
 * @phpstan-type FileRow array{table: string, row: SqlRow}
 */
final readonly class ChangeLogBatchReturnChunk
{
    private const string UNSIGNED_BIGINT_MAX = '18446744073709551615';

    /**
     * @param int $number One-based portion number
     * @param list<Key> $keys Table name, decimal id and decimal moment in file order
     * @param string $rowsSha256 Digest of canonical row content in file order
     */
    private function __construct(public int $number, public array $keys, public string $rowsSha256)
    {
    }

    /**
     * @param int $number One-based portion number
     * @param list<FileRow> $rows One decoded portion in file order
     * @return self Exact keys and a binary-safe digest of the content
     * @throws ChangeLogBatchReturnFileException When a row has an invalid physical key
     */
    public static function fromRows(int $number, array $rows): self
    {
        $keys = [];
        $hash = hash_init(ContentHash::ALGORITHM);
        foreach ($rows as $item) {
            $table = $item[ChangeLogBatchFile::TABLE_KEY];
            $row = $item[ChangeLogBatchFile::ROW_KEY];
            $id = $row[ChangeLogEntry::id] ?? null;
            $createdAt = $row[ChangeLogEntry::created_at] ?? null;
            if ($id === null || $createdAt === null || !self::validPhysicalKey((string)$id, (string)$createdAt)) {
                throw new ChangeLogBatchReturnFileException(
                    ChangeLogBatchReturnRefusal::FileDamaged,
                    "Invalid physical key for {$table} in change log return portion {$number}",
                );
            }
            $keys[] = [$table, (string)$id, (string)$createdAt];
            // Sort columns and frame typed scalar values, including the raw binary hash.
            ksort($row, SORT_STRING);
            hash_update($hash, serialize([$table, $row]));
        }
        return new self($number, $keys, hash_final($hash));
    }

    /**
     * @param int $number One-based portion number
     * @param string $keysJson Ordered key list from the journal
     * @param string $rowsSha256 Stored digest of the rows
     * @return self Checked description of the stored portion
     * @throws DatabaseException When the persisted portion is malformed
     */
    public static function fromStorage(int $number, string $keysJson, string $rowsSha256): self
    {
        try {
            $keys = json_decode($keysJson, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new DatabaseException("Invalid change log return keys in portion {$number}", previous: $error);
        }
        if ($number < 1 || !is_array($keys) || $keys === [] || !ContentHash::isValid($rowsSha256)) {
            throw new DatabaseException("Invalid change log return portion {$number}");
        }
        foreach ($keys as $key) {
            if (!is_array($key) || count($key) !== 3 || !in_array($key[0], ChangeLogPartitions::TABLES, true)
                || !is_string($key[1]) || !is_string($key[2]) || !self::validPhysicalKey($key[1], $key[2])) {
                throw new DatabaseException("Invalid physical key in stored change log return portion {$number}");
            }
        }
        return new self($number, $keys, $rowsSha256);
    }

    /** @return array<string, list<array{string, string}>> Exact physical keys grouped for deletion */
    public function keysByTable(): array
    {
        $tables = [];
        foreach ($this->keys as [$table, $id, $createdAt]) {
            $tables[$table][] = [$id, $createdAt];
        }
        return $tables;
    }

    /**
     * @param string $id Decimal unsigned physical row id
     * @param string $createdAt Decimal signed physical row moment
     * @return bool Whether both values can be used as exact SQL keys
     */
    private static function validPhysicalKey(string $id, string $createdAt): bool
    {
        return ctype_digit($id) && $id[0] !== '0'
            && (strlen($id) < strlen(self::UNSIGNED_BIGINT_MAX)
                || (strlen($id) === strlen(self::UNSIGNED_BIGINT_MAX) && strcmp($id, self::UNSIGNED_BIGINT_MAX) <= 0))
            && (string)(int)$createdAt === $createdAt;
    }
}
