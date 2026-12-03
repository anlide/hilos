<?php

declare(strict_types=1);

namespace Hilos\Pages\ChangeLog\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;

/** Payload for the change log overview's retention term write. */
final class HilosChangeLogRetentionSetActionDTO extends ActionPayloadDTO
{
    /** Payload key: the retention term in months, zero keeping the journal forever. */
    public const string retentionMonths = 'retentionMonths';

    public const array SECRET_FIELDS = [];

    /**
     * @param int $retentionMonths Retention term in months, judged by the settings catalog
     */
    public function __construct(public readonly int $retentionMonths)
    {
    }

    /**
     * @return string Action name constant
     */
    public function getAction(): string
    {
        return HilosSignalConstants::HILOS_CHANGE_LOG_RETENTION_SET;
    }

    /**
     * @param array<string, mixed> $data Raw payload (may contain a FIELD_DATA wrapper)
     * @return static Parsed payload
     * @throws InvalidFormatException When retentionMonths is absent or not an integer
     */
    public static function fromArray(array $data): static
    {
        $inner = $data[SignalPayloadConstants::FIELD_DATA] ?? $data;
        if (!is_array($inner)) {
            $inner = [];
        }

        return new static(retentionMonths: self::requireInt($inner, self::retentionMonths));
    }

    /**
     * @return array{retentionMonths: int} Wire form
     */
    public function toArray(): array
    {
        return [self::retentionMonths => $this->retentionMonths];
    }
}
