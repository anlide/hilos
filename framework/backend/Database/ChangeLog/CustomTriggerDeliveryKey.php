<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\Database\PhpType;

/**
 * Physical primary key admitted by the verified trigger catalog, and the one rule
 * by which the journal and the row owner each admit a touched key on their own side.
 */
final readonly class CustomTriggerDeliveryKey
{
    private const string WIDTH_REFUSAL = 'key is not a list of the physical primary key width';

    private const string TYPE_REFUSAL = 'key column %s is mapped to an Entity type other than its physical type';

    private const string BOOLEAN_DOMAIN_REFUSAL = 'boolean key column %s has no confirmed 0 and 1 domain';

    private const string VALUE_REFUSAL = 'key component is not an exact value of its mapped type';

    private const string CHAR_PADDING_REFUSAL = 'CHAR key component depends on its padding mode';

    /**
     * @param array<string, PhpType> $columns Component types in physical primary-key order
     * @param array<string, int> $charWidths Fixed character widths by CHAR key column
     */
    public function __construct(public array $columns, public array $charWidths = [])
    {
    }

    /**
     * Admit every key column once for a table.
     *
     * @param array<string, ?string> $entityTypes Entity column types, column to PhpType value
     * @param bool $booleanDomainConfirmed Whether the mounted loader confirmed the boolean 0 and 1 domain
     * @return ?string Refusal reason, or null when every key column is admitted
     */
    public function typesRefusal(array $entityTypes, bool $booleanDomainConfirmed): ?string
    {
        foreach ($this->columns as $column => $physical) {
            $mapped = $entityTypes[$column] ?? null;
            if ($physical->value === $mapped) {
                continue;
            }
            if ($physical === PhpType::INTEGER && $mapped === PhpType::BOOLEAN->value && $booleanDomainConfirmed) {
                continue;
            }
            if ($physical === PhpType::INTEGER && $mapped === PhpType::BOOLEAN->value) {
                return sprintf(self::BOOLEAN_DOMAIN_REFUSAL, $column);
            }

            return sprintf(self::TYPE_REFUSAL, $column);
        }

        return null;
    }

    /**
     * Admit one key. typesRefusal for the same entity types returned null.
     *
     * @param array<string, ?string> $entityTypes Entity column types already admitted for this table
     * @param array<mixed> $values Key components as received
     * @return ?string Refusal reason, or null when the key is admitted
     */
    public function valuesRefusal(array $entityTypes, array $values): ?string
    {
        if (!array_is_list($values) || count($values) !== count($this->columns)) {
            return self::WIDTH_REFUSAL;
        }

        foreach (array_keys($this->columns) as $position => $column) {
            $value = $values[$position];
            $exact = match ($entityTypes[$column] ?? null) {
                PhpType::INTEGER->value => is_int($value),
                PhpType::BOOLEAN->value => $value === 0 || $value === 1,
                default => is_string($value),
            };
            if (!$exact) {
                return self::VALUE_REFUSAL;
            }
        }

        return $this->paddingRefusal($values);
    }

    /**
     * @param list<int|string> $values Exact components in physical key order
     * @return ?string Reason a CHAR value can have a different ORM address with padding enabled
     */
    private function paddingRefusal(array $values): ?string
    {
        foreach (array_keys($this->columns) as $position => $column) {
            if (!isset($this->charWidths[$column])) {
                continue;
            }

            // InnoDB CHAR in the admitted character sets pads with U+0020. A full non-padded value reads identically in either mode.
            $value = $values[$position] ?? null;
            if (!is_string($value) || str_ends_with($value, ' ') || !mb_check_encoding($value, 'UTF-8')
                || mb_strlen($value, 'UTF-8') !== $this->charWidths[$column]) {
                return self::CHAR_PADDING_REFUSAL;
            }
        }

        return null;
    }
}
