<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

use ArrayIterator;
use IteratorAggregate;

/**
 * Strings of one page or one group, addressed by a key that means nothing outside of it.
 *
 * @implements IteratorAggregate<int, TranslationString>
 */
final readonly class TranslationStrings implements IteratorAggregate
{
    /** @param array<string, TranslationString> $strings Strings by key, in declaration order */
    public function __construct(private array $strings)
    {
    }

    /**
     * @param string $key Exact, case-sensitive string key
     * @return TranslationString|null Declared string, or null when absent
     */
    public function find(string $key): ?TranslationString
    {
        return $this->strings[$key] ?? null;
    }

    /** @return ArrayIterator<int, TranslationString> Strings of the framework, then those only the project declares */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator(array_values($this->strings));
    }

    /** @return bool True when no strings are declared */
    public function isEmpty(): bool
    {
        return $this->strings === [];
    }

    /**
     * @internal Joins the two sources while the catalog is assembled.
     * @param self $project Project strings of the same page or group
     * @return self Strings of both sources
     */
    public function mergedWith(self $project): self
    {
        $strings = $this->strings;
        foreach ($project->strings as $key => $string) {
            $strings[$key] = isset($strings[$key]) ? $strings[$key]->mergedWith($string) : $string;
        }

        return new self($strings);
    }
}
