<?php

declare(strict_types=1);

namespace Hilos\Database\Schema;

use Hilos\AdminViewMode\AdminViewModeLatchTable;
use Hilos\AdminViewMode\AdminViewModeStartup;
use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Core\Analytics\AnalyticsJournalProgress;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Database\DatabaseMarker;
use Hilos\Database\Migration;
use Hilos\Database\MigrationClaim;

/**
 * FrameworkTablesWithoutEntity - the framework's own tables that live outside the ORM.
 *
 * The schema-to-Entity direction of {@see EntitySchemaAudit::auditTableCoverage()} calls
 * a live table with no Entity behind it a finding, and a project cannot be asked to
 * account for the framework's own: it did not migrate them, and the audit would then
 * fail on every project that adopts a new framework subsystem. So the framework names
 * its own here, and a project adds its own through the audit's parameter.
 *
 * Two groups, each outside the ORM for the same reason - they are written by code
 * that runs before or beneath an Entity, so an Entity would buy nothing:
 *
 * - **`migration`** and **`hilos_migration_claim`** are created by {@see Migration}
 *   itself, before any migration has run and therefore before any Entity's table exists.
 *   **`hilos_admin_view_mode_latch`** is created there too, and is written by the start of
 *   a daemon ({@see AdminViewModeStartup}), before any agent exists.
 *   **`hilos_database_marker`** is created there as well, and is written by the start of a
 *   daemon in a cluster ({@see DatabaseMarker}), before the peer port opens.
 * - **Analytics sources** include raw facts, their dictionaries, visit input marks and journal progress.
 *   The visit result tables have Entities. AnalyticsTables joins both groups for installation.
 *
 * Names are spelled out one by one, never matched by a `hilos_analytics_*` prefix: a
 * prefix rule would also wave through a table nobody meant to ship, which is exactly
 * the silence this audit exists to break.
 *
 * The same tables carry the framework's personal-data verdict for the same reason a
 * table with an Entity carries it on the Entity: the verdict belongs where the table is
 * declared, so a column added to one of these is classified in the file it was added to.
 */
final class FrameworkTablesWithoutEntity implements TablesWithoutEntityProvider
{
    public const string VISIT_INPUT = 'hilos_analytics_visit_input';

    /**
     * One row per node: the inclusive moment its journals are confirmed loaded through and when that reached the database.
     *
     * Written by {@see AnalyticsWriterAgent} alone, read through {@see AnalyticsJournalProgress}.
     */
    public const string JOURNAL_PROGRESS = 'hilos_analytics_journal_progress';

    /**
     * Returns the framework tables that no Entity maps, in the form the audit subtracts.
     *
     * Derived from {@see self::pii()} rather than listed a second time: a table declared
     * in one of the two lists and forgotten in the other would be either an unclassified
     * table or an audit finding, and both are silent until a restore or an audit runs.
     *
     * @return list<string> Table names, unordered
     */
    public static function tables(): array
    {
        return array_keys(self::pii());
    }

    /** @return array<string, list<string>> Physical absolute moments, including tables without moments */
    public static function moments(): array
    {
        return [
            'migration' => [],
            'hilos_analytics_user_agent' => ['created_ts'],
            'hilos_analytics_accept_language' => ['created_ts'],
            'hilos_analytics_page' => ['created_ts'],
            'hilos_analytics_page_params' => ['created_ts'],
            'hilos_analytics_action_name' => ['created_ts'],
            'hilos_analytics_signal_name' => ['created_ts'],
            'hilos_analytics_cron_name' => ['created_ts'],
            'hilos_analytics_payload_json' => ['created_ts'],
            'hilos_analytics_browser_session' => ['first_seen_ts', 'last_seen_ts'],
            'hilos_analytics_browser_session_alias' => ['created_ts'],
            'hilos_analytics_browser_session_user_agent_change' => ['changed_ts'],
            'hilos_analytics_browser_session_accept_language_change' => ['changed_ts'],
            'hilos_analytics_ws_connection' => ['opened_ts', 'closed_ts', 'last_present_ts'],
            'hilos_analytics_browser_entry' => ['created_ts'],
            'hilos_analytics_ws_connection_ipv4_change' => ['changed_ts'],
            'hilos_analytics_ws_connection_ipv6_change' => ['changed_ts'],
            'hilos_analytics_page_session' => ['opened_ts', 'closed_ts'],
            'hilos_analytics_page_view' => ['created_ts'],
            'hilos_analytics_person_event' => ['created_ts'],
            'hilos_analytics_worker_session' => ['started_ts', 'stopped_ts'],
            'hilos_analytics_agent_session' => ['started_ts', 'stopped_ts'],
            'hilos_analytics_user_action' => ['created_ts'],
            'hilos_analytics_user_action_actor' => ['created_ts'],
            'hilos_analytics_agent_user_action' => ['created_ts'],
            'hilos_analytics_agent_system_signal' => ['created_ts'],
            'hilos_analytics_agent_cron_signal' => ['created_ts'],
            'hilos_analytics_worker_system_signal' => ['created_ts'],
            'hilos_analytics_api_request' => ['started_ts', 'finished_ts'],
            'hilos_analytics_api_agent_action' => ['created_ts'],
            'hilos_analytics_journal_file' => ['loaded_ts'],
            'hilos_analytics_loss' => ['from_ts', 'to_ts'],
            'hilos_analytics_setting_change' => ['changed_ts'],
            'hilos_analytics_ws_run_end' => ['ended_by_ts'],
            self::VISIT_INPUT => [],
            self::JOURNAL_PROGRESS => ['covered_through_ts', 'confirmed_ts'],
            MigrationClaim::TABLE => ['claimed_at'],
            AdminViewModeLatchTable::TABLE => ['closed_at'],
            DatabaseMarker::TABLE => ['written_at'],
        ];
    }

    /** @return array<string, array<string, string>> Framework moments always require signed BIGINT epoch milliseconds */
    public static function momentStorage(): array
    {
        return [];
    }

    /**
     * @return list<string> Analytics sources outside the ORM in stub creation order
     */
    public static function analyticsTables(): array
    {
        return array_values(array_diff(self::tables(), [
            'migration',
            MigrationClaim::TABLE,
            AdminViewModeLatchTable::TABLE,
            DatabaseMarker::TABLE,
        ]));
    }

    /**
     * Returns the personal-data verdict of the framework's tables outside the ORM.
     *
     * Kept in step with the DDL the framework ships:
     * {@see Migration::initialize()} for `migration`, `hilos_migration_claim`,
     * `hilos_admin_view_mode_latch` and `hilos_database_marker`, and the
     * `create_hilos_analytics.sql` stub for the rest.
     * Applied on every database in the registry because those four are created on every
     * migrated database; a table a project does not create on a given database is simply
     * never seen by the gates, so the framework may classify everything it ships.
     *
     * The compatibility gate refuses to purge a dictionary with incoming RESTRICT keys.
     * Its identifying columns need individual strategies. Tables such as visit input
     * can be emptied whole because no such key holds their rows in place.
     *
     * @return array<string, array<string, AnonymizationStrategy>|AnonymizationStrategy> Table name to its
     *     per-column strategies, or to {@see AnonymizationStrategy::PURGE} for a table emptied whole
     */
    public static function pii(): array
    {
        return [
            'migration' => [],
            // The rollout claim holds a node or process name and a time: nothing personal.
            MigrationClaim::TABLE => [],
            // The admin view mode latch holds an environment, a node and a time: nothing personal.
            AdminViewModeLatchTable::TABLE => [],
            // The database marker holds a random name, a node and a time: nothing personal.
            DatabaseMarker::TABLE => [],

            // `sha1_hash` beside each of these two values is deliberately left alone:
            // it carries a UNIQUE deduplication index, and masking it would collapse
            // every row onto one value. A hash out of step with its text is the
            // cheaper of the two damages.
            'hilos_analytics_user_agent' => ['value' => AnonymizationStrategy::MASK],
            'hilos_analytics_accept_language' => ['value' => AnonymizationStrategy::MASK],
            'hilos_analytics_page' => [],
            // Both this and `hilos_analytics_payload_json` hold a NOT NULL `json` column,
            // which the mask is not valid JSON for; every key pointing at them is
            // ON DELETE SET NULL, so emptying them costs the facts their payload and
            // nothing else.
            'hilos_analytics_page_params' => AnonymizationStrategy::PURGE,
            'hilos_analytics_action_name' => [],
            'hilos_analytics_signal_name' => [],
            'hilos_analytics_cron_name' => [],
            'hilos_analytics_payload_json' => AnonymizationStrategy::PURGE,
            'hilos_analytics_browser_session' => [
                'session_token' => AnonymizationStrategy::HASH,
                'user_identity_value' => AnonymizationStrategy::HASH,
            ],
            'hilos_analytics_browser_session_alias' => [
                'old_token' => AnonymizationStrategy::HASH,
                'new_token' => AnonymizationStrategy::HASH,
            ],
            'hilos_analytics_browser_session_user_agent_change' => [],
            'hilos_analytics_browser_session_accept_language_change' => [],
            'hilos_analytics_ws_connection' => [
                'accept_key' => AnonymizationStrategy::HASH,
                'opened_ipv4' => AnonymizationStrategy::NULLIFY,
                'opened_ipv6' => AnonymizationStrategy::NULLIFY,
            ],
            'hilos_analytics_browser_entry' => AnonymizationStrategy::PURGE,
            'hilos_analytics_ws_connection_ipv4_change' => [
                'old_ipv4' => AnonymizationStrategy::NULLIFY,
                'new_ipv4' => AnonymizationStrategy::NULLIFY,
            ],
            'hilos_analytics_ws_connection_ipv6_change' => [
                'old_ipv6' => AnonymizationStrategy::NULLIFY,
                'new_ipv6' => AnonymizationStrategy::NULLIFY,
            ],
            'hilos_analytics_page_session' => [],
            'hilos_analytics_page_view' => AnonymizationStrategy::PURGE,
            'hilos_analytics_person_event' => AnonymizationStrategy::PURGE,
            'hilos_analytics_worker_session' => [],
            'hilos_analytics_agent_session' => [],
            'hilos_analytics_user_action' => [],
            'hilos_analytics_user_action_actor' => AnonymizationStrategy::PURGE,
            'hilos_analytics_agent_user_action' => [],
            'hilos_analytics_agent_system_signal' => [],
            'hilos_analytics_agent_cron_signal' => [],
            'hilos_analytics_worker_system_signal' => [],
            'hilos_analytics_api_request' => [
                'ipv4' => AnonymizationStrategy::NULLIFY,
                'ipv6' => AnonymizationStrategy::NULLIFY,
            ],
            'hilos_analytics_api_agent_action' => [],
            'hilos_analytics_journal_file' => [],
            'hilos_analytics_loss' => [],
            'hilos_analytics_setting_change' => [],
            'hilos_analytics_ws_run_end' => [],
            self::VISIT_INPUT => AnonymizationStrategy::PURGE,
            // Nothing here names a person. An anonymized copy has lost the input these boundaries were proven for,
            // so no confirmation survives to vouch for it.
            self::JOURNAL_PROGRESS => AnonymizationStrategy::PURGE,
        ];
    }

    /**
     * Returns the columns of those tables looked at and found to hold nothing personal.
     *
     * Spelled out column by column rather than derived as "everything not named above":
     * a column added by a migration and left out of both lists is the case the whole
     * per-column verdict exists to catch, and a derived list would swallow it silently.
     * A surrogate key, a foreign key to another framework table and a timestamp of the
     * framework's own writing say nothing about a person on their own; what an analytics
     * fact knows about one it knows through the dictionary rows named in {@see self::pii()}.
     *
     * Purged tables name no columns here. An anonymized restore empties them.
     *
     * @return array<string, list<string>> Table name to its non-personal columns
     */
    public static function piiNotPersonal(): array
    {
        return [
            'migration' => ['index', 'failed'],
            // The holder is a node id or a host name with a process id: a machine, not a person.
            MigrationClaim::TABLE => ['id', 'holder', 'claimed_at'],
            AdminViewModeLatchTable::TABLE => ['id', 'environment', 'node', 'closed_at'],
            DatabaseMarker::TABLE => ['id', 'marker', 'written_by', 'written_at'],

            'hilos_analytics_user_agent' => ['id', 'sha1_hash', 'created_ts'],
            'hilos_analytics_accept_language' => ['id', 'sha1_hash', 'created_ts'],
            'hilos_analytics_page' => ['id', 'page_name', 'created_ts'],
            'hilos_analytics_page_params' => [],
            'hilos_analytics_action_name' => ['id', 'name', 'created_ts'],
            'hilos_analytics_signal_name' => ['id', 'name', 'created_ts'],
            'hilos_analytics_cron_name' => ['id', 'name', 'created_ts'],
            'hilos_analytics_payload_json' => [],
            // `user_identity_type` names the kind of identity the value beside it holds -
            // "user id", "session" - and is the same word for everybody who signed in
            // that way.
            'hilos_analytics_browser_session' => [
                'id',
                'user_identity_type',
                'current_user_agent_id',
                'current_accept_language_id',
                'first_seen_ts',
                'last_seen_ts',
            ],
            'hilos_analytics_browser_session_alias' => ['id', 'created_ts'],
            'hilos_analytics_browser_session_user_agent_change' => [
                'id',
                'browser_session_id',
                'old_user_agent_id',
                'new_user_agent_id',
                'changed_ts',
            ],
            'hilos_analytics_browser_session_accept_language_change' => [
                'id',
                'browser_session_id',
                'old_accept_language_id',
                'new_accept_language_id',
                'changed_ts',
            ],
            // `node_id` names a machine, `run_key` is a random name shared by every connection of one launch of
            // the master, and the moments are the service's own clock: none of them names a person.
            'hilos_analytics_ws_connection' => [
                'id',
                'browser_session_id',
                'opened_ts',
                'closed_ts',
                'node_id',
                'run_key',
                'last_present_ts',
            ],
            'hilos_analytics_browser_entry' => [],
            'hilos_analytics_ws_connection_ipv4_change' => ['id', 'ws_connection_id', 'changed_ts'],
            'hilos_analytics_ws_connection_ipv6_change' => ['id', 'ws_connection_id', 'changed_ts'],
            // `session_key` is a random name a process drew in memory for one page session, nothing more.
            'hilos_analytics_page_session' => [
                'id',
                'session_key',
                'ws_connection_id',
                'page_id',
                'page_params_id',
                'opened_ts',
                'closed_ts',
            ],
            'hilos_analytics_page_view' => [],
            'hilos_analytics_person_event' => [],
            // `session_key` is a random name a process drew in memory for its own session, nothing more.
            'hilos_analytics_worker_session' => [
                'id',
                'session_key',
                'worker_index',
                'is_monopolistic',
                'started_ts',
                'stopped_ts',
            ],
            'hilos_analytics_agent_session' => [
                'id',
                'session_key',
                'worker_session_id',
                'agent_type',
                'agent_index',
                'started_ts',
                'stopped_ts',
            ],
            // `action_key` names one action and `page_key` names one page opening. Both are random keys.
            'hilos_analytics_user_action' => [
                'id',
                'action_key',
                'ws_connection_id',
                'page_session_id',
                'action_name_id',
                'payload_json_id',
                'created_ts',
                'page_key',
            ],
            'hilos_analytics_user_action_actor' => [],
            // `user_action_key` repeats the random name of the action it answers, nothing more.
            'hilos_analytics_agent_user_action' => [
                'id',
                'agent_session_id',
                'user_action_id',
                'user_action_key',
                'signal_name_id',
                'payload_json_id',
                'created_ts',
            ],
            'hilos_analytics_agent_system_signal' => [
                'id',
                'agent_session_id',
                'signal_name_id',
                'payload_json_id',
                'created_ts',
            ],
            'hilos_analytics_agent_cron_signal' => [
                'id',
                'agent_session_id',
                'cron_name_id',
                'payload_json_id',
                'created_ts',
            ],
            'hilos_analytics_worker_system_signal' => [
                'id',
                'worker_session_id',
                'signal_name_id',
                'payload_json_id',
                'created_ts',
            ],
            // `request_key` is a random name a process drew in memory for one request, nothing more.
            // `path` is the route a request took, not who took it. A caller without a session is
            // named not by `browser_session_id` but by the two addresses in {@see self::pii()} and
            // by the dictionary rows behind `user_agent_id` and `accept_language_id`.
            'hilos_analytics_api_request' => [
                'id',
                'request_key',
                'browser_session_id',
                'method',
                'path',
                'params_json_id',
                'status_code',
                'duration_ms',
                'started_ts',
                'finished_ts',
                'user_agent_id',
                'accept_language_id',
            ],
            // `api_request_key` repeats the random name of the request it served, nothing more.
            'hilos_analytics_api_agent_action' => [
                'id',
                'api_request_id',
                'api_request_key',
                'agent_session_id',
                'signal_name_id',
                'payload_json_id',
                'created_ts',
            ],
            // `node_id` names the machine a journal file came from, not a person.
            'hilos_analytics_journal_file' => ['id', 'node_id', 'file_name', 'record_count', 'loaded_ts'],
            // A node names a machine, a reason is framework vocabulary, and counts and moments name no person.
            'hilos_analytics_loss' => ['id', 'node_id', 'reason', 'event_count', 'from_ts', 'to_ts'],
            // `change_key` is a random name the process gave one change. `setting_key` names a key of the settings
            // catalog and not a person, the same verdict as `Setting::_piiNotPersonal`.
            'hilos_analytics_setting_change' => ['id', 'change_key', 'setting_key', 'operation', 'changed_ts'],
            // The same verdict as the connection's: a machine, the random name of one launch and a service moment.
            'hilos_analytics_ws_run_end' => ['id', 'node_id', 'run_key', 'ended_by_ts'],
            self::VISIT_INPUT => [],
            self::JOURNAL_PROGRESS => [],
        ];
    }
}
