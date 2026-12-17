<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;

/** A signal router over the pages and routes of the test project it is given. */
final class TestProjectSignalRouter extends SignalRouter
{
    /** @param class-string<Hilos> $project Test project whose topology the router serves */
    public function __construct(private readonly string $project)
    {
        parent::__construct();
    }

    /** @return class-string<Hilos> The test project */
    protected function hilosClass(): string
    {
        return $this->project;
    }
}
