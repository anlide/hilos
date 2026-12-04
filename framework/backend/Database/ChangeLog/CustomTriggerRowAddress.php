<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Closure;
use Hilos\Database\Object\Objects;

/** Address calculation declared by one concrete Object collection for one DB loading strategy. */
final readonly class CustomTriggerRowAddress
{
    /**
     * @param class-string<Objects> $declaringClass Lexical class name at the declaration
     * @param int $strategy Loading strategy whose enabled loaders agree with Object and DB sync
     * @param Closure(list<int|string>, string): ?string $calculate Maps the full PK and its standard address
     * @param bool $confirmsBooleanDomain Whether every mapped boolean PK column stores only 0 and 1
     */
    public function __construct(
        public string $declaringClass,
        public int $strategy,
        public Closure $calculate,
        public bool $confirmsBooleanDomain = false,
    ) {
    }
}
