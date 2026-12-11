<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\OAuth\OAuthProviderDescriptor;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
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
use Hilos\Hilos;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsSecretsPage;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetInfoActionDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use Hilos\Users\AccountStandingResolver;

/**
 * The reset preview of the Service keys tab against its wire contract sample. The answers stand here and not beside
 * the page's unit test because the value set here is a provider's stored client secret: the OAuth key source reads it
 * only from a mounted framework database, so without one no key is ever set here.
 */
#[IntegrationTest]
final class HilosIntegrationsSecretsPageIntegrationTest extends HilosIntegrationsSecretsPageEnvironment
{
    private const string ACCEPT_KEY = 'service-keys-admin';

    /**
     * The request of the sample reaches the server as the page's own reset-preview payload, and the page answers a key
     * with a value set here, a key without one and a key it does not know with the sample's three frames.
     */
    public function testAnswersTheResetPreviewFramesOfItsWireContractSample(): void
    {
        WireContract::read('action/integrations_service_key_reset_info.json')->prove([
            'request' => function (WireContractCase $case): void {
                $client = WebSocketClientTestProbe::createSocketless();
                $client->acceptKey = self::ACCEPT_KEY;
                $client->acceptedActions = [HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET_INFO];

                $client->acceptJson($case->json());

                $signal = Hilos::$sr->getNextQueuedSignal();
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
                self::assertSame($case->frame[SignalPayloadConstants::FIELD_TYPE], $signal?->signalType->getType());
                self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
                self::assertSame(self::ACCEPT_KEY, $signal->data->acceptKey);
                self::assertSame($case->frame[SignalPayloadConstants::FIELD_ACTION], $signal->data->action);
                self::assertSame($case->frame[SignalPayloadConstants::FIELD_REQUEST_ID], $signal->data->requestId);
                $request = $this->pageFactory()->createActionPayloadDTO($signal->data->action, $signal->data->data);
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

    /** Stores a client secret for the GitHub provider; the Google provider keeps none. */
    protected function setUpInTransaction(): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: self::PROVIDER_WRITER), static function (): void {
            Hilos::$db->oauthProviders->actions->add(OAuthProviderPreset::GITHUB->value)
                ->actions->writeClientSecret('service-key-stored-secret');
        });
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

/**
 * Adds the provider table and the two tables an admin's standing is read from to the parent's schema, and binds an
 * admin connection to a project with two providers.
 */
abstract class HilosIntegrationsSecretsPageEnvironment extends FrameworkRollbackIntegrationTestCase
{
    /** Agent the case's provider rows are written as. */
    protected const string PROVIDER_WRITER = 'service-key-reset-preview-test';

    /** Tables created from their migration stubs beside the parent's, in creation order. */
    private const array TABLES = ['hilos_oauth_provider', 'hilos_user_merge', 'hilos_account_deletion'];

    /** @var class-string<Hilos> Facade bound before the case */
    private string $previousFacade = Hilos::class;
    private ?BrowserContext $previousBrowser = null;
    /** @var list<string> Tables this environment created, including a partial setup */
    private array $createdTables = [];

    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousFacade = Hilos::appClass();
        $this->previousBrowser = Hilos::$browser;
        parent::prepareIntegrationEnvironment();
        foreach (self::TABLES as $table) {
            self::runStub($table, down: false);
            $this->createdTables[] = $table;
        }
        Schema::reset();
        Schema::initialize();
        TruthSourceRegistry::register(HilosDbContext::oauthProviders, TruthSourceKeys::all(), self::PROVIDER_WRITER);
        Hilos::$sr = new SignalRouter();
        AccountStandingResolver::forgetAll();
        ServiceKeyResetPreviewHilos::initBrowser(new IdentityTestBrowser(1, true));
    }

    protected function releaseIntegrationEnvironment(): void
    {
        try {
            AccountStandingResolver::forgetAll();
            TruthSourceRegistry::unregister(HilosDbContext::oauthProviders, self::PROVIDER_WRITER);
            foreach (array_reverse($this->createdTables) as $table) {
                self::runStub($table, down: true);
            }
        } finally {
            $this->createdTables = [];
            try {
                parent::releaseIntegrationEnvironment();
            } finally {
                $this->previousFacade::initBrowser($this->previousBrowser);
                if ($this->previousBrowser === null) {
                    Hilos::resetBrowser();
                }
            }
        }
    }

    /**
     * @param string $table Framework table with a migration stub
     * @param bool $down Whether to drop the table instead of creating it
     */
    private static function runStub(string $table, bool $down): void
    {
        $name = 'create_' . $table;
        if ($down) {
            $name .= '_down';
        }
        Database::sqlRun((string)file_get_contents(dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/{$name}.sql"));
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
