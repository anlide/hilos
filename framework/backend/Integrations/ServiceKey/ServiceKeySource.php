<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

/**
 * Where a service key is configured.
 */
enum ServiceKeySource: string
{
    case HERE = 'here';
    case ENV = 'env';
    case NONE = 'none';
}
