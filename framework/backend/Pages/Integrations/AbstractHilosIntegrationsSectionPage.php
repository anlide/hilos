<?php

declare(strict_types=1);

namespace Hilos\Pages\Integrations;

use Hilos\Constants\HilosPageConstants;
use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Environment\Exception\EnvException;

/** Both Integrations pages share one environment lease on their serving index agent. */
abstract class AbstractHilosIntegrationsSectionPage extends AbstractHilosPage
{
    /**
     * @param string $page Registered page key
     * @return bool Whether the page shares the Integrations lease
     */
    public static function usesIntegrationsLease(string $page): bool
    {
        return $page === HilosPageConstants::HILOS_INTEGRATIONS || $page === HilosPageConstants::HILOS_INTEGRATIONS_SECRETS;
    }

    /**
     * @param string $acceptKey Connection that received the page
     * @param bool $newSubscribe Whether this answer opens a new registration
     * @throws EnvException When the cluster mode flag is invalid
     */
    final public function recordIntegrationsPageAnswer(string $acceptKey, bool $newSubscribe): void
    {
        $agent = $this->getAgent();
        if ($agent instanceof AbstractHilosIndexAgent) {
            $agent->watchIntegrationsPage($acceptKey, static::PAGE, $newSubscribe);
        }
    }

    /**
     * @param string $acceptKey Connection leaving this page
     * @throws InvalidArgumentException When the release signal cannot be named
     */
    public function onUnsubscribe(string $acceptKey): void
    {
        $agent = $this->getAgent();
        if ($agent instanceof AbstractHilosIndexAgent) {
            $agent->unwatchIntegrationsPage($acceptKey, static::PAGE);
        }
    }
}
