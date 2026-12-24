<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Database\Database;
use Hilos\Database\Migration;
use Hilos\Database\Migration\FrameworkMigrationCatalog;
use Hilos\Database\Migration\FrameworkMigrationInstaller;
use Hilos\Database\Migration\FrameworkMigrationOrigin;
use Hilos\Database\Migration\FrameworkMigrationPart;
use Hilos\Database\Migration\FrameworkMigrationProject;
use Hilos\Database\Migration\FrameworkMigrationProjectRegistry;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Fs\FsPath;
use Hilos\Utils\Helpers\RandomHelper;

/**
 * The change that gives a connection its launch columns and opens the table of ended launches: delivered
 * to every registered project, and run up, down and up over connections that were recorded before it.
 */
final class AnalyticsWsRunEndMigrationIntegrationTest extends FrameworkIntegrationTestCase
{
    use RunsDeliveredAnalyticsMigrations;

    private const string SETTING_CHANGE = '20261223234011116494_HIL-2664_setting_change';
    private const string RUN_END_CHANGE = '20261224043202952646_HIL-2742_ws_run_end';

    /** @var list<string> Analytics changes a project carries before this one, oldest first */
    private const array PREVIOUS_CHANGES = [
        '20261109185924000000_HIL-1927_analytics_signed_moments',
        '20261222121537514216_HIL-2662_browser_entry',
        '20261223145724237893_HIL-2663_api_request_client_details',
        self::SETTING_CHANGE,
    ];

    public function testEveryProjectCarriesThePairAfterTheChainAndARepeatPlansNothing(): void
    {
        $schema = new FrameworkSchemaCatalog();
        $catalog = new FrameworkMigrationCatalog($schema);
        $installer = new FrameworkMigrationInstaller($schema, $catalog);
        $previous = $catalog->part(self::SETTING_CHANGE, 'analytics');
        $source = $catalog->part(self::RUN_END_CHANGE, 'analytics');
        $this->assertSame([$previous->key()], $source->requires);
        $this->assertFalse($source->introducesUnit);
        $catalog->verifyCurrentStubs(['analytics']);

        $projects = FrameworkMigrationProjectRegistry::load(dirname(__DIR__, 3) . '/framework-projects.json');
        $this->assertCount(13, $projects);
        foreach ($projects as $project) {
            $origins = [];
            $entries = [];
            foreach ($installer->readTrack($project, requireComplete: true) as $entry) {
                if ($entry->origin === null) {
                    continue;
                }
                $origins[] = $entry->origin;
                foreach ($entry->origin->parts as $part) {
                    $entries[$part->key()] = $entry;
                }
            }
            $selected = array_column($schema->selectedUnits($project->facade), 'key');
            $this->assertContains('analytics', $selected, $project->root);
            $this->assertSame(
                $this->partRecords($catalog->partsForUnits($selected)),
                $this->partRecords($catalog->coveredParts($origins)),
                $project->root,
            );
            $delivered = $entries[$source->key()];
            $this->assertGreaterThan($entries[$previous->key()]->index, $delivered->index, $project->root);
            $this->assertSame(FrameworkMigrationOrigin::CHANGE, $delivered->origin->kind, $project->root);
            $this->assertSame([$source->toArray()], $this->partRecords($delivered->origin->parts), $project->root);
            $this->assertRepeatPlansNothing($installer, $project);
        }
    }

    public function testUpDownUpKeepsFilledConnectionsAndMatchesTheStub(): void
    {
        $clean = [];
        $this->onDisposableDatabase(function () use (&$clean): void {
            $this->runScript(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_analytics.sql');
            $clean = $this->tableDefinitions();
        });

        $this->onDisposableDatabase(function (string $track) use (&$clean): void {
            $catalog = new FrameworkMigrationCatalog(new FrameworkSchemaCatalog());
            $previousIndex = 0;
            foreach (self::PREVIOUS_CHANGES as $change) {
                $previousIndex = $this->copyDeliveredPair($track, $catalog, $change);
            }
            $runEndIndex = $this->copyDeliveredPair($track, $catalog, self::RUN_END_CHANGE);
            $this->createOriginalAnalyticsTables();
            $this->assertSame(count(self::PREVIOUS_CHANGES), Migration::migrateUp($previousIndex));
            $this->assertMigrationCycle($previousIndex, $runEndIndex, $clean);
        });
    }

    /**
     * The installer locks the track it plans, and the source tree may be mounted read-only, so the plan
     * is made over a copy of what was delivered.
     */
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
     * Connections recorded before the change keep every old value and learn nothing about a launch;
     * going down removes what the change added and nothing else.
     *
     * @param array<string, string> $clean Both tables as the stub builds them
     */
    private function assertMigrationCycle(int $previousIndex, int $runEndIndex, array $clean): void
    {
        Database::sql(
            'INSERT INTO `hilos_analytics_ws_connection` (`accept_key`, `opened_ipv4`, `opened_ipv6`, `opened_ts`, `closed_ts`) VALUES '
            . "('negative', INET_ATON('192.0.2.1'), NULL, -2000, -1500), "
            . "('zero', NULL, INET6_ATON('2001:db8::1'), 0, NULL), "
            . "('ordinary', NULL, NULL, 1766500000000, 1766500060000)",
        );
        $recorded = $this->connectionRows();
        $this->assertCount(3, $recorded);
        $previousDefinition = $this->tableDefinition('hilos_analytics_ws_connection');

        $this->assertSame(1, Migration::migrateUp($runEndIndex));
        $this->assertUpgraded($recorded, $clean);
        $runKey = '00112233445566778899aabbccddeeff';
        Database::sql(
            "UPDATE `hilos_analytics_ws_connection` SET `node_id` = 'standalone', `run_key` = UNHEX(?), `last_present_ts` = -1 "
            . "WHERE `accept_key` = 'ordinary'",
            [$runKey],
        );
        Database::sql(
            "INSERT INTO `hilos_analytics_ws_run_end` (`node_id`, `run_key`, `ended_by_ts`) VALUES ('standalone', UNHEX(?), -1)",
            [$runKey],
        );

        $this->assertSame(1, Migration::migrateDown($previousIndex));
        $this->assertSame($recorded, $this->connectionRows());
        $this->assertSame($previousDefinition, $this->tableDefinition('hilos_analytics_ws_connection'));
        $this->assertNull(Database::sql(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hilos_analytics_ws_run_end'",
        )->row());

        $this->assertSame(1, Migration::migrateUp($runEndIndex));
        $this->assertUpgraded($recorded, $clean);
        $this->assertSame([], Database::sql('SELECT `id` FROM `hilos_analytics_ws_run_end`')->rows());
    }

    /**
     * @param list<array<string, mixed>> $recorded Connection rows as they stood before the change
     * @param array<string, string> $clean Both tables as the stub builds them
     */
    private function assertUpgraded(array $recorded, array $clean): void
    {
        $this->assertSame(
            array_map(
                static fn (array $row): array => [...$row, 'node_id' => null, 'run_key' => null, 'last_present_ts' => null],
                $recorded,
            ),
            $this->connectionRows(),
        );
        $this->assertSame($clean, $this->tableDefinitions());
    }

    /** @return list<array<string, mixed>> Every stored connection, oldest first */
    private function connectionRows(): array
    {
        return Database::sql('SELECT * FROM `hilos_analytics_ws_connection` ORDER BY `id`')->rows();
    }

    /** @return array<string, string> Both tables of the change as MySQL describes them, by table name */
    private function tableDefinitions(): array
    {
        return [
            'hilos_analytics_ws_connection' => $this->tableDefinition('hilos_analytics_ws_connection'),
            'hilos_analytics_ws_run_end' => $this->tableDefinition('hilos_analytics_ws_run_end'),
        ];
    }

    /** Columns, types, NULLs and keys of one table, without the counter of its next id. */
    private function tableDefinition(string $table): string
    {
        $definition = (string) Database::sql("SHOW CREATE TABLE `{$table}`")->field('Create Table');

        return preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition);
    }

    /**
     * @param list<FrameworkMigrationPart> $parts
     * @return list<array<string, string>> The identity and digests of each part, in key order
     */
    private function partRecords(array $parts): array
    {
        usort($parts, static fn (FrameworkMigrationPart $left, FrameworkMigrationPart $right): int => $left->key() <=> $right->key());

        return array_map(static fn (FrameworkMigrationPart $part): array => $part->toArray(), $parts);
    }
}
