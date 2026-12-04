<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database;

use Hilos\Auth\AccountOperation\AccountOperationKind;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Source\SourceMirrorSubscriberInterface;
use Hilos\Core\Source\Subscriber\OutboundRtSyncSubscriber;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\CustomTriggerRowsSignalData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Entity\Item\AccountOperation as EntityAccountOperation;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Object\Item\AccountOperation as ObjectAccountOperation;
use Hilos\Database\Object\Item\Object_;
use Hilos\Database\Object\Objects;
use Hilos\Database\View\Item\DbItem;
use Hilos\Hilos;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Unit tests for the announcement a row update makes on the source bus (HIL-761).
 *
 * Membership changes have been announced since HIL-603, and an update was left out for a good
 * reason: nobody in the process cared that a row's columns had changed. The log write level does
 * - it lives in a settings row and has to follow an administrator's edit without a restart - so
 * the update joins its neighbours here.
 *
 * Two things are pinned. The fact is announced once, carrying the diff and the collection key,
 * on both roads a row can change by: this process writing it, and this process applying somebody
 * else's write, which has to be marked as applied so nothing rebroadcasts it. And the two
 * subscribers that existed before this change stay uninterested in an update - the view cache
 * because the wrapper still points at the state the diff went into, the outgoing RT sync because
 * it is not a database subscriber at all.
 */
final class ObjectUpdateAnnouncementTest extends TestCase
{
    private const string AGENT = 'unit-object-update-announcement-host';

    protected function setUp(): void
    {
        parent::setUp();

        SourceChangeBus::reset();
        Hilos::$sr = new SignalRouter();
        TruthSourceRegistry::register(UpdateAnnouncementObjects::COLLECTION_KEY, TruthSourceKeys::all(), self::AGENT);
    }

    protected function tearDown(): void
    {
        TruthSourceRegistry::unregister(UpdateAnnouncementObjects::COLLECTION_KEY, self::AGENT);
        SourceChangeBus::reset();
        Hilos::$sr = null;

        parent::tearDown();
    }

    public function testALocalUpdateIsAnnouncedOnceWithTheDiffAndTheCollectionKey(): void
    {
        $seen = [];
        SourceChangeBus::subscribe(new UpdateAnnouncementRecorder($seen));

        $object = UpdateAnnouncementObject::persisted(7, 'before');
        $object->rename('after');
        $object->sync();

        $this->assertCount(1, $seen);
        $this->assertSame(UpdateAnnouncementObjects::COLLECTION_KEY, $seen[0][0]->sourceKey);
        $this->assertSame('7', $seen[0][0]->sourceId);
        $this->assertSame(TableMutationType::Update, $seen[0][0]->mutationType);
        $this->assertSame(['value' => 'after'], $seen[0][0]->row);
        $this->assertSame(['value' => 'before'], $seen[0][0]->previous);
        $this->assertSame(SourceChangeProvenance::LocalWrite, $seen[0][1]);

        $signal = Hilos::$sr?->getNextQueuedSignal();
        $this->assertNotNull($signal);
        $this->assertInstanceOf(DbSyncUpdatedSignalData::class, $signal->data);
        $this->assertSame(['value' => 'before'], $signal->data->previous);
    }

    public function testAcceptingAStoredRowAnnouncesTheDiffWithoutTheAmbientReceipt(): void
    {
        $seen = [];
        SourceChangeBus::subscribe(new UpdateAnnouncementRecorder($seen));
        $object = UpdateAnnouncementObject::persisted(7, 'before');
        $stored = UpdateAnnouncementEntity::fromRow(['id' => 7, 'value' => 'after']);
        $this->underReceipt(static function () use ($object, $stored): void {
            $object->acceptStoredRow($stored);
            $object->acceptStoredRow($stored);
        });

        self::assertSame('after', $object->currentValue());
        self::assertFalse($object->hasChanges());
        self::assertCount(1, $seen);
        self::assertSame(['value' => 'after'], $seen[0][0]->row);
        self::assertSame(['value' => 'before'], $seen[0][0]->previous);
        $data = Hilos::$sr->getNextQueuedSignal()?->data;
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $data);
        self::assertSame(['value' => 'after'], $data->row);
        self::assertSame(['value' => 'before'], $data->previous);
        self::assertNull($data->receiptId);
        self::assertNull($data->writerAgentId);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testRollingBackAStoredRowRestoresTheHeldObjectAndItsMirrors(): void
    {
        $seen = [];
        $mirrored = [];
        SourceChangeBus::subscribe(new UpdateAnnouncementRecorder($seen));
        SourceChangeBus::subscribe(new UpdateAnnouncementMirror($mirrored));
        $object = UpdateAnnouncementObject::persisted(7, 'before');
        $view = new class ($object) extends DbItem {
        };
        $stored = UpdateAnnouncementEntity::fromRow(['id' => 7, 'value' => 'after']);
        $index = DatabaseConnectionDefaults::PRIMARY_INDEX;

        Database::transactionStart($index);
        try {
            $object->acceptStoredRow($stored);
            self::assertSame('after', $object->currentValue());
            self::assertSame(['value' => 'after'], $view->toArray(withId: false));
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            Database::transactionRollback($index);
        }

        self::assertSame('before', $object->currentValue());
        self::assertSame(['value' => 'before'], $view->toArray(withId: false));
        self::assertFalse($object->hasChanges());
        self::assertSame([['value' => 'after'], ['value' => 'before']], $mirrored);
        self::assertSame([], $seen);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testAccountOperationRefreshKeepsItsQuietAndAttributedPaths(): void
    {
        $seen = [];
        SourceChangeBus::subscribe(new UpdateAnnouncementRecorder($seen));
        $row = [
            EntityAccountOperation::id => 7,
            EntityAccountOperation::kind => AccountOperationKind::Erasure->value,
            EntityAccountOperation::root_user_id => 8,
            EntityAccountOperation::circle_user_ids => '[8]',
            EntityAccountOperation::stage => EntityAccountOperation::INITIAL_STAGE,
            EntityAccountOperation::created_at => 1,
            EntityAccountOperation::updated_at => 1,
        ];
        $object = ObjectAccountOperation::fromEntity(EntityAccountOperation::fromRow($row));
        $quiet = EntityAccountOperation::fromRow([...$row, EntityAccountOperation::stage => 'ready']);
        $announced = EntityAccountOperation::fromRow([...$row, EntityAccountOperation::stage => 'finished']);
        $this->underReceipt(function (int $receiptId) use ($object, $quiet, $announced, &$seen): void {
            $object->acceptStored($quiet);
            self::assertSame('ready', $object->stage);
            self::assertSame([], $seen);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());

            $object->acceptStored($announced, announce: true);
            $data = Hilos::$sr->getNextQueuedSignal()?->data;
            self::assertInstanceOf(DbSyncUpdatedSignalData::class, $data);
            self::assertSame([EntityAccountOperation::stage => 'ready'], $data->previous);
            self::assertSame($receiptId, $data->receiptId);
            self::assertSame(self::AGENT, $data->writerAgentId);
            self::assertSame('accept-row', $data->origin);
            self::assertSame('request-row', $data->originRequestId);
            self::assertCount(1, $seen);
        });
    }

    public function testTriggerDeliveryRoundTripsWithoutRetainingTheReceipt(): void
    {
        $rows = new CustomTriggerRowsSignalData(UpdateAnnouncementObjects::COLLECTION_KEY, ['recount'], [[7, '001']], [[8, '002']], []);
        $this->underReceipt(function () use ($rows): void {
            Hilos::$sr->queueSignal(
                new SignalSource(SignalSource::AGENT),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName('reread_fixture'),
                new AgentSignalData($rows),
            );
            $data = Hilos::$sr->getNextQueuedSignal()?->data;
            self::assertInstanceOf(AgentSignalData::class, $data);
            $wire = AgentSignalData::fromArray($data->toArray());
            self::assertNull($wire->receiptId);
            self::assertInstanceOf(CustomTriggerRowsSignalData::class, $wire->data);
            self::assertSame($rows->toArray(), $wire->data->toArray());
        });
    }

    /**
     * A create is not announced here: putting the object into its collection is the membership
     * change, and the collection announces that one itself.
     */
    public function testACreateIsNotAnnouncedBySync(): void
    {
        $seen = [];
        SourceChangeBus::subscribe(new UpdateAnnouncementRecorder($seen));

        UpdateAnnouncementObject::fresh('first')->sync();

        $this->assertSame([], $seen);
    }

    public function testAnUpdateWithNothingChangedAnnouncesNothing(): void
    {
        $seen = [];
        SourceChangeBus::subscribe(new UpdateAnnouncementRecorder($seen));

        UpdateAnnouncementObject::persisted(7, 'before')->sync();

        $this->assertSame([], $seen);
    }

    /**
     * The provenance is what stops an applied change from being sent straight back out: without
     * it whoever rebroadcasts local writes would echo the neighbour's edit to the neighbour.
     */
    public function testAnAppliedRemoteUpdateIsAnnouncedAsApplied(): void
    {
        $seen = [];
        SourceChangeBus::subscribe(new UpdateAnnouncementRecorder($seen));

        UpdateAnnouncementObject::persisted(7, 'before')->applyDbSyncEntityUpdate(['value' => 'after']);

        $this->assertCount(1, $seen);
        $this->assertSame(TableMutationType::Update, $seen[0][0]->mutationType);
        $this->assertSame(['value' => 'after'], $seen[0][0]->row);
        $this->assertSame(SourceChangeProvenance::AppliedRemote, $seen[0][1]);
    }

    /**
     * The provenance is restored afterwards rather than assumed to be a local write, so a write
     * running around the applied one is not handed the applied marking.
     */
    public function testTheAppliedMarkingDoesNotLeakPastTheAnnouncement(): void
    {
        $seen = [];
        SourceChangeBus::subscribe(new UpdateAnnouncementRecorder($seen));

        UpdateAnnouncementObject::persisted(7, 'before')->applyDbSyncEntityUpdate(['value' => 'after']);

        $object = UpdateAnnouncementObject::persisted(8, 'before');
        $object->rename('after');
        $object->sync();

        $this->assertCount(2, $seen);
        $this->assertSame(SourceChangeProvenance::LocalWrite, $seen[1][1]);
    }

    /**
     * The two subscribers the framework registered before this change do nothing with an update,
     * so adding the announcement costs them nothing and cannot have changed their behavior.
     */
    public function testTheExistingSubscribersDoNotReactToAnUpdate(): void
    {
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe(new OutboundRtSyncSubscriber());

        $object = UpdateAnnouncementObject::persisted(7, 'before');
        $object->rename('after');
        $object->sync();

        // Nothing to assert but the absence of trouble: with no DB context and no signal router
        // mounted, a subscriber that took an interest in this fact would raise on the way.
        $this->assertSame('after', $object->currentValue());
    }

    /** @param callable(int): void $work Work entered with receipt and writer attribution */
    private function underReceipt(callable $work): void
    {
        $frame = new ReflectionProperty(JournalReceiptScope::class, 'ids');
        $before = $frame->getValue();
        $receiptId = 41;
        $active = [['id' => $receiptId, 'handovers' => 0, 'receipt' => null]];
        $token = ExecutionContext::push(new ExecutionFrame(agentId: self::AGENT, acceptKey: 'accept-row', requestId: 'request-row'));
        $frame->setValue(null, $active);
        try {
            $work($receiptId);
            self::assertSame($active, $frame->getValue());
        } finally {
            $frame->setValue(null, $before);
            ExecutionContext::pop($token);
        }
    }
}

/**
 * Minimal entity fixture whose one column can change, and which never reaches storage.
 *
 * The write is skipped rather than staged: these cases are about what the object announces
 * after a successful write, and a real one would need a database to succeed in.
 */
final class UpdateAnnouncementEntity extends Entity
{
    public const string _table = 'object_update_announcement_test';
    public const string _primary = 'id';
    public const array _columns = ['id', 'value'];
    public const array _types = ['id' => 'integer', 'value' => 'string'];

    public ?int $id = null;

    public ?string $value = null;

    /**
     * Reports the row as stored without storing it.
     *
     * @param Entity $originalEntity State the diff is taken against
     * @return bool Always true, the write having been skipped
     */
    public function saveDiff(Entity $originalEntity): bool
    {
        return true;
    }

    /**
     * Reports the row as stored without storing it, minting an id as a real insert would.
     *
     * @param list<string> $columns Columns a real insert would write; unused, nothing is written
     * @return bool Always true, the write having been skipped
     */
    public function save(array $columns = []): bool
    {
        $this->id ??= 1;
        $this->flushRelated();

        return true;
    }

    /**
     * Whether the row exists in the table; here, whether it was given an id.
     *
     * @return bool True when the row counts as persisted
     */
    public function isRelated(): bool
    {
        return $this->id !== null;
    }
}

/**
 * Minimal object fixture wrapping the announcement entity.
 */
final class UpdateAnnouncementObject extends Object_
{
    public const string ENTITY_CLASS = UpdateAnnouncementEntity::class;
    public const string OBJECT_COLLECTION_CLASS = UpdateAnnouncementObjects::class;

    /**
     * Builds an object standing for a row that already exists.
     *
     * @param int $id Row id
     * @param string $value Stored value
     * @return self Object holding that row
     */
    public static function persisted(int $id, string $value): self
    {
        $entity = new UpdateAnnouncementEntity();
        $entity->id = $id;
        $entity->value = $value;

        return self::fromEntity($entity);
    }

    /**
     * Builds an object standing for a row that does not exist yet.
     *
     * @param string $value Value to store
     * @return self Object holding that row
     */
    public static function fresh(string $value): self
    {
        $object = self::create();
        $object->rename($value);

        return $object;
    }

    /**
     * Changes the one column this fixture carries.
     *
     * @param string $value New value
     */
    public function rename(string $value): void
    {
        $this->entity->value = $value;
    }

    /**
     * Reads back the one column this fixture carries.
     *
     * @return ?string Current value
     */
    public function currentValue(): ?string
    {
        return $this->entity->value;
    }

}

/** @extends Objects<UpdateAnnouncementObject> */
final class UpdateAnnouncementObjects extends Objects
{
    public const string OBJECT_CLASS = UpdateAnnouncementObject::class;
    public const string COLLECTION_KEY = 'object_update_announcement_test';
}

/**
 * Subscriber that records every fact it is handed, with the provenance it arrived under.
 */
final class UpdateAnnouncementRecorder implements SourceChangeSubscriberInterface
{
    /**
     * @param list<array{SourceChange, SourceChangeProvenance}> $seen Facts recorded so far, by reference
     */
    public function __construct(private array &$seen)
    {
    }

    /**
     * Records one announced fact.
     *
     * @param SourceChange $change Fact describing what happened to the source
     * @param SourceChangeProvenance $provenance Whether this process authored the write
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        $this->seen[] = [$change, $provenance];
    }
}

/** Records the immediate update and the values a rollback puts back. */
final class UpdateAnnouncementMirror implements SourceMirrorSubscriberInterface
{
    /** @param list<array<string, mixed>> $rows Values heard so far, by reference */
    public function __construct(private array &$rows)
    {
    }

    /** @param SourceChange $change Update sent to the mirror */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        $this->rows[] = $change->row;
    }
}
