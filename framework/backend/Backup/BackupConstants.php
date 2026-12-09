<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Core\Daemon\Cron\CronRule;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Schema\TablesWithoutEntityProvider;
use Hilos\Runtime\State\Item\RestoreRuntime;

/**
 * BackupConstants - the cross-process vocabulary shared by the backup supervisor and child.
 *
 * The supervisor spawns `php <cli> backup:run <id> --scope=<scope>`; the project registers
 * a CLI command under {@see RUN_COMMAND} and parses {@see SCOPE_OPTION}. Both sides read
 * these constants so the argv the supervisor builds and the name/option the child expects
 * can never drift apart.
 */
final class BackupConstants
{
    /** Prefix of the terminal failure recorded when no import child ran. */
    public const string RESTORE_IMPORT_NOT_STARTED = 'Import did not start.';

    /** CLI command name the supervisor spawns; the project registers a command under this name. */
    public const string RUN_COMMAND = 'backup:run';

    /** `--scope` option name shared by the supervisor's argv and the child command parser. */
    public const string SCOPE_OPTION = 'scope';

    /** `--stage` option name: the {@see BackupRunStage} a staged child runs; a run without it does the whole copy. */
    public const string STAGE_OPTION = 'stage';

    /**
     * `--migration-index` option name: the migration level to restore a schema archive at.
     *
     * Named here rather than in the command because three sides say it - the operator's CLI, the
     * argv the supervisor builds for the restore child, and the refusal text that tells an
     * operator to re-run with it ({@see RestoreMigrationGuard::resolveLevel()}). A refusal naming
     * an option the parser no longer knows is worse than no recipe at all.
     */
    public const string MIGRATION_INDEX_OPTION = 'migration-index';

    /**
     * Command-channel wire name routing a forced retention prune to {@see BackupAgent}
     * (test-only `test:backup:prune`, HIL-320). Declared on the agent's AGENT_COMMANDS.
     */
    public const string PRUNE_COMMAND = 'test:backup:prune';

    /**
     * Command-channel wire name routing a forced scheduled backup to {@see BackupAgent}
     * (test-only `test:backup:run-schedule`, HIL-320). Declared on the agent's AGENT_COMMANDS.
     */
    public const string RUN_SCHEDULE_COMMAND = 'test:backup:run-schedule';

    /**
     * Command-channel wire name forcing a full shipping pass through {@see BackupAgent}
     * (test-only `test:backup:ship`). Declared on the agent's AGENT_COMMANDS.
     *
     * Test-only for the same reason `test:backup:prune` is: the pass happens on its own on a
     * tick, and an integration run must not wait for one.
     */
    public const string SHIP_COMMAND = 'test:backup:ship';

    /** Reply key: number of backups the forced shipping pass copied off the machine. */
    public const string FIELD_SHIPPED_COUNT = 'shippedCount';

    /** Reply key: number of transfers the forced shipping pass failed to complete. */
    public const string FIELD_SHIP_FAILED_COUNT = 'shipFailedCount';

    /** `--at=<ISO-8601>` option: the explicit createdAt the age fixture writes into a sidecar. */
    public const string AT_OPTION = 'at';

    /** `--days=<N>` option: the age fixture writes a createdAt N days before now. */
    public const string DAYS_OPTION = 'days';

    /**
     * Request payload key: the explicit ISO-8601 createdAt the age fixture writes into a sidecar.
     *
     * Distinct from {@see AT_OPTION}, which names the same thing on the operator's command line:
     * one is what a human types, the other is what goes on the wire, and they are free to diverge.
     */
    public const string FIELD_AGE_AT = 'ageAt';

    /** Request payload key: the age fixture writes a createdAt this many days before now. */
    public const string FIELD_AGE_DAYS = 'ageDays';

    /** Reply key: number of backups the forced prune removed. */
    public const string FIELD_PRUNED_COUNT = 'prunedCount';

    /** Request payload key: the schedule entry name a forced run-schedule resolves to a scope. */
    public const string FIELD_SCHEDULE_NAME = 'name';

    /** Reply key: the id of the backup a forced run-schedule started. */
    public const string FIELD_BACKUP_ID = 'backupId';

    /** Reply key: the scope value of the backup a forced run-schedule started. */
    public const string FIELD_SCOPE = 'scope';

    /**
     * Backup catalog key under which a project declares its reference-object registry.
     *
     * The value at this key is `array<int, list<class-string>>`: reference/seed Entity or
     * Object collection classes keyed by connection index. {@see BackupReferenceRegistry}
     * reads it to keep those tables' rows under the schema-seed scope.
     */
    public const string CATALOG_REFERENCES = 'references';

    /**
     * Backup catalog key under which a project declares its backup schedule.
     *
     * The value at this key is `list<array<string, mixed>>`: one entry per scheduled backup,
     * each `{name, cron, scope, mechanism}`. {@see BackupSchedule} reads it; an absent or
     * empty schedule falls back to the single default entry
     * ({@see DEFAULT_SCHEDULE_NAME}/{@see DEFAULT_SCHEDULE_CRON}).
     */
    public const string CATALOG_SCHEDULE = 'schedule';

    /**
     * Backup catalog key under which a project names its tables that live outside the ORM.
     *
     * The value at this key is `array<int, class-string<TablesWithoutEntityProvider>>`: provider
     * classes keyed by connection index. The class answers both questions such a table has
     * nowhere else to answer - which live tables are unmapped on purpose, and what of them is
     * personal data. A table with an Entity needs nothing here: it carries its own verdict in
     * {@see Entity::META_PII} / {@see Entity::META_PII_NOT_PERSONAL}.
     */
    public const string CATALOG_TABLES_WITHOUT_ENTITY = 'tablesWithoutEntity';

    /**
     * Replacement written by {@see AnonymizationStrategy::MASK}.
     *
     * Deliberately legible rather than random: a developer reading a restored staging row
     * has to see that the value was removed, not wonder what it used to say.
     */
    public const string ANONYMIZATION_MASK = '[redacted]';

    /** Schedule entry key: the unique job name (also the daemon-mechanism cron signal name). */
    public const string SCHEDULE_NAME = 'name';

    /** Schedule entry key: the five-field cron expression (project time zone). */
    public const string SCHEDULE_CRON = 'cron';

    /** Schedule entry key: the {@see BackupScope} value the run captures. */
    public const string SCHEDULE_SCOPE = 'scope';

    /** Schedule entry key: the {@see BackupScheduleMechanism} value; absent means agent. */
    public const string SCHEDULE_MECHANISM = 'mechanism';

    /** Default schedule entry name used when a project declares no schedule. */
    public const string DEFAULT_SCHEDULE_NAME = CronRule::FRAMEWORK_NAME_PREFIX . 'backup_daily_full';

    /** Default schedule cron: a daily full backup at 03:00 server time. */
    public const string DEFAULT_SCHEDULE_CRON = '0 3 * * *';

    /**
     * Command-channel wire name asking {@see BackupAgent} to run a restore (HIL-274).
     * Declared on the agent's AGENT_COMMANDS; the reply is accepted/refused, the restore
     * itself runs asynchronously under protected mode.
     */
    public const string RESTORE_REQUEST_COMMAND = 'backup:restore-request';

    /**
     * Command-channel wire name asking {@see BackupAgent} for a snapshot of the
     * restore runtime row; the CLI monitor polls it until the run reaches a terminal
     * outcome. Declared on the agent's AGENT_COMMANDS.
     */
    public const string RESTORE_STATUS_COMMAND = 'backup:restore-status';

    /**
     * CLI command name the restore supervisor spawns as its child
     * (`php <cli> backup:restore-run <id> --scope= --decision=`); the project registers a
     * command under this name, exactly as it does for {@see RUN_COMMAND}.
     */
    public const string RESTORE_RUN_COMMAND = 'backup:restore-run';

    /**
     * Restore status reply keys, bound to the runtime row's own field names
     * ({@see RestoreRuntime}): the reply is that row's snapshot, and a separately spelled
     * wire key would be the same concept free to drift.
     */
    public const string FIELD_RESTORE_PHASE = RestoreRuntime::phase;
    public const string FIELD_RESTORE_PHASE_STARTED_AT = RestoreRuntime::phaseStartedAt;
    public const string FIELD_RESTORE_STARTED_AT = RestoreRuntime::startedAt;
    public const string FIELD_RESTORE_ESTIMATED_SECONDS = RestoreRuntime::estimatedSeconds;
    public const string FIELD_RESTORE_OUTCOME = RestoreRuntime::outcome;
    public const string FIELD_RESTORE_FAILURE = RestoreRuntime::failureReason;
    public const string FIELD_RESTORE_RUNNING = RestoreRuntime::running;
    public const string FIELD_REHYDRATE_COMPLETE = RestoreRuntime::rehydrateComplete;
    public const string FIELD_REHYDRATE_PROBLEMS = RestoreRuntime::rehydrateProblems;
    public const string FIELD_DATABASE_TOUCHED = RestoreRuntime::databaseTouched;

    /**
     * Exit code of the restore child when it failed without touching the database (HIL-436).
     *
     * A code of its own, because the two failures ask different things of the operator: a run that
     * refused or died over the archive left the system exactly as it was, while any other failure
     * may have left it half-overwritten. The supervisor cannot tell them apart from a generic
     * error, and the difference is the first thing the person who has to act on it needs.
     */
    public const int RESTORE_EXIT_DATABASE_INTACT = 7;

    /**
     * How often the supervisor refreshes the progress figures of a create run, in seconds.
     *
     * A second is not a guess but the step the surfaces already moved at while they did the
     * arithmetic themselves, so moving it to the server changes who counts and not what an
     * operator sees. Faster would write a row nobody could read the difference in; slower would
     * make a bar visibly step.
     */
    public const int PROGRESS_HEARTBEAT_SECONDS = 1;

    /**
     * Request payload / child argv option carrying the {@see RestoreEnvDecision} value the
     * CLI preflight recorded; the engine acts on it without re-deriving.
     */
    public const string FIELD_DECISION = 'decision';

    /**
     * Request payload key carrying the operator's {@see MIGRATION_INDEX_OPTION} value.
     *
     * Optional, and its absence is the message: the supervisor builds the restore child's argv
     * without the option when the key is missing, so a run in which the operator named no level
     * is indistinguishable from one started before the option existed.
     */
    public const string FIELD_MIGRATION_INDEX = 'migrationIndex';

    /** `--force` option: override the unknown-archive-env-into-prod refusal (HIL-269 envs). */
    public const string FORCE_OPTION = 'force';

    /** `--cold` option: run the restore engine synchronously in the CLI, without the daemon. */
    public const string COLD_OPTION = 'cold';

    /** `--yes` option: the explicit confirmation a destructive restore requires on both paths. */
    public const string YES_OPTION = 'yes';
}
