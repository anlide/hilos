<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Throwable;

/** An opt-in placement topic. Its author owns the picture and names the addresses affected by it. */
final class PeerPlacementTopic
{
    private readonly PeerTopicPublisher $publisher;

    /** @var array<int, list<string>> Addresses of publications still making their recipient walks */
    private array $publicationKeys = [];

    /** @var array<string, int> Latest visit still owed for each address */
    private array $pendingVersions = [];

    /**
     * @param PeerTopicName $name Hosted agents or placement view
     * @param PeerTopicPicture|Closure(): PeerTopicPicture $picture Initial picture or a read of the author's current picture
     * @param Closure(PeerNodeSession, ?PeerTopicPicture, int, ?PeerTopicChange=, ?PeerTopicPicture=): void $observe Commits the copy or withdrawal
     * @param ?Closure(PeerNodeSession, PeerTopicSnapshotDTO): array<string, PeerPlacedAgentEntry> $snapshotKeys Indexed snapshot entries
     * @param Closure(): iterable<?PeerNodeSession> $candidates Captures the publication's original session slots
     * @param Closure(Generator<int, void>): void $continueDelivery Runs the existing portioned broadcast walk
     * @param ?Closure(): void $beforeFirstSnapshot Captures recovery before reading the session's first version
     * @param ?Closure(PeerNodeSession, Closure(): void): void $snapshotBarrier Holds a full picture behind the author's local stops
     * @param ?Closure(PeerNodeSession): bool $needsStopCover Whether the observer owes exact Stop checks for a new snapshot
     * @param ?Closure(string): bool $hasHostedWork Address with local work relevant to the next hosted snapshot
     * @throws PeerTransportException When the topic does not support live recovery
     */
    public function __construct(
        public readonly PeerTopicName $name,
        PeerTopicPicture|Closure $picture,
        public readonly Closure $observe,
        private readonly ?Closure $snapshotKeys,
        Closure $candidates,
        Closure $continueDelivery,
        private readonly ?Closure $beforeFirstSnapshot = null,
        private readonly ?Closure $snapshotBarrier = null,
        public readonly ?Closure $needsStopCover = null,
        private readonly ?Closure $hasHostedWork = null,
    ) {
        if (!$name->supportsResync()) {
            throw new PeerTransportException("Peer topic {$name->value} does not support resync");
        }
        $this->publisher = new PeerTopicPublisher(
            $name,
            $picture,
            function (PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string $json): bool {
                $delivery = $held->placementTopic($this->name);
                $delivery?->offer($frame, $json, $frame instanceof PeerTopicChangeDTO ? ($this->publicationKeys[$frame->version] ?? []) : []);
                return $delivery !== null && $held->session->endReason() === null;
            },
            $candidates,
            $continueDelivery,
        );
    }

    /**
     * @param PeerTopicChange $change Author's next fact
     * @param list<string> $agentKeys Addresses whose subsequent frames depend on this fact
     * @return PeerTopicChangeDTO Publication with its assigned version
     * @throws PeerTransportException When the change or picture belongs to another topic
     * @throws Throwable When the sender fails
     */
    public function publish(PeerTopicChange $change, array $agentKeys = []): PeerTopicChangeDTO
    {
        if ($agentKeys === []) {
            return $this->publisher->change($change);
        }
        return $this->publisher->change(
            $change,
            function (int $version) use ($agentKeys): void {
                $this->publicationKeys[$version] = $agentKeys;
                foreach ($agentKeys as $key) {
                    $this->pendingVersions[$key] = $version;
                }
            },
            $this->finishPublication(...),
        );
    }

    /**
     * @internal Starts the existing publisher's recipient walk at the first offered snapshot.
     * @param PeerNodeSession $held Exact recipient
     * @throws PeerTransportException When the initial picture belongs to another topic
     * @throws Throwable When the sender fails
     */
    public function subscribe(PeerNodeSession $held): void
    {
        $this->captureBeforeFirstSnapshot();
        $this->publisher->subscribe($held);
    }

    /**
     * @param PeerNodeSession $held Exact recipient of the full picture
     * @param Closure(): void $send Attempt to read and publish the picture
     */
    public function afterSnapshotBarrier(PeerNodeSession $held, Closure $send): void
    {
        if ($this->snapshotBarrier === null) {
            $send();
        } else {
            ($this->snapshotBarrier)($held, $send);
        }
    }

    /** Captures the author's recovery basis before taking a first snapshot or retrying its admission. */
    public function captureBeforeFirstSnapshot(): void
    {
        $this->beforeFirstSnapshot?->__invoke();
    }

    /** @param PeerNodeSession $held Exact recipient retiring its subscription */
    public function unsubscribe(PeerNodeSession $held): void
    {
        $this->publisher->unsubscribe($held);
    }

    /** @return int Author version already reserved for publication */
    public function currentVersion(): int
    {
        return $this->publisher->currentVersion();
    }

    /**
     * @return PeerTopicSnapshotDTO Current picture for a new attempt
     * @throws PeerTransportException When the initial picture belongs to another topic
     */
    public function snapshot(): PeerTopicSnapshotDTO
    {
        return $this->publisher->snapshot();
    }

    /**
     * @param string $key Agent address used by the peer order group
     * @return int Latest version still being offered for that address, or zero
     */
    public function pendingVersion(string $key): int
    {
        return $this->pendingVersions[$key] ?? 0;
    }

    /**
     * A callback-owned picture has no indexed basis until its snapshot is selected.
     *
     * @param string $key Agent address used by the peer order group
     * @return bool Whether a snapshot yet to be selected may cover that address
     */
    public function mayCoverHostedAddress(string $key): bool
    {
        $picture = $this->publisher->storedPicture();
        return !$picture instanceof HostedAgentsPicture || isset($picture->entriesByOrderKey()[$key])
            || isset($picture->failuresByAddress()[$key]) || isset($this->pendingVersions[$key])
            || ($this->hasHostedWork?->__invoke($key) ?? false);
    }

    /**
     * @internal
     * @param PeerNodeSession $held Exact recipient
     * @param PeerTopicSnapshotDTO $frame Immutable picture being prepared for this recipient
     * @return array<string, PeerPlacedAgentEntry> Current entries, indexed before recipient fan-out
     */
    public function snapshotKeys(PeerNodeSession $held, PeerTopicSnapshotDTO $frame): array
    {
        return $this->snapshotKeys?->__invoke($held, $frame)
            ?? ($frame->picture instanceof HostedAgentsPicture ? $frame->picture->entriesByOrderKey() : []);
    }

    /**
     * @param int $version Publication already visited by every original recipient
     * @return Generator<int, void> Release one address per continuation of the broadcast
     */
    private function finishPublication(int $version): Generator
    {
        foreach ($this->publicationKeys[$version] as $key) {
            if (($this->pendingVersions[$key] ?? null) === $version) {
                unset($this->pendingVersions[$key]);
            }
            yield;
        }
        unset($this->publicationKeys[$version]);
    }
}
