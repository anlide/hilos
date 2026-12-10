<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;

/** Bounded raw JSON bytes carried in both freeze transports. */
final class FreezePartData
{
    public const int MAX_BYTES = 4096;
    /** Four base64 characters for each complete or padded group of three raw bytes. */
    public const int MAX_ENCODED_BYTES = 5464;

    private const int RAW_BYTES_PER_GROUP = 3;
    private const int CHARACTERS_PER_GROUP = 4;

    /**
     * @param string $data Encoded part from the outer envelope
     * @return bool Whether the envelope can carry a nonempty, bounded part
     */
    public static function fits(string $data): bool
    {
        return $data !== '' && strlen($data) <= self::MAX_ENCODED_BYTES;
    }

    /**
     * @param string $data Encoded part from a size-checked envelope
     * @return int Raw byte charge inferred before decode
     */
    public static function decodedLength(string $data): int
    {
        $padding = str_ends_with($data, '==') ? 2 : (str_ends_with($data, '=') ? 1 : 0);

        return max(0, intdiv(strlen($data), self::CHARACTERS_PER_GROUP) * self::RAW_BYTES_PER_GROUP - $padding);
    }

    /**
     * @param string $data Encoded part from a size-checked envelope
     * @return string Raw JSON bytes
     * @throws PeerTransportException When the bytes are outside the canonical base64 or size boundary
     */
    public static function decode(string $data): string
    {
        $raw = base64_decode($data, true);
        if ($raw === false || $raw === '' || strlen($raw) > self::MAX_BYTES || base64_encode($raw) !== $data) {
            throw new PeerTransportException('Invalid freeze part data');
        }

        return $raw;
    }
}
