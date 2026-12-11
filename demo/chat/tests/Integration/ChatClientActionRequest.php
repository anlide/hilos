<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Closure;
use Demo\Chat\Core\Socket\Client\ChatWebSocketClient;
use Demo\Chat\Hilos;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Router\DTO\UnknownActionPayloadDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContractCase;
use ReflectionClass;

/**
 * The receiving side of a chat action's wire contract sample: the request case goes, as text, into the real `onFrame`
 * of a chat client built without a socket, and what the client queued is compared with the frame of the case. The
 * chat client is final and its constructor wants a live socket, so it is built without the constructor - the frame
 * entry reads nothing the constructor sets beyond the accept key, which a handshake would have assigned.
 *
 * The test case using this trait sets `Hilos::$sr` and keeps its queue empty before the call.
 */
trait ChatClientActionRequest
{
    /**
     * Feed the request case to the chat client and compare the action it queued with the case.
     *
     * @param WireContractCase $case Browser case of an action sample
     * @param string $acceptKey Connection the frame arrives on
     */
    private function assertChatClientReceives(WireContractCase $case, string $acceptKey): void
    {
        $client = new ReflectionClass(ChatWebSocketClient::class)->newInstanceWithoutConstructor();
        $client->acceptKey = $acceptKey;
        Closure::bind(
            static function (ChatWebSocketClient $client, string $json): void {
                $client->onFrame($json);
            },
            null,
            ChatWebSocketClient::class,
        )($client, $case->json());

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_TYPE], $signal?->signalType->getType());
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
        self::assertSame($acceptKey, $signal->data->acceptKey);
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_ACTION], $signal->data->action);
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_REQUEST_ID] ?? null, $signal->data->requestId);
        $request = new HilosPageFactory($this->createStub(PageAgentInterface::class), Hilos::class)
            ->createActionPayloadDTO($signal->data->action, $signal->data->data);
        self::assertNotInstanceOf(UnknownActionPayloadDTO::class, $request);
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_DATA], $request->toArray());
    }
}
