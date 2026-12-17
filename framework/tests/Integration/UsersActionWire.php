<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Hilos;
use Hilos\Pages\Users\AbstractHilosUserPage;
use Hilos\Pages\Users\AbstractHilosUserSessionsPage;

/** The Users pages' page router and payload factory shared by their integration fixtures. */
final class UsersActionWire
{
    /** @param PageAgentInterface $agent Host for the inherited framework page handlers */
    public function __construct(private readonly PageAgentInterface $agent)
    {
    }

    /** @return PageSignalRouter Dispatcher routing to the declared Overview and Sessions handlers */
    public function router(): PageSignalRouter
    {
        $actionRoutes = [];
        $signalRoutes = [];
        foreach (UsersActionWireApp::PAGES as $page => $class) {
            $actionRoutes += array_fill_keys(array_keys($class::ACTIONS), $page);
            $signalRoutes += array_fill_keys(array_keys($class::SIGNALS[SignalTypeConstants::AGENT_SIGNAL]), $page);
        }

        return new PageSignalRouter(
            $this->factory(),
            new ActionRouteConfig($actionRoutes),
            new SignalRouteConfig([SignalTypeConstants::AGENT_SIGNAL => $signalRoutes]),
        );
    }

    /** @return HilosPageFactory Normal factory resolving DTO declarations from test topology */
    public function factory(): HilosPageFactory
    {
        return new HilosPageFactory($this->agent, UsersActionWireApp::class);
    }
}

abstract class UsersActionWireApp extends Hilos
{
    public const array PAGES = [
        UsersActionWireCard::PAGE => UsersActionWireCard::class,
        UsersActionWireSessions::PAGE => UsersActionWireSessions::class,
    ];
}

final class UsersActionWireCard extends AbstractHilosUserPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class UsersActionWireSessions extends AbstractHilosUserSessionsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}
