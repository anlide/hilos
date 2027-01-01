<?php

declare(strict_types=1);

namespace Hilos\Database;

use Closure;
use ErrorException;
use Hilos\Constants\TimeConstants;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Exception\SqlRuntime\DeadlockDetectedException;
use Hilos\Database\Exception\CatalogHistoryCommitUnknownException;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Database\Exception\DatabaseParamsException;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\NamedDatabaseException;
use Hilos\Database\Exception\SqlConnection\CantConnectToMysqlServerException;
use Hilos\Database\Exception\SqlRuntime\LockWaitTimeoutException;
use Hilos\Database\Exception\SqlRuntime\TableNotFoundException;
use Hilos\Database\Exception\TestRollbackRefusedException;
use Hilos\Database\Exception\TestRollbackSqlRefusedException;
use Hilos\Database\Exception\Transaction\AnnouncementFailedException;
use Hilos\Database\Exception\Transaction\CrossConnectionWriteException;
use Hilos\Database\Exception\Transaction\MemoryRollbackFailedException;
use Hilos\Database\Exception\Transaction\NestedTransactionRefusedException;
use Hilos\Database\Exception\Transaction\TransactionLeftOpenException;
use Hilos\Database\Exception\Transaction\TransactionNotOpenException;
use Hilos\Database\ResultSet\ResultSet;
use Hilos\Database\ResultSet\ResultSetCollection;
use Hilos\Database\Transaction\CatalogHistoryCapture;
use Hilos\Database\Transaction\CatalogHistoryCommit;
use Hilos\Database\Transaction\TestRollbackScope;
use Hilos\Database\Transaction\TestRollbackSqlGuard;
use Hilos\Database\Transaction\TransactionLevel;
use Hilos\Environment\NonProductionGate;
use Hilos\HilosException;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use Throwable;

/**
 * Static multi-connection MySQL access layer with reconnect and result-set caching.
 */
class Database
{
    private const string TEST_SQL_MODE_QUERY = 'SELECT @@SESSION.sql_mode';
    private const string UNSIGNED_BIGINT_MAX = '18446744073709551615';
    private const int TABLE_ACCESS_DENIED = 1142;
    private const int SAVEPOINT_DOES_NOT_EXIST = 1305;

    /** @var array<int, DatabaseConnectionConfig> */
    private static array $configurations = [];

    /** @var array<string, DatabaseBinding> Boot-time project registrations, private to this process like connection indices */
    private static array $databaseBindings = [];

    /** @var array<int, ?mysqli> */
    private static array $connections = [];

    /** @var int Current active connection index */
    private static int $currentIndex = DatabaseConnectionDefaults::PRIMARY_INDEX;

    /** Scoped default for this process's transaction calls; raw SQL still uses currentIndex. */
    private static ?int $transactionIndex = null;

    /** @var array<int, ?ResultSet> Cached ResultSet instances for each connection */
    private static array $resultSets = [];

    /**
     * SQL template of the last application query sent on each connection.
     *
     * {@see nextResult()} learns about a failing statement from mysqli long after
     * {@see sql()} returned, and the exception it maps would otherwise name the table
     * but not the query the statement lived in. Keep it through parameter preparation
     * and draining, since the driver may still be reading that response.
     *
     * @var array<int, string>
     */
    private static array $lastSql = [];

    /**
     * Transaction stack of each connection, outermost level first.
     *
     * A MySQL transaction belongs to a connection, so the levels are kept by connection index
     * like {@see self::$connections}; the ORM writes into the current connection, which is why
     * an announcement made under an open transaction on the current index is held on it, and
     * why the memory journal of a write is kept there too. One transaction covers the database
     * and this process's memory - the row cache and the runtime - and its MySQL part opens at
     * the first query on the connection, not at the start.
     *
     * @var array<int, list<TransactionLevel>>
     */
    private static array $transactions = [];

    /**
     * Number of the current SQL session of each connection; only grows and is never reset in the process.
     *
     * {@see endSession()} moves it whenever the session ends or is replaced, and an opened level
     * keeps the number it stood on ({@see TransactionLevel::session()}): a level whose number differs
     * from its connection's belongs to a session that is gone.
     *
     * @var array<int, int>
     */
    private static array $sessionNumbers = [];

    /** The sole test harness owns these handles for one case; no other process reads them. */
    private static ?TestRollbackScope $testRollbackScope = null;

    /** Undo may announce mirror facts, but must neither publish reactions nor journal fresh work during cleanup. */
    private static bool $cleaningTestScope = false;

    /** Whether a handler is open: from handlerStart() to handlerEnd() a failed announcement waits for the handler's end */
    private static bool $handlerOpen = false;

    /** @var list<AnnouncementFailedException> Failures of the commits made since the handler opened, in the order of the commits */
    private static array $announcementFailures = [];

    /** @var array<int, true> Connection indices explicitly closed by a caller */
    private static array $closedByHand = [];

    /** @var array<int, true> Connection indices awaiting the first successful application statement after a loss */
    private static array $unreachable = [];

    /** @var array<int, true> Connections with reconnect retries disabled for the current synchronous operation */
    private static array $reconnectWithoutRetry = [];

    /** @var array<int, ConnectionReadBoundary> SQL boundaries held only while a caller is delivering a read */
    private static array $sqlReadBoundaries = [];

    /** How many times in this process a connection that did not reach the server then ran a statement; only grows */
    private static int $returnsAfterLoss = 0;

    /** Receipt installed on the primary link and on any replacement for it. */
    private static ?int $journalReceiptId = null;

    /**
     * @param ?int $index Connection index (defaults to current)
     * @return ?mysqli_result Cached mysqli result or null
     */
    public static function getCurrentResult(?int $index = null): ?mysqli_result
    {
        $index = $index ?? self::$currentIndex;
        return self::$resultSets[$index]?->getMysqliResult();
    }

    /**
     * @param ?int $index Connection index (defaults to current)
     * @return ?ResultSet Cached result set or null
     */
    public static function getCachedResultSet(?int $index = null): ?ResultSet
    {
        $index = $index ?? self::$currentIndex;
        return self::$resultSets[$index] ?? null;
    }

    /**
     * Initialize database connections and schema.
     *
     * This method should be overridden in child classes to:
     * 1. Configure database connections using self::configure()
     * 2. Connect to databases using self::connect()
     * 3. Initialize database schema structure using Schema::initialize()
     *
     * Example implementation:
     * ```php
     * public static function initialize(): void
     * {
     *     self::configure(DatabaseConnectionDefaults::PRIMARY_INDEX, DatabaseConnectionDefaults::HOST, 'user', 'pass', 'db');
     *     self::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
     *     Schema::initialize(DatabaseConnectionDefaults::PRIMARY_INDEX);
     * }
     * ```
     *
     * @throws HilosException Whatever the project's configure, connect and schema build raise
     */
    public static function initialize(): void
    {
        // Empty implementation - should be overridden in child classes
    }

    /**
     * @param int $index Connection index (0 for primary)
     * @param string $host Database host
     * @param string $user Database user
     * @param string $password Database password
     * @param string $database Database name
     * @param int $port Database port
     * @param string $charset Character set with collation
     * @param ?string $socket Unix socket path
     * @param int $reconnectAttempts Reconnect attempt count for sql()
     * @param int $reconnectDelay Delay between reconnects in milliseconds
     * @throws NamedDatabaseException When reconfiguration would replace an application transaction's target or alias
     */
    public static function configure(
        int $index = DatabaseConnectionDefaults::PRIMARY_INDEX,
        string $host = DatabaseConnectionDefaults::HOST,
        string $user = DatabaseConnectionDefaults::USER,
        string $password = DatabaseConnectionDefaults::PASSWORD,
        string $database = '',
        int $port = DatabaseConnectionDefaults::PORT,
        string $charset = DatabaseConnectionDefaults::CHARSET,
        ?string $socket = null,
        int $reconnectAttempts = DatabaseConnectionPolicy::DEFAULT_RECONNECT_ATTEMPTS,
        int $reconnectDelay = DatabaseConnectionPolicy::DEFAULT_RECONNECT_DELAY_MS
    ): void {
        self::assertCanReconfigure($index);
        if (self::$testRollbackScope !== null) {
            self::dropLink($index);
        }
        if ($index === DatabaseConnectionDefaults::PRIMARY_INDEX) {
            self::$databaseBindings = [];
            self::$transactionIndex = null;
            CustomTriggerWriteColumnSource::invalidate();
        }
        self::$configurations[$index] = new DatabaseConnectionConfig(
            $host,
            $user,
            $password,
            $database,
            $port,
            $charset,
            $socket,
            $reconnectAttempts,
            $reconnectDelay,
        );
        self::$connections[$index] = null;
        self::$resultSets[$index] = null;
        self::$lastSql[$index] = '';
        unset(self::$closedByHand[$index]);
        self::endSession($index);
    }

    /**
     * Registers boot-time routing without opening either connection.
     *
     * @param string $name Logical project database identifier
     * @param int $schemaIndex Physical schema configuration index
     * @param ?int $connectionIndex Row connection index, defaulting to the schema index
     * @throws NamedDatabaseException When the name is invalid, reserved or registered, or the indices cannot share an endpoint
     */
    public static function registerDatabase(string $name, int $schemaIndex, ?int $connectionIndex = null): void
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/D', $name) !== 1) {
            throw new NamedDatabaseException("Invalid logical database name '{$name}'");
        }
        if ($name === DatabaseNames::PRIMARY || $name === DatabaseNames::CHANGE_LOG || isset(self::$databaseBindings[$name])) {
            throw new NamedDatabaseException("Logical database '{$name}' is reserved or already registered");
        }
        $binding = new DatabaseBinding($name, $schemaIndex, $connectionIndex ?? $schemaIndex);
        self::validateDatabaseBinding($binding);
        self::$databaseBindings[$name] = $binding;
    }

    /**
     * Primary metadata is available even before configure(); physical access still requires configuration.
     *
     * @param string $name Logical database name
     * @return DatabaseBinding Schema and row connection binding
     * @throws NamedDatabaseException When the name or its current configuration cannot be resolved
     */
    public static function getDatabase(string $name): DatabaseBinding
    {
        if ($name === DatabaseNames::PRIMARY) {
            return new DatabaseBinding($name, DatabaseConnectionDefaults::PRIMARY_INDEX, DatabaseConnectionDefaults::PRIMARY_INDEX);
        }
        if ($name === DatabaseNames::CHANGE_LOG) {
            $binding = new DatabaseBinding($name, ChangeLogDatabase::CONNECTION_INDEX, DatabaseConnectionDefaults::PRIMARY_INDEX);
            self::validateDatabaseBinding($binding);
            try {
                if ($binding->getDatabaseName() !== ChangeLogDatabase::configuredName()) {
                    throw new NamedDatabaseException('The change log schema must use the name derived from the primary database');
                }
            } catch (DatabaseException $failure) {
                throw new NamedDatabaseException($failure->getMessage(), previous: $failure);
            }

            return $binding;
        }
        $binding = self::$databaseBindings[$name]
            ?? throw new NamedDatabaseException("Logical database '{$name}' is not registered");
        self::validateDatabaseBinding($binding);

        return $binding;
    }

    /**
     * Lists the configured connection indices in ascending order.
     *
     * Read-only view over the private configuration map, so a subsystem that must
     * act on every connection (e.g. the backup dump path) can iterate them without
     * reaching into internal state.
     *
     * @return list<int> Configured connection indices, ascending
     */
    public static function getConfiguredIndices(): array
    {
        $indices = array_keys(self::$configurations);
        sort($indices);

        return $indices;
    }

    /**
     * Returns the immutable settings of a configured connection.
     *
     * Companion to {@see getConfiguredIndices()}: the backup dump path needs the
     * host/credentials/database of each connection to spawn mysqldump against it.
     *
     * @param int $index Connection index
     * @return DatabaseConnectionConfig Connection settings at the index
     * @throws DatabaseException When the connection index is not configured
     */
    public static function getConnectionConfig(int $index): DatabaseConnectionConfig
    {
        return self::$configurations[$index]
            ?? throw new DatabaseException("Connection {$index} is not configured");
    }

    /**
     * @param int $index Connection index to activate
     * @throws DatabaseException When connection index is not configured
     */
    public static function useConnection(int $index): void
    {
        if (!isset(self::$configurations[$index])) {
            throw new DatabaseException("Connection {$index} is not configured");
        }
        self::$currentIndex = $index;
    }

    /**
     * @return int Active connection index
     */
    public static function getCurrentIndex(): int
    {
        return self::$currentIndex;
    }

    /**
     * @param int $index Connection index to query, including its ordinary reconnect path
     * @return DatabaseSessionFacts Current server member and session settings
     * @throws DatabaseConnectionException When not connected or reconnect fails
     * @throws DatabaseParamsException When SQL parameter processing fails
     * @throws DatabaseRuntimeException When the query fails or returns no row
     */
    public static function sessionFacts(int $index): DatabaseSessionFacts
    {
        $row = self::sql(DatabaseSql::SESSION_FACTS, index: $index)->firstRow();
        if ($row === null) {
            throw new DatabaseRuntimeException('Session facts query returned no row');
        }

        return new DatabaseSessionFacts(
            member: (string)$row['member'],
            connectionId: (int)$row['connection_id'],
            wsrepSyncWait: (int)$row['wsrep_sync_wait'],
            wsrepDirtyReads: (bool)$row['wsrep_dirty_reads'],
        );
    }

    /**
     * Opens a connection and sets its session time zone to UTC before the handle is published.
     *
     * The time zone is set on every index, including a reconnect. A failed SET closes the
     * fresh handle and is reported as a connection error; that handle is not stored. The
     * published handle starts a new session.
     *
     * A level bound by a confirmed BEGIN or SAVEPOINT or a disputed BEGIN owns the connection
     * until it leaves the stack, including during rollback and while failed. A connect under
     * it is refused before any handle opens. An active test rollback root likewise holds the
     * connection once opened or failed.
     *
     * @param ?int $index Connection index (defaults to current)
     * @param bool $retryOnConnectionError Whether to retry temporary connection errors
     * @param ?int $maxRetries Max attempts (uses config when null)
     * @param ?int $retryDelaySeconds Delay between retries in seconds (uses config when null)
     * @throws DatabaseConnectionException When the connection is unconfigured, held by a transaction, or session setup fails
     * @throws CantConnectToMysqlServerException When retries are exhausted on temporary errors
     */
    public static function connect(
        ?int $index = null,
        bool $retryOnConnectionError = false,
        ?int $maxRetries = null,
        ?int $retryDelaySeconds = null,
    ): void {
        $index = $index ?? self::$currentIndex;
        foreach (self::$transactions[$index] ?? [] as $level) {
            if ($level->testScope === null && $level->isOpened()) {
                throw new DatabaseConnectionException(
                    "Cannot replace connection {$index} while a transaction that reached the server is open on it",
                );
            }
        }
        if (self::$testRollbackScope !== null && (self::$transactions[$index] ?? []) !== []) {
            $root = self::$transactions[$index][0];
            if ($root->isOpened() || $root->isFailed()) {
                throw new DatabaseConnectionException('Cannot replace a connection owned by an active test rollback scope');
            }
        }

        $config = self::$configurations[$index]
            ?? throw new DatabaseConnectionException("Connection {$index} is not configured");
        
        // Determine retry parameters
        $retries = $maxRetries ?? ($retryOnConnectionError
            ? DatabaseConnectionPolicy::CONNECT_RETRY_MAX_ATTEMPTS
            : DatabaseConnectionPolicy::ATTEMPTS_WITHOUT_RECONNECT);
        $delaySeconds = $retryDelaySeconds ?? ($retryOnConnectionError ? DatabaseConnectionPolicy::CONNECT_RETRY_DELAY_SECONDS : 0);
        
        $lastException = null;
        
        for ($attempt = 0; $attempt < $retries; $attempt++) {
            if ($attempt > 0) {
                sleep($delaySeconds);
            }
            
            try {
                mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

                try {
                    // A failed connect is a warning AND an exception, and the warning is the
                    // dangerous half: BaseManager::errorHandler logs it and calls onError(),
                    // which sets shouldExit on a daemon — ending the process that this very
                    // retry loop exists to carry through a blip. Measured: an unresolvable host
                    // raises the handler once per attempt, while a lost link on a live query
                    // raises it not at all.
                    // warning-suppressed: the same failure arrives as mysqli_sql_exception and is mapped right below
                    $mysqli = @mysqli_connect(
                        $config->host,
                        $config->user,
                        $config->password,
                        $config->database,
                        $config->port,
                        $config->socket,
                    );
                } catch (mysqli_sql_exception $e) {
                    self::markUnreachable($index, $e->getCode(), opening: true);
                    $errno = $e->getCode();
                    $error = $e->getMessage();

                    // Retry only for temporary connection errors if retry is enabled
                    if ($retryOnConnectionError && MysqlClientErrorCode::isRetriedOnReconnect($errno) && $attempt < $retries - 1) {
                        $lastException = new CantConnectToMysqlServerException($error, $errno);
                        continue; // Retry
                    }

                    MysqlExceptionMapper::connectionException($errno, $error);
                }

                // Set charset
                try {
                    mysqli_set_charset($mysqli, $config->charset);
                    if ($config->charset === DatabaseConnectionDefaults::CHARSET) {
                        mysqli_query($mysqli, DatabaseConnectionDefaults::setNamesSql());
                    }
                } catch (mysqli_sql_exception $e) {
                    self::markUnreachable($index, $e->getCode(), opening: true);
                    $errno = $e->getCode();
                    $error = $e->getMessage();
                    mysqli_close($mysqli);

                    // Charset errors are not retryable
                    MysqlExceptionMapper::connectionException($errno, $error);
                }

                if ($index === DatabaseConnectionDefaults::PRIMARY_INDEX) {
                    try {
                        mysqli_query($mysqli, self::journalReceiptSql(self::$journalReceiptId));
                    } catch (mysqli_sql_exception $e) {
                        self::markUnreachable($index, $e->getCode(), opening: true);
                        $errno = $e->getCode();
                        $error = $e->getMessage();
                        mysqli_close($mysqli);
                        MysqlExceptionMapper::connectionException($errno, $error);
                    }
                }

                // Every fresh handle, whichever index, before it is published.
                try {
                    mysqli_query($mysqli, DatabaseSql::SESSION_TIME_ZONE_UTC);
                } catch (mysqli_sql_exception $e) {
                    self::markUnreachable($index, $e->getCode(), opening: true);
                    $errno = $e->getCode();
                    $error = $e->getMessage();
                    mysqli_close($mysqli);

                    // Session time zone errors are not retryable
                    MysqlExceptionMapper::connectionException($errno, $error);
                }

                self::$connections[$index] = $mysqli;
                unset(self::$closedByHand[$index]);
                self::endSession($index);
                return; // Success
                
            } catch (CantConnectToMysqlServerException $e) {
                // Retry only if enabled and not last attempt
                if ($retryOnConnectionError && $attempt < $retries - 1) {
                    $lastException = $e;
                    continue;
                }
                throw $e;
            }
        }
        
        // All retries exhausted
        if ($lastException !== null) {
            throw $lastException;
        }
    }

    /**
     * Closes the connection; a transaction the server held on it is left on the stack as failed.
     *
     * The memory its writes changed goes back here, at the moment the rows go. A transaction that
     * sent no query yet holds nothing on the server, loses nothing, and stays as it stood.
     * A connection closed here stays closed: sql() does not reopen it, but connect() does.
     *
     * @param ?int $index Connection index (defaults to current)
     */
    public static function close(?int $index = null): void
    {
        $index = $index ?? self::$currentIndex;
        self::dropLink($index);
        self::$closedByHand[$index] = true;
    }

    /**
     * Drops an open link without marking it closed by its caller, and ends its session.
     *
     * The levels that reached the server on it fail here, and their memory goes back, unless a
     * level is rolling back: its journal plays to the end first, and {@see rollBackLevel()} fails
     * the levels under it afterwards. The next statement may reopen the link only while no
     * transaction that sent its BEGIN on it stands on the stack.
     *
     * @param int $index Connection index
     */
    private static function dropLink(int $index): void
    {
        $mysqli = self::$connections[$index] ?? null;
        if ($mysqli === null) {
            return;
        }
        $resultSet = self::$resultSets[$index] ?? null;
        self::$connections[$index] = null;
        self::$resultSets[$index] = null;
        self::$lastSql[$index] = '';
        self::endSession($index);

        try {
            $result = $resultSet?->getMysqliResult();
            if ($result !== null) {
                mysqli_free_result($result);
            }
        } catch (Throwable $failure) {
            self::logSnapshotCleanupFailure("Could not free the result on connection {$index}: " . $failure->getMessage());
        }
        try {
            mysqli_close($mysqli);
        } catch (Throwable $failure) {
            self::logSnapshotCleanupFailure("Could not close connection {$index}: " . $failure->getMessage());
        }

        // A rolling-back level finishes its own journal before the levels below it fail.
        if (self::rollingBackLevel($index) === null) {
            self::failOpenedLevels($index);
        }
    }

    /**
     * Notes that the SQL session of the connection ended or was replaced.
     *
     * Every level opened before keeps the old number, so none of them is taken for a level
     * of the session that follows.
     *
     * @param int $index Connection index
     */
    private static function endSession(int $index): void
    {
        self::$sessionNumbers[$index] = (self::$sessionNumbers[$index] ?? 0) + 1;
    }

    /**
     * Fails the standing levels that lost their session and restores their memory, innermost first.
     *
     * Nothing fails while the outermost level has not reached the server: no session held it. A
     * level that is rolling back is not among them; it plays its own journal to the end, and its
     * {@see rollBackLevel()} calls this afterwards. A failed level drops what it held and stays on
     * the stack for its caller to close. Cleanup diagnostics preserve the caller's outcome.
     *
     * @param int $index Connection whose link was dropped
     */
    private static function failOpenedLevels(int $index): void
    {
        $levels = self::$transactions[$index] ?? [];
        if ($levels === [] || !$levels[0]->isOpened() || self::rollingBackLevel($index) !== null) {
            return;
        }

        // Keep the caller's top level in place even while journals underneath it run.
        $owner = $levels[array_key_last($levels)];
        $owner->markRollingBack();
        try {
            for ($position = count($levels) - 1; $position >= 0; $position--) {
                $level = $levels[$position];
                if ($level->isFailed()) {
                    continue;
                }
                $level->dropHeld();
                if ($level !== $owner) {
                    $level->markFailed();
                }
                self::restoreMemory($index, $position + 1, $level, snapshotCleanup: true);
            }
        } finally {
            $owner->markFailed();
        }
    }

    /**
     * Opens an empty configured slot unless its caller closed it or its transaction reached MySQL.
     *
     * @param int $index Connection index
     * @param bool $tryReconnect Whether an empty slot may be opened
     * @return mysqli Active connection
     * @throws DatabaseConnectionException When the slot cannot be opened
     */
    private static function openLink(int $index, bool $tryReconnect): mysqli
    {
        if (isset(self::$connections[$index]) && self::$connections[$index] !== null) {
            return self::$connections[$index];
        }

        if (
            !$tryReconnect
            || !isset(self::$configurations[$index])
            || isset(self::$closedByHand[$index])
            || self::rootReachedServer($index)
        ) {
            throw new DatabaseConnectionException("Not connected to database at index {$index}");
        }

        if (isset(self::$reconnectWithoutRetry[$index])) {
            self::connect($index);

            return self::getConnection($index);
        }

        $config = self::$configurations[$index];
        $delayMs = max($config->reconnectDelay, DatabaseConnectionPolicy::RECONNECT_DELAY_MIN_MS);
        $maxAttempts = max(1, min(
            $config->reconnectAttempts,
            (int) ceil(DatabaseConnectionPolicy::RECONNECT_TIMEOUT_MAX_MS / $delayMs),
        ));
        self::connect(
            $index,
            retryOnConnectionError: true,
            maxRetries: $maxAttempts,
            retryDelaySeconds: (int) ceil($delayMs / TimeConstants::MS_PER_SECOND),
        );

        return self::getConnection($index);
    }

    /**
     * @param ?int $index Connection index (defaults to current)
     * @return mysqli Active connection
     * @throws DatabaseConnectionException When not connected at index
     */
    private static function getConnection(?int $index = null): mysqli
    {
        $index = $index ?? self::$currentIndex;

        if (!isset(self::$connections[$index]) || self::$connections[$index] === null) {
            throw new DatabaseConnectionException("Not connected to database at index {$index}");
        }

        return self::$connections[$index];
    }

    /**
     * Notes that a statement or a connect on the connection did not reach the server.
     *
     * Only the codes a reconnect waits out count; any other failure means the server answered.
     * A statement that did not reach the server ends the session it ran on; a failed connect has
     * no session of its own yet. Drop the link under a test rollback scope, an operation that
     * must not retry, a rolling-back opened snapshot, or an opened transaction with catalog
     * history activity.
     *
     * @param int $index Connection index
     * @param int $errno MySQL error code of the failure
     * @param bool $opening Whether the failure came from opening a new session
     */
    private static function markUnreachable(int $index, int $errno, bool $opening = false): void
    {
        if (MysqlClientErrorCode::isRetriedOnReconnect($errno)) {
            self::$unreachable[$index] = true;
            if (!$opening) {
                self::endSession($index);
            }
            $rollingBack = self::rollingBackLevel($index);
            if (
                self::$testRollbackScope !== null
                || isset(self::$reconnectWithoutRetry[$index])
                || ($rollingBack !== null && $rollingBack->repeatableRead && $rollingBack->isOpened())
                || (!$opening && self::hasCatalogHistoryActivity($index))
            ) {
                self::dropLink($index);
            }
        }
    }

    /**
     * Maps a driver failure and lets the connection's delivery observe it before link cleanup.
     * The boundary sees the mapped driver failure even when cleanup preserves a different primary error.
     * Observation here also applies to transaction control, which can run after read admission closes.
     *
     * @param int $index Connection that ran the statement
     * @param Throwable $failure Driver failure from the statement
     * @param string $statement SQL template or transaction control statement
     * @return DatabaseRuntimeException Mapped failure for the caller to report or discard
     */
    private static function mapSqlFailure(int $index, Throwable $failure, string $statement): DatabaseRuntimeException
    {
        $map = static fn (): never => MysqlExceptionMapper::runtimeException(
            self::driverErrorCode($failure),
            $failure->getMessage(),
            $statement,
            $failure,
        );
        $boundary = self::$sqlReadBoundaries[$index] ?? null;
        try {
            $boundary?->observe($map);
            $map();
        } catch (DatabaseRuntimeException $mapped) {
            return $mapped;
        }
    }

    /**
     * Counts a return when the connection had not reached the server before this statement succeeded.
     *
     * @param int $index Connection index
     */
    private static function countReturn(int $index): void
    {
        if (isset(self::$unreachable[$index])) {
            unset(self::$unreachable[$index]);
            self::$returnsAfterLoss++;
        }
    }

    /**
     * @param ?int $index Connection index (defaults to current)
     * @return bool Whether connection is active
     */
    public static function isConnected(?int $index = null): bool
    {
        $index = $index ?? self::$currentIndex;
        return isset(self::$connections[$index]) && self::$connections[$index] !== null;
    }

    /**
     * How many times in this process a connection came back after a loss; only reads, resets nothing.
     *
     * A loss is a statement or a connect that did not reach the server - the codes a reconnect waits
     * out ({@see MysqlClientErrorCode::isRetriedOnReconnect()}). A return is the first statement
     * through sql() that succeeds on that connection afterwards. A timeout, an SQL error, "too many
     * connections" and a close by hand are not a loss: the server answered, or the caller closed it.
     * One count per process, over every connection. The norm it serves:
     * docs/agents/architecture/browser-source-fanout.md, "The Facts That Try A Debt", fact 2.
     *
     * @return int Returns counted since the process started
     */
    public static function returnsAfterLoss(): int
    {
        return self::$returnsAfterLoss;
    }

    /**
     * Disables automatic reconnect retries for the selected links during synchronous work.
     *
     * A statement reports a lost link without replaying. The next statement may open the empty
     * slot with one connection attempt, subject to the usual explicit-close and transaction guards.
     * Explicit connect calls keep their own policy.
     *
     * @template T
     * @param Closure(): T $operation Work that runs with reconnect retries disabled
     * @param int ...$indices Connection indices to which the scope applies
     * @return T Result of the operation
     * @throws Throwable Whatever the operation raises
     */
    public static function withoutReconnectRetries(Closure $operation, int ...$indices): mixed
    {
        $previous = self::$reconnectWithoutRetry;
        self::$reconnectWithoutRetry += array_fill_keys($indices, true);
        try {
            return $operation();
        } finally {
            self::$reconnectWithoutRetry = $previous;
        }
    }

    /**
     * Shares the connection verdict at the SQL entrance. Reads served by the ORM from memory
     * can still complete. A failing statement reaches its caller before any replay.
     *
     * @template T
     * @param int $index Physical connection of the SQL reads
     * @param ConnectionReadBoundary $boundary Shared verdict owned by the delivery
     * @param Closure(): T $read Synchronous delivery work
     * @return T Result of the work
     * @throws Throwable Whatever the work raises
     */
    public static function withSqlReadBoundary(int $index, ConnectionReadBoundary $boundary, Closure $read): mixed
    {
        $previous = self::$sqlReadBoundaries;
        self::$sqlReadBoundaries[$index] = $boundary;
        try {
            return self::withoutReconnectRetries($read, $index);
        } finally {
            self::$sqlReadBoundaries = $previous;
        }
    }

    /**
     * Sets attribution on an existing primary link; reconnects read the active scope themselves.
     * A failed SET discards the link so another operation cannot inherit its old value.
     *
     * @param ?int $id Active receipt, or null to clear it
     * @throws DatabaseConnectionException When the primary link disappears before assignment
     * @throws DatabaseRuntimeException When MySQL refuses the assignment
     */
    public static function setJournalReceiptId(?int $id): void
    {
        $index = DatabaseConnectionDefaults::PRIMARY_INDEX;
        self::$journalReceiptId = $id;
        if (!self::isConnected($index)) {
            return;
        }

        $sql = self::journalReceiptSql($id);
        try {
            $mysqli = self::getConnection($index);
            while (mysqli_next_result($mysqli)) {
                mysqli_store_result($mysqli);
            }
            mysqli_query($mysqli, $sql);
        } catch (mysqli_sql_exception $e) {
            self::markUnreachable($index, $e->getCode());
            self::dropLink($index);
            MysqlExceptionMapper::runtimeException($e->getCode(), $e->getMessage(), $sql);
        }
    }

    /**
     * @param ?int $id Active receipt
     * @return string Assignment using only an integer or NULL
     */
    private static function journalReceiptSql(?int $id): string
    {
        return 'SET @hilos_receipt = ' . ($id === null ? 'NULL' : (string) $id);
    }

    /**
     * Test-scope SQL admission refuses with {@see TestRollbackSqlRefusedException}.
     *
     * @param string $sql SQL with ? placeholders
     * @param array|SqlParamCollection|null $params Bound parameters
     * @param bool $tryReconnect Whether to reconnect on connection loss; never inside a transaction, whose loss ends it
     * @param ?int $index Connection index, defaulting to current even inside a named transaction
     * @return ResultSetCollection First result set collection
     * @throws DatabaseConnectionException When not connected or reconnect fails
     * @throws DatabaseParamsException When parameters are invalid or placeholder count mismatches
     * @throws DatabaseRuntimeException When execution fails or the transaction state refuses SQL
     */
    public static function sql(
        string $sql,
        array|SqlParamCollection|null $params = null,
        bool $tryReconnect = true,
        ?int $index = null,
    ): ResultSetCollection {
        $index ??= self::$currentIndex;

        return self::observeSqlRead($index, static fn (): ResultSetCollection => self::executeSql($sql, $params, $tryReconnect, $index));
    }

    /**
     * @template T
     * @param int $index Physical connection the read would use
     * @param Closure(): T $read Driver work admitted by the delivery
     * @return T Result of the admitted read
     * @throws DatabaseException When admission or the database read fails
     */
    private static function observeSqlRead(int $index, Closure $read): mixed
    {
        $boundary = self::$sqlReadBoundaries[$index] ?? null;
        if ($boundary === null) {
            return $read();
        }

        $boundary->assertAvailable();

        return $boundary->observe($read);
    }

    /**
     * @param string $sql SQL with ? placeholders
     * @param array|SqlParamCollection|null $params Bound parameters
     * @param bool $tryReconnect Whether to reconnect on connection loss
     * @param int $index Physical connection of the statement
     * @return ResultSetCollection First result set collection
     * @throws DatabaseConnectionException When not connected or reconnect fails
     * @throws DatabaseParamsException When parameters are invalid or placeholder count mismatches
     * @throws DatabaseRuntimeException When execution fails or the transaction state refuses SQL
     */
    private static function executeSql(string $sql, array|SqlParamCollection|null $params, bool $tryReconnect, int $index): ResultSetCollection
    {
        if (self::$testRollbackScope !== null) {
            if (self::$cleaningTestScope) {
                throw new TestRollbackSqlRefusedException('SQL is refused while a test rollback scope is closing');
            }
            self::ensureTestRoot($index);
            if (self::$transactions[$index][0]->isFailed()) {
                throw new TestRollbackSqlRefusedException('SQL is refused on a failed test rollback scope');
            }
        }
        if (isset(self::$closedByHand[$index]) && !self::isConnected($index)) {
            throw new DatabaseConnectionException("Not connected to database at index {$index}");
        }
        // A physical rollback can end the root while leaving the same session connected.
        if (
            (self::rootReachedServer($index) && self::$transactions[$index][0]->isFailed())
            || (self::transactionSessionChanged($index) && (!self::isConnected($index) || self::hasCatalogHistoryActivity($index)))
        ) {
            throw new DatabaseRuntimeException('SQL is refused until the failed transaction is closed.');
        }
        if (self::rollingBackLevel($index) === null && self::topTransactionLevel($index)?->isRollbackOnly()) {
            throw new DatabaseRuntimeException('SQL is refused until the catalog history transaction rolls back.');
        }
        $mysqli = self::openLink($index, $tryReconnect);
        $config = self::$configurations[$index];
        $tryReconnect = $tryReconnect && !isset(self::$reconnectWithoutRetry[$index]);

        // Clear cached ResultSet before new query (new query = new result set)
        self::$resultSets[$index] = null;

        // Convert array to SqlParamCollection
        if (is_array($params)) {
            $params = SqlParamCollection::fromArray($params);
        }

        // Parse SQL with parameters
        $parsedSql = self::parseSqlWithParams($sql, $params, $mysqli);

        // A deferred SQL error belongs to the previous query. Session loss prevents the new send.
        try {
            self::discardPendingResults($mysqli);
        } catch (mysqli_sql_exception | ErrorException $e) {
            $errno = self::driverErrorCode($e);
            $previousSql = self::$lastSql[$index];
            if (MysqlClientErrorCode::isConnectionLost($errno)) {
                $failure = self::mapSqlFailure($index, $e, $previousSql);
                $canReconnect = $tryReconnect && !self::rootReachedServer($index);
                self::observeStatementFailure($index, $errno);
                if (!$canReconnect) {
                    throw $failure;
                }
                self::dropLink($index);
                $mysqli = self::openLink($index, $tryReconnect);
                $parsedSql = self::parseSqlWithParams($sql, $params, $mysqli);
            } else {
                self::observeStatementFailure($index, $errno);
                if (
                    self::isAmbiguousDriverError($errno)
                    || (self::rootReachedServer($index) && (!self::isConnected($index) || self::$transactions[$index][0]->isFailed()))
                ) {
                    throw self::mapSqlFailure($index, $e, $previousSql);
                }
            }
        }

        // The first query of a transaction opens its MySQL part: BEGIN, then the savepoints of
        // the nested levels started since, in order. Sent after the drain, which a BEGIN on a
        // link with results still pending would be refused for.
        if (self::$testRollbackScope !== null) {
            self::checkTestSqlMode($index, $mysqli, $parsedSql);
        }
        self::openPendingLevels($index, $mysqli);

        $attempts = 0;
        $maxAttempts = $tryReconnect ? $config->reconnectAttempts : DatabaseConnectionPolicy::ATTEMPTS_WITHOUT_RECONNECT;
        $resent = false;

        // A reconnect inside a transaction would lose it without a word: the statements after
        // it would autocommit, and the commit would then release announcements about rows the
        // broken transaction never wrote. A lost connection ends the transaction instead. Before
        // its BEGIN the server holds no transaction to lose, and a reconnect is as safe as ever.
        if (self::rootReachedServer($index)) {
            $tryReconnect = false;
            $maxAttempts = DatabaseConnectionPolicy::ATTEMPTS_WITHOUT_RECONNECT;
        }

        while ($attempts < $maxAttempts) {
            $attempts++;

            if ($resent && !DatabaseSql::onlyReads($sql)) {
                $queryPreview = strlen($sql) > DatabaseException::QUERY_PREVIEW_MAX_LENGTH
                    ? substr($sql, 0, DatabaseException::QUERY_PREVIEW_MAX_LENGTH) . '...'
                    : $sql;
                Logger::warning(
                    "A write was sent again after its database connection was lost (connection {$index}); "
                    . 'if the first send reached the database, it now stands twice: ' . $queryPreview
                );
            }
            $resent = false;

            // Execute multi-query
            self::$lastSql[$index] = $sql;
            try {
                if (!mysqli_multi_query($mysqli, $parsedSql)) {
                    throw self::driverFailure($mysqli);
                }
            } catch (mysqli_sql_exception | ErrorException $e) {
                $failure = self::mapSqlFailure($index, $e, $sql);
                $errno = self::driverErrorCode($e);
                self::observeStatementFailure($index, $errno);

                // Check if we should try to reconnect
                if ($tryReconnect && MysqlClientErrorCode::isConnectionLost($errno) && $attempts < $maxAttempts) {
                    // Use minimum delay (at least 1 second) to prevent rapid retry attempts
                    $delayMs = max($config->reconnectDelay, DatabaseConnectionPolicy::RECONNECT_DELAY_MIN_MS);
                    self::dropLink($index);
                    while ($attempts < $maxAttempts) {
                        $totalTimeMs = $attempts * $delayMs;
                        if ($totalTimeMs >= DatabaseConnectionPolicy::RECONNECT_TIMEOUT_MAX_MS) {
                            throw $failure;
                        }

                        // Each failed connect consumes one of this statement's attempts.
                        $delaySeconds = (int)ceil($delayMs / TimeConstants::MS_PER_SECOND);
                        sleep($delaySeconds);

                        try {
                            self::connect($index);
                            $mysqli = self::getConnection($index);
                            $parsedSql = self::parseSqlWithParams($sql, $params, $mysqli);
                            $resent = true;
                            continue 2; // Retry query on the one new connection
                        } catch (DatabaseConnectionException $connectError) {
                            if (!MysqlClientErrorCode::isRetriedOnReconnect($connectError->getCode())) {
                                throw $connectError;
                            }
                            $attempts++;
                        }
                    }
                }

                throw $failure;
            }

            break; // Success
        }

        // Store first result set immediately after multi_query
        // (or null if no result set, e.g. for INSERT/UPDATE/DELETE).
        // Buffering is where the server reports what it could not report earlier — a statement
        // that ran into max_statement_time, a link that died mid-transfer — so the failure is
        // mapped here exactly as the one from multi_query itself.
        try {
            $mysqliResult = self::storeResult($mysqli);
        } catch (mysqli_sql_exception | ErrorException $e) {
            $failure = self::mapSqlFailure($index, $e, $sql);
            self::observeStatementFailure($index, self::driverErrorCode($e));
            throw $failure;
        }
        self::countReturn($index);

        // Create/cache ResultSet for this result (reuse same instance to preserve pointer position)
        if ($mysqliResult !== null) {
            // Create new ResultSet only if not cached or if result changed
            // Check if result changed by comparing object identity
            $currentResultSet = self::$resultSets[$index] ?? null;
            if ($currentResultSet === null || $currentResultSet->getMysqliResult() !== $mysqliResult) {
                // Reset pointer for new result set (first time)
                self::$resultSets[$index] = ResultSet::fromMysqliResult($mysqliResult, true);
            }
            // Otherwise reuse existing ResultSet (preserve pointer position)
        } else {
            self::$resultSets[$index] = null;
        }

        // Create ResultSetCollection with only first result set
        // Remaining result sets will be collected on-demand via nextResult()
        $collection = ResultSetCollection::empty($index);

        // Add cached ResultSet (reuse same instance to preserve pointer position)
        if (self::$resultSets[$index] !== null) {
            $collection->add(self::$resultSets[$index]);
        }

        return $collection;
    }

    /**
     * @param string $sql SQL query
     * @param array|SqlParamCollection|null $params Bound parameters
     * @param int $timeout Max execution time in seconds
     * @param bool $tryReconnect Whether to reconnect on connection loss
     * @param ?int $index Connection index, defaulting to current even inside a named transaction
     * @throws DatabaseConnectionException When not connected or reconnect fails
     * @throws DatabaseParamsException When parameters are invalid or placeholder count mismatches
     * @throws DatabaseRuntimeException When query execution fails or times out
     */
    public static function sqlRun(
        string $sql,
        array|SqlParamCollection|null $params = null,
        int $timeout = DatabaseConnectionPolicy::DEFAULT_SQL_RUN_TIMEOUT_SECONDS,
        bool $tryReconnect = true,
        ?int $index = null,
    ): void {
        $index ??= self::$currentIndex;
        $mysqli = self::openLink($index, $tryReconnect);

        // Set max execution time. A connection that already died is not this method's
        // business: the failure is left to sql() below, which reconnects and reports it
        // as a typed exception, exactly as it did while the warning was suppressed here.
        $oldTimeout = false;
        try {
            $oldTimeout = mysqli_query($mysqli, DatabaseSql::SESSION_MAX_STATEMENT_TIME_GET);
            mysqli_query($mysqli, sprintf(DatabaseSql::SESSION_MAX_STATEMENT_TIME_SET, $timeout * TimeConstants::MS_PER_SECOND));
        } catch (mysqli_sql_exception) {
            // Timeout stays whatever the session had
        }

        try {
            self::sql($sql, $params, $tryReconnect, $index);
        } finally {
            // Restore old timeout, but only while the link is still the one it was read from:
            // sql() may have reconnected, and then $mysqli is the handle close() destroyed,
            // while the session that replaced it starts from the server default anyway.
            if ($oldTimeout !== false && (self::$connections[$index] ?? null) === $mysqli) {
                $row = mysqli_fetch_row($oldTimeout);
                if ($row !== null) {
                    try {
                        mysqli_query($mysqli, sprintf(DatabaseSql::SESSION_MAX_STATEMENT_TIME_SET, $row[0]));
                    } catch (mysqli_sql_exception) {
                        // Thrown from finally, this would overwrite the real error of the query
                    }
                }
            }
        }
    }

    /**
     * @param ?int $index Connection index, defaulting to current
     * @return bool Whether another result set was loaded
     * @throws DatabaseConnectionException When not connected
     * @throws DatabaseRuntimeException When the next statement of the multi-query failed
     */
    public static function nextResult(?int $index = null): bool
    {
        $index ??= self::$currentIndex;

        return self::observeSqlRead($index, static fn (): bool => self::loadNextResult($index));
    }

    /**
     * @param int $index Physical connection of the active response
     * @return bool Whether another result set was loaded
     * @throws DatabaseConnectionException When not connected
     * @throws DatabaseRuntimeException When the next statement of the multi-query failed
     */
    private static function loadNextResult(int $index): bool
    {
        $mysqli = self::getConnection($index);

        // Move to next result set. false now means only "there are no more results": a
        // statement that failed arrives as an exception and is mapped, where before it
        // was indistinguishable from the end of the multi-query and disappeared. Buffering
        // the rows is part of the same step — the server reports a timed-out or interrupted
        // statement there, not when the statement header arrives.
        try {
            $advanced = self::advanceResult($mysqli);
            $result = $advanced ? self::storeResult($mysqli) : null;
        } catch (mysqli_sql_exception | ErrorException $e) {
            $failure = self::mapSqlFailure($index, $e, self::$lastSql[$index]);
            self::$resultSets[$index] = null;
            self::observeStatementFailure($index, self::driverErrorCode($e));
            throw $failure;
        }

        self::$resultSets[$index] = $result !== null ? ResultSet::fromMysqliResult($result) : null;

        return $advanced;
    }

    /**
     * Loads all rows from the current result set into memory.
     *
     * @return list<array<string, mixed>> Result rows in order
     */
    public static function rows(): array
    {
        $resultSetCollection = ResultSetCollection::fromDatabase();
        $firstResultSet = $resultSetCollection->first();

        if ($firstResultSet === null) {
            return [];
        }

        return $firstResultSet->rows();
    }

    /**
     * Fetches the next row from the current result set.
     *
     * @return ?array<string, mixed> Next row or null when exhausted
     */
    public static function row(): ?array
    {
        $resultSetCollection = ResultSetCollection::fromDatabase();
        $firstResultSet = $resultSetCollection->first();

        if ($firstResultSet === null) {
            return null;
        }

        return $firstResultSet->row();
    }

    /**
     * @param string $fieldName Column name
     * @return mixed Column value or null when row or field is missing
     */
    public static function field(string $fieldName): mixed
    {
        $row = self::row();
        return $row[$fieldName] ?? null;
    }

    /**
     * @return int Row count in current result set
     */
    public static function count(): int
    {
        $resultSetCollection = ResultSetCollection::fromDatabase();
        $firstResultSet = $resultSetCollection->first();

        if ($firstResultSet === null) {
            return 0;
        }

        return $firstResultSet->count();
    }

    /**
     * @param ?int $index Connection index, defaulting to current
     * @return int Affected row count from last query
     * @throws DatabaseConnectionException When not connected
     */
    public static function affectedRows(?int $index = null): int
    {
        $mysqli = self::getConnection($index);
        return mysqli_affected_rows($mysqli);
    }

    /**
     * @param ?int $index Connection index, defaulting to current
     * @return int Last insert ID or 0
     * @throws DatabaseConnectionException When not connected
     */
    public static function lastInsertId(?int $index = null): int
    {
        $mysqli = self::getConnection($index);
        return mysqli_insert_id($mysqli);
    }

    /**
     * Runs one ordinary application transaction without changing the raw SQL connection default.
     *
     * @param string $database Logical database name
     * @param Closure $operation Work whose result is returned after commit
     * @return mixed Callback result
     * @throws NamedDatabaseException When the logical database cannot be resolved
     * @throws NestedTransactionRefusedException When the target already has an application transaction
     * @throws TransactionNotOpenException When the callback closed or replaced its level, or that level failed
     * @throws DatabaseConnectionException When the commit cannot reach its connection
     * @throws CatalogHistoryCommitUnknownException When the physical commit of history writes has no definitive reply
     * @throws DatabaseRuntimeException When the commit fails
     * @throws AnnouncementFailedException When a released announcement fails outside a handler
     * @throws Throwable Whatever the callback raises, preserved through cleanup
     */
    public static function transaction(string $database, Closure $operation): mixed
    {
        return self::runTransaction($database, $operation, repeatableRead: false);
    }

    /**
     * Runs related nonlocking reads in one repeatable-read snapshot of a named database.
     * The isolation applies to this transaction alone. A synthetic rollback root
     * already has the required isolation so its application savepoint can share it.
     *
     * @template TResult
     * @param string $database Logical database name
     * @param Closure(): TResult $read Reads on the named row connection
     * @param ?Closure(Closure(): void): void $finish Synchronous executor for the commit or rollback boundary
     * @return TResult Callback result
     * @throws NamedDatabaseException When the logical database cannot be resolved
     * @throws NestedTransactionRefusedException When the target already has an application transaction
     * @throws TransactionNotOpenException When the callback closed or replaced its level, or that level failed
     * @throws DatabaseConnectionException When a read or the commit cannot reach the connection
     * @throws DatabaseRuntimeException When the snapshot cannot open, a read fails, or the commit fails
     * @throws AnnouncementFailedException When a released announcement fails outside a handler
     * @throws Throwable A read or commit failure, or a finalizer failure when the commit work did not fail
     */
    public static function readSnapshot(string $database, Closure $read, ?Closure $finish = null): mixed
    {
        return self::runTransaction($database, $read, repeatableRead: true, finish: $finish);
    }

    /**
     * Inspects the named row connection for a usable application level.
     *
     * Reuse can open a lazy transaction. Admission ends with the session the outermost level's
     * BEGIN went to, once the level's session number is no longer its connection's.
     * Nothing is admitted while a level of the connection is rolling back, whatever its kind and
     * whether it reached the server: a rollback step enters no level, neither its own nor the one
     * under it.
     *
     * @internal For reads that need to see the caller's uncommitted writes.
     * @param string $database Logical database name
     * @return bool Whether a read may inherit the application transaction's isolation
     * @throws NamedDatabaseException When the logical database cannot be resolved
     */
    public static function canReadInApplicationTransaction(string $database): bool
    {
        $index = self::getDatabase($database)->connectionIndex;
        $level = self::topTransactionLevel($index);
        return $level !== null
            && self::rollingBackLevel($index) === null
            && $level->testScope === null
            && !$level->isFailed()
            && !self::$cleaningTestScope
            && !self::transactionSessionChanged($index);
    }

    /**
     * @param string $database Logical database name
     * @param Closure $operation Work whose result is returned after commit
     * @param bool $repeatableRead Whether the transaction needs a stable snapshot
     * @param ?Closure(Closure(): void): void $finish Synchronous executor for the commit or rollback boundary
     * @return mixed Callback result
     * @throws NamedDatabaseException When the logical database cannot be resolved
     * @throws NestedTransactionRefusedException When the target already has an application transaction
     * @throws TransactionNotOpenException When the callback closed or replaced its level, or that level failed
     * @throws DatabaseConnectionException When the commit cannot reach its connection
     * @throws CatalogHistoryCommitUnknownException When the physical commit of history writes has no definitive reply
     * @throws DatabaseRuntimeException When the commit fails
     * @throws AnnouncementFailedException When a released announcement fails outside a handler
     * @throws Throwable A work failure preserved through cleanup, or a finalizer failure when its work did not fail
     */
    private static function runTransaction(string $database, Closure $operation, bool $repeatableRead, ?Closure $finish = null): mixed
    {
        $index = self::getDatabase($database)->connectionIndex;
        $previousIndex = self::$transactionIndex;
        $level = null;
        self::$transactionIndex = $index;
        try {
            self::startTransaction($index, $repeatableRead);
            $level = self::$transactions[$index][array_key_last(self::$transactions[$index])];
            $value = $operation();
            if (self::topTransactionLevel($index) !== $level) {
                throw TransactionNotOpenException::forEmptyStack($index);
            }
            if ($finish === null) {
                self::transactionCommit($index);
            } else {
                // Keep the work's outcome even if the finalizer throws during its own cleanup.
                $commitFailure = null;
                try {
                    $finish(static function () use ($index, &$commitFailure): void {
                        try {
                            self::transactionCommit($index);
                        } catch (Throwable $failure) {
                            $commitFailure ??= $failure;
                            throw $failure;
                        }
                    });
                } catch (Throwable $finalizerFailure) {
                    $commitFailure ??= $finalizerFailure;
                }
                if ($commitFailure !== null) {
                    throw $commitFailure;
                }
                if (self::topTransactionLevel($index) === $level) {
                    throw new DatabaseException('Snapshot finalizer did not run the commit');
                }
            }

            return $value;
        } catch (Throwable $failure) {
            if ($level !== null && self::topTransactionLevel($index) === $level) {
                if ($repeatableRead) {
                    self::rollBackSnapshot($index, $level, $finish);
                } else {
                    self::transactionRollbackSilent($index);
                }
            }
            throw $failure;
        } finally {
            self::$transactionIndex = $previousIndex;
        }
    }

    /**
     * Closes the snapshot's own level while the caller holds its primary failure.
     * A finalizer that does not do the work leaves it to the direct rollback.
     *
     * @param int $index Connection owning the snapshot
     * @param TransactionLevel $level Level the snapshot started
     * @param ?Closure(Closure(): void): void $finish Synchronous executor for the rollback boundary
     */
    private static function rollBackSnapshot(int $index, TransactionLevel $level, ?Closure $finish): void
    {
        $rollback = static function () use ($index, $level): void {
            if (self::topTransactionLevel($index) !== $level) {
                return;
            }
            try {
                self::transactionRollback($index);
            } catch (Throwable $failure) {
                self::logSnapshotCleanupFailure('A silent transaction rollback failed: ' . $failure->getMessage());
            }
        };
        if ($finish !== null) {
            try {
                $finish($rollback);
            } catch (Throwable $failure) {
                self::logSnapshotCleanupFailure('Cannot execute snapshot rollback: ' . $failure->getMessage());
            }
        }
        $rollback();
    }

    /**
     * @param int $index Physical connection
     * @return ?TransactionLevel Innermost standing level, including a failed level still awaiting cleanup
     */
    private static function topTransactionLevel(int $index): ?TransactionLevel
    {
        $levels = self::standingLevels($index);
        $last = array_key_last($levels);
        return $last === null ? null : $levels[$last];
    }

    /**
     * The stack of a connection as its readers see it: without the level that is rolling back.
     *
     * That level stays on the stack to keep the connection until its journal and its SQL are
     * finished, but nothing new belongs to it. What a rollback step announces, remembers or
     * prepares goes to the level under it, or happens at once when there is none.
     *
     * @param int $index Physical connection
     * @return list<TransactionLevel> Levels that still stand, outermost first
     */
    private static function standingLevels(int $index): array
    {
        $levels = self::$transactions[$index] ?? [];
        if (self::rollingBackLevel($index) !== null) {
            array_pop($levels);
        }

        return $levels;
    }

    /**
     * @param int $index Physical connection
     * @return ?TransactionLevel Level whose rollback is running, always the innermost one, or null when none is
     */
    private static function rollingBackLevel(int $index): ?TransactionLevel
    {
        $levels = self::$transactions[$index] ?? [];
        $last = array_key_last($levels);
        return $last !== null && $levels[$last]->isRollingBack() ? $levels[$last] : null;
    }

    /**
     * @param int $index Physical connection
     * @return bool Whether the outermost level is bound to the session of a confirmed or disputed BEGIN
     */
    private static function rootReachedServer(int $index): bool
    {
        $levels = self::$transactions[$index] ?? [];
        return $levels !== [] && $levels[0]->isOpened();
    }

    /** @param int $index Physical connection whose opened root may have lost its session */
    private static function transactionSessionChanged(int $index): bool
    {
        return self::rootReachedServer($index)
            && self::$transactions[$index][0]->session() !== self::$sessionNumbers[$index];
    }

    /**
     * @param int $index Physical connection
     * @return bool Whether any level on the connection carries catalog history activity
     */
    private static function hasCatalogHistoryActivity(int $index): bool
    {
        foreach (self::$transactions[$index] ?? [] as $level) {
            if ($level->catalogWrites() !== [] || $level->isWritingCatalog() || $level->isRollbackOnly()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @internal Only the history ORM tags facts, on its own physical connection.
     * @param string $key Collection of the fact
     * @param ?int $index Row connection, defaulting to the current transaction scope
     * @return ?CatalogHistoryCapture Current operation for this history collection, if any
     */
    public static function catalogCapture(string $key, ?int $index): ?CatalogHistoryCapture
    {
        return $key === HilosDbContext::i18nCatalogUpdates
            ? self::topTransactionLevel($index ?? self::$transactionIndex ?? self::$currentIndex)?->catalogCapture
            : null;
    }

    /**
     * @internal The evidence read cannot borrow the connection of any transaction level, including undo.
     * @param int $index Primary connection of the evidence collection
     * @throws DatabaseException When the connection cannot give a fresh read
     */
    public static function assertCanReadCatalogWitnesses(int $index): void
    {
        if (!self::canReadCatalogWitnesses($index)) {
            throw new DatabaseException('A catalog commit requires a fresh primary read.');
        }
    }

    /**
     * @internal Check the transaction boundary for a fresh catalog read.
     * @param int $index Physical connection of the read
     * @return bool Whether the connection has no transaction level and no test rollback scope is active
     */
    public static function canReadCatalogWitnesses(int $index): bool
    {
        return self::$testRollbackScope === null && empty(self::$transactions[$index]);
    }

    /**
     * @internal Holder checks belong outside application levels. A synthetic root can see
     * its own test rows, whose values never certify the outcome of a physical commit.
     *
     * @param int $index Primary connection of the holder collection
     * @throws DatabaseException When an application transaction or a failed test root holds the connection
     */
    public static function assertCanReadCatalogHolder(int $index): void
    {
        $level = self::topTransactionLevel($index);
        if ($level !== null && ($level->testScope === null || $level->isFailed() || $level->isRollingBack())) {
            throw new DatabaseException('A catalog holder requires a fresh primary read.');
        }
    }

    /**
     * Refuses an ORM write before SQL when another connection owns an application transaction.
     * Synthetic test roots are neutral; lazy and failed application levels still count.
     *
     * @param int $index Target row connection
     * @throws CrossConnectionWriteException When any foreign application level remains open
     */
    public static function assertCanWrite(int $index): void
    {
        foreach (array_keys(self::$transactions) as $foreignIndex) {
            if ($foreignIndex === $index) {
                continue;
            }
            foreach (self::standingLevels($foreignIndex) as $level) {
                if ($level->testScope === null) {
                    throw new CrossConnectionWriteException(
                        "Cannot write on connection {$index} while an application transaction remains open on connection {$foreignIndex}",
                    );
                }
            }
        }
    }

    /**
     * Opens the transaction of the selected connection.
     *
     * One transaction covers the database and this process's memory: a rollback takes back the
     * rows and puts the row cache and the runtime back as they were. No SQL is sent here and no
     * connection is needed - the first query on the connection sends BEGIN - so work that
     * touches only the runtime never opens the MySQL part at all. A failing BEGIN reaches the
     * caller of that first query.
     *
     * Never nests: a start while a transaction is open on the connection is refused, and the open
     * transaction is left for its own caller to roll back. A nested level opens only when every
     * level of the chain was started with {@see self::transactionStartNestable()}, which the
     * framework itself never calls. Inside a test rollback scope, the synthetic root is neutral:
     * the first application start is a savepoint, and a second plain application start still refuses.
     *
     * A start from a rollback step is refused too, of any kind: the level being rolled back
     * owns the connection until its rollback ends, and a BEGIN sent under it would commit the rows
     * the rollback is taking back.
     *
     * @param ?int $index Connection index, defaulting to the named scope or current connection
     * @throws NestedTransactionRefusedException When an application transaction is open or rolling back, or test cleanup is running
     */
    public static function transactionStart(?int $index = null): void
    {
        self::startTransaction($index ?? self::$transactionIndex ?? self::$currentIndex, repeatableRead: false);
    }

    /**
     * @param int $index Connection selected by the caller
     * @param bool $repeatableRead Whether a new SQL transaction needs a stable snapshot
     * @throws NestedTransactionRefusedException When an application level is open or rolling back, or test cleanup is running
     */
    private static function startTransaction(int $index, bool $repeatableRead): void
    {
        self::assertCanStartTransaction($index);
        self::ensureTestRoot($index);
        $depth = count(self::$transactions[$index] ?? []);
        if ($depth > 0 && ($depth !== 1 || self::$transactions[$index][0]->testScope === null
            || self::$transactions[$index][0]->isFailed())) {
            throw self::$transactions[$index][$depth - 1]->isFailed()
                ? NestedTransactionRefusedException::forFailedLevel($index, $depth)
                : NestedTransactionRefusedException::forStart($index, $depth, null);
        }

        self::$transactions[$index][] = new TransactionLevel(
            nestable: false,
            savepoint: $depth === 0 ? null : TransactionLevel::SAVEPOINT_PREFIX . ($depth + 1),
            parent: self::$transactions[$index][$depth - 1] ?? null,
            repeatableRead: $repeatableRead,
        );
    }

    /**
     * Opens a transaction that allows another one to start inside it.
     *
     * With nothing open it is the transaction itself, marked nestable. Inside an open chain whose
     * every level is marked, it is a savepoint named by its depth: its commit releases the
     * savepoint and hands its held announcements and its memory journal to the level under it,
     * its rollback undoes its own writes and its own memory alone. One level without the mark
     * refuses the start, as the plain start does. Like the plain start it sends no SQL: the
     * first query on the connection opens BEGIN and the savepoints in order. A synthetic test root
     * is neutral; every application level still needs the mark.
     *
     * Project code may call this; the framework never does, and the NESTABLE-TRANSACTION guard
     * keeps it so - a framework method joins the caller's transaction instead.
     *
     * @param ?int $index Connection index, defaulting to the named scope or current connection
     * @throws NestedTransactionRefusedException When a level of the chain lacks the mark, failed or is rolling back, or test cleanup is running
     */
    public static function transactionStartNestable(?int $index = null): void
    {
        $index ??= self::$transactionIndex ?? self::$currentIndex;
        self::assertCanStartTransaction($index);
        self::ensureTestRoot($index);
        $levels = self::$transactions[$index] ?? [];
        $depth = count($levels);
        if ($depth === 0) {
            self::$transactions[$index] = [new TransactionLevel(nestable: true, savepoint: null)];

            return;
        }

        foreach ($levels as $position => $level) {
            if ($level->isFailed()) {
                throw NestedTransactionRefusedException::forFailedLevel($index, $position + 1);
            }
            if (!$level->nestable && $level->testScope === null) {
                throw NestedTransactionRefusedException::forStart($index, $depth, $position + 1);
            }
        }

        self::$transactions[$index][] = new TransactionLevel(
            nestable: true,
            savepoint: TransactionLevel::SAVEPOINT_PREFIX . ($depth + 1),
            parent: $levels[$depth - 1],
        );
    }

    /**
     * @param int $index Connection selected by the caller
     * @throws NestedTransactionRefusedException When a rollback already owns the boundary
     */
    private static function assertCanStartTransaction(int $index): void
    {
        if (self::$cleaningTestScope) {
            throw new NestedTransactionRefusedException('Cannot start a transaction while a test rollback scope is closing');
        }
        if (self::rollingBackLevel($index) !== null) {
            throw NestedTransactionRefusedException::forRollingBackLevel($index, count(self::$transactions[$index]));
        }
        $level = self::topTransactionLevel($index);
        if ($level?->isWritingCatalog() || $level?->isRollbackOnly()) {
            $level->requireRollback();
            throw new NestedTransactionRefusedException('A catalog history write prevents opening a nested level.');
        }
    }

    /**
     * Commits the innermost open level of the selected connection.
     *
     * A nested level releases its savepoint and hands the announcements it held and its memory
     * journal to the level under it; the outermost level commits, throws its journal away - the
     * memory stays as the writes left it - and then releases every announcement the transaction
     * held, in the order the writes were made. A failed announcement does not undo the commit:
     * the commit returns, and the failure waits for the end of the handler
     * ({@see self::handlerEnd()}), or is raised here when no handler is open. A level that never
     * reached the server commits without SQL. A commit that fails rolls its own level back, puts
     * its memory back, drops what the level held and leaves the level standing as failed for the
     * caller's rollback to close - taken off here, that rollback would reach the parent level.
     * A failed history pair requires a real rollback. A lost physical commit reply detaches
     * the history group with its original facts before undo and closes the failed root here.
     * Its caller can then check the outcome on a new session.
     * A synthetic test root is never committed here: only an application level may commit. A
     * rollback step cannot commit the level it rolls back: the level is still the innermost one,
     * and the commit is refused rather than handed to the level under it.
     *
     * @param ?int $index Connection index, defaulting to the named scope or current connection
     * @throws TransactionNotOpenException When no application transaction is open, or its innermost level already failed or is rolling back
     * @throws DatabaseConnectionException When not connected
     * @throws CatalogHistoryCommitUnknownException When history writes need a fresh check after a lost commit reply
     * @throws DatabaseRuntimeException When the commit or the savepoint release fails
     * @throws AnnouncementFailedException When an announcement the commit released failed and no handler is open to hold the failure
     */
    public static function transactionCommit(?int $index = null): void
    {
        $index ??= self::$transactionIndex ?? self::$currentIndex;
        $depth = count(self::$transactions[$index] ?? []);
        if ($depth === 0 || self::$transactions[$index][$depth - 1]->testScope !== null) {
            throw TransactionNotOpenException::forEmptyStack($index);
        }
        $level = self::$transactions[$index][$depth - 1];
        if ($level->isWritingCatalog()) {
            $level->requireRollback();
            throw new TransactionNotOpenException('Cannot commit an unfinished catalog history write.');
        }
        if ($level->isRollingBack()) {
            throw TransactionNotOpenException::forRollingBackLevel($index, $depth);
        }
        if (
            self::transactionSessionChanged($index)
            && (!self::isConnected($index) || self::hasCatalogHistoryActivity($index))
        ) {
            self::failOpenedLevels($index);
        }
        if ($level->isFailed()) {
            // The caller's rollback must close this level, never the level beneath it.
            throw TransactionNotOpenException::forFailedLevel($index, $depth);
        }
        if ($level->isRollbackOnly()) {
            self::transactionRollbackSilent($index);
            throw new TransactionNotOpenException('A catalog history failure required rollback of the transaction.');
        }

        if ($level->isOpened()) {
            $mysqli = self::getConnection($index);
            $statement = self::$lastSql[$index];
            $writes = $level->catalogWrites();
            $commitCalled = false;
            $releaseCalled = false;
            $queriesBeforeCommit = null;
            try {
                self::discardPendingResults($mysqli);
                if ($level->savepoint === null) {
                    $statement = DatabaseSql::COMMIT;
                    if ($writes !== []) {
                        $queriesBeforeCommit = self::mysqlndQueryCount($mysqli);
                    }
                    $commitCalled = true;
                    if (!mysqli_commit($mysqli)) {
                        throw self::driverFailure($mysqli);
                    }
                } else {
                    $statement = DatabaseSql::RELEASE_SAVEPOINT;
                    $releaseCalled = true;
                    if (!mysqli_release_savepoint($mysqli, $level->savepoint)) {
                        throw self::driverFailure($mysqli);
                    }
                }
            } catch (mysqli_sql_exception | ErrorException $e) {
                $failure = self::mapSqlFailure($index, $e, $statement);
                $errno = self::driverErrorCode($e);
                $clientFailure = $commitCalled && self::isAmbiguousDriverError($errno);
                // mysqlnd's out-of-sync guard precedes the COM_QUERY counter and the packet write.
                $refusedBeforeSend = $clientFailure && $errno === MysqlClientErrorCode::COMMANDS_OUT_OF_SYNC->value
                    && $queriesBeforeCommit !== null && self::mysqlndQueryCount($mysqli) === $queriesBeforeCommit;
                $unknown = $clientFailure && !$refusedBeforeSend && $writes !== []
                    ? new CatalogHistoryCommitUnknownException(new CatalogHistoryCommit($writes, self::release(...)), $failure)
                    : null;
                if ($writes !== [] && $level->savepoint !== null) {
                    $level->requireRollback();
                }
                self::observeStatementFailure($index, $errno, $releaseCalled);
                self::rollBackFailedCommit($index, $depth, $level, $releaseCalled && $errno === self::SAVEPOINT_DOES_NOT_EXIST);
                if ($unknown !== null && self::topTransactionLevel($index) === $level) {
                    array_pop(self::$transactions[$index]);
                }
                throw $unknown ?? $failure;
            }
        }

        array_pop(self::$transactions[$index]);
        if ($level->savepoint !== null) {
            $parent = self::$transactions[$index][$depth - 2];
            $level->forwardRuntime($parent);
            foreach ($level->catalogWrites() as $write) {
                $parent->recordCatalogWrite($write);
            }
            foreach ($level->takeHeld() as $announce) {
                $parent->hold($announce);
            }
            foreach ($level->takeUndo() as $undo) {
                $parent->remember($undo);
            }

            return;
        }
        // The journal leaves with the level: the commit stands, and nothing is to be put back.
        $level->installRuntime();
        self::release($index, $level->takeHeld());
    }

    /**
     * Rolls back the innermost level of the selected connection, if there is one.
     *
     * Silent with no transaction open, like ROLLBACK in MySQL: after a commit made outside any
     * handler whose released announcement failed, the caller's catch rolls back a transaction
     * that already stands, and loses nothing by it. A level whose commit failed is already
     * rolled back, its memory included, and is only closed here. The level drops what it held
     * before the SQL is sent and leaves the stack whatever the SQL answers, so a failing ROLLBACK
     * still closes it. Called from a rollback step of that very level, it does nothing.
     *
     * While its rollback runs, the level stands on the stack as rolling back and keeps its connection:
     * once the transaction has sent its BEGIN, a step's query is not reconnected after a lost link,
     * and the levels under it fall to that loss only after its whole journal has run.
     *
     * The memory the level's writes changed goes back first, step by step in the reverse order of
     * the writes, and then the SQL is sent - none when the level never reached the server. A step
     * that fails stops neither the other steps nor the SQL: memory half put back is worse than any
     * error. The failure raised is the SQL's when it failed; otherwise the first failed step's,
     * as it is when it is a Hilos exception and wrapped when it is not. The rest are logged.
     * With only a synthetic test root it does nothing; that root belongs to its scope token.
     *
     * @param ?int $index Connection index, defaulting to the named scope or current connection
     * @throws DatabaseConnectionException When not connected
     * @throws DatabaseRuntimeException When the rollback fails
     * @throws MemoryRollbackFailedException When a step putting memory back raised something outside the framework's tree
     * @throws HilosException Whatever else a step putting memory back raised
     */
    public static function transactionRollback(?int $index = null): void
    {
        $index ??= self::$transactionIndex ?? self::$currentIndex;
        $depth = count(self::$transactions[$index] ?? []);
        if ($depth === 0 || self::$transactions[$index][$depth - 1]->testScope !== null) {
            return;
        }
        // A rollback step cannot end the level it belongs to, nor hand that end to the level under it.
        if (self::$transactions[$index][$depth - 1]->isRollingBack()) {
            return;
        }
        $level = self::$transactions[$index][$depth - 1];
        if ($level->isWritingCatalog()) {
            $level->requireRollback();
            return;
        }
        self::rollBackLevel($index);
    }

    /**
     * Rolls the innermost open level back without replacing the failure the caller already holds.
     *
     * What the caller raises again is their own error. A failure from the rollback is logged
     * as an error and dropped. A step that failed while putting memory back has already been logged,
     * so this line can record that same failure a second time. A rollback that succeeds, and a call
     * with no transaction open, writes nothing.
     *
     * @param ?int $index Connection index, defaulting to the named scope or current connection
     */
    public static function transactionRollbackSilent(?int $index = null): void
    {
        try {
            self::transactionRollback($index);
        } catch (Throwable $failure) {
            self::logSnapshotCleanupFailure('A silent transaction rollback failed: ' . $failure->getMessage());
        }
    }

    /**
     * Makes an announcement now, or once the transaction it was made under commits.
     *
     * Held on the innermost open level of the selected connection: a committed nested level
     * hands it to its parent, the outermost commit makes it, a rollback drops it. With no open
     * level - no transaction, no connection at all, or only a level whose commit already failed
     * and whose writes are gone - it is made at once, as every announcement was before there
     * were transactions to wait for. What the announcement raises reaches whoever made it run
     * when it runs at once. Released by a commit, it does not undo the commit: it waits for the
     * end of the handler inside that commit's AnnouncementFailedException, or reaches the caller
     * of the commit when no handler is open. Its pair for the memory a write changed is
     * {@see self::onRollback()}.
     *
     * @param Closure $announce Announcement to make
     * @param ?int $index Connection index, defaulting to the named scope or current connection
     */
    public static function afterCommit(Closure $announce, ?int $index = null): void
    {
        if (self::$cleaningTestScope) {
            return;
        }
        $index ??= self::$transactionIndex ?? self::$currentIndex;
        self::ensureTestRoot($index);
        $levels = self::standingLevels($index);
        for ($position = count($levels) - 1; $position >= 0; $position--) {
            if (!$levels[$position]->isFailed()) {
                $levels[$position]->hold($announce);

                return;
            }
        }

        if (self::$testRollbackScope === null) {
            $announce();
        }
    }

    /**
     * @internal Prepared Runtime participants follow the same named/explicit connection
     * scope as undo/held work, and the same level: the one {@see self::onRollback()} keeps the
     * undo of their live write on - the innermost level that has not failed, or a test's
     * rollback root. A failed level's writes are gone while the live rows written under it
     * stay, so the selector keeps such a write too: with the parent that may still commit, or
     * at once when no level is left. They install in a separate pre-announcement phase.
     *
     * @param ?int $index Connection index, defaulting to the named scope or current connection
     * @return ?TransactionLevel Innermost level the work belongs to, or immediate-commit scope
     * @throws TestRollbackRefusedException When a test rollback scope is closing
     */
    public static function runtimeTransactionLevel(?int $index = null): ?TransactionLevel
    {
        if (self::$cleaningTestScope) {
            throw new TestRollbackRefusedException('Cannot prepare Runtime work while a test rollback scope is closing');
        }
        $index ??= self::$transactionIndex ?? self::$currentIndex;
        self::ensureTestRoot($index);
        $levels = self::standingLevels($index);
        for ($position = count($levels) - 1; $position >= 0; $position--) {
            if (!$levels[$position]->isFailed() || $levels[$position]->testScope !== null) {
                return $levels[$position];
            }
        }

        return null;
    }

    /**
     * Remembers how to put back a change to this process's memory, should the transaction not commit.
     *
     * The pair of {@see self::afterCommit()}: that one holds what is to happen once the writes
     * stand, this one what is to be undone if they do not. Kept on the innermost open level of
     * the selected connection: a committed nested level hands it to its parent, the outermost
     * commit throws it away, a rollback - and a failed commit, a lost connection, a handler that
     * left the transaction open - runs it, the steps in the reverse order of the writes. With no
     * open level nothing is kept: outside a transaction a write stands the moment it is made.
     *
     * The write doors of the ORM and of the runtime call it for the memory they change; project
     * code calls it for memory of its own that has to go back with the database.
     *
     * @param Closure $undo Step putting back what the write changed in memory
     * @param ?int $index Connection index, defaulting to the named scope or current connection
     */
    public static function onRollback(Closure $undo, ?int $index = null): void
    {
        if (self::$cleaningTestScope) {
            return;
        }
        $index ??= self::$transactionIndex ?? self::$currentIndex;
        self::ensureTestRoot($index);
        $levels = self::standingLevels($index);
        for ($position = count($levels) - 1; $position >= 0; $position--) {
            if (!$levels[$position]->isFailed() || $levels[$position]->testScope !== null) {
                $levels[$position]->remember($undo);

                return;
            }
        }
    }

    /**
     * Reads every connection's stack without opening a connection or changing the active index.
     * A failed level is still open until its caller rolls it back. An active test scope counts
     * even before its first lazy root, so a test-only ORM reset cannot detach its memory journal.
     *
     * @return bool Whether a test scope or any connection's transaction level remains open
     */
    public static function hasOpenTransactions(): bool
    {
        if (self::$testRollbackScope !== null) {
            return true;
        }
        foreach (array_keys(self::$transactions) as $index) {
            if (self::standingLevels($index) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Opens one rollback-only test scope for this process, without connecting or sending SQL.
     * Its physical roots do not grant application transactions permission to nest.
     *
     * @return TestRollbackScope The only capability that can close this scope
     * @throws TestRollbackRefusedException When the environment refuses or any scope or transaction is already open
     */
    public static function beginRollbackScopeForTest(): TestRollbackScope
    {
        if (!NonProductionGate::admitted()) {
            throw new TestRollbackRefusedException('A test rollback scope requires a known non-production environment');
        }
        if (self::hasOpenTransactions()) {
            throw new TestRollbackRefusedException('A test rollback scope requires no open scope or transaction on any connection');
        }

        self::$testRollbackScope = new TestRollbackScope(static function (TestRollbackScope $scope): void {
            self::rollBackTestScope($scope);
        });

        return self::$testRollbackScope;
    }

    /**
     * Opens a handler: from here to {@see self::handlerEnd()} a commit holds the failure of an
     * announcement it released instead of raising it.
     *
     * A handler is one unit of a worker's tick, one CLI command, one test case of an integration
     * base. Whoever opens it is bound to close it with {@see self::handlerEnd()}, which charges
     * the handler with what it owes. A start while a handler is open changes nothing.
     */
    public static function handlerStart(): void
    {
        self::$handlerOpen = true;
    }

    /**
     * Closes the handler and hands back everything it owes: the failed announcements of its
     * commits and the transactions it left open.
     *
     * Called by the framework at the end of a handler - one unit of a worker's tick, one CLI
     * command, a test case. First come the AnnouncementFailedException of every commit whose
     * released announcement failed, one per commit, in the order of the commits; then, when the
     * handler left a transaction open on any connection, the TransactionLeftOpenException of
     * {@see self::rollBackLeftOpen()}, which closes it. Nothing is raised here: what the failures
     * mean for the handler is the caller's to decide, so they are handed back.
     *
     * Without an open handler it works all the same: it rolls back what was left open and hands
     * back what there is. Outside a {@see self::handlerStart()} / handlerEnd() pair a commit
     * raises the failure of its announcement at once, to its own caller.
     *
     * @return list<AnnouncementFailedException|TransactionLeftOpenException> What the handler owes, in that order; empty when nothing
     */
    public static function handlerEnd(): array
    {
        $owed = self::$announcementFailures;
        self::$announcementFailures = [];
        self::$handlerOpen = false;

        $leftOpen = self::rollBackLeftOpen();
        if ($leftOpen !== null) {
            $owed[] = $leftOpen;
        }

        return $owed;
    }

    /**
     * @param array<string, string> $tables Table name to lock type (READ or WRITE)
     * @throws DatabaseConnectionException When not connected or reconnect fails
     * @throws DatabaseParamsException When parameters are invalid or placeholder count mismatches
     * @throws DatabaseRuntimeException When query execution fails
     */
    public static function lockTables(array $tables): void
    {
        $locks = [];
        foreach ($tables as $table => $type) {
            $locks[] = "`{$table}` " . strtoupper($type);
        }
        $sql = DatabaseSql::LOCK_TABLES_PREFIX . ' ' . implode(', ', $locks);
        self::sql($sql);
    }

    /**
     * @throws DatabaseConnectionException When not connected or reconnect fails
     * @throws DatabaseParamsException When parameters are invalid or placeholder count mismatches
     * @throws DatabaseRuntimeException When query execution fails
     */
    public static function unlockTables(): void
    {
        self::sql(DatabaseSql::UNLOCK_TABLES);
    }

    /**
     * @param string $sql SQL with ? placeholders
     * @param ?SqlParamCollection $params Bound parameters
     * @param mysqli $mysqli Connection used for escaping
     * @return string SQL with substituted values
     * @throws DatabaseParamsException When parameters are invalid or placeholder count mismatches
     */
    private static function parseSqlWithParams(string $sql, ?SqlParamCollection $params, mysqli $mysqli): string
    {
        if ($params === null || count($params) === 0) {
            return $sql;
        }

        $positions = SqlPlaceholders::positions($sql);
        $placeholderCount = count($positions);
        $paramCount = count($params);

        if ($placeholderCount < $paramCount) {
            throw new DatabaseParamsException(
                "Too many parameters provided for query: {$placeholderCount} placeholders found, {$paramCount} parameters given",
            );
        }

        if ($placeholderCount > $paramCount) {
            throw new DatabaseParamsException(
                "Not enough parameters provided for query: {$placeholderCount} placeholders found, {$paramCount} parameters given",
            );
        }

        $parsedSql = '';
        $copiedUpTo = 0;

        foreach ($positions as $paramIndex => $position) {
            $param = $params[$paramIndex];
            $value = $param->value;
            $parsedSql .= substr($sql, $copiedUpTo, $position - $copiedUpTo);

            // Escape value
            if ($value === null) {
                $parsedSql .= DatabaseSql::SQL_NULL;
            } elseif ($param->type->isNumeric()) {
                $parsedSql .= $value;
            } else {
                $parsedSql .= "'" . mysqli_real_escape_string($mysqli, (string)$value) . "'";
            }

            $copiedUpTo = $position + 1;
        }

        return $parsedSql . substr($sql, $copiedUpTo);
    }

    /**
     * @param string $value Raw string value
     * @return string Escaped string for SQL
     * @throws DatabaseConnectionException When not connected
     */
    public static function escape(string $value): string
    {
        $mysqli = self::getConnection();
        return mysqli_real_escape_string($mysqli, $value);
    }

    /**
     * @return string MySQL server version
     * @throws DatabaseConnectionException When not connected
     */
    public static function getServerInfo(): string
    {
        $mysqli = self::getConnection();
        return mysqli_get_server_info($mysqli);
    }

    /**
     * @return string mysqli client library version
     */
    public static function getClientInfo(): string
    {
        return mysqli_get_client_info();
    }

    /**
     * Uses DatabaseSql::PING instead of mysqli_ping() for PHP compatibility.
     *
     * @return bool Whether the active connection responds
     */
    public static function ping(): bool
    {
        try {
            $mysqli = self::getConnection();
            $result = mysqli_query($mysqli, DatabaseSql::PING);
            if ($result !== false) {
                mysqli_free_result($result);
                return true;
            }
            return false;
        } catch (DatabaseConnectionException | mysqli_sql_exception $e) {
            return false;
        }
    }

    /**
     * Rolls back the innermost level of the connection, whatever its kind, and takes it off the stack.
     *
     * The level stands on the stack as rolling back while its journal runs and its SQL is rolled
     * back, so it keeps the connection to the end, and leaves it then whatever the rollback raised,
     * as long as it is still the innermost one. A connection lost on the way fails the levels under
     * it only after that, innermost first. A failed level is only closed.
     *
     * @param int $index Connection owning the level
     * @throws DatabaseConnectionException When not connected
     * @throws DatabaseRuntimeException When rollback fails
     * @throws MemoryRollbackFailedException When a memory step fails outside the framework tree
     * @throws HilosException When a framework memory step fails
     */
    private static function rollBackLevel(int $index): void
    {
        $depth = count(self::$transactions[$index]);
        $level = self::$transactions[$index][$depth - 1];
        if (
            self::transactionSessionChanged($index)
            && (!self::isConnected($index) || self::hasCatalogHistoryActivity($index))
        ) {
            self::failOpenedLevels($index);
        }
        if ($level->isFailed()) {
            array_pop(self::$transactions[$index]);

            return;
        }

        $level->markRollingBack();
        try {
            self::finishRollBackLevel($index, $depth, $level);
        } finally {
            if (self::rollingBackLevel($index) === $level) {
                array_pop(self::$transactions[$index]);
            }
            // The caller's failure may be in flight here, so the diagnostics of this fall must not displace it.
            if (!self::isConnected($index)) {
                self::failOpenedLevels($index);
            }
        }
    }

    /**
     * Restores the memory of the level that is rolling back, then rolls back its SQL work.
     *
     * The level drops what it held first. No SQL is sent for an unopened level, or on a lost
     * link during snapshot or commit cleanup. A refused physical rollback retires the link
     * unless an ordinary transaction's RELEASE SAVEPOINT and cleanup ROLLBACK TO SAVEPOINT
     * both hit 1305 while its outer BEGIN still stands.
     * A failed SQL rollback is raised over a failed memory step.
     *
     * @param int $index Connection owning the level
     * @param int $depth Depth of the level, the outermost being 1
     * @param TransactionLevel $level Level whose rollback is in progress
     * @param bool $failedCommit Whether a primary commit failure is already in flight
     * @param bool $missingSavepoint Whether RELEASE SAVEPOINT itself failed with 1305
     * @throws DatabaseConnectionException When the ordinary transaction's connection is missing
     * @throws DatabaseRuntimeException When rollback fails
     * @throws MemoryRollbackFailedException When a memory step fails outside the framework tree
     * @throws HilosException When a framework memory step fails
     */
    private static function finishRollBackLevel(
        int $index,
        int $depth,
        TransactionLevel $level,
        bool $failedCommit = false,
        bool $missingSavepoint = false,
    ): void {
        $level->dropHeld();
        $cleanup = $level->repeatableRead || $failedCommit;
        $drainFailure = null;
        if ($level->repeatableRead && $level->isOpened() && self::isConnected($index)) {
            try {
                self::discardPendingResultsBeforeSnapshotRollback(self::getConnection($index), $index);
            } catch (DatabaseRuntimeException $failure) {
                $drainFailure = $failure;
            }
        }
        $memoryFailure = self::restoreMemory($index, $depth, $level, $cleanup);
        if ($drainFailure !== null) {
            throw $drainFailure;
        }

        if ($level->isOpened() && (!$cleanup || self::isConnected($index))) {
            $mysqli = self::getConnection($index);
            if ($level->repeatableRead) {
                self::discardPendingResultsBeforeSnapshotRollback($mysqli, $index);
            }
            $statement = self::$lastSql[$index];
            try {
                if ($level->savepoint === null) {
                    $statement = DatabaseSql::ROLLBACK;
                    if (!mysqli_rollback($mysqli)) {
                        throw self::driverFailure($mysqli);
                    }
                } else {
                    $statement = DatabaseSql::rollbackToSavepoint($level->savepoint);
                    if (!mysqli_query($mysqli, $statement)) {
                        throw self::driverFailure($mysqli);
                    }
                    if (!$failedCommit || $level->repeatableRead) {
                        $statement = DatabaseSql::RELEASE_SAVEPOINT;
                        if (!mysqli_release_savepoint($mysqli, $level->savepoint)) {
                            throw self::driverFailure($mysqli);
                        }
                    }
                }
            } catch (Throwable $failure) {
                $keepLink = $failedCommit
                    && $missingSavepoint
                    && !self::hasCatalogHistoryActivity($index)
                    && $level->savepoint !== null
                    && $failure instanceof mysqli_sql_exception
                    && self::driverErrorCode($failure) === self::SAVEPOINT_DOES_NOT_EXIST
                    && self::hasLiveSqlTransaction($index, forTimeout: false);
                try {
                    if ($failure instanceof mysqli_sql_exception || $failure instanceof ErrorException) {
                        $mapped = self::mapSqlFailure($index, $failure, $statement);
                        self::markUnreachable($index, self::driverErrorCode($failure));
                        throw $mapped;
                    }
                    throw $failure;
                } finally {
                    if (!$keepLink) {
                        self::dropLink($index);
                    }
                }
            }
        }

        if ($memoryFailure instanceof HilosException) {
            throw $memoryFailure;
        }
        if ($memoryFailure !== null) {
            throw new MemoryRollbackFailedException($memoryFailure);
        }
    }

    /**
     * Installs a lazy root on the connection first touched by SQL, a start or memory-only work.
     *
     * @param int $index Connection whose stack is about to be used
     */
    private static function ensureTestRoot(int $index): void
    {
        if (self::$testRollbackScope !== null && (self::$transactions[$index] ?? []) === []) {
            self::$transactions[$index] = [new TransactionLevel(
                nestable: false,
                savepoint: null,
                testScope: self::$testRollbackScope,
                repeatableRead: true,
            )];
        }
    }

    /**
     * Reads session syntax through the driver after draining results, before sending user SQL.
     * SET is refused by the scope, but the connection may have inherited a non-default SQL mode.
     * A probe failure is a mapped server exception. Admission refusal is {@see TestRollbackSqlRefusedException}.
     *
     * @param int $index Connection owning the scope root
     * @param mysqli $mysqli Connection that will execute the query
     * @param string $sql Rendered query to admit
     * @throws DatabaseRuntimeException When the syntax probe fails or the query is unsafe
     */
    private static function checkTestSqlMode(int $index, mysqli $mysqli, string $sql): void
    {
        try {
            mysqli_multi_query($mysqli, self::TEST_SQL_MODE_QUERY);
            $result = mysqli_store_result($mysqli);
            $row = mysqli_fetch_row($result);
            mysqli_free_result($result);
        } catch (mysqli_sql_exception $e) {
            $failure = self::mapSqlFailure($index, $e, self::TEST_SQL_MODE_QUERY);
            self::markUnreachable($index, $e->getCode());
            throw $failure;
        }
        $modes = explode(',', $row[0]);
        TestRollbackSqlGuard::check(
            $sql,
            backslashEscapes: !in_array('NO_BACKSLASH_ESCAPES', $modes, true),
            ansiQuotes: in_array('ANSI_QUOTES', $modes, true),
        );
    }

    /**
     * All roots remain owned until every undo and driver rollback has been attempted.
     * A failing connection cannot prevent cleanup of another, or publish anything it held.
     *
     * @param TestRollbackScope $scope Capability issued by this Database instance
     * @throws TestRollbackRefusedException When ownership or cleanup fails
     * @throws TransactionLeftOpenException When application levels remain, after full cleanup
     */
    private static function rollBackTestScope(TestRollbackScope $scope): void
    {
        if (self::$testRollbackScope !== $scope) {
            throw new TestRollbackRefusedException('Only the original test rollback scope can close its roots');
        }

        $initialIndex = self::$currentIndex;
        $firstFailure = null;
        $leftOpen = [];
        self::$cleaningTestScope = true;
        try {
            foreach (self::$transactions as $index => $levels) {
                if ($levels === [] || $levels[0]->testScope !== $scope) {
                    continue;
                }
                self::$currentIndex = $index;
                $root = $levels[0];
                $heldCount = 0;
                for ($position = count($levels) - 1; $position >= 0; $position--) {
                    $heldCount += count($levels[$position]->takeHeld());
                    $failure = self::restoreMemory($index, $position + 1, $levels[$position]);
                    $firstFailure ??= $failure;
                }
                if (count($levels) > 1) {
                    $leftOpen[] = TransactionLeftOpenException::describe($index, count($levels) - 1, $heldCount);
                }
                try {
                    if ($root->isFailed()) {
                        throw new TestRollbackRefusedException("Test rollback root failed on connection {$index}");
                    }
                    if ($root->isOpened()) {
                        $mysqli = self::getConnection($index);
                        try {
                            self::discardPendingResults($mysqli);
                        } catch (mysqli_sql_exception $failure) {
                            // A deferred statement error must fail the case, but cannot skip its rollback.
                            $firstFailure ??= $failure;
                        }
                        mysqli_rollback($mysqli);
                    }
                } catch (Throwable $failure) {
                    if ($failure instanceof mysqli_sql_exception) {
                        self::mapSqlFailure($index, $failure, DatabaseSql::ROLLBACK);
                    }
                    $firstFailure ??= $failure;
                    // Discard a link whose rollback was not confirmed before the next case can use it.
                    try {
                        self::dropLink($index);
                    } catch (Throwable $closeFailure) {
                        Logger::error("Could not close test rollback connection {$index}: " . $closeFailure->getMessage());
                        self::$connections[$index] = null;
                        self::$resultSets[$index] = null;
                        self::$lastSql[$index] = '';
                        self::endSession($index);
                    }
                } finally {
                    self::$transactions[$index] = [];
                }
            }
        } finally {
            self::$currentIndex = $initialIndex;
            self::$testRollbackScope = null;
            self::$cleaningTestScope = false;
        }

        if ($leftOpen !== []) {
            throw TransactionLeftOpenException::forConnections($leftOpen, $firstFailure);
        }
        if ($firstFailure !== null) {
            throw new TestRollbackRefusedException('Test rollback scope cleanup failed', previous: $firstFailure);
        }
    }

    /**
     * Opens the MySQL part of every level of the connection that has not reached the server yet.
     *
     * Called before the first query: BEGIN for the outermost level, then SAVEPOINT for each nested
     * level, in the order they were started. A confirmed refusal leaves the level unopened.
     * An ambiguous BEGIN reply binds the level to the session before retiring it, so its
     * owner must close it. Acknowledged BEGIN is bound before optional diagnostics run.
     *
     * @param int $index Connection index the levels belong to
     * @param mysqli $mysqli Connection the query is about to be sent on
     * @throws DatabaseRuntimeException When the server refuses BEGIN or a savepoint
     */
    private static function openPendingLevels(int $index, mysqli $mysqli): void
    {
        foreach (self::standingLevels($index) as $level) {
            if ($level->isOpened() || $level->isFailed()) {
                continue;
            }
            $statement = $level->savepoint === null ? DatabaseSql::START_TRANSACTION : DatabaseSql::SAVEPOINT;
            try {
                if ($level->savepoint === null) {
                    if ($level->repeatableRead) {
                        $statement = DatabaseSql::NEXT_TRANSACTION_REPEATABLE_READ;
                        if (!mysqli_multi_query($mysqli, $statement)) {
                            throw self::driverFailure($mysqli);
                        }
                        $statement = DatabaseSql::START_TRANSACTION;
                    }
                    if (!mysqli_begin_transaction($mysqli)) {
                        throw self::driverFailure($mysqli);
                    }
                } else {
                    if (!mysqli_savepoint($mysqli, $level->savepoint)) {
                        throw self::driverFailure($mysqli);
                    }
                }
            } catch (mysqli_sql_exception | ErrorException $e) {
                $failure = self::mapSqlFailure($index, $e, $statement);
                $errno = self::driverErrorCode($e);
                if ($statement === DatabaseSql::START_TRANSACTION && self::isAmbiguousDriverError($errno)) {
                    $level->markOpened(self::$sessionNumbers[$index]);
                }
                self::observeStatementFailure($index, $errno);
                if ($level->savepoint === null && $level->repeatableRead) {
                    // A refused start may leave the one-shot isolation pending on this session.
                    self::dropLink($index);
                }
                throw $failure;
            }

            $level->markOpened(self::$sessionNumbers[$index]);
            if ($level->savepoint === null) {
                try {
                    $level->recordBeginEvent(self::readActiveTransactionEvent($index, $mysqli));
                } catch (DatabaseRuntimeException $failure) {
                    self::markUnreachable($index, $failure->getCode());
                    self::dropLink($index);
                    throw $failure;
                }
            }
        }
    }

    /**
     * @param mysqli $mysqli Driver that reported false instead of throwing
     * @return mysqli_sql_exception Driver error for the normal SQL failure path
     */
    private static function driverFailure(mysqli $mysqli): mysqli_sql_exception
    {
        return new mysqli_sql_exception(mysqli_error($mysqli), mysqli_errno($mysqli));
    }

    /** @param Throwable $failure Driver error from the SQL boundary */
    private static function driverErrorCode(Throwable $failure): int
    {
        // A PHP warning may precede the driver's diagnostic. Its code is not a MySQL errno.
        return $failure instanceof mysqli_sql_exception ? $failure->getCode() : 0;
    }

    /** @param int $errno MySQL error code of the failure, or zero without a server diagnostic */
    private static function isAmbiguousDriverError(int $errno): bool
    {
        return $errno === 0 || MysqlClientErrorCode::isClientError($errno);
    }

    /**
     * Drains unread multi-query results without touching the result already handed to the caller.
     *
     * @param mysqli $mysqli Session about to receive transaction control
     * @throws mysqli_sql_exception When the driver cannot drain the remaining results
     */
    private static function discardPendingResults(mysqli $mysqli): void
    {
        while (self::advanceResult($mysqli)) {
            $result = self::storeResult($mysqli);
            if ($result !== null) {
                mysqli_free_result($result);
            }
        }
    }

    /** @throws mysqli_sql_exception When an advertised result could not be reached */
    private static function advanceResult(mysqli $mysqli): bool
    {
        if (!mysqli_more_results($mysqli)) {
            return false;
        }
        if (!mysqli_next_result($mysqli)) {
            throw self::driverFailure($mysqli);
        }

        return true;
    }

    /** @throws mysqli_sql_exception When the driver could not buffer a result */
    private static function storeResult(mysqli $mysqli): ?mysqli_result
    {
        $result = mysqli_store_result($mysqli);
        if ($result instanceof mysqli_result) {
            return $result;
        }
        if (mysqli_errno($mysqli) !== 0 || mysqli_field_count($mysqli) !== 0) {
            throw self::driverFailure($mysqli);
        }

        return null;
    }

    /**
     * Retires a session if its BEGIN was rolled back or can no longer be confirmed.
     *
     * @param int $index Connection of the failed statement
     * @param int $errno MySQL error code of the failure
     * @param bool $releasingSavepoint Whether the failure came from RELEASE itself
     */
    private static function observeStatementFailure(int $index, int $errno, bool $releasingSavepoint = false): void
    {
        self::markUnreachable($index, $errno);
        if (!self::rootReachedServer($index) || !self::isConnected($index)) {
            return;
        }

        $ambiguous = self::isAmbiguousDriverError($errno);
        $connectionLost = MysqlClientErrorCode::isConnectionLost($errno);
        $missingSavepoint = $releasingSavepoint && $errno === self::SAVEPOINT_DOES_NOT_EXIST;
        if (
            $errno === DeadlockDetectedException::MYSQL_ERROR_CODE
            || ($ambiguous && !$connectionLost && !$releasingSavepoint)
            || ($missingSavepoint && self::hasCatalogHistoryActivity($index))
            || (
                (($ambiguous && !$connectionLost)
                    || $errno === LockWaitTimeoutException::MYSQL_ERROR_CODE
                    || $missingSavepoint)
                && !self::hasLiveSqlTransaction($index, forTimeout: $errno === LockWaitTimeoutException::MYSQL_ERROR_CODE)
            )
        ) {
            self::dropLink($index);
        }
    }

    /**
     * Checks the original BEGIN after a lock timeout, a missing savepoint, or an ambiguous RELEASE reply.
     *
     * Uses the recorded Performance Schema event when available. Without a baseline event,
     * catalog-history transactions fail closed while ordinary transactions check session variables.
     *
     * @param int $index Connection that owns the transaction
     * @param bool $forTimeout Whether the triggering failure was a lock wait timeout
     * @return bool Whether the original BEGIN still stands
     */
    private static function hasLiveSqlTransaction(int $index, bool $forTimeout = true): bool
    {
        if (self::transactionSessionChanged($index)) {
            return false;
        }
        $mysqli = self::$connections[$index] ?? null;
        if ($mysqli === null) {
            return false;
        }

        $beginEvent = self::$transactions[$index][0]->beginEvent();
        if ($beginEvent !== null) {
            try {
                return self::readActiveTransactionEvent($index, $mysqli) === $beginEvent;
            } catch (DatabaseRuntimeException) {
                // The statement that required confirmation keeps its original diagnostic.
                return false;
            }
        }

        if (self::hasCatalogHistoryActivity($index)) {
            return false;
        }

        return self::hasLiveOrdinarySqlTransactionWithoutEvent($mysqli, $forTimeout);
    }

    /**
     * Verifies an ordinary transaction via session variables when Performance Schema is unavailable.
     *
     * Uses multi-query so mysqlnd keeps MULTI_STATEMENTS_ON and does not toggle SET_OPTION
     * on a subsequent query if the session dies.
     *
     * @param mysqli $mysqli Physical handle owning the ordinary transaction
     * @param bool $forTimeout Whether the triggering failure was a lock wait timeout
     * @return bool Whether the session variables confirm the transaction still stands
     */
    private static function hasLiveOrdinarySqlTransactionWithoutEvent(mysqli $mysqli, bool $forTimeout): bool
    {
        try {
            $isMariaDb = str_contains(mysqli_get_server_info($mysqli), 'MariaDB');
            if (!$isMariaDb && !$forTimeout) {
                return false;
            }

            $statement = $isMariaDb
                ? 'SELECT @@in_transaction, @@innodb_rollback_on_timeout'
                : 'SELECT @@innodb_rollback_on_timeout';
            if (mysqli_more_results($mysqli)) {
                return false;
            }
            if (!mysqli_multi_query($mysqli, $statement)) {
                return false;
            }
            $result = self::storeResult($mysqli);
            if (!$result instanceof mysqli_result) {
                return false;
            }
            $row = self::readTransactionEventRow($mysqli, $result);
        } catch (Throwable) {
            return false;
        }

        if ($row === null) {
            return false;
        }
        if ($isMariaDb) {
            if (!isset($row[0]) || (string)$row[0] !== '1') {
                return false;
            }

            return !$forTimeout || (isset($row[1]) && (string)$row[1] === '0');
        }

        return isset($row[0]) && (string)$row[0] === '0';
    }

    /**
     * Reads Performance Schema on the physical handle without replacing the ORM result or SQL template.
     *
     * Uses multi-query so mysqlnd keeps MULTI_STATEMENTS_ON and does not toggle SET_OPTION
     * on a subsequent query if the session dies.
     *
     * @param int $index Connection owning the physical BEGIN
     * @param mysqli $mysqli Session that opened the physical root
     * @return ?string Exact THREAD_ID and EVENT_ID, or null after an empty result or known diagnostic unavailability
     * @throws DatabaseRuntimeException When the diagnostic response leaves the original BEGIN unconfirmed
     */
    private static function readActiveTransactionEvent(int $index, mysqli $mysqli): ?string
    {
        $statement = 'SELECT CAST(THREAD_ID AS CHAR), CAST(EVENT_ID AS CHAR) FROM performance_schema.events_transactions_current';
        try {
            $thread = str_contains(mysqli_get_server_info($mysqli), 'MariaDB')
                ? 'SELECT THREAD_ID FROM performance_schema.threads WHERE PROCESSLIST_ID = CONNECTION_ID()'
                : 'SELECT PS_CURRENT_THREAD_ID()';
            $statement .= " WHERE THREAD_ID = ({$thread}) AND STATE = 'ACTIVE' AND END_EVENT_ID IS NULL AND AUTOCOMMIT = 'NO'";
            if (mysqli_more_results($mysqli)) {
                throw (new DatabaseRuntimeException('Unread results prevent the transaction diagnostic.'))->setQuery($statement);
            }
            try {
                if (!mysqli_multi_query($mysqli, $statement)) {
                    throw self::driverFailure($mysqli);
                }
                $result = self::storeResult($mysqli);
            } catch (mysqli_sql_exception $failure) {
                if (in_array($failure->getCode(), [self::TABLE_ACCESS_DENIED, TableNotFoundException::MYSQL_ERROR_CODE], true)) {
                    return null;
                }
                throw $failure;
            }
            if (!$result instanceof mysqli_result) {
                throw (new DatabaseRuntimeException('The transaction diagnostic returned no result set.'))->setQuery($statement);
            }
        } catch (mysqli_sql_exception | ErrorException $failure) {
            throw self::mapSqlFailure($index, $failure, $statement);
        }
        try {
            $row = self::readTransactionEventRow($mysqli, $result);
        } catch (Throwable $failure) {
            throw self::mapSqlFailure($index, $failure, $statement);
        }

        if ($row === null) {
            return null;
        }
        $threadId = self::unsignedDecimal($row[0] ?? null);
        $eventId = self::unsignedDecimal($row[1] ?? null);
        if ($threadId === null || $eventId === null) {
            throw (new DatabaseRuntimeException('The transaction diagnostic returned an incomplete event.'))->setQuery($statement);
        }

        return $threadId . ':' . $eventId;
    }

    /**
     * @param mysqli $mysqli Diagnostic connection
     * @param mysqli_result $result Buffered diagnostic result
     * @return ?list<mixed> Diagnostic row or end of result
     * @throws Throwable The first failure from fetching the row, freeing the result, or finding extra results
     */
    private static function readTransactionEventRow(mysqli $mysqli, mysqli_result $result): ?array
    {
        $primary = null;
        try {
            $row = mysqli_fetch_row($result);
            if ($row === false) {
                throw self::driverFailure($mysqli);
            }
        } catch (Throwable $failure) {
            $primary = $failure;
            throw $failure;
        } finally {
            try {
                mysqli_free_result($result);
            } catch (Throwable $failure) {
                if ($primary === null) {
                    throw $failure;
                }
                self::logSnapshotCleanupFailure('Could not free the transaction diagnostic result: ' . $failure->getMessage());
            }
        }
        if (mysqli_more_results($mysqli)) {
            throw new DatabaseRuntimeException('The transaction diagnostic returned unexpected extra results.');
        }

        return $row;
    }

    /**
     * @param mysqli $mysqli Session whose command counter brackets the commit call
     * @return ?string mysqlnd COM_QUERY count, if collected on this driver
     */
    private static function mysqlndQueryCount(mysqli $mysqli): ?string
    {
        if (!function_exists('mysqli_get_connection_stats') || !filter_var(ini_get('mysqlnd.collect_statistics'), FILTER_VALIDATE_BOOL)) {
            return null;
        }
        try {
            return self::unsignedDecimal(mysqli_get_connection_stats($mysqli)['com_query'] ?? null);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Validates the canonical decimal form used by mysqlnd counters and CAST of SQL unsigned integers.
     *
     * @param mixed $value Driver reading
     * @return ?string Exact unsigned 64-bit value in decimal, or null for an unusable reading
     */
    private static function unsignedDecimal(mixed $value): ?string
    {
        if (
            !is_string($value)
            || strlen($value) > strlen(self::UNSIGNED_BIGINT_MAX)
            || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) !== 1
            || (strlen($value) === strlen(self::UNSIGNED_BIGINT_MAX) && strcmp($value, self::UNSIGNED_BIGINT_MAX) > 0)
        ) {
            return null;
        }

        return $value;
    }

    /**
     * Reports a deferred statement error and lets rollback proceed on the same session.
     * A lost session goes through the caller's transaction failure handling.
     *
     * @param mysqli $mysqli Session about to roll back the snapshot
     * @param int $index Connection index for the diagnostic
     * @throws DatabaseRuntimeException When the original transaction cannot be confirmed after draining
     */
    private static function discardPendingResultsBeforeSnapshotRollback(mysqli $mysqli, int $index): void
    {
        try {
            self::discardPendingResults($mysqli);
        } catch (mysqli_sql_exception | ErrorException $e) {
            $failure = self::mapSqlFailure($index, $e, self::$lastSql[$index]);
            self::observeStatementFailure($index, self::driverErrorCode($e));
            if (!self::isConnected($index)) {
                throw $failure;
            }
            self::logSnapshotCleanupFailure("A deferred SQL statement failed before snapshot rollback on connection {$index}: "
                . $failure->getMessage());
        }
    }

    /**
     * Reports a secondary error without interrupting snapshot cleanup or changing its outcome.
     *
     * @param string $message Error found while restoring memory, running the finalizer, or rolling back SQL
     */
    private static function logSnapshotCleanupFailure(string $message): void
    {
        try {
            Logger::error($message);
        } catch (Throwable) {
            // The diagnostic sink may be unavailable.
        }
    }

    /**
     * Rolls back the level whose commit just failed, puts its memory back and leaves it standing as failed.
     *
     * The caller receives the commit failure and closes the failed level. A failing memory step
     * and a deferred snapshot statement error get their own diagnostics during cleanup.
     *
     * @param int $index Connection index the level is on
     * @param int $depth Depth of the level, the outermost being 1
     * @param TransactionLevel $level Level whose commit failed
     * @param bool $missingSavepoint Whether RELEASE SAVEPOINT itself failed with 1305
     */
    private static function rollBackFailedCommit(
        int $index,
        int $depth,
        TransactionLevel $level,
        bool $missingSavepoint = false,
    ): void {
        if ($level->isFailed()) {
            return;
        }
        $level->markRollingBack();
        try {
            self::finishRollBackLevel($index, $depth, $level, failedCommit: true, missingSavepoint: $missingSavepoint);
        } catch (Throwable $failure) {
            self::logSnapshotCleanupFailure("Could not roll back a failed commit on connection {$index}: " . $failure->getMessage());
        } finally {
            $level->markFailed();
            if (!self::isConnected($index)) {
                self::failOpenedLevels($index);
            }
        }
    }

    /**
     * Runs the memory journal of a level that is not going to commit, newest step first.
     *
     * A failing step does not stop the others: every step runs, memory half put back being worse
     * than any error. Every failure but the first is logged as it happens, and when any step
     * failed one line names the connection, the level and how many steps did not get their
     * memory back. The first failure is handed back for the caller to raise or drop.
     *
     * @param int $index Connection index the level is on
     * @param int $depth Depth of the level, the outermost being 1
     * @param TransactionLevel $level Level whose journal runs; it keeps none of it afterwards
     * @param bool $snapshotCleanup Whether diagnostics must preserve the snapshot's outcome
     * @return ?Throwable The first failure a step raised, or null when every step ran
     */
    private static function restoreMemory(int $index, int $depth, TransactionLevel $level, bool $snapshotCleanup = false): ?Throwable
    {
        $level->rollbackRuntime();
        $steps = array_reverse($level->takeUndo());
        $reportFailure = $snapshotCleanup ? self::logSnapshotCleanupFailure(...) : Logger::error(...);
        $first = null;
        $failed = 0;
        foreach ($steps as $undo) {
            try {
                $undo();
            } catch (Throwable $failure) {
                $failed++;
                if ($first === null) {
                    $first = $failure;
                    continue;
                }
                $reportFailure("A step restoring memory on a rollback failed (connection {$index}, level {$depth}): "
                    . $failure->getMessage());
            }
        }

        if ($first !== null) {
            $reportFailure("A rollback of level {$depth} on connection {$index} left {$failed} of " . count($steps)
                . ' memory steps unrestored; the first failure: ' . $first->getMessage());
        }

        return $first;
    }

    /**
     * Closes every transaction a handler left open, on every connection, and says so.
     *
     * The held announcements are dropped, the memory every level changed goes back - innermost
     * level first, a failing step logged - the outermost level is rolled back where it reached
     * the server and still stands on a live connection, and the stacks are emptied, so the next
     * handler starts clean whatever this one did.
     *
     * @return ?TransactionLeftOpenException Failure naming every connection concerned, or null when nothing was left open
     */
    private static function rollBackLeftOpen(): ?TransactionLeftOpenException
    {
        $descriptions = [];
        $rollbackFailure = null;
        foreach (self::$transactions as $index => $levels) {
            if ($levels === []) {
                continue;
            }
            if ($levels[0]->testScope !== null) {
                if (count($levels) === 1) {
                    continue;
                }
                $heldCount = 0;
                $initialIndex = self::$currentIndex;
                try {
                    while (count(self::$transactions[$index]) > 1) {
                        self::$currentIndex = $index;
                        $heldCount += count(self::$transactions[$index][array_key_last(self::$transactions[$index])]->takeHeld());
                        try {
                            self::rollBackLevel($index);
                        } catch (Throwable $failure) {
                            $rollbackFailure ??= $failure;
                        }
                    }
                } finally {
                    self::$currentIndex = $initialIndex;
                }
                $descriptions[] = TransactionLeftOpenException::describe($index, count($levels) - 1, $heldCount);
                continue;
            }

            $heldCount = 0;
            for ($position = count($levels) - 1; $position >= 0; $position--) {
                $heldCount += count($levels[$position]->takeHeld());
                self::restoreMemory($index, $position + 1, $levels[$position]);
            }
            $descriptions[] = TransactionLeftOpenException::describe($index, count($levels), $heldCount);

            $mysqli = self::$connections[$index] ?? null;
            if ($mysqli !== null && $levels[0]->isOpened() && !$levels[0]->isFailed()) {
                try {
                    mysqli_rollback($mysqli);
                } catch (mysqli_sql_exception $e) {
                    $failure = self::mapSqlFailure($index, $e, DatabaseSql::ROLLBACK);
                    self::markUnreachable($index, $e->getCode());
                    $rollbackFailure ??= $failure;
                }
            }
            self::$transactions[$index] = [];
        }

        return $descriptions === []
            ? null
            : TransactionLeftOpenException::forConnections($descriptions, $rollbackFailure);
    }

    /**
     * Makes the announcements a committed transaction held, in the order they were held.
     *
     * The commit already stands, so a failing announcement does not stop the others: every one
     * is made. Whatever failed is put in one AnnouncementFailedException for the commit - a Hilos
     * exception too, so the failure says from its first word that the data stands - and nothing
     * is logged at the moment of the failure. With a handler open the failure is held for its end
     * ({@see self::handlerEnd()}) and the commit returns; with none it is raised here, since there
     * is nobody to hold it for - swallowed, it would be a sync that vanished without a trace.
     *
     * @param int $index Connection the commit stood on
     * @param list<Closure> $announcements Announcements to make
     * @throws AnnouncementFailedException When an announcement failed and no handler is open
     */
    private static function release(int $index, array $announcements): void
    {
        $failures = [];
        $firstFailedAt = null;
        foreach ($announcements as $announce) {
            try {
                $announce();
            } catch (Throwable $failure) {
                $failures[] = $failure;
                $firstFailedAt ??= TimeHelper::getTimestampWithMs();
            }
        }
        if ($failures === []) {
            return;
        }

        $card = AnnouncementFailedException::forCommit($index, count($announcements), $failures, $firstFailedAt);
        if (!self::$handlerOpen) {
            throw $card;
        }
        self::$announcementFailures[] = $card;
    }

    /**
     * @param int $index Configuration slot about to be replaced
     * @throws NamedDatabaseException When an application transaction still uses the target or an affected binding
     */
    private static function assertCanReconfigure(int $index): void
    {
        $affected = [$index];
        foreach (self::$databaseBindings as $binding) {
            if ($index === DatabaseConnectionDefaults::PRIMARY_INDEX || $binding->schemaIndex === $index) {
                $affected[] = $binding->connectionIndex;
            }
        }
        if ($index === ChangeLogDatabase::CONNECTION_INDEX) {
            try {
                $affected[] = self::getDatabase(DatabaseNames::CHANGE_LOG)->connectionIndex;
            } catch (NamedDatabaseException) {
                // An unconfigured or independent low-level slot has no journal binding to primary.
            }
        }
        foreach ($affected as $target) {
            foreach (self::standingLevels($target) as $level) {
                if ($level->testScope === null) {
                    throw new NamedDatabaseException(
                        "Cannot reconfigure connection {$index} while an application transaction uses connection {$target}",
                    );
                }
            }
        }
    }

    /**
     * @param DatabaseBinding $binding Indices to validate against current configuration
     * @throws NamedDatabaseException When an index is missing or qualified SQL would address another server
     */
    private static function validateDatabaseBinding(DatabaseBinding $binding): void
    {
        try {
            $schema = self::getConnectionConfig($binding->schemaIndex);
            $connection = self::getConnectionConfig($binding->connectionIndex);
        } catch (DatabaseException $failure) {
            throw new NamedDatabaseException($failure->getMessage(), previous: $failure);
        }
        if ($schema->host !== $connection->host || $schema->port !== $connection->port || $schema->socket !== $connection->socket) {
            throw new NamedDatabaseException("Database '{$binding->name}' cannot share a row connection with a different host, port or socket");
        }
    }
}
