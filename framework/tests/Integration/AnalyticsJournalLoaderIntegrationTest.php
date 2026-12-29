<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsApiRequest;
use Hilos\Core\Analytics\AnalyticsBrowserEntry;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalLoadOutcome;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsJournalSkip;
use Hilos\Core\Analytics\AnalyticsLossReason;
use Hilos\Core\Analytics\AnalyticsPageView;
use Hilos\Core\Analytics\AnalyticsPageViewKind;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsSettingOperation;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The writer's half of the analytics journal: a ready file loaded into the analytics tables (HIL-1154).
 *
 * Every case builds its lines with the same builders the sources use, so the wire the loader
 * reads is the wire they write. The schema is the shipped stub, built empty for each case.
 */
final class AnalyticsJournalLoaderIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    private const string NODE = HilosClusterNode::STANDALONE_NODE_ID;

    private const string WORKER_KEY = '0123456789abcdef0123456789abcdef';

    private const string AGENT_KEY = 'fedcba9876543210fedcba9876543210';

    private const string AGENT_TYPE = 'hil_1154_agent';

    private const int WORKER_INDEX = 4;

    private const int STARTED_TS = 1_700_000_000_000;

    private const string ACTION_KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const string OTHER_ACTION_KEY = 'ffffffffffffffffffffffffffffffff';

    private const string REQUEST_KEY = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const string ENTRY_KEY = 'cccccccccccccccccccccccccccccccc';

    private const string UNKNOWN_SOURCE_ENTRY_KEY = 'dddddddddddddddddddddddddddddddd';

    private const string CHANGE_KEY = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

    private const string ACCEPT_KEY = 'hil-1154-accept-key';

    private const string TOKEN = 'hil-1154-token';

    private const string ROTATED_TOKEN = 'hil-1154-rotated';

    /** @var string An id of digits: PHP turns it into an int when it becomes an array key */
    private const string OTHER_NODE = '7';

    private const string OTHER_ACCEPT_KEY = 'hil-2742-other-accept-key';

    private const string PAGE_KEY = '99999999999999999999999999999999';

    private const string OTHER_PAGE_KEY = '88888888888888888888888888888888';

    private const string PAGE_OPENING_KEY = '77777777777777777777777777777777';

    private const string RUN_KEY = '11111111111111111111111111111111';

    private const string OTHER_RUN_KEY = '22222222222222222222222222222222';

    private int $fileNumber = 0;

    /**
     * @throws HilosException When a load fails
     */
    public function testEveryRecordTypeLandsInItsTableWithTheMomentOfTheSource(): void
    {
        Database::sql(
            'INSERT INTO `hilos_analytics_ws_connection` (`accept_key`, `opened_ts`) VALUES (?, ?)',
            [self::ACCEPT_KEY, self::STARTED_TS],
        );

        $outcome = $this->load([
            AnalyticsJournalRecord::journal(self::NODE, self::STARTED_TS),
            ...$this->sessions(),
            AnalyticsJournalRecord::agentUserAction(self::AGENT_KEY, null, 'hil_1154_action', ['field' => 'one'], self::STARTED_TS + 1),
            AnalyticsJournalRecord::agentSystemSignal(self::AGENT_KEY, 'hil_1154_system', null, self::STARTED_TS + 2),
            AnalyticsJournalRecord::agentCronSignal(self::AGENT_KEY, 'hil_1154_cron', ['tick' => 1], self::STARTED_TS + 3),
            AnalyticsJournalRecord::workerSystemSignal(self::WORKER_KEY, 'hil_1154_worker', null, self::STARTED_TS + 4),
            AnalyticsJournalRecord::wsConnectionAttach(self::ACCEPT_KEY, self::TOKEN, 'UA/1.0', 'en', self::STARTED_TS + 5),
            AnalyticsJournalRecord::browserSessionIdentity(self::TOKEN, 'user_id', '42', self::STARTED_TS + 6),
            AnalyticsJournalRecord::browserSessionRename(self::TOKEN, self::ROTATED_TOKEN, self::STARTED_TS + 7),
            AnalyticsJournalRecord::agentSessionStop(self::AGENT_KEY, self::STARTED_TS + 8),
            AnalyticsJournalRecord::workerSessionStop(self::WORKER_KEY, self::STARTED_TS + 9),
            $this->browserEntry(self::ENTRY_KEY, self::ACCEPT_KEY, self::STARTED_TS + 10),
            $this->settingChange(self::STARTED_TS + 11),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
                self::ACTION_KEY, AnalyticsActionActorKind::Account, 42, null, self::STARTED_TS + 12,
            )),
        ]);

        $this->assertFalse($outcome->alreadyLoaded);
        $this->assertSame(14, $outcome->recordCount);
        $this->assertSame([], $outcome->skipped);

        $this->assertSame(
            [[self::WORKER_KEY, (string)self::WORKER_INDEX, '1', (string)self::STARTED_TS, (string)(self::STARTED_TS + 9)]],
            $this->rows('SELECT LOWER(HEX(`session_key`)), `worker_index`, `is_monopolistic`, `started_ts`, `stopped_ts`
                FROM `hilos_analytics_worker_session`'),
        );
        $this->assertSame(
            [[self::AGENT_KEY, self::AGENT_TYPE, '7', (string)self::STARTED_TS, (string)(self::STARTED_TS + 8)]],
            $this->rows('SELECT LOWER(HEX(`session_key`)), `agent_type`, `agent_index`, `started_ts`, `stopped_ts`
                FROM `hilos_analytics_agent_session`'),
        );
        $action = $this->rows('SELECT n.`name`, p.`payload_json`, f.`created_ts` FROM `hilos_analytics_agent_user_action` f
            JOIN `hilos_analytics_signal_name` n ON n.`id` = f.`signal_name_id`
            JOIN `hilos_analytics_payload_json` p ON p.`id` = f.`payload_json_id`');
        $this->assertCount(1, $action);
        $this->assertSame('hil_1154_action', $action[0][0]);
        $this->assertSame(['field' => 'one'], json_decode((string)$action[0][1], true));
        $this->assertSame((string)(self::STARTED_TS + 1), $action[0][2]);
        $this->assertSame(
            [['hil_1154_system', (string)(self::STARTED_TS + 2)]],
            $this->rows('SELECT n.`name`, f.`created_ts` FROM `hilos_analytics_agent_system_signal` f
                JOIN `hilos_analytics_signal_name` n ON n.`id` = f.`signal_name_id`'),
        );
        $this->assertSame(
            [['hil_1154_cron', (string)(self::STARTED_TS + 3)]],
            $this->rows('SELECT n.`name`, f.`created_ts` FROM `hilos_analytics_agent_cron_signal` f
                JOIN `hilos_analytics_cron_name` n ON n.`id` = f.`cron_name_id`'),
        );
        $this->assertSame(
            [['hil_1154_worker', (string)(self::STARTED_TS + 4)]],
            $this->rows('SELECT n.`name`, f.`created_ts` FROM `hilos_analytics_worker_system_signal` f
                JOIN `hilos_analytics_signal_name` n ON n.`id` = f.`signal_name_id`'),
        );
        $this->assertSame(
            [[self::ROTATED_TOKEN, 'user_id', '42', 'UA/1.0', (string)(self::STARTED_TS + 5), (string)(self::STARTED_TS + 7)]],
            $this->rows('SELECT b.`session_token`, b.`user_identity_type`, b.`user_identity_value`, u.`value`,
                    b.`first_seen_ts`, b.`last_seen_ts`
                FROM `hilos_analytics_browser_session` b
                JOIN `hilos_analytics_user_agent` u ON u.`id` = b.`current_user_agent_id`'),
        );
        $this->assertSame(
            [[self::ROTATED_TOKEN]],
            $this->rows('SELECT b.`session_token` FROM `hilos_analytics_ws_connection` c
                JOIN `hilos_analytics_browser_session` b ON b.`id` = c.`browser_session_id`'),
        );
        $this->assertSame(
            [[self::ENTRY_KEY, self::ACCEPT_KEY, (string)(self::STARTED_TS + 10), 'news.example', 'Newsletter', null, 'Spring', null, 'Feature']],
            $this->browserEntries(),
        );
        $this->assertSame(
            [[self::CHANGE_KEY, 'site.title', 'update', (string)(self::STARTED_TS + 11)]],
            $this->settingChanges(),
        );
        $this->assertSame([[self::ACTION_KEY, 'account', '42', null, (string)(self::STARTED_TS + 12)]], $this->actionActors());
        $this->assertSame([[self::NODE, $this->lastFileName(), '14']], $this->rows(
            'SELECT `node_id`, `file_name`, `record_count` FROM `hilos_analytics_journal_file`',
        ));
    }

    public function testReceivedArrivalsLoadOnTheLiveConnectionAfterTokenRotation(): void
    {
        $previousCollector = Hilos::$ac;
        $previousOrigins = getenv(EnvConstants::HILOS_ORIGINS->name);
        $collector = new AnalyticsCollector();
        $client = WebSocketClientTestProbe::createSocketless();
        $firstArrival = $client::browserTextFrame(json_encode([
            'type' => 'analytics_entry',
            'entryKey' => self::ENTRY_KEY,
            'referrerDomain' => 'News.Example.',
            'utmSource' => ' Newsletter ',
            'utmMedium' => 'Email',
            'utmCampaign' => 'Spring',
            'utmTerm' => 'Été',
            'utmContent' => 'Feature',
        ], JSON_THROW_ON_ERROR));
        $unknownSourceArrival = $client::browserTextFrame(json_encode([
            'type' => 'analytics_entry',
            'entryKey' => self::UNKNOWN_SOURCE_ENTRY_KEY,
        ], JSON_THROW_ON_ERROR));

        Hilos::$ac = $collector;
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://app.example,https://app.example:8443');
        try {
            $before = (int)floor(microtime(true) * TimeConstants::MS_PER_SECOND);
            $client->feedBrowserUpgrade('https://app.example:8443', $firstArrival);
            $this->assertTrue($client->handshakeDone());
            $collector->attachWsConnectionToBrowserSession($client->acceptKey, self::TOKEN, 'UA/1.0', 'en');
            $collector->renameBrowserSession(self::TOKEN, self::ROTATED_TOKEN);
            $client->feed($unknownSourceArrival . $firstArrival);
            $after = (int)floor(microtime(true) * TimeConstants::MS_PER_SECOND);
            $collector->flush();
            $lines = $this->queuedJournalLines();
        } finally {
            Hilos::$ac = $previousCollector;
            putenv(EnvConstants::HILOS_ORIGINS->name . ($previousOrigins === false ? '' : '=' . $previousOrigins));
        }

        $records = array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
        $this->assertSame([
            'ws_connection_open', 'browser_entry', 'ws_connection_attach', 'browser_session_rename', 'browser_entry', 'browser_entry',
        ], array_column($records, 't'));
        $first = $records[1];
        $unknown = $records[4];
        $repeat = $records[5];
        foreach ([$first, $unknown, $repeat] as $entry) {
            $this->assertSame($client->acceptKey, $entry['acceptKey']);
            $this->assertIsInt($entry['ts']);
            $this->assertGreaterThanOrEqual($before, $entry['ts']);
            $this->assertLessThanOrEqual($after, $entry['ts']);
        }
        $this->assertSame([
            't' => 'browser_entry', 'entryKey' => self::ENTRY_KEY, 'acceptKey' => $client->acceptKey, 'ts' => $first['ts'],
            'referrerDomain' => 'news.example', 'utmSource' => 'Newsletter', 'utmMedium' => 'Email',
            'utmCampaign' => 'Spring', 'utmTerm' => 'Été', 'utmContent' => 'Feature',
        ], $first);
        $this->assertSame([
            't' => 'browser_entry', 'entryKey' => self::UNKNOWN_SOURCE_ENTRY_KEY, 'acceptKey' => $client->acceptKey, 'ts' => $unknown['ts'],
            'referrerDomain' => null, 'utmSource' => null, 'utmMedium' => null,
            'utmCampaign' => null, 'utmTerm' => null, 'utmContent' => null,
        ], $unknown);
        $this->assertGreaterThanOrEqual($first['ts'], $repeat['ts']);
        $this->assertSame([...$first, 'ts' => $repeat['ts']], $repeat);

        $file = '000000000001-0000000000000000.jsonl';
        $this->assertFalse($this->loader()->load(self::NODE, $file, $lines)->alreadyLoaded);
        $this->assertTrue($this->loader()->load(self::NODE, $file, $lines)->alreadyLoaded);
        $this->assertSame([
            [self::ENTRY_KEY, $client->acceptKey, (string)$first['ts'], 'news.example', 'Newsletter', 'Email', 'Spring', 'Été', 'Feature'],
            [self::UNKNOWN_SOURCE_ENTRY_KEY, $client->acceptKey, (string)$unknown['ts'], null, null, null, null, null, null],
        ], $this->browserEntries());
        $this->assertSame([[self::ROTATED_TOKEN]], $this->rows('SELECT b.`session_token` FROM `hilos_analytics_ws_connection` c
            JOIN `hilos_analytics_browser_session` b ON b.`id` = c.`browser_session_id`'));
        $this->assertSame([['0']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_api_request`'));
        $this->assertSame([['0']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_user_action`'));
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testRepeatedDescriptionsAreOneSessionAndAStopIsStampedOnce(): void
    {
        $loader = $this->loader();
        $this->load([
            ...$this->sessions(),
            AnalyticsJournalRecord::agentSessionStop(self::AGENT_KEY, self::STARTED_TS + 10),
        ], $loader);
        $this->load([
            ...$this->sessions(),
            ...$this->sessions(),
            AnalyticsJournalRecord::agentSessionStop(self::AGENT_KEY, self::STARTED_TS + 20),
        ], $loader);

        // A fresh writer knows nothing in memory, and still finds the rows by their keys.
        $this->load([
            ...$this->sessions(),
            AnalyticsJournalRecord::agentSessionStop(self::AGENT_KEY, self::STARTED_TS + 30),
        ]);

        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_worker_session`'));
        $this->assertSame(
            [[(string)(self::STARTED_TS + 10)]],
            $this->rows('SELECT `stopped_ts` FROM `hilos_analytics_agent_session`'),
        );
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testAFileLoadedOnceIsOnlyConfirmedTheSecondTime(): void
    {
        $lines = $this->lines([
            ...$this->sessions(),
            AnalyticsJournalRecord::agentSystemSignal(self::AGENT_KEY, 'hil_1154_system', null, self::STARTED_TS),
        ]);

        $first = $this->loader()->load(self::NODE, 'hil-1154.jsonl', $lines);
        $second = $this->loader()->load(self::NODE, 'hil-1154.jsonl', $lines);

        $this->assertFalse($first->alreadyLoaded);
        $this->assertTrue($second->alreadyLoaded);
        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_agent_system_signal`'));
        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_journal_file`'));
    }

    /**
     * @throws HilosException When a legacy file cannot be loaded
     */
    public function testLegacyStandaloneHeaderLoadsUnderTheEffectiveId(): void
    {
        $lines = $this->lines([
            AnalyticsJournalRecord::journal('', self::STARTED_TS),
            AnalyticsJournalRecord::workerSession(self::WORKER_KEY, 1, false, self::STARTED_TS),
        ]);

        $outcome = $this->loader()->load(self::NODE, 'legacy.jsonl', $lines);

        $this->assertFalse($outcome->alreadyLoaded);
        $this->assertSame([[self::NODE, 'legacy.jsonl']], $this->rows(
            'SELECT `node_id`, `file_name` FROM `hilos_analytics_journal_file`',
        ));
        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_worker_session`'));
        $this->assertSame([], $this->browserEntries());
    }

    /**
     * @throws HilosException When the legacy receipt cannot be read
     */
    public function testLegacyReceiptPreventsLoadingTheSameReadyFileAgain(): void
    {
        Database::sql(
            'INSERT INTO `hilos_analytics_journal_file` (`node_id`, `file_name`, `record_count`, `loaded_ts`) VALUES (?, ?, 1, ?)',
            ['', 'legacy.jsonl', self::STARTED_TS],
        );
        $lines = $this->lines([
            AnalyticsJournalRecord::journal('', self::STARTED_TS),
            AnalyticsJournalRecord::workerSession(self::WORKER_KEY, 1, false, self::STARTED_TS),
        ]);

        $outcome = $this->loader()->load(self::NODE, 'legacy.jsonl', $lines);

        $this->assertTrue($outcome->alreadyLoaded);
        $this->assertSame([['0']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_worker_session`'));
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testPersonEventKeepsItsActorAndLoadsOnce(): void
    {
        $event = AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
            self::TOKEN, 42, null, 7, AnalyticsPersonEvent::ACTION, 'send', null, null, '127.0.0.1', self::STARTED_TS,
        ));
        $lines = $this->lines([$event]);
        $loader = $this->loader();
        $first = $loader->load(self::NODE, 'person-event.jsonl', $lines);
        $second = $loader->load(self::NODE, 'person-event.jsonl', $lines);

        $this->assertSame([], $first->skipped);
        $this->assertFalse($first->alreadyLoaded);
        $this->assertTrue($second->alreadyLoaded);
        $this->assertSame(
            [['42', '7', 'action', 'send', '127.0.0.1', (string)self::STARTED_TS]],
            $this->rows('SELECT e.`user_id`, e.`session_id`, e.`event_kind`, a.`name`, INET_NTOA(e.`ipv4`), e.`created_ts`
                FROM `hilos_analytics_person_event` e
                JOIN `hilos_analytics_action_name` a ON a.`id` = e.`action_name_id`'),
        );
    }

    public function testAttemptsAndTheirEvidenceMeetByKeyAfterAWriterRestart(): void
    {
        $actionTs = self::STARTED_TS + 2;
        $otherPageKey = '88888888888888888888888888888888';
        $otherPage = AnalyticsJournalRecord::pageSessionOpen($otherPageKey, self::OTHER_ACCEPT_KEY, 'chat', null, $actionTs - 1);
        $file = 'actions.jsonl';
        $firstFile = $this->lines([
            AnalyticsJournalRecord::journal(self::NODE, self::STARTED_TS),
            ...$this->sessions(),
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, self::STARTED_TS, self::RUN_KEY),
            AnalyticsJournalRecord::pageSessionOpen(self::PAGE_KEY, self::ACCEPT_KEY, 'chat', null, self::STARTED_TS + 1),
            AnalyticsJournalRecord::userAction(self::ACTION_KEY, self::ACCEPT_KEY, self::PAGE_KEY, 'send', null, $actionTs),
            AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                self::TOKEN, 43, null, 7, AnalyticsPersonEvent::ACTION, 'send', null, null, null, $actionTs + 5, self::ACTION_KEY,
            )),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
                self::OTHER_ACTION_KEY, AnalyticsActionActorKind::Takeover, 71, 72, $actionTs + 3,
            )),
            AnalyticsJournalRecord::agentUserAction(self::AGENT_KEY, self::OTHER_ACTION_KEY, 'send', null, $actionTs + 6),
        ]);
        $first = $this->loader()->load(self::NODE, $file, $firstFile);
        $this->assertFalse($first->alreadyLoaded);
        $this->assertSame([], $first->skipped);
        $accountAttempt = [self::ACTION_KEY, self::ACCEPT_KEY, self::PAGE_KEY, 'send', (string)$actionTs];
        $this->assertSame([[...$accountAttempt, null, null, null, null]], $this->actionAttempts());
        $this->assertSame([[self::OTHER_ACTION_KEY, 'takeover', '71', '72', (string)($actionTs + 3)]], $this->actionActors());
        $this->assertSame([[null]], $this->rows('SELECT `user_action_id` FROM `hilos_analytics_agent_user_action`'));

        $secondFile = $this->lines([
            AnalyticsJournalRecord::journal(self::OTHER_NODE, self::STARTED_TS),
            AnalyticsJournalRecord::wsConnectionOpen(self::OTHER_ACCEPT_KEY, null, self::STARTED_TS, self::OTHER_RUN_KEY),
            AnalyticsJournalRecord::userAction(self::OTHER_ACTION_KEY, self::OTHER_ACCEPT_KEY, $otherPageKey, 'send', null, $actionTs),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
                self::ACTION_KEY, AnalyticsActionActorKind::Account, 42, null, $actionTs + 4,
            )),
            AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                null, 71, 72, 8, AnalyticsPersonEvent::ACTION, 'send', null, null, null, $actionTs + 7, self::OTHER_ACTION_KEY,
            )),
            AnalyticsJournalRecord::agentUserAction(self::AGENT_KEY, self::ACTION_KEY, 'send', null, $actionTs + 8),
        ]);
        $writer = $this->loader();
        $second = $writer->load(self::OTHER_NODE, $file, $secondFile);
        $this->assertFalse($second->alreadyLoaded);
        $this->assertSame([], $second->skipped);
        $attempts = [
            [...$accountAttempt, 'account', '42', null, (string)($actionTs + 4)],
            [self::OTHER_ACTION_KEY, self::OTHER_ACCEPT_KEY, null, 'send', (string)$actionTs, 'takeover', '71', '72', (string)($actionTs + 3)],
        ];
        $personalActions = [
            [self::ACTION_KEY, '43', null, 'send', (string)($actionTs + 5)],
            [self::OTHER_ACTION_KEY, '71', '72', 'send', (string)($actionTs + 7)],
        ];
        $this->assertSame($attempts, $this->actionAttempts());
        $this->assertSame($personalActions, $this->personalActions());
        $attemptIds = $this->rows('SELECT `id` FROM `hilos_analytics_user_action` ORDER BY `action_key`');
        $personEventIds = $this->rows('SELECT `id` FROM `hilos_analytics_person_event` ORDER BY `action_key`');
        $agentLinks = 'SELECT LOWER(HEX(f.`user_action_key`)), f.`user_action_id`
            FROM `hilos_analytics_agent_user_action` f ORDER BY f.`user_action_key`, f.`id`';
        [$accountLink, $takeoverLink] = [[self::ACTION_KEY, $attemptIds[0][0]], [self::OTHER_ACTION_KEY, $attemptIds[1][0]]];
        $this->assertSame([$accountLink, $takeoverLink], $this->rows($agentLinks));

        $accountPage = [self::ACTION_KEY, self::ACCEPT_KEY, self::PAGE_KEY, self::PAGE_KEY, (string)$actionTs];
        $this->assertSame([
            $accountPage,
            [self::OTHER_ACTION_KEY, self::OTHER_ACCEPT_KEY, $otherPageKey, null, (string)$actionTs],
        ], $this->attemptPages());
        $pageFile = $this->lines([$otherPage]);
        $opened = $writer->load(self::OTHER_NODE, 'late-page.jsonl', $pageFile);
        $this->assertFalse($opened->alreadyLoaded);
        $this->assertSame([], $opened->skipped);
        $attempts[1][2] = $otherPageKey;
        $this->assertSame($attempts, $this->actionAttempts());

        $this->assertTrue($writer->load(self::NODE, $file, $firstFile)->alreadyLoaded);
        $this->assertTrue($writer->load(self::OTHER_NODE, $file, $secondFile)->alreadyLoaded);
        $this->assertTrue($writer->load(self::OTHER_NODE, 'late-page.jsonl', $pageFile)->alreadyLoaded);
        $this->assertSame([$accountLink, $takeoverLink], $this->rows($agentLinks));
        $this->assertFalse($writer->load(self::NODE, 'actions-copy.jsonl', $firstFile)->alreadyLoaded);
        $this->assertFalse($writer->load(self::OTHER_NODE, 'actions-copy.jsonl', $secondFile)->alreadyLoaded);
        $this->assertFalse($writer->load(self::OTHER_NODE, 'late-page-copy.jsonl', $pageFile)->alreadyLoaded);

        // A later copy can bring different facts under the same keys. The first attempt and personal event stay put.
        $this->load([
            AnalyticsJournalRecord::userAction(self::ACTION_KEY, self::ACCEPT_KEY, null, 'save', null, $actionTs - 1),
            AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                self::TOKEN, 44, null, 9, AnalyticsPersonEvent::ACTION, 'save', null, null, null, $actionTs + 9, self::ACTION_KEY,
            )),
        ], $writer);
        $this->assertSame($attempts, $this->actionAttempts());
        $this->assertSame([
            $accountPage,
            [self::OTHER_ACTION_KEY, self::OTHER_ACCEPT_KEY, $otherPageKey, $otherPageKey, (string)$actionTs],
        ], $this->attemptPages());
        $this->assertSame($personalActions, $this->personalActions());
        $this->assertSame($attemptIds, $this->rows('SELECT `id` FROM `hilos_analytics_user_action` ORDER BY `action_key`'));
        $this->assertSame($personEventIds, $this->rows('SELECT `id` FROM `hilos_analytics_person_event` ORDER BY `action_key`'));
        $this->assertSame([$accountLink, $accountLink, $takeoverLink, $takeoverLink], $this->rows($agentLinks));
        $this->assertSame([
            [self::ACCEPT_KEY, null, (string)self::STARTED_TS, null, self::NODE, self::RUN_KEY, (string)$actionTs],
            [self::OTHER_ACCEPT_KEY, null, (string)self::STARTED_TS, null, self::OTHER_NODE, self::OTHER_RUN_KEY, (string)$actionTs],
        ], $this->connections());
        $this->assertSame([
            [self::NODE, $file, '8'],
            [self::OTHER_NODE, $file, '5'],
            [self::OTHER_NODE, 'late-page.jsonl', '1'],
            [self::NODE, 'actions-copy.jsonl', '8'],
            [self::OTHER_NODE, 'actions-copy.jsonl', '5'],
            [self::OTHER_NODE, 'late-page-copy.jsonl', '1'],
            [self::NODE, $this->lastFileName(), '2'],
        ], $this->rows('SELECT `node_id`, `file_name`, `record_count` FROM `hilos_analytics_journal_file` ORDER BY `id`'));
    }

    public function testAttemptsKeepTheirOriginalPageOpeningOnTheirOwnConnection(): void
    {
        $ts = self::STARTED_TS;
        $nextPageKey = '88888888888888888888888888888888';
        $nextActionKey = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
        $unpagedActionKey = 'cccccccccccccccccccccccccccccccc';
        $warmActionKey = 'dddddddddddddddddddddddddddddddd';
        $coldActionKey = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
        $writer = $this->loader();
        $this->assertSame([], $this->load([
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, $ts, self::RUN_KEY),
            AnalyticsJournalRecord::wsConnectionOpen(self::OTHER_ACCEPT_KEY, null, $ts, self::RUN_KEY),
            AnalyticsJournalRecord::wsConnectionAttach(self::ACCEPT_KEY, self::TOKEN, null, null, $ts),
            AnalyticsJournalRecord::wsConnectionAttach(self::OTHER_ACCEPT_KEY, self::TOKEN, null, null, $ts),
            AnalyticsJournalRecord::userAction($unpagedActionKey, self::ACCEPT_KEY, null, 'send', null, $ts + 1),
            AnalyticsJournalRecord::userAction(self::ACTION_KEY, self::ACCEPT_KEY, self::PAGE_KEY, 'send', null, $ts + 5),
        ], $writer)->skipped);
        $this->assertSame([[self::TOKEN], [self::TOKEN]], $this->rows(
            'SELECT b.`session_token` FROM `hilos_analytics_ws_connection` c
             JOIN `hilos_analytics_browser_session` b ON b.`id` = c.`browser_session_id`',
        ));
        $waiting = [self::ACTION_KEY, self::ACCEPT_KEY, self::PAGE_KEY, null, (string)($ts + 5)];
        $unpaged = [$unpagedActionKey, self::ACCEPT_KEY, null, null, (string)($ts + 1)];
        $this->assertSame([$waiting, $unpaged], $this->attemptPages());
        $initialPresence = [[self::ACCEPT_KEY, (string)($ts + 5)], [self::OTHER_ACCEPT_KEY, (string)$ts]];
        $this->assertSame($initialPresence, $this->presence());

        $this->assertSame([], $this->load([
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
                self::ACTION_KEY, AnalyticsActionActorKind::Account, 42, null, $ts + 30,
            )),
            AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                self::TOKEN, 42, null, 7, AnalyticsPersonEvent::ACTION, 'send', null, null, null, $ts + 31, self::ACTION_KEY,
            )),
        ], $writer)->skipped);
        $this->assertSame($initialPresence, $this->presence());
        $this->assertSame([[self::ACTION_KEY, 'account', '42', null, (string)($ts + 30)]], $this->actionActors());
        $this->assertSame([[self::ACTION_KEY, '42', null, 'send', (string)($ts + 31)]], $this->personalActions());
        $this->assertSame([$waiting, $unpaged], $this->attemptPages());

        $this->assertSame([], $this->load([
            AnalyticsJournalRecord::pageSessionOpen($nextPageKey, self::ACCEPT_KEY, 'feed', null, $ts + 8),
            AnalyticsJournalRecord::userAction($nextActionKey, self::ACCEPT_KEY, $nextPageKey, 'send', null, $ts + 9),
        ], $writer)->skipped);
        $next = [$nextActionKey, self::ACCEPT_KEY, $nextPageKey, $nextPageKey, (string)($ts + 9)];
        $this->assertSame([$waiting, $next, $unpaged], $this->attemptPages());
        $presenceAfterNextAction = [[self::ACCEPT_KEY, (string)($ts + 9)], [self::OTHER_ACCEPT_KEY, (string)$ts]];
        $this->assertSame($presenceAfterNextAction, $this->presence());

        $opening = AnalyticsJournalRecord::pageSessionOpen(self::PAGE_KEY, self::ACCEPT_KEY, 'chat', null, $ts + 4);
        $this->assertSame([], $this->load([
            $opening,
            AnalyticsJournalRecord::pageSessionClose(self::PAGE_KEY, $ts + 7),
        ], $writer)->skipped);
        $original = [self::ACTION_KEY, self::ACCEPT_KEY, self::PAGE_KEY, self::PAGE_KEY, (string)($ts + 5)];
        $this->assertSame([$original, $next, $unpaged], $this->attemptPages());
        $this->assertSame($presenceAfterNextAction, $this->presence());

        // A row written before page_key was added already had a page link.
        Database::sql('INSERT INTO `hilos_analytics_user_action`
                (`action_key`, `ws_connection_id`, `page_session_id`, `action_name_id`, `created_ts`)
            SELECT UNHEX(?), `ws_connection_id`, `page_session_id`, `action_name_id`, ?
            FROM `hilos_analytics_user_action` WHERE `action_key` = UNHEX(?)',
            [self::OTHER_ACTION_KEY, $ts + 6, self::ACTION_KEY]);
        $legacy = [self::OTHER_ACTION_KEY, self::ACCEPT_KEY, null, self::PAGE_KEY, (string)($ts + 6)];
        $this->assertSame([$original, $next, $unpaged, $legacy], $this->attemptPages());

        $this->assertSame([], $this->load([
            AnalyticsJournalRecord::userAction($warmActionKey, self::OTHER_ACCEPT_KEY, self::PAGE_KEY, 'send', null, $ts + 10),
        ], $writer)->skipped);
        $warm = [$warmActionKey, self::OTHER_ACCEPT_KEY, self::PAGE_KEY, null, (string)($ts + 10)];
        $this->assertSame([$original, $next, $unpaged, $warm, $legacy], $this->attemptPages());

        $coldWriter = $this->loader();
        $this->assertSame([], $this->load([
            AnalyticsJournalRecord::userAction($coldActionKey, self::OTHER_ACCEPT_KEY, self::PAGE_KEY, 'send', null, $ts + 11),
        ], $coldWriter)->skipped);
        $cold = [$coldActionKey, self::OTHER_ACCEPT_KEY, self::PAGE_KEY, null, (string)($ts + 11)];
        $attemptPages = [$original, $next, $unpaged, $warm, $cold, $legacy];
        $this->assertSame($attemptPages, $this->attemptPages());

        $this->assertSame([], $this->load([
            $opening,
            AnalyticsJournalRecord::userAction(self::ACTION_KEY, self::ACCEPT_KEY, $nextPageKey, 'send', null, $ts + 12),
            AnalyticsJournalRecord::userAction($unpagedActionKey, self::ACCEPT_KEY, $nextPageKey, 'send', null, $ts + 13),
            AnalyticsJournalRecord::userAction(self::OTHER_ACTION_KEY, self::ACCEPT_KEY, $nextPageKey, 'send', null, $ts + 14),
        ], $writer)->skipped);
        $this->assertSame($attemptPages, $this->attemptPages());
        $this->assertSame([], $this->load([
            AnalyticsJournalRecord::pageSessionOpen(self::PAGE_KEY, self::OTHER_ACCEPT_KEY, 'chat', null, $ts + 15),
        ], $coldWriter)->skipped);
        $this->assertSame($attemptPages, $this->attemptPages());
        $this->assertSame([
            [self::PAGE_KEY, self::ACCEPT_KEY, (string)($ts + 4), (string)($ts + 7)],
            [$nextPageKey, self::ACCEPT_KEY, (string)($ts + 8), null],
        ], $this->rows('SELECT LOWER(HEX(p.`session_key`)), c.`accept_key`, p.`opened_ts`, p.`closed_ts`
            FROM `hilos_analytics_page_session` p JOIN `hilos_analytics_ws_connection` c ON c.`id` = p.`ws_connection_id`
            ORDER BY p.`opened_ts`'));
        $this->assertSame([[self::ACCEPT_KEY, (string)($ts + 9)], [self::OTHER_ACCEPT_KEY, (string)($ts + 11)]], $this->presence());

        $this->assertSame([], $this->load([
            AnalyticsJournalRecord::wsConnectionClose(self::ACCEPT_KEY, $ts + 16),
            AnalyticsJournalRecord::wsConnectionClose(self::OTHER_ACCEPT_KEY, $ts + 16),
        ], $writer)->skipped);
        $closedConnections = [
            [self::ACCEPT_KEY, null, (string)$ts, (string)($ts + 16), self::NODE, self::RUN_KEY, (string)($ts + 9)],
            [self::OTHER_ACCEPT_KEY, null, (string)$ts, (string)($ts + 16), self::NODE, self::RUN_KEY, (string)($ts + 11)],
        ];
        $this->assertSame($closedConnections, $this->connections());
        $this->assertSame([], $this->load([
            AnalyticsJournalRecord::pageSessionOpen(self::PAGE_KEY, self::ACCEPT_KEY, 'chat', null, $ts + 17),
            AnalyticsJournalRecord::userAction(self::ACTION_KEY, self::OTHER_ACCEPT_KEY, self::PAGE_KEY, 'send', null, $ts + 18),
        ], $coldWriter)->skipped);
        $this->assertSame($closedConnections, $this->connections());
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testEveryViewOfAPageStaysAndThePageHoldsTheParametersOfTheLatestOne(): void
    {
        $ts = self::STARTED_TS;
        $change = $this->pageChange(1, 'b', $ts);
        $loader = $this->loader();
        $lines = $this->lines([
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, $ts, self::RUN_KEY),
            $this->pageOpening('a', $ts),
            $change,
            $change,
            $this->pageChange(2, 'a', $ts),
            AnalyticsJournalRecord::pageSessionUpdate(
                self::PAGE_KEY, ['room' => 'c'], $ts + 5, new AnalyticsPageView(self::PAGE_OPENING_KEY, AnalyticsPageViewKind::Repeat, 3),
            ),
        ]);
        $this->assertSame([], $loader->load(self::NODE, 'hil-2744.jsonl', $lines)->skipped);

        $views = [
            [self::PAGE_KEY, '0', self::PAGE_OPENING_KEY, 'open', 'a', (string)$ts],
            [self::PAGE_KEY, '1', self::PAGE_OPENING_KEY, 'change', 'b', (string)$ts],
            [self::PAGE_KEY, '2', self::PAGE_OPENING_KEY, 'change', 'a', (string)$ts],
        ];
        $page = [self::PAGE_KEY, self::ACCEPT_KEY, 'a', (string)$ts, null];
        $this->assertSame($views, $this->pageViews());
        $this->assertSame([$page], $this->pageSessions());
        $this->assertSame([[self::ACCEPT_KEY, (string)($ts + 5)]], $this->presence());

        // The same file again, then its records under other moments and parameters in another file.
        $this->assertTrue($loader->load(self::NODE, 'hil-2744.jsonl', $lines)->alreadyLoaded);
        $this->load([$this->pageOpening('d', $ts + 7), $this->pageChange(2, 'd', $ts + 8)], $loader);
        $this->assertSame($views, $this->pageViews());
        $this->assertSame([$page], $this->pageSessions());

        // Another node may give its file the same name; its page counts its views from its own opening.
        $repeated = new AnalyticsPageView(self::PAGE_OPENING_KEY, AnalyticsPageViewKind::Repeat, 0);
        $loader->load(self::OTHER_NODE, 'hil-2744.jsonl', $this->lines([
            AnalyticsJournalRecord::wsConnectionOpen(self::OTHER_ACCEPT_KEY, null, $ts, self::OTHER_RUN_KEY),
            AnalyticsJournalRecord::pageSessionOpen(self::OTHER_PAGE_KEY, self::OTHER_ACCEPT_KEY, 'chat', ['room' => 'e'], $ts + 9, $repeated),
        ]));
        $this->assertSame($views, $this->pageViews());
        $this->assertSame([[self::OTHER_PAGE_KEY, self::OTHER_ACCEPT_KEY, 'e', (string)($ts + 9), null], $page], $this->pageSessions());

        $this->load([$this->pageChange(1, null, $ts + 10, self::OTHER_PAGE_KEY)], $loader, self::OTHER_NODE);
        $this->assertSame([[self::OTHER_PAGE_KEY, '1', self::PAGE_OPENING_KEY, 'change', null, (string)($ts + 10)], ...$views], $this->pageViews());
        $this->assertSame([[self::OTHER_PAGE_KEY, self::OTHER_ACCEPT_KEY, null, (string)($ts + 9), null], $page], $this->pageSessions());
    }

    /**
     * A guest opens a page, changes it twice and signs in: the tab comes back on another connection,
     * subscribes to the page again on its own and then changes it once more.
     *
     * @throws HilosException When a load fails
     */
    public function testAGuestsViewsReachTheTablesFromTheirFramesAndSurviveTheSignIn(): void
    {
        $guest = WebSocketClientTestProbe::createSocketless();
        $member = WebSocketClientTestProbe::createSocketless();
        $guest->acceptedActions = $member->acceptedActions = ['send'];
        $lines = $this->linesOfFrames(function (AnalyticsCollector $collector) use ($guest, $member): void {
            $guest->feedBrowserUpgrade(null);
            $collector->attachWsConnectionToBrowserSession($guest->acceptKey, self::TOKEN, null, null);
            $guest->feed($this->pageFrame('page_subscribe', ['room' => 'a', 'tab' => 'files'], 'open'));
            $guest->feed($this->pageFrame('page_update_subscription', ['room' => 'b']));
            $guest->feed($this->pageFrame('page_update_subscription', ['room' => 'c']));
            $guest->feed($guest::browserTextFrame('{"type":"action","action":"send","data":{}}'));
            $collector->renameBrowserSession(self::TOKEN, self::ROTATED_TOKEN);
            $guest->announceClose();
            $member->feedBrowserUpgrade(null);
            $collector->attachWsConnectionToBrowserSession($member->acceptKey, self::ROTATED_TOKEN, null, null);
            $member->feed($this->pageFrame('page_subscribe', ['room' => 'c', 'tab' => 'files'], 'repeat'));
            $member->feed($this->pageFrame('page_update_subscription', ['room' => 'd']));
            $member->feed($member::browserTextFrame('{"type":"action","action":"send","data":{}}'));
        });
        $records = array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
        $of = static fn(string $type): array => array_values(array_filter($records, static fn(array $record): bool => $record['t'] === $type));
        $openings = $of('page_session_open');
        $updates = $of('page_session_update');
        [$guestAction, $memberAction] = $of('user_action');
        $this->assertCount(2, $openings);
        $this->assertCount(3, $updates);
        [$guestPage, $memberPage] = array_column($openings, 'key');

        // The journal carries the last change of the guest twice.
        $loader = $this->loader();
        $changed = array_search($updates[1], $records, true);
        $this->assertIsInt($changed);
        $file = [...array_slice($lines, 0, $changed + 1), ...array_slice($lines, $changed)];
        $this->assertSame([], $loader->load(self::NODE, 'hil-2744.jsonl', $file)->skipped);
        $this->assertTrue($loader->load(self::NODE, 'hil-2744.jsonl', $file)->alreadyLoaded);

        $views = [
            [$guestPage, '0', self::PAGE_OPENING_KEY, 'open', 'a', (string)$openings[0]['ts']],
            [$guestPage, '1', self::PAGE_OPENING_KEY, 'change', 'b', (string)$updates[0]['ts']],
            [$guestPage, '2', self::PAGE_OPENING_KEY, 'change', 'c', (string)$updates[1]['ts']],
            [$memberPage, '1', self::PAGE_OPENING_KEY, 'change', 'd', (string)$updates[2]['ts']],
        ];
        $pages = [
            [$guestPage, $guest->acceptKey, 'c', (string)$openings[0]['ts'], (string)$of('page_session_close')[0]['ts']],
            [$memberPage, $member->acceptKey, 'd', (string)$openings[1]['ts'], null],
        ];
        $attempts = [
            [$guestAction['key'], $guest->acceptKey, $guestPage, $guestPage, (string)$guestAction['ts']],
            [$memberAction['key'], $member->acceptKey, $memberPage, $memberPage, (string)$memberAction['ts']],
        ];
        $byKey = static fn(array $first, array $second): int => strcmp($first[0] . $first[1], $second[0] . $second[1]);
        usort($views, $byKey);
        usort($pages, $byKey);
        usort($attempts, $byKey);
        $this->assertSame($views, $this->pageViews());
        $this->assertSame($pages, $this->pageSessions());
        $this->assertSame($attempts, $this->attemptPages());
        $this->assertSame([['4', '4']], $this->rows('SELECT COUNT(*), SUM(JSON_UNQUOTE(JSON_EXTRACT(d.`params_json`, \'$.tab\')) = \'files\')
            FROM `hilos_analytics_page_view` v JOIN `hilos_analytics_page_params` d ON d.`id` = v.`page_params_id`'));
    }

    /**
     * Both halves of the journal are loaded by writers that remember nothing, the later half first.
     *
     * @throws HilosException When a load fails
     */
    public function testAReturnToTheFirstParametersWithinOneMillisecondIsItsOwnView(): void
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $lines = $this->linesOfFrames(function () use ($client): void {
            $client->feedBrowserUpgrade(null);
            $client->feed(
                $this->pageFrame('page_subscribe', ['room' => 'a'], 'open')
                . $this->pageFrame('page_update_subscription', ['room' => 'b'])
                . $this->pageFrame('page_update_subscription', ['room' => 'a'])
                . $this->pageFrame('page_update_subscription', []),
            );
        });
        $records = array_map(
            static fn(string $line): array => [...json_decode($line, true, flags: JSON_THROW_ON_ERROR), 'ts' => self::STARTED_TS],
            $lines,
        );
        $this->assertSame(
            ['ws_connection_open', 'page_session_open', 'page_session_update', 'page_session_update', 'page_session_update'],
            array_column($records, 't'),
        );

        $this->load(array_slice($records, 3));
        $this->load(array_slice($records, 0, 3));

        $page = $records[1]['key'];
        $this->assertSame([
            [$page, '0', self::PAGE_OPENING_KEY, 'open', 'a', (string)self::STARTED_TS],
            [$page, '1', self::PAGE_OPENING_KEY, 'change', 'b', (string)self::STARTED_TS],
            [$page, '2', self::PAGE_OPENING_KEY, 'change', 'a', (string)self::STARTED_TS],
        ], $this->pageViews());
        $this->assertSame([[$page, $client->acceptKey, 'a', (string)self::STARTED_TS, null]], $this->pageSessions());
    }

    /**
     * Every file is loaded by a writer that remembers nothing of the ones before it.
     *
     * @throws HilosException When a load fails
     */
    public function testViewsLoadedInReverseOrderAddHistoryAndLeaveThePageAtItsLatestParameters(): void
    {
        $ts = self::STARTED_TS;
        $this->assertSame([], $this->load([
            $this->pageChange(2, 'c', $ts + 2),
            $this->pageChange(1, 'e', $ts + 6, self::OTHER_PAGE_KEY),
        ])->skipped);
        $latest = [self::PAGE_KEY, '2', self::PAGE_OPENING_KEY, 'change', 'c', (string)($ts + 2)];
        $changeOfOther = [self::OTHER_PAGE_KEY, '1', self::PAGE_OPENING_KEY, 'change', 'e', (string)($ts + 6)];
        $this->assertSame([$changeOfOther, $latest], $this->pageViews());
        $this->assertSame([], $this->pageSessions());

        // The other page carries on an opening already viewed, so its own opening is no view.
        $repeated = new AnalyticsPageView(self::PAGE_OPENING_KEY, AnalyticsPageViewKind::Repeat, 0);
        $this->load([
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, $ts, self::RUN_KEY),
            $this->pageOpening('a', $ts),
            AnalyticsJournalRecord::pageSessionClose(self::PAGE_KEY, $ts + 3),
            AnalyticsJournalRecord::pageSessionOpen(self::OTHER_PAGE_KEY, self::ACCEPT_KEY, 'chat', ['room' => 'c'], $ts + 5, $repeated),
        ]);
        $opening = [self::PAGE_KEY, '0', self::PAGE_OPENING_KEY, 'open', 'a', (string)$ts];
        $pages = [
            [self::OTHER_PAGE_KEY, self::ACCEPT_KEY, 'e', (string)($ts + 5), null],
            [self::PAGE_KEY, self::ACCEPT_KEY, 'c', (string)$ts, (string)($ts + 3)],
        ];
        $this->assertSame([$changeOfOther, $opening, $latest], $this->pageViews());
        $this->assertSame($pages, $this->pageSessions());

        $this->load([$this->pageChange(1, 'b', $ts + 1)]);
        $this->assertSame([
            $changeOfOther, $opening, [self::PAGE_KEY, '1', self::PAGE_OPENING_KEY, 'change', 'b', (string)($ts + 1)], $latest,
        ], $this->pageViews());
        $this->assertSame($pages, $this->pageSessions());
    }

    /**
     * @throws DatabaseException When a statement fails
     */
    public function testViewsBeyondOnePortionAreAllWrittenAndTheLastPageIsSettled(): void
    {
        $store = new AnalyticsStore();
        $store->openWsConnection(self::ACCEPT_KEY, null, self::STARTED_TS, self::NODE, self::RUN_KEY);
        $change = new AnalyticsPageView(self::PAGE_OPENING_KEY, AnalyticsPageViewKind::Change, 1);
        for ($number = 1; $number <= AnalyticsStore::FACT_PORTION_ROWS; $number++) {
            $store->updatePageSession(md5("page {$number}"), ['room' => 'b'], self::STARTED_TS, $change);
        }
        $this->assertSame(2 * AnalyticsStore::FACT_PORTION_ROWS, $store->pendingFactCount());

        $store->openPageSession(self::NODE, self::PAGE_KEY, self::ACCEPT_KEY, 'chat', ['room' => 'a'], self::STARTED_TS);
        $store->updatePageSession(self::PAGE_KEY, ['room' => 'b'], self::STARTED_TS + 1, $change);
        $store->flushFacts();

        $this->assertSame(0, $store->pendingFactCount());
        $this->assertSame(
            [[(string)(AnalyticsStore::FACT_PORTION_ROWS + 1)]], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_page_view`'),
        );
        $this->assertSame([[self::PAGE_KEY, self::ACCEPT_KEY, 'b', (string)self::STARTED_TS, null]], $this->pageSessions());
    }

    /**
     * The file breaks on the end of the launch: a portion of its views is written by then, the rest is buffered.
     *
     * @param bool $restartWriter Whether another writer retries the interrupted file
     * @throws HilosException When a load other than the broken one fails
     */
    #[TestWith([false], 'continue with the same writer')]
    #[TestWith([true], 'resume with a fresh writer')]
    public function testAnInterruptedFileLeavesNoViewAndEitherWriterLoadsItOnce(bool $restartWriter): void
    {
        $lastNo = AnalyticsStore::FACT_PORTION_ROWS + 1;
        $changes = [];
        for ($number = 1; $number <= $lastNo; $number++) {
            $changes[] = $this->pageChange($number, "room {$number}", self::STARTED_TS + $number);
        }
        $lines = $this->lines([
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, self::STARTED_TS, self::RUN_KEY),
            $this->pageOpening('a', self::STARTED_TS),
            ...$changes,
            AnalyticsJournalRecord::wsRunEnd(self::RUN_KEY, self::STARTED_TS + $lastNo),
        ]);
        $store = new AnalyticsStore();
        $loader = new AnalyticsJournalLoader($store);

        Database::sql('RENAME TABLE `hilos_analytics_ws_run_end` TO `hilos_analytics_ws_run_end_away`');
        try {
            $loader->load(self::NODE, 'hil-2744.jsonl', $lines);
            $this->fail('The load wrote into a table that is gone');
        } catch (DatabaseException) {
            // The failure under test.
        } finally {
            Database::sql('RENAME TABLE `hilos_analytics_ws_run_end_away` TO `hilos_analytics_ws_run_end`');
        }
        $this->assertSame(0, $store->pendingFactCount());
        foreach (['page_view', 'page_session', 'page_params', 'journal_file'] as $table) {
            $this->assertSame([['0']], $this->rows("SELECT COUNT(*) FROM `hilos_analytics_{$table}`"), $table);
        }

        $other = $this->loader();
        [$first, $second] = $restartWriter ? [$other, $loader] : [$loader, $other];
        $this->assertSame([], $first->load(self::NODE, 'hil-2744.jsonl', $lines)->skipped);
        $this->assertTrue($second->load(self::NODE, 'hil-2744.jsonl', $lines)->alreadyLoaded);

        $this->assertSame([[(string)($lastNo + 1), '0', (string)$lastNo]], $this->rows(
            'SELECT COUNT(*), MIN(`view_no`), MAX(`view_no`) FROM `hilos_analytics_page_view`',
        ));
        $this->assertSame(
            [[self::PAGE_KEY, self::ACCEPT_KEY, "room {$lastNo}", (string)self::STARTED_TS, null]],
            $this->pageSessions(),
        );
        $this->assertSame([[self::NODE, 'hil-2744.jsonl', (string)count($lines)]], $this->rows(
            'SELECT `node_id`, `file_name`, `record_count` FROM `hilos_analytics_journal_file`',
        ));
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testABrokenViewCostsItsRecordAndRecordsWithoutAViewKeepTheirOwnRules(): void
    {
        $ts = self::STARTED_TS;
        $opening = $this->pageOpening('c', $ts, self::OTHER_PAGE_KEY);
        $update = $this->pageChange(1, 'c', $ts);
        $outcome = $this->load([
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, $ts, self::RUN_KEY),
            $this->pageOpening('a', $ts),
            array_diff_key($opening, [AnalyticsJournalRecord::KEY_PAGE_OPENING_KEY => true]),
            [...$opening, AnalyticsJournalRecord::KEY_VIEW_NO => 1],
            array_diff_key($update, [AnalyticsJournalRecord::KEY_VIEW_NO => true]),
            [...$update, AnalyticsJournalRecord::KEY_VIEW_NO => 0],
            [...$update, AnalyticsJournalRecord::KEY_PAGE_VIEW_KIND => AnalyticsPageViewKind::Open->value],
            [...$update, AnalyticsJournalRecord::KEY_PAGE_VIEW_KIND => 'reopen'],
            [...$opening, AnalyticsJournalRecord::KEY_ACCEPT_KEY => 'unknown-connection'],
            $this->pageChange(2, 'b', $ts + 2),
        ]);

        $this->assertSame([
            AnalyticsJournalSkip::MALFORMED->value => 6,
            AnalyticsJournalSkip::UNKNOWN_CONNECTION->value => 1,
        ], $outcome->skipped);
        $views = [
            [self::PAGE_KEY, '0', self::PAGE_OPENING_KEY, 'open', 'a', (string)$ts],
            [self::PAGE_KEY, '2', self::PAGE_OPENING_KEY, 'change', 'b', (string)($ts + 2)],
        ];
        $page = [self::PAGE_KEY, self::ACCEPT_KEY, 'b', (string)$ts, null];
        $this->assertSame($views, $this->pageViews());
        $this->assertSame([$page], $this->pageSessions());

        $this->assertSame([], $this->load([
            AnalyticsJournalRecord::pageSessionOpen(self::OTHER_PAGE_KEY, self::ACCEPT_KEY, 'chat', ['room' => 'd'], $ts + 3),
            AnalyticsJournalRecord::pageSessionUpdate(self::OTHER_PAGE_KEY, ['room' => 'e'], $ts + 4),
        ])->skipped);
        $this->assertSame($views, $this->pageViews());
        $this->assertSame([[self::OTHER_PAGE_KEY, self::ACCEPT_KEY, 'e', (string)($ts + 3), null], $page], $this->pageSessions());
    }

    public function testGuestUnknownActorAndEvidenceWithoutAnAttemptStayDistinct(): void
    {
        $orphanKey = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
        $missingConnectionKey = 'cccccccccccccccccccccccccccccccc';
        $ts = self::STARTED_TS;
        $outcome = $this->load([
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, $ts),
            AnalyticsJournalRecord::userAction(self::ACTION_KEY, self::ACCEPT_KEY, null, 'sign_in', null, $ts),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(self::ACTION_KEY, AnalyticsActionActorKind::Guest, null, null, $ts)),
            AnalyticsJournalRecord::userAction(self::OTHER_ACTION_KEY, self::ACCEPT_KEY, null, 'send', null, $ts),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor($orphanKey, AnalyticsActionActorKind::Account, 42, null, $ts)),
            AnalyticsJournalRecord::userAction($missingConnectionKey, self::OTHER_ACCEPT_KEY, null, 'send', null, $ts),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor($missingConnectionKey, AnalyticsActionActorKind::Account, 43, null, $ts)),
        ]);
        $this->assertSame([AnalyticsJournalSkip::UNKNOWN_CONNECTION->value => 1], $outcome->skipped);
        $this->assertSame([
            [self::ACTION_KEY, self::ACCEPT_KEY, null, 'sign_in', (string)$ts, 'guest', null, null, (string)$ts],
            [self::OTHER_ACTION_KEY, self::ACCEPT_KEY, null, 'send', (string)$ts, null, null, null, null],
        ], $this->actionAttempts());
        $this->assertSame([
            [self::ACTION_KEY, 'guest', null, null, (string)$ts],
            [$orphanKey, 'account', '42', null, (string)$ts],
            [$missingConnectionKey, 'account', '43', null, (string)$ts],
        ], $this->actionActors());
        $this->assertSame([], $this->personalActions());

        $legacy = AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
            self::TOKEN, 42, null, 7, AnalyticsPersonEvent::ACTION, 'send', null, null, null, $ts,
        ));
        $this->load([$legacy]);
        $this->load([$legacy]);
        $this->assertSame([
            [null, '42', null, 'send', (string)$ts],
            [null, '42', null, 'send', (string)$ts],
        ], $this->personalActions());
        $this->assertSame([['unknown_connection', '1']], $this->rows('SELECT `reason`, `event_count` FROM `hilos_analytics_loss`'));
    }

    public function testContradictoryEvidenceKeepsAnIrreversibleConflictAndTheEarliestMoment(): void
    {
        $this->load([AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, self::STARTED_TS)]);
        $guest = [AnalyticsActionActorKind::Guest, null, null];
        $account = [AnalyticsActionActorKind::Account, 42, null];
        $cases = [
            [$guest, $account],
            [$account, $guest],
            [$account, [AnalyticsActionActorKind::Account, 43, null]],
            [[AnalyticsActionActorKind::Takeover, 42, 17], [AnalyticsActionActorKind::Takeover, 42, 18]],
        ];
        $expectedAttempts = [];
        $expectedActors = [];
        foreach ($cases as $index => [[$kind, $userId, $subjectUserId], [$otherKind, $otherUserId, $otherSubjectUserId]]) {
            $key = str_repeat((string)$index, 32);
            $this->load([
                AnalyticsJournalRecord::userAction($key, self::ACCEPT_KEY, null, 'send', null, self::STARTED_TS),
                AnalyticsJournalRecord::actionActor(new AnalyticsActionActor($key, $kind, $userId, $subjectUserId, 20)),
                AnalyticsJournalRecord::actionActor(new AnalyticsActionActor($key, $kind, $userId, $subjectUserId, 10)),
            ]);
            $this->assertSame([
                ...$expectedActors,
                [$key, $kind->value, $userId === null ? null : (string)$userId, $subjectUserId === null ? null : (string)$subjectUserId, '10'],
            ], $this->actionActors());

            $this->load([AnalyticsJournalRecord::actionActor(new AnalyticsActionActor($key, $otherKind, $otherUserId, $otherSubjectUserId, -10))]);
            $this->assertSame([...$expectedActors, [$key, 'conflict', null, null, '-10']], $this->actionActors());

            $this->load([
                AnalyticsJournalRecord::actionActor(new AnalyticsActionActor($key, $otherKind, $otherUserId, $otherSubjectUserId, 0)),
                AnalyticsJournalRecord::actionActor(new AnalyticsActionActor($key, $kind, $userId, $subjectUserId, -20)),
            ]);
            $expectedActors[] = [$key, 'conflict', null, null, '-20'];
            $expectedAttempts[] = [$key, self::ACCEPT_KEY, null, 'send', (string)self::STARTED_TS, 'conflict', null, null, '-20'];
            $this->assertSame($expectedActors, $this->actionActors());
            $this->assertSame($expectedAttempts, $this->actionAttempts());
        }
        $this->assertSame([], $this->personalActions());
    }

    public function testMalformedActorEvidenceAndPersonalKeysAreSkippedWithoutLosingTheirNeighbors(): void
    {
        $negativeKey = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
        $invalidKey = 'cccccccccccccccccccccccccccccccc';
        $futureTs = 4_102_444_800_000;
        $actor = AnalyticsJournalRecord::actionActor(new AnalyticsActionActor($invalidKey, AnalyticsActionActorKind::Account, 42, null, 0));
        $guest = AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(self::ACTION_KEY, AnalyticsActionActorKind::Guest, null, null, 0));
        $takeover = AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
            self::OTHER_ACTION_KEY, AnalyticsActionActorKind::Takeover, 71, 72, $futureTs,
        ));
        $missingFields = [];
        foreach (array_keys($actor) as $field) {
            $missingFields[] = array_diff_key($actor, [$field => true]);
        }
        $person = AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
            null, 42, null, 7, AnalyticsPersonEvent::ACTION, 'send', null, null, null, 0, self::ACTION_KEY,
        ));
        $signIn = AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
            null, 42, null, 7, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, 0,
        ));

        $outcome = $this->load([
            AnalyticsJournalRecord::journal(self::NODE, -1500),
            ...$missingFields,
            [...$actor, AnalyticsJournalRecord::KEY_ACTION_KEY => strtoupper($invalidKey)],
            [...$actor, AnalyticsJournalRecord::KEY_ACTION_KEY => 'short'],
            [...$actor, AnalyticsJournalRecord::KEY_ACTION_KEY => null],
            [...$actor, AnalyticsJournalRecord::KEY_ACTOR_KIND => 'conflict'],
            [...$actor, AnalyticsJournalRecord::KEY_ACTOR_KIND => 1],
            $guest,
            [...$guest, AnalyticsJournalRecord::KEY_USER_ID => 42],
            [...$guest, AnalyticsJournalRecord::KEY_SUBJECT_USER_ID => 42],
            [...$actor, AnalyticsJournalRecord::KEY_USER_ID => null],
            [...$actor, AnalyticsJournalRecord::KEY_USER_ID => 0],
            [...$actor, AnalyticsJournalRecord::KEY_SUBJECT_USER_ID => 17],
            [...$actor, AnalyticsJournalRecord::KEY_USER_ID => '42'],
            [...$actor, AnalyticsJournalRecord::KEY_ACTION_KEY => $negativeKey, AnalyticsJournalRecord::KEY_TS => -1500],
            [...$takeover, AnalyticsJournalRecord::KEY_USER_ID => null],
            [...$takeover, AnalyticsJournalRecord::KEY_SUBJECT_USER_ID => null],
            [...$takeover, AnalyticsJournalRecord::KEY_SUBJECT_USER_ID => 71],
            [...$takeover, AnalyticsJournalRecord::KEY_SUBJECT_USER_ID => -1],
            [...$actor, AnalyticsJournalRecord::KEY_TS => 10.5],
            [...$actor, AnalyticsJournalRecord::KEY_TS => '0'],
            [...$actor, AnalyticsJournalRecord::KEY_IP => null],
            $takeover,
            [...$person, AnalyticsJournalRecord::KEY_ACTION_KEY => null],
            $person,
            [...$person, AnalyticsJournalRecord::KEY_ACTION_KEY => 'short'],
            [...$person, AnalyticsJournalRecord::KEY_ACTION_KEY => strtoupper($invalidKey)],
            [...$person, AnalyticsJournalRecord::KEY_ACTION_KEY => $negativeKey, AnalyticsJournalRecord::KEY_TS => -1500],
            [...$signIn, AnalyticsJournalRecord::KEY_ACTION_KEY => $invalidKey],
            [...$person, AnalyticsJournalRecord::KEY_ACTION_KEY => self::OTHER_ACTION_KEY, AnalyticsJournalRecord::KEY_TS => $futureTs],
            [AnalyticsJournalRecord::KEY_TYPE => 'unrecognized'],
            AnalyticsJournalRecord::journalEnd(35, $futureTs),
        ]);
        $this->assertSame(35, $outcome->recordCount);
        $this->assertSame([AnalyticsJournalSkip::MALFORMED->value => 28, AnalyticsJournalSkip::UNKNOWN_TYPE->value => 1], $outcome->skipped);
        $this->assertSame([
            [self::ACTION_KEY, 'guest', null, null, '0'],
            [$negativeKey, 'account', '42', null, '-1500'],
            [self::OTHER_ACTION_KEY, 'takeover', '71', '72', (string)$futureTs],
        ], $this->actionActors());
        $this->assertSame([
            [self::ACTION_KEY, '42', null, 'send', '0'],
            [$negativeKey, '42', null, 'send', '-1500'],
            [self::OTHER_ACTION_KEY, '42', null, 'send', (string)$futureTs],
        ], $this->personalActions());
        $this->assertSame([
            ['malformed', '28', '-1500', (string)$futureTs],
            ['unknown_type', '1', '-1500', (string)$futureTs],
        ], $this->rows('SELECT `reason`, `event_count`, `from_ts`, `to_ts` FROM `hilos_analytics_loss` ORDER BY `id`'));
        $this->assertSame([[self::NODE, $this->lastFileName(), '35']], $this->rows(
            'SELECT `node_id`, `file_name`, `record_count` FROM `hilos_analytics_journal_file`',
        ));
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testLossAndLoaderSkipsBelongToTheFileAndLoadOnlyOnce(): void
    {
        $lines = $this->lines([
            AnalyticsJournalRecord::journal(self::NODE, self::STARTED_TS),
            AnalyticsJournalRecord::loss(AnalyticsLossReason::RESTORE, 4, self::STARTED_TS + 1, self::STARTED_TS + 2),
            [AnalyticsJournalRecord::KEY_TYPE => 'unrecognized'],
            [AnalyticsJournalRecord::KEY_TYPE => AnalyticsJournalRecord::TYPE_LOSS,
                AnalyticsJournalRecord::KEY_REASON => 'unexpected', AnalyticsJournalRecord::KEY_EVENTS => 2,
                AnalyticsJournalRecord::KEY_FROM_TS => self::STARTED_TS, AnalyticsJournalRecord::KEY_TO_TS => self::STARTED_TS],
            [AnalyticsJournalRecord::KEY_TYPE => AnalyticsJournalRecord::TYPE_LOSS,
                AnalyticsJournalRecord::KEY_REASON => AnalyticsLossReason::RESTORE->value, AnalyticsJournalRecord::KEY_EVENTS => 0,
                AnalyticsJournalRecord::KEY_FROM_TS => self::STARTED_TS, AnalyticsJournalRecord::KEY_TO_TS => self::STARTED_TS],
            AnalyticsJournalRecord::journalEnd(1, self::STARTED_TS + 10),
        ]);
        $loader = $this->loader();
        $first = $loader->load('node-a', 'loss.jsonl', $lines, 3);
        $second = $loader->load('node-a', 'loss.jsonl', $lines, 3);

        $this->assertFalse($first->alreadyLoaded);
        $this->assertTrue($second->alreadyLoaded);
        $this->assertSame(4, $first->recordCount);
        $this->assertSame([
            AnalyticsJournalSkip::UNKNOWN_TYPE->value => 1,
            AnalyticsJournalSkip::MALFORMED->value => 2,
        ], $first->skipped);
        $this->assertSame([
            ['node-a', 'restore', '4', (string)(self::STARTED_TS + 1), (string)(self::STARTED_TS + 2)],
            ['node-a', 'unknown_type', '1', (string)self::STARTED_TS, (string)(self::STARTED_TS + 10)],
            ['node-a', 'malformed', '2', (string)self::STARTED_TS, (string)(self::STARTED_TS + 10)],
            ['node-a', 'line_too_long', '3', (string)self::STARTED_TS, (string)(self::STARTED_TS + 10)],
        ], $this->rows('SELECT `node_id`, `reason`, `event_count`, `from_ts`, `to_ts` FROM `hilos_analytics_loss` ORDER BY `id`'));
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testSkipPeriodFallsBackToOpeningWhenThereIsNoEnd(): void
    {
        $this->load([
            AnalyticsJournalRecord::journal(self::NODE, self::STARTED_TS),
            ['t' => 'unrecognized'],
        ]);

        $this->assertSame([
            ['unknown_type', (string)self::STARTED_TS, (string)self::STARTED_TS],
        ], $this->rows('SELECT `reason`, `from_ts`, `to_ts` FROM `hilos_analytics_loss`'));
    }

    /**
     * @param int $ts Moment value under test
     * @throws HilosException When a load fails
     */
    #[DataProvider('supportedMoments')]
    public function testRecordsWithZeroNegativeAndPost2038MomentsAreLoadedWithoutRescaling(int $ts): void
    {
        $outcome = $this->load([
            AnalyticsJournalRecord::journal(self::NODE, $ts),
            ...$this->sessions(),
            AnalyticsJournalRecord::agentSystemSignal(self::AGENT_KEY, 'system_signal', null, $ts),
            ['t' => 'unrecognized'],
        ]);

        $this->assertFalse($outcome->alreadyLoaded);
        $this->assertSame(4, $outcome->recordCount);
        $this->assertSame(['unknown_type' => 1], $outcome->skipped);

        $signalRows = $this->rows('SELECT `created_ts` FROM `hilos_analytics_agent_system_signal`');
        $this->assertSame([[(string)$ts]], $signalRows);

        $lossRows = $this->rows('SELECT `reason`, `from_ts`, `to_ts` FROM `hilos_analytics_loss`');
        $this->assertSame([['unknown_type', (string)$ts, (string)$ts]], $lossRows);
    }

    /**
     * @return list<array{int}>
     */
    public static function supportedMoments(): array
    {
        return [
            [0],
            [-1500],
            [4102444800123],
        ];
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testStringAndFloatMomentsRemainMalformed(): void
    {
        foreach (['12345', 12345.67] as $invalidTs) {
            $outcome = $this->load([
                AnalyticsJournalRecord::journal(self::NODE, self::STARTED_TS),
                ...$this->sessions(),
                [
                    AnalyticsJournalRecord::KEY_TYPE => AnalyticsJournalRecord::TYPE_AGENT_SYSTEM_SIGNAL,
                    AnalyticsJournalRecord::KEY_AGENT_KEY => self::AGENT_KEY,
                    AnalyticsJournalRecord::KEY_SIGNAL => 'signal',
                    AnalyticsJournalRecord::KEY_PAYLOAD => null,
                    AnalyticsJournalRecord::KEY_TS => $invalidTs,
                ],
            ]);

            $this->assertSame(['malformed' => 1], $outcome->skipped);
            $this->assertSame([], $this->rows('SELECT * FROM `hilos_analytics_agent_system_signal`'));
        }
    }

    /**
     * The failure comes at the very end - the last fact table is gone when the facts are
     * written - after sessions and dictionary rows were inserted inside the transaction. Those
     * rows are rolled back, and a writer that kept their numbers in memory would hand the
     * second load numbers of rows that do not exist.
     *
     * @param bool $restartWriter Whether another writer retries the interrupted file
     * @throws HilosException When the second load fails
     */
    #[TestWith([false], 'continue with the same writer')]
    #[TestWith([true], 'resume with a fresh writer')]
    public function testAFailedLoadWritesNothingAndTheRetryUsesNoNumberOfTheRolledBackRows(bool $restartWriter): void
    {
        $loader = $this->loader();
        $lines = $this->lines([
            ...$this->sessions(),
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, self::STARTED_TS),
            $this->browserEntry(self::ENTRY_KEY, self::ACCEPT_KEY, self::STARTED_TS),
            $this->settingChange(self::STARTED_TS),
            AnalyticsJournalRecord::userAction(self::ACTION_KEY, self::ACCEPT_KEY, null, 'send', null, self::STARTED_TS),
            AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                self::TOKEN, 42, null, 7, AnalyticsPersonEvent::ACTION, 'send', null, null, null, self::STARTED_TS + 2, self::ACTION_KEY,
            )),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
                self::ACTION_KEY, AnalyticsActionActorKind::Account, 42, null, self::STARTED_TS + 1,
            )),
            AnalyticsJournalRecord::loss(AnalyticsLossReason::RESTORE, 2, self::STARTED_TS, self::STARTED_TS),
            AnalyticsJournalRecord::agentSystemSignal(self::AGENT_KEY, 'hil_1154_system', null, self::STARTED_TS),
            AnalyticsJournalRecord::agentCronSignal(self::AGENT_KEY, 'hil_1154_cron', null, self::STARTED_TS),
        ]);

        Database::sql('RENAME TABLE `hilos_analytics_agent_cron_signal` TO `hilos_analytics_agent_cron_signal_away`');
        try {
            $loader->load(self::NODE, 'hil-1154.jsonl', $lines);
            $this->fail('The load wrote into a table that is gone');
        } catch (DatabaseException) {
            // The failure under test.
        } finally {
            Database::sql('RENAME TABLE `hilos_analytics_agent_cron_signal_away` TO `hilos_analytics_agent_cron_signal`');
        }

        foreach ([
            'worker_session', 'agent_session', 'signal_name', 'agent_system_signal', 'ws_connection', 'browser_entry', 'setting_change',
            'browser_session', 'action_name', 'user_action', 'person_event', 'user_action_actor', 'journal_file',
        ] as $table) {
            $this->assertSame([['0']], $this->rows("SELECT COUNT(*) FROM `hilos_analytics_{$table}`"), $table);
        }
        $this->assertSame([['0']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_loss`'));

        $retry = $restartWriter ? $this->loader() : $loader;
        $outcome = $retry->load(self::NODE, 'hil-1154.jsonl', $lines);

        $this->assertFalse($outcome->alreadyLoaded);
        $this->assertSame([], $outcome->skipped);
        $this->assertSame(11, $outcome->recordCount);
        $this->assertSame(
            [[self::AGENT_KEY, self::WORKER_KEY, 'hil_1154_system']],
            $this->rows('SELECT LOWER(HEX(a.`session_key`)), LOWER(HEX(w.`session_key`)), n.`name`
                FROM `hilos_analytics_agent_system_signal` f
                JOIN `hilos_analytics_agent_session` a ON a.`id` = f.`agent_session_id`
                JOIN `hilos_analytics_worker_session` w ON w.`id` = a.`worker_session_id`
                JOIN `hilos_analytics_signal_name` n ON n.`id` = f.`signal_name_id`'),
        );
        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_agent_cron_signal`'));
        $this->assertSame(
            [[self::ENTRY_KEY, self::ACCEPT_KEY, (string)self::STARTED_TS, 'news.example', 'Newsletter', null, 'Spring', null, 'Feature']],
            $this->browserEntries(),
        );
        $this->assertSame([[self::CHANGE_KEY, 'site.title', 'update', (string)self::STARTED_TS]], $this->settingChanges());
        $this->assertSame(
            [[self::ACTION_KEY, self::ACCEPT_KEY, null, 'send', (string)self::STARTED_TS, 'account', '42', null, (string)(self::STARTED_TS + 1)]],
            $this->actionAttempts(),
        );
        $this->assertSame([[self::ACTION_KEY, '42', null, 'send', (string)(self::STARTED_TS + 2)]], $this->personalActions());
        $this->assertSame([[self::TOKEN]], $this->rows('SELECT b.`session_token` FROM `hilos_analytics_person_event` e
            JOIN `hilos_analytics_browser_session` b ON b.`id` = e.`browser_session_id`'));
        $this->assertTrue($retry->load(self::NODE, 'hil-1154.jsonl', $lines)->alreadyLoaded);
        $this->assertTrue($this->loader()->load(self::NODE, 'hil-1154.jsonl', $lines)->alreadyLoaded);
        $this->assertSame([[self::NODE, 'hil-1154.jsonl', '11']], $this->rows(
            'SELECT `node_id`, `file_name`, `record_count` FROM `hilos_analytics_journal_file`',
        ));
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testARenameOntoATakenTokenMergesTheVisit(): void
    {
        $outcome = $this->load([
            AnalyticsJournalRecord::browserSessionIdentity(self::TOKEN, 'user_id', '1', self::STARTED_TS),
            AnalyticsJournalRecord::browserSessionIdentity(self::ROTATED_TOKEN, 'user_id', '1', self::STARTED_TS + 1),
            AnalyticsJournalRecord::browserSessionRename(self::TOKEN, self::ROTATED_TOKEN, self::STARTED_TS + 2),
        ]);

        $this->assertSame([], $outcome->skipped);
        $this->assertSame(
            [[self::ROTATED_TOKEN]],
            $this->rows('SELECT `session_token` FROM `hilos_analytics_browser_session` ORDER BY `session_token`'),
        );
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testMasterRecordsLoadAfterAnAttachmentAndRepeatedKeysDoNotDuplicateRows(): void
    {
        $pageKey = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $actionKey = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
        $requestKey = 'cccccccccccccccccccccccccccccccc';
        $request = new AnalyticsApiRequest(
            $requestKey, self::TOKEN, 'GET', '/health', ['from' => 'test'], 'UA/1.0', 'en', null, self::STARTED_TS,
        );
        $this->load([
            AnalyticsJournalRecord::wsConnectionAttach(self::ACCEPT_KEY, self::TOKEN, null, null, self::STARTED_TS),
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, '127.0.0.1', self::STARTED_TS + 1),
            AnalyticsJournalRecord::pageSessionOpen($pageKey, self::ACCEPT_KEY, 'chat', ['room' => 1], self::STARTED_TS + 2),
            AnalyticsJournalRecord::pageSessionUpdate($pageKey, ['room' => 2], self::STARTED_TS + 3),
            AnalyticsJournalRecord::userAction($actionKey, self::ACCEPT_KEY, $pageKey, 'send', ['body' => 'hi'], self::STARTED_TS + 4),
            AnalyticsJournalRecord::wsConnectionIpChange(self::ACCEPT_KEY, '127.0.0.2', self::STARTED_TS + 5),
            AnalyticsJournalRecord::pageSessionClose($pageKey, self::STARTED_TS + 6),
            AnalyticsJournalRecord::wsConnectionClose(self::ACCEPT_KEY, self::STARTED_TS + 7),
            AnalyticsJournalRecord::apiRequest($request, 200, 12, self::STARTED_TS + 8),
        ]);
        $this->load([
            AnalyticsJournalRecord::pageSessionOpen($pageKey, self::ACCEPT_KEY, 'chat', ['room' => 1], self::STARTED_TS + 2),
            AnalyticsJournalRecord::userAction($actionKey, self::ACCEPT_KEY, $pageKey, 'send', ['body' => 'hi'], self::STARTED_TS + 4),
            AnalyticsJournalRecord::apiRequest($request, 200, 12, self::STARTED_TS + 8),
        ]);

        $this->assertSame([['1', '127.0.0.1', self::TOKEN]], $this->rows(
            'SELECT COUNT(*), INET_NTOA(`opened_ipv4`), b.`session_token`
             FROM `hilos_analytics_ws_connection` c
             JOIN `hilos_analytics_browser_session` b ON b.`id` = c.`browser_session_id`
             GROUP BY b.`session_token`, c.`opened_ipv4`',
        ));
        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_page_session`'));
        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_user_action`'));
        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_api_request`'));
        $this->assertSame([['127.0.0.2']], $this->rows(
            'SELECT INET_NTOA(`new_ipv4`) FROM `hilos_analytics_ws_connection_ipv4_change`',
        ));
    }

    /**
     * @param string $ip Address the request came from
     * @param ?string $ipv4 Address stored as IPv4
     * @param ?string $ipv6 Address stored as IPv6
     * @throws HilosException When a load fails
     */
    #[DataProvider('clientAddresses')]
    public function testARequestWithoutASessionKeepsItsClientDetailsOnItsOwnRow(string $ip, ?string $ipv4, ?string $ipv6): void
    {
        $outcome = $this->load([$this->apiRequest(null, 'UA/1.0', 'en', $ip)]);

        $this->assertSame([], $outcome->skipped);
        $this->assertSame([[null, $ipv4, $ipv6, 'UA/1.0', 'en', '200']], $this->apiRequests());
        foreach (['browser_session', 'ws_connection', 'person_event'] as $table) {
            $this->assertSame([['0']], $this->rows("SELECT COUNT(*) FROM `hilos_analytics_{$table}`"));
        }
    }

    /** @return iterable<string, array{string, ?string, ?string}> Address, and the column of its family that holds it */
    public static function clientAddresses(): iterable
    {
        yield 'IPv4' => ['203.0.113.7', '203.0.113.7', null];
        yield 'IPv6' => ['2001:db8::7', null, '2001:db8::7'];
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testClientDetailsARequestDidNotBringStayNull(): void
    {
        $outcome = $this->load([
            $this->apiRequest(null, null, null, null),
            $this->apiRequest(null, 'UA/1.0', null, null, self::ACTION_KEY),
        ]);

        $this->assertSame([], $outcome->skipped);
        $this->assertSame([
            [null, null, null, null, null, '200'],
            [null, null, null, 'UA/1.0', null, '200'],
        ], $this->apiRequests());
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testARequestRepeatedInAnotherFileLeavesItsRowAsItWas(): void
    {
        $this->load([$this->apiRequest(null, 'UA/1.0', 'en', '203.0.113.7')]);
        $id = $this->rows('SELECT `id` FROM `hilos_analytics_api_request`');
        $outcome = $this->load([$this->apiRequest(null, 'UA/2.0', 'de', '198.51.100.9')]);

        $this->assertFalse($outcome->alreadyLoaded);
        $this->assertSame([], $outcome->skipped);
        $this->assertSame($id, $this->rows('SELECT `id` FROM `hilos_analytics_api_request`'));
        $this->assertSame([[null, '203.0.113.7', null, 'UA/1.0', 'en', '200']], $this->apiRequests());
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testARequestRecordWithoutTheAddressKeyLoadsWithAnUnknownAddress(): void
    {
        $record = $this->apiRequest(null, 'UA/1.0', 'en', '203.0.113.7');
        unset($record[AnalyticsJournalRecord::KEY_IP]);

        $this->assertSame([], $this->load([$record])->skipped);
        $this->assertSame([], $this->load([$record])->skipped);

        $this->assertSame([[null, null, null, 'UA/1.0', 'en', '200']], $this->apiRequests());
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testARequestWithASessionLeavesItsClientDetailsToTheSession(): void
    {
        $outcome = $this->load([$this->apiRequest(self::TOKEN, 'UA/1.0', 'en', '203.0.113.7')]);

        $this->assertSame([], $outcome->skipped);
        $this->assertSame([[self::TOKEN, null, null, null, null, '200']], $this->apiRequests());
        $this->assertSame([[self::TOKEN, 'UA/1.0', 'en']], $this->rows(
            'SELECT b.`session_token`, u.`value`, l.`value` AS `languages` FROM `hilos_analytics_browser_session` b
             JOIN `hilos_analytics_user_agent` u ON u.`id` = b.`current_user_agent_id`
             JOIN `hilos_analytics_accept_language` l ON l.`id` = b.`current_accept_language_id`',
        ));
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testARequestRecordWhoseAddressIsNoTextIsMalformedAndItsNeighborLoads(): void
    {
        $outcome = $this->load([
            [...$this->apiRequest(null, 'UA/1.0', 'en', null, self::ACTION_KEY), AnalyticsJournalRecord::KEY_IP => 42],
            $this->apiRequest(null, 'UA/1.0', 'en', '203.0.113.7'),
        ]);

        $this->assertSame([AnalyticsJournalSkip::MALFORMED->value => 1], $outcome->skipped);
        $this->assertSame([[null, '203.0.113.7', null, 'UA/1.0', 'en', '200']], $this->apiRequests());
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testUnknownConnectionIsCountedForItsDependentRecords(): void
    {
        $key = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $outcome = $this->load([
            AnalyticsJournalRecord::wsConnectionIpChange(self::ACCEPT_KEY, '127.0.0.1', self::STARTED_TS),
            AnalyticsJournalRecord::pageSessionOpen($key, self::ACCEPT_KEY, 'chat', null, self::STARTED_TS),
            AnalyticsJournalRecord::userAction($key, self::ACCEPT_KEY, null, 'send', null, self::STARTED_TS),
        ]);
        $this->assertSame([AnalyticsJournalSkip::UNKNOWN_CONNECTION->value => 3], $outcome->skipped);
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testAnAddressChangeAfterAWriterRestartUsesTheLastStoredAddress(): void
    {
        $this->load([
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, '127.0.0.1', self::STARTED_TS),
            AnalyticsJournalRecord::wsConnectionIpChange(self::ACCEPT_KEY, '127.0.0.2', self::STARTED_TS + 1),
        ]);
        $this->load([
            AnalyticsJournalRecord::wsConnectionIpChange(self::ACCEPT_KEY, '127.0.0.2', self::STARTED_TS + 2),
            AnalyticsJournalRecord::wsConnectionIpChange(self::ACCEPT_KEY, '127.0.0.3', self::STARTED_TS + 3),
        ]);
        $this->assertSame([
            ['127.0.0.1', '127.0.0.2'],
            ['127.0.0.2', '127.0.0.3'],
        ], $this->rows('SELECT INET_NTOA(`old_ipv4`), INET_NTOA(`new_ipv4`)
            FROM `hilos_analytics_ws_connection_ipv4_change` ORDER BY `id`'));
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testAgentFactsLoadedBeforeTheirCausesKeepTheirRowsAndLinkWhenTheCausesArrive(): void
    {
        $outcome = $this->load([
            ...$this->sessions(),
            AnalyticsJournalRecord::agentUserAction(self::AGENT_KEY, self::ACTION_KEY, 'hil_1154_action', null, self::STARTED_TS),
            AnalyticsJournalRecord::apiAgentAction(self::REQUEST_KEY, self::AGENT_KEY, 'hil_1154_api', null, self::STARTED_TS),
        ]);

        $this->assertSame([], $outcome->skipped);
        $this->assertSame([[null]], $this->rows('SELECT `user_action_id` FROM `hilos_analytics_agent_user_action`'));
        $this->assertSame([[null]], $this->rows('SELECT `api_request_id` FROM `hilos_analytics_api_agent_action`'));

        $request = new AnalyticsApiRequest(self::REQUEST_KEY, null, 'GET', '/health', null, null, null, null, self::STARTED_TS);
        $this->load([
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, self::STARTED_TS),
            AnalyticsJournalRecord::userAction(self::ACTION_KEY, self::ACCEPT_KEY, null, 'send', null, self::STARTED_TS),
            AnalyticsJournalRecord::apiRequest($request, 200, 1, self::STARTED_TS + 1),
        ]);
        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_agent_user_action` WHERE `user_action_id` IS NOT NULL'));
        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_api_agent_action` WHERE `api_request_id` IS NOT NULL'));
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testAgentFactsLinkToCausesLoadedFirst(): void
    {
        $request = new AnalyticsApiRequest(self::REQUEST_KEY, null, 'GET', '/health', null, null, null, null, self::STARTED_TS);
        $this->load([
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, self::STARTED_TS),
            AnalyticsJournalRecord::userAction(self::ACTION_KEY, self::ACCEPT_KEY, null, 'send', null, self::STARTED_TS),
            AnalyticsJournalRecord::apiRequest($request, 200, 1, self::STARTED_TS + 1),
        ]);
        $this->load([
            ...$this->sessions(),
            AnalyticsJournalRecord::agentUserAction(self::AGENT_KEY, self::ACTION_KEY, 'hil_1154_action', null, self::STARTED_TS),
            AnalyticsJournalRecord::apiAgentAction(self::REQUEST_KEY, self::AGENT_KEY, 'hil_1154_api', null, self::STARTED_TS),
        ]);
        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_agent_user_action` WHERE `user_action_id` IS NOT NULL'));
        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_api_agent_action` WHERE `api_request_id` IS NOT NULL'));
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testWhatCannotBeAppliedIsPassedOverAndTheFileStillLoads(): void
    {
        $lines = $this->lines([
            ...$this->sessions(),
            ['t' => 'hil_1154_unknown'],
            AnalyticsJournalRecord::agentSystemSignal('00000000000000000000000000000000', 'hil_1154_system', null, self::STARTED_TS),
            [AnalyticsJournalRecord::KEY_TYPE => AnalyticsJournalRecord::TYPE_AGENT_SYSTEM_SIGNAL, AnalyticsJournalRecord::KEY_AGENT_KEY => 'x'],
            // Larger than the INT UNSIGNED column it goes into: the database would refuse the whole file.
            AnalyticsJournalRecord::workerSession('11111111111111111111111111111111', 4_294_967_296, false, self::STARTED_TS),
            AnalyticsJournalRecord::agentSystemSignal(self::AGENT_KEY, 'hil_1154_system', null, self::STARTED_TS),
        ]);
        // The tail a machine crash leaves: the last line cut in half.
        $lines[] = '{"t":"agent_system_signal","agentKey":"' . self::AGENT_KEY;

        $outcome = $this->loader()->load(self::NODE, 'hil-1154.jsonl', $lines);

        $this->assertFalse($outcome->alreadyLoaded);
        $this->assertSame(
            [
                AnalyticsJournalSkip::UNKNOWN_TYPE->value => 1,
                AnalyticsJournalSkip::UNKNOWN_SESSION->value => 1,
                AnalyticsJournalSkip::MALFORMED->value => 3,
            ],
            $outcome->skipped,
        );
        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_agent_system_signal`'));
        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_journal_file`'));
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testLastSeenOfABrowserSessionNeverMovesBack(): void
    {
        Database::sql(
            'INSERT INTO `hilos_analytics_ws_connection` (`accept_key`, `opened_ts`) VALUES (?, ?)',
            [self::ACCEPT_KEY, self::STARTED_TS],
        );

        $this->load([
            AnalyticsJournalRecord::wsConnectionAttach(self::ACCEPT_KEY, self::TOKEN, null, null, self::STARTED_TS + 100),
            AnalyticsJournalRecord::browserSessionIdentity(self::TOKEN, 'user_id', '1', self::STARTED_TS + 50),
        ]);

        $this->assertSame(
            [[(string)(self::STARTED_TS + 100)]],
            $this->rows('SELECT `last_seen_ts` FROM `hilos_analytics_browser_session`'),
        );
    }

    /**
     * @param bool $earlierFileFirst Whether to load the file with the earlier source time first
     * @throws HilosException When the journal cannot be loaded
     */
    #[DataProvider('browserEntryFileOrders')]
    public function testEarliestBrowserEntryKeepsOneWholeSourceAcrossFilesAndNodes(bool $earlierFileFirst): void
    {
        $sameSourceKey = 'dddddddddddddddddddddddddddddddd';
        $file = '000000000001-0000000000000000.jsonl';
        $earlier = $this->lines([
            AnalyticsJournalRecord::wsConnectionOpen('earlier-connection', null, -200),
            $this->browserEntry(self::ENTRY_KEY, 'earlier-connection', -150),
        ]);
        $laterEntry = AnalyticsBrowserEntry::fromBrowser(null, self::ENTRY_KEY, utmMedium: 'Email', utmTerm: 'Later');
        $this->assertNotNull($laterEntry);
        $later = $this->lines([
            AnalyticsJournalRecord::wsConnectionOpen('later-connection', null, 0),
            AnalyticsJournalRecord::browserEntry($laterEntry, 'later-connection', 20),
        ]);

        [$firstNode, $firstLines] = $earlierFileFirst ? ['first-node', $earlier] : ['second-node', $later];
        [$secondNode, $secondLines] = $earlierFileFirst ? ['second-node', $later] : ['first-node', $earlier];
        $this->assertSame([], $this->loader()->load($firstNode, $file, $firstLines)->skipped);
        $firstId = $this->rows('SELECT `id` FROM `hilos_analytics_browser_entry`');
        $this->assertCount(1, $firstId);
        $this->assertSame([], $this->loader()->load($secondNode, $file, $secondLines)->skipped);
        $this->assertSame($firstId, $this->rows('SELECT `id` FROM `hilos_analytics_browser_entry`'));
        $this->assertTrue($this->loader()->load($firstNode, $file, $firstLines)->alreadyLoaded);

        $this->load([
            AnalyticsJournalRecord::browserEntry($laterEntry, 'later-connection', -150),
            $this->browserEntry($sameSourceKey, 'earlier-connection', -150),
        ]);
        $this->assertSame(
            [
                [self::ENTRY_KEY, 'earlier-connection', '-150', 'news.example', 'Newsletter', null, 'Spring', null, 'Feature'],
                [$sameSourceKey, 'earlier-connection', '-150', 'news.example', 'Newsletter', null, 'Spring', null, 'Feature'],
            ],
            $this->browserEntries(),
        );
        $this->assertSame($firstId, $this->rows('SELECT `id` FROM `hilos_analytics_browser_entry` ORDER BY `id` LIMIT 1'));
        $this->assertSame([['0']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_browser_session`'));
        $this->load([AnalyticsJournalRecord::wsConnectionAttach('earlier-connection', self::TOKEN, null, null, 25)]);
        $this->assertSame([[self::TOKEN], [self::TOKEN]], $this->rows(
            'SELECT b.`session_token` FROM `hilos_analytics_browser_entry` e
             JOIN `hilos_analytics_ws_connection` c ON c.`id` = e.`ws_connection_id`
             JOIN `hilos_analytics_browser_session` b ON b.`id` = c.`browser_session_id`',
        ));
    }

    /** @return iterable<string, array{bool}> Whether source chronology matches load order */
    public static function browserEntryFileOrders(): iterable
    {
        yield 'chronological file order' => [true];
        yield 'reverse file order' => [false];
    }

    /** @throws HilosException When the journal cannot be loaded */
    public function testMalformedAndOrphanedBrowserEntriesLeaveTheNeighboringArrivalIntact(): void
    {
        $entry = $this->browserEntry(self::ENTRY_KEY, self::ACCEPT_KEY, 0);
        $missingField = $entry;
        unset($missingField['utmMedium']);
        $outcome = $this->load([
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, -10),
            $missingField,
            [...$entry, 'entryKey' => self::ENTRY_KEY . "\n"],
            [...$entry, 'acceptKey' => str_repeat('a', 101)],
            [...$entry, 'ts' => '0'],
            [...$entry, 'referrerDomain' => 'News.Example.'],
            [...$entry, 'utmMedium' => ' Email '],
            [...$entry, 'utmTerm' => str_repeat('é', 256)],
            [...$entry, 'utmContent' => ['news']],
            [...$entry, 'acceptKey' => 'unknown-connection'],
            $entry,
        ]);

        $this->assertSame(11, $outcome->recordCount);
        $this->assertSame([
            AnalyticsJournalSkip::MALFORMED->value => 8,
            AnalyticsJournalSkip::UNKNOWN_CONNECTION->value => 1,
        ], $outcome->skipped);
        $this->assertSame(
            [[self::ENTRY_KEY, self::ACCEPT_KEY, '0', 'news.example', 'Newsletter', null, 'Spring', null, 'Feature']],
            $this->browserEntries(),
        );
        $this->assertSame([['0']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_person_event`'));
        $this->assertSame([['0']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_page_session`'));
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testASettingChangeRepeatedInAnotherFileLeavesItsRowAsItWas(): void
    {
        $this->load([$this->settingChange(self::STARTED_TS)]);
        $id = $this->rows('SELECT `id` FROM `hilos_analytics_setting_change`');
        $outcome = $this->load([
            AnalyticsJournalRecord::settingChange(self::CHANGE_KEY, 'mail.from', AnalyticsSettingOperation::Delete, self::STARTED_TS + 5),
        ]);

        $this->assertFalse($outcome->alreadyLoaded);
        $this->assertSame([], $outcome->skipped);
        $this->assertSame($id, $this->rows('SELECT `id` FROM `hilos_analytics_setting_change`'));
        $this->assertSame([[self::CHANGE_KEY, 'site.title', 'update', (string)self::STARTED_TS]], $this->settingChanges());
    }

    /**
     * A key of a hundred characters fits its column and loads; one longer would have the database refuse the whole file.
     *
     * @throws HilosException When a load fails
     */
    public function testMalformedSettingChangesAreCountedAsLostAndTheirNeighborsLoad(): void
    {
        $change = $this->settingChange(self::STARTED_TS);
        $withoutOperation = $change;
        unset($withoutOperation[AnalyticsJournalRecord::KEY_OPERATION]);
        $longest = str_repeat('s', 100);
        $outcome = $this->load([
            [...$change, AnalyticsJournalRecord::KEY_OPERATION => 'clear'],
            [...$change, AnalyticsJournalRecord::KEY_SETTING => ''],
            [...$change, AnalyticsJournalRecord::KEY_SETTING => $longest . 's'],
            $withoutOperation,
            [...$change, AnalyticsJournalRecord::KEY_SETTING => $longest],
        ]);

        $this->assertSame(5, $outcome->recordCount);
        $this->assertSame([AnalyticsJournalSkip::MALFORMED->value => 4], $outcome->skipped);
        $this->assertSame([[self::CHANGE_KEY, $longest, 'update', (string)self::STARTED_TS]], $this->settingChanges());
        $this->assertSame([['malformed', '4']], $this->rows('SELECT `reason`, `event_count` FROM `hilos_analytics_loss`'));
    }

    /**
     * @param bool $endFirst Whether the end of the launch is loaded before the opening it bounds
     * @throws HilosException When a load fails
     */
    #[DataProvider('runEndOrders')]
    public function testTheEndOfALaunchKeepsItsEarliestMomentOnItsOwnNodeAndClosesNothing(bool $endFirst): void
    {
        $opening = AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, '192.0.2.1', self::STARTED_TS, self::RUN_KEY);
        $end = AnalyticsJournalRecord::wsRunEnd(self::RUN_KEY, self::STARTED_TS + 50);
        foreach ($endFirst ? [$end, $opening] : [$opening, $end] as $record) {
            $this->assertSame([], $this->load([$record])->skipped);
        }
        $this->load([AnalyticsJournalRecord::wsRunEnd(self::RUN_KEY, self::STARTED_TS + 90)], node: self::OTHER_NODE);

        $this->load([AnalyticsJournalRecord::wsRunEnd(self::RUN_KEY, self::STARTED_TS + 70)]);
        $this->assertSame([
            [self::NODE, self::RUN_KEY, (string)(self::STARTED_TS + 50)],
            [self::OTHER_NODE, self::RUN_KEY, (string)(self::STARTED_TS + 90)],
        ], $this->runEnds());

        $this->load([AnalyticsJournalRecord::wsRunEnd(self::RUN_KEY, self::STARTED_TS + 40)]);
        $this->assertSame([
            [self::NODE, self::RUN_KEY, (string)(self::STARTED_TS + 40)],
            [self::OTHER_NODE, self::RUN_KEY, (string)(self::STARTED_TS + 90)],
        ], $this->runEnds());
        $this->assertSame([
            [self::ACCEPT_KEY, '192.0.2.1', (string)self::STARTED_TS, null, self::NODE, self::RUN_KEY, (string)self::STARTED_TS],
        ], $this->connections());
    }

    /** @return iterable<string, array{bool}> Whether the end is loaded first */
    public static function runEndOrders(): iterable
    {
        yield 'end before the opening' => [true];
        yield 'end after the opening' => [false];
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testACloseLoadedBeforeItsOpeningWaitsForItAndALateCloseIsStillExact(): void
    {
        $this->assertSame([], $this->load([AnalyticsJournalRecord::wsConnectionClose(self::ACCEPT_KEY, self::STARTED_TS + 30)])->skipped);
        $this->assertSame([
            [self::ACCEPT_KEY, null, (string)(self::STARTED_TS + 30), (string)(self::STARTED_TS + 30), null, null, null],
        ], $this->connections());

        $this->load([
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, '192.0.2.1', self::STARTED_TS + 10, self::RUN_KEY),
            AnalyticsJournalRecord::wsConnectionOpen(self::OTHER_ACCEPT_KEY, null, self::STARTED_TS + 11, self::RUN_KEY),
            AnalyticsJournalRecord::wsRunEnd(self::RUN_KEY, self::STARTED_TS + 40),
        ]);
        $this->load([AnalyticsJournalRecord::wsConnectionClose(self::OTHER_ACCEPT_KEY, self::STARTED_TS + 45)]);

        $this->assertSame([
            [self::ACCEPT_KEY, '192.0.2.1', (string)(self::STARTED_TS + 10), (string)(self::STARTED_TS + 30),
                self::NODE, self::RUN_KEY, (string)(self::STARTED_TS + 10)],
            [self::OTHER_ACCEPT_KEY, null, (string)(self::STARTED_TS + 11), (string)(self::STARTED_TS + 45),
                self::NODE, self::RUN_KEY, (string)(self::STARTED_TS + 11)],
        ], $this->connections());
    }

    /**
     * The key ending in a line break is one read from a file and not trimmed: the database would turn
     * it into NULL and refuse the whole file.
     *
     * @throws HilosException When a load fails
     */
    public function testALaunchKeyMayBeAbsentFromAnOpeningButABrokenOneCostsItsRecord(): void
    {
        $opening = AnalyticsJournalRecord::wsConnectionOpen(self::OTHER_ACCEPT_KEY, null, self::STARTED_TS, self::RUN_KEY);
        $end = AnalyticsJournalRecord::wsRunEnd(self::RUN_KEY, self::STARTED_TS + 9);
        $outcome = $this->load([
            [...$opening, AnalyticsJournalRecord::KEY_RUN_KEY => null],
            [...$opening, AnalyticsJournalRecord::KEY_RUN_KEY => substr(self::RUN_KEY, 1)],
            [...$opening, AnalyticsJournalRecord::KEY_TS => (string)self::STARTED_TS],
            [...$end, AnalyticsJournalRecord::KEY_RUN_KEY => self::RUN_KEY . "\n"],
            [...$end, AnalyticsJournalRecord::KEY_TS => self::STARTED_TS + 0.5],
            array_diff_key($end, [AnalyticsJournalRecord::KEY_RUN_KEY => true]),
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, self::STARTED_TS),
            AnalyticsJournalRecord::wsRunEnd(self::OTHER_RUN_KEY, self::STARTED_TS + 9),
        ]);

        $this->assertSame(8, $outcome->recordCount);
        $this->assertSame([AnalyticsJournalSkip::MALFORMED->value => 6], $outcome->skipped);
        $this->assertSame([['malformed', '6']], $this->rows('SELECT `reason`, `event_count` FROM `hilos_analytics_loss`'));
        $this->assertSame([[self::NODE, self::OTHER_RUN_KEY, (string)(self::STARTED_TS + 9)]], $this->runEnds());
        $this->assertSame([
            [self::ACCEPT_KEY, null, (string)self::STARTED_TS, null, self::NODE, null, (string)self::STARTED_TS],
        ], $this->connections());

        $this->load([AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, self::STARTED_TS, self::RUN_KEY)]);
        $this->load([AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, self::STARTED_TS)]);
        $this->assertSame([
            [self::ACCEPT_KEY, null, (string)self::STARTED_TS, null, self::NODE, self::RUN_KEY, (string)self::STARTED_TS],
        ], $this->connections());
    }

    /**
     * The file breaks on the end of the launch, after its opening was written and its action buffered.
     *
     * @throws HilosException When a load other than the broken one fails
     */
    public function testAnInterruptedFileLeavesNoLaunchOrPresenceAndAnotherWriterLoadsItOnce(): void
    {
        $loader = $this->loader();
        $opening = AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, '192.0.2.1', self::STARTED_TS, self::RUN_KEY);
        $lines = $this->lines([
            $opening,
            AnalyticsJournalRecord::userAction(self::ACTION_KEY, self::ACCEPT_KEY, null, 'send', null, self::STARTED_TS + 5),
            AnalyticsJournalRecord::wsRunEnd(self::RUN_KEY, self::STARTED_TS + 9),
        ]);

        Database::sql('RENAME TABLE `hilos_analytics_ws_run_end` TO `hilos_analytics_ws_run_end_away`');
        try {
            $loader->load(self::NODE, 'hil-2742.jsonl', $lines);
            $this->fail('The load wrote into a table that is gone');
        } catch (DatabaseException) {
            // The failure under test.
        } finally {
            Database::sql('RENAME TABLE `hilos_analytics_ws_run_end_away` TO `hilos_analytics_ws_run_end`');
        }
        $this->assertSame([], $this->connections());

        // The writer that failed goes on with another file: the action it buffered must not reach it.
        $this->load([$opening], $loader);
        $this->assertSame([
            [self::ACCEPT_KEY, '192.0.2.1', (string)self::STARTED_TS, null, self::NODE, self::RUN_KEY, (string)self::STARTED_TS],
        ], $this->connections());

        $this->assertFalse($this->loader()->load(self::NODE, 'hil-2742.jsonl', $lines)->alreadyLoaded);
        $this->assertTrue($this->loader()->load(self::NODE, 'hil-2742.jsonl', $lines)->alreadyLoaded);
        $this->assertSame([
            [self::ACCEPT_KEY, '192.0.2.1', (string)self::STARTED_TS, null, self::NODE, self::RUN_KEY, (string)(self::STARTED_TS + 5)],
        ], $this->connections());
        $this->assertSame([[self::NODE, self::RUN_KEY, (string)(self::STARTED_TS + 9)]], $this->runEnds());
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testPresenceIsTheLatestMomentWhicheverPortionCarriesIt(): void
    {
        $action = static fn(string $acceptKey, int $ts): array => AnalyticsJournalRecord::userAction(
            md5("{$acceptKey} {$ts}"), $acceptKey, null, 'send', null, $ts,
        );
        $portion = array_fill(
            0, AnalyticsStore::FACT_PORTION_ROWS, AnalyticsJournalRecord::workerSystemSignal(self::WORKER_KEY, 'hil_2742_fill', null, 0),
        );

        $this->load([
            ...$this->sessions(),
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, -3000, self::RUN_KEY),
            AnalyticsJournalRecord::wsConnectionOpen(self::OTHER_ACCEPT_KEY, null, -3000, self::RUN_KEY),
            $action(self::ACCEPT_KEY, 0),
            $action(self::ACCEPT_KEY, -1500),
            $action(self::OTHER_ACCEPT_KEY, -2000),
            ...$portion,
            $action(self::ACCEPT_KEY, -1000),
            $action(self::OTHER_ACCEPT_KEY, -500),
        ]);
        $presence = [[self::ACCEPT_KEY, '0'], [self::OTHER_ACCEPT_KEY, '-500']];
        $this->assertSame($presence, $this->presence());

        $this->load([
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, null, -3000, self::RUN_KEY),
            $action(self::OTHER_ACCEPT_KEY, -501),
        ]);
        $this->assertSame($presence, $this->presence());
    }

    public function testBufferedPresenceFillsThePortionOncePerConnectionAndPage(): void
    {
        $store = new AnalyticsStore();
        $store->addConnectionPresence(self::NODE, self::ACCEPT_KEY, 1);
        $store->addConnectionPresence(self::NODE, self::ACCEPT_KEY, 2);
        $store->addConnectionPresence(self::NODE, self::OTHER_ACCEPT_KEY, 1);
        $store->addPagePresence(self::NODE, self::PAGE_KEY, 1);

        $this->assertSame(3, $store->pendingFactCount());
        $store->flushFacts();
        $this->assertSame(0, $store->pendingFactCount());
    }

    /**
     * @param array<string, mixed> $record Record loaded 50 ms after the opening of the connection
     * @param int $presentAfter Milliseconds between the opening and the presence proven in the end
     * @throws HilosException When a load fails
     */
    #[DataProvider('presenceEvidence')]
    public function testOnlyWhatTheConnectionItselfDidRaisesItsPresence(array $record, int $presentAfter): void
    {
        $this->load([
            ...$this->sessions(),
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, '192.0.2.1', self::STARTED_TS, self::RUN_KEY),
            AnalyticsJournalRecord::pageSessionOpen(self::PAGE_KEY, self::ACCEPT_KEY, 'chat', null, self::STARTED_TS + 1),
            AnalyticsJournalRecord::wsConnectionOpen(self::OTHER_ACCEPT_KEY, null, self::STARTED_TS, self::RUN_KEY),
        ]);

        $this->assertSame([], $this->load([$record])->skipped);
        $this->assertSame([
            [self::ACCEPT_KEY, (string)(self::STARTED_TS + $presentAfter)],
            [self::OTHER_ACCEPT_KEY, (string)self::STARTED_TS],
        ], $this->presence());
    }

    /** @return iterable<string, array{array<string, mixed>, int}> A record of one kind, and the presence after it */
    public static function presenceEvidence(): iterable
    {
        $ts = self::STARTED_TS + 50;
        $entry = AnalyticsBrowserEntry::fromBrowser(null, self::ENTRY_KEY);
        self::assertNotNull($entry);

        yield 'arrival by a link' => [AnalyticsJournalRecord::browserEntry($entry, self::ACCEPT_KEY, $ts), 50];
        yield 'address change' => [AnalyticsJournalRecord::wsConnectionIpChange(self::ACCEPT_KEY, '192.0.2.2', $ts), 50];
        yield 'page opening' => [
            AnalyticsJournalRecord::pageSessionOpen('88888888888888888888888888888888', self::ACCEPT_KEY, 'chat', null, $ts), 50,
        ];
        yield 'page update' => [AnalyticsJournalRecord::pageSessionUpdate(self::PAGE_KEY, ['room' => 2], $ts), 50];
        yield 'user action' => [AnalyticsJournalRecord::userAction(self::ACTION_KEY, self::ACCEPT_KEY, self::PAGE_KEY, 'send', null, $ts), 50];
        yield 'page close' => [AnalyticsJournalRecord::pageSessionClose(self::PAGE_KEY, $ts), 1];
        yield 'connection close' => [AnalyticsJournalRecord::wsConnectionClose(self::ACCEPT_KEY, $ts), 1];
        yield 'attachment by a worker' => [AnalyticsJournalRecord::wsConnectionAttach(self::ACCEPT_KEY, self::TOKEN, null, null, $ts), 1];
        yield 'answer of an agent' => [
            AnalyticsJournalRecord::agentUserAction(self::AGENT_KEY, self::ACTION_KEY, 'hil_2742_answer', null, $ts), 1,
        ];
        yield 'end of the launch' => [AnalyticsJournalRecord::wsRunEnd(self::RUN_KEY, $ts), 1];
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testAnotherNodeOrLaunchUnderTheSameAcceptKeyLeavesTheConnectionAsItWas(): void
    {
        $this->load([
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, '192.0.2.1', self::STARTED_TS, self::RUN_KEY),
            AnalyticsJournalRecord::pageSessionOpen(self::PAGE_KEY, self::ACCEPT_KEY, 'chat', null, self::STARTED_TS + 1),
        ]);
        $asItWas = [
            [self::ACCEPT_KEY, '192.0.2.1', (string)self::STARTED_TS, null, self::NODE, self::RUN_KEY, (string)(self::STARTED_TS + 1)],
        ];
        $this->assertSame($asItWas, $this->connections());

        $this->load([
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, '192.0.2.9', self::STARTED_TS + 100, self::RUN_KEY),
            AnalyticsJournalRecord::userAction(self::ACTION_KEY, self::ACCEPT_KEY, null, 'send', null, self::STARTED_TS + 150),
            AnalyticsJournalRecord::pageSessionUpdate(self::PAGE_KEY, null, self::STARTED_TS + 160),
            AnalyticsJournalRecord::wsConnectionClose(self::ACCEPT_KEY, self::STARTED_TS + 200),
        ], node: self::OTHER_NODE);
        $this->assertSame($asItWas, $this->connections());

        $this->load([AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, '192.0.2.9', self::STARTED_TS + 100, self::OTHER_RUN_KEY)]);
        $this->assertSame($asItWas, $this->connections());
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testARepeatedOpeningDoesNotBringBackTheAddressTheConnectionLeft(): void
    {
        $opening = AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, '192.0.2.1', self::STARTED_TS, self::RUN_KEY);
        $this->load([
            $opening,
            AnalyticsJournalRecord::wsConnectionIpChange(self::ACCEPT_KEY, '192.0.2.2', self::STARTED_TS + 1),
            $opening,
            AnalyticsJournalRecord::wsConnectionIpChange(self::ACCEPT_KEY, '192.0.2.3', self::STARTED_TS + 2),
        ]);

        $this->assertSame([['192.0.2.1', '192.0.2.2'], ['192.0.2.2', '192.0.2.3']], $this->rows(
            'SELECT INET_NTOA(`old_ipv4`), INET_NTOA(`new_ipv4`) FROM `hilos_analytics_ws_connection_ipv4_change` ORDER BY `id`',
        ));
    }

    /**
     * @throws HilosException When a load fails
     */
    public function testAnAttachmentFromAnotherNodeProvesNoOpeningAndATokenMergeKeepsTheLaunch(): void
    {
        $this->load([
            AnalyticsJournalRecord::wsConnectionAttach(self::ACCEPT_KEY, self::TOKEN, null, null, self::STARTED_TS + 5),
            AnalyticsJournalRecord::wsConnectionAttach(self::OTHER_ACCEPT_KEY, self::ROTATED_TOKEN, null, null, self::STARTED_TS + 6),
        ], node: self::OTHER_NODE);
        $this->load([AnalyticsJournalRecord::userAction(self::ACTION_KEY, self::ACCEPT_KEY, null, 'send', null, self::STARTED_TS + 7)]);
        $this->assertSame([
            [self::ACCEPT_KEY, null, (string)(self::STARTED_TS + 5), null, null, null, null],
            [self::OTHER_ACCEPT_KEY, null, (string)(self::STARTED_TS + 6), null, null, null, null],
        ], $this->connections());
        $ids = $this->rows('SELECT `id` FROM `hilos_analytics_ws_connection` ORDER BY `id`');

        $this->load([
            AnalyticsJournalRecord::wsConnectionOpen(self::ACCEPT_KEY, '192.0.2.1', self::STARTED_TS, self::RUN_KEY),
            AnalyticsJournalRecord::browserSessionRename(self::TOKEN, self::ROTATED_TOKEN, self::STARTED_TS + 8),
        ]);
        $this->load([
            AnalyticsJournalRecord::wsConnectionOpen(self::OTHER_ACCEPT_KEY, null, self::STARTED_TS + 1, self::OTHER_RUN_KEY),
        ], node: self::OTHER_NODE);

        $this->assertSame([
            [self::ACCEPT_KEY, '192.0.2.1', (string)self::STARTED_TS, null, self::NODE, self::RUN_KEY, (string)self::STARTED_TS],
            [self::OTHER_ACCEPT_KEY, null, (string)(self::STARTED_TS + 1), null,
                self::OTHER_NODE, self::OTHER_RUN_KEY, (string)(self::STARTED_TS + 1)],
        ], $this->connections());
        $this->assertSame($ids, $this->rows('SELECT `id` FROM `hilos_analytics_ws_connection` ORDER BY `id`'));
        $this->assertSame([[self::ROTATED_TOKEN], [self::ROTATED_TOKEN]], $this->rows(
            'SELECT b.`session_token` FROM `hilos_analytics_ws_connection` c
             JOIN `hilos_analytics_browser_session` b ON b.`id` = c.`browser_session_id`',
        ));
    }

    /**
     * @return list<list<?string>> Accept key, address, opening, close, node, launch and last presence of every connection
     * @throws DatabaseException When the query fails
     */
    private function connections(): array
    {
        return $this->rows('SELECT `accept_key`, INET_NTOA(`opened_ipv4`), `opened_ts`, `closed_ts`, `node_id`, LOWER(HEX(`run_key`)),
                `last_present_ts`
            FROM `hilos_analytics_ws_connection` ORDER BY `id`');
    }

    /**
     * @return list<list<?string>> Accept key and last proven presence of every connection
     * @throws DatabaseException When the query fails
     */
    private function presence(): array
    {
        return $this->rows('SELECT `accept_key`, `last_present_ts` FROM `hilos_analytics_ws_connection` ORDER BY `id`');
    }

    /** @return list<list<?string>> Attempts with their source connection, open page and any evidence joined by action key */
    private function actionAttempts(): array
    {
        return $this->rows('SELECT LOWER(HEX(a.`action_key`)), c.`accept_key`, LOWER(HEX(s.`session_key`)), n.`name`,
                a.`created_ts` AS attempt_ts, p.`actor_kind`, p.`user_id`, p.`subject_user_id`, p.`created_ts` AS confirmed_ts
            FROM `hilos_analytics_user_action` a
            JOIN `hilos_analytics_ws_connection` c ON c.`id` = a.`ws_connection_id`
            JOIN `hilos_analytics_action_name` n ON n.`id` = a.`action_name_id`
            LEFT JOIN `hilos_analytics_page_session` s ON s.`id` = a.`page_session_id`
            LEFT JOIN `hilos_analytics_user_action_actor` p ON p.`action_key` = a.`action_key`
            ORDER BY a.`action_key`');
    }

    /** @return list<list<?string>> Attempt key, source connection, captured page key, linked page key and attempt moment */
    private function attemptPages(): array
    {
        return $this->rows('SELECT LOWER(HEX(a.`action_key`)), c.`accept_key`, LOWER(HEX(a.`page_key`)),
                LOWER(HEX(p.`session_key`)), a.`created_ts`
            FROM `hilos_analytics_user_action` a
            JOIN `hilos_analytics_ws_connection` c ON c.`id` = a.`ws_connection_id`
            LEFT JOIN `hilos_analytics_page_session` p ON p.`id` = a.`page_session_id`
            ORDER BY a.`action_key`');
    }

    /**
     * @param string $room Route parameter of the opening
     * @param int $ts Moment of the opening, in milliseconds
     * @param string $pageKey Page session key
     * @return array<string, mixed> Opening of a page on the connection under test, as its view 0
     */
    private function pageOpening(string $room, int $ts, string $pageKey = self::PAGE_KEY): array
    {
        return AnalyticsJournalRecord::pageSessionOpen(
            $pageKey, self::ACCEPT_KEY, 'chat', ['room' => $room], $ts, new AnalyticsPageView(self::PAGE_OPENING_KEY, AnalyticsPageViewKind::Open, 0),
        );
    }

    /**
     * @param int $viewNo Number of the update within its page
     * @param ?string $room New route parameter, or null for a page left without any
     * @param int $ts Moment of the update, in milliseconds
     * @param string $pageKey Page session key
     * @return array<string, mixed> Update of the page to other parameters
     */
    private function pageChange(int $viewNo, ?string $room, int $ts, string $pageKey = self::PAGE_KEY): array
    {
        return AnalyticsJournalRecord::pageSessionUpdate(
            $pageKey, $room === null ? null : ['room' => $room], $ts,
            new AnalyticsPageView(self::PAGE_OPENING_KEY, AnalyticsPageViewKind::Change, $viewNo),
        );
    }

    /**
     * @param callable(AnalyticsCollector): void $frames Feeds the frames to clients under a collector of their own
     * @return list<string> Journal lines the master wrote for them, in order
     */
    private function linesOfFrames(callable $frames): array
    {
        $previousCollector = Hilos::$ac;
        Hilos::$ac = new AnalyticsCollector();
        try {
            $frames(Hilos::$ac);
            Hilos::$ac->flush();

            return $this->queuedJournalLines();
        } finally {
            Hilos::$ac = $previousCollector;
        }
    }

    /**
     * @param string $type Page signal type
     * @param array<string, string> $params Route parameters the frame carries
     * @param ?string $kind What a subscribe did to the page, or null for a frame that names no opening
     * @return string Browser frame about the chat page
     */
    private function pageFrame(string $type, array $params, ?string $kind = null): string
    {
        return WebSocketClientTestProbe::browserTextFrame(json_encode([
            'type' => $type,
            'page' => 'chat',
            'params' => $params,
            ...($kind === null ? [] : ['pageOpeningKey' => self::PAGE_OPENING_KEY, 'pageViewKind' => $kind]),
        ], JSON_THROW_ON_ERROR));
    }

    /** @return list<list<?string>> Page key, number, opening key, kind, room parameter and moment of every stored view */
    private function pageViews(): array
    {
        return $this->rows('SELECT LOWER(HEX(v.`page_key`)), v.`view_no`, LOWER(HEX(v.`page_opening_key`)), v.`page_view_kind`,
                JSON_UNQUOTE(JSON_EXTRACT(d.`params_json`, \'$.room\')), v.`created_ts`
            FROM `hilos_analytics_page_view` v
            LEFT JOIN `hilos_analytics_page_params` d ON d.`id` = v.`page_params_id`
            ORDER BY v.`page_key`, v.`view_no`');
    }

    /** @return list<list<?string>> Page key, connection, current room parameter, opening and close of every page session */
    private function pageSessions(): array
    {
        return $this->rows('SELECT LOWER(HEX(p.`session_key`)), c.`accept_key`, JSON_UNQUOTE(JSON_EXTRACT(d.`params_json`, \'$.room\')),
                p.`opened_ts`, p.`closed_ts`
            FROM `hilos_analytics_page_session` p
            JOIN `hilos_analytics_ws_connection` c ON c.`id` = p.`ws_connection_id`
            LEFT JOIN `hilos_analytics_page_params` d ON d.`id` = p.`page_params_id`
            ORDER BY p.`session_key`');
    }

    /** @return list<list<?string>> Actor evidence including rows with no corresponding attempt */
    private function actionActors(): array
    {
        return $this->rows('SELECT LOWER(HEX(`action_key`)), `actor_kind`, `user_id`, `subject_user_id`, `created_ts`
            FROM `hilos_analytics_user_action_actor` ORDER BY `action_key`');
    }

    /** @return list<list<?string>> Personal action keys, actors, targets, names and source moments */
    private function personalActions(): array
    {
        return $this->rows('SELECT LOWER(HEX(e.`action_key`)), e.`user_id`, e.`subject_user_id`, n.`name`, e.`created_ts`
            FROM `hilos_analytics_person_event` e
            LEFT JOIN `hilos_analytics_action_name` n ON n.`id` = e.`action_name_id` ORDER BY e.`action_key`, e.`id`');
    }

    /**
     * @return list<list<?string>> Node, launch key and moment of every recorded end of a launch
     * @throws DatabaseException When the query fails
     */
    private function runEnds(): array
    {
        return $this->rows('SELECT `node_id`, LOWER(HEX(`run_key`)), `ended_by_ts` FROM `hilos_analytics_ws_run_end` ORDER BY `id`');
    }

    /**
     * @param int $ts Moment of the change
     * @return array<string, int|string> An edit of one setting
     */
    private function settingChange(int $ts): array
    {
        return AnalyticsJournalRecord::settingChange(self::CHANGE_KEY, 'site.title', AnalyticsSettingOperation::Update, $ts);
    }

    /**
     * @return list<list<?string>> Stored keys, settings, operations and moments
     * @throws DatabaseException When the query fails
     */
    private function settingChanges(): array
    {
        return $this->rows('SELECT LOWER(HEX(`change_key`)), `setting_key`, `operation`, `changed_ts`
            FROM `hilos_analytics_setting_change` ORDER BY `id`');
    }

    /**
     * @param string $key Browser arrival key
     * @param string $acceptKey Connection key
     * @param int $ts Receipt moment
     * @return array<string, int|string|null> A browser entry with some known source fields
     */
    private function browserEntry(string $key, string $acceptKey, int $ts): array
    {
        $entry = AnalyticsBrowserEntry::fromBrowser(
            'app.example', $key, 'News.Example.', 'Newsletter', null, 'Spring', null, 'Feature',
        );
        $this->assertNotNull($entry);

        return AnalyticsJournalRecord::browserEntry($entry, $acceptKey, $ts);
    }

    /**
     * @return list<list<?string>> Stored keys, connections, receipt moments and source fields
     * @throws DatabaseException When the query fails
     */
    private function browserEntries(): array
    {
        return $this->rows('SELECT LOWER(HEX(e.`entry_key`)), c.`accept_key`, e.`created_ts`, e.`referrer_domain`, e.`utm_source`,
                e.`utm_medium`, e.`utm_campaign`, e.`utm_term`, e.`utm_content`
            FROM `hilos_analytics_browser_entry` e
            JOIN `hilos_analytics_ws_connection` c ON c.`id` = e.`ws_connection_id`
            ORDER BY e.`entry_key`');
    }

    /**
     * @param ?string $token Session token of the request, or null
     * @param ?string $userAgent User-Agent of the request, or null
     * @param ?string $acceptLanguage Accept-Language of the request, or null
     * @param ?string $ip Client address in the record, or null
     * @param string $key Request key
     * @return array<string, mixed> Record of a request answered with 200
     */
    private function apiRequest(
        ?string $token,
        ?string $userAgent,
        ?string $acceptLanguage,
        ?string $ip,
        string $key = self::REQUEST_KEY,
    ): array {
        return AnalyticsJournalRecord::apiRequest(
            new AnalyticsApiRequest($key, $token, 'GET', '/feed', null, $userAgent, $acceptLanguage, $ip, self::STARTED_TS),
            200,
            1,
            self::STARTED_TS + 1,
        );
    }

    /**
     * @return list<list<?string>> Session token, addresses, browser, languages and status of every request, in load order
     * @throws DatabaseException When the query fails
     */
    private function apiRequests(): array
    {
        return $this->rows('SELECT b.`session_token`, INET_NTOA(r.`ipv4`), INET6_NTOA(r.`ipv6`), u.`value`, l.`value` AS `languages`,
                r.`status_code`
            FROM `hilos_analytics_api_request` r
            LEFT JOIN `hilos_analytics_browser_session` b ON b.`id` = r.`browser_session_id`
            LEFT JOIN `hilos_analytics_user_agent` u ON u.`id` = r.`user_agent_id`
            LEFT JOIN `hilos_analytics_accept_language` l ON l.`id` = r.`accept_language_id`
            ORDER BY r.`id`');
    }

    /**
     * @return list<array<string, mixed>> A worker session description and an agent session under it
     */
    private function sessions(): array
    {
        return [
            AnalyticsJournalRecord::workerSession(self::WORKER_KEY, self::WORKER_INDEX, true, self::STARTED_TS),
            AnalyticsJournalRecord::agentSession(self::AGENT_KEY, self::WORKER_KEY, self::AGENT_TYPE, '7', self::STARTED_TS),
        ];
    }

    /**
     * Loads the records as one file of its own name.
     *
     * @param list<array<string, mixed>> $records Records of the file, in order
     * @param ?AnalyticsJournalLoader $loader Loader to load with; a fresh one when null
     * @param string $node Node the file came from
     * @return AnalyticsJournalLoadOutcome What the load did
     * @throws HilosException When the load fails
     */
    private function load(array $records, ?AnalyticsJournalLoader $loader = null, string $node = self::NODE): AnalyticsJournalLoadOutcome
    {
        $this->fileNumber++;

        return ($loader ?? $this->loader())->load($node, $this->lastFileName(), $this->lines($records));
    }

    /**
     * @return string Name of the file {@see self::load()} loaded last
     */
    private function lastFileName(): string
    {
        return sprintf('%012d-0000000000000000.jsonl', $this->fileNumber);
    }

    /**
     * @return AnalyticsJournalLoader A loader over a store that remembers nothing yet
     */
    private function loader(): AnalyticsJournalLoader
    {
        return new AnalyticsJournalLoader(new AnalyticsStore());
    }

    /**
     * @param list<array<string, mixed>> $records Records
     * @return list<string> Their lines
     */
    private function lines(array $records): array
    {
        $lines = [];
        foreach ($records as $record) {
            $line = AnalyticsJournalRecord::encode($record);
            $this->assertNotNull($line);
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @param string $sql Query
     * @return list<list<?string>> Every row as a list of its values
     * @throws DatabaseException When the query fails
     */
    private function rows(string $sql): array
    {
        Database::sql($sql);

        $rows = [];
        foreach (Database::rows() as $row) {
            $rows[] = array_map(static fn(mixed $value): ?string => $value === null ? null : (string)$value, array_values($row));
        }

        return $rows;
    }
}
