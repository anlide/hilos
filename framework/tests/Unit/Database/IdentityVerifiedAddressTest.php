<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database;

use Hilos\Database\Entity\Item\Identity as EntityIdentity;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Object\Collection\Identities as ObjectIdentities;
use Hilos\Database\Object\Item\Identity as ObjectIdentity;
use Hilos\Database\View\Item\Identity as ViewIdentity;
use PHPUnit\Framework\TestCase;

/** The address a person is reached at, chosen among rows already read, whether they are entities or View items. */
final class IdentityVerifiedAddressTest extends TestCase
{
    /**
     * Of two verified addresses the lowest id is chosen in either order; an unverified row and one of
     * another kind have lower ids and are passed over.
     */
    public function testTheVerifiedAddressWithTheLowestIdIsChosenInAnyOrder(): void
    {
        $this->assertAddresses('fourth@example.test', '+15550000005', [
            $this->identity(9, IdentityType::MAGIC_LINK, 'ninth@example.test', true),
            $this->identity(8, IdentityType::SMS, '+15550000008', true),
            $this->identity(5, IdentityType::SMS, '+15550000005', true),
            $this->identity(4, IdentityType::PASSWORD, 'fourth@example.test', true),
            $this->identity(3, IdentityType::SMS, '+15550000003', false),
            $this->identity(2, IdentityType::MAGIC_LINK, 'second@example.test', false),
            $this->identity(1, IdentityType::OAUTH, 'vendor:subject', true),
        ]);
    }

    /** Both kinds of email row are an address: here the link has the lowest id. */
    public function testAMagicLinkCarriesAnEmailAsAPasswordDoes(): void
    {
        $this->assertAddresses('second@example.test', null, [
            $this->identity(6, IdentityType::PASSWORD, 'sixth@example.test', true),
            $this->identity(2, IdentityType::MAGIC_LINK, 'second@example.test', true),
        ]);
    }

    /** A row not saved yet has no id to compare, so it is never the address. */
    public function testARowWithoutAnIdIsPassedOver(): void
    {
        $this->assertAddresses('seventh@example.test', null, [
            $this->identity(null, IdentityType::PASSWORD, 'unsaved@example.test', true),
            $this->identity(7, IdentityType::PASSWORD, 'seventh@example.test', true),
        ]);
    }

    public function testAPersonWithoutAVerifiedAddressHasNone(): void
    {
        $this->assertAddresses(null, null, []);
        $this->assertAddresses(null, null, [
            $this->identity(1, IdentityType::PASSWORD, 'first@example.test', false),
            $this->identity(2, IdentityType::SMS, '+15550000002', false),
            $this->identity(3, IdentityType::OAUTH, 'vendor:subject', true),
        ]);
    }

    /**
     * @param ?string $email Email expected of the rows
     * @param ?string $phone Number expected of the rows
     * @param list<EntityIdentity> $entities Rows of one person
     */
    private function assertAddresses(?string $email, ?string $phone, array $entities): void
    {
        $views = array_map(
            static fn (EntityIdentity $entity): ViewIdentity => new ViewIdentity(ObjectIdentity::fromEntity($entity)),
            $entities,
        );
        foreach ([$entities, array_reverse($entities), $views, array_reverse($views)] as $rows) {
            self::assertSame($email, ObjectIdentities::verifiedEmailAmong($rows));
            self::assertSame($phone, ObjectIdentities::verifiedSmsAmong($rows));
        }
    }

    /**
     * @param ?int $id Row id, or null for a row not saved yet
     * @param string $type Identity type
     * @param string $identifier Address or handle the row carries
     * @param bool $verified Whether the person proved it
     * @return EntityIdentity Row as the database hands it over
     */
    private function identity(?int $id, string $type, string $identifier, bool $verified): EntityIdentity
    {
        $entity = new EntityIdentity();
        $entity->id = $id;
        $entity->user_id = 41;
        $entity->type = $type;
        $entity->identifier = $identifier;
        $entity->verified = $verified;

        return $entity;
    }
}
