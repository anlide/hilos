<?php

declare(strict_types=1);

namespace Hilos\Files\Upload;

use Closure;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Files\Upload\DTO\UploadStateSignalData;
use WeakReference;

/** One READY awaiting its addressed result or an identifying Create at the socket master. */
final class UploadMemoryReady
{
    /** @var ?WeakReference<PeerNodeSession> Writer generation that delivered this READY */
    public readonly ?WeakReference $sender;
    public bool $released = false;
    /** File identified when this READY was attributed to its opening. */
    public ?string $tmpIndex = null;
    /** @var ?Closure(): bool Continuous source of an untracked READY held for its Create */
    public ?Closure $source = null;
    public ?UploadStateSignalData $terminal = null;

    /**
     * @param UploadStateSignalData $state Original owner status on the authenticated socket path
     * @param ?PeerNodeSession $sender Original peer generation, absent for a local worker
     */
    public function __construct(public readonly UploadStateSignalData $state, ?PeerNodeSession $sender)
    {
        $this->sender = $sender === null ? null : WeakReference::create($sender);
    }

    /** @param ?PeerNodeSession $sender Generation that carries the addressed result or a later status */
    public function matches(?PeerNodeSession $sender): bool
    {
        return $this->sender === null ? $sender === null : $sender !== null && $this->sender->get() === $sender;
    }
}
