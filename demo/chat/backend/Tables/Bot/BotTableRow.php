<?php

declare(strict_types=1);

namespace Demo\Chat\Tables\Bot;

use Demo\Chat\Database\Object\Item\Bot as ObjectBot;
use Demo\Chat\Runtime\State\Item\BotAgentStatus as StateBotAgentStatus;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Database\DatabaseException;
use Hilos\HilosException;
use Throwable;

/**
 * Backend row payload for the bots table.
 */
final class BotTableRow extends AbstractTableRow
{
    public const string id = ObjectBot::id;
    public const string name = ObjectBot::name;
    public const string description = ObjectBot::description;
    public const string style = ObjectBot::style;
    public const string topics = ObjectBot::topics;
    public const string personality = ObjectBot::personality;
    public const string active = ObjectBot::active;
    public const string reactionDelayMin = ObjectBot::reactionDelayMin;
    public const string reactionDelayMax = ObjectBot::reactionDelayMax;
    public const string reactionChance = ObjectBot::reactionChance;
    public const string topicMatchRequired = ObjectBot::topicMatchRequired;
    public const string cooldownAfterMessage = ObjectBot::cooldownAfterMessage;
    public const string priority = ObjectBot::priority;
    public const string messageCount = ObjectBot::messageCount;
    /** Runtime agent lifecycle status (joined/left), merged from RT — not a DB column. */
    public const string status = StateBotAgentStatus::status;

    /** A placement can use the profile even when the browser body could not be confirmed. */
    private ?HilosException $messageCountFailure = null;

    public function __construct(
        public int $id,
        public string $name,
        public ?string $description,
        public ?string $style,
        public ?string $topics,
        public ?string $personality,
        public bool $active,
        public int $reactionDelayMin,
        public int $reactionDelayMax,
        public int $reactionChance,
        public bool $topicMatchRequired,
        public int $cooldownAfterMessage,
        public int $priority,
        public ?int $messageCount = null,
        public ?string $status = null,
    ) {
    }

    /**
     * Returns the stable row key used by the bots table.
     */
    public function getRowKey(): int
    {
        return $this->id;
    }

    /**
     * @return string Payload key the row key travels under
     */
    public static function keyField(): string
    {
        return self::id;
    }

    /**
     * @param Throwable $failure Reason a full row could not confirm its count
     */
    public function refuseBrowserBody(Throwable $failure): void
    {
        $this->messageCountFailure = $failure instanceof HilosException
            ? $failure
            : new DatabaseException($failure->getMessage(), previous: $failure);
    }

    /**
     * @return array<string, mixed> Bot fields for a browser row
     * @throws HilosException When the required message count could not be confirmed
     */
    public function browserFields(): array
    {
        if ($this->messageCountFailure !== null) {
            throw $this->messageCountFailure;
        }

        return $this->toArray();
    }

    /**
     * Serializes the row to the bots table payload shape.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            self::id => $this->id,
            self::name => $this->name,
            self::description => $this->description,
            self::style => $this->style,
            self::topics => $this->topics,
            self::personality => $this->personality,
            self::active => $this->active,
            self::reactionDelayMin => $this->reactionDelayMin,
            self::reactionDelayMax => $this->reactionDelayMax,
            self::reactionChance => $this->reactionChance,
            self::topicMatchRequired => $this->topicMatchRequired,
            self::cooldownAfterMessage => $this->cooldownAfterMessage,
            self::priority => $this->priority,
            ...($this->messageCount === null ? [] : [self::messageCount => $this->messageCount]),
            self::status => $this->status,
        ];
    }

    /**
     * Builds a bot table row from raw table payload.
     *
     * @param array<string, mixed> $data Raw row payload
     * @return static Restored row
     * @throws InvalidFormatException When the payload is missing a field the row is rendered by
     */
    public static function fromArray(array $data): static
    {
        return new static(
            id: self::requireInt($data, self::id),
            name: self::requireString($data, self::name),
            description: self::optionalString($data, self::description),
            style: self::optionalString($data, self::style),
            topics: self::optionalString($data, self::topics),
            personality: self::optionalString($data, self::personality),
            active: self::requireBool($data, self::active),
            reactionDelayMin: self::requireInt($data, self::reactionDelayMin),
            reactionDelayMax: self::requireInt($data, self::reactionDelayMax),
            reactionChance: self::requireInt($data, self::reactionChance),
            topicMatchRequired: self::requireBool($data, self::topicMatchRequired),
            cooldownAfterMessage: self::requireInt($data, self::cooldownAfterMessage),
            priority: self::requireInt($data, self::priority),
            messageCount: array_key_exists(self::messageCount, $data) ? self::requireInt($data, self::messageCount) : null,
            status: self::optionalString($data, self::status),
        );
    }
}
