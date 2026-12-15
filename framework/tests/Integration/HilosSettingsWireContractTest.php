<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Object\Item\Setting as ObjectSetting;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Hilos;
use Hilos\Log\LogSettingsCatalog;
use Hilos\Log\LogSettingsPresets;
use Hilos\Moderation\ModerationSettingsCatalog;
use Hilos\Pages\AbstractHilosSettingsPage;
use Hilos\Pages\DTO\SettingPresetApplyActionDTO;
use Hilos\Pages\Logs\AbstractHilosLogsSettingsPage;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tables\Settings\DTO\HilosSettingAddActionDTO;
use Hilos\Tables\Settings\DTO\HilosSettingDeleteActionDTO;
use Hilos\Tables\Settings\DTO\HilosSettingResetActionDTO;
use Hilos\Tables\Settings\DTO\HilosSettingUpdateActionDTO;
use Hilos\Tables\Settings\HilosSettingTableRow;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use Hilos\Users\AccountStandingResolver;

#[IntegrationTest]
final class HilosSettingsWireContractTest extends SettingsWireEnvironment
{
    private const string ACCEPT_KEY = 'settings-wire-admin';
    private const string REQUEST_ID = '1';
    private const string AGENT_ID = 'settings-wire-index';
    private const string KEY = SettingsCatalogConstants::STUB_KEY_EXAMPLE_INTEGER;
    private const string ORPHAN = 'retired_label';

    public function testAddWireContract(): void
    {
        $this->proveAction(
            WireContract::read('action/setting_add.json'),
            HilosSignalConstants::SETTING_ADD,
            HilosSettingAddActionDTO::class,
            [
                'refused' => [['key' => self::KEY, 'value' => 'many'], []],
                'saved' => [['key' => self::KEY, 'value' => '7'], [self::KEY => '7']],
            ],
        );
    }

    public function testUpdateWireContract(): void
    {
        $this->storeOverride();

        $this->proveAction(
            WireContract::read('action/setting_update.json'),
            HilosSignalConstants::SETTING_UPDATE,
            HilosSettingUpdateActionDTO::class,
            [
                'saved' => [['key' => self::KEY, 'value' => '12'], [self::KEY => '12']],
                'refused' => [['key' => self::KEY, 'value' => 'many'], [self::KEY => '12']],
            ],
        );
    }

    public function testDeleteWireContract(): void
    {
        $this->storeOverride();
        $this->storeOrphan();

        $this->proveAction(
            WireContract::read('action/setting_delete.json'),
            HilosSignalConstants::SETTING_DELETE,
            HilosSettingDeleteActionDTO::class,
            [
                'deleted' => [['key' => self::ORPHAN], [self::KEY => '7']],
                'refused' => [['key' => self::KEY], [self::KEY => '7']],
            ],
        );
    }

    public function testResetWireContract(): void
    {
        $this->storeOverride();
        $this->storeOrphan();

        $this->proveAction(
            WireContract::read('action/setting_reset.json'),
            HilosSignalConstants::SETTING_RESET,
            HilosSettingResetActionDTO::class,
            [
                'reset' => [['key' => self::KEY], [self::ORPHAN => 'old label']],
                'refused' => [['key' => self::ORPHAN], [self::ORPHAN => 'old label']],
            ],
        );

        self::assertSame(3, Hilos::$setting->effectiveValueFor(self::KEY));
    }

    public function testPresetApplyWireContract(): void
    {
        Hilos::$setting = new SettingsAccessor(LogSettingsCatalog::class);
        $applied = [
            LogSettingsCatalog::PRESET => LogSettingsPresets::FRUGAL,
            LogSettingsCatalog::WRITE_LEVEL => 'WARNING',
            LogSettingsCatalog::ROTATION_CRON => '0 3 * * *',
            LogSettingsCatalog::ROTATION_MAX_LIVE_SIZE_BYTES => '268435456',
            LogSettingsCatalog::ROTATION_MAX_AGE_SECONDS => '0',
            LogSettingsCatalog::ARCHIVE_RETENTION_MAX_AGE_SECONDS => '604800',
        ];

        $this->proveAction(
            WireContract::read('action/setting_preset_apply.json'),
            HilosSignalConstants::SETTING_PRESET_APPLY,
            SettingPresetApplyActionDTO::class,
            [
                'applied' => [['preset' => LogSettingsPresets::FRUGAL], $applied],
                'restored' => [['preset' => LogSettingsPresets::FRUGAL], $applied],
                'refused' => [['preset' => 'retired'], $applied],
            ],
        );
    }

    public function testSettingsPageWireContract(): void
    {
        Hilos::$setting = new class extends SettingsAccessor {
            /** @return array<string, array<string, mixed>> Fixture catalog for the initial window */
            protected function getCatalog(): array
            {
                return SettingsWireCatalog::getCatalog() + array_intersect_key(
                    ModerationSettingsCatalog::getCatalog(),
                    array_fill_keys([ModerationSettingsCatalog::TEXT_PROVIDER, ModerationSettingsCatalog::IMAGE_PROVIDER], true),
                );
            }
        };
        $this->storeOverride();
        $imageKey = ModerationSettingsCatalog::IMAGE_PROVIDER;
        $imageProvider = Hilos::$db->settings->actions->add($imageKey, 'claude', Hilos::$setting->catalog());

        WireContract::read('page/hilos_settings.json')->prove([
            'subscribed' => function (WireContractCase $case): void {
                $page = SettingsWirePage::PAGE;
                Hilos::$sr->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, $page, []));
                $this->pageFactory()->getPage($page)->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));

                $responses = [];
                while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
                    if ($signal->signalName->getName() === SignalTypeConstants::PAGE_RESPONSE) {
                        $responses[] = $signal;
                    }
                }
                self::assertCount(1, $responses);
                $response = $responses[0];
                self::assertInstanceOf(WebSocketSignalData::class, $response->data);
                self::assertSame(self::ACCEPT_KEY, $response->data->targetAcceptKey);
                self::assertInstanceOf(PageResponseSignalData::class, $response->data->data);
                $answer = $response->data->data;
                self::assertSame($page, $answer->pageKey);
                self::assertSame([], $answer->payload->refusedWindows);

                $rows = $answer->payload->windows[HilosSettingsTable::TABLE][PagePayload::rows];
                self::assertCount(3, $rows);
                self::assertSame(self::KEY, $rows[0][PagePayload::rowKey]);
                $setting = $rows[0][PagePayload::slots][HilosDbContext::settings];
                self::assertSame('7', $setting[HilosSettingTableRow::value]);
                self::assertSame('3', $setting[HilosSettingTableRow::defaultValue]);
                self::assertSame(HilosSettingTableRow::VALUE_SOURCE_OVERRIDE, $setting[HilosSettingTableRow::valueSource]);
                self::assertArrayNotHasKey(HilosSettingTableRow::valueOptions, $setting);

                $case->assertSent(WireContractServer::frame($response));
            },
        ]);

        $imageProvider->actions->updateValue('openai');
        Hilos::$browser->record(SourceChange::dbUpdated(HilosDbContext::settings, (string) $imageProvider->id, [
            ObjectSetting::value => 'openai',
        ]));
        self::assertSame([], Hilos::$browser->flushToSignalRouter());

        $deltas = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === SignalTypeConstants::TABLE_VIEWPORT_DELTA) {
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
                $deltas[] = $signal->data->data->toArray();
            }
        }
        self::assertCount(1, $deltas);
        self::assertSame('row_updated', $deltas[0]['kind']);
        self::assertSame($imageKey, $deltas[0]['rowKey']);
        $slot = $deltas[0]['row'][PagePayload::slots][HilosDbContext::settings];
        self::assertSame('openai', $slot['value']);
        self::assertSame([
            ['value' => 'local', 'label' => 'Local (Ollama)'],
            ['value' => 'external', 'label' => 'OpenAI-compatible service'],
            ['value' => 'openai', 'label' => 'OpenAI'],
            ['value' => 'claude', 'label' => 'Claude'],
        ], $slot['valueOptions']);
    }

    /**
     * @param WireContract $contract Sample with a browser request and server reply for each scenario
     * @param string $action Action declared by the page
     * @param class-string<ActionPayloadDTO> $dtoClass Expected payload class
     * @param array<string, array{array<string, string>, array<string, string>}> $scenarios Request fields and expected stored values
     */
    private function proveAction(WireContract $contract, string $action, string $dtoClass, array $scenarios): void
    {
        $proofs = [];
        $sent = [];
        foreach ($scenarios as $name => [$payload, $stored]) {
            $proofs[$name . '-request'] = function (WireContractCase $case) use ($action, $dtoClass, $payload, $stored, $name, &$sent): void {
                $request = $this->readRequest($case, $action, $dtoClass, $payload);
                $reply = $this->dispatchToLibrary($request);
                $sent[$name] = WireContractServer::frame($reply);

                $rows = [];
                foreach (Database::sql('SELECT `key`, value FROM hilos_setting')->rows() as $row) {
                    $rows[$row['key']] = $row['value'];
                }
                ksort($rows);
                ksort($stored);
                self::assertSame($stored, $rows);
            };
            $proofs[$name] = static function (WireContractCase $case) use ($name, &$sent): void {
                self::assertArrayHasKey($name, $sent, 'The sample places each reply after its request');
                $case->assertSent($sent[$name]);
            };
        }
        $contract->prove($proofs);
    }

    /**
     * @param WireContractCase $case Raw text received from the browser
     * @param string $action Expected action in its envelope
     * @param class-string<ActionPayloadDTO> $dtoClass Expected payload class
     * @param array<string, string> $payload Expected action fields
     * @return WebSocketActionSignalDTO The decoded action to route to its real handler
     */
    private function readRequest(WireContractCase $case, string $action, string $dtoClass, array $payload): WebSocketActionSignalDTO
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = self::ACCEPT_KEY;
        $client->acceptedActions = [$action];
        $client->acceptJson($case->json());

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
        $request = $signal->data;
        self::assertSame(self::ACCEPT_KEY, $request->acceptKey);
        self::assertSame($action, $request->action);
        self::assertSame(self::REQUEST_ID, $request->requestId);
        self::assertSame($payload, $request->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        $dto = $this->pageFactory()->createActionPayloadDTO($request->action, $request->data);
        self::assertInstanceOf($dtoClass, $dto);
        self::assertSame($payload, $dto->toArray());

        return $request;
    }

    /**
     * Routes the decoded action, delivers its queued write to the library, then delivers the queued library answer.
     *
     * @param WebSocketActionSignalDTO $request Parsed action with the browser's correlation id
     * @return SignalDTO Reply queued for that browser after the library answers
     */
    private function dispatchToLibrary(WebSocketActionSignalDTO $request): SignalDTO
    {
        $actions = [];
        $replies = [];
        foreach (SettingsWireApp::PAGES as $key => $page) {
            $actions += array_fill_keys(array_keys($page::ACTIONS), $key);
            $replies += array_fill_keys(array_keys($page::SIGNALS[SignalTypeConstants::AGENT_SIGNAL]), $key);
        }
        $router = new PageSignalRouter(
            $this->pageFactory(),
            new ActionRouteConfig($actions),
            new SignalRouteConfig([SignalTypeConstants::AGENT_SIGNAL => $replies]),
        );
        $router->dispatchAction($request, 'websocket');

        $libraryAnswered = false;
        $responses = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            if (isset(SettingsLibraryAgent::AGENT_SIGNALS[$name])) {
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                new SettingsLibraryAgent()->onSignalAgent($signal->data, self::AGENT_ID, $name);
            } elseif (isset($replies[$name])) {
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                $router->dispatchAgentSignal($signal->data, HilosAgentType::HILOS_SETTINGS_LIBRARY, $name);
                $libraryAnswered = true;
            } elseif ($name === SignalConstants::ACTION_SUCCESS || $name === SignalConstants::ACTION_ERROR) {
                self::assertTrue($libraryAnswered, 'The action answers after the settings library');
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
                $reply = $signal->data->data;
                self::assertInstanceOf(
                    $name === SignalConstants::ACTION_SUCCESS ? PageActionSuccessSignalData::class : PageActionErrorSignalData::class,
                    $reply,
                );
                self::assertSame($request->action, $reply->action);
                self::assertSame($request->requestId, $reply->requestId);
                $responses[] = $signal;
            }
        }
        self::assertCount(1, $responses, 'One reply for ' . $request->action);

        return $responses[0];
    }

    /** @return HilosPageFactory Factory resolving the concrete pages and their inherited DTOs */
    private function pageFactory(): HilosPageFactory
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn(self::AGENT_ID);
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));

        return new HilosPageFactory($agent, SettingsWireApp::class);
    }

    private function storeOverride(): void
    {
        Hilos::$db->settings->actions->add(self::KEY, 7, SettingsWireCatalog::getCatalog());
    }

    private function storeOrphan(): void
    {
        Hilos::$db->settings->actions->addOrphan(self::ORPHAN, SettingsCatalogConstants::TYPE_STRING, 'old label', SettingsWireCatalog::getCatalog());
    }
}

/** Mounts the settings table and the framework account-standing tables used by the admin page gate. */
abstract class SettingsWireEnvironment extends FrameworkRollbackIntegrationTestCase
{
    private const array TABLES = ['hilos_user_merge', 'hilos_account_deletion'];

    /** @var class-string<Hilos> Previous facade */
    private string $previousApp = Hilos::class;
    private ?BrowserContext $previousBrowser = null;
    private ?SettingsAccessor $previousSettings = null;
    private ?TableContext $previousTables = null;

    /** @var list<string> Tables created before the rollback scope */
    private array $createdTables = [];

    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousApp = Hilos::appClass();
        $this->previousBrowser = Hilos::$browser;
        $this->previousSettings = Hilos::$setting;
        $this->previousTables = Hilos::$table;
        parent::prepareIntegrationEnvironment();

        foreach (self::TABLES as $table) {
            self::runStub($table, down: false);
            $this->createdTables[] = $table;
        }
        Schema::reset();
        Schema::initialize();
        AccountStandingResolver::forgetAll();
        SettingsWireApp::initBrowser(new IdentityTestBrowser(1, true));
        Hilos::$sr = new SettingsWireRouter();
        Hilos::$setting = new SettingsAccessor(SettingsWireCatalog::class);
        Hilos::$table = new SettingsWireTableContext();
        Hilos::$table->configure();
    }

    protected function releaseIntegrationEnvironment(): void
    {
        try {
            AccountStandingResolver::forgetAll();
            foreach (array_reverse($this->createdTables) as $table) {
                self::runStub($table, down: true);
            }
        } finally {
            $this->createdTables = [];
            try {
                parent::releaseIntegrationEnvironment();
            } finally {
                $this->previousApp::initBrowser($this->previousBrowser);
                if ($this->previousBrowser === null) {
                    Hilos::resetBrowser();
                }
                Hilos::$setting = $this->previousSettings;
                Hilos::$table = $this->previousTables;
            }
        }
    }

    /**
     * @param string $table Name of an existing framework migration stub
     * @param bool $down Whether to run its drop statement
     */
    private static function runStub(string $table, bool $down): void
    {
        $name = 'create_' . $table;
        if ($down) {
            $name .= '_down';
        }
        Database::sqlRun((string)file_get_contents(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/' . $name . '.sql'));
    }
}

abstract class SettingsWireApp extends Hilos
{
    public const array PAGES = [
        SettingsWirePage::PAGE => SettingsWirePage::class,
        SettingsWirePresetsPage::PAGE => SettingsWirePresetsPage::class,
    ];

    public const array BROWSER_TABLES = [HilosSettingsTable::TABLE => HilosSettingsTable::class];

    public const array PAGE_TABLES = [
        SettingsWirePage::PAGE => [HilosSettingsTable::TABLE => []],
    ];
}

final class SettingsWirePage extends AbstractHilosSettingsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class SettingsWirePresetsPage extends AbstractHilosLogsSettingsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class SettingsWireCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> One cataloged setting with an integer default */
    public static function getCatalog(): array
    {
        return [
            SettingsCatalogConstants::STUB_KEY_EXAMPLE_INTEGER => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_INTEGER,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => 3,
            ],
        ];
    }
}

final class SettingsWireTableContext extends TableContext
{
    public function configure(): void
    {
        $this->register(HilosSettingsTable::TABLE, new HilosSettingsTable());
    }
}

final class SettingsWireRouter extends SignalRouter
{
    /** @return class-string<Hilos> Test project declaring the settings page and its table binding */
    protected function hilosClass(): string
    {
        return SettingsWireApp::class;
    }
}
