<?php

declare(strict_types=1);

namespace Demo\Pmd\Pages\Hilos;

use Demo\Pmd\Agents\PmdAgent;
use Demo\Pmd\Constants\AgentType;
use Hilos\Pages\AbstractHilosProfileDevicesPage;

/**
 * PMD binding of the framework current-user push devices page.
 *
 * @property PmdAgent $agent
 */
final class ProfileDevicesPage extends AbstractHilosProfileDevicesPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::PMD;
}
