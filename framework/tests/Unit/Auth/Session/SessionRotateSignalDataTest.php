<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\Session;

use Hilos\Auth\Session\DTO\SessionRotateSignalData;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use PHPUnit\Framework\TestCase;

/**
 * The login rotation's hand-off to the browser, as it leaves the server.
 */
final class SessionRotateSignalDataTest extends TestCase
{
    /**
     * The rotation signal, built in the shape {@see AbstractAgent::sendToUser()} gives it and encoded by the daemon's
     * own encoder, leaves as the frame of the wire contract sample — the ticket and nothing else.
     */
    public function testSendsTheRotationTicketFrameOfItsWireContractSample(): void
    {
        WireContract::read('frame/hilos_session_rotate.json')->prove([
            'ticket' => fn(WireContractCase $case) => $case->assertSent(
                WireContractServer::frame(self::rotationSignal('a1b2c3d4e5f60718293a4b5c6d7e8f90')),
            ),
        ]);
    }

    /**
     * @param string $ticket One-time ticket the logged-in connection presents on its next handshake
     * @return SignalDTO Rotation signal addressed to one tab, built like an agent's sendToUser
     */
    private static function rotationSignal(string $ticket): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::AGENT, type: 'chat'),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(HilosSignalConstants::HILOS_SESSION_ROTATE),
            new WebSocketSignalData(data: new SessionRotateSignalData($ticket), targetAcceptKey: 'tab'),
        );
    }
}
