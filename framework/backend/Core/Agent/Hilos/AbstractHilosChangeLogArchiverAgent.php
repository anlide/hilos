<?php

declare(strict_types=1);

namespace Hilos\Core\Agent\Hilos;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Fs\Exception\FileReadException;
use Hilos\HilosException;
use Throwable;

/** Cluster owner of the Change Log archive, hosted in a dedicated worker. */
abstract class AbstractHilosChangeLogArchiverAgent extends AbstractHilosAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_CHANGE_LOG_ARCHIVER;

    public const array OWNS_DB = [HilosDbContext::changeLogBatches => [TruthSourceOperation::Add, TruthSourceOperation::Update]];

    /**
     * The first pass belongs to this agent instance. No other worker reads the flag.
     * The persisted batch state supplies the recovery facts on every new start.
     */
    private bool $resumePending = false;

    /** Schedule recovery for the first worker pass after startup. */
    public function onStart(): void
    {
        $this->resumePending = true;
    }

    /** Resume interrupted batches once per start, before the worker can idle. */
    public function onTick(): void
    {
        if (!$this->resumePending) {
            return;
        }

        $this->resumePending = false;
        try {
            (new ChangeLogBatchTransfer($this->longOperation(...)))->resumeInterrupted(
                fn (FileReadException $failure) => $this->logAgentError($failure->getMessage()),
            );
        } catch (HilosException $failure) {
            $this->logAgentError('Cannot resume interrupted change log archives: ' . $failure->getMessage());
        }
    }

    /**
     * @param string $month Past UTC month in YYYY-MM form
     * @return ?ChangeLogBatch Archived batch, or null when the month has no rows
     * @throws HilosException When the month, authorization, persistence, or file handling fails
     * @throws Throwable Whatever the transfer raises while executing a portion
     */
    protected function transferMonth(string $month): ?ChangeLogBatch
    {
        return (new ChangeLogBatchTransfer($this->longOperation(...)))->transfer(ChangeLogMonth::fromString($month));
    }
}
