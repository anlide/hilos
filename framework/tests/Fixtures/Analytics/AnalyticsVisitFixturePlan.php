<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Analytics;

use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsBrowserEntry;
use Hilos\Core\Analytics\AnalyticsJournalDirectory;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsPageView;
use Hilos\Core\Analytics\AnalyticsPageViewKind;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsVisitBoundary;
use Hilos\Core\Analytics\AnalyticsVisitEnd;
use Hilos\Core\Analytics\AnalyticsVisitEventKind;
use Hilos\Core\Analytics\AnalyticsVisitFact;
use Hilos\Core\Analytics\AnalyticsVisitParticipant;
use Hilos\Core\Analytics\AnalyticsWsConnectionEvidence;
use Hilos\Core\Analytics\AnalyticsWsConnectionState;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Utils\Helpers\RandomHelper;

/**
 * Pure in-memory plan for two isolated analytics visit examples across two nodes.
 *
 * Example 1 (`tab_reconnects`) covers overlapping tabs on two nodes, closing one tab,
 * `browserSessionRename`, reconnect gaps of +20 000, +59 999 and +60 000 ms within one visit,
 * and +60 001 ms opening the next visit (or a standalone disconnect without return when
 * `$includeTabReturns` is false).
 *
 * Example 2 (`account_transitions`) covers guest -> SIGN_IN A -> SIGN_OUT A -> guest -> SIGN_IN B ->
 * TAKEOVER_START (admin B as target A) -> TAKEOVER_STOP -> admin B in one browser session with a
 * reconnect pause shorter than a minute across the two nodes, producing six visits.
 */
final readonly class AnalyticsVisitFixturePlan
{
    public const string EXAMPLE_TAB_RECONNECTS = 'tab_reconnects';
    public const string EXAMPLE_ACCOUNT_TRANSITIONS = 'account_transitions';

    public const string SESSION_TAB_RECONNECTS = 'tab_reconnects';
    public const string SESSION_ACCOUNT_TRANSITIONS = 'account_transitions';

    public const string ROLE_USER_A = 'user_a';
    public const string ROLE_ADMIN_B = 'admin_b';

    public const string VISIT_RECONNECTS_JOINED = 'tab_reconnects_joined';
    public const string VISIT_RECONNECTS_SEPARATED = 'tab_reconnects_separated';
    public const string VISIT_TRANSITIONS_GUEST_INITIAL = 'transitions_guest_initial';
    public const string VISIT_TRANSITIONS_USER_A = 'transitions_user_a';
    public const string VISIT_TRANSITIONS_GUEST_BETWEEN = 'transitions_guest_between';
    public const string VISIT_TRANSITIONS_ADMIN_B_BEFORE = 'transitions_admin_b_before';
    public const string VISIT_TRANSITIONS_TAKEOVER_B_AS_A = 'transitions_takeover_b_as_a';
    public const string VISIT_TRANSITIONS_ADMIN_B_AFTER = 'transitions_admin_b_after';

    public const string TAB_INITIAL_A = 'tab_initial_a';
    public const string TAB_OVERLAP_B = 'tab_overlap_b';
    public const string TAB_RETURN_20000 = 'tab_return_20000';
    public const string TAB_RETURN_59999 = 'tab_return_59999';
    public const string TAB_RETURN_60000 = 'tab_return_60000';
    public const string TAB_RETURN_60001 = 'tab_return_60001';
    public const string TAB_TRANSITIONS_A = 'tab_transitions_a';
    public const string TAB_TRANSITIONS_B = 'tab_transitions_b';

    public const string ACTION_TAB_INITIAL_A = 'tab_initial_a';
    public const string ACTION_TAB_OVERLAP_B = 'tab_overlap_b';
    public const string ACTION_RETURN_20000 = 'return_20000';
    public const string ACTION_RETURN_59999 = 'return_59999';
    public const string ACTION_RETURN_60000 = 'return_60000';
    public const string ACTION_RETURN_60001 = 'return_60001';
    public const string ACTION_GUEST_BARE = 'guest_bare';
    public const string ACTION_SIGN_IN_A_ATTEMPT = 'sign_in_a_attempt';
    public const string ACTION_AFTER_SIGN_IN_A = 'after_sign_in_a';
    public const string ACTION_SIGN_OUT_A_ATTEMPT = 'sign_out_a_attempt';
    public const string ACTION_AFTER_SIGN_OUT_A = 'after_sign_out_a';
    public const string ACTION_SIGN_IN_B_ATTEMPT = 'sign_in_b_attempt';
    public const string ACTION_AFTER_SIGN_IN_B = 'after_sign_in_b';
    public const string ACTION_BEFORE_TAKEOVER_START = 'before_takeover_start';
    public const string ACTION_AFTER_TAKEOVER_START = 'after_takeover_start';
    public const string ACTION_BEFORE_TAKEOVER_STOP = 'before_takeover_stop';
    public const string ACTION_AFTER_TAKEOVER_STOP = 'after_takeover_stop';

    public const int GAP_SHORT_MS = 20_000;
    public const int GAP_BEFORE_LIMIT_MS = 59_999;
    public const int GAP_AT_LIMIT_MS = AnalyticsPresenceCalculator::RECONNECT_WINDOW_MS;
    public const int GAP_PAST_LIMIT_MS = 60_001;
    public const int TRANSITIONS_PAUSE_MS = 5_000;

    public const int NODE_ID_MAX_CHARS = 64;
    public const int LOADER_NAME_MAX_CHARS = 100;

    private const string SCOPE_PATTERN = '/^[0-9a-f]{16}$/D';
    private const int SCOPE_BYTES = 8;
    private const int SESSION_KEY_BYTES = 16;
    private const int SYNTHETIC_ID_MASK = 0x3fffffff;
    private const int SYNTHETIC_ID_FLOOR = 1_000_000;

    private const int OFFSET_TAB_INITIAL_A_OPEN = 0;
    private const int OFFSET_TAB_INITIAL_A_ENTRY = 100;
    private const int OFFSET_TAB_INITIAL_A_PAGE_OPEN = 200;
    private const int OFFSET_TAB_INITIAL_A_ACTION = 500;
    private const int OFFSET_TAB_OVERLAP_B_OPEN = 2_000;
    private const int OFFSET_TAB_OVERLAP_B_ENTRY = 2_100;
    private const int OFFSET_TAB_OVERLAP_B_PAGE_OPEN = 2_200;
    private const int OFFSET_TAB_OVERLAP_B_ACTION = 3_000;
    private const int OFFSET_TAB_INITIAL_A_CLOSE = 6_000;
    private const int OFFSET_SESSION_RENAME = 7_000;
    private const int OFFSET_TAB_OVERLAP_B_CLOSE = 10_000;

    private const int OFFSET_RETURN_20000_OPEN = 30_000;
    private const int OFFSET_RETURN_20000_ENTRY = 30_100;
    private const int OFFSET_RETURN_20000_PAGE_OPEN = 30_200;
    private const int OFFSET_RETURN_20000_ACTION = 30_500;
    private const int OFFSET_RETURN_20000_CLOSE = 35_000;

    private const int OFFSET_RETURN_59999_OPEN = 94_999;
    private const int OFFSET_RETURN_59999_ENTRY = 95_099;
    private const int OFFSET_RETURN_59999_PAGE_OPEN = 95_199;
    private const int OFFSET_RETURN_59999_ACTION = 95_499;
    private const int OFFSET_RETURN_59999_CLOSE = 100_000;

    private const int OFFSET_RETURN_60000_OPEN = 160_000;
    private const int OFFSET_RETURN_60000_ENTRY = 160_100;
    private const int OFFSET_RETURN_60000_PAGE_OPEN = 160_200;
    private const int OFFSET_RETURN_60000_ACTION = 160_500;
    private const int OFFSET_RETURN_60000_CLOSE = 165_000;

    private const int OFFSET_RETURN_60001_OPEN = 225_001;
    private const int OFFSET_RETURN_60001_ENTRY = 225_101;
    private const int OFFSET_RETURN_60001_PAGE_OPEN = 225_201;
    private const int OFFSET_RETURN_60001_ACTION = 225_501;
    private const int OFFSET_RETURN_60001_CLOSE = 230_001;

    private const int OFFSET_TRANSITIONS_A_OPEN = 0;
    private const int OFFSET_TRANSITIONS_A_ENTRY = 100;
    private const int OFFSET_GUEST_BARE_ACTION = 500;
    private const int OFFSET_TRANSITIONS_A_PAGE_OPEN = 1_000;
    private const int OFFSET_TRANSITIONS_A_PAGE_CHANGE = 2_000;
    private const int OFFSET_SIGN_IN_A_ATTEMPT = 9_000;
    private const int OFFSET_SIGN_IN_A = 10_000;
    private const int OFFSET_AFTER_SIGN_IN_A = 12_000;
    private const int OFFSET_SIGN_OUT_A_ATTEMPT = 19_000;
    private const int OFFSET_SIGN_OUT_A = 20_000;
    private const int OFFSET_AFTER_SIGN_OUT_A = 22_000;
    private const int OFFSET_TRANSITIONS_A_CLOSE = 25_000;

    private const int OFFSET_TRANSITIONS_B_OPEN = 30_000;
    private const int OFFSET_TRANSITIONS_B_ENTRY = 30_100;
    private const int OFFSET_TRANSITIONS_B_PAGE_OPEN = 30_200;
    private const int OFFSET_SIGN_IN_B_ATTEMPT = 37_000;
    private const int OFFSET_SIGN_IN_B = 38_000;
    private const int OFFSET_AFTER_SIGN_IN_B = 40_000;
    private const int OFFSET_BEFORE_TAKEOVER_START = 45_000;
    private const int OFFSET_TAKEOVER_START = 46_000;
    private const int OFFSET_AFTER_TAKEOVER_START = 48_000;
    private const int OFFSET_BEFORE_TAKEOVER_STOP = 54_000;
    private const int OFFSET_TAKEOVER_STOP = 55_000;
    private const int OFFSET_AFTER_TAKEOVER_STOP = 57_000;
    private const int OFFSET_TRANSITIONS_B_CLOSE = 65_000;

    private const int OFFSET_JOURNAL_CLOSE_MARGIN = 1_000;
    private const int MAX_REQUIRED_HEADROOM_MS = self::OFFSET_RETURN_60001_CLOSE
        + AnalyticsPresenceCalculator::RECONNECT_WINDOW_MS
        + self::OFFSET_JOURNAL_CLOSE_MARGIN;

    private const string DEFAULT_CLIENT_IP = '192.0.2.25';

    /**
     * @param string $scope Unique 16 lowercase hexadecimal instance scope
     * @param int $baseTs Base moment in non-negative Unix milliseconds
     * @param string $journalRoot Owned temporary journal root directory path
     * @param string $nodeA First owned node identifier
     * @param string $nodeB Second owned node identifier
     * @param string $nodeAFileName Ready journal file name for node A
     * @param string $nodeBFileName Ready journal file name for node B
     * @param string $runKeyA Master launch key for node A in 32 lowercase hex
     * @param string $runKeyB Master launch key for node B in 32 lowercase hex
     * @param string $userAgent Unique User-Agent dictionary value for this fixture
     * @param string $acceptLanguage Unique Accept-Language dictionary value for this fixture
     * @param string $clientIp Client IPv4 address written on openings and person events
     * @param bool $includeTabReconnects Whether Example 1 (overlapping tabs, rename, reconnect boundaries) is active
     * @param bool $includeAccountTransitions Whether Example 2 (guest, A, B, takeover transitions) is active
     * @param bool $includeTabReturns Whether Example 1 includes the four post-disconnect returns
     * @param string $sessionToken Initial browser session token of Example 1 before rotation
     * @param string $rotatedToken Surviving browser session token of Example 1 after rotation
     * @param string $transitionsSessionToken Browser session token of Example 2
     * @param string $userAName Unique display name for logical user role A
     * @param string $adminBName Unique display name for logical administrator role B
     * @param int $userAId Positive user id for logical role A
     * @param int $adminBId Positive user id for logical administrator role B
     * @param int $appSessionAId Positive application session id for user A
     * @param int $appSessionBId Positive application session id for administrator B
     * @param string $reconnectPageName Scoped page name used in Example 1
     * @param string $transitionsPageName Scoped page name used in Example 2
     * @param array<string, string> $tabAcceptKeys WebSocket accept keys indexed by TAB_* constant
     * @param array<string, string> $entryKeys 32-hex arrival entry keys indexed by TAB_* constant
     * @param array<string, string> $pageKeys 32-hex page session keys indexed by TAB_* constant
     * @param array<string, string> $pageOpeningKeys 32-hex page opening keys indexed by TAB_* constant
     * @param array<string, string> $actionKeys 32-hex action attempt keys indexed by ACTION_* constant
     * @param array<string, string> $actionNames Scoped action names indexed by ACTION_* constant
     */
    public function __construct(
        public string $scope,
        public int $baseTs,
        public string $journalRoot,
        public string $nodeA,
        public string $nodeB,
        public string $nodeAFileName,
        public string $nodeBFileName,
        public string $runKeyA,
        public string $runKeyB,
        public string $userAgent,
        public string $acceptLanguage,
        public string $clientIp,
        public bool $includeTabReconnects,
        public bool $includeAccountTransitions,
        public bool $includeTabReturns,
        public string $sessionToken,
        public string $rotatedToken,
        public string $transitionsSessionToken,
        public string $userAName,
        public string $adminBName,
        public int $userAId,
        public int $adminBId,
        public int $appSessionAId,
        public int $appSessionBId,
        public string $reconnectPageName,
        public string $transitionsPageName,
        public array $tabAcceptKeys,
        public array $entryKeys,
        public array $pageKeys,
        public array $pageOpeningKeys,
        public array $actionKeys,
        public array $actionNames,
    ) {
        $this->validateSelf();
    }

    /**
     * Builds a fresh plan in memory with independent cryptographic identifiers and zero I/O.
     *
     * @param int $baseTs Base moment in non-negative Unix milliseconds
     * @param bool $includeTabReconnects Whether to include Example 1
     * @param bool $includeAccountTransitions Whether to include Example 2
     * @param bool $includeTabReturns Whether Example 1 includes the four reconnect returns
     * @return self Fresh validated plan
     */
    public static function create(
        int $baseTs,
        bool $includeTabReconnects = true,
        bool $includeAccountTransitions = true,
        bool $includeTabReturns = true,
    ): self {
        self::assertValidBaseTimestamp($baseTs);
        self::assertExampleSelection($includeTabReconnects, $includeAccountTransitions, $includeTabReturns);

        $scope = RandomHelper::secureHex(self::SCOPE_BYTES);
        $userBaseId = self::drawPositiveId();
        $appSessionBaseId = self::drawPositiveId();

        $tabSlots = [
            self::TAB_INITIAL_A,
            self::TAB_OVERLAP_B,
            self::TAB_RETURN_20000,
            self::TAB_RETURN_59999,
            self::TAB_RETURN_60000,
            self::TAB_RETURN_60001,
            self::TAB_TRANSITIONS_A,
            self::TAB_TRANSITIONS_B,
        ];
        $tabAcceptKeys = [];
        $entryKeys = [];
        $pageKeys = [];
        $pageOpeningKeys = [];
        foreach ($tabSlots as $index => $slot) {
            $tabAcceptKeys[$slot] = "fx-ws-{$index}-" . RandomHelper::secureHex(self::SCOPE_BYTES);
            $entryKeys[$slot] = RandomHelper::secureHex(self::SESSION_KEY_BYTES);
            $pageKeys[$slot] = RandomHelper::secureHex(self::SESSION_KEY_BYTES);
            $pageOpeningKeys[$slot] = RandomHelper::secureHex(self::SESSION_KEY_BYTES);
        }

        $actionSlots = [
            self::ACTION_TAB_INITIAL_A,
            self::ACTION_TAB_OVERLAP_B,
            self::ACTION_RETURN_20000,
            self::ACTION_RETURN_59999,
            self::ACTION_RETURN_60000,
            self::ACTION_RETURN_60001,
            self::ACTION_GUEST_BARE,
            self::ACTION_SIGN_IN_A_ATTEMPT,
            self::ACTION_AFTER_SIGN_IN_A,
            self::ACTION_SIGN_OUT_A_ATTEMPT,
            self::ACTION_AFTER_SIGN_OUT_A,
            self::ACTION_SIGN_IN_B_ATTEMPT,
            self::ACTION_AFTER_SIGN_IN_B,
            self::ACTION_BEFORE_TAKEOVER_START,
            self::ACTION_AFTER_TAKEOVER_START,
            self::ACTION_BEFORE_TAKEOVER_STOP,
            self::ACTION_AFTER_TAKEOVER_STOP,
        ];
        $actionKeys = [];
        $actionNames = [];
        foreach ($actionSlots as $slot) {
            $actionKeys[$slot] = RandomHelper::secureHex(self::SESSION_KEY_BYTES);
            $actionNames[$slot] = "fx_{$slot}_{$scope}";
        }

        return new self(
            scope: $scope,
            baseTs: $baseTs,
            journalRoot: sys_get_temp_dir() . '/hilos-visit-fixture-' . $scope,
            nodeA: "visit-fx-a-{$scope}",
            nodeB: "visit-fx-b-{$scope}",
            nodeAFileName: '000000000001-' . RandomHelper::secureHex(self::SCOPE_BYTES) . '.jsonl',
            nodeBFileName: '000000000001-' . RandomHelper::secureHex(self::SCOPE_BYTES) . '.jsonl',
            runKeyA: RandomHelper::secureHex(self::SESSION_KEY_BYTES),
            runKeyB: RandomHelper::secureHex(self::SESSION_KEY_BYTES),
            userAgent: "HilosVisitFixture/{$scope}",
            acceptLanguage: "en-US,fx-{$scope};q=0.5",
            clientIp: self::DEFAULT_CLIENT_IP,
            includeTabReconnects: $includeTabReconnects,
            includeAccountTransitions: $includeAccountTransitions,
            includeTabReturns: $includeTabReturns,
            sessionToken: "fx-s1-tok-{$scope}",
            rotatedToken: "fx-s1-rot-{$scope}",
            transitionsSessionToken: "fx-s2-tok-{$scope}",
            userAName: "Fixture User A {$scope}",
            adminBName: "Fixture Admin B {$scope}",
            userAId: $userBaseId,
            adminBId: $userBaseId + 1,
            appSessionAId: $appSessionBaseId,
            appSessionBId: $appSessionBaseId + 1,
            reconnectPageName: "fx_tabs_page_{$scope}",
            transitionsPageName: "fx_auth_page_{$scope}",
            tabAcceptKeys: $tabAcceptKeys,
            entryKeys: $entryKeys,
            pageKeys: $pageKeys,
            pageOpeningKeys: $pageOpeningKeys,
            actionKeys: $actionKeys,
            actionNames: $actionNames,
        );
    }

    /**
     * @param int $userAId User id for logical role A
     * @param int $adminBId User id for logical administrator role B
     */
    public static function assertDistinctPositiveUsers(int $userAId, int $adminBId): void
    {
        if ($userAId <= 0 || $adminBId <= 0 || $userAId === $adminBId) {
            throw new InvalidArgumentException('Fixture roles A and B require distinct positive integer user ids');
        }
    }

    /**
     * @param ?int $coveredThroughTs Inclusive coverage moment in Unix milliseconds, or null
     */
    public static function assertValidCoveredThrough(?int $coveredThroughTs): void
    {
        if ($coveredThroughTs !== null && $coveredThroughTs < 0) {
            throw new InvalidArgumentException('coveredThroughTs must be non-negative or null');
        }
    }

    /**
     * Validates an explicit node load order, returning `[nodeA, nodeB]` when empty.
     *
     * @param array<mixed> $nodeOrder Empty for default order, or a permutation of `[nodeA, nodeB]`
     * @return list<string> Validated two-node order
     */
    public function validateNodeOrder(array $nodeOrder = []): array
    {
        if ($nodeOrder === []) {
            return [$this->nodeA, $this->nodeB];
        }
        if (!array_is_list($nodeOrder) || count($nodeOrder) !== 2) {
            throw new InvalidArgumentException('Node order must be empty or a two-item list of this fixture\'s node ids');
        }
        $first = $nodeOrder[0];
        $second = $nodeOrder[1];
        if (!is_string($first) || !is_string($second) || $first === $second) {
            throw new InvalidArgumentException('Node order must contain two distinct node id strings');
        }
        if (($first !== $this->nodeA || $second !== $this->nodeB)
            && ($first !== $this->nodeB || $second !== $this->nodeA)
        ) {
            throw new InvalidArgumentException('Node order must contain only this fixture\'s own nodeA and nodeB');
        }

        return [$first, $second];
    }

    /**
     * @param int $userAId Persisted user id for logical role A
     * @param int $adminBId Persisted user id for logical administrator role B
     * @return self Copy with role user ids replaced for journal emission and expectations
     */
    public function withResolvedUsers(int $userAId, int $adminBId): self
    {
        self::assertDistinctPositiveUsers($userAId, $adminBId);

        return new self(
            scope: $this->scope,
            baseTs: $this->baseTs,
            journalRoot: $this->journalRoot,
            nodeA: $this->nodeA,
            nodeB: $this->nodeB,
            nodeAFileName: $this->nodeAFileName,
            nodeBFileName: $this->nodeBFileName,
            runKeyA: $this->runKeyA,
            runKeyB: $this->runKeyB,
            userAgent: $this->userAgent,
            acceptLanguage: $this->acceptLanguage,
            clientIp: $this->clientIp,
            includeTabReconnects: $this->includeTabReconnects,
            includeAccountTransitions: $this->includeAccountTransitions,
            includeTabReturns: $this->includeTabReturns,
            sessionToken: $this->sessionToken,
            rotatedToken: $this->rotatedToken,
            transitionsSessionToken: $this->transitionsSessionToken,
            userAName: $this->userAName,
            adminBName: $this->adminBName,
            userAId: $userAId,
            adminBId: $adminBId,
            appSessionAId: $this->appSessionAId,
            appSessionBId: $this->appSessionBId,
            reconnectPageName: $this->reconnectPageName,
            transitionsPageName: $this->transitionsPageName,
            tabAcceptKeys: $this->tabAcceptKeys,
            entryKeys: $this->entryKeys,
            pageKeys: $this->pageKeys,
            pageOpeningKeys: $this->pageOpeningKeys,
            actionKeys: $this->actionKeys,
            actionNames: $this->actionNames,
        );
    }

    /**
     * @return list<string> Enabled example keys in plan order
     */
    public function enabledExampleKeys(): array
    {
        $examples = [];
        if ($this->includeTabReconnects) {
            $examples[] = self::EXAMPLE_TAB_RECONNECTS;
        }
        if ($this->includeAccountTransitions) {
            $examples[] = self::EXAMPLE_ACCOUNT_TRANSITIONS;
        }

        return $examples;
    }

    /**
     * @return list<string> Enabled logical browser session keys in plan order
     */
    public function enabledSessionKeys(): array
    {
        $sessions = [];
        if ($this->includeTabReconnects) {
            $sessions[] = self::SESSION_TAB_RECONNECTS;
        }
        if ($this->includeAccountTransitions) {
            $sessions[] = self::SESSION_ACCOUNT_TRANSITIONS;
        }

        return $sessions;
    }

    /**
     * @return array<string, string> Surviving browser session token by logical session key
     */
    public function canonicalSessionTokensBySessionKey(): array
    {
        $tokens = [];
        if ($this->includeTabReconnects) {
            $tokens[self::SESSION_TAB_RECONNECTS] = $this->rotatedToken;
        }
        if ($this->includeAccountTransitions) {
            $tokens[self::SESSION_ACCOUNT_TRANSITIONS] = $this->transitionsSessionToken;
        }

        return $tokens;
    }

    /**
     * @return list<string> All owned browser session tokens, including the pre-rotation token
     */
    public function allSessionTokens(): array
    {
        $tokens = [];
        if ($this->includeTabReconnects) {
            $tokens[] = $this->sessionToken;
            $tokens[] = $this->rotatedToken;
        }
        if ($this->includeAccountTransitions) {
            $tokens[] = $this->transitionsSessionToken;
        }

        return $tokens;
    }

    /**
     * @return list<string> Owned node identifiers in default order
     */
    public function nodeIds(): array
    {
        return [$this->nodeA, $this->nodeB];
    }

    /**
     * @param string $nodeId Owned node identifier
     * @return string Ready journal file name for that node
     */
    public function fileNameForNode(string $nodeId): string
    {
        return match ($nodeId) {
            $this->nodeA => $this->nodeAFileName,
            $this->nodeB => $this->nodeBFileName,
            default => throw new InvalidArgumentException("Unknown fixture node id: {$nodeId}"),
        };
    }

    /**
     * @param string $nodeId Owned node identifier
     * @return string Node journal directory path under {@see self::$journalRoot}
     */
    public function nodeJournalDirectoryPath(string $nodeId): string
    {
        $this->fileNameForNode($nodeId);

        return $this->journalRoot . '/' . $nodeId;
    }

    /**
     * @param string $nodeId Owned node identifier
     * @return string Ready journal file path under {@see self::$journalRoot}
     */
    public function nodeJournalFilePath(string $nodeId): string
    {
        return $this->nodeJournalDirectoryPath($nodeId) . '/' . $this->fileNameForNode($nodeId);
    }

    /**
     * @return array<string, string> Master launch key by node id
     */
    public function runKeysByNode(): array
    {
        return [
            $this->nodeA => $this->runKeyA,
            $this->nodeB => $this->runKeyB,
        ];
    }

    /**
     * @return array<string, int> User id by logical role constant
     */
    public function userIdsByRole(): array
    {
        return [
            self::ROLE_USER_A => $this->userAId,
            self::ROLE_ADMIN_B => $this->adminBId,
        ];
    }

    /**
     * @param string $role Logical role constant
     * @return string Scoped display name for the user of that role
     */
    public function roleUserName(string $role): string
    {
        return match ($role) {
            self::ROLE_USER_A => $this->userAName,
            self::ROLE_ADMIN_B => $this->adminBName,
            default => throw new InvalidArgumentException("Unknown fixture role: {$role}"),
        };
    }

    /**
     * @param string $role Logical role constant
     * @return bool Whether the role carries administrator privileges
     */
    public function isRoleAdmin(string $role): bool
    {
        return match ($role) {
            self::ROLE_USER_A => false,
            self::ROLE_ADMIN_B => true,
            default => throw new InvalidArgumentException("Unknown fixture role: {$role}"),
        };
    }

    /**
     * @return list<string> Owned WebSocket accept keys across enabled examples
     */
    public function ownedAcceptKeys(): array
    {
        return $this->pickBySlots($this->tabAcceptKeys, $this->enabledTabSlots());
    }

    /**
     * @return list<string> Owned 32-hex arrival entry keys across enabled examples
     */
    public function ownedEntryKeys(): array
    {
        return $this->pickBySlots($this->entryKeys, $this->enabledTabSlots());
    }

    /**
     * @return list<string> Owned 32-hex page session keys across enabled examples
     */
    public function ownedPageKeys(): array
    {
        return $this->pickBySlots($this->pageKeys, $this->enabledTabSlots());
    }

    /**
     * @return list<string> Owned 32-hex page opening keys across enabled examples
     */
    public function ownedPageOpeningKeys(): array
    {
        return $this->pickBySlots($this->pageOpeningKeys, $this->enabledTabSlots());
    }

    /**
     * @return list<string> Owned 32-hex action attempt keys across enabled examples
     */
    public function ownedActionKeys(): array
    {
        return $this->pickBySlots($this->actionKeys, $this->enabledActionSlots());
    }

    /**
     * @return list<int> Owned application session ids used in enabled examples
     */
    public function ownedApplicationSessionIds(): array
    {
        return $this->includeAccountTransitions ? [$this->appSessionAId, $this->appSessionBId] : [];
    }

    /**
     * @return list<string> Owned page dictionary names across enabled examples
     */
    public function ownedPageNames(): array
    {
        $names = [];
        if ($this->includeTabReconnects) {
            $names[] = $this->reconnectPageName;
        }
        if ($this->includeAccountTransitions) {
            $names[] = $this->transitionsPageName;
        }

        return $names;
    }

    /**
     * @return list<string> Owned action dictionary names across enabled examples
     */
    public function ownedActionNames(): array
    {
        return $this->pickBySlots($this->actionNames, $this->enabledActionSlots());
    }

    /**
     * @return list<array<string, string>> Owned page route parameter dictionaries across enabled examples
     */
    public function ownedPageParams(): array
    {
        $params = [];
        foreach ($this->enabledTabSlots() as $slot) {
            $params[] = $this->pageParams($slot, 'open');
            if ($slot === self::TAB_TRANSITIONS_A) {
                $params[] = $this->pageParams($slot, 'changed');
            }
        }

        return $params;
    }

    /**
     * @return list<array<string, string>> Owned action payload dictionaries across enabled examples
     */
    public function ownedPayloads(): array
    {
        $payloads = [];
        foreach ($this->enabledActionSlots() as $slot) {
            $payloads[] = $this->actionPayload($slot);
        }

        return $payloads;
    }

    /**
     * @return int Final disconnect timestamp of Example 1 whose end depends on coverage
     */
    public function tabReconnectsFinalCloseTs(): int
    {
        if (!$this->includeTabReconnects) {
            throw new InvalidArgumentException('Tab reconnects example is not enabled in this plan');
        }

        return $this->at($this->includeTabReturns ? self::OFFSET_RETURN_60001_CLOSE : self::OFFSET_TAB_OVERLAP_B_CLOSE);
    }

    /**
     * @return int Disconnect timestamp that closes the first visit of Example 1
     */
    public function tabReconnectsFirstVisitCloseTs(): int
    {
        if (!$this->includeTabReconnects) {
            throw new InvalidArgumentException('Tab reconnects example is not enabled in this plan');
        }

        return $this->at($this->includeTabReturns ? self::OFFSET_RETURN_60000_CLOSE : self::OFFSET_TAB_OVERLAP_B_CLOSE);
    }

    /**
     * @return int Final disconnect timestamp of Example 2
     */
    public function accountTransitionsFinalCloseTs(): int
    {
        if (!$this->includeAccountTransitions) {
            throw new InvalidArgumentException('Account transitions example is not enabled in this plan');
        }

        return $this->at(self::OFFSET_TRANSITIONS_B_CLOSE);
    }

    /**
     * @param string $nodeId Owned node identifier
     * @return list<array<string, mixed>> Body records for that node's journal file in causal order
     */
    public function journalRecordsForNode(string $nodeId): array
    {
        return match ($nodeId) {
            $this->nodeA => $this->buildNodeARecords(),
            $this->nodeB => $this->buildNodeBRecords(),
            default => throw new InvalidArgumentException("Unknown fixture node id: {$nodeId}"),
        };
    }

    /**
     * @param string $nodeId Owned node identifier
     * @return int Expected `AnalyticsJournalLoadOutcome::$recordCount` for that node's file
     */
    public function expectedLoadedRecordCount(string $nodeId): int
    {
        return count($this->journalRecordsForNode($nodeId));
    }

    /**
     * @param string $nodeId Owned node identifier
     * @return list<string> Complete `.jsonl` lines including `journal` header and `journal_end` footer
     */
    public function encodedJournalLinesForNode(string $nodeId): array
    {
        $records = $this->journalRecordsForNode($nodeId);
        $lines = [self::encodeRecordOrFail(AnalyticsJournalRecord::journal($nodeId, $this->baseTs))];
        $eventCount = 0;
        $lastTs = $this->baseTs;
        foreach ($records as $record) {
            $lines[] = self::encodeRecordOrFail($record);
            $type = $record[AnalyticsJournalRecord::KEY_TYPE] ?? null;
            if (is_string($type) && AnalyticsJournalRecord::isEvent($type)) {
                ++$eventCount;
            }
            $ts = $record[AnalyticsJournalRecord::KEY_TS] ?? null;
            if (is_int($ts) && $ts > $lastTs) {
                $lastTs = $ts;
            }
        }
        $lines[] = self::encodeRecordOrFail(
            AnalyticsJournalRecord::journalEnd($eventCount, $lastTs + self::OFFSET_JOURNAL_CLOSE_MARGIN),
        );

        return $lines;
    }

    /**
     * @param array<mixed> $nodeOrder Empty for default `[nodeA, nodeB]`, or a validated permutation
     * @return array<string, array{fileName: string, path: string, recordCount: int, lines: list<string>}> Ready file specs in load order
     */
    public function journalFiles(array $nodeOrder = []): array
    {
        $files = [];
        foreach ($this->validateNodeOrder($nodeOrder) as $nodeId) {
            $files[$nodeId] = [
                'fileName' => $this->fileNameForNode($nodeId),
                'path' => $this->nodeJournalFilePath($nodeId),
                'recordCount' => $this->expectedLoadedRecordCount($nodeId),
                'lines' => $this->encodedJournalLinesForNode($nodeId),
            ];
        }

        return $files;
    }

    /**
     * Reconstructs per-session connection evidence and visit facts from the node journal records in load order.
     *
     * Verifies local per-file causal prerequisites (connection openings before attachments/pages/actions/closes,
     * page openings before updates/closes) and models token rotation in both `[nodeA, nodeB]` (rename) and
     * `[nodeB, nodeA]` (merge of two already-known browser sessions).
     *
     * @param array<mixed> $nodeOrder Empty for `[nodeA, nodeB]`, or a validated permutation
     * @return array<string, array{
     *     browserSessionId: int,
     *     mergedSessionCount: int,
     *     connections: list<AnalyticsWsConnectionEvidence>,
     *     facts: list<AnalyticsVisitFact>
     * }> Reconstructed calculator inputs keyed by logical session key
     */
    public function extractSessionEvidence(array $nodeOrder = []): array
    {
        $orderedNodes = $this->validateNodeOrder($nodeOrder);
        $nextSessionId = 1;
        $nextConnectionId = 1;
        $sessionsByToken = [];
        $aliases = [];
        $mergedCountByTargetId = [];
        $connectionsByAcceptKey = [];
        $pagesByKey = [];
        $viewsList = [];
        $attemptsByKey = [];
        $actorsByKey = [];
        $boundariesList = [];

        $resolveToken = static function (string $token) use (&$aliases): string {
            $seen = [];
            $current = $token;
            while (isset($aliases[$current]) && !isset($seen[$current])) {
                $seen[$current] = true;
                $current = $aliases[$current];
            }

            return $current;
        };

        $ensureSession = static function (string $token) use (&$sessionsByToken, &$nextSessionId, $resolveToken): int {
            $resolved = $resolveToken($token);
            if (!isset($sessionsByToken[$resolved])) {
                $sessionsByToken[$resolved] = $nextSessionId++;
            }
            $sessionsByToken[$token] = $sessionsByToken[$resolved];

            return $sessionsByToken[$resolved];
        };

        foreach ($orderedNodes as $nodeId) {
            $localConnections = [];
            $localPages = [];
            foreach ($this->journalRecordsForNode($nodeId) as $record) {
                $type = (string)$record[AnalyticsJournalRecord::KEY_TYPE];
                switch ($type) {
                    case AnalyticsJournalRecord::TYPE_WS_CONNECTION_OPEN:
                        $acceptKey = (string)$record[AnalyticsJournalRecord::KEY_ACCEPT_KEY];
                        $ts = (int)$record[AnalyticsJournalRecord::KEY_TS];
                        $localConnections[$acceptKey] = true;
                        $connectionsByAcceptKey[$acceptKey] = [
                            'connectionId' => $nextConnectionId++,
                            'sessionId' => null,
                            'openedTs' => $ts,
                            'lastPresentTs' => $ts,
                            'closedTs' => null,
                        ];
                        break;

                    case AnalyticsJournalRecord::TYPE_WS_CONNECTION_ATTACH:
                        $acceptKey = (string)$record[AnalyticsJournalRecord::KEY_ACCEPT_KEY];
                        if (!isset($localConnections[$acceptKey])) {
                            throw new InvalidArgumentException("Attachment preceded opening on {$nodeId} for {$acceptKey}");
                        }
                        $connectionsByAcceptKey[$acceptKey]['sessionId'] = $ensureSession(
                            (string)$record[AnalyticsJournalRecord::KEY_SESSION_TOKEN],
                        );
                        break;

                    case AnalyticsJournalRecord::TYPE_BROWSER_ENTRY:
                        $acceptKey = (string)$record[AnalyticsJournalRecord::KEY_ACCEPT_KEY];
                        if (!isset($localConnections[$acceptKey])) {
                            throw new InvalidArgumentException("Browser entry preceded opening on {$nodeId} for {$acceptKey}");
                        }
                        $ts = (int)$record[AnalyticsJournalRecord::KEY_TS];
                        $connectionsByAcceptKey[$acceptKey]['lastPresentTs'] = max(
                            $connectionsByAcceptKey[$acceptKey]['lastPresentTs'],
                            $ts,
                        );
                        break;

                    case AnalyticsJournalRecord::TYPE_BROWSER_SESSION_RENAME:
                        $oldToken = (string)$record[AnalyticsJournalRecord::KEY_OLD_TOKEN];
                        $newToken = (string)$record[AnalyticsJournalRecord::KEY_NEW_TOKEN];
                        $aliases[$oldToken] = $newToken;
                        $resolvedNew = $resolveToken($newToken);
                        $oldId = $sessionsByToken[$oldToken] ?? null;
                        $newId = $sessionsByToken[$resolvedNew] ?? null;
                        if ($oldId !== null && $newId === null) {
                            $sessionsByToken[$resolvedNew] = $oldId;
                        } elseif ($oldId !== null && $newId !== $oldId) {
                            $mergedCountByTargetId[$newId] = ($mergedCountByTargetId[$newId] ?? 0) + 1;
                            foreach ($connectionsByAcceptKey as &$connection) {
                                if ($connection['sessionId'] === $oldId) {
                                    $connection['sessionId'] = $newId;
                                }
                            }
                            unset($connection);
                            foreach ($boundariesList as &$boundary) {
                                if ($boundary['sessionId'] === $oldId) {
                                    $boundary['sessionId'] = $newId;
                                }
                            }
                            unset($boundary);
                            foreach ($sessionsByToken as $mappedToken => $mappedId) {
                                if ($mappedId === $oldId) {
                                    $sessionsByToken[$mappedToken] = $newId;
                                }
                            }
                        }
                        break;

                    case AnalyticsJournalRecord::TYPE_PAGE_SESSION_OPEN:
                        $acceptKey = (string)$record[AnalyticsJournalRecord::KEY_ACCEPT_KEY];
                        $pageKey = (string)$record[AnalyticsJournalRecord::KEY_KEY];
                        $pageName = (string)$record[AnalyticsJournalRecord::KEY_PAGE];
                        $ts = (int)$record[AnalyticsJournalRecord::KEY_TS];
                        if (!isset($localConnections[$acceptKey])) {
                            throw new InvalidArgumentException("Page opening preceded connection opening on {$nodeId}");
                        }
                        $localPages[$pageKey] = true;
                        $pagesByKey[$pageKey] = [
                            'acceptKey' => $acceptKey,
                            'pageName' => $pageName,
                        ];
                        $connectionsByAcceptKey[$acceptKey]['lastPresentTs'] = max(
                            $connectionsByAcceptKey[$acceptKey]['lastPresentTs'],
                            $ts,
                        );
                        $viewsList[] = [
                            'acceptKey' => $acceptKey,
                            'ts' => $ts,
                            'kind' => AnalyticsVisitEventKind::PageOpen,
                            'pageKey' => $pageKey,
                            'viewNo' => (int)$record[AnalyticsJournalRecord::KEY_VIEW_NO],
                            'pageOpeningKey' => (string)$record[AnalyticsJournalRecord::KEY_PAGE_OPENING_KEY],
                            'pageName' => $pageName,
                        ];
                        break;

                    case AnalyticsJournalRecord::TYPE_PAGE_SESSION_UPDATE:
                        $pageKey = (string)$record[AnalyticsJournalRecord::KEY_KEY];
                        $ts = (int)$record[AnalyticsJournalRecord::KEY_TS];
                        if (!isset($localPages[$pageKey])) {
                            throw new InvalidArgumentException("Page update preceded page opening on {$nodeId}");
                        }
                        $acceptKey = $pagesByKey[$pageKey]['acceptKey'];
                        $connectionsByAcceptKey[$acceptKey]['lastPresentTs'] = max(
                            $connectionsByAcceptKey[$acceptKey]['lastPresentTs'],
                            $ts,
                        );
                        $viewKind = AnalyticsPageViewKind::from((string)$record[AnalyticsJournalRecord::KEY_PAGE_VIEW_KIND]);
                        if ($viewKind !== AnalyticsPageViewKind::Repeat) {
                            $viewsList[] = [
                                'acceptKey' => $acceptKey,
                                'ts' => $ts,
                                'kind' => AnalyticsVisitEventKind::PageUpdate,
                                'pageKey' => $pageKey,
                                'viewNo' => (int)$record[AnalyticsJournalRecord::KEY_VIEW_NO],
                                'pageOpeningKey' => (string)$record[AnalyticsJournalRecord::KEY_PAGE_OPENING_KEY],
                                'pageName' => $pagesByKey[$pageKey]['pageName'],
                            ];
                        }
                        break;

                    case AnalyticsJournalRecord::TYPE_PAGE_SESSION_CLOSE:
                        $pageKey = (string)$record[AnalyticsJournalRecord::KEY_KEY];
                        if (!isset($localPages[$pageKey])) {
                            throw new InvalidArgumentException("Page close preceded page opening on {$nodeId}");
                        }
                        break;

                    case AnalyticsJournalRecord::TYPE_USER_ACTION:
                        $acceptKey = (string)$record[AnalyticsJournalRecord::KEY_ACCEPT_KEY];
                        if (!isset($localConnections[$acceptKey])) {
                            throw new InvalidArgumentException("Action attempt preceded connection opening on {$nodeId}");
                        }
                        $actionKey = (string)$record[AnalyticsJournalRecord::KEY_KEY];
                        $pageKey = $record[AnalyticsJournalRecord::KEY_PAGE_KEY];
                        if (is_string($pageKey) && !isset($localPages[$pageKey])) {
                            throw new InvalidArgumentException("Action page reference preceded page opening on {$nodeId}");
                        }
                        $ts = (int)$record[AnalyticsJournalRecord::KEY_TS];
                        $connectionsByAcceptKey[$acceptKey]['lastPresentTs'] = max(
                            $connectionsByAcceptKey[$acceptKey]['lastPresentTs'],
                            $ts,
                        );
                        $attemptsByKey[$actionKey] = [
                            'acceptKey' => $acceptKey,
                            'ts' => $ts,
                            'actionKey' => $actionKey,
                            'actionName' => (string)$record[AnalyticsJournalRecord::KEY_ACTION],
                            'pageKey' => is_string($pageKey) ? $pageKey : null,
                        ];
                        break;

                    case AnalyticsJournalRecord::TYPE_ACTION_ACTOR:
                        $actionKey = (string)$record[AnalyticsJournalRecord::KEY_ACTION_KEY];
                        $actorsByKey[$actionKey] = AnalyticsVisitParticipant::tryCreate(
                            AnalyticsActionActorKind::from((string)$record[AnalyticsJournalRecord::KEY_ACTOR_KIND]),
                            $record[AnalyticsJournalRecord::KEY_USER_ID],
                            $record[AnalyticsJournalRecord::KEY_SUBJECT_USER_ID],
                        );
                        break;

                    case AnalyticsJournalRecord::TYPE_PERSON_EVENT:
                        $token = (string)$record[AnalyticsJournalRecord::KEY_SESSION_TOKEN];
                        $boundariesList[] = [
                            'sessionId' => $ensureSession($token),
                            'ts' => (int)$record[AnalyticsJournalRecord::KEY_TS],
                            'kind' => AnalyticsVisitEventKind::from((string)$record[AnalyticsJournalRecord::KEY_EVENT_KIND]),
                            'appSessionId' => $record[AnalyticsJournalRecord::KEY_SESSION_ID],
                            'userId' => (int)$record[AnalyticsJournalRecord::KEY_USER_ID],
                            'subjectUserId' => $record[AnalyticsJournalRecord::KEY_SUBJECT_USER_ID],
                        ];
                        break;

                    case AnalyticsJournalRecord::TYPE_WS_CONNECTION_CLOSE:
                        $acceptKey = (string)$record[AnalyticsJournalRecord::KEY_ACCEPT_KEY];
                        if (!isset($localConnections[$acceptKey])) {
                            throw new InvalidArgumentException("Connection close preceded opening on {$nodeId}");
                        }
                        $connectionsByAcceptKey[$acceptKey]['closedTs'] = (int)$record[AnalyticsJournalRecord::KEY_TS];
                        break;
                }
            }
        }

        $evidenceBySession = [];
        foreach ($this->canonicalSessionTokensBySessionKey() as $sessionKey => $canonicalToken) {
            $resolved = $resolveToken($canonicalToken);
            $browserSessionId = $sessionsByToken[$resolved];
            $connections = [];
            foreach ($connectionsByAcceptKey as $connection) {
                if ($connection['sessionId'] !== $browserSessionId) {
                    continue;
                }
                $connections[] = new AnalyticsWsConnectionEvidence(
                    $connection['connectionId'],
                    $connection['openedTs'],
                    $connection['lastPresentTs'],
                    $connection['closedTs'],
                    null,
                    AnalyticsWsConnectionState::Closed,
                    false,
                );
            }

            $facts = [];
            foreach ($viewsList as $view) {
                $connection = $connectionsByAcceptKey[$view['acceptKey']];
                if ($connection['sessionId'] !== $browserSessionId) {
                    continue;
                }
                $facts[] = AnalyticsVisitFact::view(
                    $browserSessionId,
                    $view['ts'],
                    $view['kind'],
                    $view['pageKey'],
                    $view['viewNo'],
                    $view['pageOpeningKey'],
                    $view['pageName'],
                    true,
                );
            }
            foreach ($attemptsByKey as $actionKey => $attempt) {
                $connection = $connectionsByAcceptKey[$attempt['acceptKey']];
                if ($connection['sessionId'] !== $browserSessionId) {
                    continue;
                }
                $pageKey = $attempt['pageKey'];
                $matchedPage = $pageKey !== null
                    && isset($pagesByKey[$pageKey])
                    && $pagesByKey[$pageKey]['acceptKey'] === $attempt['acceptKey'];
                $facts[] = AnalyticsVisitFact::action(
                    $browserSessionId,
                    $attempt['ts'],
                    $actionKey,
                    $attempt['actionName'],
                    $pageKey,
                    $matchedPage ? $pagesByKey[$pageKey]['pageName'] : null,
                    $actorsByKey[$actionKey] ?? null,
                    false,
                    $matchedPage,
                    true,
                );
            }
            foreach ($boundariesList as $boundary) {
                if ($boundary['sessionId'] !== $browserSessionId) {
                    continue;
                }
                $facts[] = AnalyticsVisitFact::boundary(
                    $browserSessionId,
                    $boundary['ts'],
                    $boundary['kind'],
                    $boundary['appSessionId'],
                    $boundary['userId'],
                    $boundary['subjectUserId'],
                );
            }

            $evidenceBySession[$sessionKey] = [
                'browserSessionId' => $browserSessionId,
                'mergedSessionCount' => $mergedCountByTargetId[$browserSessionId] ?? 0,
                'connections' => $connections,
                'facts' => $facts,
            ];
        }

        return $evidenceBySession;
    }

    /**
     * Builds the independent expected visits and events for the active examples at `$coveredThroughTs`.
     *
     * @param ?int $coveredThroughTs Inclusive settled coverage moment in Unix milliseconds, or null
     * @return list<AnalyticsVisitFixtureExpectedVisit> Expected visits in plan order
     */
    public function expectedVisits(?int $coveredThroughTs = null): array
    {
        self::assertValidCoveredThrough($coveredThroughTs);

        $visits = [];
        if ($this->includeTabReconnects) {
            array_push($visits, ...$this->buildTabReconnectExpectedVisits($coveredThroughTs));
        }
        if ($this->includeAccountTransitions) {
            array_push($visits, ...$this->buildAccountTransitionExpectedVisits($coveredThroughTs));
        }

        return $visits;
    }

    private static function assertValidBaseTimestamp(int $baseTs): void
    {
        if ($baseTs < 0 || $baseTs > PHP_INT_MAX - self::MAX_REQUIRED_HEADROOM_MS) {
            throw new InvalidArgumentException('baseTs must be non-negative and leave room for fixture offsets without overflow');
        }
    }

    private static function assertExampleSelection(
        bool $includeTabReconnects,
        bool $includeAccountTransitions,
        bool $includeTabReturns,
    ): void {
        if (!$includeTabReconnects && !$includeAccountTransitions) {
            throw new InvalidArgumentException('At least one analytics visit fixture example must be enabled');
        }
        if (!$includeTabReconnects && !$includeTabReturns) {
            throw new InvalidArgumentException('includeTabReturns cannot be disabled when Example 1 is disabled');
        }
    }

    private static function drawPositiveId(): int
    {
        $unpacked = unpack('Nvalue', RandomHelper::secureBytes(4));
        $raw = is_array($unpacked) && isset($unpacked['value']) ? (int)$unpacked['value'] : 0;

        return ($raw & self::SYNTHETIC_ID_MASK) + self::SYNTHETIC_ID_FLOOR;
    }

    private static function assertLoaderName(string $value, string $label, int $maxChars = self::LOADER_NAME_MAX_CHARS): void
    {
        if ($value === '' || mb_strlen($value) > $maxChars || str_contains($value, "\0")) {
            throw new InvalidArgumentException("Invalid {$label}: must be 1..{$maxChars} characters without NUL bytes");
        }
    }

    private static function assertNodeIdentifier(string $nodeId, string $label): void
    {
        self::assertLoaderName($nodeId, $label, self::NODE_ID_MAX_CHARS);
        if (str_contains($nodeId, '/') || str_contains($nodeId, '\\') || $nodeId === '.' || $nodeId === '..') {
            throw new InvalidArgumentException("Invalid {$label}: node id must not contain path separators");
        }
    }

    private static function assertSessionKeyHex(string $key, string $label): void
    {
        if (preg_match(AnalyticsJournalRecord::SESSION_KEY_PATTERN, $key) !== 1 || !AnalyticsBrowserEntry::isValidEntryKey($key)) {
            throw new InvalidArgumentException("Invalid {$label}: must be 32 lowercase hexadecimal characters");
        }
    }

    /**
     * @param array<string, string> $map Keyed string values
     * @param list<string> $requiredKeys Expected keys
     * @param string $label Diagnostic label
     * @param bool $isHexKey Whether values must satisfy the 32-hex session key format
     */
    private static function assertUniqueKeyMap(array $map, array $requiredKeys, string $label, bool $isHexKey): void
    {
        $seen = [];
        foreach ($requiredKeys as $slot) {
            if (!isset($map[$slot]) || !is_string($map[$slot])) {
                throw new InvalidArgumentException("Missing {$label} entry for slot {$slot}");
            }
            $value = $map[$slot];
            if ($isHexKey) {
                self::assertSessionKeyHex($value, "{$label}[{$slot}]");
            } else {
                self::assertLoaderName($value, "{$label}[{$slot}]");
            }
            if (isset($seen[$value])) {
                throw new InvalidArgumentException("Duplicate {$label} value across slots");
            }
            $seen[$value] = true;
        }
    }

    /**
     * @param array<string, mixed> $record Journal record array
     * @return string Encoded single-line JSON record within the journal byte ceiling
     */
    private static function encodeRecordOrFail(array $record): string
    {
        $encoded = AnalyticsJournalRecord::encodeEvent($record);
        if ($encoded->line === null || $encoded->payloadDropped) {
            throw new InvalidArgumentException('Fixture journal record exceeded AnalyticsJournalRecord::MAX_LINE_BYTES');
        }

        return $encoded->line;
    }

    private function validateSelf(): void
    {
        if (preg_match(self::SCOPE_PATTERN, $this->scope) !== 1) {
            throw new InvalidArgumentException('Fixture scope must be 16 lowercase hexadecimal characters');
        }
        self::assertValidBaseTimestamp($this->baseTs);
        self::assertExampleSelection($this->includeTabReconnects, $this->includeAccountTransitions, $this->includeTabReturns);

        $expectedRoot = sys_get_temp_dir() . '/hilos-visit-fixture-' . $this->scope;
        if ($this->journalRoot !== $expectedRoot) {
            throw new InvalidArgumentException('Fixture journalRoot must match sys_get_temp_dir()/hilos-visit-fixture-<scope>');
        }

        self::assertNodeIdentifier($this->nodeA, 'nodeA');
        self::assertNodeIdentifier($this->nodeB, 'nodeB');
        if ($this->nodeA === $this->nodeB) {
            throw new InvalidArgumentException('Fixture nodeA and nodeB must be distinct');
        }

        if (!AnalyticsJournalDirectory::isReadyName($this->nodeAFileName)
            || !AnalyticsJournalDirectory::isReadyName($this->nodeBFileName)
            || $this->nodeAFileName === $this->nodeBFileName
        ) {
            throw new InvalidArgumentException('Fixture nodeAFileName and nodeBFileName must be distinct ready .jsonl names');
        }

        self::assertSessionKeyHex($this->runKeyA, 'runKeyA');
        self::assertSessionKeyHex($this->runKeyB, 'runKeyB');
        if ($this->runKeyA === $this->runKeyB) {
            throw new InvalidArgumentException('Fixture runKeyA and runKeyB must be distinct');
        }

        if ($this->userAgent === '' || $this->acceptLanguage === '' || filter_var($this->clientIp, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('Fixture userAgent, acceptLanguage and clientIp must be valid non-empty values');
        }

        self::assertLoaderName($this->sessionToken, 'sessionToken');
        self::assertLoaderName($this->rotatedToken, 'rotatedToken');
        self::assertLoaderName($this->transitionsSessionToken, 'transitionsSessionToken');
        if (count(array_unique([$this->sessionToken, $this->rotatedToken, $this->transitionsSessionToken])) !== 3) {
            throw new InvalidArgumentException('Fixture session tokens must be pairwise distinct');
        }

        self::assertLoaderName($this->userAName, 'userAName');
        self::assertLoaderName($this->adminBName, 'adminBName');
        if ($this->userAName === $this->adminBName) {
            throw new InvalidArgumentException('Fixture role user names must be distinct');
        }
        self::assertDistinctPositiveUsers($this->userAId, $this->adminBId);

        if ($this->appSessionAId <= 0 || $this->appSessionBId <= 0 || $this->appSessionAId === $this->appSessionBId) {
            throw new InvalidArgumentException('Fixture application session ids must be distinct positive integers');
        }

        self::assertLoaderName($this->reconnectPageName, 'reconnectPageName');
        self::assertLoaderName($this->transitionsPageName, 'transitionsPageName');
        if ($this->reconnectPageName === $this->transitionsPageName) {
            throw new InvalidArgumentException('Fixture page names must be distinct across examples');
        }

        $requiredTabSlots = [
            self::TAB_INITIAL_A,
            self::TAB_OVERLAP_B,
            self::TAB_RETURN_20000,
            self::TAB_RETURN_59999,
            self::TAB_RETURN_60000,
            self::TAB_RETURN_60001,
            self::TAB_TRANSITIONS_A,
            self::TAB_TRANSITIONS_B,
        ];
        self::assertUniqueKeyMap($this->tabAcceptKeys, $requiredTabSlots, 'tabAcceptKeys', false);
        self::assertUniqueKeyMap($this->entryKeys, $requiredTabSlots, 'entryKeys', true);
        self::assertUniqueKeyMap($this->pageKeys, $requiredTabSlots, 'pageKeys', true);
        self::assertUniqueKeyMap($this->pageOpeningKeys, $requiredTabSlots, 'pageOpeningKeys', true);

        $requiredActionSlots = [
            self::ACTION_TAB_INITIAL_A,
            self::ACTION_TAB_OVERLAP_B,
            self::ACTION_RETURN_20000,
            self::ACTION_RETURN_59999,
            self::ACTION_RETURN_60000,
            self::ACTION_RETURN_60001,
            self::ACTION_GUEST_BARE,
            self::ACTION_SIGN_IN_A_ATTEMPT,
            self::ACTION_AFTER_SIGN_IN_A,
            self::ACTION_SIGN_OUT_A_ATTEMPT,
            self::ACTION_AFTER_SIGN_OUT_A,
            self::ACTION_SIGN_IN_B_ATTEMPT,
            self::ACTION_AFTER_SIGN_IN_B,
            self::ACTION_BEFORE_TAKEOVER_START,
            self::ACTION_AFTER_TAKEOVER_START,
            self::ACTION_BEFORE_TAKEOVER_STOP,
            self::ACTION_AFTER_TAKEOVER_STOP,
        ];
        self::assertUniqueKeyMap($this->actionKeys, $requiredActionSlots, 'actionKeys', true);
        self::assertUniqueKeyMap($this->actionNames, $requiredActionSlots, 'actionNames', false);

        $this->encodedJournalLinesForNode($this->nodeA);
        $this->encodedJournalLinesForNode($this->nodeB);
    }

    private function at(int $offsetMs): int
    {
        if ($offsetMs < 0 || $this->baseTs > PHP_INT_MAX - $offsetMs) {
            throw new InvalidArgumentException('Timestamp offset overflowed integer bounds');
        }

        return $this->baseTs + $offsetMs;
    }

    /**
     * @return list<string> Active tab slot names for enabled examples
     */
    private function enabledTabSlots(): array
    {
        $slots = [];
        if ($this->includeTabReconnects) {
            $slots[] = self::TAB_INITIAL_A;
            $slots[] = self::TAB_OVERLAP_B;
            if ($this->includeTabReturns) {
                $slots[] = self::TAB_RETURN_20000;
                $slots[] = self::TAB_RETURN_59999;
                $slots[] = self::TAB_RETURN_60000;
                $slots[] = self::TAB_RETURN_60001;
            }
        }
        if ($this->includeAccountTransitions) {
            $slots[] = self::TAB_TRANSITIONS_A;
            $slots[] = self::TAB_TRANSITIONS_B;
        }

        return $slots;
    }

    /**
     * @return list<string> Active action slot names for enabled examples
     */
    private function enabledActionSlots(): array
    {
        $slots = [];
        if ($this->includeTabReconnects) {
            $slots[] = self::ACTION_TAB_INITIAL_A;
            $slots[] = self::ACTION_TAB_OVERLAP_B;
            if ($this->includeTabReturns) {
                $slots[] = self::ACTION_RETURN_20000;
                $slots[] = self::ACTION_RETURN_59999;
                $slots[] = self::ACTION_RETURN_60000;
                $slots[] = self::ACTION_RETURN_60001;
            }
        }
        if ($this->includeAccountTransitions) {
            array_push(
                $slots,
                self::ACTION_GUEST_BARE,
                self::ACTION_SIGN_IN_A_ATTEMPT,
                self::ACTION_AFTER_SIGN_IN_A,
                self::ACTION_SIGN_OUT_A_ATTEMPT,
                self::ACTION_AFTER_SIGN_OUT_A,
                self::ACTION_SIGN_IN_B_ATTEMPT,
                self::ACTION_AFTER_SIGN_IN_B,
                self::ACTION_BEFORE_TAKEOVER_START,
                self::ACTION_AFTER_TAKEOVER_START,
                self::ACTION_BEFORE_TAKEOVER_STOP,
                self::ACTION_AFTER_TAKEOVER_STOP,
            );
        }

        return $slots;
    }

    /**
     * @param array<string, string> $source Map indexed by slot constant
     * @param list<string> $slots Selected slot constants
     * @return list<string> Values in slot order
     */
    private function pickBySlots(array $source, array $slots): array
    {
        $values = [];
        foreach ($slots as $slot) {
            $values[] = $source[$slot];
        }

        return $values;
    }

    /**
     * @return array<string, string> Scoped page route parameters for a tab view
     */
    private function pageParams(string $tabSlot, string $state): array
    {
        return [
            'scope' => $this->scope,
            'tab' => $tabSlot,
            'state' => $state,
        ];
    }

    /**
     * @return array<string, string> Scoped action payload for an attempt
     */
    private function actionPayload(string $actionSlot): array
    {
        return [
            'scope' => $this->scope,
            'attempt' => $actionSlot,
        ];
    }

    /**
     * @return list<array<string, mixed>> Journal records emitted on node A
     */
    private function buildNodeARecords(): array
    {
        $records = [];
        if ($this->includeTabReconnects) {
            array_push(
                $records,
                ...$this->singleActionTabRecords(
                    tabSlot: self::TAB_INITIAL_A,
                    actionSlot: self::ACTION_TAB_INITIAL_A,
                    sessionToken: $this->sessionToken,
                    runKey: $this->runKeyA,
                    pageName: $this->reconnectPageName,
                    openOffset: self::OFFSET_TAB_INITIAL_A_OPEN,
                    entryOffset: self::OFFSET_TAB_INITIAL_A_ENTRY,
                    pageOpenOffset: self::OFFSET_TAB_INITIAL_A_PAGE_OPEN,
                    actionOffset: self::OFFSET_TAB_INITIAL_A_ACTION,
                    closeOffset: self::OFFSET_TAB_INITIAL_A_CLOSE,
                ),
            );
            $records[] = AnalyticsJournalRecord::browserSessionRename(
                $this->sessionToken,
                $this->rotatedToken,
                $this->at(self::OFFSET_SESSION_RENAME),
            );

            if ($this->includeTabReturns) {
                array_push(
                    $records,
                    ...$this->singleActionTabRecords(
                        tabSlot: self::TAB_RETURN_59999,
                        actionSlot: self::ACTION_RETURN_59999,
                        sessionToken: $this->rotatedToken,
                        runKey: $this->runKeyA,
                        pageName: $this->reconnectPageName,
                        openOffset: self::OFFSET_RETURN_59999_OPEN,
                        entryOffset: self::OFFSET_RETURN_59999_ENTRY,
                        pageOpenOffset: self::OFFSET_RETURN_59999_PAGE_OPEN,
                        actionOffset: self::OFFSET_RETURN_59999_ACTION,
                        closeOffset: self::OFFSET_RETURN_59999_CLOSE,
                    ),
                    ...$this->singleActionTabRecords(
                        tabSlot: self::TAB_RETURN_60001,
                        actionSlot: self::ACTION_RETURN_60001,
                        sessionToken: $this->rotatedToken,
                        runKey: $this->runKeyA,
                        pageName: $this->reconnectPageName,
                        openOffset: self::OFFSET_RETURN_60001_OPEN,
                        entryOffset: self::OFFSET_RETURN_60001_ENTRY,
                        pageOpenOffset: self::OFFSET_RETURN_60001_PAGE_OPEN,
                        actionOffset: self::OFFSET_RETURN_60001_ACTION,
                        closeOffset: self::OFFSET_RETURN_60001_CLOSE,
                    ),
                );
            }
        }

        if ($this->includeAccountTransitions) {
            $tab = $this->tabAcceptKeys[self::TAB_TRANSITIONS_A];
            $pageKey = $this->pageKeys[self::TAB_TRANSITIONS_A];
            $openingKey = $this->pageOpeningKeys[self::TAB_TRANSITIONS_A];
            $records = [
                ...$records,
                ...$this->openConnectionRecords(
                    self::TAB_TRANSITIONS_A,
                    $this->transitionsSessionToken,
                    $this->runKeyA,
                    self::OFFSET_TRANSITIONS_A_OPEN,
                    self::OFFSET_TRANSITIONS_A_ENTRY,
                ),
                ...$this->attemptRecords(
                    self::ACTION_GUEST_BARE,
                    $tab,
                    null,
                    self::OFFSET_GUEST_BARE_ACTION,
                    AnalyticsActionActorKind::Guest,
                    null,
                    null,
                ),
                AnalyticsJournalRecord::pageSessionOpen(
                    $pageKey,
                    $tab,
                    $this->transitionsPageName,
                    $this->pageParams(self::TAB_TRANSITIONS_A, 'open'),
                    $this->at(self::OFFSET_TRANSITIONS_A_PAGE_OPEN),
                    new AnalyticsPageView($openingKey, AnalyticsPageViewKind::Open, 0),
                ),
                AnalyticsJournalRecord::pageSessionUpdate(
                    $pageKey,
                    $this->pageParams(self::TAB_TRANSITIONS_A, 'changed'),
                    $this->at(self::OFFSET_TRANSITIONS_A_PAGE_CHANGE),
                    new AnalyticsPageView($openingKey, AnalyticsPageViewKind::Change, 1),
                ),
                ...$this->attemptRecords(
                    self::ACTION_SIGN_IN_A_ATTEMPT,
                    $tab,
                    $pageKey,
                    self::OFFSET_SIGN_IN_A_ATTEMPT,
                    AnalyticsActionActorKind::Guest,
                    null,
                    null,
                ),
                $this->personBoundaryRecord(
                    $this->transitionsSessionToken,
                    $this->userAId,
                    null,
                    $this->appSessionAId,
                    AnalyticsPersonEvent::SIGN_IN,
                    self::OFFSET_SIGN_IN_A,
                ),
                ...$this->attemptRecords(
                    self::ACTION_AFTER_SIGN_IN_A,
                    $tab,
                    $pageKey,
                    self::OFFSET_AFTER_SIGN_IN_A,
                    AnalyticsActionActorKind::Account,
                    $this->userAId,
                    null,
                ),
                ...$this->attemptRecords(
                    self::ACTION_SIGN_OUT_A_ATTEMPT,
                    $tab,
                    $pageKey,
                    self::OFFSET_SIGN_OUT_A_ATTEMPT,
                    AnalyticsActionActorKind::Account,
                    $this->userAId,
                    null,
                ),
                $this->personBoundaryRecord(
                    $this->transitionsSessionToken,
                    $this->userAId,
                    null,
                    $this->appSessionAId,
                    AnalyticsPersonEvent::SIGN_OUT,
                    self::OFFSET_SIGN_OUT_A,
                ),
                ...$this->attemptRecords(
                    self::ACTION_AFTER_SIGN_OUT_A,
                    $tab,
                    $pageKey,
                    self::OFFSET_AFTER_SIGN_OUT_A,
                    AnalyticsActionActorKind::Guest,
                    null,
                    null,
                ),
                AnalyticsJournalRecord::pageSessionClose($pageKey, $this->at(self::OFFSET_TRANSITIONS_A_CLOSE)),
                AnalyticsJournalRecord::wsConnectionClose($tab, $this->at(self::OFFSET_TRANSITIONS_A_CLOSE)),
            ];
        }

        return $records;
    }

    /**
     * @return list<array<string, mixed>> Journal records emitted on node B
     */
    private function buildNodeBRecords(): array
    {
        $records = [];
        if ($this->includeTabReconnects) {
            // When returns are absent, tab 2 uses rotatedToken so [nodeB, nodeA] still merges two opened sessions.
            $overlapToken = $this->includeTabReturns ? $this->sessionToken : $this->rotatedToken;
            array_push(
                $records,
                ...$this->singleActionTabRecords(
                    tabSlot: self::TAB_OVERLAP_B,
                    actionSlot: self::ACTION_TAB_OVERLAP_B,
                    sessionToken: $overlapToken,
                    runKey: $this->runKeyB,
                    pageName: $this->reconnectPageName,
                    openOffset: self::OFFSET_TAB_OVERLAP_B_OPEN,
                    entryOffset: self::OFFSET_TAB_OVERLAP_B_ENTRY,
                    pageOpenOffset: self::OFFSET_TAB_OVERLAP_B_PAGE_OPEN,
                    actionOffset: self::OFFSET_TAB_OVERLAP_B_ACTION,
                    closeOffset: self::OFFSET_TAB_OVERLAP_B_CLOSE,
                ),
            );

            if ($this->includeTabReturns) {
                array_push(
                    $records,
                    ...$this->singleActionTabRecords(
                        tabSlot: self::TAB_RETURN_20000,
                        actionSlot: self::ACTION_RETURN_20000,
                        sessionToken: $this->rotatedToken,
                        runKey: $this->runKeyB,
                        pageName: $this->reconnectPageName,
                        openOffset: self::OFFSET_RETURN_20000_OPEN,
                        entryOffset: self::OFFSET_RETURN_20000_ENTRY,
                        pageOpenOffset: self::OFFSET_RETURN_20000_PAGE_OPEN,
                        actionOffset: self::OFFSET_RETURN_20000_ACTION,
                        closeOffset: self::OFFSET_RETURN_20000_CLOSE,
                    ),
                    ...$this->singleActionTabRecords(
                        tabSlot: self::TAB_RETURN_60000,
                        actionSlot: self::ACTION_RETURN_60000,
                        sessionToken: $this->rotatedToken,
                        runKey: $this->runKeyB,
                        pageName: $this->reconnectPageName,
                        openOffset: self::OFFSET_RETURN_60000_OPEN,
                        entryOffset: self::OFFSET_RETURN_60000_ENTRY,
                        pageOpenOffset: self::OFFSET_RETURN_60000_PAGE_OPEN,
                        actionOffset: self::OFFSET_RETURN_60000_ACTION,
                        closeOffset: self::OFFSET_RETURN_60000_CLOSE,
                    ),
                );
            }
        }

        if ($this->includeAccountTransitions) {
            $tab = $this->tabAcceptKeys[self::TAB_TRANSITIONS_B];
            $pageKey = $this->pageKeys[self::TAB_TRANSITIONS_B];
            $openingKey = $this->pageOpeningKeys[self::TAB_TRANSITIONS_B];
            $records = [
                ...$records,
                ...$this->openConnectionRecords(
                    self::TAB_TRANSITIONS_B,
                    $this->transitionsSessionToken,
                    $this->runKeyB,
                    self::OFFSET_TRANSITIONS_B_OPEN,
                    self::OFFSET_TRANSITIONS_B_ENTRY,
                ),
                AnalyticsJournalRecord::pageSessionOpen(
                    $pageKey,
                    $tab,
                    $this->transitionsPageName,
                    $this->pageParams(self::TAB_TRANSITIONS_B, 'open'),
                    $this->at(self::OFFSET_TRANSITIONS_B_PAGE_OPEN),
                    new AnalyticsPageView($openingKey, AnalyticsPageViewKind::Open, 0),
                ),
                ...$this->attemptRecords(
                    self::ACTION_SIGN_IN_B_ATTEMPT,
                    $tab,
                    $pageKey,
                    self::OFFSET_SIGN_IN_B_ATTEMPT,
                    AnalyticsActionActorKind::Guest,
                    null,
                    null,
                ),
                $this->personBoundaryRecord(
                    $this->transitionsSessionToken,
                    $this->adminBId,
                    null,
                    $this->appSessionBId,
                    AnalyticsPersonEvent::SIGN_IN,
                    self::OFFSET_SIGN_IN_B,
                ),
                ...$this->attemptRecords(
                    self::ACTION_AFTER_SIGN_IN_B,
                    $tab,
                    $pageKey,
                    self::OFFSET_AFTER_SIGN_IN_B,
                    AnalyticsActionActorKind::Account,
                    $this->adminBId,
                    null,
                ),
                ...$this->attemptRecords(
                    self::ACTION_BEFORE_TAKEOVER_START,
                    $tab,
                    $pageKey,
                    self::OFFSET_BEFORE_TAKEOVER_START,
                    AnalyticsActionActorKind::Account,
                    $this->adminBId,
                    null,
                ),
                $this->personBoundaryRecord(
                    $this->transitionsSessionToken,
                    $this->adminBId,
                    $this->userAId,
                    $this->appSessionBId,
                    AnalyticsPersonEvent::TAKEOVER_START,
                    self::OFFSET_TAKEOVER_START,
                ),
                ...$this->attemptRecords(
                    self::ACTION_AFTER_TAKEOVER_START,
                    $tab,
                    $pageKey,
                    self::OFFSET_AFTER_TAKEOVER_START,
                    AnalyticsActionActorKind::Takeover,
                    $this->adminBId,
                    $this->userAId,
                ),
                ...$this->attemptRecords(
                    self::ACTION_BEFORE_TAKEOVER_STOP,
                    $tab,
                    $pageKey,
                    self::OFFSET_BEFORE_TAKEOVER_STOP,
                    AnalyticsActionActorKind::Takeover,
                    $this->adminBId,
                    $this->userAId,
                ),
                $this->personBoundaryRecord(
                    $this->transitionsSessionToken,
                    $this->adminBId,
                    $this->userAId,
                    $this->appSessionBId,
                    AnalyticsPersonEvent::TAKEOVER_STOP,
                    self::OFFSET_TAKEOVER_STOP,
                ),
                ...$this->attemptRecords(
                    self::ACTION_AFTER_TAKEOVER_STOP,
                    $tab,
                    $pageKey,
                    self::OFFSET_AFTER_TAKEOVER_STOP,
                    AnalyticsActionActorKind::Account,
                    $this->adminBId,
                    null,
                ),
                AnalyticsJournalRecord::pageSessionClose($pageKey, $this->at(self::OFFSET_TRANSITIONS_B_CLOSE)),
                AnalyticsJournalRecord::wsConnectionClose($tab, $this->at(self::OFFSET_TRANSITIONS_B_CLOSE)),
            ];
        }

        return $records;
    }

    /**
     * @return list<array<string, mixed>> Opening, attachment and arrival records for a tab
     */
    private function openConnectionRecords(
        string $tabSlot,
        string $sessionToken,
        string $runKey,
        int $openOffset,
        int $entryOffset,
    ): array {
        $acceptKey = $this->tabAcceptKeys[$tabSlot];
        $entry = AnalyticsBrowserEntry::fromJournal(
            $this->entryKeys[$tabSlot],
            'fixture.example',
            "src-{$this->scope}",
            null,
            null,
            null,
            null,
        );
        if ($entry === null) {
            throw new InvalidArgumentException("Invalid browser entry fields for slot {$tabSlot}");
        }

        return [
            AnalyticsJournalRecord::wsConnectionOpen($acceptKey, $this->clientIp, $this->at($openOffset), $runKey),
            AnalyticsJournalRecord::wsConnectionAttach(
                $acceptKey,
                $sessionToken,
                $this->userAgent,
                $this->acceptLanguage,
                $this->at($openOffset),
            ),
            AnalyticsJournalRecord::browserEntry($entry, $acceptKey, $this->at($entryOffset)),
        ];
    }

    /**
     * @return list<array<string, mixed>> Complete lifecycle records for a guest tab with one page and one action
     */
    private function singleActionTabRecords(
        string $tabSlot,
        string $actionSlot,
        string $sessionToken,
        string $runKey,
        string $pageName,
        int $openOffset,
        int $entryOffset,
        int $pageOpenOffset,
        int $actionOffset,
        int $closeOffset,
    ): array {
        $acceptKey = $this->tabAcceptKeys[$tabSlot];
        $pageKey = $this->pageKeys[$tabSlot];
        $openingKey = $this->pageOpeningKeys[$tabSlot];

        return [
            ...$this->openConnectionRecords($tabSlot, $sessionToken, $runKey, $openOffset, $entryOffset),
            AnalyticsJournalRecord::pageSessionOpen(
                $pageKey,
                $acceptKey,
                $pageName,
                $this->pageParams($tabSlot, 'open'),
                $this->at($pageOpenOffset),
                new AnalyticsPageView($openingKey, AnalyticsPageViewKind::Open, 0),
            ),
            ...$this->attemptRecords(
                $actionSlot,
                $acceptKey,
                $pageKey,
                $actionOffset,
                AnalyticsActionActorKind::Guest,
                null,
                null,
            ),
            AnalyticsJournalRecord::pageSessionClose($pageKey, $this->at($closeOffset)),
            AnalyticsJournalRecord::wsConnectionClose($acceptKey, $this->at($closeOffset)),
        ];
    }

    /**
     * @return list<array<string, mixed>> Paired `user_action` and `action_actor` records
     */
    private function attemptRecords(
        string $actionSlot,
        string $acceptKey,
        ?string $pageKey,
        int $offset,
        AnalyticsActionActorKind $actorKind,
        ?int $userId,
        ?int $subjectUserId,
    ): array {
        $actionKey = $this->actionKeys[$actionSlot];
        $ts = $this->at($offset);

        return [
            AnalyticsJournalRecord::userAction(
                $actionKey,
                $acceptKey,
                $pageKey,
                $this->actionNames[$actionSlot],
                $this->actionPayload($actionSlot),
                $ts,
            ),
            AnalyticsJournalRecord::actionActor(
                new AnalyticsActionActor($actionKey, $actorKind, $userId, $subjectUserId, $ts),
            ),
        ];
    }

    /**
     * @return array<string, mixed> Encoded `person_event` identity transition record
     */
    private function personBoundaryRecord(
        string $sessionToken,
        int $userId,
        ?int $subjectUserId,
        int $appSessionId,
        string $eventKind,
        int $offset,
    ): array {
        return AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
            $sessionToken,
            $userId,
            $subjectUserId,
            $appSessionId,
            $eventKind,
            null,
            null,
            null,
            $this->clientIp,
            $this->at($offset),
        ));
    }

    /**
     * @return list<AnalyticsVisitFixtureExpectedVisit> Independent expected visits of Example 1
     */
    private function buildTabReconnectExpectedVisits(?int $coveredThroughTs): array
    {
        $firstEvents = [
            $this->expectedTabPageOpen(
                'tab_initial_a_open',
                self::TAB_INITIAL_A,
                $this->nodeA,
                $this->reconnectPageName,
                self::OFFSET_TAB_INITIAL_A_PAGE_OPEN,
            ),
            $this->expectedGuestTabAction(
                'tab_initial_a_action',
                self::TAB_INITIAL_A,
                self::ACTION_TAB_INITIAL_A,
                $this->nodeA,
                $this->reconnectPageName,
                self::OFFSET_TAB_INITIAL_A_ACTION,
            ),
            $this->expectedTabPageOpen(
                'tab_overlap_b_open',
                self::TAB_OVERLAP_B,
                $this->nodeB,
                $this->reconnectPageName,
                self::OFFSET_TAB_OVERLAP_B_PAGE_OPEN,
            ),
            $this->expectedGuestTabAction(
                'tab_overlap_b_action',
                self::TAB_OVERLAP_B,
                self::ACTION_TAB_OVERLAP_B,
                $this->nodeB,
                $this->reconnectPageName,
                self::OFFSET_TAB_OVERLAP_B_ACTION,
            ),
        ];
        $firstTabKeys = [
            $this->tabAcceptKeys[self::TAB_INITIAL_A],
            $this->tabAcceptKeys[self::TAB_OVERLAP_B],
        ];
        $firstActionKeys = [
            $this->actionKeys[self::ACTION_TAB_INITIAL_A],
            $this->actionKeys[self::ACTION_TAB_OVERLAP_B],
        ];

        if (!$this->includeTabReturns) {
            $closedTs = $this->at(self::OFFSET_TAB_OVERLAP_B_CLOSE);

            return [
                (new AnalyticsVisitFixtureExpectedVisit(
                    visitKey: self::VISIT_RECONNECTS_JOINED,
                    exampleKey: self::EXAMPLE_TAB_RECONNECTS,
                    sessionKey: self::SESSION_TAB_RECONNECTS,
                    canonicalSessionToken: $this->rotatedToken,
                    participantKind: AnalyticsActionActorKind::Guest,
                    actorRole: null,
                    targetRole: null,
                    userId: null,
                    subjectUserId: null,
                    startedTs: $this->at(self::OFFSET_TAB_INITIAL_A_OPEN),
                    lastPresentTs: $closedTs,
                    endedByTs: $closedTs,
                    endedTs: $closedTs,
                    end: AnalyticsVisitEnd::PROVISIONAL,
                    boundary: AnalyticsVisitBoundary::FIRST,
                    viewCount: 2,
                    actionCount: 2,
                    tabKeys: $firstTabKeys,
                    actionKeys: $firstActionKeys,
                    events: $firstEvents,
                ))->withCoveredThrough($coveredThroughTs, false),
            ];
        }

        array_push(
            $firstEvents,
            $this->expectedTabPageOpen(
                'tab_return_20000_open',
                self::TAB_RETURN_20000,
                $this->nodeB,
                $this->reconnectPageName,
                self::OFFSET_RETURN_20000_PAGE_OPEN,
            ),
            $this->expectedGuestTabAction(
                'tab_return_20000_action',
                self::TAB_RETURN_20000,
                self::ACTION_RETURN_20000,
                $this->nodeB,
                $this->reconnectPageName,
                self::OFFSET_RETURN_20000_ACTION,
            ),
            $this->expectedTabPageOpen(
                'tab_return_59999_open',
                self::TAB_RETURN_59999,
                $this->nodeA,
                $this->reconnectPageName,
                self::OFFSET_RETURN_59999_PAGE_OPEN,
            ),
            $this->expectedGuestTabAction(
                'tab_return_59999_action',
                self::TAB_RETURN_59999,
                self::ACTION_RETURN_59999,
                $this->nodeA,
                $this->reconnectPageName,
                self::OFFSET_RETURN_59999_ACTION,
            ),
            $this->expectedTabPageOpen(
                'tab_return_60000_open',
                self::TAB_RETURN_60000,
                $this->nodeB,
                $this->reconnectPageName,
                self::OFFSET_RETURN_60000_PAGE_OPEN,
            ),
            $this->expectedGuestTabAction(
                'tab_return_60000_action',
                self::TAB_RETURN_60000,
                self::ACTION_RETURN_60000,
                $this->nodeB,
                $this->reconnectPageName,
                self::OFFSET_RETURN_60000_ACTION,
            ),
        );
        array_push(
            $firstTabKeys,
            $this->tabAcceptKeys[self::TAB_RETURN_20000],
            $this->tabAcceptKeys[self::TAB_RETURN_59999],
            $this->tabAcceptKeys[self::TAB_RETURN_60000],
        );
        array_push(
            $firstActionKeys,
            $this->actionKeys[self::ACTION_RETURN_20000],
            $this->actionKeys[self::ACTION_RETURN_59999],
            $this->actionKeys[self::ACTION_RETURN_60000],
        );

        $firstCloseTs = $this->at(self::OFFSET_RETURN_60000_CLOSE);
        $secondCloseTs = $this->at(self::OFFSET_RETURN_60001_CLOSE);

        return [
            (new AnalyticsVisitFixtureExpectedVisit(
                visitKey: self::VISIT_RECONNECTS_JOINED,
                exampleKey: self::EXAMPLE_TAB_RECONNECTS,
                sessionKey: self::SESSION_TAB_RECONNECTS,
                canonicalSessionToken: $this->rotatedToken,
                participantKind: AnalyticsActionActorKind::Guest,
                actorRole: null,
                targetRole: null,
                userId: null,
                subjectUserId: null,
                startedTs: $this->at(self::OFFSET_TAB_INITIAL_A_OPEN),
                lastPresentTs: $firstCloseTs,
                endedByTs: $firstCloseTs,
                endedTs: $firstCloseTs,
                end: AnalyticsVisitEnd::CLOSED,
                boundary: AnalyticsVisitBoundary::FIRST,
                viewCount: 5,
                actionCount: 5,
                tabKeys: $firstTabKeys,
                actionKeys: $firstActionKeys,
                events: $firstEvents,
            ))->withCoveredThrough($coveredThroughTs, true),
            (new AnalyticsVisitFixtureExpectedVisit(
                visitKey: self::VISIT_RECONNECTS_SEPARATED,
                exampleKey: self::EXAMPLE_TAB_RECONNECTS,
                sessionKey: self::SESSION_TAB_RECONNECTS,
                canonicalSessionToken: $this->rotatedToken,
                participantKind: AnalyticsActionActorKind::Guest,
                actorRole: null,
                targetRole: null,
                userId: null,
                subjectUserId: null,
                startedTs: $this->at(self::OFFSET_RETURN_60001_OPEN),
                lastPresentTs: $secondCloseTs,
                endedByTs: $secondCloseTs,
                endedTs: $secondCloseTs,
                end: AnalyticsVisitEnd::PROVISIONAL,
                boundary: AnalyticsVisitBoundary::SEPARATE,
                viewCount: 1,
                actionCount: 1,
                tabKeys: [$this->tabAcceptKeys[self::TAB_RETURN_60001]],
                actionKeys: [$this->actionKeys[self::ACTION_RETURN_60001]],
                events: [
                    $this->expectedTabPageOpen(
                        'tab_return_60001_open',
                        self::TAB_RETURN_60001,
                        $this->nodeA,
                        $this->reconnectPageName,
                        self::OFFSET_RETURN_60001_PAGE_OPEN,
                    ),
                    $this->expectedGuestTabAction(
                        'tab_return_60001_action',
                        self::TAB_RETURN_60001,
                        self::ACTION_RETURN_60001,
                        $this->nodeA,
                        $this->reconnectPageName,
                        self::OFFSET_RETURN_60001_ACTION,
                    ),
                ],
            ))->withCoveredThrough($coveredThroughTs, false),
        ];
    }

    /**
     * @return list<AnalyticsVisitFixtureExpectedVisit> Independent expected visits of Example 2
     */
    private function buildAccountTransitionExpectedVisits(?int $coveredThroughTs): array
    {
        $tabA = $this->tabAcceptKeys[self::TAB_TRANSITIONS_A];
        $entryA = $this->entryKeys[self::TAB_TRANSITIONS_A];
        $pageA = $this->pageKeys[self::TAB_TRANSITIONS_A];
        $openingA = $this->pageOpeningKeys[self::TAB_TRANSITIONS_A];

        $tabB = $this->tabAcceptKeys[self::TAB_TRANSITIONS_B];
        $entryB = $this->entryKeys[self::TAB_TRANSITIONS_B];
        $pageB = $this->pageKeys[self::TAB_TRANSITIONS_B];

        $signInATs = $this->at(self::OFFSET_SIGN_IN_A);
        $signOutATs = $this->at(self::OFFSET_SIGN_OUT_A);
        $signInBTs = $this->at(self::OFFSET_SIGN_IN_B);
        $takeoverStartTs = $this->at(self::OFFSET_TAKEOVER_START);
        $takeoverStopTs = $this->at(self::OFFSET_TAKEOVER_STOP);
        $finalCloseTs = $this->at(self::OFFSET_TRANSITIONS_B_CLOSE);

        return [
            new AnalyticsVisitFixtureExpectedVisit(
                visitKey: self::VISIT_TRANSITIONS_GUEST_INITIAL,
                exampleKey: self::EXAMPLE_ACCOUNT_TRANSITIONS,
                sessionKey: self::SESSION_ACCOUNT_TRANSITIONS,
                canonicalSessionToken: $this->transitionsSessionToken,
                participantKind: AnalyticsActionActorKind::Guest,
                actorRole: null,
                targetRole: null,
                userId: null,
                subjectUserId: null,
                startedTs: $this->at(self::OFFSET_TRANSITIONS_A_OPEN),
                lastPresentTs: $signInATs,
                endedByTs: $signInATs,
                endedTs: $signInATs,
                end: AnalyticsVisitEnd::IDENTITY_CHANGE,
                boundary: AnalyticsVisitBoundary::FIRST,
                viewCount: 2,
                actionCount: 2,
                tabKeys: [$tabA],
                actionKeys: [
                    $this->actionKeys[self::ACTION_GUEST_BARE],
                    $this->actionKeys[self::ACTION_SIGN_IN_A_ATTEMPT],
                ],
                events: [
                    AnalyticsVisitFixtureExpectedEvent::action(
                        eventKey: 'guest_bare_action',
                        ts: $this->at(self::OFFSET_GUEST_BARE_ACTION),
                        nodeId: $this->nodeA,
                        tabKey: $tabA,
                        entryKey: $entryA,
                        pageKey: null,
                        pageName: null,
                        actionKey: $this->actionKeys[self::ACTION_GUEST_BARE],
                        actionName: $this->actionNames[self::ACTION_GUEST_BARE],
                        actorKind: AnalyticsActionActorKind::Guest,
                    ),
                    $this->expectedTabPageOpen(
                        'guest_page_open',
                        self::TAB_TRANSITIONS_A,
                        $this->nodeA,
                        $this->transitionsPageName,
                        self::OFFSET_TRANSITIONS_A_PAGE_OPEN,
                    ),
                    AnalyticsVisitFixtureExpectedEvent::pageChange(
                        eventKey: 'guest_page_change',
                        ts: $this->at(self::OFFSET_TRANSITIONS_A_PAGE_CHANGE),
                        nodeId: $this->nodeA,
                        tabKey: $tabA,
                        entryKey: $entryA,
                        pageKey: $pageA,
                        pageOpeningKey: $openingA,
                        pageName: $this->transitionsPageName,
                        viewNo: 1,
                    ),
                    $this->expectedGuestTabAction(
                        'guest_sign_in_a_attempt',
                        self::TAB_TRANSITIONS_A,
                        self::ACTION_SIGN_IN_A_ATTEMPT,
                        $this->nodeA,
                        $this->transitionsPageName,
                        self::OFFSET_SIGN_IN_A_ATTEMPT,
                    ),
                ],
            ),
            new AnalyticsVisitFixtureExpectedVisit(
                visitKey: self::VISIT_TRANSITIONS_USER_A,
                exampleKey: self::EXAMPLE_ACCOUNT_TRANSITIONS,
                sessionKey: self::SESSION_ACCOUNT_TRANSITIONS,
                canonicalSessionToken: $this->transitionsSessionToken,
                participantKind: AnalyticsActionActorKind::Account,
                actorRole: self::ROLE_USER_A,
                targetRole: null,
                userId: $this->userAId,
                subjectUserId: null,
                startedTs: $signInATs,
                lastPresentTs: $signOutATs,
                endedByTs: $signOutATs,
                endedTs: $signOutATs,
                end: AnalyticsVisitEnd::IDENTITY_CHANGE,
                boundary: AnalyticsVisitBoundary::SEPARATE,
                viewCount: 0,
                actionCount: 2,
                tabKeys: [$tabA],
                actionKeys: [
                    $this->actionKeys[self::ACTION_AFTER_SIGN_IN_A],
                    $this->actionKeys[self::ACTION_SIGN_OUT_A_ATTEMPT],
                ],
                events: [
                    AnalyticsVisitFixtureExpectedEvent::boundary(
                        eventKey: 'user_a_sign_in',
                        ts: $signInATs,
                        kind: AnalyticsVisitEventKind::SignIn,
                        nodeId: $this->nodeA,
                        actorRole: self::ROLE_USER_A,
                        targetRole: null,
                        userId: $this->userAId,
                        subjectUserId: null,
                        applicationSessionId: $this->appSessionAId,
                    ),
                    AnalyticsVisitFixtureExpectedEvent::action(
                        eventKey: 'user_a_after_sign_in',
                        ts: $this->at(self::OFFSET_AFTER_SIGN_IN_A),
                        nodeId: $this->nodeA,
                        tabKey: $tabA,
                        entryKey: $entryA,
                        pageKey: $pageA,
                        pageName: $this->transitionsPageName,
                        actionKey: $this->actionKeys[self::ACTION_AFTER_SIGN_IN_A],
                        actionName: $this->actionNames[self::ACTION_AFTER_SIGN_IN_A],
                        actorKind: AnalyticsActionActorKind::Account,
                        actorRole: self::ROLE_USER_A,
                        userId: $this->userAId,
                    ),
                    AnalyticsVisitFixtureExpectedEvent::action(
                        eventKey: 'user_a_sign_out_attempt',
                        ts: $this->at(self::OFFSET_SIGN_OUT_A_ATTEMPT),
                        nodeId: $this->nodeA,
                        tabKey: $tabA,
                        entryKey: $entryA,
                        pageKey: $pageA,
                        pageName: $this->transitionsPageName,
                        actionKey: $this->actionKeys[self::ACTION_SIGN_OUT_A_ATTEMPT],
                        actionName: $this->actionNames[self::ACTION_SIGN_OUT_A_ATTEMPT],
                        actorKind: AnalyticsActionActorKind::Account,
                        actorRole: self::ROLE_USER_A,
                        userId: $this->userAId,
                    ),
                    AnalyticsVisitFixtureExpectedEvent::boundary(
                        eventKey: 'user_a_sign_out',
                        ts: $signOutATs,
                        kind: AnalyticsVisitEventKind::SignOut,
                        nodeId: $this->nodeA,
                        actorRole: self::ROLE_USER_A,
                        targetRole: null,
                        userId: $this->userAId,
                        subjectUserId: null,
                        applicationSessionId: $this->appSessionAId,
                    ),
                ],
            ),
            new AnalyticsVisitFixtureExpectedVisit(
                visitKey: self::VISIT_TRANSITIONS_GUEST_BETWEEN,
                exampleKey: self::EXAMPLE_ACCOUNT_TRANSITIONS,
                sessionKey: self::SESSION_ACCOUNT_TRANSITIONS,
                canonicalSessionToken: $this->transitionsSessionToken,
                participantKind: AnalyticsActionActorKind::Guest,
                actorRole: null,
                targetRole: null,
                userId: null,
                subjectUserId: null,
                startedTs: $signOutATs,
                lastPresentTs: $signInBTs,
                endedByTs: $signInBTs,
                endedTs: $signInBTs,
                end: AnalyticsVisitEnd::IDENTITY_CHANGE,
                boundary: AnalyticsVisitBoundary::SEPARATE,
                viewCount: 1,
                actionCount: 2,
                tabKeys: [$tabA, $tabB],
                actionKeys: [
                    $this->actionKeys[self::ACTION_AFTER_SIGN_OUT_A],
                    $this->actionKeys[self::ACTION_SIGN_IN_B_ATTEMPT],
                ],
                events: [
                    $this->expectedGuestTabAction(
                        'guest_after_sign_out_a',
                        self::TAB_TRANSITIONS_A,
                        self::ACTION_AFTER_SIGN_OUT_A,
                        $this->nodeA,
                        $this->transitionsPageName,
                        self::OFFSET_AFTER_SIGN_OUT_A,
                    ),
                    $this->expectedTabPageOpen(
                        'guest_between_page_open',
                        self::TAB_TRANSITIONS_B,
                        $this->nodeB,
                        $this->transitionsPageName,
                        self::OFFSET_TRANSITIONS_B_PAGE_OPEN,
                    ),
                    $this->expectedGuestTabAction(
                        'guest_sign_in_b_attempt',
                        self::TAB_TRANSITIONS_B,
                        self::ACTION_SIGN_IN_B_ATTEMPT,
                        $this->nodeB,
                        $this->transitionsPageName,
                        self::OFFSET_SIGN_IN_B_ATTEMPT,
                    ),
                ],
            ),
            new AnalyticsVisitFixtureExpectedVisit(
                visitKey: self::VISIT_TRANSITIONS_ADMIN_B_BEFORE,
                exampleKey: self::EXAMPLE_ACCOUNT_TRANSITIONS,
                sessionKey: self::SESSION_ACCOUNT_TRANSITIONS,
                canonicalSessionToken: $this->transitionsSessionToken,
                participantKind: AnalyticsActionActorKind::Account,
                actorRole: self::ROLE_ADMIN_B,
                targetRole: null,
                userId: $this->adminBId,
                subjectUserId: null,
                startedTs: $signInBTs,
                lastPresentTs: $takeoverStartTs,
                endedByTs: $takeoverStartTs,
                endedTs: $takeoverStartTs,
                end: AnalyticsVisitEnd::IDENTITY_CHANGE,
                boundary: AnalyticsVisitBoundary::SEPARATE,
                viewCount: 0,
                actionCount: 2,
                tabKeys: [$tabB],
                actionKeys: [
                    $this->actionKeys[self::ACTION_AFTER_SIGN_IN_B],
                    $this->actionKeys[self::ACTION_BEFORE_TAKEOVER_START],
                ],
                events: [
                    AnalyticsVisitFixtureExpectedEvent::boundary(
                        eventKey: 'admin_b_sign_in',
                        ts: $signInBTs,
                        kind: AnalyticsVisitEventKind::SignIn,
                        nodeId: $this->nodeB,
                        actorRole: self::ROLE_ADMIN_B,
                        targetRole: null,
                        userId: $this->adminBId,
                        subjectUserId: null,
                        applicationSessionId: $this->appSessionBId,
                    ),
                    AnalyticsVisitFixtureExpectedEvent::action(
                        eventKey: 'admin_b_after_sign_in',
                        ts: $this->at(self::OFFSET_AFTER_SIGN_IN_B),
                        nodeId: $this->nodeB,
                        tabKey: $tabB,
                        entryKey: $entryB,
                        pageKey: $pageB,
                        pageName: $this->transitionsPageName,
                        actionKey: $this->actionKeys[self::ACTION_AFTER_SIGN_IN_B],
                        actionName: $this->actionNames[self::ACTION_AFTER_SIGN_IN_B],
                        actorKind: AnalyticsActionActorKind::Account,
                        actorRole: self::ROLE_ADMIN_B,
                        userId: $this->adminBId,
                    ),
                    AnalyticsVisitFixtureExpectedEvent::action(
                        eventKey: 'admin_b_before_takeover_start',
                        ts: $this->at(self::OFFSET_BEFORE_TAKEOVER_START),
                        nodeId: $this->nodeB,
                        tabKey: $tabB,
                        entryKey: $entryB,
                        pageKey: $pageB,
                        pageName: $this->transitionsPageName,
                        actionKey: $this->actionKeys[self::ACTION_BEFORE_TAKEOVER_START],
                        actionName: $this->actionNames[self::ACTION_BEFORE_TAKEOVER_START],
                        actorKind: AnalyticsActionActorKind::Account,
                        actorRole: self::ROLE_ADMIN_B,
                        userId: $this->adminBId,
                    ),
                ],
            ),
            new AnalyticsVisitFixtureExpectedVisit(
                visitKey: self::VISIT_TRANSITIONS_TAKEOVER_B_AS_A,
                exampleKey: self::EXAMPLE_ACCOUNT_TRANSITIONS,
                sessionKey: self::SESSION_ACCOUNT_TRANSITIONS,
                canonicalSessionToken: $this->transitionsSessionToken,
                participantKind: AnalyticsActionActorKind::Takeover,
                actorRole: self::ROLE_ADMIN_B,
                targetRole: self::ROLE_USER_A,
                userId: $this->adminBId,
                subjectUserId: $this->userAId,
                startedTs: $takeoverStartTs,
                lastPresentTs: $takeoverStopTs,
                endedByTs: $takeoverStopTs,
                endedTs: $takeoverStopTs,
                end: AnalyticsVisitEnd::IDENTITY_CHANGE,
                boundary: AnalyticsVisitBoundary::SEPARATE,
                viewCount: 0,
                actionCount: 2,
                tabKeys: [$tabB],
                actionKeys: [
                    $this->actionKeys[self::ACTION_AFTER_TAKEOVER_START],
                    $this->actionKeys[self::ACTION_BEFORE_TAKEOVER_STOP],
                ],
                events: [
                    AnalyticsVisitFixtureExpectedEvent::boundary(
                        eventKey: 'takeover_b_as_a_start',
                        ts: $takeoverStartTs,
                        kind: AnalyticsVisitEventKind::TakeoverStart,
                        nodeId: $this->nodeB,
                        actorRole: self::ROLE_ADMIN_B,
                        targetRole: self::ROLE_USER_A,
                        userId: $this->adminBId,
                        subjectUserId: $this->userAId,
                        applicationSessionId: $this->appSessionBId,
                    ),
                    AnalyticsVisitFixtureExpectedEvent::action(
                        eventKey: 'takeover_b_as_a_after_start',
                        ts: $this->at(self::OFFSET_AFTER_TAKEOVER_START),
                        nodeId: $this->nodeB,
                        tabKey: $tabB,
                        entryKey: $entryB,
                        pageKey: $pageB,
                        pageName: $this->transitionsPageName,
                        actionKey: $this->actionKeys[self::ACTION_AFTER_TAKEOVER_START],
                        actionName: $this->actionNames[self::ACTION_AFTER_TAKEOVER_START],
                        actorKind: AnalyticsActionActorKind::Takeover,
                        actorRole: self::ROLE_ADMIN_B,
                        targetRole: self::ROLE_USER_A,
                        userId: $this->adminBId,
                        subjectUserId: $this->userAId,
                    ),
                    AnalyticsVisitFixtureExpectedEvent::action(
                        eventKey: 'takeover_b_as_a_before_stop',
                        ts: $this->at(self::OFFSET_BEFORE_TAKEOVER_STOP),
                        nodeId: $this->nodeB,
                        tabKey: $tabB,
                        entryKey: $entryB,
                        pageKey: $pageB,
                        pageName: $this->transitionsPageName,
                        actionKey: $this->actionKeys[self::ACTION_BEFORE_TAKEOVER_STOP],
                        actionName: $this->actionNames[self::ACTION_BEFORE_TAKEOVER_STOP],
                        actorKind: AnalyticsActionActorKind::Takeover,
                        actorRole: self::ROLE_ADMIN_B,
                        targetRole: self::ROLE_USER_A,
                        userId: $this->adminBId,
                        subjectUserId: $this->userAId,
                    ),
                    AnalyticsVisitFixtureExpectedEvent::boundary(
                        eventKey: 'takeover_b_as_a_stop',
                        ts: $takeoverStopTs,
                        kind: AnalyticsVisitEventKind::TakeoverStop,
                        nodeId: $this->nodeB,
                        actorRole: self::ROLE_ADMIN_B,
                        targetRole: self::ROLE_USER_A,
                        userId: $this->adminBId,
                        subjectUserId: $this->userAId,
                        applicationSessionId: $this->appSessionBId,
                    ),
                ],
            ),
            (new AnalyticsVisitFixtureExpectedVisit(
                visitKey: self::VISIT_TRANSITIONS_ADMIN_B_AFTER,
                exampleKey: self::EXAMPLE_ACCOUNT_TRANSITIONS,
                sessionKey: self::SESSION_ACCOUNT_TRANSITIONS,
                canonicalSessionToken: $this->transitionsSessionToken,
                participantKind: AnalyticsActionActorKind::Account,
                actorRole: self::ROLE_ADMIN_B,
                targetRole: null,
                userId: $this->adminBId,
                subjectUserId: null,
                startedTs: $takeoverStopTs,
                lastPresentTs: $finalCloseTs,
                endedByTs: $finalCloseTs,
                endedTs: $finalCloseTs,
                end: AnalyticsVisitEnd::PROVISIONAL,
                boundary: AnalyticsVisitBoundary::SEPARATE,
                viewCount: 0,
                actionCount: 1,
                tabKeys: [$tabB],
                actionKeys: [$this->actionKeys[self::ACTION_AFTER_TAKEOVER_STOP]],
                events: [
                    AnalyticsVisitFixtureExpectedEvent::action(
                        eventKey: 'admin_b_after_takeover_stop',
                        ts: $this->at(self::OFFSET_AFTER_TAKEOVER_STOP),
                        nodeId: $this->nodeB,
                        tabKey: $tabB,
                        entryKey: $entryB,
                        pageKey: $pageB,
                        pageName: $this->transitionsPageName,
                        actionKey: $this->actionKeys[self::ACTION_AFTER_TAKEOVER_STOP],
                        actionName: $this->actionNames[self::ACTION_AFTER_TAKEOVER_STOP],
                        actorKind: AnalyticsActionActorKind::Account,
                        actorRole: self::ROLE_ADMIN_B,
                        userId: $this->adminBId,
                    ),
                ],
            ))->withCoveredThrough($coveredThroughTs, false),
        ];
    }

    private function expectedTabPageOpen(
        string $eventKey,
        string $tabSlot,
        string $nodeId,
        string $pageName,
        int $offset,
    ): AnalyticsVisitFixtureExpectedEvent {
        return AnalyticsVisitFixtureExpectedEvent::pageOpen(
            eventKey: $eventKey,
            ts: $this->at($offset),
            nodeId: $nodeId,
            tabKey: $this->tabAcceptKeys[$tabSlot],
            entryKey: $this->entryKeys[$tabSlot],
            pageKey: $this->pageKeys[$tabSlot],
            pageOpeningKey: $this->pageOpeningKeys[$tabSlot],
            pageName: $pageName,
        );
    }

    private function expectedGuestTabAction(
        string $eventKey,
        string $tabSlot,
        string $actionSlot,
        string $nodeId,
        string $pageName,
        int $offset,
    ): AnalyticsVisitFixtureExpectedEvent {
        return AnalyticsVisitFixtureExpectedEvent::action(
            eventKey: $eventKey,
            ts: $this->at($offset),
            nodeId: $nodeId,
            tabKey: $this->tabAcceptKeys[$tabSlot],
            entryKey: $this->entryKeys[$tabSlot],
            pageKey: $this->pageKeys[$tabSlot],
            pageName: $pageName,
            actionKey: $this->actionKeys[$actionSlot],
            actionName: $this->actionNames[$actionSlot],
            actorKind: AnalyticsActionActorKind::Guest,
        );
    }
}
