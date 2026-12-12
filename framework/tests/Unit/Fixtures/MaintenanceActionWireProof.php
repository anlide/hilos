<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Fixtures;

use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use PHPUnit\Framework\Assert;

/** The real WebSocket reader and page payload factory used by Maintenance action proofs. */
final class MaintenanceActionWireProof
{
    /** Correlation of the first tracked action on each sample connection. */
    public const string REQUEST_ID = '1';

    /**
     * @param WireContractCase $case Browser request sample
     * @param HilosPageFactory $factory Factory of the page that owns the action
     * @param string $acceptKey Connection the request arrives on
     * @param string $action Action the test page handles
     * @param class-string<ActionPayloadDTO> $payloadClass Expected page DTO
     * @param array<string, mixed> $expectedData Data the page should receive
     */
    public static function request(
        WireContractCase $case,
        HilosPageFactory $factory,
        string $acceptKey,
        string $action,
        string $payloadClass,
        array $expectedData = [],
    ): void {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = $acceptKey;
        $client->acceptedActions = [$action];

        $client->acceptJson($case->json());

        $signal = Hilos::$sr->getNextQueuedSignal();
        Assert::assertNotNull($signal);
        Assert::assertNull(Hilos::$sr->getNextQueuedSignal());
        Assert::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
        Assert::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
        Assert::assertSame($acceptKey, $signal->data->acceptKey);
        Assert::assertSame($action, $signal->data->action);
        Assert::assertSame(self::REQUEST_ID, $signal->data->requestId);

        $dto = $factory->createActionPayloadDTO($signal->data->action, $signal->data->data);
        Assert::assertInstanceOf($payloadClass, $dto);
        Assert::assertSame($action, $dto->getAction());
        Assert::assertSame($expectedData, $dto->toArray());
        Assert::assertSame($case->frame[SignalPayloadConstants::FIELD_DATA], $dto->toArray());
    }

    /**
     * @param WireContractCase $case Server outcome sample
     * @param string $acceptKey Connection that should receive the response
     */
    public static function answer(WireContractCase $case, string $acceptKey): void
    {
        $answer = null;
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            // The circle actions also queue the database notifications of their writes.
            if ($signal->data instanceof DbSyncSignalDataInterface) {
                continue;
            }

            Assert::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            Assert::assertSame($acceptKey, $signal->data->targetAcceptKey);
            Assert::assertNull($answer);
            $answer = $signal;
        }

        Assert::assertNotNull($answer);
        $case->assertSent(WireContractServer::frame($answer));
    }
}
