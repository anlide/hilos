<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Tests\Fixtures\DatabaseFixtureScope;
use Hilos\Tests\Fixtures\TriggerSourceState;
use PHPUnit\Framework\Attributes\DataProvider;

/** A fixture can replace both test links without taking the incoming physical sessions with them. */
final class DatabaseFixtureScopeIntegrationTest extends FrameworkIntegrationTestCase
{
    /** @return array<string, array{bool, bool}> Open state of the second slot and outcome of the second connection */
    public static function connections(): array
    {
        return [
            'open' => [true, true],
            'closed' => [false, true],
            'second connection refused' => [true, false],
        ];
    }

    /**
     * @param bool $open Whether the secondary link is open at entry
     * @param bool $secondSucceeds Whether the temporary secondary schema exists
     */
    #[DataProvider('connections')]
    public function testPhysicalConnectionsAndSourceReturnAfterReplacement(bool $open, bool $secondSucceeds): void
    {
        $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Database::configure(1, $primary->host, $primary->user, $primary->password, $primary->database, $primary->port);
        Database::connect(1);
        $secondaryId = Database::sql('SELECT CONNECTION_ID() AS id', index: 1)->field('id');
        if (!$open) {
            Database::close(1);
        }
        Database::useConnection(1);
        $secondary = Database::getConnectionConfig(1);
        Database::registerDatabase('fixture_catalog', 1);
        $binding = Database::getDatabase('fixture_catalog');
        $primaryBinding = Database::getDatabase(DatabaseNames::PRIMARY);
        Database::sql("SET @fixture_note = 'incoming session'", index: DatabaseConnectionDefaults::PRIMARY_INDEX);
        $identity = 'SELECT CONNECTION_ID() AS id, @fixture_note AS note';
        $original = Database::sql($identity, index: DatabaseConnectionDefaults::PRIMARY_INDEX)->row();

        $source = new TriggerSourceState();
        try {
            JournalTriggerFiles::setPath(dirname(__DIR__) . '/Fixtures');
            CustomTriggerWriteColumnSource::publish([]);
            $snapshot = CustomTriggerWriteColumnSource::forWrite($primaryBinding);
            self::assertNotNull($snapshot);

            try {
                DatabaseFixtureScope::run(static function () use ($primary, $secondSucceeds, $identity, $original): void {
                    Database::configure(database: $primary->database, host: $primary->host, user: $primary->user,
                        password: $primary->password, port: $primary->port);
                    Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
                    $temporary = Database::sql($identity, index: DatabaseConnectionDefaults::PRIMARY_INDEX)->row();
                    self::assertNotSame($original['id'], $temporary['id']);
                    self::assertNull($temporary['note']);
                    $database = $secondSucceeds ? $primary->database : 'fixture_missing_secondary';
                    Database::configure(1, $primary->host, $primary->user, $primary->password, $database, $primary->port);
                    Database::connect(1);
                });
                self::assertTrue($secondSucceeds);
            } catch (DatabaseConnectionException $failure) {
                self::assertFalse($secondSucceeds);
                self::assertStringContainsString('fixture_missing_secondary', $failure->getMessage());
            }

            self::assertSame($primary, Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX));
            self::assertSame($secondary, Database::getConnectionConfig(1));
            self::assertSame($binding, Database::getDatabase('fixture_catalog'));
            self::assertSame(1, Database::getCurrentIndex());
            self::assertSame($open, Database::isConnected(1));
            if ($open) {
                self::assertSame($secondaryId, Database::sql('SELECT CONNECTION_ID() AS id')->field('id'));
            }
            self::assertSame($original, Database::sql($identity, index: DatabaseConnectionDefaults::PRIMARY_INDEX)->row());
            self::assertSame($snapshot, CustomTriggerWriteColumnSource::forWrite($primaryBinding));
        } finally {
            $source->restore();
        }
    }
}
