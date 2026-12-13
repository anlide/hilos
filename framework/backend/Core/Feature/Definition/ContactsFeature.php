<?php

declare(strict_types=1);

namespace Hilos\Core\Feature\Definition;

use Hilos\Constants\HilosAgentType;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Core\Feature\FeatureDefinition;
use Hilos\Core\Feature\FeatureRequirements;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\Entity\Item\Contact;
use Hilos\Database\Entity\Item\ContactBlock;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;

/**
 * Public contacts directory backed by two framework tables, a settings fragment and one library writer.
 */
final class ContactsFeature extends FeatureDefinition
{
    /** @return HilosFeature Contacts feature case */
    public function feature(): HilosFeature
    {
        return HilosFeature::CONTACTS;
    }

    /** @return FeatureRequirements Contacts library pair, shared settings library, settings fragment, Settings dependency, tables and pages */
    public function requirements(): FeatureRequirements
    {
        return new FeatureRequirements(
            requiredPages: [
                AbstractHilosPublicContactsPage::class,
                AbstractHilosContactsPage::class,
            ],
            requiredAgents: [HilosAgentType::HILOS_CONTACTS_LIBRARY],
            requiredSharedAgents: [HilosAgentType::HILOS_SETTINGS_LIBRARY],
            requiredCatalogFragments: [ContactsSettingsCatalog::class],
            requires: [HilosFeature::SETTINGS],
            requiredDbTables: [ContactBlock::_table, Contact::_table],
        );
    }
}
