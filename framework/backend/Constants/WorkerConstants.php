<?php

declare(strict_types=1);

namespace Hilos\Constants;

/**
 * WorkerConstants - Worker-related constants.
 *
 * Defines command line argument names for worker processes.
 * Formats are derived in ArgumentHelper.
 * Also defines message types for worker-daemon communication.
 */
final class WorkerConstants
{
    /** @var string Worker ID command line argument name */
    public const string WORKER_ID_ARG = 'worker-id';

    /** @var string Worker launch number command line argument name */
    public const string WORKER_LAUNCH_ARG = 'launch';

    /** @var string Monopolistic worker flag name */
    public const string MONOPOLISTIC_ARG = 'monopolistic';

    /** @var string Worker process field key */
    public const string FIELD_WORKER_PROCESS = 'process';

    /** @var string Worker type field key */
    public const string FIELD_WORKER_TYPE = 'type';

    /** @var string Worker index field key */
    public const string FIELD_WORKER_INDEX = 'index';

    /** @var string Launch number of the process occupying this slot */
    public const string FIELD_WORKER_LAUNCH = 'launch';

    /** Correlates a local agent signal delivery with its worker's report. */
    public const string FIELD_DELIVERY_ID = 'deliveryId';

    /** @var string Regular worker type */
    public const string TYPE_REGULAR = 'regular';

    /** @var string Monopolistic worker type */
    public const string TYPE_MONOPOLISTIC = 'monopolistic';

    /** @var string Separator between worker type and index in worker key (format: "type:index") */
    public const string KEY_SEPARATOR = ':';

    /** @var int Maximum number of parts when splitting worker key by KEY_SEPARATOR */
    public const int KEY_MAX_PARTS = 2;

    // Message types from daemon to worker
    /** @var string Worker registration confirmation */
    public const string MESSAGE_WORKER_REGISTERED = 'worker_registered';

    /** Ask a quiet worker to prove its link is live. */
    public const string MESSAGE_WORKER_PING = 'worker_ping';

    /** Test-only ORM forget request, master to one worker. */
    public const string MESSAGE_TEST_ORM_FORGET = 'test_orm_forget';

    /** Test-only ORM forget outcome on the same worker connection. */
    public const string MESSAGE_TEST_ORM_FORGOTTEN = 'test_orm_forgotten';

    /** Test-only request to arm one cron rule of an agent for its next check, master to the agent's worker. */
    public const string MESSAGE_TEST_CRON_FIRE = 'test_cron_fire';

    /** Test-only outcome of an armed cron rule, sent after the tick it fired in, on the same worker connection. */
    public const string MESSAGE_TEST_CRON_FIRED = 'test_cron_fired';

    /** Test-only request for the local worker's bounded account erasure capture. */
    public const string MESSAGE_TEST_ACCOUNT_OPERATION_PROBE = 'test_account_operation_probe';

    /**
     * Test-only worker-local probe state, which may include a profile subscription observation,
     * or a refusal on the same worker connection.
     */
    public const string MESSAGE_TEST_ACCOUNT_OPERATION_PROBED = 'test_account_operation_probed';

    /** Test-only mutation of a current agent cron rule's pause set. */
    public const string MESSAGE_TEST_CRON_SCHEDULE = 'test_cron_schedule';

    /** Immediate outcome of a cron pause mutation on the same worker connection. */
    public const string MESSAGE_TEST_CRON_SCHEDULE_RESULT = 'test_cron_schedule_result';

    /** Effective upload memory budget reported by a registered worker. */
    public const string MESSAGE_UPLOAD_SETTINGS = 'worker_upload_settings';

    /** Effective WebSocket delivery window reported by a registered worker. */
    public const string MESSAGE_DELIVERY_SETTINGS = 'worker_delivery_settings';

    /** Binary deliveries processed or finally discarded by a registered worker. */
    public const string MESSAGE_UPLOAD_CONSUMED = 'worker_upload_consumed';

    /** @var string Agent start signal */
    public const string MESSAGE_AGENT_START = 'agent_start';

    public const string MESSAGE_VISIT_CLAIM_OUTCOME = 'visit_claim_outcome';

    /** @var string Agent stop signal */
    public const string MESSAGE_AGENT_STOP = 'agent_stop';

    /** Terminal outcome of a protected-mode enable or disable on its original worker connection. */
    public const string MESSAGE_PROTECTED_MODE_REQUEST_OUTCOME = 'protected_mode_request_outcome';

    /** Terminal outcome of a protected-mode window request. */
    public const string MESSAGE_PROTECTED_MODE_WINDOW_OUTCOME = 'protected_mode_window_outcome';

    /** @var string Agent message signal (worker -> daemon) */
    public const string MESSAGE_AGENT_MESSAGE = 'agent_message';

    /** @var string Daemon agent message signal (daemon -> worker) */
    public const string MESSAGE_DAEMON_AGENT_MESSAGE = 'daemon_agent_message';

    /** @var string Local signal refusal for its sending agent (daemon -> worker) */
    public const string MESSAGE_DAEMON_AGENT_SIGNAL_OUTCOME = 'daemon_agent_signal_outcome';

    /** @var string Project signal broadcast from the master to every worker of this node (daemon -> worker) */
    public const string MESSAGE_DAEMON_WORKER_SIGNAL = 'daemon_worker_signal';

    /** @var string Access re-decision announcement (worker -> daemon -> workers); canonical value in SignalTypeConstants */
    public const string MESSAGE_PAGE_ACCESS_REASSESS_USER = SignalTypeConstants::PAGE_ACCESS_REASSESS_USER;

    /** @var string Access re-decision by connection (worker -> daemon -> workers); canonical value in SignalTypeConstants */
    public const string MESSAGE_PAGE_ACCESS_REASSESS_CONNECTIONS = SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS;

    /** @var string DB sync created (daemon/worker broadcast); canonical value in SignalTypeConstants */
    public const string MESSAGE_DB_SYNC_CREATED = SignalTypeConstants::DB_SYNC_CREATED;

    /** @var string DB sync updated (daemon/worker broadcast); canonical value in SignalTypeConstants */
    public const string MESSAGE_DB_SYNC_UPDATED = SignalTypeConstants::DB_SYNC_UPDATED;

    /** @var string DB sync deleted (daemon/worker broadcast); canonical value in SignalTypeConstants */
    public const string MESSAGE_DB_SYNC_DELETED = SignalTypeConstants::DB_SYNC_DELETED;

    /** @var string DB sync cleared (daemon/worker broadcast); canonical value in SignalTypeConstants */
    public const string MESSAGE_DB_SYNC_CLEARED = SignalTypeConstants::DB_SYNC_CLEARED;

    /** @var string Whole-database re-hydration (worker -> daemon -> workers); canonical value in SignalTypeConstants */
    public const string MESSAGE_DB_REHYDRATE = SignalTypeConstants::DB_REHYDRATE;

    /** @var string Aggregated re-hydrate verdict, addressed to the agent that announced the swap */
    public const string MESSAGE_DB_REHYDRATE_COMPLETE = 'db_rehydrate_complete';

    /**
     * @var string Stop trusting the database rows you hold (daemon -> workers), after a peer link.
     *
     * A value of its own rather than a reuse of the re-hydrate one: the database has not been
     * replaced, so nothing is waiting on an answer and no barrier is open (HIL-670).
     */
    public const string MESSAGE_DB_RE_READ = 'db_re_read';

    /** @var string One part of an ordinary RT stream, or the answer to one (both directions of a worker link) */
    public const string MESSAGE_RT_SYNC_STREAM = 'rt_sync_stream';

    /** @var string Worker reporting which RT collections an agent it started owns */
    public const string MESSAGE_RT_SOURCE_REGISTERED = 'rt_source_registered';

    /** @var string Worker reporting that a stopped agent owns no RT collection any more */
    public const string MESSAGE_RT_SOURCE_RELEASED = 'rt_source_released';

    /**
     * @var string Worker reporting everything its consumers read, whole and not as a delta
     *     (HIL-717). Beside the two above rather than folded into them: those say who OWNS a
     *     collection here, this says who NEEDS it, and a worker holding neither reads none.
     */
    public const string MESSAGE_SOURCE_INTEREST = 'source_interest';

    /**
     * @var string Worker asking its master for one more snapshot of an RT collection it reads, its copy
     *     having lost its base: the snapshot itself travels as an operation of the link's RT stream
     */
    public const string MESSAGE_RT_SNAPSHOT_REQUEST = 'rt_snapshot_request';

    /**
     * @var string Rows of one RT collection whose source became unreachable, or reachable again
     *     (HIL-711). It answers about the rows a snapshot carries and travels on the same interest
     *     filter: only the master sees a peer link open or close, and every worker holds its own
     *     copy of what that link was keeping up to date.
     */
    public const string MESSAGE_RT_STALENESS = 'rt_staleness';

    /**
     * @var string Master confirming it has written a worker down as a reader of one DB collection
     *     (HIL-750). The database twin of the RT snapshot, and empty of rows on purpose: the
     *     rows are in the shared database the worker reads itself, so all the master owes it is
     *     the word that frames about that collection are addressed here from now on.
     */
    public const string MESSAGE_DB_INTEREST_READY = 'db_interest_ready';

    // Message types from worker to daemon
    /** @var string Worker registration request */
    public const string MESSAGE_WORKER_REGISTER = 'worker_register';

    /**
     * @var string Level the worker writes its log from, told to the master (HIL-761). Sent right
     *     after registration and again on every change, because the master cannot read the
     *     setting that decides it - it is forbidden the database - and daemon.log answers to the
     *     same switch as the worker logs do.
     */
    public const string MESSAGE_WORKER_LOG_WRITE_LEVEL = 'worker_log_write_level';

    /** Answer the master's liveness question. */
    public const string MESSAGE_WORKER_PONG = 'worker_pong';

    /** Declare how long an agent may keep this worker silent. */
    public const string MESSAGE_WORKER_LONG_OPERATION = 'worker_long_operation';

    /** Report the outcome of an agent signal delivery to the master. */
    public const string MESSAGE_WORKER_AGENT_SIGNAL_OUTCOME = 'worker_agent_signal_outcome';

    /** @var string Agent started notification */
    public const string MESSAGE_AGENT_STARTED = 'agent_started';

    public const string MESSAGE_WORKER_VISIT_CLAIM = 'worker_visit_claim';
    public const string MESSAGE_WORKER_VISIT_SETTLED = 'worker_visit_settled';

    /** @var string Worker -> daemon: an agent's start did not finish, and no agent_started will follow (HIL-629) */
    public const string MESSAGE_AGENT_START_FAILED = 'agent_start_failed';

    /** @var string Agent stopped notification */
    public const string MESSAGE_AGENT_STOPPED = 'agent_stopped';

    /** @var string Group join a worker admitted (worker -> daemon); canonical value in SignalTypeConstants */
    public const string MESSAGE_GROUP_JOIN = SignalTypeConstants::GROUP_JOIN;

    /** A worker requests an operation on the socket master's group registry. */
    public const string MESSAGE_GROUP_OPERATION = SignalTypeConstants::GROUP_OPERATION;

    /** The worker's own master returns the exact outcome of its group attempt. */
    public const string MESSAGE_GROUP_OPERATION_RESULT = 'group_operation_result';

    public const string MESSAGE_GROUP_ADMISSION_CANCELED = 'group_admission_canceled';

    /** @var string Group leave-all for connections whose person changed (both ways); canonical value in SignalTypeConstants */
    public const string MESSAGE_GROUP_LEAVE_ALL = SignalTypeConstants::GROUP_LEAVE_ALL;

    /** @var string Admitted page restart request (registered worker -> its master) */
    public const string MESSAGE_AGENT_RESTART_REQUEST = 'worker_agent_restart_request';

    /** @var string Protected-mode enable request (initiator worker -> its master daemon) */
    public const string MESSAGE_PROTECTED_MODE_ENABLE = 'worker_protected_mode_enable';

    /** @var string Protected-mode disable request (initiator worker -> its master daemon) */
    public const string MESSAGE_PROTECTED_MODE_DISABLE = 'worker_protected_mode_disable';

    /** @var string Protected-mode verify request (initiator worker -> its master daemon) */
    public const string MESSAGE_PROTECTED_MODE_VERIFY = 'worker_protected_mode_verify';

    /** @var string Protected-mode progress mark (initiator worker -> its master daemon) */
    public const string MESSAGE_PROTECTED_MODE_PROGRESS = 'worker_protected_mode_progress';

    /** @var string Protected-mode pass request (initiator worker -> its master daemon) */
    public const string MESSAGE_PROTECTED_MODE_PASS = 'worker_protected_mode_pass';

    /** @var string Protected-mode verifier-circle photograph (initiator worker -> its master daemon) */
    public const string MESSAGE_PROTECTED_MODE_CIRCLE = 'worker_protected_mode_circle';

    /** @var string Protected-mode refreeze request (initiator worker -> its master daemon) */
    public const string MESSAGE_PROTECTED_MODE_REFREEZE = 'worker_protected_mode_refreeze';

    /** @var string Current protected-mode setting (worker -> its master daemon) */
    public const string MESSAGE_PROTECTED_MODE_SETTINGS = 'worker_protected_mode_settings';

    /** @var string One worker's answer to the re-hydrate announcement (worker -> its master daemon) */
    public const string MESSAGE_DB_REHYDRATED = 'db_rehydrated';
}
