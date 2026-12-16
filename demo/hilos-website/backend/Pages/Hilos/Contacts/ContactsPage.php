<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Contacts;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;

/**
 * ContactsPage - Contacts admin section for the hilos-website demo.
 */
final class ContactsPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
