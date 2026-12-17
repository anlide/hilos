<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker;

use Closure;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupOperation;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Socket\Worker\DTO\GroupOperationResultDTO;

/** Continuation owned by one live worker on its daemon connection. */
final readonly class WorkerGroupWait
{
    /**
     * @param string $acceptKey Connection named by the operation
     * @param ConnectionsGroupOperation $operation Original effect and membership generation
     * @param Closure(): bool $isCurrent Whether the exact initiating owner is still live
     * @param Closure(GroupOperationResultDTO): void $complete Receives the result once
     * @param ?Closure(): mixed $retire Drops this wait's reply envelopes without running its continuation
     * @param ?AgentInterface $agent Exact local execution that admitted the browser join
     */
    public function __construct(
        public string $acceptKey,
        public ConnectionsGroupOperation $operation,
        public Closure $isCurrent,
        public Closure $complete,
        public ?Closure $retire = null,
        public ?AgentInterface $agent = null,
    ) {
    }
}
