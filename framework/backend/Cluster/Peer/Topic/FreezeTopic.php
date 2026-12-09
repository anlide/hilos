<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\ReadyWork;
use WeakReference;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\ProtectedMode\VerifierCircleSnapshot;
use Random\RandomException;
use SplQueue;
use Throwable;

/** The local freeze publication and the last picture received from each peer owner. */
final class FreezeTopic
{
    private const int DELIVERY_STEPS_PER_DISPATCH = 32;

    public readonly PeerTopicPublisher $publisher;

    /** @var array<string, PeerTopicCopy> Last complete picture of each owner, retained across sessions */
    private array $copies = [];

    /** @var ?Generator<int, void> Publisher's single walk of all waiting versions */
    private ?Generator $delivery = null;

    /** @var SplQueue<Generator<int, void>> Historical storage ready for paid release */
    private SplQueue $retirements;

    /** @var ?Closure(Generator<int, void>): void Live retirement callback, released at terminal disposal */
    private ?Closure $deferRelease;

    private ?EventLoop $deliveryLoop = null;

    private ?ReadyWork $deliveryWork = null;

    /**
     * @param Closure(PeerNodeSession): bool $isCurrent Checks the peer server's live session for this owner
     * @param Closure(PeerNodeSession, PeerTopicSnapshotDTO|PeerTopicChangeDTO, string): bool $send Admits a publication to its exact session
     * @param ?Closure(): iterable<?PeerNodeSession> $candidates Captures original session slots without walking them
     */
    public function __construct(private readonly Closure $isCurrent, Closure $send, ?Closure $candidates = null)
    {
        $owner = WeakReference::create($this);
        $this->retirements = new SplQueue();
        $this->deferRelease = static fn (Generator $release) => $owner->get()?->queueRetirement($release);
        FreezePayloadRetirement::setOwnerAvailable($this->deferRelease, false);
        $this->publisher = new PeerTopicPublisher(
            PeerTopicName::Freeze,
            new FreezePicture(null, null),
            $send,
            $candidates,
            static fn (Generator $delivery) => $owner->get()?->continueDelivery($delivery),
        );
    }

    /** @param ?EventLoop $loop Native FIFO used by either node role, absent while detached */
    public function bindDeliveryLoop(?EventLoop $loop): void
    {
        if ($this->deliveryLoop === $loop || ($loop !== null && $this->deferRelease === null)) {
            return;
        }
        $this->deliveryWork?->close();
        $this->deliveryLoop = $loop;
        if ($loop !== null) {
            FreezePayloadRetirement::setOwnerAvailable($this->deferRelease, true);
        }
        $owner = WeakReference::create($this);
        $this->deliveryWork = $loop?->createReadyWork(static fn () => $owner->get()?->advanceDelivery());
        if ($this->hasDelivery()) {
            $this->deliveryWork?->markReady();
        }
    }

    /** @return bool Whether a bound delivery still owes visits or completion work */
    public function hasDelivery(): bool
    {
        return $this->deliveryWork !== null && ($this->delivery !== null || !$this->retirements->isEmpty());
    }

    /** Releases the native owner and its registrations when the peer server terminates. */
    public function retireDelivery(): void
    {
        $this->bindDeliveryLoop(null);
        if ($this->deferRelease !== null) {
            FreezePayloadRetirement::setOwnerAvailable($this->deferRelease, false);
        }
        $this->deferRelease = null;
        $this->delivery = null;
        $this->retirements = new SplQueue();
    }

    /** @param Generator<int, void> $delivery Publisher's ordered delivery with an effect-free first yield */
    private function continueDelivery(Generator $delivery): void
    {
        if ($this->deliveryWork === null) {
            foreach ($delivery as $_) {
            }
            return;
        }
        $this->delivery = $delivery;
        $this->deliveryWork->markReady();
    }

    /** @throws Throwable When a recipient send failed */
    private function advanceDelivery(): void
    {
        try {
            $remaining = self::DELIVERY_STEPS_PER_DISPATCH;
            while ($remaining > 0 && $this->hasDelivery()) {
                $delivery = $this->delivery;
                if ($delivery !== null) {
                    --$remaining;
                    $delivery->next();
                    if ($this->delivery === $delivery && !$delivery->valid()) {
                        $this->delivery = null;
                    }
                }
                if ($remaining > 0 && !$this->retirements->isEmpty()) {
                    --$remaining;
                    $release = $this->retirements->bottom();
                    $release->next();
                    if (!$release->valid()) {
                        $this->retirements->dequeue();
                    }
                }
            }
        } catch (Throwable $failure) {
            $this->delivery = null;
            $loop = $this->deliveryLoop;
            $this->bindDeliveryLoop(null);
            $this->bindDeliveryLoop($loop);
            throw $failure;
        }
        if ($this->hasDelivery()) {
            $this->deliveryWork?->markReady();
        }
    }

    /**
     * @param PeerNodeSession $source Exact session carrying an incoming fact
     * @return ?PeerTopicCopy Owner's copy, or null if its session is no longer current
     */
    public function copyFor(PeerNodeSession $source): ?PeerTopicCopy
    {
        if (!($this->isCurrent)($source)) {
            return null;
        }
        if (isset($this->copies[$source->nodeId])) {
            return $this->copies[$source->nodeId];
        }
        $owner = WeakReference::create($this);
        return $this->copies[$source->nodeId] = new PeerTopicCopy(
            PeerTopicName::Freeze,
            $source->nodeId,
            static fn (FreezeIntent $intent) => $owner->get()?->retainIntent($intent),
        );
    }

    /**
     * @param PeerNodeSession $source Current owner session
     * @return ?FreezePicture Picture established on this exact session, if still fresh
     */
    public function freshPictureFor(PeerNodeSession $source): ?FreezePicture
    {
        $copy = $this->copyFor($source);
        return $copy?->isFreshFor($source) && $copy->picture instanceof FreezePicture ? $copy->picture : null;
    }

    /** @param PeerNodeSession $source Exact session whose copy must be marked stale */
    public function markStale(PeerNodeSession $source): void
    {
        ($this->copies[$source->nodeId] ?? null)?->markStale($source);
    }

    /**
     * @param PeerNodeSession $recipient Fresh session that needs a snapshot before its changes
     * @throws PeerTransportException When the snapshot cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function subscribe(PeerNodeSession $recipient): void
    {
        try {
            $this->publisher->subscribe($recipient);
        } catch (RandomException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new PeerTransportException("Could not publish freeze to {$recipient->nodeId}: {$failure->getMessage()}", previous: $failure);
        }
    }

    /** @param PeerNodeSession $recipient Session that ended */
    public function unsubscribe(PeerNodeSession $recipient): void
    {
        $this->publisher->unsubscribe($recipient);
    }

    /**
     * @param ?FreezeIntent $intent Authority to publish, including its target and release evidence
     * @return PeerTopicChangeDTO Version assigned to this intent
     * @throws PeerTransportException When the change cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function publishIntent(?FreezeIntent $intent): PeerTopicChangeDTO
    {
        if ($intent !== null) {
            $this->retainIntent($intent);
        }
        return $this->publish(new FreezeChange(FreezeChange::KIND_INTENT, $intent));
    }

    /**
     * @param ?FreezeApplied $applied Locally established phase and readiness
     * @return PeerTopicChangeDTO Version assigned to this local fact
     * @throws PeerTransportException When the change cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function publishApplied(?FreezeApplied $applied): PeerTopicChangeDTO
    {
        return $this->publish(new FreezeChange(FreezeChange::KIND_APPLIED, $applied));
    }

    /** @param VerifierCircleSnapshot $snapshot Photograph owned by the freeze delivery path */
    public function retainCircle(VerifierCircleSnapshot $snapshot): void
    {
        if ($this->deferRelease !== null) {
            FreezePayloadRetirement::bind($snapshot, $this->deferRelease);
        }
    }

    /** @param ?FreezeBarrierRoster $roster Participants retained by a local diagnostic report */
    public function retainRoster(?FreezeBarrierRoster $roster): void
    {
        if ($this->deferRelease !== null) {
            $roster?->deferRelease($this->deferRelease);
        }
    }

    /** @param FreezeIntent $intent Decision becoming part of the local publisher or one of its copies */
    private function retainIntent(FreezeIntent $intent): void
    {
        if ($this->deferRelease === null) {
            return;
        }
        FreezePayloadRetirement::bind($intent->releases, $this->deferRelease);
        $this->retainRoster($intent->target?->roster);
        if ($intent->target?->slaveWindow !== null) {
            FreezePayloadRetirement::bind($intent->target->slaveWindow, $this->deferRelease);
        }
    }

    /**
     * @internal Also receives the remaining cursor from a displaced freeze coordinator.
     * @param Generator<int, void> $release Storage to release on this topic's budget
     */
    public function queueRetirement(Generator $release): void
    {
        if ($this->deferRelease !== null) {
            $this->retirements->enqueue($release);
            if ($this->delivery === null) {
                $this->deliveryWork?->markReady();
            }
        }
    }

    /**
     * @param FreezeChange $change Current local fact
     * @return PeerTopicChangeDTO Version assigned to the fact
     * @throws PeerTransportException When the change cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function publish(FreezeChange $change): PeerTopicChangeDTO
    {
        try {
            return $this->publisher->change($change);
        } catch (RandomException|PeerTransportException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new PeerTransportException('Could not publish freeze: ' . $failure->getMessage(), previous: $failure);
        }
    }
}
