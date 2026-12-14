<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Collection\LlmProviderKeys as EntityLlmProviderKeys;
use Hilos\Database\Entity\Item\LlmProviderKey as EntityLlmProviderKey;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\Object\Item\LlmProviderKey as ObjectLlmProviderKey;
use Hilos\Database\Object\Objects;
use Hilos\LLM\Routing\LlmProvider;

/**
 * @extends Objects<ObjectLlmProviderKey>
 * @method ObjectLlmProviderKey|null first()
 * @method ObjectLlmProviderKey|null last()
 * @method ObjectLlmProviderKey|null get(int|string|null $key)
 * @method ObjectLlmProviderKey|null offsetGet(mixed $offset)
 */
class LlmProviderKeys extends Objects
{
    public const string OBJECT_CLASS = ObjectLlmProviderKey::class;
    public const string ENTITY_COLLECTION_CLASS = EntityLlmProviderKeys::class;
    public const string COLLECTION_KEY = HilosDbContext::llmProviderKeys;

    /**
     * @param LlmProvider $provider Remote provider
     * @return ?string Exact fresh value, if this provider has a stored override
     * @throws ValidationException When the provider has no API key
     * @throws DatabaseException When storage cannot be read
     */
    public function readApiKey(LlmProvider $provider): ?string
    {
        ObjectLlmProviderKey::requireRemoteProvider($provider);

        return $this->readProviderRow($provider->value, [EntityLlmProviderKey::api_key])[EntityLlmProviderKey::api_key] ?? null;
    }

    /**
     * Registers and announces the branch taken by the database's atomic insert or replacement.
     *
     * @internal For the collection action that ran the SQL on this binding.
     * @param string $provider Confirmed stored provider
     * @param bool $created Whether the statement inserted the row
     * @throws DatabaseException When the Entity database cannot be resolved
     * @throws InvalidArgumentException When the DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException When a subscriber fails
     * @throws ObjectGetIdStringNotImplementedException When the stored row has no primary key
     */
    public function acceptApiKeyUpsert(string $provider, bool $created): void
    {
        $object = $created ? null : ($this->objects[$provider] ?? null);
        $object ??= $this->lazyLoadObject($provider) ?? throw new DatabaseException('Could not read the stored LLM provider row.');
        if ($created) {
            $this[$provider] = $object;
            $object->announceStoredCreation();
            return;
        }

        if (!isset($this->objects[$provider])) {
            $this->hydrate($provider, $object);
        }
        $object->announceApiKeyUpdate();
    }

    /**
     * @param int|string|null $key String provider primary key
     * @return ?ObjectLlmProviderKey Mapped row, without the credential
     * @throws DatabaseException When the provider row cannot be read
     */
    protected function lazyLoadObject(int|string|null $key): ?ObjectLlmProviderKey
    {
        if (!is_string($key)) {
            return null;
        }
        $entityClass = static::entityClass();
        $row = $this->readProviderRow($key, $entityClass::_columns);

        return $row === null ? null : static::OBJECT_CLASS::fromEntity($entityClass::fromRow($row));
    }

    /**
     * The private result must leave the connection's result cache as soon as the read ends.
     *
     * @param string $provider Primary key
     * @param list<string> $columns Declared Entity columns selected by the caller
     * @return ?array<string, mixed> Selected columns, or no row
     * @throws DatabaseException When storage cannot be read
     */
    private function readProviderRow(string $provider, array $columns): ?array
    {
        try {
            $entityClass = static::entityClass();
            $connectionIndex = $entityClass::getDatabase()->connectionIndex;
            $projection = implode(', ', array_map(static fn (string $column): string => "`{$column}`", $columns));
            $result = Database::sql(
                'SELECT ' . $projection . ' FROM ' . $entityClass::getSqlTableName()
                    . ' WHERE `' . EntityLlmProviderKey::provider . '` = ?',
                [$provider],
                index: $connectionIndex,
            );
            try {
                return $result->row();
            } finally {
                Database::nextResult($connectionIndex);
            }
        } catch (DatabaseException) {
            throw new DatabaseException('Could not read the LLM provider API key storage.');
        }
    }
}
