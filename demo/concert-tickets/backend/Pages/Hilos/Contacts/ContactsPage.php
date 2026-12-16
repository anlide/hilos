<?php

declare(strict_types=1);

namespace Demo\ConcertTickets\Pages\Hilos\Contacts;

use Demo\ConcertTickets\Constants\AgentType;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;

/**
 * ContactsPage - Contacts admin section for the concert-tickets demo.
 */
final class ContactsPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
