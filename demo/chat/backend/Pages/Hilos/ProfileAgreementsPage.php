<?php

declare(strict_types=1);

namespace Demo\Chat\Pages\Hilos;

use Demo\Chat\Agents\Hilos\UserAgent;
use Demo\Chat\Agents\Hilos\UsersLibraryAgent;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Pages\AbstractHilosProfileAgreementsPage;

/**
 * Chat binding of the framework current-user legal agreements page.
 *
 * Served by the person's own agent, which projects both legal sections from its retained acceptance
 * memory; a guest is refused at the users library (HIL-2707). Live acceptance updates arrive as
 * complete page answers from the browser context rather than through the staleness group.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfileAgreementsPage extends AbstractHilosProfileAgreementsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;

    /**
     * Leaves the staleness group unjoined: this page receives complete answers on acceptance facts.
     *
     * @param string $acceptKey Subscribing connection
     * @param PageRouteParams $params Route parameters, unused
     */
    protected function onProfileSubscribeAfterResponse(string $acceptKey, PageRouteParams $params): void
    {
    }
}
