<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Fixtures;

use Closure;
use Hilos\Core\Analytics\AnalyticsVisitAuthority;
use Hilos\Core\Analytics\AnalyticsVisitHoldPlan;
use Hilos\Core\Analytics\AnalyticsVisitPublication;
use Hilos\Core\Analytics\AnalyticsVisitPublicationReader;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Core\Analytics\AnalyticsVisitStart;
use Hilos\Core\Analytics\AnalyticsVisitStep;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\ConfirmedVisitAdmission;
use Hilos\Core\Analytics\VisitClaimData;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Hilos;
use PHPUnit\Framework\Assert;
use Throwable;

/** Drive the standalone writer on Chat's mounted collections with a confirmed local dispatch. */
final class VisitPublicationFixture
{
    /**
     * Runs a pass through one publication switch and cleanup.
     *
     * @param int $sequence Agent start sequence within the test master
     * @return AnalyticsVisitPublication Ready publication as seen by a reader
     * @throws Throwable When the writer cannot complete the pass or the result cannot be read or verified
     */
    public static function publish(int $sequence = 1): AnalyticsVisitPublication
    {
        self::asWriter(static function () use ($sequence): void {
            $start = new AnalyticsVisitStart(null, $sequence, '1234567890abcdef');
            $claim = $start->prepareClaim();
            $dispatch = new VisitClaimData(
                AnalyticsVisitsAgent::AGENT_TYPE, $claim->masterStart, $sequence, $claim->claimId, null, $claim->requireNewPlace(),
            );
            $owner = AnalyticsVisitAuthority::acquire($start, new ConfirmedVisitAdmission($dispatch));
            $pass = AnalyticsVisitPublisher::start($owner);
            $switches = 0;
            do {
                $step = $pass->step();
                if ($step === AnalyticsVisitStep::Published) {
                    ++$switches;
                }
            } while ($step === AnalyticsVisitStep::More || $step === AnalyticsVisitStep::Published);
            Assert::assertSame(AnalyticsVisitStep::Finished, $step);
            Assert::assertSame(1, $switches);
        });
        $result = new AnalyticsVisitPublicationReader()->read();
        Assert::assertSame('ready', $result->state);
        return $result;
    }

    /**
     * Commits holds on PRIMARY under the visit writer's declared grant.
     *
     * @param int $snapshotId Session version that retains the held numbers
     * @param AnalyticsVisitHoldPlan ...$holds Number witnesses to store
     * @throws Throwable When the grant, staging or commit fails
     */
    public static function stageHolds(int $snapshotId, AnalyticsVisitHoldPlan ...$holds): void
    {
        self::asWriter(static function () use ($snapshotId, $holds): void {
            Database::transaction(DatabaseNames::PRIMARY, static function () use ($snapshotId, $holds): void {
                Hilos::$db->analyticsVisitHolds->actions->stage($snapshotId, ...$holds);
            });
        });
    }

    /**
     * Commits the people of one session version on PRIMARY under the visit writer's declared grant.
     *
     * @param int $snapshotId Session version the people belong to
     * @param int ...$userIds Distinct account numbers to store
     * @throws Throwable When the grant, staging or commit fails
     */
    public static function stageUserTraces(int $snapshotId, int ...$userIds): void
    {
        self::asWriter(static function () use ($snapshotId, $userIds): void {
            Database::transaction(DatabaseNames::PRIMARY, static function () use ($snapshotId, $userIds): void {
                Hilos::$db->analyticsVisitUserTraces->actions->stage($snapshotId, ...$userIds);
            });
        });
    }

    /**
     * Releases the writer's ownership and source interests when the operation ends.
     *
     * @param Closure(): void $operation Work run in the writer's execution frame
     * @throws Throwable When claiming the grant or running the operation fails
     */
    private static function asWriter(Closure $operation): void
    {
        $type = AnalyticsVisitsAgent::AGENT_TYPE;
        try {
            OwnershipDeclaration::claimDb(AnalyticsVisitsAgent::class, $type);
            ExecutionContext::run(new ExecutionFrame(agentId: $type), $operation);
        } finally {
            TruthSourceRegistry::unregisterAgent($type);
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($type));
        }
    }
}
