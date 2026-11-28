<?php

declare(strict_types=1);

namespace Hilos\Auth\Session\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/** I18n library → sessions library: refresh the sessions of these tabs. */
final class TabSessionsRestateSignalData extends BaseDTO implements SignalDataInterface
{
    public const string acceptKeys = 'acceptKeys';

    /**
     * @param list<string> $acceptKeys Tabs whose sessions need their state restated
     * @throws InvalidArgumentException When no tab is named
     */
    public function __construct(public readonly array $acceptKeys)
    {
        if ($acceptKeys === []) {
            throw new InvalidArgumentException('A tab sessions restate names at least one tab');
        }
    }

    /** @return array{acceptKeys: list<string>} Transport payload */
    public function toArray(): array
    {
        return [self::acceptKeys => $this->acceptKeys];
    }

    /**
     * @param array<string, mixed> $data Transport payload
     * @return static Restored restate request
     * @throws InvalidFormatException When the payload names no tab, or its tabs are not a list of strings
     * @throws InvalidArgumentException Declared by the constructor; an empty list is refused here first
     */
    public static function fromArray(array $data): static
    {
        $acceptKeys = self::optionalStringList($data, self::acceptKeys);
        if ($acceptKeys === null || $acceptKeys === []) {
            throw new InvalidFormatException('Payload carries no tabs to restate');
        }

        return new static($acceptKeys);
    }
}
