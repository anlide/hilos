<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\Database\PhpType;

/** Physical primary key admitted by the verified trigger catalog. */
final readonly class CustomTriggerDeliveryKey
{
    private const string CHAR_PADDING_REFUSAL = 'CHAR key component depends on its padding mode';

    /**
     * @param array<string, PhpType> $columns Component types in physical primary-key order
     * @param array<string, int> $charWidths Fixed character widths by CHAR key column
     */
    public function __construct(public array $columns, public array $charWidths = [])
    {
    }

    /**
     * @param list<int|string> $values Exact components in physical key order
     * @return ?string Reason a CHAR value can have a different ORM address with padding enabled
     */
    public function paddingRefusal(array $values): ?string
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
