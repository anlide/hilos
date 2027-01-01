<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\API\AsyncHttpClient;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Daemon\ClientSocketDetacher;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Schema\Schema;
use Hilos\Database\View\Item\Country;
use Hilos\Database\View\Item\Language;
use Hilos\Database\View\Item\Locale;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\Cldr\CldrFailureCode;
use Hilos\I18n\Cldr\CldrFailureKind;
use Hilos\I18n\Cldr\CldrFetchLimits;
use Hilos\I18n\Cldr\CldrFetchPhase;
use Hilos\I18n\Cldr\CldrPackage;
use Hilos\I18n\Cldr\CldrPackageManifest;
use Hilos\I18n\Cldr\CldrRegistryEndpoint;
use Hilos\I18n\Cldr\CldrReleaseFetcher;
use Hilos\I18n\DTO\LocaleFormats;
use Hilos\I18n\MeasurementSystem;
use Hilos\I18n\Update\CatalogUpdateStep;
use Hilos\I18n\Weekday;
use Hilos\Socket\Client\ClientInterface;
use Hilos\StandGateway\Behavior;
use Hilos\StandGateway\CldrRelease;
use Hilos\StandGateway\StandGatewayTlsServer;
use Hilos\StandGateway\Store;
use ReflectionProperty;
use Throwable;

/**
 * Integration tests for CldrReleaseFetcher against a live StandGatewayTlsServer over verified TLS
 * and MariaDB reference catalog tables (HIL-108).
 *
 * Each scenario drives EventLoop::tick() and CldrReleaseFetcher::advance() directly without sleeps,
 * verifies TLS certificates against ca.pem with peer name 'stand-gateway', proves all five i18n
 * reference tables stay untouched before and after every attempt, and forgets its keys in finally.
 */
final class CldrReleaseFetcherIntegrationTest extends FrameworkIntegrationTestCase
{
    private const array TABLES = [
        'hilos_language',
        'hilos_country',
        'hilos_locale',
        'hilos_language_name',
        'hilos_country_name',
    ];

    private const string OWNER_AGENT_ID = 'test-agent:cldr-release-fetcher';
    private const string LOCAL_HOST = '127.0.0.1';
    private const string GATEWAY_PEER_NAME = 'stand-gateway';

    private const string GATEWAY_PATH_MANIFEST = '/cldr/{key}/{package}/{version}';
    private const string GATEWAY_PATH_ARCHIVE = '/cldr/{key}/{package}/-/{file}';
    private const string GATEWAY_PATH_RELEASE = '/cldr/test/release';
    private const string GATEWAY_PATH_FORGET = '/cldr/test/forget';
    private const string GATEWAY_PATH_BEHAVIOR = '/test/behavior';
    private const string GATEWAY_PATH_WAIT_RELEASE = '/test/release';

    private const float INITIAL_CLOCK_MS = 1_000.0;
    private const float CONTROL_TIMEOUT_MS = 10_000.0;
    private const int MAX_CONTROL_STEPS = 2_000;
    private const int MAX_ADVANCE_STEPS = 20_000;
    private const int MAX_EOF_CLEANUP_STEPS = 200;
    private const int HELD_PROBE_STEPS = 10;

    private static bool $gatewayAutoloaderRegistered = false;

    private ?DbContext $previousDb = null;
    private string|false $previousDefaultLanguage = false;

    /** Registers the stand gateway class autoloader from framework/docker/stand-gateway/src. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (self::$gatewayAutoloaderRegistered) {
            return;
        }

        spl_autoload_register(static function (string $class): void {
            $prefix = 'Hilos\\StandGateway\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }

            $file = dirname(__DIR__, 2) . '/docker/stand-gateway/src/'
                . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });

        self::$gatewayAutoloaderRegistered = true;
    }

    /**
     * Scenario 1: publishing 2.0.0 after 1.0.0 is selected lets attempt 1 complete with 1.0.0
     * data and lets attempt 2 fetch 2.0.0 data without modifying any reference catalog table.
     */
    public function testMidAttemptReleaseSwitchCompletesFirstVersionThenFetchesNewerReleaseWithoutTouchingDatabase(): void
    {
        $key = self::uniqueTestKey('switch');

        $this->runAgainstLocalGateway([$key], function (EventLoop $loop, int $port, Closure $trackFetcher) use ($key): void {
            $this->publishRelease($loop, $port, $key, CldrRelease::VERSION_OLD);
            $endpoint = CldrRegistryEndpoint::standGateway($key);
            $clockMs = self::INITIAL_CLOCK_MS;
            $clock = static function () use (&$clockMs): float {
                return $clockMs;
            };

            $beforeAttempt1 = $this->snapshotReferenceTables();
            $requestedPaths = [];
            $attempt1 = $trackFetcher(new CldrReleaseFetcher(
                endpoint: $endpoint,
                clientFactory: $this->createClientFactory(
                    $port,
                    static function (AsyncHttpClient $client, CldrRegistryEndpoint $target, string $path) use (&$requestedPaths): void {
                        $requestedPaths[] = $path;
                    },
                ),
                clock: $clock,
            ));

            $selectedStep = null;
            for ($step = 0; $step < self::MAX_ADVANCE_STEPS; $step++) {
                $loop->tick();
                $selectedStep = $attempt1->advance();
                if ($attempt1->selectedVersion() !== null) {
                    break;
                }
                $this->assertSame(CatalogUpdateStep::Pending, $selectedStep);
            }

            $this->assertSame(CatalogUpdateStep::Pending, $selectedStep);
            $this->assertSame(CldrRelease::VERSION_OLD, $attempt1->selectedVersion());
            $this->assertSame([
                $endpoint->manifestPath(CldrPackage::Core),
                $endpoint->manifestPath(CldrPackage::LocaleNames),
                $endpoint->manifestPath(CldrPackage::Numbers),
            ], $requestedPaths);

            $this->publishRelease($loop, $port, $key, CldrRelease::VERSION_NEW);

            $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($loop, $attempt1));
            $bundle1 = $attempt1->result();
            $this->assertSame(CldrRelease::VERSION_OLD, $bundle1->version);
            $this->assertSame($endpoint->source(), $bundle1->source);
            $this->assertSame(CldrPackageManifest::REQUIRED_LICENSE, $bundle1->license);

            $unMembers1 = $bundle1->territoryContainment()['supplemental']['territoryContainment']['UN']['_contains'];
            $this->assertNotContains('FJ', $unMembers1);
            $this->assertContains('KR', $unMembers1);
            $regions1 = $bundle1->currencyData()['supplemental']['currencyData']['region'];
            $this->assertArrayNotHasKey('FJ', $regions1);
            $this->assertArrayHasKey('IS', $regions1);
            $this->assertSame('kr', $bundle1->englishCurrencies()['main']['en']['numbers']['currencies']['ISK']['symbol-alt-narrow']);
            $this->assertSame($beforeAttempt1, $this->snapshotReferenceTables());

            $beforeAttempt2 = $this->snapshotReferenceTables();
            $attempt2 = $trackFetcher(new CldrReleaseFetcher(
                endpoint: $endpoint,
                clientFactory: $this->createClientFactory($port),
                clock: $clock,
            ));
            $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($loop, $attempt2));
            $bundle2 = $attempt2->result();
            $this->assertSame(CldrRelease::VERSION_NEW, $bundle2->version);
            $this->assertSame($endpoint->source(), $bundle2->source);
            $this->assertSame(CldrPackageManifest::REQUIRED_LICENSE, $bundle2->license);

            $unMembers2 = $bundle2->territoryContainment()['supplemental']['territoryContainment']['UN']['_contains'];
            $this->assertContains('FJ', $unMembers2);
            $regions2 = $bundle2->currencyData()['supplemental']['currencyData']['region'];
            $this->assertArrayHasKey('FJ', $regions2);
            $this->assertSame('Íkr', $bundle2->englishCurrencies()['main']['en']['numbers']['currencies']['ISK']['symbol-alt-narrow']);
            $this->assertSame($beforeAttempt2, $this->snapshotReferenceTables());
        });
    }

    /**
     * Scenario 2: republishing version 2.0.0 first with an omitted territory display name and then
     * without omit yields Succeeded on both attempts and restores the omitted pair without DB writes.
     */
    public function testRepublishingSameVersionAfterOmitRestoresOmittedDisplayNameWithoutTouchingDatabase(): void
    {
        $key = self::uniqueTestKey('omit');

        $this->runAgainstLocalGateway([$key], function (EventLoop $loop, int $port, Closure $trackFetcher) use ($key): void {
            $endpoint = CldrRegistryEndpoint::standGateway($key);
            $clockMs = self::INITIAL_CLOCK_MS;
            $clock = static function () use (&$clockMs): float {
                return $clockMs;
            };

            $this->publishRelease(
                $loop,
                $port,
                $key,
                CldrRelease::VERSION_NEW,
                omit: [
                    ['list' => CldrRelease::TERRITORIES, 'locale' => 'en', 'code' => 'FJ'],
                ],
            );

            $beforeAttempt1 = $this->snapshotReferenceTables();
            $attempt1 = $trackFetcher(new CldrReleaseFetcher(
                endpoint: $endpoint,
                clientFactory: $this->createClientFactory($port),
                clock: $clock,
            ));
            $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($loop, $attempt1));
            $bundle1 = $attempt1->result();
            $this->assertSame(CldrRelease::VERSION_NEW, $bundle1->version);

            $englishTerritories1 = $bundle1->territoriesJson('en')['main']['en']['localeDisplayNames']['territories'];
            $this->assertArrayNotHasKey('FJ', $englishTerritories1);
            $this->assertSame('Country KR / en / 2.0.0', $englishTerritories1['KR']);
            $germanTerritories1 = $bundle1->territoriesJson('de')['main']['de']['localeDisplayNames']['territories'];
            $this->assertSame('Country FJ / de / 2.0.0', $germanTerritories1['FJ']);
            $this->assertSame($beforeAttempt1, $this->snapshotReferenceTables());

            $this->publishRelease($loop, $port, $key, CldrRelease::VERSION_NEW);

            $beforeAttempt2 = $this->snapshotReferenceTables();
            $attempt2 = $trackFetcher(new CldrReleaseFetcher(
                endpoint: $endpoint,
                clientFactory: $this->createClientFactory($port),
                clock: $clock,
            ));
            $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($loop, $attempt2));
            $bundle2 = $attempt2->result();
            $this->assertSame(CldrRelease::VERSION_NEW, $bundle2->version);

            $englishTerritories2 = $bundle2->territoriesJson('en')['main']['en']['localeDisplayNames']['territories'];
            $this->assertArrayHasKey('FJ', $englishTerritories2);
            $this->assertSame('Country FJ / en / 2.0.0', $englishTerritories2['FJ']);
            $this->assertSame($beforeAttempt2, $this->snapshotReferenceTables());
        });
    }

    /**
     * Scenario 3: missing parts distinguish Corrupt/VersionMismatch (when an older release exists)
     * from Unavailable/PackageNotPublished (404 on a clean key), and invalid parts fail with
     * Corrupt/IntegrityMismatch before unpacking, leaving all five reference tables unchanged.
     */
    public function testMissingAndInvalidPartsProduceDistinctCorruptAndUnavailableFailuresWithoutTouchingDatabase(): void
    {
        $mixedKey = self::uniqueTestKey('mixed');
        $cleanMissingKey = self::uniqueTestKey('missing');
        $invalidKey = self::uniqueTestKey('invalid');

        $this->runAgainstLocalGateway(
            [$mixedKey, $cleanMissingKey, $invalidKey],
            function (EventLoop $loop, int $port, Closure $trackFetcher) use ($mixedKey, $cleanMissingKey, $invalidKey): void {
                $clockMs = self::INITIAL_CLOCK_MS;
                $clock = static function () use (&$clockMs): float {
                    return $clockMs;
                };

                $this->publishRelease($loop, $port, $mixedKey, CldrRelease::VERSION_OLD);
                $this->publishRelease(
                    $loop,
                    $port,
                    $mixedKey,
                    CldrRelease::VERSION_NEW,
                    parts: [CldrPackage::Numbers->value => 'missing'],
                );

                $beforeMixed = $this->snapshotReferenceTables();
                $mixedFetcher = $trackFetcher(new CldrReleaseFetcher(
                    endpoint: CldrRegistryEndpoint::standGateway($mixedKey),
                    clientFactory: $this->createClientFactory($port),
                    clock: $clock,
                ));
                $this->assertSame(CatalogUpdateStep::Failed, $this->driveToTerminal($loop, $mixedFetcher));
                $mixedFailure = $mixedFetcher->failure();
                $this->assertNotNull($mixedFailure);
                $this->assertSame(CldrFailureKind::Corrupt, $mixedFailure->kind);
                $this->assertSame(CldrFailureCode::VersionMismatch, $mixedFailure->failureCode);
                $this->assertSame(CldrPackage::Numbers, $mixedFailure->package);
                $this->assertNull($mixedFetcher->selectedVersion());
                $this->assertSame($beforeMixed, $this->snapshotReferenceTables());

                $this->publishRelease(
                    $loop,
                    $port,
                    $cleanMissingKey,
                    CldrRelease::VERSION_NEW,
                    parts: [CldrPackage::Numbers->value => 'missing'],
                );

                $beforeMissing = $this->snapshotReferenceTables();
                $missingFetcher = $trackFetcher(new CldrReleaseFetcher(
                    endpoint: CldrRegistryEndpoint::standGateway($cleanMissingKey),
                    clientFactory: $this->createClientFactory($port),
                    clock: $clock,
                ));
                $this->assertSame(CatalogUpdateStep::Failed, $this->driveToTerminal($loop, $missingFetcher));
                $missingFailure = $missingFetcher->failure();
                $this->assertNotNull($missingFailure);
                $this->assertSame(CldrFailureKind::Unavailable, $missingFailure->kind);
                $this->assertSame(CldrFailureCode::PackageNotPublished, $missingFailure->failureCode);
                $this->assertSame(CldrPackage::Numbers, $missingFailure->package);
                $this->assertNull($missingFetcher->selectedVersion());
                $this->assertSame($beforeMissing, $this->snapshotReferenceTables());

                $this->publishRelease(
                    $loop,
                    $port,
                    $invalidKey,
                    CldrRelease::VERSION_NEW,
                    parts: [CldrPackage::Core->value => 'invalid'],
                );

                $beforeInvalid = $this->snapshotReferenceTables();
                $invalidFetcher = $trackFetcher(new CldrReleaseFetcher(
                    endpoint: CldrRegistryEndpoint::standGateway($invalidKey),
                    clientFactory: $this->createClientFactory($port),
                    clock: $clock,
                ));
                $this->assertSame(CatalogUpdateStep::Failed, $this->driveToTerminal($loop, $invalidFetcher));
                $invalidFailure = $invalidFetcher->failure();
                $this->assertNotNull($invalidFailure);
                $this->assertSame(CldrFailureKind::Corrupt, $invalidFailure->kind);
                $this->assertSame(CldrFailureCode::IntegrityMismatch, $invalidFailure->failureCode);
                $this->assertSame(CldrPackage::Core, $invalidFailure->package);
                $this->assertSame(CldrRelease::VERSION_NEW, $invalidFetcher->selectedVersion());
                $this->assertSame(0, $invalidFetcher->unpackedBytes());
                $this->assertSame($beforeInvalid, $this->snapshotReferenceTables());

                $this->assertNotSame($mixedFailure->kind, $missingFailure->kind);
                $this->assertNotSame($mixedFailure->failureCode, $invalidFailure->failureCode);
                $this->assertNotSame($missingFailure->failureCode, $invalidFailure->failureCode);
            },
        );
    }

    /**
     * Scenario 4: one-shot 503 and cut gateway behaviors fail as Unavailable/HttpStatus and
     * Unavailable/TransportFailed respectively, after which the next clean attempt succeeds with
     * 2.0.0 data and all five reference tables stay untouched throughout.
     */
    public function testOneShotServiceUnavailableAndCutFailAsUnavailableThenNextAttemptSucceedsWithoutTouchingDatabase(): void
    {
        $key = self::uniqueTestKey('faults');

        $this->runAgainstLocalGateway([$key], function (EventLoop $loop, int $port, Closure $trackFetcher) use ($key): void {
            $endpoint = CldrRegistryEndpoint::standGateway($key);
            $behaviorKey = $key . ':' . CldrPackage::Core->value;
            $clockMs = self::INITIAL_CLOCK_MS;
            $clock = static function () use (&$clockMs): float {
                return $clockMs;
            };

            $this->publishRelease($loop, $port, $key, CldrRelease::VERSION_NEW);

            $this->declareBehavior($loop, $port, self::GATEWAY_PATH_MANIFEST, $behaviorKey, [
                Behavior::FIELD_STATUS => HttpConstants::HTTP_SERVICE_UNAVAILABLE,
            ]);
            $beforeStatusFault = $this->snapshotReferenceTables();
            $statusFetcher = $trackFetcher(new CldrReleaseFetcher(
                endpoint: $endpoint,
                clientFactory: $this->createClientFactory($port),
                clock: $clock,
            ));
            $this->assertSame(CatalogUpdateStep::Failed, $this->driveToTerminal($loop, $statusFetcher));
            $statusFailure = $statusFetcher->failure();
            $this->assertNotNull($statusFailure);
            $this->assertSame(CldrFailureKind::Unavailable, $statusFailure->kind);
            $this->assertSame(CldrFailureCode::HttpStatus, $statusFailure->failureCode);
            $this->assertSame(CldrPackage::Core, $statusFailure->package);
            $this->assertNull($statusFetcher->selectedVersion());
            $this->assertSame($beforeStatusFault, $this->snapshotReferenceTables());

            $this->declareBehavior($loop, $port, self::GATEWAY_PATH_ARCHIVE, $behaviorKey, [
                Behavior::FIELD_CUT => true,
            ]);
            $beforeCutFault = $this->snapshotReferenceTables();
            $cutFetcher = $trackFetcher(new CldrReleaseFetcher(
                endpoint: $endpoint,
                clientFactory: $this->createClientFactory($port),
                clock: $clock,
            ));
            $this->assertSame(CatalogUpdateStep::Failed, $this->driveToTerminal($loop, $cutFetcher));
            $cutFailure = $cutFetcher->failure();
            $this->assertNotNull($cutFailure);
            $this->assertSame(CldrFailureKind::Unavailable, $cutFailure->kind);
            $this->assertSame(CldrFailureCode::TransportFailed, $cutFailure->failureCode);
            $this->assertSame(CldrPackage::Core, $cutFailure->package);
            $this->assertSame(CldrRelease::VERSION_NEW, $cutFetcher->selectedVersion());
            $this->assertSame(0, $cutFetcher->unpackedBytes());
            $this->assertSame($beforeCutFault, $this->snapshotReferenceTables());

            $beforeRecovery = $this->snapshotReferenceTables();
            $recoveryFetcher = $trackFetcher(new CldrReleaseFetcher(
                endpoint: $endpoint,
                clientFactory: $this->createClientFactory($port),
                clock: $clock,
            ));
            $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($loop, $recoveryFetcher));
            $bundle = $recoveryFetcher->result();
            $this->assertSame(CldrRelease::VERSION_NEW, $bundle->version);
            $this->assertSame($endpoint->source(), $bundle->source);
            $this->assertContains('FJ', $bundle->territoryContainment()['supplemental']['territoryContainment']['UN']['_contains']);
            $this->assertSame('Íkr', $bundle->englishCurrencies()['main']['en']['numbers']['currencies']['ISK']['symbol-alt-narrow']);
            $this->assertSame($beforeRecovery, $this->snapshotReferenceTables());
        });
    }

    /**
     * Scenario 5: controlled awaitRelease holds on two distinct keys verify per-request timeout
     * (with client release and LogicException from result()) on the first key and explicit
     * POST /test/release completion on the second key, leaving all five reference tables unchanged.
     */
    public function testAwaitReleaseSupportsControlledClockTimeoutAndExplicitReleaseOnSeparateKeysWithoutTouchingDatabase(): void
    {
        $timeoutKey = self::uniqueTestKey('timeout');
        $releaseKey = self::uniqueTestKey('release');

        $this->runAgainstLocalGateway(
            [$timeoutKey, $releaseKey],
            function (EventLoop $loop, int $port, Closure $trackFetcher) use ($timeoutKey, $releaseKey): void {
                $timeoutBehaviorKey = $timeoutKey . ':' . CldrPackage::Core->value;
                $this->publishRelease($loop, $port, $timeoutKey, CldrRelease::VERSION_NEW);
                $this->declareBehavior($loop, $port, self::GATEWAY_PATH_MANIFEST, $timeoutBehaviorKey, [
                    Behavior::FIELD_AWAIT_RELEASE => true,
                ]);

                $beforeTimeout = $this->snapshotReferenceTables();
                $timeoutClockMs = self::INITIAL_CLOCK_MS;
                $timeoutClients = [];
                $limits = CldrFetchLimits::defaults();
                $timeoutFetcher = $trackFetcher(new CldrReleaseFetcher(
                    endpoint: CldrRegistryEndpoint::standGateway($timeoutKey),
                    limits: $limits,
                    clientFactory: $this->createClientFactory(
                        $port,
                        static function (AsyncHttpClient $client) use (&$timeoutClients): void {
                            $timeoutClients[] = $client;
                        },
                    ),
                    clock: static function () use (&$timeoutClockMs): float {
                        return $timeoutClockMs;
                    },
                ));

                $this->waitForReleaseSubscriber($loop, $timeoutFetcher, self::GATEWAY_PATH_MANIFEST, $timeoutBehaviorKey);
                $this->assertSame(CldrFetchPhase::Fetching, $timeoutFetcher->phase());
                $this->assertNull($timeoutFetcher->failure());
                $this->assertNull($timeoutFetcher->selectedVersion());

                for ($probe = 0; $probe < self::HELD_PROBE_STEPS; $probe++) {
                    $loop->tick();
                    $this->assertSame(CatalogUpdateStep::Pending, $timeoutFetcher->advance());
                }
                $this->assertTrue(self::hasReleaseSubscriber(self::GATEWAY_PATH_MANIFEST, $timeoutBehaviorKey));

                $timeoutClockMs += $limits->manifestTimeoutMs;
                $this->assertLessThan($limits->totalTimeoutMs, $timeoutClockMs - self::INITIAL_CLOCK_MS);
                $this->assertSame(CatalogUpdateStep::Failed, $timeoutFetcher->advance());

                $timeoutFailure = $timeoutFetcher->failure();
                $this->assertNotNull($timeoutFailure);
                $this->assertSame(CldrFailureKind::Unavailable, $timeoutFailure->kind);
                $this->assertSame(CldrFailureCode::Timeout, $timeoutFailure->failureCode);
                $this->assertSame(CldrPackage::Core, $timeoutFailure->package);

                $this->assertCount(1, $timeoutClients);
                $this->assertFalse($timeoutClients[0]->isInFlight());
                $this->assertFalse($timeoutClients[0]->isBusy());
                $this->assertNull(new ReflectionProperty(CldrReleaseFetcher::class, 'activeClient')->getValue($timeoutFetcher));

                $resultUnavailable = false;
                try {
                    $timeoutFetcher->result();
                } catch (LogicException) {
                    $resultUnavailable = true;
                }
                $this->assertTrue($resultUnavailable, 'Expected LogicException from result() after timeout failure');

                for ($cleanup = 0; $cleanup < self::MAX_EOF_CLEANUP_STEPS; $cleanup++) {
                    $loop->tick();
                    if (!self::hasReleaseSubscriber(self::GATEWAY_PATH_MANIFEST, $timeoutBehaviorKey)) {
                        break;
                    }
                }
                $this->assertFalse(self::hasReleaseSubscriber(self::GATEWAY_PATH_MANIFEST, $timeoutBehaviorKey));
                $this->assertSame($beforeTimeout, $this->snapshotReferenceTables());

                $releaseBehaviorKey = $releaseKey . ':' . CldrPackage::Core->value;
                $this->publishRelease($loop, $port, $releaseKey, CldrRelease::VERSION_NEW);
                $this->declareBehavior($loop, $port, self::GATEWAY_PATH_ARCHIVE, $releaseBehaviorKey, [
                    Behavior::FIELD_AWAIT_RELEASE => true,
                ]);

                $beforeRelease = $this->snapshotReferenceTables();
                $releaseClockMs = self::INITIAL_CLOCK_MS;
                $releaseEndpoint = CldrRegistryEndpoint::standGateway($releaseKey);
                $releaseFetcher = $trackFetcher(new CldrReleaseFetcher(
                    endpoint: $releaseEndpoint,
                    limits: $limits,
                    clientFactory: $this->createClientFactory($port),
                    clock: static function () use (&$releaseClockMs): float {
                        return $releaseClockMs;
                    },
                ));

                $this->waitForReleaseSubscriber($loop, $releaseFetcher, self::GATEWAY_PATH_ARCHIVE, $releaseBehaviorKey);
                $this->assertSame(CldrRelease::VERSION_NEW, $releaseFetcher->selectedVersion());
                $this->assertSame(CldrFetchPhase::Fetching, $releaseFetcher->phase());
                $this->assertNull($releaseFetcher->failure());

                for ($probe = 0; $probe < self::HELD_PROBE_STEPS; $probe++) {
                    $loop->tick();
                    $this->assertSame(CatalogUpdateStep::Pending, $releaseFetcher->advance());
                }
                $this->assertTrue(self::hasReleaseSubscriber(self::GATEWAY_PATH_ARCHIVE, $releaseBehaviorKey));

                $this->releaseHeldResponse($loop, $port, self::GATEWAY_PATH_ARCHIVE, $releaseBehaviorKey);

                $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($loop, $releaseFetcher));
                $this->assertNull($releaseFetcher->failure());
                $this->assertFalse(self::hasReleaseSubscriber(self::GATEWAY_PATH_ARCHIVE, $releaseBehaviorKey));

                $bundle = $releaseFetcher->result();
                $this->assertSame(CldrRelease::VERSION_NEW, $bundle->version);
                $this->assertSame($releaseEndpoint->source(), $bundle->source);
                $this->assertSame(CldrPackageManifest::REQUIRED_LICENSE, $bundle->license);
                $this->assertCount(count(CldrPackage::ordered()), $bundle->licenseNotices);
                $this->assertContains('FJ', $bundle->territoryContainment()['supplemental']['territoryContainment']['UN']['_contains']);
                $this->assertSame('Íkr', $bundle->englishCurrencies()['main']['en']['numbers']['currencies']['ISK']['symbol-alt-narrow']);
                $this->assertSame($beforeRelease, $this->snapshotReferenceTables());
            },
        );
    }

    /**
     * Prepares the five i18n reference tables with control rows and prepares HTTP head timeout config.
     *
     * @throws DatabaseException When a migration stub or schema initialization fails
     * @throws HilosException When reference rows cannot be seeded
     */
    protected function setUp(): void
    {
        parent::setUp();
        Hilos::$env->prepareHttpRequestHeadTimeout();

        $this->previousDefaultLanguage = getenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');

        self::runStubs(down: true);
        self::runStubs(down: false);
        Schema::reset();
        Schema::initialize();

        $this->previousDb = Hilos::$db;
        $db = new CldrFetcherTestDbContext();
        $db->configure();
        Hilos::$db = $db;

        foreach ([
            HilosDbContext::languages,
            HilosDbContext::countries,
            HilosDbContext::locales,
            HilosDbContext::languageNames,
            HilosDbContext::countryNames,
        ] as $collection) {
            TruthSourceRegistry::register($collection, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        }
        ExecutionContext::setCurrentAgentId(self::OWNER_AGENT_ID);
        SourceChangeBus::reset();

        $english = Hilos::$db->languages->actions->create('en', 'English', false);
        $german = Hilos::$db->languages->actions->create('de', 'Deutsch', false);
        $britain = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        self::createLocale($english, null);
        self::createLocale($english, $britain);
        Hilos::$db->languageNames->actions->createManual($german, $english, null, 'German');
        Hilos::$db->countryNames->actions->createManual($britain, $english, null, 'United Kingdom');
    }

    /** @throws DatabaseException When dropping the stub tables fails */
    protected function tearDown(): void
    {
        ExecutionContext::setCurrentAgentId(null);
        TruthSourceRegistry::unregisterAgent(self::OWNER_AGENT_ID);
        SourceChangeBus::reset();
        Hilos::$db = $this->previousDb;
        self::runStubs(down: true);
        Schema::reset();

        if ($this->previousDefaultLanguage === false) {
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        } else {
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=' . $this->previousDefaultLanguage);
        }

        parent::tearDown();
    }

    private static function uniqueTestKey(string $prefix): string
    {
        return 'hil108-' . $prefix . '-' . bin2hex(random_bytes(4));
    }

    private static function gatewayCertificateFile(): string
    {
        return dirname(__DIR__, 2) . '/docker/stand-gateway/tls/server.pem';
    }

    private static function gatewayCaFile(): string
    {
        return dirname(__DIR__, 2) . '/docker/stand-gateway/tls/ca.pem';
    }

    private static function hasReleaseSubscriber(string $path, string $behaviorKey): bool
    {
        $subscribers = new ReflectionProperty(Store::class, 'releaseSubscribers')->getValue(null);

        return isset($subscribers[$path][$behaviorKey]) && $subscribers[$path][$behaviorKey] !== [];
    }

    /**
     * @param Language $language Language of the locale
     * @param ?Country $country Country of the locale, or null for the base locale
     * @return Locale Created locale row
     * @throws HilosException When the locale cannot be created
     */
    private static function createLocale(Language $language, ?Country $country): Locale
    {
        return Hilos::$db->locales->actions->create(
            $language,
            $country,
            new LocaleFormats(
                'YYYY-MM-DD',
                'HH:mm:ss',
                '1,000.00',
                '+XX-XXXX-XXXX',
                'Street, House, City, Index',
                MeasurementSystem::METRIC,
                'und',
                Weekday::MONDAY,
            ),
        );
    }

    /** @throws DatabaseException When executing a stub SQL file fails */
    private static function runStubs(bool $down): void
    {
        foreach ($down ? array_reverse(self::TABLES) : self::TABLES as $table) {
            $stub = $down
                ? dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_{$table}_down.sql"
                : dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_{$table}.sql";
            Database::sqlRun((string)file_get_contents($stub));
        }
    }

    /**
     * Starts a local StandGatewayTlsServer on 127.0.0.1:0, executes the test body, and cleans up
     * every tracked fetcher, published gateway key, socket watch, server, and event loop in finally.
     *
     * @param list<string> $keys Gateway keys forgotten via POST /cldr/test/forget before stopping the server
     * @param Closure(EventLoop, int, Closure(CldrReleaseFetcher): CldrReleaseFetcher): void $scenario Test body
     */
    private function runAgainstLocalGateway(array $keys, Closure $scenario): void
    {
        $loop = new EventLoop();
        $server = new StandGatewayTlsServer(self::LOCAL_HOST, 0, self::gatewayCertificateFile());
        $server->setClientSocketDetacher(new readonly class ($loop) implements ClientSocketDetacher {
            public function __construct(private EventLoop $loop)
            {
            }

            public function detachClientSocket(ClientInterface $client): void
            {
                $socket = $client->getSocket();
                if ($socket !== null) {
                    $this->loop->unregister($socket);
                }
            }
        });
        $server->prepareTlsContexts();
        $this->assertTrue($server->start());
        $server->setClientSocketAttacher(static function (ClientInterface $client) use ($loop, $server): void {
            $client->attachEventLoop($loop, static function () use ($server, $client): void {
                try {
                    $client->read();
                    $client->onTick();
                    $client->write();
                    if ($client->shouldClose()) {
                        $server->dropClient($client);
                    }
                } catch (Throwable) {
                    $server->dropClient($client);
                }
            });
        });

        $serverSocket = $server->getSocket();
        $this->assertNotNull($serverSocket);
        $loop->registerRead($serverSocket, static function () use ($server): void {
            $server->acceptConnection();
        });

        $boundIp = self::LOCAL_HOST;
        $port = 0;
        $this->assertTrue(socket_getsockname($serverSocket, $boundIp, $port));
        $this->assertGreaterThan(0, $port);

        /** @var list<CldrReleaseFetcher> $fetchers */
        $fetchers = [];
        $trackFetcher = static function (CldrReleaseFetcher $fetcher) use (&$fetchers): CldrReleaseFetcher {
            $fetchers[] = $fetcher;

            return $fetcher;
        };

        $primaryFailure = null;
        try {
            $scenario($loop, $port, $trackFetcher);
        } catch (Throwable $failure) {
            $primaryFailure = $failure;
            throw $failure;
        } finally {
            try {
                foreach ($fetchers as $fetcher) {
                    $fetcher->close();
                }
                foreach ($keys as $key) {
                    try {
                        $this->forgetKey($loop, $port, $key);
                    } catch (Throwable $cleanupFailure) {
                        if ($primaryFailure === null) {
                            throw $cleanupFailure;
                        }
                    }
                }
            } finally {
                $liveSocket = $server->getSocket();
                if ($liveSocket !== null) {
                    $loop->unregister($liveSocket);
                }
                try {
                    $server->stop();
                } finally {
                    $loop->cleanup();
                }
            }
        }
    }

    /**
     * Builds a fetcher client factory targeting 127.0.0.1:$port with verified TLS against ca.pem
     * and the endpoint's canonical peer name.
     *
     * @param int $port Bound local gateway port
     * @param ?Closure(AsyncHttpClient, CldrRegistryEndpoint, string): void $onClient Optional observer for created clients
     * @return Closure(CldrRegistryEndpoint, string): AsyncHttpClient Client factory for CldrReleaseFetcher
     */
    private function createClientFactory(int $port, ?Closure $onClient = null): Closure
    {
        $caFile = self::gatewayCaFile();

        return static function (CldrRegistryEndpoint $endpoint, string $path) use ($port, $caFile, $onClient): AsyncHttpClient {
            $client = new LocalGatewayAsyncHttpClient(self::LOCAL_HOST, $port, $path, $caFile, $endpoint->host);
            if ($onClient !== null) {
                $onClient($client, $endpoint, $path);
            }

            return $client;
        };
    }

    /**
     * Publishes one CLDR test release through POST /cldr/test/release.
     *
     * @param EventLoop $loop Gateway event loop
     * @param int $port Bound local gateway port
     * @param string $key Test namespace key
     * @param string $version Release version to publish
     * @param array<string, string> $parts Optional explicit package modes
     * @param list<array{list: string, locale: string, code: string}> $omit Optional display-name omissions
     */
    private function publishRelease(
        EventLoop $loop,
        int $port,
        string $key,
        string $version,
        array $parts = [],
        array $omit = [],
    ): void {
        $payload = ['key' => $key, 'version' => $version];
        if ($parts !== []) {
            $payload['parts'] = (object)$parts;
        }
        if ($omit !== []) {
            $payload['omit'] = $omit;
        }

        $this->assertSame(['ok' => true], $this->gatewayPost($loop, $port, self::GATEWAY_PATH_RELEASE, $payload));
    }

    /** Removes one test key and its unspent behaviors/releases via POST /cldr/test/forget. */
    private function forgetKey(EventLoop $loop, int $port, string $key): void
    {
        $this->assertSame(['ok' => true], $this->gatewayPost($loop, $port, self::GATEWAY_PATH_FORGET, ['key' => $key]));
    }

    /**
     * Declares a one-shot provider behavior through POST /test/behavior.
     *
     * @param EventLoop $loop Gateway event loop
     * @param int $port Bound local gateway port
     * @param string $path Provider route template
     * @param string $behaviorKey Provider behavior key (<key>:<package>)
     * @param array<string, mixed> $levers Behavior levers
     */
    private function declareBehavior(
        EventLoop $loop,
        int $port,
        string $path,
        string $behaviorKey,
        array $levers,
    ): void {
        $payload = [
            Behavior::FIELD_PATH => $path,
            Behavior::FIELD_KEY => $behaviorKey,
            ...$levers,
        ];

        $this->assertSame(['ok' => true], $this->gatewayPost($loop, $port, self::GATEWAY_PATH_BEHAVIOR, $payload));
    }

    /** Releases one held provider response through POST /test/release. */
    private function releaseHeldResponse(EventLoop $loop, int $port, string $path, string $behaviorKey): void
    {
        $this->assertSame(['ok' => true], $this->gatewayPost($loop, $port, self::GATEWAY_PATH_WAIT_RELEASE, [
            Behavior::FIELD_PATH => $path,
            Behavior::FIELD_KEY => $behaviorKey,
        ]));
    }

    /**
     * Sends a JSON POST request to the local TLS gateway using non-blocking ticks without sleeps.
     *
     * @param EventLoop $loop Gateway event loop
     * @param int $port Bound local gateway port
     * @param string $path Gateway endpoint path
     * @param array<string, mixed> $payload JSON-encodable request body
     * @return array<string, mixed> Decoded JSON response object
     */
    private function gatewayPost(EventLoop $loop, int $port, string $path, array $payload): array
    {
        $client = new LocalGatewayAsyncHttpClient(
            self::LOCAL_HOST,
            $port,
            $path,
            self::gatewayCaFile(),
            self::GATEWAY_PEER_NAME,
        );
        $client->timeout = self::CONTROL_TIMEOUT_MS;
        $client->setRequestOptions(
            method: HttpConstants::METHOD_POST,
            path: $path,
            body: json_encode($payload, JSON_THROW_ON_ERROR),
            headers: [
                HttpConstants::HEADER_HOST => self::GATEWAY_PEER_NAME,
                HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON,
            ],
        );

        try {
            $client->startNewRequest(self::INITIAL_CLOCK_MS);
            for ($step = 0; $step < self::MAX_CONTROL_STEPS; $step++) {
                $loop->tick();
                $client->tick(self::INITIAL_CLOCK_MS);
                if ($client->hasResult()) {
                    $response = $client->consumeResult();
                    $this->assertSame(HttpConstants::HTTP_OK, $response->statusCode);
                    $decoded = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
                    $this->assertIsArray($decoded);

                    return $decoded;
                }
            }
        } finally {
            $client->reset();
            $loop->tick();
        }

        self::fail("Gateway POST {$path} did not complete within " . self::MAX_CONTROL_STEPS . ' steps');
    }

    /** Drives the gateway loop and fetcher until a terminal step (Succeeded or Failed). */
    private function driveToTerminal(EventLoop $loop, CldrReleaseFetcher $fetcher): CatalogUpdateStep
    {
        for ($step = 0; $step < self::MAX_ADVANCE_STEPS; $step++) {
            $loop->tick();
            $outcome = $fetcher->advance();
            if ($outcome !== CatalogUpdateStep::Pending) {
                $loop->tick();

                return $outcome;
            }
        }

        self::fail('CLDR release fetcher did not reach a terminal step within ' . self::MAX_ADVANCE_STEPS . ' steps');
    }

    /** Drives the gateway loop and fetcher until the held request registers its release subscriber. */
    private function waitForReleaseSubscriber(
        EventLoop $loop,
        CldrReleaseFetcher $fetcher,
        string $path,
        string $behaviorKey,
    ): void {
        for ($step = 0; $step < self::MAX_ADVANCE_STEPS; $step++) {
            $loop->tick();
            $this->assertSame(CatalogUpdateStep::Pending, $fetcher->advance());
            $loop->tick();
            if (self::hasReleaseSubscriber($path, $behaviorKey)) {
                return;
            }
        }

        self::fail("Gateway did not register a release subscriber for {$path} ({$behaviorKey})");
    }

    /**
     * Reads independent SQL snapshots of all five i18n reference tables ordered by primary key.
     *
     * @return array<string, list<array<string, mixed>>> Rows keyed by table name
     */
    private function snapshotReferenceTables(): array
    {
        $snapshot = [];
        foreach (self::TABLES as $table) {
            $rows = Database::sql("SELECT * FROM `{$table}` ORDER BY `id`")->rows();
            $this->assertNotEmpty($rows, "Expected control rows in {$table}");
            $snapshot[$table] = $rows;
        }

        return $snapshot;
    }
}

/** The framework's reference catalogs with no project extension. */
final class CldrFetcherTestDbContext extends HilosDbContext
{
}

/**
 * Async HTTP client connecting to the local StandGatewayTlsServer while keeping production
 * peer verification enabled against the gateway's ca.pem and canonical peer name.
 */
final class LocalGatewayAsyncHttpClient extends AsyncHttpClient
{
    public function __construct(
        string $connectHost,
        int $connectPort,
        string $path,
        private readonly string $caFile,
        private readonly string $peerName,
    ) {
        parent::__construct($connectHost, $connectPort, $path, true);
    }

    /**
     * Preserves production TLS verification options and adds the gateway test CA and peer name.
     *
     * @return array<string, array<string, mixed>> Stream context options
     */
    protected function streamContextOptions(): array
    {
        $options = parent::streamContextOptions();
        $options['ssl']['cafile'] = $this->caFile;
        $options['ssl']['peer_name'] = $this->peerName;

        return $options;
    }
}
