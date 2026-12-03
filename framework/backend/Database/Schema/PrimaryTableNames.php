<?php

declare(strict_types=1);

namespace Hilos\Database\Schema;

/** Resolves identifiers to the spelling of live primary base tables. */
final class PrimaryTableNames
{
    public const string FOLDING_FIELD = 'fold_table_names';
    public const string FOLDING_PROJECTION = '@@GLOBAL.lower_case_table_names <> 0 AS ' . self::FOLDING_FIELD;

    /**
     * @param list<string> $tables Exact live base table names
     * @param bool $foldCase Whether lookups ignore case
     * @return array<array-key, string> Exact names keyed for lookup in this mode
     */
    public static function index(array $tables, bool $foldCase): array
    {
        $names = array_combine($tables, $tables);
        return $foldCase ? array_change_key_case($names) : $names;
    }

    /**
     * @param string $name Table identifier to resolve
     * @param array<array-key, string> $index Live names indexed in the same mode
     * @param bool $foldCase Whether lookups ignore case
     * @return ?string Exact live table name, or null when absent
     */
    public static function resolve(string $name, array $index, bool $foldCase): ?string
    {
        return $index[$foldCase ? strtolower($name) : $name] ?? null;
    }
}
