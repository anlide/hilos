<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages;

use Demo\HilosWebsite\Agents\HilosWebsiteAgent;
use Demo\HilosWebsite\Constants\AgentType;
use Demo\HilosWebsite\Constants\PageConstants;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\PageReach;

/**
 * DemosPage - The demo catalog page, "Demos", on the hilos-website demo.
 *
 * Declares no actions, signals or data: the whole catalog lives in the frontend and is prerendered
 * into demos.html, so the subscription only tells the client the page exists.
 *
 * @property HilosWebsiteAgent $agent
 */
final class DemosPage extends AbstractPage
{
    public const string PAGE = PageConstants::DEMOS;

    public const PageReach REACH = PageReach::ROUTE;

    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::WEBSITE;
}
