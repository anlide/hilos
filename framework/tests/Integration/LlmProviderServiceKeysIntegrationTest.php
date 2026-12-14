<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\Exception\ActionViewModeException;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageResender;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Source\SourceMirrorSubscriberInterface;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\Table\DTO\TableFacetCountsSignalData;
use Hilos\Core\Table\DTO\TableViewportDeltaDTO;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceOperations;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\DaemonSection\DTO\IntegrationsEnvPortionSignalData;
use Hilos\DaemonSection\IntegrationsEnvNodePresence;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\LlmProviderKey;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Integrations\ServiceKey\ClusterServiceKeyPresence;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalog;
use Hilos\Integrations\ServiceKey\ServiceKeyResetInfo;
use Hilos\Integrations\ServiceKey\ServiceKeySource;
use Hilos\LLM\Routing\LlmProvider;
use Hilos\LLM\Routing\LlmRouter;
use Hilos\Moderation\ModerationLlmConstants;
use Hilos\Moderation\ModerationSettingsCatalog;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsSecretsPage;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsOverviewData;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetActionDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetInfoActionDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetInfoReplyDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeySetActionDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTableRow;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Users\AccountStandingResolver;
use RuntimeException;

/** Commits real page actions and delivers their facts to the existing Integrations subscribers. */
final class LlmProviderServiceKeysIntegrationTest extends FrameworkIntegrationTestCase implements SourceChangeSubscriberInterface
{
    private const array TABLES = ['hilos_user', 'hilos_setting', 'hilos_user_merge', 'hilos_account_deletion', LlmProviderKey::_table];
    private const string ADMIN = 'service-keys-admin';
    private const string FILTERED = 'filtered-service-keys';
    private const string OVERVIEW = 'integrations-overview';
    private const string FIRST = 'fixture-first-model-key';
    private const string REPLACEMENT = 'fixture-replacement-model-key';
    private const string EXTERNAL_ENV = 'fixture-external-env-key';
    private const string OPENAI_ENV = 'fixture-openai-env-key';

    private ?HilosDbContext $previousDb = null;
    private ?SignalRouter $previousRouter = null;
    private ?TableContext $previousTable = null;
    private ?BrowserContext $previousBrowser = null;
    private ?SettingsAccessor $previousSettings = null;
    /** @var class-string<Hilos> */
    private string $previousFacade = Hilos::class;
    /** @var array<string, string|false> */
    private array $previousEnv = [];
    /** @var list<string> */
    private array $createdTables = [];
    /** @var list<SourceChange> */
    private array $changes = [];
    private PageSignalRouter $router;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousRouter = Hilos::$sr;
        $this->previousTable = Hilos::$table;
        $this->previousBrowser = Hilos::$browser;
        $this->previousSettings = Hilos::$setting;
        $this->previousFacade = Hilos::appClass();
        foreach ([
            EnvConstants::LLM_EXTERNAL_API_KEY->name => self::EXTERNAL_ENV,
            EnvConstants::LLM_OPENAI_API_KEY->name => '',
            EnvConstants::LLM_CLAUDE_API_KEY->name => '',
            EnvConstants::HILOS_MODERATION_TEXT_PROVIDER->name => LlmProvider::OPENAI->value,
            EnvConstants::HILOS_MODERATION_IMAGE_PROVIDER->name => LlmProvider::LOCAL->value,
        ] as $key => $value) {
            $this->previousEnv[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        foreach (self::TABLES as $table) {
            self::runStub($table);
            $this->createdTables[] = $table;
        }
        Schema::reset();
        Schema::initialize();
        Hilos::$db = new class extends HilosDbContext {
        };
        Hilos::$db->configure();
        Hilos::$sr = new class extends SignalRouter {
            protected function hilosClass(): string
            {
                return LlmProviderServiceKeysTestHilos::class;
            }
        };
        Hilos::$setting = new SettingsAccessor();
        Hilos::$table = new LlmProviderServiceKeysTestTables();
        Hilos::$table->configure();
        LlmProviderServiceKeysTestHilos::initBrowser(new IdentityTestBrowser(1, true));

        TruthSourceRegistry::register(
            HilosDbContext::llmProviderKeys,
            TruthSourceKeys::all(),
            HilosAgentType::HILOS_INDEX,
            new TruthSourceOperations(TruthSourceOperation::Add, TruthSourceOperation::Update),
        );
        TruthSourceRegistry::register(
            HilosDbContext::settings,
            TruthSourceKeys::all(),
            HilosAgentType::HILOS_SETTINGS_LIBRARY,
            new TruthSourceOperations(TruthSourceOperation::Add, TruthSourceOperation::Update),
        );
        AccountStandingResolver::forgetAll();
        $this->router = new PageSignalRouter(
            new HilosPageFactory(new LlmProviderServiceKeysTestIndex(), LlmProviderServiceKeysTestHilos::class),
            new ActionRouteConfig(LlmProviderServiceKeysTestHilos::getPageActionRoutes()),
        );
        $port = $this->createStub(PageResender::class);
        $port->method('resendPage')->willReturnCallback($this->router->resendPage(...));
        Hilos::$browser->bindPageResender($port);
        SourceChangeBus::reset();
        SourceChangeBus::subscribe($this);
    }

    protected function tearDown(): void
    {
        try {
            SourceChangeBus::reset();
            ClusterServiceKeyPresence::forget();
            AccountStandingResolver::forgetAll();
            TruthSourceRegistry::unregisterAgent(HilosAgentType::HILOS_INDEX);
            TruthSourceRegistry::unregisterAgent(HilosAgentType::HILOS_SETTINGS_LIBRARY);
            Hilos::$db = $this->previousDb;
            Hilos::$sr = $this->previousRouter;
            Hilos::$table = $this->previousTable;
            Hilos::$setting = $this->previousSettings;
            $this->previousFacade::initBrowser($this->previousBrowser);
            if ($this->previousBrowser === null) {
                Hilos::resetBrowser();
            }
            foreach ($this->previousEnv as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
            foreach (array_reverse($this->createdTables) as $table) {
                self::runStub($table, down: true);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        $this->changes[] = $change;
        Hilos::$browser->record($change);
    }

    public function testSetAndReplaceRefreshTheTableAndOverviewAfterCommit(): void
    {
        $code = EnvConstants::LLM_OPENAI_API_KEY->name;
        $table = HilosIntegrationsServiceKeysTable::TABLE;
        $page = LlmProviderServiceKeysTestPage::PAGE;
        $filter = HilosIntegrationsServiceKeysTable::FILTER_SOURCE;
        $source = HilosIntegrationsServiceKeysTableRow::source;
        $facets = [$filter => [ServiceKeySource::NONE->value, ServiceKeySource::HERE->value, ServiceKeySource::ENV->value]];
        $opening = $this->subscribe(self::ADMIN, $page, [$table => new TableWindowDescriptorDTO(facets: $facets, rendered: [$source])]);
        $this->subscribe(self::FILTERED, $page, [$table => new TableWindowDescriptorDTO(
            filter: [TableConstants::FILTER_KEY_SEARCH => $code, $filter => ServiceKeySource::NONE->value],
            rendered: [$source],
        )]);
        $overview = $this->overview($this->subscribe(self::OVERVIEW, LlmProviderServiceKeysTestOverview::PAGE));
        $modelRows = array_column($opening->payload->windows[$table]['rows'], PagePayload::slots);
        $modelsByCode = array_column(
            array_column($modelRows, HilosIntegrationsServiceKeysTable::ROW_SLOT),
            null,
            HilosIntegrationsServiceKeysTableRow::code,
        );
        self::assertSame(ServiceKeySource::NONE->value, $modelsByCode[$code][$source]);
        self::assertSame(ServiceKeySource::ENV->value, $modelsByCode[EnvConstants::LLM_EXTERNAL_API_KEY->name][$source]);
        foreach ([$code, EnvConstants::LLM_EXTERNAL_API_KEY->name, EnvConstants::LLM_CLAUDE_API_KEY->name] as $modelCode) {
            self::assertTrue($modelsByCode[$modelCode][HilosIntegrationsServiceKeysTableRow::settable]);
        }

        $this->assertSuccessfulSet('  ' . self::FIRST . '  ', self::FIRST, created: true);
        $frames = $this->flush();
        $updated = $this->frame($frames, SignalTypeConstants::TABLE_VIEWPORT_DELTA, self::ADMIN);
        self::assertInstanceOf(TableViewportDeltaDTO::class, $updated);
        self::assertSame(TableViewportDeltaDTO::KIND_ROW_UPDATED, $updated->kind);
        self::assertSame($code, $updated->rowKey);
        self::assertSame(ServiceKeySource::HERE->value, $updated->row[PagePayload::slots][HilosIntegrationsServiceKeysTable::ROW_SLOT][$source]);
        $removed = $this->frame($frames, SignalTypeConstants::TABLE_VIEWPORT_DELTA, self::FILTERED);
        self::assertInstanceOf(TableViewportDeltaDTO::class, $removed);
        self::assertSame(TableViewportDeltaDTO::KIND_ROW_REMOVED, $removed->kind);
        self::assertSame(TableViewportDeltaDTO::REASON_LEFT_SET, $removed->reason);
        self::assertSame($code, $removed->rowKey);

        $counts = $this->frame($frames, SignalTypeConstants::TABLE_FACET_COUNTS, self::ADMIN);
        self::assertInstanceOf(TableFacetCountsSignalData::class, $counts);
        self::assertSame(1, $counts->facets->filters[$filter][TableConstants::FACET_KEY_OPTIONS][ServiceKeySource::HERE->value]->count);
        self::assertSame(1, $counts->facets->filters[$filter][TableConstants::FACET_KEY_OPTIONS][ServiceKeySource::ENV->value]->count);
        $overview[HilosIntegrationsOverviewData::NOT_SET]--;
        $response = $this->frame($frames, SignalTypeConstants::PAGE_RESPONSE, self::OVERVIEW);
        self::assertInstanceOf(PageResponseSignalData::class, $response);
        self::assertSame($overview, $this->overview($response));

        $llm = new LlmRouter();
        $active = $llm->resolve(ModerationLlmConstants::PROFILE_TEXT);
        self::assertSame(self::FIRST, $active->apiKey);
        $this->assertSuccessfulSet(self::REPLACEMENT, self::REPLACEMENT, created: false);
        self::assertSame(self::REPLACEMENT, $llm->resolve(ModerationLlmConstants::PROFILE_TEXT)->apiKey);
        self::assertSame(self::FIRST, $active->apiKey);
        $frames = $this->flush();
        $response = $this->frame($frames, SignalTypeConstants::PAGE_RESPONSE, self::OVERVIEW);
        self::assertInstanceOf(PageResponseSignalData::class, $response);
        self::assertSame($overview, $this->overview($response));
        self::assertSame(ServiceKeySource::ENV, (new ServiceKeyCatalog())->row(EnvConstants::LLM_EXTERNAL_API_KEY->name)?->source);
        self::assertNull(Hilos::$db->llmProviderKeys->readApiKey(LlmProvider::EXTERNAL));

        $picture = ClusterServiceKeyPresence::applyPortion(new IntegrationsEnvPortionSignalData(true, [
            new IntegrationsEnvNodePresence('a', [EnvConstants::LLM_EXTERNAL_API_KEY->name]),
            new IntegrationsEnvNodePresence('b', []),
        ]));
        $row = (new ServiceKeyCatalog())->row($code);
        self::assertNotNull($row);
        $projected = HilosIntegrationsServiceKeysTable::rowFor($row, $picture);
        self::assertSame(ServiceKeySource::HERE->value, $projected->source);
        self::assertNull($projected->envPresence);

        putenv($code . '=' . self::OPENAI_ENV);
        self::assertSame(self::OPENAI_ENV, $llm->resolveBase(ModerationLlmConstants::PROFILE_TEXT)->apiKey);
        self::assertSame(self::REPLACEMENT, $llm->resolve(ModerationLlmConstants::PROFILE_TEXT)->apiKey);
        self::assertEquals(ServiceKeyResetInfo::withOverride(ServiceKeySource::ENV, null), $this->preview($code));
        $this->assertSuccessfulReset($code, ServiceKeySource::ENV, warningShown: false);
        self::assertSame(ServiceKeySource::ENV, (new ServiceKeyCatalog())->row($code)?->source);
        self::assertSame(self::OPENAI_ENV, $llm->resolve(ModerationLlmConstants::PROFILE_TEXT)->apiKey);
        $cleared = $this->frame($this->flush(), SignalTypeConstants::TABLE_VIEWPORT_DELTA, self::ADMIN);
        self::assertInstanceOf(TableViewportDeltaDTO::class, $cleared);
        self::assertSame(TableViewportDeltaDTO::KIND_ROW_UPDATED, $cleared->kind);
        self::assertSame($code, $cleared->rowKey);
        self::assertSame(ServiceKeySource::ENV->value, $cleared->row[PagePayload::slots][HilosIntegrationsServiceKeysTable::ROW_SLOT][$source]);
    }

    public function testACommittedModelKeyChangeRecoversTheFailedFirstServiceKeysAnswer(): void
    {
        $page = LlmProviderServiceKeysTestPage::PAGE;
        $table = HilosIntegrationsServiceKeysTable::TABLE;
        $source = HilosIntegrationsServiceKeysTableRow::source;
        self::runStub(LlmProviderKey::_table, down: true);
        $subscribe = new WebSocketPageSubscribeSignalDTO(
            self::ADMIN, $page, tableWindows: [$table => new TableWindowDescriptorDTO(rendered: [$source])],
        );
        Hilos::$sr->subscribeToPage($page, $subscribe);
        Hilos::$sr->bindPageAgent(self::ADMIN, $page, HilosAgentType::HILOS_INDEX, null);
        $this->asIndex(fn () => $this->router->dispatchPageSubscribe($subscribe, 'websocket', $page));
        self::assertInstanceOf(
            PageSubscriptionErrorSignalData::class,
            $this->frame($this->signals(), SignalConstants::SUBSCRIPTION_PAGE_ERROR, self::ADMIN),
        );
        self::assertTrue(Hilos::$sr->hasPageDeliveryFailure(self::ADMIN));

        self::runStub(LlmProviderKey::_table);
        Hilos::$browser->record(SourceChange::dbCleared(HilosDbContext::llmProviderKeys));
        self::assertSame([], $this->flush());

        $this->assertSuccessfulSet(self::FIRST, self::FIRST, created: true);
        $frames = $this->flush();
        self::assertCount(1, $frames);
        $response = $this->frame($frames, SignalTypeConstants::PAGE_RESPONSE, self::ADMIN);
        self::assertInstanceOf(PageResponseSignalData::class, $response);
        self::assertArrayHasKey($table, $response->payload->windows);
        self::assertFalse(Hilos::$sr->hasPageDeliveryFailure(self::ADMIN));

        $overview = $this->overview($this->subscribe(self::OVERVIEW, LlmProviderServiceKeysTestOverview::PAGE));
        $code = EnvConstants::LLM_OPENAI_API_KEY->name;
        $this->assertSuccessfulReset($code, ServiceKeySource::NONE, warningShown: true);
        $frames = $this->flush();
        $delta = $this->frame($frames, SignalTypeConstants::TABLE_VIEWPORT_DELTA, self::ADMIN);
        self::assertInstanceOf(TableViewportDeltaDTO::class, $delta);
        self::assertSame(TableViewportDeltaDTO::KIND_ROW_UPDATED, $delta->kind);
        self::assertSame($code, $delta->rowKey);
        self::assertSame(ServiceKeySource::NONE->value, $delta->row[PagePayload::slots][HilosIntegrationsServiceKeysTable::ROW_SLOT][$source]);
        $overview[HilosIntegrationsOverviewData::NOT_SET]++;
        $response = $this->frame($frames, SignalTypeConstants::PAGE_RESPONSE, self::OVERVIEW);
        self::assertInstanceOf(PageResponseSignalData::class, $response);
        self::assertSame($overview, $this->overview($response));
    }

    public function testResetWarningFollowsBothRolesAndStaleConfirmationKeepsTheOverride(): void
    {
        $code = EnvConstants::LLM_EXTERNAL_API_KEY->name;
        $warning = 'Moderation checks configured to use OpenAI-compatible service will become unavailable.';
        $stale = 'This key has changed. Check the reset details again.';
        putenv($code . '=');
        $this->assertSuccessfulSet(self::REPLACEMENT, self::REPLACEMENT, created: true);
        $this->dispatch(new HilosIntegrationsServiceKeySetActionDTO($code, self::FIRST));
        $this->setRoleProvider(ModerationSettingsCatalog::TEXT_PROVIDER, LlmProvider::EXTERNAL);

        self::assertEquals(ServiceKeyResetInfo::withOverride(ServiceKeySource::NONE, $warning), $this->preview($code));
        $this->setRoleProvider(ModerationSettingsCatalog::TEXT_PROVIDER, LlmProvider::LOCAL);
        $this->setRoleProvider(ModerationSettingsCatalog::IMAGE_PROVIDER, LlmProvider::EXTERNAL);
        self::assertEquals(ServiceKeyResetInfo::withOverride(ServiceKeySource::NONE, $warning), $this->preview($code));
        $this->setRoleProvider(ModerationSettingsCatalog::IMAGE_PROVIDER, LlmProvider::LOCAL);
        $unselected = $this->preview($code);
        self::assertEquals(ServiceKeyResetInfo::withOverride(ServiceKeySource::NONE, null), $unselected);

        // The confirmation is still open when a key becomes available in the environment.
        putenv($code . '=' . self::EXTERNAL_ENV);
        $this->assertRefused($this->dispatch(new HilosIntegrationsServiceKeyResetActionDTO($code, $unselected->afterSource, false)), $stale);
        self::assertSame(self::FIRST, $this->storedKey(LlmProvider::EXTERNAL));
        self::assertSame([], $this->changes);
        putenv($code . '=');
        // Moderation selects this provider after the preview showed no warning.
        $this->setRoleProvider(ModerationSettingsCatalog::TEXT_PROVIDER, LlmProvider::EXTERNAL);
        $this->assertRefused($this->dispatch(new HilosIntegrationsServiceKeyResetActionDTO($code, $unselected->afterSource, false)), $stale);
        self::assertSame(self::FIRST, $this->storedKey(LlmProvider::EXTERNAL));
        self::assertSame(self::REPLACEMENT, $this->storedKey());
        self::assertSame([], $this->changes);
        self::assertSame([], $this->flush());

        $this->assertSuccessfulReset($code, ServiceKeySource::NONE, warningShown: true, provider: LlmProvider::EXTERNAL);
        $this->assertRefused($this->dispatch(new HilosIntegrationsServiceKeyResetActionDTO($code, ServiceKeySource::NONE, true)), $stale);
        self::assertNull($this->storedKey(LlmProvider::EXTERNAL));
        self::assertSame(self::REPLACEMENT, $this->storedKey());
        self::assertSame([], $this->changes);
    }

    public function testAnAlreadyClearedRowDoesNotAnnounceAnotherWrite(): void
    {
        $this->assertSuccessfulSet(self::FIRST, self::FIRST, created: true);
        $code = EnvConstants::LLM_OPENAI_API_KEY->name;
        $this->assertSuccessfulReset($code, ServiceKeySource::NONE, warningShown: true);
        $this->flush();
        $item = Hilos::$db->llmProviderKeys[LlmProvider::OPENAI->value];
        try {
            $this->asIndex(static fn () => Database::transaction(LlmProviderKey::getDatabaseName(), $item->actions->clearApiKeyOverride(...)));
            self::fail('A second update must refuse to clear the same override.');
        } catch (ItemNotFoundForUpdateException) {
            self::assertNull($this->storedKey());
            self::assertSame([], $this->changes);
            self::assertSame([], $this->flush());
        }
    }

    public function testThePageExplainsMissingOverridesAndAnOrdinaryViewerCanOnlyReadThePreview(): void
    {
        $code = EnvConstants::LLM_OPENAI_API_KEY->name;
        $this->assertRefused($this->set('  '), 'An empty value does not set the key.');
        self::assertEquals(
            ServiceKeyResetInfo::withoutOverride(ServiceKeySource::NONE, 'This key has no configured value.'),
            $this->preview($code),
        );
        self::assertEquals(
            ServiceKeyResetInfo::withoutOverride(ServiceKeySource::ENV, 'This key comes from the environment. No local override is stored.'),
            $this->preview(EnvConstants::LLM_EXTERNAL_API_KEY->name),
        );
        $this->assertSuccessfulSet(self::FIRST, self::FIRST, created: true);
        $this->flush();

        LlmProviderServiceKeysTestHilos::initBrowser(new class (2, false) extends IdentityTestBrowser {
            public function isAdminViewModeViewer(PageAccessLevel $level, string $acceptKey): bool
            {
                return $level === PageAccessLevel::ADMIN;
            }
        });
        $this->subscribe(self::ADMIN, LlmProviderServiceKeysTestPage::PAGE);
        self::assertEquals(
            ServiceKeyResetInfo::withOverride(ServiceKeySource::NONE, 'Moderation checks configured to use OpenAI will become unavailable.'),
            $this->preview($code),
        );
        foreach ([$this->set(self::REPLACEMENT), $this->dispatch(new HilosIntegrationsServiceKeyResetActionDTO(
            $code, ServiceKeySource::NONE, true,
        ))] as $errors) {
            self::assertCount(1, $errors);
            $reply = $this->frame($errors, SignalConstants::ACTION_ERROR, self::ADMIN);
            self::assertInstanceOf(PageActionErrorSignalData::class, $reply);
            self::assertSame(ActionViewModeException::ERROR_CODE, $reply->errorCode);
        }
        self::assertSame(self::FIRST, $this->storedKey());
        self::assertSame([], $this->changes);
        self::assertSame([], $this->flush());
    }

    public function testAProjectWithoutModerationListsTheEnvKeyEvenWhenProviderStorageIsUnavailable(): void
    {
        self::runStub(LlmProviderKey::_table, down: true);
        Hilos::initBrowser(new IdentityTestBrowser(1, true));

        $row = (new ServiceKeyCatalog())->row(EnvConstants::LLM_EXTERNAL_API_KEY->name);
        self::assertNotNull($row);
        self::assertFalse($row->settable);
        self::assertSame(ServiceKeySource::ENV, $row->source);
    }

    public function testAWriteThatRollsBackSendsOnlyASafeRefusal(): void
    {
        $this->assertSuccessfulSet(self::FIRST, self::FIRST, created: true);
        $this->flush();
        $this->subscribe(self::ADMIN, LlmProviderServiceKeysTestPage::PAGE);
        $this->subscribe(self::OVERVIEW, LlmProviderServiceKeysTestOverview::PAGE);
        SourceChangeBus::subscribe(new class implements SourceMirrorSubscriberInterface {
            public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
            {
                throw new RuntimeException('Fixture mirror is unavailable.');
            }
        });

        $this->assertRefused($this->set(self::REPLACEMENT), 'The model provider API key could not be saved.');
        self::assertSame(self::FIRST, $this->storedKey());
        self::assertSame([], $this->changes);
        self::assertSame([], $this->flush());
    }

    public function testUnavailableStorageOnAModerationInstallationRefusesTheCatalogRead(): void
    {
        self::runStub(LlmProviderKey::_table, down: true);
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Could not read the stored API key for LLM provider');
        (new ServiceKeyCatalog())->row(EnvConstants::LLM_EXTERNAL_API_KEY->name);
    }

    private function preview(string $code): ServiceKeyResetInfo
    {
        $signals = $this->dispatch(new HilosIntegrationsServiceKeyResetInfoActionDTO($code));
        self::assertCount(1, $signals);
        $ack = $this->frame($signals, SignalConstants::ACTION_SUCCESS, self::ADMIN);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $ack);
        self::assertSame(self::ADMIN, $ack->requestId);
        self::assertNotNull($ack->reply);

        return HilosIntegrationsServiceKeyResetInfoReplyDTO::fromArray($ack->reply)->info;
    }

    private function assertSuccessfulReset(
        string $code,
        ServiceKeySource $afterSource,
        bool $warningShown,
        LlmProvider $provider = LlmProvider::OPENAI,
    ): void {
        $signals = $this->dispatch(new HilosIntegrationsServiceKeyResetActionDTO($code, $afterSource, $warningShown));
        self::assertCount(2, $signals);
        $sync = $signals[0];
        self::assertSame(SignalConstants::DB_SYNC_UPDATED, $sync->signalName->getName());
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $sync->data);
        self::assertSame($provider->value, $sync->data->idString);
        self::assertSame([], $sync->data->row);
        $ack = $this->frame($signals, SignalConstants::ACTION_SUCCESS, self::ADMIN);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $ack);
        self::assertSame(self::ADMIN, $ack->requestId);
        self::assertNull($ack->reply);
        self::assertNull($this->storedKey($provider));
        self::assertCount(1, $this->changes);
        $change = array_shift($this->changes);
        self::assertSame($sync->data->idString, $change->sourceId);
        self::assertSame([], $change->row);
    }

    private function assertSuccessfulSet(string $value, string $stored, bool $created): void
    {
        $signals = $this->set($value);
        self::assertCount(2, $signals);
        $sync = $signals[0];
        self::assertSame($created ? SignalConstants::DB_SYNC_CREATED : SignalConstants::DB_SYNC_UPDATED, $sync->signalName->getName());
        self::assertInstanceOf($created ? DbSyncCreatedSignalData::class : DbSyncUpdatedSignalData::class, $sync->data);
        self::assertSame(LlmProvider::OPENAI->value, $sync->data->idString);
        self::assertSame($created ? [LlmProviderKey::provider => LlmProvider::OPENAI->value] : [], $sync->data->row);
        $ack = $this->frame($signals, SignalConstants::ACTION_SUCCESS, self::ADMIN);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $ack);
        self::assertSame(self::ADMIN, $ack->requestId);
        self::assertSame($stored, $this->storedKey());
        self::assertCount(1, $this->changes);
        self::assertSame($sync->data->row, array_shift($this->changes)->row);
    }

    private function assertRefused(array $signals, string $reason): void
    {
        self::assertCount(1, $signals);
        $reply = $this->frame($signals, SignalConstants::ACTION_ERROR, self::ADMIN);
        self::assertInstanceOf(PageActionErrorSignalData::class, $reply);
        self::assertStringContainsString($reason, $reply->reason);
        self::assertSame(self::ADMIN, $reply->requestId);
    }

    private function subscribe(string $acceptKey, string $page, array $windows = []): PageResponseSignalData
    {
        $subscribe = new WebSocketPageSubscribeSignalDTO($acceptKey, $page, tableWindows: $windows);
        Hilos::$sr->subscribeToPage($page, $subscribe);
        Hilos::$sr->bindPageAgent($acceptKey, $page, HilosAgentType::HILOS_INDEX, null);
        $this->asIndex(fn () => $this->router->dispatchPageSubscribe($subscribe, 'websocket', $page));
        $response = $this->frame($this->signals(), SignalTypeConstants::PAGE_RESPONSE, $acceptKey);
        self::assertInstanceOf(PageResponseSignalData::class, $response);

        return $response;
    }

    private function overview(PageResponseSignalData $response): array
    {
        return $response->payload->data[HilosIntegrationsOverviewData::DATA][HilosIntegrationsOverviewData::SERVICE_KEYS];
    }

    private function storedKey(LlmProvider $provider = LlmProvider::OPENAI): ?string
    {
        return Database::sql(
            'SELECT api_key FROM hilos_llm_provider_key WHERE provider = ?',
            [$provider->value],
        )->rows()[0][LlmProviderKey::api_key] ?? null;
    }

    private function set(string $value): array
    {
        return $this->dispatch(new HilosIntegrationsServiceKeySetActionDTO(EnvConstants::LLM_OPENAI_API_KEY->name, $value));
    }

    private function setRoleProvider(string $key, LlmProvider $provider): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: HilosAgentType::HILOS_SETTINGS_LIBRARY), static function () use ($key, $provider): void {
            $setting = Hilos::$db->settings[$key] ?? null;
            if ($setting === null) {
                Hilos::$db->settings->actions->add($key, $provider->value, Hilos::$setting->catalog());
            } else {
                $setting->actions->updateValue($provider->value);
            }
        });
        $this->flush();
        $this->changes = [];
    }

    private function dispatch(
        HilosIntegrationsServiceKeySetActionDTO|HilosIntegrationsServiceKeyResetInfoActionDTO|HilosIntegrationsServiceKeyResetActionDTO $dto,
    ): array {
        $data = $dto->toArray();
        if ($dto instanceof HilosIntegrationsServiceKeySetActionDTO) {
            $data[HilosIntegrationsServiceKeySetActionDTO::value] = $dto->value;
        }
        $request = new WebSocketActionSignalDTO(self::ADMIN, $dto->getAction(), $data, self::ADMIN);
        $this->asIndex(fn () => $this->router->dispatchAction($request, 'websocket'));

        return $this->signals();
    }

    private function asIndex(callable $run): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: HilosAgentType::HILOS_INDEX), $run);
    }

    private function flush(): array
    {
        $this->asIndex(static fn () => Hilos::$browser->flushToSignalRouter());

        return $this->signals();
    }

    /** @return list<SignalDTO> Signals captured before they leave the worker */
    private function signals(): array
    {
        $signals = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $wire = json_encode($signal->data->toArray(), JSON_THROW_ON_ERROR);
            foreach ([self::FIRST, self::REPLACEMENT, self::EXTERNAL_ENV, self::OPENAI_ENV] as $secret) {
                self::assertStringNotContainsString($secret, $wire);
            }
            $signals[] = $signal;
        }

        return $signals;
    }

    private function frame(array $signals, string $name, string $acceptKey): mixed
    {
        foreach ($signals as $signal) {
            $message = $signal->data;
            if ($signal->signalName->getName() === $name && $message instanceof WebSocketSignalData && $message->targetAcceptKey === $acceptKey) {
                return $message->data;
            }
        }

        self::fail("No {$name} frame for {$acceptKey}");
    }

    private static function runStub(string $table, bool $down = false): void
    {
        $name = 'create_' . $table;
        if ($down) {
            $name .= '_down';
        }
        Database::sqlRun((string) file_get_contents(dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/{$name}.sql"));
    }
}

abstract class LlmProviderServiceKeysTestHilos extends Hilos
{
    public const array PAGES = [
        LlmProviderServiceKeysTestPage::PAGE => LlmProviderServiceKeysTestPage::class,
        LlmProviderServiceKeysTestOverview::PAGE => LlmProviderServiceKeysTestOverview::class,
    ];

    public const array PAGE_TABLES = [
        LlmProviderServiceKeysTestPage::PAGE => [HilosIntegrationsServiceKeysTable::TABLE => []],
    ];

    protected const array FEATURES = [HilosFeature::MODERATION];
}

final class LlmProviderServiceKeysTestIndex extends AbstractHilosIndexAgent
{
}

final class LlmProviderServiceKeysTestPage extends AbstractHilosIntegrationsSecretsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class LlmProviderServiceKeysTestOverview extends AbstractHilosIntegrationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class LlmProviderServiceKeysTestTables extends TableContext
{
    public function configure(): void
    {
        $this->register(HilosIntegrationsServiceKeysTable::TABLE, new HilosIntegrationsServiceKeysTable());
    }
}
