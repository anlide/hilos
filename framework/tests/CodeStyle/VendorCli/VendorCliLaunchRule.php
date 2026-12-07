<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\VendorCli;

use JsonException;

/**
 * Enforces vendor-cli-launch.md: code in this repository never starts a vendor's AI CLI.
 *
 * Automation runs this code — the suites, the test-suite runner, composer and npm
 * scripts — on branches nobody has read yet, and a vendor session is legitimate only
 * when a person starts it. The rule reads a closed set of launch forms lexically and
 * fails on a vendor name in any of them; it is no analysis of where a value flows.
 *
 * Two strengths of reading, chosen by the form:
 * - inside a launch — the arguments of a launching call, a backtick command, a
 *   `command` entry, a package script — a name counts anywhere, as a word of its own
 *   ({@see VendorCliNames::wordHits()});
 * - in a shell script, and in every string of a file that launches anything, a name
 *   counts where a shell would run it ({@see VendorCliNames::commandHits()}). That
 *   second reading catches the command kept in a constant or an argv array the call
 *   receives by name, without reading a sentence that merely mentions a vendor.
 *
 * Like the markdown rules, it yields finished report lines and has no baseline: the
 * tree is clean, and a debt list would read as permission for the next launch.
 */
final class VendorCliLaunchRule
{
    public const string ID = 'VENDOR-CLI-LAUNCH';

    private const string DOC = 'docs/agents/code-style/vendor-cli-launch.md';

    /** PHP builtins that start a process, read in call position. */
    private const array PHP_LAUNCH_FUNCTIONS = ['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec'];

    /** Short name of the class both `Hilos\Core\Process` and Symfony start a process with. */
    private const string PROCESS_CLASS = 'Process';

    /** Symfony's factory that hands a whole command line to a shell. */
    private const string SHELL_COMMAND_FACTORY = 'fromShellCommandline';

    /** Tokens that make a name a method, a constant, a class or a declaration rather than a call of the builtin. */
    private const array NOT_A_GLOBAL_CALL = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST];

    private const array PHP_NAME_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];

    private const array PHP_LITERAL_TOKENS = [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE];

    /** The module specifier that makes a JavaScript file a launching one. */
    private const string JS_PROCESS_MODULE = '~^(?:node:)?child_process$~';

    /** The `child_process` functions, bare or as a member of the module, read only in a file that names the module. */
    private const string JS_LAUNCH_CALL = '~(?<![\w$])(exec|execSync|spawn|spawnSync|execFile|execFileSync|fork)\s*\(~';

    private const string PYTHON_LAUNCH_CALL = '~(?<![\w.])('
        . 'subprocess\s*\.\s*(?:run|call|check_call|check_output|Popen|getoutput|getstatusoutput)'
        . '|os\s*\.\s*(?:system|popen|exec[lv]p?e?|spawn[lv]p?e?|posix_spawnp?)'
        . '|(?:asyncio\s*\.\s*)?create_subprocess_(?:exec|shell)'
        . '|Popen|check_output|check_call'
        . ')\s*\(~';

    /** The key a step's command line is declared under: the test-suite graph, Playwright's `webServer`. */
    private const string COMMAND_KEY = 'command';

    private const string JS_COMMAND_KEY = '~(?<![\w$.])command\s*:(?!:)~';

    /** What follows a quoted key that makes it a key: a colon, not a second one. */
    private const string AFTER_QUOTED_KEY = '~\G\s*:(?!:)~';

    private const string LAUNCH_MESSAGE = '%s launches the vendor CLI %s';

    private const string COMMAND_ENTRY_MESSAGE = 'a command entry names the vendor CLI %s';

    private const string COMMAND_STRING_MESSAGE = 'a string reads as a command of the vendor CLI %s, in a file that launches processes';

    private const string SHELL_MESSAGE = 'the vendor CLI %s stands where the shell runs a command';

    private const string SCRIPT_MESSAGE = 'script "%s" launches the vendor CLI %s';

    private const string MANIFEST_MESSAGE = 'the manifest does not parse as JSON, so its scripts cannot be judged';

    /**
     * @param VendorCliSources $sources Files to read
     */
    public function __construct(private readonly VendorCliSources $sources)
    {
    }

    /**
     * @return string Rule id
     */
    public function id(): string
    {
        return self::ID;
    }

    /**
     * @return string Owning document
     */
    public function doc(): string
    {
        return self::DOC;
    }

    /**
     * A file that names no vendor CLI anywhere, even inside a longer word, cannot hold
     * a hit and is not lexed.
     *
     * @return iterable<string> One line per hit, file by file in path order, by line inside a file
     */
    public function check(): iterable
    {
        foreach ($this->sources->files() as $path => $language) {
            $text = $this->sources->read($path);
            if (!VendorCliNames::mentionedIn($text)) {
                continue;
            }
            $hits = match ($language) {
                SourceLanguage::Php => $this->phpHits($text),
                SourceLanguage::JavaScript => $this->scriptHits(ScriptLexer::forJavaScript($text), true),
                SourceLanguage::Python => $this->scriptHits(ScriptLexer::forPython($text), false),
                SourceLanguage::Shell => $this->shellHits($text),
                SourceLanguage::Manifest => $this->manifestHits($text),
            };
            usort($hits, static fn(array $left, array $right): int => $left[0] <=> $right[0]);
            foreach ($hits as [$line, $message]) {
                yield $line === null
                    ? sprintf('%s %s — %s (see %s)', self::ID, $path, $message, self::DOC)
                    : sprintf('%s %s:%d — %s (see %s)', self::ID, $path, $line, $message, self::DOC);
            }
        }
    }

    /**
     * @param string $text PHP source
     * @return list<array{0: int, 1: string}> Line and message of every hit
     */
    private function phpHits(string $text): array
    {
        $tokens = token_get_all($text);
        $hits = [];
        $judged = [];
        $launches = false;
        $count = count($tokens);
        for ($index = 0; $index < $count; $index++) {
            $form = $this->phpLaunchForm($tokens, $index);
            $launches = $launches || $form !== null;
            [$message, $from, $to] = $form ?? $this->phpCommandEntry($tokens, $index) ?? [null, 0, -1];
            for ($inner = $from; $message !== null && $inner <= $to; $inner++) {
                if (!isset($judged[$inner]) && $this->isPhpLiteral($tokens[$inner])) {
                    $judged[$inner] = true;
                    $hits = array_merge($hits, $this->phpTokenHits($tokens[$inner], VendorCliNames::wordHits(...), $message));
                }
            }
            if ($tokens[$index] === '`' && $message !== null) {
                // The closing backtick would read as the opening of a second command.
                $index = $to;
            }
        }

        foreach ($launches ? $tokens : [] as $index => $token) {
            if (!isset($judged[$index]) && $this->isPhpLiteral($token)) {
                $hits = array_merge($hits, $this->phpTokenHits($token, VendorCliNames::commandHits(...), self::COMMAND_STRING_MESSAGE));
            }
        }

        return $hits;
    }

    /**
     * @param array<int, string|array{0: int, 1: string, 2: int}> $tokens Raw token_get_all() output
     * @param int $index Index of the token to read
     * @return array{0: string, 1: int, 2: int}|null Message and the token span of the launch that starts here, or null
     */
    private function phpLaunchForm(array $tokens, int $index): ?array
    {
        $token = $tokens[$index];
        if ($token === '`') {
            $close = $index + 1;
            while (isset($tokens[$close]) && $tokens[$close] !== '`') {
                $close++;
            }

            return [sprintf(self::LAUNCH_MESSAGE, 'a backtick command', '%s'), $index, $close];
        }
        if (!is_array($token)) {
            return null;
        }

        $next = $this->significantIndex($tokens, $index, 1);
        if ($token[0] === T_NEW && $next !== null && $this->isProcessClass($tokens[$next])) {
            $open = $this->significantIndex($tokens, $next, 1);

            return $open !== null && $tokens[$open] === '('
                ? [sprintf(self::LAUNCH_MESSAGE, 'new Process()', '%s'), $open, $this->closingParenthesis($tokens, $open)]
                : null;
        }
        if ($this->isProcessClass($token) && $next !== null && is_array($tokens[$next]) && $tokens[$next][0] === T_DOUBLE_COLON) {
            $method = $this->significantIndex($tokens, $next, 1);
            $open = $method === null ? null : $this->significantIndex($tokens, $method, 1);
            $isFactory = $open !== null && is_array($tokens[$method]) && strcasecmp($tokens[$method][1], self::SHELL_COMMAND_FACTORY) === 0;

            return $isFactory && $tokens[$open] === '('
                ? [sprintf(self::LAUNCH_MESSAGE, 'Process::fromShellCommandline()', '%s'), $open, $this->closingParenthesis($tokens, $open)]
                : null;
        }
        if (!in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) || $next === null || $tokens[$next] !== '(') {
            return null;
        }
        $written = ltrim($token[1], '\\');
        $function = strtolower($written);
        if (str_contains($written, '\\') || !in_array($function, self::PHP_LAUNCH_FUNCTIONS, true)) {
            return null;
        }
        $previous = $this->significantIndex($tokens, $index, -1);
        if ($previous !== null && is_array($tokens[$previous]) && in_array($tokens[$previous][0], self::NOT_A_GLOBAL_CALL, true)) {
            return null;
        }

        return [sprintf(self::LAUNCH_MESSAGE, $function . '()', '%s'), $next, $this->closingParenthesis($tokens, $next)];
    }

    /**
     * @param array<int, string|array{0: int, 1: string, 2: int}> $tokens Raw token_get_all() output
     * @param int $index Index of the token to read
     * @return array{0: string, 1: int, 2: int}|null Message and the token span of the value, when a `'command' =>` entry starts here
     */
    private function phpCommandEntry(array $tokens, int $index): ?array
    {
        $token = $tokens[$index];
        if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING || substr($token[1], 1, -1) !== self::COMMAND_KEY) {
            return null;
        }
        $arrow = $this->significantIndex($tokens, $index, 1);
        if ($arrow === null || !is_array($tokens[$arrow]) || $tokens[$arrow][0] !== T_DOUBLE_ARROW) {
            return null;
        }

        $depth = 0;
        $end = $arrow + 1;
        for (; isset($tokens[$end]); $end++) {
            $text = is_array($tokens[$end]) ? $tokens[$end][1] : $tokens[$end];
            if (in_array($text, ['(', '[', '{', '${'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true) && $depth-- === 0) {
                break;
            } elseif ($depth === 0 && ($text === ',' || $text === ';')) {
                break;
            }
        }

        return [self::COMMAND_ENTRY_MESSAGE, $arrow + 1, $end - 1];
    }

    /**
     * @param array{0: int, 1: string, 2: int} $token A literal token
     * @param callable(string): array<int, string> $reading How the literal is read for names
     * @param string $message Message with one `%s` for the name
     * @return list<array{0: int, 1: string}> Line and message of every hit inside the literal
     */
    private function phpTokenHits(array $token, callable $reading, string $message): array
    {
        $hits = [];
        foreach ($reading($token[1]) as $offset => $name) {
            $hits[] = [$token[2] + substr_count($token[1], "\n", 0, $offset), sprintf($message, $name)];
        }

        return $hits;
    }

    /**
     * @param string|array{0: int, 1: string, 2: int} $token Any token
     * @return bool True when the token carries the text of a string
     */
    private function isPhpLiteral(string|array $token): bool
    {
        return is_array($token) && in_array($token[0], self::PHP_LITERAL_TOKENS, true);
    }

    /**
     * @param string|array{0: int, 1: string, 2: int} $token Any token
     * @return bool True when the token names a class whose short name is Process
     */
    private function isProcessClass(string|array $token): bool
    {
        if (!is_array($token) || !in_array($token[0], self::PHP_NAME_TOKENS, true)) {
            return false;
        }
        $slash = strrpos($token[1], '\\');

        return strcasecmp($slash === false ? $token[1] : substr($token[1], $slash + 1), self::PROCESS_CLASS) === 0;
    }

    /**
     * @param array<int, string|array{0: int, 1: string, 2: int}> $tokens Raw token_get_all() output
     * @param int $open Index of an opening parenthesis
     * @return int Index of the parenthesis that closes it, or of the last token when none does
     */
    private function closingParenthesis(array $tokens, int $open): int
    {
        $depth = 0;
        $count = count($tokens);
        for ($index = $open; $index < $count; $index++) {
            if ($tokens[$index] === '(') {
                $depth++;
            } elseif ($tokens[$index] === ')' && --$depth === 0) {
                return $index;
            }
        }

        return $count - 1;
    }

    /**
     * @param array<int, string|array{0: int, 1: string, 2: int}> $tokens Raw token_get_all() output
     * @param int $index Index to walk away from
     * @param int $step Direction to walk in
     * @return int|null Index of the nearest token that is not whitespace or a comment
     */
    private function significantIndex(array $tokens, int $index, int $step): ?int
    {
        for ($cursor = $index + $step; isset($tokens[$cursor]); $cursor += $step) {
            $token = $tokens[$cursor];
            if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $cursor;
            }
        }

        return null;
    }

    /**
     * Reads a JavaScript or a Python source; the two differ only in which calls launch
     * and in which key spellings declare a command.
     *
     * @param ScriptLexer $lexer The source split into code and literals
     * @param bool $isJavaScript True for JavaScript and TypeScript, false for Python
     * @return list<array{0: int, 1: string}> Line and message of every hit
     */
    private function scriptHits(ScriptLexer $lexer, bool $isJavaScript): array
    {
        $code = $lexer->code();
        $literals = $lexer->literals();
        $launches = $isJavaScript
            ? preg_grep(self::JS_PROCESS_MODULE, $literals) !== []
            : preg_match(self::PYTHON_LAUNCH_CALL, $code) === 1;

        $spans = [];
        if ($launches) {
            preg_match_all($isJavaScript ? self::JS_LAUNCH_CALL : self::PYTHON_LAUNCH_CALL, $code, $calls, PREG_OFFSET_CAPTURE);
            foreach ($calls[0] as $index => [$call, $offset]) {
                $open = $offset + strlen($call) - 1;
                $label = (string)preg_replace('~\s+~', '', $calls[1][$index][0]) . '()';
                $spans[] = [sprintf(self::LAUNCH_MESSAGE, $label, '%s'), $open, $this->scriptClosing($code, $open, ')')];
            }
        }
        foreach ($this->scriptCommandEntries($lexer, $isJavaScript) as $start) {
            $spans[] = [self::COMMAND_ENTRY_MESSAGE, $start, $this->scriptClosing($code, $start, ',')];
        }

        $hits = [];
        $judged = [];
        foreach ($spans as [$message, $from, $to]) {
            foreach ($literals as $offset => $literal) {
                if ($offset > $from && $offset < $to && !isset($judged[$offset])) {
                    $judged[$offset] = true;
                    $hits = array_merge($hits, $this->scriptLiteralHits($lexer, $offset, VendorCliNames::wordHits($literal), $message));
                }
            }
        }
        foreach ($launches ? $literals : [] as $offset => $literal) {
            if (!isset($judged[$offset])) {
                $hits = array_merge(
                    $hits,
                    $this->scriptLiteralHits($lexer, $offset, VendorCliNames::commandHits($literal), self::COMMAND_STRING_MESSAGE),
                );
            }
        }

        return $hits;
    }

    /**
     * @param ScriptLexer $lexer The source split into code and literals
     * @param bool $isJavaScript True when a bare `command:` key counts too, besides a quoted one
     * @return list<int> Offset in the code where the value of every `command` entry starts
     */
    private function scriptCommandEntries(ScriptLexer $lexer, bool $isJavaScript): array
    {
        $code = $lexer->code();
        $starts = [];
        if ($isJavaScript) {
            preg_match_all(self::JS_COMMAND_KEY, $code, $keys, PREG_OFFSET_CAPTURE);
            foreach ($keys[0] as [$key, $offset]) {
                $starts[] = $offset + strlen($key);
            }
        }
        foreach ($lexer->literals() as $offset => $literal) {
            if ($literal === self::COMMAND_KEY && preg_match(self::AFTER_QUOTED_KEY, $code, $colon, 0, $offset + strlen($literal) + 1) === 1) {
                $starts[] = $offset + strlen($literal) + 1 + strlen($colon[0]);
            }
        }

        return $starts;
    }

    /**
     * @param string $code Source with comments and literals blanked
     * @param int $from Offset just before the span: an opening parenthesis, or the start of a value
     * @param string $stop `)` to find the parenthesis that closes $from, `,` to find the end of a value
     * @return int Offset of the character that ends the span, or the end of the code
     */
    private function scriptClosing(string $code, int $from, string $stop): int
    {
        $depth = $stop === ')' ? -1 : 0;
        $length = strlen($code);
        for ($index = $from; $index < $length; $index++) {
            $char = $code[$index];
            if (str_contains('([{', $char)) {
                $depth++;
            } elseif (str_contains(')]}', $char) && $depth-- === 0) {
                return $index;
            } elseif ($depth === 0 && $stop === ',' && ($char === ',' || $char === ';')) {
                return $index;
            }
        }

        return $length;
    }

    /**
     * @param ScriptLexer $lexer The source the literal belongs to
     * @param int $offset Offset of the literal's first character
     * @param array<int, string> $names Names found in the literal, keyed by their offset inside it
     * @param string $message Message with one `%s` for the name
     * @return list<array{0: int, 1: string}> Line and message of every hit
     */
    private function scriptLiteralHits(ScriptLexer $lexer, int $offset, array $names, string $message): array
    {
        $hits = [];
        foreach ($names as $inner => $name) {
            $hits[] = [$lexer->lineAt($offset + $inner), sprintf($message, $name)];
        }

        return $hits;
    }

    /**
     * @param string $text Shell script
     * @return list<array{0: int, 1: string}> Line and message of every hit
     */
    private function shellHits(string $text): array
    {
        $hits = [];
        foreach (VendorCliNames::commandHits($text) as $offset => $name) {
            $hits[] = [substr_count($text, "\n", 0, $offset) + 1, sprintf(self::SHELL_MESSAGE, $name)];
        }

        return $hits;
    }

    /**
     * A script is a command line the package manager hands to a shell, so it is a
     * launch whole. A composer script may be a list of them.
     *
     * @param string $text Manifest contents
     * @return list<array{0: int|null, 1: string}> Line and message of every hit; no line when the manifest cannot be read
     */
    private function manifestHits(string $text): array
    {
        try {
            $manifest = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [[null, self::MANIFEST_MESSAGE]];
        }
        $scripts = is_array($manifest) && is_array($manifest['scripts'] ?? null) ? $manifest['scripts'] : [];
        $scriptsAt = (int)strpos($text, '"scripts"');

        $hits = [];
        foreach ($scripts as $name => $commands) {
            $keyAt = strpos($text, (string)json_encode((string)$name, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $scriptsAt);
            $line = substr_count($text, "\n", 0, $keyAt === false ? $scriptsAt : $keyAt) + 1;
            foreach (is_array($commands) ? $commands : [$commands] as $command) {
                foreach (is_string($command) ? VendorCliNames::wordHits($command) : [] as $vendor) {
                    $hits[] = [$line, sprintf(self::SCRIPT_MESSAGE, $name, $vendor)];
                }
            }
        }

        return $hits;
    }
}
