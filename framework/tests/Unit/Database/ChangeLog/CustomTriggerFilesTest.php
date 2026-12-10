<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database\ChangeLog;

use Hilos\Database\ChangeLog\CustomTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\DatabaseException;
use Hilos\Database\Schema\PrimaryTableNames;
use Hilos\Tests\Fixtures\TriggerSourceState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercises custom trigger files without a live catalog or database connection. */
final class CustomTriggerFilesTest extends TestCase
{
    private const string MIGRATION_HEADER = "-- valid from migration #179\n";
    private const string CREATE_STATEMENT = <<<'SQL'
CREATE TRIGGER `chat_bot_message_count` AFTER INSERT ON `event_message`
FOR EACH ROW BEGIN
    UPDATE `bot` SET `message_count` = `message_count` + 1 WHERE `id` = NEW.`bot_id`;
END;
SQL;
    private const string BRACKETED_COLUMN_STATEMENT = <<<'SQL'
CREATE TRIGGER `chat_bot_message_count` AFTER INSERT ON `event_message`
FOR EACH ROW BEGIN
    SET @marker = NEW.[status; END; tail];
END;
SQL;
    private const string DROP_STATEMENT = 'DROP TRIGGER IF EXISTS `chat_bot_message_count`;';
    private const string MIXED_CASE_ON_FILE = <<<'SQL'
-- writes bot: message_count
CREATE TRIGGER `chat_bot_message_count` AFTER INSERT ON `Event_Message`
FOR EACH ROW BEGIN
    UPDATE `bot` SET `message_count` = `message_count` + 1 WHERE `id` = NEW.`bot_id`;
END;
SQL;
    private const string MIXED_CASE_TARGETS_FILE = <<<'SQL'
-- writes Audit_Log: note
-- inserts into Queue
-- deletes from Pending
CREATE TRIGGER `chat_message_audit` AFTER UPDATE ON `event_message`
FOR EACH ROW BEGIN
    UPDATE Audit_Log SET note = 'edited' WHERE message_id = NEW.id;
    INSERT INTO Queue (message_id) VALUES (NEW.id);
    DELETE FROM Pending WHERE message_id = NEW.id;
END;
SQL;

    private TriggerSourceState $triggerSource;
    private string $path;

    /** Configures an empty trigger directory for each case. */
    protected function setUp(): void
    {
        $this->triggerSource = new TriggerSourceState();
        $this->path = sys_get_temp_dir() . '/hilos-custom-trigger-files-' . getmypid();
        mkdir($this->path);
        JournalTriggerFiles::setPath($this->path);
    }

    /** Removes this case's trigger files. */
    protected function tearDown(): void
    {
        try {
            foreach (glob($this->path . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->path);
        } finally {
            $this->triggerSource->restore();
        }
    }

    public function testReadsDeclarationsInHeaderOrderAndKeepsTheAfterStatement(): void
    {
        $this->writeFile(
            'chat_bot_message_count.sql',
            "-- writes bot: Message_Count, updated_at\n-- inserts into audit\n-- deletes from pending\n-- writes account: active\n"
            . "-- inserts into activity\n" . self::CREATE_STATEMENT,
        );

        [$file] = CustomTriggerFiles::readAll(180);
        $this->assertSame('chat_bot_message_count', $file->name);
        $this->assertSame(179, $file->migrationIndex);
        $this->assertFalse($file->tombstone);
        $this->assertSame(self::CREATE_STATEMENT, $file->statement);
        $this->assertSame('event_message', $file->table);
        $this->assertSame('AFTER', $file->timing);
        $this->assertSame('INSERT', $file->event);
        $this->assertSame(['bot' => ['Message_Count', 'updated_at'], 'account' => ['active']], $file->header->writes);
        $this->assertSame(['audit', 'activity'], $file->header->inserts);
        $this->assertSame(['pending'], $file->header->deletes);
    }

    public function testPreservesNestedBlocksAndQuotedTextVerbatim(): void
    {
        $statement = <<<'SQL'
CREATE TRIGGER `chat_bot_message_count` AFTER INSERT ON `event_message`
FOR EACH ROW BEGIN
    DECLARE begin INT DEFAULT 1;
    DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN
        SET @marker = 'BEGIN; END; it\'s still a string';
    END;

    IF begin > 0 THEN
        inner_block: bEgIn
            /* END; */ SET @marker = CASE WHEN begin = 1 THEN "END;" ELSE 'it''s a string' END;
            SET @`begin``end` = 1; -- END;
        eNd inner_block;
    ELSE
        # BEGIN; END;
        CASE begin WHEN 0 THEN SET @marker = 'END;'; ELSE BEGIN END; END CASE;
    END IF;
END;
SQL;
        $this->writeFile('chat_bot_message_count.sql', $statement);

        [$file] = CustomTriggerFiles::readAll(179);
        $this->assertSame($statement, $file->statement);
    }

    public function testPreservesNestedBlockAfterCaseWithQualifiedColumn(): void
    {
        $statement = <<<'SQL'
CREATE TRIGGER `chat_bot_message_count` AFTER INSERT ON `event_message`
FOR EACH ROW BEGIN
    IF CASE WHEN NEW.`bot_id` IS NULL THEN 0 ELSE NEW.mod END > 0 THEN
        BEGIN
            SET @marker = 1;
        END;
    END IF;
END;
SQL;
        $this->writeFile('chat_bot_message_count.sql', $statement);

        [$file] = CustomTriggerFiles::readAll(179);
        $this->assertSame($statement, $file->statement);
    }

    public function testPreservesBracketQuotedIdentifiersVerbatim(): void
    {
        $this->writeFile('chat_bot_message_count.sql', self::BRACKETED_COLUMN_STATEMENT);

        [$file] = CustomTriggerFiles::readAll(179);
        $this->assertSame(self::BRACKETED_COLUMN_STATEMENT, $file->statement);
    }

    #[DataProvider('bodiesLeftToInstaller')]
    public function testReadsTheEnvelopeWithoutParsingTheBody(string $statement): void
    {
        $this->writeFile('chat_bot_message_count.sql', $statement);

        [$file] = CustomTriggerFiles::readAll(179);
        $this->assertSame($statement, $file->statement);
    }

    /** @return iterable<string, array{string}> Statements whose envelopes pass without body validation */
    public static function bodiesLeftToInstaller(): iterable
    {
        yield 'additional inert statement' => [self::CREATE_STATEMENT . "\nDO 0;\nEND;"];
        yield 'extra content before a second END' => [self::CREATE_STATEMENT . "\n/* extra content */\nEND;"];
        yield 'extra content after a bracket-quoted identifier' => [self::BRACKETED_COLUMN_STATEMENT . "\n/* extra content */\nEND;"];
        yield 'END inside an unclosed comment' => [substr(self::CREATE_STATEMENT, 0, -4) . "/*\nEND;"];
        yield 'parameter and executable comment' => [substr(self::CREATE_STATEMENT, 0, -4) . "/*!100500 SET @marker = ? */;\nEND;"];
    }

    public function testReadsOnlyCustomSqlEntriesInFilenameOrder(): void
    {
        $statement = "CREATE TRIGGER `%s` %s INSERT ON `widget`\nFOR EACH ROW BEGIN\n    SET @seen_id = NEW.`id`;\nEND;";
        $this->writeFile('z_last.sql', sprintf($statement, 'z_last', 'AFTER'));
        $this->writeFile('_first.sql', sprintf($statement, '_first', 'BEFORE'));
        $this->writeFile('m_removed.sql', 'DROP TRIGGER IF EXISTS `m_removed`;');
        file_put_contents($this->path . '/hilos_cl_bot_after_insert.sql', 'ignored');
        file_put_contents($this->path . '/HiLoS_extra.SQL', 'ignored');
        file_put_contents($this->path . '/README.md', 'ignored');

        $files = CustomTriggerFiles::readAll(179);
        $this->assertSame(['_first', 'm_removed', 'z_last'], array_column($files, 'name'));
        $this->assertSame(['BEFORE', null, 'AFTER'], array_column($files, 'timing'));
        $this->assertTrue($files[1]->tombstone);
        $this->assertSame([], $files[0]->header->writes);
        $this->assertSame([], $files[0]->header->inserts);
        $this->assertSame([], $files[0]->header->deletes);
    }

    public function testReadsTombstoneWithAnEmptyHeader(): void
    {
        $this->writeFile('chat_bot_message_count.sql', self::DROP_STATEMENT);

        [$file] = CustomTriggerFiles::readAll(179);
        $this->assertTrue($file->tombstone);
        $this->assertSame(self::DROP_STATEMENT, $file->statement);
        $this->assertNull($file->table);
        $this->assertNull($file->timing);
        $this->assertNull($file->event);
        $this->assertSame([], $file->header->writes);
        $this->assertSame([], $file->header->inserts);
        $this->assertSame([], $file->header->deletes);
        $this->assertFalse($file->matches([]));
    }

    #[DataProvider('invalidFiles')]
    public function testRefusalNamesTheFileAndExactProblem(string $filename, string $content, string $problem): void
    {
        file_put_contents($this->path . '/' . $filename, $content);

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessageMatches('/\A' . preg_quote("Custom trigger files refused: {$filename}: {$problem}", '/') . '\z/');
        CustomTriggerFiles::readAll(179);
    }

    /** @return iterable<string, array{string, string, string}> Malformed file, raw content and refusal */
    public static function invalidFiles(): iterable
    {
        $filename = 'chat_bot_message_count.sql';
        $content = self::MIGRATION_HEADER . self::CREATE_STATEMENT . "\n";
        $nameProblem = 'the file name must be <trigger name>.sql, the name made of letters, digits and underscores, '
            . 'at most 64 characters, not starting with a digit';
        yield 'upper-case suffix' => ['chat_bot_message_count.SQL', $content, $nameProblem];
        yield 'leading digit' => ['1count.sql', $content, $nameProblem];
        yield 'invalid character' => ['message-count.sql', $content, $nameProblem];
        yield 'name too long' => [str_repeat('a', 65) . '.sql', $content, $nameProblem];

        $formatProblem = 'invalid migration header or file format';
        yield 'leading zero' => [$filename, str_replace('#179', '#0179', $content), $formatProblem];
        yield 'CRLF' => [$filename, str_replace("\n", "\r\n", $content), $formatProblem];
        yield 'no final LF' => [$filename, substr($content, 0, -1), $formatProblem];
        yield 'two final LFs' => [$filename, $content . "\n", $formatProblem];
        yield 'future migration' => [$filename, str_replace('#179', '#180', $content), 'valid-from migration 180 exceeds applied level 179'];
        $overflow = '999999999999999999999999999999';
        yield 'overflow migration' => [
            $filename,
            str_replace('#179', '#' . $overflow, $content),
            "valid-from migration {$overflow} exceeds applied level 179",
        ];

        foreach (['-- a comment', '-- writes bot: first,second', '-- inserts into db.audit', '-- valid from migration #179'] as $line) {
            yield "unknown {$line}" => [
                $filename,
                self::MIGRATION_HEADER . $line . "\n" . self::CREATE_STATEMENT . "\n",
                "unknown header line \"{$line}\"; expected \"-- writes <table>: <column>, …\", "
                    . '"-- inserts into <table>" or "-- deletes from <table>"',
            ];
        }
        foreach ([
            'write table' => ['-- writes bot: message_count', '-- writes bot: updated_at'],
            'write column' => ['-- writes bot: updated_at, updated_at'],
            'write column with different case' => ['-- writes bot: Updated_At, updated_at'],
            'insert table' => ['-- inserts into audit', '-- inserts into audit'],
            'delete table' => ['-- deletes from pending', '-- deletes from pending'],
        ] as $kind => $lines) {
            $line = end($lines);
            yield "duplicate {$kind}" => [
                $filename,
                self::MIGRATION_HEADER . implode("\n", $lines) . "\n" . self::CREATE_STATEMENT . "\n",
                "header line \"{$line}\" repeats a table or a column",
            ];
        }

        $statementProblem = 'expected one statement CREATE TRIGGER `<name>` BEFORE|AFTER INSERT|UPDATE|DELETE ON `<table>` '
            . 'FOR EACH ROW BEGIN … END; or a tombstone DROP TRIGGER IF EXISTS `<name>`;';
        yield 'second statement' => [$filename, $content . self::DROP_STATEMENT . "\n", $statementProblem];
        yield 'different trigger name' => ['custom.sql', $content, 'the statement names trigger chat_bot_message_count, but the file is custom.sql'];
        yield 'declaration on tombstone' => [
            $filename,
            self::MIGRATION_HEADER . "-- inserts into audit\n" . self::DROP_STATEMENT . "\n",
            'a tombstone carries only the migration header',
        ];
    }

    public function testRefusalCollectsProblemsFromTwoFiles(): void
    {
        file_put_contents($this->path . '/a_trigger.sql', "invalid\n");
        file_put_contents($this->path . '/z_trigger.sql', "invalid\n");

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage(
            'Custom trigger files refused: a_trigger.sql: invalid migration header or file format; '
            . 'z_trigger.sql: invalid migration header or file format',
        );
        CustomTriggerFiles::readAll(179);
    }

    public function testReadAllReportsAnAbsentDirectory(): void
    {
        JournalTriggerFiles::setPath($this->path . '/missing');

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Journal trigger directory ' . $this->path . '/missing');
        CustomTriggerFiles::readAll(179);
    }

    public function testMatchesBeforeTriggerCoordinatesAndVerbatimBody(): void
    {
        $body = "BEGIN\n    -- comment in the body\n    SET NEW.`flag` = 1;\nEND";
        $this->writeFile('set_flag.sql', "CREATE TRIGGER `set_flag` BEFORE UPDATE ON `widget`\nFOR EACH ROW {$body};");
        [$file] = CustomTriggerFiles::readAll(179);

        $row = [
            'TRIGGER_NAME' => 'set_flag',
            'EVENT_MANIPULATION' => 'UPDATE',
            'EVENT_OBJECT_TABLE' => 'widget',
            'ACTION_TIMING' => 'BEFORE',
            'ACTION_STATEMENT' => $body,
        ];
        $this->assertTrue($file->matches($row));
        foreach ($row as $key => $value) {
            $changed = $row;
            $changed[$key] = $value . ' ';
            $this->assertFalse($file->matches($changed), $key);
        }
        $row['DEFINER'] = 'server_user@localhost';
        $this->assertTrue($file->matches($row));
    }

    public function testRefusesAnOnTableNamedInAnotherLetterCaseWhenTheServerFoldsNames(): void
    {
        $this->writeFile('chat_bot_message_count.sql', self::MIXED_CASE_ON_FILE);
        [$file] = CustomTriggerFiles::readAll(179);

        $this->assertSame(
            ['the ON table Event_Message is named event_message in the database: write it as event_message'],
            $file->spellingProblems(PrimaryTableNames::index(['event_message', 'bot'], true), true),
        );
    }

    public function testRefusesEachHeaderTableNamedInAnotherLetterCaseWhenTheServerFoldsNames(): void
    {
        $this->writeFile('chat_message_audit.sql', self::MIXED_CASE_TARGETS_FILE);
        [$file] = CustomTriggerFiles::readAll(179);

        $this->assertSame([
            'the header names Audit_Log, which is audit_log in the database: write it as audit_log',
            'the header names Queue, which is queue in the database: write it as queue',
            'the header names Pending, which is pending in the database: write it as pending',
        ], $file->spellingProblems(PrimaryTableNames::index(['event_message', 'audit_log', 'queue', 'pending'], true), true));
    }

    public function testAcceptsTablesNamedAsInTheDatabaseWhenTheServerFoldsNames(): void
    {
        $this->writeFile(
            'chat_bot_message_count.sql',
            "-- writes audit_log: note\n-- inserts into Queue\n-- deletes from pending\n" . self::CREATE_STATEMENT,
        );
        [$file] = CustomTriggerFiles::readAll(179);

        $this->assertSame([], $file->spellingProblems(PrimaryTableNames::index(['event_message', 'audit_log', 'Queue', 'pending'], true), true));
    }

    public function testLeavesTablesNamedInAnotherLetterCaseToTheOtherChecksWithoutFolding(): void
    {
        $this->writeFile('chat_bot_message_count.sql', self::MIXED_CASE_ON_FILE);
        $this->writeFile('chat_message_audit.sql', self::MIXED_CASE_TARGETS_FILE);
        $live = PrimaryTableNames::index(['event_message', 'bot', 'audit_log', 'queue', 'pending'], false);

        [$onFile, $targetsFile] = CustomTriggerFiles::readAll(179);
        $this->assertSame([], $onFile->spellingProblems($live, false));
        $this->assertSame([], $targetsFile->spellingProblems($live, false));
    }

    public function testNoJournalAllowsAbsentDirectory(): void
    {
        JournalTriggerFiles::setPath($this->path . '/missing');

        CustomTriggerFiles::refuseWithoutJournal();
        $this->expectNotToPerformAssertions();
    }

    public function testNoJournalRefusesAVisibleDirectoryEntryWithAnUnavailableTarget(): void
    {
        $directory = $this->path . '/Triggers';
        symlink($this->path . '/unavailable/Triggers', $directory);
        JournalTriggerFiles::setPath($directory);

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Journal trigger directory ' . $directory);
        CustomTriggerFiles::refuseWithoutJournal();
    }

    public function testNoJournalAllowsOnlyServiceFilesAndNonSqlEntries(): void
    {
        file_put_contents($this->path . '/hilos_cl_bot_after_insert.sql', 'service');
        file_put_contents($this->path . '/README.md', 'ignored');

        CustomTriggerFiles::refuseWithoutJournal();
        $this->expectNotToPerformAssertions();
    }

    public function testNoJournalNamesAllNonServiceSqlEntries(): void
    {
        file_put_contents($this->path . '/hilos_cl_bot_after_insert.sql', 'service');
        $this->writeFile('chat_bot_message_count.sql', self::DROP_STATEMENT);
        file_put_contents($this->path . '/hilos_cl_bot_after_update.SQL', 'not a canonical service filename');

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Custom trigger files need the change log: chat_bot_message_count.sql, hilos_cl_bot_after_update.SQL');
        CustomTriggerFiles::refuseWithoutJournal();
    }

    /**
     * @param string $filename Name within the configured trigger directory
     * @param string $content Declarations and statement without the migration line or final newline
     */
    private function writeFile(string $filename, string $content): void
    {
        file_put_contents($this->path . '/' . $filename, self::MIGRATION_HEADER . $content . "\n");
    }
}
