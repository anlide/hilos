<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend;

use Hilos\Socket\WebSocket\WebSocketFrameDTO;

/**
 * A frame reader whose handleFrame compares no payload: it declares no text frame, and that is no line.
 */
final class QuietFrameReader
{
    /**
     * @param string $type Type of the frame read off the socket
     */
    protected function onFrame(string $type): void
    {
        switch ($type) {
            case WireNames::PING:
                break;
        }
    }

    /** @param WebSocketFrameDTO $frame Frame read off the socket */
    private function handleFrame(WebSocketFrameDTO $frame): void
    {
        $this->onFrame($frame->payload);
    }
}
