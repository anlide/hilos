<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use Hilos\Database\ChangeLog\CustomTriggerBody;
use Hilos\Database\ChangeLog\CustomTriggerTokenKind;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use RuntimeException;

/** Captures and restores executable trigger definitions and their MariaDB execution order. */
final class TriggerCatalog
{
    /**
     * @param int $index Physical connection whose selected database is read
     * @return list<array<string, mixed>> Definitions ordered by table, event, phase and execution order
     */
    public static function read(int $index = DatabaseConnectionDefaults::PRIMARY_INDEX): array
    {
        $session = self::session($index);
        $rows = [];
        FixtureCleanup::run(
            static function () use ($index, &$rows): void {
                // Binary results retain the bytes of the statement in its original client character set.
                self::execute('SET SESSION character_set_client = utf8mb4, collation_connection = utf8mb4_bin,'
                    . ' character_set_results = binary', $index);
                $rows = Database::sql(
                    'SELECT TRIGGER_SCHEMA, TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING, ACTION_ORDER, DEFINER'
                    . ' FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()'
                    . ' ORDER BY BINARY EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING, ACTION_ORDER',
                    tryReconnect: false,
                    index: $index,
                )->rows();
                foreach ($rows as &$row) {
                    $definition = Database::sql(
                        'SHOW CREATE TRIGGER ' . self::qualifiedName($row),
                        tryReconnect: false,
                        index: $index,
                    )->row();
                    unset($definition['Created'], $definition['Trigger']);
                    $definition['sql_mode'] = self::normalizedMode($definition['sql_mode']);
                    $row += $definition;
                }
                unset($row);
            },
            static fn () => self::restoreSession($session, $index),
        );

        return $rows;
    }

    /**
     * Replays full definitions. Scoped replay places changed triggers around the untouched siblings.
     *
     * @param list<array<string, mixed>> $original Snapshot from read(), or an empty catalog
     * @param ?list<string> $names Names changed by the fixture, or null for a full restore
     * @param int $index Physical connection on which to restore the catalog
     */
    public static function replace(array $original, ?array $names = null, int $index = DatabaseConnectionDefaults::PRIMARY_INDEX): void
    {
        $live = self::read($index);
        if ($live === $original) {
            return;
        }
        $schema = Database::sql('SELECT DATABASE() AS name', tryReconnect: false, index: $index)->field('name');
        $selected = static fn (array $row): bool => $names === null || in_array($row['TRIGGER_NAME'], $names, true);
        $session = self::session($index);
        FixtureCleanup::run(
            static function () use ($original, $live, $schema, $selected, $index): void {
                foreach ($original as $row) {
                    if ($row['TRIGGER_SCHEMA'] !== $schema) {
                        throw new RuntimeException('Fixture trigger snapshot belongs to another database');
                    }
                }
                self::execute('SET SESSION character_set_client = utf8mb4, collation_connection = utf8mb4_bin', $index);
                $steps = [];
                foreach (array_filter($live, $selected) as $row) {
                    $steps[] = static fn () => self::execute('DROP TRIGGER ' . self::qualifiedName($row), $index);
                }

                $nextSibling = [];
                $anchors = [];
                foreach (array_reverse($original) as $row) {
                    $group = [$row['EVENT_OBJECT_TABLE'], $row['EVENT_MANIPULATION'], $row['ACTION_TIMING']];
                    $name = $row['TRIGGER_NAME'];
                    if ($selected($row)) {
                        $anchors[$name] = $nextSibling[serialize($group)] ?? null;
                    } else {
                        $nextSibling[serialize($group)] = $name;
                    }
                }
                foreach (array_filter($original, $selected) as $row) {
                    $steps[] = static fn () => self::create($row, $anchors[$row['TRIGGER_NAME']], $index);
                }
                FixtureCleanup::run(...$steps);
            },
            static fn () => self::restoreSession($session, $index),
            static function () use ($original, $index): void {
                if (self::read($index) !== $original) {
                    throw new RuntimeException('Fixture trigger catalog differs from its original definition or order');
                }
            },
        );
    }

    /**
     * @param array<string, mixed> $row Executable definition and creation context
     * @param ?string $before The next untouched sibling, when replay must precede it
     * @param int $index Physical connection receiving the definition
     */
    private static function create(array $row, ?string $before, int $index): void
    {
        $charset = $row['character_set_client'];
        $sql = $row['SQL Original Statement'];
        if ($before !== null) {
            // MariaDB omits PRECEDES and FOLLOWS from SHOW CREATE. The token offset is in original client bytes.
            $tokens = CustomTriggerBody::tokens($sql, $row['sql_mode'], $charset);
            $offset = null;
            foreach ($tokens ?? [] as $position => $token) {
                if ($token->kind === CustomTriggerTokenKind::Word && strcasecmp($token->text, 'FOR') === 0
                    && strcasecmp($tokens[$position + 1]->text ?? ' ', 'EACH') === 0
                    && strcasecmp($tokens[$position + 2]->text ?? ' ', 'ROW') === 0
                ) {
                    $offset = $tokens[$position + 2]->end;
                    break;
                }
            }
            if ($offset === null) {
                throw new RuntimeException('Cannot place the fixture trigger within its execution group');
            }
            $identifier = self::identifier($before);
            $converted = Database::sql(
                'SELECT HEX(CONVERT(_utf8mb4 0x' . bin2hex($identifier) . ' USING ' . self::identifier($charset) . ')) AS bytes',
                tryReconnect: false,
                index: $index,
            )->field('bytes');
            $sql = substr_replace($sql, ' PRECEDES ' . hex2bin($converted), $offset, 0);
        }
        self::execute('SET SESSION sql_mode = ' . self::literal($row['sql_mode'])
            . ', character_set_client = ' . self::literal($charset)
            . ', collation_connection = ' . self::literal($row['collation_connection']), $index);
        self::execute($sql, $index);
    }

    /**
     * @param int $index Physical connection whose session settings are read
     * @return array{sql_mode: string, character_set_client: string, collation_connection: string, character_set_results: ?string}
     */
    private static function session(int $index): array
    {
        return Database::sql('SELECT @@SESSION.sql_mode AS sql_mode, @@SESSION.character_set_client AS character_set_client,'
            . ' @@SESSION.collation_connection AS collation_connection, @@SESSION.character_set_results AS character_set_results',
            tryReconnect: false, index: $index)->row();
    }

    /**
     * @param array{sql_mode: string, character_set_client: string, collation_connection: string, character_set_results: ?string} $session
     * @param int $index Physical connection whose session settings are restored
     */
    private static function restoreSession(array $session, int $index): void
    {
        $assignments = [];
        foreach ($session as $name => $value) {
            $assignments[] = $name . ' = ' . ($value === null ? 'NULL' : self::literal($value));
        }
        self::execute('SET SESSION ' . implode(', ', $assignments), $index);
    }

    /**
     * @param string $mode Flags reported by MariaDB
     * @return string The same SQL mode flags in canonical order
     */
    private static function normalizedMode(string $mode): string
    {
        $flags = explode(',', $mode);
        sort($flags);
        return implode(',', $flags);
    }

    /**
     * @param array<string, mixed> $row Catalog row containing the physical address
     * @return string Qualified trigger identifier
     */
    private static function qualifiedName(array $row): string
    {
        return self::identifier($row['TRIGGER_SCHEMA']) . '.' . self::identifier($row['TRIGGER_NAME']);
    }

    /**
     * @param string $value Server-reported identifier
     * @return string Backtick-quoted identifier
     */
    private static function identifier(string $value): string
    {
        return '`' . str_replace('`', '``', $value) . '`';
    }

    /**
     * @param string $value Server-reported session setting
     * @return string SQL string literal independent of the current SQL mode
     */
    private static function literal(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    /**
     * @param string $sql Fixture DDL or session setting
     * @param int $index Physical connection that owns the state
     */
    private static function execute(string $sql, int $index): void
    {
        Database::sql($sql, tryReconnect: false, index: $index);
    }
}
