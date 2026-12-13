<?php

declare(strict_types=1);

namespace Hilos\Constants;

/**
 * HilosPageConstants - Page constants for Hilos admin section.
 *
 * Defines page identifiers for framework-level Hilos admin pages.
 * Projects inherit these pages via HilosPageFactory.
 */
final class HilosPageConstants
{
    /** @var string Hilos dashboard (main page of hilos section) */
    public const string HILOS_DASHBOARD = 'hilos';

    /** @var string Hilos current-user profile page */
    public const string HILOS_PROFILE = 'hilos_profile';

    /** @var string Current-user ways to sign in (HIL-493) */
    public const string HILOS_PROFILE_SIGN_IN = 'hilos_profile_sign_in';

    /** @var string Current-user notification channels (HIL-493) */
    public const string HILOS_PROFILE_NOTIFICATIONS = 'hilos_profile_notifications';

    /** @var string Current-user browser sessions */
    public const string HILOS_PROFILE_SESSIONS = 'hilos_profile_sessions';

    /** @var string Current-user push devices */
    public const string HILOS_PROFILE_DEVICES = 'hilos_profile_devices';

    /** @var string Hilos profile security page - the second factor (HIL-494) */
    public const string HILOS_PROFILE_SECURITY = 'hilos_profile_security';

    /** @var string Personal legal acceptances (HIL-498) */
    public const string HILOS_PROFILE_AGREEMENTS = 'hilos_profile_agreements';

    /** @var string Legal revision history and personal acceptance dates (HIL-498) */
    public const string HILOS_PROFILE_AGREEMENTS_HISTORY = 'hilos_profile_agreements_history';

    /** @var string Current-user personal data copy (HIL-1177) */
    public const string HILOS_PROFILE_DATA = 'hilos_profile_data';

    /** @var string Hilos settings page */
    public const string HILOS_SETTINGS = 'hilos_settings';

    /** @var string Theme appearance settings page */
    public const string HILOS_APPEARANCE = 'hilos_appearance';

    /** @var string Hilos internationalization hub */
    public const string HILOS_I18N = 'hilos_i18n';

    /** @var string Hilos I18n — languages list */
    public const string HILOS_I18N_LANGUAGES = 'hilos_i18n_languages';

    /** @var string Hilos I18n — countries list */
    public const string HILOS_I18N_COUNTRIES = 'hilos_i18n_countries';

    /** @var string Hilos I18n — entities list */
    public const string HILOS_I18N_ENTITIES = 'hilos_i18n_entities';

    /** @var string Hilos I18n — UI pages list */
    public const string HILOS_I18N_UI_PAGES = 'hilos_i18n_ui_pages';

    /** @var string Hilos I18n — groups list */
    public const string HILOS_I18N_GROUPS = 'hilos_i18n_groups';

    /** @var string Hilos I18n — actions list */
    public const string HILOS_I18N_ACTIONS = 'hilos_i18n_actions';

    /** @var string Hilos I18n — emails list */
    public const string HILOS_I18N_EMAILS = 'hilos_i18n_emails';

    /** @var string Hilos I18n — single language */
    public const string HILOS_I18N_LANGUAGE = 'hilos_i18n_language';

    /** @var string Hilos I18n — names of one language */
    public const string HILOS_I18N_LANGUAGE_NAMES = 'hilos_i18n_language_names';

    /** @var string Hilos I18n — locales of one language */
    public const string HILOS_I18N_LANGUAGE_LOCALES = 'hilos_i18n_language_locales';

    /** @var string Hilos I18n — single country */
    public const string HILOS_I18N_COUNTRY = 'hilos_i18n_country';

    /** @var string Hilos I18n — names of one country */
    public const string HILOS_I18N_COUNTRY_NAMES = 'hilos_i18n_country_names';

    /** @var string Hilos I18n — single UI page */
    public const string HILOS_I18N_UI_PAGE = 'hilos_i18n_ui_page';

    /** @var string Hilos I18n — single group */
    public const string HILOS_I18N_GROUP = 'hilos_i18n_group';

    /** @var string Hilos I18n — single action */
    public const string HILOS_I18N_ACTION = 'hilos_i18n_action';

    /** @var string Hilos I18n — translate entity */
    public const string HILOS_I18N_TRANSLATE_ENTITY = 'hilos_i18n_translate_entity';

    /** @var string Hilos I18n — translate UI page */
    public const string HILOS_I18N_TRANSLATE_UI_PAGE = 'hilos_i18n_translate_ui_page';

    /** @var string Hilos I18n — translate UI page item */
    public const string HILOS_I18N_TRANSLATE_UI_PAGE_ITEM = 'hilos_i18n_translate_ui_page_item';

    /** @var string Hilos I18n — translate group */
    public const string HILOS_I18N_TRANSLATE_GROUP = 'hilos_i18n_translate_group';

    /** @var string Hilos I18n — translate group item */
    public const string HILOS_I18N_TRANSLATE_GROUP_ITEM = 'hilos_i18n_translate_group_item';

    /** @var string Hilos I18n — translate action error */
    public const string HILOS_I18N_TRANSLATE_ACTION_ERROR = 'hilos_i18n_translate_action_error';

    /** @var string Hilos I18n — translate email */
    public const string HILOS_I18N_TRANSLATE_EMAIL = 'hilos_i18n_translate_email';

    /** @var string Hilos superfans page (project validation robots) */
    public const string HILOS_SUPERFANS = 'hilos_superfans';

    /** @var string Hilos superfan page */
    public const string HILOS_SUPERFAN = 'hilos_superfan';

    /** @var string Hilos analytics page (visit statistics) */
    public const string HILOS_ANALYTICS = 'hilos_analytics';

    /** @var string Browser sessions seen in the selected period */
    public const string HILOS_ANALYTICS_BROWSER_SESSIONS = 'hilos_analytics_browser_sessions';

    /** @var string People who signed into analytics browser sessions */
    public const string HILOS_ANALYTICS_PEOPLE = 'hilos_analytics_people';

    /** @var string Actions recorded in one analytics browser session */
    public const string HILOS_ANALYTICS_BROWSER_SESSION = 'hilos_analytics_browser_session';

    /** @var string Browser sessions in which one person signed in last */
    public const string HILOS_ANALYTICS_PERSON = 'hilos_analytics_person';

    /** @var string Hilos backups list */
    public const string HILOS_BACKUP = 'hilos_backup';

    /** @var string Status overview */
    public const string HILOS_STATUS = 'hilos_status';

    /** @var string Scheduled Status maintenance administration */
    public const string HILOS_STATUS_WORKS = 'hilos_status_works';

    /** @var string Completed Status incidents and maintenance periods */
    public const string HILOS_STATUS_HISTORY = 'hilos_status_history';

    /** @var string Read-only Status component window */
    public const string HILOS_STATUS_COMPONENTS = 'hilos_status_components';

    /** @var string Status subscriber administration */
    public const string HILOS_STATUS_SUBSCRIBERS = 'hilos_status_subscribers';

    /** @var string Hilos maintenance section - the freeze and the verifier circle (HIL-1119) */
    public const string HILOS_MAINTENANCE = 'hilos_maintenance';

    /** @var string Verifier circle in the maintenance section */
    public const string HILOS_MAINTENANCE_CIRCLE = 'hilos_maintenance_circle';

    /** @var string Words used to announce maintenance screens (HIL-1677) */
    public const string HILOS_MAINTENANCE_WORDS = 'hilos_maintenance_words';

    /** @var string Cluster nodes and their maintenance reports */
    public const string HILOS_MAINTENANCE_NODES = 'hilos_maintenance_nodes';

    /** @var string Hilos daemon dashboard */
    public const string HILOS_DAEMON = 'hilos_daemon';

    /** @var string Hilos daemon — agent placement */
    public const string HILOS_DAEMON_PLACEMENT = 'hilos_daemon_placement';

    /** @var string Hilos daemon — one node overview */
    public const string HILOS_DAEMON_NODE = 'hilos_daemon_node';

    /** @var string Hilos daemon — workers list */
    public const string HILOS_DAEMON_WORKERS = 'hilos_daemon_workers';

    /** @var string Hilos daemon — agents list */
    public const string HILOS_DAEMON_AGENTS = 'hilos_daemon_agents';

    /** @var string Hilos daemon — cron list */
    public const string HILOS_DAEMON_CRON = 'hilos_daemon_cron';

    /** @var string Hilos daemon — websocket connections list */
    public const string HILOS_DAEMON_WEBSOCKETS = 'hilos_daemon_websockets';

    /** @var string Hilos daemon — HTTP server detail */
    public const string HILOS_DAEMON_HTTP_SERVER = 'hilos_daemon_http_server';

    /** @var string Hilos daemon — node environment */
    public const string HILOS_DAEMON_ENV = 'hilos_daemon_env';

    /** @var string Hilos daemon — environment orphans of one node */
    public const string HILOS_DAEMON_ENV_ORPHANS = 'hilos_daemon_env_orphans';

    /** @var string Hilos daemon — environment differences across the cluster */
    public const string HILOS_DAEMON_ENV_MISMATCH = 'hilos_daemon_env_mismatch';

    /** @var string Hilos logs overview */
    public const string HILOS_LOGS = 'hilos_logs';

    /** @var string Hilos logs — by key */
    public const string HILOS_LOGS_KEYS = 'hilos_logs_keys';

    /** @var string Hilos logs — by worker */
    public const string HILOS_LOGS_WORKERS = 'hilos_logs_workers';

    /** @var string Hilos logs — rotation history */
    public const string HILOS_LOGS_ROTATIONS = 'hilos_logs_rotations';

    /** @var string Hilos logs — viewer */
    public const string HILOS_LOGS_VIEW = 'hilos_logs_view';

    /** @var string Hilos logs — logging modes */
    public const string HILOS_LOGS_SETTINGS = 'hilos_logs_settings';

    /** @var string Hilos — users list */
    public const string HILOS_USERS = 'hilos_users';

    /** @var string Hilos — single user (view/edit) */
    public const string HILOS_USER = 'hilos_user';

    /** @var string Hilos — single user's roles */
    public const string HILOS_USER_ROLES = 'hilos_user_roles';

    /** @var string Hilos — single user's access */
    public const string HILOS_USER_ACCESS = 'hilos_user_access';

    /** @var string Hilos — single user's sessions */
    public const string HILOS_USER_SESSIONS = 'hilos_user_sessions';

    /** @var string Hilos — roles list */
    public const string HILOS_ROLES = 'hilos_roles';

    /** @var string Hilos — moderation root */
    public const string HILOS_MODERATION = 'hilos_moderation';

    /** @var string Hilos — one declared moderation kind */
    public const string HILOS_MODERATION_KIND = 'hilos_moderation_kind';

    /** @var string Hilos — own rules of one declared moderation kind */
    public const string HILOS_MODERATION_KIND_RULES = 'hilos_moderation_kind_rules';

    /** @var string Hilos — MCP and Skills hub */
    public const string HILOS_MCP_SKILLS = 'hilos_mcp_skills';

    /** @var string Hilos — single MCP (detail) */
    public const string HILOS_MCP_SKILLS_MCP = 'hilos_mcp_skills_mcp';

    /** @var string Hilos — MCP usage / log overview */
    public const string HILOS_MCP_SKILLS_MCP_LOGS = 'hilos_mcp_skills_mcp_logs';

    /** @var string Hilos — MCP log viewer */
    public const string HILOS_MCP_SKILLS_MCP_LOGS_VIEW = 'hilos_mcp_skills_mcp_logs_view';

    /** @var string Hilos — System Intelligence Layer dashboard */
    public const string HILOS_SIL = 'hilos_sil';

    /** @var string Hilos — SIL requests list */
    public const string HILOS_SIL_REQUESTS = 'hilos_sil_requests';

    /** @var string Hilos — SIL user history */
    public const string HILOS_SIL_USER_HISTORY = 'hilos_sil_user_history';

    /** @var string Hilos — communications channels hub */
    public const string HILOS_COMMUNICATIONS = 'hilos_communications';

    /** @var string Hilos — single communication channel (detail) */
    public const string HILOS_COMMUNICATIONS_CHANNEL = 'hilos_communications_channel';

    /** @var string Hilos — communication channel configuration fields */
    public const string HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION = 'hilos_communications_channel_configuration';

    /** @var string Hilos — channel deliveries log */
    public const string HILOS_COMMUNICATIONS_DELIVERIES = 'hilos_communications_deliveries';

    /** @var string Hilos — email letter frame */
    public const string HILOS_COMMUNICATIONS_CHANNEL_FRAME = 'hilos_communications_channel_frame';

    /** @var string Hilos — security center overview */
    public const string HILOS_SECURITY = 'hilos_security';

    /** @var string Hilos — two-factor authentication */
    public const string HILOS_SECURITY_2FA = 'hilos_security_2fa';

    /** @var string Hilos — operations that ask for confirmation, a child of two-factor (HIL-1204) */
    public const string HILOS_SECURITY_STEP_UP = 'hilos_security_step_up';

    /** @var string Hilos — OAuth login providers list */
    public const string HILOS_SECURITY_OAUTH = 'hilos_security_oauth';

    /** @var string Hilos — single OAuth provider (detail) */
    public const string HILOS_SECURITY_OAUTH_PROVIDER = 'hilos_security_oauth_provider';

    /** @var string Hilos — sign-in methods an installation offers (HIL-427) */
    public const string HILOS_SECURITY_SIGN_IN_METHODS = 'hilos_security_sign_in_methods';

    /** @var string Hilos — whether and within which limits an administrator may act in another person's account (HIL-1170) */
    public const string HILOS_SECURITY_IMPERSONATION = 'hilos_security_impersonation';

    /** @var string Hilos — Integrations section overview (HIL-2441) */
    public const string HILOS_INTEGRATIONS = 'hilos_integrations';

    /** @var string Hilos — Integrations: Service keys tab (HIL-2442) */
    public const string HILOS_INTEGRATIONS_SECRETS = 'hilos_integrations_secrets';

    /** @var string Hilos — Contacts admin section (HIL-2491) */
    public const string HILOS_CONTACTS = 'hilos_contacts';

    /** @var string Hilos — billing (payment providers) hub */
    public const string HILOS_BILLING = 'hilos_billing';

    /** @var string Hilos — single payment provider (config) */
    public const string HILOS_BILLING_PROVIDER = 'hilos_billing_provider';

    /** @var string Hilos — payments for a provider */
    public const string HILOS_BILLING_PAYMENTS = 'hilos_billing_payments';

    /** @var string Hilos — refunds for a provider */
    public const string HILOS_BILLING_REFUNDS = 'hilos_billing_refunds';

    /** @var string Hilos — change log dashboard (audit triggers / config) */
    public const string HILOS_CHANGE_LOG = 'hilos_change_log';

    /** Hilos — change log feed. */
    public const string HILOS_CHANGE_LOG_FEED = 'hilos_change_log_feed';

    /** Hilos — change log noisy columns. */
    public const string HILOS_CHANGE_LOG_NOISY = 'hilos_change_log_noisy';

    /** Hilos — change log archive batches. */
    public const string HILOS_CHANGE_LOG_ARCHIVE = 'hilos_change_log_archive';

    /** @var string Hilos — change log tracked tables list */
    public const string HILOS_CHANGE_LOG_TABLES = 'hilos_change_log_tables';

    /** @var string Hilos — change log single tracked table detail */
    public const string HILOS_CHANGE_LOG_TABLE = 'hilos_change_log_table';

    /** Hilos — change log table columns. */
    public const string HILOS_CHANGE_LOG_TABLE_COLUMNS = 'hilos_change_log_table_columns';

    /** Hilos — change log table triggers. */
    public const string HILOS_CHANGE_LOG_TABLE_TRIGGERS = 'hilos_change_log_table_triggers';

    /** Hilos — change log table history. */
    public const string HILOS_CHANGE_LOG_TABLE_HISTORY = 'hilos_change_log_table_history';

    /** @var string Hilos — public About page */
    public const string HILOS_ABOUT = 'hilos_about';

    /** Hilos — public Contacts page. */
    public const string HILOS_PUBLIC_CONTACTS = 'hilos_public_contacts';

    /** @var string Hilos — public Terms page */
    public const string HILOS_TERMS = 'hilos_terms';

    /** @var string Hilos — public Privacy page */
    public const string HILOS_PRIVACY = 'hilos_privacy';

    /** @var string Hilos — public Terms history page */
    public const string HILOS_TERMS_HISTORY = 'hilos_terms_history';

    /** @var string Hilos — public Privacy history page */
    public const string HILOS_PRIVACY_HISTORY = 'hilos_privacy_history';

    /** @var string Hilos — public License page */
    public const string HILOS_LICENSE = 'hilos_license';

    /** Hilos — public dependency inventory page. */
    public const string HILOS_LICENSE_DEPENDENCIES = 'hilos_license_dependencies';

    /** Legal administration pages. */
    public const string HILOS_LEGAL = 'hilos_legal';
    public const string HILOS_LEGAL_DOCUMENTS = 'hilos_legal_documents';
    public const string HILOS_LEGAL_DOCUMENT = 'hilos_legal_document';
    public const string HILOS_LEGAL_DOCUMENT_SET = 'hilos_legal_document_set';
    public const string HILOS_LEGAL_DOCUMENT_DEVIATIONS = 'hilos_legal_document_deviations';
    public const string HILOS_LEGAL_DOCUMENT_REVISIONS = 'hilos_legal_document_revisions';
    public const string HILOS_LEGAL_REVISION = 'hilos_legal_revision';
    public const string HILOS_LEGAL_REVISION_TEXT = 'hilos_legal_revision_text';
    public const string HILOS_LEGAL_ACCEPTANCES = 'hilos_legal_acceptances';
    public const string HILOS_LEGAL_SETTINGS = 'hilos_legal_settings';
}
