<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Page\DTO\PageResubscribeSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Files\Upload\DTO\UploadMemoryReservationData;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Tests the signal-forward peer frame (HIL-180).
 *
 * The frame round-trips the resolved target and the inner application signal over the wire
 * and is recognised by the peer-frame parser; a malformed frame is rejected as a transport
 * error rather than propagating out of the daemon loop.
 */
final class PeerSignalDTOTest extends TestCase
{
    #[TestWith([false], 'signal without a request')]
    #[TestWith([true], 'signal with a request')]
    public function testRoundTripsThroughTheWire(bool $withRequest): void
    {
        $frame = new PeerSignalDTO(
            originNodeId: 'node-A',
            targetNodeId: 'node-B',
            agentType: 'chat_agent',
            agentIndex: '42',
            signal: $this->signal(),
        );

        $coordinates = $withRequest ? new PeerRequestWire(17, 1_764_600_030_000) : null;
        $line = $coordinates?->line($frame) ?? $frame->toJson();
        $fields = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $this->assertEquals($coordinates, PeerRequestWire::envelopeOf($fields));
        $parsed = PeerDTO::fromWireData($fields, $line);

        $this->assertInstanceOf(PeerSignalDTO::class, $parsed);
        $this->assertSame(PeerSignalDTO::MESSAGE_TYPE, $parsed->getType());
        $this->assertSame('node-A', $parsed->originNodeId);
        $this->assertSame('node-B', $parsed->targetNodeId);
        $this->assertSame('chat_agent', $parsed->agentType);
        $this->assertSame('42', $parsed->agentIndex);
        $this->assertSame(SignalSource::AGENT, $parsed->signal->signalSource->getSource());
        $this->assertSame('chat_message', $parsed->signal->signalName->getName());
        $this->assertSame(['text' => 'hi'], $parsed->signal->data->toArray());
        self::assertArrayNotHasKey('pageAdmissionId', $fields);
    }

    public function testPageAdmissionRoundTripsInBothPeerWrappers(): void
    {
        $request = new WebSocketPageSubscribeSignalDTO('browser-key', 'products', deliveryId: 'request-1');
        $subscription = new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName('products'),
            $request,
        );
        $control = new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::PAGE_RESUBSCRIBE),
            new WebSocketSignalData(new PageResubscribeSignalData('products', []), targetAcceptKey: 'browser-key'),
        );
        $sent = new PeerSignalDTO('node-A', 'node-B', 'products_agent', null, $subscription, pageAdmissionId: 'opening-1');
        $returned = new PeerClientSignalDTO('node-B', 'node-A', 'browser-key', $control, 'request-1', pageAdmissionId: 'opening-1');

        self::assertSame($subscription->toArray(), $sent->toArray()['signal']);
        self::assertEquals($control->toArray(), $returned->toArray()['signal']);
        self::assertSame($sent->toArray(), PeerDTO::fromWire($sent->toJson())->toArray());
        self::assertSame($returned->toJson(), PeerDTO::fromWire($returned->toJson())->toJson());
        self::assertArrayNotHasKey('pageAdmissionId', (new PeerClientSignalDTO('node-B', 'node-A', 'browser-key', $control))->toArray());
    }

    public function testAForwardedWebSocketActionPreservesNumericTypes(): void
    {
        $action = new WebSocketActionSignalDTO(
            acceptKey: 'browser-key',
            action: 'project_action',
            data: ['integer' => 1, 'wholeFloat' => -1.0, 'fractionalFloat' => 1.25],
            requestId: 'request-1',
        );
        $frame = new PeerSignalDTO('node-A', 'node-B', 'project_agent', '42', new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::ACTION),
            new SignalName($action->action),
            $action,
        ));

        $parsed = PeerDTO::fromWire($frame->toJson());

        self::assertInstanceOf(PeerSignalDTO::class, $parsed);
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $parsed->signal->data);
        self::assertSame($frame->toArray(), $parsed->toArray());
    }

    #[TestWith([false], 'absent and explicit false')]
    #[TestWith([true], 'explicit permission')]
    public function testActionRefusalPermissionIsOptionalAndOnlyTrueIsWritten(bool $allowed): void
    {
        $action = new WebSocketActionSignalDTO('browser-key', 'project_action', [], requestId: 'request-1');
        $signal = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::ACTION),
            new SignalName($action->action), $action);
        $frame = new PeerSignalDTO('node-A', 'node-B', 'project_agent', null, $signal, actionRefusalAllowed: $allowed);
        $wire = $frame->toArray();
        $parsed = PeerDTO::fromWire($frame->toJson());
        self::assertInstanceOf(PeerSignalDTO::class, $parsed);
        self::assertSame($allowed, $parsed->actionRefusalAllowed);
        self::assertSame($allowed, array_key_exists('actionRefusalAllowed', $wire));
        self::assertArrayNotHasKey('actionRefusalAllowed', $wire['signal']);
        $wire['actionRefusalAllowed'] = false;
        $explicitFalse = PeerSignalDTO::fromArray($wire);
        self::assertFalse($explicitFalse->actionRefusalAllowed);
        self::assertArrayNotHasKey('actionRefusalAllowed', $explicitFalse->toArray());
    }

    #[TestWith([null], 'explicit null')]
    #[TestWith(['true'], 'string instead of boolean')]
    public function testRejectsNonBooleanActionRefusalPermission(mixed $value): void
    {
        $frame = new PeerSignalDTO('node-A', 'node-B', 'chat_agent', '42', $this->signal());
        $this->expectException(PeerTransportException::class);

        PeerSignalDTO::fromArray($frame->toArray() + ['actionRefusalAllowed' => $value]);
    }

    public function testActionPageDeliveryIsOptionalAndStaysOnThePeerEnvelope(): void
    {
        $frame = $this->browserActionFrame();
        $wire = $frame->toArray();
        self::assertSame($wire, PeerDTO::fromWire($frame->toJson())->toArray());
        self::assertArrayNotHasKey('actionPageDeliveryId', $wire);

        $bound = new PeerSignalDTO('node-A', 'node-B', 'project_agent', null, $frame->signal, actionPageDeliveryId: 'browser-key:1');
        $parsed = PeerDTO::fromWire($bound->toJson());

        self::assertInstanceOf(PeerSignalDTO::class, $parsed);
        self::assertSame('browser-key:1', $parsed->actionPageDeliveryId);
        self::assertSame($wire + ['actionPageDeliveryId' => 'browser-key:1'], $parsed->toArray());
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith([1])]
    #[TestWith(['browser-key:1', 'agent signal'])]
    #[TestWith(['browser-key:1', 'recovery relay'])]
    #[TestWith(['browser-key:1', 'page admission'])]
    #[TestWith(['browser-key:1', 'upload reservation'])]
    public function testRejectsMisfilledActionPageDelivery(mixed $value, ?string $frameType = null): void
    {
        $frame = match ($frameType) {
            'agent signal' => new PeerSignalDTO('node-A', 'node-B', 'chat_agent', '42', $this->signal()),
            'page admission' => new PeerSignalDTO('node-A', 'node-B', 'project_agent', null, new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE), new SignalName('products'),
                new WebSocketPageSubscribeSignalDTO('browser-key', 'products', deliveryId: 'browser-key:1'),
            ), pageAdmissionId: 'opening-1'),
            default => $this->browserActionFrame($frameType === 'recovery relay'),
        };
        $fields = $frame->toArray() + ['actionPageDeliveryId' => $value];
        if ($frameType === 'upload reservation') {
            $fields['uploadReservation'] = new UploadMemoryReservationData('window-1', 'portion-1', 17)->toArray();
        }
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer signal has invalid action page delivery metadata');

        PeerSignalDTO::fromArray($fields);
    }

    private function browserActionFrame(bool $relay = false): PeerSignalDTO
    {
        $action = new WebSocketActionSignalDTO('browser-key', 'project_action', []);
        $signal = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::ACTION),
            new SignalName($action->action), $action);

        return new PeerSignalDTO('node-A', 'node-B', 'project_agent', null, $signal, placementRecoveryRelay: $relay);
    }

    public function testPlacementRecoveryRelayIsOptionalAndRoundTripsOnlyWhenTrue(): void
    {
        $frame = new PeerSignalDTO('node-A', 'node-B', 'chat_agent', '42', $this->signal());
        $wire = $frame->toArray();
        $this->assertArrayNotHasKey('placementRecoveryRelay', $wire);
        $this->assertArrayNotHasKey('placementRecoveryRelay', PeerSignalDTO::fromArray($wire + ['placementRecoveryRelay' => false])->toArray());

        $relay = PeerSignalDTO::fromArray($wire + ['placementRecoveryRelay' => true]);

        $this->assertSame($wire + ['placementRecoveryRelay' => true], PeerDTO::fromWire($relay->toJson())->toArray());
    }

    #[DataProvider('invalidPlacementRecoveryRelays')]
    public function testRejectsNonBooleanPlacementRecoveryRelay(mixed $value): void
    {
        $frame = new PeerSignalDTO('node-A', 'node-B', 'chat_agent', '42', $this->signal());
        $this->expectException(PeerTransportException::class);

        PeerSignalDTO::fromArray($frame->toArray() + ['placementRecoveryRelay' => $value]);
    }

    public static function invalidPlacementRecoveryRelays(): iterable
    {
        yield 'explicit null' => [null];
        yield 'integer' => [1];
        yield 'string' => ['true'];
        yield 'array' => [[]];
    }

    public function testPreservesNullAgentIndex(): void
    {
        $frame = new PeerSignalDTO('node-A', 'node-B', 'singleton_agent', null, $this->signal());

        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerSignalDTO::class, $parsed);
        $this->assertNull($parsed->agentIndex);
    }

    public function testRejectsMissingTargetNodeId(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer signal is missing the target node id');

        PeerSignalDTO::fromArray([
            PeerSignalDTO::FIELD_ORIGIN_NODE_ID => 'node-A',
            PeerSignalDTO::FIELD_AGENT_TYPE => 'chat_agent',
            PeerSignalDTO::FIELD_SIGNAL => $this->signal()->toArray(),
        ]);
    }

    public function testRejectsMissingOriginNodeId(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer signal is missing the origin node id');

        PeerSignalDTO::fromArray([
            PeerSignalDTO::FIELD_TARGET_NODE_ID => 'node-B',
            PeerSignalDTO::FIELD_AGENT_TYPE => 'chat_agent',
            PeerSignalDTO::FIELD_SIGNAL => $this->signal()->toArray(),
        ]);
    }

    public function testRejectsMissingInnerSignal(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer signal is missing the inner signal payload');

        PeerSignalDTO::fromArray([
            PeerSignalDTO::FIELD_ORIGIN_NODE_ID => 'node-A',
            PeerSignalDTO::FIELD_TARGET_NODE_ID => 'node-B',
            PeerSignalDTO::FIELD_AGENT_TYPE => 'chat_agent',
        ]);
    }

    /**
     * Builds a minimal application signal to carry inside the frame.
     */
    private function signal(): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType('agent_signal'),
            new SignalName('chat_message'),
            new SignalData(['text' => 'hi']),
        );
    }
}
