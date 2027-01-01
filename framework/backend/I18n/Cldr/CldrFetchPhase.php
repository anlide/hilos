<?php

declare(strict_types=1);

namespace Hilos\I18n\Cldr;

/**
 * Observable phase of one CLDR release fetch attempt.
 */
enum CldrFetchPhase: string
{
    case Fetching = 'fetching';
    case Validating = 'validating';
}
