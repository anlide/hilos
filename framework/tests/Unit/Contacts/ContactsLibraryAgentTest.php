<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Contacts;

use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Contacts\ContactsTestCommandConstants;
use Hilos\Contacts\DTO\ContactsBlockAddSignalData;
use Hilos\Contacts\DTO\ContactsBlockDeleteSignalData;
use Hilos\Contacts\DTO\ContactsContactAddSignalData;
use Hilos\Contacts\DTO\ContactsContactDeleteSignalData;
use Hilos\Contacts\DTO\ContactsTestBlockClearCommandData;
use Hilos\Contacts\DTO\ContactsTestBlockCreateCommandData;
use Hilos\Contacts\DTO\ContactsTestContactClearCommandData;
use Hilos\Contacts\DTO\ContactsTestContactCreateCommandData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Agent\Config\AgentCommandConfigKey;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Topology\AgentCommandRouteRegistry;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;
use PHPUnit\Framework\TestCase;

/**
 * Ownership and process boundary of the contacts library agent pair.
 */
final class ContactsLibraryAgentTest extends TestCase
{
    public function testTheLibraryClaimsBothContactsTablesWholeAndForEveryOperation(): void
    {
        self::assertSame(
            [
                HilosDbContext::contactBlocks => TruthSourceOperation::ALL,
                HilosDbContext::contacts => TruthSourceOperation::ALL,
            ],
            ContactsLibraryAgent::OWNS_DB,
        );

        $claims = OwnershipDeclaration::dbCollectionsOf(ContactsLibraryAgent::class);

        self::assertSame([HilosDbContext::contactBlocks, HilosDbContext::contacts], array_keys($claims));
        self::assertTrue($claims[HilosDbContext::contactBlocks]->isComplete());
        self::assertTrue($claims[HilosDbContext::contacts]->isComplete());
    }

    public function testTheClaimIsNeitherByRowsNorBySetNorInTheRuntime(): void
    {
        self::assertSame([], OwnershipDeclaration::dbRowCollectionsOf(ContactsLibraryAgent::class));
        self::assertSame([], OwnershipDeclaration::dbSetCollectionsOf(ContactsLibraryAgent::class));
        self::assertSame([], OwnershipDeclaration::rtCollectionsOf(ContactsLibraryAgent::class));
        self::assertSame([], OwnershipDeclaration::rtRowCollectionsOf(ContactsLibraryAgent::class));
        self::assertSame([], OwnershipDeclaration::rtSetCollectionsOf(ContactsLibraryAgent::class));
        self::assertSame([], ContactsLibraryAgent::READS_DB);
        self::assertSame([], ContactsLibraryAgent::READS_RT);
    }

    public function testAgentDeclaresWriteSignalsAndExposesNoDirectClientActions(): void
    {
        self::assertSame([
            HilosSignalConstants::CONTACTS_BLOCK_ADD => ContactsBlockAddSignalData::class,
            HilosSignalConstants::CONTACTS_BLOCK_DELETE => ContactsBlockDeleteSignalData::class,
            HilosSignalConstants::CONTACTS_CONTACT_ADD => ContactsContactAddSignalData::class,
            HilosSignalConstants::CONTACTS_CONTACT_DELETE => ContactsContactDeleteSignalData::class,
        ], ContactsLibraryAgent::AGENT_SIGNALS);
        self::assertSame([], ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertSame([], ContactsLibraryAgent::AUTH_ACTIONS);
    }

    public function testOnSignalAgentRefusesWrongPayloadAndUnknownSignalName(): void
    {
        $agent = new ContactsLibraryAgent();

        foreach ([
            HilosSignalConstants::CONTACTS_BLOCK_ADD,
            HilosSignalConstants::CONTACTS_CONTACT_ADD,
            HilosSignalConstants::CONTACTS_CONTACT_DELETE,
        ] as $signal) {
            try {
                $agent->onSignalAgent(new AgentSignalData(new SignalData([])), 'sender', $signal);
                self::fail("Expected InvalidAgentSignalPayloadException for {$signal} with wrong inner DTO.");
            } catch (InvalidAgentSignalPayloadException) {
                self::assertTrue(true);
            }
        }

        $this->expectException(AgentUnknownSignalException::class);
        $agent->onSignalAgent(new AgentSignalData(new SignalData([])), 'sender', 'contacts_unknown_signal');
    }

    public function testContactsContactDeleteSignalDataRoundTripsAndValidatesFields(): void
    {
        $dto = new ContactsContactDeleteSignalData(
            id: 42,
            replySignal: HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            acceptKey: 'ak-contacts-1',
            requestId: 'req-42',
            action: HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE,
            successMessage: 'Contact deleted.',
        );

        $roundTripped = ContactsContactDeleteSignalData::fromArray($dto->toArray());
        self::assertSame($dto->toArray(), $roundTripped->toArray());

        $untracked = ContactsContactDeleteSignalData::fromArray(array_replace($dto->toArray(), [
            ContactsContactDeleteSignalData::requestId => null,
            ContactsContactDeleteSignalData::successMessage => null,
        ]));
        self::assertNull($untracked->requestId);
        self::assertNull($untracked->successMessage);

        foreach ([
            [ContactsContactDeleteSignalData::id => 0],
            [ContactsContactDeleteSignalData::id => -5],
            [ContactsContactDeleteSignalData::replySignal => '   '],
            [ContactsContactDeleteSignalData::acceptKey => ''],
            [ContactsContactDeleteSignalData::action => ''],
            [ContactsContactDeleteSignalData::requestId => str_repeat('a', ContactsContactDeleteSignalData::MAX_REQUEST_ID_LENGTH + 1)],
        ] as $override) {
            try {
                ContactsContactDeleteSignalData::fromArray(array_replace($dto->toArray(), $override));
                self::fail('Invalid handover ask fields must be refused.');
            } catch (InvalidFormatException) {
                self::assertTrue(true);
            }
        }
    }

    public function testAgentDeclaresContactsTestCommandsWithDtoAndIdentifierAddressContracts(): void
    {
        self::assertSame([
            CliCommands::CONTACTS_TEST_BLOCK_CREATE => ContactsTestBlockCreateCommandData::class,
            CliCommands::CONTACTS_TEST_BLOCK_CLEAR => [
                AgentCommandConfigKey::DTO => ContactsTestBlockClearCommandData::class,
                AgentCommandConfigKey::ADDRESS => [ContactsTestCommandConstants::FIELD_ID],
            ],
            CliCommands::CONTACTS_TEST_CONTACT_CREATE => [
                AgentCommandConfigKey::DTO => ContactsTestContactCreateCommandData::class,
                AgentCommandConfigKey::ADDRESS => [ContactsTestCommandConstants::FIELD_BLOCK_ID],
            ],
            CliCommands::CONTACTS_TEST_CONTACT_CLEAR => [
                AgentCommandConfigKey::DTO => ContactsTestContactClearCommandData::class,
                AgentCommandConfigKey::ADDRESS => [ContactsTestCommandConstants::FIELD_ID],
            ],
        ], ContactsLibraryAgent::AGENT_COMMANDS);

        $registry = [
            ContactsLibraryAgent::AGENT_TYPE => [
                AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            ],
        ];

        self::assertSame([
            CliCommands::CONTACTS_TEST_BLOCK_CREATE => HilosAgentType::HILOS_CONTACTS_LIBRARY,
            CliCommands::CONTACTS_TEST_BLOCK_CLEAR => HilosAgentType::HILOS_CONTACTS_LIBRARY,
            CliCommands::CONTACTS_TEST_CONTACT_CREATE => HilosAgentType::HILOS_CONTACTS_LIBRARY,
            CliCommands::CONTACTS_TEST_CONTACT_CLEAR => HilosAgentType::HILOS_CONTACTS_LIBRARY,
        ], AgentCommandRouteRegistry::routes($registry));

        self::assertSame([
            CliCommands::CONTACTS_TEST_BLOCK_CREATE => ContactsTestBlockCreateCommandData::class,
            CliCommands::CONTACTS_TEST_BLOCK_CLEAR => ContactsTestBlockClearCommandData::class,
            CliCommands::CONTACTS_TEST_CONTACT_CREATE => ContactsTestContactCreateCommandData::class,
            CliCommands::CONTACTS_TEST_CONTACT_CLEAR => ContactsTestContactClearCommandData::class,
        ], AgentCommandRouteRegistry::dtoRoutes($registry));

        self::assertSame([
            CliCommands::CONTACTS_TEST_BLOCK_CLEAR => [ContactsTestCommandConstants::FIELD_ID],
            CliCommands::CONTACTS_TEST_CONTACT_CREATE => [ContactsTestCommandConstants::FIELD_BLOCK_ID],
            CliCommands::CONTACTS_TEST_CONTACT_CLEAR => [ContactsTestCommandConstants::FIELD_ID],
        ], AgentCommandRouteRegistry::addressRoutes($registry));
    }

    public function testAgentAndDaemonShareTheContactsLibraryTypeAndIdleAllowance(): void
    {
        self::assertSame('hilos_contacts_library', HilosAgentType::HILOS_CONTACTS_LIBRARY);
        self::assertSame(HilosAgentType::HILOS_CONTACTS_LIBRARY, ContactsLibraryAgent::AGENT_TYPE);
        self::assertSame(HilosAgentType::HILOS_CONTACTS_LIBRARY, ContactsLibraryAgentDaemon::AGENT_TYPE);
        self::assertSame(600.0, new ContactsLibraryAgent()->getMaxIdleSleepSeconds());
    }

    public function testTheDaemonIsAMonopolisticUnindexedSingleton(): void
    {
        $daemon = new ContactsLibraryAgentDaemon();

        self::assertTrue($daemon->requiresMonopolisticProcess());
        self::assertNull($daemon->getIndex());
        self::assertSame(HilosAgentType::HILOS_CONTACTS_LIBRARY, $daemon->getType());
    }
}
