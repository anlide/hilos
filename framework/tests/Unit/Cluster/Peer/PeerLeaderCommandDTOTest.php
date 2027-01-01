<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Admission\NodeAdmissionOutcome;
use Hilos\Cluster\Admission\NodeAdmissionRefusal;
use Hilos\Cluster\Admission\NodeAdmissionResult;
use Hilos\Cluster\Admission\NodeWorkReadiness;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\Consensus\VoterChangeOutcome;
use Hilos\Cluster\Consensus\VoterChangeRefusal;
use Hilos\Cluster\Consensus\VoterChangeResult;
use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerLeaderCommandDTO;
use Hilos\Cluster\Peer\DTO\PeerLeaderCommandResultDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Cluster\Placement\NodePlacementModeRefusal;
use Hilos\Cluster\Placement\NodePlacementModeResult;
use Hilos\Cluster\Placement\NodeUncordonOutcome;
use Hilos\Constants\CliCommands;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PeerLeaderCommandDTOTest extends TestCase
{
    /** Voter set that the change below created, as it travels */
    private const array VOTER_SET = [
        'term' => 7,
        'number' => 2,
        'voters' => [
            ['nodeId' => 'Node-A', 'fileId' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'],
            ['nodeId' => 'Node-B', 'fileId' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'],
        ],
        'changeId' => self::CHANGE_ID,
    ];

    private const string CHANGE_ID = '0123456789abcdef';

    /**
     * @param string $name Command selected by the caller
     * @param string $wireName Expected command on the wire
     */
    #[TestWith([CliCommands::CLUSTER_CORDON, 'cluster:cordon'])]
    #[TestWith([CliCommands::CLUSTER_JOIN, 'cluster:join'])]
    public function testCommandTravelsInARequestEnvelope(string $name, string $wireName): void
    {
        $command = new PeerLeaderCommandDTO('Node-B', 7, $name);
        $coordinates = new PeerRequestWire(17, 1_764_600_030_000);
        $line = $coordinates->line($command);
        $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([
            'type' => 'peer_leader_command',
            'requestId' => 17,
            'deadlineAtMs' => 1_764_600_030_000,
            'command' => $wireName,
            'nodeId' => 'Node-B',
            'authorityTerm' => 7,
        ], $data);
        self::assertEquals($command, PeerDTO::fromWire($line));
        self::assertEquals($coordinates, PeerRequestWire::envelopeOf($data));
        self::assertEquals(
            new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]),
            $command->frameDelivery(),
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUncordonStatesItsConsentToEndADrain(bool $cancelDrain): void
    {
        $command = new PeerLeaderCommandDTO('Node-B', 7, CliCommands::CLUSTER_UNCORDON, $cancelDrain);
        $line = new PeerRequestWire(17, 1_764_600_030_000)->line($command);

        self::assertSame([
            'type' => 'peer_leader_command',
            'requestId' => 17,
            'deadlineAtMs' => 1_764_600_030_000,
            'command' => 'cluster:uncordon',
            'nodeId' => 'Node-B',
            'authorityTerm' => 7,
            'cancelDrain' => $cancelDrain,
        ], json_decode($line, true, flags: JSON_THROW_ON_ERROR));
        self::assertEquals($command, PeerDTO::fromWire($line));
    }

    /**
     * @param string $name Vote command selected by the caller
     * @param ?int $number Number of the voter set the change starts from
     */
    #[TestWith(['cluster:vote:grant', 1])]
    #[TestWith(['cluster:vote:revoke', 3])]
    #[TestWith(['cluster:vote:status', 4])]
    #[TestWith(['cluster:vote:status', null], 'a status request that has chosen no number')]
    public function testAVoteCommandNamesItsChangeAndTheNumberItStartsFrom(string $name, ?int $number): void
    {
        $command = new PeerLeaderCommandDTO('Node-B', 7, $name, voterSetNumber: $number, changeId: self::CHANGE_ID);
        $line = new PeerRequestWire(17, 1_764_600_030_000)->line($command);

        self::assertSame([
            'type' => 'peer_leader_command',
            'requestId' => 17,
            'deadlineAtMs' => 1_764_600_030_000,
            'command' => $name,
            'nodeId' => 'Node-B',
            'authorityTerm' => 7,
            'voterSetNumber' => $number,
            'changeId' => '0123456789abcdef',
        ], json_decode($line, true, flags: JSON_THROW_ON_ERROR));
        self::assertEquals($command, PeerDTO::fromWire($line));
    }

    /**
     * @param NodePlacementModeOutcome|NodeAdmissionOutcome $outcome Command result and node view to serialize
     * @param array<string, mixed> $resultFields Expected wire fields for that result
     */
    #[DataProvider('commandResults')]
    public function testResultRoundTripsAsTheReplyOfACompletedRequest(
        NodePlacementModeOutcome|NodeAdmissionOutcome $outcome,
        array $resultFields,
    ): void {
        $join = $outcome instanceof NodeAdmissionOutcome;
        $command = $join ? new PeerLeaderCommandDTO('Node-B', 7, CliCommands::CLUSTER_JOIN) : new PeerLeaderCommandDTO('Node-B', 7);
        $result = new PeerLeaderCommandResultDTO($command, $outcome);
        $completed = new PeerRequestOutcomeDTO(17, DeliveryOutcome::Done, reply: $result);

        self::assertSame([
            PeerDTO::TYPE => PeerRequestOutcomeDTO::MESSAGE_TYPE,
            PeerRequestOutcomeDTO::FIELD_REQUEST_ID => 17,
            PeerRequestOutcomeDTO::FIELD_OUTCOME => DeliveryOutcome::Done->value,
            PeerRequestOutcomeDTO::FIELD_REPLY => [
                'type' => 'peer_leader_command_result',
                'command' => $join ? 'cluster:join' : 'cluster:cordon',
                'nodeId' => 'Node-B',
                'authorityTerm' => 7,
            ] + $resultFields,
        ], json_decode($completed->toJson(), true, flags: JSON_THROW_ON_ERROR));
        $decoded = PeerDTO::fromWire($completed->toJson());
        self::assertInstanceOf(PeerRequestOutcomeDTO::class, $decoded);
        self::assertSame(17, $decoded->requestId);
        self::assertSame(DeliveryOutcome::Done, $decoded->outcome);
        self::assertInstanceOf(PeerLeaderCommandResultDTO::class, $decoded->reply);
        self::assertEquals($outcome, $decoded->reply->outcome);
        self::assertTrue($decoded->reply->matchesRequest($command));
        $otherCommand = $join ? CliCommands::CLUSTER_CORDON : CliCommands::CLUSTER_JOIN;
        self::assertFalse($decoded->reply->matchesRequest(new PeerLeaderCommandDTO('Node-B', 7, $otherCommand)));
        self::assertFalse($decoded->reply->matchesRequest(new PeerLeaderCommandDTO('node-b', 7, $command->command)));
        self::assertFalse($decoded->reply->matchesRequest(new PeerLeaderCommandDTO('Node-B', 8, $command->command)));
        self::assertFalse(PeerRequestWire::isApplicationRequest($decoded->reply->getType()));
        self::assertEquals(
            new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]),
            $decoded->reply->frameDelivery(),
        );
    }

    /** @return iterable<string, array{NodePlacementModeOutcome|NodeAdmissionOutcome, array<string, mixed>}> Decisions and their exact fields */
    public static function commandResults(): iterable
    {
        yield 'cordon applied' => [
            new NodePlacementModeOutcome(NodePlacementModeResult::Applied, null, NodePlacementMode::Blocked, 3, false),
            ['result' => 'applied', 'refusal' => null, 'mode' => 'blocked', 'revision' => 3, 'confirmed' => false],
        ];
        yield 'cordon refused' => [
            new NodePlacementModeOutcome(NodePlacementModeResult::Refused, NodePlacementModeRefusal::NoQuorum, NodePlacementMode::Open, 0, true),
            ['result' => 'refused', 'refusal' => 'no_quorum', 'mode' => 'open', 'revision' => 0, 'confirmed' => true],
        ];
        yield 'cordon unknown' => [
            new NodePlacementModeOutcome(NodePlacementModeResult::Unknown, null, null, null, false),
            ['result' => 'unknown', 'refusal' => null, 'mode' => null, 'revision' => null, 'confirmed' => false],
        ];
        foreach ([
            ['admitted', NodeAdmissionResult::Admitted, 'ready', NodeWorkReadiness::Ready, false],
            ['already_admitted', NodeAdmissionResult::AlreadyAdmitted, 'waiting_placement_mode', NodeWorkReadiness::WaitingPlacementMode, false],
            ['rejoined', NodeAdmissionResult::Rejoined, 'placement_blocked', NodeWorkReadiness::PlacementBlocked, false],
            ['already_admitted', NodeAdmissionResult::AlreadyAdmitted, 'no_declared_capacity', NodeWorkReadiness::NoDeclaredCapacity, true],
        ] as [$wireResult, $result, $wireReadiness, $readiness, $hasVote]) {
            yield $wireResult . ' ' . $wireReadiness => [
                new NodeAdmissionOutcome('Node-B', $result, null, null, 'Store', NodeRole::Master, 'run-B', $hasVote, $readiness),
                ['result' => $wireResult, 'refusal' => null, 'refusalDetail' => null, 'name' => 'Store', 'role' => 'master',
                    'acceptedStart' => 'run-B', 'hasVote' => $hasVote, 'workReadiness' => $wireReadiness],
            ];
        }
        yield 'pending before a registry entry' => [
            new NodeAdmissionOutcome('Node-B', NodeAdmissionResult::Pending, null, null, null, null, null, true, null),
            ['result' => 'pending', 'refusal' => null, 'refusalDetail' => null, 'name' => null, 'role' => null,
                'acceptedStart' => null, 'hasVote' => true, 'workReadiness' => null],
        ];
        yield 'known node reconnecting' => [
            new NodeAdmissionOutcome('Node-B', NodeAdmissionResult::Pending, null, null, 'Store', NodeRole::Slave, null, false, null),
            ['result' => 'pending', 'refusal' => null, 'refusalDetail' => null, 'name' => 'Store', 'role' => 'slave',
                'acceptedStart' => null, 'hasVote' => false, 'workReadiness' => null],
        ];
        yield 'known node offline' => [
            new NodeAdmissionOutcome('Node-B', NodeAdmissionResult::Refused, NodeAdmissionRefusal::NodeOffline, null, 'Store',
                NodeRole::Slave, null, false, null),
            ['result' => 'refused', 'refusal' => 'node_offline', 'refusalDetail' => null, 'name' => 'Store', 'role' => 'slave',
                'acceptedStart' => null, 'hasVote' => false, 'workReadiness' => null],
        ];
        foreach ([
            'not_leader' => NodeAdmissionRefusal::NotLeader,
            'no_quorum' => NodeAdmissionRefusal::NoQuorum,
            'unknown_node' => NodeAdmissionRefusal::UnknownNode,
            'handshake_refused' => NodeAdmissionRefusal::HandshakeRefused,
        ] as $wire => $refusal) {
            $detail = $refusal === NodeAdmissionRefusal::HandshakeRefused ? 'Incompatible peer limits' : null;
            yield $wire => [
                new NodeAdmissionOutcome('Node-B', NodeAdmissionResult::Refused, $refusal, $detail, null, null, null, false, null),
                ['result' => 'refused', 'refusal' => $wire, 'refusalDetail' => $detail, 'name' => null, 'role' => null,
                    'acceptedStart' => null, 'hasVote' => false, 'workReadiness' => null],
            ];
        }
    }

    /**
     * @param bool $cancelDrain Consent stated by the request
     * @param NodeUncordonOutcome $outcome Decision with what the leader holds of the node
     * @param array<string, mixed> $resultFields Expected wire fields for that decision
     */
    #[DataProvider('uncordonResults')]
    public function testUncordonResultRoundTripsWithTheConsentItAnswers(bool $cancelDrain, NodeUncordonOutcome $outcome, array $resultFields): void
    {
        $command = new PeerLeaderCommandDTO('Node-B', 7, CliCommands::CLUSTER_UNCORDON, $cancelDrain);
        $wire = new PeerRequestOutcomeDTO(17, DeliveryOutcome::Done, reply: new PeerLeaderCommandResultDTO($command, $outcome))->toJson();

        self::assertSame([
            'type' => 'peer_leader_command_result',
            'command' => 'cluster:uncordon',
            'nodeId' => 'Node-B',
            'authorityTerm' => 7,
            'cancelDrain' => $cancelDrain,
        ] + $resultFields, json_decode($wire, true, flags: JSON_THROW_ON_ERROR)[PeerRequestOutcomeDTO::FIELD_REPLY]);
        $reply = PeerDTO::fromWire($wire)->reply;
        self::assertInstanceOf(PeerLeaderCommandResultDTO::class, $reply);
        self::assertEquals($outcome, $reply->outcome);
        self::assertTrue($reply->matchesRequest($command));
        self::assertFalse($reply->matchesRequest(new PeerLeaderCommandDTO('Node-B', 7, CliCommands::CLUSTER_UNCORDON, !$cancelDrain)));
        self::assertFalse($reply->matchesRequest(new PeerLeaderCommandDTO('Node-B', 7)));
    }

    /** @return iterable<string, array{bool, NodeUncordonOutcome, array<string, mixed>}> Consent, decision and its exact fields */
    public static function uncordonResults(): iterable
    {
        foreach ([
            ['drain none, entrance open', false, 'none', true, 'ready', 'open'],
            ['drain complete, entrance still closed', false, 'complete', true, 'no_declared_capacity', 'closed'],
            ['drain in progress, browsers still leaving', true, 'in_progress', true, 'ready', 'leaving'],
            ['drain partial, port on its way back', true, 'partial', true, 'ready', 'starting'],
            ['record not read, mode not stated yet', true, null, false, 'waiting_placement_mode', null],
            ['blocked again since', false, 'none', true, 'placement_blocked', null],
        ] as [$case, $cancelDrain, $drain, $confirmed, $readiness, $entrance]) {
            yield 'applied: ' . $case => [
                $cancelDrain,
                new NodeUncordonOutcome(
                    new NodePlacementModeOutcome(NodePlacementModeResult::Applied, null, NodePlacementMode::Open, 4, $confirmed),
                    $drain, NodeWorkReadiness::from($readiness), $entrance === null ? null : BrowserEntranceState::from($entrance),
                ),
                ['result' => 'applied', 'refusal' => null, 'mode' => 'open', 'revision' => 4, 'confirmed' => $confirmed,
                    'drain' => $drain, 'workReadiness' => $readiness, 'browserEntrance' => $entrance],
            ];
        }
        foreach ([
            ['not_leader', false, null], ['no_quorum', false, 'none'], ['mode_unconfirmed', false, 'complete'], ['busy', false, null],
            ['busy', true, 'in_progress'], ['node_refused', true, 'partial'], ['drain_active', false, 'in_progress'],
            ['drain_active', false, 'partial'], ['drain_unconfirmed', false, null],
        ] as [$refusal, $cancelDrain, $drain]) {
            yield "refused: {$refusal}, drain " . ($drain ?? 'not read') => [
                $cancelDrain,
                new NodeUncordonOutcome(
                    new NodePlacementModeOutcome(
                        NodePlacementModeResult::Refused, NodePlacementModeRefusal::from($refusal), NodePlacementMode::Blocked, 3, true,
                    ),
                    $drain, null, null,
                ),
                ['result' => 'refused', 'refusal' => $refusal, 'mode' => 'blocked', 'revision' => 3, 'confirmed' => true,
                    'drain' => $drain, 'workReadiness' => null, 'browserEntrance' => null],
            ];
        }
        yield 'refused: no record of the node' => [
            false,
            new NodeUncordonOutcome(
                new NodePlacementModeOutcome(NodePlacementModeResult::Refused, NodePlacementModeRefusal::UnknownNode, null, null, false),
                null, null, null,
            ),
            ['result' => 'refused', 'refusal' => 'unknown_node', 'mode' => null, 'revision' => null, 'confirmed' => false,
                'drain' => null, 'workReadiness' => null, 'browserEntrance' => null],
        ];
        foreach ([[false, null], [false, 'complete'], [true, 'in_progress']] as [$cancelDrain, $drain]) {
            yield 'unknown, drain ' . ($drain ?? 'not read') => [
                $cancelDrain,
                new NodeUncordonOutcome(new NodePlacementModeOutcome(NodePlacementModeResult::Unknown, null, null, null, false), $drain, null, null),
                ['result' => 'unknown', 'refusal' => null, 'mode' => null, 'revision' => null, 'confirmed' => false,
                    'drain' => $drain, 'workReadiness' => null, 'browserEntrance' => null],
            ];
        }
    }

    /**
     * @param string $name Vote command that is answered
     * @param VoterChangeOutcome $outcome Leader's answer about its change
     * @param array<string, mixed> $resultFields Expected wire fields for that answer
     */
    #[DataProvider('voteResults')]
    public function testVoteResultRoundTripsWithTheChangeItAnswers(string $name, VoterChangeOutcome $outcome, array $resultFields): void
    {
        $command = new PeerLeaderCommandDTO('Node-B', 7, $name, voterSetNumber: 1, changeId: self::CHANGE_ID);
        $wire = new PeerRequestOutcomeDTO(17, DeliveryOutcome::Done, reply: new PeerLeaderCommandResultDTO($command, $outcome))->toJson();

        self::assertSame([
            'type' => 'peer_leader_command_result',
            'command' => $name,
            'nodeId' => 'Node-B',
            'authorityTerm' => 7,
            'voterSetNumber' => 1,
            'changeId' => '0123456789abcdef',
        ] + $resultFields, json_decode($wire, true, flags: JSON_THROW_ON_ERROR)[PeerRequestOutcomeDTO::FIELD_REPLY]);
        $reply = PeerDTO::fromWire($wire)->reply;
        self::assertInstanceOf(PeerLeaderCommandResultDTO::class, $reply);
        self::assertEquals($outcome, $reply->outcome, 'The threshold is derived from the record again');
        self::assertTrue($reply->matchesRequest($command));
        self::assertFalse($reply->matchesRequest(new PeerLeaderCommandDTO('Node-B', 7, $name, voterSetNumber: 2, changeId: self::CHANGE_ID)));
        self::assertFalse($reply->matchesRequest(
            new PeerLeaderCommandDTO('Node-B', 7, $name, voterSetNumber: 1, changeId: 'fedcba9876543210'),
        ));
    }

    /** @return iterable<string, array{string, VoterChangeOutcome, array<string, mixed>}> Command, answer and its exact fields */
    public static function voteResults(): iterable
    {
        $record = new VoterSetRecord(7, 2, [new VoterPair('Node-A', str_repeat('a', 32)), new VoterPair('Node-B', str_repeat('b', 32))],
            self::CHANGE_ID);
        $grant = 'cluster:vote:grant';
        $revoke = 'cluster:vote:revoke';
        $status = 'cluster:vote:status';
        foreach ([
            [$grant, 'accepted'], [$grant, 'in_flight'], [$revoke, 'accepted'], [$revoke, 'in_flight'],
            [$status, 'accepted'], [$status, 'in_flight'], [$status, 'not_started'],
        ] as [$name, $result]) {
            yield "{$name} {$result}" => [
                $name, new VoterChangeOutcome(VoterChangeResult::from($result), null, $record, 2),
                ['result' => $result, 'refusal' => null, 'voterSet' => self::VOTER_SET, 'unlinked' => []],
            ];
        }
        foreach ([$grant, $revoke, $status] as $name) {
            yield "{$name} unknown" => [
                $name, new VoterChangeOutcome(VoterChangeResult::Unknown),
                ['result' => 'unknown', 'refusal' => null, 'voterSet' => null, 'unlinked' => []],
            ];
            yield "{$name} refused: not_leader" => [
                $name, new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::NotLeader),
                ['result' => 'refused', 'refusal' => 'not_leader', 'voterSet' => null, 'unlinked' => []],
            ];
        }
        foreach ([
            [$grant, 'leader_unconfirmed'], [$grant, 'change_in_flight'], [$grant, 'stale_number'], [$grant, 'already_voter'],
            [$grant, 'voter_unavailable'], [$grant, 'voter_file_replaced'], [$grant, 'no_majority'], [$grant, 'candidate_not_ready'],
            [$revoke, 'leader_unconfirmed'], [$revoke, 'change_in_flight'], [$revoke, 'stale_number'], [$revoke, 'not_voter'],
            [$revoke, 'last_vote'], [$revoke, 'acting_leader'], [$revoke, 'no_majority'],
            [$status, 'leader_unconfirmed'], [$status, 'change_in_flight'], [$status, 'stale_number'],
        ] as [$name, $refusal]) {
            yield "{$name} refused: {$refusal}" => [
                $name, new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::from($refusal), $record, 2),
                ['result' => 'refused', 'refusal' => $refusal, 'voterSet' => self::VOTER_SET, 'unlinked' => []],
            ];
        }
        yield 'refused: candidate_not_linked' => [
            $grant, new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::CandidateNotLinked, $record, 2, ['Node-A', 'Node-C']),
            ['result' => 'refused', 'refusal' => 'candidate_not_linked', 'voterSet' => self::VOTER_SET, 'unlinked' => ['Node-A', 'Node-C']],
        ];
    }

    /**
     * @param string $command Command associated with the request
     * @param NodePlacementModeOutcome|NodeAdmissionOutcome $outcome Decision for a different request
     */
    #[TestWith([CliCommands::CLUSTER_JOIN, new NodePlacementModeOutcome(NodePlacementModeResult::Unknown, null, null, null, false)])]
    #[TestWith([
        CliCommands::CLUSTER_CORDON,
        new NodeAdmissionOutcome('Node-B', NodeAdmissionResult::Pending, null, null, null, null, null, false, null),
    ])]
    #[TestWith([
        CliCommands::CLUSTER_JOIN,
        new NodeAdmissionOutcome('node-b', NodeAdmissionResult::Pending, null, null, null, null, null, false, null),
    ])]
    public function testReplyRejectsADecisionForAnotherRequest(string $command, NodePlacementModeOutcome|NodeAdmissionOutcome $outcome): void
    {
        $this->expectException(PeerTransportException::class);
        new PeerLeaderCommandResultDTO(new PeerLeaderCommandDTO('Node-B', 7, $command), $outcome);
    }

    /** An unknown transport outcome cannot report an admission decision. */
    public function testUnknownDeliveryCannotCarryAJoinReply(): void
    {
        $reply = new PeerLeaderCommandResultDTO(
            new PeerLeaderCommandDTO('Node-B', 7, CliCommands::CLUSTER_JOIN),
            new NodeAdmissionOutcome('Node-B', NodeAdmissionResult::Pending, null, null, null, null, null, false, null),
        );
        $this->expectException(PeerTransportException::class);
        new PeerRequestOutcomeDTO(17, DeliveryOutcome::Unknown, reply: $reply);
    }

    /**
     * @param array<string, mixed> $changes Malformed request fields
     * @param ?string $omittedField Request field to leave out
     */
    #[TestWith([['nodeId' => '']], 'empty node id')]
    #[TestWith([['nodeId' => 2]], 'numeric node id')]
    #[TestWith([['authorityTerm' => '7']], 'term supplied as text')]
    #[TestWith([['authorityTerm' => -1]], 'negative term')]
    #[TestWith([['command' => 'cluster:cordn']], 'misspelled command')]
    #[TestWith([[], 'command'], 'command omitted')]
    #[TestWith([['command' => 'cluster:join'], 'deadlineAtMs'], 'join deadline omitted')]
    #[TestWith([['command' => 'cluster:join'], 'requestId'], 'join request number omitted')]
    #[TestWith([['command' => 'cluster:join'], 'authorityTerm'], 'join term omitted')]
    #[TestWith([['command' => 'cluster:join'], 'nodeId'], 'join target omitted')]
    #[TestWith([['command' => 'cluster:uncordon']], 'uncordon without its consent field')]
    #[TestWith([['command' => 'cluster:uncordon', 'cancelDrain' => null]], 'uncordon with an undecided consent')]
    #[TestWith([['command' => 'cluster:uncordon', 'cancelDrain' => 1]], 'consent supplied as a number')]
    #[TestWith([['cancelDrain' => false]], 'cordon with a consent field')]
    #[TestWith([['command' => 'cluster:join', 'cancelDrain' => true]], 'join with a consent field')]
    #[TestWith([['command' => 'cluster:vote:grant', 'voterSetNumber' => 1]], 'grant without its change')]
    #[TestWith([['command' => 'cluster:vote:grant', 'changeId' => '0123456789abcdef']], 'grant without its number')]
    #[TestWith([['command' => 'cluster:vote:grant', 'voterSetNumber' => null, 'changeId' => '0123456789abcdef']], 'grant with no number chosen')]
    #[TestWith([['command' => 'cluster:vote:grant', 'voterSetNumber' => 0, 'changeId' => '0123456789abcdef']], 'grant from number zero')]
    #[TestWith([['command' => 'cluster:vote:grant', 'voterSetNumber' => '1', 'changeId' => '0123456789abcdef']], 'number supplied as text')]
    #[TestWith([['command' => 'cluster:vote:grant', 'voterSetNumber' => 1, 'changeId' => '']], 'empty change')]
    #[TestWith([['command' => 'cluster:vote:revoke', 'voterSetNumber' => 1]], 'removal without its change')]
    #[TestWith([['command' => 'cluster:vote:revoke', 'voterSetNumber' => null, 'changeId' => '0123456789abcdef']], 'removal with no number chosen')]
    #[TestWith([['command' => 'cluster:vote:revoke', 'voterSetNumber' => 0, 'changeId' => '0123456789abcdef']], 'removal from number zero')]
    #[TestWith([['command' => 'cluster:vote:status', 'changeId' => '0123456789abcdef']], 'status request without the number key')]
    #[TestWith([['command' => 'cluster:vote:status', 'voterSetNumber' => null]], 'status request without its change')]
    #[TestWith([['voterSetNumber' => null]], 'cordon with a number key')]
    #[TestWith([['voterSetNumber' => 1, 'changeId' => '0123456789abcdef']], 'cordon with a change')]
    #[TestWith([['command' => 'cluster:join', 'changeId' => '0123456789abcdef']], 'join with a change')]
    #[TestWith([[], 'deadlineAtMs'], 'deadline omitted')]
    #[TestWith([[], 'requestId'], 'request number omitted')]
    #[TestWith([['deadlineAtMs' => 0]], 'zero deadline')]
    public function testMalformedCommandIsRejected(array $changes, ?string $omittedField = null): void
    {
        $data = $changes + [
            'type' => 'peer_leader_command',
            'command' => 'cluster:cordon',
            'nodeId' => 'Node-B',
            'authorityTerm' => 7,
            'requestId' => 17,
            'deadlineAtMs' => 1_764_600_030_000,
        ];
        if ($omittedField !== null) {
            unset($data[$omittedField]);
        }

        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWireData($data, json_encode($data, JSON_THROW_ON_ERROR));
        PeerRequestWire::envelopeOf($data);
    }

    /**
     * @param array<string, mixed> $changes Malformed reply fields
     * @param ?string $omittedField Reply field to leave out
     */
    #[TestWith([['result' => 'pending']], 'unknown result')]
    #[TestWith([['result' => 'refused']], 'refusal without a reason')]
    #[TestWith([['refusal' => 'no_quorum']], 'applied with a refusal reason')]
    #[TestWith([['result' => 'refused', 'refusal' => 'pending']], 'unknown refusal reason')]
    #[TestWith([['mode' => 'pending']], 'unknown node mode')]
    #[TestWith([['revision' => -1]], 'negative revision')]
    #[TestWith([['revision' => '3']], 'revision supplied as text')]
    #[TestWith([['confirmed' => 1]], 'confirmation supplied as a number')]
    #[TestWith([['confirmed' => true, 'mode' => null]], 'confirmation without mode')]
    #[TestWith([['confirmed' => true, 'revision' => null]], 'confirmation without revision')]
    #[TestWith([['acceptedStart' => null]], 'cordon with join field')]
    #[TestWith([[], 'refusal'], 'refusal field omitted')]
    #[TestWith([[], 'mode'], 'mode field omitted')]
    #[TestWith([[], 'revision'], 'revision field omitted')]
    public function testMalformedResultIsRejected(array $changes, ?string $omittedField = null): void
    {
        $reply = $changes + [
            'type' => 'peer_leader_command_result',
            'command' => 'cluster:cordon',
            'nodeId' => 'Node-B',
            'authorityTerm' => 7,
            'result' => 'applied',
            'refusal' => null,
            'mode' => 'blocked',
            'revision' => 3,
            'confirmed' => false,
        ];
        if ($omittedField !== null) {
            unset($reply[$omittedField]);
        }
        $this->assertMalformedReply($reply);
    }

    /** @param array<string, mixed> $reply Incomplete or inconsistent join reply */
    #[DataProvider('malformedJoinReplies')]
    public function testMalformedJoinResultIsRejected(array $reply): void
    {
        $this->assertMalformedReply($reply);
    }

    /** @return iterable<string, array{array<string, mixed>}> One mistake in a join reply */
    public static function malformedJoinReplies(): iterable
    {
        $pending = [
            'type' => 'peer_leader_command_result',
            'command' => 'cluster:join',
            'nodeId' => 'Node-B',
            'authorityTerm' => 7,
            'result' => 'pending',
            'refusal' => null,
            'refusalDetail' => null,
            'name' => null,
            'role' => null,
            'acceptedStart' => null,
            'hasVote' => false,
            'workReadiness' => null,
        ];
        foreach (array_keys($pending) as $field) {
            $incomplete = $pending;
            unset($incomplete[$field]);
            yield 'missing ' . $field => [$incomplete];
        }
        $accepted = [
            'result' => 'admitted', 'name' => 'Store', 'role' => 'slave', 'acceptedStart' => 'run-B', 'workReadiness' => 'ready',
        ] + $pending;
        $refused = ['result' => 'refused', 'refusal' => 'handshake_refused'] + $pending;
        yield 'transport outcome as result' => [['result' => 'unknown'] + $pending];
        yield 'numeric vote' => [['hasVote' => 1] + $pending];
        yield 'vote left undecided' => [['hasVote' => null] + $pending];
        yield 'unknown role' => [['role' => 'worker'] + $accepted];
        yield 'unknown readiness' => [['workReadiness' => 'waiting'] + $accepted];
        yield 'name alone' => [['name' => 'Store'] + $pending];
        yield 'role alone' => [['role' => 'slave'] + $pending];
        yield 'blank name' => [['name' => ''] + $accepted];
        yield 'acceptance without node record' => [['name' => null, 'role' => null] + $accepted];
        yield 'acceptance without start' => [['acceptedStart' => null] + $accepted];
        yield 'blank start' => [['acceptedStart' => ''] + $accepted];
        yield 'acceptance without readiness' => [['workReadiness' => null] + $accepted];
        yield 'pending with start' => [['acceptedStart' => 'run-B'] + $pending];
        yield 'refused with readiness' => [['workReadiness' => 'ready', 'refusal' => 'no_quorum'] + $refused];
        yield 'accepted with refusal' => [['refusal' => 'no_quorum'] + $accepted];
        yield 'refused without reason' => [['result' => 'refused'] + $pending];
        yield 'unknown refusal' => [['refusal' => 'offline'] + $refused];
        yield 'handshake refusal without detail' => [$refused];
        yield 'blank handshake detail' => [['refusalDetail' => ''] + $refused];
        yield 'detail for another refusal' => [['refusal' => 'unknown_node', 'refusalDetail' => 'Peer limits'] + $refused];
        yield 'join with mode' => [['mode' => null] + $pending];
        yield 'join with revision' => [['revision' => 0] + $pending];
        yield 'join with confirmation' => [['confirmed' => false] + $pending];
    }

    /** @param array<string, mixed> $reply Uncordon reply with one key missing, foreign or malformed */
    #[DataProvider('malformedUncordonReplies')]
    public function testMalformedUncordonResultIsRejected(array $reply): void
    {
        $this->assertMalformedReply($reply);
    }

    /** @return iterable<string, array{array<string, mixed>}> One mistake in the keys of an uncordon reply */
    public static function malformedUncordonReplies(): iterable
    {
        $applied = self::appliedUncordon();
        foreach (array_keys($applied) as $field) {
            $incomplete = $applied;
            unset($incomplete[$field]);
            yield 'missing ' . $field => [$incomplete];
        }
        yield 'join field' => [$applied + ['hasVote' => false]];
        yield 'unknown drain status' => [['drain' => 'paused'] + $applied];
        yield 'unknown readiness' => [['workReadiness' => 'waiting'] + $applied];
        yield 'unknown entrance' => [['browserEntrance' => 'opened'] + $applied];
        yield 'revision supplied as text' => [['revision' => '4'] + $applied];
        yield 'negative revision' => [['revision' => -1] + $applied];
        yield 'confirmation without mode' => [['mode' => null] + $applied];
        yield 'refusal without a reason' => [['result' => 'refused', 'workReadiness' => null, 'browserEntrance' => null] + $applied];
    }

    /** @param array<string, mixed> $reply Vote reply with one key missing, foreign or malformed */
    #[DataProvider('malformedVoteReplies')]
    public function testMalformedVoteResultIsRejected(array $reply): void
    {
        $this->assertMalformedReply($reply);
    }

    /** @return iterable<string, array{array<string, mixed>}> One mistake in the keys of a vote reply */
    public static function malformedVoteReplies(): iterable
    {
        $accepted = self::acceptedVote();
        foreach (array_keys($accepted) as $field) {
            $incomplete = $accepted;
            unset($incomplete[$field]);
            yield 'missing ' . $field => [$incomplete];
        }
        yield 'threshold beside the record' => [$accepted + ['quorumSize' => 2]];
        yield 'placement field' => [$accepted + ['mode' => null]];
        yield 'unknown result' => [['result' => 'applied'] + $accepted];
        yield 'unknown refusal' => [['result' => 'refused', 'refusal' => 'no_quorum'] + $accepted];
        yield 'missing masters supplied as text' => [
            ['result' => 'refused', 'refusal' => 'candidate_not_linked', 'unlinked' => 'Node-C'] + $accepted,
        ];
        yield 'missing master without a name' => [['result' => 'refused', 'refusal' => 'candidate_not_linked', 'unlinked' => ['']] + $accepted];
        yield 'missing masters under keys' => [
            ['result' => 'refused', 'refusal' => 'candidate_not_linked', 'unlinked' => ['first' => 'Node-C']] + $accepted,
        ];
        yield 'voter set without voters' => [['voterSet' => ['voters' => []] + self::VOTER_SET] + $accepted];
        yield 'voter set without its change' => [['voterSet' => array_diff_key(self::VOTER_SET, ['changeId' => true])] + $accepted];
    }

    /**
     * @param array<string, mixed> $changes Fields that cannot stand with the rest of an accepted grant
     * @param string $reason Rule that the reply breaks
     */
    #[TestWith([['refusal' => 'stale_number'], 'A refusal reason belongs to a refused vote command'], 'accepted with a reason')]
    #[TestWith([['result' => 'refused'], 'A refusal reason belongs to a refused vote command'], 'refused without a reason')]
    #[TestWith([['result' => 'refused', 'refusal' => 'last_vote'], 'Only the removal of a vote is refused for that reason'])]
    #[TestWith([['result' => 'refused', 'refusal' => 'acting_leader'], 'Only the removal of a vote is refused for that reason'])]
    #[TestWith([['result' => 'refused', 'refusal' => 'not_voter'], 'Only the removal of a vote is refused for that reason'])]
    #[TestWith([
        ['command' => 'cluster:vote:revoke', 'result' => 'refused', 'refusal' => 'already_voter'],
        'Only the grant of a vote is refused for that reason',
    ], 'removal: already_voter')]
    #[TestWith([
        ['command' => 'cluster:vote:revoke', 'result' => 'refused', 'refusal' => 'voter_unavailable'],
        'Only the grant of a vote is refused for that reason',
    ], 'removal: voter_unavailable')]
    #[TestWith([
        ['command' => 'cluster:vote:revoke', 'result' => 'refused', 'refusal' => 'voter_file_replaced'],
        'Only the grant of a vote is refused for that reason',
    ], 'removal: voter_file_replaced')]
    #[TestWith([
        ['command' => 'cluster:vote:revoke', 'result' => 'refused', 'refusal' => 'candidate_not_ready'],
        'Only the grant of a vote is refused for that reason',
    ], 'removal: candidate_not_ready')]
    #[TestWith([
        ['command' => 'cluster:vote:revoke', 'result' => 'refused', 'refusal' => 'candidate_not_linked', 'unlinked' => ['Node-C']],
        'Only the grant of a vote is refused for that reason',
    ], 'removal: candidate_not_linked')]
    #[TestWith([
        ['command' => 'cluster:vote:status', 'result' => 'refused', 'refusal' => 'already_voter'],
        'Only the grant of a vote is refused for that reason',
    ], 'status request: already_voter')]
    #[TestWith([
        ['command' => 'cluster:vote:status', 'result' => 'refused', 'refusal' => 'not_voter'],
        'Only the removal of a vote is refused for that reason',
    ], 'status request: not_voter')]
    #[TestWith([
        ['command' => 'cluster:vote:status', 'result' => 'refused', 'refusal' => 'no_majority'],
        'Only a change of a vote is refused for that reason',
    ], 'status request: no_majority')]
    #[TestWith([
        ['voterSet' => null], 'Every answer of a leader names its voter set, and an unknown outcome names none',
    ], 'accepted without a voter set')]
    #[TestWith([
        ['result' => 'unknown'], 'Every answer of a leader names its voter set, and an unknown outcome names none',
    ], 'unknown with a voter set')]
    #[TestWith([
        ['result' => 'refused', 'refusal' => 'not_leader'], 'Every answer of a leader names its voter set, and an unknown outcome names none',
    ], 'a voter set from a node that does not lead')]
    #[TestWith([['unlinked' => ['Node-C']], 'The missing masters belong to the refusal of a candidate that is not linked to them'])]
    #[TestWith([
        ['result' => 'refused', 'refusal' => 'candidate_not_linked'],
        'The missing masters belong to the refusal of a candidate that is not linked to them',
    ], 'a candidate that misses nobody')]
    #[TestWith([['result' => 'not_started'], 'Only a status request is told that its change was not started'])]
    #[TestWith([
        ['command' => 'cluster:vote:revoke', 'result' => 'not_started'], 'Only a status request is told that its change was not started',
    ], 'a removal that was not started')]
    #[TestWith([['changeId' => 'fedcba9876543210'], 'An accepted change is the one its voter set was written by'])]
    public function testAVoteReplyThatContradictsItselfIsRejected(array $changes, string $reason): void
    {
        $this->expectExceptionMessage($reason);
        $this->assertMalformedReply($changes + self::acceptedVote());
    }

    /** @return array<string, mixed> Valid reply to a grant */
    private static function acceptedVote(): array
    {
        return [
            'type' => 'peer_leader_command_result', 'command' => 'cluster:vote:grant', 'nodeId' => 'Node-B', 'authorityTerm' => 7,
            'voterSetNumber' => 1, 'changeId' => self::CHANGE_ID, 'result' => 'accepted', 'refusal' => null,
            'voterSet' => self::VOTER_SET, 'unlinked' => [],
        ];
    }

    /**
     * @param array<string, mixed> $reply Reply whose fields cannot stand together
     * @param string $reason Rule that the reply breaks
     */
    #[DataProvider('contradictoryReplies')]
    public function testReplyThatContradictsItsConsentOrDecisionIsRejected(array $reply, string $reason): void
    {
        $this->expectExceptionMessage($reason);
        $this->assertMalformedReply($reply);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> Replies valid but for one contradiction */
    public static function contradictoryReplies(): iterable
    {
        $applied = self::appliedUncordon();
        $refused = ['result' => 'refused', 'refusal' => 'busy', 'mode' => 'blocked', 'revision' => 3,
            'workReadiness' => null, 'browserEntrance' => null] + $applied;
        $active = 'An unfinished drain refuses exactly the uncordon that has no consent to end it';
        yield 'unfinished drain ended without consent' => [['drain' => 'in_progress'] + $applied, $active];
        yield 'partial drain ended without consent' => [['drain' => 'partial'] + $applied, $active];
        yield 'active drain refused despite consent' => [
            ['refusal' => 'drain_active', 'drain' => 'in_progress', 'cancelDrain' => true] + $refused, $active,
        ];
        yield 'active drain that is complete' => [['refusal' => 'drain_active', 'drain' => 'complete'] + $refused, $active];
        yield 'active drain that was not read' => [['refusal' => 'drain_active', 'drain' => null] + $refused, $active];
        $unconfirmed = 'Only an unread drain refuses an uncordon as unconfirmed, and only without consent';
        yield 'unconfirmed drain with a status' => [['refusal' => 'drain_unconfirmed'] + $refused, $unconfirmed];
        yield 'unconfirmed drain refused despite consent' => [
            ['refusal' => 'drain_unconfirmed', 'drain' => null, 'cancelDrain' => true] + $refused, $unconfirmed,
        ];
        yield 'unread drain ended without consent' => [
            ['drain' => null] + $applied, 'An uncordon without consent is applied only after the drain was read',
        ];
        $facts = 'Work readiness and the browser entrance belong to an applied uncordon';
        yield 'applied without readiness' => [['workReadiness' => null] + $applied, $facts];
        yield 'refused with readiness' => [['workReadiness' => 'ready'] + $refused, $facts];
        yield 'refused with an entrance' => [['browserEntrance' => 'open'] + $refused, $facts];
        foreach (['drain_active', 'drain_unconfirmed'] as $refusal) {
            yield 'cordon refused as ' . $refusal => [
                ['type' => 'peer_leader_command_result', 'command' => 'cluster:cordon', 'nodeId' => 'Node-B', 'authorityTerm' => 7,
                    'result' => 'refused', 'refusal' => $refusal, 'mode' => 'open', 'revision' => 3, 'confirmed' => true],
                'Only an uncordon is refused because of a drain',
            ];
        }
    }

    /** @return array<string, mixed> Valid reply to an uncordon without consent */
    private static function appliedUncordon(): array
    {
        return [
            'type' => 'peer_leader_command_result', 'command' => 'cluster:uncordon', 'nodeId' => 'Node-B', 'authorityTerm' => 7,
            'cancelDrain' => false, 'result' => 'applied', 'refusal' => null, 'mode' => 'open', 'revision' => 4, 'confirmed' => true,
            'drain' => 'none', 'workReadiness' => 'ready', 'browserEntrance' => 'open',
        ];
    }

    /** @param array<string, mixed> $reply Reply that must fail inside its real envelope */
    private function assertMalformedReply(array $reply): void
    {
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode([
            PeerDTO::TYPE => PeerRequestOutcomeDTO::MESSAGE_TYPE,
            PeerRequestOutcomeDTO::FIELD_REQUEST_ID => 17,
            PeerRequestOutcomeDTO::FIELD_OUTCOME => DeliveryOutcome::Done->value,
            PeerRequestOutcomeDTO::FIELD_REPLY => $reply,
        ], JSON_THROW_ON_ERROR));
    }
}
