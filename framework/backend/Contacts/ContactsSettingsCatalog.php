<?php

declare(strict_types=1);

namespace Hilos\Contacts;

use Hilos\Contacts\Validation\ContactsIntroLineRule;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Database\Settings\SettingsCatalogConstants;

/** Settings fragment for the section-level intro line of Contacts. */
final class ContactsSettingsCatalog implements CatalogProviderInterface
{
    public const string INTRO_LINE_KEY = 'contacts.intro_line';
    public const string DEFAULT_INTRO_LINE = '';
    public const int MAX_INTRO_LINE_CHARS = 500;

    /** @return array<string, array<string, mixed>> Contacts intro-line setting entry */
    public static function getCatalog(): array
    {
        return [
            self::INTRO_LINE_KEY => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_STRING,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => self::DEFAULT_INTRO_LINE,
                SettingsCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE => true,
                SettingsCatalogConstants::CATALOG_ENTRY_RULE => ContactsIntroLineRule::class,
            ],
        ];
    }
}
