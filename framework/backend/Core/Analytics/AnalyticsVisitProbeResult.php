<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Core\Analytics\DTO\AnalyticsVisitCommandData;
use Hilos\Core\Exception\InvalidArgumentException;

/** Typed result of a test-only analytics visit probe, either ready or waiting with no partial fields. */
final readonly class AnalyticsVisitProbeResult
{
    public const int MAX_SAFE_NUMBER = 9007199254740991;

    private const string INVALID_RESULT = 'Cannot read analytics visit';

    /**
     * @param string $state Probe outcome, either ready or waiting
     * @param ?int $browserSessionId Resolved browser session id when ready, null when waiting
     * @param ?int $visitNo Proven visit number when ready, null when waiting
     * @param ?int $publishedGeneration Effective publication marker generation when ready, null when waiting
     * @param int $matchedActionCount Number of proven expectations when ready, zero when waiting
     */
    private function __construct(
        public string $state,
        public ?int $browserSessionId,
        public ?int $visitNo,
        public ?int $publishedGeneration,
        public int $matchedActionCount,
    ) {
    }

    /** @return self Unproven probe result without partial coordinates */
    public static function waiting(): self
    {
        return new self(AnalyticsVisitPublication::WAITING, null, null, null, 0);
    }

    /**
     * @param int $browserSessionId Resolved positive browser session id
     * @param int $visitNo Proven positive visit number
     * @param int $publishedGeneration Effective publication marker generation
     * @param int $matchedActionCount Exact count of proven expected actions
     * @return self Proven probe result with complete coordinates
     * @throws InvalidArgumentException When any coordinate or matched count is outside valid bounds
     */
    public static function ready(
        int $browserSessionId,
        int $visitNo,
        int $publishedGeneration,
        int $matchedActionCount,
    ): self {
        if (!self::isPositiveSafeInt($browserSessionId)
            || !self::isPositiveSafeInt($visitNo)
            || !self::isPositiveSafeInt($publishedGeneration)
            || $matchedActionCount < 1
            || $matchedActionCount > AnalyticsVisitCommandData::MAX_ACTIONS
        ) {
            throw new InvalidArgumentException(self::INVALID_RESULT);
        }

        return new self(
            AnalyticsVisitPublication::READY,
            $browserSessionId,
            $visitNo,
            $publishedGeneration,
            $matchedActionCount,
        );
    }

    /** @return array<string, int|string|null> Exact command response payload */
    public function toArray(): array
    {
        return [
            AnalyticsCommandConstants::FIELD_STATE => $this->state,
            AnalyticsCommandConstants::FIELD_BROWSER_SESSION_ID => $this->browserSessionId,
            AnalyticsCommandConstants::FIELD_VISIT_NO => $this->visitNo,
            AnalyticsCommandConstants::FIELD_PUBLISHED_GENERATION => $this->publishedGeneration,
            AnalyticsCommandConstants::FIELD_MATCHED_ACTION_COUNT => $this->matchedActionCount,
        ];
    }

    /**
     * @param int $value Candidate positive wire-safe integer
     * @return bool Whether the value is between 1 and MAX_SAFE_NUMBER
     */
    private static function isPositiveSafeInt(int $value): bool
    {
        return $value >= 1 && $value <= self::MAX_SAFE_NUMBER;
    }
}
