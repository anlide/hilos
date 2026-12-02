<?php

declare(strict_types=1);

namespace Hilos\Core\Agent\Hilos;

use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReport;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturn;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Command\TestOnlyCommandRegistry;
use Hilos\WiringRefusal;
use Throwable;

/** Cluster owner of the Change Log archive, hosted in a dedicated worker. */
abstract class AbstractHilosChangeLogArchiverAgent extends AbstractHilosAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_CHANGE_LOG_ARCHIVER;

    /**
     * Test-only commands answered by the archive owner.
     *
     * The `test:` prefix marks the command test-only for {@see TestOnlyCommandRegistry}, so the
     * command socket refuses it on production-like environments before it reaches this agent.
     *
     * @var list<string>
     */
    public const array AGENT_COMMANDS = [
        CliCommands::CHANGE_LOG_TEST_BATCHES,
    ];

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
        } catch (Throwable $failure) {
            $this->logAgentError('Cannot resume interrupted change log archives: ' . $failure->getMessage());
        }

        try {
            (new ChangeLogBatchReturn($this->longOperation(...)))->resumeInterrupted(
                fn (HilosException $failure) => $this->logAgentError($failure->getMessage()),
            );
        } catch (Throwable $failure) {
            $this->logAgentError('Cannot resume interrupted change log returns: ' . $failure->getMessage());
        }
    }

    /**
     * Returns every archive batch as this owner sees it, or refuses an unknown command name.
     *
     * Answers once on every path and neither writes nor announces anything. A wiring refusal
     * propagates; any other read or formatting failure becomes an error reply.
     *
     * @param CommandRequestDTO $data Command request routed to this agent
     * @param string $source Command source, unused
     * @param string $name Signal name, unused
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        if ($data->command !== CliCommands::CHANGE_LOG_TEST_BATCHES) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown command: {$data->command}"));

            return;
        }

        try {
            $batches = Hilos::$db->changeLogBatches->queryPageItems(new TableQueryDTO())[TableConstants::RESULT_KEY_ROWS];
            $payload = ChangeLogBatchReport::payload($batches);
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (HilosException $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, $payload));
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

    /**
     * @param string $month UTC archive month in YYYY-MM form
     * @return ChangeLogBatch Returned batch with night protection
     * @throws InvalidFormatException When the month key cannot be parsed
     * @throws ValidationException When the month cannot be returned
     * @throws HilosException When authorization, persistence, or archive configuration fails
     * @throws Throwable Any other failure while executing a return portion
     */
    protected function returnMonth(string $month): ChangeLogBatch
    {
        return (new ChangeLogBatchReturn($this->longOperation(...)))->returnMonth(
            ChangeLogMonth::fromString($month),
            fn (HilosException $failure) => $this->logAgentError($failure->getMessage()),
        );
    }

    /**
     * @param string $month Returned UTC month in YYYY-MM form
     * @return ChangeLogBatch Returned batch with night protection lifted
     * @throws InvalidFormatException When the month key cannot be parsed
     * @throws ValidationException When the month is not returned
     * @throws HilosException When authorization or persistence fails
     * @throws Throwable Any other failure during the write
     */
    protected function sendMonthBack(string $month): ChangeLogBatch
    {
        return (new ChangeLogBatchReturn())->sendBack(ChangeLogMonth::fromString($month));
    }
}
