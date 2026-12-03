<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Browser;

use Demo\EcommerceShop\Database\EcommerceShopDbContext;
use Demo\EcommerceShop\Hilos;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Table\Mutation\TableMutationType;

/** Carries the worker's removed stock row to the browser processing the incoming delete. */
final class RemovedStockSubscriber implements SourceChangeSubscriberInterface
{
    /**
     * @param SourceChange $change Membership change published by a collection
     * @param SourceChangeProvenance $provenance Whether this worker applied another writer's change
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        if ($provenance === SourceChangeProvenance::AppliedRemote
            && $change->kind === SourceChange::KIND_DB
            && $change->sourceKey === EcommerceShopDbContext::productWarehouseStocks
            && $change->mutationType === TableMutationType::Delete
            && Hilos::$browser instanceof EcommerceShopBrowserContext
        ) {
            Hilos::$browser->rememberRemovedStock($change);
        }
    }
}
