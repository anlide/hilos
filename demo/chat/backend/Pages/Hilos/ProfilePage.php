<?php

declare(strict_types=1);

namespace Demo\Chat\Pages\Hilos;

use Demo\Chat\Agents\Hilos\UserAgent;
use Demo\Chat\Agents\Hilos\UsersLibraryAgent;
use Hilos\Pages\AbstractHilosProfilePage;
use Hilos\Runtime\State\Item\HilosUpload;

/**
 * Chat demo binding of the framework current-user profile page.
 *
 * Served by the person's own agent, which takes the name and the account deletion state from its
 * memory; a guest is refused at the users library (HIL-2701).
 * Account writes remain on the users library; the profile is a reading surface.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfilePage extends AbstractHilosProfilePage
{
    /** @var list<string> The tab's uploads: its connection state names a refused picture by the upload's file name */
    public const array READS_RT = [HilosUpload::RT_COLLECTION];

    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;
}
