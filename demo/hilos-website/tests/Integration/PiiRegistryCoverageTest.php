<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Tests\Integration;

use Demo\HilosWebsite\Hilos;
use Hilos\Backup\Anonymization\AnonymizationCoverageValidator;
use Hilos\Backup\Anonymization\AnonymizationSqlBuilder;
use Hilos\Backup\Anonymization\AnonymizationStartupGuard;
use Hilos\Backup\Anonymization\CatalogRestoreAnonymizer;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\LiveTableSchema;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Backup\BackupConstants;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Entity\Item\ChangeLogBatch;
use Hilos\Database\Entity\Item\ChangeLogReceipt;
use Hilos\Database\Entity\Item\Contact;
use Hilos\Database\Entity\Item\User;
use Hilos\Database\Schema\ChangeLogArchiveTablesWithoutEntity;
use Hilos\Utils\Helpers\TimeHelper;

/** Checks the backup verdicts against the schemas produced by the website's migrations. */
final class PiiRegistryCoverageTest extends IntegrationTestCase
{
    private const array CONNECTIONS = [
        DatabaseConnectionDefaults::PRIMARY_INDEX,
        ChangeLogDatabase::CONNECTION_INDEX,
    ];

    /** A fixed salt makes the generated statements reproducible. */
    private const string TEST_SALT = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

    /** Both migrated schemas must be present and pass the real coverage and compatibility checks. */
    public function testRegistryCoversBothLiveSchemas(): void
    {
        self::assertSame(self::CONNECTIONS, Database::getConfiguredIndices());
        self::assertSame(ChangeLogDatabase::configuredName(), Database::getConnectionConfig(ChangeLogDatabase::CONNECTION_INDEX)->database);

        $callerIndex = Database::getCurrentIndex();
        try {
            $primary = LiveSchemaReader::read(DatabaseConnectionDefaults::PRIMARY_INDEX);
            self::assertArrayHasKey(User::_table, $primary);
            self::assertArrayHasKey(Contact::_table, $primary);

            $journal = LiveSchemaReader::read(ChangeLogDatabase::CONNECTION_INDEX);
            self::assertArrayHasKey(ChangeLogReceipt::_table, $journal);
            self::assertArrayHasKey(ChangeLogBatch::_table, $journal);
            self::assertArrayHasKey(ChangeLogArchiveTablesWithoutEntity::RETURN_CHUNK_TABLE, $journal);

            $schemas = [
                DatabaseConnectionDefaults::PRIMARY_INDEX => $primary,
                ChangeLogDatabase::CONNECTION_INDEX => $journal,
            ];
            AnonymizationCoverageValidator::validateLiveSchema(PiiRegistry::collect(), $schemas);

            $anonymizer = CatalogRestoreAnonymizer::fromCatalog();
            $anonymizer->validateArchive(array_map(array_keys(...), $schemas));
            foreach (self::CONNECTIONS as $index) {
                $anonymizer->validateTargetSchema($index, Database::getConnectionConfig($index)->database);
            }
        } finally {
            Database::useConnection($callerIndex);
        }
    }

    /** Exercises the same startup entry point as the backup-enabled website daemon. */
    public function testStartupGuardAcceptsWebsiteSchemas(): void
    {
        self::assertTrue(Hilos::hasFeature(HilosFeature::BACKUP));
        AnonymizationStartupGuard::assertLiveSchemaClassified();
    }

    /** Executes each generated pass against a populated row and rolls back both connections. */
    public function testGeneratedPassRewritesRowsOnBothConnections(): void
    {
        $registry = PiiRegistry::collect();
        $builder = new AnonymizationSqlBuilder(self::TEST_SALT);
        $callerIndex = Database::getCurrentIndex();
        try {
            $primary = LiveSchemaReader::read(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $name = 'PII coverage probe';
            $readUser = 'SELECT `name` FROM `hilos_user` WHERE `id` = ?';
            Database::transactionStart();
            try {
                Database::sql('INSERT INTO `hilos_user` (`name`) VALUES (?)', [$name]);
                $userId = Database::lastInsertId();
                self::assertSame($name, Database::sql($readUser, [$userId])->field(User::name));

                self::runPass($registry, $builder, $primary);

                self::assertSame('User ' . $userId, Database::sql($readUser, [$userId])->field(User::name));
            } finally {
                Database::transactionRollback();
            }
            self::assertNull(Database::sql($readUser, [$userId])->firstRow());

            $journal = LiveSchemaReader::read(ChangeLogDatabase::CONNECTION_INDEX);
            $moment = TimeHelper::nowMs();
            $source = 'PII journal probe';
            $readReceipt = 'SELECT `source` FROM `hilos_change_log_receipt` WHERE `id` = ? AND `created_at` = ?';
            Database::transactionStart();
            try {
                Database::sql(
                    'INSERT INTO `hilos_change_log_receipt` (`created_at`, `channel`, `action`, `source`) VALUES (?, ?, ?, ?)',
                    [$moment, 'web', 'probe', $source],
                );
                $receiptKey = [Database::lastInsertId(), $moment];
                self::assertSame($source, Database::sql($readReceipt, $receiptKey)->field(ChangeLogReceipt::source));

                self::runPass($registry, $builder, $journal);

                self::assertSame(
                    BackupConstants::ANONYMIZATION_MASK,
                    Database::sql($readReceipt, $receiptKey)->field(ChangeLogReceipt::source),
                );
            } finally {
                Database::transactionRollback();
            }
            self::assertNull(Database::sql($readReceipt, $receiptKey)->firstRow());
        } finally {
            Database::useConnection($callerIndex);
        }
    }

    /**
     * Runs the builder in registry order, inside the caller's transaction on the schema's connection.
     *
     * @param array<string, LiveTableSchema> $schemas Live tables keyed by name
     */
    private static function runPass(PiiRegistry $registry, AnonymizationSqlBuilder $builder, array $schemas): void
    {
        $index = Database::getCurrentIndex();
        foreach ($registry->declaredTables($index) as $table) {
            if (!isset($schemas[$table])) {
                continue;
            }

            $statement = $registry->isPurged($index, $table)
                ? $builder->purgeStatement($table)
                : $builder->updateStatement($schemas[$table], $registry->strategiesFor($index, $table) ?? []);
            if ($statement !== null) {
                Database::sql($statement, tryReconnect: false);
            }
        }
    }
}
