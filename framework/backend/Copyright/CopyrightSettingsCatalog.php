<?php

declare(strict_types=1);

namespace Hilos\Copyright;

use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Database\Settings\SettingsCatalogConstants;

/** The copyright settings fragment projects mount with their holder's name. */
final class CopyrightSettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Catalog entries with an empty holder by default */
    public static function getCatalog(): array
    {
        return self::entriesFor('');
    }

    /**
     * @param string $holder Project's default copyright holder
     * @return array<string, array<string, mixed>> Types, defaults and write rules by setting key
     */
    public static function entriesFor(string $holder): array
    {
        return [
            CopyrightSettings::HOLDER_KEY => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_STRING,
                SettingsCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE => true,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => $holder,
            ],
            CopyrightSettings::NOTICE_KEY => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_STRING,
                SettingsCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE => true,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => CopyrightSettings::NOTICE_YEAR,
                SettingsCatalogConstants::CATALOG_ENTRY_RULE => CopyrightNoticeRule::class,
            ],
        ];
    }
}
