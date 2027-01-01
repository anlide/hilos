<?php

declare(strict_types=1);

namespace Hilos\Core\CLI;

use Hilos\Core\CLI\Commands\SessionTestBindCommand;
use Hilos\Core\CLI\Commands\UserTestCreateCommand;
use Hilos\Backup\BackupConstants;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Commands\AccountMergeCommand;
use Hilos\Core\CLI\Commands\AccountTestForcePurgeCommand;
use Hilos\Core\CLI\Commands\AgentRestartCommand;
use Hilos\Core\CLI\Commands\AdminCreateCommand;
use Hilos\Core\CLI\Commands\AdminGrantCommand;
use Hilos\Core\CLI\Commands\AdminRevokeCommand;
use Hilos\Core\CLI\Commands\AdminViewModeTestCommand;
use Hilos\Core\CLI\Commands\AnalyticsTestBrowserEntryCommand;
use Hilos\Core\CLI\Commands\AnalyticsTestRotateCommand;
use Hilos\Core\CLI\Commands\AnalyticsTestSessionlessRequestCommand;
use Hilos\Core\CLI\Commands\AnalyticsTestSettingChangesCommand;
use Hilos\Core\CLI\Commands\BackupTestAgeCommand;
use Hilos\Core\CLI\Commands\BackupTestPruneCommand;
use Hilos\Core\CLI\Commands\BackupTestShipCommand;
use Hilos\Core\CLI\Commands\BackupTestRunScheduleCommand;
use Hilos\Core\CLI\Commands\BackupRestoreCommand;
use Hilos\Core\CLI\Commands\BackupRestoreRunCommand;
use Hilos\Core\CLI\Commands\BackupRunCommand;
use Hilos\Core\CLI\Commands\BackupVerifyCommand;
use Hilos\Core\CLI\Commands\ClusterNodesCommand;
use Hilos\Core\CLI\Commands\ChangeLogGenerateCommand;
use Hilos\Core\CLI\Commands\ChangeLogTestAgeCommand;
use Hilos\Core\CLI\Commands\ChangeLogTestBatchesCommand;
use Hilos\Core\CLI\Commands\ChangeLogTestForgetCommand;
use Hilos\Core\CLI\Commands\ClusterCordonCommand;
use Hilos\Core\CLI\Commands\ClusterJoinCommand;
use Hilos\Core\CLI\Commands\ClusterReloadCommand;
use Hilos\Core\CLI\Commands\ClusterUncordonCommand;
use Hilos\Core\CLI\Commands\ClusterVoteGrantCommand;
use Hilos\Core\CLI\Commands\ClusterVoteRevokeCommand;
use Hilos\Core\CLI\Commands\ClusterTestAgentCancelCommand;
use Hilos\Core\CLI\Commands\ClusterTestAgentPlaceCommand;
use Hilos\Core\CLI\Commands\ClusterTestClientAttachCommand;
use Hilos\Core\CLI\Commands\ClusterTestClientDetachCommand;
use Hilos\Core\CLI\Commands\ClusterTestClientFanoutCommand;
use Hilos\Core\CLI\Commands\ClusterTestClientSendCommand;
use Hilos\Core\CLI\Commands\ClusterTestDbAnnounceCommand;
use Hilos\Core\CLI\Commands\ClusterTestDbQueryCommand;
use Hilos\Core\CLI\Commands\ClusterTestDbReadCommand;
use Hilos\Core\CLI\Commands\ClusterTestDbSessionCommand;
use Hilos\Core\CLI\Commands\ClusterTestDbWriteCommand;
use Hilos\Core\CLI\Commands\ClusterTestHostedGateCommand;
use Hilos\Core\CLI\Commands\ClusterTestMcpGateCommand;
use Hilos\Core\CLI\Commands\ClusterTestPageGateCommand;
use Hilos\Core\CLI\Commands\ClusterTestRtDeleteCommand;
use Hilos\Core\CLI\Commands\ClusterTestRtWriteCommand;
use Hilos\Core\CLI\Commands\ClusterTestSignalGateCommand;
use Hilos\Core\CLI\Commands\ClusterTestSignalSendCommand;
use Hilos\Core\CLI\Commands\ClusterTlsCaCommand;
use Hilos\Core\CLI\Commands\ClusterTlsIssueCommand;
use Hilos\Core\CLI\Commands\ClusterTlsTrustCommand;
use Hilos\Core\CLI\Commands\ClusterTestInspectCommand;
use Hilos\Core\CLI\Commands\ClusterTestClockShiftCommand;
use Hilos\Core\CLI\Commands\ClusterTestLinkCutCommand;
use Hilos\Core\CLI\Commands\ClusterTestUploadPoolCommand;
use Hilos\Core\CLI\Commands\CommandChannelClientTrait;
use Hilos\Core\CLI\Commands\CommandExecution;
use Hilos\Core\CLI\Commands\CommandTestEchoCommand;
use Hilos\Core\CLI\Commands\ModerationTestObserveCommand;
use Hilos\Core\CLI\Commands\CommandInterface;
use Hilos\Core\CLI\Commands\ConnectionTestDropCommand;
use Hilos\Core\CLI\Commands\ConnectionTestLivenessCommand;
use Hilos\Core\CLI\Commands\ContactsTestBlockClearCommand;
use Hilos\Core\CLI\Commands\ContactsTestBlockCreateCommand;
use Hilos\Core\CLI\Commands\ContactsTestContactClearCommand;
use Hilos\Core\CLI\Commands\ContactsTestContactCreateCommand;
use Hilos\Core\CLI\Commands\CronTestFireCommand;
use Hilos\Core\CLI\Commands\AccountOperationProbeCommand;
use Hilos\Core\CLI\Commands\CronTestPauseCommand;
use Hilos\Core\CLI\Commands\CronTestCancelPauseCommand;
use Hilos\Core\CLI\Commands\DaemonTestNodeReportCommand;
use Hilos\Core\CLI\Commands\DatabaseFreeCommand;
use Hilos\Core\CLI\Commands\DbSchemaStatusCommand;
use Hilos\Core\CLI\Commands\BackupTestResetCommand;
use Hilos\Core\CLI\Commands\FilesTestResetCommand;
use Hilos\Core\CLI\Commands\DbTestResetCommand;
use Hilos\Core\CLI\Commands\LogsTestResetCommand;
use Hilos\Core\CLI\Commands\LogsTestRotateCommand;
use Hilos\Core\CLI\Commands\LogsTestWalkCommand;
use Hilos\Core\CLI\Commands\DbWaitCommand;
use Hilos\Core\CLI\Commands\FrameworkMigrationBaselineCommand;
use Hilos\Core\CLI\Commands\FrameworkMigrationPullCommand;
use Hilos\Core\CLI\Commands\HelpCommand;
use Hilos\Core\CLI\Commands\StandTestResetCommand;
use Hilos\Core\CLI\Commands\ImpersonateStartCommand;
use Hilos\Core\CLI\Commands\ImpersonateStopCommand;
use Hilos\Core\CLI\Commands\I18nTestCountryCreateCommand;
use Hilos\Core\CLI\Commands\I18nTestLanguageCreateCommand;
use Hilos\Core\CLI\Commands\I18nTestLocaleCreateCommand;
use Hilos\Core\CLI\Commands\I18nTestLanguageClearCommand;
use Hilos\Core\CLI\Commands\I18nTestCountryClearCommand;
use Hilos\Core\CLI\Commands\I18nTestLocaleClearCommand;
use Hilos\Core\CLI\Commands\I18nTestCountryOffCommand;
use Hilos\Core\CLI\Commands\I18nTestConnectionCountryCommand;
use Hilos\Core\CLI\Commands\I18nTestCountryOnCommand;
use Hilos\Core\CLI\Commands\I18nTestCountrySetCommand;
use Hilos\Core\CLI\Commands\I18nTestCatalogDueCommand;
use Hilos\Core\CLI\Commands\I18nTestLanguageOnCommand;
use Hilos\Core\CLI\Commands\I18nTestLanguageOffCommand;
use Hilos\Core\CLI\Commands\I18nTestLanguageDeleteCommand;
use Hilos\Core\CLI\Commands\I18nTestLanguageNamesSeedCommand;
use Hilos\Core\CLI\Commands\I18nTestLanguageNamesClearCommand;
use Hilos\Core\CLI\Commands\I18nTestCountryNamesSeedCommand;
use Hilos\Core\CLI\Commands\I18nTestCountryNamesClearCommand;
use Hilos\Core\CLI\Commands\I18nTestLocaleDeleteCommand;
use Hilos\Core\CLI\Commands\I18nTestLocaleOnCommand;
use Hilos\Core\CLI\Commands\LegalTestHoldCommand;
use Hilos\Core\CLI\Commands\LlmPingCommand;
use Hilos\Core\CLI\Commands\LogTestAppendCommand;
use Hilos\Core\CLI\Commands\MigrationDownCommand;
use Hilos\Core\CLI\Commands\MigrationReleaseCommand;
use Hilos\Core\CLI\Commands\MigrationRetryCommand;
use Hilos\Core\CLI\Commands\MigrationStatusCommand;
use Hilos\Core\CLI\Commands\MigrationUpCommand;
use Hilos\Core\CLI\Commands\NotificationTestEmitCommand;
use Hilos\Core\CLI\Commands\NotificationTestInspectCommand;
use Hilos\Core\CLI\Commands\NotificationTestCleanupCommand;
use Hilos\Core\CLI\Commands\NotificationTestSeedCommand;
use Hilos\Core\CLI\Commands\SettingOverrideTestCreateCommand;
use Hilos\Core\CLI\Commands\SettingOverrideTestDeleteCommand;
use Hilos\Core\CLI\Commands\OrphanTestCreateCommand;
use Hilos\Core\CLI\Commands\OrphanTestDeleteCommand;
use Hilos\Core\CLI\Commands\SeedApplyCommand;
use Hilos\Core\CLI\Commands\MaintenanceDisableCommand;
use Hilos\Core\CLI\Commands\MaintenanceEnableCommand;
use Hilos\Core\CLI\Commands\MaintenancePassCommand;
use Hilos\Core\CLI\Commands\MonitorCommand;
use Hilos\Core\CLI\Commands\PingCommand;
use Hilos\Core\CLI\Commands\ProtectedModeCloseCommand;
use Hilos\Core\CLI\Commands\ProtectedModeInspectCommand;
use Hilos\Core\CLI\Commands\ProtectedModeOpenCommand;
use Hilos\Core\CLI\Commands\ProtectedModePassCommand;
use Hilos\Core\CLI\Commands\ProtectedModeTestCloseCommand;
use Hilos\Core\CLI\Commands\ProtectedModeTestEnterCommand;
use Hilos\Core\CLI\Commands\ProtectedModeTestLeaveCommand;
use Hilos\Core\CLI\Commands\ProtectedModeTestOpenCommand;
use Hilos\Core\CLI\Commands\ProtectedModeTestPassCommand;
use Hilos\Core\CLI\Commands\SecondFactorUnlockCommand;
use Hilos\Core\CLI\Commands\SessionTestExpireCommand;
use Hilos\Core\CLI\Commands\SettingsResetCommand;
use Hilos\Core\CLI\Commands\SettingsSetCommand;
use Hilos\Core\CLI\Commands\SettingsTestWriteCommand;
use Hilos\Core\CLI\Commands\SettingsTestSnapshotCommand;
use Hilos\Core\CLI\Commands\SettingsTestRestoreCommand;
use Hilos\Core\CLI\Commands\StatusCommand;
use Hilos\Core\CLI\Commands\StatusTestHeartbeatNowCommand;
use Hilos\Core\CLI\Commands\StatusTestHeartbeatStaleCommand;
use Hilos\Core\CLI\Commands\StatusTestWorkStartCommand;
use Hilos\Core\CLI\Commands\StatusTestSilenceRemoveCommand;
use Hilos\Core\CLI\Commands\TableTestLagCommand;
use Hilos\Core\CLI\Commands\TableTestRefuseCommand;
use Hilos\Core\CLI\Commands\ThrottleTestResetCommand;
use Hilos\Core\CLI\Commands\UserTestSeedCommand;
use Hilos\Core\CLI\Commands\VerificationTestExpireCommand;
use Hilos\Core\CLI\Commands\VerificationTestEndPauseCommand;
use Hilos\Core\CLI\Commands\VerificationTestSweepCommand;
use Hilos\Core\CLI\Exception\TestOnlyCommandOnProductionException;
use Hilos\Database\DatabaseException;
use Throwable;
use Hilos\Core\CLI\Commands\OrmTestForgetCommand;

/**
 * CliManager - Main CLI management class.
 *
 * Parses the command name, positional arguments and `--key=value` / `--flag`
 * options from argv, then routes execution to the matching registered command.
 * Parsing knows `--help` and `-h`, and checks every other option against the
 * command's {@see CommandInterface::OPTIONS} declaration before execute().
 * Each command receives the parsed options and arguments through its execute().
 */
class CliManager
{
    /** @var string Option prefix */
    private const string OPTION_PREFIX = '--';

    /** @var string Long help option name, without the prefix */
    private const string HELP_OPTION = 'help';

    /** @var string Short help flag, the whole token */
    private const string HELP_SHORT_FLAG = '-h';

    /**
     * @var string What a refused command's sentence is prefixed with, the way
     *     {@see CommandChannelClientTrait::refusalText()} relays a refusal the daemon answered
     */
    private const string REFUSAL_PREFIX = 'Refused: ';

    /** @var list<string> command line arguments */
    private array $argv;

    /** @var ?string current command name */
    private ?string $command = null;

    /** @var list<string> parsed positional arguments */
    private array $args = [];

    /** @var array<string, mixed> parsed options (--key=value or --flag) */
    private array $options = [];

    /** @var bool True when argv asked for help with `--help`, `--help=<value>`, or `-h` */
    private bool $helpRequested = false;

    /** @var array<string, CommandInterface> Registered commands */
    private array $commands = [];

    /**
     * Initializes CLI manager with command line arguments.
     *
     * @param list<string> $argv Command line arguments (from global $argv)
     */
    public function __construct(array $argv)
    {
        $this->argv = $argv;
        $this->registerCommands();
        $this->parseArguments();
    }

    /**
     * Registers available commands.
     *
     * Initializes command instances and maps them to command names.
     */
    private function registerCommands(): void
    {
        $this->commands[CliCommands::DAEMON_STATUS] = new StatusCommand();
        $this->commands[CliCommands::DAEMON_MONITOR] = new MonitorCommand();
        $this->commands[CliCommands::DAEMON_PING] = new PingCommand();
        $this->commands[CliCommands::AGENT_RESTART] = new AgentRestartCommand();
        $this->commands[CliCommands::CLUSTER_CORDON] = new ClusterCordonCommand();
        $this->commands[CliCommands::CLUSTER_UNCORDON] = new ClusterUncordonCommand();
        $this->commands[CliCommands::CLUSTER_JOIN] = new ClusterJoinCommand();
        $this->commands[CliCommands::CLUSTER_VOTE_GRANT] = new ClusterVoteGrantCommand();
        $this->commands[CliCommands::CLUSTER_VOTE_REVOKE] = new ClusterVoteRevokeCommand();
        $this->commands[CliCommands::CLUSTER_NODES] = new ClusterNodesCommand();
        $this->commands[CliCommands::CLUSTER_RELOAD] = new ClusterReloadCommand();
        $this->commands[CliCommands::CLUSTER_TLS_CA] = new ClusterTlsCaCommand();
        $this->commands[CliCommands::CLUSTER_TLS_ISSUE] = new ClusterTlsIssueCommand();
        $this->commands[CliCommands::CLUSTER_TLS_TRUST] = new ClusterTlsTrustCommand();
        $this->commands[CliCommands::CLUSTER_TEST_INSPECT] = new ClusterTestInspectCommand();
        $this->commands[CliCommands::CLUSTER_TEST_CLOCK_SHIFT] = new ClusterTestClockShiftCommand();
        $this->commands[CliCommands::CLUSTER_TEST_LINK_CUT] = new ClusterTestLinkCutCommand();
        $this->commands[CliCommands::CLUSTER_TEST_UPLOAD_POOL] = new ClusterTestUploadPoolCommand();
        $this->commands[CliCommands::CLUSTER_TEST_CLIENT_ATTACH] = new ClusterTestClientAttachCommand();
        $this->commands[CliCommands::CLUSTER_TEST_CLIENT_DETACH] = new ClusterTestClientDetachCommand();
        $this->commands[CliCommands::CLUSTER_TEST_CLIENT_SEND] = new ClusterTestClientSendCommand();
        $this->commands[CliCommands::CLUSTER_TEST_CLIENT_FANOUT] = new ClusterTestClientFanoutCommand();
        $this->commands[CliCommands::CLUSTER_TEST_DB_ANNOUNCE] = new ClusterTestDbAnnounceCommand();
        $this->commands[CliCommands::CLUSTER_TEST_DB_WRITE] = new ClusterTestDbWriteCommand();
        $this->commands[CliCommands::ORM_TEST_FORGET] = new OrmTestForgetCommand();
        $this->commands[CliCommands::CLUSTER_TEST_DB_READ] = new ClusterTestDbReadCommand();
        $this->commands[CliCommands::CLUSTER_TEST_DB_SESSION] = new ClusterTestDbSessionCommand();
        $this->commands[CliCommands::CLUSTER_TEST_DB_QUERY] = new ClusterTestDbQueryCommand();
        $this->commands[CliCommands::CLUSTER_TEST_RT_WRITE] = new ClusterTestRtWriteCommand();
        $this->commands[CliCommands::CLUSTER_TEST_RT_DELETE] = new ClusterTestRtDeleteCommand();
        $this->commands[CliCommands::CLUSTER_TEST_AGENT_PLACE] = new ClusterTestAgentPlaceCommand();
        $this->commands[CliCommands::CLUSTER_TEST_AGENT_CANCEL] = new ClusterTestAgentCancelCommand();
        $this->commands[CliCommands::CLUSTER_TEST_SIGNAL_SEND] = new ClusterTestSignalSendCommand();
        $this->commands[CliCommands::CLUSTER_TEST_SIGNAL_GATE] = new ClusterTestSignalGateCommand();
        $this->commands[CliCommands::CLUSTER_TEST_PAGE_GATE] = new ClusterTestPageGateCommand();
        $this->commands[CliCommands::CLUSTER_TEST_HOSTED_GATE] = new ClusterTestHostedGateCommand();
        $this->commands[CliCommands::CLUSTER_TEST_MCP_GATE] = new ClusterTestMcpGateCommand();
        $this->commands[CliCommands::MIGRATION_UP] = new MigrationUpCommand();
        $this->commands[CliCommands::MIGRATION_DOWN] = new MigrationDownCommand();
        $this->commands[CliCommands::MIGRATION_STATUS] = new MigrationStatusCommand();
        $this->commands[CliCommands::MIGRATION_RETRY] = new MigrationRetryCommand();
        $this->commands[CliCommands::MIGRATION_RELEASE] = new MigrationReleaseCommand();
        $this->commands[CliCommands::CHANGE_LOG_GENERATE] = new ChangeLogGenerateCommand();
        $this->commands[CliCommands::CHANGE_LOG_TEST_AGE] = new ChangeLogTestAgeCommand();
        $this->commands[CliCommands::CHANGE_LOG_TEST_BATCHES] = new ChangeLogTestBatchesCommand();
        $this->commands[CliCommands::CHANGE_LOG_TEST_FORGET] = new ChangeLogTestForgetCommand();
        $this->commands[CliCommands::DB_FRAMEWORK_PULL] = new FrameworkMigrationPullCommand();
        $this->commands[CliCommands::DB_FRAMEWORK_BASELINE] = new FrameworkMigrationBaselineCommand();
        $this->commands[CliCommands::SEED_APPLY] = new SeedApplyCommand();
        $this->commands[CliCommands::DB_SCHEMA_STATUS] = new DbSchemaStatusCommand();
        $this->commands[CliCommands::DB_WAIT] = new DbWaitCommand();
        $this->commands[CliCommands::DB_TEST_RESET] = new DbTestResetCommand();
        $this->commands[CliCommands::LOGS_TEST_RESET] = new LogsTestResetCommand();
        $this->commands[CliCommands::BACKUP_TEST_RESET] = new BackupTestResetCommand();
        $this->commands[CliCommands::FILES_TEST_RESET] = new FilesTestResetCommand();
        $this->commands[CliCommands::VERIFICATION_TEST_EXPIRE] = new VerificationTestExpireCommand();
        $this->commands[CliCommands::VERIFICATION_TEST_SWEEP] = new VerificationTestSweepCommand();
        $this->commands[CliCommands::VERIFICATION_TEST_END_PAUSE] = new VerificationTestEndPauseCommand();
        $this->commands[CliCommands::SESSION_TEST_EXPIRE] = new SessionTestExpireCommand();
        $this->commands[CliCommands::ORPHAN_TEST_CREATE] = new OrphanTestCreateCommand();
        $this->commands[CliCommands::ORPHAN_TEST_DELETE] = new OrphanTestDeleteCommand();
        $this->commands[CliCommands::SETTING_OVERRIDE_TEST_CREATE] = new SettingOverrideTestCreateCommand();
        $this->commands[CliCommands::SETTING_OVERRIDE_TEST_DELETE] = new SettingOverrideTestDeleteCommand();
        $this->commands[CliCommands::SETTINGS_TEST_WRITE] = new SettingsTestWriteCommand();
        $this->commands[CliCommands::SETTINGS_TEST_SNAPSHOT] = new SettingsTestSnapshotCommand();
        $this->commands[CliCommands::SETTINGS_TEST_RESTORE] = new SettingsTestRestoreCommand();
        $this->commands[CliCommands::STATUS_TEST_HEARTBEAT_STALE] = new StatusTestHeartbeatStaleCommand();
        $this->commands[CliCommands::STATUS_TEST_HEARTBEAT_NOW] = new StatusTestHeartbeatNowCommand();
        $this->commands[CliCommands::STATUS_TEST_WORK_START] = new StatusTestWorkStartCommand();
        $this->commands[CliCommands::STATUS_TEST_SILENCE_REMOVE] = new StatusTestSilenceRemoveCommand();
        $this->commands[CliCommands::USER_TEST_SEED] = new UserTestSeedCommand();
        $this->commands[CliCommands::USER_TEST_CREATE] = new UserTestCreateCommand();
        $this->commands[CliCommands::SESSION_TEST_BIND] = new SessionTestBindCommand();
        $this->commands[CliCommands::NOTIFICATION_TEST_SEED] = new NotificationTestSeedCommand();
        $this->commands[CliCommands::NOTIFICATION_TEST_EMIT] = new NotificationTestEmitCommand();
        $this->commands[CliCommands::NOTIFICATION_TEST_INSPECT] = new NotificationTestInspectCommand();
        $this->commands[CliCommands::NOTIFICATION_TEST_CLEANUP] = new NotificationTestCleanupCommand();
        $this->commands[CliCommands::COMMAND_TEST_ECHO] = new CommandTestEchoCommand();
        $moderationObserve = new ModerationTestObserveCommand();
        $this->commands[$moderationObserve->getName()] = $moderationObserve;
        $this->commands[CliCommands::LOG_TEST_APPEND] = new LogTestAppendCommand();
        $this->commands[CliCommands::LOGS_TEST_ROTATE] = new LogsTestRotateCommand();
        $this->commands[CliCommands::LOGS_TEST_WALK] = new LogsTestWalkCommand();
        $this->commands[CliCommands::ANALYTICS_TEST_ROTATE] = new AnalyticsTestRotateCommand();
        $this->commands[CliCommands::ANALYTICS_TEST_BROWSER_ENTRY] = new AnalyticsTestBrowserEntryCommand();
        $this->commands[CliCommands::ANALYTICS_TEST_SESSIONLESS_REQUEST] = new AnalyticsTestSessionlessRequestCommand();
        $this->commands[CliCommands::ANALYTICS_TEST_SETTING_CHANGES] = new AnalyticsTestSettingChangesCommand();
        $this->commands[CliCommands::ADMIN_GRANT] = new AdminGrantCommand();
        $this->commands[CliCommands::ADMIN_REVOKE] = new AdminRevokeCommand();
        $this->commands[CliCommands::ADMIN_CREATE] = new AdminCreateCommand();
        $this->commands[CliCommands::IMPERSONATE_START] = new ImpersonateStartCommand();
        $this->commands[CliCommands::IMPERSONATE_STOP] = new ImpersonateStopCommand();
        $this->commands[CliCommands::ACCOUNT_MERGE] = new AccountMergeCommand();
        $this->commands[CliCommands::SECOND_FACTOR_UNLOCK] = new SecondFactorUnlockCommand();
        $this->commands[CliCommands::SETTINGS_SET] = new SettingsSetCommand();
        $this->commands[CliCommands::SETTINGS_RESET] = new SettingsResetCommand();
        $this->commands[CliCommands::ACCOUNT_TEST_FORCE_PURGE] = new AccountTestForcePurgeCommand();
        $this->commands[CliCommands::ACCOUNT_TEST_OPERATION_PROBE] = new AccountOperationProbeCommand();
        $this->commands[CliCommands::LEGAL_TEST_HOLD] = new LegalTestHoldCommand();
        $this->commands[CliCommands::I18N_TEST_LANGUAGE_CREATE] = new I18nTestLanguageCreateCommand();
        $this->commands[CliCommands::I18N_TEST_COUNTRY_CREATE] = new I18nTestCountryCreateCommand();
        $this->commands[CliCommands::I18N_TEST_LOCALE_CREATE] = new I18nTestLocaleCreateCommand();
        $this->commands[CliCommands::I18N_TEST_LANGUAGE_CLEAR] = new I18nTestLanguageClearCommand();
        $this->commands[CliCommands::I18N_TEST_COUNTRY_CLEAR] = new I18nTestCountryClearCommand();
        $this->commands[CliCommands::I18N_TEST_LOCALE_CLEAR] = new I18nTestLocaleClearCommand();
        $this->commands[CliCommands::I18N_TEST_LANGUAGE_ON] = new I18nTestLanguageOnCommand();
        $this->commands[CliCommands::I18N_TEST_LANGUAGE_OFF] = new I18nTestLanguageOffCommand();
        $this->commands[CliCommands::I18N_TEST_LANGUAGE_DELETE] = new I18nTestLanguageDeleteCommand();
        $this->commands[CliCommands::I18N_TEST_LANGUAGE_NAMES_SEED] = new I18nTestLanguageNamesSeedCommand();
        $this->commands[CliCommands::I18N_TEST_LANGUAGE_NAMES_CLEAR] = new I18nTestLanguageNamesClearCommand();
        $this->commands[CliCommands::I18N_TEST_COUNTRY_NAMES_SEED] = new I18nTestCountryNamesSeedCommand();
        $this->commands[CliCommands::I18N_TEST_COUNTRY_NAMES_CLEAR] = new I18nTestCountryNamesClearCommand();
        $this->commands[CliCommands::I18N_TEST_LOCALE_DELETE] = new I18nTestLocaleDeleteCommand();
        $this->commands[CliCommands::I18N_TEST_LOCALE_ON] = new I18nTestLocaleOnCommand();
        $this->commands[CliCommands::I18N_TEST_COUNTRY_OFF] = new I18nTestCountryOffCommand();
        $this->commands[CliCommands::I18N_TEST_COUNTRY_ON] = new I18nTestCountryOnCommand();
        $this->commands[CliCommands::I18N_TEST_CONNECTION_COUNTRY] = new I18nTestConnectionCountryCommand();
        $this->commands[CliCommands::I18N_TEST_COUNTRY_SET] = new I18nTestCountrySetCommand();
        $this->commands[CliCommands::I18N_TEST_CATALOG_DUE] = new I18nTestCatalogDueCommand();
        $this->commands[CliCommands::CONTACTS_TEST_BLOCK_CREATE] = new ContactsTestBlockCreateCommand();
        $this->commands[CliCommands::CONTACTS_TEST_BLOCK_CLEAR] = new ContactsTestBlockClearCommand();
        $this->commands[CliCommands::CONTACTS_TEST_CONTACT_CREATE] = new ContactsTestContactCreateCommand();
        $this->commands[CliCommands::CONTACTS_TEST_CONTACT_CLEAR] = new ContactsTestContactClearCommand();
        $this->commands[CliCommands::THROTTLE_TEST_RESET] = new ThrottleTestResetCommand();
        $this->commands[CliCommands::BACKUP_VERIFY] = new BackupVerifyCommand();
        $this->commands[CliCommands::BACKUP_RESTORE] = new BackupRestoreCommand();
        $this->commands[BackupConstants::RUN_COMMAND] = new BackupRunCommand();
        $this->commands[BackupConstants::RESTORE_RUN_COMMAND] = new BackupRestoreRunCommand();
        $this->commands[CliCommands::BACKUP_TEST_AGE] = new BackupTestAgeCommand();
        $this->commands[CliCommands::BACKUP_TEST_PRUNE] = new BackupTestPruneCommand();
        $this->commands[CliCommands::BACKUP_TEST_SHIP] = new BackupTestShipCommand();
        $this->commands[CliCommands::BACKUP_TEST_RUN_SCHEDULE] = new BackupTestRunScheduleCommand();
        $this->commands[CliCommands::CONNECTION_TEST_DROP] = new ConnectionTestDropCommand();
        $this->commands[CliCommands::CONNECTION_TEST_LIVENESS] = new ConnectionTestLivenessCommand();
        $this->commands[CliCommands::DAEMON_TEST_NODE_REPORT] = new DaemonTestNodeReportCommand();
        $this->commands[CliCommands::CRON_TEST_FIRE] = new CronTestFireCommand();
        $this->commands[CliCommands::CRON_TEST_PAUSE] = new CronTestPauseCommand();
        $this->commands[CliCommands::CRON_TEST_CANCEL_PAUSE] = new CronTestCancelPauseCommand();
        $this->commands[CliCommands::TABLE_TEST_LAG] = new TableTestLagCommand();
        $this->commands[CliCommands::TABLE_TEST_REFUSE] = new TableTestRefuseCommand();
        $this->commands[CliCommands::ADMIN_VIEW_MODE_TEST] = new AdminViewModeTestCommand();
        $this->commands[CliCommands::PROTECTED_MODE_TEST_ENTER] = new ProtectedModeTestEnterCommand();
        $this->commands[CliCommands::PROTECTED_MODE_TEST_LEAVE] = new ProtectedModeTestLeaveCommand();
        $this->commands[CliCommands::PROTECTED_MODE_TEST_OPEN] = new ProtectedModeTestOpenCommand();
        $this->commands[CliCommands::BACKUP_TEST_FREEZE_ENTER] = new ProtectedModeTestEnterCommand(
            CliCommands::BACKUP_TEST_FREEZE_ENTER,
            CliCommands::BACKUP_TEST_FREEZE_LEAVE,
        );
        $this->commands[CliCommands::BACKUP_TEST_FREEZE_LEAVE] = new ProtectedModeTestLeaveCommand(
            CliCommands::BACKUP_TEST_FREEZE_LEAVE,
            CliCommands::BACKUP_TEST_FREEZE_OPEN,
        );
        $this->commands[CliCommands::BACKUP_TEST_FREEZE_OPEN] = new ProtectedModeTestOpenCommand(
            CliCommands::BACKUP_TEST_FREEZE_OPEN,
            CliCommands::BACKUP_TEST_FREEZE_LEAVE,
        );
        $this->commands[CliCommands::PROTECTED_MODE_TEST_PASS] = new ProtectedModeTestPassCommand();
        $this->commands[CliCommands::PROTECTED_MODE_TEST_CLOSE] = new ProtectedModeTestCloseCommand();
        $this->commands[CliCommands::PROTECTED_MODE_INSPECT] = new ProtectedModeInspectCommand();
        $this->commands[CliCommands::PROTECTED_MODE_PASS] = new ProtectedModePassCommand();
        $this->commands[CliCommands::PROTECTED_MODE_OPEN] = new ProtectedModeOpenCommand();
        $this->commands[CliCommands::PROTECTED_MODE_CLOSE] = new ProtectedModeCloseCommand();
        $this->commands[CliCommands::MAINTENANCE_ENABLE] = new MaintenanceEnableCommand();
        $this->commands[CliCommands::MAINTENANCE_DISABLE] = new MaintenanceDisableCommand();
        $this->commands[CliCommands::MAINTENANCE_PASS] = new MaintenancePassCommand();
        $this->commands[CliCommands::LLM_PING] = new LlmPingCommand();

        $this->registerProjectCommands();

        $this->commands[CliCommands::STAND_TEST_RESET] = new StandTestResetCommand($this->commands);
        $this->commands[CliCommands::HELP] = new HelpCommand($this->commands);
    }

    /**
     * Registers project-specific commands.
     *
     * Override point for a project: a CliManager subclass overrides this and calls
     * addCommand() for each project command. The default registers none.
     *
     * A registered command's constructor must not touch the database or Hilos state. The
     * whole registry is built before the CLI bootstrap connects — it is
     * {@see requiresDatabase()}, asked of the built registry, that decides whether the
     * bootstrap connects at all.
     */
    protected function registerProjectCommands(): void
    {
    }

    /**
     * Tells whether a command name is registered, framework or project.
     *
     * Asked by the feature activation check rather than by the routing above it, which resolves
     * a name through {@see self::$commands} directly: a feature driven by a CLI command
     * (backup:run is spawned by the backup supervisor) is only half-activated when the project
     * never registered it, and that gap otherwise surfaces as a child process exiting with
     * "unknown command" hours later.
     *
     * @param string $name Command name to look for
     * @return bool True when a command is registered under that name
     */
    public function hasCommand(string $name): bool
    {
        return isset($this->commands[$name]);
    }

    /**
     * Answers the CLI bootstrap's one question about a command: connect the database first,
     * or leave it alone. The registry itself stays private — only the yes/no leaves, so the
     * marker knowledge stays with the registry owner.
     *
     * An unregistered name answers false, so a typo reaches the "Unknown command" reply
     * instead of dying earlier in a connection failure.
     *
     * @param ?string $command Command name from argv, or null when none was named
     * @return bool True when the bootstrap must connect before running the command
     */
    public function requiresDatabase(?string $command): bool
    {
        $name = $command ?? CliCommands::HELP;
        if (!isset($this->commands[$name])) {
            return false;
        }

        return !($this->commands[$name] instanceof DatabaseFreeCommand);
    }

    /**
     * Hands out what every registered command declares about where its work happens.
     *
     * The registry answers for itself, framework and project commands alike, because nothing
     * else can: the execution site is a per-command declaration, and collecting it any other
     * way would mean walking the class tree with Reflection, which this project forbids
     * (HIL-538). The guard test asks this, and so does anything that needs the whole picture
     * rather than one command's answer.
     *
     * @return array<string, CommandExecution> Execution declaration per registered command name
     */
    public function executions(): array
    {
        $executions = [];
        foreach ($this->commands as $name => $command) {
            $executions[$name] = $command->execution();
        }

        return $executions;
    }

    /**
     * Hands out which class answers each registered command name.
     *
     * The registry answers for itself here too, and for the same reason {@see executions()}
     * does: framework and project commands alike are registered by instance, so nothing
     * outside can list them without walking the class tree with Reflection, which this
     * project forbids (HIL-538).
     *
     * The map is what the test-only name guard needs and nothing else asks for: it holds the
     * direction the wire cannot check - a class that refuses on a production-like environment
     * must be named with the {@see CommandConstants::TEST_ONLY_PREFIX} prefix - and answering
     * it means putting a class beside its name. The judgement stays with the guard: this
     * hands over classes, not verdicts.
     *
     * @return array<string, class-string<CommandInterface>> Answering class per registered command name
     */
    public function commandClasses(): array
    {
        $classes = [];
        foreach ($this->commands as $name => $command) {
            $classes[$name] = $command::class;
        }

        return $classes;
    }

    /**
     * Reports where the named command's work happens, so the CLI spine can gate on it.
     *
     * An unregistered name answers null, the same way {@see requiresDatabase()} answers false
     * for one: a typo has to reach the "Unknown command" reply rather than die in a gate that
     * has no command to judge.
     *
     * @param ?string $command Command name from argv, or null when none was named
     * @return ?CommandExecution Declaration of the named command, or null when it is not registered
     */
    public function execution(?string $command): ?CommandExecution
    {
        $name = $command ?? CliCommands::HELP;

        return ($this->commands[$name] ?? null)?->execution();
    }

    /**
     * Answers help or an undeclared option before the command runs.
     *
     * No named registered command answers null, and {@see run()} prints help or the
     * unknown-command line. Help on a registered command is answered as `help <command>`.
     * Any other option outside {@see CommandInterface::OPTIONS} is refused on stderr.
     *
     * @return ?int Exit code when this gate answered, or null when the command may run
     */
    public function answerWithoutRunning(): ?int
    {
        if ($this->command === null || !isset($this->commands[$this->command])) {
            return null;
        }

        if ($this->helpRequested) {
            return $this->commands[CliCommands::HELP]->execute([], [$this->command]);
        }

        $command = $this->commands[$this->command];
        $unknown = array_diff(array_keys($this->options), $command::OPTIONS);
        if ($unknown === []) {
            return null;
        }

        if ($this->command === CliCommands::ANALYTICS_TEST_SESSIONLESS_REQUEST
            || $this->command === CliCommands::ANALYTICS_TEST_SETTING_CHANGES) {
            $this->writeToStandardError('This command does not accept options');

            return ExitCode::INVALID_ARGUMENT;
        }

        $names = [];
        foreach ($unknown as $name) {
            $names[] = self::OPTION_PREFIX . $name;
        }
        $this->writeToStandardError(
            'Unknown ' . (count($names) === 1 ? 'option' : 'options') . ' ' . implode(', ', $names)
                . " for {$this->command}; see php cli.php help {$this->command}",
        );

        return ExitCode::INVALID_ARGUMENT;
    }

    /**
     * Registers a command under its own name.
     *
     * @param CommandInterface $command Command to register
     */
    protected function addCommand(CommandInterface $command): void
    {
        $this->commands[$command->getName()] = $command;
    }

    /**
     * Runs CLI manager.
     *
     * Main entry point for CLI execution. Parses command and routes
     * to appropriate handler. Displays help if no command provided.
     * Handles exceptions and displays user-friendly error messages.
     *
     * @return int Exit code (0 = success, 1 = error)
     */
    public function run(): int
    {
        try {
            // Show help if no command provided
            if ($this->command === null) {
                return $this->commands[CliCommands::HELP]->execute($this->options, $this->args);
            }

            // Execute command if registered
            if (isset($this->commands[$this->command])) {
                return $this->commands[$this->command]->execute($this->options, $this->args);
            }

            // Handle unknown command
            return $this->handleUnknownCommand();
        } catch (DatabaseException $e) {
            // Handle database exceptions with detailed error information
            echo "\n✗ Database Error\n";
            echo "Error: {$e->getMessage()}\n";
            
            if ($e->getMysqlErrorCode() > 0) {
                echo "MySQL Error Code: {$e->getMysqlErrorCode()}\n";
                echo "MySQL Error: {$e->getMysqlErrorMessage()}\n";
            }
            
            if ($e->getQuery()) {
                echo "Query: {$e->getQuery()}\n";
            }
            
            echo "\n";
            return ExitCode::ERROR;
        } catch (TestOnlyCommandOnProductionException $e) {
            // A refused test-only command is a verdict, not a crash: one sentence on stderr,
            // worded as the command socket words the same refusal
            $this->writeToStandardError(self::REFUSAL_PREFIX . $e->getMessage());
            return ExitCode::ERROR;
        } catch (Throwable $e) {
            // Handle unexpected errors
            echo "\n✗ Unexpected Error\n";
            echo "Error: {$e->getMessage()}\n";
            echo "File: {$e->getFile()}:{$e->getLine()}\n\n";
            return ExitCode::ERROR;
        }
    }

    /**
     * Writes one sentence to stderr.
     *
     * Protected for the reason {@see CommandChannelClientTrait::writeToStandardError()} is:
     * stderr is the one side of run() that leaves the process, and a test double stands in
     * for it to read what a refusal said.
     *
     * @param string $text Sentence to write, without its line break
     */
    protected function writeToStandardError(string $text): void
    {
        fwrite(STDERR, $text . "\n");
    }

    /**
     * Parses command line arguments.
     *
     * Extracts the command, positional arguments and options from argv.
     * `--help`, `--help=<value>` and `-h` set the help flag and stay out of
     * both. `-h` is not taken as the command name. Supports formats:
     * - --key=value (option with value)
     * - --flag (boolean flag)
     * - positional arguments
     */
    private function parseArguments(): void
    {
        // Skip script name (argv[0])
        $args = array_slice($this->argv, 1);

        // First argument is the command, unless it is an option or the short help flag.
        if (
            count($args) > 0
            && !str_starts_with($args[0], self::OPTION_PREFIX)
            && $args[0] !== self::HELP_SHORT_FLAG
        ) {
            $this->command = array_shift($args);
        }

        // Parse remaining arguments
        $cancelDrainValuePrefix = self::OPTION_PREFIX . ClusterUncordonCommand::CANCEL_DRAIN_OPTION . '=';
        foreach ($args as $arg) {
            if ($arg === self::HELP_SHORT_FLAG) {
                $this->helpRequested = true;
            } elseif ($this->command === CliCommands::CLUSTER_UNCORDON && str_starts_with($arg, $cancelDrainValuePrefix)) {
                $this->acceptOption(ClusterUncordonCommand::CANCEL_DRAIN_OPTION, substr($arg, strlen($cancelDrainValuePrefix)));
            } elseif (preg_match('/^' . preg_quote(self::OPTION_PREFIX) . '([^=]+)=(.+)$/', $arg, $matches)) {
                // Option with value: --key=value. Help is consumed and not stored.
                $this->acceptOption($matches[1], $matches[2]);
            } elseif (preg_match('/^' . preg_quote(self::OPTION_PREFIX) . '(.+)$/', $arg, $matches)) {
                // Boolean flag: --flag. Help is consumed and not stored.
                $this->acceptOption($matches[1], true);
            } else {
                // Positional argument
                $this->args[] = $arg;
            }
        }
    }

    /**
     * Records one long option or the help flag.
     * A bare uncordon consent flag preserves an earlier value for the command to reject.
     *
     * @param string $name Option name without the leading dashes
     * @param mixed $value True for a bare flag, or the text after `=`
     */
    private function acceptOption(string $name, mixed $value): void
    {
        if ($name === self::HELP_OPTION) {
            $this->helpRequested = true;
            return;
        }

        if ($this->command === CliCommands::CLUSTER_UNCORDON && $name === ClusterUncordonCommand::CANCEL_DRAIN_OPTION && $value === true) {
            $this->options[$name] ??= $value;
            return;
        }

        $this->options[$name] = $value;
    }

    /**
     * Handles unknown command.
     *
     * Displays error message and help information for invalid commands.
     *
     * @return int Exit code (1)
     */
    private function handleUnknownCommand(): int
    {
        echo sprintf('Unknown command: %s', $this->command) . "\n";
        $this->commands[CliCommands::HELP]->execute($this->options, $this->args);
        return ExitCode::ERROR;
    }
}
