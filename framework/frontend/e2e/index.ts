// The e2e toolbox shared by the demo suites: helpers that drive the browser the
// same way whatever the demo, because what they drive is the framework's own
// surface — or a screen of a stand resident, like the OAuth emulator's consent
// window, which is the same in every demo too. A demo keeps its own
// `tests/e2e/helpers/` for what belongs to that demo alone; anything that would
// read the same in another demo belongs here.
//
// The demos reach these by relative path, the way their Playwright configs
// already reach `framework/frontend/scripts/timeout-scale.mjs` — the runner
// mounts the whole repository, so no package boundary stands in between.
//
// ONE RULE holds this together: a file here imports from `@playwright/test` with
// `import type` and nothing else. The demo suite carries its own installed copy
// of Playwright, and loading a second one from this folder's node_modules is
// refused by the runner itself ("Requiring @playwright/test second time"). A
// type import is erased before any of that happens; everything a helper needs at
// runtime arrives through the `Page` it is handed, and a check's `expect` through
// its first parameter.
// ESLint holds the rule: eslint.config.mjs refuses a value import or re-export
// of @playwright/test anywhere under e2e/, so `npm run lint` goes red before
// any demo runner does.

export { expectBreadcrumbLabels } from './breadcrumb.js'
export {
  cleanupFixtures,
  type TestCleanup,
  type TestCleanupScope,
} from './cleanupFixtures.js'
export {
  fitsInScrollport,
  fitsWithoutOverflow,
  fitsWithoutSidewaysScroll,
  liesAbove,
  overlapSpot,
  watchFirstRowTop,
  watchHeight,
  watchLeft,
  watchTop,
  watchTopWithin,
  watchTableGeometry,
  watchTableColumnTracks,
  watchTableHandoff,
  watchTableFirstLive,
  expectTableWrappingStress,
  expectTableRecordWrappingStress,
  settleTableLayout,
  reloadTableTilePicture,
  setTableTileColumns,
  expectTableTilePictures,
  tableTextRegion,
  expectTableTextTrack,
  watchTableTextRoom,
  watchTableTextInline,
  expectTableTextGeometry,
  expectTableTextParts,
  expectTableIntrinsicRows,
  type TableTextPolicy,
  type TableGeometryPlan,
  type TableGeometryProjection,
  type TableGeometryWatch,
  type TableColumnTrackPlan,
  Watched,
} from './geometry.js'
export {
  scrollWithGesture,
  type ScrollGestureResult,
  type ScrollGestureSource,
} from './scrollGesture.js'
export {
  armSocketDrop,
  armSocketHost,
  controlSocketReconnect,
  countSentFrames,
  createSocketFrameReader,
  dropSocket,
  forwardSessionTimeZone,
  watchSocketFrames,
  type SocketReconnectControl,
  type SocketFrame,
} from './socket.js'
export {
  attemptUpgrade,
  bringLivenessMomentToNow,
  openRawWebSocket,
  type LivenessMoment,
  type RawWebSocket,
  type RawWebSocketCloser,
  type RawWebSocketStand,
  type UpgradeAddress,
  type UpgradeAnswer,
} from './rawWebSocket.js'
export {
  clickUnavailableControl,
  expectConnectedInteraction,
  expectDisconnectedInteraction,
  expectWelcomedSockets,
  expectSessionRotation,
  watchInteractionNodes,
  watchOpenedSockets,
  type DisconnectedInteractionControls,
  type OpenedSocket,
} from './connection.js'
export {
  deliveryObject,
  quietAfterHeartbeat,
  waitDeliveryBoundary,
  waitForDeliveryQuiet,
  watchDeliveryFrames,
  type DeliveryFrameLog,
  type DeliveryPacket,
  type DeliveryRequest,
} from './deliveryFrames.js'
export {
  deliverySettingUpdates,
  writeDeliverySettings,
  type DeliverySettingUpdate,
  type DeliverySettingWrite,
} from './deliverySettings.js'
export {
  watchTableAllocation,
  expectTableTileDeparture,
  watchTableGeometryCallbacks,
  setTableEnvironment,
  loadLateTableFont,
  expectTableLayoutZoom,
  watchTableNativeLifecycle,
  expectTableNativeLifecycle,
  type TableEnvironment,
} from './tableLifecycle.js'
export {
  watchHandshakeFrames,
  type HandshakeFrameLog,
} from './handshakeFrames.js'
export { openFirstFrame } from './firstFrame.js'
export {
  PASSKEY_PLATFORMS,
  platformsLeftOut,
  readPasskeyCreations,
  watchPasskeyCreation,
  type PasskeyCreation,
  type PasskeyPlatform,
} from './passkeyCreation.js'
export { addVirtualAuthenticator } from './virtualAuthenticator.js'
export {
  dismissToasts,
  expectToastPlacement,
  type ToastPlacement,
} from './toasts.js'
export {
  CIRCLE_OFFLINE,
  CIRCLE_ONLINE,
  MAINTENANCE_ON_NOTICE,
  MAINTENANCE_PATH,
  MAINTENANCE_CIRCLE_PATH,
  MAINTENANCE_WORDS_PATH,
  MANUAL_MAINTENANCE_OPERATION,
  MANUAL_STUB_MESSAGE,
  MANUAL_STUB_TITLE,
  addToMaintenanceCircle,
  clearMaintenanceCircle,
  confirmMaintenanceCircleRemoval,
  expectAdmittedToManualMaintenance,
  expectHeldByManualMaintenance,
  expectMaintenanceCodeIssued,
  expectMaintenanceOpen,
  expectMaintenancePageCurrent,
  expectMaintenanceWatchdogThresholds,
  expectMaintenanceWords,
  expectManualMaintenanceOn,
  issueMaintenanceCode,
  maintenanceCircleOnline,
  maintenanceCircleRow,
  presentMaintenanceCode,
  turnOffMaintenance,
  turnOnMaintenance,
  type MaintenanceWordsRow,
} from './maintenance.js'
export {
  MAINTENANCE_NODES_PATH,
  expectMaintenanceNode,
  expectMaintenanceNodesInitial,
} from './maintenanceNodes.js'
export {
  createTestUserJoined,
  enableEmailChannel,
  openBell,
  signUpJoined,
  unreadBadge,
} from './notifications.js'
export {
  createAdminStorageState,
  createTestAdmin,
  grantAdminToSelf,
  signUpAdmin,
} from './adminGrant.js'
export { endResendPause } from './verificationPause.js'
export { armViewerSubmit, expectViewerRestartRefused } from './adminViewMode.js'
export {
  expectProfileHeadAccessibility,
  selectPhoto,
  selectOversizedPhoto,
  openAndSelectPhoto,
  drawPhotoFixture,
  preparePhotoSubject,
  samplePhotoPixels,
  type PhotoFixtureRectangle,
  type PhotoFixtureRecipe,
  type PhotoSamplePoint,
  type PhotoPixelSamples,
} from './profilePhoto.js'
export {
  clearCustomSetting,
  draftCustomSetting,
  expectSettingsPageHead,
  openSettingEdit,
  saveSettingEdit,
  setCustomSetting,
} from './settings.js'
export {
  ROW_PREFIX,
  ROWS,
  TABLE,
  settleRemovedRow,
  shownByTestId,
  showAnnouncedRows,
  tableTextToggle,
  expectTableTextControl,
  tableRowKeyByText,
  tableRowKeys,
  tableTotal,
  expectTableTotal,
  pageBackOnce,
  goToLastPage,
  advanceTableToRow,
  openTableFixture,
  expectDataFreeDeparture,
  expectInertTableHolders,
  expectTableCardContentFits,
  expectTableProgressCoverage,
  expectTableRowOrder,
  screenshotTable,
} from './table.js'
export {
  abandonConsent,
  chooseAccount,
  confirmConsent,
  denyConsent,
  expectOAuthCallback,
  signInAs,
  waitForProviderWindow,
} from './standOAuthUser.js'
export { acceptTermsAsNewAccount, signUpAs } from './providerSignUp.js'
export { readPrimaryLinkUrl } from './primaryLink.js'
export { expectCrawlerFiles } from './crawlerFiles.js'
export { downloadBytes } from './download.js'
export { dropFiles, type DroppedFile } from './upload.js'
export { connectFirstApp, type ConnectedApp } from './secondFactor.js'
export { leaveSecondAdmin } from './secondAdmin.js'
export {
  SESSION_COOKIE_PREFIX,
  ROTATE_COOKIE_SUFFIX,
  isSessionCookie,
  isRotateCookie,
  sessionToken,
} from './sessionCookie.js'
export {
  separateSessionAddress,
  sharedSessionAddresses,
} from './standAddresses.js'
export { addressMoveFixtures, type AddressMove } from './standAddressMove.js'
export {
  ANALYTICS_WRITER_TIMEOUT_MS,
  ANALYTICS_SESSION_LIST_PATH,
  ANALYTICS_SESSION_LIST_HANDLE,
  analyticsBrowserSessionPath,
  analyticsSessionListViewports,
  analyticsSessionListCell,
  expectAnalyticsSessionListWindow,
  expectAnalyticsSessionListRow,
  expectAnalyticsSessionListViewer,
  expectAnalyticsSessionListFacets,
  expectAnalyticsSessionListAccessibility,
  expectAnalyticsSessionReturn,
  analyticsPeopleViewports,
  analyticsPeriodHolds,
  analyticsPersonSeenTs,
  analyticsPersonLink,
  analyticsSessionCell,
  analyticsSessionLink,
  analyticsVisitEntryKey,
  expectAnalyticsActionRows,
  expectAnalyticsActionsInOrder,
  expectAnalyticsActionsOnPage,
  expectAnalyticsBrowserEntrySent,
  expectAnalyticsBrowserSessionHead,
  expectAnalyticsDashboardCard,
  expectAnalyticsOverview,
  expectAnalyticsOverviewTiles,
  expectAnalyticsPeopleAccessibility,
  expectAnalyticsPeopleFacets,
  expectAnalyticsPeoplePerson,
  expectAnalyticsPeopleWindow,
  expectAnalyticsPersonNavigation,
  expectAnalyticsPersonSession,
  expectAnalyticsSectionHead,
  expectAnalyticsSessionFrames,
  expectAnalyticsSessionHeader,
  expectNoAnalyticsBodies,
  expectNoAnalyticsPersonSession,
  expectOtherAnalyticsSession,
  readAnalyticsActionRows,
  readAnalyticsBrowserSession,
  readAnalyticsOverviewSnapshot,
  watchAnalyticsBrowserEntries,
  watchAnalyticsFrames,
  waitAnalyticsBrowserEntry,
  waitAnalyticsBrowserSession,
  waitAnalyticsVisit,
  waitClusterAnalyticsDelivery,
  type AnalyticsActionRow,
  type AnalyticsBrowserEntryLog,
  type AnalyticsBrowserSession,
  type AnalyticsFrame,
  type AnalyticsFrameLog,
  type AnalyticsOverviewSnapshot,
  type AnalyticsPeriodKey,
  type AnalyticsVisitExpectedAction,
  type AnalyticsVisitProbe,
  type AnalyticsVisitProbeResult,
  type AnalyticsVisitReadyResult,
  type AnalyticsVisitWaitingResult,
} from './analytics.js'
export {
  AnalyticsVisitCommandRefusedError,
  DIRECT_ANALYTICS_ENTRY_SOURCE,
  createIsolatedVisitSession,
  dropWebSocketConnection,
  readHandshakeResponseIdentity,
  startImpersonation,
  stopImpersonation,
  type AnalyticsVisitAccountOptions,
  type AnalyticsVisitConnectionDropRequest,
  type AnalyticsVisitExpectedIdentity,
  type AnalyticsVisitFixtureCommandChannel,
  type AnalyticsVisitSessionIdentity,
  type DroppedWebSocketConnection,
  type IsolatedVisitSession,
  type IsolatedVisitSessionOptions,
  type IsolatedVisitTab,
  type RecordVisitActionOptions,
  type StandaloneVisitPageOptions,
  type StartedImpersonation,
  type StartImpersonationRequest,
  type StoppedImpersonation,
  type StopImpersonationRequest,
  type WaitAnalyticsVisitOptions,
} from './analyticsVisitFixtures.js'

export {
  CHANGE_LOG_PATH,
  CHANGE_LOG_FEED_PATH,
  CHANGE_LOG_NOISY_PATH,
  CHANGE_LOG_TABLES_PATH,
  CHANGE_LOG_ARCHIVE_PATH,
  CHANGE_LOG_LEAD,
  CHANGE_LOG_TABLES_LEAD,
  CHANGE_LOG_BLOCK_ACTION,
  chooseChangeLogFeedTable,
  changeLogFeedRecordRows,
  expectChangeLogDashboardCard,
  expectChangeLogSectionHead,
  expectChangeLogOverview,
  setChangeLogRetention,
  expectChangeLogFeed,
  expectChangeLogNoisyColumns,
  expectChangeLogArchive,
  expectChangeLogFeedRow,
  expectChangeLogReceiptOpen,
  expectChangeLogReceiptMoment,
  expectChangeLogTimes,
  watchChangeLogDisplay,
  expectFreshChangeLogReceiptWriter,
  expectChangeLogReceiptWriter,
  expectChangeLogValues,
  expectChangeLogCustomTrigger,
  expectRegistrationFeedRow,
  expectRegistrationHistory,
  expectRegistrationReceiptFacts,
  expectTrackedTablesPage,
  expectChangeLogReference,
  expectTrackedTableRecord,
  expectChangeLogTableHead,
  expectTrackedTableOverview,
  expectTrackedTableWhole,
} from './changeLog.js'

export {
  DAEMON_ROOT_PATH,
  DAEMON_PLACEMENT_PATH,
  expectDaemonSectionHead,
  readDaemonSectionOverview,
  expectDaemonPlacementAnswer,
  expectDaemonPlacementSourceReady,
  expectDaemonPlacementPending,
  expectDaemonPlacementRequests,
  expectDaemonEntryPoints,
  expectDaemonRootEntryPoints,
  expectDaemonPlacementOwnership,
  expectDaemonSectionAccessibility,
  searchDaemonPlacement,
  expectDaemonPlacementReset,
  watchDaemonPlacementLive,
  DAEMON_NODE_PATH,
  DAEMON_STANDALONE_NODE_NAME,
  DAEMON_NODE_TABS,
  expectDaemonNodeHead,
  expectDaemonNodeFits,
  expectDaemonNodeTableName,
  watchDaemonNodeFrames,
  watchDaemonWebsocketsFrames,
  readDaemonWebsocketsCount,
  expectStandaloneWebsockets,
  expectDaemonNodeAnswer,
  expectDaemonNodeLive,
  expectStandaloneNodeOverview,
  DAEMON_WORKERS_PATH,
  DAEMON_WORKERS_CHILD,
  DAEMON_ROOT_CRUMB,
  DAEMON_PLACEMENT_TYPE,
  DAEMON_PLACEMENT_LONG_TYPE,
  DAEMON_PLACEMENT_CELL,
  DAEMON_PLACEMENT_TOTALS,
  expectDaemonPage,
  expectStandaloneOverview,
  expectStandalonePlacement,
  expectUnfilteredTotals,
  expectStandaloneWorkers,
  expectStandaloneCron,
  expectDaemonCronQuery,
  readDaemonCronMoment,
  expectDaemonCronMoments,
  watchDaemonCronDisplay,
  expectStandaloneHttp,
  expectStandaloneEnvironment,
  expectStandaloneEnvOrphans,
  expectViewerEnvOrphans,
  expectStandaloneMismatch,
  expectClusterOverview,
  expectClusterDaemonNodePage,
  expectClusterDaemonNodeOverview,
  expectClusterDaemonCronSchedule,
  expectDaemonWorkerAgent,
  expectClusterLeaderPlacement,
  expectClusterEnvironmentMismatch,
  watchDaemonMismatchFrames,
  watchDaemonCronFrames,
} from './daemon.js'
export { reportDaemonNode, reportDaemonNodeUntil } from './daemonReport.js'
export {
  RESTART_AGENT,
  RESTART_MARK_TIMEOUT_MS,
  readRestartWorker,
  withStoppedRestartWorker,
  type RestartWorker,
} from './daemonRestart.js'

export {
  expectBuiltInCountryCard,
  expectCountryDeleteDescription,
  expectCountryPageHead,
  readI18nRowId,
  emulateBrowserLanguages,
  expectLanguageWindowReady,
  expectLanguagePageHead,
  expectDeletedCountryCard,
  expectDeletedCountryCardReloaded,
  expectI18nActionReply,
  expectI18nLanguageCounts,
  expectI18nLocaleFormats,
  expectI18nName,
  expectI18nPageHead,
  expectNoOtherLanguageNames,
  cancelI18nEditor,
  cancelI18nName,
  confirmI18nNameDelete,
  expandI18nNameCorrections,
  fillLiveExampleCountryNames,
  I18N_LOCALE_FIELDS,
  i18nCountryUpdates,
  i18nLocaleRow,
  i18nNameRow,
  openI18nName,
  saveI18nName,
  selectI18nLocaleFormats,
  watchI18nLivePages,
} from './i18n.js'
export { expectI18nOverview, watchI18nOverview } from './i18nOverview.js'
export {
  watchPageErrorFrames,
  type PageErrorFrameLog,
} from './pageErrorFrames.js'
export {
  DARK_FRAME,
  LIGHT_FRAME,
  THEME_PICK_STORAGE_KEY,
  THEME_SETTINGS_STORAGE_KEY,
  THEME_TEST_ICONS,
  THEME_TEST_LABELS,
  THEME_TEST_POSITIONS,
  chooseHeaderTheme,
  chooseProfileTheme,
  emulateSystemTheme,
  expectProfileTheme,
  expectThemeFirstFrame,
  expectThemeHeader,
  expectThemeMode,
  expectUnavailableThemeHeader,
  openProfileTheme,
  type ThemeTestPick,
  type ThemeTestPosition,
} from './theme.js'
export { watchThemeFrames, type ThemeFrameLog } from './themeFrames.js'
export { watchTabLanguages, type TabLanguageFrameLog } from './tabLanguage.js'
export {
  attachThemeFailure,
  themeFailureActions,
  themeFailureFrames,
  type ThemeFailureSession,
} from './themeFailureRecord.js'
export {
  chooseProfileTimeZone,
  expectProfileTimeZone,
  expectProfileTimeZoneCatalog,
  expectProfileTimeZoneSearch,
  expectTimeZoneEnvironment,
  openProfileTimeZone,
  timeZoneContextOptions,
  zoneClearOfMidnight,
  type TimeZoneEnvironment,
} from './timeZone.js'
export {
  APPEARANCE_PATH,
  THEME_DEFAULT_KEY,
  THEME_SWITCHING_KEY,
  appearanceSettingValue,
  expectAppearancePageHead,
  expectAppearanceRows,
  openAppearanceSetting,
  saveAppearanceDefaultTheme,
  saveAppearanceSwitching,
} from './appearance.js'

export {
  expectHilosUserBlockSettled,
  expectHilosUserBlockStale,
} from './hilosUserLifecycle.js'
export {
  expectHilosUserOverview,
  expectHilosUserOverviewAccessibility,
} from './hilosUserOverview.js'
export {
  expectHiddenUserTimeZones,
  expectUserActivityDisplay,
  expectUserActivityMoment,
  expectUserActivityWire,
  expectUserTimeZone,
  userColumnCell,
  userTableRows,
  type UserTableRow,
} from './users.js'
export { expectPasswordVisibility } from './passwordVisibility.js'
export { expectDesktopShell } from './layout.js'
export { expectAccessLossNotice } from './accessLoss.js'
export { expectLicenseDependenciesAccessibility } from './licenseDependencies.js'
export {
  trackedActionReplies,
  expectTrackedActionReply,
} from './actionReplies.js'
export { holdSocketAction } from './actionGate.js'

export {
  STATUS_WORKS_PATH,
  STATUS_WORK_SCHEDULE,
  STATUS_WORK_CHANGE,
  STATUS_WORK_CANCEL,
  statusWorkRows,
  latestStatusWork,
  openStatusWorkSchedule,
  draftStatusWork,
  submitStatusWork,
  expectStatusWorksAccessibility,
  expectStatusWorkScheduleDialog,
  type StatusWorkDraft,
} from './statusWorks.js'
export {
  statusWorkFixtures,
  type StatusWorkFixtureScope,
} from './statusWorkFixtures.js'

export {
  STATUS_SUBSCRIBERS_PATH,
  subscribeToStatus,
  openStatusMailLink,
  applyStatusSubscribers,
  statusSubscriberId,
  expectStatusMailAlternatives,
  statusSubscriberFrames,
  statusSubscriberWindow,
  searchedStatusSubscriberIds,
  expectStatusSubscriberCounts,
  expectStatusSubscriberDeparture,
  removeStatusSubscriber,
  removeStatusSubscribersIfAny,
  expectStatusSubscribersAccessibility,
  expectStatusSubscriberRemoveDialog,
  expectStatusSubscribeDialog,
  expectStatusUnsubscribeDialog,
} from './statusSubscriptions.js'

export {
  SECURITY_PATH,
  SECURITY_PROVIDER_PAGE,
  SECURITY_LEAD,
  SECURITY_SECTIONS,
  securityPageReplies,
  expectSecurityFirstReply,
  expectSecurityOverviewData,
  expectSecurityIdentity,
  expectSecuritySectionHead,
  expectSecurityOverview,
  expectSecurityProviderFirstHead,
  expectSecurityProviderHead,
  toggleSecurityOperation,
  type SecurityOverviewHiddenField,
  type SecurityPageReply,
} from './security.js'

export {
  INTEGRATIONS_PATH,
  SERVICE_KEYS_PATH,
  expectServiceKeySource,
  openIntegrationsFromDashboard,
  readServiceKeysTile,
  serviceKeyRow,
} from './integrations.js'

export {
  FRAMEWORK_MODERATION_KINDS,
  addModerationRule,
  deleteModerationOwnRules,
  deleteModerationRule,
  editModerationRule,
  expectModerationAddDialogAccessibility,
  expectModerationBuiltInRules,
  expectModerationBuiltInRulesAfterDelete,
  expectModerationDeleteEcho,
  expectModerationKindHead,
  expectModerationKindOverview,
  expectModerationKindTabs,
  expectModerationOwnRules,
  expectModerationPagesAccessibility,
  expectModerationRemovalEcho,
  expectModerationRowDialogsAccessibility,
  expectModerationRuleShown,
  expectModerationRulesInForce,
  expectModerationRulesOpening,
  expectModerationSortReply,
  expectModerationUpdateEcho,
  expectModerationViewerAccessibility,
  reserveModerationRules,
  type ModerationKindDeclaration,
} from './moderation.js'

export {
  readClusterBrowserStand,
  readClusterNodeNames,
  newClusterMasterPage,
  setClusterMaster,
  clusterNodeHost,
  clusterCommandChannel,
  inspectClusterNode,
  clusterSlotUsage,
  clusterSettingsReplicaCount,
  clusterPlacementNode,
  createClusterPinnedProbeScope,
  requestClusterNodeStop,
  readClusterCarry,
  i18nLossFixtures,
  requestClusterAgentLoss,
  confirmClusterAgentLoss,
  readClusterNodeJournal,
  activeClusterAgents,
  shiftClusterNodeClock,
  expectClusterLeaderUnchanged,
  expectClusterAnalyticsAgents,
  expectClusterLeaderAgents,
  expectClusterSingleAgents,
  watchClusterMasterUpgrades,
  markClusterNodeLogs,
  readClusterNodeLogSince,
  expectNoProtectedModeAgentStops,
  markClusterAgentLogs,
  readClusterAgentLogLines,
  parseClusterAgentHttpLog,
  readClusterAgentHttpLogs,
  ANALYTICS_WRITER,
  STAND_MASTER_COOKIE,
  type ClusterAgentHttpExchange,
  type ClusterAgentHttpLog,
  type ClusterAgentLogMark,
  type ClusterAgentLossResult,
  type ClusterBrowserStand,
  type ClusterInspection,
  type ClusterNodeLogMark,
} from './cluster.js'

export {
  readMonopolisticWorker,
  type MonopolisticWorker,
} from './daemonWorker.js'
export { watchUploadFrames } from './uploadFrames.js'
export { watchUploadIncarnations } from './uploadIncarnations.js'
export { watchUploadReady } from './uploadTiming.js'
export { watchTableSearch, watchTableModalFocus } from './tableFocus.js'
export { watchTableContinuity } from './tableContinuity.js'
export { typeInto, prepareSubmit, clickSubmit } from './input.js'
export {
  PAGE_READY,
  PAGE_REFUSED,
  gotoPage,
  gotoChromiumPageWithPrivateUrl,
  navigateByHistory,
  expectPageReady,
  expectPageRefused,
  gotoAuthReturn,
  gotoMaintenance,
  gotoAdmitted,
  gotoPublicStatus,
  openMountedStatusMailLink,
  markDocument,
  expectDocumentUnchanged,
  expectSelfReload,
  type PageOutcome,
} from './page.js'
export { watchDaemonSource } from './daemonSource.js'
export {
  TAIL_ARRIVAL_TIMEOUT_MS,
  expectLogsPageHead,
  watchLogFrames,
  logBatchDirectory,
  expectLogUtcMoment,
  expectLogEpochMoment,
  expectLogLineClock,
  expectLogBatchViewer,
  type LogFrameLog,
} from './logs.js'
export {
  backupMomentRow,
  enterCalendarDate,
  enterPickerDateTime,
  expectBackupMoments,
  expectLegalAcceptanceMoments,
  expectMaintenanceMoment,
  expectPickerDateTime,
  expectReaderMillisecondMoment,
  expectReaderMoment,
  legalAcceptanceMomentRow,
  readerLocalDateTime,
  readerMillisecondMoment,
  readerMoment,
  readerNumber,
  type ReaderMomentOptions,
} from './moments.js'
export {
  expectProfileSessionMoments,
  expectProfileSessionNumericMoments,
  profileSessionSnapshot,
  type ProfileSessionSnapshot,
} from './profileSessions.js'
export {
  bundleFiles,
  expectBundleRequests,
  expectLazyPageFailure,
  expectLazyAdminPage,
  expectLazyAdminPending,
  expectLazyDeparture,
  nextClientPaint,
  settleClientBundles,
  expectPublicBundle,
  expectServerRefusal,
  holdClientBundle,
  holdPageReply,
  readClientBundleReport,
  selectLazyBundle,
  siblingExclusiveFiles,
  watchClientBundles,
  watchClientDocument,
  waitClientBundle,
  watchPagePresentation,
  watchPageReplies,
  type ClientBundleReport,
  type ClientBundleRequest,
  type HeldClientBundle,
  type LazyBundleSection,
  type PageReply,
  type PagePresentationSnapshot,
} from './lazyBundles.js'

export {
  STATUS_PATH,
  STATUS_COMPONENTS_PATH,
  STATUS_LEAD,
  statusPagePayload,
  statusTableWindow,
  watchStatusFrames,
  expectStatusHead,
  submitStatusIncident,
  expectStatusIncidentDialog,
} from './status.js'

export {
  STATUS_HISTORY_PATH,
  STATUS_HISTORY_PAGE,
  STATUS_HISTORY_TABLE,
  STATUS_HISTORY_SLOT,
  statusHistoryDeliveries,
  statusHistoryWindow,
  expectStatusHistoryFact,
  type StatusHistoryFact,
} from './statusHistory.js'

export {
  PUBLIC_STATUS_PATH,
  PUBLIC_STATUS_FILES,
  holdPublicStatusFiles,
  watchPublicStatus,
  expectPublicStatusPair,
  expectPublicStatusArchive,
  expectPublicStatusNotMonitoredDays,
  expectPublicStatusSilenceDay,
  expectPublicStatusStale,
  expectPublicStatusReadOnly,
  expectPublicStatusAccessibility,
  type PublicStatusLog,
  type DisplayedStatusPair,
} from './publicStatus.js'

export {
  communicationsChannelReplies,
  expectCommunicationsAccessibility,
  expectCommunicationsChannelHead,
  expectCommunicationsOverviewSummary,
  expectCommunicationsSummaryUpdate,
  resetCommunicationsField,
  saveCommunicationsField,
} from './communications.js'

export {
  changeOwnName,
  expectProfileNameSnapshot,
  watchProfileRenameFrames,
  watchProfileRenameStatus,
  type ProfileNameSnapshot,
  type ProfileRenameFrameLog,
} from './profileRename.js'
export { expectProfilePasswordCaption } from './profileIdentities.js'

export {
  COMMUNICATIONS_FRAME_PATH,
  communicationsFrameHtml,
  draftCommunicationsFrame,
  expectCommunicationsFrameConflict,
  expectCommunicationsFrameDiscard,
  expectCommunicationsFrameInitial,
  expectCommunicationsFrameLive,
  expectCommunicationsFramePreview,
  resetCommunicationsFrame,
  saveCommunicationsFrame,
  submitCommunicationsFrame,
  expectCommunicationsFrameEditor,
} from './communicationsFrame.js'

export {
  PASSWORD,
  uniqueEmail,
  nameFromEmail,
  waitAuthSettled,
  waitDoneSettled,
  enterIdentifierAndPassword,
  continueFromDone,
  submitRegistration,
  submitRegistrationCode,
  submitFirstPassword,
  finishWithoutPassword,
  registerWithoutPassword,
  register,
  login,
  openSignIn,
  openSignInOnPage,
  logout,
  registerEmailOnly,
  signInByPhone,
  type SignedInUser,
  signUp,
  changePassword,
} from './session.js'
export {
  bindTestUser,
  createTestUser,
  type TestUserOptions,
} from './testUser.js'
export {
  borrowSetting,
  borrowSettingForWrites,
  leaveMonthInArchive,
  borrowOAuthProvider,
  ownNotificationSubject,
  emitOwnedNotification,
} from './ownedTestState.js'
