<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Fs;

use Hilos\Fs\FsPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Verifies size boundaries, directory exclusions, symlink handling, and validation rules of FrameworkSourceSizeRegistry.
 */
final class FrameworkSourceSizeRegistryTest extends TestCase
{
    private const string TEMP_PREFIX = 'hilos-source-size-registry-';
    private const string REGISTRY_FILE_NAME = 'registry.json';

    /**
     * @return array<string, array{string, string}> Invalid registry JSON and expected diagnostic fragment by author mistake
     */
    public static function invalidRegistries(): array
    {
        return [
            'broken JSON' => ['[', 'Cannot load large source registry'],
            'object instead of list' => ['{}', 'must be a JSON list'],
            'scalar instead of list' => ['"framework/backend/Alpha.php"', 'must be a JSON list'],
            'list row instead of object' => [
                '[["framework/backend/Alpha.php","Shared module"]]',
                'requires exactly path and purpose',
            ],
            'missing purpose field' => [
                '[{"path":"framework/backend/Alpha.php"}]',
                'requires exactly path and purpose',
            ],
            'missing path field' => [
                '[{"purpose":"Shared module"}]',
                'requires exactly path and purpose',
            ],
            'wrong field name' => [
                '[{"file":"framework/backend/Alpha.php","purpose":"Shared module"}]',
                'requires exactly path and purpose',
            ],
            'extra field' => [
                '[{"path":"framework/backend/Alpha.php","purpose":"Shared module","limit":3145728}]',
                'requires exactly path and purpose',
            ],
            'non-string path' => [
                '[{"path":123,"purpose":"Shared module"}]',
                'requires a nonempty single-line path without surrounding whitespace',
            ],
            'empty path' => [
                '[{"path":"","purpose":"Shared module"}]',
                'requires a nonempty single-line path without surrounding whitespace',
            ],
            'leading whitespace in path' => [
                '[{"path":" framework/backend/Alpha.php","purpose":"Shared module"}]',
                'requires a nonempty single-line path without surrounding whitespace',
            ],
            'trailing whitespace in path' => [
                '[{"path":"framework/backend/Alpha.php ","purpose":"Shared module"}]',
                'requires a nonempty single-line path without surrounding whitespace',
            ],
            'multiline path with LF' => [
                '[{"path":"framework/backend/Alpha.php\nframework/backend/Beta.php","purpose":"Shared module"}]',
                'requires a nonempty single-line path without surrounding whitespace',
            ],
            'multiline path with CR' => [
                '[{"path":"framework/backend/Alpha.php\rframework/backend/Beta.php","purpose":"Shared module"}]',
                'requires a nonempty single-line path without surrounding whitespace',
            ],
            'non-string purpose' => [
                '[{"path":"framework/backend/Alpha.php","purpose":42}]',
                'requires a nonempty single-line purpose string',
            ],
            'empty purpose' => [
                '[{"path":"framework/backend/Alpha.php","purpose":""}]',
                'requires a nonempty single-line purpose string',
            ],
            'blank purpose' => [
                '[{"path":"framework/backend/Alpha.php","purpose":"   "}]',
                'requires a nonempty single-line purpose string',
            ],
            'multiline purpose with LF' => [
                '[{"path":"framework/backend/Alpha.php","purpose":"Line one\nLine two"}]',
                'requires a nonempty single-line purpose string',
            ],
            'multiline purpose with CR' => [
                '[{"path":"framework/backend/Alpha.php","purpose":"Line one\rLine two"}]',
                'requires a nonempty single-line purpose string',
            ],
            'duplicate path' => [
                '[{"path":"framework/backend/Alpha.php","purpose":"First"},{"path":"framework/backend/Alpha.php","purpose":"Second"}]',
                'duplicates framework/backend/Alpha.php',
            ],
            'paths out of order' => [
                '[{"path":"framework/backend/Beta.php","purpose":"Second"},{"path":"framework/backend/Alpha.php","purpose":"First"}]',
                'out of path order',
            ],
            'missing file' => [
                '[{"path":"framework/backend/Missing.php","purpose":"Deleted module"}]',
                'does not exist as a regular file',
            ],
            'directory instead of file' => [
                '[{"path":"framework/backend/Subdir","purpose":"Whole directory"}]',
                'must point to a regular file, not a directory',
            ],
            'wildcard asterisk' => [
                '[{"path":"framework/tests/*.php","purpose":"Wildcard pattern"}]',
                'must not contain wildcard patterns',
            ],
            'wildcard question mark' => [
                '[{"path":"framework/backend/Alph?.php","purpose":"Wildcard pattern"}]',
                'must not contain wildcard patterns',
            ],
            'wildcard character class' => [
                '[{"path":"framework/backend/[AB]lpha.php","purpose":"Wildcard pattern"}]',
                'must not contain wildcard patterns',
            ],
            'wildcard brace group' => [
                '[{"path":"framework/backend/{Alpha,Beta}.php","purpose":"Wildcard pattern"}]',
                'must not contain wildcard patterns',
            ],
            'path under demo' => [
                '[{"path":"demo/chat/backend/Example.php","purpose":"Demo file"}]',
                'must stay inside framework/ outside framework/data',
            ],
            'path under docs' => [
                '[{"path":"docs/agents/framework-development.md","purpose":"Agent guide"}]',
                'must stay inside framework/ outside framework/data',
            ],
            'path inside framework data' => [
                '[{"path":"framework/data/dataset.txt","purpose":"Dataset file"}]',
                'must stay inside framework/ outside framework/data',
            ],
            'framework data directory itself' => [
                '[{"path":"framework/data","purpose":"Data directory"}]',
                'must stay inside framework/ outside framework/data',
            ],
            'path inside vendor' => [
                '[{"path":"framework/vendor/pkg/Helper.php","purpose":"Vendor package"}]',
                'must not enter excluded directory vendor',
            ],
            'path inside node_modules' => [
                '[{"path":"framework/frontend/node_modules/pkg/index.js","purpose":"Frontend dependency"}]',
                'must not enter excluded directory node_modules',
            ],
            'path inside dist' => [
                '[{"path":"framework/frontend/dist/app.js","purpose":"Build output"}]',
                'must not enter excluded directory dist',
            ],
            'path inside angular cache' => [
                '[{"path":"framework/frontend/.angular/cache.json","purpose":"Angular cache"}]',
                'must not enter excluded directory .angular',
            ],
            'path inside phpunit cache' => [
                '[{"path":"framework/.phpunit.cache/results.json","purpose":"PHPUnit cache"}]',
                'must not enter excluded directory .phpunit.cache',
            ],
            'path inside stands e2e playwright-report' => [
                '[{"path":"framework/frontend/stands/e2e/playwright-report/index.html","purpose":"Playwright HTML report"}]',
                'must not enter excluded path framework/frontend/stands/e2e/playwright-report',
            ],
            'stands e2e playwright-report directory itself' => [
                '[{"path":"framework/frontend/stands/e2e/playwright-report","purpose":"Playwright report directory"}]',
                'must not enter excluded path framework/frontend/stands/e2e/playwright-report',
            ],
            'path inside stands e2e test-results' => [
                '[{"path":"framework/frontend/stands/e2e/test-results/trace.zip","purpose":"Playwright test artifact"}]',
                'must not enter excluded path framework/frontend/stands/e2e/test-results',
            ],
            'stands e2e test-results directory itself' => [
                '[{"path":"framework/frontend/stands/e2e/test-results","purpose":"Playwright test results directory"}]',
                'must not enter excluded path framework/frontend/stands/e2e/test-results',
            ],
            'leading slash' => [
                '[{"path":"/framework/backend/Alpha.php","purpose":"Leading slash"}]',
                'must not start or end with a slash',
            ],
            'trailing slash' => [
                '[{"path":"framework/backend/Alpha.php/","purpose":"Trailing slash"}]',
                'must not start or end with a slash',
            ],
            'empty path segment' => [
                '[{"path":"framework//backend/Alpha.php","purpose":"Double slash"}]',
                'must not contain empty',
            ],
            'leading dot segment' => [
                '[{"path":"./framework/backend/Alpha.php","purpose":"Relative dot prefix"}]',
                'must not contain empty',
            ],
            'inner dot segment' => [
                '[{"path":"framework/./backend/Alpha.php","purpose":"Redundant dot segment"}]',
                'must not contain empty',
            ],
            'backslash separator' => [
                '[{"path":"framework\\\\backend\\\\Alpha.php","purpose":"Windows path separator"}]',
                'must not contain backslashes',
            ],
            'package lockfile' => [
                '[{"path":"framework/frontend/package-lock.json","purpose":"Lockfile"}]',
                'cannot register a lockfile',
            ],
            'mixed-case package lockfile' => [
                '[{"path":"framework/frontend/Package-Lock.json","purpose":"Lockfile"}]',
                'cannot register a lockfile',
            ],
            'composer lockfile' => [
                '[{"path":"framework/composer.lock","purpose":"Lockfile"}]',
                'cannot register a lockfile',
            ],
            'yarn lockfile' => [
                '[{"path":"framework/frontend/yarn.lock","purpose":"Lockfile"}]',
                'cannot register a lockfile',
            ],
            'pnpm lockfile' => [
                '[{"path":"framework/frontend/pnpm-lock.yaml","purpose":"Lockfile"}]',
                'cannot register a lockfile',
            ],
            'minified stylesheet' => [
                '[{"path":"framework/frontend/vue/src/bootstrap.bidi.min.css","purpose":"Minified stylesheet"}]',
                'cannot register a minified file',
            ],
            'uppercase minified stylesheet' => [
                '[{"path":"framework/frontend/vue/src/Theme.MIN.CSS","purpose":"Minified stylesheet"}]',
                'cannot register a minified file',
            ],
            'minified script' => [
                '[{"path":"framework/frontend/vue/src/bundle.min.js","purpose":"Minified script"}]',
                'cannot register a minified file',
            ],
        ];
    }

    /** Enforces the 1 MiB inclusive default limit for files absent from the registry. */
    public function testAllowsDefaultLimitBoundaryAndReportsOneByteOver(): void
    {
        self::withTemporaryRepository(function (string $root): void {
            $registry = self::loadRegistryJson($root, '[]');
            $this->assertSame([], $registry->entries());
            $this->assertSame(1_048_576, $registry->limitFor('framework/backend/Regular.php'));

            self::writeSizedFile($root . '/framework/backend/ExactDefault.php', 1_048_576);
            $this->assertSame([], $registry->findOversizedFiles($root));

            self::writeSizedFile($root . '/framework/backend/OverDefault.php', 1_048_577);
            $expected = ['framework/backend/OverDefault.php (1048577 bytes exceeds active limit of 1048576 bytes)'];
            $this->assertSame($expected, $registry->findOversizedFiles($root));
            $this->assertSame($expected, $registry->findOversizedFiles($root . '/'));
        });
    }

    /** Enforces the 3 MiB inclusive limit for reviewed source files listed in the registry. */
    public function testAllowsReviewedLimitBoundaryAndReportsOneByteOver(): void
    {
        self::withTemporaryRepository(function (string $root): void {
            $reviewedPath = $root . '/framework/backend/Reviewed.php';
            self::writeSizedFile($reviewedPath, 3_145_728);

            $registry = self::loadRegistryJson(
                $root,
                '[{"path":"framework/backend/Reviewed.php","purpose":"Reviewed large source module"}]',
            );

            $this->assertSame(
                ['framework/backend/Reviewed.php' => 'Reviewed large source module'],
                $registry->entries(),
            );
            $this->assertSame(3_145_728, $registry->limitFor('framework/backend/Reviewed.php'));
            $this->assertSame([], $registry->findOversizedFiles($root));

            self::writeSizedFile($reviewedPath, 3_145_729);
            $this->assertSame(
                ['framework/backend/Reviewed.php (3145729 bytes exceeds active limit of 3145728 bytes)'],
                $registry->findOversizedFiles($root),
            );
        });
    }

    /** Keeps exact relative-path matching so same-basename siblings remain on the 1 MiB default limit. */
    public function testSiblingWithSameBasenameDoesNotInheritReviewedLimit(): void
    {
        self::withTemporaryRepository(function (string $root): void {
            self::writeSizedFile($root . '/framework/backend/Alpha/Example.php', 3_145_728);
            self::writeSizedFile($root . '/framework/backend/Beta/Example.php', 1_048_576);

            $registry = self::loadRegistryJson(
                $root,
                '[{"path":"framework/backend/Alpha/Example.php","purpose":"Reviewed Alpha implementation"}]',
            );

            $this->assertSame(3_145_728, $registry->limitFor('framework/backend/Alpha/Example.php'));
            $this->assertSame(1_048_576, $registry->limitFor('framework/backend/Beta/Example.php'));
            $this->assertSame([], $registry->findOversizedFiles($root));

            self::writeSizedFile($root . '/framework/backend/Beta/Example.php', 1_048_577);
            $this->assertSame(
                ['framework/backend/Beta/Example.php (1048577 bytes exceeds active limit of 1048576 bytes)'],
                $registry->findOversizedFiles($root),
            );
        });
    }

    /** Skips symlinks to oversized files, directories, and missing targets while checking regular files. */
    public function testIgnoresSymlinksDuringScanWhileCheckingRegularFiles(): void
    {
        self::withTemporaryRepository(function (string $root): void {
            $oversizedBytes = FrameworkSourceSizeRegistry::DEFAULT_LIMIT_BYTES + 1;
            $externalFile = $root . '/external/large.bin';
            $externalDirFile = $root . '/external/dir/large.bin';
            self::writeSizedFile($externalFile, $oversizedBytes);
            self::writeSizedFile($externalDirFile, $oversizedBytes);
            self::writeSizedFile($root . '/framework/backend/RegularOk.php', 1_048_576);

            $this->assertTrue(symlink($externalFile, $root . '/framework/backend/link-to-large.php'));
            $this->assertTrue(symlink(dirname($externalDirFile), $root . '/framework/backend/link-to-dir'));
            $this->assertTrue(symlink($root . '/external/absent.php', $root . '/framework/backend/dangling-link.php'));

            $registry = self::loadRegistryJson($root, '[]');
            $this->assertSame([], $registry->findOversizedFiles($root));

            self::writeSizedFile($root . '/framework/backend/RegularOver.php', 1_048_577);
            $this->assertSame(
                ['framework/backend/RegularOver.php (1048577 bytes exceeds active limit of 1048576 bytes)'],
                $registry->findOversizedFiles($root),
            );
        });
    }

    /** Skips root framework/data and excluded tool directories, while scanning nested data directories in order. */
    public function testPreservesFrameworkDataAndExcludedDirectoryExceptions(): void
    {
        self::withTemporaryRepository(function (string $root): void {
            $oversizedBytes = FrameworkSourceSizeRegistry::DEFAULT_LIMIT_BYTES + 1;
            self::writeSizedFile($root . '/framework/data/dataset.bin', $oversizedBytes);
            self::writeSizedFile($root . '/framework/data/nested/dataset.bin', $oversizedBytes);
            self::writeSizedFile($root . '/framework/frontend/node_modules/pkg/large.js', $oversizedBytes);
            self::writeSizedFile($root . '/framework/frontend/dist/large.js', $oversizedBytes);
            self::writeSizedFile($root . '/framework/frontend/.angular/cache/large.json', $oversizedBytes);
            self::writeSizedFile($root . '/framework/vendor/pkg/large.php', $oversizedBytes);
            self::writeSizedFile($root . '/framework/.phpunit.cache/large.cache', $oversizedBytes);

            self::writeSizedFile($root . '/framework/tests/Zeta.php', 1_048_577);
            self::writeSizedFile($root . '/framework/backend/data/large.txt', 1_048_577);

            $registry = self::loadRegistryJson($root, '[]');
            $this->assertSame(
                [
                    'framework/backend/data/large.txt (1048577 bytes exceeds active limit of 1048576 bytes)',
                    'framework/tests/Zeta.php (1048577 bytes exceeds active limit of 1048576 bytes)',
                ],
                $registry->findOversizedFiles($root),
            );
        });
    }

    /** Excludes only exact stands e2e report paths while scanning same-named subdirectories elsewhere. */
    public function testExcludesOnlyExactStandsE2eReportPaths(): void
    {
        self::withTemporaryRepository(function (string $root): void {
            $oversizedBytes = FrameworkSourceSizeRegistry::DEFAULT_LIMIT_BYTES + 1;
            self::writeSizedFile(
                $root . '/framework/frontend/stands/e2e/playwright-report/index.html',
                $oversizedBytes,
            );
            self::writeSizedFile(
                $root . '/framework/frontend/stands/e2e/test-results/run/trace.zip',
                $oversizedBytes,
            );
            self::writeSizedFile(
                $root . '/framework/frontend/stands/e2e/tests/playwright-report/report.html',
                $oversizedBytes,
            );
            self::writeSizedFile(
                $root . '/framework/frontend/stands/e2e/tests/test-results/artifact.txt',
                $oversizedBytes,
            );

            $registry = self::loadRegistryJson($root, '[]');
            $this->assertSame(
                [
                    'framework/frontend/stands/e2e/tests/playwright-report/report.html (1048577 bytes exceeds active limit of 1048576 bytes)',
                    'framework/frontend/stands/e2e/tests/test-results/artifact.txt (1048577 bytes exceeds active limit of 1048576 bytes)',
                ],
                $registry->findOversizedFiles($root),
            );

            $reviewedRegistry = self::loadRegistryJson(
                $root,
                '[{"path":"framework/frontend/stands/e2e/tests/playwright-report/report.html","purpose":"Fixture report"},'
                . '{"path":"framework/frontend/stands/e2e/tests/test-results/artifact.txt","purpose":"Fixture artifact"}]',
            );
            $this->assertSame(
                3_145_728,
                $reviewedRegistry->limitFor('framework/frontend/stands/e2e/tests/playwright-report/report.html'),
            );
            $this->assertSame(
                3_145_728,
                $reviewedRegistry->limitFor('framework/frontend/stands/e2e/tests/test-results/artifact.txt'),
            );
            $this->assertSame([], $reviewedRegistry->findOversizedFiles($root));
        });
    }

    /**
     * @param string $json Registry JSON containing a single author mistake
     * @param string $expectedMessage Expected diagnostic fragment
     */
    #[DataProvider('invalidRegistries')]
    public function testRejectsInvalidRegistryEntry(string $json, string $expectedMessage): void
    {
        self::withTemporaryRepository(function (string $root) use ($json, $expectedMessage): void {
            self::populateValidationFixture($root);

            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessage($expectedMessage);
            self::loadRegistryJson($root, $json);
        });
    }

    /** Refuses loading a registry file that does not exist. */
    public function testRejectsMissingRegistryFile(): void
    {
        self::withTemporaryRepository(function (string $root): void {
            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessage('Cannot load large source registry');
            FrameworkSourceSizeRegistry::fromFile($root . '/missing-registry.json', $root);
        });
    }

    /** Refuses a registry entry that points directly to a symbolic link. */
    public function testRejectsRegistryEntryPointingToSymlink(): void
    {
        self::withTemporaryRepository(function (string $root): void {
            $target = $root . '/framework/backend/Target.php';
            self::writeSizedFile($target, 16);
            $this->assertTrue(symlink($target, $root . '/framework/backend/Alias.php'));

            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessage('must not traverse or point to a symbolic link');
            self::loadRegistryJson(
                $root,
                '[{"path":"framework/backend/Alias.php","purpose":"Symlink to source"}]',
            );
        });
    }

    /** Refuses a registry entry whose intermediate path segment is a symbolic link. */
    public function testRejectsRegistryEntryTraversingSymlinkDirectory(): void
    {
        self::withTemporaryRepository(function (string $root): void {
            $realDirectory = $root . '/framework/backend/RealDir';
            self::writeSizedFile($realDirectory . '/Target.php', 16);
            $this->assertTrue(symlink($realDirectory, $root . '/framework/backend/LinkedDir'));

            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessage('must not traverse or point to a symbolic link');
            self::loadRegistryJson(
                $root,
                '[{"path":"framework/backend/LinkedDir/Target.php","purpose":"Source behind symlinked directory"}]',
            );
        });
    }

    /** Refuses an empty repository root path. */
    public function testRejectsEmptyRepositoryRoot(): void
    {
        self::withTemporaryRepository(function (string $root): void {
            $registryPath = $root . '/' . self::REGISTRY_FILE_NAME;
            FsPath::write($registryPath, '[]');

            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessage('Repository root must be a nonempty path.');
            FrameworkSourceSizeRegistry::fromFile($registryPath, '   ');
        });
    }

    /** Refuses scanning a repository root without a framework directory. */
    public function testRejectsMissingFrameworkRoot(): void
    {
        self::withTemporaryRepository(function (string $root): void {
            $registry = self::loadRegistryJson($root, '[]');
            FsPath::removeDirectory($root . '/framework');

            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessage('must exist as a non-symlink directory');
            $registry->findOversizedFiles($root);
        });
    }

    /** Refuses scanning when the framework root itself is a symbolic link. */
    public function testRejectsSymlinkedFrameworkRoot(): void
    {
        self::withTemporaryRepository(function (string $root): void {
            $registry = self::loadRegistryJson($root, '[]');
            FsPath::removeDirectory($root . '/framework');
            FsPath::ensureDirectory($root . '/real-framework');
            $this->assertTrue(symlink($root . '/real-framework', $root . '/framework'));

            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessage('must exist as a non-symlink directory');
            $registry->findOversizedFiles($root);
        });
    }

    /** Loads the canonical repository registry and verifies its reviewed paths and active limits. */
    public function testCanonicalRegistryLoadsReviewedSourcesWithThreeMibLimit(): void
    {
        $repositoryRoot = dirname(__DIR__, 4);
        $canonical = FrameworkSourceSizeRegistry::canonical($repositoryRoot);
        $entries = $canonical->entries();

        $this->assertSame(
            FrameworkSourceSizeRegistry::fromFile(
                $repositoryRoot . '/framework/tests/large-source-files.json',
                $repositoryRoot,
            )->entries(),
            $entries,
        );
        $this->assertNotSame([], $entries);
        foreach ($entries as $path => $purpose) {
            $this->assertNotSame('', trim($purpose));
            $this->assertSame(3_145_728, $canonical->limitFor($path));
        }
        $this->assertSame(1_048_576, $canonical->limitFor('framework/tests/Unit/Fs/FrameworkDataTest.php'));
    }

    /**
     * Runs a test callback against an isolated temporary repository root and removes the tree afterwards.
     *
     * @param callable(string): void $callback Callback receiving the absolute temporary repository root
     */
    private static function withTemporaryRepository(callable $callback): void
    {
        $root = sys_get_temp_dir() . '/' . self::TEMP_PREFIX . bin2hex(random_bytes(8));
        FsPath::ensureDirectory($root . '/framework');
        try {
            $callback($root);
        } finally {
            self::removeTree($root);
        }
    }

    /**
     * Populates real files and directories used by invalid-registry cases so each case hits its intended rule.
     *
     * @param string $root Temporary repository root
     */
    private static function populateValidationFixture(string $root): void
    {
        $relativeFiles = [
            'framework/backend/Alpha.php',
            'framework/backend/Beta.php',
            'framework/data/dataset.txt',
            'framework/vendor/pkg/Helper.php',
            'framework/frontend/node_modules/pkg/index.js',
            'framework/frontend/dist/app.js',
            'framework/frontend/.angular/cache.json',
            'framework/.phpunit.cache/results.json',
            'framework/frontend/stands/e2e/playwright-report/index.html',
            'framework/frontend/stands/e2e/test-results/trace.zip',
            'framework/frontend/package-lock.json',
            'framework/frontend/Package-Lock.json',
            'framework/composer.lock',
            'framework/frontend/yarn.lock',
            'framework/frontend/pnpm-lock.yaml',
            'framework/frontend/vue/src/bootstrap.bidi.min.css',
            'framework/frontend/vue/src/Theme.MIN.CSS',
            'framework/frontend/vue/src/bundle.min.js',
            'demo/chat/backend/Example.php',
            'docs/agents/framework-development.md',
        ];
        foreach ($relativeFiles as $relativePath) {
            self::writeSizedFile($root . '/' . $relativePath, 16);
        }
        FsPath::ensureDirectory($root . '/framework/backend/Subdir');
    }

    /**
     * Creates parent directories and writes a file of the requested byte size.
     *
     * @param string $path Absolute file path
     * @param int $bytes Exact byte size to write
     */
    private static function writeSizedFile(string $path, int $bytes): void
    {
        FsPath::ensureDirectory(dirname($path));
        FsPath::write($path, str_repeat('a', $bytes));
    }

    /**
     * Writes a JSON registry snapshot into the temporary root and loads it.
     *
     * @param string $root Temporary repository root
     * @param string $json Raw JSON registry contents
     * @return FrameworkSourceSizeRegistry Loaded registry instance
     */
    private static function loadRegistryJson(string $root, string $json): FrameworkSourceSizeRegistry
    {
        $registryPath = $root . '/' . self::REGISTRY_FILE_NAME;
        FsPath::write($registryPath, $json);

        return FrameworkSourceSizeRegistry::fromFile($registryPath, $root);
    }

    /**
     * Recursively removes a temporary directory tree, unlinking symbolic links without following them.
     *
     * @param string $path Absolute path of a file, symbolic link, or directory to remove
     */
    private static function removeTree(string $path): void
    {
        if (is_link($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            FsPath::delete($path);
            return;
        }
        foreach (FsPath::entries($path) as $name) {
            self::removeTree($path . '/' . $name);
        }
        FsPath::removeDirectory($path);
    }
}
