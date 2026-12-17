<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Tests\Fixtures\CustomTriggerRefusalAssertions;
use Demo\Chat\Tests\Fixtures\LightweightTriggerRefusalFixture;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Tests\Fixtures\FixtureCleanup;
use PHPUnit\Framework\Attributes\DataProvider;

/** Exercises live MariaDB preflight refusals for custom trigger bodies and files on a lightweight schema pair. */
final class JournalTriggerRefusalIntegrationTest extends IntegrationTestCase
{
    private ?LightweightTriggerRefusalFixture $fixture = null;

    /** Prepares an isolated lightweight primary/journal pair and generated trigger files. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = new LightweightTriggerRefusalFixture();
        $this->fixture->open($this->rootPassword());
    }

    /** Releases the lightweight schema pair, temporary files, and process state. */
    protected function tearDown(): void
    {
        FixtureCleanup::run(
            fn () => $this->fixture?->close(),
            fn () => parent::tearDown(),
        );
    }

    /**
     * Checks every active file before any DDL, even if only its declarations changed.
     *
     * @param list<string> $declarations File header describing the direct writes
     * @param string $statements Statements inside the compound body, already indented
     * @param string $reason Exact report for the inconsistent or unsupported body
     */
    #[DataProvider('customBodyRefusals')]
    public function testCustomBodyRefusesBeforeAnyDdl(array $declarations, string $statements, string $reason): void
    {
        $this->fixture->createCustomWriteTables();
        $this->fixture->writeCustomTrigger(
            'custom_probe',
            'BEFORE',
            "BEGIN\n    DO 0;\nEND",
            LightweightTriggerRefusalFixture::PROBE_TABLE,
        );
        JournalTriggerInstaller::apply();
        Database::sql('DROP TRIGGER `' . $this->fixture->firstPlanTriggerName() . '`');
        $this->fixture->writeCustomTrigger(
            'custom_probe',
            'BEFORE',
            "BEGIN\n{$statements}\nEND",
            LightweightTriggerRefusalFixture::PROBE_TABLE,
            $declarations,
        );
        $catalog = LightweightTriggerRefusalFixture::catalog();
        $before = LightweightTriggerRefusalFixture::ddlCounts();

        try {
            JournalTriggerInstaller::apply();
            $this->fail('An inconsistent or unsupported body must refuse before the first trigger DDL');
        } catch (DatabaseException $e) {
            $this->assertSame(
                "Trigger preflight failed: Custom trigger files refused: custom_probe.sql: {$reason}",
                $e->getMessage(),
            );
        }
        $this->assertSame($before, LightweightTriggerRefusalFixture::ddlCounts());
        $this->assertSame($catalog, LightweightTriggerRefusalFixture::catalog());
    }

    /** @return iterable<string, array{list<string>, string, string}> Header, body statements and exact refusal */
    public static function customBodyRefusals(): iterable
    {
        $subject = LightweightTriggerRefusalFixture::PROBE_TABLE;
        $target = LightweightTriggerRefusalFixture::WRITE_TARGET;
        yield 'undeclared column' => [
            ["-- writes {$subject}: value"],
            '    SET NEW.value = 1, NEW.note = 2;',
            "body writes {$subject}.note, but the header does not declare it",
        ];
        yield 'undeclared table' => [
            ["-- writes {$subject}: value"],
            "    SET NEW.value = 1;\n    UPDATE `{$target}` SET value = 1 WHERE id = NEW.id;",
            "body writes {$target}.value, but the header does not declare it",
        ];
        yield 'undeclared insert' => [
            [],
            "    INSERT INTO `{$target}` (id, value) VALUES (NEW.id, 1);",
            "body inserts into {$target}, but the header does not declare it",
        ];
        yield 'undeclared delete' => [
            [],
            "    DELETE FROM `{$target}` WHERE id = NEW.id;",
            "body deletes from {$target}, but the header does not declare it",
        ];
        yield 'unused declarations on an installed body' => [
            ["-- deletes from {$target}", "-- writes {$subject}: value, note", "-- inserts into {$target}"],
            '    DO 0;',
            "header declares a write to {$subject}.note, but the body does not write it, "
            . "header declares a write to {$subject}.value, but the body does not write it, "
            . "header declares inserts into {$target}, but the body does not insert into it, "
            . "header declares deletes from {$target}, but the body does not delete from it",
        ];
        yield 'unsupported procedure call' => [
            [],
            '    CALL refresh_probe();',
            'unsupported custom trigger body at body line 2, column 5: CALL is not supported',
        ];
    }

    /**
     * Rejects an invalid custom file before even repairing a missing service trigger.
     *
     * @param string $filename Invalid trigger filename
     * @param string $content Trigger file with a single preflight error
     * @param string $reason Expected reason in the refusal
     * @param ?string $clientCharset Client character set for a file containing multibyte characters
     * @param ?string $sqlMode Primary session mode for a mode-dependent refusal
     * @param bool $checkPlan Whether to compare the exact journal refusal with generation
     */
    #[DataProvider('customFileRefusals')]
    public function testInvalidCustomFilesRefuseBeforeAnyDdl(
        string $filename,
        string $content,
        string $reason,
        ?string $clientCharset = null,
        ?string $sqlMode = null,
        bool $checkPlan = false,
    ): void {
        CustomTriggerRefusalAssertions::assertInvalidCustomFileRefusesBeforeAnyDdl(
            $this->fixture->triggerPath(),
            $this->fixture->firstPlanTriggerName(),
            $filename,
            $content,
            $reason,
            $clientCharset,
            $sqlMode,
            $checkPlan,
        );
    }

    /** @return iterable<string, array{string, string, string, 3?: ?string, 4?: ?string, 5?: bool}> Files and expected refusals */
    public static function customFileRefusals(): iterable
    {
        $valid = <<<'SQL'
            -- valid from migration #0
            CREATE TRIGGER `custom_probe` AFTER INSERT ON `hilos_setting`
            FOR EACH ROW BEGIN
                SET @custom_probe = 1;
            END;
            SQL;
        yield 'reserved prefix' => [
            'Hilos_probe.sql', str_replace('`custom_probe`', '`Hilos_probe`', $valid), 'must not start with hilos',
        ];
        yield 'unknown header' => [
            'custom_probe.sql', str_replace('CREATE TRIGGER', "-- unknown declaration\nCREATE TRIGGER", $valid), 'unknown header line',
        ];
        yield 'name mismatch' => ['other_probe.sql', $valid, 'the statement names trigger custom_probe'];
        yield 'wrong statement form' => [
            'custom_probe.sql', str_replace('CREATE TRIGGER', 'CREATE OR REPLACE TRIGGER', $valid), 'expected one statement CREATE TRIGGER',
        ];
        yield 'single block with invalid SQL syntax' => [
            'custom_probe.sql', str_replace('= 1;', '= ;', $valid), 'MariaDB did not accept the statement',
        ];
        yield 'additional inert statement' => [
            'custom_probe.sql', $valid . "\nDO 0;\nEND;", 'MariaDB did not accept the statement',
        ];
        yield 'extra content before a second END' => [
            'custom_probe.sql', $valid . "\n/* extra content */\nEND;", 'MariaDB did not accept the statement',
        ];
        yield 'extra content after a bracket-quoted identifier' => [
            'custom_probe.sql',
            str_replace('= 1;', '= NEW.[key];', $valid) . "\n/* extra content */\nEND;",
            'MariaDB did not accept the statement',
            null,
            'MSSQL',
        ];
        yield 'END inside an unclosed comment' => [
            'custom_probe.sql', substr($valid, 0, -4) . "/*\nEND;", 'MariaDB did not accept the statement',
        ];
        $modeDependentFile = <<<'SQL'
            -- valid from migration #0
            CREATE TRIGGER `custom_probe` AFTER INSERT ON `hilos_setting`
            FOR EACH ROW BEGIN
                SET @marker = 'inert\'; END;
            BEGIN NOT ATOMIC
                -- ';
                SET @marker = 1;
            END;
            SQL;
        yield 'escaped apostrophe with backslash escapes' => [
            'custom_probe.sql', $modeDependentFile, 'the MariaDB catalog rewrites this string literal', null, '',
        ];
        yield 'statement boundary with literal backslashes' => [
            'custom_probe.sql', $modeDependentFile, 'MariaDB did not accept the statement', null, 'NO_BACKSLASH_ESCAPES',
        ];
        $commentProblem = 'executable comments /*! … */ and /*M! … */ are not allowed in a custom trigger; write the code as plain SQL';
        yield 'executable comment' => [
            'custom_probe.sql', str_replace('SET @custom_probe = 1;', '/*!100500 SET @custom_probe = 1 */;', $valid), $commentProblem,
        ];
        yield 'MariaDB executable comment' => [
            'custom_probe.sql', str_replace('SET @custom_probe = 1;', '/*M!100500 SET @custom_probe = 1 */;', $valid), $commentProblem,
        ];
        yield 'unbound parameter' => [
            'custom_probe.sql', str_replace('= 1;', '= ?;', $valid), 'parameter markers',
        ];
        yield 'unbound Oracle parameter' => [
            'custom_probe.sql', str_replace('SET @custom_probe = 1;', 'DO :message_count;', $valid), 'parameter markers', null, 'ORACLE',
        ];
        yield 'parameter after a multibyte character ending in a backslash byte' => [
            'custom_probe.sql',
            str_replace('= 1;', "= '\x83\x5c';\n    DO ?;\n    -- '", $valid),
            'parameter markers',
            'sjis',
        ];
        yield 'escaped double quote' => [
            'custom_probe.sql', str_replace('= 1;', '= "a\"b";', $valid), 'catalog rewrites backslash-escaped double quotes',
        ];
        yield 'double quote escaped in a single-quoted string' => [
            'custom_probe.sql', str_replace('= 1;', "= 'a\\\"b';", $valid), 'catalog rewrites backslash-escaped double quotes',
        ];
        yield 'backslash pair in a single-quoted string' => [
            'custom_probe.sql', str_replace('= 1;', "= 'a\\\\b';", $valid), 'catalog rewrites escaped backslash pairs in string literals',
        ];
        yield 'backslash pair in a double-quoted string' => [
            'custom_probe.sql', str_replace('= 1;', '= "a\\\\\\\\b";', $valid), 'catalog rewrites escaped backslash pairs in string literals',
        ];
        yield 'missing subject table' => [
            'custom_probe.sql',
            str_replace('ON `hilos_setting`', 'ON `missing_subject`', $valid),
            'missing_subject is not a primary-schema base table',
        ];
        yield 'future migration' => [
            'custom_probe.sql', str_replace('migration #0', 'migration #999999', $valid), 'exceeds applied level',
        ];
    }
}
