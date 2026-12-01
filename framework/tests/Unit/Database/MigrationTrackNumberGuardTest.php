<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database;

use Hilos\Database\MigrationTrackCheck;
use Hilos\Fs\FsPath;
use PHPUnit\Framework\TestCase;

/**
 * Every demo Schema track takes each migration number once per direction.
 *
 * Schema is the track registered at startup. One up file and one down file of
 * the same number are a pair; two files of one direction are a collision.
 */
final class MigrationTrackNumberGuardTest extends TestCase
{
    /** Directory and track name registered for ordinary migrations. */
    private const string SCHEMA_TRACK = 'Schema';

    /** Two files of one direction on one Schema number are a collision. */
    public function testSchemaNumberIsTakenOncePerDirection(): void
    {
        $tracks = $this->schemaTracks();
        $this->assertGreaterThan(
            0,
            count($tracks),
            'no Schema migration track was found at all - the glob stopped seeing them',
        );
        $violations = [];
        foreach ($tracks as $relativeTrack => $track) {
            foreach (MigrationTrackCheck::takenTwice(FsPath::entries($track)) as $number => $fileNames) {
                foreach ($fileNames as $fileName) {
                    $violations[] = 'MIGRATION-NUMBER-TAKEN-TWICE ' . $relativeTrack . '/' . $fileName
                        . ':1 — ' . self::SCHEMA_TRACK . ' migration number ' . $number
                        . ' has multiple files for one direction';
                }
            }
        }
        $this->assertSame([], $violations, implode(PHP_EOL, $violations));
    }

    /**
     * Schema tracks present on disk, ordered by the path from the repository root.
     *
     * @return array<string, string> Repository-relative directory => absolute directory
     */
    private function schemaTracks(): array
    {
        $root = dirname(__DIR__, 4);
        $tracks = [];
        foreach (glob($root . '/demo/*/backend/Database/Migration/' . self::SCHEMA_TRACK, GLOB_ONLYDIR) ?: [] as $track) {
            $tracks[substr($track, strlen($root) + 1)] = $track;
        }
        ksort($tracks);

        return $tracks;
    }
}
