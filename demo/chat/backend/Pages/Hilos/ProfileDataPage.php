<?php

declare(strict_types=1);

namespace Demo\Chat\Pages\Hilos;

use Demo\Chat\Agents\Hilos\UserAgent;
use Demo\Chat\Agents\Hilos\UsersLibraryAgent;
use Hilos\Pages\AbstractHilosProfileDataPage;

/**
 * Chat demo binding of the framework current-user personal-data page.
 *
 * Served by the person's own agent, which takes the common profile sections from its memory and
 * reads the person's export state; a guest is refused at the users library (HIL-2709).
 * Export ordering and downloads remain on the data export agent; this page is a reading surface.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfileDataPage extends AbstractHilosProfileDataPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;
}
