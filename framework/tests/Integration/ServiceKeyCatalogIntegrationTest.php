<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\OAuth\OAuthProviderDescriptor;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Hilos;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalog;
use Hilos\Integrations\ServiceKey\ServiceKeyRow;
use Hilos\Integrations\ServiceKey\ServiceKeySource;
use ReflectionProperty;

/** Integration coverage for OAuth secret source metadata in the service-key catalog. */
final class ServiceKeyCatalogIntegrationTest extends FrameworkIntegrationTestCase
{
    private const array TABLES = ['hilos_oauth_provider'];

    private const string WRITER_ID = 'service-key-catalog-test';

    private const string DATABASE_SECRET = 'service-key-db-test-secret';

    private const string ENVIRONMENT_SECRET = 'service-key-env-test-secret';

    private ?DbContext $previousDb = null;

    private ?EnvAccessor $previousEnv = null;

    private ?SignalRouter $previousSignalRouter = null;

    private ?string $previousAppClass = null;

    /** Reports each source transition without exposing either configured value. */
    public function testOAuthSecretSourceIsReportedWithoutItsValue(): void
    {
        $provider = Hilos::$db->oauthProviders->actions->add(OAuthProviderPreset::GITHUB->value);
        $provider->actions->writeClientSecret(self::DATABASE_SECRET);

        $catalog = new ServiceKeyCatalog();
        $row = $catalog->row(OAuthProviderPreset::GITHUB->value);

        self::assertInstanceOf(ServiceKeyRow::class, $row);
        self::assertSame(ServiceKeySource::HERE, $row->source);
        self::assertTrue($row->isSet());
        $this->assertNoSecretValuesInRows($catalog);

        $provider->actions->writeClientSecret(null);
        $row = $catalog->row(OAuthProviderPreset::GITHUB->value);

        self::assertInstanceOf(ServiceKeyRow::class, $row);
        self::assertSame(ServiceKeySource::ENV, $row->source);
        self::assertTrue($row->isSet());
        $this->assertNoSecretValuesInRows($catalog);

        putenv(EnvConstants::MAIL_SMTP_PASSWORD->name);
        $row = $catalog->row(OAuthProviderPreset::GITHUB->value);

        self::assertInstanceOf(ServiceKeyRow::class, $row);
        self::assertSame(ServiceKeySource::NONE, $row->source);
        self::assertFalse($row->isSet());
        $this->assertNoSecretValuesInRows($catalog);
    }

    /** Binds an isolated OAuth provider and database context for the catalog read. */
    protected function setUp(): void
    {
        parent::setUp();

        self::runStubs(down: true);
        self::runStubs(down: false);

        TruthSourceRegistry::register(HilosDbContext::oauthProviders, TruthSourceKeys::all(), self::WRITER_ID);

        $this->previousDb = Hilos::$db;
        $this->previousEnv = Hilos::$env;
        $this->previousSignalRouter = Hilos::$sr;
        $this->previousAppClass = Hilos::appClass();

        $db = new ServiceKeyCatalogTestDbContext();
        $db->configure();
        Hilos::$db = $db;
        Hilos::$env = new EnvAccessor(EnvCatalogStub::class);
        Hilos::$sr = new SignalRouter();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, ServiceKeyCatalogTestHilos::class);

        putenv(EnvConstants::MAIL_SMTP_PASSWORD->name . '=' . self::ENVIRONMENT_SECRET);

        SourceChangeBus::reset();
    }

    /** Restores the facade and environment after removing the provider fixture. */
    protected function tearDown(): void
    {
        SourceChangeBus::reset();
        TruthSourceRegistry::unregister(HilosDbContext::oauthProviders, self::WRITER_ID);

        Hilos::$sr = $this->previousSignalRouter;
        Hilos::$env = $this->previousEnv;
        Hilos::$db = $this->previousDb;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousAppClass);

        self::runStubs(down: true);
        parent::tearDown();
    }

    /**
     * Checks that no public service-key row contains either test secret.
     *
     * @param ServiceKeyCatalog $catalog Catalog whose public rows are checked
     */
    private function assertNoSecretValuesInRows(ServiceKeyCatalog $catalog): void
    {
        $rows = serialize($catalog->rows());

        self::assertStringNotContainsString(self::DATABASE_SECRET, $rows);
        self::assertStringNotContainsString(self::ENVIRONMENT_SECRET, $rows);
    }

    /**
     * Creates or drops the OAuth provider test table.
     *
     * @param bool $down Whether to drop the table instead of creating it
     */
    private static function runStubs(bool $down): void
    {
        foreach (self::TABLES as $table) {
            $file = $down ? "create_{$table}_down.sql" : "create_{$table}.sql";
            $stub = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/{$file}";
            Database::sqlRun((string)file_get_contents($stub));
        }
    }
}

/** A database context containing the framework collections used by this case. */
final class ServiceKeyCatalogTestDbContext extends HilosDbContext
{
}

/** A test project that declares one OAuth preset for the service-key catalog. */
final class ServiceKeyCatalogTestHilos extends Hilos
{
    protected const string OAUTH_PROVIDER_DIRECTORY = ServiceKeyCatalogTestDirectory::class;

    /** @return HilosDbContext Framework provider collection used by the case */
    protected static function createDb(): HilosDbContext
    {
        return new ServiceKeyCatalogTestDbContext();
    }
}

/** The GitHub preset with a known environment key for its client secret. */
final class ServiceKeyCatalogTestDirectory extends OAuthProviderDirectory
{
    /** @return array<string, OAuthProviderDescriptor> Descriptors keyed by provider key */
    protected static function providers(): array
    {
        return [
            OAuthProviderPreset::GITHUB->value => OAuthProviderDescriptor::fromPreset(
                OAuthProviderPreset::GITHUB,
                'GitHub',
                null,
                EnvConstants::MAIL_SMTP_PASSWORD,
            ),
        ];
    }
}
