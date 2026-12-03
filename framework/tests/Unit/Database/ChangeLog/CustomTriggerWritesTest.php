<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database\ChangeLog;

use Hilos\Database\ChangeLog\CustomTriggerHeader;
use Hilos\Database\ChangeLog\CustomTriggerWrites;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Checks the SQL subset and declaration comparison without executing trigger SQL. */
final class CustomTriggerWritesTest extends TestCase
{
    public function testAcceptsAnUpdateWithSeveralExactlyDeclaredColumns(): void
    {
        $body = <<<'SQL'
BEGIN
    uPdAtE project.chat
    SET chat.message_count = `message_count` + 1,
        Score = (Score + NEW.boost) DIV 2
    WHERE id = NEW.chat_id AND (active <> FALSE OR deleted_at IS NULL);
END;
SQL;

        self::assertSame([], self::problems($body, new CustomTriggerHeader(['chat' => ['Score', 'message_count']], [], [])));
    }

    /** Uses the catalog spelling when the session resolves the DML target without regard to case. */
    public function testResolvesMixedCaseUpdateToTheCatalogTable(): void
    {
        $body = 'BEGIN UPDATE Stock SET quantity = quantity + 1; END;';
        $header = new CustomTriggerHeader(['stock' => ['quantity']], [], []);

        self::assertSame([], self::problems($body, $header, foldTableNames: true));
        self::assertSame(
            ['unsupported custom trigger body at body line 1, column 14: Stock is not a primary-schema base table'],
            self::problems($body, $header),
        );
    }

    /** Resolves a primary schema and table qualifiers in the same mode as the target. */
    public function testResolvesMixedCaseSchemaAndColumnQualifiers(): void
    {
        $body = <<<'SQL'
BEGIN
    UPDATE Project.STOCKROLLUP
    SET STOCKROLLUP.Quantity = STOCKROLLUP.Quantity + 1
    WHERE Project.STOCKROLLUP.Quantity > 0;
END;
SQL;

        self::assertSame([], self::problems(
            $body,
            new CustomTriggerHeader(['StockRollup' => ['Quantity']], [], []),
            foldTableNames: true,
        ));
        self::assertSame([
            'body writes StockRollup.Quantity, but the header does not declare it',
            'header declares a write to StockRollup.quantity, but the body does not write it',
        ], self::problems(
            $body,
            new CustomTriggerHeader(['StockRollup' => ['quantity']], [], []),
            foldTableNames: true,
        ));
    }

    /** Reads scalar range bounds and the rest of the WHERE condition. */
    public function testReadsBetweenWithScalarBoundsAndLogicalOperators(): void
    {
        $body = <<<'SQL'
BEGIN
    UPDATE stock SET quantity = quantity + 1 WHERE quantity BETWEEN 1 AND 10;
    UPDATE stock SET quantity = quantity + 1
    WHERE quantity BETWEEN (NEW.boost - 1) AND NEW.boost + 1 AND reserved = FALSE;
END;
SQL;

        self::assertSame([], self::problems($body, new CustomTriggerHeader(['stock' => ['quantity']], [], [])));
    }

    public function testReadsNotBetweenWithScalarBoundsAndLogicalOperators(): void
    {
        $body = <<<'SQL'
BEGIN
    UPDATE stock SET quantity = quantity + 1
    WHERE quantity NOT BETWEEN (NEW.boost - 1) AND NEW.boost + 1 AND NOT (reserved = TRUE);
END;
SQL;

        self::assertSame([], self::problems($body, new CustomTriggerHeader(['stock' => ['quantity']], [], [])));
    }

    /** Reads fields from both rows of an Oracle UPDATE trigger. */
    public function testReadsOracleRowReferences(): void
    {
        $body = 'BEGIN DO :NEW.quantity - :OLD."quantity"; END;';

        self::assertSame([], self::problems($body, new CustomTriggerHeader([], [], []), event: 'UPDATE', sqlMode: 'ORACLE,ANSI_QUOTES'));
    }

    public function testCountsSetNewUnderTheResolvedSubjectTable(): void
    {
        $body = <<<'SQL'
BEGIN
    DECLARE label TEXT DEFAULT 'unknown';
    SET NEW."Label" = CASE
        WHEN NEW."Label" IS NOT NULL THEN NEW."Label"
        WHEN OLD."Label" IS NOT NULL THEN OLD."Label"
        ELSE label
    END;
    SET NEW.`Total` = OLD.`Total` + (NEW.quantity - OLD.quantity);
END;
SQL;

        self::assertSame([], self::problems(
            $body,
            new CustomTriggerHeader(['message' => ['Total', 'Label']], [], []),
            timing: 'BEFORE',
            event: 'UPDATE',
            sqlMode: 'ANSI_QUOTES',
        ));
    }

    public function testCountsInsertAndDeleteWithoutClaimingInsertedColumns(): void
    {
        $body = <<<'SQL'
BEGIN
    INSERT INTO audit (chat_id, label)
    VALUES (NEW.chat_id, 'it''s ready'), (NEW.chat_id + 1, 'queued');
    DELETE FROM queue;
END;
SQL;

        self::assertSame([], self::problems($body, new CustomTriggerHeader([], ['audit'], ['queue'])));
    }

    public function testUnitesNestedBranchesAndRepeatedWrites(): void
    {
        $body = <<<'SQL'
BEGIN
    DECLARE delta INT DEFAULT NEW.boost - OLD.boost;
    IF delta > 0 THEN
        BEGIN
            DECLARE step INT DEFAULT delta;
            UPDATE chat SET Score = Score + step;
            UPDATE chat SET Score = Score + 1;
        END;
    ELSEIF delta < 0 THEN
        UPDATE chat SET Score = Score + delta, message_count = message_count - 1;
    ELSE
        DELETE FROM queue WHERE chat_id <=> NEW.chat_id;
    END IF;
END;
SQL;

        self::assertSame([], self::problems($body, new CustomTriggerHeader(
            ['chat' => ['Score', 'message_count']],
            [],
            ['queue'],
        ), event: 'UPDATE'));
    }

    public function testReadsLocalAssignmentsAndDoWithoutRecordingWrites(): void
    {
        $body = <<<'SQL'
BEGIN
    DECLARE quantity INT DEFAULT +1;
    DECLARE note TEXT;
    SET note = _utf8mb4'ready' ' to send';
    SET QUANTITY = -(NEW.boost % 3);
    DO NOT (quantity >= 0 XOR note = N'pending'), DATE '2026-11-30', \N;
END;
SQL;

        self::assertSame([], self::problems($body, new CustomTriggerHeader([], [], [])));
    }

    public function testReportsAllDifferencesInOperationAndExactNameOrder(): void
    {
        $body = <<<'SQL'
BEGIN
    DELETE FROM queue WHERE id = NEW.chat_id;
    INSERT INTO queue (id) VALUES (NEW.chat_id);
    UPDATE chat SET message_count = 1, Score = 1;
END;
SQL;
        $header = new CustomTriggerHeader(
            ['chat' => ['score', 'message_count'], 'audit' => ['label']],
            ['audit'],
            ['audit'],
        );

        self::assertSame([
            'header declares a write to audit.label, but the body does not write it',
            'body writes chat.Score, but the header does not declare it',
            'header declares a write to chat.score, but the body does not write it',
            'header declares inserts into audit, but the body does not insert into it',
            'body inserts into queue, but the header does not declare it',
            'header declares deletes from audit, but the body does not delete from it',
            'body deletes from queue, but the header does not declare it',
        ], self::problems($body, $header));
    }

    public function testReportsFirstUnsupportedStatementWithoutComparingTheHeader(): void
    {
        $body = <<<'SQL'
BEGIN
    UPDATE chat SET Score = 1;
    /* Notify the project after recording the score. */
    call notify_chat(NEW.chat_id);
    DO ABS(2);
END;
SQL;

        self::assertSame(
            ['unsupported custom trigger body at body line 4, column 5: CALL is not supported'],
            self::problems($body, new CustomTriggerHeader([], [], [])),
        );
    }

    /**
     * @param string $statement SQL written for a trigger
     * @param string $diagnostic Expected position and reason
     * @param string $sqlMode Installation SQL mode for the example
     */
    #[DataProvider('unsupportedStatements')]
    public function testRefusesUnsupportedTargetsAndValues(string $statement, string $diagnostic, string $sqlMode = ''): void
    {
        self::assertSame(
            ['unsupported custom trigger body at body line 2, column ' . $diagnostic],
            self::problems("BEGIN\n    " . $statement . "\nEND;", new CustomTriggerHeader([], [], []), sqlMode: $sqlMode),
        );
    }

    /** @return iterable<string, array{string, string, 2?: string}> Statements, first refusals and optional modes */
    public static function unsupportedStatements(): iterable
    {
        yield 'view target' => ['UPDATE chat_summary SET total = 1;', '12: chat_summary is not a primary-schema base table'];
        yield 'another schema' => ['DELETE FROM archive.queue WHERE id = 1;', '17: archive.queue is not a primary-schema base table'];
        yield 'value function' => ['UPDATE chat SET Score = ABS(NEW.boost);', '29: function calls are not supported'];
        yield 'implicit function' => ['UPDATE chat SET updated_at = CURRENT_TIMESTAMP;', '34: function calls are not supported'];
        yield 'oracle row counter' => ['UPDATE chat SET Score = SQL%ROWCOUNT;', '32: cursor attributes are not supported', 'ORACLE'];
        yield 'Oracle OLD in an insert trigger' => ['DO :OLD.quantity;', '8: the row reference is unavailable for this trigger event', 'ORACLE'];
        yield 'function in a lower bound' => ['DO NEW.quantity BETWEEN ABS(1) AND 10;', '29: function calls are not supported'];
        yield 'function in an upper bound' => ['DO NEW.quantity BETWEEN 1 AND ABS(10);', '35: function calls are not supported'];
        yield 'function after a range comparison' => ['DO NEW.quantity BETWEEN 1 AND 10 AND ABS(10) > 0;', '42: function calls are not supported'];
        yield 'recount subquery' => ['UPDATE chat SET Score = (SELECT 1);', '30: subqueries are not supported'];
        yield 'session variable' => ['SET @note = 1;', '9: expected an identifier'];
        yield 'insert with duplicate handling' => ['INSERT INTO queue (id) VALUES (1) ON DUPLICATE KEY UPDATE id = 1;', '39: expected ;'];
        yield 'ordered update' => ['UPDATE chat SET Score = 1 WHERE id = 2 ORDER BY id;', '44: expected ;'];
        yield 'new row after insert' => ['SET NEW.Score = 1;', '9: SET NEW is only supported in BEFORE INSERT or BEFORE UPDATE'];
    }

    /**
     * @param string $body Complete body fixture
     * @param CustomTriggerHeader $header Declarations for the fixture
     * @param string $timing Trigger timing
     * @param string $event Trigger event
     * @param string $sqlMode Installation SQL mode
     * @param bool $foldTableNames Whether the session folds schema and table names
     * @return list<string> Body and declaration problems
     */
    private static function problems(
        string $body,
        CustomTriggerHeader $header,
        string $timing = 'AFTER',
        string $event = 'INSERT',
        string $sqlMode = '',
        bool $foldTableNames = false,
    ): array {
        $tableNames = ['message', 'chat', 'audit', 'queue', 'stock', 'StockRollup'];
        $baseTables = array_combine($tableNames, $tableNames);
        $checked = CustomTriggerWrites::check(
            $body,
            $header,
            'message',
            $timing,
            $event,
            'project',
            $foldTableNames ? array_change_key_case($baseTables) : $baseTables,
            $foldTableNames,
            $sqlMode,
            'utf8mb4',
        );
        return is_array($checked) ? $checked : [];
    }
}
