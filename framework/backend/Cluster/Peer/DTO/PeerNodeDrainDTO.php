<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Placement\NodeDrainEntry;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use InvalidArgumentException;

/** One leader operation on the receiving process's drain record. */
final class PeerNodeDrainDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_node_drain';
    public const string FIELD_START = 'start';
    public const string FIELD_REVISION = 'revision';
    public const string FIELD_ACTION = 'action';
    public const string FIELD_VERSION = 'version';
    public const string FIELD_CURSOR = 'cursor';
    public const string FIELD_ENTRY = 'entry';

    public const string READ = 'read';
    public const string BEGIN = 'begin';
    public const string PUT = 'put';
    public const string FINISH = 'finish';

    /**
     * @param int $authorityTerm Leader's term
     * @param string $start Source process start
     * @param int $revision Confirmed block revision
     * @param string $action Operation on the record
     * @param int $version Expected version, zero for begin and initial read
     * @param int $cursor First position of the requested page
     * @param ?NodeDrainEntry $entry Replacement evidence for put
     * @throws PeerTransportException When the operation and its coordinates disagree
     */
    public function __construct(
        public readonly int $authorityTerm,
        public readonly string $start,
        public readonly int $revision,
        public readonly string $action,
        public readonly int $version = 0,
        public readonly int $cursor = 0,
        public readonly ?NodeDrainEntry $entry = null,
    ) {
        $valid = match ($action) {
            self::READ => ($cursor === 0) === ($version === 0),
            self::BEGIN => $version === 0 && $cursor === 0,
            self::PUT, self::FINISH => $version > 0 && $cursor === 0,
            default => false,
        };
        if (!$valid || $authorityTerm < 0 || trim($start) === '' || $revision <= 0 || $version < 0 || $cursor < 0
            || ($action === self::PUT) !== ($entry !== null)) {
            throw new PeerTransportException('Invalid drain operation or record coordinates');
        }
    }

    /** @return string Message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return PeerFrameDelivery Drain requests follow preceding writes and placement facts */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: true, orderGroups: [PeerOrderGroup::Placement]);
    }

    /** @return array<string, mixed> Operation without the transport coordinates */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_AUTHORITY_TERM => $this->authorityTerm,
            self::FIELD_START => $this->start,
            self::FIELD_REVISION => $this->revision,
            self::FIELD_ACTION => $this->action,
            self::FIELD_VERSION => $this->version,
            self::FIELD_CURSOR => $this->cursor,
            self::FIELD_ENTRY => $this->entry?->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $data Request fields
     * @return static Operation addressed to this process
     * @throws PeerTransportException When a field is missing, malformed or inconsistent
     */
    public static function fromArray(array $data): static
    {
        try {
            $entry = self::requireNullableArray($data, self::FIELD_ENTRY);
            return new static(
                self::readAuthorityTerm($data),
                self::requireString($data, self::FIELD_START),
                self::requireInt($data, self::FIELD_REVISION),
                self::requireString($data, self::FIELD_ACTION),
                self::requireInt($data, self::FIELD_VERSION),
                self::requireInt($data, self::FIELD_CURSOR),
                $entry === null ? null : self::readEntry($entry),
            );
        } catch (InvalidFormatException $failure) {
            throw new PeerTransportException('Malformed drain request', previous: $failure);
        }
    }

    /**
     * @param mixed $data Entry from a put or a status page
     * @return NodeDrainEntry Address and its evidence
     * @throws PeerTransportException When the address or evidence is malformed
     */
    public static function readEntry(mixed $data): NodeDrainEntry
    {
        if (!is_array($data)) {
            throw new PeerTransportException('Expected a drain entry object');
        }
        try {
            $order = self::requireNullableArray($data, NodeDrainEntry::FIELD_PLACEMENT_ID);
            $nodeId = self::requireNullableString($data, NodeDrainEntry::FIELD_NODE_ID);
            $until = self::requireNullableInt($data, NodeDrainEntry::FIELD_BUSY_UNTIL_MS);
            if (($nodeId !== null && trim($nodeId) === '') || ($until !== null && $until < 0)) {
                throw new PeerTransportException('Invalid drain holder or busy estimate');
            }
            return new NodeDrainEntry(
                self::requireString($data, NodeDrainEntry::FIELD_AGENT_TYPE),
                self::requireNullableString($data, NodeDrainEntry::FIELD_AGENT_INDEX),
                $order === null ? null : PlacementId::fromWire($order),
                self::requireString($data, NodeDrainEntry::FIELD_STATE),
                $nodeId,
                self::requireNullableString($data, NodeDrainEntry::FIELD_REASON),
                $until,
            );
        } catch (InvalidFormatException|InvalidArgumentException $failure) {
            throw new PeerTransportException('Malformed drain entry', previous: $failure);
        }
    }
}
