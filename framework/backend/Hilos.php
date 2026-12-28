<?php

declare(strict_types=1);

namespace Hilos;

use Hilos\Auth\AccessLog\AccessLogPolicy;
use Hilos\Auth\AccountOperation\AccountDataOwnerDirectory;
use Hilos\Auth\AuthMethodKey;
use Hilos\Auth\CodeChannel\CodeChannelRegistry;
use Hilos\Auth\Library\Command\AbstractLibraryCommands;
use Hilos\Auth\Method\AuthMethodDirectory;
use Hilos\Auth\Method\AuthMethodGate;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Auth\StepUp\StepUpOperationDirectory;
use Hilos\Cluster\ClusterContext;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsSettingChangeSubscriber;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\CLI\CliApplication;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\CLI\Commands\UserTestSeedCommand;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Feature\DeferredFeatureRequirementsValidator;
use Hilos\Core\Feature\Exception\FeatureRuntimeOverwrittenException;
use Hilos\Core\Feature\Exception\IncompleteFeatureActivationException;
use Hilos\Core\Feature\FeatureActivationValidator;
use Hilos\Core\Feature\FeatureDefinition;
use Hilos\Core\Feature\FeatureRegistry;
use Hilos\Core\Feature\FeatureRequirements;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Group\AbstractGroup;
use Hilos\Core\Group\GroupNameMatch;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\Config\PageAgentIndexRoute;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\OutboundRtSyncSubscriber;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\Topology\Exception\InvalidTopologyException;
use Hilos\Core\Topology\AgentActionRouteRegistry;
use Hilos\Core\Topology\AgentCommandRouteRegistry;
use Hilos\Core\Topology\AgentHttpRouteRegistry;
use Hilos\Core\Topology\AgentSignalRouteRegistry;
use Hilos\Core\Topology\PageAgentIndexRouteRegistry;
use Hilos\Core\Topology\PageSignalRouteRegistry;
use Hilos\Core\Topology\TopologyValidator;
use Hilos\Core\TruthSource\DbWriterTransitionCatalog;
use Hilos\Core\TruthSource\DbWriterTransitionState;
use Hilos\Core\TruthSource\SharedOwnersKey;
use Hilos\Core\TruthSource\TruthSourceOperations;
use Hilos\Core\TruthSource\TruthSourceOwner;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseGuarantee;
use Hilos\Database\DatabaseGuaranteeStartupGuard;
use Hilos\Database\Exception\NamedDatabaseException;
use Hilos\Database\Migration\FrameworkMigrationStartupGuard;
use Hilos\Database\Pages\PageCatalogProviderInterface;
use Hilos\Database\Pages\PageCatalogResolver;
use Hilos\Database\Pages\PageCatalogStub;
use Hilos\Database\Settings\Preset\SettingPresetChangeSubscriber;
use Hilos\Legal\Exception\LegalException;
use Hilos\Legal\LegalCatalogResolver;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalAcceptanceChangeSubscriber;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogStub;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Legal\LegalCatalogProviderInterface;
use Hilos\Legal\StandardSetCatalog;
use Hilos\Log\LogWriteLevelSubscriber;
use Hilos\LLM\Routing\LlmProfileCatalogStub;
use Hilos\LLM\Routing\LlmProfileOverrideSource;
use Hilos\LLM\Routing\LlmRouter;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Files\HilosFiles;
use Hilos\Files\Image\ImageFit;
use Hilos\Files\Image\ImageFormat;
use Hilos\Files\Image\ImageVariant;
use Hilos\Files\Storage\FilesStorageInterface;
use Hilos\Files\Storage\LocalFilesStorage;
use Hilos\Files\Upload\AbstractUploadTarget;
use Hilos\Files\Upload\ProfilePhotoUploadTarget;
use Hilos\Fs\Context\FsContext;
use Hilos\I18n\AvailableLanguagesAudience;
use Hilos\I18n\Exception\TranslationCatalogException;
use Hilos\I18n\Exception\TranslationDeclarationException;
use Hilos\I18n\TabLanguageReassessment;
use Hilos\I18n\Translation\HilosTranslationCatalog;
use Hilos\I18n\Translation\TranslationCatalog;
use Hilos\I18n\Translation\TranslationDeclarationPath;
use Hilos\I18n\Translation\TranslationSource;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalogStub;
use Hilos\Mail\HilosMailer;
use Hilos\Mcp\Exception\McpDeclarationException;
use Hilos\Mcp\McpOperationCatalog;
use Hilos\Mcp\McpServiceOperations;
use Hilos\Moderation\ModerationKind;
use Hilos\Moderation\ModerationKindDirectory;
use Hilos\Status\Exception\StatusComponentDeclarationException;
use Hilos\Status\StatusComponentCatalog;
use Hilos\Sms\HilosSmsSender;
use Hilos\Notification\Delivery\DeliveryChannelRegistry;
use Hilos\Notification\HilosNotifier;
use Hilos\Notification\NotificationTypeRegistry;
use Hilos\Pages\Communications\CommunicationsChannelSummaryAudience;
use Hilos\ProtectedMode\ProtectedModeStubConstants;
use Hilos\ProtectedMode\ProtectedModeStubCopy;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\Exception\Rt\StateCollectionNotFoundException;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Users\AccountErasureProgressChangeSubscriber;
use Hilos\Users\AccountMergeProgressChangeSubscriber;
use Hilos\Users\AccountStandingChangeSubscriber;
use Hilos\Users\AdminAudience;
use Hilos\Users\Agent\UserProfileMemoryChangeSubscriber;

/**
 * Main framework facade providing global access to core layer singletons.
 *
 * Application classes should extend this class and expose:
 * - Hilos::$db         — database layer
 * - Hilos::$env        — catalog-backed environment variables
 * - Hilos::$setting    — catalog-backed setting values
 * - Hilos::$rt         — runtime layer
 * - Hilos::$table      — table layer
 * - Hilos::$browser    — browser-facing state layer
 * - Hilos::$fs         — filesystem layer
 * - Hilos::$sr         — signal router
 * - Hilos::$ac         — analytics collector
 * - Hilos::$cluster    — cluster mode and local node identity
 * - Hilos::$notify     — durable notification emit seam
 * - Hilos::$files      — files registry door
 */
abstract class Hilos implements TruthSourceOwner
{
    /** @var class-string<CatalogProviderInterface> Environment catalog provider class. */
    protected const string ENV_CATALOG = EnvCatalogStub::class;

    /** @var class-string<CatalogProviderInterface> Settings catalog provider class. */
    protected const string SETTINGS_CATALOG = SettingsCatalogStub::class;

    /** @var class-string<DbWriterTransitionCatalog> Closed DB transitions consumed by startup validation. */
    protected const string DB_WRITER_TRANSITION_CATALOG = DbWriterTransitionCatalog::class;

    /**
     * Page catalog provider class: the project's own admin page identity.
     *
     * The framework's own admin pages are carried by the framework catalog and need no
     * declaration; the stub adds nothing, so a project that owns no admin pages leaves this
     * alone.
     *
     * @var class-string<PageCatalogProviderInterface>
     */
    protected const string PAGE_CATALOG = PageCatalogStub::class;

    /** @var class-string<CatalogProviderInterface> LLM profile catalog provider class; the router folds it over the built-in profiles. */
    protected const string LLM_PROFILE_CATALOG = LlmProfileCatalogStub::class;

    /** @var class-string<CatalogProviderInterface> Service key catalog provider class (HIL-2440). */
    protected const string SERVICE_KEY_CATALOG = ServiceKeyCatalogStub::class;

    /**
     * Optional runtime override source of the project's own LLM profiles (e.g. admin settings).
     *
     * The built-in profiles take the framework settings whether or not a project sets this:
     * the router applies its own override after this one.
     *
     * @var ?class-string<LlmProfileOverrideSource>
     */
    protected const ?string LLM_PROFILE_OVERRIDE = null;

    /**
     * Optional backup catalog provider class (schedule and reference registry).
     *
     * A project opts into the backup subsystem by pointing this at its own
     * catalog; the framework provides no default. Null leaves backup unconfigured.
     *
     * @var ?class-string<CatalogProviderInterface>
     */
    protected const ?string BACKUP_CATALOG = null;

    /**
     * Optional legal catalog provider class: the revisions of the project's legal documents.
     *
     * The framework carries the standard sets and never invents a revision on a project's behalf,
     * since publishing one is the project's deploy and an acceptance record names it. Null means
     * the installation publishes no legal documents, which is legitimate for one with no public
     * registration.
     *
     * @var ?class-string<LegalCatalogProviderInterface>
     */
    protected const ?string LEGAL_CATALOG = null;

    /**
     * Optional translation catalog provider class: the project's own interface texts.
     *
     * Read only in a project that declares {@see HilosFeature::I18N}. The framework ships its
     * texts in {@see HilosTranslationCatalog}, so null means the project adds none of its own.
     *
     * @var ?class-string<CatalogProviderInterface>
     */
    protected const ?string TRANSLATION_CATALOG = null;

    /**
     * Delivery-channel registry class (HIL-196).
     *
     * The dispatcher folded into {@see HilosNotifier::emit()} reads the enabled
     * delivery channels through this class. The framework default is the empty base,
     * so no channel delivers until a project points this at its own subclass; the
     * project adds channels by overriding the registry's channel map.
     *
     * @var class-string<DeliveryChannelRegistry>
     */
    protected const string NOTIFICATION_CHANNEL_REGISTRY = DeliveryChannelRegistry::class;

    /**
     * Code-channel registry class (HIL-492).
     *
     * The channels a one-time login code may be sent over. The framework default is
     * the empty base, so a project that points this nowhere offers no phone codes at
     * all; a project points it at its own subclass and the auth surface draws whatever
     * it registered, in registry order.
     *
     * Deliberately separate from {@see NOTIFICATION_CHANNEL_REGISTRY}: a notification
     * channel addresses a recipient by user id and honors their stored preferences,
     * while a login code goes to a stranger addressed by the number they just typed.
     *
     * @var class-string<CodeChannelRegistry>
     */
    protected const string CODE_CHANNEL_REGISTRY = CodeChannelRegistry::class;

    /**
     * Sign-in method directory class (HIL-427).
     *
     * The methods a project has wired a handler behind, in the order of its sign-in
     * buttons. The framework default is the empty base, so a project that points this
     * nowhere offers no way in; a project points it at its own subclass, and an
     * administrator narrows what it declared from the admin, never widens it.
     *
     * @var class-string<AuthMethodDirectory>
     */
    protected const string AUTH_METHOD_DIRECTORY = AuthMethodDirectory::class;

    /**
     * Step-up operation directory class (HIL-495).
     *
     * The framework default declares its three account operations. A project points this
     * at its own subclass to append protected operations without editing the framework;
     * an administrator may narrow the resulting list, never widen it.
     *
     * @var class-string<StepUpOperationDirectory>
     */
    protected const string STEP_UP_OPERATION_DIRECTORY = StepUpOperationDirectory::class;

    /**
     * Moderation kind directory class (HIL-1623).
     *
     * The framework default declares a person's display name and profile photo. A project points
     * this at its own subclass to append the kinds it checks; the declaration is metadata, read
     * whether or not the project takes moderation.
     *
     * @var class-string<ModerationKindDirectory>
     */
    protected const string MODERATION_KIND_DIRECTORY = ModerationKindDirectory::class;

    /**
     * Account data owner directory class (HIL-1948).
     *
     * The framework default declares nothing. A project points this at its own subclass to name
     * the owners of its collections and the collections the account erasure leaves alone; the
     * declaration is metadata, read from constants alone.
     *
     * @var class-string<AccountDataOwnerDirectory>
     */
    protected const string ACCOUNT_DATA_OWNER_DIRECTORY = AccountDataOwnerDirectory::class;

    /**
     * OAuth provider directory class (HIL-286).
     *
     * The providers a project offers sign-in with, and the recipe and env variables
     * behind each. The framework default is the empty base, so a project that points
     * this nowhere has no provider on its sign-in screen and none in its admin; a
     * project points it at its own subclass and both surfaces draw whatever it
     * declared, in directory order.
     *
     * @var class-string<OAuthProviderDirectory>
     */
    protected const string OAUTH_PROVIDER_DIRECTORY = OAuthProviderDirectory::class;

    /**
     * Notification-type registry class (HIL-485).
     *
     * The dispatcher reads whether a notification type is mandatory (bypasses
     * per-user channel preferences) through this class. The framework default is the
     * empty base, treating every type as non-mandatory; a project points this at its
     * own subclass to declare mandatory types.
     *
     * @var class-string<NotificationTypeRegistry>
     */
    protected const string NOTIFICATION_TYPE_REGISTRY = NotificationTypeRegistry::class;

    /**
     * Admin audience class (HIL-279).
     *
     * Framework code that must notify the administrators from outside a browser request
     * reads them through this class. The framework default answers from its own person
     * table - the unblocked `hilos_user` rows that say admin - so a project declares nothing
     * to be heard; it points this at its own subclass only to narrow that circle further.
     *
     * @var class-string<AdminAudience>
     */
    protected const string ADMIN_AUDIENCE = AdminAudience::class;

    /**
     * Words protected mode is announced with while it holds the node (HIL-268).
     *
     * Two audiences, and an entry words both: the locked-out browser standing on the maintenance
     * surface reads {@see ProtectedModeStubConstants::TITLE} and
     * {@see ProtectedModeStubConstants::MESSAGE}, and the admitted one - the operator who started
     * the operation, the verifier let in by a pass - reads
     * {@see ProtectedModeStubConstants::BANNER_MESSAGE} off the banner it carries over the running
     * application (HIL-736). The two are worded apart rather than shared because one sentence is
     * told to somebody who is shut out and the other to somebody who is inside.
     *
     * Keyed by the operation name recorded on the freeze row, plus a
     * {@see ProtectedModeStubConstants::DEFAULT_OPERATION} entry used by any operation that
     * registered none of its own. The framework ships the default; a project overrides the
     * constant WHOLESALE to speak in its own voice - the entries are not merged with the
     * framework's, so an override that drops the default key would leave every unregistered
     * operation without words. That is refused at startup by {@see TopologyValidator}, together
     * with an entry that is not an array, misses any copy field, or carries a field beyond
     * them (HIL-555); until then this paragraph was the only thing standing between an override
     * and a wordless maintenance screen. Unlike {@see NOTIFICATION_CHANNEL_REGISTRY} and
     * {@see BACKUP_CATALOG}, which name a class, this constant carries the content itself:
     * the copy is one sentence per operation and has nowhere else to live.
     *
     * Manual maintenance has its own entry: the default promises a brief interruption and an
     * automatic return, while a manual window ends only when a person opens it. A project that
     * replaces the registry must provide this entry too, or startup refuses its topology.
     *
     * Deliberately not a settings row: the database is exactly what a restore is rewriting,
     * so copy read from it during the mode is unreliable by construction.
     *
     * @var array<string, array{title: string, message: string, bannerMessage: string}>
     */
    protected const array PROTECTED_MODE_STUB = [
        ProtectedModeStubConstants::DEFAULT_OPERATION => [
            ProtectedModeStubConstants::TITLE => 'Maintenance in progress',
            ProtectedModeStubConstants::MESSAGE => 'The application is briefly unavailable while'
                . ' a maintenance operation finishes. It will come back on its own.',
            ProtectedModeStubConstants::BANNER_MESSAGE => 'Maintenance has finished and is being'
                . ' verified. The system is still closed to everyone else.',
        ],
        StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE => [
            ProtectedModeStubConstants::TITLE => 'Closed for maintenance',
            ProtectedModeStubConstants::MESSAGE => 'The application is closed for maintenance. Please check back later.',
            ProtectedModeStubConstants::BANNER_MESSAGE => 'Manual maintenance is on: the system is closed to visitors.'
                . ' Turn it off in the Maintenance section.',
        ],
    ];

    /**
     * Framework features this project is built with.
     *
     * The single statement of activation: a feature is on because it is listed here, and off
     * because it is not. The default is empty - a project takes nothing it did not ask for.
     * What each declared feature obliges the project to register is checked at startup, so
     * the list cannot drift away from the registries that carry it.
     *
     * This is not the deployment switch. FEATURES says the feature is built into the project;
     * env values such as BACKUP_ENABLED say whether it is turned on at this installation.
     *
     * @var list<HilosFeature>
     */
    protected const array FEATURES = [];

    /** @var array<string, array{name: string, description: ?string, agentType: string}> Ordered permanent Status components */
    protected const array STATUS_COMPONENTS = [];

    /** @var list<array<string, mixed>> This project's Site MCP operation declarations in order */
    protected const array MCP_OPERATIONS = [];

    /**
     * What this project promises about its database, so that every node may rely on it (HIL-1206).
     *
     * A statement about the project, not about one installation of it: both promises are owed by
     * every project, a single node included. The first holds a cluster together - its nodes share
     * rows through the database rather than over the wire - and the second is needed even on one
     * node, whose processes read back what the others wrote. The default is empty on purpose, and
     * a daemon refuses to start until both are listed ({@see DatabaseGuaranteeStartupGuard}): the
     * framework cannot tell a topology that keeps them from one that does not, so the project
     * says so. What keeps each promise on each topology is in docs/agents/app-topology.md.
     *
     * @var list<DatabaseGuarantee>
     */
    protected const array DATABASE_GUARANTEES = [];

    /** Page classes keyed by page name. */
    public const array PAGES = [];

    /**
     * Agent runtime bindings keyed by agent type.
     *
     * Each entry declares worker and daemon classes via AgentRegistryKey.
     */
    public const array AGENTS = [];

    /**
     * Outstanding implementing leaves selecting an exact closed DB writer state per collection.
     *
     * Lists are dense, unique, sorted and nonempty. Startup compares every changing and creator
     * claim, including widths and operations, with the selected state from the transition provider.
     * A completed separation removes its row; arbitrary owner pairs and the RT owners/debt form are refused.
     *
     * @var array<string, list<string>>
     */
    public const array SHARED_DB_OWNERS = [];

    /**
     * Runtime collections whose complete owners still overlap, keyed by collection.
     *
     * Each receipt names the colliding classes and their separation debt through SharedOwnersKey.
     * RT retains the complete-operation comparison, independently of the stricter DB writer states.
     *
     * @var array<string, array{owners: list<class-string>, debt: string}>
     */
    public const array SHARED_RT_OWNERS = [];

    /** Group classes keyed by group name. */
    public const array GROUPS = [];

    /** Registered table definition classes keyed by table name. */
    public const array TABLES = [];

    /** Browser table source config classes keyed by table key. */
    public const array BROWSER_TABLES = [];

    /** Browser list source config classes keyed by list key. */
    public const array BROWSER_LISTS = [];

    /** Browser data source config classes keyed by data key. */
    public const array BROWSER_DATA = [];

    /**
     * Upload targets keyed by the name a client declares in hilos_upload_init (HIL-135).
     *
     * Declared only together with {@see HilosFeature::UPLOADS}; each class extends
     * {@see AbstractUploadTarget}.
     *
     * @var array<string, class-string<AbstractUploadTarget>>
     */
    public const array UPLOAD_TARGETS = [];

    /**
     * Named image copies: width, height, fit and optional format (WEBP by default).
     * Names starting with hilos_ are reserved for framework features; declare together with IMAGES.
     *
     * @var array<string, array<string, mixed>> Image variant declaration boundary
     */
    public const array IMAGE_VARIANTS = [];

    /** Page table bindings keyed by page name, then table name. */
    public const array PAGE_TABLES = [];

    /** Page list bindings keyed by page name, then list key. */
    public const array PAGE_LISTS = [];

    /** Page data bindings keyed by page name, then data key. */
    public const array PAGE_DATA = [];

    /** Conventional name of the project-level persistent-data directory. */
    public const string DATA_DIR = 'data';

    /**
     * Concrete project facade class captured at init.
     *
     * Bare `Hilos::` accessor calls made from framework code lose late static
     * binding to the project subclass, so `static::` there reads base constants
     * instead of the project override. Accessors that must resolve
     * project-overridden topology constants read {@see appClass()} instead.
     *
     * Captured by {@see initEnv()}, which every process spine runs before anything else.
     *
     * @var class-string<Hilos> Concrete project facade class, or the base when uninitialized
     */
    private static string $appClass = self::class;

    /**
     * Assembled interface texts, kept per facade class.
     *
     * They follow from declarations in code alone, so the answer holds for the whole life of the process
     * and has no writer to hear from: that is why it stands here and not in {@see Hilos::$rt}. Keyed
     * by the facade because topology validation asks for a named one, which need not be the running one.
     *
     * @var array<class-string<Hilos>, TranslationCatalog> Catalogs of the facades that declare the feature
     */
    private static array $translationCatalogs = [];

    /** @var ?EnvAccessor Catalog-backed environment accessor */
    public static ?EnvAccessor $env = null;

    /** @var ?HilosDbContext Database layer singleton */
    public static ?HilosDbContext $db = null;

    /** @var ?SettingsAccessor Catalog-backed settings accessor */
    public static ?SettingsAccessor $setting = null;

    /** @var ?LlmRouter Catalog-backed LLM profile router */
    public static ?LlmRouter $llm = null;

    /** @var ?RtContext Runtime layer singleton */
    public static ?RtContext $rt = null;

    /** @var ?TableContext Table layer singleton */
    public static ?TableContext $table = null;

    /** @var ?BrowserContext Browser-facing state layer singleton */
    public static ?BrowserContext $browser = null;

    /** @var ?FsContext Filesystem layer singleton */
    public static ?FsContext $fs = null;

    /** @var ?SignalRouter Signal router singleton */
    public static ?SignalRouter $sr = null;

    /** @var ?AnalyticsCollector Analytics collector singleton */
    public static ?AnalyticsCollector $ac = null;

    /** @var ?ClusterContext Cluster mode and local node identity singleton */
    public static ?ClusterContext $cluster = null;

    /** @var ?HilosNotifier Durable notification emit seam singleton */
    public static ?HilosNotifier $notify = null;

    /** @var ?HilosFiles Files registry door singleton */
    public static ?HilosFiles $files = null;

    /** @var ?HilosMailer Mail send seam singleton */
    public static ?HilosMailer $mail = null;

    /** @var ?HilosSmsSender SMS send seam singleton */
    public static ?HilosSmsSender $sms = null;

    /**
     * Upload targets declared by the project and enabled framework features.
     *
     * @return array<string, class-string<AbstractUploadTarget>> Targets keyed by client name
     */
    public static function uploadTargets(): array
    {
        return static::UPLOAD_TARGETS + (
            in_array(HilosFeature::PROFILE_PHOTO, static::FEATURES, true)
                ? [ProfilePhotoUploadTarget::NAME => ProfilePhotoUploadTarget::class]
                : []
        );
    }

    /**
     * Image variants declared by the project and enabled framework features.
     *
     * @return array<string, array<string, mixed>> Variant declarations keyed by name
     */
    public static function imageVariants(): array
    {
        return static::IMAGE_VARIANTS + (
            in_array(HilosFeature::PROFILE_PHOTO, static::FEATURES, true)
                ? [ProfilePhotoUploadTarget::VARIANT => [
                    ImageVariant::WIDTH => 256,
                    ImageVariant::HEIGHT => 256,
                    ImageVariant::FIT => ImageFit::COVER,
                    ImageVariant::FORMAT => ImageFormat::WEBP,
                ]]
                : []
        );
    }

    /**
     * Returns the project's backup catalog provider class, or null when backup is unconfigured.
     *
     * The backup subsystem reads the reference-object registry, the schedule and the PII
     * registry through this class; the facade only exposes which catalog to read, leaving
     * catalog interpretation to the backup layer's own registries.
     *
     * Resolved through {@see appClass()}, not `static::`: every caller is framework code
     * writing a bare `Hilos::getBackupCatalogClass()`, which binds `static` to this base
     * class and reads its own null - so the answer was null however a project declared
     * itself (HIL-275).
     *
     * @return ?class-string<CatalogProviderInterface> Backup catalog provider class
     */
    public static function getBackupCatalogClass(): ?string
    {
        return static::appClass()::BACKUP_CATALOG;
    }

    /**
     * Returns the project's page catalog provider class.
     *
     * The framework half of the admin catalog is a constant nobody declares, so this names only
     * the project's own entries; {@see PageCatalogResolver} merges the two.
     *
     * Resolved through {@see appClass()} for the same reason as {@see getBackupCatalogClass()}:
     * every caller is framework code writing a bare `Hilos::getPageCatalogClass()`, which binds
     * `static` to this base class and would read the stub however a project declared itself.
     *
     * @return class-string<PageCatalogProviderInterface> Page catalog provider class
     */
    public static function getPageCatalogClass(): string
    {
        return static::appClass()::PAGE_CATALOG;
    }

    /**
     * Returns the project's legal catalog provider class, or null when it publishes no legal documents.
     *
     * The framework half - the standard sets - is a catalog nobody declares, so this names only the
     * project's revisions; {@see LegalCatalogResolver} composes the two. Resolved through
     * {@see appClass()} for the same reason as {@see getBackupCatalogClass()}.
     *
     * @return ?class-string<LegalCatalogProviderInterface> Legal catalog provider class
     */
    public static function legalCatalogClass(): ?string
    {
        return static::appClass()::LEGAL_CATALOG;
    }

    /**
     * Creates a fixture user with the given display name and returns its id, or null
     * when the project does not support seeding users.
     *
     * Minimal seam for the test-only {@see UserTestSeedCommand}:
     * the user table is still project-owned, so the framework cannot create a user row
     * itself. The base returns null — a project that never wired the seam (a demo with
     * no user table) cannot be seeded, and the command reports that instead of failing.
     * A project overrides this to register its users collection as a truth source and
     * create the row. Kept deliberately narrow (one display name in, an id out) so it
     * dissolves in a single line once the user table moves into the framework, rather
     * than growing into an API. Resolve through {@see appClass()} so a bare `Hilos::`
     * call-site reaches the project override.
     *
     * @param string $displayName Display name for the seeded user
     * @return ?int Created user id, or null when the project does not support fixture users
     * @throws HilosException Whatever the project's seeding of the user row raises
     */
    public static function createFixtureUser(string $displayName): ?int
    {
        return null;
    }

    /**
     * Operations the claims of the application class carry.
     *
     * The kind of a bootstrap claimant: a row it seeded is a row it may edit and take away
     * again, so the answer is every operation there is. The application class owns a collection
     * whose name only the project knows ({@see self::OWNS_DB}) - the users table a fixture
     * writes into is the standing example - and the runner of a test-only command lays that
     * claim down for the length of its body.
     *
     * @return TruthSourceOperations Operations every claim of the application class gets
     */
    public static function defaultTruthSourceOperations(): TruthSourceOperations
    {
        return TruthSourceOperations::all();
    }

    /**
     * Returns the concrete project facade class captured at init.
     *
     * Framework code reaches project-overridden topology constants through this
     * class rather than `static::`, which bare `Hilos::` call-sites bind to the
     * base facade instead of the project subclass.
     *
     * @return class-string<Hilos> Concrete project facade class, or the base when uninitialized
     */
    public static function appClass(): string
    {
        return static::$appClass;
    }

    /**
     * Returns the project's delivery-channel registry class (HIL-196).
     *
     * @return class-string<DeliveryChannelRegistry> Delivery-channel registry class
     */
    public static function notificationChannelRegistryClass(): string
    {
        return static::appClass()::NOTIFICATION_CHANNEL_REGISTRY;
    }

    /**
     * Returns the project's OAuth provider directory class (HIL-286).
     *
     * @return class-string<OAuthProviderDirectory> OAuth provider directory class
     */
    public static function oauthProviderDirectoryClass(): string
    {
        return static::appClass()::OAUTH_PROVIDER_DIRECTORY;
    }

    /**
     * @return class-string<CatalogProviderInterface> Active project's service key catalog provider
     */
    public static function serviceKeyCatalogClass(): string
    {
        return static::appClass()::SERVICE_KEY_CATALOG;
    }

    /**
     * Returns the project's sign-in method directory class (HIL-427).
     *
     * @return class-string<AuthMethodDirectory> Sign-in method directory class
     */
    public static function authMethodDirectoryClass(): string
    {
        return static::appClass()::AUTH_METHOD_DIRECTORY;
    }

    /**
     * Returns the project's step-up operation directory class (HIL-495).
     *
     * @return class-string<StepUpOperationDirectory> Step-up operation directory class
     */
    public static function stepUpOperationDirectoryClass(): string
    {
        return static::appClass()::STEP_UP_OPERATION_DIRECTORY;
    }

    /**
     * Returns the project's moderation kind directory class (HIL-1623).
     *
     * @return class-string<ModerationKindDirectory> Moderation kind directory class
     */
    public static function moderationKindDirectoryClass(): string
    {
        return static::appClass()::MODERATION_KIND_DIRECTORY;
    }

    /**
     * Returns the project's account data owner directory class (HIL-1948).
     *
     * Resolved through {@see appClass()} for the same reason as {@see getBackupCatalogClass()}:
     * every caller is framework code writing a bare `Hilos::accountDataOwnerDirectoryClass()`.
     *
     * @return class-string<AccountDataOwnerDirectory> Account data owner directory class
     */
    public static function accountDataOwnerDirectoryClass(): string
    {
        return static::appClass()::ACCOUNT_DATA_OWNER_DIRECTORY;
    }

    /**
     * Returns the project's moderation kinds keyed by kind key, in administration order (HIL-1623).
     *
     * Read afresh on every call from constants alone: no database, no runtime, nothing kept. The
     * profile photo kind is in the set only while the project takes profile photos; a key the set
     * does not hold is the caller's to refuse by its own contract.
     *
     * @return array<string, ModerationKind> Moderation kinds keyed by kind key
     * @throws InvalidArgumentException When the project's directory is malformed, repeats a key, uses the
     *     framework's key prefix for its own kind, or drops or changes a framework kind
     */
    public static function moderationKinds(): array
    {
        return static::moderationKindDirectoryClass()::all(static::hasFeature(HilosFeature::PROFILE_PHOTO));
    }

    /**
     * Returns the project's code-channel registry class (HIL-492).
     *
     * @return class-string<CodeChannelRegistry> Code-channel registry class
     */
    public static function codeChannelRegistryClass(): string
    {
        return static::appClass()::CODE_CHANNEL_REGISTRY;
    }

    /**
     * Returns the project's notification-type registry class (HIL-485).
     *
     * @return class-string<NotificationTypeRegistry> Notification-type registry class
     */
    public static function notificationTypeRegistryClass(): string
    {
        return static::appClass()::NOTIFICATION_TYPE_REGISTRY;
    }

    /**
     * Returns the project's admin audience class (HIL-279).
     *
     * @return class-string<AdminAudience> Admin audience class
     */
    public static function adminAudienceClass(): string
    {
        return static::appClass()::ADMIN_AUDIENCE;
    }

    /**
     * Returns the project's protected-mode stub registry (HIL-268).
     *
     * The facade only hands over the entries; picking one for the running operation and falling
     * back to the default is {@see ProtectedModeStubCopy}'s job, the same split
     * {@see getBackupCatalogClass()} makes between naming a catalog and reading it.
     *
     * @return array<string, array{title: string, message: string, bannerMessage: string}> Stub copy keyed by operation
     */
    public static function protectedModeStubRegistry(): array
    {
        return static::appClass()::PROTECTED_MODE_STUB;
    }

    /**
     * Returns the framework features this project declared.
     *
     * @return list<HilosFeature> Declared features, empty when the project takes none
     */
    public static function features(): array
    {
        return static::featuresOf(static::appClass());
    }

    /**
     * Tells whether the project declared a feature.
     *
     * The one way to ask whether a feature is on. Nothing else answers that question: an
     * artifact that happens to exist - a mounted runtime row, a registered page, a non-null
     * catalog constant - says only that the project registered it, which is exactly the
     * inference this registry replaced.
     *
     * No framework gate reads it yet: the four that were to be converted turned out to belong
     * to node freeze, which is unconditional and stays outside the registry (HIL-537 owns its
     * activation contract). It is a static on the facade because the gates that will read it -
     * the daemon manager, the socket client, the browser context - live where there is nothing
     * to inject into, and it is answered from constants alone, so it also holds before any
     * layer exists.
     *
     * Resolved through {@see appClass()} for the usual reason: a bare `Hilos::hasFeature()`
     * call from framework code binds `static::` to this base class, which declares no
     * features at all, and every such gate would answer no.
     *
     * @param HilosFeature $feature Feature to ask about
     * @return bool True when the project declared the feature
     */
    public static function hasFeature(HilosFeature $feature): bool
    {
        return in_array($feature, static::featuresOf(static::appClass()), true);
    }

    /**
     * Reads the feature declaration of a facade class that is not the running one.
     *
     * The activation validators need exactly this: they judge a facade class before it is the
     * running facade, and the declaration is a protected constant on purpose - a statement the
     * project makes to the framework, not API for callers (HIL-513). From outside the class
     * nothing answers it, so the read lives here, inside the scope that owns the constant,
     * and FEATURES stays unreadable to everyone else.
     *
     * @param class-string<Hilos> $hilosClass Facade class to read the declaration off
     * @return list<HilosFeature> Declared features, empty when the project takes none
     */
    public static function featuresOf(string $hilosClass): array
    {
        return $hilosClass::FEATURES;
    }

    /**
     * @return StatusComponentCatalog Running project's validated component declaration
     * @throws StatusComponentDeclarationException When the component declaration or an agent type is unsupported
     */
    public static function statusComponents(): StatusComponentCatalog
    {
        return static::statusComponentsOf(static::appClass());
    }

    /**
     * @param class-string<Hilos> $hilosClass Facade being validated, independent of the running project
     * @return StatusComponentCatalog Validated components in declaration order
     * @throws StatusComponentDeclarationException When the component declaration or an agent type is unsupported
     */
    public static function statusComponentsOf(string $hilosClass): StatusComponentCatalog
    {
        return StatusComponentCatalog::fromDeclaration($hilosClass::STATUS_COMPONENTS, $hilosClass::AGENTS);
    }

    /**
     * @return McpOperationCatalog Active project's validated operation catalog
     * @throws McpDeclarationException When an operation declaration or executor registration is invalid
     */
    public static function mcpOperations(): McpOperationCatalog
    {
        return static::mcpOperationsOf(static::appClass());
    }

    /**
     * Reads both declaration lists and the executor registry from the named facade.
     *
     * @param class-string<Hilos> $hilosClass Facade whose declarations are being read
     * @return McpOperationCatalog Validated operations in declaration order
     * @throws McpDeclarationException When an operation declaration or executor registration is invalid
     */
    public static function mcpOperationsOf(string $hilosClass): McpOperationCatalog
    {
        return McpOperationCatalog::fromDeclarations(
            $hilosClass::frameworkMcpOperations(),
            $hilosClass::MCP_OPERATIONS,
            $hilosClass::AGENTS,
        );
    }

    /**
     * SCAFFOLD: no production caller yet; reading in the language of a connection asks for the catalog first (HIL-2989).
     *
     * @return TranslationCatalog|null Running project's interface texts, or null without {@see HilosFeature::I18N}
     * @throws TranslationCatalogException When the project's catalog provider cannot be read
     * @throws TranslationDeclarationException When a declaration is malformed or contradicts the framework's
     */
    public static function translationCatalog(): ?TranslationCatalog
    {
        return static::translationCatalogOf(static::appClass());
    }

    /**
     * Joins the framework's texts with those of the named facade, asking no provider without the feature.
     *
     * A catalog is assembled once per facade; one that was refused is not kept and is asked again.
     *
     * @param class-string<Hilos> $hilosClass Facade whose declarations are being read
     * @return TranslationCatalog|null Texts of both sources, or null when the facade does not declare {@see HilosFeature::I18N}
     * @throws TranslationCatalogException When the project's catalog provider cannot be read
     * @throws TranslationDeclarationException When a declaration is malformed or contradicts the framework's
     */
    public static function translationCatalogOf(string $hilosClass): ?TranslationCatalog
    {
        if (!in_array(HilosFeature::I18N, static::featuresOf($hilosClass), true)) {
            return null;
        }

        $provider = $hilosClass::TRANSLATION_CATALOG;

        return self::$translationCatalogs[$hilosClass] ??= TranslationCatalog::fromDeclarations(
            HilosTranslationCatalog::getCatalog(),
            $provider === null ? [] : self::projectTranslations($provider),
        );
    }

    /**
     * Asks the factory without configuring, mounting or installing the returned context.
     *
     * @param class-string<Hilos> $hilosClass Facade whose runtime boundary is being read
     * @return bool Whether the project creates a runtime context
     */
    public static function usesRuntimeOf(string $hilosClass): bool
    {
        return $hilosClass::createRuntime() !== null;
    }

    /**
     * Reads the database promises of a facade class that is not the running one.
     *
     * The startup guard needs exactly this, for the reason {@see featuresOf()} exists: it judges
     * the facade class it is handed, and the declaration is a protected constant - a statement the
     * project makes to the framework, not API for callers.
     *
     * @param class-string<Hilos> $hilosClass Facade class to read the declaration off
     * @return list<DatabaseGuarantee> Declared promises, empty when the project states none
     */
    public static function databaseGuaranteesOf(string $hilosClass): array
    {
        return $hilosClass::DATABASE_GUARANTEES;
    }

    /**
     * Reads a catalog constant off a facade class that is not the running one.
     *
     * Null for a constant the class does not declare, rather than a fatal: the name arrives
     * from {@see FeatureRequirements::$requiredCatalogConstant}, so a typo there must surface
     * as a named activation error - the feature points at no project catalog - and not as an
     * `Error` thrown out of the constant read.
     *
     * The second reader is {@see TopologyValidator}, which judges {@see PROTECTED_MODE_STUB}
     * through here for the reason the reader exists at all: the constant is protected, so a
     * `defined()` call from the validator's own scope answers false, and a rule reading it there
     * would judge an empty registry and refuse every project at startup (HIL-555).
     *
     * @param class-string<Hilos> $hilosClass Facade class to read the constant off
     * @param string $constant Catalog constant name
     * @return mixed Constant value, or null when the class declares no such constant
     */
    public static function catalogConstantOf(string $hilosClass, string $constant): mixed
    {
        return defined("{$hilosClass}::{$constant}") ? constant("{$hilosClass}::{$constant}") : null;
    }

    /**
     * Returns page subscription owner agent types declared by registered page classes.
     *
     * Invalid page registry entries are skipped here and reported by topology validation.
     *
     * @return array<string, string> Agent type keyed by page name
     */
    public static function getPageRoutes(): array
    {
        $pageRoutes = [];
        foreach (static::PAGES as $page => $pageClass) {
            if (!is_string($page) || !is_string($pageClass) || !is_subclass_of($pageClass, AbstractPage::class)) {
                continue;
            }

            $pageRoutes[$page] = $pageClass::SUBSCRIPTION_AGENT_TYPE;
        }

        return $pageRoutes;
    }

    /**
     * Returns per-instance page routes declared by registered page classes.
     *
     * Only pages that declare {@see AbstractPage::SUBSCRIPTION_AGENT_INDEX} appear; a page
     * absent from the map is served by its subscription agent type, as every page was
     * before per-instance routing existed. Malformed declarations are skipped here and
     * reported by topology validation.
     *
     * @return array<string, PageAgentIndexRoute> Per-instance route keyed by page name
     */
    public static function getPageAgentIndexRoutes(): array
    {
        return PageAgentIndexRouteRegistry::routes(static::PAGES);
    }

    /**
     * Returns group subscription owner agent types declared by registered group classes.
     *
     * Invalid group registry entries are skipped here and reported by topology validation.
     *
     * @return array<string, string> Agent type keyed by group name
     */
    public static function getGroupRoutes(): array
    {
        $groupRoutes = [];
        foreach (static::GROUPS as $group => $groupClass) {
            if (!is_string($group) || !is_string($groupClass) || !is_subclass_of($groupClass, AbstractGroup::class)) {
                continue;
            }

            $groupRoutes[$group] = $groupClass::SUBSCRIPTION_AGENT_TYPE;
        }

        return $groupRoutes;
    }

    /**
     * Returns the registered group classes, keyed by the name each of them declares.
     *
     * The registry as the group layer reads it: {@see getGroupRoutes()} answers "who owns
     * this group", this one answers "which class IS this group", and a join needs the class -
     * it is what judges admission and builds the answer. Invalid registry entries are skipped
     * here and reported by topology validation.
     *
     * The name a class declares carries no param; a name off the wire is matched against this
     * map by {@see GroupNameMatch::resolve()}, exactly first and by its head after that.
     *
     * @return array<string, class-string<AbstractGroup>> Group class keyed by declared group name
     */
    public static function getGroupClasses(): array
    {
        $groupClasses = [];
        foreach (static::GROUPS as $group => $groupClass) {
            if (!is_string($group) || !is_string($groupClass) || !is_subclass_of($groupClass, AbstractGroup::class)) {
                continue;
            }

            $groupClasses[$group] = $groupClass;
        }

        return $groupClasses;
    }

    /**
     * Returns page-owned WebSocket action routes declared by registered page classes.
     *
     * Invalid page registry entries and malformed action declarations are skipped
     * here and reported by topology validation.
     *
     * @return array<string, string> Page name keyed by action name
     */
    public static function getPageActionRoutes(): array
    {
        $actionRoutes = [];
        foreach (static::PAGES as $page => $pageClass) {
            if (!is_string($page) || !is_string($pageClass) || !is_subclass_of($pageClass, AbstractPage::class)) {
                continue;
            }

            foreach ($pageClass::ACTIONS as $action => $_dtoClass) {
                if (!is_string($action) || $action === '') {
                    continue;
                }

                $actionRoutes[$action] = $page;
            }
        }

        return $actionRoutes;
    }

    /**
     * Returns page-owned WebSocket action payload DTO classes.
     *
     * Invalid page registry entries and malformed action declarations are skipped
     * here and reported by topology validation.
     *
     * @return array<string, class-string<ActionPayloadDTO>> DTO class keyed by action name
     */
    public static function getActionDtoRoutes(): array
    {
        $dtoRoutes = [];
        foreach (static::PAGES as $page => $pageClass) {
            if (!is_string($page) || !is_string($pageClass) || !is_subclass_of($pageClass, AbstractPage::class)) {
                continue;
            }

            foreach ($pageClass::ACTIONS as $action => $dtoClass) {
                if (!is_string($action) || $action === '' || !is_string($dtoClass)) {
                    continue;
                }

                $dtoRoutes[$action] = $dtoClass;
            }
        }

        return $dtoRoutes;
    }

    /**
     * Returns WebSocket action owner agent types through page-owned action routes.
     *
     * @return array<string, string> Agent type keyed by action name
     */
    public static function getActionAgentRoutes(): array
    {
        $pageRoutes = static::getPageRoutes();
        $actionAgentRoutes = [];
        foreach (static::getPageActionRoutes() as $action => $page) {
            $agentType = $pageRoutes[$page] ?? null;
            if ($agentType === null) {
                continue;
            }

            $actionAgentRoutes[$action] = $agentType;
        }

        return $actionAgentRoutes;
    }

    /**
     * Returns CLI command owner agent types keyed by command name.
     *
     * Aggregated from AGENT_COMMANDS declared by registered agent classes: a
     * command received over the command socket channel routes to the agent that
     * declares it. A project may still override this to add non-agent routes.
     *
     * @return array<string, string> Agent type keyed by command name
     */
    public static function getCommandAgentRoutes(): array
    {
        return AgentCommandRouteRegistry::routes(static::AGENTS);
    }

    /**
     * Returns the agent answering each agent-declared HTTP address, by method and path.
     *
     * Aggregated from AGENT_HTTP_ROUTES declared by registered agent classes: a request to one of
     * these addresses is parked by the master and routed to the agent that declares it
     * (docs/agents/architecture/agent-http-routes.md).
     *
     * @return array<string, array<string, string>> Agent type keyed by method, then by path
     */
    public static function getHttpAgentRoutes(): array
    {
        return AgentHttpRouteRegistry::routes(static::AGENTS);
    }

    /**
     * Returns the agent answering each agent-declared MCP HTTP address, by method and path.
     *
     * Aggregated from MCP_HTTP_ROUTES declared by registered agent classes, restricted to addresses
     * each agent also declares in its own AGENT_HTTP_ROUTES.
     *
     * @return array<string, array<string, string>> Agent type keyed by method, then by path
     */
    public static function getMcpHttpAgentRoutes(): array
    {
        return AgentHttpRouteRegistry::mcpRoutes(static::AGENTS);
    }

    /**
     * Returns agent-owned command inner payload DTO classes.
     *
     * List-style command name entries declare routing only. Map-style entries with
     * class-string values (or an AgentCommandConfigKey::DTO config array) declare
     * both routing and the inner payload DTO class hydrated at dispatch time.
     *
     * @return array<string, class-string<SignalDataInterface>> DTO class keyed by command name
     */
    public static function getCommandDtoRoutes(): array
    {
        return AgentCommandRouteRegistry::dtoRoutes(static::AGENTS);
    }

    /**
     * Returns agent-owned command receipt address field names.
     *
     * @return array<string, list<string>> Address payload field names keyed by command name
     */
    public static function getCommandAddressRoutes(): array
    {
        return AgentCommandRouteRegistry::addressRoutes(static::AGENTS);
    }

    /**
     * Returns page-owned non-action signal routes declared by registered page classes.
     *
     * Empty signal name lists declare a type-wide route; non-empty lists declare
     * named routes for that signal type.
     *
     * @return array<string, string|array<string, string>> Page route keyed by signal type, then signal name
     */
    public static function getPageSignalRoutes(): array
    {
        return PageSignalRouteRegistry::routes(static::PAGES);
    }

    /**
     * Returns page-owned named signal inner payload DTO classes.
     *
     * List-style signal name entries declare routing only. Map-style entries with
     * class-string values declare both routing and inner payload DTO classes.
     *
     * @return array<string, array<string, class-string<SignalDataInterface>>> DTO class keyed by signal type, then signal name
     */
    public static function getPageSignalDtoRoutes(): array
    {
        return PageSignalRouteRegistry::dtoRoutes(static::PAGES);
    }

    /**
     * Returns page-owned non-action signal owner agent routes.
     *
     * @return array<string, string|array<string, string>> Agent route keyed by signal type, then signal name
     */
    public static function getPageSignalAgentRoutes(): array
    {
        $pageRoutes = static::getPageRoutes();
        $signalAgentRoutes = [];
        foreach (static::getPageSignalRoutes() as $signalType => $route) {
            if (is_string($route)) {
                $agentType = $pageRoutes[$route] ?? null;
                if ($agentType !== null) {
                    $signalAgentRoutes[$signalType] = $agentType;
                }
                continue;
            }

            $signalAgentRoutes[$signalType] = [];
            foreach ($route as $signalName => $page) {
                $agentType = $pageRoutes[$page] ?? null;
                if ($agentType !== null) {
                    $signalAgentRoutes[$signalType][$signalName] = $agentType;
                }
            }
        }

        return $signalAgentRoutes;
    }

    /**
     * Returns agent-owned agent signal routes declared by registered agent classes.
     *
     * Accepts mixed list/map AGENT_SIGNALS shape:
     * - int-keyed string entry  → singleton route (agentIndex null)
     * - string-keyed class-string entry → singleton route with inner payload DTO
     * - string-keyed array entry → indexed route (agentIndex from INDEX_FIELD payload field)
     *
     * @return array<string, string> Agent type keyed by signal name
     */
    public static function getAgentSignalRoutes(): array
    {
        return AgentSignalRouteRegistry::routes(static::AGENTS);
    }

    /**
     * Exact DB writer states for startup validation, independent of the active application.
     *
     * @return array<string, list<DbWriterTransitionState>> Closed transitions for this facade's registered workers
     */
    public static function getDbWriterTransitions(): array
    {
        return static::createDbWriterTransitionCatalog()->all(static::class);
    }

    /**
     * Returns agent-owned signal inner payload DTO classes.
     *
     * List-style signal name entries declare routing only. Map-style entries with
     * class-string values declare both routing and inner payload DTO classes.
     * Indexed config arrays may optionally declare AgentSignalConfigKey::DTO.
     *
     * @return array<string, class-string<SignalDataInterface>> DTO class keyed by signal name
     */
    public static function getAgentSignalDtoRoutes(): array
    {
        return AgentSignalRouteRegistry::dtoRoutes(static::AGENTS);
    }

    /**
     * Returns index field names for indexed agent signal routes.
     *
     * Only signals declared with AgentSignalConfigKey::INDEX_FIELD are returned.
     * At dispatch time SignalRouter reads this field from the inner payload's toArray().
     *
     * @return array<string, string> Payload field name keyed by signal name
     */
    public static function getAgentSignalIndexFields(): array
    {
        return AgentSignalRouteRegistry::indexFields(static::AGENTS);
    }

    /**
     * Returns node field names for node-addressed agent signal routes.
     *
     * Only signals declared with AgentSignalConfigKey::NODE_FIELD are returned.
     * At dispatch time SignalRouter reads this field from the inner payload's
     * toArray() and addresses the named node instead of asking the placement lookup.
     *
     * @return array<string, string> Payload field name keyed by signal name
     */
    public static function getAgentSignalNodeFields(): array
    {
        return AgentSignalRouteRegistry::nodeFields(static::AGENTS);
    }

    /**
     * Returns agent-owned client-action owner agent types keyed by action name.
     *
     * The page-independent action seam: actions declared in agent AGENT_ACTIONS route
     * straight to the owning agent, alongside the page-owned {@see self::getPageActionRoutes()}.
     *
     * @return array<string, string> Agent type keyed by action name
     */
    public static function getAgentActionRoutes(): array
    {
        return AgentActionRouteRegistry::routes(static::AGENTS);
    }

    /**
     * Returns agent-owned client-action payload DTO classes keyed by action name.
     *
     * @return array<string, class-string<ActionPayloadDTO>> DTO class keyed by action name
     */
    public static function getAgentActionDtoRoutes(): array
    {
        return AgentActionRouteRegistry::dtoRoutes(static::AGENTS);
    }

    /**
     * Initializes env, settings, storage, runtime, table, browser, and filesystem layers.
     *
     * Also subscribes the framework to its own collection-change announcements, from scratch on
     * every call. The registration is one for all process roles - what a subscriber does with a
     * fact depends on the fact, not on who is running - and the order it is written in is the
     * order the subscribers are called: the view is repaired before the outgoing sync collects
     * its payload, so nothing reads a collection that still holds a row it lost.
     *
     * @throws InvalidTopologyException When project topology constants are inconsistent or the FS context misdeclares an owner
     * @throws IncompleteFeatureActivationException When a declared feature is not fully activated
     * @throws FeatureRuntimeOverwrittenException When the project re-mounts runtime state a feature owns
     * @throws StateCollectionNotFoundException When a feature represents a collection it did not mount
     * @throws LegalException When the AUTH or ANALYTICS legal catalog is faulty or names a missing text file
     * @throws HilosException When a layer factory or configure step cannot initialize its singleton
     */
    public static function init(): void
    {
        FrameworkMigrationStartupGuard::assertAppliedIfStarting();
        static::validateTopology();
        static::validateFeatureActivation();

        if (static::$env === null) {
            static::$env = static::createEnv();
        }

        if (static::$setting === null) {
            static::$setting = static::createSetting();
        }
        static::$setting->validateAdminViewVisibility();

        if (static::$db === null) {
            static::$db = static::createDb();
            static::$db->configure();
            static::$db->declareProcessWideReads();
            static::$db->refreshDbGeneration();
        }

        if (static::$notify === null) {
            static::$notify = static::createNotifier();
        }

        if (static::$files === null) {
            static::$files = static::createFiles();
        }

        if (static::$mail === null) {
            static::$mail = static::createMail();
        }

        if (static::$sms === null) {
            static::$sms = static::createSms();
        }

        if (static::$rt === null) {
            static::$rt = static::createRuntime();
            $definitions = static::featureDefinitions();
            if (static::$rt === null) {
                static::refuseRuntimeFeaturesWithoutContext($definitions);
            } else {
                static::$rt->mountFeatureRuntime($definitions);
                static::$rt->configure();
                static::$rt->assertFeatureRuntimeIntact();
                static::$rt->declareProcessWideReads();
                static::$rt->bindStateCollectionNames();
            }
        }

        if (static::$table === null) {
            static::$table = static::createTable();
            static::$table?->configure();
        }

        if (static::$browser === null) {
            static::$browser = static::createBrowser();
        }
        static::bindBrowserContext();

        static::initFs();
        static::refuseUploadsWithoutTmp();
        static::refuseImagesWithoutTmp();
        static::refuseFilesWithoutDirectory();
        static::refuseDataExportWithoutDirectory();
        static::refuseLegalExportWithoutDirectory();
        static::refuseStatusWithoutDirectory();
        static::refuseAccessLogWithoutSessionAddress();
        static::refuseAnalyticsWithoutPrivacyDeclaration();
        static::refuseAnalyticsWithoutJournalDirectory();
        static::refuseI18nWithoutIpCountryDirectory();
        static::refuseChangeLogWithoutArchiveDirectory();
        static::refuseClosedRegistrationWithSelfRegisteringMethods();
        static::refuseMisdeclaredDirectories();

        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe(new OutboundRtSyncSubscriber());
        SourceChangeBus::subscribe(new LogWriteLevelSubscriber());
        SourceChangeBus::subscribe(new SettingPresetChangeSubscriber());
        SourceChangeBus::subscribe(new AnalyticsSettingChangeSubscriber());
        SourceChangeBus::subscribe(new LegalAcceptanceChangeSubscriber());
        SourceChangeBus::subscribe(new AccountStandingChangeSubscriber());
        SourceChangeBus::subscribe(new UserProfileMemoryChangeSubscriber());
        SourceChangeBus::subscribe(new AccountErasureProgressChangeSubscriber());
        SourceChangeBus::subscribe(new AccountMergeProgressChangeSubscriber());
        SourceChangeBus::subscribe(new CommunicationsChannelSummaryAudience());
        SourceChangeBus::subscribe(new AvailableLanguagesAudience());
        SourceChangeBus::subscribe(new TabLanguageReassessment());

        static::validateTopologyReferences();
    }

    /**
     * Validates project topology constants before runtime layers use them.
     *
     * @throws InvalidTopologyException When topology constants are inconsistent
     */
    public static function validateTopology(): void
    {
        static::createTopologyValidator()->validate(static::class);
    }

    /**
     * Validates browser source references and set claims against the layers this node mounted.
     *
     * The half of topology validation that cannot run with the other half: a source key names a
     * collection, and whether that collection exists is only knowable once `$db` and `$rt` are
     * up - as is the Entity behind a collection an agent claims by a set. Same shape as the pair
     * {@see self::validateFeatureActivation()} and {@see RtContext::assertFeatureRuntimeIntact()}
     * already form around mounting.
     *
     * @throws InvalidTopologyException When a declaration names a collection no layer mounts, or an agent claims a set of a table
     *     cut by no column, or of a runtime collection cut by no field
     * @throws InvalidArgumentException When an index declaration names a direction or a type it cannot name
     * @throws NamedDatabaseException When a mounted database name or configured binding cannot be resolved
     */
    public static function validateTopologyReferences(): void
    {
        static::createTopologyValidator()->validateReferences(static::class);
    }

    /**
     * Returns the definition of every feature this project declared.
     *
     * @return list<FeatureDefinition> Definitions in declaration order
     * @throws IncompleteFeatureActivationException When a declared feature has no definition
     */
    protected static function featureDefinitions(): array
    {
        $registry = static::createFeatureRegistry();

        return array_map(
            static fn(HilosFeature $feature): FeatureDefinition => $registry->definition($feature),
            static::FEATURES,
        );
    }

    /**
     * Refuses a declaration that needs runtime state on a project that builds no runtime context.
     *
     * The check lives here rather than in the activation validator because the answer is not in
     * the constants: whether there is a context at all is known only once createRuntime() has
     * been asked. A feature that brings rows into a project with nowhere to put them is
     * activated in name only, which is the state this whole registry exists to make impossible.
     *
     * @param list<FeatureDefinition> $definitions Definitions of the features the project declared
     * @throws IncompleteFeatureActivationException When a declared feature mounts runtime state and there is no context
     */
    protected static function refuseRuntimeFeaturesWithoutContext(array $definitions): void
    {
        $errors = [];
        foreach ($definitions as $definition) {
            if ($definition->mountsRuntime()) {
                $errors[] = 'HilosFeature::' . $definition->feature()->name
                    . ' brings runtime state, but createRuntime() returned no context to mount it into';
            }
        }

        if ($errors !== []) {
            throw IncompleteFeatureActivationException::forErrors(static::class, $errors);
        }
    }

    /**
     * Refuses HilosFeature::UPLOADS on a project whose FS context has no tmp directory (HIL-135).
     *
     * Checked here rather than by the activation validator for the reason the runtime refusal
     * above is: whether a tmp directory is configured is known only once createFs() has been
     * asked and the context configured. An upload with nowhere to keep its chunks would be
     * accepted and then fail on its first byte.
     *
     * @throws IncompleteFeatureActivationException When UPLOADS is declared and no tmp directory is configured
     */
    protected static function refuseUploadsWithoutTmp(): void
    {
        if (!in_array(HilosFeature::UPLOADS, static::FEATURES, true) || static::$fs?->hasTmp() === true) {
            return;
        }

        throw IncompleteFeatureActivationException::forErrors(
            static::class,
            ['HilosFeature::UPLOADS keeps chunks in the tmp directory, but the FS context configures none'],
        );
    }

    /**
     * Refuses HilosFeature::IMAGES on a project whose FS context has no tmp directory.
     *
     * Checked here for the reason the uploads refusal above is: the FS context is known only after
     * configuration. Without tmp, the images agent fails to write every copy and the library
     * silently serves the original instead.
     *
     * @throws IncompleteFeatureActivationException When IMAGES is declared and no tmp directory is configured
     */
    protected static function refuseImagesWithoutTmp(): void
    {
        if (!in_array(HilosFeature::IMAGES, static::FEATURES, true) || static::$fs?->hasTmp() === true) {
            return;
        }

        throw IncompleteFeatureActivationException::forErrors(
            static::class,
            ['HilosFeature::IMAGES draws copies into the tmp directory, but the FS context configures none'],
        );
    }

    /**
     * Refuses HilosFeature::FILES on a project whose FS context names no files directory (HIL-336).
     *
     * Checked here for the reason the tmp refusal above is: the directory is known only once
     * createFs() has been asked and the context configured. The janitor removes files from that
     * directory, and a registry with nowhere to keep its files would pass every check at start and
     * fail on the first unbound row.
     *
     * @throws IncompleteFeatureActivationException When FILES is declared and no files directory is registered
     */
    protected static function refuseFilesWithoutDirectory(): void
    {
        if (!in_array(HilosFeature::FILES, static::FEATURES, true)
            || static::$fs?->hasDirectory(FsContext::FILES) === true
        ) {
            return;
        }

        throw IncompleteFeatureActivationException::forErrors(
            static::class,
            ['HilosFeature::FILES keeps published files in the files directory, but the FS context registers none'],
        );
    }

    /**
     * @throws IncompleteFeatureActivationException When AUTH has no directory for its data exports
     */
    protected static function refuseDataExportWithoutDirectory(): void
    {
        if (!in_array(HilosFeature::AUTH, static::FEATURES, true)
            || static::$fs?->hasDirectory(FsContext::DATA_EXPORT) === true
        ) {
            return;
        }

        throw IncompleteFeatureActivationException::forErrors(
            static::class,
            ['HilosFeature::AUTH keeps data-export archives in the data_export directory, but the FS context registers none'],
        );
    }

    /**
     * Refuses a project that registers the legal section's agent and no directory for its exports (HIL-1234).
     *
     * The agent builds the files of acceptance records an administrator orders on the acceptances page,
     * and a section with nowhere to keep them would pass every check at start and fail on the first order.
     *
     * @throws IncompleteFeatureActivationException When the legal agent is registered and no legal_export directory is
     */
    protected static function refuseLegalExportWithoutDirectory(): void
    {
        if (!isset(static::AGENTS[HilosAgentType::HILOS_LEGAL])
            || static::$fs?->hasDirectory(FsContext::LEGAL_EXPORT) === true
        ) {
            return;
        }

        throw IncompleteFeatureActivationException::forErrors(
            static::class,
            ['The legal agent keeps exports of acceptance records in the legal_export directory, but the FS context registers none'],
        );
    }

    /**
     * @throws IncompleteFeatureActivationException When STATUS has no directory for its public files
     */
    protected static function refuseStatusWithoutDirectory(): void
    {
        if (!in_array(HilosFeature::STATUS, static::FEATURES, true)
            || static::$fs?->hasDirectory(FsContext::STATUS) === true
        ) {
            return;
        }

        throw IncompleteFeatureActivationException::forErrors(
            static::class,
            ['HilosFeature::STATUS keeps public files in the status directory, but the FS context registers none'],
        );
    }

    /**
     * Refuses an AUTH project whose privacy text keeps the access log but no address on a session (HIL-1174).
     *
     * The access log takes the address of a sign-in from the session, so a current privacy revision
     * that deviates from standard.session_data and not from standard.access_log promises a log that
     * has nowhere to take its addresses from. Reading the answer here is also the first read of the
     * legal catalog, so a faulty catalog fails the start rather than the first handshake.
     *
     * @throws IncompleteFeatureActivationException When the text keeps the access log and keeps no session address
     * @throws LegalException When the legal catalog declaration is faulty or a text file it names is missing
     */
    protected static function refuseAccessLogWithoutSessionAddress(): void
    {
        if (!in_array(HilosFeature::AUTH, static::FEATURES, true)
            || !AccessLogPolicy::keepsLog()
            || AccessLogPolicy::keepsSessionAddress()
        ) {
            return;
        }

        throw IncompleteFeatureActivationException::forErrors(
            static::class,
            [
                'The privacy text keeps the standard access log, which takes its addresses from sessions,'
                    . ' but deviates from standard.session_data, so sessions keep no address',
            ],
        );
    }

    /**
     * Requires an explicit current Privacy declaration before analytics can collect personal data.
     *
     * The framework checks the declared clause, not the meaning of the project's prose: only the
     * project can accurately describe its collection, retention and account-erasure policy.
     * This clause does not switch off the account access log as standard.access_log would.
     *
     * @throws IncompleteFeatureActivationException When ANALYTICS has no current Privacy deletion deviation
     * @throws LegalException When the legal catalog or a declared text file is faulty
     */
    protected static function refuseAnalyticsWithoutPrivacyDeclaration(): void
    {
        if (!static::hasFeature(HilosFeature::ANALYTICS)) {
            return;
        }

        $revisions = LegalCatalogResolver::revisions(LegalDocument::PRIVACY);
        if ($revisions !== []) {
            foreach ($revisions[array_key_last($revisions)]->deviations as $deviation) {
                if ($deviation->clauseKey === StandardSetCatalog::CLAUSE_DELETION) {
                    return;
                }
            }
        }

        throw IncompleteFeatureActivationException::forErrors(static::class, [
            'HilosFeature::ANALYTICS requires the current Privacy revision to declare a deviation from standard.deletion',
        ]);
    }

    /**
     * Refuses a project that declares ANALYTICS and registers no directory for the node journal (HIL-1154).
     *
     * The journal agent keeps every event a process handed it in that directory until the writer
     * has it in the database; without one the first batch would find nowhere to go, at the first
     * request rather than at the start.
     *
     * @throws IncompleteFeatureActivationException When ANALYTICS is declared and no analytics_journal directory is registered
     */
    protected static function refuseAnalyticsWithoutJournalDirectory(): void
    {
        if (!in_array(HilosFeature::ANALYTICS, static::FEATURES, true)
            || static::$fs?->hasDirectory(FsContext::ANALYTICS_JOURNAL) === true
        ) {
            return;
        }

        throw IncompleteFeatureActivationException::forErrors(
            static::class,
            ['HilosFeature::ANALYTICS keeps the node journal in the analytics_journal directory, but the FS context registers none'],
        );
    }

    /**
     * Refuses a project that declares I18N and registers no directory for the IP-to-country file (HIL-2310).
     *
     * The country of a connection is read from a file in that directory. The file itself is the
     * operator's and may be missing - every country is unknown then - but the directory is the
     * project's declaration of where the file lives, and without it no installation of the
     * project could ever learn a country, which is a wiring mistake to hear of at the start.
     *
     * @throws IncompleteFeatureActivationException When I18N is declared and no ip_country directory is registered
     */
    protected static function refuseI18nWithoutIpCountryDirectory(): void
    {
        if (!in_array(HilosFeature::I18N, static::FEATURES, true)
            || static::$fs?->hasDirectory(FsContext::IP_COUNTRY) === true
        ) {
            return;
        }

        throw IncompleteFeatureActivationException::forErrors(
            static::class,
            ['HilosFeature::I18N reads the country of a connection from the ip_country directory, but the FS context registers none'],
        );
    }

    /**
     * Refuses a project that declares Change Log and registers no directory for archived journal months.
     *
     * @throws IncompleteFeatureActivationException When CHANGE_LOG is declared and no change_log_archive directory is registered
     */
    protected static function refuseChangeLogWithoutArchiveDirectory(): void
    {
        if (!in_array(HilosFeature::CHANGE_LOG, static::FEATURES, true)
            || static::$fs?->hasDirectory(FsContext::CHANGE_LOG_ARCHIVE) === true
        ) {
            return;
        }

        throw IncompleteFeatureActivationException::forErrors(
            static::class,
            ['HilosFeature::CHANGE_LOG keeps archived journal months in the change_log_archive directory, but the FS context registers none'],
        );
    }

    /**
     * Refuses an AUTH project that closes registration and wires a method whose sign-in opens an account (HIL-2185).
     *
     * An SMS code and a provider sign-in create the account of a person they do not find, and
     * neither passes through an action that opens an account, so the lock that closes those
     * ({@see AuthMethodGate}) never sees them. A project that declares it registers nobody
     * ({@see AuthMethodDirectory::opensRegistration()}) and wires one of them contradicts itself.
     * The stranger's account is refused further in all the same - a free number at its hold, a
     * provider's first sign-in where its account is minted without one
     * ({@see AbstractLibraryCommands::landAccountWithoutHold()}) - so this is the early word: the
     * project hears of it at start rather than from a stranger's refused sign-in.
     *
     * @throws IncompleteFeatureActivationException When registration is closed and the method directory wires SMS or a provider
     */
    protected static function refuseClosedRegistrationWithSelfRegisteringMethods(): void
    {
        if (!in_array(HilosFeature::AUTH, static::FEATURES, true)
            || static::authMethodDirectoryClass()::opensRegistration()
        ) {
            return;
        }

        $selfRegistering = array_intersect(
            static::authMethodDirectoryClass()::keys(),
            [AuthMethodKey::SMS, ...array_keys(static::oauthProviderDirectoryClass()::all())],
        );
        if ($selfRegistering === []) {
            return;
        }

        throw IncompleteFeatureActivationException::forErrors(
            static::class,
            [
                'Registration is closed, but the method directory wires ' . implode(', ', $selfRegistering)
                    . ', whose sign-in opens an account by itself',
            ],
        );
    }

    /**
     * Refuses an FS context that declares the owner of a directory wrong (HIL-1240).
     *
     * Checked here rather than by the activation validator for the reason the three refusals
     * above are: the owners are known only once createFs() has been asked and the context
     * configured. Unlike them it is no declared feature left half-activated but a fault of the
     * project's composition, so it throws InvalidTopologyException - of the topology branch, which
     * every process spin already counts as a failed start.
     * The rules live with the context, in declarationErrors(), so a project's unit test reads its
     * own declaration without the facade.
     *
     * @throws InvalidTopologyException When tmp or a reserved cluster directory (including change_log_archive) is declared NODE,
     *     analytics_journal is declared CLUSTER, or one path is declared by two owners
     */
    protected static function refuseMisdeclaredDirectories(): void
    {
        $errors = static::$fs?->declarationErrors() ?? [];
        if ($errors === []) {
            return;
        }

        throw InvalidTopologyException::forErrors(static::class, $errors);
    }

    /**
     * Validates that every declared framework feature is fully activated.
     *
     * Runs beside {@see validateTopology()} and for the same reason: a registry that disagrees
     * with the declaration is a fault of the project's composition, and composition faults are
     * cheapest to see at startup. Reads constants only, so it holds before any layer exists.
     *
     * @throws IncompleteFeatureActivationException When a declared feature is incomplete or an undeclared one is registered
     */
    public static function validateFeatureActivation(): void
    {
        static::createFeatureActivationValidator()->validate(static::class);
    }

    /**
     * Validates the feature requirements that startup deliberately does not check.
     *
     * Not called from {@see init()} and not meant to be: migrations are applied as a separate
     * step, so a process that starts before the migration run would fail on a table it is about
     * to get, and the CLI manager and the runtime context are built later than the constants
     * check or not at all. Each project's own unit test calls this instead - one place where the
     * whole layout is knowable and nothing is running.
     *
     * The three arguments are exactly what the facade does not own: its migration directory, the
     * CLI manager its entry point passes to {@see CliApplication}, and the runtime context class
     * behind {@see createRuntime()}.
     *
     * @param string $migrationsPath Directory holding this project's schema migrations
     * @param class-string<CliManager> $cliManagerClass CLI manager this project's entry point runs
     * @param ?class-string<RtContext> $rtContextClass Runtime context this project builds, or null when it builds none
     * @throws IncompleteFeatureActivationException When a declared feature misses a table, a command or a presence
     *     source, when a project that serves pages keeps its connections off the framework base, or when a project
     *     that can freeze migrates no verifier circle table
     * @throws LogicException When the PCRE engine refuses to strip a migration file's comments
     * @throws DatabaseException When a required schema unit or its catalog metadata is invalid
     * @throws StateCollectionNotFoundException When building the runtime context represents an unmounted collection
     */
    public static function validateDeferredFeatureRequirements(
        string $migrationsPath,
        string $cliManagerClass,
        ?string $rtContextClass,
    ): void {
        static::createDeferredFeatureRequirementsValidator()->validate(
            static::class,
            $migrationsPath,
            $cliManagerClass,
            $rtContextClass,
        );
    }

    /**
     * Initializes only the filesystem context, configuring it once when created here.
     * An existing context is retained; feature and ownership checks remain in full init().
     *
     * @throws HilosException When the filesystem factory or configuration cannot initialize its context
     */
    public static function initFs(): void
    {
        if (static::$fs === null) {
            static::$fs = static::createFs();
            static::$fs?->configure();
        }
    }

    /**
     * Initializes the filesystem context and the files registry door, each only when missing.
     *
     * For a process that never passes init() and still puts files into the files storage: a
     * seed that carries files, run by `test:db:reset`, whose command skips the full init. The
     * door is created through createFiles(), so a project that keeps its files elsewhere gets
     * them in its own storage.
     *
     * @throws HilosException When the filesystem factory or configuration cannot initialize its context
     */
    public static function initFiles(): void
    {
        static::initFs();
        static::$files ??= static::createFiles();
    }

    /**
     * Initializes the environment accessor before storage and daemon layers.
     *
     * @param ?string $rootPath Directory that contains .env and .env.example
     */
    public static function initEnv(?string $rootPath = null): void
    {
        // The earliest point every process spine passes through while still naming the project
        // facade, and therefore where {@see appClass()} has to be captured. Capturing it in
        // init() alone was too late for the processes that never call it: the master daemon
        // reaches it only through the project's Database::initialize(), and a CLI command
        // marked DatabaseFreeCommand skips that connect entirely - so framework code asking a
        // bare `Hilos::` question there read the base facade's empty registries.
        static::$appClass = static::class;

        if (static::$env === null) {
            static::$env = static::createEnv();
        }

        static::$env->init($rootPath);

        if (static::$llm === null) {
            static::$llm = static::createLlm();
        }

        if (static::$cluster === null) {
            static::$cluster = static::createCluster();
        }
    }

    /**
     * Loads an explicit env file into the active environment accessor.
     *
     * @param string $envFilePath Path to env file
     * @throws EnvInvalidValueException When the env file is missing
     */
    public static function loadEnv(string $envFilePath): void
    {
        if (static::$env === null) {
            static::$env = static::createEnv();
        }

        static::$env->load($envFilePath);
    }

    /**
     * Reloads the active environment accessor from its current env path.
     *
     * @throws EnvException When a required environment value cannot be read
     * @throws EnvInvalidValueException When the candidate violates a ceiling bound or startup ratio
     */
    public static function reloadEnv(): void
    {
        if (static::$env === null) {
            static::$env = static::createEnv();
        }

        static::$env->reload();
    }

    /**
     * Initializes the signal router layer.
     *
     * Called separately from init() because the signal router is created
     * by DaemonManager/WorkerManager during process startup, which may
     * happen at a different lifecycle stage than the other layers.
     *
     * @param SignalRouter $signalRouter Signal router instance
     */
    public static function initSignalRouter(SignalRouter $signalRouter): void
    {
        static::$sr = $signalRouter;
    }

    /**
     * Initializes the analytics collector.
     *
     * The framework calls it in every process of a project that declares
     * {@see HilosFeature::ANALYTICS}, right after the entrypoint prelude, and refuses it to a project
     * that does not: a collector without the journal agents would hand its batches to nobody.
     * The current Privacy revision must declare the deletion exception before collection begins.
     *
     * @param ?AnalyticsCollector $analyticsCollector Analytics collector instance
     * @throws IncompleteFeatureActivationException When ANALYTICS is absent or its Privacy declaration is missing
     * @throws LegalException When the legal catalog or a declared text file is faulty
     */
    public static function initAnalytics(?AnalyticsCollector $analyticsCollector = null): void
    {
        if (!static::hasFeature(HilosFeature::ANALYTICS)) {
            throw IncompleteFeatureActivationException::forErrors(
                static::class,
                ['Hilos::initAnalytics() needs HilosFeature::ANALYTICS: without the journal agents nobody takes what it collects'],
            );
        }

        static::refuseAnalyticsWithoutPrivacyDeclaration();

        static::$ac = $analyticsCollector ?? new AnalyticsCollector();
    }

    /**
     * Replaces the worker-local browser context.
     *
     * Tests and bootstrap code can reset the browser source-change buffer without
     * assigning facade globals directly. When no context is passed, the active
     * project factory creates the browser context.
     *
     * @param ?BrowserContext $browser Browser context to use for this worker
     */
    public static function initBrowser(?BrowserContext $browser = null): void
    {
        static::$browser = $browser ?? static::createBrowser();
        static::bindBrowserContext();
    }

    /**
     * Clears the worker-local browser context.
     *
     * Tests restore the clean unset state between cases without assigning the
     * facade global directly, which project facades narrow to a read-only type.
     */
    public static function resetBrowser(): void
    {
        static::$browser = null;
    }

    /**
     * Gives the active browser context access to this project facade topology.
     *
     * Also captures the concrete project facade class so framework code can
     * resolve project-overridden topology constants through {@see appClass()}
     * from bare `Hilos::` call-sites that lose late static binding.
     */
    private static function bindBrowserContext(): void
    {
        static::$appClass = static::class;
        static::$browser?->bindHilosFacade(static::class);
    }

    /**
     * Creates database context instance.
     *
     * @return HilosDbContext Database context instance
     */
    abstract protected static function createDb(): HilosDbContext;

    /**
     * Creates the durable notification emit seam.
     *
     * Override to return a project HilosNotifier subclass (e.g. one that also fans
     * to channel-delivery agents in HIL-196+).
     *
     * @return HilosNotifier Notification emit seam
     */
    protected static function createNotifier(): HilosNotifier
    {
        return new HilosNotifier();
    }

    /**
     * Creates the files registry door.
     *
     * @return HilosFiles Files registry door
     */
    protected static function createFiles(): HilosFiles
    {
        return new HilosFiles(static::createFilesStorage());
    }

    /**
     * Creates the storage the files registry keeps its files in.
     *
     * The framework ships one, the files directory on the local disk; a project keeps its files
     * elsewhere by overriding this.
     *
     * @return FilesStorageInterface Storage of the files registry
     */
    protected static function createFilesStorage(): FilesStorageInterface
    {
        return new LocalFilesStorage();
    }

    /**
     * Creates the mail send seam.
     *
     * Override to return a project HilosMailer subclass (e.g. one that routes raw-send
     * through a custom pool or records an audit trail).
     *
     * @return HilosMailer Mail send seam
     */
    protected static function createMail(): HilosMailer
    {
        return new HilosMailer();
    }

    /**
     * Creates the SMS send seam.
     *
     * Override to return a project HilosSmsSender subclass (e.g. one that routes raw-send
     * through a custom provider or records an audit trail).
     *
     * @return HilosSmsSender SMS send seam
     */
    protected static function createSms(): HilosSmsSender
    {
        return new HilosSmsSender();
    }

    /**
     * Creates topology validator instance.
     *
     * @return TopologyValidator Topology validator
     */
    protected static function createTopologyValidator(): TopologyValidator
    {
        return new TopologyValidator();
    }

    /**
     * Supplies permanent framework declarations when this facade mounts Site MCP.
     *
     * @return list<array<string, mixed>> Framework Site MCP operation declarations in order
     */
    protected static function frameworkMcpOperations(): array
    {
        return isset(static::AGENTS[HilosAgentType::HILOS_SITE_MCP]) ? McpServiceOperations::declarations() : [];
    }

    /**
     * Creates the registry of framework feature definitions.
     *
     * Override to hand the activation validator and the runtime context a synthetic set of
     * features; the real six are the default.
     *
     * @return FeatureRegistry Feature definition registry
     */
    protected static function createFeatureRegistry(): FeatureRegistry
    {
        return new FeatureRegistry();
    }

    /**
     * Creates the startup feature activation validator over this project's feature registry.
     *
     * @return FeatureActivationValidator Feature activation validator
     */
    protected static function createFeatureActivationValidator(): FeatureActivationValidator
    {
        return new FeatureActivationValidator(static::createFeatureRegistry());
    }

    /**
     * Creates the deferred feature requirements validator over this project's feature registry.
     *
     * @return DeferredFeatureRequirementsValidator Deferred feature requirements validator
     */
    protected static function createDeferredFeatureRequirementsValidator(): DeferredFeatureRequirementsValidator
    {
        return new DeferredFeatureRequirementsValidator(static::createFeatureRegistry());
    }

    /**
     * Creates environment accessor.
     *
     * @return EnvAccessor Environment accessor
     */
    protected static function createEnv(): EnvAccessor
    {
        return new EnvAccessor(static::ENV_CATALOG);
    }

    /**
     * @return DbWriterTransitionCatalog Provider of this project's closed DB writer transitions
     */
    protected static function createDbWriterTransitionCatalog(): DbWriterTransitionCatalog
    {
        return new (static::DB_WRITER_TRANSITION_CATALOG)();
    }

    /**
     * Creates the LLM profile router.
     *
     * @return LlmRouter LLM profile router
     */
    protected static function createLlm(): LlmRouter
    {
        $override = static::LLM_PROFILE_OVERRIDE !== null
            ? new (static::LLM_PROFILE_OVERRIDE)()
            : null;

        return new LlmRouter(static::LLM_PROFILE_CATALOG, $override);
    }

    /**
     * Creates the cluster context bound to the active environment accessor.
     *
     * @return ClusterContext Cluster mode and node-identity context
     */
    protected static function createCluster(): ClusterContext
    {
        return new ClusterContext();
    }

    /**
     * Creates settings accessor.
     *
     * @return SettingsAccessor Settings accessor
     */
    protected static function createSetting(): SettingsAccessor
    {
        return new SettingsAccessor(static::SETTINGS_CATALOG);
    }

    /**
     * Creates runtime context instance.
     *
     * @return ?RtContext Runtime context or null if not used
     */
    protected static function createRuntime(): ?RtContext
    {
        return null;
    }

    /**
     * Creates table context instance.
     *
     * @return ?TableContext Table context or null if not used
     */
    protected static function createTable(): ?TableContext
    {
        return null;
    }

    /**
     * Creates browser-facing state context instance.
     *
     * @return ?BrowserContext Browser context or null if not used
     */
    protected static function createBrowser(): ?BrowserContext
    {
        return null;
    }

    /**
     * Creates filesystem context instance.
     *
     * @return ?FsContext Filesystem context or null if not used
     */
    protected static function createFs(): ?FsContext
    {
        return null;
    }

    /**
     * @param string $provider Provider class the project names in TRANSLATION_CATALOG
     * @return array<string, array<string, mixed>> Raw project declaration
     * @throws TranslationCatalogException When the class does not exist, is no catalog provider or cannot be asked statically
     */
    private static function projectTranslations(string $provider): array
    {
        $reason = match (true) {
            !class_exists($provider) => 'does not exist.',
            !is_subclass_of($provider, CatalogProviderInterface::class) => 'must implement ' . CatalogProviderInterface::class . '.',
            !is_callable([$provider, 'getCatalog']) => 'must implement getCatalog(), which is asked without an instance.',
            default => null,
        };
        if ($reason !== null) {
            throw new TranslationCatalogException(
                TranslationDeclarationPath::root(TranslationSource::PROJECT)->error("class \"{$provider}\" {$reason}"),
            );
        }

        return $provider::getCatalog();
    }
}
