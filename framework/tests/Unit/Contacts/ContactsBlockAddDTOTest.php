<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Contacts;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Contacts\DTO\ContactsBlockAddSignalData;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockAddActionDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/** Strict browser input and complete worker transport for adding a contact block. */
final class ContactsBlockAddDTOTest extends TestCase
{
    public function testRawAndWrappedActionPreserveTitleAndOptionalDescription(): void
    {
        $withDescription = ['title' => '  Support desk  ', 'description' => '  Direct lines for the team.  '];
        foreach ([$withDescription, ['data' => $withDescription, 'requestId' => 'outside']] as $input) {
            $dto = HilosContactsBlockAddActionDTO::fromArray($input);
            self::assertSame($withDescription, $dto->toArray());
            self::assertSame(HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD, $dto->getAction());
            self::assertSame($withDescription, HilosContactsBlockAddActionDTO::fromJson($dto->toJson())->toArray());
        }

        $withNullDescription = ['title' => 'Support', 'description' => null];
        foreach ([$withNullDescription, ['data' => $withNullDescription], ['title' => 'Support'], ['data' => ['title' => 'Support']]] as $input) {
            $dto = HilosContactsBlockAddActionDTO::fromArray($input);
            self::assertSame($withNullDescription, $dto->toArray());
            self::assertSame($withNullDescription, HilosContactsBlockAddActionDTO::fromJson($dto->toJson())->toArray());
        }

        self::assertSame([], HilosContactsBlockAddActionDTO::SECRET_FIELDS);
        self::assertSame(
            ['title' => '', 'description' => ''],
            HilosContactsBlockAddActionDTO::fromArray(['title' => '', 'description' => ''])->toArray(),
        );
    }

    /** @return iterable<string, array{array<string, mixed>}> Missing and mistyped browser fields */
    public static function invalidActions(): iterable
    {
        yield 'missing title' => [['description' => 'Direct lines']];
        yield 'empty object' => [[]];
        foreach ([null, 1, 1.5, true, [], new stdClass()] as $index => $value) {
            yield 'title' . $index => [['title' => $value, 'description' => 'Direct lines']];
        }
        foreach ([1, 1.5, true, [], new stdClass()] as $index => $value) {
            yield 'description' . $index => [['title' => 'Support', 'description' => $value]];
        }
        foreach (['bad', 1, false] as $index => $value) {
            yield 'wrapper' . $index => [['data' => $value]];
        }
    }

    /** @param array<string, mixed> $payload Invalid browser body */
    #[DataProvider('invalidActions')]
    public function testActionRejectsMissingAndMistypedInput(array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        HilosContactsBlockAddActionDTO::fromArray($payload);
    }

    public function testInternalRoundtripCarriesCorrelationAndExplicitNulls(): void
    {
        foreach ([null, 'Direct lines for the team.'] as $description) {
            foreach ([null, 'request-1', str_repeat('я', 128)] as $requestId) {
                foreach ([null, 'Contact block added.'] as $message) {
                    $payload = self::askPayload($description, $requestId, $message);
                    $dto = ContactsBlockAddSignalData::fromArray($payload);
                    self::assertInstanceOf(HandoverAskInterface::class, $dto);
                    self::assertSame($payload, $dto->toArray());
                    self::assertSame($payload, ContactsBlockAddSignalData::fromJson($dto->toJson())->toArray());
                }
            }
        }
        self::assertSame(HilosContactsBlockAddActionDTO::title, ContactsBlockAddSignalData::title);
        self::assertSame(HilosContactsBlockAddActionDTO::description, ContactsBlockAddSignalData::description);
    }

    /** @return iterable<string, array{array<string, mixed>}> Incomplete and invalid transport frames */
    public static function invalidAsks(): iterable
    {
        $valid = self::askPayload(null, null, null);
        foreach ($valid as $key => $_value) {
            $missing = $valid;
            unset($missing[$key]);
            yield 'missing ' . $key => [$missing];
            foreach ([1, false, []] as $index => $value) {
                yield $key . $index => [array_replace($valid, [$key => $value])];
            }
            if (!in_array($key, ['description', 'requestId', 'successMessage'], true)) {
                yield 'null ' . $key => [array_replace($valid, [$key => null])];
            }
        }
        foreach (['replySignal', 'acceptKey', 'action'] as $key) {
            yield 'empty ' . $key => [array_replace($valid, [$key => '  '])];
        }
        yield 'long correlation' => [array_replace($valid, ['requestId' => str_repeat('я', 129)])];
        yield 'invalid UTF-8 correlation' => [array_replace($valid, ['requestId' => "\xFF"])];
    }

    /** @param array<string, mixed> $payload Invalid internal body */
    #[DataProvider('invalidAsks')]
    public function testInternalAskRejectsMissingAndMistypedTransport(array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        ContactsBlockAddSignalData::fromArray($payload);
    }

    /**
     * @param ?string $description Optional block description or explicit null
     * @param ?string $requestId Correlation or explicit null
     * @param ?string $message Success sentence or explicit null
     * @return array<string, mixed> Complete internal frame
     */
    private static function askPayload(?string $description, ?string $requestId, ?string $message): array
    {
        return [
            'title' => '  Support  ',
            'description' => $description,
            'replySignal' => HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            'acceptKey' => 'connection',
            'requestId' => $requestId,
            'action' => HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD,
            'successMessage' => $message,
        ];
    }
}
