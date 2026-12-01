<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Core\Exception\InvalidArgumentException;

/**
 * A numbered payload is a JSON object with a type, as serialized by {@see PeerDTO::toJson()}.
 * Inserting the two positions after its opening brace preserves the payload bytes and leaves
 * the whole line readable by {@see PeerDTO::fromWire()}.
 */
final class PeerSessionWire
{
    /** @var string Wire key for the sender's sequence number */
    public const string FIELD_SEQUENCE = 'seq';

    /** @var string Wire key for the last position the sender accepted */
    public const string FIELD_ACKNOWLEDGED = PeerSessionAckDTO::FIELD_ACK;

    /** Decimal numbering contributes another byte at every power of this base. */
    private const int DECIMAL_BASE = 10;

    /**
     * @param PeerSessionEnvelope $envelope Outgoing numbered payload or standalone receipt
     * @return string One peer frame without the line delimiter
     * @throws PeerTransportException If a standalone receipt acknowledges no payload
     */
    public static function line(PeerSessionEnvelope $envelope): string
    {
        if ($envelope->payload === null) {
            return (new PeerSessionAckDTO($envelope->acknowledged))->toJson();
        }

        return self::prefix($envelope->sequence, $envelope->acknowledged) . substr($envelope->payload, 1);
    }

    /**
     * @param int $sequence Sender's position
     * @param int $acknowledged Reverse receipt reserved with the frame
     * @return string Numbered fields replacing the payload's opening brace
     */
    public static function prefix(int $sequence, int $acknowledged): string
    {
        return sprintf('{"%s":%d,"%s":%d,', self::FIELD_SEQUENCE, $sequence, self::FIELD_ACKNOWLEDGED, $acknowledged);
    }

    /**
     * @param int $first First numbered payload
     * @param int $last Last numbered payload
     * @param int $acknowledged Reverse receipt shared by the range
     * @param int $payloadBytes Combined payload sizes before numbering
     * @return int Exact FIFO span including delimiters, without visiting or serializing its payloads
     */
    public static function spanBytes(int $first, int $last, int $acknowledged, int $payloadBytes): int
    {
        // The delimiter replaces the one byte removed with each payload's opening brace.
        $bytes = $payloadBytes + ($last - $first + 1) * strlen(self::prefix($first, $acknowledged));
        for ($boundary = self::DECIMAL_BASE ** strlen((string)$first); $boundary <= $last; $boundary *= self::DECIMAL_BASE) {
            $bytes += $last - $boundary + 1;
        }
        return $bytes;
    }

    /**
     * @param PeerPayloadSpan $span Packed turn in original sequence order
     * @param int $first First session sequence
     * @param int $count Number of admitted payloads
     * @param int $ack Reverse receipt
     * @param int $cap Inclusive ordinary wire cap
     * @return Generator<int, int> Offset and payload length of each individually paced frame
     */
    public static function oversizedFrames(PeerPayloadSpan $span, int $first, int $count, int $ack, int $cap): Generator
    {
        $threshold = $cap - strlen(self::prefix($first + $count - 1, $ack)) + 1;
        foreach ($span->largePayloads($threshold, $count) as $index => $bytes) {
            $seq = $first + $index;
            if (self::spanBytes($seq, $seq, $ack, $bytes) > $cap) {
                yield $index => $bytes;
            }
        }
    }

    /**
     * @param array<string, mixed> $data Decoded peer frame
     * @param string $line Original frame bytes to hand to the receiving session
     * @return ?PeerSessionEnvelope Numbered envelope, or null when the sequence key is absent
     * @throws PeerTransportException When a numbered frame has a missing or malformed position
     * @throws InvalidArgumentException If the envelope refuses the validated positions
     */
    public static function envelopeOf(array $data, string $line): ?PeerSessionEnvelope
    {
        if (!array_key_exists(self::FIELD_SEQUENCE, $data)) {
            return null;
        }

        $sequence = $data[self::FIELD_SEQUENCE];
        $acknowledged = $data[self::FIELD_ACKNOWLEDGED] ?? null;
        if (!is_int($sequence) || $sequence < 1 || !is_int($acknowledged) || $acknowledged < 0) {
            throw new PeerTransportException('Numbered peer frame requires integer positions seq >= 1 and ack >= 0');
        }

        return PeerSessionEnvelope::numbered($sequence, $acknowledged, $line);
    }
}
