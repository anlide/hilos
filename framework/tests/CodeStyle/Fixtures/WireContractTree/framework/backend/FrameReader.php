<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend;

use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;

/**
 * Stands in for the production reader of JSON, text and binary frames from the browser.
 */
class FrameReader
{
    private const int OPCODE_BINARY = 2;

    /**
     * @param string $type Type of the frame read off the socket
     */
    protected function onFrame(string $type): void
    {
        switch ($type) {
            case WireNames::PING:
                $this->accept();
                break;
            case WireNames::PONG: {
                $this->accept();
                break;
            }
            case 'raw':
                break;
            default:
                $this->onUnknownFrame($type);
        }
    }

    /**
     * @param string $type Type no label read
     */
    protected function onUnknownFrame(string $type): void
    {
    }

    /**
     * @param object $frame Frame read off the socket, its whole text in payload
     */
    private function handleFrame(object $frame): void
    {
        switch ($frame->opcode) {
            case self::OPCODE_BINARY:
                $this->onFrameBinary($frame->payload);
                return;
        }

        if ($frame->payload === WireNames::BEAT) {
            $this->accept();
        } elseif (WireNames::KNOCK === $frame->payload) {
            $this->accept();
        } elseif ($frame->payload === 'hello' || $frame->payload !== WireNames::BLANK) {
            $this->accept();
        } elseif ($frame?->payload == WireNames::TAP) {
            $this->accept();
        } elseif (WireNames::NUDGE != $frame->payload) {
            $this->accept();
        } else {
            $this->onFrame($frame->payload);
        }
    }

    /** @param string $payload Bytes carried by a browser frame */
    protected function onFrameBinary(string $payload): void
    {
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(WireNames::FRAME_BINARY),
            new SignalName(WireNames::FRAME_BINARY),
            new WebSocketFrameBinarySignalDTO(acceptKey: 'fixture', payload: $payload),
        );
    }

    private function accept(): void
    {
    }
}
