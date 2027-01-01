<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Closure;
use Generator;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use WeakMap;

/**
 * Read each session's timeline inputs and the group's participant traces in bounded portions.
 * The caller keeps the same primary snapshot open through the last portion.
 */
final class AnalyticsVisitFactReader
{
    public const int MAX_PAGE_ROWS = 500;

    /** @param ?WeakMap<AnalyticsVisitFact, array{id: int, opened: int}> $actorSources Proven connections for attempts in this reading */
    public function __construct(private readonly ?WeakMap $actorSources = null)
    {
    }

    /**
     * Includes identity boundaries before the first opening and between connections.
     *
     * @param int $browserSessionId Row number of the resolved browser session
     * @param int $afterId Last boundary row from the previous portion, or 0
     * @param int $limit Requested portion size, clamped to 1 through MAX_PAGE_ROWS
     * @return AnalyticsVisitFactPage Boundary facts in cursor order
     * @throws DatabaseException When the query fails
     * @throws InvalidArgumentException When a selected kind is not a visit boundary
     */
    public function boundaries(int $browserSessionId, int $afterId = 0, int $limit = self::MAX_PAGE_ROWS): AnalyticsVisitFactPage
    {
        $rows = Database::sql(
            'SELECT `id`, `created_ts`, `event_kind`, `session_id`, `user_id`, `subject_user_id`
             FROM `hilos_analytics_person_event`
             WHERE `browser_session_id` = ? AND `id` > ? AND `event_kind` IN (?, ?, ?, ?)
             ORDER BY `id` LIMIT ' . max(1, min($limit, self::MAX_PAGE_ROWS)),
            [
                $browserSessionId,
                $afterId,
                AnalyticsVisitEventKind::SignIn->value,
                AnalyticsVisitEventKind::SignOut->value,
                AnalyticsVisitEventKind::TakeoverStart->value,
                AnalyticsVisitEventKind::TakeoverStop->value,
            ],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->rows();

        return $this->page($rows, static fn (array $row): AnalyticsVisitFact => AnalyticsVisitFact::boundary(
            $browserSessionId,
            (int)$row['created_ts'],
            AnalyticsVisitEventKind::from($row['event_kind']),
            $row['session_id'] === null ? null : (int)$row['session_id'],
            (int)$row['user_id'],
            $row['subject_user_id'] === null ? null : (int)$row['subject_user_id'],
        ));
    }

    /**
     * Reads attempts with any actor evidence and a matching page on their own connection.
     *
     * @param int $browserSessionId Row number of the resolved browser session
     * @param int $afterId Last attempt row from the previous portion, or 0
     * @param int $limit Requested portion size, clamped to 1 through MAX_PAGE_ROWS
     * @return AnalyticsVisitFactPage Attempt facts in cursor order
     * @throws DatabaseException When the query fails
     */
    public function actions(int $browserSessionId, int $afterId = 0, int $limit = self::MAX_PAGE_ROWS): AnalyticsVisitFactPage
    {
        $rows = Database::sql(
            'SELECT a.`id`, a.`created_ts`, LOWER(HEX(a.`action_key`)) AS `action_key`,
                    n.`name` AS `action_name`, LOWER(HEX(a.`page_key`)) AS `page_key`, p.`page_name`,
                    e.`actor_kind`, e.`user_id`, e.`subject_user_id`, c.`id` AS `connection_id`, c.`opened_ts`,
                    ps.`id` IS NOT NULL AS `has_page_match`, c.`node_id` IS NOT NULL AS `is_connection_opening_proven`
             FROM `hilos_analytics_user_action` a
             JOIN `hilos_analytics_ws_connection` c ON c.`id` = a.`ws_connection_id`
             JOIN `hilos_analytics_action_name` n ON n.`id` = a.`action_name_id`
             LEFT JOIN `hilos_analytics_user_action_actor` e ON e.`action_key` = a.`action_key`
             LEFT JOIN `hilos_analytics_page_session` ps ON ps.`session_key` = a.`page_key` AND ps.`ws_connection_id` = a.`ws_connection_id`
             LEFT JOIN `hilos_analytics_page` p ON p.`id` = ps.`page_id`
             WHERE c.`browser_session_id` = ? AND a.`id` > ?
             ORDER BY a.`id` LIMIT ' . max(1, min($limit, self::MAX_PAGE_ROWS)),
            [$browserSessionId, $afterId],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->rows();

        return $this->page($rows, fn (array $row): AnalyticsVisitFact => $this->actionFact($browserSessionId, $row));
    }

    /**
     * Reads source views once they can be linked through their subscription to this session.
     *
     * @param int $browserSessionId Row number of the resolved browser session
     * @param int $afterId Last view row from the previous portion, or 0
     * @param int $limit Requested portion size, clamped to 1 through MAX_PAGE_ROWS
     * @return AnalyticsVisitFactPage View facts in cursor order
     * @throws DatabaseException When the query fails
     * @throws InvalidArgumentException When a selected kind is not a visit view
     */
    public function views(int $browserSessionId, int $afterId = 0, int $limit = self::MAX_PAGE_ROWS): AnalyticsVisitFactPage
    {
        $rows = Database::sql(
            'SELECT v.`id`, v.`created_ts`, LOWER(HEX(v.`page_key`)) AS `page_key`, v.`view_no`,
                    LOWER(HEX(v.`page_opening_key`)) AS `page_opening_key`, v.`page_view_kind`, p.`page_name`,
                    c.`node_id` IS NOT NULL AS `is_connection_opening_proven`
             FROM `hilos_analytics_page_view` v
             JOIN `hilos_analytics_page_session` ps ON ps.`session_key` = v.`page_key`
             JOIN `hilos_analytics_ws_connection` c ON c.`id` = ps.`ws_connection_id`
             JOIN `hilos_analytics_page` p ON p.`id` = ps.`page_id`
             WHERE c.`browser_session_id` = ? AND v.`id` > ?
             ORDER BY v.`id` LIMIT ' . max(1, min($limit, self::MAX_PAGE_ROWS)),
            [$browserSessionId, $afterId],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->rows();

        return $this->page($rows, static fn (array $row): AnalyticsVisitFact => AnalyticsVisitFact::view(
            $browserSessionId,
            (int)$row['created_ts'],
            match ($row['page_view_kind']) {
                AnalyticsPageViewKind::Open->value => AnalyticsVisitEventKind::PageOpen,
                AnalyticsPageViewKind::Change->value => AnalyticsVisitEventKind::PageUpdate,
            },
            $row['page_key'],
            (int)$row['view_no'],
            $row['page_opening_key'],
            $row['page_name'],
            (bool)$row['is_connection_opening_proven'],
        ));
    }

    /**
     * Include person events outside the timeline and attempts without a proven visit.
     * The session key repeats for each distinct actor in that session.
     *
     * @param list<int> $sessionIds Distinct resolved browser session ids in ascending order
     * @return Generator<int, int> Browser session id to actor id in ascending pair order
     * @throws DatabaseException When a page cannot be read
     */
    public function participantPairs(array $sessionIds): Generator
    {
        foreach (array_chunk($sessionIds, self::MAX_PAGE_ROWS) as $batch) {
            $keys = implode(', ', array_fill(0, count($batch), '?'));
            $afterSessionId = 0;
            $afterUserId = 0;
            do {
                $rows = Database::sql(
                    "SELECT p.browser_session_id, p.user_id FROM hilos_analytics_person_event p
                     WHERE p.browser_session_id IN ({$keys}) AND p.user_id BETWEEN 1 AND ?
                       AND (p.browser_session_id, p.user_id) > (?, ?)
                     UNION
                     SELECT c.browser_session_id, e.user_id FROM hilos_analytics_ws_connection c
                     JOIN hilos_analytics_user_action a ON a.ws_connection_id = c.id
                     JOIN hilos_analytics_user_action_actor e ON e.action_key = a.action_key
                     WHERE c.browser_session_id IN ({$keys}) AND e.actor_kind IN (?, ?) AND e.user_id BETWEEN 1 AND ?
                       AND (c.browser_session_id, e.user_id) > (?, ?)
                     ORDER BY browser_session_id, user_id LIMIT " . self::MAX_PAGE_ROWS,
                    [
                        ...$batch, AnalyticsVisitPerson::MAX_SAFE_USER_ID, $afterSessionId, $afterUserId,
                        ...$batch, AnalyticsActionActorKind::Account->value, AnalyticsActionActorKind::Takeover->value,
                        AnalyticsVisitPerson::MAX_SAFE_USER_ID, $afterSessionId, $afterUserId,
                    ],
                    index: DatabaseConnectionDefaults::PRIMARY_INDEX,
                )->rows();
                foreach ($rows as $row) {
                    $afterSessionId = (int)$row['browser_session_id'];
                    $afterUserId = (int)$row['user_id'];
                    yield $afterSessionId => $afterUserId;
                }
            } while (count($rows) === self::MAX_PAGE_ROWS);
        }
    }

    /**
     * @param list<array<string, mixed>> $rows Source rows in cursor order
     * @param Closure(array<string, mixed>): AnalyticsVisitFact $fact Projects a source row to a fact
     * @return AnalyticsVisitFactPage Facts with the last source row id, or an empty portion with no cursor
     */
    private function page(array $rows, Closure $fact): AnalyticsVisitFactPage
    {
        $facts = [];
        $lastId = null;
        foreach ($rows as $row) {
            $facts[] = $fact($row);
            $lastId = (int)$row['id'];
        }

        return new AnalyticsVisitFactPage($facts, $lastId);
    }

    /**
     * @param int $browserSessionId Resolved browser session
     * @param array<string, mixed> $row Attempt with any matching evidence and page
     * @return AnalyticsVisitFact Attempt with its stored acceptance moment
     */
    private function actionFact(int $browserSessionId, array $row): AnalyticsVisitFact
    {
        $kind = $row['actor_kind'] === null ? null : AnalyticsActionActorKind::tryFrom($row['actor_kind']);
        $userId = $row['user_id'] === null ? null : filter_var($row['user_id'], FILTER_VALIDATE_INT);
        $subjectUserId = $row['subject_user_id'] === null ? null : filter_var($row['subject_user_id'], FILTER_VALIDATE_INT);
        $participant = $kind === null || $userId === false || $subjectUserId === false
            ? null
            : AnalyticsVisitParticipant::tryCreate($kind, $userId, $subjectUserId);

        $fact = AnalyticsVisitFact::action(
            $browserSessionId,
            (int)$row['created_ts'],
            $row['action_key'],
            $row['action_name'],
            $row['page_key'],
            $row['page_name'],
            $participant,
            $row['actor_kind'] === 'conflict',
            (bool)$row['has_page_match'],
            (bool)$row['is_connection_opening_proven'],
        );
        if ($this->actorSources !== null && $participant !== null && $fact->isConnectionOpeningProven) {
            $this->actorSources[$fact] = ['id' => (int)$row['connection_id'], 'opened' => (int)$row['opened_ts']];
        }
        return $fact;
    }
}
