<?php

declare(strict_types=1);

namespace Hilos\Database\Schema;

use Hilos\Core\Exception\InvalidArgumentException;

/** The mode of a live column, the reason shown for noise and, for a column a custom trigger writes, the mode it is stored as. */
final readonly class JournalColumnPlacement
{
    /**
     * @param JournalColumnMode $mode How the column enters the journal
     * @param ?string $reason Non-empty explanation for a noisy column, null for every other mode
     * @param ?JournalColumnMode $storedAs Storage mode for TRIG, null for every other mode
     * @throws InvalidArgumentException When the reason or storage mode does not match the journal mode
     */
    public function __construct(
        public JournalColumnMode $mode,
        public ?string $reason = null,
        public ?JournalColumnMode $storedAs = null,
    ) {
        if (($mode === JournalColumnMode::NOISE && ($reason === null || trim($reason) === ''))
            || ($mode !== JournalColumnMode::NOISE && $reason !== null)) {
            throw new InvalidArgumentException('A journal noise placement needs a non-empty reason, and other modes have none');
        }
        if (
            ($mode === JournalColumnMode::TRIG) !== ($storedAs !== null)
            || ($storedAs !== null && !in_array($storedAs, [
                JournalColumnMode::VALUE,
                JournalColumnMode::PERSONAL,
                JournalColumnMode::BINARY,
            ], true))
        ) {
            throw new InvalidArgumentException(
                'A custom trigger placement is stored as a value, personal or binary mode, and other modes have no stored mode',
            );
        }
    }
}
