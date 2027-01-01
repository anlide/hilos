<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Database\Actions\Item\I18nCatalogWriteActions;
use Hilos\Database\Object\Item\I18nCatalogWrite as ObjectI18nCatalogWrite;
use Hilos\HilosException;

/**
 * @extends DbItem<ObjectI18nCatalogWrite>
 * @method __construct(ObjectI18nCatalogWrite $object)
 * @property-read I18nCatalogWriteActions $actions
 * @property-read int $id
 * @property-read string $operationId
 * @property-read string $kind
 * @property-read ?int $historyId
 * @property-read ?string $holderId
 */
class I18nCatalogWrite extends DbItem
{
    /**
     * @param string $name Stored field or actions name
     * @return mixed Field value or inherited item member
     * @throws HilosException When the property cannot be read
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            ObjectI18nCatalogWrite::id => $this->_object->id,
            ObjectI18nCatalogWrite::operationId => $this->_object->operationId,
            ObjectI18nCatalogWrite::kind => $this->_object->kind,
            ObjectI18nCatalogWrite::historyId => $this->_object->historyId,
            ObjectI18nCatalogWrite::holderId => $this->_object->holderId,
            default => parent::__get($name),
        };
    }
}
