<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Contacts;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Contacts\ContactsMoveDirection;
use Hilos\Contacts\DTO\ContactsBlockMoveSignalData;
use Hilos\Contacts\DTO\ContactsContactMoveSignalData;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockMoveActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsContactMoveActionDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/** Strict browser input and worker transport of the block and contact ↑ / ↓ steps, and the direction they carry. */
final class ContactsMoveDTOTest extends TestCase
{
    public function testTheDirectionReadsItsTwoWireValuesAndRefusesAnyOther(): void
    {
        self::assertSame(['up', 'down'], array_map(
            static fn (ContactsMoveDirection $direction): string => $direction->value,
            ContactsMoveDirection::cases(),
        ));
        self::assertSame(ContactsMoveDirection::Up, ContactsMoveDirection::fromWire('up'));
        self::assertSame(ContactsMoveDirection::Down, ContactsMoveDirection::fromWire('down'));

        foreach (['', 'Up', 'DOWN', 'left', ' up'] as $value) {
            try {
                ContactsMoveDirection::fromWire($value);
                self::fail("Direction '{$value}' must be refused.");
            } catch (InvalidFormatException $failure) {
                self::assertSame('Direction must be up or down.', $failure->getMessage());
            }
        }
    }

    /** @return iterable<string, array{class-string<HilosContactsBlockMoveActionDTO|HilosContactsContactMoveActionDTO>, string}> */
    public static function actions(): iterable
    {
        yield 'block' => [HilosContactsBlockMoveActionDTO::class, HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE];
        yield 'contact' => [HilosContactsContactMoveActionDTO::class, HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE];
    }

    /**
     * @param class-string<HilosContactsBlockMoveActionDTO|HilosContactsContactMoveActionDTO> $class Action payload class
     * @param string $action Browser action name the class answers to
     */
    #[DataProvider('actions')]
    public function testActionReadsDirectAndWrappedDataAndHoldsTheDirection(string $class, string $action): void
    {
        self::assertSame([], $class::SECRET_FIELDS);
        foreach (['up' => ContactsMoveDirection::Up, 'down' => ContactsMoveDirection::Down] as $wire => $direction) {
            $payload = ['id' => 7, 'direction' => $wire];
            foreach ([$payload, ['data' => $payload, 'requestId' => 'outside']] as $input) {
                $dto = $class::fromArray($input);
                self::assertSame(7, $dto->id);
                self::assertSame($direction, $dto->direction);
                self::assertSame($action, $dto->getAction());
                self::assertSame($payload, $dto->toArray());
                self::assertSame($payload, $class::fromJson($dto->toJson())->toArray());
            }
        }
    }

    /** @return iterable<string, array{class-string<HilosContactsBlockMoveActionDTO|HilosContactsContactMoveActionDTO>, array<string, mixed>}> */
    public static function invalidActions(): iterable
    {
        $valid = ['id' => 7, 'direction' => 'down'];
        foreach (['block' => HilosContactsBlockMoveActionDTO::class, 'contact' => HilosContactsContactMoveActionDTO::class] as $name => $class) {
            foreach (array_keys($valid) as $key) {
                $missing = $valid;
                unset($missing[$key]);
                yield "{$name} missing {$key}" => [$class, $missing];
            }
            foreach ([null, '7', 7.0, true, 0, -1, []] as $index => $value) {
                yield "{$name} id {$index}" => [$class, array_replace($valid, ['id' => $value])];
            }
            foreach ([null, 1, true, '', 'left', 'Down', []] as $index => $value) {
                yield "{$name} direction {$index}" => [$class, array_replace($valid, ['direction' => $value])];
            }
            foreach ([null, 'bad', 1, new stdClass()] as $index => $value) {
                yield "{$name} wrapper {$index}" => [$class, array_replace($valid, ['data' => $value])];
            }
            yield "{$name} empty wrapper" => [$class, array_replace($valid, ['data' => []])];
        }
    }

    /**
     * @param class-string<HilosContactsBlockMoveActionDTO|HilosContactsContactMoveActionDTO> $class Action payload class
     * @param array<string, mixed> $payload Invalid browser body
     */
    #[DataProvider('invalidActions')]
    public function testActionRefusesMissingMistypedAndInvalidInput(string $class, array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        $class::fromArray($payload);
    }

    /** @return iterable<string, array{class-string<ContactsBlockMoveSignalData|ContactsContactMoveSignalData>, string}> */
    public static function asks(): iterable
    {
        yield 'block' => [ContactsBlockMoveSignalData::class, HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE];
        yield 'contact' => [ContactsContactMoveSignalData::class, HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE];
    }

    /**
     * @param class-string<ContactsBlockMoveSignalData|ContactsContactMoveSignalData> $class Internal ask class
     * @param string $action Initiating browser action name
     */
    #[DataProvider('asks')]
    public function testAskRoundTripsCorrelationAndExplicitNulls(string $class, string $action): void
    {
        foreach ([null, 'request-1', str_repeat('я', 128)] as $requestId) {
            foreach ([null, 'Moved.'] as $message) {
                $payload = self::askPayload($action, $requestId, $message);
                $dto = $class::fromArray($payload);
                self::assertInstanceOf(HandoverAskInterface::class, $dto);
                self::assertSame(ContactsMoveDirection::Up, $dto->direction);
                self::assertSame($payload, $dto->toArray());
                self::assertSame($payload, $class::fromJson($dto->toJson())->toArray());
            }
        }
        self::assertSame(HilosContactsBlockMoveActionDTO::id, $class::id);
        self::assertSame(HilosContactsBlockMoveActionDTO::direction, $class::direction);
    }

    /** @return iterable<string, array{class-string<ContactsBlockMoveSignalData|ContactsContactMoveSignalData>, array<string, mixed>}> */
    public static function invalidAsks(): iterable
    {
        foreach (self::asks() as $name => [$class, $action]) {
            $valid = self::askPayload($action, null, null);
            foreach ($valid as $key => $_value) {
                $missing = $valid;
                unset($missing[$key]);
                yield "{$name} missing {$key}" => [$class, $missing];
                if (!in_array($key, ['requestId', 'successMessage'], true)) {
                    yield "{$name} null {$key}" => [$class, array_replace($valid, [$key => null])];
                }
            }
            foreach (['7', 7.0, true, 0, -1] as $index => $value) {
                yield "{$name} id {$index}" => [$class, array_replace($valid, ['id' => $value])];
            }
            foreach ([1, '', 'sideways', 'Up'] as $index => $value) {
                yield "{$name} direction {$index}" => [$class, array_replace($valid, ['direction' => $value])];
            }
            foreach (['replySignal', 'acceptKey', 'action'] as $key) {
                yield "{$name} empty {$key}" => [$class, array_replace($valid, [$key => '  '])];
            }
            yield "{$name} long correlation" => [$class, array_replace($valid, ['requestId' => str_repeat('я', 129)])];
        }
    }

    /**
     * @param class-string<ContactsBlockMoveSignalData|ContactsContactMoveSignalData> $class Internal ask class
     * @param array<string, mixed> $payload Invalid internal body
     */
    #[DataProvider('invalidAsks')]
    public function testAskRefusesMissingMistypedAndInvalidTransport(string $class, array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        $class::fromArray($payload);
    }

    /**
     * @param string $action Initiating browser action name
     * @param ?string $requestId Correlation or explicit null
     * @param ?string $message Success sentence or explicit null
     * @return array<string, mixed> Complete internal frame
     */
    private static function askPayload(string $action, ?string $requestId, ?string $message): array
    {
        return [
            'id' => 7,
            'direction' => 'up',
            'replySignal' => HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            'acceptKey' => 'connection',
            'requestId' => $requestId,
            'action' => $action,
            'successMessage' => $message,
        ];
    }
}
