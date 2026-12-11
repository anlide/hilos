<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\demo\beta\backend;

use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\BrowserKey;
use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\PageBase;
use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\WireNames;

/**
 * Takes its ACTIONS and its BROWSER from other constants: neither is an array literal the guard reads.
 */
final class BetaBorrowedPage extends PageBase
{
    public const string PAGE = 'beta_borrowed';

    public const array ACTIONS = self::BORROWED_ACTIONS;

    public const array BROWSER = self::BORROWED_BROWSER;

    private const array BORROWED_ACTIONS = [WireNames::COVERED => self::class];

    private const array BORROWED_BROWSER = [BrowserKey::SIGNAL => 'subscription_page_beta_borrowed'];
}
