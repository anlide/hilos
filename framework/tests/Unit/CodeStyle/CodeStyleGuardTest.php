<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\CodeStyle;

use Hilos\Tests\CodeStyle\Baseline;
use Hilos\Tests\CodeStyle\BaselineScope;
use Hilos\Tests\CodeStyle\CodeStyleRule;
use Hilos\Tests\CodeStyle\RootKind;
use Hilos\Tests\CodeStyle\RootPiece;
use Hilos\Tests\CodeStyle\Rule\AgentSignalPayloadRule;
use Hilos\Tests\CodeStyle\Rule\BlockingResolutionRule;
use Hilos\Tests\CodeStyle\Rule\CliOptionsDeclaredRule;
use Hilos\Tests\CodeStyle\Rule\CodeFqnRule;
use Hilos\Tests\CodeStyle\Rule\CollectionItemNarrowingRule;
use Hilos\Tests\CodeStyle\Rule\CollectionObjectListRule;
use Hilos\Tests\CodeStyle\Rule\CollectionSqlReadRule;
use Hilos\Tests\CodeStyle\Rule\CommentLanguageRule;
use Hilos\Tests\CodeStyle\Rule\CronNamespaceRule;
use Hilos\Tests\CodeStyle\Rule\EmptyStringSentinelRule;
use Hilos\Tests\CodeStyle\Rule\ErrorSuppressionRule;
use Hilos\Tests\CodeStyle\Rule\FrameworkOrmChainRule;
use Hilos\Tests\CodeStyle\Rule\FsSeamRule;
use Hilos\Tests\CodeStyle\Rule\IntegrationTestRule;
use Hilos\Tests\CodeStyle\Rule\LineLengthRule;
use Hilos\Tests\CodeStyle\Rule\MagicRepeatRule;
use Hilos\Tests\CodeStyle\Rule\MalformedInputMarkerRule;
use Hilos\Tests\CodeStyle\Rule\MemberIndentRule;
use Hilos\Tests\CodeStyle\Rule\NestableTransactionRule;
use Hilos\Tests\CodeStyle\Rule\ObjectStoreMutationRule;
use Hilos\Tests\CodeStyle\Rule\Page404FactoryRule;
use Hilos\Tests\CodeStyle\Rule\PageReachRule;
use Hilos\Tests\CodeStyle\Rule\PayloadSentinelRule;
use Hilos\Tests\CodeStyle\Rule\PhpDocFqnRule;
use Hilos\Tests\CodeStyle\Rule\ProcessForkRule;
use Hilos\Tests\CodeStyle\Rule\RandomSourceRule;
use Hilos\Tests\CodeStyle\Rule\RtStateMutationRule;
use Hilos\Tests\CodeStyle\Rule\RtStateReachRule;
use Hilos\Tests\CodeStyle\Rule\SecretInQueryRule;
use Hilos\Tests\CodeStyle\Rule\SpellingRule;
use Hilos\Tests\CodeStyle\Rule\TestRollbackScopeRule;
use Hilos\Tests\CodeStyle\Rule\TruthSourceClaimRule;
use Hilos\Tests\CodeStyle\Rule\ViewWrapperBindingRule;
use Hilos\Tests\CodeStyle\Rule\WireContractCoverageRule;
use Hilos\Tests\CodeStyle\Rule\WireKeyCaseRule;
use Hilos\Tests\CodeStyle\Rule\WiringRefusalSwallowedRule;
use Hilos\Tests\CodeStyle\ScannedRoots;
use Hilos\Tests\CodeStyle\SourceScanner;
use Hilos\Tests\CodeStyle\SqlTextRule;
use Hilos\Tests\CodeStyle\Throws\CrossFileRule;
use Hilos\Tests\CodeStyle\Throws\SourceIndex;
use Hilos\Tests\CodeStyle\Throws\ThrowsOrphanRule;
use Hilos\Tests\CodeStyle\Throws\ThrowsPropagationRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the machine-checkable code-style rules over the whole monorepo and fails on
 * anything the baseline does not already own.
 *
 * Which roots those are, and which rules each of them earns, is declared by
 * {@see ScannedRoots}; what stays here is what only the guard knows — the paths left
 * out of a root and the zone of the rule that is phased in one subsystem at a time.
 */
final class CodeStyleGuardTest extends TestCase
{
    /**
     * Paths left out of a scanned root, pinned exactly rather than by directory
     * name. The checker's own fixtures are broken on purpose and are judged by
     * RuleFixtureTest instead.
     *
     * @var array<string, array<int, string>>
     */
    private const array EXCLUDED_PATHS = ['framework/tests' => ['CodeStyle/Fixtures']];

    /**
     * Roots too large to be judged by one test under the PHPUnit time limit, each with
     * the directory {@see RootPiece::cutAt()} cuts it at. The cut is by path and leaves
     * the rules as they were: every piece is scanned from the root, and its excluded
     * paths above hold in each of them.
     *
     * @var array<string, string>
     */
    private const array CUT_ROOTS = [
        'framework/backend' => 'Core',
        'framework/tests' => 'Unit',
    ];

    /**
     * The root the empty-string rule judges by a list of segments rather than whole.
     * A framework subsystem is turned on one phase at a time, so the zone below is
     * the part of it already cleaned; every other root is judged entire.
     */
    private const string PHASED_EMPTY_STRING_ROOT = 'framework/backend';

    /**
     * Segments of {@see self::PHASED_EMPTY_STRING_ROOT} the empty-string rule judges,
     * listed here for the same reason {@see RootKind} exists: the rule is handed a
     * path relative to its root and never learns which root that is. The list grows
     * one leaf at a time — turned on at once, the baseline of the root would become
     * a list of exceptions rather than a list of owed work.
     *
     * @var array<int, string>
     */
    private const array PHASED_EMPTY_STRING_ZONE = [
        'Core/Router',
        'Core/Page',
        'Core/Sync',
        'Core/Agent',
        'Core/Analytics',
        'Core/Browser',
        'Core/CLI',
        'Core/Daemon',
        'Core/Feature',
        'Core/Table/DTO',
        'Core/Source',
        'Socket',
        'Cluster/Peer/DTO',
        'API',
        'Auth',
        'Backup',
        'Database',
        'LLM',
        'Log',
        'Mail',
        'Notification',
        'Pages',
        'ProtectedMode',
        'Push',
        'Runtime',
        'Sms',
        'Tables',
        'Utils',
        'Hilos.php',
    ];

    /**
     * @return iterable<string, array{RootPiece, RootKind}> One independently judged piece of a source root per test
     */
    public static function sourcePieces(): iterable
    {
        foreach (ScannedRoots::all(dirname(__DIR__, 4)) as $root => $kind) {
            $pieces = array_key_exists($root, self::CUT_ROOTS) ? RootPiece::cutAt($root, self::CUT_ROOTS[$root]) : [RootPiece::whole($root)];
            foreach ($pieces as $piece) {
                yield $piece->name => [$piece, $kind];
            }
        }
    }

    /** Only this piece reports parsing errors and unowned records; corruption refuses every rewrite. */
    public function testBaselineRecordsAreReadable(): void
    {
        $scopes = [BaselineScope::forRules([(new IntegrationTestRule([]))->id()])];
        foreach (self::sourcePieces() as [$piece, $kind]) {
            $scopes[] = BaselineScope::forPiece(
                $piece,
                array_map(static fn(CodeStyleRule $rule): string => $rule->id(), $this->rules($piece->root, $kind)),
            );
        }
        $scopes[] = BaselineScope::forRules(array_map(static fn(CrossFileRule $rule): string => $rule->id(), $this->crossFileRules()));

        $this->assertSame([], Baseline::fromText($this->baselineText())->reconcileUnowned($scopes));
    }

    /**
     * @param RootPiece $piece Part of a source root this test judges, the whole root included
     * @param RootKind $kind Rules its root earns
     */
    #[DataProvider('sourcePieces')]
    public function testSourceRootCarriesNoCodeStyleViolationsBeyondTheBaseline(RootPiece $piece, RootKind $kind): void
    {
        $this->assertReportMatchesBaseline(
            $this->reportedViolations($piece, $kind),
            BaselineScope::forPiece($piece, array_map(static fn(CodeStyleRule $rule): string => $rule->id(), $this->rules($piece->root, $kind))),
        );
    }

    /** Cross-file rules share one complete production and standalone index and its baseline records. */
    public function testCrossFileRulesCarryNoCodeStyleViolationsBeyondTheBaseline(): void
    {
        $rules = $this->crossFileRules();
        $this->assertReportMatchesBaseline(
            $this->reportedCrossFileViolations($rules),
            BaselineScope::forRules(array_map(static fn(CrossFileRule $rule): string => $rule->id(), $rules)),
        );
    }

    /** Integration contracts have their own suite-aware index and baseline records. */
    public function testIntegrationContractsCarryNoCodeStyleViolationsBeyondTheBaseline(): void
    {
        $roots = ScannedRoots::all($this->repositoryRoot());
        $rule = new IntegrationTestRule(array_keys(array_filter($roots, static fn(RootKind $kind): bool => $kind === RootKind::Suite)));

        $this->assertReportMatchesBaseline($this->reportedIntegrationViolations($rule), BaselineScope::forRules([$rule->id()]));
    }

    /** Reclaims free allocator pages after the whole-tree scans have left scope. */
    protected function tearDown(): void
    {
        gc_mem_caches();
    }

    /**
     * Reads the current file for each piece, so an update keeps earlier pieces' changes.
     * Baseline owns the record boundary for both reconciliation and shrinking updates.
     *
     * @param array<string, list<string>> $reported Findings of this guard piece
     * @param BaselineScope $scope Records this piece owns, even with no findings
     */
    private function assertReportMatchesBaseline(array $reported, BaselineScope $scope): void
    {
        $baseline = Baseline::fromText($this->baselineText());

        if (getenv('CODESTYLE_BASELINE_UPDATE') === '1') {
            $update = $baseline->update($reported, $scope, reportParseProblems: false);
            if ($update->text() !== null) {
                file_put_contents($this->repositoryRoot() . '/' . Baseline::PATH, $update->text());
            }
            $this->fail($update->message());
        }

        $this->assertSame(
            [],
            $baseline->reconcile($reported, $scope, reportParseProblems: false),
            'Code-style rules are checked by machine. Fix the lines below, or — if the debt is old and'
                . ' owned by a leaf — record it in ' . Baseline::PATH . ' (regenerate with'
                . ' CODESTYLE_BASELINE_UPDATE=1). ' . ThrowsPropagationRule::SCOPE . ' ' . ThrowsOrphanRule::SCOPE,
        );
    }

    /**
     * The scan walks the whole root, so every rule reads the same root and relative
     * path it would read with the root judged in one piece; files of other pieces are
     * skipped before they are read.
     *
     * @param RootPiece $piece Part of a source root to judge, the whole root included
     * @param RootKind $kind Rules its root earns
     * @return array<string, array<int, string>> Violation lines keyed by "<rule id> <path from repository root>"
     */
    private function reportedViolations(RootPiece $piece, RootKind $kind): array
    {
        $reported = [];
        $root = $piece->root;
        $rules = $this->rulesFor($root, $kind);
        $scanner = new SourceScanner($this->repositoryRoot() . '/' . $root, self::EXCLUDED_PATHS[$root] ?? []);
        foreach ($scanner->files() as $file) {
            $relativePath = $scanner->relativePath($file);
            if (!$piece->holds($relativePath)) {
                continue;
            }
            $tokens = token_get_all((string)file_get_contents($file->getPathname()));
            foreach ($rules as $rule) {
                foreach ($rule->check($relativePath, $tokens) as $violation) {
                    $reported[$rule->id() . ' ' . $root . '/' . $relativePath][]
                        = $violation->withPathPrefix($root)->describe($rule->doc());
                }
            }
        }
        $sqlRules = array_filter($rules, static fn(CodeStyleRule $rule): bool => $rule instanceof SqlTextRule);
        foreach ($scanner->files('sql') as $file) {
            $relativePath = $scanner->relativePath($file);
            if (!$piece->holds($relativePath)) {
                continue;
            }
            $text = (string)file_get_contents($file->getPathname());
            foreach ($sqlRules as $rule) {
                foreach ($rule->checkSql($relativePath, $text) as $violation) {
                    $reported[$rule->id() . ' ' . $root . '/' . $relativePath][]
                        = $violation->withPathPrefix($root)->describe($rule->doc());
                }
            }
        }

        return $reported;
    }

    /**
     * The cross-file piece builds one full dependency index for all its rules.
     * Baseline limits reconciliation and updates to their ids at every path,
     * preserving every other piece's source lines.
     *
     * @param list<CrossFileRule> $rules Rules sharing the complete index and one baseline scope
     * @return array<string, array<int, string>> Violation lines keyed by "<rule id> <path from repository root>"
     */
    private function reportedCrossFileViolations(array $rules): array
    {
        $index = SourceIndex::forRoots($this->repositoryRoot(), $this->indexedRoots());
        $reported = [];
        foreach ($rules as $rule) {
            foreach ($rule->check($index) as $violation) {
                $reported[$rule->id() . ' ' . $violation->relativePath][] = $violation->describe($rule->doc());
            }
        }

        return $reported;
    }

    /**
     * Integration contracts need suite declarations; this separate index never widens THROWS.
     * Both scans use the same exact fixture exclusions and feed the one baseline.
     *
     * @param IntegrationTestRule $rule Integration rule configured with every suite root
     * @return array<string, list<string>> Integration findings keyed by rule and repository path
     */
    private function reportedIntegrationViolations(IntegrationTestRule $rule): array
    {
        $roots = ScannedRoots::all($this->repositoryRoot());
        $index = SourceIndex::forRoots(
            $this->repositoryRoot(),
            array_keys(array_filter($roots, static fn(RootKind $kind): bool => $kind !== RootKind::Standalone)),
            self::EXCLUDED_PATHS,
        );
        $reported = [];
        foreach ($rule->check($index) as $violation) {
            $reported[$rule->id() . ' ' . $violation->relativePath][] = $violation->describe($rule->doc());
        }

        return $reported;
    }

    /**
     * @return list<CrossFileRule> Rules sharing one guard piece and owning all paths of their ids
     */
    private function crossFileRules(): array
    {
        return [
            ThrowsPropagationRule::forWholeIndex(),
            ThrowsOrphanRule::forWholeIndex(),
            PageReachRule::forPageHierarchy(),
            CliOptionsDeclaredRule::forCommandInterface(),
            WireContractCoverageRule::forRepository($this->repositoryRoot()),
        ];
    }

    /**
     * The index spans every root that runs — production and standalone alike — and the
     * throws rule now judges all of it: a demo calls the framework, so an index cut down
     * to part of the tree would answer "no contract" for half the calls inside it and
     * pass them in silence. A suite is left out on two grounds: nothing the rule judges
     * calls into one, and by decision a suite owes no `@throws` — its only caller is
     * PHPUnit, which catches everything (docs/agents/code-style/phpdoc.md).
     *
     * @return array<int, string> Roots the cross-file index is built over, relative to the repository root
     */
    private function indexedRoots(): array
    {
        return array_keys(array_filter(
            ScannedRoots::all($this->repositoryRoot()),
            static fn(RootKind $kind): bool => $kind !== RootKind::Suite,
        ));
    }

    /**
     * A demo and a test suite have no subsystem outside the mechanism to phase,
     * `scripts/` has none at all, and a new demo root arrives through the glob with
     * no activation step — so only the framework backend is judged by a segment
     * list, and every other root entire.
     *
     * @param string $root Scanned root, relative to the repository root
     * @param RootKind $kind What the code under that root is, for the one rule that withholds a sign by it
     * @return array<int, CodeStyleRule> Rules under the guard, in report order
     */
    private function rules(string $root, RootKind $kind): array
    {
        return [
            new AgentSignalPayloadRule(),
            new Page404FactoryRule(),
            new CodeFqnRule($this->repositoryRoot() . '/' . $root),
            new PhpDocFqnRule($this->repositoryRoot() . '/' . $root),
            new CollectionObjectListRule($root),
            new CollectionSqlReadRule($root),
            new CollectionItemNarrowingRule($root),
            new RtStateReachRule(),
            new RtStateMutationRule(),
            new ObjectStoreMutationRule(),
            new ViewWrapperBindingRule(),
            new FrameworkOrmChainRule(),
            new ErrorSuppressionRule(),
            new FsSeamRule($kind),
            new RandomSourceRule(),
            new BlockingResolutionRule(),
            new ProcessForkRule($root),
            new NestableTransactionRule($root),
            new CronNamespaceRule($root),
            new TestRollbackScopeRule($root, $kind),
            new MalformedInputMarkerRule(),
            new TruthSourceClaimRule(),
            new SecretInQueryRule(),
            new MagicRepeatRule(),
            new WiringRefusalSwallowedRule(),
            $root === self::PHASED_EMPTY_STRING_ROOT
                ? EmptyStringSentinelRule::forZone(self::PHASED_EMPTY_STRING_ZONE)
                : EmptyStringSentinelRule::forWholeRoot(),
            new PayloadSentinelRule(),
            new WireKeyCaseRule(),
            new LineLengthRule(),
            new MemberIndentRule(),
            new SpellingRule(),
            new CommentLanguageRule(),
        ];
    }

    /**
     * @param string $root Scanned root, relative to the repository root
     * @param RootKind $kind What the code under that root is
     * @return array<int, CodeStyleRule> Rules that judge this root, in report order
     */
    private function rulesFor(string $root, RootKind $kind): array
    {
        return array_values(array_filter(
            $this->rules($root, $kind),
            static fn(CodeStyleRule $rule): bool => $kind->allows($rule->id()),
        ));
    }

    /**
     * @return string Baseline contents, empty when the file does not exist yet
     */
    private function baselineText(): string
    {
        $path = $this->repositoryRoot() . '/' . Baseline::PATH;

        // external-boundary: no baseline file yet is a baseline of no entries, which empty text parses to
        return is_file($path) ? (string)file_get_contents($path) : '';
    }

    /**
     * @return string Absolute path of the repository root
     */
    private function repositoryRoot(): string
    {
        return dirname(__DIR__, 4);
    }
}
