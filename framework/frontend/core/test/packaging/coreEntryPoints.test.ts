import { readFileSync } from 'node:fs'
import { dirname, join, relative, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import ts from 'typescript'
import { describe, expect, expectTypeOf, it } from 'vitest'
import * as initialBundleBudget from '../../bin/initial-bundle-budget.mjs'
import * as analytics from '../../src/admin/analytics/index.js'
import * as analyticsOverview from '../../src/admin/analytics/hilosAnalyticsOverview.js'
import * as analyticsPeople from '../../src/admin/analytics/hilosAnalyticsPeople.js'
import * as analyticsPeriod from '../../src/admin/analytics/hilosAnalyticsPeriod.js'
import * as analyticsSessionList from '../../src/admin/analytics/hilosAnalyticsBrowserSessionList.js'
import * as appearance from '../../src/admin/appearance/index.js'
import * as backup from '../../src/admin/backup/index.js'
import * as backupDelete from '../../src/admin/backup/hilosBackupDelete.js'
import * as changeLog from '../../src/admin/changeLog/index.js'
import * as changeLogBatchReturn from '../../src/admin/changeLog/hilosChangeLogBatchReturn.js'
import * as changeLogBatchSendBack from '../../src/admin/changeLog/hilosChangeLogBatchSendBack.js'
import * as changeLogBatches from '../../src/admin/changeLog/hilosChangeLogBatches.js'
import { changeLogMutationBadge } from '../../src/admin/changeLog/hilosChangeLog.js'
import {
  changeLogCustomTriggerBadge,
  changeLogHistoryChangeLines,
  changeLogTriggerOwnerBadge,
} from '../../src/admin/changeLog/hilosChangeLogTable.js'
import { CHANGE_LOG_TABLES_CUSTOM_TRIGGERS_NOTE } from '../../src/admin/changeLog/hilosChangeLogTablePolicies.js'
import {
  changeLogTableOpens,
  formatChangeLogCustomTriggers,
  CHANGE_LOG_TABLES_CUSTOM_TRIGGERS_ON_FIELD,
} from '../../src/admin/changeLog/hilosChangeLogTables.js'
import * as communications from '../../src/admin/communications/index.js'
import * as channelSummary from '../../src/admin/communications/hilosCommunicationsChannel.js'
import * as letterFrame from '../../src/admin/communications/hilosCommunicationsChannelFrame.js'
import * as letterFrameEdit from '../../src/admin/communications/hilosCommunicationsChannelFrameEdit.js'
import * as contacts from '../../src/admin/contacts/index.js'
import * as contactAdd from '../../src/admin/contacts/hilosContactAdd.js'
import * as contactEdit from '../../src/admin/contacts/hilosContactEdit.js'
import * as contactVisibility from '../../src/admin/contacts/hilosContactVisibility.js'
import * as contactsAdmin from '../../src/admin/contacts/hilosContactsAdmin.js'
import * as contactsBlockAdd from '../../src/admin/contacts/hilosContactsBlockAdd.js'
import * as contactsBlockDelete from '../../src/admin/contacts/hilosContactsBlockDelete.js'
import * as contactsBlockEdit from '../../src/admin/contacts/hilosContactsBlockEdit.js'
import * as contactsDelete from '../../src/admin/contacts/hilosContactDelete.js'
import * as contactsIntroLineEdit from '../../src/admin/contacts/hilosContactsIntroLineEdit.js'
import * as contactsMove from '../../src/admin/contacts/hilosContactsMove.js'
import * as daemon from '../../src/admin/daemon/index.js'
import * as daemonNode from '../../src/admin/daemon/hilosDaemonNode.js'
import * as i18n from '../../src/admin/i18n/index.js'
import * as integrations from '../../src/admin/integrations/index.js'
import * as integrationsOverview from '../../src/admin/integrations/hilosIntegrationsOverview.js'
import * as integrationsServiceKeyWindows from '../../src/admin/integrations/hilosIntegrationsServiceKeyWindows.js'
import * as integrationsServiceKeys from '../../src/admin/integrations/hilosIntegrationsServiceKeys.js'
import * as legal from '../../src/admin/legal/index.js'
import * as legalOverview from '../../src/admin/legal/hilosLegalOverview.js'
import * as legalModel from '../../src/admin/legal/hilosLegal.js'
import * as logs from '../../src/admin/logs/index.js'
import * as logNodes from '../../src/admin/logs/hilosLogNodes.js'
import { logsOverviewThresholdPassed } from '../../src/admin/logs/hilosLogsOverview.js'
import * as maintenance from '../../src/admin/maintenance/index.js'
import * as maintenanceModel from '../../src/admin/maintenance/hilosMaintenance.js'
import * as maintenanceCircleRemove from '../../src/admin/maintenance/hilosMaintenanceCircleRemove.js'
import * as maintenanceWords from '../../src/admin/maintenance/hilosMaintenanceWords.js'
import * as maintenanceNodes from '../../src/admin/maintenance/hilosMaintenanceNodes.js'
import * as moderation from '../../src/admin/moderation/index.js'
import * as moderationKind from '../../src/admin/moderation/hilosModerationKind.js'
import * as moderationRuleAdd from '../../src/admin/moderation/hilosModerationRuleAdd.js'
import * as moderationRuleDelete from '../../src/admin/moderation/hilosModerationRuleDelete.js'
import * as moderationRuleEdit from '../../src/admin/moderation/hilosModerationRuleEdit.js'
import * as moderationRules from '../../src/admin/moderation/hilosModerationRules.js'
import * as security from '../../src/admin/security/index.js'
import * as securityOverview from '../../src/admin/security/hilosSecurityOverview.js'
import * as oauthProvider from '../../src/admin/security/hilosSecurityOauth.js'
import * as oauthFieldDisplay from '../../src/admin/security/hilosSecurityOauthEdit.js'
import * as oauthProviderHead from '../../src/admin/security/hilosSecurityOauthHead.js'
import * as settings from '../../src/admin/settings/index.js'
import * as status from '../../src/admin/status/index.js'
import * as statusWorks from '../../src/admin/status/hilosStatusWorks.js'
import * as statusWorkActions from '../../src/admin/status/hilosStatusWorkActions.js'
import * as statusHistory from '../../src/admin/status/hilosStatusHistory.js'
import * as users from '../../src/admin/users/index.js'
import * as userRows from '../../src/admin/users/hilosUsers.js'
import * as userSessions from '../../src/admin/users/hilosUserSessions.js'
import * as mergeCancel from '../../src/admin/users/hilosAccountMergeCancel.js'
import * as userLifecycleWindow from '../../src/admin/users/hilosUserLifecycleWindow.js'
import * as base from '../../src/base/index.js'
import * as calendarDates from '../../src/calendar/calendarDate.js'
import * as calendarMatrix from '../../src/calendar/monthMatrix.js'
import * as textLineMerge from '../../src/conflict/textLineMerge.js'
import * as restoreProgress from '../../src/connection/restoreProgress.js'
import * as narrowScreen from '../../src/dom/narrowScreen.js'
import * as popupEffects from '../../src/dom/popupEffects.js'
import * as tableFocusReturn from '../../src/dom/tableFocusReturn.js'
import { HilosConnection } from '../../src/connection/HilosConnection.js'
import * as publicStatus from '../../src/status/index.js'
import * as testing from '../../src/testing/index.js'
import * as dateTimePicker from '../../src/primitives/dateTimePicker.js'
import * as dateTimePickerFactors from '../../src/primitives/dateTimePickerFactors.js'
import * as notificationPreferences from '../../src/notifications/notificationPreferences.js'
import * as publicStatusDerived from '../../src/status/derivedStatus.js'
import * as dateTimeZoneAdapter from '../../src/timeZone/dateTimeZoneAdapter.js'
import * as accountDeletion from '../../src/profile/accountDeletion.js'
import * as timeZonePicker from '../../src/timeZone/timeZonePicker.js'
import * as profileNameState from '../../src/profile/profileNameState.js'
import * as profileRenameMemory from '../../src/profile/profileRenameMemory.js'
import * as profileSessions from '../../src/profile/profileSessions.js'
import * as routedPages from '../../src/routing/routedPages.js'
import * as legalAgreements from '../../src/legal/legalAgreements.js'
import * as legalDocumentLabel from '../../src/legal/legalDocumentLabel.js'
import * as legalHistory from '../../src/legal/legalHistory.js'
import * as licenseDependencies from '../../src/license/licenseDependencies.js'
import * as profileHead from '../../src/profile/profileHead.js'

const packageRoot = fileURLToPath(new URL('../../', import.meta.url))
const sourceRoot = join(packageRoot, 'src')
const sections = {
  analytics,
  appearance,
  backup,
  'change-log': changeLog,
  communications,
  contacts,
  daemon,
  i18n,
  integrations,
  legal,
  logs,
  maintenance,
  moderation,
  security,
  settings,
  status,
  users,
}
const publicEntries: Record<string, Record<string, unknown>> = {
  './base': base,
  './status': publicStatus,
  ...Object.fromEntries(
    Object.entries(sections).map(([name, api]) => [`./admin/${name}`, api]),
  ),
}
/**
 * The values the reader's time zone exposes, listed by hand so
 * any other new export still fails the strict equality below.
 */
const timeZoneValues = [
  'bindTimeZoneState',
  'hilosBrowserTimeZone',
  'hilosOwnTimeZone',
  'hilosTimeZone',
  'readBrowserTimeZone',
  'resolveTimeZone',
]
/** The tab's language and region, shared by the base. */
const tabLanguageValues = ['bindTabLanguageState', 'hilosTabLanguage']
const tabLanguageTypes = ['HilosTabLanguage']
/** The choice that language was built from, and the ways to make one. */
const languageChoiceValues = [
  'bindLanguageChoiceState',
  'hilosLanguageChoice',
  'sendHilosLanguageChoice',
]
const languageChoiceTypes = ['HilosLanguageChoice']
const languageMenuValues = [
  'bindBrowserLanguages',
  'countryFlag',
  'formatHilosLanguageLabel',
  'hilosBrowserLanguages',
  'hilosLanguageMenu',
  'LANGUAGE_MENU_COPY',
  'readBrowserLanguages',
  'resolveLanguageMenu',
  'suggestBrowserLanguages',
]
const languageMenuTypes = [
  'HilosLanguageMenu',
  'HilosLanguageMenuRow',
  'HilosLanguageSuggestion',
]
const integerFormValues = ['integerFormsFor', 'selectIntegerForm'] as const
const translatedTextValues = [
  'renderTranslatedString',
  'translatedNounForCount',
  'translatedNounHeading',
  'translatedNounSchema',
  'translatedNounSingle',
  'translatedStringSchema',
]
const translatedTextTypes = ['HilosTranslatedNoun', 'HilosTranslatedString']
const pageTranslationsValues = ['pageTranslations'] as const
const pageTranslationsTypes = ['HilosPageTranslations']
const groupTranslationsValues = ['groupTranslations'] as const
const groupTranslationsTypes = ['HilosGroupTranslations']
const languageWindowValues = [
  'chooseInLanguageWindow',
  'closeLanguageWindow',
  'hilosLanguageWindowContent',
  'hilosLanguageWindowView',
  'LANGUAGE_WINDOW_COPY',
  'languageWindowMark',
  'openLanguageWindow',
  'resolveLanguageWindow',
  'showLanguageWindowView',
]
const languageWindowTypes = [
  'HilosLanguageWindowContent',
  'HilosLanguageWindowLanguage',
  'HilosLanguageWindowMark',
  'HilosLanguageWindowSuggestion',
  'HilosLanguageWindowVariant',
  'HilosLanguageWindowView',
]
const legalOverviewTypes = ['HilosLegalOverview']
/** The shared revision reader belongs only to the lazy Legal section. */
const legalRevisionValues = ['createHilosLegalRevision']
/** The card's sessions controller belongs only to the lazy Users section. */
const userSessionsValues = [
  'createHilosUserSessionEndWindows',
  'createHilosUserSessions',
] as const
const userSessionsTypes = [
  'HilosUserSession',
  'HilosUserSessionEndTarget',
  'HilosUserSessionEndWindows',
  'HilosUserSessions',
  'HilosUserSessionsEndAllTarget',
]
/** The distinct open-session field belongs only to the lazy Users section. */
const userRowValues = ['USER_OPEN_SESSION_COUNT_FIELD']
/** The page head's tab links resolver, shared by the base. */
const pageHeadValues = ['hilosTabLinks']
/** Public navigation types, shared by base. */
const pageHeadTypes = [
  'HilosPageHeadAction',
  'HilosPageTabLink',
  'HilosStaticPageNavigation',
]
/** The local dependency window API, shared by the base. */
const licenseDependenciesValues = [
  'createHilosLicenseDependencies',
  'HILOS_LICENSE_TABS',
]
const licenseDependenciesTypes = [
  'HilosLicenseDependenciesController',
  'HilosTableAuxiliaryAction',
]
/** Gregorian math belongs to base with independent source owners. */
const calendarValues = [
  'parseCalendarDate',
  'createCalendarDate',
  'calendarDaysInMonth',
  'calendarDateWeekday',
  'addCalendarDays',
  'addCalendarMonths',
  'addCalendarYears',
  'calendarWeekStart',
  'calendarWeekEnd',
  'calendarMonthMatrix',
]
const calendarTypes = [
  'CalendarDate',
  'CalendarWeekday',
  'CalendarDateParts',
  'CalendarMonthMatrix',
]
/** Exact zone facts belong to base with independent source owners. */
const dateTimeZoneValues = ['createIntlDateTimeZoneAdapter']
const dateTimeZoneTypes = [
  'LocalDateTimeParts',
  'DateTimeZoneCandidate',
  'DateTimeZoneResolution',
  'DateTimeZoneProjection',
  'DateTimeZoneAdapter',
]
/** Picker foundations belong only to base, with their original declarations. */
const dateTimePickerValues = [
  'createDateTimePickerController',
  'DEFAULT_DATE_TIME_PICKER_FACTORS',
  'DEFAULT_DATE_TIME_PICKER_LABELS',
]
const dateTimePickerTypes = [
  'DateTimePickerKind',
  'DateTimePickerCount',
  'ClockTime',
  'DateTimePickerValueMap',
  'DateTimePickerValue',
  'DateTimePickerEdge',
  'DateTimePickerPart',
  'DateTimePickerNumericPart',
  'DateTimePickerPartDraft',
  'DateTimePickerOffsetChoice',
  'DateTimePickerEndpointResult',
  'DateTimePickerEndpointSnapshot',
  'DateTimePickerResult',
  'DateTimePickerSnapshot',
  'DateTimePickerWeekday',
  'DateTimePickerDatePart',
  'DateTimePickerName',
  'DateTimePickerFactors',
  'DateTimePickerLabels',
  'DateTimePickerCommonOptions',
  'DateTimePickerOptions',
  'DateTimePickerController',
  'DateTimePickerCalendar',
  'DateTimePickerCalendarDay',
  'DateTimePickerCalendarGrid',
  'DateTimePickerCalendarSnapshot',
  'DateTimePickerCalendarSpan',
  'DateTimePickerCalendarWeekday',
]
/** Channel icons belong to base with independent source owners. */
const notificationChannelValues = ['notificationChannelIcon']
const popupEffectsValues = [
  'bindPopupDismiss',
  'revealPickerPanel',
  'revealNarrowPickerPanel',
]
const narrowScreenValues = ['bindNarrowScreen']
/** Public legal document APIs added for the Privacy page and shared SDK reader. */
const publicLegalValues = [
  'LEGAL_PRIVACY_SECTION',
  'PRIVACY_REVISION_TEXT_ACTION',
  'legalPrivacySchema',
  'legalPrivacySectionSchema',
  'LEGAL_PRIVACY_COPY',
  'createHilosLegalPrivacyStore',
  'describeHilosLegalPrivacyReader',
  'legalPublicDocumentSchema',
  'legalPublicDocumentSectionSchema',
  'LEGAL_PUBLIC_DOCUMENT_COPY',
  'createHilosLegalPublicDocumentStore',
  'describeHilosLegalPublicDocumentReader',
  'formatHilosLegalClause',
]
const publicLegalTypes = [
  'HilosLegalPrivacy',
  'HilosLegalPrivacyReaderState',
  'HilosLegalPrivacyReader',
  'HilosLegalPrivacyReaderContext',
  'HilosLegalPrivacyStore',
  'HilosLegalPublicDocument',
  'HilosLegalPublicDocumentCopy',
  'HilosLegalPublicDocumentReaderState',
  'HilosLegalPublicDocumentReader',
  'HilosLegalPublicDocumentReaderContext',
  'HilosLegalPublicDocumentOptions',
  'HilosLegalPublicDocumentStore',
]
/** Public history APIs shared by the base. */
const legalHistoryValues = [
  'LEGAL_TERMS_HISTORY_TABLE',
  'LEGAL_PRIVACY_HISTORY_TABLE',
  'LEGAL_HISTORY_PUBLISHED_ON_FIELD',
  'LEGAL_HISTORY_ORIGIN_FIELD',
  'createHilosLegalHistory',
  'hilosPublicLegalNavigation',
]
const legalHistoryTypes = [
  'HilosLegalHistory',
  'HilosLegalHistoryRow',
  'HilosLegalHistoryReader',
]
/** The moment and number formatters' public declarations, with their reader. */
const momentValues = [
  'formatMoment',
  'formatNumber',
  'hilosReaderDisplay',
  'HILOS_DEFAULT_READER_FORMATS',
  'hilosTabPickerFactors',
]
const momentTypes = ['MomentFormatOptions', 'HilosReaderDisplay']
/** One common live-loss controller, shared by base. */
const accessLossValues = [
  'ACCESS_LOSS_COPY',
  'bindAccessLoss',
  'hilosAccessLossReason',
  'isEndedSessionReason',
  'sessionAccessLossReason',
]
const accessLossTypes = ['AccessLossReason']
/** The profile picker is one shared base implementation and type owner. */
const timeZonePickerValues = ['createHilosTimeZonePicker']
const timeZonePickerTypes = [
  'HilosTimeZonePicker',
  'HilosTimeZonePickerRegion',
  'HilosTimeZonePickerRow',
]
/** The staged profile head has one factory and type owner in base. */
const profileHeadValues = ['createHilosProfileHeadStore']
const profileHeadTypes = ['HilosProfileHeadStore']
const profileSessionEndValues = ['createHilosProfileSessionEndWindows']
const profileSessionEndTypes = [
  'HilosProfileSessionEndWindows',
  'HilosProfileSessionEndWindowsOptions',
]
/** The held name snapshot has one eager owner, shared by base. */
const profileNameStateValues = [
  'bindProfileNameState',
  'hilosProfileNameAccess',
  'hilosProfileNameIdentity',
  'hilosProfileNameState',
  'hilosProfileNameStateKnown',
  'profileNameStateSchema',
  'SIGNAL_PROFILE_NAME_STATE',
]
const profileNameStateTypes = [
  'HilosProfileNameChange',
  'HilosProfileNameState',
]
/** Tab-local edit data has one owner without a runtime edge to the rename flow. */
const profileRenameMemoryValues = [
  'clearProfileRenameMemory',
  'PROFILE_RENAME_BROWSER_VALUE',
  'PROFILE_RENAME_MEMORY_STORAGE_KEY',
  'profileRenameMemorySchema',
  'readProfileRenameMemory',
  'writeProfileRenameMemory',
]
const profileRenameMemoryTypes = ['HilosProfileRenameMemory']
/** Detached edit data is shared by base, owned by the row session. */
const rowEditTypes = ['HilosRowEditCheckpoint']
/** Pure line merging has one implementation and field-typed strategies. */
const textLineMergeValues = ['mergeTextLines']
const textLineMergeTypes = ['TextLineMergeResult']
const rowEditMergeTypes = ['RowEditMergeResult', 'RowEditMergers']
/** Security page readers belong only to their lazy section. */
const securityOverviewValues = [
  'SECURITY_OVERVIEW_DATA',
  'createHilosSecurityOverview',
]
const securityOverviewTypes = [
  'HilosSecurityOverview',
  'HilosSecurityOverviewContext',
]
const oauthProviderHeadValues = [
  'OAUTH_PROVIDER_HEAD_DATA',
  'createHilosOAuthProviderHead',
]
const oauthProviderHeadTypes = [
  'HilosOAuthProviderHead',
  'HilosOAuthProviderHeadContext',
]
/** Provider name/key conversions belong only to the lazy Security section. */
const oauthProviderValues = ['hilosOAuthProviderName', 'hilosOAuthProviderKey']
/** An ordinary OAuth field's display value belongs only to the lazy Security section. */
const oauthFieldDisplayValues = ['hilosOauthFieldDisplayValue']
/** The overview's new API belongs only to the lazy Analytics section. */
const analyticsOverviewValues = [
  'ANALYTICS_OVERVIEW_SECTION',
  'ANALYTICS_OVERVIEW_COPY',
  'hilosAnalyticsOverviewSnapshotSchema',
  'createHilosAnalyticsOverview',
  'analyticsOverviewTiles',
]
const analyticsOverviewTypes = [
  'HilosAnalyticsOverviewSnapshot',
  'HilosAnalyticsOverview',
  'HilosAnalyticsOverviewTile',
]
/** Period and People are section-only APIs, beside the Analytics overview. */
const analyticsPeriodValues = [
  'ANALYTICS_PERIOD_FILTER',
  'ANALYTICS_PERIOD_TIME_ZONE_FILTER',
  'ANALYTICS_PERIOD_WEEK_START_TS_FILTER',
  'ANALYTICS_PERIOD_DAY_START_TS_FILTER',
  'ANALYTICS_PERIOD_HOUR_START_TS_FILTER',
  'ANALYTICS_PERIOD_COPY',
  'createHilosAnalyticsPeriod',
]
const analyticsPeriodTypes = [
  'AnalyticsPeriod',
  'AnalyticsPeriodContext',
  'HilosAnalyticsPeriodOptions',
  'HilosAnalyticsPeriod',
]
const analyticsPeopleValues = [
  'ANALYTICS_PEOPLE_TABLE',
  'ANALYTICS_PEOPLE_SLOT',
  'ANALYTICS_PERSON_ROW_KEY_FIELD',
  'ANALYTICS_PERSON_NAME_FIELD',
  'ANALYTICS_PERSON_SESSION_COUNT_FIELD',
  'ANALYTICS_PERSON_LAST_SEEN_TS_FIELD',
  'resolveHilosAnalyticsPersonRow',
  'formatAnalyticsPersonName',
  'formatAnalyticsPeopleTime',
  'createHilosAnalyticsPeopleTable',
]
const analyticsPeopleTypes = [
  'HilosAnalyticsPersonRow',
  'HilosAnalyticsPeopleOptions',
  'HilosAnalyticsPeopleTable',
]
/** The browser-session list belongs only to its lazy Analytics section. */
const analyticsSessionListValues = [
  'ANALYTICS_BROWSER_SESSION_LIST_TABLE',
  'ANALYTICS_BROWSER_SESSION_LIST_SLOT',
  'ANALYTICS_BROWSER_SESSIONS_PERIOD_ROUTE_PARAM',
  'ANALYTICS_BROWSER_SESSION_LIST_ROW_KEY_FIELD',
  'ANALYTICS_BROWSER_SESSION_LIST_LAST_SIGNED_IN_USER_ID_FIELD',
  'ANALYTICS_BROWSER_SESSION_LIST_LAST_SIGNED_IN_USER_NAME_FIELD',
  'ANALYTICS_BROWSER_SESSION_LIST_BROWSER_FIELD',
  'ANALYTICS_BROWSER_SESSION_LIST_FIRST_SEEN_TS_FIELD',
  'ANALYTICS_BROWSER_SESSION_LIST_LAST_SEEN_TS_FIELD',
  'ANALYTICS_BROWSER_SESSION_LIST_ACTION_COUNT_FIELD',
  'readAnalyticsBrowserSessionsAddress',
  'analyticsBrowserSessionsPath',
  'resolveHilosAnalyticsBrowserSessionListRow',
  'formatAnalyticsBrowserSessionListPerson',
  'formatAnalyticsBrowserSessionListTime',
  'createHilosAnalyticsBrowserSessionListTable',
]
const analyticsSessionListTypes = [
  'HilosAnalyticsBrowserSessionListRow',
  'HilosAnalyticsBrowserSessionListAddress',
  'HilosAnalyticsBrowserSessionListOptions',
  'HilosAnalyticsBrowserSessionListTable',
]
/** Closed table text policy additions, shared by base. */
const tableTextValues = ['hilosTableRowHeight', 'hilosTableTextClass']
const tableTextTypes = [
  'HilosTableLineCount',
  'HilosTableTextRem',
  'HilosTableRowHeight',
]
/** Local view declarations have one public owner in base. */
const tableViewValues = ['TABLE_VIEW_COPY', 'hilosTableViews']
const tableViewTypes = ['HilosTableView', 'HilosTableViews']
/** Browser preference binding and declaration share one eager implementation. */
const tableViewPreferenceValues = [
  'TABLE_VIEW_STORAGE_KEY',
  'TABLE_VIEW_BROWSER_VALUE',
  'bindTableViewPreference',
]
/** Table row message additions, shared by base. */
const tableRowMessageValues = ['hilosTableRowMessageCells']
const tableRowMessageTypes = [
  'HilosTableRowMessage',
  'HilosTableRowMessageCell',
]
const tableSelectionConfirmValues = [
  'createHilosTableSelectionConfirm',
  'HILOS_TABLE_SELECTION_CONFIRM_COPY',
]
const tableSelectionConfirmTypes = [
  'HilosTableSelectionConfirm',
  'HilosTableSelectionConfirmTarget',
]
/** Explicit table focus return additions, with one DOM owner for base. */
const tableFocusReturnValues = ['captureTableFocusReturnTarget']
const tableFocusReturnTypes = ['TableFocusReturnRow']
/** New communications APIs stay on their lazy section, outside base. */
const channelSummaryValues = [
  'CHANNEL_SUMMARY_DATA',
  'channelSummarySchema',
  'createHilosChannelSummary',
]
const channelSummaryTypes = ['HilosChannelSummary']
/** Frame APIs are lazy-section additions, without base exports. */
const letterFrameValues = [
  'LETTER_FRAME_DATA',
  'LETTER_FRAME_FIELD',
  'letterFrameSchema',
  'createHilosChannelFrame',
]
const letterFrameTypes = ['HilosLetterFrame']
const letterFrameEditValues = ['createHilosChannelFrameEdit']
const letterFrameEditTypes = [
  'HilosChannelFrameEditFields',
  'HilosChannelFrameEditForm',
]
/** Connection interaction APIs added to the shared shell's core surface. */
const connectionInteractionValues = [
  'bindInteractionBlock',
  'createConnectionInteractionState',
  'CONNECTION_INTERACTION_COPY',
  'HILOS_CONNECTION_STATUS_TEXT_ID',
  'HILOS_INTERACTION_BLOCKED_ATTR',
  'HILOS_INTERACTION_REGION_ATTR',
]
const connectionInteractionTypes = ['ConnectionInteractionState']
/** Retired empty-copy exports, kept out of the frozen compatibility snapshot. */
const analyticsOverviewRemovedValues = [
  'ANALYTICS_OVERVIEW_EMPTY_TEXT',
  'ANALYTICS_OVERVIEW_OPEN_USERS_LABEL',
]
const moderationValues = [
  'PROFILE_PHOTO_KIND',
  'SIGNAL_MODERATION_CHECK',
  'moderationCheckSchema',
]
/** Clock projection APIs belong to the lazy Daemon section. */
const daemonClockValues = [
  'daemonNodeClockSchema',
  'formatDaemonNodeClock',
  'formatDaemonNodeClockWarning',
]
const daemonClockTypes = ['HilosDaemonNodeClock']
/** Approved Integrations exports; keep the base graph unchanged. */
const integrationsOverviewValues = [
  'INTEGRATIONS_OVERVIEW_DATA',
  'createHilosIntegrationsOverview',
  'hilosServiceKeysTile',
  'integrationsOverviewSchema',
]
const integrationsServiceKeysValues = [
  'HILOS_INTEGRATIONS_SERVICE_KEYS_COPY',
  'HILOS_MODEL_SERVICE_KEY_SETTINGS_SEARCH',
  'INTEGRATIONS_SERVICE_KEYS_DATA',
  'INTEGRATIONS_SERVICE_KEYS_TABLE',
  'INTEGRATIONS_SERVICE_KEY_SLOT',
  'SERVICE_KEY_FILTER_SECTION',
  'SERVICE_KEY_FILTER_SOURCE',
  'SERVICE_KEY_LABEL_FIELD',
  'SERVICE_KEY_SERVICE_FIELD',
  'SERVICE_KEY_SOURCE_FIELD',
  'createHilosIntegrationsServiceKeyActions',
  'createHilosIntegrationsServiceKeysTable',
  'hilosServiceKeySectionSearch',
  'hilosServiceKeyValue',
  'integrationsServiceKeysDataSchema',
  'serviceKeyRowSchema',
]
const integrationsServiceKeyWindowsValues = [
  'createHilosIntegrationsServiceKeyWindows',
]
/** Approved Contacts admin exports; keep the base graph unchanged. */
const contactsAdminValues = [
  'CONTACT_BLOCKS_SLOT',
  'CONTACTS_SLOT',
  'HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY',
  'HILOS_ADMIN_CONTACTS_LIST',
  'HILOS_ADMIN_CONTACT_BLOCKS_LIST',
  'HILOS_ADMIN_CONTACT_TYPES_KEY',
  'createHilosContactsAdmin',
  'groupAdminContacts',
]
const contactsAddValues = [
  'HILOS_CONTACT_ADD_ACTION',
  'HILOS_CONTACT_ADD_COPY',
  'createHilosContactAdd',
]
const contactsEditValues = [
  'HILOS_CONTACTS_CONTACT_UPDATE_ACTION',
  'createHilosContactEdit',
]
const contactsBlockAddValues = [
  'HILOS_CONTACTS_BLOCK_ADD_ACTION',
  'HILOS_CONTACTS_BLOCK_ADD_COPY',
  'createHilosContactsBlockAdd',
]
const contactsBlockDeleteValues = [
  'HILOS_CONTACTS_BLOCK_DELETE_ACTION',
  'HILOS_CONTACTS_BLOCK_DELETE_COPY',
  'createHilosContactsBlockDelete',
]
const contactsBlockEditValues = [
  'HILOS_CONTACTS_BLOCK_UPDATE_ACTION',
  'HILOS_CONTACTS_BLOCK_EDIT_COPY',
  'createHilosContactsBlockEdit',
]
const contactsIntroLineEditValues = [
  'HILOS_CONTACTS_INTRO_LINE_UPDATE_ACTION',
  'HILOS_CONTACTS_INTRO_LINE_EDIT_COPY',
  'createHilosContactsIntroLineEdit',
]
const contactsDeleteValues = [
  'HILOS_CONTACTS_CONTACT_DELETE_ACTION',
  'HILOS_CONTACT_DELETE_COPY',
  'createHilosContactDelete',
]
const contactsDeleteTypes = ['HilosContactDeleteTarget', 'HilosContactDelete']
const contactVisibilityValues = [
  'HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION',
  'dispatchHilosContactVisibility',
]
const contactsMoveValues = [
  'HILOS_CONTACTS_BLOCK_MOVE_ACTION',
  'HILOS_CONTACTS_CONTACT_MOVE_ACTION',
  'HILOS_CONTACTS_MOVE_COPY',
  'dispatchHilosContactsMove',
  'hilosContactsMoveFocusTarget',
]
const contactsMoveTypes = ['HilosContactsMoveDirection']
/** Approved Status exports; keep the base graph unchanged. */
const statusValues = [
  'HILOS_STATUS_ACTION_COPY',
  'HILOS_STATUS_ADD_UPDATE_ACTION',
  'HILOS_STATUS_CANCEL_PUBLICATION_ACTION',
  'HILOS_STATUS_COMPONENTS_COPY',
  'HILOS_STATUS_COMPONENTS_TABLE',
  'HILOS_STATUS_COMPONENT_SLOT',
  'HILOS_STATUS_COPY',
  'HILOS_STATUS_DATA',
  'HILOS_STATUS_PUBLISH_NOW_ACTION',
  'HILOS_STATUS_SUBSCRIBERS_COPY',
  'HILOS_STATUS_SUBSCRIBERS_DATA',
  'HILOS_STATUS_SUBSCRIBERS_TABLE',
  'HILOS_STATUS_SUBSCRIBER_REMOVE_ACTION',
  'HILOS_STATUS_SUBSCRIBER_SLOT',
  'STATUS_COMPONENT_AGENT_TYPE_FIELD',
  'STATUS_COMPONENT_DESCRIPTION_FIELD',
  'STATUS_COMPONENT_FILTER_STATE',
  'STATUS_COMPONENT_NAME_FIELD',
  'STATUS_COMPONENT_STATE_FIELD',
  'STATUS_SUBSCRIBER_CONFIRMED_FIELD',
  'STATUS_SUBSCRIBER_EMAIL_FIELD',
  'STATUS_SUBSCRIBER_FILTER_CONFIRMED',
  'STATUS_SUBSCRIBER_SUBSCRIBED_AT_FIELD',
  'createHilosStatusActions',
  'createHilosStatusComponentsTable',
  'createHilosStatusIncidentController',
  'createHilosStatusState',
  'createHilosStatusSubscriberController',
  'createHilosStatusSubscribersActions',
  'createHilosStatusSubscribersState',
  'createHilosStatusSubscribersTable',
  'hilosStatusIncidentCard',
  'resolveHilosStatusComponentRow',
  'resolveHilosStatusSubscriberRow',
  'statusComponentSchema',
  'statusComponentStateSchema',
  'statusIncidentSchema',
  'statusIncidentUpdateSchema',
  'statusOverviewSchema',
  'statusSubscriberCountsSchema',
  'statusSubscriberSchema',
  'statusSubscribersDataSchema',
]
/** Works belongs only to the lazy Status section, past its compatibility API. */
const statusWorksValues = [
  'HILOS_STATUS_WORKS_DATA',
  'HILOS_STATUS_WORKS_TABLE',
  'HILOS_STATUS_WORK_SLOT',
  'STATUS_WORK_FILTER_COMPONENT_KEY',
  'STATUS_WORK_ID_FIELD',
  'STATUS_WORK_PUBLIC_ID_FIELD',
  'STATUS_WORK_TITLE_FIELD',
  'STATUS_WORK_DESCRIPTION_FIELD',
  'STATUS_WORK_COMPONENT_KEYS_FIELD',
  'STATUS_WORK_STARTS_AT_FIELD',
  'STATUS_WORK_ENDS_AT_FIELD',
  'STATUS_WORK_VERSION_FIELD',
  'STATUS_WORK_CANCELED_AT_FIELD',
  'STATUS_WORK_CONSUMED_AT_FIELD',
  'STATUS_WORK_EXPIRED_AT_FIELD',
  'STATUS_WORK_LAST_MAIL_QUEUED_AT_FIELD',
  'statusPublicWorkSchema',
  'statusScheduledWorksSchema',
  'statusWorksDataSchema',
  'statusWorkSchema',
  'resolveHilosStatusWorkRow',
  'HILOS_STATUS_WORKS_COPY',
  'createHilosStatusWorksState',
  'createHilosStatusWorksTable',
]
const statusWorksTypes = [
  'HilosStatusPublicWork',
  'HilosStatusWorksData',
  'HilosStatusWorkRow',
  'HilosStatusWorksContext',
  'HilosStatusWorksState',
  'HilosStatusWorksTable',
]
const statusWorkActionValues = [
  'HILOS_STATUS_WORK_SCHEDULE_ACTION',
  'HILOS_STATUS_WORK_CHANGE_ACTION',
  'HILOS_STATUS_WORK_CANCEL_ACTION',
  'HILOS_STATUS_WORK_ACTION_COPY',
  'createHilosStatusWorkCreate',
  'createHilosStatusWorkEdit',
  'createHilosStatusWorkCancel',
]
const statusWorkActionTypes = [
  'HilosStatusWorkForm',
  'HilosStatusWorkEditFields',
  'HilosStatusWorkRequest',
  'HilosStatusWorkTarget',
  'HilosStatusWorkCreate',
  'HilosStatusWorkEdit',
  'HilosStatusWorkCancel',
  'HilosStatusWorkCancelTarget',
]
const statusHistoryValues = [
  'HILOS_STATUS_HISTORY_DATA',
  'HILOS_STATUS_HISTORY_TABLE',
  'HILOS_STATUS_HISTORY_SLOT',
  'STATUS_HISTORY_FILTER_COMPONENT_KEY',
  'STATUS_HISTORY_FILTER_OUTCOME',
  'STATUS_HISTORY_FILTER_FROM',
  'STATUS_HISTORY_FILTER_TO',
  'STATUS_HISTORY_FILTER_TIME_ZONE',
  'STATUS_HISTORY_STARTED_AT_FIELD',
  'STATUS_HISTORY_ENDED_AT_FIELD',
  'STATUS_HISTORY_COMPLETION_OBSERVED_AT_FIELD',
  'STATUS_HISTORY_PUBLISHED_AT_FIELD',
  'STATUS_HISTORY_OUTCOME_FIELD',
  'STATUS_HISTORY_TITLE_FIELD',
  'STATUS_HISTORY_SEVERITY_FIELD',
  'STATUS_HISTORY_ANNOUNCEMENT_KNOWN_FIELD',
  'STATUS_HISTORY_WORK_PUBLIC_ID_FIELD',
  'statusHistoryDataSchema',
  'statusHistoryRowSchema',
  'resolveHilosStatusHistoryRow',
  'HILOS_STATUS_HISTORY_COPY',
  'hilosStatusHistoryDuration',
  'createHilosStatusHistoryState',
  'createHilosStatusHistoryTable',
]
const statusHistoryTypes = [
  'HilosStatusHistoryData',
  'HilosStatusHistoryRow',
  'HilosStatusHistoryState',
  'HilosStatusHistoryTable',
]
/** The public file reader is its own lazy entry, separate from admin Status. */
const publicStatusValues = [
  'STATUS_SUBSCRIBE_ACTION',
  'STATUS_SUBSCRIPTION_CONFIRM_ACTION',
  'STATUS_SUBSCRIPTION_COPY',
  'STATUS_UNSUBSCRIBE_ACTION',
  'STATUS_UNSUBSCRIBE_PREVIEW_ACTION',
  'createPublicStatus',
  'createStatusSubscription',
  'publicStatusBanner',
  'publicStatusCandidateSchema',
  'publicStatusComponentSchema',
  'publicStatusDayLabel',
  'publicStatusDayStrips',
  'publicStatusFileSchema',
  'publicStatusHeartbeatSchema',
  'publicStatusHistory',
  'publicStatusMaintenancePeriodSchema',
  'publicStatusOutageSchema',
  'publicStatusOutageViews',
  'publicStatusOverall',
  'publicStatusSilencePeriodSchema',
  'publicStatusUpdateSchema',
  'publicStatusWorkSchema',
  'readPublicStatusFiles',
]
/** Maintenance derivations are additions to /status only, beyond its legacy API. */
const publicStatusDerivedValues = [
  'publicStatusCurrentMaintenance',
  'publicStatusUpcomingWorks',
]
const publicStatusDerivedTypes = [
  'PublicStatusAnnouncement',
  'PublicStatusCurrentMaintenanceView',
  'PublicStatusWorkView',
]
/** The original deletion duration, shared by the base. */
const accountDeletionValues = ['accountDeletionGraceDays']
/** The verifier confirmation belongs to the lazy Maintenance section. */
const maintenanceCircleRemoveValues = ['createHilosMaintenanceCircleRemove']
const maintenanceCircleRemoveTypes = [
  'HilosMaintenanceCircleRemove',
  'HilosMaintenanceCircleRemoveTarget',
]
/** Maintenance Words APIs stay exclusive to their lazy section. */
const maintenanceWordsValues = [
  'HILOS_MAINTENANCE_WORDS_COLUMNS',
  'HILOS_MAINTENANCE_WORDS_COPY',
  'HILOS_MAINTENANCE_WORDS_SLOT',
  'HILOS_MAINTENANCE_WORDS_TABLE',
  'MAINTENANCE_WORDS_BANNER_MESSAGE_FIELD',
  'MAINTENANCE_WORDS_MESSAGE_FIELD',
  'MAINTENANCE_WORDS_OPERATION_FIELD',
  'MAINTENANCE_WORDS_TITLE_FIELD',
  'MAINTENANCE_WORDS_USES_DEFAULT_FIELD',
  'createHilosMaintenanceWordsTable',
  'resolveHilosMaintenanceWordsRow',
]
const maintenanceWordsTypes = [
  'HilosMaintenanceWordsRow',
  'HilosMaintenanceWordsTable',
]
/** Maintenance Nodes APIs stay exclusive to their lazy section. */
const maintenanceNodesValues = [
  'HILOS_MAINTENANCE_NODES_COLUMNS',
  'HILOS_MAINTENANCE_NODES_COPY',
  'HILOS_MAINTENANCE_NODES_SLOT',
  'HILOS_MAINTENANCE_NODES_TABLE',
  'MAINTENANCE_NODE_ID_FIELD',
  'MAINTENANCE_NODE_IS_INITIATOR_FIELD',
  'MAINTENANCE_NODE_IS_LEADER_FIELD',
  'MAINTENANCE_NODE_PHASE_FIELD',
  'MAINTENANCE_NODE_QUIESCED_FIELD',
  'MAINTENANCE_NODE_REPORT_STATE_FIELD',
  'createHilosMaintenanceNodesTable',
  'hilosMaintenanceNodePresentation',
  'hilosMaintenanceNodeRowMessage',
  'resolveHilosMaintenanceNodeRow',
]
const maintenanceNodesTypes = [
  'HilosMaintenanceNodePresentation',
  'HilosMaintenanceNodeRow',
  'HilosMaintenanceNodesTable',
]
/** Watchdog presentation APIs stay exclusive to the lazy Maintenance section. */
const maintenanceWatchdogValues = [
  'HILOS_MAINTENANCE_WATCHDOG_COPY',
  'hilosMaintenanceWatchdogAlert',
  'hilosMaintenanceWatchdogThresholds',
]
const maintenanceWatchdogTypes = [
  'HilosMaintenanceWatchdogAlert',
  'HilosMaintenanceWatchdogThresholds',
]
/** The node table and threshold verdict stay exclusive to the lazy Logs section. */
const logNodesValues = [
  'createHilosLogNodesTable',
  'resolveHilosLogNodeRow',
  'NODE_ID_FIELD',
  'NODE_LAST_ROTATION_AT_FIELD',
  'NODE_LIVE_BYTES_FIELD',
  'NODE_ARCHIVE_BYTES_FIELD',
  'NODE_GROWTH_BYTES_PER_DAY_FIELD',
  'NODE_BATCHES_DUE_FOR_TAKEOUT_FIELD',
  'logsOverviewThresholdPassed',
]
const logNodesTypes = [
  'HilosLogNodeRow',
  'HilosLogNodesContext',
  'HilosLogNodesTable',
]
/** Detail APIs stay exclusive to their lazy section. */
const adminModerationKindValues = ['createHilosModerationKind']
const adminModerationKindTypes = ['HilosModerationKind']
const adminModerationRulesValues = [
  'HILOS_MODERATION_RULES_TABLE',
  'HILOS_MODERATION_RULE_SLOT',
  'HilosModerationRuleRowKey',
  'createHilosModerationRules',
  'resolveHilosModerationRuleRow',
  'moderationKindRulesPath',
]
const adminModerationRulesTypes = [
  'HilosModerationRuleRow',
  'HilosModerationRules',
]
const adminModerationRuleAddValues = [
  'HILOS_MODERATION_RULE_ADD_ACTION',
  'HILOS_MODERATION_RULE_ADD_COPY',
  'createHilosModerationRuleAdd',
]
const adminModerationRuleAddTypes = [
  'HilosModerationRulesContext',
  'HilosModerationRuleAdd',
]
const adminModerationRuleDeleteValues = [
  'HILOS_MODERATION_RULE_DELETE_ACTION',
  'HILOS_MODERATION_RULE_DELETE_COPY',
  'createHilosModerationRuleDelete',
]
const adminModerationRuleDeleteTypes = [
  'HilosModerationRuleDeleteTarget',
  'HilosModerationRuleDelete',
]
const adminModerationRuleEditValues = [
  'HILOS_MODERATION_RULE_UPDATE_ACTION',
  'HILOS_MODERATION_RULE_EDIT_COPY',
  'createHilosModerationRuleEdit',
]
const adminModerationRuleEditTypes = [
  'HilosModerationRuleEditTarget',
  'HilosModerationRuleEdit',
]
/** Additive presentation APIs belong only to the lazy Change Log section. */
const changeLogPresentationValues = [
  'changeLogMutationBadge',
  'changeLogHistoryChangeLines',
  'CHANGE_LOG_BATCH_MONTH_FIELD',
  'CHANGE_LOG_BATCH_STATE_FIELD',
  'CHANGE_LOG_BATCH_ENTRIES_FIELD',
  'CHANGE_LOG_BATCH_DATABASE_BYTES_FIELD',
  'CHANGE_LOG_BATCH_FILE_BYTES_FIELD',
  'CHANGE_LOG_BATCH_RETURN_REFUSAL_FIELD',
  'resolveHilosChangeLogBatchesRow',
  'CHANGE_LOG_BATCH_STATES',
  'changeLogBatchState',
  'formatChangeLogBatchMonth',
  'formatChangeLogBatchEntries',
  'formatChangeLogBatchWeight',
  'formatChangeLogBatchFileSize',
  'CHANGE_LOG_ARCHIVE_NOTE',
  'CHANGE_LOG_BATCH_WAIT',
  'CHANGE_LOG_BATCH_SENT_BACK',
  'isChangeLogBatchSentBack',
  'CHANGE_LOG_ARCHIVE_EMPTY',
  'CHANGE_LOG_ARCHIVE_RETURNED_FILTER',
  'createHilosChangeLogBatchesTable',
  'HILOS_CHANGE_LOG_BATCH_RETURN_ACTION',
  'HILOS_CHANGE_LOG_BATCH_RETURN_COPY',
  'createHilosChangeLogBatchReturn',
  'HILOS_CHANGE_LOG_BATCH_SEND_BACK_ACTION',
  'HILOS_CHANGE_LOG_BATCH_SEND_BACK_COPY',
  'createHilosChangeLogBatchSendBack',
  'formatChangeLogCustomTriggers',
  'changeLogCustomTriggerBadge',
  'changeLogTriggerOwnerBadge',
  'changeLogTableOpens',
  'CHANGE_LOG_TABLES_CUSTOM_TRIGGERS_ON_FIELD',
  'CHANGE_LOG_TABLES_CUSTOM_TRIGGERS_NOTE',
]
const changeLogPresentationTypes = [
  'HilosChangeLogHistoryChangeLine',
  'HilosChangeLogBatchState',
  'HilosChangeLogBatchesRow',
  'HilosChangeLogBatchesTable',
  'HilosChangeLogBatchReturnTarget',
  'HilosChangeLogBatchReturn',
  'HilosChangeLogBatchSendBackTarget',
  'HilosChangeLogBatchSendBack',
]
const changeLogPresentation = {
  changeLogMutationBadge,
  changeLogHistoryChangeLines,
  ...changeLogBatches,
  ...changeLogBatchReturn,
  ...changeLogBatchSendBack,
  formatChangeLogCustomTriggers,
  changeLogCustomTriggerBadge,
  changeLogTriggerOwnerBadge,
  changeLogTableOpens,
  CHANGE_LOG_TABLES_CUSTOM_TRIGGERS_ON_FIELD,
  CHANGE_LOG_TABLES_CUSTOM_TRIGGERS_NOTE,
}

/**
 * Follow emitted ESM edges, so type-only imports never become fake runtime edges.
 * A real tsc dist walk is also run against the SDK build at handover.
 *
 * @param entry Source entry relative to src.
 */
function runtimeClosure(entry: string): string[] {
  const visited = new Set<string>()
  function visit(file: string): void {
    if (visited.has(file)) return
    visited.add(file)
    const output = ts.transpileModule(readFileSync(file, 'utf8'), {
      compilerOptions: {
        target: ts.ScriptTarget.ES2022,
        module: ts.ModuleKind.ESNext,
      },
    }).outputText
    const module = ts.createSourceFile(
      file,
      output,
      ts.ScriptTarget.Latest,
      true,
      ts.ScriptKind.JS,
    )
    for (const statement of module.statements) {
      if (
        (!ts.isImportDeclaration(statement) &&
          !ts.isExportDeclaration(statement)) ||
        statement.moduleSpecifier === undefined ||
        !ts.isStringLiteral(statement.moduleSpecifier)
      ) {
        continue
      }
      const specifier = statement.moduleSpecifier.text
      if (specifier.startsWith('.')) {
        expect(specifier.endsWith('.js')).toBe(true)
        visit(resolve(dirname(file), specifier.replace(/\.js$/, '.ts')))
      } else {
        expect([
          '@vue/reactivity',
          'libphonenumber-js/min',
          'qrcode-generator',
          'zod',
        ]).toContain(specifier)
        if (specifier === 'libphonenumber-js/min') {
          expect(relative(sourceRoot, file)).toBe('format/phoneNumber.ts')
        }
      }
    }
  }
  visit(join(sourceRoot, entry))

  return [...visited].map((file) => relative(sourceRoot, file)).sort()
}

const legalOverviewValues = [
  'LEGAL_OVERVIEW_SECTION',
  'legalOverviewSchema',
  'createHilosLegalOverview',
]

const profileRenameValues = [
  'PROFILE_NAME_SET_ACTION',
  'createHilosProfileRename',
]

describe('core public entries', () => {
  it('returns a structural navigator from the public router factory', () => {
    const factory: typeof import('@hilos/core/base').createHilosRouter = (
      router,
      pages,
      env,
    ): base.HilosRouter => base.createHilosRouter(router, pages, env)

    expectTypeOf<
      ReturnType<typeof import('@hilos/core/base').createHilosRouter>
    >().toEqualTypeOf<base.HilosRouter>()
    expectTypeOf<
      import('@hilos/core/base').HilosNavigationState
    >().toEqualTypeOf<base.HilosNavigationState>()
    expectTypeOf<
      import('@hilos/core/admin/settings').HilosSettingsNavigation
    >().toEqualTypeOf<settings.HilosSettingsNavigation>()
    expect(factory).toBeTypeOf('function')
  })

  it('keeps merge cancellation values and types in the lazy users entry', () => {
    expect(users.createHilosAccountMergeCancel).toBe(
      mergeCancel.createHilosAccountMergeCancel,
    )
    expect(users.HILOS_ACCOUNT_MERGE_CANCEL_COPY).toBe(
      mergeCancel.HILOS_ACCOUNT_MERGE_CANCEL_COPY,
    )
    for (const name of [
      'createHilosAccountMergeCancel',
      'HILOS_ACCOUNT_MERGE_CANCEL_COPY',
    ]) {
      expect(base).not.toHaveProperty(name)
    }
    expectTypeOf<users.HilosAccountMergeCancel>().toEqualTypeOf<mergeCancel.HilosAccountMergeCancel>()
  })

  it('keeps the backup deletion confirmation in the lazy backup entry', () => {
    for (const name of [
      'createHilosBackupDelete',
      'HILOS_BACKUP_DELETE_COPY',
    ] as const) {
      expect(backup[name]).toBe(backupDelete[name])
      expect(base).not.toHaveProperty(name)
    }
    expectTypeOf<backup.HilosBackupDelete>().toEqualTypeOf<backupDelete.HilosBackupDelete>()
    expectTypeOf<backup.HilosBackupDeleteTarget>().toEqualTypeOf<backupDelete.HilosBackupDeleteTarget>()
  })

  it('keeps the lifecycle confirmation in the lazy users entry', () => {
    expect(users.createHilosUserLifecycleWindow).toBe(
      userLifecycleWindow.createHilosUserLifecycleWindow,
    )
    expect(base).not.toHaveProperty('createHilosUserLifecycleWindow')
    expectTypeOf<users.HilosUserLifecycleWindow>().toEqualTypeOf<userLifecycleWindow.HilosUserLifecycleWindow>()
    expectTypeOf<users.HilosUserLifecycleWindowTarget>().toEqualTypeOf<userLifecycleWindow.HilosUserLifecycleWindowTarget>()
  })

  it('exports the Users session controllers only from the lazy Users entry', () => {
    const entries = {
      ...publicEntries,
      './build/initial-bundle-budget': initialBundleBudget,
      './testing': testing,
    }
    for (const name of userSessionsValues) {
      expect(users, name).toHaveProperty(name)
      expect(users[name], name).toBe(userSessions[name])
      for (const [entry, api] of Object.entries(entries)) {
        if (entry !== './admin/users') {
          expect(api, `${entry}:${name}`).not.toHaveProperty(name)
        }
      }
    }
  })

  it('exports the local dependency controller from one implementation in base', () => {
    expect(base.createHilosLicenseDependencies).toBe(
      licenseDependencies.createHilosLicenseDependencies,
    )
    expect(base.HILOS_LICENSE_TABS).toBe(licenseDependencies.HILOS_LICENSE_TABS)
    expectTypeOf<base.HilosLicenseDependenciesController>().toEqualTypeOf<licenseDependencies.HilosLicenseDependenciesController>()
    expect(base.HILOS_LICENSE_TABS).toEqual([
      { page: base.HilosPages.LICENSE, label: 'License' },
      { page: base.HilosPages.LICENSE_DEPENDENCIES, label: 'Dependencies' },
    ])
  })

  it('exports public history from one implementation in base', () => {
    for (const name of legalHistoryValues) {
      const value = legalHistory[name as keyof typeof legalHistory]
      expect(base[name as keyof typeof base], name).toBe(value)
    }
  })

  it('publishes base, public Status and exactly seventeen admin sections with one tsc output per source', () => {
    const manifest = JSON.parse(
      readFileSync(join(packageRoot, 'package.json'), 'utf8'),
    ) as {
      exports: Record<string, Record<string, string>>
    }
    expect(Object.keys(sections)).toHaveLength(17)
    expect(Object.keys(manifest.exports).sort()).toEqual(
      [
        './build/initial-bundle-budget',
        './testing',
        ...Object.keys(publicEntries),
      ].sort(),
    )
    for (const subpath of Object.keys(publicEntries)) {
      const entry = `${subpath.slice(2).replace('change-log', 'changeLog')}/index`
      expect(manifest.exports[subpath]).toEqual({
        development: `./src/${entry}.ts`,
        types: `./dist/${entry}.d.ts`,
        import: `./dist/${entry}.js`,
        default: `./dist/${entry}.js`,
      })
      expect(
        readFileSync(join(packageRoot, 'src', `${entry}.ts`), 'utf8'),
      ).not.toBe('')
    }
    expect(manifest.exports['./build/initial-bundle-budget']).toEqual({
      types: './bin/initial-bundle-budget.d.mts',
      import: './bin/initial-bundle-budget.mjs',
    })
    // The test-only entry is no runtime entry: a page test imports it, no
    // application graph does.
    expect(manifest.exports['./testing']).toEqual({
      development: './src/testing/index.ts',
      types: './dist/testing/index.d.ts',
      import: './dist/testing/index.js',
      default: './dist/testing/index.js',
    })
  })

  it('exports the overview, Service keys table, and windows only from the lazy Integrations section', () => {
    expect(Object.keys(integrations).sort()).toEqual(
      [
        ...integrationsOverviewValues,
        ...integrationsServiceKeysValues,
        ...integrationsServiceKeyWindowsValues,
      ].sort(),
    )
    for (const [names, owner] of [
      [integrationsOverviewValues, integrationsOverview],
      [integrationsServiceKeysValues, integrationsServiceKeys],
      [integrationsServiceKeyWindowsValues, integrationsServiceKeyWindows],
    ] as const) {
      for (const name of names) {
        expect(base, name).not.toHaveProperty(name)
        expect((integrations as Record<string, unknown>)[name], name).toBe(
          (owner as Record<string, unknown>)[name],
        )
      }
    }
    expectTypeOf<integrations.HilosIntegrationsOverview>().toEqualTypeOf<integrationsOverview.HilosIntegrationsOverview>()
    expectTypeOf<integrations.HilosIntegrationsOverviewContext>().toEqualTypeOf<integrationsOverview.HilosIntegrationsOverviewContext>()
    expectTypeOf<integrations.HilosServiceKeysTile>().toEqualTypeOf<integrationsOverview.HilosServiceKeysTile>()
    expectTypeOf<integrations.HilosIntegrationsServiceKeysContext>().toEqualTypeOf<integrationsServiceKeys.HilosIntegrationsServiceKeysContext>()
    expectTypeOf<integrations.HilosServiceKeyRow>().toEqualTypeOf<integrationsServiceKeys.HilosServiceKeyRow>()
    expectTypeOf<integrations.HilosIntegrationsServiceKeyWindows>().toEqualTypeOf<integrationsServiceKeyWindows.HilosIntegrationsServiceKeyWindows>()
    expect(base.resolveMountedHilosPath).toBe(
      routedPages.resolveMountedHilosPath,
    )
    expect(base.HILOS_INTEGRATIONS_SECRET_POINTER_COPY).toBe(
      routedPages.HILOS_INTEGRATIONS_SECRET_POINTER_COPY,
    )
  })

  it('exports admin Contacts selectors and constants only from the lazy Contacts section', () => {
    expect(Object.keys(contacts).sort()).toEqual(
      [
        ...contactsAdminValues,
        ...contactsAddValues,
        ...contactsEditValues,
        ...contactsBlockAddValues,
        ...contactsBlockDeleteValues,
        ...contactsBlockEditValues,
        ...contactsIntroLineEditValues,
        ...contactsDeleteValues,
        ...contactVisibilityValues,
        ...contactsMoveValues,
      ].sort(),
    )
    for (const [names, owner] of [
      [contactsAdminValues, contactsAdmin],
      [contactsAddValues, contactAdd],
      [contactsEditValues, contactEdit],
      [contactsBlockAddValues, contactsBlockAdd],
      [contactsBlockDeleteValues, contactsBlockDelete],
      [contactsBlockEditValues, contactsBlockEdit],
      [contactsIntroLineEditValues, contactsIntroLineEdit],
      [contactsDeleteValues, contactsDelete],
      [contactVisibilityValues, contactVisibility],
      [contactsMoveValues, contactsMove],
    ] as const) {
      for (const name of names) {
        expect(base, name).not.toHaveProperty(name)
        expect((contacts as Record<string, unknown>)[name], name).toBe(
          (owner as Record<string, unknown>)[name],
        )
      }
    }
    expectTypeOf<contacts.HilosContactsAdminContext>().toEqualTypeOf<contactsAdmin.HilosContactsAdminContext>()
    expectTypeOf<contacts.HilosContactTypeOption>().toEqualTypeOf<contactsAdmin.HilosContactTypeOption>()
    expectTypeOf<contacts.HilosAdminContactItem>().toEqualTypeOf<contactsAdmin.HilosAdminContactItem>()
    expectTypeOf<contacts.HilosAdminContactBlock>().toEqualTypeOf<contactsAdmin.HilosAdminContactBlock>()
    expectTypeOf<contacts.HilosAdminContactsState>().toEqualTypeOf<contactsAdmin.HilosAdminContactsState>()
    expectTypeOf<contacts.HilosContactAddDraft>().toEqualTypeOf<contactAdd.HilosContactAddDraft>()
    expectTypeOf<contacts.HilosContactAdd>().toEqualTypeOf<contactAdd.HilosContactAdd>()
    expectTypeOf<contacts.HilosContactEdit>().toEqualTypeOf<contactEdit.HilosContactEdit>()
    expectTypeOf<contacts.HilosContactsBlockAdd>().toEqualTypeOf<contactsBlockAdd.HilosContactsBlockAdd>()
    expectTypeOf<contacts.HilosContactsBlockDelete>().toEqualTypeOf<contactsBlockDelete.HilosContactsBlockDelete>()
    expectTypeOf<contacts.HilosContactsBlockDeleteTarget>().toEqualTypeOf<contactsBlockDelete.HilosContactsBlockDeleteTarget>()
    expectTypeOf<contacts.HilosContactsBlockEdit>().toEqualTypeOf<contactsBlockEdit.HilosContactsBlockEdit>()
    expectTypeOf<contacts.HilosContactsIntroLineEdit>().toEqualTypeOf<contactsIntroLineEdit.HilosContactsIntroLineEdit>()
    expectTypeOf<contacts.HilosContactDeleteTarget>().toEqualTypeOf<contactsDelete.HilosContactDeleteTarget>()
    expectTypeOf<contacts.HilosContactDelete>().toEqualTypeOf<contactsDelete.HilosContactDelete>()
    expectTypeOf<contacts.HilosContactsMoveDirection>().toEqualTypeOf<contactsMove.HilosContactsMoveDirection>()
  })

  it('removes retired Analytics overview copy from base and section entries', () => {
    for (const name of analyticsOverviewRemovedValues) {
      expect(analytics, name).not.toHaveProperty(name)
    }
  })

  it('preserves independent owners and shared values across base and sections', () => {
    const sharedValues = new Map<string, unknown>()
    for (const [entry, api] of Object.entries(publicEntries)) {
      for (const [name, value] of Object.entries(api)) {
        if (sharedValues.has(name))
          expect(value, `${entry}:${name}`).toBe(sharedValues.get(name))
        else sharedValues.set(name, value)
        if (entry === './base' && calendarValues.includes(name)) {
          const owner: Record<string, unknown> =
            name === 'calendarMonthMatrix' ? calendarMatrix : calendarDates
          expect(value, name).toBe(owner[name])
        } else if (entry === './base' && dateTimeZoneValues.includes(name)) {
          expect(value, name).toBe(
            dateTimeZoneAdapter[name as keyof typeof dateTimeZoneAdapter],
          )
        } else if (entry === './base' && dateTimePickerValues.includes(name)) {
          const owner: Record<string, unknown> =
            name === 'createDateTimePickerController'
              ? dateTimePicker
              : dateTimePickerFactors
          expect(value, name).toBe(owner[name])
        } else if (
          entry === './base' &&
          notificationChannelValues.includes(name)
        ) {
          expect(value, name).toBe(
            notificationPreferences[
              name as keyof typeof notificationPreferences
            ],
          )
        } else if (entry === './base' && popupEffectsValues.includes(name)) {
          expect(value, name).toBe(
            popupEffects[name as keyof typeof popupEffects],
          )
        } else if (entry === './base' && narrowScreenValues.includes(name)) {
          expect(value, name).toBe(
            narrowScreen[name as keyof typeof narrowScreen],
          )
        } else if (
          entry === './status' &&
          publicStatusDerivedValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(value, name).toBe(
            publicStatusDerived[name as keyof typeof publicStatusDerived],
          )
        } else if (
          entry === './admin/status' &&
          [
            ...statusWorksValues,
            ...statusWorkActionValues,
            ...statusHistoryValues,
          ].includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          const owner: Record<string, unknown> = statusWorksValues.includes(
            name,
          )
            ? statusWorks
            : statusWorkActionValues.includes(name)
              ? statusWorkActions
              : statusHistory
          expect(value, name).toBe(owner[name])
        } else if (
          entry === './admin/analytics' &&
          analyticsOverviewValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              analyticsOverview[name as keyof typeof analyticsOverview],
            ),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/analytics' &&
          analyticsPeriodValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              analyticsPeriod[name as keyof typeof analyticsPeriod],
            ),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/analytics' &&
          analyticsPeopleValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              analyticsPeople[name as keyof typeof analyticsPeople],
            ),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/analytics' &&
          analyticsSessionListValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              analyticsSessionList[name as keyof typeof analyticsSessionList],
            ),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/legal' &&
          legalOverviewValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(value, name).toBe(
            legalOverview[name as keyof typeof legalOverview],
          )
        } else if (
          entry === './admin/legal' &&
          legalRevisionValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(value, name).toBe(legalModel[name as keyof typeof legalModel])
        } else if (entry === './admin/users' && userRowValues.includes(name)) {
          expect(base, name).not.toHaveProperty(name)
          expect(value, name).toBe(userRows[name as keyof typeof userRows])
        } else if (
          entry === './admin/communications' &&
          channelSummaryValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              channelSummary[name as keyof typeof channelSummary],
            ),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/communications' &&
          letterFrameValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(value, letterFrame[name as keyof typeof letterFrame]),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/communications' &&
          letterFrameEditValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              letterFrameEdit[name as keyof typeof letterFrameEdit],
            ),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/moderation' &&
          adminModerationRulesValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              moderationRules[name as keyof typeof moderationRules],
            ),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/moderation' &&
          adminModerationRuleAddValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              moderationRuleAdd[name as keyof typeof moderationRuleAdd],
            ),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/moderation' &&
          adminModerationRuleDeleteValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              moderationRuleDelete[name as keyof typeof moderationRuleDelete],
            ),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/moderation' &&
          adminModerationRuleEditValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              moderationRuleEdit[name as keyof typeof moderationRuleEdit],
            ),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/moderation' &&
          adminModerationKindValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              moderationKind[name as keyof typeof moderationKind],
            ),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/maintenance' &&
          maintenanceCircleRemoveValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(value, name).toBe(
            maintenanceCircleRemove[
              name as keyof typeof maintenanceCircleRemove
            ],
          )
        } else if (
          entry === './admin/maintenance' &&
          maintenanceWordsValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              maintenanceWords[name as keyof typeof maintenanceWords],
            ),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/maintenance' &&
          maintenanceNodesValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              maintenanceNodes[name as keyof typeof maintenanceNodes],
            ),
            name,
          ).toBe(true)
        } else if (entry === './admin/logs' && logNodesValues.includes(name)) {
          expect(base, name).not.toHaveProperty(name)
          expect(value, name).toBe(
            name === 'logsOverviewThresholdPassed'
              ? logsOverviewThresholdPassed
              : logNodes[name as keyof typeof logNodes],
          )
        } else if (
          entry === './admin/maintenance' &&
          maintenanceWatchdogValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(value, name).toBe(
            maintenanceModel[name as keyof typeof maintenanceModel],
          )
        } else if (
          entry === './admin/security' &&
          securityOverviewValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              securityOverview[name as keyof typeof securityOverview],
            ),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/security' &&
          oauthProviderHeadValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              oauthProviderHead[name as keyof typeof oauthProviderHead],
            ),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/security' &&
          oauthProviderValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(value, oauthProvider[name as keyof typeof oauthProvider]),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/security' &&
          oauthFieldDisplayValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(
            Object.is(
              value,
              oauthFieldDisplay[name as keyof typeof oauthFieldDisplay],
            ),
            name,
          ).toBe(true)
        } else if (
          entry === './admin/change-log' &&
          changeLogPresentationValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(value, name).toBe(
            changeLogPresentation[name as keyof typeof changeLogPresentation],
          )
        } else if (
          entry === './admin/daemon' &&
          daemonClockValues.includes(name)
        ) {
          expect(base, name).not.toHaveProperty(name)
          expect(value, name).toBe(daemonNode[name as keyof typeof daemonNode])
        }
      }
    }

    expect(base.hilosLegalDocumentLabel('terms')).toBe('Terms of use')
    expect(base.hilosLegalDocumentLabel('privacy')).toBe('Privacy policy')
    expect(base.hilosLegalDocumentLabel('project-key')).toBe('project-key')
    expect(legalAgreements.hilosLegalDocumentLabel).toBe(
      legalDocumentLabel.hilosLegalDocumentLabel,
    )
    expect(base.formatHilosLegalClause).toBe(
      legalAgreements.formatHilosLegalClause,
    )
    expect(base.hilosLegalDocumentLabel).toBe(
      legalDocumentLabel.hilosLegalDocumentLabel,
    )
    expect(legal.hilosLegalDocumentLabel).toBe(
      legalDocumentLabel.hilosLegalDocumentLabel,
    )
    expect(legalModel.hilosLegalDocumentLabel).toBe(
      legalDocumentLabel.hilosLegalDocumentLabel,
    )
    for (const name of timeZoneValues) {
      expect(base, name).toHaveProperty(name)
    }
    for (const name of tabLanguageValues) {
      expect(base, name).toHaveProperty(name)
    }
    for (const name of languageChoiceValues) {
      expect(base, name).toHaveProperty(name)
    }
    for (const name of languageMenuValues) {
      expect(base, name).toHaveProperty(name)
    }
    for (const name of integerFormValues) {
      expect(base[name], name).toBeTypeOf('function')
    }
    for (const name of translatedTextValues) {
      expect(base, name).toHaveProperty(name)
    }
    for (const name of pageTranslationsValues) {
      expect(base[name], name).toBeTypeOf('function')
    }
    for (const name of groupTranslationsValues) {
      expect(base[name], name).toBeTypeOf('function')
    }
    for (const name of languageWindowValues) {
      expect(base, name).toHaveProperty(name)
    }
    for (const name of [
      ...pageHeadValues,
      ...licenseDependenciesValues,
      ...publicLegalValues,
      ...legalHistoryValues,
      ...momentValues,
      ...accessLossValues,
      ...timeZonePickerValues,
      ...profileHeadValues,
      ...profileSessionEndValues,
      ...profileNameStateValues,
      ...profileRenameMemoryValues,
      ...tableTextValues,
      ...tableViewValues,
      ...tableViewPreferenceValues,
      ...tableRowMessageValues,
      ...tableSelectionConfirmValues,
      ...tableFocusReturnValues,
      ...moderationValues,
      ...connectionInteractionValues,
      ...profileRenameValues,
      ...accountDeletionValues,
    ]) {
      expect(base, name).toHaveProperty(name)
    }
    expect(base.createHilosTimeZonePicker).toBe(
      timeZonePicker.createHilosTimeZonePicker,
    )
    expect(base.createHilosProfileHeadStore).toBe(
      profileHead.createHilosProfileHeadStore,
    )
    expectTypeOf<base.HilosProfileHeadStore>().toEqualTypeOf<profileHead.HilosProfileHeadStore>()
    expect(base.createHilosProfileSessionEndWindows).toBe(
      profileSessions.createHilosProfileSessionEndWindows,
    )
    for (const name of profileNameStateValues) {
      const owner: Record<string, unknown> = profileNameState
      expect((base as Record<string, unknown>)[name], name).toBe(owner[name])
    }
    for (const name of profileRenameMemoryValues) {
      const owner: Record<string, unknown> = profileRenameMemory
      expect((base as Record<string, unknown>)[name], name).toBe(owner[name])
    }
    for (const api of [base]) {
      expect(api.mergeTextLines).toBe(textLineMerge.mergeTextLines)
      expect(api).not.toHaveProperty('mergeRowEdit')
      expect(api.accountDeletionGraceDays).toBe(
        accountDeletion.accountDeletionGraceDays,
      )
      expect(api).not.toHaveProperty('formatTimeZoneChoiceMoment')
      expect(api).not.toHaveProperty('formatSnapshotMoment')
    }
    expect(base.captureTableFocusReturnTarget).toBe(
      tableFocusReturn.captureTableFocusReturnTarget,
    )
    expect(base.createHilosConnection().connection).toBeInstanceOf(
      HilosConnection,
    )
    expect(backup.BACKUP_SIGNAL_SCHEMAS).toBe(base.BACKUP_SIGNAL_SCHEMAS)
    expect(logs.LOGS_SETTINGS_SIGNAL_SCHEMAS).toBe(
      base.LOGS_SETTINGS_SIGNAL_SCHEMAS,
    )
  })

  it('exports the complete Works and History APIs only from the lazy Status section', () => {
    expect(Object.keys(status).sort()).toEqual(
      [
        ...statusValues,
        ...statusWorksValues,
        ...statusWorkActionValues,
        ...statusHistoryValues,
      ].sort(),
    )
    for (const [names, owner] of [
      [statusWorksValues, statusWorks],
      [statusWorkActionValues, statusWorkActions],
      [statusHistoryValues, statusHistory],
    ] as const)
      for (const name of names) {
        expect((status as Record<string, unknown>)[name], name).toBe(
          (owner as Record<string, unknown>)[name],
        )
        expect(base, name).not.toHaveProperty(name)
      }
    expectTypeOf<status.HilosStatusWorkEdit>().toEqualTypeOf<statusWorkActions.HilosStatusWorkEdit>()
    expectTypeOf<status.HilosStatusWorksData>().toEqualTypeOf<statusWorks.HilosStatusWorksData>()
    expectTypeOf<status.HilosStatusHistoryData>().toEqualTypeOf<statusHistory.HilosStatusHistoryData>()
    expectTypeOf<status.HilosStatusHistoryRow>().toEqualTypeOf<statusHistory.HilosStatusHistoryRow>()
  })

  it('shares all three geometry projections with logical focus return through base', () => {
    expectTypeOf<base.TableProjection>().toEqualTypeOf<
      'wide' | 'card' | 'tiles'
    >()
    expectTypeOf<
      base.TableFocusReturnRow['projection']
    >().toEqualTypeOf<base.TableProjection>()
  })

  it('shares the restore shell implementation with every compatibility path', async () => {
    const former = await import('../../src/admin/backup/hilosBackups.js')
    for (const name of [
      'backupProgressPercent',
      'createBackupProgressClock',
      'createHilosRestoreProgress',
      'elapsedSecondsSince',
      'formatBackupEta',
      'formatBackupProgressLabel',
      'formatRestoreOutcomeLine',
      'formatRestorePhaseLine',
    ] as const) {
      for (const api of [base, backup, former]) {
        expect(api[name], name).toBe(restoreProgress[name])
      }
    }
    for (const api of [base, backup, former]) {
      expect(Object.keys(api)).not.toContain('PERCENT_SCALE')
    }
    expect(runtimeClosure('connection/restoreProgress.ts')).toEqual([
      'connection/restoreProgress.ts',
      'protocol/backupSignals.ts',
      'state/signal.ts',
    ])
  })

  it('keeps relocated schemas identical through their former direct modules', async () => {
    const formerModules = await Promise.all([
      import('../../src/admin/backup/hilosBackups.js'),
      import('../../src/admin/legal/hilosLegal.js'),
      import('../../src/admin/legal/hilosLegalAcceptancesExport.js'),
      import('../../src/admin/logs/hilosLogRotations.js'),
      import('../../src/admin/logs/hilosLogKeys.js'),
      import('../../src/admin/logs/hilosLogsOverview.js'),
      import('../../src/admin/logs/hilosLogSettings.js'),
      import('../../src/admin/logs/hilosLogViewer.js'),
      import('../../src/admin/logs/hilosLogWorkers.js'),
      import('../../src/admin/maintenance/hilosMaintenance.js'),
      import('../../src/admin/settings/hilosSettingPresets.js'),
      import('../../src/admin/users/hilosUsers.js'),
    ])
    for (const api of formerModules) {
      for (const [name, value] of Object.entries(api)) {
        if (name in base) {
          expect(Object.is(value, base[name as keyof typeof base]), name).toBe(
            true,
          )
        }
      }
    }
    const presets = settings.settingPresetsSignalSchemas('test_presets')
    expect(presets.test_presets).toBe(
      logs.LOGS_SETTINGS_SIGNAL_SCHEMAS[logs.LOG_SETTINGS_SIGNAL],
    )
    for (const api of [base, maintenance, maintenanceModel]) {
      expect(api.maintenanceStateSchema).toBe(
        maintenance.maintenanceStateSchema,
      )
      expect(
        api.MAINTENANCE_STATE_SIGNAL_SCHEMAS[api.MAINTENANCE_STATE_SIGNAL],
      ).toBe(maintenance.maintenanceStateSchema)
      expect(
        api.maintenanceStateSchema.parse({
          phase: 'inactive',
          operation: null,
          manual: false,
          startedAt: null,
          enteredFromBrowser: false,
          passCount: 0,
          circleNamed: 0,
          circleAdmitted: 0,
          initiatorNodeName: null,
          diagnosticsNodeName: null,
          watchdogPendingNodes: [],
        }).watchdogVerdict,
      ).toBeNull()
    }
  })

  it('exports the public reader once, outside base and admin Status', () => {
    expect(Object.keys(publicStatus).sort()).toEqual(
      [...publicStatusValues, ...publicStatusDerivedValues].sort(),
    )
    expectTypeOf<publicStatus.PublicStatusWorkView>().toEqualTypeOf<publicStatusDerived.PublicStatusWorkView>()
    expectTypeOf<publicStatus.PublicStatusCurrentMaintenanceView>().toEqualTypeOf<publicStatusDerived.PublicStatusCurrentMaintenanceView>()
    for (const name of publicStatusDerivedValues) {
      expect(base, name).not.toHaveProperty(name)
      expect(status, name).not.toHaveProperty(name)
      expect(publicStatus[name as keyof typeof publicStatus]).toBe(
        publicStatusDerived[name as keyof typeof publicStatusDerived],
      )
    }
    for (const name of publicStatusValues) {
      expect(base, name).not.toHaveProperty(name)
      expect(status, name).not.toHaveProperty(name)
    }
    const closure = runtimeClosure('status/index.ts')
    expect(closure).not.toContain('index.ts')
    expect(closure.filter((file) => file.startsWith('admin/'))).toEqual([])
  })

  it('resolves every public entry to its independent declaration owners', () => {
    const entries = ['base/index.ts', 'status/index.ts'].concat(
      Object.keys(sections).map(
        (section) =>
          `admin/${section.replace('change-log', 'changeLog')}/index.ts`,
      ),
    )
    const nonRuntimeEntries = [
      '../bin/initial-bundle-budget.d.mts',
      'testing/index.ts',
    ]
    const program = ts.createProgram(
      [...entries, ...nonRuntimeEntries].map((entry) =>
        join(sourceRoot, entry),
      ),
      {
        module: ts.ModuleKind.ESNext,
        moduleResolution: ts.ModuleResolutionKind.Bundler,
        target: ts.ScriptTarget.ES2022,
        skipLibCheck: true,
        noEmit: true,
      },
    )
    const checker = program.getTypeChecker()
    function exportsOf(entry: string): Map<string, ts.Symbol> {
      const source = program.getSourceFile(join(sourceRoot, entry))!
      const symbol = checker.getSymbolAtLocation(source)!

      return new Map(
        checker
          .getExportsOfModule(symbol)
          .map((exported) => [
            exported.name,
            exported.flags & ts.SymbolFlags.Alias
              ? checker.getAliasedSymbol(exported)
              : exported,
          ]),
      )
    }
    const baseExports = exportsOf('base/index.ts')
    const shared = exportsOf('connection/restoreProgress.ts')
    const former = exportsOf('admin/backup/hilosBackups.ts')
    const backupExports = exportsOf('admin/backup/index.ts')
    for (const name of [
      'HilosProgressAnchors',
      'HilosRestoreProgress',
      'HilosBackupProgressClock',
    ]) {
      expect(baseExports.get(name), name).toBe(shared.get(name))
      expect(backupExports.get(name), name).toBe(shared.get(name))
      expect(former.get(name), name).toBe(shared.get(name))
    }
    for (const name of [
      ...pageHeadTypes,
      ...licenseDependenciesTypes,
      ...licenseDependenciesValues,
      ...publicLegalTypes,
      ...legalHistoryTypes,
      ...momentTypes,
      ...accessLossTypes,
      ...momentValues,
      ...accessLossValues,
      ...timeZonePickerTypes,
      ...timeZonePickerValues,
      ...profileHeadTypes,
      ...profileHeadValues,
      ...profileSessionEndTypes,
      ...profileSessionEndValues,
      ...profileNameStateTypes,
      ...profileNameStateValues,
      ...profileRenameMemoryTypes,
      ...profileRenameMemoryValues,
      'HilosProfileRenameState',
      'HilosProfileRenameFlowOptions',
      ...rowEditTypes,
      ...textLineMergeValues,
      ...textLineMergeTypes,
      ...rowEditMergeTypes,
      ...tableTextTypes,
      ...tableTextValues,
      ...tableViewTypes,
      ...tableViewValues,
      ...tableViewPreferenceValues,
      ...tableRowMessageTypes,
      ...tableRowMessageValues,
      ...tableFocusReturnTypes,
      ...tableFocusReturnValues,
      ...connectionInteractionTypes,
      ...connectionInteractionValues,
      'HilosProfileDeviceKind',
      'hilosProfileDeviceKind',
    ]) {
      expect(baseExports.get(name), name).toBeDefined()
    }
    const momentExports = new Map([
      ...exportsOf('format/moment.ts'),
      ...exportsOf('format/number.ts'),
      ...exportsOf('format/readerDisplay.ts'),
      ...exportsOf('primitives/dateTimePickerTabFactors.ts'),
    ])
    for (const name of [...momentValues, ...momentTypes]) {
      expect(baseExports.get(name), name).toBe(momentExports.get(name))
    }
    const pickerExports = exportsOf('timeZone/timeZonePicker.ts')
    for (const name of [...timeZonePickerValues, ...timeZonePickerTypes]) {
      expect(baseExports.get(name), name).toBe(pickerExports.get(name))
    }
    const tabLanguageExports = exportsOf('language/tabLanguageState.ts')
    for (const name of [...tabLanguageValues, ...tabLanguageTypes]) {
      expect(baseExports.get(name), name).toBeDefined()
      expect(baseExports.get(name), name).toBe(tabLanguageExports.get(name))
    }
    const localeFormatsExports = exportsOf('language/localeFormats.ts')
    expect(baseExports.get('HilosLocaleFormats')).toBeDefined()
    expect(baseExports.get('HilosLocaleFormats')).toBe(
      localeFormatsExports.get('HilosLocaleFormats'),
    )
    expect(baseExports.has('languageChoiceInForce')).toBe(false)
    const languageChoiceExports = exportsOf('language/languageChoiceState.ts')
    for (const name of [...languageChoiceValues, ...languageChoiceTypes]) {
      expect(baseExports.get(name), name).toBeDefined()
      expect(baseExports.get(name), name).toBe(languageChoiceExports.get(name))
    }
    type PublicBase = typeof import('@hilos/core/base')
    expectTypeOf<
      Parameters<PublicBase['sendHilosLanguageChoice']>
    >().toEqualTypeOf<[choice: base.HilosLanguageChoice]>()
    const browserLanguagesExports = exportsOf('language/browserLanguages.ts')
    for (const name of [
      'bindBrowserLanguages',
      'hilosBrowserLanguages',
      'readBrowserLanguages',
    ]) {
      expect(baseExports.get(name), name).toBeDefined()
      expect(baseExports.get(name), name).toBe(
        browserLanguagesExports.get(name),
      )
    }
    const countryFlagExports = exportsOf('language/countryFlag.ts')
    expect(baseExports.get('countryFlag'), 'countryFlag').toBeDefined()
    expect(baseExports.get('countryFlag'), 'countryFlag').toBe(
      countryFlagExports.get('countryFlag'),
    )
    const integerFormExports = exportsOf('language/integerForms.ts')
    for (const name of [...integerFormValues, 'IntegerForm']) {
      expect(baseExports.get(name), name).toBeDefined()
      expect(baseExports.get(name), name).toBe(integerFormExports.get(name))
    }
    const translatedTextExports = exportsOf('language/translatedText.ts')
    for (const name of [...translatedTextValues, ...translatedTextTypes]) {
      expect(baseExports.get(name), name).toBeDefined()
      expect(baseExports.get(name), name).toBe(translatedTextExports.get(name))
    }
    const pageTranslationsExports = exportsOf('language/pageTranslations.ts')
    for (const name of [...pageTranslationsValues, ...pageTranslationsTypes]) {
      expect(baseExports.get(name), name).toBeDefined()
      expect(baseExports.get(name), name).toBe(
        pageTranslationsExports.get(name),
      )
    }
    const groupTranslationsExports = exportsOf('language/groupTranslations.ts')
    for (const name of [
      ...groupTranslationsValues,
      ...groupTranslationsTypes,
    ]) {
      expect(baseExports.get(name), name).toBeDefined()
      expect(baseExports.get(name), name).toBe(
        groupTranslationsExports.get(name),
      )
    }
    const languageMenuExports = exportsOf('language/languageMenu.ts')
    for (const name of [
      'formatHilosLanguageLabel',
      'hilosLanguageMenu',
      'LANGUAGE_MENU_COPY',
      'resolveLanguageMenu',
      'suggestBrowserLanguages',
      ...languageMenuTypes,
    ]) {
      expect(baseExports.get(name), name).toBeDefined()
      expect(baseExports.get(name), name).toBe(languageMenuExports.get(name))
    }
    const languageWindowExports = exportsOf('language/languageWindow.ts')
    for (const name of [...languageWindowValues, ...languageWindowTypes]) {
      expect(baseExports.get(name), name).toBeDefined()
      expect(baseExports.get(name), name).toBe(languageWindowExports.get(name))
    }
    const i18nExports = exportsOf('admin/i18n/index.ts')
    const localeWindowExports = exportsOf('admin/i18n/hilosI18nLocaleWindow.ts')
    for (const name of [
      'HILOS_I18N_LOCALE_FIELDS',
      'hilosI18nLocaleChoiceLabel',
    ]) {
      expect(i18nExports.get(name), name).toBeDefined()
      expect(i18nExports.get(name), name).toBe(localeWindowExports.get(name))
    }
    expect(i18nExports.get('HILOS_I18N_LANGUAGE_CARD_COPY')).toBeDefined()
    expect(i18nExports.get('HILOS_I18N_LANGUAGE_CARD_COPY')).toBe(
      exportsOf('admin/i18n/hilosI18nLanguage.ts').get(
        'HILOS_I18N_LANGUAGE_CARD_COPY',
      ),
    )
    const profileHeadExports = exportsOf('profile/profileHead.ts')
    for (const name of [...profileHeadValues, ...profileHeadTypes]) {
      expect(baseExports.get(name), name).toBe(profileHeadExports.get(name))
    }
    const profileSessionExports = exportsOf('profile/profileSessions.ts')
    for (const name of [
      ...profileSessionEndValues,
      ...profileSessionEndTypes,
    ]) {
      expect(baseExports.get(name), name).toBe(profileSessionExports.get(name))
    }
    const nameStateExports = exportsOf('profile/profileNameState.ts')
    for (const name of [...profileNameStateValues, ...profileNameStateTypes]) {
      expect(baseExports.get(name), name).toBe(nameStateExports.get(name))
    }
    const rowEditExports = exportsOf('conflict/rowEditSession.ts')
    for (const name of rowEditTypes) {
      expect(baseExports.get(name), name).toBe(rowEditExports.get(name))
    }
    for (const [entry, names] of [
      [
        'conflict/textLineMerge.ts',
        [...textLineMergeValues, ...textLineMergeTypes],
      ],
      ['conflict/rowEdit.ts', rowEditMergeTypes],
    ] as const) {
      const owner = exportsOf(entry)
      for (const name of names) {
        expect(baseExports.get(name), name).toBe(owner.get(name))
      }
    }
    expectTypeOf<base.TextLineMergeResult>().toEqualTypeOf<
      base.RowEditMergeResult<string>
    >()
    expectTypeOf<
      base.RowEditMergers<{ text: string; count: number }>
    >().toEqualTypeOf<{
      readonly text?: (
        baseline: string,
        draft: string,
        incoming: string,
      ) => base.RowEditMergeResult<string>
      readonly count?: (
        baseline: number,
        draft: number,
        incoming: number,
      ) => base.RowEditMergeResult<number>
    }>()
    for (const name of ['formatTimeZoneChoiceMoment', 'formatSnapshotMoment']) {
      expect(momentExports.has(name), name).toBe(true)
      expect(baseExports.has(name), name).toBe(false)
    }
    const focusReturnExports = exportsOf('dom/tableFocusReturn.ts')
    for (const name of [...tableFocusReturnValues, ...tableFocusReturnTypes]) {
      expect(baseExports.get(name), name).toBe(focusReturnExports.get(name))
    }
    const viewExports = exportsOf('table/tableView.ts')
    for (const name of [...tableViewValues, ...tableViewTypes]) {
      expect(baseExports.get(name), name).toBe(viewExports.get(name))
    }
    const preferenceExports = exportsOf('table/tableViewPreference.ts')
    for (const name of tableViewPreferenceValues) {
      expect(baseExports.get(name), name).toBe(preferenceExports.get(name))
    }
    const selectionConfirmExports = exportsOf('table/tableSelectionConfirm.ts')
    for (const name of [
      ...tableSelectionConfirmValues,
      ...tableSelectionConfirmTypes,
    ]) {
      expect(baseExports.get(name), name).toBeDefined()
      expect(baseExports.get(name), name).toBe(
        selectionConfirmExports.get(name),
      )
    }
    const overviewExports = exportsOf(
      'admin/analytics/hilosAnalyticsOverview.ts',
    )
    const overviewNames = [
      ...analyticsOverviewValues,
      ...analyticsOverviewTypes,
    ]
    const periodExports = exportsOf('admin/analytics/hilosAnalyticsPeriod.ts')
    const periodNames = [...analyticsPeriodValues, ...analyticsPeriodTypes]
    const peopleExports = exportsOf('admin/analytics/hilosAnalyticsPeople.ts')
    const peopleNames = [...analyticsPeopleValues, ...analyticsPeopleTypes]
    const sessionListExports = exportsOf(
      'admin/analytics/hilosAnalyticsBrowserSessionList.ts',
    )
    const sessionListNames = [
      ...analyticsSessionListValues,
      ...analyticsSessionListTypes,
    ]
    const legalOverviewExports = exportsOf('admin/legal/hilosLegalOverview.ts')
    const legalOverviewNames = [...legalOverviewValues, ...legalOverviewTypes]
    const legalRevisionExports = exportsOf('admin/legal/hilosLegal.ts')
    const usersEntry = 'admin/users/index.ts'
    const usersExports = exportsOf(usersEntry)
    const userSessionsExports = exportsOf('admin/users/hilosUserSessions.ts')
    const userSessionsNames = [...userSessionsValues, ...userSessionsTypes]
    for (const name of userSessionsNames) {
      expect(usersExports.has(name), name).toBe(true)
      expect(usersExports.get(name), name).toBe(userSessionsExports.get(name))
    }
    for (const entry of [...entries, ...nonRuntimeEntries]) {
      if (entry === usersEntry) continue
      const exported = exportsOf(entry)
      for (const name of userSessionsNames) {
        expect(exported.has(name), `${entry}:${name}`).toBe(false)
      }
    }
    const userRowExports = exportsOf('admin/users/hilosUsers.ts')
    const daemonClockExports = exportsOf('admin/daemon/hilosDaemonNode.ts')
    const daemonClockNames = [...daemonClockValues, ...daemonClockTypes]
    const summaryExports = exportsOf(
      'admin/communications/hilosCommunicationsChannel.ts',
    )
    const sectionOnly = [...channelSummaryValues, ...channelSummaryTypes]
    const frameExports = exportsOf(
      'admin/communications/hilosCommunicationsChannelFrame.ts',
    )
    const frameNames = [...letterFrameValues, ...letterFrameTypes]
    const frameEditExports = exportsOf(
      'admin/communications/hilosCommunicationsChannelFrameEdit.ts',
    )
    const frameEditNames = [...letterFrameEditValues, ...letterFrameEditTypes]
    const rulesExports = exportsOf('admin/moderation/hilosModerationRules.ts')
    const rulesNames = [
      ...adminModerationRulesValues,
      ...adminModerationRulesTypes,
    ]
    const ruleAddExports = exportsOf(
      'admin/moderation/hilosModerationRuleAdd.ts',
    )
    const ruleAddNames = [
      ...adminModerationRuleAddValues,
      ...adminModerationRuleAddTypes,
    ]
    const ruleDeleteExports = exportsOf(
      'admin/moderation/hilosModerationRuleDelete.ts',
    )
    const ruleDeleteNames = [
      ...adminModerationRuleDeleteValues,
      ...adminModerationRuleDeleteTypes,
    ]
    const contactsDeleteExports = exportsOf(
      'admin/contacts/hilosContactDelete.ts',
    )
    const contactsDeleteNames = [
      ...contactsDeleteValues,
      ...contactsDeleteTypes,
    ]
    const contactsMoveExports = exportsOf('admin/contacts/hilosContactsMove.ts')
    const contactsMoveNames = [...contactsMoveValues, ...contactsMoveTypes]
    const ruleEditExports = exportsOf(
      'admin/moderation/hilosModerationRuleEdit.ts',
    )
    const ruleEditNames = [
      ...adminModerationRuleEditValues,
      ...adminModerationRuleEditTypes,
    ]
    const kindExports = exportsOf('admin/moderation/hilosModerationKind.ts')
    const kindNames = [
      ...adminModerationKindValues,
      ...adminModerationKindTypes,
    ]
    const circleRemoveExports = exportsOf(
      'admin/maintenance/hilosMaintenanceCircleRemove.ts',
    )
    const circleRemoveNames = [
      ...maintenanceCircleRemoveValues,
      ...maintenanceCircleRemoveTypes,
    ]
    const wordsExports = exportsOf('admin/maintenance/hilosMaintenanceWords.ts')
    const wordsNames = [...maintenanceWordsValues, ...maintenanceWordsTypes]
    const nodesExports = exportsOf('admin/maintenance/hilosMaintenanceNodes.ts')
    const nodesNames = [...maintenanceNodesValues, ...maintenanceNodesTypes]
    const watchdogExports = exportsOf('admin/maintenance/hilosMaintenance.ts')
    const watchdogNames = [
      ...maintenanceWatchdogValues,
      ...maintenanceWatchdogTypes,
    ]
    const logNodesExports = new Map([
      ...exportsOf('admin/logs/hilosLogNodes.ts'),
      ...exportsOf('admin/logs/hilosLogsOverview.ts'),
    ])
    const logNodesNames = [...logNodesValues, ...logNodesTypes]
    const securityOverviewExports = exportsOf(
      'admin/security/hilosSecurityOverview.ts',
    )
    const securityOverviewNames = [
      ...securityOverviewValues,
      ...securityOverviewTypes,
    ]
    const oauthProviderHeadExports = exportsOf(
      'admin/security/hilosSecurityOauthHead.ts',
    )
    const oauthProviderHeadNames = [
      ...oauthProviderHeadValues,
      ...oauthProviderHeadTypes,
    ]
    const oauthProviderExports = exportsOf(
      'admin/security/hilosSecurityOauth.ts',
    )
    const oauthProviderNames = [...oauthProviderValues]
    const oauthFieldDisplayExports = exportsOf(
      'admin/security/hilosSecurityOauthEdit.ts',
    )
    const oauthFieldDisplayNames = [...oauthFieldDisplayValues]
    const worksExports = exportsOf('admin/status/hilosStatusWorks.ts')
    const historyExports = exportsOf('admin/status/hilosStatusHistory.ts')
    const workActionExports = exportsOf(
      'admin/status/hilosStatusWorkActions.ts',
    )
    const publicDerivedExports = exportsOf('status/derivedStatus.ts')
    const publicDerivedNames = [
      ...publicStatusDerivedValues,
      ...publicStatusDerivedTypes,
    ]
    const workNames = [...statusWorksValues, ...statusWorksTypes]
    const historyNames = [...statusHistoryValues, ...statusHistoryTypes]
    const workActionNames = [
      ...statusWorkActionValues,
      ...statusWorkActionTypes,
    ]
    const changeLogPresentationExports = new Map([
      ...exportsOf('admin/changeLog/hilosChangeLog.ts'),
      ...exportsOf('admin/changeLog/hilosChangeLogTable.ts'),
      ...exportsOf('admin/changeLog/hilosChangeLogBatches.ts'),
      ...exportsOf('admin/changeLog/hilosChangeLogBatchReturn.ts'),
      ...exportsOf('admin/changeLog/hilosChangeLogBatchSendBack.ts'),
      ...exportsOf('admin/changeLog/hilosChangeLogTables.ts'),
      ...exportsOf('admin/changeLog/hilosChangeLogTablePolicies.ts'),
    ])
    const changeLogPresentationNames = [
      ...changeLogPresentationValues,
      ...changeLogPresentationTypes,
    ]
    const notificationChannelExports = exportsOf(
      'notifications/notificationPreferences.ts',
    )
    const popupEffectsExports = exportsOf('dom/popupEffects.ts')
    const narrowScreenExports = exportsOf('dom/narrowScreen.ts')
    const calendarExports = new Map([
      ...exportsOf('calendar/calendarDate.ts'),
      ...exportsOf('calendar/monthMatrix.ts'),
    ])
    const calendarNames = [...calendarValues, ...calendarTypes]
    const dateTimeZoneExports = exportsOf('timeZone/dateTimeZoneAdapter.ts')
    const dateTimeZoneNames = [...dateTimeZoneValues, ...dateTimeZoneTypes]
    const dateTimePickerExports = new Map([
      ...exportsOf('primitives/dateTimePickerValue.ts'),
      ...exportsOf('primitives/dateTimePickerFactors.ts'),
      ...exportsOf('primitives/dateTimePicker.ts'),
      ...exportsOf('primitives/dateTimePickerCalendar.ts'),
    ])
    const dateTimePickerNames = [
      ...dateTimePickerValues,
      ...dateTimePickerTypes,
    ]
    const sharedDeclarations = new Map<string, ts.Symbol>()
    for (const entry of entries) {
      for (const [name, symbol] of exportsOf(entry)) {
        if (sharedDeclarations.has(name))
          expect(symbol, `${entry}:${name}`).toBe(sharedDeclarations.get(name))
        else sharedDeclarations.set(name, symbol)
        if (entry === 'base/index.ts' && calendarNames.includes(name)) {
          expect(symbol, `${entry}:${name}`).toBe(calendarExports.get(name))
        } else if (
          entry === 'base/index.ts' &&
          dateTimeZoneNames.includes(name)
        ) {
          expect(symbol, `${entry}:${name}`).toBe(dateTimeZoneExports.get(name))
        } else if (
          entry === 'base/index.ts' &&
          dateTimePickerNames.includes(name)
        ) {
          expect(symbol, `${entry}:${name}`).toBe(
            dateTimePickerExports.get(name),
          )
        } else if (
          entry === 'base/index.ts' &&
          notificationChannelValues.includes(name)
        ) {
          expect(symbol, `${entry}:${name}`).toBe(
            notificationChannelExports.get(name),
          )
        } else if (
          entry === 'base/index.ts' &&
          popupEffectsValues.includes(name)
        ) {
          expect(symbol, `${entry}:${name}`).toBe(popupEffectsExports.get(name))
        } else if (
          entry === 'base/index.ts' &&
          narrowScreenValues.includes(name)
        ) {
          expect(symbol, `${entry}:${name}`).toBe(narrowScreenExports.get(name))
        } else if (
          entry === 'status/index.ts' &&
          publicDerivedNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(
            publicDerivedExports.get(name),
          )
        } else if (
          entry === 'admin/status/index.ts' &&
          [...workNames, ...workActionNames, ...historyNames].includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          const owner = workNames.includes(name)
            ? worksExports
            : workActionNames.includes(name)
              ? workActionExports
              : historyExports
          expect(symbol, `${entry}:${name}`).toBe(owner.get(name))
        } else if (
          entry === 'admin/analytics/index.ts' &&
          overviewNames.includes(name)
        ) {
          expect(baseExports.get(name), name).toBeUndefined()
          expect(Object.is(symbol, overviewExports.get(name)), name).toBe(true)
        } else if (
          entry === 'admin/analytics/index.ts' &&
          periodNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(periodExports.get(name))
        } else if (
          entry === 'admin/analytics/index.ts' &&
          peopleNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(peopleExports.get(name))
        } else if (
          entry === 'admin/analytics/index.ts' &&
          sessionListNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(sessionListExports.get(name))
        } else if (
          entry === 'admin/legal/index.ts' &&
          legalOverviewNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(
            legalOverviewExports.get(name),
          )
        } else if (
          entry === 'admin/legal/index.ts' &&
          legalRevisionValues.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(
            legalRevisionExports.get(name),
          )
        } else if (
          entry === 'admin/users/index.ts' &&
          userRowValues.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(userRowExports.get(name))
        } else if (
          entry === 'admin/communications/index.ts' &&
          sectionOnly.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(summaryExports.get(name))
        } else if (
          entry === 'admin/communications/index.ts' &&
          frameNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(frameExports.get(name))
        } else if (
          entry === 'admin/communications/index.ts' &&
          frameEditNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(frameEditExports.get(name))
        } else if (
          entry === 'admin/moderation/index.ts' &&
          rulesNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(rulesExports.get(name))
        } else if (
          entry === 'admin/moderation/index.ts' &&
          ruleAddNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(ruleAddExports.get(name))
        } else if (
          entry === 'admin/moderation/index.ts' &&
          ruleDeleteNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(ruleDeleteExports.get(name))
        } else if (
          entry === 'admin/moderation/index.ts' &&
          ruleEditNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(ruleEditExports.get(name))
        } else if (
          entry === 'admin/moderation/index.ts' &&
          kindNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(kindExports.get(name))
        } else if (
          entry === 'admin/maintenance/index.ts' &&
          circleRemoveNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(circleRemoveExports.get(name))
        } else if (
          entry === 'admin/maintenance/index.ts' &&
          wordsNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(wordsExports.get(name))
        } else if (
          entry === 'admin/maintenance/index.ts' &&
          nodesNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(nodesExports.get(name))
        } else if (
          entry === 'admin/maintenance/index.ts' &&
          watchdogNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(watchdogExports.get(name))
        } else if (
          entry === 'admin/logs/index.ts' &&
          logNodesNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(logNodesExports.get(name))
        } else if (
          entry === 'admin/security/index.ts' &&
          securityOverviewNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(
            securityOverviewExports.get(name),
          )
        } else if (
          entry === 'admin/security/index.ts' &&
          oauthProviderHeadNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(
            oauthProviderHeadExports.get(name),
          )
        } else if (
          entry === 'admin/security/index.ts' &&
          oauthProviderNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(
            oauthProviderExports.get(name),
          )
        } else if (
          entry === 'admin/security/index.ts' &&
          oauthFieldDisplayNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(
            oauthFieldDisplayExports.get(name),
          )
        } else if (
          entry === 'admin/changeLog/index.ts' &&
          changeLogPresentationNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(
            changeLogPresentationExports.get(name),
          )
        } else if (
          entry === 'admin/daemon/index.ts' &&
          daemonClockNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(daemonClockExports.get(name))
        } else if (
          entry === 'admin/contacts/index.ts' &&
          contactsDeleteNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(
            contactsDeleteExports.get(name),
          )
        } else if (
          entry === 'admin/contacts/index.ts' &&
          contactsMoveNames.includes(name)
        ) {
          expect(baseExports.has(name), name).toBe(false)
          expect(symbol, `${entry}:${name}`).toBe(contactsMoveExports.get(name))
        }
      }
    }
  }, 30_000)

  it('keeps the moment formatter clear of the session reader and the legal state', () => {
    const closure = runtimeClosure('format/moment.ts')
    expect(closure).not.toContain('session/sessionScope.ts')
    expect(closure).not.toContain('legal/legalAgreements.ts')
  })

  it('exposes writable locale formats and add fields to admin consumers and readonly formats to tabs', () => {
    type TabFormats = import('@hilos/core/base').HilosLocaleFormats
    type AdminFormats = import('@hilos/core/admin/i18n').HilosI18nLocaleFormats
    type AdminAddForm = import('@hilos/core/admin/i18n').HilosI18nLocaleAddForm
    type EditableFormats = {
      -readonly [Field in keyof TabFormats]: TabFormats[Field]
    }
    type EditableAddForm = {
      [Field in keyof EditableFormats]: EditableFormats[Field] | ''
    }

    expectTypeOf<TabFormats>().toEqualTypeOf<Readonly<EditableFormats>>()
    expectTypeOf<TabFormats>().not.toEqualTypeOf<EditableFormats>()
    expectTypeOf<AdminFormats>().toEqualTypeOf<EditableFormats>()
    expectTypeOf<AdminAddForm>().toEqualTypeOf<EditableAddForm>()
  })

  it('keeps the entire base runtime closure free of public Status and admin implementations', () => {
    const closure = runtimeClosure('base/index.ts')
    expect(closure).not.toContain('index.ts')
    expect(closure.filter((file) => file.startsWith('status/'))).toEqual([])
    expect(closure.filter((file) => file.startsWith('admin/'))).toEqual([])
    expect(closure).toContain('routing/hilosPageIdentity.ts')
    expect(closure).toContain('routing/hilosPageInstanceName.ts')
    expect(closure).toContain('state/viewMode.ts')
    expect(closure.filter((file) => file.endsWith('/index.ts'))).toEqual([
      'base/index.ts',
    ])
    expect(closure).toContain('connection/restoreProgress.ts')
    expect(closure).toContain('format/moment.ts')
    expect(closure).toContain('timeZone/timeZonePicker.ts')
    expect(closure).toContain('profile/profileHead.ts')
    expect(closure).toContain('profile/profileNameState.ts')
    expect(runtimeClosure('protocol/profileNameStateSignal.ts')).toEqual([
      'protocol/profileNameStateSignal.ts',
    ])
    expect(runtimeClosure('session/sessionScope.ts')).not.toContain(
      'profile/profileNameState.ts',
    )
    expect(closure).toContain('profile/profileRenameMemory.ts')
    expect(runtimeClosure('profile/profileRenameMemory.ts')).toEqual([
      'browser/browserStorage.ts',
      'browser/browserValue.ts',
      'profile/profileRenameMemory.ts',
    ])
    expect(closure).toContain('table/tableTextExpansion.ts')
    expect(runtimeClosure('table/tableTextExpansion.ts')).toEqual([
      'state/signal.ts',
      'table/tableTextExpansion.ts',
    ])
    expect(runtimeClosure('table/tableViewportGeometry.ts')).toEqual([
      'state/signal.ts',
      'table/tableViewportGeometry.ts',
    ])
    expect(runtimeClosure('dom/tableFocusReturn.ts')).toEqual([
      'connection/interactionBlock.ts',
      'dom/focusTrap.ts',
      'dom/tableFocusReturn.ts',
      'state/signal.ts',
    ])
    expect(closure).toContain('table/tableView.ts')
    expect(runtimeClosure('table/tableView.ts')).toEqual([
      'table/hilosTableColumn.ts',
      'table/tableView.ts',
    ])
    expect(closure).toContain('table/tableViewPreference.ts')
    expect(runtimeClosure('table/tableViewPreference.ts')).toEqual([
      'browser/browserStorage.ts',
      'browser/browserValue.ts',
      'browser/browserValueChanges.ts',
      'state/signal.ts',
      'table/tableViewPreference.ts',
    ])
    expect(closure).toContain('table/tableRowMessage.ts')
    expect(runtimeClosure('table/tableRowMessage.ts')).toEqual([
      'table/hilosTableColumn.ts',
      'table/tableRowMessage.ts',
    ])
    for (const module of [
      'legalPublicDocument',
      'legalPrivacy',
      'legalTerms',
    ]) {
      expect(closure).toContain(`legal/${module}.ts`)
    }
    for (const protocol of [
      'accountStandingSignals',
      'backupSignals',
      'legalAcceptancesSignals',
      'logsSignals',
      'maintenanceSignals',
      'settingPresetsSignals',
      'statusSignals',
    ]) {
      expect(closure).toContain(`protocol/${protocol}.ts`)
    }
    expect(Object.keys(base)).not.toContain('createHilosBackupsTable')
    expect(Object.keys(base)).not.toContain('createHilosSettingPresets')
    expect(Object.keys(base)).not.toContain('legalAdminDocumentSchema')
    expect(Object.keys(base)).not.toContain('createHilosModerationKindsTable')
  }, 30_000)

  it.each([
    'base/index.ts',
    'bootstrap/bootHilos.ts',
    'calendar/calendarDate.ts',
    'calendar/monthMatrix.ts',
    'conflict/rowEditSession.ts',
    'profile/profileHead.ts',
    'profile/profileRoot.ts',
    'profile/profileNameState.ts',
    'profile/profileRename.ts',
    'auth/stepUp.ts',
    'profile/profileRenameMemory.ts',
    'browser/browserValues.ts',
    'protocol/profileNameStateSignal.ts',
    'routing/bindPageDeparture.ts',
    'session/accessLoss.ts',
    'session/sessionScope.ts',
    'connection/HilosConnection.ts',
    'connection/interactionBlock.ts',
    'dom/interactionBlock.ts',
    'dom/focusTrap.ts',
    'dom/tableFocusReturn.ts',
    'license/licenseDependencies.ts',
    'format/moment.ts',
    'format/phoneNumber.ts',
    'profile/profileIdentities.ts',
    'profile/profileSignInMethods.ts',
    'timeZone/timeZoneState.ts',
    'timeZone/timeZonePicker.ts',
    'timeZone/dateTimeZoneAdapter.ts',
    'primitives/dateTimePicker.ts',
    'primitives/dateTimePickerFactors.ts',
    'primitives/dateTimePickerValue.ts',
    'subscription/PageSubscription.ts',
    'subscription/bindTableViewport.ts',
    'table/TableViewportController.ts',
    'table/hilosTableColumn.ts',
    'table/tableFrame.ts',
    'table/tableRowMessage.ts',
    'table/tableSelectionConfirm.ts',
    'table/tableTextExpansion.ts',
    'table/tableTextHeight.ts',
    'table/tableSortOrder.ts',
    'table/tableView.ts',
    'table/tableViewPreference.ts',
    'table/tableViewportGeometry.ts',
    'legal/legalTerms.ts',
    'legal/legalPublicDocument.ts',
    'legal/legalPrivacy.ts',
    'legal/legalHistory.ts',
    'public/publicContacts.ts',
    'routing/pageTitle.ts',
    'routing/PageRouter.ts',
    'routing/hilosPages.ts',
    'routing/hilosUnbuiltPages.ts',
    'routing/hilosPageIdentity.ts',
    'routing/hilosPageInstanceName.ts',
    'language/pageTranslations.ts',
    'language/groupTranslations.ts',
    'language/translatedGroups.ts',
    'state/viewMode.ts',
  ])('keeps reviewed owner %s in the eager source path inventory', (name) => {
    const inventory = JSON.parse(
      readFileSync(join(packageRoot, 'bin/core-initial-sources.json'), 'utf8'),
    ) as string[]
    expect(inventory).toContain(`src/${name}`)
  })
})
