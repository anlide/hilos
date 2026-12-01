<?php

declare(strict_types=1);

namespace Demo\BinanceBtcTracker\Pages\Hilos\Integrations;

use Demo\BinanceBtcTracker\Constants\AgentType;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;

/**
 * IntegrationsPage - Integrations overview for the binance-btc-tracker demo.
 */
final class IntegrationsPage extends AbstractHilosIntegrationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
