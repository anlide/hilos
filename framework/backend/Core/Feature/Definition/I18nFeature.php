<?php

declare(strict_types=1);

namespace Hilos\Core\Feature\Definition;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Feature\FeatureDefinition;
use Hilos\Core\Feature\FeatureRequirements;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\Entity\Item\Country;
use Hilos\Database\Entity\Item\CountryName;
use Hilos\Database\Entity\Item\I18nCatalogUpdate;
use Hilos\Database\Entity\Item\I18nCatalogWrite;
use Hilos\Database\Entity\Item\I18nReflow;
use Hilos\Database\Entity\Item\Language;
use Hilos\Database\Entity\Item\LanguageName;
use Hilos\Database\Entity\Item\Locale;
use Hilos\Groups\AbstractHilosLanguagesGroup;
use Hilos\Groups\AbstractHilosStringsGroup;
use Hilos\Pages\AbstractHilosI18nPage;
use Hilos\Pages\I18n\Lists\AbstractHilosI18nCountriesListPage;
use Hilos\Pages\I18n\Lists\AbstractHilosI18nLanguagesListPage;
use Hilos\Runtime\Exception\Rt\StateCollectionNotFoundException;
use Hilos\Runtime\State\Collection\HilosUsedStringGroups as StateHilosUsedStringGroups;
use Hilos\Runtime\State\Item\HilosUsedStringGroup as StateHilosUsedStringGroup;
use Hilos\Runtime\View\Actions\Collection\HilosUsedStringGroupsActions;
use Hilos\Runtime\View\Collection\HilosUsedStringGroups;
use Hilos\Runtime\View\Context\RtContext;

/** The language and country section with its reference tables, reflow record, and update history. */
final class I18nFeature extends FeatureDefinition
{
    /** @return HilosFeature I18n feature case */
    public function feature(): HilosFeature
    {
        return HilosFeature::I18N;
    }

    /** @return FeatureRequirements Section pages, library agent, language and string groups, and eight SQL tables */
    public function requirements(): FeatureRequirements
    {
        return new FeatureRequirements(
            requiredPages: [
                AbstractHilosI18nPage::class,
                AbstractHilosI18nLanguagesListPage::class,
                AbstractHilosI18nCountriesListPage::class,
            ],
            requiredGroups: [AbstractHilosLanguagesGroup::class, AbstractHilosStringsGroup::class],
            requiredAgents: [HilosAgentType::HILOS_I18N_LIBRARY],
            requiredDbTables: [
                Language::_table,
                Country::_table,
                Locale::_table,
                LanguageName::_table,
                CountryName::_table,
                I18nReflow::_table,
                I18nCatalogUpdate::_table,
                I18nCatalogWrite::_table,
            ],
        );
    }

    /** @return bool I18N tracks translation groups used during this run */
    public function mountsRuntime(): bool
    {
        return true;
    }

    /**
     * @param RtContext $context Runtime context being built
     * @throws StateCollectionNotFoundException When the view is registered before its backing collection
     */
    public function mount(RtContext $context): void
    {
        $context->mountFeatureCollection(StateHilosUsedStringGroup::RT_COLLECTION, StateHilosUsedStringGroups::init());
        $context->setRepresent(
            StateHilosUsedStringGroup::RT_COLLECTION,
            HilosUsedStringGroups::class,
            HilosUsedStringGroupsActions::class,
        );
    }
}
