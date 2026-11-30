<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;

/** Wire pair shared by the account and guest language-choice actions. */
abstract class AbstractLanguageChoiceActionDTO extends ActionPayloadDTO
{
    public const string languageId = 'languageId';
    public const string localeId = 'localeId';

    /**
     * @param int $languageId Chosen language ID
     * @param ?int $localeId Chosen regional dialect ID, or null
     * @throws InvalidFormatException When languageId or localeId is not positive
     */
    public function __construct(
        public readonly int $languageId,
        public readonly ?int $localeId,
    ) {
        if ($languageId <= 0) {
            throw new InvalidFormatException('Language id must be positive');
        }
        if ($localeId !== null && $localeId <= 0) {
            throw new InvalidFormatException('Locale id must be positive');
        }
    }

    /**
     * @param array<string, mixed> $data Browser payload; identity is resolved on the server
     * @return static Explicit language choice
     * @throws InvalidFormatException When fields are missing or malformed
     */
    public static function fromArray(array $data): static
    {
        $languageId = self::requireInt($data, self::languageId);
        $localeId = self::requireNullableInt($data, self::localeId);

        return new static($languageId, $localeId);
    }

    /** @return array{languageId: int, localeId: ?int} Transport payload */
    public function toArray(): array
    {
        return [
            self::languageId => $this->languageId,
            self::localeId => $this->localeId,
        ];
    }
}
