<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Hilos;
use Hilos\Pages\Users\AbstractHilosUserPage;
use Hilos\Pages\Users\AbstractHilosUserSessionsPage;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use PHPUnit\Framework\Assert;

/** Socket input and output shared by the Users page integration fixtures. */
final class UsersActionWire
{
    /** @param PageAgentInterface $agent Host for the inherited framework page handlers */
    public function __construct(private readonly PageAgentInterface $agent)
    {
    }

    /**
     * @param WireContractCase $case Browser sample to submit to the socket decoder
     * @param string $acceptKey Connection submitting the action
     * @param string $action Declared action to receive
     * @param class-string<ActionPayloadDTO> $dtoClass Expected payload type
     * @param array<string, int|string|bool> $payload Expected action data
     * @return WebSocketActionSignalDTO Parsed request for the actual page router
     */
    public function receive(
        WireContractCase $case,
        string $acceptKey,
        string $action,
        string $dtoClass,
        array $payload,
    ): WebSocketActionSignalDTO {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = $acceptKey;
        $client->acceptedActions = [$action];
        $client->acceptJson($case->json());

        $signal = Hilos::$sr->getNextQueuedSignal();
        Assert::assertNotNull($signal);
        Assert::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
        Assert::assertNull(Hilos::$sr->getNextQueuedSignal());
        $request = $signal->data;
        Assert::assertInstanceOf(WebSocketActionSignalDTO::class, $request);
        Assert::assertSame($acceptKey, $request->acceptKey);
        Assert::assertSame($action, $request->action);
        Assert::assertSame($payload, $request->data);
        Assert::assertSame('1', $request->requestId);

        $dto = $this->factory()->createActionPayloadDTO($request->action, $request->data);
        Assert::assertInstanceOf($dtoClass, $dto);
        Assert::assertSame($payload, $dto->toArray());

        return $request;
    }

    /** @return PageSignalRouter Dispatcher routing to the declared Overview and Sessions handlers */
    public function router(): PageSignalRouter
    {
        $actionRoutes = [];
        $signalRoutes = [];
        foreach (UsersActionWireApp::PAGES as $page => $class) {
            $actionRoutes += array_fill_keys(array_keys($class::ACTIONS), $page);
            $signalRoutes += array_fill_keys(array_keys($class::SIGNALS[SignalTypeConstants::AGENT_SIGNAL]), $page);
        }

        return new PageSignalRouter(
            $this->factory(),
            new ActionRouteConfig($actionRoutes),
            new SignalRouteConfig([SignalTypeConstants::AGENT_SIGNAL => $signalRoutes]),
        );
    }

    /**
     * @param WireContractCase $case Expected browser answer
     * @param SignalDTO $ack Queued browser answer
     * @param string $acceptKey Connection that should receive it
     */
    public static function assertAnswer(WireContractCase $case, SignalDTO $ack, string $acceptKey): void
    {
        Assert::assertInstanceOf(WebSocketSignalData::class, $ack->data);
        Assert::assertSame($acceptKey, $ack->data->targetAcceptKey);
        $case->assertSent(WireContractServer::frame($ack));
    }

    /** @return HilosPageFactory Normal factory resolving DTO declarations from test topology */
    private function factory(): HilosPageFactory
    {
        return new HilosPageFactory($this->agent, UsersActionWireApp::class);
    }
}

abstract class UsersActionWireApp extends Hilos
{
    public const array PAGES = [
        UsersActionWireCard::PAGE => UsersActionWireCard::class,
        UsersActionWireSessions::PAGE => UsersActionWireSessions::class,
    ];
}

final class UsersActionWireCard extends AbstractHilosUserPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class UsersActionWireSessions extends AbstractHilosUserSessionsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}
