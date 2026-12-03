<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Database\View\Item\ChangeLogBatch;

/**
 * Shared wire payload shape for the test:change-log:batches report.
 */
final class ChangeLogBatchReport
{
    public const string batches = 'batches';
    public const string liveMonths = 'liveMonths';
    public const string month = 'month';
    public const string state = 'state';
    public const string protectedFromNight = 'protectedFromNight';
    public const string file = 'file';

    /**
     * Shapes archive batch rows for the command reply, ordered by month ascending.
     *
     * @param iterable<ChangeLogBatch> $batches Archive batch rows as seen by the owner
     * @param list<string> $liveMonths Past UTC months with live operations, oldest first
     * @return array{batches: list<array{month: string, state: string, protectedFromNight: bool, file: ?string}>, liveMonths: list<string>} Reply
     * @throws InvalidFormatException When a batch month or file version cannot form an archive filename
     */
    public static function payload(iterable $batches, array $liveMonths): array
    {
        $rows = [];
        foreach ($batches as $batch) {
            $month = $batch->month;
            $fileVersion = $batch->fileVersion;
            $rows[] = [
                self::month => $month,
                self::state => $batch->state,
                self::protectedFromNight => $batch->protected_from_night,
                self::file => $fileVersion > 0
                    ? ChangeLogBatchFile::fileName(ChangeLogMonth::fromString($month), $fileVersion)
                    : null,
            ];
        }

        usort(
            $rows,
            static fn (array $left, array $right): int => strcmp($left[self::month], $right[self::month]),
        );

        return [
            self::batches => $rows,
            self::liveMonths => $liveMonths,
        ];
    }
}
