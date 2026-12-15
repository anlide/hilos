<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Contacts;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Contacts\DTO\ContactsContactUpdateSignalData;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Pages\Contacts\DTO\HilosContactsContactUpdateActionDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContactsContactUpdateDTOTest extends TestCase
{
    /** @var array<string, int|string|null> Contact values with significant whitespace and a cleared label */
    private const array CONTACT = [
        'id' => 7,
        'blockId' => 3,
        'type' => 'email',
        'value' => '  new@example.com  ',
        'label' => null,
        'expectedBlockId' => 4,
        'expectedType' => 'email',
        'expectedValue' => '  saved@example.com  ',
        'expectedLabel' => '  Support  ',
    ];

    /** @var array<string, string|null> Handover correlation and reply */
    private const array HANDOVER = [
        'replySignal' => HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
        'acceptKey' => 'contact-update-admin',
        'requestId' => 'contact-edit',
        'action' => HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE,
        'successMessage' => 'Contact saved.',
    ];

    public function testBrowserDtoPreservesRawAndWrappedFieldsIncludingExplicitNulls(): void
    {
        $withoutStoredLabel = array_replace(self::CONTACT, ['label' => '  Team  ', 'expectedLabel' => null]);
        foreach ([self::CONTACT, $withoutStoredLabel] as $payload) {
            foreach ([$payload, [SignalPayloadConstants::FIELD_DATA => $payload]] as $input) {
                $dto = HilosContactsContactUpdateActionDTO::fromArray($input);
                self::assertSame($payload, $dto->toArray());
                self::assertSame(HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE, $dto->getAction());
                self::assertSame($payload, HilosContactsContactUpdateActionDTO::fromJson($dto->toJson())->toArray());
            }
        }
        self::assertSame([], HilosContactsContactUpdateActionDTO::SECRET_FIELDS);
    }

    public function testAgentDtoRoundTripsTheSnapshotAndHandoverWithoutCoercion(): void
    {
        $tracked = self::CONTACT + self::HANDOVER;
        $untracked = array_replace($tracked, ['expectedLabel' => null, 'requestId' => null, 'successMessage' => null]);
        foreach ([$tracked, $untracked] as $payload) {
            $dto = ContactsContactUpdateSignalData::fromArray($payload);
            self::assertInstanceOf(HandoverAskInterface::class, $dto);
            self::assertSame($payload, $dto->toArray());
            self::assertSame($payload, ContactsContactUpdateSignalData::fromJson($dto->toJson())->toArray());
        }
    }

    /** @return iterable<string, array{class-string, array<string, mixed>}> Malformed browser and internal payloads */
    public static function invalidPayloads(): iterable
    {
        $browser = HilosContactsContactUpdateActionDTO::class;
        foreach ([
            $browser => self::CONTACT,
            ContactsContactUpdateSignalData::class => self::CONTACT + self::HANDOVER,
        ] as $dto => $valid) {
            foreach (array_keys($valid) as $key) {
                $missing = $valid;
                unset($missing[$key]);
                yield "{$dto} missing {$key}" => [$dto, $missing];
                yield "{$dto} mistyped {$key}" => [$dto, array_replace($valid, [$key => false])];
            }
            foreach (['id', 'blockId', 'expectedBlockId'] as $key) {
                foreach ([0, -1, '7', 7.0] as $index => $value) {
                    yield "{$dto} {$key} {$index}" => [$dto, array_replace($valid, [$key => $value])];
                }
            }
        }
        yield 'non-object browser wrapper' => [$browser, [SignalPayloadConstants::FIELD_DATA => null]];
        $missingLabel = self::CONTACT;
        unset($missingLabel['label']);
        yield 'missing wrapped nullable field' => [$browser, [SignalPayloadConstants::FIELD_DATA => $missingLabel]];
    }

    /**
     * @param class-string<HilosContactsContactUpdateActionDTO|ContactsContactUpdateSignalData> $dto DTO under test
     * @param array<string, mixed> $payload Invalid input
     */
    #[DataProvider('invalidPayloads')]
    public function testMissingFieldsWrongTypesAndNonPositiveIdsAreRefused(string $dto, array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        $dto::fromArray($payload);
    }
}
