<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use PHPUnit\Framework\Assert;

/** Reads the single cold page response from the real subscription dispatch. */
final class ModerationPageWireResponse
{
    /**
     * @param PageSignalRouter $router Dispatcher over the test's mounted page
     * @param WebSocketPageSubscribeSignalDTO $request Opening subscription
     * @return SignalDTO Addressed page response from the queue
     */
    public static function subscribe(PageSignalRouter $router, WebSocketPageSubscribeSignalDTO $request): SignalDTO
    {
        $page = $request->page;
        Assert::assertNotNull($page);
        $router->dispatchPageSubscribe($request, SignalSource::WORKER, $page);
        Hilos::$sr->subscribeToPage($page, $request);

        $responses = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalSource->getSource() !== SignalSource::DB) {
                $responses[] = $signal;
            }
        }
        Assert::assertCount(1, $responses);
        $response = $responses[0];
        Assert::assertSame(SignalTypeConstants::PAGE_RESPONSE, $response->signalName->getName());
        Assert::assertInstanceOf(WebSocketSignalData::class, $response->data);
        Assert::assertSame($request->acceptKey, $response->data->targetAcceptKey);
        Assert::assertInstanceOf(PageResponseSignalData::class, $response->data->data);
        Assert::assertSame($page, $response->data->data->pageKey);

        return $response;
    }
}
