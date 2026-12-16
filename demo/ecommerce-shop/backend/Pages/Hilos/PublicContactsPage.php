<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Pages\Hilos;

use Demo\EcommerceShop\Constants\AgentType;
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;

/**
 * PublicContactsPage - Public contacts page implementation for the ecommerce shop demo.
 */
final class PublicContactsPage extends AbstractHilosPublicContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
