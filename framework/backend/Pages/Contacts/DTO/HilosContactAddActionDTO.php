<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;

/** Add-contact browser request; the contacts library validates the raw fields at the write boundary. */
final class HilosContactAddActionDTO extends ActionPayloadDTO
{
    public const string blockId = 'blockId';
    public const string type = 'type';
    public const string label = 'label';
    public const string value = 'value';

    public const array SECRET_FIELDS = [];

    /**
     * @param int $blockId Owning contact block primary id
     * @param string $type Contact type key, validated by the contacts library
     * @param ?string $label Optional single-line label, or null
     * @param string $value Raw contact value, validated by the contacts library
     */
    public function __construct(
        public readonly int $blockId,
        public readonly string $type,
        public readonly ?string $label,
        public readonly string $value,
    ) {
    }

    /** @return string Browser add action name */
    public function getAction(): string
    {
        return HilosSignalConstants::HILOS_CONTACT_ADD;
    }

    /**
     * @param array<string, mixed> $data Raw action payload, optionally wrapped
     * @return static Typed contact-add request without domain normalization
     * @throws InvalidFormatException When the data section or any field has the wrong type
     */
    public static function fromArray(array $data): static
    {
        $inner = $data[SignalPayloadConstants::FIELD_DATA] ?? $data;
        if (!is_array($inner)) {
            throw new InvalidFormatException('The contact action needs an object payload.');
        }

        return new static(
            blockId: self::requireInt($inner, self::blockId),
            type: self::requireString($inner, self::type),
            label: self::optionalString($inner, self::label),
            value: self::requireString($inner, self::value),
        );
    }

    /** @return array<string, mixed> Add payload without envelope metadata */
    public function toArray(): array
    {
        return [
            self::blockId => $this->blockId,
            self::type => $this->type,
            self::label => $this->label,
            self::value => $this->value,
        ];
    }
}
