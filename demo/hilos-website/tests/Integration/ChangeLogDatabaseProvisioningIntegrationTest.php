<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Tests\Integration;

use Demo\HilosWebsite\Database\Database;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Tests\Fixtures\DatabaseFixtureScope;

/**
 * Verifies MariaDB change-log database provisioning on the live test stand.
 *
 * Inspects INFORMATION_SCHEMA.SCHEMATA and SHOW GRANTS directly because server-level
 * MariaDB catalogs have no ORM entity in Hilos::$db.
 */
final class ChangeLogDatabaseProvisioningIntegrationTest extends IntegrationTestCase
{
    public function testPrimaryConnectionStaysSingleAndProvisionedJournalDatabaseIsAccessibleToAppUser(): void
    {
        Database::openConnections();
        self::assertSame([DatabaseConnectionDefaults::PRIMARY_INDEX], Database::getConfiguredIndices());

        $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        self::assertNotSame('root', $primary->user);

        $journal = ChangeLogDatabase::configuredName();
        self::assertSame(ChangeLogDatabase::name($primary->database), $journal);

        DatabaseFixtureScope::run(function () use ($primary, $journal): void {
            Database::configure(
                index: ChangeLogDatabase::CONNECTION_INDEX,
                host: $primary->host,
                user: $primary->user,
                password: $primary->password,
                database: $journal,
                port: $primary->port,
                charset: $primary->charset,
            );
            Database::connect(ChangeLogDatabase::CONNECTION_INDEX);
            self::assertSame(
                [DatabaseConnectionDefaults::PRIMARY_INDEX, ChangeLogDatabase::CONNECTION_INDEX],
                Database::getConfiguredIndices(),
            );

            Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
            try {
                Database::sql(
                    'SELECT SCHEMA_NAME, DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME '
                    . 'FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME IN (?, ?) ORDER BY SCHEMA_NAME',
                    [$primary->database, $journal],
                );
                $schemas = [];
                foreach (Database::rows() as $row) {
                    $schemas[$row['SCHEMA_NAME']] = [
                        'charset' => $row['DEFAULT_CHARACTER_SET_NAME'],
                        'collation' => $row['DEFAULT_COLLATION_NAME'],
                    ];
                }

                self::assertSame([
                    'charset' => 'utf8mb4',
                    'collation' => 'utf8mb4_0900_ai_ci',
                ], $schemas[$primary->database] ?? null);
                self::assertSame([
                    'charset' => 'utf8mb4',
                    'collation' => 'utf8mb4_0900_ai_ci',
                ], $schemas[$journal] ?? null);

                Database::sql('SHOW GRANTS FOR CURRENT_USER()');
                $grants = [];
                foreach (Database::rows() as $row) {
                    $grants[] = (string)array_values($row)[0];
                }

                $escapedJournal = str_replace(['_', '%'], ['\\_', '\\%'], $journal);
                $expectedGrantFragment = "ALL PRIVILEGES ON `{$escapedJournal}`.*";
                $matched = array_filter(
                    $grants,
                    static fn (string $grant): bool => str_contains($grant, $expectedGrantFragment),
                );
                self::assertNotEmpty(
                    $matched,
                    "Expected grant fragment '{$expectedGrantFragment}' in SHOW GRANTS output: " . implode('; ', $grants),
                );
            } finally {
                Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
            }
        }, ChangeLogDatabase::CONNECTION_INDEX);

        self::assertSame([DatabaseConnectionDefaults::PRIMARY_INDEX], Database::getConfiguredIndices());
        self::assertSame(DatabaseConnectionDefaults::PRIMARY_INDEX, Database::getCurrentIndex());
    }

    public function testUnprovisionedJournalDatabaseRefusesConnectionAndNamesMissingSchema(): void
    {
        $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $missing = ChangeLogDatabase::name('hilos-website-missing-provision');

        DatabaseFixtureScope::run(function () use ($primary, $missing): void {
            Database::configure(
                index: ChangeLogDatabase::CONNECTION_INDEX,
                host: $primary->host,
                user: $primary->user,
                password: $primary->password,
                database: $missing,
                port: $primary->port,
                charset: $primary->charset,
            );
            try {
                Database::connect(ChangeLogDatabase::CONNECTION_INDEX);
                self::fail('An unprovisioned journal database must not connect');
            } catch (DatabaseConnectionException $refusal) {
                self::assertStringContainsString($missing, $refusal->getMessage());
            }
        }, ChangeLogDatabase::CONNECTION_INDEX);

        self::assertSame([DatabaseConnectionDefaults::PRIMARY_INDEX], Database::getConfiguredIndices());
    }
}
