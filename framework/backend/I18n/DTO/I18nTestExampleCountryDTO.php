<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\I18n\I18nTestCommandConstants;

/** One country row of the i18n example install request: the country fixture and whether the install creates it. */
final class I18nTestExampleCountryDTO extends BaseDTO
{
    /**
     * @param bool $own Whether the country is the installation's own, which the install creates
     * @param I18nTestCountryCreateDTO $country The country as test:i18n:country:create reads it
     */
    public function __construct(
        public readonly bool $own,
        public readonly I18nTestCountryCreateDTO $country,
    ) {
    }

    /**
     * @param array<string, mixed> $data One country row of the install payload
     * @return static Typed country row
     * @throws InvalidFormatException When a field is absent or has the wrong type
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireBool($data, I18nTestCommandConstants::FIELD_OWN),
            I18nTestCountryCreateDTO::fromArray($data),
        );
    }

    /** @return array<string, mixed> One country row of the install payload */
    public function toArray(): array
    {
        return [I18nTestCommandConstants::FIELD_OWN => $this->own] + $this->country->toArray();
    }
}
