<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;

/**
 * PublicContactsPage - Public contacts page implementation for the hilos-website demo.
 */
final class PublicContactsPage extends AbstractHilosPublicContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
