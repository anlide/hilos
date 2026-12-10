<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Utils\Helpers\RandomHelper;

/**
 * Mints generations for the lifetime of the owning daemon.
 * The issuer is a random correlation identifier and carries no credentials.
 */
final class FreezeGeneration
{
    private const string FORMAT = 'f1';
    private const int GENERATION_PARTS = 3;
    private const int ISSUER_BYTES = 16;
    private const int UTF8_TAIL_BYTES = 3;
    private const int UTF8_CONTINUATION_MASK = 0xc0;
    private const int UTF8_CONTINUATION = 0x80;

    private readonly string $issuer;
    private int $ordinal = 0;

    public function __construct()
    {
        $this->issuer = RandomHelper::hex(self::ISSUER_BYTES);
    }

    /**
     * @param string $freezeId Versioned or legacy freeze identifier
     * @return ?array{issuer: string, ordinal: int} Generation parts, or null for an opaque identifier
     */
    public static function parse(string $freezeId): ?array
    {
        if (!str_starts_with($freezeId, self::FORMAT . ':')) {
            return null;
        }
        $parts = explode(':', $freezeId, self::GENERATION_PARTS);
        if (count($parts) !== self::GENERATION_PARTS || !self::isIssuer($parts[1])) {
            return null;
        }
        $ordinal = (int) $parts[2];
        if ($ordinal < 1 || (string) $ordinal !== $parts[2]) {
            return null;
        }
        return ['issuer' => $parts[1], 'ordinal' => $ordinal];
    }

    /**
     * @param string $freezeId Versioned or legacy freeze identifier
     * @return Generator<int, int, mixed, ?array{issuer: string, ordinal: int}> Paid parse, preserving the opaque fallback
     */
    public static function parsePrepared(string $freezeId): Generator
    {
        $length = strlen($freezeId);
        $size = FreezePayloadRetirement::BYTES_PER_STEP;
        if ($length <= $size) {
            yield $length;
            return self::parse($freezeId);
        }
        yield 0;
        if (!str_starts_with($freezeId, self::FORMAT . ':')) {
            return null;
        }
        $ordinalLimit = strlen((string) PHP_INT_MAX) + 1;
        yield $ordinalLimit;
        $suffixOffset = $length - $ordinalLimit;
        $suffix = substr($freezeId, $suffixOffset);
        $delimiter = strrpos($suffix, ':');
        if ($delimiter === false) {
            return null;
        }
        $ordinalText = substr($suffix, $delimiter + 1);
        $ordinal = (int) $ordinalText;
        if ($ordinal < 1 || (string) $ordinal !== $ordinalText) {
            return null;
        }

        $issuer = '';
        $end = $suffixOffset + $delimiter;
        for ($offset = strlen(self::FORMAT) + 1; $offset < $end;) {
            $next = min($offset + $size - self::UTF8_TAIL_BYTES, $end);
            yield min($next - $offset + self::UTF8_TAIL_BYTES, $end - $offset);
            if ($next < $end) {
                for ($tail = 0; (ord($freezeId[$next]) & self::UTF8_CONTINUATION_MASK) === self::UTF8_CONTINUATION; ++$tail) {
                    if ($tail === self::UTF8_TAIL_BYTES) {
                        return null;
                    }
                    --$next;
                }
            }
            $fragment = substr($freezeId, $offset, $next - $offset);
            if (!self::isIssuer($fragment)) {
                return null;
            }
            $issuer .= $fragment;
            $offset = $next;
        }

        return ['issuer' => $issuer, 'ordinal' => $ordinal];
    }

    /**
     * @param string $issuer Process identity as it appears in a freeze ID or release map
     * @return bool Whether the identity fills one nonempty segment of a generation
     */
    public static function isIssuer(string $issuer): bool
    {
        return preg_match('/\A[^:\x00\s]+\z/u', $issuer) === 1;
    }

    /**
     * @return string The next freeze ID for this daemon's issuer
     * @throws PeerTransportException When the issuer has exhausted the ordinal range
     */
    public function nextId(): string
    {
        if ($this->ordinal === PHP_INT_MAX) {
            throw new PeerTransportException('Freeze generation ordinal exhausted');
        }
        return self::FORMAT . ':' . $this->issuer . ':' . ++$this->ordinal;
    }
}
