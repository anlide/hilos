<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

/** The side of the socket that sends a wire contract case: its `from` in the sample file. */
enum WireContractSide: string
{
    case Browser = 'browser';
    case Server = 'server';
}
