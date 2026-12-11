<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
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

    /** @var string Wire key for the sender's last outgoing RT operation */
    public const string FIELD_AFTER = 'after';

    /** Decimal numbering contributes another byte at every power of this base. */
    private const int DECIMAL_BASE = 10;

    /**
     * Pack the mark before charging payload bytes or assigning a sequence.
     *
     * @param string $payload Original serialized peer object, before transport adds after or session positions
     * @param PeerFrameDelivery $delivery Delivery of the packed instance
     * @param int $outgoingRevision Last RT operation taken by the destination session's outgoing stream
     * @return string Payload to admit, preserving the serialization failure marker for the caller
     * @throws PeerTransportException If a required outgoing revision is negative
     */
    public static function packAfter(string $payload, PeerFrameDelivery $delivery, int $outgoingRevision): string
    {
        if (!$delivery->carriesAfter() || $payload === PeerDTO::JSON_ENCODING_FAILURE) {
            return $payload;
        }
        if ($outgoingRevision < 0) {
            throw new PeerTransportException('Outgoing peer after position must be nonnegative');
        }

        return '{' . self::afterPrefix($outgoingRevision) . substr($payload, 1);
    }

    /**
     * @param int $revision Validated nonnegative outgoing RT position
     * @return string Exact session field before a shared body
     */
    public static function afterPrefix(int $revision): string
    {
        return sprintf('"%s":%d,', self::FIELD_AFTER, $revision);
    }

    /**
     * @param int $revision Validated nonnegative outgoing RT position
     * @return int Bytes needed to stamp the mark on a prepared publication
     */
    public static function afterBytes(int $revision): int
    {
        return strlen(self::FIELD_AFTER) + strlen((string)$revision) + strlen('"":,');
    }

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

        $prefix = self::prefix($envelope->sequence, $envelope->acknowledged);
        return $envelope->payload instanceof PeerMarkedPayload
            ? $envelope->payload->line($prefix)
            : $prefix . substr($envelope->payload, 1);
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
     * @param PeerDTO $frame Frame parsed from these fields, with its instance-specific delivery
     * @param array<string, mixed> $data Decoded peer frame
     * @return ?int Required RT position, or null when the declaration omits it
     * @throws PeerTransportException When the mark is missing, malformed, or in a frame or reply that cannot carry it
     */
    public static function afterOf(PeerDTO $frame, array $data): ?int
    {
        self::requireUnmarkedReplies($frame, $data);
        if (!$frame->frameDelivery()->carriesAfter()) {
            if (array_key_exists(self::FIELD_AFTER, $data)) {
                throw new PeerTransportException('Unexpected after position on a peer frame');
            }
            return null;
        }

        $after = $data[self::FIELD_AFTER] ?? null;
        if (!is_int($after) || $after < 0) {
            throw new PeerTransportException('Peer frame requires an integer position after >= 0');
        }
        return $after;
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
        $positions = self::positionsOf($data);
        return $positions === null ? null : PeerSessionEnvelope::numbered($positions[0], $positions[1], $line);
    }

    /**
     * @internal
     * @param array<string, mixed> $data Decoded peer frame
     * @return ?array{int, int} Numbered position and its reverse receipt
     * @throws PeerTransportException When a numbered frame has a missing or malformed position
     */
    public static function positionsOf(array $data): ?array
    {
        if (!array_key_exists(self::FIELD_SEQUENCE, $data)) {
            return null;
        }

        $sequence = $data[self::FIELD_SEQUENCE];
        $acknowledged = $data[self::FIELD_ACKNOWLEDGED] ?? null;
        if (!is_int($sequence) || $sequence < 1 || !is_int($acknowledged) || $acknowledged < 0) {
            throw new PeerTransportException('Numbered peer frame requires integer positions seq >= 1 and ack >= 0');
        }

        return [$sequence, $acknowledged];
    }

    /**
     * @param PeerDTO $frame Parsed outer frame
     * @param array<string, mixed> $data Fields the frame was parsed from
     * @throws PeerTransportException When a nested reply carries its own mark
     */
    private static function requireUnmarkedReplies(PeerDTO $frame, array $data): void
    {
        while ($frame instanceof PeerRequestOutcomeDTO && $frame->reply !== null) {
            $data = $data[PeerRequestOutcomeDTO::FIELD_REPLY];
            if (array_key_exists(self::FIELD_AFTER, $data)) {
                throw new PeerTransportException('A nested peer reply cannot carry its own after position');
            }
            $frame = $frame->reply;
        }
    }
}
