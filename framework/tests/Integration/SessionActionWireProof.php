<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Composer\Autoload\ClassLoader;
use Demo\OnlineTesting\Agents\OnlineTestingAgent;
use Demo\OnlineTesting\Runtime\View\Context\OnlineTestingRtContext;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Hilos;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use stdClass;

/** Wire checks shared by the in-process session action carriers. */
trait SessionActionWireProof
{
    /**
     * @param WireContractCase $case Browser frame to decode
     * @param AbstractAgent $owner The registered library
     * @param WebSocketActionSignalDTO $request Independently prepared request
     * @param class-string<ActionPayloadDTO> $payloadClass Expected DTO of the agent action
     * @param ?array<string, mixed> $normalizedData Expected DTO fields if it normalizes the wire data
     */
    protected function assertSessionWireRequest(
        WireContractCase $case,
        AbstractAgent $owner,
        WebSocketActionSignalDTO $request,
        string $payloadClass,
        ?array $normalizedData = null,
    ): void {
        self::assertInstanceOf(stdClass::class, json_decode($case->json(), flags: JSON_THROW_ON_ERROR)->data);
        $this->assertWireRequest(
            $case,
            $owner,
            $request->acceptKey,
            $request->action,
            $payloadClass,
            $request->requestId,
            $request->data,
            $normalizedData,
        );
    }

    /**
     * @param WireContractCase $case Browser frame to decode
     * @param AbstractAgent $owner Library that owns the action
     * @param string $acceptKey Connection receiving the browser frame
     * @param string $action Action name accepted on that connection
     * @param class-string<ActionPayloadDTO> $payloadClass Expected DTO of the agent action
     * @param ?string $requestId Expected correlation ID, or null for a notification
     * @param array<string, mixed> $expectedData Independent fields expected on the wire
     * @param ?array<string, mixed> $normalizedData Expected DTO fields if it normalizes the wire data
     */
    private function assertWireRequest(
        WireContractCase $case,
        AbstractAgent $owner,
        string $acceptKey,
        string $action,
        string $payloadClass,
        ?string $requestId,
        array $expectedData,
        ?array $normalizedData = null,
    ): void {
        if ($requestId === null) {
            self::assertArrayNotHasKey(SignalPayloadConstants::FIELD_REQUEST_ID, $case->frame);
        } else {
            self::assertArrayHasKey(SignalPayloadConstants::FIELD_REQUEST_ID, $case->frame);
            self::assertSame($requestId, $case->frame[SignalPayloadConstants::FIELD_REQUEST_ID]);
        }

        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = $acceptKey;
        $client->acceptedActions = [$action];

        $client->acceptJson($case->json());

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_TYPE], $signal?->signalType->getType());
        self::assertSame($action, $signal->signalName->getName());
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
        self::assertSame($acceptKey, $signal->data->acceptKey);
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_ACTION], $signal->data->action);
        self::assertSame($requestId, $signal->data->requestId);
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_DATA], $signal->data->data);

        $destinations = Hilos::$sr->getDestinations($signal);
        self::assertCount(1, $destinations);
        self::assertInstanceOf(AgentDestination::class, $destinations[0]);
        self::assertSame($owner->getType(), $destinations[0]->agentType);

        $payload = Hilos::$sr->createAgentActionPayloadDTO($action, $signal->data->data, $destinations[0]->agentType);
        self::assertInstanceOf($payloadClass, $payload);
        self::assertSame($normalizedData ?? $expectedData, $payload->toArray());
        self::assertSame($expectedData, $signal->data->data);
    }

    /**
     * @param AbstractAgent $owner Library that runs the action
     * @param WebSocketActionSignalDTO $request Independent request for the server to answer
     * @return string The one correlated reply the daemon would write after the queue settles
     */
    private function choiceReplyFrame(AbstractAgent $owner, WebSocketActionSignalDTO $request): string
    {
        return $this->sessionReplyFrame($owner, $request, $owner->getId(), $this->carryFrames(...));
    }

    /**
     * @param AbstractAgent $owner Library that runs the action
     * @param WebSocketActionSignalDTO $request Independent request for the server to answer
     * @param ?string $agentId Acting agent, or null under the integration harness's process claims
     * @param callable(): list<SignalDTO> $carry Queue delivery for this integration carrier
     * @return string The one correlated reply the daemon would write after the queue settles
     */
    private function sessionReplyFrame(
        AbstractAgent $owner,
        WebSocketActionSignalDTO $request,
        ?string $agentId,
        callable $carry,
    ): string {
        $previousBrowser = Hilos::$browser;
        Hilos::$browser = new class extends BrowserContext {
            protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
            {
                return ConnectionIdentity::resolved(Hilos::$rt->sessionConnectionsSource()?->get($acceptKey)?->userId);
            }
        };
        try {
            $router = new PageSignalRouter(new HilosPageFactory($owner, Hilos::appClass()), new ActionRouteConfig());
            ExecutionContext::run(
                new ExecutionFrame(agentId: $agentId, acceptKey: $request->acceptKey),
                static fn () => $router->dispatchAction($request, SignalSource::WEBSOCKET),
            );
            $replies = array_values(array_filter(
                $carry(),
                static fn (SignalDTO $signal): bool => in_array(
                    $signal->signalName->getName(),
                    [SignalConstants::ACTION_SUCCESS, SignalConstants::ACTION_ERROR],
                    true,
                ),
            ));
            self::assertCount(1, $replies);
            self::assertInstanceOf(WebSocketSignalData::class, $replies[0]->data);
            self::assertSame($request->acceptKey, $replies[0]->data->targetAcceptKey);

            return WireContractServer::frame($replies[0]);
        } finally {
            Hilos::$browser = $previousBrowser;
        }
    }

    /**
     * Installs the contract's routes and, for deferred cases, a real project session-state recipient.
     *
     * @param callable(?OnlineTestingAgent): void $prove Test cases using the temporary topology
     * @param array<string, string> $tabs Session tokens keyed by accept key for the recipient runtime
     */
    private function withSessionWireTopology(callable $prove, array $tabs = []): void
    {
        $loader = new ClassLoader();
        $loader->addPsr4('Demo\\OnlineTesting\\', dirname(__DIR__, 3) . '/demo/online-testing/backend');
        $loader->register();
        $previousRouter = Hilos::$sr;
        $previousRuntime = Hilos::$rt;
        Hilos::$sr = new SessionActionWireRouter();
        $recipient = null;
        try {
            if ($tabs !== []) {
                $recipient = new OnlineTestingAgent();
                $runtime = new OnlineTestingRtContext();
                $runtime->mountFeatureRuntime([]);
                $runtime->configure();
                $runtime->bindStateCollectionNames();
                Hilos::$rt = $runtime;
                OwnershipDeclaration::claimAll($recipient);
                ExecutionContext::run(new ExecutionFrame(agentId: $recipient->getId()), static function () use ($tabs, $runtime): void {
                    foreach ($tabs as $tab => $token) {
                        $session = Hilos::$db->sessions->findByToken($token);
                        self::assertNotNull($session);
                        $runtime->connections->actions->register($tab, $session->userId, $session->token, (int)$session->id);
                    }
                });
                $this->carrySessionWireQueue();
            }
            $prove($recipient);
        } finally {
            if ($recipient !== null) {
                RtTruthSourceRegistry::unregisterAgent($recipient->getId());
            }
            Hilos::$sr = $previousRouter;
            Hilos::$rt = $previousRuntime;
            $loader->unregister();
        }
    }

    /**
     * Delivers the actual session-state signals while retaining the whole queue for assertions.
     *
     * @param ?OnlineTestingAgent $recipient Host receiving deferred actions
     * @return list<SignalDTO> Frames in delivery order
     */
    private function carrySessionWireQueue(?OnlineTestingAgent $recipient = null): array
    {
        $frames = [];
        while (($queued = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $frames[] = $queued;
            if ($queued->signalName->getName() !== HilosSignalConstants::HILOS_SESSION_STATE
                || $recipient === null
            ) {
                continue;
            }

            $signal = SignalDTO::fromArray($queued->toArray());
            $destinations = Hilos::$sr->getDestinations($signal);
            self::assertCount(1, $destinations);
            self::assertInstanceOf(AgentDestination::class, $destinations[0]);
            self::assertSame(OnlineTestingAgent::AGENT_TYPE, $destinations[0]->agentType);
            self::assertInstanceOf(AgentSignalData::class, $signal->data);
            ExecutionContext::run(new ExecutionFrame(agentId: $recipient->getId()), static fn () => $recipient->onSignalAgent(
                $signal->data,
                SignalSource::describe($signal->signalSource),
                $signal->signalName->getName(),
            ));
        }

        return $frames;
    }

    /**
     * @param AbstractAgent $owner Library that runs the action
     * @param WebSocketActionSignalDTO $request Independent request for the server to answer
     * @param ?OnlineTestingAgent $recipient Host receiving deferred actions
     * @return string The correlated reply written by the dispatcher or session-state recipient
     */
    private function dispatchSessionWireAction(
        AbstractAgent $owner,
        WebSocketActionSignalDTO $request,
        ?OnlineTestingAgent $recipient = null,
    ): string {
        return $this->sessionReplyFrame($owner, $request, null, fn (): array => $this->carrySessionWireQueue($recipient));
    }
}
