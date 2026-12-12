<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketTableFacetsSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableRenderedSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableViewportSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use PHPUnit\Framework\TestCase;

final class WebSocketTableRequestWireContractTest extends TestCase
{
    private const string ACCEPT_KEY = 'table-request-client';

    private ?SignalRouter $previousRouter;
    private ?AnalyticsCollector $previousCollector;

    /** A viewport keeps its window address and preserves the order of its sort components. */
    public function testAcceptsTableViewportFrames(): void
    {
        $accept = function (WireContractCase $case): void {
            $viewport = $this->acceptRequest($case)->data;
            $this->assertInstanceOf(WebSocketTableViewportSignalDTO::class, $viewport);
            $this->assertSame(self::ACCEPT_KEY, $viewport->acceptKey);
            $this->assertSame($case->frame[WebSocketTableViewportSignalDTO::PAGE], $viewport->page);
            $this->assertSame($case->frame[WebSocketTableViewportSignalDTO::TABLE_KEY], $viewport->tableKey);
            $this->assertSame($case->frame[WebSocketTableViewportSignalDTO::LIMIT], $viewport->limit);
            $this->assertSame($case->frame[WebSocketTableViewportSignalDTO::PAGE_INDEX] ?? null, $viewport->pageIndex);
            $this->assertSame($case->frame[WebSocketTableViewportSignalDTO::ANCHOR] ?? null, $viewport->anchor?->values);
            $this->assertSame(
                $case->frame[WebSocketTableViewportSignalDTO::ANCHOR_DIRECTION] ?? TableAnchorDirection::After->value,
                $viewport->anchorDirection->value,
            );
            $this->assertSame($case->frame[WebSocketTableViewportSignalDTO::FILTER] ?? [], $viewport->filter);
            $this->assertSame($case->frame[WebSocketTableViewportSignalDTO::SORT] ?? null, $viewport->sort?->toArray());
            $this->assertSame($case->frame[WebSocketTableViewportSignalDTO::RENDERED] ?? [], $viewport->rendered);
            $this->assertSame($case->frame[WebSocketTableViewportSignalDTO::REQUEST_ID] ?? null, $viewport->requestId);
        };

        WireContract::read('frame/table_viewport.json')->prove([
            'by-page' => $accept,
            'by-anchor' => $accept,
            'at-edge' => $accept,
        ]);
    }

    /** An empty options map reaches the table as a request to clear its options. */
    public function testAcceptsTableFacetsFrames(): void
    {
        $accept = function (WireContractCase $case): void {
            $facets = $this->acceptRequest($case)->data;
            $this->assertInstanceOf(WebSocketTableFacetsSignalDTO::class, $facets);
            $this->assertSame(self::ACCEPT_KEY, $facets->acceptKey);
            $this->assertSame($case->frame[WebSocketTableFacetsSignalDTO::PAGE], $facets->page);
            $this->assertSame($case->frame[WebSocketTableFacetsSignalDTO::TABLE_KEY], $facets->tableKey);
            $this->assertSame($case->frame[WebSocketTableFacetsSignalDTO::FACETS], $facets->facets);
        };

        WireContract::read('frame/table_facets.json')->prove(['options' => $accept, 'clear' => $accept]);
    }

    /** An empty list reaches the table as a request to clear its rendered fields. */
    public function testAcceptsTableRenderedFrames(): void
    {
        $accept = function (WireContractCase $case): void {
            $rendered = $this->acceptRequest($case)->data;
            $this->assertInstanceOf(WebSocketTableRenderedSignalDTO::class, $rendered);
            $this->assertSame(self::ACCEPT_KEY, $rendered->acceptKey);
            $this->assertSame($case->frame[WebSocketTableRenderedSignalDTO::PAGE], $rendered->page);
            $this->assertSame($case->frame[WebSocketTableRenderedSignalDTO::TABLE_KEY], $rendered->tableKey);
            $this->assertSame($case->frame[WebSocketTableRenderedSignalDTO::RENDERED], $rendered->rendered);
        };

        WireContract::read('frame/table_rendered.json')->prove(['fields' => $accept, 'clear' => $accept]);
    }

    /** Isolates the signal queue and analytics from the rest of the suite. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousRouter = Hilos::$sr;
        $this->previousCollector = Hilos::$ac;
        Hilos::$sr = new SignalRouter();
        Hilos::$ac = null;
    }

    /** Restores the facades used by the rest of the suite. */
    protected function tearDown(): void
    {
        Hilos::$ac = $this->previousCollector;
        Hilos::$sr = $this->previousRouter;
        parent::tearDown();
    }

    /**
     * @param WireContractCase $case Complete browser frame
     * @return SignalDTO The sole queued signal, routed to the frame's page
     */
    private function acceptRequest(WireContractCase $case): SignalDTO
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = self::ACCEPT_KEY;
        $client->acceptJson($case->json());

        $signal = Hilos::$sr->getNextQueuedSignal();
        $this->assertNotNull($signal, "No signal queued for {$case->name}");
        $this->assertNull(Hilos::$sr->getNextQueuedSignal(), "Extra signal queued for {$case->name}");
        $this->assertSame($case->frame[SignalPayloadConstants::FIELD_TYPE], $signal->signalType->getType());
        $this->assertSame($case->frame[SignalPayloadConstants::FIELD_PAGE], $signal->signalName->getName());

        return $signal;
    }
}
