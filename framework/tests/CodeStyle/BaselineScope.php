<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle;

/** The records one guard piece owns, independently of what its current scan finds. */
final class BaselineScope
{
    /**
     * @param list<string> $ruleIds Rules whose records this piece owns
     * @param RootPiece|null $piece Part of a source root whose paths the records name, or null for every path of these rules
     */
    private function __construct(private readonly array $ruleIds, private readonly ?RootPiece $piece)
    {
    }

    /**
     * @param RootPiece $piece Part of a source root, the whole root included
     * @param list<string> $ruleIds Scanning rules, including those with no current findings
     * @return self Records of these scanning rules at the paths of exactly this piece
     */
    public static function forPiece(RootPiece $piece, array $ruleIds): self
    {
        return new self($ruleIds, $piece);
    }

    /**
     * @param list<string> $ruleIds Index rules whose records this piece owns at every path
     * @return self Records of these rules across the repository
     */
    public static function forRules(array $ruleIds): self
    {
        return new self($ruleIds, null);
    }

    /**
     * @param string $key Baseline key, "<rule id> <path from repository root>"
     * @return bool Whether this piece owns the rule and its path
     */
    public function contains(string $key): bool
    {
        $parts = explode(' ', $key, 2);

        return count($parts) === 2 && in_array($parts[0], $this->ruleIds, true)
            && ($this->piece === null || $this->piece->holdsRepositoryPath($parts[1]));
    }
}
