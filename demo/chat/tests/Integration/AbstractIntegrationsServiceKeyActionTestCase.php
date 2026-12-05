<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\Hilos\DemoHilosAgent;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Hilos;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Constants\SignalConstants;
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
use Hilos\Runtime\State\Item\AdminViewModeRuntime;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;

/** Mounts the GitHub row, owning agent, and browser for Integrations key actions. */
abstract class AbstractIntegrationsServiceKeyActionTestCase extends IntegrationTestCase
{
    /**
     * @param string $acceptKey Signed-in connection key
     * @param bool $admin Whether the connection has administrator rights
     * @param string $userName Name of the temporary signed-in user
     * @param string $clientId Stored client ID for the scenario
     * @param list<string> $envKeys Environment defaults to clear and restore
     * @param callable(DemoHilosAgent):void $test Case to run with the mounted fixture
     * @param ?string $clientSecret Secret to store, or null for an incomplete pair
     * @param ?string $scope Scope to store, or null to leave its prior value
     */
    protected function withGitHubProvider(
        string $acceptKey,
        bool $admin,
        string $userName,
        string $clientId,
        array $envKeys,
        callable $test,
        ?string $clientSecret = null,
        ?string $scope = null,
    ): void {
        $agent = new DemoHilosAgent();
        $providerKey = OAuthProviderPreset::GITHUB->value;
        $snapshot = (Hilos::$db->oauthProviders[$providerKey] ?? null)?->rawSnapshotForTest();
        $previousEnv = [];
        foreach ($envKeys as $key) {
            $previousEnv[$key] = getenv($key);
        }
        $previousRouter = Hilos::$sr;
        $previousBrowser = Hilos::$browser;
        $mode = Hilos::$rt->hilosAdminViewModeRuntime;
        self::assertNotNull($mode);
        $previousMode = $mode->enabled;
        TruthSourceRegistry::register(HilosDbContext::oauthProviders, TruthSourceKeys::all(), $agent->getId());
        RtTruthSourceRegistry::register(ChatRtContext::connections, TruthSourceKeys::all(), $acceptKey);
        RtTruthSourceRegistry::registerDaemon(AdminViewModeRuntime::RT_ITEM);

        try {
            Hilos::initBrowser();
            Hilos::initSignalRouter(new ChatSignalRouter());
            foreach ($envKeys as $key) {
                putenv($key . '=');
            }
            $this->underAgent($agent, static function () use ($providerKey, $clientId, $clientSecret, $scope): void {
                $row = Hilos::$db->oauthProviders[$providerKey] ?? Hilos::$db->oauthProviders->actions->add($providerKey);
                $row->actions->updateClientId($clientId);
                if ($scope !== null) {
                    $row->actions->updateScope($scope);
                }
                $row->actions->writeClientSecret($clientSecret);
            });

            $user = Hilos::$db->users->actions->createWithName($userName);
            $connection = null;
            try {
                $user->actions->setAdmin($admin);
                $connection = Hilos::$rt->connections->actions->register($acceptKey, (int) $user->id);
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
                foreach ($previousEnv as $key => $value) {
                    putenv($value === false ? $key : $key . '=' . $value);
                }
                $mode->actions->set($previousMode);
                RtTruthSourceRegistry::unregisterDaemon(AdminViewModeRuntime::RT_ITEM);
                RtTruthSourceRegistry::unregisterAgent($acceptKey);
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

    /**
     * @param DemoHilosAgent $agent Index agent owning the page and the provider row
     * @param WebSocketActionSignalDTO $request Action to dispatch through the page router
     * @param list<string> $withheld Values that must stay out of every queued frame
     * @return list<SignalDTO> Signals emitted by the action
     */
    protected function dispatchServiceKeyAction(DemoHilosAgent $agent, WebSocketActionSignalDTO $request, array $withheld): array
    {
        $router = new PageSignalRouter(new HilosPageFactory($agent, Hilos::class), new ActionRouteConfig(Hilos::getPageActionRoutes()));
        $this->underAgent($agent, static fn () => $router->dispatchAction($request, 'websocket'));

        $frames = [];
        while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $encoded = json_encode($frame->toArray(), JSON_THROW_ON_ERROR);
            foreach ($withheld as $value) {
                self::assertStringNotContainsString($value, $encoded);
            }
            $frames[] = $frame;
        }

        return $frames;
    }

    /**
     * @param list<SignalDTO> $frames Queued frames
     * @param string $name Signal name to find
     * @return list<SignalDTO> Frames of the requested signal
     */
    protected function framesNamed(array $frames, string $name): array
    {
        return array_values(array_filter($frames, static fn (SignalDTO $frame): bool => $frame->signalName->getName() === $name));
    }

    /**
     * @param list<SignalDTO> $frames Frames queued by a tracked request
     * @param string $action Action whose success is expected
     * @param string $acceptKey Connection that submitted the action
     * @param string $requestId Request correlation ID
     * @return PageActionSuccessSignalData Successful acknowledgement
     */
    protected function successAck(array $frames, string $action, string $acceptKey, string $requestId): PageActionSuccessSignalData
    {
        $acks = $this->framesNamed($frames, SignalConstants::ACTION_SUCCESS);
        self::assertCount(1, $acks);
        self::assertInstanceOf(WebSocketSignalData::class, $acks[0]->data);
        self::assertSame($acceptKey, $acks[0]->data->targetAcceptKey);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $acks[0]->data->data);
        self::assertSame($action, $acks[0]->data->data->action);
        self::assertSame($requestId, $acks[0]->data->data->requestId);
        self::assertSame('success', $acks[0]->data->data->getEnvelopeOutcome());

        return $acks[0]->data->data;
    }

    /**
     * @param list<SignalDTO> $frames Frames queued by a viewer's action
     * @param string $action Action that should be refused
     * @param string $acceptKey Connection that submitted the action
     * @param string $requestId Request correlation ID
     */
    protected function assertViewModeRefusal(array $frames, string $action, string $acceptKey, string $requestId): void
    {
        self::assertCount(1, $frames);
        self::assertSame(SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $frames[0]->data);
        self::assertSame($acceptKey, $frames[0]->data->targetAcceptKey);
        self::assertInstanceOf(PageActionErrorSignalData::class, $frames[0]->data->data);
        self::assertSame($action, $frames[0]->data->data->action);
        self::assertSame($requestId, $frames[0]->data->data->requestId);
        self::assertSame('fail', $frames[0]->data->data->getEnvelopeOutcome());
        self::assertSame('view_mode', $frames[0]->data->data->errorCode);
    }
}
