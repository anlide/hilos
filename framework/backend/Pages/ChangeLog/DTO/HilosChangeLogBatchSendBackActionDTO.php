<?php

declare(strict_types=1);

namespace Hilos\Pages\ChangeLog\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;

/** Request that a returned UTC receipt month be sent back to the journal archive. */
final class HilosChangeLogBatchSendBackActionDTO extends ActionPayloadDTO
{
    public const string month = 'month';

    public const array SECRET_FIELDS = [];

    /**
     * @param string $month Requested UTC receipt month in YYYY-MM form
     * @throws InvalidFormatException When the key is not a valid month
     */
    public function __construct(public readonly string $month)
    {
        ChangeLogMonth::fromString($month);
    }

    /** @return string Action name constant */
    public function getAction(): string
    {
        return HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK;
    }

    /**
     * @param array<string, mixed> $data Raw payload with or without a data wrapper
     * @return static Parsed month request
     * @throws InvalidFormatException When the payload has no valid YYYY-MM month
     */
    public static function fromArray(array $data): static
    {
        $inner = $data[SignalPayloadConstants::FIELD_DATA] ?? $data;
        if (!is_array($inner)) {
            $inner = [];
        }

        return new static(month: self::requireString($inner, self::month));
    }

    /** @return array{month: string} Wire form */
    public function toArray(): array
    {
        return [self::month => $this->month];
    }
}
