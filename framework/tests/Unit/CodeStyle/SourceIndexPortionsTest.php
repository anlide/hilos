<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\CodeStyle;

use Hilos\Tests\CodeStyle\RootPiece;
use Hilos\Tests\CodeStyle\Throws\ClassRecord;
use Hilos\Tests\CodeStyle\Throws\SourceIndex;
use PHPUnit\Framework\TestCase;

/** The fixtures are source input only: several deliberately cannot be loaded as PHP classes. */
final class SourceIndexPortionsTest extends TestCase
{
    private const string TREE = 'ThrowsTree/Integration';
    private const string CUT_DIRECTORY = 'tests';
    private const array EXCLUDED_PATHS = [self::TREE => ['tests/CodeStyle/Fixtures']];

    /** One index read root by root and piece by piece holds what one call over the same roots holds. */
    public function testIndexReadInPiecesEqualsTheIndexOfWholeRoots(): void
    {
        $index = new SourceIndex();
        foreach ([RootPiece::whole('Bad'), ...$this->treePieces(), RootPiece::whole('Good')] as $piece) {
            $this->read($index, $piece);
        }

        $whole = SourceIndex::forRoots($this->base(), ['Bad', 'Good', self::TREE], self::EXCLUDED_PATHS);
        self::assertNotEmpty($whole->classes());
        self::assertSame($this->paths($whole), $this->paths($index));
    }

    /** A piece brings the classes of its own files and of no other file of its root. */
    public function testPieceReadsOnlyItsOwnFiles(): void
    {
        $paths = [];
        foreach ($this->treePieces() as $piece) {
            $index = new SourceIndex();
            $this->read($index, $piece);
            $paths[$piece->name] = array_values(array_unique($this->paths($index)));
            sort($paths[$piece->name]);
        }

        self::assertSame([
            self::TREE . ':files-in-tests' => [
                self::TREE . '/tests/Cases.php',
                self::TREE . '/tests/Environment.php',
                self::TREE . '/tests/Helpers.php',
                self::TREE . '/tests/SqlCases.php',
            ],
            self::TREE . ':subdirectories-of-tests' => [self::TREE . '/tests/Fixtures/Visible.php'],
            self::TREE . ':outside-tests' => [self::TREE . '/backend/Product.php'],
        ], $paths);
    }

    /** A portion stopped midway is read again from its start, over the records it already left. */
    public function testPieceReadAgainLeavesTheSameClasses(): void
    {
        $index = new SourceIndex();
        foreach ($this->treePieces() as $piece) {
            $this->read($index, $piece);
        }
        $paths = $this->paths($index);
        self::assertNotEmpty($paths);

        $this->read($index, $this->treePieces()[0]);

        self::assertSame($paths, $this->paths($index));
    }

    /**
     * @param SourceIndex $index Index the piece is added to
     * @param RootPiece $piece Piece of a fixture root
     */
    private function read(SourceIndex $index, RootPiece $piece): void
    {
        $index->readPiece($this->base(), $piece, self::EXCLUDED_PATHS[$piece->root] ?? []);
    }

    /** @return list<RootPiece> The toy tree cut the way a root of the guard is */
    private function treePieces(): array
    {
        return RootPiece::cutAt(self::TREE, self::CUT_DIRECTORY);
    }

    /**
     * @param SourceIndex $index Index to describe
     * @return array<string, string> Path of every record by its class key, in key order
     */
    private function paths(SourceIndex $index): array
    {
        $paths = array_map(static fn(ClassRecord $class): string => $class->path, $index->classes());
        ksort($paths);

        return $paths;
    }

    /** @return string Absolute path the fixture roots are relative to */
    private function base(): string
    {
        return dirname(__DIR__, 2) . '/CodeStyle/Fixtures';
    }
}
