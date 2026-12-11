<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\demo\alpha\backend;

use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\BrowserKey;
use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\PageBase;

/**
 * A demo's own page and action: both contracts live in the demo's home, proven by the demo's tests.
 */
final class AlphaBoardPage extends PageBase
{
    public const string PAGE = 'alpha_board';

    public const array ACTIONS = [AlphaNames::POST => self::class];

    public const array BROWSER = [
        BrowserKey::SIGNAL => 'subscription_page_alpha_board',
        BrowserKey::PARAMS => [],
    ];
}
