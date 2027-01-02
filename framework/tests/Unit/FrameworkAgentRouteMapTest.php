<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Auth\AccountDeletion\DTO\AccountDeletionCancelActionDTO;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionCodeActionDTO;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionOpenActionDTO;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionStartActionDTO;
use Hilos\Auth\AccountOperation\DTO\AccountMergeHandoverSignalData;
use Hilos\Auth\AccountOperation\DTO\AccountMergePersonalHandoverSignalData;
use Hilos\Auth\AccountOperation\DTO\AccountOperationAnswerSignalData;
use Hilos\Auth\AccountOperation\DTO\AccountOperationAskSignalData;
use Hilos\Auth\Code\AuthCodeAgent;
use Hilos\Auth\Code\DTO\AuthCodeMintedSignalData;
use Hilos\Auth\Code\DTO\AuthCodeMintSignalData;
use Hilos\Auth\Code\DTO\AuthCodeSendSignalData;
use Hilos\Auth\Code\DTO\CodeSendStepSignalData;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Auth\Library\DTO\AuthImpersonationOffApplySignalData;
use Hilos\Auth\Library\DTO\AuthOtherSessionsEndSignalData;
use Hilos\Auth\Library\DTO\AuthPasswordChangedSignalData;
use Hilos\Auth\Library\DTO\AuthRecoveryGrantedSignalData;
use Hilos\Auth\Library\DTO\AuthRecoveryWaitMovedSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationCanceledSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationHoldExpiredSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationHoldMovedSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationHoldReleaseSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationLandedSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationProvenSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationWaitHeldSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationWaitMovedSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorCancelSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorDisableApplySignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorMissedSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorOffSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorSetupProvenSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorTrustDaysApplySignalData;
use Hilos\Auth\Library\DTO\AuthSessionGrantSignalData;
use Hilos\Auth\Library\DTO\CancelRegistrationActionDTO;
use Hilos\Auth\Library\DTO\CancelSecondFactorActionDTO;
use Hilos\Auth\Library\DTO\CompletePasswordResetActionDTO;
use Hilos\Auth\Library\DTO\CompleteRegistrationActionDTO;
use Hilos\Auth\Library\DTO\CompleteRegistrationPasskeyActionDTO;
use Hilos\Auth\Library\DTO\CompleteRegistrationPasswordlessActionDTO;
use Hilos\Auth\Library\DTO\ConfirmMagicLinkActionDTO;
use Hilos\Auth\Library\DTO\ConfirmMagicLinkCodeActionDTO;
use Hilos\Auth\Library\DTO\ConfirmPasswordResetActionDTO;
use Hilos\Auth\Library\DTO\ConfirmPhoneCodeActionDTO;
use Hilos\Auth\Library\DTO\ConfirmRegisterActionDTO;
use Hilos\Auth\Library\DTO\ConfirmSecondFactorActionDTO;
use Hilos\Auth\Library\DTO\DetectIdentifierActionDTO;
use Hilos\Auth\Library\DTO\LanguageChoiceActionDTO;
use Hilos\Auth\Library\DTO\LegalAcceptActionDTO;
use Hilos\Auth\Library\DTO\LegalConsentActionDTO;
use Hilos\Auth\Library\DTO\LegalReconsentActionDTO;
use Hilos\Auth\Library\DTO\LegalReconsentPreviewActionDTO;
use Hilos\Auth\Library\DTO\LinkOAuthAfterReauthActionDTO;
use Hilos\Auth\Library\DTO\LoginActionDTO;
use Hilos\Auth\Library\DTO\OAuthCallbackActionDTO;
use Hilos\Auth\Library\DTO\OAuthCreateAccountActionDTO;
use Hilos\Auth\Library\DTO\OAuthLoginReadySignalData;
use Hilos\Auth\Library\DTO\OAuthReturnTargetActionDTO;
use Hilos\Auth\Library\DTO\OAuthStartActionDTO;
use Hilos\Auth\Library\DTO\PasskeyDiscoverableLoginOptionsActionDTO;
use Hilos\Auth\Library\DTO\PasskeyLoginConfirmActionDTO;
use Hilos\Auth\Library\DTO\PasskeyRegisterConfirmActionDTO;
use Hilos\Auth\Library\DTO\PasskeyRegisterOptionsActionDTO;
use Hilos\Auth\Library\DTO\ProfileAddPasswordConfirmActionDTO;
use Hilos\Auth\Library\DTO\ProfileAddPasswordRequestActionDTO;
use Hilos\Auth\Library\DTO\ProfileAddSmsConfirmActionDTO;
use Hilos\Auth\Library\DTO\ProfileAddSmsRequestActionDTO;
use Hilos\Auth\Library\DTO\ProfileChangePasswordActionDTO;
use Hilos\Auth\Library\DTO\ProfileChangePasswordCodeConfirmActionDTO;
use Hilos\Auth\Library\DTO\ProfileChangePasswordCodeRequestActionDTO;
use Hilos\Auth\Library\DTO\ProfileChangePasswordOpenActionDTO;
use Hilos\Auth\Library\DTO\ProfileEmailChangeCurrentConfirmActionDTO;
use Hilos\Auth\Library\DTO\ProfileEmailChangeCurrentRequestActionDTO;
use Hilos\Auth\Library\DTO\ProfileEmailChangeNewConfirmActionDTO;
use Hilos\Auth\Library\DTO\ProfileEmailChangeNewRequestActionDTO;
use Hilos\Auth\Library\DTO\ProfileFlowStepSignalData;
use Hilos\Auth\Library\DTO\ProfileNameAdvanceSignalData;
use Hilos\Auth\Library\DTO\ProfileNameBeginSignalData;
use Hilos\Auth\Library\DTO\ProfileNameContinueSignalData;
use Hilos\Auth\Library\DTO\ProfileNameSetActionDTO;
use Hilos\Auth\Library\DTO\ProfilePhotoRemoveActionDTO;
use Hilos\Auth\Library\DTO\ProfilePhotoSetActionDTO;
use Hilos\Auth\Library\DTO\ProfileSetPasswordActionDTO;
use Hilos\Auth\Library\DTO\ProfileUnlinkIdentityActionDTO;
use Hilos\Auth\Library\DTO\RegisterActionDTO;
use Hilos\Auth\Library\DTO\RegistrationPasskeyOptionsActionDTO;
use Hilos\Auth\Library\DTO\RequestMagicLinkActionDTO;
use Hilos\Auth\Library\DTO\RequestPasswordResetActionDTO;
use Hilos\Auth\Library\DTO\RequestPhoneCodeActionDTO;
use Hilos\Auth\Library\DTO\RequestRegisterConfirmActionDTO;
use Hilos\Auth\Library\DTO\SecondFactorResetCancelLinkActionDTO;
use Hilos\Auth\Library\DTO\SecondFactorResetRequestActionDTO;
use Hilos\Auth\Library\DTO\SecondFactorSetupConfirmActionDTO;
use Hilos\Auth\Library\DTO\SecondFactorSetupFinishActionDTO;
use Hilos\Auth\Library\DTO\SecondFactorSetupStartActionDTO;
use Hilos\Auth\Library\DTO\ThemeAdoptActionDTO;
use Hilos\Auth\Library\DTO\ThemePickActionDTO;
use Hilos\Auth\Library\DTO\TimeZonePickActionDTO;
use Hilos\Auth\OAuth\Agent\AbstractOAuthAgent;
use Hilos\Auth\OAuth\DTO\OAuthPendingLoginSignalData;
use Hilos\Auth\OAuth\DTO\OAuthTripEndedSignalData;
use Hilos\Auth\OAuth\DTO\OAuthTripOpenedSignalData;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorCodesRenewActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorCodesShowActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorEnrollConfirmActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorEnrollStartActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorRemoveActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorResetCancelActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorResetRequestActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorResetWaitSetActionDTO;
use Hilos\Auth\Session\DTO\AccountBlockChangedSignalData;
use Hilos\Auth\Session\DTO\BrowserEraseActionDTO;
use Hilos\Auth\Session\DTO\DeferredSessionCarryoverHandoverSignalData;
use Hilos\Auth\Session\DTO\DismissAccountBlockedActionDTO;
use Hilos\Auth\Session\DTO\DismissSessionAckActionDTO;
use Hilos\Auth\Session\DTO\DismissSessionToastActionDTO;
use Hilos\Auth\Session\DTO\GuestLanguageChoiceActionDTO;
use Hilos\Auth\Session\DTO\ImpersonateRequestSignalData;
use Hilos\Auth\Session\DTO\ImpersonateStopActionDTO;
use Hilos\Auth\Session\DTO\LogoutActionDTO;
use Hilos\Auth\Session\DTO\OAuthResumeActionDTO;
use Hilos\Auth\Session\DTO\ProfileFlowCancelActionDTO;
use Hilos\Auth\Session\DTO\RaiseSessionToastSignalData;
use Hilos\Auth\Session\DTO\SessionEndActionDTO;
use Hilos\Auth\Session\DTO\SessionRebindSignalData;
use Hilos\Auth\Session\DTO\SessionsEndOthersActionDTO;
use Hilos\Auth\Session\DTO\SessionToastExpiredActionDTO;
use Hilos\Auth\Session\DTO\SessionToastReadingActionDTO;
use Hilos\Auth\Session\DTO\TabSessionsRestateSignalData;
use Hilos\Auth\Session\DTO\UserSessionsEndRequestSignalData;
use Hilos\Auth\StepUp\DTO\StepUpConfirmActionDTO;
use Hilos\Auth\StepUp\DTO\StepUpStartActionDTO;
use Hilos\Auth\Throttle\Agent\AuthThrottleAgent;
use Hilos\Auth\Throttle\DTO\ThrottleCheckSignalData;
use Hilos\Auth\Throttle\DTO\ThrottleSuccessSignalData;
use Hilos\Auth\Throttle\DTO\ThrottleVerdictSignalData;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\DTO\BackupCreateSignalData;
use Hilos\Backup\Agent\DTO\BackupDeleteSignalData;
use Hilos\Backup\Agent\DTO\BackupJournalSnapshotPreparedSignalData;
use Hilos\Backup\Agent\DTO\BackupRestoreSignalData;
use Hilos\Backup\Agent\DTO\BackupSetKeepSignalData;
use Hilos\Backup\Agent\DTO\BackupVisitCheckSignalData;
use Hilos\Backup\Agent\DTO\ChangeLogArchiverPrepareBackupSignalData;
use Hilos\Backup\Agent\DTO\DeferredNoticesSentSignalData;
use Hilos\Backup\Agent\DTO\DeferredSessionsCarriedSignalData;
use Hilos\Backup\BackupConstants;
use Hilos\Cluster\Probe\AddresseeProbeAgent;
use Hilos\Cluster\Probe\DbProbeAgent;
use Hilos\Cluster\Probe\DTO\ProbePingSignalData;
use Hilos\Cluster\Probe\RtSetProbeAgent;
use Hilos\Cluster\Probe\SenderProbeAgent;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Contacts\ContactsTestCommandConstants;
use Hilos\Contacts\DTO\ContactsBlockAddSignalData;
use Hilos\Contacts\DTO\ContactsBlockDeleteSignalData;
use Hilos\Contacts\DTO\ContactsBlockMoveSignalData;
use Hilos\Contacts\DTO\ContactsBlockUpdateSignalData;
use Hilos\Contacts\DTO\ContactsContactAddSignalData;
use Hilos\Contacts\DTO\ContactsContactDeleteSignalData;
use Hilos\Contacts\DTO\ContactsContactMoveSignalData;
use Hilos\Contacts\DTO\ContactsContactUpdateSignalData;
use Hilos\Contacts\DTO\ContactsContactVisibilitySetSignalData;
use Hilos\Contacts\DTO\ContactsTestBlockClearCommandData;
use Hilos\Contacts\DTO\ContactsTestBlockCreateCommandData;
use Hilos\Contacts\DTO\ContactsTestContactClearCommandData;
use Hilos\Contacts\DTO\ContactsTestContactCreateCommandData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\DTO\AgentsGoneSignalData;
use Hilos\Core\Agent\Hilos\AbstractHilosAnalyticsAgent;
use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogAgent;
use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogArchiverAgent;
use Hilos\Core\Agent\Hilos\AbstractHilosDaemonAgent;
use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\Agent\Hilos\AbstractHilosLegalAgent;
use Hilos\Core\Agent\Hilos\AbstractHilosLogsAgent;
use Hilos\Core\Agent\Hilos\DaemonCollectorAgent;
use Hilos\Core\Agent\Hilos\DaemonNodeAgent;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\Analytics\AnalyticsJournalAgent;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Analytics\DTO\AnalyticsBrowserEntryCommandData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalLoadedSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalPortionSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalProgressSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadySignalData;
use Hilos\Core\Analytics\DTO\AnalyticsSessionlessRequestCommandData;
use Hilos\Core\Analytics\DTO\AnalyticsSettingChangesCommandData;
use Hilos\Core\Analytics\DTO\AnalyticsVisitCommandData;
use Hilos\Core\Analytics\DTO\AnalyticsVisitsChangedSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsVisitsRestoreCheckedSignalData;
use Hilos\Core\Topology\AgentActionRouteRegistry;
use Hilos\Core\Topology\AgentCommandRouteRegistry;
use Hilos\Core\Topology\AgentHttpRouteRegistry;
use Hilos\Core\Topology\AgentSignalRouteRegistry;
use Hilos\DaemonSection\DTO\DaemonAgentCronSignalData;
use Hilos\DaemonSection\DTO\DaemonClusterPicturePortionSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterCronSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterHttpSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterMeasurementsSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterProcessRosterSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterReportNowSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterStandingSignalData;
use Hilos\DaemonSection\DTO\DaemonNodePictureSignalData;
use Hilos\DaemonSection\DTO\DaemonPictureWatchSignalData;
use Hilos\DaemonSection\DTO\IntegrationsEnvPortionSignalData;
use Hilos\Database\ChangeLog\Archive\DTO\ChangeLogArchiverReturnMonthSignalData;
use Hilos\Database\ChangeLog\Archive\DTO\ChangeLogArchiverSendBackMonthSignalData;
use Hilos\Database\ChangeLog\ChangeLogAgeCommandData;
use Hilos\Database\ChangeLog\ChangeLogForgetCommandData;
use Hilos\Database\ChangeLog\CustomTriggerFiredSignalData;
use Hilos\Database\Settings\Library\DTO\SettingDeleteSignalData;
use Hilos\Database\Settings\Library\DTO\SettingPresetApplySignalData;
use Hilos\Database\Settings\Library\DTO\SettingResetSignalData;
use Hilos\Database\Settings\Library\DTO\SettingWriteSignalData;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\SettingsCommandConstants;
use Hilos\DataExport\AbstractDataExportAgent;
use Hilos\DataExport\DataExportHttp;
use Hilos\DataExport\DTO\DataExportOrderActionDTO;
use Hilos\Files\DTO\FileBindSignalData;
use Hilos\Files\DTO\FilePublishSignalData;
use Hilos\Files\DTO\FileRemoveSignalData;
use Hilos\Files\DTO\FilesPublishedSignalData;
use Hilos\Files\HilosFiles;
use Hilos\Files\Image\DTO\ImageRenderedSignalData;
use Hilos\Files\Image\DTO\ImageRenderSignalData;
use Hilos\Files\Image\ImagesAgent;
use Hilos\Files\Library\AbstractFilesLibraryAgent;
use Hilos\Files\Upload\DTO\UploadCancelActionDTO;
use Hilos\Files\Upload\DTO\UploadHoldSettleSignalData;
use Hilos\Files\Upload\DTO\UploadInitActionDTO;
use Hilos\Files\Upload\DTO\UploadOwnerCheckSignalData;
use Hilos\Files\Upload\DTO\UploadPublishSignalData;
use Hilos\Files\Upload\UploadsAgent;
use Hilos\I18n\DTO\TranslatedGroupRefreshSignalData;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\Update\I18nCatalogUpdateAgent;
use Hilos\Legal\Export\LegalAcceptancesExportHttp;
use Hilos\Log\DTO\ClusterLogIndexPortionSignalData;
use Hilos\Log\DTO\LogsFollowStartSignalData;
use Hilos\Log\DTO\LogsFollowStopSignalData;
use Hilos\Log\DTO\LogsIndexWatchSignalData;
use Hilos\Log\DTO\LogsReadLinesSignalData;
use Hilos\Log\DTO\LogsTakeoutConfirmSignalData;
use Hilos\Log\DTO\LogsTakeoutUndoSignalData;
use Hilos\Log\DTO\NodeLogIndexSignalData;
use Hilos\Log\LogAggregatorAgent;
use Hilos\Log\LogStoreAgent;
use Hilos\Mail\Delivery\MailDeliveryChannelAgent;
use Hilos\Mail\DTO\MailSendSignalData;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\Site\AbstractSiteMcpAgent;
use Hilos\Mcp\Site\SiteMcpHttp;
use Hilos\Moderation\DTO\ModerationObserveCommandData;
use Hilos\Moderation\DTO\ModerationRuleAddSignalData;
use Hilos\Moderation\DTO\ModerationRuleDeleteSignalData;
use Hilos\Moderation\DTO\ModerationRuleUpdateSignalData;
use Hilos\Moderation\Library\ModerationRulesLibraryAgent;
use Hilos\Moderation\ModerationAgent;
use Hilos\Moderation\ModerationCommandConstants;
use Hilos\Notification\Delivery\DTO\NotificationDeliverSignalData;
use Hilos\Notification\Delivery\DTO\NotificationDeliveryRetrySignalData;
use Hilos\Notification\DTO\DeferredNotificationHandoverSignalData;
use Hilos\Notification\DTO\DeliveryRetrySignalData;
use Hilos\Notification\DTO\NotificationChannelPreferenceActionDTO;
use Hilos\Notification\DTO\NotificationEmitSignalData;
use Hilos\Notification\DTO\NotificationMarkAllReadPayloadDTO;
use Hilos\Notification\DTO\NotificationMarkReadPayloadDTO;
use Hilos\Notification\Library\AbstractNotificationsLibraryAgent;
use Hilos\Notification\NotificationAction;
use Hilos\Notification\NotificationPreferenceAction;
use Hilos\ProtectedMode\DTO\MaintenanceRestoreControlSignalData;
use Hilos\ProtectedMode\DTO\ManualMaintenanceDisableSignalData;
use Hilos\ProtectedMode\DTO\ManualMaintenanceEnableSignalData;
use Hilos\ProtectedMode\DTO\ManualMaintenancePassSignalData;
use Hilos\Push\Delivery\PushDeliveryChannelAgent;
use Hilos\Push\DTO\PushRemoveActionDTO;
use Hilos\Push\DTO\PushSubscribeActionDTO;
use Hilos\Push\DTO\PushUnsubscribeActionDTO;
use Hilos\Push\PushSubscriptionAction;
use Hilos\Sms\Delivery\SmsDeliveryChannelAgent;
use Hilos\Sms\Delivery\SmsRawSendAgent;
use Hilos\Sms\DTO\SmsSendSignalData;
use Hilos\Status\DTO\StatusAddUpdateSignalData;
use Hilos\Status\DTO\StatusCancelPublicationSignalData;
use Hilos\Status\DTO\StatusCancelWorkSignalData;
use Hilos\Status\DTO\StatusChangeWorkSignalData;
use Hilos\Status\DTO\StatusConfirmSubscriptionActionDTO;
use Hilos\Status\DTO\StatusPublishNowSignalData;
use Hilos\Status\DTO\StatusRemoveSubscriberSignalData;
use Hilos\Status\DTO\StatusScheduleWorkSignalData;
use Hilos\Status\DTO\StatusSubscribeActionDTO;
use Hilos\Status\DTO\StatusUnsubscribeActionDTO;
use Hilos\Status\DTO\StatusUnsubscribePreviewActionDTO;
use Hilos\Status\StatusAgent;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Users\DTO\AccountAdminSetSignalData;
use Hilos\Users\DTO\AccountBlockSetSignalData;
use Hilos\Users\DTO\AccountDeletionSetSignalData;
use Hilos\Users\DTO\AccountMergeCancelSignalData;
use Hilos\Users\DTO\AccountMergeSignalData;
use Hilos\Users\DTO\AdminRenameSignalData;
use Hilos\Users\DTO\UserAccountDeletionCancelDoneSignalData;
use Hilos\Users\DTO\UserAccountDeletionCancelSignalData;
use Hilos\Users\DTO\UserAddressVerifyDoneSignalData;
use Hilos\Users\DTO\UserAddressVerifySignalData;
use Hilos\Users\DTO\UserAdminCommandDoneSignalData;
use Hilos\Users\DTO\UserAdminCommandSignalData;
use Hilos\Users\DTO\UserAdminCreateDoneSignalData;
use Hilos\Users\DTO\UserAdminCreateSignalData;
use Hilos\Users\DTO\UserAdminWriteDoneSignalData;
use Hilos\Users\DTO\UserAdminWriteSignalData;
use Hilos\Users\DTO\UserBlockWriteDoneSignalData;
use Hilos\Users\DTO\UserBlockWriteSignalData;
use Hilos\Users\DTO\UserBrowserTrustRenewDoneSignalData;
use Hilos\Users\DTO\UserBrowserTrustRenewSignalData;
use Hilos\Users\DTO\UserBrowserTrustRevokeDoneSignalData;
use Hilos\Users\DTO\UserBrowserTrustRevokeSignalData;
use Hilos\Users\DTO\UserEmailChangeDoneSignalData;
use Hilos\Users\DTO\UserEmailChangeSignalData;
use Hilos\Users\DTO\UserIdentityAddDoneSignalData;
use Hilos\Users\DTO\UserIdentityAddSignalData;
use Hilos\Users\DTO\UserIdentityProviderNameWriteSignalData;
use Hilos\Users\DTO\UserIdentityUnlinkDoneSignalData;
use Hilos\Users\DTO\UserIdentityUnlinkSignalData;
use Hilos\Users\DTO\UserLanguageWriteDoneSignalData;
use Hilos\Users\DTO\UserLanguageWriteSignalData;
use Hilos\Users\DTO\UserLastBrowserTimeZoneWriteSignalData;
use Hilos\Users\DTO\UserLegalHoldForgetDoneSignalData;
use Hilos\Users\DTO\UserLegalHoldForgetSignalData;
use Hilos\Users\DTO\UserNotificationChannelSetSignalData;
use Hilos\Users\DTO\UserNotificationReadSignalData;
use Hilos\Users\DTO\UserNotificationTestCleanupSignalData;
use Hilos\Users\DTO\UserPasskeyUseDoneSignalData;
use Hilos\Users\DTO\UserPasskeyUseSignalData;
use Hilos\Users\DTO\UserPasswordChangeDoneSignalData;
use Hilos\Users\DTO\UserPasswordChangeSignalData;
use Hilos\Users\DTO\UserPasswordRehashDoneSignalData;
use Hilos\Users\DTO\UserPasswordRehashSignalData;
use Hilos\Users\DTO\UserPasswordResetDoneSignalData;
use Hilos\Users\DTO\UserPasswordResetSignalData;
use Hilos\Users\DTO\UserPhotoPutDoneSignalData;
use Hilos\Users\DTO\UserPhotoPutSignalData;
use Hilos\Users\DTO\UserPhotoRemoveDoneSignalData;
use Hilos\Users\DTO\UserPhotoRemoveSignalData;
use Hilos\Users\DTO\UserPushEndpointGoneSignalData;
use Hilos\Users\DTO\UserPushReleaseDoneSignalData;
use Hilos\Users\DTO\UserPushReleaseSignalData;
use Hilos\Users\DTO\UserPushRemoveSignalData;
use Hilos\Users\DTO\UserPushSubscribeSignalData;
use Hilos\Users\DTO\UserPushUnsubscribeSignalData;
use Hilos\Users\DTO\UserRenameDoneSignalData;
use Hilos\Users\DTO\UserRenameSignalData;
use Hilos\Users\DTO\UserSecondFactorCodesIssueDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorCodesIssueSignalData;
use Hilos\Users\DTO\UserSecondFactorEnrollConfirmDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorEnrollConfirmSignalData;
use Hilos\Users\DTO\UserSecondFactorEnrollStartDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorEnrollStartSignalData;
use Hilos\Users\DTO\UserSecondFactorProveDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorProveSignalData;
use Hilos\Users\DTO\UserSecondFactorRemoveDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorRemoveSignalData;
use Hilos\Users\DTO\UserSecondFactorResetCancelDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorResetCancelSignalData;
use Hilos\Users\DTO\UserSecondFactorResetDueDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorResetDueSignalData;
use Hilos\Users\DTO\UserSecondFactorResetRemindDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorResetRemindSignalData;
use Hilos\Users\DTO\UserSecondFactorResetRequestDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorResetRequestSignalData;
use Hilos\Users\DTO\UserSecondFactorTrustRestrictDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorTrustRestrictSignalData;
use Hilos\Users\DTO\UserSecondFactorUnlockDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorUnlockSignalData;
use Hilos\Users\DTO\UserSecondFactorWaitWriteDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorWaitWriteSignalData;
use Hilos\Users\DTO\UserSessionsRestateSignalData;
use Hilos\Users\DTO\UserStepUpCreditDoneSignalData;
use Hilos\Users\DTO\UserStepUpCreditSignalData;
use Hilos\Users\DTO\UserStepUpRecordDoneSignalData;
use Hilos\Users\DTO\UserStepUpRecordSignalData;
use Hilos\Users\DTO\UserThemePickWriteDoneSignalData;
use Hilos\Users\DTO\UserThemePickWriteSignalData;
use Hilos\Users\DTO\UserTimeZoneWriteDoneSignalData;
use Hilos\Users\DTO\UserTimeZoneWriteSignalData;
use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Pins the routes exposed by each framework agent class in isolation.
 */
final class FrameworkAgentRouteMapTest extends TestCase
{
    private const string CONTACT_ID = ContactsTestCommandConstants::FIELD_ID;
    private const string CONTACT_BLOCK_ID = ContactsTestCommandConstants::FIELD_BLOCK_ID;
    private const string NODE_ID = 'nodeId';
    private const string OWNER_KEY = 'ownerIndex';
    private const string SHARD_KEY = 'shardKey';
    private const string USER_ID = 'userId';

    private const array ROUTE_DECLARATIONS = ['AGENT_SIGNALS', 'AGENT_ACTIONS', 'AGENT_COMMANDS', 'AGENT_HTTP_ROUTES'];

    /**
     * Signal metadata is [DTO, index field, node field], action metadata is [DTO],
     * and command metadata is [DTO, ordered address fields]. Omitted positions and
     * null mean the registry must publish no value for that position.
     * Each HTTP entry is [method, path].
     */
    private const array ROUTE_MAP = [
        AuthCodeAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_AUTH_CODE_SEND => [AuthCodeSendSignalData::class],
                HilosSignalConstants::HILOS_AUTH_CODE_MINTED => [AuthCodeMintedSignalData::class],
            ],
        ],
        AbstractSessionsLibraryAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_AUTH_SESSION_GRANT => [AuthSessionGrantSignalData::class],
                HilosSignalConstants::HILOS_AUTH_REGISTRATION_PROVEN => [AuthRegistrationProvenSignalData::class],
                HilosSignalConstants::HILOS_AUTH_REGISTRATION_LANDED => [AuthRegistrationLandedSignalData::class],
                HilosSignalConstants::HILOS_AUTH_RECOVERY_GRANTED => [AuthRecoveryGrantedSignalData::class],
                HilosSignalConstants::HILOS_AUTH_PASSWORD_CHANGED => [AuthPasswordChangedSignalData::class],
                HilosSignalConstants::HILOS_AUTH_REGISTRATION_CANCELED => [AuthRegistrationCanceledSignalData::class],
                HilosSignalConstants::HILOS_AUTH_REGISTRATION_WAIT_MOVED => [AuthRegistrationWaitMovedSignalData::class],
                HilosSignalConstants::HILOS_AUTH_RECOVERY_WAIT_MOVED => [AuthRecoveryWaitMovedSignalData::class],
                HilosSignalConstants::HILOS_SESSION_REBIND => [SessionRebindSignalData::class],
                HilosSignalConstants::HILOS_ACCOUNT_MERGE => [AccountMergeSignalData::class],
                HilosSignalConstants::HILOS_ACCOUNT_MERGE_CANCEL => [AccountMergeCancelSignalData::class],
                HilosSignalConstants::HILOS_ACCOUNT_OPERATION_ANSWER => [AccountOperationAnswerSignalData::class],
                HilosSignalConstants::HILOS_ACCOUNT_ADMIN_SET => [AccountAdminSetSignalData::class],
                HilosSignalConstants::HILOS_ACCOUNT_BLOCK_SET => [AccountBlockSetSignalData::class],
                HilosSignalConstants::HILOS_SESSION_TOAST_RAISE => [RaiseSessionToastSignalData::class],
                HilosSignalConstants::HILOS_IMPERSONATE_REQUEST => [ImpersonateRequestSignalData::class],
                HilosSignalConstants::HILOS_USER_SESSIONS_END_REQUEST => [UserSessionsEndRequestSignalData::class],
                HilosSignalConstants::HILOS_CODE_SEND_STEP => [CodeSendStepSignalData::class],
                HilosSignalConstants::HILOS_SESSION_CARRYOVER_HANDOVER => [DeferredSessionCarryoverHandoverSignalData::class],
                HilosSignalConstants::HILOS_OAUTH_TRIP_OPENED => [OAuthTripOpenedSignalData::class],
                HilosSignalConstants::HILOS_OAUTH_TRIP_ENDED => [OAuthTripEndedSignalData::class],
                HilosSignalConstants::HILOS_AGENTS_GONE => [AgentsGoneSignalData::class],
                HilosSignalConstants::HILOS_AUTH_REGISTRATION_WAIT_HELD => [AuthRegistrationWaitHeldSignalData::class],
                HilosSignalConstants::HILOS_AUTH_REGISTRATION_HOLD_MOVED => [AuthRegistrationHoldMovedSignalData::class],
                HilosSignalConstants::HILOS_AUTH_REGISTRATION_HOLD_EXPIRED => [AuthRegistrationHoldExpiredSignalData::class],
                HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_MISSED => [AuthSecondFactorMissedSignalData::class],
                HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_SETUP_PROVEN => [AuthSecondFactorSetupProvenSignalData::class],
                HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_OFF => [AuthSecondFactorOffSignalData::class],
                HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_TRUST_DAYS_APPLY => [AuthSecondFactorTrustDaysApplySignalData::class],
                HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_DISABLE_APPLY => [AuthSecondFactorDisableApplySignalData::class],
                HilosSignalConstants::HILOS_AUTH_IMPERSONATION_OFF_APPLY => [AuthImpersonationOffApplySignalData::class],
                HilosSignalConstants::HILOS_AUTH_OTHER_SESSIONS_END => [AuthOtherSessionsEndSignalData::class],
                HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_CANCEL => [AuthSecondFactorCancelSignalData::class],
                HilosSignalConstants::HILOS_ACCOUNT_BLOCK_CHANGED => [AccountBlockChangedSignalData::class],
                HilosSignalConstants::HILOS_PROFILE_FLOW_STEP => [ProfileFlowStepSignalData::class],
                HilosSignalConstants::HILOS_PROFILE_NAME_BEGIN => [ProfileNameBeginSignalData::class],
                HilosSignalConstants::HILOS_PROFILE_NAME_ADVANCE => [ProfileNameAdvanceSignalData::class],
                HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE => [UserSessionsRestateSignalData::class],
                HilosSignalConstants::HILOS_TAB_SESSIONS_RESTATE => [TabSessionsRestateSignalData::class],
                HilosSignalConstants::HILOS_USER_ADMIN_WRITE_DONE => [UserAdminWriteDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_ADMIN_COMMAND_DONE => [UserAdminCommandDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_ADMIN_CREATE_DONE => [UserAdminCreateDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_BLOCK_WRITE_DONE => [UserBlockWriteDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_STEP_UP_CREDIT_DONE => [UserStepUpCreditDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_BROWSER_TRUST_REVOKE_DONE => [UserBrowserTrustRevokeDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_BROWSER_TRUST_RENEW_DONE => [UserBrowserTrustRenewDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_TRUST_RESTRICT_DONE => [UserSecondFactorTrustRestrictDoneSignalData::class],
            ],
            'actions' => [
                HilosSignalConstants::HILOS_LOGOUT => [LogoutActionDTO::class],
                HilosSignalConstants::HILOS_SESSION_END => [SessionEndActionDTO::class],
                HilosSignalConstants::HILOS_SESSIONS_END_OTHERS => [SessionsEndOthersActionDTO::class],
                HilosSignalConstants::HILOS_BROWSER_ERASE => [BrowserEraseActionDTO::class],
                HilosSignalConstants::HILOS_DISMISS_SESSION_ACK => [DismissSessionAckActionDTO::class],
                HilosSignalConstants::HILOS_DISMISS_ACCOUNT_BLOCKED => [DismissAccountBlockedActionDTO::class],
                HilosSignalConstants::HILOS_IMPERSONATE_STOP => [ImpersonateStopActionDTO::class],
                HilosSignalConstants::HILOS_TOAST_DISMISS => [DismissSessionToastActionDTO::class],
                HilosSignalConstants::HILOS_TOAST_EXPIRED => [SessionToastExpiredActionDTO::class],
                HilosSignalConstants::HILOS_TOAST_READING => [SessionToastReadingActionDTO::class],
                HilosSignalConstants::HILOS_OAUTH_RESUME => [OAuthResumeActionDTO::class],
                HilosSignalConstants::HILOS_PROFILE_FLOW_CANCEL => [ProfileFlowCancelActionDTO::class],
                HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE => [GuestLanguageChoiceActionDTO::class],
            ],
            'commands' => [
                CliCommands::ADMIN_CREATE => [],
                CliCommands::ADMIN_GRANT => [],
                CliCommands::ADMIN_REVOKE => [],
                CliCommands::IMPERSONATE_START => [],
                CliCommands::IMPERSONATE_STOP => [],
                CliCommands::ACCOUNT_MERGE => [],
                CliCommands::ACCOUNT_TEST_FORCE_PURGE => [],
                CliCommands::SESSION_TEST_BIND => [],
                CliCommands::I18N_TEST_CONNECTION_COUNTRY => [],
            ],
        ],
        AbstractUsersLibraryAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_USERS_LIBRARY_ACCOUNT_OPERATION_STEP => [AccountOperationAskSignalData::class],
                HilosSignalConstants::HILOS_PROFILE_NAME_CONTINUE => [ProfileNameContinueSignalData::class],
                HilosSignalConstants::HILOS_AUTH_CODE_MINT => [AuthCodeMintSignalData::class],
                HilosSignalConstants::HILOS_AUTH_REGISTRATION_HOLD_RELEASE => [AuthRegistrationHoldReleaseSignalData::class],
                HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT => [ThrottleVerdictSignalData::class],
                HilosSignalConstants::HILOS_USER_THEME_PICK_ADOPT_DONE => [UserThemePickWriteDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_THEME_PICK_DONE => [UserThemePickWriteDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE_DONE => [UserTimeZoneWriteDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE => [UserLanguageWriteDoneSignalData::class],
                HilosSignalConstants::HILOS_OAUTH_LOGIN_READY => [OAuthLoginReadySignalData::class],
                HilosSignalConstants::HILOS_ACCOUNT_DELETION_SET => [AccountDeletionSetSignalData::class],
                HilosSignalConstants::HILOS_USER_ADMIN_RENAME => [AdminRenameSignalData::class],
                HilosSignalConstants::HILOS_USER_ADMIN_CREATE => [UserAdminCreateSignalData::class],
                HilosSignalConstants::HILOS_USER_RENAME_DONE => [UserRenameDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_PASSWORD_REHASH_DONE => [UserPasswordRehashDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_ADDRESS_VERIFY_DONE => [UserAddressVerifyDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_PASSKEY_USE_DONE => [UserPasskeyUseDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_PASSWORD_RESET_DONE => [UserPasswordResetDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_IDENTITY_ADD_DONE => [UserIdentityAddDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_PASSWORD_CHANGE_DONE => [UserPasswordChangeDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_EMAIL_CHANGE_DONE => [UserEmailChangeDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_IDENTITY_UNLINK_DONE => [UserIdentityUnlinkDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_PROVE_DONE => [UserSecondFactorProveDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_ENROLL_CONFIRM_DONE => [UserSecondFactorEnrollConfirmDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_REMOVE_DONE => [UserSecondFactorRemoveDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_CANCEL_DONE => [UserSecondFactorResetCancelDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_WAIT_WRITE_DONE => [UserSecondFactorWaitWriteDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_ENROLL_START_DONE => [UserSecondFactorEnrollStartDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_CODES_ISSUE_DONE => [UserSecondFactorCodesIssueDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_REQUEST_DONE => [UserSecondFactorResetRequestDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_DUE_DONE => [UserSecondFactorResetDueDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_REMIND_DONE => [UserSecondFactorResetRemindDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_UNLOCK_DONE => [UserSecondFactorUnlockDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET_DONE => [UserLegalHoldForgetDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_STEP_UP_RECORD_DONE => [UserStepUpRecordDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_ACCOUNT_DELETION_CANCEL_DONE => [UserAccountDeletionCancelDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_PHOTO_PUT_DONE => [UserPhotoPutDoneSignalData::class],
                HilosSignalConstants::HILOS_USER_PHOTO_REMOVE_DONE => [UserPhotoRemoveDoneSignalData::class],
                HilosSignalConstants::HILOS_PROFILE_PHOTO_PUBLISHED => [FilesPublishedSignalData::class],
            ],
            'actions' => [
                HilosSignalConstants::HILOS_DETECT_IDENTIFIER => [DetectIdentifierActionDTO::class],
                HilosSignalConstants::HILOS_THEME_ADOPT => [ThemeAdoptActionDTO::class],
                HilosSignalConstants::HILOS_THEME_PICK => [ThemePickActionDTO::class],
                HilosSignalConstants::HILOS_TIME_ZONE_PICK => [TimeZonePickActionDTO::class],
                HilosSignalConstants::HILOS_LANGUAGE_CHOICE => [LanguageChoiceActionDTO::class],
                HilosSignalConstants::HILOS_LEGAL_CONSENT => [LegalConsentActionDTO::class],
                HilosSignalConstants::HILOS_LEGAL_RECONSENT => [LegalReconsentActionDTO::class],
                HilosSignalConstants::HILOS_LEGAL_ACCEPT => [LegalAcceptActionDTO::class],
                HilosSignalConstants::HILOS_LEGAL_RECONSENT_PREVIEW => [LegalReconsentPreviewActionDTO::class],
                HilosSignalConstants::HILOS_LOGIN => [LoginActionDTO::class],
                HilosSignalConstants::HILOS_REGISTER => [RegisterActionDTO::class],
                HilosSignalConstants::HILOS_REQUEST_PASSWORD_RESET => [RequestPasswordResetActionDTO::class],
                HilosSignalConstants::HILOS_CONFIRM_PASSWORD_RESET => [ConfirmPasswordResetActionDTO::class],
                HilosSignalConstants::HILOS_COMPLETE_PASSWORD_RESET => [CompletePasswordResetActionDTO::class],
                HilosSignalConstants::HILOS_REQUEST_REGISTER_CONFIRM => [RequestRegisterConfirmActionDTO::class],
                HilosSignalConstants::HILOS_CONFIRM_REGISTER => [ConfirmRegisterActionDTO::class],
                HilosSignalConstants::HILOS_COMPLETE_REGISTRATION => [CompleteRegistrationActionDTO::class],
                HilosSignalConstants::HILOS_COMPLETE_REGISTRATION_PASSWORDLESS => [CompleteRegistrationPasswordlessActionDTO::class],
                HilosSignalConstants::HILOS_COMPLETE_REGISTRATION_PASSKEY => [CompleteRegistrationPasskeyActionDTO::class],
                HilosSignalConstants::HILOS_CANCEL_REGISTRATION => [CancelRegistrationActionDTO::class],
                HilosSignalConstants::HILOS_REQUEST_PHONE_CODE => [RequestPhoneCodeActionDTO::class],
                HilosSignalConstants::HILOS_CONFIRM_PHONE_CODE => [ConfirmPhoneCodeActionDTO::class],
                HilosSignalConstants::HILOS_REQUEST_MAGIC_LINK => [RequestMagicLinkActionDTO::class],
                HilosSignalConstants::HILOS_CONFIRM_MAGIC_LINK => [ConfirmMagicLinkActionDTO::class],
                HilosSignalConstants::HILOS_CONFIRM_MAGIC_LINK_CODE => [ConfirmMagicLinkCodeActionDTO::class],
                HilosSignalConstants::HILOS_OAUTH_START => [OAuthStartActionDTO::class],
                HilosSignalConstants::HILOS_OAUTH_CALLBACK => [OAuthCallbackActionDTO::class],
                HilosSignalConstants::HILOS_OAUTH_RETURN_TARGET => [OAuthReturnTargetActionDTO::class],
                HilosSignalConstants::HILOS_LINK_OAUTH_AFTER_REAUTH => [LinkOAuthAfterReauthActionDTO::class],
                HilosSignalConstants::HILOS_OAUTH_CREATE_ACCOUNT => [OAuthCreateAccountActionDTO::class],
                HilosSignalConstants::HILOS_PASSKEY_REGISTER_OPTIONS => [PasskeyRegisterOptionsActionDTO::class],
                HilosSignalConstants::HILOS_PASSKEY_REGISTER_CONFIRM => [PasskeyRegisterConfirmActionDTO::class],
                HilosSignalConstants::HILOS_REGISTRATION_PASSKEY_OPTIONS => [RegistrationPasskeyOptionsActionDTO::class],
                HilosSignalConstants::HILOS_PASSKEY_DISCOVERABLE_LOGIN_OPTIONS => [PasskeyDiscoverableLoginOptionsActionDTO::class],
                HilosSignalConstants::HILOS_PASSKEY_LOGIN_CONFIRM => [PasskeyLoginConfirmActionDTO::class],
                HilosSignalConstants::HILOS_CONFIRM_SECOND_FACTOR => [ConfirmSecondFactorActionDTO::class],
                HilosSignalConstants::HILOS_CANCEL_SECOND_FACTOR => [CancelSecondFactorActionDTO::class],
                HilosSignalConstants::HILOS_SECOND_FACTOR_SETUP_START => [SecondFactorSetupStartActionDTO::class],
                HilosSignalConstants::HILOS_SECOND_FACTOR_SETUP_CONFIRM => [SecondFactorSetupConfirmActionDTO::class],
                HilosSignalConstants::HILOS_SECOND_FACTOR_SETUP_FINISH => [SecondFactorSetupFinishActionDTO::class],
                HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_REQUEST => [SecondFactorResetRequestActionDTO::class],
                HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_CANCEL_LINK => [SecondFactorResetCancelLinkActionDTO::class],
                HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START => [ProfileSecondFactorEnrollStartActionDTO::class],
                HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_CONFIRM => [ProfileSecondFactorEnrollConfirmActionDTO::class],
                HilosSignalConstants::PROFILE_SECOND_FACTOR_REMOVE => [ProfileSecondFactorRemoveActionDTO::class],
                HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_SHOW => [ProfileSecondFactorCodesShowActionDTO::class],
                HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_RENEW => [ProfileSecondFactorCodesRenewActionDTO::class],
                HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_WAIT_SET => [ProfileSecondFactorResetWaitSetActionDTO::class],
                HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST => [ProfileSecondFactorResetRequestActionDTO::class],
                HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_CANCEL => [ProfileSecondFactorResetCancelActionDTO::class],
                HilosSignalConstants::HILOS_STEP_UP_START => [StepUpStartActionDTO::class],
                HilosSignalConstants::HILOS_STEP_UP_CONFIRM => [StepUpConfirmActionDTO::class],
                HilosSignalConstants::PROFILE_SET_PASSWORD => [ProfileSetPasswordActionDTO::class],
                HilosSignalConstants::PROFILE_UNLINK_IDENTITY => [ProfileUnlinkIdentityActionDTO::class],
                HilosSignalConstants::PROFILE_ADD_SMS_REQUEST => [ProfileAddSmsRequestActionDTO::class],
                HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM => [ProfileAddSmsConfirmActionDTO::class],
                HilosSignalConstants::PROFILE_ADD_PASSWORD_REQUEST => [ProfileAddPasswordRequestActionDTO::class],
                HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM => [ProfileAddPasswordConfirmActionDTO::class],
                HilosSignalConstants::PROFILE_CHANGE_EMAIL_CURRENT_REQUEST => [ProfileEmailChangeCurrentRequestActionDTO::class],
                HilosSignalConstants::PROFILE_CHANGE_EMAIL_CURRENT_CONFIRM => [ProfileEmailChangeCurrentConfirmActionDTO::class],
                HilosSignalConstants::PROFILE_CHANGE_EMAIL_NEW_REQUEST => [ProfileEmailChangeNewRequestActionDTO::class],
                HilosSignalConstants::PROFILE_CHANGE_EMAIL_NEW_CONFIRM => [ProfileEmailChangeNewConfirmActionDTO::class],
                HilosSignalConstants::PROFILE_NAME_SET => [ProfileNameSetActionDTO::class],
                HilosSignalConstants::PROFILE_PHOTO_SET => [ProfilePhotoSetActionDTO::class],
                HilosSignalConstants::PROFILE_PHOTO_REMOVE => [ProfilePhotoRemoveActionDTO::class],
                HilosSignalConstants::PROFILE_CHANGE_PASSWORD_OPEN => [ProfileChangePasswordOpenActionDTO::class],
                HilosSignalConstants::PROFILE_CHANGE_PASSWORD_CODE_REQUEST => [ProfileChangePasswordCodeRequestActionDTO::class],
                HilosSignalConstants::PROFILE_CHANGE_PASSWORD_CODE_CONFIRM => [ProfileChangePasswordCodeConfirmActionDTO::class],
                HilosSignalConstants::PROFILE_CHANGE_PASSWORD => [ProfileChangePasswordActionDTO::class],
                HilosSignalConstants::HILOS_ACCOUNT_DELETION_OPEN => [AccountDeletionOpenActionDTO::class],
                HilosSignalConstants::HILOS_ACCOUNT_DELETION_CODE => [AccountDeletionCodeActionDTO::class],
                HilosSignalConstants::HILOS_ACCOUNT_DELETION_START => [AccountDeletionStartActionDTO::class],
                HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL => [AccountDeletionCancelActionDTO::class],
            ],
            'commands' => [
                CliCommands::LEGAL_TEST_HOLD => [],
                CliCommands::VERIFICATION_TEST_SWEEP => [],
                CliCommands::VERIFICATION_TEST_END_PAUSE => [],
                CliCommands::SECOND_FACTOR_UNLOCK => [],
                CliCommands::USER_TEST_CREATE => [],
            ],
        ],
        AbstractOAuthAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_OAUTH_IDENTITY_ADD_DONE => [UserIdentityAddDoneSignalData::class],
                HilosSignalConstants::HILOS_OAUTH_AGENTS_GONE => [AgentsGoneSignalData::class],
                HilosSignalConstants::HILOS_OAUTH_PENDING => [OAuthPendingLoginSignalData::class],
            ],
        ],
        AuthThrottleAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_AUTH_THROTTLE_CHECK => [ThrottleCheckSignalData::class],
                HilosSignalConstants::HILOS_AUTH_THROTTLE_SUCCEEDED => [ThrottleSuccessSignalData::class],
            ],
            'commands' => [
                CliCommands::THROTTLE_TEST_RESET => [],
            ],
        ],
        BackupAgent::class => [
            'signals' => [
                HilosSignalConstants::BACKUP_AGENT_CREATE => [BackupCreateSignalData::class],
                HilosSignalConstants::BACKUP_AGENT_DELETE => [BackupDeleteSignalData::class],
                HilosSignalConstants::BACKUP_AGENT_SET_KEEP => [BackupSetKeepSignalData::class],
                HilosSignalConstants::BACKUP_AGENT_RESTORE => [BackupRestoreSignalData::class],
                HilosSignalConstants::BACKUP_AGENT_VISIT_CHECK => [BackupVisitCheckSignalData::class],
                HilosSignalConstants::MAINTENANCE_AGENT_RESTORE_CONTROL => [MaintenanceRestoreControlSignalData::class],
                HilosSignalConstants::BACKUP_AGENT_SESSIONS_CARRIED => [DeferredSessionsCarriedSignalData::class],
                HilosSignalConstants::BACKUP_AGENT_NOTICES_SENT => [DeferredNoticesSentSignalData::class],
                HilosSignalConstants::BACKUP_AGENT_JOURNAL_SNAPSHOT_PREPARED => [BackupJournalSnapshotPreparedSignalData::class],
            ],
            'commands' => [
                CliCommands::BACKUP_TEST_AGE => [],
                BackupConstants::PRUNE_COMMAND => [],
                BackupConstants::SHIP_COMMAND => [],
                BackupConstants::RUN_SCHEDULE_COMMAND => [],
                BackupConstants::RESTORE_REQUEST_COMMAND => [],
                BackupConstants::RESTORE_STATUS_COMMAND => [],
                CliCommands::PROTECTED_MODE_PASS => [],
                CliCommands::PROTECTED_MODE_OPEN => [],
                CliCommands::PROTECTED_MODE_CLOSE => [],
                CliCommands::BACKUP_TEST_FREEZE_ENTER => [],
                CliCommands::BACKUP_TEST_FREEZE_LEAVE => [],
                CliCommands::BACKUP_TEST_FREEZE_OPEN => [],
            ],
        ],
        AddresseeProbeAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_PROBE_PING => [ProbePingSignalData::class, ProbePingSignalData::index],
            ],
        ],
        DbProbeAgent::class => [
            'commands' => [
                CliCommands::CLUSTER_TEST_DB_WRITE => [],
                CliCommands::CLUSTER_TEST_DB_READ => [],
                CliCommands::CLUSTER_TEST_DB_SESSION => [],
                CliCommands::CLUSTER_TEST_DB_QUERY => [],
            ],
        ],
        RtSetProbeAgent::class => [
            'commands' => [
                CliCommands::CLUSTER_TEST_RT_WRITE => [],
                CliCommands::CLUSTER_TEST_RT_DELETE => [],
            ],
        ],
        SenderProbeAgent::class => [
            'commands' => [
                CliCommands::CLUSTER_TEST_SIGNAL_SEND => [],
            ],
        ],
        ContactsLibraryAgent::class => [
            'signals' => [
                HilosSignalConstants::CONTACTS_BLOCK_ADD => [ContactsBlockAddSignalData::class],
                HilosSignalConstants::CONTACTS_BLOCK_DELETE => [ContactsBlockDeleteSignalData::class],
                HilosSignalConstants::CONTACTS_BLOCK_MOVE => [ContactsBlockMoveSignalData::class],
                HilosSignalConstants::CONTACTS_BLOCK_UPDATE => [ContactsBlockUpdateSignalData::class],
                HilosSignalConstants::CONTACTS_CONTACT_ADD => [ContactsContactAddSignalData::class],
                HilosSignalConstants::CONTACTS_CONTACT_DELETE => [ContactsContactDeleteSignalData::class],
                HilosSignalConstants::CONTACTS_CONTACT_MOVE => [ContactsContactMoveSignalData::class],
                HilosSignalConstants::CONTACTS_CONTACT_UPDATE => [ContactsContactUpdateSignalData::class],
                HilosSignalConstants::CONTACTS_CONTACT_VISIBILITY_SET => [ContactsContactVisibilitySetSignalData::class],
            ],
            'actions' => [],
            'commands' => [
                CliCommands::CONTACTS_TEST_BLOCK_CREATE => [ContactsTestBlockCreateCommandData::class],
                CliCommands::CONTACTS_TEST_BLOCK_CLEAR => [ContactsTestBlockClearCommandData::class, [self::CONTACT_ID]],
                CliCommands::CONTACTS_TEST_CONTACT_CREATE => [ContactsTestContactCreateCommandData::class, [self::CONTACT_BLOCK_ID]],
                CliCommands::CONTACTS_TEST_CONTACT_CLEAR => [ContactsTestContactClearCommandData::class, [self::CONTACT_ID]],
            ],
        ],
        AbstractHilosAnalyticsAgent::class => [
            'commands' => [
                AnalyticsCommandConstants::TEST_BROWSER_SESSION => [],
                CliCommands::ANALYTICS_TEST_BROWSER_ENTRY => [AnalyticsBrowserEntryCommandData::class],
                CliCommands::ANALYTICS_TEST_SESSIONLESS_REQUEST => [AnalyticsSessionlessRequestCommandData::class],
                CliCommands::ANALYTICS_TEST_SETTING_CHANGES => [AnalyticsSettingChangesCommandData::class],
                AnalyticsCommandConstants::TEST_VISIT => [AnalyticsVisitCommandData::class],
            ],
        ],
        AbstractHilosChangeLogAgent::class => [
            'signals' => [
                HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_FIRED => [CustomTriggerFiredSignalData::class],
            ],
            'commands' => [
                CliCommands::CHANGE_LOG_TEST_AGE => [ChangeLogAgeCommandData::class],
            ],
        ],
        AbstractHilosChangeLogArchiverAgent::class => [
            'signals' => [
                HilosSignalConstants::CHANGE_LOG_ARCHIVER_PREPARE_BACKUP => [ChangeLogArchiverPrepareBackupSignalData::class],
                HilosSignalConstants::CHANGE_LOG_ARCHIVER_RETURN_MONTH => [ChangeLogArchiverReturnMonthSignalData::class],
                HilosSignalConstants::CHANGE_LOG_ARCHIVER_SEND_BACK_MONTH => [ChangeLogArchiverSendBackMonthSignalData::class],
            ],
            'commands' => [
                CliCommands::CHANGE_LOG_TEST_BATCHES => [],
                CliCommands::CHANGE_LOG_TEST_FORGET => [ChangeLogForgetCommandData::class],
            ],
        ],
        AbstractHilosDaemonAgent::class => [
            'signals' => [
                HilosSignalConstants::DAEMON_CLUSTER_PICTURE_PORTION => [DaemonClusterPicturePortionSignalData::class],
            ],
        ],
        AbstractHilosIndexAgent::class => [
            'signals' => [
                HilosSignalConstants::MAINTENANCE_AGENT_ENABLE => [ManualMaintenanceEnableSignalData::class],
                HilosSignalConstants::MAINTENANCE_AGENT_DISABLE => [ManualMaintenanceDisableSignalData::class],
                HilosSignalConstants::MAINTENANCE_AGENT_PASS => [ManualMaintenancePassSignalData::class],
                HilosSignalConstants::INTEGRATIONS_ENV_PORTION => [IntegrationsEnvPortionSignalData::class],
            ],
            'commands' => [
                CliCommands::COMMAND_TEST_ECHO => [],
                CliCommands::OAUTH_PROVIDER_TEST_SNAPSHOT => [],
                CliCommands::OAUTH_PROVIDER_TEST_RESTORE => [],
                CliCommands::PROTECTED_MODE_TEST_ENTER => [],
                CliCommands::PROTECTED_MODE_TEST_LEAVE => [],
                CliCommands::PROTECTED_MODE_TEST_OPEN => [],
                CliCommands::PROTECTED_MODE_TEST_PASS => [],
                CliCommands::PROTECTED_MODE_TEST_CLOSE => [],
                CliCommands::MAINTENANCE_ENABLE => [],
                CliCommands::MAINTENANCE_DISABLE => [],
                CliCommands::MAINTENANCE_PASS => [],
            ],
        ],
        AbstractHilosLegalAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_LEGAL_ACCOUNT_OPERATION_STEP => [AccountOperationAskSignalData::class],
            ],
            'http' => [
                [HttpConstants::METHOD_GET, LegalAcceptancesExportHttp::DOWNLOAD_PATH],
            ],
        ],
        AbstractHilosLogsAgent::class => [
            'signals' => [
                HilosSignalConstants::LOGS_CLUSTER_INDEX_PORTION => [ClusterLogIndexPortionSignalData::class],
            ],
        ],
        DaemonCollectorAgent::class => [
            'signals' => [
                HilosSignalConstants::DAEMON_NODE_PICTURE_REPORT => [DaemonNodePictureSignalData::class],
                HilosSignalConstants::DAEMON_PICTURE_WATCH => [DaemonPictureWatchSignalData::class],
                HilosSignalConstants::STATUS_DAEMON_PICTURE_WATCH => [DaemonPictureWatchSignalData::class],
                HilosSignalConstants::INTEGRATIONS_ENV_WATCH => [DaemonPictureWatchSignalData::class],
            ],
        ],
        DaemonNodeAgent::class => [
            'signals' => [
                HilosSignalConstants::DAEMON_MASTER_PROCESS_ROSTER => [DaemonMasterProcessRosterSignalData::class],
                HilosSignalConstants::DAEMON_MASTER_CRON => [DaemonMasterCronSignalData::class],
                HilosSignalConstants::DAEMON_MASTER_STANDING => [DaemonMasterStandingSignalData::class],
                HilosSignalConstants::DAEMON_MASTER_HTTP => [DaemonMasterHttpSignalData::class],
                HilosSignalConstants::DAEMON_MASTER_MEASUREMENTS => [DaemonMasterMeasurementsSignalData::class],
                HilosSignalConstants::DAEMON_AGENT_CRON => [DaemonAgentCronSignalData::class],
                HilosSignalConstants::DAEMON_MASTER_REPORT_NOW => [DaemonMasterReportNowSignalData::class],
            ],
        ],
        AnalyticsJournalAgent::class => [
            'signals' => [
                HilosSignalConstants::ANALYTICS_JOURNAL_APPEND => [AnalyticsJournalAppendSignalData::class],
                HilosSignalConstants::ANALYTICS_JOURNAL_READ => [AnalyticsJournalReadSignalData::class, null, self::NODE_ID],
                HilosSignalConstants::ANALYTICS_JOURNAL_LOADED => [AnalyticsJournalLoadedSignalData::class, null, self::NODE_ID],
            ],
            'commands' => [
                CliCommands::ANALYTICS_TEST_ROTATE => [],
            ],
        ],
        AnalyticsWriterAgent::class => [
            'signals' => [
                HilosSignalConstants::ANALYTICS_JOURNAL_PORTION => [AnalyticsJournalPortionSignalData::class],
                HilosSignalConstants::ANALYTICS_JOURNAL_READY => [AnalyticsJournalReadySignalData::class],
                HilosSignalConstants::ANALYTICS_JOURNAL_PROGRESS => [AnalyticsJournalProgressSignalData::class],
            ],
        ],
        AnalyticsVisitsAgent::class => [
            'signals' => [
                HilosSignalConstants::ANALYTICS_VISITS_CHANGED => [AnalyticsVisitsChangedSignalData::class],
                HilosSignalConstants::ANALYTICS_VISITS_RESTORE_CHECKED => [AnalyticsVisitsRestoreCheckedSignalData::class],
            ],
        ],
        AbstractDataExportAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_DATA_EXPORT_ACCOUNT_OPERATION_STEP => [AccountOperationAskSignalData::class],
            ],
            'actions' => [
                HilosSignalConstants::HILOS_DATA_EXPORT_ORDER => [DataExportOrderActionDTO::class],
            ],
            'http' => [
                [HttpConstants::METHOD_GET, DataExportHttp::DOWNLOAD_PATH],
            ],
        ],
        SettingsLibraryAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_SETTING_WRITE => [SettingWriteSignalData::class],
                HilosSignalConstants::HILOS_SETTING_RESET => [SettingResetSignalData::class],
                HilosSignalConstants::HILOS_SETTING_DELETE => [SettingDeleteSignalData::class],
                HilosSignalConstants::HILOS_SETTING_PRESET_APPLY => [SettingPresetApplySignalData::class],
                HilosSignalConstants::HILOS_SETTING_COMMAND_DONE => [HandoverAnswerSignalData::class],
            ],
            'commands' => [
                CliCommands::SETTINGS_SET => [null, [SettingsCommandConstants::FIELD_KEY]],
                CliCommands::SETTINGS_RESET => [null, [SettingsCommandConstants::FIELD_KEY]],
                CliCommands::SETTINGS_TEST_WRITE => [],
                CliCommands::SETTINGS_TEST_SNAPSHOT => [null, [SettingsCommandConstants::FIELD_KEY]],
                CliCommands::SETTINGS_TEST_RESTORE => [],
            ],
        ],
        ImagesAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_IMAGE_RENDER => [ImageRenderSignalData::class],
            ],
        ],
        AbstractFilesLibraryAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_FILE_BIND => [FileBindSignalData::class],
                HilosSignalConstants::HILOS_FILE_REMOVE => [FileRemoveSignalData::class],
                HilosSignalConstants::HILOS_FILE_PUBLISH => [FilePublishSignalData::class],
                HilosSignalConstants::HILOS_IMAGE_RENDERED => [ImageRenderedSignalData::class],
            ],
            'http' => [
                [HttpConstants::METHOD_GET, HilosFiles::DOWNLOAD_PATH],
            ],
        ],
        AbstractSiteMcpAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_SITE_MCP_REPLY => [McpOperationReplySignalData::class],
            ],
            'http' => [
                [HttpConstants::METHOD_POST, SiteMcpHttp::PATH],
            ],
        ],
        UploadsAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_UPLOAD_PUBLISH => [UploadPublishSignalData::class],
                HilosSignalConstants::HILOS_UPLOAD_HOLD_SETTLE => [UploadHoldSettleSignalData::class],
                HilosSignalConstants::HILOS_UPLOAD_OWNER_CHECK => [UploadOwnerCheckSignalData::class],
            ],
            'actions' => [
                HilosSignalConstants::HILOS_UPLOAD_INIT => [UploadInitActionDTO::class],
                HilosSignalConstants::HILOS_UPLOAD_CANCEL => [UploadCancelActionDTO::class],
            ],
        ],
        I18nLibraryAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_TRANSLATED_GROUP_REFRESH => [TranslatedGroupRefreshSignalData::class],
            ],
            'commands' => [
                CliCommands::I18N_TEST_LANGUAGE_CREATE => [],
                CliCommands::I18N_TEST_COUNTRY_CREATE => [],
                CliCommands::I18N_TEST_LOCALE_CREATE => [],
                CliCommands::I18N_TEST_LANGUAGE_CLEAR => [],
                CliCommands::I18N_TEST_COUNTRY_CLEAR => [],
                CliCommands::I18N_TEST_LOCALE_CLEAR => [],
                CliCommands::I18N_TEST_LANGUAGE_ON => [],
                CliCommands::I18N_TEST_LANGUAGE_OFF => [],
                CliCommands::I18N_TEST_LANGUAGE_DELETE => [],
                CliCommands::I18N_TEST_LOCALE_DELETE => [],
                CliCommands::I18N_TEST_LOCALE_ON => [],
                CliCommands::I18N_TEST_COUNTRY_OFF => [],
                CliCommands::I18N_TEST_COUNTRY_ON => [],
                CliCommands::I18N_TEST_COUNTRY_SET => [],
                CliCommands::I18N_TEST_LANGUAGE_NAMES_SEED => [],
                CliCommands::I18N_TEST_LANGUAGE_NAMES_CLEAR => [],
                CliCommands::I18N_TEST_COUNTRY_NAMES_SEED => [],
                CliCommands::I18N_TEST_COUNTRY_NAMES_CLEAR => [],
                CliCommands::I18N_TEST_EXAMPLE_INSTALL => [],
                CliCommands::I18N_TEST_EXAMPLE_CLEAR => [],
            ],
        ],
        I18nCatalogUpdateAgent::class => [
            'commands' => [
                CliCommands::I18N_TEST_CATALOG_DUE => [],
            ],
        ],
        LogAggregatorAgent::class => [
            'signals' => [
                HilosSignalConstants::LOGS_NODE_INDEX_REPORT => [NodeLogIndexSignalData::class],
                HilosSignalConstants::LOGS_INDEX_WATCH => [LogsIndexWatchSignalData::class],
            ],
        ],
        LogStoreAgent::class => [
            'signals' => [
                HilosSignalConstants::LOGS_AGENT_READ_LINES => [LogsReadLinesSignalData::class, null, self::NODE_ID],
                HilosSignalConstants::LOGS_AGENT_FOLLOW_START => [LogsFollowStartSignalData::class, null, self::NODE_ID],
                HilosSignalConstants::LOGS_AGENT_FOLLOW_STOP => [LogsFollowStopSignalData::class, null, self::NODE_ID],
                HilosSignalConstants::LOGS_AGENT_TAKEOUT_CONFIRM => [LogsTakeoutConfirmSignalData::class, null, self::NODE_ID],
                HilosSignalConstants::LOGS_AGENT_TAKEOUT_UNDO => [LogsTakeoutUndoSignalData::class, null, self::NODE_ID],
            ],
            'commands' => [
                CliCommands::LOG_TEST_APPEND => [],
                CliCommands::LOGS_TEST_ROTATE => [],
                CliCommands::LOGS_TEST_WALK => [],
            ],
        ],
        MailDeliveryChannelAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_MAIL_ACCOUNT_OPERATION_STEP => [AccountOperationAskSignalData::class, self::OWNER_KEY],
                HilosSignalConstants::HILOS_MAIL_DELIVER => [NotificationDeliverSignalData::class, self::SHARD_KEY],
                HilosSignalConstants::HILOS_MAIL_SEND => [MailSendSignalData::class, MailSendSignalData::shardKey],
                HilosSignalConstants::HILOS_MAIL_DELIVERY_RETRY => [NotificationDeliveryRetrySignalData::class, self::SHARD_KEY],
            ],
        ],
        ModerationRulesLibraryAgent::class => [
            'signals' => [
                HilosSignalConstants::MODERATION_RULE_ADD => [ModerationRuleAddSignalData::class],
                HilosSignalConstants::MODERATION_RULE_DELETE => [ModerationRuleDeleteSignalData::class],
                HilosSignalConstants::MODERATION_RULE_UPDATE => [ModerationRuleUpdateSignalData::class],
            ],
        ],
        ModerationAgent::class => [
            'commands' => [
                ModerationCommandConstants::TEST_OBSERVE => [ModerationObserveCommandData::class],
            ],
        ],
        AbstractNotificationsLibraryAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_NOTIFICATION_EMIT => [NotificationEmitSignalData::class],
                HilosSignalConstants::HILOS_DELIVERY_RETRY => [DeliveryRetrySignalData::class],
                HilosSignalConstants::HILOS_NOTIFICATION_HANDOVER => [DeferredNotificationHandoverSignalData::class],
                HilosSignalConstants::HILOS_USER_NOTIFICATION_WRITE_DONE => [HandoverAnswerSignalData::class],
                HilosSignalConstants::HILOS_USER_PUSH_RELEASE_DONE => [UserPushReleaseDoneSignalData::class],
            ],
            'actions' => [
                NotificationAction::MARK_READ => [NotificationMarkReadPayloadDTO::class],
                NotificationAction::MARK_ALL_READ => [NotificationMarkAllReadPayloadDTO::class],
                NotificationPreferenceAction::CHANNEL_SET => [NotificationChannelPreferenceActionDTO::class],
                PushSubscriptionAction::SUBSCRIBE => [PushSubscribeActionDTO::class],
                PushSubscriptionAction::UNSUBSCRIBE => [PushUnsubscribeActionDTO::class],
                PushSubscriptionAction::REMOVE => [PushRemoveActionDTO::class],
            ],
            'commands' => [
                CliCommands::NOTIFICATION_TEST_EMIT => [],
                CliCommands::NOTIFICATION_TEST_INSPECT => [],
                CliCommands::NOTIFICATION_TEST_CLEANUP => [],
            ],
        ],
        PushDeliveryChannelAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_PUSH_ACCOUNT_OPERATION_STEP => [AccountOperationAskSignalData::class, self::OWNER_KEY],
                HilosSignalConstants::HILOS_PUSH_DELIVER => [NotificationDeliverSignalData::class, self::SHARD_KEY],
                HilosSignalConstants::HILOS_PUSH_DELIVERY_RETRY => [NotificationDeliveryRetrySignalData::class, self::SHARD_KEY],
            ],
        ],
        SmsDeliveryChannelAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_SMS_ACCOUNT_OPERATION_STEP => [AccountOperationAskSignalData::class, self::OWNER_KEY],
                HilosSignalConstants::HILOS_SMS_DELIVER => [NotificationDeliverSignalData::class, self::SHARD_KEY],
                HilosSignalConstants::HILOS_SMS_SEND => [SmsSendSignalData::class, SmsSendSignalData::shardKey],
                HilosSignalConstants::HILOS_SMS_DELIVERY_RETRY => [NotificationDeliveryRetrySignalData::class, self::SHARD_KEY],
            ],
        ],
        SmsRawSendAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_SMS_SEND => [SmsSendSignalData::class, SmsSendSignalData::shardKey],
            ],
        ],
        StatusAgent::class => [
            'signals' => [
                HilosSignalConstants::STATUS_DAEMON_PICTURE_PORTION => [DaemonClusterPicturePortionSignalData::class],
                HilosSignalConstants::STATUS_CANCEL_PUBLICATION => [StatusCancelPublicationSignalData::class],
                HilosSignalConstants::STATUS_PUBLISH_NOW => [StatusPublishNowSignalData::class],
                HilosSignalConstants::STATUS_ADD_UPDATE => [StatusAddUpdateSignalData::class],
                HilosSignalConstants::STATUS_REMOVE_SUBSCRIBER => [StatusRemoveSubscriberSignalData::class],
                HilosSignalConstants::STATUS_SCHEDULE_WORK => [StatusScheduleWorkSignalData::class],
                HilosSignalConstants::STATUS_CHANGE_WORK => [StatusChangeWorkSignalData::class],
                HilosSignalConstants::STATUS_CANCEL_WORK => [StatusCancelWorkSignalData::class],
                HilosSignalConstants::STATUS_THROTTLE_VERDICT => [ThrottleVerdictSignalData::class],
            ],
            'actions' => [
                HilosSignalConstants::STATUS_SUBSCRIBE => [StatusSubscribeActionDTO::class],
                HilosSignalConstants::STATUS_SUBSCRIPTION_CONFIRM => [StatusConfirmSubscriptionActionDTO::class],
                HilosSignalConstants::STATUS_UNSUBSCRIBE_PREVIEW => [StatusUnsubscribePreviewActionDTO::class],
                HilosSignalConstants::STATUS_UNSUBSCRIBE => [StatusUnsubscribeActionDTO::class],
            ],
            'commands' => [
                CliCommands::STATUS_TEST_HEARTBEAT_STALE => [],
                CliCommands::STATUS_TEST_HEARTBEAT_NOW => [],
                CliCommands::STATUS_TEST_WORK_START => [],
                CliCommands::STATUS_TEST_SILENCE_REMOVE => [],
            ],
        ],
        AbstractUserAgent::class => [
            'signals' => [
                HilosSignalConstants::HILOS_USER_ACCOUNT_OPERATION_STEP => [AccountOperationAskSignalData::class, self::OWNER_KEY],
                HilosSignalConstants::HILOS_USER_ACCOUNT_MERGE_HANDOVER => [AccountMergeHandoverSignalData::class, self::OWNER_KEY],
                HilosSignalConstants::HILOS_USER_ACCOUNT_MERGE_PERSONAL_HANDOVER => [AccountMergePersonalHandoverSignalData::class, self::OWNER_KEY],
                HilosSignalConstants::HILOS_USER_RENAME => [UserRenameSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_ADMIN_WRITE => [UserAdminWriteSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_ADMIN_COMMAND => [UserAdminCommandSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_BLOCK_WRITE => [UserBlockWriteSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_THEME_PICK_WRITE => [UserThemePickWriteSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE => [UserTimeZoneWriteSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE => [UserLanguageWriteSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_LAST_BROWSER_TIME_ZONE_WRITE => [UserLastBrowserTimeZoneWriteSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_IDENTITY_PROVIDER_NAME_WRITE => [UserIdentityProviderNameWriteSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_PASSWORD_REHASH => [UserPasswordRehashSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_ADDRESS_VERIFY => [UserAddressVerifySignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_PASSKEY_USE => [UserPasskeyUseSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_PASSWORD_RESET => [UserPasswordResetSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_IDENTITY_ADD => [UserIdentityAddSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_PASSWORD_CHANGE => [UserPasswordChangeSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_EMAIL_CHANGE => [UserEmailChangeSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_IDENTITY_UNLINK => [UserIdentityUnlinkSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_PROVE => [UserSecondFactorProveSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_ENROLL_CONFIRM => [UserSecondFactorEnrollConfirmSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_REMOVE => [UserSecondFactorRemoveSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_CANCEL => [UserSecondFactorResetCancelSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_WAIT_WRITE => [UserSecondFactorWaitWriteSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_ENROLL_START => [UserSecondFactorEnrollStartSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_CODES_ISSUE => [UserSecondFactorCodesIssueSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_REQUEST => [UserSecondFactorResetRequestSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_DUE => [UserSecondFactorResetDueSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_REMIND => [UserSecondFactorResetRemindSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_UNLOCK => [UserSecondFactorUnlockSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET => [UserLegalHoldForgetSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_STEP_UP_RECORD => [UserStepUpRecordSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_STEP_UP_CREDIT => [UserStepUpCreditSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_BROWSER_TRUST_REVOKE => [UserBrowserTrustRevokeSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_BROWSER_TRUST_RENEW => [UserBrowserTrustRenewSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_TRUST_RESTRICT => [UserSecondFactorTrustRestrictSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_ACCOUNT_DELETION_CANCEL => [UserAccountDeletionCancelSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_PHOTO_PUT => [UserPhotoPutSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_PHOTO_REMOVE => [UserPhotoRemoveSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_NOTIFICATION_READ => [UserNotificationReadSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_NOTIFICATION_TEST_CLEANUP => [UserNotificationTestCleanupSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_NOTIFICATION_CHANNEL_SET => [UserNotificationChannelSetSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_PUSH_SUBSCRIBE => [UserPushSubscribeSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_PUSH_UNSUBSCRIBE => [UserPushUnsubscribeSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_PUSH_REMOVE => [UserPushRemoveSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_PUSH_ENDPOINT_GONE => [UserPushEndpointGoneSignalData::class, self::USER_ID],
                HilosSignalConstants::HILOS_USER_PUSH_RELEASE => [UserPushReleaseSignalData::class, self::USER_ID],
            ],
        ],
    ];

    /**
     * @return iterable<class-string<AbstractAgent>, array{class-string<AbstractAgent>}> Agent classes keyed by name
     */
    public static function agentClasses(): iterable
    {
        foreach (array_keys(self::ROUTE_MAP) as $agentClass) {
            yield $agentClass => [$agentClass];
        }
    }

    /**
     * @param class-string<AbstractAgent> $agentClass Agent whose effective routes are compared
     */
    #[DataProvider('agentClasses')]
    public function testAgentRoutesMatchSnapshot(string $agentClass): void
    {
        $agentType = $agentClass::AGENT_TYPE;
        self::assertNotSame('', $agentType);
        $agents = self::singleAgentRegistry($agentClass);
        $expected = self::ROUTE_MAP[$agentClass];

        self::assertRouteFamily(
            $expected['signals'] ?? [],
            AgentSignalRouteRegistry::routes($agents),
            [
                'DTO' => AgentSignalRouteRegistry::dtoRoutes($agents),
                'index field' => AgentSignalRouteRegistry::indexFields($agents),
                'node field' => AgentSignalRouteRegistry::nodeFields($agents),
            ],
            $agentType,
            'Signal',
        );
        self::assertRouteFamily(
            $expected['actions'] ?? [],
            AgentActionRouteRegistry::routes($agents),
            ['DTO' => AgentActionRouteRegistry::dtoRoutes($agents)],
            $agentType,
            'Action',
        );
        self::assertRouteFamily(
            $expected['commands'] ?? [],
            AgentCommandRouteRegistry::routes($agents),
            [
                'DTO' => AgentCommandRouteRegistry::dtoRoutes($agents),
                'address fields' => AgentCommandRouteRegistry::addressRoutes($agents),
            ],
            $agentType,
            'Command',
        );

        $expectedHttp = [];
        foreach ($expected['http'] ?? [] as [$method, $path]) {
            $expectedHttp["$method $path"] = $agentType;
        }
        self::assertSortedRouteMap($expectedHttp, self::httpRouteOwners($agents), 'HTTP routes');
    }

    /**
     * Every source declaration, including an explicit empty map, requires an entry in the snapshot.
     */
    public function testSnapshotIncludesEveryFrameworkRouteDeclaringClass(): void
    {
        $root = dirname(__DIR__, 2) . '/backend';
        $declaringClasses = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            array_push($declaringClasses, ...self::routeDeclaringClasses((string)file_get_contents($file->getPathname())));
        }

        $declaringClasses = array_values(array_diff($declaringClasses, [AbstractAgent::class]));
        $snapshotClasses = array_keys(self::ROUTE_MAP);
        sort($declaringClasses, SORT_STRING);
        sort($snapshotClasses, SORT_STRING);
        self::assertSame($declaringClasses, $snapshotClasses);
    }

    /**
     * Ownership is compared across isolated registries so a later agent cannot overwrite an earlier route.
     */
    public function testRouteKeysBelongToOnlyOneAgentTypeWithinEachFamily(): void
    {
        $owners = [];
        foreach (array_keys(self::ROUTE_MAP) as $agentClass) {
            $agents = self::singleAgentRegistry($agentClass);
            $families = [
                'signal' => AgentSignalRouteRegistry::routes($agents),
                'action' => AgentActionRouteRegistry::routes($agents),
                'command' => AgentCommandRouteRegistry::routes($agents),
                'HTTP' => self::httpRouteOwners($agents),
            ];
            foreach ($families as $family => $routes) {
                foreach ($routes as $key => $agentType) {
                    $owners[$family][$key] ??= $agentType;
                    self::assertSame($owners[$family][$key], $agentType, "$family route $key declared by $agentClass");
                }
            }
        }
    }

    /**
     * @param class-string<AbstractAgent> $agentClass Agent to expose to the route registries
     * @return array<string, array<string, class-string<AbstractAgent>>> Registry with one worker class
     */
    private static function singleAgentRegistry(string $agentClass): array
    {
        return [$agentClass::AGENT_TYPE => [AgentRegistryKey::WORKER => $agentClass]];
    }

    /**
     * @param array<string, list<string|list<string>|null>> $expected Route metadata tuples keyed by name
     * @param array<string, string> $owners Actual agent types keyed by route name
     * @param array<string, array<string, string|list<string>>> $metadata Actual maps in tuple order, keyed by field label
     * @param string $agentType Expected owner of each route
     * @param string $family Route family in assertion messages
     */
    private static function assertRouteFamily(array $expected, array $owners, array $metadata, string $agentType, string $family): void
    {
        self::assertSortedRouteMap(array_fill_keys(array_keys($expected), $agentType), $owners, "$family routes");

        foreach (array_keys($metadata) as $position => $field) {
            $expectedValues = [];
            foreach ($expected as $name => $route) {
                if (isset($route[$position])) {
                    $expectedValues[$name] = $route[$position];
                }
            }

            self::assertSortedRouteMap($expectedValues, $metadata[$field], "$family $field");
        }
    }

    /**
     * @param array<string, string|list<string>> $expected Expected routes or metadata keyed by route
     * @param array<string, string|list<string>> $actual Actual routes or metadata keyed by route
     * @param string $message Route family and optional metadata field
     */
    private static function assertSortedRouteMap(array $expected, array $actual, string $message): void
    {
        ksort($expected, SORT_STRING);
        ksort($actual, SORT_STRING);
        self::assertSame($expected, $actual, $message);
    }

    /**
     * @param array<string, array<string, class-string<AbstractAgent>>> $agents Isolated agent registry
     * @return array<string, string> Agent types keyed by HTTP method and path
     */
    private static function httpRouteOwners(array $agents): array
    {
        $owners = [];
        foreach (AgentHttpRouteRegistry::routes($agents) as $method => $paths) {
            foreach ($paths as $path => $agentType) {
                $owners["$method $path"] = $agentType;
            }
        }

        return $owners;
    }

    /**
     * @param string $source PHP source from one backend file
     * @return list<string> Qualified names of classes with a route constant of their own
     */
    private static function routeDeclaringClasses(string $source): array
    {
        if (!str_contains($source, 'AGENT_')) {
            return [];
        }

        $tokens = array_values(array_filter(
            PhpToken::tokenize($source, TOKEN_PARSE),
            static fn(PhpToken $token): bool => !$token->isIgnorable(),
        ));
        $namespace = null;
        $class = null;
        $classDepth = null;
        $depth = 0;
        $classes = [];

        foreach ($tokens as $position => $token) {
            if ($token->is(T_NAMESPACE)) {
                $namespace = $tokens[$position + 1]->is([T_STRING, T_NAME_QUALIFIED]) ? $tokens[$position + 1]->text : null;
            } elseif ($token->is(T_CLASS) && ($tokens[$position + 1] ?? null)?->is(T_STRING)) {
                $name = $tokens[$position + 1]->text;
                $class = $namespace === null ? $name : $namespace . '\\' . $name;
                $classDepth = $depth + 1;
            } elseif ($token->is([ord('{'), T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->is(ord('}'))) {
                if ($depth === $classDepth) {
                    $class = null;
                    $classDepth = null;
                }
                $depth--;
            } elseif ($token->is(T_CONST) && $class !== null && $depth === $classDepth && !isset($classes[$class])) {
                if (self::declaresRouteConstant($tokens, $position + 1)) {
                    $classes[$class] = true;
                }
            }
        }

        return array_keys($classes);
    }

    /**
     * @param list<PhpToken> $tokens Significant tokens of the PHP file
     * @param int $position Token after the const keyword
     * @return bool Whether a name in this declaration belongs to one of the route families
     */
    private static function declaresRouteConstant(array $tokens, int $position): bool
    {
        $depth = 0;
        for (; !$tokens[$position]->is(ord(';')) || $depth > 0; $position++) {
            $token = $tokens[$position];

            if ($token->is([ord('['), ord('('), ord('{')])) {
                $depth++;
            } elseif ($token->is([ord(']'), ord(')'), ord('}')])) {
                $depth--;
            } elseif ($token->is(ord('=')) && $depth === 0 && in_array($tokens[$position - 1]->text, self::ROUTE_DECLARATIONS, true)) {
                return true;
            }
        }

        return false;
    }
}
