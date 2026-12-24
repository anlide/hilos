<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\EnvConstants;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseConnectionPolicy;
use Hilos\Database\Migration;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Database\Exception\SqlConnection\CantConnectToMysqlServerException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Throwable;

/**
 * Base class for framework integration tests that use Hilos\Database\Database.
 *
 * Each case starts with only a fresh primary connection. Extra connections belong to that case;
 * teardown closes every link and clears their configurations, including the optional journal.
 */
abstract class FrameworkIntegrationTestCase extends TestCase
{
    /** Truth-source id every framework integration case writes under. */
    private const string TEST_AGENT_ID = 'framework-test-agent';

    /**
     * @var list<string> Framework tables a case may write through the service that owns the
     *     step - a code mint, a hold, a session rotation, a durable auth block - rather than
     *     through the library agent that claims them in a running node. The guard asks on
     *     every table since HIL-716, and a test process starts no library, so the harness
     *     claims them for the case exactly as each demo's integration base does.
     */
    private const array CLAIMED_TABLES = [
        HilosDbContext::users,
        HilosDbContext::userRenames,
        HilosDbContext::sessions,
        HilosDbContext::identities,
        HilosDbContext::verifications,
        HilosDbContext::registrationReservations,
        HilosDbContext::passkeyCredentials,
        HilosDbContext::webauthnRps,
        HilosDbContext::authBlocks,
        HilosDbContext::notifications,
        HilosDbContext::notificationDeliveries,
        HilosDbContext::notificationPreferences,
        HilosDbContext::pushSubscriptions,
        HilosDbContext::secondFactors,
        HilosDbContext::secondFactorBackupCodes,
        HilosDbContext::secondFactorTrusts,
        HilosDbContext::secondFactorResets,
        HilosDbContext::secondFactorSettings,
        HilosDbContext::stepUps,
        HilosDbContext::accountDeletions,
        HilosDbContext::legalAcceptances,
        HilosDbContext::dataExports,
        HilosDbContext::legalAcceptanceExports,
        HilosDbContext::userMerges,
        HilosDbContext::userPhotos,
        HilosDbContext::accessLogEntries,
    ];

    /**
     * Configures connection index 0 from environment, opens the mysqli link and opens the case's handler.
     *
     * @throws EnvException When env variables are missing or invalid
     * @throws DatabaseConnectionException When connect fails
     * @throws CantConnectToMysqlServerException When connect retries are exhausted
     */
    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabaseConnections();

        foreach (self::CLAIMED_TABLES as $table) {
            TruthSourceRegistry::register($table, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        }

        if (Hilos::$env === null) {
            Hilos::initEnv(dirname(__DIR__));
        }

        Database::configure(
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
            host: $this->primaryDatabaseHost(),
            user: Hilos::$env[EnvConstants::DB_USERNAME]->string(),
            password: Hilos::$env[EnvConstants::DB_PASSWORD]->string(),
            database: Hilos::$env[EnvConstants::DB_DATABASE]->string(),
            port: Hilos::$env[EnvConstants::DB_PORT]->int(),
            charset: DatabaseConnectionDefaults::CHARSET,
        );

        Database::connect(
            DatabaseConnectionDefaults::PRIMARY_INDEX,
            retryOnConnectionError: true,
            maxRetries: DatabaseConnectionPolicy::CONNECT_RETRY_MAX_ATTEMPTS,
            retryDelaySeconds: DatabaseConnectionPolicy::CONNECT_RETRY_DELAY_SECONDS,
        );
        Database::handlerStart();
    }

    /**
     * Ends the handler of a passing case and fails the case for what the case owes at its end -
     * a failed announcement of its commits, a transaction left open - before tearDown.
     *
     * Here rather than in tearDown because a subclass's tearDown may drop its stub tables, and
     * DDL commits an open transaction implicitly: the leak would be committed into the shared test
     * database and then reported as rolled back. PHPUnit runs this after a test body that passed;
     * a failing one is red already, and tearDown below ends its handler after the fact.
     */
    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();

        $owed = Database::handlerEnd();
        if ($owed !== []) {
            self::fail(implode("\n", array_map(static fn (Throwable $failure): string => $failure->getMessage(), $owed)));
        }
    }

    /**
     * Ends the handler of a failing case, then releases all of the case's connection state.
     *
     * The transaction goes first: closed with the connection instead, its levels would stay on
     * the stack as failed and every later case would be refused a start.
     */
    protected function tearDown(): void
    {
        Database::handlerEnd();
        self::resetDatabaseConnections();
        TruthSourceRegistry::unregisterAgent(self::TEST_AGENT_ID);
        parent::tearDown();
    }

    /**
     * Endpoint host for the primary database connection of this test.
     */
    protected function primaryDatabaseHost(): string
    {
        return Hilos::$env[EnvConstants::DB_HOST]->string();
    }

    /** A closed secondary link must not enable a feature in the next primary-only fixture. */
    private static function resetDatabaseConnections(): void
    {
        foreach (Database::getConfiguredIndices() as $index) {
            Database::close($index);
            Schema::reset($index);
            Migration::reset($index);
        }
        Migration::reset();
        new ReflectionProperty(Database::class, 'configurations')->setValue(null, []);
        new ReflectionProperty(Database::class, 'databaseBindings')->setValue(null, []);
        new ReflectionProperty(Database::class, 'transactionIndex')->setValue(null, null);
        new ReflectionProperty(Database::class, 'currentIndex')->setValue(null, DatabaseConnectionDefaults::PRIMARY_INDEX);
    }
}
