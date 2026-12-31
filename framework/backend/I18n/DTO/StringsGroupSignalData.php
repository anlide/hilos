<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\I18n\Exception\UndeclaredTranslationException;
use Hilos\I18n\Translation\TranslationGroup;
use Hilos\I18n\Translation\TranslationReader;

/** Public strings of one group in catalog order, before substitution. */
final class StringsGroupSignalData extends BaseDTO implements SignalDataInterface
{
    public const string strings = 'strings';

    /** @param list<TranslatedString> $strings Strings of the requested group */
    public function __construct(public readonly array $strings)
    {
    }

    /**
     * @param TranslationGroup $group Group declared in the reader's catalog
     * @param ?TranslationReader $reader Reader for the current tab, or null without a translation context
     * @return static All declared strings, including untranslated ones, or an empty list without a reader
     * @throws UndeclaredTranslationException When the reader's catalog lacks a string of the group
     * @throws InvalidArgumentException When a translation tag is not canonical
     */
    public static function fromGroup(TranslationGroup $group, ?TranslationReader $reader): static
    {
        $strings = [];
        if ($reader !== null) {
            foreach ($group->strings as $string) {
                $strings[] = $reader->groupString($group->key, $string->key);
            }
        }

        return new static($strings);
    }

    /**
     * @param array<string, mixed> $data Group payload on the wire
     * @return static Restored group strings
     * @throws InvalidFormatException When the list is missing or malformed, or a row cannot be read
     */
    public static function fromArray(array $data): static
    {
        $rows = self::requireArray($data, self::strings);
        if (!array_is_list($rows)) {
            throw new InvalidFormatException('Group strings must be a list');
        }

        $strings = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidFormatException('Each group string must be an object');
            }
            $strings[] = TranslatedString::fromArray($row);
        }

        return new static($strings);
    }

    /** @return array<string, mixed> Group payload with a list even when the group has no strings */
    public function toArray(): array
    {
        return [
            self::strings => array_map(static fn (TranslatedString $string): array => $string->toArray(), $this->strings),
        ];
    }
}
