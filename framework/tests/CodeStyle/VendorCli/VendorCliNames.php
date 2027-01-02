<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\VendorCli;

/**
 * The closed list of vendor CLIs VENDOR-CLI-LAUNCH refuses, and the two ways a text
 * is read for them.
 *
 * A name is matched in lower case only. An executable is spelled that way on a
 * case-sensitive file system, and the capitalized product name — "Claude Code",
 * "Codex" — is prose, which is the one thing this rule must leave alone.
 *
 * Both readings answer with the byte offset of every hit inside the text, so a
 * caller can turn it into a line of the file the text came from.
 */
final class VendorCliNames
{
    /** Executables of the vendors' agent CLIs. */
    public const array COMMANDS = ['claude', 'codex', 'agy', 'gemini', 'cursor-agent', 'grok'];

    /** Packages a runner — npx, bunx, npm exec — starts the same CLIs from. */
    public const array PACKAGES = ['@anthropic-ai/claude-code', '@openai/codex', '@google/gemini-cli'];

    /**
     * Characters that join a name to its neighbour, so the name is part of a longer
     * word, a path segment that is not the last, a file name or a variable:
     * `.claude/skills`, `claude-code`, `$codex`, `${codex}`, `gemini.md`. A slash in
     * front is not among them, because `/usr/local/bin/claude` is the command itself.
     */
    private const string JOINED_BEFORE = 'A-Za-z0-9_.@$:{\-';

    private const string JOINED_AFTER = 'A-Za-z0-9_.@:\/\-';

    /** Where one shell command line ends and the next one may begin; `${` opens a variable, not a group. */
    private const string SEGMENT_BREAK = '~[\n;&|()}`]|(?<!\$)\{~';

    /** Words that run the word after them, which stands at command position again. */
    private const array PREFIX_WORDS = [
        'if', 'then', 'else', 'elif', 'do', 'while', 'until', 'time', '!',
        'exec', 'command', 'builtin', 'nohup', 'sudo', 'doas', 'env', 'timeout', 'nice', 'ionice',
        'stdbuf', 'setsid', 'xargs', 'npx', 'bunx', 'pnpx',
    ];

    /** Package managers whose sub-command runs a package's executable. */
    private const array RUNNERS = [
        'npm' => ['exec', 'x'],
        'pnpm' => ['dlx', 'exec'],
        'yarn' => ['dlx', 'exec'],
        'bun' => ['x'],
    ];

    /** Shells whose `-c` makes the next word a command line of its own. */
    private const array SHELLS = ['sh', 'bash', 'dash', 'zsh'];

    /** A word a prefix word takes before its command: an option, a duration or a priority. */
    private const string PREFIX_ARGUMENT = '~^(?:-.*|[0-9]+(?:\.[0-9]+)?[smhd]?)$~';

    private const string ASSIGNMENT = '~^[A-Za-z_][A-Za-z0-9_]*=(.*)$~s';

    private const string QUOTES = '\'"';

    /**
     * A cheap test that the text could hold a hit at all. Every package carries the
     * name of its command, so the command names are the whole list.
     *
     * @param string $text Whole file contents
     * @return bool True when one of the command names occurs anywhere, even inside a longer word
     */
    public static function mentionedIn(string $text): bool
    {
        foreach (self::COMMANDS as $command) {
            if (str_contains($text, $command)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads the text as the argument of a launch: a name anywhere counts, as long as
     * it stands as a word of its own.
     *
     * @param string $text Text of one string literal or one script
     * @return array<int, string> Name or package of every hit, keyed by its byte offset, in text order
     */
    public static function wordHits(string $text): array
    {
        $pattern = '~(?<![' . self::JOINED_BEFORE . '])(' . implode('|', array_map(self::quoted(...), self::COMMANDS)) . ')'
            . '(?![' . self::JOINED_AFTER . '])~';
        preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
        $names = [];
        foreach ($matches[1] as [$name, $offset]) {
            $names[$offset] = $name;
        }

        return self::merged(self::packageHits($text), $names);
    }

    /**
     * Reads the text as shell command lines: a name counts where the shell would run
     * it — first word of a line, after a separator, after a word that runs the next
     * one (`exec`, `timeout 60`, `npx -y`, `bash -c`), or as the value of a
     * `NAME=value` word, which a later `$NAME` would run. A package counts anywhere.
     * Quotes are taken off a word, not followed, so a separator inside a quoted
     * argument splits the line too: the rule prefers a hit it did not need to a miss.
     *
     * @param string $text Text of a shell script, or of one string literal
     * @return array<int, string> Name or package of every hit, keyed by its byte offset, in text order
     */
    public static function commandHits(string $text): array
    {
        $lines = self::withoutComments(str_replace("\\\n", '  ', $text));
        $names = [];
        foreach (preg_split(self::SEGMENT_BREAK, $lines, flags: PREG_SPLIT_OFFSET_CAPTURE) as [$segment, $segmentOffset]) {
            $words = preg_split('~\s+~', $segment, flags: PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE);
            foreach (self::commandWords($words) as $offset => $name) {
                $names[$segmentOffset + $offset] = $name;
            }
        }

        return self::merged(self::packageHits($lines), $names);
    }

    /**
     * @param list<array{0: string, 1: int}> $words Words of one command line with their offsets in it
     * @return array<int, string> Command name of every hit, keyed by its offset in the line
     */
    private static function commandWords(array $words): array
    {
        $hits = [];
        $expectCommand = true;
        $count = count($words);
        $index = 0;
        while ($index < $count) {
            [$word, $offset] = self::unquoted($words[$index]);
            if (preg_match(self::ASSIGNMENT, $word, $assignment) === 1) {
                [$value, $valueOffset] = self::unquoted([$assignment[1], $offset + strlen($word) - strlen($assignment[1])]);
                $hits += self::commandAt($value, $valueOffset);
                $index++;
                continue;
            }
            if (!$expectCommand) {
                $index++;
                continue;
            }

            $hits += self::commandAt($word, $offset);
            $name = self::baseName($word);
            $next = isset($words[$index + 1]) ? self::unquoted($words[$index + 1])[0] : null;
            if (in_array($word, self::PREFIX_WORDS, true)) {
                $index = self::afterPrefixArguments($words, $index + 1);
            } elseif (in_array($next, self::RUNNERS[$name] ?? [], true)) {
                $index = self::afterPrefixArguments($words, $index + 2);
            } elseif (in_array($name, self::SHELLS, true) && $next !== null && preg_match('~^-[a-z]*c[a-z]*$~', $next) === 1) {
                $index += 2;
            } else {
                $expectCommand = false;
                $index++;
            }
        }

        return $hits;
    }

    /**
     * @param string $word A word that stands at command position, possibly a path
     * @param int $offset Offset of the word in the line
     * @return array<int, string> The command name keyed by its offset, or nothing when the word names no vendor CLI
     */
    private static function commandAt(string $word, int $offset): array
    {
        $name = self::baseName($word);

        return in_array($name, self::COMMANDS, true) ? [$offset + strlen($word) - strlen($name) => $name] : [];
    }

    /**
     * @param list<array{0: string, 1: int}> $words Words of one command line with their offsets in it
     * @param int $index Index of the first word after the prefix
     * @return int Index of the first word that is neither an option nor a number
     */
    private static function afterPrefixArguments(array $words, int $index): int
    {
        while (isset($words[$index]) && preg_match(self::PREFIX_ARGUMENT, self::unquoted($words[$index])[0]) === 1) {
            $index++;
        }

        return $index;
    }

    /**
     * A package carries its command's name — `@openai/codex` — and one launch is one hit.
     *
     * @param array<int, string> $packages Package hits, keyed by offset
     * @param array<int, string> $names Command-name hits, keyed by offset
     * @return array<int, string> Both, in text order, without a name that sits inside a package
     */
    private static function merged(array $packages, array $names): array
    {
        foreach ($packages as $packageOffset => $package) {
            foreach (array_keys($names) as $offset) {
                if ($offset > $packageOffset && $offset < $packageOffset + strlen($package)) {
                    unset($names[$offset]);
                }
            }
        }
        $hits = $packages + $names;
        ksort($hits);

        return $hits;
    }

    /**
     * @param string $text Text to search
     * @return array<int, string> Package of every hit, keyed by its byte offset
     */
    private static function packageHits(string $text): array
    {
        $pattern = '~(?<![A-Za-z0-9_.@\/\-])(' . implode('|', array_map(self::quoted(...), self::PACKAGES)) . ')'
            . '(?![A-Za-z0-9_.\/\-])~';
        preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
        $hits = [];
        foreach ($matches[1] as [$package, $offset]) {
            $hits[$offset] = $package;
        }

        return $hits;
    }

    /**
     * Blanks every `#` comment, keeping offsets and line breaks. A `#` opens one only
     * at the start of a word and outside quotes, so `$#` and `${#name}` stay code.
     *
     * @param string $text Shell text
     * @return string The same text, comments replaced by spaces
     */
    private static function withoutComments(string $text): string
    {
        $quote = null;
        $length = strlen($text);
        for ($index = 0; $index < $length; $index++) {
            $char = $text[$index];
            if ($quote !== null) {
                if ($char === '\\' && $quote === '"') {
                    $index++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '\\') {
                $index++;
            } elseif ($char === '\'' || $char === '"') {
                $quote = $char;
            } elseif ($char === '#' && ($index === 0 || preg_match('~[\s;&|(]~', $text[$index - 1]) === 1)) {
                $end = strpos($text, "\n", $index);
                $end = $end === false ? $length : $end;
                $text = substr_replace($text, str_repeat(' ', $end - $index), $index, $end - $index);
                $index = $end;
            }
        }

        return $text;
    }

    /**
     * @param array{0: string, 1: int} $word A word and its offset
     * @return array{0: string, 1: int} The word without its surrounding quotes, and the offset of what is left
     */
    private static function unquoted(array $word): array
    {
        $opening = strlen($word[0]) - strlen(ltrim($word[0], self::QUOTES));

        return [trim($word[0], self::QUOTES), $word[1] + $opening];
    }

    /**
     * @param string $word A command word, possibly a path
     * @return string The last path segment, which is what the shell looks the command up by
     */
    private static function baseName(string $word): string
    {
        $slash = strrpos($word, '/');

        return $slash === false ? $word : substr($word, $slash + 1);
    }

    /**
     * @param string $name Literal text for a pattern
     * @return string The text escaped for a `~`-delimited pattern
     */
    private static function quoted(string $name): string
    {
        return preg_quote($name, '~');
    }
}
