<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Cluster\ClusterContext;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use PHPUnit\Framework\TestCase;

/**
 * The keepalive text a browser sends on an open connection, read by the real client parser:
 * a text frame holding exactly the sample's text is answered with one pong of the WebSocket
 * protocol and never reaches the signal path as a frame. The browser half of the same sample is
 * proven in `framework/frontend/core/test/connection/HilosConnection.test.ts`.
 */
final class WebSocketClientKeepaliveTest extends TestCase
{
    private ?SignalRouter $previousSignalRouter = null;

    private ?EnvAccessor $previousEnv = null;

    private ?ClusterContext $previousCluster = null;

    /** Give the handshake a signal router of its own and no cluster. */
    protected function setUp(): void
    {
        $this->previousSignalRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        $this->previousEnv = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        $this->previousCluster = Hilos::$cluster;
        Hilos::$cluster = null;
    }

    /** Restore the facade. */
    protected function tearDown(): void
    {
        Hilos::$sr = $this->previousSignalRouter;
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
    }

    /**
     * The text of the sample, masked as a browser must mask it, leaves behind the welcome nothing but a
     * final pong with an empty payload — `0x8A 0x00` — and queues no signal.
     */
    public function testAnswersTheKeepaliveTextOfItsWireContractSampleWithOnePongAndNoSignal(): void
    {
        WireContract::read('frame/ping.json')->prove([
            'keepalive' => function (WireContractCase $case): void {
                $probe = $this->handshakenProbe();
                $welcomed = strlen($probe->outboundBytes());

                $probe->feed(self::maskedTextFrame($case->text()));

                self::assertSame("\x8A\x00", substr($probe->outboundBytes(), $welcomed));
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
            },
        ]);
    }

    /**
     * The handshake announces the new connection on the signal path; that announcement is taken off
     * the queue here, so only what the frame fed next queues is left to look at — and its being there
     * shows the queue looked at afterwards is the one the client writes to.
     *
     * @return WebSocketClientTestProbe Probe with a completed handshake, its welcome already queued
     */
    private function handshakenProbe(): WebSocketClientTestProbe
    {
        $probe = WebSocketClientTestProbe::createSocketless();
        $probe->feed(
            "GET /ws HTTP/1.1\r\n"
            . "Host: localhost:8092\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . 'Sec-WebSocket-Key: ' . base64_encode('0123456789abcdef') . "\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "\r\n",
        );
        self::assertTrue($probe->handshakeDone());
        $announced = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $announced[] = $signal;
        }
        self::assertNotSame([], $announced, 'The handshake announces the connection on the router the client queues to');

        return $probe;
    }

    /**
     * @param string $text Payload shorter than 126 bytes
     * @return string A final text frame as a browser sends it, masked
     */
    private static function maskedTextFrame(string $text): string
    {
        $mask = 'mask';

        return "\x81" . chr(0x80 | strlen($text)) . $mask
            . ($text ^ substr(str_repeat($mask, intdiv(strlen($text), 4) + 1), 0, strlen($text)));
    }
}
