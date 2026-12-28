<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Placement\NodeDrainEntry;
use Hilos\Cluster\Placement\NodeDrainReport;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;

/** Confirmation of a drain operation, nested in its completed request's outcome. */
final class PeerNodeDrainStatusDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_node_drain_status';
    public const string FIELD_START = PeerNodeDrainDTO::FIELD_START;
    public const string FIELD_REVISION = PeerNodeDrainDTO::FIELD_REVISION;
    public const string FIELD_VERSION = PeerNodeDrainDTO::FIELD_VERSION;
    public const string FIELD_STATUS = 'status';
    public const string FIELD_ENTRIES = 'entries';
    public const string FIELD_NEXT_CURSOR = 'nextCursor';

    /**
     * @param string $start Source process start
     * @param int $revision Block revision
     * @param int $version Version observed after applying the operation
     * @param string $status State of the source record
     * @param list<NodeDrainEntry> $entries Read page, empty for acknowledgments
     * @param ?int $nextCursor Position after the page, null at the end
     * @throws PeerTransportException When the state, version or page is inconsistent
     */
    public function __construct(
        public readonly string $start,
        public readonly int $revision,
        public readonly int $version,
        public readonly string $status,
        public readonly array $entries = [],
        public readonly ?int $nextCursor = null,
    ) {
        $valid = match ($status) {
            NodeDrainReport::NONE => $version === 0 && $entries === [] && $nextCursor === null,
            NodeDrainReport::IN_PROGRESS, NodeDrainReport::PARTIAL, NodeDrainReport::COMPLETE => $version > 0,
            default => false,
        };
        if (!$valid || trim($start) === '' || $revision <= 0 || !array_is_list($entries)
            || ($nextCursor !== null && ($entries === [] || $nextCursor < count($entries)))) {
            throw new PeerTransportException('Invalid drain status or page coordinates');
        }
        foreach ($entries as $entry) {
            if (!$entry instanceof NodeDrainEntry
                || ($status === NodeDrainReport::PARTIAL && in_array($entry->state, [NodeDrainEntry::PENDING, NodeDrainEntry::MOVING], true))
                || ($status === NodeDrainReport::COMPLETE && !in_array($entry->state, [NodeDrainEntry::MOVED, NodeDrainEntry::WITHDRAWN], true))) {
                throw new PeerTransportException('Invalid entry for drain status');
            }
        }
    }

    /** @return string Message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return PeerFrameDelivery Placement ordering inherited by the outcome */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]);
    }

    /**
     * @param PeerNodeDrainDTO $request Request selected by the session and request number
     * @return bool Whether the reply belongs to that operation, key and page
     */
    public function matchesRequest(PeerNodeDrainDTO $request): bool
    {
        if ($request->start !== $this->start || $request->revision !== $this->revision) {
            return false;
        }
        if ($request->action === PeerNodeDrainDTO::READ) {
            return ($request->cursor === 0 || ($this->version === $request->version && $this->entries !== []))
                && ($this->nextCursor === null || $this->nextCursor === $request->cursor + count($this->entries));
        }
        if ($this->entries !== [] || $this->nextCursor !== null) {
            return false;
        }
        return match ($request->action) {
            PeerNodeDrainDTO::BEGIN => $this->version > 0,
            PeerNodeDrainDTO::PUT => $this->version === $request->version + 1 && $this->status === NodeDrainReport::IN_PROGRESS,
            PeerNodeDrainDTO::FINISH => $this->version === $request->version + 1
                && in_array($this->status, [NodeDrainReport::PARTIAL, NodeDrainReport::COMPLETE], true),
        };
    }

    /** @return array<string, mixed> Status and read page */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_START => $this->start,
            self::FIELD_REVISION => $this->revision,
            self::FIELD_VERSION => $this->version,
            self::FIELD_STATUS => $this->status,
            self::FIELD_ENTRIES => array_map(static fn (NodeDrainEntry $entry): array => $entry->toArray(), $this->entries),
            self::FIELD_NEXT_CURSOR => $this->nextCursor,
        ];
    }

    /**
     * @param array<string, mixed> $data Decoded status
     * @param ?string $json Original reply to distinguish an empty JSON object from a list
     * @return static Source's answer
     * @throws PeerTransportException When fields are missing, malformed or inconsistent
     */
    public static function fromArray(array $data, ?string $json = null): static
    {
        try {
            $entries = self::requireArray($data, self::FIELD_ENTRIES);
            if (!array_is_list($entries) || ($json !== null && !is_array(json_decode($json)->{self::FIELD_ENTRIES} ?? null))) {
                throw new PeerTransportException('Expected a list of drain entries');
            }
            return new static(
                self::requireString($data, self::FIELD_START),
                self::requireInt($data, self::FIELD_REVISION),
                self::requireInt($data, self::FIELD_VERSION),
                self::requireString($data, self::FIELD_STATUS),
                array_map(PeerNodeDrainDTO::readEntry(...), $entries),
                self::requireNullableInt($data, self::FIELD_NEXT_CURSOR),
            );
        } catch (InvalidFormatException $failure) {
            throw new PeerTransportException('Malformed drain status', previous: $failure);
        }
    }
}
