<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\Method\AuthMethodDirectory;
use Hilos\Auth\Method\DTO\AuthMethodsSignalData;
use Hilos\Auth\OAuth\OAuthConfigResolver;
use Hilos\Auth\OAuth\OAuthProviderDescriptor;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\LlmProviderKey;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Hilos;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalog;
use Hilos\Integrations\ServiceKey\ServiceKeyOwnerInterface;
use Hilos\Integrations\ServiceKey\ServiceKeyResetInfo;
use Hilos\Integrations\ServiceKey\ServiceKeyRow;
use Hilos\Integrations\ServiceKey\ServiceKeySource;
use Hilos\Integrations\ServiceKey\ServiceKeyWritableOwnerInterface;
use ReflectionProperty;

/** Integration coverage for service-key sources and their writes. */
final class ServiceKeyCatalogIntegrationTest extends FrameworkIntegrationTestCase
{
    private const array TABLES = ['hilos_oauth_provider', LlmProviderKey::_table];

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
        $this->assertNoSecretValuesInRows($catalog);

        $provider->actions->writeClientSecret(null);
        $row = $catalog->row(OAuthProviderPreset::GITHUB->value);

        self::assertInstanceOf(ServiceKeyRow::class, $row);
        self::assertSame(ServiceKeySource::ENV, $row->source);
        $this->assertNoSecretValuesInRows($catalog);

        putenv(EnvConstants::MAIL_SMTP_PASSWORD->name);
        $row = $catalog->row(OAuthProviderPreset::GITHUB->value);

        self::assertInstanceOf(ServiceKeyRow::class, $row);
        self::assertSame(ServiceKeySource::NONE, $row->source);
        $this->assertNoSecretValuesInRows($catalog);
    }

    public function testCatalogWritesThroughTheVisibleOwnerAndKeepsItsRefusal(): void
    {
        $source = new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX);
        $stored = null;
        $reader = $this->createStub(ServiceKeyOwnerInterface::class);
        $reader->method('rows')->willReturn([
            new ServiceKeyRow('read-only', 'Read-only key', 'Fixture', null, ServiceKeySource::ENV, null),
        ]);
        $writer = $this->createMock(ServiceKeyWritableOwnerInterface::class);
        $writer->method('rows')->willReturnCallback(static function () use (&$stored): array {
            return [
                new ServiceKeyRow(
                    'test-key',
                    'Test key',
                    'Fixture',
                    null,
                    $stored === null ? ServiceKeySource::NONE : ServiceKeySource::HERE,
                    null,
                    settable: true,
                ),
                new ServiceKeyRow('read-only', 'Hidden key', 'Fixture', null, ServiceKeySource::NONE, null, true),
                new ServiceKeyRow('owner-read-only', 'Fixed key', 'Fixture', null, ServiceKeySource::NONE, null),
            ];
        });
        $writer->expects(self::exactly(3))->method('set')->willReturnCallback(
            static function (string $code, string $value, SignalSourceInterface $actualSource) use (&$stored, $source): void {
                self::assertSame('test-key', $code);
                self::assertSame($source, $actualSource);
                if ($value === 'unsupported-format') {
                    throw new TableActionException('Enter a key in the supported format.');
                }

                $stored = $value;
            },
        );
        $catalog = new ServiceKeyCatalog([$reader, $writer]);

        self::assertSame(['read-only', 'test-key', 'owner-read-only'], array_column($catalog->rows(), 'code'));
        self::assertSame(ServiceKeySource::NONE, $catalog->row('test-key')->source);

        $catalog->set('test-key', '  first-value  ', $source);
        self::assertSame('first-value', $stored);
        self::assertSame(ServiceKeySource::HERE, $catalog->row('test-key')->source);

        $catalog->set('test-key', 'replacement-value', $source);
        $this->assertSetRefused($catalog, $source, 'test-key', 'unsupported-format', 'Enter a key in the supported format.');
        $this->assertSetRefused(
            $catalog,
            $source,
            'test-key',
            " \t\n",
            'An empty value does not set the key. To return to the environment value, click ↺.',
        );
        $this->assertSetRefused($catalog, $source, 'missing-key', 'test-value', 'This service key is unknown.');
        $this->assertSetRefused($catalog, $source, 'read-only', 'test-value', 'This service key cannot be set here.');
        $this->assertSetRefused($catalog, $source, 'owner-read-only', 'test-value', 'This service key cannot be set here.');
        self::assertSame('replacement-value', $stored);
    }

    public function testOAuthCatalogWriteCreatesAndThenReplacesTheEffectiveSecret(): void
    {
        putenv(EnvConstants::MAIL_SMTP_USERNAME->name . '=fixture-client-id');
        putenv(EnvConstants::MAIL_SMTP_PASSWORD->name);
        $code = OAuthProviderPreset::GITHUB->value;
        $descriptor = ServiceKeyCatalogTestDirectory::get($code);
        self::assertNotNull($descriptor);
        $resolver = new OAuthConfigResolver();
        $catalog = new ServiceKeyCatalog();
        $source = new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX);
        self::assertFalse(isset(Hilos::$db->oauthProviders[$code]));
        $row = $catalog->row($code);
        self::assertNotNull($row);
        self::assertTrue($row->settable);
        self::assertSame(ServiceKeySource::NONE, $row->source);
        self::assertNull($resolver->providerConfig($descriptor));

        $catalog->set($code, self::DATABASE_SECRET, $source);
        $id = Hilos::$db->oauthProviders[$code]->id;
        self::assertGreaterThan(0, $id);
        self::assertSame(ServiceKeySource::HERE, $catalog->row($code)->source);
        self::assertSame(self::DATABASE_SECRET, $resolver->providerConfig($descriptor)?->clientSecret);
        $this->assertNoSecretValuesInRows($catalog);
        $announcements = $this->drainMethodAnnouncements();
        self::assertCount(1, $announcements);
        $announcement = $announcements[0];
        self::assertSame($source, $announcement->signalSource);
        self::assertSame(SignalTypeConstants::WS_ALL_CONNECTED, $announcement->signalType->getType());
        self::assertInstanceOf(WebSocketSignalData::class, $announcement->data);
        self::assertInstanceOf(AuthMethodsSignalData::class, $announcement->data->data);
        self::assertSame([
            AuthMethodsSignalData::key => $code,
            AuthMethodsSignalData::name => $descriptor->label,
            AuthMethodsSignalData::ready => true,
        ], $announcement->data->data->authMethods[0]);

        $replacement = 'service-key-db-replacement';
        $catalog->set($code, $replacement, $source);
        self::assertSame($id, Hilos::$db->oauthProviders[$code]->id);
        self::assertSame(ServiceKeySource::HERE, $catalog->row($code)->source);
        self::assertSame($replacement, $resolver->providerConfig($descriptor)?->clientSecret);
        self::assertStringNotContainsString($replacement, serialize($catalog->rows()));
        self::assertSame([], $this->drainMethodAnnouncements());
    }

    public function testCatalogRoutesResetOnlyThroughTheVisibleWritableOwner(): void
    {
        $source = new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX);
        $info = ServiceKeyResetInfo::withOverride(ServiceKeySource::ENV, null);
        $reader = $this->createStub(ServiceKeyOwnerInterface::class);
        $reader->method('rows')->willReturn([
            new ServiceKeyRow('read-only', 'Read-only key', 'Fixture', null, ServiceKeySource::ENV, null),
        ]);
        $writer = $this->createMock(ServiceKeyWritableOwnerInterface::class);
        $writer->method('rows')->willReturn([
            new ServiceKeyRow('test-key', 'Test key', 'Fixture', null, ServiceKeySource::HERE, null, settable: true),
            new ServiceKeyRow('read-only', 'Hidden key', 'Fixture', null, ServiceKeySource::HERE, null, settable: true),
        ]);
        $writer->expects(self::once())->method('resetInfo')->with('test-key')->willReturn($info);
        $writer->expects(self::once())->method('reset')->with('test-key', ServiceKeySource::ENV, false, $source);
        $catalog = new ServiceKeyCatalog([$reader, $writer]);

        self::assertSame($info, $catalog->resetInfo('test-key'));
        $catalog->reset('test-key', ServiceKeySource::ENV, false, $source);

        foreach ([
            'read-only' => 'This service key cannot be set here.',
            'missing-key' => 'This service key is unknown.',
        ] as $code => $message) {
            $this->assertResetRefused(static fn () => $catalog->resetInfo($code), $message);
            $this->assertResetRefused(static fn () => $catalog->reset($code, ServiceKeySource::ENV, false, $source), $message);
        }
    }

    public function testOAuthOperationsContinueWhenModelKeyStorageIsUnavailable(): void
    {
        Database::sql('DROP TABLE `' . LlmProviderKey::_table . '`');
        putenv(EnvConstants::MAIL_SMTP_USERNAME->name . '=fixture-client-id');
        $code = OAuthProviderPreset::GITHUB->value;
        $catalog = new ServiceKeyCatalog();
        $source = new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX);

        $catalog->set($code, self::DATABASE_SECRET, $source);
        $descriptor = ServiceKeyCatalogTestDirectory::get($code);
        self::assertNotNull($descriptor);
        $resolver = new OAuthConfigResolver();
        self::assertSame(self::DATABASE_SECRET, $resolver->providerConfig($descriptor)?->clientSecret);

        $info = $catalog->resetInfo($code);
        self::assertSame(ServiceKeySource::HERE, $info->source);
        self::assertSame(ServiceKeySource::ENV, $info->afterSource);
        self::assertNull($info->warning);
        $catalog->reset($code, ServiceKeySource::ENV, false, $source);
        self::assertSame(self::ENVIRONMENT_SECRET, $resolver->providerConfig($descriptor)?->clientSecret);

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Could not read the stored API key for LLM provider');
        $catalog->rows();
    }

    public function testOAuthResetRefusesAnAbsentOverrideOrStaleConfirmation(): void
    {
        $code = OAuthProviderPreset::GITHUB->value;
        putenv(EnvConstants::MAIL_SMTP_USERNAME->name . '=');
        $catalog = new ServiceKeyCatalog();
        $source = new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX);
        $changed = 'This key has changed. Check the reset details again.';
        $this->assertResetRefused(static fn () => $catalog->reset($code, ServiceKeySource::ENV, false, $source), $changed);
        self::assertFalse(isset(Hilos::$db->oauthProviders[$code]));

        $provider = Hilos::$db->oauthProviders->actions->add($code);
        $provider->actions->updateClientId('fixture-client-id');
        $provider->actions->writeClientSecret(self::DATABASE_SECRET);

        $catalog->reset($code, ServiceKeySource::ENV, false, $source);
        $this->assertResetRefused(static fn () => $catalog->reset($code, ServiceKeySource::ENV, false, $source), $changed);

        $provider->actions->writeClientSecret(self::DATABASE_SECRET);
        putenv(EnvConstants::MAIL_SMTP_PASSWORD->name);
        $this->assertResetRefused(static fn () => $catalog->reset($code, ServiceKeySource::ENV, false, $source), $changed);
        self::assertSame(ServiceKeySource::HERE, $catalog->row($code)->source);

        $withoutEnv = $catalog->resetInfo($code);
        self::assertSame(ServiceKeySource::NONE, $withoutEnv->afterSource);
        self::assertSame('Sign-in with GitHub will no longer be offered.', $withoutEnv->warning);
        $provider->actions->updateClientId(null);
        $this->assertResetRefused(
            static fn () => $catalog->reset($code, $withoutEnv->afterSource, $withoutEnv->warning !== null, $source),
            $changed,
        );
        self::assertSame(ServiceKeySource::HERE, $catalog->row($code)->source);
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

    private function assertSetRefused(
        ServiceKeyCatalog $catalog,
        SignalSourceInterface $source,
        string $code,
        string $value,
        string $message,
    ): void {
        try {
            $catalog->set($code, $value, $source);
            self::fail('The requested key change should be refused.');
        } catch (TableActionException $failure) {
            self::assertSame($message, $failure->getMessage());
        }
    }

    /** @param callable(): mixed $request Catalog read or write expected to be refused */
    private function assertResetRefused(callable $request, string $message): void
    {
        try {
            $request();
            self::fail('The requested reset operation should be refused.');
        } catch (TableActionException $failure) {
            self::assertSame($message, $failure->getMessage());
        }
    }

    /** @return list<SignalDTO> Sign-in method updates queued since the last drain */
    private function drainMethodAnnouncements(): array
    {
        $announcements = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === HilosSignalConstants::HILOS_AUTH_METHODS) {
                $announcements[] = $signal;
            }
        }

        return $announcements;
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
    protected const array FEATURES = [HilosFeature::MODERATION];
    protected const string OAUTH_PROVIDER_DIRECTORY = ServiceKeyCatalogTestDirectory::class;
    protected const string AUTH_METHOD_DIRECTORY = ServiceKeyCatalogTestAuthMethodDirectory::class;

    /** @return HilosDbContext Framework provider collection used by the case */
    protected static function createDb(): HilosDbContext
    {
        return new ServiceKeyCatalogTestDbContext();
    }
}

/** Offers the OAuth provider whose readiness the test changes. */
final class ServiceKeyCatalogTestAuthMethodDirectory extends AuthMethodDirectory
{
    /** @return list<string> Offered method keys */
    protected static function methods(): array
    {
        return [OAuthProviderPreset::GITHUB->value];
    }
}

/** The GitHub preset with known environment keys for its client credentials. */
final class ServiceKeyCatalogTestDirectory extends OAuthProviderDirectory
{
    /** @return array<string, OAuthProviderDescriptor> Descriptors keyed by provider key */
    protected static function providers(): array
    {
        return [
            OAuthProviderPreset::GITHUB->value => OAuthProviderDescriptor::fromPreset(
                OAuthProviderPreset::GITHUB,
                'GitHub',
                EnvConstants::MAIL_SMTP_USERNAME,
                EnvConstants::MAIL_SMTP_PASSWORD,
            ),
        ];
    }
}
