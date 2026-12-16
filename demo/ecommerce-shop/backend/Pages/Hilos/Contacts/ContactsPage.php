<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Pages\Hilos\Contacts;

use Demo\EcommerceShop\Constants\AgentType;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;

/**
 * ContactsPage - Contacts admin section for the ecommerce shop demo.
 */
final class ContactsPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
