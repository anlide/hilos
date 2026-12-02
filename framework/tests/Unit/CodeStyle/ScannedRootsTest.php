<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\CodeStyle;

use Hilos\Tests\CodeStyle\RootKind;
use Hilos\Tests\CodeStyle\Rule\AgentSignalPayloadRule;
use Hilos\Tests\CodeStyle\Rule\BlockingResolutionRule;
use Hilos\Tests\CodeStyle\Rule\CodeFqnRule;
use Hilos\Tests\CodeStyle\Rule\CollectionItemNarrowingRule;
use Hilos\Tests\CodeStyle\Rule\CollectionObjectListRule;
use Hilos\Tests\CodeStyle\Rule\CollectionSqlReadRule;
use Hilos\Tests\CodeStyle\Rule\CronNamespaceRule;
use Hilos\Tests\CodeStyle\Rule\EmptyStringSentinelRule;
use Hilos\Tests\CodeStyle\Rule\ErrorSuppressionRule;
use Hilos\Tests\CodeStyle\Rule\FsSeamRule;
use Hilos\Tests\CodeStyle\Rule\LineLengthRule;
use Hilos\Tests\CodeStyle\Rule\MagicRepeatRule;
use Hilos\Tests\CodeStyle\Rule\MemberIndentRule;
use Hilos\Tests\CodeStyle\Rule\Page404FactoryRule;
use Hilos\Tests\CodeStyle\Rule\PayloadSentinelRule;
use Hilos\Tests\CodeStyle\Rule\PhpDocFqnRule;
use Hilos\Tests\CodeStyle\Rule\RandomSourceRule;
use Hilos\Tests\CodeStyle\Rule\RtStateReachRule;
use Hilos\Tests\CodeStyle\Rule\SecretInQueryRule;
use Hilos\Tests\CodeStyle\Rule\WireKeyCaseRule;
use Hilos\Tests\CodeStyle\Rule\WiringRefusalSwallowedRule;
use Hilos\Tests\CodeStyle\ScannedRoots;
use PHPUnit\Framework\TestCase;

/**
 * Pins how a root earns its rules: by the kind declared beside it, never by what its
 * directory is called. `scripts/` is the case that says so — it holds code that runs
 * under a name no suffix rule would have recognized, and until it was declared it was
 * scanned by nobody at all. It is declared standalone: judged by every rule as
 * production is, except for checks that require a Hilos process or a page subscription.
 *
 * The declaration is what this test pins; the behavior behind it is pinned by the
 * baseline, where `scripts/` now owes MAGIC-REPEAT records that only a production
 * rule set can produce. Together they leave a return to naming no quiet exit: one
 * fails on the kind, the other on debt that has stopped being reported.
 */
final class ScannedRootsTest extends TestCase
{
    /**
     * Rules a suite is allowed to break, named here rather than read out of
     * {@see RootKind}, which keeps them private: a test that asked the subject what it
     * thinks would agree with any answer.
     *
     * @var array<int, string>
     */
    private const array PRODUCTION_ONLY_RULE_IDS = [
        AgentSignalPayloadRule::ID,
        CollectionObjectListRule::ID,
        CollectionSqlReadRule::ID,
        CollectionItemNarrowingRule::ID,
        ErrorSuppressionRule::ID,
        FsSeamRule::ID,
        RandomSourceRule::ID,
        MagicRepeatRule::ID,
        WiringRefusalSwallowedRule::ID,
        CronNamespaceRule::ID,
    ];

    /**
     * The rest of the rules the guard applies per root. The cross-file rule is absent
     * on purpose: it is handed the index rather than a root and never asks the kind.
     *
     * @var array<int, string>
     */
    private const array EVERY_ROOT_RULE_IDS = [
        BlockingResolutionRule::ID,
        CodeFqnRule::ID,
        PhpDocFqnRule::ID,
        RtStateReachRule::ID,
        SecretInQueryRule::ID,
        EmptyStringSentinelRule::ID,
        PayloadSentinelRule::ID,
        WireKeyCaseRule::ID,
        LineLengthRule::ID,
        MemberIndentRule::ID,
    ];

    public function testCodeThatRunsIsDeclaredByItsKindWhateverItsDirectoryIsCalled(): void
    {
        $roots = ScannedRoots::all($this->repositoryRoot());

        $this->assertSame(RootKind::Production, $roots['framework/backend'] ?? null);
        $this->assertSame(RootKind::Standalone, $roots['scripts'] ?? null);
    }

    /** Standalone tooling and suite fixtures can build sample frames. */
    public function testOnlyFrameworkAndDemoProductionCodeIsCheckedForPageRefusals(): void
    {
        $this->assertTrue(RootKind::Production->allows(Page404FactoryRule::ID));
        $this->assertFalse(RootKind::Suite->allows(Page404FactoryRule::ID));
        $this->assertFalse(RootKind::Standalone->allows(Page404FactoryRule::ID));
    }

    public function testTheFrameworkSuiteIsDeclaredSuite(): void
    {
        $roots = ScannedRoots::all($this->repositoryRoot());

        $this->assertSame(RootKind::Suite, $roots['framework/tests'] ?? null);
    }

    public function testEveryDemoContributesItsBackendAndItsSuite(): void
    {
        $roots = ScannedRoots::all($this->repositoryRoot());
        $demos = glob($this->repositoryRoot() . '/demo/*', GLOB_ONLYDIR) ?: [];

        $this->assertNotSame([], $demos, 'the repository ships demos, so their roots have to be covered');
        foreach ($demos as $demo) {
            $name = basename($demo);
            $this->assertSame(RootKind::Production, $roots['demo/' . $name . '/backend'] ?? null);
            $this->assertSame(RootKind::Suite, $roots['demo/' . $name . '/tests'] ?? null);
        }
    }

    public function testASuiteIsJudgedByEveryRuleExceptProductionOnlyRules(): void
    {
        foreach (self::PRODUCTION_ONLY_RULE_IDS as $ruleId) {
            $this->assertFalse(RootKind::Suite->allows($ruleId), $ruleId . ' judges production code only');
        }
        foreach (self::EVERY_ROOT_RULE_IDS as $ruleId) {
            $this->assertTrue(RootKind::Suite->allows($ruleId), $ruleId . ' judges a suite as well');
        }
    }

    public function testProductionIsJudgedByEveryRule(): void
    {
        foreach ([...self::PRODUCTION_ONLY_RULE_IDS, ...self::EVERY_ROOT_RULE_IDS] as $ruleId) {
            $this->assertTrue(RootKind::Production->allows($ruleId), $ruleId . ' judges production code');
        }
    }

    public function testStandaloneRunsTheRulesItSharesWithProduction(): void
    {
        foreach ([...self::PRODUCTION_ONLY_RULE_IDS, ...self::EVERY_ROOT_RULE_IDS] as $ruleId) {
            $this->assertTrue(RootKind::Standalone->allows($ruleId), $ruleId . ' judges standalone code');
        }
    }

    /**
     * @return string Absolute path of the repository root
     */
    private function repositoryRoot(): string
    {
        return dirname(__DIR__, 4);
    }
}
