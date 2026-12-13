// The framework's own page map: the keys and cold-load route declarations of the
// Hilos admin section (dashboard, i18n, daemon, logs, users, MCP/skills, SIL,
// communications, security, integrations, billing, change log) and the public
// framework pages listed in HILOS_SITE_MAP for the footer, Site map, and
// prerender build. The framework owns their URL layout. A project mounts them
// by merging HILOS_ROUTE_DECLARATIONS into its own route map rather than
// restating them, and supplies the content component mapped to each key. Keys
// mirror PHP `HilosPageConstants` and the paths mirror the framework rows of
// the page catalog; both must stay byte-identical to their backend counterparts
// (the page key is the subscription wire identity, the path is the canonical
// admin URL).
// PUBLIC_STATUS is the sole exception: it reads public nginx files, has no
// backend page or subscription, and remains readable without a handshake.
// Every declaration also states whether its page is an administrative surface,
// which is what keeps a framework page out of the public half of the app.
//
// Admin page headings are text in the visitor's language. The label, the lead,
// and the place in the admin tree live in the PHP catalog
// (Database/Pages/HilosPageCatalog) and reach the page in its own page_response;
// the frontend reads them through routing/hilosPageIdentity. Icons are frontend
// metadata on the declarations below, resolved by page key in HilosRouter.
// A URL is not translated, and a cold load has to resolve a path to a page key
// before the socket is up, which is why the addresses stay here.

import { type HilosRouteDeclaration } from './PageRouter.js'

/** Framework page keys; all except PUBLIC_STATUS mirror PHP `HilosPageConstants`. */
export const HilosPages = {
  DASHBOARD: 'hilos',
  PROFILE: 'hilos_profile',
  PROFILE_SIGN_IN: 'hilos_profile_sign_in',
  PROFILE_NOTIFICATIONS: 'hilos_profile_notifications',
  PROFILE_SESSIONS: 'hilos_profile_sessions',
  PROFILE_DEVICES: 'hilos_profile_devices',
  PROFILE_SECURITY: 'hilos_profile_security',
  PROFILE_AGREEMENTS: 'hilos_profile_agreements',
  PROFILE_AGREEMENTS_HISTORY: 'hilos_profile_agreements_history',
  PROFILE_DATA: 'hilos_profile_data',
  SETTINGS: 'hilos_settings',
  APPEARANCE: 'hilos_appearance',
  ANALYTICS: 'hilos_analytics',
  ANALYTICS_PEOPLE: 'hilos_analytics_people',
  ANALYTICS_BROWSER_SESSIONS: 'hilos_analytics_browser_sessions',
  ANALYTICS_BROWSER_SESSION: 'hilos_analytics_browser_session',
  ANALYTICS_PERSON: 'hilos_analytics_person',
  ROLES: 'hilos_roles',
  MODERATION: 'hilos_moderation',
  MODERATION_KIND: 'hilos_moderation_kind',
  MODERATION_KIND_RULES: 'hilos_moderation_kind_rules',
  BACKUP: 'hilos_backup',
  MAINTENANCE: 'hilos_maintenance',
  MAINTENANCE_CIRCLE: 'hilos_maintenance_circle',
  MAINTENANCE_WORDS: 'hilos_maintenance_words',
  MAINTENANCE_NODES: 'hilos_maintenance_nodes',
  STATUS: 'hilos_status',
  STATUS_COMPONENTS: 'hilos_status_components',
  STATUS_SUBSCRIBERS: 'hilos_status_subscribers',
  STATUS_WORKS: 'hilos_status_works',
  STATUS_HISTORY: 'hilos_status_history',
  SUPERFANS: 'hilos_superfans',
  SUPERFAN: 'hilos_superfan',
  I18N: 'hilos_i18n',
  I18N_LANGUAGES: 'hilos_i18n_languages',
  I18N_COUNTRIES: 'hilos_i18n_countries',
  I18N_ENTITIES: 'hilos_i18n_entities',
  I18N_UI_PAGES: 'hilos_i18n_ui_pages',
  I18N_GROUPS: 'hilos_i18n_groups',
  I18N_ACTIONS: 'hilos_i18n_actions',
  I18N_EMAILS: 'hilos_i18n_emails',
  I18N_LANGUAGE: 'hilos_i18n_language',
  I18N_LANGUAGE_NAMES: 'hilos_i18n_language_names',
  I18N_LANGUAGE_LOCALES: 'hilos_i18n_language_locales',
  I18N_COUNTRY: 'hilos_i18n_country',
  I18N_COUNTRY_NAMES: 'hilos_i18n_country_names',
  I18N_UI_PAGE: 'hilos_i18n_ui_page',
  I18N_GROUP: 'hilos_i18n_group',
  I18N_ACTION: 'hilos_i18n_action',
  I18N_TRANSLATE_ENTITY: 'hilos_i18n_translate_entity',
  I18N_TRANSLATE_UI_PAGE: 'hilos_i18n_translate_ui_page',
  I18N_TRANSLATE_UI_PAGE_ITEM: 'hilos_i18n_translate_ui_page_item',
  I18N_TRANSLATE_GROUP: 'hilos_i18n_translate_group',
  I18N_TRANSLATE_GROUP_ITEM: 'hilos_i18n_translate_group_item',
  I18N_TRANSLATE_ACTION_ERROR: 'hilos_i18n_translate_action_error',
  I18N_TRANSLATE_EMAIL: 'hilos_i18n_translate_email',
  CHANGE_LOG: 'hilos_change_log',
  CHANGE_LOG_FEED: 'hilos_change_log_feed',
  CHANGE_LOG_TABLES: 'hilos_change_log_tables',
  CHANGE_LOG_NOISY: 'hilos_change_log_noisy',
  CHANGE_LOG_ARCHIVE: 'hilos_change_log_archive',
  CHANGE_LOG_TABLE: 'hilos_change_log_table',
  CHANGE_LOG_TABLE_COLUMNS: 'hilos_change_log_table_columns',
  CHANGE_LOG_TABLE_TRIGGERS: 'hilos_change_log_table_triggers',
  CHANGE_LOG_TABLE_HISTORY: 'hilos_change_log_table_history',
  DAEMON: 'hilos_daemon',
  DAEMON_PLACEMENT: 'hilos_daemon_placement',
  DAEMON_NODE: 'hilos_daemon_node',
  DAEMON_WORKERS: 'hilos_daemon_workers',
  DAEMON_AGENTS: 'hilos_daemon_agents',
  DAEMON_CRON: 'hilos_daemon_cron',
  DAEMON_WEBSOCKETS: 'hilos_daemon_websockets',
  DAEMON_HTTP_SERVER: 'hilos_daemon_http_server',
  DAEMON_ENV: 'hilos_daemon_env',
  DAEMON_ENV_ORPHANS: 'hilos_daemon_env_orphans',
  DAEMON_ENV_MISMATCH: 'hilos_daemon_env_mismatch',
  LOGS: 'hilos_logs',
  LOGS_KEYS: 'hilos_logs_keys',
  LOGS_WORKERS: 'hilos_logs_workers',
  LOGS_ROTATIONS: 'hilos_logs_rotations',
  LOGS_SETTINGS: 'hilos_logs_settings',
  LOGS_VIEW: 'hilos_logs_view',
  USERS: 'hilos_users',
  USER: 'hilos_user',
  USER_ROLES: 'hilos_user_roles',
  USER_ACCESS: 'hilos_user_access',
  USER_SESSIONS: 'hilos_user_sessions',
  MCP_SKILLS: 'hilos_mcp_skills',
  MCP_SKILLS_MCP: 'hilos_mcp_skills_mcp',
  MCP_SKILLS_MCP_LOGS: 'hilos_mcp_skills_mcp_logs',
  MCP_SKILLS_MCP_LOGS_VIEW: 'hilos_mcp_skills_mcp_logs_view',
  SIL: 'hilos_sil',
  SIL_REQUESTS: 'hilos_sil_requests',
  SIL_USER_HISTORY: 'hilos_sil_user_history',
  COMMUNICATIONS: 'hilos_communications',
  COMMUNICATIONS_CHANNEL: 'hilos_communications_channel',
  COMMUNICATIONS_CHANNEL_CONFIGURATION:
    'hilos_communications_channel_configuration',
  COMMUNICATIONS_DELIVERIES: 'hilos_communications_deliveries',
  COMMUNICATIONS_CHANNEL_FRAME: 'hilos_communications_channel_frame',
  SECURITY: 'hilos_security',
  SECURITY_2FA: 'hilos_security_2fa',
  SECURITY_STEP_UP: 'hilos_security_step_up',
  SECURITY_OAUTH: 'hilos_security_oauth',
  SECURITY_OAUTH_PROVIDER: 'hilos_security_oauth_provider',
  SECURITY_SIGN_IN_METHODS: 'hilos_security_sign_in_methods',
  SECURITY_IMPERSONATION: 'hilos_security_impersonation',
  INTEGRATIONS: 'hilos_integrations',
  INTEGRATIONS_SECRETS: 'hilos_integrations_secrets',
  CONTACTS: 'hilos_contacts',
  LEGAL: 'hilos_legal',
  LEGAL_DOCUMENTS: 'hilos_legal_documents',
  LEGAL_DOCUMENT: 'hilos_legal_document',
  LEGAL_DOCUMENT_SET: 'hilos_legal_document_set',
  LEGAL_DOCUMENT_DEVIATIONS: 'hilos_legal_document_deviations',
  LEGAL_DOCUMENT_REVISIONS: 'hilos_legal_document_revisions',
  LEGAL_REVISION: 'hilos_legal_revision',
  LEGAL_REVISION_TEXT: 'hilos_legal_revision_text',
  LEGAL_ACCEPTANCES: 'hilos_legal_acceptances',
  LEGAL_SETTINGS: 'hilos_legal_settings',
  BILLING: 'hilos_billing',
  BILLING_PROVIDER: 'hilos_billing_provider',
  BILLING_PAYMENTS: 'hilos_billing_payments',
  BILLING_REFUNDS: 'hilos_billing_refunds',
  PUBLIC_STATUS: 'status',
  PUBLIC_CONTACTS: 'hilos_public_contacts',
  ABOUT: 'hilos_about',
  TERMS: 'hilos_terms',
  TERMS_HISTORY: 'hilos_terms_history',
  PRIVACY: 'hilos_privacy',
  PRIVACY_HISTORY: 'hilos_privacy_history',
  LICENSE: 'hilos_license',
  LICENSE_DEPENDENCIES: 'hilos_license_dependencies',
} as const

/** A framework page key: one of the values of {@link HilosPages}. */
export type HilosPageKey = (typeof HilosPages)[keyof typeof HilosPages]

/**
 * Hilos admin page key → route declaration, mirroring the framework rows of
 * the page catalog. `{name}` segments are route params captured at match time,
 * and `admin` states whether the page is an administrative surface — true for
 * the admin section, false for the profile and the public footer pages. A
 * project overlays this with its own declarations to mount the admin. The table
 * is declared total over {@link HilosPageKey}, so a page key that forgets its
 * route is a compile error. Optional icons belong to this frontend registry.
 */
export const HILOS_ROUTE_DECLARATIONS: Record<
  HilosPageKey,
  HilosRouteDeclaration
> = {
  [HilosPages.DASHBOARD]: { path: '/hilos', admin: true },
  [HilosPages.PROFILE]: { path: '/profile', admin: false },
  [HilosPages.PROFILE_SIGN_IN]: { path: '/profile/sign-in', admin: false },
  [HilosPages.PROFILE_NOTIFICATIONS]: {
    path: '/profile/notifications',
    admin: false,
  },
  [HilosPages.PROFILE_SESSIONS]: { path: '/profile/sessions', admin: false },
  [HilosPages.PROFILE_DEVICES]: { path: '/profile/devices', admin: false },
  [HilosPages.PROFILE_SECURITY]: { path: '/profile/security', admin: false },
  [HilosPages.PROFILE_AGREEMENTS]: {
    path: '/profile/agreements',
    admin: false,
  },
  [HilosPages.PROFILE_AGREEMENTS_HISTORY]: {
    path: '/profile/agreements/history',
    admin: false,
  },
  [HilosPages.PROFILE_DATA]: { path: '/profile/data', admin: false },
  [HilosPages.SETTINGS]: {
    path: '/hilos/settings',
    admin: true,
    icon: 'bi-sliders',
  },
  [HilosPages.APPEARANCE]: {
    path: '/hilos/appearance',
    admin: true,
    icon: 'bi-palette',
  },
  [HilosPages.ANALYTICS]: {
    path: '/hilos/analytics',
    admin: true,
    icon: 'bi-bar-chart',
  },
  [HilosPages.ANALYTICS_PEOPLE]: {
    path: '/hilos/analytics/people',
    admin: true,
  },
  [HilosPages.ANALYTICS_BROWSER_SESSION]: {
    path: '/hilos/analytics/browser-session/{browserSessionId}',
    admin: true,
    paramPatterns: { browserSessionId: '\\+?\\d+' },
    icon: 'bi-window',
  },
  [HilosPages.ANALYTICS_BROWSER_SESSIONS]: {
    path: '/hilos/analytics/browser-sessions/{period?}',
    admin: true,
    paramPatterns: { period: '(?!\\+?\\d+(?![\\s\\S]))[\\s\\S]+' },
  },
  [HilosPages.ANALYTICS_PERSON]: {
    path: '/hilos/analytics/person/{userId}',
    admin: true,
  },
  [HilosPages.ROLES]: {
    path: '/hilos/roles',
    admin: true,
    icon: 'bi-person-badge',
  },
  [HilosPages.MODERATION]: {
    path: '/hilos/moderation',
    admin: true,
    icon: 'bi-shield-check',
  },
  [HilosPages.MODERATION_KIND]: {
    path: '/hilos/moderation/kind/{kind}',
    admin: true,
    icon: 'bi-shield-check',
  },
  [HilosPages.MODERATION_KIND_RULES]: {
    path: '/hilos/moderation/kind/{kind}/rules',
    admin: true,
  },
  [HilosPages.BACKUP]: { path: '/hilos/backup', admin: true, icon: 'bi-safe2' },
  [HilosPages.MAINTENANCE]: {
    path: '/hilos/maintenance',
    admin: true,
    icon: 'bi-tools',
  },
  [HilosPages.MAINTENANCE_CIRCLE]: {
    path: '/hilos/maintenance/circle',
    admin: true,
  },
  [HilosPages.MAINTENANCE_WORDS]: {
    path: '/hilos/maintenance/words',
    admin: true,
  },
  [HilosPages.MAINTENANCE_NODES]: {
    path: '/hilos/maintenance/nodes',
    admin: true,
  },
  [HilosPages.STATUS]: {
    path: '/hilos/status',
    admin: true,
    icon: 'bi-activity',
  },
  [HilosPages.STATUS_COMPONENTS]: {
    path: '/hilos/status/components',
    admin: true,
  },
  [HilosPages.STATUS_SUBSCRIBERS]: {
    path: '/hilos/status/subscribers',
    admin: true,
  },
  [HilosPages.STATUS_WORKS]: { path: '/hilos/status/works', admin: true },
  [HilosPages.STATUS_HISTORY]: { path: '/hilos/status/history', admin: true },
  [HilosPages.SUPERFANS]: { path: '/hilos/superfans', admin: true },
  [HilosPages.SUPERFAN]: {
    path: '/hilos/superfan/{agentId}',
    admin: true,
  },
  [HilosPages.I18N]: { path: '/hilos/i18n', admin: true, icon: 'bi-translate' },
  [HilosPages.I18N_LANGUAGES]: { path: '/hilos/i18n/languages', admin: true },
  [HilosPages.I18N_COUNTRIES]: { path: '/hilos/i18n/countries', admin: true },
  [HilosPages.I18N_ENTITIES]: { path: '/hilos/i18n/entities', admin: true },
  [HilosPages.I18N_UI_PAGES]: { path: '/hilos/i18n/ui-pages', admin: true },
  [HilosPages.I18N_GROUPS]: { path: '/hilos/i18n/groups', admin: true },
  [HilosPages.I18N_ACTIONS]: { path: '/hilos/i18n/actions', admin: true },
  [HilosPages.I18N_EMAILS]: { path: '/hilos/i18n/emails', admin: true },
  [HilosPages.I18N_LANGUAGE]: {
    path: '/hilos/i18n/language/{languageId}',
    admin: true,
    paramPatterns: { languageId: '[1-9][0-9]*' },
  },
  [HilosPages.I18N_LANGUAGE_NAMES]: {
    path: '/hilos/i18n/language/{languageId}/names',
    admin: true,
    paramPatterns: { languageId: '[1-9][0-9]*' },
  },
  [HilosPages.I18N_LANGUAGE_LOCALES]: {
    path: '/hilos/i18n/language/{languageId}/locales',
    admin: true,
    paramPatterns: { languageId: '[1-9][0-9]*' },
  },
  [HilosPages.I18N_COUNTRY]: {
    path: '/hilos/i18n/country/{countryId}',
    admin: true,
    paramPatterns: { countryId: '[1-9][0-9]*' },
  },
  [HilosPages.I18N_COUNTRY_NAMES]: {
    path: '/hilos/i18n/country/{countryId}/names',
    admin: true,
    paramPatterns: { countryId: '[1-9][0-9]*' },
  },
  [HilosPages.I18N_UI_PAGE]: {
    path: '/hilos/i18n/ui-page/{uiPageId}',
    admin: true,
  },
  [HilosPages.I18N_GROUP]: {
    path: '/hilos/i18n/group/{groupId}',
    admin: true,
  },
  [HilosPages.I18N_ACTION]: {
    path: '/hilos/i18n/action/{actionId}',
    admin: true,
  },
  [HilosPages.I18N_TRANSLATE_ENTITY]: {
    path: '/hilos/i18n/translate/entity/{entityId}',
    admin: true,
  },
  [HilosPages.I18N_TRANSLATE_UI_PAGE]: {
    path: '/hilos/i18n/translate/ui-page/{uiPageId}',
    admin: true,
  },
  [HilosPages.I18N_TRANSLATE_UI_PAGE_ITEM]: {
    path: '/hilos/i18n/translate/ui-page/{uiPageId}/item/{itemId}',
    admin: true,
  },
  [HilosPages.I18N_TRANSLATE_GROUP]: {
    path: '/hilos/i18n/translate/group/{groupId}',
    admin: true,
  },
  [HilosPages.I18N_TRANSLATE_GROUP_ITEM]: {
    path: '/hilos/i18n/translate/group/{groupId}/item/{itemId}',
    admin: true,
  },
  [HilosPages.I18N_TRANSLATE_ACTION_ERROR]: {
    path: '/hilos/i18n/translate/action/{actionId}/error/{errorId}',
    admin: true,
  },
  [HilosPages.I18N_TRANSLATE_EMAIL]: {
    path: '/hilos/i18n/translate/email/{emailId}',
    admin: true,
  },
  [HilosPages.CHANGE_LOG]: {
    path: '/hilos/change-log',
    admin: true,
    icon: 'bi-clock-history',
  },
  [HilosPages.CHANGE_LOG_FEED]: { path: '/hilos/change-log/feed', admin: true },
  [HilosPages.CHANGE_LOG_NOISY]: {
    path: '/hilos/change-log/noisy',
    admin: true,
  },
  [HilosPages.CHANGE_LOG_ARCHIVE]: {
    path: '/hilos/change-log/archive',
    admin: true,
  },
  [HilosPages.CHANGE_LOG_TABLES]: {
    path: '/hilos/change-log/tables',
    admin: true,
  },
  [HilosPages.CHANGE_LOG_TABLE]: {
    path: '/hilos/change-log/table/{tableId}',
    admin: true,
    icon: 'bi-table',
  },
  [HilosPages.CHANGE_LOG_TABLE_COLUMNS]: {
    path: '/hilos/change-log/table/{tableId}/columns',
    admin: true,
  },
  [HilosPages.CHANGE_LOG_TABLE_TRIGGERS]: {
    path: '/hilos/change-log/table/{tableId}/triggers',
    admin: true,
  },
  [HilosPages.CHANGE_LOG_TABLE_HISTORY]: {
    path: '/hilos/change-log/table/{tableId}/history/{record?}',
    admin: true,
  },
  [HilosPages.DAEMON]: { path: '/hilos/daemon', admin: true, icon: 'bi-cpu' },
  [HilosPages.DAEMON_PLACEMENT]: {
    path: '/hilos/daemon/placement',
    admin: true,
  },
  [HilosPages.DAEMON_NODE]: {
    path: '/hilos/daemon/node/{nodeId}',
    admin: true,
    icon: 'bi-hdd-network',
  },
  [HilosPages.DAEMON_WORKERS]: {
    path: '/hilos/daemon/node/{nodeId}/workers',
    admin: true,
  },
  [HilosPages.DAEMON_AGENTS]: {
    path: '/hilos/daemon/node/{nodeId}/agents',
    admin: true,
  },
  [HilosPages.DAEMON_CRON]: {
    path: '/hilos/daemon/node/{nodeId}/cron',
    admin: true,
  },
  [HilosPages.DAEMON_WEBSOCKETS]: {
    path: '/hilos/daemon/node/{nodeId}/websockets',
    admin: true,
  },
  [HilosPages.DAEMON_HTTP_SERVER]: {
    path: '/hilos/daemon/node/{nodeId}/http',
    admin: true,
  },
  [HilosPages.DAEMON_ENV]: {
    path: '/hilos/daemon/node/{nodeId}/env',
    admin: true,
  },
  [HilosPages.DAEMON_ENV_ORPHANS]: {
    path: '/hilos/daemon/node/{nodeId}/env/orphans',
    admin: true,
  },
  [HilosPages.DAEMON_ENV_MISMATCH]: {
    path: '/hilos/daemon/env-mismatch',
    admin: true,
  },
  [HilosPages.LOGS]: {
    path: '/hilos/logs',
    admin: true,
    icon: 'bi-journal-text',
  },
  [HilosPages.LOGS_KEYS]: { path: '/hilos/logs/keys', admin: true },
  [HilosPages.LOGS_WORKERS]: { path: '/hilos/logs/workers', admin: true },
  [HilosPages.LOGS_ROTATIONS]: {
    path: '/hilos/logs/rotations/{state?}',
    admin: true,
  },
  [HilosPages.LOGS_SETTINGS]: { path: '/hilos/logs/settings', admin: true },
  [HilosPages.LOGS_VIEW]: {
    path: '/hilos/logs/view/{nodeId?}/{source?}/{stream?}/{anchor?}',
    admin: true,
  },
  // The optional tail narrows the list to the people past one legal document's
  // deadline (HIL-945): the legal section's root links its count here.
  [HilosPages.USERS]: {
    path: '/hilos/users/{lapsed?}',
    admin: true,
    icon: 'bi-people',
  },
  [HilosPages.USER]: { path: '/hilos/user/{userId}', admin: true },
  [HilosPages.USER_ROLES]: {
    path: '/hilos/user/{userId}/roles',
    admin: true,
  },
  [HilosPages.USER_ACCESS]: {
    path: '/hilos/user/{userId}/access',
    admin: true,
  },
  [HilosPages.USER_SESSIONS]: {
    path: '/hilos/user/{userId}/sessions',
    admin: true,
  },
  [HilosPages.MCP_SKILLS]: {
    path: '/hilos/mcp-skills',
    admin: true,
    icon: 'bi-boxes',
  },
  [HilosPages.MCP_SKILLS_MCP]: {
    path: '/hilos/mcp-skills/server/{mcpId}',
    admin: true,
  },
  [HilosPages.MCP_SKILLS_MCP_LOGS]: {
    path: '/hilos/mcp-skills/server/{mcpId}/logs',
    admin: true,
  },
  [HilosPages.MCP_SKILLS_MCP_LOGS_VIEW]: {
    path: '/hilos/mcp-skills/server/{mcpId}/logs/view',
    admin: true,
  },
  [HilosPages.SIL]: {
    path: '/hilos/sil',
    admin: true,
    icon: 'bi-lightning-charge',
  },
  [HilosPages.SIL_REQUESTS]: { path: '/hilos/sil/requests', admin: true },
  [HilosPages.SIL_USER_HISTORY]: {
    path: '/hilos/sil/users/{userId}',
    admin: true,
  },
  [HilosPages.COMMUNICATIONS]: {
    path: '/hilos/communications',
    admin: true,
    icon: 'bi-envelope-paper',
  },
  [HilosPages.COMMUNICATIONS_CHANNEL]: {
    path: '/hilos/communications/channel/{channelId}',
    admin: true,
    icon: 'bi-envelope-paper',
  },
  [HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION]: {
    path: '/hilos/communications/channel/{channelId}/configuration',
    admin: true,
  },
  [HilosPages.COMMUNICATIONS_DELIVERIES]: {
    path: '/hilos/communications/channel/{channelId}/deliveries',
    admin: true,
  },
  [HilosPages.COMMUNICATIONS_CHANNEL_FRAME]: {
    path: '/hilos/communications/channel/{channelId}/frame',
    admin: true,
  },
  [HilosPages.SECURITY]: {
    path: '/hilos/security',
    admin: true,
    icon: 'bi-shield-lock',
  },
  [HilosPages.SECURITY_2FA]: { path: '/hilos/security/2fa', admin: true },
  [HilosPages.SECURITY_STEP_UP]: {
    path: '/hilos/security/step-up',
    admin: true,
  },
  [HilosPages.SECURITY_OAUTH]: { path: '/hilos/security/oauth', admin: true },
  [HilosPages.SECURITY_OAUTH_PROVIDER]: {
    path: '/hilos/security/oauth/provider/{providerId}',
    admin: true,
  },
  [HilosPages.SECURITY_SIGN_IN_METHODS]: {
    path: '/hilos/security/sign-in-methods',
    admin: true,
  },
  [HilosPages.SECURITY_IMPERSONATION]: {
    path: '/hilos/security/impersonation',
    admin: true,
  },
  [HilosPages.INTEGRATIONS]: {
    path: '/hilos/integrations',
    admin: true,
    icon: 'bi-puzzle',
  },
  [HilosPages.INTEGRATIONS_SECRETS]: {
    path: '/hilos/integrations/secrets',
    admin: true,
  },
  [HilosPages.CONTACTS]: {
    path: '/hilos/contacts',
    admin: true,
    icon: 'bi-person-lines-fill',
  },
  [HilosPages.LEGAL]: {
    path: '/hilos/legal',
    admin: true,
    icon: 'bi-file-earmark-check',
  },
  [HilosPages.LEGAL_DOCUMENTS]: {
    path: '/hilos/legal/documents',
    admin: true,
  },
  [HilosPages.LEGAL_DOCUMENT]: {
    path: '/hilos/legal/document/{documentKey}',
    admin: true,
    icon: 'bi-file-earmark-text',
  },
  [HilosPages.LEGAL_DOCUMENT_SET]: {
    path: '/hilos/legal/document/{documentKey}/set',
    admin: true,
  },
  [HilosPages.LEGAL_DOCUMENT_DEVIATIONS]: {
    path: '/hilos/legal/document/{documentKey}/deviations',
    admin: true,
  },
  [HilosPages.LEGAL_DOCUMENT_REVISIONS]: {
    path: '/hilos/legal/document/{documentKey}/revisions',
    admin: true,
  },
  [HilosPages.LEGAL_REVISION]: {
    path: '/hilos/legal/document/{documentKey}/revision/{revisionId}',
    admin: true,
    icon: 'bi-file-earmark-text',
  },
  [HilosPages.LEGAL_REVISION_TEXT]: {
    path: '/hilos/legal/document/{documentKey}/revision/{revisionId}/text',
    admin: true,
  },
  [HilosPages.LEGAL_ACCEPTANCES]: {
    path: '/hilos/legal/acceptances',
    admin: true,
  },
  [HilosPages.LEGAL_SETTINGS]: { path: '/hilos/legal/settings', admin: true },
  [HilosPages.BILLING]: {
    path: '/hilos/billing',
    admin: true,
    icon: 'bi-credit-card',
  },
  [HilosPages.BILLING_PROVIDER]: {
    path: '/hilos/billing/provider/{providerId}',
    admin: true,
  },
  [HilosPages.BILLING_PAYMENTS]: {
    path: '/hilos/billing/provider/{providerId}/payments',
    admin: true,
  },
  [HilosPages.BILLING_REFUNDS]: {
    path: '/hilos/billing/provider/{providerId}/refunds',
    admin: true,
  },
  [HilosPages.PUBLIC_STATUS]: { path: '/status', admin: false },
  [HilosPages.PUBLIC_CONTACTS]: { path: '/contacts', admin: false },
  [HilosPages.ABOUT]: { path: '/about', admin: false },
  [HilosPages.TERMS]: { path: '/terms', admin: false },
  [HilosPages.TERMS_HISTORY]: { path: '/terms/history', admin: false },
  [HilosPages.PRIVACY]: { path: '/privacy', admin: false },
  [HilosPages.PRIVACY_HISTORY]: { path: '/privacy/history', admin: false },
  [HilosPages.LICENSE]: { path: '/license', admin: false },
  [HilosPages.LICENSE_DEPENDENCIES]: {
    path: '/license/dependencies',
    admin: false,
  },
}

/**
 * Hilos page key → cold-load URL template, derived from
 * `HILOS_ROUTE_DECLARATIONS`. Its readers — the shell's admin gear, footer and
 * Site map links, breadcrumbs, user-detail links, and prerender entries —
 * resolve a page to its URL and ask nothing about the
 * surface type, so the paths stay a map of their own rather than making every
 * one of those call sites read a field it does not use.
 */
export const HILOS_PAGE_ROUTES: Record<string, string> = Object.fromEntries(
  Object.entries(HILOS_ROUTE_DECLARATIONS).map(([page, declaration]) => [
    page,
    declaration.path,
  ]),
)

/** A public framework page that the shell can link to. */
export interface HilosPublicPageLink {
  /** The page key resolved through `HILOS_PAGE_ROUTES`. */
  readonly page: HilosPageKey
  /** The visible link label and the page's contribution to the tab title. */
  readonly label: string
}

/** A main link in the Site map and its placement in the shell and build. */
export interface HilosSiteMapEntry extends HilosPublicPageLink {
  /** An optional companion link on the same Site map row. */
  readonly second?: HilosPublicPageLink
  /** Surface the main link directly in the footer. */
  readonly footer?: true
  /** Emit a static HTML page at build time. */
  readonly prerender?: true
}

/** A named section of the Site map, in display order. */
export interface HilosSiteMapGroup {
  /** The section's visible heading. */
  readonly label: string
  /** The main page links in the section. */
  readonly entries: readonly HilosSiteMapEntry[]
}

/** Public framework pages for the Site map, footer, and prerender build. */
export const HILOS_SITE_MAP: readonly HilosSiteMapGroup[] = [
  {
    label: 'Legal',
    entries: [
      {
        page: HilosPages.TERMS,
        label: 'Terms',
        prerender: true,
        second: { page: HilosPages.TERMS_HISTORY, label: 'Revision history' },
      },
      {
        page: HilosPages.PRIVACY,
        label: 'Privacy',
        footer: true,
        prerender: true,
        second: { page: HilosPages.PRIVACY_HISTORY, label: 'Revision history' },
      },
      {
        page: HilosPages.LICENSE,
        label: 'License',
        prerender: true,
        second: {
          page: HilosPages.LICENSE_DEPENDENCIES,
          label: 'Dependencies',
        },
      },
    ],
  },
  {
    label: 'About',
    entries: [
      { page: HilosPages.ABOUT, label: 'About', prerender: true },
      { page: HilosPages.PUBLIC_CONTACTS, label: 'Contacts' },
      { page: HilosPages.PUBLIC_STATUS, label: 'Status' },
    ],
  },
]

/** Main pages linked directly in the footer, in Site map order. */
export const HILOS_FOOTER_PAGES: readonly HilosPublicPageLink[] =
  HILOS_SITE_MAP.flatMap(({ entries }) =>
    entries.filter(({ footer }) => footer),
  )

/** Main page keys emitted as static HTML, in Site map order. */
export const HILOS_PRERENDER_PAGES: readonly HilosPageKey[] =
  HILOS_SITE_MAP.flatMap(({ entries }) =>
    entries.filter(({ prerender }) => prerender).map(({ page }) => page),
  )
