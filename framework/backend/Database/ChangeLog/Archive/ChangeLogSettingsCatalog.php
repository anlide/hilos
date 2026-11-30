<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Database\Settings\SettingsCatalogConstants;

/** Settings catalog fragment required by projects that activate the change log. */
final class ChangeLogSettingsCatalog implements CatalogProviderInterface
{
    /**
     * @return array<string, array<string, mixed>> Catalog keyed by the change log retention setting
     */
    public static function getCatalog(): array
    {
        return [
            ChangeLogRetention::SETTING_KEY => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_INTEGER,
                SettingsCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE => true,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => ChangeLogRetention::FOREVER,
                SettingsCatalogConstants::CATALOG_ENTRY_RULE => ChangeLogRetentionRule::class,
            ],
        ];
    }
}
