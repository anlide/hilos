<?php

declare(strict_types=1);

namespace Demo\Chat\Tables;

use Demo\Chat\Tables\HilosLegal\HilosLegalAcceptancesTable;
use Hilos\Tables\Analytics\HilosAnalyticsActionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionListTable;
use Hilos\Tables\Analytics\HilosAnalyticsPeopleTable;
use Hilos\Tables\Legal\HilosLegalDocumentsTable;
use Hilos\Tables\Legal\HilosLegalDocumentSetTable;
use Hilos\Tables\Legal\HilosLegalDocumentDeviationsTable;
use Hilos\Tables\Legal\HilosLegalChecksTable;
use Hilos\Tables\Legal\HilosLegalRevisionsTable;
use Hilos\Tables\Legal\HilosTermsHistoryTable;
use Hilos\Tables\Legal\HilosPrivacyHistoryTable;
use Hilos\Tables\Legal\HilosLegalSettingsTable;

use Demo\Chat\Hilos;
use Demo\Chat\Tables\Bot\BotsTable;
use Demo\Chat\Tables\HilosUser\HilosUsersTable;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Tables\I18n\HilosI18nCountriesTable;
use Hilos\Tables\I18n\HilosI18nCountryNamesTable;
use Hilos\Tables\I18n\HilosI18nLanguageLocalesTable;
use Hilos\Tables\I18n\HilosI18nLanguageNamesTable;
use Hilos\Tables\I18n\HilosI18nLanguagesTable;
use Hilos\Tables\Appearance\HilosAppearanceSettingsTable;
use Hilos\Tables\Backup\HilosBackupHistoryTable;
use Hilos\Tables\Communications\HilosCommunicationsChannelFieldsTable;
use Hilos\Tables\Communications\HilosCommunicationsChannelsTable;
use Hilos\Tables\Communications\HilosNotificationDeliveriesTable;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableTriggersTable;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTable;
use Hilos\Tables\ChangeLog\HilosChangeLogNoisyColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTablesTable;
use Hilos\Tables\Logs\HilosLogKeysTable;
use Hilos\Tables\Logs\HilosLogNodesTable;
use Hilos\Tables\Logs\HilosLogRotationsTable;
use Hilos\Tables\Daemon\HilosDaemonCronTable;
use Hilos\Tables\Daemon\HilosDaemonWorkersTable;
use Hilos\Tables\Daemon\HilosDaemonEnvKeysTable;
use Hilos\Tables\Daemon\HilosDaemonEnvOrphansTable;
use Hilos\Tables\Daemon\HilosDaemonAgentsTable;
use Hilos\Tables\Daemon\HilosDaemonEnvMismatchTable;
use Hilos\Tables\Daemon\HilosDaemonHttpRoutesTable;
use Hilos\Tables\Daemon\HilosDaemonPlacementTable;
use Hilos\Tables\Logs\HilosLogWorkersTable;
use Hilos\Tables\ProtectedMode\HilosVerifierCircleTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceNodesTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceWordsTable;
use Hilos\Tables\Security\HilosSecurityOAuthProviderFieldsTable;
use Hilos\Tables\Security\HilosSecurityOAuthProvidersTable;
use Hilos\Tables\Security\HilosSecurityOAuthRedirectTable;
use Hilos\Tables\Security\HilosSecuritySignInMethodsTable;
use Hilos\Tables\Security\HilosSecurityTwoFactorTable;
use Hilos\Tables\Security\HilosSecurityStepUpTable;
use Hilos\Tables\Security\HilosSecurityImpersonationTable;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Tables\Status\HilosStatusWorksTable;
use Hilos\Tables\Status\HilosStatusHistoryTable;
use Hilos\Tables\Moderation\HilosModerationKindsTable;
use Hilos\Tables\Moderation\HilosModerationRulesTable;
use Hilos\Tables\Users\HilosMergeCandidatesTable;

/**
 * ChatTableContext - App-specific table context ($table layer).
 *
 * Registers Hilos users, bots, settings, and backup tables.
 * Accessed via Hilos::$table->hilosUsers, Hilos::$table->bots, etc.
 *
 * @property-read HilosUsersTable $hilosUsers
 * @property-read HilosMergeCandidatesTable $hilosMergeCandidates
 * @property-read BotsTable $bots
 * @property-read HilosStatusWorksTable $hilosStatusWorks Scheduled maintenance viewport
 * @property-read HilosStatusHistoryTable $hilosStatusHistory Completed incident and maintenance viewport
 * @property-read HilosSettingsTable $settings
 * @property-read HilosBackupHistoryTable $hilosBackups
 * @property-read HilosVerifierCircleTable $hilosVerifierCircle
 * @property-read HilosMaintenanceNodesTable $hilosMaintenanceNodes
 * @property-read HilosMaintenanceWordsTable $hilosMaintenanceWords
 * @property-read HilosCommunicationsChannelsTable $hilosCommunicationsChannels
 * @property-read HilosCommunicationsChannelFieldsTable $hilosCommunicationsChannelFields
 * @property-read HilosNotificationDeliveriesTable $hilosNotificationDeliveries
 * @property-read HilosIntegrationsServiceKeysTable $hilosIntegrationsServiceKeys
 * @property-read HilosLogKeysTable $hilosLogKeys
 * @property-read HilosLogNodesTable $hilosLogNodes
 * @property-read HilosLogRotationsTable $hilosLogRotations
 * @property-read HilosLogWorkersTable $hilosLogWorkers
 * @property-read HilosDaemonCronTable $hilosDaemonCron
 * @property-read HilosDaemonWorkersTable $hilosDaemonWorkers
 * @property-read HilosDaemonEnvKeysTable $hilosDaemonEnvKeys
 * @property-read HilosDaemonEnvOrphansTable $hilosDaemonEnvOrphans
 * @property-read HilosDaemonAgentsTable $hilosDaemonAgents
 * @property-read HilosDaemonEnvMismatchTable $hilosDaemonEnvMismatch
 * @property-read HilosDaemonHttpRoutesTable $hilosDaemonHttpRoutes
 * @property-read HilosDaemonPlacementTable $hilosDaemonPlacement
 * @property-read HilosSecurityOAuthProvidersTable $hilosSecurityOauthProviders
 * @property-read HilosSecurityOAuthProviderFieldsTable $hilosSecurityOauthProviderFields
 * @property-read HilosSecurityOAuthRedirectTable $hilosSecurityOauthRedirect
 * @property-read HilosSecuritySignInMethodsTable $hilosSecuritySignInMethods
 * @property-read HilosSecurityTwoFactorTable $hilosSecurityTwoFactor
 * @property-read HilosLegalDocumentsTable $hilosLegalDocuments
 * @property-read HilosLegalDocumentSetTable $hilosLegalDocumentSet
 * @property-read HilosLegalDocumentDeviationsTable $hilosLegalDocumentDeviations
 * @property-read HilosLegalChecksTable $hilosLegalChecks
 * @property-read HilosLegalRevisionsTable $hilosLegalRevisions
 * @property-read HilosTermsHistoryTable $hilosTermsHistory
 * @property-read HilosPrivacyHistoryTable $hilosPrivacyHistory
 * @property-read HilosLegalAcceptancesTable $hilosLegalAcceptances
 * @property-read HilosLegalSettingsTable $hilosLegalSettings
 * @property-read HilosAppearanceSettingsTable $hilosAppearanceSettings
 * @property-read HilosSecurityStepUpTable $hilosSecurityStepUp
 * @property-read HilosSecurityImpersonationTable $hilosSecurityImpersonation
 * @property-read HilosI18nLanguageNamesTable $hilosI18nLanguageNames
 * @property-read HilosI18nLanguagesTable $hilosI18nLanguages
 * @property-read HilosI18nCountriesTable $hilosI18nCountries
 * @property-read HilosI18nCountryNamesTable $hilosI18nCountryNames
 * @property-read HilosI18nLanguageLocalesTable $hilosI18nLanguageLocales
 * @property-read HilosChangeLogFeedTable $hilosChangeLogFeed
 * @property-read HilosChangeLogHistoryTable $hilosChangeLogHistory
 * @property-read HilosChangeLogTableColumnsTable $hilosChangeLogTableColumns
 * @property-read HilosChangeLogTableTriggersTable $hilosChangeLogTableTriggers
 * @property-read HilosChangeLogBatchesTable $hilosChangeLogBatches
 * @property-read HilosChangeLogNoisyColumnsTable $hilosChangeLogNoisyColumns
 * @property-read HilosChangeLogTablesTable $hilosChangeLogTables
 * @property-read HilosAnalyticsActionsTable $hilosAnalyticsActions
 * @property-read HilosAnalyticsBrowserSessionsTable $hilosAnalyticsBrowserSessions
 * @property-read HilosAnalyticsBrowserSessionListTable $hilosAnalyticsBrowserSessionList
 * @property-read HilosAnalyticsPeopleTable $hilosAnalyticsPeople
 * @property-read HilosModerationKindsTable $hilosModerationKinds
 * @property-read HilosModerationRulesTable $hilosModerationRules
 */
final class ChatTableContext extends TableContext
{
    public const string hilosStatusWorks = HilosStatusWorksTable::TABLE;
    public const string hilosStatusHistory = HilosStatusHistoryTable::TABLE;

    public const string hilosUsers = 'hilosUsers';
    public const string hilosMergeCandidates = HilosMergeCandidatesTable::TABLE;
    public const string bots = 'bots';
    public const string settings = HilosSettingsTable::TABLE;
    public const string hilosAppearanceSettings = HilosAppearanceSettingsTable::TABLE;
    public const string hilosBackups = HilosBackupHistoryTable::TABLE;
    public const string hilosVerifierCircle = HilosVerifierCircleTable::TABLE;
    public const string hilosMaintenanceNodes = HilosMaintenanceNodesTable::TABLE;
    public const string hilosMaintenanceWords = HilosMaintenanceWordsTable::TABLE;
    public const string hilosCommunicationsChannels = HilosCommunicationsChannelsTable::TABLE;
    public const string hilosCommunicationsChannelFields = HilosCommunicationsChannelFieldsTable::TABLE;
    public const string hilosNotificationDeliveries = HilosNotificationDeliveriesTable::TABLE;
    public const string hilosIntegrationsServiceKeys = HilosIntegrationsServiceKeysTable::TABLE;
    public const string hilosLogKeys = HilosLogKeysTable::TABLE;
    public const string hilosLogNodes = HilosLogNodesTable::TABLE;
    public const string hilosLogRotations = HilosLogRotationsTable::TABLE;
    public const string hilosLogWorkers = HilosLogWorkersTable::TABLE;
    public const string hilosDaemonCron = HilosDaemonCronTable::TABLE;
    public const string hilosDaemonWorkers = HilosDaemonWorkersTable::TABLE;
    public const string hilosDaemonEnvKeys = HilosDaemonEnvKeysTable::TABLE;
    public const string hilosDaemonEnvOrphans = HilosDaemonEnvOrphansTable::TABLE;
    public const string hilosDaemonAgents = HilosDaemonAgentsTable::TABLE;
    public const string hilosDaemonEnvMismatch = HilosDaemonEnvMismatchTable::TABLE;
    public const string hilosDaemonHttpRoutes = HilosDaemonHttpRoutesTable::TABLE;
    public const string hilosDaemonPlacement = HilosDaemonPlacementTable::TABLE;
    public const string hilosSecurityOauthProviders = HilosSecurityOAuthProvidersTable::TABLE;
    public const string hilosSecurityOauthProviderFields = HilosSecurityOAuthProviderFieldsTable::TABLE;
    public const string hilosSecurityOauthRedirect = HilosSecurityOAuthRedirectTable::TABLE;
    public const string hilosSecuritySignInMethods = HilosSecuritySignInMethodsTable::TABLE;
    public const string hilosSecurityTwoFactor = HilosSecurityTwoFactorTable::TABLE;
    public const string hilosLegalDocuments = HilosLegalDocumentsTable::TABLE;
    public const string hilosLegalDocumentSet = HilosLegalDocumentSetTable::TABLE;
    public const string hilosLegalDocumentDeviations = HilosLegalDocumentDeviationsTable::TABLE;
    public const string hilosLegalChecks = HilosLegalChecksTable::TABLE;
    public const string hilosLegalRevisions = HilosLegalRevisionsTable::TABLE;
    public const string hilosTermsHistory = HilosTermsHistoryTable::TABLE;
    public const string hilosPrivacyHistory = HilosPrivacyHistoryTable::TABLE;
    public const string hilosLegalAcceptances = HilosLegalAcceptancesTable::TABLE;
    public const string hilosLegalSettings = HilosLegalSettingsTable::TABLE;
    public const string hilosSecurityStepUp = HilosSecurityStepUpTable::TABLE;
    public const string hilosSecurityImpersonation = HilosSecurityImpersonationTable::TABLE;
    public const string hilosI18nLanguageNames = HilosI18nLanguageNamesTable::TABLE;
    public const string hilosI18nLanguages = HilosI18nLanguagesTable::TABLE;
    public const string hilosI18nCountries = HilosI18nCountriesTable::TABLE;
    public const string hilosI18nCountryNames = HilosI18nCountryNamesTable::TABLE;
    public const string hilosI18nLanguageLocales = HilosI18nLanguageLocalesTable::TABLE;
    public const string hilosChangeLogFeed = HilosChangeLogFeedTable::TABLE;
    public const string hilosChangeLogHistory = HilosChangeLogHistoryTable::TABLE;
    public const string hilosChangeLogTableColumns = HilosChangeLogTableColumnsTable::TABLE;
    public const string hilosChangeLogTableTriggers = HilosChangeLogTableTriggersTable::TABLE;
    public const string hilosChangeLogBatches = HilosChangeLogBatchesTable::TABLE;
    public const string hilosChangeLogNoisyColumns = HilosChangeLogNoisyColumnsTable::TABLE;
    public const string hilosChangeLogTables = HilosChangeLogTablesTable::TABLE;
    public const string hilosAnalyticsActions = HilosAnalyticsActionsTable::TABLE;
    public const string hilosAnalyticsBrowserSessions = HilosAnalyticsBrowserSessionsTable::TABLE;
    public const string hilosAnalyticsBrowserSessionList = HilosAnalyticsBrowserSessionListTable::TABLE;
    public const string hilosAnalyticsPeople = HilosAnalyticsPeopleTable::TABLE;
    public const string hilosModerationKinds = HilosModerationKindsTable::TABLE;
    public const string hilosModerationRules = HilosModerationRulesTable::TABLE;

    /**
     * Registers chat table definitions from the project topology registry.
     */
    public function configure(): void
    {
        foreach (Hilos::TABLES as $tableName => $tableClass) {
            $this->register($tableName, new $tableClass());
        }
    }
}
