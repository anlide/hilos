<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Integration;

use Demo\EcommerceShop\Core\Socket\Client\EcommerceShopWebSocketClient;
use Demo\EcommerceShop\Hilos;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\DTO\PageMovedSignalData;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Socket\WebSocket\DTO\PageSubscriptionProof;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use ReflectionClass;
use ReflectionMethod;

/** Reads browser cases through the shop's socket entry and registered action DTO. */
trait ShopWireContract
{
    private const string WIRE_SAMPLES = __DIR__ . '/../wire-contracts';

    /**
     * @param WireContractCase $case Browser case from the sample
     * @param string $acceptKey Connection receiving the request
     * @param class-string<ActionPayloadDTO> $payloadType Registered DTO for the action
     */
    private function assertShopClientReceives(WireContractCase $case, string $acceptKey, string $payloadType): void
    {
        $client = new ReflectionClass(EcommerceShopWebSocketClient::class)->newInstanceWithoutConstructor();
        $client->acceptKey = $acceptKey;
        new ReflectionMethod(EcommerceShopWebSocketClient::class, 'onFrame')->invoke($client, $case->json());

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertNotNull($signal);
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_TYPE], $signal->signalType->getType());
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
        self::assertSame($acceptKey, $signal->data->acceptKey);
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_ACTION], $signal->signalName->getName());
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_ACTION], $signal->data->action);
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_REQUEST_ID] ?? null, $signal->data->requestId);
        self::assertSame($case->frame[PageSubscriptionProof::pageSubscriptionProof] ?? null, $signal->data->pageSubscriptionProof);
        $payload = new HilosPageFactory($this->createStub(PageAgentInterface::class), Hilos::class)
            ->createActionPayloadDTO($signal->data->action, $signal->data->data);
        self::assertInstanceOf($payloadType, $payload);
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_DATA], $payload->toArray());
    }

    /**
     * @param string $acceptKey Connection awaiting the answer
     * @param string $name Expected signal name for the answer
     * @return SignalDTO The sole page answer queued for the subscription
     */
    private function takeShopPageSignal(string $acceptKey, string $name): SignalDTO
    {
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if (
                $signal->data instanceof WebSocketSignalData
                && ($signal->data->data instanceof PageResponseSignalData
                    || $signal->data->data instanceof PageSubscriptionErrorSignalData
                    || $signal->data->data instanceof PageMovedSignalData)
            ) {
                $frames[] = $signal;
            }
        }
        self::assertCount(1, $frames);
        self::assertSame($acceptKey, $frames[0]->data->targetAcceptKey);
        self::assertSame($name, $frames[0]->signalName->getName());

        return $frames[0];
    }

    /**
     * @param WireContractCase $case Expected full action acknowledgement
     * @param string $acceptKey Connection awaiting the acknowledgement
     */
    private function assertShopActionAnswer(WireContractCase $case, string $acceptKey): void
    {
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if (in_array($signal->signalName->getName(), [SignalConstants::ACTION_SUCCESS, SignalConstants::ACTION_ERROR], true)) {
                $frames[] = $signal;
            }
        }
        self::assertCount(1, $frames);
        self::assertInstanceOf(WebSocketSignalData::class, $frames[0]->data);
        self::assertSame($acceptKey, $frames[0]->data->targetAcceptKey);
        $case->assertSent(WireContractServer::frame($frames[0]));
    }
}
