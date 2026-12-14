<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\SignalConstants;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Exception\ValueTooLongException;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Source\SourceMirrorSubscriberInterface;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\TruthSource\Exception\CreateNotAllowedException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceOperations;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Actions\Collection\LlmProviderKeysActions;
use Hilos\Database\Actions\Item\LlmProviderKeyActions;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\FrameworkExtension;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Collection\LlmProviderKeys as EntityLlmProviderKeys;
use Hilos\Database\Entity\Item\LlmProviderKey as EntityLlmProviderKey;
use Hilos\Database\Object\Collection\LlmProviderKeys as ObjectLlmProviderKeys;
use Hilos\Database\Object\Item\LlmProviderKey as ObjectLlmProviderKey;
use Hilos\Database\PhpType;
use Hilos\Database\View\Collection\LlmProviderKeys as DbCollectionLlmProviderKeys;
use Hilos\Database\View\Item\LlmProviderKey;
use Hilos\Hilos;
use Hilos\LLM\Routing\LlmProvider;
use RuntimeException;

/** The real schema and typed ORM doors used by the provider key owner. */
final class LlmProviderKeyIntegrationTest extends FrameworkIntegrationTestCase
{
    private const string WRITER = 'llm-provider-key-test-owner';

    private ?DbContext $previousDb = null;
    private ?SignalRouter $previousRouter = null;

    /** @var list<SourceChange> Committed source changes */
    private array $changes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousRouter = Hilos::$sr;
        $this->dropKeyTable();
        $stub = dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_llm_provider_key.sql';
        Database::sqlRun((string)file_get_contents($stub));

        Hilos::$db = $this->newContext();
        Hilos::$sr = new SignalRouter();
        $this->grant(TruthSourceOperation::Add, TruthSourceOperation::Update);

        SourceChangeBus::reset();
        $changes = &$this->changes;
        SourceChangeBus::subscribe(new class ($changes) implements SourceChangeSubscriberInterface {
            /** @param list<SourceChange> $changes Committed facts recorded by the test */
            public function __construct(private array &$changes)
            {
            }

            public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
            {
                $this->changes[] = $change;
            }
        });
    }

    protected function tearDown(): void
    {
        try {
            SourceChangeBus::reset();
            TruthSourceRegistry::unregisterAgent(self::WRITER);
            Hilos::$db = $this->previousDb;
            Hilos::$sr = $this->previousRouter;
            $this->dropKeyTable();
        } finally {
            parent::tearDown();
        }
    }

    public function testTheMountedExtensionReadsAndAnnouncesPersistedMappedFields(): void
    {
        Database::sql("ALTER TABLE hilos_llm_provider_key ADD COLUMN label VARCHAR(32) NOT NULL DEFAULT 'stored-default'");
        $db = new NamedLlmProviderKeysContext();
        $db->configure();
        Hilos::$db = $db;

        $provider = LlmProvider::OPENAI;
        $db->llmProviderKeys->actions->createApiKey($provider, 'fixture-first-key');
        $this->assertChange($provider, TableMutationType::Create, ['provider' => $provider->value, 'label' => 'stored-default']);
        self::assertSame('stored-default', $db->llmProviderKeys[$provider->value]->toArray()['label']);

        Database::sql('UPDATE hilos_llm_provider_key SET label = ? WHERE provider = ?', ['Stored label', $provider->value]);
        $reader = new NamedLlmProviderKeysContext();
        $reader->configure();
        self::assertSame('Stored label', $reader->llmProviderKeys[$provider->value]->toArray()['label']);

        $reader->llmProviderKeys->actions->createApiKey($provider, 'fixture-replacement-key');
        $this->assertChange($provider, TableMutationType::Update, []);
        self::assertSame('Stored label', $reader->llmProviderKeys[$provider->value]->toArray()['label']);
    }

    public function testTheMappedRowAndBothAnnouncementsCarryOnlyTheProvider(): void
    {
        $provider = LlmProvider::OPENAI;
        $keys = Hilos::$db->llmProviderKeys;
        self::assertNull($keys->readApiKey($provider));
        ($keys[$provider->value] ?? null)?->actions->writeApiKey(null);
        self::assertNull($keys[$provider->value] ?? null);
        self::assertSame([], $this->changes);

        $keys->actions->createApiKey($provider, 'fixture-first-key');
        self::assertSame('fixture-first-key', $keys->readApiKey($provider));
        $item = $keys[$provider->value];
        $mapped = ['provider' => $provider->value];
        self::assertSame($mapped, $item->toArray(toFrontend: true));
        $this->assertChange($provider, TableMutationType::Create, $mapped);

        $item->actions->writeApiKey('fixture-other-key');
        self::assertSame('fixture-other-key', $keys->readApiKey($provider));
        $this->assertChange($provider, TableMutationType::Update, []);

        $item->actions->writeApiKey(null);
        self::assertNull($keys->readApiKey($provider));
        self::assertSame($mapped, $keys[$provider->value]->toArray());
        $this->assertChange($provider, TableMutationType::Update, []);
    }

    public function testCompetingFirstWritesProduceOneCreateAndOneUpdateEvenForTheSameKey(): void
    {
        $provider = LlmProvider::CLAUDE;
        $winner = Hilos::$db;
        $contender = $this->newContext();
        self::assertNull($winner->llmProviderKeys[$provider->value] ?? null);
        self::assertNull($contender->llmProviderKeys[$provider->value] ?? null);

        $winner->llmProviderKeys->actions->createApiKey($provider, 'fixture-winner');
        $this->assertChange($provider, TableMutationType::Create, ['provider' => $provider->value]);

        Hilos::$db = $contender;
        $contender->llmProviderKeys->actions->createApiKey($provider, 'fixture-winner');
        $this->assertChange($provider, TableMutationType::Update, []);
        self::assertSame($provider->value, $contender->llmProviderKeys[$provider->value]->provider);

        $contender->llmProviderKeys[$provider->value]->actions->writeApiKey('fixture-second');
        $this->assertChange($provider, TableMutationType::Update, []);
        self::assertSame('fixture-second', $winner->llmProviderKeys->readApiKey($provider));
        self::assertSame(1, EntityLlmProviderKey::count());
    }

    public function testAContendingFirstWriteReplacesTheCommittedValueForJustItsProvider(): void
    {
        $keys = Hilos::$db->llmProviderKeys;
        $keys->actions->createApiKey(LlmProvider::OPENAI, 'fixture-openai');
        $keys->actions->createApiKey(LlmProvider::EXTERNAL, 'fixture-external');
        $this->assertChange(LlmProvider::OPENAI, TableMutationType::Create, ['provider' => LlmProvider::OPENAI->value]);
        $this->assertChange(LlmProvider::EXTERNAL, TableMutationType::Create, ['provider' => LlmProvider::EXTERNAL->value]);

        // This is the write of a caller whose earlier lookup found no row and was beaten to the insert.
        $keys->actions->createApiKey(LlmProvider::EXTERNAL, 'fixture-replaced');
        $this->assertChange(LlmProvider::EXTERNAL, TableMutationType::Update, []);
        self::assertSame('fixture-replaced', $keys->readApiKey(LlmProvider::EXTERNAL));
        self::assertSame('fixture-openai', $keys->readApiKey(LlmProvider::OPENAI));
    }

    public function testTheLimitCountsBytesAndKeepsTheExactBinaryValue(): void
    {
        $provider = LlmProvider::EXTERNAL;
        $keys = Hilos::$db->llmProviderKeys;
        $atLimit = str_repeat("\0\xff", 2048);
        $keys->actions->createApiKey($provider, $atLimit);
        self::assertSame($atLimit, $keys->readApiKey($provider));

        try {
            $keys[$provider->value]->actions->writeApiKey($atLimit . 'A');
            self::fail('An API key longer than 4096 bytes was accepted.');
        } catch (ValueTooLongException) {
            self::assertSame($atLimit, $keys->readApiKey($provider));
        }

        $this->expectException(ValueTooLongException::class);
        $keys->actions->createApiKey(LlmProvider::CLAUDE, $atLimit . 'A');
    }

    public function testTheLocalProviderTakesNoStoredKey(): void
    {
        $this->expectException(ValidationException::class);
        Hilos::$db->llmProviderKeys->actions->createApiKey(LlmProvider::LOCAL, 'fixture-key');
    }

    public function testAnAddGrantDoesNotAdmitReplacementAndAnUpdateGrantCanWriteTheExistingItem(): void
    {
        $provider = LlmProvider::OPENAI;
        $keys = Hilos::$db->llmProviderKeys;
        $keys->actions->createApiKey($provider, 'fixture-original');

        $this->grant(TruthSourceOperation::Add);
        try {
            $keys->actions->createApiKey($provider, 'fixture-refused');
            self::fail('Add alone admitted a replacement.');
        } catch (WriteNotAllowedException) {
            self::assertSame('fixture-original', $keys->readApiKey($provider));
        }

        $this->grant(TruthSourceOperation::Update);
        $keys[$provider->value]->actions->writeApiKey('fixture-updated');
        self::assertSame('fixture-updated', $keys->readApiKey($provider));
        $this->expectException(CreateNotAllowedException::class);
        $keys->actions->createApiKey(LlmProvider::CLAUDE, 'fixture-refused');
    }

    public function testRollingBackThePrivateUpdateDropsBothAnnouncements(): void
    {
        $provider = LlmProvider::OPENAI;
        $keys = Hilos::$db->llmProviderKeys;
        $keys->actions->createApiKey($provider, 'fixture-existing');
        $this->assertChange($provider, TableMutationType::Create, ['provider' => $provider->value]);

        Database::transactionStart();
        try {
            $keys[$provider->value]->actions->writeApiKey('fixture-rolled-back');
            self::assertSame('fixture-rolled-back', $keys->readApiKey($provider));
            self::assertSame([], $this->changes);
            self::assertFalse(Hilos::$sr->hasQueuedSignals());
        } finally {
            Database::transactionRollback();
        }
        self::assertSame('fixture-existing', $keys->readApiKey($provider));
        self::assertSame([], $this->changes);
        self::assertFalse(Hilos::$sr->hasQueuedSignals());
    }

    public function testAFailedCreationRollsBackItsRowAndCollectionMembership(): void
    {
        $provider = LlmProvider::OPENAI;
        $keys = Hilos::$db->llmProviderKeys;
        SourceChangeBus::subscribe(new class implements SourceMirrorSubscriberInterface {
            public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
            {
                if ($change->mutationType === TableMutationType::Create) {
                    throw new RuntimeException('Fixture mirror cannot accept a new row.');
                }
            }
        });

        try {
            $keys->actions->createApiKey($provider, 'fixture-uncommitted');
            self::fail('The failed mirror did not abort the transaction.');
        } catch (SourceChangeSubscriberException) {
            self::assertNull($keys->readApiKey($provider));
            self::assertNull($keys[$provider->value] ?? null);
            self::assertSame([], $this->changes);
            self::assertFalse(Hilos::$sr->hasQueuedSignals());
        }
    }

    public function testAStorageFailureLeavesOnlySafeReadAndWriteErrors(): void
    {
        $provider = LlmProvider::OPENAI;
        $keys = Hilos::$db->llmProviderKeys;
        $keys->actions->createApiKey($provider, 'fixture-existing');
        $item = $keys[$provider->value];
        $this->assertChange($provider, TableMutationType::Create, ['provider' => $provider->value]);
        $this->dropKeyTable();

        $apiKey = 'fixture-unavailable-storage';
        foreach ([
            'Could not read the LLM provider API key storage.' => [fn () => $keys->readApiKey($provider)],
            'Could not write the LLM provider API key.' => [
                fn () => $item->actions->writeApiKey($apiKey),
                fn () => $keys->actions->createApiKey(LlmProvider::CLAUDE, $apiKey),
            ],
        ] as $message => $operations) {
            foreach ($operations as $operation) {
                try {
                    $operation();
                    self::fail('An operation succeeded with the key table unavailable.');
                } catch (DatabaseException $failure) {
                    self::assertSame($message, $failure->getMessage());
                    self::assertNull($failure->getPrevious());
                    self::assertSame('', $failure->getMysqlErrorMessage());
                    self::assertSame('', $failure->getQuery());
                    self::assertStringNotContainsString($apiKey, $failure->getTraceAsString());
                }
            }
        }
        self::assertSame([], $this->changes);
        self::assertFalse(Hilos::$sr->hasQueuedSignals());
    }

    private function assertChange(LlmProvider $provider, TableMutationType $mutation, array $row): void
    {
        $change = array_shift($this->changes);
        self::assertInstanceOf(SourceChange::class, $change);
        self::assertSame(HilosDbContext::llmProviderKeys, $change->sourceKey);
        self::assertSame($provider->value, $change->sourceId);
        self::assertSame($mutation, $change->mutationType);
        self::assertSame($row, $change->row);
        self::assertSame([], $change->previous);

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        if ($mutation === TableMutationType::Create) {
            self::assertSame(SignalConstants::DB_SYNC_CREATED, $signal->signalName->getName());
            self::assertInstanceOf(DbSyncCreatedSignalData::class, $signal->data);
        } else {
            self::assertSame(SignalConstants::DB_SYNC_UPDATED, $signal->signalName->getName());
            self::assertInstanceOf(DbSyncUpdatedSignalData::class, $signal->data);
            self::assertSame([], $signal->data->previous);
        }
        self::assertSame(HilosDbContext::llmProviderKeys, $signal->data->collectionKey);
        self::assertSame($provider->value, $signal->data->idString);
        self::assertSame($row, $signal->data->row);
    }

    private function newContext(): HilosDbContext
    {
        $db = new class extends HilosDbContext {
        };
        $db->configure();

        return $db;
    }

    private function grant(TruthSourceOperation ...$operations): void
    {
        TruthSourceRegistry::unregisterAgent(self::WRITER);
        TruthSourceRegistry::register(
            HilosDbContext::llmProviderKeys, TruthSourceKeys::all(), self::WRITER, new TruthSourceOperations(...$operations),
        );
    }

    private function dropKeyTable(): void
    {
        Database::sql('DROP TABLE IF EXISTS `' . EntityLlmProviderKey::_table . '`');
    }
}

final class NamedLlmProviderKeysContext extends HilosDbContext
{
    protected function frameworkExtensions(): array
    {
        return [
            ...parent::frameworkExtensions(),
            self::llmProviderKeys => new FrameworkExtension(
                NamedLlmProviderKeyViews::class,
                NamedLlmProviderKeysActions::class,
                NamedLlmProviderKeyActions::class,
            ),
        ];
    }
}

final class NamedLlmProviderKeyEntity extends EntityLlmProviderKey
{
    public const array _columns = [...parent::_columns, 'label'];
    public const array _types = [...parent::_types, 'label' => PhpType::STRING->value];
    public const array _piiNotPersonal = [...parent::_piiNotPersonal, 'label'];

    public string $label = 'draft';
}

final class NamedLlmProviderKeyEntities extends EntityLlmProviderKeys
{
    public const string ENTITY_CLASS = NamedLlmProviderKeyEntity::class;
}

final class NamedLlmProviderKeyObject extends ObjectLlmProviderKey
{
    public const string ENTITY_CLASS = NamedLlmProviderKeyEntity::class;
    public const string OBJECT_COLLECTION_CLASS = NamedLlmProviderKeyObjects::class;
}

final class NamedLlmProviderKeyObjects extends ObjectLlmProviderKeys
{
    public const string OBJECT_CLASS = NamedLlmProviderKeyObject::class;
    public const string ENTITY_COLLECTION_CLASS = NamedLlmProviderKeyEntities::class;
}

final class NamedLlmProviderKeyItem extends LlmProviderKey
{
}

final class NamedLlmProviderKeyViews extends DbCollectionLlmProviderKeys
{
    public const string DB_ITEM_CLASS = NamedLlmProviderKeyItem::class;
    public const string OBJECT_COLLECTION_CLASS = NamedLlmProviderKeyObjects::class;
}

final class NamedLlmProviderKeysActions extends LlmProviderKeysActions
{
}

final class NamedLlmProviderKeyActions extends LlmProviderKeyActions
{
}
