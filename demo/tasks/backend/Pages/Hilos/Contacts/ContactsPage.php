<?php

declare(strict_types=1);

namespace Demo\Tasks\Pages\Hilos\Contacts;

use Demo\Tasks\Constants\AgentType;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;

/**
 * ContactsPage - Contacts admin section for the tasks demo.
 */
final class ContactsPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
