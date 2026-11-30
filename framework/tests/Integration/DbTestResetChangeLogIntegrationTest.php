<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use FilesystemIterator;
use Hilos\Cluster\ClusterContext;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Commands\DbTestResetCommand;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Topology\Exception\InvalidTopologyException;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\ChangeLogPartitions;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseBinding;
use Hilos\Database\DatabaseConnectionConfig;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Migration;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Seed;
use Hilos\Environment\EnvAccessor;
use Hilos\Fs\ClusterDirectoryMarker;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Fs\Exception\DirectoryNotFoundException;
use Hilos\Hilos;
use LogicException;
use mysqli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;

/** Runs the offline reset on its own pair, never on the suite's primary database. */
final class DbTestResetChangeLogIntegrationTest extends TestCase
{
    private const array JOURNAL_TABLES = [
        'hilos_change_log', 'hilos_change_log_batch', 'hilos_change_log_change', 'hilos_change_log_field',
        'hilos_change_log_receipt', 'hilos_change_log_table', 'hilos_change_log_value',
    ];

    private EnvAccessor $previousEnv;
    private string $previousAppClass;
    private ?FsContext $previousFs;
    private ?ClusterContext $previousCluster;
    /** @var array<int, DatabaseConnectionConfig> Connections to restore */
    private array $previousConfigurations;
    /** @var array<string, DatabaseBinding> Logical project registrations to restore */
    private array $previousDatabaseBindings;
    private ?int $previousTransactionIndex;
    /** @var list<int> Connections open on entry */
    private array $previousConnected;
    private int $previousIndex;
    /** @var array<string, mixed> Migration settings to restore */
    private array $previousMigration;
    private ?string $previousSeedPath;
    private mysqli $server;
    private string $primaryName;
    private string $journalName;
    private string $temporaryPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        $this->previousAppClass = Hilos::appClass();
        $this->previousFs = Hilos::$fs;
        $this->previousCluster = Hilos::$cluster;
        Hilos::$fs = null;
        Hilos::$cluster = null;
        $this->previousConfigurations = new ReflectionProperty(Database::class, 'configurations')->getValue();
        $this->previousDatabaseBindings = new ReflectionProperty(Database::class, 'databaseBindings')->getValue();
        $this->previousTransactionIndex = new ReflectionProperty(Database::class, 'transactionIndex')->getValue();
        $this->previousConnected = array_values(array_filter(Database::getConfiguredIndices(), Database::isConnected(...)));
        $this->previousIndex = Database::getCurrentIndex();
        $this->previousMigration = [];
        foreach (['migrationListPath', 'migrationName', 'initialized'] as $property) {
            $this->previousMigration[$property] = new ReflectionProperty(Migration::class, $property)->getValue();
        }
        $this->previousSeedPath = Seed::getSeedPath();
        $this->primaryName = 'hilos-reset-' . bin2hex(random_bytes(6));
        $this->journalName = ChangeLogDatabase::name($this->primaryName);
        $this->temporaryPath = sys_get_temp_dir() . '/' . $this->primaryName;
        ResetChangeLogEnabledHilos::$filesystem = new ResetChangeLogFsContext($this->temporaryPath, DirectoryScope::CLUSTER);
        mkdir($this->temporaryPath . '/Schema', 0777, true);
        mkdir($this->temporaryPath . '/seeds');
        file_put_contents($this->temporaryPath . '/Schema/001_fixture.sql',
            'CREATE TABLE `reset_fixture` (`id` INT NOT NULL PRIMARY KEY);');
        copy(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_change_log.sql',
            $this->temporaryPath . '/Schema/002_journal.sql');
        file_put_contents($this->temporaryPath . '/seeds/001_fixture.sql', 'INSERT INTO `reset_fixture` VALUES (1);');
        $this->server = new mysqli(
            Hilos::$env[EnvConstants::DB_HOST]->string(),
            'root',
            Hilos::$env[EnvConstants::DB_ROOT_PASSWORD]->string(),
            '',
            Hilos::$env[EnvConstants::DB_PORT]->int(),
        );
        foreach (Database::getConfiguredIndices() as $index) {
            Database::close($index);
            Schema::reset($index);
        }
        new ReflectionProperty(Database::class, 'configurations')->setValue(null, []);
        new ReflectionProperty(Database::class, 'databaseBindings')->setValue(null, []);
        new ReflectionProperty(Database::class, 'transactionIndex')->setValue(null, null);
        new ReflectionProperty(Database::class, 'currentIndex')->setValue(null, DatabaseConnectionDefaults::PRIMARY_INDEX);
        Hilos::$env = new ResetChangeLogEnv($this->previousEnv, $this->primaryName);
        Migration::setMigrationListPath($this->temporaryPath);
        Migration::setMigrationName('Schema');
        Seed::setSeedPath($this->temporaryPath . '/seeds');
    }

    protected function tearDown(): void
    {
        try {
            foreach (Database::getConfiguredIndices() as $index) {
                Database::close($index);
                Schema::reset($index);
            }
            if (isset($this->server)) {
                $this->server->query('DROP DATABASE IF EXISTS ' . ChangeLogDatabase::identifier($this->primaryName));
                $this->server->query('DROP DATABASE IF EXISTS ' . ChangeLogDatabase::identifier($this->journalName));
                $this->server->close();
            }
            if (is_dir($this->temporaryPath)) {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->temporaryPath, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                    $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
                }
                rmdir($this->temporaryPath);
            }
        } finally {
            Hilos::$env = $this->previousEnv;
            Hilos::$fs = $this->previousFs;
            Hilos::$cluster = $this->previousCluster;
            ResetChangeLogEnabledHilos::$filesystem = null;
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousAppClass);
            foreach ($this->previousMigration as $property => $value) {
                new ReflectionProperty(Migration::class, $property)->setValue(null, $value);
            }
            new ReflectionProperty(Seed::class, 'seedPath')->setValue(null, $this->previousSeedPath);
            new ReflectionProperty(Database::class, 'configurations')->setValue(null, $this->previousConfigurations);
            new ReflectionProperty(Database::class, 'databaseBindings')->setValue(null, $this->previousDatabaseBindings);
            new ReflectionProperty(Database::class, 'transactionIndex')->setValue(null, $this->previousTransactionIndex);
            foreach ($this->previousConnected as $index) {
                Database::connect($index);
            }
            new ReflectionProperty(Database::class, 'currentIndex')->setValue(null, $this->previousIndex);
            parent::tearDown();
        }
    }

    public function testRepeatedFeatureResetClearsBothDatabasesAndPreparesPartitions(): void
    {
        $this->resetWith(ResetChangeLogEnabledHilos::class);
        $this->assertPreparedPair();
        self::assertDirectoryDoesNotExist($this->temporaryPath . '/archive');

        Database::sqlRun('INSERT INTO `reset_fixture` VALUES (2)');
        $journal = ChangeLogDatabase::identifier($this->journalName);
        Database::sqlRun("INSERT INTO {$journal}.`hilos_change_log_table` (`name`) VALUES ('old-row')");
        Database::sqlRun("INSERT INTO {$journal}.`hilos_change_log_receipt` (`created_at`, `channel`, `action`) "
            . "VALUES (TIMESTAMPDIFF(MICROSECOND, '1970-01-01 00:00:00', UTC_TIMESTAMP(6)) DIV 1000, 'agent', 'old-operation')");
        Database::sqlRun("INSERT INTO {$journal}.`hilos_change_log_batch` (`month`, `state`) VALUES ('2026-08', 'archived')");
        Database::sqlRun("CREATE TABLE {$journal}.`stale_fixture` (`id` INT)");

        $archive = $this->temporaryPath . '/archive';
        mkdir($archive . '/stray', 0777, true);
        file_put_contents($archive . '/2026-08.v1.jsonl.gz', 'data');
        file_put_contents($archive . '/2026-09.v1.jsonl.gz.part', 'partial');
        file_put_contents($archive . '/stray/leftover', 'leftover');
        file_put_contents($archive . '/.gitignore', "*\n!.gitignore\n");
        file_put_contents($archive . '/.gitkeep', '');
        file_put_contents($archive . '/' . ClusterDirectoryMarker::FILE_NAME, "cluster\n");

        $files = $this->temporaryPath . '/files';
        mkdir($files, 0777, true);
        file_put_contents($files . '/sentinel.txt', 'sentinel');

        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);

        $output = $this->resetWith(ResetChangeLogEnabledHilos::class);
        $this->assertPreparedPair();
        Database::sql('SELECT `id` FROM `reset_fixture` ORDER BY `id`');
        self::assertSame([1], array_map(intval(...), array_column(Database::rows(), 'id')));
        foreach (self::JOURNAL_TABLES as $table) {
            Database::sql("SELECT COUNT(*) AS n FROM {$journal}.`{$table}`");
            self::assertSame(0, (int)Database::field('n'));
        }

        $remaining = array_values(array_diff(scandir($archive), ['.', '..']));
        sort($remaining);
        $expected = ['.gitkeep', '.gitignore', ClusterDirectoryMarker::FILE_NAME];
        sort($expected);
        self::assertSame($expected, $remaining);

        self::assertFileExists($files . '/sentinel.txt');
        self::assertSame('sentinel', file_get_contents($files . '/sentinel.txt'));
        self::assertStringContainsString('emptied: 4 path(s) removed.', $output);
    }

    /** @param string $failure Refusal mode */
    #[DataProvider('archiveCleanupFailures')]
    public function testArchiveCleanupRefusalLeavesThePairIntact(string $failure): void
    {
        ResetChangeLogEnabledHilos::$filesystem = new ResetChangeLogFsContext($this->temporaryPath, DirectoryScope::CLUSTER);
        $this->resetWith(ResetChangeLogEnabledHilos::class);
        $this->assertPreparedPair();

        Database::sqlRun('INSERT INTO `reset_fixture` VALUES (2)');
        $journal = ChangeLogDatabase::identifier($this->journalName);
        Database::sqlRun("INSERT INTO {$journal}.`hilos_change_log_batch` (`month`, `state`) VALUES ('2026-08', 'archived')");

        $archive = $this->temporaryPath . '/archive';
        if ($failure === 'null') {
            ResetChangeLogEnabledHilos::$filesystem = null;
        } elseif ($failure === 'missing') {
            ResetChangeLogEnabledHilos::$filesystem = new ResetChangeLogFsContext($this->temporaryPath, null);
        } elseif ($failure === 'node') {
            ResetChangeLogEnabledHilos::$filesystem = new ResetChangeLogFsContext($this->temporaryPath, DirectoryScope::NODE);
        } else {
            if (!is_dir($archive)) {
                mkdir($archive, 0777, true);
            }
            symlink($this->temporaryPath . '/missing-target', $archive . '/undeletable');
        }

        Hilos::$fs = null;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, ResetChangeLogEnabledHilos::class);
        new ReflectionProperty(Migration::class, 'initialized')->setValue(null, []);

        ob_start();
        try {
            if (in_array($failure, ['null', 'missing', 'node'], true)) {
                $exception = null;
                try {
                    (new DbTestResetCommand())->execute([], []);
                } catch (DirectoryNotFoundException | InvalidTopologyException $caught) {
                    $exception = $caught;
                }
                self::assertInstanceOf(
                    $failure === 'node' ? InvalidTopologyException::class : DirectoryNotFoundException::class,
                    $exception,
                );
            } else {
                self::assertSame(ExitCode::ERROR, (new DbTestResetCommand())->execute([], []));
                self::assertStringContainsString($archive . '/undeletable', ob_get_contents());
            }
        } finally {
            $output = ob_get_clean();
        }

        self::assertStringNotContainsString('Done.', $output);
        $primary = ChangeLogDatabase::identifier($this->primaryName);
        self::assertSame(
            [['id' => '1'], ['id' => '2']],
            $this->server->query("SELECT `id` FROM {$primary}.`reset_fixture` ORDER BY `id`")->fetch_all(MYSQLI_ASSOC),
        );
        self::assertSame(
            [['month' => '2026-08', 'state' => 'archived']],
            $this->server->query("SELECT `month`, `state` FROM {$journal}.`hilos_change_log_batch`")->fetch_all(MYSQLI_ASSOC),
        );
    }

    /** @return array<string, array{string}> Refusals that must precede DROP */
    public static function archiveCleanupFailures(): array
    {
        return [
            'null FS' => ['null'],
            'missing registration' => ['missing'],
            'node scope' => ['node'],
            'entry cannot be removed' => ['dangling'],
        ];
    }

    public function testAProjectWithAnalyticsEmptiesBothDirectoriesBeforeTheDrop(): void
    {
        ResetChangeLogEnabledHilos::$filesystem = new ResetChangeLogFsContext($this->temporaryPath, DirectoryScope::CLUSTER);

        $journalDir = $this->temporaryPath . '/journal/test/node';
        mkdir($journalDir, 0777, true);
        file_put_contents($journalDir . '/node-record.jsonl', "record\n");

        $archiveDir = $this->temporaryPath . '/archive';
        mkdir($archiveDir, 0777, true);
        file_put_contents($archiveDir . '/2026-08.v1.jsonl.gz', "archive\n");

        $output = $this->resetWith(ResetChangeLogWithAnalyticsHilos::class);

        self::assertSame([], array_values(array_diff(scandir($journalDir), ['.', '..'])));
        self::assertSame([], array_values(array_diff(scandir($archiveDir), ['.', '..'])));
        self::assertStringContainsString("Analytics journal {$journalDir} emptied: 1 path(s) removed.\n", $output);
        self::assertStringContainsString("Change log archive {$archiveDir} emptied: 1 path(s) removed.\n", $output);
    }

    public function testPrimaryOnlyResetLeavesSecondaryDatabaseAndConnectionUntouched(): void
    {
        unlink($this->temporaryPath . '/Schema/002_journal.sql');
        $journal = ChangeLogDatabase::identifier($this->journalName);
        $this->server->query('CREATE DATABASE ' . $journal . ' ' . DatabaseConnectionDefaults::createDatabaseCharsetClause());
        $this->server->query("CREATE TABLE {$journal}.`sentinel` (`id` INT NOT NULL)");
        $this->server->query("INSERT INTO {$journal}.`sentinel` VALUES (73)");
        Database::configure(ChangeLogDatabase::CONNECTION_INDEX,
            Hilos::$env[EnvConstants::DB_HOST]->string(), 'root', Hilos::$env[EnvConstants::DB_ROOT_PASSWORD]->string(),
            $this->journalName, Hilos::$env[EnvConstants::DB_PORT]->int(), DatabaseConnectionDefaults::CHARSET);
        Database::connect(ChangeLogDatabase::CONNECTION_INDEX);
        $configuration = Database::getConnectionConfig(ChangeLogDatabase::CONNECTION_INDEX);
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);

        $archive = $this->temporaryPath . '/archive';
        mkdir($archive, 0777, true);
        file_put_contents($archive . '/sentinel.txt', 'sentinel');

        $this->resetWith(ResetChangeLogDisabledHilos::class);
        self::assertNull(Hilos::$fs);
        self::assertFileExists($archive . '/sentinel.txt');
        self::assertSame('sentinel', file_get_contents($archive . '/sentinel.txt'));
        self::assertSame($configuration, Database::getConnectionConfig(ChangeLogDatabase::CONNECTION_INDEX));
        self::assertTrue(Database::isConnected(ChangeLogDatabase::CONNECTION_INDEX));
        self::assertSame([['id' => '73']], $this->server->query("SELECT `id` FROM {$journal}.`sentinel`")->fetch_all(MYSQLI_ASSOC));
        self::assertSame(DatabaseConnectionDefaults::PRIMARY_INDEX, Database::getCurrentIndex());
    }

    /** @param class-string<Hilos> $facade Feature declaration for this CLI invocation */
    private function resetWith(string $facade): string
    {
        Hilos::$fs = null;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $facade);
        // Each real CLI invocation begins with an empty migration initialization cache.
        new ReflectionProperty(Migration::class, 'initialized')->setValue(null, []);
        ob_start();
        try {
            self::assertSame(ExitCode::SUCCESS, (new DbTestResetCommand())->execute([], []));
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function assertPreparedPair(): void
    {
        self::assertSame(DatabaseConnectionDefaults::PRIMARY_INDEX, Database::getCurrentIndex());
        self::assertSame($this->primaryName, Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX)->database);
        self::assertSame($this->journalName, Database::getConnectionConfig(ChangeLogDatabase::CONNECTION_INDEX)->database);
        Database::sql('SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME',
            [$this->journalName]);
        self::assertSame(self::JOURNAL_TABLES, array_column(Database::rows(), 'name'));
        foreach (ChangeLogPartitions::TABLES as $table) {
            Database::sql('SELECT PARTITION_NAME AS name FROM information_schema.PARTITIONS '
                . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY PARTITION_ORDINAL_POSITION', [$this->journalName, $table]);
            $partitions = array_column(Database::rows(), 'name');
            self::assertCount(26, $partitions);
            self::assertSame('p' . gmdate('Ym'), $partitions[0]);
            self::assertSame('p_future', $partitions[25]);
        }
    }
}

/** Env values for the fixture's isolated pair; the suite's connection is only read. */
final class ResetChangeLogEnv extends EnvAccessor
{
    public function __construct(private readonly EnvAccessor $source, private readonly string $database)
    {
        parent::__construct();
    }

    /**
     * @param string $key Env key
     * @return mixed Fixture override or the suite value
     */
    public function effectiveValueFor(string $key): mixed
    {
        return match ($key) {
            EnvConstants::APP_ENV->name => 'test',
            EnvConstants::DB_DATABASE->name => $this->database,
            EnvConstants::DB_USERNAME->name => 'root',
            EnvConstants::DB_PASSWORD->name => $this->source[EnvConstants::DB_ROOT_PASSWORD]->string(),
            default => $this->source->effectiveValueFor($key),
        };
    }
}

class ResetChangeLogEnabledHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::CHANGE_LOG];

    /** @var ?FsContext Factory result configured by the case */
    public static ?FsContext $filesystem = null;

    /** @return ?FsContext Case's registered filesystem, or null to reproduce missing FS */
    protected static function createFs(): ?FsContext
    {
        return self::$filesystem;
    }

    /** @return HilosDbContext Unused facade data context */
    protected static function createDb(): HilosDbContext
    {
        return new ResetChangeLogDbContext();
    }
}

final class ResetChangeLogDisabledHilos extends ResetChangeLogEnabledHilos
{
    protected const array FEATURES = [];

    /** @return ?FsContext Never initialized without Change Log */
    protected static function createFs(): ?FsContext
    {
        throw new LogicException('A reset without Change Log must not initialize FS');
    }
}

final class ResetChangeLogWithAnalyticsHilos extends ResetChangeLogEnabledHilos
{
    protected const array FEATURES = [HilosFeature::ANALYTICS, HilosFeature::CHANGE_LOG];
}

final class ResetChangeLogFsContext extends FsContext
{
    /**
     * @param string $root Fixture FS root
     * @param ?DirectoryScope $archiveScope Archive owner, or null for missing registration
     */
    public function __construct(private readonly string $root, private readonly ?DirectoryScope $archiveScope)
    {
    }

    /** Registers the fixture's archive, journal, and independent cluster directories. */
    public function configure(): void
    {
        if ($this->archiveScope !== null) {
            $this->registerDirectory(self::CHANGE_LOG_ARCHIVE, $this->root . '/archive', $this->archiveScope);
        }
        $this->registerDirectory(self::ANALYTICS_JOURNAL, $this->root . '/journal', DirectoryScope::NODE);
        $this->registerDirectory(self::FILES, $this->root . '/files', DirectoryScope::CLUSTER);
        $this->setTmpPath($this->root . '/tmp', DirectoryScope::CLUSTER);
    }
}

final class ResetChangeLogDbContext extends HilosDbContext
{
    /** The reset command does not initialize the facade's data context. */
    public function configure(): void
    {
    }
}
