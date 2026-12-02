<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

use Generator;
use Hilos\Core\Daemon\Cron\CronRule;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\CollectionNotFoundException;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Hilos;

/** Shares the UTC retention boundary and nightly month selection with retention previews. */
final class ChangeLogNightlyTransfer
{
    /** Framework cron name owned by the change log archiver. */
    public const string RULE_NAME = CronRule::FRAMEWORK_NAME_PREFIX . 'change_log_transfer';

    /** Runs at 04:30 in the project time zone. */
    public const string SCHEDULE = '30 4 * * *';

    /**
     * A month is due only once it lies entirely before the retention boundary.
     *
     * @param int $retentionMonths Retention in UTC months, or the forever setting
     * @param int $atMs Evaluation moment in Unix epoch milliseconds
     * @return ?ChangeLogMonth First retained UTC month, or null for unlimited retention
     * @throws InvalidArgumentException When the retention is negative
     * @throws InvalidFormatException When a boundary has no YYYY-MM key
     */
    public static function keptFrom(int $retentionMonths, int $atMs): ?ChangeLogMonth
    {
        return $retentionMonths === ChangeLogRetention::FOREVER
            ? null
            : ChangeLogMonth::current($atMs)->monthsEarlier($retentionMonths);
    }

    /**
     * @param int $retentionMonths Retention in UTC months, or the forever setting
     * @param int $atMs Evaluation moment in Unix epoch milliseconds
     * @return list<ChangeLogMonth> Eligible months with journal operations, oldest first
     * @throws InvalidArgumentException When the retention is negative
     * @throws InvalidFormatException When a journal month or boundary has no YYYY-MM key
     * @throws DatabaseException When the journal or batch facts cannot be read
     * @throws CollectionNotFoundException When change log batches are not mounted
     * @throws DbCollectionNotReadableException When this process cannot read change log batches
     */
    public static function dueMonths(int $retentionMonths, int $atMs): array
    {
        return iterator_to_array(self::eligibleMonths($retentionMonths, $atMs, []), false);
    }

    /**
     * @param int $retentionMonths Retention in UTC months, or the forever setting
     * @param int $atMs Evaluation moment in Unix epoch milliseconds
     * @param array<string, true> $unmovedMonths Months already attempted in the current pass
     * @return ?ChangeLogMonth Oldest eligible month, or null when the pass should close
     * @throws InvalidArgumentException When the retention is negative
     * @throws InvalidFormatException When a journal month or boundary has no YYYY-MM key
     * @throws DatabaseException When the journal or batch facts cannot be read
     * @throws CollectionNotFoundException When change log batches are not mounted
     * @throws DbCollectionNotReadableException When this process cannot read change log batches
     */
    public static function firstDueMonth(int $retentionMonths, int $atMs, array $unmovedMonths): ?ChangeLogMonth
    {
        foreach (self::eligibleMonths($retentionMonths, $atMs, $unmovedMonths) as $month) {
            return $month;
        }
        return null;
    }

    /**
     * @param int $retentionMonths Retention in UTC months, or the forever setting
     * @param int $atMs Evaluation moment in Unix epoch milliseconds
     * @param array<string, true> $excludedMonths Months already attempted in the current pass
     * @return Generator<int, ChangeLogMonth> Eligible operation months, oldest first
     * @throws InvalidArgumentException When the retention is negative
     * @throws InvalidFormatException When a journal month or boundary has no YYYY-MM key
     * @throws DatabaseException When the journal or batch facts cannot be read
     * @throws CollectionNotFoundException When change log batches are not mounted
     * @throws DbCollectionNotReadableException When this process cannot read change log batches
     */
    private static function eligibleMonths(int $retentionMonths, int $atMs, array $excludedMonths): Generator
    {
        $limit = self::keptFrom($retentionMonths, $atMs);
        if ($limit === null) {
            return;
        }

        $batches = Hilos::$db->changeLogBatches;
        $excludedMonths += array_fill_keys($batches->monthsKeptFromNight(), true);
        $archivedOpenReceipts = array_keys($batches->openReceiptMonths());

        foreach (ChangeLogBatchRows::forJournal()->scanOperationMonthsBefore($limit, $archivedOpenReceipts) as $month) {
            if (!isset($excludedMonths[$month->toString()])) {
                yield $month;
            }
        }
    }
}
