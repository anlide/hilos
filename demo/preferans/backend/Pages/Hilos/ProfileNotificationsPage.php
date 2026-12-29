<?php

declare(strict_types=1);

namespace Demo\Preferans\Pages\Hilos;

use Demo\Preferans\Agents\Hilos\UserAgent;
use Demo\Preferans\Agents\Hilos\UsersLibraryAgent;
use Hilos\Pages\AbstractHilosProfileNotificationsPage;

/**
 * Preferans binding of the framework current-user notification channels page.
 *
 * Served by the person's own agent, which takes the channel preferences and addresses from its
 * memory; a guest is refused at the users library.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfileNotificationsPage extends AbstractHilosProfileNotificationsPage
{
}
