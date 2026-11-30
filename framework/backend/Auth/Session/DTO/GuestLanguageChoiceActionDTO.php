<?php

declare(strict_types=1);

namespace Hilos\Auth\Session\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\I18n\DTO\AbstractLanguageChoiceActionDTO;

/**
 * A guest's language and region choice for this browser (HIL-2299).
 *
 * Carries the pair only: whose session it is, the sessions library takes from the tab's own
 * session, and the availability of the pair is checked where it is written.
 */
final class GuestLanguageChoiceActionDTO extends AbstractLanguageChoiceActionDTO
{
    public const array SECRET_FIELDS = [];

    /** @return string Browser action name */
    public function getAction(): string
    {
        return HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE;
    }
}
