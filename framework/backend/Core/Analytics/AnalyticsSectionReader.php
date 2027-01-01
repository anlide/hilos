<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Constants\HttpConstants;
use Hilos\Core\Analytics\DTO\AnalyticsBrowserEntryCommandData;
use Hilos\Core\Analytics\DTO\AnalyticsSessionlessRequestCommandData;
use Hilos\Core\Analytics\DTO\AnalyticsSettingChangesCommandData;
use Hilos\Core\Analytics\DTO\AnalyticsVisitCommandData;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\Table\TableWindowPlan;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Object\AnalyticsWindowSql;
use Hilos\Hilos;
use Hilos\HilosException;
use Throwable;

/** Exact overview aggregates and bounded detail windows over loaded analytics facts. */
final class AnalyticsSectionReader
{
    public const int MAX_PAGE_ROWS = 50;

    private const string IDENTITY_TYPE_USER_ID = 'user_id';

    private const string ACTION_MOMENT_SQL = 'a.`created_ts`';

    private const string ACTION_ID_SQL = 'a.`id`';

    private const string ACTION_SOURCE_SQL = 'FROM `hilos_analytics_user_action` a
             JOIN `hilos_analytics_ws_connection` w ON w.`id` = a.`ws_connection_id`
             JOIN `hilos_analytics_action_name` n ON n.`id` = a.`action_name_id`
             LEFT JOIN `hilos_analytics_page_session` ps ON ps.`id` = a.`page_session_id`
             LEFT JOIN `hilos_analytics_page` p ON p.`id` = ps.`page_id`
             WHERE w.`browser_session_id` = ?';

    private const string SESSION_MOMENT_SQL = 'b.`last_seen_ts`';

    private const string SESSION_ID_SQL = 'b.`id`';

    private const string PERSON_MOMENT_SQL = 'p.`last_seen_ts`';

    private const string PERSON_ID_SQL = 'p.`user_id`';

    private const int MAX_SAFE_USER_ID = AnalyticsVisitPerson::MAX_SAFE_USER_ID;

    private const int MAX_SAFE_SESSION_ID = 9007199254740991;

    private const int MAX_SAFE_COUNT = 9007199254740991;

    private const string SESSIONLESS_PATH_PREFIX = '/_hilos-test/analytics/';

    private const string SESSIONLESS_USER_AGENT = 'HilosTest/1.0';

    private const string SESSIONLESS_ACCEPT_LANGUAGE = 'en-US,en;q=0.8';

    /**
     * @param AnalyticsSessionlessRequestCommandData $probe Identifier and expected address digest of the test request
     * @return AnalyticsSessionlessRequestResult Outcome without any recorded client details
     * @throws Throwable When the analytics read fails
     */
    public function sessionlessRequestProbe(AnalyticsSessionlessRequestCommandData $probe): AnalyticsSessionlessRequestResult
    {
        $path = self::SESSIONLESS_PATH_PREFIX . $probe->probeId;
        $rows = Database::withoutReconnectRetries(
            static function () use ($path): array {
                Database::sql(
                    'SELECT r.`method`, r.`status_code`, r.`browser_session_id` IS NULL AS `sessionless`,
                            r.`ipv4`, r.`ipv6`, u.`value` AS `user_agent`, l.`value` AS `accept_language`
                     FROM `hilos_analytics_api_request` r
                     LEFT JOIN `hilos_analytics_user_agent` u ON u.`id` = r.`user_agent_id`
                     LEFT JOIN `hilos_analytics_accept_language` l ON l.`id` = r.`accept_language_id`
                     WHERE r.`path` = ? AND CAST(r.`path` AS BINARY) = CAST(? AS BINARY) LIMIT 2',
                    [$path, $path],
                );

                return Database::rows();
            },
            Database::getCurrentIndex(),
        );
        if ($rows === []) {
            return AnalyticsSessionlessRequestResult::ABSENT;
        }
        if (isset($rows[1])) {
            return AnalyticsSessionlessRequestResult::DUPLICATE;
        }

        $row = $rows[0];
        $ipv4 = $row['ipv4'];
        $ipv6 = $row['ipv6'];
        if (
            $row['method'] !== HttpConstants::METHOD_GET
            || (int)$row['status_code'] !== HttpConstants::HTTP_NOT_FOUND
            || !(bool)$row['sessionless']
            || $row['user_agent'] !== self::SESSIONLESS_USER_AGENT
            || $row['accept_language'] !== self::SESSIONLESS_ACCEPT_LANGUAGE
            || ($ipv4 === null) === ($ipv6 === null)
        ) {
            return AnalyticsSessionlessRequestResult::MISMATCH;
        }

        $address = $ipv4 === null ? $ipv6 : pack('N', (int)$ipv4);
        $digest = hash('sha256', $probe->probeId . "\x00" . $address);

        return $digest === $probe->expectedIpSha256 ? AnalyticsSessionlessRequestResult::MATCHED : AnalyticsSessionlessRequestResult::MISMATCH;
    }

    /**
     * @param AnalyticsSettingChangesCommandData $probe Exact key of the test setting to count
     * @return int Number of loaded changes for the key, including creates, updates and deletes
     * @throws Throwable When the read fails or its aggregate is invalid
     */
    public function settingChangeCount(AnalyticsSettingChangesCommandData $probe): int
    {
        $index = Database::getCurrentIndex();
        $row = Database::withoutReconnectRetries(
            static fn (): ?array => Database::sql(
                'SELECT COUNT(*) AS `change_count` FROM `hilos_analytics_setting_change`
                 WHERE `setting_key` = ? AND CAST(`setting_key` AS BINARY) = CAST(? AS BINARY)',
                [$probe->settingKey, $probe->settingKey],
                index: $index,
            )->row(),
            $index,
        );

        $count = $this->probeCount($row['change_count'] ?? null);
        if ($count === null) {
            throw new DatabaseRuntimeException('Analytics setting changes query returned an invalid aggregate');
        }

        return $count;
    }

    /**
     * @param AnalyticsVisitCommandData $probe Expected actions and generation threshold for the test visit probe
     * @return AnalyticsVisitProbeResult Proven visit coordinates or waiting state from one PRIMARY snapshot
     * @throws Throwable When the analytics context is absent, the publication failed, or reading fails
     */
    public function visitProbe(AnalyticsVisitCommandData $probe): AnalyticsVisitProbeResult
    {
        return new AnalyticsVisitPublicationReader()->readVisitProbe($probe);
    }

    /**
     * SCAFFOLD: visit pages will consume this lookup in HIL-2753–2755.
     *
     * @param int $visitNo Current visit number
     * @return AnalyticsVisitDetail Availability and any matching visit
     * @throws Throwable When the publication or browser lookup fails
     */
    public function visit(int $visitNo): AnalyticsVisitDetail
    {
        return new AnalyticsVisitPublicationReader()->readVisit($visitNo, self::visitBrowser(...));
    }

    /**
     * SCAFFOLD: the visit page and event table will consume this window in HIL-2753–2755.
     *
     * @internal
     * @param int $visitNo Current visit number
     * @param AnalyticsWindowOrder $order Source time and position, their reverse, or position alone
     * @param ?AnalyticsWindowAnchor $anchor Complete key in the chosen order, or null for an edge
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @param int $limit Requested rows, capped at MAX_PAGE_ROWS, with the table default for a nonpositive request
     * @param ?int $pageIndex Zero-based numbered page, or null for a window without a page number
     * @return AnalyticsVisitEventSnapshot Publication state, visit card, event window and its metadata
     * @throws InvalidArgumentException When a numbered page accompanies an anchor or a time anchor has no moment
     * @throws Throwable When the publication, visit or event window cannot be read
     */
    public function visitEventSnapshot(
        int $visitNo,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        ?int $pageIndex,
    ): AnalyticsVisitEventSnapshot {
        return new AnalyticsVisitPublicationReader()->readVisitEvents(
            $visitNo, $order, $anchor, $direction, $this->boundedLimit($limit) ?: TableConstants::DEFAULT_WINDOW_SIZE,
            $pageIndex, self::visitBrowser(...),
        );
    }

    /**
     * SCAFFOLD: the visits page and table will consume this window in HIL-2753–2754.
     *
     * @internal
     * @param AnalyticsPeriodFilter $filter Reader's calendar context and selected period
     * @param AnalyticsWindowOrder $order Last presence order, its reverse, or visit number order
     * @param ?AnalyticsWindowAnchor $anchor Complete key within the chosen period and order, or null for an edge
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @param int $limit Requested rows, capped at MAX_PAGE_ROWS, with the table default for a nonpositive request
     * @param ?int $pageIndex Zero-based numbered page, or null for a window without a page number
     * @param int $asOfTs Shared inclusive cutoff in epoch milliseconds
     * @return AnalyticsVisitListSnapshot Publication state, proven visits, totals and position
     * @throws ValidationException When the context starts after the cutoff
     * @throws InvalidArgumentException When a numbered page accompanies an anchor or a time anchor has no moment
     * @throws Throwable When the publication or window cannot be read
     */
    public function visitPeriodSnapshot(
        AnalyticsPeriodFilter $filter,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        ?int $pageIndex,
        int $asOfTs,
    ): AnalyticsVisitListSnapshot {
        return new AnalyticsVisitPublicationReader()->readPeriods(
            $filter, $order, $anchor, $direction, $this->boundedLimit($limit) ?: TableConstants::DEFAULT_WINDOW_SIZE,
            $pageIndex, $asOfTs, self::visitBrowsers(...),
        );
    }

    /**
     * SCAFFOLD: the People page and table will consume this window in HIL-2753 and HIL-2756.
     *
     * @internal
     * @param AnalyticsPeriodFilter $filter Reader's calendar context and selected period
     * @param AnalyticsWindowOrder $order Last presence order, its reverse, or account number order
     * @param ?AnalyticsWindowAnchor $anchor Complete key within the chosen period and order, or null for an edge
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @param int $limit Requested rows, capped at MAX_PAGE_ROWS, with the table default for a nonpositive request
     * @param ?int $pageIndex Zero-based numbered page, or null for a window without a page number
     * @param int $asOfTs Shared inclusive cutoff in epoch milliseconds
     * @return AnalyticsVisitPeopleSnapshot People and totals withheld together if any published actor set is incomplete
     * @throws ValidationException When the context starts after the cutoff
     * @throws InvalidArgumentException When a numbered page accompanies an anchor or a time anchor has no moment
     * @throws Throwable When the publication or window cannot be read
     */
    public function personVisitPeriodSnapshot(
        AnalyticsPeriodFilter $filter,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        ?int $pageIndex,
        int $asOfTs,
    ): AnalyticsVisitPeopleSnapshot {
        return new AnalyticsVisitPublicationReader()->readPeoplePeriods(
            $filter, $order, $anchor, $direction, $this->boundedLimit($limit) ?: TableConstants::DEFAULT_WINDOW_SIZE,
            $pageIndex, $asOfTs,
        );
    }

    /**
     * SCAFFOLD: the person visits table will consume this window in HIL-2757.
     *
     * @internal
     * @param int $userId Confirmed actor of the visits
     * @param AnalyticsWindowOrder $order Last presence order, its reverse, or visit number order
     * @param ?AnalyticsWindowAnchor $anchor Complete key in the chosen order, or null for an edge
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @param int $limit Requested rows, capped at MAX_PAGE_ROWS, with the table default for a nonpositive request
     * @param ?int $pageIndex Zero-based numbered page, or null for a window without a page number
     * @return AnalyticsPersonVisitSnapshot All-time visits and total withheld together if any published actor set is incomplete
     * @throws InvalidArgumentException When a numbered page accompanies an anchor or a time anchor has no moment
     * @throws Throwable When the publication or window cannot be read
     */
    public function personVisitSnapshot(
        int $userId,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        ?int $pageIndex,
    ): AnalyticsPersonVisitSnapshot {
        return new AnalyticsVisitPublicationReader()->readPersonVisits(
            $userId, $order, $anchor, $direction, $this->boundedLimit($limit) ?: TableConstants::DEFAULT_WINDOW_SIZE,
            $pageIndex, self::visitBrowsers(...),
        );
    }

    /**
     * SCAFFOLD: the person page will consume this history check in HIL-2753.
     *
     * @internal
     * @param int $userId Account number whose visits to check
     * @return AnalyticsPersonVisitHistory Publication state and a verdict only after checking every published actor set
     * @throws Throwable When the publication or evidence cannot be read
     */
    public function personVisitHistory(int $userId): AnalyticsPersonVisitHistory
    {
        return new AnalyticsVisitPublicationReader()->readPersonHistory($userId);
    }

    /**
     * @param int $browserSessionId Numeric analytics row key, never a browser token
     * @return ?AnalyticsSectionBrowserSession Null when the row has vanished or never existed
     * @throws HilosException When an analytics or account lookup fails
     */
    public function browserSession(int $browserSessionId): ?AnalyticsSectionBrowserSession
    {
        Database::sql(
            'SELECT b.`id`, b.`first_seen_ts`, b.`last_seen_ts`, u.`value` AS `user_agent`,
                    CASE WHEN b.`user_identity_type` = ? THEN b.`user_identity_value` END AS `user_id_value`
             FROM `hilos_analytics_browser_session` b
             LEFT JOIN `hilos_analytics_user_agent` u ON u.`id` = b.`current_user_agent_id`
             WHERE b.`id` = ? LIMIT 1',
            [self::IDENTITY_TYPE_USER_ID, $browserSessionId],
        );
        $row = Database::row();
        if ($row === null) {
            return null;
        }

        $counts = $this->actionCounts([(int)$row['id']]);
        $userId = null;
        if ($row['user_id_value'] !== null && ctype_digit((string)$row['user_id_value'])) {
            $parsed = filter_var((string)$row['user_id_value'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $userId = $parsed === false ? null : $parsed;
        }

        return $this->sessionFromRow($row, $counts, $userId, $this->userLabel($userId));
    }

    /**
     * SCAFFOLD: the browser-session actions table will consume these visit numbers in HIL-2758.
     *
     * @internal
     * @param int $browserSessionId Numeric analytics row key
     * @param AnalyticsWindowOrder $order Canonical source-time or row-number order
     * @param ?AnalyticsWindowAnchor $anchor Complete row key, or null for an edge
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @param int $limit Requested rows, capped at MAX_PAGE_ROWS, with the table default for a nonpositive request
     * @param ?int $pageIndex Zero-based numbered page, or null for an anchored or edge window
     * @return AnalyticsActionVisitSnapshot Session actions, bounded total, position and publication state
     * @throws InvalidArgumentException When a numbered page accompanies an anchor or a time anchor has no moment
     * @throws Throwable When the snapshot or a selection fails
     */
    public function actionVisitSnapshot(
        int $browserSessionId,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        ?int $pageIndex,
    ): AnalyticsActionVisitSnapshot {
        if ($anchor !== null && $pageIndex !== null) {
            throw new InvalidArgumentException('Analytics numbered page requires an edge');
        }
        if ($anchor !== null && $order !== AnalyticsWindowOrder::NUMBER && $anchor->moment === null) {
            throw new InvalidArgumentException('Analytics time anchor requires a source moment');
        }

        return new AnalyticsVisitPublicationReader()->readSessionActions(
            $browserSessionId,
            fn (AnalyticsVisitPublication $publication, ?int $snapshotId): AnalyticsActionVisitSnapshot =>
                $this->projectActionVisits($publication, $snapshotId, $browserSessionId, $order, $anchor, $direction, $limit, $pageIndex),
        );
    }

    /**
     * @param int $browserSessionId Numeric analytics row key
     * @param AnalyticsWindowOrder $order Canonical source-time or row-number order
     * @param ?AnalyticsWindowAnchor $anchor Complete row key, or an edge of the set
     * @param TableAnchorDirection $direction Side of the anchor in the chosen order
     * @param int $limit Requested number of rows, capped at MAX_PAGE_ROWS
     * @param int $skip Rows to skip from the chosen edge when there is no anchor
     * @return list<AnalyticsSectionAction> Actions in the chosen canonical order
     * @throws InvalidArgumentException When a skip accompanies an anchor or its required moment is missing
     * @throws HilosException When the analytics query fails
     */
    public function actionWindow(
        int $browserSessionId,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        int $skip = 0,
    ): array {
        return array_column($this->actionRows($browserSessionId, $order, $anchor, $direction, $limit, $skip), 'action');
    }

    /**
     * @param int $browserSessionId Numeric analytics row key
     * @param int $ceiling Exact-count ceiling; one extra row signals overflow
     * @return int Matching actions, at most ceiling plus one
     * @throws HilosException When the analytics count query fails
     */
    public function actionCount(int $browserSessionId, int $ceiling = TableConstants::COUNT_CEILING): int
    {
        return $this->boundedActionCount($browserSessionId, AnalyticsWindowOrder::NUMBER, null, $ceiling);
    }

    /**
     * @param int $browserSessionId Numeric analytics row key
     * @param AnalyticsWindowOrder $order Canonical source-time or row-number order
     * @param AnalyticsWindowAnchor $anchor Complete row key
     * @param int $ceiling Exact-count ceiling; one extra row signals overflow
     * @return int Actions preceding the anchor, at most ceiling plus one
     * @throws InvalidArgumentException When the anchor lacks its required source moment
     * @throws HilosException When the analytics count query fails
     */
    public function actionCountBefore(
        int $browserSessionId,
        AnalyticsWindowOrder $order,
        AnalyticsWindowAnchor $anchor,
        int $ceiling = TableConstants::COUNT_CEILING,
    ): int {
        return $this->boundedActionCount($browserSessionId, $order, $anchor, $ceiling);
    }

    /**
     * @param int $userId Last signed-in account number, not the actor of each action
     * @param AnalyticsWindowOrder $order Canonical last-seen or row-number order
     * @param ?AnalyticsWindowAnchor $anchor Complete row key, or an edge of the set
     * @param TableAnchorDirection $direction Side of the anchor in the chosen order
     * @param int $limit Requested number of rows, capped at MAX_PAGE_ROWS
     * @param int $skip Rows to skip from the chosen edge when there is no anchor
     * @return list<AnalyticsSectionBrowserSession> Sessions in the chosen canonical order
     * @throws InvalidArgumentException When a skip accompanies an anchor or its required moment is missing
     * @throws HilosException When an analytics or account lookup fails
     */
    public function browserSessionWindow(
        int $userId,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        int $skip = 0,
    ): array {
        if ($anchor !== null && $skip !== 0) {
            throw new InvalidArgumentException('Analytics skip requires an edge');
        }
        $params = [self::IDENTITY_TYPE_USER_ID, (string)$userId];
        $cursor = $this->anchorClause(self::SESSION_MOMENT_SQL, self::SESSION_ID_SQL, $order, $anchor, $direction, $params);
        $limit = $this->boundedLimit($limit);
        $skip = max(0, $skip);
        if ($limit === 0 || $skip > TableConstants::COUNT_CEILING) {
            return [];
        }
        $sqlOrder = $this->windowOrder(self::SESSION_MOMENT_SQL, self::SESSION_ID_SQL, $order, $direction);
        Database::sql(
            'SELECT b.`id`, b.`first_seen_ts`, b.`last_seen_ts`, u.`value` AS `user_agent`
             FROM `hilos_analytics_browser_session` b
             LEFT JOIN `hilos_analytics_user_agent` u ON u.`id` = b.`current_user_agent_id`
             WHERE b.`user_identity_type` = ? AND b.`user_identity_value` = ?' . $cursor . '
             ORDER BY ' . $sqlOrder . ' LIMIT ' . $limit . ' OFFSET ' . $skip,
            $params,
        );
        $rows = Database::rows();
        if ($rows === []) {
            return [];
        }

        $ids = array_map(static fn(array $row): int => (int)$row['id'], $rows);
        $counts = $this->actionCounts($ids);
        $label = $this->userLabel($userId);
        $sessions = [];
        foreach ($rows as $row) {
            $sessions[] = $this->sessionFromRow($row, $counts, $userId, $label);
        }

        return $direction === TableAnchorDirection::Before ? array_reverse($sessions) : $sessions;
    }

    /**
     * @param int $userId Last signed-in account number
     * @param int $ceiling Exact-count ceiling; one extra row signals overflow
     * @return int Matching sessions, at most ceiling plus one
     * @throws HilosException When the analytics count query fails
     */
    public function browserSessionCount(int $userId, int $ceiling = TableConstants::COUNT_CEILING): int
    {
        return $this->boundedBrowserSessionCount($userId, AnalyticsWindowOrder::NUMBER, null, $ceiling);
    }

    /**
     * @param AnalyticsBrowserEntryCommandData $probe Arrival keys and exact stored source fields to match
     * @return int Number of matching stored entries, possibly zero
     * @throws Throwable When the read fails, including a lost connection, or its aggregate is invalid
     */
    public function browserEntryMatchCount(AnalyticsBrowserEntryCommandData $probe): int
    {
        $entryKeys = array_values(array_unique($probe->entryKeys));
        $placeholders = implode(', ', array_fill(0, count($entryKeys), 'UNHEX(?)'));
        $index = Database::getCurrentIndex();
        $row = Database::withoutReconnectRetries(
            static fn (): ?array => Database::sql(
                'SELECT COUNT(*) AS `match_count` FROM `hilos_analytics_browser_entry`
                 WHERE `entry_key` IN (' . $placeholders . ')
                   AND CAST(`referrer_domain` AS BINARY) <=> CAST(? AS BINARY)
                   AND CAST(`utm_source` AS BINARY) <=> CAST(? AS BINARY)
                   AND CAST(`utm_medium` AS BINARY) <=> CAST(? AS BINARY)
                   AND CAST(`utm_campaign` AS BINARY) <=> CAST(? AS BINARY)
                   AND CAST(`utm_term` AS BINARY) <=> CAST(? AS BINARY)
                   AND CAST(`utm_content` AS BINARY) <=> CAST(? AS BINARY)',
                [
                    ...$entryKeys,
                    $probe->referrerDomain, $probe->utmSource, $probe->utmMedium, $probe->utmCampaign, $probe->utmTerm, $probe->utmContent,
                ],
                index: $index,
            )->row(),
            $index,
        );

        $count = $this->probeCount($row['match_count'] ?? null);
        if ($count === null || $count > count($entryKeys)) {
            throw new DatabaseRuntimeException('Analytics browser entry query returned an invalid aggregate');
        }

        return $count;
    }

    /**
     * Counts each session once per closed period, including guests and boundary touches.
     *
     * @param string $timeZone Captured reader zone
     * @param int $weekStartTs Validated week start in UTC epoch milliseconds
     * @param int $dayStartTs Validated day start in UTC epoch milliseconds
     * @param int $hourStartTs Validated hour start in UTC epoch milliseconds
     * @param int $asOfTs Common server upper bound in UTC epoch milliseconds
     * @return AnalyticsOverviewSnapshot Exact aggregates from one SQL read, without a table ceiling
     * @throws HilosException When the query fails or its counts cannot be represented exactly on the wire
     */
    public function overviewSnapshot(
        string $timeZone,
        int $weekStartTs,
        int $dayStartTs,
        int $hourStartTs,
        int $asOfTs,
    ): AnalyticsOverviewSnapshot {
        // TODO(owner, 2026-10-19): replace this raw-data SQL when the analytics reading model lands.
        Database::sql(
            'SELECT COUNT(*) AS `week_count`,
                    COALESCE(SUM(CASE WHEN `last_seen_ts` >= ? THEN 1 ELSE 0 END), 0) AS `day_count`,
                    COALESCE(SUM(CASE WHEN `last_seen_ts` >= ? THEN 1 ELSE 0 END), 0) AS `hour_count`
             FROM `hilos_analytics_browser_session`
             WHERE `first_seen_ts` <= ? AND `last_seen_ts` >= ?',
            [$dayStartTs, $hourStartTs, $asOfTs, $weekStartTs],
        );
        $row = Database::row();
        if ($row === null) {
            throw new DatabaseRuntimeException('Analytics overview query returned no aggregate row');
        }

        return new AnalyticsOverviewSnapshot(
            $timeZone, $weekStartTs, $dayStartTs, $hourStartTs, $asOfTs,
            $this->overviewCount($row['week_count']),
            $this->overviewCount($row['day_count']),
            $this->overviewCount($row['hour_count']),
        );
    }

    /**
     * @param int $userId Last signed-in account number
     * @param AnalyticsWindowOrder $order Canonical last-seen or row-number order
     * @param AnalyticsWindowAnchor $anchor Complete row key
     * @param int $ceiling Exact-count ceiling; one extra row signals overflow
     * @return int Sessions preceding the anchor, at most ceiling plus one
     * @throws InvalidArgumentException When the anchor lacks its required source moment
     * @throws HilosException When the analytics count query fails
     */
    public function browserSessionCountBefore(
        int $userId,
        AnalyticsWindowOrder $order,
        AnalyticsWindowAnchor $anchor,
        int $ceiling = TableConstants::COUNT_CEILING,
    ): int {
        return $this->boundedBrowserSessionCount($userId, $order, $anchor, $ceiling);
    }

    /**
     * Aggregates all matching sessions before applying the numeric account or last-seen anchor.
     * Each query reads the facts currently loaded; successive windows are not a repeatable snapshot.
     *
     * @param AnalyticsPeriodFilter $filter Validated calendar context and selected period
     * @param AnalyticsWindowOrder $order Canonical grouped last-seen or numeric account order
     * @param ?AnalyticsWindowAnchor $anchor Account number and, for time order, its grouped last-seen moment
     * @param TableAnchorDirection $direction Side of the anchor in the chosen order
     * @param int $limit Requested number of people, capped at MAX_PAGE_ROWS
     * @param int $skip People to skip from the chosen edge when there is no anchor
     * @param int $asOfTs Server upper bound in UTC epoch milliseconds
     * @return list<AnalyticsSectionPerson> Grouped people in canonical order, empty before context arrives
     * @throws InvalidArgumentException When a skip accompanies an anchor or its required moment is missing
     * @throws HilosException When the period is invalid, the query fails or a session count is unsafe
     */
    public function personWindow(
        AnalyticsPeriodFilter $filter,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        int $skip,
        int $asOfTs,
    ): array {
        $filter->validateAsOf($asOfTs);
        if ($anchor !== null && $skip !== 0) {
            throw new InvalidArgumentException('Analytics skip requires an edge');
        }
        $params = [];
        $groupedSql = $this->personSetSql($filter, $asOfTs, $params);
        $cursor = $this->anchorClause(self::PERSON_MOMENT_SQL, self::PERSON_ID_SQL, $order, $anchor, $direction, $params);
        $limit = $this->boundedLimit($limit);
        $skip = max(0, $skip);
        if (!$filter->hasContext() || $limit === 0 || $skip > TableConstants::COUNT_CEILING) {
            return [];
        }
        $sqlOrder = $this->windowOrder(self::PERSON_MOMENT_SQL, self::PERSON_ID_SQL, $order, $direction);
        Database::sql(
            'SELECT p.`user_id`, p.`session_count`, p.`last_seen_ts` FROM (' . $groupedSql . ') p
             WHERE 1' . $cursor . ' ORDER BY ' . $sqlOrder . ' LIMIT ' . $limit . ' OFFSET ' . $skip,
            $params,
        );

        $people = [];
        foreach (Database::rows() as $row) {
            $sessionCount = filter_var(
                $row['session_count'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::MAX_SAFE_COUNT]],
            );
            if ($sessionCount === false) {
                throw new DatabaseRuntimeException('Analytics session count is outside the exact integer range');
            }
            $people[] = new AnalyticsSectionPerson((int)$row['user_id'], $sessionCount, (int)$row['last_seen_ts']);
        }

        return $direction === TableAnchorDirection::Before ? array_reverse($people) : $people;
    }

    /**
     * @param AnalyticsPeriodFilter $filter Validated calendar context and selected period
     * @param int $asOfTs Server upper bound in UTC epoch milliseconds
     * @param int $ceiling Exact-count ceiling; one extra person signals overflow
     * @return int Matching people, at most ceiling plus one, zero before context arrives
     * @throws HilosException When the period is invalid or the grouped count query fails
     */
    public function personCount(AnalyticsPeriodFilter $filter, int $asOfTs, int $ceiling = TableConstants::COUNT_CEILING): int
    {
        return $this->boundedPersonCount($filter, AnalyticsWindowOrder::NUMBER, null, $asOfTs, $ceiling);
    }

    /**
     * @param AnalyticsPeriodFilter $filter Validated calendar context and selected period
     * @param AnalyticsWindowOrder $order Canonical grouped last-seen or numeric account order
     * @param AnalyticsWindowAnchor $anchor Account number and, for time order, its grouped last-seen moment
     * @param int $asOfTs Server upper bound in UTC epoch milliseconds
     * @param int $ceiling Exact-count ceiling; one extra person signals overflow
     * @return int People preceding the anchor, at most ceiling plus one, zero before context arrives
     * @throws InvalidArgumentException When the anchor lacks its required source moment
     * @throws HilosException When the period is invalid or the grouped count query fails
     */
    public function personCountBefore(
        AnalyticsPeriodFilter $filter,
        AnalyticsWindowOrder $order,
        AnalyticsWindowAnchor $anchor,
        int $asOfTs,
        int $ceiling = TableConstants::COUNT_CEILING,
    ): int {
        return $this->boundedPersonCount($filter, $order, $anchor, $asOfTs, $ceiling);
    }

    /**
     * Membership, total and position share one non-locking statement snapshot.
     * Account labels and action counts are enriched afterward for this window only.
     *
     * @param AnalyticsPeriodFilter $filter Validated calendar context and selected period
     * @param AnalyticsWindowOrder $order Canonical last-seen or row-number order
     * @param ?AnalyticsWindowAnchor $anchor Complete row key, or an edge of the set
     * @param TableAnchorDirection $direction Side of the anchor in the chosen order
     * @param int $limit Requested number of rows, capped at MAX_PAGE_ROWS
     * @param ?int $pageIndex Zero-based numbered page, or null for a keyset window
     * @param int $asOfTs Server upper bound in UTC epoch milliseconds
     * @return AnalyticsBrowserSessionListSnapshot One response, empty without SQL before context arrives
     * @throws InvalidArgumentException When a numbered page accompanies an anchor or a time anchor lacks its moment
     * @throws HilosException When the period is invalid or an analytics or mounted account read fails
     */
    public function browserSessionPeriodSnapshot(
        AnalyticsPeriodFilter $filter,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        ?int $pageIndex,
        int $asOfTs,
    ): AnalyticsBrowserSessionListSnapshot {
        $filter->validateAsOf($asOfTs);
        if ($anchor !== null && $pageIndex !== null) {
            throw new InvalidArgumentException('Analytics numbered page requires an edge');
        }
        $periodParams = [];
        $periodClause = $this->browserSessionPeriodWhereSql($filter, $asOfTs, $periodParams);
        $cursorParams = [];
        $cursor = $this->anchorClause(self::SESSION_MOMENT_SQL, self::SESSION_ID_SQL, $order, $anchor, $direction, $cursorParams);
        $limit = $this->boundedLimit($limit);
        if (!$filter->hasContext()) {
            return new AnalyticsBrowserSessionListSnapshot([], 0, true, 0);
        }
        $skip = $pageIndex === null ? 0 : max(0, $pageIndex) * $limit;
        $take = $skip > TableConstants::COUNT_CEILING ? 0 : $limit;
        $direction = $pageIndex === null ? $direction : TableAnchorDirection::After;
        $sqlOrder = $this->windowOrder(self::SESSION_MOMENT_SQL, self::SESSION_ID_SQL, $order, $direction);
        $probeLimit = TableConstants::COUNT_CEILING + 1;
        $boundarySql = 'SELECT 0 AS `boundary_count`';
        $boundaryParams = [];
        if ($anchor !== null) {
            // After excludes the whole prefix through the anchor; Before reads the prefix strictly before it.
            $prefix = $direction === TableAnchorDirection::After ? ' AND NOT (1' . $cursor . ')' : $cursor;
            $boundarySql = 'SELECT COUNT(*) AS `boundary_count` FROM
                (SELECT 1 FROM `hilos_analytics_browser_session` b
                 WHERE ' . $periodClause . $prefix . ' LIMIT ' . $probeLimit . ') capped_boundary';
            $boundaryParams = [...$periodParams, ...$cursorParams];
        }
        // A numbered page takes the same slice from the front; only the bounded offset changes.
        // TODO(owner, 2026-10-19): replace this raw-data SQL when the analytics reading model lands.
        Database::sql(
            'WITH session_total AS (
                SELECT COUNT(*) AS `total_count` FROM
                    (SELECT 1 FROM `hilos_analytics_browser_session` b
                     WHERE ' . $periodClause . ' LIMIT ' . $probeLimit . ') capped_total
             ), window_rows AS (
                SELECT b.`id`, b.`first_seen_ts`, b.`last_seen_ts`, u.`value` AS `user_agent`,
                       CASE WHEN b.`user_identity_type` = ? THEN b.`user_identity_value` END AS `user_id_value`
                FROM `hilos_analytics_browser_session` b
                LEFT JOIN `hilos_analytics_user_agent` u ON u.`id` = b.`current_user_agent_id`
                WHERE ' . $periodClause . $cursor . '
                ORDER BY ' . $sqlOrder . ' LIMIT ' . $take . ' OFFSET ' . ($take === 0 ? 0 : $skip) . '
             ), window_boundary AS (' . $boundarySql . ')
             SELECT t.`total_count`, p.`boundary_count`, b.*
             FROM session_total t CROSS JOIN window_boundary p
             LEFT JOIN window_rows b ON 1
             ORDER BY ' . $sqlOrder,
            [...$periodParams, self::IDENTITY_TYPE_USER_ID, ...$periodParams, ...$cursorParams, ...$boundaryParams],
        );
        $rows = Database::rows();
        $count = (int)$rows[0]['total_count'];
        $exact = $count <= TableConstants::COUNT_CEILING;
        $total = min($count, TableConstants::COUNT_CEILING);
        $boundaryCount = (int)$rows[0]['boundary_count'];
        $window = $rows[0]['id'] === null ? [] : $rows;
        $rowsBefore = null;
        if ($exact) {
            $rowsBefore = match (true) {
                $pageIndex !== null => $skip,
                $anchor === null && $direction === TableAnchorDirection::After => 0,
                $window === [] => $direction === TableAnchorDirection::Before ? 0 : $total,
                $direction === TableAnchorDirection::Before => ($anchor === null ? $total : $boundaryCount) - count($window),
                default => $boundaryCount,
            };
        }
        $sessions = $this->browserSessionPeriodRows($window);

        return new AnalyticsBrowserSessionListSnapshot(
            $direction === TableAnchorDirection::Before ? array_reverse($sessions) : $sessions,
            $total,
            $exact,
            $rowsBefore,
        );
    }

    /**
     * Reads the intersecting session set before applying the window boundary.
     * Successive requests read current facts rather than a repeatable snapshot.
     *
     * @param AnalyticsPeriodFilter $filter Validated calendar context and selected period
     * @param AnalyticsWindowOrder $order Canonical last-seen or row-number order
     * @param ?AnalyticsWindowAnchor $anchor Complete row key, or an edge of the set
     * @param TableAnchorDirection $direction Side of the anchor in the chosen order
     * @param int $limit Requested number of rows, capped at MAX_PAGE_ROWS
     * @param int $skip Rows to skip from the chosen edge when there is no anchor
     * @param int $asOfTs Server upper bound in UTC epoch milliseconds
     * @return list<AnalyticsSectionBrowserSession> Sessions in canonical order, empty before context arrives
     * @throws InvalidArgumentException When a skip accompanies an anchor or its required moment is missing
     * @throws HilosException When the period is invalid or an analytics or mounted account read fails
     */
    public function browserSessionPeriodWindow(
        AnalyticsPeriodFilter $filter,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        int $skip,
        int $asOfTs,
    ): array {
        $filter->validateAsOf($asOfTs);
        if ($anchor !== null && $skip !== 0) {
            throw new InvalidArgumentException('Analytics skip requires an edge');
        }
        $params = [self::IDENTITY_TYPE_USER_ID];
        $periodClause = $this->browserSessionPeriodWhereSql($filter, $asOfTs, $params);
        $cursor = $this->anchorClause(self::SESSION_MOMENT_SQL, self::SESSION_ID_SQL, $order, $anchor, $direction, $params);
        $limit = $this->boundedLimit($limit);
        $skip = max(0, $skip);
        if (!$filter->hasContext() || $limit === 0 || $skip > TableConstants::COUNT_CEILING) {
            return [];
        }
        $sqlOrder = $this->windowOrder(self::SESSION_MOMENT_SQL, self::SESSION_ID_SQL, $order, $direction);
        // TODO(owner, 2026-10-19): replace this raw-data SQL when the analytics reading model lands.
        Database::sql(
            'SELECT b.`id`, b.`first_seen_ts`, b.`last_seen_ts`, u.`value` AS `user_agent`,
                    CASE WHEN b.`user_identity_type` = ? THEN b.`user_identity_value` END AS `user_id_value`
             FROM `hilos_analytics_browser_session` b
             LEFT JOIN `hilos_analytics_user_agent` u ON u.`id` = b.`current_user_agent_id`
             WHERE ' . $periodClause . $cursor . '
             ORDER BY ' . $sqlOrder . ' LIMIT ' . $limit . ' OFFSET ' . $skip,
            $params,
        );
        $sessions = $this->browserSessionPeriodRows(Database::rows());

        return $direction === TableAnchorDirection::Before ? array_reverse($sessions) : $sessions;
    }

    /**
     * @param AnalyticsPeriodFilter $filter Validated calendar context and selected period
     * @param int $asOfTs Server upper bound in UTC epoch milliseconds
     * @param int $ceiling Exact-count ceiling; one extra row signals overflow
     * @return int Matching sessions, at most ceiling plus one, zero before context arrives
     * @throws HilosException When the period is invalid or the count query fails
     */
    public function browserSessionPeriodCount(
        AnalyticsPeriodFilter $filter,
        int $asOfTs,
        int $ceiling = TableConstants::COUNT_CEILING,
    ): int {
        return $this->boundedBrowserSessionPeriodCount($filter, AnalyticsWindowOrder::NUMBER, null, $asOfTs, $ceiling);
    }

    /**
     * @param AnalyticsPeriodFilter $filter Validated calendar context and selected period
     * @param AnalyticsWindowOrder $order Canonical last-seen or row-number order
     * @param AnalyticsWindowAnchor $anchor Complete row key
     * @param int $asOfTs Server upper bound in UTC epoch milliseconds
     * @param int $ceiling Exact-count ceiling; one extra row signals overflow
     * @return int Sessions preceding the anchor, at most ceiling plus one, zero before context arrives
     * @throws InvalidArgumentException When the anchor lacks its required source moment
     * @throws HilosException When the period is invalid or the count query fails
     */
    public function browserSessionPeriodCountBefore(
        AnalyticsPeriodFilter $filter,
        AnalyticsWindowOrder $order,
        AnalyticsWindowAnchor $anchor,
        int $asOfTs,
        int $ceiling = TableConstants::COUNT_CEILING,
    ): int {
        return $this->boundedBrowserSessionPeriodCount($filter, $order, $anchor, $asOfTs, $ceiling);
    }

    /**
     * @param AnalyticsPeriodFilter $filter Validated calendar context and selected period
     * @param AnalyticsWindowOrder $order Canonical window order
     * @param ?AnalyticsWindowAnchor $anchor Key to count before, or null for the whole set
     * @param int $asOfTs Server upper bound in UTC epoch milliseconds
     * @param int $ceiling Exact-count ceiling
     * @return int Matching sessions, capped at ceiling plus one
     * @throws InvalidArgumentException When the anchor lacks its required source moment
     * @throws HilosException When the period is invalid or the count query fails
     */
    private function boundedBrowserSessionPeriodCount(
        AnalyticsPeriodFilter $filter,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        int $asOfTs,
        int $ceiling,
    ): int {
        $filter->validateAsOf($asOfTs);
        $params = [];
        $periodClause = $this->browserSessionPeriodWhereSql($filter, $asOfTs, $params);
        $cursor = $this->anchorClause(
            self::SESSION_MOMENT_SQL, self::SESSION_ID_SQL, $order, $anchor, TableAnchorDirection::Before, $params,
        );
        if (!$filter->hasContext()) {
            return 0;
        }
        $limit = max(0, min($ceiling, TableConstants::COUNT_CEILING)) + 1;
        // TODO(owner, 2026-10-19): replace this raw-data SQL when the analytics reading model lands.
        Database::sql(
            'SELECT COUNT(*) AS `total_count` FROM (SELECT 1 FROM `hilos_analytics_browser_session` b
             WHERE ' . $periodClause . $cursor . ' LIMIT ' . $limit . ') capped',
            $params,
        );

        return (int)Database::field('total_count');
    }

    /**
     * @param AnalyticsPeriodFilter $filter Validated calendar context and selected period
     * @param int $asOfTs Server upper bound in UTC epoch milliseconds
     * @param list<mixed> $params SQL parameters extended by the period selection
     * @return string Closed-interval predicate, without an anchor or limit
     */
    private function browserSessionPeriodWhereSql(AnalyticsPeriodFilter $filter, int $asOfTs, array &$params): string
    {
        $params[] = $asOfTs;
        $periodClause = 'b.`first_seen_ts` <= ?';
        if ($filter->startTs() !== null) {
            $periodClause .= ' AND b.`last_seen_ts` >= ?';
            $params[] = $filter->startTs();
        }
        return $periodClause;
    }

    /**
     * @param AnalyticsPeriodFilter $filter Validated calendar context and selected period
     * @param AnalyticsWindowOrder $order Canonical grouped window order
     * @param ?AnalyticsWindowAnchor $anchor Key to count before, or null for the whole set
     * @param int $asOfTs Server upper bound in UTC epoch milliseconds
     * @param int $ceiling Exact-count ceiling
     * @return int Matching groups, capped at ceiling plus one
     * @throws InvalidArgumentException When the anchor lacks its required source moment
     * @throws HilosException When the period is invalid or the grouped count query fails
     */
    private function boundedPersonCount(
        AnalyticsPeriodFilter $filter,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        int $asOfTs,
        int $ceiling,
    ): int {
        $filter->validateAsOf($asOfTs);
        $params = [];
        $groupedSql = $this->personSetSql($filter, $asOfTs, $params);
        $cursor = $this->anchorClause(
            self::PERSON_MOMENT_SQL, self::PERSON_ID_SQL, $order, $anchor, TableAnchorDirection::Before, $params,
        );
        if (!$filter->hasContext()) {
            return 0;
        }
        $limit = max(0, min($ceiling, TableConstants::COUNT_CEILING)) + 1;
        Database::sql(
            'SELECT COUNT(*) AS `total_count` FROM (SELECT 1 FROM (' . $groupedSql . ') p
             WHERE 1' . $cursor . ' LIMIT ' . $limit . ') capped',
            $params,
        );

        return (int)Database::field('total_count');
    }

    /**
     * @param AnalyticsPeriodFilter $filter Validated calendar context and selected period
     * @param int $asOfTs Server upper bound in UTC epoch milliseconds
     * @param list<mixed> $params SQL parameters extended by the period selection
     * @return string Grouped SQL set without a window limit or anchor predicate
     */
    private function personSetSql(AnalyticsPeriodFilter $filter, int $asOfTs, array &$params): string
    {
        array_push($params, self::IDENTITY_TYPE_USER_ID, self::MAX_SAFE_USER_ID, $asOfTs);
        $periodClause = '';
        if ($filter->startTs() !== null) {
            $periodClause = ' AND b.`last_seen_ts` >= ?';
            $params[] = $filter->startTs();
        }

        // TODO(owner, 2026-10-19): replace this raw-data SQL when the analytics reading model lands.
        return 'SELECT CAST(b.`user_identity_value` AS UNSIGNED) AS `user_id`,
                       COUNT(*) AS `session_count`, MAX(b.`last_seen_ts`) AS `last_seen_ts`
                FROM `hilos_analytics_browser_session` b
                WHERE b.`user_identity_type` = ? AND b.`user_identity_value` NOT REGEXP \'[^0-9]\'
                  AND CAST(b.`user_identity_value` AS UNSIGNED) BETWEEN 1 AND ?
                  AND b.`first_seen_ts` <= ?' . $periodClause . '
                GROUP BY `user_id`';
    }

    /**
     * @param mixed $value SQL aggregate from a count probe
     * @return ?int Nonnegative count or null for an invalid aggregate
     */
    private function probeCount(mixed $value): ?int
    {
        if (is_string($value) && (string)(int)$value === $value) {
            $value = (int)$value;
        }

        return is_int($value) && $value >= 0 ? $value : null;
    }

    /**
     * @param mixed $value SQL aggregate at the storage boundary
     * @return int Exact nonnegative JavaScript-safe count
     * @throws DatabaseRuntimeException When the aggregate exceeds the wire's exact integer range
     */
    private function overviewCount(mixed $value): int
    {
        $count = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::MAX_SAFE_COUNT]]);
        if ($count === false) {
            throw new DatabaseRuntimeException('Analytics overview count is outside the exact integer range');
        }

        return $count;
    }

    /**
     * @param list<int> $browserSessionIds IDs of the selected window only
     * @return array<int, int> Number of attached actions by session ID
     * @throws HilosException When the count query fails
     */
    private function actionCounts(array $browserSessionIds): array
    {
        $placeholders = implode(', ', array_fill(0, count($browserSessionIds), '?'));
        Database::sql(
            'SELECT w.`browser_session_id`, COUNT(a.`id`) AS `action_count`
             FROM `hilos_analytics_ws_connection` w
             JOIN `hilos_analytics_user_action` a ON a.`ws_connection_id` = w.`id`
             WHERE w.`browser_session_id` IN (' . $placeholders . ')
             GROUP BY w.`browser_session_id`',
            $browserSessionIds,
        );

        $counts = [];
        foreach (Database::rows() as $row) {
            $counts[(int)$row['browser_session_id']] = (int)$row['action_count'];
        }

        return $counts;
    }

    /**
     * @param list<array<string, mixed>> $rows Raw session rows from the selected window only
     * @return list<AnalyticsSectionBrowserSession> Validated sessions in SQL order
     * @throws HilosException When a session number is unsafe or action counts or mounted account reads fail
     */
    private function browserSessionPeriodRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $counts = $this->actionCounts(array_map(static fn(array $row): int => (int)$row['id'], $rows));
        $sessions = [];
        foreach ($rows as $row) {
            if (filter_var($row['id'], FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => self::MAX_SAFE_SESSION_ID],
            ]) === false) {
                throw new DatabaseRuntimeException('Analytics session number is outside the positive safe integer range');
            }
            $userId = null;
            if ($row['user_id_value'] !== null && ctype_digit((string)$row['user_id_value'])) {
                $parsed = filter_var(ltrim((string)$row['user_id_value'], '0'), FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 1, 'max_range' => self::MAX_SAFE_USER_ID],
                ]);
                $userId = $parsed === false ? null : $parsed;
            }
            $label = $userId === null ? null : (isset(Hilos::$db->users[$userId])
                ? Hilos::$db->users[$userId]->name : 'Deleted user #' . $userId);
            $sessions[] = $this->sessionFromRow($row, $counts, $userId, $label);
        }

        return $sessions;
    }

    /**
     * @param array<string, mixed> $row Raw session columns selected by this reader
     * @param array<int, int> $counts Action counts for the selected window
     * @param ?int $userId Last signed-in account number
     * @param ?string $label Current name or deleted-account label
     * @return AnalyticsSectionBrowserSession Typed session summary
     */
    private function sessionFromRow(array $row, array $counts, ?int $userId, ?string $label): AnalyticsSectionBrowserSession
    {
        $id = (int)$row['id'];

        return new AnalyticsSectionBrowserSession(
            $id,
            (int)$row['first_seen_ts'],
            (int)$row['last_seen_ts'],
            $row['user_agent'] === null ? null : AnalyticsBrowserLabel::fromUserAgent((string)$row['user_agent']),
            $userId,
            $label,
            $counts[$id] ?? 0,
        );
    }

    /**
     * @param ?int $userId Last signed-in account number
     * @return ?string Current name, deleted-account label, or null for a guest
     * @throws HilosException When the fresh account lookup fails
     */
    private function userLabel(?int $userId): ?string
    {
        if ($userId === null) {
            return null;
        }

        Database::sql('SELECT `name` FROM `hilos_user` WHERE `id` = ? LIMIT 1', [$userId]);
        $row = Database::row();

        return $row === null ? 'Deleted user #' . $userId : (string)$row['name'];
    }

    /**
     * @param string $momentColumn Trusted SQL source-moment column
     * @param string $idColumn Trusted SQL row-number column
     * @param AnalyticsWindowOrder $order Canonical window order
     * @param ?AnalyticsWindowAnchor $anchor Complete row key, or null for an edge
     * @param TableAnchorDirection $direction Side of the key in canonical order
     * @param list<mixed> $params Raw SQL parameters extended by this predicate
     * @return string SQL predicate including leading AND, empty at an edge
     * @throws InvalidArgumentException When the anchor lacks its required source moment
     */
    private function anchorClause(
        string $momentColumn,
        string $idColumn,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        array &$params,
    ): string {
        return AnalyticsWindowSql::anchorClause($momentColumn, $idColumn, $order, $anchor, $direction, $params);
    }

    /**
     * @param string $momentColumn Trusted SQL source-moment column
     * @param string $idColumn Trusted SQL row-number column
     * @param AnalyticsWindowOrder $order Canonical window order
     * @param TableAnchorDirection $direction Side the window is taken from
     * @return string SQL order, inverted when the window is taken before its anchor
     */
    private function windowOrder(
        string $momentColumn,
        string $idColumn,
        AnalyticsWindowOrder $order,
        TableAnchorDirection $direction,
    ): string {
        return AnalyticsWindowSql::orderBy($momentColumn, $idColumn, $order, $direction);
    }

    /**
     * @param int $browserSessionId Numeric analytics row key
     * @param AnalyticsWindowOrder $order Canonical source-time or row-number order
     * @param ?AnalyticsWindowAnchor $anchor Complete row key, or null for an edge
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @param int $limit Requested number of rows
     * @param int $skip Rows to skip from the edge
     * @param ?int $index Connection used by the caller, or null for the current connection
     * @return list<array{action: AnalyticsSectionAction, key: ?string}> Ordered actions with their internal keys
     * @throws InvalidArgumentException When a skip accompanies an anchor or its required moment is missing
     * @throws HilosException When the selection fails
     */
    private function actionRows(
        int $browserSessionId,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        int $skip,
        ?int $index = null,
    ): array {
        if ($anchor !== null && $skip !== 0) {
            throw new InvalidArgumentException('Analytics skip requires an edge');
        }
        $params = [$browserSessionId];
        $cursor = $this->anchorClause(self::ACTION_MOMENT_SQL, self::ACTION_ID_SQL, $order, $anchor, $direction, $params);
        $limit = $this->boundedLimit($limit);
        $skip = max(0, $skip);
        if ($limit === 0 || $skip > TableConstants::COUNT_CEILING) {
            return [];
        }
        $sqlOrder = $this->windowOrder(self::ACTION_MOMENT_SQL, self::ACTION_ID_SQL, $order, $direction);
        $rows = Database::sql(
            'SELECT a.`id`, a.`created_ts`, p.`page_name`, n.`name` AS `action_name`, LOWER(HEX(a.`action_key`)) AS `action_key` '
                . self::ACTION_SOURCE_SQL . $cursor . ' ORDER BY ' . $sqlOrder . ' LIMIT ' . $limit . ' OFFSET ' . $skip,
            $params,
            index: $index,
        )->rows();

        $actions = [];
        foreach ($rows as $row) {
            $actions[] = [
                'action' => new AnalyticsSectionAction(
                    (int)$row['id'],
                    (int)$row['created_ts'],
                    $row['page_name'] === null ? null : (string)$row['page_name'],
                    (string)$row['action_name'],
                ),
                'key' => $row['action_key'],
            ];
        }

        return $direction === TableAnchorDirection::Before ? array_reverse($actions) : $actions;
    }

    /**
     * @param AnalyticsVisitPublication $publication Availability of visit evidence for this session
     * @param ?int $snapshotId Session version available for action links
     * @param int $browserSessionId Numeric analytics row key
     * @param AnalyticsWindowOrder $order Canonical source-time or row-number order
     * @param ?AnalyticsWindowAnchor $anchor Complete row key, or null for an edge
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @param int $limit Requested rows before applying the table bounds
     * @param ?int $pageIndex Zero-based numbered page, or null for an anchored or edge window
     * @return AnalyticsActionVisitSnapshot Window and totals from the caller's PRIMARY snapshot
     * @throws HilosException When the selection fails
     */
    private function projectActionVisits(
        AnalyticsVisitPublication $publication,
        ?int $snapshotId,
        int $browserSessionId,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        ?int $pageIndex,
    ): AnalyticsActionVisitSnapshot {
        $limit = $this->boundedLimit($limit) ?: TableConstants::DEFAULT_WINDOW_SIZE;
        $count = $this->boundedActionCount(
            $browserSessionId, $order, null, TableConstants::COUNT_CEILING, DatabaseConnectionDefaults::PRIMARY_INDEX,
        );
        $total = new AnalyticsVisitCount(min($count, TableConstants::COUNT_CEILING), $count <= TableConstants::COUNT_CEILING);
        $take = $limit;
        $skip = 0;
        if ($pageIndex !== null) {
            if (!$total->totalExact) {
                return new AnalyticsActionVisitSnapshot($publication, [], $total);
            }
            $pageIndex = max(0, $pageIndex);
            $page = $pageIndex <= intdiv($count, $limit) ? TableWindowPlan::numberedSlice($pageIndex, $limit, $count, true) : null;
            if ($page === null) {
                return new AnalyticsActionVisitSnapshot($publication, [], $total, $count);
            }
            ['direction' => $direction, 'take' => $take, 'skip' => $skip] = $page;
        }

        $rows = $this->actionRows($browserSessionId, $order, $anchor, $direction, $take, $skip, DatabaseConnectionDefaults::PRIMARY_INDEX);
        $numbers = $snapshotId === null ? [] : Hilos::$db->analyticsVisitEvents->visitNumbers(
            $snapshotId, ...array_filter(array_column($rows, 'key'), static fn (?string $key): bool => $key !== null),
        );
        $actions = [];
        foreach ($rows as ['action' => $action, 'key' => $key]) {
            $actions[] = new AnalyticsActionVisit($action, $key === null ? null : ($numbers[$key] ?? null));
        }

        $rowsBefore = null;
        if ($total->totalExact) {
            $rowsBefore = match (true) {
                $pageIndex !== null => $pageIndex * $limit,
                $anchor === null && $direction === TableAnchorDirection::After => 0,
                $actions === [] => $direction === TableAnchorDirection::Before ? 0 : $count,
                default => $this->boundedActionCount(
                    $browserSessionId, $order, new AnalyticsWindowAnchor($rows[0]['action']->createdTs, $rows[0]['action']->id),
                    TableConstants::COUNT_CEILING, DatabaseConnectionDefaults::PRIMARY_INDEX,
                ),
            };
        }
        return new AnalyticsActionVisitSnapshot($publication, $actions, $total, $rowsBefore);
    }

    /**
     * @param int $browserSessionId Numeric analytics row key
     * @param AnalyticsWindowOrder $order Canonical window order
     * @param ?AnalyticsWindowAnchor $anchor Key to count before, or null for the whole set
     * @param int $ceiling Exact-count ceiling
     * @param ?int $index Connection used by the caller, or null for the current connection
     * @return int Matching actions, capped at ceiling plus one
     * @throws InvalidArgumentException When the anchor lacks its required source moment
     * @throws HilosException When the analytics count query fails
     */
    private function boundedActionCount(
        int $browserSessionId,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        int $ceiling,
        ?int $index = null,
    ): int {
        $params = [$browserSessionId];
        $cursor = $this->anchorClause(
            self::ACTION_MOMENT_SQL, self::ACTION_ID_SQL, $order, $anchor, TableAnchorDirection::Before, $params,
        );
        $limit = max(0, min($ceiling, TableConstants::COUNT_CEILING)) + 1;
        return (int)Database::sql(
            'SELECT COUNT(*) AS `total_count` FROM (SELECT 1 ' . self::ACTION_SOURCE_SQL . $cursor . ' LIMIT ' . $limit . ') capped',
            $params,
            index: $index,
        )->field('total_count');
    }

    /**
     * @param int $userId Last signed-in account number
     * @param AnalyticsWindowOrder $order Canonical window order
     * @param ?AnalyticsWindowAnchor $anchor Key to count before, or null for the whole set
     * @param int $ceiling Exact-count ceiling
     * @return int Matching sessions, capped at ceiling plus one
     * @throws InvalidArgumentException When the anchor lacks its required source moment
     * @throws HilosException When the analytics count query fails
     */
    private function boundedBrowserSessionCount(
        int $userId,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        int $ceiling,
    ): int {
        $params = [self::IDENTITY_TYPE_USER_ID, (string)$userId];
        $cursor = $this->anchorClause(
            self::SESSION_MOMENT_SQL, self::SESSION_ID_SQL, $order, $anchor, TableAnchorDirection::Before, $params,
        );
        $limit = max(0, min($ceiling, TableConstants::COUNT_CEILING)) + 1;
        Database::sql(
            'SELECT COUNT(*) AS `total_count` FROM (SELECT 1 FROM `hilos_analytics_browser_session` b
             WHERE b.`user_identity_type` = ? AND b.`user_identity_value` = ?' . $cursor . ' LIMIT ' . $limit . ') capped',
            $params,
        );

        return (int)Database::field('total_count');
    }

    /**
     * @param int $browserSessionId Session of the selected visit in the PRIMARY snapshot
     * @return ?array{browser: ?string} Recognized label for an existing session, or null for a missing session
     * @throws HilosException When the raw analytics read fails
     */
    private static function visitBrowser(int $browserSessionId): ?array
    {
        $labels = self::visitBrowsers([$browserSessionId]);
        return array_key_exists($browserSessionId, $labels) ? ['browser' => $labels[$browserSessionId]] : null;
    }

    /**
     * @param list<int> $browserSessionIds Sessions of the selected visits in the PRIMARY snapshot
     * @return array<int, ?string> Recognized labels by existing session id, with null labels for unknown browsers
     * @throws HilosException When the raw analytics read fails
     */
    private static function visitBrowsers(array $browserSessionIds): array
    {
        if ($browserSessionIds === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($browserSessionIds), '?'));
        $rows = Database::sql(
            'SELECT b.id, u.value AS user_agent
             FROM hilos_analytics_browser_session b
             LEFT JOIN hilos_analytics_user_agent u ON u.id = b.current_user_agent_id
             WHERE b.id IN (' . $placeholders . ')',
            $browserSessionIds,
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->rows();
        $labels = [];
        foreach ($rows as $row) {
            $labels[(int)$row['id']] = $row['user_agent'] === null ? null : AnalyticsBrowserLabel::recognizedFromUserAgent($row['user_agent']);
        }
        return $labels;
    }

    /**
     * @param int $requestedRows Requested number of rows
     * @return int Non-negative server-capped number of rows
     */
    private function boundedLimit(int $requestedRows): int
    {
        return max(0, min($requestedRows, self::MAX_PAGE_ROWS));
    }
}
