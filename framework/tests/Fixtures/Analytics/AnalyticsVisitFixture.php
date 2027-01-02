<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Analytics;

use Closure;
use Hilos\Core\Analytics\AnalyticsCanonicalMap;
use Hilos\Core\Analytics\AnalyticsJournalDirectory;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalLoadOutcome;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsVisitAuthority;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Core\Analytics\AnalyticsVisitStep;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Item\AnalyticsVisitHead as EntityAnalyticsVisitHead;
use Hilos\Database\Schema\FrameworkTablesWithoutEntity;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Tests\Fixtures\FixtureCleanup;
use LogicException;
use Throwable;

/**
 * Isolated analytics visit fixture for tab reconnects, token rotation and account/takeover transitions.
 *
 * `create()` and `calculate()` stay pure in memory without touching disk, database, static state
 * or runtime state. `load()`, `publish()`, `prepareAndPublish()` and repeatable `cleanup()` drive
 * real `.jsonl` loading through {@see AnalyticsJournalLoader}, single-writer publication through
 * {@see AnalyticsVisitPublisher} and targeted cleanup through {@see FixtureCleanup}.
 */
final class AnalyticsVisitFixture
{
    /** Default base timestamp in Unix milliseconds (`2026-01-01T00:00:00.000Z`). */
    public const int DEFAULT_BASE_TS = 1_767_225_600_000;

    private const int JOURNAL_DIRECTORY_MODE = 0700;

    /** @var list<string> Mounted ORM collection keys required for database loading and publication */
    private const array REQUIRED_MOUNTED_COLLECTIONS = [
        HilosDbContext::users,
        HilosDbContext::analyticsVisitHeads,
        HilosDbContext::analyticsVisitSnapshots,
        HilosDbContext::analyticsVisitRecords,
        HilosDbContext::analyticsVisitEvents,
        HilosDbContext::analyticsVisitAnchors,
        HilosDbContext::analyticsVisitHolds,
        HilosDbContext::analyticsVisitUserTraces,
        HilosDbContext::analyticsVisitSlices,
    ];

    /** @var list<string> Database tables required before `load()` begins */
    private const array REQUIRED_TABLES = [
        'hilos_user',
        'hilos_analytics_user_agent',
        'hilos_analytics_accept_language',
        'hilos_analytics_page',
        'hilos_analytics_page_params',
        'hilos_analytics_action_name',
        'hilos_analytics_payload_json',
        'hilos_analytics_browser_session',
        'hilos_analytics_browser_session_alias',
        'hilos_analytics_browser_session_user_agent_change',
        'hilos_analytics_browser_session_accept_language_change',
        'hilos_analytics_ws_connection',
        'hilos_analytics_browser_entry',
        'hilos_analytics_ws_connection_ipv4_change',
        'hilos_analytics_ws_connection_ipv6_change',
        'hilos_analytics_page_session',
        'hilos_analytics_page_view',
        'hilos_analytics_person_event',
        'hilos_analytics_user_action',
        'hilos_analytics_user_action_actor',
        'hilos_analytics_journal_file',
        'hilos_analytics_loss',
        'hilos_analytics_ws_run_end',
        FrameworkTablesWithoutEntity::JOURNAL_PROGRESS,
        'hilos_analytics_visit_input',
        'hilos_analytics_visit_head',
        'hilos_analytics_visit_snapshot',
        'hilos_analytics_visit_record',
        'hilos_analytics_visit_event',
        'hilos_analytics_visit_anchor',
        'hilos_analytics_visit_hold',
        'hilos_analytics_visit_user_trace',
        'hilos_analytics_visit_slice',
    ];

    private readonly AnalyticsVisitFixturePlan $initialPlan;
    private readonly ?int $coveredThroughTs;
    private AnalyticsVisitFixturePlan $currentPlan;
    private ?Closure $asUsersOwner;
    private ?AnalyticsVisitFixtureWriter $writer;
    private ?Closure $registerCleanup;
    private ?Closure $proveCoverage;
    private ?string $fallbackWriterAgentId = null;

    private bool $cleanupRegistered = false;
    private bool $hasActiveEffects = false;
    private bool $isLoaded = false;
    private bool $cleanupCompleted = false;
    private ?int $initialHeadBuildGeneration = null;

    /** @var list<int> Persisted `hilos_user.id` values created by this fixture */
    private array $createdUserIds = [];

    /** @var array<int, int> Owned `hilos_analytics_journal_file.id` values keyed by id */
    private array $ownedFileIds = [];

    /** @var array<int, int> Owned `hilos_analytics_ws_run_end.id` values keyed by id */
    private array $ownedRunEndIds = [];

    /** @var array<int, int> Owned `hilos_analytics_ws_connection.id` values keyed by id */
    private array $ownedConnectionIds = [];

    /** @var array<int, int> Owned `hilos_analytics_browser_session.id` values (including absorbed) keyed by id */
    private array $ownedSessionIds = [];

    /** @var array<string, string> Owned session tokens (including alias chain endpoints) keyed by token */
    private array $ownedSessionTokens = [];

    /** @var array<int, int> Recorded `buildGeneration` numbers during this fixture's active lifetime */
    private array $recordedGenerations = [];

    /** @var list<string> SHA-1 hex hashes of `user_agent` rows created by this fixture */
    private array $createdUserAgentHashes = [];

    /** @var list<string> SHA-1 hex hashes of `accept_language` rows created by this fixture */
    private array $createdAcceptLanguageHashes = [];

    /** @var list<string> `hilos_analytics_page.page_name` values created by this fixture */
    private array $createdPageNames = [];

    /** @var list<string> `hilos_analytics_action_name.name` values created by this fixture */
    private array $createdActionNames = [];

    /** @var list<string> SHA-1 hex hashes of `page_params` rows created by this fixture */
    private array $createdPageParamsHashes = [];

    /** @var list<string> SHA-1 hex hashes of `payload_json` rows created by this fixture */
    private array $createdPayloadHashes = [];

    /**
     * @param AnalyticsVisitFixturePlan $plan Validated in-memory fixture plan
     * @param ?int $coveredThroughTs Default inclusive settled coverage moment in Unix milliseconds, or null
     * @param ?Closure(Closure(): mixed): mixed $asUsersOwner Optional callback runner under the registered `users` owner
     * @param ?AnalyticsVisitFixtureWriter $writer Optional shared single-writer coordinator for this database
     * @param ?Closure(Closure(): void): void $registerCleanup Optional cleanup registrar invoked before first effect
     * @param ?Closure(?int): void $proveCoverage Optional external callback proving journal coverage through `coveredThroughTs`
     */
    public function __construct(
        AnalyticsVisitFixturePlan $plan,
        ?int $coveredThroughTs = null,
        ?Closure $asUsersOwner = null,
        ?AnalyticsVisitFixtureWriter $writer = null,
        ?Closure $registerCleanup = null,
        ?Closure $proveCoverage = null,
    ) {
        AnalyticsVisitFixturePlan::assertValidCoveredThrough($coveredThroughTs);
        $this->initialPlan = $plan;
        $this->currentPlan = $plan;
        $this->coveredThroughTs = $coveredThroughTs;
        $this->asUsersOwner = $asUsersOwner;
        $this->writer = $writer;
        $this->registerCleanup = $registerCleanup;
        $this->proveCoverage = $proveCoverage;
    }

    /**
     * Creates a pure in-memory visit fixture plan without touching disk or database.
     *
     * @param int $baseTs Base moment in non-negative Unix milliseconds
     * @param ?int $coveredThroughTs Default inclusive settled coverage moment in Unix milliseconds, or null
     * @param bool $includeTabReconnects Whether to include Example 1 (overlapping tabs, rename, reconnects)
     * @param bool $includeAccountTransitions Whether to include Example 2 (guest, A, B, takeover transitions)
     * @param bool $includeTabReturns Whether Example 1 includes the four post-disconnect returns
     * @return self Fresh isolated fixture instance
     */
    public static function create(
        int $baseTs = self::DEFAULT_BASE_TS,
        ?int $coveredThroughTs = null,
        bool $includeTabReconnects = true,
        bool $includeAccountTransitions = true,
        bool $includeTabReturns = true,
    ): self {
        AnalyticsVisitFixturePlan::assertValidCoveredThrough($coveredThroughTs);

        return new self(
            AnalyticsVisitFixturePlan::create(
                baseTs: $baseTs,
                includeTabReconnects: $includeTabReconnects,
                includeAccountTransitions: $includeAccountTransitions,
                includeTabReturns: $includeTabReturns,
            ),
            $coveredThroughTs,
        );
    }

    /**
     * Creates a pure in-memory fixture containing only Example 1 (overlapping tabs, rename, reconnect boundaries).
     *
     * @param int $baseTs Base moment in non-negative Unix milliseconds
     * @param ?int $coveredThroughTs Default inclusive settled coverage moment in Unix milliseconds, or null
     * @param bool $includeReturns False to end after the initial tabs disconnect without any return
     * @return self Fresh isolated fixture instance for Example 1
     */
    public static function createTabReconnects(
        int $baseTs = self::DEFAULT_BASE_TS,
        ?int $coveredThroughTs = null,
        bool $includeReturns = true,
    ): self {
        return self::create(
            baseTs: $baseTs,
            coveredThroughTs: $coveredThroughTs,
            includeTabReconnects: true,
            includeAccountTransitions: false,
            includeTabReturns: $includeReturns,
        );
    }

    /**
     * Creates a pure in-memory fixture containing only Example 2 (guest, A, B, takeover transitions).
     *
     * @param int $baseTs Base moment in non-negative Unix milliseconds
     * @param ?int $coveredThroughTs Default inclusive settled coverage moment in Unix milliseconds, or null
     * @return self Fresh isolated fixture instance for Example 2
     */
    public static function createAccountTransitions(
        int $baseTs = self::DEFAULT_BASE_TS,
        ?int $coveredThroughTs = null,
    ): self {
        return self::create(
            baseTs: $baseTs,
            coveredThroughTs: $coveredThroughTs,
            includeTabReconnects: false,
            includeAccountTransitions: true,
            includeTabReturns: true,
        );
    }

    /**
     * Binds the shared database writer, optional `users` owner callback runner, cleanup registrar and coverage provider.
     *
     * @param AnalyticsVisitFixtureWriter $writer Shared single-writer coordinator for this database
     * @param ?Closure(Closure(): mixed): mixed $asUsersOwner Optional override runner for `users` ORM mutations
     * @param ?Closure(Closure(): void): void $registerCleanup Optional override cleanup registrar
     * @param ?Closure(?int): void $proveCoverage Optional override callback proving journal coverage through `coveredThroughTs`
     * @return self Same fixture instance for fluent configuration before `load()`
     */
    public function withWriter(
        AnalyticsVisitFixtureWriter $writer,
        ?Closure $asUsersOwner = null,
        ?Closure $registerCleanup = null,
        ?Closure $proveCoverage = null,
    ): self {
        if ($this->writer !== null && $this->writer !== $writer && $this->hasActiveEffects) {
            throw new LogicException('Cannot switch AnalyticsVisitFixtureWriter while fixture has active database state');
        }
        $this->writer = $writer;
        if ($asUsersOwner !== null) {
            $this->asUsersOwner = $asUsersOwner;
        }
        if ($registerCleanup !== null) {
            $this->registerCleanup = $registerCleanup;
        }
        if ($proveCoverage !== null) {
            $this->proveCoverage = $proveCoverage;
        }

        return $this;
    }

    /**
     * Binds the callback runner that executes `users` ORM mutations under the registered `users` owner.
     *
     * @param Closure(Closure(): mixed): mixed $asUsersOwner Callback runner for `users` ORM actions
     * @param ?Closure(Closure(): void): void $registerCleanup Optional cleanup registrar invoked before first effect
     * @return self Same fixture instance for fluent configuration before `load()`
     */
    public function withUsersOwner(Closure $asUsersOwner, ?Closure $registerCleanup = null): self
    {
        $this->asUsersOwner = $asUsersOwner;
        if ($registerCleanup !== null) {
            $this->registerCleanup = $registerCleanup;
        }

        return $this;
    }

    /**
     * Binds the external callback that proves journal coverage before `AnalyticsVisitPublisher::start()`.
     *
     * @param Closure(?int): void $proveCoverage Callback storing journal progress through `coveredThroughTs`
     * @return self Same fixture instance for fluent configuration before `publish()`
     */
    public function withCoverageProvider(Closure $proveCoverage): self
    {
        $this->proveCoverage = $proveCoverage;

        return $this;
    }

    /**
     * @return AnalyticsVisitFixturePlan Underlying fixture plan (resolved to persisted user ids after `load()`)
     */
    public function plan(): AnalyticsVisitFixturePlan
    {
        return $this->currentPlan;
    }

    /**
     * @return ?int Default inclusive settled coverage moment configured at creation, or null
     */
    public function coveredThroughTs(): ?int
    {
        return $this->coveredThroughTs;
    }

    /**
     * Records a `buildGeneration` started while this fixture is live in the database.
     *
     * @param int $buildGeneration Positive build generation started on `AnalyticsVisitPublisher`
     */
    public function recordBuildGeneration(int $buildGeneration): void
    {
        if ($buildGeneration <= 0) {
            throw new InvalidArgumentException('buildGeneration must be a positive integer');
        }
        $this->recordedGenerations[$buildGeneration] = $buildGeneration;
    }

    /**
     * Evaluates the plan through `AnalyticsPresenceCalculator` and `AnalyticsVisitCalculator`.
     *
     * When called with no arguments, uses {@see self::$coveredThroughTs}; passing an explicit argument
     * (including `null`) evaluates at that coverage moment instead.
     *
     * @param ?int $coveredThroughTs Inclusive coverage moment override in Unix milliseconds, or null
     * @param array<mixed> $nodeOrder Empty for `[nodeA, nodeB]`, or a validated permutation
     * @param bool $reverseEvidence Whether to reverse connection and fact arrays before calculation
     * @return AnalyticsVisitFixtureResult Verified expectations and calculated timelines
     */
    public function calculate(
        ?int $coveredThroughTs = null,
        array $nodeOrder = [],
        bool $reverseEvidence = false,
    ): AnalyticsVisitFixtureResult {
        $effectiveCoverage = func_num_args() === 0 ? $this->coveredThroughTs : $coveredThroughTs;

        return AnalyticsVisitFixtureResult::calculate(
            plan: $this->currentPlan,
            coveredThroughTs: $effectiveCoverage,
            nodeOrder: $nodeOrder,
            reverseEvidence: $reverseEvidence,
        );
    }

    /**
     * Creates persisted users, writes real `.jsonl` files and loads them one by one via `AnalyticsJournalLoader`.
     *
     * Registers cleanup before the first side effect. On any failure, runs repeatable {@see self::cleanup()}
     * through {@see FixtureCleanup::run()} while preserving the original exception as the first failure.
     *
     * @param array<mixed> $nodeOrder Empty for `[nodeA, nodeB]`, or a validated permutation
     * @param ?Closure(string, string, int): void $beforeFile Optional external boundary callback `(nodeId, fileName, index)`
     * @param ?Closure(Closure(): mixed): mixed $asUsersOwner Optional `users` owner runner override
     * @param ?AnalyticsVisitFixtureWriter $writer Optional shared writer coordinator override
     * @param ?Closure(Closure(): void): void $registerCleanup Optional cleanup registrar override
     * @return array<string, AnalyticsJournalLoadOutcome> Verified loader outcomes keyed by `nodeId` in load order
     */
    public function load(
        array $nodeOrder = [],
        ?Closure $beforeFile = null,
        ?Closure $asUsersOwner = null,
        ?AnalyticsVisitFixtureWriter $writer = null,
        ?Closure $registerCleanup = null,
    ): array {
        if ($this->isLoaded || ($this->hasActiveEffects && !$this->cleanupCompleted)) {
            throw new LogicException('AnalyticsVisitFixture is already loaded; call cleanup() before reloading');
        }

        $validatedOrder = $this->initialPlan->validateNodeOrder($nodeOrder);
        if ($writer !== null) {
            $this->withWriter($writer);
        }
        if ($asUsersOwner !== null) {
            $this->asUsersOwner = $asUsersOwner;
        }
        if ($registerCleanup !== null) {
            $this->registerCleanup = $registerCleanup;
        }

        $usersRunner = $this->resolveUsersOwnerRunner();
        $this->assertPreparedEnvironment();

        $resetFromPreviousCycle = $this->cleanupCompleted;
        if ($resetFromPreviousCycle) {
            $this->resetOwnershipForFreshLoad();
        }

        $this->registerCleanupBeforeFirstEffect();
        $this->writer?->attach($this, $resetFromPreviousCycle);
        $this->fallbackWriterAgentId = ExecutionContext::currentAgentId();
        $this->hasActiveEffects = true;
        $this->cleanupCompleted = false;

        try {
            $this->captureInitialBuildGenerationAndDictionaries();
            $this->createFixtureUsers($usersRunner);

            foreach ($this->currentPlan->allSessionTokens() as $token) {
                $this->ownedSessionTokens[$token] = $token;
            }

            $filesByNode = $this->currentPlan->journalFiles($validatedOrder);
            FsPath::ensureDirectory($this->currentPlan->journalRoot, self::JOURNAL_DIRECTORY_MODE);
            FsPath::chmod($this->currentPlan->journalRoot, self::JOURNAL_DIRECTORY_MODE);
            foreach ($filesByNode as $nodeId => $fileSpec) {
                $nodeDirectory = $this->currentPlan->nodeJournalDirectoryPath($nodeId);
                FsPath::ensureDirectory($nodeDirectory, self::JOURNAL_DIRECTORY_MODE);
                FsPath::chmod($nodeDirectory, self::JOURNAL_DIRECTORY_MODE);
                FsPath::write($fileSpec['path'], implode("\n", $fileSpec['lines']) . "\n");
                FsPath::chmod($fileSpec['path'], AnalyticsJournalDirectory::FILE_MODE);
            }

            $loader = new AnalyticsJournalLoader(new AnalyticsStore());
            $outcomes = [];
            $fileIndex = 0;
            foreach ($filesByNode as $nodeId => $fileSpec) {
                if ($beforeFile !== null) {
                    $beforeFile($nodeId, $fileSpec['fileName'], $fileIndex);
                }

                $readLines = $this->readReadyFileLines($nodeId, $fileSpec['fileName']);
                $outcome = $loader->load($nodeId, $fileSpec['fileName'], $readLines);
                $this->verifyLoadedFileOutcome($nodeId, $fileSpec['fileName'], $fileSpec['recordCount'], $outcome);
                $outcomes[$nodeId] = $outcome;
                ++$fileIndex;
            }

            $this->collectOwnedRawIdentifiersOnPrimary();
            $this->isLoaded = true;

            return $outcomes;
        } catch (Throwable $failure) {
            FixtureCleanup::run(
                static fn () => throw $failure,
                $this->cleanup(...),
            );

            throw $failure;
        }
    }

    /**
     * Publishes loaded visit inputs under the single writer authority and binds expectations to published numbers.
     *
     * When `$coveredThroughTs` is omitted, uses {@see self::$coveredThroughTs}; passing an explicit second
     * argument (including `null`) publishes at that coverage moment instead.
     *
     * @param AnalyticsVisitAuthority $authority Single installed visit-writer authority for this database
     * @param ?int $coveredThroughTs Inclusive coverage moment in Unix milliseconds, or null
     * @param ?Closure(AnalyticsVisitStep, AnalyticsVisitPublisher): void $afterStep Optional external step-boundary hook
     * @param bool $cleanupOnFailure Whether to run `cleanup()` automatically when this call fails
     * @return AnalyticsVisitFixtureResult Verified independent expectations bound to `browserSessionId`, `visitNo` and `publishedGeneration`
     */
    public function publish(
        AnalyticsVisitAuthority $authority,
        ?int $coveredThroughTs = null,
        ?Closure $afterStep = null,
        bool $cleanupOnFailure = true,
    ): AnalyticsVisitFixtureResult {
        if (!$this->isLoaded) {
            throw new LogicException('AnalyticsVisitFixture must be loaded before calling publish()');
        }

        $effectiveCoverage = func_num_args() < 2 ? $this->coveredThroughTs : $coveredThroughTs;
        AnalyticsVisitFixturePlan::assertValidCoveredThrough($effectiveCoverage);
        $this->assertPreparedEnvironment();

        $writer = $this->ensureWriterForAuthority($authority);

        try {
            $publishedGeneration = $writer->publish($effectiveCoverage, $afterStep, $this->proveCoverage);

            return $writer->runAsVisitWriter(
                fn (): AnalyticsVisitFixtureResult => $this->bindVerifiedPublication($publishedGeneration, $effectiveCoverage),
            );
        } catch (Throwable $failure) {
            if ($cleanupOnFailure) {
                FixtureCleanup::run(
                    static fn () => throw $failure,
                    $this->cleanup(...),
                );
            }

            throw $failure;
        }
    }

    /**
     * Loads raw `.jsonl` facts, creates persisted users and publishes visits in one lifecycle call.
     *
     * Registers cleanup before the first effect; on any failure, cleans up all partial effects
     * via {@see FixtureCleanup::run()} while preserving the original exception first.
     *
     * @param AnalyticsVisitAuthority $authority Single installed visit-writer authority for this database
     * @param ?int $coveredThroughTs Inclusive coverage moment override, or omitted to use default coverage
     * @param array<mixed> $nodeOrder Empty for `[nodeA, nodeB]`, or a validated permutation
     * @param ?Closure(Closure(): mixed): mixed $asUsersOwner Optional `users` owner runner override
     * @param ?AnalyticsVisitFixtureWriter $writer Optional shared writer coordinator override
     * @param ?Closure(Closure(): void): void $registerCleanup Optional cleanup registrar override
     * @param ?Closure(string, string, int): void $beforeFile Optional external boundary callback before each journal file
     * @param ?Closure(AnalyticsVisitStep, AnalyticsVisitPublisher): void $afterStep Optional external boundary callback after each publisher step
     * @return AnalyticsVisitFixtureResult Verified expectations bound to published session ids, visit numbers and generation
     */
    public function prepareAndPublish(
        AnalyticsVisitAuthority $authority,
        ?int $coveredThroughTs = null,
        array $nodeOrder = [],
        ?Closure $asUsersOwner = null,
        ?AnalyticsVisitFixtureWriter $writer = null,
        ?Closure $registerCleanup = null,
        ?Closure $beforeFile = null,
        ?Closure $afterStep = null,
    ): AnalyticsVisitFixtureResult {
        $effectiveCoverage = func_num_args() < 2 ? $this->coveredThroughTs : $coveredThroughTs;
        AnalyticsVisitFixturePlan::assertValidCoveredThrough($effectiveCoverage);

        if ($writer !== null) {
            $this->withWriter($writer);
        }
        $this->ensureWriterForAuthority($authority);

        $this->load(
            nodeOrder: $nodeOrder,
            beforeFile: $beforeFile,
            asUsersOwner: $asUsersOwner,
            registerCleanup: $registerCleanup,
        );

        return $this->publish(
            authority: $authority,
            coveredThroughTs: $effectiveCoverage,
            afterStep: $afterStep,
            cleanupOnFailure: true,
        );
    }

    /**
     * Performs repeatable, idempotent targeted cleanup of this fixture's visit versions, raw rows, users and files.
     *
     * Preserves ownership metadata across failed and repeated calls so an interrupted cleanup can
     * be retried safely without touching neighboring fixtures, generation markers, `head`, `guard`,
     * `hilos_analytics_journal_progress`, `Hilos::$rt` or pre-existing shared dictionaries.
     */
    public function cleanup(): void
    {
        $writer = $this->writer;
        $writer?->beginCleanup();
        try {
            $hasAnalyticsTables = $this->canQueryPrimaryAnalyticsTables();
            if ($hasAnalyticsTables) {
                $this->collectOwnedRawIdentifiersOnPrimary();
            }

            $steps = [];
            if ($hasAnalyticsTables && Hilos::$db !== null && $this->hasMountedVisitCollections()) {
                $steps[] = function () use ($writer): void {
                    $deleteVisitVersions = function (): void {
                        $this->deleteOwnedVisitVersions();
                    };
                    if ($writer !== null) {
                        $writer->runAsVisitWriter($deleteVisitVersions);
                        return;
                    }
                    $this->runWithAgentId($this->fallbackWriterAgentId, $deleteVisitVersions);
                };
            }

            if ($hasAnalyticsTables) {
                $steps[] = function (): void {
                    $this->deleteOwnedRawAnalyticsRowsOnPrimary();
                };
            }

            if ($this->createdUserIds !== [] && Hilos::$db !== null && $this->isCollectionMounted(HilosDbContext::users)) {
                $steps[] = function (): void {
                    $this->deleteCreatedUsers();
                };
            }

            $steps[] = function (): void {
                FixtureCleanup::removeTree($this->currentPlan->journalRoot);
            };

            FixtureCleanup::run(...$steps);

            $this->isLoaded = false;
            $this->hasActiveEffects = false;
            $this->cleanupCompleted = true;
            $writer?->detach($this);
        } finally {
            $writer?->endCleanup();
        }
    }

    /**
     * @param list<array<string, string>> $maps Raw dictionary associative maps
     * @return list<string> Unique lowercase SHA-1 hex digests of canonical JSON encodings
     */
    private static function canonicalJsonHashes(array $maps): array
    {
        $hashes = [];
        foreach ($maps as $map) {
            if ($map === []) {
                continue;
            }
            $encoded = json_encode(AnalyticsCanonicalMap::sorted($map), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded !== false) {
                $hash = sha1($encoded);
                $hashes[$hash] = $hash;
            }
        }

        return array_values($hashes);
    }

    /**
     * @param string $table Dictionary table carrying `sha1_hash BINARY(20)`
     * @param list<string> $hashes Candidate 40-hex SHA-1 digests
     * @return list<string> Subset of `$hashes` not yet present in `$table`
     */
    private static function filterMissingBinaryHashes(string $table, array $hashes): array
    {
        if ($hashes === []) {
            return [];
        }
        $placeholders = self::unhexPlaceholders(count($hashes));
        $rows = Database::sql(
            "SELECT LOWER(HEX(`sha1_hash`)) AS `hash_hex` FROM `{$table}` WHERE `sha1_hash` IN ({$placeholders})",
            $hashes,
        )->rows();

        $existing = [];
        foreach ($rows as $row) {
            $existing[(string)$row['hash_hex']] = true;
        }

        $missing = [];
        foreach ($hashes as $hash) {
            if (!isset($existing[$hash])) {
                $missing[] = $hash;
            }
        }

        return $missing;
    }

    /**
     * @param string $table Dictionary table name
     * @param string $column Unique string column name
     * @param list<string> $values Candidate values
     * @return list<string> Subset of `$values` not yet present in `$table`
     */
    private static function filterMissingStringValues(string $table, string $column, array $values): array
    {
        if ($values === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $rows = Database::sql(
            "SELECT `{$column}` AS `val` FROM `{$table}` WHERE `{$column}` IN ({$placeholders})",
            $values,
        )->rows();

        $existing = [];
        foreach ($rows as $row) {
            $existing[(string)$row['val']] = true;
        }

        $missing = [];
        foreach ($values as $value) {
            if (!isset($existing[$value])) {
                $missing[] = $value;
            }
        }

        return $missing;
    }

    private static function unhexPlaceholders(int $count): string
    {
        return implode(', ', array_fill(0, $count, 'UNHEX(?)'));
    }

    private function resolveUsersOwnerRunner(): Closure
    {
        $runner = $this->asUsersOwner ?? $this->writer?->asUsersOwner();
        if ($runner === null) {
            throw new LogicException(
                'AnalyticsVisitFixture requires a users-owner callback runner via withUsersOwner(), withWriter() or load()',
            );
        }

        return $runner;
    }

    private function ensureWriterForAuthority(AnalyticsVisitAuthority $authority): AnalyticsVisitFixtureWriter
    {
        if ($this->writer !== null) {
            if ($this->writer->authority() !== $authority) {
                throw new InvalidArgumentException(
                    'AnalyticsVisitFixture must publish through the single AnalyticsVisitAuthority bound to its database writer',
                );
            }

            return $this->writer;
        }

        $this->writer = new AnalyticsVisitFixtureWriter(
            authority: $authority,
            asUsersOwner: $this->asUsersOwner,
            registerCleanup: $this->registerCleanup,
            writerAgentId: $this->fallbackWriterAgentId ?? ExecutionContext::currentAgentId(),
            proveCoverage: $this->proveCoverage,
        );
        if ($this->hasActiveEffects) {
            $this->writer->attach($this);
            foreach ($this->recordedGenerations as $generation) {
                $this->recordBuildGeneration($generation);
            }
        }

        return $this->writer;
    }

    private function registerCleanupBeforeFirstEffect(): void
    {
        if ($this->writer !== null) {
            $this->writer->ensureCleanupRegistered($this, $this->registerCleanup);
            $this->cleanupRegistered = true;
            return;
        }

        if ($this->cleanupRegistered || $this->registerCleanup === null) {
            return;
        }
        $this->cleanupRegistered = true;
        ($this->registerCleanup)($this->cleanup(...));
    }

    private function resetOwnershipForFreshLoad(): void
    {
        $this->currentPlan = $this->initialPlan;
        $this->initialHeadBuildGeneration = null;
        $this->createdUserIds = [];
        $this->ownedFileIds = [];
        $this->ownedRunEndIds = [];
        $this->ownedConnectionIds = [];
        $this->ownedSessionIds = [];
        $this->ownedSessionTokens = [];
        $this->recordedGenerations = [];
        $this->createdUserAgentHashes = [];
        $this->createdAcceptLanguageHashes = [];
        $this->createdPageNames = [];
        $this->createdActionNames = [];
        $this->createdPageParamsHashes = [];
        $this->createdPayloadHashes = [];
    }

    private function assertPreparedEnvironment(): void
    {
        if (Hilos::$db === null) {
            throw new LogicException('Hilos::$db must be mounted before loading or publishing AnalyticsVisitFixture');
        }

        $mounted = Hilos::$db->getMountedEntities();
        foreach (self::REQUIRED_MOUNTED_COLLECTIONS as $collectionKey) {
            if (!isset($mounted[$collectionKey])) {
                throw new LogicException("Required ORM collection '{$collectionKey}' is not mounted on Hilos::\$db");
            }
        }

        $this->onPrimaryConnection(static function (): void {
            $placeholders = implode(', ', array_fill(0, count(self::REQUIRED_TABLES), '?'));
            $rows = Database::sql(
                'SELECT `TABLE_NAME` AS `table_name` FROM `information_schema`.`TABLES`'
                . " WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN ({$placeholders})",
                self::REQUIRED_TABLES,
            )->rows();

            $present = [];
            foreach ($rows as $row) {
                if (isset($row['table_name']) && is_string($row['table_name'])) {
                    $present[$row['table_name']] = true;
                }
            }

            foreach (self::REQUIRED_TABLES as $requiredTable) {
                if (!isset($present[$requiredTable])) {
                    throw new LogicException("Required database table '{$requiredTable}' is missing; prepare schema before fixture load");
                }
            }
        });
    }

    private function canQueryPrimaryAnalyticsTables(): bool
    {
        if (!Database::isConnected(DatabaseConnectionDefaults::PRIMARY_INDEX)) {
            return false;
        }

        return $this->onPrimaryConnection(static function (): bool {
            $row = Database::sql(
                'SELECT 1 AS `ok` FROM `information_schema`.`TABLES`'
                . ' WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? LIMIT 1',
                ['hilos_analytics_journal_file'],
            )->row();

            return $row !== null;
        });
    }

    private function hasMountedVisitCollections(): bool
    {
        foreach (self::REQUIRED_MOUNTED_COLLECTIONS as $collectionKey) {
            if ($collectionKey === HilosDbContext::users) {
                continue;
            }
            if (!$this->isCollectionMounted($collectionKey)) {
                return false;
            }
        }

        return true;
    }

    private function isCollectionMounted(string $collectionKey): bool
    {
        if (Hilos::$db === null) {
            return false;
        }
        $mounted = Hilos::$db->getMountedEntities();

        return isset($mounted[$collectionKey]);
    }

    private function captureInitialBuildGenerationAndDictionaries(): void
    {
        if (Hilos::$db !== null && isset(Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID])) {
            $this->initialHeadBuildGeneration = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID]->buildGeneration;
        } else {
            $this->initialHeadBuildGeneration = 0;
        }

        $plan = $this->initialPlan;
        $userAgentHash = sha1($plan->userAgent);
        $acceptLanguageHash = sha1($plan->acceptLanguage);
        $pageNames = array_values(array_unique($plan->ownedPageNames()));
        $actionNames = array_values(array_unique($plan->ownedActionNames()));
        $pageParamsHashes = self::canonicalJsonHashes($plan->ownedPageParams());
        $payloadHashes = self::canonicalJsonHashes($plan->ownedPayloads());

        $this->onPrimaryConnection(function () use (
            $userAgentHash,
            $acceptLanguageHash,
            $pageNames,
            $actionNames,
            $pageParamsHashes,
            $payloadHashes,
        ): void {
            $this->createdUserAgentHashes = self::filterMissingBinaryHashes('hilos_analytics_user_agent', [$userAgentHash]);
            $this->createdAcceptLanguageHashes = self::filterMissingBinaryHashes('hilos_analytics_accept_language', [$acceptLanguageHash]);
            $this->createdPageNames = self::filterMissingStringValues('hilos_analytics_page', 'page_name', $pageNames);
            $this->createdActionNames = self::filterMissingStringValues('hilos_analytics_action_name', 'name', $actionNames);
            $this->createdPageParamsHashes = self::filterMissingBinaryHashes('hilos_analytics_page_params', $pageParamsHashes);
            $this->createdPayloadHashes = self::filterMissingBinaryHashes('hilos_analytics_payload_json', $payloadHashes);
        });

        $fingerprints = [];
        foreach ($this->createdUserAgentHashes as $hash) {
            $fingerprints[] = 'user_agent:' . $hash;
        }
        foreach ($this->createdAcceptLanguageHashes as $hash) {
            $fingerprints[] = 'accept_language:' . $hash;
        }
        foreach ($this->createdPageNames as $name) {
            $fingerprints[] = 'page:' . $name;
        }
        foreach ($this->createdActionNames as $name) {
            $fingerprints[] = 'action_name:' . $name;
        }
        foreach ($this->createdPageParamsHashes as $hash) {
            $fingerprints[] = 'page_params:' . $hash;
        }
        foreach ($this->createdPayloadHashes as $hash) {
            $fingerprints[] = 'payload_json:' . $hash;
        }

        $this->writer?->claimCreatedDictionaries($this, $fingerprints);
    }

    private function createFixtureUsers(Closure $usersRunner): void
    {
        $this->runUnderUsersOwner($usersRunner, function (): void {
            if (Hilos::$db === null) {
                throw new LogicException('Hilos::$db must be mounted to create fixture users');
            }

            $userA = Hilos::$db->users->actions->createWithName(
                $this->initialPlan->roleUserName(AnalyticsVisitFixturePlan::ROLE_USER_A),
            );
            $this->createdUserIds[] = $userA->id;

            $adminB = Hilos::$db->users->actions->createWithName(
                $this->initialPlan->roleUserName(AnalyticsVisitFixturePlan::ROLE_ADMIN_B),
            );
            $this->createdUserIds[] = $adminB->id;
            $adminB->actions->setAdmin(true);

            $this->currentPlan = $this->initialPlan->withResolvedUsers($userA->id, $adminB->id);
        });
    }

    private function deleteCreatedUsers(): void
    {
        $usersRunner = $this->resolveUsersOwnerRunner();
        $this->runUnderUsersOwner($usersRunner, function (): void {
            if (Hilos::$db === null) {
                return;
            }
            foreach ($this->createdUserIds as $userId) {
                if (isset(Hilos::$db->users[$userId])) {
                    Hilos::$db->users[$userId]->actions->delete();
                }
            }
        });
    }

    /**
     * @template T
     * @param Closure(Closure(): T): T $usersRunner Test-supplied runner executing under registered `users` owner
     * @param Closure(): T $operation User ORM mutation block
     * @return T Callback result
     */
    private function runUnderUsersOwner(Closure $usersRunner, Closure $operation): mixed
    {
        $previousAgentId = ExecutionContext::currentAgentId();
        $previousAcceptKey = ExecutionContext::currentAcceptKey();
        $preservedFrame = new ExecutionFrame(
            agentId: $previousAgentId,
            acceptKey: $previousAcceptKey,
            requestId: ExecutionContext::currentRequestId(),
        );
        try {
            return ExecutionContext::run($preservedFrame, static fn () => $usersRunner($operation));
        } finally {
            ExecutionContext::setCurrentAgentId($previousAgentId);
            ExecutionContext::setCurrentAcceptKey($previousAcceptKey);
        }
    }

    /**
     * @template T
     * @param ?string $agentId Agent identifier to execute under
     * @param Closure(): T $operation Callback to execute
     * @return T Callback result
     */
    private function runWithAgentId(?string $agentId, Closure $operation): mixed
    {
        $previousAgentId = ExecutionContext::currentAgentId();
        $previousAcceptKey = ExecutionContext::currentAcceptKey();
        $frame = new ExecutionFrame(
            agentId: $agentId,
            acceptKey: $previousAcceptKey,
            requestId: ExecutionContext::currentRequestId(),
        );
        try {
            return ExecutionContext::run($frame, $operation);
        } finally {
            ExecutionContext::setCurrentAgentId($previousAgentId);
            ExecutionContext::setCurrentAcceptKey($previousAcceptKey);
        }
    }

    /**
     * @return list<string> Whole lines read through `AnalyticsJournalDirectory::readPortion()`
     */
    private function readReadyFileLines(string $nodeId, string $fileName): array
    {
        $directory = new AnalyticsJournalDirectory($this->currentPlan->nodeJournalDirectoryPath($nodeId), $nodeId);
        $offset = 0;
        $lines = [];
        do {
            $portion = $directory->readPortion($fileName, $offset);
            if ($portion === null) {
                throw new LogicException("AnalyticsJournalDirectory returned null portion for {$nodeId}/{$fileName}");
            }
            if ($portion->passedOver !== 0) {
                throw new LogicException("Journal file {$nodeId}/{$fileName} unexpectedly passed over {$portion->passedOver} lines");
            }
            array_push($lines, ...$portion->lines);
            $offset = $portion->nextOffset;
        } while (!$portion->complete);

        return $lines;
    }

    private function verifyLoadedFileOutcome(
        string $nodeId,
        string $fileName,
        int $expectedRecordCount,
        AnalyticsJournalLoadOutcome $outcome,
    ): void {
        if ($outcome->alreadyLoaded) {
            throw new LogicException("Journal file {$nodeId}/{$fileName} was unexpectedly reported as alreadyLoaded");
        }
        if ($outcome->recordCount !== $expectedRecordCount) {
            throw new LogicException(
                "Journal file {$nodeId}/{$fileName} expected {$expectedRecordCount} records, loaded {$outcome->recordCount}",
            );
        }
        if ($outcome->skipped !== [] || $outcome->skippedCount() !== 0) {
            throw new LogicException(
                "Journal file {$nodeId}/{$fileName} skipped facts: " . json_encode($outcome->skipped),
            );
        }

        $this->onPrimaryConnection(function () use ($nodeId, $fileName, $expectedRecordCount): void {
            $receipt = Database::sql(
                'SELECT `id`, `record_count` FROM `hilos_analytics_journal_file` WHERE `node_id` = ? AND `file_name` = ? LIMIT 1',
                [$nodeId, $fileName],
            )->row();
            if ($receipt === null) {
                throw new LogicException("Missing journal file receipt for {$nodeId}/{$fileName}");
            }
            if ((int)$receipt['record_count'] !== $expectedRecordCount) {
                throw new LogicException(
                    "Receipt record_count mismatch for {$nodeId}/{$fileName}: expected {$expectedRecordCount}, got {$receipt['record_count']}",
                );
            }
            $fileId = (int)$receipt['id'];
            $this->ownedFileIds[$fileId] = $fileId;

            $lossCount = (int)Database::sql(
                'SELECT COUNT(*) AS `loss_count` FROM `hilos_analytics_loss` WHERE `node_id` = ?',
                [$nodeId],
            )->field('loss_count');
            if ($lossCount !== 0) {
                throw new LogicException("Unexpected {$lossCount} analytics loss rows recorded for fixture node {$nodeId}");
            }
        });

        $this->collectOwnedRawIdentifiersOnPrimary();
    }

    private function bindVerifiedPublication(int $publishedGeneration, ?int $coveredThroughTs): AnalyticsVisitFixtureResult
    {
        return Database::readSnapshot(
            DatabaseNames::PRIMARY,
            function () use ($publishedGeneration, $coveredThroughTs): AnalyticsVisitFixtureResult {
                if (Hilos::$db === null) {
                    throw new LogicException('Hilos::$db is not mounted during visit publication binding');
                }

                $head = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID] ?? null;
                if ($head === null
                    || $head->phase !== AnalyticsVisitPublisher::READY
                    || $head->publishedGeneration === null
                    || $head->publishedGeneration <= 0
                    || $head->coveredThroughTs !== $coveredThroughTs
                    || $head->throughLossId === null
                    || Hilos::$db->analyticsVisitSnapshots->publishedMarker($head) === null
                ) {
                    throw new LogicException('Published visit snapshot does not carry a ready marker matching requested coverage');
                }

                $effectiveGeneration = $head->publishedGeneration;
                if ($effectiveGeneration < $publishedGeneration) {
                    throw new LogicException('Published generation regressed below completed writer pass');
                }

                $browserSessionIds = [];
                foreach ($this->currentPlan->canonicalSessionTokensBySessionKey() as $sessionKey => $canonicalToken) {
                    $row = Database::sql(
                        'SELECT `id` FROM `hilos_analytics_browser_session` WHERE `session_token` = ? LIMIT 1',
                        [$canonicalToken],
                        index: DatabaseConnectionDefaults::PRIMARY_INDEX,
                    )->row();
                    if ($row === null || !isset($row['id']) || (int)$row['id'] <= 0) {
                        throw new LogicException("Missing persisted browser session row for fixture session {$sessionKey}");
                    }
                    $sessionId = (int)$row['id'];
                    $browserSessionIds[$sessionKey] = $sessionId;
                    $this->ownedSessionIds[$sessionId] = $sessionId;
                }

                $expected = AnalyticsVisitFixtureResult::calculate($this->currentPlan, $coveredThroughTs);
                $bound = $expected->bindPublishedVisits(
                    $effectiveGeneration,
                    $browserSessionIds,
                    Hilos::$db->analyticsVisitSnapshots,
                    Hilos::$db->analyticsVisitEvents,
                );

                foreach ($this->currentPlan->enabledSessionKeys() as $sessionKey) {
                    $sessionId = $browserSessionIds[$sessionKey];
                    $snapshot = Hilos::$db->analyticsVisitSnapshots->forSession($sessionId, $effectiveGeneration);
                    if ($snapshot === null) {
                        throw new LogicException("Missing visible visit snapshot for session {$sessionKey}");
                    }
                    $persistedVisitNumbers = [];
                    foreach (Hilos::$db->analyticsVisitRecords->forSnapshot($snapshot->id) as $record) {
                        $persistedVisitNumbers[] = $record->visitNo;
                    }
                    $expectedVisitNumbers = [];
                    foreach ($bound->visitsForSession($sessionKey) as $expectedVisit) {
                        if ($expectedVisit->visitNo !== null) {
                            $expectedVisitNumbers[] = $expectedVisit->visitNo;
                        }
                    }
                    sort($persistedVisitNumbers);
                    sort($expectedVisitNumbers);
                    if ($persistedVisitNumbers !== $expectedVisitNumbers) {
                        throw new LogicException("Published visit records for session {$sessionKey} do not match expected visit set");
                    }
                }

                return $bound;
            },
        );
    }

    private function collectOwnedRawIdentifiersOnPrimary(): void
    {
        $this->onPrimaryConnection(function (): void {
            $plan = $this->currentPlan;
            foreach ($plan->allSessionTokens() as $token) {
                $this->ownedSessionTokens[$token] = $token;
            }

            $nodeIds = $plan->nodeIds();
            $fileRows = Database::sql(
                'SELECT `id` FROM `hilos_analytics_journal_file` WHERE `node_id` IN (?, ?)',
                [$nodeIds[0], $nodeIds[1]],
            )->rows();
            foreach ($fileRows as $row) {
                $id = (int)$row['id'];
                if ($id > 0) {
                    $this->ownedFileIds[$id] = $id;
                }
            }

            $runEndRows = Database::sql(
                'SELECT `id` FROM `hilos_analytics_ws_run_end` WHERE `node_id` IN (?, ?)',
                [$nodeIds[0], $nodeIds[1]],
            )->rows();
            foreach ($runEndRows as $row) {
                $id = (int)$row['id'];
                if ($id > 0) {
                    $this->ownedRunEndIds[$id] = $id;
                }
            }

            $acceptKeys = $plan->ownedAcceptKeys();
            if ($acceptKeys !== []) {
                $placeholders = implode(', ', array_fill(0, count($acceptKeys), '?'));
                $connectionRows = Database::sql(
                    "SELECT `id`, `browser_session_id` FROM `hilos_analytics_ws_connection` WHERE `accept_key` IN ({$placeholders})",
                    $acceptKeys,
                )->rows();
                foreach ($connectionRows as $row) {
                    $connectionId = (int)$row['id'];
                    if ($connectionId > 0) {
                        $this->ownedConnectionIds[$connectionId] = $connectionId;
                    }
                    if ($row['browser_session_id'] !== null) {
                        $sessionId = (int)$row['browser_session_id'];
                        if ($sessionId > 0) {
                            $this->ownedSessionIds[$sessionId] = $sessionId;
                        }
                    }
                }
            }

            $tokens = array_values($this->ownedSessionTokens);
            if ($tokens !== []) {
                $placeholders = implode(', ', array_fill(0, count($tokens), '?'));
                $aliasRows = Database::sql(
                    'SELECT `old_token`, `new_token` FROM `hilos_analytics_browser_session_alias`'
                    . " WHERE `old_token` IN ({$placeholders}) OR `new_token` IN ({$placeholders})",
                    [...$tokens, ...$tokens],
                )->rows();
                foreach ($aliasRows as $row) {
                    $oldToken = (string)$row['old_token'];
                    $newToken = (string)$row['new_token'];
                    $this->ownedSessionTokens[$oldToken] = $oldToken;
                    $this->ownedSessionTokens[$newToken] = $newToken;
                }
            }

            $allTokens = array_values($this->ownedSessionTokens);
            if ($allTokens !== []) {
                $placeholders = implode(', ', array_fill(0, count($allTokens), '?'));
                $sessionRows = Database::sql(
                    "SELECT `id` FROM `hilos_analytics_browser_session` WHERE `session_token` IN ({$placeholders})",
                    $allTokens,
                )->rows();
                foreach ($sessionRows as $row) {
                    $sessionId = (int)$row['id'];
                    if ($sessionId > 0) {
                        $this->ownedSessionIds[$sessionId] = $sessionId;
                    }
                }
            }

            $fileIds = array_values($this->ownedFileIds);
            if ($fileIds !== []) {
                $placeholders = implode(', ', array_fill(0, count($fileIds), '?'));
                $inputRows = Database::sql(
                    'SELECT `browser_session_id`, `target_session_id` FROM `hilos_analytics_visit_input`'
                    . " WHERE `id` > 1 AND `file_id` IN ({$placeholders})",
                    $fileIds,
                )->rows();
                foreach ($inputRows as $row) {
                    if ($row['browser_session_id'] !== null) {
                        $sourceId = (int)$row['browser_session_id'];
                        if ($sourceId > 0) {
                            $this->ownedSessionIds[$sourceId] = $sourceId;
                        }
                    }
                    if ($row['target_session_id'] !== null) {
                        $targetId = (int)$row['target_session_id'];
                        if ($targetId > 0) {
                            $this->ownedSessionIds[$targetId] = $targetId;
                        }
                    }
                }
            }
        });
    }

    /**
     * @return list<int> Sorted positive build generations spanning this fixture's life through current head build
     */
    private function generationsToInspectForCleanup(): array
    {
        $generations = $this->recordedGenerations;
        if ($this->writer !== null) {
            foreach ($this->writer->generationsFor($this) as $generation) {
                if ($generation > 0) {
                    $generations[$generation] = $generation;
                }
            }
        }

        if (Hilos::$db !== null && isset(Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID])) {
            $currentBuild = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID]->buildGeneration;
            $firstCandidate = max(1, ($this->initialHeadBuildGeneration ?? 0) + 1);
            if ($generations !== []) {
                $firstCandidate = min($firstCandidate, min($generations));
            }
            for ($generation = $firstCandidate; $generation <= $currentBuild; ++$generation) {
                $generations[$generation] = $generation;
            }
        }

        $ordered = array_values($generations);
        sort($ordered);

        return $ordered;
    }

    private function deleteOwnedVisitVersions(): void
    {
        if (Hilos::$db === null || $this->ownedSessionIds === []) {
            return;
        }

        $generations = $this->generationsToInspectForCleanup();
        if ($generations === []) {
            return;
        }

        $snapshotsById = [];
        foreach ($this->ownedSessionIds as $sessionId) {
            if ($sessionId <= 0) {
                continue;
            }
            foreach ($generations as $generation) {
                $snapshot = Hilos::$db->analyticsVisitSnapshots->forSession($sessionId, $generation);
                if ($snapshot !== null) {
                    $snapshotsById[$snapshot->id] = $snapshot;
                }
            }
        }

        foreach ($snapshotsById as $snapshot) {
            foreach (Hilos::$db->analyticsVisitRecords->forSnapshot($snapshot->id) as $record) {
                foreach (Hilos::$db->analyticsVisitEvents->forRecord($record->id) as $event) {
                    $event->actions->delete();
                }
                foreach (Hilos::$db->analyticsVisitAnchors->forRecord($record->id) as $anchor) {
                    $anchor->actions->delete();
                }
                $record->actions->delete();
            }
            foreach (Hilos::$db->analyticsVisitHolds->forSnapshot($snapshot->id) as $hold) {
                $hold->actions->delete();
            }
            foreach (Hilos::$db->analyticsVisitUserTraces->forSnapshot($snapshot->id) as $trace) {
                $trace->actions->delete();
            }
            foreach (Hilos::$db->analyticsVisitSlices->forSnapshot($snapshot->id) as $slice) {
                $slice->actions->delete();
            }
            $snapshot->actions->delete();
        }
    }

    private function deleteOwnedRawAnalyticsRowsOnPrimary(): void
    {
        $this->onPrimaryConnection(function (): void {
            $plan = $this->currentPlan;
            $fileIds = array_values($this->ownedFileIds);
            if ($fileIds !== []) {
                $placeholders = implode(', ', array_fill(0, count($fileIds), '?'));
                Database::sql(
                    "DELETE FROM `hilos_analytics_visit_input` WHERE `id` > 1 AND `file_id` IN ({$placeholders})",
                    $fileIds,
                );
            }

            $actionKeys = $plan->ownedActionKeys();
            if ($actionKeys !== []) {
                $unhexPlaceholders = self::unhexPlaceholders(count($actionKeys));
                Database::sql(
                    "DELETE FROM `hilos_analytics_user_action_actor` WHERE `action_key` IN ({$unhexPlaceholders})",
                    $actionKeys,
                );
            }

            $pageKeys = $plan->ownedPageKeys();
            $openingKeys = $plan->ownedPageOpeningKeys();
            if ($pageKeys !== [] || $openingKeys !== []) {
                $predicates = [];
                $params = [];
                if ($pageKeys !== []) {
                    $predicates[] = '`page_key` IN (' . self::unhexPlaceholders(count($pageKeys)) . ')';
                    array_push($params, ...$pageKeys);
                }
                if ($openingKeys !== []) {
                    $predicates[] = '`page_opening_key` IN (' . self::unhexPlaceholders(count($openingKeys)) . ')';
                    array_push($params, ...$openingKeys);
                }
                Database::sql(
                    'DELETE FROM `hilos_analytics_page_view` WHERE ' . implode(' OR ', $predicates),
                    $params,
                );
            }

            $this->deleteOwnedPersonEvents($plan);
            $this->deleteOwnedConnectionsAndDependents($plan);
            $this->deleteOwnedBrowserSessionsAndAliases();

            $nodeIds = $plan->nodeIds();
            $runEndIds = array_values($this->ownedRunEndIds);
            if ($runEndIds !== []) {
                $placeholders = implode(', ', array_fill(0, count($runEndIds), '?'));
                Database::sql(
                    "DELETE FROM `hilos_analytics_ws_run_end` WHERE `node_id` IN (?, ?) OR `id` IN ({$placeholders})",
                    [$nodeIds[0], $nodeIds[1], ...$runEndIds],
                );
            } else {
                Database::sql(
                    'DELETE FROM `hilos_analytics_ws_run_end` WHERE `node_id` IN (?, ?)',
                    [$nodeIds[0], $nodeIds[1]],
                );
            }

            Database::sql(
                'DELETE FROM `hilos_analytics_loss` WHERE `node_id` IN (?, ?)',
                [$nodeIds[0], $nodeIds[1]],
            );

            if ($fileIds !== []) {
                $placeholders = implode(', ', array_fill(0, count($fileIds), '?'));
                Database::sql(
                    "DELETE FROM `hilos_analytics_journal_file` WHERE `node_id` IN (?, ?) OR `id` IN ({$placeholders})",
                    [$nodeIds[0], $nodeIds[1], ...$fileIds],
                );
            } else {
                Database::sql(
                    'DELETE FROM `hilos_analytics_journal_file` WHERE `node_id` IN (?, ?)',
                    [$nodeIds[0], $nodeIds[1]],
                );
            }

            $this->deleteUnreferencedCreatedDictionaries();
        });
    }

    private function deleteOwnedPersonEvents(AnalyticsVisitFixturePlan $plan): void
    {
        $predicates = [];
        $params = [];

        $sessionIds = array_values($this->ownedSessionIds);
        if ($sessionIds !== []) {
            $placeholders = implode(', ', array_fill(0, count($sessionIds), '?'));
            $predicates[] = "`browser_session_id` IN ({$placeholders})";
            array_push($params, ...$sessionIds);
        }

        $actionKeys = $plan->ownedActionKeys();
        if ($actionKeys !== []) {
            $predicates[] = '`action_key` IN (' . self::unhexPlaceholders(count($actionKeys)) . ')';
            array_push($params, ...$actionKeys);
        }

        $appSessionIds = $plan->ownedApplicationSessionIds();
        if ($appSessionIds !== [] && $this->createdUserIds !== []) {
            $appPlaceholders = implode(', ', array_fill(0, count($appSessionIds), '?'));
            $userPlaceholders = implode(', ', array_fill(0, count($this->createdUserIds), '?'));
            $predicates[] = "(`session_id` IN ({$appPlaceholders}) AND `user_id` IN ({$userPlaceholders}))";
            array_push($params, ...$appSessionIds, ...$this->createdUserIds);
        }

        if ($predicates === []) {
            return;
        }

        Database::sql(
            'DELETE FROM `hilos_analytics_person_event` WHERE ' . implode(' OR ', $predicates),
            $params,
        );
    }

    private function deleteOwnedConnectionsAndDependents(AnalyticsVisitFixturePlan $plan): void
    {
        $connectionIds = array_values($this->ownedConnectionIds);
        $entryKeys = $plan->ownedEntryKeys();
        if ($entryKeys !== [] || $connectionIds !== []) {
            $predicates = [];
            $params = [];
            if ($entryKeys !== []) {
                $predicates[] = '`entry_key` IN (' . self::unhexPlaceholders(count($entryKeys)) . ')';
                array_push($params, ...$entryKeys);
            }
            if ($connectionIds !== []) {
                $placeholders = implode(', ', array_fill(0, count($connectionIds), '?'));
                $predicates[] = "`ws_connection_id` IN ({$placeholders})";
                array_push($params, ...$connectionIds);
            }
            Database::sql(
                'DELETE FROM `hilos_analytics_browser_entry` WHERE ' . implode(' OR ', $predicates),
                $params,
            );
        }

        $actionKeys = $plan->ownedActionKeys();
        if ($actionKeys !== [] || $connectionIds !== []) {
            $predicates = [];
            $params = [];
            if ($actionKeys !== []) {
                $predicates[] = '`action_key` IN (' . self::unhexPlaceholders(count($actionKeys)) . ')';
                array_push($params, ...$actionKeys);
            }
            if ($connectionIds !== []) {
                $placeholders = implode(', ', array_fill(0, count($connectionIds), '?'));
                $predicates[] = "`ws_connection_id` IN ({$placeholders})";
                array_push($params, ...$connectionIds);
            }
            Database::sql(
                'DELETE FROM `hilos_analytics_user_action` WHERE ' . implode(' OR ', $predicates),
                $params,
            );
        }

        $pageKeys = $plan->ownedPageKeys();
        if ($pageKeys !== [] || $connectionIds !== []) {
            $predicates = [];
            $params = [];
            if ($pageKeys !== []) {
                $predicates[] = '`session_key` IN (' . self::unhexPlaceholders(count($pageKeys)) . ')';
                array_push($params, ...$pageKeys);
            }
            if ($connectionIds !== []) {
                $placeholders = implode(', ', array_fill(0, count($connectionIds), '?'));
                $predicates[] = "`ws_connection_id` IN ({$placeholders})";
                array_push($params, ...$connectionIds);
            }
            Database::sql(
                'DELETE FROM `hilos_analytics_page_session` WHERE ' . implode(' OR ', $predicates),
                $params,
            );
        }

        if ($connectionIds !== []) {
            $placeholders = implode(', ', array_fill(0, count($connectionIds), '?'));
            Database::sql(
                "DELETE FROM `hilos_analytics_ws_connection_ipv4_change` WHERE `ws_connection_id` IN ({$placeholders})",
                $connectionIds,
            );
            Database::sql(
                "DELETE FROM `hilos_analytics_ws_connection_ipv6_change` WHERE `ws_connection_id` IN ({$placeholders})",
                $connectionIds,
            );
        }

        $acceptKeys = $plan->ownedAcceptKeys();
        if ($acceptKeys !== [] || $connectionIds !== []) {
            $predicates = [];
            $params = [];
            if ($acceptKeys !== []) {
                $placeholders = implode(', ', array_fill(0, count($acceptKeys), '?'));
                $predicates[] = "`accept_key` IN ({$placeholders})";
                array_push($params, ...$acceptKeys);
            }
            if ($connectionIds !== []) {
                $placeholders = implode(', ', array_fill(0, count($connectionIds), '?'));
                $predicates[] = "`id` IN ({$placeholders})";
                array_push($params, ...$connectionIds);
            }
            Database::sql(
                'DELETE FROM `hilos_analytics_ws_connection` WHERE ' . implode(' OR ', $predicates),
                $params,
            );
        }
    }

    private function deleteOwnedBrowserSessionsAndAliases(): void
    {
        $tokens = array_values($this->ownedSessionTokens);
        if ($tokens !== []) {
            $placeholders = implode(', ', array_fill(0, count($tokens), '?'));
            Database::sql(
                'DELETE FROM `hilos_analytics_browser_session_alias`'
                . " WHERE `old_token` IN ({$placeholders}) OR `new_token` IN ({$placeholders})",
                [...$tokens, ...$tokens],
            );
        }

        $sessionIds = array_values($this->ownedSessionIds);
        if ($sessionIds !== []) {
            $placeholders = implode(', ', array_fill(0, count($sessionIds), '?'));
            Database::sql(
                "DELETE FROM `hilos_analytics_browser_session_user_agent_change` WHERE `browser_session_id` IN ({$placeholders})",
                $sessionIds,
            );
            Database::sql(
                "DELETE FROM `hilos_analytics_browser_session_accept_language_change` WHERE `browser_session_id` IN ({$placeholders})",
                $sessionIds,
            );
        }

        if ($sessionIds !== [] || $tokens !== []) {
            $predicates = [];
            $params = [];
            if ($sessionIds !== []) {
                $placeholders = implode(', ', array_fill(0, count($sessionIds), '?'));
                $predicates[] = "`id` IN ({$placeholders})";
                array_push($params, ...$sessionIds);
            }
            if ($tokens !== []) {
                $placeholders = implode(', ', array_fill(0, count($tokens), '?'));
                $predicates[] = "`session_token` IN ({$placeholders})";
                array_push($params, ...$tokens);
            }
            Database::sql(
                'DELETE FROM `hilos_analytics_browser_session` WHERE ' . implode(' OR ', $predicates),
                $params,
            );
        }
    }

    private function deleteUnreferencedCreatedDictionaries(): void
    {
        if ($this->createdUserAgentHashes !== []) {
            $placeholders = self::unhexPlaceholders(count($this->createdUserAgentHashes));
            Database::sql(
                'DELETE d FROM `hilos_analytics_user_agent` d'
                . " WHERE d.`sha1_hash` IN ({$placeholders})"
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_browser_session` r WHERE r.`current_user_agent_id` = d.`id`)'
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_browser_session_user_agent_change` r'
                . ' WHERE r.`old_user_agent_id` = d.`id` OR r.`new_user_agent_id` = d.`id`)'
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_api_request` r WHERE r.`user_agent_id` = d.`id`)',
                $this->createdUserAgentHashes,
            );
        }

        if ($this->createdAcceptLanguageHashes !== []) {
            $placeholders = self::unhexPlaceholders(count($this->createdAcceptLanguageHashes));
            Database::sql(
                'DELETE d FROM `hilos_analytics_accept_language` d'
                . " WHERE d.`sha1_hash` IN ({$placeholders})"
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_browser_session` r WHERE r.`current_accept_language_id` = d.`id`)'
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_browser_session_accept_language_change` r'
                . ' WHERE r.`old_accept_language_id` = d.`id` OR r.`new_accept_language_id` = d.`id`)'
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_api_request` r WHERE r.`accept_language_id` = d.`id`)',
                $this->createdAcceptLanguageHashes,
            );
        }

        if ($this->createdPageNames !== []) {
            $placeholders = implode(', ', array_fill(0, count($this->createdPageNames), '?'));
            Database::sql(
                'DELETE d FROM `hilos_analytics_page` d'
                . " WHERE d.`page_name` IN ({$placeholders})"
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_page_session` r WHERE r.`page_id` = d.`id`)'
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_person_event` r WHERE r.`page_id` = d.`id`)',
                $this->createdPageNames,
            );
        }

        if ($this->createdActionNames !== []) {
            $placeholders = implode(', ', array_fill(0, count($this->createdActionNames), '?'));
            Database::sql(
                'DELETE d FROM `hilos_analytics_action_name` d'
                . " WHERE d.`name` IN ({$placeholders})"
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_user_action` r WHERE r.`action_name_id` = d.`id`)'
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_person_event` r WHERE r.`action_name_id` = d.`id`)',
                $this->createdActionNames,
            );
        }

        if ($this->createdPageParamsHashes !== []) {
            $placeholders = self::unhexPlaceholders(count($this->createdPageParamsHashes));
            Database::sql(
                'DELETE d FROM `hilos_analytics_page_params` d'
                . " WHERE d.`sha1_hash` IN ({$placeholders})"
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_page_session` r WHERE r.`page_params_id` = d.`id`)'
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_page_view` r WHERE r.`page_params_id` = d.`id`)'
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_person_event` r WHERE r.`page_params_id` = d.`id`)'
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_api_request` r WHERE r.`params_json_id` = d.`id`)',
                $this->createdPageParamsHashes,
            );
        }

        if ($this->createdPayloadHashes !== []) {
            $placeholders = self::unhexPlaceholders(count($this->createdPayloadHashes));
            Database::sql(
                'DELETE d FROM `hilos_analytics_payload_json` d'
                . " WHERE d.`sha1_hash` IN ({$placeholders})"
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_user_action` r WHERE r.`payload_json_id` = d.`id`)'
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_agent_user_action` r WHERE r.`payload_json_id` = d.`id`)'
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_agent_system_signal` r WHERE r.`payload_json_id` = d.`id`)'
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_agent_cron_signal` r WHERE r.`payload_json_id` = d.`id`)'
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_worker_system_signal` r WHERE r.`payload_json_id` = d.`id`)'
                . ' AND NOT EXISTS (SELECT 1 FROM `hilos_analytics_api_agent_action` r WHERE r.`payload_json_id` = d.`id`)',
                $this->createdPayloadHashes,
            );
        }
    }

    /**
     * @template T
     * @param Closure(): T $callback Operation running against `PRIMARY_INDEX`
     * @return T Callback result
     */
    private function onPrimaryConnection(Closure $callback): mixed
    {
        $previousIndex = Database::getCurrentIndex();
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        try {
            return $callback();
        } finally {
            Database::useConnection($previousIndex);
        }
    }
}
