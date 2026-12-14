<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use Hilos\Core\Feature\HilosFeature;
use Hilos\Hilos;

/** Activates provider key storage for tests that supply their own database context. */
abstract class LlmModerationTestHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::MODERATION];
}
