<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\I18n\I18nTestCommandConstants;

/**
 * Typed command-channel request to install the whole i18n example: its languages, countries and
 * locales in the order the install writes them. The sender keeps the example's composition; the
 * library has no copy of it.
 */
final class I18nTestExampleInstallDTO extends BaseDTO
{
    /**
     * @param list<I18nTestLanguageCreateDTO> $languages Languages to create
     * @param list<I18nTestExampleCountryDTO> $countries Countries of the example; only own ones are created
     * @param list<I18nTestExampleLocaleDTO> $locales Locales to create, clear or switch on
     */
    public function __construct(
        public readonly array $languages,
        public readonly array $countries,
        public readonly array $locales,
    ) {
    }

    /**
     * Reads every row before the library writes anything, so a malformed row refuses the whole install.
     *
     * @param array<string, mixed> $data Command payload
     * @return static Typed install request
     * @throws InvalidFormatException When a list or a field of its rows is absent or has the wrong type
     */
    public static function fromArray(array $data): static
    {
        return new static(
            array_map(I18nTestLanguageCreateDTO::fromArray(...), self::requireRows($data, I18nTestCommandConstants::FIELD_LANGUAGES)),
            array_map(I18nTestExampleCountryDTO::fromArray(...), self::requireRows($data, I18nTestCommandConstants::FIELD_COUNTRIES)),
            array_map(I18nTestExampleLocaleDTO::fromArray(...), self::requireRows($data, I18nTestCommandConstants::FIELD_LOCALES)),
        );
    }

    /** @return array<string, mixed> Command payload */
    public function toArray(): array
    {
        return [
            I18nTestCommandConstants::FIELD_LANGUAGES => array_map(
                static fn (I18nTestLanguageCreateDTO $language): array => $language->toArray(),
                $this->languages,
            ),
            I18nTestCommandConstants::FIELD_COUNTRIES => array_map(
                static fn (I18nTestExampleCountryDTO $country): array => $country->toArray(),
                $this->countries,
            ),
            I18nTestCommandConstants::FIELD_LOCALES => array_map(
                static fn (I18nTestExampleLocaleDTO $locale): array => $locale->toArray(),
                $this->locales,
            ),
        ];
    }

    /**
     * @param array<string, mixed> $data Command payload
     * @param string $key Payload key holding the list
     * @return list<array<string, mixed>> Rows stored under the key
     * @throws InvalidFormatException When the key is absent or holds anything but a list of rows
     */
    private static function requireRows(array $data, string $key): array
    {
        $rows = self::requireArray($data, $key);
        if (!array_is_list($rows)) {
            throw new InvalidFormatException('Payload carries no list of rows under key ' . $key);
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidFormatException('Payload carries no list of rows under key ' . $key);
            }
        }

        return $rows;
    }
}
