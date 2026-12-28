<?php

declare(strict_types=1);

namespace Demo\RobloxGameServer\Pages\Hilos;

use Demo\RobloxGameServer\Agents\Hilos\UserAgent;
use Demo\RobloxGameServer\Agents\Hilos\UsersLibraryAgent;
use Hilos\Pages\AbstractHilosProfileDataPage;

/**
 * Roblox Game Server binding of the framework current-user personal-data page.
 *
 * Served by the person's own agent, which takes the common profile sections from its memory and
 * reads the person's export state; a guest is refused at the users library.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfileDataPage extends AbstractHilosProfileDataPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;
}
