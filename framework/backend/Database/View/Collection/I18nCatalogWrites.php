<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Hilos\Database\Actions\Collection\I18nCatalogWritesActions;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Collection\I18nCatalogWrites as ObjectI18nCatalogWrites;
use Hilos\Database\View\Item\I18nCatalogWrite;

/**
 * Catalog history write evidence keyed by the row's primary id.
 *
 * @extends DbCollection<I18nCatalogWrite, ObjectI18nCatalogWrites>
 * @property-read I18nCatalogWritesActions $actions
 * @method ObjectI18nCatalogWrites|null getObjectCollection()
 * @method I18nCatalogWrite|null first()
 * @method I18nCatalogWrite|null last()
 * @method I18nCatalogWrite offsetGet(mixed $offset)
 */
class I18nCatalogWrites extends DbCollection
{
    public const string DB_ITEM_CLASS = I18nCatalogWrite::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectI18nCatalogWrites::class;

    /**
     * @internal Holder of the history protocol as seen outside the writer's transaction.
     * @return ?string Current holder or null before the first claim
     * @throws DatabaseException When fresh evidence cannot be read
     */
    public function currentHolder(): ?string
    {
        return $this->objectCollection->currentHolder();
    }
}
