<?php

declare(strict_types=1);

namespace Demo\Polls\Pages\Hilos;

use Demo\Polls\Agents\Hilos\UserAgent;
use Demo\Polls\Agents\Hilos\UsersLibraryAgent;
use Demo\Polls\Database\PollsDbContext;
use Hilos\Pages\AbstractHilosProfileSessionsPage;

/**
 * Polls binding of the framework current-user sessions page.
 *
 * Served by the person's own agent, while durable sessions stay on the sessions collection and live
 * tabs stay on the connections runtime; a guest is refused at the users library.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfileSessionsPage extends AbstractHilosProfileSessionsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;

    public const array READS_DB = [...parent::READS_DB, PollsDbContext::sessions];
}
