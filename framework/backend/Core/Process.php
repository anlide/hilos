<?php

declare(strict_types=1);

namespace Hilos\Core;

use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\TickDrivenIo;
use Hilos\Core\Daemon\TickDrivenIoRegistry;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\Exception\Process\CouldNotStartException;
use Hilos\Core\Exception\Process\FailedToClosePipeException;
use Hilos\Core\Exception\Process\FailedToGetStatusException;
use Hilos\Core\Exception\Process\FailedToReadStdOutException;
use Hilos\Core\Exception\Process\FailedToSetNonBlockingException;
use Hilos\Core\Exception\Process\FailedToSetStdErrException;
use Hilos\Core\Exception\Process\FailedToTerminateProcessException;
use Hilos\Core\Exception\Process\FailedToWriteStdInException;
use Throwable;

/**
 * Wrapper for proc_open to run child processes with non-blocking I/O.
 *
 * Note: non-blocking pipes (stream_set_blocking($pipe, false)) are only honoured
 * on POSIX platforms. PHP's proc_open pipes are always blocking on Windows, so the
 * non-blocking guarantees of this class hold on Linux/macOS only.
 */
class Process implements TickDrivenIo
{
    // Process status keys (subset of proc_get_status() keys)
    public const string STATUS_RUNNING = 'running';
    public const string STATUS_STOPPED = 'stopped';
    public const string STATUS_SIGNALED = 'signaled';
    public const string STATUS_TERM_SIGNAL = 'termsig';
    public const string STATUS_EXIT_CODE = 'exitcode';

    // Process descriptor types
    public const string DESCRIPTOR_PIPE = 'pipe';
    public const string DESCRIPTOR_FILE = 'file';
    public const string DESCRIPTOR_PTY = 'pty';
    // Hands the child a descriptor this process already holds, named by its number: [redirect, 1]
    // gives the child our own stdout. The only way into a container log, whose descriptor is an
    // anonymous pipe that no path reopens (HIL-843).
    public const string DESCRIPTOR_REDIRECT = 'redirect';

    // Pipe modes
    public const string PIPE_READ = 'r';
    public const string PIPE_WRITE = 'w';
    public const string PIPE_APPEND = 'a';

    /** Maximum bytes read from each output pipe in one master-owned portion. */
    private const int OUTPUT_PORTION_BYTES = 65_536;

    /** @var resource Child process resource */
    private $process;

    /** @var array<int, resource> Open pipe resources, including caller-declared extra descriptors */
    private array $pipes = [];

    /** @var list<string|int> Descriptor for stdin (e.g. [pipe, r]) */
    private array $stdinDescriptor;

    /** @var list<string|int> Descriptor for stdout (e.g. [pipe, w], or [redirect, 1]) */
    private array $stdoutDescriptor;

    /** @var list<string|int> Descriptor for stderr (e.g. [pipe, w], or [redirect, 2]) */
    private array $stderrDescriptor;

    /** @var string Unread stdout content */
    private string $unreadStdOut = '';

    /** @var string Unread stderr content */
    private string $unreadStdErr = '';

    /** @var string Buffered stdin content not yet written to the child (non-blocking back-pressure) */
    private string $unwrittenStdIn = '';

    /** @var ?float Monotonic seconds when halt() should be called, or null without a deadline */
    private ?float $haltTime = null;

    /** @var bool Whether the process resource has already been closed via proc_close() */
    private bool $closed = false;

    /** @var ?int Captured process exit code, or null if not yet known */
    private ?int $exitCode = null;

    /** @var ?int Captured terminating signal number, or null if not yet known */
    private ?int $termSignal = null;

    /** @var array<string, mixed> Last observed status; returned after the process is closed */
    private array $lastStatus = [self::STATUS_RUNNING => false];

    private ?EventLoop $eventLoop = null;

    private ?ReadyWork $processWork = null;

    private ?EventLoopTimer $stopTimer = null;

    /** Master-owned resources must never synchronously wait, including after detach. */
    private bool $nonblockingClose = false;

    private bool $killSent = false;

    private bool $exitObserved = false;

    private bool $stdinWatched = false;

    private bool $outputPortionPending = false;

    /**
     * Create and start child process with non-blocking streams.
     *
     * @param string $command Command to execute (e.g. path to Python script); may contain
     *                        quoted, shell-like arguments which are split into argv tokens
     * @param list<string> $params Parameters passed verbatim as argv entries (no shell, no escaping)
     * @param ?string $cwd Working directory for the process
     * @param list<string|int> $stdIn Standard input descriptor (e.g. [pipe, r])
     * @param list<string|int> $stdOut Standard output descriptor (e.g. [pipe, w], or [redirect, 1])
     * @param list<string|int> $stdErr Standard error descriptor (e.g. [pipe, w], or [redirect, 2])
     * @param array<int, mixed> $extraDescriptors Native proc_open descriptor specs, keyed by descriptor >= 3
     *
     * @throws CouldNotStartException If process cannot be started
     * @throws FailedToSetNonBlockingException If non-blocking mode cannot be set
     */
    public function __construct(
        string $command,
        array $params = [],
        ?string $cwd = null,
        array $stdIn = [self::DESCRIPTOR_PIPE, self::PIPE_READ],
        array $stdOut = [self::DESCRIPTOR_PIPE, self::PIPE_WRITE],
        array $stdErr = [self::DESCRIPTOR_PIPE, self::PIPE_WRITE],
        array $extraDescriptors = [],
    ) {
        $this->stdinDescriptor = $stdIn;
        $this->stdoutDescriptor = $stdOut;
        $this->stderrDescriptor = $stdErr;

        $descriptorSpec = [
            0 => $this->stdinDescriptor,
            1 => $this->stdoutDescriptor,
            2 => $this->stderrDescriptor,
        ];

        foreach ($extraDescriptors as $descriptor => $specification) {
            if (!is_int($descriptor) || $descriptor <= 2) {
                throw new CouldNotStartException('Extra process descriptors must have integer keys greater than 2.');
            }
            $descriptorSpec[$descriptor] = $specification;
        }

        // proc_open receives an argv array, so no shell is involved: params are passed
        // verbatim and must not be shell-escaped. Only $command is tokenised, to keep
        // support for shell-like command strings (e.g. "php -d memory_limit=512M script.php").
        $fullCommand = array_merge(
            $this->convertCommandStringToProcOpenArray($command),
            array_values($params),
        );

        $this->process = proc_open($fullCommand, $descriptorSpec, $this->pipes, $cwd);

        if (!is_resource($this->process)) {
            throw new CouldNotStartException('Could not start the process.');
        }

        foreach ($this->pipes as $descriptor => $pipe) {
            if (is_resource($pipe) && !stream_set_blocking($pipe, false)) {
                throw new FailedToSetNonBlockingException("Failed to set non-blocking mode on descriptor $descriptor.");
            }
        }
        TickDrivenIoRegistry::track($this);
    }

    /**
     * Opts this child's lifetime into bounded master I/O and nonblocking termination.
     * Pipe and timer callbacks only wake the existing owner; it calls tick() under its guard.
     * Other Process users keep the manual tick/halt contract without binding a loop.
     *
     * @param EventLoop $loop Existing master's loop, never a separate pump
     * @param callable(): void $onReady Exact child's guarded owner portion
     * @throws EventLoopException When an existing stop deadline cannot be armed
     */
    public function attachEventLoop(EventLoop $loop, callable $onReady): void
    {
        $this->detachEventLoop();
        $this->nonblockingClose = true;
        if ($this->closed) {
            return;
        }

        $this->eventLoop = $loop;
        $this->processWork = $loop->createReadyWork($onReady);
        $this->stopTimer = $loop->createTimer(function (): void {
            $this->processWork?->markReady();
        });
        foreach ([1, 2] as $descriptor) {
            if (isset($this->pipes[$descriptor]) && is_resource($this->pipes[$descriptor])) {
                $loop->registerRead($this->pipes[$descriptor], function (): void {
                    $this->processWork?->markReady();
                });
            }
        }
        $this->watchStdIn();
        $this->stopTimer->armAt($this->haltTime);
        $this->processWork->markReady();
    }

    /** Cancels every queued generation and native watch before any pipe is closed or rebound. */
    public function detachEventLoop(): void
    {
        $this->stopTimer?->close();
        $this->stopTimer = null;
        $this->processWork?->close();
        $this->processWork = null;
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                $this->eventLoop?->unregister($pipe);
            }
        }
        $this->stdinWatched = false;
        $this->eventLoop = null;
    }

    /**
     * Convert shell-like command string into an argv array suitable for proc_open().
     *
     * Example:
     *   "php -d memory_limit=512M /app/daemon.php 'arg with space'" =>
     *   ['php', '-d', 'memory_limit=512M', '/app/daemon.php', 'arg with space']
     *
     * @param string $command Shell-like command string with quoted args
     * @return list<string> argv array for proc_open
     */
    private function convertCommandStringToProcOpenArray(string $command): array
    {
        $pattern = '/
            "([^"\\\\]*(?:\\\\.[^"\\\\]*)*)"  # double-quoted
            |
            \'([^\'\\\\]*(?:\\\\.[^\'\\\\]*)*)\' # single-quoted
            |
            ([^\\s"\']+)                        # unquoted
        /x';

        $args = [];
        if (preg_match_all($pattern, $command, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                if ($m[1] !== '') {
                    $args[] = stripcslashes($m[1]);
                } elseif ($m[2] !== '') {
                    $args[] = stripcslashes($m[2]);
                } else {
                    $args[] = $m[3];
                }
            }
        }

        return $args;
    }

    /**
     * Check process state, flush buffered stdin and read new data from stdout and stderr.
     *
     * @throws FailedToGetStatusException If process status cannot be retrieved
     * @throws FailedToReadStdOutException If stdout data cannot be read
     * @throws FailedToSetStdErrException If stderr data cannot be read
     * @throws FailedToWriteStdInException If buffered stdin data cannot be written
     * @throws FailedToTerminateProcessException If process cannot be terminated
     * @throws FailedToClosePipeException If pipes cannot be closed
     * @throws EventLoopException When a bound stdin watch cannot be installed
     */
    public function tick(): void
    {
        $this->processWork?->cancel();
        if ($this->closed) {
            return;
        }
        $status = $this->getStatus();

        $this->flushStdIn();

        $this->readOutput();

        // Check if halt time reached
        if ($this->haltTime !== null && $this->monotonicNow() >= $this->haltTime) {
            $this->halt(); // Force kill - timeout exceeded
            return;
        }

        if (!$status[self::STATUS_RUNNING]) {
            $this->halt(); // Ensure the process is terminated if not running
        }
    }

    /**
     * Get process status.
     *
     * Once the process has been closed, the last observed status is returned with
     * 'running' forced to false, so callers can keep polling safely.
     *
     * @return array<string, mixed> Array with process status, including 'running', 'exitcode', and other keys.
     * @throws FailedToGetStatusException If process status cannot be retrieved
     */
    public function getStatus(): array
    {
        if ($this->closed || $this->exitObserved) {
            return $this->lastStatus;
        }

        /** @var array|false $status */
        $status = proc_get_status($this->process);
        if ($status === false) {
            throw new FailedToGetStatusException('Failed to get process status.');
        }

        // proc_get_status() reports the real exit code only on the first call after the
        // process terminates; subsequent calls return -1. Capture it as soon as we see it.
        if ($this->exitCode === null
            && !$status[self::STATUS_RUNNING]
            && isset($status[self::STATUS_EXIT_CODE])
            && $status[self::STATUS_EXIT_CODE] !== -1
        ) {
            $this->exitCode = $status[self::STATUS_EXIT_CODE];
        }
        if ($this->termSignal === null
            && !$status[self::STATUS_RUNNING]
            && $status[self::STATUS_SIGNALED] === true
            && isset($status[self::STATUS_TERM_SIGNAL])
            && $status[self::STATUS_TERM_SIGNAL] > 0
        ) {
            $this->termSignal = $status[self::STATUS_TERM_SIGNAL];
        }

        $this->exitObserved = !$status[self::STATUS_RUNNING];
        $this->lastStatus = $status;
        return $status;
    }

    /**
     * Takes one status snapshot and closes an exited child from that observation.
     * Does no periodic stdin work; live output remains for tick() to collect.
     *
     * @return array<string, mixed> Observed proc_get_status() fields
     * @throws FailedToGetStatusException If process status cannot be retrieved
     * @throws FailedToClosePipeException If pipes cannot be closed
     */
    public function observe(): array
    {
        $status = $this->getStatus();
        if (!$status[self::STATUS_RUNNING] && !$this->closed) {
            $this->closeProcess();
        }
        return $status;
    }

    /** @return bool True until the child has been reaped and its handle closed */
    public function isInFlight(): bool
    {
        return !$this->closed;
    }

    /** @return bool Whether an exit has already been observed, including while its output is still draining */
    public function hasExited(): bool
    {
        return $this->exitObserved || !$this->isInFlight();
    }

    /**
     * @return ?int Running child PID, or null when the OS cannot report one or the child has stopped
     */
    public function getPid(): ?int
    {
        try {
            $status = $this->getStatus();
        } catch (FailedToGetStatusException) {
            return null;
        }

        $pid = $status['pid'] ?? null;
        return $status[self::STATUS_RUNNING] === true && is_int($pid) && $pid > 0 ? $pid : null;
    }

    /**
     * Get the process exit code.
     *
     * @return ?int Exit code, or null if the process has not terminated or it could not be determined
     */
    public function getExitCode(): ?int
    {
        return $this->exitCode;
    }

    /**
     * Get the signal that terminated the process.
     *
     * @return ?int Signal number, or null if the process was not signaled or it could not be determined
     */
    public function getTermSignal(): ?int
    {
        return $this->termSignal;
    }

    /**
     * Stop process safely.
     *
     * @param ?float $shutdownTimeout Timeout in seconds before force kill (null = no timeout, equivalent to old behavior)
     * @throws FailedToGetStatusException If process status cannot be retrieved
     * @throws FailedToTerminateProcessException If process cannot be terminated
     */
    public function stop(?float $shutdownTimeout = null): void
    {
        $status = $this->getStatus();
        $this->stopFromStatus($status);
        if ($status[self::STATUS_RUNNING]) {
            // Set halt time if timeout specified
            if ($shutdownTimeout !== null && $shutdownTimeout > 0) {
                if (!$this->nonblockingClose || $this->haltTime === null) {
                    $this->haltTime = $this->monotonicNow() + $shutdownTimeout;
                }
                try {
                    $this->stopTimer?->armAt($this->haltTime);
                } catch (EventLoopException $failure) {
                    throw new FailedToTerminateProcessException('Failed to arm the process stop deadline.', previous: $failure);
                }
            }
        }
    }

    /**
     * Requests SIGTERM using the caller's current snapshot, without another status read.
     * The snapshot must come from this process in the same observation pass.
     *
     * @param array<string, mixed> $status Current proc_get_status() fields from getStatus() or observe()
     * @throws FailedToTerminateProcessException If process cannot be terminated
     */
    public function stopFromStatus(array $status): void
    {
        if (!$this->closed && $status[self::STATUS_RUNNING] && !proc_terminate($this->process)) {
            throw new FailedToTerminateProcessException('Failed to terminate the process.');
        }
    }

    /**
     * Sends SIGKILL at most once, retaining the live handle until observe() sees exit.
     *
     * @param array<string, mixed> $status This child's snapshot from the current observation pass
     * @throws FailedToTerminateProcessException If the kill request fails
     */
    public function killFromStatus(array $status): void
    {
        if ($this->closed || $this->killSent || !$status[self::STATUS_RUNNING]) {
            return;
        }
        if (!proc_terminate($this->process, SIGKILL)) {
            throw new FailedToTerminateProcessException('Failed to forcefully terminate the process.');
        }
        $this->killSent = true;
    }

    /**
     * Borrows a pipe without consuming it. Extra descriptors are never read by tick().
     *
     * @param int $descriptor Native pipe number
     * @return resource|null Existing open pipe, absent after close or for a non-pipe descriptor
     */
    public function getPipe(int $descriptor): mixed
    {
        return isset($this->pipes[$descriptor]) && is_resource($this->pipes[$descriptor]) ? $this->pipes[$descriptor] : null;
    }

    /**
     * Force terminate process, drain remaining output and release the process resource.
     *
     * Idempotent: once the process has been closed, subsequent calls are no-ops.
     * A master-bound child stays in flight after SIGKILL until its own exit is observed;
     * manual callers retain the synchronous halt contract.
     *
     * @throws FailedToGetStatusException If process status cannot be retrieved
     * @throws FailedToTerminateProcessException If process cannot be forcefully terminated
     * @throws FailedToClosePipeException If pipes cannot be closed
     */
    public function halt(): void
    {
        if (!$this->closed) {
            $status = $this->getStatus();
            if ($status[self::STATUS_RUNNING]) {
                if (!$this->killSent && !proc_terminate($this->process, SIGKILL)) {
                    throw new FailedToTerminateProcessException('Failed to forcefully terminate the process.');
                }
                $this->killSent = true;
                $this->haltTime = null;
                $this->stopTimer?->close();
                $this->stopTimer = null;
                if ($this->nonblockingClose) {
                    // SIGKILL is a request, not an observed exit. SIGCHLD resumes the owner.
                    $this->readFinalOutput();
                    return;
                }
            }

            $this->closeProcess();
        }

        // Clear halt time
        $this->haltTime = null;
    }

    /**
     * Queue data to be sent to the child process stdin and attempt to flush it.
     *
     * On non-blocking pipes a single write may accept only part of the data; the
     * remainder is buffered and retried on the next flush (e.g. during tick()).
     *
     * @param string $input Data to send to stdin
     * @throws FailedToWriteStdInException If data cannot be written to stdin
     * @throws EventLoopException When a bound stdin watch cannot be installed
     */
    public function sendInput(string $input): void
    {
        $this->unwrittenStdIn .= $input;
        $this->flushStdIn();
    }

    /**
     * Get unread stdout content.
     *
     * @return string Stdout content
     */
    public function getStdOut(): string
    {
        $unreadStdOut = $this->unreadStdOut;
        $this->unreadStdOut = '';
        return $unreadStdOut;
    }

    /**
     * Get unread stderr content.
     *
     * @return string Stderr content
     */
    public function getStdErr(): string
    {
        $unreadStdErr = $this->unreadStdErr;
        $this->unreadStdErr = '';
        return $unreadStdErr;
    }

    /**
     * Class destructor. Ensures process termination and resource cleanup.
     *
     * Failures during teardown are swallowed: throwing from a destructor would escalate
     * to a fatal error during shutdown.
     */
    public function __destruct()
    {
        try {
            $this->halt();
        } catch (Throwable) {
            // Best-effort cleanup; nothing useful can be done if teardown fails here.
        } finally {
            $this->detachEventLoop();
        }
    }

    /**
     * Releases a child already observed as exited, or forcefully terminated by halt().
     * Keeps the exit code and signal captured before proc_close() collects the handle.
     *
     * @throws FailedToClosePipeException If pipes cannot be closed
     */
    private function closeProcess(): void
    {
        // Keep the final burst emitted just before exit, including on the general halt path.
        if ($this->nonblockingClose) {
            $this->readFinalOutput();
            if ($this->outputPortionPending) {
                return;
            }
        } else {
            $this->drainPipes();
        }
        $this->detachEventLoop();
        $this->closePipes();

        // Manual halt may wait. The master reaches proc_close only after this child's
        // proc_get_status(WNOHANG) observed its exit, so there is no live child to wait on.
        $exitCode = proc_close($this->process);
        if ($this->exitCode === null && $exitCode !== -1) {
            $this->exitCode = $exitCode;
        }

        $this->closed = true;
        $this->lastStatus[self::STATUS_RUNNING] = false;
        $this->haltTime = null;
    }

    /**
     * Write as much buffered stdin data as the pipe currently accepts, keeping the rest.
     *
     * @throws FailedToWriteStdInException If data cannot be written to stdin
     */
    private function flushStdIn(): void
    {
        if ($this->unwrittenStdIn === '') {
            return;
        }
        if (!isset($this->pipes[0]) || !is_resource($this->pipes[0])) {
            throw new FailedToWriteStdInException('Stdin pipe is not available.');
        }

        $written = fwrite($this->pipes[0], $this->unwrittenStdIn);
        if ($written === false) {
            throw new FailedToWriteStdInException('Failed to write to stdin.');
        }

        $this->unwrittenStdIn = substr($this->unwrittenStdIn, $written);
        $this->watchStdIn();
    }

    /** Arms WRITE only while stdin has backpressure; no periodic pipe polling is needed. */
    private function watchStdIn(): void
    {
        if ($this->eventLoop === null || !isset($this->pipes[0])) {
            return;
        }
        if ($this->unwrittenStdIn !== '' && !$this->stdinWatched) {
            $this->stdinWatched = true;
            $this->eventLoop->registerWrite($this->pipes[0], function (): void {
                $this->processWork?->markReady();
            });
        } elseif ($this->unwrittenStdIn === '' && $this->stdinWatched) {
            $this->eventLoop->unregisterWrite($this->pipes[0]);
            $this->stdinWatched = false;
        }
    }

    /**
     * Reads at most one portion per pipe; a full final portion needs another guarded turn.
     *
     * @throws FailedToReadStdOutException When stdout cannot be read
     * @throws FailedToSetStdErrException When stderr cannot be read
     */
    private function readOutput(): void
    {
        $this->outputPortionPending = false;
        foreach ([1, 2] as $descriptor) {
            if (!isset($this->pipes[$descriptor]) || !is_resource($this->pipes[$descriptor])) {
                continue;
            }
            $content = stream_get_contents($this->pipes[$descriptor], $this->nonblockingClose ? self::OUTPUT_PORTION_BYTES : -1);
            if ($content === false) {
                throw $descriptor === 1
                    ? new FailedToReadStdOutException('Failed to read from stdout.')
                    : new FailedToSetStdErrException('Failed to read from stderr.');
            }
            if ($descriptor === 1) {
                $this->unreadStdOut .= $content;
            } else {
                $this->unreadStdErr .= $content;
            }
            if (feof($this->pipes[$descriptor])) {
                $this->eventLoop?->unregisterRead($this->pipes[$descriptor]);
            } elseif ($this->nonblockingClose && strlen($content) === self::OUTPUT_PORTION_BYTES) {
                $this->outputPortionPending = true;
            }
        }
        if ($this->outputPortionPending) {
            $this->processWork?->markReady();
        }
    }

    /** Final drain remains best effort, including EOF or the pipe that caused retirement. */
    private function readFinalOutput(): void
    {
        try {
            $this->readOutput();
        } catch (FailedToReadStdOutException | FailedToSetStdErrException) {
            $this->outputPortionPending = false;
            $this->detachEventLoop();
        }
    }

    /** @return float Current process-local monotonic seconds */
    private function monotonicNow(): float
    {
        return hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }

    /**
     * Read any remaining buffered output from stdout and stderr (best effort).
     */
    private function drainPipes(): void
    {
        if (isset($this->pipes[1]) && is_resource($this->pipes[1])) {
            $stdoutContent = stream_get_contents($this->pipes[1]);
            if ($stdoutContent !== false) {
                $this->unreadStdOut .= $stdoutContent;
            }
        }
        if (isset($this->pipes[2]) && is_resource($this->pipes[2])) {
            $stderrContent = stream_get_contents($this->pipes[2]);
            if ($stderrContent !== false) {
                $this->unreadStdErr .= $stderrContent;
            }
        }
    }

    /**
     * Close all open stream descriptors.
     *
     * @throws FailedToClosePipeException If any of the streams cannot be closed
     */
    private function closePipes(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe) && fclose($pipe) === false) {
                throw new FailedToClosePipeException('Failed to close pipe.');
            }
        }
    }
}
