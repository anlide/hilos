<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle;

use Closure;

/**
 * The part of a scanned root that one guard test judges.
 *
 * A root is judged whole unless it is too large for one test under the PHPUnit time
 * limit. Such a root is cut at one of its directories into the files directly in that
 * directory, the files in its subdirectories, one piece per named group of the root's
 * other directories, and everything else. The pieces hold every file of the root
 * exactly once, and the last of them takes a directory new to the root without a
 * change to the cut. A piece changes nothing a rule sees: rules are still built for
 * the root and handed paths relative to it. It only decides which files of the root
 * its test reads and which baseline records that test owns.
 */
final class RootPiece
{
    /**
     * @param string $root Source root relative to the repository
     * @param string $name Data set name of the test judging this piece
     * @param Closure(string): bool $matches Whether a path relative to the root belongs to this piece
     */
    private function __construct(public readonly string $root, public readonly string $name, private readonly Closure $matches)
    {
    }

    /**
     * @param string $root Source root relative to the repository
     * @return self The whole root as one piece, named by the root itself
     */
    public static function whole(string $root): self
    {
        return new self($root, $root, static fn(string $relativePath): bool => true);
    }

    /**
     * @param string $root Source root relative to the repository
     * @param string $directory Directory of the root, relative to it, that the cut runs through
     * @param list<list<string>> $groups First-level directories of the root judged together, each named once and none of them the cut one
     * @return list<self> The files directly in the directory, the files in its subdirectories, each group in turn, everything else
     */
    public static function cutAt(string $root, string $directory, array $groups = []): array
    {
        $prefix = $directory . '/';
        $inDirectory = static fn(string $relativePath): bool => str_starts_with($relativePath, $prefix);
        $inSubdirectory = static fn(string $relativePath): bool => $inDirectory($relativePath)
            && str_contains(substr($relativePath, strlen($prefix)), '/');
        $inGroup = static fn(string $relativePath, array $group): bool => in_array(strstr($relativePath, '/', true), $group, true);
        $grouped = array_merge(...$groups);

        return [
            new self(
                $root,
                $root . ':files-in-' . $directory,
                static fn(string $relativePath): bool => $inDirectory($relativePath) && !$inSubdirectory($relativePath),
            ),
            new self($root, $root . ':subdirectories-of-' . $directory, $inSubdirectory),
            ...array_map(
                static fn(array $group): self => new self(
                    $root,
                    $root . ':' . implode('+', $group),
                    static fn(string $relativePath): bool => $inGroup($relativePath, $group),
                ),
                $groups,
            ),
            new self(
                $root,
                $root . ':' . ($groups === [] ? 'outside-' . $directory : 'everything-else'),
                static fn(string $relativePath): bool => !$inDirectory($relativePath) && !$inGroup($relativePath, $grouped),
            ),
        ];
    }

    /**
     * @param string $relativePath Path of a file relative to the root, as the scanner yields it
     * @return bool True when this piece judges that file
     */
    public function holds(string $relativePath): bool
    {
        return ($this->matches)($relativePath);
    }

    /**
     * @param string $path Path of a file from the repository root, as a baseline key names it
     * @return bool True when the file lies below the root and this piece judges it
     */
    public function holdsRepositoryPath(string $path): bool
    {
        return str_starts_with($path, $this->root . '/') && $this->holds(substr($path, strlen($this->root) + 1));
    }
}
