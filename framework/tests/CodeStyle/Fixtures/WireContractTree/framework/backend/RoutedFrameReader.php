<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend;

/**
 * A frame reader whose onFrame hands its switch to a helper: no label stands where the guard reads them.
 */
final class RoutedFrameReader
{
    /**
     * @param string $type Type of the frame read off the socket
     */
    protected function onFrame(string $type): void
    {
        $this->route($type);
    }

    /**
     * @param string $type Type of the frame read off the socket
     */
    private function route(string $type): void
    {
        switch ($type) {
            case WireNames::PING:
                break;
        }
    }
}
