<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Integrations\ServiceKey;

use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;

final class ServiceKeyTestRouter extends SignalRouter
{
    /** @return class-string<Hilos> Facade bound by this test */
    protected function hilosClass(): string
    {
        return Hilos::appClass();
    }
}
