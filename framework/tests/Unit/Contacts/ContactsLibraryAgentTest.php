<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Contacts;

use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Contacts\ContactsTestCommandConstants;
use Hilos\Contacts\DTO\ContactsContactDeleteSignalData;
use Hilos\Contacts\DTO\ContactsTestBlockCreateCommandData;
use Hilos\Contacts\DTO\ContactsTestContactCreateCommandData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Agent\Config\AgentCommandConfigKey;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalData;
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

    /**
     * Contact writes reach the library through internal signals.
     */
    public function testAgentExposesNoDirectClientActions(): void
    {
        self::assertSame([], ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertSame([], ContactsLibraryAgent::AUTH_ACTIONS);
    }

    public function testOnSignalAgentRefusesWrongPayloadAndUnknownSignalName(): void
    {
        $agent = new ContactsLibraryAgent();

        foreach ([
            HilosSignalConstants::CONTACTS_BLOCK_ADD,
            HilosSignalConstants::CONTACTS_BLOCK_MOVE,
            HilosSignalConstants::CONTACTS_BLOCK_UPDATE,
            HilosSignalConstants::CONTACTS_CONTACT_ADD,
            HilosSignalConstants::CONTACTS_CONTACT_DELETE,
            HilosSignalConstants::CONTACTS_CONTACT_MOVE,
            HilosSignalConstants::CONTACTS_CONTACT_UPDATE,
            HilosSignalConstants::CONTACTS_CONTACT_VISIBILITY_SET,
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

    /**
     * Creating a contact addresses its existing block, while creating a block allocates its identifier.
     */
    public function testContactsCreateCommandsUseTheBlockAddressOnlyForTheContact(): void
    {
        self::assertSame(
            ContactsTestBlockCreateCommandData::class,
            ContactsLibraryAgent::AGENT_COMMANDS[CliCommands::CONTACTS_TEST_BLOCK_CREATE],
        );
        self::assertSame([
            AgentCommandConfigKey::DTO => ContactsTestContactCreateCommandData::class,
            AgentCommandConfigKey::ADDRESS => [ContactsTestCommandConstants::FIELD_BLOCK_ID],
        ], ContactsLibraryAgent::AGENT_COMMANDS[CliCommands::CONTACTS_TEST_CONTACT_CREATE]);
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
