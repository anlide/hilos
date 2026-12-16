<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\CodeStyle;

use Hilos\Fs\FsPath;
use Hilos\Tests\CodeStyle\Baseline;
use Hilos\Tests\CodeStyle\Rule\WireContractCoverageRule;
use Hilos\Tests\CodeStyle\Throws\SourceIndex;
use Hilos\Tests\Fixtures\FixtureCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the wire-contract rule over a toy repository with every judged form seeded on purpose
 * and pins the exact report — both what must be caught and what must stay silent.
 *
 * The toy tree is laid out as the repository is — `framework/backend`, `framework/tests`, the
 * framework's frontend packages, and `demo/<name>/backend|tests|frontend` — because the rule
 * reads the layout from its own constant and this test is what proves that layout. It carries
 * its own page base, agent base, frame reader and signal key, because the fixtures follow PSR-4
 * like every other file under `framework/tests` and a second declaration of a real class name
 * would collide with the autoloader's.
 *
 * Silent on purpose: an action proven on both sides, a demo's own action proven by the demo's
 * tests, a frame reached through a second constant, text and binary frames proven on both sides, a payload
 * handed to a call rather than compared, a table that looks like a page, a frame reader nobody
 * names, a demo with no declaration, and a sample with no declaration behind it. Two demos
 * subscribing to one page the framework names earn the framework one line between them.
 *
 * An anchor the tree does not hold cannot be seeded in the tree that holds them all, so the
 * rule is built a second time over the same tree with anchors it lacks.
 */
final class WireContractCoverageFixtureTest extends TestCase
{
    /** The toy repository, indexed and judged whole. */
    private const string FIXTURE_ROOT = __DIR__ . '/../../CodeStyle/Fixtures/WireContractTree';

    /** Namespace of the toy framework's source root. */
    private const string FIXTURE_FRAMEWORK = 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\\';

    /**
     * Source roots of the toy repository, as the guard's index spans the real ones.
     *
     * @var list<string>
     */
    private const array INDEXED_ROOTS = ['framework/backend', 'scripts', 'demo/alpha/backend', 'demo/beta/backend', 'demo/gamma/backend'];

    /**
     * The anchors the toy tree holds, short names under its framework, in the order the factory takes them.
     *
     * @var list<string>
     */
    private const array ANCHORS = ['PageBase', 'AgentBase', 'FrameReader', 'BrowserKey::SIGNAL'];

    /** The one uncovered contract the baseline case records. */
    private const string RECORDED = 'WIRE-CONTRACT framework/tests/wire-contracts/action/php_only.json';

    /** A covered contract, whose record the baseline case finds paid off. */
    private const string COVERED = 'WIRE-CONTRACT framework/tests/wire-contracts/action/covered.json';

    private const string BINARY_SAMPLE = 'framework/tests/wire-contracts/frame/frame_binary.json';

    private const string BINARY_PHP_TEST = 'framework/tests/Unit/SettingsPageTest.php';

    private const string BINARY_BROWSER_TEST = 'framework/frontend/core/test/settings.test.ts';

    /**
     * Every line the toy repository earns, in the order the rule yields them.
     *
     * @var list<string>
     */
    private const array EXPECTED_REPORT = [
        'WIRE-CONTRACT demo/alpha/backend/AlphaFrameReader.php:17 — AlphaFrameReader::onFrame overrides the frame '
            . 'reader outside framework/backend: a frame it reads itself is a contract the guard cannot read '
            . '(see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT demo/alpha/backend/AlphaFrameReader.php:24 — AlphaFrameReader::onUnknownFrame overrides the frame '
            . 'reader outside framework/backend: a frame it reads itself is a contract the guard cannot read '
            . '(see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT demo/alpha/backend/AlphaFrameReader.php:33 — AlphaFrameReader::onFrameBinary overrides the frame '
            . 'reader outside framework/backend: a frame it reads itself is a contract the guard cannot read '
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT demo/alpha/backend/AlphaLoosePage.php:12 — AlphaLoosePage::ACTIONS has an entry not keyed by a class "
            . "constant ('alpha_loose'): the guard reads an action name only from Class::CONSTANT => … "
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT demo/alpha/tests/wire-contracts/page/alpha_board.json:1 — page 'alpha_board' declared by "
            . 'AlphaBoardPage::PAGE at demo/alpha/backend/AlphaBoardPage.php:13 is not covered: no sample file; '
            . "no PHP test names 'page/alpha_board.json'; no browser test names 'page/alpha_board.json' "
            . '(see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT demo/beta/backend/BetaBorrowedPage.php:14 — BetaBorrowedPage::ACTIONS is not an array literal: '
            . 'the guard reads action names only from its own Class::CONSTANT => … entries '
            . '(see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT demo/beta/backend/BetaBorrowedPage.php:14 — BetaBorrowedPage::BROWSER is not an array literal: '
            . 'the guard cannot tell whether the page answers a subscription (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT demo/beta/backend/BetaJoinedPage.php:14 — BetaJoinedPage answers a page subscription through '
            . 'BROWSER, and its PAGE does not resolve to a non-empty string literal: the name on the wire cannot be read '
            . '(see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT demo/beta/backend/BetaNamelessPage.php:13 — BetaNamelessPage answers a page subscription through '
            . 'BROWSER, and its PAGE does not resolve to a non-empty string literal: the name on the wire cannot be read '
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT demo/beta/backend/BetaRawKeyPage.php:12 — BetaRawKeyPage::BROWSER has an entry not keyed by a class "
            . "constant ('signal'): the guard cannot tell whether the page answers a subscription "
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT framework/backend/FrameReader.php:33 — FrameReader::onFrame reads a frame under a label that is not "
            . "a class constant ('raw'): the guard reads a frame type only from case Class::CONSTANT "
            . '(see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:62 — FrameReader::handleFrame compares the frame payload with '
            . "something that is not a class constant ('hello'): the guard reads a text frame only from "
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:62 — FrameReader::handleFrame comparison with '
            . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\WireNames::BLANK does not resolve to a '
            . 'non-empty string literal: the name on the wire cannot be read (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/SettingsPage.php:11 — SettingsPage::ACTIONS key '
            . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\WireNames::BLANK does not resolve to a '
            . 'non-empty string literal: the name on the wire cannot be read (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/SettingsPage.php:11 — SettingsPage::ACTIONS key '
            . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\WireNames::JOINED does not resolve to a '
            . 'non-empty string literal: the name on the wire cannot be read (see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT framework/tests/wire-contracts/action/agent_run.json:1 — action 'agent_run' declared by "
            . 'SettingsAgent::AGENT_ACTIONS at framework/backend/SettingsAgent.php:10 is not covered: no sample file; '
            . "no PHP test names 'action/agent_run.json'; no browser test names 'action/agent_run.json' "
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT framework/tests/wire-contracts/action/php_only.json:1 — action 'php_only' declared by "
            . 'SettingsPage::ACTIONS at framework/backend/SettingsPage.php:11 is not covered: '
            . "no browser test names 'action/php_only.json' (see docs/agents/testing/wire-contracts.md)",
        "WIRE-CONTRACT framework/tests/wire-contracts/action/reader_only.json:1 — action 'reader_only' declared by "
            . 'SettingsPage::ACTIONS at framework/backend/SettingsPage.php:11 is not covered: '
            . "no PHP test names 'action/reader_only.json'; no browser test names 'action/reader_only.json' "
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT framework/tests/wire-contracts/action/unsampled.json:1 — action 'unsampled' declared by "
            . 'SettingsPage::ACTIONS at framework/backend/SettingsPage.php:11 is not covered: no sample file '
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT framework/tests/wire-contracts/frame/knock.json:1 — frame 'knock' declared by FrameReader::handleFrame "
            . 'at framework/backend/FrameReader.php:60 is not covered: no sample file; '
            . "no PHP test names 'frame/knock.json'; no browser test names 'frame/knock.json' "
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT framework/tests/wire-contracts/frame/nudge.json:1 — frame 'nudge' declared by FrameReader::handleFrame "
            . 'at framework/backend/FrameReader.php:66 is not covered: no sample file; '
            . "no PHP test names 'frame/nudge.json'; no browser test names 'frame/nudge.json' "
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT framework/tests/wire-contracts/frame/ping.json:1 — frame 'ping' declared by FrameReader::onFrame "
            . 'at framework/backend/FrameReader.php:26 is not covered: no sample file; '
            . "no PHP test names 'frame/ping.json'; no browser test names 'frame/ping.json' "
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT framework/tests/wire-contracts/frame/tap.json:1 — frame 'tap' declared by FrameReader::handleFrame "
            . 'at framework/backend/FrameReader.php:64 is not covered: no sample file; '
            . "no PHP test names 'frame/tap.json'; no browser test names 'frame/tap.json' "
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT framework/tests/wire-contracts/page/users.json:1 — page 'users' declared by UsersPage::PAGE "
            . 'at framework/backend/UsersPage.php:10 is not covered: no sample file; '
            . "no browser test names 'page/users.json' (see docs/agents/testing/wire-contracts.md)",
        'WIRE-CONTRACT scripts/ScriptPage.php:13 — ScriptPage::ACTIONS declares contracts outside framework/backend and '
            . 'demo/<name>/backend: no owner has a home for their samples (see docs/agents/testing/wire-contracts.md)',
    ];

    public function testRuleReportsExactlyTheSeededCases(): void
    {
        $this->assertSame(
            self::EXPECTED_REPORT,
            array_column($this->report(self::ANCHORS), 1),
            'Fixture report drifted: WIRE-CONTRACT either stopped catching a seeded case or started reporting a '
                . 'legitimate one.',
        );
    }

    /** @return iterable<string, array{string, string}> File omitted from the fixture and the reason it is uncovered */
    public static function missingBinaryCoverage(): iterable
    {
        yield 'sample' => [self::BINARY_SAMPLE, 'no sample file'];
        yield 'PHP proof' => [self::BINARY_PHP_TEST, "no PHP test names 'frame/frame_binary.json'"];
        yield 'browser proof' => [self::BINARY_BROWSER_TEST, "no browser test names 'frame/frame_binary.json'"];
    }

    /**
     * @param string $omitted Coverage file to leave out
     * @param string $reason Expected missing part of the proof
     */
    #[DataProvider('missingBinaryCoverage')]
    public function testTheBinaryContractOwesEveryPartOfItsCoverage(string $omitted, string $reason): void
    {
        $coverageRoot = sys_get_temp_dir() . '/wire-binary-coverage-' . bin2hex(random_bytes(8));
        try {
            foreach ([self::BINARY_SAMPLE, self::BINARY_PHP_TEST, self::BINARY_BROWSER_TEST] as $file) {
                if ($file === $omitted) {
                    continue;
                }
                $target = $coverageRoot . '/' . $file;
                FsPath::ensureDirectory(dirname($target));
                FsPath::copy(self::FIXTURE_ROOT . '/' . $file, $target);
            }
            $key = 'WIRE-CONTRACT ' . self::BINARY_SAMPLE;
            $this->assertSame(
                "{$key}:1 — frame 'frame_binary' declared by FrameReader::onFrameBinary at framework/backend/FrameReader.php:78 "
                    . "is not covered: {$reason} (see docs/agents/testing/wire-contracts.md)",
                array_column($this->report(self::ANCHORS, $coverageRoot), 1, 0)[$key] ?? null,
            );
        } finally {
            FixtureCleanup::removeTree($coverageRoot);
        }
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: list<string>}> Anchors short under the toy framework, and the exact report
     */
    public static function anchorsThatReadNothing(): iterable
    {
        yield 'none in the tree' => [
            ['MissingPageBase', 'MissingAgentBase', 'MissingFrameReader', 'MissingKey::SIGNAL'],
            [
                'WIRE-CONTRACT framework/tests/CodeStyle/Rule/WireContractCoverageRule.php:1 — agent base '
                    . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\MissingAgentBase is not in the index: '
                    . 'no class reaches it, so no agent declares an action — follow it to its new name, or restore it '
                    . '(see docs/agents/testing/wire-contracts.md)',
                'WIRE-CONTRACT framework/tests/CodeStyle/Rule/WireContractCoverageRule.php:1 — frame reader '
                    . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\MissingFrameReader is not in the '
                    . 'index: no frame a browser sends is read — follow it to its new name, or restore it '
                    . '(see docs/agents/testing/wire-contracts.md)',
                'WIRE-CONTRACT framework/tests/CodeStyle/Rule/WireContractCoverageRule.php:1 — page base '
                    . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\MissingPageBase is not in the index: '
                    . 'no class reaches it, so no page declares an action or a reply — follow it to its new name, or restore it '
                    . '(see docs/agents/testing/wire-contracts.md)',
                'WIRE-CONTRACT framework/tests/CodeStyle/Rule/WireContractCoverageRule.php:1 — signal key '
                    . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\MissingKey::SIGNAL is not in the '
                    . 'index: no BROWSER key equals it, so no page declares a reply — follow it to its new name, or restore it '
                    . '(see docs/agents/testing/wire-contracts.md)',
            ],
        ];
        yield 'in the tree, reading nothing' => [
            ['MissingPageBase', 'MissingAgentBase', 'RoutedFrameReader', 'BrowserKey::SUBSCRIBE'],
            [
                'WIRE-CONTRACT framework/backend/RoutedFrameReader.php:15 — RoutedFrameReader::onFrame reads no frame under a '
                    . 'case label: the guard reads frame types only from case Class::CONSTANT, so every frame would go unread '
                    . '(see docs/agents/testing/wire-contracts.md)',
                'WIRE-CONTRACT framework/tests/CodeStyle/Rule/WireContractCoverageRule.php:1 — agent base '
                    . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\MissingAgentBase is not in the index: '
                    . 'no class reaches it, so no agent declares an action — follow it to its new name, or restore it '
                    . '(see docs/agents/testing/wire-contracts.md)',
                'WIRE-CONTRACT framework/tests/CodeStyle/Rule/WireContractCoverageRule.php:1 — page base '
                    . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\MissingPageBase is not in the index: '
                    . 'no class reaches it, so no page declares an action or a reply — follow it to its new name, or restore it '
                    . '(see docs/agents/testing/wire-contracts.md)',
                'WIRE-CONTRACT framework/tests/CodeStyle/Rule/WireContractCoverageRule.php:1 — signal key '
                    . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\BrowserKey::SUBSCRIBE is not in the '
                    . 'index: no BROWSER key equals it, so no page declares a reply — follow it to its new name, or restore it '
                    . '(see docs/agents/testing/wire-contracts.md)',
                'WIRE-CONTRACT framework/tests/CodeStyle/Rule/WireContractCoverageRule.php:1 — text frame reader '
                    . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\RoutedFrameReader::handleFrame is not '
                    . 'in the index: no text frame a browser sends is read — follow it to its new name, or restore it '
                    . '(see docs/agents/testing/wire-contracts.md)',
            ],
        ];
        yield 'a reader with no text comparison or binary dispatch' => [
            ['MissingPageBase', 'MissingAgentBase', 'QuietFrameReader', 'BrowserKey::SUBSCRIBE'],
            [
                'WIRE-CONTRACT framework/backend/QuietFrameReader.php:26 — QuietFrameReader::handleFrame does not call '
                    . 'onFrameBinary under case self::OPCODE_BINARY: the binary frame cannot be read (see docs/agents/testing/wire-contracts.md)',
                'WIRE-CONTRACT framework/tests/CodeStyle/Rule/WireContractCoverageRule.php:1 — agent base '
                    . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\MissingAgentBase is not in the index: '
                    . 'no class reaches it, so no agent declares an action — follow it to its new name, or restore it '
                    . '(see docs/agents/testing/wire-contracts.md)',
                'WIRE-CONTRACT framework/tests/CodeStyle/Rule/WireContractCoverageRule.php:1 — page base '
                    . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\MissingPageBase is not in the index: '
                    . 'no class reaches it, so no page declares an action or a reply — follow it to its new name, or restore it '
                    . '(see docs/agents/testing/wire-contracts.md)',
                'WIRE-CONTRACT framework/tests/CodeStyle/Rule/WireContractCoverageRule.php:1 — signal key '
                    . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\BrowserKey::SUBSCRIBE is not in the '
                    . 'index: no BROWSER key equals it, so no page declares a reply — follow it to its new name, or restore it '
                    . '(see docs/agents/testing/wire-contracts.md)',
                "WIRE-CONTRACT framework/tests/wire-contracts/frame/ping.json:1 — frame 'ping' declared by QuietFrameReader::onFrame "
                    . 'at framework/backend/QuietFrameReader.php:18 is not covered: no sample file; '
                    . "no PHP test names 'frame/ping.json'; no browser test names 'frame/ping.json' "
                    . '(see docs/agents/testing/wire-contracts.md)',
            ],
        ];
    }

    /**
     * An anchor that is gone silences a whole kind, and silence would read as every contract of it
     * paid off; so each is a line of its own. The bases are left out of the other cases too, which
     * keeps the classes the tree declares from adding lines that are not the subject here. A
     * handleFrame that compares no payload declares no text frame. A missing binary dispatch
     * still earns a line at that method.
     *
     * @param list<string> $anchors Page base, agent base, frame reader and signal key, short under the toy framework
     * @param list<string> $expected Every line the rule must yield, in order
     */
    #[DataProvider('anchorsThatReadNothing')]
    public function testRuleReportsAnAnchorThatReadsNothing(array $anchors, array $expected): void
    {
        $this->assertSame($expected, array_column($this->report($anchors), 1));
    }

    /**
     * The three outcomes of the card: a covered contract passes on its own, an uncovered one
     * passes only once recorded, and an uncovered one nobody recorded is refused. A record on a
     * covered contract is owed bookkeeping of its own.
     */
    public function testBaselinePassesARecordedContractAndRefusesTheRest(): void
    {
        $refused = array_values(array_filter(
            self::EXPECTED_REPORT,
            static fn(string $line): bool => !str_starts_with($line, self::RECORDED . ':'),
        ));

        $this->assertCount(count(self::EXPECTED_REPORT) - 1, $refused);
        $this->assertSame($refused, Baseline::fromText(self::RECORDED . " 1 # HIL-2569\n")->reconcile($this->keyedReport()));
        $this->assertSame(
            [...self::EXPECTED_REPORT, 'baseline record "' . self::COVERED . '" is paid off — delete the line'],
            Baseline::fromText(self::COVERED . " 1 # HIL-2569\n")->reconcile($this->keyedReport()),
        );
    }

    /**
     * @return array<string, list<string>> Reported lines keyed by "<rule id> <path from the toy root>", as the guard keys them
     */
    private function keyedReport(): array
    {
        $keyed = [];
        foreach ($this->report(self::ANCHORS) as [$key, $line]) {
            $keyed[$key][] = $line;
        }

        return $keyed;
    }

    /**
     * @param list<string> $anchors Page base, agent base, frame reader and signal key, short under the toy framework
     * @param string $coverageRoot Tree holding the sample files and tests read by the guard
     * @return list<array{0: string, 1: string}> Baseline key and failure line of every hit, in the order the rule yields them
     */
    private function report(array $anchors, string $coverageRoot = self::FIXTURE_ROOT): array
    {
        $rule = WireContractCoverageRule::forTree(
            $coverageRoot,
            ...array_map(static fn(string $anchor): string => self::FIXTURE_FRAMEWORK . $anchor, $anchors),
        );

        $reported = [];
        foreach ($rule->check(SourceIndex::forRoots(self::FIXTURE_ROOT, self::INDEXED_ROOTS)) as $violation) {
            $reported[] = [$rule->id() . ' ' . $violation->relativePath, $violation->describe($rule->doc())];
        }

        return $reported;
    }
}
