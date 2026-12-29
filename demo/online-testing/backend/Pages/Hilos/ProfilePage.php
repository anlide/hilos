<?php

declare(strict_types=1);

namespace Demo\OnlineTesting\Pages\Hilos;

use Demo\OnlineTesting\Agents\Hilos\UserAgent;
use Demo\OnlineTesting\Agents\Hilos\UsersLibraryAgent;
use Hilos\Pages\AbstractHilosProfilePage;

/**
 * Online Testing binding of the framework current-user profile page.
 *
 * Served by the person's own agent, which answers the account deletion state from its memory;
 * a guest is refused at the users library.
 * Account writes remain on the users library; the profile is a reading surface.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfilePage extends AbstractHilosProfilePage
{
}
