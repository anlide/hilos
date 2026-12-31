<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Core\Exception\InvalidFormatException;

/** The single membership fact replaced at one version. */
final class MembershipChange extends BaseDTO implements PeerTopicChange
{
    public const string FIELD_KIND = 'kind';
    public const string FIELD_NODE = 'node';
    public const string KIND_NODE = 'node';
    public const string KIND_LEADERSHIP = 'leadership';
    public const string KIND_LEAVING = 'leaving';
    public const string KIND_PLACEMENT = 'placement';
    public const string KIND_BROWSER_ENTRANCE = 'browser_entrance';
    public const string KIND_VOTING = 'voting';
    public const string FIELD_VOTING = MembershipPicture::FIELD_VOTING;

    /**
     * @param PeerNodeEntry|MembershipLeadershipClaim|MembershipLeaving|MembershipPlacement|MembershipBrowserEntrance|MembershipVoting $value New fact
     */
    public function __construct(
        public readonly PeerNodeEntry|MembershipLeadershipClaim|MembershipLeaving|MembershipPlacement
            |MembershipBrowserEntrance|MembershipVoting $value,
    ) {
    }

    /** @return array<string, mixed> Change tagged with the kind of fact it carries */
    public function toArray(): array
    {
        return match (true) {
            $this->value instanceof PeerNodeEntry => [self::FIELD_KIND => self::KIND_NODE, self::FIELD_NODE => $this->value->toArray()],
            $this->value instanceof MembershipLeadershipClaim => [self::FIELD_KIND => self::KIND_LEADERSHIP] + $this->value->toArray(),
            $this->value instanceof MembershipLeaving => [self::FIELD_KIND => self::KIND_LEAVING] + $this->value->toArray(),
            $this->value instanceof MembershipPlacement => [self::FIELD_KIND => self::KIND_PLACEMENT] + $this->value->toArray(),
            $this->value instanceof MembershipBrowserEntrance => [self::FIELD_KIND => self::KIND_BROWSER_ENTRANCE] + $this->value->toArray(),
            $this->value instanceof MembershipVoting => [self::FIELD_KIND => self::KIND_VOTING, self::FIELD_VOTING => $this->value->toArray()],
        };
    }

    /**
     * @param array<string, mixed> $data Change from the owner
     * @return static The fact being changed
     * @throws PeerTransportException When the kind is unknown or its payload is malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            return new static(match (self::requireString($data, self::FIELD_KIND)) {
                self::KIND_NODE => PeerNodeEntry::fromArray(self::requireArray($data, self::FIELD_NODE)),
                self::KIND_LEADERSHIP => MembershipLeadershipClaim::fromArray($data),
                self::KIND_LEAVING => MembershipLeaving::fromArray($data),
                self::KIND_PLACEMENT => MembershipPlacement::fromArray($data),
                self::KIND_BROWSER_ENTRANCE => MembershipBrowserEntrance::fromArray($data),
                self::KIND_VOTING => MembershipVoting::fromArray(self::requireArray($data, self::FIELD_VOTING)),
                default => throw new PeerTransportException('Unknown membership change kind'),
            });
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
