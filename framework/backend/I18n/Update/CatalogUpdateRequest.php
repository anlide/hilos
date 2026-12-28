<?php

declare(strict_types=1);

namespace Hilos\I18n\Update;

use Hilos\Core\Exception\ValidationException;

/**
 * What one update of the language and country catalogs is asked to cover.
 *
 * The three groups are independent: a partial choice is kept exactly as made and never widened.
 * The constructor is closed, so a scheduled request with a partial choice cannot be built.
 */
final readonly class CatalogUpdateRequest
{
    /**
     * @param CatalogUpdateTrigger $trigger What asked for the update
     * @param bool $names Whether the names group is chosen
     * @param bool $countries Whether the countries group is chosen, currencies included
     * @param bool $flags Whether the flags group is chosen
     */
    private function __construct(
        public CatalogUpdateTrigger $trigger,
        public bool $names,
        public bool $countries,
        public bool $flags,
    ) {
    }

    /**
     * SCAFFOLD: no production caller yet — the update commands ask through it (HIL-2963).
     *
     * @param bool $names Whether to update the names
     * @param bool $countries Whether to update the countries with their currencies
     * @param bool $flags Whether to update the flags
     * @return self Request of a person, covering every group unless told otherwise
     * @throws ValidationException When no group is chosen
     */
    public static function manual(bool $names = true, bool $countries = true, bool $flags = true): self
    {
        if (!$names && !$countries && !$flags) {
            throw new ValidationException('Choose at least one group to update: names, countries with currencies, or flags.');
        }

        return new self(CatalogUpdateTrigger::Manual, $names, $countries, $flags);
    }

    /**
     * SCAFFOLD: no production caller yet — the schedule asks through it (HIL-2967).
     *
     * @return self Request of the schedule, always covering every group
     */
    public static function scheduled(): self
    {
        return new self(CatalogUpdateTrigger::Scheduled, names: true, countries: true, flags: true);
    }
}
