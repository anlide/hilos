<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Hilos\Core\Exception\ValidationException;
use Hilos\Database\Actions\Collection\LlmProviderKeysActions;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Collection\LlmProviderKeys as ObjectLlmProviderKeys;
use Hilos\Database\View\Item\LlmProviderKey;
use Hilos\LLM\Routing\LlmProvider;

/**
 * Array access uses the provider code. A row can exist without an override.
 *
 * @extends DbCollection<LlmProviderKey, ObjectLlmProviderKeys>
 * @method ObjectLlmProviderKeys|null getObjectCollection()
 * @method LlmProviderKey|null first()
 * @method LlmProviderKey|null last()
 * @method LlmProviderKey offsetGet(mixed $offset)
 * @property-read LlmProviderKeysActions $actions First write for a provider
 */
class LlmProviderKeys extends DbCollection
{
    public const string DB_ITEM_CLASS = LlmProviderKey::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectLlmProviderKeys::class;

    /**
     * Reads private server configuration from storage on each call.
     *
     * @param LlmProvider $provider Remote provider
     * @return ?string Stored override, or null for a missing row or SQL null
     * @throws ValidationException When the provider has no API key
     * @throws DatabaseException When storage cannot be read
     */
    public function readApiKey(LlmProvider $provider): ?string
    {
        return $this->objectCollection->readApiKey($provider);
    }
}
