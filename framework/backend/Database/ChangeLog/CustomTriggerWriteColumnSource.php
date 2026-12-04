<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Database\Database;
use Hilos\Database\DatabaseBinding;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Exception\NamedDatabaseException;

/**
 * Holds the confirmation of the trigger files against this process's primary schema.
 *
 * @internal
 */
final class CustomTriggerWriteColumnSource
{
    public const string UNVERIFIED_WRITE_MESSAGE =
        'ORM cannot write to the primary database: the installed triggers have not been verified.';

    private static ?CustomTriggerWriteColumns $snapshot = null;
    private static bool $offlinePreparationAllowed = false;

    /**
     * Discards the snapshot on source changes, installation, or database replacement.
     * Also cancels any pending offline preparation.
     */
    public static function invalidate(): void
    {
        self::$snapshot = null;
        self::$offlinePreparationAllowed = false;
    }

    /**
     * Publishes the exact batch confirmed against the current primary catalog.
     *
     * @param array<array-key, CustomTriggerFile|JournalTriggerFile> $files Confirmed source files
     * @param array<string, CustomTriggerDeliveryKey|string> $deliveryKeys Confirmed physical target keys or refusals
     * @throws NamedDatabaseException When the primary binding has no physical identity
     */
    public static function publish(array $files, array $deliveryKeys = []): void
    {
        self::$snapshot = new CustomTriggerWriteColumns($files, $deliveryKeys);
        self::$offlinePreparationAllowed = false;
    }

    /**
     * Confirms and publishes the local snapshot at startup or after a replacement.
     *
     * @throws DatabaseException When the source or primary catalog cannot be confirmed
     */
    public static function verifyAndPublish(): void
    {
        self::invalidate();
        if (!JournalTriggerFiles::hasPath()) {
            return;
        }

        [$files, $deliveryKeys] = JournalTriggerInstaller::verifyWithDeliveryKeys();
        if (in_array(DatabaseConnectionDefaults::PRIMARY_INDEX, Database::getConfiguredIndices(), true)) {
            self::publish($files, $deliveryKeys);
        }
    }

    /**
     * Arms the first ORM write after the CLI has admitted an offline writer and connected it.
     */
    public static function allowOfflinePreparation(): void
    {
        self::$offlinePreparationAllowed = true;
    }

    /**
     * Prepares on the first actual primary ORM write of an admitted offline CLI command.
     *
     * @param DatabaseBinding $binding Physical target of the ORM write
     * @throws DatabaseException When the binding, source or primary catalog cannot be confirmed
     */
    public static function prepareOfflineForWrite(DatabaseBinding $binding): void
    {
        if (!self::$offlinePreparationAllowed || !JournalTriggerFiles::hasPath() || !self::isPrimary($binding)) {
            return;
        }

        self::invalidate();
        [$files, $deliveryKeys] = JournalTriggerInstaller::verifyWithDeliveryKeys(beforeOfflineWrite: true);
        self::publish($files, $deliveryKeys);
    }

    /**
     * Admits an actual ORM write, preparing the catalog on demand for an offline writer.
     *
     * @param DatabaseBinding $binding Physical target of the ORM write
     * @return ?CustomTriggerWriteColumns Confirmed snapshot, or null outside the configured primary source
     * @throws NamedDatabaseException When the binding or primary has no physical identity
     * @throws WriteNotAllowedException When the current primary source cannot be confirmed
     */
    public static function admitWrite(DatabaseBinding $binding): ?CustomTriggerWriteColumns
    {
        try {
            self::prepareOfflineForWrite($binding);
        } catch (DatabaseException $failure) {
            throw new WriteNotAllowedException(self::UNVERIFIED_WRITE_MESSAGE, previous: $failure);
        }

        return self::forWrite($binding);
    }

    /**
     * Reads the prepared snapshot at the ORM write boundary without querying the catalog.
     *
     * @param DatabaseBinding $binding Physical target of the ORM write
     * @return ?CustomTriggerWriteColumns Confirmed snapshot, or null outside the configured primary source
     * @throws NamedDatabaseException When the binding or primary has no physical identity
     * @throws WriteNotAllowedException When the current primary source has no confirmation
     */
    public static function forWrite(DatabaseBinding $binding): ?CustomTriggerWriteColumns
    {
        if (!JournalTriggerFiles::hasPath() || !self::isPrimary($binding)) {
            return null;
        }

        return self::$snapshot ?? throw new WriteNotAllowedException(self::UNVERIFIED_WRITE_MESSAGE);
    }

    /**
     * @param DatabaseBinding $binding Physical target of the ORM write
     * @return bool Whether the target uses the primary physical schema, including an alias
     * @throws NamedDatabaseException When the binding or primary has no physical identity
     */
    private static function isPrimary(DatabaseBinding $binding): bool
    {
        return $binding->schemaIndex === DatabaseConnectionDefaults::PRIMARY_INDEX
            || (in_array(DatabaseConnectionDefaults::PRIMARY_INDEX, Database::getConfiguredIndices(), true)
                && $binding->getIdentity() === Database::getDatabase(DatabaseNames::PRIMARY)->getIdentity());
    }
}
