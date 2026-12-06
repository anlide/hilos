<?php

declare(strict_types=1);

namespace Hilos\Runtime\Stream;

/** @internal One row's next physical thaw as observed by notices refused since its previous thaw. */
final class RtWorkerThawWrite
{
    public int $visits = 0;
    public bool $written = false;
}
