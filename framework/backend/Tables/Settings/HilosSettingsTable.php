<?php

declare(strict_types=1);

namespace Hilos\Tables\Settings;

use Hilos\AdminViewMode\WireField;
use Hilos\Core\Browser\Config\BrowserTableConfigKey;
use Hilos\Core\Browser\Config\BrowserTableFieldKey;
use Hilos\Core\Browser\Config\BrowserSourceKey;
use Hilos\Core\Browser\Config\BrowserSourceType;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\Exception\TableSearchNotSupportedException;
use Hilos\Core\Table\Exception\TableSearchFieldUnknownException;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\Definition\SelfSnapshotTable;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableRowMutationDTO;
use Hilos\Core\Table\DTO\TableSnapshotDTO;
use Hilos\Core\Table\Exception\TableRowKeyMissingException;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Item\Setting as ObjectSetting;
use Hilos\Database\Settings\Exception\SettingAccessorUnavailableException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\View\Collection\Settings as DbCollectionSettings;
use Hilos\Database\View\Item\Setting as ViewSetting;
use Hilos\Hilos;
use Hilos\Tables\Settings\Actions\HilosSettingItemActions;
use Hilos\Tables\Settings\Actions\HilosSettingsTableActions;
use Throwable;

/**
 * Table definition that merges settings catalog metadata with persisted rows.
 *
 * The catalog is bound once to the settings facade (Hilos::$setting); this table
 * reads it back through the accessor instead of importing a project catalog.
 */
final class HilosSettingsTable extends TableDefinition implements SelfSnapshotTable
{
    /** Canonical table key under which a project registers this table in its TableContext. */
    public const string TABLE = 'settings';

    public const array BROWSER = [
        BrowserTableConfigKey::SOURCES => [
            self::DB_SETTINGS_SOURCE,
        ],
        BrowserTableConfigKey::ROWS => [
            [
                BrowserTableFieldKey::SOURCE => self::DB_SETTINGS_SOURCE,
                BrowserTableFieldKey::ROW_KEY => ObjectSetting::key,
                BrowserTableFieldKey::FIELDS => [
                    ObjectSetting::id => HilosSettingTableRow::id,
                    ObjectSetting::key => HilosSettingTableRow::key,
                    ObjectSetting::type => HilosSettingTableRow::type,
                    ObjectSetting::value => HilosSettingTableRow::overrideValue,
                ],
                BrowserTableFieldKey::COMPUTED => [
                    HilosSettingTableRow::value,
                    HilosSettingTableRow::defaultValue,
                    HilosSettingTableRow::defaultReferenceKey,
                    HilosSettingTableRow::valueSource,
                    HilosSettingTableRow::resetDisabledReason,
                    HilosSettingTableRow::valueOptions,
                ],
            ],
        ],
    ];

    private const array DB_SETTINGS_SOURCE = [
        BrowserSourceKey::TYPE => BrowserSourceType::DB,
        BrowserSourceKey::KEY => HilosDbContext::settings,
    ];

    /**
     * Declares how many rows the first window of the settings table carries.
     *
     * @return int Rows the first window carries
     */
    public function windowSize(): int
    {
        return 10;
    }

    /**
     * Declares the order the first window of the settings table runs in.
     *
     * @return ?TableSortOrderDTO First window ordered by key ascending
     */
    public function defaultSort(): ?TableSortOrderDTO
    {
        return TableSortOrderDTO::of(new TableSortDTO(HilosSettingTableRow::key));
    }

    /**
     * Builds a settings table row mutation from a settings DB source change.
     *
     * @param SourceChange $change Settings source change
     * @return ?TableRowMutationDTO Settings row mutation, or null when the change does not affect this table
     * @throws DatabaseException When persisted settings or referenced defaults cannot be read
     * @throws SettingException When catalog default metadata is invalid
     */
    public function buildMutationForSourceEvent(SourceChange $change): ?TableRowMutationDTO
    {
        if ($change->sourceKey !== HilosDbContext::settings) {
            return null;
        }

        $key = $this->settingKeyFromSourceChange($change);
        if ($key === '') {
            return null;
        }

        $row = $this->rowForKey($key);
        if ($row === null) {
            return $this->mutation(TableMutationType::Delete, $key);
        }

        return $this->mutation(
            $change->mutationType === TableMutationType::Delete ? TableMutationType::Update : $change->mutationType,
            $key,
            $row,
        );
    }

    /**
     * Names the settings row a settings DB source change is about, without building it.
     *
     * Only a key that was read names a row: the one the change carries, or the one the collection
     * gives for its numeric id. The build falls back to the source id when neither answers, and that
     * fallback is a guess, so here it is "cannot say". A collection that cannot be read is "cannot
     * say" too.
     *
     * @param SourceChange $change Source change the table failed to build a mutation for
     * @return ?string Setting key of the row the change touches, or null when this table cannot say
     */
    public function rowKeyForSourceEvent(SourceChange $change): ?string
    {
        if ($change->sourceKey !== HilosDbContext::settings) {
            return null;
        }

        try {
            $key = $this->knownSettingKey($change);
        } catch (Throwable) {
            return null;
        }

        return $key === '' ? null : $key;
    }

    /**
     * Builds the current table row for a setting key.
     *
     * Catalog keys without a persisted setting return their placeholder row.
     * Unknown uncataloged keys return null so browser state can delete orphan rows.
     *
     * @param string $key Setting key
     * @return ?HilosSettingTableRow Current settings table row, or null when the key is not visible
     * @throws DatabaseException When persisted settings or referenced defaults cannot be read
     * @throws SettingException When catalog default metadata is invalid
     */
    public function rowForKey(string $key): ?HilosSettingTableRow
    {
        if ($key === '') {
            return null;
        }

        $setting = $this->settingsCollection()[$key] ?? null;
        if ($setting !== null) {
            return $this->rowFromSetting($setting);
        }

        $catalog = $this->settingsAccessor()->catalog();
        if (!isset($catalog[$key])) {
            return null;
        }

        return $this->rowFromCatalogEntry($key, $catalog[$key]);
    }

    /**
     * Builds the settings table row from a persisted setting item.
     *
     * @param ViewSetting $setting Persisted setting DB item
     * @return HilosSettingTableRow Settings table row payload
     * @throws DatabaseException When a referenced persisted default cannot be read
     * @throws SettingException When catalog default metadata is invalid
     */
    public function rowFromSetting(ViewSetting $setting): HilosSettingTableRow
    {
        $catalog = $this->settingsAccessor()->catalog();
        if (!isset($catalog[$setting->key])) {
            return new HilosSettingTableRow(
                id: $setting->id,
                key: $setting->key,
                type: $setting->type,
                value: $setting->value,
                overrideValue: $setting->value,
                defaultValue: null,
                defaultReferenceKey: null,
                valueSource: HilosSettingTableRow::VALUE_SOURCE_ORPHAN,
                resetDisabledReason: null,
            );
        }

        $type = $catalog[$setting->key][SettingsCatalogConstants::CATALOG_ENTRY_TYPE]
            ?? SettingsCatalogConstants::TYPE_STRING;
        $defaultValue = $this->serializeValue($this->settingsAccessor()->defaultValueFor($setting->key), $type);
        $defaultReferenceKey = $this->settingsAccessor()->defaultReferenceKeyFor($setting->key);
        $overrideValue = $setting->value;
        $valueSource = $overrideValue !== null
            ? HilosSettingTableRow::VALUE_SOURCE_OVERRIDE
            : ($defaultReferenceKey !== null
                ? HilosSettingTableRow::VALUE_SOURCE_REFERENCE
                : HilosSettingTableRow::VALUE_SOURCE_DEFAULT);

        return new HilosSettingTableRow(
            id: $setting->id,
            key: $setting->key,
            type: $type,
            value: $overrideValue ?? $defaultValue,
            overrideValue: $overrideValue,
            defaultValue: $defaultValue,
            defaultReferenceKey: $defaultReferenceKey,
            valueSource: $valueSource,
            resetDisabledReason: self::resetDisabledReason($valueSource),
            valueOptions: $catalog[$setting->key][SettingsCatalogConstants::CATALOG_ENTRY_VALUE_OPTIONS] ?? null,
        );
    }

    /**
     * Serializes one settings row into its internal browser-row envelope.
     *
     * The DB id is dropped from the slot: the frontend normalizer treats any slot
     * carrying a non-null id as a referenced entity, but settings rows are
     * page-scoped, keyed by the setting key, and carry a nullable id (catalog
     * placeholders have none). Nothing replaces it: the screen asks `overrideValue`
     * whether the key carries a value of its own, not whether a row backs it.
     *
     * @param AbstractTableRow $row Settings table row from this table's snapshot or mutation
     * @return array{rowKey: int|string, sources: array<string, mixed>} Internal browser-row envelope
     * @throws TableRowKeyMissingException When the row is a placeholder and carries no key
     */
    public function browserRow(AbstractTableRow $row): array
    {
        $slot = $row->toArray();
        unset($slot[HilosSettingTableRow::id]);

        return [
            BrowserPageSignalData::rowKey => $row->requireRowKey(),
            BrowserPageSignalData::sources => [
                HilosDbContext::settings => $slot,
            ],
        ];
    }

    /**
     * Declares where each field of a settings row comes from, for a viewer of the admin view mode (HIL-1250).
     *
     * Key and type come from the settings collection columns (Setting._piiNotPersonal); valueSource is computed;
     * value and overrideValue come from the value column (hidden by MASK verdict); defaultValue and defaultReferenceKey
     * are omitted and hidden, as defaults are also setting values and all setting values are hidden from viewers (HIL-1258).
     * resetDisabledReason follows the same key's verdict as value: the sentence is about where the value stands.
     * valueOptions carries public catalog choices.
     *
     * @return array<string, WireField>
     */
    public function wireFields(): array
    {
        return [
            HilosSettingTableRow::key => WireField::column(
                HilosDbContext::settings,
                ObjectSetting::key,
            ),
            HilosSettingTableRow::type => WireField::column(
                HilosDbContext::settings,
                ObjectSetting::type,
            ),
            HilosSettingTableRow::valueSource => WireField::notPersonal(),
            HilosSettingTableRow::valueOptions => WireField::notPersonal(),
            HilosSettingTableRow::value => WireField::settingFrom(HilosSettingTableRow::key),
            HilosSettingTableRow::overrideValue => WireField::settingFrom(HilosSettingTableRow::key),
            HilosSettingTableRow::defaultValue => WireField::settingFrom(HilosSettingTableRow::key),
            HilosSettingTableRow::defaultReferenceKey => WireField::settingFrom(HilosSettingTableRow::key),
            HilosSettingTableRow::resetDisabledReason => WireField::settingFrom(HilosSettingTableRow::key),
        ];
    }

    /**
     * Queries settings by merging catalog entries with DB rows.
     *
     * For each catalog key, the row contains the DB value when present or a
     * placeholder with the configured default. DB keys missing from the catalog
     * are appended as orphan rows.
     *
     * @param TableQueryDTO $query Table query parameters
     * @return TableSnapshotDTO Settings table snapshot
     * @throws DatabaseException When settings rows or referenced defaults cannot be read
     * @throws SettingException When catalog default metadata is invalid
     * @throws TableSearchNotSupportedException When a term arrives and this table declares no searchable fields
     * @throws TableSearchFieldUnknownException When a declared field is carried by no row of the set
     */
    protected function query(TableQueryDTO $query): TableSnapshotDTO
    {
        $catalog = $this->settingsAccessor()->catalog();
        $dbByKey = $this->buildDbByKey();

        $rows = [];
        foreach ($catalog as $key => $entry) {
            if (isset($dbByKey[$key])) {
                $rows[] = $this->rowFromSetting($dbByKey[$key])->toArray();
            } else {
                $rows[] = $this->rowFromCatalogEntry($key, $entry)->toArray();
            }
        }

        foreach ($this->settingsCollection()->getOrphans($catalog) as $orphan) {
            $rows[] = $this->rowFromSetting($orphan)->toArray();
        }

        return $this->filterInMemory($rows, $query);
    }

    /**
     * Declares the settings list's sortable columns, which here are the row payload keys themselves.
     *
     * The rows are ordered in PHP by the in-memory filter, where a field name is an array key and
     * no identifier is built out of it; the map is still declared, because it is the gate that keeps
     * a window from ordering by a name this table does not sort by.
     *
     * @return array<string, string> Wire row fields mapped to the payload keys they order by
     */
    protected function sortableFields(): array
    {
        return [
            HilosSettingTableRow::key => HilosSettingTableRow::key,
            HilosSettingTableRow::value => HilosSettingTableRow::value,
            HilosSettingTableRow::type => HilosSettingTableRow::type,
            HilosSettingTableRow::valueSource => HilosSettingTableRow::valueSource,
        ];
    }

    /**
     * Declares what a settings row is searched by: its key, and the value standing against it.
     *
     * @return array<string, string> Searched fields mapped to themselves, these rows being searched in memory
     */
    protected function searchableFields(): array
    {
        return [
            HilosSettingTableRow::key => HilosSettingTableRow::key,
            HilosSettingTableRow::value => HilosSettingTableRow::value,
        ];
    }

    /**
     * Configures the row shape and actions used by the settings table.
     */
    protected function init(): void
    {
        $this->setRowClass(HilosSettingTableRow::class);
        $this->setActionsClass(HilosSettingsTableActions::class);
        $this->setItemActionsClass(HilosSettingItemActions::class);
    }

    /**
     * Builds an index of persisted setting rows by setting key.
     *
     * @return array<string, ViewSetting>
     * @throws DatabaseException When settings query execution fails
     */
    private function buildDbByKey(): array
    {
        $result = [];
        $settings = $this->settingsCollection()->queryPageItems(new TableQueryDTO());
        foreach ($settings[TableConstants::RESULT_KEY_ROWS] as $setting) {
            $result[$setting->key] = $setting;
        }
        return $result;
    }

    /**
     * Resolves the settings key from a DB source change.
     *
     * @param SourceChange $change Settings source change
     * @return string Setting key, or an empty string when it cannot be resolved
     */
    private function settingKeyFromSourceChange(SourceChange $change): string
    {
        try {
            return $this->knownSettingKey($change) ?? $change->sourceId;
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * Reads the settings key a DB source change is known to be about, from the change or by its id.
     *
     * Known means read, never guessed: the key the change carries, or the key of the persisted
     * setting its numeric id names. The source id standing in for a key is the build's own fallback
     * ({@see self::settingKeyFromSourceChange()}) and is not a key anyone has read.
     *
     * @param SourceChange $change Settings source change
     * @return ?string Setting key, or null when neither the change nor the collection names one
     * @throws DatabaseException When the settings collection cannot be read
     */
    private function knownSettingKey(SourceChange $change): ?string
    {
        $key = $change->row[ObjectSetting::key] ?? null;
        if (is_string($key) || is_int($key)) {
            return (string) $key;
        }
        if (!ctype_digit($change->sourceId)) {
            return null;
        }

        return ($this->settingsCollection()[(int) $change->sourceId] ?? null)?->key;
    }

    /**
     * Creates a frontend row for a catalog key that has no persisted DB row.
     *
     * @param string $key Setting key from the catalog
     * @param array<string, mixed> $entry Catalog entry
     * @return HilosSettingTableRow Placeholder settings table row
     * @throws DatabaseException When a referenced persisted default cannot be read
     * @throws SettingException When catalog default metadata is invalid
     */
    private function rowFromCatalogEntry(string $key, array $entry): HilosSettingTableRow
    {
        $type = $entry[SettingsCatalogConstants::CATALOG_ENTRY_TYPE] ?? SettingsCatalogConstants::TYPE_STRING;
        $defaultValue = $this->serializeValue($this->settingsAccessor()->defaultValueFor($key), $type);
        $defaultReferenceKey = $this->settingsAccessor()->defaultReferenceKeyFor($key);
        $valueSource = $defaultReferenceKey !== null
            ? HilosSettingTableRow::VALUE_SOURCE_REFERENCE
            : HilosSettingTableRow::VALUE_SOURCE_DEFAULT;

        return new HilosSettingTableRow(
            id: null,
            key: $key,
            type: $type,
            value: $defaultValue,
            overrideValue: null,
            defaultValue: $defaultValue,
            defaultReferenceKey: $defaultReferenceKey,
            valueSource: $valueSource,
            resetDisabledReason: self::resetDisabledReason($valueSource),
            valueOptions: $entry[SettingsCatalogConstants::CATALOG_ENTRY_VALUE_OPTIONS] ?? null,
        );
    }

    /**
     * Says why a settings row with this value source has no reset, in the words the screen shows.
     *
     * A key on its default or on a reference has no override, so there is nothing to reset. An
     * override can be reset; an orphan is deleted rather than reset and is not told a reason here.
     * The sentence names neither the value nor the referenced key, so it says nothing the value
     * columns would not.
     *
     * @param string $valueSource Value source of the row (HilosSettingTableRow::VALUE_SOURCE_*)
     * @return ?string Full sentence why reset is unavailable, or null when this refusal does not apply
     */
    private static function resetDisabledReason(string $valueSource): ?string
    {
        return match ($valueSource) {
            HilosSettingTableRow::VALUE_SOURCE_DEFAULT
                => 'This setting already uses its default value, so there is no override to reset.',
            HilosSettingTableRow::VALUE_SOURCE_REFERENCE
                => 'This setting already takes its default from another setting, so there is no override to reset.',
            default => null,
        };
    }

    /**
     * Serializes a value for display in the settings table.
     *
     * @param mixed $value Setting value
     * @param string $type Setting type
     * @return ?string Serialized display value
     */
    private function serializeValue(mixed $value, string $type): ?string
    {
        return match ($type) {
            SettingsCatalogConstants::TYPE_INTEGER => (string)(int)$value,
            SettingsCatalogConstants::TYPE_FLOAT => (string)(float)$value,
            SettingsCatalogConstants::TYPE_BOOLEAN => (string)(int)(bool)$value,
            default => is_scalar($value) ? (string)$value : null,
        };
    }

    /**
     * Returns the framework settings DB collection through the narrowed context.
     *
     * @return DbCollectionSettings Settings DB collection
     * @throws DatabaseException When the active database context is not a HilosDbContext
     */
    private function settingsCollection(): DbCollectionSettings
    {
        $db = Hilos::$db;
        if (!$db instanceof HilosDbContext) {
            throw new DatabaseException('Settings table requires a HilosDbContext database context');
        }

        return $db->settings;
    }

    /**
     * Returns the catalog-backed settings accessor through the facade.
     *
     * @return SettingsAccessor Settings accessor
     * @throws SettingAccessorUnavailableException When the settings accessor is not initialized
     */
    private function settingsAccessor(): SettingsAccessor
    {
        return Hilos::$setting
            ?? throw new SettingAccessorUnavailableException('Settings accessor is not initialized');
    }
}
