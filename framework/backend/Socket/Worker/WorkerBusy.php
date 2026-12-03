<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker;

use Hilos\Constants\TimeConstants;

/** The last declaration on a worker link, with its receipt time and allowance. */
final readonly class WorkerBusy
{
    /** Largest positive epoch in milliseconds representable by a browser Date. */
    public const int MAX_EPOCH_MS = 8_640_000_000_000_000;

    private const float MIN_FRACTION_TO_COMPARE = 2 ** -20;
    private const int FRACTION_BLOCK_SCALE = 1 << 36;

    /** End of the allowance rounded to whole epoch milliseconds for reporting. */
    public int $untilEpochMs;

    /**
     * @param string $agentId Agent holding the worker
     * @param string $what Description supplied by that agent
     * @param float $untilMonotonic End of the declared allowance on this master
     * @param int $receivedAtUs Wall clock at first receipt in Unix microseconds
     * @param float $seconds Finite positive duration accepted by the declaration DTO
     */
    public function __construct(
        public string $agentId,
        public string $what,
        public float $untilMonotonic,
        private int $receivedAtUs,
        private float $seconds,
    ) {
        $untilEpochUs = min(
            self::MAX_EPOCH_MS * TimeConstants::US_PER_MILLISECOND,
            $receivedAtUs + $seconds * TimeConstants::US_PER_SECOND,
        );
        $this->untilEpochMs = (int)round($untilEpochUs / TimeConstants::US_PER_MILLISECOND);
    }

    /**
     * @param int $deadlineAtMs The signal's original epoch deadline in milliseconds
     * @return bool Whether the declared end reaches or exceeds the signal deadline
     */
    public function endsAtOrAfter(int $deadlineAtMs): bool
    {
        // The float cast rounds int64's maximum to 2^63, beyond any span between these clocks.
        if ($this->seconds >= (float)PHP_INT_MAX) {
            return true;
        }

        // Subtract the clocks by parts so the absolute deadline never needs scaling to microseconds.
        $remainingSeconds = intdiv($deadlineAtMs, TimeConstants::MS_PER_SECOND)
            - intdiv($this->receivedAtUs, TimeConstants::US_PER_SECOND);
        $remainingUs = ($deadlineAtMs % TimeConstants::MS_PER_SECOND) * TimeConstants::US_PER_MILLISECOND
            - $this->receivedAtUs % TimeConstants::US_PER_SECOND;
        $remainingSeconds += intdiv($remainingUs, TimeConstants::US_PER_SECOND);
        $remainingUs %= TimeConstants::US_PER_SECOND;
        if ($remainingUs < 0) {
            --$remainingSeconds;
            $remainingUs += TimeConstants::US_PER_SECOND;
        }

        $wholeSeconds = (int)$this->seconds;
        if ($wholeSeconds !== $remainingSeconds) {
            return $wholeSeconds > $remainingSeconds;
        }
        if ($remainingUs === 0) {
            return true;
        }
        $fraction = $this->seconds - $wholeSeconds;
        if ($fraction < self::MIN_FRACTION_TO_COMPARE) {
            return false; // Below one microsecond, the smallest positive remainder.
        }

        // The exact binary64 fraction is on the 2^-72 grid above that cutoff.
        // Two 36-bit blocks let each cross-product with microseconds fit in int64.
        $scaledFraction = $fraction * self::FRACTION_BLOCK_SCALE;
        $high = (int)$scaledFraction;
        $low = (int)(($scaledFraction - $high) * self::FRACTION_BLOCK_SCALE);
        $scaledRemainingUs = $remainingUs * self::FRACTION_BLOCK_SCALE - $high * TimeConstants::US_PER_SECOND;
        return $scaledRemainingUs <= 0 || ($scaledRemainingUs < TimeConstants::US_PER_SECOND
            && $low * TimeConstants::US_PER_SECOND >= $scaledRemainingUs * self::FRACTION_BLOCK_SCALE);
    }
}
