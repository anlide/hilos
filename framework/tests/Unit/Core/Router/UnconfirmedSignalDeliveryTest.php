<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\Router;

use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\UnconfirmedSignalData;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterMeasurementsSignalData;
use Hilos\Hilos;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\DTO\DaemonWorkerSignalDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Unit\DaemonManagerSignalFacadeTestManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

require_once dirname(__DIR__, 2) . '/DaemonManagerSignalFacadeTest.php';

final class UnconfirmedSignalDeliveryTest extends TestCase
{
    /** @return array<string, array{string, SignalDataInterface, SignalDelivery, bool}> */
    public static function queuedSignals(): array
    {
        return [
            'ordinary agent signal' => [
                SignalTypeConstants::AGENT_SIGNAL, new AgentSignalData(new SignalData()), SignalDelivery::Confirmed, true,
            ],
            'unconfirmed agent signal' => [
                SignalTypeConstants::AGENT_SIGNAL, new AgentSignalData(new UnconfirmedProgressSignalData()), SignalDelivery::Unconfirmed, false,
            ],
            'ordinary browser signal' => [
                SignalTypeConstants::WS_USER, new WebSocketSignalData(new SignalData(), targetAcceptKey: 'viewer'), SignalDelivery::Confirmed, false,
            ],
            'unconfirmed browser signal' => [
                SignalTypeConstants::WS_USER, new WebSocketSignalData(new UnconfirmedProgressSignalData(), targetAcceptKey: 'viewer'),
                SignalDelivery::Unconfirmed, false,
            ],
        ];
    }

    #[DataProvider('queuedSignals')]
    public function testDeliverySurvivesQueueAndWire(string $type, SignalDataInterface $data, SignalDelivery $delivery, bool $expectsReport): void
    {
        $router = new SignalRouter();
        $router->queueSignal(new SignalSource(SignalSource::WORKER), new SignalType($type), new SignalName('progress'), $data);
        $signal = $router->getNextQueuedSignal();
        self::assertNotNull($signal);
        if ($delivery === SignalDelivery::Unconfirmed) {
            self::assertSame('unconfirmed', $signal->meta['delivery']);
        } else {
            self::assertArrayNotHasKey('delivery', $signal->meta);
        }

        $received = SignalDTO::fromJson($signal->toJson());
        self::assertSame($signal->meta, $received->meta);
        self::assertSame($delivery, SignalDelivery::of($received));
        self::assertSame($expectsReport, SignalDelivery::confirms($received));
        self::assertSame($expectsReport, PeerRequestWire::confirmsSignal($received));
    }

    /** The real measurement reporter preserves analytics and sends without a worker report. */
    public function testMasterMeasurementKeepsTheAnalyticsKeyWithoutADeliveryId(): void
    {
        $router = Hilos::$sr;
        $analytics = Hilos::$ac;
        try {
            $master = new DaemonManagerSignalFacadeTestManager();
            $workers = $master->addWorkerServer();
            Hilos::$ac = new AnalyticsCollector();
            Hilos::$ac->startUserActionCapture('refresh');
            new ReflectionMethod(DaemonManager::class, 'reportMeasurements')->invoke($master, 1.0);

            self::assertCount(1, $workers->delivered);
            $delivery = $workers->delivered[0];
            self::assertSame(HilosSignalConstants::DAEMON_MASTER_MEASUREMENTS, $delivery->signal->signalName->getName());
            self::assertInstanceOf(AgentSignalData::class, $delivery->signal->data);
            self::assertInstanceOf(DaemonMasterMeasurementsSignalData::class, $delivery->signal->data->data);
            self::assertSame(['userActionKey' => 'refresh', 'delivery' => 'unconfirmed'], $delivery->signal->meta);
            self::assertNull($delivery->deliveryId);
            self::assertNull($delivery->deadlineAtMs);
        } finally {
            Hilos::$ac = $analytics;
            Hilos::$sr = $router;
        }
    }

    /** A master broadcast retains reliable delivery for a marked payload. */
    public function testWorkerBroadcastWithAnUnconfirmedPayloadStaysReliable(): void
    {
        $router = Hilos::$sr;
        try {
            $master = new DaemonManagerSignalFacadeTestManager();
            $workers = $master->addWorkerServer();
            $workers->addWorker();
            $master->sendToWorkers('progress', new UnconfirmedProgressSignalData());

            $frames = $workers->framesPerWorker();
            self::assertCount(1, $frames);
            self::assertCount(1, $frames[0]);
            $frame = WorkerDTO::factoryWorkerDTO($frames[0][0]);
            self::assertInstanceOf(DaemonWorkerSignalDTO::class, $frame);
            self::assertInstanceOf(UnconfirmedProgressSignalData::class, $frame->data);
            self::assertSame(DeliveryClass::Reliable, $frame::delivery());
        } finally {
            Hilos::$sr = $router;
        }
    }

    public function testPageHandoffProofIsExemptFromHandlerReports(): void
    {
        $signal = new SignalDTO(
            new SignalSource(SignalSource::WORKER),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('handoff'),
            new AgentSignalData(new SignalData()),
            [PageHandoffIdentity::META_PROOF => PageHandoffIdentity::GRANTED],
        );

        self::assertSame(SignalDelivery::Confirmed, SignalDelivery::of($signal));
        self::assertFalse(SignalDelivery::confirms($signal));
        self::assertFalse(PeerRequestWire::confirmsSignal($signal));
    }
}

final class UnconfirmedProgressSignalData extends SignalData implements UnconfirmedSignalData
{
}
