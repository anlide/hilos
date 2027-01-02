<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\Schema\FrameworkTablesWithoutEntity;
use Hilos\HilosException;
use Hilos\Utils\Logger;

/**
 * The cluster writer's store for raw analytics facts.
 *
 * The raw tables and their visit inputs have no ORM entities. The writer uses `Database::sql()`
 * to deduplicate dictionary entries by SHA-1 hash via `INSERT IGNORE` and to write facts and
 * visit inputs in multi-row inserts. The calculated visits have their own ORM collections.
 * The progress of each node's journal is written here as well, by the same writer alone and always
 * on PRIMARY ({@see AnalyticsJournalProgress} reads it).
 *
 * The admin section's bounded SELECTs live in {@see AnalyticsSectionReader}; personal
 * export reads live in {@see AnalyticsPersonExportReader}; what is proven about a connection
 * is read by {@see AnalyticsWsConnectionReader}. One cluster writer loads each node's journal
 * files through this store ({@see AnalyticsJournalLoader}). The store never decides a moment:
 * every method takes the time of the event as a parameter, because a journal record is loaded
 * long after it happened and its row must carry the moment at the source.
 *
 * A session of a worker or of an agent is found by the key its process drew
 * ({@see AnalyticsJournalRecord::SESSION_KEY_PATTERN}): the insert is an upsert on that key, so
 * describing a session twice costs nothing and yields the same row.
 *
 * The numbers the store learned are cached ({@see AnalyticsIdCache}). Inside a transaction the
 * cache is staged: {@see self::beginStaging()} sets the committed cache aside, and only
 * {@see self::commitStaging()} keeps what was learned since; {@see self::discardStaging()}
 * takes the committed cache back, so a number born in a rolled-back transaction never names a
 * row later.
 *
 * Fact buffers are intentionally array-shaped (raw DB rows keyed by column name).
 */
final class AnalyticsStore
{
    /**
     * @var int Fact rows written by one multi-row insert and linked by one lookup of cause keys; connections raised
     *     and pages given their latest parameters by one update
     */
    public const int FACT_PORTION_ROWS = 500;

    private const string TABLE_AGENT_USER_ACTION = 'hilos_analytics_agent_user_action';
    private const string TABLE_AGENT_SYSTEM_SIGNAL = 'hilos_analytics_agent_system_signal';
    private const string TABLE_AGENT_CRON_SIGNAL = 'hilos_analytics_agent_cron_signal';
    private const string TABLE_WORKER_SYSTEM_SIGNAL = 'hilos_analytics_worker_system_signal';
    private const string TABLE_API_AGENT_ACTION = 'hilos_analytics_api_agent_action';
    private const string TABLE_JOURNAL_PROGRESS = FrameworkTablesWithoutEntity::JOURNAL_PROGRESS;

    private const string COLUMN_USER_ACTION_ID = 'user_action_id';
    private const string COLUMN_API_REQUEST_ID = 'api_request_id';
    private const string COLUMN_USER_ACTION_KEY = 'user_action_key';
    private const string COLUMN_API_REQUEST_KEY = 'api_request_key';
    private const int MAX_TOKEN_ALIAS_HOPS = 8;

    private AnalyticsIdCache $cache;

    /** @var ?AnalyticsIdCache The cache as it stood before the open transaction; null when none is staged */
    private ?AnalyticsIdCache $committedCache = null;

    /** @var ?AnalyticsVisitInputBatch Changes across fact flushes of the staged file */
    private ?AnalyticsVisitInputBatch $visitInputs = null;

    /** @var array<string, list<array<string, int|string|null>>> Fact rows waiting for {@see self::flushFacts()}, by table */
    private array $facts = [];

    /** @var list<list<int|string|null>> Page views waiting likewise, in the column order of {@see self::insertPageViews()} */
    private array $pageViews = [];

    /** @var array<string, true> Page session keys whose current parameters {@see self::flushFacts()} has yet to settle */
    private array $unsettledPages = [];

    /** @var array<string, array<string, int>> Latest presence of connections waiting for {@see self::flushFacts()}, by node and accept key */
    private array $connectionPresence = [];

    /** @var array<string, array<string, int>> Latest presence known only by its page, waiting likewise, by node and page session key */
    private array $pagePresence = [];

    public function __construct()
    {
        $this->cache = new AnalyticsIdCache();
    }

    /**
     * Sets the committed cache aside: what is learned from here on is kept only by {@see self::commitStaging()}.
     *
     * Called right after the transaction opens. A stage the last transaction left open - a failure
     * its caller did not catch - is discarded first: the framework rolled that transaction back.
     * Memory only; cannot fail.
     */
    public function beginStaging(): void
    {
        $this->discardStaging();
        $this->committedCache = clone $this->cache;
        $this->visitInputs = new AnalyticsVisitInputBatch();
    }

    /**
     * Keeps what the committed transaction taught the cache.
     */
    public function commitStaging(): void
    {
        $this->committedCache = null;
        $this->visitInputs = null;
    }

    /**
     * Takes the committed cache back after a rollback, and drops everything the transaction buffered.
     */
    public function discardStaging(): void
    {
        if ($this->committedCache !== null) {
            $this->cache = $this->committedCache;
            $this->committedCache = null;
        }

        $this->visitInputs = null;
        $this->facts = [];
        $this->pageViews = [];
        $this->unsettledPages = [];
        $this->connectionPresence = [];
        $this->pagePresence = [];
    }

    /**
     * Inserts the worker session named by the key, or finds the row an earlier description wrote.
     *
     * @param string $key Session key of the worker
     * @param int $workerIndex Worker index within the daemon
     * @param bool $monopolistic Whether the worker runs monopolistic agents
     * @param int $startedTs Moment the session started, in milliseconds
     * @return int Worker session id
     * @throws DatabaseException When the upsert fails
     */
    public function ensureWorkerSession(string $key, int $workerIndex, bool $monopolistic, int $startedTs): int
    {
        if (isset($this->cache->workerSessionIds[$key])) {
            return $this->cache->workerSessionIds[$key];
        }

        Database::sql(
            'INSERT INTO `hilos_analytics_worker_session`
                (`session_key`, `worker_index`, `is_monopolistic`, `started_ts`, `stopped_ts`)
             VALUES (UNHEX(?), ?, ?, ?, NULL)
             ON DUPLICATE KEY UPDATE `id` = LAST_INSERT_ID(`id`)',
            [$key, $workerIndex, $monopolistic ? 1 : 0, $startedTs],
        );

        $id = Database::lastInsertId();
        $this->cache->workerSessionIds[$key] = $id;

        return $id;
    }

    /**
     * Inserts the agent session named by the key under a worker session, or finds the row already written.
     *
     * @param string $key Session key of the agent
     * @param int $workerSessionId Worker session the agent lives on
     * @param string $agentType Agent type identifier
     * @param ?string $agentIndex Agent instance index, or null for a singleton agent
     * @param int $startedTs Moment the session started, in milliseconds
     * @return int Agent session id
     * @throws DatabaseException When the upsert fails
     */
    public function ensureAgentSession(string $key, int $workerSessionId, string $agentType, ?string $agentIndex, int $startedTs): int
    {
        if (isset($this->cache->agentSessionIds[$key])) {
            return $this->cache->agentSessionIds[$key];
        }

        Database::sql(
            'INSERT INTO `hilos_analytics_agent_session`
                (`session_key`, `worker_session_id`, `agent_type`, `agent_index`, `started_ts`, `stopped_ts`)
             VALUES (UNHEX(?), ?, ?, ?, ?, NULL)
             ON DUPLICATE KEY UPDATE `id` = LAST_INSERT_ID(`id`)',
            [$key, $workerSessionId, $agentType, $agentIndex, $startedTs],
        );

        $id = Database::lastInsertId();
        $this->cache->agentSessionIds[$key] = $id;

        return $id;
    }

    /**
     * Finds the worker session row named by the key.
     *
     * @param string $key Session key of the worker
     * @return ?int Worker session id, or null when no row carries the key
     * @throws DatabaseException When the lookup fails
     */
    public function findWorkerSession(string $key): ?int
    {
        return $this->cache->workerSessionIds[$key]
            ?? $this->findSessionByKey('hilos_analytics_worker_session', $key, $this->cache->workerSessionIds);
    }

    /**
     * Finds the agent session row named by the key.
     *
     * @param string $key Session key of the agent
     * @return ?int Agent session id, or null when no row carries the key
     * @throws DatabaseException When the lookup fails
     */
    public function findAgentSession(string $key): ?int
    {
        return $this->cache->agentSessionIds[$key]
            ?? $this->findSessionByKey('hilos_analytics_agent_session', $key, $this->cache->agentSessionIds);
    }

    /**
     * Stamps a worker session stopped, once: a later stop of the same session changes nothing.
     *
     * @param int $workerSessionId Worker session id
     * @param int $ts Moment the worker stopped, in milliseconds
     * @throws DatabaseException When the update fails
     */
    public function stopWorkerSession(int $workerSessionId, int $ts): void
    {
        Database::sql(
            'UPDATE `hilos_analytics_worker_session` SET `stopped_ts` = ? WHERE `id` = ? AND `stopped_ts` IS NULL',
            [$ts, $workerSessionId],
        );
    }

    /**
     * Stamps an agent session stopped, once: a later stop of the same session changes nothing.
     *
     * @param int $agentSessionId Agent session id
     * @param int $ts Moment the agent stopped, in milliseconds
     * @throws DatabaseException When the update fails
     */
    public function stopAgentSession(int $agentSessionId, int $ts): void
    {
        Database::sql(
            'UPDATE `hilos_analytics_agent_session` SET `stopped_ts` = ? WHERE `id` = ? AND `stopped_ts` IS NULL',
            [$ts, $agentSessionId],
        );
    }

    /**
     * Creates or refreshes the browser session for the token and returns its id.
     *
     * On an existing session, records user-agent and accept-language changes in their history
     * tables and moves the current values. `last_seen_ts` never moves back: events of different
     * processes reach the writer out of order.
     *
     * @param string $sessionToken Browser session token
     * @param ?string $userAgent Raw User-Agent header, or null
     * @param ?string $acceptLanguage Raw Accept-Language header, or null
     * @param int $ts Moment of the event, in milliseconds
     * @return int Browser session id
     * @throws DatabaseException When a statement fails
     */
    public function ensureBrowserSession(string $sessionToken, ?string $userAgent, ?string $acceptLanguage, int $ts): int
    {
        $cached = $this->cache->browserSessions[$sessionToken] ?? null;
        if ($cached !== null) {
            $existing = $cached;
            $resolvedToken = $this->resolveBrowserSessionToken($sessionToken);
        } else {
            $existing = $this->loadBrowserSessionDirect($sessionToken);
            $resolvedToken = $existing === null ? $this->resolveBrowserSessionToken($sessionToken) : $sessionToken;
            $existing ??= $this->loadBrowserSession($resolvedToken);
        }
        $userAgentId = $this->ensureUserAgent($userAgent, $ts);
        $acceptLanguageId = $this->ensureAcceptLanguage($acceptLanguage, $ts);

        if ($existing === null) {
            // Two handshakes of the same visitor can reach the database apart at once, and the
            // token is unique, so the loser of that race must be handed the row the winner
            // created instead of an error. LAST_INSERT_ID(`id`) is what makes lastInsertId()
            // answer with the existing id on the duplicate branch.
            Database::sql(
                'INSERT INTO `hilos_analytics_browser_session`
                    (`session_token`, `user_identity_type`, `user_identity_value`,
                     `current_user_agent_id`, `current_accept_language_id`, `first_seen_ts`, `last_seen_ts`)
                 VALUES (?, NULL, NULL, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE `id` = LAST_INSERT_ID(`id`), `last_seen_ts` = GREATEST(`last_seen_ts`, VALUES(`last_seen_ts`))',
                [$resolvedToken, $userAgentId, $acceptLanguageId, $ts, $ts],
            );

            $id = Database::lastInsertId();
            $this->markChangedSession($id);
            $this->cache->browserSessions[$resolvedToken] = new BrowserSessionState($id, $userAgentId, $acceptLanguageId);
            $this->cache->browserSessions[$sessionToken] = $this->cache->browserSessions[$resolvedToken];

            return $id;
        }

        $updates = ['`last_seen_ts` = GREATEST(`last_seen_ts`, ?)'];
        $params = [$ts];
        $currentUserAgentId = $existing->currentUserAgentId;
        $currentAcceptLanguageId = $existing->currentAcceptLanguageId;

        if ($userAgentId !== null && $currentUserAgentId !== $userAgentId) {
            Database::sql(
                'INSERT INTO `hilos_analytics_browser_session_user_agent_change`
                    (`browser_session_id`, `old_user_agent_id`, `new_user_agent_id`, `changed_ts`)
                 VALUES (?, ?, ?, ?)',
                [$existing->id, $currentUserAgentId, $userAgentId, $ts],
            );
            $updates[] = '`current_user_agent_id` = ?';
            $params[] = $userAgentId;
            $currentUserAgentId = $userAgentId;
        }

        if ($acceptLanguageId !== null && $currentAcceptLanguageId !== $acceptLanguageId) {
            Database::sql(
                'INSERT INTO `hilos_analytics_browser_session_accept_language_change`
                    (`browser_session_id`, `old_accept_language_id`, `new_accept_language_id`, `changed_ts`)
                 VALUES (?, ?, ?, ?)',
                [$existing->id, $currentAcceptLanguageId, $acceptLanguageId, $ts],
            );
            $updates[] = '`current_accept_language_id` = ?';
            $params[] = $acceptLanguageId;
            $currentAcceptLanguageId = $acceptLanguageId;
        }

        $params[] = $existing->id;
        Database::sql(
            'UPDATE `hilos_analytics_browser_session` SET ' . implode(', ', $updates) . ' WHERE `id` = ?',
            $params,
        );
        $this->markChangedSession($existing->id);

        $this->cache->browserSessions[$resolvedToken] = new BrowserSessionState(
            $existing->id,
            $currentUserAgentId,
            $currentAcceptLanguageId,
        );
        $this->cache->browserSessions[$sessionToken] = $this->cache->browserSessions[$resolvedToken];

        return $existing->id;
    }

    /**
     * Persists an external identity (type/value) on the browser session, opening the session when it has none.
     *
     * @param string $sessionToken Browser session token
     * @param string $type Identity type tag
     * @param string $value Identity value
     * @param int $ts Moment of the identification, in milliseconds
     * @throws DatabaseException When a statement fails
     */
    public function setBrowserSessionIdentity(string $sessionToken, string $type, string $value, int $ts): void
    {
        $browserSessionId = $this->ensureBrowserSession($sessionToken, null, null, $ts);

        Database::sql(
            'UPDATE `hilos_analytics_browser_session`
             SET `user_identity_type` = ?, `user_identity_value` = ?, `last_seen_ts` = GREATEST(`last_seen_ts`, ?)
             WHERE `id` = ?',
            [$type, $value, $ts, $browserSessionId],
        );
        $this->markChangedSession($browserSessionId);
    }

    /**
     * Moves a browser session onto the token a login rotated it to (HIL-582).
     *
     * The analytics session is named by the secret rather than by the application session's id,
     * so a rotation that changes only the secret would strand everything collected before the
     * login under a token nobody presents again. A token whose session was never opened
     * becomes an alias. When both tokens already have sessions, their rows and dependent facts
     * join under the new token.
     *
     * @param string $oldToken Token the session answered to before the rotation
     * @param string $newToken Token the session answers to now
     * @param int $ts Moment of the rotation, in milliseconds
     * @return BrowserSessionRename What was done
     * @throws DatabaseException When a statement fails
     */
    public function renameBrowserSession(string $oldToken, string $newToken, int $ts): BrowserSessionRename
    {
        Database::sql(
            'INSERT IGNORE INTO `hilos_analytics_browser_session_alias` (`old_token`, `new_token`, `created_ts`) VALUES (?, ?, ?)',
            [$oldToken, $newToken, $ts],
        );

        $old = $this->loadBrowserSessionDirect($oldToken);
        $resolvedNewToken = $this->resolveBrowserSessionToken($newToken);
        $new = $this->loadBrowserSession($resolvedNewToken);
        if ($old === null) {
            return BrowserSessionRename::ALIASED;
        }

        if ($new === null) {
            Database::sql(
                'UPDATE `hilos_analytics_browser_session`
                 SET `session_token` = ?, `last_seen_ts` = GREATEST(`last_seen_ts`, ?)
                 WHERE `id` = ?',
                [$resolvedNewToken, $ts, $old->id],
            );
            $this->markChangedSession($old->id);
            $this->cache->browserSessions[$oldToken] = $old;
            $this->cache->browserSessions[$resolvedNewToken] = $old;
            return BrowserSessionRename::RENAMED;
        }

        if ($old->id === $new->id) {
            return BrowserSessionRename::ALIASED;
        }

        Database::sql(
            'SELECT `first_seen_ts`, `last_seen_ts`, `user_identity_type`, `user_identity_value`,
                    `current_user_agent_id`, `current_accept_language_id`
             FROM `hilos_analytics_browser_session` WHERE `id` = ?',
            [$old->id],
        );
        $oldRow = Database::row();
        Database::sql(
            'SELECT `first_seen_ts`, `last_seen_ts`, `user_identity_type`, `user_identity_value`,
                    `current_user_agent_id`, `current_accept_language_id`
             FROM `hilos_analytics_browser_session` WHERE `id` = ?',
            [$new->id],
        );
        $newRow = Database::row();
        if ($oldRow === null || $newRow === null) {
            return BrowserSessionRename::ALIASED;
        }

        Database::sql(
            'UPDATE `hilos_analytics_browser_session` SET `first_seen_ts` = ?, `last_seen_ts` = ?,
                    `user_identity_type` = ?, `user_identity_value` = ?,
                    `current_user_agent_id` = ?, `current_accept_language_id` = ? WHERE `id` = ?',
            [min((int)$oldRow['first_seen_ts'], (int)$newRow['first_seen_ts']),
                max($ts, (int)$oldRow['last_seen_ts'], (int)$newRow['last_seen_ts']),
                $newRow['user_identity_type'] ?? $oldRow['user_identity_type'],
                $newRow['user_identity_type'] !== null ? $newRow['user_identity_value'] : $oldRow['user_identity_value'],
                $newRow['current_user_agent_id'] ?? $oldRow['current_user_agent_id'],
                $newRow['current_accept_language_id'] ?? $oldRow['current_accept_language_id'], $new->id],
        );
        foreach (['hilos_analytics_ws_connection', 'hilos_analytics_api_request', 'hilos_analytics_person_event',
            'hilos_analytics_browser_session_user_agent_change', 'hilos_analytics_browser_session_accept_language_change'] as $table) {
            Database::sql("UPDATE `{$table}` SET `browser_session_id` = ? WHERE `browser_session_id` = ?", [$new->id, $old->id]);
        }
        $this->visitInputs?->merge($old->id, $new->id);
        Database::sql('DELETE FROM `hilos_analytics_browser_session` WHERE `id` = ?', [$old->id]);

        $merged = new BrowserSessionState($new->id,
            isset($newRow['current_user_agent_id']) ? (int)$newRow['current_user_agent_id'] : $old->currentUserAgentId,
            isset($newRow['current_accept_language_id']) ? (int)$newRow['current_accept_language_id'] : $old->currentAcceptLanguageId);
        foreach ($this->cache->browserSessions as $token => $state) {
            if ($state->id === $old->id || $state->id === $new->id) {
                $this->cache->browserSessions[$token] = $merged;
            }
        }
        $this->cache->browserSessions[$oldToken] = $merged;
        $this->cache->browserSessions[$resolvedNewToken] = $merged;

        return BrowserSessionRename::MERGED;
    }

    /**
     * Records the opening the master of a node saw, and caches the connection by its accept key.
     *
     * `node_id` is what says the opening is proven: only this method writes it, together with the
     * first `last_present_ts`. A row an attachment or a close wrote first has no node; the opening
     * replaces its temporary `opened_ts` and keeps its session and its close. A row whose opening
     * is already known is left to {@see self::repeatWsOpening()}.
     *
     * @param string $acceptKey WebSocket accept key
     * @param ?string $clientIp Client IP address (IPv4 or IPv6), or null when unknown
     * @param int $ts Moment the connection opened, in milliseconds
     * @param ?string $nodeId Node whose master took the connection; null leaves the opening unproven
     * @param ?string $runKey Key of the master launch in hex, or null when unknown
     * @throws DatabaseException When a statement fails
     */
    public function openWsConnection(string $acceptKey, ?string $clientIp, int $ts, ?string $nodeId = null, ?string $runKey = null): void
    {
        Database::sql('SELECT `node_id` FROM `hilos_analytics_ws_connection` WHERE `accept_key` = ? LIMIT 1', [$acceptKey]);
        if (Database::field('node_id') !== null) {
            $this->repeatWsOpening($acceptKey, $ts, $nodeId, $runKey);
            return;
        }

        $ip = $clientIp !== null ? $this->parseIp($clientIp) : new ParsedIp(null, null);

        Database::sql(
            'INSERT INTO `hilos_analytics_ws_connection`
                (`browser_session_id`, `accept_key`, `opened_ipv4`, `opened_ipv6`, `opened_ts`, `closed_ts`,
                 `node_id`, `run_key`, `last_present_ts`)
             VALUES (NULL, ?, ?, UNHEX(?), ?, NULL, ?, UNHEX(?), ?)
             ON DUPLICATE KEY UPDATE `id` = LAST_INSERT_ID(`id`),
                 `opened_ipv4` = VALUES(`opened_ipv4`), `opened_ipv6` = VALUES(`opened_ipv6`),
                 `opened_ts` = VALUES(`opened_ts`), `node_id` = VALUES(`node_id`),
                 `run_key` = VALUES(`run_key`), `last_present_ts` = VALUES(`last_present_ts`)',
            [$acceptKey, $ip->ipv4, $ip->ipv6Hex, $ts, $nodeId, $runKey, $nodeId === null ? null : $ts],
        );

        $id = Database::lastInsertId();
        if (Database::affectedRows() > 0) {
            $this->visitInputs?->connection($acceptKey);
        }
        $this->cache->wsConnections[$acceptKey] = new WsConnectionState($id, $ip->ipv4, $ip->ipv6Hex);
    }

    /**
     * Gives the WebSocket connection row the browser session it belongs to.
     *
     * The attachment may reach this writer before the opening from another node. Both upsert
     * the same accept key, and the later opening fills the address and opening moment. A worker
     * cannot name the launch or the moment of the opening, so a row written here has no `node_id`
     * and its `opened_ts` is temporary.
     *
     * @param string $acceptKey WebSocket accept key
     * @param int $browserSessionId Browser session the connection belongs to
     * @param int $ts Moment of the attachment, in milliseconds
     * @throws DatabaseException When the attachment lookup, upsert or guard fails
     */
    public function attachWsConnection(string $acceptKey, int $browserSessionId, int $ts): void
    {
        $oldId = Database::sql(
            'SELECT `browser_session_id` FROM `hilos_analytics_ws_connection` WHERE `accept_key` = ? FOR UPDATE',
            [$acceptKey],
        )->field('browser_session_id');
        Database::sql(
            'INSERT INTO `hilos_analytics_ws_connection`
                (`browser_session_id`, `accept_key`, `opened_ipv4`, `opened_ipv6`, `opened_ts`, `closed_ts`)
             VALUES (?, ?, NULL, NULL, ?, NULL)
             ON DUPLICATE KEY UPDATE `browser_session_id` = VALUES(`browser_session_id`)',
            [$browserSessionId, $acceptKey, $ts],
        );
        if (Database::affectedRows() > 0) {
            if ($oldId === null) {
                $this->visitInputs?->session($browserSessionId);
            } else {
                $this->visitInputs?->move((int)$oldId, $browserSessionId);
            }
        }
    }

    /**
     * Records IPv4/IPv6 changes of an open WS connection against its cached state; nothing for an unknown key.
     *
     * @param string $acceptKey WebSocket accept key
     * @param string $clientIp Current client IP address
     * @param int $ts Moment of the change, in milliseconds
     * @return ?int Connection row id, or null when it does not exist
     * @throws DatabaseException When an insert or lookup fails
     */
    public function trackWsConnectionIpChange(string $acceptKey, string $clientIp, int $ts): ?int
    {
        $connection = $this->cache->wsConnections[$acceptKey] ?? null;
        if ($connection === null) {
            Database::sql(
                'SELECT `id`, `opened_ipv4`, HEX(`opened_ipv6`) AS `opened_ipv6_hex`
                 FROM `hilos_analytics_ws_connection` WHERE `accept_key` = ? LIMIT 1',
                [$acceptKey],
            );
            $row = Database::row();
            if ($row === null) {
                return null;
            }
            $id = (int)$row['id'];
            Database::sql(
                'SELECT `new_ipv4` FROM `hilos_analytics_ws_connection_ipv4_change`
                 WHERE `ws_connection_id` = ? ORDER BY `id` DESC LIMIT 1',
                [$id],
            );
            $ipv4Change = Database::row();
            Database::sql(
                'SELECT HEX(`new_ipv6`) AS `new_ipv6_hex` FROM `hilos_analytics_ws_connection_ipv6_change`
                 WHERE `ws_connection_id` = ? ORDER BY `id` DESC LIMIT 1',
                [$id],
            );
            $ipv6Change = Database::row();
            $connection = new WsConnectionState(
                $id,
                $ipv4Change === null ? (isset($row['opened_ipv4']) ? (int)$row['opened_ipv4'] : null)
                    : (isset($ipv4Change['new_ipv4']) ? (int)$ipv4Change['new_ipv4'] : null),
                $ipv6Change === null ? (isset($row['opened_ipv6_hex']) ? strtolower((string)$row['opened_ipv6_hex']) : null)
                    : (isset($ipv6Change['new_ipv6_hex']) ? strtolower((string)$ipv6Change['new_ipv6_hex']) : null),
            );
        }

        $parsed = $this->parseIp($clientIp);

        if ($connection->currentIpv4 !== $parsed->ipv4) {
            Database::sql(
                'INSERT INTO `hilos_analytics_ws_connection_ipv4_change`
                    (`ws_connection_id`, `old_ipv4`, `new_ipv4`, `changed_ts`)
                 VALUES (?, ?, ?, ?)',
                [$connection->id, $connection->currentIpv4, $parsed->ipv4, $ts],
            );
        }

        if ($connection->currentIpv6Hex !== $parsed->ipv6Hex) {
            Database::sql(
                'INSERT INTO `hilos_analytics_ws_connection_ipv6_change`
                    (`ws_connection_id`, `old_ipv6`, `new_ipv6`, `changed_ts`)
                 VALUES (?, UNHEX(?), UNHEX(?), ?)',
                [$connection->id, $connection->currentIpv6Hex, $parsed->ipv6Hex, $ts],
            );
        }

        $this->cache->wsConnections[$acceptKey] = new WsConnectionState($connection->id, $parsed->ipv4, $parsed->ipv6Hex);
        return $connection->id;
    }

    /**
     * Stamps a WebSocket connection with the exact moment it closed.
     *
     * A close loaded before its opening writes the row under a temporary `opened_ts` and no
     * `node_id`, for the opening to complete. A connection opened on another known node is not
     * closed.
     *
     * @param string $acceptKey WebSocket accept key
     * @param int $ts Moment the connection closed, in milliseconds
     * @param ?string $nodeId Node whose master closed the connection, or null when unknown
     * @throws DatabaseException When the upsert fails
     */
    public function closeWsConnection(string $acceptKey, int $ts, ?string $nodeId = null): void
    {
        Database::sql(
            'INSERT INTO `hilos_analytics_ws_connection`
                (`browser_session_id`, `accept_key`, `opened_ipv4`, `opened_ipv6`, `opened_ts`, `closed_ts`)
             VALUES (NULL, ?, NULL, NULL, ?, ?)
             ON DUPLICATE KEY UPDATE `closed_ts` = IF(COALESCE(`node_id` = ?, TRUE), VALUES(`closed_ts`), `closed_ts`)',
            [$acceptKey, $ts, $ts, $nodeId],
        );
        if (Database::affectedRows() > 0) {
            $this->visitInputs?->connection($acceptKey);
        }
    }

    /**
     * Keeps the earliest moment by which a launch of a node's master is known to have ended.
     *
     * It stands apart from the connection rows, which may be loaded later, and closes none of
     * them: a launch that ended says nothing about when a browser left.
     *
     * @param string $nodeId Node the launch ran on
     * @param string $runKey Key of the master launch in hex
     * @param int $ts Moment by which the launch had ended, in milliseconds
     * @throws DatabaseException When the upsert or guard fails
     */
    public function recordWsRunEnd(string $nodeId, string $runKey, int $ts): void
    {
        Database::sql(
            'INSERT INTO `hilos_analytics_ws_run_end` (`node_id`, `run_key`, `ended_by_ts`)
             VALUES (?, UNHEX(?), ?)
             ON DUPLICATE KEY UPDATE `id` = LAST_INSERT_ID(`id`), `ended_by_ts` = LEAST(`ended_by_ts`, VALUES(`ended_by_ts`))',
            [$nodeId, $runKey, $ts],
        );
        if (Database::affectedRows() > 0) {
            $this->visitInputs?->run(Database::lastInsertId());
        }
    }

    /**
     * Keeps the whole arrival with the earliest server receipt time for its key.
     *
     * @param AnalyticsBrowserEntry $entry Validated arrival
     * @param string $acceptKey WebSocket accept key
     * @param int $ts Server receipt moment in Unix milliseconds
     * @return ?int Connection id, or null when the connection is unknown
     * @throws DatabaseException When a statement fails
     */
    public function insertBrowserEntry(AnalyticsBrowserEntry $entry, string $acceptKey, int $ts): ?int
    {
        $connectionId = $this->findWsConnection($acceptKey);
        if ($connectionId === null) {
            return null;
        }

        // Change the comparison time after all the source fields have been compared.
        Database::sql(
            'INSERT INTO `hilos_analytics_browser_entry`
                (`entry_key`, `ws_connection_id`, `created_ts`, `referrer_domain`, `utm_source`, `utm_medium`,
                 `utm_campaign`, `utm_term`, `utm_content`)
             VALUES (UNHEX(?), ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                 `ws_connection_id` = IF(VALUES(`created_ts`) < `created_ts`, VALUES(`ws_connection_id`), `ws_connection_id`),
                 `referrer_domain` = IF(VALUES(`created_ts`) < `created_ts`, VALUES(`referrer_domain`), `referrer_domain`),
                 `utm_source` = IF(VALUES(`created_ts`) < `created_ts`, VALUES(`utm_source`), `utm_source`),
                 `utm_medium` = IF(VALUES(`created_ts`) < `created_ts`, VALUES(`utm_medium`), `utm_medium`),
                 `utm_campaign` = IF(VALUES(`created_ts`) < `created_ts`, VALUES(`utm_campaign`), `utm_campaign`),
                 `utm_term` = IF(VALUES(`created_ts`) < `created_ts`, VALUES(`utm_term`), `utm_term`),
                 `utm_content` = IF(VALUES(`created_ts`) < `created_ts`, VALUES(`utm_content`), `utm_content`),
                 `created_ts` = LEAST(VALUES(`created_ts`), `created_ts`)',
            [
                $entry->entryKey, $connectionId, $ts, $entry->referrerDomain, $entry->utmSource, $entry->utmMedium,
                $entry->utmCampaign, $entry->utmTerm, $entry->utmContent,
            ],
        );
        return $connectionId;
    }

    /**
     * Opens the page named by its process key. The source sends a separate close for the previous page.
     * Connects waiting attempts to the stored opening on their connection.
     * Buffers presence when the frame matches the stored connection and opening moment.
     * Buffers its view, and lets the views already stored for the page settle its current parameters.
     *
     * @param string $nodeId Node whose file carried the opening
     * @param string $key Page session key
     * @param string $acceptKey WebSocket accept key
     * @param string $pageName Page name
     * @param ?array<string, mixed> $params Page route parameters
     * @param int $ts Opening moment in milliseconds
     * @param ?AnalyticsPageView $view View the opening stands for, or null when its record names none
     * @return ?int Page session id, or null when its connection is unknown
     * @throws DatabaseException When a statement fails
     */
    public function openPageSession(
        string $nodeId,
        string $key,
        string $acceptKey,
        string $pageName,
        ?array $params,
        int $ts,
        ?AnalyticsPageView $view = null,
    ): ?int {
        $connectionId = $this->findWsConnection($acceptKey);
        if ($connectionId === null) {
            return null;
        }
        Database::sql(
            'INSERT INTO `hilos_analytics_page_session`
                (`session_key`, `ws_connection_id`, `page_id`, `page_params_id`, `opened_ts`, `closed_ts`)
             VALUES (UNHEX(?), ?, ?, ?, ?, NULL)
             ON DUPLICATE KEY UPDATE `id` = LAST_INSERT_ID(`id`)',
            [$key, $connectionId, $this->ensurePage($pageName, $ts), $this->ensurePageParams($params, $ts), $ts],
        );
        $id = Database::lastInsertId();
        // A no-op upsert returns the stored id. Check the source pair before counting a repeat.
        $inserted = Database::affectedRows() === 1;
        if ($inserted || Database::sql(
            'SELECT `id` FROM `hilos_analytics_page_session` WHERE `id` = ? AND `ws_connection_id` = ? AND `opened_ts` = ?',
            [$id, $connectionId, $ts],
        )->row() !== null) {
            $this->addConnectionPresence($nodeId, $acceptKey, $ts);
        }
        Database::sql(
            'UPDATE `hilos_analytics_page_session` p
             JOIN `hilos_analytics_user_action` a ON a.`page_key` = p.`session_key` AND a.`ws_connection_id` = p.`ws_connection_id`
             SET a.`page_session_id` = p.`id`
             WHERE p.`id` = ? AND a.`page_session_id` IS NULL',
            [$id],
        );
        if ($inserted || Database::affectedRows() > 0) {
            $this->visitInputs?->page($key);
        }
        $this->cache->pageSessions[$key] = $id;
        if ($view !== null) {
            $this->unsettledPages[$key] = true;
            $this->addPageView($key, $view, $params, $ts);
        }
        return $id;
    }

    /**
     * Buffers the view of a numbered update, whether or not the opening of its page is loaded.
     * An update without a view replaces the parameters of a loaded page at once.
     *
     * @param string $key Page session key
     * @param ?array<string, mixed> $params New page route parameters
     * @param int $ts Update moment in milliseconds
     * @param ?AnalyticsPageView $view View the update stands for, or null when its record names none
     * @throws DatabaseException When a statement fails
     */
    public function updatePageSession(string $key, ?array $params, int $ts, ?AnalyticsPageView $view = null): void
    {
        if ($view !== null) {
            $this->addPageView($key, $view, $params, $ts);
            return;
        }
        $id = $this->findPageSession($key);
        if ($id === null) {
            return;
        }
        Database::sql('UPDATE `hilos_analytics_page_session` SET `page_params_id` = ? WHERE `id` = ?',
            [$this->ensurePageParams($params, $ts), $id]);
        if (Database::affectedRows() > 0) {
            $this->visitInputs?->page($key);
        }
    }

    /**
     * @param string $key Page session key
     * @param int $ts Closing moment in milliseconds
     * @throws DatabaseException When the update fails
     */
    public function closePageSession(string $key, int $ts): void
    {
        Database::sql(
            'UPDATE `hilos_analytics_page_session` SET `closed_ts` = ?
             WHERE `session_key` = UNHEX(?) AND `closed_ts` IS NULL',
            [$ts, $key],
        );
        if (Database::affectedRows() > 0) {
            $this->visitInputs?->page($key);
        }
    }

    /**
     * Writes a keyed user action and connects agent responses that reached the writer first.
     * Saves the captured page key even if the opening on this connection has yet to arrive.
     * Buffers presence when the frame matches the stored connection and receipt moment.
     *
     * @param string $nodeId Node whose file carried the action
     * @param string $key User action key
     * @param string $acceptKey WebSocket accept key
     * @param ?string $pageKey Page session key at receipt, or null when no page was open
     * @param string $actionName Client action name
     * @param ?array<string, mixed> $payload Masked action payload
     * @param int $ts Action moment in milliseconds
     * @return ?int Action row id, or null when the connection is unknown
     * @throws DatabaseException When a statement fails
     */
    public function insertUserAction(
        string $nodeId,
        string $key,
        string $acceptKey,
        ?string $pageKey,
        string $actionName,
        ?array $payload,
        int $ts,
    ): ?int {
        $connectionId = $this->findWsConnection($acceptKey);
        if ($connectionId === null) {
            return null;
        }
        Database::sql(
            'INSERT INTO `hilos_analytics_user_action`
                (`action_key`, `ws_connection_id`, `page_key`, `page_session_id`, `action_name_id`, `payload_json_id`, `created_ts`)
             VALUES (UNHEX(?), ?, UNHEX(?),
                (SELECT `id` FROM `hilos_analytics_page_session` WHERE `session_key` = UNHEX(?) AND `ws_connection_id` = ?), ?, ?, ?)
             ON DUPLICATE KEY UPDATE `id` = LAST_INSERT_ID(`id`)',
            [$key, $connectionId, $pageKey, $pageKey, $connectionId,
                $this->ensureNamedDictionaryValue($actionName, 'hilos_analytics_action_name', $this->cache->actionNameIds, $ts),
                $this->ensurePayloadJson($payload, $ts), $ts],
        );
        $id = Database::lastInsertId();
        $inserted = Database::affectedRows() === 1;
        if ($inserted) {
            $this->visitInputs?->connection($acceptKey);
        }
        if ($inserted || Database::sql(
            'SELECT `id` FROM `hilos_analytics_user_action` WHERE `id` = ? AND `ws_connection_id` = ? AND `created_ts` = ?',
            [$id, $connectionId, $ts],
        )->row() !== null) {
            $this->addConnectionPresence($nodeId, $acceptKey, $ts);
        }
        Database::sql(
            'UPDATE `hilos_analytics_agent_user_action` SET `user_action_id` = ?
             WHERE `user_action_key` = UNHEX(?) AND `user_action_id` IS NULL',
            [$id, $key],
        );
        return $id;
    }

    /**
     * Writes evidence independently of the attempt and keeps the earliest confirmation moment.
     *
     * @param AnalyticsActionActor $actor Evidence validated by the journal loader
     * @throws DatabaseException When the insert fails
     */
    public function insertActionActor(AnalyticsActionActor $actor): void
    {
        // Compare the original kind and both ids before clearing the ids on a conflict.
        Database::sql(
            'INSERT INTO `hilos_analytics_user_action_actor` (`action_key`, `actor_kind`, `user_id`, `subject_user_id`, `created_ts`)
             VALUES (UNHEX(?), ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                 `actor_kind` = IF(`actor_kind` = VALUES(`actor_kind`)
                     AND (`user_id` <=> VALUES(`user_id`)) AND (`subject_user_id` <=> VALUES(`subject_user_id`)), `actor_kind`, ?),
                 `user_id` = IF(`actor_kind` = VALUES(`actor_kind`), `user_id`, NULL),
                 `subject_user_id` = IF(`actor_kind` = VALUES(`actor_kind`), `subject_user_id`, NULL),
                 `created_ts` = LEAST(`created_ts`, VALUES(`created_ts`))',
            [$actor->actionKey, $actor->actorKind->value, $actor->userId, $actor->subjectUserId, $actor->ts, 'conflict'],
        );
        if (Database::affectedRows() > 0) {
            $this->visitInputs?->actor($actor->actionKey);
        }
    }

    /**
     * Writes an event under the authenticated actor, keeping the original row on a keyed repeat.
     *
     * @param AnalyticsPersonEvent $event Event validated by the journal loader
     * @throws DatabaseException When a statement fails
     */
    public function insertPersonEvent(AnalyticsPersonEvent $event): void
    {
        $browserSessionId = $event->sessionToken === null ? null
            : $this->ensureBrowserSession($event->sessionToken, null, null, $event->ts);
        $ip = $event->ip === null ? new ParsedIp(null, null) : $this->parseIp($event->ip);
        $actionNameId = $event->action === null ? null
            : $this->ensureNamedDictionaryValue($event->action, 'hilos_analytics_action_name', $this->cache->actionNameIds, $event->ts);
        $pageId = $event->page === null ? null : $this->ensurePage($event->page, $event->ts);
        $pageParamsId = $event->params === null ? null : $this->ensurePageParams($event->params, $event->ts);

        Database::sql(
            'INSERT INTO `hilos_analytics_person_event`
                (`user_id`, `subject_user_id`, `session_id`, `browser_session_id`, `event_kind`,
                 `action_name_id`, `page_id`, `page_params_id`, `ipv4`, `ipv6`, `created_ts`, `action_key`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UNHEX(?), ?, UNHEX(?))
             ON DUPLICATE KEY UPDATE `id` = `id`',
            [$event->userId, $event->subjectUserId, $event->sessionId, $browserSessionId, $event->eventKind,
                $actionNameId, $pageId, $pageParamsId, $ip->ipv4, $ip->ipv6Hex, $event->ts, $event->actionKey],
        );
        if ($browserSessionId !== null) {
            $this->markChangedSession($browserSessionId);
        }
    }

    /**
     * Writes one change of a stored setting; a change already written under its key stays as it is.
     *
     * @param string $key Key the source process drew for the change
     * @param string $settingKey Key of the setting
     * @param string $operation Value of {@see AnalyticsSettingOperation}
     * @param int $ts Moment of the change in milliseconds
     * @throws DatabaseException When the insert fails
     */
    public function insertSettingChange(string $key, string $settingKey, string $operation, int $ts): void
    {
        Database::sql(
            'INSERT INTO `hilos_analytics_setting_change` (`change_key`, `setting_key`, `operation`, `changed_ts`)
             VALUES (UNHEX(?), ?, ?, ?)
             ON DUPLICATE KEY UPDATE `id` = `id`',
            [$key, $settingKey, $operation, $ts],
        );
    }

    /**
     * Writes one completed HTTP request and connects agent facts that reached the writer first.
     *
     * A request without a session token keeps its address, browser and languages on its own row.
     * With a token the browser and languages belong to the browser session, and these columns stay NULL.
     *
     * @param string $key Request key
     * @param ?string $sessionToken Browser session token, or null
     * @param string $method HTTP method
     * @param string $path Request path
     * @param ?array<string, mixed> $params Route parameters
     * @param ?string $userAgent User-Agent header
     * @param ?string $acceptLanguage Accept-Language header
     * @param ?string $ip Client address (IPv4 or IPv6), or null when unknown
     * @param int $startedTs Start moment in milliseconds
     * @param ?int $statusCode HTTP status, or null when the client left
     * @param ?int $durationMs Duration in milliseconds, or null
     * @param int $finishedTs Completion moment in milliseconds
     * @throws DatabaseException When a statement fails
     */
    public function insertApiRequest(
        string $key,
        ?string $sessionToken,
        string $method,
        string $path,
        ?array $params,
        ?string $userAgent,
        ?string $acceptLanguage,
        ?string $ip,
        int $startedTs,
        ?int $statusCode,
        ?int $durationMs,
        int $finishedTs,
    ): void {
        $browserSessionId = null;
        $userAgentId = null;
        $acceptLanguageId = null;
        $address = new ParsedIp(null, null);
        if ($sessionToken === null || $sessionToken === '') {
            $userAgentId = $this->ensureUserAgent($userAgent, $startedTs);
            $acceptLanguageId = $this->ensureAcceptLanguage($acceptLanguage, $startedTs);
            if ($ip !== null) {
                $address = $this->parseIp($ip);
            }
        } else {
            $browserSessionId = $this->ensureBrowserSession($sessionToken, $userAgent, $acceptLanguage, $startedTs);
        }

        Database::sql(
            'INSERT INTO `hilos_analytics_api_request`
                (`request_key`, `browser_session_id`, `ipv4`, `ipv6`, `user_agent_id`, `accept_language_id`,
                 `method`, `path`, `params_json_id`, `status_code`, `duration_ms`, `started_ts`, `finished_ts`)
             VALUES (UNHEX(?), ?, ?, UNHEX(?), ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE `id` = LAST_INSERT_ID(`id`)',
            [$key, $browserSessionId, $address->ipv4, $address->ipv6Hex, $userAgentId, $acceptLanguageId,
                $method, $path, $this->ensurePageParams($params, $startedTs),
                $statusCode, $durationMs, $startedTs, $finishedTs],
        );
        $id = Database::lastInsertId();
        Database::sql(
            'UPDATE `hilos_analytics_api_agent_action` SET `api_request_id` = ?
             WHERE `api_request_key` = UNHEX(?) AND `api_request_id` IS NULL',
            [$id, $key],
        );
    }

    /**
     * Buffers an agent reaction to a user action until {@see self::flushFacts()}.
     *
     * @param int $agentSessionId Agent session id
     * @param ?string $userActionKey Key of the originating action, or null
     * @param string $signalName Signal name handled by the agent
     * @param ?array<string, mixed> $payload Payload already masked by the source, or null
     * @param int $ts Moment of the event, in milliseconds
     * @throws DatabaseException When a dictionary value cannot be written
     */
    public function addAgentUserAction(int $agentSessionId, ?string $userActionKey, string $signalName, ?array $payload, int $ts): void
    {
        $this->facts[self::TABLE_AGENT_USER_ACTION][] = [
            'agent_session_id' => $agentSessionId,
            self::COLUMN_USER_ACTION_ID => null,
            self::COLUMN_USER_ACTION_KEY => $userActionKey === null ? null : hex2bin($userActionKey),
            'signal_name_id' => $this->ensureNamedDictionaryValue($signalName, 'hilos_analytics_signal_name', $this->cache->signalNameIds, $ts),
            'payload_json_id' => $this->ensurePayloadJson($payload, $ts),
            'created_ts' => $ts,
        ];
    }

    /**
     * Buffers a system signal delivered to an agent until {@see self::flushFacts()}.
     *
     * @param int $agentSessionId Agent session id
     * @param string $signalName System signal name
     * @param ?array<string, mixed> $payload Payload, or null
     * @param int $ts Moment of the event, in milliseconds
     * @throws DatabaseException When a dictionary value cannot be written
     */
    public function addAgentSystemSignal(int $agentSessionId, string $signalName, ?array $payload, int $ts): void
    {
        $this->facts[self::TABLE_AGENT_SYSTEM_SIGNAL][] = [
            'agent_session_id' => $agentSessionId,
            'signal_name_id' => $this->ensureNamedDictionaryValue($signalName, 'hilos_analytics_signal_name', $this->cache->signalNameIds, $ts),
            'payload_json_id' => $this->ensurePayloadJson($payload, $ts),
            'created_ts' => $ts,
        ];
    }

    /**
     * Buffers a cron signal delivered to an agent until {@see self::flushFacts()}.
     *
     * @param int $agentSessionId Agent session id
     * @param string $cronName Cron job name
     * @param ?array<string, mixed> $payload Payload, or null
     * @param int $ts Moment of the event, in milliseconds
     * @throws DatabaseException When a dictionary value cannot be written
     */
    public function addAgentCronSignal(int $agentSessionId, string $cronName, ?array $payload, int $ts): void
    {
        $this->facts[self::TABLE_AGENT_CRON_SIGNAL][] = [
            'agent_session_id' => $agentSessionId,
            'cron_name_id' => $this->ensureNamedDictionaryValue($cronName, 'hilos_analytics_cron_name', $this->cache->cronNameIds, $ts),
            'payload_json_id' => $this->ensurePayloadJson($payload, $ts),
            'created_ts' => $ts,
        ];
    }

    /**
     * Buffers a system signal delivered to a worker until {@see self::flushFacts()}.
     *
     * @param int $workerSessionId Worker session id
     * @param string $signalName System signal name
     * @param ?array<string, mixed> $payload Payload, or null
     * @param int $ts Moment of the event, in milliseconds
     * @throws DatabaseException When a dictionary value cannot be written
     */
    public function addWorkerSystemSignal(int $workerSessionId, string $signalName, ?array $payload, int $ts): void
    {
        $this->facts[self::TABLE_WORKER_SYSTEM_SIGNAL][] = [
            'worker_session_id' => $workerSessionId,
            'signal_name_id' => $this->ensureNamedDictionaryValue($signalName, 'hilos_analytics_signal_name', $this->cache->signalNameIds, $ts),
            'payload_json_id' => $this->ensurePayloadJson($payload, $ts),
            'created_ts' => $ts,
        ];
    }

    /**
     * Buffers a signal an agent received inside an HTTP request until {@see self::flushFacts()}.
     *
     * @param string $apiRequestKey Key of the originating API request
     * @param int $agentSessionId Agent session id
     * @param string $signalName Signal name dispatched to the agent
     * @param ?array<string, mixed> $payload Payload already masked by the source, or null
     * @param int $ts Moment of the event, in milliseconds
     * @throws DatabaseException When a dictionary value cannot be written
     */
    public function addApiAgentAction(string $apiRequestKey, int $agentSessionId, string $signalName, ?array $payload, int $ts): void
    {
        $this->facts[self::TABLE_API_AGENT_ACTION][] = [
            self::COLUMN_API_REQUEST_ID => null,
            self::COLUMN_API_REQUEST_KEY => hex2bin($apiRequestKey),
            'agent_session_id' => $agentSessionId,
            'signal_name_id' => $this->ensureNamedDictionaryValue($signalName, 'hilos_analytics_signal_name', $this->cache->signalNameIds, $ts),
            'payload_json_id' => $this->ensurePayloadJson($payload, $ts),
            'created_ts' => $ts,
        ];
    }

    /**
     * Buffers a moment a connection showed it was still there, until {@see self::flushFacts()}.
     *
     * Only the latest moment of a connection is kept, so a portion of facts costs one update.
     *
     * @param string $nodeId Node whose master saw it
     * @param string $acceptKey WebSocket accept key
     * @param int $ts Moment of the event, in milliseconds
     */
    public function addConnectionPresence(string $nodeId, string $acceptKey, int $ts): void
    {
        $this->keepLatest($this->connectionPresence, $nodeId, $acceptKey, $ts);
    }

    /**
     * Buffers a moment of presence for the connection of a page, when the record names only the page.
     *
     * @param string $nodeId Node whose master saw it
     * @param string $pageKey Page session key
     * @param int $ts Moment of the event, in milliseconds
     */
    public function addPagePresence(string $nodeId, string $pageKey, int $ts): void
    {
        $this->keepLatest($this->pagePresence, $nodeId, $pageKey, $ts);
    }

    /**
     * @return int Fact rows, page views, pages waiting for their parameters, connections and pages waiting for their presence
     */
    public function pendingFactCount(): int
    {
        $count = count($this->pageViews) + count($this->unsettledPages);
        foreach ([$this->facts, $this->connectionPresence, $this->pagePresence] as $buffer) {
            foreach ($buffer as $entries) {
                $count += count($entries);
            }
        }

        return $count;
    }

    /**
     * Writes the buffered fact rows in multi-row inserts of at most {@see self::FACT_PORTION_ROWS}, then the page views
     * with the parameters they leave their pages under, then the presence.
     *
     * Before each insert the cause keys the portion names are looked up in one select per table.
     * A cause that has not arrived yet leaves its response's row without a number; inserting
     * the cause later fills it.
     *
     * The buffers are emptied before the first statement, so a failure does not write the same rows
     * twice on the next flush.
     *
     * @throws DatabaseException When a lookup or a write fails
     */
    public function flushFacts(): void
    {
        $facts = $this->facts;
        $pageViews = $this->pageViews;
        $unsettledPages = $this->unsettledPages;
        $connections = $this->connectionPresence;
        $pages = $this->pagePresence;
        $this->facts = [];
        $this->pageViews = [];
        $this->unsettledPages = [];
        $this->connectionPresence = [];
        $this->pagePresence = [];

        foreach ($facts as $table => $rows) {
            foreach (array_chunk($rows, self::FACT_PORTION_ROWS) as $portion) {
                $this->bulkInsert($table, $this->linkCauses($portion));
            }
        }

        foreach (array_chunk($pageViews, self::FACT_PORTION_ROWS) as $portion) {
            $this->insertPageViews($portion);
        }
        foreach (array_chunk(array_keys($unsettledPages), self::FACT_PORTION_ROWS) as $portion) {
            $this->settlePageParams($portion);
        }

        $this->flushPresence($connections, $pages);
    }

    /**
     * Whether the writer already loaded the journal file.
     *
     * @param string $nodeId Cluster node id of the file's node, '' outside a cluster
     * @param string $fileName Name of the ready journal file
     * @return bool True when a row remembers the file
     * @throws DatabaseException When the lookup fails
     */
    public function isFileLoaded(string $nodeId, string $fileName): bool
    {
        Database::sql(
            'SELECT `id` FROM `hilos_analytics_journal_file` WHERE `node_id` = ? AND `file_name` = ? LIMIT 1',
            [$nodeId, $fileName],
        );

        return Database::row() !== null;
    }

    /**
     * Remembers a loaded journal file; called inside the transaction that wrote its rows.
     *
     * @param string $nodeId Cluster node id of the file's node, '' outside a cluster
     * @param string $fileName Name of the ready journal file
     * @param int $recordCount Records the file carried, its header aside
     * @param int $ts Moment of the load, in milliseconds
     * @return int New file receipt id
     * @throws DatabaseException When the insert fails, a second load of the same file among the causes
     */
    public function markFileLoaded(string $nodeId, string $fileName, int $recordCount, int $ts): int
    {
        Database::sql(
            'INSERT INTO `hilos_analytics_journal_file` (`node_id`, `file_name`, `record_count`, `loaded_ts`)
             VALUES (?, ?, ?, ?)',
            [$nodeId, $fileName, $recordCount, $ts],
        );

        return Database::lastInsertId();
    }

    /**
     * @param int $fileId Receipt written after the final fact flush
     * @return ?int Last visit input of the staged file, or null when none was written
     * @throws DatabaseException When a lookup or write fails
     */
    public function writeVisitInputs(int $fileId): ?int
    {
        return $this->visitInputs?->write($fileId);
    }

    /**
     * Writes a counted loss in the transaction of the journal file that carried it.
     *
     * The visit input guard is taken before the loss gets its number, so losses commit in the order
     * of their ids, a file that carries nothing else included: a pass of the visits that counted the
     * losses through one id never finds a lower one committed after it.
     *
     * @param string $nodeId Node whose file carried the count
     * @param string $reason Loss reason or loader skip value
     * @param int $events Events lost
     * @param int $fromTs First loss moment in milliseconds
     * @param int $toTs Last loss moment in milliseconds
     * @throws DatabaseException When the guard or the insert fails
     */
    public function insertLoss(string $nodeId, string $reason, int $events, int $fromTs, int $toTs): void
    {
        if ($this->visitInputs === null) {
            AnalyticsVisitInputBatch::lockGuard();
        } else {
            $this->visitInputs->holdGuard();
        }
        Database::sql(
            'INSERT INTO `hilos_analytics_loss` (`node_id`, `reason`, `event_count`, `from_ts`, `to_ts`)
             VALUES (?, ?, ?, ?, ?)',
            [$nodeId, $reason, $events, $fromTs, $toTs],
        );
    }

    /**
     * Opens a new exchange with every named node: a known node gets another key, a new one gets its row.
     *
     * All rows change together under the visit input guard, so a transaction that holds the guard
     * sees a settled set of nodes. What a node has proven and the file it misses stay as they were.
     *
     * @param array<array-key, string> $watchKeys Fresh key by node id
     * @throws HilosException When the guard, a row or the commit is refused; no key is changed then
     */
    public function openExchanges(array $watchKeys): void
    {
        Database::transactionStart(DatabaseConnectionDefaults::PRIMARY_INDEX);
        try {
            AnalyticsVisitInputBatch::lockGuard();
            foreach ($watchKeys as $nodeId => $watchKey) {
                Database::sql(
                    'INSERT INTO `' . self::TABLE_JOURNAL_PROGRESS . '` (`node_id`, `watch_key`) VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE `watch_key` = VALUES(`watch_key`)',
                    [(string)$nodeId, $watchKey],
                    index: DatabaseConnectionDefaults::PRIMARY_INDEX,
                );
            }
            Database::transactionCommit(DatabaseConnectionDefaults::PRIMARY_INDEX);
        } catch (HilosException $failure) {
            Database::transactionRollbackSilent(DatabaseConnectionDefaults::PRIMARY_INDEX);
            throw $failure;
        }
    }

    /**
     * Moves the proven moment of a node forward; whatever gives no right to that leaves the row as it is.
     *
     * The report must belong to the exchange the row names, the node must miss no file, and the
     * moment must be later than the proven one. A repeat and a late report therefore change nothing.
     *
     * @param string $nodeId Node whose journal reported
     * @param string $watchKey Key the report carries
     * @param int $throughTs Inclusive moment on the node's clock, in milliseconds
     * @param bool $quiet Whether the journal was empty at that moment
     * @param int $confirmedTs Moment the report was taken, in milliseconds
     * @throws DatabaseException When the update fails
     */
    public function confirmProgress(string $nodeId, string $watchKey, int $throughTs, bool $quiet, int $confirmedTs): void
    {
        Database::sql(
            'UPDATE `' . self::TABLE_JOURNAL_PROGRESS . '` SET `covered_through_ts` = ?, `confirmed_ts` = ?, `quiet` = ?
             WHERE `node_id` = ? AND `watch_key` = ? AND `gap_file` IS NULL
               AND (`covered_through_ts` IS NULL OR `covered_through_ts` < ?)',
            [$throughTs, $confirmedTs, $quiet ? 1 : 0, $nodeId, $watchKey, $throughTs],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        );
    }

    /**
     * @param string $nodeId Node of the exchange
     * @param string $watchKey Key of the exchange
     * @return bool Whether the database still names this exchange as the current one of the node
     * @throws DatabaseException When the lookup fails
     */
    public function isCurrentExchange(string $nodeId, string $watchKey): bool
    {
        return Database::sql(
            'SELECT `node_id` FROM `' . self::TABLE_JOURNAL_PROGRESS . '` WHERE `node_id` = ? AND `watch_key` = ?',
            [$nodeId, $watchKey],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->row() !== null;
    }

    /**
     * Stops the proven moment of a node before a file that vanished without a receipt; the first such file stays.
     *
     * @param string $nodeId Node whose file vanished
     * @param string $watchKey Key of the current exchange
     * @param string $fileName Exact name of the file
     * @return ?string File the moment stands before from now on, or null when the exchange is not the current one
     * @throws DatabaseException When the update or the lookup fails
     */
    public function recordGap(string $nodeId, string $watchKey, string $fileName): ?string
    {
        Database::sql(
            'UPDATE `' . self::TABLE_JOURNAL_PROGRESS . '` SET `gap_file` = ?
             WHERE `node_id` = ? AND `watch_key` = ? AND `gap_file` IS NULL',
            [$fileName, $nodeId, $watchKey],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        );

        return Database::sql(
            'SELECT `gap_file` FROM `' . self::TABLE_JOURNAL_PROGRESS . '` WHERE `node_id` = ? AND `watch_key` = ?',
            [$nodeId, $watchKey],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->row()['gap_file'] ?? null;
    }

    /**
     * Takes away the file a node missed once its receipt is proven; the proven moment itself does not move.
     *
     * @param string $nodeId Node whose file is accounted for
     * @param string $watchKey Key of the current exchange
     * @param string $fileName File with a receipt
     * @param ?string $nextFileName Another file of the node that is still missing, or null when none is
     * @throws DatabaseException When the update fails
     */
    public function settleGap(string $nodeId, string $watchKey, string $fileName, ?string $nextFileName): void
    {
        Database::sql(
            'UPDATE `' . self::TABLE_JOURNAL_PROGRESS . '` SET `gap_file` = ? WHERE `node_id` = ? AND `watch_key` = ? AND `gap_file` = ?',
            [$nextFileName, $nodeId, $watchKey, $fileName],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        );
    }

    /**
     * @param int $id Browser session of the immediately preceding write
     * @throws DatabaseException When the change count or guard is unavailable
     */
    private function markChangedSession(int $id): void
    {
        if (Database::affectedRows() > 0) {
            $this->visitInputs?->session($id);
        }
    }

    /**
     * Takes a second opening of a connection whose first one is already known.
     *
     * From the same source it only fills in a launch key the first one lacked and may raise the
     * presence. Another node or another launch under the same accept key is another socket, so
     * the row stays as it is.
     *
     * @param string $acceptKey WebSocket accept key
     * @param int $ts Moment of the opening, in milliseconds
     * @param ?string $nodeId Node whose master took the connection, or null when unknown
     * @param ?string $runKey Key of the master launch in hex, or null when unknown
     * @throws DatabaseException When the update fails
     */
    private function repeatWsOpening(string $acceptKey, int $ts, ?string $nodeId, ?string $runKey): void
    {
        Database::sql(
            'UPDATE `hilos_analytics_ws_connection`
             SET `run_key` = COALESCE(`run_key`, UNHEX(?)), `last_present_ts` = GREATEST(`last_present_ts`, ?)
             WHERE `accept_key` = ? AND `node_id` = ? AND COALESCE(`run_key` = UNHEX(?), TRUE)',
            [$runKey, $ts, $acceptKey, $nodeId, $runKey],
        );
        if (Database::affectedRows() > 0) {
            $this->visitInputs?->connection($acceptKey);
        }
    }

    /**
     * Buffers one page view until {@see self::flushFacts()}; a repeat is none.
     *
     * @param string $pageKey Page session key
     * @param AnalyticsPageView $view View the record stands for
     * @param ?array<string, mixed> $params Page route parameters viewed
     * @param int $ts Moment of the view, in milliseconds
     * @throws DatabaseException When the parameters cannot be written
     */
    private function addPageView(string $pageKey, AnalyticsPageView $view, ?array $params, int $ts): void
    {
        if ($view->pageViewKind === AnalyticsPageViewKind::Repeat) {
            return;
        }

        $this->pageViews[] = [
            $pageKey, $view->viewNo, $view->pageOpeningKey, $view->pageViewKind->value, $this->ensurePageParams($params, $ts), $ts,
        ];
        $this->unsettledPages[$pageKey] = true;
    }

    /**
     * Writes page views; a view already stored under its page and number stays as it is.
     *
     * @param non-empty-list<list<int|string|null>> $views Page key, number, opening key, kind, parameters id and moment of each view
     * @throws DatabaseException When the insert or the lookup of new views fails
     */
    private function insertPageViews(array $views): void
    {
        Database::sql(
            'INSERT INTO `hilos_analytics_page_view`
                (`page_key`, `view_no`, `page_opening_key`, `page_view_kind`, `page_params_id`, `created_ts`)
             VALUES ' . implode(', ', array_fill(0, count($views), '(UNHEX(?), ?, UNHEX(?), ?, ?, ?)')) . '
             ON DUPLICATE KEY UPDATE `id` = `id`',
            array_merge(...$views),
        );
        $inserted = Database::affectedRows();
        if ($this->visitInputs === null || $inserted === 0) {
            return;
        }

        if ($inserted === count($views)) {
            foreach ($views as [$pageKey]) {
                $this->visitInputs->page($pageKey);
            }
            return;
        }

        // A mixed portion can contain repeats on other sessions. Restrict the read to the
        // supplied pairs and the ids starting at the first new row, allowing gaps between ids.
        $params = [Database::lastInsertId()];
        foreach ($views as [$pageKey, $number]) {
            array_push($params, $pageKey, $number);
        }
        $newPages = Database::sql(
            'SELECT DISTINCT LOWER(HEX(`page_key`)) AS `page_key` FROM `hilos_analytics_page_view`
             WHERE `id` >= ? AND (`page_key`, `view_no`) IN (' . implode(', ', array_fill(0, count($views), '(UNHEX(?), ?)')) . ')',
            $params,
        )->rows();
        foreach ($newPages as $row) {
            $this->visitInputs->page($row['page_key']);
        }
    }

    /**
     * Gives the loaded pages the parameters of their stored view with the largest number, NULL included.
     *
     * A page without a view keeps the parameters it was opened with, and a view whose page is not loaded waits for it.
     *
     * @param non-empty-list<int|string> $pageKeys Page session keys
     * @throws DatabaseException When the lookup or update fails
     */
    private function settlePageParams(array $pageKeys): void
    {
        $changes = Database::sql(
            'SELECT p.`id`, LOWER(HEX(p.`session_key`)) AS `page_key`, v.`page_params_id`
             FROM `hilos_analytics_page_session` p
             JOIN (
                 SELECT `page_key`, MAX(`view_no`) AS `view_no` FROM `hilos_analytics_page_view`
                 WHERE `page_key` IN (' . implode(', ', array_fill(0, count($pageKeys), 'UNHEX(?)')) . ')
                 GROUP BY `page_key`
             ) latest ON latest.`page_key` = p.`session_key`
             JOIN `hilos_analytics_page_view` v ON v.`page_key` = latest.`page_key` AND v.`view_no` = latest.`view_no`
             WHERE NOT (p.`page_params_id` <=> v.`page_params_id`) FOR UPDATE',
            $pageKeys,
        )->rows();
        if ($changes === []) {
            return;
        }

        $cases = [];
        foreach ($changes as $row) {
            array_push($cases, $row['id'], $row['page_params_id']);
            $this->visitInputs?->page($row['page_key']);
        }
        Database::sql(
            'UPDATE `hilos_analytics_page_session` SET `page_params_id` = CASE `id`' . str_repeat(' WHEN ? THEN ?', count($changes)) . ' END
             WHERE `id` IN (' . implode(', ', array_fill(0, count($changes), '?')) . ')',
            [...$cases, ...array_column($changes, 'id')],
        );
    }

    /**
     * Keeps the later of the buffered moment and the given one.
     *
     * @param array<string, array<string, int>> $buffer Moments by node and key, updated in place
     * @param string $nodeId Node whose master saw the event
     * @param string $key Accept key or page session key
     * @param int $ts Moment of the event, in milliseconds
     */
    private function keepLatest(array &$buffer, string $nodeId, string $key, int $ts): void
    {
        $buffer[$nodeId][$key] = max($buffer[$nodeId][$key] ?? $ts, $ts);
    }

    /**
     * Writes the buffered presence in updates of at most {@see self::FACT_PORTION_ROWS} connections.
     *
     * Pages are resolved to their connections first, so a connection named both ways is raised once.
     * PHP turns a key of digits into an int, hence the casts.
     *
     * @param array<string, array<string, int>> $connections Latest moments by node and accept key
     * @param array<string, array<string, int>> $pages Latest moments by node and page session key
     * @throws DatabaseException When a lookup or an update fails
     */
    private function flushPresence(array $connections, array $pages): void
    {
        foreach ($pages as $nodeId => $moments) {
            foreach (array_chunk($moments, self::FACT_PORTION_ROWS, true) as $portion) {
                foreach ($this->findPageConnections(array_keys($portion)) as $pageKey => $acceptKey) {
                    $this->keepLatest($connections, (string)$nodeId, $acceptKey, $portion[$pageKey]);
                }
            }
        }

        foreach ($connections as $nodeId => $moments) {
            foreach (array_chunk($moments, self::FACT_PORTION_ROWS, true) as $portion) {
                $this->raisePresence((string)$nodeId, $portion);
            }
        }
    }

    /**
     * @param list<int|string> $pageKeys Page session keys
     * @return array<string, string> Accept key of the connection by page session key; a page not loaded is absent
     * @throws DatabaseException When the lookup fails
     */
    private function findPageConnections(array $pageKeys): array
    {
        Database::sql(
            'SELECT LOWER(HEX(p.`session_key`)) AS `page_key`, c.`accept_key`
             FROM `hilos_analytics_page_session` p
             JOIN `hilos_analytics_ws_connection` c ON c.`id` = p.`ws_connection_id`
             WHERE p.`session_key` IN (' . implode(', ', array_fill(0, count($pageKeys), 'UNHEX(?)')) . ')',
            $pageKeys,
        );

        return array_column(Database::rows(), 'accept_key', 'page_key');
    }

    /**
     * Raises `last_present_ts` of the connections whose opening this node proved; it never moves back.
     *
     * A connection opened elsewhere, or not proven to be opened at all, is left alone.
     *
     * @param string $nodeId Node whose master saw the events
     * @param array<int|string, int> $moments Latest moment by accept key
     * @throws DatabaseException When the lookup, update or guard fails
     */
    private function raisePresence(string $nodeId, array $moments): void
    {
        $acceptKeys = array_map(strval(...), array_keys($moments));
        $cases = [];
        foreach ($acceptKeys as $acceptKey) {
            array_push($cases, $acceptKey, $moments[$acceptKey]);
        }

        $latest = 'CASE `accept_key`' . str_repeat(' WHEN ? THEN ?', count($moments)) . ' END';
        $source = ' WHERE `node_id` = ? AND `accept_key` IN (' . implode(', ', array_fill(0, count($moments), '?')) . ')';
        if ($this->visitInputs !== null) {
            $changes = Database::sql(
                'SELECT `browser_session_id` FROM `hilos_analytics_ws_connection`' . $source . ' AND `last_present_ts` < ' . $latest . ' FOR UPDATE',
                [$nodeId, ...$acceptKeys, ...$cases],
            )->rows();
            if ($changes === []) {
                return;
            }
            foreach ($changes as $row) {
                if ($row['browser_session_id'] !== null) {
                    $this->visitInputs->session((int)$row['browser_session_id']);
                }
            }
        }

        Database::sql(
            'UPDATE `hilos_analytics_ws_connection`
             SET `last_present_ts` = GREATEST(`last_present_ts`, ' . $latest . ')' . $source,
            [...$cases, $nodeId, ...$acceptKeys],
        );
    }

    /**
     * Reads a session row by its key and caches what it found.
     *
     * @param string $table Session table
     * @param string $key Session key in hex
     * @param array<string, int> $cache Key-to-id cache of that table, updated in place
     * @return ?int Session id, or null when no row carries the key
     * @throws DatabaseException When the lookup fails
     */
    private function findSessionByKey(string $table, string $key, array &$cache): ?int
    {
        Database::sql(
            "SELECT `id` FROM `{$table}` WHERE `session_key` = UNHEX(?) LIMIT 1",
            [$key],
        );

        $id = Database::field('id');
        if ($id === null) {
            return null;
        }

        $cache[$key] = (int)$id;

        return (int)$id;
    }

    /**
     * @param string $acceptKey WebSocket accept key
     * @return ?int Connection row id, or null when no opening or attachment was loaded
     * @throws DatabaseException When the lookup fails
     */
    private function findWsConnection(string $acceptKey): ?int
    {
        if (isset($this->cache->wsConnections[$acceptKey])) {
            return $this->cache->wsConnections[$acceptKey]->id;
        }
        Database::sql('SELECT `id` FROM `hilos_analytics_ws_connection` WHERE `accept_key` = ? LIMIT 1', [$acceptKey]);
        $id = Database::field('id');
        return $id === null ? null : (int)$id;
    }

    /**
     * @param string $key Page session key
     * @return ?int Page session row id, or null when its opening was not loaded
     * @throws DatabaseException When the lookup fails
     */
    private function findPageSession(string $key): ?int
    {
        if (isset($this->cache->pageSessions[$key])) {
            return $this->cache->pageSessions[$key];
        }
        Database::sql('SELECT `id` FROM `hilos_analytics_page_session` WHERE `session_key` = UNHEX(?) LIMIT 1', [$key]);
        $id = Database::field('id');
        if ($id !== null) {
            $this->cache->pageSessions[$key] = (int)$id;
        }
        return $id === null ? null : (int)$id;
    }

    /**
     * Returns the browser session row of a token from the cache or the database.
     *
     * @param string $sessionToken Session token
     * @return ?BrowserSessionState Session state, or null when no row answers to the token
     * @throws DatabaseException When the lookup fails
     */
    private function loadBrowserSession(string $sessionToken): ?BrowserSessionState
    {
        if (isset($this->cache->browserSessions[$sessionToken])) {
            return $this->cache->browserSessions[$sessionToken];
        }

        Database::sql(
            'SELECT `id`, `current_user_agent_id`, `current_accept_language_id`
             FROM `hilos_analytics_browser_session`
             WHERE `session_token` = ?
             LIMIT 1',
            [$sessionToken],
        );

        $row = Database::row();
        if ($row === null) {
            return null;
        }

        $session = new BrowserSessionState(
            (int)$row['id'],
            isset($row['current_user_agent_id']) ? (int)$row['current_user_agent_id'] : null,
            isset($row['current_accept_language_id']) ? (int)$row['current_accept_language_id'] : null,
        );
        $this->cache->browserSessions[$sessionToken] = $session;

        return $session;
    }

    /**
     * Reads a session under its exact token, without interpreting a cached alias.
     *
     * @param string $token Browser session token
     * @return ?BrowserSessionState Session row, or null when absent
     * @throws DatabaseException When the lookup fails
     */
    private function loadBrowserSessionDirect(string $token): ?BrowserSessionState
    {
        Database::sql(
            'SELECT `id`, `current_user_agent_id`, `current_accept_language_id`
             FROM `hilos_analytics_browser_session` WHERE `session_token` = ? LIMIT 1',
            [$token],
        );
        $row = Database::row();
        return $row === null ? null : new BrowserSessionState(
            (int)$row['id'],
            isset($row['current_user_agent_id']) ? (int)$row['current_user_agent_id'] : null,
            isset($row['current_accept_language_id']) ? (int)$row['current_accept_language_id'] : null,
        );
    }

    /**
     * Follows token renames recorded by earlier files, even when their source session did not exist yet.
     *
     * @param string $token Browser session token
     * @return string Final token, or the original when the chain is invalid
     * @throws DatabaseException When an alias lookup fails
     */
    private function resolveBrowserSessionToken(string $token): string
    {
        $original = $token;
        $seen = [];
        for ($hop = 0; $hop <= self::MAX_TOKEN_ALIAS_HOPS; $hop++) {
            if (isset($seen[$token])) {
                Logger::warning('Analytics browser-session alias cycle');
                return $original;
            }
            $seen[$token] = true;
            Database::sql(
                'SELECT `new_token` FROM `hilos_analytics_browser_session_alias` WHERE `old_token` = ? LIMIT 1',
                [$token],
            );
            $next = Database::field('new_token');
            if ($next === null) {
                return $token;
            }
            if ($hop === self::MAX_TOKEN_ALIAS_HOPS) {
                Logger::warning('Analytics browser-session alias chain exceeded its limit');
                return $original;
            }
            $token = (string)$next;
        }

        return $original;
    }

    /**
     * Returns the dictionary id for a User-Agent value, inserting it on first use.
     *
     * @param ?string $value Raw User-Agent header; null/empty yields null
     * @param int $ts Moment of first use, in milliseconds
     * @return ?int Dictionary id, or null when empty
     * @throws DatabaseException When the dictionary cannot be written
     */
    private function ensureUserAgent(?string $value, int $ts): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->ensureHashedDictionaryValue('hilos_analytics_user_agent', 'value', $value, $this->cache->userAgentIds, $ts);
    }

    /**
     * Returns the dictionary id for an Accept-Language value, inserting it on first use.
     *
     * @param ?string $value Raw Accept-Language header; null/empty yields null
     * @param int $ts Moment of first use, in milliseconds
     * @return ?int Dictionary id, or null when empty
     * @throws DatabaseException When the dictionary cannot be written
     */
    private function ensureAcceptLanguage(?string $value, int $ts): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->ensureHashedDictionaryValue('hilos_analytics_accept_language', 'value', $value, $this->cache->acceptLanguageIds, $ts);
    }

    /**
     * Returns the dictionary id for a page name, inserting it on first use.
     *
     * @param string $pageName Page name
     * @param int $ts Moment of first use, in milliseconds
     * @return int Dictionary id
     * @throws DatabaseException When the dictionary cannot be written
     */
    private function ensurePage(string $pageName, int $ts): int
    {
        if (isset($this->cache->pageIds[$pageName])) {
            return $this->cache->pageIds[$pageName];
        }

        Database::sql(
            'INSERT IGNORE INTO `hilos_analytics_page` (`page_name`, `created_ts`) VALUES (?, ?)',
            [$pageName, $ts],
        );
        Database::sql(
            'SELECT `id` FROM `hilos_analytics_page` WHERE `page_name` = ? LIMIT 1',
            [$pageName],
        );

        $id = (int)Database::field('id');
        $this->cache->pageIds[$pageName] = $id;

        return $id;
    }

    /**
     * Returns the dictionary id for normalized page params, inserting it on first use.
     *
     * @param ?array<string, mixed> $params Page route params; null/empty yields null
     * @param int $ts Moment of first use, in milliseconds
     * @return ?int Dictionary id, or null when empty
     * @throws DatabaseException When the dictionary cannot be written
     */
    private function ensurePageParams(?array $params, int $ts): ?int
    {
        return $this->ensureJsonDictionaryValue($params, 'hilos_analytics_page_params', 'params_json', $this->cache->pageParamsIds, $ts);
    }

    /**
     * Returns the dictionary id for a normalized JSON payload, inserting it on first use.
     *
     * @param ?array<string, mixed> $payload Payload; null/empty yields null
     * @param int $ts Moment of first use, in milliseconds
     * @return ?int Dictionary id, or null when empty
     * @throws DatabaseException When the dictionary cannot be written
     */
    private function ensurePayloadJson(?array $payload, int $ts): ?int
    {
        return $this->ensureJsonDictionaryValue($payload, 'hilos_analytics_payload_json', 'payload_json', $this->cache->payloadIds, $ts);
    }

    /**
     * Returns the cached or inserted id for a name-keyed dictionary table.
     *
     * @param string $name Lookup name
     * @param string $table Dictionary table name
     * @param array<string, int> $cache By-name id cache, updated in place
     * @param int $ts Moment of first use, in milliseconds
     * @return int Dictionary id
     * @throws DatabaseException When the dictionary cannot be written
     */
    private function ensureNamedDictionaryValue(string $name, string $table, array &$cache, int $ts): int
    {
        if (isset($cache[$name])) {
            return $cache[$name];
        }

        Database::sql(
            "INSERT IGNORE INTO `{$table}` (`name`, `created_ts`) VALUES (?, ?)",
            [$name, $ts],
        );
        Database::sql(
            "SELECT `id` FROM `{$table}` WHERE `name` = ? LIMIT 1",
            [$name],
        );

        $id = (int)Database::field('id');
        $cache[$name] = $id;

        return $id;
    }

    /**
     * Returns the cached or inserted id for a SHA-1-deduplicated dictionary table.
     *
     * @param string $table Dictionary table name
     * @param string $valueColumn Column holding the raw value
     * @param string $value Raw value deduplicated by hash
     * @param array<string, int> $cache By-value id cache, updated in place
     * @param int $ts Moment of first use, in milliseconds
     * @return ?int Dictionary id, or null when the row cannot be read back
     * @throws DatabaseException When the dictionary cannot be written
     */
    private function ensureHashedDictionaryValue(string $table, string $valueColumn, string $value, array &$cache, int $ts): ?int
    {
        if (isset($cache[$value])) {
            return $cache[$value];
        }

        $hash = sha1($value);

        Database::sql(
            "INSERT IGNORE INTO `{$table}` (`sha1_hash`, `{$valueColumn}`, `created_ts`) VALUES (UNHEX(?), ?, ?)",
            [$hash, $value, $ts],
        );
        Database::sql(
            "SELECT `id` FROM `{$table}` WHERE `sha1_hash` = UNHEX(?) LIMIT 1",
            [$hash],
        );

        $id = Database::field('id');
        if ($id === null) {
            return null;
        }

        $cache[$value] = (int)$id;

        return (int)$id;
    }

    /**
     * Returns the cached or inserted id for a SHA-1-deduplicated JSON dictionary table.
     *
     * @param ?array<string, mixed> $value Value to normalize and store; null/empty yields null
     * @param string $table Dictionary table name
     * @param string $column Column holding the JSON text
     * @param array<string, int> $cache By-JSON id cache, updated in place
     * @param int $ts Moment of first use, in milliseconds
     * @return ?int Dictionary id, or null when empty or not encodable
     * @throws DatabaseException When the dictionary cannot be written
     */
    private function ensureJsonDictionaryValue(?array $value, string $table, string $column, array &$cache, int $ts): ?int
    {
        $json = $this->normalizeJson($value);
        if ($json === null) {
            return null;
        }

        return $this->ensureHashedDictionaryValue($table, $column, $json, $cache, $ts);
    }

    /**
     * Resolves any cause already loaded, with one lookup per key column for the portion.
     * An absent cause keeps its key and null number; its later insert fills that number.
     *
     * @param list<array<string, int|string|null>> $rows Fact rows of one table
     * @return list<array<string, int|string|null>> Rows with known cause numbers
     * @throws DatabaseException When a lookup fails
     */
    private function linkCauses(array $rows): array
    {
        foreach ([
            [self::COLUMN_USER_ACTION_KEY, self::COLUMN_USER_ACTION_ID, 'hilos_analytics_user_action', 'action_key'],
            [self::COLUMN_API_REQUEST_KEY, self::COLUMN_API_REQUEST_ID, 'hilos_analytics_api_request', 'request_key'],
        ] as [$causeKeyColumn, $causeIdColumn, $table, $sourceKeyColumn]) {
            $wanted = array_values(array_unique(array_filter(
                array_column($rows, $causeKeyColumn), static fn(?string $key): bool => $key !== null,
            )));
            if ($wanted === []) {
                continue;
            }
            Database::sql(
                "SELECT `id`, `{$sourceKeyColumn}` FROM `{$table}` WHERE `{$sourceKeyColumn}` IN ("
                . implode(', ', array_fill(0, count($wanted), '?')) . ')',
                $wanted,
            );
            $found = [];
            foreach (Database::rows() as $source) {
                $found[$source[$sourceKeyColumn]] = (int)$source['id'];
            }
            foreach ($rows as &$row) {
                $key = $row[$causeKeyColumn] ?? null;
                if ($key !== null && isset($found[$key])) {
                    $row[$causeIdColumn] = $found[$key];
                }
            }
            unset($row);
        }
        return $rows;
    }

    /**
     * Writes rows of one table in a single multi-row insert.
     *
     * @param string $table Target analytics table name
     * @param list<array<string, int|string|null>> $rows Column-keyed rows to insert
     * @throws DatabaseException When the insert fails
     */
    private function bulkInsert(string $table, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $columns = array_keys($rows[0]);
        $placeholders = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $valuesSql = implode(', ', array_fill(0, count($rows), $placeholders));

        $params = [];
        foreach ($rows as $row) {
            foreach ($columns as $column) {
                $params[] = $row[$column] ?? null;
            }
        }

        $quotedColumns = implode(', ', array_map(
            static fn(string $column): string => "`{$column}`",
            $columns,
        ));

        Database::sql(
            "INSERT INTO `{$table}` ({$quotedColumns}) VALUES {$valuesSql}",
            $params,
        );
    }

    /**
     * Parses an IP address into its IPv4 or IPv6 representation.
     *
     * @param string $ip IP address string; empty or invalid yields a null/null result
     * @return ParsedIp Parsed components (exactly one set for a valid address)
     */
    private function parseIp(string $ip): ParsedIp
    {
        if ($ip === '') {
            return new ParsedIp(null, null);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ipv4 = ip2long($ip);
            return new ParsedIp(
                $ipv4 === false ? null : (int)sprintf('%u', $ipv4),
                null,
            );
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $binary = inet_pton($ip);
            return new ParsedIp(
                null,
                $binary === false ? null : bin2hex($binary),
            );
        }

        return new ParsedIp(null, null);
    }

    /**
     * Normalizes an array to canonical JSON for stable hashing.
     *
     * Recursively sorts associative keys so equivalent payloads hash identically.
     *
     * @param ?array<string, mixed> $value Value to encode; null/empty yields null
     * @return ?string Canonical JSON, or null when empty or not encodable
     */
    private function normalizeJson(?array $value): ?string
    {
        if ($value === null || $value === []) {
            return null;
        }

        $json = json_encode(AnalyticsCanonicalMap::sorted($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $json === false ? null : $json;
    }
}
