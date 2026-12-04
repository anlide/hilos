<?php

declare(strict_types=1);

namespace Demo\Chat\Database\Object\Collection;

use Demo\Chat\Database\Entity\Collection\Bots as EntityBots;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Database\Entity\Item\Bot as EntityBot;
use Demo\Chat\Database\Object\Item\Bot as ObjectBot;
use Generator;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\ChangeLog\CustomTriggerRowAddress;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Objects;
use Hilos\Database\SqlSortDirection;

/**
 * Bots - Object collection for bots.
 *
 * @extends Objects<ObjectBot>
 * @method ObjectBot|null current()
 * @method ObjectBot|null first()
 * @method ObjectBot|null last()
 * @method ObjectBot|null get(int|string $key)
 * @method ObjectBot|null offsetGet(mixed $offset)
 */
final class Bots extends Objects
{
    public const string OBJECT_CLASS = ObjectBot::class;
    public const string ENTITY_COLLECTION_CLASS = EntityBots::class;
    public const string COLLECTION_KEY = ChatDbContext::bots;

    /**
     * The whole-table mount and reads by column index bots by their integer ID, used by Object and DB sync.
     *
     * @return CustomTriggerRowAddress Confirms the decimal address of a single integer key
     */
    protected function declareCustomTriggerRowAddress(): CustomTriggerRowAddress
    {
        return new CustomTriggerRowAddress(
            self::class,
            self::LAZY_STRATEGY_NONE,
            static fn(array $key, string $address): ?string => count($key) === 1 && is_int($key[0]) ? $address : null,
        );
    }

    /**
     * @return Generator<int, ObjectBot> Stored profiles in primary-key order for the bots window
     * @throws DatabaseException When the persisted profiles cannot be read
     * @throws InvalidArgumentException When the primary-key order is invalid
     */
    public function storedProfiles(): Generator
    {
        $entities = static::entityClass()::get( // fresh-sql: the message trigger advances counts behind the held bot profiles.
            orderBy: [EntityBot::id => SqlSortDirection::ASC],
        );
        foreach ($entities as $id => $entity) {
            yield $id => ObjectBot::fromEntity($entity);
        }
    }

    /**
     * @param list<int> $botIds New bots in one create batch
     * @return array<int, int> Persisted message counts keyed by bot id
     * @throws DatabaseException When the persisted rows cannot be read
     * @throws InvalidArgumentException When the entity column is invalid
     * @throws LogicException When the entity collection class is not configured
     */
    public function storedMessageCounts(array $botIds): array
    {
        $counts = [];
        // The message trigger advances the stored count while the bot's cached object keeps its previous value.
        foreach ($this->readStoredByColumn(EntityBot::id, ...$botIds) as $id => $bot) {
            $counts[$id] = $bot->message_count;
        }
        return $counts;
    }
}
