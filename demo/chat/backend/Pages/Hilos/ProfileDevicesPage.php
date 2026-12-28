<?php

declare(strict_types=1);

namespace Demo\Chat\Pages\Hilos;

use Demo\Chat\Agents\Hilos\UserAgent;
use Demo\Chat\Agents\Hilos\UsersLibraryAgent;
use Hilos\Pages\AbstractHilosProfileDevicesPage;

/**
 * Chat binding of the framework current-user push devices page.
 *
 * Served by the person's own agent, which takes the devices and the notification channels from its
 * memory; a guest is refused at the users library (HIL-2706).
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfileDevicesPage extends AbstractHilosProfileDevicesPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;
}
