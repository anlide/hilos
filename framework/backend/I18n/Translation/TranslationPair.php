<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;

/** Language and text variant that decide which texts a reader gets, without the tab they were decided for. */
final class TranslationPair extends BaseDTO
{
    public const string languageId = 'languageId';
    public const string variantLocaleId = 'variantLocaleId';

    /**
     * @param ?int $languageId Language primary id, or null for a reader without one
     * @param ?int $variantLocaleId Regional locale of that language, or null for base texts
     * @throws InvalidFormatException When a variant comes without its language
     */
    public function __construct(
        public readonly ?int $languageId,
        public readonly ?int $variantLocaleId,
    ) {
        if ($languageId === null && $variantLocaleId !== null) {
            throw new InvalidFormatException('A text variant requires its language');
        }
    }

    /** @return array<string, ?int> Both fields, including explicit nulls */
    public function toArray(): array
    {
        return [
            self::languageId => $this->languageId,
            self::variantLocaleId => $this->variantLocaleId,
        ];
    }

    /**
     * @param array<string, mixed> $data Internal payload
     * @return static Restored pair
     * @throws InvalidFormatException When a field is missing, mistyped or a variant comes without its language
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireNullableInt($data, self::languageId),
            self::requireNullableInt($data, self::variantLocaleId),
        );
    }
}
