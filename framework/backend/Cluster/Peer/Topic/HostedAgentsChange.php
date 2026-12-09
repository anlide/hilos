<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Core\Exception\InvalidFormatException;

/** One local hosting change or a replacement for the retained recovery snapshot. */
final class HostedAgentsChange extends PlacementTopicPayload implements PeerTopicChange
{
    public const string FIELD_UPSERT = 'upsert';
    public const string FIELD_REMOVE = 'remove';
    public const string FIELD_FAILED = 'failed';
    public const string FIELD_CLEAR_FAILURE = 'clearFailure';

    /** @param PeerPlacedAgentEntry|HostedAgentRemoval|HostedAgentFailure|HostedAgentFailureKey|PlacementSnapshot $value One change */
    public function __construct(
        public readonly PeerPlacedAgentEntry|HostedAgentRemoval|HostedAgentFailure|HostedAgentFailureKey|PlacementSnapshot $value,
    ) {
    }

    /** @return ?string Agent order group affected by this change */
    public function agentKey(): ?string
    {
        return match (true) {
            $this->value instanceof HostedAgentFailure => $this->value->key->agentKey(),
            $this->value instanceof HostedAgentFailureKey => $this->value->agentKey(),
            $this->value instanceof PlacementSnapshot => null,
            default => PeerLink::orderAgentId($this->value->agentType, $this->value->agentIndex),
        };
    }

    /**
     * @param array<string, mixed> $data Change from the hosting node
     * @return static Restored change
     * @throws PeerTransportException When the change lacks exactly one recognized, valid operation
     */
    public static function fromArray(array $data): static
    {
        if (count($data) !== 1) {
            throw new PeerTransportException('Hosted agents change requires exactly one operation');
        }
        try {
            $field = array_key_first($data);
            $value = match ($field) {
                self::FIELD_UPSERT => self::readEntry($data[$field]),
                self::FIELD_REMOVE => HostedAgentRemoval::fromArray(self::requireArray($data, $field)),
                self::FIELD_FAILED => HostedAgentFailure::fromArray(self::requireArray($data, $field)),
                self::FIELD_CLEAR_FAILURE => HostedAgentFailureKey::fromArray(self::requireArray($data, $field)),
                HostedAgentsPicture::FIELD_RECOVERY_SNAPSHOT => PlacementSnapshot::fromArray(self::requireArray($data, $field)),
                default => throw new PeerTransportException('Unknown hosted agents change operation'),
            };
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
        return new static($value);
    }

    /** @return array<string, mixed> Exactly one hosting or recovery operation */
    public function toArray(): array
    {
        $field = match (true) {
            $this->value instanceof PeerPlacedAgentEntry => self::FIELD_UPSERT,
            $this->value instanceof HostedAgentRemoval => self::FIELD_REMOVE,
            $this->value instanceof HostedAgentFailure => self::FIELD_FAILED,
            $this->value instanceof HostedAgentFailureKey => self::FIELD_CLEAR_FAILURE,
            $this->value instanceof PlacementSnapshot => HostedAgentsPicture::FIELD_RECOVERY_SNAPSHOT,
        };
        return [$field => $this->value->toArray()];
    }
}
