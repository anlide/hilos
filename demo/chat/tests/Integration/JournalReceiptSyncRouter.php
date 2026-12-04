<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\Chat\Agents\LibraryAgent;
use Demo\Chat\Hilos;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalNameInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalTypeInterface;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use PHPUnit\Framework\Assert;

/** Keeps emitted row facts and trigger frames beside the normal queue so handover helpers cannot discard them. */
class JournalReceiptSyncRouter extends SignalRouter
{
    /** @var list<SignalDTO> Actual ORM frames released after commit */
    private array $rowFacts = [];

    /** @var list<SignalDTO> Trigger notifications awaiting delivery to the journal and then to the owner */
    private array $triggerFrames = [];

    /**
     * @param SignalSourceInterface $signalSource Original transport source
     * @param SignalTypeInterface $signalType Existing signal type
     * @param SignalNameInterface $signalName Existing signal name
     * @param SignalDataInterface $signalData Original frame payload
     */
    public function queueSignal(
        SignalSourceInterface $signalSource,
        SignalTypeInterface $signalType,
        SignalNameInterface $signalName,
        SignalDataInterface $signalData,
    ): void {
        parent::queueSignal($signalSource, $signalType, $signalName, $signalData);
        if ($signalData instanceof DbSyncSignalDataInterface) {
            $this->rowFacts[] = new SignalDTO($signalSource, $signalType, $signalName, $signalData);
        } elseif (in_array($signalName->getName(), [
            HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_FIRED,
            HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS,
        ], true)) {
            $this->triggerFrames[] = new SignalDTO($signalSource, $signalType, $signalName, $signalData);
        }
    }

    /**
     * Delivers captured row facts to the journal and follows trigger frames through to their routed owner.
     *
     * @param ?WorkerManager $worker Fixture worker, or a local dispatcher for the journal and bot library
     * @return list<SignalDTO> Trigger frames delivered in order
     */
    public function deliverTo(?WorkerManager $worker = null): array
    {
        $agentId = ExecutionContext::currentAgentId();
        $delivered = [];
        try {
            $worker ??= new JournalReceiptSyncWorker();
            $facts = $this->rowFacts;
            $this->rowFacts = [];
            $worker->handleDaemonMessage(new AgentStartDTO(DemoHilosChangeLogAgent::AGENT_TYPE));
            foreach ($facts as $fact) {
                $worker->handleDaemonMessage(new DaemonAgentMessageDTO(DemoHilosChangeLogAgent::AGENT_TYPE, $fact));
            }
            while (($frame = array_shift($this->triggerFrames)) !== null) {
                $destinations = $this->getDestinations($frame);
                Assert::assertCount(1, $destinations);
                $destination = $destinations[0];
                Assert::assertInstanceOf(AgentDestination::class, $destination);
                Assert::assertNull($destination->agentIndex);
                $worker->handleDaemonMessage(new AgentStartDTO($destination->agentType));
                $worker->handleDaemonMessage(new DaemonAgentMessageDTO(
                    $destination->agentType, $frame, deliveryId: count($delivered) + 1, deadlineAtMs: PHP_INT_MAX,
                ));
                $delivered[] = $frame;
            }
        } finally {
            $this->triggerFrames = [];
            ExecutionContext::setCurrentAgentId($agentId);
        }
        return $delivered;
    }

    /** @return class-string<Hilos> The same topology facade as the project's final router */
    protected function hilosClass(): string
    {
        return Hilos::class;
    }
}

/** A local dispatcher for fixtures that exercise scopes without a business worker. */
final class JournalReceiptSyncWorker extends WorkerManager
{
    /** Installs an inert daemon link; every delivered fact still uses handleDaemonMessage(). */
    public function __construct()
    {
        parent::__construct(1);
        $this->daemonClient = new JournalReceiptSyncClient();
    }

    /** @return SignalRouter Current fixture queue */
    protected function createSignalRouter(): SignalRouter
    {
        return Hilos::$sr;
    }

    /** @return AgentManager Factory for the actual project receivers */
    protected function createAgentManager(): AgentManager
    {
        return new JournalReceiptSyncAgentManager();
    }
}

final class JournalReceiptSyncAgentManager extends AgentManager
{
    /**
     * @param string $agentType Journal or library agent type
     * @param ?string $agentIndex Unused singleton index
     * @return AgentInterface Actual project receiver for the given type
     */
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        return match ($agentType) {
            DemoHilosChangeLogAgent::AGENT_TYPE => new DemoHilosChangeLogAgent(),
            LibraryAgent::AGENT_TYPE => new LibraryAgent(),
        };
    }
}

final class JournalReceiptSyncClient extends WorkerDaemonClient
{
    /** @param WorkerDTO|array $data Outgoing worker acknowledgement, unused on this fixture link */
    public function send(WorkerDTO|array $data): void
    {
    }

    /** @return bool Local fixture link is always available */
    public function isConnected(): bool
    {
        return true;
    }
}
