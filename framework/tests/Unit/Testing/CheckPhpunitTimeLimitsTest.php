<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Testing;

use Hilos\Fs\FsPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckPhpunitTimeLimitsTest extends TestCase
{
    private const string PROJECT = 'example/project';
    private const string TEST_ID = 'Example\SampleTest::testAnswer#named case';

    /**
     * @return array<string, array{string, string|null, int, string|null}> Snapshots and expected CLI outcome by case
     */
    public static function comparisons(): array
    {
        $empty = '[]';
        $first = self::snapshot(75);
        $second = self::snapshot(90);

        return [
            'no overrides' => [$empty, $empty, 0, null],
            'same override' => [$first, $first, 0, null],
            'first step' => [$empty, $first, 0, null],
            'one more step' => [$first, $second, 0, null],
            'last step' => [self::snapshot(285), self::snapshot(300), 0, null],
            'two steps from default' => [$empty, $second, 1, self::PROJECT . ' ' . self::TEST_ID . ' 60 -> 90 seconds'],
            'two steps from an override' => [$first, self::snapshot(105), 1, self::PROJECT . ' ' . self::TEST_ID . ' 75 -> 105 seconds'],
            'decrease' => [$second, $first, 1, self::PROJECT . ' ' . self::TEST_ID . ' 90 -> 75 seconds'],
            'remove override' => [$first, $empty, 1, self::PROJECT . ' ' . self::TEST_ID . ' 75 -> 60 seconds'],
            'invalid base' => ['[', $empty, 2, 'Cannot load PHPUnit time limit configuration'],
            'duplicate in head' => [$empty, self::snapshot(75, 90), 2, 'duplicates ' . self::PROJECT . ' ' . self::TEST_ID],
            'missing head' => [$empty, null, 2, 'File not found'],
        ];
    }

    /**
     * @param string $base Base snapshot
     * @param string|null $head Head snapshot or null for a missing file
     * @param int $status Expected process exit code
     * @param string|null $diagnostic Expected output fragment or null for silence
     */
    #[DataProvider('comparisons')]
    public function testChecksTrustedSnapshots(string $base, ?string $head, int $status, ?string $diagnostic): void
    {
        $basePath = FsPath::createTempFile('phpunit-limits-base-');
        $headPath = $basePath . '.head.json';
        try {
            FsPath::write($basePath, $base);
            if ($head !== null) {
                FsPath::write($headPath, $head);
            }

            [$actualStatus, $output] = $this->runChecker([$basePath, $headPath]);
            self::assertSame($status, $actualStatus, $output);
            if ($diagnostic === null) {
                self::assertSame('', $output);
            } else {
                self::assertStringContainsString($diagnostic, $output);
            }
        } finally {
            FsPath::delete($headPath);
            FsPath::delete($basePath);
        }
    }

    /** Reports usage when the snapshot arguments are absent. */
    public function testRequiresTwoSnapshotArguments(): void
    {
        [$status, $output] = $this->runChecker([]);

        self::assertSame(2, $status);
        self::assertStringContainsString('BASE.json HEAD.json', $output);
    }

    /**
     * @param int ...$values Limits for repeated occurrences of the same key
     * @return string JSON snapshot
     */
    private static function snapshot(int ...$values): string
    {
        return json_encode(
            array_map(static fn (int $seconds): array => ['project' => self::PROJECT, 'test' => self::TEST_ID, 'seconds' => $seconds], $values),
            flags: JSON_THROW_ON_ERROR,
        );
    }

    /**
     * The OS exit status belongs to the standalone command and has no browser or stand gateway surface.
     *
     * @param list<string> $arguments Snapshot paths supplied on the command line
     * @return array{int, string} Exit status and combined output
     */
    private function runChecker(array $arguments): array
    {
        $script = dirname(__DIR__, 4) . '/scripts/check-phpunit-time-limits.php';
        $process = proc_open([PHP_BINARY, $script, ...$arguments], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        self::assertIsString($output);

        return [$status, $output];
    }
}
