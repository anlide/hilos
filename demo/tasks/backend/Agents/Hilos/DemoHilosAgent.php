<?php

declare(strict_types=1);

namespace Demo\Tasks\Agents\Hilos;

use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;

/**
 * DemoHilosAgent - Concrete Hilos index agent for the tasks demo.
 *
 * Owns the framework Hilos admin pages (dashboard, settings, users, backup).
 *
 * The admin grant seam is NOT here any more (HIL-729): the command moved to the
 * sessions library, because what it writes ends in a person's open tabs being told.
 */
final class DemoHilosAgent extends AbstractHilosIndexAgent
{
    public const array OWNS_DB = [
        HilosDbContext::llmProviderKeys => [TruthSourceOperation::Add, TruthSourceOperation::Update],
    ];
}
