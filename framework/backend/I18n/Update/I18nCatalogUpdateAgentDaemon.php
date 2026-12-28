<?php

declare(strict_types=1);

namespace Hilos\I18n\Update;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;

/** Proxy for the one runner of the external language and country updates. */
final class I18nCatalogUpdateAgentDaemon extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_I18N_CATALOG_UPDATE;

    /** @return bool True because the steps of an update get a worker of their own, apart from every other agent */
    public function requiresMonopolisticProcess(): bool
    {
        return true;
    }
}
