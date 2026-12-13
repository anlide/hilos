<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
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
use Hilos\Core\Table\Context\TableContext;
use Hilos\Database\Database;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Pages\Appearance\AbstractHilosAppearancePage;
use Hilos\Pages\Appearance\DTO\HilosAppearanceDefaultThemeSetActionDTO;
use Hilos\Pages\Appearance\DTO\HilosAppearanceThemeSwitchingSetActionDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tables\Appearance\HilosAppearanceSettingsTable;
use Hilos\Tables\Appearance\HilosAppearanceSettingsTableRow;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use Hilos\Theme\ThemeSettingsCatalog;
use Hilos\Users\AccountStandingResolver;

#[IntegrationTest]
final class HilosAppearanceWireContractTest extends AppearanceWireEnvironment
{
    private const string ACCEPT_KEY = 'appearance-wire-admin';
    private const string REQUEST_ID = '1';
    private const string AGENT_ID = 'appearance-wire-index';

    public function testDefaultThemeWireContract(): void
    {
        $this->proveAction(
            WireContract::read('action/appearance_default_theme_set.json'),
            ThemeSettingsCatalog::DEFAULT_THEME_KEY,
            [
                'saved' => [new HilosAppearanceDefaultThemeSetActionDTO('dark'), 'dark'],
                'refused' => [new HilosAppearanceDefaultThemeSetActionDTO('automatic'), 'dark'],
            ],
        );
    }

    public function testThemeSwitchingWireContract(): void
    {
        $this->proveAction(
            WireContract::read('action/appearance_theme_switching_set.json'),
            ThemeSettingsCatalog::SWITCHING_ENABLED_KEY,
            ['saved' => [new HilosAppearanceThemeSwitchingSetActionDTO(false), '0']],
        );
    }

    public function testAppearancePageWireContract(): void
    {
        $catalog = ThemeSettingsCatalog::getCatalog();
        Hilos::$db->settings->actions->add(ThemeSettingsCatalog::SWITCHING_ENABLED_KEY, false, $catalog);
        Hilos::$db->settings->actions->add(ThemeSettingsCatalog::DEFAULT_THEME_KEY, 'dark', $catalog);

        WireContract::read('page/hilos_appearance.json')->prove([
            'subscribed' => function (WireContractCase $case): void {
                $page = AppearanceWirePage::PAGE;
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

                $rows = $answer->payload->windows[HilosAppearanceSettingsTable::TABLE][PagePayload::rows];
                self::assertSame([
                    ThemeSettingsCatalog::SWITCHING_ENABLED_KEY,
                    ThemeSettingsCatalog::DEFAULT_THEME_KEY,
                ], array_column($rows, PagePayload::rowKey));
                $settings = array_column(array_column($rows, PagePayload::slots), 'setting');
                self::assertSame([false, 'dark'], array_column($settings, HilosAppearanceSettingsTableRow::value));
                self::assertSame([true, 'system'], array_column($settings, HilosAppearanceSettingsTableRow::defaultValue));

                $case->assertSent(WireContractServer::frame($response));
            },
        ]);
    }

    /**
     * @param WireContract $contract Paired browser requests and server replies
     * @param string $key Setting owned by this action
     * @param array<string, array{ActionPayloadDTO, string}> $scenarios Expected decoded request and persisted value after each answer
     */
    private function proveAction(WireContract $contract, string $key, array $scenarios): void
    {
        $proofs = [];
        $sent = [];
        foreach ($scenarios as $name => [$expected, $stored]) {
            $proofs[$name . '-request'] = function (WireContractCase $case) use ($expected, $stored, $key, $name, &$sent): void {
                $request = $this->readRequest($case, $expected->getAction());
                $dto = $this->pageFactory()->createActionPayloadDTO($request->action, $request->data);
                self::assertInstanceOf($expected::class, $dto);

                $sent[$name] = WireContractServer::frame($this->dispatchToLibrary($request));

                self::assertSame(
                    [['key' => $key, 'value' => $stored]],
                    Database::sql('SELECT `key`, value FROM hilos_setting')->rows(),
                );
                self::assertSame($expected->toArray(), $request->data);
                self::assertEquals($expected, $dto);
            };
            $proofs[$name] = static function (WireContractCase $case) use ($name, &$sent): void {
                self::assertArrayHasKey($name, $sent, 'The sample places each reply after its request');
                $case->assertSent($sent[$name]);
            };
        }
        $contract->prove($proofs);
    }

    /**
     * @param WireContractCase $case Raw browser action
     * @param string $action Expected action in its envelope
     * @return WebSocketActionSignalDTO The decoded request to route to the page
     */
    private function readRequest(WireContractCase $case, string $action): WebSocketActionSignalDTO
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
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $request;
    }

    /**
     * @param WebSocketActionSignalDTO $request Parsed action with its browser correlation id
     * @return SignalDTO Reply queued by the page after the settings library answers
     */
    private function dispatchToLibrary(WebSocketActionSignalDTO $request): SignalDTO
    {
        $page = AppearanceWirePage::PAGE;
        $replies = array_fill_keys(array_keys(AppearanceWirePage::SIGNALS[SignalTypeConstants::AGENT_SIGNAL]), $page);
        $router = new PageSignalRouter(
            $this->pageFactory(),
            new ActionRouteConfig(array_fill_keys(array_keys(AppearanceWirePage::ACTIONS), $page)),
            new SignalRouteConfig([SignalTypeConstants::AGENT_SIGNAL => $replies]),
        );
        $router->dispatchAction($request, 'websocket');

        $libraryAnswered = false;
        $responses = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            if ($name === HilosSignalConstants::HILOS_SETTING_WRITE) {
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

    /** @return HilosPageFactory Factory resolving the concrete page and its inherited DTOs */
    private function pageFactory(): HilosPageFactory
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn(self::AGENT_ID);
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));

        return new HilosPageFactory($agent, AppearanceWireApp::class);
    }
}

/** Mounts the theme settings and account-standing tables before the rollback scope opens. */
abstract class AppearanceWireEnvironment extends FrameworkRollbackIntegrationTestCase
{
    private const array TABLES = ['hilos_user_merge', 'hilos_account_deletion'];

    /** @var class-string<Hilos> Previous facade */
    private string $previousApp = Hilos::class;
    private ?BrowserContext $previousBrowser = null;
    private ?SettingsAccessor $previousSettings = null;
    private ?TableContext $previousTables = null;

    /** @var list<string> Tables created during setup */
    private array $createdTables = [];

    /** Mounts the catalog, administrator connection, and read and write tables. */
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
        AppearanceWireApp::initBrowser(new IdentityTestBrowser(1, true));
        Hilos::$setting = new SettingsAccessor(ThemeSettingsCatalog::class);
        Hilos::$sr = new class extends SignalRouter {
            /** @return class-string<Hilos> Project mounting Appearance and its table */
            protected function hilosClass(): string
            {
                return AppearanceWireApp::class;
            }
        };
        Hilos::$table = new class extends TableContext {
            /** Registers the settings write table and the Appearance read table. */
            public function configure(): void
            {
                $this->register(HilosSettingsTable::TABLE, new HilosSettingsTable());
                $this->register(HilosAppearanceSettingsTable::TABLE, new HilosAppearanceSettingsTable());
            }
        };
        Hilos::$table->configure();
    }

    /** Drops additional schema after rollback and restores the original facade. */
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
     * @param bool $down Whether to execute its drop statement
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

abstract class AppearanceWireApp extends Hilos
{
    public const array PAGES = [AppearanceWirePage::PAGE => AppearanceWirePage::class];

    public const array BROWSER_TABLES = [HilosAppearanceSettingsTable::TABLE => HilosAppearanceSettingsTable::class];

    public const array PAGE_TABLES = [
        AppearanceWirePage::PAGE => [HilosAppearanceSettingsTable::TABLE => []],
    ];
}

final class AppearanceWirePage extends AbstractHilosAppearancePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}
