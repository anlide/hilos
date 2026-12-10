<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;

/** The latest real progress observed at the source for this generation. */
final class FreezeProgress extends FreezePayload
{
    public const string FIELD_SEQ = 'seq';
    public const string FIELD_EPOCH = 'epoch';

    /**
     * @param int $seq Positive sequence in the source master's run and generation
     * @param ?string $epoch Progress epoch observed by the source at the real step
     * @throws PeerTransportException When the sequence is not positive
     */
    public function __construct(public readonly int $seq, public readonly ?string $epoch)
    {
        if ($seq < 1) {
            throw new PeerTransportException('Freeze progress requires a positive sequence');
        }
    }

    public function __destruct()
    {
        FreezePayloadRetirement::releaseLongText($this, $this->epoch);
    }

    /** @return array<string, mixed> Progress on the wire */
    public function toArray(): array
    {
        return [self::FIELD_SEQ => $this->seq, self::FIELD_EPOCH => $this->epoch];
    }

    /**
     * @param array<string, mixed> $data Decoded source progress
     * @return static Restored source progress
     * @throws PeerTransportException When progress is malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            return new static(self::requireInt($data, self::FIELD_SEQ), self::requireNullableString($data, self::FIELD_EPOCH));
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
