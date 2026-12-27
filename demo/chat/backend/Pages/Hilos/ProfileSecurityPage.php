<?php

declare(strict_types=1);

namespace Demo\Chat\Pages\Hilos;

use Demo\Chat\Agents\Hilos\UserAgent;
use Demo\Chat\Agents\Hilos\UsersLibraryAgent;
use Hilos\Pages\AbstractHilosProfileSecurityPage;

/**
 * Chat demo binding of the framework's profile security page - the second factor (HIL-494).
 *
 * Served by the person's own agent, which takes the second-factor snapshot from its memory;
 * a guest is refused at the users library (HIL-2703).
 * Second-factor writes remain on the users library; this page is a reading surface.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfileSecurityPage extends AbstractHilosProfileSecurityPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;
}
