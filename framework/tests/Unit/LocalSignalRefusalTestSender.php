<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\LocalAgentSignalSend;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\WorkerDTO;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/** A local sender with a registered worker and its real outbound queue, without opening sockets. */
final class LocalSignalRefusalTestSender
{
    public const string TYPE = 'unit-origin';
    public const string INDEX = '3';
    public const string ID = 'unit-origin:3';

    private readonly WorkerClient $worker;

    private int $sendId = 0;

    public function __construct(WorkerServer $server, private readonly AgentManagerDaemon $roster, int $workerIndex = 23)
    {
        $this->worker = new ReflectionClass(WorkerClient::class)->newInstanceWithoutConstructor();
        $this->worker->setWorkerIndex($workerIndex);
        new ReflectionProperty(WorkerClient::class, 'isRegistered')->setValue($this->worker, true);
        new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($server, $this->worker);

        $agent = new class extends AbstractAgentDaemon {
            public function requiresMonopolisticProcess(): bool
            {
                return false;
            }
        };
        $agent->setWorkerClient($this->worker);
        $roster->addAgent(self::ID, $agent, $workerIndex, false);
    }

    /** @return LocalAgentSignalSend Master-local identity for a fixture entering at the worker server */
    public function newSend(): LocalAgentSignalSend
    {
        return new LocalAgentSignalSend(++$this->sendId, origin: $this->worker);
    }

    /**
     * @param string $name Signal to route on the master
     * @param SignalDataInterface $data Ordinary fixture payload
     * @param bool $reportDone Whether this particular send requests a success report
     * @param bool $throughWire Round-trip the envelope before admission
     * @param SignalDelivery $delivery Class carried on the originating worker's frame
     */
    public function queue(
        string $name, SignalDataInterface $data, bool $reportDone = false, bool $throughWire = false,
        SignalDelivery $delivery = SignalDelivery::Confirmed,
    ): void {
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, self::TYPE, self::INDEX),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName($name), $data,
            $delivery === SignalDelivery::Unconfirmed ? [SignalDelivery::META_KEY => $delivery->value] : []);
        $frame = new WorkerAgentMessageDTO(self::ID, $signal, ++$this->sendId, $reportDone);
        if ($throughWire) {
            $frame = WorkerAgentMessageDTO::fromJson($frame->toJson());
        }
        $this->roster->handleAgentMessage($frame, $this->worker);
    }

    /** @return list<WorkerDTO> Frames admitted to the sender's connection */
    public function frames(): array
    {
        $bytes = new ReflectionProperty(AbstractClient::class, 'writeBuffer')->getValue($this->worker);
        if ($bytes === '') {
            return [];
        }

        return array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", rtrim($bytes, "\n")));
    }
}
