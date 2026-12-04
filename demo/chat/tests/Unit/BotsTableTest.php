<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Unit;

use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Database\Entity\Item\Bot as EntityBot;
use Demo\Chat\Database\Object\Item\Bot as ObjectBot;
use Demo\Chat\Database\View\Collection\Bots;
use Demo\Chat\Database\View\Item\Bot as DbBot;
use Demo\Chat\Hilos;
use Demo\Chat\Runtime\State\Item\BotAgentStatus as StateBotAgentStatus;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Demo\Chat\Tables\Bot\BotTableRow;
use Demo\Chat\Tables\Bot\BotsTable;
use Demo\Chat\Tables\Bot\DTO\BotUpdateActionDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\Exception\TableRowKeyMissingException;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Runtime\View\Collection\RtCollection;
use Hilos\Runtime\View\Context\RtContext;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Unit tests for the bots table viewport serialization.
 */
final class BotsTableTest extends TestCase
{
    public function testSortableFieldsMatchTheBotsTableColumns(): void
    {
        $table = new BotsTable();
        $this->assertSame([
            BotTableRow::name => BotTableRow::name,
            BotTableRow::status => BotTableRow::status,
            BotTableRow::active => BotTableRow::active,
        ], (new ReflectionMethod($table, 'sortableFields'))->invoke($table));
    }

    public function testBrowserRowSplitsIntoBotAndStatusSlots(): void
    {
        $table = new BotsTable();
        $row = new BotTableRow(
            id: 3,
            name: 'Aria',
            description: 'A helpful bot',
            style: 'concise',
            topics: 'tables',
            personality: 'precise',
            active: true,
            reactionDelayMin: 1,
            reactionDelayMax: 5,
            reactionChance: 50,
            topicMatchRequired: false,
            cooldownAfterMessage: 10,
            priority: 2,
            messageCount: 7,
            status: StateBotAgentStatus::STATUS_JOINED,
        );

        $this->assertSame(
            [
                BrowserPageSignalData::rowKey => 3,
                BrowserPageSignalData::sources => [
                    ChatDbContext::bots => [
                        BotTableRow::id => 3,
                        BotTableRow::name => 'Aria',
                        BotTableRow::description => 'A helpful bot',
                        BotTableRow::style => 'concise',
                        BotTableRow::topics => 'tables',
                        BotTableRow::personality => 'precise',
                        BotTableRow::active => true,
                        BotTableRow::reactionDelayMin => 1,
                        BotTableRow::reactionDelayMax => 5,
                        BotTableRow::reactionChance => 50,
                        BotTableRow::topicMatchRequired => false,
                        BotTableRow::cooldownAfterMessage => 10,
                        BotTableRow::priority => 2,
                        BotTableRow::messageCount => 7,
                    ],
                    ChatRtContext::botAgentStatuses => [
                        StateBotAgentStatus::status => StateBotAgentStatus::STATUS_JOINED,
                    ],
                ],
            ],
            $table->browserRow($row),
        );

        $fields = $row->toArray();
        unset($fields[BotTableRow::messageCount]);
        $this->assertSame($fields, BotTableRow::fromArray($fields)->toArray());
        $fields[BotTableRow::messageCount] = null;
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(BotTableRow::messageCount);
        BotTableRow::fromArray($fields);
    }

    public function testDbUpdatesCarryOnlyAnAnnouncedMessageCount(): void
    {
        $bot = EntityBot::fromRow([
            EntityBot::id => 3,
            EntityBot::name => 'Aria',
            EntityBot::description => 'Updated profile',
            EntityBot::message_count => 7,
        ]);
        $db = $this->createStub(HilosDbContext::class);
        $db->method('__get')->willReturnMap([[ChatDbContext::bots, Bots::fromSingleItem(new DbBot(ObjectBot::fromEntity($bot)))]]);
        $rt = $this->createStub(RtContext::class);
        $rt->method('__get')->willReturnMap([[ChatRtContext::botAgentStatuses, $this->createStub(RtCollection::class)]]);
        $previousDb = Hilos::$db;
        $previousRt = Hilos::$rt;
        Hilos::$db = $db;
        Hilos::$rt = $rt;
        try {
            $table = new BotsTable();
            foreach ([1, 0] as $count) {
                $mutation = $table->buildMutationForSourceEvent(SourceChange::dbUpdated(
                    ChatDbContext::bots, '3', [EntityBot::message_count => $count],
                ));
                $this->assertInstanceOf(BotTableRow::class, $mutation?->row);
                $this->assertSame($count, $mutation->row->toArray()[BotTableRow::messageCount] ?? null);
            }

            $profile = $table->buildMutationForSourceEvent(SourceChange::dbUpdated(
                ChatDbContext::bots, '3', [EntityBot::description => 'Updated profile'],
            ));
            $this->assertInstanceOf(BotTableRow::class, $profile?->row);
            $this->assertSame('Updated profile', $profile->row->description);
            $this->assertArrayNotHasKey(BotTableRow::messageCount, $profile->row->toArray());
        } finally {
            Hilos::$db = $previousDb;
            Hilos::$rt = $previousRt;
        }
    }

    public function testBrowserRowRefusesAKeylessRowInsteadOfSendingAnEmptyKey(): void
    {
        $table = new BotsTable();
        $keyless = new class extends AbstractTableRow {
            /**
             * @return string|int|null Row key, absent because this row is a placeholder
             */
            public function getRowKey(): string|int|null
            {
                return null;
            }

            /**
             * @return string Payload key the row key travels under
             */
            public static function keyField(): string
            {
                return 'id';
            }

            /**
             * @return array<string, mixed> Row payload
             */
            public function toArray(): array
            {
                return [];
            }

            /**
             * @param array<string, mixed> $data Source data
             * @return static Row instance
             */
            public static function fromArray(array $data): static
            {
                return new static();
            }
        };

        $this->expectException(TableRowKeyMissingException::class);
        $table->browserRow($keyless);
    }

    public function testTheUpdateActionRefusesAPayloadThatNamesNoBot(): void
    {
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(BotTableRow::id);

        BotUpdateActionDTO::fromArray([BotTableRow::name => 'Aria']);
    }

    public function testTheUpdateActionRefusesAnActiveFlagThatIsNotABoolean(): void
    {
        // `?? false` read an absent flag and a flag lowered on purpose as the same
        // thing; a flag written as anything but a boolean is refused for the same
        // reason — nobody decided it.
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(BotTableRow::active);

        BotUpdateActionDTO::fromArray([BotTableRow::id => 3, BotTableRow::active => 'yes']);
    }

    public function testAnUpdateActionLeavingTheFlagOutStillMeansDoNotTouchIt(): void
    {
        $dto = BotUpdateActionDTO::fromArray([BotTableRow::id => 3, BotTableRow::name => ' Aria ']);

        $this->assertSame(3, $dto->id);
        $this->assertSame('Aria', $dto->name);
        $this->assertNull($dto->active);
    }
}
