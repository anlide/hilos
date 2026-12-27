<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Tests\Unit;

use Demo\HilosWebsite\Environment\HilosWebsiteEnvCatalog;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Environment\EnvSource;
use PHPUnit\Framework\TestCase;

/**
 * Checks the effective catalog after this demo replaces framework entries.
 */
final class EnvCatalogMetadataTest extends TestCase
{
    public function testFrameworkKeyClassificationsSurviveOverrides(): void
    {
        $framework = new EnvAccessor(EnvCatalogStub::class);
        $demo = new EnvAccessor(HilosWebsiteEnvCatalog::class);

        foreach (array_keys(EnvCatalogStub::getCatalog()) as $key) {
            $this->assertSame($framework->sensitiveFor($key), $demo->sensitiveFor($key), $key);
            $this->assertSame($framework->perNodeFor($key), $demo->perNodeFor($key), $key);
            $this->assertSame(
                $framework->visibleInAdminViewMode($key),
                $demo->visibleInAdminViewMode($key),
                $key,
            );
        }
    }

    public function testBackupDefaultsApplyToEmptyEnvironmentValues(): void
    {
        $demo = new EnvAccessor(HilosWebsiteEnvCatalog::class);
        foreach ([
            EnvConstants::DB_DATABASE->name => 'hilos-demo-hilos-website',
            EnvConstants::BACKUP_DIR->name => dirname(__DIR__, 2) . '/data/backup',
            EnvConstants::BACKUP_ENABLED->name => true,
            EnvConstants::BACKUP_CLI_ENTRY->name => '/app/backend/Bootstrap/cli.php',
            EnvConstants::BACKUP_TIMEOUT->name => 1800,
            EnvConstants::BACKUP_RESTORE_TIMEOUT->name => 3600,
            EnvConstants::BACKUP_RETENTION_DAILY->name => 45,
            EnvConstants::BACKUP_RETENTION_WEEKLY->name => 45,
            EnvConstants::BACKUP_RETENTION_MONTHLY->name => 45,
            EnvConstants::BACKUP_RETENTION_YEARLY->name => 45,
            EnvConstants::BACKUP_ERROR_RETENTION_COUNT->name => 20,
            EnvConstants::BACKUP_MAX_TOTAL_BYTES->name => 0,
            EnvConstants::BACKUP_SPACE_MARGIN->name => 1.5,
            EnvConstants::BACKUP_MIN_FREE_BYTES->name => 1073741824,
            EnvConstants::BACKUP_REFUSE_WITHOUT_ESTIMATE->name => false,
        ] as $key => $default) {
            $previous = getenv($key);
            putenv($key . '=');
            try {
                $resolved = $demo->resolutionFor($key);
                self::assertSame(EnvSource::CATALOG_DEFAULT, $resolved->source, $key);
                self::assertSame($default, $resolved->value, $key);
            } finally {
                putenv($previous === false ? $key : $key . '=' . $previous);
            }
        }

        self::assertSame(
            '',
            HilosWebsiteEnvCatalog::getCatalog()[EnvConstants::BACKUP_SHIP_TARGET->name][EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE],
        );
    }
}
