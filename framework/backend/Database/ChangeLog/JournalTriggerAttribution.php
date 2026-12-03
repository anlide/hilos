<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\Backup\Anonymization\LiveTableSchema;

/** SQL shared by admitted custom UPDATE writers and the generated AFTER UPDATE reader. @internal */
final class JournalTriggerAttribution
{
    private const string UPDATE_CONTEXT = '@hilos_cl_custom_update';

    /**
     * @param string $update Admitted UPDATE without its terminator
     * @param string $name Exact custom trigger name
     * @param string $table Exact physical target table
     * @param list<string> $columns Assignments of this UPDATE
     * @param string $saved Local name absent from the source
     * @param bool $oracle Whether the installation session uses Oracle block syntax
     * @return string Compound statement replacing the UPDATE
     */
    public static function scopeUpdate(
        string $update,
        string $name,
        string $table,
        array $columns,
        string $saved,
        bool $oracle,
    ): string {
        $context = self::UPDATE_CONTEXT;
        $restore = "SET {$context} = {$saved};";
        $fields = implode(',', $columns);
        $statements = "        SET {$context} = JSON_OBJECT('schema', DATABASE(), 'table', '{$table}',"
            . " 'name', '{$name}', 'columns', '{$fields}');\n"
            . "        {$update};\n"
            . "        {$restore}\n";

        if ($oracle) {
            return "DECLARE\n"
                . "        {$saved} LONGTEXT := {$context};\n"
                . "    BEGIN\n{$statements}"
                . "    EXCEPTION\n        WHEN OTHERS THEN\n            {$restore}\n            RAISE;\n    END";
        }
        return "BEGIN\n"
            . "        DECLARE {$saved} LONGTEXT DEFAULT {$context};\n"
            . "        DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN\n            {$restore}\n            RESIGNAL;\n        END;\n"
            . $statements . '    END';
    }

    /**
     * The only admitted BEFORE UPDATE runs on every row. It replaces that
     * table's previous marker, including when it leaves every field unchanged.
     *
     * @param string $body Compound source after scoping its DML, including its terminator
     * @param string $name Exact custom trigger name
     * @param string $table Exact physical subject table
     * @param string $primarySchema Primary schema from the pinned installation session
     * @param list<string> $columns Admitted assignments to NEW
     * @param LiveTableSchema|null $schema The live subject of the admitted trigger
     * @param string $prefix Local name prefix absent from the source
     * @param bool $oracle Whether the installation session uses Oracle block syntax
     * @return string Body capturing only effective NEW substitutions
     */
    public static function captureSubstitutions(
        string $body,
        string $name,
        string $table,
        string $primarySchema,
        array $columns,
        ?LiveTableSchema $schema,
        string $prefix,
        bool $oracle,
    ): string {
        $marker = self::beforeMarker($table);
        if ($columns === []) {
            return "BEGIN\n{$body}\n    SET {$marker} = NULL;\nEND;";
        }
        $fields = $prefix . 'fields';
        $declarations = [$oracle ? "        {$fields} LONGTEXT;" : "    DECLARE {$fields} LONGTEXT;"];
        $changed = [];
        // MariaDB resolves an unqualified type anchor in the caller's default schema.
        $qualifiedTable = '`' . str_replace('`', '``', $primarySchema) . "`.`{$table}`";
        foreach ($columns as $index => $column) {
            $saved = $prefix . $index;
            $new = "NEW.`{$column}`";
            $anchor = "{$qualifiedTable}.`{$column}`";
            $declarations[] = $oracle ? "        {$saved} {$anchor}%TYPE := {$new};"
                : "    DECLARE {$saved} TYPE OF {$anchor} DEFAULT {$new};";
            $changed[] = 'IF(' . self::changed($saved, $new, $schema?->typeOf($column)) . ", '{$column}', NULL)";
        }

        $block = implode("\n", $declarations) . "\n";
        if ($oracle) {
            $block = "    DECLARE\n{$block}    BEGIN\n";
        }
        $block .= $body . "\n    SET {$fields} = CONCAT_WS(',', " . implode(', ', $changed) . ");\n";
        $block .= "    SET {$marker} = IF(CHAR_LENGTH({$fields}) > 0,"
            . " JSON_OBJECT('schema', DATABASE(), 'name', '{$name}', 'columns', {$fields}), NULL);\n";
        if ($oracle) {
            $block .= "    END;\n";
        }
        return "BEGIN\n{$block}END;";
    }

    /** @return list<string> Local declarations for the generated AFTER UPDATE */
    public static function declarations(): array
    {
        return [
            '    DECLARE v_custom_before LONGTEXT;',
            '    DECLARE v_custom_update LONGTEXT;',
        ];
    }

    /**
     * @param string $table Exact physical journaled table
     * @return list<string> SQL that consumes the row marker even if no field fact follows
     */
    public static function consumeBefore(string $table): array
    {
        $marker = self::beforeMarker($table);
        return ["    SET v_custom_before = {$marker}, {$marker} = NULL;"];
    }

    /**
     * A failed source row can leave the marker set. The next active BEFORE
     * replaces it, and an AFTER that survived removal of the BEFORE discards it.
     *
     * @param string $table Exact physical journaled table
     * @return list<string> SQL for the existing changed-fields branch
     */
    public static function readContexts(string $table): array
    {
        $context = self::UPDATE_CONTEXT;
        return [
            "    IF BINARY JSON_VALUE({$context}, '$.schema') = BINARY DATABASE()"
                . " AND BINARY JSON_VALUE({$context}, '$.table') = BINARY '{$table}' THEN",
            "        SET v_custom_update = {$context};",
            '    END IF;',
            '    IF v_custom_before IS NOT NULL AND ('
                . "BINARY JSON_VALUE(v_custom_before, '$.schema') <> BINARY DATABASE()",
            '        OR NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.TRIGGERS',
            "            WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = '{$table}'",
            '              AND (@@lower_case_table_names <> 0 OR (BINARY TRIGGER_SCHEMA = BINARY DATABASE()',
            "                AND BINARY EVENT_OBJECT_TABLE = BINARY '{$table}'))",
            "              AND ACTION_TIMING = 'BEFORE' AND EVENT_MANIPULATION = 'UPDATE'",
            "              AND BINARY TRIGGER_NAME = BINARY JSON_VALUE(v_custom_before, '$.name'))) THEN",
            '        SET v_custom_before = NULL;',
            '    END IF;',
        ];
    }

    /**
     * @param string $column Exact changed field
     * @return string SQL expression for that field's author, with a substitution taking precedence
     */
    public static function nameFor(string $column): string
    {
        return "COALESCE(IF(FIND_IN_SET(BINARY '{$column}', BINARY JSON_VALUE(v_custom_before, '$.columns')),"
            . " JSON_VALUE(v_custom_before, '$.name'), NULL),"
            . " IF(FIND_IN_SET(BINARY '{$column}', BINARY JSON_VALUE(v_custom_update, '$.columns')),"
            . " JSON_VALUE(v_custom_update, '$.name'), NULL))";
    }

    /**
     * @param string $old SQL expression for the value before a change
     * @param string $new SQL expression for the resulting value
     * @param string|null $type MariaDB DATA_TYPE
     * @return string NULL-safe change predicate with textual comparisons by byte
     */
    public static function changed(string $old, string $new, ?string $type): string
    {
        $textual = in_array($type, ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json', 'enum', 'set'], true);
        return $textual ? "NOT (BINARY {$old} <=> BINARY {$new})" : "NOT ({$old} <=> {$new})";
    }

    /**
     * @param string $table Exact live table name, preserving case on case-sensitive servers
     * @return string Session variable shared by the table's BEFORE and AFTER UPDATE
     */
    private static function beforeMarker(string $table): string
    {
        return '@hilos_cl_before_update_' . bin2hex($table);
    }
}
