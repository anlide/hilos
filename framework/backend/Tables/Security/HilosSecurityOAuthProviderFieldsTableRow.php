<?php

declare(strict_types=1);

namespace Hilos\Tables\Security;

use Hilos\Auth\OAuth\OAuthConfigField;
use Hilos\Core\Table\Row\AbstractTableRow;

/**
 * Backend row payload for the framework OAuth provider fields table (HIL-286).
 *
 * One row per {@see OAuthConfigField} of every declared provider; the provider screen
 * shows the rows of its own provider. A row carries the field's effective value and the
 * layer it came from; {@see value} is always null for the {@see secret} field, whose
 * {@see setState} says whether one is in force - the secret is replaced in Integrations,
 * never read back. The identity rides {@see rowKey}, never a field named `id`.
 *
 * {@see resetDisabledReason} is the full sentence the screen shows when it explains why a
 * field has no reset: nothing is stored for it in the database, and the sentence says whether
 * the value comes from the environment or nothing is set, never the value itself. It is null
 * only when the stored value is in force, which is the one case reset applies to.
 */
final class HilosSecurityOAuthProviderFieldsTableRow extends AbstractTableRow
{
    /** Payload key of the row identity: the provider key and the field name. */
    public const string rowKey = 'rowKey';

    public const string providerKey = 'providerKey';
    public const string field = 'field';
    public const string label = 'label';
    public const string type = 'type';
    public const string secret = 'secret';
    public const string value = 'value';
    public const string source = 'source';
    public const string setState = 'setState';

    public const string defaultValue = 'defaultValue';
    public const string defaultSource = 'defaultSource';
    public const string defaultSetState = 'defaultSetState';
    public const string resetDisabledReason = 'resetDisabledReason';

    /**
     * @param string $rowKey Row key: the provider key and the field name
     * @param string $providerKey Owning provider key
     * @param string $field Field name (an {@see OAuthConfigField} value)
     * @param string $label Human field label
     * @param string $type Value type (see SettingsCatalogConstants::TYPE_*)
     * @param bool $secret Whether the field is write-only
     * @param ?string $value Effective value, or null for the secret
     * @param string $source Layer the effective value comes from (db|env|default)
     * @param bool $setState Whether the effective value is non-empty
     * @param ?string $defaultValue Value without the DB override, or null for a secret
     * @param string $defaultSource Fallback layer (env|default)
     * @param bool $defaultSetState Whether the fallback value is non-empty
     * @param ?string $resetDisabledReason Why no stored value can be reset, or null when the stored value is in force
     */
    public function __construct(
        public string $rowKey,
        public string $providerKey,
        public string $field,
        public string $label,
        public string $type,
        public bool $secret,
        public ?string $value,
        public string $source,
        public bool $setState,
        public ?string $defaultValue,
        public string $defaultSource,
        public bool $defaultSetState,
        public ?string $resetDisabledReason,
    ) {
    }

    /**
     * Returns the stable table row key.
     *
     * @return string Row key
     */
    public function getRowKey(): string
    {
        return $this->rowKey;
    }

    /**
     * @return string Payload key the row key travels under
     */
    public static function keyField(): string
    {
        return self::rowKey;
    }

    /**
     * Serializes the row to the fields table payload shape.
     *
     * @return array<string, mixed> Row payload
     */
    public function toArray(): array
    {
        return [
            self::rowKey => $this->rowKey,
            self::providerKey => $this->providerKey,
            self::field => $this->field,
            self::label => $this->label,
            self::type => $this->type,
            self::secret => $this->secret,
            self::value => $this->value,
            self::source => $this->source,
            self::setState => $this->setState,
            self::defaultValue => $this->defaultValue,
            self::defaultSource => $this->defaultSource,
            self::defaultSetState => $this->defaultSetState,
            self::resetDisabledReason => $this->resetDisabledReason,
        ];
    }

    /**
     * Builds a fields row from raw table payload.
     *
     * @param array<string, mixed> $data Raw row payload
     * @return static Reconstructed fields table row
     */
    public static function fromArray(array $data): static
    {
        $value = $data[self::value] ?? null;
        $defaultValue = $data[self::defaultValue] ?? null;

        return new static(
            rowKey: (string) $data[self::rowKey],
            providerKey: (string) $data[self::providerKey],
            field: (string) $data[self::field],
            label: (string) $data[self::label],
            type: (string) $data[self::type],
            secret: (bool) $data[self::secret],
            value: is_string($value) ? $value : null,
            source: (string) $data[self::source],
            setState: (bool) $data[self::setState],
            defaultValue: is_string($defaultValue) ? $defaultValue : null,
            defaultSource: (string) $data[self::defaultSource],
            defaultSetState: (bool) $data[self::defaultSetState],
            resetDisabledReason: isset($data[self::resetDisabledReason]) ? (string) $data[self::resetDisabledReason] : null,
        );
    }
}
