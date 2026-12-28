<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Agents\Hilos;

use Hilos\Constants\HilosAgentType;
use Hilos\Notification\Library\AbstractNotificationsLibraryAgent;

/**
 * The site's notifications library - a name and nothing else.
 *
 * The one writer of the site's notifications. Notifications have no project half, so the class asks
 * the site for no seam: the framework owns the whole behavior
 * ({@see AbstractNotificationsLibraryAgent}).
 *
 * Registered under {@see HilosAgentType::HILOS_NOTIFICATIONS_LIBRARY} by the site's own topology.
 */
final class NotificationsLibraryAgent extends AbstractNotificationsLibraryAgent
{
}
