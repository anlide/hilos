<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos;

use Demo\HilosWebsite\Agents\Hilos\UserAgent;
use Demo\HilosWebsite\Agents\Hilos\UsersLibraryAgent;
use Hilos\Pages\AbstractHilosProfileSignInPage;

/**
 * Hilos Website binding of the framework current-user sign-in methods page.
 *
 * Served by the person's own agent; a guest is refused at the users library.
 *
 * Registration is closed, so an account made by admin:create gets its password here. The site
 * links no OAuth provider, so the framework's default wiring stays: a link start is refused.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfileSignInPage extends AbstractHilosProfileSignInPage
{
}
