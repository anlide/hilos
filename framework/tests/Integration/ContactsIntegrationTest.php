<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Backup\Anonymization\AnonymizationCoverageValidator;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalConstants;
use Hilos\Contacts\ContactType;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\TruthSource\Exception\CreateNotAllowedException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DbSyncApplicator;
use Hilos\Database\Entity\Item\Contact as EntityContact;
use Hilos\Database\Entity\Item\ContactBlock as EntityContactBlock;
use Hilos\Database\Exception\SqlRuntime\ForeignKeyConstraintException;
use Hilos\Database\Schema\EntitySchemaAudit;
use Hilos\Database\Schema\SetOwnershipGuard;
use Hilos\Database\View\Collection\ContactBlocks;
use Hilos\Database\View\Collection\Contacts;
use Hilos\Database\View\Item\Contact;
use Hilos\Database\View\Item\ContactBlock;
use Hilos\Hilos;
use ReflectionProperty;

/**
 * Integration tests for framework contact blocks and contacts under the contacts library owner.
 */
final class ContactsIntegrationTest extends FrameworkIntegrationTestCase
{
    private const string OWNER_AGENT_ID = HilosAgentType::HILOS_CONTACTS_LIBRARY;
    private const string OUTSIDER_AGENT_ID = 'test-agent:outsider';

    private ?DbContext $previousDb = null;
    private ?SignalRouter $previousSignalRouter = null;
    private string $boundAppClass = Hilos::class;

    protected function setUp(): void
    {
        parent::setUp();
        self::dropStubTables();
        self::createStubTables();

        $this->boundAppClass = Hilos::appClass();
        self::bindAppClass(ContactsTestHilos::class);
        $this->previousSignalRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        $this->previousDb = Hilos::$db;
        Hilos::$db = self::configuredContext();

        TruthSourceRegistry::register(HilosDbContext::contactBlocks, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::contacts, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        ExecutionContext::setCurrentAgentId(self::OWNER_AGENT_ID);
        SourceChangeBus::reset();
    }

    protected function tearDown(): void
    {
        ExecutionContext::setCurrentAgentId(null);
        TruthSourceRegistry::unregisterAgent(self::OWNER_AGENT_ID);
        SourceChangeBus::reset();
        Hilos::$db = $this->previousDb;
        Hilos::$sr = $this->previousSignalRouter;
        self::bindAppClass($this->boundAppClass);
        self::dropStubTables();
        parent::tearDown();
    }

    public function testSchemaAuditPersonalDataVerdictAndSetOwnershipGuardAcceptBothTables(): void
    {
        self::assertSame([], EntitySchemaAudit::audit([EntityContactBlock::class, EntityContact::class]));

        $registry = PiiRegistry::collect();
        $index = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $schemas = LiveSchemaReader::read($index);

        AnonymizationCoverageValidator::validateLiveSchema($registry, [
            $index => [
                EntityContactBlock::_table => $schemas[EntityContactBlock::_table],
                EntityContact::_table => $schemas[EntityContact::_table],
            ],
        ]);
        self::assertSame([], $registry->strategiesFor($index, EntityContactBlock::_table));
        self::assertSame([], $registry->strategiesFor($index, EntityContact::_table));
        self::assertEqualsCanonicalizing(
            EntityContactBlock::_columns,
            $registry->notPersonalColumns($index, EntityContactBlock::_table),
        );
        self::assertEqualsCanonicalizing(
            EntityContact::_columns,
            $registry->notPersonalColumns($index, EntityContact::_table),
        );

        SetOwnershipGuard::assertMountedSetsDeclared();
    }

    public function testContactBlockCrudAutoPositionAndDescriptionNormalization(): void
    {
        $first = Hilos::$db->contactBlocks->actions->create('  Author  ', '  Direct lines  ');
        $second = Hilos::$db->contactBlocks->actions->create('Project', '   ');
        $explicit = Hilos::$db->contactBlocks->actions->create('Community', '', 5);
        $afterExplicit = Hilos::$db->contactBlocks->actions->create('Press');

        self::assertSame('Author', $first->title);
        self::assertSame('Direct lines', $first->description);
        self::assertSame(1, $first->position);

        self::assertSame('Project', $second->title);
        self::assertNull($second->description);
        self::assertSame(2, $second->position);

        self::assertSame('Community', $explicit->title);
        self::assertNull($explicit->description);
        self::assertSame(5, $explicit->position);

        self::assertSame('Press', $afterExplicit->title);
        self::assertNull($afterExplicit->description);
        self::assertSame(6, $afterExplicit->position);

        $first->actions->update('  Maintainer  ', '   ');
        $first->actions->setPosition(3);

        self::assertSame('Maintainer', $first->title);
        self::assertNull($first->description);
        self::assertSame(3, $first->position);

        $second->actions->update('Project', '  Repository and releases  ');
        self::assertSame('Repository and releases', $second->description);

        $afterExplicit->actions->delete();
        self::assertArrayNotHasKey($afterExplicit->id, Hilos::$db->contactBlocks);

        self::assertSame([
            [
                EntityContactBlock::id => $first->id,
                EntityContactBlock::title => 'Maintainer',
                EntityContactBlock::description => null,
                EntityContactBlock::position => 3,
            ],
            [
                EntityContactBlock::id => $second->id,
                EntityContactBlock::title => 'Project',
                EntityContactBlock::description => 'Repository and releases',
                EntityContactBlock::position => 2,
            ],
            [
                EntityContactBlock::id => $explicit->id,
                EntityContactBlock::title => 'Community',
                EntityContactBlock::description => null,
                EntityContactBlock::position => 5,
            ],
        ], self::blockRows());

        foreach (['', '   '] as $blankTitle) {
            try {
                Hilos::$db->contactBlocks->actions->create($blankTitle);
                self::fail('Blank block title must be refused on create.');
            } catch (ValidationException) {
                self::assertCount(3, self::blockRows());
            }

            try {
                $first->actions->update($blankTitle, 'Kept?');
                self::fail('Blank block title must be refused on update.');
            } catch (ValidationException) {
                self::assertSame('Maintainer', self::blockRows()[0][EntityContactBlock::title]);
            }
        }

        try {
            Hilos::$db->contactBlocks->actions->create('Zero pos', null, 0);
            self::fail('Position less than 1 must be refused on create.');
        } catch (ValidationException) {
            self::assertCount(3, self::blockRows());
        }

        try {
            $first->actions->setPosition(0);
            self::fail('Position less than 1 must be refused on setPosition.');
        } catch (ValidationException) {
            self::assertSame(3, self::blockRows()[0][EntityContactBlock::position]);
        }
    }

    public function testContactCrudTypeHelpersAutoPositionAndLabelNormalization(): void
    {
        $blockA = Hilos::$db->contactBlocks->actions->create('General');
        $blockB = Hilos::$db->contactBlocks->actions->create('Social');

        $email = Hilos::$db->contacts->actions->create($blockA->id, ContactType::EMAIL, '  hello@example.com  ', '  Support  ');
        $phone = Hilos::$db->contacts->actions->create($blockA->id, 'phone', '  +1 (555) 123-4567  ', '   ', visible: false);
        $site = Hilos::$db->contacts->actions->create($blockA->id, ContactType::WEBSITE, 'HTTPS://Example.com/docs', '', position: 4);
        $telegram = Hilos::$db->contacts->actions->create($blockA->id, ContactType::TELEGRAM, 'alice_dev');
        $linkedin = Hilos::$db->contacts->actions->create($blockB->id, 'linkedin', 'https://www.linkedin.com/in/jane-doe/', 'LinkedIn profile');
        $github = Hilos::$db->contacts->actions->create($blockB->id, ContactType::GITHUB, 'https://github.com/octocat/hello-world/');

        self::assertSame(1, $email->position);
        self::assertSame(ContactType::EMAIL, $email->contactType());
        self::assertSame('bi-envelope', $email->icon());
        self::assertSame('mailto:hello@example.com', $email->href());
        self::assertSame('Support', $email->label);
        self::assertTrue($email->visible);

        self::assertSame(2, $phone->position);
        self::assertSame(ContactType::PHONE, $phone->contactType());
        self::assertSame('bi-telephone', $phone->icon());
        self::assertSame('tel:+15551234567', $phone->href());
        self::assertNull($phone->label);
        self::assertFalse($phone->visible);

        self::assertSame(4, $site->position);
        self::assertSame(ContactType::WEBSITE, $site->contactType());
        self::assertSame('bi-globe', $site->icon());
        self::assertSame('https://Example.com/docs', $site->href());
        self::assertNull($site->label);

        self::assertSame(5, $telegram->position);
        self::assertSame(ContactType::TELEGRAM, $telegram->contactType());
        self::assertSame('bi-telegram', $telegram->icon());
        self::assertSame('@alice_dev', $telegram->value);
        self::assertSame('https://t.me/alice_dev', $telegram->href());

        self::assertSame(1, $linkedin->position);
        self::assertSame(ContactType::LINKEDIN, $linkedin->contactType());
        self::assertSame('bi-linkedin', $linkedin->icon());
        self::assertSame('in/jane-doe', $linkedin->value);
        self::assertSame('https://www.linkedin.com/in/jane-doe', $linkedin->href());

        self::assertSame(2, $github->position);
        self::assertSame(ContactType::GITHUB, $github->contactType());
        self::assertSame('bi-github', $github->icon());
        self::assertSame('octocat/hello-world', $github->value);
        self::assertSame('https://github.com/octocat/hello-world', $github->href());

        $email->actions->update($blockA->id, ContactType::EMAIL, 'team@example.com', '   ');
        $email->actions->setPosition(3);
        $email->actions->setVisible(false);
        $phone->actions->setVisible(true);

        self::assertSame('team@example.com', $email->value);
        self::assertNull($email->label);
        self::assertSame(3, $email->position);
        self::assertFalse($email->visible);
        self::assertTrue($phone->visible);

        $github->actions->delete();
        self::assertArrayNotHasKey($github->id, Hilos::$db->contacts);
        self::assertCount(5, self::contactRows());

        try {
            Hilos::$db->contacts->actions->create(999999, ContactType::EMAIL, 'missing@example.com');
            self::fail('Non-existent block must be refused on contact create.');
        } catch (ValidationException) {
            self::assertCount(5, self::contactRows());
        }

        try {
            Hilos::$db->contacts->actions->create($blockA->id, ContactType::WEBSITE, 'http://example.com');
            self::fail('Non-HTTPS website must be refused on contact create.');
        } catch (ValidationException) {
            self::assertCount(5, self::contactRows());
        }

        try {
            $email->actions->setPosition(0);
            self::fail('Position less than 1 must be refused on contact setPosition.');
        } catch (ValidationException) {
            self::assertSame(3, $email->position);
        }
    }

    public function testOrderedAndForBlockReturnTypedCollectionsInExactOrder(): void
    {
        $blockFirst = Hilos::$db->contactBlocks->actions->create('First created', null, 2);
        $blockSecond = Hilos::$db->contactBlocks->actions->create('Second created', null, 2);
        $blockTop = Hilos::$db->contactBlocks->actions->create('Top block', null, 1);

        $orderedBlocks = Hilos::$db->contactBlocks->ordered();
        self::assertInstanceOf(ContactBlocks::class, $orderedBlocks);
        self::assertSame(
            [$blockTop->id, $blockFirst->id, $blockSecond->id],
            array_map(static fn (ContactBlock $block): ?int => $block->id, iterator_to_array($orderedBlocks, false)),
        );

        $c1 = Hilos::$db->contacts->actions->create($blockFirst->id, ContactType::EMAIL, 'one@example.com', visible: true, position: 2);
        $c2 = Hilos::$db->contacts->actions->create($blockFirst->id, ContactType::EMAIL, 'two@example.com', visible: false, position: 2);
        $c3 = Hilos::$db->contacts->actions->create($blockFirst->id, ContactType::EMAIL, 'three@example.com', visible: true, position: 1);
        $c4 = Hilos::$db->contacts->actions->create($blockSecond->id, ContactType::GITHUB, 'octocat', visible: false, position: 1);
        $c5 = Hilos::$db->contacts->actions->create($blockSecond->id, ContactType::TELEGRAM, '@hilos_team', visible: true, position: 2);

        $allForFirst = Hilos::$db->contacts->forBlock($blockFirst->id);
        self::assertInstanceOf(Contacts::class, $allForFirst);
        self::assertSame(
            [$c3->id, $c1->id, $c2->id],
            array_map(static fn (Contact $contact): ?int => $contact->id, iterator_to_array($allForFirst, false)),
        );

        $visibleForFirst = Hilos::$db->contacts->forBlock($blockFirst->id, onlyVisible: true);
        self::assertInstanceOf(Contacts::class, $visibleForFirst);
        self::assertSame(
            [$c3->id, $c1->id],
            array_map(static fn (Contact $contact): ?int => $contact->id, iterator_to_array($visibleForFirst, false)),
        );

        $allOrdered = Hilos::$db->contacts->ordered();
        self::assertInstanceOf(Contacts::class, $allOrdered);
        self::assertSame(
            [$c3->id, $c1->id, $c2->id, $c4->id, $c5->id],
            array_map(static fn (Contact $contact): ?int => $contact->id, iterator_to_array($allOrdered, false)),
        );

        $visibleOrdered = Hilos::$db->contacts->ordered(onlyVisible: true);
        self::assertInstanceOf(Contacts::class, $visibleOrdered);
        self::assertSame(
            [$c3->id, $c1->id, $c5->id],
            array_map(static fn (Contact $contact): ?int => $contact->id, iterator_to_array($visibleOrdered, false)),
        );
    }

    public function testUpdatingContactBlockIdMovesContactToEndOfTargetBlock(): void
    {
        $blockA = Hilos::$db->contactBlocks->actions->create('Block A');
        $blockB = Hilos::$db->contactBlocks->actions->create('Block B');

        $moving = Hilos::$db->contacts->actions->create($blockA->id, ContactType::EMAIL, 'a@example.com');
        $staying = Hilos::$db->contacts->actions->create($blockA->id, ContactType::EMAIL, 'b@example.com');
        $existingInB = Hilos::$db->contacts->actions->create($blockB->id, ContactType::GITHUB, 'hilos', position: 4);

        // Updating within the same block preserves position.
        $moving->actions->update($blockA->id, ContactType::EMAIL, 'a-updated@example.com', 'Primary');
        self::assertSame($blockA->id, $moving->blockId);
        self::assertSame(1, $moving->position);

        // Switching blockId appends the contact to max(targetBlock) + 1.
        $moving->actions->update($blockB->id, ContactType::WEBSITE, 'https://example.com', 'Moved');
        self::assertSame($blockB->id, $moving->blockId);
        self::assertSame(5, $moving->position);
        self::assertSame('Moved', $moving->label);

        self::assertSame(
            [$staying->id],
            array_map(
                static fn (Contact $contact): ?int => $contact->id,
                iterator_to_array(Hilos::$db->contacts->forBlock($blockA->id), false),
            ),
        );
        self::assertSame(
            [$existingInB->id, $moving->id],
            array_map(
                static fn (Contact $contact): ?int => $contact->id,
                iterator_to_array(Hilos::$db->contacts->forBlock($blockB->id), false),
            ),
        );

        $persisted = array_column(self::contactRows(), null, EntityContact::id);
        self::assertSame($blockB->id, $persisted[$moving->id][EntityContact::block_id]);
        self::assertSame(5, $persisted[$moving->id][EntityContact::position]);

        try {
            $moving->actions->update(999999, ContactType::WEBSITE, 'https://example.com', 'Bad');
            self::fail('Updating contact into a missing block must be refused.');
        } catch (ValidationException) {
            self::assertSame($blockB->id, $moving->blockId);
            self::assertSame(5, $moving->position);
        }
    }

    public function testDeletingBlockRemovesContactsTransactionallyEmitsSyncAndRestrictsRawSqlDelete(): void
    {
        $block = Hilos::$db->contactBlocks->actions->create('Support', 'Reach out');
        $first = Hilos::$db->contacts->actions->create($block->id, ContactType::EMAIL, 'help@example.com', 'Help');
        $second = Hilos::$db->contacts->actions->create($block->id, ContactType::TELEGRAM, '@help_bot');

        // Raw SQL DELETE of a block that still has contacts is rejected by ON DELETE RESTRICT.
        try {
            Database::sql('DELETE FROM `' . EntityContactBlock::_table . '` WHERE `id` = ?', [$block->id]);
            self::fail('Raw SQL DELETE of a referenced block must fail with ON DELETE RESTRICT.');
        } catch (ForeignKeyConstraintException $exception) {
            self::assertSame(ForeignKeyConstraintException::ROW_IS_REFERENCED_ERROR_CODE, $exception->getMysqlErrorCode());
            self::assertSame(EntityContact::_table, $exception->referencingTable());
        }
        self::assertCount(1, self::blockRows());
        self::assertCount(2, self::contactRows());

        // Warm a separate reader context so we can verify DB_SYNC_DELETED updates it cleanly.
        $writer = [Hilos::$db, Hilos::$sr];
        $reader = [self::configuredContext(), new SignalRouter()];
        [Hilos::$db, Hilos::$sr] = $reader;
        self::assertCount(1, Hilos::$db->contactBlocks->ordered());
        self::assertCount(2, Hilos::$db->contacts->ordered());

        [Hilos::$db, Hilos::$sr] = $writer;
        self::drainAllSignals();
        $recorder = new ContactsSourceChangeRecorder();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe($recorder);

        $block->actions->delete();

        self::assertSame([], self::blockRows());
        self::assertSame([], self::contactRows());
        self::assertArrayNotHasKey($block->id, Hilos::$db->contactBlocks);
        self::assertArrayNotHasKey($first->id, Hilos::$db->contacts);
        self::assertArrayNotHasKey($second->id, Hilos::$db->contacts);

        $deletedFrames = self::drainDbDeletedFrames();
        self::assertSame(
            [
                [HilosDbContext::contacts, (string)$first->id],
                [HilosDbContext::contacts, (string)$second->id],
                [HilosDbContext::contactBlocks, (string)$block->id],
            ],
            array_map(
                static fn (DbSyncDeletedSignalData $frame): array => [$frame->collectionKey, $frame->idString],
                $deletedFrames,
            ),
        );

        self::assertSame(
            [
                [SourceChange::KIND_DB, HilosDbContext::contacts, (string)$first->id, TableMutationType::Delete],
                [SourceChange::KIND_DB, HilosDbContext::contacts, (string)$second->id, TableMutationType::Delete],
                [SourceChange::KIND_DB, HilosDbContext::contactBlocks, (string)$block->id, TableMutationType::Delete],
            ],
            array_map(
                static fn (SourceChange $change): array => [
                    $change->kind,
                    $change->sourceKey,
                    $change->sourceId,
                    $change->mutationType,
                ],
                $recorder->changes,
            ),
        );

        [Hilos::$db, Hilos::$sr] = $reader;
        foreach ($deletedFrames as $frame) {
            DbSyncApplicator::applyDeleted($frame, originNodeId: 'other-node');
        }
        self::assertCount(0, Hilos::$db->contactBlocks->ordered());
        self::assertCount(0, Hilos::$db->contacts->ordered());
        [Hilos::$db, Hilos::$sr] = $writer;
    }

    public function testAnotherAgentCannotCreateUpdateOrDeleteBlocksOrContacts(): void
    {
        $block = Hilos::$db->contactBlocks->actions->create('Owned Block', 'Original');
        $contact = Hilos::$db->contacts->actions->create($block->id, ContactType::EMAIL, 'owned@example.com', 'Owner');

        ExecutionContext::setCurrentAgentId(self::OUTSIDER_AGENT_ID);
        try {
            try {
                Hilos::$db->contactBlocks->actions->create('Foreign Block');
                self::fail('Foreign agent must not create a contact block.');
            } catch (CreateNotAllowedException) {
                self::assertCount(1, self::blockRows());
            }

            try {
                $block->actions->update('Foreign Title', 'Foreign');
                self::fail('Foreign agent must not update a contact block.');
            } catch (WriteNotAllowedException) {
                self::assertSame('Owned Block', self::blockRows()[0][EntityContactBlock::title]);
            }

            try {
                $block->actions->setPosition(2);
                self::fail('Foreign agent must not reorder a contact block.');
            } catch (WriteNotAllowedException) {
                self::assertSame(1, self::blockRows()[0][EntityContactBlock::position]);
            }

            try {
                $block->actions->delete();
                self::fail('Foreign agent must not delete a contact block.');
            } catch (WriteNotAllowedException) {
                self::assertCount(1, self::blockRows());
            }

            try {
                Hilos::$db->contacts->actions->create($block->id, ContactType::EMAIL, 'foreign@example.com');
                self::fail('Foreign agent must not create a contact.');
            } catch (CreateNotAllowedException) {
                self::assertCount(1, self::contactRows());
            }

            try {
                $contact->actions->update($block->id, ContactType::EMAIL, 'changed@example.com', 'Changed');
                self::fail('Foreign agent must not update a contact.');
            } catch (WriteNotAllowedException) {
                self::assertSame('owned@example.com', self::contactRows()[0][EntityContact::value]);
            }

            try {
                $contact->actions->setVisible(false);
                self::fail('Foreign agent must not toggle contact visibility.');
            } catch (WriteNotAllowedException) {
                self::assertTrue(self::contactRows()[0][EntityContact::visible]);
            }

            try {
                $contact->actions->setPosition(2);
                self::fail('Foreign agent must not reorder a contact.');
            } catch (WriteNotAllowedException) {
                self::assertSame(1, self::contactRows()[0][EntityContact::position]);
            }

            try {
                $contact->actions->delete();
                self::fail('Foreign agent must not delete a contact.');
            } catch (WriteNotAllowedException) {
                self::assertCount(1, self::contactRows());
            }
        } finally {
            ExecutionContext::setCurrentAgentId(self::OWNER_AGENT_ID);
        }
    }

    /** Clears any queued signals before a measured mutation. */
    private static function drainAllSignals(): void
    {
        while (Hilos::$sr?->getNextQueuedSignal() !== null) {
        }
    }

    /** @return list<DbSyncDeletedSignalData> DB_SYNC_DELETED frames in queue order */
    private static function drainDbDeletedFrames(): array
    {
        $frames = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->signalSource->getSource() !== SignalSource::DB) {
                continue;
            }
            self::assertSame(SignalConstants::DB_SYNC_DELETED, $signal->signalType->getType());
            self::assertInstanceOf(DbSyncDeletedSignalData::class, $signal->data);
            $frames[] = $signal->data;
        }

        return $frames;
    }

    /** @return list<array<string, mixed>> Persisted blocks in id order, read past the ORM */
    private static function blockRows(): array
    {
        Database::sql('SELECT `id`, `title`, `description`, `position` FROM `' . EntityContactBlock::_table . '` ORDER BY `id`');

        return array_map(static fn (array $row): array => [
            EntityContactBlock::id => (int)$row['id'],
            EntityContactBlock::title => $row['title'],
            EntityContactBlock::description => $row['description'],
            EntityContactBlock::position => (int)$row['position'],
        ], Database::rows());
    }

    /** @return list<array<string, mixed>> Persisted contacts in id order, read past the ORM */
    private static function contactRows(): array
    {
        Database::sql(
            'SELECT `id`, `block_id`, `type`, `label`, `value`, `position`, `visible` FROM `'
            . EntityContact::_table . '` ORDER BY `id`',
        );

        return array_map(static fn (array $row): array => [
            EntityContact::id => (int)$row['id'],
            EntityContact::block_id => (int)$row['block_id'],
            EntityContact::type => $row['type'],
            EntityContact::label => $row['label'],
            EntityContact::value => $row['value'],
            EntityContact::position => (int)$row['position'],
            EntityContact::visible => (bool)$row['visible'],
        ], Database::rows());
    }

    /** @return ContactsTestDbContext A freshly configured framework context */
    private static function configuredContext(): ContactsTestDbContext
    {
        $context = new ContactsTestDbContext();
        $context->configure();

        return $context;
    }

    /** Creates both contacts tables from their stubs in dependency order. */
    private static function createStubTables(): void
    {
        self::runStub(EntityContactBlock::_table, down: false);
        self::runStub(EntityContact::_table, down: false);
    }

    /** Drops both contacts tables in reverse dependency order. */
    private static function dropStubTables(): void
    {
        self::runStub(EntityContact::_table, down: true);
        self::runStub(EntityContactBlock::_table, down: true);
    }

    /**
     * @param string $table Table name matching its stub file
     * @param bool $down Drop the table when true, create it when false
     */
    private static function runStub(string $table, bool $down): void
    {
        // external-boundary: the up stub carries no suffix.
        $suffix = $down ? '_down' : '';
        $stub = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_{$table}{$suffix}.sql";
        Database::sqlRun((string)file_get_contents($stub));
    }

    /** @param class-string<Hilos> $hilosClass Facade class to bind as the app class */
    private static function bindAppClass(string $hilosClass): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $hilosClass);
    }
}

/** Framework context mounting Contacts when the bound facade declares HilosFeature::CONTACTS. */
final class ContactsTestDbContext extends HilosDbContext
{
}

/** Minimal facade activating HilosFeature::CONTACTS for integration tests. */
abstract class ContactsTestHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::CONTACTS];
}

/** Records announced SourceChange facts for assertion. */
final class ContactsSourceChangeRecorder implements SourceChangeSubscriberInterface
{
    /** @var list<SourceChange> */
    public array $changes = [];

    /**
     * @param SourceChange $change Announced mutation fact
     * @param SourceChangeProvenance $provenance Authorship provenance (unused)
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        $this->changes[] = $change;
    }
}
