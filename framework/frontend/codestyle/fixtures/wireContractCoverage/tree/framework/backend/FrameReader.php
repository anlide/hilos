<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\BrowserWireContractTree\framework\backend;

final class FrameReader
{
    private const string PING = 'ping';

    protected function onFrame(string $type): void
    {
        switch ($type) {
            case self::PING:
                break;
        }
    }
}
