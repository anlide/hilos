<?php

declare(strict_types=1);

namespace Hilos\I18n\Cldr;

/**
 * Broad category of a CLDR release fetch or validation failure.
 */
enum CldrFailureKind: string
{
    case Unavailable = 'unavailable';
    case Corrupt = 'corrupt';
}
