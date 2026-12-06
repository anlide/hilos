<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;

/** The complete RT and DB reader interest of a node. */
final class SourceInterestPicture extends BaseDTO implements PeerTopicPicture
{
    public const string FIELD_RT_COLLECTIONS = 'rtCollections';
    public const string FIELD_DB_COLLECTIONS = 'dbCollections';

    /**
     * @param list<string> $rtCollections Runtime collections the node reads
     * @param list<string> $dbCollections Database collections the node reads
     */
    public function __construct(
        public readonly array $rtCollections,
        public readonly array $dbCollections,
    ) {
    }

    /**
     * @param PeerTopicChange $change Replacement for both halves of the picture
     * @return self Reader interest at the next version
     * @throws PeerTransportException When the change belongs to another topic
     */
    public function withChange(PeerTopicChange $change): self
    {
        if (!$change instanceof SourceInterestChange) {
            throw new PeerTransportException('Source interest picture requires a source interest change');
        }
        return $change->picture;
    }

    /** @return array<string, mixed> Both collection lists on the wire */
    public function toArray(): array
    {
        return [
            self::FIELD_RT_COLLECTIONS => $this->rtCollections,
            self::FIELD_DB_COLLECTIONS => $this->dbCollections,
        ];
    }

    /**
     * @param array<string, mixed> $data Both halves of the picture
     * @return static Restored interest
     * @throws PeerTransportException When either collection list is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::collectionList($data, self::FIELD_RT_COLLECTIONS),
            self::collectionList($data, self::FIELD_DB_COLLECTIONS),
        );
    }

    /**
     * @param array<string, mixed> $data Source interest or a version's answer
     * @param string $field Required collection list
     * @return list<string> Nonempty collection names, in report order and each named once
     * @throws PeerTransportException When the field is missing or is not a list
     */
    public static function collectionList(array $data, string $field): array
    {
        try {
            $entries = self::requireArray($data, $field);
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
        if (!array_is_list($entries)) {
            throw new PeerTransportException("Peer source interest field {$field} must be a list");
        }
        $names = [];
        foreach ($entries as $entry) {
            if (is_string($entry) && $entry !== '') {
                $names[$entry] = $entry;
            }
        }
        return array_values($names);
    }
}
