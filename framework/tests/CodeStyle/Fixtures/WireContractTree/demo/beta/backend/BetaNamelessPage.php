<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\demo\beta\backend;

use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\BrowserKey;
use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\PageBase;

/**
 * Answers a subscription and names no PAGE of its own: the base's empty one is no name on the wire.
 */
final class BetaNamelessPage extends PageBase
{
    public const array BROWSER = [BrowserKey::SIGNAL => 'subscription_page_beta_nameless'];
}
