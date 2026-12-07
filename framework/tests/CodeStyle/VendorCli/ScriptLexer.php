<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\VendorCli;

/**
 * Splits a JavaScript/TypeScript or Python source into code and string literals —
 * as much lexing as the VENDOR-CLI-LAUNCH forms need, and no more.
 *
 * Comments are blanked, and so is every literal: a call's parentheses are then
 * matched on code alone, and a name written in a comment or a regular expression
 * never reaches the rule. Each literal keeps the offset of its first character, so
 * a hit inside it turns into a line of the file. Blanking keeps every line break.
 *
 * A JavaScript template literal is one literal, its `${…}` parts included: what is
 * judged is the text a launch would receive, and a name inside the expression is
 * rare enough to be read as a hit. A quote that is not closed on its line closes
 * there, so a stray apostrophe in JSX text costs one line rather than the file.
 */
final class ScriptLexer
{
    /** Previous code characters after which a slash opens a regular expression rather than a division. */
    private const string REGEX_AFTER = '(,=:[!&|?{};+-*%<>~^';

    /** Previous words after which a slash opens a regular expression. */
    private const array REGEX_AFTER_WORDS = [
        'return', 'typeof', 'case', 'do', 'else', 'in', 'of', 'new', 'delete', 'void', 'throw', 'instanceof', 'yield',
        'await',
    ];

    /** What the last code before a slash was, when it was not a single character. */
    private const string AFTER_WORD = 'word';

    private const string AFTER_LITERAL = 'literal';

    /**
     * @param string $code The source with comments and literals replaced by spaces
     * @param array<int, string> $literals Contents of every literal, keyed by the offset of its first character
     * @param string $text The source as read
     */
    private function __construct(
        private readonly string $code,
        private readonly array $literals,
        private readonly string $text,
    ) {
    }

    /**
     * @param string $text JavaScript or TypeScript source
     * @return self The source split
     */
    public static function forJavaScript(string $text): self
    {
        $code = $text;
        $literals = [];
        $length = strlen($text);
        $previous = null;
        $word = '';
        $inWord = false;
        $index = 0;
        while ($index < $length) {
            $char = $text[$index];
            $next = $text[$index + 1] ?? null;
            if ($char === '/' && ($next === '/' || $next === '*')) {
                $close = $next === '/' ? self::lineEnd($text, $index) : strpos($text, '*/', $index + 2);
                $end = $close === false ? $length : ($next === '/' ? $close : $close + 2);
                $code = self::blanked($code, $index, $end);
                $inWord = false;
                $index = $end;
                continue;
            }
            if ($char === '"' || $char === '\'' || $char === '`') {
                $end = $char === '`' ? self::templateEnd($text, $index) : self::quotedEnd($text, $index, $char);
                $literals[$index + 1] = self::contents($text, $index, $end, 1);
            } elseif ($char === '/' && self::opensRegex($previous, $word)) {
                $end = self::regexEnd($text, $index);
            } else {
                if (ctype_alnum($char) || $char === '_' || $char === '$') {
                    $word = $inWord ? $word . $char : $char;
                    $previous = self::AFTER_WORD;
                } elseif (!ctype_space($char)) {
                    $previous = $char;
                }
                $inWord = $previous === self::AFTER_WORD && !ctype_space($char);
                $index++;
                continue;
            }
            $code = self::blanked($code, $index, $end);
            $previous = self::AFTER_LITERAL;
            $inWord = false;
            $index = $end;
        }

        return new self($code, $literals, $text);
    }

    /**
     * @param string $text Python source
     * @return self The source split
     */
    public static function forPython(string $text): self
    {
        $code = $text;
        $literals = [];
        $length = strlen($text);
        $index = 0;
        while ($index < $length) {
            $char = $text[$index];
            if ($char === '#') {
                $end = self::lineEnd($text, $index);
            } elseif ($char === '"' || $char === '\'') {
                $triple = $char . $char . $char;
                $quote = substr($text, $index, strlen($triple)) === $triple ? $triple : $char;
                $end = self::pythonQuotedEnd($text, $index, $quote);
                $literals[$index + strlen($quote)] = self::contents($text, $index, $end, strlen($quote));
            } else {
                $index++;
                continue;
            }
            $code = self::blanked($code, $index, $end);
            $index = $end;
        }

        return new self($code, $literals, $text);
    }

    /**
     * @return string The source with comments and literals replaced by spaces, line breaks kept
     */
    public function code(): string
    {
        return $this->code;
    }

    /**
     * @return array<int, string> Contents of every literal, keyed by the offset of its first character
     */
    public function literals(): array
    {
        return $this->literals;
    }

    /**
     * @param int $offset Byte offset in the source
     * @return int 1-based line the offset sits on
     */
    public function lineAt(int $offset): int
    {
        return substr_count($this->text, "\n", 0, $offset) + 1;
    }

    /**
     * @param string|null $previous Last code character, {@see self::AFTER_WORD} after an identifier, {@see self::AFTER_LITERAL} after a literal
     * @param string $word The identifier last passed, read when $previous is {@see self::AFTER_WORD}
     * @return bool True when a slash here opens a regular expression
     */
    private static function opensRegex(?string $previous, string $word): bool
    {
        if ($previous === null) {
            return true;
        }
        if ($previous === self::AFTER_WORD) {
            return in_array($word, self::REGEX_AFTER_WORDS, true);
        }

        return strlen($previous) === 1 && str_contains(self::REGEX_AFTER, $previous);
    }

    /**
     * @param string $text Source
     * @param int $index Offset of the opening quote
     * @param string $quote The quote character
     * @return int Offset just past the closing quote, or of the line break that ends an unclosed literal
     */
    private static function quotedEnd(string $text, int $index, string $quote): int
    {
        $length = strlen($text);
        for ($cursor = $index + 1; $cursor < $length; $cursor++) {
            $char = $text[$cursor];
            if ($char === '\\') {
                $cursor++;
            } elseif ($char === $quote) {
                return $cursor + 1;
            } elseif ($char === "\n") {
                return $cursor;
            }
        }

        return $length;
    }

    /**
     * @param string $text Source
     * @param int $index Offset of the opening quote
     * @param string $quote One quote character, or three of them
     * @return int Offset just past the closing quote; a one-quote literal ends unclosed at its line break
     */
    private static function pythonQuotedEnd(string $text, int $index, string $quote): int
    {
        if (strlen($quote) === 1) {
            return self::quotedEnd($text, $index, $quote);
        }

        $length = strlen($text);
        for ($cursor = $index + strlen($quote); $cursor < $length; $cursor++) {
            if ($text[$cursor] === '\\') {
                $cursor++;
            } elseif (substr($text, $cursor, strlen($quote)) === $quote) {
                return $cursor + strlen($quote);
            }
        }

        return $length;
    }

    /**
     * @param string $text Source
     * @param int $index Offset of the opening quote
     * @param int $end Offset just past the literal
     * @param int $quoteLength Length of the opening quote, which a closed literal repeats at its end
     * @return string What stands between the quotes; an unclosed literal keeps everything after its opening
     */
    private static function contents(string $text, int $index, int $end, int $quoteLength): string
    {
        $opening = substr($text, $index, $quoteLength);
        $closed = $end - $index >= 2 * $quoteLength && substr($text, $end - $quoteLength, $quoteLength) === $opening;

        return substr($text, $index + $quoteLength, $end - $index - $quoteLength - ($closed ? $quoteLength : 0));
    }

    /**
     * @param string $text Source
     * @param int $index Offset of the opening backtick
     * @return int Offset just past the closing backtick, or the end of the source
     */
    private static function templateEnd(string $text, int $index): int
    {
        $length = strlen($text);
        for ($cursor = $index + 1; $cursor < $length; $cursor++) {
            $char = $text[$cursor];
            if ($char === '\\') {
                $cursor++;
            } elseif ($char === '`') {
                return $cursor + 1;
            } elseif ($char === '$' && ($text[$cursor + 1] ?? null) === '{') {
                $cursor = self::substitutionEnd($text, $cursor + 2) - 1;
            }
        }

        return $length;
    }

    /**
     * @param string $text Source
     * @param int $index Offset just past the `${` of a template substitution
     * @return int Offset just past the `}` that closes it
     */
    private static function substitutionEnd(string $text, int $index): int
    {
        $length = strlen($text);
        $depth = 1;
        $cursor = $index;
        while ($cursor < $length) {
            $char = $text[$cursor];
            if ($char === '"' || $char === '\'') {
                $cursor = self::quotedEnd($text, $cursor, $char);
                continue;
            }
            if ($char === '`') {
                $cursor = self::templateEnd($text, $cursor);
                continue;
            }
            if ($char === '{') {
                $depth++;
            } elseif ($char === '}' && --$depth === 0) {
                return $cursor + 1;
            }
            $cursor++;
        }

        return $length;
    }

    /**
     * @param string $text Source
     * @param int $index Offset of the opening slash
     * @return int Offset just past the flags, or past the slash alone when no expression closes on the line
     */
    private static function regexEnd(string $text, int $index): int
    {
        $length = strlen($text);
        $inClass = false;
        for ($cursor = $index + 1; $cursor < $length; $cursor++) {
            $char = $text[$cursor];
            if ($char === '\\') {
                $cursor++;
            } elseif ($char === "\n") {
                return $index + 1;
            } elseif ($char === '[') {
                $inClass = true;
            } elseif ($char === ']') {
                $inClass = false;
            } elseif ($char === '/' && !$inClass) {
                $cursor++;
                while ($cursor < $length && ctype_alpha($text[$cursor])) {
                    $cursor++;
                }

                return $cursor;
            }
        }

        return $index + 1;
    }

    /**
     * @param string $text Source
     * @param int $index Offset inside a line
     * @return int Offset of the line break that ends the line, or the end of the source
     */
    private static function lineEnd(string $text, int $index): int
    {
        $end = strpos($text, "\n", $index);

        return $end === false ? strlen($text) : $end;
    }

    /**
     * @param string $code Source being blanked
     * @param int $start First offset to blank
     * @param int $end Offset just past the last one
     * @return string The source with that span replaced by spaces, line breaks kept
     */
    private static function blanked(string $code, int $start, int $end): string
    {
        $span = preg_replace('~[^\n]~', ' ', substr($code, $start, $end - $start));

        return substr_replace($code, (string)$span, $start, $end - $start);
    }
}
