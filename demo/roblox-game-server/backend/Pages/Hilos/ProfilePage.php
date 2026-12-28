<?php

declare(strict_types=1);

namespace Demo\RobloxGameServer\Pages\Hilos;

use Demo\RobloxGameServer\Agents\Hilos\UserAgent;
use Demo\RobloxGameServer\Agents\Hilos\UsersLibraryAgent;
use Hilos\Pages\AbstractHilosProfilePage;

/**
 * Roblox Game Server binding of the framework current-user profile page.
 *
 * Served by the person's own agent, which answers the account deletion state from its memory;
 * a guest is refused at the users library.
 * Account writes remain on the users library; the profile is a reading surface.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfilePage extends AbstractHilosProfilePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;
}
