<?php

declare(strict_types=1);

namespace Demo\OnlineTesting\Pages\Hilos\Contacts;

use Demo\OnlineTesting\Constants\AgentType;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;

/**
 * ContactsPage - Contacts admin section for the online-testing demo.
 */
final class ContactsPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
