<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;

/** Effective byte limits advertised by a node during the peer handshake. */
final readonly class PeerHandshakeLimits
{
    /** @var string Wire key for the session resend window */
    public const string FIELD_SESSION_RESEND_WINDOW_BYTES = 'sessionResendWindowBytes';

    /** @var string Wire key for the link write buffer */
    public const string FIELD_LINK_WRITE_BUFFER_MAX_BYTES = 'linkWriteBufferMaxBytes';

    /** @var string Wire key for the JSON frame ceiling */
    public const string FIELD_JSON_FRAME_MAX_BYTES = 'jsonFrameMaxBytes';

    /**
     * @param int $sessionResendWindowBytes Effective session resend window
     * @param int $linkWriteBufferMaxBytes Effective link write buffer ceiling
     * @param int $jsonFrameMaxBytes Effective unread JSON frame ceiling
     */
    public function __construct(
        public int $sessionResendWindowBytes,
        public int $linkWriteBufferMaxBytes,
        public int $jsonFrameMaxBytes,
    ) {
    }

    /** @return array<string, int> Byte limits carried by the handshake */
    public function toArray(): array
    {
        return [
            self::FIELD_SESSION_RESEND_WINDOW_BYTES => $this->sessionResendWindowBytes,
            self::FIELD_LINK_WRITE_BUFFER_MAX_BYTES => $this->linkWriteBufferMaxBytes,
            self::FIELD_JSON_FRAME_MAX_BYTES => $this->jsonFrameMaxBytes,
        ];
    }

    /**
     * @param array<string, mixed> $data Decoded limits object
     * @return self Restored handshake limits
     * @throws PeerTransportException When a limit is missing or is not a positive integer
     */
    public static function fromArray(array $data): self
    {
        return new self(
            self::readLimit($data, self::FIELD_SESSION_RESEND_WINDOW_BYTES),
            self::readLimit($data, self::FIELD_LINK_WRITE_BUFFER_MAX_BYTES),
            self::readLimit($data, self::FIELD_JSON_FRAME_MAX_BYTES),
        );
    }

    /**
     * @param array<string, mixed> $data Decoded limits object
     * @param string $key Required byte limit
     * @return int Positive number of bytes
     * @throws PeerTransportException When the limit is missing or is not a positive integer
     */
    private static function readLimit(array $data, string $key): int
    {
        $bytes = $data[$key] ?? null;
        if (!is_int($bytes) || $bytes <= 0) {
            throw new PeerTransportException("Peer handshake is malformed: limits.{$key} requires a positive integer");
        }

        return $bytes;
    }
}
