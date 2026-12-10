<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

/** A prepared standalone write waiting for the ordinary RT FIFO. */
enum FreezeWindowWritePause
{
    case RtCapacity;
}
