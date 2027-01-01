<?php

declare(strict_types=1);

namespace Hilos\I18n;

use Hilos\Database\Object\Item\CountryName;

/**
 * Written country names laid out by language and locale. Holds the one rule by which a reader gets a name,
 * so names read once can answer many readers.
 */
final class CountryNameVariants
{
    /** @var array<int, array<int, string>> Base texts by writing language, then by country */
    private array $bases = [];

    /** @var array<int, array<int, array<int, string>>> Override texts by writing language, locale, then country */
    private array $overrides = [];

    /**
     * @param CountryName $name Base or override row, its text possibly empty
     */
    public function add(CountryName $name): void
    {
        if ($name->localeId === null) {
            $this->bases[$name->languageId][$name->countryId] = $name->name;
        } else {
            $this->overrides[$name->languageId][$name->localeId][$name->countryId] = $name->name;
        }
    }

    /**
     * An exact override takes precedence over the base, even when its text is empty.
     * Countries whose selected text is empty or missing are omitted.
     *
     * @param int $languageId Writing language primary id
     * @param ?int $variantLocaleId Reader's regional locale primary id, or null for base names
     * @return array<int, string> Selected names indexed by country primary id
     */
    public function select(int $languageId, ?int $variantLocaleId): array
    {
        $overrides = $variantLocaleId === null ? [] : $this->overrides[$languageId][$variantLocaleId] ?? [];

        return array_filter($overrides + ($this->bases[$languageId] ?? []), static fn (string $name): bool => $name !== '');
    }
}
