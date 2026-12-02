<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use Hilos\Fs\Exception\FileDeleteException;
use Hilos\Fs\FsPath;
use Throwable;

/** Runs independent fixture cleanup steps in order, preserving the first failure. */
final class FixtureCleanup
{
    /** @param callable(): mixed ...$steps Cleanup steps in execution order */
    public static function run(callable ...$steps): void
    {
        $firstFailure = null;
        foreach ($steps as $step) {
            try {
                $step();
            } catch (Throwable $failure) {
                if ($firstFailure === null) {
                    $firstFailure = $failure;
                } else {
                    error_log('Fixture cleanup: ' . $failure::class . ': ' . $failure->getMessage());
                }
            }
        }
        if ($firstFailure !== null) {
            throw $firstFailure;
        }
    }

    /** @param string $path Directory owned by this fixture */
    public static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $steps = [];
        foreach (FsPath::entries($path) as $entry) {
            $child = $path . '/' . $entry;
            $steps[] = static function () use ($child): void {
                if (is_link($child)) {
                    if (!unlink($child)) {
                        throw new FileDeleteException("Cannot delete fixture link: {$child}");
                    }
                } elseif (is_dir($child)) {
                    self::removeTree($child);
                } else {
                    FsPath::delete($child);
                }
            };
        }
        $steps[] = static fn () => FsPath::removeDirectory($path);
        self::run(...$steps);
    }
}
