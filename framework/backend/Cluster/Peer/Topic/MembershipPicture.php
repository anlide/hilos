<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Core\Exception\InvalidFormatException;

/** Membership, leadership and planned departure as seen by one topic owner. */
final class MembershipPicture extends BaseDTO implements PeerTopicPicture
{
    public const string FIELD_NODES = 'nodes';
    public const string FIELD_LEADERSHIP = 'leadership';
    public const string FIELD_TERM = 'term';
    public const string FIELD_LEADS = 'leads';
    public const string FIELD_LEAVING = 'leaving';
    public const string FIELD_SUCCESSOR = 'successor';

    /**
     * @param list<PeerNodeEntry> $nodes Nodes the owner knows about
     * @param ?MembershipLeadershipClaim $leadership The owner's claim, absent for a slave
     * @param ?MembershipLeaving $leaving The owner's planned departure, when announced
     */
    public function __construct(
        public readonly array $nodes,
        public readonly ?MembershipLeadershipClaim $leadership,
        public readonly ?MembershipLeaving $leaving,
    ) {
    }

    /**
     * @param PeerTopicChange $change Fact changed since this picture
     * @return self Picture at the new version
     * @throws PeerTransportException When the change belongs to another topic
     */
    public function withChange(PeerTopicChange $change): self
    {
        if (!$change instanceof MembershipChange) {
            throw new PeerTransportException('Membership picture requires a membership change');
        }
        $value = $change->value;
        if ($value instanceof MembershipLeadershipClaim) {
            return new self($this->nodes, $value, $this->leaving);
        }
        if ($value instanceof MembershipLeaving) {
            return new self($this->nodes, $this->leadership, $value);
        }
        $nodes = $this->nodes;
        foreach ($nodes as $index => $node) {
            if ($node->nodeId === $value->nodeId) {
                $nodes[$index] = $value;
                return new self($nodes, $this->leadership, $this->leaving);
            }
        }
        $nodes[] = $value;
        return new self($nodes, $this->leadership, $this->leaving);
    }

    /** @return array<string, mixed> Complete membership picture */
    public function toArray(): array
    {
        return [
            self::FIELD_NODES => array_map(static fn (PeerNodeEntry $entry): array => $entry->toArray(), $this->nodes),
            self::FIELD_LEADERSHIP => $this->leadership?->toArray(),
            self::FIELD_LEAVING => $this->leaving?->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $data Complete picture from the owner
     * @return static Restored membership picture
     * @throws PeerTransportException When a field or node entry is malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $entries = self::requireArray($data, self::FIELD_NODES);
            if (!array_is_list($entries)) {
                throw new PeerTransportException('Membership nodes must be a list');
            }
            $nodes = [];
            foreach ($entries as $entry) {
                if (!is_array($entry)) {
                    throw new PeerTransportException('Expected a node entry in membership nodes');
                }
                $nodes[] = PeerNodeEntry::fromArray($entry);
            }
            $leadership = self::requireNullableArray($data, self::FIELD_LEADERSHIP);
            $leaving = self::requireNullableArray($data, self::FIELD_LEAVING);
            return new static(
                $nodes,
                $leadership === null ? null : MembershipLeadershipClaim::fromArray($leadership),
                $leaving === null ? null : MembershipLeaving::fromArray($leaving),
            );
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
