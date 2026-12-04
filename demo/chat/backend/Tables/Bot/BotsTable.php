<?php

declare(strict_types=1);

namespace Demo\Chat\Tables\Bot;

use Demo\Chat\Browser\ChatBrowserContext;
use Demo\Chat\Browser\ChatBrowserSource;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Database\Entity\Item\Bot as EntityBot;
use Demo\Chat\Database\Object\Item\Bot as ObjectBot;
use Demo\Chat\Database\View\Item\Bot as DbBot;
use Demo\Chat\Hilos;
use Demo\Chat\Runtime\State\Item\BotAgentStatus as StateBotAgentStatus;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Demo\Chat\Tables\Bot\Actions\BotItemActions;
use Demo\Chat\Tables\Bot\Actions\BotsTableActions;
use Hilos\AdminViewMode\WireField;
use Hilos\Core\Browser\Config\BrowserTableConfigKey;
use Hilos\Core\Browser\Config\BrowserTableFieldKey;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\Exception\TableSearchNotSupportedException;
use Hilos\Core\Table\Exception\TableSearchFieldUnknownException;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\Core\Table\Definition\ViewportTable;
use Hilos\Core\Table\DTO\TableAnchorDTO;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableRowMutationDTO;
use Hilos\Core\Table\DTO\TableSnapshotDTO;
use Hilos\Core\Table\Exception\TableRowKeyMissingException;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Core\Table\TableSortWhitelist;
use Hilos\Database\Actions\Exception\ObjectCollectionNullException;
use Hilos\Database\DatabaseException;
use Hilos\HilosException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Throwable;

/**
 * Table definition for bot administration rows and actions.
 *
 * @property-read BotsTableActions $actions Table-level bot creation actions
 */
final class BotsTable extends TableDefinition implements ViewportTable
{
    public const array BROWSER = [
        BrowserTableConfigKey::SOURCES => [
            ChatBrowserSource::DB_BOTS,
            ChatBrowserSource::RT_BOT_AGENT_STATUSES,
        ],
        BrowserTableConfigKey::ROWS => [
            [
                BrowserTableFieldKey::SOURCE => ChatBrowserSource::DB_BOTS,
                BrowserTableFieldKey::ROW_KEY => ObjectBot::id,
                BrowserTableFieldKey::FIELDS => [
                    ObjectBot::id => BotTableRow::id,
                    ObjectBot::name => BotTableRow::name,
                    ObjectBot::description => BotTableRow::description,
                    ObjectBot::style => BotTableRow::style,
                    ObjectBot::topics => BotTableRow::topics,
                    ObjectBot::personality => BotTableRow::personality,
                    ObjectBot::active => BotTableRow::active,
                    ObjectBot::reactionDelayMin => BotTableRow::reactionDelayMin,
                    ObjectBot::reactionDelayMax => BotTableRow::reactionDelayMax,
                    ObjectBot::reactionChance => BotTableRow::reactionChance,
                    ObjectBot::topicMatchRequired => BotTableRow::topicMatchRequired,
                    ObjectBot::cooldownAfterMessage => BotTableRow::cooldownAfterMessage,
                    ObjectBot::priority => BotTableRow::priority,
                    ObjectBot::messageCount => BotTableRow::messageCount,
                ],
            ],
            [
                BrowserTableFieldKey::SOURCE => ChatBrowserSource::RT_BOT_AGENT_STATUSES,
                BrowserTableFieldKey::ROW_KEY => StateBotAgentStatus::botId,
                BrowserTableFieldKey::FIELDS => [
                    StateBotAgentStatus::botId,
                    StateBotAgentStatus::status,
                    StateBotAgentStatus::updatedAt,
                ],
            ],
        ],
    ];

    /**
     * Declares how many rows the first window of the bots table carries.
     *
     * @return int Rows the first window carries
     */
    public function windowSize(): int
    {
        return 10;
    }

    /**
     * Declares the order the first window of the bots table runs in.
     *
     * @return ?TableSortOrderDTO First window ordered by name ascending
     */
    public function defaultSort(): ?TableSortOrderDTO
    {
        return TableSortOrderDTO::of(new TableSortDTO(BotTableRow::name));
    }

    /**
     * Builds a bot row mutation from a bot or bot-runtime source change.
     *
     * @param SourceChange $change Bot source change to project into the bots table
     * @return ?TableRowMutationDTO Bot row mutation, or null when the change does not affect this table
     * @throws HilosException When the persisted bot row cannot be read
     * @throws DatabaseException When database access fails
     * @throws InvalidArgumentException When an argument is invalid
     * @throws LogicException When an internal invariant is violated
     */
    public function buildMutationForSourceEvent(SourceChange $change): ?TableRowMutationDTO
    {
        return match ($change->sourceKey) {
            ChatDbContext::bots => $this->mutationForDbBot($change),
            ChatRtContext::botAgentStatuses => $this->mutationForBotAgentStatus($change),
            default => null,
        };
    }

    /**
     * Serializes one bot row into its internal browser-row envelope.
     *
     * The runtime agent status rides the inline `botAgentStatuses` slot and the
     * bot profile fields the entity-bearing `bots` slot — the same shape the
     * declarative fan-out delivers, so a windowed or delta row resolves through
     * the frontend identically (and an edit fans out through the bot entity).
     *
     * @param AbstractTableRow $row Bot row from this table's window or mutation
     * @return array{rowKey: int|string, sources: array<string, mixed>} Internal browser-row envelope
     * @throws HilosException When a full bot row could not confirm its persisted count
     * @throws TableRowKeyMissingException When the row is a placeholder and carries no key
     */
    public function browserRow(AbstractTableRow $row): array
    {
        $fields = $row instanceof BotTableRow ? $row->browserFields() : $row->toArray();
        $status = $fields[BotTableRow::status] ?? null;
        unset($fields[BotTableRow::status]);

        return [
            BrowserPageSignalData::rowKey => $row->requireRowKey(),
            BrowserPageSignalData::sources => [
                ChatDbContext::bots => $fields,
                ChatRtContext::botAgentStatuses => [
                    StateBotAgentStatus::status => $status,
                ],
            ],
        ];
    }

    /**
     * Declares where each field of a bot row comes from, for a viewer of the admin view mode (HIL-1250).
     *
     * A bot is written by the installation, not by a person, and is the same for everyone: each column
     * of the bot entity is non-personal by its entity verdict (_piiNotPersonal). The agent status is
     * merged from runtime state and declared non-personal.
     *
     * @return array<string, WireField> Bot row field to where it comes from
     */
    public function wireFields(): array
    {
        return [
            BotTableRow::id => WireField::column(ChatDbContext::bots, ObjectBot::id),
            BotTableRow::name => WireField::column(ChatDbContext::bots, ObjectBot::name),
            BotTableRow::description => WireField::column(ChatDbContext::bots, ObjectBot::description),
            BotTableRow::style => WireField::column(ChatDbContext::bots, ObjectBot::style),
            BotTableRow::topics => WireField::column(ChatDbContext::bots, ObjectBot::topics),
            BotTableRow::personality => WireField::column(ChatDbContext::bots, ObjectBot::personality),
            BotTableRow::active => WireField::column(ChatDbContext::bots, ObjectBot::active),
            BotTableRow::reactionDelayMin => WireField::column(ChatDbContext::bots, ObjectBot::reactionDelayMin),
            BotTableRow::reactionDelayMax => WireField::column(ChatDbContext::bots, ObjectBot::reactionDelayMax),
            BotTableRow::reactionChance => WireField::column(ChatDbContext::bots, ObjectBot::reactionChance),
            BotTableRow::topicMatchRequired => WireField::column(ChatDbContext::bots, ObjectBot::topicMatchRequired),
            BotTableRow::cooldownAfterMessage => WireField::column(ChatDbContext::bots, ObjectBot::cooldownAfterMessage),
            BotTableRow::priority => WireField::column(ChatDbContext::bots, ObjectBot::priority),
            BotTableRow::messageCount => WireField::column(ChatDbContext::bots, ObjectBot::messageCount),
            BotTableRow::status => WireField::notPersonal(),
        ];
    }

    /**
     * Builds a row mutation for a persisted bot create, update, or delete.
     *
     * @param SourceChange $change DB bot source change
     * @return ?TableRowMutationDTO Mutation when the bot can be projected
     * @throws HilosException When the persisted bot row cannot be read
     */
    private function mutationForDbBot(SourceChange $change): ?TableRowMutationDTO
    {
        $botId = (int) $change->sourceId;
        if ($botId <= 0) {
            return null;
        }

        if ($change->mutationType === TableMutationType::Delete) {
            return $this->mutation(TableMutationType::Delete, $botId);
        }

        $count = null;
        if ($change->mutationType === TableMutationType::Create) {
            $count = $change->row[ChatBrowserContext::BOT_CREATE_MESSAGE_COUNT] ?? null;
            if ($count === null) {
                return null;
            }
        } elseif ($change->mutationType === TableMutationType::Update) {
            $count = $change->row[EntityBot::message_count] ?? null;
        }

        $dbBot = Hilos::$db->bots[$botId] ?? null;
        if ($dbBot === null) {
            return null;
        }
        $row = $this->rowFromBot($dbBot);
        if ($count instanceof Throwable) {
            $row->refuseBrowserBody($count);
        } else {
            $row->messageCount = $count;
        }

        return $this->mutation($change->mutationType, $botId, $row);
    }

    /**
     * Bot agent status changes keep the DB row visible and refresh the runtime fragment.
     *
     * @param SourceChange $change Runtime bot status source change
     * @return ?TableRowMutationDTO Bot row update, or null when no bot can be resolved
     * @throws HilosException When the persisted bot row cannot be read
     */
    private function mutationForBotAgentStatus(SourceChange $change): ?TableRowMutationDTO
    {
        $botId = (int) ($change->row[StateBotAgentStatus::botId] ?? $change->sourceId);
        if ($botId <= 0) {
            return null;
        }

        $dbBot = Hilos::$db->bots[$botId] ?? null;
        if ($dbBot === null) {
            return null;
        }

        return $this->mutation(
            TableMutationType::Update,
            $botId,
            $this->rowFromBot($dbBot),
        );
    }

    /**
     * Loads one window of bot rows, filtered in memory.
     *
     * Bots carry a runtime agent status (presence) that is not a DB column, so
     * the window — search, sort (including by presence), and paging — is applied
     * in memory over the runtime-enriched rows rather than pushed to the database.
     *
     * @param TableQueryDTO $query Window query parameters
     * @return TableSnapshotDTO Bot table window
     * @throws DatabaseException When bot query execution fails
     * @throws TableSearchNotSupportedException When a term arrives and this table declares no searchable fields
     * @throws TableSearchFieldUnknownException When a declared field is carried by no row of the set
     * @throws InvalidArgumentException When the primary-key order is invalid
     * @throws ObjectCollectionNullException When the backing bot collection is unavailable
     */
    protected function query(TableQueryDTO $query): TableSnapshotDTO
    {
        $rows = [];
        foreach (Hilos::$db->bots->storedProfiles() as $bot) {
            $rows[] = $this->rowFromBot($bot, $bot->messageCount)->toArray();
        }

        return $this->filterInMemory(rows: $rows, query: $query);
    }

    /**
     * Reads the current profile for a dialog following a bot outside its window.
     *
     * @param string|int $rowKey Bot key held by the dialog
     * @return ?BotTableRow Profile and runtime status when the bot still exists
     * @throws HilosException When the bot cannot be read
     */
    public function findRow(string|int $rowKey): ?BotTableRow
    {
        $bot = Hilos::$db->bots[$rowKey] ?? null;
        return $bot === null ? null : $this->rowFromBot($bot);
    }

    /**
     * @param DbBot $bot Bot profile and runtime status
     * @param ?int $messageCount Confirmed count when this reader has one
     * @return BotTableRow Bots table row payload
     */
    public function rowFromBot(DbBot $bot, ?int $messageCount = null): BotTableRow
    {
        return new BotTableRow(
            id: (int) $bot->id,
            name: $bot->name,
            description: $bot->description,
            style: $bot->style,
            topics: $bot->topics,
            personality: $bot->personality,
            active: $bot->active,
            reactionDelayMin: $bot->reactionDelayMin,
            reactionDelayMax: $bot->reactionDelayMax,
            reactionChance: $bot->reactionChance,
            topicMatchRequired: $bot->topicMatchRequired,
            cooldownAfterMessage: $bot->cooldownAfterMessage,
            priority: $bot->priority,
            messageCount: $messageCount,
            status: $bot->agentStatus?->status,
        );
    }

    /**
     * @param AbstractTableRow $row Bot in the window
     * @param TableQueryDTO $query Requested window
     * @return ?TableAnchorDTO Anchor in the served order, or null for source order
     */
    public function anchorForRow(AbstractTableRow $row, TableQueryDTO $query): ?TableAnchorDTO
    {
        return parent::anchorForRow($row, new TableQueryDTO(sort: $this->windowSort($query->sort, $query->shownFields)));
    }

    /**
     * @param AbstractTableRow $row Bot being placed
     * @param TableAnchorDTO $anchor Window boundary
     * @param TableQueryDTO $query Requested window
     * @return ?int Comparison in the served order, or null for source order
     */
    public function placeRowAgainst(AbstractTableRow $row, TableAnchorDTO $anchor, TableQueryDTO $query): ?int
    {
        return parent::placeRowAgainst($row, $anchor, new TableQueryDTO(sort: $this->windowSort($query->sort, $query->shownFields)));
    }

    /**
     * @param ?TableSortOrderDTO $order Order requested by the subscriber
     * @param ?list<string> $shownFields Fields visible in the window
     * @return ?TableSortOrderDTO Order used for the bots window and its subsequent updates
     */
    public function windowSort(?TableSortOrderDTO $order, ?array $shownFields): ?TableSortOrderDTO
    {
        $fields = $this->sortableFields();
        $order = TableSortWhitelist::holdComposite($order, $this->sortOrders(), $fields, self::class);
        $order = TableSortWhitelist::resolve($order, $fields, self::class);
        return $shownFields === null ? $order : $order?->within($shownFields);
    }

    /** @return array<string, string> Fields the bots window can sort in memory */
    protected function sortableFields(): array
    {
        return [
            BotTableRow::name => BotTableRow::name,
            BotTableRow::status => BotTableRow::status,
            BotTableRow::active => BotTableRow::active,
        ];
    }

    /**
     * Declares what a bot row is searched by: everything about it written in words.
     *
     * @return array<string, string> Searched fields mapped to themselves, these rows being searched in memory
     */
    protected function searchableFields(): array
    {
        return [
            BotTableRow::name => BotTableRow::name,
            BotTableRow::description => BotTableRow::description,
            BotTableRow::style => BotTableRow::style,
            BotTableRow::topics => BotTableRow::topics,
            BotTableRow::personality => BotTableRow::personality,
            BotTableRow::status => BotTableRow::status,
        ];
    }

    /**
     * Configures the row shape and actions used by the bots table.
     */
    protected function init(): void
    {
        $this->setRowClass(BotTableRow::class);
        $this->setActionsClass(BotsTableActions::class);
        $this->setItemActionsClass(BotItemActions::class);
    }
}
