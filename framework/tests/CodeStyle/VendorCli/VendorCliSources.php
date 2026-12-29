<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\VendorCli;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Lists the files of a tree that something may run, each with the language it is read
 * in, for VENDOR-CLI-LAUNCH.
 *
 * Unlike the PHP code-style roots, the walk covers the whole tree: a launch in a
 * Python harness, a shell entrypoint or a package script starts a process as surely
 * as one in PHP. A file is picked by its name — the extension, or `composer.json` and
 * `package.json` — and a file without an extension by its `#!` line.
 *
 * What is left out is left out on two grounds. By name, wherever it stands: the
 * dependency directories, which hold other people's code, and every dot-directory —
 * git, the editors, and the local trees of AI tools, which may hold whole checkouts.
 * By exact path: generated output, which is built from sources the walk reads anyway,
 * a stand's runtime data, which is root-owned and never code, and the checker's own
 * fixtures.
 */
final class VendorCliSources
{
    /** Directory names pruned wherever they stand, beside every name that starts with a dot. */
    private const array PRUNED_NAMES = ['vendor', 'node_modules', '__pycache__'];

    /**
     * Paths from the tree root that the walk never descends into; `*` stands for one
     * path segment.
     *
     * @var list<string>
     */
    public const array EXCLUDED_PATHS = [
        'var',
        'framework/data',
        'framework/tests/CodeStyle/Fixtures',
        'framework/frontend/*/dist',
        'framework/frontend/dist-pack',
        'framework/frontend/stands/e2e/test-results',
        'framework/frontend/stands/e2e/playwright-report',
        'demo/*/data',
        'demo/*/frontend/dist',
        'demo/*/frontend/dist-prerender',
        'demo/*/frontend/src/generated',
        'demo/*/tests/e2e/test-results',
        'demo/*/tests/e2e/playwright-report',
    ];

    /** @var array<string, SourceLanguage> */
    private const array LANGUAGE_BY_EXTENSION = [
        'php' => SourceLanguage::Php,
        'ts' => SourceLanguage::JavaScript,
        'tsx' => SourceLanguage::JavaScript,
        'mts' => SourceLanguage::JavaScript,
        'cts' => SourceLanguage::JavaScript,
        'js' => SourceLanguage::JavaScript,
        'jsx' => SourceLanguage::JavaScript,
        'mjs' => SourceLanguage::JavaScript,
        'cjs' => SourceLanguage::JavaScript,
        'py' => SourceLanguage::Python,
        'sh' => SourceLanguage::Shell,
        'bash' => SourceLanguage::Shell,
    ];

    /** File names read as manifests, wherever they stand. */
    private const array MANIFESTS = ['composer.json', 'package.json'];

    /** @var array<string, SourceLanguage> The interpreter a `#!` line names, keyed by the head of its name */
    private const array LANGUAGE_BY_INTERPRETER = [
        'sh' => SourceLanguage::Shell,
        'bash' => SourceLanguage::Shell,
        'dash' => SourceLanguage::Shell,
        'zsh' => SourceLanguage::Shell,
        'python' => SourceLanguage::Python,
        'node' => SourceLanguage::JavaScript,
        'php' => SourceLanguage::Php,
    ];

    /** How much of an extensionless file is read to find its `#!` line. */
    private const int SHEBANG_BYTES = 128;

    private readonly string $root;

    /**
     * @param string $root Absolute path of the tree to walk
     * @param list<string> $excludedPaths Paths from the root never descended into, `*` standing for one segment
     */
    public function __construct(string $root, private readonly array $excludedPaths)
    {
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
    }

    /**
     * @param string $root Absolute path of the repository root
     * @return self The repository's runnable files, with its generated and runtime paths left out
     */
    public static function forRepository(string $root): self
    {
        return new self($root, self::EXCLUDED_PATHS);
    }

    /**
     * @return array<string, SourceLanguage> Language of every runnable file, keyed by its path from the root, in path order
     */
    public function files(): array
    {
        $filtered = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            fn(SplFileInfo $current): bool => !$current->isDir() || $this->isWalked($current),
        );

        $files = [];
        foreach (new RecursiveIteratorIterator($filtered) as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile()) {
                continue;
            }
            $language = $this->languageOf($file);
            if ($language !== null) {
                $files[$this->relativePath($file)] = $language;
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * @param string $relativePath Path of a listed file from the root
     * @return string Whole file contents
     */
    public function read(string $relativePath): string
    {
        return (string)file_get_contents($this->root . '/' . $relativePath);
    }

    /**
     * @param SplFileInfo $directory Directory the walk is about to descend into
     * @return bool True when it may hold runnable files of the tree
     */
    private function isWalked(SplFileInfo $directory): bool
    {
        $name = $directory->getFilename();
        if (str_starts_with($name, '.') || in_array($name, self::PRUNED_NAMES, true)) {
            return false;
        }
        $relativePath = $this->relativePath($directory);
        foreach ($this->excludedPaths as $excluded) {
            if (fnmatch($excluded, $relativePath, FNM_PATHNAME)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param SplFileInfo $file A file met by the walk
     * @return SourceLanguage|null The language it is read in, or null when nothing runs it
     */
    private function languageOf(SplFileInfo $file): ?SourceLanguage
    {
        $name = $file->getFilename();
        if (in_array($name, self::MANIFESTS, true)) {
            return SourceLanguage::Manifest;
        }
        if (str_contains($name, '.')) {
            return self::LANGUAGE_BY_EXTENSION[$file->getExtension()] ?? null;
        }

        $head = (string)file_get_contents($file->getPathname(), length: self::SHEBANG_BYTES);
        if (preg_match('~^#![ \t]*(\S+)(?:[ \t]+(?:-\S+[ \t]+)*(\S+))?~', $head, $shebang) !== 1) {
            return null;
        }
        $interpreter = basename($shebang[1]);
        if ($interpreter === 'env' && isset($shebang[2])) {
            $interpreter = $shebang[2];
        }

        return self::LANGUAGE_BY_INTERPRETER[rtrim($interpreter, '0123456789.')] ?? null;
    }

    /**
     * @param SplFileInfo $entry A file or directory under the root
     * @return string Its path from the root
     */
    private function relativePath(SplFileInfo $entry): string
    {
        return substr(str_replace('\\', '/', $entry->getPathname()), strlen($this->root) + 1);
    }
}
