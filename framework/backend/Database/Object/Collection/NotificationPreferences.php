<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Hilos\Core\Exception\EmptyValueException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Collection\NotificationPreferences as EntityNotificationPreferences;
use Hilos\Database\Entity\Item\NotificationPreference as EntityNotificationPreference;
use Hilos\Database\Object\Item\NotificationPreference as ObjectNotificationPreference;
use Hilos\Database\Object\Objects;
use Hilos\Database\Schema\Schema;
use Hilos\Database\View\Item\NotificationPreference as ViewNotificationPreference;
use Hilos\Notification\Delivery\NotificationDispatcher;
use Hilos\Utils\Helpers\TimeHelper;

/**
 * NotificationPreferences object collection - the per-user channel-preference accessor (HIL-485).
 *
 * Persistence primitives of the sparse opt-out model: a row exists only for a
 * (user, channel) pair the recipient muted, so "no row" means the channel is
 * allowed. {@see setChannel()} is the write seam — enabling a channel deletes any
 * muted row (return to default), muting one upserts a row; {@see isAllowed()} is
 * the read the {@see NotificationDispatcher} consults
 * per channel at emit time; {@see mutedChannels()} feeds the profile section's
 * per-channel toggle state. {@see deleteForUser()} clears a user's rows inside
 * account erasure's transaction, before the person row guarded by RESTRICT.
 *
 * @extends Objects<ObjectNotificationPreference>
 * @method ObjectNotificationPreference|null current()
 * @method ObjectNotificationPreference|null first()
 * @method ObjectNotificationPreference|null last()
 * @method ObjectNotificationPreference|null get(int|string $key)
 * @method ObjectNotificationPreference|null offsetGet(mixed $offset)
 */
class NotificationPreferences extends Objects
{
    public const string OBJECT_CLASS = ObjectNotificationPreference::class;
    public const string ENTITY_COLLECTION_CLASS = EntityNotificationPreferences::class;
    public const string COLLECTION_KEY = HilosDbContext::notificationPreferences;

    /**
     * Applies a recipient's opt in/out for one channel (HIL-485).
     *
     * Sparse write: enabling deletes any muted row (returning the channel to the
     * "allowed" default) so `enabled = true` is never stored; muting upserts a
     * single muted row. Muting an already-muted channel — or enabling an already-
     * allowed one — is an idempotent no-op.
     *
     * @param int $userId Recipient user id
     * @param string $channel Channel name (from the delivery channel registry, HIL-196)
     * @param bool $enabled True to allow the channel (delete the row), false to mute it (upsert)
     * @throws EmptyValueException When the channel name is empty
     * @throws DatabaseException When the delete or insert query fails
     * @throws InvalidArgumentException When the entity query is given an invalid order direction
     * @throws SourceChangeSubscriberException Whatever a subscriber to the store announcement raises
     */
    public function setChannel(int $userId, string $channel, bool $enabled): void
    {
        if ($channel === '') {
            throw new EmptyValueException('Notification preference channel is required');
        }

        $existing = $this->find($userId, $channel);

        if ($enabled) {
            if ($existing !== null) {
                $existing->delete();
                if ($existing->id !== null) {
                    unset($this[$existing->id]);
                }
            }

            return;
        }

        if ($existing !== null) {
            return;
        }

        $now = TimeHelper::nowMs();
        $preference = static::OBJECT_CLASS::create();
        $preference->userId = $userId;
        $preference->channel = $channel;
        $preference->enabled = false;
        $preference->createdAt = $now;
        $preference->updatedAt = $now;
        $preference->sync();

        if ($preference->id !== null) {
            $this[$preference->id] = $preference;
        }
    }

    /**
     * Whether a recipient allows a channel (no muted row for the pair).
     *
     * @param int $userId Recipient user id
     * @param string $channel Channel name
     * @return bool True when the channel is not muted for the recipient
     * @throws DatabaseException When the lookup query fails
     * @throws InvalidArgumentException When the entity query is given an invalid order direction
     */
    public function isAllowed(int $userId, string $channel): bool
    {
        return self::channelAllowed($this->mutedChannels($userId), $channel);
    }

    /**
     * Lists the channels a recipient has muted.
     *
     * A project registers the preference collection unconditionally
     * ({@see HilosDbContext::configure()}) but may not have activated the
     * hilos_notification_preference table (no migration). The sparse model then
     * treats every channel as allowed, so the read degrades to an empty muted set
     * instead of hitting a missing table — keeping the profile subscription and the
     * emit-time dispatch inert until a project activates the table.
     *
     * @param int $userId Recipient user id
     * @return list<string> Muted channel names (empty when the recipient muted nothing, or the table is not activated)
     * @throws DatabaseException When the lookup query fails
     * @throws InvalidArgumentException When the entity query is given an invalid order direction
     */
    public function mutedChannels(int $userId): array
    {
        if (Schema::getTable(EntityNotificationPreference::_table) === null) {
            return [];
        }

        return self::mutedAmong(static::entityClass()::get([EntityNotificationPreference::user_id => $userId]));
    }

    /**
     * Removes every preference row of a recipient (account-deletion cleanup).
     *
     * The RESTRICT key requires the erasure to remove these rows before the person.
     *
     * @param int $userId Recipient user id
     * @throws DatabaseException When a delete query fails
     * @throws InvalidArgumentException When the entity query is given an invalid order direction
     * @throws SourceChangeSubscriberException Whatever a subscriber to the store announcement raises
     */
    public function deleteForUser(int $userId): void
    {
        $entities = static::entityClass()::get([EntityNotificationPreference::user_id => $userId]);
        foreach ($entities as $entity) {
            $id = $entity->id;
            $preference = $id !== null && isset($this->objects[$id])
                ? $this->objects[$id]
                : static::OBJECT_CLASS::fromEntity($entity);
            $preference->delete();
            if ($id !== null) {
                unset($this[$id]);
            }
        }
    }

    /**
     * Pure sparse-resolve decision: a channel is allowed unless it is in the muted set.
     *
     * The DB-free core of {@see isAllowed()} — no muted row means allowed, a muted
     * row cuts the channel.
     *
     * @param list<string> $mutedChannels The recipient's muted channels
     * @param string $channel Channel name to test
     * @return bool True when the channel is allowed (not muted)
     */
    public static function channelAllowed(array $mutedChannels, string $channel): bool
    {
        return !in_array($channel, $mutedChannels, true);
    }

    /**
     * Lists the muted channels among a recipient's preference rows, without a query.
     *
     * The one rule of {@see mutedChannels()} and of a reader that already holds the rows; whether
     * the table is activated stays the reader's own check.
     *
     * @param iterable<EntityNotificationPreference|ViewNotificationPreference> $preferences Preference rows of one recipient
     * @return list<string> Channel names of the rows that are not enabled, a row without a name skipped
     */
    public static function mutedAmong(iterable $preferences): array
    {
        $muted = [];
        foreach ($preferences as $preference) {
            if (!$preference->enabled && $preference->channel !== '') {
                $muted[] = $preference->channel;
            }
        }

        return $muted;
    }

    /**
     * Loads a recipient's muted row for one channel, if present.
     *
     * @param int $userId Recipient user id
     * @param string $channel Channel name
     * @return ?ObjectNotificationPreference The muted preference row, or null when the channel is allowed
     * @throws DatabaseException When the lookup query fails
     */
    private function find(int $userId, string $channel): ?ObjectNotificationPreference
    {
        $entity = static::entityClass()::get([
            EntityNotificationPreference::user_id => $userId,
            EntityNotificationPreference::channel => $channel,
        ])->first();

        if ($entity === null || $entity->id === null) {
            return null;
        }

        if (!isset($this->objects[$entity->id])) {
            $this->hydrate($entity->id, static::OBJECT_CLASS::fromEntity($entity));
        }

        return $this->objects[$entity->id];
    }
}
