<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Database\PhpType;
use SensitiveParameter;

/**
 * The durable override of a remote LLM provider. A null value leaves the provider at its default.
 *
 * @object-exclude api_key
 */
class LlmProviderKey extends Entity
{
    public const string provider = 'provider';
    public const string api_key = 'api_key';

    public const string _table = 'hilos_llm_provider_key';
    public const string _primary = self::provider;
    public const array _columns = [self::provider];
    public const array _types = [self::provider => PhpType::STRING->value];
    public const string _setVia = Entity::SET_STANDALONE;
    public const bool _setRoot = false;
    public const array _journalSecrets = [self::api_key];
    public const array _pii = [self::api_key => AnonymizationStrategy::NULLIFY];
    public const array _piiNotPersonal = [self::provider];

    public string $provider;

    /**
     * Generic Entity loads select all columns. Keep the private value out of the saved-row snapshot as well.
     *
     * @param array<string, mixed> $row Storage row
     */
    protected function setRelatedData(#[SensitiveParameter] array $row): void
    {
        unset($row[self::api_key]);
        parent::setRelatedData($row);
    }
}
