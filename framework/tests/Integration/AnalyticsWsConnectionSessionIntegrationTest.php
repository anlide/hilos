<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\Session\SessionCookieName;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Database\Exception\DatabaseException;
use Hilos\Database\Exception\SqlConnection\CantConnectToMysqlServerException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use Hilos\Utils\Helpers\HttpHeaderHelper;

/**
 * Integration coverage for a WebSocket connection finding its browser session (HIL-580).
 *
 * The two halves of a handshake come from different processes: the master records the
 * connection opening without reading a browser session on its accept loop, and the worker
 * records the attachment from the handshake signal. Both go through the node journal;
 * the writer joins them by accept key in either arrival order. Separate collectors stand
 * in for the processes, so neither can answer from the other's memory.
 *
 * What used to happen instead is worth naming: the master fed analytics a header no browser
 * can send, so every connection row was written ownerless and stayed that way.
 */
final class AnalyticsWsConnectionSessionIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    private const string ACCEPT_KEY = 'accept-key-hil-580';

    private const string SESSION_TOKEN = '0123456789abcdef0123456789abcdef';

    private const string OTHER_TOKEN = 'fedcba9876543210fedcba9876543210';

    private const string USER_AGENT = 'Mozilla/5.0 (HIL-580)';

    private const string ACCEPT_LANGUAGE = 'en-GB,en;q=0.9';

    /** Connection index for the worker that wins the race; the test itself holds the primary one. */
    private const int RIVAL_INDEX = 1;

    private const int RIVAL_SEEN_TS = 1_760_000_000_000;

    private const string IPV4_PEER = '192.0.2.1';

    private const string IPV6_PEER = '2001:db8::1';

    private const string PROBE_ACTION = 'probe_action';

    private const string BINARY_PAYLOAD = 'hil-2665';

    private const string IPV4_HANDSHAKE_KEY = 'MDEyMzQ1Njc4OWFiY2RlZg==';

    private const string IPV6_HANDSHAKE_KEY = 'ZmVkY2JhOTg3NjU0MzIxMA==';

    private const int OPEN_A_TS = 1_760_000_001_000;

    private const int ATTACH_A_TS = 1_760_000_001_001;

    private const int ACTION_A_TS = 1_760_000_001_002;

    private const int CLOSE_A_TS = 1_760_000_001_003;

    private const int OPEN_B_TS = 1_760_000_001_004;

    private const int ATTACH_B_TS = 1_760_000_001_005;

    private const int ACTION_B_TS = 1_760_000_001_006;

    private const int CLOSE_B_TS = 1_760_000_001_007;

    /**
     * @throws HilosException When reading back the recorded rows or loading the journal fails
     */
    public function testTheWorkerGivesTheConnectionTheSessionTheMasterCouldNotResolve(): void
    {
        $master = new AnalyticsCollector();
        $master->openWsConnection(self::ACCEPT_KEY, '203.0.113.7');
        $this->loadJournal($master);

        // The master's opening record has no browser-session identity yet.
        $this->assertNull($this->browserSessionIdOf(self::ACCEPT_KEY));

        $worker = new AnalyticsCollector();
        $worker->attachWsConnectionToBrowserSession(
            self::ACCEPT_KEY,
            self::SESSION_TOKEN,
            self::USER_AGENT,
            self::ACCEPT_LANGUAGE,
        );
        $this->loadJournal($worker);

        $attached = $this->browserSessionIdOf(self::ACCEPT_KEY);
        $this->assertNotNull($attached);
        $this->assertSame(self::SESSION_TOKEN, $this->tokenOf($attached));
        $this->assertSame(self::USER_AGENT, $this->userAgentOf($attached));
    }

    /**
     * @throws HilosException When reading back the recorded rows or loading the journal fails
     */
    public function testTheAttachTouchesOnlyTheConnectionItWasHandshakenFor(): void
    {
        $master = new AnalyticsCollector();
        $master->openWsConnection(self::ACCEPT_KEY, null);
        $master->openWsConnection('accept-key-of-a-stranger', null);
        $this->loadJournal($master);

        $worker = new AnalyticsCollector();
        $worker->attachWsConnectionToBrowserSession(
            self::ACCEPT_KEY,
            self::SESSION_TOKEN,
            null,
            null,
        );
        $this->loadJournal($worker);

        $this->assertNotNull($this->browserSessionIdOf(self::ACCEPT_KEY));
        $this->assertNull($this->browserSessionIdOf('accept-key-of-a-stranger'));
    }

    /**
     * @throws HilosException When reading back the recorded rows or loading the journal fails
     */
    public function testAHandshakeWithoutATokenLeavesTheConnectionUnowned(): void
    {
        $master = new AnalyticsCollector();
        $master->openWsConnection(self::ACCEPT_KEY, null);
        $this->loadJournal($master);

        $worker = new AnalyticsCollector();
        $worker->attachWsConnectionToBrowserSession(self::ACCEPT_KEY, '', null, null);
        $this->loadJournal($worker);

        $this->assertNull($this->browserSessionIdOf(self::ACCEPT_KEY));
        $this->assertSame([], $this->browserSessionIds());
    }

    /**
     * A second tab is served by a second worker, and both now open a browser session for the
     * same token - a visitor whose tabs each got their own session would be counted twice and
     * joined to their account only once.
     *
     * The two collectors stand in for two worker processes; both batches land in one file, and
     * what keeps them on one row is the unique token the writer upserts by.
     *
     * @throws HilosException When reading back the recorded rows or loading the journal fails
     */
    public function testTwoWorkersSeeingTheSameVisitorEndUpOnOneSession(): void
    {
        $firstTab = new AnalyticsCollector();
        $secondTab = new AnalyticsCollector();

        $firstTab->openWsConnection(self::ACCEPT_KEY, null);
        $secondTab->openWsConnection('accept-key-second-tab', null);

        $firstTab->attachWsConnectionToBrowserSession(self::ACCEPT_KEY, self::SESSION_TOKEN, self::USER_AGENT, null);
        $secondTab->attachWsConnectionToBrowserSession(
            'accept-key-second-tab',
            self::SESSION_TOKEN,
            self::USER_AGENT,
            null,
        );
        $firstTab->flush();
        $this->loadJournal($secondTab);

        $sessions = $this->browserSessionIds();
        $this->assertCount(1, $sessions);
        $this->assertSame($sessions[0], $this->browserSessionIdOf(self::ACCEPT_KEY));
        $this->assertSame($sessions[0], $this->browserSessionIdOf('accept-key-second-tab'));
    }

    /**
     * One visitor reconnects from a second network: two handshake addresses, one browser session.
     *
     * The master records each opening from the live handshake, the attach collector records the
     * worker half from the queued handshake payload, and the writer joins them. The second file
     * is loaded first and attach-before-open, so a later opening must still replace the temporary
     * attach moment and keep the handshake address.
     */
    public function testOneSessionKeepsTheHandshakeAddressOfEachNetwork(): void
    {
        $previousCollector = Hilos::$ac;
        $master = new AnalyticsCollector();
        $attach = new AnalyticsCollector();
        Hilos::$ac = $master;

        try {
            $ipv4 = $this->collectHandshakePass($master, $attach, self::IPV4_PEER, self::IPV4_HANDSHAKE_KEY);
            $ipv6 = $this->collectHandshakePass($master, $attach, self::IPV6_PEER, self::IPV6_HANDSHAKE_KEY);
        } finally {
            Hilos::$ac = $previousCollector;
        }

        $this->assertNotSame($ipv4['acceptKey'], $ipv6['acceptKey']);
        $this->assertOriginalPass($ipv4, self::IPV4_PEER);
        $this->assertOriginalPass($ipv6, self::IPV6_PEER);

        $ipv4Lines = $this->fixedMomentLines(
            $ipv4,
            self::OPEN_A_TS,
            self::ATTACH_A_TS,
            self::ACTION_A_TS,
            self::CLOSE_A_TS,
        );
        $ipv6Lines = $this->fixedMomentLines(
            $ipv6,
            self::OPEN_B_TS,
            self::ATTACH_B_TS,
            self::ACTION_B_TS,
            self::CLOSE_B_TS,
        );

        $loader = new AnalyticsJournalLoader(new AnalyticsStore());
        $loadedIpv6 = $loader->load('', '000000000002-0000000000000000.jsonl', [
            $ipv6Lines['attach'],
            $ipv6Lines['open'],
            $ipv6Lines['action'],
            $ipv6Lines['close'],
        ]);
        $loadedIpv4 = $loader->load('', '000000000001-0000000000000000.jsonl', [
            $ipv4Lines['open'],
            $ipv4Lines['attach'],
            $ipv4Lines['action'],
            $ipv4Lines['close'],
        ]);

        $this->assertFalse($loadedIpv6->alreadyLoaded);
        $this->assertSame(4, $loadedIpv6->recordCount);
        $this->assertSame([], $loadedIpv6->skipped);
        $this->assertFalse($loadedIpv4->alreadyLoaded);
        $this->assertSame(4, $loadedIpv4->recordCount);
        $this->assertSame([], $loadedIpv4->skipped);

        $sessions = $this->browserSessionIds();
        $this->assertCount(1, $sessions);
        $this->assertSame(self::SESSION_TOKEN, $this->tokenOf($sessions[0]));
        $this->assertSame(
            [
                [$sessions[0], $ipv4['acceptKey'], self::IPV4_PEER, null, self::OPEN_A_TS, self::CLOSE_A_TS],
                [$sessions[0], $ipv6['acceptKey'], null, self::IPV6_PEER, self::OPEN_B_TS, self::CLOSE_B_TS],
            ],
            $this->wsConnectionRows(),
        );
        $this->assertSame(0, $this->ipv4ChangeCount());
        $this->assertSame(0, $this->ipv6ChangeCount());
    }

    /**
     * The same two tabs again, but this time genuinely at once.
     *
     * The worker that reads the table a moment before the other writes it finds nothing, and
     * then inserts into a unique key that is no longer free. Losing that race must cost the
     * loser nothing: an unhandled duplicate would refuse the whole journal file the writer is
     * loading, over and over. The loser is expected to come out holding the winner's session.
     *
     * The interleaving is real rather than simulated: the reading worker takes its snapshot
     * before the writing one commits, so its own read genuinely cannot see the row its insert
     * then collides with.
     *
     * @throws DatabaseException When reading back the recorded rows fails
     * @throws DatabaseConnectionException When the second connection cannot be opened
     * @throws CantConnectToMysqlServerException When connect retries are exhausted
     * @throws EnvException When env variables are missing or invalid
     */
    public function testTheLoserOfTheRaceIsHandedTheWinnersSession(): void
    {
        $loser = new AnalyticsStore();

        Database::transactionStart();
        // Pins this connection's snapshot to a moment when the session does not exist yet.
        $this->assertSame([], $this->browserSessionIds());

        $winner = $this->insertRivalBrowserSession();

        $joined = $loser->ensureBrowserSession(self::SESSION_TOKEN, self::USER_AGENT, null, self::RIVAL_SEEN_TS + 1);
        Database::transactionCommit();

        $this->assertSame($winner, $joined);
        $this->assertSame([$winner], $this->browserSessionIds());
    }

    /**
     * @throws HilosException When reading back the recorded rows or loading the journal fails
     */
    public function testTwoVisitorsKeepTheirOwnSessions(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->openWsConnection('accept-key-of-a-stranger', null);

        $collector->attachWsConnectionToBrowserSession(self::ACCEPT_KEY, self::SESSION_TOKEN, null, null);
        $collector->attachWsConnectionToBrowserSession('accept-key-of-a-stranger', self::OTHER_TOKEN, null, null);
        $this->loadJournal($collector);

        $this->assertCount(2, $this->browserSessionIds());
        $this->assertNotSame($this->browserSessionIdOf(self::ACCEPT_KEY), $this->browserSessionIdOf('accept-key-of-a-stranger'));
    }

    /**
     * Writes the competing browser session over a connection of its own, and commits it.
     *
     * A second connection is what makes the race real: the row has to become visible to the
     * unique index while staying invisible to the reader that is already mid-transaction.
     *
     * @return int Id of the session the rival worker created
     * @throws DatabaseException When the insert fails
     * @throws DatabaseConnectionException When the second connection cannot be opened
     * @throws CantConnectToMysqlServerException When connect retries are exhausted
     * @throws EnvException When env variables are missing or invalid
     */
    private function insertRivalBrowserSession(): int
    {
        Database::configure(
            index: self::RIVAL_INDEX,
            host: Hilos::$env[EnvConstants::DB_HOST]->string(),
            user: Hilos::$env[EnvConstants::DB_USERNAME]->string(),
            password: Hilos::$env[EnvConstants::DB_PASSWORD]->string(),
            database: Hilos::$env[EnvConstants::DB_DATABASE]->string(),
            port: Hilos::$env[EnvConstants::DB_PORT]->int(),
            charset: DatabaseConnectionDefaults::CHARSET,
        );
        Database::connect(self::RIVAL_INDEX);
        Database::useConnection(self::RIVAL_INDEX);

        try {
            Database::sql(
                'INSERT INTO `hilos_analytics_browser_session`
                    (`session_token`, `first_seen_ts`, `last_seen_ts`)
                 VALUES (?, ?, ?)',
                [self::SESSION_TOKEN, self::RIVAL_SEEN_TS, self::RIVAL_SEEN_TS],
            );

            return Database::lastInsertId();
        } finally {
            Database::close(self::RIVAL_INDEX);
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        }
    }

    /**
     * @param string $acceptKey WebSocket accept key
     * @return ?int Browser session the connection belongs to, or null when it has none
     * @throws DatabaseException When the query fails
     */
    private function browserSessionIdOf(string $acceptKey): ?int
    {
        Database::sql(
            'SELECT `browser_session_id` FROM `hilos_analytics_ws_connection` WHERE `accept_key` = ?',
            [$acceptKey],
        );
        $row = Database::row();
        $this->assertNotNull($row);

        return isset($row['browser_session_id']) ? (int)$row['browser_session_id'] : null;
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
     * @return ?string User agent recorded as the session's current one, or null when none was seen
     * @throws DatabaseException When the query fails
     */
    private function userAgentOf(int $id): ?string
    {
        Database::sql(
            'SELECT `ua`.`value` AS `user_agent`
             FROM `hilos_analytics_browser_session` AS `bs`
             JOIN `hilos_analytics_user_agent` AS `ua` ON `ua`.`id` = `bs`.`current_user_agent_id`
             WHERE `bs`.`id` = ?',
            [$id],
        );
        $row = Database::row();

        return $row === null ? null : (string)$row['user_agent'];
    }

    /**
     * Drive one handshake through the live client, attach from the queued payload, then close.
     *
     * @param AnalyticsCollector $master Collector standing in for the master
     * @param AnalyticsCollector $attach Collector standing in for the worker attach
     * @param string $peerIp Address the probe reports at handshake
     * @param string $handshakeKey Sec-WebSocket-Key of this pass
     * @return array{
     *     acceptKey: string,
     *     before: int,
     *     after: int,
     *     master: list<array<string, mixed>>,
     *     attach: list<array<string, mixed>>
     * } Handshake key, collection bounds and the two journal halves
     */
    private function collectHandshakePass(
        AnalyticsCollector $master,
        AnalyticsCollector $attach,
        string $peerIp,
        string $handshakeKey,
    ): array {
        $probe = WebSocketClientTestProbe::createSocketless();
        $probe->peerIp = $peerIp;
        $probe->acceptedActions = [self::PROBE_ACTION];

        $before = (int)floor(microtime(true) * TimeConstants::MS_PER_SECOND);
        $probe->feed(
            "GET /ws HTTP/1.1\r\n"
            . "Host: localhost:8092\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . 'Cookie: ' . SessionCookieName::resolve() . '=' . self::SESSION_TOKEN . "\r\n"
            . "Sec-WebSocket-Key: {$handshakeKey}\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "\r\n",
        );
        $this->assertTrue($probe->handshakeDone());

        $handshake = $this->queuedHandshake();
        $this->assertNotSame('', $handshake->acceptKey);
        $this->assertSame($probe->acceptKey, $handshake->acceptKey);
        $this->assertSame($peerIp, $handshake->clientIp);
        $this->assertSame(self::SESSION_TOKEN, $handshake->sessionToken);

        $attach->attachWsConnectionToBrowserSession(
            $handshake->acceptKey,
            $handshake->sessionToken,
            HttpHeaderHelper::get($handshake->headers, HttpConstants::HEADER_USER_AGENT),
            HttpHeaderHelper::get($handshake->headers, HttpConstants::HEADER_ACCEPT_LANGUAGE),
        );

        $probe->feed(
            WebSocketClientTestProbe::browserTextFrame(
                '{"type":"action","action":"' . self::PROBE_ACTION . '","data":{}}',
            ) . $this->browserBinaryFrame(self::BINARY_PAYLOAD),
        );
        $this->assertQueuedActionAndBinary($handshake->acceptKey, self::BINARY_PAYLOAD);
        $probe->announceClose();
        $after = (int)floor(microtime(true) * TimeConstants::MS_PER_SECOND);

        $master->flush();
        $masterRecords = $this->decodeJournalLines($this->queuedJournalLines());
        $attach->flush();
        $attachRecords = $this->decodeJournalLines($this->queuedJournalLines());

        return [
            'acceptKey' => $handshake->acceptKey,
            'before' => $before,
            'after' => $after,
            'master' => $masterRecords,
            'attach' => $attachRecords,
        ];
    }

    /**
     * Finds the handshake payload among everything the queue holds.
     *
     * @return WebSocketHandshakeSignalDTO Handshake payload the master queued for the worker
     */
    private function queuedHandshake(): WebSocketHandshakeSignalDTO
    {
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof WebSocketHandshakeSignalDTO) {
                return $signal->data;
            }
        }

        $this->fail('The handshake queued no payload for the worker');
    }

    /**
     * Confirm the action and the binary frame before the journal flush drains the queue.
     *
     * @param string $acceptKey Connection the frames belong to
     * @param string $binaryPayload Bytes the binary frame carried
     */
    private function assertQueuedActionAndBinary(string $acceptKey, string $binaryPayload): void
    {
        $sawAction = false;
        $sawBinary = false;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof WebSocketActionSignalDTO) {
                $this->assertSame($acceptKey, $signal->data->acceptKey);
                $this->assertSame(self::PROBE_ACTION, $signal->data->action);
                $sawAction = true;
            }
            if ($signal->data instanceof WebSocketFrameBinarySignalDTO) {
                $this->assertSame($acceptKey, $signal->data->acceptKey);
                $this->assertSame($binaryPayload, $signal->data->payload);
                $sawBinary = true;
            }
            if ($sawAction && $sawBinary) {
                return;
            }
        }

        $this->assertTrue($sawAction, 'The action frame queued no payload');
        $this->assertTrue($sawBinary, 'The binary frame queued no payload');
    }

    /**
     * @param list<string> $lines Journal lines of one collector flush
     * @return list<array<string, mixed>> Decoded records in the same order
     */
    private function decodeJournalLines(array $lines): array
    {
        $records = [];
        foreach ($lines as $line) {
            $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($record);
            $records[] = $record;
        }

        return $records;
    }

    /**
     * @param array{
     *     acceptKey: string,
     *     before: int,
     *     after: int,
     *     master: list<array<string, mixed>>,
     *     attach: list<array<string, mixed>>
     * } $pass One collected handshake
     * @param string $peerIp Address the opening must carry
     */
    private function assertOriginalPass(array $pass, string $peerIp): void
    {
        $this->assertSame(
            [
                AnalyticsJournalRecord::TYPE_WS_CONNECTION_OPEN,
                AnalyticsJournalRecord::TYPE_USER_ACTION,
                AnalyticsJournalRecord::TYPE_WS_CONNECTION_CLOSE,
            ],
            array_column($pass['master'], AnalyticsJournalRecord::KEY_TYPE),
        );
        $this->assertSame(
            [AnalyticsJournalRecord::TYPE_WS_CONNECTION_ATTACH],
            array_column($pass['attach'], AnalyticsJournalRecord::KEY_TYPE),
        );

        foreach ([...$pass['master'], ...$pass['attach']] as $record) {
            $this->assertSame($pass['acceptKey'], $record[AnalyticsJournalRecord::KEY_ACCEPT_KEY]);
            $this->assertIsInt($record[AnalyticsJournalRecord::KEY_TS]);
            $this->assertGreaterThanOrEqual($pass['before'], $record[AnalyticsJournalRecord::KEY_TS]);
            $this->assertLessThanOrEqual($pass['after'], $record[AnalyticsJournalRecord::KEY_TS]);
            $this->assertNotSame(AnalyticsJournalRecord::TYPE_WS_CONNECTION_IP_CHANGE, $record[AnalyticsJournalRecord::KEY_TYPE]);
        }

        $this->assertSame($peerIp, $pass['master'][0][AnalyticsJournalRecord::KEY_IP]);
        $this->assertSame(self::PROBE_ACTION, $pass['master'][1][AnalyticsJournalRecord::KEY_ACTION]);
        $this->assertSame(self::SESSION_TOKEN, $pass['attach'][0][AnalyticsJournalRecord::KEY_SESSION_TOKEN]);
    }

    /**
     * Copy the live records and stamp distinct moments; every other field stays as collected.
     *
     * @param array{
     *     acceptKey: string,
     *     before: int,
     *     after: int,
     *     master: list<array<string, mixed>>,
     *     attach: list<array<string, mixed>>
     * } $pass One collected handshake
     * @param int $openTs Opening moment
     * @param int $attachTs Attach moment
     * @param int $actionTs Action moment
     * @param int $closeTs Close moment
     * @return array{open: string, attach: string, action: string, close: string} Encoded lines
     */
    private function fixedMomentLines(array $pass, int $openTs, int $attachTs, int $actionTs, int $closeTs): array
    {
        return [
            'open' => $this->encodeWithTs($pass['master'][0], $openTs),
            'attach' => $this->encodeWithTs($pass['attach'][0], $attachTs),
            'action' => $this->encodeWithTs($pass['master'][1], $actionTs),
            'close' => $this->encodeWithTs($pass['master'][2], $closeTs),
        ];
    }

    /**
     * @param array<string, mixed> $record Live journal record
     * @param int $ts Moment written into the test copy
     * @return string Encoded journal line
     */
    private function encodeWithTs(array $record, int $ts): string
    {
        $copy = $record;
        $copy[AnalyticsJournalRecord::KEY_TS] = $ts;
        $line = AnalyticsJournalRecord::encode($copy);
        $this->assertNotNull($line);

        return $line;
    }

    /**
     * @param string $payload Bytes of the binary message
     * @return string Final masked binary frame as received from the browser
     */
    private function browserBinaryFrame(string $payload): string
    {
        $length = strlen($payload);
        $mask = 'mask';
        $lengthBytes = $length <= 125 ? chr(0x80 | $length) : "\xfe" . pack('n', $length);

        return "\x82" . $lengthBytes . $mask . ($payload ^ str_repeat($mask, intdiv($length + 3, 4)));
    }

    /**
     * @return list<array{0: int, 1: string, 2: ?string, 3: ?string, 4: int, 5: int}> Connection facts ordered by opening
     * @throws DatabaseException When the query fails
     */
    private function wsConnectionRows(): array
    {
        Database::sql(
            'SELECT `browser_session_id`, `accept_key`,
                    INET_NTOA(`opened_ipv4`) AS `opened_ipv4`,
                    INET6_NTOA(`opened_ipv6`) AS `opened_ipv6`,
                    `opened_ts`, `closed_ts`
             FROM `hilos_analytics_ws_connection`
             ORDER BY `opened_ts` ASC',
        );

        $rows = [];
        while (($row = Database::row()) !== null) {
            $rows[] = [
                (int)$row['browser_session_id'],
                (string)$row['accept_key'],
                $row['opened_ipv4'] === null ? null : (string)$row['opened_ipv4'],
                $row['opened_ipv6'] === null ? null : (string)$row['opened_ipv6'],
                (int)$row['opened_ts'],
                (int)$row['closed_ts'],
            ];
        }

        return $rows;
    }

    /**
     * @return int Rows in the IPv4 change table
     * @throws DatabaseException When the query fails
     */
    private function ipv4ChangeCount(): int
    {
        Database::sql('SELECT COUNT(*) AS `total` FROM `hilos_analytics_ws_connection_ipv4_change`');
        $row = Database::row();
        $this->assertNotNull($row);

        return (int)$row['total'];
    }

    /**
     * @return int Rows in the IPv6 change table
     * @throws DatabaseException When the query fails
     */
    private function ipv6ChangeCount(): int
    {
        Database::sql('SELECT COUNT(*) AS `total` FROM `hilos_analytics_ws_connection_ipv6_change`');
        $row = Database::row();
        $this->assertNotNull($row);

        return (int)$row['total'];
    }
}
