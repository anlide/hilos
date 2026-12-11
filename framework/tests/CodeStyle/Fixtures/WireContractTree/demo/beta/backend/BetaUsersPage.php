<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\demo\beta\backend;

use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\BrowserKey;
use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\UsersPage;

/**
 * Subscribes to a page the framework names: the reply is the framework's contract, not this demo's.
 */
final class BetaUsersPage extends UsersPage
{
    public const array BROWSER = [BrowserKey::SIGNAL => 'subscription_page_users'];
}
