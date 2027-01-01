<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupOperation;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\DaemonWorkerSignalDTO;
use Hilos\Socket\Worker\DTO\GroupOperationResultDTO;
use Hilos\Socket\Worker\DTO\DaemonGroupAdmissionCanceledDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupOperationDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerClientFanoutDTO;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerCommandReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHttpReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\Peer\Topic\ConnectionsPageRelease;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Group\DTO\GroupJoinSignalData;
use Hilos\Core\Group\DTO\GroupLeaveAllSignalData;
use Hilos\Core\Group\DTO\TranslatedGroupEdition;
use Hilos\Core\Group\DTO\TranslatedGroupSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessUserSignalData;
use Hilos\Core\Page\DTO\PageResubscribeSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Groups\AbstractHilosLanguagesGroup;
use Hilos\I18n\DTO\AvailableLanguageRow;
use Hilos\I18n\DTO\AvailableLanguagesSignalData;
use Hilos\I18n\DTO\AvailableLocaleRow;
use Hilos\I18n\Translation\TranslationPair;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\WebSocket\DTO\DeliveryCompleteSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupJoinDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupLeaveAllDTO;
use Hilos\Socket\Worker\WorkerDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The frames that carry a browser across the mesh (HIL-668).
 *
 * These are the wire of the connection index: a node says which sockets it holds, and every
 * other node believes it. What has to survive the trip is the accept-key list exactly — a key
 * lost is a browser the cluster can no longer answer, and a key invented is a signal addressed
 * into nothing. That is why the lists are read strictly and a malformed frame is refused whole
 * rather than thinned: a half-read snapshot REPLACES the receiver's picture of that node, so
 * quietly dropping one bad entry would delete a live connection with it.
 */
final class PeerClientFramesTest extends TestCase
{
    public function testAddressedGroupRequestsAndResultsUseTheWorkerEnvelope(): void
    {
        $join = new WorkerGroupJoinDTO(new GroupJoinSignalData('cart:42', 'ak-1', ['unit' => 'kg'], 7, 'join-1', 'cart'));
        self::assertSame([
            'type' => 'group_join',
            'payload' => [
                'group' => 'cart:42', 'acceptKey' => 'ak-1', 'params' => ['unit' => 'kg'],
                'membershipGeneration' => 7, 'requestId' => 'join-1', 'family' => 'cart',
            ],
        ], $join->toArray());

        $requests = [
            $join,
            new WorkerGroupOperationDTO('update-1', 'ak-1', new ConnectionsGroupOperation(
                ConnectionsOrderKind::UpdateGroup, 7, 'cart:42', ['unit' => 'lb'], groupOperationId: 'basis-1',
            )),
            new WorkerGroupOperationDTO('leave-1', 'ak-1', new ConnectionsGroupOperation(
                ConnectionsOrderKind::LeaveGroupFamily, 7, family: 'cart',
            )),
            new WorkerGroupOperationDTO('compare-1', 'ak-1', new ConnectionsGroupOperation(
                ConnectionsOrderKind::CompareGroupFamily, 7, family: 'cart',
            )),
            new WorkerGroupOperationDTO('compare-2', 'ak-1', new ConnectionsGroupOperation(
                ConnectionsOrderKind::CompareGroupFamily, 7, 'cart:42', family: 'cart',
            )),
        ];
        foreach ($requests as $request) {
            self::assertEquals($request, WorkerDTO::factoryWorkerDTO($request->toJson()));
        }
        foreach (ConnectionOrderResult::cases() as $result) {
            if ($result->isGroupResult()) {
                $frame = new GroupOperationResultDTO('done-1', $result);
                self::assertEquals($frame, WorkerDTO::factoryWorkerDTO($frame->toJson()));
            }
        }
        $failure = new GroupOperationResultDTO('failed-1', null);
        self::assertSame([
            'type' => 'group_operation_result',
            'payload' => ['requestId' => 'failed-1', 'groupResult' => 'failed'],
        ], $failure->toArray());
        self::assertEquals($failure, WorkerDTO::factoryWorkerDTO($failure->toJson()));

        $joinResult = new GroupOperationResultDTO('join-1', ConnectionOrderResult::Applied, '6:issuer:start-1:17');
        self::assertSame([
            'type' => 'group_operation_result',
            'payload' => ['requestId' => 'join-1', 'groupResult' => 'applied', 'groupOperationId' => '6:issuer:start-1:17'],
        ], $joinResult->toArray());
        self::assertEquals($joinResult, WorkerDTO::factoryWorkerDTO($joinResult->toJson()));
    }

    public function testGroupMetadataSurvivesEveryInternalEnvelope(): void
    {
        $meta = [
            SignalDTO::GROUP_OPERATION_ID => 'basis-1',
            SignalDTO::GROUP_MEMBERSHIP_GENERATION => 7,
            SignalDTO::RESOLVED_GROUP => 'cart:42',
        ];
        $plain = $this->innerSignal();
        $signal = new SignalDTO($plain->signalSource, $plain->signalType, $plain->signalName, $plain->data, $meta);
        $frames = [
            new PeerSignalDTO('node-A', 'node-B', 'group-agent', null, $signal),
            new PeerClientSignalDTO('node-A', 'node-B', 'ak-1', $signal),
        ];
        foreach ($frames as $frame) {
            self::assertSame($meta, PeerDTO::fromWire($frame->toJson())->signal->meta);
        }
        $workerFrame = new WorkerAgentMessageDTO(null, $signal);
        self::assertSame($meta, WorkerDTO::factoryWorkerDTO($workerFrame->toJson())->signal->meta);
        $daemonFrame = new DaemonWorkerSignalDTO($signal->signalName->getName(), $signal->data, $meta);
        self::assertSame($meta, WorkerDTO::factoryWorkerDTO($daemonFrame->toJson())->meta);

        unset($meta[SignalDTO::RESOLVED_GROUP]);
        $unresolved = new DaemonWorkerSignalDTO($signal->signalName->getName(), $signal->data, $meta);
        self::assertSame($meta, WorkerDTO::factoryWorkerDTO($unresolved->toJson())->meta);
    }

    public function testBrowserGroupAttemptUsesTheAddressedWorkerEnvelope(): void
    {
        $meta = [
            SignalDTO::GROUP_MEMBERSHIP_GENERATION => 7,
            SignalDTO::GROUP_JOIN_ATTEMPT_ID => 'pending-join',
        ];
        $signal = new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::GROUP_SUBSCRIBE),
            new SignalName('cart'), new WebSocketGroupSubscribeSignalDTO('ak-1', 'cart'), $meta,
        );
        $peer = new PeerSignalDTO('node-A', 'node-B', 'group-agent', null, $signal);
        $delivered = PeerDTO::fromWire($peer->toJson());
        self::assertInstanceOf(PeerSignalDTO::class, $delivered);
        $worker = WorkerDTO::factoryWorkerDTO(new DaemonAgentMessageDTO('group-agent', $delivered->signal)->toJson());
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $worker);
        self::assertSame($meta, $worker->signal->meta);
    }

    public function testBrowserGroupAdmissionCanEndBeforeTheWorkerHasARequestId(): void
    {
        $cancellation = new DaemonGroupAdmissionCanceledDTO('ak-1', 7, 'pending-join');
        self::assertSame([
            'type' => 'group_admission_canceled',
            'payload' => ['acceptKey' => 'ak-1', 'membershipGeneration' => 7, 'groupJoinAttemptId' => 'pending-join'],
        ], $cancellation->toArray());
        self::assertEquals($cancellation, WorkerDTO::factoryWorkerDTO($cancellation->toJson()));
    }

    public function testAConnectionsSnapshotRoundTripsThroughTheWire(): void
    {
        $frame = new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 3, new ConnectionsPicture(['ak-1', 'ak-2']));

        $parsed = PeerDTO::fromWire($frame->toJson());

        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $parsed);
        self::assertSame(PeerTopicSnapshotDTO::MESSAGE_TYPE, $parsed->getType());
        self::assertSame(PeerTopicName::BrowserConnections, $parsed->topic);
        self::assertSame(3, $parsed->version);
        self::assertEquals(new ConnectionsPicture(['ak-1', 'ak-2']), $parsed->picture);
    }

    public function testASnapshotOfNoConnectionsIsCarried(): void
    {
        $frame = new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture([]));

        $parsed = PeerDTO::fromWire($frame->toJson());

        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $parsed);
        self::assertEquals(new ConnectionsPicture([]), $parsed->picture);
    }

    public function testASnapshotRejectsAMissingVersion(): void
    {
        $data = (new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture(['ak-1'])))->toArray();
        unset($data[PeerTopicSnapshotDTO::FIELD_VERSION]);

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage(PeerTopicSnapshotDTO::FIELD_VERSION);

        PeerDTO::fromWire(json_encode($data));
    }

    public function testASnapshotRejectsAMissingKeyList(): void
    {
        $data = (new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture([])))->toArray();
        unset($data[PeerTopicSnapshotDTO::FIELD_PICTURE][ConnectionsPicture::FIELD_ACCEPT_KEYS]);

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage("Peer connections picture is missing the 'acceptKeys' list");

        PeerDTO::fromWire(json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function testASnapshotRejectsABlankAcceptKey(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer connections picture carries a malformed accept key');

        PeerDTO::fromWire((new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture(['ak-1', ''])))->toJson());
    }

    public function testAConnectionsChangeRoundTripsThroughTheWire(): void
    {
        $frame = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange(['ak-2'], ['ak-1']));

        $parsed = PeerDTO::fromWire($frame->toJson());

        self::assertInstanceOf(PeerTopicChangeDTO::class, $parsed);
        self::assertSame(PeerTopicChangeDTO::MESSAGE_TYPE, $parsed->getType());
        self::assertSame(PeerTopicName::BrowserConnections, $parsed->topic);
        self::assertSame(2, $parsed->version);
        self::assertEquals(new ConnectionsChange(['ak-2'], ['ak-1']), $parsed->change);
    }

    public function testConnectionsRecordsRoundTripInBothTopicBodies(): void
    {
        $topic = PeerTopicName::BrowserConnections;
        $orders = [
            new ConnectionsOrder(1, 'recipient', 'start-b', ConnectionsOrderKind::Close, acceptKey: 'tab-a'),
            new ConnectionsOrder(2, 'recipient', 'start-b', ConnectionsOrderKind::LeaveGroups, acceptKey: 'tab-b', throughMembershipGeneration: 3),
            new ConnectionsOrder(3, 'recipient', 'start-b', ConnectionsOrderKind::ReassessConnection, acceptKey: 'tab-c'),
            new ConnectionsOrder(4, 'recipient', 'start-b', ConnectionsOrderKind::ReassessUser, userId: 7),
            new ConnectionsOrder(
                5, 'recipient', 'start-b', ConnectionsOrderKind::ReleasePage,
                acceptKey: 'tab-d', pageRelease: new ConnectionsPageRelease('owner:cart', 'cart', 'open-1'),
            ),
        ];
        $applied = new ConnectionsApplied('origin', 'start-a', 5);
        $removed = new ConnectionsApplied('origin', 'previous-start', 8);
        $snapshot = new PeerTopicSnapshotDTO($topic, 1, new ConnectionsPicture(['open'], array_reverse($orders), [$applied]));
        $change = new PeerTopicChangeDTO($topic, 2, new ConnectionsChange(['new'], ['open'], $orders, [9], [$applied], [$removed]));
        $orderFields = ['to' => 'recipient', 'toStart' => 'start-b'];
        $orderList = [
            ['id' => 1] + $orderFields + ['kind' => 'close', 'acceptKey' => 'tab-a'],
            ['id' => 2] + $orderFields + ['kind' => 'leaveGroups', 'acceptKey' => 'tab-b', 'throughMembershipGeneration' => 3],
            ['id' => 3] + $orderFields + ['kind' => 'reassessConnection', 'acceptKey' => 'tab-c'],
            ['id' => 4] + $orderFields + ['kind' => 'reassessUser', 'userId' => 7],
            ['id' => 5] + $orderFields + [
                'kind' => 'releasePage', 'acceptKey' => 'tab-d', 'agentId' => 'owner:cart', 'page' => 'cart', 'deliveryId' => 'open-1',
            ],
        ];
        $appliedFields = ['originNodeId' => 'origin', 'originStart' => 'start-a', 'id' => 5];
        self::assertSame(
            ['acceptKeys' => ['open'], 'orders' => $orderList, 'applied' => [$appliedFields]],
            json_decode($snapshot->toJson(), true, flags: JSON_THROW_ON_ERROR)[PeerTopicSnapshotDTO::FIELD_PICTURE],
        );
        self::assertSame(
            [
                'opened' => ['new'], 'closed' => ['open'], 'putOrders' => $orderList, 'removeOrders' => [9], 'putApplied' => [$appliedFields],
                'removeApplied' => [['originNodeId' => 'origin', 'originStart' => 'previous-start', 'id' => 8]],
            ],
            json_decode($change->toJson(), true, flags: JSON_THROW_ON_ERROR)[PeerTopicChangeDTO::FIELD_CHANGE],
        );
        foreach ([$snapshot, $change] as $frame) {
            $restored = PeerDTO::fromWire($frame->toJson());
            self::assertEquals($frame, $restored);
            self::assertTrue($restored->frameDelivery()->carriesAfter());
        }
    }

    /**
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Complete frame before a list is omitted
     * @param string $body Envelope key for the body
     * @param string $missing List omitted by the producer
     */
    #[DataProvider('connectionsLists')]
    public function testConnectionsRecordsRequireTheWholeSetOfLists(
        PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string $body, string $missing,
    ): void {
        $data = $frame->toArray();
        unset($data[$body][$missing]);

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage($missing);

        PeerDTO::fromWire(json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{PeerTopicSnapshotDTO|PeerTopicChangeDTO, string, string}> Required new lists */
    public static function connectionsLists(): iterable
    {
        $snapshot = new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture([]));
        yield 'orders' => [$snapshot, PeerTopicSnapshotDTO::FIELD_PICTURE, ConnectionsPicture::FIELD_ORDERS];
        yield 'applied' => [$snapshot, PeerTopicSnapshotDTO::FIELD_PICTURE, ConnectionsPicture::FIELD_APPLIED];
        $change = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange(['open'], []));
        yield 'orders added' => [$change, PeerTopicChangeDTO::FIELD_CHANGE, ConnectionsChange::FIELD_PUT_ORDERS];
        yield 'orders removed' => [$change, PeerTopicChangeDTO::FIELD_CHANGE, ConnectionsChange::FIELD_REMOVE_ORDERS];
        yield 'applied added' => [$change, PeerTopicChangeDTO::FIELD_CHANGE, ConnectionsChange::FIELD_PUT_APPLIED];
        yield 'applied removed' => [$change, PeerTopicChangeDTO::FIELD_CHANGE, ConnectionsChange::FIELD_REMOVE_APPLIED];
    }

    public function testEmptyAppliedListMustUseAJsonArray(): void
    {
        $frame = new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture([]));
        $data = $frame->toArray();
        $data[PeerTopicSnapshotDTO::FIELD_PICTURE][ConnectionsPicture::FIELD_APPLIED] = (object) [];

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('applied');

        PeerDTO::fromWire(json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function testAChangeCarriesAnEmptySideAsAnEmptyList(): void
    {
        $frame = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange(['ak-2'], []));

        $parsed = PeerDTO::fromWire($frame->toJson());

        self::assertInstanceOf(PeerTopicChangeDTO::class, $parsed);
        self::assertEquals(new ConnectionsChange(['ak-2'], []), $parsed->change);
    }

    public function testAChangeRejectsAMissingCloseList(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage("Peer connections change is missing the 'closed' list");

        PeerDTO::fromWire(json_encode([
            PeerDTO::TYPE => PeerTopicChangeDTO::MESSAGE_TYPE,
            PeerTopicChangeDTO::FIELD_TOPIC => PeerTopicName::BrowserConnections->value,
            PeerTopicChangeDTO::FIELD_VERSION => 2,
            PeerTopicChangeDTO::FIELD_CHANGE => [ConnectionsChange::FIELD_OPENED => ['ak-2']],
        ]));
    }

    public function testAChangeRejectsAMissingTopic(): void
    {
        $data = (new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange([], [])))->toArray();
        unset($data[PeerTopicChangeDTO::FIELD_TOPIC]);

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage(PeerTopicChangeDTO::FIELD_TOPIC);

        PeerDTO::fromWire(json_encode($data));
    }

    /**
     * The application signal rides inside verbatim, through its own serializer: the receiving
     * node has to encode the very frame its own local path would have encoded, or a browser
     * would be able to tell which node its agent happened to run on.
     */
    public function testAClientSignalRoundTripsWithItsInnerSignalIntact(): void
    {
        $frame = new PeerClientSignalDTO('node-A', 'node-B', 'ak-1', $this->innerSignal());

        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerClientSignalDTO::class, $parsed);
        $this->assertSame(PeerClientSignalDTO::MESSAGE_TYPE, $parsed->getType());
        $this->assertSame('node-A', $parsed->originNodeId);
        $this->assertSame('node-B', $parsed->targetNodeId);
        $this->assertSame('ak-1', $parsed->acceptKey);
        $this->assertSame('room_renamed', $parsed->signal->signalName->getName());
        $this->assertSame(['room' => 'Ada'], $parsed->signal->data->toArray());
        $this->assertNull($parsed->pageRecoveryDeliveryId);
        $this->assertArrayNotHasKey(PeerClientSignalDTO::FIELD_PAGE_RECOVERY_DELIVERY_ID, $parsed->toArray());
    }

    public function testAnAddressedPageRecoveryRoundTripsWithItsExactDeliveryId(): void
    {
        $frame = new PeerClientSignalDTO('node-A', 'node-B', 'ak-1', self::pageRecovery(), pageRecoveryDeliveryId: 'ak-1:7');
        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerClientSignalDTO::class, $parsed);
        $this->assertEquals($frame->signal, $parsed->signal);
        $this->assertSame('ak-1:7', $parsed->pageRecoveryDeliveryId);
        $this->assertSame('ak-1:7', $parsed->toArray()[PeerClientSignalDTO::FIELD_PAGE_RECOVERY_DELIVERY_ID]);
    }

    /** @return iterable<string, array{mixed, SignalDTO}> Refused field values and signal contexts */
    public static function invalidPageRecoveries(): iterable
    {
        yield 'null' => [null, self::pageRecovery()];
        yield 'empty string' => ['', self::pageRecovery()];
        yield 'integer' => [7, self::pageRecovery()];
        yield 'boolean' => [true, self::pageRecovery()];
        yield 'array' => [['ak-1:7'], self::pageRecovery()];
        yield 'wrong accept key' => ['ak-1:7', self::pageRecovery(acceptKey: 'ak-2')];
        yield 'missing accept key' => ['ak-1:7', self::pageRecovery(acceptKey: null)];
        yield 'wrong source' => ['ak-1:7', self::pageRecovery(source: SignalSource::AGENT)];
        yield 'wrong type' => ['ak-1:7', self::pageRecovery(type: SignalTypeConstants::WS_GROUP)];
        yield 'wrong name' => ['ak-1:7', self::pageRecovery(name: SignalConstants::DELIVERY_COMPLETE)];
        yield 'wrong payload' => ['ak-1:7', self::pageRecovery(wrongPayload: true)];
    }

    #[DataProvider('invalidPageRecoveries')]
    public function testAClientSignalRejectsInvalidPageRecoveryMetadata(mixed $deliveryId, SignalDTO $signal): void
    {
        $frame = new PeerClientSignalDTO('node-A', 'node-B', 'ak-1', $signal);
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode([
            ...$frame->toArray(),
            PeerClientSignalDTO::FIELD_PAGE_RECOVERY_DELIVERY_ID => $deliveryId,
        ], JSON_THROW_ON_ERROR));
    }

    private static function pageRecovery(
        ?string $acceptKey = 'ak-1',
        string $source = SignalSource::DAEMON,
        string $type = SignalTypeConstants::WS_USER,
        string $name = SignalConstants::PAGE_RESUBSCRIBE,
        bool $wrongPayload = false,
    ): SignalDTO {
        return new SignalDTO(new SignalSource($source), new SignalType($type), new SignalName($name), new WebSocketSignalData(
            $wrongPayload ? new SignalData() : new PageResubscribeSignalData('delivery', ['id' => 23]),
            targetAcceptKey: $acceptKey,
        ));
    }

    /**
     * Without the accept key the frame names no browser, and the receiving node has nothing to
     * write to - a forward that could only end in a silent drop is refused at the wire instead.
     */
    public function testPageCompletionRoundTripsWithAndWithoutItsMirrorGeneration(): void
    {
        $completion = self::pageDeliveryComplete();
        $generation = str_repeat('a', 32);
        $modern = PeerDTO::fromWire(new PeerClientSignalDTO(
            'node-A', 'node-B', 'ak-1', $completion, pageMirrorGeneration: $generation,
        )->toJson());
        self::assertInstanceOf(PeerClientSignalDTO::class, $modern);
        self::assertSame($generation, $modern->pageMirrorGeneration);
        self::assertSame($completion->toArray(), $modern->signal->toArray());

        $legacy = PeerDTO::fromWire(new PeerClientSignalDTO('node-A', 'node-B', 'ak-1', $completion)->toJson());
        self::assertInstanceOf(PeerClientSignalDTO::class, $legacy);
        self::assertNull($legacy->pageMirrorGeneration);
        self::assertArrayNotHasKey(PeerClientSignalDTO::FIELD_PAGE_MIRROR_GENERATION, $legacy->toArray());
    }

    #[TestWith([null])]
    #[TestWith([12])]
    #[TestWith(['abcd'])]
    #[TestWith(['ABCDEF0123456789ABCDEF0123456789'])]
    public function testPageCompletionRejectsAMalformedMirrorGeneration(mixed $generation): void
    {
        $frame = new PeerClientSignalDTO('node-A', 'node-B', 'ak-1', self::pageDeliveryComplete());
        $this->expectException(PeerTransportException::class);
        PeerClientSignalDTO::fromArray($frame->toArray() + [PeerClientSignalDTO::FIELD_PAGE_MIRROR_GENERATION => $generation]);
    }

    public function testPageRecoveryControlCannotCarryAFullMirrorGeneration(): void
    {
        $frame = new PeerClientSignalDTO('node-A', 'node-B', 'ak-1', self::pageRecovery());
        $this->expectException(PeerTransportException::class);
        PeerClientSignalDTO::fromArray($frame->toArray() + [PeerClientSignalDTO::FIELD_PAGE_MIRROR_GENERATION => str_repeat('a', 32)]);
    }

    private static function pageDeliveryComplete(): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::AGENT, 'owner'), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::DELIVERY_COMPLETE),
            new WebSocketSignalData(new DeliveryCompleteSignalData('delivery', 'ak-1:7'), targetAcceptKey: 'ak-1'),
        );
    }

    public function testAClientSignalRejectsAMissingAcceptKey(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer client signal is missing the target accept key');

        PeerDTO::fromWire(json_encode([
            PeerDTO::TYPE => PeerClientSignalDTO::MESSAGE_TYPE,
            PeerClientSignalDTO::FIELD_ORIGIN_NODE_ID => 'node-A',
            PeerClientSignalDTO::FIELD_TARGET_NODE_ID => 'node-B',
            PeerClientSignalDTO::FIELD_SIGNAL => $this->innerSignal()->toArray(),
        ]));
    }

    public function testAClientSignalRejectsAMissingTargetNodeId(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer client signal is missing the target node id');

        PeerDTO::fromWire(json_encode([
            PeerDTO::TYPE => PeerClientSignalDTO::MESSAGE_TYPE,
            PeerClientSignalDTO::FIELD_ORIGIN_NODE_ID => 'node-A',
            PeerClientSignalDTO::FIELD_ACCEPT_KEY => 'ak-1',
            PeerClientSignalDTO::FIELD_SIGNAL => $this->innerSignal()->toArray(),
        ]));
    }

    public function testAClientSignalRejectsAMalformedInnerSignal(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer client signal is missing the inner signal payload');

        PeerDTO::fromWire(json_encode([
            PeerDTO::TYPE => PeerClientSignalDTO::MESSAGE_TYPE,
            PeerClientSignalDTO::FIELD_ORIGIN_NODE_ID => 'node-A',
            PeerClientSignalDTO::FIELD_TARGET_NODE_ID => 'node-B',
            PeerClientSignalDTO::FIELD_ACCEPT_KEY => 'ak-1',
        ]));
    }

    /**
     * The fan-out frame names no target at all, and that absence is the design: which browsers
     * it reaches is decided on the receiving node, against a subscription registry the sender
     * cannot see. Everything the receiver needs to decide with — the fan-out kind, the group,
     * the excluded key — is already inside the signal, so a field here would be a second copy
     * of it, free to disagree.
     */
    public function testAClientFanoutRoundTripsCarryingOnlyTheSignal(): void
    {
        $frame = new PeerClientFanoutDTO('node-A', $this->fanoutSignal());

        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerClientFanoutDTO::class, $parsed);
        $this->assertSame(PeerClientFanoutDTO::MESSAGE_TYPE, $parsed->getType());
        $this->assertSame('node-A', $parsed->originNodeId);
        $this->assertSame('ws_group', $parsed->signal->signalType->getType());
        $this->assertSame('room_renamed', $parsed->signal->signalName->getName());
        $targeting = $parsed->signal->data;
        $this->assertInstanceOf(WebSocketSignalData::class, $targeting);
        $this->assertSame('room-7', $targeting->targetGroup);
        $this->assertSame('ak-9', $targeting->excludeAcceptKey);
    }

    /** The library's worker hands one update to its master, and that master to every other node. */
    public function testATranslatedGroupUpdateKeepsItsEditionsFromTheWorkerToAnotherNode(): void
    {
        $list = static fn (string $country): AvailableLanguagesSignalData => new AvailableLanguagesSignalData([
            new AvailableLanguageRow(8, 'en', 'English', [new AvailableLocaleRow(18, 'en-US', 'us', $country)]),
        ]);
        $update = new TranslatedGroupSignalData([
            new TranslatedGroupEdition([new TranslationPair(null, null), new TranslationPair(7, null)], $list('Estados Unidos')),
            new TranslatedGroupEdition([new TranslationPair(8, 18)], $list('')),
        ]);
        $signal = new SignalDTO(
            new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_GROUP),
            new SignalName(HilosSignalConstants::HILOS_LANGUAGES_STATE),
            new WebSocketSignalData($update, targetGroup: AbstractHilosLanguagesGroup::GROUP),
        );

        $atMaster = WorkerDTO::factoryWorkerDTO(new WorkerAgentMessageDTO(null, $signal)->toJson());
        self::assertInstanceOf(WorkerAgentMessageDTO::class, $atMaster);
        $atNode = PeerDTO::fromWire(new PeerClientFanoutDTO('node-A', $atMaster->signal)->toJson());

        self::assertInstanceOf(PeerClientFanoutDTO::class, $atNode);
        self::assertSame(HilosSignalConstants::HILOS_LANGUAGES_STATE, $atNode->signal->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $atNode->signal->data);
        self::assertSame(AbstractHilosLanguagesGroup::GROUP, $atNode->signal->data->targetGroup);
        self::assertEquals($update, $atNode->signal->data->data);
    }

    /**
     * The origin is what a dropped fan-out is logged with, and the only name in the frame: a
     * fan-out that cannot say where it came from is untraceable on a mesh where every node
     * received the same one.
     */
    public function testAClientFanoutRejectsAMissingOriginNodeId(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer client fanout is missing the origin node id');

        PeerDTO::fromWire(json_encode([
            PeerDTO::TYPE => PeerClientFanoutDTO::MESSAGE_TYPE,
            PeerClientFanoutDTO::FIELD_SIGNAL => $this->fanoutSignal()->toArray(),
        ]));
    }

    public function testAClientFanoutRejectsAMissingInnerSignal(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer client fanout is missing the inner signal payload');

        PeerDTO::fromWire(json_encode([
            PeerDTO::TYPE => PeerClientFanoutDTO::MESSAGE_TYPE,
            PeerClientFanoutDTO::FIELD_ORIGIN_NODE_ID => 'node-A',
        ]));
    }

    /**
     * @param array<string, mixed> $legacyFrame Complete frame from the former browser connection wire
     */
    #[DataProvider('retiredConnectionFrames')]
    public function testARetiredConnectionFrameHasAnUnknownType(array $legacyFrame): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage("Unknown peer frame type: '" . $legacyFrame[PeerDTO::TYPE] . "'");

        PeerDTO::fromWire(json_encode($legacyFrame, JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{array<string, mixed>}> Former connection messages with their original fields */
    public static function retiredConnectionFrames(): iterable
    {
        $numbered = [PeerSessionWire::FIELD_SEQUENCE => 1, PeerSessionWire::FIELD_ACKNOWLEDGED => 0];
        yield 'connection drop' => [$numbered + [PeerDTO::TYPE => 'peer_connection_drop', 'originNodeId' => 'node-A', 'acceptKeys' => ['ak-1']]];
        yield 'group leave all' => [$numbered + [PeerDTO::TYPE => 'peer_group_leave_all', 'originNodeId' => 'node-A', 'acceptKeys' => ['ak-1']]];
        $signal = new SignalDTO(
            new SignalSource(SignalSource::WORKER),
            new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS_USER),
            new SignalName(SignalConstants::PAGE_ACCESS_REASSESS_USER),
            new PageAccessReassessUserSignalData(41),
        );
        yield 'page access reassessment' => [$numbered + [
            PeerDTO::TYPE => 'peer_page_access_reassess',
            'originNodeId' => 'node-A',
            'signal' => $signal->toArray(),
            PeerSessionWire::FIELD_AFTER => 0,
        ]];
    }

    /**
     * @param ConnectionsOrder $order Complete order before a field is omitted or replaced
     * @param string $field Order field serialized incorrectly
     * @param mixed $value Replacement value, or null to omit the field
     * @param string $message Error reported for the malformed order
     * @param ?Closure(): ConnectionsOrder $constructInvalidOrder Equivalent mistake when building a typed order, if applicable
     */
    #[DataProvider('incompleteConnectionOrders')]
    public function testConnectionOrdersRequireTheFieldsForTheirKind(
        ConnectionsOrder $order,
        string $field,
        mixed $value,
        string $message,
        ?Closure $constructInvalidOrder = null,
    ): void {
        $snapshot = new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture([], [$order]));
        $change = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange([], [], putOrders: [$order]));
        $orderData = $order->toArray();
        if ($value === null) {
            unset($orderData[$field]);
        } else {
            $orderData[$field] = $value;
        }
        $bodies = [
            [PeerTopicSnapshotDTO::FIELD_PICTURE, ConnectionsPicture::FIELD_ORDERS, $snapshot],
            [PeerTopicChangeDTO::FIELD_CHANGE, ConnectionsChange::FIELD_PUT_ORDERS, $change],
        ];

        foreach ($bodies as [$body, $orders, $frame]) {
            $data = $frame->toArray();
            $data[$body][$orders] = [$orderData];
            try {
                PeerDTO::fromWire(json_encode($data, JSON_THROW_ON_ERROR));
                self::fail("A malformed order was accepted in {$frame->getType()}");
            } catch (PeerTransportException $failure) {
                self::assertStringContainsString($message, $failure->getMessage());
            }
        }

        if ($constructInvalidOrder !== null) {
            $this->expectException(PeerTransportException::class);
            $this->expectExceptionMessage('Invalid target for connections order');
            $constructInvalidOrder();
        }
    }

    /** @return iterable<string, array{ConnectionsOrder, string, mixed, string, 4?: Closure(): ConnectionsOrder}> Errors in order arguments */
    public static function incompleteConnectionOrders(): iterable
    {
        $close = new ConnectionsOrder(1, 'node-B', 'start-b', ConnectionsOrderKind::Close, acceptKey: 'ak-1');
        $leave = new ConnectionsOrder(2, 'node-B', 'start-b', ConnectionsOrderKind::LeaveGroups, acceptKey: 'ak-2', throughMembershipGeneration: 3);
        $user = new ConnectionsOrder(3, 'node-B', 'start-b', ConnectionsOrderKind::ReassessUser, userId: 41);
        $connection = new ConnectionsOrder(4, 'node-B', 'start-b', ConnectionsOrderKind::ReassessConnection, acceptKey: 'ak-3');
        $pageRelease = new ConnectionsPageRelease('owner:cart', 'cart', 'open-1');
        $release = new ConnectionsOrder(5, 'node-B', 'start-b', ConnectionsOrderKind::ReleasePage, acceptKey: 'ak-3', pageRelease: $pageRelease);

        yield 'close without recipient' => [$close, ConnectionsOrder::FIELD_TO, null, ConnectionsOrder::FIELD_TO];
        yield 'close without a key' => [$close, ConnectionsOrder::FIELD_ACCEPT_KEY, null, ConnectionsOrder::FIELD_ACCEPT_KEY];
        yield 'close with a numeric key' => [$close, ConnectionsOrder::FIELD_ACCEPT_KEY, 3, ConnectionsOrder::FIELD_ACCEPT_KEY];
        yield 'leave without a key' => [$leave, ConnectionsOrder::FIELD_ACCEPT_KEY, null, ConnectionsOrder::FIELD_ACCEPT_KEY];
        yield 'leave without a recipient start' => [$leave, ConnectionsOrder::FIELD_TO_START, null, ConnectionsOrder::FIELD_TO_START];
        yield 'leave without a cutoff' => [
            $leave, ConnectionsOrder::FIELD_THROUGH_MEMBERSHIP_GENERATION, null, ConnectionsOrder::FIELD_THROUGH_MEMBERSHIP_GENERATION,
        ];
        yield 'reassess without a user' => [$user, ConnectionsOrder::FIELD_USER_ID, null, ConnectionsOrder::FIELD_USER_ID];
        yield 'reassess without a key' => [$connection, ConnectionsOrder::FIELD_ACCEPT_KEY, null, ConnectionsOrder::FIELD_ACCEPT_KEY];
        yield 'release without a delivery id' => [
            $release, ConnectionsPageRelease::FIELD_DELIVERY_ID, null, ConnectionsPageRelease::FIELD_DELIVERY_ID,
            static fn (): ConnectionsOrder => new ConnectionsOrder(5, 'node-B', 'start-b', ConnectionsOrderKind::ReleasePage, acceptKey: 'ak-3'),
        ];
        foreach ([ConnectionsPageRelease::FIELD_AGENT_ID, ConnectionsPageRelease::FIELD_PAGE] as $field) {
            yield "release without {$field}" => [$release, $field, null, $field];
        }
        foreach ([ConnectionsPageRelease::FIELD_AGENT_ID, ConnectionsPageRelease::FIELD_PAGE, ConnectionsPageRelease::FIELD_DELIVERY_ID] as $field) {
            yield "release with an empty {$field}" => [$release, $field, '', 'A page release requires a nonempty agentId, page, and deliveryId'];
        }
        yield 'release with a numeric delivery id' => [
            $release, ConnectionsPageRelease::FIELD_DELIVERY_ID, 3, ConnectionsPageRelease::FIELD_DELIVERY_ID,
        ];
        yield 'release still carrying a user' => [
            $release, ConnectionsOrder::FIELD_USER_ID, 41, 'Unexpected fields for connections order releasePage',
        ];
        yield 'release still carrying group params' => [
            $release, ConnectionsGroupOperation::FIELD_PARAMS, ['unit' => 'kg'], 'Unexpected fields for connections order releasePage',
        ];
        yield 'close still carrying page arguments' => [
            $close, ConnectionsPageRelease::FIELD_AGENT_ID, $pageRelease->agentId, 'Unexpected fields for connections order close',
            static fn (): ConnectionsOrder => new ConnectionsOrder(
                1, 'node-B', 'start-b', ConnectionsOrderKind::Close, acceptKey: 'ak-1', pageRelease: $pageRelease,
            ),
        ];
    }

    public function testTheWorkerJoinCarriesTheAdmittedGeneration(): void
    {
        $frame = new WorkerGroupJoinDTO(new GroupJoinSignalData('fixture-group', 'ak-1', ['sort' => 'name'], 5));
        $parsed = WorkerDTO::factoryWorkerDTO($frame->toJson());
        self::assertInstanceOf(WorkerGroupJoinDTO::class, $parsed);
        self::assertEquals($frame->data, $parsed->data);
        self::assertSame(5, $parsed->data->membershipGeneration);
    }

    /**
     * A worker announces the exact connection keys and generation cutoff to its daemon.
     */
    public function testAWorkerGroupLeaveAllRoundTripsThroughTheWorkerLink(): void
    {
        $parsed = WorkerDTO::factoryWorkerDTO(
            (new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData(['ak-1'], throughMembershipGeneration: 3)))->toJson(),
        );

        $this->assertInstanceOf(WorkerGroupLeaveAllDTO::class, $parsed);
        $this->assertSame(['ak-1'], $parsed->data->acceptKeys);
        $this->assertSame(3, $parsed->data->throughMembershipGeneration);

        $leave = new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData(['ak-1'], throughMembershipGeneration: 0));
        self::assertSame([
            'type' => 'group_leave_all',
            'payload' => ['acceptKeys' => ['ak-1'], 'throughMembershipGeneration' => 0],
        ], $leave->toArray());
        $bare = WorkerDTO::factoryWorkerDTO($leave->toJson());
        $this->assertInstanceOf(WorkerGroupLeaveAllDTO::class, $bare);
        self::assertSame(0, $bare->data->throughMembershipGeneration);
    }

    public function testAWorkerGroupLeaveAllRejectsAnEmptyOrMalformedKeyList(): void
    {
        foreach ([[], ['ak-1', ''], ['ak-1', 3]] as $acceptKeys) {
            try {
                WorkerDTO::factoryWorkerDTO((string)json_encode([
                    WorkerDTO::TYPE => WorkerGroupLeaveAllDTO::MESSAGE_TYPE,
                    WorkerGroupLeaveAllDTO::FIELD_PAYLOAD => [GroupLeaveAllSignalData::acceptKeys => $acceptKeys],
                ]));
                $this->fail('a leave-all naming no connection, or a malformed one, was read');
            } catch (InvalidFormatException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * The HTTP reply rides inside verbatim, body and all: the node holding the connection writes
     * exactly what the agent answered on the other node.
     */
    public function testAnHttpReplyRoundTripsWithItsReplyIntact(): void
    {
        $request = new HttpRequestDTO('corr-1', HttpConstants::METHOD_GET, '/_test/file', [], null, 'node-B');
        $reply = HttpReplyDTO::response($request, HttpConstants::HTTP_OK, [
            HttpConstants::HEADER_CONTENT_TYPE => 'image/png',
        ], "\x89PNG\x00\xff");
        $frame = new PeerHttpReplyDTO('node-A', 'node-B', new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType(SignalTypeConstants::HTTP_REPLY),
            new SignalName('corr-1'),
            $reply,
        ));

        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerHttpReplyDTO::class, $parsed);
        $this->assertSame('node-A', $parsed->originNodeId);
        $this->assertSame('node-B', $parsed->targetNodeId);
        $this->assertEquals($reply, $parsed->signal->data);
    }

    public function testAnHttpReplyRejectsAMissingTargetNodeId(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer HTTP reply is missing the target node id');

        PeerDTO::fromWire(json_encode([
            PeerDTO::TYPE => PeerHttpReplyDTO::MESSAGE_TYPE,
            PeerHttpReplyDTO::FIELD_ORIGIN_NODE_ID => 'node-A',
            PeerHttpReplyDTO::FIELD_SIGNAL => $this->innerSignal()->toArray(),
        ]));
    }

    public function testAnHttpReplyRejectsAMissingInnerSignal(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer HTTP reply is missing the inner signal payload');

        PeerDTO::fromWire(json_encode([
            PeerDTO::TYPE => PeerHttpReplyDTO::MESSAGE_TYPE,
            PeerHttpReplyDTO::FIELD_ORIGIN_NODE_ID => 'node-A',
            PeerHttpReplyDTO::FIELD_TARGET_NODE_ID => 'node-B',
        ]));
    }

    public function testACommandReplyRoundTripsWithItsRefusalIntact(): void
    {
        $reply = CommandReplyDTO::error('corr-1', 'No such user: 7');
        $frame = new PeerCommandReplyDTO('node-A', 'node-B', new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType(SignalTypeConstants::COMMAND_REPLY),
            new SignalName('corr-1'),
            $reply,
        ));

        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerCommandReplyDTO::class, $parsed);
        $this->assertSame('node-A', $parsed->originNodeId);
        $this->assertSame('node-B', $parsed->targetNodeId);
        $this->assertEquals($reply, $parsed->signal->data);
    }

    public function testACommandReplyRejectsAMissingTargetNodeId(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer command reply is missing the target node id');

        PeerDTO::fromWire(json_encode([
            PeerDTO::TYPE => PeerCommandReplyDTO::MESSAGE_TYPE,
            PeerCommandReplyDTO::FIELD_ORIGIN_NODE_ID => 'node-A',
            PeerCommandReplyDTO::FIELD_SIGNAL => $this->innerSignal()->toArray(),
        ]));
    }

    public function testACommandReplyRejectsAMissingInnerSignal(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer command reply is missing the inner signal payload');

        PeerDTO::fromWire(json_encode([
            PeerDTO::TYPE => PeerCommandReplyDTO::MESSAGE_TYPE,
            PeerCommandReplyDTO::FIELD_ORIGIN_NODE_ID => 'node-A',
            PeerCommandReplyDTO::FIELD_TARGET_NODE_ID => 'node-B',
        ]));
    }

    /**
     * Builds the application signal the forward frames carry.
     *
     * @return SignalDTO One signal an agent would answer a browser with
     */
    private function innerSignal(): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType('ws_user'),
            new SignalName('room_renamed'),
            new SignalData(['room' => 'Ada']),
        );
    }

    /**
     * Builds the fan-out an agent raises for a group, targeting metadata and all.
     *
     * @return SignalDTO One group fan-out with the two fields the receiving node resolves by
     */
    private function fanoutSignal(): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType('ws_group'),
            new SignalName('room_renamed'),
            new WebSocketSignalData(
                data: new SignalData(['room' => 'Ada']),
                targetGroup: 'room-7',
                excludeAcceptKey: 'ak-9',
            ),
        );
    }
}
