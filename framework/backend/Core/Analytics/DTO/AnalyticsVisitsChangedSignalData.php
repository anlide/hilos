<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Analytics\AnalyticsVisitInputBatch;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/** Wake the visits writer after a journal commit. The publisher reads its own cutoff on PRIMARY. */
final class AnalyticsVisitsChangedSignalData extends BaseDTO implements SignalDataInterface
{
    public const string inputId = 'inputId';

    /**
     * @param int $inputId Last work mark added by the file
     * @throws InvalidFormatException When the id cannot name work
     */
    public function __construct(public readonly int $inputId)
    {
        if ($inputId <= AnalyticsVisitInputBatch::GUARD_ID) {
            throw new InvalidFormatException('Visit input id must follow the guard');
        }
    }

    /** @return array<string, int> Committed mark on the wire */
    public function toArray(): array
    {
        return [self::inputId => $this->inputId];
    }

    /**
     * @param array<string, mixed> $data Notice from the journal writer
     * @return static Restored notice
     * @throws InvalidFormatException When the id is missing, mistyped or cannot name work
     */
    public static function fromArray(array $data): static
    {
        return new static(self::requireInt($data, self::inputId));
    }
}
