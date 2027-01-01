<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration\CatalogHistory;

use Hilos\Database\Database;
use Hilos\Database\Exception\SqlRuntime\LockWaitTimeoutException;
use Hilos\I18n\Update\CatalogUpdateRequest;
use Hilos\Tests\Unit\I18n\Update\ScriptedCatalogUpdateWork;
use PHPUnit\Framework\Assert;
use Throwable;

/** The second executor persists across its closed entrance and retry over request and reply pipes. */
final class CatalogHistoryContenderProcess
{
    private const int REPLY_FD = 3;
    private const int STOP_TIMEOUT_SECONDS = 2;

    /** @var resource */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    public function __construct(?array $argv = null, private readonly int $replyTimeoutSeconds = 20)
    {
        // Keep agent logs apart from the protocol and from PHPUnit's isolated-process stderr.
        $log = tmpfile();
        Assert::assertIsResource($log);
        try {
            $this->process = proc_open(
                $argv ?? [PHP_BINARY, __DIR__ . '/contender.php'],
                [0 => ['pipe', 'r'], 1 => $log, 2 => $log, self::REPLY_FD => ['pipe', 'w']],
                $this->pipes,
            );
        } finally {
            fclose($log);
        }
        Assert::assertIsResource($this->process);
        if (!stream_set_blocking($this->pipes[self::REPLY_FD], false)) {
            $this->abort();
            Assert::fail('Could not set the contender reply pipe to non-blocking mode.');
        }
    }

    public function call(string $command): array
    {
        $request = $command . "\n";
        // warning-suppressed: a broken request pipe fails this rendezvous with the command name.
        Assert::assertSame(strlen($request), @fwrite($this->pipes[0], $request), 'Could not send contender command ' . $command);
        $answer = json_decode($this->readReply($command), true, flags: JSON_THROW_ON_ERROR);
        Assert::assertIsArray($answer);
        Assert::assertArrayHasKey('command', $answer);
        Assert::assertSame($command, $answer['command']);

        return $answer;
    }

    private function readReply(string $command): string
    {
        $reply = $this->pipes[self::REPLY_FD];
        $deadline = hrtime(true) + $this->replyTimeoutSeconds * 1_000_000_000;
        $line = '';
        do {
            $remainingMicros = (int)ceil(($deadline - hrtime(true)) / 1_000);
            Assert::assertGreaterThan(0, $remainingMicros, 'Contender reply timed out for ' . $command);
            $read = [$reply];
            $write = null;
            $except = null;
            $ready = stream_select($read, $write, $except, intdiv($remainingMicros, 1_000_000), $remainingMicros % 1_000_000);
            Assert::assertNotFalse($ready, 'Could not poll contender reply for ' . $command);
            Assert::assertNotSame(0, $ready, 'Contender reply timed out for ' . $command);
            $chunk = fread($reply, 8192);
            Assert::assertIsString($chunk, 'Could not read contender reply for ' . $command);
            $line .= $chunk;
            if (str_ends_with($line, "\n")) {
                return $line;
            }
            Assert::assertFalse(feof($reply), 'Contender closed its reply pipe for ' . $command);
        } while (true);
    }

    public function close(): void
    {
        try {
            Assert::assertSame(['command' => 'stop'], $this->call('stop'));
            $reply = $this->pipes[self::REPLY_FD];
            $read = [$reply];
            $write = null;
            $except = null;
            Assert::assertSame(1, stream_select($read, $write, $except, self::STOP_TIMEOUT_SECONDS), 'Contender did not close its reply pipe.');
            Assert::assertSame('', fread($reply, 1), 'Contender sent data after acknowledging stop.');
            Assert::assertTrue(feof($reply), 'Contender did not exit after acknowledging stop.');
            Assert::assertSame(0, $this->reap(), 'Contender exited unsuccessfully.');
        } catch (Throwable $failure) {
            $this->abort();
            throw $failure;
        }
    }

    public function abort(): void
    {
        if (!is_resource($this->process)) {
            return;
        }
        if (proc_get_status($this->process)['running']) {
            proc_terminate($this->process, SIGKILL);
        }
        $this->reap();
    }

    private function reap(): int
    {
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        $this->pipes = [];

        return proc_close($this->process);
    }

    public static function serve(CatalogHistoryPhysicalCarrier $carrier): void
    {
        $reply = fopen('php://fd/' . self::REPLY_FD, 'w');
        Assert::assertIsResource($reply);
        $link = $carrier->connectPrimary($carrier->second);
        if (str_starts_with($carrier->variant, 'galera-')) {
            CatalogHistoryPhysicalCarrier::assertCausalRead($link);
        }
        $executor = new CatalogHistoryExecutor();
        $work = new ScriptedCatalogUpdateWork();
        while (($line = fgets(STDIN)) !== false) {
            $command = trim($line);
            if ($command === 'stop') {
                Database::close();
                self::reply($reply, ['command' => $command]);

                return;
            }
            Database::handlerStart();
            try {
                $answer = [
                    'command' => $command,
                    'pid' => getmypid(),
                    'identity' => CatalogHistoryPhysicalCarrier::identity($link),
                    'before' => CatalogHistoryPhysicalCarrier::snapshot($link),
                    'errno' => null,
                    'sql' => null,
                ];
                try {
                    match ($command) {
                        'start', 'blocked' => $executor->run($executor->agent->onStart(...)),
                        'retry' => $executor->run($executor->agent->onTick(...)),
                        'observe' => null,
                    };
                } catch (LockWaitTimeoutException $failure) {
                    $answer['errno'] = $failure->getCode();
                    $answer['sql'] = $failure->getQuery();
                    Assert::assertNull($executor->run(
                        static fn () => $executor->agent->startUpdate(CatalogUpdateRequest::manual(), $work),
                    ));
                }
                $answer['after'] = CatalogHistoryPhysicalCarrier::snapshot($link);
                $answer['facts'] = $executor->takeFacts();
                $answer['steps'] = $work->steps;
                $answer['closes'] = $work->closes;
                $answer['active'] = $executor->agent->activeRun()?->runId;
                Assert::assertFalse(Database::hasOpenTransactions());
            } finally {
                Assert::assertSame([], Database::handlerEnd());
            }
            self::reply($reply, $answer);
        }
        Database::close();
    }

    /** @param resource $pipe Dedicated reply descriptor */
    private static function reply($pipe, array $answer): void
    {
        $line = json_encode($answer, JSON_THROW_ON_ERROR) . "\n";
        Assert::assertSame(strlen($line), fwrite($pipe, $line));
    }
}
