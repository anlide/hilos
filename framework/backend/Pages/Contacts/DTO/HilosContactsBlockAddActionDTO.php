<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;

/** Add-block request; the Contacts library validates the raw text at the write boundary. */
final class HilosContactsBlockAddActionDTO extends ActionPayloadDTO
{
    public const string title = 'title';
    public const string description = 'description';

    public const array SECRET_FIELDS = [];

    /**
     * @param string $title Raw block heading, validated by the ORM
     * @param ?string $description Optional raw block description, validated by the ORM
     */
    public function __construct(public readonly string $title, public readonly ?string $description = null)
    {
    }

    /** @return string Browser add-block action name */
    public function getAction(): string
    {
        return HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD;
    }

    /**
     * @param array<string, mixed> $data Raw action payload, optionally wrapped
     * @return static Typed block title and optional description
     * @throws InvalidFormatException When the data section, title or description has the wrong type
     */
    public static function fromArray(array $data): static
    {
        $inner = $data[SignalPayloadConstants::FIELD_DATA] ?? $data;
        if (!is_array($inner)) {
            throw new InvalidFormatException('The contact block action needs an object payload.');
        }

        return new static(
            self::requireString($inner, self::title),
            self::optionalString($inner, self::description),
        );
    }

    /** @return array<string, mixed> Add-block payload without envelope metadata */
    public function toArray(): array
    {
        return [
            self::title => $this->title,
            self::description => $this->description,
        ];
    }
}
