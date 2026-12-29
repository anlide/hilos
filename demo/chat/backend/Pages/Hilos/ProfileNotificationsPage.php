<?php

declare(strict_types=1);

namespace Demo\Chat\Pages\Hilos;

use Demo\Chat\Agents\Hilos\UserAgent;
use Demo\Chat\Agents\Hilos\UsersLibraryAgent;
use Hilos\Pages\AbstractHilosProfileNotificationsPage;

/**
 * Chat binding of the framework current-user notification channels page.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfileNotificationsPage extends AbstractHilosProfileNotificationsPage
{
}
