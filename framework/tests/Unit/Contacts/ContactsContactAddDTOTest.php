<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Contacts;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Contacts\DTO\ContactsContactAddSignalData;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Pages\Contacts\DTO\HilosContactAddActionDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/** Strict browser input and complete worker transport for contact creation, without duplicating ORM validation. */
final class ContactsContactAddDTOTest extends TestCase
{
    public function testRawAndWrappedActionPreserveInputWithStringNullAndOmittedLabel(): void
    {
        $withLabel = ['blockId' => 3, 'type' => 'email', 'label' => '  Support  ', 'value' => '  support@example.com  '];
        foreach ([$withLabel, ['data' => $withLabel, 'requestId' => 'outside']] as $input) {
            $dto = HilosContactAddActionDTO::fromArray($input);
            self::assertSame($withLabel, $dto->toArray());
            self::assertSame(HilosSignalConstants::HILOS_CONTACT_ADD, $dto->getAction());
            self::assertSame($withLabel, HilosContactAddActionDTO::fromJson($dto->toJson())->toArray());
        }

        $withNullLabel = ['blockId' => 2, 'type' => 'github', 'label' => null, 'value' => 'octocat'];
        self::assertSame($withNullLabel, HilosContactAddActionDTO::fromArray($withNullLabel)->toArray());

        $withoutLabel = ['blockId' => 2, 'type' => 'github', 'value' => 'octocat'];
        self::assertSame($withNullLabel, HilosContactAddActionDTO::fromArray($withoutLabel)->toArray());

        $rawUnvalidated = ['blockId' => 0, 'type' => '', 'label' => '', 'value' => ''];
        self::assertSame($rawUnvalidated, HilosContactAddActionDTO::fromArray($rawUnvalidated)->toArray());
        self::assertSame([], HilosContactAddActionDTO::SECRET_FIELDS);
    }

    /** @return iterable<string, array{array<string, mixed>}> Missing and mistyped browser fields */
    public static function invalidActions(): iterable
    {
        $valid = ['blockId' => 1, 'type' => 'email', 'label' => 'Support', 'value' => 'support@example.com'];

        foreach (['blockId', 'type', 'value'] as $requiredKey) {
            $missing = $valid;
            unset($missing[$requiredKey]);
            yield 'missing ' . $requiredKey => [$missing];
        }

        foreach ([null, '1', 1.5, true, [], new stdClass()] as $index => $value) {
            yield 'blockId ' . $index => [array_replace($valid, ['blockId' => $value])];
        }

        foreach (['type', 'value'] as $key) {
            foreach ([null, 1, 1.5, true, [], new stdClass()] as $index => $value) {
                yield $key . ' ' . $index => [array_replace($valid, [$key => $value])];
            }
        }

        foreach ([1, 1.5, true, [], new stdClass()] as $index => $value) {
            yield 'label ' . $index => [array_replace($valid, ['label' => $value])];
        }

        foreach (['bad', 1, false] as $index => $value) {
            yield 'wrapper ' . $index => [['data' => $value]];
        }
    }

    /** @param array<string, mixed> $payload Invalid browser body */
    #[DataProvider('invalidActions')]
    public function testActionRejectsMissingAndMistypedInput(array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        HilosContactAddActionDTO::fromArray($payload);
    }

    public function testInternalRoundtripCarriesCorrelationAndExplicitNulls(): void
    {
        foreach ([null, 'Support'] as $label) {
            foreach ([null, 'request-1', str_repeat('я', 128)] as $requestId) {
                foreach ([null, 'Contact added.'] as $message) {
                    $payload = self::askPayload($label, $requestId, $message);
                    $dto = ContactsContactAddSignalData::fromArray($payload);
                    self::assertInstanceOf(HandoverAskInterface::class, $dto);
                    self::assertSame($payload, $dto->toArray());
                    self::assertSame($payload, ContactsContactAddSignalData::fromJson($dto->toJson())->toArray());
                }
            }
        }

        self::assertSame(HilosContactAddActionDTO::blockId, ContactsContactAddSignalData::blockId);
        self::assertSame(HilosContactAddActionDTO::type, ContactsContactAddSignalData::type);
        self::assertSame(HilosContactAddActionDTO::label, ContactsContactAddSignalData::label);
        self::assertSame(HilosContactAddActionDTO::value, ContactsContactAddSignalData::value);
    }

    /** @return iterable<string, array{array<string, mixed>}> Incomplete and invalid transport frames */
    public static function invalidAsks(): iterable
    {
        $valid = self::askPayload(null, null, null);
        foreach ($valid as $key => $_value) {
            $missing = $valid;
            unset($missing[$key]);
            yield 'missing ' . $key => [$missing];

            $badValues = $key === 'blockId' ? ['1', 1.5, false, []] : [1, false, []];
            foreach ($badValues as $index => $value) {
                yield $key . ' ' . $index => [array_replace($valid, [$key => $value])];
            }

            if (!in_array($key, ['label', 'requestId', 'successMessage'], true)) {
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
        ContactsContactAddSignalData::fromArray($payload);
    }

    /**
     * @param ?string $label Optional label or explicit null
     * @param ?string $requestId Correlation or explicit null
     * @param ?string $message Success sentence or explicit null
     * @return array<string, mixed> Complete internal frame
     */
    private static function askPayload(?string $label, ?string $requestId, ?string $message): array
    {
        return [
            'blockId' => 1,
            'type' => 'email',
            'label' => $label,
            'value' => 'support@example.com',
            'replySignal' => HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            'acceptKey' => 'connection',
            'requestId' => $requestId,
            'action' => HilosSignalConstants::HILOS_CONTACT_ADD,
            'successMessage' => $message,
        ];
    }
}
