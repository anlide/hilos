<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Hilos\Backup\Anonymization\LiveTableSchema;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\CustomTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerColumnTypes;
use Hilos\Database\ChangeLog\ChangeLogPartitions;
use Hilos\Database\ChangeLog\JournalTriggerFile;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerGenerator;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\ChangeLog\JournalTriggerRenderer;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\Migration;
use Hilos\Database\MigrationClaim;
use Hilos\Database\MigrationClaimHolder;
use Hilos\Database\PhpType;
use Hilos\Database\Schema\JournalColumnMode;
use Hilos\Database\Schema\JournalColumnPlacement;
use Hilos\Hilos as HilosFacade;
use mysqli;
use PHPUnit\Framework\Attributes\DataProvider;

/** Exercises complete preflight and reconciliation against the live MariaDB catalog. */
final class JournalTriggerStartupIntegrationTest extends IntegrationTestCase
{
    private const string PROBE_TABLE = 'hilos_trigger_startup_probe';
    private const string WRITE_TARGET = 'hilos_trigger_startup_target';

    private const array JOURNAL_CLEANUP_ORDER = [
        'hilos_change_log_value', 'hilos_change_log_change', 'hilos_change_log',
        'hilos_change_log_receipt', 'hilos_change_log_field', 'hilos_change_log_table',
    ];

    private string $path;

    private ?DbContext $originalContext;

    private ?int $fixtureMigration = null;

    /** @var array<string, int> Journal row ids before the case */
    private array $journalBaseline = [];

    /** @var list<JournalTriggerFile> */
    private array $plan;

    /** @var list<array<string, mixed>> Original trigger metadata restored after each case */
    private array $original;

    /** Prepares isolated source files and remembers the database's original trigger set. */
    protected function setUp(): void
    {
        parent::setUp();
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Migration::setMigrationListPath(dirname(__DIR__, 2) . '/backend/Database/Migration');
        Migration::setMigrationName('Schema');
        $this->path = sys_get_temp_dir() . '/hilos-trigger-startup-' . getmypid();
        mkdir($this->path);
        JournalTriggerFiles::setPath($this->path);
        $this->plan = JournalTriggerGenerator::plan();
        JournalTriggerFiles::write($this->plan);
        $this->original = self::catalog();
        $this->originalContext = HilosFacade::$db;
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (self::JOURNAL_CLEANUP_ORDER as $table) {
            Database::sql('SELECT COALESCE(MAX(`id`), 0) AS `id` FROM ' . $database . '.`' . $table . '`');
            $this->journalBaseline[$table] = (int)Database::field('id');
        }
        self::dropTriggers();
    }

    /** Restores the original catalog so another integration class sees the same stand. */
    protected function tearDown(): void
    {
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        self::dropTriggers();
        Database::sql('DROP TABLE IF EXISTS `' . self::WRITE_TARGET . '`');
        Database::sql('DROP TABLE IF EXISTS `' . self::PROBE_TABLE . '`');
        if ($this->fixtureMigration !== null) {
            Database::sql('DELETE FROM `migration` WHERE `index` = ?', [$this->fixtureMigration]);
        }
        HilosFacade::$db = $this->originalContext;
        Migration::setMigrationListPath(dirname(__DIR__, 2) . '/backend/Database/Migration');
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (self::JOURNAL_CLEANUP_ORDER as $table) {
            Database::sql('DELETE FROM ' . $database . '.`' . $table . '` WHERE `id` > ?', [$this->journalBaseline[$table]]);
        }
        foreach ($this->original as $row) {
            Database::sql('CREATE TRIGGER `' . $row['TRIGGER_NAME'] . '` ' . $row['ACTION_TIMING']
                . ' ' . $row['EVENT_MANIPULATION'] . ' ON `' . $row['EVENT_OBJECT_TABLE']
                . '` FOR EACH ROW ' . $row['ACTION_STATEMENT']);
        }
        foreach (glob($this->path . '/Schema/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->path . '/Schema')) {
            rmdir($this->path . '/Schema');
        }
        foreach (glob($this->path . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->path);
        JournalTriggerFiles::setPath(dirname(__DIR__, 2) . '/backend/Database/Migration/Triggers');
        parent::tearDown();
    }

    public function testInstallsProjectFilesAndRepeatsWithoutAnyTriggerDdl(): void
    {
        // Keep the committed files, including their older headers, under the actual preflight.
        foreach (glob(dirname(__DIR__, 2) . '/backend/Database/Migration/Triggers/*.sql') ?: [] as $file) {
            copy($file, $this->path . '/' . basename($file));
        }
        JournalTriggerInstaller::apply();
        $this->assertCount(18, self::catalog());
        $before = self::ddlCounts();
        JournalTriggerInstaller::apply();
        $this->assertSame($before, self::ddlCounts(), 'A repeated start must execute no trigger DDL');
        $this->assertCanonical();
    }

    /** Installs both custom timings beside the service triggers and preserves the file body byte for byte. */
    public function testInstallsCustomTriggersAndRepeatsWithoutDdl(): void
    {
        $beforeBody = <<<'SQL'
            BEGIN
                -- This comment and the spacing are part of the installed body.
                /* /*! and ? are part of this ordinary comment. */
                DO   '/*! /*M! ?';
            END
            SQL;
        $afterBody = "BEGIN\n    DO 1;\nEND";
        $this->writeCustomTrigger('custom_before_setting_insert', 'BEFORE', $beforeBody);
        $this->writeCustomTrigger('custom_after_setting_insert', 'AFTER', $afterBody);

        JournalTriggerInstaller::apply();
        $before = self::ddlCounts();
        JournalTriggerInstaller::apply();

        $this->assertSame($before, self::ddlCounts(), 'A repeated start must execute no trigger DDL');
        $this->assertCanonical([
            'custom_before_setting_insert' => ['timing' => 'BEFORE', 'body' => $beforeBody],
            'custom_after_setting_insert' => ['timing' => 'AFTER', 'body' => $afterBody],
        ]);
    }

    /** Installs a qualified direct write and matching declarations for all three operation sets. */
    public function testInstallsExactCustomTriggerDeclarationsAndRepeatsWithoutDdl(): void
    {
        $schema = Database::sql('SELECT DATABASE() AS schema_name')->field('schema_name');
        $body = <<<SQL
            BEGIN
                SET NEW.value = 'Fixture setting';
                UPDATE `{$schema}`.`bot` SET name = NEW.value WHERE id = NEW.id;
                INSERT INTO `bot` (id, name) VALUES (NEW.id + 1, NEW.value);
                DELETE FROM `bot` WHERE id = NEW.id;
            END
            SQL;
        $this->writeCustomTrigger('custom_probe', 'BEFORE', $body, declarations: [
            '-- writes hilos_setting: value',
            '-- writes bot: name',
            '-- inserts into bot',
            '-- deletes from bot',
        ]);

        JournalTriggerInstaller::apply();
        $catalog = self::catalog();
        $rows = array_column($catalog, null, 'TRIGGER_NAME');
        $this->assertCount(count($this->plan) + 1, $rows);
        $this->assertSame('hilos_setting', $rows['custom_probe']['EVENT_OBJECT_TABLE']);
        $this->assertSame('BEFORE', $rows['custom_probe']['ACTION_TIMING']);
        $this->assertSame($body, $rows['custom_probe']['ACTION_STATEMENT']);

        $before = self::ddlCounts();
        JournalTriggerInstaller::apply();
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());
    }

    /** Recreates an unchanged body once for each change to its stored installation context. */
    public function testRecreatesCustomTriggerWhenItsInstallationContextChanges(): void
    {
        $mode = Database::sql('SELECT @@SESSION.sql_mode AS mode')->field('mode');
        $charset = Database::sql('SELECT @@SESSION.character_set_client AS charset')->field('charset');
        $body = "BEGIN\n    DO 1;\nEND";
        $this->writeCustomTrigger('custom_probe', 'AFTER', $body);

        try {
            Database::sql("SET SESSION sql_mode = '', character_set_client = 'utf8mb4'");
            JournalTriggerInstaller::apply();
            $catalog = array_column(self::catalog(), null, 'TRIGGER_NAME');
            $this->assertSame('', $catalog['custom_probe']['SQL_MODE']);
            $this->assertSame('utf8mb4', $catalog['custom_probe']['CHARACTER_SET_CLIENT']);
            $before = self::ddlCounts();

            Database::sql("SET SESSION sql_mode = 'NO_BACKSLASH_ESCAPES'");
            JournalTriggerInstaller::apply();
            $catalog['custom_probe']['SQL_MODE'] = 'NO_BACKSLASH_ESCAPES';
            $this->assertSame($catalog, array_column(self::catalog(), null, 'TRIGGER_NAME'));
            $afterMode = self::ddlCounts();
            $this->assertSame([
                'Com_create_trigger' => $before['Com_create_trigger'] + 1,
                'Com_drop_trigger' => $before['Com_drop_trigger'] + 1,
            ], $afterMode);
            JournalTriggerInstaller::apply();
            $this->assertSame($afterMode, self::ddlCounts());

            Database::sql("SET SESSION character_set_client = 'latin1'");
            JournalTriggerInstaller::apply();
            $catalog['custom_probe']['CHARACTER_SET_CLIENT'] = 'latin1';
            $this->assertSame($catalog, array_column(self::catalog(), null, 'TRIGGER_NAME'));
            $afterCharset = self::ddlCounts();
            $this->assertSame([
                'Com_create_trigger' => $afterMode['Com_create_trigger'] + 1,
                'Com_drop_trigger' => $afterMode['Com_drop_trigger'] + 1,
            ], $afterCharset);
            JournalTriggerInstaller::apply();
            $this->assertSame($afterCharset, self::ddlCounts());
        } finally {
            Database::sql('SET SESSION sql_mode = ?, character_set_client = ?', [$mode, $charset]);
        }
    }

    public function testCustomWritesKeepTheEntireServicePlanByteIdentical(): void
    {
        $beforeBody = <<<'SQL'
            BEGIN
                UPDATE `bot` SET `name` = 'Fixture bot' WHERE `id` = 0;
            END
            SQL;
        $afterBody = <<<'SQL'
            BEGIN
                UPDATE `hilos_user` SET `name` = 'Fixture user' WHERE `id` = 0;
            END
            SQL;
        $this->writeCustomTrigger('name_bot', 'BEFORE', $beforeBody, declarations: ['-- writes bot: name']);
        $this->writeCustomTrigger('name_user', 'AFTER', $afterBody, declarations: ['-- writes hilos_user: name']);

        $plan = JournalTriggerGenerator::plan();
        $content = static fn(JournalTriggerFile $file): string => $file->content();
        $this->assertSame(array_map($content, $this->plan), array_map($content, $plan));
        $this->assertSame([], JournalTriggerFiles::write($plan));

        JournalTriggerInstaller::apply();
        $before = self::ddlCounts();
        JournalTriggerInstaller::apply();
        $this->assertSame($before, self::ddlCounts(), 'A repeated start must execute no trigger DDL');
        $this->assertCanonical([
            'name_bot' => ['timing' => 'BEFORE', 'body' => $beforeBody],
            'name_user' => ['timing' => 'AFTER', 'body' => $afterBody],
        ]);
    }

    /**
     * @param string $sqlMode Session mode used to install the file
     * @param string $body Compound trigger body as stored in the catalog
     */
    #[DataProvider('customBodies')]
    public function testInstallsCustomBodyInThePrimarySessionMode(string $sqlMode, string $body): void
    {
        // Install the journal triggers in the stand's mode before testing the custom trigger's mode.
        JournalTriggerInstaller::apply();
        $mode = Database::sql('SELECT @@SESSION.sql_mode AS mode')->field('mode');
        $table = self::PROBE_TABLE;
        $name = 'custom_mode_probe';
        Database::sql("CREATE TABLE `{$table}` (`mod` INT, `marker; END; tail` INT, `marker\\` INT)");
        $statement = "CREATE TRIGGER `{$name}` AFTER INSERT ON `{$table}`\nFOR EACH ROW {$body};";
        file_put_contents(
            $this->path . '/' . $name . '.sql',
            "-- valid from migration #0\n{$statement}\n",
        );

        try {
            Database::sql('SET SESSION sql_mode = ?', [$sqlMode]);
            [$file] = CustomTriggerFiles::readAll(Migration::getCurrentIndex());
            $this->assertSame($statement, $file->statement);
            $this->assertSame($table, $file->table);
            JournalTriggerInstaller::apply();
            $before = self::ddlCounts();
            JournalTriggerInstaller::apply();

            $rows = array_column(self::catalog(), null, 'TRIGGER_NAME');
            $this->assertSame($body, $rows[$name]['ACTION_STATEMENT']);
            $this->assertSame($before, self::ddlCounts());
        } finally {
            Database::sql('SET SESSION sql_mode = ?', [$mode]);
        }
    }

    /** @return iterable<string, array{string, string}> Session mode and valid compound body */
    public static function customBodies(): iterable
    {
        yield 'qualified column in CASE' => ['', <<<'SQL'
            BEGIN
                DECLARE marker INT;
                IF CASE WHEN NEW.`mod` IS NULL THEN 0 ELSE NEW.mod END > 0 THEN
                    BEGIN
                        SET marker = 1;
                    END;
                END IF;
            END
            SQL];
        yield 'Oracle trigger row reference' => ['ORACLE', <<<'SQL'
            BEGIN
                DO :NEW.`mod`;
            END
            SQL];
        yield 'MSSQL identifier' => ['MSSQL', <<<'SQL'
            BEGIN
                DECLARE marker INT;
                SET marker = NEW.[marker; END; tail];
            END
            SQL];
        yield 'ANSI identifier with trailing backslash' => ['ANSI_QUOTES', <<<'SQL'
            BEGIN
                DECLARE marker INT;
                SET marker = NEW."marker\";
            END
            SQL];
        yield 'double-quoted string with a backslash escape' => ['', <<<'SQL'
            BEGIN
                DECLARE marker TEXT;
                SET marker = "marker\t?; END; tail"; -- ? is part of the comment.
            END
            SQL];
        yield 'literal without backslash escapes' => ['NO_BACKSLASH_ESCAPES', <<<'SQL'
            BEGIN
                DECLARE marker TEXT;
                SET marker = 'marker\';
            END
            SQL];
        yield 'literal backslash pairs' => ['NO_BACKSLASH_ESCAPES', <<<'SQL'
            BEGIN
                DO 'a\\b';
                DO "a\\b";
            END
            SQL];
    }

    /** Changes only whitespace in one custom body and verifies the exact catalog change. */
    public function testRecreatesOnlyTheCustomTriggerWhoseFileChanged(): void
    {
        $body = "BEGIN\n    DO \"a\"\"b\";\nEND";
        $this->writeCustomTrigger('custom_before_setting_insert', 'BEFORE', $body);
        $this->writeCustomTrigger('custom_after_setting_insert', 'AFTER', "BEGIN\n    DO 2;\nEND");
        JournalTriggerInstaller::apply();
        $catalog = array_column(self::catalog(), null, 'TRIGGER_NAME');
        $before = self::ddlCounts();
        JournalTriggerInstaller::apply();
        $this->assertSame($before, self::ddlCounts());

        $updatedBody = str_replace('DO ', 'DO  ', $body);
        $this->writeCustomTrigger('custom_before_setting_insert', 'BEFORE', $updatedBody);
        JournalTriggerInstaller::apply();

        $this->assertSame([
            'Com_create_trigger' => $before['Com_create_trigger'] + 1,
            'Com_drop_trigger' => $before['Com_drop_trigger'] + 1,
        ], self::ddlCounts());
        $catalog['custom_before_setting_insert']['ACTION_STATEMENT'] = $updatedBody;
        $this->assertSame($catalog, array_column(self::catalog(), null, 'TRIGGER_NAME'));
    }

    /** Drops the live custom trigger once and leaves the reconciled catalog stable on a repeat. */
    public function testCustomTombstoneDropsItsTriggerOnlyOnce(): void
    {
        $this->writeCustomTrigger('custom_probe', 'AFTER', "BEGIN\n    DO 1;\nEND");
        JournalTriggerInstaller::apply();
        $this->assertContains('custom_probe', array_column(self::catalog(), 'TRIGGER_NAME'));
        $before = self::ddlCounts();

        file_put_contents($this->path . '/custom_probe.sql', "-- valid from migration #0\nDROP TRIGGER IF EXISTS `custom_probe`;\n");
        JournalTriggerInstaller::apply();
        $after = self::ddlCounts();
        $this->assertSame([
            'Com_create_trigger' => $before['Com_create_trigger'],
            'Com_drop_trigger' => $before['Com_drop_trigger'] + 1,
        ], $after);

        JournalTriggerInstaller::apply();
        $this->assertSame($after, self::ddlCounts());
        $this->assertCanonical();
    }

    /** Refuses to reconcile a live custom trigger when its source file disappears. */
    public function testRemovingACustomFileWithoutATombstoneRefusesBeforeDdl(): void
    {
        $this->writeCustomTrigger('custom_probe', 'AFTER', "BEGIN\n    DO 1;\nEND");
        JournalTriggerInstaller::apply();
        unlink($this->path . '/custom_probe.sql');
        $catalog = self::catalog();
        $before = self::ddlCounts();

        try {
            JournalTriggerInstaller::apply();
            $this->fail('A live custom trigger must still have a file');
        } catch (DatabaseException $e) {
            $this->assertSame('Triggers without files: custom_probe', $e->getMessage());
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());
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
        $this->createCustomWriteTables();
        $this->writeCustomTrigger('custom_probe', 'BEFORE', "BEGIN\n    DO 0;\nEND", self::PROBE_TABLE);
        JournalTriggerInstaller::apply();
        Database::sql('DROP TRIGGER `' . $this->plan[0]->name . '`');
        $this->writeCustomTrigger('custom_probe', 'BEFORE', "BEGIN\n{$statements}\nEND", self::PROBE_TABLE, $declarations);
        $catalog = self::catalog();
        $before = self::ddlCounts();

        try {
            JournalTriggerInstaller::apply();
            $this->fail('An inconsistent or unsupported body must refuse before the first trigger DDL');
        } catch (DatabaseException $e) {
            $this->assertSame("Trigger preflight failed: Custom trigger files refused: custom_probe.sql: {$reason}", $e->getMessage());
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());
    }

    /** @return iterable<string, array{list<string>, string, string}> Header, body statements and exact refusal */
    public static function customBodyRefusals(): iterable
    {
        $subject = self::PROBE_TABLE;
        $target = self::WRITE_TARGET;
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
        JournalTriggerInstaller::apply();
        Database::sql('DROP TRIGGER `' . $this->plan[0]->name . '`');
        file_put_contents($this->path . '/' . $filename, $content . "\n");
        $catalog = self::catalog();
        $before = self::ddlCounts();
        $originalCharset = Database::sql('SELECT @@SESSION.character_set_client AS charset')->field('charset');
        $originalMode = Database::sql('SELECT @@SESSION.sql_mode AS mode')->field('mode');

        try {
            if ($clientCharset !== null) {
                Database::sql('SET SESSION character_set_client = ?', [$clientCharset]);
            }
            if ($sqlMode !== null) {
                Database::sql('SET SESSION sql_mode = ?', [$sqlMode]);
            }
            JournalTriggerInstaller::apply();
            $this->fail('An invalid custom file must refuse before the first DROP or CREATE');
        } catch (DatabaseException $e) {
            $this->assertStringStartsWith('Trigger preflight failed: ', $e->getMessage());
            $this->assertStringContainsString($filename . ': ', $e->getMessage());
            $this->assertStringContainsString($reason, $e->getMessage());
            if ($checkPlan) {
                $this->assertSame("Trigger preflight failed: Custom trigger writes refused: {$filename}: {$reason}", $e->getMessage());
            }
        } finally {
            if ($clientCharset !== null) {
                Database::sql('SET SESSION character_set_client = ?', [$originalCharset]);
            }
            if ($sqlMode !== null) {
                Database::sql('SET SESSION sql_mode = ?', [$originalMode]);
            }
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());

        if ($checkPlan) {
            $this->expectException(DatabaseException::class);
            $this->expectExceptionMessageMatches('/\A' . preg_quote("Custom trigger writes refused: {$filename}: {$reason}", '/') . '\z/');
            JournalTriggerGenerator::plan();
        }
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

        $trigger = <<<'SQL'
            -- valid from migration #0
            -- %s
            CREATE TRIGGER `custom_probe` AFTER INSERT ON `hilos_setting`
            FOR EACH ROW BEGIN
                %s
            END;
            SQL;
        yield 'updates to an unjournaled table' => [
            'custom_probe.sql',
            sprintf($trigger, 'writes event_message: message', "UPDATE `event_message` SET `message` = 'Fixture message' WHERE `event_id` = 0;"),
            'writes event_message, which is not under the change log; a table a custom trigger writes needs an Entity with _journaled',
            null,
            null,
            true,
        ];
        yield 'inserts into an unjournaled table' => [
            'custom_probe.sql',
            sprintf($trigger, 'inserts into event_message', "INSERT INTO `event_message` (`event_id`, `message`) VALUES (1, 'Fixture message');"),
            'inserts into event_message, which is not under the change log; a table a custom trigger writes needs an Entity with _journaled',
        ];
        yield 'writes to a noisy column' => [
            'custom_probe.sql',
            sprintf(
                $trigger,
                'writes hilos_user: last_activity',
                'UPDATE `hilos_user` SET `last_activity` = 1764547200000 WHERE `id` = 0;',
            ),
            'writes hilos_user.last_activity, which _journalNoise excludes from the change log; a column a custom trigger writes cannot be excluded',
        ];
        yield 'writes to a secret column' => [
            'custom_probe.sql',
            sprintf($trigger, 'writes hilos_identity: secret', 'UPDATE `hilos_identity` SET `secret` = NULL WHERE `id` = 0;'),
            'writes hilos_identity.secret, which _journalSecrets excludes from the change log; a column a custom trigger writes cannot be excluded',
        ];
        yield 'writes to the record key' => [
            'custom_probe.sql',
            sprintf($trigger, 'writes bot: id', 'UPDATE `bot` SET `id` = 1 WHERE `id` = 0;'),
            'writes bot.id, the record key of bot; a custom trigger cannot write a record key',
        ];
    }

    public function testReservedCustomNameIsRefusedBeforeCheckingJournalTargets(): void
    {
        JournalTriggerInstaller::apply();
        Database::sql('DROP TRIGGER `' . $this->plan[0]->name . '`');
        $catalog = self::catalog();
        $before = self::ddlCounts();

        $this->writeCustomTrigger('Hilos_probe', 'BEFORE', "BEGIN\n    SET @custom_probe = 1;\nEND");
        $this->writeCustomTrigger(
            'message_probe',
            'AFTER',
            "BEGIN\n    UPDATE `event_message` SET `message` = 'Fixture message' WHERE `event_id` = 0;\nEND",
            declarations: ['-- writes event_message: message'],
        );
        $problem = "Custom trigger files refused: Hilos_probe.sql: a custom trigger name must not start with hilos, in any letter case; "
            . "the prefix is the framework's";

        try {
            JournalTriggerInstaller::apply();
            $this->fail('Installation must refuse the file name before checking journal targets');
        } catch (DatabaseException $e) {
            $this->assertSame('Trigger preflight failed: ' . $problem, $e->getMessage());
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessageMatches('/\A' . preg_quote($problem, '/') . '\z/');
        JournalTriggerGenerator::plan();
    }

    public function testGenerationReportsMissingJournalTargetsWithExactNames(): void
    {
        $body = <<<'SQL'
            BEGIN
                UPDATE `missing_table` SET `name` = 'Fixture name' WHERE `id` = 0;
                UPDATE `bot` SET `missing_column` = 'Fixture name' WHERE `id` = 0;
            END
            SQL;
        $this->writeCustomTrigger(
            'custom_probe',
            'AFTER',
            $body,
            declarations: ['-- writes missing_table: name', '-- writes bot: missing_column'],
        );

        $problem = 'Custom trigger writes refused: custom_probe.sql: writes missing_table, which is not a table of the primary schema; '
            . 'custom_probe.sql: writes bot.missing_column, which bot does not have; spell the column as the schema does';
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessageMatches('/\A' . preg_quote($problem, '/') . '\z/');
        JournalTriggerGenerator::plan();
    }

    public function testGenerationAllowsAnAbsentTriggerDirectory(): void
    {
        JournalTriggerFiles::setPath($this->path . '/missing/Triggers');

        $this->assertEquals($this->plan, JournalTriggerGenerator::plan());
    }

    public function testGenerationRefusesAVisibleDirectoryEntryWithAnUnavailableTarget(): void
    {
        $directory = $this->path . '/Triggers';
        symlink($this->path . '/unavailable/Triggers', $directory);
        JournalTriggerFiles::setPath($directory);

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Journal trigger directory ' . $directory);
        JournalTriggerGenerator::plan();
    }

    public function testCollectsServerAndFileDiagnosticsBeforeChangingTheCatalog(): void
    {
        $this->writeCustomTrigger('a_custom_probe', 'AFTER', "BEGIN\n    DO 1;\nEND");
        JournalTriggerInstaller::apply();
        Database::sql('DROP TRIGGER `' . $this->plan[0]->name . '`');
        $catalog = self::catalog();
        $before = self::ddlCounts();

        $this->writeCustomTrigger('a_custom_probe', 'AFTER', "BEGIN\n    DO OLD.id;\nEND");
        $this->writeCustomTrigger('b_custom_probe', 'AFTER', "BEGIN\n    DO 2;\nEND");
        file_put_contents($this->path . '/z_custom_probe.sql', "invalid header\n");

        try {
            JournalTriggerInstaller::apply();
            $this->fail('All invalid files must be reported before the first trigger DDL');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString(
                'a_custom_probe.sql: MariaDB did not accept the statement: There is no OLD row',
                $e->getMessage(),
            );
            $this->assertStringContainsString(
                'b_custom_probe.sql: a_custom_probe.sql already fires AFTER INSERT on hilos_setting; '
                . 'keep one custom trigger per table, time and event',
                $e->getMessage(),
            );
            $this->assertStringContainsString('z_custom_probe.sql: invalid migration header or file format', $e->getMessage());
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());
    }

    public function testAViewCannotBeTheSubjectOfACustomTrigger(): void
    {
        $view = 'custom_trigger_subject_view';
        Database::sql("CREATE VIEW `{$view}` AS SELECT 1 AS id");
        $catalog = self::catalog();
        $before = self::ddlCounts();
        file_put_contents(
            $this->path . '/custom_probe.sql',
            "-- valid from migration #0\nCREATE TRIGGER `custom_probe` AFTER INSERT ON `{$view}`\nFOR EACH ROW BEGIN\n    DO 1;\nEND;\n",
        );

        try {
            JournalTriggerInstaller::apply();
            $this->fail('The view must be rejected before the service triggers are created');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString("custom_probe.sql: the ON table {$view} is not a primary-schema base table", $e->getMessage());
        } finally {
            Database::sql("DROP VIEW `{$view}`");
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());
    }

    public function testUnavailablePrepareRefusesWithoutChangingTheCatalog(): void
    {
        $this->writeCustomTrigger('custom_probe', 'AFTER', "BEGIN\n    DO 1;\nEND");
        $catalog = self::catalog();
        $before = self::ddlCounts();
        $config = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $control = new mysqli($config->host, 'root', $this->rootPassword(), 'information_schema', $config->port, $config->socket);
        $limit = (int)$control->query('SELECT @@GLOBAL.max_prepared_stmt_count')->fetch_row()[0];

        try {
            $control->query('SET GLOBAL max_prepared_stmt_count = 0');
            JournalTriggerInstaller::apply();
            $this->fail('A disabled PREPARE must stop the installation');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString(
                'custom_probe.sql: MariaDB did not accept the statement',
                $e->getMessage(),
            );
            $this->assertStringContainsString('max_prepared_stmt_count', $e->getMessage());
            $this->assertStringContainsString('(error 1461)', $e->getMessage());
        } finally {
            $control->query('SET GLOBAL max_prepared_stmt_count = ' . $limit);
            $control->close();
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());
    }

    public function testStartupCompletionKeepsOneClaimThroughPartitionsAndTriggerInstallation(): void
    {
        $holder = new MigrationClaimHolder('journal-startup-test', false);
        $calls = 0;
        $this->assertSame(0, Migration::migrateUp(holder: $holder, afterRollout: function () use ($holder, &$calls): void {
            $calls++;
            $claim = MigrationClaim::current();
            $this->assertSame($holder->name, $claim?->holder);
            ChangeLogPartitions::ensureUnderClaim();
            JournalTriggerInstaller::apply();
            $this->assertEquals($claim, MigrationClaim::current(), 'The original claim must survive both steps');
        }));
        $this->assertSame(1, $calls);
        $this->assertNull(MigrationClaim::current());
        $this->assertCanonical();
    }

    public function testRepairsOnlyTheChangedTriggerAndRestoresTheCallersConnection(): void
    {
        JournalTriggerInstaller::apply();
        $file = $this->plan[0];
        Database::sql('DROP TRIGGER `' . $file->name . '`');
        Database::sql(str_replace('UTC_TIMESTAMP(6)', 'NOW(6)', $file->sql(ChangeLogDatabase::configuredName())));
        $before = self::ddlCounts();
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        JournalTriggerInstaller::apply();
        $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $after = self::ddlCounts();
        $this->assertSame($before['Com_create_trigger'] + 1, $after['Com_create_trigger']);
        $this->assertSame($before['Com_drop_trigger'] + 1, $after['Com_drop_trigger']);
        $this->assertCanonical();
    }

    #[DataProvider('fileRefusals')]
    public function testInvalidFilesRefuseBeforeRepairingAnyLiveTrigger(string $kind): void
    {
        JournalTriggerInstaller::apply();
        $first = $this->plan[0];
        Database::sql('DROP TRIGGER `' . $first->name . '`');
        Database::sql(str_replace('UTC_TIMESTAMP(6)', 'NOW(6)', $first->sql(ChangeLogDatabase::configuredName())));
        $last = $this->plan[array_key_last($this->plan)];
        $filename = $this->path . '/' . $last->name . '.sql';
        $named = $last->name;
        if ($kind === 'missing') {
            unlink($filename);
        } elseif ($kind === 'extra') {
            $named = 'custom.sql';
            file_put_contents($this->path . '/' . $named, 'SELECT 1;');
        } elseif ($kind === 'future') {
            file_put_contents($filename, new JournalTriggerFile($last->name, $last->body, 999999, false)->content());
        } else {
            file_put_contents($filename, str_replace('UTC_TIMESTAMP(6)', 'NOW(6)', $last->content()));
        }
        $before = self::ddlCounts();
        $catalog = self::catalog();
        try {
            JournalTriggerInstaller::apply();
            $this->fail('A bad source must refuse before the first DROP/CREATE');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString($named, $e->getMessage());
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());
    }

    /** @return iterable<string, array{string}> Full-preflight failures */
    public static function fileRefusals(): iterable
    {
        foreach (['missing', 'extra', 'future', 'body'] as $kind) {
            yield $kind => [$kind];
        }
    }

    public function testForeignTriggersAreNamedAndLeftUntouchedBeforeAnyDdl(): void
    {
        Database::sql('CREATE TRIGGER `foreign_one` AFTER INSERT ON `hilos_setting` FOR EACH ROW SET @foreign_one = 1');
        Database::sql('CREATE TRIGGER `foreign_two` AFTER DELETE ON `hilos_setting` FOR EACH ROW SET @foreign_two = 1');
        $before = self::ddlCounts();
        try {
            JournalTriggerInstaller::apply();
            $this->fail('Every trigger without a file must refuse startup');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString('foreign_one', $e->getMessage());
            $this->assertStringContainsString('foreign_two', $e->getMessage());
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertCount(2, self::catalog());
    }

    public function testTheInventoryDoesNotAdoptTriggersFromTheJournalDatabase(): void
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql('CREATE TRIGGER ' . $database . '.`journal_database_probe` AFTER INSERT ON '
            . $database . '.`hilos_change_log_receipt` FOR EACH ROW SET @journal_database_probe = 1');
        try {
            JournalTriggerInstaller::apply();
            $this->assertCanonical();
            Database::sql('SELECT COUNT(*) AS `count` FROM INFORMATION_SCHEMA.TRIGGERS'
                . ' WHERE TRIGGER_SCHEMA = ? AND TRIGGER_NAME = ?',
                [ChangeLogDatabase::configuredName(), 'journal_database_probe']);
            $this->assertSame(1, (int)Database::field('count'));
        } finally {
            Database::sql('DROP TRIGGER ' . $database . '.`journal_database_probe`');
        }
    }

    public function testTombstonesRemoveObsoleteTriggersAndThenRepeatWithoutDdl(): void
    {
        $files = JournalTriggerRenderer::tombstones('retired', Migration::getCurrentIndex());
        JournalTriggerFiles::write($files);
        Database::sql('CREATE TRIGGER `' . $files[0]->name . '` AFTER INSERT ON `hilos_setting` FOR EACH ROW SET @retired = 1');
        JournalTriggerInstaller::apply();
        $this->assertCanonical();
        $before = self::ddlCounts();
        JournalTriggerInstaller::apply();
        $this->assertSame($before, self::ddlCounts());
    }

    public function testCustomPreflightPreventsReplayingServiceDdlOnAReplacementSession(): void
    {
        $body = "BEGIN\n    DO 1;\nEND";
        $this->writeCustomTrigger('custom_probe', 'AFTER', $body);
        $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $blocker = new mysqli($primary->host, $primary->user, $primary->password, $primary->database, $primary->port);
        $observer = new mysqli($primary->host, $primary->user, $primary->password, $primary->database, $primary->port);
        $connectionId = (int)Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
        $blockerId = $blocker->thread_id;
        $catalog = self::catalog();

        try {
            $blocker->query('LOCK TABLES `bot` READ');
            $observer->query('SET SESSION max_statement_time = 5');
            // Wait for MariaDB to report the CREATE at the lock, then cut its connection before releasing the lock.
            // KILL only flags the waiting session: the lock is released once that session is gone,
            // or a busy server may grant it to the CREATE before the session notices the kill.
            $observer->query(<<<SQL
                BEGIN NOT ATOMIC
                    DECLARE waiting BOOLEAN DEFAULT TRUE;
                    WHILE waiting DO
                        SELECT NOT EXISTS (
                            SELECT 1 FROM INFORMATION_SCHEMA.PROCESSLIST
                            WHERE ID = {$connectionId} AND STATE = 'Waiting for table metadata lock' AND INFO LIKE 'CREATE TRIGGER %'
                        ) INTO waiting;
                    END WHILE;
                    KILL CONNECTION {$connectionId};
                    WHILE EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.PROCESSLIST WHERE ID = {$connectionId}) DO
                        DO SLEEP(0.001);
                    END WHILE;
                    KILL CONNECTION {$blockerId};
                END
                SQL, MYSQLI_ASYNC);
            try {
                JournalTriggerInstaller::apply();
                $this->fail('A service CREATE must not be replayed after the preflight connection is cut');
            } catch (DatabaseException $e) {
                $this->assertStringStartsWith('Journal trigger hilos_cl_bot_after_delete: ', $e->getMessage());
                $this->assertInstanceOf(DatabaseException::class, $e->getPrevious());
            } finally {
                $observer->reap_async_query();
            }
        } finally {
            $observer->close();
            $blocker->close();
        }
        $this->assertSame($catalog, self::catalog());
        $this->assertNotSame($connectionId, (int)Database::sql('SELECT CONNECTION_ID() AS id')->field('id'));

        JournalTriggerInstaller::apply();
        $this->assertCanonical(['custom_probe' => ['timing' => 'AFTER', 'body' => $body]]);
    }

    public function testSqlFailureAfterSomeCreatesLeavesASetThatTheNextStartCompletes(): void
    {
        $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $blocker = new mysqli($primary->host, $primary->user, $primary->password, $primary->database, $primary->port);
        Database::sql('SELECT @@SESSION.lock_wait_timeout AS `timeout`');
        $timeout = (int)Database::field('timeout');
        Database::sql('SET SESSION lock_wait_timeout = 1');
        try {
            // Preflight reads metadata, but CREATE TRIGGER needs an exclusive metadata lock
            // on this later table. Earlier tables finish their DDL before that lock times out.
            $blocker->query('LOCK TABLES `hilos_setting` READ');
            try {
                JournalTriggerInstaller::apply();
                $this->fail('The held table must refuse its trigger DDL');
            } catch (DatabaseException $e) {
                $this->assertStringContainsString('hilos_cl_hilos_setting_after_delete', $e->getMessage());
            }
        } finally {
            $blocker->query('UNLOCK TABLES');
            $blocker->close();
            Database::sql('SET SESSION lock_wait_timeout = ' . $timeout);
        }
        $this->assertCount(12, self::catalog(), 'The four earlier tables must already have all three triggers');
        $this->assertSame(['bot' => 3, 'hilos_identity' => 3, 'hilos_moderation_rule' => 3, 'hilos_second_factor' => 3],
            array_count_values(array_column(self::catalog(), 'EVENT_OBJECT_TABLE')));
        $before = self::ddlCounts();
        JournalTriggerInstaller::apply();
        $after = self::ddlCounts();
        $this->assertSame($before['Com_drop_trigger'], $after['Com_drop_trigger']);
        $this->assertSame($before['Com_create_trigger'] + 6, $after['Com_create_trigger']);
        $this->assertCanonical();
    }

    #[DataProvider('incompatibleDdl')]
    public function testMigrationJournalsDmlBeforeIncompatibleDdlAndInstallsTheNewFiles(bool $rename): void
    {
        $this->prepareProbe();
        $table = self::PROBE_TABLE;
        $columns = ['id' => false, 'value' => false];
        if ($rename) {
            $columns['replacement'] = true;
        }
        $placements = ['id' => new JournalColumnPlacement(JournalColumnMode::RECORD_KEY)];
        foreach (array_keys($columns) as $column) {
            $placements[$column] ??= new JournalColumnPlacement(JournalColumnMode::VALUE);
        }
        // Files for the post-migration schema are shipped before the rollout begins.
        JournalTriggerFiles::write(JournalTriggerRenderer::render(
            new LiveTableSchema($table, $columns, array_fill_keys(array_keys($columns), 'int'), [],
                ['id'], ['PRIMARY' => ['id']], []),
            $placements,
            new JournalTriggerColumnTypes([]),
            $this->fixtureMigration,
        ));
        $ddl = $rename ? 'RENAME COLUMN `obsolete` TO `replacement`' : 'DROP COLUMN `obsolete`';
        $this->writeProbeMigration("UPDATE `{$table}` SET `value` = 11, `obsolete` = 21 WHERE `id` = 1;\n"
            . "ALTER TABLE `{$table}` {$ddl};\n");
        $this->mountProbe($rename ? JournalStartupRenamedEntity::class : JournalStartupEntity::class);
        $this->assertSame(1, Migration::migrateUp(afterRollout: function (): void {
            $this->assertNotNull(MigrationClaim::current());
            ChangeLogPartitions::ensureUnderClaim();
            JournalTriggerInstaller::apply();
        }));
        $this->assertNull(MigrationClaim::current());
        $assignments = ['`value` = 12'];
        if ($rename) {
            $assignments[] = '`replacement` = 22';
        }
        Database::sql('UPDATE `' . $table . '` SET ' . implode(', ', $assignments) . ' WHERE `id` = 1');
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql('SELECT l.`mutation_type` FROM ' . $database . '.`hilos_change_log` l JOIN '
            . $database . '.`hilos_change_log_table` t ON t.`id` = l.`table_id` WHERE t.`name` = ? ORDER BY l.`id`', [$table]);
        $this->assertSame(['create', 'update', 'update'], array_column(Database::rows(), 'mutation_type'));
        Database::sql('SELECT f.`name`, c.`old_value`, c.`new_value` FROM ' . $database . '.`hilos_change_log_change` c JOIN '
            . $database . '.`hilos_change_log_field` f ON f.`id` = c.`field_id` JOIN '
            . $database . '.`hilos_change_log_table` t ON t.`id` = f.`table_id` WHERE t.`name` = ? ORDER BY c.`id`', [$table]);
        $changes = Database::rows();
        $this->assertContains(['name' => 'obsolete', 'old_value' => '20', 'new_value' => '21'], $changes);
        $this->assertContains(['name' => 'value', 'old_value' => '11', 'new_value' => '12'], $changes);
        if ($rename) {
            $this->assertContains(['name' => 'replacement', 'old_value' => '21', 'new_value' => '22'], $changes);
        }
        $before = self::ddlCounts();
        JournalTriggerInstaller::apply();
        $this->assertSame($before, self::ddlCounts());
    }

    /** @return iterable<string, array{bool}> Two incompatible column changes */
    public static function incompatibleDdl(): iterable
    {
        yield 'drop' => [false];
        yield 'rename' => [true];
    }

    public function testDmlAfterAnIncompatibleDdlFailsTheMigrationWithoutDisablingTheJournal(): void
    {
        $this->prepareProbe();
        $table = self::PROBE_TABLE;
        $this->writeProbeMigration("ALTER TABLE `{$table}` DROP COLUMN `obsolete`;\n"
            . "UPDATE `{$table}` SET `value` = 12 WHERE `id` = 1;\n");
        $before = self::ddlCounts();
        $calls = 0;
        try {
            Migration::migrateUp(afterRollout: static function () use (&$calls): void {
                $calls++;
            });
            $this->fail('The old trigger must refuse a write referring to its deleted column');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString('Migration ' . $this->fixtureMigration . ' failed', $e->getMessage());
            $this->assertStringContainsString('obsolete', $e->getMessage());
        }
        $this->assertSame(0, $calls);
        $this->assertNull(MigrationClaim::current());
        $this->assertSame($before, self::ddlCounts());
        Database::sql('SELECT `failed` FROM `migration` WHERE `index` = ?', [$this->fixtureMigration]);
        $this->assertSame(1, (int)Database::field('failed'));
        Database::sql('SELECT `value` FROM `' . $table . '` WHERE `id` = 1');
        $this->assertSame(10, (int)Database::field('value'));
    }

    private function prepareProbe(): void
    {
        $this->fixtureMigration = Migration::getCurrentIndex() + 1;
        Database::sql('CREATE TABLE `' . self::PROBE_TABLE . '` '
            . '(`id` INT NOT NULL PRIMARY KEY, `value` INT NOT NULL, `obsolete` INT NULL) ENGINE=InnoDB');
        $this->mountProbe(JournalStartupOldEntity::class);
        JournalTriggerFiles::write(JournalTriggerGenerator::plan());
        JournalTriggerInstaller::apply();
        Database::sql('INSERT INTO `' . self::PROBE_TABLE . '` (`id`, `value`, `obsolete`) VALUES (1, 10, 20)');
    }

    /** @param class-string<Entity> $entityClass Fixture Entity matching the schema after migration */
    private function mountProbe(string $entityClass): void
    {
        $context = new JournalStartupDbContext();
        $context->entities = $this->originalContext->getMountedEntities();
        $context->entities['startupProbe'] = $entityClass;
        HilosFacade::$db = $context;
    }

    /** @param string $sql Fixture migration SQL */
    private function writeProbeMigration(string $sql): void
    {
        mkdir($this->path . '/Schema');
        file_put_contents($this->path . '/Schema/' . $this->fixtureMigration . '_probe.sql', $sql);
        Migration::setMigrationListPath($this->path);
    }

    /** Creates an isolated subject and target for direct row writes. */
    private function createCustomWriteTables(): void
    {
        Database::sql('CREATE TABLE `' . self::PROBE_TABLE . '` (`id` INT PRIMARY KEY, `value` INT, `note` INT)');
        Database::sql('CREATE TABLE `' . self::WRITE_TARGET . '` (`id` INT PRIMARY KEY, `value` INT)');
    }

    /**
     * @param string $name Trigger name and file stem
     * @param string $timing Trigger timing
     * @param string $body Compound SQL body without the statement terminator
     * @param string $table Subject table
     * @param list<string> $declarations Direct-write header lines
     */
    private function writeCustomTrigger(
        string $name,
        string $timing,
        string $body,
        string $table = 'hilos_setting',
        array $declarations = [],
    ): void {
        file_put_contents(
            $this->path . '/' . $name . '.sql',
            implode("\n", [
                '-- valid from migration #0',
                ...$declarations,
                "CREATE TRIGGER `{$name}` {$timing} INSERT ON `{$table}`",
                "FOR EACH ROW {$body};\n",
            ]),
        );
    }

    /** @param array<string, array{timing: string, body: string}> $customTriggers Expected custom triggers by name */
    private function assertCanonical(array $customTriggers = []): void
    {
        $rows = array_column(self::catalog(), null, 'TRIGGER_NAME');
        $this->assertCount(count($this->plan) + count($customTriggers), $rows);
        foreach ($this->plan as $file) {
            $this->assertTrue($file->matches($rows[$file->name], ChangeLogDatabase::configuredName()), $file->name);
        }
        foreach ($customTriggers as $name => $trigger) {
            $this->assertArrayHasKey($name, $rows);
            $this->assertSame('hilos_setting', $rows[$name]['EVENT_OBJECT_TABLE']);
            $this->assertSame('INSERT', $rows[$name]['EVENT_MANIPULATION']);
            $this->assertSame($trigger['timing'], $rows[$name]['ACTION_TIMING']);
            $this->assertSame($trigger['body'], $rows[$name]['ACTION_STATEMENT']);
        }
    }

    /** @return list<array<string, mixed>> Primary database trigger metadata */
    private static function catalog(): array
    {
        Database::sql('SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING, ACTION_STATEMENT, DEFINER,'
            . ' SQL_MODE, CHARACTER_SET_CLIENT'
            . ' FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME');
        return Database::rows();
    }

    private static function dropTriggers(): void
    {
        foreach (self::catalog() as $row) {
            Database::sql('DROP TRIGGER `' . $row['TRIGGER_NAME'] . '`');
        }
    }

    /** @return array<string, int> Session trigger DDL counters, independent of timestamps */
    private static function ddlCounts(): array
    {
        Database::sql("SHOW SESSION STATUS WHERE Variable_name IN ('Com_create_trigger', 'Com_drop_trigger')");
        return array_map(intval(...), array_column(Database::rows(), 'Value', 'Variable_name'));
    }
}

/** Supplies the fixture's mounted metadata without replacing any production Entity chain. */
final class JournalStartupDbContext extends HilosDbContext
{
    /** @var array<string, class-string<Entity>> Mounted fixture and project Entity map */
    public array $entities = [];

    /** @return array<string, class-string<Entity>> Fixture's current schema declarations */
    public function getMountedEntities(): array
    {
        return $this->entities;
    }
}

class JournalStartupEntity extends Entity
{
    public const string _table = 'hilos_trigger_startup_probe';
    public const bool _journaled = true;
    public const string _primary = 'id';
    public const array _columns = ['id', 'value'];
    public const array _types = ['id' => PhpType::INTEGER->value, 'value' => PhpType::INTEGER->value];
    public const array _pii = [];
    public const array _piiNotPersonal = ['id', 'value'];

    public int $id;
    public int $value;
}

final class JournalStartupOldEntity extends JournalStartupEntity
{
    public const array _columns = ['id', 'value', 'obsolete'];
    public const array _types = [...parent::_types, 'obsolete' => PhpType::INTEGER->value];
    public const array _piiNotPersonal = ['id', 'value', 'obsolete'];

    public ?int $obsolete = null;
}

final class JournalStartupRenamedEntity extends JournalStartupEntity
{
    public const array _columns = ['id', 'value', 'replacement'];
    public const array _types = [...parent::_types, 'replacement' => PhpType::INTEGER->value];
    public const array _piiNotPersonal = ['id', 'value', 'replacement'];

    public ?int $replacement = null;
}
