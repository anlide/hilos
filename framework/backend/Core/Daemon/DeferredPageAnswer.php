<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\PageAnswerAttempt;
use Hilos\Core\Router\SignalRouter;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;

/**
 * Worker-local record of a page answer attempt held behind the RT stream for one socket.
 *
 * Kept strictly in one worker's local memory for the span of one daemon connection;
 * no other worker or node observes it, so it does not belong in Hilos::$rt.
 *
 * @internal
 */
final class DeferredPageAnswer
{
    /** @var ?SignalDTO Main frame of the attempt once dequeued, or null while only early companions arrived */
    public ?SignalDTO $mainSignal = null;

    /** @var list<array{SignalDTO, WorkerAgentMessageDTO}> Queued frames of this attempt in FIFO order */
    public array $frames = [];

    /** @var bool Whether a single writeInTurn closure has been scheduled for this attempt */
    public bool $scheduled = false;

    /** @var bool Whether this deferred attempt has already been decided or rejected */
    public bool $settled = false;

    /**
     * @param SignalRouter $router Router that owns this attempt and its queue guards
     * @param PageAnswerAttempt $attempt Page answer attempt held behind the RT stream
     * @param string $orderKey Socket order key holding this attempt in turn
     */
    public function __construct(
        public readonly SignalRouter $router,
        public readonly PageAnswerAttempt $attempt,
        public readonly string $orderKey,
    ) {
    }
}
