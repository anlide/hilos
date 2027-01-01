<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n\Update;

use Closure;
use Error;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Database\Actions\Collection\I18nCatalogUpdatesActions;
use Hilos\Database\Actions\Collection\I18nCatalogWritesActions;
use Hilos\Database\Actions\Item\I18nCatalogUpdateActions;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Entity\Collection\EntityCollection;
use Hilos\Database\Entity\Item\I18nCatalogUpdate as CatalogUpdateEntity;
use Hilos\Database\Exception\SqlRuntime\DuplicateEntryException;
use Hilos\Database\Exception\SqlRuntime\GoneAwayException;
use Hilos\Database\Exception\Transaction\AnnouncementFailedException;
use Hilos\Database\Exception\Transaction\NestedTransactionRefusedException;
use Hilos\Database\Object\Collection\I18nCatalogUpdates as CatalogUpdateObjects;
use Hilos\Database\Object\Item\I18nCatalogUpdate as CatalogUpdateObject;
use Hilos\Database\View\Collection\I18nCatalogUpdates;
use Hilos\Database\View\Collection\I18nCatalogWrites;
use Hilos\Database\View\Item\I18nCatalogUpdate;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\Update\CatalogSourceVersions;
use Hilos\I18n\Update\CatalogUpdateOutcome;
use Hilos\I18n\Update\CatalogUpdateRequest;
use Hilos\I18n\Update\CatalogUpdateRun;
use Hilos\I18n\Update\CatalogUpdateStep;
use Hilos\I18n\Update\CatalogUpdateTrigger;
use Hilos\I18n\Update\I18nCatalogUpdateAgent;
use Hilos\Log\AgentLogStream;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Throwable;

/**
 * Pins what an update of the language and country catalogs may be asked to cover, and how the agent
 * carries one attempt: a single one at a time, one step per tick, one way out, and a due moment apart from it.
 */
final class I18nCatalogUpdateAgentTest extends TestCase
{
    /** 2026-01-01T00:00:00Z */
    private const int DUE_AT_MS = 1_767_225_600_000;

    private string $logDirectory;
    private ?HilosDbContext $previousDb;
    private I18nCatalogUpdates $history;
    private I18nCatalogUpdatesActions $historyActions;
    private I18nCatalogUpdateActions $attemptActions;
    private I18nCatalogUpdate $attempt;
    private I18nCatalogWritesActions $witnessActions;
    private ?string $holder = null;
    private int $agentFrame;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousDb = Hilos::$db;
        $this->agentFrame = ExecutionContext::push(new ExecutionFrame(agentId: I18nCatalogUpdateAgent::AGENT_TYPE));
        $this->attemptActions = $this->createMock(I18nCatalogUpdateActions::class);
        $attempt = $this->createStub(I18nCatalogUpdate::class);
        $attempt->method('getObject')->willReturn(CatalogUpdateObject::create());
        $attempt->method('getIdString')->willReturn('1');
        $attempt->method('__get')->willReturnMap([['actions', $this->attemptActions], ['runId', 'previous-run']]);
        $this->attempt = $attempt;

        $this->historyActions = $this->createMock(I18nCatalogUpdatesActions::class);
        $this->history = $this->createPartialMock(I18nCatalogUpdates::class, ['__get', 'offsetGet', 'openAttempts', 'attemptAfterOpenFailure']);
        $this->history->method('__get')->willReturn($this->historyActions);
        $this->history->method('offsetGet')->with('1')->willReturn($attempt);
        $this->witnessActions = $this->createMock(I18nCatalogWritesActions::class);
        $witnesses = $this->createStub(I18nCatalogWrites::class);
        $witnesses->method('__get')->willReturnMap([['actions', $this->witnessActions]]);
        $witnesses->method('currentHolder')->willReturnCallback(fn (): ?string => $this->holder);
        $db = $this->createStub(HilosDbContext::class);
        $db->method('__get')->willReturnMap([
            [HilosDbContext::i18nCatalogUpdates, $this->history],
            [HilosDbContext::i18nCatalogWrites, $witnesses],
        ]);
        Hilos::$db = $db;

        $this->logDirectory = sys_get_temp_dir() . '/hilos-catalog-update-' . getmypid() . '-' . hrtime(true);
        mkdir($this->logDirectory);
        Logger::setLogFile($this->logDirectory . '/daemon.log');
    }

    protected function tearDown(): void
    {
        Hilos::$db = $this->previousDb;
        ExecutionContext::pop($this->agentFrame);
        Logger::resetLogFile();
        foreach (glob($this->logDirectory . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->logDirectory);

        parent::tearDown();
    }

    public function testRequestCoversEveryGroupByDefaultKeepsAnExactChoiceAndRefusesAnEmptyOne(): void
    {
        self::assertRequest(CatalogUpdateTrigger::Manual, true, true, true, CatalogUpdateRequest::manual());
        self::assertRequest(CatalogUpdateTrigger::Scheduled, true, true, true, CatalogUpdateRequest::scheduled());

        $choices = [
            [true, false, false],
            [false, true, false],
            [false, false, true],
            [true, true, false],
            [true, false, true],
            [false, true, true],
            [true, true, true],
        ];
        foreach ($choices as [$names, $countries, $flags]) {
            self::assertRequest(
                CatalogUpdateTrigger::Manual,
                $names,
                $countries,
                $flags,
                CatalogUpdateRequest::manual(names: $names, countries: $countries, flags: $flags),
            );
        }

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Choose at least one group to update: names, countries with currencies, or flags.');
        CatalogUpdateRequest::manual(names: false, countries: false, flags: false);
    }

    /** @return iterable<string, array{CatalogUpdateRequest, CatalogUpdateRequest}> Two requests in arrival order */
    public static function competingRequests(): iterable
    {
        yield 'manual first' => [CatalogUpdateRequest::manual(countries: false), CatalogUpdateRequest::scheduled()];
        yield 'scheduled first' => [CatalogUpdateRequest::scheduled(), CatalogUpdateRequest::manual(countries: false)];
    }

    /**
     * @param CatalogUpdateRequest $first Request that arrives first
     * @param CatalogUpdateRequest $second Request that arrives before the first tick too
     */
    #[DataProvider('competingRequests')]
    public function testOfTwoRequestsBeforeTheFirstTickOnlyTheFirstTakesTheAgent(
        CatalogUpdateRequest $first,
        CatalogUpdateRequest $second,
    ): void {
        $agent = $this->startedAgent();
        self::assertNull($agent->activeRun());
        $firstWork = new ScriptedCatalogUpdateWork();
        $secondWork = new ScriptedCatalogUpdateWork();

        $run = $agent->startUpdate($first, $firstWork);
        self::assertInstanceOf(CatalogUpdateRun::class, $run);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $run->runId);
        self::assertSame($first, $run->request);
        self::assertNull($agent->startUpdate($second, $secondWork));
        self::assertSame($run, $agent->activeRun());
        self::assertSame([], $firstWork->steps);

        $agent->onTick();

        self::assertSame([$run], $firstWork->steps);
        self::assertSame(0, $firstWork->closes);
        self::assertSame([], $secondWork->steps);
        self::assertSame(0, $secondWork->closes);
        self::assertSame(
            ["[INFO] Catalog update {$run->runId} accepted, trigger {$first->trigger->value}"],
            $this->journal(),
        );
    }

    public function testAPendingAttemptTakesOneStepPerTickAndARequestMeanwhileChangesNothing(): void
    {
        $agent = $this->startedAgent();
        $work = new ScriptedCatalogUpdateWork();
        $refusedWork = new ScriptedCatalogUpdateWork();
        $run = self::start($agent, $work);

        $agent->onTick();
        self::assertSame([$run], $work->steps);
        self::assertSame($run, $agent->activeRun());

        self::assertNull($agent->startUpdate(CatalogUpdateRequest::scheduled(), $refusedWork));
        self::assertSame($run, $agent->activeRun());

        $agent->onTick();
        self::assertSame([$run, $run], $work->steps);
        $agent->onTick();
        self::assertSame([$run, $run, $run], $work->steps);
        self::assertSame($run, $agent->activeRun());
        self::assertSame(0, $work->closes);
        self::assertSame([], $refusedWork->steps);
    }

    public function testASucceededAttemptIsReleasedAndItsSourceNeitherAskedNorHeardAgain(): void
    {
        $agent = $this->startedAgent();
        $work = new ScriptedCatalogUpdateWork();
        $run = self::start($agent, $work);
        $agent->onTick();
        $work->answer = CatalogUpdateStep::Succeeded;
        $agent->onTick();

        self::assertNull($agent->activeRun());
        self::assertSame([$run, $run], $work->steps);
        self::assertSame(1, $work->closes);
        self::assertSame("[INFO] Catalog update {$run->runId} succeeded", $this->journal()[1]);

        $agent->onTick();
        $work->answer = CatalogUpdateStep::Failed;
        $nextWork = new ScriptedCatalogUpdateWork();
        $nextRun = self::start($agent, $nextWork);
        self::assertNotSame($run->runId, $nextRun->runId);
        $agent->onTick();
        $agent->onTick();

        self::assertSame($nextRun, $agent->activeRun());
        self::assertSame([$nextRun, $nextRun], $nextWork->steps);
        self::assertSame(0, $nextWork->closes);
        self::assertSame([$run, $run], $work->steps);
        self::assertSame(1, $work->closes);
    }

    public function testAStepThatEndsAfterItsAttemptWasReplacedLeavesTheNewAttemptAlone(): void
    {
        $agent = $this->startedAgent();
        $work = new ScriptedCatalogUpdateWork();
        $nextWork = new ScriptedCatalogUpdateWork();
        $nextRun = null;
        $work->answer = CatalogUpdateStep::Succeeded;
        $work->duringStep = static function () use ($agent, $nextWork, &$nextRun): void {
            $agent->onStop();
            $nextRun = self::start($agent, $nextWork);
        };
        self::start($agent, $work);

        $agent->onTick();

        self::assertInstanceOf(CatalogUpdateRun::class, $nextRun);
        self::assertSame($nextRun, $agent->activeRun());
        self::assertSame(0, $nextWork->closes);
        self::assertSame(1, $work->closes);

        $agent->onTick();
        self::assertSame([$nextRun], $nextWork->steps);
    }

    public function testAFailedAttemptIsReleasedAndTheNextRequestIsAccepted(): void
    {
        $agent = $this->startedAgent();
        $work = new ScriptedCatalogUpdateWork();
        $work->answer = CatalogUpdateStep::Failed;
        $run = self::start($agent, $work);
        $agent->onTick();

        self::assertNull($agent->activeRun());
        self::assertSame(1, $work->closes);
        self::assertSame(
            [
                "[INFO] Catalog update {$run->runId} accepted, trigger manual",
                "Catalog update {$run->runId} failed",
            ],
            $this->journal(),
        );

        $nextWork = new ScriptedCatalogUpdateWork();
        $nextRun = self::start($agent, $nextWork);
        $agent->onTick();
        self::assertSame([$nextRun], $nextWork->steps);
        self::assertSame([$run], $work->steps);
    }

    /**
     * What the last step answered or threw, what the release threw, which of the two leaves the tick,
     * and the outcome lines, each with the failure it names; `%s` stands for the id of the attempt.
     *
     * @return iterable<string, array{CatalogUpdateStep|Throwable, ?Throwable, Throwable, list<array{string, ?Throwable}>}>
     */
    public static function brokenEndings(): iterable
    {
        $step = new HilosException('the source answered <html>busy</html>');
        $close = new HilosException('the connection stayed open');
        $brokenLine = 'Catalog update %s failed: its step broke with ';
        $unreleasedLine = 'Catalog update %s did not release its work: ';

        yield 'the step breaks' => [$step, null, $step, [[$brokenLine, $step]]];
        $error = new Error('an undefined method');
        yield 'the step breaks outside the framework exceptions' => [$error, null, $error, [[$brokenLine, $error]]];
        yield 'the release breaks after a success' => [CatalogUpdateStep::Succeeded, $close, $close, [[$unreleasedLine, $close]]];
        yield 'the release breaks after a failure' => [
            CatalogUpdateStep::Failed,
            $close,
            $close,
            [['Catalog update %s failed', null], [$unreleasedLine, $close]],
        ];
        yield 'both break' => [$step, $close, $step, [[$brokenLine, $step], [$unreleasedLine, $close]]];
    }

    /**
     * @param CatalogUpdateStep|Throwable $answer What the last step answers or throws
     * @param ?Throwable $closeFailure What the release throws
     * @param Throwable $expected Failure that has to leave the tick
     * @param list<array{string, ?Throwable}> $lines Outcome lines, each with the failure it names
     */
    #[DataProvider('brokenEndings')]
    public function testABrokenEndingFreesTheAgentAndIsNeitherSwallowedNorCalledASuccess(
        CatalogUpdateStep|Throwable $answer,
        ?Throwable $closeFailure,
        Throwable $expected,
        array $lines,
    ): void {
        $agent = $this->startedAgent();
        $work = new ScriptedCatalogUpdateWork();
        $work->answer = $answer;
        $work->closeFailure = $closeFailure;
        $run = self::start($agent, $work);

        self::assertSame($expected, self::failureOf($agent->onTick(...)));

        self::assertNull($agent->activeRun());
        self::assertSame(1, $work->closes);
        $journal = ["[INFO] Catalog update {$run->runId} accepted, trigger manual"];
        foreach ($lines as [$line, $failure]) {
            $journal[] = sprintf($line, $run->runId)
                . ($failure === null ? '' : $failure::class . " at {$failure->getFile()}:{$failure->getLine()}");
        }
        self::assertSame($journal, $this->journal());

        $agent->onTick();
        $agent->onStop();
        self::assertSame([$run], $work->steps);
        self::assertSame(1, $work->closes);

        $nextWork = new ScriptedCatalogUpdateWork();
        $nextRun = self::start($agent, $nextWork);
        $agent->onTick();
        self::assertSame([$nextRun], $nextWork->steps);
    }

    public function testAStopReleasesTheAttemptOnceAndNothingResumesIt(): void
    {
        $agent = $this->startedAgent();
        $agent->onStop();
        $agent->moveNextDueAt(self::DUE_AT_MS);
        $work = new ScriptedCatalogUpdateWork();
        $run = self::start($agent, $work);
        $agent->onTick();
        $agent->onStop();

        self::assertNull($agent->activeRun());
        self::assertSame(1, $work->closes);

        $agent->onStop();
        $agent->onTick();
        self::assertSame([$run], $work->steps);
        self::assertSame(1, $work->closes);
        self::assertSame(
            [
                "[INFO] Catalog update {$run->runId} accepted, trigger manual",
                "[WARNING] Catalog update {$run->runId} stopped before its end",
            ],
            $this->journal(),
        );

        $fresh = new I18nCatalogUpdateAgent();
        self::assertNull($fresh->activeRun());
        self::assertNull($fresh->nextDueAt());
    }

    public function testAStopWhoseReleaseBreaksPassesTheFailureOnAndStillFreesTheAgent(): void
    {
        $agent = $this->startedAgent();
        $work = new ScriptedCatalogUpdateWork();
        $work->closeFailure = new HilosException('the connection stayed open');
        self::start($agent, $work);

        self::assertSame($work->closeFailure, self::failureOf($agent->onStop(...)));

        self::assertNull($agent->activeRun());
        self::assertSame([], $work->steps);
        $agent->onStop();
        self::assertSame(1, $work->closes);
    }

    public function testTheDueMomentMovesOnlyWhenItIsMovedAndStartsNothingByItself(): void
    {
        $agent = $this->startedAgent();
        self::assertNull($agent->nextDueAt());
        $agent->moveNextDueAt(self::DUE_AT_MS);
        self::assertSame(1_767_225_600_000, $agent->nextDueAt());

        $work = new ScriptedCatalogUpdateWork();
        $run = self::start($agent, $work);
        self::assertSame(1_767_225_600_000, $agent->nextDueAt());
        self::assertNull($agent->startUpdate(CatalogUpdateRequest::scheduled(), new ScriptedCatalogUpdateWork()));
        self::assertSame(1_767_225_600_000, $agent->nextDueAt());

        $agent->moveNextDueAt(self::DUE_AT_MS + 1);
        self::assertSame(1_767_225_600_001, $agent->nextDueAt());
        self::assertSame($run, $agent->activeRun());
        $agent->moveNextDueAt(self::DUE_AT_MS - 1);
        self::assertSame(1_767_225_599_999, $agent->nextDueAt());

        $work->answer = CatalogUpdateStep::Succeeded;
        $agent->onTick();
        self::assertNull($agent->activeRun());
        self::assertSame(1_767_225_599_999, $agent->nextDueAt());

        $agent->moveNextDueAt(1);
        $agent->onTick();
        $agent->onTick();
        self::assertNull($agent->activeRun());
        self::assertSame(1, $agent->nextDueAt());
        self::assertSame([$run], $work->steps);
    }

    public function testStartRefusesTheCallersTransactionBeforeOpeningHistory(): void
    {
        $agent = $this->agentWithEmptyHistory();
        $work = new ScriptedCatalogUpdateWork();
        $this->historyActions->expects($this->never())->method('open');

        Database::transactionStart();
        try {
            self::assertInstanceOf(
                NestedTransactionRefusedException::class,
                self::failureOf(static fn () => $agent->startUpdate(CatalogUpdateRequest::scheduled(), $work)),
            );
            self::assertTrue(Database::hasOpenTransactions());
            self::assertNull($agent->activeRun());
            self::assertSame([], $work->steps);
            self::assertSame(0, $work->closes);
        } finally {
            Database::transactionRollback();
        }
    }

    public function testAnOpenFailureIsPassedToTheCallerWithoutTakingTheSlot(): void
    {
        $failure = new DuplicateEntryException('History refused the insert');
        $this->historyActions->expects($this->exactly(2))->method('open')->willReturnCallback(
            function () use ($failure): I18nCatalogUpdate {
                static $inserts = 0;
                if (++$inserts === 1) {
                    throw $failure;
                }

                return $this->attempt;
            },
        );
        $agent = $this->agentWithEmptyHistory();
        $work = new ScriptedCatalogUpdateWork();
        self::assertSame($failure, self::failureOf(static fn () => $agent->startUpdate(CatalogUpdateRequest::manual(), $work)));
        self::assertNull($agent->activeRun());
        self::assertSame([], $work->steps);
        self::assertSame(0, $work->closes);
        self::assertSame([], $this->journal());
        self::start($agent, new ScriptedCatalogUpdateWork());
    }

    public function testAnAnnouncementFailureAfterOpeningLeavesAnUnacceptedAttemptToRecover(): void
    {
        $failure = new HilosException('An open announcement failed');
        $candidate = null;
        $this->history->expects($this->never())->method('attemptAfterOpenFailure');
        $this->historyActions->expects($this->exactly(2))->method('open')->willReturnCallback(
            function (CatalogUpdateRun $run) use (&$candidate, $failure): I18nCatalogUpdate {
                if ($candidate === null) {
                    $candidate = $run;
                    Database::afterCommit(static function () use ($failure): void {
                        throw $failure;
                    });
                } else {
                    self::assertNotSame($candidate->runId, $run->runId);
                }

                return $this->attempt;
            },
        );
        $this->attemptActions->expects($this->once())->method('finish')->with(CatalogUpdateOutcome::Interrupted, 143)->willReturn(true);
        $agent = $this->agentWithEmptyHistory();
        $work = new ScriptedCatalogUpdateWork();

        $reported = self::failureOf(static fn () => $agent->startUpdate(CatalogUpdateRequest::manual(), $work));
        self::assertInstanceOf(AnnouncementFailedException::class, $reported);
        self::assertSame($failure, $reported->getPrevious());
        self::assertNull($agent->startUpdate(CatalogUpdateRequest::scheduled(), new ScriptedCatalogUpdateWork()));
        self::assertNull($agent->activeRun());
        $agent->onStop();
        self::assertSame([], $work->steps);
        self::assertSame(0, $work->closes);
        self::assertSame(["[WARNING] Catalog update {$candidate->runId} recovered after interruption"], $this->journal());
        self::start($agent, new ScriptedCatalogUpdateWork());
    }

    public function testStartupNeedsItsActorAndAClaimVisibleInThePrimaryRead(): void
    {
        $agent = new I18nCatalogUpdateAgent();
        $token = ExecutionContext::push(new ExecutionFrame());
        try {
            self::assertInstanceOf(WriteNotAllowedException::class, self::failureOf($agent->onStart(...)));
            $agent->onTick();
        } finally {
            ExecutionContext::pop($token);
        }

        $this->witnessActions->expects($this->once())->method('claim')->willReturn(true);
        $this->history->expects($this->never())->method('openAttempts');
        $this->historyActions->expects($this->never())->method('open');
        $agent->onStart();
        $agent->onTick();
        self::assertNull($agent->startUpdate(CatalogUpdateRequest::manual(), new ScriptedCatalogUpdateWork()));
    }

    /** @return iterable<string, array{bool}> Ways to flush an already determined result */
    public static function completionRetries(): iterable
    {
        yield 'next tick' => [false];
        yield 'stop hook' => [true];
    }

    /** @param bool $stop Whether to retry the write while stopping */
    #[DataProvider('completionRetries')]
    public function testAFinishFailureRetainsTheResultAndRetriesOnlyItsWrite(bool $stop): void
    {
        $failure = new GoneAwayException('History disconnected before the finish reached storage');
        $writes = [];
        $this->attemptActions->expects($this->exactly(2))->method('finish')->willReturnCallback(
            static function (CatalogUpdateOutcome $outcome, int $exitCode, int $finishedAt) use (&$writes, $failure): bool {
                $writes[] = [$outcome, $exitCode, $finishedAt];
                if (count($writes) === 1) {
                    throw $failure;
                }

                return true;
            },
        );
        $this->historyActions->expects($this->once())->method('open')->willReturn($this->attempt);
        $agent = $this->agentWithEmptyHistory();
        $work = new ScriptedCatalogUpdateWork();
        $work->answer = CatalogUpdateStep::Succeeded;
        $run = self::start($agent, $work);

        self::assertSame($failure, self::failureOf($agent->onTick(...)));
        self::assertSame([$run], $work->steps);
        self::assertSame(1, $work->closes);
        self::assertSame($run, $agent->activeRun());
        self::assertNull($agent->startUpdate(CatalogUpdateRequest::scheduled(), new ScriptedCatalogUpdateWork()));

        if ($stop) {
            $agent->onStop();
        } else {
            $agent->onTick();
        }
        self::assertNull($agent->activeRun());
        self::assertSame([$run], $work->steps);
        self::assertSame(1, $work->closes);
        self::assertSame(CatalogUpdateOutcome::Succeeded, $writes[0][0]);
        self::assertSame(0, $writes[0][1]);
        self::assertSame($writes[0], $writes[1]);
    }

    /** @return iterable<string, array{CatalogUpdateStep|Throwable}> Steps that discover a release before the write fails */
    public static function releaseDiscoveries(): iterable
    {
        yield 'work continues' => [CatalogUpdateStep::Pending];
        yield 'step succeeds' => [CatalogUpdateStep::Succeeded];
        yield 'step throws' => [new HilosException('source check failed')];
    }

    /** @param CatalogUpdateStep|Throwable $answer How the step ends after identifying the release */
    #[DataProvider('releaseDiscoveries')]
    public function testAnUnwrittenReleaseIsRetriedBeforeAnyFurtherStepOrFinish(CatalogUpdateStep|Throwable $answer): void
    {
        $versions = new CatalogSourceVersions('48', null);
        $failure = new GoneAwayException('History disconnected before the source write reached storage');
        $sourcesStored = false;
        $this->attemptActions->expects($this->exactly(2))->method('recordSources')->with($versions)->willReturnCallback(
            static function () use ($failure, &$sourcesStored): bool {
                static $writes = 0;
                if (++$writes === 1) {
                    throw $failure;
                }
                $sourcesStored = true;

                return true;
            },
        );
        $expectedOutcome = match ($answer) {
            CatalogUpdateStep::Pending => null,
            CatalogUpdateStep::Succeeded => CatalogUpdateOutcome::Succeeded,
            default => CatalogUpdateOutcome::Failed,
        };
        $finish = $this->attemptActions->expects($expectedOutcome !== null ? $this->once() : $this->never())->method('finish');
        if ($expectedOutcome !== null) {
            $finish->with($expectedOutcome, $expectedOutcome->exitCode())->willReturn(true);
        }
        $this->historyActions->method('open')->willReturn($this->attempt);
        $agent = $this->agentWithEmptyHistory();
        $work = new ScriptedCatalogUpdateWork();
        $work->answer = $answer;
        $work->duringStep = static function () use ($work, $versions): void {
            $work->versions = $versions;
        };
        $sourcesDuringClose = null;
        $work->duringClose = static function () use (&$sourcesStored, &$sourcesDuringClose): void {
            $sourcesDuringClose = $sourcesStored;
        };
        $run = self::start($agent, $work);

        self::assertSame($failure, self::failureOf($agent->onTick(...)));
        self::assertSame($run, $agent->activeRun());
        self::assertSame(0, $work->closes);
        self::assertNull($agent->startUpdate(CatalogUpdateRequest::scheduled(), new ScriptedCatalogUpdateWork()));
        self::assertSame($answer instanceof Throwable ? $answer : null, self::failureOf($agent->onTick(...)));
        self::assertTrue($sourcesStored);
        self::assertSame([$run], $work->steps);
        if ($expectedOutcome !== null) {
            self::assertTrue($sourcesDuringClose);
            self::assertNull($agent->activeRun());
            self::assertSame(1, $work->closes);
        } else {
            self::assertSame($run, $agent->activeRun());
            $agent->onTick();
            self::assertSame([$run, $run], $work->steps);
            self::assertSame(0, $work->closes);
        }
    }

    public function testBrokenSourceVersionsEndTheAttemptWithoutRepeatingTheStep(): void
    {
        $this->historyActions->expects($this->exactly(2))->method('open')->willReturn($this->attempt);
        $this->attemptActions->expects($this->exactly(2))->method('finish')->with(CatalogUpdateOutcome::Failed, 1)->willReturn(true);
        $agent = $this->agentWithEmptyHistory();
        $stepFailure = new HilosException('Step failed');
        $readFailure = new HilosException('Releases unavailable');
        foreach ([CatalogUpdateStep::Succeeded, $stepFailure] as $answer) {
            $work = new ScriptedCatalogUpdateWork();
            $work->answer = $answer;
            $work->versions = $readFailure;
            $work->closeFailure = new HilosException('Close failed');
            $run = self::start($agent, $work);
            self::assertSame($answer === $stepFailure ? $stepFailure : $readFailure, self::failureOf($agent->onTick(...)));
            self::assertNull($agent->activeRun());
            $agent->onTick();
            self::assertSame([$run], $work->steps);
            self::assertSame(1, $work->closes);
        }
    }

    public function testTerminalStopReleasesWorkEvenWhenThePendingReleaseCannotBeStored(): void
    {
        $versions = new CatalogSourceVersions('48', null);
        $tickFailure = new GoneAwayException('History unavailable on the tick');
        $stopFailure = new GoneAwayException('History unavailable while stopping');
        $this->attemptActions->expects($this->exactly(2))->method('recordSources')->with($versions)->willReturnOnConsecutiveCalls(
            $this->throwException($tickFailure),
            $this->throwException($stopFailure),
        );
        $this->historyActions->method('open')->willReturn($this->attempt);
        $this->attemptActions->expects($this->once())->method('finish')->with(CatalogUpdateOutcome::Interrupted, 143)->willReturn(true);
        $open = $this->history::fromSingleItem($this->attempt);
        $this->history->expects($this->exactly(4))->method('openAttempts')->willReturnOnConsecutiveCalls(
            $this->history::initEmpty(),
            $this->history::initEmpty(),
            $open,
            $this->history::initEmpty(),
        );
        $this->useWitnessHolder();
        $agent = new I18nCatalogUpdateAgent();
        $agent->onStart();
        $work = new ScriptedCatalogUpdateWork();
        $work->versions = $versions;
        $work->closeFailure = new HilosException('Release failed as well');
        $run = self::start($agent, $work);
        self::assertSame($tickFailure, self::failureOf($agent->onTick(...)));
        self::assertSame(0, $work->closes);
        self::assertSame($stopFailure, self::failureOf($agent->onStop(...)));
        self::assertSame(1, $work->closes);
        self::assertSame([$run], $work->steps);

        $replacement = new I18nCatalogUpdateAgent();
        $replacement->onStart();
        self::start($replacement, new ScriptedCatalogUpdateWork());
    }

    public function testAStartHookThatCannotRecoverKeepsTheSameAgentClosedUntilItsTickRecovers(): void
    {
        $failure = new HilosException('recovery finish failed');
        $open = $this->history::initEmpty();
        $open->add($this->attempt);
        $this->history->expects($this->exactly(3))->method('openAttempts')->willReturnOnConsecutiveCalls(
            $open,
            $this->history::initEmpty(),
            $this->history::initEmpty(),
        );
        $this->useWitnessHolder();
        $this->attemptActions->expects($this->exactly(2))->method('finish')
            ->with(CatalogUpdateOutcome::Interrupted, 143)
            ->willReturnCallback(static function () use ($failure): bool {
                static $writes = 0;
                if (++$writes === 1) {
                    throw $failure;
                }

                return true;
            });
        $this->historyActions->expects($this->once())->method('open')->willReturn($this->attempt);
        $agent = new I18nCatalogUpdateAgent();
        $work = new ScriptedCatalogUpdateWork();

        self::assertSame($failure, self::failureOf($agent->onStart(...)));
        self::assertNull($agent->startUpdate(CatalogUpdateRequest::manual(), $work));
        self::assertNull($agent->activeRun());
        $agent->onTick();
        self::assertSame(['[WARNING] Catalog update previous-run recovered after interruption'], $this->journal());
        self::start($agent, $work);
    }

    public function testRecoveryScansAgainOnLaterTicksWithReconnectRetriesDisabled(): void
    {
        $objects = RecoveryScanCatalogUpdateObjects::initEmpty();
        $failure = new GoneAwayException('The recovery connection is unavailable');
        $scopes = [];
        RecoveryScanCatalogUpdateEntity::$scan = static function () use (&$scopes, $failure): EntityCollection {
            $scopes[] = new ReflectionProperty(Database::class, 'reconnectWithoutRetry')->getValue();
            if (count($scopes) < 3) {
                throw $failure;
            }

            return EntityCollection::empty();
        };
        $this->useWitnessHolder();
        $this->history->expects($this->exactly(4))->method('openAttempts')->willReturnCallback(function () use ($objects): I18nCatalogUpdates {
            $objects->openAttempts();

            return $this->history::initEmpty();
        });
        $this->historyActions->expects($this->once())->method('open')->willReturn($this->attempt);
        $agent = new I18nCatalogUpdateAgent();
        $work = new ScriptedCatalogUpdateWork();

        try {
            self::assertSame($failure, self::failureOf($agent->onStart(...)));
            self::assertSame($failure, self::failureOf($agent->onTick(...)));
            self::assertNull($agent->startUpdate(CatalogUpdateRequest::scheduled(), $work));
            $agent->onTick();
            self::start($agent, $work);
        } finally {
            RecoveryScanCatalogUpdateEntity::$scan = null;
        }

        $index = RecoveryScanCatalogUpdateEntity::getDatabase()->connectionIndex;
        self::assertSame([[$index => true], [$index => true], [$index => true], [$index => true]], $scopes);
        self::assertSame([], new ReflectionProperty(Database::class, 'reconnectWithoutRetry')->getValue());
    }

    /** @return I18nCatalogUpdateAgent Started agent with successful default writes */
    private function startedAgent(): I18nCatalogUpdateAgent
    {
        $this->historyActions->method('open')->willReturn($this->attempt);
        $this->attemptActions->method('finish')->willReturn(true);

        return $this->agentWithEmptyHistory();
    }

    /** @return I18nCatalogUpdateAgent Started agent with no open attempts to recover */
    private function agentWithEmptyHistory(): I18nCatalogUpdateAgent
    {
        $this->useWitnessHolder();
        $this->history->method('openAttempts')->willReturn($this->history::initEmpty());
        $agent = new I18nCatalogUpdateAgent();
        $agent->onStart();

        return $agent;
    }

    private function useWitnessHolder(): void
    {
        $this->witnessActions->method('claim')->willReturnCallback(function (?string $previous, string $next): bool {
            self::assertSame($this->holder, $previous);
            self::assertNotSame($previous, $next);
            $this->holder = $next;

            return true;
        });
    }

    /**
     * @param I18nCatalogUpdateAgent $agent Free agent
     * @param ScriptedCatalogUpdateWork $work Work of the attempt
     * @return CatalogUpdateRun Attempt accepted for a person's request of every group
     */
    private static function start(I18nCatalogUpdateAgent $agent, ScriptedCatalogUpdateWork $work): CatalogUpdateRun
    {
        $run = $agent->startUpdate(CatalogUpdateRequest::manual(), $work);
        self::assertInstanceOf(CatalogUpdateRun::class, $run);

        return $run;
    }

    /**
     * @param callable(): void $call Call expected to fail
     * @return ?Throwable What it threw, or null when it returned
     */
    private static function failureOf(callable $call): ?Throwable
    {
        try {
            $call();
        } catch (Throwable $failure) {
            return $failure;
        }

        return null;
    }

    /** @return list<string> Lines of the agent's journal without their stamps, the error stream after the main one */
    private function journal(): array
    {
        $lines = [];
        foreach ([false, true] as $errorStream) {
            $path = AgentLogStream::pathFor($this->logDirectory, HilosAgentType::HILOS_I18N_CATALOG_UPDATE, $errorStream);
            if (is_file($path)) {
                $lines = [...$lines, ...file($path, FILE_IGNORE_NEW_LINES)];
            }
        }

        return array_map(static fn (string $line): string => preg_replace('/^\[[^]]+] /', '', $line), $lines);
    }

    /**
     * @param CatalogUpdateTrigger $trigger Expected trigger
     * @param bool $names Expected choice of the names
     * @param bool $countries Expected choice of the countries with currencies
     * @param bool $flags Expected choice of the flags
     * @param CatalogUpdateRequest $request Request under test
     */
    private static function assertRequest(
        CatalogUpdateTrigger $trigger,
        bool $names,
        bool $countries,
        bool $flags,
        CatalogUpdateRequest $request,
    ): void {
        self::assertSame($trigger, $request->trigger);
        self::assertSame(
            ['names' => $names, 'countries' => $countries, 'flags' => $flags],
            ['names' => $request->names, 'countries' => $request->countries, 'flags' => $request->flags],
        );
    }
}

/** Replaces the query at the Entity entrance while running the production history reader. */
final class RecoveryScanCatalogUpdateEntity extends CatalogUpdateEntity
{
    /** @var ?Closure(): EntityCollection */
    public static ?Closure $scan = null;

    public static function get(
        array|string $filters = [],
        array|string $filtersParam = [],
        array|string $orderBy = [],
        int $limit = TableConstants::NO_LIMIT,
        int $offset = 0,
    ): EntityCollection {
        return (self::$scan)();
    }
}

final class RecoveryScanCatalogUpdateObject extends CatalogUpdateObject
{
    public const string ENTITY_CLASS = RecoveryScanCatalogUpdateEntity::class;
}

final class RecoveryScanCatalogUpdateObjects extends CatalogUpdateObjects
{
    public const string OBJECT_CLASS = RecoveryScanCatalogUpdateObject::class;
}
