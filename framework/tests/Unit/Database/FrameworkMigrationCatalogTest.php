<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database;

use Hilos\Cluster\Probe\ClusterProbe;
use Hilos\Cluster\Probe\DbProbeAgent;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Feature\Definition\AnalyticsFeature;
use Hilos\Core\Feature\Definition\ChangeLogFeature;
use Hilos\Core\Feature\FeatureDefinition;
use Hilos\Core\Feature\FeatureRegistry;
use Hilos\Core\Feature\FeatureRequirements;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Migration\FrameworkMigrationCatalog;
use Hilos\Database\Migration\FrameworkMigrationOrigin;
use Hilos\Database\Migration\FrameworkSchemaUnit;
use Hilos\Database\Schema\AnalyticsTables;
use Hilos\Database\Schema\FrameworkTablesWithoutEntity;
use Hilos\Hilos;
use Hilos\Runtime\View\Context\RtContext;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Metadata selection without a running facade, database or configured runtime. */
final class FrameworkMigrationCatalogTest extends TestCase
{
    public function testCoreIncludesBothEntityTablesAndAllFourBootstrapTables(): void
    {
        $units = new FrameworkSchemaCatalog()->selectedUnits(SchemaCoreHilos::class);

        $this->assertSame(
            ['migration', 'migration_claim', 'admin_view_mode_latch', 'database_marker', 'user', 'session'],
            array_column($units, 'key'),
        );
        $this->assertSame(
            ['migration', 'hilos_migration_claim', 'hilos_admin_view_mode_latch', 'hilos_database_marker', 'hilos_user', 'hilos_session'],
            array_merge(...array_column($units, 'tables')),
        );
        foreach ($units as $index => $unit) {
            $this->assertSame(DatabaseConnectionDefaults::PRIMARY_INDEX, $unit->connection);
            $this->assertSame($index < 4, $unit->bootstrapOwned);
            if ($unit->bootstrapOwned) {
                $this->assertNull($unit->upPath);
                $this->assertNull($unit->downPath);
            } else {
                $this->assertFileExists($unit->upPath);
                $this->assertFileExists($unit->downPath);
            }
        }
    }

    public function testRuntimeCircleDependsOnlyOnTheFactoryAndDoesNotInitializeTheFacade(): void
    {
        $runtimeBefore = Hilos::$rt;
        $databaseBefore = Hilos::$db;
        $envBefore = Hilos::$env;
        $appBefore = Hilos::appClass();

        $this->assertFalse(Hilos::usesRuntimeOf(SchemaCoreHilos::class));
        $this->assertTrue(Hilos::usesRuntimeOf(SchemaRuntimeHilos::class));
        $this->assertSame(
            ['migration', 'migration_claim', 'admin_view_mode_latch', 'database_marker', 'user', 'session', 'verifier_circle'],
            array_column(new FrameworkSchemaCatalog()->selectedUnits(SchemaRuntimeHilos::class), 'key'),
        );
        $this->assertSame($runtimeBefore, Hilos::$rt);
        $this->assertSame($databaseBefore, Hilos::$db);
        $this->assertSame($envBefore, Hilos::$env);
        $this->assertSame($appBefore, Hilos::appClass());
        $this->assertSame([], Hilos::featuresOf(SchemaRuntimeHilos::class));
    }

    public function testProbeStorageDependsOnTheWorkerRegistrationWithoutInitializingTheFacade(): void
    {
        $runtimeBefore = Hilos::$rt;
        $databaseBefore = Hilos::$db;
        $envBefore = Hilos::$env;
        $appBefore = Hilos::appClass();
        $catalog = new FrameworkSchemaCatalog();

        $this->assertTrue(ClusterProbe::registersDbProbe(SchemaDbProbeHilos::class));
        $this->assertFalse(ClusterProbe::registersDbProbe(SchemaProbeKeyOnlyHilos::class));
        $this->assertFalse(ClusterProbe::registersDbProbe(SchemaCoreHilos::class));
        $this->assertSame(
            ['migration', 'migration_claim', 'admin_view_mode_latch', 'database_marker', 'user', 'session', 'probe_value'],
            array_column($catalog->selectedUnits(SchemaDbProbeHilos::class), 'key'),
        );
        $this->assertSame(
            $catalog->selectedUnits(SchemaCoreHilos::class),
            $catalog->selectedUnits(SchemaProbeKeyOnlyHilos::class),
        );
        $unit = $catalog->unit('probe_value');
        $this->assertSame(['hilos_probe_value'], $unit->tables);
        $this->assertSame([], $unit->dependencies);
        $this->assertSame('create_hilos_probe_value.sql', basename($unit->upPath));
        $this->assertSame('create_hilos_probe_value_down.sql', basename($unit->downPath));
        $this->assertSame(DatabaseConnectionDefaults::PRIMARY_INDEX, $unit->connection);
        $this->assertFalse($unit->bootstrapOwned);
        $this->assertSame($runtimeBefore, Hilos::$rt);
        $this->assertSame($databaseBefore, Hilos::$db);
        $this->assertSame($envBefore, Hilos::$env);
        $this->assertSame($appBefore, Hilos::appClass());
    }

    public function testSharedVerificationRequirementSelectsOneUnit(): void
    {
        $keys = array_column(new FrameworkSchemaCatalog()->selectedUnits(SchemaAuthCodesHilos::class), 'key');

        $this->assertSame(1, count(array_keys($keys, 'user_verification', true)));
        $this->assertContains('identity', $keys);
        $this->assertContains('passkey_credential', $keys);
        $this->assertContains('webauthn_rp', $keys);
        $this->assertContains('user_merge', $keys);
        $this->assertContains('oauth_provider', $keys);
        $this->assertContains('legal_acceptance_export', $keys);
        $this->assertNotContains('verifier_circle', $keys);
        $this->assertCount(31, $keys);
    }

    public function testAuthSelectsCopyWithItsAssignmentDependencyAndCoreDoesNot(): void
    {
        $schema = new FrameworkSchemaCatalog();
        $auth = array_column($schema->selectedUnits(SchemaAuthCodesHilos::class), 'key');
        self::assertContains('account_merge_copy', $auth);
        self::assertContains('account_erasure_assignment', $auth);
        self::assertSame(['account_erasure_assignment'], $schema->unit('account_merge_copy')->dependencies);
        self::assertLessThan(array_search('account_merge_copy', $auth, true), array_search('account_erasure_assignment', $auth, true));
        self::assertNotContains('account_merge_copy', array_column($schema->selectedUnits(SchemaCoreHilos::class), 'key'));
    }

    public function testCopyIntroducingSourceAndCurrentStubsPassTheImmutableCanon(): void
    {
        $schema = new FrameworkSchemaCatalog();
        $catalog = new FrameworkMigrationCatalog($schema);
        $parts = [$catalog->part('20261116090449292760_HIL-1992_account_merge_copy', 'account_merge_copy')];
        self::assertSame('20261116090449292760_HIL-1992_account_merge_copy/account_merge_copy', $parts[0]->key());
        self::assertTrue($parts[0]->introducesUnit);
        self::assertSame([
            '20261109072435317522_HIL-1987_drop_account_erasure_tables/account_erasure_assignment',
        ], $parts[0]->requires);
        $unit = $schema->unit('account_merge_copy');
        self::assertSame(FrameworkMigrationOrigin::bodyHash(file_get_contents($unit->upPath)), $parts[0]->afterStubUpSha256);
        self::assertSame(FrameworkMigrationOrigin::bodyHash(file_get_contents($unit->downPath)), $parts[0]->afterStubDownSha256);
        $catalog->verifyCurrentStubs();
    }

    public function testAuthSelectsFenceWithItsAssignmentDependencyAndCoreDoesNot(): void
    {
        $schema = new FrameworkSchemaCatalog();
        $auth = array_column($schema->selectedUnits(SchemaAuthCodesHilos::class), 'key');
        self::assertContains('account_merge_fence', $auth);
        self::assertContains('account_erasure_assignment', $auth);
        self::assertSame(['account_erasure_assignment'], $schema->unit('account_merge_fence')->dependencies);
        self::assertLessThan(array_search('account_merge_fence', $auth, true), array_search('account_erasure_assignment', $auth, true));
        self::assertNotContains('account_merge_fence', array_column($schema->selectedUnits(SchemaCoreHilos::class), 'key'));
    }

    public function testFenceIntroducingSourceAndCurrentStubsPassTheImmutableCanon(): void
    {
        $schema = new FrameworkSchemaCatalog();
        $catalog = new FrameworkMigrationCatalog($schema);
        $parts = [$catalog->part('20261116191447189798_HIL-1993_account_merge_fence', 'account_merge_fence')];
        self::assertSame('20261116191447189798_HIL-1993_account_merge_fence/account_merge_fence', $parts[0]->key());
        self::assertTrue($parts[0]->introducesUnit);
        self::assertSame([
            '20261109072435317522_HIL-1987_drop_account_erasure_tables/account_erasure_assignment',
        ], $parts[0]->requires);
        $unit = $schema->unit('account_merge_fence');
        self::assertSame(FrameworkMigrationOrigin::bodyHash(file_get_contents($unit->upPath)), $parts[0]->afterStubUpSha256);
        self::assertSame(FrameworkMigrationOrigin::bodyHash(file_get_contents($unit->downPath)), $parts[0]->afterStubDownSha256);
        $catalog->verifyCurrentStubs();
    }

    public function testMetadataRequirementsAreTheSelectionSource(): void
    {
        $catalog = $this->catalogForRequirements(new FeatureRequirements(
            requiredDbTables: ['hilos_file_variant', 'hilos_user_verification', 'hilos_file_variant'],
        ));

        $this->assertSame(
            [
                'migration', 'migration_claim', 'admin_view_mode_latch', 'database_marker', 'user', 'session',
                'file', 'file_variant', 'user_verification',
            ],
            array_column($catalog->selectedUnits(SchemaSettingsHilos::class), 'key'),
        );
    }

    public function testImagesReadsItsFileDependencyFromFeatureRequirements(): void
    {
        $this->assertSame(
            ['migration', 'migration_claim', 'admin_view_mode_latch', 'database_marker', 'user', 'session', 'file', 'file_variant'],
            array_column(new FrameworkSchemaCatalog()->selectedUnits(SchemaImagesHilos::class), 'key'),
        );
    }

    public function testFeaturesWithoutDbTablesAddNoSchemaUnits(): void
    {
        $catalog = new FrameworkSchemaCatalog();

        $this->assertEquals($catalog->selectedUnits(SchemaCoreHilos::class), $catalog->selectedUnits(SchemaNoTablesHilos::class));
    }

    public function testModerationSelectsItsSchemaUnitsOnlyWhileItIsDeclared(): void
    {
        $catalog = new FrameworkSchemaCatalog();

        $this->assertSame(
            ['migration', 'migration_claim', 'admin_view_mode_latch', 'database_marker', 'user', 'session', 'moderation_rule', 'llm_provider_key'],
            array_column($catalog->selectedUnits(SchemaModerationHilos::class), 'key'),
        );
        $this->assertSame(
            ['migration', 'migration_claim', 'admin_view_mode_latch', 'database_marker', 'user', 'session'],
            array_column($catalog->selectedUnits(SchemaCoreHilos::class), 'key'),
        );
        $otherUnits = array_column($catalog->selectedUnits(SchemaNoModerationHilos::class), 'key');
        $this->assertNotContains('moderation_rule', $otherUnits);
        $this->assertNotContains('llm_provider_key', $otherUnits);
    }

    public function testContactsSelectsContactBlockThenContactOnlyWhileDeclared(): void
    {
        $catalog = new FrameworkSchemaCatalog();

        $this->assertSame(
            ['migration', 'migration_claim', 'admin_view_mode_latch', 'database_marker', 'user', 'session', 'setting', 'contact_block', 'contact'],
            array_column($catalog->selectedUnits(SchemaContactsHilos::class), 'key'),
        );
        $this->assertSame(['contact_block'], $catalog->unit('contact')->dependencies);

        foreach ([SchemaCoreHilos::class, SchemaNoContactsHilos::class] as $withoutContacts) {
            $keys = array_column($catalog->selectedUnits($withoutContacts), 'key');
            $this->assertNotContains('contact_block', $keys);
            $this->assertNotContains('contact', $keys);
        }
    }

    public function testI18nOrdersTheCountryBeforeTheLocaleStubThatAltersIt(): void
    {
        $units = new FrameworkSchemaCatalog()->selectedUnits(SchemaI18nHilos::class);

        $this->assertSame(
            [
                'migration', 'migration_claim', 'admin_view_mode_latch', 'database_marker', 'user', 'session',
                'language', 'country', 'locale', 'language_name', 'country_name', 'i18n_reflow', 'i18n_catalog_update', 'i18n_catalog_write',
            ],
            array_column($units, 'key'),
        );
        $byKey = array_column($units, null, 'key');
        $this->assertSame(['language', 'country'], $byKey['locale']->dependencies);
        $this->assertSame(['language', 'locale'], $byKey['language_name']->dependencies);
        $this->assertSame(['country', 'language', 'locale'], $byKey['country_name']->dependencies);
        $this->assertSame(['i18n_catalog_update'], $byKey['i18n_catalog_write']->dependencies);
    }

    /** The same aggregate covers raw facts and every visit Entity. */
    public function testAnalyticsRequirementKeepsAll43TablesInOneAggregate(): void
    {
        $sources = FrameworkTablesWithoutEntity::analyticsTables();
        $this->assertCount(35, $sources);
        $this->assertCount(39, FrameworkTablesWithoutEntity::tables());
        $this->assertContains('hilos_analytics_visit_input', $sources);
        $this->assertContains('hilos_analytics_journal_progress', $sources);
        $tables = AnalyticsTables::tables();
        $this->assertCount(43, $tables);
        $this->assertSame([
            ...$sources,
            'hilos_analytics_visit_head',
            'hilos_analytics_visit_snapshot',
            'hilos_analytics_visit_record',
            'hilos_analytics_visit_event',
            'hilos_analytics_visit_anchor',
            'hilos_analytics_visit_hold',
            'hilos_analytics_visit_user_trace',
            'hilos_analytics_visit_slice',
        ], $tables);
        $this->assertSame($tables, new AnalyticsFeature()->requirements()->requiredDbTables);
        $this->assertContains('hilos_analytics_browser_entry', $tables);
        $this->assertContains('hilos_analytics_setting_change', $tables);
        $this->assertContains('hilos_analytics_ws_run_end', $tables);
        $this->assertContains('hilos_analytics_user_action_actor', $tables);
        $this->assertContains('hilos_analytics_page_view', $tables);
        $this->assertNotContains('migration', $tables);
        $this->assertNotContains('hilos_migration_claim', $tables);
        $this->assertNotContains('hilos_admin_view_mode_latch', $tables);
        $this->assertNotContains('hilos_database_marker', $tables);

        $units = new FrameworkSchemaCatalog()->selectedUnits(SchemaAnalyticsHilos::class);
        $this->assertSame(
            ['migration', 'migration_claim', 'admin_view_mode_latch', 'database_marker', 'user', 'session', 'analytics'],
            array_column($units, 'key'),
        );
        $analytics = $units[array_key_last($units)];
        $this->assertSame($tables, $analytics->tables);
        $this->assertSame('create_hilos_analytics.sql', basename($analytics->upPath));
        $this->assertSame('create_hilos_analytics_down.sql', basename($analytics->downPath));
        $this->assertSame(DatabaseConnectionDefaults::PRIMARY_INDEX, $analytics->connection);
    }

    public function testEveryAnalyticsTableRequirementResolvesToTheSameUnit(): void
    {
        foreach (AnalyticsTables::tables() as $table) {
            $units = $this->catalogForRequirements(new FeatureRequirements(requiredDbTables: [$table]))
                ->selectedUnits(SchemaSettingsHilos::class);

            $this->assertCount(7, $units, $table);
            $this->assertSame('analytics', $units[array_key_last($units)]->key, $table);
        }
    }

    public function testDerivedJournalIsSelectedByUnitAndKeepsItsPrimaryTrackSqlToken(): void
    {
        $requirements = new ChangeLogFeature()->requirements();
        $this->assertSame([], $requirements->requiredDbTables);
        $this->assertSame(['change_log'], $requirements->requiredSchemaUnits);

        $units = new FrameworkSchemaCatalog()->selectedUnits(SchemaChangeLogHilos::class);
        $this->assertSame(
            ['migration', 'migration_claim', 'admin_view_mode_latch', 'database_marker', 'user', 'session', 'setting', 'change_log'],
            array_column($units, 'key'),
        );
        $journal = $units[array_key_last($units)];
        $this->assertSame(FrameworkSchemaCatalog::CHANGE_LOG_TABLES, $journal->tables);
        $this->assertCount(8, $journal->tables);
        $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, $journal->connection);
        $this->assertFalse($journal->bootstrapOwned);
        $this->assertStringContainsString('{{change_log_database}}', file_get_contents($journal->upPath));
        $this->assertStringContainsString('{{change_log_database}}', file_get_contents($journal->downPath));
        foreach (array_slice($units, 0, -1) as $unit) {
            $this->assertSame(DatabaseConnectionDefaults::PRIMARY_INDEX, $unit->connection);
        }
    }

    public function testUnitRequirementsUnionWithTableRequirementsWithoutDuplicates(): void
    {
        $units = $this->catalogForRequirements(new FeatureRequirements(
            requiredDbTables: ['hilos_analytics_page'],
            requiredSchemaUnits: ['analytics', 'change_log', 'change_log'],
        ))->selectedUnits(SchemaSettingsHilos::class);

        $this->assertSame(
            ['migration', 'migration_claim', 'admin_view_mode_latch', 'database_marker', 'user', 'session', 'analytics', 'change_log'],
            array_column($units, 'key'),
        );
    }

    public function testNewRequirementsDefaultDoesNotChangeExistingPositionalCallers(): void
    {
        $this->assertSame([], new FeatureRequirements()->requiredSchemaUnits);
        $requirements = new FeatureRequirements([], [], [], [], [], [], null, [], [], ['hilos_setting'], ['command'], true);

        $this->assertSame(['hilos_setting'], $requirements->requiredDbTables);
        $this->assertSame(['command'], $requirements->requiredCliCommands);
        $this->assertTrue($requirements->requiresPresenceSource);
        $this->assertSame([], $requirements->requiredSchemaUnits);
    }

    public function testEveryRealStubIsCatalogedWithExactTablesAndExecutableDependencyOrder(): void
    {
        // OAuth and legal-acceptance export enter AUTH in slice 5; they are real catalog units already.
        // Status storage arrives before its activation in HIL-1688 slice 2.
        $allRequirements = new FeatureRequirements(
            requiredDbTables: [
                'hilos_oauth_provider', 'hilos_legal_acceptance_export', 'hilos_status_incident', 'hilos_status_incident_update',
                'hilos_status_subscriber', 'hilos_status_work', 'hilos_status_work_component', 'hilos_status_maintenance_period',
                'hilos_status_silence_period', 'hilos_status_observed_component',
            ],
        );
        $registry = new class ($allRequirements) extends FeatureRegistry {
            public function __construct(private readonly FeatureRequirements $extraRequirements)
            {
                parent::__construct();
            }

            protected function buildDefinitions(): array
            {
                return [...parent::buildDefinitions(), new class ($this->extraRequirements) extends FeatureDefinition {
                    public function __construct(private readonly FeatureRequirements $extraRequirements)
                    {
                    }

                    public function feature(): HilosFeature
                    {
                        return HilosFeature::DAEMON;
                    }

                    public function requirements(): FeatureRequirements
                    {
                        return $this->extraRequirements;
                    }
                }];
            }
        };
        $units = new FrameworkSchemaCatalog($registry)->selectedUnits(SchemaAllFeaturesHilos::class);
        $created = [];
        $paths = [];
        foreach ($units as $unit) {
            if ($unit->bootstrapOwned) {
                continue;
            }
            $this->assertFileExists($unit->upPath);
            $this->assertFileExists($unit->downPath);
            $sql = file_get_contents($unit->upPath);
            preg_match_all('/CREATE TABLE(?: IF NOT EXISTS)?\s+(?:\{\{change_log_database\}\}\.)?`([^`]+)`/i', $sql, $tables);
            $this->assertSame($unit->tables, $tables[1], $unit->key);

            // A reference to a table in the same aggregate needs no separate unit.
            preg_match_all('/REFERENCES\s+(?:\{\{change_log_database\}\}\.)?`([^`]+)`/i', $sql, $references);
            foreach ($references[1] as $table) {
                $this->assertTrue(isset($created[$table]) || in_array($table, $unit->tables, true), "{$unit->key} needs {$table}");
            }
            $created += array_fill_keys($unit->tables, true);
            $paths[] = $unit->upPath;
        }
        $stubs = array_values(array_filter(
            glob(__DIR__ . '/../../../backend/Database/Migration/Stub/*.sql'),
            static fn(string $path): bool => !str_ends_with($path, '_down.sql'),
        ));
        $this->assertEqualsCanonicalizing(array_map('realpath', $stubs), array_map('realpath', $paths));
        $this->assertCount(count($paths), array_unique($paths));
        $this->assertSame(array_column($units, 'key'), array_values(array_unique(array_column($units, 'key'))));
    }

    public function testUnknownPrimaryTableRequirementIsRefused(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Feature settings requires unknown primary schema table hilos_missing');

        $this->catalogForRequirements(new FeatureRequirements(requiredDbTables: ['hilos_missing']))->selectedUnits(SchemaSettingsHilos::class);
    }

    public function testDerivedJournalTableCannotMasqueradeAsAPrimaryRequirement(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('requires unknown primary schema table hilos_change_log_receipt');

        $this->catalogForRequirements(new FeatureRequirements(requiredDbTables: ['hilos_change_log_receipt']))
            ->selectedUnits(SchemaSettingsHilos::class);
    }

    public function testUnknownUnitRequirementIsRefused(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Unknown framework schema unit missing');

        $this->catalogForRequirements(new FeatureRequirements(requiredSchemaUnits: ['missing']))->selectedUnits(SchemaSettingsHilos::class);
    }

    public function testFeatureDependencyCycleIsRefused(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Framework schema feature dependency cycle at settings');

        $this->catalogForRequirements(new FeatureRequirements(requires: [HilosFeature::SETTINGS]))->selectedUnits(SchemaSettingsHilos::class);
    }

    /** @param list<FrameworkSchemaUnit> $units Deliberately invalid catalog definitions */
    #[DataProvider('invalidCatalogs')]
    public function testInvalidUnitCatalogIsRefused(array $units, string $message): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage($message);

        new class ($units) extends FrameworkSchemaCatalog {
            public function __construct(private readonly array $definitions)
            {
                parent::__construct();
            }

            protected function buildUnits(): array
            {
                return $this->definitions;
            }
        };
    }

    /** @return iterable<string, array{list<FrameworkSchemaUnit>, string}> Invalid graph cases */
    public static function invalidCatalogs(): iterable
    {
        yield 'duplicate key' => [[
            new FrameworkSchemaUnit('same', ['table_a'], '/a.sql', '/a_down.sql'),
            new FrameworkSchemaUnit('same', ['table_b'], '/b.sql', '/b_down.sql'),
        ], 'Duplicate framework schema unit same'];
        yield 'duplicate table' => [[
            new FrameworkSchemaUnit('a', ['table_a'], '/a.sql', '/a_down.sql'),
            new FrameworkSchemaUnit('b', ['table_a'], '/b.sql', '/b_down.sql'),
        ], 'Table table_a on connection 0 belongs to multiple schema units'];
        yield 'unknown dependency' => [[
            new FrameworkSchemaUnit('a', ['table_a'], '/a.sql', '/a_down.sql', ['missing']),
        ], 'Unknown framework schema unit missing'];
        yield 'self cycle' => [[
            new FrameworkSchemaUnit('a', ['table_a'], '/a.sql', '/a_down.sql', ['a']),
        ], 'Framework schema unit dependency cycle at a'];
        yield 'mutual cycle' => [[
            new FrameworkSchemaUnit('a', ['table_a'], '/a.sql', '/a_down.sql', ['b']),
            new FrameworkSchemaUnit('b', ['table_b'], '/b.sql', '/b_down.sql', ['a']),
        ], 'Framework schema unit dependency cycle at a'];
    }

    public function testBootstrapUnitCannotClaimAStub(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('paths inconsistent with bootstrap ownership');

        new FrameworkSchemaUnit('bootstrap', ['table'], '/create.sql', '/create_down.sql', bootstrapOwned: true);
    }

    public function testOrdinaryUnitCannotOmitItsSqlPair(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('paths inconsistent with bootstrap ownership');

        new FrameworkSchemaUnit('ordinary', ['table'], '/create.sql', null);
    }

    public function testUnitCannotOmitItsTables(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('needs a key and exact table names');

        new FrameworkSchemaUnit('empty', [], '/create.sql', '/create_down.sql');
    }

    private function catalogForRequirements(FeatureRequirements $requirements): FrameworkSchemaCatalog
    {
        $definition = $this->createStub(FeatureDefinition::class);
        $definition->method('requirements')->willReturn($requirements);
        $registry = $this->createStub(FeatureRegistry::class);
        $registry->method('definition')->willReturn($definition);

        return new FrameworkSchemaCatalog($registry);
    }
}

class SchemaCoreHilos extends Hilos
{
    /**
     * @return HilosDbContext Never returned during metadata selection
     * @throws LogicException When a metadata reader tries to create the database context
     */
    protected static function createDb(): HilosDbContext
    {
        throw new LogicException('Schema selection must not create the database context');
    }
}

final class SchemaRuntimeHilos extends SchemaCoreHilos
{
    /** @return RtContext A context whose configuration is forbidden in metadata reads */
    protected static function createRuntime(): ?RtContext
    {
        return new class extends RtContext {
            public function configure(): void
            {
                throw new LogicException('Schema selection must not configure runtime');
            }
        };
    }
}

/** DB probe under a project key, proving selection follows the worker class. */
class SchemaDbProbeHilos extends SchemaCoreHilos
{
    public const array AGENTS = [
        'project_db_probe' => [AgentRegistryKey::WORKER => DbProbeAgent::class],
    ];
}

/** The canonical probe key alone does not select storage for another worker. */
final class SchemaProbeKeyOnlyHilos extends SchemaCoreHilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_PROBE_DB => ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_FLEET],
    ];
}

final class SchemaSettingsHilos extends SchemaCoreHilos
{
    protected const array FEATURES = [HilosFeature::SETTINGS];
}

final class SchemaAuthCodesHilos extends SchemaCoreHilos
{
    protected const array FEATURES = [HilosFeature::AUTH, HilosFeature::CODE_CHANNELS];
}

final class SchemaImagesHilos extends SchemaCoreHilos
{
    protected const array FEATURES = [HilosFeature::IMAGES];
}

final class SchemaNoTablesHilos extends SchemaCoreHilos
{
    protected const array FEATURES = [HilosFeature::UPLOADS, HilosFeature::DAEMON, HilosFeature::LOGS];
}

final class SchemaI18nHilos extends SchemaCoreHilos
{
    protected const array FEATURES = [HilosFeature::I18N];
}

final class SchemaAnalyticsHilos extends SchemaCoreHilos
{
    protected const array FEATURES = [HilosFeature::ANALYTICS];
}

final class SchemaChangeLogHilos extends SchemaCoreHilos
{
    protected const array FEATURES = [HilosFeature::CHANGE_LOG];
}

final class SchemaModerationHilos extends SchemaCoreHilos
{
    protected const array FEATURES = [HilosFeature::MODERATION];
}

/** The all-features declaration without moderation, so no other feature drags the rules unit in. */
final class SchemaNoModerationHilos extends SchemaCoreHilos
{
    protected const array FEATURES = [
        HilosFeature::SETTINGS,
        HilosFeature::HILOS_USERS,
        HilosFeature::BACKUP,
        HilosFeature::LOGS,
        HilosFeature::DAEMON,
        HilosFeature::I18N,
        HilosFeature::NOTIFICATIONS,
        HilosFeature::NOTIFICATION_DELIVERY,
        HilosFeature::AUTH_THROTTLE,
        HilosFeature::CODE_CHANNELS,
        HilosFeature::AUTH,
        HilosFeature::FILES,
        HilosFeature::UPLOADS,
        HilosFeature::IMAGES,
        HilosFeature::PROFILE_PHOTO,
        HilosFeature::ANALYTICS,
        HilosFeature::CHANGE_LOG,
        HilosFeature::CONTACTS,
    ];
}

final class SchemaContactsHilos extends SchemaCoreHilos
{
    protected const array FEATURES = [HilosFeature::CONTACTS];
}

/** The all-features declaration without contacts, so no other feature drags contact units in. */
final class SchemaNoContactsHilos extends SchemaCoreHilos
{
    protected const array FEATURES = [
        HilosFeature::SETTINGS,
        HilosFeature::HILOS_USERS,
        HilosFeature::BACKUP,
        HilosFeature::LOGS,
        HilosFeature::DAEMON,
        HilosFeature::I18N,
        HilosFeature::NOTIFICATIONS,
        HilosFeature::NOTIFICATION_DELIVERY,
        HilosFeature::AUTH_THROTTLE,
        HilosFeature::CODE_CHANNELS,
        HilosFeature::AUTH,
        HilosFeature::FILES,
        HilosFeature::UPLOADS,
        HilosFeature::IMAGES,
        HilosFeature::PROFILE_PHOTO,
        HilosFeature::MODERATION,
        HilosFeature::ANALYTICS,
        HilosFeature::CHANGE_LOG,
        HilosFeature::STATUS,
    ];
}

final class SchemaAllFeaturesHilos extends SchemaDbProbeHilos
{
    protected const array FEATURES = [
        HilosFeature::SETTINGS,
        HilosFeature::HILOS_USERS,
        HilosFeature::BACKUP,
        HilosFeature::LOGS,
        HilosFeature::DAEMON,
        HilosFeature::I18N,
        HilosFeature::NOTIFICATIONS,
        HilosFeature::NOTIFICATION_DELIVERY,
        HilosFeature::AUTH_THROTTLE,
        HilosFeature::CODE_CHANNELS,
        HilosFeature::AUTH,
        HilosFeature::FILES,
        HilosFeature::UPLOADS,
        HilosFeature::IMAGES,
        HilosFeature::PROFILE_PHOTO,
        HilosFeature::MODERATION,
        HilosFeature::ANALYTICS,
        HilosFeature::CHANGE_LOG,
        HilosFeature::CONTACTS,
    ];

    /** @return RtContext Unconfigured runtime, selecting the unconditional verifier circle */
    protected static function createRuntime(): ?RtContext
    {
        return new class extends RtContext {
            public function configure(): void
            {
                throw new LogicException('Schema selection must not configure runtime');
            }
        };
    }
}
