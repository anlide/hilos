<?php

declare(strict_types=1);

namespace Hilos\Runtime\Stream;

use Hilos\BaseDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;

/**
 * One frame of an ordinary RT stream, the same on the worker link and on the peer link: a part of
 * an operation, a skip of one, or the receiver's answer to either.
 *
 * A part carries at most {@see self::MAX_PART_BYTES} decoded bytes of its operation's logical
 * object; the bytes travel as strict base64, so this frame is the one bounded thing a transport
 * json-encodes. A skip takes the position of an operation dropped before its first part: it names
 * the position and nothing else - no part, no final mark, no bytes. An answer carries no bytes,
 * only its status; a skip is answered at part zero. The transport adds its own type key around
 * these fields ({@see WorkerRtSyncStreamDTO}, {@see PeerRtSyncStreamDTO}).
 */
final class RtSyncStreamFrame extends BaseDTO
{
    /** @var int Random bytes a stream id is drawn from; its hex is twice as long */
    public const int STREAM_ID_BYTES = 16;
    /** @var int Most decoded payload bytes one part carries */
    public const int MAX_PART_BYTES = 16384;

    /** @var string Payload key: part, skip or answer */
    public const string FIELD_KIND = 'kind';
    /** @var string Payload key: the stream of one direction of one channel instance */
    public const string FIELD_STREAM_ID = 'streamId';
    /** @var string Payload key: the operation's position in its stream - the revision its sender took it under, from one */
    public const string FIELD_SEQUENCE = 'sequence';
    /** @var string Payload key: the part's position in its operation, from zero */
    public const string FIELD_PART = 'part';
    /** @var string Payload key: whether the part is its operation's last */
    public const string FIELD_FINAL = 'final';
    /** @var string Payload key: the part's bytes, strict base64 */
    public const string FIELD_DATA = 'data';
    /** @var string Payload key: the answer's status */
    public const string FIELD_STATUS = 'status';

    /** @var string Kind of a frame carrying a part of an operation */
    public const string KIND_PART = 'part';
    /** @var string Kind of a frame answering a part or a skip */
    public const string KIND_ACK = 'ack';
    /** @var string Kind of a frame taking the position of an operation dropped before its first part */
    public const string KIND_SKIP = 'skip';

    /** @var string Shape of a stream id: 32 lowercase hex digits */
    private const string STREAM_ID_PATTERN = '/^[0-9a-f]{32}$/D';

    /**
     * @param string $kind {@see self::KIND_PART}, {@see self::KIND_SKIP} or {@see self::KIND_ACK}
     * @param string $streamId Stream of one direction of one channel instance
     * @param int $sequence Operation's position in its stream: the revision its sender took it under, from one
     * @param int $part Part's position in its operation, from zero; zero on a skip, which has none on the wire
     * @param bool $final Whether a part is its operation's last; false on a skip and on an answer
     * @param string $data Decoded bytes of a part; empty on a skip and on an answer
     * @param ?RtSyncStreamStatus $status Status of an answer; null on a part and on a skip
     */
    private function __construct(
        public readonly string $kind,
        public readonly string $streamId,
        public readonly int $sequence,
        public readonly int $part,
        public readonly bool $final,
        public readonly string $data,
        public readonly ?RtSyncStreamStatus $status,
    ) {
    }

    /**
     * @param string $streamId Stream of one direction of one channel instance
     * @param int $sequence Operation's position in its stream, from one
     * @param int $part Part's position in its operation, from zero
     * @param bool $final Whether the part is its operation's last
     * @param string $data Decoded bytes, at most {@see self::MAX_PART_BYTES}
     * @return self Part frame
     * @throws InvalidFormatException When a field is outside its domain
     */
    public static function part(string $streamId, int $sequence, int $part, bool $final, string $data): self
    {
        $frame = new self(self::KIND_PART, $streamId, $sequence, $part, $final, $data, null);
        $frame->assertDomain();

        return $frame;
    }

    /**
     * @param string $streamId Stream the skipped operation belongs to
     * @param int $sequence Position of the operation dropped before its first part
     * @return self Skip frame
     * @throws InvalidFormatException When a field is outside its domain
     */
    public static function skip(string $streamId, int $sequence): self
    {
        $frame = new self(self::KIND_SKIP, $streamId, $sequence, 0, false, '', null);
        $frame->assertDomain();

        return $frame;
    }

    /**
     * @param string $streamId Stream the answered part or skip belongs to
     * @param int $sequence Answered operation
     * @param int $part Answered part; zero for a skip
     * @param RtSyncStreamStatus $status Answer
     * @return self Answer frame
     * @throws InvalidFormatException When a field is outside its domain
     */
    public static function ack(string $streamId, int $sequence, int $part, RtSyncStreamStatus $status): self
    {
        $frame = new self(self::KIND_ACK, $streamId, $sequence, $part, false, '', $status);
        $frame->assertDomain();

        return $frame;
    }

    /** @return bool Whether this frame carries a part of an operation */
    public function isPart(): bool
    {
        return $this->kind === self::KIND_PART;
    }

    /** @return bool Whether this frame takes the position of an operation dropped before its first part */
    public function isSkip(): bool
    {
        return $this->kind === self::KIND_SKIP;
    }

    /** @return bool Whether this frame answers a part or a skip rather than taking a position of the stream */
    public function isAnswer(): bool
    {
        return $this->kind === self::KIND_ACK;
    }

    /**
     * @return array<string, mixed> Wire fields, without the transport's type key
     */
    public function toArray(): array
    {
        $fields = [
            self::FIELD_KIND => $this->kind,
            self::FIELD_STREAM_ID => $this->streamId,
            self::FIELD_SEQUENCE => $this->sequence,
        ];
        if ($this->kind === self::KIND_SKIP) {
            return $fields;
        }
        $fields[self::FIELD_PART] = $this->part;
        if ($this->status === null) {
            $fields[self::FIELD_FINAL] = $this->final;
            $fields[self::FIELD_DATA] = base64_encode($this->data);
        } else {
            $fields[self::FIELD_STATUS] = $this->status->value;
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $data Wire fields
     * @return static Part, skip or answer
     * @throws InvalidFormatException When a field is missing, of the wrong type or outside its domain,
     *     a skip carries a part, a final mark or bytes, or the bytes are not strict base64
     */
    public static function fromArray(array $data): static
    {
        $kind = self::requireString($data, self::FIELD_KIND);
        $streamId = self::requireString($data, self::FIELD_STREAM_ID);
        $sequence = self::requireInt($data, self::FIELD_SEQUENCE);
        if ($kind === self::KIND_SKIP) {
            foreach ([self::FIELD_PART, self::FIELD_FINAL, self::FIELD_DATA] as $field) {
                if (array_key_exists($field, $data)) {
                    throw new InvalidFormatException("An RT stream skip names its position only and carries no {$field}");
                }
            }

            return self::skip($streamId, $sequence);
        }
        $part = self::requireInt($data, self::FIELD_PART);
        if ($kind === self::KIND_ACK) {
            $status = RtSyncStreamStatus::tryFrom(self::requireString($data, self::FIELD_STATUS))
                ?? throw new InvalidFormatException('An RT stream answer carries an unknown status');

            return self::ack($streamId, $sequence, $part, $status);
        }
        if ($kind !== self::KIND_PART) {
            throw new InvalidFormatException('An RT stream frame is neither a part, a skip nor an answer');
        }
        $encoded = self::requireString($data, self::FIELD_DATA);
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || base64_encode($bytes) !== $encoded) {
            throw new InvalidFormatException('An RT stream part carries bytes that are not strict base64');
        }

        return self::part($streamId, $sequence, $part, self::requireBool($data, self::FIELD_FINAL), $bytes);
    }

    /**
     * @throws InvalidFormatException When a field is outside its domain
     */
    private function assertDomain(): void
    {
        if (preg_match(self::STREAM_ID_PATTERN, $this->streamId) !== 1) {
            throw new InvalidFormatException('An RT stream id is 32 lowercase hex digits');
        }
        if ($this->sequence < 1 || $this->part < 0) {
            throw new InvalidFormatException('An RT stream position starts at sequence one and part zero');
        }
        if (strlen($this->data) > self::MAX_PART_BYTES) {
            throw new InvalidFormatException('An RT stream part carries more bytes than one part may');
        }
    }
}
