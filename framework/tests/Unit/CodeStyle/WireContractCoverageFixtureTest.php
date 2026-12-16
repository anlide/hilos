<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\CodeStyle;

use Hilos\Fs\FsPath;
use Hilos\Tests\CodeStyle\Baseline;
use Hilos\Tests\CodeStyle\Rule\WireContractCoverageRule;
use Hilos\Tests\CodeStyle\Throws\SourceIndex;
use Hilos\Tests\CodeStyle\Violation;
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
 * passed to a frame handler, a table that looks like a page, a frame reader nobody names, and a
 * page reply without its own BROWSER configuration. Two demos subscribing to one page the
 * framework names earn the framework one line between them.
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

    /** The uncovered contract named by the baseline case. */
    private const string UNCOVERED = 'WIRE-CONTRACT framework/tests/wire-contracts/action/php_only.json';

    /** The covered contract named by the baseline case. */
    private const string COVERED = 'WIRE-CONTRACT framework/tests/wire-contracts/action/covered.json';

    private const string BINARY_SAMPLE = 'framework/tests/wire-contracts/frame/frame_binary.json';

    private const string BINARY_PHP_TEST = 'framework/tests/Unit/SettingsPageTest.php';

    private const string BINARY_BROWSER_TEST = 'framework/frontend/core/test/settings.test.ts';

    private const array CONDITIONAL_SAMPLES = [
        'demo/chat/tests/wire-contracts/action/superfan_agent_run_start.json',
        'demo/chat/tests/wire-contracts/action/superfan_agent_run_stop.json',
        'framework/tests/wire-contracts/frame/group_update_subscription.json',
        'framework/tests/wire-contracts/frame/page_update_subscription.json',
    ];

    private const string NEIGHBOR_SAMPLE = 'demo/chat/tests/wire-contracts/action/superfan_agent_run_restart.json';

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
        'WIRE-CONTRACT demo/beta/backend/BetaJoinedPage.php:14 — BetaJoinedPage::PAGE does not resolve to a '
            . 'non-empty string literal: the name on the wire cannot be read '
            . '(see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT demo/beta/backend/BetaNamelessPage.php:13 — BetaNamelessPage answers a page subscription through '
            . 'BROWSER, and its PAGE does not resolve to a non-empty string literal: the name on the wire cannot be read '
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT demo/beta/backend/BetaRawKeyPage.php:12 — BetaRawKeyPage::BROWSER has an entry not keyed by a class "
            . "constant ('signal'): the guard cannot tell whether the page answers a subscription "
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT framework/backend/FrameReader.php:36 — FrameReader::onFrame reads a frame under a label that is not "
            . "a class constant ('raw'): the guard reads a frame type only from case Class::CONSTANT "
            . '(see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:68 — FrameReader::handleFrame compares the frame payload with '
            . "something that is not a class constant ('hello'): the guard reads a text frame only from "
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:68 — FrameReader::handleFrame comparison with '
            . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\WireNames::BLANK does not resolve to a '
            . 'non-empty string literal: the name on the wire cannot be read (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:93 — FrameReader::handleFrame'
            . ' uses the frame payload or DTO in an unsupported form: the guard reads a text frame only from '
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:99 — FrameReader::handleFrame'
            . ' uses the frame payload or DTO in an unsupported form: the guard reads a text frame only from '
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:103 — FrameReader::handleFrame'
            . ' uses the frame payload or DTO in an unsupported form: the guard reads a text frame only from '
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:106 — FrameReader::handleFrame'
            . ' uses the frame payload or DTO in an unsupported form: the guard reads a text frame only from '
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:110 — FrameReader::handleFrame'
            . ' uses the frame payload or DTO in an unsupported form: the guard reads a text frame only from '
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:116 — FrameReader::handleFrame'
            . ' uses the frame payload or DTO in an unsupported form: the guard reads a text frame only from '
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:117 — FrameReader::handleFrame'
            . ' uses the frame payload or DTO in an unsupported form: the guard reads a text frame only from '
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:118 — FrameReader::handleFrame'
            . ' uses the frame payload or DTO in an unsupported form: the guard reads a text frame only from '
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:125 — FrameReader::handleFrame'
            . ' uses the frame payload or DTO in an unsupported form: the guard reads a text frame only from '
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:132 — FrameReader::handleFrame'
            . ' uses the frame payload or DTO in an unsupported form: the guard reads a text frame only from '
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:140 — FrameReader::handleFrame'
            . ' uses the frame payload or DTO in an unsupported form: the guard reads a text frame only from '
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:150 — FrameReader::handleFrame'
            . ' uses the frame payload or DTO in an unsupported form: the guard reads a text frame only from '
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:155 — FrameReader::handleFrame'
            . ' uses the frame payload or DTO in an unsupported form: the guard reads a text frame only from '
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/FrameReader.php:166 — FrameReader::handleFrame'
            . ' uses the frame payload or DTO in an unsupported form: the guard reads a text frame only from '
            . '$frame->payload === Class::CONSTANT (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/SettingsPage.php:11 — SettingsPage::ACTIONS key '
            . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\WireNames::BLANK does not resolve to a '
            . 'non-empty string literal: the name on the wire cannot be read (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/SettingsPage.php:11 — SettingsPage::ACTIONS key '
            . 'Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\WireNames::JOINED does not resolve to a '
            . 'non-empty string literal: the name on the wire cannot be read (see docs/agents/testing/wire-contracts.md)',
        'WIRE-CONTRACT framework/backend/UnreadablePage.php:8 — UnreadablePage::PAGE does not resolve to a '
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
            . 'at framework/backend/FrameReader.php:66 is not covered: no sample file; '
            . "no PHP test names 'frame/knock.json'; no browser test names 'frame/knock.json' "
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT framework/tests/wire-contracts/frame/nudge.json:1 — frame 'nudge' declared by FrameReader::handleFrame "
            . 'at framework/backend/FrameReader.php:72 is not covered: no sample file; '
            . "no PHP test names 'frame/nudge.json'; no browser test names 'frame/nudge.json' "
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT framework/tests/wire-contracts/frame/ping.json:1 — frame 'ping' declared by FrameReader::onFrame "
            . 'at framework/backend/FrameReader.php:29 is not covered: no sample file; '
            . "no PHP test names 'frame/ping.json'; no browser test names 'frame/ping.json' "
            . '(see docs/agents/testing/wire-contracts.md)',
        "WIRE-CONTRACT framework/tests/wire-contracts/frame/tap.json:1 — frame 'tap' declared by FrameReader::handleFrame "
            . 'at framework/backend/FrameReader.php:70 is not covered: no sample file; '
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

    public function testDeclarationAddressesIncludeBarePageNamesAndAllFrameReaders(): void
    {
        $rule = $this->rule(self::ANCHORS, self::FIXTURE_ROOT);
        $read = $rule->readDeclarations(SourceIndex::forRoots(self::FIXTURE_ROOT, self::INDEXED_ROOTS));

        self::assertContains('framework/tests/wire-contracts/page/plain.json', $read['addresses']);
        self::assertContains('framework/tests/wire-contracts/frame/ping.json', $read['addresses']);
        self::assertContains('framework/tests/wire-contracts/frame/knock.json', $read['addresses']);
        self::assertContains(self::BINARY_SAMPLE, $read['addresses']);
        self::assertNotContains('framework/tests/wire-contracts/action/orphan.json', $read['addresses']);
        self::assertNotContains('framework/tests/wire-contracts/frame/covered.json', $read['addresses']);
    }

    public function testDeclarationReaderReportsTheSameUnsupportedFrameUsesAsTheGuard(): void
    {
        $rule = $this->rule(self::ANCHORS, self::FIXTURE_ROOT);
        $read = $rule->readDeclarations(SourceIndex::forRoots(self::FIXTURE_ROOT, self::INDEXED_ROOTS));
        $frameViolations = array_filter($read['violations'], static fn(Violation $violation): bool
            => $violation->relativePath === 'framework/backend/FrameReader.php');
        $actual = array_map(static fn(Violation $violation): string => $violation->describe($rule->doc()), $frameViolations);
        $expected = array_filter(self::EXPECTED_REPORT, static fn(string $line): bool
            => str_starts_with($line, 'WIRE-CONTRACT framework/backend/FrameReader.php:'));
        sort($actual);
        sort($expected);
        self::assertSame($expected, $actual);
    }

    public function testDeclarationReaderReportsUnreadableBarePageAtItsSource(): void
    {
        $rule = $this->rule(self::ANCHORS, self::FIXTURE_ROOT);
        $read = $rule->readDeclarations(SourceIndex::forRoots(self::FIXTURE_ROOT, self::INDEXED_ROOTS));
        $findings = array_filter(
            $read['violations'],
            static fn(Violation $finding): bool => $finding->relativePath === 'framework/backend/UnreadablePage.php',
        );

        self::assertSame(
            ['WIRE-CONTRACT framework/backend/UnreadablePage.php:8 — UnreadablePage::PAGE does not resolve to a '
                . 'non-empty string literal: the name on the wire cannot be read (see docs/agents/testing/wire-contracts.md)'],
            array_values(array_map(static fn(Violation $finding): string => $finding->describe($rule->doc()), $findings)),
        );
    }

    public function testNewActionPassesOnceItHasItsSample(): void
    {
        $root = sys_get_temp_dir() . '/wire-action-coverage-' . bin2hex(random_bytes(8));
        try {
            $sample = 'framework/tests/wire-contracts/action/unsampled.json';
            $key = 'WIRE-CONTRACT ' . $sample;
            foreach ([self::BINARY_PHP_TEST, self::BINARY_BROWSER_TEST] as $file) {
                FsPath::ensureDirectory(dirname($root . '/' . $file));
                FsPath::copy(self::FIXTURE_ROOT . '/' . $file, $root . '/' . $file);
            }
            self::assertSame(
                "{$key}:1 — action 'unsampled' declared by SettingsPage::ACTIONS at framework/backend/SettingsPage.php:11 "
                    . 'is not covered: no sample file (see docs/agents/testing/wire-contracts.md)',
                array_column($this->report(self::ANCHORS, $root), 1, 0)[$key] ?? null,
            );
            FsPath::ensureDirectory(dirname($root . '/' . $sample));
            FsPath::write($root . '/' . $sample, <<<'JSON'
                {"cases":{"request":{"from":"browser","frame":{"type":"action","action":"unsampled","data":{}}}}}
                JSON);
            self::assertArrayNotHasKey($key, array_column($this->report(self::ANCHORS, $root), 1, 0));
        } finally {
            FixtureCleanup::removeTree($root);
        }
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
                "{$key}:1 — frame 'frame_binary' declared by FrameReader::onFrameBinary at framework/backend/FrameReader.php:187 "
                    . "is not covered: {$reason} (see docs/agents/testing/wire-contracts.md)",
                array_column($this->report(self::ANCHORS, $coverageRoot), 1, 0)[$key] ?? null,
            );
        } finally {
            FixtureCleanup::removeTree($coverageRoot);
        }
    }

    /**
     * @return iterable<string, array{?string}> The PHP-side coverage omitted for all four addresses
     */
    public static function conditionalBrowserCoverage(): iterable
    {
        yield 'sample required even without a sender or a screen' => ['sample'];
        yield 'PHP proof required even without a sender or a screen' => ['PHP proof'];
        yield 'sample and PHP proof satisfy the four addresses' => [null];
    }

    /**
     * @param ?string $omitted Server coverage omitted for all four addresses
     */
    #[DataProvider('conditionalBrowserCoverage')]
    public function testConditionalBrowserProofKeepsAllOtherRequirements(?string $omitted): void
    {
        $root = sys_get_temp_dir() . '/wire-browser-proof-' . bin2hex(random_bytes(8));
        try {
            $sources = [
                'demo/chat/frontend/src/superfan.ts' => "preview.dispatch('superfan_agent_run_stop', {})",
            ];
            $expected = [];
            $keys = [];
            $samples = [...self::CONDITIONAL_SAMPLES, self::NEIGHBOR_SAMPLE];
            foreach ($samples as $sample) {
                [$owner, $address] = explode('/tests/wire-contracts/', $sample);
                $key = 'WIRE-CONTRACT ' . $sample;
                $keys[$key] = true;
                $neighbor = $sample === self::NEIGHBOR_SAMPLE;
                if ($neighbor || $omitted !== 'sample') {
                    $sources[$sample] = '{}';
                } else {
                    $expected[$key] = 'no sample file';
                }
                if ($neighbor || $omitted !== 'PHP proof') {
                    $proof = "{$owner}/tests/ContractProofTest.php";
                    $sources[$proof] = ($sources[$proof] ?? '<?php ') . "read('{$address}');\n";
                } else {
                    $expected[$key] = "no PHP test names '{$address}'";
                }
                if ($neighbor) {
                    $expected[$key] = "no browser test names '{$address}'";
                }
            }
            foreach ($sources as $path => $source) {
                FsPath::ensureDirectory(dirname($root . '/' . $path));
                FsPath::write($root . '/' . $path, $source);
            }
            $anchors = self::ANCHORS;
            $anchors[2] = 'SubscriptionUpdateFrameReader';
            $indexedRoots = [...self::INDEXED_ROOTS, 'demo/chat/backend'];
            $report = $this->report($anchors, $root, $indexedRoots);
            self::assertSame([], array_values(array_filter(array_column($report, 1), static fn(string $line): bool
                => preg_match('~^WIRE-CONTRACT .*?/frontend/.*?:\d+ — ~', $line) === 1)));

            $read = $this->rule($anchors, $root)->readDeclarations(SourceIndex::forRoots(self::FIXTURE_ROOT, $indexedRoots));
            self::assertSame($samples, array_values(array_intersect($samples, $read['addresses'])));
            self::assertSame([], array_values(array_filter($read['violations'], static fn(Violation $violation): bool
                => str_contains($violation->relativePath, '/frontend/') || in_array($violation->relativePath, $samples, true))));
            $report = array_column($report, 1, 0);
            $reasons = array_map(static function (string $line): string {
                self::assertSame(1, preg_match('~ is not covered: (.+) \(see docs/agents/testing/wire-contracts\.md\)$~', $line, $match));
                return $match[1];
            }, array_intersect_key($report, $keys));
            ksort($expected);
            self::assertSame($expected, $reasons);
        } finally {
            FixtureCleanup::removeTree($root);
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
                    . 'at framework/backend/QuietFrameReader.php:20 is not covered: no sample file; '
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
        $root = sys_get_temp_dir() . '/wire-anchor-coverage-' . bin2hex(random_bytes(8));
        FsPath::ensureDirectory($root);
        try {
            $this->assertSame($expected, array_column($this->report($anchors, $root), 1));
        } finally {
            FixtureCleanup::removeTree($root);
        }
    }

    /** A record is itself a problem whether or not its contract has a live finding. */
    public function testBaselineRejectsRecordsAndReportsEveryContractFinding(): void
    {
        $reported = $this->keyedReport();
        $this->assertSame(self::EXPECTED_REPORT, Baseline::fromText('')->reconcile($reported));
        foreach ([self::UNCOVERED, self::COVERED] as $key) {
            $record = $key . ' 1 # HIL-2569';
            $this->assertSame(
                ['baseline line 1 cannot record WIRE-CONTRACT — delete the line: ' . $record, ...self::EXPECTED_REPORT],
                Baseline::fromText($record . "\n")->reconcile($reported),
            );
        }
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
     * @param list<string> $indexedRoots Source roots holding the declarations for this case
     * @return list<array{0: string, 1: string}> Baseline key and failure line of every hit, in the order the rule yields them
     */
    private function report(array $anchors, string $coverageRoot = self::FIXTURE_ROOT, array $indexedRoots = self::INDEXED_ROOTS): array
    {
        $rule = $this->rule($anchors, $coverageRoot);
        $reported = [];
        foreach ($rule->check(SourceIndex::forRoots(self::FIXTURE_ROOT, $indexedRoots)) as $violation) {
            $reported[] = [$rule->id() . ' ' . $violation->relativePath, $violation->describe($rule->doc())];
        }

        return $reported;
    }

    /**
     * @param list<string> $anchors Short names of the fixture anchors
     * @param string $coverageRoot Root for sample and test reads
     * @return WireContractCoverageRule Rule for the fixture tree
     */
    private function rule(array $anchors, string $coverageRoot): WireContractCoverageRule
    {
        return WireContractCoverageRule::forTree(
            $coverageRoot,
            ...array_map(static fn(string $anchor): string => self::FIXTURE_FRAMEWORK . $anchor, $anchors),
        );
    }
}
