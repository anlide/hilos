<?php

declare(strict_types=1);

namespace Hilos\Auth\Library\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\I18n\DTO\AbstractLanguageChoiceActionDTO;

/** The person's explicit language and region choice; the owner validates the availability. */
final class LanguageChoiceActionDTO extends AbstractLanguageChoiceActionDTO
{
    public const array SECRET_FIELDS = [];

    /** @return string Browser action name */
    public function getAction(): string
    {
        return HilosSignalConstants::HILOS_LANGUAGE_CHOICE;
    }
}
