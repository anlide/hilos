<?php

declare(strict_types=1);

namespace Demo\Chat\Agents\Hilos;

use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;

/**
 * DemoHilosAgent - Concrete Hilos index agent for chat demo.
 *
 * Handles Hilos dashboard, settings and i18n pages in the demo project.
 */
final class DemoHilosAgent extends AbstractHilosIndexAgent
{
    public const array OWNS_DB = [
        HilosDbContext::llmProviderKeys => [TruthSourceOperation::Add, TruthSourceOperation::Update],
    ];
}
