<?php

declare(strict_types=1);

namespace Hilos\Constants;

use Hilos\Core\Page\PageAccessReassessment;

/**
 * SignalTypeConstants - Signal type constants.
 *
 * Defines standard signal type names used throughout the framework.
 */
final class SignalTypeConstants
{
    /** @var string Browser delivery wrapper containing existing signal envelopes */
    public const string SIGNAL_BATCH = 'signal_batch';

    /** @var string System signal type */
    public const string SYSTEM = 'system';

    /** @var string WebSocket handshake signal type */
    public const string HANDSHAKE = 'handshake';

    /** Browser arrival frame handled on the WebSocket that received it. */
    public const string ANALYTICS_ENTRY = 'analytics_entry';

    /** @var string Connection close signal type */
    public const string CONNECTION_CLOSE = 'connection_close';

    /**
     * Connection liveness transition signal type (server-internal, never read from a browser).
     *
     * The master socket of one connection raises it when the socket goes silent past its liveness
     * window or is heard from again, and the owner of the connections collection writes the doubt
     * flag of that row. A browser frame naming this type is an unknown frame: neither the
     * connection nor its state is the browser's to choose.
     *
     * @var string
     */
    public const string CONNECTION_LIVENESS = 'connection_liveness';

    /** @var string Page subscribe signal type */
    public const string PAGE_SUBSCRIBE = 'page_subscribe';

    /**
     * Page access re-decision signal type (server-internal, never reaches a browser).
     *
     * Carries a live subscription back through the subscribe verdict after the acting
     * user's rights changed, so an open page stops showing what the person may no longer
     * see - or starts showing what they now may. It is deliberately NOT a page_subscribe:
     * the subscription itself does not change, only the answer to it
     * ({@see PageAccessReassessment}).
     *
     * @var string
     */
    public const string PAGE_ACCESS_REASSESS = 'page_access_reassess';

    /**
     * Access re-decision announcement (server-internal, never reaches a browser).
     *
     * Names one person whose rights just changed and nothing else. The worker that wrote
     * the rights announces it once; the master writes it to every worker of this node; each
     * worker sweeps its own subscription mirror and turns the matches into PAGE_ACCESS_REASSESS
     * frames ({@see PageAccessReassessment}). It exists because identity is resolved in a
     * worker while the pages of one person are spread across all of them.
     *
     * @var string
     */
    public const string PAGE_ACCESS_REASSESS_USER = 'page_access_reassess_user';

    /**
     * Access re-decision announcement by connection (server-internal, never reaches a browser).
     *
     * Names the accept keys whose pages are to be re-judged, and nothing else. It stands
     * beside {@see self::PAGE_ACCESS_REASSESS_USER} rather than generalizing it because the
     * two ask different questions - "the pages of this person" and "the pages of these
     * connections" - and a receiving worker would otherwise have to establish which of the
     * two it is holding before it could act.
     *
     * This is the criterion a DOWNGRADE needs (HIL-652): signing out removes the very
     * identity the user criterion matches on, so "the pages of user N" announced after the
     * runtime write matches nothing, and announced before it judges with an identity that is
     * about to be destroyed. An accept key survives the write untouched.
     *
     * @var string
     */
    public const string PAGE_ACCESS_REASSESS_CONNECTIONS = 'page_access_reassess_connections';

    /**
     * Access re-decision announcement by browser session (master-local, never reaches a worker).
     *
     * Names the hash of one session token, and it is the only criterion of the three a worker
     * could not answer: which sockets carry a session is known where the sockets are, in the
     * master. So the daemon both queues and consumes it, resolves the session into accept keys
     * there, and hands the workers {@see self::PAGE_ACCESS_REASSESS_CONNECTIONS} instead - the
     * question every worker already knows how to answer.
     *
     * Raised when a phase change devalues what a session's open pages were answered with rather
     * than who the person is (HIL-911): the verification window opening under the tabs of the
     * operator who ran the restore, whose backup page was answered while the phase was inactive.
     *
     * @var string
     */
    public const string PAGE_ACCESS_REASSESS_SESSION = 'page_access_reassess_session';

    /** @var string Page unsubscribe signal type */
    public const string PAGE_UNSUBSCRIBE = 'page_unsubscribe';

    /** @var string Page update subscription signal type */
    public const string PAGE_UPDATE_SUBSCRIPTION = 'page_update_subscription';

    /** @var string Page response signal type (server-to-client page scope payload) */
    public const string PAGE_RESPONSE = 'page_response';

    /** @var string Table viewport signal type (client-to-server window descriptor for one table) */
    public const string TABLE_VIEWPORT = 'table_viewport';

    /** @var string Table facets signal type (client-to-server options of a table's filters to count beside them) */
    public const string TABLE_FACETS = 'table_facets';

    /** @var string Table rendered signal type (client-to-server fields of a table's rows its columns draw) */
    public const string TABLE_RENDERED = 'table_rendered';

    /** @var string Table row focus signal type (client-to-server row a tab holds in focus for an open dialog) */
    public const string TABLE_ROW_FOCUS = 'table_row_focus';

    /** @var string Table window signal type (server-to-client window snapshot for one table) */
    public const string TABLE_WINDOW = 'table_window';

    /** @var string Table window refused signal type (server-to-client refusal of one table's window) */
    public const string TABLE_WINDOW_REFUSED = 'table_window_refused';

    /** @var string Table viewport frozen signal type (server-to-client live word that one table's window stopped receiving its live changes) */
    public const string TABLE_VIEWPORT_FROZEN = 'table_viewport_frozen';

    /** @var string Table viewport delta signal type (server-to-client live pending change for one table) */
    public const string TABLE_VIEWPORT_DELTA = 'table_viewport_delta';

    /** @var string Table viewport count signal type (server-to-client live page/total count update for one table) */
    public const string TABLE_VIEWPORT_COUNT = 'table_viewport_count';

    /** @var string Table facet counts signal type (server-to-client counts beside the options of one table's filters) */
    public const string TABLE_FACET_COUNTS = 'table_facet_counts';

    /** @var string Table viewport append signal type (server-to-client live tail append for one table) */
    public const string TABLE_VIEWPORT_APPEND = 'table_viewport_append';

    /** @var string Table viewport own-create signal type (server-to-client live placed insert of the author's own row) */
    public const string TABLE_VIEWPORT_OWN_CREATE = 'table_viewport_own_create';

    /** @var string Table viewport announce signal type (server-to-client live word of a row the window has not shown: created, or edited into it) */
    public const string TABLE_VIEWPORT_ANNOUNCE = 'table_viewport_announce';

    /** @var string Table viewport unannounce signal type (server-to-client live word that an announced row left the set) */
    public const string TABLE_VIEWPORT_UNANNOUNCE = 'table_viewport_unannounce';

    /** @var string Table progress signal type (server-to-client live word of work running on one table) */
    public const string TABLE_PROGRESS = 'table_progress';

    /** @var string Table bulk report signal type (server-to-client word of how a bulk run judged every row it reached) */
    public const string TABLE_BULK_REPORT = 'table_bulk_report';

    /** @var string Group subscribe signal type */
    public const string GROUP_SUBSCRIBE = 'group_subscribe';

    /** @var string Group unsubscribe signal type */
    public const string GROUP_UNSUBSCRIBE = 'group_unsubscribe';

    /** @var string Group update subscription signal type */
    public const string GROUP_UPDATE_SUBSCRIPTION = 'group_update_subscription';

    /** @var string Group response signal type (server-to-client answer to a group join) */
    public const string GROUP_RESPONSE = 'group_response';

    /** @var string Group join signal type (worker -> own daemon: record this membership) */
    public const string GROUP_JOIN = 'group_join';

    /** An addressed group operation requested by a worker. */
    public const string GROUP_OPERATION = 'group_operation';

    /** @var string Group leave-all signal type (worker -> own daemon, daemon -> its workers: drop every group membership of these connections) */
    public const string GROUP_LEAVE_ALL = 'group_leave_all';

    /** @var string User action signal type */
    public const string ACTION = 'action';

    /** @var string CLI command request signal type (master -> agent) */
    public const string COMMAND_REQUEST = 'command_request';

    /** @var string CLI command reply signal type (agent -> master, addressed to the held CLI connection) */
    public const string COMMAND_REPLY = 'command_reply';

    /** @var string HTTP request routed to the agent that declares its address (master -> agent) */
    public const string HTTP_REQUEST = 'http_request';

    /** @var string HTTP reply signal type (agent -> master, addressed to the held HTTP connection) */
    public const string HTTP_REPLY = 'http_reply';

    /** @var string Binary frame signal type */
    public const string FRAME_BINARY = 'frame_binary';

    /** @var string Browser demand served by the master upload ledger */
    public const string UPLOAD_CREDIT_REQUEST = 'hilos_upload_credit_request';

    /** @var string Cron signal type */
    public const string CRON = 'cron';

    /** @var string Agent-to-agent signal type */
    public const string AGENT_SIGNAL = 'agent_signal';

    /** @var string WebSocket signal to single user */
    public const string WS_USER = 'ws_user';

    /** @var string WebSocket signal to every connection of one browser session */
    public const string WS_SESSION = 'ws_session';

    /** @var string WebSocket signal to all page-subscribed users */
    public const string WS_ALL = 'ws_all';

    /** @var string WebSocket signal to every connected client (broadcast) */
    public const string WS_ALL_CONNECTED = 'ws_all_connected';

    /** @var string WebSocket signal to group */
    public const string WS_GROUP = 'ws_group';

    /** @var string DB sync created signal type */
    public const string DB_SYNC_CREATED = 'db_sync_created';

    /** @var string DB sync updated signal type */
    public const string DB_SYNC_UPDATED = 'db_sync_updated';

    /** @var string DB sync deleted signal type */
    public const string DB_SYNC_DELETED = 'db_sync_deleted';

    /** @var string DB sync cleared signal type (whole collection truncated) */
    public const string DB_SYNC_CLEARED = 'db_sync_cleared';

    /** @var string DB re-hydrate signal type (whole DB replaced under a live daemon, e.g. restore) */
    public const string DB_REHYDRATE = 'db_rehydrate';

    /** @var string RT sync created signal type */
    public const string RT_SYNC_CREATED = 'rt_sync_created';

    /** @var string RT sync updated signal type */
    public const string RT_SYNC_UPDATED = 'rt_sync_updated';

    /** @var string RT sync deleted signal type */
    public const string RT_SYNC_DELETED = 'rt_sync_deleted';

    /** @var string Page restart request drained by the worker to its own master */
    public const string DAEMON_AGENT_RESTART_REQUEST = 'daemon_agent_restart_request';

    /** @var string Protected-mode enable request signal type (worker -> own daemon, drained worker-locally) */
    public const string PROTECTED_MODE_ENABLE = 'protected_mode_enable';

    /** @var string Protected-mode disable request signal type (worker -> own daemon, drained worker-locally) */
    public const string PROTECTED_MODE_DISABLE = 'protected_mode_disable';

    /** @var string Protected-mode verify request signal type (worker -> own daemon, drained worker-locally) */
    public const string PROTECTED_MODE_VERIFY = 'protected_mode_verify';

    /** @var string Protected-mode progress mark (worker -> own daemon, drained worker-locally) */
    public const string PROTECTED_MODE_PROGRESS = 'protected_mode_progress';

    /** @var string Protected-mode pass request signal type (worker -> own daemon, drained worker-locally) */
    public const string PROTECTED_MODE_PASS = 'protected_mode_pass';

    /** @var string Protected-mode verifier-circle photograph (worker -> own daemon, drained worker-locally) */
    public const string PROTECTED_MODE_CIRCLE = 'protected_mode_circle';

    /** @var string Protected-mode refreeze request signal type (worker -> own daemon, drained worker-locally) */
    public const string PROTECTED_MODE_REFREEZE = 'protected_mode_refreeze';

    /** @var string Protected-mode state frame type (daemon master -> every connected browser client) */
    public const string PROTECTED_MODE = 'protected_mode';

    /** @var string Request to reconnect through the shared entrance (daemon master -> its own browser clients) */
    public const string CONNECTION_MOVE = 'connection_move';

    /**
     * @var string Frozen-replica frame type (worker -> the one browser client whose page reads it).
     *
     * Addressed and not broadcast, unlike the freeze above: what it answers is whether anything
     * the connection's own page reads has stopped being kept up to date (HIL-711), and a node
     * where something unrelated froze has nothing to tell this reader.
     */
    public const string RT_STALENESS = 'rt_staleness';
}
