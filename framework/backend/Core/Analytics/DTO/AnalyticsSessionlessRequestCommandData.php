<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/** Typed command request to compare a loaded sessionless HTTP fact with the test probe. */
final class AnalyticsSessionlessRequestCommandData extends BaseDTO implements SignalDataInterface
{
    private const int FIELD_COUNT = 2;

    private const string INVALID_PAYLOAD = 'Invalid sessionless request probe payload';

    /**
     * @param string $probeId Probe identifier encoded as 32 lowercase hex characters
     * @param string $expectedIpSha256 Expected address digest encoded as 64 lowercase hex characters
     * @throws InvalidFormatException When either value has the wrong format
     */
    public function __construct(
        public readonly string $probeId,
        public readonly string $expectedIpSha256,
    ) {
        if (preg_match('/\A[0-9a-f]{32}\z/', $probeId) !== 1 || preg_match('/\A[0-9a-f]{64}\z/', $expectedIpSha256) !== 1) {
            throw new InvalidFormatException(self::INVALID_PAYLOAD);
        }
    }

    /**
     * @param array<string, mixed> $data Command payload
     * @return static Validated probe with both fields intact
     * @throws InvalidFormatException When the payload has the wrong fields, types or values
     */
    public static function fromArray(array $data): static
    {
        if (count($data) !== self::FIELD_COUNT) {
            throw new InvalidFormatException(self::INVALID_PAYLOAD);
        }

        try {
            $probeId = self::requireString($data, AnalyticsCommandConstants::FIELD_PROBE_ID);
            $expectedIpSha256 = self::requireString($data, AnalyticsCommandConstants::FIELD_EXPECTED_IP_SHA256);
        } catch (InvalidFormatException) {
            throw new InvalidFormatException(self::INVALID_PAYLOAD);
        }

        return new static($probeId, $expectedIpSha256);
    }

    /** @return array<string, string> Command payload containing the identifier and digest */
    public function toArray(): array
    {
        return [
            AnalyticsCommandConstants::FIELD_PROBE_ID => $this->probeId,
            AnalyticsCommandConstants::FIELD_EXPECTED_IP_SHA256 => $this->expectedIpSha256,
        ];
    }
}
