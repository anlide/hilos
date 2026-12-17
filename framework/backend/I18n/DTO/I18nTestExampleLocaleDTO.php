<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\I18n\I18nTestCommandConstants;

/** One locale row of the i18n example install request, addressed by its code. */
final class I18nTestExampleLocaleDTO extends BaseDTO
{
    /**
     * @param string $code Locale code: a language code or a language-COUNTRY pair
     * @param bool $enabled Whether the install switches the locale on
     * @param bool $manual Whether the install creates the locale as test:i18n:locale:create does
     * @param bool $reserved Whether the install clears the address first, as test:i18n:locale:clear does
     */
    public function __construct(
        public readonly string $code,
        public readonly bool $enabled,
        public readonly bool $manual,
        public readonly bool $reserved,
    ) {
    }

    /**
     * @param array<string, mixed> $data One locale row of the install payload
     * @return static Typed locale row with the row's optional defaults
     * @throws InvalidFormatException When a field is absent or has the wrong type
     */
    public static function fromArray(array $data): static
    {
        $data += [
            I18nTestCommandConstants::FIELD_MANUAL => false,
            I18nTestCommandConstants::FIELD_RESERVED => false,
        ];

        return new static(
            self::requireString($data, I18nTestCommandConstants::FIELD_CODE),
            self::requireBool($data, I18nTestCommandConstants::FIELD_ENABLED),
            self::requireBool($data, I18nTestCommandConstants::FIELD_MANUAL),
            self::requireBool($data, I18nTestCommandConstants::FIELD_RESERVED),
        );
    }

    /** @return array<string, mixed> One locale row of the install payload */
    public function toArray(): array
    {
        return [
            I18nTestCommandConstants::FIELD_CODE => $this->code,
            I18nTestCommandConstants::FIELD_ENABLED => $this->enabled,
            I18nTestCommandConstants::FIELD_MANUAL => $this->manual,
            I18nTestCommandConstants::FIELD_RESERVED => $this->reserved,
        ];
    }
}
