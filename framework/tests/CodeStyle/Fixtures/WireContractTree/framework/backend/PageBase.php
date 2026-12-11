<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend;

/**
 * Stands in for the production page base: the class every page of the toy tree reaches. Its PAGE
 * is empty, as production's is, so a page naming none of its own inherits a name the wire never carries.
 */
abstract class PageBase
{
    public const string PAGE = '';

    public const array ACTIONS = [];

    public const array BROWSER = [];
}
