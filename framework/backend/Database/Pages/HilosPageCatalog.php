<?php

declare(strict_types=1);

namespace Hilos\Database\Pages;

use Hilos\Constants\HilosPageConstants;

/**
 * HilosPageCatalog - Identity of the framework's own admin pages.
 *
 * The admin section is framework functionality, so the framework owns its naming and its tree:
 * every Hilos project gets the same admin pages under the same headings, and a project supplies
 * only the view mapped to each key. A project adds its own pages - or renames one of these for
 * the language of its product - through {@see PageCatalogProviderInterface}.
 *
 * Where the identity of a page is the same value in every language, this constant is the whole
 * source. Once i18n lands, a translation is laid over it and this table stays as the fallback,
 * which is why it lives beside the database layer rather than in `Constants/`.
 *
 * Eight routed pages carry no entry on purpose: `hilos_about`, `hilos_terms`, `hilos_privacy`,
 * `hilos_terms_history`, `hilos_privacy_history` and `hilos_license` are public footer pages rather
 * than catalog sections, and `hilos_superfans` with `hilos_superfan` are the mirror gap HIL-345 answers.
 * A page without an entry is not an error - its subscription simply answers without identity.
 *
 * @see PageCatalogResolver
 */
final class HilosPageCatalog
{
    /** @var string English fallback caption of the owner's first tab */
    public const string OVERVIEW_LABEL = 'Overview';

    /**
     * Admin page identity, keyed by page key.
     *
     * The dashboard is the root of the tree and declares no parent; every other entry names one,
     * and the chain from any page up to the dashboard is what the breadcrumb walks.
     * Dashboard sections below select which page keys become cards.
     *
     * @var array<string, array{
     *     label: string, lead: string, parent?: string,
     *     breadcrumb?: string, entity?: bool, pageHead?: bool
     * }> Catalog metadata per page key
     */
    public const array CATALOG = [
        HilosPageConstants::HILOS_DASHBOARD => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Hilos',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Administrative sections for the project.',
        ],

        HilosPageConstants::HILOS_PROFILE => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Profile',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Your account and everything that belongs to it.',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Profile',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_PROFILE_SIGN_IN => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Ways to sign in',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Ways to sign in',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Password, phone, providers and device keys — every way into this account.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_PROFILE,
        ],
        HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Notifications',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Notifications',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Which channels reach you.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_PROFILE,
        ],
        HilosPageConstants::HILOS_PROFILE_SESSIONS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Sessions',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Sessions',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Where you are signed in. End one sign-in or all others at once.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_PROFILE,
        ],
        HilosPageConstants::HILOS_PROFILE_DEVICES => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Devices',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Devices',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Where push notifications are delivered. Not the same as sessions.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_PROFILE,
        ],
        HilosPageConstants::HILOS_PROFILE_SECURITY => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Security',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Security',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Two-step verification, and what happens if you lose it.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_PROFILE,
        ],

        HilosPageConstants::HILOS_PROFILE_AGREEMENTS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Agreements',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Agreements',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'What you accepted, and when.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_PROFILE,
        ],
        HilosPageConstants::HILOS_PROFILE_AGREEMENTS_HISTORY => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Revision history',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Revision history',
            PageCatalogConstants::CATALOG_ENTRY_LEAD =>
                'Every revision of the terms and the privacy policy, including those before you registered.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_PROFILE_AGREEMENTS,
        ],

        HilosPageConstants::HILOS_PROFILE_DATA => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Your data',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Your data',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Download a copy of what your account holds.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_PROFILE,
        ],

        // — Access & identity —
        HilosPageConstants::HILOS_USERS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Users',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Application users and panel operators: presence, roles, and access.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
        ],
        HilosPageConstants::HILOS_USER => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'User',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A single user: profile, presence, and account actions.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_USERS,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'User',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
        ],
        HilosPageConstants::HILOS_USER_ROLES => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'User roles',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Roles granted to this user and the scope of each grant.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_USER,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Roles',
        ],
        HilosPageConstants::HILOS_USER_ACCESS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'User access',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'What this user may do and which roles grant that access.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_USER,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Access',
        ],
        HilosPageConstants::HILOS_USER_SESSIONS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'User sessions',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'This user\'s sessions and their activity.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_USER,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Sessions',
        ],

        HilosPageConstants::HILOS_LEGAL => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Legal',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'What the project declares, and who accepted it.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Legal',
        ],
        HilosPageConstants::HILOS_LEGAL_DOCUMENTS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Documents',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Declared documents and their acceptance coverage.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_LEGAL,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Documents',
        ],
        HilosPageConstants::HILOS_LEGAL_DOCUMENT => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Document',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'The standard set, project deviations, and declared revisions.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_LEGAL_DOCUMENTS,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Document',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
        ],
        HilosPageConstants::HILOS_LEGAL_DOCUMENT_SET => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Standard set',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'The standard clauses adopted by this document.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_LEGAL_DOCUMENT,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Standard set',
        ],
        HilosPageConstants::HILOS_LEGAL_DOCUMENT_DEVIATIONS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Deviations',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Project differences from the adopted standard clauses.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_LEGAL_DOCUMENT,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Deviations',
        ],
        HilosPageConstants::HILOS_LEGAL_DOCUMENT_REVISIONS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Revisions',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Declared and recorded revisions of this document.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_LEGAL_DOCUMENT,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Revisions',
        ],
        HilosPageConstants::HILOS_LEGAL_REVISION => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Revision',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'The exact text, its changes, and its acceptances.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_LEGAL_DOCUMENT_REVISIONS,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Revision',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
        ],
        HilosPageConstants::HILOS_LEGAL_REVISION_TEXT => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Text',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'The assembled text of this revision.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_LEGAL_REVISION,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Text',
        ],
        HilosPageConstants::HILOS_LEGAL_ACCEPTANCES => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Acceptances',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Who accepted which revision, and when.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_LEGAL,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Acceptances',
        ],
        HilosPageConstants::HILOS_LEGAL_SETTINGS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Settings',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'How consent is given, and what a refusal after the deadline leads to.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_LEGAL,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Settings',
        ],

        // — Configuration & localization —
        HilosPageConstants::HILOS_ROLES => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Roles',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Role catalog and the permission groups assigned to users.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
        ],
        HilosPageConstants::HILOS_MODERATION => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Moderation',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'What is checked before it is shown, and by which rules.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Moderation',
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_MODERATION_KIND => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Kind',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'One declared check and the rules in force.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_MODERATION,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Kind',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_MODERATION_KIND_RULES => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Rules',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Your own rules for this kind.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_MODERATION_KIND,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Rules',
        ],
        HilosPageConstants::HILOS_I18N => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Internationalization',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Languages, countries, locales, and translation screens.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Internationalization',
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_I18N_LANGUAGES => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Languages',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Supported interface languages and their locales.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Languages',
        ],
        HilosPageConstants::HILOS_I18N_LANGUAGE => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Language',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A single language: code, native name, and writing direction.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N_LANGUAGES,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Language',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_I18N_LANGUAGE_NAMES => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Language names',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'How this language is named in each of the other languages.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N_LANGUAGE,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Names',
        ],
        HilosPageConstants::HILOS_I18N_LANGUAGE_LOCALES => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Language locales',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Formats of this language, per country.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N_LANGUAGE,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Locales',
        ],
        HilosPageConstants::HILOS_I18N_COUNTRIES => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Countries',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Country catalog used for locale and formatting.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Countries',
        ],
        HilosPageConstants::HILOS_I18N_COUNTRY => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Country',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A single country: currency, default locale, and state.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N_COUNTRIES,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Country',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_I18N_COUNTRY_NAMES => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Country names',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'How this country is named in each language.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N_COUNTRY,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Names',
        ],
        HilosPageConstants::HILOS_I18N_ENTITIES => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Entities',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Translatable domain entities and their fields.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N,
        ],
        HilosPageConstants::HILOS_I18N_TRANSLATE_ENTITY => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Translate entity',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => "Per-language values for one entity's fields.",
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N_ENTITIES,
        ],
        HilosPageConstants::HILOS_I18N_UI_PAGES => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'UI pages',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Front-end pages whose strings are translated.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N,
        ],
        HilosPageConstants::HILOS_I18N_UI_PAGE => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'UI page',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A single UI page and its translatable strings.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N_UI_PAGES,
        ],
        HilosPageConstants::HILOS_I18N_TRANSLATE_UI_PAGE => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Translate UI page',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Per-language strings for one UI page.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N_UI_PAGES,
        ],
        HilosPageConstants::HILOS_I18N_TRANSLATE_UI_PAGE_ITEM => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Translate UI page item',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A single UI-page string across languages.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N_TRANSLATE_UI_PAGE,
        ],
        HilosPageConstants::HILOS_I18N_GROUPS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Groups',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'String groups shared across pages (catalogs).',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N,
        ],
        HilosPageConstants::HILOS_I18N_GROUP => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Group',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A single string group and its items.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N_GROUPS,
        ],
        HilosPageConstants::HILOS_I18N_TRANSLATE_GROUP => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Translate group',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Per-language values for one string group.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N_GROUPS,
        ],
        HilosPageConstants::HILOS_I18N_TRANSLATE_GROUP_ITEM => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Translate group item',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A single group string across languages.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N_TRANSLATE_GROUP,
        ],
        HilosPageConstants::HILOS_I18N_ACTIONS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Actions',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Action error messages exposed to users.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N,
        ],
        HilosPageConstants::HILOS_I18N_ACTION => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Action',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A single action and its error catalog.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N_ACTIONS,
        ],
        HilosPageConstants::HILOS_I18N_TRANSLATE_ACTION_ERROR => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Translate action error',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Per-language text for one action error.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N_ACTIONS,
        ],
        HilosPageConstants::HILOS_I18N_EMAILS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Emails',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Transactional email templates by language.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N,
        ],
        HilosPageConstants::HILOS_I18N_TRANSLATE_EMAIL => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Translate email',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Per-language subject and body for one email.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N_EMAILS,
        ],

        // — Product & integrations —
        HilosPageConstants::HILOS_COMMUNICATIONS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Communications',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Email, SMS, push, and chat delivery channels.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
        ],
        HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Channel',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A single communication channel and its configuration.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_COMMUNICATIONS,
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Channel',
        ],
        HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Configuration',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Configuration',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'The fields of one channel.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL,
        ],
        HilosPageConstants::HILOS_COMMUNICATIONS_DELIVERIES => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Deliveries',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Delivery log for one channel.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL,
        ],
        HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_FRAME => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Letter frame',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Letter frame',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Header, footer and styles around every letter.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL,
        ],
        HilosPageConstants::HILOS_SECURITY => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Security Center',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Sign-in methods, two-factor authentication and OAuth login providers.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
        ],
        HilosPageConstants::HILOS_SECURITY_2FA => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Two-factor',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Two-factor authentication policy and enrollment.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_SECURITY,
        ],
        HilosPageConstants::HILOS_SECURITY_STEP_UP => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Operations that ask for confirmation',
            PageCatalogConstants::CATALOG_ENTRY_LEAD =>
                'Switch confirmation on or off per operation: it is asked right before the operation runs, even on a trusted device.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_SECURITY,
        ],
        HilosPageConstants::HILOS_SECURITY_OAUTH => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'OAuth providers',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'External OAuth login providers.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_SECURITY,
        ],
        HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'OAuth provider',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A single OAuth provider configuration.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_SECURITY_OAUTH,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'OAuth provider',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
        ],
        HilosPageConstants::HILOS_SECURITY_SIGN_IN_METHODS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Sign-in methods',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Which ways in this installation offers.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_SECURITY,
        ],
        HilosPageConstants::HILOS_SECURITY_IMPERSONATION => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Impersonation',
            PageCatalogConstants::CATALOG_ENTRY_LEAD =>
                "Whether an administrator may act inside another person's account, and within which limits.",
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_SECURITY,
        ],
        HilosPageConstants::HILOS_INTEGRATIONS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Integrations',
            PageCatalogConstants::CATALOG_ENTRY_LEAD =>
                'Outside platforms the project connects to, and the keys it holds for outside services.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Integrations',
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_INTEGRATIONS_SECRETS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Service keys',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Keys the project holds for outside services.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_INTEGRATIONS,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Service keys',
        ],
        HilosPageConstants::HILOS_CONTACTS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Contacts',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'The public contacts page: blocks, contacts and their order.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Contacts',
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_BILLING => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Billing',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Payment providers, payments, and refunds.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
        ],
        HilosPageConstants::HILOS_BILLING_PROVIDER => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Provider',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A single payment provider configuration.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_BILLING,
        ],
        HilosPageConstants::HILOS_BILLING_PAYMENTS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Payments',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Payments processed by a provider.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_BILLING_PROVIDER,
        ],
        HilosPageConstants::HILOS_BILLING_REFUNDS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Refunds',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Refunds issued by a provider.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_BILLING_PROVIDER,
        ],

        // — Platform operations —
        HilosPageConstants::HILOS_SETTINGS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Settings',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Settings',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Application setting catalog: catalog defaults, overrides, and references.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_APPEARANCE => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Appearance',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Theme switching and the default theme.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
        ],
        HilosPageConstants::HILOS_DAEMON => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Daemon',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Nodes and their processes, with agent placement across them.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_DAEMON_PLACEMENT => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Agent placement',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Agent placement',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Where agent types and instances run across nodes.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DAEMON,
        ],
        HilosPageConstants::HILOS_DAEMON_NODE => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Node',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Node',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'One node: processor, memory, environment summary, and maintenance.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DAEMON,
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_DAEMON_WORKERS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Workers',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Workers of one node and the agents running on them.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DAEMON_NODE,
        ],
        HilosPageConstants::HILOS_DAEMON_AGENTS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Agents',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Agent instances on this node, their workers and sources.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DAEMON_NODE,
        ],
        HilosPageConstants::HILOS_DAEMON_CRON => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Cron',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'The node\'s schedule: daemon and agent rules, and their runs.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DAEMON_NODE,
        ],
        HilosPageConstants::HILOS_DAEMON_WEBSOCKETS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'WebSockets',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'WebSocket connections on this node.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DAEMON_NODE,
        ],
        HilosPageConstants::HILOS_DAEMON_HTTP_SERVER => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'HTTP server',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'HTTP',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Metrics of this node\'s HTTP server.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DAEMON_NODE,
        ],
        HilosPageConstants::HILOS_DAEMON_ENV => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Environment',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Environment values of one node and where they came from.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DAEMON_NODE,
        ],
        HilosPageConstants::HILOS_DAEMON_ENV_ORPHANS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Env orphans',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Lines in .env that are not declared in the catalog.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DAEMON_NODE,
        ],
        HilosPageConstants::HILOS_DAEMON_ENV_MISMATCH => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Env mismatch',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Environment keys whose values differ across the cluster.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DAEMON,
        ],
        HilosPageConstants::HILOS_LOGS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Logs',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Rotation stats, log keys, workers, and the viewer.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
        ],
        HilosPageConstants::HILOS_LOGS_KEYS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'By key',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Log volume grouped by log key.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_LOGS,
        ],
        HilosPageConstants::HILOS_LOGS_WORKERS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'By worker',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Log volume grouped by worker.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_LOGS,
        ],
        HilosPageConstants::HILOS_LOGS_ROTATIONS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Rotations',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Log rotation history and retention.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_LOGS,
        ],
        HilosPageConstants::HILOS_LOGS_SETTINGS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Settings',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Logging modes and what differs from the chosen one.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_LOGS,
        ],
        HilosPageConstants::HILOS_LOGS_VIEW => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Viewer',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Stream and filter log lines.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_LOGS,
        ],
        HilosPageConstants::HILOS_CHANGE_LOG => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Change Log',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Who changed what in the tracked tables, and through which action.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Change Log',
        ],
        HilosPageConstants::HILOS_CHANGE_LOG_FEED => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Feed',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Every action on the tracked tables, newest first.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_CHANGE_LOG,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Feed',
        ],
        HilosPageConstants::HILOS_CHANGE_LOG_TABLES => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Tracked tables',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Tracked tables',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Database tables, their journal label and column rules.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_CHANGE_LOG,
        ],
        HilosPageConstants::HILOS_CHANGE_LOG_NOISY => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Noisy columns',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Columns the journal skips because they change on their own.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_CHANGE_LOG,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Noisy columns',
        ],
        HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Archive',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Months of the journal moved out of its database, and brought back.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_CHANGE_LOG,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Archive',
        ],
        HilosPageConstants::HILOS_CHANGE_LOG_TABLE => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Tracked table',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Tracked table',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'One table: its journal label, columns and triggers.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_CHANGE_LOG_TABLES,
        ],
        HilosPageConstants::HILOS_CHANGE_LOG_TABLE_COLUMNS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Columns',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Columns',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'How each column enters the journal.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_CHANGE_LOG_TABLE,
        ],
        HilosPageConstants::HILOS_CHANGE_LOG_TABLE_TRIGGERS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Triggers',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Triggers',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Journal service triggers and the project\'s custom triggers of this table.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_CHANGE_LOG_TABLE,
        ],
        HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'History',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'History',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Change history for a single table.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_CHANGE_LOG_TABLE,
        ],
        HilosPageConstants::HILOS_BACKUP => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Backups',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Database and file backup jobs and their history.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
        ],
        HilosPageConstants::HILOS_MAINTENANCE => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Maintenance',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Node freeze under a destructive operation and manual maintenance: '
                . 'its state, the verifier circle, closing the system to visitors, and the way out of the window.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_MAINTENANCE_CIRCLE => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Circle',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Who will check the system after an operation.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_MAINTENANCE,
        ],
        HilosPageConstants::HILOS_MAINTENANCE_WORDS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Words',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'The words used to announce maintenance.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_MAINTENANCE,
        ],
        HilosPageConstants::HILOS_MAINTENANCE_NODES => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Nodes',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Maintenance reports from the cluster nodes.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_MAINTENANCE,
        ],

        HilosPageConstants::HILOS_STATUS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Status',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A public status page: service health, incidents, and planned work.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Status',
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_STATUS_WORKS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Scheduled maintenance',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Announced maintenance windows and subscriber mail handoffs.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_STATUS,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Scheduled maintenance',
        ],
        HilosPageConstants::HILOS_STATUS_COMPONENTS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Components',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Current health of the declared service components.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_STATUS,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Components',
        ],
        HilosPageConstants::HILOS_STATUS_SUBSCRIBERS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Subscribers',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Who receives email about outages.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_STATUS,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Subscribers',
        ],
        HilosPageConstants::HILOS_STATUS_HISTORY => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'History',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Completed incidents and maintenance periods.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_STATUS,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'History',
        ],

        // — Automation & intelligence —
        HilosPageConstants::HILOS_ANALYTICS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Analytics',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'What a browser session did, in order, and which sessions a person signed into.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Browser sessions',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Browser sessions seen in the selected period.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_ANALYTICS,
        ],
        HilosPageConstants::HILOS_ANALYTICS_PEOPLE => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'People',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'People who last signed into browser sessions seen in the selected period.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_ANALYTICS,
        ],
        HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Browser session',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Actions recorded in one browser session, in source-time order.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS,
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
        ],
        HilosPageConstants::HILOS_ANALYTICS_PERSON => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Person',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Browser sessions where this person signed in last. '
                . 'Other people may have performed actions in the same browser.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_ANALYTICS_PEOPLE,
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
        ],
        HilosPageConstants::HILOS_MCP_SKILLS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'MCP & Skills',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'MCP servers, skills, and their usage logs.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
        ],
        HilosPageConstants::HILOS_MCP_SKILLS_MCP => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'MCP server',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A single MCP server: tools and configuration.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_MCP_SKILLS,
        ],
        HilosPageConstants::HILOS_MCP_SKILLS_MCP_LOGS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Usage logs',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Invocation history for one MCP server.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_MCP_SKILLS_MCP,
        ],
        HilosPageConstants::HILOS_MCP_SKILLS_MCP_LOGS_VIEW => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Log entry',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A single MCP invocation in detail.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_MCP_SKILLS_MCP_LOGS,
        ],
        HilosPageConstants::HILOS_SIL => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'System Intelligence Layer',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'SIL dashboard, requests, and elevated automation.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
        ],
        HilosPageConstants::HILOS_SIL_REQUESTS => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Requests',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Queued and completed SIL requests.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_SIL,
        ],
        HilosPageConstants::HILOS_SIL_USER_HISTORY => [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'User history',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'SIL activity for a single user.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_SIL,
        ],
    ];

    /**
     * Top-level admin sections grouped for the dashboard, in display order.
     *
     * Only a top-level page appears here, and the order of the sections and of the items inside
     * them is the order they are drawn in. Project sections appear before these, never woven into
     * the framework sections.
     *
     * @var list<array{title: string, description: string, items: list<string>}> Dashboard sections in display order
     */
    public const array DASHBOARD_SECTIONS = [
        [
            PageCatalogConstants::SECTION_TITLE => 'People',
            PageCatalogConstants::SECTION_DESCRIPTION => 'Who uses the project, what they may do, and what they agreed to.',
            PageCatalogConstants::SECTION_ITEMS => [
                HilosPageConstants::HILOS_USERS,
                HilosPageConstants::HILOS_ROLES,
                HilosPageConstants::HILOS_MODERATION,
                HilosPageConstants::HILOS_LEGAL,
            ],
        ],
        [
            PageCatalogConstants::SECTION_TITLE => 'Product',
            PageCatalogConstants::SECTION_DESCRIPTION =>
                'What the project offers outward: content, search, messaging, sign-in, languages, and integrations.',
            PageCatalogConstants::SECTION_ITEMS => [
                HilosPageConstants::HILOS_COMMUNICATIONS,
                HilosPageConstants::HILOS_SECURITY,
                HilosPageConstants::HILOS_INTEGRATIONS,
                HilosPageConstants::HILOS_CONTACTS,
                HilosPageConstants::HILOS_I18N,
            ],
        ],
        [
            PageCatalogConstants::SECTION_TITLE => 'Platform',
            PageCatalogConstants::SECTION_DESCRIPTION => 'Settings, releases, files, backups, and keeping the system up.',
            PageCatalogConstants::SECTION_ITEMS => [
                HilosPageConstants::HILOS_SETTINGS,
                HilosPageConstants::HILOS_APPEARANCE,
                HilosPageConstants::HILOS_BACKUP,
                HilosPageConstants::HILOS_MAINTENANCE,
                HilosPageConstants::HILOS_STATUS,
            ],
        ],
        [
            PageCatalogConstants::SECTION_TITLE => 'Observability',
            PageCatalogConstants::SECTION_DESCRIPTION => 'What the system and its visitors are doing, now and over time.',
            PageCatalogConstants::SECTION_ITEMS => [
                HilosPageConstants::HILOS_DAEMON,
                HilosPageConstants::HILOS_LOGS,
                HilosPageConstants::HILOS_CHANGE_LOG,
                HilosPageConstants::HILOS_ANALYTICS,
            ],
        ],
        [
            PageCatalogConstants::SECTION_TITLE => 'Intelligence',
            PageCatalogConstants::SECTION_DESCRIPTION => 'AI tooling, superfans, and automation.',
            PageCatalogConstants::SECTION_ITEMS => [
                HilosPageConstants::HILOS_MCP_SKILLS,
                HilosPageConstants::HILOS_SIL,
            ],
        ],
        [
            PageCatalogConstants::SECTION_TITLE => 'Money',
            PageCatalogConstants::SECTION_DESCRIPTION => 'What people pay the project, and what its AI costs.',
            PageCatalogConstants::SECTION_ITEMS => [
                HilosPageConstants::HILOS_BILLING,
            ],
        ],
    ];
}
