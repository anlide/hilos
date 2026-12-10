<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;

/** The accepted sequence for one source master's run within the target generation. */
final class FreezeProgressSeen extends FreezePayload
{
    public const string FIELD_NODE_ID = 'nodeId';
    public const string FIELD_START = 'start';
    public const string FIELD_SEQ = FreezeProgress::FIELD_SEQ;

    public readonly string $nodeId;
    public readonly string $start;

    /**
     * @param string|FreezeScannedText $nodeId Source node
     * @param string|FreezeScannedText $start Start identifier of its master
     * @param int $seq Positive sequence accepted from that run
     * @throws PeerTransportException When the source identity or sequence is invalid
     */
    public function __construct(string|FreezeScannedText $nodeId, string|FreezeScannedText $start, public readonly int $seq)
    {
        $node = FreezeScannedText::nonBlank($nodeId);
        $run = FreezeScannedText::nonBlank($start);
        if ($node === null || $run === null || $seq < 1) {
            throw new PeerTransportException('Accepted freeze progress requires a node, start and positive sequence');
        }
        $this->nodeId = $node;
        $this->start = $run;
    }

    /** @return array<string, mixed> Accepted position on the wire */
    public function toArray(): array
    {
        return [self::FIELD_NODE_ID => $this->nodeId, self::FIELD_START => $this->start, self::FIELD_SEQ => $this->seq];
    }

    /**
     * @param array<string, mixed> $data Decoded accepted position
     * @return static Restored accepted position
     * @throws PeerTransportException When the position is malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            return new static(
                self::requireString($data, self::FIELD_NODE_ID),
                self::requireString($data, self::FIELD_START),
                self::requireInt($data, self::FIELD_SEQ),
            );
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
