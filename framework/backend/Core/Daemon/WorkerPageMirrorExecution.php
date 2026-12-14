<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Cluster\Placement\PageMirrorBasis;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Socket\Client\WorkerClient;
use WeakReference;

/** The execution selected at the first IPC byte of a pending FULL. */
final class WorkerPageMirrorExecution
{
    /** @var WeakReference<WorkerClient> Exact link to the execution */
    public readonly WeakReference $worker;

    public bool $answered = false;

    /** Local identity of the completion read from that link after the FULL response. */
    public ?SignalSourceInterface $completion = null;

    /**
     * @param WorkerClient $worker Link that wrote the request
     * @param PageMirrorBasis $basis Start of the execution selected at the writer
     */
    public function __construct(WorkerClient $worker, public readonly PageMirrorBasis $basis)
    {
        $this->worker = WeakReference::create($worker);
    }
}
