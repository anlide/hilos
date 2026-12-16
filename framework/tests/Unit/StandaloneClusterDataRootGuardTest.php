<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Composer\Autoload\ClassLoader;
use Demo\ConcertTickets\Constants\ConcertTicketsEnvConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Fs\Context\FsContext;
use Hilos\Hilos;
use Hilos\Tests\Fixtures\StandComposeReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Checks standalone cluster mounts and the directories declared by the real projects. */
final class StandaloneClusterDataRootGuardTest extends TestCase
{
    use StandComposeReader;

    private const array DEMOS = [
        'binance-btc-tracker' => 'BinanceBtcTracker',
        'online-testing' => 'OnlineTesting',
        'ecommerce-shop' => 'EcommerceShop',
        'concert-tickets' => 'ConcertTickets',
        'roblox-game-server' => 'RobloxGameServer',
        'file-gallery-manager' => 'FileGalleryManager',
    ];

    private const string ROOT_EXPRESSION = '${HILOS_CLUSTER_DATA_DIR:-../../data}';
    private const string OVERRIDE_ROOT = '/srv/hilos/shared/cluster-data';
    private const string DATA_TARGET = '/app/data';

    private static ClassLoader $demoLoader;

    /** Isolates demo autoloading from the rest of the framework suite. */
    public static function setUpBeforeClass(): void
    {
        self::$demoLoader = new ClassLoader();
        foreach (self::DEMOS as $demo => $name) {
            self::$demoLoader->addPsr4("Demo\\{$name}\\", __DIR__ . "/../../../demo/{$demo}/backend");
        }
        self::$demoLoader->register();
    }

    /** Releases the demo loader after the last dataset. */
    public static function tearDownAfterClass(): void
    {
        self::$demoLoader->unregister();
    }

    /** @return iterable<string, array{string, string}> Demo directory and namespace suffix */
    public static function demos(): iterable
    {
        foreach (self::DEMOS as $demo => $name) {
            yield $demo => [$demo, $name];
        }
    }

    /** @return iterable<string, array{string, string, string, ?string}> Demo and its additional entry read */
    public static function entryReads(): iterable
    {
        foreach ([
            'binance-btc-tracker' => ['/status', 'status', FsContext::STATUS],
            'online-testing' => ['/status', 'status', FsContext::STATUS],
            'concert-tickets' => ['/published', 'files/published', FsContext::FILES],
            'roblox-game-server' => ['/published', 'files/published', FsContext::FILES],
            'file-gallery-manager' => ['/status', 'status', null],
        ] as $demo => [$target, $source, $directory]) {
            yield $demo => [$demo, $target, $source, $directory];
        }
    }

    /**
     * @param string $demo Demo directory
     * @param string $name Namespace suffix
     */
    #[DataProvider('demos')]
    public function testStandaloneNodeUsesWritableSharedRoot(string $demo, string $name): void
    {
        $mounts = $this->standaloneMounts($demo, 'node');
        $this->assertMount($demo, $mounts, self::DATA_TARGET, '', 'rw');

        $hostRoot = $this->dataRoot($demo);
        foreach ($this->clusterPaths($name) as $directory => $path) {
            $containerPath = self::DATA_TARGET . substr('/' . $this->normalized($path), strlen($hostRoot));
            foreach (array_keys($mounts) as $target) {
                $target = '/' . $this->normalized($target);
                if (str_starts_with($target, self::DATA_TARGET . '/')) {
                    self::assertFalse(
                        str_starts_with($containerPath . '/', $target . '/') || str_starts_with($target . '/', $containerPath . '/'),
                        "{$demo} node mount {$target} shadows {$directory} at {$containerPath}",
                    );
                }
            }
        }
    }

    /**
     * @param string $demo Demo directory
     * @param string $name Namespace suffix
     */
    #[DataProvider('demos')]
    public function testDeclaredClusterDirectoriesStayUnderProjectData(string $demo, string $name): void
    {
        $directories = $this->clusterPaths($name);
        self::assertNotEmpty($directories, "{$demo} has no declared cluster paths");
        foreach ($directories as $directory => $path) {
            self::assertStringStartsWith('/', $path, "{$demo} {$directory} path {$path} must be absolute");
            self::assertStringStartsWith(
                $this->dataRoot($demo) . '/',
                '/' . $this->normalized($path),
                "{$demo} {$directory} path {$path} must be under its project data directory",
            );
        }
    }

    /**
     * @param string $demo Demo directory
     * @param string $additionalTarget Target beside the export mount
     * @param string $additionalSource Source relative to the data root
     * @param ?string $additionalDirectory Registered name, null for File Gallery Manager's status mount
     */
    #[DataProvider('entryReads')]
    public function testStandaloneEntryReadsFromSharedRoot(
        string $demo,
        string $additionalTarget,
        string $additionalSource,
        ?string $additionalDirectory,
    ): void {
        $mounts = $this->standaloneMounts($demo, 'entry');
        $reads = [
            '/data_export' => ['data_export', FsContext::DATA_EXPORT],
            $additionalTarget => [$additionalSource, $additionalDirectory],
        ];
        $paths = $this->clusterPaths(self::DEMOS[$demo]);
        foreach ($reads as $target => [$source, $directory]) {
            $this->assertMount($demo, $mounts, $target, '/' . $source, 'ro');
            if ($directory !== null) {
                self::assertArrayHasKey($directory, $paths, "{$demo} entry mount {$target} requires cluster directory {$directory}");
                self::assertSame(
                    $this->dataRoot($demo) . '/' . $source,
                    '/' . $this->normalized($paths[$directory]),
                    "{$demo} entry mount {$target} must match registered {$directory} path {$paths[$directory]}",
                );
            }
        }

        $sharedRoots = $this->sharedRoots($demo);
        foreach (array_diff_key($mounts, $reads) as $target => $mount) {
            self::assertDoesNotMatchRegularExpression(
                '/\$(?:\{HILOS_CLUSTER_DATA_DIR\}|HILOS_CLUSTER_DATA_DIR\b)/',
                $mount['source'],
                "{$demo} entry mount {$target} uses a shared root reference without a fallback in {$mount['source']}",
            );
            foreach ($sharedRoots as $value => $root) {
                $source = $this->resolvedSource($demo, $mount['source'], $value);
                self::assertFalse(
                    str_starts_with($source . '/', $root . '/'),
                    "{$demo} entry mount {$target} unexpectedly reads {$source} from shared root {$root}",
                );
            }
        }
    }

    /**
     * @param string $name Namespace suffix
     * @return array<string, string> Effective cluster directories, including cluster tmp
     */
    private function clusterPaths(string $name): array
    {
        $app = "Demo\\{$name}\\Hilos";
        $catalog = "Demo\\{$name}\\Environment\\{$name}EnvCatalog";
        $previousEnv = Hilos::$env;
        $previousFs = Hilos::$fs;
        $previousOverrides = [];
        foreach ([EnvConstants::HILOS_IP_COUNTRY_DIR->name, ConcertTicketsEnvConstants::CONCERT_TICKETS_FILES_PUBLISHED_DIR] as $key) {
            $previousOverrides[$key] = getenv($key);
            putenv($key);
        }

        try {
            Hilos::$env = new EnvAccessor($catalog);
            Hilos::$fs = null;
            $app::initFs();
            self::assertInstanceOf(FsContext::class, Hilos::$fs, "{$app} must register a filesystem context");

            return Hilos::$fs->clusterDirectories();
        } finally {
            Hilos::$fs = $previousFs;
            Hilos::$env = $previousEnv;
            foreach ($previousOverrides as $key => $value) {
                putenv($value === false ? $key : "{$key}={$value}");
            }
        }
    }

    /**
     * @param string $demo Demo directory
     * @param string $service Standalone service name and Compose part
     * @return array<string, array{source: string, target: string, mode: string, path: string, part?: string}> Mounts keyed by target
     */
    private function standaloneMounts(string $demo, string $service): array
    {
        $path = "demo/{$demo}/docker/cluster/{$service}.yml";
        $services = $this->serviceLayers($path, $this->linesOf($path), [], verifyRoster: true);
        self::assertArrayHasKey($service, $services, $path);
        $mounts = $this->mountsOfService($services[$service]['layers']);
        if (is_string($mounts)) {
            self::fail("{$path} {$service}: {$mounts}");
        }

        return $mounts;
    }

    /**
     * @param string $demo Demo directory
     * @param array<string, array{source: string, target: string, mode: string, path: string, part?: string}> $mounts Mounts keyed by target
     * @param string $target Container path
     * @param string $suffix Source suffix below the shared root, or empty for the root itself
     * @param string $mode Expected `rw` or `ro` mode
     */
    private function assertMount(string $demo, array $mounts, string $target, string $suffix, string $mode): void
    {
        self::assertArrayHasKey($target, $mounts, "{$demo} mount {$target} is missing");
        $mount = $mounts[$target];
        self::assertSame($mode, $mount['mode'], "{$demo} mount {$target} mode");

        foreach ($this->sharedRoots($demo) as $value => $root) {
            self::assertSame(
                $root . $suffix,
                $this->resolvedSource($demo, $mount['source'], $value),
                "{$demo} mount {$target} source with root {$value}",
            );
        }
    }

    /**
     * @param string $demo Demo directory
     * @return array<string, string> Compose root values and their absolute paths
     */
    private function sharedRoots(string $demo): array
    {
        $examplePath = "demo/{$demo}/docker/cluster/standalone.env.example";
        foreach ($this->linesOf($examplePath) as $line) {
            if (preg_match('~^\s*HILOS_CLUSTER_DATA_DIR\s*=\s*(/\S+)(?:\s+#.*)?\s*$~', $line, $matches) === 1) {
                return [
                    '../../data' => $this->dataRoot($demo),
                    self::OVERRIDE_ROOT => self::OVERRIDE_ROOT,
                    $matches[1] => '/' . $this->normalized($matches[1]),
                ];
            }
        }

        self::fail("{$examplePath} must set HILOS_CLUSTER_DATA_DIR to an absolute path");
    }

    /**
     * @param string $demo Demo directory
     * @param string $source Compose mount source
     * @param string $rootValue Value substituted for the shared root expression
     * @return string Normalized source after interpolation
     */
    private function resolvedSource(string $demo, string $source, string $rootValue): string
    {
        $source = str_replace(self::ROOT_EXPRESSION, $rootValue, $source);
        if (str_starts_with($source, './') || str_starts_with($source, '../')) {
            $source = $this->repositoryRoot() . "/demo/{$demo}/docker/cluster/{$source}";
        }

        return '/' . $this->normalized($source);
    }

    /**
     * @param string $demo Demo directory
     * @return string Normalized absolute checkout data path
     */
    private function dataRoot(string $demo): string
    {
        return '/' . $this->normalized($this->repositoryRoot() . "/demo/{$demo}/data");
    }
}
