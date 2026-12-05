<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\MembershipChange;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\Peer\Topic\MembershipPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicChange;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PeerTopicPicture;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsChange;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsPicture;
use Hilos\Cluster\Peer\Topic\RtClaimsChange;
use Hilos\Cluster\Peer\Topic\RtClaimsPicture;
use Hilos\Socket\DeliveryClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PeerTopicDTOTest extends TestCase
{
    public function testSnapshotCarriesTheCurrentVersionAndTheCompletePicture(): void
    {
        $node = new PeerNodeEntry('b', 'Bee', NodeRole::Slave, [], null);
        $picture = new MembershipPicture([$node], new MembershipLeadershipClaim(0, false), new MembershipLeaving(null));
        $frame = new PeerTopicSnapshotDTO(PeerTopicName::Membership, 9, $picture);
        $wire = json_decode($frame->toJson(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'type' => 'peer_topic_snapshot',
            'topic' => 'membership',
            'version' => 9,
            'picture' => [
                'nodes' => [$node->toArray()],
                'leadership' => ['term' => 0, 'leads' => false],
                'leaving' => ['successor' => null],
            ],
        ], $wire);
        self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
    }

    public function testSlaveSnapshotCanHaveNeitherLeadershipNorDeparture(): void
    {
        $frame = new PeerTopicSnapshotDTO(PeerTopicName::Membership, 1, new MembershipPicture([], null, null));
        self::assertSame(['nodes' => [], 'leadership' => null, 'leaving' => null], $frame->toArray()['picture']);
        self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
    }

    /** @return iterable<string, array{MembershipChange, array<string, mixed>}> */
    public static function changeKinds(): iterable
    {
        $node = new PeerNodeEntry('b', 'Bee', NodeRole::Slave, [], null);
        yield 'node' => [new MembershipChange($node), ['kind' => 'node', 'node' => $node->toArray()]];
        yield 'leadership' => [new MembershipChange(new MembershipLeadershipClaim(2, true)), ['kind' => 'leadership', 'term' => 2, 'leads' => true]];
        yield 'leaving' => [new MembershipChange(new MembershipLeaving('b')), ['kind' => 'leaving', 'successor' => 'b']];
        yield 'leaving without successor' => [new MembershipChange(new MembershipLeaving(null)), ['kind' => 'leaving', 'successor' => null]];
    }

    #[DataProvider('changeKinds')]
    public function testChangeWire(MembershipChange $change, array $expected): void
    {
        $frame = new PeerTopicChangeDTO(PeerTopicName::Membership, 2, $change);
        $wire = json_decode($frame->toJson(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['type' => 'peer_topic_change', 'topic' => 'membership', 'version' => 2, 'change' => $expected], $wire);
        self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
    }

    public function testBothFramesDeclareStateAndTakeTheirOrderFromTheTopic(): void
    {
        $snapshot = new PeerTopicSnapshotDTO(PeerTopicName::Membership, 1, new MembershipPicture([], null, null));
        $change = new PeerTopicChangeDTO(PeerTopicName::Membership, 2, new MembershipChange(new MembershipLeaving(null)));
        foreach ([$snapshot, $change] as $frame) {
            self::assertEquals(new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, false, []), $frame::delivery());
            self::assertEquals(
                new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, false, [PeerOrderGroup::Placement]),
                $frame->frameDelivery(),
            );
            self::assertTrue($frame->frameDelivery()->isNumbered());
            self::assertTrue(PeerLink::readsBehindRtWrites($frame));
        }
    }

    /**
     * @return iterable<string, array{
     *     PeerTopicName, PeerTopicPicture|PeerTopicChange, string, array<string, mixed>, bool, list<PeerOrderGroup>
     * }> New topic bodies and their wire and delivery contracts
     */
    public static function topicBodies(): iterable
    {
        yield 'connections snapshot' => [
            PeerTopicName::BrowserConnections, new ConnectionsPicture(['tab-a']), 'browser_connections', ['acceptKeys' => ['tab-a']], false, [],
        ];
        yield 'connections change' => [
            PeerTopicName::BrowserConnections, new ConnectionsChange(['tab-b'], ['tab-a']), 'browser_connections',
            ['opened' => ['tab-b'], 'closed' => ['tab-a']], false, [],
        ];

        $claim = new PeerRtClaimEntry('owner:a', 'owner', 'a', ['singletons', 'rows'], ['singletons'], ['rows' => ['row-a']]);
        $claims = ['claims' => [[
            'agentId' => 'owner:a',
            'agentType' => 'owner',
            'agentIndex' => 'a',
            'collectionKeys' => ['singletons', 'rows'],
            'partialCollectionKeys' => ['singletons'],
            'keysByCollection' => ['rows' => ['row-a']],
        ]]];
        yield 'RT claims snapshot' => [PeerTopicName::RtClaims, new RtClaimsPicture([$claim]), 'rt_claims', $claims, true, []];
        yield 'RT claims change' => [PeerTopicName::RtClaims, new RtClaimsChange([$claim]), 'rt_claims', $claims, true, []];

        $refusal = new RtClaimRefusal('rows', ['row-a'], 'owner', 'a', 'owner:a', 'holder', 'owner:b', 4);
        $refusals = ['refusals' => [[
            'collectionKey' => 'rows',
            'stateIds' => ['row-a'],
            'agentType' => 'owner',
            'agentIndex' => 'a',
            'agentId' => 'owner:a',
            'holderNodeId' => 'holder',
            'holderAgentId' => 'owner:b',
            'authorityTerm' => 4,
        ]]];
        yield 'RT claim refusals snapshot' => [
            PeerTopicName::RtClaimRefusals, new RtClaimRefusalsPicture([$refusal]), 'rt_claim_refusals', $refusals, true, [PeerOrderGroup::Agent],
        ];
        yield 'RT claim refusals change' => [
            PeerTopicName::RtClaimRefusals, new RtClaimRefusalsChange([$refusal]), 'rt_claim_refusals', $refusals, true, [PeerOrderGroup::Agent],
        ];
    }

    /**
     * @param array<string, mixed> $expected Expected body fields
     * @param list<PeerOrderGroup> $groups Expected order groups
     */
    #[DataProvider('topicBodies')]
    public function testTopicBodyAndDeliveryMatchTheEnvelope(
        PeerTopicName $topic,
        PeerTopicPicture|PeerTopicChange $body,
        string $wireTopic,
        array $expected,
        bool $afterWrites,
        array $groups,
    ): void {
        if ($body instanceof PeerTopicPicture) {
            $frame = new PeerTopicSnapshotDTO($topic, 1, $body);
            $wire = ['type' => 'peer_topic_snapshot', 'topic' => $wireTopic, 'version' => 1, 'picture' => $expected];
            $bodyField = PeerTopicSnapshotDTO::FIELD_PICTURE;
            $otherBody = new MembershipPicture([], null, null);
        } else {
            $frame = new PeerTopicChangeDTO($topic, 2, $body);
            $wire = ['type' => 'peer_topic_change', 'topic' => $wireTopic, 'version' => 2, 'change' => $expected];
            $bodyField = PeerTopicChangeDTO::FIELD_CHANGE;
            $otherBody = new MembershipChange(new MembershipLeaving(null));
        }

        self::assertSame($wire, json_decode($frame->toJson(), true, flags: JSON_THROW_ON_ERROR));
        self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
        self::assertEquals(new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, $afterWrites, $groups), $frame->frameDelivery());
        self::assertSame($afterWrites, PeerLink::readsBehindRtWrites($frame));

        $frameClass = $frame::class;
        try {
            new $frameClass($topic, $frame->version, $otherBody);
            self::fail('A membership body belongs to a different topic');
        } catch (PeerTransportException $failure) {
            self::assertStringContainsString($wireTopic, $failure->getMessage());
        }

        $wire[$bodyField] = $otherBody->toArray();
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode($wire, JSON_THROW_ON_ERROR));
    }

    #[TestWith(['members', 1])]
    #[TestWith(['membership', 0])]
    #[TestWith(['membership', '1'])]
    public function testSnapshotRequiresAKnownTopicAndPositiveIntegerVersion(string $topic, int|string $version): void
    {
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode([
            'type' => PeerTopicSnapshotDTO::MESSAGE_TYPE, 'topic' => $topic, 'version' => $version,
            'picture' => ['nodes' => [], 'leadership' => null, 'leaving' => null],
        ], JSON_THROW_ON_ERROR));
    }

    #[TestWith(['members', 2, ['kind' => 'leaving', 'successor' => null]])]
    #[TestWith(['membership', 1, ['kind' => 'leaving', 'successor' => null]])]
    #[TestWith(['membership', 2, ['kind' => 'roster']])]
    #[TestWith(['membership', 2, ['kind' => 'leadership', 'term' => 1]])]
    #[TestWith(['membership', 2, ['kind' => 'leaving']])]
    public function testChangeRequiresAKnownTopicVersionAndTypedFact(string $topic, int $version, array $change): void
    {
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode([
            'type' => PeerTopicChangeDTO::MESSAGE_TYPE, 'topic' => $topic, 'version' => $version, 'change' => $change,
        ], JSON_THROW_ON_ERROR));
    }

    #[TestWith([['nodes' => ['b'], 'leadership' => null, 'leaving' => null]])]
    #[TestWith([['nodes' => [], 'leadership' => ['term' => 0, 'leads' => 0], 'leaving' => null]])]
    #[TestWith([['nodes' => [], 'leadership' => null]])]
    public function testIncompletePictureIsRefusedAsAWhole(array $picture): void
    {
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode([
            'type' => PeerTopicSnapshotDTO::MESSAGE_TYPE, 'topic' => 'membership', 'version' => 1, 'picture' => $picture,
        ], JSON_THROW_ON_ERROR));
    }

    public function testNodeEntryRoundTrips(): void
    {
        $entry = new PeerNodeEntry('node-b', 'Node node-b', NodeRole::Slave, ['cpu'], PeerAddress::fromString('10.0.0.2:9000'));

        $restored = PeerNodeEntry::fromArray($entry->toArray());

        $this->assertSame('node-b', $restored->nodeId);
        $this->assertSame('Node node-b', $restored->name);
        $this->assertSame(NodeRole::Slave, $restored->role);
        $this->assertSame(['cpu'], $restored->capabilities);
        $this->assertSame('10.0.0.2:9000', $restored->address?->toString());
    }

    /**
     * An entry carries membership and no liveness (HIL-1059): a node takes liveness only from its
     * own link, so there is nothing a neighbour could hand over.
     */
    public function testNodeEntryCarriesNoLiveness(): void
    {
        $entry = new PeerNodeEntry('node-b', 'Node node-b', NodeRole::Slave, ['cpu'], PeerAddress::fromString('10.0.0.2:9000'));

        $this->assertArrayNotHasKey('online', $entry->toArray());
        $this->assertSame(
            [
                PeerNodeEntry::FIELD_NODE_ID,
                PeerNodeEntry::FIELD_NODE_NAME,
                PeerNodeEntry::FIELD_NODE_ROLE,
                PeerNodeEntry::FIELD_NODE_CAPABILITIES,
                PeerNodeEntry::FIELD_ADDRESS,
            ],
            array_keys($entry->toArray()),
        );
    }

    public function testNodeEntryBridgesNodeAndIdentity(): void
    {
        $node = ClusterNode::fromIdentity(
            NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, ['gpu-local'], PeerAddress::fromString('10.0.0.1:8095')),
            true,
            100.0,
        );

        $entry = PeerNodeEntry::fromNode($node);
        $this->assertSame('node-a', $entry->nodeId);
        $this->assertSame('Node node-a', $entry->name);
        $this->assertArrayNotHasKey('online', $entry->toArray(), 'The registry\'s liveness stays with the registry');

        $identity = $entry->toIdentity();
        $this->assertSame('node-a', $identity->nodeId);
        $this->assertSame('Node node-a', $identity->name);
        $this->assertSame(NodeRole::Master, $identity->role);
        $this->assertSame($entry->toArray(), PeerNodeEntry::fromIdentity($identity)->toArray());
        $this->assertSame('10.0.0.1:8095', $identity->address?->toString());
    }

    /** @return iterable<string, array{array<string, mixed>}> Absent, blank or mistyped names */
    public static function invalidNames(): iterable
    {
        yield 'absent' => [[]];
        yield 'empty' => [['name' => '']];
        yield 'whitespace' => [['name' => '   ']];
        yield 'number' => [['name' => 42]];
        yield 'null' => [['name' => null]];
    }

    /** @param array<string, mixed> $nameFields Broken name field */
    #[DataProvider('invalidNames')]
    public function testNodeEntryRejectsInvalidNames(array $nameFields): void
    {
        $payload = new PeerNodeEntry('node-a', 'Node A', NodeRole::Master, [], null)->toArray();
        unset($payload[PeerNodeEntry::FIELD_NODE_NAME]);
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('name');

        PeerNodeEntry::fromArray([...$payload, ...$nameFields]);
    }

    public function testNodeEntryRejectsInvalidRole(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerNodeEntry::fromArray([
            PeerNodeEntry::FIELD_NODE_ID => 'node-b',
            PeerNodeEntry::FIELD_NODE_NAME => 'Node B',
            PeerNodeEntry::FIELD_NODE_ROLE => 'overlord',
        ]);
    }
}
