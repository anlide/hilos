<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/** Why a candidate of a translation lookup was passed over. */
enum TranslationSkipReason: string
{
    case NOT_DECLARED = 'not_declared';
    case INCOMPLETE = 'incomplete';
}
