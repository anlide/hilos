<?php

declare(strict_types=1);

// The file launches a process, so a string that reads as a command line is judged.
final class ReviewRunner
{
    private const string BINARY = 'claude';
    private const array ARGV = ['/opt/codex/bin/codex', 'exec'];
    private const string LINE = 'cd /srv/app && FORCE=1 gemini -p "check"';
    private const string SCRIPT = <<<SH
        set -e
        cursor-agent --print
        grok --print
        SH;

    // Not commands: the product name, a dot-directory, a sentence, a context file.
    private const string LABEL = 'Claude Code skills';
    private const string TARGET = '.claude/skills';
    private const string NOTE = 'copied for codex and claude alike';
    private const string CONTEXT = 'GEMINI.md';

    public function run(): void
    {
        proc_open([self::BINARY, '-p', 'hi'], [], $pipes);
    }
}
