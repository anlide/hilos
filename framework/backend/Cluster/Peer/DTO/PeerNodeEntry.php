<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\BaseDTO;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Core\Exception\InvalidFormatException;

/**
 * Wire form of one known cluster node inside a gossip frame.
 *
 * Carries identity and the publisher's firsthand observation of the process start.
 * It carries no liveness: a node takes liveness only
 * from its own link to the node it describes, so a neighbour has no liveness to
 * hand over (HIL-1059). The master-local `lastSeen` stays off the wire as well. It
 * bridges the wire and the domain: {@see fromNode()} serializes a
 * {@see ClusterNode}, {@see toIdentity()} reads it back as a {@see NodeIdentity}
 * the registry can merge.
 */
final class PeerNodeEntry extends BaseDTO
{
    /** @var string Payload key: node id */
    public const string FIELD_NODE_ID = 'nodeId';

    /** @var string Payload key: readable node name */
    public const string FIELD_NODE_NAME = 'name';

    /** @var string Payload key: node role */
    public const string FIELD_NODE_ROLE = 'role';

    /** @var string Payload key: declared capability tags */
    public const string FIELD_NODE_CAPABILITIES = 'capabilities';

    /** @var string Payload key: advertised host:port address */
    public const string FIELD_ADDRESS = 'address';

    /** @var string Payload key: witnessed process start */
    public const string FIELD_START = 'start';

    /**
     * @param string $nodeId Node id
     * @param string $name Readable node name
     * @param NodeRole $role Node role
     * @param list<string> $capabilities Declared capability tags
     * @param ?PeerAddress $address Advertised address peers dial to reach the node
     * @param ?string $start Start witnessed by the publisher, when known
     */
    public function __construct(
        public readonly string $nodeId,
        public readonly string $name,
        public readonly NodeRole $role,
        public readonly array $capabilities,
        public readonly ?PeerAddress $address,
        public readonly ?string $start = null,
    ) {
    }

    /**
     * Serializes a registry node into its wire entry.
     *
     * @param ClusterNode $node Registry node
     * @param ?string $start Start witnessed by the publisher
     * @return self Wire entry
     */
    public static function fromNode(ClusterNode $node, ?string $start = null): self
    {
        return new self($node->nodeId, $node->name, $node->role, $node->capabilities, $node->address, $start);
    }

    /**
     * Builds a wire entry from an identity.
     *
     * @param NodeIdentity $identity Node identity
     * @param ?string $start Start witnessed by the publisher
     * @return self Wire entry
     */
    public static function fromIdentity(NodeIdentity $identity, ?string $start = null): self
    {
        return new self($identity->nodeId, $identity->name, $identity->role, $identity->capabilities, $identity->address, $start);
    }

    /**
     * @param string $start Start witnessed by the publisher
     * @return self Same membership facts with the authenticated start
     */
    public function withStart(string $start): self
    {
        return $this->start === $start ? $this : new self($this->nodeId, $this->name, $this->role, $this->capabilities, $this->address, $start);
    }

    /**
     * Reads this wire entry back as a node identity for the registry to merge.
     *
     * @return NodeIdentity Node identity
     */
    public function toIdentity(): NodeIdentity
    {
        return NodeIdentity::of($this->nodeId, $this->name, $this->role, $this->capabilities, $this->address);
    }

    /**
     * Serializes the entry to its wire array.
     *
     * @return array<string, mixed> Entry payload
     */
    public function toArray(): array
    {
        return [
            self::FIELD_NODE_ID => $this->nodeId,
            self::FIELD_NODE_NAME => $this->name,
            self::FIELD_NODE_ROLE => $this->role->value,
            self::FIELD_NODE_CAPABILITIES => $this->capabilities,
            self::FIELD_ADDRESS => $this->address?->toString(),
            self::FIELD_START => $this->start,
        ];
    }

    /**
     * Restores an entry from its wire array.
     *
     * @param array<string, mixed> $data Entry payload
     * @return static Restored entry
     * @throws PeerTransportException When the node id or name is missing or blank, or the role is invalid
     */
    public static function fromArray(array $data): static
    {
        $nodeIdValue = $data[self::FIELD_NODE_ID] ?? null;
        $nodeId = is_string($nodeIdValue) ? trim($nodeIdValue) : null;
        if ($nodeId === null || $nodeId === '') {
            throw new PeerTransportException('Peer node entry is missing the node id');
        }

        try {
            $name = trim(self::requireString($data, self::FIELD_NODE_NAME));
            $start = self::requireNullableString($data, self::FIELD_START);
        } catch (InvalidFormatException $exception) {
            throw new PeerTransportException('Peer node entry is malformed: ' . $exception->getMessage(), 0, $exception);
        }
        if ($name === '') {
            throw new PeerTransportException('Peer node entry is missing the node name');
        }

        if ($start === '') {
            throw new PeerTransportException('Peer node entry has a blank process start');
        }

        $roleValue = $data[self::FIELD_NODE_ROLE] ?? null;
        $role = is_string($roleValue) ? NodeRole::tryFrom($roleValue) : null;
        if ($role === null) {
            $shownRole = is_string($roleValue) ? $roleValue : get_debug_type($roleValue);
            throw new PeerTransportException("Peer node entry has an invalid node role '{$shownRole}'");
        }

        $address = $data[self::FIELD_ADDRESS] ?? null;

        return new static(
            nodeId: $nodeId,
            name: $name,
            role: $role,
            capabilities: PeerDTO::normalizeCapabilities($data[self::FIELD_NODE_CAPABILITIES] ?? []),
            address: is_string($address) ? PeerAddress::fromString($address) : null,
            start: $start,
        );
    }
}
