<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use Closure;

/** Simulates failed file primitives only on the private handles opened by a return attempt. */
final class ChangeLogSnapshotIoFault
{
    public const string GZIP_READ_NOTICE = 'gzgets(): ' . self::GZIP_READ_DIAGNOSTIC;
    public const string GZIP_DOCREF_ORIGIN = "gzgets() [<a href='https://www.php.net/function.gzgets.html'>function.gzgets.html</a>]: ";
    public const string GZIP_READ_DOCREF_NOTICE = self::GZIP_DOCREF_ORIGIN . self::GZIP_READ_DIAGNOSTIC;

    private const string GZIP_READ_DIAGNOSTIC = 'Read of 8192 bytes failed with errno=5 Input/output error';

    private static ?self $active = null;

    /** @var array{resource, resource}|array{} The raw file and gzip reader owned by the return */
    public array $handles = [];

    private int $reads = 0;
    private int $gzipReads = 0;

    public function __construct(
        private readonly ?int $readNumber = null,
        private readonly ?string $closeHandle = null,
        private readonly ?int $gzipReadNumber = null,
        private readonly ?Closure $gzipRead = null,
    ) {
    }

    public function run(Closure $operation): mixed
    {
        self::$active = $this;
        try {
            return $operation();
        } finally {
            self::$active = null;
        }
    }

    public function execute(Closure $work): mixed
    {
        $result = $work();
        if (is_array($result) && is_resource($result[0] ?? null) && is_resource($result[1] ?? null)) {
            $this->handles = $result;
        }
        return $result;
    }

    public static function read(mixed $stream, int $length): string|false
    {
        return self::$active?->failsRead($stream) ? false : fread($stream, $length);
    }

    public static function readGzip(mixed $stream): string|false
    {
        $fault = self::$active;
        if ($fault?->gzipRead !== null && $stream === ($fault->handles[1] ?? null) && ++$fault->gzipReads === $fault->gzipReadNumber) {
            return ($fault->gzipRead)($stream);
        }

        return gzgets($stream);
    }

    public static function emitGzipNotice(string $message = self::GZIP_READ_NOTICE): void
    {
        // trigger_error() can only emit user severities. Deliver the native severity to the active handler.
        $handler = get_error_handler();
        if ($handler !== null) {
            $handler(E_NOTICE, $message, __FILE__, __LINE__);
        }
    }

    public static function closeGzip(mixed $stream): bool
    {
        $fails = self::$active?->failsClose($stream, 'gzip', 1);
        return gzclose($stream) && !$fails;
    }

    public static function closeRaw(mixed $stream): bool
    {
        $fails = self::$active?->failsClose($stream, 'raw', 0);
        return fclose($stream) && !$fails;
    }

    private function failsRead(mixed $stream): bool
    {
        return $stream === ($this->handles[0] ?? null) && ++$this->reads === $this->readNumber;
    }

    private function failsClose(mixed $stream, string $kind, int $index): bool
    {
        return $kind === $this->closeHandle && $stream === ($this->handles[$index] ?? null);
    }
}

namespace Hilos\Database\ChangeLog\Archive;

use Hilos\Tests\Fixtures\ChangeLogSnapshotIoFault;

function fread(mixed $stream, int $length): string|false
{
    return ChangeLogSnapshotIoFault::read($stream, $length);
}

function gzgets(mixed $stream): string|false
{
    return ChangeLogSnapshotIoFault::readGzip($stream);
}

function gzclose(mixed $stream): bool
{
    return ChangeLogSnapshotIoFault::closeGzip($stream);
}

function fclose(mixed $stream): bool
{
    return ChangeLogSnapshotIoFault::closeRaw($stream);
}
