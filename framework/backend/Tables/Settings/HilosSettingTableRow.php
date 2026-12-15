<?php

declare(strict_types=1);

namespace Hilos\Tables\Settings;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Database\Object\Item\Setting as ObjectSetting;
use Hilos\Database\Settings\SettingsCatalogConstants;

/**
 * Backend row payload for the framework settings table.
 *
 * Whether a DB row backs the key is not on the wire, and does not need to be: a
 * cataloged key carries its own value in `overrideValue` or it is on its default,
 * and there is no third state — a setting row without a value does not exist.
 *
 * {@see resetDisabledReason} is the full sentence the screen shows when it explains why
 * the row has no reset: a key on its default or reference has no override to reset. It
 * is null for an override and an orphan, which is the same split the screen draws
 * between a key with a value of its own and a key without one.
 */
final class HilosSettingTableRow extends AbstractTableRow
{
    public const string VALUE_SOURCE_DEFAULT = 'default';
    public const string VALUE_SOURCE_REFERENCE = 'reference';
    public const string VALUE_SOURCE_OVERRIDE = 'override';
    public const string VALUE_SOURCE_ORPHAN = 'orphan';

    public const string id = ObjectSetting::id;
    public const string key = ObjectSetting::key;
    public const string type = ObjectSetting::type;
    public const string value = ObjectSetting::value;
    public const string overrideValue = 'overrideValue';
    public const string defaultValue = 'defaultValue';
    public const string defaultReferenceKey = 'defaultReferenceKey';
    public const string valueSource = 'valueSource';
    public const string resetDisabledReason = 'resetDisabledReason';
    public const string valueOptions = 'valueOptions';

    /** @param ?list<array{value: string, label: string}> $valueOptions Public choices from the catalog */
    public function __construct(
        public ?int $id,
        public string $key,
        public string $type,
        public ?string $value,
        public ?string $overrideValue,
        public ?string $defaultValue,
        public ?string $defaultReferenceKey,
        public string $valueSource,
        public ?string $resetDisabledReason,
        public ?array $valueOptions = null,
    ) {
    }

    /**
     * Returns the stable row key used by the settings table.
     *
     * Settings rows are keyed by the setting key instead of the numeric DB id.
     */
    public function getRowKey(): string
    {
        return $this->key;
    }

    /**
     * @return string Payload key the row key travels under
     */
    public static function keyField(): string
    {
        return self::key;
    }

    /**
     * Serializes the row to the settings table payload shape.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            self::id => $this->id,
            self::key => $this->key,
            self::type => $this->type,
            self::value => $this->value,
            self::overrideValue => $this->overrideValue,
            self::defaultValue => $this->defaultValue,
            self::defaultReferenceKey => $this->defaultReferenceKey,
            self::valueSource => $this->valueSource,
            self::resetDisabledReason => $this->resetDisabledReason,
            ...($this->valueOptions === null ? [] : [self::valueOptions => $this->valueOptions]),
        ];
    }

    /**
     * Builds a settings row from raw table payload.
     *
     * @param array<string, mixed> $data Raw row payload
     * @throws InvalidFormatException When the public value options are present as a non-array
     */
    public static function fromArray(array $data): static
    {
        return new static(
            id: isset($data[self::id]) ? (int) $data[self::id] : null,
            key: (string) $data[self::key],
            type: (string) ($data[self::type] ?? SettingsCatalogConstants::TYPE_STRING),
            value: isset($data[self::value]) ? (string) $data[self::value] : null,
            overrideValue: isset($data[self::overrideValue]) ? (string) $data[self::overrideValue] : null,
            defaultValue: isset($data[self::defaultValue]) ? (string) $data[self::defaultValue] : null,
            defaultReferenceKey: isset($data[self::defaultReferenceKey]) ? (string) $data[self::defaultReferenceKey] : null,
            valueSource: (string) ($data[self::valueSource] ?? self::VALUE_SOURCE_ORPHAN),
            resetDisabledReason: isset($data[self::resetDisabledReason]) ? (string) $data[self::resetDisabledReason] : null,
            valueOptions: self::optionalArray($data, self::valueOptions),
        );
    }
}
