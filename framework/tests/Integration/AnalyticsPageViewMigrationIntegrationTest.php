<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Database\Database;
use Hilos\Database\Migration;
use Hilos\Database\Migration\FrameworkMigrationCatalog;
use Hilos\Database\Migration\FrameworkMigrationInstaller;
use Hilos\Database\Migration\FrameworkMigrationOrigin;
use Hilos\Database\Migration\FrameworkMigrationProject;
use Hilos\Database\Migration\FrameworkMigrationProjectRegistry;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Fs\FsPath;
use Hilos\Utils\Helpers\RandomHelper;

/** The delivered analytics change adds one table that keeps every page view, leaving the earlier facts as they were. */
final class AnalyticsPageViewMigrationIntegrationTest extends FrameworkIntegrationTestCase
{
    use RunsDeliveredAnalyticsMigrations;

    private const string ACTION_ACTOR_CHANGE = '20261224083805967413_HIL-2743_action_actor';
    private const string PAGE_VIEW_CHANGE = '20261224175013306969_HIL-2744_page_view';

    /** @var list<string> Analytics changes in the preceding schema, oldest first */
    private const array PREVIOUS_CHANGES = [
        '20261109185924000000_HIL-1927_analytics_signed_moments',
        '20261222121537514216_HIL-2662_browser_entry',
        '20261223145724237893_HIL-2663_api_request_client_details',
        '20261223234011116494_HIL-2664_setting_change',
        '20261224043202952646_HIL-2742_ws_run_end',
        self::ACTION_ACTOR_CHANGE,
    ];

    /** @var list<string> Tables holding the facts a page view is recorded beside */
    private const array EARLIER_TABLES = [
        'hilos_analytics_page',
        'hilos_analytics_page_params',
        'hilos_analytics_ws_connection',
        'hilos_analytics_page_session',
    ];

    public function testUpDownUpKeepsEarlierFactsAndMatchesTheStub(): void
    {
        $clean = '';
        $this->onDisposableDatabase(function () use (&$clean): void {
            $this->runScript(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_analytics.sql');
            $clean = $this->tableDefinition('hilos_analytics_page_view');
        });
        $this->assertStringContainsString('UNIQUE KEY `uk_ha_page_view_source` (`page_key`,`view_no`)', $clean);
        $this->assertStringContainsString('KEY `idx_ha_page_view_opening` (`page_opening_key`)', $clean);
        $this->assertStringContainsString('KEY `idx_ha_page_view_params` (`page_params_id`)', $clean);
        $this->assertStringContainsString(
            'CONSTRAINT `fk_ha_page_view_params` FOREIGN KEY (`page_params_id`) '
            . 'REFERENCES `hilos_analytics_page_params` (`id`) ON DELETE SET NULL',
            $clean,
        );

        $this->onDisposableDatabase(function (string $track) use ($clean): void {
            $catalog = new FrameworkMigrationCatalog(new FrameworkSchemaCatalog());
            $previousIndex = 0;
            foreach (self::PREVIOUS_CHANGES as $change) {
                $previousIndex = $this->copyDeliveredPair($track, $catalog, $change);
            }
            $addedIndex = $this->copyDeliveredPair($track, $catalog, self::PAGE_VIEW_CHANGE);
            $this->createOriginalAnalyticsTables();
            $this->assertSame(count(self::PREVIOUS_CHANGES), Migration::migrateUp($previousIndex));
            $this->assertEmptyCycle($previousIndex, $addedIndex, $clean);
            $this->assertFilledCycle($previousIndex, $addedIndex, $clean);
        });
    }

    public function testEveryProjectCarriesOneVerifiedPairAndARepeatPlansNothing(): void
    {
        $schema = new FrameworkSchemaCatalog();
        $catalog = new FrameworkMigrationCatalog($schema);
        $installer = new FrameworkMigrationInstaller($schema, $catalog);
        $previous = $catalog->part(self::ACTION_ACTOR_CHANGE, 'analytics');
        $source = $catalog->part(self::PAGE_VIEW_CHANGE, 'analytics');
        $this->assertSame([$previous->key()], $source->requires);
        $this->assertFalse($source->introducesUnit);
        $catalog->verifyCurrentStubs(['analytics']);

        $projects = FrameworkMigrationProjectRegistry::load(dirname(__DIR__, 3) . '/framework-projects.json');
        $this->assertCount(13, $projects);
        foreach ($projects as $project) {
            $indices = [];
            $pairs = [];
            foreach ($installer->readTrack($project, requireComplete: true) as $entry) {
                foreach ($entry->origin?->parts ?? [] as $part) {
                    $indices[$part->key()] = $entry->index;
                    if ($part->key() === $source->key()) {
                        $pairs[] = $entry;
                    }
                }
            }

            $this->assertContains('analytics', array_column($schema->selectedUnits($project->facade), 'key'), $project->root);
            $this->assertArrayHasKey($previous->key(), $indices, $project->root);
            $this->assertCount(1, $pairs, $project->root);
            [$pair] = $pairs;
            $this->assertGreaterThan($indices[$previous->key()], $pair->index, $project->root);
            $this->assertSame(FrameworkMigrationOrigin::CHANGE, $pair->origin->kind, $project->root);
            $this->assertSame(['analytics'], $pair->origin->units, $project->root);
            $this->assertSame($source->toArray(), $pair->origin->parts[0]->toArray(), $project->root);
            $this->assertRepeatPlansNothing($installer, $project);
        }
    }

    /** The installer locks the track it plans, so use a writable copy of the delivered files. */
    private function assertRepeatPlansNothing(FrameworkMigrationInstaller $installer, FrameworkMigrationProject $project): void
    {
        $copy = sys_get_temp_dir() . '/hilos-analytics-track-' . RandomHelper::secureHex(6);
        FsPath::ensureDirectory($copy, 0700);
        try {
            foreach (FsPath::entries($project->root) as $file) {
                if (str_ends_with($file, '.sql')) {
                    FsPath::copy($project->root . '/' . $file, $copy . '/' . $file);
                }
            }
            [$plan] = $installer->plan(new FrameworkMigrationProject($copy, $project->facade));
            $this->assertSame([], $plan->publications, $project->root);
        } finally {
            $this->removeFlatDirectory($copy);
        }
    }

    /** Over tables with no rows the change adds an empty table and its undo takes only that table away. */
    private function assertEmptyCycle(int $previousIndex, int $addedIndex, string $clean): void
    {
        $tables = $this->tableNames();

        $this->assertSame(1, Migration::migrateUp($addedIndex));
        $this->assertPageViewTable($clean);
        $this->assertSame(1, Migration::migrateDown($previousIndex));
        $this->assertSame($tables, $this->tableNames());
    }

    /**
     * Earlier rows survive the whole round trip. Page views keep a signed moment, lose only their
     * reference when the parameters they name are deleted, and disappear with their table.
     */
    private function assertFilledCycle(int $previousIndex, int $addedIndex, string $clean): void
    {
        $openingKey = '00112233445566778899aabbccddeeff';
        $pageKey = 'ffeeddccbbaa99887766554433221100';
        Database::sql("INSERT INTO `hilos_analytics_page` (`page_name`, `created_ts`) VALUES ('probe', -1500)");
        $pageId = Database::lastInsertId();
        $insertParams = 'INSERT INTO `hilos_analytics_page_params` (`sha1_hash`, `params_json`, `created_ts`) VALUES (UNHEX(SHA1(?)), ?, -1500)';
        Database::sql($insertParams, ['{"id":1}', '{"id":1}']);
        $sessionParamsId = Database::lastInsertId();
        Database::sql($insertParams, ['{"id":2}', '{"id":2}']);
        $viewParamsId = Database::lastInsertId();
        Database::sql("INSERT INTO `hilos_analytics_ws_connection` (`accept_key`, `opened_ts`) VALUES ('connection', -2000)");
        $connectionId = Database::lastInsertId();
        Database::sql(
            'INSERT INTO `hilos_analytics_page_session` (`session_key`, `ws_connection_id`, `page_id`, `page_params_id`, `opened_ts`) '
            . 'VALUES (UNHEX(?), ?, ?, ?, -1500)',
            [$pageKey, $connectionId, $pageId, $sessionParamsId],
        );
        $earlier = $this->earlierRows();
        $tables = $this->tableNames();

        $this->assertSame(1, Migration::migrateUp($addedIndex));
        $this->assertPageViewTable($clean);
        $this->assertSame($earlier, $this->earlierRows());

        Database::sql(
            'INSERT INTO `hilos_analytics_page_view` '
            . '(`page_key`, `view_no`, `page_opening_key`, `page_view_kind`, `page_params_id`, `created_ts`) '
            . "VALUES (UNHEX(?), 1, UNHEX(?), 'open', ?, -1500), (UNHEX(?), 2, UNHEX(?), 'change', NULL, -1000)",
            [$pageKey, $openingKey, $viewParamsId, $pageKey, $openingKey],
        );
        $readViews = 'SELECT * FROM `hilos_analytics_page_view` ORDER BY `view_no`';
        $views = Database::sql($readViews)->rows();
        $this->assertSame(['-1500', '-1000'], array_map('strval', array_column($views, 'created_ts')));
        $this->assertSame((string) $viewParamsId, (string) $views[0]['page_params_id']);

        Database::sql('DELETE FROM `hilos_analytics_page_params` WHERE `id` = ?', [$viewParamsId]);
        $this->assertSame([[...$views[0], 'page_params_id' => null], $views[1]], Database::sql($readViews)->rows());
        $earlierWithoutViewParams = $this->earlierRows();

        $this->assertSame(1, Migration::migrateDown($previousIndex));
        $this->assertSame($tables, $this->tableNames());
        $this->assertSame($earlierWithoutViewParams, $this->earlierRows());

        $this->assertSame(1, Migration::migrateUp($addedIndex));
        $this->assertPageViewTable($clean);
        $this->assertSame($earlierWithoutViewParams, $this->earlierRows());
    }

    /** The upgraded table has the shape the current stub builds and no rows of its own. */
    private function assertPageViewTable(string $clean): void
    {
        $this->assertSame($clean, $this->tableDefinition('hilos_analytics_page_view'));
        $this->assertSame([], Database::sql('SELECT `id` FROM `hilos_analytics_page_view`')->rows());
        $this->assertSame([
            ['id', 'bigint unsigned', 'NO', 'auto_increment'],
            ['page_key', 'binary(16)', 'NO', ''],
            ['view_no', 'int unsigned', 'NO', ''],
            ['page_opening_key', 'binary(16)', 'NO', ''],
            ['page_view_kind', 'varchar(16)', 'NO', ''],
            ['page_params_id', 'bigint unsigned', 'YES', ''],
            ['created_ts', 'bigint', 'NO', ''],
        ], array_map(static fn (array $column): array => [
            $column['Field'],
            preg_replace('/\A(bigint|int)\(\d+\)/', '$1', $column['Type']),
            $column['Null'],
            $column['Extra'],
        ], Database::sql('SHOW COLUMNS FROM `hilos_analytics_page_view`')->rows()));
    }

    /** @return array<string, list<array<string, mixed>>> Every row of the earlier tables, by table name */
    private function earlierRows(): array
    {
        $rows = [];
        foreach (self::EARLIER_TABLES as $table) {
            $rows[$table] = Database::sql("SELECT * FROM `{$table}` ORDER BY `id`")->rows();
        }

        return $rows;
    }

    /** @return list<string> Names of every table of the disposable database, sorted */
    private function tableNames(): array
    {
        return array_column(Database::sql(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME',
        )->rows(), 'TABLE_NAME');
    }

    /** Columns, types and keys without the counter of the next id. */
    private function tableDefinition(string $table): string
    {
        $definition = (string) Database::sql("SHOW CREATE TABLE `{$table}`")->field('Create Table');

        return preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition);
    }
}
