<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Core\Exception\InvalidFormatException;

/** The complete set of RT claims asserted by the topic owner's agents. */
final class RtClaimsPicture extends BaseDTO implements PeerTopicPicture
{
    public const string FIELD_CLAIMS = 'claims';

    /** @param list<PeerRtClaimEntry> $claims All claims currently asserted by this node */
    public function __construct(public readonly array $claims)
    {
    }

    /**
     * @param list<PeerRtClaimEntry> $claims Complete ordered list to compare
     * @return bool Whether every entry, including its identity and scope, is unchanged
     */
    public function matches(array $claims): bool
    {
        if (count($this->claims) !== count($claims)) {
            return false;
        }
        foreach ($this->claims as $index => $entry) {
            if ($entry->toArray() !== $claims[$index]->toArray()) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param PeerTopicChange $change Replacement for all claims from the owner
     * @return self Claims picture at the next version
     * @throws PeerTransportException When the change belongs to another topic
     */
    public function withChange(PeerTopicChange $change): self
    {
        if (!$change instanceof RtClaimsChange) {
            throw new PeerTransportException('RT claims picture requires an RT claims change');
        }
        return new self($change->claims);
    }

    /** @return array<string, mixed> Complete RT claims on the wire */
    public function toArray(): array
    {
        return [self::FIELD_CLAIMS => array_map(static fn (PeerRtClaimEntry $entry): array => $entry->toArray(), $this->claims)];
    }

    /**
     * @param array<string, mixed> $data Complete picture from the owner
     * @return static Restored claims picture
     * @throws PeerTransportException When the claim list or an entry is malformed
     */
    public static function fromArray(array $data): static
    {
        return new static(self::readClaims($data));
    }

    /**
     * @param array<string, mixed> $data Picture or replacement from the owner
     * @return list<PeerRtClaimEntry> Complete claim list
     * @throws PeerTransportException When the claim list or an entry is malformed
     */
    public static function readClaims(array $data): array
    {
        try {
            $entries = self::requireArray($data, self::FIELD_CLAIMS);
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
        if (!array_is_list($entries)) {
            throw new PeerTransportException('Peer RT claims must be a list');
        }

        $claims = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                throw new PeerTransportException('Expected an entry in peer RT claims');
            }
            $claims[] = PeerRtClaimEntry::fromArray($entry);
        }
        return $claims;
    }
}
