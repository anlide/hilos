<?php

declare(strict_types=1);

namespace Hilos\Files\Upload;

use Hilos\Cluster\Peer\Session\PeerNodeSession;
use WeakReference;

/** The file evidence available when one socket submitted its Cancel. */
final class UploadMemoryCancel
{
    public bool $answered = false;

    /** @var array<int, array{opening: WeakReference<UploadMemoryOpening>, file: ?string, direct: ?WeakReference<PeerNodeSession>}> */
    private array $candidates = [];
    /** @var ?WeakReference<PeerNodeSession> Actual return queue of the first Cancel success */
    private ?WeakReference $sender = null;

    /**
     * @param string $file Socket-local file id of the action
     * @param list<UploadMemoryOpening> $openings Possible targets at the time this socket sent Cancel
     */
    public function __construct(public readonly string $file, array $openings)
    {
        foreach ($openings as $opening) {
            $this->candidates[spl_object_id($opening)] = [
                'opening' => WeakReference::create($opening), 'file' => $opening->fileBeforeCancel(), 'direct' => null,
            ];
        }
    }

    /** @param PeerNodeSession $session Outbound file-action queue that admitted the Init before this Cancel */
    public function noteDirectOrder(UploadMemoryOpening $opening, PeerNodeSession $session): void
    {
        $id = spl_object_id($opening);
        if (($this->candidates[$id]['opening'] ?? null)?->get() === $opening) {
            $this->candidates[$id]['direct'] = WeakReference::create($session);
        }
    }

    /** Remove only a refused Init. An unknown or successful competitor permanently prevents selection by elimination. */
    public function forget(UploadMemoryOpening $opening, bool $refused): void
    {
        $id = spl_object_id($opening);
        if (($this->candidates[$id]['opening'] ?? null)?->get() === $opening) {
            if ($refused) {
                unset($this->candidates[$id]);
            } else {
                $this->candidates[$id]['opening'] = null;
            }
        }
    }

    /** @return bool Whether a remaining original candidate can still use this acknowledgment */
    public function hasCandidate(): bool
    {
        if (!$this->answered) {
            return array_any($this->candidates, static fn (array $candidate): bool => $candidate['opening']?->get() !== null);
        }
        $fixed = 0;
        foreach ($this->candidates as $candidate) {
            $opening = $candidate['opening']?->get();
            if ($opening === null || $opening->requestId === null) {
                return false;
            }
            if ($opening->ownerTmpIndex !== null) {
                ++$fixed;
            }
        }
        return $fixed < 2 && $this->candidates !== [] && (count($this->candidates) > 1 || $this->identifies() !== null);
    }

    /** Remember the historical queue and withdraw older positive reads of possible targets. */
    public function acknowledge(?PeerNodeSession $sender): void
    {
        $this->answered = true;
        $this->sender = $sender === null ? null : WeakReference::create($sender);
        if (count($this->candidates) > 1) {
            foreach ($this->candidates as $candidate) {
                $opening = $candidate['opening']?->get();
                if ($opening?->ownerCheck !== null && !$opening->receivedCredit) {
                    $opening->ownerCheck->positiveExpired = true;
                }
            }
        }
    }

    /** @return ?UploadMemoryOpening Sole original target with a matching file or ordered direct replies */
    public function identifies(): ?UploadMemoryOpening
    {
        if (!$this->answered || count($this->candidates) !== 1) {
            return null;
        }
        $candidate = reset($this->candidates);
        $opening = $candidate['opening']?->get();
        if ($opening === null || $opening->requestId === null || $opening->cancelConfirmed) {
            return null;
        }
        $sender = $this->sender?->get();
        $ordered = $sender !== null && $sender === $candidate['direct']?->get();
        if ($opening->ownerTmpIndex === null) {
            return $candidate['file'] !== null || $ordered ? $opening : null;
        }
        if ($candidate['file'] === $opening->ownerTmpIndex || ($ordered && $opening->matchesSender($sender))) {
            return $opening;
        }
        return null;
    }
}
