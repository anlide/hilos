<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Contacts;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Contacts\DTO\ContactsContactVisibilitySetSignalData;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Pages\Contacts\DTO\HilosContactsContactVisibilitySetActionDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContactsContactVisibilitySetDTOTest extends TestCase
{
    private const array CONTACT = ['id' => 7, 'visible' => false];

    private const array HANDOVER = [
        'replySignal' => HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
        'acceptKey' => 'contact-visibility-admin',
        'requestId' => 'contact-hide',
        'action' => HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET,
        'successMessage' => null,
    ];

    public function testBrowserDtoPreservesRawAndWrappedBooleans(): void
    {
        foreach ([self::CONTACT, array_replace(self::CONTACT, ['visible' => true])] as $payload) {
            foreach ([$payload, [SignalPayloadConstants::FIELD_DATA => $payload]] as $input) {
                $dto = HilosContactsContactVisibilitySetActionDTO::fromArray($input);
                self::assertSame($payload, $dto->toArray());
                self::assertSame(HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET, $dto->getAction());
            }
        }
        self::assertSame([], HilosContactsContactVisibilitySetActionDTO::SECRET_FIELDS);
    }

    public function testAgentDtoRoundTripsTrackedAndExplicitlyUntrackedRequests(): void
    {
        $tracked = self::CONTACT + self::HANDOVER;
        $untracked = array_replace($tracked, ['requestId' => null]);
        foreach ([$tracked, $untracked] as $payload) {
            $dto = ContactsContactVisibilitySetSignalData::fromArray($payload);
            self::assertInstanceOf(HandoverAskInterface::class, $dto);
            self::assertSame($payload, $dto->toArray());
            self::assertSame($payload, ContactsContactVisibilitySetSignalData::fromJson($dto->toJson())->toArray());
        }
    }

    /** @return iterable<string, array{class-string, array<string, mixed>}> Malformed browser and internal payloads */
    public static function invalidPayloads(): iterable
    {
        foreach ([
            HilosContactsContactVisibilitySetActionDTO::class => self::CONTACT,
            ContactsContactVisibilitySetSignalData::class => self::CONTACT + self::HANDOVER,
        ] as $dto => $valid) {
            foreach (array_keys($valid) as $key) {
                $missing = $valid;
                unset($missing[$key]);
                yield "{$dto} missing {$key}" => [$dto, $missing];
            }
            foreach ([0, -1, '7', 7.0, true] as $index => $id) {
                yield "{$dto} invalid id {$index}" => [$dto, array_replace($valid, ['id' => $id])];
            }
            foreach ([null, 'false', 0, 1] as $index => $visible) {
                yield "{$dto} invalid visible {$index}" => [$dto, array_replace($valid, ['visible' => $visible])];
            }
        }
        foreach (array_keys(self::HANDOVER) as $key) {
            yield "non-string {$key}" => [
                ContactsContactVisibilitySetSignalData::class,
                array_replace(self::CONTACT + self::HANDOVER, [$key => 7]),
            ];
        }
        yield 'non-object browser wrapper' => [
            HilosContactsContactVisibilitySetActionDTO::class,
            [SignalPayloadConstants::FIELD_DATA => null],
        ];
    }

    /**
     * @param class-string<HilosContactsContactVisibilitySetActionDTO|ContactsContactVisibilitySetSignalData> $dto DTO under test
     * @param array<string, mixed> $payload Invalid input
     */
    #[DataProvider('invalidPayloads')]
    public function testMissingFieldsWrongTypesAndNonPositiveIdsAreRefused(string $dto, array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        $dto::fromArray($payload);
    }
}
