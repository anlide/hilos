<?php

declare(strict_types=1);

namespace Hilos\Pages\Integrations;

use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Integrations\ServiceKey\ClusterServiceKeyPresence;

/** Both Integrations pages share one environment lease on their serving index agent. */
abstract class AbstractHilosIntegrationsSectionPage extends AbstractHilosPage
{
    /**
     * Takes the environment lease in a cluster once the page response leaves the worker.
     *
     * @param string $acceptKey Connection that received the page
     * @param PageRouteParams $params Route params of the answered subscription
     * @throws EnvException When the cluster mode flag is invalid
     */
    protected function onSubscribeAfterResponse(string $acceptKey, PageRouteParams $params): void
    {
        if (Hilos::$cluster?->isEnabled() === true) {
            $this->recordAudience($acceptKey, static fn () => ClusterServiceKeyPresence::addViewer($acceptKey));
        }
    }

    /** @param string $acceptKey Connection leaving this page */
    public function onUnsubscribe(string $acceptKey): void
    {
        ClusterServiceKeyPresence::removeViewer($acceptKey);
    }
}
