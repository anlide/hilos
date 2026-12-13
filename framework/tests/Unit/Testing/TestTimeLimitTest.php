<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Testing;

use Hilos\Fs\FsPath;
use Hilos\Testing\TimeLimit\TestPreparationStartedSubscriber;
use Hilos\Testing\TimeLimit\TestTimeLimit;
use Hilos\Testing\TimeLimit\TestTimeLimitExceeded;
use Hilos\Testing\TimeLimit\TestTimeLimitExtension;
use Hilos\Testing\TimeLimit\TestTimeLimitRegistry;
use PHPUnit\Event\Code\ThrowableBuilder;
use PHPUnit\Event\Telemetry\Duration;
use PHPUnit\Event\Telemetry\Info;
use PHPUnit\Event\Telemetry\MemoryUsage;
use PHPUnit\Event\Telemetry\Php83GarbageCollectorStatusProvider;
use PHPUnit\Event\Telemetry\System;
use PHPUnit\Event\Telemetry\SystemMemoryMeter;
use PHPUnit\Event\Telemetry\SystemStopWatch;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TestTimeLimitTest extends TestCase
{
    private mixed $originalHandler;
    private bool $originalAsync;
    private int $originalAlarm;

    /** @return array<string, array{int}> Expected alarm lengths for datasets of one test method */
    public static function datasetLimits(): array
    {
        return [
            'short override' => [75],
            'long override' => [300],
            'no override' => [60],
        ];
    }

    /** Preserves the enclosing PHPUnit extension's alarm while a case tests its own instance. */
    protected function setUp(): void
    {
        $this->originalHandler = pcntl_signal_get_handler(SIGALRM);
        $this->originalAsync = pcntl_async_signals();
        $this->originalAlarm = pcntl_alarm(0);
        pcntl_alarm($this->originalAlarm);
    }

    /** Restores the enclosing handler, dispatch mode and remaining alarm even after an assertion fails. */
    protected function tearDown(): void
    {
        $this->restoreEnclosingAlarm();
    }

    /** The real XML registration already covers an ordinary test's body. */
    public function testExtensionInstallsTheAlarmHandler(): void
    {
        try {
            self::assertNotSame(SIG_DFL, pcntl_signal_get_handler(SIGALRM));
            self::assertTrue(pcntl_async_signals());
            self::assertGreaterThan(0, pcntl_alarm(0));
        } finally {
            $this->restoreEnclosingAlarm();
        }
    }

    /** A delivered signal interrupts PHP work and writes the exact first-stage diagnostic. */
    public function testAlarmInterruptsThePhpLoopAndWritesTheDiagnostic(): void
    {
        $messages = [];
        $timeLimit = new TestTimeLimit(static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        try {
            $timeLimit->arm('LoopTest::testLoop');
            try {
                while (true) {
                    posix_kill(posix_getpid(), SIGALRM);
                }
            } catch (TestTimeLimitExceeded $exception) {
                self::assertSame('Test LoopTest::testLoop exceeded the time limit of 60 seconds', $exception->getMessage());
                self::assertSame([$exception->getMessage() . PHP_EOL], $messages);
                self::assertSame(TestTimeLimit::GRACE_SECONDS, pcntl_alarm(0));
            }
        } finally {
            $timeLimit->disarm();
            $this->restoreEnclosingAlarm();
        }
    }

    /** A second arm changes attribution and starts a fresh interval of its own length. */
    public function testRearmingReplacesTheTestNameAndLimit(): void
    {
        $messages = [];
        $timeLimit = new TestTimeLimit(static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        try {
            $timeLimit->arm('FirstTest', 300);
            $timeLimit->arm('ReplacementTest');
            self::assertSame(60, pcntl_alarm(0));
            try {
                posix_kill(posix_getpid(), SIGALRM);
                self::fail('The alarm did not interrupt the test');
            } catch (TestTimeLimitExceeded $exception) {
                self::assertSame('Test ReplacementTest exceeded the time limit of 60 seconds', $exception->getMessage());
            }
        } finally {
            $timeLimit->disarm();
            $this->restoreEnclosingAlarm();
        }
    }

    /**
     * The preparation subscriber arms the interval for the exact event ID, including its dataset name.
     *
     * @param int $seconds Expected interval for this dataset
     */
    #[DataProvider('datasetLimits')]
    public function testPreparationUsesTheExactDatasetLimit(int $seconds): void
    {
        $path = FsPath::createTempFile('phpunit-time-limits-');
        $timeLimit = new TestTimeLimit();

        try {
            $method = self::class . '::' . __FUNCTION__;
            FsPath::write($path, json_encode([
                ['project' => 'example/project', 'test' => $method . '#long override', 'seconds' => 300],
                ['project' => 'example/project', 'test' => $method . '#short override', 'seconds' => 75],
            ], JSON_THROW_ON_ERROR));
            $subscriber = new TestPreparationStartedSubscriber($timeLimit, TestTimeLimitRegistry::fromFile($path), 'example/project');
            $system = new System(new SystemStopWatch(), new SystemMemoryMeter(), new Php83GarbageCollectorStatusProvider());
            $duration = Duration::fromSecondsAndNanoseconds(0, 0);
            $memory = MemoryUsage::fromBytes(0);
            $subscriber->notify(new PreparationStarted(
                new Info($system->snapshot(), $duration, $memory, $duration, $memory),
                $this->valueObjectForEvents(),
            ));

            self::assertSame($seconds, pcntl_alarm(0));
        } finally {
            $timeLimit->disarm();
            $this->restoreEnclosingAlarm();
            FsPath::delete($path);
        }
    }

    /** Disarming cancels the OS alarm and returns both signal settings to their previous values. */
    public function testDisarmingRestoresTheSignalSettings(): void
    {
        pcntl_alarm(0);
        $handler = static function (): void {
        };
        pcntl_signal(SIGALRM, $handler);
        pcntl_async_signals(false);
        $timeLimit = new TestTimeLimit();

        try {
            $timeLimit->arm('SettingsTest');
            self::assertTrue(pcntl_async_signals());
            $timeLimit->arm('SettingsTestAgain');
            $timeLimit->disarm();

            self::assertSame(0, pcntl_alarm(0));
            self::assertSame($handler, pcntl_signal_get_handler(SIGALRM));
            self::assertFalse(pcntl_async_signals());
            $timeLimit->disarm();
            self::assertSame($handler, pcntl_signal_get_handler(SIGALRM));
        } finally {
            $timeLimit->disarm();
            $this->restoreEnclosingAlarm();
        }
    }

    /** An unused alarm must not cancel the extension's enclosing alarm. */
    public function testDisarmingWithoutArmingIsSafe(): void
    {
        try {
            $timeLimit = new TestTimeLimit();
            $timeLimit->disarm();
            self::assertSame($this->originalHandler, pcntl_signal_get_handler(SIGALRM));
            self::assertSame($this->originalAsync, pcntl_async_signals());
            self::assertGreaterThan(0, pcntl_alarm(0));
        } finally {
            $this->restoreEnclosingAlarm();
        }
    }

    /** Without a child outcome, Finish restores the parent's interrupted interval. */
    public function testChildProcessPausePreservesTheParentPhase(): void
    {
        $timeLimit = new TestTimeLimit(static function (string $message): void {
        });

        try {
            $timeLimit->arm(self::class);
            pcntl_alarm(37);
            $timeLimit->pauseForChild();
            self::assertSame(0, pcntl_alarm(0));

            $test = $this->valueObjectForEvents();
            $timeLimit->arm($test->id(), 300);
            self::assertSame(0, pcntl_alarm(0));

            $timeLimit->resumeAfterChild();
            self::assertSame(37, pcntl_alarm(0));

            try {
                posix_kill(posix_getpid(), SIGALRM);
                self::fail('The restored alarm did not interrupt the parent');
            } catch (TestTimeLimitExceeded $exception) {
                self::assertSame(TestTimeLimit::exceededMessage(self::class, 60), $exception->getMessage());
            }
        } finally {
            $timeLimit->disarm();
            $this->restoreEnclosingAlarm();
        }
    }

    /**
     * A child outcome selects a fresh cleanup phase while the parent alarm is still paused.
     *
     * @param bool $errored Whether the result processor reports an error instead of replaying a successful result
     */
    #[TestWith([false], 'successful replay')]
    #[TestWith([true], 'child error')]
    public function testChildOutcomeStartsParentCleanupAfterResume(bool $errored): void
    {
        $timeLimit = new TestTimeLimit(static function (string $message): void {
        });

        try {
            $timeLimit->arm('PendingParentPhase', 75);
            pcntl_alarm(37);
            $timeLimit->pauseForChild();
            $test = $this->valueObjectForEvents();
            $timeLimit->arm($test->id(), 300);
            $timeLimit->finishTest($test, $errored ? ThrowableBuilder::from(new RuntimeException('Child error')) : null);
            self::assertSame(0, pcntl_alarm(0));

            $timeLimit->resumeAfterChild();
            self::assertSame(60, pcntl_alarm(0));

            try {
                posix_kill(posix_getpid(), SIGALRM);
                self::fail('The cleanup alarm did not interrupt the parent');
            } catch (TestTimeLimitExceeded $exception) {
                self::assertSame(TestTimeLimit::exceededMessage(self::class, 60), $exception->getMessage());
            }
        } finally {
            $timeLimit->disarm();
            $this->restoreEnclosingAlarm();
        }
    }

    /** Both irreversible actions can be observed without exiting the unit-test process. */
    public function testSecondAlarmUsesTheInjectedDiagnosticAndExitActions(): void
    {
        $messages = [];
        $statuses = [];
        $timeLimit = new TestTimeLimit(
            static function (string $message) use (&$messages): void {
                $messages[] = $message;
            },
            static function (int $status) use (&$statuses): void {
                $statuses[] = $status;
            },
        );

        try {
            $timeLimit->arm('InjectedTest');
            try {
                posix_kill(posix_getpid(), SIGALRM);
            } catch (TestTimeLimitExceeded) {
            }
            posix_kill(posix_getpid(), SIGALRM);
            self::assertSame([2], $statuses);
            self::assertStringStartsWith(TestTimeLimit::abortedMessage('InjectedTest', 60) . PHP_EOL, $messages[1]);
            self::assertMatchesRegularExpression('/' . preg_quote(__FILE__, '/') . ':\d+/', $messages[1]);
        } finally {
            $timeLimit->disarm();
            $this->restoreEnclosingAlarm();
        }
    }

    /** Parent-delivered signals prove the real exit status and interrupted child's stack. */
    public function testSecondAlarmAbortsTheChildThatSwallowsTheFirstException(): void
    {
        $result = $this->runFixture(<<<'PHP'
use Hilos\Testing\TimeLimit\TestTimeLimit;
use Hilos\Testing\TimeLimit\TestTimeLimitExceeded;

$timeLimit = new TestTimeLimit();
$timeLimit->arm('StubbornTest::testBody#named dataset', 300);
try {
    fwrite(STDOUT, "\nready\n");
    while (true) {
    }
} catch (TestTimeLimitExceeded) {
    fwrite(STDOUT, "\ncaught\n");
}
while (true) {
}
PHP, ['ready', 'caught']);

        self::assertSame(2, $result['status'], $result['stderr']);
        self::assertStringContainsString(
            'Test StubbornTest::testBody#named dataset exceeded the time limit of 300 seconds' . PHP_EOL,
            $result['stderr'],
        );
        self::assertStringContainsString(
            'Test StubbornTest::testBody#named dataset exceeded the time limit of 300 seconds'
                . ' and did not stop within 10 more seconds; the run is aborted' . PHP_EOL,
            $result['stderr'],
        );
        self::assertMatchesRegularExpression('/TimeLimitFixtureTest\.php:\d+/', $result['stderr']);
    }

    /** The class alarm must already be armed while setUpBeforeClass is still running. */
    public function testClassSetupIsCoveredBeforeItsHookReturns(): void
    {
        $result = $this->runFixture(<<<'PHP'
use PHPUnit\Framework\TestCase;

final class TimeLimitFixtureTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        fwrite(STDOUT, "\nready\n");
        while (true) {
        }
    }

    public function testBody(): void
    {
        self::fail('Class setup did not time out');
    }
}
PHP, ['ready'], true);

        self::assertNotSame(0, $result['status'], $result['stdout']);
        self::assertStringContainsString(TestTimeLimit::exceededMessage('TimeLimitFixtureTest', 60), $result['stderr']);
        self::assertStringContainsString(TestTimeLimitExceeded::class, $result['stdout']);
    }

    /** A skipped setup must leave a live class alarm over the tearDown hook. */
    public function testSkippedSetupDoesNotLeaveTearDownWithoutAnAlarm(): void
    {
        $result = $this->runFixture(<<<'PHP'
use PHPUnit\Framework\TestCase;

final class TimeLimitFixtureTest extends TestCase
{
    protected function setUp(): void
    {
        self::markTestSkipped('The body is intentionally skipped');
    }

    protected function tearDown(): void
    {
        fwrite(STDOUT, "\nready\n");
        while (true) {
        }
    }

    public function testBody(): void
    {
        self::fail('Skipped body ran');
    }
}
PHP, ['ready'], true);

        self::assertNotSame(0, $result['status'], $result['stdout']);
        self::assertStringContainsString(TestTimeLimit::exceededMessage('TimeLimitFixtureTest', 60), $result['stderr']);
    }

    /** PHPUnit must reject the timeout even with the broadest expected exception type. */
    public function testExpectedThrowableCannotAcceptTheTimeout(): void
    {
        $result = $this->runFixture(<<<'PHP'
use PHPUnit\Framework\TestCase;

final class TimeLimitFixtureTest extends TestCase
{
    public function testBody(): void
    {
        $this->expectException(Throwable::class);
        fwrite(STDOUT, "\nready\n");
        while (true) {
        }
    }
}
PHP, ['ready'], true);

        self::assertNotSame(0, $result['status'], $result['stdout']);
        self::assertStringContainsString(TestTimeLimitExceeded::class, $result['stdout']);
        self::assertStringContainsString('Errors: 1', $result['stdout']);
        self::assertStringNotContainsString('PHPUnit error:', $result['stdout']);
    }

    /** Catching the exception and passing the test must still produce a PHPUnit error. */
    public function testSwallowedTimeoutCannotLeaveTheRunGreen(): void
    {
        $result = $this->runFixture(<<<'PHP'
use Hilos\Testing\TimeLimit\TestTimeLimitExceeded;
use PHPUnit\Framework\TestCase;

final class TimeLimitFixtureTest extends TestCase
{
    public function testBody(): void
    {
        try {
            fwrite(STDOUT, "\nready\n");
            while (true) {
            }
        } catch (TestTimeLimitExceeded) {
        }
        self::assertTrue(true);
    }
}
PHP, ['ready'], true);

        self::assertNotSame(0, $result['status'], $result['stdout']);
        self::assertStringContainsString('There was 1 PHPUnit error:', $result['stdout']);
        self::assertStringContainsString(TestTimeLimit::exceededMessage('TimeLimitFixtureTest::testBody', 60), $result['stdout']);
    }

    /** A swallowed timeout produces a PHPUnit error with the method limit before cleanup gets the class limit. */
    public function testSwallowedTimeoutReportsTheRaisedLimitBeforeReturningToClassLimit(): void
    {
        $result = $this->runFixture(<<<'PHP'
use Hilos\Testing\TimeLimit\TestTimeLimit;
use Hilos\Testing\TimeLimit\TestTimeLimitExceeded;
use PHPUnit\Event\Facade;
use PHPUnit\Event\Test\PhpunitErrorTriggered;
use PHPUnit\Event\Test\PhpunitErrorTriggeredSubscriber;
use PHPUnit\Framework\TestCase;

final class TimeLimitFixtureTest extends TestCase
{
    public function testBody(): void
    {
    }
}

$facade = Facade::instance();
$facade->registerSubscriber(new class implements PhpunitErrorTriggeredSubscriber {
    public function notify(PhpunitErrorTriggered $event): void
    {
        fwrite(STDOUT, $event->message() . PHP_EOL);
    }
});
$facade->seal();
$test = (new TimeLimitFixtureTest('testBody'))->valueObjectForEvents();
$timeLimit = new TestTimeLimit();
$timeLimit->arm($test->id(), 75);
try {
    fwrite(STDOUT, "\nready\n");
    while (true) {
    }
} catch (TestTimeLimitExceeded) {
}
$timeLimit->finishTest($test);
fwrite(STDOUT, 'Cleanup alarm: ' . pcntl_alarm(0) . PHP_EOL);
PHP, ['ready']);

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringContainsString("Test TimeLimitFixtureTest::testBody exceeded the time limit of 75 seconds\n", $result['stdout']);
        self::assertStringContainsString("Cleanup alarm: 60\n", $result['stdout']);
    }

    /** A run without XML can finish successfully under the default method alarm. */
    public function testExplicitExtensionWithoutXmlCanFinishBeforeItsDefaultLimit(): void
    {
        $result = $this->runFixture(<<<'PHP'
use PHPUnit\Framework\TestCase;

final class TimeLimitFixtureTest extends TestCase
{
    public function testBody(): void
    {
        $seconds = pcntl_alarm(0);
        pcntl_alarm($seconds);
        self::assertSame(60, $seconds);
    }
}
PHP, [], true);

        self::assertSame(0, $result['status'], $result['stdout']);
        self::assertStringNotContainsString('exceeded the time limit', $result['stderr']);
    }

    /** A class isolated by PHPUnit covers its hooks and returns a normal result to the configured parent. */
    public function testIsolatedClassCoversClassAndMethodHooks(): void
    {
        $result = $this->runFixture(<<<'PHP'
use Hilos\Testing\TimeLimit\IsolatedTestTimeLimit;
use Hilos\Testing\TimeLimit\TestTimeLimit;
use Hilos\Testing\TimeLimit\TestTimeLimitRegistry;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[RunClassInSeparateProcess]
#[PreserveGlobalState(false)]
final class TimeLimitFixtureTest extends TestCase
{
    use IsolatedTestTimeLimit;

    public static function setUpBeforeClass(): void
    {
        self::assertAlarm(TestTimeLimit::SECONDS);
    }

    protected function setUp(): void
    {
        self::assertAlarm(TestTimeLimitRegistry::DEFAULT_SECONDS);
    }

    public function testBody(): void
    {
        self::assertAlarm(TestTimeLimitRegistry::DEFAULT_SECONDS);
    }

    protected function tearDown(): void
    {
        self::assertAlarm(TestTimeLimitRegistry::DEFAULT_SECONDS);
    }

    public static function tearDownAfterClass(): void
    {
        self::assertAlarm(TestTimeLimit::SECONDS);
    }

    private static function assertAlarm(int $expected): void
    {
        $seconds = pcntl_alarm(0);
        pcntl_alarm($seconds);
        self::assertSame($expected, $seconds);
    }
}
PHP, [], phpunit: true, configuration: dirname(__DIR__, 2) . '/phpunit.xml');

        self::assertSame(0, $result['status'], $result['stdout'] . $result['stderr']);
        self::assertStringContainsString('Test Passed (TimeLimitFixtureTest::testBody)', $result['stdout']);
    }

    /**
     * The child signals its own alarm, and PHPUnit reports the result against the original dataset ID.
     *
     * @param bool $secondAlarm Whether the child should also trigger the abort stage
     */
    #[TestWith([false], 'first alarm')]
    #[TestWith([true], 'second alarm')]
    public function testIsolatedMethodReportsTheInterruptedStackAndTestId(bool $secondAlarm): void
    {
        $body = <<<'PHP'
use Hilos\Testing\TimeLimit\IsolatedTestTimeLimit;
use Hilos\Testing\TimeLimit\TestTimeLimit;
use Hilos\Testing\TimeLimit\TestTimeLimitExceeded;
use Hilos\Testing\TimeLimit\TestTimeLimitRegistry;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class TimeLimitFixtureTest extends TestCase
{
    use IsolatedTestTimeLimit;

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    #[TestWith([true], 'named dataset')]
    public function testBody(bool $expected): void
    {
        $seconds = pcntl_alarm(0);
        pcntl_alarm($seconds);
        self::assertSame(TestTimeLimitRegistry::DEFAULT_SECONDS, $seconds);

        try {
            posix_kill(posix_getpid(), SIGALRM);
            self::fail('The first signal did not interrupt the test');
        } catch (TestTimeLimitExceeded) {
            $grace = pcntl_alarm(0);
            pcntl_alarm($grace);
            self::assertSame(TestTimeLimit::GRACE_SECONDS, $grace);
        }

        if (ABORT_ON_SECOND_ALARM) {
            posix_kill(posix_getpid(), SIGALRM);
            self::fail('The second signal did not exit the child');
        }
        self::assertTrue($expected);
    }
}
PHP;
        $body .= "\nconst ABORT_ON_SECOND_ALARM = " . var_export($secondAlarm, true) . ";\n";
        $result = $this->runFixture($body, [], phpunit: true, configuration: dirname(__DIR__, 2) . '/phpunit.xml');

        $id = 'TimeLimitFixtureTest::testBody#named dataset';
        self::assertNotSame(0, $result['status'], $result['stdout'] . $result['stderr']);
        self::assertStringContainsString("Test Errored ({$id})", $result['stdout']);
        self::assertMatchesRegularExpression(
            '/' . preg_quote(TestTimeLimit::exceededMessage($id, 60), '/') . '\R[^\r\n]*TimeLimitFixtureTest\.php:\d+/',
            $result['stdout'],
        );
        if ($secondAlarm) {
            self::assertStringContainsString(TestTimeLimit::abortedMessage($id, 60), $result['stdout']);
        } else {
            self::assertStringNotContainsString(TestTimeLimit::abortedMessage($id, 60), $result['stdout']);
        }
    }

    /** Restores the signal state captured before the current test touched its alarm. */
    private function restoreEnclosingAlarm(): void
    {
        pcntl_alarm(0);
        pcntl_signal(SIGALRM, $this->originalHandler);
        pcntl_async_signals($this->originalAsync);
        pcntl_alarm($this->originalAlarm);
    }

    /**
     * E2e cannot observe PHPUnit's process-local alarm or survive its exit; no external service needs a stand gateway.
     * Signals follow explicit child readiness lines, never elapsed time.
     *
     * @param string $body Child script or test class
     * @param list<string> $signalMarkers Lines after which the parent sends SIGALRM
     * @param bool $phpunit Whether the child runs a real PHPUnit lifecycle
     * @param string|null $configuration PHPUnit suite XML, or null to load the extension explicitly
     * @return array{status: int, stdout: string, stderr: string} Child verdict and diagnostics
     */
    private function runFixture(
        string $body,
        array $signalMarkers,
        bool $phpunit = false,
        ?string $configuration = null,
    ): array {
        $directory = tempnam(sys_get_temp_dir(), 'hilos-time-limit-');
        self::assertNotFalse($directory);
        unlink($directory);
        mkdir($directory);
        $file = $directory . '/TimeLimitFixtureTest.php';
        $autoload = dirname(__DIR__, 4) . '/vendor/autoload.php';
        $process = null;
        $pipes = [];

        try {
            file_put_contents($file, "<?php\ndeclare(strict_types=1);\nrequire " . var_export($autoload, true) . ";\n" . $body);
            $command = $phpunit
                ? [
                    PHP_BINARY,
                    dirname(__DIR__, 4) . '/vendor/bin/phpunit',
                    ...($configuration === null
                        ? ['--no-configuration', '--extension', TestTimeLimitExtension::class]
                        : ['--configuration', $configuration, '--debug']),
                    '--fail-on-phpunit-warning',
                    '--colors=never',
                    $file,
                ]
                : [PHP_BINARY, $file];
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            fclose($pipes[0]);
            unset($pipes[0]);
            $stdout = '';
            foreach ($signalMarkers as $marker) {
                do {
                    $line = fgets($pipes[1]);
                    self::assertNotFalse($line, "Child exited before {$marker}");
                    $stdout .= $line;
                } while (trim($line) !== $marker);
                self::assertTrue(proc_terminate($process, SIGALRM));
            }
            $stdout .= stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $pipes = [];
            $status = proc_close($process);
            $process = null;

            return ['status' => $status, 'stdout' => $stdout, 'stderr' => $stderr];
        } finally {
            if (is_resource($process)) {
                proc_terminate($process, SIGKILL);
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                proc_close($process);
            }
            unlink($file);
            rmdir($directory);
        }
    }
}
