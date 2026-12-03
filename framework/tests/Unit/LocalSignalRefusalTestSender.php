<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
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

    public function __construct(WorkerServer $server, AgentManagerDaemon $roster)
    {
        $workerIndex = 23;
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
