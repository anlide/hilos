<?php

declare(strict_types=1);

namespace Hilos\Files\Upload;

use Closure;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Placement\UploadWorkerAssignment;
use Hilos\Hilos;
use Hilos\Socket\DeliveryOutcome;
use WeakReference;

/** A single read owned by a socket opening. The peer transport can retain its receipt independently. */
final class UploadOwnerCheck
{
    /** Both the worker verdict and the exact transport's successful completion are required. */
    public ?bool $accepting {
        get => $this->delivery === DeliveryOutcome::Done ? $this->workerVerdict : null;
    }
    /** An acknowledged ambiguous Cancel may have ended this file after this read began. */
    public bool $positiveExpired = false;
    private ?bool $workerVerdict = null;
    private ?DeliveryOutcome $delivery;
    /** @var ?WeakReference<PeerNodeSession> Captured remote generation, absent for local execution */
    private readonly ?WeakReference $peer;
    /** @var ?Closure(): bool Exact IPC and roster entry on the local execution path */
    private ?Closure $localOwner = null;

    /**
     * @param string $id Unique within the socket master's lifetime
     * @param ?UploadWorkerAssignment $assignment Continuous placement at issue, absent on a standalone node
     * @param ?PeerNodeSession $session Original remote destination
     */
    public function __construct(public readonly string $id, public readonly string $requestId,
        private readonly ?UploadWorkerAssignment $assignment, ?PeerNodeSession $session,
    )
    {
        $this->peer = $session === null ? null : WeakReference::create($session);
        $this->delivery = $session === null ? DeliveryOutcome::Done : null;
    }

    /** @return ?PeerNodeSession The captured generation, if it still exists */
    public function session(): ?PeerNodeSession
    {
        return $this->peer?->get();
    }

    /** @return bool Whether a verdict would still refer to the originally addressed owner */
    public function isCurrent(): bool
    {
        return ($this->delivery === null || $this->delivery === DeliveryOutcome::Done) && $this->hasSameOwner();
    }

    /** @return bool Whether a new read would address the same continuous placement and source */
    public function hasSameOwner(): bool
    {
        return $this->assignment === Hilos::$cluster?->placement()?->uploadWorkerAssignment()
            && ($this->peer === null || $this->session()?->acceptsUploads() === true)
            && ($this->localOwner === null || ($this->localOwner)());
    }

    /** @param PeerRequestOutcome $outcome Transport outcome, independent of the worker's application answer */
    public function onDelivery(PeerRequestOutcome $outcome): void
    {
        $this->delivery = $outcome->outcome;
    }

    /**
     * @param bool $accepting Actual verdict of the uploads worker
     * @param ?PeerNodeSession $sender Actual source of the result
     * @param ?Closure(): bool $localOwner Continued authority of the local IPC when both masters are one
     */
    public function observe(bool $accepting, ?PeerNodeSession $sender, ?Closure $localOwner): void
    {
        if ($this->workerVerdict === null && $this->session() === $sender && $this->isCurrent()) {
            $this->workerVerdict = $accepting;
            $this->localOwner = $localOwner;
        }
    }
}
