<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Backup\BackupCatalog;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Hilos;
use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\VisitPublicationFixture;
use Hilos\Utils\Helpers\TimeHelper;

use Hilos\Backup\Anonymization\AnonymizationCompatibilityValidator;
use Hilos\Backup\Anonymization\AnonymizationCoverageValidator;
use Hilos\Backup\Anonymization\AnonymizationSqlBuilder;
use Hilos\Backup\Anonymization\AnonymizationStartupGuard;
use Hilos\Backup\Anonymization\CatalogRestoreAnonymizer;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Backup\BackupConstants;
use Hilos\Backup\Exception\AnonymizationConfigException;
use Hilos\Backup\Exception\UnclassifiedLiveSchemaException;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsVisitHoldPlan;
use Hilos\Core\Analytics\AnalyticsVisitParticipant;
use Hilos\Core\Analytics\AnalyticsVisitPublicationReader;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Item\AnalyticsVisitHead;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\SqlParamCollection;
use Hilos\Hilos as HilosFacade;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerCatalog;
use Hilos\Utils\Helpers\RandomHelper;

/**
 * Integration test: the collected PII registry against the demo's live schema.
 *
 * The registry is collected out of what each table declares about itself, and the two
 * ways it goes wrong are invisible to a unit test. It can fall behind the schema - a
 * migration adds a table or a column and nobody classifies it - and it can name a strategy
 * the column cannot carry. The first is what the coverage gates refuse, and the cases here
 * ask both of them the same question against the database the demo actually creates: the
 * archive gate the way a restore asks it, the startup gate the way a daemon does. The
 * second no gate can see, because it is the database's opinion of an `UPDATE`, so the last
 * case builds the whole pass and runs it.
 *
 * The shared test database cases roll back their writes. The visit cases use
 * disposable pairs of databases with the project's migrations.
 */
final class PiiRegistryCoverageTest extends IntegrationTestCase
{
    /** The ORM and its original test rows live on the primary connection. */
    private const int CONNECTION_INDEX = 0;

    /** The separately provisioned journal has exactly six tables at this layer. */
    private const int CHANGE_LOG_TABLE_COUNT = 6;

    /**
     * Lower bound on the tables read out of the live schema, so an introspection query
     * that returned nothing cannot pass as a covered schema. The demo carries 49 tables
     * today (48 from its migrations plus `migration`, which the migration runner creates);
     * this is a floor, because adding a table is allowed and adding a row for it is what
     * the coverage gate then demands.
     */
    private const int MIN_LIVE_TABLE_COUNT = 49;

    /**
     * Lower bound on the statements the pass builds, for the same reason: a registry whose
     * rows all lost their columns would still validate (an empty column map is a legal
     * classification) and would then execute nothing at all.
     */
    private const int MIN_PASS_STATEMENT_COUNT = 15;

    /**
     * Salt the statements under test are built with. Fixed rather than minted, because a
     * test that fails only on some runs is worse than one that never exercises a random
     * salt; the salt's own randomness is the restore's business ({@see AnonymizationSqlBuilder}).
     */
    private const string TEST_SALT = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

    /** Name the probe row is written with, so the pass has a row to rewrite. */
    private const string PROBE_USER_NAME = 'PII coverage probe';

    /**
     * Every table the demo creates must carry a classification, and every column it
     * classifies must be able to carry its strategy.
     *
     * The assertions are the real gates, not comparisons written here: the gates a restore
     * trips are the only judges whose verdict means anything, and a second implementation
     * of them would be free to be more forgiving than the first. The coverage gate is fed
     * the live table names, which for a restore into this demo is what the archive would
     * carry; the compatibility gate is fed the live schema, which is what it is for.
     *
     * @throws AnonymizationConfigException When a table is unclassified, or a declared column
     *     is absent or cannot carry its strategy
     * @throws DatabaseException When an introspection query fails
     */
    public function testRegistryCoversLiveSchema(): void
    {
        $registry = PiiRegistry::collect();
        try {
            foreach ([self::CONNECTION_INDEX, ChangeLogDatabase::CONNECTION_INDEX] as $index) {
                $schemas = LiveSchemaReader::read($index);
                $minimum = $index === self::CONNECTION_INDEX
                    ? self::MIN_LIVE_TABLE_COUNT
                    : self::CHANGE_LOG_TABLE_COUNT;
                $this->assertGreaterThanOrEqual(
                    $minimum,
                    count($schemas),
                    "Connection {$index} returned fewer live tables than its migrations create",
                );
                AnonymizationCoverageValidator::validateArchiveTables($registry, [$index => array_keys($schemas)]);
                AnonymizationCompatibilityValidator::validate($registry, $index, $schemas, self::maxPrimaryKey(...));
            }
        } finally {
            Database::useConnection(self::CONNECTION_INDEX);
        }
    }

    /**
     * The demo's own node must be able to start: the gate the daemon asks says nothing.
     *
     * The one place the startup gate is exercised over a real schema, and it is asked the way
     * a daemon asks it - its own entry point, its own walk over the configured connections,
     * its own registry. The ways it can refuse are covered by unit cases over built schemas;
     * what only a live database can answer is whether this demo, today, is classified down to
     * the column.
     *
     * @throws UnclassifiedLiveSchemaException When a table or column of the demo carries no
     *     verdict, or the schema cannot be read
     */
    public function testTheStartupGateLetsThisDemoStart(): void
    {
        AnonymizationStartupGuard::assertLiveSchemaClassified();

        $this->expectNotToPerformAssertions();
    }

    /** Installed visit tables still need coverage after the project switches off analytics. */
    public function testBackupCoversInstalledVisitsWithoutAnalytics(): void
    {
        $pair = new ChatDatabasePair();
        $facade = Hilos::appClass();
        $browser = Hilos::$browser;
        try {
            $pair->open();
            $pair->migrateProject();
            BackupWithoutAnalyticsHilos::initBrowser();
            self::assertTrue(HilosFacade::hasFeature(HilosFeature::BACKUP));
            self::assertFalse(HilosFacade::hasFeature(HilosFeature::ANALYTICS));
            Hilos::$db = new ChatDbContext();
            Hilos::$db->configure();
            $mounted = Hilos::$db->getMountedEntities();
            $schemas = LiveSchemaReader::read(self::CONNECTION_INDEX);
            AnonymizationStartupGuard::assertLiveSchemaClassified();
            $registry = PiiRegistry::collect();
            AnonymizationCoverageValidator::validateArchiveTables($registry, [self::CONNECTION_INDEX => array_keys($schemas)]);
            AnonymizationCompatibilityValidator::validate($registry, self::CONNECTION_INDEX, $schemas, self::maxPrimaryKey(...));
            $tables = [
                'hilos_analytics_visit_head', 'hilos_analytics_visit_snapshot', 'hilos_analytics_visit_record',
                'hilos_analytics_visit_event', 'hilos_analytics_visit_anchor', 'hilos_analytics_visit_hold',
                'hilos_analytics_visit_user_trace', 'hilos_analytics_visit_slice',
            ];
            $mountedTables = array_map(static fn (string $entity): string => $entity::_table, $mounted);
            foreach ($tables as $table) {
                self::assertArrayHasKey($table, $schemas);
                self::assertNotContains($table, $mountedTables);
                self::assertSame($table !== AnalyticsVisitHead::_table, $registry->isPurged(self::CONNECTION_INDEX, $table));
                self::assertNull($registry->strategiesFor(ChangeLogDatabase::CONNECTION_INDEX, $table));
            }
            self::assertSame([], $registry->strategiesFor(self::CONNECTION_INDEX, AnalyticsVisitHead::_table));
            self::assertSame(AnalyticsVisitHead::_columns, $registry->notPersonalColumns(self::CONNECTION_INDEX, AnalyticsVisitHead::_table));
            self::assertTrue($registry->isPurged(self::CONNECTION_INDEX, 'hilos_analytics_visit_input'));
            self::assertSame($mounted, Hilos::$db->getMountedEntities());

            // A project mount takes precedence even if its author forgot the verdict.
            $context = $this->createStub(HilosDbContext::class);
            $context->method('getMountedEntities')->willReturn($mounted + [
                'projectHead' => UnclassifiedVisitHead::class,
                'journalAnchor' => JournalVisitAnchor::class,
            ]);
            Hilos::$db = $context;
            $registry = PiiRegistry::collect();
            self::assertTrue($registry->isPurged(self::CONNECTION_INDEX, JournalVisitAnchor::_table));
            self::assertNull($registry->strategiesFor(ChangeLogDatabase::CONNECTION_INDEX, JournalVisitAnchor::_table));
            self::assertNull($registry->strategiesFor(self::CONNECTION_INDEX, AnalyticsVisitHead::_table));
            $this->expectException(UnclassifiedLiveSchemaException::class);
            $this->expectExceptionMessage('connection 0: tables carry no PII verdict: hilos_analytics_visit_head');
            AnonymizationStartupGuard::assertLiveSchemaClassified();
        } finally {
            FixtureCleanup::run(
                static function () use ($facade, $browser): void {
                    $facade::initBrowser($browser);
                    if ($browser === null) {
                        $facade::resetBrowser();
                    }
                },
                $pair->close(...),
            );
        }
    }

    /** The retired table retains exactly its historical verdict, on the primary connection alone. */
    public function testHistoricalModerationVerdictIsNonPersonal(): void
    {
        $registry = PiiRegistry::collect();
        $this->assertSame([], $registry->strategiesFor(self::CONNECTION_INDEX, 'moderator_prompt_piece'));
        $this->assertFalse($registry->isPurged(self::CONNECTION_INDEX, 'moderator_prompt_piece'));
        $this->assertSame(['id', 'section', 'prompt_piece'], $registry->notPersonalColumns(self::CONNECTION_INDEX, 'moderator_prompt_piece'));
        $this->assertNull($registry->strategiesFor(ChangeLogDatabase::CONNECTION_INDEX, 'moderator_prompt_piece'));
        $this->assertNull($registry->notPersonalColumns(ChangeLogDatabase::CONNECTION_INDEX, 'moderator_prompt_piece'));
        $this->assertArrayNotHasKey('moderator_prompt_piece', LiveSchemaReader::read(self::CONNECTION_INDEX));
    }

    /** Keeping a retired verdict does not admit any other unclassified archive table. */
    public function testHistoricalArchiveStillRefusesAnUnknownTable(): void
    {
        $tables = [];
        try {
            foreach ([self::CONNECTION_INDEX, ChangeLogDatabase::CONNECTION_INDEX] as $index) {
                $tables[$index] = array_keys(LiveSchemaReader::read($index));
            }
        } finally {
            Database::useConnection(self::CONNECTION_INDEX);
        }
        $tables[self::CONNECTION_INDEX][] = 'moderator_prompt_piece';
        $tables[self::CONNECTION_INDEX][] = 'unclassified_archive_probe';

        $this->expectException(AnonymizationConfigException::class);
        $this->expectExceptionMessage(
            'The PII registry does not match the archive: connection 0: tables carry no PII declaration: unclassified_archive_probe',
        );
        CatalogRestoreAnonymizer::fromCatalog()->validateArchive($tables);
    }

    /**
     * Every statement the pass would run must be one the database accepts.
     *
     * What no gate can know, because it reads a schema rather than asks the server: a value
     * the column refuses for a reason its declaration does not show. A purge held back by an
     * incoming key is no longer among those (P-070) - the compatibility gate reads the keys
     * and refuses the declaration, whatever order the pass would meet the tables in. The
     * statements are built exactly as a restore builds them and run in the registry's
     * declaration order.
     *
     * @throws AnonymizationConfigException When a strategy cannot be expressed for its column
     * @throws DatabaseException When a statement of the pass is refused
     */
    public function testPassStatementsExecute(): void
    {
        $statements = self::passStatements();
        $this->assertGreaterThanOrEqual(
            self::MIN_PASS_STATEMENT_COUNT,
            count($statements),
            'The pass built fewer statements than the registry declares work for',
        );

        Database::transactionStart();
        try {
            $probeId = self::insertProbeUser();
            foreach ($statements as $statement) {
                Database::sqlRun($statement);
            }
            // Executing on an empty table proves only that the statement parses, and most of
            // this schema is empty after a reset. One row of the demo's own is enough to also
            // prove the pass rewrites rather than passes over.
            $this->assertSame('User ' . $probeId, self::probeUserName($probeId));
        } finally {
            Database::transactionRollback();
        }
    }

    /** A populated browser entry is removed whole while its connection survives. */
    public function testAnonymizationPurgesBrowserEntriesAndKeepsConnections(): void
    {
        $table = 'hilos_analytics_browser_entry';
        $registry = PiiRegistry::collect();
        $this->assertTrue($registry->isPurged(self::CONNECTION_INDEX, $table));

        Database::transactionStart();
        try {
            Database::sql(
                'INSERT INTO `hilos_analytics_ws_connection` (`accept_key`, `opened_ts`) VALUES (?, ?)',
                [RandomHelper::secureHex(16), 1700000000000],
            );
            $connectionId = Database::lastInsertId();
            $entryKey = '00112233445566778899aabbccddeeff';
            Database::sql(
                'INSERT INTO `hilos_analytics_browser_entry` '
                . '(`entry_key`, `ws_connection_id`, `created_ts`, `referrer_domain`, '
                . '`utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`) '
                . 'VALUES (UNHEX(?), ?, ?, ?, ?, ?, ?, ?, ?)',
                [$entryKey, $connectionId, 1700000000123, 'referrer.example', 'source', 'medium', 'campaign', 'term', 'content'],
            );
            $entryId = Database::lastInsertId();
            $entry = Database::sql('SELECT * FROM `hilos_analytics_browser_entry` WHERE `id` = ?', [$entryId])->row();
            $this->assertNotNull($entry);
            $this->assertSame([
                'id' => (string) $entryId,
                'entry_key' => hex2bin($entryKey),
                'ws_connection_id' => (string) $connectionId,
                'created_ts' => '1700000000123',
                'referrer_domain' => 'referrer.example',
                'utm_source' => 'source',
                'utm_medium' => 'medium',
                'utm_campaign' => 'campaign',
                'utm_term' => 'term',
                'utm_content' => 'content',
            ], array_map('strval', $entry));
            $readConnection = 'SELECT * FROM `hilos_analytics_ws_connection` WHERE `id` = ?';
            $before = Database::sql($readConnection, [$connectionId])->row();
            $this->assertNotNull($before);

            Database::sqlRun(new AnonymizationSqlBuilder(self::TEST_SALT)->purgeStatement($table));

            $this->assertSame([], Database::sql('SELECT `id` FROM `hilos_analytics_browser_entry` LIMIT 1')->rows());
            $this->assertSame($before, Database::sql($readConnection, [$connectionId])->row());
        } finally {
            Database::transactionRollback();
        }
    }

    /** Page views are removed whole, while the page session beside them keeps its row. */
    public function testAnonymizationPurgesPageViewsAndKeepsThePageSession(): void
    {
        $this->assertTrue(PiiRegistry::collect()->isPurged(self::CONNECTION_INDEX, 'hilos_analytics_page_view'));
        $statements = self::passStatements();
        Database::transactionStart();
        try {
            $moment = 1766500000123;
            $pageKey = RandomHelper::secureHex(16);
            Database::sql(
                'INSERT INTO `hilos_analytics_ws_connection` (`accept_key`, `opened_ts`) VALUES (?, ?)',
                [RandomHelper::secureHex(16), $moment],
            );
            $connectionId = Database::lastInsertId();
            Database::sql('INSERT INTO `hilos_analytics_page` (`page_name`, `created_ts`) VALUES (?, ?)', ['restore-probe', $moment]);
            $pageId = Database::lastInsertId();
            $params = '{"probe":1}';
            Database::sql(
                'INSERT INTO `hilos_analytics_page_params` (`sha1_hash`, `params_json`, `created_ts`) VALUES (UNHEX(SHA1(?)), ?, ?)',
                [$params, $params, $moment],
            );
            $paramsId = Database::lastInsertId();
            Database::sql(
                'INSERT INTO `hilos_analytics_page_session` (`session_key`, `ws_connection_id`, `page_id`, `opened_ts`) '
                . 'VALUES (UNHEX(?), ?, ?, ?)',
                [$pageKey, $connectionId, $pageId, $moment],
            );
            $pageSessionId = Database::lastInsertId();
            Database::sql(
                'INSERT INTO `hilos_analytics_page_view` '
                . '(`page_key`, `view_no`, `page_opening_key`, `page_view_kind`, `page_params_id`, `created_ts`) '
                . "VALUES (UNHEX(?), 1, UNHEX(?), 'open', ?, ?), (UNHEX(?), 2, UNHEX(?), 'change', NULL, ?)",
                [$pageKey, $pageKey, $paramsId, $moment, $pageKey, $pageKey, $moment],
            );
            $readViews = 'SELECT `id` FROM `hilos_analytics_page_view`';
            $readPageSession = 'SELECT * FROM `hilos_analytics_page_session` WHERE `id` = ?';
            $this->assertCount(2, Database::sql($readViews)->rows());
            $pageSession = Database::sql($readPageSession, [$pageSessionId])->row();
            $this->assertNotNull($pageSession);

            foreach ($statements as $statement) {
                Database::sqlRun($statement);
            }

            $this->assertSame([], Database::sql($readViews)->rows());
            $this->assertSame($pageSession, Database::sql($readPageSession, [$pageSessionId])->row());
        } finally {
            Database::transactionRollback();
        }
    }

    /** A connection loses its key and addresses, while its moments and the link to its launch's end stay. */
    public function testAnonymizationKeepsTheLaunchLinkAndMomentsOfConnections(): void
    {
        $statements = self::passStatements();
        Database::transactionStart();
        try {
            $acceptKey = RandomHelper::secureHex(16);
            $runKey = RandomHelper::secureHex(16);
            Database::sql(
                'INSERT INTO `hilos_analytics_ws_connection` '
                . '(`accept_key`, `opened_ipv4`, `opened_ipv6`, `opened_ts`, `closed_ts`, `node_id`, `run_key`, `last_present_ts`) '
                . 'VALUES (?, INET_ATON(?), INET6_ATON(?), ?, ?, ?, UNHEX(?), ?)',
                [$acceptKey, '203.0.113.7', '2001:db8::7', 1700000000000, 1700000060000, 'standalone', $runKey, 1700000030000],
            );
            $connectionId = Database::lastInsertId();
            Database::sql(
                'INSERT INTO `hilos_analytics_ws_run_end` (`node_id`, `run_key`, `ended_by_ts`) VALUES (?, UNHEX(?), ?)',
                ['standalone', $runKey, 1700000090000],
            );
            $endId = Database::lastInsertId();
            $readConnection = 'SELECT * FROM `hilos_analytics_ws_connection` WHERE `id` = ?';
            $readEnd = 'SELECT * FROM `hilos_analytics_ws_run_end` WHERE `id` = ?';
            $connection = Database::sql($readConnection, [$connectionId])->row();
            $end = Database::sql($readEnd, [$endId])->row();
            $this->assertNotNull($connection);
            $this->assertNotNull($end);
            $this->assertNotNull($connection['opened_ipv4']);
            $this->assertNotNull($connection['opened_ipv6']);

            foreach ($statements as $statement) {
                Database::sqlRun($statement);
            }

            $this->assertSame(
                array_replace($connection, [
                    'accept_key' => hash('sha256', self::TEST_SALT . $acceptKey),
                    'opened_ipv4' => null,
                    'opened_ipv6' => null,
                ]),
                Database::sql($readConnection, [$connectionId])->row(),
            );
            $this->assertSame($end, Database::sql($readEnd, [$endId])->row());
        } finally {
            Database::transactionRollback();
        }
    }

    /** A surviving head cannot make a purged generation readable or release an issued number. */
    public function testAnonymizationRemovesPublishedVisitsAndRebuildKeepsTheNumberSequence(): void
    {
        $pair = new ChatDatabasePair();
        try {
            $pair->open();
            $pair->migrateProject();
            JournalTriggerInstaller::apply();
            $moment = 1766500000123;
            $lines = array_map(AnalyticsJournalRecord::encode(...), [
                AnalyticsJournalRecord::wsConnectionOpen('tab', null, $moment),
                AnalyticsJournalRecord::wsConnectionAttach('tab', 'browser', null, null, $moment),
                AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                    'browser', 27, null, 8, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, $moment,
                )),
                AnalyticsJournalRecord::wsConnectionClose('tab', $moment + 100),
            ]);
            $file = new AnalyticsJournalLoader(new AnalyticsStore())->load('west', 'visit', $lines);
            self::assertNotNull($file->visitInputId);
            $before = VisitPublicationFixture::publish();
            self::assertSame($file->visitInputId, $before->throughInputId);
            self::assertSame(1, $before->visitCount);
            $record = $before->records[1][0];
            self::assertSame(27, $record->userId);
            self::assertSame('sign_in', $before->events[$record->id][0]->kind);
            self::assertCount(1, $before->anchors[$record->id]);
            $participant = AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Account, $record->userId, null);
            self::assertNotNull($participant);
            $key = "boundary:{$moment}:sign_in:8:27::0";
            VisitPublicationFixture::stageHolds($record->snapshotId, new AnalyticsVisitHoldPlan($record->visitNo, $participant, $key));
            $holds = iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($record->snapshotId));
            self::assertCount(1, $holds);
            self::assertSame([$record->visitNo, $record->participantKind, 27, null, $key], [
                $holds[0]->visitNo, $holds[0]->participantKind, $holds[0]->userId, $holds[0]->subjectUserId, $holds[0]->sourceKey,
            ]);
            VisitPublicationFixture::stageUserTraces($record->snapshotId, 27);
            $trace = Database::sql('SELECT id, snapshot_id, user_id FROM hilos_analytics_visit_user_trace')->row();
            self::assertSame([$record->snapshotId, 27], [(int)$trace['snapshot_id'], (int)$trace['user_id']]);
            $slices = iterator_to_array(Hilos::$db->analyticsVisitSlices->forSnapshot($record->snapshotId), false);
            self::assertGreaterThan(1, count($slices));
            self::assertSame(count($slices), $before->snapshots[1]->cubeSliceCount);
            $head = Hilos::$db->analyticsVisitHeads[1];
            self::assertSame($record->visitNo + 1, $head->nextVisitNo);
            $marker = Hilos::$db->analyticsVisitSnapshots->publishedMarker($head);
            self::assertNotNull($marker);
            self::assertSame(0, $marker->cubeSliceCount);
            $reader = new AnalyticsVisitPublicationReader();
            $cutoff = $moment + 100;
            $open = [$record->snapshotId, 1, $moment, $moment, $cutoff, 'signed_in', 'open', null, null, null, false];
            $closed = [$record->snapshotId, 1, $moment, $cutoff, null, 'signed_in', 'closed', $cutoff, null, null, false];
            foreach ([[null, [$closed]], [$moment, [$open, $closed]]] as [$from, $expected]) {
                $page = $reader->readSlices($before->attempt, $before->publishedGeneration, $cutoff, fromTs: $from);
                self::assertSame(['ready', $before->attempt, $before->publishedGeneration, $file->visitInputId, null, null], [
                    $page->state, $page->attempt, $page->publishedGeneration, $page->throughInputId, $page->coveredThroughTs, $page->next,
                ]);
                self::assertSame($expected, array_map(
                    static fn ($row): array => [$row->snapshotId, ...array_values((array)$row->slice)],
                    $page->rows,
                ));
            }
            $firstSlice = $reader->readSlices($before->attempt, $before->publishedGeneration, $cutoff, fromTs: $moment, limit: 1);
            self::assertNotNull($firstSlice->next);
            // Before the pass this node's journals are confirmed, and the publication itself recorded that it counted no losses.
            $watchKey = str_repeat('af', 16);
            Database::sql(
                'INSERT INTO hilos_analytics_journal_progress (node_id, watch_key, covered_through_ts, confirmed_ts, quiet) VALUES (?, ?, ?, ?, 0)',
                ['west', $watchKey, $moment + 100, $moment + 200],
            );
            $readProgress = 'SELECT node_id FROM hilos_analytics_journal_progress WHERE watch_key = ?';
            self::assertSame('west', Database::sql($readProgress, [$watchKey])->field('node_id'));
            $readHead = 'SELECT * FROM hilos_analytics_visit_head WHERE id = 1';
            $original = Database::sql($readHead)->row();
            self::assertSame('0', (string)$original['through_loss_id']);
            $guard = 'SELECT kind FROM hilos_analytics_visit_input WHERE id = 1';
            self::assertSame('guard', Database::sql($guard)->field('kind'));
            $tables = [
                'hilos_analytics_visit_input', 'hilos_analytics_visit_snapshot', 'hilos_analytics_visit_record',
                'hilos_analytics_visit_event', 'hilos_analytics_visit_anchor', 'hilos_analytics_visit_hold',
                'hilos_analytics_visit_user_trace', 'hilos_analytics_visit_slice',
            ];
            $registry = PiiRegistry::collect();
            self::assertTrue($registry->isPurged(self::CONNECTION_INDEX, 'hilos_analytics_journal_progress'));
            foreach ($tables as $table) {
                self::assertTrue($registry->isPurged(self::CONNECTION_INDEX, $table));
                self::assertNotEmpty(Database::sql("SELECT id FROM `{$table}`")->rows());
            }
            // An imported backup has no triggers until the anonymization pass has finished.
            TriggerCatalog::replace([]);
            foreach (self::passStatements() as $statement) {
                Database::sqlRun($statement);
            }
            foreach ($tables as $table) {
                self::assertSame([], Database::sql("SELECT id FROM `{$table}`")->rows(), $table);
            }
            // The former watch key finds no row to confirm, so the surviving head is left without a witness.
            self::assertSame([], Database::sql($readProgress, [$watchKey])->rows());
            self::assertFalse(isset(Hilos::$db->analyticsVisitHolds[$holds[0]->id]));
            self::assertFalse(isset(Hilos::$db->analyticsVisitUserTraces[(int)$trace['id']]));
            foreach ($slices as $slice) {
                self::assertFalse(isset(Hilos::$db->analyticsVisitSlices[$slice->id]));
            }
            self::assertSame([], iterator_to_array(Hilos::$db->analyticsVisitSlices->forSnapshot($record->snapshotId)));
            self::assertSame($original, Database::sql($readHead)->row());
            self::assertNull(Hilos::$db->analyticsVisitSnapshots->publishedMarker(Hilos::$db->analyticsVisitHeads[1]));
            $missing = $reader->read();
            self::assertSame(['unavailable', null, null], [$missing->state, $missing->records, $missing->visitCount]);
            foreach ([[null, null], [$moment, null], [$moment, $firstSlice->next]] as [$from, $after]) {
                $page = $reader->readSlices($before->attempt, $before->publishedGeneration, $cutoff, fromTs: $from, after: $after);
                self::assertSame(['unavailable', null, null, null, null, null, []], [
                    $page->state, $page->attempt, $page->publishedGeneration, $page->throughInputId, $page->coveredThroughTs, $page->next,
                    $page->rows,
                ]);
            }
            JournalTriggerInstaller::apply();
            $rebuilt = VisitPublicationFixture::publish(2);
            self::assertSame('guard', Database::sql($guard)->field('kind'));
            self::assertSame(0, $rebuilt->throughInputId);
            self::assertGreaterThan($before->publishedGeneration, $rebuilt->publishedGeneration);
            self::assertSame(1, $rebuilt->visitCount);
            self::assertCount(0, Hilos::$db->analyticsVisitHolds);
            self::assertCount(0, Hilos::$db->analyticsVisitUserTraces);
            $next = $rebuilt->records[1][0];
            self::assertSame([$head->nextVisitNo, 'unknown', null, []], [
                $next->visitNo, $next->participantKind, $next->userId, $rebuilt->events[$next->id],
            ]);
            self::assertSame($next->visitNo + 1, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
            self::assertSame(0, Hilos::$db->analyticsVisitHeads[1]->throughLossId);
            self::assertSame([], Database::sql('SELECT node_id FROM hilos_analytics_journal_progress')->rows());
        } finally {
            $pair->close();
        }
    }

    /** The restore pass removes actor evidence and the personal event while keeping the linked attempt. */
    public function testAnonymizationPurgesActionActorAndKeepsTheAttemptAndPage(): void
    {
        $statements = self::passStatements();
        Database::transactionStart();
        try {
            $moment = 1766500000123;
            $acceptKey = RandomHelper::secureHex(16);
            $pageKey = RandomHelper::secureHex(16);
            $actionKey = RandomHelper::secureHex(16);
            Database::sql(
                'INSERT INTO `hilos_analytics_ws_connection` (`accept_key`, `opened_ipv4`, `opened_ipv6`, `opened_ts`) '
                . "VALUES (?, INET_ATON('192.0.2.1'), INET6_ATON('2001:db8::1'), ?)",
                [$acceptKey, $moment],
            );
            $connectionId = Database::lastInsertId();
            Database::sql('INSERT INTO `hilos_analytics_page` (`page_name`, `created_ts`) VALUES (?, ?)', ['restore-probe', $moment]);
            $pageId = Database::lastInsertId();
            Database::sql(
                'INSERT INTO `hilos_analytics_page_session` (`session_key`, `ws_connection_id`, `page_id`, `opened_ts`) '
                . 'VALUES (UNHEX(?), ?, ?, ?)',
                [$pageKey, $connectionId, $pageId, $moment],
            );
            $pageSessionId = Database::lastInsertId();
            Database::sql('INSERT INTO `hilos_analytics_action_name` (`name`, `created_ts`) VALUES (?, ?)', ['restore-probe', $moment]);
            $actionNameId = Database::lastInsertId();
            Database::sql(
                'INSERT INTO `hilos_analytics_user_action_actor` (`action_key`, `actor_kind`, `user_id`, `subject_user_id`, `created_ts`) '
                . "VALUES (UNHEX(?), 'takeover', 27, 38, ?)",
                [$actionKey, $moment],
            );
            $actorId = Database::lastInsertId();
            Database::sql(
                'INSERT INTO `hilos_analytics_user_action` '
                . '(`action_key`, `ws_connection_id`, `page_session_id`, `action_name_id`, `created_ts`, `page_key`) '
                . 'VALUES (UNHEX(?), ?, ?, ?, ?, UNHEX(?))',
                [$actionKey, $connectionId, $pageSessionId, $actionNameId, $moment, $pageKey],
            );
            $actionId = Database::lastInsertId();
            Database::sql(
                'INSERT INTO `hilos_analytics_person_event` '
                . '(`user_id`, `subject_user_id`, `event_kind`, `action_name_id`, `page_id`, `created_ts`, `action_key`) '
                . "VALUES (27, 38, 'action', ?, ?, ?, UNHEX(?))",
                [$actionNameId, $pageId, $moment, $actionKey],
            );
            $eventId = Database::lastInsertId();

            $readConnection = 'SELECT * FROM `hilos_analytics_ws_connection` WHERE `id` = ?';
            $readPage = 'SELECT * FROM `hilos_analytics_page_session` WHERE `id` = ?';
            $readAction = 'SELECT * FROM `hilos_analytics_user_action` WHERE `id` = ?';
            $readActor = 'SELECT * FROM `hilos_analytics_user_action_actor` WHERE `id` = ?';
            $readEvent = 'SELECT * FROM `hilos_analytics_person_event` WHERE `id` = ?';
            $connection = Database::sql($readConnection, [$connectionId])->row();
            $page = Database::sql($readPage, [$pageSessionId])->row();
            $action = Database::sql($readAction, [$actionId])->row();
            $this->assertNotNull($connection);
            $this->assertNotNull($connection['opened_ipv4']);
            $this->assertNotNull($connection['opened_ipv6']);
            $this->assertNotNull($page);
            $this->assertNotNull($action);
            $this->assertSame(hex2bin($actionKey), Database::sql($readActor, [$actorId])->field('action_key'));
            $this->assertSame(hex2bin($actionKey), Database::sql($readEvent, [$eventId])->field('action_key'));
            $this->assertSame(hex2bin($actionKey), $action['action_key']);
            $this->assertSame(hex2bin($pageKey), $action['page_key']);
            $this->assertSame($page['id'], $action['page_session_id']);

            foreach ($statements as $statement) {
                Database::sqlRun($statement);
            }

            $this->assertNull(Database::sql($readActor, [$actorId])->row());
            $this->assertNull(Database::sql($readEvent, [$eventId])->row());
            $this->assertSame($action, Database::sql($readAction, [$actionId])->row());
            $this->assertSame($page, Database::sql($readPage, [$pageSessionId])->row());
            $this->assertSame(
                array_replace($connection, [
                    'accept_key' => hash('sha256', self::TEST_SALT . $acceptKey),
                    'opened_ipv4' => null,
                    'opened_ipv6' => null,
                ]),
                Database::sql($readConnection, [$connectionId])->row(),
            );
        } finally {
            Database::transactionRollback();
        }
    }

    /** A request without a session loses its addresses and header texts, while its row and dictionary links stay. */
    public function testAnonymizationClearsTheCallerOfRequestsWithoutSession(): void
    {
        $statements = self::passStatements();
        Database::transactionStart();
        try {
            $dictionaryIds = [];
            foreach ([
                'hilos_analytics_user_agent' => 'PII probe browser/1.0',
                'hilos_analytics_accept_language' => 'uk-UA,uk;q=0.9,x-pii-probe;q=0.1',
            ] as $table => $value) {
                Database::sql(
                    "INSERT INTO `{$table}` (`sha1_hash`, `value`, `created_ts`) VALUES (UNHEX(SHA1(?)), ?, ?)",
                    [$value, $value, 1700000000000],
                );
                $dictionaryIds[$table] = Database::lastInsertId();
            }
            $requestIds = [];
            foreach ([['203.0.113.7', null], [null, '2001:db8::7']] as [$ipv4, $ipv6]) {
                Database::sql(
                    'INSERT INTO `hilos_analytics_api_request` '
                    . '(`request_key`, `method`, `path`, `status_code`, `duration_ms`, `started_ts`, `finished_ts`, '
                    . '`ipv4`, `ipv6`, `user_agent_id`, `accept_language_id`) '
                    . 'VALUES (UNHEX(?), ?, ?, ?, ?, ?, ?, INET_ATON(?), INET6_ATON(?), ?, ?)',
                    [
                        RandomHelper::secureHex(16), 'GET', '/pii-probe', 200, 15, 1700000000000, 1700000000015,
                        $ipv4, $ipv6, ...array_values($dictionaryIds),
                    ],
                );
                $requestIds[] = Database::lastInsertId();
            }
            $readRequests = 'SELECT * FROM `hilos_analytics_api_request` WHERE `id` IN (?, ?) ORDER BY `id`';
            $before = Database::sql($readRequests, $requestIds)->rows();
            $this->assertSame([[3405803783, null], [null, inet_pton('2001:db8::7')]], array_map(
                static fn (array $request): array => [$request['ipv4'] === null ? null : (int)$request['ipv4'], $request['ipv6']],
                $before,
            ));

            foreach ($statements as $statement) {
                Database::sqlRun($statement);
            }

            $this->assertSame(
                array_map(static fn (array $request): array => array_replace($request, ['ipv4' => null, 'ipv6' => null]), $before),
                Database::sql($readRequests, $requestIds)->rows(),
            );
            foreach ($dictionaryIds as $table => $id) {
                $this->assertSame(
                    BackupConstants::ANONYMIZATION_MASK,
                    Database::sql("SELECT `value` FROM `{$table}` WHERE `id` = ?", [$id])->field('value'),
                    $table,
                );
            }
        } finally {
            Database::transactionRollback();
        }
    }

    /**
     * A restored journal retains its shape and history while removing personal values.
     *
     * @throws AnonymizationConfigException When a strategy cannot be expressed for a journal column
     * @throws DatabaseException When a journal insert, anonymization statement, or read fails
     */
    public function testJournalValuesAreAnonymized(): void
    {
        $index = ChangeLogDatabase::CONNECTION_INDEX;
        $schemas = LiveSchemaReader::read($index);
        $registry = PiiRegistry::collect();
        $builder = new AnonymizationSqlBuilder(self::TEST_SALT);
        Database::transactionStart();
        try {
            Database::sql("INSERT INTO `hilos_change_log_table` (`name`) VALUES ('pii_probe_table')");
            $tableId = Database::lastInsertId();
            Database::sql(
                "INSERT INTO `hilos_change_log_field` (`table_id`, `name`) VALUES (?, 'pii_probe_field')",
                [$tableId],
            );
            $fieldId = Database::lastInsertId();
            $moment = TimeHelper::nowMs();
            Database::sql(
                "INSERT INTO `hilos_change_log_receipt` "
                . "(`created_at`, `actor_user_id`, `subject_user_id`, `session_id`, `channel`, `action`, `agent`, `source`) "
                . "VALUES (?, 12, 13, 14, 'web', 'update', 'private agent', 'private source')",
                [$moment],
            );
            $receiptId = Database::lastInsertId();
            Database::sql(
                "INSERT INTO `hilos_change_log` "
                . "(`created_at`, `receipt_id`, `table_id`, `record_key`, `record_key_hash`, `mutation_type`) "
                . "VALUES (?, ?, ?, 'private key', UNHEX(SHA2('private key', 256)), 'update')",
                [$moment, $receiptId, $tableId],
            );
            $logId = Database::lastInsertId();
            Database::sql(
                "INSERT INTO `hilos_change_log_change` "
                . "(`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`) "
                . "VALUES (?, ?, ?, 'inline', 1, 1, 'old private', 'new private')",
                [$moment, $logId, $fieldId],
            );
            Database::sql(
                "INSERT INTO `hilos_change_log_change` "
                . "(`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`) "
                . "VALUES (?, ?, ?, 'long', 1, 1)",
                [$moment, $logId, $fieldId],
            );
            $longChangeId = Database::lastInsertId();
            Database::sql(
                "INSERT INTO `hilos_change_log_value` (`created_at`, `change_id`, `old_value`, `new_value`) "
                . "VALUES (?, ?, 'old long private', 'new long private')",
                [$moment, $longChangeId],
            );

            foreach ($registry->declaredTables($index) as $table) {
                $schema = $schemas[$table] ?? null;
                if ($schema === null) {
                    continue;
                }
                $statement = $builder->updateStatement($schema, $registry->strategiesFor($index, $table) ?? []);
                if ($statement !== null) {
                    Database::sqlRun($statement);
                }
            }

            Database::sql('SELECT `actor_user_id`, `subject_user_id`, `session_id`, `agent`, `source` '
                . 'FROM `hilos_change_log_receipt` WHERE `id` = ?', [$receiptId]);
            $receipt = Database::row();
            $this->assertNull($receipt['actor_user_id']);
            $this->assertNull($receipt['subject_user_id']);
            $this->assertNull($receipt['session_id']);
            $this->assertSame(BackupConstants::ANONYMIZATION_MASK, $receipt['agent']);
            $this->assertSame(BackupConstants::ANONYMIZATION_MASK, $receipt['source']);

            Database::sql('SELECT `record_key`, `record_key_hash` FROM `hilos_change_log` WHERE `id` = ?', [$logId]);
            $log = Database::row();
            $this->assertSame(BackupConstants::ANONYMIZATION_MASK, $log['record_key']);
            $this->assertNull($log['record_key_hash']);

            Database::sql('SELECT `old_value`, `new_value` FROM `hilos_change_log_change` '
                . "WHERE `log_id` = ? AND `kind` = 'inline'", [$logId]);
            $change = Database::row();
            $this->assertSame(BackupConstants::ANONYMIZATION_MASK, $change['old_value']);
            $this->assertSame(BackupConstants::ANONYMIZATION_MASK, $change['new_value']);

            Database::sql('SELECT `old_value`, `new_value` FROM `hilos_change_log_value` WHERE `change_id` = ?', [$longChangeId]);
            $value = Database::row();
            $this->assertSame(BackupConstants::ANONYMIZATION_MASK, $value['old_value']);
            $this->assertSame(BackupConstants::ANONYMIZATION_MASK, $value['new_value']);
        } finally {
            Database::transactionRollback();
            Database::useConnection(self::CONNECTION_INDEX);
        }
    }

    /**
     * Builds the pass over the primary connection exactly as a restore builds it.
     *
     * @return list<string> Statements in the registry's declaration order
     * @throws AnonymizationConfigException When a strategy cannot be expressed for its column
     * @throws DatabaseException When the live schema cannot be read
     */
    private static function passStatements(): array
    {
        $registry = PiiRegistry::collect();
        $schemas = LiveSchemaReader::read(self::CONNECTION_INDEX);
        $builder = new AnonymizationSqlBuilder(self::TEST_SALT);
        $statements = [];
        foreach ($registry->declaredTables(self::CONNECTION_INDEX) as $table) {
            $schema = $schemas[$table] ?? null;
            if ($schema === null) {
                continue;
            }
            if ($registry->isPurged(self::CONNECTION_INDEX, $table)) {
                $statements[] = $builder->purgeStatement($table);

                continue;
            }
            $update = $builder->updateStatement(
                $schema,
                $registry->strategiesFor(self::CONNECTION_INDEX, $table) ?? [],
            );
            if ($update !== null) {
                $statements[] = $update;
            }
        }

        return $statements;
    }

    /**
     * Reads the largest primary key a table holds, the way a restore reads it.
     *
     * @param string $table Table to read
     * @param string $column Its single primary key column
     * @return int Largest key value, or 0 when the table holds no rows
     * @throws DatabaseException When the query fails
     */
    private static function maxPrimaryKey(string $table, string $column): int
    {
        Database::sql(AnonymizationSqlBuilder::maxPrimaryKeyStatement($table, $column));

        return (int)Database::field(AnonymizationSqlBuilder::MAX_PRIMARY_KEY_ALIAS);
    }

    /**
     * Writes one row the pass has something to do to, inside the caller's transaction.
     *
     * Written with raw SQL rather than through the ORM: the row exists to be rewritten by
     * a statement the database runs, so anything the object layer would put between the
     * two would be measuring itself. The key is read back by name rather than taken from
     * `lastInsertId()`, which a prepared insert leaves at zero.
     *
     * @return int Primary key of the written row
     * @throws DatabaseException When the insert or the read-back fails
     */
    private static function insertProbeUser(): int
    {
        Database::sqlRun(
            'INSERT INTO `hilos_user` (`name`) VALUES (?)',
            SqlParamCollection::fromArray([self::PROBE_USER_NAME]),
        );
        Database::sql(
            'SELECT `id` FROM `hilos_user` WHERE `name` = ? ORDER BY `id` DESC LIMIT 1',
            SqlParamCollection::fromArray([self::PROBE_USER_NAME]),
        );

        return (int)Database::field('id');
    }

    /**
     * @param int $probeId Primary key of the probe row
     * @return ?string Name the probe row currently carries, or null when it is gone
     * @throws DatabaseException When the query fails
     */
    private static function probeUserName(int $probeId): ?string
    {
        Database::sql(
            'SELECT `name` FROM `hilos_user` WHERE `id` = ?',
            SqlParamCollection::fromArray([$probeId]),
        );
        $name = Database::field('name');

        return $name === null ? null : (string)$name;
    }
}

/** Keep Chat's backup catalog and the other feature switches used by its database context. */
abstract class BackupWithoutAnalyticsHilos extends HilosFacade
{
    protected const ?string BACKUP_CATALOG = BackupCatalog::class;
    protected const array FEATURES = [HilosFeature::BACKUP, HilosFeature::CHANGE_LOG, HilosFeature::STATUS, HilosFeature::CONTACTS];
}

/** Project mount with no personal-data declaration. */
final class UnclassifiedVisitHead extends Entity
{
    public const string _table = AnalyticsVisitHead::_table;
}

/** A same-named table in the journal shares the row connection but has a different schema. */
final class JournalVisitAnchor extends Entity
{
    public const string _database = DatabaseNames::CHANGE_LOG;
    public const string _table = 'hilos_analytics_visit_anchor';
}
