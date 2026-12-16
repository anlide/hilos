<?php

declare(strict_types=1);

namespace Demo\SolarSystemModel\Pages\Hilos\Contacts;

use Demo\SolarSystemModel\Constants\AgentType;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;

/**
 * ContactsPage - Contacts admin section for the solar system model demo.
 */
final class ContactsPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
