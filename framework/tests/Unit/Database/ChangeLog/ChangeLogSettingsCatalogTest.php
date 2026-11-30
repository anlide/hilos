<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database\ChangeLog;

use Hilos\Database\ChangeLog\Archive\ChangeLogRetentionRule;
use Hilos\Database\ChangeLog\Archive\ChangeLogSettingsCatalog;
use Hilos\Database\Settings\SettingsCatalogConstants;
use PHPUnit\Framework\TestCase;

final class ChangeLogSettingsCatalogTest extends TestCase
{
    public function testExposesAnIntegerRetentionSettingVisibleToViewers(): void
    {
        self::assertSame([
            'change_log.retention_months' => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_INTEGER,
                SettingsCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE => true,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => 0,
                SettingsCatalogConstants::CATALOG_ENTRY_RULE => ChangeLogRetentionRule::class,
            ],
        ], ChangeLogSettingsCatalog::getCatalog());
    }

    public function testAcceptsTheSupportedWindowsAsIntegersAndDigitStrings(): void
    {
        foreach ([0, 3, 6, 12, 24, 60] as $months) {
            self::assertNull(ChangeLogRetentionRule::validate($months));
            self::assertNull(ChangeLogRetentionRule::validate((string)$months));
        }

        self::assertNull(ChangeLogRetentionRule::validate('006'));
    }

    public function testRefusesUnsupportedValuesWithTheSameMessage(): void
    {
        foreach ([1, -3, 7, '7', '6m', null, 6.0, false, '+6', ' 6', '6.0', ''] as $value) {
            self::assertSame(
                'Retention must be 0 (forever), 3, 6, 12, 24 or 60 months',
                ChangeLogRetentionRule::validate($value),
            );
        }
    }
}
