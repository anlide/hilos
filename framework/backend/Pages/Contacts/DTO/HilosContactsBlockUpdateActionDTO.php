<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;

/** Edit of one contact block; the library validates the raw text at the write. */
final class HilosContactsBlockUpdateActionDTO extends ActionPayloadDTO
{
    public const string id = 'id';
    public const string title = 'title';
    public const string description = 'description';
    public const string expectedTitle = 'expectedTitle';
    public const string expectedDescription = 'expectedDescription';

    public const array SECRET_FIELDS = [];

    /**
     * @param int $id Contact block primary ID
     * @param string $title Raw replacement heading, validated by the ORM
     * @param ?string $description Raw replacement description, or null to clear it
     * @param string $expectedTitle Title the editor last saw, compared as stored
     * @param ?string $expectedDescription Description the editor last saw, or null when none was stored
     * @throws InvalidFormatException When the block ID is not positive
     */
    public function __construct(
        public readonly int $id,
        public readonly string $title,
        public readonly ?string $description,
        public readonly string $expectedTitle,
        public readonly ?string $expectedDescription,
    ) {
        if ($id <= 0) {
            throw new InvalidFormatException('Invalid contact block id: ' . $id);
        }
    }

    /** @return string Browser update action name */
    public function getAction(): string
    {
        return HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE;
    }

    /**
     * @param array<string, mixed> $data Raw action payload, optionally wrapped
     * @return static Typed target, replacement and expected pair
     * @throws InvalidFormatException When a required field or wrapper is absent, mistyped or invalid
     */
    public static function fromArray(array $data): static
    {
        $inner = array_key_exists(SignalPayloadConstants::FIELD_DATA, $data)
            ? self::requireArray($data, SignalPayloadConstants::FIELD_DATA)
            : $data;

        return new static(
            id: self::requireInt($inner, self::id),
            title: self::requireString($inner, self::title),
            description: self::requireNullableString($inner, self::description),
            expectedTitle: self::requireString($inner, self::expectedTitle),
            expectedDescription: self::requireNullableString($inner, self::expectedDescription),
        );
    }

    /** @return array<string, int|string|null> Update payload without envelope metadata */
    public function toArray(): array
    {
        return [
            self::id => $this->id,
            self::title => $this->title,
            self::description => $this->description,
            self::expectedTitle => $this->expectedTitle,
            self::expectedDescription => $this->expectedDescription,
        ];
    }
}
