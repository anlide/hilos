<?php

declare(strict_types=1);

namespace Hilos\Constants;

use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Auth\Throttle\Agent\AuthThrottleAgent;
use Hilos\Core\Agent\Hilos\AbstractHilosAnalyticsAgent;
use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\Analytics\AnalyticsJournalAgent;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Page\PageAccessGate;
use Hilos\Log\LogStoreAgent;
use Hilos\Notification\Library\AbstractNotificationsLibraryAgent;

/**
 * CliCommands - CLI command name constants.
 *
 * Defines all available CLI command names used throughout the framework.
 * Centralized command name management prevents typos and ensures consistency.
 * The shared `--db-index` option name lives here too: seven commands read it.
 */
final class CliCommands
{
    /** @var string Command: Show daemon status */
    public const string DAEMON_STATUS = 'daemon:status';

    /** @var string Command: Monitor daemon in real-time */
    public const string DAEMON_MONITOR = 'daemon:monitor';

    /** @var string Command: Ping the daemon over the command channel */
    public const string DAEMON_PING = 'daemon:ping';

    /**
     * Restart one running agent through its daemon (operator).
     *
     * Not test-only: an operator may need to replace an agent on a production node.
     *
     * @var string Command: Restart one agent
     */
    public const string AGENT_RESTART = 'agent:restart';

    /** Test-only forget of one live process's loaded ORM data. */
    public const string ORM_TEST_FORGET = 'test:orm:forget';

    /** @var string Command: List the cluster nodes the daemon knows about */
    public const string CLUSTER_NODES = 'cluster:nodes';

    /** @var string Command: Block new placements on a cluster node */
    public const string CLUSTER_CORDON = 'cluster:cordon';

    /** @var string Command: Allow new placements on a cluster node again */
    public const string CLUSTER_UNCORDON = 'cluster:uncordon';

    /** @var string Command to admit the current run of a prepared cluster node */
    public const string CLUSTER_JOIN = 'cluster:join';

    /** @var string Command: Give a vote to one master of the cluster */
    public const string CLUSTER_VOTE_GRANT = 'cluster:vote:grant';

    /** @var string Command: Remove the vote of one master of the cluster */
    public const string CLUSTER_VOTE_REVOKE = 'cluster:vote:revoke';

    /** @var string Command: Reload cluster config and re-announce the local node */
    public const string CLUSTER_RELOAD = 'cluster:reload';

    /** @var string Command: Issue a cluster certificate authority, printed as certificate then key */
    public const string CLUSTER_TLS_CA = 'cluster:tls:ca';

    /** @var string Command: Issue a node certificate signed by the cluster authority, printed as certificate then key */
    public const string CLUSTER_TLS_ISSUE = 'cluster:tls:issue';

    /** @var string Command: Print the cluster authority's certificate without its key, the trust file of every node */
    public const string CLUSTER_TLS_TRUST = 'cluster:tls:trust';

    /** @var string Command: Inspect the daemon's cluster/consensus/placement state (test-only) */
    public const string CLUSTER_TEST_INSPECT = 'test:cluster:inspect';

    /** @var string Command: Shift this node's cluster clock probe answers (test-only) */
    public const string CLUSTER_TEST_CLOCK_SHIFT = 'test:cluster:clock:shift';

    public const string CLUSTER_TEST_UPLOAD_POOL = 'test:cluster:upload-pool';

    /** @var string Command: Index an accept key as a browser attached to this node (test-only) */
    public const string CLUSTER_TEST_CLIENT_ATTACH = 'test:cluster:client:attach';

    /** @var string Command: Take an attached accept key back off this node (test-only) */
    public const string CLUSTER_TEST_CLIENT_DETACH = 'test:cluster:client:detach';

    /** @var string Command: Send a signal to one browser, wherever in the cluster it hangs (test-only) */
    public const string CLUSTER_TEST_CLIENT_SEND = 'test:cluster:client:send';

    /** @var string Command: Broadcast a signal to every browser of the cluster (test-only) */
    public const string CLUSTER_TEST_CLIENT_FANOUT = 'test:cluster:client:fanout';

    /** @var string Command: Announce a database row change to the other nodes (test-only) */
    public const string CLUSTER_TEST_DB_ANNOUNCE = 'test:cluster:db:announce';

    /** @var string Command: Write a probe row of the shared cluster database on one node (test-only) */
    public const string CLUSTER_TEST_DB_WRITE = 'test:cluster:db:write';

    /** @var string Command: Read a probe row as one node holds it (test-only) */
    public const string CLUSTER_TEST_DB_READ = 'test:cluster:db:read';

    /** @var string Command: Inspect an application database session (test-only) */
    public const string CLUSTER_TEST_DB_SESSION = 'test:cluster:db:session';

    /** @var string Command: Query a probe row without refreshing the local copy (test-only) */
    public const string CLUSTER_TEST_DB_QUERY = 'test:cluster:db:query';

    /** @var string Command: Write a row of a runtime set on one node, through its truth-source door (test-only) */
    public const string CLUSTER_TEST_RT_WRITE = 'test:cluster:rt:write';

    /** @var string Command: Delete a row of a runtime set on one node, through its truth-source door (test-only) */
    public const string CLUSTER_TEST_RT_DELETE = 'test:cluster:rt:delete';

    /** @var string Command: Ask the leader to place an agent, as addressing one does (test-only) */
    public const string CLUSTER_TEST_AGENT_PLACE = 'test:cluster:agent:place';

    /** @var string Command: Cancel one placement on the leader, whether its agent runs or still waits (test-only) */
    public const string CLUSTER_TEST_AGENT_CANCEL = 'test:cluster:agent:cancel';

    /** @var string Command: Send the probe ping from this node's sender probe to a numbered addressee (test-only) */
    public const string CLUSTER_TEST_SIGNAL_SEND = 'test:cluster:signal:send';

    /** @var string Command: Hold or release one resolved probe ping before peer admission (test-only) */
    public const string CLUSTER_TEST_SIGNAL_GATE = 'test:cluster:signal:gate';

    /** @var string Command: Control one local tab's remote page probe (test-only) */
    public const string CLUSTER_TEST_PAGE_GATE = 'test:cluster:page:gate';

    /** @var string Command: Hold or release hosted reader recovery from one peer session (test-only) */
    public const string CLUSTER_TEST_HOSTED_GATE = 'test:cluster:hosted:gate';

    /** @var string Command: Hold or release one Site MCP read reply before peer admission (test-only) */
    public const string CLUSTER_TEST_MCP_GATE = 'test:cluster:mcp:gate';

    /** @var string Command: Cut this node's working link to one peer node as a transport failure would (test-only) */
    public const string CLUSTER_TEST_LINK_CUT = 'test:cluster:link:cut';

    /** @var string Command: Show help information */
    public const string HELP = 'help';

    /** @var string Command: Apply pending migrations */
    public const string MIGRATION_UP = 'db:migration:up';

    /** @var string Command: Rollback migrations */
    public const string MIGRATION_DOWN = 'db:migration:down';

    /** @var string Command: Show migration status */
    public const string MIGRATION_STATUS = 'db:migration:status';

    /** @var string Command: Retry failed migration */
    public const string MIGRATION_RETRY = 'db:migration:retry';

    /** @var string Command: Release a rollout claim left by a dead holder */
    public const string MIGRATION_RELEASE = 'db:migration:release';

    /** @var string Command: Generate service trigger files for the change log */
    public const string CHANGE_LOG_GENERATE = 'db:change-log:generate';

    /** @var string Command: Age change-log receipts into an earlier month (test-only) */
    public const string CHANGE_LOG_TEST_AGE = 'test:change-log:age';

    /** @var string Command: Print every change-log archive batch as the archive owner sees it (test-only) */
    public const string CHANGE_LOG_TEST_BATCHES = 'test:change-log:batches';

    /** @var string Command: Forget one past month of the change log archive and journal (test-only) */
    public const string CHANGE_LOG_TEST_FORGET = 'test:change-log:forget';

    /** @var string Command: Pull missing framework migration sources into project tracks */
    public const string DB_FRAMEWORK_PULL = 'db:framework:pull';

    /** @var string Command: Create the composite framework baseline for the current project */
    public const string DB_FRAMEWORK_BASELINE = 'db:framework:baseline';

    /** @var string Command: Apply database seeds */
    public const string SEED_APPLY = 'db:seed:apply';

    /** @var string Command: Show database schema status */
    public const string DB_SCHEMA_STATUS = 'db:schema:status';

    /** @var string Command: Wait for MySQL to become ready */
    public const string DB_WAIT = 'db:wait';

    /** @var string Command: Reset test database (DROP, migrate, seed) */
    public const string DB_TEST_RESET = 'test:db:reset';

    /** @var string Command: Empty the log root - rotation archive, staging and live files (test-only) */
    public const string LOGS_TEST_RESET = 'test:logs:reset';

    /** @var string Command: Empty the stand's published files directory, so stored bytes do not outlive their rows (test-only) */
    public const string FILES_TEST_RESET = 'test:files:reset';

    /** @var string Command: Reset the whole test stand - logs, backups, published files, then the database (test-only) */
    public const string STAND_TEST_RESET = 'test:stand:reset';

    /** @var string Command: Expire an active auth verification challenge (test-only) */
    public const string VERIFICATION_TEST_EXPIRE = 'test:verification:expire';

    /** @var string Command: Age every code of one address past retention and sweep now (test-only) */
    public const string VERIFICATION_TEST_SWEEP = 'test:verification:sweep';

    /** @var string Command: End one address's resend pause and move a browser line's countdown to now (test-only) */
    public const string VERIFICATION_TEST_END_PAUSE = 'test:verification:end-pause';

    /** @var string Command: Age a live session's expiry into the past by its cookie token (test-only) */
    public const string SESSION_TEST_EXPIRE = 'test:session:expire';

    /** @var string Command: Write a settings row for a key the catalog does not carry (test-only) */
    public const string ORPHAN_TEST_CREATE = 'test:orphan:create';

    /** @var string Command: Delete the settings row of a key the catalog does not carry (test-only) */
    public const string ORPHAN_TEST_DELETE = 'test:orphan:delete';

    /** @var string Command: Write the example catalog key's override row (test-only) */
    public const string SETTING_OVERRIDE_TEST_CREATE = 'test:setting-override:create';

    /** @var string Command: Delete the example catalog key's override row (test-only) */
    public const string SETTING_OVERRIDE_TEST_DELETE = 'test:setting-override:delete';

    /** @var string Command: Write a batch of example settings keys through the settings library, one write per pair (test-only) */
    public const string SETTINGS_TEST_WRITE = 'test:settings:write';

    /** Capture the exact settings row state on a stand. */
    public const string SETTINGS_TEST_SNAPSHOT = 'test:settings:snapshot';

    /** Restore the exact settings row state on a stand. */
    public const string SETTINGS_TEST_RESTORE = 'test:settings:restore';

    /** Channel-only raw provider capture; never exposed by a terminal command. */
    public const string OAUTH_PROVIDER_TEST_SNAPSHOT = 'test:oauth-provider:snapshot';

    /** Channel-only exact provider cleanup; credentials stay out of argv and stdout. */
    public const string OAUTH_PROVIDER_TEST_RESTORE = 'test:oauth-provider:restore';

    /** @var string Command: Publish a Status heartbeat aged past the reader's stale limit and hold the owner's publication (test-only) */
    public const string STATUS_TEST_HEARTBEAT_STALE = 'test:status:heartbeat:stale';

    /** @var string Command: Release the Status publication hold and publish a heartbeat now (test-only) */
    public const string STATUS_TEST_HEARTBEAT_NOW = 'test:status:heartbeat:now';

    /** @var string Command: Move an announced maintenance work's start to now, by its public id (test-only) */
    public const string STATUS_TEST_WORK_START = 'test:status:work:start';

    /** Removes one test-owned closed silence period through the Status owner. */
    public const string STATUS_TEST_SILENCE_REMOVE = 'test:status:silence:remove';

    /** @var string Command: Verify stored backup archives against their recorded checksums */
    public const string BACKUP_VERIFY = 'backup:verify';

    /** @var string Command: Restore a stored backup into the configured databases */
    public const string BACKUP_RESTORE = 'backup:restore';

    /** @var string Command: Age a stored backup's sidecar createdAt into the past (test-only) */
    public const string BACKUP_TEST_AGE = 'test:backup:age';

    /** @var string Command: Force a backup retention prune through the live agent (test-only) */
    public const string BACKUP_TEST_PRUNE = 'test:backup:prune';

    /** @var string Command: Force a backup shipping pass through the live agent (test-only) */
    public const string BACKUP_TEST_SHIP = 'test:backup:ship';

    /** @var string Command: Force a scheduled backup through the live agent (test-only) */
    public const string BACKUP_TEST_RUN_SCHEDULE = 'test:backup:run-schedule';

    /** @var string Command: Empty the backup root, so the history starts at nothing (test-only) */
    public const string BACKUP_TEST_RESET = 'test:backup:reset';

    /** @var string Command: Force-close a live WebSocket connection by acceptKey (test-only) */
    public const string CONNECTION_TEST_DROP = 'test:connection:drop';

    /** @var string Command: Bring a liveness moment of one browser's sockets on this node to now (test-only) */
    public const string CONNECTION_TEST_LIVENESS = 'test:connection:liveness';

    /** @var string Command: Publish this node's Daemon picture now, with fresh master frames (test-only) */
    public const string DAEMON_TEST_NODE_REPORT = 'test:daemon:node:report';

    /** @var string Command: Fire one cron rule once now by its ordinary path; the schedule does not move (test-only) */
    public const string CRON_TEST_FIRE = 'test:cron:fire';

    /** @var string Command: Pause the natural schedule of a current cron rule (test-only) */
    public const string CRON_TEST_PAUSE = 'test:cron:pause';

    /** @var string Command: Cancel one exact cron schedule pause (test-only) */
    public const string CRON_TEST_CANCEL_PAUSE = 'test:cron:cancel-pause';

    /** @var string Command: Hold table windows and facet counts back by an artificial lag (test-only) */
    public const string TABLE_TEST_LAG = 'test:table:lag';

    /** @var string Command: Refuse the windows of one table, as if they could not be built (test-only) */
    public const string TABLE_TEST_REFUSE = 'test:table:refuse';

    /** @var string Command: Turn the admin view mode of this node on or off until it restarts (test-only) */
    public const string ADMIN_VIEW_MODE_TEST = 'test:admin-view-mode';

    /** @var string Command: Resolve an LLM profile and optionally probe its endpoint */
    public const string LLM_PING = 'llm:ping';

    /** @var string Command: Bulk-seed N fixture users with password identities (test-only) */
    public const string USER_TEST_SEED = 'test:user:seed';

    /** @var string Command: Create one verified fixture user through its owner (test-only) */
    public const string USER_TEST_CREATE = 'test:user:create';

    /** @var string Command: Bind an anonymous fixture session through its owner (test-only) */
    public const string SESSION_TEST_BIND = 'test:session:bind';

    /**
     * Echo a payload back through the whole command round-trip (test-only).
     *
     * Proves the transport rather than any feature: the CLI parks on the command socket, the
     * daemon routes the name to {@see AbstractHilosIndexAgent}, and the agent answers with the
     * payload it was handed. Routed to the index agent because it is the framework-owned worker
     * every installation has, whatever features it declares, so an operator can ask any project
     * whether its channel is alive.
     *
     * @var string Command: Echo a message back through the daemon command channel (test-only)
     */
    public const string COMMAND_TEST_ECHO = 'test:command:echo';

    /** @var string Command: Bulk-seed N notification rows for one fixture user (test-only) */
    public const string NOTIFICATION_TEST_SEED = 'test:notification:seed';

    /**
     * Emit one durable notification to a user through the live daemon (test-only).
     *
     * Doubles as the command-channel wire name routed to
     * {@see AbstractNotificationsLibraryAgent}: unlike the backup pair, the CLI name and the
     * wire name are one string because there is exactly one route for it. It stood on
     * {@see AbstractHilosIndexAgent} until HIL-771, for want of an agent that owned the
     * notification tables; now that one exists, the command is answered where the row is
     * written, and the id it reports names a row its own answerer wrote.
     *
     * @var string Command: Emit one notification to a user through the live daemon (test-only)
     */
    public const string NOTIFICATION_TEST_EMIT = 'test:notification:emit';

    /** Inspect the exact recipient and title through the live notifications library (test-only). */
    public const string NOTIFICATION_TEST_INSPECT = 'test:notification:inspect';

    /** Remove one terminal notification through its personal owner (test-only). */
    public const string NOTIFICATION_TEST_CLEANUP = 'test:notification:cleanup';

    /**
     * Forget every anti-abuse counter and stored block (test-only).
     *
     * Doubles as the command-channel wire name routed to {@see AuthThrottleAgent}, the same
     * one-string arrangement {@see self::NOTIFICATION_TEST_EMIT} uses: there is exactly one
     * route for it. It has to reach the agent rather than clear the table from the CLI
     * because the counters are the agent's runtime state, which no other process holds.
     *
     * @var string Command: Forget every anti-abuse counter and stored block (test-only)
     */
    public const string THROTTLE_TEST_RESET = 'test:throttle:reset';

    /**
     * Carry out one standing account-deletion request immediately (test-only).
     *
     * Doubles as the command-channel wire name routed to
     * {@see AbstractSessionsLibraryAgent}, the same one-string arrangement
     * {@see self::NOTIFICATION_TEST_EMIT} uses: there is exactly one route for it. The
     * session holder owns the erasure and already borrows the update right on the request,
     * so aging and carrying it out happen in the same process as the scheduled sweep.
     *
     * @var string Command: Carry out one standing account-deletion request (test-only)
     */
    public const string ACCOUNT_TEST_FORCE_PURGE = 'test:account:force-purge';

    /** Local worker account-erasure test probe. */
    public const string ACCOUNT_TEST_OPERATION_PROBE = 'test:account:operation-probe';

    /**
     * Make a person hold an exact revision of a legal document (test-only).
     *
     * Doubles as the command-channel wire name routed to {@see AbstractUsersLibraryAgent},
     * the same one-string arrangement {@see self::NOTIFICATION_TEST_EMIT} uses: there is
     * exactly one route for it. The users library is the single writer of acceptance records
     * and publishes the person's agreements state after changes.
     *
     * @var string Command: Make a person hold an exact revision of a legal document (test-only)
     */
    public const string LEGAL_TEST_HOLD = 'test:legal:hold';

    /** Create a language fixture through its owner (test-only). */
    public const string I18N_TEST_LANGUAGE_CREATE = 'test:i18n:language:create';

    /** Create a country fixture through its owner (test-only). */
    public const string I18N_TEST_COUNTRY_CREATE = 'test:i18n:country:create';

    /** Create a locale fixture through its owner (test-only). */
    public const string I18N_TEST_LOCALE_CREATE = 'test:i18n:locale:create';

    /** Clear a language fixture and its dependent rows through its owner (test-only). */
    public const string I18N_TEST_LANGUAGE_CLEAR = 'test:i18n:language:clear';

    /** Clear a country fixture and its dependent rows through its owner (test-only). */
    public const string I18N_TEST_COUNTRY_CLEAR = 'test:i18n:country:clear';

    /** Clear a locale fixture and its dependent rows through its owner (test-only). */
    public const string I18N_TEST_LOCALE_CLEAR = 'test:i18n:locale:clear';

    /**
     * Create and enable a known language through the i18n library (test-only).
     *
     * The CLI process has no write ownership; the library answers this command over the
     * command channel and makes the row available for language-page tests.
     *
     * @var string Command: Create and enable a built-in language (test-only)
     */
    public const string I18N_TEST_LANGUAGE_ON = 'test:i18n:language:on';

    /**
     * Create and disable a known language through the i18n library (test-only).
     *
     * The CLI process has no write ownership; the library answers over the command channel.
     *
     * @var string Command: Create and disable a built-in language (test-only)
     */
    public const string I18N_TEST_LANGUAGE_OFF = 'test:i18n:language:off';

    /**
     * Remove a built-in test language through its owner and existing item action.
     *
     * @var string Command: Delete a built-in language fixture (test-only)
     */
    public const string I18N_TEST_LANGUAGE_DELETE = 'test:i18n:language:delete';

    /** Create the fixed language names fixture through its owner (test-only). */
    public const string I18N_TEST_LANGUAGE_NAMES_SEED = 'test:i18n:language-names:seed';

    /** Clear the fixed language names fixture through its owner (test-only). */
    public const string I18N_TEST_LANGUAGE_NAMES_CLEAR = 'test:i18n:language-names:clear';

    /**
     * Remove a non-default built-in countryless locale fixture through its owner.
     *
     * @var string Command: Delete a countryless locale fixture (test-only)
     */
    public const string I18N_TEST_LOCALE_DELETE = 'test:i18n:locale:delete';

    /**
     * Create and enable a known locale, countryless or as a language-COUNTRY pair, through the i18n library (test-only).
     *
     * The CLI process has no write ownership; the library answers over the command channel.
     *
     * @var string Command: Create and enable a built-in locale (test-only)
     */
    public const string I18N_TEST_LOCALE_ON = 'test:i18n:locale:on';

    /**
     * Create and switch off a known country through the i18n library (test-only).
     *
     * The CLI process has no write ownership; the library answers over the command channel.
     *
     * @var string Command: Switch off a built-in country (test-only)
     */
    public const string I18N_TEST_COUNTRY_OFF = 'test:i18n:country:off';

    /**
     * Create and switch on a known country through the i18n library (test-only).
     *
     * The CLI process has no write ownership; the library answers over the command channel.
     *
     * @var string Command: Switch on a built-in country (test-only)
     */
    public const string I18N_TEST_COUNTRY_ON = 'test:i18n:country:on';

    /**
     * Wire name routed to {@see AbstractSessionsLibraryAgent}, which looks up a connection's
     * country at the handshake (HIL-2311). While set, every new connection's country is this
     * code and the IP-to-country file is not read; null removes it. Test-only.
     *
     * @var string Command: Set the country new connections are read as (test-only)
     */
    public const string I18N_TEST_CONNECTION_COUNTRY = 'test:i18n:connection-country';

    /**
     * Set a country's switch and default locale through the i18n library (test-only).
     *
     * The reply names what it found, so cleanup restores it. The CLI process has no
     * write ownership; the library answers over the command channel.
     *
     * @var string Command: Set a country's switch and default locale (test-only)
     */
    public const string I18N_TEST_COUNTRY_SET = 'test:i18n:country:set';

    /** Create the fixed country names fixture through its owning library (test-only). */
    public const string I18N_TEST_COUNTRY_NAMES_SEED = 'test:i18n:country-names:seed';

    /** Clear the fixed country names fixture through its owning library (test-only). */
    public const string I18N_TEST_COUNTRY_NAMES_CLEAR = 'test:i18n:country-names:clear';

    /** Channel-only install of the whole i18n example through its owning library; never exposed by a terminal command. */
    public const string I18N_TEST_EXAMPLE_INSTALL = 'test:i18n:example:install';

    /** Channel-only teardown of the i18n example by the codes its install replied; never exposed by a terminal command. */
    public const string I18N_TEST_EXAMPLE_CLEAR = 'test:i18n:example:clear';

    /**
     * Bring the catalog update agent's due moment to now (test-only).
     *
     * The catalog update agent holds that moment and answers this command. A missing or future
     * moment moves to now; one that has already arrived stays.
     */
    public const string I18N_TEST_CATALOG_DUE = 'test:i18n:catalog:due';

    /** Create a contact block fixture through the live contacts library (test-only). */
    public const string CONTACTS_TEST_BLOCK_CREATE = 'test:contacts:block:create';

    /** Clear a contact block fixture and its contacts through the live contacts library (test-only). */
    public const string CONTACTS_TEST_BLOCK_CLEAR = 'test:contacts:block:clear';

    /** Create a contact fixture through the live contacts library (test-only). */
    public const string CONTACTS_TEST_CONTACT_CREATE = 'test:contacts:contact:create';

    /** Clear a contact fixture through the live contacts library (test-only). */
    public const string CONTACTS_TEST_CONTACT_CLEAR = 'test:contacts:contact:clear';

    /**
     * Append lines to this node's own log through the live daemon (test-only).
     *
     * Doubles as the command-channel wire name routed to {@see LogStoreAgent}, the same
     * one-string arrangement {@see self::NOTIFICATION_TEST_EMIT} uses: there is exactly one
     * route for it. It is answered by the agent that owns the node's log directory, so the
     * line a caller asks for is written by the very process an operator watches - the agent
     * prints it, the master files it, and a follower sees it arrive the way any other agent
     * line does. Writing the file from the CLI process instead would prove only that a file
     * grew.
     *
     * @var string Command: Append lines to this node's log through the live daemon (test-only)
     */
    public const string LOG_TEST_APPEND = 'test:log:append';

    /**
     * Rotate this node's live logs now, the way an axis of the rotation policy does (test-only).
     *
     * Doubles as the command-channel wire name routed to {@see LogStoreAgent}, the one owner of
     * the node's log directory. It brings the moment an axis fires to now: the same attempt, the
     * cleanup of confirmed batches that rides it, and the index walked and sent at once, so a
     * test does not wait for a schedule, an age or a size. No axis changes, and no cron receipt
     * is written.
     *
     * @var string Command: Rotate this node's live logs now through the live daemon (test-only)
     */
    public const string LOGS_TEST_ROTATE = 'test:logs:rotate';

    /**
     * Walk this node's whole log store and send its index now (test-only).
     *
     * Doubles as the command-channel wire name routed to {@see LogStoreAgent}. It brings the
     * full walk and the index frame to now, even when the walk finds nothing new, so a test does
     * not wait out the walk intervals or the keepalive. The intervals themselves do not change.
     *
     * @var string Command: Walk this node's log store and send its index now (test-only)
     */
    public const string LOGS_TEST_WALK = 'test:logs:walk';

    /**
     * Rotate this node's open analytics journal file now (test-only).
     *
     * Doubles as the command-channel wire name routed to {@see AnalyticsJournalAgent}, the one
     * owner of the node's journal. It brings the rotation by age to now: the open file becomes
     * ready and the writer is told, exactly as when the file grows old, so a test does not wait
     * the production period out. The period itself does not change.
     *
     * @var string Command: Rotate this node's open analytics journal file now (test-only)
     */
    public const string ANALYTICS_TEST_ROTATE = 'test:analytics:rotate';

    /** @var string Command: Count stored browser entries matching the supplied keys and source (test-only) */
    public const string ANALYTICS_TEST_BROWSER_ENTRY = 'test:analytics:browser-entry';

    /**
     * Compare a loaded sessionless HTTP request with a test probe.
     *
     * Doubles as the command-channel wire name routed to {@see AbstractHilosAnalyticsAgent}.
     *
     * @var string Command: Compare a loaded sessionless HTTP request with a test probe
     */
    public const string ANALYTICS_TEST_SESSIONLESS_REQUEST = 'test:analytics:sessionless-request';

    /** @var string Command: Count loaded analytics changes for one test setting (test-only) */
    public const string ANALYTICS_TEST_SETTING_CHANGES = 'test:analytics:setting-changes';

    /**
     * Enter protected mode through the live initiator agent (test-only).
     *
     * Doubles as the command-channel wire name routed to the agents that declare it
     * ({@see AbstractHilosIndexAgent} and its subclasses), the same
     * one-string arrangement {@see self::NOTIFICATION_TEST_EMIT} uses. The freeze has
     * exactly one entry and this command does not add a second: it asks an agent to
     * call the same request every production initiator calls.
     *
     * @var string Command: Enter protected mode through the live initiator agent (test-only)
     */
    public const string PROTECTED_MODE_TEST_ENTER = 'test:protected-mode:enter';

    /**
     * End the operation and open the verification window, through the initiator agent (test-only).
     *
     * Named `leave` because it is what a test calls when the operation it froze the node for is
     * over - the same moment production reaches. It no longer opens the system: that step is
     * {@see self::PROTECTED_MODE_TEST_OPEN}, exactly as it is a separate operator command in
     * production.
     *
     * @var string Command: End the operation and open the verification window (test-only)
     */
    public const string PROTECTED_MODE_TEST_LEAVE = 'test:protected-mode:leave';

    /**
     * Open the system to everyone from the verification window, through the initiator (test-only).
     *
     * The test path's own explicit open. It cannot be {@see self::PROTECTED_MODE_OPEN}: a command
     * routes to exactly one agent type per project, that one belongs to the agent that initiates
     * a real operation, and the freeze may only be driven by the agent the row records as its
     * initiator - which on the test path is this driver's carrier.
     *
     * @var string Command: Open the system to everyone from the verification window (test-only)
     */
    public const string PROTECTED_MODE_TEST_OPEN = 'test:protected-mode:open';

    /** @var string Enter a test freeze through the live backup agent */
    public const string BACKUP_TEST_FREEZE_ENTER = 'test:backup:freeze-enter';

    /** @var string End the backup agent's test freeze into the verification window */
    public const string BACKUP_TEST_FREEZE_LEAVE = 'test:backup:freeze-leave';

    /** @var string Lift a test freeze through its initiating backup agent */
    public const string BACKUP_TEST_FREEZE_OPEN = 'test:backup:freeze-open';

    /**
     * Mint one pass into the verification window and print it, through the initiator (test-only).
     *
     * The test path's own mint, and it has to exist: the operator's {@see self::PROTECTED_MODE_PASS}
     * belongs to the agent that runs real operations, and a freeze may only be driven by the agent
     * the row records as its initiator - which on the test path is this driver's carrier. Both names
     * are answered by the same handler and mint through the same request, so nothing about what a
     * pass is differs between the two.
     *
     * @var string Command: Mint one pass into the verification window and print it (test-only)
     */
    public const string PROTECTED_MODE_TEST_PASS = 'test:protected-mode:pass';

    /**
     * Close the system back from the verification window, through the initiator (test-only).
     *
     * The test path's own close, for the reason its own mint exists: the operator's
     * {@see self::PROTECTED_MODE_CLOSE} belongs to the agent that runs real operations, and a
     * freeze may only be driven by the agent the row records as its initiator - which on the
     * test path is this driver's carrier. Both names are answered by the same handler and
     * refreeze through the same request, so the second exit out of the window behaves the same
     * whichever name asked for it.
     *
     * Not a teardown lever: {@see self::PROTECTED_MODE_TEST_OPEN} stays the unconditional one,
     * because it lifts from any phase while this is refused outside the window.
     *
     * @var string Command: Close the system back from the verification window (test-only)
     */
    public const string PROTECTED_MODE_TEST_CLOSE = 'test:protected-mode:close';

    /**
     * Print this node's protected-mode snapshot as JSON.
     *
     * Answered synchronously by the master, so unlike the drive commands above it is
     * never routed to an agent: during a freeze every agent but the initiator is
     * stopped, so an agent-answered inspector would go silent in exactly the phase
     * it exists to report on. The `test:` prefix was deliberately dropped because
     * that prefix is the test-only declaration, while a re-ask must work in production.
     *
     * @var string Command: Print this node's protected-mode snapshot as JSON
     */
    public const string PROTECTED_MODE_INSPECT = 'protected-mode:inspect';

    /**
     * Mint one pass into the verification window and print it (operator).
     *
     * Not test-only: the three commands below are how a human ends a real destructive operation,
     * and they run on production. Answered by the initiator agent, which is the only party the
     * freeze row authorizes to drive it.
     *
     * @var string Command: Mint one pass into the verification window and print it
     */
    public const string PROTECTED_MODE_PASS = 'protected-mode:pass';

    /** @var string Command: Open the system to everyone, ending the verification window */
    public const string PROTECTED_MODE_OPEN = 'protected-mode:open';

    /** @var string Command: Close the system again from the verification window, voiding every pass */
    public const string PROTECTED_MODE_CLOSE = 'protected-mode:close';

    /**
     * Close the system to visitors with the manual maintenance screen (operator).
     *
     * Not test-only: the three commands below are how an operator closes and opens the system
     * by hand from a terminal, and they run on production. Answered by the index agent, which is
     * the initiator of the manual maintenance window. Their names are distinct from
     * protected-mode:* (restore/BackupAgent) and test:protected-mode:* because every command is
     * routed to a single agent type.
     *
     * @var string Command: Close the system to visitors with the manual maintenance screen
     */
    public const string MAINTENANCE_ENABLE = 'maintenance:enable';

    /** @var string Command: Open the system again from the manual maintenance window */
    public const string MAINTENANCE_DISABLE = 'maintenance:disable';

    /** @var string Command: Mint one pass into the manual maintenance window and print it */
    public const string MAINTENANCE_PASS = 'maintenance:pass';

    /**
     * Grant a user the admin flag that opens the Hilos admin pages (operator).
     *
     * Not test-only: an installation with no admin has no way into `/hilos/*` at all
     * ({@see PageAccessGate} closes those pages until a project answers
     * {@see BrowserContext::isAdmin}), so this is how the first one is made. Doubles as
     * the command-channel wire name routed to {@see AbstractHilosIndexAgent}, the same
     * one-string arrangement {@see self::NOTIFICATION_TEST_EMIT} uses: there is exactly
     * one route for it. It reaches an agent rather than writing the row from the CLI
     * because the grant also has to tell the user's live connections, and only a worker
     * holds them.
     *
     * @var string Command: Grant a user the Hilos admin flag
     */
    public const string ADMIN_GRANT = 'admin:grant';

    /** @var string Command: Take the Hilos admin flag away from a user */
    public const string ADMIN_REVOKE = 'admin:revoke';

    /**
     * Make one browser session an administrator, minting its user when it has none (operator).
     *
     * The command {@see self::ADMIN_GRANT} needs and does not have: it flags a user row that
     * already exists, and a fresh installation has no way to make the first one. This names a
     * SESSION by its cookie token instead, so the operator can point at the browser in front
     * of him rather than at an id he has no admin surface to look up.
     *
     * Routed to the sessions library - {@see AbstractSessionsLibraryAgent} -
     * because the operation ends in a session bind, and the session's runtime connections and
     * handshake payload belong there. A project mounts it by naming it in that agent's
     * AGENT_COMMANDS; one that does not simply never answers it.
     *
     * @var string Command: Make a browser session an administrator
     */
    public const string ADMIN_CREATE = 'admin:create';

    /**
     * Make one browser session act as another user, keeping the administrator behind it (operator).
     *
     * Routed to the sessions library - {@see AbstractSessionsLibraryAgent} - for the reason
     * {@see self::ADMIN_CREATE} is: the operation ends in a session bind, and the mark that says
     * who is acting for whom is a column of that session. A project mounts it by naming it in
     * that agent's AGENT_COMMANDS and answering the one question the framework cannot -
     * whether the administrator may act as this user.
     *
     * @var string Command: Make a browser session act as another user
     */
    public const string IMPERSONATE_START = 'impersonate:start';

    /** @var string Command: Return an impersonating session to the administrator behind it */
    public const string IMPERSONATE_STOP = 'impersonate:stop';

    /**
     * Fold one populated account into another, moving its ways in (operator).
     *
     * Routed to the sessions library beside the impersonation pair, because the merge ends in
     * the loser's live sessions being signed out, and those sessions are that agent's. The
     * project's half is the rows only it knows about - in a chat, the messages.
     *
     * @var string Command: Merge one account into another
     */
    public const string ACCOUNT_MERGE = 'account:merge';

    /**
     * Lift a person's second-factor app-code lock, with its step and the miss count (operator, HIL-1285).
     *
     * Not test-only: a guesser who knows the password can lock the owner's app codes, and this
     * is the operator's way to let the owner back in. Routed to the users library, which checks
     * the codes and writes the person's row they are counted on.
     *
     * @var string Command: Lift a person's second-factor app-code lock
     */
    public const string SECOND_FACTOR_UNLOCK = 'second-factor:unlock';

    /**
     * Put a value under a cataloged setting key (operator, HIL-1514).
     *
     * Not test-only: an operator may set any cataloged setting key directly from the console.
     * Routed to the settings library, which is the only writer of settings.
     *
     * @var string Command: Set a setting value
     */
    public const string SETTINGS_SET = 'settings:set';

    /**
     * Return a cataloged setting key to its catalog default (operator, HIL-1514).
     *
     * Not test-only: an operator may reset an override directly from the console.
     * Routed to the settings library, which is the only writer of settings.
     *
     * @var string Command: Reset a setting to its catalog default
     */
    public const string SETTINGS_RESET = 'settings:reset';

    /**
     * `--db-index` option name shared by the commands that select a database connection.
     *
     * An option name, not a command name: seven commands read it, so the spelling has one home.
     *
     * @var string Option name without the leading dashes
     */
    public const string OPTION_DB_INDEX = 'db-index';
}
