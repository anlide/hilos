<?php

declare(strict_types=1);

namespace Hilos\Constants;

use Hilos\Backup\BackupConstants;
use Hilos\Socket\Command\TestOnlyCommandRegistry;

/**
 * CommandConstants - CLI command-channel protocol constants.
 *
 * The command channel is a dedicated socket transport between the CLI and the
 * daemon, separate from the HTTP status endpoint, the WebSocket server, and the
 * worker link. These constants name the request/reply wire keys, the payload keys,
 * and the reply statuses so the CLI client and the daemon-side server agree on the
 * protocol.
 *
 * Command names are not among them. A name is declared once, by the constant class of
 * the subsystem the command belongs to - {@see CliCommands} for the framework's,
 * {@see BackupConstants} for backup's own. Twelve names used to stand here as well as
 * there, with the same value in both places, and that cost a real drift: the registry
 * registered `test:cluster:inspect` under one constant while the command's getName()
 * answered with the other. The one name left is {@see self::COMMAND_PING}, and it is
 * not a duplicate of anything - see its own note.
 */
final class CommandConstants
{
    /** @var string Wire key: request/reply correlation id */
    public const string FIELD_CORRELATION_ID = 'correlationId';

    /** @var string Wire key: node holding the console connection; null outside a cluster */
    public const string FIELD_ORIGIN_NODE_ID = 'originNodeId';

    /** @var string Wire key: request command name */
    public const string FIELD_COMMAND = 'command';

    /** @var string Wire key: request/reply payload map */
    public const string FIELD_PAYLOAD = 'payload';

    /** @var string Wire key: reply status */
    public const string FIELD_STATUS = 'status';

    /** @var string Payload key: human-readable error message on a failed reply */
    public const string FIELD_MESSAGE = 'message';

    /** @var string Payload key: the daemon-minted connection identifier a drop request targets */
    public const string FIELD_ACCEPT_KEY = 'acceptKey';

    /** @var string Payload key: reply flag telling whether a live connection was found and dropped */
    public const string FIELD_DROPPED = 'dropped';

    /** @var string Payload key: session token of the browser whose sockets a liveness request targets */
    public const string FIELD_SESSION_TOKEN = 'sessionToken';

    /** @var string Payload key: liveness moment a request brings to now (probably-offline, close or check) */
    public const string FIELD_MOMENT = 'moment';

    /** @var string Payload key: reply count of the live sockets that took the liveness moment */
    public const string FIELD_SOCKETS = 'sockets';

    /** @var string Payload key: milliseconds a changed table window is held back by the test-only table lag */
    public const string FIELD_WINDOW_MS = 'windowMs';

    /** @var string Payload key: milliseconds a facet count is held back by the test-only table lag */
    public const string FIELD_FACETS_MS = 'facetsMs';

    /** @var string Payload key: wire key of the table whose windows the test-only table refusal refuses; empty when off */
    public const string FIELD_TABLE_KEY = 'tableKey';

    /** @var string Payload key: whether the test-only admin view mode lever turns the mode on (request and reply) */
    public const string FIELD_ENABLED = 'enabled';

    /** @var string Payload key: signed test-only shift applied to cluster clock probe answers, in milliseconds */
    public const string FIELD_SHIFT_MS = 'shiftMs';

    /** @var string Reply status: command handled successfully */
    public const string STATUS_OK = 'ok';

    /** @var string Reply status: command failed or was not recognized */
    public const string STATUS_ERROR = 'error';

    /**
     * The wire name of the transport health check; the daemon echoes the request payload.
     *
     * The one command name this class still declares, because it is the one that has no twin:
     * the operator types {@see CliCommands::DAEMON_PING} and what goes on the wire is `ping`.
     * Two different values, one for the terminal and one for the protocol, so naming both is
     * not saying the same thing twice.
     *
     * @var string Built-in command: transport health check; the daemon echoes the request payload
     */
    public const string COMMAND_PING = 'ping';

    /** @var string Request payload key: text a test client signal carries */
    public const string FIELD_TEXT = 'text';

    /** @var string Request payload key: database collection a test DB announcement names */
    public const string FIELD_COLLECTION = 'collection';

    /** @var string Request payload key: row id a test DB announcement names */
    public const string FIELD_ROW_ID = 'rowId';

    /** @var string Request payload key: settings key for a test DB write, read or analytics change count */
    public const string FIELD_SETTING_KEY = 'settingKey';

    /** @var string Request payload key: settings value a test DB write carries, or a read answers with */
    public const string FIELD_SETTING_VALUE = 'settingValue';

    /** @var string Reply payload key: the database server (its @@hostname) a test DB write went through */
    public const string FIELD_DATABASE_MEMBER = 'databaseMember';

    /** @var string Request and reply payload key: logical database name */
    public const string FIELD_DATABASE_NAME = 'databaseName';

    /** @var string Reply payload key: server connection id of the application session */
    public const string FIELD_DATABASE_CONNECTION_ID = 'databaseConnectionId';

    /** @var string Reply payload key: application session causal-read bitmask */
    public const string FIELD_WSREP_SYNC_WAIT = 'wsrepSyncWait';

    /** @var string Reply payload key: whether the application session allows dirty reads */
    public const string FIELD_WSREP_DIRTY_READS = 'wsrepDirtyReads';

    /** @var string Request payload key: set key a test RT write names */
    public const string FIELD_RT_SET_KEY = 'rtSetKey';

    /** @var string Request payload key: row id a test RT write names */
    public const string FIELD_RT_STATE_ID = 'rtStateId';

    /** @var string Request payload key: agent type a placement or restart request names */
    public const string FIELD_AGENT_TYPE = 'agentType';

    /** @var string Request payload key: agent index a placement or restart request names, or null */
    public const string FIELD_AGENT_INDEX = 'agentIndex';

    /** @var string Request and reply payload key: node hosting an agent */
    public const string FIELD_NODE_ID = 'nodeId';

    /** @var string Reply payload key: nullable registry name of the node hosting a restarted agent */
    public const string FIELD_NODE_NAME = 'nodeName';

    /** @var string Reply payload key: moment a node agent published its picture, in epoch milliseconds */
    public const string FIELD_REPORTED_AT = 'reportedAt';

    /** @var string Request and reply payload key: agent a restart answers with, or whose rule a test firing names */
    public const string FIELD_AGENT_ID = 'agentId';

    /** @var string Request payload key: name of the cron rule a test firing names */
    public const string FIELD_RULE_NAME = 'ruleName';

    /** @var string Request and reply payload key: exact cron schedule pause id */
    public const string FIELD_PAUSE_ID = 'pauseId';

    /** @var string Worker request key: cron schedule pause operation */
    public const string FIELD_CRON_SCHEDULE_OPERATION = 'operation';

    /** @var string Reply payload key: moment a cron rule fired, in epoch milliseconds */
    public const string FIELD_FIRED_AT = 'firedAt';

    /**
     * The prefix every test-only command name carries on the wire.
     *
     * The whole declaration since HIL-742, and the reason it is the one kept: a flag in a
     * registry is invisible to whoever reads a command name in a log line, a compose file, or
     * a review diff, and both holes this rule ever had were found in exactly those places.
     * {@see TestOnlyCommandRegistry} is where the prefix is read; a unit guard holds the other
     * direction, that a command refusing on production is named with it.
     *
     * @var string Wire-name prefix of a test-only command
     */
    public const string TEST_ONLY_PREFIX = 'test:';

    /**
     * How often a CLI client looks for the reply while it waits, in microseconds.
     *
     * The cadence belongs to the transport, not to any one command, and it lives
     * here rather than in CommandChannelClientTrait because PHP forbids reading a
     * trait constant without composing the trait — and the commands that poll by
     * hand do not compose it. The wait BUDGET is not a property of the command
     * either, and no longer pretends to be: it belongs to the LAYER that waits, and
     * all three layers of it are declared together in {@see CommandChannelWindows}.
     *
     * @var int Poll sleep between client ticks, in microseconds
     */
    public const int POLL_INTERVAL_US = 10000;
    public const string COMMAND_TEST_UPLOAD_POOL = CliCommands::CLUSTER_TEST_UPLOAD_POOL;

}
