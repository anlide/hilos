<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Environment;

use FilesystemIterator;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Daemon\DaemonApplication;
use Hilos\Core\Daemon\DaemonContext;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Process;
use Hilos\Core\Router\SignalRouter;
use Hilos\Database\DatabaseGuarantee;
use Hilos\Database\Migration\FrameworkMigrationInstaller;
use Hilos\Database\Migration\FrameworkMigrationProject;
use Hilos\Environment\InstallationOrigins;
use Hilos\Hilos;
use Hilos\Log\LogRootOwnerMarker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Real-process startup tests for the HILOS_ORIGINS gate in {@see DaemonApplication::run()}, for the
 * comparison of language addresses with that list and for the session cookie coverage line (HIL-2813).
 *
 * Spawns a child PHP process through {@see Process} as the last step of the cross-process ladder
 * (docs/agents/testing/writing-tests.md): DaemonApplication::run() terminates via exit() on both
 * startup refusal and normal shutdown, so PHPUnit cannot run it in-process; e2e stands always boot
 * with valid HILOS_ORIGINS and cannot observe a pre-socket refusal before log-root claim or
 * DaemonManager::boot(), and no external service is missing so the stand gateway does not fit.
 */
final class InstallationOriginsDaemonStartupTest extends TestCase
{
    /** Maximum time a child daemon startup process may take to exit. */
    private const float PROCESS_TIMEOUT_SECONDS = 10.0;

    /** Poll interval while waiting for the child process to exit. */
    private const int PROCESS_POLL_INTERVAL_US = 5_000;

    /** @var list<Process> Processes spawned by the running test, stopped unconditionally in teardown */
    private array $spawned = [];

    /** @var ?string Temporary project root created for the current test */
    private ?string $projectRoot = null;

    protected function setUp(): void
    {
        parent::setUp();

        $root = sys_get_temp_dir() . '/hilos-origins-startup-' . bin2hex(random_bytes(8));
        if (!mkdir($root, 0775, true) && !is_dir($root)) {
            self::fail("Cannot create temporary project root {$root}");
        }
        $this->projectRoot = $root;
    }

    protected function tearDown(): void
    {
        foreach ($this->spawned as $process) {
            $process->halt();
        }
        $this->spawned = [];

        $this->removeProjectRoot();

        parent::tearDown();
    }

    /** @return iterable<string, array{?string}> Missing, empty, and whitespace-only HILOS_ORIGINS values */
    public static function missingOriginsCases(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
    }

    /** @return iterable<string, array{string}> Malformed HILOS_ORIGINS values carrying a path or invalid port */
    public static function invalidFormatOriginsCases(): iterable
    {
        yield 'origin with path' => ['https://example.org/app'];
        yield 'port above maximum' => ['https://example.org:65536'];
        yield 'port zero' => ['https://example.org:0'];
    }

    /** @return iterable<string, array{AppEnv, string}> Production-like environments declaring an http origin */
    public static function productionLikeHttpCases(): iterable
    {
        yield 'prod with http primary origin' => [AppEnv::PROD, 'http://example.org'];
        yield 'staging with http secondary origin' => [
            AppEnv::STAGING,
            'https://example.org,http://staging.example.org',
        ];
    }

    /** @param ?string $originsValue Raw HILOS_ORIGINS value, or null to omit the variable */
    #[DataProvider('missingOriginsCases')]
    public function testRefusesStartupWhenHilosOriginsIsMissingOrEmpty(?string $originsValue): void
    {
        $run = $this->runDaemon(AppEnv::TEST, $originsValue);

        self::assertSame(ExitCode::ERROR, $run['exitCode']);
        self::assertStringContainsString('Daemon failed:', $run['stderr']);
        self::assertStringContainsString('required environment values are missing:', $run['stderr']);
        self::assertStringContainsString("\n- " . EnvConstants::HILOS_ORIGINS->name, $run['stderr']);
        $this->assertLogRootUnclaimedAndBootNotCalled($run);
    }

    /** @param string $originsValue Malformed HILOS_ORIGINS declaration */
    #[DataProvider('invalidFormatOriginsCases')]
    public function testRefusesStartupWhenHilosOriginsHasPathOrInvalidPort(string $originsValue): void
    {
        $run = $this->runDaemon(AppEnv::TEST, $originsValue);

        self::assertSame(ExitCode::ERROR, $run['exitCode']);
        self::assertStringContainsString('Daemon failed:', $run['stderr']);
        self::assertStringContainsString(
            "Environment variable '" . EnvConstants::HILOS_ORIGINS->name . "'",
            $run['stderr'],
        );
        self::assertStringContainsString($originsValue, $run['stderr']);
        $this->assertLogRootUnclaimedAndBootNotCalled($run);
    }

    /**
     * @param AppEnv $appEnv Active production-like environment
     * @param string $originsValue HILOS_ORIGINS value containing an http origin
     */
    #[DataProvider('productionLikeHttpCases')]
    public function testRefusesStartupWhenProductionLikeEnvironmentUsesHttpOrigin(
        AppEnv $appEnv,
        string $originsValue,
    ): void {
        $run = $this->runDaemon($appEnv, $originsValue);

        self::assertSame(ExitCode::ERROR, $run['exitCode']);
        self::assertStringContainsString('Daemon failed:', $run['stderr']);
        self::assertStringContainsString(
            "Environment variable '" . EnvConstants::HILOS_ORIGINS->name . "'",
            $run['stderr'],
        );
        self::assertStringContainsString("APP_ENV={$appEnv->value}", $run['stderr']);
        $this->assertLogRootUnclaimedAndBootNotCalled($run);
    }

    public function testStartsReachesBootAndLoopAndExitsCleanlyWithCustomPrimaryPort(): void
    {
        $run = $this->runDaemon(AppEnv::TEST, 'https://app.example.org:8443,https://de.example.org:443');

        self::assertSame(ExitCode::SUCCESS, $run['exitCode'], "Daemon stderr:\n{$run['stderr']}");
        self::assertFileExists(LogRootOwnerMarker::pathIn($run['logRoot']));
        self::assertFileExists($run['daemonLogFile']);
        self::assertFileExists($run['probeFile']);

        $probe = $this->readProbe($run['probeFile']);
        self::assertTrue($probe['bootCalled']);
        self::assertTrue($probe['tickCalled']);
        self::assertSame('https://app.example.org:8443', $probe['bootPrimaryOrigin']);
        self::assertSame('https://app.example.org:8443', $probe['tickPrimaryOrigin']);
        self::assertSame(['https://app.example.org:8443', 'https://de.example.org'], $probe['origins']);

        $logContents = file_get_contents($run['daemonLogFile']);
        self::assertIsString($logContents);
        self::assertStringContainsString('Daemon stopped', $logContents);
    }

    public function testStartsCleanlyWithHttpOriginInNonProductionEnvironment(): void
    {
        $run = $this->runDaemon(AppEnv::DEV, 'http://localhost:5173');

        self::assertSame(ExitCode::SUCCESS, $run['exitCode'], "Daemon stderr:\n{$run['stderr']}");
        self::assertFileExists(LogRootOwnerMarker::pathIn($run['logRoot']));
        self::assertFileExists($run['daemonLogFile']);
        self::assertFileExists($run['probeFile']);

        $probe = $this->readProbe($run['probeFile']);
        self::assertTrue($probe['bootCalled']);
        self::assertTrue($probe['tickCalled']);
        self::assertSame('http://localhost:5173', $probe['bootPrimaryOrigin']);
        self::assertSame('http://localhost:5173', $probe['tickPrimaryOrigin']);
        self::assertSame(['http://localhost:5173'], $probe['origins']);
    }

    public function testRefusesStartupWhenALanguageHostIsNotInHilosOrigins(): void
    {
        $run = $this->runDaemon(
            AppEnv::TEST,
            'https://www.example.org',
            [
                EnvConstants::HILOS_DEFAULT_LANGUAGE->name => 'en',
                EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name => 'www.example.org',
                EnvConstants::HILOS_LANGUAGE_HOSTS->name => 'de=de.example.org',
            ],
            InstallationOriginsDaemonStartupTestI18nHilos::class,
        );

        self::assertSame(ExitCode::ERROR, $run['exitCode']);
        self::assertStringContainsString(
            "Daemon failed: Environment variable 'HILOS_LANGUAGE_HOSTS' has a host that HILOS_ORIGINS does not list in 'de=de.example.org'",
            $run['stderr'],
        );
        $this->assertLogRootUnclaimedAndBootNotCalled($run);
    }

    public function testLogsSessionCookieCoverageOnceBeforeTheManagerRuns(): void
    {
        $run = $this->runDaemon(
            AppEnv::TEST,
            'https://app.example.net,https://www.example.org,https://ws.example.org:8443',
            [EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name => 'example.org'],
        );

        self::assertSame(ExitCode::SUCCESS, $run['exitCode'], "Daemon stderr:\n{$run['stderr']}");
        $logContents = file_get_contents($run['daemonLogFile']);
        self::assertIsString($logContents);
        $coverage = "Session cookie domain 'example.org' covers installation hosts: www.example.org, ws.example.org; "
            . 'outside it: app.example.net (primary)';
        self::assertSame(1, substr_count($logContents, $coverage), "Daemon log:\n{$logContents}");
        self::assertStringContainsString('Daemon started with epoll', $logContents);
        self::assertLessThan(
            strpos($logContents, 'Daemon started with epoll'),
            strpos($logContents, $coverage),
            "Daemon log:\n{$logContents}",
        );
    }

    /**
     * Runs {@see DaemonApplication::run()} in an isolated child PHP process via `env -i`.
     *
     * @param AppEnv $appEnv Active application environment for the child process
     * @param ?string $originsValue Raw HILOS_ORIGINS value, or null to omit the variable
     * @param array<string, string> $extraEnv Further variables the child is started with, keyed by name
     * @param class-string<Hilos> $hilosClass Facade the child daemon runs as
     * @return array{
     *     exitCode: ?int,
     *     stdout: string,
     *     stderr: string,
     *     logRoot: string,
     *     daemonLogFile: string,
     *     daemonErrorLogFile: string,
     *     probeFile: string
     * } Observed child exit status, outputs, and fixture paths
     */
    private function runDaemon(
        AppEnv $appEnv,
        ?string $originsValue,
        array $extraEnv = [],
        string $hilosClass = InstallationOriginsDaemonStartupTestHilos::class,
    ): array {
        $root = $this->root();
        $this->prepareProjectFixture($root, $hilosClass);
        $logRoot = $root . '/logs';
        $daemonLogFile = $logRoot . '/daemon.log';
        $daemonErrorLogFile = $logRoot . '/daemon-error.log';
        $probeFile = $root . '/' . InstallationOriginsDaemonStartupTestManager::PROBE_FILE_NAME;

        $envArgs = ['-i'];
        $path = getenv('PATH');
        if (is_string($path) && $path !== '') {
            $envArgs[] = 'PATH=' . $path;
        }

        $env = [
            EnvConstants::HILOS_DAEMON_HOST->name => '127.0.0.1',
            EnvConstants::HTTP_STATUS_HOST->name => '127.0.0.1',
            EnvConstants::HTTP_STATUS_PORT->name => '8090',
            EnvConstants::WORKER_COMM_HOST->name => '127.0.0.1',
            EnvConstants::WORKER_COMM_PORT->name => '8091',
            EnvConstants::DAEMON_LOG_FILE->name => $daemonLogFile,
            EnvConstants::DAEMON_ERROR_LOG_FILE->name => $daemonErrorLogFile,
            EnvConstants::WEBSOCKET_HOST->name => '127.0.0.1',
            EnvConstants::WEBSOCKET_PORT->name => '8092',
            EnvConstants::APP_ENV->name => $appEnv->value,
            EnvConstants::CLUSTER_NODE_NAME->name => 'origins-startup-test-node',
            ...$extraEnv,
        ];
        if ($originsValue !== null) {
            $env[EnvConstants::HILOS_ORIGINS->name] = $originsValue;
        }

        foreach ($env as $key => $value) {
            $envArgs[] = $key . '=' . $value;
        }
        $envArgs[] = PHP_BINARY;
        $envArgs[] = $root . '/bootstrap/daemon.php';

        $process = new Process('env', $envArgs);
        $this->spawned[] = $process;

        $this->waitUntilStopped($process);

        return [
            'exitCode' => $process->getExitCode(),
            'stdout' => $process->getStdOut(),
            'stderr' => $process->getStdErr(),
            'logRoot' => $logRoot,
            'daemonLogFile' => $daemonLogFile,
            'daemonErrorLogFile' => $daemonErrorLogFile,
            'probeFile' => $probeFile,
        ];
    }

    /**
     * Asserts that a pre-claim refusal neither touched the log directory nor reached boot().
     *
     * @param array{
     *     logRoot: string,
     *     daemonLogFile: string,
     *     daemonErrorLogFile: string,
     *     probeFile: string
     * } $run Paths produced by {@see runDaemon()}
     */
    private function assertLogRootUnclaimedAndBootNotCalled(array $run): void
    {
        self::assertDirectoryDoesNotExist($run['logRoot']);
        self::assertFileDoesNotExist(LogRootOwnerMarker::pathIn($run['logRoot']));
        self::assertFileDoesNotExist($run['daemonLogFile']);
        self::assertFileDoesNotExist($run['daemonErrorLogFile']);
        self::assertFileDoesNotExist($run['probeFile']);
    }

    /**
     * Polls {@see Process::observe()} until the child process exits or the deadline expires.
     *
     * @param Process $process Spawned child daemon process
     */
    private function waitUntilStopped(Process $process): void
    {
        $deadline = microtime(true) + self::PROCESS_TIMEOUT_SECONDS;
        do {
            $status = $process->observe();
            if ($status[Process::STATUS_RUNNING] !== true) {
                return;
            }

            usleep(self::PROCESS_POLL_INTERVAL_US);
        } while (microtime(true) < $deadline);

        self::fail('the child daemon process did not stop before the deadline');
    }

    /**
     * Creates minimal .env files, framework migration baseline, and daemon bootstrap script.
     *
     * @param string $root Temporary project root
     * @param class-string<Hilos> $hilosClass Facade the daemon runs as; its features select the baseline migrations
     */
    private function prepareProjectFixture(string $root, string $hilosClass): void
    {
        foreach ([$root . '/tests', $root . '/bootstrap', $root . '/backend/Database/Migration/Schema'] as $dir) {
            if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
                self::fail("Cannot create directory {$dir}");
            }
        }

        if (file_put_contents($root . '/.env', '') === false) {
            self::fail('Cannot write temporary .env');
        }
        if (file_put_contents($root . '/tests/.env', '') === false) {
            self::fail('Cannot write temporary tests/.env');
        }

        $baseline = new FrameworkMigrationInstaller()->executeBaseline(
            new FrameworkMigrationProject(
                $root . '/backend/Database/Migration/Schema',
                $hilosClass,
            ),
        );
        self::assertFalse($baseline->hasFailures(), 'Temporary framework migration baseline must succeed');

        $autoloadPath = var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true);
        $testFilePath = var_export(__FILE__, true);
        $bootstrapDir = var_export($root . '/bootstrap', true);
        $projectRoot = var_export($root, true);
        $facade = var_export($hilosClass, true);

        $script = <<<PHP
<?php

declare(strict_types=1);

require {$autoloadPath};
require {$testFilePath};

use Hilos\Core\Daemon\DaemonApplication;
use Hilos\Tests\Unit\Environment\InstallationOriginsDaemonStartupTestManager;

DaemonApplication::run(
    {$bootstrapDir},
    {$projectRoot},
    {$facade},
    InstallationOriginsDaemonStartupTestManager::class,
    static function (): void {
    },
);
PHP;

        if (file_put_contents($root . '/bootstrap/daemon.php', $script) === false) {
            self::fail('Cannot write temporary bootstrap/daemon.php');
        }
    }

    /**
     * @param string $probeFile Absolute path to the JSON probe written by the test daemon manager
     * @return array{
     *     bootCalled: bool,
     *     tickCalled: bool,
     *     bootPrimaryOrigin: string,
     *     tickPrimaryOrigin: string,
     *     origins: list<string>
     * } Decoded startup probe payload
     */
    private function readProbe(string $probeFile): array
    {
        $raw = file_get_contents($probeFile);
        self::assertIsString($raw);
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @return string Temporary project root path */
    private function root(): string
    {
        if ($this->projectRoot === null) {
            self::fail('Temporary project root was not created');
        }

        return $this->projectRoot;
    }

    private function removeProjectRoot(): void
    {
        if ($this->projectRoot === null) {
            return;
        }
        if (is_dir($this->projectRoot)) {
            foreach (new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->projectRoot, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            ) as $entry) {
                if ($entry->isDir() && !$entry->isLink()) {
                    rmdir($entry->getPathname());
                } else {
                    unlink($entry->getPathname());
                }
            }
            rmdir($this->projectRoot);
        }
        $this->projectRoot = null;
    }
}

/**
 * Minimal Hilos facade with required database guarantees and no optional features for daemon startup tests.
 */
abstract class InstallationOriginsDaemonStartupTestHilos extends Hilos
{
    public const array FEATURES = [];

    public const array DATABASE_GUARANTEES = [
        DatabaseGuarantee::ONE_LOGICAL_DATABASE,
        DatabaseGuarantee::READ_AFTER_WRITE,
    ];
}

/**
 * The same facade with i18n switched on, for a start that has to compare language addresses with the origins.
 */
abstract class InstallationOriginsDaemonStartupTestI18nHilos extends InstallationOriginsDaemonStartupTestHilos
{
    public const array FEATURES = [HilosFeature::I18N];
}

/**
 * Minimal daemon manager that binds no listening sockets, records boot() and loop entry, and shuts down cleanly.
 */
final class InstallationOriginsDaemonStartupTestManager extends DaemonManager
{
    /** Basename of the JSON probe file written into the temporary project root. */
    public const string PROBE_FILE_NAME = 'startup-probe.json';

    private ?string $probePath = null;

    private ?string $bootPrimaryOrigin = null;

    /**
     * Records that composition reached boot() and arms an immediate first standalone tick.
     *
     * @param DaemonContext $context Resolved temporary bootstrap and project paths
     */
    public function boot(DaemonContext $context): void
    {
        parent::boot($context);

        $this->probePath = $context->projectRoot . '/' . self::PROBE_FILE_NAME;
        $origins = InstallationOrigins::fromEnv();
        $this->bootPrimaryOrigin = $origins->primaryOrigin();
        $this->writeProbe(tickCalled: false, tickPrimaryOrigin: null, origins: $origins->origins());
        $this->armRoleTickAt(0.0);
    }

    /**
     * Records loop entry, reads InstallationOrigins from Hilos::$env, and requests clean shutdown.
     */
    protected function onTickStandalone(): void
    {
        $origins = InstallationOrigins::fromEnv();
        $this->writeProbe(
            tickCalled: true,
            tickPrimaryOrigin: $origins->primaryOrigin(),
            origins: $origins->origins(),
        );
        $this->handleShutdown();
    }

    /** @return SignalRouter Empty router for startup verification */
    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    /** @return AgentManagerDaemon Stub agent manager daemon that spawns no agents */
    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new InstallationOriginsDaemonStartupTestAgentManagerDaemon();
    }

    /**
     * Persists boot and loop observations for the parent test process.
     *
     * @param bool $tickCalled Whether the main loop reached onTickStandalone()
     * @param ?string $tickPrimaryOrigin Primary origin read inside onTickStandalone(), or null before the first tick
     * @param list<string> $origins Canonical origin list read from Hilos::$env
     */
    private function writeProbe(bool $tickCalled, ?string $tickPrimaryOrigin, array $origins): void
    {
        if ($this->probePath === null) {
            return;
        }
        file_put_contents(
            $this->probePath,
            json_encode(
                [
                    'bootCalled' => true,
                    'tickCalled' => $tickCalled,
                    'bootPrimaryOrigin' => $this->bootPrimaryOrigin,
                    'tickPrimaryOrigin' => $tickPrimaryOrigin,
                    'origins' => $origins,
                ],
                JSON_THROW_ON_ERROR,
            ),
        );
    }
}

/**
 * Agent manager daemon stub that starts no agents during startup verification.
 */
final class InstallationOriginsDaemonStartupTestAgentManagerDaemon extends AgentManagerDaemon
{
    /**
     * @param string $agentType Agent type requested
     * @param ?string $agentIndex Agent index requested
     * @return AgentDaemonInterface Never returned
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new AgentDaemonCreationFailedException('startup test starts no agent');
    }
}
