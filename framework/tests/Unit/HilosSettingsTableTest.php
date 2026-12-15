<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\AdminViewMode\HiddenValue;
use Hilos\AdminViewMode\ViewerFields;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Object\Item\Setting as ObjectSetting;
use Hilos\Hilos;
use Hilos\Moderation\ModerationSettingsCatalog;
use Hilos\Tables\Settings\HilosSettingTableRow;
use Hilos\Tables\Settings\HilosSettingsTable;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the framework settings table self-snapshot serialization.
 */
final class HilosSettingsTableTest extends TestCase
{
    public function testBrowserRowDropsIdAndWrapsSlotUnderSettingsSource(): void
    {
        $row = new HilosSettingTableRow(
            id: 7,
            key: 'feature_flag',
            type: 'string',
            value: 'on',
            overrideValue: 'on',
            defaultValue: 'off',
            defaultReferenceKey: null,
            valueSource: HilosSettingTableRow::VALUE_SOURCE_OVERRIDE,
            resetDisabledReason: null,
        );

        $browserRow = new HilosSettingsTable()->browserRow($row);

        $this->assertSame('feature_flag', $browserRow[BrowserPageSignalData::rowKey]);

        $slot = $browserRow[BrowserPageSignalData::sources][HilosDbContext::settings];
        $this->assertArrayNotHasKey(HilosSettingTableRow::id, $slot);
        $this->assertSame('feature_flag', $slot[HilosSettingTableRow::key]);
        $this->assertSame('on', $slot[HilosSettingTableRow::value]);
        $this->assertSame(HilosSettingTableRow::VALUE_SOURCE_OVERRIDE, $slot[HilosSettingTableRow::valueSource]);
        // Whether a DB row backs the key is not on the wire: the screen asks overrideValue
        // whether the key carries a value of its own.
        $this->assertSame('on', $slot[HilosSettingTableRow::overrideValue]);
        $this->assertArrayHasKey(HilosSettingTableRow::resetDisabledReason, $slot);
        $this->assertNull($slot[HilosSettingTableRow::resetDisabledReason]);
        $this->assertArrayNotHasKey(HilosSettingTableRow::valueOptions, $slot);
    }

    public function testProviderOptionsSurviveTheRowRoundTripAndArePublic(): void
    {
        $raw = [
            'key' => ModerationSettingsCatalog::TEXT_PROVIDER,
            'type' => 'string',
            'value' => 'local',
            'defaultValue' => 'local',
            'valueSource' => HilosSettingTableRow::VALUE_SOURCE_DEFAULT,
            'valueOptions' => [
                ['value' => 'local', 'label' => 'Local (Ollama)'],
                ['value' => 'openai', 'label' => 'OpenAI'],
            ],
        ];
        $table = new HilosSettingsTable();
        $slot = $table->browserRow(HilosSettingTableRow::fromArray($raw))[BrowserPageSignalData::sources][HilosDbContext::settings];
        $visible = ViewerFields::hide($slot, $table->wireFields(), static fn (): bool => true, static fn (): bool => false);

        $this->assertSame($raw['valueOptions'], $slot['valueOptions']);
        $this->assertSame($raw['valueOptions'], $visible['valueOptions']);
        $this->assertSame(HiddenValue::mark(), $visible[HilosSettingTableRow::value]);
    }

    public function testViewerValueDefaultAndReferenceFollowTheRowKeyButCannotBeSearchedOrSorted(): void
    {
        $table = new HilosSettingsTable();
        $fields = $table->wireFields();
        $row = new HilosSettingTableRow(
            id: null,
            key: 'open',
            type: 'string',
            value: 'live',
            overrideValue: 'live',
            defaultValue: 'fallback',
            defaultReferenceKey: 'parent',
            valueSource: HilosSettingTableRow::VALUE_SOURCE_OVERRIDE,
            resetDisabledReason: null,
        );
        $columnShown = static fn(string $collection, string $field): bool => true;
        $settingShown = static fn(string $key): bool => $key === 'open';

        $visible = ViewerFields::hide($row->toArray(), $fields, $columnShown, $settingShown);
        foreach ([
            HilosSettingTableRow::value => 'live',
            HilosSettingTableRow::overrideValue => 'live',
            HilosSettingTableRow::defaultValue => 'fallback',
            HilosSettingTableRow::defaultReferenceKey => 'parent',
            HilosSettingTableRow::resetDisabledReason => null,
        ] as $name => $expected) {
            $this->assertSame($expected, $visible[$name]);
        }

        $row->key = 'orphan';
        $hidden = ViewerFields::hide($row->toArray(), $fields, $columnShown, $settingShown);
        foreach ([
            HilosSettingTableRow::value,
            HilosSettingTableRow::overrideValue,
            HilosSettingTableRow::defaultValue,
            HilosSettingTableRow::defaultReferenceKey,
            HilosSettingTableRow::resetDisabledReason,
        ] as $name) {
            $this->assertSame(HiddenValue::mark(), $hidden[$name]);
        }
        $this->assertSame(
            [HilosSettingTableRow::key, HilosSettingTableRow::type, HilosSettingTableRow::valueSource, HilosSettingTableRow::valueOptions],
            ViewerFields::shownNames($fields, $columnShown),
        );
    }

    /**
     * A change the build threw for is named by the setting key it carries, so only the windows
     * holding that row freeze (HIL-1353).
     */
    public function testAChangeCarryingItsKeyIsNamedByIt(): void
    {
        $change = SourceChange::dbUpdated(HilosDbContext::settings, '7', [ObjectSetting::key => 'feature_flag']);

        $this->assertSame('feature_flag', new HilosSettingsTable()->rowKeyForSourceEvent($change));
    }

    public function testAChangeOfAnotherSourceNamesNoRow(): void
    {
        $change = SourceChange::dbUpdated(HilosDbContext::users, '7', [ObjectSetting::key => 'feature_flag']);

        $this->assertNull(new HilosSettingsTable()->rowKeyForSourceEvent($change));
    }

    /**
     * The build falls back to the source id when the change carries no key; a name cannot, because
     * the id standing in for a key is a guess.
     */
    public function testAChangeWithNoKeyAndNoNumericIdNamesNoRow(): void
    {
        $change = SourceChange::dbUpdated(HilosDbContext::settings, 'feature_flag', []);

        $this->assertNull(new HilosSettingsTable()->rowKeyForSourceEvent($change));
    }

    public function testAChangeWithNoKeyWhoseCollectionCannotBeReadNamesNoRow(): void
    {
        $db = Hilos::$db;
        Hilos::$db = null;
        try {
            $change = SourceChange::dbUpdated(HilosDbContext::settings, '7', []);

            $this->assertNull(new HilosSettingsTable()->rowKeyForSourceEvent($change));
        } finally {
            Hilos::$db = $db;
        }
    }
}
