<?php

declare(strict_types=1);

namespace Hilos\Testing\TimeLimit;

use Closure;
use PHPUnit\Event\Code\Test;
use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Code\Throwable;
use PHPUnit\Event\Facade;

/** Owns the OS alarm of this PHPUnit process; no other process reads its state. */
final class TestTimeLimit
{
    public const int SECONDS = 60;
    public const int GRACE_SECONDS = 10;

    private const int ABORT_EXIT_CODE = 2;

    private ?string $id = null;
    private int $seconds = self::SECONDS;
    private ?int $pausedSeconds = null;
    private ?string $pausedCleanupId = null;
    private ?string $exceededId = null;
    private mixed $previousHandler = SIG_DFL;
    private bool $previousAsync = false;
    private readonly Closure $writeStderr;
    private readonly Closure $abort;

    /**
     * @param Closure(string): void|null $writeStderr Diagnostic sink, STDERR by default
     * @param Closure(int): void|null $abort Run termination, exit by default
     * @param bool $reportFirstStack Whether the first diagnostic must carry the interrupted stack through stderr
     */
    public function __construct(
        ?Closure $writeStderr = null,
        ?Closure $abort = null,
        private readonly bool $reportFirstStack = false,
    ) {
        $this->writeStderr = $writeStderr ?? static function (string $message): void {
            fwrite(STDERR, $message);
        };
        $this->abort = $abort ?? static function (int $status): void {
            exit($status);
        };
    }

    /**
     * @param string $id Test or class that exceeded the limit
     * @param int $seconds Limit of the interrupted phase
     * @return string First-stage diagnostic shared with artifact readers
     */
    public static function exceededMessage(string $id, int $seconds): string
    {
        return self::diagnosticMessage($id, $seconds);
    }

    /**
     * @param string $id Test or class that did not stop
     * @param int $seconds Limit of the interrupted phase
     * @return string Run-abort diagnostic shared with artifact readers
     */
    public static function abortedMessage(string $id, int $seconds): string
    {
        return self::diagnosticMessage(
            $id,
            $seconds,
            sprintf(' and did not stop within %d more seconds; the run is aborted', self::GRACE_SECONDS),
        );
    }

    /**
     * @param string $id Test or class now covered by the alarm
     * @param int $seconds Phase limit in seconds, defaulting to the class and suite limit
     */
    public function arm(string $id, int $seconds = self::SECONDS): void
    {
        if ($this->pausedSeconds !== null) {
            return;
        }

        if ($this->id === null) {
            $this->previousHandler = pcntl_signal_get_handler(SIGALRM);
            $this->previousAsync = pcntl_async_signals();
            pcntl_signal(SIGALRM, $this->onAlarm(...));
        }

        $this->id = $id;
        $this->seconds = $seconds;
        $this->exceededId = null;
        pcntl_alarm($seconds);
        pcntl_async_signals(true);
    }

    /** Restores signal settings only when this instance owns the alarm. */
    public function disarm(): void
    {
        $this->pausedSeconds = null;
        $this->pausedCleanupId = null;
        if ($this->id === null) {
            return;
        }

        pcntl_alarm(0);
        pcntl_signal(SIGALRM, $this->previousHandler);
        pcntl_async_signals($this->previousAsync);
        $this->id = null;
        $this->exceededId = null;
    }

    /** Keeps the current phase and its remaining time while PHPUnit waits for a child and processes its result. */
    public function pauseForChild(): void
    {
        $this->pausedSeconds ??= $this->id === null ? 0 : pcntl_alarm(0);
    }

    /** Starts the cleanup queued by a child outcome, or resumes the interrupted phase at its saved remainder. */
    public function resumeAfterChild(): void
    {
        $seconds = $this->pausedSeconds;
        $this->pausedSeconds = null;
        if ($this->pausedCleanupId !== null) {
            $cleanupId = $this->pausedCleanupId;
            $this->pausedCleanupId = null;
            $this->arm($cleanupId);
            return;
        }

        if ($seconds !== null && $this->id !== null) {
            pcntl_alarm($seconds);
        }
    }

    /**
     * Keeps a swallowed timeout red, then covers cleanup with the class alarm.
     *
     * @param Test $test Test whose outcome was announced
     * @param Throwable|null $error Error outcome, if any
     */
    public function finishTest(Test $test, ?Throwable $error = null): void
    {
        $cleanupId = $test->isTestMethod() ? $test->className() : $test->id();
        if ($this->pausedSeconds !== null) {
            $this->pausedCleanupId = $cleanupId;
            return;
        }

        if ($this->exceededId !== null && $error?->className() !== TestTimeLimitExceeded::class) {
            Facade::emitter()->testTriggeredPhpunitError($test, self::exceededMessage($this->exceededId, $this->seconds));
        }

        $this->arm($cleanupId);
    }

    /**
     * Starts class teardown coverage when the method actually opened its phase.
     * PHPUnit can call After even when an exception in BeforeClass prevented Before from running.
     *
     * @param TestMethod $test Test whose method phase may be active
     */
    public function finishIsolatedTest(TestMethod $test): void
    {
        if ($this->id === $test->id()) {
            $this->arm($test->className());
        }
    }

    /**
     * The artifact reader decodes escaped IDs after matching one complete diagnostic line.
     *
     * @param string $id Exact ID of the interrupted phase
     * @param int $seconds Limit of the interrupted phase
     * @param string $suffix Additional run-abort text
     * @return string Diagnostic ready for stderr or a PHPUnit error
     */
    private static function diagnosticMessage(string $id, int $seconds, string $suffix = ''): string
    {
        $escaped = strpbrk($id, "\r\n") !== false;

        return sprintf(
            'Test %s exceeded the time limit of %d seconds%s%s',
            $escaped ? addcslashes($id, "\\\r\n") : $id,
            $seconds,
            $suffix,
            $escaped ? ' [escaped ID]' : '',
        );
    }

    /**
     * @throws TestTimeLimitExceeded When the first alarm interrupts the test
     */
    private function onAlarm(): void
    {
        if ($this->id === null || $this->pausedSeconds !== null) {
            return;
        }

        if ($this->exceededId !== null) {
            $this->writeDiagnostic(self::abortedMessage($this->exceededId, $this->seconds), includeStack: true);
            ($this->abort)(self::ABORT_EXIT_CODE);
            return;
        }

        $this->exceededId = $this->id;
        pcntl_alarm(self::GRACE_SECONDS);
        $message = self::exceededMessage($this->exceededId, $this->seconds);
        $this->writeDiagnostic($message, $this->reportFirstStack);
        throw new TestTimeLimitExceeded($message);
    }

    /**
     * @param string $message Alarm diagnostic without its line ending
     * @param bool $includeStack Whether to append the interrupted stack
     */
    private function writeDiagnostic(string $message, bool $includeStack): void
    {
        $message .= PHP_EOL;
        if ($includeStack) {
            foreach (array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 1) as $frame) {
                if (isset($frame['file'], $frame['line'])) {
                    $message .= $frame['file'] . ':' . $frame['line'] . PHP_EOL;
                }
            }
        }
        ($this->writeStderr)($message);
    }
}
