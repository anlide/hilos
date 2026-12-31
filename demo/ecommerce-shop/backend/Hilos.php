<?php

declare(strict_types=1);

namespace Demo\EcommerceShop;

use Demo\EcommerceShop\Agents\CategoriesLibraryAgent;
use Demo\EcommerceShop\Agents\EcommerceShopAgent;
use Demo\EcommerceShop\Agents\GuestCartsLibraryAgent;
use Demo\EcommerceShop\Agents\Hilos\DataExportAgent;
use Demo\EcommerceShop\Agents\Hilos\DemoHilosAgent;
use Demo\EcommerceShop\Agents\Hilos\DemoHilosAnalyticsAgent;
use Demo\EcommerceShop\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\EcommerceShop\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\EcommerceShop\Agents\Hilos\DemoHilosDaemonAgent;
use Demo\EcommerceShop\Agents\Hilos\FilesLibraryAgent;
use Demo\EcommerceShop\Agents\Hilos\NotificationsLibraryAgent;
use Demo\EcommerceShop\Agents\Hilos\SessionsLibraryAgent;
use Demo\EcommerceShop\Agents\Hilos\SiteMcpAgent;
use Demo\EcommerceShop\Agents\Hilos\UserAgent;
use Demo\EcommerceShop\Agents\Hilos\UsersLibraryAgent;
use Demo\EcommerceShop\Agents\ProductAgent;
use Demo\EcommerceShop\Agents\ProductsLibraryAgent;
use Demo\EcommerceShop\Agents\StockLibraryAgent;
use Demo\EcommerceShop\Agents\VouchersLibraryAgent;
use Demo\EcommerceShop\Agents\WarehousesLibraryAgent;
use Demo\EcommerceShop\Auth\EcommerceShopAccountDataOwnerDirectory;
use Demo\EcommerceShop\Auth\EcommerceShopAuthMethodDirectory;
use Demo\EcommerceShop\Backup\BackupCatalog;
use Demo\EcommerceShop\Browser\Data\AdminProductBrowserData;
use Demo\EcommerceShop\Browser\EcommerceShopBrowserContext;
use Demo\EcommerceShop\Browser\List\AdminProductCategoriesBrowserList;
use Demo\EcommerceShop\Browser\List\AdminProductWarehousesBrowserList;
use Demo\EcommerceShop\Browser\List\MainCategoriesBrowserList;
use Demo\EcommerceShop\Browser\List\MainProductsBrowserList;
use Demo\EcommerceShop\Core\Agent\Daemon\CategoriesLibraryAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\EcommerceShopAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\GuestCartsLibraryAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\Hilos\DemoHilosAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\Hilos\DemoHilosAnalyticsAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\Hilos\DemoHilosChangeLogAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\Hilos\DemoHilosChangeLogArchiverAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\Hilos\DemoHilosDaemonAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\Hilos\FilesLibraryAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\Hilos\NotificationsLibraryAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\Hilos\SessionsLibraryAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\Hilos\SiteMcpAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\Hilos\UserAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\Hilos\UsersLibraryAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\ProductAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\ProductsLibraryAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\StockLibraryAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\VouchersLibraryAgentDaemon;
use Demo\EcommerceShop\Core\Agent\Daemon\WarehousesLibraryAgentDaemon;
use Demo\EcommerceShop\Database\Pages\PageCatalog;
use Demo\EcommerceShop\Database\EcommerceShopDbContext;
use Demo\EcommerceShop\Database\Settings\EcommerceShopSettingsCatalog;
use Demo\EcommerceShop\Environment\EcommerceShopEnvCatalog;
use Demo\EcommerceShop\Files\CatalogPictureUploadTarget;
use Demo\EcommerceShop\Fs\EcommerceShopFsContext;
use Demo\EcommerceShop\Groups\Hilos\LanguagesGroup;
use Demo\EcommerceShop\Groups\Hilos\NotificationsGroup;
use Demo\EcommerceShop\Groups\Hilos\StringsGroup;
use Demo\EcommerceShop\Legal\EcommerceShopLegalCatalog;
use Demo\EcommerceShop\Notification\EcommerceShopDeliveryChannelRegistry;
use Demo\EcommerceShop\Pages\AdminCategoriesPage;
use Demo\EcommerceShop\Pages\AdminProductPage;
use Demo\EcommerceShop\Pages\AdminProductStockPage;
use Demo\EcommerceShop\Pages\AdminProductsPage;
use Demo\EcommerceShop\Pages\AdminVouchersPage;
use Demo\EcommerceShop\Pages\AdminWarehousesPage;
use Demo\EcommerceShop\Pages\Hilos\AboutPage;
use Demo\EcommerceShop\Pages\Hilos\AppearancePage;
use Demo\EcommerceShop\Pages\Hilos\Backup\BackupPage;
use Demo\EcommerceShop\Pages\Hilos\Communications\CommunicationsChannelConfigurationPage;
use Demo\EcommerceShop\Pages\Hilos\Communications\CommunicationsChannelFramePage;
use Demo\EcommerceShop\Pages\Hilos\Communications\CommunicationsChannelPage;
use Demo\EcommerceShop\Pages\Hilos\Communications\CommunicationsDeliveriesPage;
use Demo\EcommerceShop\Pages\Hilos\Communications\CommunicationsPage;
use Demo\EcommerceShop\Pages\Hilos\Contacts\ContactsPage;
use Demo\EcommerceShop\Pages\Hilos\Integrations\IntegrationsPage;
use Demo\EcommerceShop\Pages\Hilos\Integrations\IntegrationsSecretsPage;
use Demo\EcommerceShop\Pages\Hilos\ChangeLog\ChangeLogArchivePage;
use Demo\EcommerceShop\Pages\Hilos\ChangeLog\ChangeLogDashboardPage;
use Demo\EcommerceShop\Pages\Hilos\ChangeLog\ChangeLogFeedPage;
use Demo\EcommerceShop\Pages\Hilos\ChangeLog\ChangeLogNoisyPage;
use Demo\EcommerceShop\Pages\Hilos\ChangeLog\ChangeLogTablesPage;
use Demo\EcommerceShop\Pages\Hilos\ChangeLog\ChangeLogTablePage;
use Demo\EcommerceShop\Pages\Hilos\ChangeLog\ChangeLogTableColumnsPage;
use Demo\EcommerceShop\Pages\Hilos\ChangeLog\ChangeLogTableTriggersPage;
use Demo\EcommerceShop\Pages\Hilos\ChangeLog\ChangeLogTableHistoryPage;
use Demo\EcommerceShop\Pages\Hilos\Daemon\DaemonAgentsPage;
use Demo\EcommerceShop\Pages\Hilos\Daemon\DaemonCronPage;
use Demo\EcommerceShop\Pages\Hilos\Daemon\DaemonEnvMismatchPage;
use Demo\EcommerceShop\Pages\Hilos\Daemon\DaemonEnvPage;
use Demo\EcommerceShop\Pages\Hilos\Daemon\DaemonEnvOrphansPage;
use Demo\EcommerceShop\Pages\Hilos\Daemon\DaemonHttpServerPage;
use Demo\EcommerceShop\Pages\Hilos\Daemon\DaemonPage;
use Demo\EcommerceShop\Pages\Hilos\Daemon\DaemonPlacementPage;
use Demo\EcommerceShop\Pages\Hilos\Daemon\DaemonNodePage;
use Demo\EcommerceShop\Pages\Hilos\Daemon\DaemonWebsocketsPage;
use Demo\EcommerceShop\Pages\Hilos\Daemon\DaemonWorkersPage;
use Demo\EcommerceShop\Pages\Hilos\DashboardPage;
use Demo\EcommerceShop\Pages\Hilos\AnalyticsPage;
use Demo\EcommerceShop\Pages\Hilos\Analytics\BrowserSessionPage;
use Demo\EcommerceShop\Pages\Hilos\Analytics\BrowserSessionsPage;
use Demo\EcommerceShop\Pages\Hilos\Analytics\PeoplePage;
use Demo\EcommerceShop\Pages\Hilos\Analytics\PersonPage;
use Demo\EcommerceShop\Pages\Hilos\LicensePage;
use Demo\EcommerceShop\Pages\Hilos\LicenseDependenciesPage;
use Demo\EcommerceShop\Pages\Hilos\Maintenance\MaintenanceCirclePage;
use Demo\EcommerceShop\Pages\Hilos\Maintenance\MaintenanceNodesPage;
use Demo\EcommerceShop\Pages\Hilos\Maintenance\MaintenanceWordsPage;
use Demo\EcommerceShop\Pages\Hilos\Maintenance\MaintenancePage;
use Demo\EcommerceShop\Pages\Hilos\Status\StatusPage;
use Demo\EcommerceShop\Pages\Hilos\Status\StatusComponentsPage;
use Demo\EcommerceShop\Pages\Hilos\Status\StatusSubscribersPage;
use Demo\EcommerceShop\Pages\Hilos\Status\StatusWorksPage;
use Demo\EcommerceShop\Pages\Hilos\Status\StatusHistoryPage;
use Hilos\Tables\Status\HilosStatusComponentsTable;
use Hilos\Tables\Legal\HilosTermsHistoryTable;
use Hilos\Tables\Legal\HilosPrivacyHistoryTable;
use Hilos\Tables\Status\HilosStatusSubscribersTable;
use Hilos\Tables\Status\HilosStatusWorksTable;
use Hilos\Tables\Status\HilosStatusHistoryTable;
use Demo\EcommerceShop\Pages\Hilos\PrivacyPage;
use Demo\EcommerceShop\Pages\Hilos\PrivacyHistoryPage;
use Demo\EcommerceShop\Pages\Hilos\PublicContactsPage;
use Demo\EcommerceShop\Pages\Hilos\ProfileDataPage;
use Demo\EcommerceShop\Pages\Hilos\ProfileNotificationsPage;
use Demo\EcommerceShop\Pages\Hilos\ProfilePage;
use Demo\EcommerceShop\Pages\Hilos\SettingsPage;
use Demo\EcommerceShop\Pages\Hilos\I18nPage;
use Demo\EcommerceShop\Pages\Hilos\I18n\Lists\LanguagesListPage;
use Demo\EcommerceShop\Pages\Hilos\I18n\Details\CountryDetailPage;
use Demo\EcommerceShop\Pages\Hilos\I18n\Details\CountryNamesPage;
use Demo\EcommerceShop\Pages\Hilos\I18n\Details\LanguageDetailPage;
use Demo\EcommerceShop\Pages\Hilos\I18n\Details\LanguageLocalesPage;
use Demo\EcommerceShop\Pages\Hilos\I18n\Details\LanguageNamesPage;
use Demo\EcommerceShop\Pages\Hilos\I18n\Lists\CountriesListPage;
use Demo\EcommerceShop\Pages\Hilos\TermsPage;
use Demo\EcommerceShop\Pages\Hilos\TermsHistoryPage;
use Demo\EcommerceShop\Pages\Hilos\Users\UserPage;
use Demo\EcommerceShop\Pages\Hilos\Users\UsersPage;
use Demo\EcommerceShop\Pages\CartPage;
use Demo\EcommerceShop\Pages\CategoryPage;
use Demo\EcommerceShop\Pages\CheckoutPage;
use Demo\EcommerceShop\Pages\MainPage;
use Demo\EcommerceShop\Pages\ProductPage;
use Demo\EcommerceShop\Runtime\View\Context\EcommerceShopRtContext;
use Demo\EcommerceShop\ShopFront\ShopCheckAvailability;
use Demo\EcommerceShop\ShopFront\ShopMcpClusterObservation;
use Demo\EcommerceShop\ShopFront\ShopOpenProduct;
use Demo\EcommerceShop\Tables\Category\CategoriesTable;
use Demo\EcommerceShop\Tables\EcommerceShopTableContext;
use Demo\EcommerceShop\Tables\HilosUser\HilosUsersTable;
use Demo\EcommerceShop\Tables\Product\CategoryProductsTable;
use Demo\EcommerceShop\Tables\Product\ProductsTable;
use Demo\EcommerceShop\Tables\ProductStock\ProductStockTable;
use Demo\EcommerceShop\Tables\Voucher\VouchersTable;
use Demo\EcommerceShop\Tables\Warehouse\WarehousesTable;
use Hilos\Auth\Throttle\Agent\AuthThrottleAgent;
use Hilos\Auth\Throttle\Agent\AuthThrottleAgentDaemon;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\BackupAgentDaemon;
use Hilos\Cluster\Probe\ClaimerProbeAgent;
use Hilos\Cluster\Probe\ClusterProbe;
use Hilos\Cluster\Probe\FleetProbeAgent;
use Hilos\Constants\HilosAgentType;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\DaemonCollectorAgentDaemon;
use Hilos\Core\Agent\Daemon\DaemonNodeAgentDaemon;
use Hilos\Core\Agent\Hilos\DaemonCollectorAgent;
use Hilos\Core\Agent\Hilos\DaemonNodeAgent;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalAgent;
use Hilos\Core\Analytics\AnalyticsJournalAgentDaemon;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\AnalyticsVisitsAgentDaemon;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Analytics\AnalyticsWriterAgentDaemon;
use Hilos\Core\Feature\Exception\IncompleteFeatureActivationException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\TruthSource\SharedOwnersKey;
use Hilos\DataExport\DataExportAgentDaemon;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseGuarantee;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\Library\SettingsLibraryAgentDaemon;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Environment\EnvAccessor;
use Hilos\Files\Image\ImageFit;
use Hilos\Files\Image\ImageFormat;
use Hilos\Files\Image\ImagesAgent;
use Hilos\Files\Image\ImagesAgentDaemon;
use Hilos\Files\Image\ImageVariant;
use Hilos\Files\Upload\UploadsAgent;
use Hilos\Files\Upload\UploadsAgentDaemon;
use Hilos\Fs\Context\FsContext;
use Hilos\I18n\Browser\CountryCardBrowserData;
use Hilos\I18n\Browser\LanguageCardBrowserData;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\Library\I18nLibraryAgentDaemon;
use Hilos\Hilos as HilosFacade;
use Hilos\Legal\Exception\LegalException;
use Hilos\Mail\Delivery\MailDeliveryChannelAgent;
use Hilos\Mail\Delivery\MailDeliveryChannelAgentDaemon;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationKey;
use Hilos\Mcp\McpParameterType;
use Hilos\Runtime\State\Item\HilosProbeFleetStatus;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Tables\Analytics\HilosAnalyticsActionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionListTable;
use Hilos\Tables\Analytics\HilosAnalyticsPeopleTable;
use Hilos\Tables\Appearance\HilosAppearanceSettingsTable;
use Hilos\Tables\Communications\HilosCommunicationsChannelFieldsTable;
use Hilos\Tables\Communications\HilosCommunicationsChannelsTable;
use Hilos\Tables\Communications\HilosNotificationDeliveriesTable;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;
use Hilos\Tables\Daemon\HilosDaemonAgentsTable;
use Hilos\Tables\Daemon\HilosDaemonCronTable;
use Hilos\Tables\Daemon\HilosDaemonEnvMismatchTable;
use Hilos\Tables\Daemon\HilosDaemonEnvKeysTable;
use Hilos\Tables\Daemon\HilosDaemonEnvOrphansTable;
use Hilos\Tables\Daemon\HilosDaemonHttpRoutesTable;
use Hilos\Tables\Daemon\HilosDaemonPlacementTable;
use Hilos\Tables\Daemon\HilosDaemonWorkersTable;
use Hilos\Tables\I18n\HilosI18nCountriesTable;
use Hilos\Tables\I18n\HilosI18nCountryNamesTable;
use Hilos\Tables\I18n\HilosI18nLanguageLocalesTable;
use Hilos\Tables\I18n\HilosI18nLanguageNamesTable;
use Hilos\Tables\I18n\HilosI18nLanguagesTable;
use Hilos\Tables\Backup\HilosBackupHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableTriggersTable;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTable;
use Hilos\Tables\ChangeLog\HilosChangeLogNoisyColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTablesTable;
use Hilos\Tables\ProtectedMode\HilosVerifierCircleTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceNodesTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceWordsTable;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Tables\Users\HilosUserDetailBrowserTable;
use Hilos\Core\Agent\Daemon\StatusAgentDaemon;
use Hilos\Status\StatusAgent;
use Hilos\Pages\Contacts\HilosAdminContactsBrowserList;
use Hilos\Pages\Contacts\HilosContactBlocksBrowserList;
use Hilos\Pages\Contacts\HilosPublicContactsBrowserList;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;

/**
 * Hilos - Main app facade for data access.
 *
 * The smallest complete shape of a project: sign-in by password, an empty home, the admin
 * dashboard and the four public footer pages. Five admin sections are activated so far -
 * Maintenance, the verifier circle a freeze lets through, Backup, the database archives,
 * Settings, the three example keys, and Users, the people and a person's card (renaming,
 * takeover, rights; no account merge) - and the others arrive with the leaves that bring them.
 *
 * Notifications are switched on with them: the bell in the header and delivery by email (the
 * email channel, set up under Communications).
 *
 * Its cluster stand (docker/docker-compose.cluster.yml) runs the framework's fleet, claimer and
 * ballast probes.
 *
 * Usage:
 * - Hilos::$env[EnvConstants::HTTP_STATUS_HOST]->string()
 * - Hilos::$db->users
 * - Hilos::$rt->connections
 *
 * @property-read EcommerceShopDbContext $db Database context (narrows parent's DbContext for IDE)
 * @property-read EnvAccessor $env Environment accessor (narrows parent's EnvAccessor for IDE)
 * @property-read SettingsAccessor $setting Settings accessor (narrows parent's SettingsAccessor for IDE)
 * @property-read EcommerceShopRtContext $rt Runtime context (narrows parent's RtContext for IDE)
 * @property-read EcommerceShopTableContext $table Table context (narrows parent's TableContext for IDE)
 * @property-read EcommerceShopBrowserContext $browser Browser context (narrows parent's BrowserContext for IDE)
 */
final class Hilos extends HilosFacade
{
    protected const string ENV_CATALOG = EcommerceShopEnvCatalog::class;

    protected const string AUTH_METHOD_DIRECTORY = EcommerceShopAuthMethodDirectory::class;

    protected const string ACCOUNT_DATA_OWNER_DIRECTORY = EcommerceShopAccountDataOwnerDirectory::class;

    protected const ?string LEGAL_CATALOG = EcommerceShopLegalCatalog::class;

    protected const ?string BACKUP_CATALOG = BackupCatalog::class;

    protected const string PAGE_CATALOG = PageCatalog::class;

    protected const string SETTINGS_CATALOG = EcommerceShopSettingsCatalog::class;

    protected const string NOTIFICATION_CHANNEL_REGISTRY = EcommerceShopDeliveryChannelRegistry::class;

    protected const array FEATURES = [
        HilosFeature::ANALYTICS,
        HilosFeature::AUTH,
        HilosFeature::AUTH_THROTTLE,
        HilosFeature::BACKUP,
        HilosFeature::CHANGE_LOG,
        HilosFeature::DAEMON,
        HilosFeature::STATUS,
        HilosFeature::SETTINGS,
        HilosFeature::I18N,
        HilosFeature::HILOS_USERS,
        HilosFeature::NOTIFICATIONS,
        HilosFeature::NOTIFICATION_DELIVERY,
        HilosFeature::FILES,
        HilosFeature::UPLOADS,
        HilosFeature::IMAGES,
        HilosFeature::CONTACTS,
    ];

    protected const array MCP_OPERATIONS = [
        [
            McpOperationKey::NAME => ShopOpenProduct::NAME,
            McpOperationKey::TITLE => 'Open a product',
            McpOperationKey::DESCRIPTION => 'Open a product by shop URL or /product/{slug}. '
                . 'Returns name, kind, price in UAH kopecks (100 per hryvnia), description and current URL.',
            McpOperationKey::ADDRESS => McpAddress::SITE->value,
            McpOperationKey::ACCESS => McpAccess::GUEST->value,
            McpOperationKey::LEVEL => McpLevel::READ->value,
            McpOperationKey::PARAMETERS => [
                [
                    McpOperationKey::NAME => ShopOpenProduct::URL,
                    McpOperationKey::TYPE => McpParameterType::STRING->value,
                    McpOperationKey::REQUIRED => true,
                ],
            ],
            McpOperationKey::DIRECT => true,
            McpOperationKey::AGENT_TYPE => ProductsLibraryAgent::AGENT_TYPE,
            McpOperationKey::WIDGETS => [],
        ],
        [
            McpOperationKey::NAME => ShopCheckAvailability::NAME,
            McpOperationKey::TITLE => 'Check availability',
            McpOperationKey::DESCRIPTION => 'Check current stock (остаток) by shop URL or /product/{slug}. '
                . 'Returns total units for stock items or availability for a unique piece.',
            McpOperationKey::ADDRESS => McpAddress::SITE->value,
            McpOperationKey::ACCESS => McpAccess::GUEST->value,
            McpOperationKey::LEVEL => McpLevel::READ->value,
            McpOperationKey::PARAMETERS => [
                [
                    McpOperationKey::NAME => ShopCheckAvailability::URL,
                    McpOperationKey::TYPE => McpParameterType::STRING->value,
                    McpOperationKey::REQUIRED => true,
                ],
            ],
            McpOperationKey::DIRECT => false,
            McpOperationKey::AGENT_TYPE => ProductsLibraryAgent::AGENT_TYPE,
            McpOperationKey::WIDGETS => [],
        ],
    ];

    /** A picture of a category or a product - the shop's one kind of upload (HIL-2155). */
    public const array UPLOAD_TARGETS = [
        CatalogPictureUploadTarget::NAME => CatalogPictureUploadTarget::class,
    ];

    /** Four 4:3 copies of a catalog picture, each twice the widest frame it fills on a screen. */
    public const array IMAGE_VARIANTS = [
        CatalogPictureUploadTarget::VARIANT_XS => [
            ImageVariant::WIDTH => 72,
            ImageVariant::HEIGHT => 54,
            ImageVariant::FIT => ImageFit::COVER,
            ImageVariant::FORMAT => ImageFormat::WEBP,
        ],
        CatalogPictureUploadTarget::VARIANT_SM => [
            ImageVariant::WIDTH => 128,
            ImageVariant::HEIGHT => 96,
            ImageVariant::FIT => ImageFit::COVER,
            ImageVariant::FORMAT => ImageFormat::WEBP,
        ],
        CatalogPictureUploadTarget::VARIANT_TILE => [
            ImageVariant::WIDTH => 840,
            ImageVariant::HEIGHT => 630,
            ImageVariant::FIT => ImageFit::COVER,
            ImageVariant::FORMAT => ImageFormat::WEBP,
        ],
        CatalogPictureUploadTarget::VARIANT_LG => [
            ImageVariant::WIDTH => 1200,
            ImageVariant::HEIGHT => 900,
            ImageVariant::FIT => ImageFit::COVER,
            ImageVariant::FORMAT => ImageFormat::WEBP,
        ],
    ];

    protected const array DATABASE_GUARANTEES = [
        DatabaseGuarantee::ONE_LOGICAL_DATABASE,
        DatabaseGuarantee::READ_AFTER_WRITE,
    ];

    public const array PAGES = [
        MainPage::PAGE => MainPage::class,
        CategoryPage::PAGE => CategoryPage::class,
        ProductPage::PAGE => ProductPage::class,
        CartPage::PAGE => CartPage::class,
        CheckoutPage::PAGE => CheckoutPage::class,
        DashboardPage::PAGE => DashboardPage::class,
        AnalyticsPage::PAGE => AnalyticsPage::class,
        BrowserSessionsPage::PAGE => BrowserSessionsPage::class,
        BrowserSessionPage::PAGE => BrowserSessionPage::class,
        PeoplePage::PAGE => PeoplePage::class,
        PersonPage::PAGE => PersonPage::class,
        BackupPage::PAGE => BackupPage::class,
        ChangeLogDashboardPage::PAGE => ChangeLogDashboardPage::class,
        ChangeLogFeedPage::PAGE => ChangeLogFeedPage::class,
        ChangeLogNoisyPage::PAGE => ChangeLogNoisyPage::class,
        ChangeLogArchivePage::PAGE => ChangeLogArchivePage::class,
        ChangeLogTablesPage::PAGE => ChangeLogTablesPage::class,
        ChangeLogTablePage::PAGE => ChangeLogTablePage::class,
        ChangeLogTableColumnsPage::PAGE => ChangeLogTableColumnsPage::class,
        ChangeLogTableTriggersPage::PAGE => ChangeLogTableTriggersPage::class,
        ChangeLogTableHistoryPage::PAGE => ChangeLogTableHistoryPage::class,
        MaintenancePage::PAGE => MaintenancePage::class,
        MaintenanceCirclePage::PAGE => MaintenanceCirclePage::class,
        MaintenanceNodesPage::PAGE => MaintenanceNodesPage::class,
        MaintenanceWordsPage::PAGE => MaintenanceWordsPage::class,
        DaemonPage::PAGE => DaemonPage::class,
        DaemonPlacementPage::PAGE => DaemonPlacementPage::class,
        DaemonNodePage::PAGE => DaemonNodePage::class,
        DaemonWorkersPage::PAGE => DaemonWorkersPage::class,
        DaemonAgentsPage::PAGE => DaemonAgentsPage::class,
        DaemonCronPage::PAGE => DaemonCronPage::class,
        DaemonWebsocketsPage::PAGE => DaemonWebsocketsPage::class,
        DaemonHttpServerPage::PAGE => DaemonHttpServerPage::class,
        DaemonEnvPage::PAGE => DaemonEnvPage::class,
        DaemonEnvOrphansPage::PAGE => DaemonEnvOrphansPage::class,
        DaemonEnvMismatchPage::PAGE => DaemonEnvMismatchPage::class,
        SettingsPage::PAGE => SettingsPage::class,
        AppearancePage::PAGE => AppearancePage::class,
        CommunicationsPage::PAGE => CommunicationsPage::class,
        CommunicationsChannelPage::PAGE => CommunicationsChannelPage::class,
        CommunicationsChannelConfigurationPage::PAGE => CommunicationsChannelConfigurationPage::class,
        CommunicationsChannelFramePage::PAGE => CommunicationsChannelFramePage::class,
        CommunicationsDeliveriesPage::PAGE => CommunicationsDeliveriesPage::class,
        IntegrationsPage::PAGE => IntegrationsPage::class,
        IntegrationsSecretsPage::PAGE => IntegrationsSecretsPage::class,
        ContactsPage::PAGE => ContactsPage::class,
        ProfileNotificationsPage::PAGE => ProfileNotificationsPage::class,
        ProfilePage::PAGE => ProfilePage::class,
        ProfileDataPage::PAGE => ProfileDataPage::class,
        I18nPage::PAGE => I18nPage::class,
        LanguagesListPage::PAGE => LanguagesListPage::class,
        CountriesListPage::PAGE => CountriesListPage::class,
        LanguageDetailPage::PAGE => LanguageDetailPage::class,
        LanguageNamesPage::PAGE => LanguageNamesPage::class,
        LanguageLocalesPage::PAGE => LanguageLocalesPage::class,
        CountryDetailPage::PAGE => CountryDetailPage::class,
        CountryNamesPage::PAGE => CountryNamesPage::class,
        UsersPage::PAGE => UsersPage::class,
        UserPage::PAGE => UserPage::class,
        AdminWarehousesPage::PAGE => AdminWarehousesPage::class,
        AdminCategoriesPage::PAGE => AdminCategoriesPage::class,
        AdminProductsPage::PAGE => AdminProductsPage::class,
        AdminProductPage::PAGE => AdminProductPage::class,
        AdminProductStockPage::PAGE => AdminProductStockPage::class,
        AdminVouchersPage::PAGE => AdminVouchersPage::class,
        AboutPage::PAGE => AboutPage::class,
        PublicContactsPage::PAGE => PublicContactsPage::class,
        TermsPage::PAGE => TermsPage::class,
        PrivacyPage::PAGE => PrivacyPage::class,
        TermsHistoryPage::PAGE => TermsHistoryPage::class,
        PrivacyHistoryPage::PAGE => PrivacyHistoryPage::class,
        LicensePage::PAGE => LicensePage::class,
        LicenseDependenciesPage::PAGE => LicenseDependenciesPage::class,
        StatusPage::PAGE => StatusPage::class,
        StatusComponentsPage::PAGE => StatusComponentsPage::class,
        StatusSubscribersPage::PAGE => StatusSubscribersPage::class,
        StatusWorksPage::PAGE => StatusWorksPage::class,
        StatusHistoryPage::PAGE => StatusHistoryPage::class,
    ];

    public const array GROUPS = [
        NotificationsGroup::GROUP => NotificationsGroup::class,
        LanguagesGroup::GROUP => LanguagesGroup::class,
        StringsGroup::GROUP => StringsGroup::class,
    ];

    public const array AGENTS = [
        EcommerceShopAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => EcommerceShopAgent::class,
            AgentRegistryKey::DAEMON => EcommerceShopAgentDaemon::class,
        ],
        WarehousesLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => WarehousesLibraryAgent::class,
            AgentRegistryKey::DAEMON => WarehousesLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        CategoriesLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => CategoriesLibraryAgent::class,
            AgentRegistryKey::DAEMON => CategoriesLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        ProductsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ProductsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ProductsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        StockLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => StockLibraryAgent::class,
            AgentRegistryKey::DAEMON => StockLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        GuestCartsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => GuestCartsLibraryAgent::class,
            AgentRegistryKey::DAEMON => GuestCartsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        VouchersLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => VouchersLibraryAgent::class,
            AgentRegistryKey::DAEMON => VouchersLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        ProductAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ProductAgent::class,
            AgentRegistryKey::DAEMON => ProductAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
            AgentRegistryKey::IDLE_TIMEOUT => AgentRegistry::DEFAULT_IDLE_TIMEOUT_SEC,
        ],
        DemoHilosAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosAgentDaemon::class,
        ],
        DemoHilosAnalyticsAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosAnalyticsAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosAnalyticsAgentDaemon::class,
        ],
        DemoHilosChangeLogAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosChangeLogAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosChangeLogAgentDaemon::class,
        ],
        DemoHilosChangeLogArchiverAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosChangeLogArchiverAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosChangeLogArchiverAgentDaemon::class,
        ],
        AnalyticsJournalAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => AnalyticsJournalAgent::class,
            AgentRegistryKey::DAEMON => AnalyticsJournalAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
        ],
        AnalyticsWriterAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => AnalyticsWriterAgent::class,
            AgentRegistryKey::DAEMON => AnalyticsWriterAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        AnalyticsVisitsAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => AnalyticsVisitsAgent::class,
            AgentRegistryKey::DAEMON => AnalyticsVisitsAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::CLUSTER,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        DemoHilosDaemonAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosDaemonAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosDaemonAgentDaemon::class,
        ],
        DataExportAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DataExportAgent::class,
            AgentRegistryKey::DAEMON => DataExportAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        HilosAgentType::HILOS_SITE_MCP => [
            AgentRegistryKey::WORKER => SiteMcpAgent::class,
            AgentRegistryKey::DAEMON => SiteMcpAgentDaemon::class,
        ],
        SessionsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => SessionsLibraryAgent::class,
            AgentRegistryKey::DAEMON => SessionsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        UserAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => UserAgent::class,
            AgentRegistryKey::DAEMON => UserAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
            AgentRegistryKey::IDLE_TIMEOUT => AgentRegistry::DEFAULT_IDLE_TIMEOUT_SEC,
        ],
        UsersLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => UsersLibraryAgent::class,
            AgentRegistryKey::DAEMON => UsersLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        NotificationsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => NotificationsLibraryAgent::class,
            AgentRegistryKey::DAEMON => NotificationsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        SettingsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => SettingsLibraryAgent::class,
            AgentRegistryKey::DAEMON => SettingsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        I18nLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => I18nLibraryAgent::class,
            AgentRegistryKey::DAEMON => I18nLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        ContactsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        FilesLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => FilesLibraryAgent::class,
            AgentRegistryKey::DAEMON => FilesLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        UploadsAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => UploadsAgent::class,
            AgentRegistryKey::DAEMON => UploadsAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        ImagesAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ImagesAgent::class,
            AgentRegistryKey::DAEMON => ImagesAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        MailDeliveryChannelAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => MailDeliveryChannelAgent::class,
            AgentRegistryKey::DAEMON => MailDeliveryChannelAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        AuthThrottleAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => AuthThrottleAgent::class,
            AgentRegistryKey::DAEMON => AuthThrottleAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        BackupAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => BackupAgent::class,
            AgentRegistryKey::DAEMON => BackupAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        DaemonNodeAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DaemonNodeAgent::class,
            AgentRegistryKey::DAEMON => DaemonNodeAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
        ],
        DaemonCollectorAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DaemonCollectorAgent::class,
            AgentRegistryKey::DAEMON => DaemonCollectorAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        StatusAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => StatusAgent::class,
            AgentRegistryKey::DAEMON => StatusAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::CLUSTER,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        // The probes of this demo's cluster stand - scenarios 3, 4, 9, 12, 14, 16 and 19 read the
        // fleet, 37 asks for more of it than the slaves have slots for, 14 stages a second owner of
        // its collection with the claimer, 18 and 43 ask for the ballast, 63 lays the ballast and the
        // pinned probe over the slaves and takes them back. A probe starts only on a clustered node
        // of a non-production environment, so this demo on one node, on its Playwright stand and in
        // production carries the rows and runs none of them
        // (docs/agents/testing/cluster-stands.md, "The cluster stands").
        HilosAgentType::HILOS_PROBE_FLEET => ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_FLEET],
        HilosAgentType::HILOS_PROBE_CLAIMER => ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_CLAIMER],
        HilosAgentType::HILOS_PROBE_BALLAST => ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_BALLAST],
        HilosAgentType::HILOS_PROBE_PINNED => ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_PINNED],
    ];

    /**
     * The one runtime collection this demo lets two owners hold - on purpose.
     *
     * A receipt, not a permission: the claimer holds the whole status collection while every fleet
     * member holds its own row, and that is the split scenario 14 of its cluster stand exists to
     * exercise. Startup would refuse the pair without this row.
     */
    public const array SHARED_RT_OWNERS = [
        HilosProbeFleetStatus::RT_COLLECTION => [
            SharedOwnersKey::OWNERS => [ClaimerProbeAgent::class, FleetProbeAgent::class],
            SharedOwnersKey::DEBT => 'intentional: the cluster stand stages this split in scenario 14 to exercise the runtime two-owner guard',
        ],
    ];

    public const array TABLES = [
        EcommerceShopTableContext::hilosTermsHistory => HilosTermsHistoryTable::class,
        EcommerceShopTableContext::hilosPrivacyHistory => HilosPrivacyHistoryTable::class,
        EcommerceShopTableContext::hilosChangeLogFeed => HilosChangeLogFeedTable::class,
        EcommerceShopTableContext::hilosChangeLogHistory => HilosChangeLogHistoryTable::class,
        EcommerceShopTableContext::hilosChangeLogTableColumns => HilosChangeLogTableColumnsTable::class,
        EcommerceShopTableContext::hilosChangeLogTableTriggers => HilosChangeLogTableTriggersTable::class,
        EcommerceShopTableContext::hilosChangeLogBatches => HilosChangeLogBatchesTable::class,
        EcommerceShopTableContext::hilosChangeLogNoisyColumns => HilosChangeLogNoisyColumnsTable::class,
        EcommerceShopTableContext::hilosChangeLogTables => HilosChangeLogTablesTable::class,
        EcommerceShopTableContext::hilosBackups => HilosBackupHistoryTable::class,
        EcommerceShopTableContext::hilosVerifierCircle => HilosVerifierCircleTable::class,
        EcommerceShopTableContext::hilosMaintenanceNodes => HilosMaintenanceNodesTable::class,
        EcommerceShopTableContext::hilosMaintenanceWords => HilosMaintenanceWordsTable::class,
        EcommerceShopTableContext::settings => HilosSettingsTable::class,
        EcommerceShopTableContext::hilosAppearanceSettings => HilosAppearanceSettingsTable::class,
        EcommerceShopTableContext::hilosUsers => HilosUsersTable::class,
        EcommerceShopTableContext::warehouses => WarehousesTable::class,
        EcommerceShopTableContext::vouchers => VouchersTable::class,
        EcommerceShopTableContext::categories => CategoriesTable::class,
        EcommerceShopTableContext::products => ProductsTable::class,
        EcommerceShopTableContext::categoryProducts => CategoryProductsTable::class,
        EcommerceShopTableContext::productStock => ProductStockTable::class,
        EcommerceShopTableContext::hilosI18nLanguageNames => HilosI18nLanguageNamesTable::class,
        EcommerceShopTableContext::hilosI18nCountryNames => HilosI18nCountryNamesTable::class,
        EcommerceShopTableContext::hilosI18nLanguageLocales => HilosI18nLanguageLocalesTable::class,
        EcommerceShopTableContext::hilosI18nLanguages => HilosI18nLanguagesTable::class,
        EcommerceShopTableContext::hilosI18nCountries => HilosI18nCountriesTable::class,
        EcommerceShopTableContext::hilosAnalyticsActions => HilosAnalyticsActionsTable::class,
        EcommerceShopTableContext::hilosAnalyticsBrowserSessions => HilosAnalyticsBrowserSessionsTable::class,
        EcommerceShopTableContext::hilosAnalyticsBrowserSessionList => HilosAnalyticsBrowserSessionListTable::class,
        EcommerceShopTableContext::hilosAnalyticsPeople => HilosAnalyticsPeopleTable::class,
        EcommerceShopTableContext::hilosDaemonCron => HilosDaemonCronTable::class,
        EcommerceShopTableContext::hilosDaemonWorkers => HilosDaemonWorkersTable::class,
        EcommerceShopTableContext::hilosDaemonEnvKeys => HilosDaemonEnvKeysTable::class,
        EcommerceShopTableContext::hilosDaemonEnvOrphans => HilosDaemonEnvOrphansTable::class,
        EcommerceShopTableContext::hilosDaemonAgents => HilosDaemonAgentsTable::class,
        EcommerceShopTableContext::hilosDaemonEnvMismatch => HilosDaemonEnvMismatchTable::class,
        EcommerceShopTableContext::hilosDaemonHttpRoutes => HilosDaemonHttpRoutesTable::class,
        EcommerceShopTableContext::hilosDaemonPlacement => HilosDaemonPlacementTable::class,
        EcommerceShopTableContext::hilosCommunicationsChannels => HilosCommunicationsChannelsTable::class,
        EcommerceShopTableContext::hilosCommunicationsChannelFields => HilosCommunicationsChannelFieldsTable::class,
        EcommerceShopTableContext::hilosNotificationDeliveries => HilosNotificationDeliveriesTable::class,
        EcommerceShopTableContext::hilosIntegrationsServiceKeys => HilosIntegrationsServiceKeysTable::class,
        HilosStatusComponentsTable::TABLE => HilosStatusComponentsTable::class,
        HilosStatusSubscribersTable::TABLE => HilosStatusSubscribersTable::class,
        HilosStatusWorksTable::TABLE => HilosStatusWorksTable::class,
        HilosStatusHistoryTable::TABLE => HilosStatusHistoryTable::class,
    ];

    public const array BROWSER_DATA = [
        LanguageCardBrowserData::DATA => LanguageCardBrowserData::class,
        CountryCardBrowserData::DATA => CountryCardBrowserData::class,
        AdminProductBrowserData::DATA => AdminProductBrowserData::class,
    ];

    public const array BROWSER_LISTS = [
        MainCategoriesBrowserList::LIST => MainCategoriesBrowserList::class,
        MainProductsBrowserList::LIST => MainProductsBrowserList::class,
        HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::class,
        HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::class,
        HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::class,
        HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::class,
        AdminProductCategoriesBrowserList::LIST => AdminProductCategoriesBrowserList::class,
        AdminProductWarehousesBrowserList::LIST => AdminProductWarehousesBrowserList::class,
    ];

    public const array BROWSER_TABLES = [
        HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::class,
    ];

    public const array PAGE_LISTS = [
        MainPage::PAGE => [
            MainCategoriesBrowserList::LIST => [],
            MainProductsBrowserList::LIST => [],
        ],
        AdminProductsPage::PAGE => [
            AdminProductCategoriesBrowserList::LIST => [],
        ],
        AdminProductPage::PAGE => [
            AdminProductCategoriesBrowserList::LIST => [],
            AdminProductWarehousesBrowserList::LIST => [],
        ],
        ProfilePage::PAGE => [
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
        ],
        ProfileNotificationsPage::PAGE => [
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
        ],
        ProfileDataPage::PAGE => [
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
        ],
        PublicContactsPage::PAGE => [
            HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::BINDING,
        ],
        ContactsPage::PAGE => [
            HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::BINDING,
            HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::BINDING,
        ],
    ];

    public const array PAGE_DATA = [
        LanguageDetailPage::PAGE => [
            LanguageCardBrowserData::DATA => LanguageCardBrowserData::BINDING,
        ],
        LanguageNamesPage::PAGE => [
            LanguageCardBrowserData::DATA => LanguageCardBrowserData::BINDING,
        ],
        LanguageLocalesPage::PAGE => [
            LanguageCardBrowserData::DATA => LanguageCardBrowserData::BINDING,
        ],
        CountryDetailPage::PAGE => [
            CountryCardBrowserData::DATA => CountryCardBrowserData::BINDING,
        ],
        CountryNamesPage::PAGE => [
            CountryCardBrowserData::DATA => CountryCardBrowserData::BINDING,
        ],
        AdminProductPage::PAGE => [
            AdminProductBrowserData::DATA => AdminProductBrowserData::BINDING,
        ],
        AdminProductStockPage::PAGE => [
            AdminProductBrowserData::DATA => AdminProductBrowserData::BINDING,
        ],
    ];

    public const array PAGE_TABLES = [
        CategoryPage::PAGE => [
            EcommerceShopTableContext::categoryProducts => [],
        ],
        TermsHistoryPage::PAGE => [
            EcommerceShopTableContext::hilosTermsHistory => [],
        ],
        PrivacyHistoryPage::PAGE => [
            EcommerceShopTableContext::hilosPrivacyHistory => [],
        ],
        BrowserSessionPage::PAGE => [
            EcommerceShopTableContext::hilosAnalyticsActions => [],
        ],
        PeoplePage::PAGE => [
            EcommerceShopTableContext::hilosAnalyticsPeople => [],
        ],
        PersonPage::PAGE => [
            EcommerceShopTableContext::hilosAnalyticsBrowserSessions => [],
        ],
        BrowserSessionsPage::PAGE => [
            EcommerceShopTableContext::hilosAnalyticsBrowserSessionList => [],
        ],
        ChangeLogFeedPage::PAGE => [
            EcommerceShopTableContext::hilosChangeLogFeed => [],
        ],
        ChangeLogTablesPage::PAGE => [
            EcommerceShopTableContext::hilosChangeLogTables => [],
        ],
        ChangeLogNoisyPage::PAGE => [
            EcommerceShopTableContext::hilosChangeLogNoisyColumns => [],
        ],
        ChangeLogArchivePage::PAGE => [
            EcommerceShopTableContext::hilosChangeLogBatches => [],
        ],
        ChangeLogTableHistoryPage::PAGE => [
            EcommerceShopTableContext::hilosChangeLogHistory => [],
        ],
        ChangeLogTableColumnsPage::PAGE => [
            EcommerceShopTableContext::hilosChangeLogTableColumns => [],
        ],
        ChangeLogTableTriggersPage::PAGE => [
            EcommerceShopTableContext::hilosChangeLogTableTriggers => [],
        ],
        BackupPage::PAGE => [
            EcommerceShopTableContext::hilosBackups => [],
        ],
        MaintenanceCirclePage::PAGE => [
            EcommerceShopTableContext::hilosVerifierCircle => [],
        ],
        MaintenanceWordsPage::PAGE => [
            EcommerceShopTableContext::hilosMaintenanceWords => [],
        ],
        MaintenanceNodesPage::PAGE => [
            EcommerceShopTableContext::hilosMaintenanceNodes => [],
        ],
        SettingsPage::PAGE => [
            EcommerceShopTableContext::settings => [],
        ],
        AppearancePage::PAGE => [
            EcommerceShopTableContext::hilosAppearanceSettings => [],
        ],
        UsersPage::PAGE => [
            EcommerceShopTableContext::hilosUsers => [],
        ],
        UserPage::PAGE => [
            HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::BINDING,
        ],
        AdminWarehousesPage::PAGE => [
            EcommerceShopTableContext::warehouses => [],
        ],
        AdminCategoriesPage::PAGE => [
            EcommerceShopTableContext::categories => [],
        ],
        AdminProductsPage::PAGE => [
            EcommerceShopTableContext::products => [],
        ],
        AdminProductStockPage::PAGE => [
            EcommerceShopTableContext::productStock => [],
        ],
        AdminVouchersPage::PAGE => [
            EcommerceShopTableContext::vouchers => [],
        ],
        LanguagesListPage::PAGE => [
            EcommerceShopTableContext::hilosI18nLanguages => [],
        ],
        CountriesListPage::PAGE => [
            EcommerceShopTableContext::hilosI18nCountries => [],
        ],
        LanguageNamesPage::PAGE => [
            EcommerceShopTableContext::hilosI18nLanguageNames => [],
        ],
        LanguageLocalesPage::PAGE => [
            EcommerceShopTableContext::hilosI18nLanguageLocales => [],
        ],
        CountryNamesPage::PAGE => [
            EcommerceShopTableContext::hilosI18nCountryNames => [],
        ],
        DaemonCronPage::PAGE => [
            EcommerceShopTableContext::hilosDaemonCron => [],
        ],
        DaemonWorkersPage::PAGE => [
            EcommerceShopTableContext::hilosDaemonWorkers => [],
        ],
        DaemonEnvPage::PAGE => [
            EcommerceShopTableContext::hilosDaemonEnvKeys => [],
        ],
        DaemonEnvOrphansPage::PAGE => [
            EcommerceShopTableContext::hilosDaemonEnvOrphans => [],
        ],
        DaemonPlacementPage::PAGE => [
            EcommerceShopTableContext::hilosDaemonPlacement => [],
        ],
        DaemonAgentsPage::PAGE => [
            EcommerceShopTableContext::hilosDaemonAgents => [],
        ],
        DaemonEnvMismatchPage::PAGE => [
            EcommerceShopTableContext::hilosDaemonEnvMismatch => [],
        ],
        DaemonHttpServerPage::PAGE => [
            EcommerceShopTableContext::hilosDaemonHttpRoutes => [],
        ],
        CommunicationsPage::PAGE => [
            EcommerceShopTableContext::hilosCommunicationsChannels => [],
        ],
        CommunicationsChannelConfigurationPage::PAGE => [
            EcommerceShopTableContext::hilosCommunicationsChannelFields => [],
        ],
        CommunicationsDeliveriesPage::PAGE => [
            EcommerceShopTableContext::hilosNotificationDeliveries => [],
        ],
        IntegrationsSecretsPage::PAGE => [
            EcommerceShopTableContext::hilosIntegrationsServiceKeys => [],
        ],
        StatusComponentsPage::PAGE => [HilosStatusComponentsTable::TABLE => []],
        StatusSubscribersPage::PAGE => [HilosStatusSubscribersTable::TABLE => []],
        StatusWorksPage::PAGE => [HilosStatusWorksTable::TABLE => []],
        StatusHistoryPage::PAGE => [HilosStatusHistoryTable::TABLE => []],
    ];

    /**
     * Adds the shop's MCP observation to the default collector on a cluster stand.
     *
     * @param ?AnalyticsCollector $analyticsCollector Explicit collector to install unchanged
     * @throws IncompleteFeatureActivationException When ANALYTICS is absent or its Privacy declaration is missing
     * @throws LegalException When the legal catalog or a declared text file is faulty
     */
    public static function initAnalytics(?AnalyticsCollector $analyticsCollector = null): void
    {
        if ($analyticsCollector === null && ClusterProbe::mayRunHere()) {
            $analyticsCollector = new AnalyticsCollector(onMcpCall: ShopMcpClusterObservation::record(...));
        }

        parent::initAnalytics($analyticsCollector);
    }

    /**
     * Creates the ecommerce-shop database context.
     *
     * @return EcommerceShopDbContext E-commerce shop database context
     */
    protected static function createDb(): HilosDbContext
    {
        return new EcommerceShopDbContext();
    }

    /**
     * Creates the ecommerce-shop runtime context.
     *
     * @return ?EcommerceShopRtContext E-commerce shop runtime context
     */
    protected static function createRuntime(): ?RtContext
    {
        return new EcommerceShopRtContext();
    }

    /**
     * Creates the ecommerce-shop table context.
     *
     * @return ?EcommerceShopTableContext E-commerce shop table context
     */
    protected static function createTable(): ?TableContext
    {
        return new EcommerceShopTableContext();
    }

    /**
     * Creates the ecommerce-shop browser-facing context.
     *
     * @return ?EcommerceShopBrowserContext E-commerce shop browser context
     */
    protected static function createBrowser(): ?BrowserContext
    {
        return new EcommerceShopBrowserContext();
    }

    /**
     * @return ?EcommerceShopFsContext Project filesystem bindings
     */
    protected static function createFs(): ?FsContext
    {
        return new EcommerceShopFsContext();
    }
}
