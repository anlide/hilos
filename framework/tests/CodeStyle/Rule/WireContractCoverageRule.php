<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Rule;

use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\WebSocketFrameDTO;
use Hilos\Tests\CodeStyle\SourceScanner;
use Hilos\Tests\CodeStyle\Throws\ClassRecord;
use Hilos\Tests\CodeStyle\Throws\CrossFileRule;
use Hilos\Tests\CodeStyle\Throws\MethodRecord;
use Hilos\Tests\CodeStyle\Throws\SourceIndex;
use Hilos\Tests\CodeStyle\Violation;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp\Concat;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\NotEqual;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Expression;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;

/**
 * Enforces the sample and test requirements of wire-contracts.md for server declarations.
 *
 * Three kinds of contract are declared on the server, and each is read off the
 * index alone: an action — a key of a page's own ACTIONS or an agent's own AGENT_ACTIONS; the
 * reply of a page subscription — a page whose own BROWSER carries the signal key, named by the
 * PAGE its parent chain resolves; and a frame the core reads off a browser socket — a `case`
 * label of the frame reader's onFrame, or, for a text frame that is not JSON and so never reaches
 * onFrame, a comparison of the frame's whole payload with a class constant in the reader's
 * handleFrame, in either order of the operands. A binary frame follows the OPCODE_BINARY case of
 * handleFrame to onFrameBinary, which names it by the queued signal type. Every name is read the way it stands
 * in the source: a class constant whose value, followed through constants, is a string literal.
 * The guard reports unreadable declarations at their source and missing anchors on the rule
 * file. Its anchors are the page base, the agent base, the frame reader with its handleFrame,
 * and the signal key. A handleFrame with no payload discriminator declares no text frame.
 *
 * A contract belongs to the owner whose source root holds the declaration that names it — the
 * framework or one demo — and is proven when three things hold at once: its sample
 * `<home>/<kind>/<name>.json` exists, and the literal `'<kind>/<name>.json'` stands in at least
 * one PHP test and one browser test of that same owner. A missing piece is one line per
 * contract, addressed to the sample from the repository root. Both baseline parsers reject
 * WIRE-CONTRACT records.
 *
 * The two subscription updates owe browser proof when a production sender appears. The two
 * Superfan actions also owe it as soon as an SDK or project implements either Superfan page.
 * The sample and PHP proof are required throughout.
 *
 * The full run checks existing samples against the addresses read here and on the browser side.
 */
final class WireContractCoverageRule implements CrossFileRule
{
    public const string ID = 'WIRE-CONTRACT';

    private const string DOC = 'docs/agents/testing/wire-contracts.md';

    /** This file, from the repository root: where an anchor the tree no longer holds is named. */
    private const string RULE_FILE = 'framework/tests/CodeStyle/Rule/WireContractCoverageRule.php';

    /** The base every page class reaches. */
    private const string PAGE_BASE = 'Hilos\Core\Page\AbstractPage';

    /** The base every agent class reaches. */
    private const string AGENT_BASE = 'Hilos\Core\Agent\AbstractAgent';

    /** The class whose onFrame reads every frame a browser sends. */
    private const string FRAME_READER = 'Hilos\Socket\Client\WebSocketClient';

    /** The top-level BROWSER key that makes a page answer a subscription, spelled as the qualified value text has it. */
    private const string SIGNAL_KEY = 'Hilos\Core\Browser\Config\BrowserConfigKey::SIGNAL';

    /** Constant a page declares its actions through. */
    private const string ACTIONS = 'ACTIONS';

    /** Constant an agent declares its actions through. */
    private const string AGENT_ACTIONS = 'AGENT_ACTIONS';

    /** Constant a page declares its browser surface through. */
    private const string BROWSER = 'BROWSER';

    /** Constant naming the page on the wire. */
    private const string PAGE = 'PAGE';

    /** The reader method whose `case` labels are the frames. */
    private const string ON_FRAME = 'onFrame';

    /** The reader method a frame without a label falls through to. */
    private const string ON_UNKNOWN_FRAME = 'onUnknownFrame';

    /** The reader method whose comparisons of a frame's whole payload with a constant are the text frames. */
    private const string HANDLE_FRAME = 'handleFrame';

    /** The opcode case and handler that take the binary payload to the signal queue. */
    private const string OPCODE_BINARY = 'OPCODE_BINARY';

    private const string ON_FRAME_BINARY = 'onFrameBinary';

    private const string PAYLOAD = 'payload';

    private const string FRAGMENTED_PAYLOAD = 'fragmentedPayload';

    private const string SEND_PONG = 'sendPong';

    private const string KIND_ACTION = 'action';

    private const string KIND_PAGE = 'page';

    private const string KIND_FRAME = 'frame';

    /** Directory of the framework, which owns every contract declared in its source root. */
    private const string FRAMEWORK = 'framework';

    /** Directory holding one subdirectory per demo, each the owner of what its source root declares. */
    private const string DEMOS = 'demo';

    /**
     * Where an owner keeps its declarations, its samples and the tests that may name them, each
     * relative to the owner's directory — `framework` or `demo/<name>`. Only the browser tests
     * differ: the framework tests its browser half in four packages, a demo in its one frontend.
     * The fixture tree repeats this layout under its own root, so the fixture proves the layout
     * production is judged by rather than a copy of it.
     *
     * @var array{source: string, home: string, phpTests: string, browserTests: array<string, list<string>>}
     */
    private const array LAYOUT = [
        'source' => 'backend',
        'home' => 'tests/wire-contracts',
        'phpTests' => 'tests',
        'browserTests' => [
            self::FRAMEWORK => ['frontend/core', 'frontend/vue', 'frontend/react', 'frontend/angular'],
            self::DEMOS => ['frontend'],
        ],
    ];

    private const string SIDE_PHP = 'PHP';

    private const string SIDE_BROWSER = 'browser';

    private const array BROWSER_CONDITIONS = [
        'demo/chat/tests/wire-contracts/action/superfan_agent_run_start.json' => true,
        'demo/chat/tests/wire-contracts/action/superfan_agent_run_stop.json' => true,
        'framework/tests/wire-contracts/frame/group_update_subscription.json' => true,
        'framework/tests/wire-contracts/frame/page_update_subscription.json' => true,
    ];

    /**
     * File name endings that make a file a test, by extension, for each side of the wire.
     *
     * @var array<string, array<string, string>>
     */
    private const array TEST_ENDINGS = [
        self::SIDE_PHP => ['php' => 'Test.php'],
        self::SIDE_BROWSER => ['ts' => '.test.ts', 'tsx' => '.test.tsx'],
    ];

    /**
     * Paths that read samples and are no tests of a contract, from the repository root: the
     * readers' own tests read a sample out of a temporary home under made-up addresses, and the
     * guards' fixtures — and the test that pins this rule's report over them — name whatever
     * their case needs.
     *
     * @var list<string>
     */
    private const array NOT_TESTS = [
        'framework/tests/CodeStyle/Fixtures',
        'framework/tests/Unit/CodeStyle/WireContractCoverageFixtureTest.php',
        'framework/tests/Unit/WireContractSampleTest.php',
        'framework/frontend/core/test/wireContract/wireContract.test.ts',
    ];

    /** A sample address the way a test hands it to a reader, quoted once. */
    private const string NAMED_ADDRESS = "~'((?:action|page|frame)/[^'/\\\\]+\\.json)'~";

    /** A string literal the name on the wire may be read from: single-quoted, nothing escaped, never empty. */
    private const string STRING_LITERAL = "~^'([^'\\\\]+)'$~";

    /** A class constant as the qualified value text spells it, an optional leading backslash allowed. */
    private const string CLASS_CONSTANT = '~^\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)::([A-Za-z_][A-Za-z0-9_]*)$~';

    /** Prefix that turns stored source text back into something the tokenizer reads as code. */
    private const string OPEN_TAG = '<?php ';

    /** The sample as a whole: it may not exist yet, so the declaration is named in the message instead. */
    private const int SAMPLE_LINE = 1;

    /** The rule file as a whole: the anchor that is gone is named in the message. */
    private const int ANCHOR_LINE = 1;

    private string $treeRoot;

    private string $pageBase;

    private string $agentBase;

    private string $frameReader;

    private string $signalKey;

    /**
     * @param string $treeRoot Absolute path of the tree the owners' directories stand in
     * @param string $pageBase Fully qualified base every page reaches
     * @param string $agentBase Fully qualified base every agent reaches
     * @param string $frameReader Fully qualified class whose onFrame reads the browser's frames
     * @param string $signalKey Qualified `Class::CONSTANT` text of the BROWSER key a page reply is declared by
     */
    private function __construct(string $treeRoot, string $pageBase, string $agentBase, string $frameReader, string $signalKey)
    {
        $this->treeRoot = rtrim($treeRoot, '/');
        $this->pageBase = $pageBase;
        $this->agentBase = $agentBase;
        $this->frameReader = $frameReader;
        $this->signalKey = $signalKey;
    }

    /**
     * @param string $repositoryRoot Absolute path of the repository root
     * @return self Rule that judges the repository's own declarations, samples and tests
     */
    public static function forRepository(string $repositoryRoot): self
    {
        return new self($repositoryRoot, self::PAGE_BASE, self::AGENT_BASE, self::FRAME_READER, self::SIGNAL_KEY);
    }

    /**
     * The bases are named from outside for the fixtures alone. A toy tree cannot declare the
     * production names — the fixture roots follow PSR-4 like every other file under
     * `framework/tests`, and a second declaration of a real class name would collide with the
     * one the autoloader already answers with. The layout is not named: the toy tree repeats it.
     *
     * @param string $treeRoot Absolute path of the toy tree, laid out as the repository is
     * @param string $pageBase Fully qualified toy page base
     * @param string $agentBase Fully qualified toy agent base
     * @param string $frameReader Fully qualified toy frame reader
     * @param string $signalKey Qualified `Class::CONSTANT` text of the toy signal key
     * @return self Rule that judges the toy tree by the very same code
     */
    public static function forTree(string $treeRoot, string $pageBase, string $agentBase, string $frameReader, string $signalKey): self
    {
        return new self($treeRoot, $pageBase, $agentBase, $frameReader, $signalKey);
    }

    /**
     * @return string Rule id
     */
    public function id(): string
    {
        return self::ID;
    }

    /**
     * @return string Owning document
     */
    public function doc(): string
    {
        return self::DOC;
    }

    /**
     * @param SourceIndex $index Indexed source tree of every production root
     * @return iterable<Violation> One entry per uncovered contract and per unreadable declaration, ordered by path and line
     */
    public function check(SourceIndex $index): iterable
    {
        ['contracts' => $contracts, 'violations' => $violations] = $this->readDeclarations($index);
        $named = $this->namedAddresses(array_values(array_unique(array_column($contracts, 'owner'))));
        foreach ($contracts as $samplePath => $contract) {
            $violations = [...$violations, ...$this->judge($samplePath, $contract, $named[$contract['owner']])];
        }

        usort($violations, static fn(Violation $left, Violation $right): int
            => [$left->relativePath, $left->line, $left->message] <=> [$right->relativePath, $right->line, $right->message]);

        yield from $violations;
    }

    /**
     * Page names with no own browser signal can keep an existing reply sample live. Only page
     * replies declared through BROWSER require new coverage from this rule.
     *
     * @param SourceIndex $index Indexed source tree of every production root
     * @return array{
     *   contracts: array<string, array{owner: string, kind: string, name: string, path: string, line: int, by: string}>,
     *   addresses: list<string>,
     *   violations: list<Violation>,
     * } Contracts requiring proof, all declared sample paths, and declaration findings
     */
    public function readDeclarations(SourceIndex $index): array
    {
        $read = [...$this->readAnchors($index), ...$this->readFrameReader($index)];
        $pageAddresses = [];
        $pageNames = [];
        foreach ($index->classes() as $class) {
            if (!isset($class->qualifiedConstants[self::PAGE])) {
                continue;
            }
            $name = $this->literal($index, $class, $class->qualifiedConstants[self::PAGE], []);
            $owner = $this->ownerOf($class->path);
            $page = $owner !== null && $this->reaches($index, $class, $this->pageBase);
            if ($name !== null) {
                $pageNames[$class->name] = $name;
                if ($page) {
                    $pageAddresses[$this->samplePath(['owner' => $owner, 'kind' => self::KIND_PAGE, 'name' => $name])] = true;
                }
            } elseif ($page && strcasecmp($class->name, $this->pageBase) !== 0) {
                $pageNames[$class->name] = null;
                $read[] = $this->unresolved($class->path, $class->line, $class->shortName() . '::' . self::PAGE);
            }
        }
        foreach ($index->classes() as $class) {
            $read = [
                ...$read,
                ...$this->readActions($index, $class, self::ACTIONS, $this->pageBase),
                ...$this->readActions($index, $class, self::AGENT_ACTIONS, $this->agentBase),
                ...$this->readPageReply($index, $class, $pageNames),
                ...$this->readReaderOverride($index, $class),
            ];
        }

        $violations = array_values(array_filter($read, static fn(array|Violation $item): bool => $item instanceof Violation));
        $contracts = array_values(array_filter($read, static fn(array|Violation $item): bool => is_array($item)));
        usort($contracts, static fn(array $left, array $right): int
            => [$left['path'], $left['line'], $left['kind'], $left['name']]
                <=> [$right['path'], $right['line'], $right['kind'], $right['name']]);

        $first = [];
        foreach ($contracts as $contract) {
            $first[$this->samplePath($contract)] ??= $contract;
        }
        return ['contracts' => $first, 'addresses' => array_keys($first + $pageAddresses), 'violations' => $violations];
    }

    /**
     * @param string $samplePath Sample address from the repository root
     * @param array{owner: string, kind: string, name: string, path: string, line: int, by: string} $contract First declaration of the contract
     * @param array<string, array<string, true>> $named Addresses named by the owner's tests, by side
     * @return list<Violation> The line naming everything the contract lacks, or nothing when it is covered
     */
    private function judge(string $samplePath, array $contract, array $named): array
    {
        $address = $contract['kind'] . '/' . $contract['name'] . '.json';
        $missing = [];
        if (!is_file($this->treeRoot . '/' . $samplePath)) {
            $missing[] = 'no sample file';
        }
        $required = isset(self::BROWSER_CONDITIONS[$samplePath]) ? [self::SIDE_PHP] : [self::SIDE_PHP, self::SIDE_BROWSER];
        foreach ($required as $side) {
            if (!isset($named[$side][$address])) {
                $missing[] = "no {$side} test names '{$address}'";
            }
        }
        if ($missing === []) {
            return [];
        }

        return [new Violation(
            self::ID,
            $samplePath,
            self::SAMPLE_LINE,
            "{$contract['kind']} '{$contract['name']}' declared by {$contract['by']} at {$contract['path']}:{$contract['line']}"
                . ' is not covered: ' . implode('; ', $missing),
        )];
    }

    /**
     * @param array{owner: string, kind: string, name: string} $contract Contract to address
     * @return string Path of its sample from the repository root
     */
    private function samplePath(array $contract): string
    {
        return "{$contract['owner']}/" . self::LAYOUT['home'] . "/{$contract['kind']}/{$contract['name']}.json";
    }

    /**
     * Reads the tests of every owner once: the walk prunes what the scanner prunes, node_modules
     * among them, before descending — filtering a frontend's dependencies after the walk would
     * cost the guard its time budget.
     *
     * @param list<string> $owners Directories of the owners whose contracts are judged
     * @return array<string, array<string, array<string, true>>> Addresses named by tests, by owner and side
     */
    private function namedAddresses(array $owners): array
    {
        $named = [];
        foreach ($owners as $owner) {
            $roots = [
                self::SIDE_PHP => [$owner . '/' . self::LAYOUT['phpTests']],
                self::SIDE_BROWSER => array_map(
                    static fn(string $root): string => $owner . '/' . $root,
                    self::LAYOUT['browserTests'][$owner === self::FRAMEWORK ? self::FRAMEWORK : self::DEMOS],
                ),
            ];
            foreach ($roots as $side => $sideRoots) {
                $named[$owner][$side] = [];
                foreach ($sideRoots as $root) {
                    $named[$owner][$side] += $this->addressesNamedUnder($root, self::TEST_ENDINGS[$side]);
                }
            }
        }

        return $named;
    }

    /**
     * @param string $root Test root from the repository root
     * @param array<string, string> $endings File name ending that makes a file a test, by extension
     * @return array<string, true> Addresses the tests under the root name
     */
    private function addressesNamedUnder(string $root, array $endings): array
    {
        $excluded = [];
        foreach (self::NOT_TESTS as $path) {
            if (str_starts_with($path, $root . '/')) {
                $excluded[] = substr($path, strlen($root) + 1);
            }
        }

        $scanner = new SourceScanner($this->treeRoot . '/' . $root, $excluded);
        $named = [];
        foreach ($endings as $extension => $ending) {
            foreach ($scanner->files($extension) as $file) {
                $path = $root . '/' . $scanner->relativePath($file);
                if (!str_ends_with($path, $ending) || in_array($path, self::NOT_TESTS, true)) {
                    continue;
                }
                preg_match_all(self::NAMED_ADDRESS, (string)file_get_contents($file->getPathname()), $matches);
                foreach ($matches[1] as $address) {
                    $named[$address] = true;
                }
            }
        }

        return $named;
    }

    /**
     * @param SourceIndex $index Indexed source tree
     * @param ClassRecord $class Class whose own declaration is read
     * @param string $constant ACTIONS or AGENT_ACTIONS
     * @param string $base Base a class must reach for the constant to declare actions
     * @return list<array<string, int|string>|Violation> Contracts the declaration names, and a line per entry it cannot read
     */
    private function readActions(SourceIndex $index, ClassRecord $class, string $constant, string $base): array
    {
        if (!isset($class->qualifiedConstants[$constant]) || !$this->reaches($index, $class, $base)) {
            return [];
        }

        $by = $class->shortName() . '::' . $constant;
        $entries = $this->topLevelEntries($class->qualifiedConstants[$constant]);
        if ($entries === null) {
            return [$this->refusal($class->path, $class->line, "{$by} is not an array literal: the guard reads action names"
                . ' only from its own Class::CONSTANT => … entries')];
        }
        if ($entries === []) {
            return [];
        }
        $owner = $this->ownerOf($class->path);
        if ($owner === null) {
            return [$this->outsideOwners($class, $by)];
        }

        $read = [];
        foreach ($entries as $entry) {
            if ($entry['key'] === null || preg_match(self::CLASS_CONSTANT, $entry['key']) !== 1) {
                $read[] = $this->refusal($class->path, $class->line, "{$by} has an entry not keyed by a class constant ("
                    . ($entry['key'] ?? $entry['value']) . '): the guard reads an action name only from Class::CONSTANT => …');
                continue;
            }
            $name = $this->literal($index, $class, $entry['key'], []);
            if ($name === null) {
                $read[] = $this->unresolved($class->path, $class->line, "{$by} key {$entry['key']}");
                continue;
            }
            $read[] = $this->contract($owner, self::KIND_ACTION, $name, $class->path, $class->line, $by);
        }

        return $read;
    }

    /**
     * @param SourceIndex $index Indexed source tree
     * @param ClassRecord $class Class whose own BROWSER is read
     * @param array<string, ?string> $pageNames Name of every PAGE that could be read, by declaring class; null for a page's own
     *     PAGE that cannot be read and is already reported at its declaration
     * @return list<array<string, int|string>|Violation> The page reply it declares, a line when it cannot be read, or nothing
     */
    private function readPageReply(SourceIndex $index, ClassRecord $class, array $pageNames): array
    {
        if (!isset($class->qualifiedConstants[self::BROWSER]) || !$this->reaches($index, $class, $this->pageBase)) {
            return [];
        }

        $by = $class->shortName() . '::' . self::BROWSER;
        $entries = $this->topLevelEntries($class->qualifiedConstants[self::BROWSER]);
        if ($entries === null) {
            return [$this->refusal($class->path, $class->line, "{$by} is not an array literal: the guard cannot tell"
                . ' whether the page answers a subscription')];
        }
        $answers = false;
        foreach ($entries as $entry) {
            if ($entry['key'] === null || preg_match(self::CLASS_CONSTANT, $entry['key']) !== 1) {
                return [$this->refusal($class->path, $class->line, "{$by} has an entry not keyed by a class constant ("
                    . ($entry['key'] ?? $entry['value']) . '): the guard cannot tell whether the page answers a subscription')];
            }
            $answers = $answers || ltrim($entry['key'], '\\') === $this->signalKey;
        }
        if (!$answers) {
            return [];
        }

        $declarer = $this->declaringClass($index, $class, self::PAGE);
        if ($declarer === null || !array_key_exists($declarer->name, $pageNames)) {
            return [$this->unresolved($class->path, $class->line, $class->shortName()
                . ' answers a page subscription through BROWSER, and its PAGE')];
        }
        $name = $pageNames[$declarer->name];
        if ($name === null) {
            // The declaration itself is reported once, even when several pages use it.
            return [];
        }
        $by = $declarer->shortName() . '::' . self::PAGE;
        $owner = $this->ownerOf($declarer->path);
        if ($owner === null) {
            return [$this->outsideOwners($declarer, $by)];
        }

        return [$this->contract($owner, self::KIND_PAGE, $name, $declarer->path, $declarer->line, $by)];
    }

    /**
     * A base or a signal key the tree no longer holds is never met while the classes are read:
     * no class reaches a base that is gone, no key equals a key that is gone. So each is asked
     * for once, up front.
     *
     * @param SourceIndex $index Indexed source tree
     * @return list<Violation> A line per anchor the index does not hold
     */
    private function readAnchors(SourceIndex $index): array
    {
        $bases = [
            "page base {$this->pageBase}" => [$this->pageBase, 'no class reaches it, so no page declares an action or a reply'],
            "agent base {$this->agentBase}" => [$this->agentBase, 'no class reaches it, so no agent declares an action'],
        ];
        $read = [];
        foreach ($bases as $anchor => [$base, $silence]) {
            if ($index->find($base) === null) {
                $read[] = $this->missingAnchor($anchor, $silence);
            }
        }
        [$keyClass, $keyConstant] = explode('::', $this->signalKey, 2);
        $keyHolder = $index->find($keyClass);
        if ($keyHolder === null || $this->declaringClass($index, $keyHolder, $keyConstant) === null) {
            $read[] = $this->missingAnchor("signal key {$this->signalKey}", 'no BROWSER key equals it, so no page declares a reply');
        }

        return $read;
    }

    /**
     * The frame reader is found once for its three readings: a reader the index does not hold, one
     * outside the owners and a handleFrame that is gone are each a single line, given here.
     *
     * @param SourceIndex $index Indexed source tree
     * @return list<array<string, int|string>|Violation> The frame contracts the reader declares and a line per unreadable one
     */
    private function readFrameReader(SourceIndex $index): array
    {
        $reader = $index->find($this->frameReader);
        if ($reader === null) {
            return [$this->missingAnchor("frame reader {$this->frameReader}", 'no frame a browser sends is read')];
        }
        $owner = $this->ownerOf($reader->path);
        if ($owner === null) {
            return [$this->outsideOwners($reader, $reader->shortName() . '::' . self::ON_FRAME)];
        }

        $read = $this->readFrames($index, $reader, $owner);
        $dispatch = $reader->methods[strtolower(self::HANDLE_FRAME)] ?? null;
        if ($dispatch === null) {
            return [...$read, $this->missingAnchor("text frame reader {$this->frameReader}::" . self::HANDLE_FRAME,
                'no text frame a browser sends is read')];
        }

        return [
            ...$read,
            ...$this->readTextFrames($index, $reader, $owner, $dispatch),
            ...$this->readBinaryFrames($index, $reader, $owner, $dispatch),
        ];
    }

    /**
     * @param SourceIndex $index Indexed source tree
     * @param ClassRecord $reader The frame reader
     * @param string $owner Directory of the reader's owner
     * @return list<array<string, int|string>|Violation> A contract per `case` label of the reader's onFrame, a line per unreadable one
     */
    private function readFrames(SourceIndex $index, ClassRecord $reader, string $owner): array
    {
        $by = $reader->shortName() . '::' . self::ON_FRAME;
        $method = $reader->methods[strtolower(self::ON_FRAME)] ?? null;
        $labels = $method === null ? [] : $this->caseLabels($method);
        if ($labels === []) {
            return [$this->refusal($reader->path, $method?->line ?? $reader->line, "{$by} reads no frame under a case label:"
                . ' the guard reads frame types only from case Class::CONSTANT, so every frame would go unread')];
        }

        $read = [];
        foreach ($labels as [$line, $label]) {
            if (preg_match(self::CLASS_CONSTANT, $label) !== 1) {
                $read[] = $this->refusal($reader->path, $line, "{$by} reads a frame under a label that is not a class"
                    . " constant ({$label}): the guard reads a frame type only from case Class::CONSTANT");
                continue;
            }
            $type = $this->literal($index, $reader, $label, []);
            $read[] = $type === null
                ? $this->unresolved($reader->path, $line, "{$by} label {$label}")
                : $this->contract($owner, self::KIND_FRAME, $type, $reader->path, $line, $by);
        }

        return $read;
    }

    /**
     * A text frame that is not JSON never reaches onFrame: handleFrame tells it apart by comparing
     * the frame's whole payload with a constant, and each such comparison is a frame contract named
     * by the constant's value.
     *
     * @param SourceIndex $index Indexed source tree
     * @param ClassRecord $reader The frame reader
     * @param string $owner Directory of the reader's owner
     * @param MethodRecord $method The reader's handleFrame
     * @return list<array<string, int|string>|Violation> A contract per payload comparison of the reader's handleFrame, a line per
     *     unreadable one
     */
    private function readTextFrames(SourceIndex $index, ClassRecord $reader, string $owner, MethodRecord $method): array
    {
        $by = $reader->shortName() . '::' . self::HANDLE_FRAME;
        try {
            $comparisons = $this->payloadComparisons($method);
        } catch (Error $error) {
            return [$this->refusal($reader->path, $method->bodyLine + $error->getStartLine() - 1, "{$by} cannot be read")];
        }

        $read = [];
        foreach ($comparisons as [$line, $operand]) {
            if ($operand === null) {
                $read[] = $this->refusal($reader->path, $line, "{$by} uses the frame payload or DTO in an unsupported form:"
                    . ' the guard reads a text frame only from $frame->payload === Class::CONSTANT');
                continue;
            }
            if (preg_match(self::CLASS_CONSTANT, $operand) !== 1) {
                $read[] = $this->refusal($reader->path, $line, "{$by} compares the frame payload with something that is not a class"
                    . " constant ({$operand}): the guard reads a text frame only from \$frame->payload === Class::CONSTANT");
                continue;
            }
            $text = $this->literal($index, $reader, $operand, []);
            $read[] = $text === null
                ? $this->unresolved($reader->path, $line, "{$by} comparison with {$operand}")
                : $this->contract($owner, self::KIND_FRAME, $text, $reader->path, $line, $by);
        }

        return $read;
    }

    /**
     * The binary payload reaches the queue through handleFrame, so its address comes from the
     * signal type queued by onFrameBinary.
     *
     * @param SourceIndex $index Indexed source tree
     * @param ClassRecord $reader The frame reader
     * @param string $owner Directory of the reader's owner
     * @param MethodRecord $dispatch The reader's handleFrame
     * @return list<array<string, int|string>|Violation> The binary frame contract or a line at its unreadable declaration
     */
    private function readBinaryFrames(SourceIndex $index, ClassRecord $reader, string $owner, MethodRecord $dispatch): array
    {
        $by = $reader->shortName() . '::' . self::ON_FRAME_BINARY;
        $dispatchLine = $this->binaryDispatchLine($dispatch);
        if ($dispatchLine === null) {
            return [$this->refusal($reader->path, $dispatch->line, $reader->shortName() . '::' . self::HANDLE_FRAME
                . ' does not call ' . self::ON_FRAME_BINARY . ' under case self::' . self::OPCODE_BINARY . ': the binary frame cannot be read')];
        }

        $handler = $reader->methods[strtolower(self::ON_FRAME_BINARY)] ?? null;
        if ($handler === null) {
            return [$this->refusal($reader->path, $dispatchLine, "{$by} is missing: the binary frame cannot be read")];
        }

        $queue = preg_quote(Hilos::class, '~') . '\s*::\s*\$sr\s*->\s*queueSignal\s*\(';
        $source = '\s*new\s+' . preg_quote(SignalSource::class, '~') . '\s*\([^()]*\)\s*,';
        $type = '\s*new\s+' . preg_quote(SignalType::class, '~') . '\s*\(([^()]*)\)\s*,';
        if (preg_match('~' . $queue . $source . $type . '~', $handler->bodySource, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return [$this->refusal($reader->path, $handler->line, "{$by} does not queue a readable SignalType: the binary frame cannot be read")];
        }

        [$argument, $offset] = $match[1];
        $line = $handler->bodyLine + substr_count(substr($handler->bodySource, 0, $offset), "\n");
        $constant = implode('', array_column($this->significantTokens($argument), 1));
        $name = preg_match(self::CLASS_CONSTANT, $constant) === 1 ? $this->literal($index, $reader, $constant, []) : null;

        return [$name === null
            ? $this->unresolved($reader->path, $line, "{$by} queued SignalType {$constant}")
            : $this->contract($owner, self::KIND_FRAME, $name, $reader->path, $line, $by)];
    }

    /**
     * @param MethodRecord $method The reader's handleFrame
     * @return ?int Line of the call in the binary opcode case, or null when the dispatch is unreadable
     */
    private function binaryDispatchLine(MethodRecord $method): ?int
    {
        $tokens = $this->significantTokens($method->bodySource);
        $depth = 0;
        $caseDepth = null;
        foreach ($tokens as $at => $token) {
            if ($depth === $caseDepth && in_array($token[0], [T_CASE, T_DEFAULT, '}'], true)) {
                $caseDepth = null;
            }
            $depth += match ($token[0]) {
                '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES => 1,
                '}' => -1,
                default => 0,
            };
            if ($token[0] === T_CASE || $token[0] === T_DEFAULT) {
                $label = array_column(array_slice($tokens, $at, 4), 1);
                if ($label === ['case', 'self', '::', self::OPCODE_BINARY]
                    && in_array($tokens[$at + 4][0] ?? null, [':', ';'], true)
                ) {
                    $caseDepth = $depth;
                }
            }
            if ($caseDepth !== null && $token[0] === T_VARIABLE
                && array_column(array_slice($tokens, $at, 4), 1) === ['$this', '->', self::ON_FRAME_BINARY, '(']
            ) {
                return $method->bodyLine + $token[2] - 1;
            }
        }

        return null;
    }

    /**
     * A frame a class reads for itself never reaches the labels the guard reads, so the
     * framework's reader is the only place the server may read one.
     *
     * @param SourceIndex $index Indexed source tree
     * @param ClassRecord $class Class to place
     * @return list<Violation> A line per reader method the class overrides outside the framework's source root
     */
    private function readReaderOverride(SourceIndex $index, ClassRecord $class): array
    {
        if ($class->name === $this->frameReader
            || $this->ownerOf($class->path) === self::FRAMEWORK
            || !$this->reaches($index, $class, $this->frameReader)
        ) {
            return [];
        }

        $read = [];
        foreach ([self::ON_FRAME, self::ON_UNKNOWN_FRAME, self::ON_FRAME_BINARY] as $method) {
            $override = $class->methods[strtolower($method)] ?? null;
            if ($override !== null) {
                $read[] = $this->refusal($class->path, $override->line, $class->shortName() . "::{$method} overrides the"
                    . ' frame reader outside ' . self::FRAMEWORK . '/' . self::LAYOUT['source']
                    . ': a frame it reads itself is a contract the guard cannot read');
            }
        }

        return $read;
    }

    /**
     * Reads the labels lexically off the compact body the index keeps, whose line breaks
     * stand where the source's do, so a label's line is the body's first line plus the
     * breaks before it. A label ends at its `:` or `;`; whatever stands between `case` and
     * that end is the label, judged by the caller.
     *
     * @param MethodRecord $method The reader's onFrame
     * @return list<array{0: int, 1: string}> Source line and label text, whitespace dropped, in source order
     */
    private function caseLabels(MethodRecord $method): array
    {
        $tokens = $this->significantTokens($method->bodySource);
        $labels = [];
        foreach ($tokens as $at => $token) {
            if ($token[0] !== T_CASE) {
                continue;
            }
            $label = '';
            for ($next = $at + 1; isset($tokens[$next]) && $tokens[$next][0] !== ':' && $tokens[$next][0] !== ';'; $next++) {
                $label .= $tokens[$next][1];
            }
            $labels[] = [$method->bodyLine + $token[2] - 1, $label];
        }

        return $labels;
    }

    /**
     * @param MethodRecord $method The reader's handleFrame
     * @return list<array{int, ?string}> Source line and comparison operand, or null for unsupported use
     */
    private function payloadComparisons(MethodRecord $method): array
    {
        $frames = array_keys($method->variableTypes, WebSocketFrameDTO::class, true);
        $source = self::OPEN_TAG . $method->bodySource;
        $nodes = (new ParserFactory())->createForHostVersion()->parse($source);
        $nodes = (new NodeTraverser(new ParentConnectingVisitor()))->traverse($nodes ?? []);
        $comparisons = [];
        foreach ((new NodeFinder())->findInstanceOf($nodes, Variable::class) as $frame) {
            if (!is_string($frame->name) || !in_array('$' . $frame->name, $frames, true) || !$this->usesFrameBinding($frame)) {
                continue;
            }

            $property = $frame->getAttribute('parent');
            $member = $property instanceof PropertyFetch && $property->var === $frame && $property->name instanceof Identifier
                ? $property->name->toString() : null;
            if ($member === 'opcode' || $member === 'fin') {
                continue;
            }

            $line = $method->bodyLine + $frame->getStartLine() - 1;
            $operand = null;
            if ($member === self::PAYLOAD) {
                $parent = $property->getAttribute('parent');
                if ($this->passesPayload($property, $parent)) {
                    continue;
                }
                $other = $this->comparisonOperand($property, $parent);
                if ($other !== null) {
                    $text = substr($source, $other->getStartFilePos(), $other->getEndFilePos() - $other->getStartFilePos() + 1);
                    $operand = implode('', array_column($this->significantTokens($text), 1));
                }
            }

            $comparisons["{$line}:{$operand}"] = [$line, $operand];
        }

        return array_values($comparisons);
    }

    /**
     * @param Variable $frame Occurrence of a name from the frame reader's signature
     * @return bool Whether that binding reaches the occurrence through each enclosing function
     */
    private function usesFrameBinding(Variable $frame): bool
    {
        for ($scope = $frame->getAttribute('parent'); $scope !== null; $scope = $scope->getAttribute('parent')) {
            if (!$scope instanceof FunctionLike) {
                continue;
            }
            foreach ($scope->getParams() as $parameter) {
                if ($parameter->var instanceof Variable && $parameter->var->name === $frame->name) {
                    return false;
                }
            }
            if ($scope instanceof ArrowFunction) {
                continue;
            }
            if ($scope instanceof Closure) {
                foreach ($scope->uses as $use) {
                    if ($use->var->name === $frame->name) {
                        continue 2;
                    }
                }
            }
            return false;
        }
        return true;
    }

    /**
     * @param PropertyFetch $payload Direct read of the frame payload
     * @param ?Node $parent Expression immediately using the payload
     * @return ?Expr The opposite operand of an equality comparison
     */
    private function comparisonOperand(PropertyFetch $payload, ?Node $parent): ?Expr
    {
        if (!$parent instanceof Identical && !$parent instanceof NotIdentical && !$parent instanceof Equal && !$parent instanceof NotEqual) {
            return null;
        }
        return $parent->left === $payload ? $parent->right : $parent->left;
    }

    /**
     * @param PropertyFetch $payload Direct read of the frame payload
     * @param ?Node $parent Expression immediately using the payload
     * @return bool Whether the payload goes straight to the fragment buffer or a socket handler
     */
    private function passesPayload(PropertyFetch $payload, ?Node $parent): bool
    {
        if ($parent instanceof Assign || $parent instanceof Concat) {
            return $parent->getAttribute('parent') instanceof Expression && $parent->expr === $payload && $parent->var instanceof PropertyFetch
                && $this->isThis($parent->var->var) && $parent->var->name instanceof Identifier
                && $parent->var->name->toString() === self::FRAGMENTED_PAYLOAD;
        }
        if (!$parent instanceof Arg || $parent->byRef || $parent->unpack || $parent->name !== null) {
            return false;
        }
        $call = $parent->getAttribute('parent');
        return $call instanceof MethodCall && $this->isThis($call->var) && $call->args === [$parent] && $call->name instanceof Identifier
            && in_array($call->name->toString(), [self::ON_FRAME, self::ON_FRAME_BINARY, self::SEND_PONG], true);
    }

    /**
     * @param Expr $receiver Object receiving a property access or a call
     * @return bool Whether the receiver is the reader itself
     */
    private function isThis(Expr $receiver): bool
    {
        return $receiver instanceof Variable && $receiver->name === 'this';
    }

    /**
     * Splits an array literal's value text at its top level. Nested arrays, calls and strings
     * stay whole inside the value they belong to; the key is the text before the entry's own
     * `=>`, and an entry without one — a list item or a spread — has none.
     *
     * @param string $value Qualified value text of a constant
     * @return ?list<array{key: ?string, value: string}> Entries in source order, or null when the text is not an array literal
     */
    private function topLevelEntries(string $value): ?array
    {
        $tokens = $this->significantTokens($value);
        if (($tokens[0][0] ?? null) !== '[' || end($tokens)[0] !== ']') {
            return null;
        }

        $entries = [];
        $key = null;
        $text = '';
        $depth = 0;
        foreach (array_slice($tokens, 1, -1) as $token) {
            if ($depth === 0 && $token[0] === ',') {
                $entries[] = ['key' => $key, 'value' => $text];
                [$key, $text] = [null, ''];
                continue;
            }
            if ($depth === 0 && $token[0] === T_DOUBLE_ARROW && $key === null) {
                [$key, $text] = [$text, ''];
                continue;
            }
            $depth += match ($token[0]) {
                '[', '(', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES => 1,
                ']', ')', '}' => -1,
                default => 0,
            };
            $text .= $token[1];
        }
        if ($key !== null || $text !== '') {
            $entries[] = ['key' => $key, 'value' => $text];
        }

        return $entries;
    }

    /**
     * @param string $source Source text without its opening tag
     * @return list<array{0: int|string, 1: string, 2: int}> Tokens without whitespace and comments, each with its line in the text
     */
    private function significantTokens(string $source): array
    {
        $significant = [];
        foreach (array_slice(token_get_all(self::OPEN_TAG . $source), 1) as $token) {
            $type = is_array($token) ? $token[0] : $token;
            if ($type === T_WHITESPACE || $type === T_COMMENT || $type === T_DOC_COMMENT) {
                continue;
            }
            $significant[] = is_array($token) ? $token : [$token, $token, 0];
        }

        return $significant;
    }

    /**
     * Follows a class constant to the string literal it finally stands for, each step read on
     * the class that declares the constant, so `self` and `parent` mean what they mean there.
     *
     * @param SourceIndex $index Indexed source tree
     * @param ClassRecord $context Class the text is written in
     * @param string $text Qualified value text
     * @param array<string, true> $seen Constants already followed, which ends a cycle
     * @return ?string The literal's content, or null when the text does not resolve to a non-empty one
     */
    private function literal(SourceIndex $index, ClassRecord $context, string $text, array $seen): ?string
    {
        if (preg_match(self::STRING_LITERAL, $text, $literal) === 1) {
            return $literal[1];
        }
        if (preg_match(self::CLASS_CONSTANT, $text, $reference) !== 1) {
            return null;
        }

        $written = strtolower($reference[1]);
        $owner = match ($written) {
            'self', 'static' => $context,
            'parent' => $context->parent === null ? null : $index->find($context->parent),
            default => $index->find($reference[1]),
        };
        $declarer = $owner === null ? null : $this->declaringClass($index, $owner, $reference[2]);
        if ($declarer === null) {
            return null;
        }
        $step = strtolower($declarer->name) . '::' . $reference[2];
        if (isset($seen[$step])) {
            return null;
        }

        return $this->literal($index, $declarer, $declarer->qualifiedConstants[$reference[2]], [...$seen, $step => true]);
    }

    /**
     * Walks the parent chain the way an inherited constant is resolved, and answers with the
     * class itself rather than the text: the owner of a page reply is the root its PAGE stands in.
     *
     * @param SourceIndex $index Indexed source tree
     * @param ClassRecord $class Class the constant is read on
     * @param string $constant Constant name as written
     * @return ?ClassRecord The nearest class in the chain declaring the constant, or null when none does
     */
    private function declaringClass(SourceIndex $index, ClassRecord $class, string $constant): ?ClassRecord
    {
        $seen = [];
        $current = $class;
        while ($current !== null && !isset($seen[strtolower($current->name)])) {
            if (isset($current->qualifiedConstants[$constant])) {
                return $current;
            }
            $seen[strtolower($current->name)] = true;
            $current = $current->parent === null ? null : $index->find($current->parent);
        }

        return null;
    }

    /**
     * @param SourceIndex $index Indexed source tree
     * @param ClassRecord $class Class to place
     * @param string $base Fully qualified base
     * @return bool True when the parent chain reaches the base, the base itself included
     */
    private function reaches(SourceIndex $index, ClassRecord $class, string $base): bool
    {
        $seen = [];
        $current = $class;
        while ($current !== null && !isset($seen[strtolower($current->name)])) {
            if (strcasecmp($current->name, $base) === 0) {
                return true;
            }
            $seen[strtolower($current->name)] = true;
            $current = $current->parent === null ? null : $index->find($current->parent);
        }

        return false;
    }

    /**
     * @param string $path File path from the repository root
     * @return ?string Directory of the owner whose source root holds the file, or null when no owner's does
     */
    private function ownerOf(string $path): ?string
    {
        if (str_starts_with($path, self::FRAMEWORK . '/' . self::LAYOUT['source'] . '/')) {
            return self::FRAMEWORK;
        }
        $segments = explode('/', $path, 4);
        if (count($segments) === 4 && $segments[0] === self::DEMOS && $segments[2] === self::LAYOUT['source']) {
            return self::DEMOS . '/' . $segments[1];
        }

        return null;
    }

    /**
     * @param string $owner Directory of the owner
     * @param string $kind KIND_ACTION, KIND_PAGE or KIND_FRAME
     * @param string $name Name on the wire
     * @param string $path File of the declaration, from the repository root
     * @param int $line Line of the declaration
     * @param string $by What declares it, the way the report names it
     * @return array{owner: string, kind: string, name: string, path: string, line: int, by: string} One declared contract
     */
    private function contract(string $owner, string $kind, string $name, string $path, int $line, string $by): array
    {
        return ['owner' => $owner, 'kind' => $kind, 'name' => $name, 'path' => $path, 'line' => $line, 'by' => $by];
    }

    /**
     * @param string $path File of the declaration
     * @param int $line Line of the declaration
     * @param string $message What cannot be read, and why
     * @return Violation Line that is fixed rather than recorded
     */
    private function refusal(string $path, int $line, string $message): Violation
    {
        return new Violation(self::ID, $path, $line, $message);
    }

    /**
     * @param string $path File of the declaration
     * @param int $line Line of the declaration
     * @param string $what The declaration whose value is not a literal
     * @return Violation Line that is fixed rather than recorded
     */
    private function unresolved(string $path, int $line, string $what): Violation
    {
        return $this->refusal($path, $line, "{$what} does not resolve to a non-empty string literal: the name on the wire cannot be read");
    }

    /**
     * The anchor has no place in the tree any more, so the line stands where it is named.
     *
     * @param string $anchor The anchor, its role first
     * @param string $silence What goes unread without it
     * @return Violation Line that is fixed rather than recorded
     */
    private function missingAnchor(string $anchor, string $silence): Violation
    {
        return $this->refusal(self::RULE_FILE, self::ANCHOR_LINE, "{$anchor} is not in the index: {$silence}"
            . ' — follow it to its new name, or restore it');
    }

    /**
     * @param ClassRecord $class Class holding the declaration
     * @param string $by The declaration, the way the report names it
     * @return Violation Line that is fixed rather than recorded
     */
    private function outsideOwners(ClassRecord $class, string $by): Violation
    {
        return $this->refusal($class->path, $class->line, "{$by} declares contracts outside " . self::FRAMEWORK . '/'
            . self::LAYOUT['source'] . ' and ' . self::DEMOS . '/<name>/' . self::LAYOUT['source'] . ': no owner has a home for their samples');
    }
}
