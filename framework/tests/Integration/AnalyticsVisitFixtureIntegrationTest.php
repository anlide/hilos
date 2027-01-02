<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Core\Analytics\AnalyticsCanonicalMap;
use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsSectionReader;
use Hilos\Core\Analytics\AnalyticsVisitAuthority;
use Hilos\Core\Analytics\AnalyticsVisitEnd;
use Hilos\Core\Analytics\AnalyticsVisitInputBatch;
use Hilos\Core\Analytics\AnalyticsVisitPublication;
use Hilos\Core\Analytics\AnalyticsVisitPublicationReader;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Core\Analytics\AnalyticsVisitStep;
use Hilos\Core\Analytics\AnalyticsWindowOrder;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceOperations;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Entity\Item\AnalyticsVisitHead as EntityAnalyticsVisitHead;
use Hilos\Database\Object\Item\AnalyticsVisitRecord as ObjectAnalyticsVisitRecord;
use Hilos\Database\Schema\Schema;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Tests\Fixtures\Analytics\AnalyticsVisitFixture;
use Hilos\Tests\Fixtures\Analytics\AnalyticsVisitFixtureExpectedEvent;
use Hilos\Tests\Fixtures\Analytics\AnalyticsVisitFixtureExpectedVisit;
use Hilos\Tests\Fixtures\Analytics\AnalyticsVisitFixturePlan;
use Hilos\Tests\Fixtures\Analytics\AnalyticsVisitFixtureResult;
use Hilos\Tests\Fixtures\Analytics\AnalyticsVisitFixtureWriter;
use Hilos\Tests\Fixtures\FixtureCleanup;
use LogicException;
use RuntimeException;

/**
 * Integration coverage for {@see AnalyticsVisitFixture} loading, publication and targeted cleanup.
 */
final class AnalyticsVisitFixtureIntegrationTest extends AnalyticsVisitWriterIntegrationTestCase
{
    /** Registered owner of `HilosDbContext::users` from {@see FrameworkIntegrationTestCase}. */
    private const string USERS_OWNER_AGENT_ID = 'framework-test-agent';

    /** @var list<Closure(): void> Repeatable fixture cleanup callbacks registered before first effect */
    private array $registeredCleanups = [];

    /**
     * Verifies two concurrent sets in one dedicated database share coverage, clean up one set without residue,
     * preserve shared pre-seeded dictionaries and publish subsequent new input after max `input id` removal.
     */
    public function testTwoConcurrentFixturesShareCoverageCleanUpOneWithoutResidueAndPublishSubsequentInput(): void
    {
        $baseTs = 1_772_000_000_000;
        $sharedCoverage = $baseTs + 360_000;
        $authority = self::writer();
        $writer = $this->createFixtureWriter($authority);

        $keptFixture = $this->bindFixture(AnalyticsVisitFixture::create($baseTs, $sharedCoverage), $writer);
        $removedFixture = $this->bindFixture(AnalyticsVisitFixture::create($baseTs + 15_000, $sharedCoverage), $writer);

        $keptInitialPlan = $keptFixture->plan();
        $removedInitialPlan = $removedFixture->plan();
        $this->assertNotSame($keptFixture, $removedFixture);
        $this->assertNotSame($keptInitialPlan->scope, $removedInitialPlan->scope);

        $sharedEnvPageName = 'preseeded_shared_env_page';
        $preseededAcceptLanguage = $removedInitialPlan->acceptLanguage;
        $preseededAcceptLanguageHash = sha1($preseededAcceptLanguage);
        Database::sql(
            'INSERT INTO `hilos_analytics_page` (`page_name`, `created_ts`) VALUES (?, ?)',
            [$sharedEnvPageName, $baseTs],
        );
        Database::sql(
            'INSERT INTO `hilos_analytics_accept_language` (`sha1_hash`, `value`, `created_ts`) VALUES (UNHEX(?), ?, ?)',
            [$preseededAcceptLanguageHash, $preseededAcceptLanguage, $baseTs],
        );

        $keptLoadOutcomes = $keptFixture->load();
        $removedLoadOutcomes = $removedFixture->load();
        $this->assertSame(self::WRITER, ExecutionContext::currentAgentId());

        $keptPlan = $keptFixture->plan();
        $removedPlan = $removedFixture->plan();
        $this->assertFileExists($keptPlan->nodeJournalFilePath($keptPlan->nodeA));
        $this->assertFileExists($keptPlan->nodeJournalFilePath($keptPlan->nodeB));
        $this->assertFileExists($removedPlan->nodeJournalFilePath($removedPlan->nodeA));
        $this->assertFileExists($removedPlan->nodeJournalFilePath($removedPlan->nodeB));

        $allUserIds = [
            $keptPlan->userAId,
            $keptPlan->adminBId,
            $removedPlan->userAId,
            $removedPlan->adminBId,
        ];
        $this->assertCount(4, array_unique($allUserIds));
        foreach ($allUserIds as $userId) {
            $this->assertArrayHasKey($userId, Hilos::$db->users);
        }
        $this->assertFalse(Hilos::$db->users[$keptPlan->userAId]->admin);
        $this->assertTrue(Hilos::$db->users[$keptPlan->adminBId]->admin);
        $this->assertFalse(Hilos::$db->users[$removedPlan->userAId]->admin);
        $this->assertTrue(Hilos::$db->users[$removedPlan->adminBId]->admin);

        $this->assertSame([], array_intersect($keptPlan->nodeIds(), $removedPlan->nodeIds()));
        $this->assertSame([], array_intersect($keptPlan->allSessionTokens(), $removedPlan->allSessionTokens()));
        $this->assertSame([], array_intersect($keptPlan->ownedAcceptKeys(), $removedPlan->ownedAcceptKeys()));
        $this->assertSame([], array_intersect($keptPlan->ownedEntryKeys(), $removedPlan->ownedEntryKeys()));
        $this->assertSame([], array_intersect($keptPlan->ownedPageKeys(), $removedPlan->ownedPageKeys()));
        $this->assertSame([], array_intersect($keptPlan->ownedPageOpeningKeys(), $removedPlan->ownedPageOpeningKeys()));
        $this->assertSame([], array_intersect($keptPlan->ownedActionKeys(), $removedPlan->ownedActionKeys()));

        $keptPublished = $keptFixture->publish($authority, $sharedCoverage);
        $removedPublished = $removedFixture->publish($authority, $sharedCoverage);
        $this->assertSame($keptPublished->publishedGeneration, $removedPublished->publishedGeneration);

        $allSessionIds = [
            ...array_values($keptPublished->browserSessionIds),
            ...array_values($removedPublished->browserSessionIds),
        ];
        $this->assertCount(4, array_unique($allSessionIds));

        $keptVisitNos = array_map(static fn (AnalyticsVisitFixtureExpectedVisit $visit): ?int => $visit->visitNo, $keptPublished->visits);
        $removedVisitNos = array_map(static fn (AnalyticsVisitFixtureExpectedVisit $visit): ?int => $visit->visitNo, $removedPublished->visits);
        $this->assertCount(8, $keptVisitNos);
        $this->assertCount(8, $removedVisitNos);
        $this->assertCount(16, array_unique([...$keptVisitNos, ...$removedVisitNos]));

        $reader = new AnalyticsSectionReader();
        $this->assertPublishedMatchesExpectationsAndReader($keptPublished, $keptFixture->calculate($sharedCoverage), $reader);
        $this->assertPublishedMatchesExpectationsAndReader($removedPublished, $removedFixture->calculate($sharedCoverage), $reader);

        $headBeforeCleanup = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID];
        $markerBeforeCleanup = Hilos::$db->analyticsVisitSnapshots->publishedMarker($headBeforeCleanup);
        $this->assertNotNull($markerBeforeCleanup);
        $this->assertSame(0, $markerBeforeCleanup->cubeSliceCount);
        $keptSliceCountsBeforeCleanup = $this->assertPublishedVisitSlices($keptPublished);
        $removedSliceCountsBeforeCleanup = $this->assertPublishedVisitSlices($removedPublished);
        $removedSnapshotIds = array_keys($removedSliceCountsBeforeCleanup);
        $this->assertSame([], array_intersect(array_keys($keptSliceCountsBeforeCleanup), $removedSnapshotIds));
        $removedMaxInputId = max(
            $removedLoadOutcomes[$removedPlan->nodeA]->visitInputId ?? 0,
            $removedLoadOutcomes[$removedPlan->nodeB]->visitInputId ?? 0,
        );
        $this->assertSame($removedMaxInputId, $headBeforeCleanup->throughInputId);

        $removedFixture->cleanup();
        $this->assertSame(self::WRITER, ExecutionContext::currentAgentId());

        $this->assertFixtureCompletelyAbsent(
            $removedPlan,
            [$removedPlan->userAId, $removedPlan->adminBId],
            array_values($removedPublished->browserSessionIds),
            array_values(array_filter($removedVisitNos, 'is_int')),
            [$preseededAcceptLanguageHash],
            $removedSnapshotIds,
        );

        $this->assertSame(
            1,
            (int)Database::sql(
                'SELECT COUNT(*) AS `c` FROM `hilos_analytics_page` WHERE `page_name` = ?',
                [$sharedEnvPageName],
            )->field('c'),
        );
        $this->assertSame(
            1,
            (int)Database::sql(
                'SELECT COUNT(*) AS `c` FROM `hilos_analytics_accept_language` WHERE `sha1_hash` = UNHEX(?)',
                [$preseededAcceptLanguageHash],
            )->field('c'),
        );

        $guardRow = Database::sql('SELECT `id`, `kind` FROM `hilos_analytics_visit_input` WHERE `id` = 1')->row();
        $this->assertNotNull($guardRow);
        $this->assertSame('guard', $guardRow['kind']);

        $headAfterCleanup = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID];
        $markerAfterCleanup = Hilos::$db->analyticsVisitSnapshots->publishedMarker($headAfterCleanup);
        $this->assertNotNull($markerAfterCleanup);
        $this->assertSame($markerBeforeCleanup->id, $markerAfterCleanup->id);
        $this->assertSame(0, $markerAfterCleanup->cubeSliceCount);
        $this->assertSame($headBeforeCleanup->publishedGeneration, $headAfterCleanup->publishedGeneration);
        $this->assertSame($headBeforeCleanup->throughInputId, $headAfterCleanup->throughInputId);
        $this->assertSame($sharedCoverage, $headAfterCleanup->coveredThroughTs);
        $this->assertSame(0, $headAfterCleanup->throughLossId);
        $this->assertSame($headBeforeCleanup->nextVisitNo, $headAfterCleanup->nextVisitNo);

        $maxRemainingInputId = (int)Database::sql('SELECT MAX(`id`) AS `max_id` FROM `hilos_analytics_visit_input`')->field('max_id');
        $this->assertLessThan($headAfterCleanup->throughInputId, $maxRemainingInputId);

        $this->assertFileExists($keptPlan->nodeJournalFilePath($keptPlan->nodeA));
        $this->assertFileExists($keptPlan->nodeJournalFilePath($keptPlan->nodeB));
        $this->assertArrayHasKey($keptPlan->userAId, Hilos::$db->users);
        $this->assertArrayHasKey($keptPlan->adminBId, Hilos::$db->users);
        $this->assertPublishedMatchesExpectationsAndReader($keptPublished, $keptFixture->calculate($sharedCoverage), $reader);
        $this->assertSame($keptSliceCountsBeforeCleanup, $this->assertPublishedVisitSlices($keptPublished));
        $this->assertNotNull($keptPublished->publishedGeneration);
        $this->assertTrue(Hilos::$db->analyticsVisitSlices->hasCompleteVersions($keptPublished->publishedGeneration));
        $this->assertReadySlicePageMatches(
            $headAfterCleanup->attempt,
            $keptPublished->publishedGeneration,
            $sharedCoverage,
            $keptSliceCountsBeforeCleanup,
            $removedSnapshotIds,
        );

        foreach ($removedVisitNos as $removedVisitNo) {
            $this->assertIsInt($removedVisitNo);
            $deletedDetail = $reader->visit($removedVisitNo);
            $this->assertSame(AnalyticsVisitPublication::READY, $deletedDetail->publication->state);
            $this->assertNull($deletedDetail->visit);
        }

        $subsequentFixture = $this->bindFixture(AnalyticsVisitFixture::create($baseTs + 30_000, $sharedCoverage), $writer);
        $subsequentPublished = $subsequentFixture->prepareAndPublish($authority, $sharedCoverage);
        $this->assertGreaterThan($keptPublished->publishedGeneration, $subsequentPublished->publishedGeneration);

        $subsequentVisitNos = array_map(
            static fn (AnalyticsVisitFixtureExpectedVisit $visit): ?int => $visit->visitNo,
            $subsequentPublished->visits,
        );
        $this->assertCount(24, array_unique([...$keptVisitNos, ...$removedVisitNos, ...$subsequentVisitNos]));

        $keptAtSubsequentGen = $keptFixture->publish($authority, $sharedCoverage);
        $this->assertSame($subsequentPublished->publishedGeneration, $keptAtSubsequentGen->publishedGeneration);
        $this->assertSame(
            $keptVisitNos,
            array_map(static fn (AnalyticsVisitFixtureExpectedVisit $visit): ?int => $visit->visitNo, $keptAtSubsequentGen->visits),
        );
        $this->assertPublishedMatchesExpectationsAndReader($keptAtSubsequentGen, $keptFixture->calculate($sharedCoverage), $reader);
        $this->assertPublishedMatchesExpectationsAndReader($subsequentPublished, $subsequentFixture->calculate($sharedCoverage), $reader);

        $headAfterSubsequent = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID];
        $markerAfterSubsequent = Hilos::$db->analyticsVisitSnapshots->publishedMarker($headAfterSubsequent);
        $this->assertNotNull($markerAfterSubsequent);
        $this->assertSame(0, $markerAfterSubsequent->cubeSliceCount);
        $keptAtSubsequentSliceCounts = $this->assertPublishedVisitSlices($keptAtSubsequentGen);
        $subsequentSliceCounts = $this->assertPublishedVisitSlices($subsequentPublished);
        $this->assertSame($keptSliceCountsBeforeCleanup, $keptAtSubsequentSliceCounts);
        $this->assertSame([], array_intersect(array_keys($keptAtSubsequentSliceCounts), array_keys($subsequentSliceCounts)));
        $this->assertNotNull($subsequentPublished->publishedGeneration);
        $this->assertTrue(Hilos::$db->analyticsVisitSlices->hasCompleteVersions($subsequentPublished->publishedGeneration));
        $this->assertReadySlicePageMatches(
            $headAfterSubsequent->attempt,
            $subsequentPublished->publishedGeneration,
            $sharedCoverage,
            $keptAtSubsequentSliceCounts + $subsequentSliceCounts,
            $removedSnapshotIds,
        );
    }

    /**
     * Compares `[nodeA, nodeB]` and `[nodeB, nodeA]` publications against independent expectations and each other
     * after normalizing physical identifiers, and proves `visit_input.kind = merge` of two distinct existing sessions.
     */
    public function testTokenRotationPublicationsMatchAcrossBothNodeLoadOrdersAndProveSessionMerge(): void
    {
        $baseTs = 1_774_000_000_000;
        $coveredThroughTs = $baseTs + 360_000;
        $authority = self::writer();
        $writer = $this->createFixtureWriter($authority);
        $reader = new AnalyticsSectionReader();

        $forwardFixture = $this->bindFixture(AnalyticsVisitFixture::create($baseTs, $coveredThroughTs), $writer);
        $forwardInitialPlan = $forwardFixture->plan();
        $forwardFixture->load([$forwardInitialPlan->nodeA, $forwardInitialPlan->nodeB]);
        $forwardPlan = $forwardFixture->plan();

        $forwardMergeRows = $this->queryMergeInputsForNodes($forwardPlan->nodeIds());
        $this->assertSame([], $forwardMergeRows);

        $forwardPublished = $forwardFixture->publish($authority, $coveredThroughTs);
        $forwardCalculated = $forwardFixture->calculate($coveredThroughTs);
        $this->assertPublishedMatchesExpectationsAndReader($forwardPublished, $forwardCalculated, $reader);
        $forwardNormalized = $this->normalizePublishedProjection($forwardPublished, $reader);

        $reverseFixture = $this->bindFixture(AnalyticsVisitFixture::create($baseTs, $coveredThroughTs), $writer);
        $reverseInitialPlan = $reverseFixture->plan();
        $reverseFixture->load([$reverseInitialPlan->nodeB, $reverseInitialPlan->nodeA]);
        $reversePlan = $reverseFixture->plan();

        $reverseMergeRows = $this->queryMergeInputsForNodes($reversePlan->nodeIds());
        $this->assertCount(1, $reverseMergeRows);
        $absorbedSessionId = (int)$reverseMergeRows[0]['browser_session_id'];
        $survivingSessionId = (int)$reverseMergeRows[0]['target_session_id'];
        $this->assertGreaterThan(0, $absorbedSessionId);
        $this->assertGreaterThan(0, $survivingSessionId);
        $this->assertNotSame($absorbedSessionId, $survivingSessionId);

        $this->assertNull(
            Database::sql(
                'SELECT `id` FROM `hilos_analytics_browser_session` WHERE `id` = ? LIMIT 1',
                [$absorbedSessionId],
            )->row(),
        );
        $survivorRow = Database::sql(
            'SELECT `id`, `session_token` FROM `hilos_analytics_browser_session` WHERE `id` = ? LIMIT 1',
            [$survivingSessionId],
        )->row();
        $this->assertNotNull($survivorRow);
        $this->assertSame($reversePlan->rotatedToken, $survivorRow['session_token']);

        $reversePublished = $reverseFixture->publish($authority, $coveredThroughTs);
        $reverseCalculated = $reverseFixture->calculate($coveredThroughTs, [$reversePlan->nodeB, $reversePlan->nodeA]);
        $this->assertSame(
            $survivingSessionId,
            $reversePublished->browserSessionIds[AnalyticsVisitFixturePlan::SESSION_TAB_RECONNECTS],
        );
        $this->assertPublishedMatchesExpectationsAndReader($reversePublished, $reverseCalculated, $reader);
        $reverseNormalized = $this->normalizePublishedProjection($reversePublished, $reader);

        $this->assertSame($forwardNormalized, $reverseNormalized);

        $reverseVisitNos = [];
        foreach ($reversePublished->visits as $visit) {
            if ($visit->visitNo !== null) {
                $reverseVisitNos[] = $visit->visitNo;
            }
        }
        $reverseSnapshotIds = array_keys($this->assertPublishedVisitSlices($reversePublished));
        $reverseFixture->cleanup();
        $this->assertFixtureCompletelyAbsent(
            $reversePlan,
            [$reversePlan->userAId, $reversePlan->adminBId],
            [$absorbedSessionId, ...array_values($reversePublished->browserSessionIds)],
            $reverseVisitNos,
            snapshotIds: $reverseSnapshotIds,
        );
    }

    /**
     * Confirms a standalone disconnect without return transitions from `PROVISIONAL` at `+59 999` ms
     * to `CLOSED` at `+60 000` ms while preserving its published visit number.
     */
    public function testStandaloneDisconnectTransitionsFromProvisionalToClosedAcrossCoverageBoundaryKeepingVisitNumber(): void
    {
        $baseTs = 1_776_000_000_000;
        $authority = self::writer();
        $writer = $this->createFixtureWriter($authority);
        $reader = new AnalyticsSectionReader();

        $fixture = $this->bindFixture(
            AnalyticsVisitFixture::createTabReconnects($baseTs, includeReturns: false),
            $writer,
        );
        $disconnectTs = $fixture->plan()->tabReconnectsFinalCloseTs();
        $provisionalCoverage = $disconnectTs + AnalyticsVisitFixturePlan::GAP_BEFORE_LIMIT_MS;
        $closedCoverage = $disconnectTs + AnalyticsPresenceCalculator::RECONNECT_WINDOW_MS;

        $fixture->load();

        $provisionalPublished = $fixture->publish($authority, $provisionalCoverage);
        $this->assertCount(1, $provisionalPublished->visits);
        $provisionalVisit = $provisionalPublished->visit(AnalyticsVisitFixturePlan::VISIT_RECONNECTS_JOINED);
        $this->assertSame(AnalyticsVisitEnd::PROVISIONAL, $provisionalVisit->end);
        $this->assertSame($disconnectTs, $provisionalVisit->endedTs);
        $this->assertNotNull($provisionalVisit->visitNo);
        $visitNo = $provisionalVisit->visitNo;
        $firstGeneration = $provisionalPublished->publishedGeneration;
        $this->assertNotNull($firstGeneration);

        $provisionalCard = $reader->visit($visitNo);
        $this->assertSame(AnalyticsVisitPublication::READY, $provisionalCard->publication->state);
        $this->assertSame($provisionalCoverage, $provisionalCard->publication->coveredThroughTs);
        $this->assertNotNull($provisionalCard->visit);
        $this->assertSame(self::storedEndKind(AnalyticsVisitEnd::PROVISIONAL), $provisionalCard->visit->endKind);
        $this->assertSame($disconnectTs, $provisionalCard->visit->endedTs);

        $closedPublished = $fixture->publish($authority, $closedCoverage);
        $this->assertCount(1, $closedPublished->visits);
        $closedVisit = $closedPublished->visit(AnalyticsVisitFixturePlan::VISIT_RECONNECTS_JOINED);
        $this->assertSame(AnalyticsVisitEnd::CLOSED, $closedVisit->end);
        $this->assertSame($disconnectTs, $closedVisit->endedTs);
        $this->assertSame($visitNo, $closedVisit->visitNo);
        $this->assertGreaterThan($firstGeneration, $closedPublished->publishedGeneration);

        $closedCard = $reader->visit($visitNo);
        $this->assertSame(AnalyticsVisitPublication::READY, $closedCard->publication->state);
        $this->assertSame($closedCoverage, $closedCard->publication->coveredThroughTs);
        $this->assertNotNull($closedCard->visit);
        $this->assertSame($visitNo, $closedCard->visit->visitNo);
        $this->assertSame(self::storedEndKind(AnalyticsVisitEnd::CLOSED), $closedCard->visit->endKind);
        $this->assertSame($disconnectTs, $closedCard->visit->endedTs);
    }

    /**
     * Verifies both external interruption boundaries alongside a live control fixture:
     * (1) interruption after loading the first journal file before the second, and
     * (2) interruption on `More` during a neighbor-initiated coverage rebuild after the target draft snapshot is written.
     */
    public function testInterruptedLoadAndNeighborInterruptedDraftRebuildCleanUpCompletelyWhilePreservingControlPublication(): void
    {
        $baseTs = 1_778_000_000_000;
        $authority = self::writer();
        $writer = $this->createFixtureWriter($authority);
        $reader = new AnalyticsSectionReader();

        $controlFixture = $this->bindFixture(AnalyticsVisitFixture::create($baseTs), $writer);
        $finalDisconnectTs = $controlFixture->plan()->tabReconnectsFinalCloseTs();
        $provisionalCoverage = $finalDisconnectTs + AnalyticsVisitFixturePlan::GAP_BEFORE_LIMIT_MS;
        $settledCoverage = $finalDisconnectTs + AnalyticsPresenceCalculator::RECONNECT_WINDOW_MS;

        $controlInitial = $controlFixture->prepareAndPublish($authority, $provisionalCoverage);
        $this->assertSame(
            AnalyticsVisitEnd::PROVISIONAL,
            $controlInitial->visit(AnalyticsVisitFixturePlan::VISIT_RECONNECTS_SEPARATED)->end,
        );
        $this->assertPublishedMatchesExpectationsAndReader($controlInitial, $controlFixture->calculate($provisionalCoverage), $reader);

        // Variant 1: Interrupt load() after the first file commits and before the second file loads.
        $partialLoadFixture = $this->bindFixture(AnalyticsVisitFixture::create($baseTs, $provisionalCoverage), $writer);
        $expectedLoadException = new RuntimeException('External test interruption between first and second journal files');
        $capturedPartialUserIds = [];
        $capturedFirstFileSessionIds = [];

        try {
            $partialLoadFixture->load(
                beforeFile: function (string $nodeId, string $fileName, int $fileIndex) use (
                    $partialLoadFixture,
                    $expectedLoadException,
                    &$capturedPartialUserIds,
                    &$capturedFirstFileSessionIds,
                ): void {
                    if ($fileIndex !== 1) {
                        return;
                    }

                    $activePlan = $partialLoadFixture->plan();
                    $capturedPartialUserIds = [$activePlan->userAId, $activePlan->adminBId];
                    $this->assertArrayHasKey($activePlan->userAId, Hilos::$db->users);
                    $this->assertArrayHasKey($activePlan->adminBId, Hilos::$db->users);
                    $this->assertDirectoryExists($activePlan->journalRoot);
                    $this->assertFileExists($activePlan->nodeJournalFilePath($nodeId));

                    $loadedFirstFile = Database::sql(
                        'SELECT `id` FROM `hilos_analytics_journal_file` WHERE `node_id` = ? LIMIT 1',
                        [$activePlan->nodeA],
                    )->row();
                    $this->assertNotNull($loadedFirstFile);

                    $sessionRows = Database::sql(
                        'SELECT `id` FROM `hilos_analytics_browser_session` WHERE `session_token` IN (?, ?, ?)',
                        $activePlan->allSessionTokens(),
                    )->rows();
                    $this->assertNotEmpty($sessionRows);
                    foreach ($sessionRows as $row) {
                        $capturedFirstFileSessionIds[] = (int)$row['id'];
                    }

                    throw $expectedLoadException;
                },
            );
            self::fail('Expected partial load interruption exception to be thrown');
        } catch (RuntimeException $caughtLoadException) {
            $this->assertSame($expectedLoadException, $caughtLoadException);
        }

        $this->assertCount(2, $capturedPartialUserIds);
        $this->assertNotEmpty($capturedFirstFileSessionIds);
        $this->assertFixtureCompletelyAbsent(
            $partialLoadFixture->plan(),
            $capturedPartialUserIds,
            $capturedFirstFileSessionIds,
            [],
        );

        // Repeatable cleanup after interrupted load.
        $partialLoadFixture->cleanup();
        $this->assertPublishedMatchesExpectationsAndReader($controlInitial, $controlFixture->calculate($provisionalCoverage), $reader);

        $controlAfterPartialLoadPass = $controlFixture->publish($authority, $provisionalCoverage);
        $this->assertPublishedMatchesExpectationsAndReader(
            $controlAfterPartialLoadPass,
            $controlFixture->calculate($provisionalCoverage),
            $reader,
        );

        // Variant 2: Publish both sets with provisional end, then interrupt a neighbor-initiated rebuild on More
        // once the target fixture's own draft snapshot has been written with fromGeneration === buildGeneration.
        $draftTargetFixture = $this->bindFixture(AnalyticsVisitFixture::create($baseTs, $provisionalCoverage), $writer);
        $targetInitial = $draftTargetFixture->prepareAndPublish($authority, $provisionalCoverage);
        $controlBeforeAbort = $controlFixture->publish($authority, $provisionalCoverage);

        $this->assertSame(
            AnalyticsVisitEnd::PROVISIONAL,
            $targetInitial->visit(AnalyticsVisitFixturePlan::VISIT_RECONNECTS_SEPARATED)->end,
        );
        $this->assertSame(
            AnalyticsVisitEnd::PROVISIONAL,
            $controlBeforeAbort->visit(AnalyticsVisitFixturePlan::VISIT_RECONNECTS_SEPARATED)->end,
        );

        $initialGeneration = $controlBeforeAbort->publishedGeneration;
        $this->assertNotNull($initialGeneration);
        $controlSliceCountsBeforeAbort = $this->assertPublishedVisitSlices($controlBeforeAbort);
        $targetInitialSliceCounts = $this->assertPublishedVisitSlices($targetInitial);
        $targetReconnectSessionId = $targetInitial->browserSessionIds[AnalyticsVisitFixturePlan::SESSION_TAB_RECONNECTS];
        $targetInitialSnapshot = Hilos::$db->analyticsVisitSnapshots->forSession($targetReconnectSessionId, $initialGeneration);
        $this->assertNotNull($targetInitialSnapshot);
        $targetInitialSnapshotId = $targetInitialSnapshot->id;

        $expectedPublishException = new RuntimeException('External test interruption on More after staging target draft version');
        $abortedBuildGeneration = null;
        $stagedDraftSnapshotId = null;

        try {
            $controlFixture->publish(
                authority: $authority,
                coveredThroughTs: $settledCoverage,
                afterStep: function (AnalyticsVisitStep $step, AnalyticsVisitPublisher $pass) use (
                    $targetReconnectSessionId,
                    $initialGeneration,
                    $targetInitialSnapshotId,
                    $expectedPublishException,
                    &$abortedBuildGeneration,
                    &$stagedDraftSnapshotId,
                ): void {
                    $this->assertNotSame(AnalyticsVisitStep::Published, $step);
                    if ($step !== AnalyticsVisitStep::More) {
                        return;
                    }

                    $draftSnapshot = Hilos::$db->analyticsVisitSnapshots->forSession(
                        $targetReconnectSessionId,
                        $pass->buildGeneration,
                    );
                    if ($draftSnapshot === null || $draftSnapshot->fromGeneration !== $pass->buildGeneration) {
                        return;
                    }

                    $abortedBuildGeneration = $pass->buildGeneration;
                    $stagedDraftSnapshotId = $draftSnapshot->id;
                    $this->assertGreaterThan($initialGeneration, $abortedBuildGeneration);
                    $this->assertNotSame($targetInitialSnapshotId, $stagedDraftSnapshotId);
                    $this->assertNotEmpty(
                        iterator_to_array(Hilos::$db->analyticsVisitRecords->forSnapshot($stagedDraftSnapshotId), false),
                    );

                    $previousStillStored = Database::sql(
                        'SELECT `id` FROM `hilos_analytics_visit_snapshot` WHERE `id` = ? LIMIT 1',
                        [$targetInitialSnapshotId],
                    )->row();
                    $this->assertNotNull($previousStillStored);

                    throw $expectedPublishException;
                },
                cleanupOnFailure: false,
            );
            self::fail('Expected neighbor-initiated rebuild interruption exception to be thrown');
        } catch (RuntimeException $caughtPublishException) {
            $this->assertSame($expectedPublishException, $caughtPublishException);
        }

        $this->assertNotNull($abortedBuildGeneration);
        $this->assertNotNull($stagedDraftSnapshotId);

        $stagedDraftSnapshot = Hilos::$db->analyticsVisitSnapshots->forSession(
            $targetReconnectSessionId,
            $abortedBuildGeneration,
        );
        $this->assertNotNull($stagedDraftSnapshot);
        $this->assertSame($stagedDraftSnapshotId, $stagedDraftSnapshot->id);
        foreach ([$targetInitialSnapshot, $stagedDraftSnapshot] as $targetVersionSnapshot) {
            $this->assertNotNull($targetVersionSnapshot->id);
            $this->assertIsInt($targetVersionSnapshot->cubeSliceCount);
            $this->assertGreaterThan(0, $targetVersionSnapshot->cubeSliceCount);
            $this->assertSame(
                $targetVersionSnapshot->cubeSliceCount,
                Hilos::$db->analyticsVisitSlices->countForSnapshot($targetVersionSnapshot->id),
            );
            $this->assertSame(
                $targetVersionSnapshot->cubeSliceCount,
                (int)Database::sql(
                    'SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_slice` WHERE `snapshot_id` = ?',
                    [$targetVersionSnapshot->id],
                )->field('c'),
            );
        }

        $targetAllSnapshotIds = [
            ...array_keys($targetInitialSliceCounts),
            $stagedDraftSnapshotId,
        ];
        foreach ($targetInitial->browserSessionIds as $targetSessionId) {
            $abortedSessionSnapshot = Hilos::$db->analyticsVisitSnapshots->forSession(
                $targetSessionId,
                $abortedBuildGeneration,
            );
            if ($abortedSessionSnapshot !== null && $abortedSessionSnapshot->id !== null) {
                $targetAllSnapshotIds[] = $abortedSessionSnapshot->id;
            }
        }
        $targetAllSnapshotIds = array_values(array_unique($targetAllSnapshotIds));

        $targetVersionRecordRows = Database::sql(
            'SELECT `id` FROM `hilos_analytics_visit_record` WHERE `snapshot_id` IN (?, ?)',
            [$targetInitialSnapshotId, $stagedDraftSnapshotId],
        )->rows();
        $targetVersionRecordIds = array_map(
            static fn (array $row): int => (int)$row['id'],
            $targetVersionRecordRows,
        );
        $this->assertNotEmpty($targetVersionRecordIds);
        $recordPlaceholders = implode(', ', array_fill(0, count($targetVersionRecordIds), '?'));
        $this->assertGreaterThan(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_event` WHERE `record_id` IN ({$recordPlaceholders})",
                $targetVersionRecordIds,
            )->field('c'),
        );
        $this->assertGreaterThan(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_anchor` WHERE `record_id` IN ({$recordPlaceholders})",
                $targetVersionRecordIds,
            )->field('c'),
        );

        $targetPlanBeforeCleanup = $draftTargetFixture->plan();
        $targetUserIds = [$targetPlanBeforeCleanup->userAId, $targetPlanBeforeCleanup->adminBId];
        $targetSessionIds = array_values($targetInitial->browserSessionIds);
        $targetVisitNos = [];
        foreach ($targetInitial->visits as $visit) {
            if ($visit->visitNo !== null) {
                $targetVisitNos[] = $visit->visitNo;
            }
        }

        // Clean up the target fixture without continuing the aborted pass.
        $draftTargetFixture->cleanup();

        $this->assertNull(
            Database::sql(
                'SELECT `id` FROM `hilos_analytics_visit_snapshot` WHERE `id` IN (?, ?) LIMIT 1',
                [$targetInitialSnapshotId, $stagedDraftSnapshotId],
            )->row(),
        );
        $this->assertSame(
            0,
            (int)Database::sql(
                'SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_record` WHERE `snapshot_id` IN (?, ?)',
                [$targetInitialSnapshotId, $stagedDraftSnapshotId],
            )->field('c'),
        );
        $this->assertSame(
            0,
            (int)Database::sql(
                'SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_hold` WHERE `snapshot_id` IN (?, ?)',
                [$targetInitialSnapshotId, $stagedDraftSnapshotId],
            )->field('c'),
        );
        $this->assertSame(
            0,
            (int)Database::sql(
                'SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_user_trace` WHERE `snapshot_id` IN (?, ?)',
                [$targetInitialSnapshotId, $stagedDraftSnapshotId],
            )->field('c'),
        );
        $this->assertSame(
            0,
            (int)Database::sql(
                'SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_slice` WHERE `snapshot_id` IN (?, ?)',
                [$targetInitialSnapshotId, $stagedDraftSnapshotId],
            )->field('c'),
        );
        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_event` WHERE `record_id` IN ({$recordPlaceholders})",
                $targetVersionRecordIds,
            )->field('c'),
        );
        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_anchor` WHERE `record_id` IN ({$recordPlaceholders})",
                $targetVersionRecordIds,
            )->field('c'),
        );
        $this->assertFixtureCompletelyAbsent(
            $targetPlanBeforeCleanup,
            $targetUserIds,
            $targetSessionIds,
            $targetVisitNos,
            snapshotIds: $targetAllSnapshotIds,
        );

        // Repeatable cleanup on already cleaned-up target fixture.
        $draftTargetFixture->cleanup();

        // Read the neighbor's previous usable publication BEFORE the next ordinary pass.
        $headWhileInterrupted = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID];
        $this->assertSame(AnalyticsVisitPublisher::BUILDING, $headWhileInterrupted->phase);
        $this->assertSame($abortedBuildGeneration, $headWhileInterrupted->buildGeneration);
        $this->assertSame($initialGeneration, $headWhileInterrupted->publishedGeneration);
        $this->assertPublishedMatchesExpectationsAndReader(
            $controlBeforeAbort,
            $controlFixture->calculate($provisionalCoverage),
            $reader,
        );
        $this->assertSame($controlSliceCountsBeforeAbort, $this->assertPublishedVisitSlices($controlBeforeAbort));
        $this->assertTrue(Hilos::$db->analyticsVisitSlices->hasCompleteVersions($initialGeneration));

        // Next ordinary start recovers from the aborted build and publishes settled coverage for the neighbor.
        $controlSettled = $controlFixture->publish($authority, $settledCoverage);
        $headAfterRecovery = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID];
        $this->assertSame(AnalyticsVisitPublisher::READY, $headAfterRecovery->phase);
        $this->assertGreaterThan($abortedBuildGeneration, $controlSettled->publishedGeneration);
        $this->assertSame(
            AnalyticsVisitEnd::CLOSED,
            $controlSettled->visit(AnalyticsVisitFixturePlan::VISIT_RECONNECTS_SEPARATED)->end,
        );
        $this->assertSame(
            array_map(static fn (AnalyticsVisitFixtureExpectedVisit $visit): ?int => $visit->visitNo, $controlInitial->visits),
            array_map(static fn (AnalyticsVisitFixtureExpectedVisit $visit): ?int => $visit->visitNo, $controlSettled->visits),
        );
        $this->assertPublishedMatchesExpectationsAndReader($controlSettled, $controlFixture->calculate($settledCoverage), $reader);
        $controlSettledSliceCounts = $this->assertPublishedVisitSlices($controlSettled);
        $this->assertNotNull($controlSettled->publishedGeneration);
        $this->assertTrue(Hilos::$db->analyticsVisitSlices->hasCompleteVersions($controlSettled->publishedGeneration));

        // Clean re-preparation after cleanup.
        $repreparedResult = $draftTargetFixture->prepareAndPublish($authority, $settledCoverage);
        $this->assertCount(8, $repreparedResult->visits);
        $this->assertPublishedMatchesExpectationsAndReader(
            $repreparedResult,
            $draftTargetFixture->calculate($settledCoverage),
            $reader,
        );
        $repreparedSnapshotIds = array_keys($this->assertPublishedVisitSlices($repreparedResult));
        $this->assertNotNull($repreparedResult->publishedGeneration);
        $this->assertTrue(Hilos::$db->analyticsVisitSlices->hasCompleteVersions($repreparedResult->publishedGeneration));

        $repreparedPlan = $draftTargetFixture->plan();
        $repreparedVisitNos = [];
        foreach ($repreparedResult->visits as $visit) {
            if ($visit->visitNo !== null) {
                $repreparedVisitNos[] = $visit->visitNo;
            }
        }
        $draftTargetFixture->cleanup();
        $this->assertFixtureCompletelyAbsent(
            $repreparedPlan,
            [$repreparedPlan->userAId, $repreparedPlan->adminBId],
            array_values($repreparedResult->browserSessionIds),
            $repreparedVisitNos,
            snapshotIds: $repreparedSnapshotIds,
        );
        $this->assertSame($controlSettledSliceCounts, $this->assertPublishedVisitSlices($controlSettled));
        $this->assertTrue(Hilos::$db->analyticsVisitSlices->hasCompleteVersions($repreparedResult->publishedGeneration));
    }

    /**
     * Proves `cleanup()` deletes `analyticsVisitSlices` through the ORM item action before deleting the parent
     * snapshot instead of relying on `ON DELETE CASCADE` on `fk_ha_visit_slice_snapshot`.
     */
    public function testCleanupDeletesVisitSlicesThroughOrmActionBeforeSnapshot(): void
    {
        $baseTs = 1_780_000_000_000;
        $coveredThroughTs = $baseTs + 360_000;
        $authority = self::writer();
        $writer = $this->createFixtureWriter($authority);

        $fixture = $this->bindFixture(AnalyticsVisitFixture::create($baseTs, $coveredThroughTs), $writer);
        $published = $fixture->prepareAndPublish($authority, $coveredThroughTs);
        $plan = $fixture->plan();

        $sliceCountsBySnapshot = $this->assertPublishedVisitSlices($published);
        $snapshotIds = array_keys($sliceCountsBySnapshot);
        $expectedTotalSlices = array_sum($sliceCountsBySnapshot);
        $this->assertGreaterThan(0, $expectedTotalSlices);
        $snapshotPlaceholders = implode(', ', array_fill(0, count($snapshotIds), '?'));
        $this->assertSame(
            count($snapshotIds),
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_snapshot` WHERE `id` IN ({$snapshotPlaceholders})",
                $snapshotIds,
            )->field('c'),
        );
        $this->assertSame(
            $expectedTotalSlices,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_slice` WHERE `snapshot_id` IN ({$snapshotPlaceholders})",
                $snapshotIds,
            )->field('c'),
        );

        // Revoke only Remove on analyticsVisitSlices while keeping Remove on snapshots and the other five child collections.
        TruthSourceRegistry::register(
            HilosDbContext::analyticsVisitSlices,
            TruthSourceKeys::all(),
            self::WRITER,
            new TruthSourceOperations(TruthSourceOperation::Add),
        );
        try {
            try {
                $fixture->cleanup();
                self::fail('Expected WriteNotAllowedException when analyticsVisitSlices Remove grant is revoked');
            } catch (WriteNotAllowedException $caught) {
                $this->assertStringContainsString(HilosDbContext::analyticsVisitSlices, $caught->getMessage());
                $this->assertStringContainsString(TruthSourceOperation::Remove->value, $caught->getMessage());
            }

            $this->assertSame(
                count($snapshotIds),
                (int)Database::sql(
                    "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_snapshot` WHERE `id` IN ({$snapshotPlaceholders})",
                    $snapshotIds,
                )->field('c'),
            );
            $this->assertSame(
                $expectedTotalSlices,
                (int)Database::sql(
                    "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_slice` WHERE `snapshot_id` IN ({$snapshotPlaceholders})",
                    $snapshotIds,
                )->field('c'),
            );
        } finally {
            TruthSourceRegistry::register(
                HilosDbContext::analyticsVisitSlices,
                TruthSourceKeys::all(),
                self::WRITER,
                new TruthSourceOperations(TruthSourceOperation::Add, TruthSourceOperation::Remove),
            );
        }

        $visitNos = [];
        foreach ($published->visits as $visit) {
            if ($visit->visitNo !== null) {
                $visitNos[] = $visit->visitNo;
            }
        }

        $fixture->cleanup();

        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_snapshot` WHERE `id` IN ({$snapshotPlaceholders})",
                $snapshotIds,
            )->field('c'),
        );
        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_slice` WHERE `snapshot_id` IN ({$snapshotPlaceholders})",
                $snapshotIds,
            )->field('c'),
        );
        $this->assertFixtureCompletelyAbsent(
            $plan,
            [$plan->userAId, $plan->adminBId],
            array_values($published->browserSessionIds),
            $visitNos,
            snapshotIds: $snapshotIds,
        );
    }

    /**
     * Proves `publish()`, `bindVerifiedPublication()` and `cleanup()` read and bind through `PRIMARY_INDEX`
     * even when the caller switched the ambient connection to `self::PEER` holding a pre-`load()` snapshot.
     */
    public function testPublishAndCleanupUsePrimaryConnectionWhenCurrentConnectionIsSwitchedToPeerSnapshot(): void
    {
        $baseTs = 1_782_000_000_000;
        $coveredThroughTs = $baseTs + 360_000;
        $authority = self::writer();
        $writer = $this->createFixtureWriter($authority);
        $reader = new AnalyticsSectionReader();

        $fixture = $this->bindFixture(AnalyticsVisitFixture::create($baseTs, $coveredThroughTs), $writer);
        $plan = null;
        $published = null;
        $visitNos = [];
        $snapshotIds = [];

        Database::sql('START TRANSACTION WITH CONSISTENT SNAPSHOT', index: self::PEER);
        try {
            $fixture->load();
            $plan = $fixture->plan();

            foreach ($plan->canonicalSessionTokensBySessionKey() as $canonicalToken) {
                $this->assertNull(
                    Database::sql(
                        'SELECT `id` FROM `hilos_analytics_browser_session` WHERE `session_token` = ? LIMIT 1',
                        [$canonicalToken],
                        index: self::PEER,
                    )->row(),
                );
                $this->assertNotNull(
                    Database::sql(
                        'SELECT `id` FROM `hilos_analytics_browser_session` WHERE `session_token` = ? LIMIT 1',
                        [$canonicalToken],
                        index: DatabaseConnectionDefaults::PRIMARY_INDEX,
                    )->row(),
                );
            }

            Database::useConnection(self::PEER);
            $this->assertSame(self::PEER, Database::getCurrentIndex());

            $published = $fixture->publish($authority, $coveredThroughTs);
            $this->assertSame(self::PEER, Database::getCurrentIndex());
            $this->assertCount(2, $published->browserSessionIds);
            $this->assertCount(8, $published->visits);

            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $this->assertPublishedMatchesExpectationsAndReader($published, $fixture->calculate($coveredThroughTs), $reader);
            $snapshotIds = array_keys($this->assertPublishedVisitSlices($published));
            foreach ($published->visits as $visit) {
                $this->assertNotNull($visit->visitNo);
                $visitNos[] = $visit->visitNo;
            }

            Database::useConnection(self::PEER);
            $fixture->cleanup();
            $this->assertSame(self::PEER, Database::getCurrentIndex());
        } finally {
            try {
                Database::sql('ROLLBACK', index: self::PEER);
            } finally {
                Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
            }
        }

        $this->assertSame(DatabaseConnectionDefaults::PRIMARY_INDEX, Database::getCurrentIndex());
        $this->assertNotNull($plan);
        $this->assertNotNull($published);
        $this->assertFixtureCompletelyAbsent(
            $plan,
            [$plan->userAId, $plan->adminBId],
            array_values($published->browserSessionIds),
            $visitNos,
            snapshotIds: $snapshotIds,
        );
    }

    /**
     * Proves `withCoverageProvider()` publishes explicit `coveredThroughTs = null` on a clean database
     * with `throughLossId === 0` and rejects backwards `coveredThroughTs` before mutating journal progress or head.
     */
    public function testPublishWithNullCoverageViaCoverageProviderAndRefuseCoverageRegression(): void
    {
        $baseTs = 1_784_000_000_000;
        $authority = self::writer();

        $fixture = AnalyticsVisitFixture::createTabReconnects($baseTs, includeReturns: false)
            ->withUsersOwner(
                $this->runAsUsersOwner(...),
                function (Closure $cleanup): void {
                    $this->registeredCleanups[] = $cleanup;
                },
            )
            ->withCoverageProvider(self::proveJournal(...));

        $nullPublished = $fixture->prepareAndPublish($authority, null);
        $plan = $fixture->plan();
        $disconnectTs = $plan->tabReconnectsFinalCloseTs();
        $closedCoverage = $disconnectTs + AnalyticsPresenceCalculator::RECONNECT_WINDOW_MS;

        $this->assertNull($nullPublished->coveredThroughTs);
        $this->assertNotNull($nullPublished->publishedGeneration);
        $this->assertGreaterThan(0, $nullPublished->publishedGeneration);
        $nullVisit = $nullPublished->visit(AnalyticsVisitFixturePlan::VISIT_RECONNECTS_JOINED);
        $this->assertSame(AnalyticsVisitEnd::PROVISIONAL, $nullVisit->end);
        $this->assertNotNull($nullVisit->visitNo);

        $headAfterNull = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID];
        $this->assertSame(AnalyticsVisitPublisher::READY, $headAfterNull->phase);
        $this->assertNull($headAfterNull->coveredThroughTs);
        $this->assertSame(0, $headAfterNull->throughLossId);

        $closedPublished = $fixture->publish($authority, $closedCoverage);
        $this->assertSame($closedCoverage, $closedPublished->coveredThroughTs);
        $closedVisit = $closedPublished->visit(AnalyticsVisitFixturePlan::VISIT_RECONNECTS_JOINED);
        $this->assertSame(AnalyticsVisitEnd::CLOSED, $closedVisit->end);
        $this->assertSame($nullVisit->visitNo, $closedVisit->visitNo);

        $headBeforeRegression = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID];
        $this->assertSame($closedCoverage, $headBeforeRegression->coveredThroughTs);
        $this->assertSame(0, $headBeforeRegression->throughLossId);
        $progressBeforeRegression = Database::sql(
            'SELECT `covered_through_ts` FROM `hilos_analytics_journal_progress` WHERE `node_id` = ? LIMIT 1',
            [self::JOURNAL_NODE],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->row();
        $this->assertNotNull($progressBeforeRegression);
        $this->assertSame($closedCoverage, (int)$progressBeforeRegression['covered_through_ts']);

        foreach ([$closedCoverage - 1, null] as $regressedCoverage) {
            try {
                $fixture->publish($authority, $regressedCoverage, cleanupOnFailure: false);
                self::fail('Expected InvalidArgumentException when coveredThroughTs moves backwards');
            } catch (InvalidArgumentException) {
                // Expected rejection before mutating journal progress or head.
            }

            $progressAfterRejected = Database::sql(
                'SELECT `covered_through_ts` FROM `hilos_analytics_journal_progress` WHERE `node_id` = ? LIMIT 1',
                [self::JOURNAL_NODE],
                index: DatabaseConnectionDefaults::PRIMARY_INDEX,
            )->row();
            $this->assertNotNull($progressAfterRejected);
            $this->assertSame($closedCoverage, (int)$progressAfterRejected['covered_through_ts']);

            $headAfterRejected = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID];
            $this->assertSame($headBeforeRegression->attempt, $headAfterRejected->attempt);
            $this->assertSame($headBeforeRegression->buildGeneration, $headAfterRejected->buildGeneration);
            $this->assertSame($headBeforeRegression->publishedGeneration, $headAfterRejected->publishedGeneration);
            $this->assertSame($closedCoverage, $headAfterRejected->coveredThroughTs);
            $this->assertSame(0, $headAfterRejected->throughLossId);
        }

        $snapshotIds = array_keys($this->assertPublishedVisitSlices($closedPublished));
        $fixture->cleanup();

        $this->assertFixtureCompletelyAbsent(
            $plan,
            [$plan->userAId, $plan->adminBId],
            array_values($closedPublished->browserSessionIds),
            [$closedVisit->visitNo],
            snapshotIds: $snapshotIds,
        );
        $progressAfterCleanup = Database::sql(
            'SELECT `covered_through_ts` FROM `hilos_analytics_journal_progress` WHERE `node_id` = ? LIMIT 1',
            [self::JOURNAL_NODE],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->row();
        $this->assertNotNull($progressAfterCleanup);
        $this->assertSame($closedCoverage, (int)$progressAfterCleanup['covered_through_ts']);
    }

    /**
     * Proves `AnalyticsVisitFixtureWriter` without a coverage provider rejects unproven or mismatched coverage
     * with `LogicException` before starting a pass, and accepts matching externally proven coverage.
     */
    public function testPublishWithoutCoverageProviderRejectsUnprovenAndMismatchedCoverageBeforeStartingPass(): void
    {
        $baseTs = 1_786_000_000_000;
        $authority = self::writer();
        $writerWithoutCoverage = new AnalyticsVisitFixtureWriter(
            authority: $authority,
            asUsersOwner: $this->runAsUsersOwner(...),
            registerCleanup: function (Closure $cleanup): void {
                $this->registeredCleanups[] = $cleanup;
            },
        );
        $this->assertNull($writerWithoutCoverage->proveCoverage());

        $fixture = $this->bindFixture(
            AnalyticsVisitFixture::createTabReconnects($baseTs, includeReturns: false),
            $writerWithoutCoverage,
        );
        $fixture->load();
        $plan = $fixture->plan();
        $closedCoverage = $plan->tabReconnectsFinalCloseTs() + AnalyticsPresenceCalculator::RECONNECT_WINDOW_MS;

        $headBefore = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID];
        try {
            $fixture->publish($authority, $closedCoverage, cleanupOnFailure: false);
            self::fail('Expected LogicException when publishing non-null coverage without proveCoverage on unproven database');
        } catch (LogicException) {
            // Expected refusal before AnalyticsVisitPublisher::start().
        }
        $headAfterUnproven = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID];
        $this->assertSame($headBefore->buildGeneration, $headAfterUnproven->buildGeneration);
        $this->assertSame($headBefore->publishedGeneration, $headAfterUnproven->publishedGeneration);

        self::proveJournal($closedCoverage);
        try {
            $fixture->publish($authority, null, cleanupOnFailure: false);
            self::fail('Expected LogicException when publishing null coverage without proveCoverage while progress is proven');
        } catch (LogicException) {
            // Expected refusal before AnalyticsVisitPublisher::start().
        }
        $headAfterMismatchedNull = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID];
        $this->assertSame($headBefore->buildGeneration, $headAfterMismatchedNull->buildGeneration);
        $this->assertSame($headBefore->publishedGeneration, $headAfterMismatchedNull->publishedGeneration);

        $matchedPublished = $fixture->publish($authority, $closedCoverage);
        $this->assertSame($closedCoverage, $matchedPublished->coveredThroughTs);
        $headAfterMatched = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID];
        $this->assertSame($closedCoverage, $headAfterMatched->coveredThroughTs);
        $this->assertSame(0, $headAfterMatched->throughLossId);

        $advancedCoverage = $closedCoverage + 1_000;
        $fixture->withCoverageProvider(self::proveJournal(...));
        $advancedPublished = $fixture->publish($authority, $advancedCoverage);
        $this->assertSame($advancedCoverage, $advancedPublished->coveredThroughTs);
        $headAfterAdvanced = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID];
        $this->assertSame($advancedCoverage, $headAfterAdvanced->coveredThroughTs);
        $this->assertSame(0, $headAfterAdvanced->throughLossId);

        $visit = $advancedPublished->visit(AnalyticsVisitFixturePlan::VISIT_RECONNECTS_JOINED);
        $this->assertNotNull($visit->visitNo);
        $snapshotIds = array_keys($this->assertPublishedVisitSlices($advancedPublished));
        $fixture->cleanup();

        $this->assertFixtureCompletelyAbsent(
            $plan,
            [$plan->userAId, $plan->adminBId],
            array_values($advancedPublished->browserSessionIds),
            [$visit->visitNo],
            snapshotIds: $snapshotIds,
        );
    }

    /**
     * Mounts the `hilos_user` stub schema and refreshes ORM schema metadata on top of analytics setup.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->registeredCleanups = [];
        Database::sqlRun('DROP TABLE IF EXISTS `hilos_user`');
        Database::sqlRun(FsPath::read(
            dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_user.sql',
        ));
        Schema::reset();
        Schema::initialize();
    }

    /**
     * Runs registered repeatable fixture cleanups before dropping the `hilos_user` stub schema.
     */
    protected function tearDown(): void
    {
        $cleanups = $this->registeredCleanups;
        $this->registeredCleanups = [];
        try {
            if ($cleanups !== []) {
                FixtureCleanup::run(...$cleanups);
            }
        } finally {
            Database::sqlRun('DROP TABLE IF EXISTS `hilos_user`');
            Schema::reset();
            parent::tearDown();
        }
    }

    /**
     * @param list<array<string, string>> $maps Raw associative maps
     * @return list<string> SHA-1 hex digests of canonical JSON
     */
    private static function canonicalHashes(array $maps): array
    {
        $hashes = [];
        foreach ($maps as $map) {
            $json = json_encode(AnalyticsCanonicalMap::sorted($map), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json !== false) {
                $hashes[] = sha1($json);
            }
        }

        return array_values(array_unique($hashes));
    }

    private static function storedEndKind(AnalyticsVisitEnd $end): string
    {
        return match ($end) {
            AnalyticsVisitEnd::LIVE => ObjectAnalyticsVisitRecord::END_LIVE,
            AnalyticsVisitEnd::PROVISIONAL => 'provisional',
            AnalyticsVisitEnd::CLOSED => 'closed',
            AnalyticsVisitEnd::UNCERTAIN => ObjectAnalyticsVisitRecord::END_UNCERTAIN,
            AnalyticsVisitEnd::IDENTITY_CHANGE => 'identity',
        };
    }

    private function createFixtureWriter(AnalyticsVisitAuthority $authority): AnalyticsVisitFixtureWriter
    {
        return new AnalyticsVisitFixtureWriter(
            authority: $authority,
            asUsersOwner: $this->runAsUsersOwner(...),
            registerCleanup: function (Closure $cleanup): void {
                $this->registeredCleanups[] = $cleanup;
            },
            proveCoverage: self::proveJournal(...),
        );
    }

    private function bindFixture(
        AnalyticsVisitFixture $fixture,
        AnalyticsVisitFixtureWriter $writer,
    ): AnalyticsVisitFixture {
        return $fixture->withWriter($writer);
    }

    /**
     * @template T
     * @param Closure(): T $operation Callback mutating `Hilos::$db->users` under the registered `users` owner
     * @return T Callback result
     */
    private function runAsUsersOwner(Closure $operation): mixed
    {
        $previousAgentId = ExecutionContext::currentAgentId();
        $previousAcceptKey = ExecutionContext::currentAcceptKey();
        $frame = new ExecutionFrame(
            agentId: self::USERS_OWNER_AGENT_ID,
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

    private function assertPublishedMatchesExpectationsAndReader(
        AnalyticsVisitFixtureResult $published,
        AnalyticsVisitFixtureResult $calculated,
        AnalyticsSectionReader $reader,
    ): void {
        $this->assertNotNull($published->publishedGeneration);
        $this->assertSame($calculated->coveredThroughTs, $published->coveredThroughTs);
        $this->assertSame($calculated->userIdsByRole, $published->userIdsByRole);
        $this->assertCount(count($calculated->visits), $published->visits);

        $expectedActionVisitsBySession = [];
        foreach ($published->visits as $index => $boundVisit) {
            $pureVisit = $calculated->visits[$index];
            $this->assertSame($pureVisit->visitKey, $boundVisit->visitKey);
            $this->assertSame($pureVisit->participantKind, $boundVisit->participantKind);
            $this->assertSame($pureVisit->userId, $boundVisit->userId);
            $this->assertSame($pureVisit->subjectUserId, $boundVisit->subjectUserId);
            $this->assertSame($pureVisit->startedTs, $boundVisit->startedTs);
            $this->assertSame($pureVisit->lastPresentTs, $boundVisit->lastPresentTs);
            $this->assertSame($pureVisit->endedByTs, $boundVisit->endedByTs);
            $this->assertSame($pureVisit->endedTs, $boundVisit->endedTs);
            $this->assertSame($pureVisit->end, $boundVisit->end);
            $this->assertSame($pureVisit->boundary, $boundVisit->boundary);
            $this->assertSame($pureVisit->viewCount, $boundVisit->viewCount);
            $this->assertSame($pureVisit->actionCount, $boundVisit->actionCount);
            $this->assertNotNull($boundVisit->visitNo);
            $this->assertNotNull($boundVisit->browserSessionId);

            $visitNo = $boundVisit->visitNo;
            $detail = $reader->visit($visitNo);
            $this->assertSame(AnalyticsVisitPublication::READY, $detail->publication->state);
            $this->assertSame($published->publishedGeneration, $detail->publication->publishedGeneration);
            $this->assertSame($published->coveredThroughTs, $detail->publication->coveredThroughTs);
            $this->assertNotNull($detail->visit);
            $this->assertSame($visitNo, $detail->visit->visitNo);
            $this->assertSame($boundVisit->browserSessionId, $detail->visit->browserSessionId);
            $this->assertSame($boundVisit->participantKind->value, $detail->visit->participantKind);
            $this->assertSame($boundVisit->userId, $detail->visit->userId);
            $this->assertSame($boundVisit->subjectUserId, $detail->visit->subjectUserId);
            $this->assertSame($boundVisit->startedTs, $detail->visit->startedTs);
            $this->assertSame($boundVisit->lastPresentTs, $detail->visit->lastPresentTs);
            $this->assertSame($boundVisit->endedByTs, $detail->visit->endedByTs);
            $this->assertSame($boundVisit->endedTs, $detail->visit->endedTs);
            $this->assertSame(self::storedEndKind($boundVisit->end), $detail->visit->endKind);
            $this->assertFalse($detail->visit->incomplete);
            $this->assertSame($boundVisit->viewCount, $detail->visit->viewCount);
            $this->assertSame($boundVisit->actionCount, $detail->visit->actionCount);

            $eventSnapshot = $reader->visitEventSnapshot(
                $visitNo,
                AnalyticsWindowOrder::TIME_ASC,
                null,
                TableAnchorDirection::After,
                AnalyticsSectionReader::MAX_PAGE_ROWS,
                null,
            );
            $this->assertSame(AnalyticsVisitPublication::READY, $eventSnapshot->publication->state);
            $this->assertNotNull($eventSnapshot->total);
            $this->assertSame(count($boundVisit->events), $eventSnapshot->total->totalCount);
            $this->assertTrue($eventSnapshot->total->totalExact);
            $this->assertCount(count($boundVisit->events), $eventSnapshot->events);

            foreach ($boundVisit->events as $eventIndex => $expectedEvent) {
                $actualEvent = $eventSnapshot->events[$eventIndex];
                $this->assertSame($eventIndex + 1, $actualEvent->position);
                $this->assertSame($expectedEvent->ts, $actualEvent->createdTs);
                $this->assertSame($expectedEvent->kind->value, $actualEvent->kind);
                $this->assertSame($expectedEvent->pageName, $actualEvent->pageName);
                $this->assertSame($expectedEvent->actionName, $actualEvent->actionName);

                if ($expectedEvent->actionName !== null) {
                    $expectedActionVisitsBySession[$boundVisit->sessionKey][] = [
                        $expectedEvent->ts,
                        $expectedEvent->pageName,
                        $expectedEvent->actionName,
                        $visitNo,
                    ];
                }
            }
        }

        foreach ($published->browserSessionIds as $sessionKey => $browserSessionId) {
            $sessionSummary = $reader->browserSession($browserSessionId);
            $this->assertNotNull($sessionSummary);

            $actionSnapshot = $reader->actionVisitSnapshot(
                $browserSessionId,
                AnalyticsWindowOrder::TIME_ASC,
                null,
                TableAnchorDirection::After,
                AnalyticsSectionReader::MAX_PAGE_ROWS,
                null,
            );
            $this->assertSame(AnalyticsVisitPublication::READY, $actionSnapshot->publication->state);
            $expectedActions = $expectedActionVisitsBySession[$sessionKey] ?? [];
            $this->assertSame(count($expectedActions), $actionSnapshot->total->totalCount);
            $actualActions = [];
            foreach ($actionSnapshot->actions as $actionRow) {
                $actualActions[] = [
                    $actionRow->action->createdTs,
                    $actionRow->action->pageName,
                    $actionRow->action->actionName,
                    $actionRow->visitNo,
                ];
            }
            $this->assertSame($expectedActions, $actualActions);
        }

        if ($published->plan->includeAccountTransitions) {
            $userAHistory = $reader->personVisitHistory(
                $published->userIdForRole(AnalyticsVisitFixturePlan::ROLE_USER_A),
            );
            $adminBHistory = $reader->personVisitHistory(
                $published->userIdForRole(AnalyticsVisitFixturePlan::ROLE_ADMIN_B),
            );
            $this->assertTrue($userAHistory->hasVisits);
            $this->assertTrue($adminBHistory->hasVisits);
        }
    }

    /**
     * @param list<string> $nodeIds Owned fixture node identifiers
     * @return list<array<string, mixed>> `hilos_analytics_visit_input` rows of `kind = merge` for those nodes
     */
    private function queryMergeInputsForNodes(array $nodeIds): array
    {
        return Database::sql(
            'SELECT i.`id`, i.`browser_session_id`, i.`target_session_id`'
            . ' FROM `hilos_analytics_visit_input` i'
            . ' JOIN `hilos_analytics_journal_file` f ON f.`id` = i.`file_id`'
            . ' WHERE i.`kind` = ? AND f.`node_id` IN (?, ?)'
            . ' ORDER BY i.`id` ASC',
            [AnalyticsVisitInputBatch::MERGE, $nodeIds[0], $nodeIds[1]],
        )->rows();
    }

    /**
     * @return array<string, mixed> Identifier-normalized snapshot of published expectations and reader responses
     */
    private function normalizePublishedProjection(
        AnalyticsVisitFixtureResult $published,
        AnalyticsSectionReader $reader,
    ): array {
        $plan = $published->plan;
        $roleByUserId = [
            $plan->userAId => AnalyticsVisitFixturePlan::ROLE_USER_A,
            $plan->adminBId => AnalyticsVisitFixturePlan::ROLE_ADMIN_B,
        ];
        $pageSlotByName = [
            $plan->reconnectPageName => AnalyticsVisitFixturePlan::EXAMPLE_TAB_RECONNECTS,
            $plan->transitionsPageName => AnalyticsVisitFixturePlan::EXAMPLE_ACCOUNT_TRANSITIONS,
        ];
        $actionSlotByName = array_flip($plan->actionNames);
        $visitKeyByNo = [];
        foreach ($published->visits as $visit) {
            if ($visit->visitNo !== null) {
                $visitKeyByNo[$visit->visitNo] = $visit->visitKey;
            }
        }

        $visits = [];
        foreach ($published->visits as $visit) {
            $this->assertNotNull($visit->visitNo);
            $detail = $reader->visit($visit->visitNo);
            $this->assertNotNull($detail->visit);
            $eventSnapshot = $reader->visitEventSnapshot(
                $visit->visitNo,
                AnalyticsWindowOrder::TIME_ASC,
                null,
                TableAnchorDirection::After,
                AnalyticsSectionReader::MAX_PAGE_ROWS,
                null,
            );

            $visits[] = [
                'visitKey' => $visit->visitKey,
                'sessionKey' => $visit->sessionKey,
                'participantKind' => $detail->visit->participantKind,
                'actorRole' => $detail->visit->userId === null ? null : ($roleByUserId[$detail->visit->userId] ?? 'unexpected'),
                'targetRole' => $detail->visit->subjectUserId === null
                    ? null
                    : ($roleByUserId[$detail->visit->subjectUserId] ?? 'unexpected'),
                'startedTs' => $detail->visit->startedTs,
                'lastPresentTs' => $detail->visit->lastPresentTs,
                'endedByTs' => $detail->visit->endedByTs,
                'endedTs' => $detail->visit->endedTs,
                'endKind' => $detail->visit->endKind,
                'viewCount' => $detail->visit->viewCount,
                'actionCount' => $detail->visit->actionCount,
                'expectedEventKeys' => array_map(
                    static fn (AnalyticsVisitFixtureExpectedEvent $event): string => $event->eventKey,
                    $visit->events,
                ),
                'readerEvents' => array_map(
                    static fn ($event): array => [
                        'position' => $event->position,
                        'createdTs' => $event->createdTs,
                        'kind' => $event->kind,
                        'pageSlot' => $event->pageName === null ? null : ($pageSlotByName[$event->pageName] ?? 'unexpected'),
                        'actionSlot' => $event->actionName === null ? null : ($actionSlotByName[$event->actionName] ?? 'unexpected'),
                    ],
                    $eventSnapshot->events,
                ),
            ];
        }

        $sessionActions = [];
        foreach ($published->browserSessionIds as $sessionKey => $browserSessionId) {
            $snapshot = $reader->actionVisitSnapshot(
                $browserSessionId,
                AnalyticsWindowOrder::TIME_ASC,
                null,
                TableAnchorDirection::After,
                AnalyticsSectionReader::MAX_PAGE_ROWS,
                null,
            );
            $sessionActions[$sessionKey] = array_map(
                static fn ($row): array => [
                    'createdTs' => $row->action->createdTs,
                    'pageSlot' => $row->action->pageName === null ? null : ($pageSlotByName[$row->action->pageName] ?? 'unexpected'),
                    'actionSlot' => $actionSlotByName[$row->action->actionName] ?? 'unexpected',
                    'visitKey' => $row->visitNo === null ? null : ($visitKeyByNo[$row->visitNo] ?? 'unexpected'),
                ],
                $snapshot->actions,
            );
        }

        return [
            'coveredThroughTs' => $published->coveredThroughTs,
            'visits' => $visits,
            'sessionActions' => $sessionActions,
        ];
    }

    /**
     * Asserts every published session version of the fixture carries non-empty slices matching `cubeSliceCount`.
     *
     * @param AnalyticsVisitFixtureResult $published Bound fixture publication result
     * @return array<int, int> Verified `cubeSliceCount` keyed by visible `snapshot_id`
     */
    private function assertPublishedVisitSlices(AnalyticsVisitFixtureResult $published): array
    {
        $this->assertNotNull($published->publishedGeneration);
        $sliceCountsBySnapshotId = [];
        foreach ($published->browserSessionIds as $browserSessionId) {
            $snapshot = Hilos::$db->analyticsVisitSnapshots->forSession($browserSessionId, $published->publishedGeneration);
            $this->assertNotNull($snapshot);
            $this->assertNotNull($snapshot->id);
            $this->assertIsInt($snapshot->cubeSliceCount);
            $this->assertGreaterThan(0, $snapshot->cubeSliceCount);
            $this->assertSame(
                $snapshot->cubeSliceCount,
                Hilos::$db->analyticsVisitSlices->countForSnapshot($snapshot->id),
            );
            $sliceCountsBySnapshotId[$snapshot->id] = $snapshot->cubeSliceCount;
        }
        $this->assertNotEmpty($sliceCountsBySnapshotId);

        return $sliceCountsBySnapshotId;
    }

    /**
     * Asserts `AnalyticsVisitPublicationReader::readSlices()` returns `READY` with exact counts per snapshot
     * and zero rows from any excluded snapshot ids.
     *
     * @param int $attempt Expected publication attempt
     * @param int $publishedGeneration Expected published generation
     * @param int $asOfTs Inclusive right edge in Unix milliseconds
     * @param array<int, int> $expectedSliceCountsBySnapshot Expected row count keyed by `snapshot_id`
     * @param list<int> $excludedSnapshotIds Snapshot ids that must not appear on the page
     */
    private function assertReadySlicePageMatches(
        int $attempt,
        int $publishedGeneration,
        int $asOfTs,
        array $expectedSliceCountsBySnapshot,
        array $excludedSnapshotIds,
    ): void {
        $slicePage = (new AnalyticsVisitPublicationReader())->readSlices(
            $attempt,
            $publishedGeneration,
            $asOfTs,
            fromTs: 0,
        );
        $this->assertSame(AnalyticsVisitPublication::READY, $slicePage->state);
        $this->assertSame($asOfTs, $slicePage->coveredThroughTs);
        $this->assertSame(0, $slicePage->throughLossId);
        $this->assertNull($slicePage->next);

        $actualCountsBySnapshot = [];
        foreach ($slicePage->rows as $sliceRow) {
            $this->assertNotContains($sliceRow->snapshotId, $excludedSnapshotIds);
            $actualCountsBySnapshot[$sliceRow->snapshotId] = ($actualCountsBySnapshot[$sliceRow->snapshotId] ?? 0) + 1;
        }
        ksort($actualCountsBySnapshot);
        ksort($expectedSliceCountsBySnapshot);
        $this->assertSame($expectedSliceCountsBySnapshot, $actualCountsBySnapshot);
    }

    /**
     * @param AnalyticsVisitFixturePlan $plan Cleaned-up fixture plan
     * @param list<int> $userIds Persisted user ids created by the cleaned-up fixture
     * @param list<int> $sessionIds Persisted browser session ids (including absorbed) owned by the fixture
     * @param list<int> $visitNos Published visit numbers formerly assigned to the fixture
     * @param list<string> $preservedAcceptLanguageHashes Pre-seeded `accept_language` SHA-1 hex digests expected to survive
     * @param list<int> $snapshotIds Persisted visit snapshot ids formerly owned by the fixture
     */
    private function assertFixtureCompletelyAbsent(
        AnalyticsVisitFixturePlan $plan,
        array $userIds,
        array $sessionIds,
        array $visitNos,
        array $preservedAcceptLanguageHashes = [],
        array $snapshotIds = [],
    ): void {
        $this->assertDirectoryDoesNotExist($plan->journalRoot);
        $this->assertFileDoesNotExist($plan->nodeJournalFilePath($plan->nodeA));
        $this->assertFileDoesNotExist($plan->nodeJournalFilePath($plan->nodeB));

        foreach ($userIds as $userId) {
            $this->assertArrayNotHasKey($userId, Hilos::$db->users);
            $this->assertNull(
                Database::sql('SELECT `id` FROM `hilos_user` WHERE `id` = ? LIMIT 1', [$userId])->row(),
            );
        }

        $nodeIds = $plan->nodeIds();
        $this->assertSame(
            0,
            (int)Database::sql(
                'SELECT COUNT(*) AS `c` FROM `hilos_analytics_journal_file` WHERE `node_id` IN (?, ?)',
                [$nodeIds[0], $nodeIds[1]],
            )->field('c'),
        );
        $this->assertSame(
            0,
            (int)Database::sql(
                'SELECT COUNT(*) AS `c` FROM `hilos_analytics_loss` WHERE `node_id` IN (?, ?)',
                [$nodeIds[0], $nodeIds[1]],
            )->field('c'),
        );
        $this->assertSame(
            0,
            (int)Database::sql(
                'SELECT COUNT(*) AS `c` FROM `hilos_analytics_ws_run_end` WHERE `node_id` IN (?, ?)',
                [$nodeIds[0], $nodeIds[1]],
            )->field('c'),
        );
        $this->assertSame(
            0,
            (int)Database::sql(
                'SELECT COUNT(*) AS `c` FROM `hilos_analytics_journal_progress` WHERE `node_id` IN (?, ?)',
                [$nodeIds[0], $nodeIds[1]],
                index: DatabaseConnectionDefaults::PRIMARY_INDEX,
            )->field('c'),
        );

        $tokens = $plan->allSessionTokens();
        $tokenPlaceholders = implode(', ', array_fill(0, count($tokens), '?'));
        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_browser_session` WHERE `session_token` IN ({$tokenPlaceholders})",
                $tokens,
            )->field('c'),
        );
        $this->assertSame(
            0,
            (int)Database::sql(
                'SELECT COUNT(*) AS `c` FROM `hilos_analytics_browser_session_alias`'
                . " WHERE `old_token` IN ({$tokenPlaceholders}) OR `new_token` IN ({$tokenPlaceholders})",
                [...$tokens, ...$tokens],
            )->field('c'),
        );

        $uniqueSessionIds = array_values(array_unique($sessionIds));
        if ($uniqueSessionIds !== []) {
            $sessionPlaceholders = implode(', ', array_fill(0, count($uniqueSessionIds), '?'));
            $this->assertSame(
                0,
                (int)Database::sql(
                    "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_snapshot` WHERE `browser_session_id` IN ({$sessionPlaceholders})",
                    $uniqueSessionIds,
                )->field('c'),
            );
            $this->assertSame(
                0,
                (int)Database::sql(
                    'SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_input`'
                    . " WHERE `browser_session_id` IN ({$sessionPlaceholders}) OR `target_session_id` IN ({$sessionPlaceholders})",
                    [...$uniqueSessionIds, ...$uniqueSessionIds],
                )->field('c'),
            );
            $this->assertSame(
                0,
                (int)Database::sql(
                    "SELECT COUNT(*) AS `c` FROM `hilos_analytics_person_event` WHERE `browser_session_id` IN ({$sessionPlaceholders})",
                    $uniqueSessionIds,
                )->field('c'),
            );
            $this->assertSame(
                0,
                (int)Database::sql(
                    'SELECT COUNT(*) AS `c` FROM `hilos_analytics_browser_session_user_agent_change`'
                    . " WHERE `browser_session_id` IN ({$sessionPlaceholders})",
                    $uniqueSessionIds,
                )->field('c'),
            );
            $this->assertSame(
                0,
                (int)Database::sql(
                    'SELECT COUNT(*) AS `c` FROM `hilos_analytics_browser_session_accept_language_change`'
                    . " WHERE `browser_session_id` IN ({$sessionPlaceholders})",
                    $uniqueSessionIds,
                )->field('c'),
            );
        }

        $uniqueSnapshotIds = array_values(array_unique($snapshotIds));
        if ($uniqueSnapshotIds !== []) {
            $snapshotPlaceholders = implode(', ', array_fill(0, count($uniqueSnapshotIds), '?'));
            $this->assertSame(
                0,
                (int)Database::sql(
                    "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_slice` WHERE `snapshot_id` IN ({$snapshotPlaceholders})",
                    $uniqueSnapshotIds,
                )->field('c'),
            );
        }

        if ($visitNos !== []) {
            $visitPlaceholders = implode(', ', array_fill(0, count($visitNos), '?'));
            $this->assertSame(
                0,
                (int)Database::sql(
                    "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_record` WHERE `visit_no` IN ({$visitPlaceholders})",
                    $visitNos,
                )->field('c'),
            );
            $this->assertSame(
                0,
                (int)Database::sql(
                    "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_hold` WHERE `visit_no` IN ({$visitPlaceholders})",
                    $visitNos,
                )->field('c'),
            );
        }

        if ($userIds !== []) {
            $userPlaceholders = implode(', ', array_fill(0, count($userIds), '?'));
            $this->assertSame(
                0,
                (int)Database::sql(
                    "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_user_trace` WHERE `user_id` IN ({$userPlaceholders})",
                    $userIds,
                )->field('c'),
            );
            $this->assertSame(
                0,
                (int)Database::sql(
                    "SELECT COUNT(*) AS `c` FROM `hilos_analytics_person_event` WHERE `user_id` IN ({$userPlaceholders})",
                    $userIds,
                )->field('c'),
            );
        }

        $acceptKeys = $plan->ownedAcceptKeys();
        $acceptPlaceholders = implode(', ', array_fill(0, count($acceptKeys), '?'));
        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_ws_connection` WHERE `accept_key` IN ({$acceptPlaceholders})",
                $acceptKeys,
            )->field('c'),
        );

        $entryKeys = $plan->ownedEntryKeys();
        $entryUnhex = implode(', ', array_fill(0, count($entryKeys), 'UNHEX(?)'));
        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_browser_entry` WHERE `entry_key` IN ({$entryUnhex})",
                $entryKeys,
            )->field('c'),
        );

        $pageKeys = $plan->ownedPageKeys();
        $pageUnhex = implode(', ', array_fill(0, count($pageKeys), 'UNHEX(?)'));
        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_page_session` WHERE `session_key` IN ({$pageUnhex})",
                $pageKeys,
            )->field('c'),
        );
        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_page_view` WHERE `page_key` IN ({$pageUnhex})",
                $pageKeys,
            )->field('c'),
        );

        $actionKeys = $plan->ownedActionKeys();
        $actionUnhex = implode(', ', array_fill(0, count($actionKeys), 'UNHEX(?)'));
        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_user_action` WHERE `action_key` IN ({$actionUnhex})",
                $actionKeys,
            )->field('c'),
        );
        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_user_action_actor` WHERE `action_key` IN ({$actionUnhex})",
                $actionKeys,
            )->field('c'),
        );
        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_visit_event` WHERE `action_key` IN ("
                . implode(', ', array_fill(0, count($actionKeys), '?')) . ')',
                $actionKeys,
            )->field('c'),
        );

        $this->assertSame(
            0,
            (int)Database::sql(
                'SELECT COUNT(*) AS `c` FROM `hilos_analytics_user_agent` WHERE `sha1_hash` = UNHEX(?)',
                [sha1($plan->userAgent)],
            )->field('c'),
        );
        $acceptLanguageHash = sha1($plan->acceptLanguage);
        if (!in_array($acceptLanguageHash, $preservedAcceptLanguageHashes, true)) {
            $this->assertSame(
                0,
                (int)Database::sql(
                    'SELECT COUNT(*) AS `c` FROM `hilos_analytics_accept_language` WHERE `sha1_hash` = UNHEX(?)',
                    [$acceptLanguageHash],
                )->field('c'),
            );
        }

        $pageNames = $plan->ownedPageNames();
        $pageNamePlaceholders = implode(', ', array_fill(0, count($pageNames), '?'));
        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_page` WHERE `page_name` IN ({$pageNamePlaceholders})",
                $pageNames,
            )->field('c'),
        );

        $actionNames = $plan->ownedActionNames();
        $actionNamePlaceholders = implode(', ', array_fill(0, count($actionNames), '?'));
        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_action_name` WHERE `name` IN ({$actionNamePlaceholders})",
                $actionNames,
            )->field('c'),
        );

        $paramsHashes = self::canonicalHashes($plan->ownedPageParams());
        $paramsUnhex = implode(', ', array_fill(0, count($paramsHashes), 'UNHEX(?)'));
        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_page_params` WHERE `sha1_hash` IN ({$paramsUnhex})",
                $paramsHashes,
            )->field('c'),
        );

        $payloadHashes = self::canonicalHashes($plan->ownedPayloads());
        $payloadUnhex = implode(', ', array_fill(0, count($payloadHashes), 'UNHEX(?)'));
        $this->assertSame(
            0,
            (int)Database::sql(
                "SELECT COUNT(*) AS `c` FROM `hilos_analytics_payload_json` WHERE `sha1_hash` IN ({$payloadUnhex})",
                $payloadHashes,
            )->field('c'),
        );
    }
}
