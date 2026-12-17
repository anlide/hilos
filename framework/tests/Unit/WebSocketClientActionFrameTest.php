<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\PageSubscriptionProof;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use PHPUnit\Framework\TestCase;

/** Covers the browser action frames at the server's inbound WebSocket handler. */
final class WebSocketClientActionFrameTest extends TestCase
{
    private ?SignalRouter $previousRouter;
    private ?AnalyticsCollector $previousCollector;

    /** Reads each browser frame through WebSocket dispatch and checks the resulting queued action. */
    public function testAcceptsTheActionFramesOfItsWireContractSample(): void
    {
        $accept = function (WireContractCase $case): void {
            $signal = WireContractServer::receiveActionSignal($case->json(), 'action-client', ['probe_action']);
            $this->assertSame($case->frame[SignalPayloadConstants::FIELD_ACTION], $signal->signalName->getName());
            $this->assertSame($case->frame[SignalPayloadConstants::FIELD_ACTION], $signal->data->action);
            $this->assertSame($case->frame[SignalPayloadConstants::FIELD_DATA], $signal->data->data);
            $this->assertSame($case->frame[SignalPayloadConstants::FIELD_REQUEST_ID] ?? null, $signal->data->requestId);
            $this->assertSame($case->frame[PageSubscriptionProof::pageSubscriptionProof] ?? null, $signal->data->pageSubscriptionProof);
        };

        WireContract::read('frame/action.json')->prove([
            'tracked' => $accept,
            'untracked' => $accept,
            'page-proof' => $accept,
        ]);
    }

    /** Isolates the inbound queue and analytics from the rest of the suite. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousRouter = Hilos::$sr;
        $this->previousCollector = Hilos::$ac;
        Hilos::$sr = new SignalRouter();
        Hilos::$ac = null;
    }

    /** Restores the queue and analytics used by the rest of the suite. */
    protected function tearDown(): void
    {
        Hilos::$ac = $this->previousCollector;
        Hilos::$sr = $this->previousRouter;
        parent::tearDown();
    }
}
