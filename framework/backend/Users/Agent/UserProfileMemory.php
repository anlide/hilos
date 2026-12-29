<?php

declare(strict_types=1);

namespace Hilos\Users\Agent;

use Closure;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\Identity as EntityIdentity;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Database\Exception\View\CollectionNotManualException;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\Object\Item\AccountDeletion as ObjectAccountDeletion;
use Hilos\Database\Object\Item\Identity as ObjectIdentity;
use Hilos\Database\Object\Item\NotificationPreference as ObjectNotificationPreference;
use Hilos\Database\Object\Item\PasskeyCredential as ObjectPasskeyCredential;
use Hilos\Database\Object\Item\PushSubscription as ObjectPushSubscription;
use Hilos\Database\Object\Item\SecondFactorReset as ObjectSecondFactorReset;
use Hilos\Database\Object\Objects;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Database\View\Item\AccountDeletion;
use Hilos\Database\View\Item\DbItem;
use Hilos\Database\View\Item\Identity;
use Hilos\Database\View\Item\LegalAcceptance;
use Hilos\Database\View\Item\NotificationPreference;
use Hilos\Database\View\Item\PasskeyCredential;
use Hilos\Database\View\Item\PushSubscription;
use Hilos\Database\View\Item\SecondFactor;
use Hilos\Database\View\Item\SecondFactorBackupCode;
use Hilos\Database\View\Item\SecondFactorReset;
use Hilos\Database\View\Item\SecondFactorSetting;
use Hilos\Database\View\Item\User;
use Hilos\Hilos;

/**
 * Profile reads retained by one person's agent instance.
 *
 * A set is read whole on its first request and answered from memory until a fact changes who is in
 * it: {@see self::noteChange()} marks it unread, and the next request reads it again. An edit that
 * keeps the owner marks nothing, because the retained rows stand on the ORM's own objects, which
 * the edit changes in place. A collection that dropped or replaced its rows as a whole
 * ({@see Objects::holdingEpoch()}) leaves the retained ones detached, so every answer compares its
 * count first. The person's row can also be detached with no count moved, when that one row is
 * deleted, which is also how a rollback takes back a row its transaction was the first to read:
 * such a deletion marks the row unread, and so does a clear of the people.
 *
 * The memory also remembers that its person passed the admission of the agent, until a fact or
 * such a reset puts the answer in doubt. It never asks the admission itself: the agent does.
 */
final class UserProfileMemory
{
    /**
     * Column naming the person in every collection the profile follows. The people collection is
     * the exception: its row is the person, named by the row id.
     */
    public const string PERSON_COLUMN = EntityIdentity::user_id;

    /**
     * Names a fact gives the person under: the column, and the Object field in a row its collection
     * announces from memory, as it does for a creation, a deletion and what a rollback puts back.
     */
    private const array PERSON_FIELDS = [self::PERSON_COLUMN, ObjectIdentity::userId];

    /** @var ?int Holding count of the people collection, taken before the person's row was read; null when the row is unread */
    private ?int $usersEpoch;

    /** @var array<string, int> Holding count of each read set's collection, taken before the read; a set absent here is unread */
    private array $readEpochs = [];

    /** @var array<string, array<int|string, true>> Row ids of each read set, by collection key */
    private array $readIds = [];

    /** @var array<string, list<DbItem>> Complete rows of each read set, by collection key */
    private array $readRows = [];

    /** @var ?array<string, int> Counts of {@see self::admissionEpochs()} the admission was passed under, or null when it is to be asked */
    private ?array $admittedEpochs = null;

    /**
     * @param int $userId Validated positive person id from the agent's address
     * @param User $user Required row loaded by that id
     * @param int $usersEpoch Holding count of the people collection, taken before that row was read
     */
    public function __construct(public readonly int $userId, private User $user, int $usersEpoch)
    {
        $this->usersEpoch = $usersEpoch;
    }

    /**
     * Counts of the collections the admission reads, taken before it is asked: a reset during the
     * asking then costs one more asking and never leaves a stale pass.
     *
     * @return array<string, int> Holding count by collection key
     */
    public static function admissionEpochs(): array
    {
        return [
            HilosDbContext::users => Hilos::$db->users->holdingEpoch(),
            HilosDbContext::userMerges => Hilos::$db->userMerges->holdingEpoch(),
            HilosDbContext::accountDeletions => Hilos::$db->accountDeletions->holdingEpoch(),
        ];
    }

    /**
     * @param array<string, mixed> $row Column values of a fact about one row
     * @param array<string, mixed> $previous Previous values of the columns the fact changed
     * @return list<int> People the fact names as the row's owner, new and previous; empty when it names nobody
     */
    public static function peopleNamed(array $row, array $previous): array
    {
        $people = [];
        foreach ([$row, $previous] as $values) {
            $field = self::personField($values);
            if ($field !== null && $values[$field] !== null) {
                $people[] = (int)$values[$field];
            }
        }

        return array_values(array_unique($people));
    }

    /**
     * Takes one fact about a row into account, whoever delivered it.
     *
     * Only marks: a mirror calls this inside the writer's open transaction, so nothing is read here
     * and nothing is refused. The rule goes by what the retained set holds, which makes a fact heard
     * twice, or one about somebody else's row, harmless.
     *
     * @param string $collectionKey Collection the row belongs to
     * @param string $id Row id, empty for a cleared collection
     * @param TableMutationType $type What happened to the row
     * @param array<string, mixed> $row Column values: the full row of a create, the changed columns of an
     *     update, the last known row of a delete when available
     * @param array<string, mixed> $previous Previous values of the columns an update changed
     */
    public function noteChange(string $collectionKey, string $id, TableMutationType $type, array $row, array $previous): void
    {
        if ($this->questionsAdmission($collectionKey, $id, $type, $row, $previous)) {
            $this->admittedEpochs = null;
            // Of the people, only a deletion of this person's row and a clear question it: the retained row may be detached.
            if ($collectionKey === HilosDbContext::users) {
                $this->usersEpoch = null;
            }
        }
        if (isset($this->readEpochs[$collectionKey]) && $this->changesMembership($collectionKey, $id, $type, $row)) {
            unset($this->readEpochs[$collectionKey], $this->readIds[$collectionKey], $this->readRows[$collectionKey]);
        }
    }

    /**
     * @param array<string, int> $epochs Counts of {@see self::admissionEpochs()} taken before the admission was asked
     */
    public function admit(array $epochs): void
    {
        $this->admittedEpochs = $epochs;
    }

    /** @return bool Whether the remembered admission still stands */
    public function isAdmitted(): bool
    {
        return $this->admittedEpochs !== null && $this->admittedEpochs === self::admissionEpochs();
    }

    /**
     * @return User The retained person row, looked up again when it is unread or the people collection was reset
     * @throws ItemNotFoundException When the row is looked up again and the person has none any more
     * @throws LogicException When the people collection's class links are missing
     * @throws InvalidArgumentException When a loaded object has the wrong type
     * @throws DatabaseException When the person's row cannot be loaded
     */
    public function user(): User
    {
        $epoch = Hilos::$db->users->holdingEpoch();
        if ($this->usersEpoch !== $epoch) {
            $this->user = Hilos::$db->users[$this->userId];
            $this->usersEpoch = $epoch;
        }

        return $this->user;
    }

    /**
     * @return list<Identity> The person's complete set of sign-in methods, retained after a successful read
     * @throws InvalidFormatException When a returned row belongs to a different person or has no owner
     * @throws LogicException When the collection's class links are missing
     * @throws InvalidArgumentException When the column or loaded object type is invalid
     * @throws DatabaseException When the lookup query fails
     * @throws ObjectGetIdStringNotImplementedException When a matched object cannot supply its key
     * @throws CollectionNotManualException When the selection refuses to add a matched row
     */
    public function identities(): array
    {
        return $this->ownSet(
            HilosDbContext::identities,
            Hilos::$db->identities,
            fn (): iterable => Hilos::$db->identities->whereColumnIs(ObjectIdentity::userId, $this->userId),
        );
    }

    /**
     * @return list<PasskeyCredential> The person's complete set of passkey credentials, retained after a successful read
     * @throws InvalidFormatException When a returned credential belongs to a different person
     * @throws LogicException When the collection's class links are missing
     * @throws InvalidArgumentException When the column or loaded object type is invalid
     * @throws DatabaseException When the lookup query fails
     * @throws ObjectGetIdStringNotImplementedException When a matched object cannot supply its key
     * @throws CollectionNotManualException When the selection refuses to add a matched row
     */
    public function passkeyCredentials(): array
    {
        return $this->ownSet(
            HilosDbContext::passkeyCredentials,
            Hilos::$db->passkeyCredentials,
            fn (): iterable => Hilos::$db->passkeyCredentials->whereColumnIs(ObjectPasskeyCredential::userId, $this->userId),
        );
    }

    /**
     * @return list<SecondFactor> The person's complete authenticator list in enrolment order
     * @throws InvalidFormatException When a returned authenticator belongs to a different person
     * @throws ObjectGetIdStringNotImplementedException When a returned row has no id
     * @throws DatabaseException When the lookup query fails
     * @throws InvalidArgumentException When the query order or loaded object type is invalid
     * @throws LogicException When the collection's class links are missing
     */
    public function secondFactors(): array
    {
        return $this->ownSet(
            HilosDbContext::secondFactors,
            Hilos::$db->secondFactors,
            fn (): iterable => Hilos::$db->secondFactors->listByUser($this->userId),
        );
    }

    /**
     * @return list<SecondFactorBackupCode> The person's complete backup code rows in issue order
     * @throws InvalidFormatException When a returned backup code row belongs to a different person
     * @throws ObjectGetIdStringNotImplementedException When a returned row has no id
     * @throws DatabaseException When the lookup query fails
     * @throws InvalidArgumentException When the query order or loaded object type is invalid
     * @throws LogicException When the collection's class links are missing
     */
    public function secondFactorBackupCodes(): array
    {
        return $this->ownSet(
            HilosDbContext::secondFactorBackupCodes,
            Hilos::$db->secondFactorBackupCodes,
            fn (): iterable => Hilos::$db->secondFactorBackupCodes->listByUser($this->userId),
        );
    }

    /**
     * @return ?SecondFactorSetting The person's settings row, or null when absent
     * @throws InvalidFormatException When the returned settings row belongs to a different person
     * @throws ObjectGetIdStringNotImplementedException When a returned row has no id
     * @throws ItemNotFoundException When a row found by the existence check cannot be retrieved
     * @throws DatabaseException When the lookup query fails
     * @throws InvalidArgumentException When the loaded object type is invalid
     * @throws LogicException When the collection's class links are missing
     */
    public function secondFactorSettings(): ?SecondFactorSetting
    {
        return $this->ownSet(
            HilosDbContext::secondFactorSettings,
            Hilos::$db->secondFactorSettings,
            function (): array {
                $settings = Hilos::$db->secondFactorSettings[$this->userId] ?? null;

                return $settings === null ? [] : [$settings];
            },
        )[0] ?? null;
    }

    /**
     * @return list<SecondFactorReset> All of the person's reset requests, including closed ones
     * @throws InvalidFormatException When a returned reset request belongs to a different person
     * @throws LogicException When the collection's class links are missing
     * @throws InvalidArgumentException When the column or loaded object type is invalid
     * @throws DatabaseException When the lookup query fails
     * @throws ObjectGetIdStringNotImplementedException When a matched object cannot supply its key
     * @throws CollectionNotManualException When the selection refuses to add a matched row
     */
    public function secondFactorResets(): array
    {
        return $this->ownSet(
            HilosDbContext::secondFactorResets,
            Hilos::$db->secondFactorResets,
            fn (): iterable => Hilos::$db->secondFactorResets->whereColumnIs(ObjectSecondFactorReset::userId, $this->userId),
        );
    }

    /**
     * @return list<AccountDeletion> All of the person's deletion requests, including closed ones
     * @throws InvalidFormatException When a returned deletion request belongs to a different person
     * @throws LogicException When the collection's class links are missing
     * @throws InvalidArgumentException When the column or loaded object type is invalid
     * @throws DatabaseException When the lookup query fails
     * @throws ObjectGetIdStringNotImplementedException When a matched object cannot supply its key
     * @throws CollectionNotManualException When the selection refuses to add a matched row
     */
    public function accountDeletions(): array
    {
        return $this->ownSet(
            HilosDbContext::accountDeletions,
            Hilos::$db->accountDeletions,
            fn (): iterable => Hilos::$db->accountDeletions->whereColumnIs(ObjectAccountDeletion::userId, $this->userId),
        );
    }

    /**
     * @return list<NotificationPreference> All stored notification preferences for the person
     * @throws InvalidFormatException When a returned preference belongs to a different person
     * @throws LogicException When the collection's class links are missing
     * @throws InvalidArgumentException When the column or loaded object type is invalid
     * @throws DatabaseException When the lookup query fails
     * @throws ObjectGetIdStringNotImplementedException When a matched object cannot supply its key
     * @throws CollectionNotManualException When the selection refuses to add a matched row
     */
    public function notificationPreferences(): array
    {
        return $this->ownSet(
            HilosDbContext::notificationPreferences,
            Hilos::$db->notificationPreferences,
            fn (): iterable => Hilos::$db->notificationPreferences->whereColumnIs(ObjectNotificationPreference::userId, $this->userId),
        );
    }

    /**
     * @return list<PushSubscription> All of the person's push subscriptions, including expired devices
     * @throws InvalidFormatException When a returned subscription belongs to a different person
     * @throws LogicException When the collection's class links are missing
     * @throws InvalidArgumentException When the column or loaded object type is invalid
     * @throws DatabaseException When the lookup query fails
     * @throws ObjectGetIdStringNotImplementedException When a matched object cannot supply its key
     * @throws CollectionNotManualException When the selection refuses to add a matched row
     */
    public function pushSubscriptions(): array
    {
        return $this->ownSet(
            HilosDbContext::pushSubscriptions,
            Hilos::$db->pushSubscriptions,
            fn (): iterable => Hilos::$db->pushSubscriptions->whereColumnIs(ObjectPushSubscription::userId, $this->userId),
        );
    }

    /**
     * @return list<LegalAcceptance> All of the person's legal acceptances ordered by acceptance time, then id
     * @throws InvalidFormatException When a returned acceptance belongs to a different person
     * @throws DatabaseException When the lookup query fails
     * @throws InvalidArgumentException When the query or loaded object type is invalid
     * @throws ObjectGetIdStringNotImplementedException When a matched object cannot supply its key
     * @throws LogicException When the collection's class links are missing
     * @throws CollectionNotManualException When the selection refuses to add a matched row
     */
    public function legalAcceptances(): array
    {
        return $this->ownSet(
            HilosDbContext::legalAcceptances,
            Hilos::$db->legalAcceptances,
            fn (): iterable => Hilos::$db->legalAcceptances->ofUser($this->userId),
        );
    }

    /**
     * Answers one set of the person, reading it whole when it is unread.
     *
     * The holding count is taken before the read, and a set is retained only after every row of it
     * proved to be the person's: a failed read or a foreign row leaves the set unread. An empty set
     * is retained like any other. A failure of the read keeps its type.
     *
     * @template TRow of DbItem
     * @param string $collectionKey Set asked for
     * @param DbCollection<TRow, Objects> $collection Collection the set is read from
     * @param Closure(): iterable<TRow> $read Reads the person's rows from that collection
     * @return list<TRow> Complete set, from memory when it is read
     * @throws InvalidFormatException When a returned row belongs to a different person or has no owner
     * @throws ObjectGetIdStringNotImplementedException When a returned row has no id
     */
    private function ownSet(string $collectionKey, DbCollection $collection, Closure $read): array
    {
        if ($this->isRead($collectionKey, $collection)) {
            return $this->readRows[$collectionKey];
        }

        $epoch = $collection->holdingEpoch();
        $rows = [];
        foreach ($read() as $row) {
            if ($row->userId !== $this->userId) {
                throw new InvalidFormatException('The selection of a profile set contains a row outside the profile owner.');
            }
            $rows[] = $row;
        }

        $this->markRead($collectionKey, $epoch, $rows);

        return $rows;
    }

    /**
     * @param string $collectionKey Set asked for
     * @param DbCollection<DbItem, Objects> $collection Collection the set is read from
     * @return bool Whether the set is read and the collection was not reset since
     */
    private function isRead(string $collectionKey, DbCollection $collection): bool
    {
        return isset($this->readEpochs[$collectionKey]) && $this->readEpochs[$collectionKey] === $collection->holdingEpoch();
    }

    /**
     * @param string $collectionKey Set just read
     * @param int $epoch Holding count of its collection, taken before the read
     * @param list<DbItem> $rows Complete set
     * @throws ObjectGetIdStringNotImplementedException When a row has no id
     */
    private function markRead(string $collectionKey, int $epoch, array $rows): void
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[$row->getIdString()] = true;
        }
        $this->readIds[$collectionKey] = $ids;
        $this->readRows[$collectionKey] = $rows;
        $this->readEpochs[$collectionKey] = $epoch;
    }

    /**
     * @param string $collectionKey Set the memory has read
     * @param string $id Row the fact is about
     * @param TableMutationType $type What happened to the row
     * @param array<string, mixed> $row Column values the fact carries
     * @return bool Whether the retained set no longer names the person's rows
     */
    private function changesMembership(string $collectionKey, string $id, TableMutationType $type, array $row): bool
    {
        $held = isset($this->readIds[$collectionKey][$id]);
        if ($type === TableMutationType::Create && $collectionKey === HilosDbContext::secondFactorSettings) {
            // Keyed by its person, the settings row says by its id whose it is.
            return $id === (string)$this->userId && !$held;
        }
        $ownerField = self::personField($row);
        $own = $ownerField !== null && (int)$row[$ownerField] === $this->userId;

        return match ($type) {
            TableMutationType::Create => $ownerField === null || ($own && !$held),
            TableMutationType::Update => $ownerField !== null && $own !== $held,
            TableMutationType::Delete => $held,
            TableMutationType::Clear => true,
        };
    }

    /**
     * @param string $collectionKey Collection the row belongs to
     * @param string $id Row the fact is about
     * @param TableMutationType $type What happened to the row
     * @param array<string, mixed> $row Column values the fact carries
     * @param array<string, mixed> $previous Previous values the fact carries
     * @return bool Whether the admission may now answer differently for this person
     */
    private function questionsAdmission(string $collectionKey, string $id, TableMutationType $type, array $row, array $previous): bool
    {
        switch ($collectionKey) {
            case HilosDbContext::users:
                return $type === TableMutationType::Clear
                    || ($type === TableMutationType::Delete && $id === (string)$this->userId);
            case HilosDbContext::userMerges:
            case HilosDbContext::accountDeletions:
                $people = self::peopleNamed($row, $previous);

                return $people === [] || in_array($this->userId, $people, true);
            default:
                return false;
        }
    }

    /**
     * @param array<string, mixed> $values Values a fact carries
     * @return ?string Field they name the row's owner under, or null when they do not name one
     */
    private static function personField(array $values): ?string
    {
        return array_find(self::PERSON_FIELDS, static fn (string $field): bool => array_key_exists($field, $values));
    }
}
