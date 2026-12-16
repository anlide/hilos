<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\demo\alpha\backend;

use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\FrameReader;

/**
 * Reads frames of its own — over the framework's labels and past them — where the guard cannot see them.
 */
final class AlphaFrameReader extends FrameReader
{
    /**
     * @param string $type Type of the frame read off the socket
     */
    protected function onFrame(string $type): void
    {
    }

    /**
     * @param string $type Type no label read
     */
    protected function onUnknownFrame(string $type): void
    {
    }

    /**
     * Drops binary frames received by the project reader.
     *
     * @param string $payload Bytes carried by a browser frame
     */
    protected function onFrameBinary(string $payload): void
    {
    }
}
