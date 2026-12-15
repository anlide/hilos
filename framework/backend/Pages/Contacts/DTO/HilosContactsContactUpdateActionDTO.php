<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;

/** Edit of one contact against the fields last seen by the editor. */
final class HilosContactsContactUpdateActionDTO extends ActionPayloadDTO
{
    public const string id = 'id';
    public const string blockId = 'blockId';
    public const string type = 'type';
    public const string value = 'value';
    public const string label = 'label';
    public const string expectedBlockId = 'expectedBlockId';
    public const string expectedType = 'expectedType';
    public const string expectedValue = 'expectedValue';
    public const string expectedLabel = 'expectedLabel';

    public const array SECRET_FIELDS = [];

    /**
     * @param int $id Contact primary ID
     * @param int $blockId Target contact block primary ID
     * @param string $type Raw replacement contact type
     * @param string $value Raw replacement value
     * @param ?string $label Raw replacement label, or null to clear it
     * @param int $expectedBlockId Block the editor last saw
     * @param string $expectedType Type the editor last saw, compared as stored
     * @param string $expectedValue Value the editor last saw, compared as stored
     * @param ?string $expectedLabel Label the editor last saw, or null when none was stored
     * @throws InvalidFormatException When the contact ID or either block ID is not positive
     */
    public function __construct(
        public readonly int $id,
        public readonly int $blockId,
        public readonly string $type,
        public readonly string $value,
        public readonly ?string $label,
        public readonly int $expectedBlockId,
        public readonly string $expectedType,
        public readonly string $expectedValue,
        public readonly ?string $expectedLabel,
    ) {
        if ($id <= 0) {
            throw new InvalidFormatException('Invalid contact id: ' . $id);
        }
        if ($blockId <= 0) {
            throw new InvalidFormatException('Invalid contact block id: ' . $blockId);
        }
        if ($expectedBlockId <= 0) {
            throw new InvalidFormatException('Invalid expected contact block id: ' . $expectedBlockId);
        }
    }

    /** @return string Browser update action name */
    public function getAction(): string
    {
        return HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE;
    }

    /**
     * @param array<string, mixed> $data Raw action payload, optionally wrapped
     * @return static Typed target, replacement and expected snapshot
     * @throws InvalidFormatException When a required field or wrapper is absent, mistyped or invalid
     */
    public static function fromArray(array $data): static
    {
        $inner = array_key_exists(SignalPayloadConstants::FIELD_DATA, $data)
            ? self::requireArray($data, SignalPayloadConstants::FIELD_DATA)
            : $data;

        return new static(
            id: self::requireInt($inner, self::id),
            blockId: self::requireInt($inner, self::blockId),
            type: self::requireString($inner, self::type),
            value: self::requireString($inner, self::value),
            label: self::requireNullableString($inner, self::label),
            expectedBlockId: self::requireInt($inner, self::expectedBlockId),
            expectedType: self::requireString($inner, self::expectedType),
            expectedValue: self::requireString($inner, self::expectedValue),
            expectedLabel: self::requireNullableString($inner, self::expectedLabel),
        );
    }

    /** @return array<string, int|string|null> Update payload without envelope metadata */
    public function toArray(): array
    {
        return [
            self::id => $this->id,
            self::blockId => $this->blockId,
            self::type => $this->type,
            self::value => $this->value,
            self::label => $this->label,
            self::expectedBlockId => $this->expectedBlockId,
            self::expectedType => $this->expectedType,
            self::expectedValue => $this->expectedValue,
            self::expectedLabel => $this->expectedLabel,
        ];
    }
}
