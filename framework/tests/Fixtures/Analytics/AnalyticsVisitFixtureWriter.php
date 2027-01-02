<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Analytics;

use Closure;
use Hilos\Core\Analytics\AnalyticsJournalProgress;
use Hilos\Core\Analytics\AnalyticsVisitAuthority;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Core\Analytics\AnalyticsVisitStep;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Item\AnalyticsVisitHead as EntityAnalyticsVisitHead;
use Hilos\Hilos;
use LogicException;

/**
 * Per-database single-writer coordinator for {@see AnalyticsVisitFixture} instances.
 *
 * Holds the sole installed {@see AnalyticsVisitAuthority} for one dedicated test database,
 * prevents overlapping publication passes and cleanups, and records every started
 * `buildGeneration` before the first step across all attached live fixtures without static
 * properties or runtime state.
 */
final class AnalyticsVisitFixtureWriter
{
    private readonly AnalyticsVisitAuthority $authority;
    private readonly ?Closure $asUsersOwner;
    private readonly ?Closure $registerCleanup;
    private readonly ?string $writerAgentId;
    private readonly ?Closure $proveCoverage;

    /** @var array<int, AnalyticsVisitFixture> Live fixtures attached to this database writer */
    private array $liveFixtures = [];

    /** @var array<int, array<int, int>> Recorded build generations by fixture object id */
    private array $generationsByFixture = [];

    /** @var array<string, int> Newly created dictionary fingerprints mapped to owning fixture object id */
    private array $createdDictionaryOwners = [];

    /** @var array<int, true> Fixture object ids whose cleanup hook was already registered */
    private array $registeredCleanupIds = [];

    private bool $passInProgress = false;
    private bool $cleanupInProgress = false;

    /**
     * @param AnalyticsVisitAuthority $authority Installed single visit writer authority for this database
     * @param ?Closure(Closure(): mixed): mixed $asUsersOwner Runner executing user mutations under the `users` owner
     * @param ?Closure(Closure(): void): void $registerCleanup Optional test-harness cleanup registrar called before first effect
     * @param ?string $writerAgentId Explicit visit-writer agent id, or current execution agent when null
     * @param ?Closure(?int): void $proveCoverage Optional external callback proving journal coverage through `coveredThroughTs`
     */
    public function __construct(
        AnalyticsVisitAuthority $authority,
        ?Closure $asUsersOwner = null,
        ?Closure $registerCleanup = null,
        ?string $writerAgentId = null,
        ?Closure $proveCoverage = null,
    ) {
        $this->authority = $authority;
        $this->asUsersOwner = $asUsersOwner;
        $this->registerCleanup = $registerCleanup;
        $this->writerAgentId = $writerAgentId ?? ExecutionContext::currentAgentId();
        $this->proveCoverage = $proveCoverage;
    }

    /**
     * @return AnalyticsVisitAuthority Single installed visit-writer authority for this database
     */
    public function authority(): AnalyticsVisitAuthority
    {
        return $this->authority;
    }

    /**
     * @return ?Closure(Closure(): mixed): mixed Configured users-owner callback runner, or null
     */
    public function asUsersOwner(): ?Closure
    {
        return $this->asUsersOwner;
    }

    /**
     * @return ?Closure(?int): void Configured external coverage-proving callback, or null
     */
    public function proveCoverage(): ?Closure
    {
        return $this->proveCoverage;
    }

    /**
     * Registers a fixture's repeatable cleanup callback before its first side effect.
     *
     * @param AnalyticsVisitFixture $fixture Fixture about to mutate disk or database
     * @param ?Closure(Closure(): void): void $registerCleanup Override registrar, or writer default when null
     */
    public function ensureCleanupRegistered(AnalyticsVisitFixture $fixture, ?Closure $registerCleanup = null): void
    {
        $registrar = $registerCleanup ?? $this->registerCleanup;
        if ($registrar === null) {
            return;
        }

        $fixtureId = spl_object_id($fixture);
        if (isset($this->registeredCleanupIds[$fixtureId])) {
            return;
        }
        $this->registeredCleanupIds[$fixtureId] = true;
        $registrar($fixture->cleanup(...));
    }

    /**
     * Attaches a fixture as a live set in this database before its first effect.
     *
     * @param AnalyticsVisitFixture $fixture Fixture entering active database lifecycle
     * @param bool $resetGenerations Whether to clear recorded generations from a previous completed lifecycle
     */
    public function attach(AnalyticsVisitFixture $fixture, bool $resetGenerations = false): void
    {
        $this->assertNoActiveOperation('attach a visit fixture');
        $fixtureId = spl_object_id($fixture);
        $this->liveFixtures[$fixtureId] = $fixture;
        if ($resetGenerations || !isset($this->generationsByFixture[$fixtureId])) {
            $this->generationsByFixture[$fixtureId] = [];
        }
    }

    /**
     * Detaches a fixture once its full cleanup has completed while preserving its generation history for repeat cleanup.
     *
     * @param AnalyticsVisitFixture $fixture Cleaned-up fixture
     */
    public function detach(AnalyticsVisitFixture $fixture): void
    {
        $fixtureId = spl_object_id($fixture);
        unset($this->liveFixtures[$fixtureId]);
        $this->releaseCreatedDictionaries($fixture);
    }

    /**
     * Claims exclusive ownership over brand-new dictionary entries that did not pre-exist in the database.
     *
     * @param AnalyticsVisitFixture $fixture Fixture about to create the listed dictionary entries
     * @param list<string> $fingerprints Canonical dictionary fingerprints absent before load
     */
    public function claimCreatedDictionaries(AnalyticsVisitFixture $fixture, array $fingerprints): void
    {
        $fixtureId = spl_object_id($fixture);
        foreach ($fingerprints as $fingerprint) {
            $existingOwner = $this->createdDictionaryOwners[$fingerprint] ?? null;
            if ($existingOwner !== null && $existingOwner !== $fixtureId) {
                throw new LogicException(
                    "Concurrent fixtures cannot co-own newly created dictionary value ({$fingerprint}); prepare shared values beforehand",
                );
            }
        }
        foreach ($fingerprints as $fingerprint) {
            $this->createdDictionaryOwners[$fingerprint] = $fixtureId;
        }
    }

    /**
     * Releases newly created dictionary claims held by a fixture.
     *
     * @param AnalyticsVisitFixture $fixture Fixture releasing its dictionary claims
     */
    public function releaseCreatedDictionaries(AnalyticsVisitFixture $fixture): void
    {
        $fixtureId = spl_object_id($fixture);
        foreach ($this->createdDictionaryOwners as $fingerprint => $ownerId) {
            if ($ownerId === $fixtureId) {
                unset($this->createdDictionaryOwners[$fingerprint]);
            }
        }
    }

    /**
     * @param AnalyticsVisitFixture $fixture Target fixture
     * @return list<int> Unique positive build generations recorded during the fixture's lifetime
     */
    public function generationsFor(AnalyticsVisitFixture $fixture): array
    {
        $generations = array_values($this->generationsByFixture[spl_object_id($fixture)] ?? []);
        sort($generations);

        return $generations;
    }

    /**
     * Enters a non-overlapping cleanup section.
     */
    public function beginCleanup(): void
    {
        $this->assertNoActiveOperation('clean up a visit fixture');
        $this->cleanupInProgress = true;
    }

    /**
     * Exits the current cleanup section.
     */
    public function endCleanup(): void
    {
        $this->cleanupInProgress = false;
    }

    /**
     * Executes a callback under the visit writer's execution frame and restores the previous context in `finally`.
     *
     * @template T
     * @param Closure(): T $operation Callback performing visit ORM reads or writes
     * @return T Callback result
     */
    public function runAsVisitWriter(Closure $operation): mixed
    {
        $previousAgentId = ExecutionContext::currentAgentId();
        $previousAcceptKey = ExecutionContext::currentAcceptKey();
        $frame = new ExecutionFrame(
            agentId: $this->writerAgentId,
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
     * Runs one complete publication pass for all loaded sets in this database.
     *
     * Refuses to move `coveredThroughTs` backwards under an existing usable publication, proves
     * coverage through the external coverage callback (or verifies matching proven coverage when
     * none is configured), and records `buildGeneration` for every attached live fixture immediately
     * after `start()` and before the first `step()`.
     *
     * @param ?int $coveredThroughTs Inclusive settled coverage moment in Unix milliseconds, or null
     * @param ?Closure(AnalyticsVisitStep, AnalyticsVisitPublisher): void $afterStep Optional external step-boundary hook
     * @param ?Closure(?int): void $proveCoverage Override coverage-proving callback, or writer default when null
     * @return int Accepted `publishedGeneration` confirmed in a consistent primary snapshot
     */
    public function publish(
        ?int $coveredThroughTs = null,
        ?Closure $afterStep = null,
        ?Closure $proveCoverage = null,
    ): int {
        AnalyticsVisitFixturePlan::assertValidCoveredThrough($coveredThroughTs);
        $this->assertNoActiveOperation('start a visit publication pass');
        $this->passInProgress = true;

        try {
            return $this->runAsVisitWriter(function () use ($coveredThroughTs, $afterStep, $proveCoverage): int {
                $this->prepareCoverageForPass($coveredThroughTs, $proveCoverage);

                $pass = AnalyticsVisitPublisher::start($this->authority);
                $this->recordGenerationForLiveFixtures($pass->buildGeneration);

                do {
                    $step = $pass->step();
                    if (Database::hasOpenTransactions()) {
                        throw new LogicException('AnalyticsVisitPublisher step left an open database transaction');
                    }
                    if ($afterStep !== null) {
                        $afterStep($step, $pass);
                    }
                } while ($step === AnalyticsVisitStep::More || $step === AnalyticsVisitStep::Published);

                if ($step !== AnalyticsVisitStep::Finished) {
                    throw new LogicException("AnalyticsVisitPublisher ended with {$step->name}; expected Finished");
                }

                return Database::readSnapshot(DatabaseNames::PRIMARY, static function () use ($coveredThroughTs): int {
                    if (Hilos::$db === null) {
                        throw new LogicException('Hilos::$db is not mounted during publication verification');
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
                        throw new LogicException('Visit publication completed without a valid ready marker');
                    }

                    return $head->publishedGeneration;
                });
            });
        } finally {
            $this->passInProgress = false;
        }
    }

    /**
     * @param ?int $coveredThroughTs Requested inclusive coverage moment in Unix milliseconds, or null
     * @param ?Closure(?int): void $proveCoverageOverride Optional per-call coverage-proving callback
     */
    private function prepareCoverageForPass(?int $coveredThroughTs, ?Closure $proveCoverageOverride): void
    {
        $coverageProvider = $proveCoverageOverride ?? $this->proveCoverage;
        $state = Database::readSnapshot(DatabaseNames::PRIMARY, static function () use ($coverageProvider): array {
            if (Hilos::$db === null) {
                throw new LogicException('Hilos::$db is not mounted during publication verification');
            }
            $head = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID] ?? null;
            $marker = $head === null ? null : Hilos::$db->analyticsVisitSnapshots->publishedMarker($head);

            return [
                'hasMarker' => $marker !== null,
                'publishedCoverage' => $marker === null ? null : $head->coveredThroughTs,
                'provenCoverage' => $coverageProvider === null ? AnalyticsJournalProgress::capture()->coveredThroughTs : null,
            ];
        });

        $publishedCoverage = $state['publishedCoverage'];
        if ($state['hasMarker']
            && $publishedCoverage !== null
            && ($coveredThroughTs === null || $coveredThroughTs < $publishedCoverage)
        ) {
            throw new InvalidArgumentException(
                'coveredThroughTs cannot move backwards below an already published coverage moment',
            );
        }

        if ($coverageProvider !== null) {
            $coverageProvider($coveredThroughTs);
            return;
        }

        if ($state['provenCoverage'] !== $coveredThroughTs) {
            throw new LogicException(
                'AnalyticsVisitFixtureWriter requires a coverage provider or matching proven journal coverage before publish()',
            );
        }
    }

    private function recordGenerationForLiveFixtures(int $buildGeneration): void
    {
        if ($buildGeneration <= 0) {
            return;
        }
        foreach ($this->liveFixtures as $fixtureId => $fixture) {
            $this->generationsByFixture[$fixtureId][$buildGeneration] = $buildGeneration;
            $fixture->recordBuildGeneration($buildGeneration);
        }
    }

    private function assertNoActiveOperation(string $attemptedAction): void
    {
        if ($this->passInProgress) {
            throw new LogicException("Cannot {$attemptedAction} while a visit publication pass is in progress");
        }
        if ($this->cleanupInProgress) {
            throw new LogicException("Cannot {$attemptedAction} while a visit fixture cleanup is in progress");
        }
    }
}
