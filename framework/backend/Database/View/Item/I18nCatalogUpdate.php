<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Database\Actions\Item\I18nCatalogUpdateActions;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\View\Collection\ActionsClassException;
use Hilos\Database\Exception\View\Item\PropertyNotFoundException;
use Hilos\Database\Object\Item\I18nCatalogUpdate as ObjectI18nCatalogUpdate;
use Hilos\HilosException;
use Hilos\I18n\Update\CatalogUpdateKind;
use Hilos\I18n\Update\CatalogUpdateOutcome;
use Hilos\I18n\Update\CatalogUpdateTrigger;
use ValueError;

/**
 * Read-facing history row for an external attempt or a built-in catalog event.
 *
 * @extends DbItem<ObjectI18nCatalogUpdate>
 * @method __construct(ObjectI18nCatalogUpdate $object)
 * @property-read I18nCatalogUpdateActions $actions
 * @property-read ?int $id
 * @property-read CatalogUpdateKind $kind
 * @property-read ?string $runId
 * @property-read ?CatalogUpdateTrigger $trigger
 * @property-read ?bool $names
 * @property-read ?bool $countries
 * @property-read ?bool $flags
 * @property-read ?string $cldrVersion
 * @property-read ?string $flagIconsVersion
 * @property-read ?string $catalogFingerprint
 * @property-read int $startedAt
 * @property-read ?int $finishedAt
 * @property-read ?CatalogUpdateOutcome $outcome
 * @property-read ?int $exitCode
 */
class I18nCatalogUpdate extends DbItem
{
    /**
     * @param string $name Stored field or actions name
     * @return mixed Field value or inherited item member
     * @throws DatabaseException When a stored enum is unknown or the history snapshot cannot be refreshed
     * @throws PropertyNotFoundException When the property is unknown
     * @throws ActionsClassException When item actions are unavailable
     * @throws HilosException When the inherited reader refuses the property
     */
    public function __get(string $name): mixed
    {
        try {
            return match ($name) {
                ObjectI18nCatalogUpdate::id => $this->_object->id,
                ObjectI18nCatalogUpdate::kind => CatalogUpdateKind::from($this->_object->kind),
                ObjectI18nCatalogUpdate::runId => $this->_object->runId,
                ObjectI18nCatalogUpdate::trigger => $this->_object->trigger === null
                    ? null
                    : CatalogUpdateTrigger::from($this->_object->trigger),
                ObjectI18nCatalogUpdate::names => $this->_object->names,
                ObjectI18nCatalogUpdate::countries => $this->_object->countries,
                ObjectI18nCatalogUpdate::flags => $this->_object->flags,
                ObjectI18nCatalogUpdate::cldrVersion => $this->_object->cldrVersion,
                ObjectI18nCatalogUpdate::flagIconsVersion => $this->_object->flagIconsVersion,
                ObjectI18nCatalogUpdate::catalogFingerprint => $this->_object->catalogFingerprint,
                ObjectI18nCatalogUpdate::startedAt => $this->_object->startedAt,
                ObjectI18nCatalogUpdate::finishedAt => $this->_object->finishedAt,
                ObjectI18nCatalogUpdate::outcome => $this->_object->outcome === null
                    ? null
                    : CatalogUpdateOutcome::from($this->_object->outcome),
                ObjectI18nCatalogUpdate::exitCode => $this->_object->exitCode,
                default => parent::__get($name),
            };
        } catch (ValueError $exception) {
            throw new DatabaseException("Invalid stored catalog update field [{$name}]", previous: $exception);
        }
    }
}
