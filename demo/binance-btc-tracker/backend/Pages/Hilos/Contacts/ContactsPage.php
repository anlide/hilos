<?php

declare(strict_types=1);

namespace Demo\BinanceBtcTracker\Pages\Hilos\Contacts;

use Demo\BinanceBtcTracker\Constants\AgentType;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;

/**
 * ContactsPage - Contacts admin section for binance-btc-tracker demo.
 */
final class ContactsPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
