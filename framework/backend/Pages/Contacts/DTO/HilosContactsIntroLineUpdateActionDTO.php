<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;

/** Replaces the Contacts intro line against the effective value the editor saw. */
final class HilosContactsIntroLineUpdateActionDTO extends ActionPayloadDTO
{
    public const string introLine = 'introLine';
    public const string expectedIntroLine = 'expectedIntroLine';

    public const array SECRET_FIELDS = [];

    /**
     * @param string $introLine Replacement text, including an empty string to clear it
     * @param string $expectedIntroLine Effective text shown when editing began
     */
    public function __construct(
        public readonly string $introLine,
        public readonly string $expectedIntroLine,
    ) {
    }

    /** @return string Browser update action name */
    public function getAction(): string
    {
        return HilosSignalConstants::HILOS_CONTACTS_INTRO_LINE_UPDATE;
    }

    /**
     * @param array<string, mixed> $data Raw action payload, optionally wrapped
     * @return static Replacement and expected intro text
     * @throws InvalidFormatException When a required field is missing or a field or wrapper has the wrong type
     */
    public static function fromArray(array $data): static
    {
        $inner = array_key_exists(SignalPayloadConstants::FIELD_DATA, $data)
            ? self::requireArray($data, SignalPayloadConstants::FIELD_DATA)
            : $data;

        return new static(
            introLine: self::requireString($inner, self::introLine),
            expectedIntroLine: self::requireString($inner, self::expectedIntroLine),
        );
    }

    /** @return array<string, string> Update payload without envelope metadata */
    public function toArray(): array
    {
        return [
            self::introLine => $this->introLine,
            self::expectedIntroLine => $this->expectedIntroLine,
        ];
    }
}
