<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Table\DTO\TableAnchorDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the window a tab reports on its page subscription (HIL-642).
 *
 * The descriptor is the body of a table_viewport frame without its address, and it is read
 * under the same rules — including the refusal of a window addressed two ways at once, which
 * is the one thing about it a server may not guess at.
 */
final class TableWindowDescriptorDTOTest extends TestCase
{
    public function testAnAnchoredWindowSurvivesItsOwnWireForm(): void
    {
        $descriptor = new TableWindowDescriptorDTO(
            filter: [TableConstants::FILTER_KEY_SEARCH => 'ada'],
            sort: TableSortOrderDTO::of(new TableSortDTO('key', TableConstants::ORDER_DESC)),
            limit: 25,
            anchor: new TableAnchorDTO(['key' => 'theme.dark']),
            anchorDirection: TableAnchorDirection::Before,
        );

        $restored = TableWindowDescriptorDTO::fromArray($descriptor->toArray());

        $this->assertSame([TableConstants::FILTER_KEY_SEARCH => 'ada'], $restored->filter);
        $this->assertSame('key', $restored->sort?->last()->field);
        $this->assertSame(TableConstants::ORDER_DESC, $restored->sort?->last()->direction);
        $this->assertSame(25, $restored->limit);
        $this->assertSame(['key' => 'theme.dark'], $restored->anchor?->toArray());
        $this->assertSame(TableAnchorDirection::Before, $restored->anchorDirection);
        $this->assertNull($restored->pageIndex);
    }

    public function testANumberedPageSurvivesItsOwnWireForm(): void
    {
        $restored = TableWindowDescriptorDTO::fromArray(
            new TableWindowDescriptorDTO(limit: 10, pageIndex: 3)->toArray(),
        );

        $this->assertSame(3, $restored->pageIndex);
        $this->assertNull($restored->anchor);
    }

    public function testAWindowAddressedBothWaysAtOnceIsRefused(): void
    {
        $this->expectException(InvalidFormatException::class);

        TableWindowDescriptorDTO::fromArray([
            TableWindowDescriptorDTO::LIMIT => 10,
            TableWindowDescriptorDTO::PAGE_INDEX => 2,
            TableWindowDescriptorDTO::ANCHOR => ['key' => 'a'],
        ]);
    }

    public function testADescriptorWithoutASizeIsNotADescriptor(): void
    {
        $this->expectException(InvalidFormatException::class);

        // A tab reports a window it is holding, and a window it is holding has a size; without
        // one there is nothing to tell the cold entry from a report of the whole set.
        TableWindowDescriptorDTO::fromArray([TableWindowDescriptorDTO::PAGE_INDEX => 0]);
    }

    public function testTheSubscribeFrameCarriesTheWindowsBothWays(): void
    {
        $frame = new WebSocketPageSubscribeSignalDTO(
            acceptKey: 'ak-1',
            page: 'settings',
            tableWindows: ['settings' => new TableWindowDescriptorDTO(limit: 10, pageIndex: 1)],
        );

        $restored = WebSocketPageSubscribeSignalDTO::fromArray($frame->toArray());

        $this->assertSame(10, $restored->tableWindows['settings']->limit);
        $this->assertSame(1, $restored->tableWindows['settings']->pageIndex);
    }

    /**
     * A subscribe carries its windows into the queued page subscription, and its opening pair into the
     * analytics journal alone.
     */
    public function testTheBrowserSubscribeFrameRestoresItsWindowsAndLeavesItsOpeningPairToAnalytics(): void
    {
        $previousRouter = Hilos::$sr;
        $previousEnv = Hilos::$env;
        $previousCollector = Hilos::$ac;
        Hilos::$env = new EnvAccessor();

        try {
            WireContract::read('frame/page_subscribe.json')->prove([
                'numbered-and-anchored' => function (WireContractCase $case): void {
                    [$subscribe, $opening] = $this->acceptSubscribe($case);
                    $this->assertSame(['id' => '42'], $subscribe->params);
                    $this->assertSame(['numbered', 'anchored'], array_keys($subscribe->tableWindows));

                    $numbered = $subscribe->tableWindows['numbered'];
                    $this->assertSame(2, $numbered->pageIndex);
                    $this->assertNull($numbered->anchor);

                    $anchored = $subscribe->tableWindows['anchored'];
                    $this->assertNull($anchored->pageIndex);
                    $this->assertSame(['id' => 1], $anchored->anchor?->toArray());
                    $this->assertSame(TableAnchorDirection::After, $anchored->anchorDirection);
                    $this->assertSame([$opening['key'], 'open'], [$opening['pageOpeningKey'], $opening['pageViewKind']]);
                },
                'view-open' => function (WireContractCase $case): void {
                    [$subscribe, $opening] = $this->acceptSubscribe($case);
                    $this->assertSame(['id' => '42'], $subscribe->params);
                    $this->assertSame([], $subscribe->tableWindows);
                    $this->assertOpeningPair($case, 'open', $opening);
                },
                'view-change' => function (WireContractCase $case): void {
                    [$subscribe, $opening] = $this->acceptSubscribe($case);
                    $this->assertSame(['id' => '43'], $subscribe->params);
                    $this->assertSame([], $subscribe->tableWindows);
                    $this->assertOpeningPair($case, 'change', $opening);
                },
                'view-repeat' => function (WireContractCase $case): void {
                    [$subscribe, $opening] = $this->acceptSubscribe($case);
                    $this->assertSame(['id' => '43'], $subscribe->params);
                    $this->assertSame(['numbered'], array_keys($subscribe->tableWindows));
                    $this->assertSame(2, $subscribe->tableWindows['numbered']->pageIndex);
                    $this->assertOpeningPair($case, 'repeat', $opening);
                },
            ]);
        } finally {
            Hilos::$ac = $previousCollector;
            Hilos::$env = $previousEnv;
            Hilos::$sr = $previousRouter;
        }
    }

    public function testASubscribeFrameThatReportsNoWindowCarriesNoKeyForThem(): void
    {
        $frame = new WebSocketPageSubscribeSignalDTO(acceptKey: 'ak-1', page: 'settings');

        // An absent key and an empty map say the same thing — this tab is holding no window —
        // and the frame says it by leaving the key out, as it does for its params.
        $this->assertArrayNotHasKey(WebSocketPageSubscribeSignalDTO::TABLE_WINDOWS, $frame->toArray());
        $this->assertSame([], WebSocketPageSubscribeSignalDTO::fromArray($frame->toArray())->tableWindows);
    }

    public function testTheOptionsATabAskedCountsBesideSurviveTheirWireForm(): void
    {
        $restored = TableWindowDescriptorDTO::fromArray(
            new TableWindowDescriptorDTO(limit: 10, facets: ['channel' => ['email', 'sms']])->toArray(),
        );

        $this->assertSame(['channel' => ['email', 'sms']], $restored->facets);
    }

    /**
     * A tab coming back after a broken socket keeps its window over a malformed option: the option
     * costs its own number, and the descriptor is not refused for it.
     */
    public function testAMalformedOptionIsDroppedAndTheWindowIsKept(): void
    {
        $restored = TableWindowDescriptorDTO::fromArray([
            TableWindowDescriptorDTO::LIMIT => 10,
            TableWindowDescriptorDTO::FACETS => ['channel' => ['email', ['nested']], 'status' => 'failed'],
        ]);

        $this->assertSame(10, $restored->limit);
        $this->assertSame(['channel' => ['email']], $restored->facets);
    }

    public function testADescriptorThatAskedForNoCountsCarriesNoKeyForThem(): void
    {
        $this->assertArrayNotHasKey(
            TableWindowDescriptorDTO::FACETS,
            new TableWindowDescriptorDTO(limit: 10)->toArray(),
        );
    }

    public function testTheDrawnFieldsSurviveTheirWireForm(): void
    {
        $restored = TableWindowDescriptorDTO::fromArray(
            new TableWindowDescriptorDTO(limit: 10, rendered: ['name', 'presence'])->toArray(),
        );

        $this->assertSame(['name', 'presence'], $restored->rendered);
    }

    public function testADescriptorDeclaringNoDrawnFieldsCarriesNoKeyForThem(): void
    {
        $array = new TableWindowDescriptorDTO(limit: 10)->toArray();

        $this->assertArrayNotHasKey(TableWindowDescriptorDTO::RENDERED, $array);
        $this->assertSame([], TableWindowDescriptorDTO::fromArray($array)->rendered);
    }

    /**
     * Unlike a malformed option, a malformed drawn field is not dropped: a field left out of the
     * list would stop raising deltas without anyone hearing of it (HIL-880).
     */
    public function testADrawnFieldThatIsNotAStringRefusesTheDescriptor(): void
    {
        $this->expectException(InvalidFormatException::class);

        TableWindowDescriptorDTO::fromArray([
            TableWindowDescriptorDTO::LIMIT => 10,
            TableWindowDescriptorDTO::RENDERED => ['name', ['presence']],
        ]);
    }

    /**
     * Feeds one subscribe sample to a handshaken connection whose process collects analytics.
     *
     * @param WireContractCase $case Subscribe the browser sent
     * @return array{WebSocketPageSubscribeSignalDTO, array<string, mixed>} The one queued subscribe and the
     *     journal record of the page it opened
     */
    private function acceptSubscribe(WireContractCase $case): array
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$ac = new AnalyticsCollector();
        $client = WebSocketClientTestProbe::createSocketless();
        $client->feedBrowserUpgrade(null, WebSocketClientTestProbe::browserTextFrame($case->text()));

        $this->assertSame(SignalTypeConstants::HANDSHAKE, Hilos::$sr->getNextQueuedSignal()?->signalType->getType());
        $signal = Hilos::$sr->getNextQueuedSignal();
        $this->assertSame(SignalTypeConstants::PAGE_SUBSCRIBE, $signal?->signalType->getType());
        $this->assertSame('p', $signal->signalName->getName());
        $this->assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $signal->data);
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
        $this->assertSame($client->acceptKey, $signal->data->acceptKey);
        $this->assertSame($client->acceptKey . ':1', $signal->data->deliveryId);
        $this->assertSame('p', $signal->data->page);
        $this->assertArrayNotHasKey('pageOpeningKey', $signal->data->toArray());
        $this->assertArrayNotHasKey('pageViewKind', $signal->data->toArray());

        Hilos::$ac->flush();
        $journal = Hilos::$sr->getNextQueuedSignal();
        $this->assertInstanceOf(AgentSignalData::class, $journal?->data);
        $this->assertInstanceOf(AnalyticsJournalAppendSignalData::class, $journal->data->data);
        $lines = $journal->data->data->lines;
        $this->assertCount(2, $lines);
        $opening = json_decode($lines[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(AnalyticsJournalRecord::TYPE_PAGE_SESSION_OPEN, $opening['t']);
        $this->assertSame($case->frame['params'], $opening['params']);

        return [$signal->data, $opening];
    }

    /**
     * @param WireContractCase $case Subscribe the browser sent
     * @param string $kind Kind of the view the case stands for
     * @param array<string, mixed> $opening Journal record of the page the subscribe opened
     */
    private function assertOpeningPair(WireContractCase $case, string $kind, array $opening): void
    {
        $this->assertSame(
            [$case->frame['pageOpeningKey'], $kind],
            [$opening['pageOpeningKey'], $opening['pageViewKind']],
        );
        $this->assertSame($case->frame['pageViewKind'], $kind);
        $this->assertNotSame($opening['key'], $opening['pageOpeningKey']);
    }
}
