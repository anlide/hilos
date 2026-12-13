<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;

/** Removal of the captured contact block with its confirmed title and contact count. */
final class HilosContactsBlockDeleteActionDTO extends ActionPayloadDTO
{
    public const string id = 'id';
    public const string expectedTitle = 'expectedTitle';
    public const string expectedContactCount = 'expectedContactCount';

    public const array SECRET_FIELDS = [];

    /**
     * @param int $id Captured contact block primary ID
     * @param string $expectedTitle Exact block title confirmed in the modal
     * @param int $expectedContactCount Confirmed count of all contacts in the block
     * @throws InvalidFormatException When the block ID, expected title or expected contact count is invalid
     */
    public function __construct(
        public readonly int $id,
        public readonly string $expectedTitle,
        public readonly int $expectedContactCount,
    ) {
        if ($id <= 0) {
            throw new InvalidFormatException('Invalid contact block id: ' . $id);
        }
        if (!mb_check_encoding($expectedTitle, 'UTF-8') || trim($expectedTitle) === '') {
            throw new InvalidFormatException('Expected contact block title must be a non-empty UTF-8 string.');
        }
        if ($expectedContactCount < 0) {
            throw new InvalidFormatException('Expected contact count must be non-negative: ' . $expectedContactCount);
        }
    }

    /** @return string Browser delete action name */
    public function getAction(): string
    {
        return HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE;
    }

    /**
     * @param array<string, mixed> $data Raw action payload, optionally wrapped
     * @return static Typed target and confirmation snapshot
     * @throws InvalidFormatException When a required field or wrapper is absent, mistyped or invalid
     */
    public static function fromArray(array $data): static
    {
        $inner = array_key_exists(SignalPayloadConstants::FIELD_DATA, $data)
            ? self::requireArray($data, SignalPayloadConstants::FIELD_DATA)
            : $data;

        return new static(
            self::requireInt($inner, self::id),
            self::requireString($inner, self::expectedTitle),
            self::requireInt($inner, self::expectedContactCount),
        );
    }

    /** @return array<string, int|string> Delete payload without envelope metadata */
    public function toArray(): array
    {
        return [
            self::id => $this->id,
            self::expectedTitle => $this->expectedTitle,
            self::expectedContactCount => $this->expectedContactCount,
        ];
    }
}
