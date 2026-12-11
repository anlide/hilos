<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Socket\Client\Interface\WorkerClientInterface;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Client\WorkerWindowFrame;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\Socket\Worker\WorkerDTO;
use JsonException;

/** Local progress belongs to the order and its original worker IPCs. */
final class ConnectionOrderWorkerDelivery
{
    /** @var array<int, WorkerClientInterface> Remaining original transports by server slot */
    private array $clients;

    /** @var array<int, ConnectionOrderWrite> Lines admitted by those exact transports */
    private array $writes = [];

    private string|WorkerWindowFrame|null $frame = null;

    /**
     * @param WorkerServer $server Server whose original roster must receive the effect
     * @param WorkerDTO $dto Existing message carrying the local effect
     */
    public function __construct(private readonly WorkerServer $server, private readonly WorkerDTO $dto)
    {
        $this->clients = $server->getClients();
    }

    /**
     * @param Closure(): bool $isCurrent Authority of the session accepting this order
     * @param ?Closure(WorkerClient, WorkerCircleWork): Generator<int, ?true, mixed, bool> $ready RT readiness for this original worker
     * @param ?Closure(): bool $meter Whether the window currently accounts for this reassessment
     * @return Generator<int, ?true, mixed, ConnectionOrderResult> Original IPC portions, with true marking a budget wait
     * @throws InvalidArgumentException Never: the byte costs passed to the worker budget are nonnegative
     * @throws JsonException When the reassessment cannot be serialized
     */
    public function deliver(Closure $isCurrent, ?Closure $ready = null, ?Closure $meter = null): Generator
    {
        $work = $this->server->circleWork();
        foreach ($this->clients as $slot => $client) {
            while ($meter?->__invoke() && $isCurrent() && !$work->reserveTransport(0)) {
                yield true;
            }
            if (!$isCurrent()) {
                return ConnectionOrderResult::Deferred;
            }

            $write = $this->writes[$slot] ?? null;
            if (!$client instanceof WorkerClient || $write?->complete
                || ($client->getSocket() === null && ($this->server->getClients()[$slot] ?? null) !== $client)) {
                unset($this->clients[$slot], $this->writes[$slot]);
            } elseif (($write === null || $write->refused) && $this->server->isCurrentClient($slot, $client)
                && ($ready === null || (yield from $ready($client, $work)))
                && $isCurrent() && $this->server->isCurrentClient($slot, $client)) {
                if ($this->frame === null && $meter !== null && $work->transportLoop() !== null) {
                    if ($meter()) {
                        $encoding = WorkerWindowFrame::prepare($this->dto, $work);
                        while ($encoding->valid()) {
                            while ($isCurrent() && $meter() && !$work->reserveTransport($encoding->current())) {
                                yield true;
                            }
                            if (!$isCurrent()) {
                                return ConnectionOrderResult::Deferred;
                            }
                            $encoding->next();
                            yield;
                        }
                        $this->frame = $encoding->getReturn();
                    } else {
                        $this->frame = WorkerWindowFrame::fromSerialized($this->dto->toJson());
                    }
                }
                $this->frame ??= $this->dto->toJson();
                if ($isCurrent() && $this->server->isCurrentClient($slot, $client)) {
                    $this->writes[$slot] = $this->frame instanceof WorkerWindowFrame
                        ? $client->sendReceivedReassessmentInTurn($this->frame, $isCurrent, $meter)
                        : $client->sendConnectionOrder($this->frame, $ready === null ? null : $isCurrent);
                }
            }
            yield;
        }

        return $this->clients === [] && $isCurrent() ? ConnectionOrderResult::Applied : ConnectionOrderResult::Deferred;
    }
}
