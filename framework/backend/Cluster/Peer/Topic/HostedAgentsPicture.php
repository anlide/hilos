<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Core\Exception\InvalidFormatException;

/** What a node hosts and the confirmed placement snapshot it retains for recovery. */
final class HostedAgentsPicture extends PlacementTopicPayload implements PeerTopicPicture
{
    public const string FIELD_AGENTS = 'agents';
    public const string FIELD_FAILURES = 'failures';
    public const string FIELD_RECOVERY_SNAPSHOT = 'recoverySnapshot';

    /** @var array<string, PeerPlacedAgentEntry> Entries indexed by the transport's agent order key */
    private array $entriesByOrderKey = [];

    /** @var array<string, array<string, HostedAgentFailure>> Failed orders indexed by address and exact order */
    private array $failuresByAddress = [];

    /** @var list<PeerPlacedAgentEntry> Entries in the wire picture */
    public array $agents {
        get => array_values($this->entriesByOrderKey);
    }

    /**
     * @param list<PeerPlacedAgentEntry> $agents Agents currently hosted by the publishing node
     * @param ?PlacementSnapshot $recoverySnapshot Confirmed registry available for recovery, if any
     * @param list<HostedAgentFailure> $failures Unacknowledged failure facts
     * @param ?HostedAgentsCover $preparedCover Exact-order projection prepared during inbound decoding
     */
    public function __construct(
        array $agents,
        public readonly ?PlacementSnapshot $recoverySnapshot,
        array $failures = [],
        private ?HostedAgentsCover $preparedCover = null,
    ) {
        foreach ($agents as $entry) {
            $address = PeerLink::orderAgentId($entry->agentType, $entry->agentIndex);
            $this->entriesByOrderKey[$address] = $entry;
            $this->preparedCover?->index($address, $entry->placementId);
        }
        foreach ($failures as $failure) {
            $this->failuresByAddress[$failure->key->agentKey()][$failure->key->orderKey()] = $failure;
        }
    }

    /** @return list<HostedAgentFailure> Failures in the wire picture */
    public function failures(): array
    {
        $failures = [];
        foreach ($this->failuresByAddress as $orders) {
            foreach ($orders as $failure) {
                $failures[] = $failure;
            }
        }
        return $failures;
    }

    /** @return array<string, array<string, HostedAgentFailure>> Failure groups of this version */
    public function failuresByAddress(): array
    {
        return $this->failuresByAddress;
    }

    /** @return array<string, PeerPlacedAgentEntry> Immutable entries for a snapshot's address barrier */
    public function entriesByOrderKey(): array
    {
        return $this->entriesByOrderKey;
    }

    /**
     * @param HostedAgentsCover $emptyCover Cover to populate if this picture was supplied directly
     * @return HostedAgentsCover Index owned by the Stop proof checks
     */
    public function takeStopCover(HostedAgentsCover $emptyCover): HostedAgentsCover
    {
        if ($this->preparedCover !== null) {
            $cover = $this->preparedCover;
            $this->preparedCover = null;
            return $cover;
        }
        foreach ($this->entriesByOrderKey as $address => $entry) {
            $emptyCover->index((string)$address, $entry->placementId);
        }
        return $emptyCover;
    }

    /** @param HostedAgentsCover $cover Local projection for a received snapshot at dispatch */
    public function prepareStopCover(HostedAgentsCover $cover): void
    {
        $this->preparedCover = $this->takeStopCover($cover);
    }

    /** Releases a decoded projection that the placement observer did not take. */
    public function discardPreparedStopCover(): void
    {
        $cover = $this->preparedCover;
        $this->preparedCover = null;
        $cover?->discard();
    }

    /**
     * @param array<string, mixed> $data Complete picture from the hosting node
     * @param ?HostedAgentsCover $cover Local projection populated while indexing the complete picture
     * @return static Restored picture
     * @throws PeerTransportException When the hosted list or required recovery field is missing or malformed
     */
    public static function fromArray(array $data, ?HostedAgentsCover $cover = null): static
    {
        try {
            $agents = self::readEntries(self::requireArray($data, self::FIELD_AGENTS));
            $failures = self::requireArray($data, self::FIELD_FAILURES);
            $snapshot = self::requireNullableArray($data, self::FIELD_RECOVERY_SNAPSHOT);
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }

        if (!array_is_list($failures)) {
            throw new PeerTransportException('Hosted agent failures must be a list');
        }
        $decodedFailures = [];
        foreach ($failures as $failure) {
            if (!is_array($failure)) {
                throw new PeerTransportException('Hosted agent failure must be an object');
            }
            $decodedFailures[] = HostedAgentFailure::fromArray($failure);
        }

        return new static($agents, $snapshot === null ? null : PlacementSnapshot::fromArray($snapshot), $decodedFailures, $cover);
    }

    /** @return array<string, mixed> Complete hosted list and the explicit nullable recovery field */
    public function toArray(): array
    {
        return [
            self::FIELD_AGENTS => array_map(static fn(PeerPlacedAgentEntry $entry): array => $entry->toArray(), $this->agents),
            self::FIELD_FAILURES => array_map(static fn(HostedAgentFailure $failure): array => $failure->toArray(), $this->failures()),
            self::FIELD_RECOVERY_SNAPSHOT => $this->recoverySnapshot?->toArray(),
        ];
    }

    /**
     * @param PeerTopicChange $change Next operation from the hosting node
     * @return self Picture after the operation, retaining the current instance on a stale removal
     * @throws PeerTransportException When the change belongs to another topic
     */
    public function withChange(PeerTopicChange $change): self
    {
        if (!$change instanceof HostedAgentsChange) {
            throw new PeerTransportException('Hosted agents picture requires a hosted agents change');
        }
        $value = $change->value;
        if ($value instanceof PlacementSnapshot) {
            $picture = new self([], $value);
            $picture->entriesByOrderKey = $this->entriesByOrderKey;
            $picture->failuresByAddress = $this->failuresByAddress;
            return $picture;
        }

        $key = $change->agentKey();
        $picture = clone $this;
        $picture->preparedCover = null;
        if ($value instanceof HostedAgentFailure) {
            $picture->failuresByAddress[$key][$value->key->orderKey()] = $value;
            if ($value->key->placementId->equals($this->entriesByOrderKey[$key]->placementId ?? null)) {
                unset($picture->entriesByOrderKey[$key]);
            }
        } elseif ($value instanceof HostedAgentFailureKey) {
            unset($picture->failuresByAddress[$key][$value->orderKey()]);
            if (($picture->failuresByAddress[$key] ?? []) === []) {
                unset($picture->failuresByAddress[$key]);
            }
        } elseif ($value instanceof HostedAgentRemoval) {
            $entry = $this->entriesByOrderKey[$key] ?? null;
            if ($entry === null || !$value->matches($entry)) {
                return $this;
            }
            unset($picture->entriesByOrderKey[$key]);
        } else {
            $picture->entriesByOrderKey[$key] = $value;
        }
        return $picture;
    }
}
