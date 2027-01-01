<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use DirectoryIterator;
use Hilos\Cluster\Admission\NodeAdmissionOutcome;
use Hilos\Cluster\Admission\NodeAdmissionResult;
use Hilos\Cluster\Admission\NodeWorkReadiness;
use Hilos\Cluster\Consensus\VoterChangeOutcome;
use Hilos\Cluster\Consensus\VoterChangeResult;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerClientFanoutDTO;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerCommandReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerLeaderCommandDTO;
use Hilos\Cluster\Peer\DTO\PeerLeaderCommandResultDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerRtReplicaOfferDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerSourceInterestAnsweredDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsChange;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsPicture;
use Hilos\Cluster\Peer\Topic\RtClaimsChange;
use Hilos\Cluster\Peer\Topic\RtClaimsPicture;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Cluster\Placement\NodePlacementModeResult;
use Hilos\Cluster\Placement\NodeUncordonOutcome;
use Hilos\Constants\CliCommands;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Files\Upload\DTO\UploadMemoryReservationData;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Checks delivery declarations for the peer frame types discovered through the PSR-4 layout. */
final class PeerFrameDeliveryDeclarationTest extends TestCase
{
    /** Every concrete frame in the DTO directory must supply a complete declaration. */
    public function testEveryConcretePeerFrameDeclaresDelivery(): void
    {
        $markedTypes = [
            PeerAgentStatusDTO::class,
            PeerCommandReplyDTO::class,
            PeerDbSyncDTO::class,
            PeerNodeDrainDTO::class,
            PeerPlaceAgentDTO::class,
            PeerPlacementModeDTO::class,
            PeerStopAgentDTO::class,
            PeerRtReplicaOfferDTO::class,
            PeerSignalDTO::class,
            PeerSourceInterestAnsweredDTO::class,
        ];
        $count = 0;
        foreach (new DirectoryIterator(dirname(__DIR__, 4) . '/backend/Cluster/Peer/DTO') as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $class = 'Hilos\\Cluster\\Peer\\DTO\\' . $file->getBasename('.php');
            if (!class_exists($class) || !is_subclass_of($class, PeerDTO::class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            $delivery = $class::delivery();
            $this->assertOrderGroups($delivery, $class);
            self::assertSame(in_array($class, $markedTypes, true), $delivery->carriesAfter(), $class);
            ++$count;
        }

        self::assertSame(54, $count, 'Concrete peer frame count changed');
    }

    /**
     * @param array<string, string> $meta Declared delivery of the carried signal
     * @param DeliveryClass $agentClass Expected agent frame class
     * @param DeliveryClass $clientClass Expected browser frame class
     */
    #[TestWith([[], DeliveryClass::Request, DeliveryClass::Reliable])]
    #[TestWith([[SignalDelivery::META_KEY => 'unconfirmed'], DeliveryClass::Unguaranteed, DeliveryClass::Unguaranteed])]
    public function testPeerSignalFramesDeclareDelivery(array $meta, DeliveryClass $agentClass, DeliveryClass $clientClass): void
    {
        $agent = new PeerSignalDTO('a', 'b', 'reader', null, self::signal(SignalTypeConstants::AGENT_SIGNAL, $meta));
        self::assertEquals(new PeerFrameDelivery($agentClass, PeerLane::Control, afterWrites: true, orderGroups: [PeerOrderGroup::Agent]),
            $agent->frameDelivery());
        self::assertTrue($agent->frameDelivery()->carriesAfter());

        $client = new PeerClientSignalDTO('a', 'b', 'viewer', self::signal(SignalTypeConstants::WS_USER, $meta));
        $fanout = new PeerClientFanoutDTO('a', self::signal(SignalTypeConstants::WS_ALL, $meta));
        $clientDelivery = new PeerFrameDelivery($clientClass, PeerLane::Control, afterWrites: false, orderGroups: []);
        self::assertEquals($clientDelivery, $client->frameDelivery());
        self::assertEquals($clientDelivery, $fanout->frameDelivery());
    }

    /**
     * @param PeerDTO $frame Frame with an instance-specific declaration
     * @param PeerFrameDelivery $expected Delivery declared for the decoded instance
     */
    #[DataProvider('instanceDeliveries')]
    public function testPeerInstancesDeclareAfterAndGroups(PeerDTO $frame, PeerFrameDelivery $expected): void
    {
        $original = $frame->toJson();
        $line = PeerSessionWire::packAfter($original, $frame->frameDelivery(), 18);
        $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $parsed = PeerDTO::fromWireData($data, $line);
        self::assertEquals($expected, $parsed->frameDelivery());
        self::assertSame($expected->afterWrites ? 18 : null, PeerSessionWire::afterOf($parsed, $data));
        if (!$expected->afterWrites) {
            self::assertSame($original, $line);
        }
    }

    /** @return array<string, array{PeerDTO, PeerFrameDelivery}> Declarations selected by the topic, reply, or signal portion */
    public static function instanceDeliveries(): array
    {
        $claims = new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, afterWrites: true, orderGroups: []);
        $refusals = new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, afterWrites: true, orderGroups: [PeerOrderGroup::Agent]);
        $membership = new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]);
        $unmarked = new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, afterWrites: false, orderGroups: []);
        $topic = PeerTopicName::BrowserConnections;
        $close = new ConnectionsOrder(1, 'node-b', 'start-b', ConnectionsOrderKind::Close, acceptKey: 'tab-a');
        $leave = new ConnectionsOrder(2, 'node-b', 'start-b', ConnectionsOrderKind::LeaveGroups, acceptKey: 'tab-b', throughMembershipGeneration: 3);
        $connection = new ConnectionsOrder(3, 'node-b', 'start-b', ConnectionsOrderKind::ReassessConnection, acceptKey: 'tab-c');
        $user = new ConnectionsOrder(4, 'node-b', 'start-b', ConnectionsOrderKind::ReassessUser, userId: 7);
        $applied = new ConnectionsApplied('node-a', 'start-a', 1);
        $removed = new ConnectionsApplied('node-a', 'start-a', 2);
        $status = PeerAgentStatusDTO::started('reader', '1', 1);
        $verdict = PeerPlacementVerdictDTO::placed('reader', '1', 'node-b')->withAuthorityTerm(2);
        $leaderCommandResult = new PeerLeaderCommandResultDTO(
            new PeerLeaderCommandDTO('node-b', 2),
            new NodePlacementModeOutcome(NodePlacementModeResult::Applied, null, NodePlacementMode::Blocked, 3, true),
        );
        $uncordonResult = new PeerLeaderCommandResultDTO(
            new PeerLeaderCommandDTO('node-b', 2, CliCommands::CLUSTER_UNCORDON, false),
            new NodeUncordonOutcome(
                new NodePlacementModeOutcome(NodePlacementModeResult::Applied, null, NodePlacementMode::Open, 4, true),
                'none', NodeWorkReadiness::Ready, null,
            ),
        );
        $joinResult = new PeerLeaderCommandResultDTO(
            new PeerLeaderCommandDTO('node-b', 2, CliCommands::CLUSTER_JOIN),
            new NodeAdmissionOutcome('node-b', NodeAdmissionResult::Pending, null, null, null, null, null, false, null),
        );
        $voteResult = new PeerLeaderCommandResultDTO(
            new PeerLeaderCommandDTO('node-b', 2, CliCommands::CLUSTER_VOTE_GRANT, voterSetNumber: 1, changeId: 'd00000000000000d'),
            new VoterChangeOutcome(VoterChangeResult::Unknown),
        );
        $upload = new PeerSignalDTO('a', 'b', 'reader', null,
            self::signal(SignalTypeConstants::FRAME_BINARY, [SignalDelivery::META_KEY => SignalDelivery::Unconfirmed->value]),
            new UploadMemoryReservationData('window', 'portion', 1));

        return [
            'claims snapshot' => [new PeerTopicSnapshotDTO(PeerTopicName::RtClaims, 1, new RtClaimsPicture([])), $claims],
            'claims change' => [new PeerTopicChangeDTO(PeerTopicName::RtClaims, 2, new RtClaimsChange([])), $claims],
            'refusals snapshot' => [new PeerTopicSnapshotDTO(PeerTopicName::RtClaimRefusals, 1, new RtClaimRefusalsPicture([])), $refusals],
            'refusals change' => [new PeerTopicChangeDTO(PeerTopicName::RtClaimRefusals, 2, new RtClaimRefusalsChange([])), $refusals],
            'membership snapshot' => [PeerTestMembership::snapshot(), $membership],
            'source interest change' => [PeerSourceInterestFrames::change([], [], 2), $unmarked],
            'connections index snapshot' => [
                new PeerTopicSnapshotDTO($topic, 1, new ConnectionsPicture(['tab'])), $unmarked,
            ],
            'connections index change' => [
                new PeerTopicChangeDTO($topic, 2, new ConnectionsChange(['opened'], ['closed'])), $unmarked,
            ],
            'connections snapshot with close, leave and applied' => [
                new PeerTopicSnapshotDTO($topic, 1, new ConnectionsPicture(['tab'], [$close, $leave], [$applied])), $unmarked,
            ],
            'connections change with close, leave, removals and applied' => [
                new PeerTopicChangeDTO($topic, 2, new ConnectionsChange([], [], [$close, $leave], [3, 4], [$applied], [$removed])), $unmarked,
            ],
            'connections snapshot with connection reassessment' => [
                new PeerTopicSnapshotDTO($topic, 1, new ConnectionsPicture([], [$connection])), $claims,
            ],
            'connections snapshot with user reassessment' => [
                new PeerTopicSnapshotDTO($topic, 1, new ConnectionsPicture([], [$user])), $claims,
            ],
            'connections change with connection reassessment' => [
                new PeerTopicChangeDTO($topic, 2, new ConnectionsChange([], [], [$connection])), $claims,
            ],
            'connections change with user reassessment' => [
                new PeerTopicChangeDTO($topic, 2, new ConnectionsChange([], [], [$user])), $claims,
            ],
            'status reply' => [
                new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $status),
                new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, afterWrites: true, orderGroups: [PeerOrderGroup::Agent]),
            ],
            'placement verdict reply' => [
                new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $verdict),
                new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Agent]),
            ],
            'placement mode reply' => [
                new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: new PeerPlacementModeStatusDTO(NodePlacementMode::Blocked, 3)),
                new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]),
            ],
            'drain reply' => [
                new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: new PeerNodeDrainStatusDTO('start', 3, 0, 'none')),
                new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]),
            ],
            'leader command reply' => [
                new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $leaderCommandResult),
                new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]),
            ],
            'uncordon reply' => [
                new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $uncordonResult),
                new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]),
            ],
            'join reply' => [
                new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $joinResult),
                new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]),
            ],
            'vote reply' => [
                new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $voteResult),
                new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]),
            ],
            'upload reservation' => [
                $upload,
                new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Data, afterWrites: false, orderGroups: []),
            ],
        ];
    }

    public function testUploadPortionDeclaresDelivery(): void
    {
        $this->assertOrderGroups(PeerSignalDTO::uploadPortionDelivery(), PeerSignalDTO::class . '::uploadPortionDelivery');
        $delivery = new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Data, afterWrites: false, orderGroups: []);
        self::assertEquals($delivery, PeerSignalDTO::uploadPortionDelivery());
    }

    /**
     * @param string $type Type of signal carried by the frame
     * @param array<string, string> $meta Signal envelope metadata
     * @return SignalDTO Signal for a peer frame declaration
     */
    private static function signal(string $type, array $meta): SignalDTO
    {
        return new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType($type), new SignalName('progress'), new SignalData(), $meta);
    }

    /**
     * @param PeerFrameDelivery $delivery Declaration returned by the frame type
     * @param string $source Frame type or variant to identify in a failure
     */
    private function assertOrderGroups(PeerFrameDelivery $delivery, string $source): void
    {
        self::assertTrue(array_is_list($delivery->orderGroups), "$source must declare a list of order groups");
        $seen = [];
        foreach ($delivery->orderGroups as $group) {
            self::assertInstanceOf(PeerOrderGroup::class, $group, $source);
            self::assertArrayNotHasKey($group->value, $seen, "$source repeats the $group->value order group");
            $seen[$group->value] = true;
        }
    }
}
