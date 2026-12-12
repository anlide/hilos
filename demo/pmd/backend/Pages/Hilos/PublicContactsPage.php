<?php

declare(strict_types=1);

namespace Demo\Pmd\Pages\Hilos;

use Demo\Pmd\Constants\AgentType;
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;

/**
 * PublicContactsPage - Public contacts page implementation for the PMD demo.
 */
final class PublicContactsPage extends AbstractHilosPublicContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
