<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Environment;

use Demo\HilosWebsite\Hilos;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Environment\EnvCatalogStub;

/**
 * HilosWebsite demo environment catalog.
 *
 * The site sets its database name and enables backups under its data directory.
 * The framework stub supplies the empty shipping target and the auth defaults,
 * including the throttle, password sign-in and email codes for password setup and reset.
 */
final class HilosWebsiteEnvCatalog implements CatalogProviderInterface
{
    /**
     * Returns the hilos-website demo environment catalog.
     *
     * @return array<string, array<string, mixed>> Catalog keyed by env variable name
     */
    public static function getCatalog(): array
    {
        return array_replace_recursive(EnvCatalogStub::getCatalog(), [
            EnvConstants::DB_DATABASE->name => self::defaultEntry(EnvCatalogConstants::TYPE_STRING, 'hilos-demo-hilos-website'),
            EnvConstants::BACKUP_DIR->name => self::defaultEntry(
                EnvCatalogConstants::TYPE_STRING,
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . Hilos::DATA_DIR . DIRECTORY_SEPARATOR . 'backup',
            ),
            EnvConstants::BACKUP_ENABLED->name => self::defaultEntry(EnvCatalogConstants::TYPE_BOOLEAN, true),
            EnvConstants::BACKUP_CLI_ENTRY->name => self::defaultEntry(EnvCatalogConstants::TYPE_STRING, '/app/backend/Bootstrap/cli.php'),
            EnvConstants::BACKUP_TIMEOUT->name => self::defaultEntry(EnvCatalogConstants::TYPE_INTEGER, 1800),
            EnvConstants::BACKUP_RESTORE_TIMEOUT->name => self::defaultEntry(EnvCatalogConstants::TYPE_INTEGER, 3600),
            EnvConstants::BACKUP_RETENTION_DAILY->name => self::defaultEntry(EnvCatalogConstants::TYPE_INTEGER, 45),
            EnvConstants::BACKUP_RETENTION_WEEKLY->name => self::defaultEntry(EnvCatalogConstants::TYPE_INTEGER, 45),
            EnvConstants::BACKUP_RETENTION_MONTHLY->name => self::defaultEntry(EnvCatalogConstants::TYPE_INTEGER, 45),
            EnvConstants::BACKUP_RETENTION_YEARLY->name => self::defaultEntry(EnvCatalogConstants::TYPE_INTEGER, 45),
            EnvConstants::BACKUP_ERROR_RETENTION_COUNT->name => self::defaultEntry(EnvCatalogConstants::TYPE_INTEGER, 20),
            EnvConstants::BACKUP_MAX_TOTAL_BYTES->name => self::defaultEntry(EnvCatalogConstants::TYPE_INTEGER, 0),
            EnvConstants::BACKUP_SPACE_MARGIN->name => self::defaultEntry(EnvCatalogConstants::TYPE_FLOAT, 1.5),
            EnvConstants::BACKUP_MIN_FREE_BYTES->name => self::defaultEntry(EnvCatalogConstants::TYPE_INTEGER, 1073741824),
            EnvConstants::BACKUP_REFUSE_WITHOUT_ESTIMATE->name => self::defaultEntry(EnvCatalogConstants::TYPE_BOOLEAN, false),
        ]);
    }

    /**
     * @param string $type Catalog value type
     * @param string|bool|int|float $default Default value
     * @return array<string, mixed> Catalog fields for a default that also applies to empty input
     */
    private static function defaultEntry(string $type, string|bool|int|float $default): array
    {
        return [
            EnvCatalogConstants::CATALOG_ENTRY_TYPE => $type,
            EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => $default,
            EnvCatalogConstants::CATALOG_ENTRY_EMPTY_IS_MISSING => true,
            EnvCatalogConstants::CATALOG_ENTRY_THROW_IF_MISSING => false,
        ];
    }
}
