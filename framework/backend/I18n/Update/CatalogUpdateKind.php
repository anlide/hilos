<?php

declare(strict_types=1);

namespace Hilos\I18n\Update;

/** Whether a history row records an external attempt or a built-in catalog event. */
enum CatalogUpdateKind: string
{
    case External = 'external';
    case BuiltIn = 'built_in';
}
