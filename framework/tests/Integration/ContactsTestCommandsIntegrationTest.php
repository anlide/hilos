<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\AppEnv;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\ContactsTestCommandConstants;
use Hilos\Contacts\ContactType;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Entity\Item\Contact as EntityContact;
use Hilos\Database\Entity\Item\ContactBlock as EntityContactBlock;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use ReflectionProperty;

/**
 * Integration tests for ContactsLibraryAgent test fixture commands over real DB tables and SourceChangeBus.
 */
final class ContactsTestCommandsIntegrationTest extends FrameworkIntegrationTestCase
{
    private const string OWNER_AGENT_ID = HilosAgentType::HILOS_CONTACTS_LIBRARY;

    private ?DbContext $previousDb = null;
    private ?SignalRouter $previousSignalRouter = null;
    private ?EnvAccessor $previousEnv = null;
    private string|false $previousAppEnv = false;
    private string $boundAppClass = Hilos::class;
    private ContactsCommandsChangeRecorder $changes;

    protected function setUp(): void
    {
        parent::setUp();
        self::dropStubTables();
        self::createStubTables();

        $this->previousAppEnv = getenv('APP_ENV');
        $this->previousEnv = Hilos::$env;
        putenv('APP_ENV=' . AppEnv::TEST->value);
        Hilos::$env = new EnvAccessor();

        $this->boundAppClass = Hilos::appClass();
        self::bindAppClass(ContactsTestCommandsHilos::class);
        $this->previousSignalRouter = Hilos::$sr;
        Hilos::$sr = new ContactsTestCommandsSignalRouter();
        $this->previousDb = Hilos::$db;
        Hilos::$db = self::configuredContext();

        TruthSourceRegistry::register(HilosDbContext::contactBlocks, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::contacts, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        ExecutionContext::setCurrentAgentId(self::OWNER_AGENT_ID);

        $this->changes = new ContactsCommandsChangeRecorder();
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe($this->changes);
    }

    protected function tearDown(): void
    {
        ExecutionContext::setCurrentAgentId(null);
        TruthSourceRegistry::unregisterAgent(self::OWNER_AGENT_ID);
        SourceChangeBus::reset();
        Hilos::$db = $this->previousDb;
        Hilos::$sr = $this->previousSignalRouter;
        Hilos::$env = $this->previousEnv;
        $this->previousAppEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $this->previousAppEnv);
        self::bindAppClass($this->boundAppClass);
        self::dropStubTables();
        parent::tearDown();
    }

    public function testCreateBlocksAndAllSixContactTypesWithAutoAndExplicitPositions(): void
    {
        $firstBlock = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CREATE, [
            ContactsTestCommandConstants::FIELD_TITLE => '  Author  ',
            ContactsTestCommandConstants::FIELD_DESCRIPTION => '  Direct lines  ',
        ]);
        self::assertTrue($firstBlock->isOk());
        $firstBlockId = $firstBlock->payload[ContactsTestCommandConstants::FIELD_ID];
        self::assertIsInt($firstBlockId);
        self::assertGreaterThan(0, $firstBlockId);
        self::assertSame([
            ContactsTestCommandConstants::FIELD_ID => $firstBlockId,
            ContactsTestCommandConstants::FIELD_TITLE => 'Author',
            ContactsTestCommandConstants::FIELD_DESCRIPTION => 'Direct lines',
            ContactsTestCommandConstants::FIELD_POSITION => 1,
        ], $firstBlock->payload);

        $secondBlock = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CREATE, [
            ContactsTestCommandConstants::FIELD_TITLE => 'Project',
            ContactsTestCommandConstants::FIELD_POSITION => 4,
        ]);
        self::assertTrue($secondBlock->isOk());
        $secondBlockId = $secondBlock->payload[ContactsTestCommandConstants::FIELD_ID];
        self::assertSame([
            ContactsTestCommandConstants::FIELD_ID => $secondBlockId,
            ContactsTestCommandConstants::FIELD_TITLE => 'Project',
            ContactsTestCommandConstants::FIELD_DESCRIPTION => null,
            ContactsTestCommandConstants::FIELD_POSITION => 4,
        ], $secondBlock->payload);

        $appendedBlock = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CREATE, [
            ContactsTestCommandConstants::FIELD_TITLE => 'Community',
        ]);
        self::assertTrue($appendedBlock->isOk());
        self::assertSame(5, $appendedBlock->payload[ContactsTestCommandConstants::FIELD_POSITION]);

        $email = $this->command(CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $firstBlockId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::EMAIL->value,
            ContactsTestCommandConstants::FIELD_VALUE => '  hello@example.com  ',
            ContactsTestCommandConstants::FIELD_LABEL => '  Support  ',
            ContactsTestCommandConstants::FIELD_VISIBLE => true,
        ]);
        self::assertTrue($email->isOk());
        self::assertSame([
            ContactsTestCommandConstants::FIELD_ID => $email->payload[ContactsTestCommandConstants::FIELD_ID],
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $firstBlockId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::EMAIL->value,
            ContactsTestCommandConstants::FIELD_LABEL => 'Support',
            ContactsTestCommandConstants::FIELD_VALUE => 'hello@example.com',
            ContactsTestCommandConstants::FIELD_POSITION => 1,
            ContactsTestCommandConstants::FIELD_VISIBLE => true,
        ], $email->payload);

        $phone = $this->command(CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $firstBlockId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::PHONE->value,
            ContactsTestCommandConstants::FIELD_VALUE => '+1 (555) 123-4567',
            ContactsTestCommandConstants::FIELD_VISIBLE => false,
        ]);
        self::assertTrue($phone->isOk());
        self::assertNull($phone->payload[ContactsTestCommandConstants::FIELD_LABEL]);
        self::assertFalse($phone->payload[ContactsTestCommandConstants::FIELD_VISIBLE]);
        self::assertSame(2, $phone->payload[ContactsTestCommandConstants::FIELD_POSITION]);

        $website = $this->command(CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $firstBlockId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::WEBSITE->value,
            ContactsTestCommandConstants::FIELD_VALUE => 'HTTPS://example.com/docs',
            ContactsTestCommandConstants::FIELD_VISIBLE => true,
            ContactsTestCommandConstants::FIELD_POSITION => 5,
        ]);
        self::assertTrue($website->isOk());
        self::assertSame('https://example.com/docs', $website->payload[ContactsTestCommandConstants::FIELD_VALUE]);
        self::assertSame(5, $website->payload[ContactsTestCommandConstants::FIELD_POSITION]);

        $telegram = $this->command(CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $firstBlockId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::TELEGRAM->value,
            ContactsTestCommandConstants::FIELD_VALUE => 'alice_dev',
            ContactsTestCommandConstants::FIELD_VISIBLE => true,
        ]);
        self::assertTrue($telegram->isOk());
        self::assertSame('@alice_dev', $telegram->payload[ContactsTestCommandConstants::FIELD_VALUE]);
        self::assertSame(6, $telegram->payload[ContactsTestCommandConstants::FIELD_POSITION]);

        $linkedin = $this->command(CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $secondBlockId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::LINKEDIN->value,
            ContactsTestCommandConstants::FIELD_VALUE => 'https://www.linkedin.com/in/jane-doe/',
            ContactsTestCommandConstants::FIELD_LABEL => 'LinkedIn profile',
            ContactsTestCommandConstants::FIELD_VISIBLE => true,
        ]);
        self::assertTrue($linkedin->isOk());
        self::assertSame('in/jane-doe', $linkedin->payload[ContactsTestCommandConstants::FIELD_VALUE]);
        self::assertSame(1, $linkedin->payload[ContactsTestCommandConstants::FIELD_POSITION]);

        $github = $this->command(CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $secondBlockId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::GITHUB->value,
            ContactsTestCommandConstants::FIELD_VALUE => 'https://github.com/octocat/hello-world/',
            ContactsTestCommandConstants::FIELD_VISIBLE => false,
        ]);
        self::assertTrue($github->isOk());
        self::assertSame('octocat/hello-world', $github->payload[ContactsTestCommandConstants::FIELD_VALUE]);
        self::assertSame(2, $github->payload[ContactsTestCommandConstants::FIELD_POSITION]);
        self::assertFalse($github->payload[ContactsTestCommandConstants::FIELD_VISIBLE]);

        self::assertCount(3, self::blockRows());
        self::assertCount(6, self::contactRows());
        self::assertFalse($this->changes->sawOpenTransaction);
    }

    public function testValidationRefusalsLeaveDatabaseUntouched(): void
    {
        $block = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CREATE, [
            ContactsTestCommandConstants::FIELD_TITLE => 'Valid Block',
        ]);
        self::assertTrue($block->isOk());
        $blockId = $block->payload[ContactsTestCommandConstants::FIELD_ID];

        $beforeBlocks = self::blockRows();
        $beforeContacts = self::contactRows();
        $beforeChanges = count($this->changes->changes);

        $invalidCalls = [
            [CliCommands::CONTACTS_TEST_BLOCK_CREATE, [ContactsTestCommandConstants::FIELD_TITLE => '   ']],
            [CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
                ContactsTestCommandConstants::FIELD_BLOCK_ID => 999999,
                ContactsTestCommandConstants::FIELD_TYPE => ContactType::EMAIL->value,
                ContactsTestCommandConstants::FIELD_VALUE => 'hello@example.com',
                ContactsTestCommandConstants::FIELD_VISIBLE => true,
            ]],
            [CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
                ContactsTestCommandConstants::FIELD_BLOCK_ID => $blockId,
                ContactsTestCommandConstants::FIELD_TYPE => 'fax',
                ContactsTestCommandConstants::FIELD_VALUE => '+1 555 123 4567',
                ContactsTestCommandConstants::FIELD_VISIBLE => true,
            ]],
            [CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
                ContactsTestCommandConstants::FIELD_BLOCK_ID => $blockId,
                ContactsTestCommandConstants::FIELD_TYPE => ContactType::WEBSITE->value,
                ContactsTestCommandConstants::FIELD_VALUE => 'http://example.com',
                ContactsTestCommandConstants::FIELD_VISIBLE => true,
            ]],
            [CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
                ContactsTestCommandConstants::FIELD_BLOCK_ID => $blockId,
                ContactsTestCommandConstants::FIELD_TYPE => ContactType::EMAIL->value,
                ContactsTestCommandConstants::FIELD_VALUE => 'mailto:user@example.com',
                ContactsTestCommandConstants::FIELD_VISIBLE => true,
            ]],
            [CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
                ContactsTestCommandConstants::FIELD_BLOCK_ID => $blockId,
                ContactsTestCommandConstants::FIELD_TYPE => ContactType::PHONE->value,
                ContactsTestCommandConstants::FIELD_VALUE => '+1 555',
                ContactsTestCommandConstants::FIELD_VISIBLE => true,
            ]],
        ];

        foreach ($invalidCalls as [$command, $payload]) {
            $reply = $this->command($command, $payload);
            self::assertFalse($reply->isOk(), $command);
            $message = $reply->payload[CommandConstants::FIELD_MESSAGE] ?? null;
            self::assertIsString($message);
            self::assertNotSame('', $message);
            self::assertSame($beforeBlocks, self::blockRows());
            self::assertSame($beforeContacts, self::contactRows());
            self::assertCount($beforeChanges, $this->changes->changes);
        }
    }

    public function testContactClearRemovesOnlyTargetContactAndIsIdempotent(): void
    {
        $ownBlock = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CREATE, [
            ContactsTestCommandConstants::FIELD_TITLE => 'Own Block',
        ]);
        $foreignBlock = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CREATE, [
            ContactsTestCommandConstants::FIELD_TITLE => 'Foreign Block',
        ]);
        $ownBlockId = $ownBlock->payload[ContactsTestCommandConstants::FIELD_ID];
        $foreignBlockId = $foreignBlock->payload[ContactsTestCommandConstants::FIELD_ID];

        $target = $this->command(CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $ownBlockId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::EMAIL->value,
            ContactsTestCommandConstants::FIELD_VALUE => 'remove@example.com',
            ContactsTestCommandConstants::FIELD_VISIBLE => true,
        ]);
        $sibling = $this->command(CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $ownBlockId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::EMAIL->value,
            ContactsTestCommandConstants::FIELD_VALUE => 'keep@example.com',
            ContactsTestCommandConstants::FIELD_VISIBLE => true,
        ]);
        $foreignContact = $this->command(CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $foreignBlockId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::GITHUB->value,
            ContactsTestCommandConstants::FIELD_VALUE => 'octocat',
            ContactsTestCommandConstants::FIELD_VISIBLE => true,
        ]);

        $targetId = $target->payload[ContactsTestCommandConstants::FIELD_ID];
        $siblingId = $sibling->payload[ContactsTestCommandConstants::FIELD_ID];
        $foreignContactId = $foreignContact->payload[ContactsTestCommandConstants::FIELD_ID];

        $cleared = $this->command(CliCommands::CONTACTS_TEST_CONTACT_CLEAR, [
            ContactsTestCommandConstants::FIELD_ID => $targetId,
        ]);
        self::assertTrue($cleared->isOk());
        self::assertSame([
            ContactsTestCommandConstants::FIELD_ID => $targetId,
            ContactsTestCommandConstants::FIELD_DELETED => true,
        ], $cleared->payload);
        self::assertSame([$ownBlockId, $foreignBlockId], array_column(self::blockRows(), EntityContactBlock::id));
        self::assertSame([$siblingId, $foreignContactId], array_column(self::contactRows(), EntityContact::id));

        $changesBeforeRepeat = count($this->changes->changes);
        $repeated = $this->command(CliCommands::CONTACTS_TEST_CONTACT_CLEAR, [
            ContactsTestCommandConstants::FIELD_ID => $targetId,
        ]);
        self::assertTrue($repeated->isOk());
        self::assertSame([
            ContactsTestCommandConstants::FIELD_ID => $targetId,
            ContactsTestCommandConstants::FIELD_DELETED => false,
        ], $repeated->payload);
        self::assertCount($changesBeforeRepeat, $this->changes->changes);
    }

    public function testBlockClearByIdRemovesBlockAndItsContactsWithoutTouchingForeignBlocks(): void
    {
        $ownBlock = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CREATE, [
            ContactsTestCommandConstants::FIELD_TITLE => 'Own Block',
        ]);
        $foreignBlock = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CREATE, [
            ContactsTestCommandConstants::FIELD_TITLE => 'Foreign Block',
        ]);
        $ownBlockId = $ownBlock->payload[ContactsTestCommandConstants::FIELD_ID];
        $foreignBlockId = $foreignBlock->payload[ContactsTestCommandConstants::FIELD_ID];

        $this->command(CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $ownBlockId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::EMAIL->value,
            ContactsTestCommandConstants::FIELD_VALUE => 'own1@example.com',
            ContactsTestCommandConstants::FIELD_VISIBLE => true,
        ]);
        $this->command(CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $ownBlockId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::TELEGRAM->value,
            ContactsTestCommandConstants::FIELD_VALUE => '@own_team',
            ContactsTestCommandConstants::FIELD_VISIBLE => false,
        ]);
        $foreignContact = $this->command(CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $foreignBlockId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::GITHUB->value,
            ContactsTestCommandConstants::FIELD_VALUE => 'hilos',
            ContactsTestCommandConstants::FIELD_VISIBLE => true,
        ]);
        $foreignContactId = $foreignContact->payload[ContactsTestCommandConstants::FIELD_ID];

        $cleared = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CLEAR, [
            ContactsTestCommandConstants::FIELD_ID => $ownBlockId,
        ]);
        self::assertTrue($cleared->isOk());
        self::assertSame([ContactsTestCommandConstants::FIELD_DELETED_IDS => [$ownBlockId]], $cleared->payload);
        self::assertSame([$foreignBlockId], array_column(self::blockRows(), EntityContactBlock::id));
        self::assertSame([$foreignContactId], array_column(self::contactRows(), EntityContact::id));
        self::assertFalse($this->changes->sawOpenTransaction);

        $changesBeforeRepeat = count($this->changes->changes);
        $repeated = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CLEAR, [
            ContactsTestCommandConstants::FIELD_ID => $ownBlockId,
        ]);
        self::assertTrue($repeated->isOk());
        self::assertSame([ContactsTestCommandConstants::FIELD_DELETED_IDS => []], $repeated->payload);
        self::assertCount($changesBeforeRepeat, $this->changes->changes);
    }

    public function testBlockClearByExactTitleRemovesOnlyMatchingBlocksAndIsIdempotent(): void
    {
        $firstMatch = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CREATE, [
            ContactsTestCommandConstants::FIELD_TITLE => 'Fixture Suite',
        ]);
        $foreignPrefix = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CREATE, [
            ContactsTestCommandConstants::FIELD_TITLE => 'Fixture Suite Extra',
        ]);
        $secondMatch = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CREATE, [
            ContactsTestCommandConstants::FIELD_TITLE => 'Fixture Suite',
        ]);

        $firstId = $firstMatch->payload[ContactsTestCommandConstants::FIELD_ID];
        $foreignId = $foreignPrefix->payload[ContactsTestCommandConstants::FIELD_ID];
        $secondId = $secondMatch->payload[ContactsTestCommandConstants::FIELD_ID];

        $this->command(CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $firstId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::EMAIL->value,
            ContactsTestCommandConstants::FIELD_VALUE => 'first@example.com',
            ContactsTestCommandConstants::FIELD_VISIBLE => true,
        ]);
        $foreignContact = $this->command(CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $foreignId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::EMAIL->value,
            ContactsTestCommandConstants::FIELD_VALUE => 'keep@example.com',
            ContactsTestCommandConstants::FIELD_VISIBLE => true,
        ]);
        $this->command(CliCommands::CONTACTS_TEST_CONTACT_CREATE, [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $secondId,
            ContactsTestCommandConstants::FIELD_TYPE => ContactType::GITHUB->value,
            ContactsTestCommandConstants::FIELD_VALUE => 'octocat',
            ContactsTestCommandConstants::FIELD_VISIBLE => true,
        ]);

        $cleared = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CLEAR, [
            ContactsTestCommandConstants::FIELD_TITLE => '  Fixture Suite  ',
        ]);
        self::assertTrue($cleared->isOk());
        self::assertSame(
            [ContactsTestCommandConstants::FIELD_DELETED_IDS => [$firstId, $secondId]],
            $cleared->payload,
        );
        self::assertSame([$foreignId], array_column(self::blockRows(), EntityContactBlock::id));
        self::assertSame(
            [$foreignContact->payload[ContactsTestCommandConstants::FIELD_ID]],
            array_column(self::contactRows(), EntityContact::id),
        );
        self::assertFalse($this->changes->sawOpenTransaction);

        $changesBeforeRepeat = count($this->changes->changes);
        $repeated = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CLEAR, [
            ContactsTestCommandConstants::FIELD_TITLE => 'Fixture Suite',
        ]);
        self::assertTrue($repeated->isOk());
        self::assertSame([ContactsTestCommandConstants::FIELD_DELETED_IDS => []], $repeated->payload);
        self::assertCount($changesBeforeRepeat, $this->changes->changes);
    }

    public function testRefusesProductionUnknownCommandAndUnhydratedPayload(): void
    {
        $unknown = $this->dispatchRaw(new CommandRequestDTO('cid-unknown', 'test:contacts:unknown', []));
        self::assertFalse($unknown->isOk());
        self::assertSame('Unknown command: test:contacts:unknown', $unknown->payload[CommandConstants::FIELD_MESSAGE]);

        foreach ([
            CliCommands::CONTACTS_TEST_BLOCK_CREATE,
            CliCommands::CONTACTS_TEST_BLOCK_CLEAR,
            CliCommands::CONTACTS_TEST_CONTACT_CREATE,
            CliCommands::CONTACTS_TEST_CONTACT_CLEAR,
        ] as $command) {
            $unhydrated = $this->dispatchRaw(new CommandRequestDTO('cid-raw', $command, []));
            self::assertFalse($unhydrated->isOk(), $command);
            $message = $unhydrated->payload[CommandConstants::FIELD_MESSAGE] ?? null;
            self::assertIsString($message);
            self::assertNotSame('', $message);
        }

        putenv('APP_ENV=' . AppEnv::PROD->value);
        Hilos::$env = new EnvAccessor();
        $refused = $this->command(CliCommands::CONTACTS_TEST_BLOCK_CREATE, [
            ContactsTestCommandConstants::FIELD_TITLE => 'Blocked on Prod',
        ]);
        self::assertFalse($refused->isOk());
        self::assertSame('Contacts test commands are test-only.', $refused->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertSame([], self::blockRows());
    }

    /**
     * Hydrates the command payload through SignalRouter and runs ContactsLibraryAgent::onSignalCommand().
     *
     * @param string $command Wire command name
     * @param array<string, mixed> $payload Raw wire payload
     * @return CommandReplyDTO The agent's single correlated reply
     */
    private function command(string $command, array $payload): CommandReplyDTO
    {
        $raw = new CommandRequestDTO('contacts-test-cid', $command, $payload);
        $hydrated = Hilos::$sr->createCommandPayloadDTO($command, $raw);
        self::assertNotNull($hydrated->parsedPayload, 'SignalRouter must hydrate the declared command DTO');

        return $this->dispatchRaw($hydrated);
    }

    /**
     * Dispatches a prepared CommandRequestDTO directly to ContactsLibraryAgent and verifies a single reply.
     *
     * @param CommandRequestDTO $request Prepared command request
     * @return CommandReplyDTO The agent's single correlated reply
     */
    private function dispatchRaw(CommandRequestDTO $request): CommandReplyDTO
    {
        $previousRouter = Hilos::$sr;
        Hilos::$sr = new ContactsTestCommandsSignalRouter();
        Hilos::$sr->dbSyncBroadcastEnabled = false;
        try {
            new ContactsLibraryAgent()->onSignalCommand($request, 'cli', $request->command);
            self::assertFalse(Database::hasOpenTransactions(), 'Command must leave no open transaction');

            $signal = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($signal);
            self::assertSame(SignalTypeConstants::COMMAND_REPLY, $signal->signalType->getType());
            self::assertInstanceOf(CommandReplyDTO::class, $signal->data);
            self::assertSame($request->correlationId, $signal->data->correlationId);
            self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'A command replies exactly once');

            return $signal->data;
        } finally {
            Hilos::$sr = $previousRouter;
        }
    }

    /** @return list<array<string, mixed>> Persisted blocks in id order */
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

    /** @return list<array<string, mixed>> Persisted contacts in id order */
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

    /** @return ContactsTestCommandsDbContext Fresh framework DB context */
    private static function configuredContext(): ContactsTestCommandsDbContext
    {
        $context = new ContactsTestCommandsDbContext();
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
     * @param bool $down Drop when true, create when false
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
final class ContactsTestCommandsDbContext extends HilosDbContext
{
}

/** Minimal facade registering ContactsLibraryAgent so SignalRouter resolves command DTO routes. */
abstract class ContactsTestCommandsHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::CONTACTS];

    public const array AGENTS = [
        ContactsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
    ];
}

/** SignalRouter bound to ContactsTestCommandsHilos so createCommandPayloadDTO() resolves ContactsLibraryAgent DTOs. */
final class ContactsTestCommandsSignalRouter extends SignalRouter
{
    /** @return class-string<Hilos> Test facade declaring ContactsLibraryAgent */
    protected function hilosClass(): string
    {
        return ContactsTestCommandsHilos::class;
    }
}

/** Records announced SourceChange facts and watches for open transactions during reactions. */
final class ContactsCommandsChangeRecorder implements SourceChangeSubscriberInterface
{
    /** @var list<SourceChange> */
    public array $changes = [];

    public bool $sawOpenTransaction = false;

    /**
     * @param SourceChange $change Announced mutation fact
     * @param SourceChangeProvenance $provenance Authorship provenance (unused)
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        $this->changes[] = $change;
        $this->sawOpenTransaction = $this->sawOpenTransaction || Database::hasOpenTransactions();
    }
}
