<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\ShopFront;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Analytics\AnalyticsMcpCall;
use Hilos\Core\Analytics\AnalyticsMcpOutcome;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpLevel;
use Hilos\Utils\Logger;

/** Projects the shop cluster scenario's call facts into fixed Site MCP log markers. */
final class ShopMcpClusterObservation
{
    /**
     * Records one marker per delivery for each of the scenario's five exact client names.
     *
     * @param AnalyticsMcpCall $call Completed MCP call fact
     */
    public static function record(AnalyticsMcpCall $call): void
    {
        $probe = match ($call->clientName) {
            'stand-stock-A' => 'A',
            'stand-stock-B' => 'B',
            'stand-stock-C' => 'C',
            'stand-stock-D' => 'D',
            'stand-stock-E' => 'E',
            default => null,
        };
        if ($probe === null) {
            return;
        }

        $matches = $call->operation === ShopCheckAvailability::NAME
            && $call->level === McpLevel::READ
            && $call->outcome === AnalyticsMcpOutcome::OK
            && $call->address === McpAddress::SITE
            && $call->durationMs >= 0
            && $call->userId === null
            && $call->visitId === null;

        Logger::logAgentInfo(HilosAgentType::HILOS_SITE_MCP, 'MCP probe ' . $probe . ($matches ? ' ok' : ' mismatch'));
    }
}
