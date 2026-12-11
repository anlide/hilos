<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\demo\beta\backend;

use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\PageBase;

/**
 * Keys its BROWSER by a bare string: the guard cannot tell whether the page answers a subscription.
 */
final class BetaRawKeyPage extends PageBase
{
    public const string PAGE = 'beta_raw_key';

    public const array BROWSER = ['signal' => 'subscription_page_beta_raw_key'];
}
