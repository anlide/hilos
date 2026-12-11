<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Factory;

use Demo\HilosWebsite\Agents\HilosWebsiteAgent;
use Demo\HilosWebsite\Constants\AgentType;
use Demo\HilosWebsite\Constants\PageConstants;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\PageReach;

/**
 * PipelinePage - The factory section page "How a task travels" on the hilos-website demo.
 *
 * Declares no actions, signals or data: the whole text lives in the frontend and is prerendered
 * into factory/pipeline.html, so the subscription only tells the client the page exists.
 *
 * @property HilosWebsiteAgent $agent
 */
final class PipelinePage extends AbstractPage
{
    public const string PAGE = PageConstants::FACTORY_PIPELINE;

    public const PageReach REACH = PageReach::ROUTE;

    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::WEBSITE;
}
