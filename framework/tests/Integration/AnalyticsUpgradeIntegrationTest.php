<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Core\Analytics\AnalyticsApiRequest;
use Hilos\Core\Analytics\AnalyticsBrowserEntry;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalLoadOutcome;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsSettingOperation;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Database\Database;
use Hilos\Database\Migration;
use Hilos\Database\Migration\FrameworkMigrationCatalog;
use Hilos\Database\Migration\FrameworkMigrationPart;
use Hilos\Database\Migration\FrameworkSchemaCatalog;

/**
 * An installation with analytics rows and journal files of an earlier build comes through an upgrade.
 *
 * The delivered changes run over filled tables, and the writer then meets, on that migrated schema,
 * a file it had accepted before the upgrade, a file still waiting from the earlier build and a file
 * of the current one. The loads commit for real, so the case is not rollback-scoped.
 */
final class AnalyticsUpgradeIntegrationTest extends FrameworkIntegrationTestCase
{
    use RunsDeliveredAnalyticsMigrations;

    /** @var string The change the earlier installation already runs on */
    private const string EARLIER_CHANGE = '20261109185924000000_HIL-1927_analytics_signed_moments';

    private const string NODE = 'node-1';

    /** @var string File whose receipt the earlier rows hold */
    private const string ACCEPTED_FILE = '000000000001-0000000000000000.jsonl';

    private const string PENDING_FILE = '000000000002-0000000000000000.jsonl';

    private const string NEW_FILE = '000000000003-0000000000000000.jsonl';

    /** @var list<string> Tables only the current build writes: nothing earlier may appear in them */
    private const array ENTRY_AND_SETTING_TABLES = ['hilos_analytics_browser_entry', 'hilos_analytics_setting_change'];

    /**
     * Rows of the earlier installation, one statement per table in the order its foreign keys allow.
     *
     * An id is unique across the tables, so a reference to a wrong table cannot pass for the right one.
     *
     * @var list<string>
     */
    private const array EARLIER_ROWS = [
        "INSERT INTO `hilos_analytics_user_agent` (`id`, `sha1_hash`, `value`, `created_ts`) VALUES
            (11, UNHEX(SHA1('Browser/1.0')), 'Browser/1.0', 1700000000001),
            (12, UNHEX(SHA1('Browser/2.0')), 'Browser/2.0', 1700000000002)",
        "INSERT INTO `hilos_analytics_accept_language` (`id`, `sha1_hash`, `value`, `created_ts`) VALUES
            (21, UNHEX(SHA1('de')), 'de', 1700000000003),
            (22, UNHEX(SHA1('en')), 'en', 1700000000004)",
        "INSERT INTO `hilos_analytics_page` (`id`, `page_name`, `created_ts`) VALUES (31, 'room', 1700000000005)",
        "INSERT INTO `hilos_analytics_page_params` (`id`, `sha1_hash`, `params_json`, `created_ts`) VALUES
            (41, UNHEX(SHA1('{\"id\":1}')), '{\"id\":1}', 1700000000006)",
        "INSERT INTO `hilos_analytics_action_name` (`id`, `name`, `created_ts`) VALUES (51, 'send', 1700000000007)",
        "INSERT INTO `hilos_analytics_signal_name` (`id`, `name`, `created_ts`) VALUES (61, 'deliver', 1700000000008)",
        "INSERT INTO `hilos_analytics_cron_name` (`id`, `name`, `created_ts`) VALUES (71, 'hourly', 1700000000009)",
        "INSERT INTO `hilos_analytics_payload_json` (`id`, `sha1_hash`, `payload_json`, `created_ts`) VALUES
            (81, UNHEX(SHA1('{\"field\":\"one\"}')), '{\"field\":\"one\"}', 1700000000010)",
        "INSERT INTO `hilos_analytics_browser_session`
            (`id`, `session_token`, `user_identity_type`, `user_identity_value`,
             `current_user_agent_id`, `current_accept_language_id`, `first_seen_ts`, `last_seen_ts`) VALUES
            (91, 'earlier-token', 'user_id', '42', 12, 22, 1700000000011, 1700000000012)",
        "INSERT INTO `hilos_analytics_browser_session_alias` (`id`, `old_token`, `new_token`, `created_ts`) VALUES
            (101, 'token-before-sign-in', 'earlier-token', 1700000000013)",
        "INSERT INTO `hilos_analytics_browser_session_user_agent_change`
            (`id`, `browser_session_id`, `old_user_agent_id`, `new_user_agent_id`, `changed_ts`) VALUES
            (111, 91, 11, 12, 1700000000014)",
        "INSERT INTO `hilos_analytics_browser_session_accept_language_change`
            (`id`, `browser_session_id`, `old_accept_language_id`, `new_accept_language_id`, `changed_ts`) VALUES
            (121, 91, 21, 22, 1700000000015)",
        "INSERT INTO `hilos_analytics_ws_connection`
            (`id`, `browser_session_id`, `accept_key`, `opened_ipv4`, `opened_ipv6`, `opened_ts`, `closed_ts`) VALUES
            (131, 91, 'earlier-connection', INET_ATON('192.0.2.10'), NULL, 1700000000016, NULL)",
        "INSERT INTO `hilos_analytics_ws_connection_ipv4_change` (`id`, `ws_connection_id`, `old_ipv4`, `new_ipv4`, `changed_ts`) VALUES
            (141, 131, INET_ATON('192.0.2.10'), INET_ATON('192.0.2.11'), 1700000000017)",
        "INSERT INTO `hilos_analytics_ws_connection_ipv6_change` (`id`, `ws_connection_id`, `old_ipv6`, `new_ipv6`, `changed_ts`) VALUES
            (151, 131, NULL, INET6_ATON('2001:db8::1'), 1700000000018)",
        "INSERT INTO `hilos_analytics_page_session`
            (`id`, `session_key`, `ws_connection_id`, `page_id`, `page_params_id`, `opened_ts`, `closed_ts`) VALUES
            (161, UNHEX(REPEAT('a1', 16)), 131, 31, 41, 1700000000019, 1700000000020)",
        "INSERT INTO `hilos_analytics_person_event`
            (`id`, `user_id`, `subject_user_id`, `session_id`, `browser_session_id`, `event_kind`,
             `action_name_id`, `page_id`, `page_params_id`, `ipv4`, `ipv6`, `created_ts`) VALUES
            (171, 42, NULL, 7, 91, 'page_open', NULL, 31, 41, INET_ATON('192.0.2.10'), NULL, 1700000000021),
            (172, 42, 43, 7, 91, 'action', 51, NULL, NULL, NULL, INET6_ATON('2001:db8::1'), 1700000000022)",
        "INSERT INTO `hilos_analytics_worker_session`
            (`id`, `session_key`, `worker_index`, `is_monopolistic`, `started_ts`, `stopped_ts`) VALUES
            (181, UNHEX(REPEAT('a2', 16)), 4, 1, 1700000000023, 1700000000024)",
        "INSERT INTO `hilos_analytics_agent_session`
            (`id`, `session_key`, `worker_session_id`, `agent_type`, `agent_index`, `started_ts`, `stopped_ts`) VALUES
            (191, UNHEX(REPEAT('a3', 16)), 181, 'room', '1', 1700000000025, NULL)",
        "INSERT INTO `hilos_analytics_user_action`
            (`id`, `action_key`, `ws_connection_id`, `page_session_id`, `action_name_id`, `payload_json_id`, `created_ts`) VALUES
            (201, UNHEX(REPEAT('a4', 16)), 131, 161, 51, 81, 1700000000026)",
        "INSERT INTO `hilos_analytics_agent_user_action`
            (`id`, `agent_session_id`, `user_action_id`, `user_action_key`, `signal_name_id`, `payload_json_id`, `created_ts`) VALUES
            (211, 191, 201, UNHEX(REPEAT('a4', 16)), 61, 81, 1700000000027)",
        "INSERT INTO `hilos_analytics_agent_system_signal` (`id`, `agent_session_id`, `signal_name_id`, `payload_json_id`, `created_ts`) VALUES
            (221, 191, 61, 81, 1700000000028)",
        "INSERT INTO `hilos_analytics_agent_cron_signal` (`id`, `agent_session_id`, `cron_name_id`, `payload_json_id`, `created_ts`) VALUES
            (231, 191, 71, 81, 1700000000029)",
        "INSERT INTO `hilos_analytics_worker_system_signal` (`id`, `worker_session_id`, `signal_name_id`, `payload_json_id`, `created_ts`) VALUES
            (241, 181, 61, 81, 1700000000030)",
        "INSERT INTO `hilos_analytics_api_request`
            (`id`, `request_key`, `browser_session_id`, `method`, `path`, `params_json_id`,
             `status_code`, `duration_ms`, `started_ts`, `finished_ts`) VALUES
            (251, UNHEX(REPEAT('a5', 16)), 91, 'GET', '/api/rooms', 41, 200, 5, 1700000000031, 1700000000036),
            (252, UNHEX(REPEAT('a6', 16)), NULL, 'GET', '/api/rooms', 41, 200, 5, 1700000000037, 1700000000042)",
        "INSERT INTO `hilos_analytics_api_agent_action`
            (`id`, `api_request_id`, `api_request_key`, `agent_session_id`, `signal_name_id`, `payload_json_id`, `created_ts`) VALUES
            (261, 251, UNHEX(REPEAT('a5', 16)), 191, 61, 81, 1700000000043)",
        "INSERT INTO `hilos_analytics_journal_file` (`id`, `node_id`, `file_name`, `record_count`, `loaded_ts`) VALUES
            (271, 'node-1', '000000000001-0000000000000000.jsonl', 9, 1700000000044)",
        "INSERT INTO `hilos_analytics_loss` (`id`, `node_id`, `reason`, `event_count`, `from_ts`, `to_ts`) VALUES
            (281, 'node-1', 'journal_full', 2, 1700000000045, 1700000000046)",
    ];

    /**
     * A ready file as the build before the upgrade wrote it, byte for byte rather than through today's builders.
     *
     * Its session token, browser, language, page, parameters, action and first connection are those of the earlier rows.
     *
     * @var list<string>
     */
    private const array PENDING_LINES = [
        '{"t":"journal","v":2,"node":"node-1","openedTs":1700000001000}',
        '{"t":"ws_connection_attach","acceptKey":"pending-connection","sessionToken":"earlier-token",'
            . '"userAgent":"Browser/2.0","acceptLanguage":"en","ts":1700000001001}',
        '{"t":"ws_connection_open","acceptKey":"pending-connection","ip":"192.0.2.20","ts":1700000001002}',
        '{"t":"page_session_open","key":"b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1","acceptKey":"earlier-connection",'
            . '"page":"room","params":{"id":1},"ts":1700000001003}',
        '{"t":"user_action","key":"b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2","acceptKey":"earlier-connection",'
            . '"pageKey":"b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1","action":"send","payload":null,"ts":1700000001004}',
        '{"t":"person_event","sessionToken":"earlier-token","userId":42,"subjectUserId":null,"sessionId":7,'
            . '"eventKind":"action","action":"send","page":null,"params":null,"ip":"192.0.2.10","ts":1700000001005}',
        '{"t":"api_request","key":"b3b3b3b3b3b3b3b3b3b3b3b3b3b3b3b3","sessionToken":"earlier-token",'
            . '"method":"GET","path":"/api/rooms","params":{"id":1},"userAgent":"Browser/2.0","acceptLanguage":"en",'
            . '"startedTs":1700000001006,"status":200,"durationMs":5,"ts":1700000001011}',
        '{"t":"api_request","key":"b4b4b4b4b4b4b4b4b4b4b4b4b4b4b4b4","sessionToken":null,'
            . '"method":"GET","path":"/api/rooms","params":{"id":1},"userAgent":"Browser/2.0","acceptLanguage":"en",'
            . '"startedTs":1700000001012,"status":200,"durationMs":5,"ts":1700000001017}',
        '{"t":"journal_end","events":7,"closedTs":1700000001018}',
    ];

    public function testAnUpgradeKeepsEarlierRowsAndLoadsThePendingFileOnce(): void
    {
        $clean = [];
        $this->onDisposableDatabase(function () use (&$clean): void {
            $this->runScript(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_analytics.sql');
            $clean = $this->tableDefinitions();
        });

        $this->onDisposableDatabase(function (string $track) use ($clean): void {
            $catalog = new FrameworkMigrationCatalog(new FrameworkSchemaCatalog());
            $parts = $catalog->partsForUnits(['analytics']);
            $this->assertSame(self::EARLIER_CHANGE, $parts[0]->changeId);
            $indices = array_map(
                fn (FrameworkMigrationPart $part): int => $this->copyDeliveredPair($track, $catalog, $part->changeId),
                $parts,
            );
            $this->createOriginalAnalyticsTables();
            $this->assertSame(1, Migration::migrateUp($indices[0]));
            $earlier = $this->writeEarlierRows();

            $this->assertSame(count($parts) - 1, Migration::migrateUp($indices[count($indices) - 1]));

            $this->assertUpgradeKeptEarlierRows($earlier, $clean);
            $this->assertAcceptedFileIsNotReadAgain();
            $this->assertPendingFileLoadsOnce(array_keys($earlier));
            $this->assertNewFileFillsItsOwnRows();
        });
    }

    /** @return array<string, list<array<string, ?string>>> Rows of the earlier schema, by table name */
    private function writeEarlierRows(): array
    {
        foreach (self::EARLIER_ROWS as $statement) {
            Database::sql($statement);
        }
        $earlier = $this->rowsOf($this->tableNames());
        $this->assertCount(28, $earlier);
        $this->assertSame([], array_keys($earlier, [], true), 'Every earlier table must hold a row');

        return $earlier;
    }

    /**
     * Earlier rows keep every value they had, what they could not know stays unknown, and the schema is that of a new installation.
     *
     * @param array<string, list<array<string, ?string>>> $earlier Rows before the upgrade, by table name
     * @param array<string, string> $clean Definitions a new installation has, by table name
     */
    private function assertUpgradeKeptEarlierRows(array $earlier, array $clean): void
    {
        $kept = [];
        foreach ($this->rowsOf(array_keys($earlier)) as $table => $rows) {
            $earlierColumns = $earlier[$table][0];
            $kept[$table] = array_map(static fn (array $row): array => array_intersect_key($row, $earlierColumns), $rows);
        }
        $this->assertSame($earlier, $kept);

        $unknownClient = ['ipv4' => null, 'ipv6' => null, 'user_agent_id' => null, 'accept_language_id' => null];
        $this->assertSame([$unknownClient, $unknownClient], $this->select(
            'SELECT `ipv4`, `ipv6`, `user_agent_id`, `accept_language_id` FROM `hilos_analytics_api_request`',
        ));
        $this->assertNoEntriesOrSettingChanges();
        $this->assertSame($clean, $this->tableDefinitions());
    }

    /** The receipt written before the upgrade still answers for its file, whatever the file carries. */
    private function assertAcceptedFileIsNotReadAgain(): void
    {
        $before = $this->rowsOf($this->tableNames());

        $this->assertTrue($this->load(self::ACCEPTED_FILE, self::PENDING_LINES)->alreadyLoaded);

        $this->assertSame($before, $this->rowsOf($this->tableNames()));
    }

    /**
     * The file of the earlier build lands beside the rows it belongs to, and its retry adds nothing.
     *
     * @param list<string> $earlierTables Tables the earlier installation had
     */
    private function assertPendingFileLoadsOnce(array $earlierTables): void
    {
        $before = $this->rowCounts($earlierTables);

        $outcome = $this->load(self::PENDING_FILE, self::PENDING_LINES);

        $this->assertFalse($outcome->alreadyLoaded);
        $this->assertSame([], $outcome->skipped);
        $growth = [];
        foreach ($this->rowCounts($earlierTables) as $table => $count) {
            if ($count !== $before[$table]) {
                $growth[$table] = $count - $before[$table];
            }
        }
        // No dictionary, session or loss row among them: the file met the earlier ones.
        $this->assertSame([
            'hilos_analytics_api_request' => 2,
            'hilos_analytics_journal_file' => 1,
            'hilos_analytics_page_session' => 1,
            'hilos_analytics_person_event' => 1,
            'hilos_analytics_user_action' => 1,
            'hilos_analytics_ws_connection' => 1,
        ], $growth);
        $this->assertSame([['record_count' => '7']], $this->select(
            'SELECT `record_count` FROM `hilos_analytics_journal_file` WHERE `node_id` = ? AND `file_name` = ?',
            [self::NODE, self::PENDING_FILE],
        ));

        $this->assertSame([
            ['browser_session_id' => '91', 'ipv4' => null, 'ipv6' => null, 'user_agent_id' => null, 'accept_language_id' => null],
        ], $this->requestClient('b3'));
        $this->assertSame([
            ['browser_session_id' => null, 'ipv4' => null, 'ipv6' => null, 'user_agent_id' => '12', 'accept_language_id' => '22'],
        ], $this->requestClient('b4'));
        $this->assertSame([['ws_connection_id' => '131']], $this->select(
            "SELECT `ws_connection_id` FROM `hilos_analytics_page_session` WHERE `session_key` = UNHEX(REPEAT('b1', 16))",
        ));
        $this->assertSame([['browser_session_id' => '91', 'run_key' => null]], $this->select(
            "SELECT `browser_session_id`, `run_key` FROM `hilos_analytics_ws_connection` WHERE `accept_key` = 'pending-connection'",
        ));
        $this->assertNoEntriesOrSettingChanges();

        $loaded = $this->rowCounts($this->tableNames());
        $this->assertTrue($this->load(self::PENDING_FILE, self::PENDING_LINES)->alreadyLoaded);
        $this->assertSame($loaded, $this->rowCounts($this->tableNames()));
    }

    /** What the current build records goes to its own rows; the requests already stored keep their unknown address. */
    private function assertNewFileFillsItsOwnRows(): void
    {
        $readRequests = 'SELECT * FROM `hilos_analytics_api_request` ORDER BY `id`';
        $requests = $this->select($readRequests);
        $entry = AnalyticsBrowserEntry::fromBrowser('site.example', str_repeat('c1', 16), 'news.example', 'newsletter');
        $this->assertNotNull($entry);

        $outcome = $this->load(self::NEW_FILE, array_map(AnalyticsJournalRecord::encode(...), [
            AnalyticsJournalRecord::journal(self::NODE, 1700000002000),
            AnalyticsJournalRecord::wsConnectionOpen('new-connection', '203.0.113.9', 1700000002001, str_repeat('c2', 16)),
            AnalyticsJournalRecord::wsConnectionAttach('new-connection', 'new-token', 'Browser/2.0', 'en', 1700000002002),
            AnalyticsJournalRecord::browserEntry($entry, 'new-connection', 1700000002003),
            AnalyticsJournalRecord::apiRequest(new AnalyticsApiRequest(
                str_repeat('c3', 16), null, 'GET', '/api/rooms', ['id' => 1], 'Browser/2.0', 'en', '203.0.113.9', 1700000002004,
            ), 200, 5, 1700000002009),
            AnalyticsJournalRecord::settingChange(str_repeat('c4', 16), 'site.title', AnalyticsSettingOperation::Update, 1700000002010),
            AnalyticsJournalRecord::journalEnd(5, 1700000002011),
        ]));

        $this->assertFalse($outcome->alreadyLoaded);
        $this->assertSame([], $outcome->skipped);
        $this->assertSame(
            ['hilos_analytics_browser_entry' => 1, 'hilos_analytics_setting_change' => 1],
            $this->rowCounts(self::ENTRY_AND_SETTING_TABLES),
        );
        $this->assertSame([['ipv4' => '203.0.113.9']], $this->select(
            "SELECT INET_NTOA(`ipv4`) AS `ipv4` FROM `hilos_analytics_api_request` WHERE `request_key` = UNHEX(REPEAT('c3', 16))",
        ));
        $stored = $this->select($readRequests);
        $this->assertCount(count($requests) + 1, $stored);
        $this->assertSame($requests, array_slice($stored, 0, count($requests)));
        $this->assertSame([], array_filter([...array_column($requests, 'ipv4'), ...array_column($requests, 'ipv6')], is_string(...)));
    }

    private function assertNoEntriesOrSettingChanges(): void
    {
        $this->assertSame(
            ['hilos_analytics_browser_entry' => 0, 'hilos_analytics_setting_change' => 0],
            $this->rowCounts(self::ENTRY_AND_SETTING_TABLES),
        );
    }

    /**
     * Loads one file through a writer that remembers nothing of the files before it.
     *
     * @param string $fileName Name of the ready file
     * @param list<string> $lines Lines of the file
     */
    private function load(string $fileName, array $lines): AnalyticsJournalLoadOutcome
    {
        return new AnalyticsJournalLoader(new AnalyticsStore())->load(self::NODE, $fileName, $lines);
    }

    /**
     * @param string $keyByte Byte the request key repeats, in hex
     * @return list<array<string, ?string>> Client columns of every row stored under the key
     */
    private function requestClient(string $keyByte): array
    {
        return $this->select(
            'SELECT `browser_session_id`, `ipv4`, `ipv6`, `user_agent_id`, `accept_language_id`
             FROM `hilos_analytics_api_request` WHERE `request_key` = UNHEX(REPEAT(?, 16))',
            [$keyByte],
        );
    }

    /** @return list<string> Names of the analytics tables of the disposable database, sorted */
    private function tableNames(): array
    {
        return array_column($this->select(
            "SELECT TABLE_NAME AS `name` FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'hilos\\_analytics\\_%' ORDER BY TABLE_NAME",
        ), 'name');
    }

    /** @return array<string, string> Columns, types and keys without the counter of the next id, by table name */
    private function tableDefinitions(): array
    {
        $definitions = [];
        foreach ($this->tableNames() as $table) {
            $definition = (string) Database::sql("SHOW CREATE TABLE `{$table}`")->field('Create Table');
            $definitions[$table] = preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition);
        }

        return $definitions;
    }

    /**
     * @param list<string> $tables Tables to read
     * @return array<string, list<array<string, ?string>>> Every row ordered by its key, the first column, by table name
     */
    private function rowsOf(array $tables): array
    {
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = $this->select("SELECT * FROM `{$table}` ORDER BY 1");
        }

        return $rows;
    }

    /**
     * @param list<string> $tables Tables to count
     * @return array<string, int> Number of rows, by table name
     */
    private function rowCounts(array $tables): array
    {
        return array_map(count(...), $this->rowsOf($tables));
    }

    /**
     * @param string $sql Query
     * @param list<string> $params Query parameters
     * @return list<array<string, ?string>> Every row, its values as text
     */
    private function select(string $sql, array $params = []): array
    {
        return array_map(static fn (array $row): array => array_map(
            static fn (mixed $value): ?string => $value === null ? null : (string) $value,
            $row,
        ), Database::sql($sql, $params)->rows());
    }
}
