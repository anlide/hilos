<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend;

/**
 * Stands in for the production frame reader: a case label of onFrame or a payload compared in handleFrame is a frame a browser sends.
 */
class FrameReader
{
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

    private function accept(): void
    {
    }
}
