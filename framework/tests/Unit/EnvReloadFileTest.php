<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\Exception\EnvException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnvReloadFileTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> File and optional read diagnostic */
    public static function fileFailures(): iterable
    {
        yield 'active entry with unavailable metadata' => ['.env', null];
        yield 'example stream with a read error after the first line' => ['.env.example', 'errno=' . SOCKET_EISDIR];
    }

    /**
     * @param string $file Name of the dotenv file where the operation fails
     * @param ?string $diagnostic System read diagnostic, or null for a metadata failure
     */
    #[DataProvider('fileFailures')]
    public function testFileFailureRefusesReloadBeforePublishingEitherCache(string $file, ?string $diagnostic): void
    {
        $timeout = EnvConstants::HTTP_REQUEST_HEAD_TIMEOUT_MS;
        $name = EnvConstants::CLUSTER_NODE_NAME;
        $capabilities = EnvConstants::CLUSTER_NODE_CAPABILITIES;
        $previous = [];
        self::assertTrue(stream_wrapper_register(EnvReloadFaultStream::SCHEME, EnvReloadFaultStream::class));

        try {
            foreach ([$timeout, $name, $capabilities] as $key) {
                $previous[$key->name] = getenv($key->name);
                putenv($key->name);
            }
            EnvReloadFaultStream::$contents = [
                '.env' => "{$timeout->name}=2000\n{$name->name}=Original node\n",
                '.env.example' => "{$capabilities->name}=original-capability\n",
            ];
            $root = EnvReloadFaultStream::SCHEME . '://project';
            $env = new EnvAccessor();
            $env->init($root);
            $env->prepareHttpRequestHeadTimeout();

            EnvReloadFaultStream::$contents = [
                '.env' => "{$timeout->name}=4000\n{$name->name}=Edited node\n",
                '.env.example' => "{$capabilities->name}=edited-capability\n",
            ];
            if ($diagnostic === null) {
                EnvReloadFaultStream::$missingMetadata = $file;
            } else {
                EnvReloadFaultStream::$brokenRead = $file;
            }
            clearstatcache();

            $forwarded = [];
            $handler = static function (int $severity, string $message) use (&$forwarded): bool {
                $forwarded[] = [$severity, $message];
                return true;
            };
            set_error_handler($handler);
            try {
                try {
                    $env->reload();
                    self::fail('A failed filesystem operation must refuse the whole reload');
                } catch (EnvException $error) {
                    self::assertStringContainsString($root . '/' . $file, $error->getMessage());
                    self::assertStringNotContainsString('Edited node', $error->getMessage());
                    self::assertStringNotContainsString('edited-capability', $error->getMessage());
                    if ($diagnostic !== null) {
                        self::assertStringContainsString($diagnostic, $error->getMessage());
                    }
                }

                self::assertSame($handler, get_error_handler());
                self::assertSame([], $forwarded);
                self::assertSame(2_000, $env[$timeout]->int());
                self::assertSame('Original node', $env[$name]->string());
                self::assertSame('original-capability', $env[$capabilities]->string());
            } finally {
                restore_error_handler();
            }
        } finally {
            EnvReloadFaultStream::$contents = [];
            EnvReloadFaultStream::$missingMetadata = null;
            EnvReloadFaultStream::$brokenRead = null;
            stream_wrapper_unregister(EnvReloadFaultStream::SCHEME);
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
            clearstatcache();
        }
    }
}

/** Provides one chunk per file and can fail its metadata lookup or its next read. */
final class EnvReloadFaultStream
{
    public const string SCHEME = 'hilos-env-reload-test';

    /** @var array<string, string> Contents by entry name */
    public static array $contents = [];

    public static ?string $missingMetadata = null;
    public static ?string $brokenRead = null;

    /** @var ?resource Stream context supplied by PHP */
    public mixed $context = null;

    private string $name;
    private bool $sentContents = false;
    private bool $eof = false;

    /** @var list<string> Directory entries still to return */
    private array $entries = [];

    /** @return array<int|string, int>|false File or directory metadata */
    public function url_stat(string $path, int $flags): array|false
    {
        $name = basename($path);
        if ($name === self::$missingMetadata) {
            return false;
        }
        return stat(array_key_exists($name, self::$contents) ? __FILE__ : __DIR__);
    }

    public function dir_opendir(string $path, int $options): bool
    {
        $this->entries = array_keys(self::$contents);
        return true;
    }

    public function dir_readdir(): string|false
    {
        return array_shift($this->entries) ?? false;
    }

    public function dir_closedir(): bool
    {
        return true;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->name = basename($path);
        return array_key_exists($this->name, self::$contents);
    }

    public function stream_read(int $count): string|false
    {
        if (!$this->sentContents) {
            $this->sentContents = true;
            return self::$contents[$this->name];
        }

        $this->eof = true;
        if ($this->name !== self::$brokenRead) {
            return '';
        }

        // Reading a directory descriptor produces the plain stream's native errno notice.
        $directory = fopen(__DIR__, 'rb');
        try {
            return fread($directory, $count);
        } finally {
            fclose($directory);
        }
    }

    public function stream_eof(): bool
    {
        return $this->eof;
    }

    public function stream_close(): void
    {
    }
}
