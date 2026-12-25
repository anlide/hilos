<?php

declare(strict_types=1);

namespace Demo\Chat\Pages\Hilos;

use Demo\Chat\Agents\Hilos\UserAgent;
use Demo\Chat\Agents\Hilos\UsersLibraryAgent;
use Demo\Chat\Database\ChatDbContext;
use Hilos\Pages\AbstractHilosProfileSessionsPage;
use Hilos\Runtime\State\Item\HilosUpload;

/**
 * Chat binding of the framework current-user sessions page.
 *
 * Served by the person's own agent, which takes the person's name and common profile state from
 * its memory while durable sessions stay on the sessions collection and live tabs stay on the
 * connections runtime; a guest is refused at the users library (HIL-2704).
 * Session revocation actions remain on the sessions library; this page is a reading surface.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfileSessionsPage extends AbstractHilosProfileSessionsPage
{
    /** @var list<string> The tab's uploads: its connection state names a refused picture by the upload's file name */
    public const array READS_RT = [HilosUpload::RT_COLLECTION];

    /** @var list<string> Second-factor sources from parent plus the person's durable sessions */
    public const array READS_DB = [...parent::READS_DB, ChatDbContext::sessions];

    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;
}
