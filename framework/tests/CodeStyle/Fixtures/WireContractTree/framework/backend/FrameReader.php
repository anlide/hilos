<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend;

/**
 * Stands in for the production frame reader: every case label of onFrame is a frame a browser sends.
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

    private function accept(): void
    {
    }
}
