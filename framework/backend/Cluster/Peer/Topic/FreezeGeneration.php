<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Utils\Helpers\RandomHelper;

/**
 * Mints generations for the lifetime of the owning daemon.
 * The issuer is a random correlation identifier and carries no credentials.
 */
final class FreezeGeneration
{
    private const string FORMAT = 'f1';
    private const int ISSUER_BYTES = 16;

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
        $parts = explode(':', $freezeId);
        if (count($parts) !== 3 || $parts[0] !== self::FORMAT || !self::isIssuer($parts[1])) {
            return null;
        }
        $ordinal = (int) $parts[2];
        if ($ordinal < 1 || (string) $ordinal !== $parts[2]) {
            return null;
        }
        return ['issuer' => $parts[1], 'ordinal' => $ordinal];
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
