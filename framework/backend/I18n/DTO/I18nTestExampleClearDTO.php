<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\I18n\I18nTestCommandConstants;

/** Typed command-channel request to clear the i18n example by the codes its install replied. */
final class I18nTestExampleClearDTO extends BaseDTO
{
    /**
     * @param list<string> $languages Language codes
     * @param list<string> $countries Country codes
     * @param list<string> $locales Locale codes
     */
    public function __construct(
        public readonly array $languages,
        public readonly array $countries,
        public readonly array $locales,
    ) {
    }

    /**
     * @param array<string, mixed> $data Command payload
     * @return static Typed clear request
     * @throws InvalidFormatException When a list is absent or holds anything but strings
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireCodes($data, I18nTestCommandConstants::FIELD_LANGUAGES),
            self::requireCodes($data, I18nTestCommandConstants::FIELD_COUNTRIES),
            self::requireCodes($data, I18nTestCommandConstants::FIELD_LOCALES),
        );
    }

    /** @return array<string, mixed> Command payload, which is also the reply */
    public function toArray(): array
    {
        return [
            I18nTestCommandConstants::FIELD_LANGUAGES => $this->languages,
            I18nTestCommandConstants::FIELD_COUNTRIES => $this->countries,
            I18nTestCommandConstants::FIELD_LOCALES => $this->locales,
        ];
    }

    /**
     * @param array<string, mixed> $data Command payload
     * @param string $key Payload key holding the list
     * @return list<string> Codes stored under the key
     * @throws InvalidFormatException When the key is absent or holds anything but a list of strings
     */
    private static function requireCodes(array $data, string $key): array
    {
        $codes = self::requireArray($data, $key);
        if (!array_is_list($codes)) {
            throw new InvalidFormatException('Payload carries no list of codes under key ' . $key);
        }
        foreach ($codes as $code) {
            if (!is_string($code)) {
                throw new InvalidFormatException('Payload carries no list of codes under key ' . $key);
            }
        }

        return $codes;
    }
}
