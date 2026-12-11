<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Tables\Integrations;

use Hilos\AdminViewMode\WireField;
use Hilos\Auth\AuthMethodKey;
use Hilos\Auth\OAuth\OAuthProviderDescriptor;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Cluster\ClusterContext;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\DTO\TableViewportDeltaDTO;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\Table\DTO\TableWindowSignalData;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\Table\TableConstants;
use Hilos\DaemonSection\DTO\DaemonPictureWatchSignalData;
use Hilos\DaemonSection\DTO\IntegrationsEnvPortionSignalData;
use Hilos\DaemonSection\IntegrationsEnvNodePresence;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\OAuthProvider as EntityOAuthProvider;
use Hilos\Database\Object\Item\OAuthProvider as ObjectOAuthProvider;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\View\Collection\AccountDeletions;
use Hilos\Database\View\Collection\OAuthProviders;
use Hilos\Database\View\Collection\UserMerges;
use Hilos\Database\View\Collection\Users;
use Hilos\Database\View\Item\OAuthProvider;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Integrations\ServiceKey\ClusterServiceKeyPresence;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalog;
use Hilos\Integrations\ServiceKey\ServiceKeyRow;
use Hilos\Integrations\ServiceKey\ServiceKeySource;
use Hilos\Pages\AbstractHilosSettingsPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonEnvMismatchPage;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsSecretsPage;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableViewportSignalDTO;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;
use Hilos\Tests\Unit\Integrations\ServiceKey\ServiceKeyTestMailRegistry;
use Hilos\Tests\Unit\Integrations\ServiceKey\ServiceKeyTestRouter;
use Hilos\Users\AccountStandingResolver;
use PHPUnit\Framework\TestCase;
use stdClass;

final class HilosIntegrationsServiceKeysTableTest extends TestCase
{
    private const int GOOGLE_ROW_ID = 1;
    private const string ENV_VALUE = 'configured-mail-user';
    private const string EXTERNAL_KEY = 'configured-compatible-model-key';
    private const string OPENAI_KEY = 'configured-openai-model-key';
    private const string PROVIDER_SECRET = 'configured-google-secret';

    private ?HilosDbContext $previousDb;
    private ?SettingsAccessor $previousSettings;
    private ?EnvAccessor $previousEnv;
    private ?BrowserContext $previousBrowser;
    private ?ClusterContext $previousCluster;
    private ?SignalRouter $previousRouter;
    private ?TableContext $previousTable;
    /** @var class-string<Hilos> Facade bound before the test */
    private string $previousFacade;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousSettings = Hilos::$setting;
        $this->previousEnv = Hilos::$env;
        $this->previousBrowser = Hilos::$browser;
        $this->previousCluster = Hilos::$cluster;
        $this->previousRouter = Hilos::$sr;
        $this->previousTable = Hilos::$table;
        $this->previousFacade = Hilos::appClass();
        AccountStandingResolver::forgetAll();
        Hilos::$setting = null;
        Hilos::$cluster = null;
        Hilos::$sr = new ServiceKeyTestRouter();
        ServiceKeysTableTestHilos::initBrowser();

        $env = $this->getMockBuilder(EnvAccessor::class)->onlyMethods(['effectiveValueFor'])->getMock();
        $env->method('effectiveValueFor')->willReturnCallback(
            static fn(string $key): string|bool => match ($key) {
                EnvConstants::CLUSTER_ENABLED->name => true,
                EnvConstants::MAIL_SMTP_USERNAME->name => self::ENV_VALUE,
                EnvConstants::LLM_EXTERNAL_API_KEY->name => self::EXTERNAL_KEY,
                EnvConstants::LLM_OPENAI_API_KEY->name => self::OPENAI_KEY,
                // external-boundary: the env accessor returns an empty string for an unset optional key
                default => '',
            },
        );
        Hilos::$env = $env;
        $this->mountGoogleRow(true);
    }

    protected function tearDown(): void
    {
        AccountStandingResolver::forgetAll();
        Hilos::$db = $this->previousDb;
        Hilos::$setting = $this->previousSettings;
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$sr = $this->previousRouter;
        Hilos::$table = $this->previousTable;
        foreach (ClusterServiceKeyPresence::viewerKeys() as $acceptKey) {
            ClusterServiceKeyPresence::removeViewer($acceptKey);
        }
        ClusterServiceKeyPresence::forget();
        $this->previousFacade::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        parent::tearDown();
    }

    public function testTheOpeningWindowProjectsEveryCatalogRowInAscendingLabelOrder(): void
    {
        $table = new HilosIntegrationsServiceKeysTable();
        $catalog = (new ServiceKeyCatalog())->rows();
        usort($catalog, static fn(ServiceKeyRow $a, ServiceKeyRow $b): int => strnatcasecmp($a->label, $b->label));
        $openingSort = $table->defaultSort();
        $snapshot = $table->getPage(new TableQueryDTO(limit: $table->windowSize(), sort: $openingSort));

        self::assertSame(25, $table->windowSize());
        self::assertEquals(TableSortOrderDTO::of(new TableSortDTO('label', TableConstants::ORDER_ASC)), $openingSort);
        self::assertCount(count($catalog), $snapshot->rows);
        foreach ($snapshot->rows as $index => $row) {
            $key = $catalog[$index];
            self::assertSame($key->code, $row->getRowKey());
            self::assertEquals([
                BrowserPageSignalData::rowKey => $key->code,
                BrowserPageSignalData::sources => ['key' => [
                    'code' => $key->code,
                    'label' => $key->label,
                    'service' => $key->service,
                    'sectionPage' => $key->section?->page,
                    'sectionParams' => (object) ($key->section?->params ?? []),
                    'sectionLabel' => $key->section?->label,
                    'section' => match ($key->section?->page) {
                        HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION => HilosPageConstants::HILOS_COMMUNICATIONS,
                        HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER => HilosPageConstants::HILOS_SECURITY,
                        HilosPageConstants::HILOS_SETTINGS => HilosPageConstants::HILOS_SETTINGS,
                        default => 'none',
                    },
                    'source' => $key->source->value,
                    'settable' => $key->settable,
                ]],
            ], $table->browserRow($row));
        }
    }

    public function testSectionParamsIsAJsonObjectAndConfiguredValuesAreAbsent(): void
    {
        $table = new HilosIntegrationsServiceKeysTable();

        foreach ($table->getFullSnapshot()->rows as $row) {
            $json = json_encode($table->browserRow($row), JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString(self::ENV_VALUE, $json);
            self::assertStringNotContainsString(self::PROVIDER_SECRET, $json);

            $fields = json_decode($json, flags: JSON_THROW_ON_ERROR)->sources->key;
            self::assertInstanceOf(stdClass::class, $fields->sectionParams);
            if ($row->getRowKey() === OAuthProviderPreset::GOOGLE->value) {
                self::assertSame(['providerId' => 'google'], (array) $fields->sectionParams);
                self::assertTrue($fields->settable);
            }
            if ($row->getRowKey() === EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name) {
                self::assertSame([], (array) $fields->sectionParams);
                self::assertNull($fields->sectionPage);
                self::assertNull($fields->sectionLabel);
                self::assertSame('none', $fields->section);
                self::assertFalse($fields->settable);
            }
        }
    }

    public function testModelProviderRowsExposeSourceAndSettingsWithoutKeyValues(): void
    {
        $table = new HilosIntegrationsServiceKeysTable();
        $query = new TableQueryDTO(search: 'llm_', sort: $table->defaultSort());
        $rows = $table->getPage($query)->rows;

        self::assertSame([
            EnvConstants::LLM_CLAUDE_API_KEY->name,
            EnvConstants::LLM_OPENAI_API_KEY->name,
            EnvConstants::LLM_EXTERNAL_API_KEY->name,
        ], array_map(static fn($row): string => $row->getRowKey(), $rows));

        $sources = [];
        foreach ($rows as $row) {
            $json = json_encode($table->browserRow($row), JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString(self::EXTERNAL_KEY, $json);
            self::assertStringNotContainsString(self::OPENAI_KEY, $json);

            $fields = json_decode($json, flags: JSON_THROW_ON_ERROR)->sources->key;
            self::assertSame(HilosPageConstants::HILOS_SETTINGS, $fields->sectionPage);
            self::assertSame(HilosPageConstants::HILOS_SETTINGS, $fields->section);
            self::assertSame('Settings', $fields->sectionLabel);
            self::assertInstanceOf(stdClass::class, $fields->sectionParams);
            self::assertSame([], (array) $fields->sectionParams);
            self::assertFalse($fields->settable);
            $sources[$fields->code] = $fields->source;
        }

        self::assertSame([
            EnvConstants::LLM_CLAUDE_API_KEY->name => ServiceKeySource::NONE->value,
            EnvConstants::LLM_OPENAI_API_KEY->name => ServiceKeySource::ENV->value,
            EnvConstants::LLM_EXTERNAL_API_KEY->name => ServiceKeySource::ENV->value,
        ], $sources);
    }

    public function testFilterValuesAreExactAndEmptyFiltersLeaveTheRows(): void
    {
        self::assertSame(
            [EnvConstants::MAIL_SMTP_USERNAME->name],
            $this->keys(new TableQueryDTO(filter: [
                'source' => 'env',
                'section' => HilosPageConstants::HILOS_COMMUNICATIONS,
            ])),
        );
        self::assertSame(
            [OAuthProviderPreset::GOOGLE->value, OAuthProviderPreset::GITHUB->value],
            $this->keys(new TableQueryDTO(filter: ['source' => '', 'section' => HilosPageConstants::HILOS_SECURITY])),
        );
        self::assertSame([], $this->keys(new TableQueryDTO(filter: ['source' => 'en'])));
        self::assertSame(
            $this->keys(new TableQueryDTO()),
            $this->keys(new TableQueryDTO(filter: ['source' => '', 'section' => ''])),
        );
    }

    public function testSearchFindsTheLabelCodeAndServiceAndKeyCanBeSorted(): void
    {
        self::assertSame([EnvConstants::MAIL_SMTP_USERNAME->name], $this->keys(new TableQueryDTO(search: 'smtp username', filter: [
            'section' => HilosPageConstants::HILOS_COMMUNICATIONS,
        ])));
        self::assertSame([EnvConstants::LLM_EXTERNAL_API_KEY->name], $this->keys(new TableQueryDTO(search: 'llm_external')));
        self::assertSame([OAuthProviderPreset::GOOGLE->value], $this->keys(new TableQueryDTO(search: 'sign-in with google')));

        self::assertSame(
            [EnvConstants::MAIL_SMTP_PASSWORD->name, EnvConstants::MAIL_SMTP_USERNAME->name],
            $this->keys(new TableQueryDTO(
                sort: TableSortOrderDTO::of(new TableSortDTO('label')),
                filter: ['section' => HilosPageConstants::HILOS_COMMUNICATIONS],
            )),
        );
        self::assertSame(
            [EnvConstants::MAIL_SMTP_USERNAME->name, EnvConstants::MAIL_SMTP_PASSWORD->name],
            $this->keys(new TableQueryDTO(
                sort: TableSortOrderDTO::of(new TableSortDTO('label', TableConstants::ORDER_DESC)),
                filter: ['section' => HilosPageConstants::HILOS_COMMUNICATIONS],
            )),
        );
    }

    public function testFacetsCountSearchAndOtherFilters(): void
    {
        $table = new HilosIntegrationsServiceKeysTable();
        $counts = $table->facetCounts($table->scopeSearch(new TableQueryDTO(search: 'smtp', filter: [
            'source' => ServiceKeySource::ENV->value,
            'section' => HilosPageConstants::HILOS_COMMUNICATIONS,
        ])), [
            'source' => array_column(ServiceKeySource::cases(), 'value'),
            'section' => [HilosPageConstants::HILOS_COMMUNICATIONS, HilosPageConstants::HILOS_SECURITY, 'none'],
            'label' => ['SMTP username'],
        ]);

        self::assertSame(['source', 'section'], array_keys($counts));
        self::assertSame(2, $counts['source'][TableConstants::FACET_KEY_ANY]->count);
        self::assertTrue($counts['source'][TableConstants::FACET_KEY_ANY]->exact);
        self::assertSame([0, 1, 1], array_column($counts['source'][TableConstants::FACET_KEY_OPTIONS], 'count'));
        self::assertSame(1, $counts['section'][TableConstants::FACET_KEY_ANY]->count);
        self::assertSame([1, 0, 0], array_column($counts['section'][TableConstants::FACET_KEY_OPTIONS], 'count'));
    }

    public function testContainsRowUsesTheWindowFiltersAndSearch(): void
    {
        $table = new HilosIntegrationsServiceKeysTable();
        $query = $table->scopeSearch(new TableQueryDTO(search: 'sign-in with google', filter: [
            'source' => ServiceKeySource::HERE->value,
            'section' => HilosPageConstants::HILOS_SECURITY,
        ]));

        self::assertTrue($table->containsRow(OAuthProviderPreset::GOOGLE->value, $query));
        self::assertFalse($table->containsRow(OAuthProviderPreset::GITHUB->value, $query));
        self::assertFalse($table->containsRow(OAuthProviderPreset::GOOGLE->value, $query->withFilter('source', ServiceKeySource::ENV->value)));
    }

    public function testOAuthFactsRebuildTheDeclaredProviderFromItsCurrentSource(): void
    {
        $table = new HilosIntegrationsServiceKeysTable();
        $change = SourceChange::dbUpdated(HilosDbContext::oauthProviders, (string) self::GOOGLE_ROW_ID, []);

        foreach ([[false, 'none'], [true, 'here']] as [$secretSet, $source]) {
            $this->mountGoogleRow($secretSet);
            $mutation = $table->buildMutationForSourceEvent($change);

            self::assertNotNull($mutation);
            self::assertSame(TableMutationType::Update, $mutation->type);
            self::assertSame(OAuthProviderPreset::GOOGLE->value, $mutation->rowKey);
            self::assertSame($source, $mutation->row->toArray()['source']);
            self::assertTrue($mutation->row->toArray()['settable']);
        }

        self::assertNull($table->buildMutationForSourceEvent(SourceChange::dbUpdated(HilosDbContext::oauthProviders, '2', [
            EntityOAuthProvider::provider_key => AuthMethodKey::OAUTH_PREFIX . 'undeclared',
        ])));
        self::assertNull($table->buildMutationForSourceEvent(SourceChange::dbUpdated(HilosDbContext::oauthProviders, '2', [])));
        self::assertNull($table->buildMutationForSourceEvent(SourceChange::dbUpdated(HilosDbContext::settings, '1', [])));
    }

    public function testEveryWireFieldIsVisibleToAViewer(): void
    {
        self::assertEquals(
            array_fill_keys(
                ['code', 'label', 'service', 'sectionPage', 'sectionParams', 'sectionLabel', 'section', 'source', 'settable',
                    'envPresence', 'daemonMismatchPage'],
                WireField::notPersonal(),
            ),
            (new HilosIntegrationsServiceKeysTable())->wireFields(),
        );
    }

    public function testClusterCountsKeepUnknownRowsInAnyAndOnlyLinkConfirmedDifferences(): void
    {
        Hilos::$cluster = new ClusterContext();
        $table = new HilosIntegrationsServiceKeysTable();
        $key = EnvConstants::MAIL_SMTP_USERNAME->name;
        $query = $table->scopeSearch(new TableQueryDTO(search: $key));
        $fromEnv = $query->withFilter(HilosIntegrationsServiceKeysTable::FILTER_SOURCE, ServiceKeySource::ENV->value);
        $wanted = [HilosIntegrationsServiceKeysTable::FILTER_SOURCE => array_column(ServiceKeySource::cases(), 'value')];
        $pending = $table->getPage($query)->rows[0]->toArray();
        self::assertSame(['state' => 'pending'], $pending['envPresence']);
        self::assertSame(ServiceKeySource::ENV->value, $pending['source']);
        self::assertFalse($table->containsRow($key, $fromEnv));
        $counts = $table->facetCounts($query, $wanted)['source'];
        self::assertSame(1, $counts[TableConstants::FACET_KEY_ANY]->count);
        self::assertSame([0, 0, 0], array_column($counts[TableConstants::FACET_KEY_OPTIONS], 'count'));

        ClusterServiceKeyPresence::applyPortion(new IntegrationsEnvPortionSignalData(true, [
            new IntegrationsEnvNodePresence('a', [$key]),
            new IntegrationsEnvNodePresence('b', null),
            new IntegrationsEnvNodePresence('c', null),
        ]));
        $row = $table->getPage($fromEnv)->rows[0]->toArray();
        self::assertSame(['state' => 'ready', 'setNodes' => 1, 'totalNodes' => 3, 'unansweredNodes' => 2], $row['envPresence']);
        self::assertArrayNotHasKey('daemonMismatchPage', $row);

        ClusterServiceKeyPresence::applyPortion(new IntegrationsEnvPortionSignalData(false, [new IntegrationsEnvNodePresence('b', [])]));
        $row = $table->getPage($fromEnv)->rows[0]->toArray();
        self::assertSame(1, $row['envPresence']['unansweredNodes']);
        self::assertArrayNotHasKey('daemonMismatchPage', $row);
        ServiceKeysTableLiveHilos::initBrowser();
        $row = $table->getPage($fromEnv)->rows[0]->toArray();
        self::assertSame(HilosPageConstants::HILOS_DAEMON_ENV_MISMATCH, $row['daemonMismatchPage']);
        $counts = $table->facetCounts($query, $wanted)['source'];
        self::assertSame([0, 1, 0], array_column($counts[TableConstants::FACET_KEY_OPTIONS], 'count'));

        ClusterServiceKeyPresence::applyPortion(new IntegrationsEnvPortionSignalData(true, [
            new IntegrationsEnvNodePresence('a', []),
        ]));
        $row = $table->getPage($query)->rows[0]->toArray();
        self::assertSame(['state' => 'ready', 'setNodes' => 0, 'totalNodes' => 1, 'unansweredNodes' => 0], $row['envPresence']);
        self::assertSame(ServiceKeySource::NONE->value, $row['source']);
        self::assertFalse($table->containsRow($key, $fromEnv));
    }

    public function testModelProviderRowsHaveIndependentClusterCoverage(): void
    {
        Hilos::$cluster = new ClusterContext();
        $table = new HilosIntegrationsServiceKeysTable();
        $query = new TableQueryDTO(search: 'llm_');
        $external = EnvConstants::LLM_EXTERNAL_API_KEY->name;
        $openai = EnvConstants::LLM_OPENAI_API_KEY->name;
        $claude = EnvConstants::LLM_CLAUDE_API_KEY->name;

        ClusterServiceKeyPresence::applyPortion(new IntegrationsEnvPortionSignalData(true, [
            new IntegrationsEnvNodePresence('a', [$external, $openai]),
            new IntegrationsEnvNodePresence('b', [$external]),
            new IntegrationsEnvNodePresence('c', []),
        ]));
        foreach ($table->getPage($query)->rows as $row) {
            self::assertArrayNotHasKey('daemonMismatchPage', $row->toArray());
        }

        ServiceKeysTableLiveHilos::initBrowser();
        $rows = [];
        foreach ($table->getPage($query)->rows as $row) {
            $rows[$row->getRowKey()] = $table->browserRow($row)['sources']['key'];
        }

        self::assertCount(3, $rows);
        self::assertSame(['state' => 'ready', 'setNodes' => 2, 'totalNodes' => 3, 'unansweredNodes' => 0], $rows[$external]['envPresence']);
        self::assertSame(['state' => 'ready', 'setNodes' => 1, 'totalNodes' => 3, 'unansweredNodes' => 0], $rows[$openai]['envPresence']);
        self::assertSame(['state' => 'ready', 'setNodes' => 0, 'totalNodes' => 3, 'unansweredNodes' => 0], $rows[$claude]['envPresence']);
        self::assertSame(HilosPageConstants::HILOS_DAEMON_ENV_MISMATCH, $rows[$external]['daemonMismatchPage']);
        self::assertSame(HilosPageConstants::HILOS_DAEMON_ENV_MISMATCH, $rows[$openai]['daemonMismatchPage']);
        self::assertArrayNotHasKey('daemonMismatchPage', $rows[$claude]);
    }

    public function testValueChangesInPlaceAndForeignFilterDepartureWaitsForApply(): void
    {
        Hilos::$cluster = new ClusterContext();
        Hilos::$table = new ServiceKeysTableLiveContext();
        Hilos::$table->configure();
        $browser = new ServiceKeysTableLiveBrowser();
        ServiceKeysTableLiveHilos::initBrowser($browser);
        $agent = new ServiceKeysTableLiveIndex();
        $router = new PageSignalRouter(new HilosPageFactory($agent, ServiceKeysTableLiveHilos::class), new ActionRouteConfig());
        $page = HilosPageConstants::HILOS_INTEGRATIONS_SECRETS;
        $table = HilosIntegrationsServiceKeysTable::TABLE;
        $this->mountGoogleRow(false);
        $nodes = [
            new IntegrationsEnvNodePresence('a', [EnvConstants::MAIL_SMTP_PASSWORD->name]),
            new IntegrationsEnvNodePresence('b', []),
            new IntegrationsEnvNodePresence('c', null),
        ];
        $rendered = ['source', 'envPresence', 'daemonMismatchPage'];
        $any = [TableConstants::FILTER_KEY_SEARCH => 'Google'];
        $fromEnv = $any + [HilosIntegrationsServiceKeysTable::FILTER_SOURCE => ServiceKeySource::ENV->value];
        $served = [];
        foreach (['own' => $any, 'other' => $fromEnv] as $acceptKey => $filter) {
            $subscribe = new WebSocketPageSubscribeSignalDTO($acceptKey, $page, tableWindows: [
                $table => new TableWindowDescriptorDTO(filter: $filter, limit: 25, rendered: $rendered),
            ]);
            Hilos::$sr->subscribeToPage($page, $subscribe);
            $router->dispatchPageSubscribe($subscribe, 'ws', $page);
            $response = Hilos::$sr->getNextQueuedSignal()?->data?->data;
            self::assertInstanceOf(PageResponseSignalData::class, $response);
            $served[$acceptKey] = $response->payload->windows[$table]['rows'];
            if ($acceptKey === 'own') {
                self::assertSame(['state' => 'pending'], $served[$acceptKey][0][PagePayload::slots]['key']['envPresence']);
                $agent->onTick();
                $watch = Hilos::$sr->getNextQueuedSignal();
                self::assertSame(HilosSignalConstants::INTEGRATIONS_ENV_WATCH, $watch?->signalName->getName());
                self::assertInstanceOf(DaemonPictureWatchSignalData::class, $watch->data->data);
                self::assertSame(1, $watch->data->data->viewers);
                $agent->onSignalAgent(new AgentSignalData(new IntegrationsEnvPortionSignalData(true, $nodes)),
                    'collector', HilosSignalConstants::INTEGRATIONS_ENV_PORTION);
                $browser->flushToSignalRouter();
                $this->tableDeltas();
            }
        }
        $old = $served['other'][0][PagePayload::slots]['key'];
        self::assertSame(ServiceKeySource::ENV->value, $old['source']);
        self::assertSame(1, $old['envPresence']['unansweredNodes']);
        self::assertTrue($old['settable']);
        self::assertSame(HilosPageConstants::HILOS_DAEMON_ENV_MISMATCH, $old['daemonMismatchPage']);
        self::assertStringNotContainsString(self::PROVIDER_SECRET, json_encode($old, JSON_THROW_ON_ERROR));

        $agent->onSignalAgent(new AgentSignalData(new IntegrationsEnvPortionSignalData(false, [new IntegrationsEnvNodePresence('c', [])])),
            'collector', HilosSignalConstants::INTEGRATIONS_ENV_PORTION);
        $browser->flushToSignalRouter();
        $samePlace = $this->tableDeltas();
        self::assertCount(2, $samePlace);
        foreach ($samePlace as $delta) {
            self::assertSame(TableViewportDeltaDTO::KIND_ROW_UPDATED, $delta->kind);
            self::assertSame(OAuthProviderPreset::GOOGLE->value, $delta->rowKey);
            $fields = $delta->row[PagePayload::slots]['key'];
            self::assertSame(ServiceKeySource::ENV->value, $fields['source']);
            self::assertSame(0, $fields['envPresence']['unansweredNodes']);
        }

        $this->mountGoogleRow(true);
        $browser->record(SourceChange::dbUpdated(HilosDbContext::oauthProviders, (string) self::GOOGLE_ROW_ID, [], origin: 'own'));
        $browser->flushToSignalRouter();
        $writes = $this->tableDeltas();
        self::assertCount(2, $writes);
        self::assertSame(TableViewportDeltaDTO::KIND_ROW_UPDATED, $writes['own']->kind);
        self::assertTrue($writes['own']->own);
        $updated = $writes['own']->row[PagePayload::slots]['key'];
        self::assertSame(ServiceKeySource::HERE->value, $updated['source']);
        self::assertArrayNotHasKey('envPresence', $updated);
        self::assertArrayNotHasKey('daemonMismatchPage', $updated);
        self::assertSame(TableViewportDeltaDTO::KIND_ROW_REMOVED, $writes['other']->kind);
        self::assertSame(TableViewportDeltaDTO::REASON_LEFT_SET, $writes['other']->reason);
        self::assertFalse($writes['other']->own);
        self::assertNull($writes['other']->row);

        $router->dispatchTableViewport(new WebSocketTableViewportSignalDTO('other', $page, $table, $fromEnv, limit: 25, rendered: $rendered),
            'ws', $page);
        $window = Hilos::$sr->getNextQueuedSignal()?->data?->data;
        self::assertInstanceOf(TableWindowSignalData::class, $window);
        self::assertSame([], $window->rows);
    }

    /**
     * @return array<string, TableViewportDeltaDTO> Most recent row delta per viewing connection
     */
    private function tableDeltas(): array
    {
        $deltas = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) instanceof SignalDTO) {
            self::assertNotSame(SignalTypeConstants::TABLE_WINDOW, $signal->signalName->getName());
            if ($signal->signalName->getName() === SignalTypeConstants::TABLE_VIEWPORT_DELTA) {
                $deltas[$signal->data->targetAcceptKey] = $signal->data->data;
            }
        }

        return $deltas;
    }

    /**
     * @param TableQueryDTO $query Requested window
     * @return list<string|int|null> Keys in window order
     */
    private function keys(TableQueryDTO $query): array
    {
        return array_map(
            static fn($row): string|int|null => $row->getRowKey(),
            (new HilosIntegrationsServiceKeysTable())->getPage($query)->rows,
        );
    }

    private function mountGoogleRow(bool $secretSet): void
    {
        $key = OAuthProviderPreset::GOOGLE->value;
        $row = $this->createMock(OAuthProvider::class);
        $row->method('__get')->with(ObjectOAuthProvider::providerKey)->willReturn($key);
        $row->method('hasClientSecret')->willReturn($secretSet);
        $row->expects(self::never())->method('readClientSecret')->willReturn(self::PROVIDER_SECRET);

        $providers = $this->createStub(OAuthProviders::class);
        $providers->method('offsetExists')->willReturnCallback(static fn(mixed $id): bool => $id === $key || $id === self::GOOGLE_ROW_ID);
        $providers->method('offsetGet')->willReturnMap([[$key, $row], [self::GOOGLE_ROW_ID, $row]]);

        $accountDeletions = $this->createStub(AccountDeletions::class);
        $accountDeletions->method('liveOf')->willReturn(null);

        $db = $this->createStub(HilosDbContext::class);
        $db->method('__get')->willReturnMap([
            [HilosDbContext::oauthProviders, $providers],
            [HilosDbContext::accountDeletions, $accountDeletions],
            [HilosDbContext::userMerges, UserMerges::initEmpty()],
            [HilosDbContext::users, Users::initEmpty()],
        ]);
        Hilos::$db = $db;
    }
}

abstract class ServiceKeysTableTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION => AbstractHilosIntegrationsSecretsPage::class,
        HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER => AbstractHilosIntegrationsSecretsPage::class,
        HilosPageConstants::HILOS_SETTINGS => AbstractHilosSettingsPage::class,
    ];

    protected const string NOTIFICATION_CHANNEL_REGISTRY = ServiceKeyTestMailRegistry::class;
    protected const string OAUTH_PROVIDER_DIRECTORY = ServiceKeysTableTestProviders::class;
}

final class ServiceKeysTableTestProviders extends OAuthProviderDirectory
{
    /** @return array<string, OAuthProviderDescriptor> Providers in declaration order */
    protected static function providers(): array
    {
        return [
            OAuthProviderPreset::GOOGLE->value => OAuthProviderDescriptor::fromPreset(OAuthProviderPreset::GOOGLE, 'Google'),
            OAuthProviderPreset::GITHUB->value => OAuthProviderDescriptor::fromPreset(OAuthProviderPreset::GITHUB, 'GitHub'),
        ];
    }
}

abstract class ServiceKeysTableLiveHilos extends ServiceKeysTableTestHilos
{
    public const array PAGES = [
        ...parent::PAGES,
        HilosPageConstants::HILOS_INTEGRATIONS_SECRETS => ServiceKeysTableLivePage::class,
        HilosPageConstants::HILOS_DAEMON_ENV_MISMATCH => ServiceKeysTableLiveMismatchPage::class,
    ];

    public const array PAGE_TABLES = [
        HilosPageConstants::HILOS_INTEGRATIONS_SECRETS => [HilosIntegrationsServiceKeysTable::TABLE => []],
    ];

    protected const string OAUTH_PROVIDER_DIRECTORY = ServiceKeysTableLiveProviders::class;
}

final class ServiceKeysTableLiveIndex extends AbstractHilosIndexAgent
{
}

final class ServiceKeysTableLivePage extends AbstractHilosIntegrationsSecretsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ServiceKeysTableLiveMismatchPage extends AbstractHilosDaemonEnvMismatchPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_DAEMON;
}

final class ServiceKeysTableLiveProviders extends OAuthProviderDirectory
{
    /** @return array<string, OAuthProviderDescriptor> OAuth key with an environment fallback for the window fixture */
    protected static function providers(): array
    {
        return [
            OAuthProviderPreset::GOOGLE->value => OAuthProviderDescriptor::fromPreset(
                OAuthProviderPreset::GOOGLE,
                'Google',
                envClientSecretKey: EnvConstants::MAIL_SMTP_PASSWORD,
            ),
        ];
    }
}

final class ServiceKeysTableLiveContext extends TableContext
{
    public function configure(): void
    {
        $this->register(HilosIntegrationsServiceKeysTable::TABLE, new HilosIntegrationsServiceKeysTable());
    }
}

final class ServiceKeysTableLiveBrowser extends BrowserContext
{
    /** @return ConnectionIdentity Established fixture session */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return ConnectionIdentity::resolved(1);
    }

    /** @return bool Administrator admitted to the table */
    public function isAdmin(int $userId): bool
    {
        return true;
    }
}
