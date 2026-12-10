<?php

declare(strict_types=1);

namespace Demo\Chat\Database\Object\Collection;

use Demo\Chat\Database\Entity\Collection\Bots as EntityBots;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Database\Object\Item\Bot as ObjectBot;
use Hilos\Database\ChangeLog\CustomTriggerRowAddress;
use Hilos\Database\Object\Objects;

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
}
