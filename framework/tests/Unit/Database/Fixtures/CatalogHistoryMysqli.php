<?php

declare(strict_types=1);

namespace Hilos\Database;

use Hilos\Database\Exception\SqlRuntime\DeadlockDetectedException;
use Hilos\Database\Exception\SqlRuntime\GoneAwayException;
use Hilos\Database\Exception\SqlRuntime\LockWaitTimeoutException;
use Hilos\Database\Exception\SqlRuntime\LostConnectionException;
use Hilos\Tests\Unit\Database\CatalogHistoryConnectionTest;
use Hilos\Tests\Unit\Database\CatalogHistoryConnection;
use Hilos\Tests\Unit\Database\CatalogHistoryResult;
use mysqli_sql_exception;
use RuntimeException;

function mysqli_connect(): CatalogHistoryConnection
{
    CatalogHistoryConnectionTest::$connections++;

    return new CatalogHistoryConnection();
}

function mysqli_set_charset(): bool
{
    return true;
}

function mysqli_query(CatalogHistoryConnection $connection, string $sql): CatalogHistoryResult|bool
{
    if (str_starts_with($sql, 'ROLLBACK TO SAVEPOINT ')) {
        CatalogHistoryConnectionTest::$savepointRollbacks++;
        if ($connection->lost) {
            throw new mysqli_sql_exception('MySQL server has gone away', GoneAwayException::MYSQL_ERROR_CODE);
        }
        if (CatalogHistoryConnectionTest::$failSavepointRollback) {
            throw new mysqli_sql_exception('ROLLBACK TO SAVEPOINT refused', 1064);
        }
        $name = substr($sql, strlen('ROLLBACK TO SAVEPOINT '));
        if (!isset($connection->savepoints[$name])) {
            throw new mysqli_sql_exception('Savepoint no longer exists', 1305);
        }
        [$connection->transactionRow, $connection->writes, $connection->ordinaryValue] = $connection->savepoints[$name];
        return true;
    }

    if (str_starts_with($sql, 'SET ')) {
        return true;
    }

    throw new RuntimeException("Unexpected mysqli_query SQL [{$sql}]");
}

function mysqli_get_server_info(): string
{
    CatalogHistoryConnectionTest::failDriverPhase('serverInfo');

    return CatalogHistoryConnectionTest::$serverInfo;
}

/** @return array{com_query?: string} */
function mysqli_get_connection_stats(CatalogHistoryConnection $connection): array
{
    if (CatalogHistoryConnectionTest::$queryReadings !== []) {
        $reading = array_shift(CatalogHistoryConnectionTest::$queryReadings);
        return $reading === null ? [] : ['com_query' => $reading];
    }
    return ['com_query' => (string)$connection->queryCommands];
}

/** @return ?list<mixed> */
function mysqli_fetch_row(CatalogHistoryResult $result): ?array
{
    if ($result->transactionProbe) {
        CatalogHistoryConnectionTest::failDriverPhase('fetch');
    }
    $row = $result->fetchRow();

    return $row === null ? null : array_values($row);
}

function mysqli_savepoint(CatalogHistoryConnection $connection, string $name): bool
{
    CatalogHistoryConnectionTest::$savepoints++;
    $connection->savepoints[$name] = [$connection->transactionRow, $connection->writes, $connection->ordinaryValue];
    CatalogHistoryConnectionTest::failDriverPhase('savepoint', $connection);
    return true;
}

function mysqli_release_savepoint(CatalogHistoryConnection $connection, string $name): bool
{
    CatalogHistoryConnectionTest::$savepointReleases++;
    CatalogHistoryConnectionTest::failDriverPhase('release', $connection);
    if ($connection->lost) {
        throw new mysqli_sql_exception('MySQL server has gone away', GoneAwayException::MYSQL_ERROR_CODE);
    }
    if (CatalogHistoryConnectionTest::$failRelease) {
        CatalogHistoryConnectionTest::$failRelease = false;
        $connection->discardTransaction();
        throw new mysqli_sql_exception('RELEASE SAVEPOINT refused', 1305);
    }
    if (CatalogHistoryConnectionTest::$releaseWarning !== null) {
        if (CatalogHistoryConnectionTest::$releaseBeforeWarning) {
            unset($connection->savepoints[$name]);
        }
        throw CatalogHistoryConnectionTest::$releaseWarning;
    }
    if (!isset($connection->savepoints[$name])) {
        throw new mysqli_sql_exception('Savepoint no longer exists', 1305);
    }
    unset($connection->savepoints[$name]);
    return true;
}

function mysqli_close(CatalogHistoryConnection $connection): bool
{
    CatalogHistoryConnectionTest::$closes++;
    $connection->closed = true;
    $connection->discardTransaction();
    if (CatalogHistoryConnectionTest::$failClose) {
        CatalogHistoryConnectionTest::$failClose = false;
        throw new RuntimeException('Close failed');
    }

    return true;
}

function mysqli_free_result(CatalogHistoryResult $result): void
{
    if ($result->transactionProbe) {
        CatalogHistoryConnectionTest::failDriverPhase('free');
    }
    if (CatalogHistoryConnectionTest::$failFree) {
        CatalogHistoryConnectionTest::$failFree = false;
        throw new RuntimeException('Result release failed');
    }
}

function mysqli_errno(CatalogHistoryConnection $connection): int
{
    return $connection->driverErrorCode;
}

function mysqli_error(): string
{
    return 'Driver returned false';
}

function mysqli_more_results(CatalogHistoryConnection $connection): bool
{
    return CatalogHistoryConnectionTest::$loseDrain || $connection->pendingResult;
}

function mysqli_next_result(CatalogHistoryConnection $connection): bool
{
    if (CatalogHistoryConnectionTest::$loseDrain) {
        CatalogHistoryConnectionTest::$loseDrain = false;
        throw new mysqli_sql_exception('Previous result lost', LostConnectionException::MYSQL_ERROR_CODE);
    }

    $connection->pendingResult = false;
    CatalogHistoryConnectionTest::failDriverPhase('next', $connection);
    $connection->driverErrorCode = CatalogHistoryConnectionTest::$advanceError;
    if ($connection->driverErrorCode === LockWaitTimeoutException::MYSQL_ERROR_CODE) {
        $connection->applyTimeoutOutcome();
    }
    $connection->result = new CatalogHistoryResult(['value' => 2]);
    $connection->storeNextResult = $connection->driverErrorCode === 0;
    return $connection->storeNextResult;
}

function mysqli_begin_transaction(CatalogHistoryConnection $connection): bool
{
    if (CatalogHistoryConnectionTest::$falseBegin) {
        CatalogHistoryConnectionTest::$falseBegin = false;
        $connection->driverErrorCode = CatalogHistoryConnectionTest::$errorCode;
        return false;
    }
    CatalogHistoryConnectionTest::$begins++;
    $connection->inTransaction = true;
    $connection->eventState = 'ACTIVE';
    $connection->eventReads = 0;
    $connection->ordinaryValue = null;
    $connection->transactionRow = CatalogHistoryConnectionTest::$row;
    $connection->writes = CatalogHistoryConnectionTest::$writes;
    $connection->driverErrorCode = 0;
    CatalogHistoryConnectionTest::failDriverPhase('begin', $connection);

    return true;
}

function mysqli_commit(CatalogHistoryConnection $connection): bool
{
    CatalogHistoryConnectionTest::$commits++;
    if (!CatalogHistoryConnectionTest::$refuseCommitLocally) {
        CatalogHistoryConnectionTest::$sentCommits++;
        $connection->queryCommands++;
    }
    if ($connection->lost) {
        throw new mysqli_sql_exception('MySQL server has gone away', GoneAwayException::MYSQL_ERROR_CODE);
    }
    if (CatalogHistoryConnectionTest::$falseCommit) {
        CatalogHistoryConnectionTest::$refuseCommitLocally = false;
        CatalogHistoryConnectionTest::$falseCommit = false;
        $connection->driverErrorCode = CatalogHistoryConnectionTest::$errorCode;
        if ($connection->driverErrorCode === DeadlockDetectedException::MYSQL_ERROR_CODE) {
            $connection->discardTransaction();
        }
        return false;
    }
    if (CatalogHistoryConnectionTest::$refuseCommit) {
        CatalogHistoryConnectionTest::$refuseCommit = false;
        $code = CatalogHistoryConnectionTest::$commitRefusalCode;
        if ($code === DeadlockDetectedException::MYSQL_ERROR_CODE) {
            $connection->discardTransaction();
        }
        throw new mysqli_sql_exception('COMMIT refused by the server', $code);
    }
    if (CatalogHistoryConnectionTest::$commitWarning !== null) {
        CatalogHistoryConnectionTest::$committingRow = $connection->transactionRow;
        CatalogHistoryConnectionTest::$committingWrites = $connection->writes;
        CatalogHistoryConnectionTest::$committingOrdinaryValue = $connection->ordinaryValue ?? CatalogHistoryConnectionTest::$ordinaryValue;
        throw CatalogHistoryConnectionTest::$commitWarning;
    }
    if (CatalogHistoryConnectionTest::$loseCommit) {
        CatalogHistoryConnectionTest::$loseCommit = false;
        CatalogHistoryConnectionTest::$committingRow = $connection->transactionRow;
        CatalogHistoryConnectionTest::$committingWrites = $connection->writes;
        throw new mysqli_sql_exception('Reply to COMMIT lost', LostConnectionException::MYSQL_ERROR_CODE);
    }

    if ($connection->hasCatalogWrites) {
        CatalogHistoryConnectionTest::$row = $connection->transactionRow;
        CatalogHistoryConnectionTest::$writes = $connection->writes;
    }
    if ($connection->ordinaryValue !== null) {
        CatalogHistoryConnectionTest::$ordinaryValue = $connection->ordinaryValue;
    }
    $connection->discardTransaction();

    return true;
}

function mysqli_rollback(CatalogHistoryConnection $connection): bool
{
    CatalogHistoryConnectionTest::$rollbacks++;
    if ($connection->lost) {
        throw new mysqli_sql_exception('MySQL server has gone away', GoneAwayException::MYSQL_ERROR_CODE);
    }
    if (CatalogHistoryConnectionTest::$failRollback) {
        CatalogHistoryConnectionTest::$failRollback = false;
        throw new mysqli_sql_exception('ROLLBACK refused', 1064);
    }
    $connection->discardTransaction();

    return true;
}

function mysqli_real_escape_string(CatalogHistoryConnection $connection, string $value): string
{
    return $value;
}

function mysqli_multi_query(CatalogHistoryConnection $connection, string $sql): bool
{
    if (
        str_contains($sql, 'performance_schema.events_transactions_current')
        || $sql === 'SELECT @@in_transaction, @@innodb_rollback_on_timeout'
        || $sql === 'SELECT @@innodb_rollback_on_timeout'
    ) {
        if ($connection->closed) {
            throw new RuntimeException('Reused a closed connection');
        }
        if ($connection->lost) {
            throw new mysqli_sql_exception('MySQL server has gone away', GoneAwayException::MYSQL_ERROR_CODE);
        }
        $connection->driverErrorCode = 0;
        CatalogHistoryConnectionTest::$probeSql = $sql;
        CatalogHistoryConnectionTest::$multiQueryProbes++;
        CatalogHistoryConnectionTest::failDriverPhase('probe', $connection);
        if (CatalogHistoryConnectionTest::$falseProbe) {
            return false;
        }
        $result = CatalogHistoryConnectionTest::transactionState($connection, $sql);
        if ($result === false) {
            return false;
        }
        $connection->result = $result;
        if (CatalogHistoryConnectionTest::$extraProbeResult) {
            CatalogHistoryConnectionTest::$extraProbeResult = false;
            $connection->pendingResult = true;
        }

        return true;
    }

    CatalogHistoryConnectionTest::$sqlQueries++;
    $connection->queryCommands++;
    if ($connection->closed) {
        throw new RuntimeException('Reused a closed connection');
    }
    if ($connection->lost) {
        throw new mysqli_sql_exception('MySQL server has gone away', GoneAwayException::MYSQL_ERROR_CODE);
    }
    $connection->driverErrorCode = 0;
    if (CatalogHistoryConnectionTest::$falseWitness && str_contains($sql, 'INSERT INTO `catalog_history_test`.`hilos_i18n_catalog_write`')) {
        CatalogHistoryConnectionTest::$falseWitness = false;
        $connection->driverErrorCode = CatalogHistoryConnectionTest::$errorCode;
        return false;
    }
    CatalogHistoryConnectionTest::query($connection, $sql);
    CatalogHistoryConnectionTest::failDriverPhase('send', $connection);
    if ($connection->affected > 0) {
        $connection->hasCatalogWrites = true;
    }

    return true;
}

function mysqli_store_result(CatalogHistoryConnection $connection): CatalogHistoryResult|false
{
    $result = $connection->result;
    if ($result?->transactionProbe) {
        CatalogHistoryConnectionTest::failDriverPhase('probeBuffer', $connection);
        $connection->result = null;

        return $result;
    }

    CatalogHistoryConnectionTest::failDriverPhase('buffer', $connection);
    if ($connection->storeNextResult) {
        $connection->storeNextResult = false;
        $connection->driverErrorCode = CatalogHistoryConnectionTest::$storeError;
        if ($connection->driverErrorCode !== 0) {
            return false;
        }
    }

    if (CatalogHistoryConnectionTest::$falseBuffer) {
        return false;
    }

    return $result ?? false;
}

function mysqli_field_count(CatalogHistoryConnection $connection): int
{
    return count($connection->result?->row ?? []);
}

function mysqli_insert_id(): int
{
    return 1;
}

function mysqli_affected_rows(CatalogHistoryConnection $connection): int
{
    return $connection->affected;
}

function sleep(int $seconds): never
{
    throw new RuntimeException("Catalog history unexpectedly waited {$seconds}s before reconnecting");
}
