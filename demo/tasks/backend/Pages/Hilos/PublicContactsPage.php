<?php

declare(strict_types=1);

namespace Demo\Tasks\Pages\Hilos;

use Demo\Tasks\Constants\AgentType;
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;

/**
 * PublicContactsPage - Public contacts page implementation for the tasks demo.
 */
final class PublicContactsPage extends AbstractHilosPublicContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
