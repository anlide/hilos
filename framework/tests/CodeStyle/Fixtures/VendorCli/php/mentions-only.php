<?php

declare(strict_types=1);

// exec('claude -p hi') in a comment is not code.
/** Runs `codex exec` — a docblock is not code either. */
final class Mentions
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function exec(string $sql): void
    {
        $this->pdo->exec('claude');
        $this?->pdo->exec('codex');
        self::system('gemini');
    }

    private static function system(string $name): void
    {
    }

    /** @return list<string> The file starts no process, so its strings are not commands. */
    public function names(): array
    {
        return ['claude', 'codex -p', 'cursor-agent'];
    }
}
