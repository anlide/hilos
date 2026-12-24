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

/** The delivered analytics change adds independent actor evidence and nullable keys for linking existing facts. */
final class AnalyticsActionActorMigrationIntegrationTest extends FrameworkIntegrationTestCase
{
    use RunsDeliveredAnalyticsMigrations;

    private const string RUN_END_CHANGE = '20261224043202952646_HIL-2742_ws_run_end';
    private const string ACTION_ACTOR_CHANGE = '20261224083805967413_HIL-2743_action_actor';

    /** @var list<string> Analytics changes in the preceding schema, oldest first */
    private const array PREVIOUS_CHANGES = [
        '20261109185924000000_HIL-1927_analytics_signed_moments',
        '20261222121537514216_HIL-2662_browser_entry',
        '20261223145724237893_HIL-2663_api_request_client_details',
        '20261223234011116494_HIL-2664_setting_change',
        self::RUN_END_CHANGE,
    ];

    public function testUpDownUpKeepsEarlierFactsAndMatchesTheStub(): void
    {
        $clean = [];
        $this->onDisposableDatabase(function () use (&$clean): void {
            $this->runScript(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_analytics.sql');
            $clean = $this->tableDefinitions();
        });

        $this->onDisposableDatabase(function (string $track) use ($clean): void {
            $catalog = new FrameworkMigrationCatalog(new FrameworkSchemaCatalog());
            $previousIndex = 0;
            foreach (self::PREVIOUS_CHANGES as $change) {
                $previousIndex = $this->copyDeliveredPair($track, $catalog, $change);
            }
            $addedIndex = $this->copyDeliveredPair($track, $catalog, self::ACTION_ACTOR_CHANGE);
            $this->createOriginalAnalyticsTables();
            $this->assertSame(count(self::PREVIOUS_CHANGES), Migration::migrateUp($previousIndex));
            $this->assertMigrationCycle($previousIndex, $addedIndex, $clean);
        });
    }

    public function testEveryProjectCarriesOneVerifiedPairAndARepeatPlansNothing(): void
    {
        $schema = new FrameworkSchemaCatalog();
        $catalog = new FrameworkMigrationCatalog($schema);
        $installer = new FrameworkMigrationInstaller($schema, $catalog);
        $previous = $catalog->part(self::RUN_END_CHANGE, 'analytics');
        $source = $catalog->part(self::ACTION_ACTOR_CHANGE, 'analytics');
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

    /**
     * Both old facts and their original constraints survive the round trip, while the added links
     * and evidence disappear at downgrade.
     *
     * @param array<string, string> $clean Changed tables built from the current stub
     */
    private function assertMigrationCycle(int $previousIndex, int $addedIndex, array $clean): void
    {
        $actionKey = '00112233445566778899aabbccddeeff';
        $pageKey = 'ffeeddccbbaa99887766554433221100';
        Database::sql("INSERT INTO `hilos_analytics_ws_connection` (`accept_key`, `opened_ts`) VALUES ('connection', -1500)");
        $connectionId = Database::lastInsertId();
        Database::sql("INSERT INTO `hilos_analytics_action_name` (`name`, `created_ts`) VALUES ('save', -1500)");
        $actionNameId = Database::lastInsertId();
        Database::sql(
            'INSERT INTO `hilos_analytics_user_action` (`action_key`, `ws_connection_id`, `action_name_id`, `created_ts`) '
            . 'VALUES (UNHEX(?), ?, ?, -1000)',
            [$actionKey, $connectionId, $actionNameId],
        );
        Database::sql(
            "INSERT INTO `hilos_analytics_person_event` (`user_id`, `event_kind`, `action_name_id`, `created_ts`) "
            . "VALUES (27, 'action', ?, -1000), (27, 'action', ?, -1000)",
            [$actionNameId, $actionNameId],
        );

        $readActions = 'SELECT * FROM `hilos_analytics_user_action` ORDER BY `id`';
        $readEvents = 'SELECT * FROM `hilos_analytics_person_event` ORDER BY `id`';
        $readActors = 'SELECT * FROM `hilos_analytics_user_action_actor` ORDER BY `id`';
        $actions = Database::sql($readActions)->rows();
        $events = Database::sql($readEvents)->rows();
        $this->assertCount(1, $actions);
        $this->assertCount(2, $events);
        $previous = [
            'hilos_analytics_user_action' => $this->tableDefinition('hilos_analytics_user_action'),
            'hilos_analytics_person_event' => $this->tableDefinition('hilos_analytics_person_event'),
        ];
        $upgradedActions = [[...$actions[0], 'page_key' => null]];
        $upgradedEvents = array_map(static fn (array $row): array => [...$row, 'action_key' => null], $events);

        $this->assertSame(1, Migration::migrateUp($addedIndex));
        $this->assertSame($clean, $this->tableDefinitions());
        $this->assertSame($upgradedActions, Database::sql($readActions)->rows());
        $this->assertSame($upgradedEvents, Database::sql($readEvents)->rows());
        $this->assertSame([], Database::sql($readActors)->rows());
        $this->assertStringContainsString('KEY `idx_ha_user_action_page_key` (`page_key`,`ws_connection_id`)', $clean['hilos_analytics_user_action']);
        $this->assertStringContainsString('UNIQUE KEY `uk_ha_person_event_action_key` (`action_key`)', $clean['hilos_analytics_person_event']);
        $actorDefinition = $clean['hilos_analytics_user_action_actor'];
        $this->assertStringContainsString('UNIQUE KEY `uk_ha_user_action_actor_key` (`action_key`)', $actorDefinition);
        $this->assertStringNotContainsString('FOREIGN KEY', $actorDefinition);

        Database::sql(
            'INSERT INTO `hilos_analytics_user_action_actor` (`action_key`, `actor_kind`, `user_id`, `created_ts`) '
            . "VALUES (UNHEX(?), 'user', 27, -1000)",
            [$actionKey],
        );
        Database::sql('UPDATE `hilos_analytics_user_action` SET `page_key` = UNHEX(?) WHERE `id` = ?', [$pageKey, $actions[0]['id']]);
        Database::sql('UPDATE `hilos_analytics_person_event` SET `action_key` = UNHEX(?) WHERE `id` = ?', [$actionKey, $events[0]['id']]);
        $this->assertSame(hex2bin($pageKey), Database::sql($readActions)->field('page_key'));
        $this->assertSame(hex2bin($actionKey), Database::sql($readEvents)->field('action_key'));
        $actors = Database::sql($readActors)->rows();
        $this->assertCount(1, $actors);
        $this->assertSame(hex2bin($actionKey), $actors[0]['action_key']);
        $this->assertSame(-1000, (int) $actors[0]['created_ts']);

        $this->assertSame(1, Migration::migrateDown($previousIndex));
        $this->assertSame($actions, Database::sql($readActions)->rows());
        $this->assertSame($events, Database::sql($readEvents)->rows());
        foreach ($previous as $table => $definition) {
            $this->assertSame($definition, $this->tableDefinition($table));
        }
        $this->assertNull(Database::sql("SHOW TABLES LIKE 'hilos_analytics_user_action_actor'")->row());

        $this->assertSame(1, Migration::migrateUp($addedIndex));
        $this->assertSame($clean, $this->tableDefinitions());
        $this->assertSame($upgradedActions, Database::sql($readActions)->rows());
        $this->assertSame($upgradedEvents, Database::sql($readEvents)->rows());
        $this->assertSame([], Database::sql($readActors)->rows());
    }

    /** @return array<string, string> Changed tables as MySQL describes them, by table name */
    private function tableDefinitions(): array
    {
        return [
            'hilos_analytics_user_action' => $this->tableDefinition('hilos_analytics_user_action'),
            'hilos_analytics_person_event' => $this->tableDefinition('hilos_analytics_person_event'),
            'hilos_analytics_user_action_actor' => $this->tableDefinition('hilos_analytics_user_action_actor'),
        ];
    }

    /** Columns, types and keys without the counter of the next id. */
    private function tableDefinition(string $table): string
    {
        $definition = (string) Database::sql("SHOW CREATE TABLE `{$table}`")->field('Create Table');

        return preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition);
    }
}
