<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\Backup\Anonymization\LiveTableSchema;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Database\Exception\DatabaseParamsException;
use Hilos\Database\Exception\DatabaseRuntimeException;

/**
 * Reads the permitted SQL subset for one custom trigger and checks its direct writes.
 *
 * @internal
 */
final class CustomTriggerWrites
{
    private const string BEGIN = 'BEGIN';
    private const string END = 'END';
    private const string IF = 'IF';
    private const string THEN = 'THEN';
    private const string ELSE = 'ELSE';
    private const string SET = 'SET';
    private const string INSERT = 'INSERT';
    private const string UPDATE = 'UPDATE';
    private const string DELETE = 'DELETE';
    private const string NEW_ROW = 'NEW';
    private const string OLD_ROW = 'OLD';
    private const string DEFAULT = 'DEFAULT';
    private const string NULL_LITERAL = 'NULL';
    private const string NOT = 'NOT';
    private const string BETWEEN = 'BETWEEN';
    private const string AND = 'AND';
    private const string COMMA = ',';
    private const string DOT = '.';
    private const string OPEN = '(';
    private const string CLOSE = ')';
    private const string ASSIGN = '=';
    private const string TERMINATOR = ';';
    private const string CONCAT_OR = '||';
    private const string MODULO = '%';
    private const string ORACLE_MODE = 'ORACLE';
    private const array ARITHMETIC_OPERATORS = ['+', '-', '*', '/', self::MODULO, 'DIV', 'MOD'];
    private const array INFIX_OPERATORS = [
        ...self::ARITHMETIC_OPERATORS,
        self::ASSIGN, '!=', '<>', '<', '>', '<=', '>=', '<=>',
        self::AND, 'OR', 'XOR', '&&', self::CONCAT_OR,
    ];
    private const array IMPLICIT_FUNCTIONS = [
        'CURRENT_DATE', 'CURRENT_TIME', 'CURRENT_TIMESTAMP', 'LOCALTIME', 'LOCALTIMESTAMP', 'CURRENT_USER', 'CURRENT_ROLE',
        'UTC_DATE', 'UTC_TIME', 'UTC_TIMESTAMP',
    ];
    private const array ORACLE_IMPLICIT_FUNCTIONS = ['SYSDATE', 'ROWNUM'];
    private const array ORACLE_SEQUENCE_FIELDS = ['NEXTVAL', 'CURRVAL'];
    private const string UNSUPPORTED = 'unsupported custom trigger body at body line %d, column %d: %s';
    private const int LOCAL_NAME_COMPARISON_BATCH = 128;

    private int $index = 0;
    /** @var array<array-key, array<array-key, true>> Directly updated columns by table */
    private array $writes = [];
    /** @var array<array-key, true> Insert targets */
    private array $inserts = [];
    /** @var array<array-key, true> Delete targets */
    private array $deletes = [];
    /** @var array<string, true> Columns assigned through NEW */
    private array $substitutions = [];
    /** @var list<array{int, int, string, list<string>}> Byte spans, physical tables and assignments of admitted UPDATEs */
    private array $updates = [];

    /**
     * @param string $body Verbatim source beginning at BEGIN
     * @param list<CustomTriggerToken> $tokens Tokens of that source
     * @param string $onTable Resolved primary-schema subject table
     * @param string $timing Trigger timing from the file
     * @param string $event Trigger event from the file
     * @param string $primarySchema Exact primary-schema name
     * @param array<array-key, string> $baseTables Exact base-table names keyed for session lookup
     * @param bool $foldTableNames Whether the session compares schema and table names without regard to case
     * @param string $clientCharset Installation session's client character set
     * @param list<string> $modes SQL modes of that session
     */
    private function __construct(
        private readonly string $body,
        private readonly array $tokens,
        private readonly string $onTable,
        private readonly string $timing,
        private readonly string $event,
        private readonly string $primarySchema,
        private readonly array $baseTables,
        private readonly bool $foldTableNames,
        private readonly string $clientCharset,
        private readonly array $modes,
    ) {
    }

    /**
     * Use after source preflight and successful MariaDB PREPARE.
     *
     * @param string $body Verbatim compound body from BEGIN through the final END;
     * @param CustomTriggerHeader $header Declarations for the active file
     * @param string $onTable Resolved name of the primary-schema base table in ON, in the source encoding
     * @param string $timing File timing, BEFORE or AFTER
     * @param string $event File event, INSERT, UPDATE or DELETE
     * @param string $primarySchema Exact primary-schema name in the source encoding
     * @param array<array-key, string> $baseTables Exact primary-schema base-table names keyed for session lookup
     * @param bool $foldTableNames Whether the PREPARE session folds schema and table names for lookup
     * @param string $sqlMode Comma-separated modes of the PREPARE session
     * @param string $clientCharset Client character set of the PREPARE session
     * @return self|list<string> Admitted body, first positional refusal, or all declaration differences
     */
    public static function check(
        string $body,
        CustomTriggerHeader $header,
        string $onTable,
        string $timing,
        string $event,
        string $primarySchema,
        array $baseTables,
        bool $foldTableNames,
        string $sqlMode,
        string $clientCharset,
    ): self|array {
        $tokens = CustomTriggerBody::tokens($body, $sqlMode, $clientCharset);
        if ($tokens === null) {
            return [sprintf(self::UNSUPPORTED, 1, 1, 'tokenization failed')];
        }

        $reader = new self(
            $body,
            $tokens,
            $onTable,
            $timing,
            $event,
            $primarySchema,
            $baseTables,
            $foldTableNames,
            $clientCharset,
            explode(',', $sqlMode),
        );
        try {
            $reader->readBlock([]);
            $reader->expect(self::TERMINATOR);
            if (isset($tokens[$reader->index])) {
                $reader->reject('expected the end of the body');
            }
        } catch (DatabaseException $exception) {
            return [$exception->getMessage()];
        }

        $problems = $reader->compare($header);
        return $problems === [] ? $reader : $problems;
    }

    /**
     * Instruments existing statements at their checked byte spans, leaving each original branch intact.
     *
     * @param string $name Exact trigger name shared by the checked CREATE and its file
     * @param LiveTableSchema|null $schema The live subject of the admitted trigger
     * @return string Effective compound body including its terminator
     * @throws DatabaseConnectionException When the pinned primary session is unavailable
     * @throws DatabaseParamsException When the identifier comparison cannot be prepared
     * @throws DatabaseRuntimeException When MariaDB cannot compare the identifiers
     */
    public function installedBody(string $name, ?LiveTableSchema $schema): string
    {
        $body = $this->body;
        $beforeUpdate = $this->timing === 'BEFORE' && $this->event === self::UPDATE;
        if ($this->updates === [] && !$beforeUpdate) {
            return $body;
        }

        $prefix = $this->unusedLocalPrefix();
        $oracle = in_array(self::ORACLE_MODE, $this->modes, true);
        foreach (array_reverse($this->updates) as [$start, $end, $table, $columns]) {
            $update = substr($body, $start, $end - $start);
            $replacement = JournalTriggerAttribution::scopeUpdate($update, $name, $table, $columns, $prefix . 'saved', $oracle);
            $body = substr_replace($body, $replacement, $start, $end - $start);
        }
        if ($beforeUpdate) {
            $body = JournalTriggerAttribution::captureSubstitutions(
                $body,
                $name,
                $this->onTable,
                $this->primarySchema,
                array_keys($this->substitutions),
                $schema,
                $prefix,
                $oracle,
            );
        }
        return $body;
    }

    /**
     * MariaDB resolves local names after converting them from the client charset to its system charset.
     * Reserve a whole prefix so every generated local is outside the source's identifier namespace.
     *
     * @return string First available prefix under MariaDB's local-name comparison
     * @throws DatabaseConnectionException When the pinned primary session is unavailable
     * @throws DatabaseParamsException When the identifier comparison cannot be prepared
     * @throws DatabaseRuntimeException When MariaDB cannot compare the identifiers
     */
    private function unusedLocalPrefix(): string
    {
        $identifiers = [];
        foreach ($this->tokens as $token) {
            $identifier = CustomTriggerBody::identifierName($token, $this->clientCharset);
            if ($identifier !== null) {
                $identifiers[$identifier] = "CONVERT(_{$this->clientCharset} X'" . bin2hex($identifier) . "' USING utf8mb3)";
            }
        }

        $batches = array_chunk($identifiers, self::LOCAL_NAME_COMPARISON_BATCH);
        for ($suffix = 0; ; ++$suffix) {
            $prefix = "hilos_cl_local_{$suffix}_";
            $length = strlen($prefix);
            foreach ($batches as $batch) {
                $sourcePrefixes = array_map(static fn (string $identifier): string => "LEFT({$identifier}, {$length})", $batch);
                $inUse = Database::sql(
                    "SELECT _utf8mb3'{$prefix}' COLLATE utf8mb3_general_ci IN (" . implode(', ', $sourcePrefixes) . ') AS in_use',
                    tryReconnect: false,
                )->field('in_use');
                if ((int)$inUse !== 0) {
                    continue 2;
                }
            }
            return $prefix;
        }
    }

    /**
     * A nested block gets its own declarations over the enclosing scope.
     *
     * @param array<string, true> $locals Declared locals in scope by folded name
     * @throws DatabaseException Unsupported block, declaration or statement
     */
    private function readBlock(array $locals): void
    {
        $this->expect(self::BEGIN);
        while ($this->lexeme() === 'DECLARE') {
            ++$this->index;
            $names = $this->readList(fn (): string => strtolower($this->readIdentifier()));
            $type = $this->lexeme();
            if ($type !== 'INT' && $type !== 'TEXT') {
                $this->reject('expected an INT or TEXT declaration');
            }
            ++$this->index;
            if ($this->lexeme() === self::DEFAULT) {
                ++$this->index;
                $this->readExpression($locals);
            }
            $this->expect(self::TERMINATOR);
            $locals = array_fill_keys($names, true) + $locals;
        }
        $this->readStatements($locals, [self::END]);
        $this->expect(self::END);
    }

    /**
     * @param array<string, true> $locals Declared locals in scope
     * @param list<string> $terminators Keywords closing this statement list
     * @throws DatabaseException Unsupported statement
     */
    private function readStatements(array $locals, array $terminators): void
    {
        while (!in_array($this->lexeme(), $terminators, true)) {
            match ($this->lexeme()) {
                self::BEGIN => $this->readBlock($locals),
                self::IF => $this->readIf($locals),
                self::SET => $this->readSet($locals),
                self::UPDATE => $this->readUpdate($locals),
                self::INSERT => $this->readInsert($locals),
                self::DELETE => $this->readDelete($locals),
                'DO' => $this->readDo($locals),
                'CALL', 'SELECT', 'REPLACE', 'WHILE', 'LOOP', 'REPEAT', 'RETURN', 'SIGNAL', 'RESIGNAL'
                    => $this->reject($this->lexeme() . ' is not supported'),
                default => $this->reject('expected a supported statement'),
            };
            $this->expect(self::TERMINATOR);
        }
    }

    /**
     * @param array<string, true> $locals Declared locals in scope
     * @throws DatabaseException Unsupported IF branch or condition
     */
    private function readIf(array $locals): void
    {
        do {
            ++$this->index;
            $this->readExpression($locals);
            $this->expect(self::THEN);
            $this->readStatements($locals, ['ELSEIF', self::ELSE, self::END]);
        } while ($this->lexeme() === 'ELSEIF');

        if ($this->lexeme() === self::ELSE) {
            ++$this->index;
            $this->readStatements($locals, [self::END]);
        }
        $this->expect(self::END);
        $this->expect(self::IF);
    }

    /**
     * @param array<string, true> $locals Declared locals in scope
     * @throws DatabaseException Unsupported SET target or value
     */
    private function readSet(array $locals): void
    {
        do {
            ++$this->index;
            $start = $this->index;
            $name = $this->readIdentifier();
            if ($this->lexeme() === self::DOT && strtoupper($name) === self::NEW_ROW) {
                if ($this->timing !== 'BEFORE' || !in_array($this->event, [self::INSERT, self::UPDATE], true)) {
                    $this->reject('SET NEW is only supported in BEFORE INSERT or BEFORE UPDATE', $start);
                }
                ++$this->index;
                $column = $this->readIdentifier();
                $this->writes[$this->onTable][$column] = true;
                $this->substitutions[$column] = true;
            } elseif (!isset($locals[strtolower($name)])) {
                $this->reject('SET requires NEW or a declared local variable', $start);
            }
            $this->expect($this->lexeme() === ':=' ? ':=' : self::ASSIGN);
            $this->readExpression($locals);
        } while ($this->lexeme() === self::COMMA);
    }

    /**
     * @param array<string, true> $locals Declared locals in scope
     * @throws DatabaseException Unsupported UPDATE target, assignment or condition
     */
    private function readUpdate(array $locals): void
    {
        $start = $this->tokens[$this->index]->start;
        ++$this->index;
        $table = $this->readTargetTable();
        $columns = [];
        $this->expect(self::SET);
        while (true) {
            $column = $this->readColumn($this->readIdentifier(), $table);
            $this->writes[$table][$column] = true;
            $columns[$column] = true;
            $this->expect(self::ASSIGN);
            $this->readExpression($locals, $table);
            if ($this->lexeme() !== self::COMMA) {
                break;
            }
            ++$this->index;
        }
        $this->readWhere($locals, $table);
        $terminator = $this->tokens[$this->index] ?? null;
        if ($terminator?->text === self::TERMINATOR) {
            $this->updates[] = [$start, $terminator->start, $table, array_keys($columns)];
        }
    }

    /**
     * @param array<string, true> $locals Declared locals in scope
     * @throws DatabaseException Unsupported INSERT target, columns or values
     */
    private function readInsert(array $locals): void
    {
        ++$this->index;
        $this->expect('INTO');
        $table = $this->readTargetTable();
        $this->expect(self::OPEN);
        $this->readList(fn (): string => $this->readColumn($this->readIdentifier(), $table));
        $this->expect(self::CLOSE);
        $this->expect('VALUES');
        do {
            $this->expect(self::OPEN);
            $this->readExpressionList($locals, $table);
            $this->expect(self::CLOSE);
            if ($this->lexeme() !== self::COMMA) {
                break;
            }
            ++$this->index;
        } while (true);
        $this->inserts[$table] = true;
    }

    /**
     * @param array<string, true> $locals Declared locals in scope
     * @throws DatabaseException Unsupported DELETE target or condition
     */
    private function readDelete(array $locals): void
    {
        ++$this->index;
        $this->expect('FROM');
        $table = $this->readTargetTable();
        $this->readWhere($locals, $table);
        $this->deletes[$table] = true;
    }

    /**
     * @param array<string, true> $locals Declared locals in scope
     * @throws DatabaseException Unsupported DO expression
     */
    private function readDo(array $locals): void
    {
        ++$this->index;
        $this->readExpressionList($locals);
    }

    /**
     * @param array<string, true> $locals Declared locals in scope
     * @param string $table DML target table
     * @throws DatabaseException Unsupported WHERE condition
     */
    private function readWhere(array $locals, string $table): void
    {
        if ($this->lexeme() === 'WHERE') {
            ++$this->index;
            $this->readExpression($locals, $table);
        }
    }

    /**
     * @param array<string, true> $locals Declared locals in scope
     * @param ?string $table DML target table, when its columns are in scope
     * @throws DatabaseException Unsupported expression in the list
     */
    private function readExpressionList(array $locals, ?string $table = null): void
    {
        while (true) {
            $this->readExpression($locals, $table);
            if ($this->lexeme() !== self::COMMA) {
                return;
            }
            ++$this->index;
        }
    }

    /**
     * Operators are recognized without evaluating or constructing a tree.
     *
     * @param array<string, true> $locals Declared locals in scope
     * @param ?string $table DML target table, when its columns are in scope
     * @param bool $rangeBound Whether to stop at operators outside an unparenthesized BETWEEN bound
     * @throws DatabaseException Unsupported expression
     */
    private function readExpression(array $locals, ?string $table = null, bool $rangeBound = false): void
    {
        $infixOperators = $rangeBound ? self::ARITHMETIC_OPERATORS : self::INFIX_OPERATORS;
        $this->readOperand($locals, $table);
        while (true) {
            $operator = $this->lexeme();
            if ($operator === self::NOT && $this->lexeme(1) === self::BETWEEN) {
                ++$this->index;
                $operator = self::BETWEEN;
            }
            if ($operator === self::BETWEEN) {
                ++$this->index;
                $this->readExpression($locals, $table, rangeBound: true);
                $this->expect(self::AND);
                $this->readExpression($locals, $table, rangeBound: true);
            } elseif (!$rangeBound && $operator === 'IS') {
                ++$this->index;
                if ($this->lexeme() === self::NOT) {
                    ++$this->index;
                }
                $this->expect(self::NULL_LITERAL);
            } elseif ($operator === self::CONCAT_OR && in_array('PIPES_AS_CONCAT', $this->modes, true)) {
                $this->reject('concatenation is not supported');
            } elseif ($operator === self::MODULO && in_array(self::ORACLE_MODE, $this->modes, true)) {
                $this->reject('cursor attributes are not supported');
            } elseif (in_array($operator, $infixOperators, true)) {
                ++$this->index;
                $this->readOperand($locals, $table);
            } else {
                return;
            }
        }
    }

    /**
     * @param array<string, true> $locals Declared locals in scope
     * @param ?string $table DML target table, when its columns are in scope
     * @throws DatabaseException Unsupported operand
     */
    private function readOperand(array $locals, ?string $table): void
    {
        while (in_array($this->lexeme(), ['+', '-', '!', self::NOT], true)) {
            ++$this->index;
        }
        $lexeme = $this->lexeme();
        $token = $this->tokens[$this->index] ?? null;
        if ($lexeme === self::OPEN) {
            ++$this->index;
            $this->readExpression($locals, $table);
            $this->expect(self::CLOSE);
        } elseif ($lexeme === 'CASE') {
            $this->readCase($locals, $table);
        } elseif ($token?->kind === CustomTriggerTokenKind::Literal) {
            ++$this->index;
            if ($token->nationalString !== null) {
                $this->readAdjacentStrings();
            }
        } elseif (in_array($lexeme, [self::NULL_LITERAL, 'TRUE', 'FALSE'], true)) {
            ++$this->index;
        } elseif (($this->tokens[$this->index + 1]->nationalString ?? null) === false
            && in_array($lexeme, ['DATE', 'TIME', 'TIMESTAMP'], true)
        ) {
            ++$this->index; // Temporal type
            ++$this->index; // String
        } elseif ($token !== null && ($this->tokens[$this->index + 1]->nationalString ?? null) === false
            && CustomTriggerBody::literalIntroducer($token) !== null
        ) {
            ++$this->index;
            $this->readAdjacentStrings();
        } elseif (in_array($lexeme, self::IMPLICIT_FUNCTIONS, true)
            || (in_array($lexeme, self::ORACLE_IMPLICIT_FUNCTIONS, true) && in_array(self::ORACLE_MODE, $this->modes, true))
        ) {
            $this->reject('function calls are not supported');
        } elseif ($lexeme === 'SELECT' || $lexeme === 'WITH') {
            $this->reject('subqueries are not supported');
        } elseif ($lexeme === self::DEFAULT) {
            $this->reject('DEFAULT is not supported as a value');
        } else {
            $this->readReference($locals, $table);
        }
    }

    /** Consumes additional text tokens in a string constant. */
    private function readAdjacentStrings(): void
    {
        while (($this->tokens[$this->index]->nationalString ?? null) === false) {
            ++$this->index;
        }
    }

    /**
     * @param array<string, true> $locals Declared locals in scope
     * @param ?string $table DML target table, when its columns are in scope
     * @throws DatabaseException Unsupported CASE branch
     */
    private function readCase(array $locals, ?string $table): void
    {
        ++$this->index;
        do {
            $this->expect('WHEN');
            $this->readExpression($locals, $table);
            $this->expect(self::THEN);
            $this->readExpression($locals, $table);
        } while ($this->lexeme() === 'WHEN');
        $this->expect(self::ELSE);
        $this->readExpression($locals, $table);
        $this->expect(self::END);
    }

    /**
     * @param array<string, true> $locals Declared locals in scope
     * @param ?string $table DML target table, when its columns are in scope
     * @throws DatabaseException Unsupported reference or function call
     */
    private function readReference(array $locals, ?string $table): void
    {
        $start = $this->index;
        $oracleRow = $this->lexeme() === ':' && in_array(self::ORACLE_MODE, $this->modes, true);
        if ($oracleRow) {
            ++$this->index;
        }
        $name = $this->readIdentifier();
        $row = strtoupper($name);
        $qualified = $this->lexeme() === self::DOT;
        $column = null;
        if ($qualified && ($row === self::NEW_ROW || $row === self::OLD_ROW)) {
            if (($row === self::NEW_ROW && $this->event === self::DELETE)
                || ($row === self::OLD_ROW && $this->event === self::INSERT)
            ) {
                $this->reject('the row reference is unavailable for this trigger event', $start);
            }
            ++$this->index;
            $column = $this->readIdentifier();
        } elseif ($oracleRow) {
            $this->reject('expected a NEW or OLD row reference', $start);
        } elseif ($qualified && $table !== null) {
            $column = $this->readColumn($name, $table);
        } elseif ($table === null && $this->lexeme() !== self::OPEN && ($qualified || !isset($locals[strtolower($name)]))) {
            $this->reject('expected a row reference or a declared local variable', $start);
        }
        if ($this->lexeme() === self::OPEN) {
            $this->reject('function calls are not supported', $start);
        }
        if (!$oracleRow && $column !== null && in_array(strtoupper($column), self::ORACLE_SEQUENCE_FIELDS, true)
            && in_array(self::ORACLE_MODE, $this->modes, true)
        ) {
            $this->reject('sequence values are not supported', $start);
        }
    }

    /**
     * @return string Exact base-table name from the primary schema
     * @throws DatabaseException Unsupported DML target
     */
    private function readTargetTable(): string
    {
        $start = $this->index;
        $name = $this->readIdentifier();
        $schema = $this->primarySchema;
        if ($this->lexeme() === self::DOT) {
            $schema = $name;
            ++$this->index;
            $name = $this->readIdentifier();
        }
        $isPrimarySchema = $this->databaseNameKey($schema) === $this->databaseNameKey($this->primarySchema);
        $table = $this->baseTables[$this->databaseNameKey($name)] ?? null;
        if (!$isPrimarySchema || $table === null) {
            $displayName = self::displayName($isPrimarySchema ? $name : $schema . self::DOT . $name);
            $this->reject($displayName . ' is not a primary-schema base table', $start);
        }
        return $table;
    }

    /**
     * @param string $name First component of the column reference
     * @param string $table DML target table
     * @return string Unqualified column name in its original spelling
     * @throws DatabaseException Unsupported column qualifier
     */
    private function readColumn(string $name, string $table): string
    {
        if ($this->lexeme() !== self::DOT) {
            return $name;
        }
        $start = $this->index;
        ++$this->index;
        $column = $this->readIdentifier();
        if ($this->lexeme() === self::DOT && $this->databaseNameKey($name) === $this->databaseNameKey($this->primarySchema)) {
            $name = $column;
            ++$this->index;
            $column = $this->readIdentifier();
        }
        if ($this->databaseNameKey($name) !== $this->databaseNameKey($table)) {
            $this->reject('expected a column of the target table', $start);
        }
        return $column;
    }

    /**
     * @param string $name Database or table name in source encoding
     * @return string Name as compared by the primary session lookup
     */
    private function databaseNameKey(string $name): string
    {
        return $this->foldTableNames ? strtolower($name) : $name;
    }

    /**
     * @param callable(): string $item Reader for each name
     * @return list<string> Names in source order
     * @throws DatabaseException Unsupported list item
     */
    private function readList(callable $item): array
    {
        $names = [$item()];
        while ($this->lexeme() === self::COMMA) {
            ++$this->index;
            $names[] = $item();
        }
        return $names;
    }

    /**
     * @return string Identifier in source encoding with delimiters decoded
     * @throws DatabaseException Expected an identifier
     */
    private function readIdentifier(): string
    {
        $token = $this->tokens[$this->index] ?? null;
        $name = $token === null ? null : CustomTriggerBody::identifierName($token, $this->clientCharset);
        if ($name === null) {
            $this->reject('expected an identifier');
        }
        ++$this->index;
        return $name;
    }

    /**
     * @param int $lookahead Number of tokens ahead of the cursor
     * @return ?string Keyword or symbol at the requested position
     */
    private function lexeme(int $lookahead = 0): ?string
    {
        $token = $this->tokens[$this->index + $lookahead] ?? null;
        return match ($token?->kind) {
            CustomTriggerTokenKind::Symbol => $token->text,
            CustomTriggerTokenKind::Word => $token->qualified ? null : strtoupper($token->text),
            default => null,
        };
    }

    /**
     * @param string $lexeme Required keyword or symbol
     * @throws DatabaseException Expected lexeme at the current position
     */
    private function expect(string $lexeme): void
    {
        if ($this->lexeme() !== $lexeme) {
            $this->reject('expected ' . $lexeme);
        }
        ++$this->index;
    }

    /**
     * @param string $reason Diagnostic without raw source fragments
     * @param ?int $index Token where the construction began, or null for the cursor
     * @throws DatabaseException First unsupported construction, with a one-based line and byte column
     */
    private function reject(string $reason, ?int $index = null): never
    {
        $offset = $this->tokens[$index ?? $this->index]->start ?? strlen($this->body);
        $prefix = substr($this->body, 0, $offset);
        $lastBreak = strrpos($prefix, "\n");
        $column = $lastBreak === false ? $offset + 1 : $offset - $lastBreak;

        throw new DatabaseException(sprintf(self::UNSUPPORTED, substr_count($prefix, "\n") + 1, $column, $reason));
    }

    /**
     * @param CustomTriggerHeader $header Declared writes, inserts and deletes
     * @return list<string> Exact differences in operation and name order
     */
    private function compare(CustomTriggerHeader $header): array
    {
        $tables = array_keys($this->writes + $header->writes);
        sort($tables, SORT_STRING);
        $problems = [];
        foreach ($tables as $table) {
            array_push($problems, ...self::compareNames(
                $this->writes[$table] ?? [],
                $header->writes[$table] ?? [],
                'body writes %s, but the header does not declare it',
                'header declares a write to %s, but the body does not write it',
                self::displayName((string) $table) . self::DOT,
            ));
        }

        return [
            ...$problems,
            ...self::compareNames(
                $this->inserts,
                $header->inserts,
                'body inserts into %s, but the header does not declare it',
                'header declares inserts into %s, but the body does not insert into it',
            ),
            ...self::compareNames(
                $this->deletes,
                $header->deletes,
                'body deletes from %s, but the header does not declare it',
                'header declares deletes from %s, but the body does not delete from it',
            ),
        ];
    }

    /**
     * @param array<array-key, true> $actual Names recorded during the read
     * @param list<string> $declared Header declarations for this set
     * @param string $undeclared Format for a name only in the body
     * @param string $unwritten Format for a name only in the header
     * @param ?string $prefix Display table and dot for column names
     * @return list<string> Differences in name order
     */
    private static function compareNames(
        array $actual,
        array $declared,
        string $undeclared,
        string $unwritten,
        ?string $prefix = null,
    ): array {
        $declaredSet = array_fill_keys($declared, true);
        $names = array_keys($actual + $declaredSet);
        sort($names, SORT_STRING);
        $problems = [];
        foreach ($names as $name) {
            if (!isset($declaredSet[$name])) {
                $problems[] = sprintf($undeclared, $prefix . self::displayName((string) $name));
            } elseif (!isset($actual[$name])) {
                $problems[] = sprintf($unwritten, $prefix . self::displayName((string) $name));
            }
        }
        return $problems;
    }

    /**
     * @param string $name Decoded database identifier
     * @return string Diagnostic spelling with control bytes escaped
     */
    private static function displayName(string $name): string
    {
        return addcslashes($name, "\\\x00..\x1f\x7f");
    }
}
