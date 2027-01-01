<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceMirrorSubscriberInterface;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ConnectionReadBoundary;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Exception\SqlRuntime\LostConnectionException;
use Hilos\Database\Schema\Schema;
use Hilos\Database\View\Item\I18nCatalogUpdate;
use Hilos\Hilos;
use Hilos\I18n\Update\CatalogSourceVersions;
use Hilos\I18n\Update\CatalogUpdateKind;
use Hilos\I18n\Update\CatalogUpdateOutcome;
use Hilos\I18n\Update\CatalogUpdateRequest;
use Hilos\I18n\Update\CatalogUpdateRun;
use Hilos\Testing\IntegrationTest;
use ReflectionProperty;

/** Installs both history tables and mounts their writer context before the managed rollback scope. */
abstract class I18nCatalogUpdateHistoryEnvironment extends StubTablesRollbackEnvironment
{
    private const string WRITER = 'catalog-history-writer';
    protected const string HOLDER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private ?int $writerToken = null;

    protected function prepareIntegrationEnvironment(): void
    {
        parent::prepareIntegrationEnvironment();
        $this->createStubTables('hilos_i18n_catalog_update', 'hilos_i18n_catalog_write');
        Schema::reset();
        Schema::initialize();
        TruthSourceRegistry::register(HilosDbContext::i18nCatalogUpdates, TruthSourceKeys::all(), self::WRITER);
        TruthSourceRegistry::registerCreate(HilosDbContext::i18nCatalogWrites, self::WRITER);
        $this->writerToken = ExecutionContext::push(new ExecutionFrame(agentId: self::WRITER));
    }

    protected function releaseIntegrationEnvironment(): void
    {
        try {
            TruthSourceRegistry::unregisterAgent(self::WRITER);
            if ($this->writerToken !== null) {
                ExecutionContext::pop($this->writerToken);
            }
        } finally {
            parent::releaseIntegrationEnvironment();
        }
    }
}

/** Storage contract for the mounted catalog update history. */
#[IntegrationTest]
final class I18nCatalogUpdateHistoryIntegrationTest extends I18nCatalogUpdateHistoryEnvironment
{
    private const string ADDER = 'catalog-history-adder';
    private const int START = 1_798_000_000_123;

    protected function setUpInTransaction(): void
    {
        self::assertTrue(Hilos::$db->i18nCatalogWrites->actions->claim(null, self::HOLDER));
    }

    public function testOpenStoresTheRequestBeforeAnySourcesOrOutcome(): void
    {
        $run = new CatalogUpdateRun(str_repeat('a', 32), CatalogUpdateRequest::manual(countries: false));
        $opened = Hilos::$db->i18nCatalogUpdates->actions->open($run, self::START, self::HOLDER);

        $stored = self::stored($opened);
        self::assertSame('external', $stored['kind']);
        self::assertSame($run->runId, $stored['run_id']);
        self::assertSame('manual', $stored['trigger']);
        self::assertSame('1', (string)$stored['names']);
        self::assertSame('0', (string)$stored['countries']);
        self::assertSame('1', (string)$stored['flags']);
        self::assertSame(self::START, (int)$stored['started_at']);
        foreach (['cldr_version', 'flag_icons_version', 'catalog_fingerprint', 'finished_at', 'outcome', 'exit_code'] as $column) {
            self::assertNull($stored[$column], $column);
        }
        self::assertSame($opened->id, Hilos::$db->i18nCatalogUpdates->openAttempts()->first()?->id);
        self::assertNull(Hilos::$db->i18nCatalogUpdates->lastFinishedAttempt());
    }

    public function testEachOutcomeClosesAnAttemptExactlyOnce(): void
    {
        $finishedAt = self::START + 100;
        $rows = self::storedRows();
        self::assertSame([], $rows);
        $writes = self::storedWrites();
        self::assertSame(['claim'], array_column($writes, 'kind'));
        self::assertSame(self::HOLDER, $writes[0]['holder_id']);
        self::assertNull($writes[0]['history_id']);
        foreach ([
            [CatalogUpdateOutcome::Succeeded, 0],
            [CatalogUpdateOutcome::Failed, 1],
            [CatalogUpdateOutcome::Stopped, 130],
            [CatalogUpdateOutcome::Interrupted, 143],
        ] as $sequence => [$outcome, $exitCode]) {
            $attempt = self::openAttempt($sequence);
            $open = self::stored($attempt);
            self::assertSame($attempt->runId, $open['run_id']);
            self::assertNull($open['finished_at']);
            self::assertSame([...$rows, $open], self::storedRows());
            $writes = self::assertWitnessAppended($writes, 'open', self::HOLDER, $attempt->id);
            self::assertSame($exitCode, $outcome->exitCode());
            self::assertTrue($attempt->actions->finish($outcome, $exitCode, $finishedAt, self::HOLDER));

            $stored = self::stored($attempt);
            self::assertSame($outcome->value, $stored['outcome']);
            self::assertSame($exitCode, (int)$stored['exit_code']);
            self::assertSame($finishedAt, (int)$stored['finished_at']);
            self::assertSame($outcome, $attempt->outcome);
            self::assertSame($finishedAt, $attempt->finishedAt);
            $rows[] = array_replace($open, [
                'outcome' => $outcome->value,
                'exit_code' => $stored['exit_code'],
                'finished_at' => $stored['finished_at'],
            ]);
            self::assertSame($rows, self::storedRows());
            $writes = self::assertWitnessAppended($writes, 'finish', self::HOLDER, $attempt->id);

            self::assertFalse($attempt->actions->finish(CatalogUpdateOutcome::Failed, 17, $finishedAt + 1, self::HOLDER));
            self::assertSame($rows, self::storedRows());
            self::assertSame($writes, self::storedWrites());
        }
        self::assertNull(Hilos::$db->i18nCatalogUpdates->openAttempts()->first());
    }

    public function testTheOpenWriteRefusesAHolderThatWasReplaced(): void
    {
        $before = self::storedRows();
        $beforeClaim = self::storedWrites();
        self::assertSame(self::HOLDER, Hilos::$db->i18nCatalogWrites->currentHolder());
        $replacement = str_repeat('b', 32);
        self::assertTrue(Hilos::$db->i18nCatalogWrites->actions->claim(self::HOLDER, $replacement));
        $claimed = self::assertWitnessAppended($beforeClaim, 'claim', $replacement, null);
        self::assertSame($before, self::storedRows());

        try {
            self::openAttempt(1);
            self::fail('Opening with the previous holder must be refused at the write.');
        } catch (WriteNotAllowedException $failure) {
            self::assertSame('The external catalog writer has no claim on the current holder.', $failure->getMessage());
        }
        self::assertSame($before, self::storedRows());
        self::assertSame($claimed, self::storedWrites());

        $run = new CatalogUpdateRun(str_repeat('c', 32), CatalogUpdateRequest::scheduled());
        $attempt = Hilos::$db->i18nCatalogUpdates->actions->open($run, self::START, $replacement);
        $opened = self::stored($attempt);
        self::assertSame($run->runId, $opened['run_id']);
        self::assertNull($opened['finished_at']);
        self::assertSame([...$before, $opened], self::storedRows());
        self::assertWitnessAppended($claimed, 'open', $replacement, $attempt->id);
    }

    public function testLateFinishOfAnOlderAttemptLeavesTheNewAttemptOpen(): void
    {
        $older = self::openAttempt(1);
        $newer = self::openAttempt(2, self::START + 10);
        self::assertNotSame($older->id, $newer->id);
        $newerBefore = self::stored($newer);

        $otherView = new FrameworkRollbackDbContext();
        $otherView->configure();
        $olderForFinish = $otherView->i18nCatalogUpdates[$older->id];
        self::assertTrue($olderForFinish->actions->finish(CatalogUpdateOutcome::Interrupted, 143, self::START + 20, self::HOLDER));
        $olderAfter = self::stored($older);
        self::assertSame('interrupted', $olderAfter['outcome']);
        self::assertNull($older->finishedAt);
        self::assertFalse($older->actions->finish(CatalogUpdateOutcome::Succeeded, 0, self::START + 30, self::HOLDER));
        self::assertSame(self::START + 20, $older->finishedAt);
        self::assertSame($olderAfter, self::stored($older));
        self::assertSame($newerBefore, self::stored($newer));
        self::assertNull($newerBefore['finished_at']);
        self::assertSame($newer->id, Hilos::$db->i18nCatalogUpdates->openAttempts()->first()?->id);
    }

    public function testSourcesPersistWhileOpenAndStayFixedAfterFinish(): void
    {
        $attempt = self::openAttempt(1);
        self::assertTrue($attempt->actions->recordSources(new CatalogSourceVersions('48', null), self::HOLDER));
        $partial = self::stored($attempt);
        self::assertSame('48', $partial['cldr_version']);
        self::assertNull($partial['flag_icons_version']);
        self::assertNull($partial['finished_at']);

        $versions = new CatalogSourceVersions('48', '7.5.0');
        Database::transactionStart();
        try {
            self::assertTrue($attempt->actions->recordSources($versions, self::HOLDER));
            self::assertTrue($attempt->actions->finish(CatalogUpdateOutcome::Stopped, 130, self::START + 10, self::HOLDER));
            self::assertSame('7.5.0', $attempt->flagIconsVersion);
            self::assertSame(CatalogUpdateOutcome::Stopped, $attempt->outcome);
        } finally {
            Database::transactionRollback();
        }
        self::assertSame($partial, self::stored($attempt));
        self::assertNull($attempt->flagIconsVersion);
        self::assertNull($attempt->outcome);

        self::assertTrue($attempt->actions->recordSources($versions, self::HOLDER));
        $complete = self::stored($attempt);
        self::assertSame('48', $complete['cldr_version']);
        self::assertSame('7.5.0', $complete['flag_icons_version']);
        self::assertSame('7.5.0', $attempt->flagIconsVersion);
        self::assertTrue($attempt->actions->recordSources($versions, self::HOLDER));
        self::assertSame($complete, self::stored($attempt));

        self::assertTrue($attempt->actions->finish(CatalogUpdateOutcome::Stopped, 130, self::START + 10, self::HOLDER));
        $closed = self::stored($attempt);
        self::assertSame('48', $closed['cldr_version']);
        self::assertSame('7.5.0', $closed['flag_icons_version']);
        self::assertFalse($attempt->actions->recordSources($versions, self::HOLDER));
        self::assertFalse($attempt->actions->recordSources(new CatalogSourceVersions(null, '8.0.0'), self::HOLDER));
        self::assertSame($closed, self::stored($attempt));
        $writes = Database::sql('SELECT * FROM hilos_i18n_catalog_write ORDER BY id')->rows();
        self::assertSame(['claim', 'open', 'sources', 'sources', 'finish'], array_column($writes, 'kind'));
        self::assertSame([1, 2, 3, 4, 5], array_map('intval', array_column($writes, 'id')));
        self::assertCount(5, array_unique(array_column($writes, 'operation_id')));
        self::assertSame(array_fill(0, 5, self::HOLDER), array_column($writes, 'holder_id'));
        self::assertNull($writes[0]['history_id']);
        foreach (array_slice($writes, 1) as $write) {
            self::assertSame($attempt->id, (int)$write['history_id']);
        }
    }

    public function testDeniedReadLeavesHistoryUnchangedAndRetryAnnouncesTheStoredChangesOnce(): void
    {
        $attempt = self::openAttempt(1);
        $index = Database::getCurrentIndex();
        $versions = new CatalogSourceVersions('48', null);
        $failure = new LostConnectionException('The history read cannot reach the database');
        $boundary = new ConnectionReadBoundary();
        try {
            $boundary->observe(static fn (): never => throw $failure);
        } catch (LostConnectionException $caught) {
            self::assertSame($failure, $caught);
        }

        $mirror = new class implements SourceMirrorSubscriberInterface {
            /** @var list<SourceChange> */
            public array $updates = [];

            public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
            {
                if ($change->sourceKey === HilosDbContext::i18nCatalogUpdates && $change->mutationType === TableMutationType::Update) {
                    $this->updates[] = $change;
                }
            }
        };
        $subscribers = new ReflectionProperty(SourceChangeBus::class, 'mirrors');
        $previousSubscribers = $subscribers->getValue();
        SourceChangeBus::subscribe($mirror);
        $before = self::storedRows();
        $writes = self::storedWrites();
        try {
            try {
                Database::withSqlReadBoundary($index, $boundary, static fn (): bool => $attempt->actions->recordSources($versions, self::HOLDER));
                self::fail('The failed read must reach the caller.');
            } catch (LostConnectionException $caught) {
                self::assertSame($failure, $caught);
            }
            self::assertSame($before, self::storedRows());
            self::assertSame($writes, self::storedWrites());
            self::assertSame([], $mirror->updates);

            self::assertTrue($attempt->actions->recordSources($versions, self::HOLDER));
            $writes = self::assertWitnessAppended($writes, 'sources', self::HOLDER, $attempt->id);
            $withSources = [array_replace($before[0], ['cldr_version' => '48'])];
            self::assertSame($withSources, self::storedRows());
            self::assertTrue($attempt->actions->recordSources($versions, self::HOLDER));
            self::assertSame($withSources, self::storedRows());
            self::assertSame($writes, self::storedWrites());
            self::assertTrue($attempt->actions->finish(CatalogUpdateOutcome::Succeeded, 0, self::START + 10, self::HOLDER));
            $writes = self::assertWitnessAppended($writes, 'finish', self::HOLDER, $attempt->id);
            $finished = self::storedRows();
            self::assertFalse($attempt->actions->finish(CatalogUpdateOutcome::Failed, 17, self::START + 20, self::HOLDER));
            self::assertSame($finished, self::storedRows());
            self::assertSame($writes, self::storedWrites());

            $stored = self::stored($attempt);
            self::assertCount(2, $mirror->updates);
            [$sources, $finish] = $mirror->updates;
            self::assertSame($attempt->getIdString(), $sources->sourceId);
            self::assertSame(['cldr_version' => '48'], $sources->row);
            self::assertSame($stored['cldr_version'], $sources->row['cldr_version']);
            self::assertSame($attempt->getIdString(), $finish->sourceId);
            self::assertSame([
                'finished_at' => (int)$stored['finished_at'],
                'outcome' => $stored['outcome'],
                'exit_code' => (int)$stored['exit_code'],
            ], $finish->row);
        } finally {
            $subscribers->setValue(null, $previousSubscribers);
        }
    }

    public function testBuiltInEventIsExcludedFromAttemptReadsAndRollsBackWithItsCaller(): void
    {
        $history = Hilos::$db->i18nCatalogUpdates;
        $earlier = self::openAttempt(1);
        $latest = self::openAttempt(2);
        $olderFinish = self::openAttempt(3);
        $open = self::openAttempt(4, self::START + 30);
        $latestId = $latest->id;
        $finishedAt = self::START + 10;

        $writer = new FrameworkRollbackDbContext();
        $writer->configure();
        self::assertTrue($writer->i18nCatalogUpdates[$latestId]->actions->finish(CatalogUpdateOutcome::Failed, 17, $finishedAt, self::HOLDER));
        self::assertTrue($earlier->actions->finish(CatalogUpdateOutcome::Succeeded, 0, $finishedAt, self::HOLDER));
        self::assertTrue($olderFinish->actions->finish(CatalogUpdateOutcome::Succeeded, 0, $finishedAt - 1, self::HOLDER));
        self::assertNull($latest->finishedAt);

        $committedAt = self::START + 20;
        $before = self::storedRows();
        self::assertCount(4, $before);
        $writes = self::storedWrites();
        self::assertSame(['claim', 'open', 'open', 'open', 'open', 'finish', 'finish', 'finish'], array_column($writes, 'kind'));
        self::assertSame(array_fill(0, 8, self::HOLDER), array_column($writes, 'holder_id'));
        try {
            $history->actions->recordBuiltIn(str_repeat('b', 63), $committedAt);
            self::fail('A short fingerprint must be refused.');
        } catch (ValidationException) {
            self::assertSame($before, self::storedRows());
            self::assertSame($writes, self::storedWrites());
        }

        $fingerprint = str_repeat('b', 64);
        Database::transactionStart();
        try {
            $event = $history->actions->recordBuiltIn($fingerprint, $committedAt);
            $eventId = $event->id;
            $stored = self::stored($event);
            self::assertSame([...$before, $stored], self::storedRows());
            self::assertWitnessAppended($writes, 'built_in', self::HOLDER, $eventId);
            self::assertSame('built_in', $stored['kind']);
            self::assertSame($fingerprint, $stored['catalog_fingerprint']);
            self::assertSame($committedAt, (int)$stored['started_at']);
            self::assertSame($committedAt, (int)$stored['finished_at']);
            self::assertSame('succeeded', $stored['outcome']);
            foreach (['run_id', 'trigger', 'names', 'countries', 'flags', 'cldr_version', 'flag_icons_version', 'exit_code'] as $column) {
                self::assertNull($stored[$column], $column);
            }
            self::assertSame($fingerprint, $history[$eventId]->catalogFingerprint);
            $openAttempts = $history->openAttempts();
            self::assertCount(1, $openAttempts);
            self::assertSame($open->id, $openAttempts->first()?->id);
            self::assertSame($latestId, $history->lastFinishedAttempt()?->id);
            self::assertSame($finishedAt, $latest->finishedAt);
            self::assertSame(17, $latest->exitCode);
        } finally {
            Database::transactionRollback();
        }
        self::assertSame($before, self::storedRows());
        self::assertSame($writes, self::storedWrites());
        self::assertFalse(isset($history[$eventId]));
        self::assertNull($event->id);
        self::assertSame($latest->getObject(), $history[$latestId]->getObject());
        self::assertSame(17, $latest->toArray()['exitCode']);
        self::assertSame($finishedAt, $latest->finishedAt);
        self::assertSame(CatalogUpdateOutcome::Failed, $latest->outcome);
        self::assertSame(17, $latest->exitCode);
    }

    public function testClosedRowRefusalRefreshesTheHeldAttemptAcrossAnUnrelatedRollback(): void
    {
        $attempt = self::openAttempt(1);
        $id = $attempt->id;
        $writer = new FrameworkRollbackDbContext();
        $writer->configure();
        $otherAttempt = $writer->i18nCatalogUpdates[$id];
        self::assertTrue($otherAttempt->actions->recordSources(new CatalogSourceVersions('48', null), self::HOLDER));
        self::assertTrue($otherAttempt->actions->finish(CatalogUpdateOutcome::Interrupted, 143, self::START + 10, self::HOLDER));
        $closed = self::stored($attempt);
        self::assertNull($attempt->outcome);

        Database::transactionStart();
        try {
            self::assertFalse($attempt->actions->finish(CatalogUpdateOutcome::Succeeded, 0, self::START + 20, self::HOLDER));
            self::assertSame(CatalogUpdateOutcome::Interrupted, $attempt->outcome);
        } finally {
            Database::transactionRollback();
        }

        self::assertSame($closed, self::stored($attempt));
        self::assertSame($attempt->getObject(), Hilos::$db->i18nCatalogUpdates[$id]->getObject());
        self::assertSame(CatalogUpdateOutcome::Interrupted, $attempt->outcome);
        self::assertSame(143, $attempt->exitCode);
        self::assertSame('48', $attempt->cldrVersion);
    }

    public function testRefreshedHeldRowAlsoForgetsAnotherContextWriteThatWasRolledBack(): void
    {
        $attempt = self::openAttempt(1);
        $writer = new FrameworkRollbackDbContext();
        $writer->configure();
        $before = self::stored($attempt);

        Database::transactionStart();
        try {
            $otherAttempt = $writer->i18nCatalogUpdates[$attempt->id];
            self::assertTrue($otherAttempt->actions->finish(CatalogUpdateOutcome::Stopped, 130, self::START + 10, self::HOLDER));
            self::assertSame($attempt->getObject(), Hilos::$db->i18nCatalogUpdates->lastFinishedAttempt()?->getObject());
            self::assertSame(CatalogUpdateOutcome::Stopped, $attempt->outcome);
        } finally {
            Database::transactionRollback();
        }

        self::assertSame($before, self::stored($attempt));
        self::assertNull($attempt->outcome);
        self::assertNull($attempt->finishedAt);
    }

    public function testAddOnlyOwnerCanRecordAnEventButCannotFinishAnAttempt(): void
    {
        $attempt = self::openAttempt(1);
        $before = self::storedRows();
        self::assertSame([self::stored($attempt)], $before);
        $writes = self::storedWrites();
        self::assertSame(['claim', 'open'], array_column($writes, 'kind'));
        self::assertSame([self::HOLDER, self::HOLDER], array_column($writes, 'holder_id'));

        TruthSourceRegistry::registerCreate(HilosDbContext::i18nCatalogUpdates, self::ADDER);
        TruthSourceRegistry::registerCreate(HilosDbContext::i18nCatalogWrites, self::ADDER);
        $token = ExecutionContext::push(new ExecutionFrame(agentId: self::ADDER));
        try {
            $event = Hilos::$db->i18nCatalogUpdates->actions->recordBuiltIn(str_repeat('c', 64), self::START + 10);
            $builtIn = self::stored($event);
            self::assertSame(CatalogUpdateKind::BuiltIn->value, $builtIn['kind']);
            self::assertSame(str_repeat('c', 64), $builtIn['catalog_fingerprint']);
            self::assertNull($builtIn['run_id']);
            self::assertSame('succeeded', $builtIn['outcome']);
            self::assertSame(self::START + 10, (int)$builtIn['finished_at']);
            $rows = [...$before, $builtIn];
            self::assertSame($rows, self::storedRows());
            $expectedWrites = self::assertWitnessAppended($writes, 'built_in', self::HOLDER, $event->id);
            try {
                $attempt->actions->finish(CatalogUpdateOutcome::Succeeded, 0, self::START + 20, self::HOLDER);
                self::fail('An Add-only owner must be refused an Update.');
            } catch (WriteNotAllowedException) {
                self::assertSame($rows, self::storedRows());
                self::assertSame($expectedWrites, self::storedWrites());
                self::assertSame(self::HOLDER, Hilos::$db->i18nCatalogWrites->currentHolder());
            }
        } finally {
            ExecutionContext::pop($token);
            TruthSourceRegistry::unregisterAgent(self::ADDER);
        }
    }

    /** @return list<array<string, mixed>> History ordered by its persisted id */
    private static function storedRows(): array
    {
        return Database::sql('SELECT * FROM hilos_i18n_catalog_update ORDER BY id')->rows();
    }

    /** @return list<array<string, mixed>> Witnesses in append order */
    private static function storedWrites(): array
    {
        return Database::sql('SELECT * FROM hilos_i18n_catalog_write ORDER BY id')->rows();
    }

    /**
     * @param list<array<string, mixed>> $prefix Witnesses before the operation
     * @param string $kind Expected operation
     * @param string $holder Expected holder
     * @param ?int $historyId Expected subject row
     * @return list<array<string, mixed>> Witnesses after the operation
     */
    private static function assertWitnessAppended(array $prefix, string $kind, string $holder, ?int $historyId): array
    {
        $writes = self::storedWrites();
        self::assertCount(count($prefix) + 1, $writes);
        self::assertSame($prefix, array_slice($writes, 0, count($prefix)));
        $write = $writes[count($prefix)];
        self::assertSame(count($writes), (int)$write['id']);
        self::assertSame($kind, $write['kind']);
        self::assertSame($holder, $write['holder_id']);
        self::assertSame($historyId, $write['history_id'] === null ? null : (int)$write['history_id']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $write['operation_id']);
        self::assertNotContains($write['operation_id'], array_column($prefix, 'operation_id'));

        return $writes;
    }

    /**
     * @param int $sequence Distinct fixture run identifier
     * @param int $startedAt Acceptance moment in Unix epoch milliseconds
     * @return I18nCatalogUpdate Open external attempt
     */
    private static function openAttempt(int $sequence, int $startedAt = self::START): I18nCatalogUpdate
    {
        $run = new CatalogUpdateRun(sprintf('%032x', $sequence), CatalogUpdateRequest::scheduled());

        return Hilos::$db->i18nCatalogUpdates->actions->open($run, $startedAt, self::HOLDER);
    }

    /**
     * @param I18nCatalogUpdate $event Row to read by its assigned id
     * @return array<string, mixed> Persisted history values read independently of the ORM
     */
    private static function stored(I18nCatalogUpdate $event): array
    {
        $rows = Database::sql('SELECT * FROM hilos_i18n_catalog_update WHERE id = ?', [$event->id])->rows();
        self::assertCount(1, $rows);

        return $rows[0];
    }
}
