<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\demo\beta\backend;

use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\BrowserKey;
use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\PageBase;
use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\WireNames;

/**
 * Answers a subscription under a PAGE that never reaches a literal: the reply's name cannot be read.
 */
final class BetaJoinedPage extends PageBase
{
    public const string PAGE = WireNames::JOINED;

    public const array BROWSER = [BrowserKey::SIGNAL => 'subscription_page_beta_joined'];
}
