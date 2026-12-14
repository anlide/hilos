<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Exception\ValueTooLongException;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Core\TruthSource\DbWriteGuard;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\LlmProviderKey as EntityLlmProviderKey;
use Hilos\Database\Exception\PropertyNotAccessibleException;
use Hilos\Database\Object\Collection\LlmProviderKeys as ObjectLlmProviderKeys;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\LLM\Routing\LlmProvider;
use SensitiveParameter;

/**
 * @extends Object_<EntityLlmProviderKey>
 * @property-read string $provider Remote provider code
 */
class LlmProviderKey extends Object_
{
    public const string ENTITY_CLASS = EntityLlmProviderKey::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectLlmProviderKeys::class;

    private const int MAX_API_KEY_BYTES = 4096;

    /**
     * @param ?LlmProvider $provider Provider to which the credential belongs
     * @throws ValidationException When the provider has no API key
     */
    public static function requireRemoteProvider(?LlmProvider $provider): void
    {
        if ($provider?->apiKeyEnv() === null) {
            throw new ValidationException('Only remote LLM providers can have a stored API key.');
        }
    }

    /**
     * @param ?string $apiKey New credential or SQL null
     * @throws ValueTooLongException When the credential exceeds the storage limit in bytes
     */
    public static function validateApiKeyLength(#[SensitiveParameter] ?string $apiKey): void
    {
        if ($apiKey !== null && strlen($apiKey) > self::MAX_API_KEY_BYTES) {
            throw new ValueTooLongException('An LLM provider API key may contain at most ' . self::MAX_API_KEY_BYTES . ' bytes.');
        }
    }

    /**
     * @param string $property Mapped field name
     * @return mixed Mapped value or inherited property
     * @throws DatabaseException When the Object is misconfigured
     * @throws PropertyNotAccessibleException When the property is not mapped
     */
    public function __get(string $property): mixed
    {
        return match ($property) {
            EntityLlmProviderKey::provider => $this->entity->provider,
            default => parent::__get($property),
        };
    }

    /**
     * @param ?string $apiKey New credential or null to clear the existing override
     * @throws ValidationException When the provider has no API key
     * @throws ValueTooLongException When the value exceeds the storage limit
     * @throws ItemNotFoundForUpdateException When this Object has no stored row
     * @throws WriteNotAllowedException When the owner guard refuses the write
     * @throws DatabaseException When storage cannot complete the write
     * @throws InvalidArgumentException When the DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException When a subscriber fails
     * @throws ObjectGetIdStringNotImplementedException When the stored provider has no primary key
     */
    public function writeApiKey(#[SensitiveParameter] ?string $apiKey): void
    {
        self::validateApiKeyLength($apiKey);
        $this->persistApiKey($apiKey, requireOverride: false);
    }

    /**
     * @throws ValidationException When the provider has no API key
     * @throws ItemNotFoundForUpdateException When there is no stored override to clear
     * @throws WriteNotAllowedException When the owner guard refuses the write
     * @throws DatabaseException When storage cannot complete the write
     * @throws InvalidArgumentException When the DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException When a subscriber fails
     * @throws ObjectGetIdStringNotImplementedException When the stored provider has no primary key
     */
    public function clearApiKeyOverride(): void
    {
        $this->persistApiKey(null, requireOverride: true);
    }

    /**
     * @internal Announces only the provider after the targeted SQL has succeeded.
     * @throws DatabaseException When the Entity database cannot be resolved
     * @throws InvalidArgumentException When the DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException When a subscriber fails
     * @throws ObjectGetIdStringNotImplementedException When the stored provider has no primary key
     */
    public function announceApiKeyUpdate(): void
    {
        $this->announceUnmappedUpdate();
    }

    /**
     * @param ?string $apiKey Validated credential or null to clear the override
     * @param bool $requireOverride Whether the write requires a currently stored key
     * @throws ValidationException When the provider has no API key
     * @throws ItemNotFoundForUpdateException When the row or required override is absent
     * @throws WriteNotAllowedException When the owner guard refuses the write
     * @throws DatabaseException When storage cannot complete the write
     * @throws InvalidArgumentException When the DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException When a subscriber fails
     * @throws ObjectGetIdStringNotImplementedException When the stored provider has no primary key
     */
    private function persistApiKey(#[SensitiveParameter] ?string $apiKey, bool $requireOverride): void
    {
        if (!$this->isRelated()) {
            throw new ItemNotFoundForUpdateException('The LLM provider key row is not stored.');
        }
        self::requireRemoteProvider(LlmProvider::tryFrom($this->entity->provider));

        DbWriteGuard::guardItemWrite(
            static::getCollectionKey(),
            $this->entity->provider,
            $this->touchedSetKeys(...),
            TruthSourceOperation::Update,
        );
        try {
            $connectionIndex = $this->entity::getDatabase()->connectionIndex;
            Database::assertCanWrite($connectionIndex);
            $query = 'UPDATE ' . $this->entity::getSqlTableName() . ' SET `' . EntityLlmProviderKey::api_key . '` = UNHEX(?)'
                . ' WHERE `' . EntityLlmProviderKey::provider . '` = ?';
            if ($requireOverride) {
                $query .= ' AND `' . EntityLlmProviderKey::api_key . '` IS NOT NULL';
            }
            Database::sql(
                $query,
                [$apiKey === null ? null : bin2hex($apiKey), $this->entity->provider],
                index: $connectionIndex,
            );
            if ($requireOverride && Database::affectedRows($connectionIndex) !== 1) {
                throw new ItemNotFoundForUpdateException('The LLM provider key override is no longer stored.');
            }
        } catch (DatabaseException) {
            throw new DatabaseException('Could not write the LLM provider API key.');
        }

        $this->announceApiKeyUpdate();
    }
}
