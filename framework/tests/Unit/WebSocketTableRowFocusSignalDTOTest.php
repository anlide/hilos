<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketTableRowFocusSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the client-to-server frame naming the row of one table a tab holds in focus for an open dialog (HIL-1050).
 */
final class WebSocketTableRowFocusSignalDTOTest extends TestCase
{
    private ?SignalRouter $previousRouter;
    private ?AnalyticsCollector $previousCollector;

    public function testRoundTripPreservesTheRowTheTabHolds(): void
    {
        $restored = WebSocketTableRowFocusSignalDTO::fromArray(new WebSocketTableRowFocusSignalDTO(
            acceptKey: 'ak',
            page: 'hilos_settings',
            tableKey: 'settings',
            rowKey: 'site.title',
        )->toArray());

        $this->assertSame('ak', $restored->acceptKey);
        $this->assertSame('hilos_settings', $restored->page);
        $this->assertSame('settings', $restored->tableKey);
        $this->assertSame('site.title', $restored->rowKey);
    }

    /**
     * An empty key is the release: the frame is whole, it just names no row to hold any more.
     */
    public function testAnEmptyRowKeyIsTheRelease(): void
    {
        $dto = WebSocketTableRowFocusSignalDTO::fromArray([
            WebSocketTableRowFocusSignalDTO::ACCEPT_KEY => 'ak',
            WebSocketTableRowFocusSignalDTO::TABLE_KEY => 'settings',
            WebSocketTableRowFocusSignalDTO::ROW_KEY => '',
        ]);

        $this->assertSame('', $dto->rowKey);
        $this->assertNull($dto->page);
    }

    /**
     * A frame without the key names no row to hold and none to let go of; it is not a release.
     */
    public function testFromArrayRefusesAFrameWithoutItsRowKey(): void
    {
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(WebSocketTableRowFocusSignalDTO::ROW_KEY);

        WebSocketTableRowFocusSignalDTO::fromArray([
            WebSocketTableRowFocusSignalDTO::ACCEPT_KEY => 'ak',
            WebSocketTableRowFocusSignalDTO::TABLE_KEY => 'settings',
        ]);
    }

    /**
     * A number cast to a string would hold a row the tab never named.
     */
    public function testFromArrayRefusesARowKeyOfAnotherType(): void
    {
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(WebSocketTableRowFocusSignalDTO::ROW_KEY);

        WebSocketTableRowFocusSignalDTO::fromArray([
            WebSocketTableRowFocusSignalDTO::ACCEPT_KEY => 'ak',
            WebSocketTableRowFocusSignalDTO::TABLE_KEY => 'settings',
            WebSocketTableRowFocusSignalDTO::ROW_KEY => 7,
        ]);
    }

    public function testFromArrayRefusesAFrameNamingNoTable(): void
    {
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(WebSocketTableRowFocusSignalDTO::TABLE_KEY);

        WebSocketTableRowFocusSignalDTO::fromArray([
            WebSocketTableRowFocusSignalDTO::ACCEPT_KEY => 'ak',
            WebSocketTableRowFocusSignalDTO::ROW_KEY => 'site.title',
        ]);
    }

    /**
     * Each frame of the wire contract sample, fed to the real inbound handler of a connection, leaves it as the one
     * signal that names the frame's page and carries its table and row for this connection.
     */
    public function testAcceptsTheRowFocusFramesOfItsWireContractSample(): void
    {
        $accept = function (WireContractCase $case): void {
            $client = WebSocketClientTestProbe::createSocketless();
            $client->acceptKey = 'row-focus-client';

            $client->acceptJson($case->json());

            $signal = Hilos::$sr->getNextQueuedSignal();
            $this->assertNull(Hilos::$sr->getNextQueuedSignal());
            $this->assertSame($case->frame[SignalPayloadConstants::FIELD_TYPE], $signal?->signalType->getType());
            $this->assertSame($case->frame[WebSocketTableRowFocusSignalDTO::PAGE], $signal->signalName->getName());
            $this->assertInstanceOf(WebSocketTableRowFocusSignalDTO::class, $signal->data);
            $this->assertSame('row-focus-client', $signal->data->acceptKey);
            $this->assertSame($case->frame[WebSocketTableRowFocusSignalDTO::PAGE], $signal->data->page);
            $this->assertSame($case->frame[WebSocketTableRowFocusSignalDTO::TABLE_KEY], $signal->data->tableKey);
            $this->assertSame($case->frame[WebSocketTableRowFocusSignalDTO::ROW_KEY], $signal->data->rowKey);
        };

        WireContract::read('frame/table_row_focus.json')->prove(['hold' => $accept, 'release' => $accept]);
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
}
