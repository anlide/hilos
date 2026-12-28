<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Composer\Autoload\ClassLoader;
use Demo\OnlineTesting\Agents\OnlineTestingAgent;
use Demo\OnlineTesting\Runtime\View\Context\OnlineTestingRtContext;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Hilos;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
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
     * @return WebSocketActionSignalDTO The request the socket reader queued, for the agent's page router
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
    ): WebSocketActionSignalDTO {
        if ($requestId === null) {
            self::assertArrayNotHasKey(SignalPayloadConstants::FIELD_REQUEST_ID, $case->frame);
        } else {
            self::assertArrayHasKey(SignalPayloadConstants::FIELD_REQUEST_ID, $case->frame);
            self::assertSame($requestId, $case->frame[SignalPayloadConstants::FIELD_REQUEST_ID]);
        }

        $signal = WireContractServer::receiveActionSignal($case->json(), $acceptKey, [$action]);
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_TYPE], $signal->signalType->getType());
        self::assertSame($action, $signal->signalName->getName());
        $request = $signal->data;
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $request);
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_ACTION], $request->action);
        self::assertSame($requestId, $request->requestId);
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_DATA], $request->data);

        $destinations = Hilos::$sr->getDestinations($signal);
        self::assertCount(1, $destinations);
        self::assertInstanceOf(AgentDestination::class, $destinations[0]);
        self::assertSame($owner->getType(), $destinations[0]->agentType);

        $payload = Hilos::$sr->createAgentActionPayloadDTO($action, $request->data, $destinations[0]->agentType);
        self::assertInstanceOf($payloadClass, $payload);
        self::assertSame($normalizedData ?? $expectedData, $payload->toArray());
        self::assertSame($expectedData, $request->data);

        return $request;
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
            return WireContractServer::actionReply($carry(), $request->acceptKey);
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
        while (($queued = self::nextSessionSignal($recipient)) !== null) {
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
     * Takes the next queued signal the way the worker of the agent that holds the sockets would meet it.
     *
     * The ticket and the action reply of a session frame leave behind its confirmed handshakes. A signed-in
     * tab's handshake is confirmed as it is queued, so they follow it in the call that applied the frame. A
     * guest's waits for the receipt of the export group, and they leave on the tick the agent gets once the
     * queue has run empty. A tab shown the "Access closed" card joins that group, any other guest leaves it,
     * and here never held it.
     *
     * @param ?AbstractAgent $holder Agent that holds the sockets, or null when the carrier has none
     * @return ?SignalDTO Next signal, or null when the tick queued nothing either
     */
    private static function nextSessionSignal(?AbstractAgent $holder): ?SignalDTO
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        if ($signal === null && $holder !== null) {
            ExecutionContext::run(new ExecutionFrame(agentId: $holder->getId()), static fn () => $holder->onTick());
            $signal = Hilos::$sr->getNextQueuedSignal();
        }
        if ($signal instanceof GroupOperationDispatch && $signal->socketReplies !== null) {
            $joins = $signal->operation->kind === ConnectionsOrderKind::JoinGroup;
            $signal->complete?->__invoke($joins ? ConnectionOrderResult::Applied : ConnectionOrderResult::Absent, null);
        }

        return $signal;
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
