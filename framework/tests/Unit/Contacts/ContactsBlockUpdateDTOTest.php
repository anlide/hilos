<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Contacts;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Contacts\DTO\ContactsBlockUpdateSignalData;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockUpdateActionDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/** Browser input and worker transport for a contact block edit. */
final class ContactsBlockUpdateDTOTest extends TestCase
{
    public function testRawAndWrappedActionPreserveReplacementAndExpectedPair(): void
    {
        $payload = [
            HilosContactsBlockUpdateActionDTO::id => 7,
            HilosContactsBlockUpdateActionDTO::title => '  Support  ',
            HilosContactsBlockUpdateActionDTO::description => '  Direct lines  ',
            HilosContactsBlockUpdateActionDTO::expectedTitle => 'General',
            HilosContactsBlockUpdateActionDTO::expectedDescription => 'Main desk',
        ];
        foreach ([$payload, ['data' => $payload, 'requestId' => 'outside']] as $input) {
            $dto = HilosContactsBlockUpdateActionDTO::fromArray($input);
            self::assertSame($payload, $dto->toArray());
            self::assertSame(HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE, $dto->getAction());
            self::assertSame($payload, HilosContactsBlockUpdateActionDTO::fromJson($dto->toJson())->toArray());
        }
        self::assertSame([], HilosContactsBlockUpdateActionDTO::SECRET_FIELDS);

        $cleared = [
            HilosContactsBlockUpdateActionDTO::id => 1,
            HilosContactsBlockUpdateActionDTO::title => '',
            HilosContactsBlockUpdateActionDTO::description => null,
            HilosContactsBlockUpdateActionDTO::expectedTitle => '',
            HilosContactsBlockUpdateActionDTO::expectedDescription => null,
        ];
        self::assertSame($cleared, HilosContactsBlockUpdateActionDTO::fromArray($cleared)->toArray());
    }

    /** @return iterable<string, array{array<string, mixed>}> Missing, mistyped and non-positive browser inputs */
    public static function invalidActions(): iterable
    {
        $valid = [
            'id' => 7,
            'title' => 'Support',
            'description' => 'Direct lines',
            'expectedTitle' => 'General',
            'expectedDescription' => 'Main desk',
        ];
        foreach (array_keys($valid) as $key) {
            $missing = $valid;
            unset($missing[$key]);
            yield 'missing ' . $key => [$missing];
        }
        foreach ([null, '7', 7.0, true, false, 0, -1, [], new stdClass()] as $index => $value) {
            yield 'id ' . $index => [array_replace($valid, ['id' => $value])];
        }
        foreach (['title', 'expectedTitle'] as $key) {
            foreach ([null, 1, 1.5, true, false, [], new stdClass()] as $index => $value) {
                yield $key . ' ' . $index => [array_replace($valid, [$key => $value])];
            }
        }
        foreach (['description', 'expectedDescription'] as $key) {
            foreach ([1, 1.5, true, false, [], new stdClass()] as $index => $value) {
                yield $key . ' ' . $index => [array_replace($valid, [$key => $value])];
            }
        }
        foreach ([null, 'bad', 1, 1.5, false, true, new stdClass()] as $index => $value) {
            yield 'wrapper ' . $index => [['data' => $value]];
        }
        yield 'empty wrapper' => [['data' => []]];
    }

    /** @param array<string, mixed> $payload Invalid browser body */
    #[DataProvider('invalidActions')]
    public function testActionRejectsMissingMistypedAndNonPositiveId(array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        HilosContactsBlockUpdateActionDTO::fromArray($payload);
    }

    public function testInternalRoundtripCarriesCorrelationAndExplicitNulls(): void
    {
        foreach ([null, 'request-1', str_repeat('я', 128)] as $requestId) {
            foreach ([null, 'Contact block saved.'] as $message) {
                $payload = self::askPayload($requestId, $message, 'Support', 'Direct lines', 'General', 'Main desk');
                $dto = ContactsBlockUpdateSignalData::fromArray($payload);
                self::assertInstanceOf(HandoverAskInterface::class, $dto);
                self::assertSame($payload, $dto->toArray());
                self::assertSame($payload, ContactsBlockUpdateSignalData::fromJson($dto->toJson())->toArray());
            }
        }

        $cleared = self::askPayload(null, null, '', null, '', null);
        self::assertSame($cleared, ContactsBlockUpdateSignalData::fromArray($cleared)->toArray());
        self::assertSame(HilosContactsBlockUpdateActionDTO::id, ContactsBlockUpdateSignalData::id);
        self::assertSame(HilosContactsBlockUpdateActionDTO::title, ContactsBlockUpdateSignalData::title);
        self::assertSame(HilosContactsBlockUpdateActionDTO::description, ContactsBlockUpdateSignalData::description);
        self::assertSame(HilosContactsBlockUpdateActionDTO::expectedTitle, ContactsBlockUpdateSignalData::expectedTitle);
        self::assertSame(
            HilosContactsBlockUpdateActionDTO::expectedDescription,
            ContactsBlockUpdateSignalData::expectedDescription,
        );
    }

    /** @return iterable<string, array{array<string, mixed>}> Incomplete and invalid transport frames */
    public static function invalidAsks(): iterable
    {
        $valid = self::askPayload(null, null, 'Support', 'Direct lines', 'General', 'Main desk');
        foreach (array_keys($valid) as $key) {
            $missing = $valid;
            unset($missing[$key]);
            yield 'missing ' . $key => [$missing];
        }
        foreach ([null, '7', 7.0, true, false, 0, -1, []] as $index => $value) {
            yield 'id ' . $index => [array_replace($valid, ['id' => $value])];
        }
        foreach (['title', 'expectedTitle', 'replySignal', 'acceptKey', 'action'] as $key) {
            foreach ([1, 1.5, true, false, []] as $index => $value) {
                yield $key . ' ' . $index => [array_replace($valid, [$key => $value])];
            }
        }
        foreach (['description', 'expectedDescription'] as $key) {
            foreach ([1, 1.5, true, false, []] as $index => $value) {
                yield $key . ' ' . $index => [array_replace($valid, [$key => $value])];
            }
        }
        foreach (['replySignal', 'acceptKey', 'action'] as $key) {
            yield 'empty ' . $key => [array_replace($valid, [$key => '  '])];
            yield 'null ' . $key => [array_replace($valid, [$key => null])];
        }
        yield 'long correlation' => [array_replace($valid, ['requestId' => str_repeat('я', 129)])];
        yield 'invalid UTF-8 correlation' => [array_replace($valid, ['requestId' => "\xFF"])];
    }

    /** @param array<string, mixed> $payload Invalid internal body */
    #[DataProvider('invalidAsks')]
    public function testInternalAskRejectsMissingMistypedAndNonPositiveId(array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        ContactsBlockUpdateSignalData::fromArray($payload);
    }

    /**
     * @return array<string, mixed> One complete internal ask
     */
    private static function askPayload(
        ?string $requestId,
        ?string $successMessage,
        string $title,
        ?string $description,
        string $expectedTitle,
        ?string $expectedDescription,
    ): array {
        return [
            ContactsBlockUpdateSignalData::id => 7,
            ContactsBlockUpdateSignalData::title => $title,
            ContactsBlockUpdateSignalData::description => $description,
            ContactsBlockUpdateSignalData::expectedTitle => $expectedTitle,
            ContactsBlockUpdateSignalData::expectedDescription => $expectedDescription,
            ContactsBlockUpdateSignalData::replySignal => HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            ContactsBlockUpdateSignalData::acceptKey => 'contacts-block-update-admin',
            ContactsBlockUpdateSignalData::requestId => $requestId,
            ContactsBlockUpdateSignalData::action => HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE,
            ContactsBlockUpdateSignalData::successMessage => $successMessage,
        ];
    }
}
