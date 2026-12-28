<?php

declare(strict_types=1);

namespace Hilos\I18n\Exception;

use Hilos\I18n\Translation\TranslationDeclarationPath;

/** The calling code gave a string other values than it declares, or a count where it does not belong. */
final class TranslationValuesException extends TranslationCatalogException
{
    /**
     * @param string $key Key of the string
     * @param string $reason What is wrong with the values
     * @param list<string> $missing Declared names that got no value
     * @param list<string> $undeclared Names given and not declared
     */
    private function __construct(
        string $key,
        string $reason,
        public readonly array $missing = [],
        public readonly array $undeclared = [],
    ) {
        parent::__construct("{$key}: {$reason}");
    }

    /**
     * @param string $key Key of the string
     * @param list<string> $missing Declared names that got no value
     * @param list<string> $undeclared Names given and not declared
     * @return self Refusal of the set of names, the missing ones first
     */
    public static function forNames(string $key, array $missing, array $undeclared): self
    {
        $reasons = [];
        if ($missing !== []) {
            $reasons[] = 'no value for ' . self::listed($missing);
        }
        if ($undeclared !== []) {
            $reasons[] = 'a value for the undeclared ' . self::listed($undeclared);
        }

        return new self($key, implode('; ', $reasons) . '.', $missing, $undeclared);
    }

    /**
     * @param string $key Key of the counted phrase
     * @return self Refusal of a counted phrase shown without a count
     */
    public static function forMissingCount(string $key): self
    {
        return new self($key, 'a counted phrase needs a count.');
    }

    /**
     * @param string $key Key of the simple string
     * @return self Refusal of a simple string shown with a count
     */
    public static function forNeedlessCount(string $key): self
    {
        return new self($key, 'a simple string takes no count.');
    }

    /** @param list<string> $names Substitution names */
    private static function listed(array $names): string
    {
        return implode(', ', array_map(TranslationDeclarationPath::quoted(...), $names));
    }
}
