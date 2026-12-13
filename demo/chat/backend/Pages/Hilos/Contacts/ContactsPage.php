<?php

declare(strict_types=1);

namespace Demo\Chat\Pages\Hilos\Contacts;

use Demo\Chat\Constants\AgentType;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;

/**
 * ContactsPage - Contacts admin section for chat demo.
 */
final class ContactsPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
