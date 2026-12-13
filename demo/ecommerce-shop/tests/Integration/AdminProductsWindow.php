<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Integration;

use Demo\EcommerceShop\Hilos;
use Demo\EcommerceShop\Pages\AdminProductsPage;
use Demo\EcommerceShop\Tables\EcommerceShopTableContext;
use Demo\EcommerceShop\Tables\Product\ProductTableRow;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\DTO\TableViewportDeltaDTO;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;

/** Opens Admin Products on the case's products library and reads its addressed viewport deltas. */
trait AdminProductsWindow
{
    /**
     * Subscribes one connection with an open products window and reads the one page answer.
     *
     * @param string $acceptKey Subscribing connection
     * @return list<array<string, mixed>> Wire arrays of the page answers, exactly one
     */
    private function subscribeProductsWindow(string $acceptKey): array
    {
        $this->openProductsWindow($acceptKey);

        $payloads = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === SignalTypeConstants::PAGE_RESPONSE) {
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
                $payloads[] = $signal->data->data->toArray();
            }
        }
        self::assertCount(1, $payloads);

        return $payloads;
    }

    /** @param string $acceptKey Subscribing connection */
    private function openProductsWindow(string $acceptKey): void
    {
        while (Hilos::$sr->getNextQueuedSignal() !== null) {
        }
        $windows = [EcommerceShopTableContext::products => new TableWindowDescriptorDTO(limit: TableConstants::NO_LIMIT)];
        Hilos::$sr->subscribeToPage(
            AdminProductsPage::PAGE,
            new WebSocketPageSubscribeSignalDTO($acceptKey, AdminProductsPage::PAGE, [], $windows),
        );
        Hilos::$sr->reportTableWindows($acceptKey, $windows);
        ExecutionContext::run(new ExecutionFrame(acceptKey: $acceptKey), function () use ($acceptKey): void {
            new AdminProductsPage($this->library)->onSubscribe($acceptKey, new PageRouteParams([]));
        });
    }

    /**
     * @param array<string, array<int, array{int, ?string, string}>> $expected Units, warehouse and availability by connection and product
     */
    private function assertProductWindowDeltas(array $expected): void
    {
        self::assertSame([], Hilos::$browser->flushToSignalRouter());
        $actual = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() !== SignalTypeConstants::TABLE_VIEWPORT_DELTA) {
                continue;
            }
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            $connection = $signal->data->targetAcceptKey;
            $delta = $signal->data->data;
            self::assertInstanceOf(TableViewportDeltaDTO::class, $delta);
            self::assertSame(AdminProductsPage::PAGE, $delta->page);
            self::assertSame(EcommerceShopTableContext::products, $delta->tableKey);
            self::assertSame(TableViewportDeltaDTO::KIND_ROW_UPDATED, $delta->kind);
            self::assertArrayNotHasKey($delta->rowKey, $actual[$connection] ?? []);
            $product = $delta->row[PagePayload::slots]['product'];
            $actual[$connection][$delta->rowKey] = [
                $product[ProductTableRow::units], $product[ProductTableRow::warehouseName], $product[ProductTableRow::availability],
            ];
        }
        ksort($actual);
        ksort($expected);
        foreach (array_keys($expected) as $connection) {
            ksort($expected[$connection]);
        }
        foreach (array_keys($actual) as $connection) {
            ksort($actual[$connection]);
        }
        self::assertSame($expected, $actual);
    }
}
