<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsBrowserEntry;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsPageView;
use Hilos\Core\Analytics\AnalyticsPageViewKind;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Database\Database;
use Hilos\Database\Exception\DatabaseException;
use Hilos\HilosException;

/**
 * Integration coverage for the browser session surviving a token rotation (HIL-582).
 *
 * Analytics names a browser session by the session token, so the login rotation that
 * renames the application session's secret would otherwise leave the whole visit before
 * the login - its page views, WebSocket connections and user-agent history - hanging off
 * a token nobody presents again, while the identify that follows opened a second session
 * for the same person. Joining a visitor to the account they just created is the one thing
 * this table exists for, so the rename is played here end to end against the real schema:
 * the master opens the connection, the worker's records go through the journal (HIL-1154).
 */
final class AnalyticsBrowserSessionRotationIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    private const string OLD_TOKEN = '0123456789abcdef0123456789abcdef';

    private const string NEW_TOKEN = 'fedcba9876543210fedcba9876543210';

    private const string EXIT_TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const string BOB_TOKEN = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const string ACCEPT_KEY = 'hil-582-accept-key';

    private const int USER_ID = 7;

    private const int BOB_ID = 8;

    /**
     * @throws HilosException When a journal file cannot be loaded
     */
    public function testTwoPeopleKeepSeparateEventsInsideOneBrowserSession(): void
    {
        $collector = new AnalyticsCollector();
        $collector->attachWsConnectionToBrowserSession(self::ACCEPT_KEY, self::OLD_TOKEN, null, null);
        $this->loadJournal($collector);

        $collector->renameBrowserSession(self::OLD_TOKEN, self::NEW_TOKEN);
        $collector->identifyBrowserSessionUser(self::NEW_TOKEN, self::USER_ID);
        $collector->logPersonEvent(new AnalyticsPersonEvent(
            self::NEW_TOKEN, self::USER_ID, null, 11, AnalyticsPersonEvent::ACTION, 'alice_action',
            null, null, '127.0.0.1', 10,
        ));
        $this->loadJournal($collector);

        $collector->logPersonEvent(new AnalyticsPersonEvent(
            self::NEW_TOKEN, self::USER_ID, null, 11, AnalyticsPersonEvent::SIGN_OUT,
            null, null, null, '127.0.0.1', 20,
        ));
        $collector->renameBrowserSession(self::NEW_TOKEN, self::EXIT_TOKEN);
        $collector->renameBrowserSession(self::EXIT_TOKEN, self::BOB_TOKEN);
        $collector->identifyBrowserSessionUser(self::BOB_TOKEN, self::BOB_ID);
        $collector->logPersonEvent(new AnalyticsPersonEvent(
            self::BOB_TOKEN, self::BOB_ID, null, 11, AnalyticsPersonEvent::ACTION, 'bob_action',
            null, null, '127.0.0.2', 30,
        ));
        $this->loadJournal($collector);

        $browserSessionIds = $this->browserSessionIds();
        $this->assertCount(1, $browserSessionIds);
        $this->assertSame((string)self::BOB_ID, $this->identityValueOf($browserSessionIds[0]));
        Database::sql('SELECT `user_id`, `event_kind`, `browser_session_id`, INET_NTOA(`ipv4`)
            FROM `hilos_analytics_person_event` ORDER BY `created_ts`');
        $this->assertSame([
            [(string)self::USER_ID, 'action', (string)$browserSessionIds[0], '127.0.0.1'],
            [(string)self::USER_ID, 'sign_out', (string)$browserSessionIds[0], '127.0.0.1'],
            [(string)self::BOB_ID, 'action', (string)$browserSessionIds[0], '127.0.0.2'],
        ], array_map('array_values', Database::rows()));
    }

    /**
     * @throws HilosException When the journal cannot be loaded
     */
    public function testTheVisitBeforeTheLoginFollowsTheSessionOntoItsNewToken(): void
    {
        $collector = new AnalyticsCollector();
        $arrival = AnalyticsBrowserEntry::fromBrowser(
            'app.example', '0123456789abcdef0123456789abcdef', 'news.example', utmMedium: 'Email',
        );
        $unknownSource = AnalyticsBrowserEntry::fromBrowser(null, 'fedcba9876543210fedcba9876543210');
        $this->assertNotNull($arrival);
        $this->assertNotNull($unknownSource);
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->logBrowserEntry(self::ACCEPT_KEY, $arrival);
        $collector->attachWsConnectionToBrowserSession(self::ACCEPT_KEY, self::OLD_TOKEN, 'UA/1.0', 'en');
        $this->loadJournal($collector);
        $opened = $this->browserSessionIds();
        $this->assertCount(1, $opened);

        $collector->renameBrowserSession(self::OLD_TOKEN, self::NEW_TOKEN);
        $collector->identifyBrowserSessionUser(self::NEW_TOKEN, self::USER_ID);
        $collector->logBrowserEntry(self::ACCEPT_KEY, $arrival);
        $collector->logBrowserEntry(self::ACCEPT_KEY, $unknownSource);
        $this->loadJournal($collector);

        // One row, still the one the visit accumulated on, now named by the new token and
        // carrying the user it turned out to belong to.
        $this->assertSame($opened, $this->browserSessionIds());
        $this->assertSame(self::NEW_TOKEN, $this->tokenOf($opened[0]));
        $this->assertSame((string)self::USER_ID, $this->identityValueOf($opened[0]));
        $this->assertSame([
            ['accept_key' => self::ACCEPT_KEY, 'referrer_domain' => 'news.example', 'utm_medium' => 'Email'],
            ['accept_key' => self::ACCEPT_KEY, 'referrer_domain' => null, 'utm_medium' => null],
        ], $this->browserEntries(self::NEW_TOKEN));
    }

    /**
     * Two files, two writers: the second knows nothing in memory, so the rename has only the
     * table to go on - as a writer that moved, or the login served long after the handshake.
     *
     * @throws HilosException When the journal cannot be loaded
     */
    public function testTheRenameFindsTheSessionAgainAfterTheCacheIsGone(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->attachWsConnectionToBrowserSession(self::ACCEPT_KEY, self::OLD_TOKEN, null, null);
        $this->loadJournal($collector);
        $opened = $this->browserSessionIds();
        $this->assertCount(1, $opened);

        $collector->renameBrowserSession(self::OLD_TOKEN, self::NEW_TOKEN);
        $this->loadJournal($collector);

        $this->assertSame(self::NEW_TOKEN, $this->tokenOf($opened[0]));
    }

    /**
     * @throws HilosException When the journal cannot be loaded
     */
    public function testRenamingATokenThatCollectedNothingOpensNoSession(): void
    {
        $collector = new AnalyticsCollector();
        $collector->renameBrowserSession(self::OLD_TOKEN, self::NEW_TOKEN);
        $this->loadJournal($collector);

        $this->assertSame([], $this->browserSessionIds());
    }

    /**
     * @throws HilosException When a journal file cannot be loaded
     */
    public function testAnOldTokenEventLoadedAfterTheRenameJoinsTheNewSession(): void
    {
        $collector = new AnalyticsCollector();
        $loader = new AnalyticsJournalLoader(new AnalyticsStore());
        $collector->attachWsConnectionToBrowserSession(self::ACCEPT_KEY, self::OLD_TOKEN, 'old UA', null);
        $this->loadJournal($collector, $loader);
        $collector->renameBrowserSession(self::OLD_TOKEN, self::NEW_TOKEN);
        $this->loadJournal($collector, $loader);
        $collector->attachWsConnectionToBrowserSession('late-connection', self::OLD_TOKEN, 'late UA', null);
        $this->loadJournal($collector, $loader);
        $collector->attachWsConnectionToBrowserSession('new-connection', self::NEW_TOKEN, 'new UA', null);
        $this->loadJournal($collector, $loader);

        $this->assertCount(1, $this->browserSessionIds());
        $this->assertSame(self::NEW_TOKEN, $this->tokenOf($this->browserSessionIds()[0]));
        Database::sql('SELECT u.`value` FROM `hilos_analytics_browser_session_user_agent_change` c
            JOIN `hilos_analytics_user_agent` u ON u.`id` = c.`old_user_agent_id`
            ORDER BY c.`id` DESC LIMIT 1');
        $this->assertSame('late UA', Database::field('value'));
    }

    /**
     * @throws HilosException When a journal file cannot be loaded
     */
    public function testAVisitUnderBothTokensMergesWhenTheRenameArrivesLast(): void
    {
        $collector = new AnalyticsCollector();
        $loader = new AnalyticsJournalLoader(new AnalyticsStore());
        $pageKey = 'dddddddddddddddddddddddddddddddd';
        $actionKey = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
        $oldEntry = AnalyticsBrowserEntry::fromBrowser(
            'app.example', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'old.example', utmMedium: 'Email',
        );
        $newEntry = AnalyticsBrowserEntry::fromBrowser(
            'app.example', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 'new.example', utmMedium: 'Social',
        );
        $lateEntry = AnalyticsBrowserEntry::fromBrowser(
            'app.example', 'cccccccccccccccccccccccccccccccc', 'late.example', utmMedium: 'Referral',
        );
        $this->assertNotNull($oldEntry);
        $this->assertNotNull($newEntry);
        $this->assertNotNull($lateEntry);
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->logBrowserEntry(self::ACCEPT_KEY, $oldEntry);
        $collector->attachWsConnectionToBrowserSession(self::ACCEPT_KEY, self::OLD_TOKEN, 'old UA', null);
        $oldAction = new AnalyticsPersonEvent(
            self::OLD_TOKEN, self::BOB_ID, self::USER_ID, 11, AnalyticsPersonEvent::ACTION, 'old_action',
            null, null, null, 10, $actionKey,
        );
        $collector->logPersonEvent($oldAction);
        $request = $collector->startApiRequest(self::OLD_TOKEN, 'GET', '/before-login', null, null, null, null);
        $collector->finishApiRequest($request, 200, 1);
        $this->loadJournal($collector, $loader);

        $opening = AnalyticsJournalRecord::encode(AnalyticsJournalRecord::pageSessionOpen($pageKey, self::ACCEPT_KEY, 'chat', null, 8));
        $attempt = AnalyticsJournalRecord::encode(AnalyticsJournalRecord::userAction($actionKey, self::ACCEPT_KEY, $pageKey, 'old_action', null, 9));
        $this->assertNotNull($opening);
        $this->assertNotNull($attempt);
        $this->assertSame([], $loader->load('', 'before-rotation.jsonl', [$opening, $attempt])->skipped);
        Database::sql('SELECT a.`ws_connection_id`, a.`page_session_id`
            FROM `hilos_analytics_user_action` a WHERE a.`action_key` = UNHEX(?)', [$actionKey]);
        $source = Database::row();
        $this->assertNotNull($source);
        $this->assertNotNull($source['page_session_id']);

        $collector->openWsConnection('new-connection', null);
        $collector->logBrowserEntry('new-connection', $newEntry);
        $collector->attachWsConnectionToBrowserSession('new-connection', self::NEW_TOKEN, 'new UA', null);
        $collector->identifyBrowserSessionUser(self::NEW_TOKEN, self::USER_ID);
        $collector->logPersonEvent(new AnalyticsPersonEvent(
            self::NEW_TOKEN, self::USER_ID, null, 11, AnalyticsPersonEvent::ACTION, 'new_action',
            null, null, null, 20,
        ));
        $this->loadJournal($collector, $loader);
        $collector->renameBrowserSession(self::OLD_TOKEN, self::NEW_TOKEN);
        $collector->openWsConnection('late-old-connection', null);
        $collector->logBrowserEntry('late-old-connection', $lateEntry);
        $this->loadJournal($collector, $loader);
        $collector->attachWsConnectionToBrowserSession('late-old-connection', self::OLD_TOKEN, null, null);
        $this->loadJournal($collector, $loader);

        $evidence = AnalyticsJournalRecord::encode(AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
            $actionKey, AnalyticsActionActorKind::Takeover, self::BOB_ID, self::USER_ID, 11,
        )));
        $this->assertNotNull($evidence);
        $this->assertSame([], $loader->load('', 'after-rotation.jsonl', [$evidence])->skipped);
        $collector->logPersonEvent($oldAction);
        $this->assertSame([], $this->loadJournal($collector, $loader)->skipped);

        $this->assertCount(1, $this->browserSessionIds());
        $this->assertSame(self::NEW_TOKEN, $this->tokenOf($this->browserSessionIds()[0]));
        $this->assertSame((string)self::USER_ID, $this->identityValueOf($this->browserSessionIds()[0]));
        Database::sql('SELECT COUNT(*) AS `total` FROM `hilos_analytics_ws_connection` WHERE `browser_session_id` = ?',
            [$this->browserSessionIds()[0]]);
        $this->assertSame(3, (int)Database::field('total'));
        Database::sql('SELECT COUNT(*) AS `total` FROM `hilos_analytics_api_request` WHERE `browser_session_id` = ?',
            [$this->browserSessionIds()[0]]);
        $this->assertSame(1, (int)Database::field('total'));
        $browserSessionId = $this->browserSessionIds()[0];
        Database::sql('SELECT DISTINCT `browser_session_id` FROM `hilos_analytics_person_event`');
        $this->assertSame((string)$browserSessionId, (string)Database::field('browser_session_id'));
        Database::sql('SELECT a.`ws_connection_id`, a.`page_session_id`, LOWER(HEX(a.`page_key`)) AS `page_key`,
                LOWER(HEX(p.`session_key`)) AS `session_key`, c.`accept_key`, b.`session_token`, a.`created_ts` AS `attempt_ts`,
                e.`actor_kind`, e.`user_id`, e.`subject_user_id`, e.`created_ts` AS `confirmed_ts`
            FROM `hilos_analytics_user_action` a
            JOIN `hilos_analytics_page_session` p ON p.`id` = a.`page_session_id` AND p.`ws_connection_id` = a.`ws_connection_id`
            JOIN `hilos_analytics_ws_connection` c ON c.`id` = a.`ws_connection_id`
            JOIN `hilos_analytics_browser_session` b ON b.`id` = c.`browser_session_id`
            JOIN `hilos_analytics_user_action_actor` e ON e.`action_key` = a.`action_key`
            WHERE a.`action_key` = UNHEX(?)', [$actionKey]);
        $this->assertSame([[...$source, 'page_key' => $pageKey, 'session_key' => $pageKey, 'accept_key' => self::ACCEPT_KEY,
            'session_token' => self::NEW_TOKEN, 'attempt_ts' => '9', 'actor_kind' => 'takeover',
            'user_id' => (string)self::BOB_ID, 'subject_user_id' => (string)self::USER_ID, 'confirmed_ts' => '11']], Database::rows());
        Database::sql('SELECT e.`user_id`, e.`subject_user_id`, e.`created_ts`, b.`session_token`
            FROM `hilos_analytics_person_event` e
            JOIN `hilos_analytics_browser_session` b ON b.`id` = e.`browser_session_id`
            WHERE e.`action_key` = UNHEX(?)', [$actionKey]);
        $this->assertSame([['user_id' => (string)self::BOB_ID, 'subject_user_id' => (string)self::USER_ID,
            'created_ts' => '10', 'session_token' => self::NEW_TOKEN]], Database::rows());
        $this->assertSame([
            ['accept_key' => self::ACCEPT_KEY, 'referrer_domain' => 'old.example', 'utm_medium' => 'Email'],
            ['accept_key' => 'new-connection', 'referrer_domain' => 'new.example', 'utm_medium' => 'Social'],
            ['accept_key' => 'late-old-connection', 'referrer_domain' => 'late.example', 'utm_medium' => 'Referral'],
        ], $this->browserEntries(self::NEW_TOKEN));
        Database::sql('SELECT u.`value` FROM `hilos_analytics_browser_session` b
            JOIN `hilos_analytics_user_agent` u ON u.`id` = b.`current_user_agent_id`
            WHERE b.`id` = ?', [$this->browserSessionIds()[0]]);
        $this->assertSame('new UA', Database::field('value'));
    }

    /**
     * A guest's tab and the same tab signed in are two connections of two sessions until the rename arrives.
     * The merge moves the connections alone: each view stays with its page, and the page with its connection.
     *
     * @throws HilosException When a journal file cannot be loaded
     */
    public function testViewsUnderBothTokensStayWithTheirConnectionsWhenTheRenameArrivesLast(): void
    {
        $guestPage = '11111111111111111111111111111111';
        $memberPage = '22222222222222222222222222222222';
        $opening = '33333333333333333333333333333333';
        $collector = new AnalyticsCollector();
        $loader = new AnalyticsJournalLoader(new AnalyticsStore());
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->attachWsConnectionToBrowserSession(self::ACCEPT_KEY, self::OLD_TOKEN, null, null);
        $collector->openWsConnection('new-connection', null);
        $collector->attachWsConnectionToBrowserSession('new-connection', self::NEW_TOKEN, null, null);
        $this->loadJournal($collector, $loader);
        $change = static fn(string $pageKey, string $room, int $ts, int $viewNo): array => AnalyticsJournalRecord::pageSessionUpdate(
            $pageKey, ['room' => $room], $ts, new AnalyticsPageView($opening, AnalyticsPageViewKind::Change, $viewNo),
        );
        $this->loadRecords($loader, 'both-tokens.jsonl', [
            AnalyticsJournalRecord::pageSessionOpen(
                $guestPage, self::ACCEPT_KEY, 'chat', ['room' => 'a'], 10, new AnalyticsPageView($opening, AnalyticsPageViewKind::Open, 0),
            ),
            $change($guestPage, 'b', 20, 1),
            AnalyticsJournalRecord::pageSessionOpen(
                $memberPage, 'new-connection', 'chat', ['room' => 'b'], 30, new AnalyticsPageView($opening, AnalyticsPageViewKind::Repeat, 0),
            ),
            $change($memberPage, 'c', 40, 1),
        ]);

        $views = static fn(string $guestToken): array => [
            [$guestPage, '0', $opening, 'open', 'a', '10', self::ACCEPT_KEY, $guestToken],
            [$guestPage, '1', $opening, 'change', 'b', '20', self::ACCEPT_KEY, $guestToken],
            [$memberPage, '1', $opening, 'change', 'c', '40', 'new-connection', self::NEW_TOKEN],
        ];
        $this->assertCount(2, $this->browserSessionIds());
        $this->assertSame($views(self::OLD_TOKEN), $this->pageViews());

        $collector->renameBrowserSession(self::OLD_TOKEN, self::NEW_TOKEN);
        $this->loadJournal($collector, $loader);
        $this->assertCount(1, $this->browserSessionIds());
        $this->assertSame($views(self::NEW_TOKEN), $this->pageViews());

        // A writer that remembers neither session loads one more change of the guest's page, and the first one again.
        $this->loadRecords(new AnalyticsJournalLoader(new AnalyticsStore()), 'after-merge.jsonl', [
            $change($guestPage, 'd', 25, 2),
            $change($guestPage, 'e', 50, 1),
        ]);
        $this->assertCount(1, $this->browserSessionIds());
        [$opened, $changed, $returned] = $views(self::NEW_TOKEN);
        $late = [$guestPage, '2', $opening, 'change', 'd', '25', self::ACCEPT_KEY, self::NEW_TOKEN];
        $this->assertSame([$opened, $changed, $late, $returned], $this->pageViews());
    }

    /**
     * @throws HilosException When a journal file cannot be loaded
     */
    public function testARenameLoadedBeforeEitherTokenDoesNotCreateAnEmptySession(): void
    {
        $collector = new AnalyticsCollector();
        $collector->renameBrowserSession(self::OLD_TOKEN, self::NEW_TOKEN);
        $this->loadJournal($collector);
        $this->assertSame([], $this->browserSessionIds());

        $collector->attachWsConnectionToBrowserSession(self::ACCEPT_KEY, self::OLD_TOKEN, null, null);
        $this->loadJournal($collector);
        $this->assertCount(1, $this->browserSessionIds());
        $this->assertSame(self::NEW_TOKEN, $this->tokenOf($this->browserSessionIds()[0]));
    }

    /**
     * Loads records of the master as one journal file, every one of which must apply.
     *
     * @param AnalyticsJournalLoader $loader Writer's loader
     * @param string $fileName Name of the ready file
     * @param list<array<string, mixed>> $records Records in the order of the file
     * @throws HilosException When the load fails
     */
    private function loadRecords(AnalyticsJournalLoader $loader, string $fileName, array $records): void
    {
        $lines = [];
        foreach ($records as $record) {
            $line = AnalyticsJournalRecord::encode($record);
            $this->assertNotNull($line);
            $lines[] = $line;
        }

        $this->assertSame([], $loader->load('', $fileName, $lines)->skipped);
    }

    /**
     * @return list<list<?string>> Page key, number, opening key, kind, room parameter and moment of every view,
     *     with the connection its page was opened on and the token of that connection's session
     * @throws DatabaseException When the query fails
     */
    private function pageViews(): array
    {
        return array_map(array_values(...), Database::sql(
            'SELECT LOWER(HEX(v.`page_key`)), v.`view_no`, LOWER(HEX(v.`page_opening_key`)), v.`page_view_kind`,
                JSON_UNQUOTE(JSON_EXTRACT(d.`params_json`, \'$.room\')), v.`created_ts`, c.`accept_key`, b.`session_token`
             FROM `hilos_analytics_page_view` v
             LEFT JOIN `hilos_analytics_page_params` d ON d.`id` = v.`page_params_id`
             LEFT JOIN `hilos_analytics_page_session` p ON p.`session_key` = v.`page_key`
             LEFT JOIN `hilos_analytics_ws_connection` c ON c.`id` = p.`ws_connection_id`
             LEFT JOIN `hilos_analytics_browser_session` b ON b.`id` = c.`browser_session_id`
             ORDER BY v.`page_key`, v.`view_no`',
        )->rows());
    }

    /**
     * @return list<int> Ids of the recorded browser sessions, ordered by id
     * @throws DatabaseException When the query fails
     */
    private function browserSessionIds(): array
    {
        Database::sql('SELECT `id` FROM `hilos_analytics_browser_session` ORDER BY `id`');

        $ids = [];
        while (($row = Database::row()) !== null) {
            $ids[] = (int)$row['id'];
        }

        return $ids;
    }

    /**
     * @param string $token Expected owner of the connections
     * @return list<array<string, ?string>> Sources that follow those connections
     * @throws DatabaseException When the query fails
     */
    private function browserEntries(string $token): array
    {
        return Database::sql(
            'SELECT c.`accept_key`, e.`referrer_domain`, e.`utm_medium`
             FROM `hilos_analytics_browser_entry` e
             JOIN `hilos_analytics_ws_connection` c ON c.`id` = e.`ws_connection_id`
             JOIN `hilos_analytics_browser_session` b ON b.`id` = c.`browser_session_id`
             WHERE b.`session_token` = ? ORDER BY e.`id`',
            [$token],
        )->rows();
    }

    /**
     * @param int $id Browser session id
     * @return string Token the session answers to
     * @throws DatabaseException When the query fails
     */
    private function tokenOf(int $id): string
    {
        Database::sql('SELECT `session_token` FROM `hilos_analytics_browser_session` WHERE `id` = ?', [$id]);
        $row = Database::row();
        $this->assertNotNull($row);

        return (string)$row['session_token'];
    }

    /**
     * @param int $id Browser session id
     * @return string Identity value recorded for the session
     * @throws DatabaseException When the query fails
     */
    private function identityValueOf(int $id): string
    {
        Database::sql('SELECT `user_identity_value` FROM `hilos_analytics_browser_session` WHERE `id` = ?', [$id]);
        $row = Database::row();
        $this->assertNotNull($row);

        return (string)$row['user_identity_value'];
    }
}
