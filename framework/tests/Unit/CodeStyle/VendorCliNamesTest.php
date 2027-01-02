<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\CodeStyle;

use Hilos\Tests\CodeStyle\VendorCli\VendorCliNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins the two readings VENDOR-CLI-LAUNCH applies to a text: a name as a word of its
 * own inside a launch, and a name where a shell would run it. Each provider carries
 * the planted launches beside the look-alikes that must stay silent.
 */
final class VendorCliNamesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}> Text and the names read in it, in order
     */
    public static function wordReadings(): iterable
    {
        yield 'a bare command' => ['claude -p "summarize"', ['claude']];
        yield 'a command by its path' => ['/usr/local/bin/codex exec', ['codex']];
        yield 'a command past the first word' => ['docker run --rm image gemini -p hi', ['gemini']];
        yield 'a command after an option sign' => ['--bin=agy', ['agy']];
        yield 'a name with a dash of its own' => ['run cursor-agent --print', ['cursor-agent']];
        yield 'grok as a bare command' => ['grok -p "review"', ['grok']];
        yield 'grok by its path' => ['/bin/grok --print', ['grok']];
        yield 'a package, read once' => ['npx -y @openai/codex exec', ['@openai/codex']];
        yield 'a package with its version' => ['bunx @google/gemini-cli@latest', ['@google/gemini-cli']];
        yield 'two commands in a line' => ['claude && codex', ['claude', 'codex']];
        yield 'a dot-directory' => ['cp -r skills .claude/skills', []];
        yield 'a longer word' => ['claude-code agyle cursor gemini2', []];
        yield 'the product name' => ['Claude Code and Codex', []];
        yield 'a context file' => ['GEMINI.md codex.md', []];
        yield 'a variable' => ['$claude ${codex}', []];
        yield 'a directory' => ['skills/claude/', []];
        yield 'an image tag' => ['image:claude', []];
        yield 'grok product name' => ['Grok Build', []];
        yield 'grok inside a longer word' => ['grok-helper --help', []];
    }

    /**
     * @return iterable<string, array{string, list<string>}> Text and the names read in it, in order
     */
    public static function commandReadings(): iterable
    {
        yield 'the first word' => ['claude', ['claude']];
        yield 'an indented line' => ["set -e\n    codex exec task", ['codex']];
        yield 'after a separator' => ['cd /srv && gemini -p hi', ['gemini']];
        yield 'after a pipe' => ['git diff | agy review', ['agy']];
        yield 'after an assignment' => ['FORCE=1 cursor-agent -p', ['cursor-agent']];
        yield 'after env and its options' => ['env -i HOME=/tmp claude', ['claude']];
        yield 'after timeout and its duration' => ['timeout 60 codex exec', ['codex']];
        yield 'after nice and its priority' => ['nice -n 10 gemini', ['gemini']];
        yield 'after a keyword' => ['if true; then agy run; fi', ['agy']];
        yield 'after a negation' => ['! claude --check', ['claude']];
        yield 'after npx' => ['npx -y claude', ['claude']];
        yield 'after npm exec' => ['npm exec -- codex', ['codex']];
        yield 'a package anywhere' => ['pnpm dlx @openai/codex exec', ['@openai/codex']];
        yield 'after a shell -c' => ['bash -lc "cursor-agent --print"', ['cursor-agent']];
        yield 'grok as the first word' => ['grok -p "review"', ['grok']];
        yield 'grok by path after a prefix' => ['timeout 60 /usr/local/bin/grok --print', ['grok']];
        yield 'in a command substitution' => ['result="$(claude --version)"', ['claude']];
        yield 'in backticks' => ['version=`gemini --version`', ['gemini']];
        yield 'as an assigned value' => ['BIN=/usr/local/bin/codex', ['codex']];
        yield 'as an exported value' => ['export AGENT="claude"', ['claude']];
        yield 'across a line continuation' => ["timeout 60 \\\n  claude -p hi", ['claude']];
        yield 'an argument of echo' => ['echo "run claude yourself"', []];
        yield 'a comment' => ['ls # claude -p', []];
        yield 'a dot-directory' => ['ls .claude/skills', []];
        yield 'a sentence' => ['copied for codex and claude alike', []];
        yield 'the product name' => ['Claude Code skills', []];
        yield 'an npm script name' => ['npm run claude', []];
        yield 'a lookup' => ['which codex', []];
        yield 'a variable expansion' => ['${codex} --help', []];
        yield 'a shell running a file' => ['bash claude.sh', []];
        yield 'grok as an argument of echo' => ['echo "grok"', []];
        yield 'grok-helper as the first word' => ['grok-helper --help', []];
    }

    /**
     * @param string $text Text read as the argument of a launch
     * @param list<string> $names Names expected, in text order
     */
    #[DataProvider('wordReadings')]
    public function testWordReading(string $text, array $names): void
    {
        $this->assertSame($names, array_values(VendorCliNames::wordHits($text)));
    }

    /**
     * @param string $text Text read as shell command lines
     * @param list<string> $names Names expected, in text order
     */
    #[DataProvider('commandReadings')]
    public function testCommandReading(string $text, array $names): void
    {
        $this->assertSame($names, array_values(VendorCliNames::commandHits($text)));
    }

    public function testHitOffsetsPointAtTheName(): void
    {
        $this->assertSame([12 => 'codex'], VendorCliNames::commandHits("cd /tmp &&\n codex"));
        $this->assertSame([16 => 'grok'], VendorCliNames::commandHits('timeout 60 /bin/grok --print'));
        $this->assertSame([5 => 'claude'], VendorCliNames::wordHits('/bin/claude -p'));
        $this->assertSame([5 => 'grok'], VendorCliNames::wordHits('/bin/grok -p'));
    }

    public function testMentionIsAnySubstringOfACommandName(): void
    {
        $this->assertTrue(VendorCliNames::mentionedIn('see .claude/skills'));
        $this->assertTrue(VendorCliNames::mentionedIn('"@google/gemini-cli": "1.0"'));
        $this->assertTrue(VendorCliNames::mentionedIn('grok -p review'));
        $this->assertTrue(VendorCliNames::mentionedIn('see grok-helper'));
        $this->assertFalse(VendorCliNames::mentionedIn('Claude Code, Codex and Gemini'));
        $this->assertFalse(VendorCliNames::mentionedIn('Grok Build'));
    }
}
