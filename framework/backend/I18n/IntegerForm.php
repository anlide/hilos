<?php

declare(strict_types=1);

namespace Hilos\I18n;

/** Cardinal categories for integer counts, in CLDR order. */
enum IntegerForm: string
{
    case ZERO = 'zero';
    case ONE = 'one';
    case TWO = 'two';
    case FEW = 'few';
    case MANY = 'many';
    case OTHER = 'other';
}
