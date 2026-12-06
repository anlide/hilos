<?php

declare(strict_types=1);

namespace Hilos\Cluster\Probe\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/** A cluster stand ping for one placed addressee. */
final class ProbePingSignalData extends BaseDTO implements SignalDataInterface
{
    public const string index = 'index';
    public const string token = 'token';
    public const string holdMs = 'holdMs';

    public const int MAX_HOLD_MS = 30_000;

    /**
     * @param string $index Index of the placed addressee
     * @param string $token Correlation token the addressee logs on receipt
     * @param int $holdMs Time to occupy the worker after logging, in milliseconds
     * @throws InvalidFormatException When the token or hold time is invalid
     */
    public function __construct(
        public readonly string $index,
        public readonly string $token,
        public readonly int $holdMs,
    ) {
        if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $this->token) !== 1) {
            throw new InvalidFormatException('Probe ping token must contain 1 to 64 ASCII letters, digits, underscores or hyphens');
        }

        if ($this->holdMs < 0 || $this->holdMs > self::MAX_HOLD_MS) {
            throw new InvalidFormatException('Probe ping holdMs must be between 0 and ' . self::MAX_HOLD_MS);
        }
    }

    /** @return array<string, string|int> Probe ping for transport */
    public function toArray(): array
    {
        return [
            self::index => $this->index,
            self::token => $this->token,
            self::holdMs => $this->holdMs,
        ];
    }

    /**
     * @param array<string, mixed> Probe ping from transport
     * @return static Parsed probe ping
     * @throws InvalidFormatException When a field is missing or invalid
     */
    public static function fromArray(array $data): static
    {
        return new static(
            index: self::requireString($data, self::index),
            token: self::requireString($data, self::token),
            holdMs: self::requireInt($data, self::holdMs),
        );
    }
}
