<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsLossReason;
use Hilos\Core\Analytics\AnalyticsPageView;
use Hilos\Core\Analytics\AnalyticsPageViewKind;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsVisitFactReader;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\SqlRuntime\DuplicateEntryException;

final class AnalyticsVisitInputIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    private const int PEER = 2;
    private const string NODE = 'west';
    private const string ACTION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string OTHER_ACTION = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string PAGE = 'cccccccccccccccccccccccccccccccc';
    private const string OTHER_PAGE = 'dddddddddddddddddddddddddddddddd';
    private const string RUN = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

    /** A replay, even by a writer with an empty cache, contributes no new work. */
    public function testInputsBelongToTheCommittedReceiptAndOnlyToItsFirstLoad(): void
    {
        $loader = new AnalyticsJournalLoader(new AnalyticsStore());
        $this->assertFile('empty', [], [], $loader);
        self::assertSame([], Database::sql('SELECT * FROM hilos_analytics_visit_input')->rows());
        $records = [
            AnalyticsJournalRecord::wsConnectionAttach('one', 'first', null, null, 50),
            AnalyticsJournalRecord::wsConnectionOpen('one', null, 10),
            AnalyticsJournalRecord::browserSessionIdentity('first', 'account', '42', 60),
            AnalyticsJournalRecord::loss(AnalyticsLossReason::RESTORE, 2, 20, 30),
        ];
        $this->assertFile('file', $records, [['session', 1, null, null]], $loader);
        $guard = Database::sql('SELECT * FROM hilos_analytics_visit_input WHERE id = 1')->row();
        self::assertSame('guard', $guard['kind']);
        self::assertSame([null, null, null, null], array_slice(array_values($guard), 2));
        $inputs = Database::sql('SELECT * FROM hilos_analytics_visit_input ORDER BY id')->rows();
        self::assertCount(2, $inputs);
        $repeat = new AnalyticsJournalLoader(new AnalyticsStore())->load(
            self::NODE, 'file', array_map(AnalyticsJournalRecord::encode(...), $records),
        );
        self::assertTrue($repeat->alreadyLoaded);
        self::assertNull($repeat->visitInputId);
        $this->assertFile('legacy', [], [], node: '');
        $legacy = $loader->load(self::NODE, 'legacy', [
            AnalyticsJournalRecord::encode(AnalyticsJournalRecord::journal('', 10)),
            AnalyticsJournalRecord::encode(AnalyticsJournalRecord::wsRunEnd(self::RUN, 90)),
        ]);
        self::assertTrue($legacy->alreadyLoaded);
        self::assertNull($legacy->visitInputId);
        $this->assertFile('unchanged', array_slice($records, 0, 3), [], $loader);
        self::assertSame($inputs, Database::sql('SELECT * FROM hilos_analytics_visit_input ORDER BY id')->rows());
        self::assertSame(1, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_loss')->field('n'));

        $this->assertFile('identity', [AnalyticsJournalRecord::browserSessionIdentity('first', 'account', '53', 40)],
            [['session', 1, null, null]]);
        $this->assertFile('boundary', [AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
            'first', 53, null, 7, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, 30,
        ))], [['session', 1, null, null]]);
        $this->assertFile('refresh', [AnalyticsJournalRecord::wsConnectionAttach('one', 'first', null, null, 61)],
            [['session', 1, null, null]]);

        Database::sql('DELETE FROM hilos_analytics_visit_input');
        $this->assertFile('restored', [AnalyticsJournalRecord::wsConnectionClose('one', 71)], [['session', 1, null, null]]);
        self::assertSame('guard', Database::sql('SELECT kind FROM hilos_analytics_visit_input WHERE id = 1')->field('kind'));
    }

    /** The second insert fails after a full portion, a loss, fresh session ids and the receipt. */
    public function testRollbackDropsTheWholeBatchAndRetryKeepsRealIdsAcrossGaps(): void
    {
        $loader = new AnalyticsJournalLoader(new AnalyticsStore());
        $records = [AnalyticsJournalRecord::loss(AnalyticsLossReason::RESTORE, 3, 5, 6)];
        for ($i = 0; $i < AnalyticsStore::FACT_PORTION_ROWS; $i++) {
            $records[] = AnalyticsJournalRecord::wsConnectionAttach("socket-$i", "token-$i", null, null, 20);
        }
        $records[] = AnalyticsJournalRecord::wsRunEnd(self::RUN, 90);
        $lines = array_map(AnalyticsJournalRecord::encode(...), $records);
        Database::sql("ALTER TABLE hilos_analytics_visit_input ADD CONSTRAINT hold_run CHECK (kind <> 'run')");
        try {
            $loader->load(self::NODE, 'interrupted', $lines);
            self::fail('The second portion must reach the temporary constraint');
        } catch (DatabaseRuntimeException $failure) {
            self::assertStringContainsString('hold_run', $failure->getMysqlErrorMessage());
        } finally {
            Database::sql('ALTER TABLE hilos_analytics_visit_input DROP CONSTRAINT hold_run');
        }
        foreach (['visit_input', 'journal_file', 'browser_session', 'ws_connection', 'ws_run_end', 'loss'] as $table) {
            self::assertSame([], Database::sql("SELECT * FROM hilos_analytics_{$table}")->rows(), $table);
        }
        $this->assertFile('unrelated', [], [], $loader);
        $retry = $loader->load(self::NODE, 'interrupted', $lines);
        self::assertSame([], $retry->skipped);
        $inputs = Database::sql(
            'SELECT i.id, i.kind, b.session_token, r.ended_by_ts FROM hilos_analytics_visit_input i
             JOIN hilos_analytics_journal_file f ON f.id = i.file_id
             LEFT JOIN hilos_analytics_browser_session b ON b.id = i.browser_session_id
             LEFT JOIN hilos_analytics_ws_run_end r ON r.id = i.run_end_id
             WHERE f.file_name = ? ORDER BY i.id',
            ['interrupted'],
        )->rows();
        self::assertCount(AnalyticsStore::FACT_PORTION_ROWS + 1, $inputs);
        self::assertGreaterThan(AnalyticsStore::FACT_PORTION_ROWS, (int)$inputs[0]['id']);
        $last = array_pop($inputs);
        self::assertSame((int)$last['id'], $retry->visitInputId);
        self::assertSame('run', $last['kind']);
        self::assertSame(90, (int)$last['ended_by_ts']);
        self::assertSame(array_map(static fn (int $i): string => "token-$i", range(0, AnalyticsStore::FACT_PORTION_ROWS - 1)),
            array_column($inputs, 'session_token'));
        self::assertNull($loader->load(self::NODE, 'interrupted', $lines)->visitInputId);
        self::assertSame(1, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_loss')->field('n'));
    }

    /** Neither an earlier attempt nor a later actor needs to advance the connection's presence. */
    public function testActorOnEitherSideOfTheAttemptAndAConflictWakeTheStoredConnection(): void
    {
        $session = [['session', 1, null, null]];
        $this->assertFile('attached', [
            AnalyticsJournalRecord::wsConnectionOpen('one', null, 100),
            AnalyticsJournalRecord::wsConnectionAttach('one', 'first', null, null, 100),
        ], $session);
        $actor = AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(self::ACTION, AnalyticsActionActorKind::Account, 42, null, 21));
        $attempt = AnalyticsJournalRecord::userAction(self::ACTION, 'one', self::PAGE, 'send', null, 20);
        $this->assertFile('actor', [$actor], []);
        $this->assertFile('attempt', [$attempt], $session);
        $this->assertFile('repeat', [$actor, $attempt], []);
        $reader = new AnalyticsVisitFactReader();
        self::assertSame(42, $reader->actions(1)->facts[0]->participant->userId);
        self::assertFalse($reader->actions(1)->facts[0]->hasPageMatch);
        $this->assertFile('later-page', [AnalyticsJournalRecord::pageSessionOpen(self::OTHER_PAGE, 'one', 'next', null, 30)], $session);
        $captured = AnalyticsJournalRecord::pageSessionOpen(self::PAGE, 'one', 'previous', null, 10);
        $this->assertFile('captured-page', [$captured], $session);
        self::assertSame('previous', $reader->actions(1)->facts[0]->pageName);
        Database::sql('UPDATE hilos_analytics_user_action SET page_session_id = NULL WHERE action_key = UNHEX(?)', [self::ACTION]);
        $this->assertFile('link', [$captured], $session);
        self::assertNotNull(Database::sql('SELECT page_session_id FROM hilos_analytics_user_action')->field('page_session_id'));
        $this->assertFile('linked', [$captured], []);

        $this->assertFile('other-attempt', [
            AnalyticsJournalRecord::userAction(self::OTHER_ACTION, 'one', null, 'edit', null, 30),
        ], $session);
        $late = AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(self::OTHER_ACTION, AnalyticsActionActorKind::Guest, null, null, 32));
        $this->assertFile('late', [$late], $session);
        self::assertSame(AnalyticsActionActorKind::Guest, $reader->actions(1)->facts[1]->participant->kind);
        $conflict = AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
            self::OTHER_ACTION, AnalyticsActionActorKind::Account, 42, null, 35,
        ));
        $this->assertFile('conflict', [$conflict], $session);
        self::assertTrue($reader->actions(1)->facts[1]->hasActorConflict);
        $this->assertFile('settled', [$late, $conflict], []);
    }

    /** A mixed insert marks the new view alone even when other subscriptions occur in the same portion. */
    public function testViewsBeforeAndAfterTheSubscriptionAndChangesFromAnInternalFlush(): void
    {
        $first = [['session', 1, null, null]];
        $second = [['session', 2, null, null]];
        $this->assertFile('attached', [
            AnalyticsJournalRecord::wsConnectionOpen('one', null, 100),
            AnalyticsJournalRecord::wsConnectionAttach('one', 'first', null, null, 100),
            AnalyticsJournalRecord::wsConnectionOpen('two', null, 100),
            AnalyticsJournalRecord::wsConnectionAttach('two', 'second', null, null, 100),
            AnalyticsJournalRecord::pageSessionOpen(self::OTHER_PAGE, 'two', 'second', null, 10),
        ], [...$first, ...$second]);
        $early = AnalyticsJournalRecord::pageSessionUpdate(self::PAGE, null, 20, new AnalyticsPageView(self::PAGE, AnalyticsPageViewKind::Change, 1));
        $this->assertFile('orphan', [$early], []);
        $this->assertFile('opening', [AnalyticsJournalRecord::pageSessionOpen(self::PAGE, 'one', 'first', null, 10)], $first);
        self::assertSame([1], array_column(new AnalyticsVisitFactReader()->views(1)->facts, 'viewNo'));
        $late = AnalyticsJournalRecord::pageSessionUpdate(self::OTHER_PAGE, null, 21,
            new AnalyticsPageView(self::OTHER_PAGE, AnalyticsPageViewKind::Change, 1));
        $this->assertFile('mixed', [$early, $late, $early], $second);
        $this->assertFile('same', [$early, $late], []);
        $this->assertFile('legacy', [AnalyticsJournalRecord::pageSessionUpdate(self::PAGE, ['tab' => 3], 40)], $first);
        $this->assertFile('settle', [$early], $first);
        $this->assertFile('settled', [$early], []);
        $this->assertFile('close', [AnalyticsJournalRecord::pageSessionClose(self::PAGE, 50)], $first);
        $this->assertFile('again', [AnalyticsJournalRecord::pageSessionClose(self::PAGE, 60)], []);

        // Only the first flush sees the raised presence of the first session.
        $portion = [AnalyticsJournalRecord::wsConnectionIpChange('one', '192.0.2.4', 120)];
        for ($number = 2; $number <= AnalyticsStore::FACT_PORTION_ROWS + 1; $number++) {
            $portion[] = AnalyticsJournalRecord::pageSessionUpdate(self::OTHER_PAGE, null, 30,
                new AnalyticsPageView(self::OTHER_PAGE, AnalyticsPageViewKind::Change, $number));
        }
        $this->assertFile('portions', [...$portion, $early], [...$first, ...$second]);
        self::assertSame(AnalyticsStore::FACT_PORTION_ROWS + 1, (int)Database::sql(
            'SELECT COUNT(*) AS n FROM hilos_analytics_page_view WHERE page_key = UNHEX(?)', [self::OTHER_PAGE],
        )->field('n'));
    }

    /** A move keeps two live sessions. A rotation in place and two successive merges have distinct meanings. */
    public function testLateAttachmentOpeningPresenceAndBothSidesOfSessionChanges(): void
    {
        $first = [['session', 1, null, null]];
        $this->assertFile('orphan', [
            AnalyticsJournalRecord::wsConnectionOpen('one', null, 10),
            AnalyticsJournalRecord::userAction(self::ACTION, 'one', null, 'edit', null, 20),
        ], []);
        $this->assertFile('identity', [AnalyticsJournalRecord::browserSessionIdentity('first', 'account', '42', 60)], $first);
        $this->assertFile('late', [AnalyticsJournalRecord::wsConnectionAttach('one', 'first', null, null, 15)], $first);
        self::assertSame(self::ACTION, new AnalyticsVisitFactReader()->actions(1)->facts[0]->actionKey);
        $this->assertFile('before-opening', [AnalyticsJournalRecord::wsConnectionAttach('two', 'second', null, null, 60)],
            [['session', 2, null, null]]);
        $opening = AnalyticsJournalRecord::wsConnectionOpen('two', null, 40);
        $this->assertFile('opening', [$opening], [['session', 2, null, null]]);
        $run = AnalyticsJournalRecord::wsConnectionOpen('two', null, 40, self::RUN);
        $this->assertFile('run-key', [$run], [['session', 2, null, null]]);
        $this->assertFile('repeated', [$run], []);
        $this->assertFile('presence', [
            AnalyticsJournalRecord::wsConnectionIpChange('one', '192.0.2.1', 21),
            AnalyticsJournalRecord::wsConnectionIpChange('two', '192.0.2.2', 30),
        ], $first);
        $this->assertFile('stale', [AnalyticsJournalRecord::wsConnectionIpChange('one', '192.0.2.1', 20)], []);
        $close = AnalyticsJournalRecord::wsConnectionClose('one', 42);
        $this->assertFile('other-node', [$close], [], node: 'east');
        $this->assertFile('closed', [$close], $first);
        $this->assertFile('same-close', [$close], []);
        $move = AnalyticsJournalRecord::wsConnectionAttach('one', 'second', null, null, 35);
        $this->assertFile('move', [$move, $move], [['move', 1, 2, null]]);
        self::assertSame(self::ACTION, new AnalyticsVisitFactReader()->actions(2)->facts[0]->actionKey);

        $this->assertFile('rotate', [AnalyticsJournalRecord::browserSessionRename('first', 'rotated', 55)], $first);
        $this->assertFile('third', [AnalyticsJournalRecord::wsConnectionAttach('three', 'third', null, null, 50)],
            [['session', 3, null, null]]);
        $this->assertFile('chain', [
            AnalyticsJournalRecord::browserSessionRename('rotated', 'second', 65),
            AnalyticsJournalRecord::browserSessionRename('second', 'third', 70),
        ], [['merge', 1, 2, null], ['merge', 2, 3, null]]);
        self::assertSame(['third'], array_column(
            Database::sql('SELECT session_token FROM hilos_analytics_browser_session')->rows(), 'session_token',
        ));
        self::assertSame(self::ACTION, new AnalyticsVisitFactReader()->actions(3)->facts[0]->actionKey);
    }

    /** A launch with more than one portion of connections still produces one input per changed end. */
    public function testRunEndUsesItsOwnIdAndOnlyAnEarlierCorrectionAddsWork(): void
    {
        $connections = [];
        for ($i = 0; $i <= AnalyticsStore::FACT_PORTION_ROWS; $i++) {
            $connections[] = AnalyticsJournalRecord::wsConnectionOpen("socket-$i", null, 10, self::RUN);
            $connections[] = AnalyticsJournalRecord::wsConnectionAttach("socket-$i", 'one', null, null, 11);
        }
        $this->assertFile('connections', $connections, [['session', 1, null, null]]);
        self::assertSame(AnalyticsStore::FACT_PORTION_ROWS + 1, (int)Database::sql(
            'SELECT COUNT(*) AS n FROM hilos_analytics_ws_connection WHERE run_key = UNHEX(?) AND browser_session_id = 1', [self::RUN],
        )->field('n'));
        $end = AnalyticsJournalRecord::wsRunEnd(self::RUN, 90);
        $this->assertFile('end', [$end, AnalyticsJournalRecord::wsRunEnd(self::RUN, 80)], [['run', null, null, 1]]);
        $this->assertFile('later', [$end, AnalyticsJournalRecord::wsRunEnd(self::RUN, 80)], []);
        $this->assertFile('earlier', [AnalyticsJournalRecord::wsRunEnd(self::RUN, 60)], [['run', null, null, 1]]);
        self::assertSame(60, (int)Database::sql('SELECT ended_by_ts FROM hilos_analytics_ws_run_end WHERE id = 1')->field('ended_by_ts'));
    }

    /** The peer cannot take the guard or see the first input until its primary transaction commits. */
    public function testWriterOrderAndACompetingReceiptOnTwoConnections(): void
    {
        $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Database::configure(self::PEER, $primary->host, $primary->user, $primary->password,
            $primary->database, $primary->port, $primary->charset, $primary->socket);
        Database::connect(self::PEER);
        $store = new AnalyticsStore();
        $this->assertFile('seed', [AnalyticsJournalRecord::wsRunEnd(self::RUN, 120)], [['run', null, null, 1]]);
        Database::transactionStart();
        $store->beginStaging();
        try {
            $store->recordWsRunEnd(self::NODE, self::RUN, 90);
            $this->assertGuardLocked();
            $fileId = $store->markFileLoaded(self::NODE, 'earlier', 1, 140);
            $inputId = $store->writeVisitInputs($fileId);
            self::assertGreaterThan(1, $inputId);
            self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_input WHERE id = ?', [$inputId], index: self::PEER)->rows());
            $this->assertGuardLocked();
            Database::transactionCommit();
            $store->commitStaging();
        } finally {
            Database::transactionRollback();
        }
        self::assertSame(1, (int)Database::sql(
            'SELECT id FROM hilos_analytics_visit_input WHERE id = 1 FOR UPDATE NOWAIT', index: self::PEER,
        )->field('id'));
        self::assertSame($inputId, (int)Database::sql(
            'SELECT id FROM hilos_analytics_visit_input WHERE file_id = ?', [$fileId], index: self::PEER,
        )->field('id'));

        // Both readers missed the receipt. The other writer commits between the check and the insert.
        $event = new AnalyticsPersonEvent('race', 42, null, 7, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, 30);
        $lines = array_map(AnalyticsJournalRecord::encode(...), [
            AnalyticsJournalRecord::loss(AnalyticsLossReason::RESTORE, 1, 10, 20),
            AnalyticsJournalRecord::personEvent($event),
        ]);
        $loader = new AnalyticsJournalLoader(new AnalyticsStore());
        Database::useConnection(self::PEER);
        Database::transactionStart(self::PEER);
        try {
            self::assertFalse($store->isFileLoaded(self::NODE, 'race'));
            $won = $loader->load(self::NODE, 'race', $lines);
            self::assertSame(self::PEER, Database::getCurrentIndex());
            self::assertGreaterThan($inputId, $won->visitInputId);
        } finally {
            Database::transactionRollback(self::PEER);
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        }
        Database::transactionStart();
        $store->beginStaging();
        try {
            $store->insertLoss(self::NODE, AnalyticsLossReason::RESTORE->value, 1, 10, 20);
            $this->assertGuardLocked();
            $store->insertPersonEvent($event);
            $store->markFileLoaded(self::NODE, 'race', 2, 150);
            self::fail('The duplicate receipt must abort the losing load');
        } catch (DuplicateEntryException) {
            $store->discardStaging();
        } finally {
            Database::transactionRollback();
        }
        self::assertCount(1, Database::sql('SELECT * FROM hilos_analytics_loss')->rows());
        self::assertCount(1, Database::sql('SELECT * FROM hilos_analytics_person_event')->rows());
        self::assertSame(3, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_input WHERE id > 1')->field('n'));
        self::assertNull(new AnalyticsJournalLoader($store)->load(self::NODE, 'race', $lines)->visitInputId);
    }

    /** A concurrent lock attempt must fail immediately, even before the batch allocates its first id. */
    private function assertGuardLocked(): void
    {
        try {
            Database::sql('SELECT id FROM hilos_analytics_visit_input WHERE id = 1 FOR UPDATE NOWAIT', index: self::PEER);
            self::fail('The second writer acquired the guard before the first committed');
        } catch (DatabaseRuntimeException $failure) {
            self::assertSame(1205, $failure->getMysqlErrorCode());
        }
    }

    /**
     * @param string $file New journal file
     * @param list<array<string, mixed>> $records Source records
     * @param list<array{string, ?int, ?int, ?int}> $expected Reason and the three possible references in insert order
     * @param ?AnalyticsJournalLoader $loader Writer to reuse across files
     * @param string $node Source node
     */
    private function assertFile(
        string $file,
        array $records,
        array $expected,
        ?AnalyticsJournalLoader $loader = null,
        string $node = self::NODE,
    ): void {
        $outcome = ($loader ?? new AnalyticsJournalLoader(new AnalyticsStore()))->load(
            $node, $file, array_map(AnalyticsJournalRecord::encode(...), $records),
        );
        self::assertFalse($outcome->alreadyLoaded, $file);
        self::assertSame([], $outcome->skipped, $file);
        $inputs = Database::sql(
            'SELECT i.* FROM hilos_analytics_visit_input i JOIN hilos_analytics_journal_file f ON f.id = i.file_id
             WHERE f.node_id = ? AND f.file_name = ? ORDER BY i.id',
            [$node, $file],
        )->rows();
        $actual = [];
        $lastId = null;
        foreach ($inputs as $row) {
            $lastId = (int)$row['id'];
            self::assertGreaterThan(1, $lastId);
            $actual[] = [
                $row['kind'],
                $row['browser_session_id'] === null ? null : (int)$row['browser_session_id'],
                $row['target_session_id'] === null ? null : (int)$row['target_session_id'],
                $row['run_end_id'] === null ? null : (int)$row['run_end_id'],
            ];
        }
        self::assertSame($expected, $actual, $file);
        self::assertSame($lastId, $outcome->visitInputId, $file);
    }
}
