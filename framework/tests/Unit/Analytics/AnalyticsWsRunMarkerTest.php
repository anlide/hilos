<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Cluster\ClusterContext;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsWsRunMarker;
use Hilos\Core\Daemon\DaemonDeparture;
use Hilos\Environment\EnvAccessor;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The marker of a master launch (HIL-2742), on a real temporary directory: its lock is observed
 * through a second descriptor of this process, without another process or a pause.
 */
final class AnalyticsWsRunMarkerTest extends TestCase
{
    private const string NODE = HilosClusterNode::STANDALONE_NODE_ID;

    private const string RUN_KEY = '0123456789abcdef0123456789abcdef';

    private const string OTHER_RUN_KEY = 'fedcba9876543210fedcba9876543210';

    /** @var int Close-on-exec bit of the flags the kernel reports for a descriptor */
    private const int O_CLOEXEC = 02000000;

    private string $root = '';

    private string $path = '';

    private string $logDir = '';

    private ?FsContext $previousFs;
    private ?EnvAccessor $previousEnv;
    private ?ClusterContext $previousCluster;
    private string|false $previousAppEnv;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/hilos-analytics-run-' . bin2hex(random_bytes(6));
        $this->path = $this->root . '/test/node';
        $this->logDir = $this->root . '-log';
        mkdir($this->logDir);
        Logger::setLogFile($this->logDir . '/daemon.log');
        $this->previousFs = Hilos::$fs;
        $this->previousEnv = Hilos::$env;
        $this->previousCluster = Hilos::$cluster;
        $this->previousAppEnv = getenv(EnvConstants::APP_ENV->name);
        putenv(EnvConstants::APP_ENV->name . '=test');
        Hilos::$env = new EnvAccessor();
        Hilos::$cluster = null;
        Hilos::$fs = new class($this->root) extends FsContext {
            /** @param string $path Root of the fixture's node journal, not created here */
            public function __construct(string $path)
            {
                $this->registerDirectory(self::ANALYTICS_JOURNAL, $path, DirectoryScope::NODE);
            }

            /** Registration is supplied by the fixture constructor. */
            public function configure(): void
            {
            }
        };
    }

    protected function tearDown(): void
    {
        Hilos::$fs = $this->previousFs;
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        putenv(EnvConstants::APP_ENV->name . ($this->previousAppEnv === false ? '' : '=' . $this->previousAppEnv));
        Logger::resetLogFile();
        $this->removeTree($this->logDir);
        $this->removeTree($this->root);

        parent::tearDown();
    }

    /** The end is recorded once the holder let go, never while it serves. */
    public function testTheMarkerIsHeldForTheWholeServiceAndProvesTheEndOnlyAfterIt(): void
    {
        $collector = new AnalyticsCollector();
        $name = 'ws-run-' . $collector->wsRunKey() . '.lock';
        $ended = [];
        $recordEnd = static function (string $runKey) use (&$ended): void {
            $ended[] = $runKey;
        };

        $departure = AnalyticsWsRunMarker::during($collector, function () use ($collector, $name, $recordEnd): DaemonDeparture {
            self::assertSame([$name], $this->files(), 'a published marker leaves no temp file');
            self::assertSame(0600, fileperms($this->path . '/' . $name) & 0777);
            self::assertSame(0700, fileperms($this->path) & 0777);
            self::assertSame(
                ['node' => self::NODE, 'runKey' => $collector->wsRunKey()],
                json_decode((string)file_get_contents($this->path . '/' . $name), true),
            );
            self::assertTrue($this->isClosedOnExec($this->path . '/' . $name), 'a worker must not inherit the lock');
            self::assertNull(AnalyticsWsRunMarker::endIfFree($this->path . '/' . $name, self::NODE, $recordEnd));

            return DaemonDeparture::Failed;
        });

        self::assertSame(DaemonDeparture::Failed, $departure);
        self::assertSame([], $ended);
        self::assertSame([$name], $this->files(), 'the service itself leaves the marker to the journal agent');

        self::assertSame($collector->wsRunKey(), AnalyticsWsRunMarker::endIfFree($this->path . '/' . $name, self::NODE, $recordEnd));
        self::assertSame([$collector->wsRunKey()], $ended);
        self::assertSame([], $this->files());
        self::assertSame('', $this->log());
    }

    /** @return iterable<string, array{string, string}> File name and content that prove nothing on this node */
    public static function markersWithoutEvidence(): iterable
    {
        $whole = '{"node":"' . self::NODE . '","runKey":"' . self::RUN_KEY . '"}';

        yield 'another node' => ['ws-run-' . self::RUN_KEY . '.lock', '{"node":"node-2","runKey":"' . self::RUN_KEY . '"}'];
        yield 'another launch inside' => ['ws-run-' . self::OTHER_RUN_KEY . '.lock', $whole];
        yield 'empty after a machine crash' => ['ws-run-' . self::RUN_KEY . '.lock', ''];
        yield 'cut in the middle' => ['ws-run-' . self::RUN_KEY . '.lock', substr($whole, 0, -5)];
        yield 'never published' => ['ws-run-' . self::RUN_KEY . '.tmp', $whole];
        yield 'uppercase key' => ['ws-run-' . strtoupper(self::RUN_KEY) . '.lock', $whole];
    }

    /**
     * @param string $name File name
     * @param string $content File content
     */
    #[DataProvider('markersWithoutEvidence')]
    public function testAMarkerOfAnotherNodeOrAnIncompleteOneProvesNothingAndStays(string $name, string $content): void
    {
        mkdir($this->path, 0700, true);
        file_put_contents($this->path . '/' . $name, $content);

        self::assertNull(AnalyticsWsRunMarker::endIfFree(
            $this->path . '/' . $name,
            self::NODE,
            static fn(string $runKey) => self::fail("Nothing proves the end of {$runKey}"),
        ));

        self::assertSame([$name], $this->files());
        self::assertSame($content, file_get_contents($this->path . '/' . $name));
    }

    /** A failed marker costs a warning; a failed service passes through; a failed record keeps the marker for a repeat. */
    public function testEveryFailureStaysWithItsOwner(): void
    {
        $failure = new FileWriteException('the service failed on a file of its own');
        $calls = 0;
        $serve = static function () use (&$calls, $failure): never {
            $calls++;

            throw $failure;
        };

        file_put_contents($this->root, 'blocks the journal directory');
        $collector = new AnalyticsCollector();
        self::assertSame(DaemonDeparture::Stopped, AnalyticsWsRunMarker::during($collector, static function () use (&$calls): DaemonDeparture {
            $calls++;

            return DaemonDeparture::Stopped;
        }));
        self::assertSame(1, $calls);
        self::assertSame(1, substr_count($this->log(), 'Analytics has no marker of this master launch'));

        unlink($this->root);
        $published = $this->path . '/ws-run-' . $collector->wsRunKey() . '.lock';
        mkdir($this->path, 0700, true);
        file_put_contents($published, 'already published');
        self::assertSame($failure, $this->failureOf($collector, $serve));
        self::assertSame(2, $calls);
        self::assertSame(2, substr_count($this->log(), 'Analytics has no marker of this master launch'));
        self::assertSame([basename($published)], $this->files(), 'the temp file of the failed publication is gone');
        self::assertSame('already published', file_get_contents($published));

        unlink($published);
        self::assertSame($failure, $this->failureOf($collector, $serve));
        self::assertSame(3, $calls);
        self::assertSame(2, substr_count($this->log(), 'Analytics has no marker of this master launch'), 'the marker was fine this time');

        $refusal = new RuntimeException('the end was not recorded');
        try {
            AnalyticsWsRunMarker::endIfFree($published, self::NODE, static fn(string $runKey): never => throw $refusal);
            self::fail('A failure of the recorder must reach the caller');
        } catch (RuntimeException $caught) {
            self::assertSame($refusal, $caught);
        }
        self::assertSame([basename($published)], $this->files());
        self::assertSame(
            $collector->wsRunKey(),
            AnalyticsWsRunMarker::endIfFree($published, self::NODE, static function (string $runKey): void {
            }),
        );
        self::assertSame([], $this->files());
    }

    /** A project without analytics serves as it always did, with no key, no directory and no word in the log. */
    public function testWithoutACollectorTheServiceRunsAndNoFileIsTouched(): void
    {
        Hilos::$fs = null;
        $calls = 0;

        self::assertSame(DaemonDeparture::Stopped, AnalyticsWsRunMarker::during(null, static function () use (&$calls): DaemonDeparture {
            $calls++;

            return DaemonDeparture::Stopped;
        }));

        self::assertSame(1, $calls);
        self::assertDirectoryDoesNotExist($this->root);
        self::assertSame('', $this->log());
    }

    /**
     * @param AnalyticsCollector $collector Collector of the launch
     * @param callable(): DaemonDeparture $serve Service that throws
     * @return FileWriteException What came out of the marker
     */
    private function failureOf(AnalyticsCollector $collector, callable $serve): FileWriteException
    {
        try {
            AnalyticsWsRunMarker::during($collector, $serve);
        } catch (FileWriteException $failure) {
            return $failure;
        }

        self::fail('The failure of the service was swallowed');
    }

    /**
     * Asks the kernel about the one descriptor of this process that is open on the file.
     *
     * @param string $path Absolute path of the open file
     * @return bool Whether a child process would find the descriptor closed
     */
    private function isClosedOnExec(string $path): bool
    {
        $flags = [];
        foreach (array_diff((array)scandir('/proc/self/fd'), ['.', '..']) as $descriptor) {
            if (@readlink('/proc/self/fd/' . $descriptor) === $path) {
                preg_match('/^flags:\s+([0-7]+)$/m', (string)file_get_contents('/proc/self/fdinfo/' . $descriptor), $match);
                $flags[] = octdec($match[1]);
            }
        }
        self::assertCount(1, $flags, 'the marker is held by one descriptor');

        return ($flags[0] & self::O_CLOEXEC) === self::O_CLOEXEC;
    }

    /**
     * @return list<string> Files of the journal's subdirectory, sorted
     */
    private function files(): array
    {
        $files = array_values(array_diff((array)scandir($this->path), ['.', '..']));
        sort($files);

        return $files;
    }

    /**
     * @return string Every line this case logged
     */
    private function log(): string
    {
        $log = '';
        foreach (array_diff((array)scandir($this->logDir), ['.', '..']) as $entry) {
            $log .= (string)file_get_contents($this->logDir . '/' . $entry);
        }

        return $log;
    }

    /**
     * @param string $path Directory to remove with everything under it
     */
    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach (array_diff((array)scandir($path), ['.', '..']) as $entry) {
            $child = $path . '/' . $entry;
            is_dir($child) ? $this->removeTree($child) : unlink($child);
        }

        rmdir($path);
    }
}
