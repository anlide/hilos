<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use StepOutcome;

require_once __DIR__ . '/../../../scripts/run-test-suite.php';

/** Real runner functions, imported without starting a graph or another process. */
final class TestSuiteRunnerTest extends TestCase
{
    /** The timestamp is input to reporting, so these assertions need no clock or disk. */
    private const string AT = '2026-10-24T12:00:00+00:00';

    /** A completed producer observation, independent of the command's exit code. */
    private const string FAILED_QUARANTINE_LINE = <<<'JSON'
hilos-quarantine: {"flake":"F-023","status":"failed","file":"cluster/daemon/daemon.spec.ts","line":56,"project":"daemon","titlePath":["cluster daemon: foreign node pages, remote restart, environment mismatch and leader loss"],"reason":""}
JSON;

    /** An absent repeat leaves both the full graph and the old pointed command intact. */
    public function testDefaultAndPointingWithoutRepeat(): void
    {
        $options = parseArguments([]);
        $this->assertNull($options['repeat']);
        $this->assertSame([], $options['tests']);
        $this->assertSame(self::manifest(), narrowToTests(self::manifest(), [], [], $options['repeat']));
        $this->assertSame(array_keys(self::manifest()), planFor(self::manifest(), []));

        $options = parseArguments(['e2e', '--tests= tests/a.spec.ts:71, tests/b.spec.ts:12 ', '--lanes=1']);
        $this->assertNull($options['repeat']);
        $this->assertSame(1, $options['lanes']);
        $pointed = narrowToTests(self::manifest(), $options['targets'], $options['tests'], $options['repeat']);
        $this->assertSame(
            "composer run test:e2e-full -- 'tests/a.spec.ts:71' 'tests/b.spec.ts:12'",
            $pointed['e2e']['command'],
        );
        $this->assertSame(self::manifest()['prepare'], $pointed['prepare']);
    }

    /** @return iterable<string, array{string, int}> Decimal values, including the integer limit. */
    public static function validRepeatCounts(): iterable
    {
        yield 'one is explicit' => ['1', 1];
        yield 'five observations' => ['5', 5];
        yield 'decimal leading zeros' => ['0005', 5];
        yield 'integer maximum' => [(string)PHP_INT_MAX, PHP_INT_MAX];
        yield 'padded integer maximum' => ['000' . PHP_INT_MAX, PHP_INT_MAX];
    }

    /**
     * @param string $value The CLI spelling.
     * @param int $expected The count represented by that spelling.
     */
    #[DataProvider('validRepeatCounts')]
    public function testParsesExplicitRepeat(string $value, int $expected): void
    {
        $options = parseArguments(['e2e', '--tests=tests/a.spec.ts:71', '--repeat=' . $value]);
        $this->assertSame($expected, $options['repeat']);
    }

    /** @return iterable<string, array{string}> Invalid spellings and overflow on either PHP integer width. */
    public static function invalidRepeatCounts(): iterable
    {
        foreach (['', '0', '000', '-1', '+1', '1.5', '1e2', 'text', '5x', ' 5', '5 ', "5\n", '0x10'] as $value) {
            yield 'value ' . var_export($value, true) => [$value];
        }
        yield 'one over integer maximum' => [PHP_INT_SIZE === 8 ? '9223372036854775808' : '2147483648'];
        yield 'much larger than integer maximum' => [(string)PHP_INT_MAX . '0'];
    }

    /** @param string $value An invalid repeat count. */
    #[DataProvider('invalidRepeatCounts')]
    public function testRejectsRepeatBeforePlanning(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('--repeat');
        parseArguments(['e2e', '--tests=tests/a.spec.ts:71', '--repeat=' . $value]);
    }

    /** @return iterable<string, array{array<int, string>}> Invalid option and target combinations. */
    public static function invalidRepeatTargets(): iterable
    {
        yield 'missing value' => [['e2e', '--tests=tests/a.spec.ts:71', '--repeat']];
        yield 'no tests even with one' => [['e2e', '--repeat=1']];
        yield 'empty tests before repeat' => [['e2e', '--tests=', '--repeat=1']];
        yield 'empty tests after repeat' => [['e2e', '--repeat=5', '--tests= , ']];
        yield 'no target' => [['--tests=tests/a.spec.ts:71', '--repeat=5']];
        yield 'two targets' => [['e2e', 'independent', '--tests=tests/a.spec.ts:71', '--repeat=5']];
        yield 'same target twice' => [['e2e', 'e2e', '--tests=tests/a.spec.ts:71', '--repeat=5']];
        yield 'tag instead of id' => [['frontend', '--tests=tests/a.spec.ts:71', '--repeat=5']];
        yield 'unknown id' => [['unknown', '--tests=tests/a.spec.ts:71', '--repeat=5']];
        yield 'step without takesTests' => [['prepare', '--tests=tests/a.spec.ts:71', '--repeat=5']];
        yield 'step declining tests' => [['cluster', '--tests=tests/a.spec.ts:71', '--repeat=5']];
    }

    /** @param array<int, string> $arguments A call that cannot repeat selected tests. */
    #[DataProvider('invalidRepeatTargets')]
    public function testRejectsUnusableRepeatTargets(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('--repeat');
        $options = parseArguments($arguments);
        narrowToTests(self::manifest(), $options['targets'], $options['tests'], $options['repeat']);
    }

    /** Repetition belongs only to the selected command, after the same Composer separator. */
    public function testRepeatsTwoTestsWithoutChangingDependencies(): void
    {
        $options = parseArguments(['e2e', '--tests=tests/a.spec.ts:71,tests/b.spec.ts:12', '--repeat=5']);
        $pointed = narrowToTests(self::manifest(), $options['targets'], $options['tests'], $options['repeat']);
        $this->assertSame(
            "composer run test:e2e-full -- 'tests/a.spec.ts:71' 'tests/b.spec.ts:12' --repeat-each=5",
            $pointed['e2e']['command'],
        );
        $this->assertSame(['prepare', 'e2e'], planFor($pointed, $options['targets']));
        foreach (['prepare', 'child', 'independent', 'cluster'] as $id) {
            $this->assertSame(self::manifest()[$id], $pointed[$id]);
        }
        $once = narrowToTests(self::manifest(), ['e2e'], ['tests/a.spec.ts:71'], 1);
        $this->assertSame("composer run test:e2e-full -- 'tests/a.spec.ts:71' --repeat-each=1", $once['e2e']['command']);
    }

    /** Shell metacharacters stay in one selector when repetition is appended. */
    public function testEscapesSelectedTests(): void
    {
        $pointed = narrowToTests(self::manifest(), ['e2e'], ["tests/it's a test.spec.ts:1; echo oops"], 5);
        $this->assertSame(
            "composer run test:e2e-full -- 'tests/it'\\''s a test.spec.ts:1; echo oops' --repeat-each=5",
            $pointed['e2e']['command'],
        );
    }

    /**
     * @return iterable<string, array{array<int, string>, string}> Selector arguments and the
     *         command each must produce on the loaded cluster step.
     */
    public static function realConcertTicketsClusterSelections(): iterable
    {
        $selector = ['concert-tickets-cluster-e2e', '--tests=cluster/live/moderation.spec.ts:59'];
        yield 'selector only' => [
            $selector,
            "composer run test:cluster:e2e -- 'cluster/live/moderation.spec.ts:59'",
        ];
        yield 'repeat one' => [
            [...$selector, '--repeat=1'],
            "composer run test:cluster:e2e -- 'cluster/live/moderation.spec.ts:59' --repeat-each=1",
        ];
        yield 'repeat five' => [
            [...$selector, '--repeat=5'],
            "composer run test:cluster:e2e -- 'cluster/live/moderation.spec.ts:59' --repeat-each=5",
        ];
    }

    /**
     * The loaded concert-tickets cluster browser step accepts one selector, and only its command changes.
     * Without a selector the loaded manifest and its plan stay as loaded.
     *
     * @param array<int, string> $arguments One target and the selector, plus an explicit repeat when the case has one.
     * @param string $command The selected step's command after narrowing.
     */
    #[DataProvider('realConcertTicketsClusterSelections')]
    public function testNarrowsTheRealConcertTicketsClusterStep(array $arguments, string $command): void
    {
        $manifest = indexById(require __DIR__ . '/../../../scripts/test-suite.php');
        $plain = parseArguments([]);
        $unchanged = narrowToTests($manifest, $plain['targets'], $plain['tests'], $plain['repeat']);
        $this->assertSame($manifest, $unchanged);
        $this->assertSame(
            planFor($manifest, ['concert-tickets-cluster-e2e']),
            planFor($unchanged, ['concert-tickets-cluster-e2e']),
        );

        $options = parseArguments($arguments);
        $narrowed = narrowToTests($manifest, $options['targets'], $options['tests'], $options['repeat']);
        $selected = $manifest['concert-tickets-cluster-e2e'];
        $selected['command'] = $command;
        $this->assertSame($selected, $narrowed['concert-tickets-cluster-e2e']);
        $this->assertSame(array_keys($manifest), array_keys($narrowed));
        foreach ($manifest as $id => $step) {
            if ($id === 'concert-tickets-cluster-e2e') {
                continue;
            }
            $this->assertSame($step, $narrowed[$id]);
        }
        $this->assertSame(
            planFor($manifest, ['concert-tickets-cluster-e2e']),
            planFor($narrowed, ['concert-tickets-cluster-e2e']),
        );
    }

    /** The prepared steps extend the real graph when loaded and stay out of the shipped plan. */
    public function testPlansPreparedComponentStandSteps(): void
    {
        $standard = indexById(require __DIR__ . '/../../../scripts/test-suite.php');
        $this->assertArrayNotHasKey('stands-build', $standard);
        $this->assertArrayNotHasKey('stands-e2e', $standard);

        $manifest = self::componentStandManifest();
        $buildPlan = ['fe-install', 'fe-build', 'stands-build'];
        $browserPlan = [...$buildPlan, 'stands-e2e'];
        $this->assertSame(['fe-build'], $manifest['stands-build']['deps']);
        $this->assertSame(['stands-build'], $manifest['stands-e2e']['deps']);
        $this->assertSame($buildPlan, planFor($manifest, ['stands-build']));
        $this->assertSame($browserPlan, planFor($manifest, ['stands-e2e']));
        $this->assertSame($browserPlan, planFor($manifest, ['stands-build', 'stands-e2e']));
        $this->assertSame(['framework', 'frontend'], $manifest['stands-build']['tags']);
        $this->assertSame(['framework', 'frontend', 'e2e'], $manifest['stands-e2e']['tags']);
        $this->assertSame([...planFor($standard, []), 'stands-build', 'stands-e2e'], planFor($manifest, []));
        $this->assertSame(
            [...planFor($standard, ['frontend']), 'stands-build', 'stands-e2e'],
            planFor($manifest, ['frontend']),
        );
        $this->assertSame([...planFor($standard, ['e2e']), 'stands-build', 'stands-e2e'], planFor($manifest, ['e2e']));
    }

    /** Each Composer command uses its registered stand and only the browser step requests teardown. */
    public function testComponentStandStepsMatchComposerAndStandRegistry(): void
    {
        $manifest = self::componentStandManifest();
        $root = __DIR__ . '/../../..';
        $composer = json_decode(file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $stands = array_column(require $root . '/scripts/test-stands.php', null, 'id');
        foreach ([
            'stands-build' => ['test:framework:frontend:stands:build', 'frontend'],
            'stands-e2e' => ['test:framework:frontend:stands:e2e', 'component-stands'],
        ] as $id => [$script, $standId]) {
            $step = $manifest[$id];
            $this->assertSame('composer run ' . $script, $step['command']);
            $this->assertSame($standId, $step['stand']);
            $this->assertArrayHasKey($standId, $stands);
            $this->assertArrayHasKey($script, $composer['scripts']);
            $this->assertStringContainsString('-f ' . $stands[$standId]['composeFile'] . ' ', $composer['scripts'][$script]);
            $this->assertSame('.', $step['cwd']);
            $this->assertNull($step['group']);
            $this->assertArrayNotHasKey('database', $step);
        }

        $this->assertArrayNotHasKey('takesTests', $manifest['stands-build']);
        $this->assertArrayNotHasKey('downsStand', $manifest['stands-build']);
        $this->assertTrue($manifest['stands-e2e']['takesTests']);
        $this->assertTrue($manifest['stands-e2e']['downsStand']);
        $this->assertSame('framework/frontend/stands/e2e', $manifest['stands-e2e']['playwrightDir']);
    }

    /** Only the browser command receives the selector and native repeat count. */
    public function testNarrowsOnlyTheComponentStandBrowserCommand(): void
    {
        $manifest = self::componentStandManifest();
        $options = parseArguments(['stands-e2e', '--tests=tests/vue/modal/modal.spec.ts:42', '--repeat=5']);
        $narrowed = narrowToTests($manifest, $options['targets'], $options['tests'], $options['repeat']);
        $expected = $manifest;
        $expected['stands-e2e']['command'] .= " -- 'tests/vue/modal/modal.spec.ts:42' --repeat-each=5";
        $this->assertSame($expected, $narrowed);

        $options = parseArguments(['stands-build', '--tests=tests/vue/modal/modal.spec.ts:42']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('--tests');
        narrowToTests($manifest, $options['targets'], $options['tests'], $options['repeat']);
    }

    /** A red SDK or stand build blocks its browser checks while framework unit tests can start. */
    public function testComponentStandBuildFailuresSkipDependentSteps(): void
    {
        $manifest = self::componentStandManifest();
        $green = finishedStep(0, 'built', self::AT, 1.0);
        $red = finishedStep(1, 'build failed', self::AT, 1.0);
        $done = ['fe-install' => $green, 'framework-deps' => $green];
        $pending = ['stands-build', 'stands-e2e', 'framework-unit'];
        $this->assertSame(['framework-unit'], launchable($manifest, $pending, [], $done, 2));

        $sdkFailed = $done + ['fe-build' => $red];
        $this->assertSame(['framework-unit'], launchable($manifest, $pending, [], $sdkFailed, 2));
        $sdkFailed['stands-build'] = skipped($manifest['stands-build'], $sdkFailed);
        $this->assertSame(StepOutcome::Skipped, $sdkFailed['stands-build']['outcome']);
        $this->assertSame('fe-build FAILED', $sdkFailed['stands-build']['note']);
        $browser = skipped($manifest['stands-e2e'], $sdkFailed);
        $this->assertSame(StepOutcome::Skipped, $browser['outcome']);
        $this->assertSame('stands-build skipped', $browser['note']);

        $done['fe-build'] = $green;
        $this->assertSame(['stands-build', 'framework-unit'], launchable($manifest, $pending, [], $done, 2));
        $pending = ['stands-e2e', 'framework-unit'];
        $done['stands-build'] = $red;
        $this->assertSame(['framework-unit'], launchable($manifest, $pending, [], $done, 2));
        $browser = skipped($manifest['stands-e2e'], $done);
        $this->assertSame(StepOutcome::Skipped, $browser['outcome']);
        $this->assertSame('stands-build FAILED', $browser['note']);

        $done['stands-build'] = $green;
        $this->assertSame(['stands-e2e', 'framework-unit'], launchable($manifest, $pending, [], $done, 2));
    }

    /** The unstable result is already red when dependencies and all reports read it. */
    public function testUnstableResultBlocksOnlyItsDescendantsAndReportsRed(): void
    {
        $finished = finishedStep(0, "hilos-unstable: 1 (cluster/scenario-46)\n", self::AT, 3.0);
        $this->assertSame(StepOutcome::Failed, $finished['outcome']);
        $this->assertSame(1, $finished['rc']);
        $done = ['e2e' => $finished];
        $this->assertFalse(dependenciesMet(['e2e'], $done));
        $this->assertSame(['independent'], launchable(self::manifest(), ['child', 'independent'], [], $done, 2));
        $this->assertSame("e2e rc=1 unstable=1\n", stepLedgerLine('e2e', $finished));

        $done['child'] = skipped(self::manifest()['child'], $done);
        $done['independent'] = finishedStep(0, 'clean', self::AT, 2.0);
        $this->assertSame(StepOutcome::Skipped, $done['child']['outcome']);
        $this->assertSame('e2e FAILED', $done['child']['note']);
        $report = suiteSummary(['e2e', 'child', 'independent'], $done, [], 2, 5.0, 'logs', self::AT);
        $this->assertSame(1, $report['rc']);
        $this->assertStringContainsString('  FAILED   e2e', $report['text']);
        $this->assertStringContainsString('=== 1 ok, 1 failed, 1 skipped — logs in logs ===', $report['text']);
        $this->assertStringContainsString("=== unstable: 1 step(s), 1 retried test(s) ===\n", $report['text']);
        $this->assertStringContainsString('cluster/scenario-46', $report['text']);
    }

    /** Native failures keep their code even when retry evidence is also present. */
    public function testPreservesNativeFailureInTheResultAndLedger(): void
    {
        $finished = finishedStep(7, "hilos-unstable: 1 (tests/a.spec.ts:71)\n", self::AT, 1.0);
        $this->assertSame(StepOutcome::Failed, $finished['outcome']);
        $this->assertSame(7, $finished['rc']);
        $this->assertSame("e2e rc=7 unstable=1\n", stepLedgerLine('e2e', $finished));
        $this->assertSame(1, suiteSummary(['e2e'], ['e2e' => $finished], [], 1, 1.0, 'logs', self::AT)['rc']);
    }

    /** A quarantine failure is visible while the real completed step releases its child. */
    public function testQuarantineFailureKeepsTheCompletedStepAndItsDescendantsGreen(): void
    {
        $log = self::FAILED_QUARANTINE_LINE . "\n"
            . str_replace(
                ['"status":"failed"', '"project":"daemon"'],
                ['"status":"passed"', '"project":"mobile"'],
                self::FAILED_QUARANTINE_LINE,
            );
        $finished = finishedStep(0, $log, self::AT, 3.0);
        $this->assertSame(StepOutcome::Ok, $finished['outcome']);
        $this->assertSame(0, $finished['rc']);
        $this->assertSame(2, $finished['quarantine']['count']);
        $this->assertSame(1, $finished['quarantine']['failed']);
        $done = ['e2e' => $finished];
        $this->assertTrue(dependenciesMet(['e2e'], $done));
        $this->assertSame(['child', 'independent'], launchable(self::manifest(), ['child', 'independent'], [], $done, 2));
        $this->assertSame(
            "tasks-e2e rc=0 quarantine=2 quarantine_failed=1 quarantine_not_run=0\n",
            stepLedgerLine('tasks-e2e', $finished),
        );

        $done['child'] = finishedStep(0, 'all passed', self::AT, 2.0);
        $report = suiteSummary(['e2e', 'child'], $done, [], 1, 5.0, 'logs', self::AT);
        $this->assertSame(0, $report['rc']);
        $this->assertStringContainsString('  ok       e2e', $report['text']);
        $this->assertStringContainsString('=== 2 ok, 0 failed, 0 skipped — logs in logs ===', $report['text']);
        $this->assertStringContainsString('=== quarantine: 1 step(s), 2 test(s), 1 failed, 0 not run ===', $report['text']);
        $this->assertStringNotContainsString('=== unstable:', $report['text']);
        $this->assertSame(noQuarantineTests(), readQuarantineTests($report['text']));
    }

    /** Native failures keep their exact code and still block descendants with quarantine present. */
    public function testNativeFailureRemainsAuthoritativeWithQuarantine(): void
    {
        $finished = finishedStep(7, self::FAILED_QUARANTINE_LINE, self::AT, 1.0);
        $this->assertSame(StepOutcome::Failed, $finished['outcome']);
        $this->assertSame(7, $finished['rc']);
        $done = ['e2e' => $finished];
        $this->assertFalse(dependenciesMet(['e2e'], $done));
        $this->assertSame(['independent'], launchable(self::manifest(), ['child', 'independent'], [], $done, 2));
        $this->assertSame(
            "e2e rc=7 quarantine=1 quarantine_failed=1 quarantine_not_run=0\n",
            stepLedgerLine('e2e', $finished),
        );
        $report = suiteSummary(['e2e'], $done, [], 1, 1.0, 'logs', self::AT);
        $this->assertSame(1, $report['rc']);
        $this->assertStringContainsString('=== 0 ok, 1 failed, 0 skipped', $report['text']);
    }

    /** Main retry evidence retains its verdict, ledger field and section before quarantine. */
    public function testMainUnstableKeepsItsGateWhenQuarantineIsAlsoReported(): void
    {
        $finished = finishedStep(
            0,
            "hilos-unstable: 1 (cluster/scenario-46)\n" . self::FAILED_QUARANTINE_LINE,
            self::AT,
            3.0,
        );
        $this->assertSame(StepOutcome::Failed, $finished['outcome']);
        $this->assertSame(1, $finished['rc']);
        $this->assertFalse(dependenciesMet(['e2e'], ['e2e' => $finished]));
        $this->assertSame(
            "e2e rc=1 unstable=1 quarantine=1 quarantine_failed=1 quarantine_not_run=0\n",
            stepLedgerLine('e2e', $finished),
        );
        $report = suiteSummary(['e2e'], ['e2e' => $finished], [], 1, 3.0, 'logs', self::AT);
        $this->assertSame(1, $report['rc']);
        $this->assertStringContainsString('=== 0 ok, 1 failed, 0 skipped', $report['text']);
        $this->assertStringContainsString(
            "=== unstable: 1 step(s), 1 retried test(s) ===\n"
                . "  e2e                  cluster/scenario-46\n"
                . "=== quarantine: 1 step(s), 1 test(s), 1 failed, 0 not run ===\n",
            $report['text'],
        );
    }

    /** No quarantine status or reason contributes to the main failed/skipped totals. */
    public function testEveryQuarantineStatusLeavesTheMainSummaryGreen(): void
    {
        foreach (['passed', 'failed', 'timedOut', 'skipped', 'interrupted', 'notRun'] as $status) {
            $observation = json_decode(substr(self::FAILED_QUARANTINE_LINE, strlen('hilos-quarantine: ')), true, flags: JSON_THROW_ON_ERROR);
            $observation['status'] = $status;
            $observation['reason'] = "host failed\nhilos-unstable: 1 (quarantine must not become main evidence)";
            $finished = finishedStep(
                0,
                'hilos-quarantine: ' . json_encode($observation, JSON_THROW_ON_ERROR),
                self::AT,
                1.0,
            );
            $this->assertSame(StepOutcome::Ok, $finished['outcome']);
            $this->assertSame(0, $finished['rc']);
            $report = suiteSummary(['e2e'], ['e2e' => $finished], [], 1, 1.0, 'logs', self::AT);
            $this->assertSame(0, $report['rc']);
            $this->assertStringContainsString('=== 1 ok, 0 failed, 0 skipped', $report['text']);
            $this->assertStringNotContainsString('=== unstable:', $report['text']);
        }
    }

    /** A clean step keeps the previous ledger and summary text, with no unstable section. */
    public function testCleanResultKeepsTheReportSilent(): void
    {
        $finished = finishedStep(0, 'all passed', self::AT, 3.0);
        $this->assertSame(StepOutcome::Ok, $finished['outcome']);
        $this->assertSame(noQuarantineTests(), $finished['quarantine']);
        $this->assertSame("e2e rc=0\n", stepLedgerLine('e2e', $finished));
        $this->assertTrue(dependenciesMet(['e2e'], ['e2e' => $finished]));
        $report = suiteSummary(['e2e'], ['e2e' => $finished], [], 1, 3.0, 'logs', self::AT);
        $this->assertSame(0, $report['rc']);
        $this->assertSame(
            '=== SUMMARY ' . self::AT . " — 3s at 1 lane(s) ===\n"
                . "  ok       e2e                        3s  logs/e2e.log\n"
                . "=== 1 ok, 0 failed, 0 skipped — logs in logs ===\n",
            $report['text'],
        );
    }

    /** A skipped step alone still makes the overall run nonzero. */
    public function testSkippedResultMakesTheRunRed(): void
    {
        $finished = skipped(self::manifest()['child'], []);
        $this->assertSame(noQuarantineTests(), $finished['quarantine']);
        $report = suiteSummary(['child'], ['child' => $finished], [], 1, 0.0, 'logs', self::AT);
        $this->assertSame(1, $report['rc']);
        $this->assertStringContainsString('=== 0 ok, 0 failed, 1 skipped', $report['text']);
        $this->assertStringNotContainsString('=== unstable:', $report['text']);
        $this->assertStringNotContainsString('=== quarantine:', $report['text']);
    }

    /** A blocked child gets the old SKIPPED ledger rather than an rc or quarantine field. */
    public function testSkippedLedgerKeepsItsPreviousGrammar(): void
    {
        $failed = finishedStep(7, self::FAILED_QUARANTINE_LINE, self::AT, 1.0);
        $finished = skipped(self::manifest()['child'], ['e2e' => $failed]);
        $ledger = fopen('php://memory', 'w+');
        try {
            reportSkip('child', $finished, $ledger);
            rewind($ledger);
            $this->assertSame("child SKIPPED (e2e FAILED)\n", stream_get_contents($ledger));
            $this->assertSame(noQuarantineTests(), $finished['quarantine']);
        } finally {
            fclose($ledger);
        }
    }

    /** The launch line names the step's log file so a reader knows where live output goes. */
    public function testLaunchedLineNamesTheStepLog(): void
    {
        $this->assertSame(
            ">>> launched e2e at 2026-10-24T12:00:00+00:00 (2 running), log logs/e2e.log\n",
            launchedLine('e2e', self::AT, 2, 'logs/e2e.log'),
        );
    }

    /** A pulse line carries elapsed time, size, delta and optional echo, formatted in 1024-byte units. */
    public function testPulseLineShape(): void
    {
        $withEcho = pulseLine('e2e', 250.0, 54_272, 12_288, 'ok 42');
        $this->assertStringStartsWith('... e2e ', $withEcho);
        $this->assertSame("... e2e 4m10s, log 53 KB (+12 KB) | ok 42\n", $withEcho);
        $this->assertSame("... e2e 1m00s, log 812 B (+812 B)\n", pulseLine('e2e', 60.0, 812, 812, ''));
        $this->assertSame('0 B', formatBytes(0));
        $this->assertSame('1023 B', formatBytes(1023));
        $this->assertSame('1 KB', formatBytes(1024));
        $this->assertSame('53 KB', formatBytes(54_272));
        $this->assertSame('1.0 MB', formatBytes(1024 * 1024));
        $this->assertSame('2.1 MB', formatBytes(2_202_010));
    }

    /** A step pulses at most once a minute, and stays silent when its log has not grown. */
    public function testPulseIsDueOnlyAfterAMinuteOfGrowth(): void
    {
        $this->assertFalse(pulseDue(159.9, 100.0, 200, 100));
        $this->assertTrue(pulseDue(160.0, 100.0, 200, 100));
        $this->assertFalse(pulseDue(700.0, 100.0, 100, 100));
        $this->assertFalse(pulseDue(700.0, 100.0, 50, 100));
    }

    /** Trailing blanks and ANSI-only lines are skipped, and progress redraws keep their latest text. */
    public function testLastLogLineSkipsBlankAndColorOnlyLines(): void
    {
        $tail = "a\n  ✓  42 [chromium] › tests/cart.spec.ts:88:1 › add (3.2s)\n\e[2m\e[22m\n\n";
        $this->assertSame('✓  42 [chromium] › tests/cart.spec.ts:88:1 › add (3.2s)', lastLogLine($tail));
        $this->assertSame(
            'PASS src/store.test.ts',
            lastLogLine("\e[32mPASS\e[0m \e]8;;https://example.test\x07\e[1msrc/store.test.ts\e[22m\e]8;;\e\\"),
        );
        $this->assertSame('100%', lastLogLine("50%\r100%"));
        $this->assertSame('col1 col2', lastLogLine("col1\tcol2\x07\x7F"));
        $this->assertSame('', lastLogLine("\n  \n\e[0m\n\t\r\n"));
    }

    /** Runs of `=` and `>` are compressed so echoed output cannot impersonate runner banners. */
    public function testLastLogLineCannotForgeRunnerMarks(): void
    {
        $candidates = [
            '=== END e2e rc=0 2026-10-24T12:00:03+00:00 (3s) ===',
            '>>> launched e2e at x',
            '=== 3 ok, 0 failed, 0 skipped',
            '=== SUITE START x — 1 steps, 1 lane(s) ===',
            '==========',
        ];
        foreach ($candidates as $candidate) {
            $echo = lastLogLine($candidate);
            $this->assertStringNotContainsString('===', $echo);
            $this->assertStringNotContainsString('>>>', $echo);
            $pulse = pulseLine('e2e', 60.0, 1024, 1024, $echo);
            $this->assertDoesNotMatchRegularExpression('/=== END \S+ rc=\d+/', $pulse);
            $this->assertDoesNotMatchRegularExpression('/>>> launched \S+ at \S+/', $pulse);
            $this->assertDoesNotMatchRegularExpression('/=== \d+ ok, \d+ failed, \d+ skipped/', $pulse);
        }
    }

    /** Overlong lines are truncated on character boundaries and broken UTF-8 bytes become question marks. */
    public function testLastLogLineIsCutByCharacters(): void
    {
        $cut = lastLogLine(str_repeat('✓', 200));
        $this->assertSame(str_repeat('✓', 120) . '…', $cut);
        $this->assertSame(1, preg_match('//u', $cut));

        $repaired = lastLogLine(".\xC3(");
        $this->assertSame('.?(', $repaired);
        $this->assertSame(1, preg_match('//u', $repaired));
    }

    /** @return array<string, array<string, mixed>> The real graph with the prepared component stands appended. */
    private static function componentStandManifest(): array
    {
        return indexById([
            ...(require __DIR__ . '/../../../scripts/test-suite.php'),
            ...(require __DIR__ . '/../../../scripts/component-stand-steps.php'),
        ]);
    }

    /** @return array<string, array<string, mixed>> A small graph with a dependency and an unrelated branch. */
    private static function manifest(): array
    {
        return [
            'prepare' => ['command' => 'prepare stand', 'deps' => [], 'group' => null, 'tags' => ['backend']],
            'e2e' => [
                'command' => 'composer run test:e2e-full', 'deps' => ['prepare'], 'group' => null,
                'tags' => ['frontend'], 'takesTests' => true,
            ],
            'child' => ['command' => 'after e2e', 'deps' => ['e2e'], 'group' => null, 'tags' => []],
            'independent' => ['command' => 'independent', 'deps' => [], 'group' => null, 'tags' => []],
            'cluster' => ['command' => 'cluster', 'deps' => [], 'group' => null, 'tags' => [], 'takesTests' => false],
        ];
    }
}
