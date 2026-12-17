<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\OAuth\OAuthConfigField;
use Hilos\Auth\OAuth\OAuthProviderDescriptor;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Auth\OAuth\OAuthSettingsCatalog;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageRouteParams;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogStub;
use Hilos\Hilos;
use Hilos\Pages\Security\AbstractHilosSecurityOAuthPage;
use Hilos\Pages\Security\AbstractHilosSecurityOAuthProviderPage;
use Hilos\Pages\Security\DTO\HilosOAuthProviderResetActionDTO;
use Hilos\Pages\Security\DTO\HilosOAuthProviderSetActionDTO;
use Hilos\Pages\Security\DTO\HilosOAuthRedirectResetActionDTO;
use Hilos\Pages\Security\DTO\HilosOAuthRedirectSetActionDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tables\Security\HilosSecurityOAuthProviderFieldsTable;
use Hilos\Tables\Security\HilosSecurityOAuthProvidersTable;
use Hilos\Tables\Security\HilosSecurityOAuthRedirectTable;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;

/** Mounts the schema and the OAuth browser tables before the rollback scope opens. */
abstract class OAuthWireEnvironment extends AdminSettingsWireEnvironment
{
    protected const array STUB_TABLES = ['hilos_oauth_provider', 'hilos_user_merge', 'hilos_account_deletion'];

    /** Mounts the section, then gives the OAuth provider rows to the case's writer. */
    protected function prepareIntegrationEnvironment(): void
    {
        parent::prepareIntegrationEnvironment();
        $writer = ExecutionContext::currentAgentId();
        self::assertNotNull($writer);
        TruthSourceRegistry::register(HilosDbContext::oauthProviders, TruthSourceKeys::all(), $writer);
    }

    /** @return class-string<Hilos> Project mounting the two OAuth pages */
    protected function app(): string
    {
        return OAuthWireApp::class;
    }

    /** @return class-string<CatalogProviderInterface> Settings catalog of the section */
    protected function settingsCatalog(): string
    {
        return OAuthSettingsCatalog::class;
    }

    /** @return TableContext The OAuth browser tables */
    protected function tables(): TableContext
    {
        return new OAuthWireTables();
    }
}

#[IntegrationTest]
final class HilosSecurityOAuthWireContractTest extends OAuthWireEnvironment
{
    private const string ACCEPT_KEY = 'oauth-wire-admin';

    private const string REQUEST_ID = '1';

    private const string REDIRECT = 'https://app.example/auth/callback';

    private const string CLIENT_ID = 'wire-client';

    public function testOAuthRedirectSetWireContract(): void
    {
        $action = HilosSignalConstants::SECURITY_OAUTH_REDIRECT_SET;
        $payload = ['value' => self::REDIRECT];
        WireContract::read('action/security_oauth_redirect_set.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertRequest($case, $action, HilosOAuthRedirectSetActionDTO::class, $payload),
            'saved' => fn (WireContractCase $case) => $case->assertSent(
                $this->actionAnswer($action, $payload, HilosSignalConstants::HILOS_SETTING_WRITE),
            ),
            'refused' => fn (WireContractCase $case) => $case->assertSent($this->actionAnswer($action, ['value' => 'auth/callback'])),
        ]);
    }

    public function testOAuthRedirectResetWireContract(): void
    {
        $action = HilosSignalConstants::SECURITY_OAUTH_REDIRECT_RESET;
        WireContract::read('action/security_oauth_redirect_reset.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertRequest($case, $action, HilosOAuthRedirectResetActionDTO::class, []),
            'reset' => function (WireContractCase $case) use ($action): void {
                $this->storeRedirect();
                $case->assertSent($this->actionAnswer($action, [], HilosSignalConstants::HILOS_SETTING_RESET));
            },
            'refused' => function (WireContractCase $case) use ($action): void {
                $this->storeRedirect();
                // The override survived a catalog change, so the library has no default for it.
                $catalog = Hilos::$setting;
                Hilos::$setting = new SettingsAccessor(SettingsCatalogStub::class);
                try {
                    $case->assertSent($this->actionAnswer($action, [], HilosSignalConstants::HILOS_SETTING_RESET));
                } finally {
                    Hilos::$setting = $catalog;
                }
            },
        ]);
    }

    public function testOAuthProviderSetWireContract(): void
    {
        $action = HilosSignalConstants::SECURITY_OAUTH_PROVIDER_SET;
        $payload = [
            'providerKey' => OAuthProviderPreset::GITHUB->value,
            'field' => OAuthConfigField::CLIENT_ID->value,
            'value' => self::CLIENT_ID,
        ];
        WireContract::read('action/security_oauth_provider_set.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertRequest($case, $action, HilosOAuthProviderSetActionDTO::class, $payload),
            'saved' => fn (WireContractCase $case) => $case->assertSent($this->actionAnswer($action, $payload)),
            'refused' => fn (WireContractCase $case) => $case->assertSent($this->actionAnswer($action, array_replace($payload, ['value' => ' ']))),
        ]);
    }

    public function testOAuthProviderResetWireContract(): void
    {
        $action = HilosSignalConstants::SECURITY_OAUTH_PROVIDER_RESET;
        $payload = ['providerKey' => OAuthProviderPreset::GITHUB->value, 'field' => OAuthConfigField::CLIENT_ID->value];
        WireContract::read('action/security_oauth_provider_reset.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertRequest($case, $action, HilosOAuthProviderResetActionDTO::class, $payload),
            'reset' => function (WireContractCase $case) use ($action, $payload): void {
                $this->storeProviderClientId();
                $case->assertSent($this->actionAnswer($action, $payload));
            },
            'refused' => fn (WireContractCase $case) => $case->assertSent(
                $this->actionAnswer($action, array_replace($payload, ['providerKey' => 'oauth:removed-provider'])),
            ),
        ]);
    }

    public function testOAuthOverviewPageWireContract(): void
    {
        $this->storeRedirect();
        $this->storeProviderClientId();
        WireContract::read('page/hilos_security_oauth.json')->prove([
            'subscribed' => fn (WireContractCase $case) => $case->assertSent($this->pageAnswer(OAuthWireOverview::PAGE, [])),
        ]);
    }

    public function testOAuthProviderPageWireContract(): void
    {
        $this->storeProviderClientId();
        WireContract::read('page/hilos_security_oauth_provider.json')->prove([
            'subscribed' => fn (WireContractCase $case) => $case->assertSent($this->pageAnswer(
                OAuthWireProvider::PAGE,
                [HilosPageRouteParams::HILOS_SECURITY_OAUTH_PROVIDER_ID => 'github'],
            )),
        ]);
    }

    /**
     * @param WireContractCase $case Browser request sample
     * @param string $action Action declared on the page
     * @param class-string<ActionPayloadDTO> $dtoClass Expected registered DTO
     * @param array<string, string> $payload Expected action data
     */
    private function assertRequest(WireContractCase $case, string $action, string $dtoClass, array $payload): void
    {
        $request = WireContractServer::receiveAction($case->json(), self::ACCEPT_KEY, [$action]);
        self::assertSame($action, $request->action);
        self::assertSame($payload, $request->data);
        self::assertSame(self::REQUEST_ID, $request->requestId);

        $dto = $this->pageFactory()->createActionPayloadDTO($request->action, $request->data);
        self::assertInstanceOf($dtoClass, $dto);
        // The provider setter's toArray() omits value; the handler reads the public DTO properties.
        self::assertSame($payload, get_object_vars($dto));
    }

    /**
     * @param string $action Action sent as the first tracked request
     * @param array<string, string> $payload Data sent by the administrator
     * @param ?string $settingSignal Expected handover to the settings library for a deferred action
     * @return string Encoded action answer addressed to that administrator
     */
    private function actionAnswer(string $action, array $payload, ?string $settingSignal = null): string
    {
        $actions = array_fill_keys(array_keys(OAuthWireOverview::ACTIONS), OAuthWireOverview::PAGE)
            + array_fill_keys(array_keys(OAuthWireProvider::ACTIONS), OAuthWireProvider::PAGE);
        $reply = HilosSignalConstants::HILOS_OAUTH_REDIRECT_WRITE_DONE;
        $router = new PageSignalRouter(
            $this->pageFactory(),
            new ActionRouteConfig($actions),
            new SignalRouteConfig([SignalTypeConstants::AGENT_SIGNAL => [$reply => OAuthWireOverview::PAGE]]),
        );
        $router->dispatchAction(new WebSocketActionSignalDTO(self::ACCEPT_KEY, $action, $payload, self::REQUEST_ID), 'websocket');

        $libraryAnswered = false;
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            switch ($name) {
                case HilosSignalConstants::HILOS_SETTING_WRITE:
                case HilosSignalConstants::HILOS_SETTING_RESET:
                    self::assertSame($settingSignal, $name);
                    self::assertInstanceOf(AgentSignalData::class, $signal->data);
                    new SettingsLibraryAgent()->onSignalAgent($signal->data, 'oauth-wire-index', $name);
                    break;
                case $reply:
                    self::assertInstanceOf(AgentSignalData::class, $signal->data);
                    $router->dispatchAgentSignal($signal->data, HilosAgentType::HILOS_SETTINGS_LIBRARY, $name);
                    $libraryAnswered = true;
                    break;
                case SignalConstants::ACTION_SUCCESS:
                case SignalConstants::ACTION_ERROR:
                    self::assertSame($settingSignal !== null, $libraryAnswered);

                    return WireContractServer::addressed($signal, self::ACCEPT_KEY);
            }
        }

        self::fail("No browser answer for {$action}");
    }

    /**
     * @param string $page Subscribed page
     * @param array<string, string> $params Route parameters
     * @return string Encoded first answer including the browser snapshot
     */
    private function pageAnswer(string $page, array $params): string
    {
        Hilos::$sr->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, $page, $params));
        $this->pageFactory()->getPage($page)->onSubscribe(self::ACCEPT_KEY, new PageRouteParams($params));
        $response = WireContractServer::pageResponse(self::ACCEPT_KEY, $page);
        self::assertSame([], $response->data->data->payload->refusedWindows);

        return WireContractServer::frame($response);
    }

    /** @return HilosPageFactory Factory resolving the concrete pages and inherited DTO registrations */
    private function pageFactory(): HilosPageFactory
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('oauth-wire-index');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));

        return new HilosPageFactory($agent, OAuthWireApp::class);
    }

    private function storeRedirect(): void
    {
        Hilos::$table->get(HilosSettingsTable::TABLE)->actions->add(OAuthSettingsCatalog::REDIRECT_URI_KEY, self::REDIRECT);
    }

    private function storeProviderClientId(): void
    {
        Hilos::$db->oauthProviders->actions->add(OAuthProviderPreset::GITHUB->value)->actions->updateClientId(self::CLIENT_ID);
    }
}

abstract class OAuthWireApp extends Hilos
{
    public const array PAGES = [
        OAuthWireOverview::PAGE => OAuthWireOverview::class,
        OAuthWireProvider::PAGE => OAuthWireProvider::class,
    ];

    public const array BROWSER_TABLES = [
        HilosSecurityOAuthProvidersTable::TABLE => HilosSecurityOAuthProvidersTable::class,
        HilosSecurityOAuthProviderFieldsTable::TABLE => HilosSecurityOAuthProviderFieldsTable::class,
        HilosSecurityOAuthRedirectTable::TABLE => HilosSecurityOAuthRedirectTable::class,
    ];

    public const array PAGE_TABLES = [
        OAuthWireOverview::PAGE => [HilosSecurityOAuthRedirectTable::TABLE => [], HilosSecurityOAuthProvidersTable::TABLE => []],
        OAuthWireProvider::PAGE => [HilosSecurityOAuthProvidersTable::TABLE => [], HilosSecurityOAuthProviderFieldsTable::TABLE => []],
    ];

    protected const string OAUTH_PROVIDER_DIRECTORY = OAuthWireDirectory::class;
}

final class OAuthWireOverview extends AbstractHilosSecurityOAuthPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class OAuthWireProvider extends AbstractHilosSecurityOAuthProviderPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class OAuthWireDirectory extends OAuthProviderDirectory
{
    /** @return array<string, OAuthProviderDescriptor> One provider with synthetic stored configuration */
    protected static function providers(): array
    {
        return [OAuthProviderPreset::GITHUB->value => OAuthProviderDescriptor::fromPreset(OAuthProviderPreset::GITHUB, 'Example sign-in')];
    }
}

final class OAuthWireTables extends TableContext
{
    public function configure(): void
    {
        $this->register(HilosSettingsTable::TABLE, new HilosSettingsTable());
        foreach (OAuthWireApp::BROWSER_TABLES as $name => $table) {
            $this->register($name, new $table());
        }
    }
}
