<?php

declare(strict_types=1);

namespace Hilos\Auth\WebAuthn;

/** Supplies the signer's challenge bytes in the isolated opening-frame test. */
function random_bytes(int $length): string
{
    return str_repeat('w', $length);
}

/** Fixes the clock used to stamp the signed opening in that same process. */
function time(): int
{
    return 1800000000;
}
