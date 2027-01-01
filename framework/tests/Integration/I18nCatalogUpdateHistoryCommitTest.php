<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Database\CatalogHistoryCommitDriver as Driver;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Database\DatabaseSql;
use Hilos\Database\Entity\Item\I18nCatalogWrite as I18nCatalogWriteEntity;
use Hilos\Database\Exception\CatalogHistoryCommitUnknownException;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\SqlRuntime\DeadlockDetectedException;
use Hilos\Database\Exception\SqlRuntime\LockWaitTimeoutException;
use Hilos\Database\Exception\SqlRuntime\LostConnectionException;
use Hilos\Database\MysqlClientErrorCode;
use Hilos\Database\Transaction\CatalogHistoryCommit;
use Hilos\Database\View\Item\I18nCatalogUpdate;
use Hilos\Hilos;
use Hilos\I18n\Update\CatalogSourceVersions;
use Hilos\I18n\Update\CatalogUpdateRequest;
use Hilos\I18n\Update\CatalogUpdateRun;
use Hilos\Testing\TimeLimit\IsolatedTestTimeLimit;
use Hilos\Tests\Integration\CatalogHistory\CatalogHistoryContenderProcess;
use Hilos\Tests\Integration\CatalogHistory\CatalogHistoryExecutor;
use Hilos\Tests\Integration\CatalogHistory\CatalogHistoryPhysicalCarrier;
use Hilos\Tests\Unit\I18n\Update\ScriptedCatalogUpdateWork;
use Closure;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Tests native transaction outcomes against an explicitly designated, fresh test schema.
 * Each method has its own process for the mysqli function hooks and its ORM context.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class I18nCatalogUpdateHistoryCommitTest extends TestCase
{
    use IsolatedTestTimeLimit;

    private const array EMPTY = ['history' => [], 'writes' => []];
    private const array QUIET = ['reactions' => [], 'sync' => []];
    private const int MOMENT = 1_798_000_000_123;

    private CatalogHistoryPhysicalCarrier $carrier;
    private CatalogHistoryExecutor $executor;
    private mysqli $primary;
    private mysqli $observer;
    private mysqli $diagnostics;
    private array $writerIdentity;
    private int $writerSession;

    public function testOpeningOnTwoSessionsOfOnePrimary(): void
    {
        $this->runVariant(CatalogHistoryPhysicalCarrier::OPENING, fn (string $variant) => match ($variant) {
            'open-commit' => $this->opening(true),
            'open-rollback' => $this->opening(false),
            'pk1-live' => $this->firstAppendTimeout(false),
            'pk1-ended' => $this->firstAppendTimeout(true),
            'begin-reply' => $this->beginFailure(false),
            'begin-diagnostic' => $this->beginFailure(true),
            'commit-drain' => $this->commitRefusal(false),
            'commit-before-send' => $this->commitRefusal(true),
        });
    }

    public function testMixedGroupAcrossNativeCommitAndRollback(): void
    {
        $this->runVariant(CatalogHistoryPhysicalCarrier::MIXED, fn (string $variant) => $this->mixed($variant === 'mixed-commit'));
    }

    public function testRacesAcrossTwoGaleraMembers(): void
    {
        $this->runVariant(CatalogHistoryPhysicalCarrier::GALERA, fn (string $variant) => $this->galera(
            $variant === 'galera-holder-ab' || $variant === 'galera-holder-ba',
        ));
    }

    /** @param list<string> $variants Physical variants covered by this method */
    private function runVariant(array $variants, Closure $scenario): void
    {
        $variant = CatalogHistoryPhysicalCarrier::requestedVariant();
        if ($variant === null) {
            self::markTestSkipped('Physical catalog history carrier unavailable. Set HILOS_TEST_CATALOG_VARIANT and HILOS_TEST_CATALOG_CARRIER.');
        }
        self::assertContains($variant, $variants, 'The selected physical variant belongs to another catalog history method.');
        $this->carrier = CatalogHistoryPhysicalCarrier::selected($variant);

        require_once __DIR__ . '/CatalogHistory/CatalogHistoryCommitDriver.php';

        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $handlerStarted = false;
        $failure = null;
        try {
            $this->connectCarrier();
            $this->executor = new CatalogHistoryExecutor(withSettings: in_array($variant, CatalogHistoryPhysicalCarrier::MIXED, true));
            Database::handlerStart();
            $handlerStarted = true;
            $this->executor->run(static fn () => $scenario($variant));
            self::assertFalse(Database::hasOpenTransactions());
        } catch (Throwable $primaryFailure) {
            $failure = $primaryFailure;
            throw $primaryFailure;
        } finally {
            try {
                try {
                    if ($handlerStarted) {
                        self::assertSame([], Database::handlerEnd());
                    }
                } finally {
                    if (isset($this->diagnostics) && $this->diagnostics !== $this->observer) {
                        $this->diagnostics->close();
                    }
                    if (isset($this->observer)) {
                        $this->observer->close();
                    }
                    Database::close();
                }
            } catch (Throwable $cleanupFailure) {
                if ($failure === null) {
                    throw $cleanupFailure;
                }
            }
        }
    }

    private function connectCarrier(): void
    {
        $galera = in_array($this->carrier->variant, CatalogHistoryPhysicalCarrier::GALERA, true);
        $this->primary = $this->carrier->connectPrimary($this->carrier->first);
        $this->observer = $this->carrier->connectObserver($this->carrier->second);
        $this->diagnostics = $galera ? $this->carrier->connectObserver($this->carrier->first) : $this->observer;
        $this->writerIdentity = CatalogHistoryPhysicalCarrier::identity($this->primary);
        $this->writerSession = (int)$this->writerIdentity['session_id'];
        if ($galera) {
            self::assertSame(
                CatalogHistoryPhysicalCarrier::assertCausalRead($this->primary),
                CatalogHistoryPhysicalCarrier::assertCausalRead($this->observer),
                'Both Galera members must belong to the same Primary Component.',
            );
        } else {
            self::assertNotSame($this->writerSession, (int)CatalogHistoryPhysicalCarrier::identity($this->observer)['session_id']);
        }
        self::assertSame(self::EMPTY, $this->snapshot(), 'The observer must start on a fresh history schema.');
        self::assertSame(self::EMPTY, CatalogHistoryPhysicalCarrier::snapshot($this->primary), 'The writer must start on a fresh history schema.');
    }

    private function opening(bool $commit): void
    {
        $this->requireTransactionDiagnostics();
        $holder = $this->seedWriter();
        $prefix = $this->snapshot();
        $contender = new CatalogHistoryContenderProcess();
        $run = self::runRequest();
        try {
            $ready = $contender->call('observe');
            self::assertNotSame(getmypid(), $ready['pid']);
            self::assertSame($this->writerIdentity['member'], $ready['identity']['member']);
            self::assertNotSame($this->writerSession, (int)$ready['identity']['session_id']);
            $staged = null;
            Driver::$commit = function (mysqli $link) use ($contender, $ready, $prefix, $commit, &$staged): never {
                self::assertSame($this->writerIdentity, CatalogHistoryPhysicalCarrier::identity($link));
                $staged = CatalogHistoryPhysicalCarrier::snapshot($link);
                self::assertSame($prefix, $this->snapshot());
                $blocked = $contender->call('blocked');
                self::assertSame($ready['identity'], $blocked['identity']);
                self::assertSame($ready['pid'], $blocked['pid']);
                self::assertSame(LockWaitTimeoutException::MYSQL_ERROR_CODE, $blocked['errno']);
                self::assertSame(
                    'SELECT * FROM ' . I18nCatalogWriteEntity::getSqlTableName() . ' ORDER BY `id` DESC LIMIT 1 FOR UPDATE NOWAIT',
                    $blocked['sql'],
                );
                self::assertSame($prefix, $blocked['before']);
                self::assertSame($prefix, $blocked['after']);
                self::assertSame([], $blocked['steps']);
                self::assertSame(0, $blocked['closes']);
                self::assertNull($blocked['active']);
                self::assertSame(self::QUIET, $blocked['facts']);
                self::assertSame(self::QUIET, $this->executor->takeFacts());
                self::loseOutcome($link, $commit);
            };

            [$held, $pending] = $this->loseOpening($run, $holder);
            self::assertNotNull($staged);
            $open = $staged['history'][0];
            $operation = $staged['writes'][1];
            self::assertCount(1, $staged['history']);
            self::assertSame($run->runId, $open['run_id']);
            self::assertNull($open['finished_at']);
            self::assertWitness($prefix['writes'], $staged['writes'], 'open', $holder, (int)$open['id']);
            $this->assertPending($pending, $operation);
            self::assertNull($held->id);
            self::assertSame(self::QUIET, $this->executor->takeFacts());
            self::assertSame($commit ? $staged : $prefix, $this->snapshot());
            self::assertSame($commit, $pending->settle());
            $this->assertReplacementSession();
            $resolved = $this->snapshot();
            self::assertSame($commit ? $staged['history'] : [], $resolved['history']);
            if ($commit) {
                self::assertSame($staged, $resolved);
                self::assertSame((int)$open['id'], $held->id);
                self::assertSame($held, Hilos::$db->i18nCatalogUpdates[$held->id]);
                self::assertCreateFacts($this->executor->takeFacts(), (int)$open['id'], $run->runId);
            } else {
                self::assertWitness($prefix['writes'], $resolved['writes'], 'barrier', $holder, null);
                self::assertSame($operation['id'], $resolved['writes'][1]['id']);
                self::assertNotSame($operation['operation_id'], $resolved['writes'][1]['operation_id']);
                self::assertNull($held->id);
                self::assertSame(self::QUIET, $this->executor->takeFacts());
            }
            $this->assertRepeat($pending, $commit, $resolved);

            $retry = $contender->call('retry');
            self::assertSame($ready['pid'], $retry['pid']);
            self::assertSame($ready['identity'], $retry['identity']);
            self::assertNull($retry['errno']);
            self::assertSame($resolved, $retry['before']);
            self::assertSame($retry['after'], $this->snapshot());
            self::assertSame([], $retry['steps']);
            self::assertSame(0, $retry['closes']);
            self::assertNull($retry['active']);
            $newHolder = $retry['after']['writes'][2]['holder_id'];
            self::assertNotSame($holder, $newHolder);
            if ($commit) {
                $claimed = array_slice($retry['after']['writes'], 0, 3);
                self::assertWitness($resolved['writes'], $claimed, 'claim', $newHolder, null);
                self::assertWitness($claimed, $retry['after']['writes'], 'finish', $newHolder, (int)$open['id']);
                $finished = $retry['after']['history'][0];
                self::assertNotNull($finished['finished_at']);
                self::assertSame(143, (int)$finished['exit_code']);
                self::assertSame([array_replace($open, [
                    'finished_at' => $finished['finished_at'], 'outcome' => 'interrupted', 'exit_code' => $finished['exit_code'],
                ])], $retry['after']['history']);
                self::assertUpdateFacts(
                    $retry['facts'],
                    (int)$open['id'],
                    ['finished_at' => null, 'outcome' => null, 'exit_code' => null],
                    ['finished_at' => (int)$finished['finished_at'], 'outcome' => 'interrupted', 'exit_code' => 143],
                );
            } else {
                self::assertWitness($resolved['writes'], $retry['after']['writes'], 'claim', $newHolder, null);
                self::assertSame([], $retry['after']['history']);
                self::assertSame(self::QUIET, $retry['facts']);
            }
            $refused = new ScriptedCatalogUpdateWork();
            self::assertNull($this->executor->agent->startUpdate(CatalogUpdateRequest::manual(), $refused));
            self::assertNull($this->executor->agent->activeRun());
            self::assertSame($retry['after'], $this->snapshot());
            self::assertSame(self::QUIET, $this->executor->takeFacts());

            // The direct ORM open never installed work in the old agent.
            $this->executor->agent->onTick();
            self::assertNull($this->executor->agent->activeRun());
            self::assertSame([], $refused->steps);
            self::assertSame(0, $refused->closes);
            self::assertSame($retry['after'], $this->snapshot());
            self::assertSame(self::QUIET, $this->executor->takeFacts());
        } catch (Throwable $failure) {
            $contender->abort();
            throw $failure;
        }
        $contender->close();
    }

    private function firstAppendTimeout(bool $endBegin): void
    {
        $this->requireTransactionDiagnostics();
        self::assertSame(
            [['isolation_level' => 'READ-COMMITTED']],
            CatalogHistoryPhysicalCarrier::rows($this->primary, 'SELECT @@tx_isolation AS isolation_level'),
        );
        $blocker = $this->carrier->connectObserver($this->carrier->first);
        $staged = null;
        $eventBefore = null;
        $eventAfter = null;
        $native = null;
        $blocked = false;
        Driver::$multiQuery = function (mysqli $link, string $sql) use (
            $blocker, $endBegin, &$staged, &$eventBefore, &$eventAfter, &$native, &$blocked,
        ): bool {
            if (!str_starts_with($sql, DatabaseSql::INSERT_NOWAIT . I18nCatalogWriteEntity::getSqlTableName())) {
                return $link->multi_query($sql);
            }

            self::assertSame($this->writerIdentity, CatalogHistoryPhysicalCarrier::identity($link));
            self::assertMatchesRegularExpression('/VALUES \((?:1|\x271\x27), /', $sql);
            $eventBefore = $this->transactionEvent();
            self::assertCount(1, $eventBefore);
            self::assertSame($this->writerSession, (int)$eventBefore[0]['PROCESSLIST_ID']);
            $staged = CatalogHistoryPhysicalCarrier::snapshot($link);
            self::assertSame([], $staged['writes']);
            self::assertCount(1, $staged['history']);
            self::assertSame('built_in', $staged['history'][0]['kind']);
            self::assertSame(str_repeat('b', 64), $staged['history'][0]['catalog_fingerprint']);
            self::assertSame(self::EMPTY, $this->snapshot());
            self::assertSame(self::QUIET, $this->executor->takeFacts());

            self::assertTrue($blocker->begin_transaction());
            $blocked = true;
            self::assertTrue($blocker->query(
                "INSERT INTO hilos_i18n_catalog_write (id, operation_id, kind, history_id, holder_id)
                 VALUES (1, 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 'claim', NULL, 'cccccccccccccccccccccccccccccccc')",
            ));
            try {
                return $link->multi_query($sql);
            } catch (mysqli_sql_exception $failure) {
                $native = $failure;
                self::assertSame(LockWaitTimeoutException::MYSQL_ERROR_CODE, $failure->getCode());
                self::assertSame($this->writerIdentity, CatalogHistoryPhysicalCarrier::identity($link));
                if ($endBegin) {
                    self::assertTrue($link->rollback());
                }
                $eventAfter = $this->transactionEvent();
                throw $failure;
            }
        };
        try {
            Hilos::$db->i18nCatalogUpdates->actions->recordBuiltIn(str_repeat('b', 64), self::MOMENT);
            self::fail('The first witness INSERT must receive the native timeout.');
        } catch (LockWaitTimeoutException $failure) {
            self::assertInstanceOf(mysqli_sql_exception::class, $native);
            self::assertSame($native->getCode(), $failure->getCode());
            self::assertSame(
                DatabaseSql::INSERT_NOWAIT . I18nCatalogWriteEntity::getSqlTableName()
                    . ' (`id`, `operation_id`, `kind`, `history_id`, `holder_id`) VALUES (?, ?, ?, ?, ?)',
                $failure->getQuery(),
            );
            self::assertSame($endBegin ? [] : $eventBefore, $eventAfter);
            self::assertSame(!$endBegin, Database::isConnected());
        } finally {
            Driver::$multiQuery = null;
            if ($blocked) {
                self::assertTrue($blocker->rollback());
            }
            $blocker->close();
        }
        self::assertNotNull($staged);
        self::assertSame([], $this->transactionEvent());
        $this->assertEmptyAfterFailure();
        if ($endBegin) {
            Database::connect();
        }
        $identity = CatalogHistoryPhysicalCarrier::identity(CatalogHistoryPhysicalCarrier::primaryLink());
        $this->carrier->assertEndpoint($this->carrier->first, $identity);
        if ($endBegin) {
            self::assertNotSame($this->writerSession, (int)$identity['session_id']);
        } else {
            self::assertSame($this->writerIdentity, $identity);
        }
    }

    private function beginFailure(bool $diagnostic): void
    {
        $this->requireTransactionDiagnostics();
        $cause = new mysqli_sql_exception(
            $diagnostic ? 'Fixture discarded the BEGIN diagnostic reply' : 'Fixture discarded the native BEGIN reply',
            LostConnectionException::MYSQL_ERROR_CODE,
        );
        $begin = null;
        $beginLink = null;
        $diagnosticCalls = 0;
        $diagnosticSql = 'SELECT CAST(THREAD_ID AS CHAR), CAST(EVENT_ID AS CHAR) FROM performance_schema.events_transactions_current'
            . ' WHERE THREAD_ID = (SELECT THREAD_ID FROM performance_schema.threads WHERE PROCESSLIST_ID = CONNECTION_ID())'
            . " AND STATE = 'ACTIVE' AND END_EVENT_ID IS NULL AND AUTOCOMMIT = 'NO'";
        Driver::$begin = function (mysqli $link) use ($cause, $diagnostic, &$begin, &$beginLink): bool {
            self::assertSame($this->writerIdentity, CatalogHistoryPhysicalCarrier::identity($link));
            self::assertSame([], $this->transactionEvent());
            $before = CatalogHistoryPhysicalCarrier::queryCount($link);
            self::assertTrue($link->begin_transaction());
            self::assertSame($before + 1, CatalogHistoryPhysicalCarrier::queryCount($link));
            $begin = $this->transactionEvent();
            self::assertCount(1, $begin);
            $beginLink = $link;
            if (!$diagnostic) {
                throw $cause;
            }

            return true;
        };
        $applicationSql = [];
        $unexpectedQuerySql = [];
        Driver::$query = static function (mysqli $link, string $sql) use (&$unexpectedQuerySql): mysqli_result|bool {
            $unexpectedQuerySql[] = $sql;

            return $link->query($sql);
        };
        Driver::$multiQuery = function (mysqli $native, string $sql) use (
            $cause, $diagnosticSql, &$begin, &$beginLink, &$diagnosticCalls, &$applicationSql,
        ): bool {
            if (str_contains($sql, 'performance_schema.events_transactions_current')) {
                $diagnosticCalls++;
                self::assertSame($beginLink, $native);
                self::assertSame($diagnosticSql, $sql);
                self::assertSame($begin, $this->transactionEvent());
                $before = CatalogHistoryPhysicalCarrier::queryCount($native);
                self::assertTrue($native->multi_query($sql));
                $result = $native->store_result();
                self::assertInstanceOf(mysqli_result::class, $result);
                try {
                    self::assertSame($before + 1, CatalogHistoryPhysicalCarrier::queryCount($native));
                    self::assertSame([(string)$begin[0]['THREAD_ID'], (string)$begin[0]['EVENT_ID']], $result->fetch_row());
                } finally {
                    $result->free();
                }
                self::assertFalse($native->more_results());
                throw $cause;
            }
            $applicationSql[] = $sql;

            return $native->multi_query($sql);
        };
        try {
            Database::transaction(
                DatabaseNames::PRIMARY,
                static fn () => Hilos::$db->i18nCatalogUpdates->actions->recordBuiltIn(str_repeat('d', 64), self::MOMENT),
            );
            self::fail('The caller must receive the lost BEGIN or diagnostic reply.');
        } catch (LostConnectionException $failure) {
            self::assertSame($cause, $failure->getPrevious());
            self::assertSame($cause->getCode(), $failure->getCode());
            self::assertSame($diagnostic ? $diagnosticSql : DatabaseSql::START_TRANSACTION, $failure->getQuery());
        } finally {
            Driver::$begin = null;
            Driver::$query = null;
            Driver::$multiQuery = null;
        }
        self::assertSame($diagnostic ? 1 : 0, $diagnosticCalls);
        self::assertSame([], $unexpectedQuerySql);
        self::assertSame([], $applicationSql);
        self::assertNotNull($begin);
        self::assertFalse(Database::isConnected());
        self::assertSame([], $this->transactionEvent());
        $this->assertEmptyAfterFailure();
    }

    private function commitRefusal(bool $beforeSend): void
    {
        $holder = $this->seedWriter();
        $prefix = $this->snapshot();
        $commits = Driver::$commits;
        $cause = null;
        $held = null;
        $unread = null;
        $afterSelect = null;
        $afterDrain = null;
        $drainBatch = "SELECT 'first' AS drain_marker; SELECT missing_column_for_catalog_drain";
        $run = self::runRequest();
        if ($beforeSend) {
            Driver::$commit = function (mysqli $link) use (&$cause, &$unread, &$afterSelect, &$afterDrain): bool {
                self::assertSame($this->primary, $link);
                self::assertInstanceOf(mysqli_result::class, $unread);
                self::assertNotNull($afterDrain);
                self::assertSame($afterSelect, $afterDrain);
                self::assertSame($afterDrain, CatalogHistoryPhysicalCarrier::queryCount($link));
                try {
                    return $link->commit();
                } catch (mysqli_sql_exception $failure) {
                    $cause = $failure;
                    self::assertSame(MysqlClientErrorCode::COMMANDS_OUT_OF_SYNC->value, $failure->getCode());
                    self::assertSame($afterDrain, CatalogHistoryPhysicalCarrier::queryCount($link));
                    throw $failure;
                } finally {
                    $unread->free();
                    $unread = null;
                }
            };
        }
        try {
            Database::transaction(DatabaseNames::PRIMARY, function () use (
                $holder, $run, $beforeSend, $prefix, $drainBatch, &$held, &$unread, &$afterSelect, &$afterDrain,
            ): void {
                $held = Hilos::$db->i18nCatalogUpdates->actions->open($run, self::MOMENT, $holder);
                self::assertSame($this->writerIdentity, CatalogHistoryPhysicalCarrier::identity($this->primary));
                self::assertNotSame(
                    $this->writerSession,
                    (int)CatalogHistoryPhysicalCarrier::identity($this->observer)['session_id'],
                );
                $staged = CatalogHistoryPhysicalCarrier::snapshot($this->primary);
                self::assertSame($run->runId, $staged['history'][0]['run_id']);
                self::assertWitness($prefix['writes'], $staged['writes'], 'open', $holder, $held->id);
                self::assertSame($prefix, $this->snapshot());
                self::assertSame(self::QUIET, $this->executor->takeFacts());

                if ($beforeSend) {
                    $unread = $this->primary->query('SELECT 1 UNION ALL SELECT 2', MYSQLI_USE_RESULT);
                    self::assertInstanceOf(mysqli_result::class, $unread);
                    self::assertFalse($this->primary->more_results());
                    $afterSelect = CatalogHistoryPhysicalCarrier::queryCount($this->primary);
                    Driver::$stats = function (mysqli $link, array|false $stats) use (&$afterDrain): void {
                        self::assertSame($this->primary, $link);
                        self::assertIsArray($stats);
                        self::assertMatchesRegularExpression('/^[0-9]+$/D', $stats['com_query']);
                        $afterDrain = (int)$stats['com_query'];
                    };
                } else {
                    self::assertSame([['drain_marker' => 'first']], Database::sql($drainBatch)->rows());
                    self::assertTrue($this->primary->more_results());
                }
            });
            self::fail('The caller must receive the commit refusal.');
        } catch (DatabaseRuntimeException $failure) {
            self::assertNotInstanceOf(CatalogHistoryCommitUnknownException::class, $failure);
            if ($beforeSend) {
                self::assertSame(MysqlClientErrorCode::COMMANDS_OUT_OF_SYNC->value, $failure->getCode());
                self::assertSame(DatabaseSql::COMMIT, $failure->getQuery());
                self::assertSame($cause, $failure->getPrevious());
                self::assertNull($unread);
            } else {
                self::assertSame(1054, $failure->getCode());
                self::assertSame($drainBatch, $failure->getQuery());
                self::assertInstanceOf(mysqli_sql_exception::class, $failure->getPrevious());
                self::assertSame(1054, $failure->getPrevious()->getCode());
            }
        } finally {
            Driver::$commit = null;
            Driver::$stats = null;
            $unread?->free();
        }
        self::assertSame($commits + ($beforeSend ? 1 : 0), Driver::$commits);
        self::assertNotNull($held);
        self::assertNull($held->id);
        self::assertSame($prefix, $this->snapshot());
        self::assertSame(self::QUIET, $this->executor->takeFacts());
        self::assertFalse(Database::hasOpenTransactions());
    }

    private function mixed(bool $commit): void
    {
        $key = 'test-catalog-physical-setting';
        self::assertFalse(isset(Hilos::$db->settings[$key]), 'The mixed variant requires a free setting key.');
        $holder = $this->seedWriter();
        $setting = Hilos::$db->settings->actions->addRawForTest($key, 'string', 'before');
        $history = Hilos::$db->i18nCatalogUpdates;
        $opened = $history->actions->open(self::runRequest(), self::MOMENT, $holder);
        $id = $opened->id;
        $held = $history[$id];
        $object = $held->getObject();
        self::assertSame($opened->getObject(), $object);
        $before = $this->snapshot();
        $beforeSetting = self::setting($this->observer, $setting->id);
        self::assertSame('before', $beforeSetting['value']);
        $this->executor->takeFacts();
        $staged = null;
        $stagedSetting = null;
        $native = null;
        Driver::$commit = function (mysqli $link) use ($setting, $before, $beforeSetting, $commit, &$staged, &$stagedSetting, &$native): never {
            self::assertSame($this->writerIdentity, CatalogHistoryPhysicalCarrier::identity($link));
            $staged = CatalogHistoryPhysicalCarrier::snapshot($link);
            $stagedSetting = self::setting($link, $setting->id);
            self::assertSame($before, $this->snapshot());
            self::assertSame($beforeSetting, self::setting($this->observer, $setting->id));
            self::assertSame(self::QUIET, $this->executor->takeFacts());
            try {
                self::loseOutcome($link, $commit);
            } catch (mysqli_sql_exception $failure) {
                $native = $failure;
                throw $failure;
            }
        };
        try {
            Database::transaction(DatabaseNames::PRIMARY, static function () use ($held, $setting, $holder): void {
                self::assertTrue($held->actions->recordSources(new CatalogSourceVersions('48', null), $holder));
                $setting->actions->restoreRawForTest('string', 'after');
            });
            self::fail('The mixed group must leave pending evidence.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            self::assertNotNull($native);
            self::assertSame($native, $failure->getPrevious()->getPrevious());
            self::assertLossAtCommit($failure);
            $pending = $failure->commit;
        }

        self::assertNotNull($staged);
        self::assertSame([array_replace($before['history'][0], ['cldr_version' => '48'])], $staged['history']);
        self::assertSame(array_replace($beforeSetting, ['value' => 'after']), $stagedSetting);
        self::assertWitness($before['writes'], $staged['writes'], 'sources', $holder, $id);
        $this->assertPending($pending, $staged['writes'][2]);
        self::assertSame($commit ? $staged : $before, $this->snapshot());
        self::assertSame($commit ? $stagedSetting : $beforeSetting, self::setting($this->observer, $setting->id));
        self::assertNull($held->cldrVersion);
        self::assertSame($object, $held->getObject());
        self::assertSame('before', $setting->value);
        self::assertSame(self::QUIET, $this->executor->takeFacts());
        self::assertSame($commit, $pending->settle());
        $this->assertReplacementSession();

        $resolved = $this->snapshot();
        if ($commit) {
            self::assertSame($staged, $resolved);
            self::assertUpdateFacts($this->executor->takeFacts(), $id, ['cldr_version' => null], ['cldr_version' => '48']);
        } else {
            self::assertSame($before['history'], $resolved['history']);
            self::assertWitness($before['writes'], $resolved['writes'], 'barrier', $holder, null);
            self::assertSame($staged['writes'][2]['id'], $resolved['writes'][2]['id']);
            self::assertNotSame($staged['writes'][2]['operation_id'], $resolved['writes'][2]['operation_id']);
            self::assertSame(self::QUIET, $this->executor->takeFacts());
        }
        self::assertSame($commit ? '48' : null, $held->cldrVersion);
        self::assertSame($object, $held->getObject());
        self::assertSame($held, $history[$id]);
        $expectedSetting = $commit ? $stagedSetting : $beforeSetting;
        self::assertSame($expectedSetting, self::setting($this->observer, $setting->id));
        $settings = Hilos::$db->settings;
        $settings->getObjectCollection()->reHydrate();
        $settings->clearCache();
        self::assertSame($expectedSetting['value'], $settings[$key]->value);
        self::assertSame(self::QUIET, $this->executor->takeFacts());
        $this->assertRepeat($pending, $commit, $resolved);
        self::assertSame($expectedSetting, self::setting($this->observer, $setting->id));
    }

    private function galera(bool $beforeWrite): void
    {
        $holder = $this->seedWriter();
        $prefix = $this->snapshot();
        $contender = new CatalogHistoryContenderProcess();
        try {
            $ready = $contender->call('observe');
            self::assertNotSame(getmypid(), $ready['pid']);
            $this->carrier->assertEndpoint($this->carrier->second, $ready['identity']);
            self::assertSame($prefix, $ready['before']);
            self::assertSame($prefix, $ready['after']);
            self::assertSame(self::QUIET, $ready['facts']);

            if ($beforeWrite) {
                $winner = $this->galeraHolderRace($contender);
            } else {
                $winner = $this->galeraCommitRace($contender, $prefix, $holder);
                Database::connect();
            }

            self::assertSame($ready['pid'], $winner['pid']);
            self::assertSame($ready['identity'], $winner['identity']);
            self::assertNull($winner['errno']);
            self::assertSame($prefix, $winner['before']);
            self::assertSame([], $winner['after']['history']);
            self::assertSame(self::QUIET, $winner['facts']);
            $claim = $winner['after']['writes'][1];
            self::assertNotSame($holder, $claim['holder_id']);
            self::assertWitness($prefix['writes'], $winner['after']['writes'], 'claim', $claim['holder_id'], null);
            self::assertSame([], CatalogHistoryPhysicalCarrier::transactionEvent($this->observer, (int)$winner['identity']['session_id']));

            $fresh = CatalogHistoryPhysicalCarrier::primaryLink();
            $identity = CatalogHistoryPhysicalCarrier::identity($fresh);
            $this->carrier->assertEndpoint($this->carrier->first, $identity);
            if ($beforeWrite) {
                self::assertSame($this->writerIdentity, $identity);
            } else {
                self::assertNotSame($this->writerSession, (int)$identity['session_id']);
            }
            self::assertSame(
                CatalogHistoryPhysicalCarrier::assertCausalRead($this->observer),
                CatalogHistoryPhysicalCarrier::assertCausalRead($fresh),
            );
            self::assertSame($winner['after'], CatalogHistoryPhysicalCarrier::snapshot($fresh));

            $refused = new ScriptedCatalogUpdateWork();
            self::assertNull($this->executor->agent->startUpdate(CatalogUpdateRequest::manual(), $refused));
            $this->executor->agent->onTick();
            self::assertNull($this->executor->agent->activeRun());
            self::assertSame([], $refused->steps);
            self::assertSame(0, $refused->closes);
            self::assertSame($winner['after'], CatalogHistoryPhysicalCarrier::snapshot($fresh));
            self::assertSame($winner['after'], $this->snapshot());
            self::assertSame(self::QUIET, $this->executor->takeFacts());
            self::assertFalse(Database::hasOpenTransactions());
            $final = $contender->call('observe');
            self::assertSame(array_replace($ready, [
                'before' => $winner['after'],
                'after' => $winner['after'],
            ]), $final);
        } catch (Throwable $failure) {
            $contender->abort();
            throw $failure;
        }
        $contender->close();
    }

    private function galeraHolderRace(CatalogHistoryContenderProcess $contender): array
    {
        $oldObserver = CatalogHistoryPhysicalCarrier::identity($this->diagnostics);
        $this->carrier->assertEndpoint($this->carrier->first, $oldObserver);
        self::assertNotSame($this->writerSession, (int)$oldObserver['session_id']);
        self::assertSame(
            CatalogHistoryPhysicalCarrier::assertCausalRead($this->primary),
            CatalogHistoryPhysicalCarrier::assertCausalRead($this->diagnostics),
        );
        $winner = null;
        $subjectWrites = [];
        $unusedWork = new ScriptedCatalogUpdateWork();
        Driver::$multiQuery = function (mysqli $link, string $sql) use ($contender, &$winner, &$subjectWrites): bool {
            if ($winner === null && str_contains($sql, 'FOR UPDATE NOWAIT')
                && str_contains($sql, I18nCatalogWriteEntity::getSqlTableName())) {
                self::assertSame($this->primary, $link);
                self::assertSame($this->writerIdentity, CatalogHistoryPhysicalCarrier::identity($link));
                // The preliminary holder read passed. Confirm the new prefix before the locking read.
                $winner = $contender->call('start');
                self::assertSame($winner['after'], CatalogHistoryPhysicalCarrier::snapshot($this->diagnostics));
            }
            if (preg_match('/\b(?:INSERT INTO|UPDATE)\s+[^;]*`hilos_i18n_catalog_(?:update|write)`/i', $sql) === 1) {
                $subjectWrites[] = $sql;
            }

            return $link->multi_query($sql);
        };
        try {
            $this->executor->agent->startUpdate(CatalogUpdateRequest::manual(), $unusedWork);
            self::fail('The superseded holder must be refused before writing an open.');
        } catch (WriteNotAllowedException $failure) {
            self::assertSame('The external catalog writer has no claim on the current holder.', $failure->getMessage());
        } finally {
            Driver::$multiQuery = null;
        }
        self::assertNotNull($winner);
        self::assertSame([], $subjectWrites);
        self::assertSame([], $unusedWork->steps);
        self::assertSame(0, $unusedWork->closes);
        self::assertNull($this->executor->agent->activeRun());
        self::assertTrue(Database::isConnected());

        return $winner;
    }

    /**
     * @param CatalogHistoryContenderProcess $contender Contending process on the second Galera member
     * @param array $prefix Baseline snapshot before the race
     * @param string $holder Holder identifier staged by the first member
     * @return array Winner reply from the contending physical member
     */
    private function galeraCommitRace(CatalogHistoryContenderProcess $contender, array $prefix, string $holder): array
    {
        // This link samples local diagnostics while the old transaction still holds its locks.
        // Data snapshots use the causal observers separately.
        self::assertTrue($this->diagnostics->query('SET SESSION wsrep_sync_wait = 0'));
        $this->requireTransactionDiagnostics();
        $run = self::runRequest();
        $held = null;
        $winner = null;
        $staged = null;
        $cause = null;
        $beforeClaim = null;
        $afterCommit = null;
        Driver::$commit = function (mysqli $link) use (
            $contender, $prefix, &$winner, &$staged, &$cause, &$beforeClaim, &$afterCommit,
        ): bool {
            self::assertSame($this->primary, $link);
            self::assertSame($this->writerIdentity, CatalogHistoryPhysicalCarrier::identity($link));
            $staged = CatalogHistoryPhysicalCarrier::snapshot($link);
            $beforeClaim = CatalogHistoryPhysicalCarrier::transactionState($this->diagnostics, $this->writerSession);
            self::assertCount(1, $beforeClaim);
            self::assertSame('ACTIVE', $beforeClaim[0]['STATE']);
            self::assertNull($beforeClaim[0]['END_EVENT_ID']);
            self::assertSame($prefix, $this->snapshot());
            self::assertSame(self::QUIET, $this->executor->takeFacts());
            $winner = $contender->call('start');
            self::assertSame($winner['after'], $this->snapshot());

            try {
                return $link->commit();
            } catch (mysqli_sql_exception $failure) {
                $cause = $failure;
                try {
                    $afterCommit = CatalogHistoryPhysicalCarrier::transactionState($this->diagnostics, $this->writerSession);
                } catch (Throwable) {
                    // Preserve the native COMMIT result even when diagnostics cannot be read.
                }
                throw $failure;
            }
        };
        try {
            Database::transaction(DatabaseNames::PRIMARY, static function () use ($run, $holder, &$held): void {
                $held = Hilos::$db->i18nCatalogUpdates->actions->open($run, self::MOMENT, $holder);
            });
            self::fail('The already written open must be refused at native COMMIT.');
        } catch (DeadlockDetectedException $failure) {
            self::assertInstanceOf(mysqli_sql_exception::class, $cause);
            self::assertSame($cause, $failure->getPrevious());
            self::assertSame(DeadlockDetectedException::MYSQL_ERROR_CODE, $failure->getCode());
            self::assertSame(DatabaseSql::COMMIT, $failure->getQuery());
        } finally {
            Driver::$commit = null;
        }
        self::assertNotNull($winner);
        self::assertNotNull($held);
        self::assertNull($held->id);
        self::assertNotNull($staged);
        self::assertSame($run->runId, $staged['history'][0]['run_id']);
        self::assertWitness($prefix['writes'], $staged['writes'], 'open', $holder, (int)$staged['history'][0]['id']);
        self::assertNotSame($winner['after']['writes'][1]['operation_id'], $staged['writes'][1]['operation_id']);
        self::assertFalse(Database::isConnected());
        self::assertSame([], $this->transactionEvent());
        self::assertNotNull($beforeClaim);
        self::assertNotNull($afterCommit);
        self::assertCount(1, $afterCommit);
        self::assertSame($beforeClaim[0]['THREAD_ID'], $afterCommit[0]['THREAD_ID']);
        self::assertSame($beforeClaim[0]['EVENT_ID'], $afterCommit[0]['EVENT_ID']);
        self::assertSame('ROLLED BACK', $afterCommit[0]['STATE']);
        self::assertNotNull($afterCommit[0]['END_EVENT_ID']);

        return $winner;
    }

    private function seedWriter(): string
    {
        $this->executor->agent->onStart();
        $claimed = $this->snapshot();
        self::assertSame([], $claimed['history']);
        $holder = Hilos::$db->i18nCatalogWrites->currentHolder();
        self::assertNotNull($holder);
        self::assertWitness([], $claimed['writes'], 'claim', $holder, null);
        self::assertSame(self::QUIET, $this->executor->takeFacts());

        return $holder;
    }

    private static function runRequest(): CatalogUpdateRun
    {
        return new CatalogUpdateRun(str_repeat('a', 32), CatalogUpdateRequest::manual());
    }

    /** @return array{I18nCatalogUpdate, CatalogHistoryCommit} Held row and original unconfirmed operation */
    private function loseOpening(CatalogUpdateRun $run, string $holder): array
    {
        $held = null;
        try {
            Database::transaction(DatabaseNames::PRIMARY, static function () use ($run, $holder, &$held): void {
                $held = Hilos::$db->i18nCatalogUpdates->actions->open($run, self::MOMENT, $holder);
            });
            self::fail('The opening must lose its reply at the physical boundary.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            self::assertLossAtCommit($failure);
            self::assertInstanceOf(I18nCatalogUpdate::class, $held);

            return [$held, $failure->commit];
        }
    }

    private static function assertLossAtCommit(CatalogHistoryCommitUnknownException $failure): void
    {
        $cause = $failure->getPrevious();
        self::assertInstanceOf(LostConnectionException::class, $cause);
        self::assertSame(DatabaseSql::COMMIT, $cause->getQuery());
        self::assertSame(LostConnectionException::MYSQL_ERROR_CODE, $cause->getCode());
        self::assertInstanceOf(mysqli_sql_exception::class, $cause->getPrevious());
        self::assertSame('Fixture lost the outcome at the native COMMIT boundary', $cause->getPrevious()->getMessage());
        self::assertFalse(Database::hasOpenTransactions());
        self::assertFalse(Database::isConnected());
    }

    private static function loseOutcome(mysqli $link, bool $commit): never
    {
        if ($commit) {
            $before = CatalogHistoryPhysicalCarrier::queryCount($link);
            self::assertTrue($link->commit());
            self::assertSame($before + 1, CatalogHistoryPhysicalCarrier::queryCount($link));
        } else {
            self::assertTrue($link->rollback());
        }

        throw new mysqli_sql_exception('Fixture lost the outcome at the native COMMIT boundary', LostConnectionException::MYSQL_ERROR_CODE);
    }

    private function assertPending(CatalogHistoryCommit $pending, array $witness): void
    {
        self::assertCount(1, $pending->writes);
        $write = $pending->writes[0];
        self::assertSame((int)$witness['id'], $write->id);
        self::assertSame($witness['operation_id'], $write->operationId);
        self::assertSame($witness['kind'], $write->kind);
        self::assertSame((int)$witness['history_id'], $write->historyId);
        self::assertSame($witness['holder_id'], $write->holderId);
    }

    private function assertRepeat(CatalogHistoryCommit $pending, bool $commit, array $resolved): void
    {
        $queries = Driver::$queries;
        $commits = Driver::$commits;
        self::assertSame($commit, $pending->settle());
        self::assertSame($queries, Driver::$queries);
        self::assertSame($commits, Driver::$commits);
        self::assertSame(self::QUIET, $this->executor->takeFacts());
        self::assertSame($resolved, $this->snapshot());
    }

    private static function assertCreateFacts(array $facts, int $id, string $runId): void
    {
        foreach ([
            'reactions' => ['runId' => $runId, 'cldrVersion' => null],
            'sync' => ['run_id' => $runId, 'cldr_version' => null],
        ] as $channel => $expected) {
            self::assertCount(1, $facts[$channel]);
            $change = $facts[$channel][0];
            self::assertSame(TableMutationType::Create->value, $change['kind']);
            self::assertSame(HilosDbContext::i18nCatalogUpdates, $change['collection']);
            self::assertSame((string)$id, $change['id']);
            self::assertSame([], $change['previous']);
            foreach ($expected as $key => $value) {
                self::assertArrayHasKey($key, $change['diff']);
                self::assertSame($value, $change['diff'][$key]);
            }
        }
    }

    private static function assertUpdateFacts(array $facts, int $id, array $previous, array $diff): void
    {
        $expected = [[
            'kind' => TableMutationType::Update->value,
            'collection' => HilosDbContext::i18nCatalogUpdates,
            'id' => (string)$id,
            'previous' => $previous,
            'diff' => $diff,
        ]];
        self::assertSame($expected, $facts['reactions']);
        self::assertSame($expected, $facts['sync']);
    }

    private function assertReplacementSession(): void
    {
        $identity = CatalogHistoryPhysicalCarrier::identity(CatalogHistoryPhysicalCarrier::primaryLink());
        $this->carrier->assertEndpoint($this->carrier->first, $identity);
        self::assertNotSame($this->writerSession, (int)$identity['session_id']);
    }

    private static function assertWitness(array $prefix, array $rows, string $kind, string $holder, ?int $historyId): void
    {
        self::assertCount(count($prefix) + 1, $rows);
        self::assertSame($prefix, array_slice($rows, 0, count($prefix)));
        $write = $rows[count($prefix)];
        self::assertSame(count($rows), (int)$write['id']);
        self::assertSame($kind, $write['kind']);
        self::assertSame($holder, $write['holder_id']);
        self::assertSame($historyId, $write['history_id'] === null ? null : (int)$write['history_id']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $write['operation_id']);
        self::assertNotContains($write['operation_id'], array_column($prefix, 'operation_id'));
    }

    private function snapshot(): array
    {
        return CatalogHistoryPhysicalCarrier::snapshot($this->observer);
    }

    private static function setting(mysqli $link, int $id): array
    {
        $rows = CatalogHistoryPhysicalCarrier::rows($link, 'SELECT * FROM hilos_setting WHERE id = ' . $id);
        self::assertCount(1, $rows);

        return $rows[0];
    }

    private function transactionEvent(): array
    {
        return CatalogHistoryPhysicalCarrier::transactionEvent($this->diagnostics, $this->writerSession);
    }

    private function requireTransactionDiagnostics(): void
    {
        $instrument = CatalogHistoryPhysicalCarrier::rows(
            $this->diagnostics,
            "SELECT ENABLED FROM performance_schema.setup_instruments WHERE NAME = 'transaction'",
        );
        self::assertSame([['ENABLED' => 'YES']], $instrument);
        $consumer = CatalogHistoryPhysicalCarrier::rows(
            $this->diagnostics,
            "SELECT ENABLED FROM performance_schema.setup_consumers WHERE NAME = 'events_transactions_current'",
        );
        self::assertSame([['ENABLED' => 'YES']], $consumer);
    }

    private function assertEmptyAfterFailure(): void
    {
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame(self::EMPTY, $this->snapshot());
        self::assertSame(self::QUIET, $this->executor->takeFacts());
    }
}
