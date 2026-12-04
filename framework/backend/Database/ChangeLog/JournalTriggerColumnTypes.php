<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\Backup\Anonymization\LiveTableSchema;
use Hilos\Database\Database;
use Hilos\Database\DatabaseBinding;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Database\Exception\UnplacedJournalColumnException;
use Hilos\Database\PhpType;
use Hilos\Database\Schema\JournalColumnMode;
use Hilos\Database\Schema\JournalColumnPlacement;

/** Classifies live SQL types without using the ORM's incomplete length metadata. */
final readonly class JournalTriggerColumnTypes
{
    private const array INLINE_TYPES = [
        'tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double',
        'date', 'datetime', 'timestamp', 'time', 'year', 'enum', 'set',
    ];

    private const array LONG_TYPES = ['tinytext', 'text', 'mediumtext', 'longtext', 'json'];

    private const array BINARY_TYPES = [
        'binary', 'varbinary', 'bit', 'tinyblob', 'blob', 'mediumblob', 'longblob',
    ];

    private const array INTEGER_KEY_TYPES = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'];
    private const array TEXT_KEY_TYPES = [
        'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'enum', 'set', 'date', 'datetime', 'timestamp', 'time',
    ];

    private const array JSON_CAPABLE_TEXT_TYPES = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'];
    private const array TEMPORAL_KEY_TYPES = ['date', 'datetime', 'timestamp', 'time'];
    private const array SERVICE_EVENTS = ['INSERT', 'UPDATE', 'DELETE'];
    private const array LOSSLESS_SOURCE_CHARSETS = [
        'ascii' => ['ascii'],
        'latin1' => ['ascii', 'latin1'],
        'utf8mb3' => ['ascii', 'latin1', 'utf8mb3'],
        DatabaseConnectionDefaults::CHARSET => ['ascii', 'latin1', 'utf8mb3', DatabaseConnectionDefaults::CHARSET],
    ];

    private const int TEXT_MAX_OCTETS = 65535;
    private const int SHOW_CREATE_FIRST_COLUMN_TOKEN = 4;

    /**
     * @param array<string, array<string, ?int>> $octetLengths CHARACTER_OCTET_LENGTH by table and column
     * @param array<string, array<string, string>> $dataTypes DATA_TYPE by table and column, when read from SQL
     * @param array<string, array<string, string>> $columnTypes COLUMN_TYPE by table and column, when read from SQL
     * @param array<string, int> $columnCheckCounts Number of column-level checks per physical table
     * @param array<string, ?string> $engines Storage engine by physical table
     * @param array<string, array<string, ?string>> $charsets Physical column character sets
     * @param array<string, array<string, ?string>> $collations Physical column collations
     * @param ?DatabaseBinding $binding Connection that read the physical catalog
     * @param ?string $sqlMode SQL mode in which MariaDB printed the catalog
     * @param ?string $journalCharset Character set of the journal's stored record key
     */
    public function __construct(
        private array $octetLengths,
        private array $dataTypes = [],
        private array $columnTypes = [],
        private array $columnCheckCounts = [],
        private array $engines = [],
        private array $charsets = [],
        private array $collations = [],
        private ?DatabaseBinding $binding = null,
        private ?string $sqlMode = null,
        private ?string $journalCharset = null,
    ) {
    }

    /**
     * @param int $connectionIndex Primary database connection
     * @return self Live type bounds for all tables
     * @throws DatabaseException When information_schema cannot be read
     */
    public static function read(int $connectionIndex): self
    {
        Database::useConnection($connectionIndex);
        $binding = new DatabaseBinding(DatabaseNames::PRIMARY, $connectionIndex, $connectionIndex);
        $journal = ChangeLogDatabase::name(Database::getConnectionConfig($connectionIndex)->database);
        $rows = Database::sql(
            'SELECT c.TABLE_NAME, c.COLUMN_NAME, c.DATA_TYPE, CAST(c.COLUMN_TYPE AS BINARY) AS COLUMN_TYPE, c.CHARACTER_OCTET_LENGTH,'
            . ' c.CHARACTER_SET_NAME, c.COLLATION_NAME, t.ENGINE, @@SESSION.sql_mode AS SQL_MODE, k.COLUMN_CHECK_COUNT'
            . ', (SELECT CASE WHEN COUNT(*) = 1 THEN MAX(j.CHARACTER_SET_NAME) END FROM information_schema.COLUMNS j'
            . ' WHERE (BINARY j.TABLE_SCHEMA = BINARY ?'
            . ' OR (@@GLOBAL.lower_case_table_names <> 0 AND BINARY LOWER(j.TABLE_SCHEMA) = BINARY LOWER(?)))'
            . ' AND BINARY j.TABLE_NAME = BINARY ? AND BINARY j.COLUMN_NAME = BINARY ?) AS JOURNAL_KEY_CHARSET'
            . ' FROM information_schema.COLUMNS c JOIN information_schema.TABLES t'
            . ' ON t.TABLE_SCHEMA = DATABASE() AND BINARY t.TABLE_SCHEMA = BINARY DATABASE()'
            . ' AND BINARY t.TABLE_NAME = BINARY c.TABLE_NAME'
            . ' LEFT JOIN (SELECT BINARY TABLE_NAME AS TABLE_NAME, COUNT(*) AS COLUMN_CHECK_COUNT'
            . ' FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()'
            . ' AND BINARY CONSTRAINT_SCHEMA = BINARY DATABASE() AND LEVEL = \'Column\' GROUP BY BINARY TABLE_NAME) k'
            . ' ON k.TABLE_NAME = BINARY c.TABLE_NAME'
            . ' WHERE c.TABLE_SCHEMA = DATABASE() AND BINARY c.TABLE_SCHEMA = BINARY DATABASE()'
            . ' ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION',
            [$journal, $journal, ChangeLogEntry::_table, ChangeLogEntry::record_key],
        )->rows();

        $lengths = [];
        $types = [];
        $definitions = [];
        $columnCheckCounts = [];
        $engines = [];
        $charsets = [];
        $collations = [];
        foreach ($rows as $row) {
            $table = (string)$row['TABLE_NAME'];
            $column = (string)$row['COLUMN_NAME'];
            $types[$table][$column] = strtolower((string)$row['DATA_TYPE']);
            $definitions[$table][$column] = (string)$row['COLUMN_TYPE'];
            $charsets[$table][$column] = $row['CHARACTER_SET_NAME'];
            $collations[$table][$column] = $row['COLLATION_NAME'];
            $lengths[$table][$column]
                = $row['CHARACTER_OCTET_LENGTH'] === null ? null : (int)$row['CHARACTER_OCTET_LENGTH'];
            $columnCheckCounts[$table] = (int)$row['COLUMN_CHECK_COUNT'];
            $engines[$table] = $row['ENGINE'];
        }

        return new self($lengths, $types, $definitions, $columnCheckCounts, $engines, $charsets, $collations,
            $binding, $rows[0]['SQL_MODE'] ?? null, $rows[0]['JOURNAL_KEY_CHARSET'] ?? null);
    }

    /**
     * @param LiveTableSchema $schema Physical target from the same primary catalog
     * @param array<string, array<string, mixed>> $installed Verified installed triggers indexed by name
     * @return CustomTriggerDeliveryKey|string Exact physical key or the reason to skip delivery
     */
    public function deliveryKey(LiveTableSchema $schema, array $installed = []): CustomTriggerDeliveryKey|string
    {
        $key = [];
        $charWidths = [];
        $checks = array_any($schema->primaryKey, static fn(string $column): bool =>
            in_array($schema->typeOf($column), self::JSON_CAPABLE_TEXT_TYPES, true))
            ? $this->columnChecks($schema)
            : [];
        $services = self::tableServices($schema->table, $installed);
        foreach ($schema->primaryKey as $column) {
            $type = $this->dataTypes[$schema->table][$column] ?? null;
            $definition = $this->columnTypes[$schema->table][$column] ?? null;
            if ($type === null || $type !== $schema->typeOf($column) || $definition === null) {
                return "physical key column {$column} is unconfirmed";
            }
            if (in_array($type, self::JSON_CAPABLE_TEXT_TYPES, true)
                && ($checks === null || (array_key_exists($column, $checks) && $checks[$column] !== false))) {
                return "physical key column {$column} does not confirm plain text without JSON semantics";
            }

            if (in_array($type, self::INTEGER_KEY_TYPES, true)
                && preg_match('/\A' . $type . '(?:\([0-9]+\))?(?: unsigned)?\z/i', $definition) === 1) {
                $key[$column] = PhpType::INTEGER;
                continue;
            }
            if (!in_array($type, self::TEXT_KEY_TYPES, true) || preg_match('/\A' . $type . '(?:\(|\z)/i', $definition) !== 1
                || ($textType = PhpType::forMysqlType($definition)[0] ?? null) === null) {
                return "physical key column {$column} has an unsupported SQL type or modifier ({$type})";
            }

            $charset = in_array($type, self::TEMPORAL_KEY_TYPES, true) ? 'ascii' : ($this->charsets[$schema->table][$column] ?? null);
            if ($charset === null || !$this->journalCharsetsPreserve($charset, $services)) {
                return "physical key column {$column} has an unconfirmed journal character set conversion";
            }
            if ($type === 'char') {
                $width = $schema->lengthOf($column);
                if (($this->engines[$schema->table] ?? null) !== 'InnoDB' || $width === null || $width < 1
                    || $definition !== "char({$width})") {
                    return "physical key column {$column} has unconfirmed CHAR storage";
                }
                $charWidths[$column] = $width;
            }
            if (($type === 'enum' || $type === 'set')
                && !$this->hasDistinctLabels($definition, $type, $charset, $this->collations[$schema->table][$column] ?? null)) {
                return "physical key column {$column} has an ambiguous or unconfirmed {$type} text domain";
            }
            $key[$column] = $textType;
        }

        return $key === [] ? 'physical primary key is missing' : new CustomTriggerDeliveryKey($key, $charWidths);
    }

    /**
     * SHOW CREATE attaches a CHECK to its field even when a rename left the catalog's constraint name unchanged.
     *
     * @param LiveTableSchema $schema Target with physical columns in declaration order
     * @return ?array<string, ?bool> JSON root verdicts by checked column, or null when ownership is unconfirmed
     */
    private function columnChecks(LiveTableSchema $schema): ?array
    {
        $count = $this->columnCheckCounts[$schema->table] ?? null;
        if ($count === 0) {
            return [];
        }
        if ($count === null || $this->binding === null || $this->sqlMode === null) {
            return null;
        }
        try {
            $sql = Database::sql(
                'SHOW CREATE TABLE ' . $this->binding->getSqlTableName($schema->table),
                tryReconnect: false,
                index: $this->binding->connectionIndex,
            )->field('Create Table');
        } catch (DatabaseException) {
            return null;
        }
        if (!is_string($sql) || !mb_check_encoding($sql, 'UTF-8')) {
            return null;
        }

        $charset = DatabaseConnectionDefaults::CHARSET;
        $tokens = CustomTriggerBody::tokens($sql, $this->sqlMode, $charset);
        if ($tokens === null || ($tokens[0]->text ?? null) !== 'CREATE' || ($tokens[1]->text ?? null) !== 'TABLE'
            || ($tokens[3]->text ?? null) !== '(' || CustomTriggerBody::identifierName($tokens[2], $charset) !== $schema->table) {
            return null;
        }

        $checks = [];
        $offset = self::SHOW_CREATE_FIRST_COLUMN_TOKEN;
        foreach (array_keys($schema->columns) as $column) {
            if (!isset($tokens[$offset]) || CustomTriggerBody::identifierName($tokens[$offset], $charset) !== (string)$column) {
                return null;
            }
            $expression = self::columnCheckExpression($tokens, $offset);
            if ($expression === null) {
                return null;
            }
            if ($expression !== []) {
                $checks[$column] = self::jsonCheckRoot($expression);
            }
        }

        return count($checks) === $count ? $checks : null;
    }

    /**
     * Advances through one physical column definition, past its comma or the table's closing parenthesis.
     *
     * @param list<CustomTriggerToken> $tokens SHOW CREATE tokens
     * @param int $offset Position of the column name, advanced past the definition
     * @return ?list<CustomTriggerToken> Whole inline CHECK expression, empty for an unchecked column, null on uncertainty
     */
    private static function columnCheckExpression(array $tokens, int &$offset): ?array
    {
        $depth = 0;
        $start = null;
        for ($offset++; isset($tokens[$offset]); $offset++) {
            $token = $tokens[$offset];
            if ($token->kind === CustomTriggerTokenKind::Unrecognized || $token->kind === CustomTriggerTokenKind::ExecutableComment) {
                return null;
            }
            if ($depth === 0) {
                if ($token->text === ',' || $token->text === ')') {
                    $expression = $start === null ? [] : array_slice($tokens, $start, $offset - $start);
                    $offset++;
                    return $expression;
                }
                if ($token->kind === CustomTriggerTokenKind::Word && strcasecmp($token->text, 'check') === 0) {
                    if ($start !== null || ($tokens[$offset + 1]->text ?? null) !== '(') {
                        return null;
                    }
                    $start = $offset + 1;
                }
            }
            if ($token->text === '(') {
                $depth++;
            } elseif ($token->text === ')') {
                $depth--;
            }
        }

        return null;
    }

    /**
     * MariaDB prints the parsed CHECK. A call inside a comparison is a different root.
     *
     * @param list<CustomTriggerToken> $tokens Full column-level expression printed by MariaDB
     * @return ?bool Whether the root is JSON_VALID, or null when the expression cannot be read
     */
    private static function jsonCheckRoot(array $tokens): ?bool
    {
        $open = [];
        $closing = [];
        foreach ($tokens as $position => $token) {
            if ($token->kind === CustomTriggerTokenKind::Unrecognized || $token->kind === CustomTriggerTokenKind::ExecutableComment) {
                return null;
            }
            if ($token->text === '(') {
                $open[] = $position;
            } elseif ($token->text === ')') {
                $start = array_pop($open);
                if ($start === null) {
                    return null;
                }
                $closing[$start] = $position;
            }
        }
        if ($open !== []) {
            return null;
        }

        $first = 0;
        $last = count($tokens) - 1;
        while (($closing[$first] ?? null) === $last) {
            $first++;
            $last--;
        }

        if ($first > $last) {
            return null;
        }
        return $tokens[$first]->kind === CustomTriggerTokenKind::Word
            && strcasecmp($tokens[$first]->text, 'json_valid') === 0
            && ($closing[$first + 1] ?? null) === $last
            && $first + 2 < $last;
    }

    /**
     * @param string $table Exact physical target table
     * @param array<string, array<string, mixed>> $installed Verified installed triggers indexed by name
     * @return array<string, array<string, mixed>> Target service triggers indexed by event
     */
    private static function tableServices(string $table, array $installed): array
    {
        $services = [];
        foreach (self::SERVICE_EVENTS as $event) {
            $name = 'hilos_cl_' . $table . '_after_' . strtolower($event);
            $row = $installed[$name] ?? null;
            if (($row['EVENT_OBJECT_TABLE'] ?? null) === $table && ($row['EVENT_MANIPULATION'] ?? null) === $event) {
                $services[$event] = $row;
            }
        }

        return $services;
    }

    /**
     * @param string $charset Physical key character set, or ASCII for temporal components
     * @param array<string, array<string, mixed>> $services Verified services by event
     * @return bool Whether JSON text can pass through each service's local TEXT to the UTF-8 journal
     */
    private function journalCharsetsPreserve(string $charset, array $services): bool
    {
        if (count($services) !== count(self::SERVICE_EVENTS)
            || $this->journalCharset === null
            || !in_array($charset, self::LOSSLESS_SOURCE_CHARSETS[$this->journalCharset] ?? [], true)) {
            return false;
        }
        foreach ($services as $row) {
            $collation = $row['DATABASE_COLLATION'] ?? null;
            $serviceCharset = is_string($collation) ? strstr($collation, '_', before_needle: true) : false;
            if ($serviceCharset === false || !in_array($charset, self::LOSSLESS_SOURCE_CHARSETS[$serviceCharset] ?? [], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string $definition Full canonical COLUMN_TYPE from MariaDB
     * @param string $type Exact physical type, enum or set
     * @param string $charset Physical column charset already confirmed for journal conversion
     * @param ?string $collation Physical collation used to resolve labels in SQL
     * @return bool Whether each physical value has a distinct, SQL-addressable text label
     */
    private function hasDistinctLabels(string $definition, string $type, string $charset, ?string $collation): bool
    {
        $tokens = CustomTriggerBody::tokens($definition, '', DatabaseConnectionDefaults::CHARSET);
        if ($tokens === null || count($tokens) < 4 || $tokens[0]->text !== $type || $tokens[1]->text !== '('
            || $tokens[count($tokens) - 1]->text !== ')' || count($tokens) % 2 !== 0
            || $collation === null || preg_match('/\A[a-zA-Z0-9_]+\z/', $collation) !== 1 || $this->binding === null
            || !mb_check_encoding($definition, 'UTF-8')) {
            return false;
        }

        // COLUMN_TYPE prints single-quoted labels with doubled quotes and canonical backslash escapes.
        $labels = [];
        for ($position = 2, $last = count($tokens) - 1; $position < $last; $position += 2) {
            $token = $tokens[$position];
            if ($token->kind !== CustomTriggerTokenKind::Literal || $token->nationalString !== false || $token->text[0] !== "'"
                || ($position + 1 < $last && $tokens[$position + 1]->text !== ',')) {
                return false;
            }
            $label = strtr(substr($token->text, 1, -1), ["''" => "'", '\\\\' => '\\', '\0' => "\0", '\n' => "\n", '\r' => "\r"]);
            // COLUMN_TYPE uses the system charset and replaces unrepresentable characters with '?'.
            if ($label === '' || ($type === 'set' && str_contains($label, ','))
                || ($charset === DatabaseConnectionDefaults::CHARSET && str_contains($label, '?'))) {
                return false;
            }
            $labels[] = $label;
        }

        $json = json_encode($labels);
        if ($json === false) {
            return false;
        }
        // MariaDB can retain labels equivalent under the column collation in permissive DDL.
        try {
            $row = Database::sql(
                "SELECT COUNT(DISTINCT physical.label COLLATE {$collation}) AS label_count,"
                . ' COUNT(CASE WHEN BINARY CONVERT(physical.label USING utf8mb4) = BINARY physical.original THEN 1 END) AS exact_count'
                . " FROM (SELECT labels.label AS original, CONVERT(labels.label USING {$charset}) AS label"
                . ' FROM JSON_TABLE(?, \'$[*]\' COLUMNS (label LONGTEXT CHARACTER SET utf8mb4 PATH \'$\')) labels) physical',
                [$json],
                tryReconnect: false,
                index: $this->binding->connectionIndex,
            )->firstRow();
        } catch (DatabaseException) {
            return false;
        }
        return $row !== null && (int)$row['label_count'] === count($labels) && (int)$row['exact_count'] === count($labels);
    }

    /**
     * @param LiveTableSchema $schema Live table with DATA_TYPE for each column
     * @param string $column Column to classify
     * @param JournalColumnPlacement $placement Journal placement with TRIG classified by its stored mode
     * @return string inline, long, fact, or ignored
     * @throws UnplacedJournalColumnException When the SQL type cannot be represented safely
     */
    public function kindFor(LiveTableSchema $schema, string $column, JournalColumnPlacement $placement): string
    {
        $mode = $placement->storedAs ?? $placement->mode;
        $schemaType = $schema->typeOf($column);
        $label = "{$schema->table}.{$column}";
        if ($schemaType === null) {
            throw new UnplacedJournalColumnException(["{$label}: no live SQL type"]);
        }
        $type = $this->dataTypes[$schema->table][$column] ?? $schemaType;
        if ($type !== $schemaType) {
            throw new UnplacedJournalColumnException(["{$label}: live SQL type changed during introspection"]);
        }
        if ($mode === JournalColumnMode::SECRET || $mode === JournalColumnMode::NOISE) {
            return 'ignored';
        }
        if (!in_array($type, self::INLINE_TYPES, true)
            && !in_array($type, self::LONG_TYPES, true)
            && !in_array($type, self::BINARY_TYPES, true)
            && $type !== 'char' && $type !== 'varchar') {
            throw new UnplacedJournalColumnException(["{$label}: unsupported SQL type {$type}"]);
        }
        if ($mode === JournalColumnMode::RECORD_KEY) {
            if (in_array($type, self::BINARY_TYPES, true) || in_array($type, self::LONG_TYPES, true)) {
                throw new UnplacedJournalColumnException(["{$label}: unsupported record key type {$type}"]);
            }
            $this->valueKind($schema, $column, $type);
            return 'key';
        }
        if ($mode === JournalColumnMode::PERSONAL || $mode === JournalColumnMode::BINARY) {
            return 'fact';
        }

        return $this->valueKind($schema, $column, $type);
    }

    /**
     * @param LiveTableSchema $schema Live table
     * @param string $column Column to classify
     * @param string $type Lower-case DATA_TYPE
     * @return string Inline or long storage kind
     * @throws UnplacedJournalColumnException When the SQL type or bound is unsafe
     */
    private function valueKind(LiveTableSchema $schema, string $column, string $type): string
    {
        if (in_array($type, self::INLINE_TYPES, true)) {
            return 'inline';
        }
        if (in_array($type, self::LONG_TYPES, true)) {
            return 'long';
        }
        if ($type === 'char' || $type === 'varchar') {
            $length = $this->octetLengths[$schema->table][$column] ?? null;
            if ($length === null) {
                throw new UnplacedJournalColumnException(["{$schema->table}.{$column}: no CHARACTER_OCTET_LENGTH"]);
            }
            return $length <= self::TEXT_MAX_OCTETS ? 'inline' : 'long';
        }

        throw new UnplacedJournalColumnException(["{$schema->table}.{$column}: unsupported SQL type {$type}"]);
    }
}
