<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Generator;
use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use Hilos\Core\Exception\InvalidFormatException;

/** The leader's complete set of RT claim refusals for the node on this session. */
final class RtClaimRefusalsPicture extends BaseDTO implements PeerTopicPicture
{
    public const string FIELD_REFUSALS = 'refusals';

    /** @param list<RtClaimRefusal> $refusals All current refusals for this recipient */
    public function __construct(public private(set) array $refusals)
    {
    }

    /** @return Generator<int, void> Release one row key or one entry of a retired receiving copy per step */
    public function releaseReceivedEntries(): Generator
    {
        while ($this->refusals !== []) {
            $keys = RtClaimRefusal::releaseStateIds(array_pop($this->refusals));
            yield;
            yield from $keys;
        }
    }

    /**
     * @param PeerTopicChange $change Replacement for all refusals from the leader for this recipient
     * @return self Refusals picture at the next version
     * @throws PeerTransportException When the change belongs to another topic
     */
    public function withChange(PeerTopicChange $change): self
    {
        if (!$change instanceof RtClaimRefusalsChange) {
            throw new PeerTransportException('RT claim refusals picture requires an RT claim refusals change');
        }
        return $change->picture;
    }

    /** @return array<string, mixed> Complete refusals on the wire */
    public function toArray(): array
    {
        return [self::FIELD_REFUSALS => array_map(static fn (RtClaimRefusal $entry): array => $entry->toArray(), $this->refusals)];
    }

    /**
     * @param array<string, mixed> $data Complete picture from the leader
     * @return static Restored refusals picture
     * @throws PeerTransportException When the refusal list or an entry is malformed
     */
    public static function fromArray(array $data): static
    {
        return new static(self::readRefusals($data));
    }

    /**
     * @param array<string, mixed> $data Picture or replacement from the leader
     * @return list<RtClaimRefusal> Complete refusal list
     * @throws PeerTransportException When the refusal list or an entry is malformed
     */
    public static function readRefusals(array $data): array
    {
        try {
            $entries = self::requireArray($data, self::FIELD_REFUSALS);
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
        if (!array_is_list($entries)) {
            throw new PeerTransportException('Peer RT claim refusals must be a list');
        }

        $refusals = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                throw new PeerTransportException('Expected an entry in peer RT claim refusals');
            }
            $refusals[] = RtClaimRefusal::fromArray($entry);
        }
        return $refusals;
    }
}
