<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\OAuth\OAuthProviderDescriptor;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Integrations\ServiceKey\ServiceKeySource;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsSecretsPage;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetActionDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetInfoActionDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeySetActionDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Users\AccountStandingResolver;

/**
 * Adds the provider table and the two tables an admin's standing is read from to the parent's schema, and binds an
 * admin connection to a project with two providers.
 */
abstract class HilosIntegrationsSecretsPageEnvironment extends StubTablesRollbackEnvironment
{
    /** Agent the case's provider rows are written as. */
    protected const string PROVIDER_WRITER = 'service-key-reset-preview-test';

    /** Tables created from their migration stubs beside the parent's, in creation order. */
    private const array TABLES = ['hilos_oauth_provider', 'hilos_user_merge', 'hilos_account_deletion'];

    /** @var class-string<Hilos> Facade bound before the case */
    private string $previousFacade = Hilos::class;
    private ?BrowserContext $previousBrowser = null;
    private ?SettingsAccessor $previousSettings = null;

    /** Mounts the test providers and the default settings catalog for the action handler. */
    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousFacade = Hilos::appClass();
        $this->previousBrowser = Hilos::$browser;
        $this->previousSettings = Hilos::$setting;
        parent::prepareIntegrationEnvironment();
        $this->createStubTables(...self::TABLES);
        Schema::reset();
        Schema::initialize();
        TruthSourceRegistry::register(HilosDbContext::oauthProviders, TruthSourceKeys::all(), self::PROVIDER_WRITER);
        Hilos::$sr = new SignalRouter();
        Hilos::$setting = new SettingsAccessor();
        AccountStandingResolver::forgetAll();
        ServiceKeyResetPreviewHilos::initBrowser(new IdentityTestBrowser(1, true));
    }

    /** Releases the provider schema and restores settings and browser bindings. */
    protected function releaseIntegrationEnvironment(): void
    {
        try {
            AccountStandingResolver::forgetAll();
            TruthSourceRegistry::unregister(HilosDbContext::oauthProviders, self::PROVIDER_WRITER);
        } finally {
            try {
                parent::releaseIntegrationEnvironment();
            } finally {
                Hilos::$setting = $this->previousSettings;
                $this->previousFacade::initBrowser($this->previousBrowser);
                if ($this->previousBrowser === null) {
                    Hilos::resetBrowser();
                }
            }
        }
    }

}

/**
 * The Service keys actions against their wire contract samples. The OAuth key source reads and writes the
 * provider's client secret in the mounted framework database.
 */
#[IntegrationTest]
final class HilosIntegrationsSecretsPageIntegrationTest extends HilosIntegrationsSecretsPageEnvironment
{
    private const string ACCEPT_KEY = 'service-keys-admin';
    private const string STORED_SECRET = 'service-key-stored-secret';

    /**
     * The request of the sample reaches the server as the page's own reset-preview payload, and the page answers a key
     * with a value set here, a key without one and a key it does not know with the sample's three frames.
     */
    public function testAnswersTheResetPreviewFramesOfItsWireContractSample(): void
    {
        WireContract::read('action/integrations_service_key_reset_info.json')->prove([
            'request' => function (WireContractCase $case): void {
                $wire = WireContractServer::receiveAction(
                    $case->json(),
                    self::ACCEPT_KEY,
                    [HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET_INFO],
                );
                self::assertSame(SignalTypeConstants::ACTION, $case->frame[SignalPayloadConstants::FIELD_TYPE]);
                self::assertSame($case->frame[SignalPayloadConstants::FIELD_ACTION], $wire->action);
                self::assertSame($case->frame[SignalPayloadConstants::FIELD_REQUEST_ID], $wire->requestId);
                $request = $this->pageFactory()->createActionPayloadDTO($wire->action, $wire->data);
                self::assertInstanceOf(HilosIntegrationsServiceKeyResetInfoActionDTO::class, $request);
                self::assertSame($case->frame[SignalPayloadConstants::FIELD_DATA], $request->toArray());
            },
            'reply-override' => function (WireContractCase $case): void {
                $case->assertSent($this->resetPreviewFrame(OAuthProviderPreset::GITHUB->value));
            },
            'reply-default' => function (WireContractCase $case): void {
                $case->assertSent($this->resetPreviewFrame(OAuthProviderPreset::GOOGLE->value));
            },
            'refused' => function (WireContractCase $case): void {
                $case->assertSent($this->resetPreviewFrame('oauth:gitlab'));
            },
        ]);
    }

    /** Stores the submitted override and refuses an empty edit without changing the existing value. */
    public function testSetServiceKeyWireContract(): void
    {
        $provider = OAuthProviderPreset::GITHUB->value;
        $this->proveWriteAction(WireContract::read('action/integrations_service_key_set.json'), [
            'refused' => [new HilosIntegrationsServiceKeySetActionDTO($provider, ''), self::STORED_SECRET],
            'reply' => [new HilosIntegrationsServiceKeySetActionDTO($provider, ' fictional-override '), 'fictional-override'],
        ]);
    }

    /** Removes the override after a current confirmation and preserves it when the confirmation is stale. */
    public function testResetServiceKeyWireContract(): void
    {
        $provider = OAuthProviderPreset::GITHUB->value;
        $this->proveWriteAction(WireContract::read('action/integrations_service_key_reset.json'), [
            'refused' => [new HilosIntegrationsServiceKeyResetActionDTO($provider, ServiceKeySource::ENV, false), self::STORED_SECRET],
            'reply' => [new HilosIntegrationsServiceKeyResetActionDTO($provider, ServiceKeySource::NONE, false), null],
        ]);
    }

    /** Stores a client secret for the GitHub provider; the Google provider keeps none. */
    protected function setUpInTransaction(): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: self::PROVIDER_WRITER), static function (): void {
            Hilos::$db->oauthProviders->actions->add(OAuthProviderPreset::GITHUB->value)
                ->actions->writeClientSecret(self::STORED_SECRET);
        });
    }

    /**
     * @param WireContract $contract Service-key write sample with the refusal before the successful write
     * @param array<string, array{HilosIntegrationsServiceKeySetActionDTO|HilosIntegrationsServiceKeyResetActionDTO, ?string}> $scenarios
     *     Expected request DTO and persisted client secret for each reply
     */
    private function proveWriteAction(WireContract $contract, array $scenarios): void
    {
        $proofs = [];
        $sent = [];
        foreach ($scenarios as $name => [$expected, $stored]) {
            $proofs[$name . '-request'] = function (WireContractCase $case) use ($expected, $stored, $name, &$sent): void {
                $sent[$name] = $this->writeFrame($case, $expected, $stored);
            };
            $proofs[$name] = static function (WireContractCase $case) use ($name, &$sent): void {
                self::assertArrayHasKey($name, $sent, 'The sample places each reply after its request');
                $case->assertSent($sent[$name]);
            };
        }
        $contract->prove($proofs);
    }

    /**
     * @param WireContractCase $case Browser action frame to decode and dispatch
     * @param HilosIntegrationsServiceKeySetActionDTO|HilosIntegrationsServiceKeyResetActionDTO $expected Decoded request
     * @param ?string $stored Expected client secret after the action
     * @return string Text of the addressed reply emitted by the page
     */
    private function writeFrame(
        WireContractCase $case,
        HilosIntegrationsServiceKeySetActionDTO|HilosIntegrationsServiceKeyResetActionDTO $expected,
        ?string $stored,
    ): string {
        $action = $expected->getAction();
        $request = WireContractServer::receiveAction($case->json(), self::ACCEPT_KEY, [$action]);
        self::assertSame($action, $request->action);
        self::assertSame('1', $request->requestId);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        $factory = $this->pageFactory();
        $dto = $factory->createActionPayloadDTO($request->action, $request->data);
        self::assertInstanceOf($expected::class, $dto);
        $router = new PageSignalRouter($factory, new ActionRouteConfig([$action => ServiceKeyResetPreviewPage::PAGE]));
        ExecutionContext::run(
            new ExecutionFrame(agentId: self::PROVIDER_WRITER),
            static fn () => $router->dispatchAction($request, 'websocket'),
        );
        self::assertSame(
            [['provider_key' => $expected->code, 'client_secret' => $stored]],
            Database::sql('SELECT provider_key, client_secret FROM hilos_oauth_provider')->rows(),
        );
        self::assertEquals($expected, $dto);

        $reply = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($reply);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return WireContractServer::addressed($reply, self::ACCEPT_KEY);
    }

    /**
     * @param string $code Service key the administrator asks about
     * @return string Text of the one frame the page answers the first action of a fresh connection with
     */
    private function resetPreviewFrame(string $code): string
    {
        $router = new PageSignalRouter(
            $this->pageFactory(),
            new ActionRouteConfig([HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET_INFO => ServiceKeyResetPreviewPage::PAGE]),
        );

        $router->dispatchAction(
            new WebSocketActionSignalDTO(self::ACCEPT_KEY, HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET_INFO, ['code' => $code], '1'),
            'websocket',
        );

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return WireContractServer::frame($signal);
    }

    /** @return HilosPageFactory The project's own factory, building the tab for the index agent */
    private function pageFactory(): HilosPageFactory
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('integrations-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));

        return new HilosPageFactory($agent, ServiceKeyResetPreviewHilos::class);
    }
}

/** A project serving the Service keys tab and offering GitHub and Google sign-in, neither with an environment default. */
abstract class ServiceKeyResetPreviewHilos extends Hilos
{
    public const array PAGES = [ServiceKeyResetPreviewPage::PAGE => ServiceKeyResetPreviewPage::class];

    protected const string OAUTH_PROVIDER_DIRECTORY = ServiceKeyResetPreviewDirectory::class;
}

/** GitHub and Google presets without environment keys. */
final class ServiceKeyResetPreviewDirectory extends OAuthProviderDirectory
{
    /** @return array<string, OAuthProviderDescriptor> Descriptors keyed by provider key */
    protected static function providers(): array
    {
        return [
            OAuthProviderPreset::GITHUB->value => OAuthProviderDescriptor::fromPreset(OAuthProviderPreset::GITHUB, 'GitHub'),
            OAuthProviderPreset::GOOGLE->value => OAuthProviderDescriptor::fromPreset(OAuthProviderPreset::GOOGLE, 'Google'),
        ];
    }
}

/** The framework's Service keys tab, served by the index agent as a project would serve it. */
final class ServiceKeyResetPreviewPage extends AbstractHilosIntegrationsSecretsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}
