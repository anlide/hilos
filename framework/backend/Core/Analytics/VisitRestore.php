<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;

/** The freeze round that must be resolved before requesting visit admission. */
final class VisitRestore extends BaseDTO
{
    private const string ATTEMPT = 'freezeAttemptId';
    private const string GENERATION = 'freezeId';

    /**
     * @param string $freezeAttemptId Full freeze attempt
     * @param ?string $freezeId Cluster generation, null on a standalone node
     * @throws InvalidFormatException When either coordinate is malformed
     */
    public function __construct(public readonly string $freezeAttemptId, public readonly ?string $freezeId)
    {
        if (preg_match('/\A[0-9a-f]{32}\z/', $freezeAttemptId) !== 1 || $freezeId === '') {
            throw new InvalidFormatException('Invalid visit restore round');
        }
    }

    /**
     * @param ?self $other Round observed independently on the other side of a signal
     * @return bool Whether both the attempt and its generation match exactly
     */
    public function equals(?self $other): bool
    {
        return $this->freezeAttemptId === $other?->freezeAttemptId && $this->freezeId === $other->freezeId;
    }

    /** @return array<string, ?string> Both coordinates, including the standalone null */
    public function toArray(): array
    {
        return [self::ATTEMPT => $this->freezeAttemptId, self::GENERATION => $this->freezeId];
    }

    /**
     * @param array<string, mixed> $data Restore coordinates
     * @return static Round carried by the start
     * @throws InvalidFormatException When either coordinate is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        if (!array_key_exists(self::GENERATION, $data)) {
            throw new InvalidFormatException('Missing visit restore generation');
        }
        return new static(self::requireString($data, self::ATTEMPT), self::optionalString($data, self::GENERATION));
    }
}
