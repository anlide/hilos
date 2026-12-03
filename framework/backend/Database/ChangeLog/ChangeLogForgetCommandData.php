<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/** Request to forget one change log month, with the keys shared by the owner and CLI. */
final class ChangeLogForgetCommandData extends BaseDTO implements SignalDataInterface
{
    /** UTC month requested and echoed in the reply. */
    public const string month = 'month';

    /** Number of live journal entries removed. */
    public const string entries = 'entries';

    /** Number of archive files removed. */
    public const string files = 'files';

    /** Whether a batch row was removed. */
    public const string batch = 'batch';

    /** @param string $month Raw month argument, parsed by the archive owner */
    public function __construct(public readonly string $month)
    {
    }

    /** @return array{month: string} Command payload */
    public function toArray(): array
    {
        return [self::month => $this->month];
    }

    /**
     * @param array<string, mixed> $data Command payload
     * @return static Request with the raw month argument
     * @throws InvalidFormatException When the month field is absent or not a string
     */
    public static function fromArray(array $data): static
    {
        return new static(self::requireString($data, self::month));
    }
}
