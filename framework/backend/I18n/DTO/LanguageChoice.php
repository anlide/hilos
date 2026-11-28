<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;

/**
 * A person's own language choice as it is stored: the language, and the region of it when one was chosen.
 *
 * The pair a tab's language is built from (HIL-2299) - a guest's from the browser session, a signed-in
 * person's from the account. It is carried as stored, so a language switched off since still reads as
 * the one that was chosen.
 */
final class LanguageChoice extends BaseDTO
{
    public const string languageId = 'languageId';
    public const string localeId = 'localeId';

    /**
     * @param int $languageId Primary id of the chosen language
     * @param ?int $localeId Primary id of the chosen locale; null when only the language was chosen
     */
    public function __construct(
        public readonly int $languageId,
        public readonly ?int $localeId,
    ) {
    }

    /**
     * @param array<string, mixed> $data Wire values
     * @return static Parsed choice
     * @throws InvalidFormatException When a key is absent or holds the wrong type
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireInt($data, self::languageId),
            self::requireNullableInt($data, self::localeId),
        );
    }

    /** @return array{languageId: int, localeId: ?int} Wire values */
    public function toArray(): array
    {
        return [
            self::languageId => $this->languageId,
            self::localeId => $this->localeId,
        ];
    }
}
