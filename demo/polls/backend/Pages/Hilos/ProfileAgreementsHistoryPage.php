<?php

declare(strict_types=1);

namespace Demo\Polls\Pages\Hilos;

use Demo\Polls\Agents\Hilos\UserAgent;
use Demo\Polls\Agents\Hilos\UsersLibraryAgent;
use Hilos\Pages\AbstractHilosProfileAgreementsHistoryPage;

/**
 * Polls binding of the framework current-user agreements history page.
 *
 * Served by the person's own agent, which adds the person's acceptance marks to the shared revision
 * catalog; a guest is refused at the users library.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfileAgreementsHistoryPage extends AbstractHilosProfileAgreementsHistoryPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;
}
