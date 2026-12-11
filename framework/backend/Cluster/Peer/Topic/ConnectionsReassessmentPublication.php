<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\Session\PeerPreparedPayload;

/** A visit's prepared JSON with independent slots for the address and the two counters. */
final class ConnectionsReassessmentPublication
{
    private const int JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /** @var list<string> Unchanging fragments on either side of version, order number and start */
    private array $fixed = [];
    private readonly int $fixedBytes;
    private string $encodedStart;
    public private(set) string $start;

    /**
     * @param PeerTopicChangeDTO $frame Initial template for exactly one reassessment
     * @param ?Closure(Generator<int, ?int>): void $retire Owner of the visit's prepared bytes
     * @throws PeerTransportException When the topic template cannot be encoded
     */
    public function __construct(PeerTopicChangeDTO $frame, ?Closure $retire)
    {
        $fields = $frame->toArray();
        $order = &$fields[PeerTopicChangeDTO::FIELD_CHANGE][ConnectionsChange::FIELD_PUT_ORDERS][0];
        $this->replaceStart($order[ConnectionsOrder::FIELD_TO_START]);
        $fields[PeerTopicChangeDTO::FIELD_VERSION] = null;
        $order[ConnectionsOrder::FIELD_ID] = null;
        $order[ConnectionsOrder::FIELD_TO_START] = null;
        $keys = implode('|', [PeerTopicChangeDTO::FIELD_VERSION, ConnectionsOrder::FIELD_ID, ConnectionsOrder::FIELD_TO_START]);
        $fixed = preg_split('/"(?:' . $keys . ')":\Knull/', substr(self::encode($fields), 1));
        if ($fixed === false || count($fixed) !== 4) {
            throw new PeerTransportException('Could not prepare browser connections window publication');
        }
        $this->fixed = $fixed;
        $this->fixedBytes = 1 + array_sum(array_map(strlen(...), $fixed));
        if ($retire !== null) {
            FreezePayloadRetirement::bind($this, $retire);
        }
    }

    /** Drops the draft on the owning budget, including when its authority is revoked. */
    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->fixed, isset($this->encodedStart) ? [$this->encodedStart] : []);
    }

    /**
     * @param string $start New authenticated recipient start
     * @throws PeerTransportException When the start cannot be encoded
     */
    public function replaceStart(string $start): void
    {
        if (isset($this->encodedStart)) {
            FreezePayloadRetirement::release($this, [$this->encodedStart]);
        }
        $this->start = $start;
        $this->encodedStart = self::encode($start);
    }

    /**
     * @param int $version Current next topic version
     * @param int $id Current next order number
     * @return int Exact encoded bytes including the publication delimiter
     */
    public function bytes(int $version, int $id): int
    {
        return $this->fixedBytes + strlen((string)$version) + strlen((string)$id) + strlen($this->encodedStart) + strlen("\n");
    }

    /**
     * @param int $version Next version reserved for publication
     * @param int $id Next order number reserved for publication
     * @param ?Closure(Generator<int, ?int>): void $retire Owner of the resulting shared body's storage
     * @return PeerPreparedPayload Original wire fragments with the final version and order number
     */
    public function payload(int $version, int $id, ?Closure $retire): PeerPreparedPayload
    {
        $body = new PeerPreparedPayload([
            $this->fixed[0], (string)$version, $this->fixed[1], (string)$id, $this->fixed[2], $this->encodedStart, $this->fixed[3],
        ], $retire);
        $this->fixed = [];
        unset($this->encodedStart);
        return $body;
    }

    /**
     * @param array<string, mixed>|string $value Topic template or start
     * @return string Encoding matching the topic DTO
     * @throws PeerTransportException When the payload cannot be serialized
     */
    private static function encode(array|string $value): string
    {
        $encoded = json_encode($value, self::JSON_FLAGS);
        if ($encoded === false) {
            throw new PeerTransportException('Could not encode browser connections window publication');
        }
        return $encoded;
    }
}
