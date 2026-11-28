<?php

declare(strict_types=1);

namespace Hilos\Auth\Session\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;

/**
 * A guest's language and region choice for this browser (HIL-2299).
 *
 * Carries the pair only: whose session it is, the sessions library takes from the tab's own
 * session, and the availability of the pair is checked where it is written.
 */
final class GuestLanguageChoiceActionDTO extends ActionPayloadDTO
{
    public const string languageId = 'languageId';
    public const string localeId = 'localeId';

    public const array SECRET_FIELDS = [];

    /**
     * @param int $languageId Chosen language ID
     * @param ?int $localeId Chosen regional dialect ID, or null when only the language is chosen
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

    /** @return string Browser action name */
    public function getAction(): string
    {
        return HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE;
    }

    /**
     * @param array<string, mixed> $data Browser payload; the session is resolved on the server
     * @return static Guest language choice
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
