<?php

declare(strict_types=1);

namespace Hilos\Pages\Security;

use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\PageReach;

/**
 * AbstractHilosSecurityOAuthPage - the OAuth sign-in providers list (HIL-286).
 *
 * Carries every provider the project declares and the one return address they all redirect
 * back to. The page owns no action: the address is derived from HILOS_ORIGINS, and the
 * providers' own fields are written on the provider page.
 */
abstract class AbstractHilosSecurityOAuthPage extends AbstractHilosPage
{
    public const string PAGE = HilosPageConstants::HILOS_SECURITY_OAUTH;

    public const PageReach REACH = PageReach::ROUTE;

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_SECURITY_OAUTH,
    ];
}
