<?php

declare(strict_types=1);

namespace Hilos\Database\Schema;

/** Schema and personal-data declarations for the archive's return chunks. */
final class ChangeLogArchiveTablesWithoutEntity implements TablesWithoutEntityProvider
{
    public const string RETURN_CHUNK_TABLE = 'hilos_change_log_batch_return_chunk';

    /** @return list<string> Unmapped archive tables in the journal schema */
    public static function tables(): array
    {
        return [self::RETURN_CHUNK_TABLE];
    }

    /** @return array<string, list<string>> Physical moment columns by table */
    public static function moments(): array
    {
        return [self::RETURN_CHUNK_TABLE => []];
    }

    /** @return array<string, array<string, string>> Project storage exceptions */
    public static function momentStorage(): array
    {
        return [];
    }

    /** @return array<string, array{}> Personal-data strategies by archive table */
    public static function pii(): array
    {
        return [self::RETURN_CHUNK_TABLE => []];
    }

    /** @return array<string, list<string>> Non-personal columns by archive table */
    public static function piiNotPersonal(): array
    {
        // The JSON stores physical journal keys, including row numbers that do not identify people.
        return [self::RETURN_CHUNK_TABLE => ['month', 'file_version', 'chunk_number', 'keys_json', 'rows_sha256']];
    }
}
