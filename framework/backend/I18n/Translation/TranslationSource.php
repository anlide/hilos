<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/** Origin of a translation declaration. */
enum TranslationSource: string
{
    case FRAMEWORK = 'framework';
    case PROJECT = 'project';
}
