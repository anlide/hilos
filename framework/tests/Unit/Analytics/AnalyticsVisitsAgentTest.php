<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\DTO\BackupVisitCheckSignalData;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerVisitClaimDTO;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Agent\SentSignalOutcome;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Analytics\DTO\AnalyticsVisitsChangedSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsVisitsRestoreCheckedSignalData;
use Hilos\Core\Analytics\VisitClaimData;
use Hilos\Core\Analytics\VisitRestore;
use Hilos\Core\Analytics\VisitRestoreResult;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\VisitClaimOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerVisitClaimDTO;
use Hilos\Socket\Worker\DTO\WorkerVisitSettledDTO;
use Hilos\Socket\Worker\WorkerDTO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class AnalyticsVisitsAgentTest extends TestCase
{
    private const string AGENT = AnalyticsVisitsAgent::AGENT_TYPE;
    private const string MASTER = '1234567890abcdef';
    private const string CLAIM = 'abcdef1234567890abcdef1234567890';

    public function testTheNoticeAndBothRestoreMessagesKeepTheirTypedPayloadAcrossIpc(): void
    {
        $previous = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        try {
            $round = new VisitRestore(str_repeat('b', 32), 'round');
            $check = new BackupVisitCheckSignalData(self::CLAIM, $round);
            $answer = new AnalyticsVisitsRestoreCheckedSignalData(self::CLAIM, $round, VisitRestoreResult::Restored);
            $notice = new AnalyticsVisitsChangedSignalData(2);
            self::assertSame(['inputId' => 2], $notice->toArray());
            $fields = ['claimId' => self::CLAIM, 'freezeAttemptId' => str_repeat('b', 32), 'freezeId' => 'round'];
            foreach ([
                [new AnalyticsWriterAgent(), 'analytics_visits_changed', $notice, ['inputId' => 2]],
                [new AnalyticsVisitsAgent(), HilosSignalConstants::BACKUP_AGENT_VISIT_CHECK, $check, $fields],
                [new BackupAgent(), HilosSignalConstants::ANALYTICS_VISITS_RESTORE_CHECKED, $answer, $fields + ['result' => 'restored']],
            ] as [$sender, $name, $payload, $expected]) {
                $sender->sendToAgent($name, $payload);
                $signal = SignalDTO::fromArray(Hilos::$sr->getNextQueuedSignal()->toArray());
                self::assertSame($name, $signal->signalName->getName());
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                self::assertInstanceOf($payload::class, $signal->data->data);
                self::assertEquals($payload, $signal->data->data);
                self::assertSame($payload::class, $signal->data->data::class);
                self::assertSame($expected, $signal->data->data->toArray());
            }
        } finally {
            Hilos::$sr = $previous;
        }
    }

    public function testANoticeRequiresAnIntegerAfterTheGuard(): void
    {
        foreach ([[], ['inputId' => '2'], ['inputId' => 2.5], ['inputId' => 1], ['inputId' => 0]] as $mistake) {
            try {
                AnalyticsVisitsChangedSignalData::fromArray($mistake);
                self::fail('A work mark is required');
            } catch (InvalidFormatException $failure) {
                self::assertNotSame('', $failure->getMessage());
            }
        }
        $this->expectException(InvalidAgentSignalPayloadException::class);
        $check = new BackupVisitCheckSignalData(self::CLAIM, new VisitRestore(self::CLAIM, null));
        new AnalyticsVisitsAgent()->onSignalAgent(new AgentSignalData($check), 'backup', HilosSignalConstants::ANALYTICS_VISITS_CHANGED);
    }

    public function testNoticesCoalesceWithoutAuthorizingAStartAndStopClearsThem(): void
    {
        $agent = new AnalyticsVisitsAgent();
        $agent->bindLongOperation(static fn () => self::fail('Input alone cannot start publication'));
        $pending = new ReflectionProperty($agent, 'inputChanged');
        self::assertFalse($pending->getValue($agent));
        foreach ([5, 9, 5] as $id) {
            $agent->onSignalAgent(new AgentSignalData(new AnalyticsVisitsChangedSignalData($id)), 'writer',
                HilosSignalConstants::ANALYTICS_VISITS_CHANGED);
            $agent->onTick();
            self::assertTrue($pending->getValue($agent));
        }
        $agent->onStop();
        self::assertFalse($pending->getValue($agent));
    }

    public function testTheWriterReportsALostNoticeWithoutQueuingAnotherSignal(): void
    {
        $previous = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        try {
            $writer = new AnalyticsWriterAgent();
            $writer->resetSentSignals(1);
            $name = HilosSignalConstants::ANALYTICS_VISITS_CHANGED;
            $number = $writer->sendToAgent($name, new AnalyticsVisitsChangedSignalData(3));
            self::assertSame($name, Hilos::$sr->getNextQueuedSignal()->signalName->getName());
            $outcome = new SentSignalOutcome($number, $name, self::AGENT, DeliveryOutcome::Unknown);
            $this->expectOutputRegex('/' . preg_quote($outcome->describe(), '/') . '/');
            self::assertTrue($writer->handleSentSignalOutcome($outcome));
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            Hilos::$sr = $previous;
        }
    }

    public function testTheOptionalStartFieldsStayTypedAndOnlyTravelToTheSingleton(): void
    {
        $old = new AgentStartDTO(self::AGENT);
        self::assertSame(['type' => 'agent_start', 'agentId' => self::AGENT, 'liveAcceptKeys' => []], $old->toArray());
        $restore = new VisitRestore(self::CLAIM, null);
        $order = new PlacementId('west', 2, 1);
        foreach ([
            $old,
            new AgentStartDTO(self::AGENT, [], null, 2, self::MASTER),
            new AgentStartDTO(self::AGENT, [], null, 3, visitRestore: $restore),
            new AgentStartDTO(self::AGENT, [], $order, 4, self::MASTER, new VisitRestore(self::CLAIM, 'round')),
        ] as $start) {
            self::assertEquals($start, WorkerDTO::factoryWorkerDTO($start->toJson()));
        }

        $round = $restore->toArray();
        foreach ([
            ['masterStart' => null], ['masterStart' => 123], ['masterStart' => 'short'], ['masterStart' => strtoupper(self::MASTER)],
            ['visitRestore' => null], ['visitRestore' => []], ['visitRestore' => ['freezeAttemptId' => self::CLAIM]],
            ['visitRestore' => ['freezeAttemptId' => 'short'] + $round], ['visitRestore' => ['freezeId' => 1] + $round],
            ['visitRestore' => ['freezeId' => 'round'] + $round], ['visitRestore' => $round, 'placementId' => $order->toArray()],
            ['agentId' => 'writer', 'masterStart' => self::MASTER], ['agentId' => self::AGENT . ':1', 'visitRestore' => $round],
        ] as $mistake) {
            $this->assertMalformed($mistake + $old->toArray());
        }
    }

    /** A valid restore waits for the report. An unlabelled or wrong-mode start stays ineligible. */
    public function testNoClaimBeforeTheReportOrWithoutAnEligibleDispatch(): void
    {
        $cluster = Hilos::$cluster;
        $env = Hilos::$env;
        try {
            Hilos::$cluster = new ClusterContext();
            Hilos::$env = new EnvAccessor();
            self::assertFalse(Hilos::$cluster->isEnabled());
            foreach ([null, new VisitRestore(self::CLAIM, null), new VisitRestore(self::CLAIM, 'cluster')] as $restore) {
                $agent = new AnalyticsVisitsAgent();
                $agent->bindPlacement(null, 3, $restore === null ? null : self::MASTER, $restore);
                $agent->onStart();
                $agent->onTick();
                $retry = new ReflectionProperty(AnalyticsVisitsAgent::class, 'retryAtMs');
                $before = $retry->getValue($agent);
                self::assertSame($restore !== null && $restore->freezeId === null, $before !== null);
                // Ineligible starts see a live channel. The eligible one loses its link before the tick.
                $agent->afterStartReport(static fn (): bool => $before === null, static fn () => self::fail('Unexpected request'),
                    static fn () => self::fail('Unexpected IPC frame'));
                $agent->onTick();
                self::assertSame($before, $retry->getValue($agent));
                self::assertNull(new ReflectionProperty(AnalyticsVisitsAgent::class, 'lastFailure')->getValue($agent));
                $agent->onStop();
                self::assertNull($retry->getValue($agent));
            }
        } finally {
            Hilos::$cluster = $cluster;
            Hilos::$env = $env;
        }
    }

    public function testTheCheckNeedsBothCoordinatesAndTheReplyNeedsAKnownResult(): void
    {
        $check = new BackupVisitCheckSignalData(self::CLAIM, new VisitRestore(str_repeat('b', 32), null));
        $fields = $check->toArray();
        foreach ([
            [BackupVisitCheckSignalData::class, array_diff_key($fields, ['freezeId' => null])],
            [BackupVisitCheckSignalData::class, ['claimId' => self::MASTER] + $fields],
            [AnalyticsVisitsRestoreCheckedSignalData::class, $fields],
            [AnalyticsVisitsRestoreCheckedSignalData::class, ['result' => 'pending'] + $fields],
        ] as [$class, $frame]) {
            try {
                $class::fromArray($frame);
                self::fail('The check must carry complete coordinates and a typed decision');
            } catch (InvalidFormatException $failure) {
                self::assertNotSame('', $failure->getMessage());
            }
        }
        $this->expectException(InvalidAgentSignalPayloadException::class);
        new AnalyticsVisitsAgent()->onSignalAgent(new AgentSignalData($check), 'backup', HilosSignalConstants::ANALYTICS_VISITS_RESTORE_CHECKED);
    }

    public function testNumberedRequestReliableAnswerAndSettlementCarryNoHeadCoordinates(): void
    {
        $claim = new VisitClaimData(self::AGENT, self::MASTER, 7, self::CLAIM, null, false);
        $request = new WorkerVisitClaimDTO($claim, 13, 123456);
        self::assertSame(DeliveryClass::Request, $request::delivery());
        self::assertSame([
            'type' => 'worker_visit_claim', 'agentId' => self::AGENT, 'masterStart' => self::MASTER, 'startSequence' => 7,
            'claimId' => self::CLAIM, 'requireNewPlace' => false, 'requestId' => 13, 'deadlineAtMs' => 123456,
        ], $request->toArray());
        self::assertEquals($request, WorkerDTO::factoryWorkerDTO($request->toJson()));
        foreach (DeliveryOutcome::cases() as $outcome) {
            $answer = new VisitClaimOutcomeDTO(self::AGENT, self::CLAIM, 13, $outcome);
            self::assertSame(DeliveryClass::Reliable, $answer::delivery());
            self::assertEquals($answer, WorkerDTO::factoryWorkerDTO($answer->toJson()));
        }
        $settled = new WorkerVisitSettledDTO(self::AGENT, self::CLAIM, true);
        self::assertSame(DeliveryClass::Reliable, $settled::delivery());
        self::assertEquals($settled, WorkerDTO::factoryWorkerDTO($settled->toJson()));
        $this->assertMalformed(['installed' => 1] + $settled->toArray());
        $this->assertMalformed(['outcome' => 'pending'] + $answer->toArray());
        $this->assertMalformed(['requestId' => 0] + $answer->toArray());
        foreach ([
            ['requestId' => 0], ['startSequence' => 0], ['deadlineAtMs' => -1], ['masterStart' => self::CLAIM],
            ['claimId' => self::MASTER], ['requireNewPlace' => 'false'], ['requireNewPlace' => true], ['placementId' => null],
        ] as $mistake) {
            $this->assertMalformed($mistake + $request->toArray());
        }
        $this->expectException(PeerTransportException::class);
        PeerVisitClaimDTO::fromArray(['authorityTerm' => 1] + $claim->toArray());
    }

    /** @param array<string, mixed> $frame Ordinary format mistake */
    private function assertMalformed(array $frame): void
    {
        try {
            WorkerDTO::factoryWorkerDTO(json_encode($frame, JSON_THROW_ON_ERROR));
            self::fail('Unexpectedly accepted a malformed ' . $frame[WorkerDTO::TYPE]);
        } catch (InvalidFormatException $failure) {
            self::assertNotSame('', $failure->getMessage());
        }
    }
}
