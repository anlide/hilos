<?php

declare(strict_types=1);

namespace Hilos\Core\Agent\Hilos;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;

/** Cluster owner of the Change Log archive, hosted in a dedicated worker. */
abstract class AbstractHilosChangeLogArchiverAgent extends AbstractHilosAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_CHANGE_LOG_ARCHIVER;

    public const array OWNS_DB = [HilosDbContext::changeLogBatches => [TruthSourceOperation::Add, TruthSourceOperation::Update]];
}
