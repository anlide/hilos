<?php

namespace Shop;

use Shop\Catalog\Storefront as ActiveCatalog;

abstract class CatalogFacade extends \Hilos\Hilos
{
    protected const string PAGE_CATALOG = ActiveCatalog::class;
}
