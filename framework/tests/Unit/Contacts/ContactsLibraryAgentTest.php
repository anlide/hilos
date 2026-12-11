<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Contacts;

use Hilos\Constants\HilosAgentType;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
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

    public function testAgentExposesNoDirectSignalsOrClientActions(): void
    {
        self::assertSame([], ContactsLibraryAgent::AGENT_SIGNALS);
        self::assertSame([], ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertSame([], ContactsLibraryAgent::AUTH_ACTIONS);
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
