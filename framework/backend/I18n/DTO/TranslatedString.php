<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\I18n\Exception\TranslationValuesException;
use Hilos\I18n\IntegerForms;
use Hilos\I18n\Translation\TranslationPlaceholders;

/**
 * One string of a page or a group in the reader's language, before its values are put in.
 *
 * The record holds every form its tag needs, so a changed count asks for no second lookup. Every
 * field is always there: without a translation the tag and the text are null, the names stay.
 */
final class TranslatedString extends BaseDTO
{
    public const string key = 'key';
    public const string tag = 'tag';
    public const string params = 'params';
    public const string number = 'number';
    public const string text = 'text';

    /**
     * @param string $key Key of the string inside its page or group
     * @param ?string $tag Tag of the chosen translation; null when there is none
     * @param list<string> $params Names the caller gives values for
     * @param ?string $number Name whose count picks the form; null for a simple string
     * @param string|array<string, string>|null $text Text of a simple string, or whole phrases by the plural forms the
     *     tag needs; null together with the tag
     */
    public function __construct(
        public readonly string $key,
        public readonly ?string $tag,
        public readonly array $params,
        public readonly ?string $number,
        public readonly string|array|null $text,
    ) {
    }

    /**
     * @param array<string, mixed> $data Wire values
     * @return static Parsed string
     * @throws InvalidFormatException When a field is absent or has another type, or the text is not of the kind the number tells
     */
    public static function fromArray(array $data): static
    {
        $number = self::requireNullableString($data, self::number);

        return new static(
            key: self::requireString($data, self::key),
            tag: self::requireNullableString($data, self::tag),
            params: self::optionalStringList($data, self::params)
                ?? throw new InvalidFormatException('Payload carries no list of strings under key ' . self::params),
            number: $number,
            text: $number === null || self::requireNullableArray($data, self::text) === null
                ? self::requireNullableString($data, self::text)
                : self::requireStringMap($data, self::text),
        );
    }

    /** @return array<string, mixed> Wire values */
    public function toArray(): array
    {
        return [
            self::key => $this->key,
            self::tag => $this->tag,
            self::params => $this->params,
            self::number => $this->number,
            self::text => $this->text,
        ];
    }

    /**
     * Puts the values in, or answers the key when there is no translation.
     *
     * The values are judged first and the count after them, whatever the language and even without a
     * translation. The count only picks the form; what stands in its place is the value under its name.
     *
     * SCAFFOLD: no server caller yet; action results and outgoing messages show it first (HIL-2281).
     *
     * @param array<string, string> $values Ready texts by declared name, already in the reader's formats
     * @param ?int $count Count of a counted phrase; null for a simple string
     * @return string Plain text
     * @throws TranslationValuesException When the names differ from the declared ones, a counted phrase has no count or
     *     a simple string has one
     * @throws InvalidArgumentException When the count is outside the supported range
     */
    public function render(array $values = [], ?int $count = null): string
    {
        // PHP keeps a name that reads as a number as an integer key.
        $names = array_map(strval(...), array_keys($values));
        $missing = array_values(array_diff($this->params, $names));
        $undeclared = array_values(array_diff($names, $this->params));
        if ($missing !== [] || $undeclared !== []) {
            throw TranslationValuesException::forNames($this->key, $missing, $undeclared);
        }
        if ($this->number !== null && $count === null) {
            throw TranslationValuesException::forMissingCount($this->key);
        }
        if ($this->number === null && $count !== null) {
            throw TranslationValuesException::forNeedlessCount($this->key);
        }
        if ($this->tag === null) {
            return $this->key;
        }

        return TranslationPlaceholders::fill(
            $count === null ? $this->text : $this->text[IntegerForms::select($this->tag, $count)->value],
            $values,
        );
    }
}
