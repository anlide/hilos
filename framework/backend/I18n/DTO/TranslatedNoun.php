<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\I18n\IntegerForms;

/**
 * One word of the shared vocabulary in the reader's language.
 *
 * The record holds every form its tag needs, so a changed count asks for no second lookup. Every
 * field is always there: without a translation all but the key are null, and the word shows as its key.
 *
 * SCAFFOLD: no server caller of heading(), single() and forCount() yet; action results and outgoing
 * messages show a word first (HIL-2281).
 */
final class TranslatedNoun extends BaseDTO
{
    public const string key = 'key';
    public const string tag = 'tag';
    public const string title = 'title';
    public const string forms = 'forms';

    /**
     * @param string $key Word key
     * @param ?string $tag Tag of the chosen translation; null when there is none
     * @param ?string $title Form for a heading; null together with the tag
     * @param ?array<string, string> $forms Word beside a count by the plural forms the tag needs; null together with the tag
     */
    public function __construct(
        public readonly string $key,
        public readonly ?string $tag,
        public readonly ?string $title,
        public readonly ?array $forms,
    ) {
    }

    /**
     * @param array<string, mixed> $data Wire values
     * @return static Parsed word
     * @throws InvalidFormatException When a field is absent or has another type
     */
    public static function fromArray(array $data): static
    {
        return new static(
            key: self::requireString($data, self::key),
            tag: self::requireNullableString($data, self::tag),
            title: self::requireNullableString($data, self::title),
            forms: self::requireNullableArray($data, self::forms) === null ? null : self::requireStringMap($data, self::forms),
        );
    }

    /** @return array<string, mixed> Wire values */
    public function toArray(): array
    {
        return [
            self::key => $this->key,
            self::tag => $this->tag,
            self::title => $this->title,
            self::forms => $this->forms,
        ];
    }

    /** @return string Word in a heading or before a count */
    public function heading(): string
    {
        return $this->title ?? $this->key;
    }

    /**
     * The form for 1 is not always the one named "one".
     *
     * @return string Word for one item shown without a count
     * @throws InvalidArgumentException When the tag is not canonical
     */
    public function single(): string
    {
        return $this->forCount(1);
    }

    /**
     * @param int $count Count the word stands right after
     * @return string Word in the form of that count
     * @throws InvalidArgumentException When the count is outside the supported range
     */
    public function forCount(int $count): string
    {
        return $this->tag === null ? $this->key : $this->forms[IntegerForms::select($this->tag, $count)->value];
    }
}
