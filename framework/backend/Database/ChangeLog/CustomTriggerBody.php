<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

/**
 * Tokenizes and checks a custom trigger body in the installation session's SQL mode.
 *
 * @internal
 */
final class CustomTriggerBody
{
    public const string STATEMENT_PROBLEM = 'expected one statement CREATE TRIGGER `<name>` BEFORE|AFTER INSERT|UPDATE|DELETE ON `<table>` '
        . 'FOR EACH ROW BEGIN … END; or a tombstone DROP TRIGGER IF EXISTS `<name>`;';

    private const string TOKEN_PATTERN = <<<'REGEX'
        ~\G(?:
            (?<trivia>[%2$s]++|(?:\#|--(?=[%3$s]|\z))[^\n]*+|/\*(?!!|M!)(?>.*?\*/))
            | (?<executable>/\*(?:!|M!))
            | (?<parameter>%4$s)
            | (?<binary>[XxBb]'[^']*+(?:'|\z))
            | (?<null_shortcut>\\N)
            | (?<literal>(?<national>[Nn])?%5$s | %6$s)
            | (?<identifier>%7$s)
            # Numeric dots and range delimiters do not qualify an identifier.
            | (?<number>
                (?:[0-9]++\.(?!\.)[0-9]*+|\.[0-9]++)(?:[Ee][+-]?[0-9]++)?
                | [0-9]++[Ee][+-]?[0-9]++
                | 0(?:x[0-9A-Fa-f]++|b[01]++)(?!%1$s)
            )
            | \.\.
            # Variable names and components after an adjacent dot cannot be introducers.
            | (?<variable>@@%1$s(?:\.%1$s)*+ | @(?:\.|%1$s)++)
            | (?<word>%1$s)(?:\.%1$s)*+ | (?<qualification>\.%1$s(?:\.%1$s)*+)
            | <=> | <= | >= | <> | != | && | \|\| | :=
            | (?!/\*)[^'"`]
        )~sx
        REGEX;
    private const string SUPPLEMENTARY_UTF8 = '~(?:\xf0[\x90-\xbf]|[\xf1-\xf3][\x80-\xbf]|\xf4[\x80-\x8f])[\x80-\xbf]{2}~';
    private const string REWRITTEN_SINGLE = 'rewritten_single';
    private const string REWRITTEN_DOUBLE = 'rewritten_double';
    // MariaDB renders string escapes in ACTION_STATEMENT from the decoded literal.
    private const string PRESERVED_ESCAPES = '%0Z_nrt';
    private const string REWRITTEN_LITERAL_BYTES = '\x00\x09\x0a\x1a';
    private const string LATIN1 = 'latin1';
    private const string SWE7 = 'swe7';
    private const string UTF8MB4 = 'utf8mb4';
    private const string QUALIFIER = '.';
    private const array UTF8_INTRODUCERS = ['utf8', 'utf8mb3', self::UTF8MB4];
    // The other primary charset names in MariaDB's bundled tables.
    private const array MULTIBYTE_INTRODUCERS = [
        'big5', 'cp932', 'eucjpms', 'euckr', 'gb2312', 'gbk', 'sjis', 'ucs2', 'ujis',
        'utf16', 'utf16le', 'utf32', ...self::UTF8_INTRODUCERS,
    ];
    // Identifier bytes beyond ASCII letters and digits from MariaDB's single-byte ctype tables.
    private const string LATIN_LETTERS = '\xc0-\xd6\xd8-\xf6\xf8-\xff';
    private const array SINGLE_BYTE_WORD_BYTES = [
        self::LATIN1 => '\x83\x8a\x8c\x8e\x9a\x9c\x9e\x9f' . self::LATIN_LETTERS,
        'armscii8' => '\xb2-\xfd',
        'ascii' => '',
        'binary' => '',
        'cp1250' => '\x8a\x8c-\x8f\x9a\x9c-\x9f\xa3\xa5\xa7\xaa\xaf\xb3\xb9\xba\xbc\xbe-\xd6\xd8-\xf6\xf8-\xfe',
        'cp1251' => '\x80\x81\x83\x8a\x8c-\x90\x9a\x9c-\x9f\xa1-\xa3\xa5\xa8\xaa\xaf\xb2-\xb4\xb8\xba\xbc-\xff',
        'cp1256' => '\x81\x83\x8c-\x8e\x90\x9c\xc1-\xd6\xd8-\xf6\xf8-\xfc',
        'cp1257' => '\xa8\xaa\xaf\xb8\xba\xbf-\xd6\xd8-\xf6\xf8-\xfe',
        'cp850' => '\x80-\x9b\x9d\xa0-\xa5\xb5-\xb7\xc6\xc7\xd0-\xd8\xde\xe0-\xe5\xe7-\xed',
        'cp852' => '\x80-\x9d\x9f-\xa9\xab-\xad\xb5-\xb8\xbd\xbe\xc6\xc7\xd0-\xd8\xdd\xde\xe0-\xee\xfb-\xfd',
        'cp866' => '\x80-\xaf\xe0-\xf7',
        'dec8' => self::LATIN_LETTERS,
        'geostd8' => '\xc0-\xe5',
        'greek' => '\xb6\xb8-\xba\xbc\xbe-\xd1\xd3-\xfe',
        'hebrew' => '\xe0-\xfa',
        'hp8' => '\xc5\xcc\xce-\xd0\xd3\xd4\xd7\xd8\xda-\xdc',
        'keybcs2' => '\x80-\xab\xe0-\xe5\xe7-\xeb\xed\xee',
        'koi8r' => '\xa3\xb3\xc0-\xff',
        'koi8u' => '\xa3\xa4\xa6\xa7\xad\xb3\xb4\xb6\xb7\xbd\xc0-\xff',
        'latin2' => '\xa1\xa3\xa5\xa6\xa9-\xac\xae\xaf\xb1\xb3\xb5\xb6\xb9-\xbc\xbe-\xcf\xd1-\xd6\xd8-\xde\xe0-\xf6\xf8-\xfe',
        'latin5' => self::LATIN_LETTERS,
        'latin7' => '\x80\xaa\xaf\xba\xbf-\xd6\xd8-\xf6\xf8-\xfe',
        'macce' => '\x80-\x9f\xa2\xa7\xab\xae-\xb1\xb4\xb5\xb8-\xc1\xc4\xc5\xcb-\xcf\xd8-\xdb\xde-\xe1\xe4-\xfe',
        'macroman' => '\x81-\x9f\xa7\xae\xaf\xbe\xbf\xc4\xcc\xcd\xd8\xd9\xe6-\xef\xf1-\xf5',
        self::SWE7 => '\x5b\x5d\x5e\x7b\x7d\x7e',
        'tis620' => '',
    ];
    private const string ASCII_SPACE = '\x09-\x0d\x20';
    private const array NON_ASCII_SPACE = [
        self::LATIN1 => '\xa0',
        'armscii8' => '\xa0',
        'cp1250' => '\xa0',
        'cp852' => '\xff',
        'cp866' => '\xff',
        'dec8' => '\xa0',
        'geostd8' => '\xa0',
        'greek' => '\xa0',
        'hebrew' => '\xa0',
        'keybcs2' => '\xff',
        'latin2' => '\xa0',
        'latin5' => '\xa0',
        'latin7' => '\xa0',
    ];
    private const array NON_ASCII_CONTROL = [
        'cp1250' => '\x80\x81\x83\x88\x90\x98',
        'cp850' => '\xff',
        'hebrew' => '\xfd\xfe',
        'hp8' => '\x80-\xa0\xb1\xb2\xf2-\xf5\xff',
        'latin7' => '\x81\x83\x88\x8a\x8c\x90\x98\x9a\x9c\x9f\xa1\xa5',
        'macroman' => '\x80\xcb\xe5',
    ];
    private const array NO_DEL_CONTROL = ['cp1251', 'cp1257', 'cp852', 'cp866', 'keybcs2', 'latin2', 'macce', 'macroman'];
    // MariaDB's latin1 decoder is based on CP1252. These bytes need three utf8mb3 output bytes.
    private const string LATIN1_THREE_BYTE_UTF8 = '~[\x80\x82\x84-\x87\x89\x8b\x91-\x97\x99\x9b]~';
    private const string SHIFT_JIS_PAIR = '[\x81-\x9f\xe0-\xfc][\x40-\x7e\x80-\xfc]';
    private const array CLIENT_CHARSET_PAIRS = [
        'big5' => '[\xa1-\xf9][\x40-\x7e\xa1-\xfe]',
        'cp932' => self::SHIFT_JIS_PAIR,
        'gbk' => '[\x81-\xfe][\x40-\x7e\x80-\xfe]',
        'sjis' => self::SHIFT_JIS_PAIR,
    ];

    /**
     * Checks source restrictions before PREPARE validates the syntax and statement boundary.
     *
     * @param string $body Verbatim body from the opening BEGIN through the required final END;
     * @param string $sqlMode Comma-separated modes reported by MariaDB
     * @param string $clientCharset MariaDB client character set for the statement
     * @return ?string File problem or null when the source is ready for PREPARE
     */
    public static function installationProblem(string $body, string $sqlMode, string $clientCharset): ?string
    {
        $tokens = self::tokens($body, $sqlMode, $clientCharset);
        if ($tokens === null) {
            return self::STATEMENT_PROBLEM;
        }

        $problem = null;
        $introducer = null;
        foreach ($tokens as $token) {
            if ($token->kind === CustomTriggerTokenKind::ExecutableComment) {
                return 'executable comments /*! … */ and /*M! … */ are not allowed in a custom trigger; write the code as plain SQL';
            }
            if ($problem !== null) {
                continue;
            }
            if ($token->kind === CustomTriggerTokenKind::Parameter) {
                $problem = 'parameter markers are not allowed in a custom trigger';
                continue;
            }
            if ($token->rewritten !== null) {
                $problem = match ($token->rewritten) {
                    '\\"' => 'the MariaDB catalog rewrites backslash-escaped double quotes in string literals',
                    '\\\\' => 'the MariaDB catalog rewrites escaped backslash pairs in string literals',
                    default => 'the MariaDB catalog rewrites this string literal',
                };
                continue;
            }
            if ($token->nationalString !== null) {
                // N strings use the national utf8mb3 decoder and leave the pending introducer alone.
                $utf8Literal = $token->nationalString || $introducer === null
                    ? $clientCharset === self::UTF8MB4
                    : in_array($introducer, self::UTF8_INTRODUCERS, true);
                if ($utf8Literal && preg_match(self::SUPPLEMENTARY_UTF8, $token->text) === 1) {
                    $problem = 'the MariaDB catalog loses supplementary Unicode characters in string literals';
                } elseif (!$token->nationalString && ($introducer ?? $clientCharset) === self::LATIN1
                    && self::latin1LiteralExceedsCatalogBuffer(
                        $token->text,
                        self::CLIENT_CHARSET_PAIRS[$clientCharset] ?? null,
                        self::backslashEscapes(explode(',', $sqlMode)),
                    )
                ) {
                    $problem = 'the MariaDB catalog truncates string literals that exceed its utf8mb3 buffer';
                }
                if (!$token->nationalString) {
                    $introducer = null;
                }
                continue;
            }
            $charset = self::literalIntroducer($token);
            if ($charset !== null) {
                $introducer = $charset;
            }
        }

        return $problem;
    }

    /**
     * Emits source tokens in order, skipping whitespace and ordinary comments.
     * Any suffix where matching stopped is emitted as Unrecognized for the reader.
     *
     * @param string $body Verbatim trigger body
     * @param string $sqlMode Comma-separated modes reported by MariaDB
     * @param string $clientCharset MariaDB client character set for the statement
     * @return list<CustomTriggerToken>|null Tokens by zero-based index, or null if matching failed
     */
    public static function tokens(string $body, string $sqlMode, string $clientCharset): ?array
    {
        $modes = explode(',', $sqlMode);
        $pair = self::CLIENT_CHARSET_PAIRS[$clientCharset] ?? null;
        $backslashEscapes = self::backslashEscapes($modes);
        $ansiQuotes = in_array('ANSI_QUOTES', $modes, true);
        $wordBytes = self::SINGLE_BYTE_WORD_BYTES[$clientCharset] ?? '\x80-\xff';
        $wordPattern = $pair === null ? '[A-Za-z0-9_$' . $wordBytes . ']++'
            : '(?:' . $pair . '|[A-Za-z0-9_$]++|[\x80-\xff])++';
        $nonAsciiSpace = self::NON_ASCII_SPACE[$clientCharset] ?? null;
        $commentSpaceOrControl = '\x01-\x20' . $nonAsciiSpace . (self::NON_ASCII_CONTROL[$clientCharset] ?? null);
        if (!in_array($clientCharset, self::NO_DEL_CONTROL, true)) {
            $commentSpaceOrControl .= '\x7f';
        }
        $quotedIdentifiers = [self::quotedPattern('`', '`', $pair)];
        if ($ansiQuotes) {
            $quotedIdentifiers[] = self::quotedPattern('"', '"', $pair);
        }
        if ($clientCharset !== self::SWE7 && in_array('MSSQL', $modes, true)) {
            $quotedIdentifiers[] = self::quotedPattern('[', ']', $pair);
        }
        $quotedIdentifierPattern = implode('|', $quotedIdentifiers);
        $parameterPattern = '\?';
        if (in_array('ORACLE', $modes, true)) {
            // The Oracle grammar takes an identifier or NUM after the colon.
            // A single dot introduces a field reference. Two dots form a range delimiter.
            $parameterPattern .= '|:(?&trivia)*+(?:' . $wordPattern . '|' . $quotedIdentifierPattern . ')(?!(?&trivia)*+\.(?!\.))';
        }
        if (preg_match_all(
            sprintf(
                self::TOKEN_PATTERN,
                $wordPattern,
                self::ASCII_SPACE . $nonAsciiSpace,
                $commentSpaceOrControl,
                $parameterPattern,
                self::quotedPattern("'", "'", $pair, $backslashEscapes ? self::REWRITTEN_SINGLE : null),
                $ansiQuotes ? '(?!)' : self::quotedPattern('"', '"', $pair, $backslashEscapes ? self::REWRITTEN_DOUBLE : null),
                $quotedIdentifierPattern,
            ),
            $body,
            $matches,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
        ) === false) {
            return null;
        }

        $tokens = [];
        $offset = 0;
        foreach ($matches as $match) {
            $text = $match[0];
            $start = $offset;
            $offset += strlen($text);
            if (isset($match['trivia']) && !isset($match['parameter'])) {
                continue;
            }
            if (isset($match['word']) || isset($match['qualification'])) {
                $word = $match['word'];
                if ($word !== null) {
                    $tokens[] = new CustomTriggerToken(
                        ctype_digit($word) ? CustomTriggerTokenKind::Literal : CustomTriggerTokenKind::Word,
                        $word,
                        $start,
                    );
                    $start += strlen($word);
                }
                if ($start < $offset) {
                    // No supported multibyte pair contains an ASCII dot.
                    $suffix = substr($body, $start + 1, $offset - $start - 1);
                    foreach (explode(self::QUALIFIER, $suffix) as $component) {
                        $tokens[] = new CustomTriggerToken(CustomTriggerTokenKind::Symbol, self::QUALIFIER, $start);
                        $tokens[] = new CustomTriggerToken(CustomTriggerTokenKind::Word, $component, $start + 1, qualified: true);
                        $start += 1 + strlen($component);
                    }
                }
                continue;
            }
            $tokens[] = new CustomTriggerToken(
                match (true) {
                    isset($match['executable']) => CustomTriggerTokenKind::ExecutableComment,
                    isset($match['parameter']) => CustomTriggerTokenKind::Parameter,
                    isset($match['identifier']) => CustomTriggerTokenKind::QuotedIdentifier,
                    isset($match['literal']), isset($match['binary']), isset($match['number']), isset($match['null_shortcut'])
                        => CustomTriggerTokenKind::Literal,
                    isset($match['variable']) => CustomTriggerTokenKind::Variable,
                    default => CustomTriggerTokenKind::Symbol,
                },
                $text,
                $start,
                nationalString: isset($match['literal']) ? isset($match['national']) : null,
                rewritten: $match[self::REWRITTEN_SINGLE] ?? $match[self::REWRITTEN_DOUBLE] ?? null,
            );
        }
        if ($offset < strlen($body)) {
            $tokens[] = new CustomTriggerToken(CustomTriggerTokenKind::Unrecognized, substr($body, $offset), $offset);
        }

        return $tokens;
    }

    /**
     * @param CustomTriggerToken $token Source token
     * @return ?string Character set named by an unqualified literal introducer
     */
    public static function literalIntroducer(CustomTriggerToken $token): ?string
    {
        if ($token->kind !== CustomTriggerTokenKind::Word || $token->qualified || $token->text[0] !== '_') {
            return null;
        }

        $charset = strtolower(substr($token->text, 1));
        return isset(self::SINGLE_BYTE_WORD_BYTES[$charset]) || in_array($charset, self::MULTIBYTE_INTRODUCERS, true)
            ? $charset
            : null;
    }

    /**
     * Keeps the source encoding and decodes doubled identifier delimiters.
     *
     * @param CustomTriggerToken $token Source token
     * @param string $clientCharset MariaDB client character set for the statement
     * @return ?string Identifier name when the token can be decoded
     */
    public static function identifierName(CustomTriggerToken $token, string $clientCharset): ?string
    {
        if ($token->kind === CustomTriggerTokenKind::Word) {
            return $token->text;
        }
        if ($token->kind !== CustomTriggerTokenKind::QuotedIdentifier) {
            return null;
        }

        $close = substr($token->text, -1);
        $name = substr($token->text, 1, -1);
        $pair = self::CLIENT_CHARSET_PAIRS[$clientCharset] ?? null;
        if ($pair === null) {
            return str_replace($close . $close, $close, $name);
        }

        // A delimiter byte within a multibyte character never starts a doubled quote.
        $quote = preg_quote($close, '~');
        return preg_replace('~' . $pair . '(*SKIP)(*F)|' . $quote . $quote . '~', $close, $name);
    }

    /**
     * @param list<string> $modes Modes reported by MariaDB
     * @return bool Whether ordinary string literals interpret backslash escapes
     */
    private static function backslashEscapes(array $modes): bool
    {
        return !in_array('NO_BACKSLASH_ESCAPES', $modes, true);
    }

    /**
     * MariaDB allocates two output bytes per unescaped input byte. Escaped
     * controls and doubled quotes use exactly their share of that buffer.
     *
     * @param string $literal Ordinary text token including its quotes
     * @param ?string $pair Client charset pattern for multibyte punctuation
     * @param bool $backslashEscapes Whether MariaDB unescapes backslashes
     * @return bool Whether conversion to utf8mb3 exhausts the catalog buffer
     */
    private static function latin1LiteralExceedsCatalogBuffer(string $literal, ?string $pair, bool $backslashEscapes): bool
    {
        $quote = preg_quote($literal[0], '~');
        $neutral = $quote . $quote;
        if ($backslashEscapes) {
            $neutral .= '|\\\\[0Znrt]|[\x00\x09\x0a\x0d\x1a]';
        }
        $pattern = '~' . ($pair === null ? '' : $pair . '(*SKIP)(*F)|') . $neutral . '~';
        $bytes = preg_replace($pattern, '', substr($literal, 1, -1));

        // A three-byte character spends one byte of budget saved by an ASCII character.
        return $bytes !== null && preg_match_all(self::LATIN1_THREE_BYTE_UTF8, $bytes) > preg_match_all('~[\x00-\x7f]~', $bytes);
    }

    /**
     * @param string $open Opening quote
     * @param string $close Closing quote, doubled for a literal quote
     * @param ?string $pair Client charset pattern for a character that can contain a punctuation byte
     * @param ?string $escapeCapture Capture name for rewritten text, or null when backslashes are literal
     * @return string SQL token pattern
     */
    private static function quotedPattern(string $open, string $close, ?string $pair, ?string $escapeCapture = null): string
    {
        $opening = preg_quote($open, '~');
        $closing = preg_quote($close, '~');
        $excluded = $closing;
        $pieces = [];
        if ($pair !== null) {
            // Match a multibyte character at the current position before testing for a delimiter.
            $pieces[] = $pair;
            $pieces[] = '[\x80-\xff]';
            $excluded .= '\x80-\xff';
        }
        if ($escapeCapture !== null) {
            $pieces[] = '(?<' . $escapeCapture . '>\\\\[^' . self::PRESERVED_ESCAPES . ']|[' . self::REWRITTEN_LITERAL_BYTES . '])';
            $pieces[] = '\\\\[' . self::PRESERVED_ESCAPES . ']';
            $excluded .= '\\\\' . self::REWRITTEN_LITERAL_BYTES;
        }
        $pieces[] = $closing . $closing;
        $pieces[] = "[^{$excluded}]++";

        return $opening . '(?:' . implode('|', $pieces) . ')*+' . $closing;
    }
}
