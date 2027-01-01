<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Database;
use Hilos\Database\Schema\Schema;
use Hilos\Database\View\Item\I18nCatalogUpdate;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\Update\CatalogSourceVersions;
use Hilos\I18n\Update\CatalogUpdateOutcome;
use Hilos\I18n\Update\CatalogUpdateRequest;
use Hilos\I18n\Update\CatalogUpdateStep;
use Hilos\I18n\Update\I18nCatalogUpdateAgent;
use Hilos\Tests\Unit\I18n\Update\ScriptedCatalogUpdateWork;
use Hilos\Testing\IntegrationTest;
use Hilos\TruthSource\RtTruthSourceRegistry;

/** Mounts history and uses the updater's own declaration and execution identity for writes. */
abstract class I18nCatalogUpdateAgentHistoryEnvironment extends StubTablesRollbackEnvironment
{
    private ?int $agentToken = null;

    protected function prepareIntegrationEnvironment(): void
    {
        parent::prepareIntegrationEnvironment();
        $this->createStubTables('hilos_i18n_catalog_update', 'hilos_i18n_catalog_write');
        Schema::reset();
        Schema::initialize();
        $this->agentToken = ExecutionContext::push(new ExecutionFrame(agentId: I18nCatalogUpdateAgent::AGENT_TYPE));
    }

    protected function releaseIntegrationEnvironment(): void
    {
        try {
            self::releaseAgentClaims();
            if ($this->agentToken !== null) {
                ExecutionContext::pop($this->agentToken);
            }
        } finally {
            parent::releaseIntegrationEnvironment();
        }
    }

    /** @return I18nCatalogUpdateAgent Agent that has acquired its claims and recovered open history */
    protected static function startedAgent(): I18nCatalogUpdateAgent
    {
        $agent = new I18nCatalogUpdateAgent();
        OwnershipDeclaration::claimAll($agent);
        self::underAgent($agent, $agent->onStart(...));

        return $agent;
    }

    /**
     * @template T
     * @param I18nCatalogUpdateAgent $agent Updater addressed by the worker
     * @param callable(): T $dispatch Hook or operation to run
     * @return T Result of the dispatch
     */
    protected static function underAgent(I18nCatalogUpdateAgent $agent, callable $dispatch): mixed
    {
        return ExecutionContext::run(new ExecutionFrame(agentId: $agent->getId()), $dispatch);
    }

    /** Gives the agent's claims back when its worker goes away. */
    protected static function releaseAgentClaims(): void
    {
        $agentId = I18nCatalogUpdateAgent::AGENT_TYPE;
        TruthSourceRegistry::unregisterAgent($agentId);
        RtTruthSourceRegistry::unregisterAgent($agentId);
        SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($agentId));
    }
}

/** Drives the real updater and ORM together across ticks, stops and replacement. */
#[IntegrationTest]
final class I18nCatalogUpdateAgentHistoryIntegrationTest extends I18nCatalogUpdateAgentHistoryEnvironment
{
    public function testEachEndingWritesOneAttemptWithItsOutcomeAndExitCode(): void
    {
        $agent = self::startedAgent();
        $prefix = self::storedWrites();
        self::assertSame(['claim'], array_column($prefix, 'kind'));
        $holder = $prefix[0]['holder_id'];
        self::assertSame(Hilos::$db->i18nCatalogWrites->currentHolder(), $holder);
        self::assertNull($prefix[0]['history_id']);
        $rows = self::storedRows();
        self::assertSame([], $rows);
        $failure = new HilosException('fixture step failed');
        foreach ([
            [CatalogUpdateStep::Succeeded, CatalogUpdateOutcome::Succeeded, 0],
            [CatalogUpdateStep::Failed, CatalogUpdateOutcome::Failed, 1],
            [$failure, CatalogUpdateOutcome::Failed, 1],
            [CatalogUpdateStep::Pending, CatalogUpdateOutcome::Interrupted, 143],
        ] as [$answer, $outcome, $exitCode]) {
            $work = new ScriptedCatalogUpdateWork();
            $work->answer = $answer;
            $attempt = self::openAttempt($agent, $work);
            $open = self::stored($attempt);
            self::assertSame($attempt->runId, $open['run_id']);
            self::assertNull($open['cldr_version']);
            self::assertNull($open['finished_at']);
            self::assertSame([...$rows, $open], self::storedRows());
            $opened = self::storedWrites();
            self::assertWitness($prefix, $opened, 'open', $holder, $attempt->id);
            $work->duringStep = static function () use ($work): void {
                $work->versions = new CatalogSourceVersions('48', null);
            };
            $storedDuringClose = null;
            $writesDuringClose = null;
            $work->duringClose = static function () use (&$storedDuringClose, &$writesDuringClose): void {
                $storedDuringClose = self::storedRows();
                $writesDuringClose = self::storedWrites();
            };

            $caught = null;
            try {
                self::underAgent($agent, $agent->onTick(...));
            } catch (HilosException $error) {
                $caught = $error;
            }
            self::assertSame($answer === $failure ? $failure : null, $caught);
            if ($answer === CatalogUpdateStep::Pending) {
                self::underAgent($agent, $agent->onStop(...));
            }
            self::assertNull($agent->activeRun());
            self::assertSame(1, $work->closes);
            $withSources = array_replace($open, ['cldr_version' => '48']);
            self::assertSame([...$rows, $withSources], $storedDuringClose);
            self::assertNotNull($writesDuringClose);
            self::assertWitness($opened, $writesDuringClose, 'sources', $holder, $attempt->id);
            $stored = self::stored($attempt);
            self::assertSame($outcome->value, $stored['outcome']);
            self::assertSame($exitCode, (int)$stored['exit_code']);
            self::assertNotNull($stored['finished_at']);
            $rows[] = array_replace($withSources, [
                'outcome' => $outcome->value,
                'exit_code' => $stored['exit_code'],
                'finished_at' => $stored['finished_at'],
            ]);
            self::assertSame($rows, self::storedRows());
            $prefix = self::storedWrites();
            self::assertWitness($writesDuringClose, $prefix, 'finish', $holder, $attempt->id);
        }
        self::assertCount(4, Database::sql('SELECT id FROM hilos_i18n_catalog_update')->rows());
        self::assertCount(0, Hilos::$db->i18nCatalogUpdates->openAttempts());
    }

    public function testAReplacementClosesTheLostAttemptAndItsLateStepCannotChangeEitherRow(): void
    {
        $old = self::startedAgent();
        $oldWork = new ScriptedCatalogUpdateWork();
        $oldAttempt = self::openAttempt($old, $oldWork);
        $oldOpen = self::stored($oldAttempt);
        self::assertSame([$oldOpen], self::storedRows());
        $oldWrites = self::storedWrites();
        self::assertSame(['claim', 'open'], array_column($oldWrites, 'kind'));
        $oldHolder = Hilos::$db->i18nCatalogWrites->currentHolder();
        self::assertNotNull($oldHolder);
        self::assertSame($oldHolder, $oldWrites[0]['holder_id']);
        self::assertNull($oldWrites[0]['history_id']);
        self::assertWitness(array_slice($oldWrites, 0, 1), $oldWrites, 'open', $oldHolder, $oldAttempt->id);

        self::releaseAgentClaims();
        self::assertNull(ExecutionContext::currentAgentId());
        $replacement = self::startedAgent();
        self::assertNull(ExecutionContext::currentAgentId());
        self::assertSame($old->getId(), $replacement->getId());
        $recovered = self::stored($oldAttempt);
        self::assertSame('interrupted', $recovered['outcome']);
        self::assertSame(143, (int)$recovered['exit_code']);
        self::assertNotNull($recovered['finished_at']);
        self::assertSame(array_replace($oldOpen, [
            'outcome' => 'interrupted',
            'exit_code' => $recovered['exit_code'],
            'finished_at' => $recovered['finished_at'],
        ]), $recovered);
        $recoveredWrites = self::storedWrites();
        $replacementHolder = Hilos::$db->i18nCatalogWrites->currentHolder();
        self::assertNotNull($replacementHolder);
        self::assertNotSame($oldHolder, $replacementHolder);
        $claimed = array_slice($recoveredWrites, 0, 3);
        self::assertWitness($oldWrites, $claimed, 'claim', $replacementHolder, null);
        self::assertWitness($claimed, $recoveredWrites, 'finish', $replacementHolder, $oldAttempt->id);
        self::assertSame([$recovered], self::storedRows());
        $replacementWork = new ScriptedCatalogUpdateWork();
        $newAttempt = self::openAttempt($replacement, $replacementWork);
        self::assertNotSame($oldAttempt->id, $newAttempt->id);
        $newOpen = self::stored($newAttempt);
        self::assertNull($newOpen['finished_at']);
        self::assertSame($newAttempt->runId, $newOpen['run_id']);
        $rows = self::storedRows();
        self::assertSame([$recovered, $newOpen], $rows);
        $writes = self::storedWrites();
        self::assertWitness($recoveredWrites, $writes, 'open', $replacementHolder, $newAttempt->id);
        self::assertSame(['claim', 'open', 'claim', 'finish', 'open'], array_column($writes, 'kind'));

        $oldWork->versions = new CatalogSourceVersions('48', null);
        $oldWork->answer = CatalogUpdateStep::Succeeded;
        self::underAgent($old, $old->onTick(...));

        self::assertNull($old->activeRun());
        self::assertSame([], $oldWork->steps);
        self::assertSame(1, $oldWork->closes);
        self::assertNull(ExecutionContext::currentAgentId());
        self::assertSame($rows, self::storedRows());
        self::assertSame($writes, self::storedWrites());
        self::assertSame($newAttempt->runId, $replacement->activeRun()?->runId);
        self::underAgent($replacement, $replacement->onStop(...));
        self::assertNull(ExecutionContext::currentAgentId());
        self::assertNull($replacement->activeRun());
        self::assertSame([], $replacementWork->steps);
        self::assertSame(1, $replacementWork->closes);

        $stopped = self::stored($newAttempt);
        self::assertSame(143, (int)$stopped['exit_code']);
        self::assertNotNull($stopped['finished_at']);
        self::assertSame([$recovered, array_replace($newOpen, [
            'outcome' => 'interrupted',
            'exit_code' => $stopped['exit_code'],
            'finished_at' => $stopped['finished_at'],
        ])], self::storedRows());
        self::assertWitness($writes, self::storedWrites(), 'finish', $replacementHolder, $newAttempt->id);
    }

    public function testLosingTheHolderDuringAdvanceRefusesTheReleaseWrite(): void
    {
        $agent = self::startedAgent();
        $work = new ScriptedCatalogUpdateWork();
        $attempt = self::openAttempt($agent, $work);
        $run = $agent->activeRun();
        self::assertNotNull($run);
        $before = self::storedRows();
        $prefix = self::storedWrites();
        $holder = Hilos::$db->i18nCatalogWrites->currentHolder();
        $replacementHolder = str_repeat('b', 32);
        self::assertNotSame($holder, $replacementHolder);
        $work->versions = new CatalogSourceVersions('48', null);
        $work->answer = CatalogUpdateStep::Succeeded;
        $atHandover = null;
        $work->duringStep = static function () use ($holder, $replacementHolder, $before, &$atHandover): void {
            self::assertTrue(Hilos::$db->i18nCatalogWrites->actions->claim($holder, $replacementHolder));
            self::assertSame($before, self::storedRows());
            $atHandover = self::storedWrites();
        };

        try {
            self::underAgent($agent, $agent->onTick(...));
            self::fail('The release write must recheck the holder after advance.');
        } catch (WriteNotAllowedException $failure) {
            self::assertSame('The external catalog writer has no claim on the current holder.', $failure->getMessage());
        }
        self::assertNotNull($atHandover);
        self::assertWitness($prefix, $atHandover, 'claim', $replacementHolder, null);
        self::assertSame($before, self::storedRows());
        self::assertSame($atHandover, self::storedWrites());
        self::assertSame([$run], $work->steps);
        self::assertSame(0, $work->closes);
        self::assertSame($attempt->runId, $agent->activeRun()?->runId);

        self::underAgent($agent, $agent->onTick(...));
        self::assertSame([$run], $work->steps);
        self::assertSame(1, $work->closes);
        self::assertNull($agent->activeRun());
        self::assertSame($before, self::storedRows());
        self::assertSame($atHandover, self::storedWrites());
    }

    public function testReleasesAreVisibleBetweenStepsAndSurviveInterruption(): void
    {
        $agent = self::startedAgent();
        $work = new ScriptedCatalogUpdateWork();
        $attempt = self::openAttempt($agent, $work);
        $opened = self::stored($attempt);
        self::assertNull($opened['cldr_version']);
        self::assertNull($opened['flag_icons_version']);

        $work->versions = new CatalogSourceVersions('48', null);
        self::underAgent($agent, $agent->onTick(...));
        $partial = self::stored($attempt);
        self::assertSame('48', $partial['cldr_version']);
        self::assertNull($partial['flag_icons_version']);
        self::assertNull($partial['finished_at']);

        $work->versions = new CatalogSourceVersions('48', '7.5.0');
        self::underAgent($agent, $agent->onTick(...));
        $complete = self::stored($attempt);
        self::assertSame('7.5.0', $complete['flag_icons_version']);
        self::assertNull($complete['finished_at']);
        self::underAgent($agent, $agent->onStop(...));

        $interrupted = self::stored($attempt);
        self::assertSame('interrupted', $interrupted['outcome']);
        self::assertSame('48', $interrupted['cldr_version']);
        self::assertSame('7.5.0', $interrupted['flag_icons_version']);
    }

    public function testANewContextReadsTheLatestFinishedAttemptWhileTheNextIsOpen(): void
    {
        $agent = self::startedAgent();
        $work = new ScriptedCatalogUpdateWork();
        $work->answer = CatalogUpdateStep::Succeeded;
        $finished = self::openAttempt($agent, $work);
        self::underAgent($agent, $agent->onTick(...));
        self::openAttempt($agent, new ScriptedCatalogUpdateWork());

        $reader = new FrameworkRollbackDbContext();
        $reader->configure();
        $latest = $reader->i18nCatalogUpdates->lastFinishedAttempt();
        self::assertSame($finished->id, $latest?->id);
        self::assertSame($finished->runId, $latest?->runId);
        self::assertSame(CatalogUpdateOutcome::Succeeded, $latest?->outcome);
        self::assertSame(0, $latest?->exitCode);
        self::underAgent($agent, $agent->onStop(...));
    }

    public function testABusyRequestLeavesNoHistoryOfItsOwn(): void
    {
        $agent = self::startedAgent();
        $first = self::openAttempt($agent, new ScriptedCatalogUpdateWork());

        self::assertNull(self::underAgent(
            $agent,
            static fn () => $agent->startUpdate(CatalogUpdateRequest::scheduled(), new ScriptedCatalogUpdateWork()),
        ));
        self::assertSame($first->runId, $agent->activeRun()?->runId);
        self::underAgent($agent, $agent->onStop(...));
        self::assertCount(1, Database::sql('SELECT id FROM hilos_i18n_catalog_update')->rows());
        $writes = self::storedWrites();
        self::assertSame(['claim', 'open', 'finish'], array_column($writes, 'kind'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $writes[0]['holder_id']);
        self::assertSame($writes[0]['holder_id'], $writes[1]['holder_id']);
        self::assertSame($writes[0]['holder_id'], $writes[2]['holder_id']);
        self::assertNull($writes[0]['history_id']);
        self::assertSame($first->id, (int)$writes[1]['history_id']);
        self::assertSame($first->id, (int)$writes[2]['history_id']);
    }

    /** @return list<array<string, mixed>> Persisted witnesses read independently of the history rows */
    private static function storedWrites(): array
    {
        return Database::sql('SELECT id, operation_id, kind, history_id, holder_id FROM hilos_i18n_catalog_write ORDER BY id')->rows();
    }

    /** @return list<array<string, mixed>> All persisted history, ordered independently of the ORM */
    private static function storedRows(): array
    {
        return Database::sql('SELECT * FROM hilos_i18n_catalog_update ORDER BY id')->rows();
    }

    /**
     * @param list<array<string, mixed>> $prefix Witnesses before the operation
     * @param list<array<string, mixed>> $writes Witnesses after the operation
     * @param string $kind Expected operation
     * @param string $holder Expected holder
     * @param ?int $historyId Expected subject row
     */
    private static function assertWitness(array $prefix, array $writes, string $kind, string $holder, ?int $historyId): void
    {
        self::assertCount(count($prefix) + 1, $writes);
        self::assertSame($prefix, array_slice($writes, 0, count($prefix)));
        $write = $writes[count($prefix)];
        self::assertSame(count($writes), (int)$write['id']);
        self::assertSame($kind, $write['kind']);
        self::assertSame($holder, $write['holder_id']);
        self::assertSame($historyId, $write['history_id'] === null ? null : (int)$write['history_id']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $write['operation_id']);
        self::assertNotContains($write['operation_id'], array_column($prefix, 'operation_id'));
    }

    /**
     * @param I18nCatalogUpdateAgent $agent Ready updater
     * @param ScriptedCatalogUpdateWork $work Steps for the new run
     * @return I18nCatalogUpdate History row present before its first step
     */
    private static function openAttempt(I18nCatalogUpdateAgent $agent, ScriptedCatalogUpdateWork $work): I18nCatalogUpdate
    {
        $run = self::underAgent($agent, static fn () => $agent->startUpdate(CatalogUpdateRequest::manual(), $work));
        self::assertNotNull($run);
        $open = Hilos::$db->i18nCatalogUpdates->openAttempts();
        self::assertCount(1, $open);
        $attempt = $open->first();
        self::assertInstanceOf(I18nCatalogUpdate::class, $attempt);
        self::assertSame($run->runId, $attempt->runId);
        self::assertSame([], $work->steps);

        return $attempt;
    }

    /**
     * @param I18nCatalogUpdate $attempt Attempt whose row must already exist
     * @return array<string, mixed> Persisted history values read independently of its View
     */
    private static function stored(I18nCatalogUpdate $attempt): array
    {
        $rows = Database::sql('SELECT * FROM hilos_i18n_catalog_update WHERE id = ?', [$attempt->id])->rows();
        self::assertCount(1, $rows);

        return $rows[0];
    }
}
