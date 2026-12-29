<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Fs;

use Hilos\Fs\Exception\DirectoryNotFoundException;
use Hilos\Fs\Exception\FileNotFoundException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\FsPath;
use JsonException;
use stdClass;
use UnexpectedValueException;

/**
 * Validated registry of reviewed large framework source files and active size scanner.
 */
final class FrameworkSourceSizeRegistry
{
    public const int DEFAULT_LIMIT_BYTES = 1_048_576;
    public const int REVIEWED_SOURCE_LIMIT_BYTES = 3_145_728;
    public const string CANONICAL_REGISTRY_RELATIVE_PATH = 'framework/tests/large-source-files.json';

    /** @var list<string> */
    public const array EXCLUDED_DIRECTORY_NAMES = ['node_modules', 'dist', '.angular', 'vendor', '.phpunit.cache'];

    /** @var list<string> */
    public const array EXCLUDED_RELATIVE_PATHS = [
        'framework/frontend/stands/e2e/playwright-report',
        'framework/frontend/stands/e2e/test-results',
    ];

    private const int ROW_FIELD_COUNT = 2;
    private const string FRAMEWORK_DIRECTORY_NAME = 'framework';
    private const string FRAMEWORK_PREFIX = 'framework/';
    private const string FRAMEWORK_DATA_PATH = 'framework/data';
    private const string FRAMEWORK_DATA_PREFIX = 'framework/data/';
    private const string DATA_DIRECTORY_NAME = 'data';
    private const string GLOB_CHARACTERS = '*?[]{}';

    /** @var list<string> */
    private const array LOCKFILE_NAMES = ['package-lock.json', 'composer.lock', 'yarn.lock', 'pnpm-lock.yaml'];

    /** @var list<string> */
    private const array MINIFIED_SUFFIXES = ['.min.css', '.min.js'];

    /**
     * @param array<string, string> $entries Reviewed relative paths mapped to their purpose
     */
    private function __construct(private readonly array $entries)
    {
    }

    /**
     * @param string $repositoryRoot Absolute path of the repository root
     * @return self Validated canonical registry loaded from the repository
     *
     * @throws UnexpectedValueException If the canonical registry cannot be read or violates the registry format
     */
    public static function canonical(string $repositoryRoot): self
    {
        return self::fromFile(
            self::normalizeRoot($repositoryRoot) . '/' . self::CANONICAL_REGISTRY_RELATIVE_PATH,
            $repositoryRoot,
        );
    }

    /**
     * @param string $registryPath Absolute path of the JSON registry file
     * @param string $repositoryRoot Absolute path of the repository root
     * @return self Validated registry in lexicographical path order
     *
     * @throws UnexpectedValueException If the registry cannot be read or violates any format or filesystem rule
     */
    public static function fromFile(string $registryPath, string $repositoryRoot): self
    {
        $rows = self::readJson($registryPath);
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new UnexpectedValueException("Large source registry {$registryPath} must be a JSON list.");
        }

        $normalizedRoot = self::normalizeRoot($repositoryRoot);
        $entries = [];
        $previousPath = null;
        foreach ($rows as $index => $row) {
            $location = $registryPath . ' row ' . ($index + 1);
            if (!$row instanceof stdClass
                || count((array) $row) !== self::ROW_FIELD_COUNT
                || !property_exists($row, 'path')
                || !property_exists($row, 'purpose')
            ) {
                throw new UnexpectedValueException(
                    "Large source registry {$location} requires exactly path and purpose.",
                );
            }

            $path = $row->path;
            $purpose = $row->purpose;
            if (!is_string($path)
                || $path === ''
                || trim($path) !== $path
                || str_contains($path, "\n")
                || str_contains($path, "\r")
                || str_contains($path, "\0")
            ) {
                throw new UnexpectedValueException(
                    "Large source registry {$location} requires a nonempty single-line path without surrounding whitespace.",
                );
            }
            if (!is_string($purpose)
                || trim($purpose) === ''
                || str_contains($purpose, "\n")
                || str_contains($purpose, "\r")
                || str_contains($purpose, "\0")
            ) {
                throw new UnexpectedValueException(
                    "Large source registry {$location} requires a nonempty single-line purpose string.",
                );
            }

            $segments = self::validatePath($path, $location);
            if (isset($entries[$path])) {
                throw new UnexpectedValueException("Large source registry {$location} duplicates {$path}.");
            }
            if ($previousPath !== null && strcmp($path, $previousPath) < 0) {
                throw new UnexpectedValueException("Large source registry {$location} is out of path order.");
            }

            self::assertRegularFile($normalizedRoot, $segments, $path, $location);
            $entries[$path] = $purpose;
            $previousPath = $path;
        }

        return new self($entries);
    }

    /**
     * @param string $relativePath Repository-relative path using forward slashes
     * @return int Active file-size limit in bytes for the exact relative path
     */
    public function limitFor(string $relativePath): int
    {
        return isset($this->entries[$relativePath])
            ? self::REVIEWED_SOURCE_LIMIT_BYTES
            : self::DEFAULT_LIMIT_BYTES;
    }

    /**
     * @return array<string, string> Reviewed relative paths mapped to their purpose
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * Scans the framework check scope for regular files exceeding their active size limit.
     *
     * @param string $repositoryRoot Absolute path of the repository root
     * @return list<string> Sorted violation descriptions for files exceeding their active limit
     *
     * @throws UnexpectedValueException If the framework root is missing, not a directory, or a symbolic link
     * @throws DirectoryNotFoundException If a traversed directory cannot be found when listed
     * @throws FileNotFoundException If a regular file disappears before its size is read
     * @throws FileReadException If a directory cannot be listed or a file size cannot be read
     */
    public function findOversizedFiles(string $repositoryRoot): array
    {
        $normalizedRoot = self::normalizeRoot($repositoryRoot);
        $frameworkRoot = $normalizedRoot . '/' . self::FRAMEWORK_DIRECTORY_NAME;
        if (is_link($frameworkRoot) || !is_dir($frameworkRoot)) {
            throw new UnexpectedValueException(
                "Framework root {$frameworkRoot} must exist as a non-symlink directory.",
            );
        }

        $dataRoot = $frameworkRoot . '/' . self::DATA_DIRECTORY_NAME;
        $prefixLength = strlen($normalizedRoot) + 1;
        $oversized = [];
        $pending = [$frameworkRoot];
        while ($pending !== []) {
            $directory = array_pop($pending);
            foreach (FsPath::entries($directory) as $name) {
                $path = $directory . '/' . $name;
                if (is_link($path)) {
                    continue;
                }
                if (is_dir($path)) {
                    $relativePath = substr($path, $prefixLength);
                    if ($path !== $dataRoot
                        && !in_array($name, self::EXCLUDED_DIRECTORY_NAMES, true)
                        && !in_array($relativePath, self::EXCLUDED_RELATIVE_PATHS, true)
                    ) {
                        $pending[] = $path;
                    }
                    continue;
                }
                if (!is_file($path)) {
                    continue;
                }

                $relativePath = substr($path, $prefixLength);
                $size = FsPath::size($path);
                $limit = $this->limitFor($relativePath);
                if ($size > $limit) {
                    $oversized[] = "{$relativePath} ({$size} bytes exceeds active limit of {$limit} bytes)";
                }
            }
        }

        sort($oversized, SORT_STRING);

        return $oversized;
    }

    /**
     * @param string $repositoryRoot Absolute path of the repository root
     * @return string Repository root without a trailing slash
     *
     * @throws UnexpectedValueException If the repository root is empty
     */
    private static function normalizeRoot(string $repositoryRoot): string
    {
        if (trim($repositoryRoot) === '') {
            throw new UnexpectedValueException('Repository root must be a nonempty path.');
        }

        return rtrim($repositoryRoot, '/');
    }

    /**
     * @param string $path JSON registry file path
     * @return mixed Decoded JSON with objects distinct from lists
     *
     * @throws UnexpectedValueException If the file cannot be read or decoded
     */
    private static function readJson(string $path): mixed
    {
        try {
            return json_decode(FsPath::read($path), flags: JSON_THROW_ON_ERROR);
        } catch (FileNotFoundException | FileReadException | JsonException $exception) {
            throw new UnexpectedValueException(
                "Cannot load large source registry {$path}. " . $exception->getMessage(),
                previous: $exception,
            );
        }
    }

    /**
     * @param string $path Candidate repository-relative path
     * @param string $location Registry file and row label for error messages
     * @return list<string> Validated non-empty path segments
     *
     * @throws UnexpectedValueException If the path uses wildcards, escapes scope, or names a disallowed asset
     */
    private static function validatePath(string $path, string $location): array
    {
        if (str_contains($path, '\\')) {
            throw new UnexpectedValueException(
                "Large source registry {$location} path {$path} must not contain backslashes.",
            );
        }
        if (strpbrk($path, self::GLOB_CHARACTERS) !== false) {
            throw new UnexpectedValueException(
                "Large source registry {$location} path {$path} must not contain wildcard patterns.",
            );
        }
        if (str_starts_with($path, '/') || str_ends_with($path, '/')) {
            throw new UnexpectedValueException(
                "Large source registry {$location} path {$path} must not start or end with a slash.",
            );
        }

        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new UnexpectedValueException(
                    "Large source registry {$location} path {$path} must not contain empty, '.' or '..' segments.",
                );
            }
        }

        if (!str_starts_with($path, self::FRAMEWORK_PREFIX)
            || $path === self::FRAMEWORK_DATA_PATH
            || str_starts_with($path, self::FRAMEWORK_DATA_PREFIX)
        ) {
            throw new UnexpectedValueException(
                "Large source registry {$location} path {$path} must stay inside framework/ outside framework/data.",
            );
        }

        foreach ($segments as $segment) {
            if (in_array($segment, self::EXCLUDED_DIRECTORY_NAMES, true)) {
                throw new UnexpectedValueException(
                    "Large source registry {$location} path {$path} must not enter excluded directory {$segment}.",
                );
            }
        }

        foreach (self::EXCLUDED_RELATIVE_PATHS as $excludedPath) {
            if ($path === $excludedPath || str_starts_with($path, $excludedPath . '/')) {
                throw new UnexpectedValueException(
                    "Large source registry {$location} path {$path} must not enter excluded path {$excludedPath}.",
                );
            }
        }

        $lowercaseBasename = strtolower(basename($path));
        if (in_array($lowercaseBasename, self::LOCKFILE_NAMES, true)) {
            throw new UnexpectedValueException(
                "Large source registry {$location} path {$path} cannot register a lockfile.",
            );
        }
        foreach (self::MINIFIED_SUFFIXES as $suffix) {
            if (str_ends_with($lowercaseBasename, $suffix)) {
                throw new UnexpectedValueException(
                    "Large source registry {$location} path {$path} cannot register a minified file.",
                );
            }
        }

        return $segments;
    }

    /**
     * @param string $normalizedRoot Repository root without a trailing slash
     * @param list<string> $segments Validated path segments relative to the repository root
     * @param string $path Repository-relative path for error messages
     * @param string $location Registry file and row label for error messages
     *
     * @throws UnexpectedValueException If any segment is a symlink or the target is not an existing regular file
     */
    private static function assertRegularFile(
        string $normalizedRoot,
        array $segments,
        string $path,
        string $location,
    ): void {
        $currentPath = $normalizedRoot;
        foreach ($segments as $segment) {
            $currentPath .= '/' . $segment;
            if (is_link($currentPath)) {
                throw new UnexpectedValueException(
                    "Large source registry {$location} path {$path} must not traverse or point to a symbolic link.",
                );
            }
        }
        if (is_dir($currentPath)) {
            throw new UnexpectedValueException(
                "Large source registry {$location} path {$path} must point to a regular file, not a directory.",
            );
        }
        if (!is_file($currentPath)) {
            throw new UnexpectedValueException(
                "Large source registry {$location} path {$path} does not exist as a regular file.",
            );
        }
    }
}
