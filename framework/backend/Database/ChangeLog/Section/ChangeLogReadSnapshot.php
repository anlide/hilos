<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Section;

use Closure;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Hilos;
use Hilos\HilosException;
use Throwable;

/** Reuses the archive facts and the database snapshot of the enclosing journal read. */
final class ChangeLogReadSnapshot
{
    /**
     * @template TResult
     * @param Closure(array<int, string>): TResult $read Journal reads sharing the archive month map
     * @param ?array<int, string> $openReceiptMonths Map supplied by a caller holding the journal snapshot
     * @param bool $reuseApplicationTransaction Whether the read may inherit the caller's transaction to see its writes
     * @return TResult Result assembled with the archive month map from the same database read scope
     * @throws HilosException When the snapshot or its reads fail
     */
    public static function read(Closure $read, ?array $openReceiptMonths = null, bool $reuseApplicationTransaction = false): mixed
    {
        try {
            if ($openReceiptMonths !== null) {
                return $read($openReceiptMonths);
            }
            $readWithArchiveMonths = static fn () => $read(Hilos::$db->changeLogBatches->openReceiptMonths());
            return $reuseApplicationTransaction && Database::canReadInApplicationTransaction(DatabaseNames::CHANGE_LOG)
                ? $readWithArchiveMonths()
                : Database::readSnapshot(DatabaseNames::CHANGE_LOG, $readWithArchiveMonths);
        } catch (HilosException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new DatabaseException('Cannot read the change log snapshot', previous: $failure);
        }
    }
}
