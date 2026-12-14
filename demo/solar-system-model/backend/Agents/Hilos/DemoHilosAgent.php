<?php

declare(strict_types=1);

namespace Demo\SolarSystemModel\Agents\Hilos;

use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;

/** Serves Solar System Model's framework administration and public information pages. */
final class DemoHilosAgent extends AbstractHilosIndexAgent
{
    public const array OWNS_DB = [
        HilosDbContext::llmProviderKeys => [TruthSourceOperation::Add, TruthSourceOperation::Update],
    ];
}
