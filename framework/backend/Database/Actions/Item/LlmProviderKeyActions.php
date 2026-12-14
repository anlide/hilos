<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Exception\ValueTooLongException;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Core\TruthSource\Exception\CreateNotAllowedException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Database\Actions\Exception\ObjectCollectionNullException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\Object\Item\LlmProviderKey as ObjectLlmProviderKey;
use Hilos\Database\View\Item\LlmProviderKey;
use SensitiveParameter;

/**
 * @extends DbActions<LlmProviderKey, ObjectLlmProviderKey>
 * @property-read ObjectLlmProviderKey $object
 */
class LlmProviderKeyActions extends DbActions
{
    /**
     * @param ?string $apiKey New credential or null to clear this row's override
     * @throws ValidationException When the provider has no API key
     * @throws ValueTooLongException When the value exceeds the storage limit
     * @throws ItemNotFoundForUpdateException When this Object has no stored row
     * @throws WriteNotAllowedException When the owner refuses the write
     * @throws CreateNotAllowedException When an unpersisted item has no create grant
     * @throws DatabaseException When the connection or write fails
     * @throws InvalidArgumentException When the DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException When a subscriber fails
     * @throws ObjectGetIdStringNotImplementedException When the stored provider has no primary key
     * @throws ObjectCollectionNullException When the item is detached from its collection
     */
    public function writeApiKey(#[SensitiveParameter] ?string $apiKey): void
    {
        $this->ensureCanWrite();
        $this->object->writeApiKey($apiKey);
    }

    /**
     * Clears a stored override and refuses a reset that has already happened.
     *
     * @throws ValidationException When the provider has no API key
     * @throws ItemNotFoundForUpdateException When there is no stored override to clear
     * @throws WriteNotAllowedException When the owner refuses the write
     * @throws CreateNotAllowedException When an unpersisted item has no create grant
     * @throws DatabaseException When the connection or write fails
     * @throws InvalidArgumentException When the DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException When a subscriber fails
     * @throws ObjectGetIdStringNotImplementedException When the stored provider has no primary key
     * @throws ObjectCollectionNullException When the item is detached from its collection
     */
    public function clearApiKeyOverride(): void
    {
        $this->ensureCanWrite();
        $this->object->clearApiKeyOverride();
    }
}
