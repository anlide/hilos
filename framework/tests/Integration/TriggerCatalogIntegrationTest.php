<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\EnvConstants;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;
use Hilos\Tests\Fixtures\DatabaseFixtureScope;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerCatalog;
use mysqli;

/** Exercises exact trigger replay on the real MariaDB catalog. */
final class TriggerCatalogIntegrationTest extends FrameworkIntegrationTestCase
{
    /** Restoring one trigger preserves its surviving sibling and the session's input settings. */
    public function testFullAndScopedReplayPreserveDefinitionContextAndExecutionOrder(): void
    {
        $index = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $config = Database::getConnectionConfig($index);
        $password = Hilos::$env[EnvConstants::DB_ROOT_PASSWORD]->string();
        $schema = 'hilos-trigger-catalog-' . bin2hex(random_bytes(6));
        $identifier = ChangeLogDatabase::identifier($schema);
        $control = new mysqli($config->host, 'root', $password, 'information_schema', $config->port, $config->socket);
        $created = false;
        FixtureCleanup::run(
            function () use ($index, $control, $identifier, $schema, $config, $password, &$created): void {
                $control->query('CREATE DATABASE ' . $identifier . ' ' . DatabaseConnectionDefaults::createDatabaseCharsetClause());
                $created = true;
                DatabaseFixtureScope::run(function () use ($index, $schema, $config, $password): void {
                    Database::configure($index, $config->host, 'root', $password, $schema, $config->port, $config->charset, $config->socket);
                    Database::connect($index);
                    Database::useConnection($index);
                    $this->assertReplay();
                }, $index);
            },
            static function () use ($control, $identifier, &$created): void {
                if ($created) {
                    $control->query('DROP DATABASE ' . $identifier);
                }
            },
            $control->close(...),
        );
    }

    /** Exercises both replay scopes and an ordinary failure after a successful CREATE. */
    private function assertReplay(): void
    {
        $session = "SELECT @@sql_mode AS mode, @@character_set_client AS charset,"
            . " @@collation_connection AS collation, @@character_set_results AS result_charset";
        $counters = "SHOW SESSION STATUS WHERE Variable_name IN ('Com_create_trigger', 'Com_drop_trigger')";
        Database::sql('CREATE TABLE hilos_trigger_catalog_probe (value VARCHAR(60) NOT NULL)');
        Database::sql("SET SESSION sql_mode = 'ANSI_QUOTES,STRICT_TRANS_TABLES',"
            . " character_set_client = latin1, collation_connection = latin1_bin");
        Database::sql('CREATE TRIGGER catalog_first BEFORE INSERT ON hilos_trigger_catalog_probe'
            . " FOR EACH ROW SET NEW.value = 'caf" . chr(233) . "'");
        Database::sql('SET SESSION sql_mode = DEFAULT, character_set_client = utf8mb4, collation_connection = utf8mb4_bin');
        Database::sql('CREATE TRIGGER catalog_second BEFORE INSERT ON hilos_trigger_catalog_probe'
            . " FOR EACH ROW SET NEW.value = CONCAT(NEW.value, ' second')");
        $inputSession = Database::sql($session)->row();
        $original = TriggerCatalog::read();
        $definitions = array_column($original, null, 'TRIGGER_NAME');
        self::assertSame('latin1', $definitions['catalog_first']['character_set_client']);
        self::assertSame('latin1_bin', $definitions['catalog_first']['collation_connection']);
        self::assertSame('ANSI_QUOTES,STRICT_TRANS_TABLES', $definitions['catalog_first']['sql_mode']);
        self::assertStringContainsString('caf' . chr(233), $definitions['catalog_first']['SQL Original Statement']);

        TriggerCatalog::replace([]);
        TriggerCatalog::replace($original);
        self::assertSame($original, TriggerCatalog::read());
        self::assertSame($inputSession, Database::sql($session)->row());
        Database::sql("INSERT INTO hilos_trigger_catalog_probe VALUES ('fixture')");
        self::assertSame('café second', Database::sql('SELECT value FROM hilos_trigger_catalog_probe')->field('value'));

        Database::sql('DROP TRIGGER catalog_first');
        $before = array_column(Database::sql($counters)->rows(), 'Value', 'Variable_name');
        TriggerCatalog::replace($original, ['catalog_first']);
        self::assertSame($original, TriggerCatalog::read());
        self::assertSame($inputSession, Database::sql($session)->row());
        $after = array_column(Database::sql($counters)->rows(), 'Value', 'Variable_name');
        self::assertSame((int)$before['Com_create_trigger'] + 1, (int)$after['Com_create_trigger']);
        self::assertSame($before['Com_drop_trigger'], $after['Com_drop_trigger']);
        Database::sql("INSERT INTO hilos_trigger_catalog_probe VALUES ('fixture')");
        self::assertSame([['value' => 'café second'], ['value' => 'café second']],
            Database::sql('SELECT value FROM hilos_trigger_catalog_probe')->rows());

        Database::sql('CREATE TABLE catalog_earlier (id INT NOT NULL)');
        Database::sql('CREATE TABLE z_catalog_later (id INT NOT NULL)');
        Database::sql('CREATE TRIGGER catalog_earlier BEFORE INSERT ON catalog_earlier FOR EACH ROW SET NEW.id = 1');
        Database::sql('CREATE TRIGGER catalog_later BEFORE INSERT ON z_catalog_later FOR EACH ROW SET NEW.id = 2');
        $original = TriggerCatalog::read();
        TriggerCatalog::replace([]);
        Database::sql('DROP TABLE hilos_trigger_catalog_probe');
        try {
            TriggerCatalog::replace($original);
            self::fail('Replay requires the probe table');
        } catch (DatabaseException $failure) {
            self::assertStringContainsString('hilos_trigger_catalog_probe', $failure->getMessage());
        }
        self::assertSame(['catalog_earlier', 'catalog_later'], array_column(TriggerCatalog::read(), 'TRIGGER_NAME'));
        self::assertSame($inputSession, Database::sql($session)->row());
    }
}
