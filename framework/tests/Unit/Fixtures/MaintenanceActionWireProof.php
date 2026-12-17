<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Fixtures;

use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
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
     * @param array<string, mixed> $expectedData Data the page should receive, both on the wire and in its DTO
     * @return WebSocketActionSignalDTO The request the socket reader queued, for the page router
     */
    public static function request(
        WireContractCase $case,
        HilosPageFactory $factory,
        string $acceptKey,
        string $action,
        string $payloadClass,
        array $expectedData = [],
    ): WebSocketActionSignalDTO {
        $request = WireContractServer::receiveAction($case->json(), $acceptKey, [$action]);
        Assert::assertSame($action, $request->action);
        Assert::assertSame(self::REQUEST_ID, $request->requestId);
        Assert::assertSame($expectedData, $request->data);

        $dto = $factory->createActionPayloadDTO($request->action, $request->data);
        Assert::assertInstanceOf($payloadClass, $dto);
        Assert::assertSame($action, $dto->getAction());
        Assert::assertSame($expectedData, $dto->toArray());
        Assert::assertSame($case->frame[SignalPayloadConstants::FIELD_DATA], $dto->toArray());

        return $request;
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
