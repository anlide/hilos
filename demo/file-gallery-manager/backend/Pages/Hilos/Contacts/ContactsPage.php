<?php

declare(strict_types=1);

namespace Demo\FileGalleryManager\Pages\Hilos\Contacts;

use Demo\FileGalleryManager\Constants\AgentType;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;

/**
 * ContactsPage - Contacts admin section for the file gallery manager demo.
 */
final class ContactsPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
