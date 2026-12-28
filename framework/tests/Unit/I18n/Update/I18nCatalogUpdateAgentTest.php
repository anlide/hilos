<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n\Update;

use Error;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Exception\ValidationException;
use Hilos\HilosException;
use Hilos\I18n\Update\CatalogUpdateRequest;
use Hilos\I18n\Update\CatalogUpdateRun;
use Hilos\I18n\Update\CatalogUpdateStep;
use Hilos\I18n\Update\CatalogUpdateTrigger;
use Hilos\I18n\Update\I18nCatalogUpdateAgent;
use Hilos\Log\AgentLogStream;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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

    protected function setUp(): void
    {
        parent::setUp();

        $this->logDirectory = sys_get_temp_dir() . '/hilos-catalog-update-' . getmypid() . '-' . hrtime(true);
        mkdir($this->logDirectory);
        Logger::setLogFile($this->logDirectory . '/daemon.log');
    }

    protected function tearDown(): void
    {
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
        $agent = new I18nCatalogUpdateAgent();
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
        $agent = new I18nCatalogUpdateAgent();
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
        $agent = new I18nCatalogUpdateAgent();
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
        $agent = new I18nCatalogUpdateAgent();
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
        $agent = new I18nCatalogUpdateAgent();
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
        $agent = new I18nCatalogUpdateAgent();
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
        $agent = new I18nCatalogUpdateAgent();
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
        $agent = new I18nCatalogUpdateAgent();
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
        $agent = new I18nCatalogUpdateAgent();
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
