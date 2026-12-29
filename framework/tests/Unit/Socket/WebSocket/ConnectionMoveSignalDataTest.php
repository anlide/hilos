<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket\WebSocket;

use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\LocalClientSignalBatch;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Socket\WebSocket\DTO\ConnectionMoveSignalData;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use PHPUnit\Framework\TestCase;

/**
 * The master's request that a tab reconnect, as it leaves the server.
 */
final class ConnectionMoveSignalDataTest extends TestCase
{
    /**
     * The request, built in the shape {@see LocalClientSignalBatch::consumeSignal()} gives it and encoded by the
     * daemon's own encoder, leaves as the frame of the wire contract sample: the wait and nothing else.
     */
    public function testSendsTheMoveFrameOfItsWireContractSample(): void
    {
        WireContract::read('frame/connection_move.json')->prove([
            'leave' => fn(WireContractCase $case) => $case->assertSent(WireContractServer::frame(self::moveSignal(10000))),
        ]);
    }

    /**
     * @param int $waitMs Longest wait for outstanding replies, in milliseconds
     * @return SignalDTO Request addressed to one tab of the sending master
     */
    private static function moveSignal(int $waitMs): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalTypeConstants::CONNECTION_MOVE),
            new WebSocketSignalData(data: new ConnectionMoveSignalData($waitMs), targetAcceptKey: 'tab'),
        );
    }
}
