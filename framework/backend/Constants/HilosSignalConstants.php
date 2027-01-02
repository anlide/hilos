<?php

declare(strict_types=1);

namespace Hilos\Constants;

use Hilos\Auth\Code\DTO\AuthCodeMintSignalData;
use Hilos\Auth\Code\DTO\AuthCodeMintedSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationHoldExpiredSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationHoldReleaseSignalData;
use Hilos\Auth\AccountDeletion\AccountDeletionGroup;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionOpeningReplyDTO;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionStateSignalData;
use Hilos\Auth\Code\DTO\AuthCodeSendSignalData;
use Hilos\Auth\Code\DTO\CodeSendProgressSignalData;
use Hilos\Auth\Code\DTO\CodeSendStepSignalData;
use Hilos\Auth\Impersonation\DTO\ImpersonationPolicySignalData;
use Hilos\Auth\Library\DTO\AuthImpersonationOffApplySignalData;
use Hilos\Auth\Library\DTO\AuthOtherSessionsEndSignalData;
use Hilos\Auth\Library\DTO\AuthPasswordChangedSignalData;
use Hilos\Auth\Library\DTO\AuthRecoveryGrantedSignalData;
use Hilos\Auth\Library\DTO\AuthRecoveryWaitMovedSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationCanceledSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationLandedSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationProvenSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationHoldMovedSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationWaitHeldSignalData;
use Hilos\Auth\Library\DTO\AuthRegistrationWaitMovedSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorCancelSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorDisableApplySignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorMissedSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorOffSignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorTrustDaysApplySignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorSetupProvenSignalData;
use Hilos\Auth\Library\DTO\AuthSessionGrantSignalData;
use Hilos\Auth\Library\DTO\OAuthLoginReadySignalData;
use Hilos\Auth\Library\DTO\ProfileFlowStepSignalData;
use Hilos\Auth\Library\DTO\TimeZonePickActionDTO;
use Hilos\Auth\Method\DTO\AuthMethodsSignalData;
use Hilos\Auth\SecondFactor\DTO\SecondFactorPolicySignalData;
use Hilos\Auth\SecondFactor\DTO\SecondFactorStateSignalData;
use Hilos\Auth\SecondFactor\SecondFactorGroup;
use Hilos\Auth\SecondFactor\SecondFactorTrustRestrictionSweep;
use Hilos\Auth\Session\DTO\AccountBlockChangedSignalData;
use Hilos\Auth\Session\DTO\DeferredSessionCarryoverHandoverSignalData;
use Hilos\Auth\Session\DTO\DismissAccountBlockedActionDTO;
use Hilos\Auth\Session\DTO\GuestLanguageChoiceActionDTO;
use Hilos\Auth\Session\DTO\ImpersonateRequestSignalData;
use Hilos\Auth\Session\DTO\ProfileFlowCancelActionDTO;
use Hilos\Auth\Session\DTO\ProfileFlowsSignalData;
use Hilos\Auth\Session\DTO\RaiseSessionToastSignalData;
use Hilos\Auth\Session\DTO\SessionRebindSignalData;
use Hilos\Auth\Session\DTO\SessionRotateSignalData;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Session\DTO\SessionToastsSignalData;
use Hilos\Auth\Session\DTO\SessionsSweptSignalData;
use Hilos\Auth\Session\DTO\TabSessionsRestateSignalData;
use Hilos\Auth\Session\DTO\UserSessionsEndRequestSignalData;
use Hilos\Auth\StepUp\DTO\StepUpConfirmedSignalData;
use Hilos\Auth\StepUp\StepUpConfirmations;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Auth\Verification\DTO\CodeDeliverySignalData;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\DTO\BackupJournalSnapshotPreparedSignalData;
use Hilos\Backup\Agent\DTO\ChangeLogArchiverPrepareBackupSignalData;
use Hilos\Backup\Agent\DTO\DeferredNoticesSentSignalData;
use Hilos\Backup\Agent\DTO\DeferredSessionsCarriedSignalData;
use Hilos\Cluster\Probe\DTO\ProbePingSignalData;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\Config\AgentSignalConfigKey;
use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogArchiverAgent;
use Hilos\Core\Agent\Hilos\AbstractHilosLogsAgent;
use Hilos\Core\Analytics\AnalyticsJournalAgent;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalLoadedSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalPortionSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalProgressSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadySignalData;
use Hilos\Core\Group\DTO\TranslatedGroupSignalData;
use Hilos\Core\Router\SignalSource;
use Hilos\Database\ChangeLog\CustomTriggerFiredSignalData;
use Hilos\Database\ChangeLog\CustomTriggerRowsSignalData;
use Hilos\Database\Settings\Library\DTO\SettingDeleteSignalData;
use Hilos\Database\Settings\Library\DTO\SettingPresetApplySignalData;
use Hilos\Database\Settings\Library\DTO\SettingResetSignalData;
use Hilos\Database\Settings\Library\DTO\SettingWriteSignalData;
use Hilos\Files\DTO\FileBindSignalData;
use Hilos\Files\DTO\FilePublishSignalData;
use Hilos\Files\DTO\FileRemoveSignalData;
use Hilos\Files\DTO\FilesPublishedSignalData;
use Hilos\Files\HilosFiles;
use Hilos\Files\Upload\DTO\UploadCancelActionDTO;
use Hilos\Files\Upload\DTO\UploadInitActionDTO;
use Hilos\Files\Upload\DTO\UploadPublishSignalData;
use Hilos\Files\Upload\DTO\UploadStateSignalData;
use Hilos\I18n\DTO\AvailableLanguagesSignalData;
use Hilos\Legal\Export\DTO\LegalAcceptancesExportStateSignalData;
use Hilos\Log\DTO\ClusterLogIndexPortionSignalData;
use Hilos\Log\DTO\LogsFollowStartSignalData;
use Hilos\Log\DTO\LogsFollowStopSignalData;
use Hilos\Log\DTO\LogsIndexWatchSignalData;
use Hilos\Log\DTO\LogsLinesAppendedSignalData;
use Hilos\Log\DTO\LogsReadLinesSignalData;
use Hilos\Log\DTO\LogsTakeoutConfirmSignalData;
use Hilos\Log\DTO\LogsTakeoutUndoSignalData;
use Hilos\Log\DTO\NodeLogIndexSignalData;
use Hilos\Log\LogAggregatorAgent;
use Hilos\Log\LogStoreAgent;
use Hilos\Mail\DTO\MailSendSignalData;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Mail\HilosMailer;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\DTO\McpOperationRequestSignalData;
use Hilos\Moderation\DTO\ModerationCheckSignalData;
use Hilos\Moderation\DTO\ModerationVerdictSignalData;
use Hilos\Notification\DTO\DeferredNotificationHandoverSignalData;
use Hilos\Notification\DTO\DeliveryRetrySignalData;
use Hilos\Notification\DTO\NotificationEmitSignalData;
use Hilos\Notification\Delivery\DTO\NotificationDeliverSignalData;
use Hilos\Notification\Delivery\DTO\NotificationDeliveryRetrySignalData;
use Hilos\Notification\Delivery\NotificationDispatcher;
use Hilos\Notification\HilosNotifier;
use Hilos\Notification\Library\AbstractNotificationsLibraryAgent;
use Hilos\Pages\Logs\DTO\LogsFollowStartActionDTO;
use Hilos\Pages\Logs\DTO\LogsFollowStopActionDTO;
use Hilos\Pages\Logs\DTO\LogsReadLinesActionDTO;
use Hilos\Pages\Logs\DTO\LogsTakeoutConfirmActionDTO;
use Hilos\Pages\Logs\DTO\LogsTakeoutUndoActionDTO;
use Hilos\Pages\Users\AbstractHilosUserPage;
use Hilos\Pages\Users\AbstractHilosUserSessionsPage;
use Hilos\Pages\Users\DTO\HilosUserSessionEndActionDTO;
use Hilos\Pages\Users\DTO\HilosUserSessionsEndAllActionDTO;
use Hilos\Push\Delivery\PushDeliveryChannel;
use Hilos\Sms\DTO\SmsSendSignalData;
use Hilos\Sms\Delivery\SmsDeliveryChannel;
use Hilos\Sms\HilosSmsSender;
use Hilos\Users\DTO\AccountAdminSetSignalData;
use Hilos\Users\DTO\AccountBlockSetSignalData;
use Hilos\Users\DTO\AccountDeletionSetSignalData;
use Hilos\Users\DTO\AccountMergeSignalData;
use Hilos\Users\DTO\AccountStandingStateSignalData;
use Hilos\Users\DTO\AdminRenameSignalData;
use Hilos\Users\DTO\UserAccountDeletionCancelDoneSignalData;
use Hilos\Users\DTO\UserAccountDeletionCancelSignalData;
use Hilos\Users\DTO\UserAddressVerifyDoneSignalData;
use Hilos\Users\DTO\UserAddressVerifySignalData;
use Hilos\Users\DTO\UserAdminCommandDoneSignalData;
use Hilos\Users\DTO\UserAdminCreateSignalData;
use Hilos\Users\DTO\UserAdminCreateDoneSignalData;
use Hilos\Users\DTO\UserAdminCommandSignalData;
use Hilos\Users\DTO\UserAdminWriteDoneSignalData;
use Hilos\Users\DTO\UserAdminWriteSignalData;
use Hilos\Users\DTO\UserBlockWriteDoneSignalData;
use Hilos\Users\DTO\UserBlockWriteSignalData;
use Hilos\Users\DTO\UserBrowserTrustRenewDoneSignalData;
use Hilos\Users\DTO\UserBrowserTrustRenewSignalData;
use Hilos\Users\DTO\UserBrowserTrustRevokeDoneSignalData;
use Hilos\Users\DTO\UserBrowserTrustRevokeSignalData;
use Hilos\Users\DTO\UserThemePickWriteDoneSignalData;
use Hilos\Users\DTO\UserThemePickWriteSignalData;
use Hilos\Users\DTO\UserTimeZoneWriteDoneSignalData;
use Hilos\Users\DTO\UserTimeZoneWriteSignalData;
use Hilos\Users\DTO\UserEmailChangeDoneSignalData;
use Hilos\Users\DTO\UserEmailChangeSignalData;
use Hilos\Users\DTO\UserIdentityUnlinkDoneSignalData;
use Hilos\Users\DTO\UserIdentityUnlinkSignalData;
use Hilos\Users\DTO\UserIdentityProviderNameWriteSignalData;
use Hilos\Users\DTO\UserLanguageWriteDoneSignalData;
use Hilos\Users\DTO\UserLanguageWriteSignalData;
use Hilos\Users\DTO\UserLastBrowserTimeZoneWriteSignalData;
use Hilos\Users\DTO\UserNotificationChannelSetSignalData;
use Hilos\Users\DTO\UserNotificationReadSignalData;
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
use Hilos\Users\DTO\UserSecondFactorResetRequestSignalData;
use Hilos\Users\DTO\UserSecondFactorResetRequestDoneSignalData;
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
use Hilos\Users\DTO\UserSecondFactorTrustRestrictDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorTrustRestrictSignalData;
use Hilos\Users\DTO\UserSecondFactorUnlockDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorUnlockSignalData;
use Hilos\Users\DTO\UserLegalHoldForgetDoneSignalData;
use Hilos\Users\DTO\UserLegalHoldForgetSignalData;
use Hilos\Users\DTO\UserSecondFactorWaitWriteDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorWaitWriteSignalData;
use Hilos\Users\DTO\UserStepUpCreditDoneSignalData;
use Hilos\Users\DTO\UserStepUpCreditSignalData;
use Hilos\Users\DTO\UserStepUpRecordDoneSignalData;
use Hilos\Users\DTO\UserStepUpRecordSignalData;

/**
 * Signal names used by framework-level Hilos admin pages.
 */
final class HilosSignalConstants
{
    /** Subscription signal for Hilos dashboard page. */
    public const string SUBSCRIPTION_PAGE_HILOS_DASHBOARD = 'subscription_page_hilos';

    /** Subscription signal for Hilos current-user profile page. */
    public const string SUBSCRIPTION_PAGE_HILOS_PROFILE = 'subscription_page_hilos_profile';

    public const string SUBSCRIPTION_PAGE_HILOS_PROFILE_SESSIONS = 'subscription_page_hilos_profile_sessions';

    public const string SUBSCRIPTION_PAGE_HILOS_PROFILE_DEVICES = 'subscription_page_hilos_profile_devices';

    /** Subscription signal for the profile's security page - the second factor (HIL-494). */
    public const string SUBSCRIPTION_PAGE_HILOS_PROFILE_SECURITY = 'subscription_page_hilos_profile_security';

    /** Subscription signal for the profile's ways to sign in. */
    public const string SUBSCRIPTION_PAGE_HILOS_PROFILE_SIGN_IN = 'subscription_page_hilos_profile_sign_in';

    /** Subscription signal for the profile's notification channels. */
    public const string SUBSCRIPTION_PAGE_HILOS_PROFILE_NOTIFICATIONS = 'subscription_page_hilos_profile_notifications';

    /** Browser subscription signal of the personal agreements page (HIL-498). */
    public const string SUBSCRIPTION_PAGE_HILOS_PROFILE_AGREEMENTS = 'subscription_page_hilos_profile_agreements';

    /** Browser subscription signal of the personal revision-history page (HIL-498). */
    public const string SUBSCRIPTION_PAGE_HILOS_PROFILE_AGREEMENTS_HISTORY = 'subscription_page_hilos_profile_agreements_history';

    /** Browser subscription signal of the public Terms page (HIL-501). */
    public const string SUBSCRIPTION_PAGE_HILOS_TERMS = 'subscription_page_hilos_terms';

    /** Browser subscription signal of the public Privacy page (HIL-1608). */
    public const string SUBSCRIPTION_PAGE_HILOS_PRIVACY = 'subscription_page_hilos_privacy';

    /** Browser subscription signal of the public Terms history page. */
    public const string SUBSCRIPTION_PAGE_HILOS_TERMS_HISTORY = 'subscription_page_hilos_terms_history';

    /** Browser subscription signal of the public Privacy history page. */
    public const string SUBSCRIPTION_PAGE_HILOS_PRIVACY_HISTORY = 'subscription_page_hilos_privacy_history';

    /** Subscription signal for the profile's "Your data" section. */
    public const string SUBSCRIPTION_PAGE_HILOS_PROFILE_DATA = 'subscription_page_hilos_profile_data';

    /** Client → server: read {document, revisionId}; reply carries {document, revisionId, clauses}. */
    public const string HILOS_LEGAL_REVISION_TEXT = 'hilos_legal_revision_text';

    /** Client → server: compare {document, revisionId}; reply carries {document, fromRevisionId, toRevisionId, changes}. */
    public const string HILOS_LEGAL_REVISION_CHANGES = 'hilos_legal_revision_changes';

    /** Client → server: read {document: 'terms', revisionId} on the public Terms page; reply {document, revisionId, clauses} (HIL-501). */
    public const string HILOS_TERMS_REVISION_TEXT = 'hilos_terms_revision_text';

    /** Client → server: read {document: 'privacy', revisionId} on the public Privacy page; reply {document, revisionId, clauses}. */
    public const string HILOS_PRIVACY_REVISION_TEXT = 'hilos_privacy_revision_text';

    /** Subscription signal for Hilos settings page. */
    public const string SUBSCRIPTION_PAGE_HILOS_SETTINGS = 'subscription_page_hilos_settings';

    /** Subscription signal for Hilos appearance page. */
    public const string SUBSCRIPTION_PAGE_HILOS_APPEARANCE = 'subscription_page_hilos_appearance';

    /** Writes whether people may switch the theme. */
    public const string APPEARANCE_THEME_SWITCHING_SET = 'appearance_theme_switching_set';

    /** Writes the installation's default theme position. */
    public const string APPEARANCE_DEFAULT_THEME_SET = 'appearance_default_theme_set';

    /** Settings library answer routed back to the appearance page. */
    public const string HILOS_APPEARANCE_SETTING_WRITE_DONE = 'hilos_appearance_setting_write_done';

    /** Subscription signal for Hilos i18n hub page. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N = 'subscription_page_hilos_i18n';

    /** Subscription signal for Hilos i18n languages list. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_LANGUAGES = 'subscription_page_hilos_i18n_languages';

    /** Subscription signal for Hilos i18n countries list. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_COUNTRIES = 'subscription_page_hilos_i18n_countries';

    /** Client → countries list page: add one switched-off country by its code; the page replies with action success or failure. */
    public const string HILOS_I18N_COUNTRY_ADD = 'hilos_i18n_country_add';

    /**
     * Client → countries list page: update one switched-off country from its table row;
     * the page replies with action success or failure.
     */
    public const string HILOS_I18N_COUNTRY_ROW_UPDATE = 'hilos_i18n_country_row_update';

    /** Client → countries list page: remove one country; success carries no reply data. */
    public const string HILOS_I18N_COUNTRY_ROW_DELETE = 'hilos_i18n_country_row_delete';

    /** Subscription signal for Hilos i18n entities list. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_ENTITIES = 'subscription_page_hilos_i18n_entities';

    /** Subscription signal for Hilos i18n UI pages list. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_UI_PAGES = 'subscription_page_hilos_i18n_ui_pages';

    /** Subscription signal for Hilos i18n groups list. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_GROUPS = 'subscription_page_hilos_i18n_groups';

    /** Socket master to the i18n library for one accepted membership of the language list or of a strings group. */
    public const string HILOS_TRANSLATED_GROUP_REFRESH = 'hilos_translated_group_refresh';

    /** Subscription signal for Hilos i18n actions list. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_ACTIONS = 'subscription_page_hilos_i18n_actions';

    /** Subscription signal for Hilos i18n emails list. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_EMAILS = 'subscription_page_hilos_i18n_emails';

    /** Subscription signal for Hilos i18n language detail. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_LANGUAGE = 'subscription_page_hilos_i18n_language';

    /**
     * Client → languages list page: add one switched-off language by its code;
     * the page replies with action success or failure.
     */
    public const string HILOS_I18N_LANGUAGE_ADD = 'hilos_i18n_language_add';

    /** Client → language page: switch off one language; the page replies with action success or failure. */
    public const string HILOS_I18N_LANGUAGE_SWITCH_OFF = 'hilos_i18n_language_switch_off';

    /** Client → language page: switch on one language; the page replies with action success or failure. */
    public const string HILOS_I18N_LANGUAGE_SWITCH_ON = 'hilos_i18n_language_switch_on';

    /**
     * Client → language card page: save a switched-off language's native name and writing direction;
     * the page replies with action success or failure.
     */
    public const string HILOS_I18N_LANGUAGE_UPDATE = 'hilos_i18n_language_update';

    /**
     * Client → languages list page: the same save from a row of the languages table —
     * one action cannot belong to two pages.
     */
    public const string HILOS_I18N_LANGUAGE_ROW_UPDATE = 'hilos_i18n_language_row_update';

    /** Client → languages list page: remove one language; success carries no reply data. */
    public const string HILOS_I18N_LANGUAGE_ROW_DELETE = 'hilos_i18n_language_row_delete';

    /** Client → language card page: remove one language; success carries no reply data. */
    public const string HILOS_I18N_LANGUAGE_DELETE = 'hilos_i18n_language_delete';

    /** Client → language names page: add a base name or locale correction. */
    public const string HILOS_I18N_LANGUAGE_NAME_ADD = 'hilos_i18n_language_name_add';

    /** Client → language names page: save a name whose current text matches the expected value. */
    public const string HILOS_I18N_LANGUAGE_NAME_UPDATE = 'hilos_i18n_language_name_update';

    /** Client → language names page: remove a base name and all its locale corrections. */
    public const string HILOS_I18N_LANGUAGE_NAME_DELETE = 'hilos_i18n_language_name_delete';

    /** Client → language names page: remove only one locale correction. */
    public const string HILOS_I18N_LANGUAGE_NAME_OVERRIDE_DELETE = 'hilos_i18n_language_name_override_delete';

    /** Client → language locales page: add one switched-off locale. */
    public const string HILOS_I18N_LOCALE_ADD = 'hilos_i18n_locale_add';

    /** Client → language locales page: update one switched-off locale. */
    public const string HILOS_I18N_LOCALE_UPDATE = 'hilos_i18n_locale_update';

    /** Client → language locales page: switch on one switched-off locale. */
    public const string HILOS_I18N_LOCALE_SWITCH_ON = 'hilos_i18n_locale_switch_on';

    /** Client → language locales page: switch off one locale. */
    public const string HILOS_I18N_LOCALE_SWITCH_OFF = 'hilos_i18n_locale_switch_off';

    /** Client → language locales page: delete one unreferenced switched-off locale. */
    public const string HILOS_I18N_LOCALE_DELETE = 'hilos_i18n_locale_delete';

    /** Subscription signal for Hilos i18n language names. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_LANGUAGE_NAMES = 'subscription_page_hilos_i18n_language_names';

    /** Subscription signal for Hilos i18n language locales. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_LANGUAGE_LOCALES = 'subscription_page_hilos_i18n_language_locales';

    /** Subscription signal for Hilos i18n country detail. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_COUNTRY = 'subscription_page_hilos_i18n_country';

    /** Client → country page: switch on one country; the page replies with action success or failure. */
    public const string HILOS_I18N_COUNTRY_SWITCH_ON = 'hilos_i18n_country_switch_on';

    /** Client → country page: switch off one country; the page replies with action success or failure. */
    public const string HILOS_I18N_COUNTRY_SWITCH_OFF = 'hilos_i18n_country_switch_off';

    /**
     * Client → country page: update one switched-off country from its card;
     * the page replies with action success or failure.
     */
    public const string HILOS_I18N_COUNTRY_UPDATE = 'hilos_i18n_country_update';

    /** Client → country card page: remove one country; success carries no reply data. */
    public const string HILOS_I18N_COUNTRY_DELETE = 'hilos_i18n_country_delete';

    /** Client → country names page: add a literal base name or locale correction. */
    public const string HILOS_I18N_COUNTRY_NAME_ADD = 'hilos_i18n_country_name_add';

    /** Client → country names page: edit a name if its current literal text still matches. */
    public const string HILOS_I18N_COUNTRY_NAME_UPDATE = 'hilos_i18n_country_name_update';

    /** Client → country names page: remove a base and restore its catalog value atomically. */
    public const string HILOS_I18N_COUNTRY_NAME_DELETE = 'hilos_i18n_country_name_delete';

    /** Client → country names page: remove one locale correction. */
    public const string HILOS_I18N_COUNTRY_NAME_OVERRIDE_DELETE = 'hilos_i18n_country_name_override_delete';

    /** Subscription signal for Hilos i18n country names. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_COUNTRY_NAMES = 'subscription_page_hilos_i18n_country_names';

    /** Subscription signal for Hilos i18n UI page detail. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_UI_PAGE = 'subscription_page_hilos_i18n_ui_page';

    /** Subscription signal for Hilos i18n group detail. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_GROUP = 'subscription_page_hilos_i18n_group';

    /** Subscription signal for Hilos i18n action detail. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_ACTION = 'subscription_page_hilos_i18n_action';

    /** Subscription signal for Hilos i18n translate entity page. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_TRANSLATE_ENTITY = 'subscription_page_hilos_i18n_translate_entity';

    /** Subscription signal for Hilos i18n translate UI page. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_TRANSLATE_UI_PAGE = 'subscription_page_hilos_i18n_translate_ui_page';

    /** Subscription signal for Hilos i18n translate UI page item. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_TRANSLATE_UI_PAGE_ITEM = 'subscription_page_hilos_i18n_translate_ui_page_item';

    /** Subscription signal for Hilos i18n translate group page. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_TRANSLATE_GROUP = 'subscription_page_hilos_i18n_translate_group';

    /** Subscription signal for Hilos i18n translate group item. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_TRANSLATE_GROUP_ITEM = 'subscription_page_hilos_i18n_translate_group_item';

    /** Subscription signal for Hilos i18n translate action error page. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_TRANSLATE_ACTION_ERROR = 'subscription_page_hilos_i18n_translate_action_error';

    /** Subscription signal for Hilos i18n translate email page. */
    public const string SUBSCRIPTION_PAGE_HILOS_I18N_TRANSLATE_EMAIL = 'subscription_page_hilos_i18n_translate_email';

    /** Subscription signal for Hilos superfans page. */
    public const string SUBSCRIPTION_PAGE_HILOS_SUPERFANS = 'subscription_page_hilos_superfans';

    /** Subscription signal for Hilos superfan page. */
    public const string SUBSCRIPTION_PAGE_HILOS_SUPERFAN = 'subscription_page_hilos_superfan';

    /** Subscription signal for Hilos analytics page. */
    public const string SUBSCRIPTION_PAGE_HILOS_ANALYTICS = 'subscription_page_hilos_analytics';

    /** Subscription signal for the analytics browser sessions list. */
    public const string SUBSCRIPTION_PAGE_HILOS_ANALYTICS_BROWSER_SESSIONS = 'subscription_page_hilos_analytics_browser_sessions';

    /** Subscription signal for the analytics people list. */
    public const string SUBSCRIPTION_PAGE_HILOS_ANALYTICS_PEOPLE = 'subscription_page_hilos_analytics_people';

    /** Subscription signal for one analytics browser session. */
    public const string SUBSCRIPTION_PAGE_HILOS_ANALYTICS_BROWSER_SESSION = 'subscription_page_hilos_analytics_browser_session';

    /** Subscription signal for one person's analytics browser sessions. */
    public const string SUBSCRIPTION_PAGE_HILOS_ANALYTICS_PERSON = 'subscription_page_hilos_analytics_person';

    /** Subscription signal for Hilos backup page. */
    public const string SUBSCRIPTION_PAGE_HILOS_BACKUP = 'subscription_page_hilos_backup';

    /** Subscription signal for the Hilos maintenance section. */
    public const string SUBSCRIPTION_PAGE_HILOS_MAINTENANCE = 'subscription_page_hilos_maintenance';

    /** Subscription signal for Hilos daemon dashboard. */
    public const string SUBSCRIPTION_PAGE_HILOS_DAEMON = 'subscription_page_hilos_daemon';

    /** Subscription signal for Hilos daemon placement. */
    public const string SUBSCRIPTION_PAGE_HILOS_DAEMON_PLACEMENT = 'subscription_page_hilos_daemon_placement';

    /** Subscription signal for the Hilos daemon node overview. */
    public const string SUBSCRIPTION_PAGE_HILOS_DAEMON_NODE = 'subscription_page_hilos_daemon_node';

    /** Subscription signal for Hilos daemon workers page. */
    public const string SUBSCRIPTION_PAGE_HILOS_DAEMON_WORKERS = 'subscription_page_hilos_daemon_workers';

    /** Subscription signal for Hilos daemon agents page. */
    public const string SUBSCRIPTION_PAGE_HILOS_DAEMON_AGENTS = 'subscription_page_hilos_daemon_agents';

    /** Admin page action asking the master to restart one agent. */
    public const string HILOS_DAEMON_AGENT_RESTART = 'hilos_daemon_agent_restart';

    /** Master outcome returned to the page that admitted the restart. */
    public const string DAEMON_AGENT_RESTART_DONE = 'daemon_agent_restart_done';

    /** Subscription signal for Hilos daemon cron page. */
    public const string SUBSCRIPTION_PAGE_HILOS_DAEMON_CRON = 'subscription_page_hilos_daemon_cron';

    /** Subscription signal for Hilos daemon websockets page. */
    public const string SUBSCRIPTION_PAGE_HILOS_DAEMON_WEBSOCKETS = 'subscription_page_hilos_daemon_websockets';

    /** Subscription signal for Hilos daemon HTTP server page. */
    public const string SUBSCRIPTION_PAGE_HILOS_DAEMON_HTTP_SERVER = 'subscription_page_hilos_daemon_http_server';

    /** Subscription signal for Hilos daemon node environment page. */
    public const string SUBSCRIPTION_PAGE_HILOS_DAEMON_ENV = 'subscription_page_hilos_daemon_env';

    /** Subscription signal for Hilos daemon environment orphans page. */
    public const string SUBSCRIPTION_PAGE_HILOS_DAEMON_ENV_ORPHANS = 'subscription_page_hilos_daemon_env_orphans';

    /** Subscription signal for Hilos daemon cluster environment differences page. */
    public const string SUBSCRIPTION_PAGE_HILOS_DAEMON_ENV_MISMATCH = 'subscription_page_hilos_daemon_env_mismatch';

    /** Subscription signal for Hilos logs overview page. */
    public const string SUBSCRIPTION_PAGE_HILOS_LOGS = 'subscription_page_hilos_logs';

    /** Subscription signal for Hilos logs by key page. */
    public const string SUBSCRIPTION_PAGE_HILOS_LOGS_KEYS = 'subscription_page_hilos_logs_keys';

    /** Subscription signal for Hilos logs by worker page. */
    public const string SUBSCRIPTION_PAGE_HILOS_LOGS_WORKERS = 'subscription_page_hilos_logs_workers';

    /** Subscription signal for Hilos logs rotations page. */
    public const string SUBSCRIPTION_PAGE_HILOS_LOGS_ROTATIONS = 'subscription_page_hilos_logs_rotations';

    /** Subscription signal for Hilos logs viewer page. */
    public const string SUBSCRIPTION_PAGE_HILOS_LOGS_VIEW = 'subscription_page_hilos_logs_view';

    /** Subscription signal for Hilos logging modes page. */
    public const string SUBSCRIPTION_PAGE_HILOS_LOGS_SETTINGS = 'subscription_page_hilos_logs_settings';

    /** Subscription signal for Hilos users list. */
    public const string SUBSCRIPTION_PAGE_HILOS_USERS = 'subscription_page_hilos_users';

    /** Subscription signal for Hilos single user page. */
    public const string SUBSCRIPTION_PAGE_HILOS_USER = 'subscription_page_hilos_user';

    /** Subscription signal for the Sessions tab of the Hilos single user page (HIL-1662). */
    public const string SUBSCRIPTION_PAGE_HILOS_USER_SESSIONS = 'subscription_page_hilos_user_sessions';

    /** Subscription signal for Hilos roles list. */
    public const string SUBSCRIPTION_PAGE_HILOS_ROLES = 'subscription_page_hilos_roles';

    /** Subscription signal for Hilos moderation root page. */
    public const string SUBSCRIPTION_PAGE_HILOS_MODERATION = 'subscription_page_hilos_moderation';

    /** Browser binding for one declared moderation kind. */
    public const string SUBSCRIPTION_PAGE_HILOS_MODERATION_KIND = 'subscription_page_hilos_moderation_kind';

    /** Browser binding for the own rules of one declared moderation kind. */
    public const string SUBSCRIPTION_PAGE_HILOS_MODERATION_KIND_RULES = 'subscription_page_hilos_moderation_kind_rules';

    /** Subscription signal for Hilos MCP and Skills hub. */
    public const string SUBSCRIPTION_PAGE_HILOS_MCP_SKILLS = 'subscription_page_hilos_mcp_skills';

    /** Subscription signal for Hilos single MCP page. */
    public const string SUBSCRIPTION_PAGE_HILOS_MCP_SKILLS_MCP = 'subscription_page_hilos_mcp_skills_mcp';

    /** Subscription signal for Hilos MCP log overview page. */
    public const string SUBSCRIPTION_PAGE_HILOS_MCP_SKILLS_MCP_LOGS = 'subscription_page_hilos_mcp_skills_mcp_logs';

    /** Subscription signal for Hilos MCP log viewer page. */
    public const string SUBSCRIPTION_PAGE_HILOS_MCP_SKILLS_MCP_LOGS_VIEW = 'subscription_page_hilos_mcp_skills_mcp_logs_view';

    /** Subscription signal for Hilos SIL dashboard. */
    public const string SUBSCRIPTION_PAGE_HILOS_SIL = 'subscription_page_hilos_sil';

    /** Subscription signal for Hilos SIL requests list. */
    public const string SUBSCRIPTION_PAGE_HILOS_SIL_REQUESTS = 'subscription_page_hilos_sil_requests';

    /** Subscription signal for Hilos SIL user history page. */
    public const string SUBSCRIPTION_PAGE_HILOS_SIL_USER_HISTORY = 'subscription_page_hilos_sil_user_history';

    /** Subscription signal for Hilos communications hub. */
    public const string SUBSCRIPTION_PAGE_HILOS_COMMUNICATIONS = 'subscription_page_hilos_communications';

    /** Subscription signal for Hilos communications channel page. */
    public const string SUBSCRIPTION_PAGE_HILOS_COMMUNICATIONS_CHANNEL = 'subscription_page_hilos_communications_channel';

    /** Subscription signal for Hilos communications channel configuration. */
    public const string SUBSCRIPTION_PAGE_HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION = 'subscription_page_hilos_communications_channel_configuration';

    /** Subscription signal for Hilos communications deliveries page. */
    public const string SUBSCRIPTION_PAGE_HILOS_COMMUNICATIONS_DELIVERIES = 'subscription_page_hilos_communications_deliveries';

    /** Subscription signal for the email letter frame. */
    public const string SUBSCRIPTION_PAGE_HILOS_COMMUNICATIONS_CHANNEL_FRAME = 'subscription_page_hilos_communications_channel_frame';

    /** Subscription signal for Hilos security hub. */
    public const string SUBSCRIPTION_PAGE_HILOS_SECURITY = 'subscription_page_hilos_security';

    /** Subscription signal for Hilos security 2FA page. */
    public const string SUBSCRIPTION_PAGE_HILOS_SECURITY_2FA = 'subscription_page_hilos_security_2fa';

    /** Subscription signal for the Hilos page of operations that ask for confirmation (HIL-1204). */
    public const string SUBSCRIPTION_PAGE_HILOS_SECURITY_STEP_UP = 'subscription_page_hilos_security_step_up';

    /** Subscription signal for the Hilos impersonation settings page (HIL-1170). */
    public const string SUBSCRIPTION_PAGE_HILOS_SECURITY_IMPERSONATION = 'subscription_page_hilos_security_impersonation';

    /** Subscription signal for Hilos OAuth providers list. */
    public const string SUBSCRIPTION_PAGE_HILOS_SECURITY_OAUTH = 'subscription_page_hilos_security_oauth';

    /** Subscription signal for Hilos OAuth provider detail. */
    public const string SUBSCRIPTION_PAGE_HILOS_SECURITY_OAUTH_PROVIDER = 'subscription_page_hilos_security_oauth_provider';

    /** Subscription signal for Hilos sign-in methods (HIL-427). */
    public const string SUBSCRIPTION_PAGE_HILOS_SECURITY_SIGN_IN_METHODS = 'subscription_page_hilos_security_sign_in_methods';

    /** Subscription signal for the Hilos Integrations section overview. */
    public const string SUBSCRIPTION_PAGE_HILOS_INTEGRATIONS = 'subscription_page_hilos_integrations';

    /** Subscription signal for the Hilos Integrations Service keys tab. */
    public const string SUBSCRIPTION_PAGE_HILOS_INTEGRATIONS_SECRETS = 'subscription_page_hilos_integrations_secrets';

    /** Subscription signal for the Hilos Contacts admin section. */
    public const string SUBSCRIPTION_PAGE_HILOS_CONTACTS = 'subscription_page_hilos_contacts';

    /** Subscription signal for Hilos billing hub. */
    public const string SUBSCRIPTION_PAGE_HILOS_BILLING = 'subscription_page_hilos_billing';

    /** Subscription signal for Hilos billing provider detail. */
    public const string SUBSCRIPTION_PAGE_HILOS_BILLING_PROVIDER = 'subscription_page_hilos_billing_provider';

    /** Subscription signal for Hilos billing payments page. */
    public const string SUBSCRIPTION_PAGE_HILOS_BILLING_PAYMENTS = 'subscription_page_hilos_billing_payments';

    /** Subscription signal for Hilos billing refunds page. */
    public const string SUBSCRIPTION_PAGE_HILOS_BILLING_REFUNDS = 'subscription_page_hilos_billing_refunds';

    /** Subscription signal for Hilos change log overview. */
    public const string SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG = 'subscription_page_hilos_change_log';

    /** Subscription signal for Hilos change log feed. */
    public const string SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_FEED = 'subscription_page_hilos_change_log_feed';

    /** Subscription signal for Hilos change log noisy columns. */
    public const string SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_NOISY = 'subscription_page_hilos_change_log_noisy';

    /** Subscription signal for Hilos change log archive. */
    public const string SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_ARCHIVE = 'subscription_page_hilos_change_log_archive';

    /** Subscription signal for Hilos change log tables list. */
    public const string SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLES = 'subscription_page_hilos_change_log_tables';

    /** Subscription signal for Hilos change log table detail. */
    public const string SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE = 'subscription_page_hilos_change_log_table';

    /** Subscription signal for Hilos change log table columns. */
    public const string SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE_COLUMNS = 'subscription_page_hilos_change_log_table_columns';

    /** Subscription signal for Hilos change log table triggers. */
    public const string SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE_TRIGGERS = 'subscription_page_hilos_change_log_table_triggers';

    /** Subscription signal for Hilos change log table history. */
    public const string SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE_HISTORY = 'subscription_page_hilos_change_log_table_history';

    /** Client → server: read a receipt and one bounded portion of its full entries. */
    public const string HILOS_CHANGE_LOG_RECEIPT_READ = 'hilos_change_log_receipt_read';

    /** Client → server: read a full journal entry written without a receipt. */
    public const string HILOS_CHANGE_LOG_ENTRY_READ = 'hilos_change_log_entry_read';

    /** Client → server: set the change log retention term. */
    public const string HILOS_CHANGE_LOG_RETENTION_SET = 'hilos_change_log_retention_set';

    /** Settings library answer routed back to the change log overview. */
    public const string HILOS_CHANGE_LOG_SETTING_WRITE_DONE = 'hilos_change_log_setting_write_done';

    /** Client → Archive page: request that an archived journal month return to the database. */
    public const string HILOS_CHANGE_LOG_BATCH_RETURN = 'hilos_change_log_batch_return';

    /** Archive owner → Archive page: report whether the request to return a journal month was accepted. */
    public const string HILOS_CHANGE_LOG_BATCH_RETURN_DONE = 'hilos_change_log_batch_return_done';

    /** Client → Archive page: send a returned journal month back to the archive. */
    public const string HILOS_CHANGE_LOG_BATCH_SEND_BACK = 'hilos_change_log_batch_send_back';

    /** Archive owner → Archive page: report whether night protection was lifted for a returned journal month. */
    public const string HILOS_CHANGE_LOG_BATCH_SEND_BACK_DONE = 'hilos_change_log_batch_send_back_done';

    /** Wire signal name for incremental table row mutations. */
    public const string TABLE_MUTATION = 'table_mutation';

    // ── Hilos users admin: single-user actions + acks (client ↔ server) ──
    /** Client → server: rename the displayed user (handled on the HILOS_USER page). */
    public const string HILOS_USER_UPDATE = 'hilos_user_update';

    /** Client → server: merge another account into the displayed user (handled on the HILOS_USER page). */
    public const string HILOS_USER_MERGE = 'hilos_user_merge';

    /** Client → server: cancel preparation of an existing merge before transfer on the HILOS_USER page. */
    public const string HILOS_USER_MERGE_CANCEL = 'hilos_user_merge_cancel';

    /** Client → server: set administrator rights on the HILOS_USER page. */
    public const string HILOS_USER_ADMIN_SET = 'hilos_user_admin_set';

    /** Client → server: set account blocking on the HILOS_USER page. */
    public const string HILOS_USER_BLOCK_SET = 'hilos_user_block_set';

    /** Client → server: set scheduled account deletion on the HILOS_USER page. */
    public const string HILOS_USER_DELETION_SET = 'hilos_user_deletion_set';

    /** Server → initiator: hilos_user_update succeeded. */
    public const string HILOS_USER_UPDATE_SUCCESS = 'hilos_user_update_success';

    /** Server → initiator: hilos_user_update failed (carries a reason text). */
    public const string HILOS_USER_UPDATE_FAIL = 'hilos_user_update_fail';

    /**
     * Admin page → users library: rename this person (HIL-771).
     *
     * The write half of {@see self::HILOS_USER_UPDATE}, split off from it because the two
     * halves belong to different owners: WHO may rename is the page's ADMIN level, which an
     * agent action carries no equivalent of, and the account row is the library's. So the page
     * keeps the submit and forwards the work here. Carried by {@see AdminRenameSignalData},
     * which brings the waiting admin and the person doing the renaming along.
     */
    public const string HILOS_USER_ADMIN_RENAME = 'hilos_user_admin_rename';

    /**
     * Users library → admin page: the rename is done, or it is refused (HIL-771).
     *
     * The way back for {@see self::HILOS_USER_ADMIN_RENAME} and only for it: the page turns it
     * into the {@see self::HILOS_USER_UPDATE_SUCCESS} or {@see self::HILOS_USER_UPDATE_FAIL}
     * ack its own surface has always listened for. Carried by {@see HandoverAnswerSignalData}.
     */
    public const string HILOS_USER_ADMIN_RENAME_DONE = 'hilos_user_admin_rename_done';

    /**
     * Users library → the person's agent: give this person that name (HIL-1404).
     *
     * The library judged who may rename and keeps what follows; the name and its journal row are
     * written by the agent of the person, in one transaction. Carried by
     * {@see UserRenameSignalData}, an ask of the handover form, so the write is stamped with
     * whoever pressed the button.
     */
    public const string HILOS_USER_RENAME = 'hilos_user_rename';

    /**
     * The person's agent → users library: the name is written, or why not (HIL-1404).
     *
     * Carries the ask back untouched beside the journal row, so the library tells the person,
     * runs the project's hook and answers whoever waits without remembering anything between the
     * hops. Carried by {@see UserRenameDoneSignalData}.
     */
    public const string HILOS_USER_RENAME_DONE = 'hilos_user_rename_done';

    /**
     * Sessions library → the person's agent: write the admin flag the card asked for (HIL-1404).
     *
     * The library judged the request - the confirmation step, the own rights, the last
     * administrator - and the agent writes it. Carried by {@see UserAdminWriteSignalData}, an ask
     * of the handover form.
     */
    public const string HILOS_USER_ADMIN_WRITE = 'hilos_user_admin_write';

    /**
     * The person's agent → sessions library: the admin flag is written, or why not (HIL-1404).
     *
     * The library tells the person's open tabs and answers the card. Carried by
     * {@see UserAdminWriteDoneSignalData}.
     */
    public const string HILOS_USER_ADMIN_WRITE_DONE = 'hilos_user_admin_write_done';

    /**
     * Sessions library → the person's agent: write the admin flag an operator's command asked for (HIL-1404).
     *
     * Apart from {@see self::HILOS_USER_ADMIN_WRITE} because a command has no connection to stamp
     * the write with: it carries the command's correlation id instead. Carried by
     * {@see UserAdminCommandSignalData}.
     */
    public const string HILOS_USER_ADMIN_COMMAND = 'hilos_user_admin_command';

    /**
     * The person's agent → sessions library: the command's admin flag is written, or why not (HIL-1404).
     *
     * The library binds the session or tells the tabs, then answers the parked command. Carried by
     * {@see UserAdminCommandDoneSignalData}.
     */
    public const string HILOS_USER_ADMIN_COMMAND_DONE = 'hilos_user_admin_command_done';

    /**
     * Sessions holder → users library: create the first administrator.
     * Carried by {@see UserAdminCreateSignalData}; answered under HILOS_USER_ADMIN_CREATE_DONE.
     */
    public const string HILOS_USER_ADMIN_CREATE = 'hilos_user_admin_create';

    /**
     * Users library → sessions holder: creation outcome carried by {@see UserAdminCreateDoneSignalData}.
     * The holder binds the anonymous session and answers the parked command.
     */
    public const string HILOS_USER_ADMIN_CREATE_DONE = 'hilos_user_admin_create_done';

    /**
     * Sessions library → the person's agent: write the block flag the card asked for (HIL-1404).
     *
     * Carried by {@see UserBlockWriteSignalData}, an ask of the handover form.
     */
    public const string HILOS_USER_BLOCK_WRITE = 'hilos_user_block_write';

    /**
     * Coordinator → the person's agent: write the person's theme choice (HIL-1427).
     *
     * Carried by {@see UserThemePickWriteSignalData}, an ask of the handover form. The agent
     * answers under the replySignal carried by the ask; the coordinator owns that signal name.
     */
    public const string HILOS_USER_THEME_PICK_WRITE = 'hilos_user_theme_pick_write';

    /**
     * The person's agent → users library: conditional theme adoption succeeded or was refused (HIL-1429).
     *
     * Carried by {@see UserThemePickWriteDoneSignalData}; completes the quiet browser action.
     */
    public const string HILOS_USER_THEME_PICK_ADOPT_DONE = 'hilos_user_theme_pick_adopt_done';

    /**
     * The person's agent → users library: explicit theme choice succeeded or was refused (HIL-1437).
     *
     * Carried by {@see UserThemePickWriteDoneSignalData}; resumes the initiating browser action.
     */
    public const string HILOS_USER_THEME_PICK_DONE = 'hilos_user_theme_pick_done';

    /**
     * Coordinator → the person's agent: write an exact time zone or reset to Automatic (HIL-1580).
     *
     * Carried by {@see UserTimeZoneWriteSignalData}; the owner answers under the ask's replySignal.
     * Sent when a person chooses a time zone in the browser (HIL-1593).
     */
    public const string HILOS_USER_TIME_ZONE_WRITE = 'hilos_user_time_zone_write';

    /**
     * The person's agent → users library: the time zone is written, or why it was refused (HIL-1580).
     *
     * Carried by {@see UserTimeZoneWriteDoneSignalData}; resumes the coordinator's waiting action.
     */
    public const string HILOS_USER_TIME_ZONE_WRITE_DONE = 'hilos_user_time_zone_write_done';

    /**
     * Coordinator → the person's agent: write an exact language and optional locale (HIL-2298).
     *
     * Carried by {@see UserLanguageWriteSignalData}; the owner answers under the ask's replySignal.
     * Sent when a person chooses a language in the browser (HIL-2304).
     */
    public const string HILOS_USER_LANGUAGE_WRITE = 'hilos_user_language_write';

    /**
     * The person's agent → users library: the language is written, or why it was refused (HIL-2298).
     *
     * Carried by {@see UserLanguageWriteDoneSignalData}; resumes the coordinator's waiting action.
     */
    public const string HILOS_USER_LANGUAGE_WRITE_DONE = 'hilos_user_language_write_done';

    /**
     * Sessions library → the person at the keyboard's agent: remember the usable zone a browser named (HIL-1582).
     *
     * Sent on every connection and every sign-in that brings a usable zone, a repeat included: an
     * earlier frame may not have arrived. Carried by {@see UserLastBrowserTimeZoneWriteSignalData}; a
     * background write that nobody waits on, so no answer comes back.
     */
    public const string HILOS_USER_LAST_BROWSER_TIME_ZONE_WRITE = 'hilos_user_last_browser_time_zone_write';

    /**
     * Users library → the person's agent: remember the name reported for the captured OAuth identity.
     *
     * Carried by {@see UserIdentityProviderNameWriteSignalData}; a background report without an answer.
     */
    public const string HILOS_USER_IDENTITY_PROVIDER_NAME_WRITE = 'hilos_user_identity_provider_name_write';

    /**
     * The person's agent → sessions library: the block flag is written, or why not (HIL-1404).
     *
     * The library ends the blocked person's sessions only now, because the pass that ends them
     * reads the written flag. Carried by {@see UserBlockWriteDoneSignalData}.
     */
    public const string HILOS_USER_BLOCK_WRITE_DONE = 'hilos_user_block_write_done';

    /**
     * Users library → the person's agent: store a fresh hash of the password that just signed in (HIL-1405).
     *
     * Sent only when the stored hash was written under parameters that are no longer current; the
     * sign-in goes on once the agent answers. The frame carries the hash, never the password.
     * Carried by {@see UserPasswordRehashSignalData}, an ask of the handover form.
     */
    public const string HILOS_USER_PASSWORD_REHASH = 'hilos_user_password_rehash';

    /**
     * The person's agent → users library: the fresh password hash is written, or why not (HIL-1405).
     *
     * The library signs the person in. Carried by {@see UserPasswordRehashDoneSignalData}.
     */
    public const string HILOS_USER_PASSWORD_REHASH_DONE = 'hilos_user_password_rehash_done';

    /**
     * Users library → the person's agent: mark the password on an address a letter just proved (HIL-1405).
     *
     * Sent only when the proven address carries a password not yet verified. Carried by
     * {@see UserAddressVerifySignalData}, an ask of the handover form.
     */
    public const string HILOS_USER_ADDRESS_VERIFY = 'hilos_user_address_verify';

    /**
     * The person's agent → users library: the password on the address is verified, or why not (HIL-1405).
     *
     * The library signs the person in. Carried by {@see UserAddressVerifyDoneSignalData}.
     */
    public const string HILOS_USER_ADDRESS_VERIFY_DONE = 'hilos_user_address_verify_done';

    /**
     * Users library → the person's agent: a passkey signed, record its counter and its use (HIL-1405).
     *
     * One frame for a sign-in by passkey and for a protected step confirmed with one; the agent
     * checks the counter again before it writes. Carried by {@see UserPasskeyUseSignalData}, an
     * ask of the handover form.
     */
    public const string HILOS_USER_PASSKEY_USE = 'hilos_user_passkey_use';

    /**
     * The person's agent → users library: the passkey's use is recorded, or why not (HIL-1405).
     *
     * The library signs the person in or records the confirmed step. An ordinary invalid-use
     * refusal reads as the generic passkey failure; an erasing-account refusal keeps its reason
     * and is marked separately by `erasing`. Carried by {@see UserPasskeyUseDoneSignalData}.
     */
    public const string HILOS_USER_PASSKEY_USE_DONE = 'hilos_user_passkey_use_done';

    /**
     * Users library → the person's agent: store the password set through recovery (HIL-1405).
     *
     * Carried by {@see UserPasswordResetSignalData}, an ask of the handover form.
     */
    public const string HILOS_USER_PASSWORD_RESET = 'hilos_user_password_reset';

    /**
     * The person's agent → users library: the recovered password is written, or why not (HIL-1405).
     *
     * The library tells the sessions holder the password changed. Carried by
     * {@see UserPasswordResetDoneSignalData}.
     */
    public const string HILOS_USER_PASSWORD_RESET_DONE = 'hilos_user_password_reset_done';

    /**
     * Users library → the person's agent: store the password changed in the profile (HIL-1405).
     *
     * Carried by {@see UserPasswordChangeSignalData}, an ask of the handover form.
     */
    public const string HILOS_USER_PASSWORD_CHANGE = 'hilos_user_password_change';

    /**
     * The person's agent → users library: the changed password is written, or why not (HIL-1405).
     *
     * The library clears the reset codes, tells the tabs, ends the other sessions if the person asked
     * to, and closes the step; the agent took the other browsers' trust away before it wrote the
     * password (HIL-1407). Carried by {@see UserPasswordChangeDoneSignalData}.
     */
    public const string HILOS_USER_PASSWORD_CHANGE_DONE = 'hilos_user_password_change_done';

    /**
     * Users library → the person's agent: move the account's sign-in rows to a new address (HIL-1405).
     *
     * Carried by {@see UserEmailChangeSignalData}, an ask of the handover form.
     */
    public const string HILOS_USER_EMAIL_CHANGE = 'hilos_user_email_change';

    /**
     * The person's agent → users library: the address is moved, or why not (HIL-1405).
     *
     * The library mails both addresses and closes the step. Carried by
     * {@see UserEmailChangeDoneSignalData}.
     */
    public const string HILOS_USER_EMAIL_CHANGE_DONE = 'hilos_user_email_change_done';

    /**
     * Users library → the person's agent: remove one of the person's sign-in methods (HIL-1405).
     *
     * A passkey method goes with its key, the key first. Carried by
     * {@see UserIdentityUnlinkSignalData}, an ask of the handover form.
     */
    public const string HILOS_USER_IDENTITY_UNLINK = 'hilos_user_identity_unlink';

    /**
     * The person's agent → users library: the sign-in method is removed, or why not (HIL-1405).
     *
     * The library answers the profile. Carried by {@see UserIdentityUnlinkDoneSignalData}.
     */
    public const string HILOS_USER_IDENTITY_UNLINK_DONE = 'hilos_user_identity_unlink_done';

    /**
     * Users library → the person's agent: check a second-factor code, the check being the write (HIL-1406).
     *
     * One frame for every place a code proves the person - the code step of a sign-in, starting
     * another app, showing and renewing the backup codes, the confirmation of an operation: an app
     * code takes its step, a backup code burns, a wrong app code is counted and may lock. Carried
     * by {@see UserSecondFactorProveSignalData}, an ask of the handover form.
     */
    public const string HILOS_USER_SECOND_FACTOR_PROVE = 'hilos_user_second_factor_prove';

    /**
     * The person's agent → users library: the code proved the person, or why not (HIL-1406).
     *
     * Says whether a code was checked and missed, whether that miss put the lock, and whether a
     * standing removal was canceled, so the library tells the holder, mails and continues the
     * action the ask names. Carried by {@see UserSecondFactorProveDoneSignalData}.
     */
    public const string HILOS_USER_SECOND_FACTOR_PROVE_DONE = 'hilos_user_second_factor_prove_done';

    /**
     * Users library → the person's agent: confirm the unfinished enrolment with its first code (HIL-1406).
     *
     * Carried by {@see UserSecondFactorEnrollConfirmSignalData}, an ask of the handover form.
     */
    public const string HILOS_USER_SECOND_FACTOR_ENROLL_CONFIRM = 'hilos_user_second_factor_enroll_confirm';

    /**
     * The person's agent → users library: the app is connected, or why not (HIL-1406).
     *
     * The library issues the backup codes when the app is the person's first. Carried by
     * {@see UserSecondFactorEnrollConfirmDoneSignalData}.
     */
    public const string HILOS_USER_SECOND_FACTOR_ENROLL_CONFIRM_DONE = 'hilos_user_second_factor_enroll_confirm_done';

    /**
     * Users library → the person's agent: disconnect an app, the last one taking the factor with it (HIL-1406).
     *
     * Carried by {@see UserSecondFactorRemoveSignalData}, an ask of the handover form.
     */
    public const string HILOS_USER_SECOND_FACTOR_REMOVE = 'hilos_user_second_factor_remove';

    /**
     * The person's agent → users library: the app is disconnected, or why not (HIL-1406).
     *
     * The library tells the session holder when the factor went whole. Carried by
     * {@see UserSecondFactorRemoveDoneSignalData}.
     */
    public const string HILOS_USER_SECOND_FACTOR_REMOVE_DONE = 'hilos_user_second_factor_remove_done';

    /**
     * Users library → the person's agent: cancel a standing removal of the factor (HIL-1406).
     *
     * From the profile or from the "it was not me" link. Carried by
     * {@see UserSecondFactorResetCancelSignalData}, an ask of the handover form.
     */
    public const string HILOS_USER_SECOND_FACTOR_RESET_CANCEL = 'hilos_user_second_factor_reset_cancel';

    /**
     * The person's agent → users library: the removal is canceled, or was not standing (HIL-1406).
     *
     * Carried by {@see UserSecondFactorResetCancelDoneSignalData}.
     */
    public const string HILOS_USER_SECOND_FACTOR_RESET_CANCEL_DONE = 'hilos_user_second_factor_reset_cancel_done';

    /**
     * Users library → the person's agent: store the removal wait the person chose (HIL-1406).
     *
     * Carried by {@see UserSecondFactorWaitWriteSignalData}, an ask of the handover form.
     */
    public const string HILOS_USER_SECOND_FACTOR_WAIT_WRITE = 'hilos_user_second_factor_wait_write';

    /**
     * The person's agent → users library: the removal wait is stored, or why not (HIL-1406).
     *
     * Carried by {@see UserSecondFactorWaitWriteDoneSignalData}.
     */
    public const string HILOS_USER_SECOND_FACTOR_WAIT_WRITE_DONE = 'hilos_user_second_factor_wait_write_done';

    /**
     * Users library → the person's agent: a removal's moment came, carry it out (HIL-1406).
     *
     * Sent by the library's sweep; a frame repeated before the answer does nothing. Carried by
     * {@see UserSecondFactorResetDueSignalData}.
     */
    public const string HILOS_USER_SECOND_FACTOR_RESET_DUE = 'hilos_user_second_factor_reset_due';

    /**
     * The person's agent → users library: the removal is carried out, or no longer stood (HIL-1406).
     *
     * Carried by {@see UserSecondFactorResetDueDoneSignalData}.
     */
    public const string HILOS_USER_SECOND_FACTOR_RESET_DUE_DONE = 'hilos_user_second_factor_reset_due_done';

    /**
     * Users library → the person's agent: mark a waiting removal reminded (HIL-1406).
     *
     * Sent by the library's sweep; the mark is conditional, so a repeated frame marks nothing.
     * Carried by {@see UserSecondFactorResetRemindSignalData}.
     */
    public const string HILOS_USER_SECOND_FACTOR_RESET_REMIND = 'hilos_user_second_factor_reset_remind';

    /**
     * The person's agent → users library: the removal is marked reminded, or was not owed one (HIL-1406).
     *
     * The library mails the reminder only on a mark. Carried by
     * {@see UserSecondFactorResetRemindDoneSignalData}.
     */
    public const string HILOS_USER_SECOND_FACTOR_RESET_REMIND_DONE = 'hilos_user_second_factor_reset_remind_done';

    /**
     * Users library → the person's agent: lift the app-code lock an operator's command asked to lift (HIL-1406).
     *
     * Carried by {@see UserSecondFactorUnlockSignalData}.
     */
    public const string HILOS_USER_SECOND_FACTOR_UNLOCK = 'hilos_user_second_factor_unlock';

    /**
     * The person's agent → users library: the lock is lifted, or why not (HIL-1406).
     *
     * The library answers the parked command. Carried by {@see UserSecondFactorUnlockDoneSignalData}.
     */
    public const string HILOS_USER_SECOND_FACTOR_UNLOCK_DONE = 'hilos_user_second_factor_unlock_done';

    /**
     * Replaces the person's unfinished enrollment atomically at its owner.
     *
     * @see UserSecondFactorEnrollStartSignalData
     */
    public const string HILOS_USER_SECOND_FACTOR_ENROLL_START = 'hilos_user_second_factor_enroll_start';

    /**
     * Committed enrollment material or a refusal, returned only to the requesting library.
     *
     * @see UserSecondFactorEnrollStartDoneSignalData
     */
    public const string HILOS_USER_SECOND_FACTOR_ENROLL_START_DONE = 'hilos_user_second_factor_enroll_start_done';

    /**
     * Replaces the person's backup-code set atomically at its owner.
     *
     * @see UserSecondFactorCodesIssueSignalData
     */
    public const string HILOS_USER_SECOND_FACTOR_CODES_ISSUE = 'hilos_user_second_factor_codes_issue';

    /**
     * Committed display codes or a refusal, returned only to the requesting library.
     *
     * @see UserSecondFactorCodesIssueDoneSignalData
     */
    public const string HILOS_USER_SECOND_FACTOR_CODES_ISSUE_DONE = 'hilos_user_second_factor_codes_issue_done';

    /**
     * Requests a delayed second-factor reset at the personal owner.
     *
     * @see UserSecondFactorResetRequestSignalData
     */
    public const string HILOS_USER_SECOND_FACTOR_RESET_REQUEST = 'hilos_user_second_factor_reset_request';

    /**
     * Committed reset id and epoch milliseconds, or a refusal; never a cancel token.
     *
     * @see UserSecondFactorResetRequestDoneSignalData
     */
    public const string HILOS_USER_SECOND_FACTOR_RESET_REQUEST_DONE = 'hilos_user_second_factor_reset_request_done';

    /**
     * Test-only users library → the person's agent: forget later acceptances of a document (HIL-1899).
     *
     * Carried by {@see UserLegalHoldForgetSignalData}.
     */
    public const string HILOS_USER_LEGAL_HOLD_FORGET = 'hilos_user_legal_hold_forget';

    /**
     * Test-only person's agent → users library: later acceptances are removed, or why not (HIL-1899).
     *
     * The library checks the result and answers the command. Carried by {@see UserLegalHoldForgetDoneSignalData}.
     */
    public const string HILOS_USER_LEGAL_HOLD_FORGET_DONE = 'hilos_user_legal_hold_forget_done';

    /**
     * Users library → the confirming person's agent: record the confirmation a password or a code proved (HIL-1407).
     *
     * The library checked the proof; the agent clears the person's expired confirmations, records
     * this one on the browser and tells every tab of it. Carried by {@see UserStepUpRecordSignalData},
     * an ask of the handover form.
     */
    public const string HILOS_USER_STEP_UP_RECORD = 'hilos_user_step_up_record';

    /**
     * The confirming person's agent → users library: the confirmation is recorded, or why not (HIL-1407).
     *
     * The library answers the browser action. Carried by {@see UserStepUpRecordDoneSignalData}.
     */
    public const string HILOS_USER_STEP_UP_RECORD_DONE = 'hilos_user_step_up_record_done';

    /**
     * Sessions library → the person's agent: credit the data copy to a blocked person whose sign-in was refused (HIL-1407).
     *
     * The proof of the refused sign-in confirms the copy of the person's data in that browser. The
     * holder does not wait: the refusal and the card are answered at once. Carried by
     * {@see UserStepUpCreditSignalData}.
     */
    public const string HILOS_USER_STEP_UP_CREDIT = 'hilos_user_step_up_credit';

    /**
     * The person's agent → sessions library: the credit is recorded, or why not (HIL-1407).
     *
     * Only a refusal is read, into the holder's log. Carried by {@see UserStepUpCreditDoneSignalData}.
     */
    public const string HILOS_USER_STEP_UP_CREDIT_DONE = 'hilos_user_step_up_credit_done';

    /**
     * Sessions library → the person's agent: browsers whose sessions were ended no longer skip the second factor (HIL-1407).
     *
     * Sent once the holder has ended the sessions and answered the browser - one browser for "end
     * this session", every browser of the person but one for "end the other sessions". Carried by
     * {@see UserBrowserTrustRevokeSignalData}.
     */
    public const string HILOS_USER_BROWSER_TRUST_REVOKE = 'hilos_user_browser_trust_revoke';

    /**
     * The person's agent → sessions library: the trust is taken away, or why not (HIL-1407).
     *
     * Only a refusal is read, into the holder's log. Carried by {@see UserBrowserTrustRevokeDoneSignalData}.
     */
    public const string HILOS_USER_BROWSER_TRUST_REVOKE_DONE = 'hilos_user_browser_trust_revoke_done';

    /**
     * Sessions library → the person's agent: extend the standing trust of this browser to the moment it was confirmed (HIL-1907).
     *
     * Sent when the second factor is confirmed with "trust this browser" and the pair of the browser
     * and the person already stands - live, expired or cut by a restriction. The holder only creates
     * a missing pair; the person's agent extends a standing one and applies the stored restrictions.
     * Carried by {@see UserBrowserTrustRenewSignalData}.
     */
    public const string HILOS_USER_BROWSER_TRUST_RENEW = 'hilos_user_browser_trust_renew';

    /**
     * The person's agent → sessions library: the trust is extended, there is no pair to extend, or why not (HIL-1907).
     *
     * The request comes back whole. The holder reads a refusal into its log and a missing pair from
     * renewed being false. Carried by {@see UserBrowserTrustRenewDoneSignalData}.
     */
    public const string HILOS_USER_BROWSER_TRUST_RENEW_DONE = 'hilos_user_browser_trust_renew_done';

    /**
     * Any agent → the person's agent: apply the stored trust restrictions to the person's trusts (HIL-1900).
     *
     * Sent because of one restriction; the agent applies every restriction saved since the person's
     * earliest grant, in one transaction, and answers under the reply name the frame carries - each
     * kind of sender names its own. A folded account answers too and stops after it. An ok answer
     * means that at the agent's commit no trust of the person breaks a restriction with an id up to
     * the one asked for: none still under a restriction of 0 days, none running past the limit of a
     * restriction saved no earlier than its last grant. Carried by
     * {@see UserSecondFactorTrustRestrictSignalData}, answered by {@see UserSecondFactorTrustRestrictDoneSignalData}.
     *
     * The sender in the framework is the trust restriction sweep of the sessions holder
     * ({@see SecondFactorTrustRestrictionSweep}, HIL-1901): it sends the frame, naming the last
     * restriction saved, to every person who still owes one, and is answered under
     * {@see self::HILOS_USER_SECOND_FACTOR_TRUST_RESTRICT_DONE}.
     */
    public const string HILOS_USER_SECOND_FACTOR_TRUST_RESTRICT = 'hilos_user_second_factor_trust_restrict';

    /**
     * The person's agent → the sessions holder: the answer to the frame the trust restriction sweep
     * sent (HIL-1901).
     *
     * An ok answer lets the sweep stop waiting for the person; a refusal is written into the holder's
     * log, and the person is asked again by a later pass. Carried by
     * {@see UserSecondFactorTrustRestrictDoneSignalData}.
     */
    public const string HILOS_USER_SECOND_FACTOR_TRUST_RESTRICT_DONE = 'hilos_user_second_factor_trust_restrict_done';

    /**
     * Users library → the person's agent: cancel a standing request to delete the account (HIL-1409).
     *
     * The library started the request; the agent cancels it if it still stands. Carried by
     * {@see UserAccountDeletionCancelSignalData}, an ask of the handover form.
     */
    public const string HILOS_USER_ACCOUNT_DELETION_CANCEL = 'hilos_user_account_deletion_cancel';

    /**
     * The person's agent → users library: the request is canceled, or was not standing (HIL-1409).
     *
     * The library continues and answers. Carried by {@see UserAccountDeletionCancelDoneSignalData}.
     */
    public const string HILOS_USER_ACCOUNT_DELETION_CANCEL_DONE = 'hilos_user_account_deletion_cancel_done';

    /**
     * Users library → the person's agent: set the profile photo from a published file (HIL-1409).
     *
     * Sent once the file is published. Carried by {@see UserPhotoPutSignalData}, an ask of the handover form.
     */
    public const string HILOS_USER_PHOTO_PUT = 'hilos_user_photo_put';

    /**
     * The person's agent → users library: the photo is set, or why not (HIL-1409).
     *
     * The former file, when there was one, comes back for the library to release. Carried by
     * {@see UserPhotoPutDoneSignalData}.
     */
    public const string HILOS_USER_PHOTO_PUT_DONE = 'hilos_user_photo_put_done';

    /**
     * Users library → the person's agent: remove the profile photo (HIL-1409).
     *
     * Carried by {@see UserPhotoRemoveSignalData}, an ask of the handover form.
     */
    public const string HILOS_USER_PHOTO_REMOVE = 'hilos_user_photo_remove';

    /**
     * The person's agent → users library: the photo is removed, or why not (HIL-1409).
     *
     * The file of the photo that was removed comes back for the library to release. Carried by
     * {@see UserPhotoRemoveDoneSignalData}.
     */
    public const string HILOS_USER_PHOTO_REMOVE_DONE = 'hilos_user_photo_remove_done';

    /**
     * Notifications library → the person's agent: mark one notification read, or all of them (HIL-1408).
     *
     * Carried by {@see UserNotificationReadSignalData}.
     */
    public const string HILOS_USER_NOTIFICATION_READ = 'hilos_user_notification_read';

    /** Notifications library to the personal owner: remove one terminal test notification. */
    public const string HILOS_USER_NOTIFICATION_TEST_CLEANUP = 'hilos_user_notification_test_cleanup';

    /**
     * Notifications library → the person's agent: turn one channel on or off (HIL-1408).
     *
     * Carried by {@see UserNotificationChannelSetSignalData}.
     */
    public const string HILOS_USER_NOTIFICATION_CHANNEL_SET = 'hilos_user_notification_channel_set';

    /**
     * Notifications library → the personal owner: renew a captured push device (HIL-1905).
     *
     * Carried by {@see UserPushSubscribeSignalData}.
     */
    public const string HILOS_USER_PUSH_SUBSCRIBE = 'hilos_user_push_subscribe';

    /**
     * Notifications library → the person's agent: drop this browser's push subscription by its address (HIL-1408).
     *
     * Carried by {@see UserPushUnsubscribeSignalData}.
     */
    public const string HILOS_USER_PUSH_UNSUBSCRIBE = 'hilos_user_push_unsubscribe';

    /**
     * Notifications library → the person's agent: remove one push device by its id (HIL-1408).
     *
     * Carried by {@see UserPushRemoveSignalData}.
     */
    public const string HILOS_USER_PUSH_REMOVE = 'hilos_user_push_remove';

    /**
     * Push delivery channel → the person's agent: the transport said this device's endpoint is dead (HIL-1895).
     *
     * Carried by {@see UserPushEndpointGoneSignalData}. Not answered.
     */
    public const string HILOS_USER_PUSH_ENDPOINT_GONE = 'hilos_user_push_endpoint_gone';

    /**
     * Notifications library → the prior personal owner: release this browser's push endpoint (HIL-1906).
     *
     * Another person subscribes the same browser; its owner removes its own row so the endpoint is free.
     * Carried by {@see UserPushReleaseSignalData}.
     */
    public const string HILOS_USER_PUSH_RELEASE = 'hilos_user_push_release';

    /**
     * The prior personal owner → notifications library: the endpoint is released, or why not (HIL-1906).
     *
     * The request comes back whole for the library to resume the waiting subscribe. Carried by
     * {@see UserPushReleaseDoneSignalData}.
     */
    public const string HILOS_USER_PUSH_RELEASE_DONE = 'hilos_user_push_release_done';

    /**
     * The person's agent → notifications library: the write landed, or why not (HIL-1408).
     *
     * The agent sends it and does not receive it. Carried by {@see HandoverAnswerSignalData}.
     */
    public const string HILOS_USER_NOTIFICATION_WRITE_DONE = 'hilos_user_notification_write_done';

    // ── Hilos settings admin: table mutation actions (client → server) ──
    /** Client → server: add a setting override on the HILOS_SETTINGS page. */
    public const string SETTING_ADD = 'setting_add';

    /** Client → server: update a setting value on the HILOS_SETTINGS page. */
    public const string SETTING_UPDATE = 'setting_update';

    /** Client → server: delete an orphan setting on the HILOS_SETTINGS page. */
    public const string SETTING_DELETE = 'setting_delete';

    /** Client → server: reset a cataloged setting back to its catalog default on the HILOS_SETTINGS page. */
    public const string SETTING_RESET = 'setting_reset';

    /** Client → server: apply a named setting preset of the page's group. */
    public const string SETTING_PRESET_APPLY = 'setting_preset_apply';

    // ── Hilos backup admin: list-page actions (client → server) ──
    /** Client → server: start a backup with a chosen scope on the HILOS_BACKUP page. */
    public const string BACKUP_CREATE = 'backup_create';

    /** Client → server: delete a stored backup on the HILOS_BACKUP page. */
    public const string BACKUP_DELETE = 'backup_delete';

    /** Client → server: delete the marked backups, or every one matching a filter, as one bulk run. */
    public const string BACKUP_BULK_DELETE = 'backup_bulk_delete';

    /** Client → server: toggle a stored backup's rotation pin on the HILOS_BACKUP page. */
    public const string BACKUP_SET_KEEP = 'backup_set_keep';

    /**
     * Client → server: restore the named stored backup on the HILOS_BACKUP page (HIL-276).
     *
     * The destructive one, and the only page action the environment can withhold: the
     * button exists everywhere but production, where the page hands out the CLI command
     * instead. The refusal is recomputed on this action all the same — a client is not the
     * source of truth about where it runs.
     */
    public const string BACKUP_RESTORE = 'backup_restore';

    // ── Hilos maintenance section: the verifier circle (client → server) ──
    /**
     * Client -> server: name one more person to the verifier circle from the maintenance
     * section (HIL-1120).
     *
     * Carries the address as the operator typed it and nothing else. Who that address
     * belongs to is resolved on the server against the confirmed identities, and the circle
     * holds one person by one row: an address whose owner is already named under another
     * address is refused rather than added beside it.
     */
    public const string MAINTENANCE_CIRCLE_ADD = 'maintenance_circle_add';

    /**
     * Client -> server: take one person out of the verifier circle from the maintenance
     * section (HIL-1121).
     *
     * Carries the row key the table handed out, not the address shown beside it: what is
     * being removed is a membership, and the key that names it does not change with what the
     * screen happens to display. A key that names no row any more is refused rather than
     * answered with a silent success.
     */
    public const string MAINTENANCE_CIRCLE_REMOVE = 'maintenance_circle_remove';

    /** Browser → Maintenance page: request manual maintenance with an empty payload (HIL-1362). */
    public const string MAINTENANCE_ENABLE = 'maintenance_enable';

    /** Maintenance page → index agent: enter the manual window with server-resolved browser identity (HIL-1362). */
    public const string MAINTENANCE_AGENT_ENABLE = 'maintenance_agent_enable';

    /** Index agent → Maintenance page: confirmed entry, refusal or unconfirmed outcome of the deferred action (HIL-1362). */
    public const string MAINTENANCE_ENABLE_DONE = 'maintenance_enable_done';

    /** Browser → Maintenance page: leave manual maintenance with an empty payload (HIL-1363). */
    public const string MAINTENANCE_DISABLE = 'maintenance_disable';

    /** Maintenance page → index agent: leave the manual window for an admitted administrator (HIL-1363). */
    public const string MAINTENANCE_AGENT_DISABLE = 'maintenance_agent_disable';

    /** Index agent → Maintenance page: confirmed exit, refusal or unconfirmed outcome (HIL-1363). */
    public const string MAINTENANCE_DISABLE_DONE = 'maintenance_disable_done';

    /** Tracked browser action: mint one manual-maintenance code. */
    public const string MAINTENANCE_PASS = 'maintenance_pass';

    /** Maintenance page → index agent: server-resolved browser identity and correlation. */
    public const string MAINTENANCE_AGENT_PASS = 'maintenance_agent_pass';

    /** Index agent → Maintenance page: an addressed outcome, with a clear code only on success. */
    public const string MAINTENANCE_PASS_DONE = 'maintenance_pass_done';

    /** Tracked browser action: mint one restore code (HIL-1679). */
    public const string MAINTENANCE_RESTORE_PASS = 'maintenance_restore_pass';

    /** Tracked browser action: open a restore from the maintenance section (HIL-1679). */
    public const string MAINTENANCE_RESTORE_OPEN = 'maintenance_restore_open';

    /** Tracked browser action: close a restore from the maintenance section (HIL-1679). */
    public const string MAINTENANCE_RESTORE_CLOSE = 'maintenance_restore_close';

    /** Maintenance page → backup agent: which restore control, with server-resolved identity (HIL-1679). */
    public const string MAINTENANCE_AGENT_RESTORE_CONTROL = 'maintenance_agent_restore_control';

    /** Backup agent → Maintenance page: addressed outcome; a clear code only on a successful pass (HIL-1679). */
    public const string MAINTENANCE_RESTORE_CONTROL_DONE = 'maintenance_restore_control_done';

    // ── Hilos backup admin: restore progress (server → the connection that asked) ──
    /**
     * BackupAgent → restore initiator: one snapshot of the restore runtime row.
     *
     * The freeze stops the page's own agent, so the table sends no deltas while a restore
     * runs and the initiator would otherwise watch a spinner that never moves. The agent
     * addresses this frame to the one connection protected mode keeps alive, on every phase
     * change and on the terminal outcome; it carries exactly what the CLI monitor is told, so
     * the two views of one run cannot disagree.
     */
    public const string BACKUP_RESTORE_PROGRESS = 'backup_restore_progress';

    // ── Hilos logs admin: the node that owns the files → the following viewer (WS_USER) ──
    /**
     * {@see LogStoreAgent} → the following viewer: what happened to the file since the last frame (HIL-389).
     *
     * Sent by the node that owns the file straight to the socket, which another node may be
     * holding, without going back through the page: the page has nothing to add and would only be
     * one more place for the frame to be lost.
     *
     * One of four things and never two at once - lines were appended, the file was rotated away
     * and reading restarted, the viewer fell so far behind that the owner jumped to the end, or the
     * follow ended on the owner's side. A tick with nothing to say sends nothing at all. Stamped
     * with the request id of the start, so frames of a follow the viewer has already replaced are
     * recognized and dropped. Carried by {@see LogsLinesAppendedSignalData}.
     */
    public const string LOGS_LINES_APPENDED = 'logs_lines_appended';

    // ── Hilos communications admin: channel-config actions (client → server) ──
    /**
     * Client → server: write one channel config field's settings override.
     *
     * Owned by the channel page; the hub's enablement toggle sends this same action
     * with the `enabled` field so a single owner routes both surfaces (an action name
     * is globally unique to one page).
     */
    public const string COMMUNICATIONS_CHANNEL_SET = 'communications_channel_set';

    /** Client → server: reset one channel config field to its env/default value. */
    public const string COMMUNICATIONS_CHANNEL_RESET = 'communications_channel_reset';

    /** Client → server: send a test notification narrowed to one channel. */
    public const string COMMUNICATIONS_CHANNEL_TEST = 'communications_channel_test';

    /**
     * Client → server: re-queue one failed channel delivery (HIL-201).
     *
     * Owned by the deliveries page, which only passes it on as
     * {@see self::HILOS_DELIVERY_RETRY}; the channel or shard that owns the row resets it to
     * pending with zero attempts, queues it itself and answers the admin with
     * {@see self::HILOS_DELIVERY_RETRY_DONE}.
     */
    public const string COMMUNICATIONS_DELIVERY_RETRY = 'communications_delivery_retry';

    /** Client → server: store an override for a service key on the Integrations page. */
    public const string INTEGRATIONS_SERVICE_KEY_SET = 'integrations_service_key_set';

    /** Client → server: read the effect of resetting a service key on the Integrations page. */
    public const string INTEGRATIONS_SERVICE_KEY_RESET_INFO = 'integrations_service_key_reset_info';

    /** Client → server: remove a service key override on the Integrations page. */
    public const string INTEGRATIONS_SERVICE_KEY_RESET = 'integrations_service_key_reset';

    // ── Hilos security admin: OAuth provider actions (client → server, HIL-286) ──
    /**
     * Client → server: write one field of one OAuth provider (client id, scope or secret).
     *
     * Owned by the provider page. The secret is accepted and replaced, and its answer
     * carries no value - only that it was written.
     */
    public const string SECURITY_OAUTH_PROVIDER_SET = 'security_oauth_provider_set';

    /** Client → server: take one field of one OAuth provider back to its env/recipe value. */
    public const string SECURITY_OAUTH_PROVIDER_RESET = 'security_oauth_provider_reset';

    // ── Hilos security admin: sign-in methods action (client → server, HIL-427) ──
    /**
     * Client → server: switch one sign-in method on or off.
     *
     * Owned by the sign-in methods page, which rewrites the one list of switched-off methods
     * and asks the settings library to store it.
     */
    public const string SECURITY_SIGN_IN_METHOD_SET = 'security_sign_in_method_set';

    /**
     * Client → server: allow or refuse a passkey as the only way into an account on an unconfirmed address (HIL-1105).
     *
     * Owned by the sign-in methods page, which asks the settings library to store the one
     * yes-or-no setting; the answer comes back under the page's existing write-done name.
     */
    public const string SECURITY_PASSKEY_UNPROVEN_SET = 'security_passkey_unproven_set';

    // ── Hilos security admin: two-factor settings action (client → server, HIL-494) ──
    /**
     * Client → server: write one of the six second-factor settings edited in a dialog.
     *
     * Owned by the two-factor page, which narrows the write to its own keys and asks the
     * settings library to store it; the setting's rule answers a refusal in the dialog.
     */
    public const string SECURITY_2FA_SETTING_SET = 'security_2fa_setting_set';

    /**
     * Client → server: switch one of the two yes-or-no second-factor settings (HIL-1303).
     *
     * Owned by the two-factor page, which narrows the write to its own switches and asks the
     * settings library to store it; turning the second factor off is confirmed by the library.
     */
    public const string SECURITY_2FA_SWITCH_SET = 'security_2fa_switch_set';

    /**
     * Client → server: switch operation-level confirmation on or off.
     *
     * Owned by the step-up operations page (HIL-1204), which checks the operation is declared and
     * asks the settings library to store the list of its side.
     */
    public const string SECURITY_STEP_UP_OPERATION_SET = 'security_step_up_operation_set';

    // ── Hilos security admin: impersonation settings actions (client → server, HIL-1170) ──
    /**
     * Client → server: switch one of the six yes-or-no impersonation settings.
     *
     * Owned by the impersonation page, which narrows the write to its own switches and asks the
     * settings library to store it.
     */
    public const string SECURITY_IMPERSONATION_SWITCH_SET = 'security_impersonation_switch_set';

    /**
     * Client → server: set what may be done inside someone else's account - only look, or act as well.
     *
     * Owned by the impersonation page, which asks the settings library to store it; the setting's
     * rule answers a refusal in the dialog.
     */
    public const string SECURITY_IMPERSONATION_SCOPE_SET = 'security_impersonation_scope_set';

    // ── Hilos profile: second factor (client → server, signed in, HIL-494) ──
    /**
     * Client → server: start connecting an authenticator app. A further app is proven by a code
     * from one connected or a backup code; the answer hands the secret out once.
     */
    public const string PROFILE_SECOND_FACTOR_ENROLL_START = 'profile_second_factor_enroll_start';

    /** Client → server: the first code of the app being connected, and its name; the first app issues backup codes. */
    public const string PROFILE_SECOND_FACTOR_ENROLL_CONFIRM = 'profile_second_factor_enroll_confirm';

    /** Client → server: disconnect an app, proven by a code; the last one takes the whole factor with it. */
    public const string PROFILE_SECOND_FACTOR_REMOVE = 'profile_second_factor_remove';

    /** Client → server: show the backup codes, proven by a code. */
    public const string PROFILE_SECOND_FACTOR_CODES_SHOW = 'profile_second_factor_codes_show';

    /** Client → server: issue a new set of backup codes, proven by a code; the old set dies. */
    public const string PROFILE_SECOND_FACTOR_CODES_RENEW = 'profile_second_factor_codes_renew';

    /** Client → server: choose the removal wait; longer applies at once, shorter after the wait in force. */
    public const string PROFILE_SECOND_FACTOR_RESET_WAIT_SET = 'profile_second_factor_reset_wait_set';

    /** Client → server: ask the delayed removal of the second factor. */
    public const string PROFILE_SECOND_FACTOR_RESET_REQUEST = 'profile_second_factor_reset_request';

    /** Client → server: cancel the removal that stands. */
    public const string PROFILE_SECOND_FACTOR_RESET_CANCEL = 'profile_second_factor_reset_cancel';

    // ── Hilos profile: sign-in methods and email change (client → server, signed in, HIL-1137) ──
    /**
     * Client → server: add the first password to an account with a confirmed email address.
     * An existing password is refused; changing it requires PROFILE_CHANGE_PASSWORD (HIL-300).
     */
    public const string PROFILE_SET_PASSWORD = 'profile_set_password';

    /** Client → server: take one sign-in method off the account; the last one stays. Was the chat's `unlink_identity`. */
    public const string PROFILE_UNLINK_IDENTITY = 'profile_unlink_identity';

    /** Client → server: send a code to a phone the person wants to add as a way in. */
    public const string PROFILE_ADD_SMS_REQUEST = 'profile_add_sms_request';

    /** Client → server: the code that phone received; attaches it as a confirmed way in. */
    public const string PROFILE_ADD_SMS_CONFIRM = 'profile_add_sms_confirm';

    /** Client → server: send a code to the address a password is to be added on, for an account with no confirmed one. */
    public const string PROFILE_ADD_PASSWORD_REQUEST = 'profile_add_password_request';

    /** Client → server: the code that address received and the new password; adds the password on the proven address. */
    public const string PROFILE_ADD_PASSWORD_CONFIRM = 'profile_add_password_confirm';

    /** Client → server: send a code to the address the account holds now, to start changing it (HIL-299). */
    public const string PROFILE_CHANGE_EMAIL_CURRENT_REQUEST = 'profile_change_email_current_request';

    /** Client → server: check the current address's code without spending it. */
    public const string PROFILE_CHANGE_EMAIL_CURRENT_CONFIRM = 'profile_change_email_current_confirm';

    /** Client → server: send a code to the new address, carrying the current address's code. */
    public const string PROFILE_CHANGE_EMAIL_NEW_REQUEST = 'profile_change_email_new_request';

    /** Client → server: prove the new address and move the account onto it. */
    public const string PROFILE_CHANGE_EMAIL_NEW_CONFIRM = 'profile_change_email_new_confirm';

    /** Client → users library: set the acting person's profile name. */
    public const string PROFILE_NAME_SET = 'hilos_profile_name_set';

    /** Client → users library: publish one completed profile photo upload. */
    public const string PROFILE_PHOTO_SET = 'hilos_profile_photo_set';

    /** Client → users library: remove the acting person's profile photo. */
    public const string PROFILE_PHOTO_REMOVE = 'hilos_profile_photo_remove';

    // ── Hilos profile: sign-in methods (server → client, WS_USER, HIL-1137) ──
    /**
     * Server → client: the person's password was added or changed; sent to every tab they have open.
     *
     * A change rewrites only a secret nothing projects, so without it no tab would learn the save
     * landed. Was the chat's `password_updated`.
     */
    public const string PROFILE_PASSWORD_UPDATED = 'profile_password_updated';

    // ── Hilos profile: password change (client → server, signed in, HIL-300) ──
    /** Client → server: open the change; replies with nullable channel and full destination. */
    public const string PROFILE_CHANGE_PASSWORD_OPEN = 'profile_change_password_open';

    /** Client → server: request a password-change code on the server-resolved account address. */
    public const string PROFILE_CHANGE_PASSWORD_CODE_REQUEST = 'profile_change_password_code_request';

    /** Client → server: check the supplied code without spending it. */
    public const string PROFILE_CHANGE_PASSWORD_CODE_CONFIRM = 'profile_change_password_code_confirm';

    /** Client → server: code, newPassword and signOutOthers; spends the proof and changes the password. */
    public const string PROFILE_CHANGE_PASSWORD = 'profile_change_password';

    // ── Hilos logs admin: viewer page actions (client → server) ──
    /**
     * Client → server: read one page of lines from one log file (HIL-757).
     *
     * Owned by the viewer page, which is where the browser is attached - the file itself lives
     * on the node the payload names, and the page forwards the request there rather than
     * answering it. The ack therefore comes from that node, correlated by this action's own
     * request id; the page owes none.
     *
     * The file is named structurally (source, batch stamp, stream) and never as a path, so the
     * browser cannot address the file system. Carried by {@see LogsReadLinesActionDTO}.
     */
    public const string LOGS_READ_LINES = 'logs_read_lines';

    // ── Hilos logs admin: viewer follow actions (client → server) ──
    /**
     * Client → server: start following the end of one live log file (HIL-389).
     *
     * Owned by the viewer page, and the same shape as {@see self::LOGS_READ_LINES}: the file lives
     * on the node the payload names, and the page forwards the request there. It answers with the
     * page of lines a read would have answered with and begins following from exactly that point,
     * because two calls - show me the end, now follow it - would lose whatever was written between
     * them. Returning to the tail from the mockup is this action again, not a third one.
     *
     * A rotated batch is never followed: nobody writes into one. Carried by
     * {@see LogsFollowStartActionDTO}.
     */
    public const string LOGS_FOLLOW_START = 'logs_follow_start';

    /**
     * Client → server: stop following, on the switch going off or the viewer scrolling up (HIL-389).
     *
     * Answered synchronously by the page, unlike the start: removal cannot fail in a way the
     * viewer could act on, and waiting for the owner to confirm would hold a browser in loading
     * for a fact about somebody else. Carried by {@see LogsFollowStopActionDTO}.
     */
    public const string LOGS_FOLLOW_STOP = 'logs_follow_stop';

    // ── Hilos logs admin: rotations page actions (client → server) ──
    /**
     * Client → server: confirm that one rotation batch has been carried off (HIL-483).
     *
     * Owned by the rotations page, and forwarded the way {@see self::LOGS_READ_LINES} is: the fact
     * is a marker file inside the batch directory, so only the node holding that directory can
     * write it, and only it can say whether the batch is still there to be confirmed. The ack
     * comes from that node; the page owes none.
     *
     * The batch is named by its node and its rotation stamp, never by a path — the same rule the
     * viewer's read is named by. Carried by {@see LogsTakeoutConfirmActionDTO}.
     */
    public const string LOGS_TAKEOUT_CONFIRM = 'logs_takeout_confirm';

    /**
     * Client → server: withdraw the word that one rotation batch has been carried off (HIL-759).
     *
     * The twin of {@see self::LOGS_TAKEOUT_CONFIRM}, forwarded the same way and for the same
     * reason: the fact is a marker file inside the batch directory, so only the node holding that
     * directory can take it away, and only it can say whether the batch is still there at all.
     *
     * Its own action and not a flag on the confirmation: the two are checked differently — one
     * refuses a batch the policy protects again, the other refuses nothing but a batch that is
     * gone — and one payload with a direction in it would branch on the node in its first line.
     * Carried by {@see LogsTakeoutUndoActionDTO}.
     */
    public const string LOGS_TAKEOUT_UNDO = 'logs_takeout_undo';

    // ── Hilos sign-in surface: guest commands (client → server) ──
    /** Client → server: look an identifier up while it is typed (public, anonymous-reachable). */
    public const string HILOS_DETECT_IDENTIFIER = 'hilos_detect_identifier';

    /** Client → server: read registration consent (public); reply contains form and current documents. */
    public const string HILOS_LEGAL_CONSENT = 'hilos_legal_consent';

    /**
     * Client → server: read what the "the terms have changed" screen shows (signed in, open while frozen, HIL-500).
     *
     * Payload `{}`; reply `{refusal: 'freeze'|'remind', documents: [{document, standing: 'window'|'lapsed',
     * deadline, held, current, changes, clauses}]}` - every declared document the person has to decide on, in
     * declaration order, with the revision held, the one in force, the changes between them and the clauses in force.
     */
    public const string HILOS_LEGAL_RECONSENT = 'hilos_legal_reconsent';

    /**
     * Client → server: accept the revisions in force the screen showed (signed in, open while frozen, HIL-500).
     *
     * Payload `{acceptedRevisions: {terms?: revisionId, privacy?: revisionId}}`; a tracked reply without a body.
     * Refused under impersonation, for an empty set or an unknown document, and for a revision that is no longer
     * the one in force. The standing catches up by itself - no signal of its own.
     */
    public const string HILOS_LEGAL_ACCEPT = 'hilos_legal_accept';

    /**
     * Client → server: preview the "the terms have changed" screen of one document (public, like the consent, HIL-500).
     *
     * Payload `{document}`; reply `{document, standing, deadline, held, current, changes, clauses}` - the screen
     * as a holder of the previous revision sees it today, with the standing and the held revision null for a
     * first revision.
     */
    public const string HILOS_LEGAL_RECONSENT_PREVIEW = 'hilos_legal_reconsent_preview';

    /** Client → server: email+password login (public, anonymous-reachable). */
    public const string HILOS_LOGIN = 'hilos_login';

    /** Client → server: email+password registration (public, anonymous-reachable). */
    public const string HILOS_REGISTER = 'hilos_register';

    /** Client → server: submit the confirmation code that creates the reserved account (public, anonymous-reachable, HIL-415). */
    public const string HILOS_CONFIRM_REGISTER = 'hilos_confirm_register';

    /** Client → server: resend the confirmation code of a pending registration (public, anonymous-reachable, HIL-415). */
    public const string HILOS_REQUEST_REGISTER_CONFIRM = 'hilos_request_register_confirm';

    /** Client → server: request a password-reset code (public, anonymous-reachable). */
    public const string HILOS_REQUEST_PASSWORD_RESET = 'hilos_request_password_reset';

    /** Client → server: submit a password-reset code, without the new password (public, anonymous-reachable). */
    public const string HILOS_CONFIRM_PASSWORD_RESET = 'hilos_confirm_password_reset';

    /** Client → server: save the new password of an accepted recovery (public, anonymous-reachable, HIL-416). */
    public const string HILOS_COMPLETE_PASSWORD_RESET = 'hilos_complete_password_reset';

    /** Client → server: save the first password of a proved registration, which creates the account (public, anonymous-reachable, HIL-825). */
    public const string HILOS_COMPLETE_REGISTRATION = 'hilos_complete_registration';

    /** Client → server: create the account of a proved registration with no password at all (public, anonymous-reachable, HIL-1008). */
    public const string HILOS_COMPLETE_REGISTRATION_PASSWORDLESS = 'hilos_complete_registration_passwordless';

    /**
     * Client → server: create an account whose way in is the passkey the device just made
     * (public, anonymous-reachable, HIL-1104).
     *
     * The second submit of the guest's passkey door, after {@see HILOS_REGISTRATION_PASSKEY_OPTIONS}.
     * The optional identifier must match the road sealed into the challenge: present for a
     * proven address, absent for an account without an address where the installation allows it.
     */
    public const string HILOS_COMPLETE_REGISTRATION_PASSKEY = 'hilos_complete_registration_passkey';

    /**
     * Client → server: send a one-time login code to a phone over a chosen channel
     * (public, anonymous-reachable, HIL-492).
     *
     * Named after the identifier and not the transport since the code stopped being an
     * SMS by definition: the payload names the channel, and SMS is one entry of a
     * registry the project composes.
     */
    public const string HILOS_REQUEST_PHONE_CODE = 'hilos_request_phone_code';

    /** Client → server: submit a one-time login code for a phone (public, anonymous-reachable). */
    public const string HILOS_CONFIRM_PHONE_CODE = 'hilos_confirm_phone_code';

    /** Client → server: request an email magic-link sign-in token (public, anonymous-reachable). */
    public const string HILOS_REQUEST_MAGIC_LINK = 'hilos_request_magic_link';

    /** Client → server: submit an email magic-link sign-in token (public, anonymous-reachable). */
    public const string HILOS_CONFIRM_MAGIC_LINK = 'hilos_confirm_magic_link';

    /**
     * Client → server: submit the code that rode in the magic-link letter
     * (public, anonymous-reachable, HIL-606).
     *
     * A door of its own rather than the token action given a shorter string: the link and
     * the code are separate challenges with separate attempt ceilings, so one action would
     * force the server to guess which secret it was handed and spend an attempt of both on
     * every guess. Its payload names the code as such - { email, code }.
     */
    public const string HILOS_CONFIRM_MAGIC_LINK_CODE = 'hilos_confirm_magic_link_code';

    /**
     * Client → server: the way off a code screen, whatever intent opened it (public, anonymous-reachable, HIL-486).
     *
     * Ends what this SESSION was waiting on, in every tab of it at once, and frees the hold
     * this browser took on the identifier: pressing the way out says out loud that this
     * registration is not wanted, so typing the same address again starts a fresh one
     * (HIL-829). Only this browser's own hold goes - another session waiting on the same
     * identifier is still waiting on it. Walking away in silence is the other event and sends
     * nothing at all: that hold stands until it runs out on its own.
     */
    public const string HILOS_CANCEL_REGISTRATION = 'hilos_cancel_registration';

    /** Client → server: begin an OAuth login by minting the provider authorize URL (public, anonymous-reachable). */
    public const string HILOS_OAUTH_START = 'hilos_oauth_start';

    /** Client → server: hand back the OAuth provider code+state after the redirect (public, anonymous-reachable). */
    public const string HILOS_OAUTH_CALLBACK = 'hilos_oauth_callback';

    /** Client → server: read the return target of a signed OAuth attempt (public, anonymous-reachable). */
    public const string HILOS_OAUTH_RETURN_TARGET = 'hilos_oauth_return_target';

    /**
     * Client → session holder: this connection is the tab that started the trip under this key.
     *
     * Sent after every reconnect while an exchange is running (HIL-1044). The outcome of a trip
     * is owed to the connection that sent the callback, and a reconnect replaces it; presenting
     * the key the tab minted moves the outcome onto the new connection and hands over whatever
     * already arrived - a sign-in included, which may only ever go to the tab that started it
     * (HIL-582). The reply says whether the holder knows the key at all.
     */
    public const string HILOS_OAUTH_RESUME = 'hilos_oauth_resume';

    /**
     * Client → agent (page-independent): the person has read the success ack an auth
     * flow left on this session, so clear it from every socket of the session (HIL-422).
     */
    public const string HILOS_DISMISS_SESSION_ACK = 'hilos_dismiss_session_ack';

    /**
     * Client → sessions library (page-independent): remember this browser's language and,
     * optionally, its region for a guest (HIL-2299).
     *
     * @see GuestLanguageChoiceActionDTO Browser choice without identity fields
     */
    public const string HILOS_GUEST_LANGUAGE_CHOICE = 'hilos_guest_language_choice';

    /**
     * Client → sessions library (page-independent): the person pressed Sign out on the "Access
     * closed" card, so forget the blocked account this browser lost in every tab of it (HIL-289).
     *
     * Declared on the library and not among its authenticated actions: a browser holding the card
     * has nobody in it. Pressing it where the mark is already gone is a quiet success. Carried by
     * {@see DismissAccountBlockedActionDTO}.
     */
    public const string HILOS_DISMISS_ACCOUNT_BLOCKED = 'hilos_dismiss_account_blocked';

    /**
     * Client → agent (page-independent): the person closed a toast the server raised, so take
     * it off every tab of this session (HIL-768).
     *
     * It names the card because a session can be shown several at once. Closing is not
     * optimistic: the tab sends this and keeps drawing the card until the frame that carries
     * the shortened stack arrives, so two windows never disagree about what is on screen.
     */
    public const string HILOS_TOAST_DISMISS = 'hilos_toast_dismiss';

    /**
     * Client → agent (page-independent): this tab's countdown for that card has burned down
     * (HIL-768).
     *
     * A report and not a removal. Each tab counts its own twenty seconds - the countdown is
     * deliberately unsynchronized, because a cursor resting on the stack here and not there is
     * two tabs rather than a fault - so the card goes only when a live socket has finished
     * counting AND no live socket is reading. The tab goes on showing it meanwhile.
     */
    public const string HILOS_TOAST_EXPIRED = 'hilos_toast_expired';

    /**
     * Client → agent (page-independent): the stack is (or is no longer) being read in this tab
     * (HIL-768).
     *
     * One name for both edges, because what it writes is a state rather than an event. Reading
     * is a cursor over the stack or the keyboard focus inside it, and a hidden tab is not
     * reading: it freezes its own countdown, but a background tab of the admin panel that held
     * the stack would make every toast immortal in the window being used.
     */
    public const string HILOS_TOAST_READING = 'hilos_toast_reading';

    /**
     * Client → sessions library (page-independent): revert this session to anonymous.
     *
     * Framework-owned since HIL-710, where the sign-out control stopped addressing a project
     * agent: the session is the library's, and the control sits in the app shell of every
     * project rather than on a page of one. The name is the framework's for the same reason
     * the action is - a project that kept its own would be naming a door it no longer holds.
     */
    public const string HILOS_LOGOUT = 'hilos_logout';

    /**
     * Client → users library (page-independent): adopt the browser's theme for an account without a choice (HIL-1429).
     *
     * Requires an ordinary signed-in session; the person is resolved from the connection, never from the payload.
     */
    public const string HILOS_THEME_ADOPT = 'hilos_theme_adopt';

    /**
     * Client → users library (page-independent): save the person's explicit theme choice (HIL-1437).
     *
     * Requires an ordinary current session; its person owns the write even when a previous choice exists.
     */
    public const string HILOS_THEME_PICK = 'hilos_theme_pick';

    /**
     * Client → users library: save the current signed-in person's time zone, or reset to Automatic.
     *
     * @see TimeZonePickActionDTO Browser choice without identity fields
     */
    public const string HILOS_TIME_ZONE_PICK = 'hilos_time_zone_pick';

    /**
     * Client → users library: save the current signed-in person's language and, optionally, its region.
     *
     * @see LanguageChoiceActionDTO Browser choice without identity fields
     */
    public const string HILOS_LANGUAGE_CHOICE = 'hilos_language_choice';

    /** Client → sessions library: end one other session owned by the acting user. */
    public const string HILOS_SESSION_END = 'hilos_session_end';

    /** Client → sessions library: end every other non-impersonating session of the acting user. */
    public const string HILOS_SESSIONS_END_OTHERS = 'hilos_sessions_end_others';

    /**
     * Hilos user sessions page → sessions library: end one or every session of the person on the card (HIL-1662).
     *
     * The write half of an administrator ending another person's sessions. The page keeps the
     * ADMIN level that closes the browser actions and defers the submit; the sessions are the
     * library's, so the library re-checks who pressed, asks the confirmation of
     * {@see StepUpOperationKey::END_USER_SESSIONS}, ends the sessions and answers the page under
     * the reply name the ask carries. It is an agent signal and never an action of the library:
     * who asks is read off the connection, not off the payload. Carried by
     * {@see UserSessionsEndRequestSignalData}.
     */
    public const string HILOS_USER_SESSIONS_END_REQUEST = 'hilos_user_sessions_end_request';

    /**
     * Sessions library → Hilos user sessions page: the sessions are ended, or why not (HIL-1662).
     *
     * Answers {@see self::HILOS_USER_SESSIONS_END_REQUEST} through {@see HandoverAnswerSignalData};
     * the success sentence carries the number of sessions actually ended, composed by the library.
     */
    public const string HILOS_USER_SESSIONS_END_DONE = 'hilos_user_sessions_end_done';

    /**
     * Client → Hilos user sessions page: end one session of the person on the card (HIL-1662).
     *
     * Declared on {@see AbstractHilosUserSessionsPage}, whose ADMIN level closes it; the page hands
     * the write to the sessions library under {@see self::HILOS_USER_SESSIONS_END_REQUEST} and
     * answers once the library has. Carried by {@see HilosUserSessionEndActionDTO}.
     */
    public const string HILOS_USER_SESSION_END = 'hilos_user_session_end';

    /**
     * Client → Hilos user sessions page: end every session of the person on the card (HIL-1662).
     *
     * The bulk sibling of {@see self::HILOS_USER_SESSION_END} on the same page, handed to the same
     * library the same way. Carried by {@see HilosUserSessionsEndAllActionDTO}.
     */
    public const string HILOS_USER_SESSIONS_END_ALL = 'hilos_user_sessions_end_all';

    /**
     * Client → sessions library: erase everything this browser holds and end its session (HIL-839).
     *
     * The server half of the erase on /privacy, and page-independent for the same reason
     * {@see self::HILOS_LOGOUT} is: the control sits on a public page a guest reaches as
     * readily as a signed-in person, and what it ends is the BROWSER session, which a guest
     * has like anybody else. The payload is empty, so a client can only ever erase its own.
     *
     * It is not a second sign-out. Signing out leaves the session row and its cookie in
     * place, anonymous, so a browser that "erased everything" would walk away carrying the
     * identifier it arrived with; this ends that session and hands the browser a new one,
     * through the rotation a sign-in already uses.
     */
    public const string HILOS_BROWSER_ERASE = 'hilos_browser_erase';

    /**
     * Client → Hilos user card: make this admin session act as the person on the card (HIL-729,
     * moved onto a page by HIL-824, onto the card by HIL-1170).
     *
     * The name lives on {@see AbstractHilosUserPage} because of what closes it: only an
     * administrator may take a person over, and an ADMIN level is a thing only a page
     * carries. It stood on the sessions library until HIL-824 on the strength of what it
     * writes - a session - and that is the writer's claim, not the gatekeeper's; the library
     * asked the project through a seam because it had no level to stand on. It stood on the
     * people list until HIL-1170 moved the button onto the person's card. The wire name is
     * unchanged, so the browser sends the same string it always did.
     *
     * What it writes is still the library's, so the page forwards
     * {@see self::HILOS_IMPERSONATE_REQUEST} and answers the admin on
     * {@see self::HILOS_IMPERSONATE_DONE}. The seam stays as well, for the entrance that has
     * no page at all - an operator on the command line.
     */
    public const string HILOS_IMPERSONATE_START = 'hilos_impersonate_start';

    /**
     * Client → sessions library (page-independent): return this impersonating session to the
     * administrator behind it (HIL-729).
     *
     * The inverse of {@see self::HILOS_IMPERSONATE_START} and page-independent for the
     * stronger reason: while impersonating, the effective user is the non-admin target, so
     * the control has to live in the app shell and no page can be guaranteed under it. It
     * carries no payload and needs no seam - the administrator to go back to is read off the
     * session's own marker.
     */
    public const string HILOS_IMPERSONATE_STOP = 'hilos_impersonate_stop';

    /**
     * Hilos user card → sessions library: rebind this session onto that person (HIL-824, HIL-1170).
     *
     * The write half of {@see self::HILOS_IMPERSONATE_START}, split off from it for the
     * reason the neighbouring pairs were split: WHO may ask is the page's ADMIN level, which
     * an agent action carries no equivalent of, and the session being rebound is the
     * library's. So the gatekeeper checks who is asking and the owner does the writing.
     *
     * Nothing is judged on the way out, not even that the admin session still exists: the
     * page would be reading in one worker what another is free to change before it writes.
     * Carried by {@see ImpersonateRequestSignalData}, which brings the waiting admin along.
     */
    public const string HILOS_IMPERSONATE_REQUEST = 'hilos_impersonate_request';

    /**
     * Sessions library → Hilos user card: the takeover happened, or it is refused
     * (HIL-824, HIL-1170).
     *
     * The way back for {@see self::HILOS_IMPERSONATE_REQUEST} and only for it. The page
     * deferred its own ack when it handed the work over, so this frame is what finally
     * answers the admin - the takeover, or the sentence saying why the session was not
     * rebound. The refusal has to travel as text: after the move the guards run outside a
     * page, and the dispatcher's exception hook does not reach there. Carried by
     * {@see HandoverAnswerSignalData}.
     */
    public const string HILOS_IMPERSONATE_DONE = 'hilos_impersonate_done';

    // ── Hilos sign-in surface: WebAuthn ceremonies (client → server) ──
    /**
     * Client → server: request WebAuthn discoverable (usernameless) login options — no
     * email, empty allowCredentials (public, anonymous-reachable, HIL-400).
     */
    public const string HILOS_PASSKEY_DISCOVERABLE_LOGIN_OPTIONS = 'hilos_passkey_discoverable_login_options';

    /** Client → server: submit a WebAuthn login assertion to sign in (public, anonymous-reachable, HIL-284). */
    public const string HILOS_PASSKEY_LOGIN_CONFIRM = 'hilos_passkey_login_confirm';

    /** Client → server: request WebAuthn registration options for the signed-in user (authenticated, HIL-284). */
    public const string HILOS_PASSKEY_REGISTER_OPTIONS = 'hilos_passkey_register_options';

    /** Client → server: submit a WebAuthn registration attestation to store a new passkey (authenticated, HIL-284). */
    public const string HILOS_PASSKEY_REGISTER_CONFIRM = 'hilos_passkey_register_confirm';

    /**
     * Client → server: request WebAuthn creation options for a NEW account, with an optional
     * identifier (public, anonymous-reachable, HIL-1104).
     *
     * A present identifier requires this browser's proven hold on that address; an absent one
     * requires the installation to allow accounts without an address. The road is sealed into
     * the signed challenge sent on {@see HILOS_PASSKEY_OPTIONS}; a refusal is the action's own answer.
     */
    public const string HILOS_REGISTRATION_PASSKEY_OPTIONS = 'hilos_registration_passkey_options';

    // ── Hilos sign-in surface: second factor (client → server, HIL-494) ──
    /**
     * Client → server: the code of a sign-in held on its second factor - from an authenticator
     * app or a backup code - with the choice to trust this browser (anonymous-reachable, throttled).
     */
    public const string HILOS_CONFIRM_SECOND_FACTOR = 'hilos_confirm_second_factor';

    /** Client → server: go back from a second-factor screen and sign in another way (anonymous-reachable). */
    public const string HILOS_CANCEL_SECOND_FACTOR = 'hilos_cancel_second_factor';

    /** Client → server: a fresh secret for the enrolment an administrator requires on the way in. */
    public const string HILOS_SECOND_FACTOR_SETUP_START = 'hilos_second_factor_setup_start';

    /** Client → server: the first code of that enrolment and the name of the app (throttled). */
    public const string HILOS_SECOND_FACTOR_SETUP_CONFIRM = 'hilos_second_factor_setup_confirm';

    /** Client → server: the Continue under the backup codes of that enrolment - let the person in. */
    public const string HILOS_SECOND_FACTOR_SETUP_FINISH = 'hilos_second_factor_setup_finish';

    /** Client → server: ask the delayed removal of the second factor from the code step. */
    public const string HILOS_SECOND_FACTOR_RESET_REQUEST = 'hilos_second_factor_reset_request';

    /** Client → server: the "it was not me" link of a delayed removal, without signing in (throttled). */
    public const string HILOS_SECOND_FACTOR_RESET_CANCEL_LINK = 'hilos_second_factor_reset_cancel_link';

    // ── Hilos operation step-up (client → server, signed in, HIL-495) ──
    /** Client → server: resolve and, when needed, begin proof for one protected operation. */
    public const string HILOS_STEP_UP_START = 'hilos_step_up_start';

    /** Client → server: submit the proof selected while opening a protected operation. */
    public const string HILOS_STEP_UP_CONFIRM = 'hilos_step_up_confirm';

    // ── Hilos account deletion (client → server, signed in, HIL-302) ──
    /**
     * Client → server: open the deletion window - the grace period and where the code goes.
     *
     * Payload {}; the answer is {graceDays, channel: 'email'|'phone'|null, destination: string|null},
     * carried by {@see AccountDeletionOpeningReplyDTO}. Refused while a deletion is scheduled.
     */
    public const string HILOS_ACCOUNT_DELETION_OPEN = 'hilos_account_deletion_open';

    /** Client → server: send the code that confirms the deletion to the account's address. Payload {}. */
    public const string HILOS_ACCOUNT_DELETION_CODE = 'hilos_account_deletion_code';

    /** Client → server: start the deletion with the code the address received (throttled). Payload {code}. */
    public const string HILOS_ACCOUNT_DELETION_START = 'hilos_account_deletion_start';

    /**
     * Client → server: call off the scheduled deletion. Payload {}.
     *
     * Needs no fresh proof and stands outside the product's guard, so a frozen account can
     * call it off too; an impersonated session is refused.
     */
    public const string HILOS_ACCOUNT_DELETION_CANCEL = 'hilos_account_deletion_cancel';

    // ── Hilos profile: OAuth account linking (client → server) ──
    /** Client → server: begin linking an OAuth provider to the signed-in account (authenticated, HIL-401). */
    public const string HILOS_LINK_OAUTH_START = 'hilos_link_oauth_start';

    /** Client → server: redeem an OAuth link token after re-auth to link the account (authenticated, HIL-282). */
    public const string HILOS_LINK_OAUTH_AFTER_REAUTH = 'hilos_link_oauth_after_reauth';

    /** Client → server: submit consent after a provider's first sign-in stopped before account creation (HIL-1235). */
    public const string HILOS_OAUTH_CREATE_ACCOUNT = 'hilos_oauth_create_account';

    // ── Hilos sign-in surface: flow answers (server → client) ──
    /** Server → client: a parked sign-in surface moves because the identifier it waits on resolved (HIL-415). */
    public const string HILOS_AUTH_CONVERGE = 'hilos_auth_converge';

    /** Server → client: WebAuthn publicKey options + signed challenge for a passkey ceremony (HIL-284). */
    public const string HILOS_PASSKEY_OPTIONS = 'hilos_passkey_options';

    // ── Hilos OAuth login: async agent → initiating browser (WS_USER) ──
    /**
     * Session holder → the tab that started the trip: the provider sign-in ended without a
     * sign-in.
     *
     * The only OAuth outcome that needs its own signal: success rides the existing
     * session/currentUser fan-out (HIL-161), so the SPA callback surface resolves on
     * EITHER currentUser (login) OR this signal (see HIL-281 mechanism B). Sent by the holder
     * since HIL-1044, because the holder is the one that knows which connection the tab is on
     * now; the agents that reach the ending report it there on {@see HILOS_OAUTH_TRIP_ENDED}.
     */
    public const string HILOS_OAUTH_RESULT = 'hilos_oauth_result';

    /**
     * OAuth start action → initiating connection: the provider authorize URL to navigate to.
     *
     * The `oauthStart` page action does no outbound HTTP, but the framework's
     * `action_success` carries no domain payload, so the authorize URL cannot ride
     * the action ack. It is delivered on this WS_USER signal instead; the SPA
     * navigates the browser to `authorizeUrl` on receipt (see HIL-281 mechanism B).
     */
    public const string HILOS_OAUTH_AUTHORIZE = 'hilos_oauth_authorize';

    /**
     * OAuth callback action → the monopoly OAuth agent: hand off one verified pending login.
     *
     * The callback runs on a worker page while the OAuth agent is a leader-pinned
     * monopolistic singleton in another process (see HIL-281 mechanism B), so the
     * verified pending op is handed to it point-to-point over this agent signal — a
     * synced route with exactly one consumer — rather than through a cross-process
     * runtime collection. The single agent owns the in-flight-login pool it drains.
     */
    public const string HILOS_OAUTH_PENDING = 'hilos_oauth_pending';

    /**
     * OAuth agent → the users library: the provider answered, resolve the account.
     *
     * The other end of the exchange {@see HILOS_OAUTH_PENDING} starts. Who the provider
     * says this is arrives here as plain facts - subject, address, display name - and the
     * library turns them into an account, because writing the user set is what a library
     * owns and the OAuth agent, which is busy with network round-trips, must not (HIL-622).
     * Carried by {@see OAuthLoginReadySignalData}; a singleton route, since the library is
     * monopolistic.
     */
    public const string HILOS_OAUTH_LOGIN_READY = 'hilos_oauth_login_ready';

    /**
     * Users library → session holder: a tab is now waiting on a provider sign-in (HIL-1044).
     *
     * Sent from the callback BEFORE the exchange is handed to the OAuth agent, by the same
     * sender in the same tick, so the holder has the trip on record before anything can end it.
     * It carries the hash of the key the tab minted, never the key: the key is for the one
     * presentation that proves a new connection is that tab ({@see HILOS_OAUTH_RESUME}).
     */
    public const string HILOS_OAUTH_TRIP_OPENED = 'hilos_oauth_trip_opened';

    /**
     * OAuth agent or users library → session holder: a provider sign-in ended without signing
     * anybody in (HIL-1044).
     *
     * Every ending that is not a session grant: the exchange failed, a link settled, the address
     * collided with an account and needs re-authentication, the completion broke. The holder
     * records the first one and tells the tab on {@see HILOS_OAUTH_RESULT} - now, when its
     * connection is alive, or when it presents its key after a reconnect.
     */
    public const string HILOS_OAUTH_TRIP_ENDED = 'hilos_oauth_trip_ended';

    // ── Agent lifecycle: master → the agent that declared it (agent signal) ──
    /**
     * Master → the agent declaring this name: these agents are gone (HIL-1044).
     *
     * Sent where the master used to settle a lost agent with a log line and nothing else: after
     * it answered the frames held for agents whose worker died, after a start failed, and after
     * the leader placed an agent nowhere. Whoever was answering somebody on those agents' behalf
     * learns it here, as a fact, instead of by a clock. Never sent when nobody declares the name,
     * nor when the declaring agent is itself among the gone - a frame about its own death would
     * start the failing agent again and again.
     */
    public const string HILOS_AGENTS_GONE = 'hilos_agents_gone';

    /** Master → OAuth singleton: owners lost during a pending identity handover (HIL-1989). */
    public const string HILOS_OAUTH_AGENTS_GONE = 'hilos_oauth_agents_gone';

    /** Verified ordinary identity addition, addressed to its personal owner (HIL-1989). */
    public const string HILOS_USER_IDENTITY_ADD = 'hilos_user_identity_add';

    /** Personal owner → users library: identity addition completed (HIL-1989). */
    public const string HILOS_USER_IDENTITY_ADD_DONE = 'hilos_user_identity_add_done';

    /** Personal owner → OAuth exchange owner: identity addition completed (HIL-1989). */
    public const string HILOS_OAUTH_IDENTITY_ADD_DONE = 'hilos_oauth_identity_add_done';

    // ── Hilos users library → the agent that holds sessions (agent signals) ──
    /**
     * Users library → the session holder: bind this session to this user, then answer.
     *
     * Where every sign-in command that ends in a signed-in person lands - password login,
     * a magic link, a phone code, a passkey, a proven address. The library owns the user
     * set and the proof; the holder owns sessions and the sockets standing on them, and a
     * handshake is routed to exactly one agent, so the two cannot be the same process
     * (HIL-622). The ORDER is the point of the frame: the holder marks, authenticates and
     * only then answers the action, because "done" reaching the client before its session
     * changes is a client that reads its own identity wrong.
     * Carried by {@see AuthSessionGrantSignalData}.
     */
    public const string HILOS_AUTH_SESSION_GRANT = 'hilos_auth_session_grant';

    /**
     * Users library → the session holder: this registration landed, settle everyone waiting.
     *
     * A registration is the one flow with more than one browser in it: other tabs and other
     * sessions may be parked on the same identifier, and only the holder can see them - the
     * waits are its runtime rows and the sockets are its connections. So the library sends
     * the outcome and the losers' tokens, and the holder converges them.
     * Carried by {@see AuthRegistrationLandedSignalData}.
     */
    public const string HILOS_AUTH_REGISTRATION_LANDED = 'hilos_auth_registration_landed';

    /**
     * Users library → the session holder: this browser now waits on THAT address.
     *
     * Sent whenever a command parks a browser on a registration code step, and it exists
     * for the one case parking cannot answer for itself (HIL-685): the row is already
     * there and points somewhere else. Editing it is the holder's, because the holder is
     * the collection's one full truth source and the library holds adding and removing
     * only, so the library adds what is missing and says the rest here. One-way, and
     * idempotent - a frame repeating what the row says writes nothing.
     * Carried by {@see AuthRegistrationWaitMovedSignalData}.
     */
    public const string HILOS_AUTH_REGISTRATION_WAIT_MOVED = 'hilos_auth_registration_wait_moved';

    /**
     * Code agent → the session holder: a code went out to a free number, so this session now
     * waits on registering it (HIL-1044).
     *
     * The code agent used to write that wait onto the session row itself, under a claim it
     * borrowed from the holder. The holder is the one that writes what a browser waits on now,
     * so the agent says it here instead - before the closing step of the send, from the same
     * sender, so a line replayed after the step already finds the wait written. It names the
     * session by its token, as the neighbouring frame does: the agent is handed the token with
     * the order, and a step of the line names no session at all. Carried by
     * {@see AuthRegistrationWaitHeldSignalData}.
     */
    public const string HILOS_AUTH_REGISTRATION_WAIT_HELD = 'hilos_auth_registration_wait_held';

    /**
     * Users library → the session holder: this session's registration hold now stands on THAT
     * address (HIL-2560).
     *
     * A session holds one registration at a time, so taking a hold on a new address silently
     * evicts the older one. The tabs still standing on the older address would learn nothing
     * and meet an expired registration at their next code; the holder sends them back to the
     * address field instead and lets go of what they waited on. Sent wherever the hold is
     * taken outside the password registration, whose moved wait already says it - the number
     * and the sign-in link - and it names the connection that asked, which is answered by its
     * own action reply. Carried by {@see AuthRegistrationHoldMovedSignalData}.
     */
    public const string HILOS_AUTH_REGISTRATION_HOLD_MOVED = 'hilos_auth_registration_hold_moved';

    /**
     * Users library → sessions holder: roll back the session whose hold expired.
     *
     * Carried by {@see AuthRegistrationHoldExpiredSignalData} (HIL-1411).
     */
    public const string HILOS_AUTH_REGISTRATION_HOLD_EXPIRED = 'hilos_auth_registration_hold_expired';

    /**
     * Sessions holder → users library: release the forgotten browser's hold.
     *
     * Carried by {@see AuthRegistrationHoldReleaseSignalData} (HIL-1411).
     */
    public const string HILOS_AUTH_REGISTRATION_HOLD_RELEASE = 'hilos_auth_registration_hold_release';

    /**
     * Users library → the session holder: this recovery is granted, move its tabs along.
     *
     * The recovery counterpart of {@see HILOS_AUTH_REGISTRATION_LANDED}: the code was
     * proved in the library, and the tabs sitting on the code screen belong to the holder.
     * Carried by {@see AuthRecoveryGrantedSignalData}.
     */
    public const string HILOS_AUTH_RECOVERY_GRANTED = 'hilos_auth_recovery_granted';

    /**
     * Users library → the session holder: this registration's address is proved, move its tabs along.
     *
     * The registration counterpart of {@see HILOS_AUTH_RECOVERY_GRANTED} (HIL-825): the
     * code was proved in the library and no account exists yet, so what changes is only
     * which screen the tabs of that browser are on. Carried by
     * {@see AuthRegistrationProvenSignalData}.
     */
    public const string HILOS_AUTH_REGISTRATION_PROVEN = 'hilos_auth_registration_proven';

    /**
     * Users library → the session holder: this browser now recovers THAT address.
     *
     * The recovery counterpart of {@see HILOS_AUTH_REGISTRATION_WAIT_MOVED}, and it
     * carries one consequence more: the grant belongs to the address it was earned for,
     * so re-pointing a waiter drops it. That is the whole reason a second code asked for
     * on another address from the same tab cannot open the password step of the first.
     * Carried by {@see AuthRecoveryWaitMovedSignalData}.
     */
    public const string HILOS_AUTH_RECOVERY_WAIT_MOVED = 'hilos_auth_recovery_wait_moved';

    /**
     * Users library → the session holder: the password changed, drop the other sessions.
     *
     * A changed password ends every session but the one that changed it, and sessions are
     * the holder's. Carried by {@see AuthPasswordChangedSignalData}.
     */
    public const string HILOS_AUTH_PASSWORD_CHANGED = 'hilos_auth_password_changed';

    /**
     * Users library → the session holder: a wrong second-factor code, count it (HIL-494).
     *
     * The count lives on the session row; at the ceiling the holder lets the wait go and sends
     * the browser's tabs back to the address field. Carried by {@see AuthSecondFactorMissedSignalData}.
     */
    public const string HILOS_AUTH_SECOND_FACTOR_MISSED = 'hilos_auth_second_factor_missed';

    /**
     * Users library → the session holder: the enrolment on the way in is confirmed (HIL-494).
     *
     * Moves the wait to its last screen, so a reload serves the code step rather than a second
     * enrolment. Carried by {@see AuthSecondFactorSetupProvenSignalData}.
     */
    public const string HILOS_AUTH_SECOND_FACTOR_SETUP_PROVEN = 'hilos_auth_second_factor_setup_proven';

    /**
     * Users library → the session holder: this person's second factor is gone (HIL-494).
     *
     * Lets every sign-in of the person still waiting on a code go. The browsers trusted to skip the
     * step lost their trust already: the person's agent took it away with the factor (HIL-1407).
     * Carried by {@see AuthSecondFactorOffSignalData}.
     */
    public const string HILOS_AUTH_SECOND_FACTOR_OFF = 'hilos_auth_second_factor_off';

    /**
     * Settings library → session holder: a shorter trust term is saved; wait for the owners to cut their trusts
     * to the restriction it recorded before answering the write (HIL-1908).
     *
     * The holder cuts nothing itself: the trust restriction sweep (HIL-1901) asks every owner of a trusted
     * browser, and the holder answers once by the confirmed outcome — success, or a refusal naming how many
     * trusts are not cut yet. Carried by {@see AuthSecondFactorTrustDaysApplySignalData}.
     */
    public const string HILOS_AUTH_SECOND_FACTOR_TRUST_DAYS_APPLY = 'hilos_auth_second_factor_trust_days_apply';

    /**
     * Settings library → session holder: let every second-factor wait go and, when the switch-off recorded a
     * trust restriction, wait for the owners to forget the trusts under it before answering the write (HIL-1303, HIL-1909).
     * Carried by {@see AuthSecondFactorDisableApplySignalData}.
     */
    public const string HILOS_AUTH_SECOND_FACTOR_DISABLE_APPLY = 'hilos_auth_second_factor_disable_apply';

    /**
     * Settings library → session holder: return every takeover to its administrator before answering
     * the write that switched impersonation off (HIL-1308).
     * Carried by {@see AuthImpersonationOffApplySignalData}.
     */
    public const string HILOS_AUTH_IMPERSONATION_OFF_APPLY = 'hilos_auth_impersonation_off_apply';

    /**
     * Users library → session holder: end the other sessions after a password change (HIL-300).
     * Preserves the acting session and impersonated sessions. Carried by {@see AuthOtherSessionsEndSignalData}.
     */
    public const string HILOS_AUTH_OTHER_SESSIONS_END = 'hilos_auth_other_sessions_end';

    /**
     * Users library → the session holder: let this browser's second-factor wait go, and answer (HIL-494).
     *
     * Carried by {@see AuthSecondFactorCancelSignalData}.
     */
    public const string HILOS_AUTH_SECOND_FACTOR_CANCEL = 'hilos_auth_second_factor_cancel';

    /**
     * Users library → the session holder: this browser canceled its registration.
     *
     * Drops the pending registration of the session and the waits standing on it. The
     * reservation is already gone by the time this frame is sent: the users library owns
     * the holds and releases this session's own before it hands off (HIL-829).
     * Carried by {@see AuthRegistrationCanceledSignalData}.
     */
    public const string HILOS_AUTH_REGISTRATION_CANCELED = 'hilos_auth_registration_canceled';

    // ── Hilos code channels: worker → code agent, code agent → guest browser ──
    /**
     * Page action requesting a phone code → the code agent: send one code over one channel.
     *
     * Requesting a code became asynchronous for every channel (HIL-492), because
     * deciding whether a channel can reach a number is a network round-trip on some
     * of them, and a page action may not wait on the network. The action validates
     * only what costs nothing (a well-formed number, a channel that exists and serves
     * this kind of identifier), hands the rest over this signal and acks; the agent
     * probes and delivers across ticks; the users library issues the code between them (HIL-1411). Carried by
     * {@see AuthCodeSendSignalData}; a singleton route, since the code agent is
     * monopolistic.
     */
    public const string HILOS_AUTH_CODE_SEND = 'hilos_auth_code_send';

    /**
     * Code agent → users library: issue a code after a reachable probe.
     *
     * Carried by {@see AuthCodeMintSignalData} (HIL-1411).
     */
    public const string HILOS_AUTH_CODE_MINT = 'hilos_auth_code_mint';

    /**
     * Users library → code agent of its node: deliver the code or report the refusal.
     *
     * Carried by {@see AuthCodeMintedSignalData} (HIL-1411).
     */
    public const string HILOS_AUTH_CODE_MINTED = 'hilos_auth_code_minted';

    /**
     * Settings library → every connection: the installation's enabled sign-in methods (HIL-427).
     *
     * Sent after a settings write that changed the set, whichever door it came through - the
     * sign-in methods screen, the general settings table, a preset - so every open sign-in
     * surface rebuilds itself without asking. ws_all_connected, because a guest on the sign-in
     * page is subscribed to no page the set belongs to. Carried by
     * {@see AuthMethodsSignalData}; the handshake carries the same entries for a connection
     * that opens later. The frame also carries whether a passkey may start an account on an
     * unconfirmed address (HIL-1105), and a write that moved only that is sent the same way.
     */
    public const string HILOS_AUTH_METHODS = 'hilos_auth_methods';

    /**
     * Server → client (WS_GROUP): the profile's second-factor section of one person, whole (HIL-494).
     *
     * Fanned to the person's {@see SecondFactorGroup} after every write to their second factor,
     * from whichever process made it. Carried by {@see SecondFactorStateSignalData}.
     */
    public const string HILOS_SECOND_FACTOR_STATE = 'hilos_second_factor_state';

    /**
     * Server → client (WS_GROUP): one person's account deletion state, whole (HIL-302).
     *
     * Fanned to the person's {@see AccountDeletionGroup} after every start and cancel, so every
     * open tab turns the danger zone into the warning and back without a reload. Payload
     * {deletion: {requestedAt, effectiveAt} | null}, carried by {@see AccountDeletionStateSignalData}.
     */
    public const string HILOS_ACCOUNT_DELETION_STATE = 'hilos_account_deletion_state';

    /**
     * Server → client (WS_USER): the standing of the person an admin card shows (HIL-945).
     *
     * Sent to each subscriber of the card /hilos/user/{userId} when that person's standing changes
     * under the open card - a block, a scheduled or canceled deletion, an acceptance, a deadline
     * that passed. Payload {userId, accountStanding}, the standing in the one shape it has on the
     * session frame and in the card's page answer; carried by {@see AccountStandingStateSignalData}.
     */
    public const string HILOS_ACCOUNT_STANDING_STATE = 'hilos_account_standing_state';

    /**
     * Server → client (WS_GROUP): whole acceptance state for one person (HIL-498).
     *
     * Payload {documents: [{document, current, held, acceptedAt, accepted, standing, deadline}]}.
     * Revision metadata and timestamps match the legalAgreements page-response section.
     */
    public const string HILOS_LEGAL_AGREEMENTS_STATE = 'hilos_legal_agreements_state';

    /** Server → client (WS_GROUP): {dataExport: {state, requestedAt, finishedAt, expiresAt, sizeBytes} | null}. */
    public const string HILOS_DATA_EXPORT_STATE = 'hilos_data_export_state';

    /**
     * Server → client (WS_GROUP). The available-language list after committed writes that can change it,
     * in the tab's own language. It follows the group_response or the refusal of the decision the tab stands on,
     * and until then that response carries the new list itself.
     *
     * Payload {languages: [...]} uses {@see AvailableLanguagesSignalData}. Between the server's own processes
     * the same name carries {@see TranslatedGroupSignalData} with the lists of all readers.
     */
    public const string HILOS_LANGUAGES_STATE = 'hilos_languages_state';

    /** Client → server: order this person's copy; empty payload and acknowledgement. */
    public const string HILOS_DATA_EXPORT_ORDER = 'hilos_data_export_order';

    /**
     * Server → client (all connected): the administrator's second-factor settings changed (HIL-494).
     *
     * Sent by the settings library after a write that moved them, so the profile section and the
     * code step redraw their bounds, note and checkbox. Carried by {@see SecondFactorPolicySignalData}.
     */
    public const string HILOS_SECOND_FACTOR_POLICY = 'hilos_second_factor_policy';

    /**
     * Server → client (all connected): the impersonation policy changed (HIL-1170).
     *
     * Sent by the settings library after a write that moved "only look" or the carried admin rights,
     * so a tab open inside a takeover redraws its strip, its switched-off buttons and its gear. The
     * same pair rides on the handshake. Carried by {@see ImpersonationPolicySignalData}.
     */
    public const string HILOS_IMPERSONATION_POLICY = 'hilos_impersonation_policy';

    /** Server → client (all connected): the complete theme settings after a change (HIL-1428). */
    public const string HILOS_THEME_SETTINGS = 'hilos_theme_settings';

    /**
     * Server → client (all connected): code delivery availability changed (HIL-1102).
     *
     * Sent by the settings library after any write that moved it, including channel settings,
     * the general table and presets. Carried by {@see CodeDeliverySignalData}; the handshake
     * carries the same node for a connection that opens later.
     */
    public const string HILOS_CODE_DELIVERY = 'hilos_code_delivery';

    /**
     * Sessions library → every tab of one browser session: this is how the code is travelling
     * (HIL-826).
     *
     * Addressed to the SESSION rather than to a socket, for the reason the toast stack is
     * ({@see HILOS_SESSION_TOASTS}): the line has to read the same after a reload and in a
     * second tab of that browser, and read nowhere else at all. It carries the whole line, so
     * a reconnect and an ordinary step are one sentence; a frame with a null state is the
     * legal one that takes the line away. Carried by {@see CodeSendProgressSignalData}.
     */
    public const string HILOS_CODE_SEND_PROGRESS = 'hilos_code_send_progress';

    /**
     * Whoever is carrying the code → the sessions library: the send has reached this step
     * (HIL-826).
     *
     * The one door every state of the line is born through, including the `queued` the caller
     * that ordered the code reports before any transport has seen it. The senders are the
     * sign-in commands, the per-channel mail queue and the code agent, and none of them writes
     * the line itself: it is the session's row, and the library that owns sessions owns it.
     * The frame names the send by an opaque ticket, which is the whole of what the mail
     * subsystem learns about auth. Carried by {@see CodeSendStepSignalData}.
     */
    public const string HILOS_CODE_SEND_STEP = 'hilos_code_send_step';

    /**
     * Sessions library → every tab of one browser session: these are the profile windows it is
     * half-way through (HIL-1182).
     *
     * Addressed to the SESSION for the reason {@see HILOS_CODE_SEND_PROGRESS} is: a second tab and
     * a reloaded one open the email-change, password-change or account-deletion window on the step
     * already reached, and another browser of the same person sees nothing. It carries the whole
     * list {flows: [{operation, step, address, target}]}, so a handshake and an ordinary step are
     * one sentence; an empty list is the legal frame that closes every window. Carried by
     * {@see ProfileFlowsSignalData}.
     */
    public const string HILOS_PROFILE_FLOWS = 'hilos_profile_flows';

    /** Users library → sessions library: admit a validated name-change request. */
    public const string HILOS_PROFILE_NAME_BEGIN = 'hilos_profile_name_begin';

    /** Sessions library → users library: continue the current session name-change attempt. */
    public const string HILOS_PROFILE_NAME_CONTINUE = 'hilos_profile_name_continue';

    /** Users library → sessions library: advance the addressed name-change attempt. */
    public const string HILOS_PROFILE_NAME_ADVANCE = 'hilos_profile_name_advance';

    /** Sessions library → its connections: the person's complete name-change snapshot. */
    public const string HILOS_PROFILE_NAME_STATE = 'hilos_profile_name_state';

    /**
     * Users library → sessions library: a profile window of this session reached a step, or its
     * flow is over (HIL-1182).
     *
     * The one door every step of the email-change, password-change and account-deletion windows is
     * written through: the library runs the step and spends the codes, the holder owns the record
     * of the session and writes it, tells every tab, and answers the submitting one LAST. Carried
     * by {@see ProfileFlowStepSignalData}.
     */
    public const string HILOS_PROFILE_FLOW_STEP = 'hilos_profile_flow_step';

    /**
     * Client → sessions library (page-independent): the person discarded a profile window, so its
     * flow ends in every tab of this session (HIL-1182).
     *
     * Payload {operation}, answered with an empty success; the windows of the other tabs close on
     * the frame that carries the shortened list. Carried by {@see ProfileFlowCancelActionDTO}.
     */
    public const string HILOS_PROFILE_FLOW_CANCEL = 'hilos_profile_flow_cancel';

    /**
     * The person's agent that recorded an identity confirmation → every tab of one browser session:
     * these are the operations the session has a live confirmation of now (HIL-1330, HIL-1407).
     *
     * Sent by the agent of the person who confirmed, the one writer of a confirmation, right after
     * the row is written and before the agent answers whoever handed the write over, to every tab of
     * the session ({@see StepUpConfirmations::record()}), so a tab standing on the confirmation step of
     * one of these operations passes it without a press; and by the sessions library on a
     * handshake, to the one tab that connected, so a tab that was away when the confirmation
     * landed passes it too. It carries the LIST {operations: [...]} rather than the operation just
     * confirmed: the handshake has no single operation to name, and a reconnect and a write are
     * then one sentence. An empty list is never sent - the browser keeps no list as state and
     * reacts only to a frame arriving, so there is nothing for an empty one to take away, and an
     * expiry is not announced at all. Carried by {@see StepUpConfirmedSignalData}.
     */
    public const string HILOS_STEP_UP_CONFIRMED = 'hilos_step_up_confirmed';

    // ── Hilos uploads: one connection ⇄ the uploads agent (HIL-135) ──────────
    /**
     * Client → uploads agent: declare a file; tracked; success = send its chunks.
     *
     * An agent action rather than a page one, because an upload lives on the connection and not
     * on the page that started it: a navigation inside the application does not cut it. Carried
     * by {@see UploadInitActionDTO}; every refusal of the start is the action's own error, and no
     * upload row is left behind by one.
     */
    public const string HILOS_UPLOAD_INIT = 'hilos_upload_init';

    /**
     * Client → uploads agent: drop one upload and its file; idempotent.
     *
     * Cancelling an upload that is already gone succeeds: the cancel races the upload's own
     * completion and the agent's cleanup, and whichever came first has done what was asked.
     * Carried by {@see UploadCancelActionDTO}.
     */
    public const string HILOS_UPLOAD_CANCEL = 'hilos_upload_cancel';

    /**
     * Uploads agent → the one connection: the WHOLE state of one upload; phase null = the upload is gone.
     *
     * Sent on every change of the row - the phase, the throttled progress, a failure - and
     * always whole, so a frame that was missed costs nothing the next one does not repair. A
     * refused declaration never travels here: it is the answer of the action. Carried by
     * {@see UploadStateSignalData}.
     */
    public const string HILOS_UPLOAD_STATE = 'hilos_upload_state';

    /** Socket master → uploads worker: check one exact declaration. */
    public const string HILOS_UPLOAD_OWNER_CHECK = 'hilos_upload_owner_check';

    /** Uploads worker → socket master: the outcome of that read. */
    public const string HILOS_UPLOAD_OWNER_CHECK_RESULT = 'hilos_upload_owner_check_result';

    /** @var string Cumulative raw-byte permission from the master upload ledger */
    public const string HILOS_UPLOAD_CREDIT = 'hilos_upload_credit';

    /** Files library → users library: result of publishing the approved profile photo. */
    public const string HILOS_PROFILE_PHOTO_PUBLISHED = 'hilos_profile_photo_published';

    /**
     * Site MCP server → the agent an operation names as its executor: execute one admitted call (HIL-2728).
     *
     * Carried by {@see McpOperationRequestSignalData}. No agent declares it in AGENT_SIGNALS: the router
     * finds the recipient by the operation the signal names.
     */
    public const string HILOS_MCP_OPERATION = 'hilos_mcp_operation';

    /**
     * Executor of a Site MCP operation → Site MCP server: how that call ended (HIL-2728).
     *
     * Carried by {@see McpOperationReplySignalData}, which names the call by its correlation id.
     */
    public const string HILOS_SITE_MCP_REPLY = 'hilos_site_mcp_reply';

    /**
     * Initiator → one connection: whether it is waiting on a moderation check of one kind (HIL-1625).
     *
     * Carried by {@see ModerationCheckSignalData}; a connection may wait on checks of several kinds
     * at once, so the frame names the kind it is about.
     */
    public const string HILOS_MODERATION_CHECK = 'hilos_moderation_check';

    /**
     * Moderator → the agent the kind names as its verdict recipient: the verdict on one check (HIL-1625).
     *
     * Carried by {@see ModerationVerdictSignalData}; the recipient applies it only while the check
     * it names still holds the same request id.
     */
    public const string HILOS_MODERATION_VERDICT = 'hilos_moderation_verdict';

    /** Browser → Rules page: add an administrator's own rule. */
    public const string HILOS_MODERATION_RULE_ADD = 'hilos_moderation_rule_add';

    /** Rules gatekeeper → rules library: create a rule and report its outcome. */
    public const string MODERATION_RULE_ADD = 'moderation_rule_add';

    /** Remove an own moderation rule through the ADMIN Rules page. */
    public const string HILOS_MODERATION_RULE_DELETE = 'hilos_moderation_rule_delete';

    /** Internal confirmed removal for the single rules writer. */
    public const string MODERATION_RULE_DELETE = 'moderation_rule_delete';

    /** Edit an own moderation rule through the ADMIN Rules page. */
    public const string HILOS_MODERATION_RULE_UPDATE = 'hilos_moderation_rule_update';

    /** Internal edit with the captured saved text for the single rules writer. */
    public const string MODERATION_RULE_UPDATE = 'moderation_rule_update';

    /** Rules library → Rules page: outcome of the handed-over write. */
    public const string HILOS_MODERATION_RULE_WRITE_DONE = 'hilos_moderation_rule_write_done';

    /** Remove a contact through the ADMIN Contacts page. */
    public const string HILOS_CONTACTS_CONTACT_DELETE = 'hilos_contacts_contact_delete';

    /** Internal contact deletion for the single contacts writer. */
    public const string CONTACTS_CONTACT_DELETE = 'contacts_contact_delete';

    /** Users library → sessions library: refresh every open session of this person. */
    public const string HILOS_USER_SESSIONS_RESTATE = 'hilos_user_sessions_restate';

    /**
     * I18n library → sessions library: refresh the sessions of these tabs, whose language or region a reference
     * switch just changed.
     *
     * @see TabSessionsRestateSignalData
     */
    public const string HILOS_TAB_SESSIONS_RESTATE = 'hilos_tab_sessions_restate';

    /**
     * Project → uploads agent: hand these complete uploads of one connection over to the files
     * registry; the answer comes under the name the frame carries (HIL-136).
     *
     * Sent by {@see HilosFiles::publishUploads()}. The agent checks every named upload before it
     * touches any; a refusal is answered at once, and uploads that pass leave their rows - their
     * files go on to the files library in one {@see self::HILOS_FILE_PUBLISH}. Carried by
     * {@see UploadPublishSignalData}; the answer is a {@see FilesPublishedSignalData}.
     */
    public const string HILOS_UPLOAD_PUBLISH = 'hilos_upload_publish';

    /** Consumer agent → uploads owner: approve or release the matching attempt's hold. */
    public const string HILOS_UPLOAD_HOLD_SETTLE = 'hilos_upload_hold_settle';

    // ── Hilos auth throttle: worker ⇄ throttle agent (agent signals) ─────────
    /**
     * Worker dispatching a throttled action → the throttle agent: judge this attempt.
     *
     * The slow half of the two-step guard. The fast half needs nobody: a block already
     * consummated is visible in the worker's own replica of the attempt counters, and the
     * action is refused there. Everything else has to be counted, and only one process may
     * count - the agent that owns the collection - so the worker parks the action and asks.
     * Sent with {@see SignalSource::WORKER}, which an agent signal has accepted since
     * HIL-567.
     */
    public const string HILOS_AUTH_THROTTLE_CHECK = 'hilos_auth_throttle_check';

    /**
     * Throttle agent → the page agent holding the deferred action: it may run, or it may not.
     *
     * Addressed by the request key the check carried, because that is what the waiting pool
     * is keyed by. A verdict that never arrives is not an answer of "deny": the pool's own
     * deadline runs the action, since a lost signal is this server's fault rather than
     * evidence against the client.
     */
    public const string HILOS_AUTH_THROTTLE_VERDICT = 'hilos_auth_throttle_verdict';

    /**
     * Worker → throttle agent: this session authenticated, so stop holding its attempts
     * against it.
     *
     * Sent where a session is promoted to a user, which is the one moment the framework can
     * tell a suspicious sequence of attempts from a person who simply mistyped a password.
     * Only the session scope is forgiven; the address the attempts came from keeps its count,
     * because one sign-in behind a NAT says nothing about the rest of the crowd on it.
     */
    public const string HILOS_AUTH_THROTTLE_SUCCEEDED = 'hilos_auth_throttle_succeeded';

    // ── Hilos session rotation: session seam → initiating browser (WS_USER) ──
    /**
     * Session seam → the connection that logged in: trade this ticket for the new session cookie.
     *
     * The login rotated the session onto a token the browser has not been told about, and
     * cannot be told about directly: the session cookie is HttpOnly, so only a Set-Cookie
     * can write it, and the master emits one only on the 101. This signal carries the
     * one-time ticket ({@see SessionRotateSignalData}) that the frontend parks in a
     * short-lived helper cookie before reconnecting at once; the master trades it for the
     * rotated token on the handshake that follows and burns it.
     *
     * Delivered to the initiating connection alone. It is the rotation's only channel, and
     * a second recipient would be a second holder of a single-use secret.
     */
    public const string HILOS_SESSION_ROTATE = 'hilos_session_rotate';

    // ── Hilos session seam: sessions library ↔ the project agent holding the sockets ──
    /**
     * Sessions library → project agent: this is what the session is now, tell its sockets.
     *
     * The one frame the library answers with, whatever moved the session - a handshake, a
     * sign-in, a sign-out, an impersonation, a success ack that was raised or dismissed
     * (HIL-710). It names a LIST of sockets because the mechanics behind it are
     * per-session: deauthenticate, mark and clear all bring every live socket of one
     * session to a single state, and a handshake is simply the case where that list holds
     * one. Carried by {@see SessionStateSignalData}.
     *
     * What the project does with it is its half of the seam and is ordered: write the rows
     * first, then send its own handshake response, then the rotation ticket the frame may
     * carry, then the page re-decision, and the answer to the action last of all - behind
     * the identity it announces.
     */
    public const string HILOS_SESSION_STATE = 'hilos_session_state';

    /**
     * Sessions library → project agent: these browser session rows were swept.
     *
     * Carries the tokens and the row ids of the same rows, removed after their cookie lifetime
     * ended or after an anonymous browser never returned ({@see SessionsSweptSignalData}). A
     * project agent declares this frame when it stores data per browser - by token, or by the
     * session row id, which survives a rotation of the token; when nobody declares it, the
     * library sends nothing.
     */
    public const string HILOS_SESSIONS_SWEPT = 'hilos_sessions_swept';

    /**
     * Sessions library → every tab of one browser session: this is the whole toast stack now
     * (HIL-768).
     *
     * Addressed to the SESSION rather than to a socket, because that is the thing the tabs of
     * one browser have to agree about: a card closed in the second window is closed in the
     * first, and one whose countdown ran out somewhere is gone from both. It carries the list
     * whole, so a reconnect, a second tab and an ordinary removal are one sentence; an empty
     * list is the legal frame that takes the last card away. Carried by
     * {@see SessionToastsSignalData}.
     */
    public const string HILOS_SESSION_TOASTS = 'hilos_session_toasts';

    /**
     * Sender → sessions library: raise this toast for that browser session (HIL-768).
     *
     * The one door a toast of the session is born through. Whoever has something to say names
     * the session by the hash of its cookie token and the sentence to show; the library mints
     * the card's name, counts a repeat of an identical one, and judges when it goes away -
     * being the only process that knows which sockets the session has. Carried by
     * {@see RaiseSessionToastSignalData}.
     */
    public const string HILOS_SESSION_TOAST_RAISE = 'hilos_session_toast_raise';

    /**
     * Project agent → sessions library: make this session say this instead.
     *
     * The way back over the same seam, and the only write a project may ask for on a
     * session it does not own (HIL-710): sign this session in as that person, sign it out,
     * put it behind an impersonating administrator or take it back out. It carries the
     * TARGET state whole rather than a change to apply - naming what the session should be
     * leaves no room for a third meaning of null beside "nobody" - and the library derives
     * the operation from it. Carried by {@see SessionRebindSignalData}.
     */
    public const string HILOS_SESSION_REBIND = 'hilos_session_rebind';

    /**
     * Block writer → sessions library: look at this person's block flag again (HIL-289).
     *
     * Sent by an external flag writer - the operator command (HIL-98), the test command
     * (HIL-324) or a project's own writer. The admin card's write is already inside the library
     * and calls enforcement directly. The frame names only whom to look at;
     * the library reads the `hilos_user` block column itself, so a false or repeated
     * frame is harmless - it can neither sign out an account that is not blocked nor leave a blocked
     * one signed in. Blocked, every session of the person goes and shows the "Access closed" card;
     * not blocked, every card the person's block left behind comes down. Carried by
     * {@see AccountBlockChangedSignalData}.
     */
    public const string HILOS_ACCOUNT_BLOCK_CHANGED = 'hilos_account_block_changed';

    /**
     * {@see BackupAgent} → sessions library: here are the logins a restore left for you (HIL-846).
     *
     * The deferred carry-over queue stays in the backup directory of the node that wrote it, and
     * the agent holding it offers the batch over this signal until the library answers - the
     * library no longer reads the file off its own disk, which in a cluster may be another disk.
     * The library re-creates the rows and answers {@see self::BACKUP_AGENT_SESSIONS_CARRIED} on
     * every branch, the failed one included. Carried by
     * {@see DeferredSessionCarryoverHandoverSignalData}.
     */
    public const string HILOS_SESSION_CARRYOVER_HANDOVER = 'hilos_session_carryover_handover';

    /**
     * Hilos user page → sessions library: fold this account into that one (HIL-411).
     *
     * The browser's way into the same core as {@see CliCommands::ACCOUNT_MERGE}. The single-user
     * page keeps the ADMIN gate and forwards the write because the merge ends in the loser's
     * live sessions being signed out, which is the sessions library's state. Carried by
     * {@see AccountMergeSignalData}, including the waiting admin and the answer name.
     */
    public const string HILOS_ACCOUNT_MERGE = 'hilos_account_merge';

    /**
     * Sessions library → Hilos user page: the merge is done, or it is refused (HIL-411).
     *
     * The way back for {@see self::HILOS_ACCOUNT_MERGE} and only for it. The page deferred its
     * tracked action reply when it handed the work over, so this frame finally answers the admin
     * with the library's outcome. Carried by {@see HandoverAnswerSignalData}.
     */
    public const string HILOS_ACCOUNT_MERGE_DONE = 'hilos_account_merge_done';

    /** User card → sessions holder: cancel preparation of an existing merge before its transfer. */
    public const string HILOS_ACCOUNT_MERGE_CANCEL = 'hilos_account_merge_cancel';

    /**
     * Sessions holder → user card: cancellation accepted or refused.
     *
     * The way back for {@see self::HILOS_ACCOUNT_MERGE_CANCEL} and only for it.
     * Acceptance completes the submit; the existing merge observation carries the eventual end.
     */
    public const string HILOS_ACCOUNT_MERGE_CANCEL_DONE = 'hilos_account_merge_cancel_done';

    /** Account-operation participant → sessions library: answer one assignment. */
    public const string HILOS_ACCOUNT_OPERATION_ANSWER = 'hilos_account_operation_answer';

    /** Sessions library → personal agent: run an account-operation assignment, indexed by ownerIndex. */
    public const string HILOS_USER_ACCOUNT_OPERATION_STEP = 'hilos_user_account_operation_step';

    /** Source personal agent → survivor: saved merge handover, indexed by ownerIndex. */
    public const string HILOS_USER_ACCOUNT_MERGE_HANDOVER = 'hilos_user_account_merge_handover';

    /** Source personal agent → survivor: its rows of the project's personal sets, indexed by ownerIndex. */
    public const string HILOS_USER_ACCOUNT_MERGE_PERSONAL_HANDOVER = 'hilos_user_account_merge_personal_handover';

    /** Sessions library → users library: run an account-operation assignment. */
    public const string HILOS_USERS_LIBRARY_ACCOUNT_OPERATION_STEP = 'hilos_users_library_account_operation_step';

    /** Sessions library → data export owner: run an account-operation assignment. */
    public const string HILOS_DATA_EXPORT_ACCOUNT_OPERATION_STEP = 'hilos_data_export_account_operation_step';

    /** Sessions library → legal owner: run an account-operation assignment. */
    public const string HILOS_LEGAL_ACCOUNT_OPERATION_STEP = 'hilos_legal_account_operation_step';

    /** Sessions library → mail owner: run an account-operation assignment, indexed by ownerIndex. */
    public const string HILOS_MAIL_ACCOUNT_OPERATION_STEP = 'hilos_mail_account_operation_step';

    /** Sessions library → SMS owner: run an account-operation assignment, indexed by ownerIndex. */
    public const string HILOS_SMS_ACCOUNT_OPERATION_STEP = 'hilos_sms_account_operation_step';

    /** Sessions library → push owner: run an account-operation assignment, indexed by ownerIndex. */
    public const string HILOS_PUSH_ACCOUNT_OPERATION_STEP = 'hilos_push_account_operation_step';

    /**
     * Hilos user page → sessions library: set administrator rights (HIL-304).
     *
     * The page keeps the ADMIN gate and defers the submit. The library judges the request, and
     * the person's agent writes it (HIL-1404). Carried by {@see AccountAdminSetSignalData}.
     */
    public const string HILOS_ACCOUNT_ADMIN_SET = 'hilos_account_admin_set';

    /**
     * Sessions library → Hilos user page: the administrator rights outcome (HIL-304).
     *
     * Answers {@see self::HILOS_ACCOUNT_ADMIN_SET} through {@see HandoverAnswerSignalData};
     * the page completes the waiting tracked submit with the library's success text or refusal.
     */
    public const string HILOS_ACCOUNT_ADMIN_SET_DONE = 'hilos_account_admin_set_done';

    /**
     * Hilos user page → sessions library: set account blocking (HIL-304).
     *
     * The page keeps the ADMIN gate and defers the submit. The library judges the request, and
     * the person's agent writes it (HIL-1404). Carried by {@see AccountBlockSetSignalData}.
     */
    public const string HILOS_ACCOUNT_BLOCK_SET = 'hilos_account_block_set';

    /**
     * Sessions library → Hilos user page: the account blocking outcome (HIL-304).
     *
     * Answers {@see self::HILOS_ACCOUNT_BLOCK_SET} through {@see HandoverAnswerSignalData};
     * the page completes the waiting tracked submit with the library's success text or refusal.
     */
    public const string HILOS_ACCOUNT_BLOCK_SET_DONE = 'hilos_account_block_set_done';

    /**
     * Hilos user page → users library: set scheduled deletion (HIL-304).
     *
     * The page keeps the ADMIN gate and defers the submit. The owning library judges the
     * request and writes it. Carried by {@see AccountDeletionSetSignalData}.
     */
    public const string HILOS_ACCOUNT_DELETION_SET = 'hilos_account_deletion_set';

    /**
     * Users library → Hilos user page: the scheduled deletion outcome (HIL-304).
     *
     * Answers {@see self::HILOS_ACCOUNT_DELETION_SET} through {@see HandoverAnswerSignalData};
     * the page completes the waiting tracked submit with the library's success text or refusal.
     */
    public const string HILOS_ACCOUNT_DELETION_SET_DONE = 'hilos_account_deletion_set_done';

    // ── Hilos files registry: the project → the files library (agent signal) ──
    /**
     * {@see HilosFiles::markBound()} → files library: these files are linked by the project now;
     * no answer (HIL-336).
     *
     * The project has already written its own link to each file, so there is nothing for it to
     * wait for; a frame lost on the way is caught by the janitor, which reads a foreign-key
     * refusal as the same fact. Carried by {@see FileBindSignalData}.
     */
    public const string HILOS_FILE_BIND = 'hilos_file_bind';

    /**
     * {@see HilosFiles::remove()} → files library: the project dropped its links to these files;
     * remove them now; no answer (HIL-144).
     *
     * The library removes each row with its image copies and their bytes at once, as the janitor
     * does, instead of leaving the files to wait out the unbound lifetime. A row the database
     * still refuses with a foreign key - the project still links it - stays as it was. Carried by
     * {@see FileRemoveSignalData}.
     */
    public const string HILOS_FILE_REMOVE = 'hilos_file_remove';

    /**
     * Uploads agent → files library: keep these handed-over temporary files and register them
     * unbound; answer the asker under its name (HIL-136).
     *
     * All or nothing: a failure on one file undoes what the request did so far and deletes the
     * temporary files still left. Carried by {@see FilePublishSignalData}; the answer is a
     * {@see FilesPublishedSignalData} under the name the project gave
     * {@see self::HILOS_UPLOAD_PUBLISH}.
     */
    public const string HILOS_FILE_PUBLISH = 'hilos_file_publish';

    /**
     * Files library → images agent: draw a registry picture variant (HIL-141).
     * The browser request rides along and comes back in the answer. retry asks again after a
     * ready with no live copy in storage; a retry is never answered ready.
     */
    public const string HILOS_IMAGE_RENDER = 'hilos_image_render';

    /**
     * Images agent → files library: the variant drawn into a temporary file, or why not,
     * with every HTTP request that waited for it (HIL-141).
     */
    public const string HILOS_IMAGE_RENDERED = 'hilos_image_rendered';

    // ── Hilos notification seam: any worker → the notifications library (agent signal) ──
    /**
     * {@see HilosNotifier::emit()} → notifications library: write this notification and deliver it.
     *
     * The one frame the emit seam became (HIL-771). Emitting used to be a write from whichever
     * worker happened to call the facade, which held only as long as the process it ran in also
     * hosted an owner of the notification tables - true by accident, never by design. The draft
     * now travels to the library instead, which writes the row, fans the live in-app frame to the
     * recipient's group and hands the row to {@see NotificationDispatcher}, in that order.
     *
     * It answers nobody on purpose: the caller no longer learns the id, because a caller that
     * waited for one would be waiting on another process for something no product path reads.
     * The one caller that does need it - the test-only emit command - is answered by the library,
     * which runs it. Carried by {@see NotificationEmitSignalData}.
     */
    public const string HILOS_NOTIFICATION_EMIT = 'hilos_notification_emit';

    /**
     * {@see BackupAgent} → notifications library: here are the notices a restore left for you
     * (HIL-846).
     *
     * The other half of {@see self::HILOS_SESSION_CARRYOVER_HANDOVER}, for the restore outcome
     * letters queued while nobody could be told. The library emits each draft exactly as if it
     * had arrived over {@see self::HILOS_NOTIFICATION_EMIT} and answers
     * {@see self::BACKUP_AGENT_NOTICES_SENT}. Carried by
     * {@see DeferredNotificationHandoverSignalData}.
     */
    public const string HILOS_NOTIFICATION_HANDOVER = 'hilos_notification_handover';

    /**
     * Deliveries page → notifications library: retry this failed delivery (HIL-771).
     *
     * The admin half of the retry, and the reason it is a frame rather than a call: the page
     * keeps the action and the ADMIN level that closes it, because an agent action carries no
     * such level, but the journal row it resets belongs to its channel or shard. So the
     * gatekeeper checks who is asking, the library passes the request on, and the owner does
     * the writing.
     *
     * The row is judged where it is written, not here: a page that read "failed" and then
     * asked would be judging a row another process is free to change in between. Carried by
     * {@see DeliveryRetrySignalData}, which brings the waiting admin along.
     */
    public const string HILOS_DELIVERY_RETRY = 'hilos_delivery_retry';

    /**
     * Delivery owner or notifications library → deliveries page: your retry is done, or it is refused (HIL-771).
     *
     * The way back for {@see self::HILOS_DELIVERY_RETRY} and only for it. The page deferred
     * its own ack when it handed the work over, so this frame is what finally answers the
     * admin - success, or the sentence saying why the row could not be re-queued. The channel
     * or shard that took the request answers it; the library answers only a request it could
     * not pass on. Carried by {@see HandoverAnswerSignalData}.
     */
    public const string HILOS_DELIVERY_RETRY_DONE = 'hilos_delivery_retry_done';

    // ── Hilos settings: gatekeeper screens ↔ settings library routes (agent signals) ──

    /**
     * A settings gatekeeper → the settings library: put this value under this key (HIL-946).
     *
     * The four asks below are cut by kind of write and not by the button that made them: the
     * eight calls the screens used to make come down to four things a settings row can have
     * done to it. This one is the whole of "a cataloged key now stands at this value" - the add
     * and the edit of the settings screen, switching a communications channel on, and filling a
     * field of one - because the settings table answers all four the same idempotent way.
     *
     * The names of the browser actions behind them are untouched and do not collide with these:
     * those are what a client presses, these are what one process asks another. Carried by
     * {@see SettingWriteSignalData}.
     */
    public const string HILOS_SETTING_WRITE = 'hilos_setting_write';

    /**
     * A settings gatekeeper → the settings library: put this key back to its default (HIL-946).
     *
     * Undoing an override, whichever screen spells it: the reset of the general settings screen
     * and the reset of one field of a communications channel. Whether the key is cataloged at
     * all - an orphan has no default to return to - is judged where the row is written. Carried
     * by {@see SettingResetSignalData}.
     */
    public const string HILOS_SETTING_RESET = 'hilos_setting_reset';

    /**
     * The settings screen → the settings library: drop this orphan row (HIL-946).
     *
     * Apart from the reset rather than a flag inside it, because only an orphan is ever deleted
     * and only a cataloged key is ever reset; the settings table refuses each in the other's
     * place. Carried by {@see SettingDeleteSignalData}.
     */
    public const string HILOS_SETTING_DELETE = 'hilos_setting_delete';

    /**
     * A presets section → the settings library: apply this preset of this group (HIL-946).
     *
     * The whole operation crosses, its checking included: the resolver judges every value of
     * the preset before writing the first, and a preset half applied is the one state its
     * screen cannot explain. The group travels as the class name of its provider, which is how
     * the section already holds it. Carried by {@see SettingPresetApplySignalData}.
     */
    public const string HILOS_SETTING_PRESET_APPLY = 'hilos_setting_preset_apply';

    /**
     * The settings library → the general settings screen: your write is done, or refused
     * (HIL-946).
     *
     * One of three ways back, and there are three rather than one because the map of page-owned
     * signals holds one entry per name: two screens under one name would overwrite each other
     * without a word, and the topology validator catches that between agents but not between
     * two pages. Carried by {@see HandoverAnswerSignalData}, as all three are.
     */
    public const string HILOS_SETTING_WRITE_DONE = 'hilos_setting_write_done';

    /**
     * Settings library → settings library: a CLI setting command write is done, or refused (HIL-1514).
     *
     * The answer the library addresses to itself to reply to the command channel — including
     * after a deferred second-factor trust reduction lands. Carried by {@see HandoverAnswerSignalData}.
     */
    public const string HILOS_SETTING_COMMAND_DONE = 'hilos_setting_command_done';

    /**
     * The settings library → the communications channel screen: your write is done, or refused
     * (HIL-946).
     *
     * The channel screen's own way back. It writes settings through the same four asks, and it
     * needs a name of its own for the same reason the general screen does. Carried by
     * {@see HandoverAnswerSignalData}.
     */
    public const string HILOS_CHANNEL_SETTING_WRITE_DONE = 'hilos_channel_setting_write_done';

    /**
     * Settings library → sign-in methods page: the method-list write it forwarded is done (HIL-427).
     *
     * A name of that page's own for the same reason as {@see HILOS_CHANNEL_SETTING_WRITE_DONE}.
     */
    public const string HILOS_SIGN_IN_METHODS_WRITE_DONE = 'hilos_sign_in_methods_write_done';

    /**
     * Settings library → the two-factor admin page: the setting write it asked for is done (HIL-494).
     *
     * Carried by {@see HandoverAnswerSignalData}, like the other admin screens' write answers.
     */
    public const string HILOS_SECOND_FACTOR_SETTING_WRITE_DONE = 'hilos_second_factor_setting_write_done';

    /**
     * Settings library → the step-up operations page: the operation-list write it forwarded is done (HIL-1204).
     *
     * A name of that page's own for the same reason as {@see HILOS_CHANNEL_SETTING_WRITE_DONE}:
     * the map of page-owned signals holds one entry per name. Carried by {@see HandoverAnswerSignalData}.
     */
    public const string HILOS_STEP_UP_OPERATIONS_WRITE_DONE = 'hilos_step_up_operations_write_done';

    /**
     * Settings library → the impersonation page: the setting write it forwarded is done (HIL-1170).
     *
     * One name for both of the page's actions, the way {@see HILOS_SIGN_IN_METHODS_WRITE_DONE} answers
     * both of its page's: the map of page-owned signals holds one entry per name, and the answer
     * carries the action it belongs to. Carried by {@see HandoverAnswerSignalData}.
     */
    public const string HILOS_IMPERSONATION_SETTING_WRITE_DONE = 'hilos_impersonation_setting_write_done';

    /**
     * The settings library → the log modes screen: your preset is applied, or refused (HIL-946).
     *
     * The way back for the one presets section that exists today. The name belongs to the
     * section and not to the base class of presets pages: the base declares the contract that a
     * section must name one, and reads it off the subclass. Carried by
     * {@see HandoverAnswerSignalData}.
     */
    public const string HILOS_LOGS_SETTINGS_PRESET_APPLY_DONE = 'hilos_logs_settings_preset_apply_done';

    // ── Hilos backup admin: page → monopoly BackupAgent routes (agent signals) ──
    /** Page → BackupAgent: run a backup in the carried scope (guarded create path). */
    public const string BACKUP_AGENT_CREATE = 'backup_agent_create';

    /** Page → BackupAgent: delete the carried backup id (shared delete path). */
    public const string BACKUP_AGENT_DELETE = 'backup_agent_delete';

    /** BackupAgent → backup page: how one delete of a bulk run ended, for the run it names. */
    public const string HILOS_BACKUP_DELETE_DONE = 'hilos_backup_delete_done';

    /** Page → BackupAgent: set the carried backup id's keep pin (sidecar rewrite). */
    public const string BACKUP_AGENT_SET_KEEP = 'backup_agent_set_keep';

    /**
     * Page → BackupAgent: restore the carried backup id (the hot restore path, HIL-276).
     *
     * The second entrance to the path the `backup:restore` CLI already takes over the command
     * channel. The page carries its own verdict along, and the agent re-checks it as a
     * backstop: between the page's answer and this signal the agent may have taken work on.
     */
    public const string BACKUP_AGENT_RESTORE = 'backup_agent_restore';

    /** Visits asks Backup about the database replacement on its dispatch. */
    public const string BACKUP_AGENT_VISIT_CHECK = 'backup_agent_visit_check';

    /**
     * Sessions library → BackupAgent: the batch of deferred logins is mine now (HIL-846).
     *
     * The receipt for {@see self::HILOS_SESSION_CARRYOVER_HANDOVER}. It means "I have it", not
     * "all of it worked": a login that could not be re-created is lost on purpose and counted,
     * and holding the batch over it would only offer it again forever. On it the holder removes
     * exactly that batch's file and lets go of the freeze-lift it parked until these logins were
     * back - the wait lives with the backup agent that ran the restore, not with any master
     * (RestoreReleaseGate, HIL-969). Carried by {@see DeferredSessionsCarriedSignalData}.
     */
    public const string BACKUP_AGENT_SESSIONS_CARRIED = 'backup_agent_sessions_carried';

    /**
     * Notifications library → BackupAgent: the batch of deferred notices is mine now (HIL-846).
     *
     * The receipt for {@see self::HILOS_NOTIFICATION_HANDOVER}, meaning what
     * {@see self::BACKUP_AGENT_SESSIONS_CARRIED} means; the holder removes that batch's file and
     * owes no master anything for it. Carried by {@see DeferredNoticesSentSignalData}.
     */
    public const string BACKUP_AGENT_NOTICES_SENT = 'backup_agent_notices_sent';

    /** ORM writer → journal agent: a committed source write, carried by {@see CustomTriggerFiredSignalData}. */
    public const string CHANGE_LOG_CUSTOM_TRIGGER_FIRED = 'change_log_custom_trigger_fired';

    /** Journal agent → whole-collection owner: keys to reread, carried by {@see CustomTriggerRowsSignalData}. */
    public const string CHANGE_LOG_CUSTOM_TRIGGER_ROWS = 'change_log_custom_trigger_rows';

    /**
     * {@see BackupAgent} → {@see AbstractHilosChangeLogArchiverAgent}: bring the archive to a whole state for this attempt (HIL-2393).
     *
     * A full copy with the journal asks the archive owner before it takes the journal's SQL. The
     * owner finishes what a crash left moving to the archive or back through its ordinary recovery,
     * reads the batches afresh and answers {@see self::BACKUP_AGENT_JOURNAL_SNAPSHOT_PREPARED} for
     * the same attempt. Carried by {@see ChangeLogArchiverPrepareBackupSignalData}.
     */
    public const string CHANGE_LOG_ARCHIVER_PREPARE_BACKUP = 'change_log_archiver_prepare_backup';

    /** Archive page → archive owner: accept the requested month for return to the database. */
    public const string CHANGE_LOG_ARCHIVER_RETURN_MONTH = 'change_log_archiver_return_month';

    /** Archive page → archive owner: lift night protection for the requested returned month. */
    public const string CHANGE_LOG_ARCHIVER_SEND_BACK_MONTH = 'change_log_archiver_send_back_month';

    /**
     * {@see AbstractHilosChangeLogArchiverAgent} → {@see BackupAgent}: the archive is ready for the journal's SQL, or stuck (HIL-2393).
     *
     * The answer to {@see self::CHANGE_LOG_ARCHIVER_PREPARE_BACKUP}, naming the attempt it answers.
     * `ready` means no batch is left moving to the archive or back; `stuck` names the first UTC
     * month the recovery could not bring to a whole state, and the attempt fails with that month.
     * Delivery is confirmed, the default. A delivered answer is not a snapshot: the backup still
     * holds the archive boundary and checks the batches itself, and an answer for an attempt it
     * no longer waits for is ignored. Carried by {@see BackupJournalSnapshotPreparedSignalData}.
     */
    public const string BACKUP_AGENT_JOURNAL_SNAPSHOT_PREPARED = 'backup_agent_journal_snapshot_prepared';

    // ── Hilos logs admin: viewer page → the node that owns the files (agent signal) ──
    /**
     * Viewer page → {@see LogStoreAgent} on the named node: read this page of lines (HIL-757).
     *
     * The cross-node half of {@see self::LOGS_READ_LINES}. The owner declares
     * {@see AgentSignalConfigKey::NODE_FIELD} on it, so the id in the payload is what the router
     * addresses by; an empty id is this node and the frame never leaves it.
     *
     * It carries the accept key, the action name and the request id as well as the request,
     * because the page deferred its own ack: the owner is the last step of this action and
     * answers the browser itself, over a socket another node may be holding. Carried by
     * {@see LogsReadLinesSignalData}.
     */
    public const string LOGS_AGENT_READ_LINES = 'logs_agent_read_lines';

    /**
     * Viewer page → {@see LogStoreAgent} on the named node: follow this file from its end (HIL-389).
     *
     * The cross-node half of {@see self::LOGS_FOLLOW_START}, routed by the same
     * {@see AgentSignalConfigKey::NODE_FIELD} the read is routed by. It carries the accept key, the
     * action name and the request id along with the request: the page deferred its own ack, and the
     * owner both answers the first page and goes on sending the file's growth to that same socket.
     * Carried by {@see LogsFollowStartSignalData}.
     */
    public const string LOGS_AGENT_FOLLOW_START = 'logs_agent_follow_start';

    /**
     * Viewer page → {@see LogStoreAgent} on the remembered node: drop this connection's follow.
     *
     * Sent when the viewer asks, and when it leaves the page or its socket closes - the page hears
     * both as one unsubscribe. Addressed to the node the page recorded at the start rather than to
     * the one the browser names, so a viewer that has switched nodes still releases the reader it
     * left behind. Carried by {@see LogsFollowStopSignalData}.
     */
    public const string LOGS_AGENT_FOLLOW_STOP = 'logs_agent_follow_stop';

    /**
     * Rotations page → {@see LogStoreAgent} on the named node: write this batch's takeout marker (HIL-483).
     *
     * The cross-node half of {@see self::LOGS_TAKEOUT_CONFIRM}, routed by the same
     * {@see AgentSignalConfigKey::NODE_FIELD} the read is routed by. The owner re-judges the batch
     * before it writes: the page decided the button was worth offering, this decides whether the
     * directory still deserves the marker. It carries the accept key, the action name and the
     * request id, because the page deferred its own ack and the owner answers the browser itself.
     * Carried by {@see LogsTakeoutConfirmSignalData}.
     */
    public const string LOGS_AGENT_TAKEOUT_CONFIRM = 'logs_agent_takeout_confirm';

    /**
     * Rotations page → {@see LogStoreAgent} on the named node: remove this batch's takeout marker (HIL-759).
     *
     * The cross-node half of {@see self::LOGS_TAKEOUT_UNDO}, routed by the same
     * {@see AgentSignalConfigKey::NODE_FIELD} the confirmation is routed by. The owner asks one
     * question before it removes: is the batch still on this node — because a batch the pruner has
     * already taken has nothing to return to the list. It carries the accept key, the action name
     * and the request id, because the page deferred its own ack and the owner answers the browser
     * itself. Carried by {@see LogsTakeoutUndoSignalData}.
     */
    public const string LOGS_AGENT_TAKEOUT_UNDO = 'logs_agent_takeout_undo';

    // ── Mail subsystem: facade → sharded hilos_mail agent pool (agent signal) ──
    /**
     * {@see NotificationDispatcher} → mail agent pool: deliver one email notification.
     *
     * The notification-delivery intake of the email channel ({@see MailDeliveryChannel}),
     * carried by {@see NotificationDeliverSignalData}; INDEX_FIELD is its
     * `shardKey`, derived from the recipient address so it co-locates with the raw-send intake on one pool
     * instance. The raw-send intake uses {@see HILOS_MAIL_SEND} instead.
     */
    public const string HILOS_MAIL_DELIVER = 'hilos_mail_deliver';

    /**
     * {@see AbstractNotificationsLibraryAgent} → mail agent pool: take back one failed email delivery for another try.
     *
     * The notification library names the owner of the saved row by its stored identity and hands it
     * the request, because the row's reset belongs to the channel that writes it. The mail owner
     * checks, resets the row through its own item action and answers the waiting page itself.
     * Carried by {@see NotificationDeliveryRetrySignalData}; INDEX_FIELD is its `shardKey`, the current
     * reduction of the row's saved routing key, so the signal reaches the same pool instance as
     * the delivery of that row.
     */
    public const string HILOS_MAIL_DELIVERY_RETRY = 'hilos_mail_delivery_retry';

    /**
     * {@see HilosMailer::send()} → mail agent pool: raw-send one message.
     *
     * The raw-send intake (Auth codes, magic links) carried by
     * {@see MailSendSignalData}; INDEX_FIELD is its `shardKey`, so the
     * signal routes to one pool instance by recipient address. The notification-delivery
     * intake uses the mail channel's own deliver signal instead.
     */
    public const string HILOS_MAIL_SEND = 'hilos_mail_send';

    // ── SMS subsystem: facade → sharded hilos_sms agent pool (agent signal) ──
    /**
     * {@see NotificationDispatcher} → sms agent pool: deliver one SMS notification.
     *
     * The notification-delivery intake of the SMS channel ({@see SmsDeliveryChannel}),
     * carried by {@see NotificationDeliverSignalData}; INDEX_FIELD is its
     * `shardKey`, derived from the recipient number so it co-locates with the raw-send intake on one pool
     * instance. The raw-send intake uses {@see HILOS_SMS_SEND} instead.
     */
    public const string HILOS_SMS_DELIVER = 'hilos_sms_deliver';

    /**
     * {@see AbstractNotificationsLibraryAgent} → sms agent pool: take back one failed SMS delivery for another try.
     *
     * The notification library names the owner of the saved row by its stored identity and hands it
     * the request, because the row's reset belongs to the channel that writes it. The SMS owner
     * checks, resets the row through its own item action and answers the waiting page itself.
     * Carried by {@see NotificationDeliveryRetrySignalData}; INDEX_FIELD is its `shardKey`, the current
     * reduction of the row's saved routing key, so the signal reaches the same pool instance as
     * the delivery of that row.
     */
    public const string HILOS_SMS_DELIVERY_RETRY = 'hilos_sms_delivery_retry';

    /**
     * {@see HilosSmsSender::send()} → sms agent pool: raw-send one message.
     *
     * The raw-send intake (Auth login/add codes) carried by
     * {@see SmsSendSignalData}; INDEX_FIELD is its `shardKey`, so the
     * signal routes to one pool instance by recipient number. The notification-delivery
     * intake uses the SMS channel's own deliver signal instead.
     */
    public const string HILOS_SMS_SEND = 'hilos_sms_send';

    // ── Push subsystem: facade → sharded hilos_push agent pool (agent signal) ──
    /**
     * {@see NotificationDispatcher} → push agent pool: deliver one push notification.
     *
     * The notification-delivery intake of the web-push channel ({@see PushDeliveryChannel}),
     * carried by {@see NotificationDeliverSignalData}; INDEX_FIELD is its
     * `shardKey`, derived from the recipient id so a recipient's deliveries stay on one pool instance. Push has
     * no raw-send intake, so this is the channel's only signal.
     */
    public const string HILOS_PUSH_DELIVER = 'hilos_push_deliver';

    /**
     * {@see AbstractNotificationsLibraryAgent} → push agent pool: take back one failed push delivery for another try.
     *
     * The notification library names the owner of the saved row by its stored identity and hands it
     * the request, because the row's reset belongs to the channel that writes it. The push owner
     * checks, resets the row through its own item action and answers the waiting page itself.
     * Carried by {@see NotificationDeliveryRetrySignalData}; INDEX_FIELD is its `shardKey`, the current
     * reduction of the row's saved routing key, so a recipient's retry stays on the pool instance
     * that holds their deliveries.
     */
    public const string HILOS_PUSH_DELIVERY_RETRY = 'hilos_push_delivery_retry';

    // ── Hilos analytics journal: processes → the node's journal agent ↔ the cluster writer (agent signal) ──
    /**
     * Any process but the master → the {@see AnalyticsJournalAgent} of its own node: append these lines (HIL-1154).
     *
     * A batch of journal records ({@see AnalyticsJournalRecord}), sent once a second, at 64 KiB
     * and at the end of the process. The batch carries the descriptions of every session its
     * records name, so a batch lost on the way loses its own events and orphans nothing after it.
     * There is no acknowledgement: a frame that went into the socket of a journal process that
     * then fell is lost, by the owner's decision (docs/agents/architecture/analytics.md).
     * Carried by {@see AnalyticsJournalAppendSignalData}; always the sender's own node.
     */
    public const string ANALYTICS_JOURNAL_APPEND = 'analytics_journal_append';

    /**
     * {@see AnalyticsWriterAgent} → the {@see AnalyticsJournalAgent} of a named node: a portion of a ready file (HIL-1154).
     *
     * Asks for the next portion of whole lines from the offset, or with no file named for the
     * oldest ready file of that node. A key it carries becomes the journal's current exchange
     * (HIL-2845). Carried by {@see AnalyticsJournalReadSignalData}; its node id is the
     * {@see AgentSignalConfigKey::NODE_FIELD} the read is routed by.
     */
    public const string ANALYTICS_JOURNAL_READ = 'analytics_journal_read';

    /**
     * {@see AnalyticsJournalAgent} → {@see AnalyticsWriterAgent}: the portion asked for (HIL-1154).
     *
     * Whole lines of the file from the offset asked, the offset to ask next, and whether the file
     * ends here; a file that is no longer there, or no ready file at all, says so instead.
     * Carried by {@see AnalyticsJournalPortionSignalData}.
     */
    public const string ANALYTICS_JOURNAL_PORTION = 'analytics_journal_portion';

    /**
     * {@see AnalyticsWriterAgent} → the {@see AnalyticsJournalAgent} of a named node: this file is in the database (HIL-1154).
     *
     * The journal agent deletes the ready file; a second confirmation of the same file is no
     * error, and one from another exchange leaves the file where it is. Carried by
     * {@see AnalyticsJournalLoadedSignalData}, routed by its node id like the read.
     */
    public const string ANALYTICS_JOURNAL_LOADED = 'analytics_journal_loaded';

    /**
     * {@see AnalyticsJournalAgent} of a node → {@see AnalyticsWriterAgent}: come and read this node (HIL-1155).
     *
     * Sent at rotation and after a start that finds ready files. It is not acknowledged. The
     * journal repeats it, after a pause without a frame from the writer, while it has no key to
     * report its progress under or a checkpoint still waits for receipts (HIL-2845), so the notice
     * also comes from a node without ready files. Carried by {@see AnalyticsJournalReadySignalData}.
     */
    public const string ANALYTICS_JOURNAL_READY = 'analytics_journal_ready';

    /**
     * {@see AnalyticsJournalAgent} of a node → {@see AnalyticsWriterAgent}: accepted up to this moment, and loaded (HIL-2845).
     *
     * Everything the journal had accepted when it took the checkpoint at its own time is in the
     * database: at once when the journal was empty, otherwise after the last receipt of the files
     * it held. A lost report is replaced by that of the next checkpoint. Carried by
     * {@see AnalyticsJournalProgressSignalData}, which names the exchange it belongs to.
     */
    public const string ANALYTICS_JOURNAL_PROGRESS = 'analytics_journal_progress';

    /** The journal writer has committed new input for the visits singleton. */
    public const string ANALYTICS_VISITS_CHANGED = 'analytics_visits_changed';

    /** Backup answers the visits singleton for one pending claim. */
    public const string ANALYTICS_VISITS_RESTORE_CHECKED = 'analytics_visits_restore_checked';

    // ── Hilos logs admin: the node that owns the files → the cluster log aggregator (agent signal) ──
    /**
     * {@see LogStoreAgent} on one node → the cluster-wide {@see LogAggregatorAgent}: my store, whole (HIL-755).
     *
     * Sent by the owner of a log directory on its own tick, unasked, and carrying the node's index
     * in FULL rather than what changed since the last frame ({@see NodeLogIndexSignalData}). That is
     * what makes a lost frame, a restarted aggregator and an aggregator moved by policy repair
     * themselves: the next ordinary frame is already the whole picture, so there is no protocol for
     * asking anybody to send everything again.
     *
     * One direction only. The aggregator never answers and never opens a log directory of its own;
     * it files the frame under that node's slot and nothing else.
     */
    public const string LOGS_NODE_INDEX_REPORT = 'logs_node_index_report';

    // ── Hilos logs admin: the logs pages agent → the cluster log aggregator (agent signal) ──
    /**
     * {@see AbstractHilosLogsAgent} → the cluster-wide {@see LogAggregatorAgent}: this many people
     * are watching (HIL-756).
     *
     * The whole of the subscription protocol, carried by {@see LogsIndexWatchSignalData}. There is
     * no pair of subscribe and unsubscribe frames: the number of viewers both renews the lease and
     * cancels it by being zero, so a subscriber that dies mid-conversation is forgotten by the
     * lease running out rather than by a farewell nobody was there to send.
     *
     * Repeated on the sender's own tick, which is what makes a restarted aggregator and one moved
     * by the placement policy repair themselves: the new instance starts with an empty register and
     * the next ordinary claim puts the sender back in it.
     */
    public const string LOGS_INDEX_WATCH = 'logs_index_watch';

    // ── Hilos logs admin: the cluster log aggregator → the logs pages agent (agent signal) ──
    /**
     * {@see LogAggregatorAgent} → {@see AbstractHilosLogsAgent}: the nodes that changed, whole
     * (HIL-756).
     *
     * The answer to a claim of interest, carried by {@see ClusterLogIndexPortionSignalData}: a full
     * snapshot of every slot on the first non-zero claim from a subscriber, and afterwards only the
     * slots that changed since that subscriber was last written to, no more often than the
     * aggregator's coalescing window. Nothing goes out at all while nobody claims to be watching.
     *
     * Each slot travels whole, never as a line-level difference - the same decision the frames
     * beneath it are built on (HIL-754/755), and what makes a lost frame repair itself with the
     * next one instead of needing a protocol for asking again.
     */
    public const string LOGS_CLUSTER_INDEX_PORTION = 'logs_cluster_index_portion';

    /** Whole Daemon picture from one node to the cluster collector (HIL-1371). */
    public const string DAEMON_NODE_PICTURE_REPORT = 'daemon_node_picture_report';

    /** Viewer count and lease renewal from the Daemon page agent to its collector (HIL-1371). */
    public const string DAEMON_PICTURE_WATCH = 'daemon_picture_watch';

    /** Full snapshot or changed whole node views from the collector to the page agent (HIL-1371). */
    public const string DAEMON_CLUSTER_PICTURE_PORTION = 'daemon_cluster_picture_portion';

    /** Status owner's independent leased interest in whole Daemon pictures (HIL-1688). */
    public const string STATUS_DAEMON_PICTURE_WATCH = 'status_daemon_picture_watch';

    /** Full snapshot or changed whole node views for the Status owner (HIL-1688). */
    public const string STATUS_DAEMON_PICTURE_PORTION = 'status_daemon_picture_portion';

    /** Independent Integrations viewer lease from the index agent to the Daemon collector (HIL-2443). */
    public const string INTEGRATIONS_ENV_WATCH = 'integrations_env_watch';

    /** Whole snapshot or changed node slots of environment string key presence for the index agent (HIL-2443). */
    public const string INTEGRATIONS_ENV_PORTION = 'integrations_env_portion';

    /** Empty hint after a public Status file pair or heartbeat is successfully published. */
    public const string STATUS_FILES_CHANGED = 'status_files_changed';

    /** Guest actions for confirming and ending a Status email subscription. */
    public const string STATUS_SUBSCRIBE = 'status_subscribe';
    public const string STATUS_SUBSCRIPTION_CONFIRM = 'status_subscription_confirm';
    public const string STATUS_UNSUBSCRIBE_PREVIEW = 'status_unsubscribe_preview';
    public const string STATUS_UNSUBSCRIBE = 'status_unsubscribe';

    /** Browser metadata for the Status overview and component window. */
    public const string SUBSCRIPTION_PAGE_HILOS_STATUS = 'subscription_page_hilos_status';
    public const string SUBSCRIPTION_PAGE_HILOS_STATUS_WORKS = 'subscription_page_hilos_status_works';
    public const string SUBSCRIPTION_PAGE_HILOS_STATUS_HISTORY = 'subscription_page_hilos_status_history';
    public const string SUBSCRIPTION_PAGE_HILOS_STATUS_COMPONENTS = 'subscription_page_hilos_status_components';
    public const string SUBSCRIPTION_PAGE_HILOS_STATUS_SUBSCRIBERS = 'subscription_page_hilos_status_subscribers';

    /** ADMIN Works gatekeeper actions and the Status owner's internal asks and answer. */
    public const string HILOS_STATUS_WORK_SCHEDULE = 'hilos_status_work_schedule';
    public const string HILOS_STATUS_WORK_CHANGE = 'hilos_status_work_change';
    public const string HILOS_STATUS_WORK_CANCEL = 'hilos_status_work_cancel';
    public const string STATUS_SCHEDULE_WORK = 'status_schedule_work';
    public const string STATUS_CHANGE_WORK = 'status_change_work';
    public const string STATUS_CANCEL_WORK = 'status_cancel_work';
    public const string HILOS_STATUS_WORK_WRITE_DONE = 'hilos_status_work_write_done';

    /** ADMIN page actions; the Status owner receives separate internal asks. */
    public const string HILOS_STATUS_CANCEL_PUBLICATION = 'hilos_status_cancel_publication';
    public const string HILOS_STATUS_PUBLISH_NOW = 'hilos_status_publish_now';
    public const string HILOS_STATUS_ADD_UPDATE = 'hilos_status_add_update';
    public const string HILOS_STATUS_SUBSCRIBER_REMOVE = 'hilos_status_subscriber_remove';

    /** Status writer's answer to the Overview gatekeeper. */
    public const string HILOS_STATUS_WRITE_DONE = 'hilos_status_write_done';

    /** Status writer's answer to the Subscribers gatekeeper. */
    public const string HILOS_STATUS_SUBSCRIBER_WRITE_DONE = 'hilos_status_subscriber_write_done';

    /** Gatekeeper asks the Status owner to suppress a current candidate's publication. */
    public const string STATUS_CANCEL_PUBLICATION = 'status_cancel_publication';

    /** Gatekeeper asks the Status owner to publish a current candidate now. */
    public const string STATUS_PUBLISH_NOW = 'status_publish_now';

    /** Gatekeeper asks the Status owner to append immutable team text to a published incident. */
    public const string STATUS_ADD_UPDATE = 'status_add_update';

    /** ADMIN gatekeeper asks the Status owner to remove one subscription by primary id. */
    public const string STATUS_REMOVE_SUBSCRIBER = 'status_remove_subscriber';

    /** Throttle verdict addressed to the Status action dispatcher. */
    public const string STATUS_THROTTLE_VERDICT = 'status_throttle_verdict';

    /** Whole live process roster from a master to its own Daemon node agent (HIL-1372). */
    public const string DAEMON_MASTER_PROCESS_ROSTER = 'daemon_master_process_roster';

    /** Whole cron rule set from a master to its own Daemon node agent (HIL-1375). */
    public const string DAEMON_MASTER_CRON = 'daemon_master_cron';

    /** Whole cron rule set from an agent to its node's Daemon agent (HIL-1375). */
    public const string DAEMON_AGENT_CRON = 'daemon_agent_cron';

    /** Browser sessions, connections, and consensus from a master to its own Daemon node agent (HIL-1374). */
    public const string DAEMON_MASTER_STANDING = 'daemon_master_standing';

    /** HTTP listener and route counts from a master to its own Daemon node agent (HIL-1376). */
    public const string DAEMON_MASTER_HTTP = 'daemon_master_http';

    /** Master's latest process and node measurement for its node agent. */
    public const string DAEMON_MASTER_MEASUREMENTS = 'daemon_master_measurements';

    /** Test-only: a master asks its own Daemon node agent to report now, answering the held command (HIL-1857). */
    public const string DAEMON_MASTER_REPORT_NOW = 'daemon_master_report_now';

    /** Legal administration subscription signals. */
    public const string SUBSCRIPTION_PAGE_HILOS_LEGAL = 'subscription_page_hilos_legal';
    public const string SUBSCRIPTION_PAGE_HILOS_LEGAL_DOCUMENTS = 'subscription_page_hilos_legal_documents';
    public const string SUBSCRIPTION_PAGE_HILOS_LEGAL_DOCUMENT = 'subscription_page_hilos_legal_document';
    public const string SUBSCRIPTION_PAGE_HILOS_LEGAL_DOCUMENT_SET = 'subscription_page_hilos_legal_document_set';
    public const string SUBSCRIPTION_PAGE_HILOS_LEGAL_DOCUMENT_DEVIATIONS = 'subscription_page_hilos_legal_document_deviations';
    public const string SUBSCRIPTION_PAGE_HILOS_LEGAL_DOCUMENT_REVISIONS = 'subscription_page_hilos_legal_document_revisions';
    public const string SUBSCRIPTION_PAGE_HILOS_LEGAL_REVISION = 'subscription_page_hilos_legal_revision';
    public const string SUBSCRIPTION_PAGE_HILOS_LEGAL_REVISION_TEXT = 'subscription_page_hilos_legal_revision_text';
    public const string SUBSCRIPTION_PAGE_HILOS_LEGAL_ACCEPTANCES = 'subscription_page_hilos_legal_acceptances';
    public const string SUBSCRIPTION_PAGE_HILOS_LEGAL_SETTINGS = 'subscription_page_hilos_legal_settings';

    /** Browser metadata for the public Contacts page. */
    public const string SUBSCRIPTION_PAGE_HILOS_PUBLIC_CONTACTS = 'subscription_page_hilos_public_contacts';

    /** Browser → Contacts admin page: add a contact block. */
    public const string HILOS_CONTACTS_BLOCK_ADD = 'hilos_contacts_block_add';

    /** Contacts gatekeeper → Contacts library: create a contact block and report its outcome. */
    public const string CONTACTS_BLOCK_ADD = 'contacts_block_add';

    /** Remove a contact block and its contacts through the ADMIN Contacts page. */
    public const string HILOS_CONTACTS_BLOCK_DELETE = 'hilos_contacts_block_delete';

    /** Internal confirmed contact block removal for the single contacts writer. */
    public const string CONTACTS_BLOCK_DELETE = 'contacts_block_delete';

    /** Browser → Contacts admin page: replace a contact block heading and description. */
    public const string HILOS_CONTACTS_BLOCK_UPDATE = 'hilos_contacts_block_update';

    /** Contacts gatekeeper → Contacts library: update a contact block and report its outcome. */
    public const string CONTACTS_BLOCK_UPDATE = 'contacts_block_update';

    /** Browser → Contacts admin page: step a contact block one place up or down. */
    public const string HILOS_CONTACTS_BLOCK_MOVE = 'hilos_contacts_block_move';

    /** Contacts gatekeeper → Contacts library: step a contact block one place and report its outcome. */
    public const string CONTACTS_BLOCK_MOVE = 'contacts_block_move';

    /** Browser → Contacts admin page: replace the section intro line. */
    public const string HILOS_CONTACTS_INTRO_LINE_UPDATE = 'hilos_contacts_intro_line_update';

    /** Browser → Contacts page: add a contact to an existing block. */
    public const string HILOS_CONTACT_ADD = 'hilos_contact_add';

    /** Contacts gatekeeper → contacts library: create a contact and report its outcome. */
    public const string CONTACTS_CONTACT_ADD = 'contacts_contact_add';

    /** Browser → Contacts admin page: edit one contact. */
    public const string HILOS_CONTACTS_CONTACT_UPDATE = 'hilos_contacts_contact_update';

    /** Contacts gatekeeper → Contacts library: update a contact against its expected snapshot. */
    public const string CONTACTS_CONTACT_UPDATE = 'contacts_contact_update';

    /** Browser → Contacts admin page: set one contact's public visibility. */
    public const string HILOS_CONTACTS_CONTACT_VISIBILITY_SET = 'hilos_contacts_contact_visibility_set';

    /** Contacts gatekeeper → Contacts library: set a contact's visibility and report the outcome. */
    public const string CONTACTS_CONTACT_VISIBILITY_SET = 'contacts_contact_visibility_set';

    /** Browser → Contacts admin page: step a contact one place up or down within its block. */
    public const string HILOS_CONTACTS_CONTACT_MOVE = 'hilos_contacts_contact_move';

    /** Contacts gatekeeper → Contacts library: step a contact one place within its block and report its outcome. */
    public const string CONTACTS_CONTACT_MOVE = 'contacts_contact_move';

    /** Contacts library → Contacts admin page: outcome of a handed-over write. */
    public const string HILOS_CONTACTS_WRITE_DONE = 'hilos_contacts_write_done';

    /** Writes one of the legal section settings. */
    public const string LEGAL_SETTING_SET = 'legal_setting_set';

    /** Settings library answer routed back to the legal settings page. */
    public const string HILOS_LEGAL_SETTING_WRITE_DONE = 'hilos_legal_setting_write_done';

    /** Orders a file of the acceptance records the table shows under its filters and search (HIL-1234). */
    public const string LEGAL_ACCEPTANCES_EXPORT = 'legal_acceptances_export';

    /**
     * The legal agent → each connection of one administrator on the acceptances page: the state of that
     * administrator's export (HIL-1234).
     *
     * Not prefixed subscription_page_: a connection keeps frames of that prefix by type, and this one would
     * replace the filter vocabulary of the same page. Carried by {@see LegalAcceptancesExportStateSignalData}.
     */
    public const string HILOS_LEGAL_ACCEPTANCES_EXPORT_STATE = 'hilos_legal_acceptances_export_state';

    /** Cluster stand only. Carried by {@see ProbePingSignalData}. */
    public const string HILOS_PROBE_PING = 'hilos_probe_ping';
}
