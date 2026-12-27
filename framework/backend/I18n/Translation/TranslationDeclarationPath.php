<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/**
 * Place in one source's declaration, spelled for a diagnostic.
 *
 * It names a place to the developer and is never an identity: records are addressed by nested keys.
 */
final readonly class TranslationDeclarationPath
{
    private const string CATALOG = 'TRANSLATION_CATALOG';

    private function __construct(private string $location)
    {
    }

    /**
     * @param TranslationSource $source Catalog the declaration belongs to
     * @return self Top of that declaration
     */
    public static function root(TranslationSource $source): self
    {
        return new self(self::CATALOG . " {$source->value}");
    }

    /**
     * @param mixed $written Key, name or list of names as the author wrote it
     * @return string The same as a literal, safe to print whatever bytes it holds
     */
    public static function quoted(mixed $written): string
    {
        return (string) json_encode($written, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @param string $name Field name from TranslationKey
     * @return self Place of that field
     */
    public function field(string $name): self
    {
        return new self("{$this->location}.{$name}");
    }

    /**
     * @param int|string $key Key of an entry in a map, or its position in a list
     * @return self Place of that entry
     */
    public function entry(int|string $key): self
    {
        return new self($this->location . '[' . self::quoted($key) . ']');
    }

    /**
     * @param string $reason What is wrong at this place
     * @return string Complete diagnostic line
     */
    public function error(string $reason): string
    {
        return "{$this->location}: {$reason}";
    }
}
