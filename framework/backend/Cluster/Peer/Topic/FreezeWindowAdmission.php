<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;

/** The pass and browser session involved in one locally earned admission. */
final class FreezeWindowAdmission extends FreezePayload
{
    public const string FIELD_PASS_HASH = 'passHash';
    public const string FIELD_SESSION_TOKEN_HASH = 'sessionTokenHash';

    public readonly string $passHash;
    public readonly string $sessionTokenHash;

    /**
     * @param string|FreezeScannedText $passHash Hash of the pass presented
     * @param string|FreezeScannedText $sessionTokenHash Hash of the admitted session
     * @throws PeerTransportException When either hash is empty
     */
    public function __construct(string|FreezeScannedText $passHash, string|FreezeScannedText $sessionTokenHash)
    {
        $pass = FreezeScannedText::nonBlank($passHash);
        $session = FreezeScannedText::nonBlank($sessionTokenHash);
        if ($pass === null || $session === null) {
            throw new PeerTransportException('Freeze admission requires nonempty pass and session hashes');
        }
        $this->passHash = $pass;
        $this->sessionTokenHash = $session;
    }

    /** @return array<string, mixed> Admission on the wire */
    public function toArray(): array
    {
        return [self::FIELD_PASS_HASH => $this->passHash, self::FIELD_SESSION_TOKEN_HASH => $this->sessionTokenHash];
    }

    /**
     * @param array<string, mixed> $data Decoded local admission
     * @return static Restored local admission
     * @throws PeerTransportException When the admission is malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            return new static(self::requireString($data, self::FIELD_PASS_HASH), self::requireString($data, self::FIELD_SESSION_TOKEN_HASH));
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
