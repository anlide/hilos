<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Fixtures;

use Hilos\Core\Router\SignalRouter;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalTriggerFile;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerGenerator;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Entity\Item\Setting;
use Hilos\Database\Migration;
use Hilos\Fs\FsPath;
use Hilos\Hilos as HilosFacade;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerCatalog;
use RuntimeException;

/** Owns a disposable lightweight primary/journal schema pair and per-case trigger files for refusal tests. */
final class LightweightTriggerRefusalFixture
{
    public const string PROBE_TABLE = 'hilos_trigger_startup_probe';
    public const string WRITE_TARGET = 'hilos_trigger_startup_target';

    private const string MIGRATION_TRACK = 'Schema';
    private const int FIXTURE_MIGRATION_INDEX = 1;
    private const string FIXTURE_MIGRATION_FILE = '001_lightweight_trigger_fixture.sql';

    private ?ChatDatabasePair $pair = null;

    private ?TriggerFixtureState $triggerFixture = null;

    private ?DbContext $originalContext = null;

    private ?SignalRouter $originalRouter = null;

    private bool $stateCaptured = false;

    private string $rootPath = '';

    private string $triggerPath = '';

    private bool $directoryCreated = false;

    /** @var list<JournalTriggerFile> */
    private array $plan = [];

    /** @var ?array<string, mixed> Primary session settings before the case alters them */
    private ?array $originalSession = null;

    /** @var list<array<string, mixed>>|null Original trigger catalog once the lightweight schema is ready */
    private ?array $originalCatalog = null;

    /** @var array<string, string> Probe objects created by the case paired with their drop statements */
    private array $probeDrops = [];

    /** @return list<array<string, mixed>> Primary database trigger metadata */
    public static function catalog(): array
    {
        return Database::sql(
            'SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING, ACTION_STATEMENT, DEFINER,'
            . ' SQL_MODE, CHARACTER_SET_CLIENT'
            . ' FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME',
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->rows();
    }

    /** @return array<string, int> Session trigger DDL counters, independent of timestamps */
    public static function ddlCounts(): array
    {
        $rows = Database::sql(
            "SHOW SESSION STATUS WHERE Variable_name IN ('Com_create_trigger', 'Com_drop_trigger')",
            tryReconnect: false,
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->rows();

        return array_map(intval(...), array_column($rows, 'Value', 'Variable_name'));
    }

    /** @return array<string, mixed> Physical settings and receipt stamp that refusal cases can modify */
    public static function sessionState(): array
    {
        return Database::sql(
            'SELECT @@SESSION.sql_mode AS mode, @@SESSION.character_set_client AS charset,'
            . ' @@SESSION.lock_wait_timeout AS lock_timeout, @hilos_receipt AS receipt',
            tryReconnect: false,
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->row();
    }

    /**
     * Restores and confirms the incoming session settings in the same physical session.
     *
     * @param array<string, mixed> $originalSession Snapshot returned by sessionState()
     */
    public static function restoreSession(array $originalSession): void
    {
        if (self::sessionState() === $originalSession) {
            return;
        }
        Database::sql(
            'SET SESSION sql_mode = ?, character_set_client = ?, lock_wait_timeout = ?, @hilos_receipt = ?',
            array_values($originalSession),
            tryReconnect: false,
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        );
        if (self::sessionState() !== $originalSession) {
            throw new RuntimeException('Primary SQL session settings did not return to their original state');
        }
    }

    /**
     * Writes an arbitrary custom trigger source file verbatim into a trigger directory.
     *
     * @param string $directory Trigger directory receiving the file
     * @param string $filename Target filename including extension
     * @param string $content Complete file contents without trailing newline guarantees
     */
    public static function writeRawCustomFile(string $directory, string $filename, string $content): void
    {
        FsPath::write($directory . '/' . $filename, $content);
    }

    /**
     * Writes a structured custom trigger file into a trigger directory.
     *
     * @param string $directory Trigger directory receiving the file
     * @param string $name Trigger name and file stem
     * @param string $timing Trigger timing
     * @param string $body Compound SQL body without the statement terminator
     * @param string $table Subject table
     * @param list<string> $declarations Direct-write header lines
     * @param int $validFrom First migration level for the trigger file
     * @param string $event Trigger event
     */
    public static function writeCustomTriggerFile(
        string $directory,
        string $name,
        string $timing,
        string $body,
        string $table = Setting::_table,
        array $declarations = [],
        int $validFrom = 0,
        string $event = 'INSERT',
    ): void {
        self::writeRawCustomFile(
            $directory,
            $name . '.sql',
            implode("\n", [
                "-- valid from migration #{$validFrom}",
                ...$declarations,
                "CREATE TRIGGER `{$name}` {$timing} {$event} ON `{$table}`",
                "FOR EACH ROW {$body};\n",
            ]),
        );
    }

    /**
     * Opens a disposable schema pair with hilos_setting, the six journal tables, and a generated service plan.
     *
     * @param ?string $rootPassword Password of the stand's schema administrator, or null to resolve the stand default
     */
    public function open(?string $rootPassword = null): void
    {
        $this->originalContext = HilosFacade::$db;
        $this->originalRouter = HilosFacade::$sr;
        $this->stateCaptured = true;
        $this->triggerFixture = new TriggerFixtureState();

        $this->pair = new ChatDatabasePair();
        $this->pair->open($rootPassword);

        $this->rootPath = sys_get_temp_dir() . '/hilos-trigger-refusal-' . bin2hex(random_bytes(6));
        $migrationsPath = $this->rootPath . '/Migrations';
        $trackPath = $migrationsPath . '/' . self::MIGRATION_TRACK;
        $this->triggerPath = $this->rootPath . '/Triggers';
        FsPath::ensureDirectory($trackPath);
        $this->directoryCreated = true;
        FsPath::ensureDirectory($this->triggerPath);

        $this->createMinimalSchema();

        FsPath::write($trackPath . '/' . self::FIXTURE_MIGRATION_FILE, "-- Lightweight trigger refusal fixture\n");
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Migration::setMigrationListPath($migrationsPath);
        Migration::setMigrationName(self::MIGRATION_TRACK);
        Migration::recordAppliedLevel(self::FIXTURE_MIGRATION_INDEX);

        HilosFacade::$db = new MinimalJournalDbContext([
            HilosDbContext::settings => Setting::class,
        ]);
        JournalTriggerFiles::setPath($this->triggerPath);
        $this->plan = JournalTriggerGenerator::plan();
        if ($this->plan === []) {
            throw new RuntimeException('Lightweight trigger fixture must produce at least one service trigger');
        }
        JournalTriggerFiles::write($this->plan);

        $this->originalSession = self::sessionState();
        $this->originalCatalog = TriggerCatalog::read();
        foreach (self::catalog() as $row) {
            Database::sql('DROP TRIGGER `' . $row['TRIGGER_NAME'] . '`', index: DatabaseConnectionDefaults::PRIMARY_INDEX);
        }
    }

    /** Restores process globals, SQL session, paths, temp directory, and disposable schemas even after partial setup. */
    public function close(): void
    {
        $hasPhysicalCleanup = $this->probeDrops !== []
            || $this->originalSession !== null
            || $this->originalCatalog !== null;

        FixtureCleanup::run(
            function (): void {
                if ($this->pair === null) {
                    return;
                }
                $owed = Database::handlerEnd();
                if ($owed !== []) {
                    throw $owed[0];
                }
            },
            function (): void {
                if ($this->stateCaptured) {
                    HilosFacade::$sr = $this->originalRouter;
                    HilosFacade::$db = $this->originalContext;
                }
            },
            fn () => $this->triggerFixture?->restoreAfter($hasPhysicalCleanup
                ? function (): void {
                    $steps = [];
                    foreach (array_reverse(array_keys($this->probeDrops)) as $name) {
                        $steps[] = fn () => $this->dropProbe($name);
                    }
                    if ($this->originalSession !== null) {
                        $session = $this->originalSession;
                        $steps[] = static fn () => self::restoreSession($session);
                    }
                    if ($this->originalCatalog !== null) {
                        $catalog = $this->originalCatalog;
                        $steps[] = static fn () => TriggerCatalog::replace($catalog);
                    }
                    FixtureCleanup::run(...$steps);
                }
                : null),
            function (): void {
                if ($this->directoryCreated) {
                    FixtureCleanup::removeTree($this->rootPath);
                    $this->directoryCreated = false;
                }
            },
            static fn () => Migration::reset(DatabaseConnectionDefaults::PRIMARY_INDEX),
            fn () => $this->pair?->close(),
            fn () => $this->pair?->close(),
        );
    }

    /** @return list<JournalTriggerFile> Generated service trigger plan for the minimal schema */
    public function plan(): array
    {
        return $this->plan;
    }

    /** @return string First generated service trigger name, used to verify refusal before repair DDL */
    public function firstPlanTriggerName(): string
    {
        return $this->plan[0]->name;
    }

    /** @return string Isolated per-case trigger file directory */
    public function triggerPath(): string
    {
        return $this->triggerPath;
    }

    /**
     * @param string $name Acquired probe name
     * @param string $create SQL to create the probe object
     * @param string $drop Matching SQL to drop the probe object on cleanup
     */
    public function createProbeObject(string $name, string $create, string $drop): void
    {
        Database::sql($create, index: DatabaseConnectionDefaults::PRIMARY_INDEX);
        $this->probeDrops[$name] = $drop;
    }

    /** Creates an isolated subject and target table pair for custom body write checks. */
    public function createCustomWriteTables(): void
    {
        $this->createProbeObject(
            self::PROBE_TABLE,
            'CREATE TABLE `' . self::PROBE_TABLE . '` (`id` INT PRIMARY KEY, `value` INT, `note` INT)',
            'DROP TABLE `' . self::PROBE_TABLE . '`',
        );
        $this->createProbeObject(
            self::WRITE_TARGET,
            'CREATE TABLE `' . self::WRITE_TARGET . '` (`id` INT PRIMARY KEY, `value` INT)',
            'DROP TABLE `' . self::WRITE_TARGET . '`',
        );
    }

    /**
     * Writes an arbitrary custom trigger file into this case's isolated trigger directory.
     *
     * @param string $filename Target filename including extension
     * @param string $content File content without trailing newline
     */
    public function writeCustomFile(string $filename, string $content): void
    {
        self::writeRawCustomFile($this->triggerPath, $filename, $content . "\n");
    }

    /**
     * Writes a structured custom trigger file into this case's isolated trigger directory.
     *
     * @param string $name Trigger name and file stem
     * @param string $timing Trigger timing
     * @param string $body Compound SQL body without the statement terminator
     * @param string $table Subject table
     * @param list<string> $declarations Direct-write header lines
     * @param int $validFrom First migration level for the trigger file
     * @param string $event Trigger event
     */
    public function writeCustomTrigger(
        string $name,
        string $timing,
        string $body,
        string $table = Setting::_table,
        array $declarations = [],
        int $validFrom = 0,
        string $event = 'INSERT',
    ): void {
        self::writeCustomTriggerFile(
            $this->triggerPath,
            $name,
            $timing,
            $body,
            $table,
            $declarations,
            $validFrom,
            $event,
        );
    }

    /** Creates hilos_setting in the primary schema and the six change-log tables in the derived journal schema. */
    private function createMinimalSchema(): void
    {
        Database::sqlRun(
            <<<'SQL'
                CREATE TABLE `hilos_setting` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `key` VARCHAR(100) NOT NULL,
                    `type` VARCHAR(20) NOT NULL DEFAULT 'string',
                    `value` TEXT DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uk_key` (`key`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
                SQL,
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        );

        $journalStatements = [
            <<<'SQL'
                CREATE TABLE `hilos_change_log_table` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `name` VARCHAR(64) NOT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uk_hcl_table_name` (`name`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
                SQL,
            <<<'SQL'
                CREATE TABLE `hilos_change_log_field` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `table_id` INT UNSIGNED NOT NULL,
                    `name` VARCHAR(64) NOT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uk_hcl_field_table_name` (`table_id`, `name`),
                    KEY `idx_hcl_field_table` (`table_id`),
                    CONSTRAINT `fk_hcl_field_table` FOREIGN KEY (`table_id`)
                        REFERENCES `hilos_change_log_table` (`id`) ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
                SQL,
            <<<'SQL'
                CREATE TABLE `hilos_change_log_receipt` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `created_at` BIGINT NOT NULL,
                    `actor_user_id` INT UNSIGNED NULL,
                    `subject_user_id` INT UNSIGNED NULL,
                    `session_id` INT UNSIGNED NULL,
                    `channel` VARCHAR(16) NOT NULL,
                    `action` VARCHAR(255) NOT NULL,
                    `agent` VARCHAR(255) NULL,
                    `source` VARCHAR(512) NULL,
                    `open_handovers` INT NOT NULL DEFAULT 0,
                    PRIMARY KEY (`id`, `created_at`),
                    KEY `idx_hcl_receipt_created` (`created_at`, `id`),
                    KEY `idx_hcl_receipt_actor` (`actor_user_id`, `created_at`, `id`),
                    KEY `idx_hcl_receipt_channel` (`channel`, `created_at`, `id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
                PARTITION BY RANGE COLUMNS (`created_at`) (
                    PARTITION `p_future` VALUES LESS THAN (MAXVALUE)
                )
                SQL,
            <<<'SQL'
                CREATE TABLE `hilos_change_log` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `created_at` BIGINT NOT NULL,
                    `receipt_id` BIGINT UNSIGNED NULL,
                    `table_id` INT UNSIGNED NOT NULL,
                    `record_key` TEXT NOT NULL,
                    `record_key_hash` BINARY(32) NULL,
                    `mutation_type` ENUM('create', 'update', 'delete') NOT NULL,
                    PRIMARY KEY (`id`, `created_at`),
                    KEY `idx_hcl_receipt` (`receipt_id`, `created_at`, `id`),
                    KEY `idx_hcl_table_created` (`table_id`, `created_at`, `id`),
                    KEY `idx_hcl_table_record` (`table_id`, `record_key_hash`, `created_at`, `id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
                PARTITION BY RANGE COLUMNS (`created_at`) (
                    PARTITION `p_future` VALUES LESS THAN (MAXVALUE)
                )
                SQL,
            <<<'SQL'
                CREATE TABLE `hilos_change_log_change` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `created_at` BIGINT NOT NULL,
                    `log_id` BIGINT UNSIGNED NOT NULL,
                    `field_id` INT UNSIGNED NOT NULL,
                    `kind` ENUM('inline', 'fact', 'long') NOT NULL,
                    `old_present` TINYINT(1) NOT NULL,
                    `new_present` TINYINT(1) NOT NULL,
                    `old_value` TEXT NULL,
                    `new_value` TEXT NULL,
                    `custom_trigger_name` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
                    PRIMARY KEY (`id`, `created_at`),
                    KEY `idx_hcl_change_log` (`log_id`, `created_at`, `id`),
                    KEY `idx_hcl_change_field` (`field_id`, `created_at`, `log_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
                PARTITION BY RANGE COLUMNS (`created_at`) (
                    PARTITION `p_future` VALUES LESS THAN (MAXVALUE)
                )
                SQL,
            <<<'SQL'
                CREATE TABLE `hilos_change_log_value` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `created_at` BIGINT NOT NULL,
                    `change_id` BIGINT UNSIGNED NOT NULL,
                    `old_value` LONGTEXT NULL,
                    `new_value` LONGTEXT NULL,
                    PRIMARY KEY (`id`, `created_at`),
                    UNIQUE KEY `uk_hcl_value_change` (`change_id`, `created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
                PARTITION BY RANGE COLUMNS (`created_at`) (
                    PARTITION `p_future` VALUES LESS THAN (MAXVALUE)
                )
                SQL,
        ];

        foreach ($journalStatements as $sql) {
            Database::sqlRun($sql, index: ChangeLogDatabase::CONNECTION_INDEX);
        }
    }

    /** @param string $name Probe object to release */
    private function dropProbe(string $name): void
    {
        Database::sql($this->probeDrops[$name], index: DatabaseConnectionDefaults::PRIMARY_INDEX);
        unset($this->probeDrops[$name]);
    }
}
