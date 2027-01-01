<?php

declare(strict_types=1);

namespace Hilos\I18n\Exception;

use Hilos\HilosException;
use Hilos\I18n\Cldr\CldrFailureCode;
use Hilos\I18n\Cldr\CldrFailureKind;
use Hilos\I18n\Cldr\CldrPackage;
use Throwable;

/**
 * Failure raised while fetching or validating a Unicode CLDR JSON release.
 *
 * Diagnostic messages name the package, failure code, and verified counts or versions and never
 * quote raw upstream response bodies.
 */
class CldrReleaseException extends HilosException
{
    /**
     * @param CldrFailureKind $kind Broad failure category
     * @param CldrFailureCode $failureCode Specific failure reason
     * @param ?CldrPackage $package Package affected by the failure, or null when release-wide
     * @param string $message Diagnostic message without raw upstream response bodies
     * @param ?Throwable $previous Underlying exception for chaining
     */
    public function __construct(
        public readonly CldrFailureKind $kind,
        public readonly CldrFailureCode $failureCode,
        public readonly ?CldrPackage $package,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Creates a failure caused by upstream unavailability or transport interruption.
     *
     * @param CldrFailureCode $failureCode Specific unavailability code
     * @param ?CldrPackage $package Package affected by the failure, or null when release-wide
     * @param string $detail Safe diagnostic detail without raw upstream bodies
     * @param ?Throwable $previous Underlying exception for chaining
     * @return static Structured unavailability exception
     */
    public static function unavailable(
        CldrFailureCode $failureCode,
        ?CldrPackage $package,
        string $detail,
        ?Throwable $previous = null,
    ): static {
        return new static(
            CldrFailureKind::Unavailable,
            $failureCode,
            $package,
            self::formatMessage($failureCode, $package, $detail),
            $previous,
        );
    }

    /**
     * Creates a failure caused by invalid, mismatched, unsafe, or oversized release data.
     *
     * @param CldrFailureCode $failureCode Specific corruption or refusal code
     * @param ?CldrPackage $package Package affected by the failure, or null when release-wide
     * @param string $detail Safe diagnostic detail without raw upstream bodies
     * @param ?Throwable $previous Underlying exception for chaining
     * @return static Structured corruption exception
     */
    public static function corrupt(
        CldrFailureCode $failureCode,
        ?CldrPackage $package,
        string $detail,
        ?Throwable $previous = null,
    ): static {
        return new static(
            CldrFailureKind::Corrupt,
            $failureCode,
            $package,
            self::formatMessage($failureCode, $package, $detail),
            $previous,
        );
    }

    private static function formatMessage(
        CldrFailureCode $failureCode,
        ?CldrPackage $package,
        string $detail,
    ): string {
        if ($package === null) {
            return "CLDR release {$failureCode->value}: {$detail}";
        }

        return "CLDR release {$failureCode->value} ({$package->value}): {$detail}";
    }
}
