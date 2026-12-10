<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Generator;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Runtime\Row\RtRowComparison;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\Snapshot\RtWork;
use LogicException;

/** The original watchdog fingerprint's two fields, retained without reading the operation. */
final readonly class ProtectedModeWatchdogFreeze
{
    /** Fallback used by the watchdog for a row without an operation name. */
    public const string UNNAMED_OPERATION = '(unnamed)';

    /**
     * @param ?RtRowValues $operation Immutable installed operation
     * @param int $startedAt Original start in milliseconds, with the watchdog's zero fallback
     */
    public function __construct(public ?RtRowValues $operation, private int $startedAt)
    {
    }

    /**
     * @param ?self $other Previously observed freeze
     * @return bool Whether both fingerprints share the same source
     */
    public function sharesSource(?self $other): bool
    {
        return $other !== null && $this->startedAt === $other->startedAt
            && $this->operation?->rootIdentity() === $other->operation?->rootIdentity();
    }

    /**
     * @param ?self $other A remembered observation or scoped fact
     * @return Generator<int, RtWork, int, bool> Exact equality with the old fingerprint semantics
     * @throws InvalidFormatException When stored operation pages are malformed
     * @throws LogicException When the retained row lease has closed
     */
    public function matches(?self $other): Generator
    {
        if ($other === null || $this->startedAt !== $other->startedAt) {
            return false;
        }
        if ($this->sharesSource($other)) {
            return true;
        }
        if ($this->operation === null || $other->operation === null) {
            return yield from ($this->operation ?? $other->operation)->reader()->equals(self::UNNAMED_OPERATION);
        }

        return yield from RtRowComparison::equal($this->operation->reader(), $other->operation->reader());
    }
}
