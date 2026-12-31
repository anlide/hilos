<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHandshakeDTO;
use Hilos\Cluster\Peer\DTO\PeerHelloDTO;
use Hilos\Cluster\Peer\DTO\PeerHandshakeSession;
use Hilos\Cluster\Peer\DTO\PeerResumeConfirmDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeDecisionDTO;
use PHPUnit\Framework\Attributes\TestWith;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Peer\PeerMarkers;
use Hilos\Cluster\Peer\PeerProtocol;
use Hilos\Cluster\Peer\Topic\MembershipVoting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for peer handshake frame serialization and wire parsing (HIL-178), the markers
 * included (HIL-1206).
 */
final class PeerHandshakeDTOTest extends TestCase
{
    public function testResumeConfirmCarriesOnlyTheSessionId(): void
    {
        $session = PeerTestSession::fresh();
        $wire = ['type' => 'peer_resume_confirm', 'sessionId' => $session->id];
        $this->assertSame($wire, new PeerResumeConfirmDTO($session->id)->toArray());
        $this->assertEquals(new PeerResumeConfirmDTO($session->id), PeerDTO::fromWire(json_encode($wire, JSON_THROW_ON_ERROR)));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testResumeDecisionCarriesTheSessionIdAndVerdict(bool $accepted): void
    {
        $session = PeerTestSession::fresh();
        $wire = ['type' => 'peer_resume_decision', 'sessionId' => $session->id, 'accepted' => $accepted];
        $this->assertSame($wire, new PeerResumeDecisionDTO($session->id, $accepted)->toArray());
        $this->assertEquals(new PeerResumeDecisionDTO($session->id, $accepted), PeerDTO::fromWire(json_encode($wire, JSON_THROW_ON_ERROR)));
    }

    /** @param array<string, mixed> $verdict Absent or non-boolean accepted field */
    #[DataProvider('invalidResumeVerdicts')]
    public function testResumeDecisionRefusesAMissingOrNonBooleanVerdict(array $verdict): void
    {
        $payload = [
            PeerDTO::TYPE => PeerResumeDecisionDTO::MESSAGE_TYPE,
            PeerResumeConfirmDTO::FIELD_SESSION_ID => PeerTestSession::fresh()->id,
            ...$verdict,
        ];
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    #[TestWith([PeerResumeConfirmDTO::MESSAGE_TYPE])]
    #[TestWith([PeerResumeDecisionDTO::MESSAGE_TYPE])]
    public function testResumeFrameRefusesAnInvalidSessionId(string $type): void
    {
        $payload = [PeerDTO::TYPE => $type, PeerResumeConfirmDTO::FIELD_SESSION_ID => 'abc', PeerResumeDecisionDTO::FIELD_ACCEPTED => true];
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testWelcomeCarriesTheVerdictThroughTheWire(bool $keepNew): void
    {
        $welcome = new PeerWelcomeDTO(
            PeerProtocol::VERSION, 'node-b', 'Node node-b', NodeRole::Master,
            [], [], PeerTestStart::SAME, PeerTestLimits::onWire(), $keepNew,
            voting: PeerTestVoting::forRole('node-b'),
            session: PeerTestSession::fresh(),
        );

        $parsed = PeerDTO::fromWire($welcome->toJson());

        $this->assertInstanceOf(PeerWelcomeDTO::class, $parsed);
        $this->assertSame($keepNew, $parsed->keepNew);
        $this->assertEquals($welcome, $parsed);
    }

    /** @param mixed $value Absent or non-boolean wire value */
    #[DataProvider('nonBooleanValues')]
    public function testWelcomeRefusesAMissingOrNonBooleanVerdict(mixed $value): void
    {
        $payload = new PeerWelcomeDTO(
            PeerProtocol::VERSION, 'node-b', 'Node node-b', NodeRole::Master,
            [], [], PeerTestStart::SAME, PeerTestLimits::onWire(), true,
            voting: PeerTestVoting::forRole('node-b'),
            session: PeerTestSession::fresh(),
        )->toArray();
        $payload[PeerWelcomeDTO::FIELD_KEEP_NEW] = $value;

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer welcome requires a boolean keepNew');
        PeerDTO::fromWire(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @param class-string<PeerHandshakeDTO> $type Hello or welcome
     * @return array<string, bool> The welcome's own verdict, a kept link; nothing for a hello
     */
    private static function ownFields(string $type): array
    {
        return $type === PeerWelcomeDTO::class ? ['keepNew' => true] : [];
    }

    /** @return array<string, array{mixed}> Non-boolean values */
    public static function nonBooleanValues(): array
    {
        return ['missing' => [null], 'number' => [1], 'string' => ['true']];
    }

    /** @return array<string, array{array<string, mixed>}> Missing or non-boolean accepted fields */
    public static function invalidResumeVerdicts(): array
    {
        return [
            'missing' => [[]],
            'null' => [[PeerResumeDecisionDTO::FIELD_ACCEPTED => null]],
            'number' => [[PeerResumeDecisionDTO::FIELD_ACCEPTED => 1]],
            'string' => [[PeerResumeDecisionDTO::FIELD_ACCEPTED => 'true']],
        ];
    }

    /** The marker map carries the exact default language without a new DTO field. */
    public function testHelloRoundTripsThroughTheWire(): void
    {
        $markers = [...PeerTestMarkers::onWire(), PeerMarkers::DEFAULT_LANGUAGE => 'en'];
        $hello = new PeerHelloDTO(
            PeerProtocol::VERSION, 'node-a', 'Node node-a', NodeRole::Master, ['gpu-local', 'ssd'],
            $markers, PeerTestStart::SAME, PeerTestLimits::onWire(),
            PeerTestVoting::forRole('node-a'),
        );

        $parsed = PeerDTO::fromWire($hello->toJson());

        $this->assertInstanceOf(PeerHelloDTO::class, $parsed);
        $this->assertSame(PeerHelloDTO::MESSAGE_TYPE, $parsed->getType());
        $this->assertSame(PeerProtocol::VERSION, $parsed->protocolVersion);
        $this->assertSame('node-a', $parsed->nodeId);
        $this->assertSame('Node node-a', $parsed->name);
        $this->assertSame(NodeRole::Master, $parsed->role);
        $this->assertSame(['gpu-local', 'ssd'], $parsed->capabilities);
        $this->assertSame($markers, $parsed->markers);
    }

    /** Welcome uses the same unmodified marker map as hello. */
    public function testWelcomeRoundTripsThroughTheWire(): void
    {
        $markers = [...PeerTestMarkers::onWire(), PeerMarkers::DEFAULT_LANGUAGE => 'ru'];
        $welcome = new PeerWelcomeDTO(
            PeerProtocol::VERSION, 'node-b', 'Node node-b', NodeRole::Slave,
            [], $markers, PeerTestStart::SAME, PeerTestLimits::onWire(), true,
            voting: null,
            session: PeerTestSession::fresh(),
        );

        $parsed = PeerDTO::fromWire($welcome->toJson());

        $this->assertInstanceOf(PeerWelcomeDTO::class, $parsed);
        $this->assertSame(PeerWelcomeDTO::MESSAGE_TYPE, $parsed->getType());
        $this->assertSame('node-b', $parsed->nodeId);
        $this->assertSame('Node node-b', $parsed->name);
        $this->assertSame(NodeRole::Slave, $parsed->role);
        $this->assertSame([], $parsed->capabilities);
        $this->assertSame($markers, $parsed->markers);
    }

    /** @param NodeRole $role Role whose voting field accompanies its known term */
    #[TestWith([NodeRole::Master])]
    #[TestWith([NodeRole::Slave])]
    public function testHelloAndWelcomeCarryVotingSeparatelyFromTheKnownTerm(NodeRole $role): void
    {
        $voting = $role === NodeRole::Master
            ? MembershipVoting::fromLocal(PeerTestVoting::local('node-a', currentTerm: 4, recordTerm: 3), ['node-a'])
            : null;
        foreach ([PeerHelloDTO::class, PeerWelcomeDTO::class] as $type) {
            $frame = new $type(
                PeerProtocol::VERSION, 'node-a', 'Node A', $role, [], [], PeerTestStart::SAME, PeerTestLimits::onWire(),
                ...self::ownFields($type),
                knownTerm: 7,
                session: PeerTestSession::fresh(),
                voting: $voting,
            );

            $parsed = PeerDTO::fromWire($frame->toJson());
            $this->assertInstanceOf($type, $parsed);
            $this->assertSame(7, $parsed->knownTerm);
            $this->assertSame($role, $parsed->role);
            $this->assertArrayHasKey('voting', $frame->toArray());
            $this->assertEquals($voting, $parsed->voting);
        }
    }

    /**
     * @param array<string, mixed> $fields Submitted role and voting fields
     * @param string $message Expected reason for refusing the handshake
     */
    #[DataProvider('invalidVotingFields')]
    public function testHelloAndWelcomeRequireVotingForTheirRole(array $fields, string $message): void
    {
        foreach ([PeerHelloDTO::class, PeerWelcomeDTO::class] as $type) {
            $payload = new $type(
                PeerProtocol::VERSION, 'node-a', 'Node A', NodeRole::Master, [], [], PeerTestStart::SAME, PeerTestLimits::onWire(),
                ...self::ownFields($type), voting: PeerTestVoting::forRole('node-a'), session: PeerTestSession::fresh(),
            )->toArray();
            unset($payload['voting']);
            try {
                PeerDTO::fromWire(json_encode(array_replace($payload, $fields), JSON_THROW_ON_ERROR));
                self::fail('Voting fields must match the sender role');
            } catch (PeerTransportException $failure) {
                self::assertStringContainsString($message, $failure->getMessage());
            }
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> Mistyped or inconsistent voting fields */
    public static function invalidVotingFields(): iterable
    {
        $initial = PeerTestVoting::forRole('node-a')->toArray();
        yield 'missing' => [[], 'voting'];
        yield 'scalar' => [['voting' => true], 'voting'];
        yield 'master without a fact' => [['voting' => null], 'requires an object for a master'];
        yield 'slave with a fact' => [['role' => NodeRole::Slave->value, 'voting' => $initial], 'null for a slave'];
        yield 'incorrect majority' => [['voting' => array_replace($initial, ['quorumSize' => 2])], 'quorum'];
        yield 'initial without pairs' => [['voting' => array_replace($initial, ['initialPairs' => null])], 'state'];
        yield 'duplicate names' => [['voting' => array_replace($initial, ['initialVoters' => ['a', 'a']])], 'distinct'];
    }

    /**
     * @param array<string, mixed> $termFields Invalid wire fields to merge into the handshake
     * @param string $message Expected reason for refusing the term
     */
    #[DataProvider('invalidKnownTerms')]
    public function testHelloAndWelcomeRejectInvalidKnownTerms(array $termFields, string $message): void
    {
        foreach ([PeerHelloDTO::class, PeerWelcomeDTO::class] as $type) {
            $payload = new $type(
                PeerProtocol::VERSION,
                'node-a',
                'Node A',
                NodeRole::Master,
                [],
                [],
                PeerTestStart::SAME,
                PeerTestLimits::onWire(),
                ...self::ownFields($type),
                voting: PeerTestVoting::forRole('node-a'),
                session: PeerTestSession::fresh(),
            )->toArray();
            unset($payload['knownTerm']);
            try {
                PeerDTO::fromWire(json_encode([...$payload, ...$termFields], JSON_THROW_ON_ERROR));
                $this->fail('An invalid known term must refuse the handshake');
            } catch (PeerTransportException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> Invalid term fields and their refusal messages */
    public static function invalidKnownTerms(): iterable
    {
        yield 'absent' => [[], 'Payload carries no integer under key knownTerm'];
        yield 'negative' => [['knownTerm' => -1], 'Peer handshake carries a negative known term'];
        yield 'string' => [['knownTerm' => '5'], 'Payload carries no integer under key knownTerm'];
    }

    /** A node carrying no markers preserves its empty map on the wire too. */
    public function testWelcomeWithoutMarkersRoundTripsThroughTheWire(): void
    {
        $welcome = new PeerWelcomeDTO(
            PeerProtocol::VERSION, 'node-b', 'Node node-b', NodeRole::Slave,
            [], [], PeerTestStart::SAME, PeerTestLimits::onWire(), true,
            voting: null,
            session: PeerTestSession::fresh(),
        );
        $parsed = PeerDTO::fromWire($welcome->toJson());

        $this->assertInstanceOf(PeerWelcomeDTO::class, $parsed);
        $this->assertSame([], $parsed->markers);
    }

    /** @return iterable<string, array{array<string, mixed>}> Absent, blank or mistyped names */
    public static function invalidNames(): iterable
    {
        yield 'absent' => [[]];
        yield 'empty' => [['name' => '']];
        yield 'whitespace' => [['name' => '   ']];
        yield 'null' => [['name' => null]];
        yield 'number' => [['name' => 42]];
        yield 'array' => [['name' => ['Node A']]];
        yield 'boolean' => [['name' => true]];
    }

    /** @param array<string, mixed> $nameFields Broken name field */
    #[DataProvider('invalidNames')]
    public function testHelloAndWelcomeRejectInvalidNames(array $nameFields): void
    {
        foreach ([PeerHelloDTO::class, PeerWelcomeDTO::class] as $type) {
            $payload = new $type(
                PeerProtocol::VERSION, 'node-a', 'Node A', NodeRole::Master,
                [], [], PeerTestStart::SAME, PeerTestLimits::onWire(), ...self::ownFields($type),
                voting: PeerTestVoting::forRole('node-a'),
                session: PeerTestSession::fresh(),
            )->toArray();
            unset($payload[PeerHandshakeDTO::FIELD_NODE_NAME]);
            try {
                $type::fromArray([...$payload, ...$nameFields]);
                $this->fail('An invalid name must refuse the handshake');
            } catch (PeerTransportException $exception) {
                $this->assertStringContainsString('name', $exception->getMessage());
            }
        }
    }

    public function testSessionIdAndPositionRoundTripOnBothHandshakeFrames(): void
    {
        $session = new PeerHandshakeSession('Fe0123456789abcd', 7);
        foreach ([PeerHelloDTO::class, PeerWelcomeDTO::class] as $type) {
            $dto = new $type(
                PeerProtocol::VERSION, 'a', 'A', NodeRole::Master,
                [], [], PeerTestStart::SAME, PeerTestLimits::onWire(), ...self::ownFields($type),
                voting: PeerTestVoting::forRole('a'), session: $session,
            );
            self::assertEquals($session, PeerDTO::fromWire($dto->toJson())->session);
        }
        $hello = new PeerHelloDTO(
            PeerProtocol::VERSION, 'a', 'A', NodeRole::Master, [], [], PeerTestStart::SAME, PeerTestLimits::onWire(), PeerTestVoting::forRole('a'),
        );
        self::assertNull(PeerDTO::fromWire($hello->toJson())->session);
    }

    /** @param mixed $session Session value presented on the wire */
    #[TestWith([null])]
    #[TestWith([['id' => '', 'receivedThrough' => 0]])]
    #[TestWith([['id' => '00000000000000a1', 'receivedThrough' => -1]])]
    #[TestWith([['id' => '00000000000000a1', 'receivedThrough' => '1']])]
    public function testWelcomeRefusesInvalidSession(mixed $session): void
    {
        $welcome = new PeerWelcomeDTO(
            PeerProtocol::VERSION, 'a', 'A', NodeRole::Master,
            [], [], PeerTestStart::SAME, PeerTestLimits::onWire(), true, voting: PeerTestVoting::forRole('a'), session: PeerTestSession::fresh(),
        );
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode([...$welcome->toArray(), 'session' => $session], JSON_THROW_ON_ERROR));
    }

    public function testHandshakeRefusesMissingSessionField(): void
    {
        foreach ([PeerHelloDTO::class, PeerWelcomeDTO::class] as $type) {
            $payload = new $type(
                PeerProtocol::VERSION, 'a', 'A', NodeRole::Master,
                [], [], PeerTestStart::SAME, PeerTestLimits::onWire(), ...self::ownFields($type),
                voting: PeerTestVoting::forRole('node-a'),
                session: PeerTestSession::fresh(),
            )->toArray();
            unset($payload['session']);
            try {
                PeerDTO::fromWire(json_encode($payload, JSON_THROW_ON_ERROR));
                self::fail('A handshake must carry its session field');
            } catch (PeerTransportException $failure) {
                self::assertStringContainsString('session', $failure->getMessage());
            }
        }
    }

    public function testFromWireRejectsUnknownType(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerDTO::fromWire('{"type":"peer_nope","nodeId":"x","role":"master"}');
    }

    public function testFromWireRejectsNonJson(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerDTO::fromWire('not json');
    }

    public function testHelloAndWelcomePreserveStartThroughTheWire(): void
    {
        foreach ([PeerHelloDTO::class, PeerWelcomeDTO::class] as $type) {
            $frame = new $type(
                PeerProtocol::VERSION, 'node-a', 'Node A', NodeRole::Master, [], PeerTestMarkers::onWire(),
                PeerTestStart::SAME, PeerTestLimits::onWire(), ...self::ownFields($type),
                voting: PeerTestVoting::forRole('node-a'), session: PeerTestSession::fresh(),
            );

            $parsed = PeerDTO::fromWire($frame->toJson());

            $this->assertInstanceOf($type, $parsed);
            $this->assertSame(PeerTestStart::SAME, $parsed->start);
        }
    }

    public function testFromArrayRejectsAHandshakeWithoutItsStart(): void
    {
        $hello = new PeerHelloDTO(
            PeerProtocol::VERSION, 'node-a', 'Node A', NodeRole::Master,
            [], PeerTestMarkers::onWire(), PeerTestStart::SAME, PeerTestLimits::onWire(),
            PeerTestVoting::forRole('node-a'),
        );
        $payload = $hello->toArray();
        unset($payload['start']);

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Payload carries no string under key start');

        PeerHelloDTO::fromArray($payload);
    }

    public function testFromArrayRejectsAWhitespaceOnlyStart(): void
    {
        $welcome = new PeerWelcomeDTO(
            PeerProtocol::VERSION, 'node-a', 'Node A', NodeRole::Master,
            [], PeerTestMarkers::onWire(), PeerTestStart::SAME, PeerTestLimits::onWire(), true,
            voting: PeerTestVoting::forRole('node-a'),
            session: PeerTestSession::fresh(),
        );

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer handshake is missing the start');

        PeerWelcomeDTO::fromArray([...$welcome->toArray(), 'start' => '   ']);
    }

    public function testFromArrayRejectsMissingNodeId(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerHelloDTO::fromArray([
            PeerHandshakeDTO::FIELD_PROTOCOL_VERSION => PeerProtocol::VERSION,
            PeerHandshakeDTO::FIELD_NODE_ROLE => 'master',
            PeerHandshakeDTO::FIELD_START => PeerTestStart::SAME,
            PeerHandshakeDTO::FIELD_KNOWN_TERM => 0,
            PeerHandshakeDTO::FIELD_SESSION => null,
            PeerHandshakeDTO::FIELD_LIMITS => PeerTestLimits::onWire()->toArray(),
            PeerHandshakeDTO::FIELD_VOTING => PeerTestVoting::forRole('node-a')->toArray(),
        ]);
    }

    public function testFromArrayRejectsInvalidRole(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerHelloDTO::fromArray([
            PeerHandshakeDTO::FIELD_PROTOCOL_VERSION => PeerProtocol::VERSION,
            PeerHandshakeDTO::FIELD_NODE_ID => 'node-a',
            PeerHandshakeDTO::FIELD_NODE_NAME => 'Node A',
            PeerHandshakeDTO::FIELD_NODE_ROLE => 'overlord',
            PeerHandshakeDTO::FIELD_NODE_CAPABILITIES => [],
            PeerHandshakeDTO::FIELD_MARKERS => PeerTestMarkers::onWire(),
            PeerHandshakeDTO::FIELD_START => PeerTestStart::SAME,
            PeerHandshakeDTO::FIELD_KNOWN_TERM => 0,
            PeerHandshakeDTO::FIELD_SESSION => null,
            PeerHandshakeDTO::FIELD_LIMITS => PeerTestLimits::onWire()->toArray(),
            PeerHandshakeDTO::FIELD_VOTING => PeerTestVoting::forRole('node-a')->toArray(),
        ]);
    }

    /**
     * A required field that arrives as something other than a string is a broken
     * payload, not a value to coerce: 42 must not read back as the node id '42'.
     *
     * @param mixed $nodeId Non-string node id from the wire
     */
    #[DataProvider('nonStringNodeIds')]
    public function testFromArrayRejectsNonStringNodeId(mixed $nodeId): void
    {
        $this->expectException(PeerTransportException::class);

        PeerHelloDTO::fromArray([
            PeerHandshakeDTO::FIELD_PROTOCOL_VERSION => PeerProtocol::VERSION,
            PeerHandshakeDTO::FIELD_NODE_ID => $nodeId,
            PeerHandshakeDTO::FIELD_NODE_NAME => 'Node A',
            PeerHandshakeDTO::FIELD_NODE_ROLE => 'master',
            PeerHandshakeDTO::FIELD_START => PeerTestStart::SAME,
            PeerHandshakeDTO::FIELD_KNOWN_TERM => 0,
            PeerHandshakeDTO::FIELD_SESSION => null,
            PeerHandshakeDTO::FIELD_LIMITS => PeerTestLimits::onWire()->toArray(),
            PeerHandshakeDTO::FIELD_VOTING => PeerTestVoting::forRole('node-a')->toArray(),
        ]);
    }

    /**
     * @return array<string, array{mixed}> Node ids no producer of this frame writes
     */
    public static function nonStringNodeIds(): array
    {
        return [
            'number' => [42],
            'array' => [['node-a']],
            'bool' => [true],
        ];
    }

    public function testFromArrayRejectsNonStringRole(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerHelloDTO::fromArray([
            PeerHandshakeDTO::FIELD_PROTOCOL_VERSION => PeerProtocol::VERSION,
            PeerHandshakeDTO::FIELD_NODE_ID => 'node-a',
            PeerHandshakeDTO::FIELD_NODE_NAME => 'Node A',
            PeerHandshakeDTO::FIELD_NODE_ROLE => ['master'],
            PeerHandshakeDTO::FIELD_START => PeerTestStart::SAME,
            PeerHandshakeDTO::FIELD_KNOWN_TERM => 0,
            PeerHandshakeDTO::FIELD_SESSION => null,
            PeerHandshakeDTO::FIELD_LIMITS => PeerTestLimits::onWire()->toArray(),
            PeerHandshakeDTO::FIELD_VOTING => PeerTestVoting::forRole('node-a')->toArray(),
        ]);
    }

    /**
     * An address a node does not advertise is written as null and reads back as
     * absent; that is the only shape in which the field may be missing.
     */
    public function testFromArrayReadsAnUnadvertisedAddressAsAbsent(): void
    {
        $hello = PeerHelloDTO::fromArray([
            PeerHandshakeDTO::FIELD_PROTOCOL_VERSION => PeerProtocol::VERSION,
            PeerHandshakeDTO::FIELD_NODE_ID => 'node-a',
            PeerHandshakeDTO::FIELD_NODE_NAME => 'Node A',
            PeerHandshakeDTO::FIELD_NODE_ROLE => 'master',
            PeerHandshakeDTO::FIELD_NODE_CAPABILITIES => [],
            PeerHandshakeDTO::FIELD_ADDRESS => null,
            PeerHandshakeDTO::FIELD_MARKERS => PeerTestMarkers::onWire(),
            PeerHandshakeDTO::FIELD_START => PeerTestStart::SAME,
            PeerHandshakeDTO::FIELD_KNOWN_TERM => 0,
            PeerHandshakeDTO::FIELD_SESSION => null,
            PeerHandshakeDTO::FIELD_LIMITS => PeerTestLimits::onWire()->toArray(),
            PeerHandshakeDTO::FIELD_VOTING => PeerTestVoting::forRole('node-a')->toArray(),
        ]);

        $this->assertNull($hello->address);
    }

    /**
     * A non-string address is not an absent one: read as absent, it left the link
     * dialling a node whose address the frame did carry, in a shape nobody read.
     */
    public function testFromArrayRejectsNonStringAddress(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerHelloDTO::fromArray([
            PeerHandshakeDTO::FIELD_PROTOCOL_VERSION => PeerProtocol::VERSION,
            PeerHandshakeDTO::FIELD_NODE_ID => 'node-a',
            PeerHandshakeDTO::FIELD_NODE_NAME => 'Node A',
            PeerHandshakeDTO::FIELD_NODE_ROLE => 'master',
            PeerHandshakeDTO::FIELD_NODE_CAPABILITIES => [],
            PeerHandshakeDTO::FIELD_ADDRESS => ['10.0.0.1', 8095],
            PeerHandshakeDTO::FIELD_START => PeerTestStart::SAME,
            PeerHandshakeDTO::FIELD_KNOWN_TERM => 0,
            PeerHandshakeDTO::FIELD_SESSION => null,
            PeerHandshakeDTO::FIELD_LIMITS => PeerTestLimits::onWire()->toArray(),
            PeerHandshakeDTO::FIELD_VOTING => PeerTestVoting::forRole('node-a')->toArray(),
        ]);
    }

    public function testFromArrayRejectsAHandshakeWithoutItsCapabilities(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerHelloDTO::fromArray([
            PeerHandshakeDTO::FIELD_PROTOCOL_VERSION => PeerProtocol::VERSION,
            PeerHandshakeDTO::FIELD_NODE_ID => 'node-a',
            PeerHandshakeDTO::FIELD_NODE_NAME => 'Node A',
            PeerHandshakeDTO::FIELD_NODE_ROLE => 'master',
            PeerHandshakeDTO::FIELD_START => PeerTestStart::SAME,
            PeerHandshakeDTO::FIELD_KNOWN_TERM => 0,
            PeerHandshakeDTO::FIELD_SESSION => null,
            PeerHandshakeDTO::FIELD_LIMITS => PeerTestLimits::onWire()->toArray(),
            PeerHandshakeDTO::FIELD_VOTING => PeerTestVoting::forRole('node-a')->toArray(),
        ]);
    }

    /**
     * The markers are required: a handshake of the previous protocol, which had no such field, is
     * a broken payload here rather than a node that carries no marker.
     */
    public function testFromArrayRejectsAHandshakeWithoutItsMarkers(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerHelloDTO::fromArray([
            PeerHandshakeDTO::FIELD_PROTOCOL_VERSION => PeerProtocol::VERSION,
            PeerHandshakeDTO::FIELD_NODE_ID => 'node-a',
            PeerHandshakeDTO::FIELD_NODE_NAME => 'Node A',
            PeerHandshakeDTO::FIELD_NODE_ROLE => 'master',
            PeerHandshakeDTO::FIELD_NODE_CAPABILITIES => [],
            PeerHandshakeDTO::FIELD_START => PeerTestStart::SAME,
            PeerHandshakeDTO::FIELD_KNOWN_TERM => 0,
            PeerHandshakeDTO::FIELD_SESSION => null,
            PeerHandshakeDTO::FIELD_LIMITS => PeerTestLimits::onWire()->toArray(),
            PeerHandshakeDTO::FIELD_VOTING => PeerTestVoting::forRole('node-a')->toArray(),
        ]);
    }

    /**
     * @param array<mixed> $markers Marker set no producer of this frame writes
     */
    #[DataProvider('malformedMarkers')]
    public function testFromArrayRejectsAMalformedMarker(array $markers): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer handshake carries a malformed marker');

        PeerHelloDTO::fromArray([
            PeerHandshakeDTO::FIELD_PROTOCOL_VERSION => PeerProtocol::VERSION,
            PeerHandshakeDTO::FIELD_NODE_ID => 'node-a',
            PeerHandshakeDTO::FIELD_NODE_NAME => 'Node A',
            PeerHandshakeDTO::FIELD_NODE_ROLE => 'master',
            PeerHandshakeDTO::FIELD_NODE_CAPABILITIES => [],
            PeerHandshakeDTO::FIELD_MARKERS => $markers,
            PeerHandshakeDTO::FIELD_START => PeerTestStart::SAME,
            PeerHandshakeDTO::FIELD_KNOWN_TERM => 0,
            PeerHandshakeDTO::FIELD_SESSION => null,
            PeerHandshakeDTO::FIELD_LIMITS => PeerTestLimits::onWire()->toArray(),
            PeerHandshakeDTO::FIELD_VOTING => PeerTestVoting::forRole('node-a')->toArray(),
        ]);
    }

    /**
     * @return array<string, array{array<mixed>}> Marker sets whose kind or value is not a non-empty string
     */
    public static function malformedMarkers(): array
    {
        return [
            'value not a string' => [['database' => 42]],
            'empty value' => [['database' => '']],
            'kind not a string' => [['0123456789abcdef0123456789abcdef']],
            'empty kind' => [['' => '0123456789abcdef0123456789abcdef']],
        ];
    }

    public function testHandshakeCarriesTheAdvertisedAddress(): void
    {
        $hello = new PeerHelloDTO(
            PeerProtocol::VERSION,
            'node-a',
            'Node node-a',
            NodeRole::Master,
            [],
            PeerTestMarkers::onWire(),
            PeerTestStart::SAME,
            PeerTestLimits::onWire(),
            PeerTestVoting::forRole('node-a'),
            PeerAddress::fromString('10.0.0.1:8095'),
        );

        $parsed = PeerDTO::fromWire($hello->toJson());

        $this->assertNotNull($parsed->address);
        $this->assertSame('10.0.0.1', $parsed->address->host);
        $this->assertSame(8095, $parsed->address->port);
    }

    public function testHandshakeWithoutAddressRoundTripsNull(): void
    {
        $hello = new PeerHelloDTO(
            PeerProtocol::VERSION, 'node-a', 'Node node-a', NodeRole::Master,
            [], PeerTestMarkers::onWire(), PeerTestStart::SAME, PeerTestLimits::onWire(),
            PeerTestVoting::forRole('node-a'),
        );

        $parsed = PeerDTO::fromWire($hello->toJson());

        $this->assertNull($parsed->address);
    }

    public function testFromArrayNormalizesCapabilities(): void
    {
        $hello = PeerHelloDTO::fromArray([
            PeerHandshakeDTO::FIELD_PROTOCOL_VERSION => PeerProtocol::VERSION,
            PeerHandshakeDTO::FIELD_NODE_ID => 'node-a',
            PeerHandshakeDTO::FIELD_NODE_NAME => 'Node A',
            PeerHandshakeDTO::FIELD_NODE_ROLE => 'master',
            PeerHandshakeDTO::FIELD_NODE_CAPABILITIES => ['gpu-local', '', 123, 'ssd'],
            PeerHandshakeDTO::FIELD_MARKERS => PeerTestMarkers::onWire(),
            PeerHandshakeDTO::FIELD_START => PeerTestStart::SAME,
            PeerHandshakeDTO::FIELD_KNOWN_TERM => 0,
            PeerHandshakeDTO::FIELD_SESSION => null,
            PeerHandshakeDTO::FIELD_LIMITS => PeerTestLimits::onWire()->toArray(),
            PeerHandshakeDTO::FIELD_VOTING => PeerTestVoting::forRole('node-a')->toArray(),
        ]);

        $this->assertSame(['gpu-local', 'ssd'], $hello->capabilities);
    }
}
