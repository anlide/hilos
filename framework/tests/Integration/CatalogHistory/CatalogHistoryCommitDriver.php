<?php

declare(strict_types=1);

namespace Hilos\Database;

use Closure;
use mysqli;
use mysqli_result;

/** Test-only boundary around the existing native entry points. */
final class CatalogHistoryCommitDriver
{
    /** @var ?Closure(mysqli): bool Next physical commit */
    public static ?Closure $commit = null;

    /** @var ?Closure(mysqli): bool Next lazy physical begin */
    public static ?Closure $begin = null;

    /** @var ?Closure(mysqli, string): (mysqli_result|bool) Direct mysqli_query hook */
    public static ?Closure $query = null;

    /** @var ?Closure(mysqli, string): bool Application and diagnostic multi-query SQL */
    public static ?Closure $multiQuery = null;

    /** @var ?Closure(mysqli, array|false): void Observes the same stats returned to Database */
    public static ?Closure $stats = null;

    public static int $queries = 0;

    public static int $commits = 0;
}

function mysqli_commit(mysqli $link): bool
{
    CatalogHistoryCommitDriver::$commits++;
    $commit = CatalogHistoryCommitDriver::$commit;
    CatalogHistoryCommitDriver::$commit = null;

    return $commit === null ? $link->commit() : $commit($link);
}

function mysqli_begin_transaction(mysqli $link): bool
{
    $begin = CatalogHistoryCommitDriver::$begin;
    CatalogHistoryCommitDriver::$begin = null;

    return $begin === null ? $link->begin_transaction() : $begin($link);
}

function mysqli_query(mysqli $link, string $sql, int $mode = MYSQLI_STORE_RESULT): mysqli_result|bool
{
    CatalogHistoryCommitDriver::$queries++;
    $query = CatalogHistoryCommitDriver::$query;

    return $query === null ? $link->query($sql, $mode) : $query($link, $sql);
}

function mysqli_multi_query(mysqli $link, string $sql): bool
{
    CatalogHistoryCommitDriver::$queries++;
    $query = CatalogHistoryCommitDriver::$multiQuery;

    return $query === null ? $link->multi_query($sql) : $query($link, $sql);
}

function mysqli_get_connection_stats(mysqli $link): array|false
{
    // mysqlnd exposes this operation as a global function. The callable bypasses this wrapper.
    $nativeStats = 'mysqli_get_connection_stats';
    $stats = $nativeStats($link);
    $observe = CatalogHistoryCommitDriver::$stats;
    CatalogHistoryCommitDriver::$stats = null;
    if ($observe !== null) {
        $observe($link, $stats);
    }

    return $stats;
}
