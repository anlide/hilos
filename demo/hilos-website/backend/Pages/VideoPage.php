<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages;

use Demo\HilosWebsite\Agents\HilosWebsiteAgent;
use Demo\HilosWebsite\Constants\AgentType;
use Demo\HilosWebsite\Constants\PageConstants;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\PageReach;

/**
 * VideoPage - The video page, "Video", on the hilos-website demo.
 *
 * Declares no actions, signals or data: the player lives in the frontend and is prerendered into
 * video.html, so the subscription only tells the client the page exists.
 *
 * @property HilosWebsiteAgent $agent
 */
final class VideoPage extends AbstractPage
{
    public const string PAGE = PageConstants::VIDEO;

    public const PageReach REACH = PageReach::ROUTE;

    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::WEBSITE;
}
