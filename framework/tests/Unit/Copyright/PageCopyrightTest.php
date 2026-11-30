<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Copyright;

use Hilos\Copyright\CopyrightNoticeRule;
use Hilos\Copyright\CopyrightSettings;
use Hilos\Copyright\CopyrightSettingsCatalog;
use Hilos\Copyright\PageCopyright;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Page\DTO\PageDates;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use PHPUnit\Framework\TestCase;

final class PageCopyrightTest extends TestCase
{
    private ?SettingsAccessor $previousSetting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousSetting = Hilos::$setting;
    }

    protected function tearDown(): void
    {
        Hilos::$setting = $this->previousSetting;
        parent::tearDown();
    }

    public function testMissingFragmentAndEmptyHolderOmitTheMark(): void
    {
        $dates = new PageDates('2026-01-05', '2026-01-06');
        foreach ([null, new SettingsAccessor(), new SettingsAccessor(CopyrightSettingsCatalog::class)] as $accessor) {
            Hilos::$setting = $accessor;
            self::assertSame('', CopyrightSettings::holder());
            self::assertSame('year', CopyrightSettings::notice());
            self::assertNull(PageCopyright::wire($dates));
        }
    }

    public function testMountedFragmentProvidesTheFourFieldsWhenDatesArePresent(): void
    {
        Hilos::$setting = new SettingsAccessor(PageCopyrightTestCatalog::class);

        self::assertNull(PageCopyright::wire(null));
        self::assertSame([
            'holder' => 'Example Project',
            'notice' => 'year',
            'createdOn' => '2026-01-05',
            'modifiedOn' => '2026-01-06',
        ], PageCopyright::wire(new PageDates('2026-01-05', '2026-01-06')));
    }

    public function testOnlyTheThreeNoticeFormatsAreAccepted(): void
    {
        foreach (['none', 'year', 'date'] as $value) {
            self::assertNull(CopyrightNoticeRule::validate($value));
        }
        foreach ([null, true, 0, [], '', 'YEAR', 'month'] as $value) {
            self::assertSame('Value must be one of: none, year, date', CopyrightNoticeRule::validate($value));
        }
    }
}

final class PageCopyrightTestCatalog implements CatalogProviderInterface
{
    public static function getCatalog(): array
    {
        return CopyrightSettingsCatalog::entriesFor('Example Project');
    }
}
