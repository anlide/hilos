<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Constants\EnvConstants;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionConfig;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Migration;
use Hilos\Database\Migration\FrameworkMigrationCatalog;
use Hilos\Database\Migration\FrameworkMigrationPart;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\MigrationSqlReader;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Utils\Helpers\RandomHelper;
use ReflectionProperty;

/** Delivered analytics changes run through the migrator on a disposable database with a track of its own. */
trait RunsDeliveredAnalyticsMigrations
{
    /**
     * Runs a case on an empty database of its own, the migrator pointed at an empty track. The database
     * and the track are removed, and the connection and the migrator's statics put back, however it ends.
     *
     * @param Closure(string $track): void $case Receives the directory delivered pairs are copied into
     */
    private function onDisposableDatabase(Closure $case): void
    {
        $database = 'hilos-analytics-migration-' . RandomHelper::secureHex(6);
        $migrationRoot = sys_get_temp_dir() . '/' . $database;
        $track = $migrationRoot . '/Schema';
        $previousMigration = [];
        foreach (['migrationListPath', 'migrationName', 'initialized'] as $name) {
            $property = new ReflectionProperty(Migration::class, $name);
            $previousMigration[$name] = $property->getValue();
        }
        $config = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $password = Hilos::$env[EnvConstants::DB_ROOT_PASSWORD]->string();

        FsPath::ensureDirectory($track, 0700);
        try {
            $this->reconnectPrimary($config, 'root', $password, $config->database);
            Database::sql("CREATE DATABASE `{$database}`");
            try {
                $this->reconnectPrimary($config, 'root', $password, $database);
                new ReflectionProperty(Migration::class, 'initialized')->setValue(null, []);
                Migration::setMigrationListPath($migrationRoot);
                Migration::setMigrationName('Schema');
                $case($track);
            } finally {
                Database::sql("DROP DATABASE `{$database}`");
                $this->reconnectPrimary($config, $config->user, $config->password, $config->database);
            }
        } finally {
            foreach ($previousMigration as $name => $value) {
                new ReflectionProperty(Migration::class, $name)->setValue(null, $value);
            }
            $this->removeFlatDirectory($track);
            FsPath::removeDirectory($migrationRoot);
        }
    }

    /** Copies both directions under their delivered number, which it returns, after verifying their provenance. */
    private function copyDeliveredPair(string $track, FrameworkMigrationCatalog $catalog, string $change): int
    {
        $source = $catalog->part($change, 'analytics');
        $stem = 'framework_change_' . hash('sha256', $source->key());
        $upFiles = glob(dirname(__DIR__, 3) . '/demo/chat/backend/Database/Migration/Schema/*_' . $stem . '.sql');
        $this->assertCount(1, $upFiles);
        [$up] = $upFiles;
        $down = substr($up, 0, -strlen('.sql')) . '_down.sql';
        $origin = $catalog->verifyPair(FsPath::read($up), FsPath::read($down));
        $this->assertSame([$source->toArray()], array_map(static fn (FrameworkMigrationPart $part): array => $part->toArray(), $origin->parts));
        FsPath::copy($up, $track . '/' . basename($up));
        FsPath::copy($down, $track . '/' . basename($down));

        return (int) strstr(basename($up), '_', true);
    }

    /** Builds the analytics tables as a project created them before the first framework change. */
    private function createOriginalAnalyticsTables(): void
    {
        $this->runScript(dirname(__DIR__, 3) . '/demo/tasks/backend/Database/Migration/Schema/048_create_hilos_analytics.sql');
    }

    /** Builds the clean tables as of one change: the current stub with every later change undone, newest first. */
    private function createCleanTablesThrough(FrameworkMigrationCatalog $catalog, string $change): void
    {
        $this->runScript(new FrameworkSchemaCatalog()->unit(FrameworkSchemaCatalog::ANALYTICS)->upPath);
        foreach (array_reverse($catalog->partsForUnits([FrameworkSchemaCatalog::ANALYTICS])) as $part) {
            if ($part->changeId === $change) {
                return;
            }
            $this->runSql($part->downSql);
        }
        $this->fail("The analytics schema has no change {$change}");
    }

    /** Runs every statement of one SQL file on the current connection. */
    private function runScript(string $path): void
    {
        $this->runSql(FsPath::read($path));
    }

    /** Runs every statement of one SQL text on the current connection. */
    private function runSql(string $sql): void
    {
        foreach (MigrationSqlReader::statements($sql) as $statement) {
            Database::sql($statement);
        }
    }

    /** Removes a directory that holds only files. */
    private function removeFlatDirectory(string $directory): void
    {
        foreach (FsPath::entries($directory) as $file) {
            FsPath::delete($directory . '/' . $file);
        }
        FsPath::removeDirectory($directory);
    }

    /** Replaces the primary link with one to another database of the same server. */
    private function reconnectPrimary(DatabaseConnectionConfig $server, string $user, string $password, string $database): void
    {
        $primary = DatabaseConnectionDefaults::PRIMARY_INDEX;
        Database::close($primary);
        Database::configure($primary, $server->host, $user, $password, $database, $server->port, $server->charset);
        Database::connect($primary);
    }
}
