<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\Hilos\DemoHilosAgent;
use Demo\Chat\Auth\ChatOAuthProviderDirectory;
use Demo\Chat\Constants\ChatEnvConstants;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Hilos;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Hilos\Auth\Method\DTO\AuthMethodsSignalData;
use Hilos\Auth\OAuth\OAuthConfigResolver;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeySetActionDTO;
use Hilos\Runtime\State\Item\AdminViewModeRuntime;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;

/** Exercises the Chat Integrations write and its replies through the page dispatcher. */
final class IntegrationsServiceKeySetActionTest extends IntegrationTestCase
{
    private const string ACCEPT_KEY = 'integrations-service-key-test';
    private const string REQUEST_ID = 'set-github-client-secret';
    private const string CLIENT_ID = 'integrations-test-client';
    private const string SECRET = 'integrations-test-secret';

    /** A stored client ID becomes usable when the administrator saves its secret. */
    public function testSetMakesGitHubAvailableAndAcknowledgesWithoutTheSecret(): void
    {
        $this->withGitHubClientId(true, function (DemoHilosAgent $agent): void {
            $provider = ChatOAuthProviderDirectory::get(OAuthProviderPreset::GITHUB->value);
            self::assertNotNull($provider);
            $resolver = new OAuthConfigResolver();
            self::assertFalse($resolver->isReady($provider));
            $expectedReadiness = array_column(
                AuthMethodsSignalData::current()->authMethods,
                AuthMethodsSignalData::ready,
                AuthMethodsSignalData::key,
            );
            self::assertFalse($expectedReadiness[$provider->key] ?? null);

            $frames = $this->dispatchSet($agent);

            self::assertTrue($resolver->isReady($provider));
            $config = $resolver->providerConfig($provider);
            self::assertNotNull($config);
            self::assertSame(self::CLIENT_ID, $config->clientId);
            self::assertSame(self::SECRET, $config->clientSecret);

            $acks = array_values(array_filter($frames, static fn (SignalDTO $frame): bool =>
                $frame->signalName->getName() === SignalConstants::ACTION_SUCCESS));
            self::assertCount(1, $acks);
            self::assertInstanceOf(WebSocketSignalData::class, $acks[0]->data);
            self::assertSame(self::ACCEPT_KEY, $acks[0]->data->targetAcceptKey);
            self::assertInstanceOf(PageActionSuccessSignalData::class, $acks[0]->data->data);
            self::assertSame(HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_SET, $acks[0]->data->data->action);
            self::assertSame(self::REQUEST_ID, $acks[0]->data->data->requestId);
            self::assertSame('success', $acks[0]->data->data->getEnvelopeOutcome());
            self::assertNull($acks[0]->data->data->reply);

            $broadcasts = array_values(array_filter($frames, static fn (SignalDTO $frame): bool =>
                $frame->signalName->getName() === HilosSignalConstants::HILOS_AUTH_METHODS));
            self::assertCount(1, $broadcasts);
            self::assertSame(SignalTypeConstants::WS_ALL_CONNECTED, $broadcasts[0]->signalType->getType());
            self::assertInstanceOf(WebSocketSignalData::class, $broadcasts[0]->data);
            self::assertInstanceOf(AuthMethodsSignalData::class, $broadcasts[0]->data->data);
            $expectedReadiness[$provider->key] = true;
            self::assertSame($expectedReadiness, array_column(
                $broadcasts[0]->data->data->authMethods,
                AuthMethodsSignalData::ready,
                AuthMethodsSignalData::key,
            ));
        });
    }

    /** A signed-in viewer gets the view-mode refusal and the provider row stays as it was. */
    public function testViewerCannotSetTheGitHubSecret(): void
    {
        $this->withGitHubClientId(false, function (DemoHilosAgent $agent): void {
            $before = Hilos::$db->oauthProviders[OAuthProviderPreset::GITHUB->value]->rawSnapshotForTest()->toArray();

            $frames = $this->dispatchSet($agent);

            self::assertCount(1, $frames);
            self::assertSame(SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
            self::assertInstanceOf(WebSocketSignalData::class, $frames[0]->data);
            self::assertSame(self::ACCEPT_KEY, $frames[0]->data->targetAcceptKey);
            self::assertInstanceOf(PageActionErrorSignalData::class, $frames[0]->data->data);
            self::assertSame(HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_SET, $frames[0]->data->data->action);
            self::assertSame(self::REQUEST_ID, $frames[0]->data->data->requestId);
            self::assertSame('fail', $frames[0]->data->data->getEnvelopeOutcome());
            self::assertSame('view_mode', $frames[0]->data->data->errorCode);
            self::assertSame($before, Hilos::$db->oauthProviders[OAuthProviderPreset::GITHUB->value]->rawSnapshotForTest()->toArray());
        });
    }

    /**
     * @param DemoHilosAgent $agent Index agent owning the Integrations page and the provider row
     * @return list<SignalDTO> Queued frames whose serialized forms omit the submitted secret
     */
    private function dispatchSet(DemoHilosAgent $agent): array
    {
        $router = new PageSignalRouter(new HilosPageFactory($agent, Hilos::class), new ActionRouteConfig(Hilos::getPageActionRoutes()));
        $request = new WebSocketActionSignalDTO(self::ACCEPT_KEY, HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_SET, [
            HilosIntegrationsServiceKeySetActionDTO::code => OAuthProviderPreset::GITHUB->value,
            HilosIntegrationsServiceKeySetActionDTO::value => self::SECRET,
        ], self::REQUEST_ID);
        $this->underAgent($agent, static fn () => $router->dispatchAction($request, 'websocket'));

        $frames = [];
        while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
            self::assertStringNotContainsString(self::SECRET, json_encode($frame->toArray(), JSON_THROW_ON_ERROR));
            $frames[] = $frame;
        }

        return $frames;
    }

    /**
     * Sets up a signed-in connection and an incomplete GitHub pair, then restores the original row and environment.
     *
     * @param bool $admin Whether the connection has administrator rights
     * @param callable(DemoHilosAgent):void $test Case to run with the fixture
     */
    private function withGitHubClientId(bool $admin, callable $test): void
    {
        $agent = new DemoHilosAgent();
        $providerKey = OAuthProviderPreset::GITHUB->value;
        $snapshot = (Hilos::$db->oauthProviders[$providerKey] ?? null)?->rawSnapshotForTest();
        $envKey = ChatEnvConstants::OAUTH_GITHUB_CLIENT_SECRET;
        $previousSecret = getenv($envKey);
        $previousRouter = Hilos::$sr;
        $previousBrowser = Hilos::$browser;
        $mode = Hilos::$rt->hilosAdminViewModeRuntime;
        self::assertNotNull($mode);
        $previousMode = $mode->enabled;
        TruthSourceRegistry::register(HilosDbContext::oauthProviders, TruthSourceKeys::all(), $agent->getId());
        RtTruthSourceRegistry::register(ChatRtContext::connections, TruthSourceKeys::all(), self::ACCEPT_KEY);
        RtTruthSourceRegistry::registerDaemon(AdminViewModeRuntime::RT_ITEM);

        try {
            Hilos::initBrowser();
            Hilos::initSignalRouter(new ChatSignalRouter());
            putenv($envKey . '=');
            $this->underAgent($agent, static function () use ($providerKey): void {
                $row = Hilos::$db->oauthProviders[$providerKey] ?? Hilos::$db->oauthProviders->actions->add($providerKey);
                $row->actions->updateClientId(self::CLIENT_ID);
                $row->actions->writeClientSecret(null);
            });

            $user = Hilos::$db->users->actions->createWithName('Integrations test user');
            $connection = null;
            try {
                $user->actions->setAdmin($admin);
                $connection = Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, (int) $user->id);
                $mode->actions->set(true);
                $this->drainSignals();
                $test($agent);
            } finally {
                $connection?->actions->unregister();
                $user->actions->delete();
            }
        } finally {
            try {
                $this->underAgent($agent, static function () use ($providerKey, $snapshot): void {
                    $row = Hilos::$db->oauthProviders[$providerKey] ?? null;
                    if ($snapshot === null) {
                        $row?->actions->deleteForTest();
                    } else {
                        $row->actions->restoreRawForTest($snapshot);
                    }
                });
            } finally {
                putenv($previousSecret === false ? $envKey : $envKey . '=' . $previousSecret);
                $mode->actions->set($previousMode);
                RtTruthSourceRegistry::unregisterDaemon(AdminViewModeRuntime::RT_ITEM);
                RtTruthSourceRegistry::unregisterAgent(self::ACCEPT_KEY);
                TruthSourceRegistry::unregisterAgent($agent->getId());
                Hilos::$sr = $previousRouter;
                if ($previousBrowser === null) {
                    Hilos::resetBrowser();
                } else {
                    Hilos::initBrowser($previousBrowser);
                }
            }
        }
    }
}
