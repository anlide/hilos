<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Backup;

use Hilos\Backup\BackupConstants;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\DatabaseConnectionDefaults;

/** Reference collections for the website's schema-seed backups. */
final class BackupCatalog implements CatalogProviderInterface
{
    /**
     * @return array<string, array<int, list<string>>> Empty reference lists for both schemas
     */
    public static function getCatalog(): array
    {
        return [
            BackupConstants::CATALOG_REFERENCES => [
                DatabaseConnectionDefaults::PRIMARY_INDEX => [],
                ChangeLogDatabase::CONNECTION_INDEX => [],
            ],
        ];
    }
}
