<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\OAuth\OAuthConfigField;
use Hilos\Auth\OAuth\OAuthProviderDescriptor;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageRouteParams;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Settings\SettingsCatalogStub;
use Hilos\Hilos;
use Hilos\Pages\Security\AbstractHilosSecurityOAuthPage;
use Hilos\Pages\Security\AbstractHilosSecurityOAuthProviderPage;
use Hilos\Pages\Security\DTO\HilosOAuthProviderResetActionDTO;
use Hilos\Pages\Security\DTO\HilosOAuthProviderSetActionDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tables\Security\HilosSecurityOAuthProviderFieldsTable;
use Hilos\Tables\Security\HilosSecurityOAuthProvidersTable;
use Hilos\Tables\Security\HilosSecurityOAuthRedirectTable;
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
        return SettingsCatalogStub::class;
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

    private const string CLIENT_ID = 'wire-client';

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
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://app.example');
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
     * @return string Encoded action answer addressed to that administrator
     */
    private function actionAnswer(string $action, array $payload): string
    {
        $router = new PageSignalRouter(
            $this->pageFactory(),
            new ActionRouteConfig(array_fill_keys(array_keys(OAuthWireProvider::ACTIONS), OAuthWireProvider::PAGE)),
            new SignalRouteConfig(),
        );
        $router->dispatchAction(new WebSocketActionSignalDTO(self::ACCEPT_KEY, $action, $payload, self::REQUEST_ID), 'websocket');

        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            switch ($signal->signalName->getName()) {
                case SignalConstants::ACTION_SUCCESS:
                case SignalConstants::ACTION_ERROR:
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
        foreach (OAuthWireApp::BROWSER_TABLES as $name => $table) {
            $this->register($name, new $table());
        }
    }
}
