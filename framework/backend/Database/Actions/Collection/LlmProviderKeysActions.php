<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Exception\ValueTooLongException;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Core\TruthSource\DbWriteGuard;
use Hilos\Core\TruthSource\Exception\CreateNotAllowedException;
use Hilos\Core\TruthSource\Exception\ExternalWriterException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\LlmProviderKey as EntityLlmProviderKey;
use Hilos\Database\Exception\Transaction\AnnouncementFailedException;
use Hilos\Database\Exception\Transaction\NestedTransactionRefusedException;
use Hilos\Database\Exception\Transaction\TransactionNotOpenException;
use Hilos\Database\Object\Collection\LlmProviderKeys as ObjectLlmProviderKeys;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\Object\Item\LlmProviderKey as ObjectLlmProviderKey;
use Hilos\Database\View\Item\LlmProviderKey;
use Hilos\LLM\Routing\LlmProvider;
use SensitiveParameter;
use Throwable;

/**
 * @extends DbActions<LlmProviderKey, ObjectLlmProviderKeys>
 * @property-read ObjectLlmProviderKeys $objectCollection
 */
class LlmProviderKeysActions extends DbActions
{
    private const int INSERT_AFFECTED_ROWS = 1;

    /**
     * Starts the first write. A concurrent insert can win, in which case this writes the replacement.
     * Use the item action when the provider row is already known to exist.
     *
     * @param LlmProvider $provider Remote provider
     * @param string $apiKey New private credential
     * @throws ValidationException When the provider has no API key
     * @throws ValueTooLongException When the value exceeds the storage limit
     * @throws CreateNotAllowedException When the owner refuses creation
     * @throws WriteNotAllowedException When the owner refuses replacement
     * @throws ExternalWriterException When the Entity declares an external writer
     * @throws DatabaseException When the connection, statement or transaction fails
     * @throws InvalidArgumentException When the DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException When a mirror subscriber fails
     * @throws ObjectGetIdStringNotImplementedException When the stored provider has no primary key
     * @throws AnnouncementFailedException When a committed announcement fails outside a handler
     * @throws NestedTransactionRefusedException When the caller already has an application transaction
     * @throws TransactionNotOpenException When the application transaction is lost before commit
     */
    public function createApiKey(LlmProvider $provider, #[SensitiveParameter] string $apiKey): void
    {
        ObjectLlmProviderKey::requireRemoteProvider($provider);
        ObjectLlmProviderKey::validateApiKeyLength($apiKey);
        $this->ensureCanCreate();
        DbWriteGuard::guardItemWrite(
            $this->objectCollection->getCollectionKey(),
            $provider->value,
            static fn (): array => [],
            TruthSourceOperation::Update,
        );

        $connectionIndex = EntityLlmProviderKey::getDatabase()->connectionIndex;
        // The transaction prevents a reconnect from repeating an insert as an update.
        Database::transactionStart($connectionIndex);
        try {
            $column = EntityLlmProviderKey::api_key;
            $affected = Database::sql(
                'INSERT INTO ' . EntityLlmProviderKey::getSqlTableName() . ' (`' . EntityLlmProviderKey::provider . '`, `' . $column . '`)'
                    . ' VALUES (?, UNHEX(?)) ON DUPLICATE KEY UPDATE `' . $column . '` = VALUES(`' . $column . '`)',
                [$provider->value, bin2hex($apiKey)],
                index: $connectionIndex,
            )->affectedRows();
            // MySQL reports 1 for an insert, 2 for a changed duplicate and 0 for an unchanged duplicate.
            $this->objectCollection->acceptApiKeyUpsert($provider->value, $affected === self::INSERT_AFFECTED_ROWS);
            Database::transactionCommit($connectionIndex);
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent($connectionIndex);
            if ($failure instanceof DatabaseException) {
                throw new DatabaseException('Could not write the LLM provider API key.');
            }
            throw $failure;
        }
    }
}
