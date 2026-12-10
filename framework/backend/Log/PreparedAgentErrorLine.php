<?php

declare(strict_types=1);

namespace Hilos\Log;

use Closure;
use Generator;
use Hilos\Utils\Helpers\TimeHelper;

/** @internal An agent error line assembled by a caller that owns a work allowance. */
final class PreparedAgentErrorLine
{
    /** A slot of the same width as the UTC millisecond stamp. */
    private const string STAMP_SLOT = '0000-00-00T00:00:00.000Z';

    /** Bytes owned exclusively by this draft until publication. */
    public string $bytes = '';

    /** @var list<int> Positions of the stamps to set at publication */
    private array $stamps = [];

    /**
     * @param list<?string> $prefix Fragments of the original envelope, with null for a timestamp
     * @param string $suffix Bytes after the caller's message
     * @param Closure(string): void $append Original physical output
     */
    public function __construct(
        private readonly array $prefix,
        private readonly string $suffix,
        private readonly Closure $append,
    ) {
    }

    /** @return Generator<int, int> Each prefix fragment's copy into the final buffer */
    public function start(): Generator
    {
        foreach ($this->prefix as $fragment) {
            if ($fragment === null) {
                $this->stamps[] = strlen($this->bytes);
                $fragment = self::STAMP_SLOT;
            }
            yield strlen($fragment);
            $this->bytes .= $fragment;
        }
    }

    /** @return Generator<int, int> The line ending and the formatting and copying of the final stamps */
    public function finish(): Generator
    {
        if ($this->suffix !== '') {
            yield strlen($this->suffix);
            $this->bytes .= $this->suffix;
        }
        yield count($this->stamps) * 2 * strlen(self::STAMP_SLOT);
    }

    /** Stamp at issue, in place, then pass the whole line to its existing writer. */
    public function publish(): void
    {
        // The pipe stamp comes first in time, even when the error file puts its own stamp outside it.
        for ($index = count($this->stamps) - 1; $index >= 0; --$index) {
            $stamp = TimeHelper::getTimestampWithMs();
            $offset = $this->stamps[$index];
            for ($byte = 0, $length = strlen($stamp); $byte < $length; ++$byte) {
                $this->bytes[$offset + $byte] = $stamp[$byte];
            }
        }
        ($this->append)($this->bytes);
    }
}
