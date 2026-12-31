<?php

declare(strict_types=1);

namespace Hilos\Utils;

use Closure;
use Hilos\Log\AgentLogStream;
use Hilos\Log\PreparedAgentErrorLine;
use Hilos\Utils\Helpers\TimeHelper;

/**
 * Logger - Static logger for daemon and agent logging.
 *
 * Provides simple static interface for logging with optional file logging.
 * Can write to file (if log file is set) or to stdout/stderr.
 */
class Logger
{
    /** Log level: informational messages */
    public const string LEVEL_INFO = LogLevel::Info->value;

    /** Log level: error messages */
    public const string LEVEL_ERROR = LogLevel::Error->value;

    /** Log level: warning messages */
    public const string LEVEL_WARNING = LogLevel::Warning->value;

    /** Log level: debug messages */
    public const string LEVEL_DEBUG = LogLevel::Debug->value;

    /** Agent log marker for parsing in daemon */
    public const string AGENT_LOG_MARKER = '[AGENT_LOG]';

    /** Field separator in agent log line (format: agentId|level|message) */
    public const string AGENT_LOG_FIELD_SEPARATOR = '|';

    /** Number of pipe-separated fields in agent log line (agentId, level, message) */
    public const int AGENT_LOG_FIELDS_COUNT = 3;

    /** Maximum length of user message in agent log before truncation */
    private const int AGENT_USER_MESSAGE_MAX_LENGTH = 200;

    /** Suffix appended when agent user message is truncated */
    private const string TRUNCATION_SUFFIX = '...';

    /** @var ?string Log file path for daemon-side logging */
    private static ?string $logFile = null;

    /** @var ?string Error log file path for error-only logging */
    private static ?string $errorLogFile = null;

    /** @var bool Whether to show log level prefix [INFO], [ERROR], [DEBUG] (default: false) */
    private static bool $showLogLevel = false;

    /**
     * @var LogLevel Lowest level still written; anything below it is dropped at the writer.
     *
     * Static, and read on every single line, because that is how often the logger is called -
     * a process logs hundreds of times a second, and asking the settings catalog that often
     * would cost more than the lines saved. Whoever owns the value writes it in here at the
     * few moments it can change ({@see setWriteLevel()}).
     *
     * The default matches what an untouched installation did before a threshold existed:
     * info/warning/error written, debug dropped.
     */
    private static LogLevel $writeLevel = LogLevel::Info;

    /**
     * Set log file path for daemon-side logging.
     *
     * @param string $logFile Log file path
     */
    public static function setLogFile(string $logFile): void
    {
        self::$logFile = $logFile;
    }

    /**
     * Drop the main log file address, sending the output back to stdout/stderr.
     *
     * For whoever redirected the log only for a while and has to put it back afterwards;
     * {@see setLogFile()} takes a path and has no way to say "no path". It restores no
     * earlier address — the output goes to stdout/stderr, wherever it went before. The
     * error log address is not touched: it holds independently of this one.
     */
    public static function resetLogFile(): void
    {
        self::$logFile = null;
    }

    /** Directs the remaining output of a departing process to its standard streams. */
    public static function useProcessOutput(): void
    {
        self::$logFile = null;
        self::$errorLogFile = null;
    }

    /**
     * Set error log file path for error-only logging.
     *
     * The address holds independently of the main log: a process that sets only this one
     * (the docker watchdog) keeps echoing its whole feed to stdout while its errors are
     * also appended here.
     *
     * @param string $errorLogFile Error log file path
     */
    public static function setErrorLogFile(string $errorLogFile): void
    {
        self::$errorLogFile = $errorLogFile;
    }

    /**
     * Enable or disable log level prefix display.
     *
     * @param bool $showLogLevel If true, log messages will include [INFO], [ERROR], [DEBUG] prefix
     */
    public static function setShowLogLevel(bool $showLogLevel): void
    {
        self::$showLogLevel = $showLogLevel;
    }

    /**
     * Set the lowest level this process still writes.
     *
     * Takes effect on the next line; nothing already written is revisited. Says nothing about
     * whether the new value differs from the old one and writes no trace of its own - the
     * caller owns both questions, because only it knows where the value came from and what to
     * name as its source ({@see logWriteLevelChange()}).
     *
     * @param LogLevel $level Level to write from, inclusive
     */
    public static function setWriteLevel(LogLevel $level): void
    {
        self::$writeLevel = $level;
    }

    /**
     * Lowest level this process currently writes.
     *
     * @return LogLevel Level the writer is set to
     */
    public static function writeLevel(): LogLevel
    {
        return self::$writeLevel;
    }

    /**
     * Write one line about the write level itself changing, ignoring the threshold.
     *
     * Raising the level can silence the log. This line records why and which source won.
     *
     * @param string $message Line to write, already carrying the new level and its source
     */
    public static function logWriteLevelChange(string $message): void
    {
        self::writeLine(self::LEVEL_INFO, $message);
    }

    /**
     * Write an LLM attempt record at INFO regardless of the diagnostic threshold.
     *
     * @param string $metadataJson Sanitized, single-line LLM metadata JSON
     * @param ?string $agentId Known agent whose ordinary stream receives the record
     * @param (Closure(string): void)|null $writeCliLine Explicit CLI sink for the stamped INFO message
     */
    public static function logLlmCall(string $metadataJson, ?string $agentId = null, ?Closure $writeCliLine = null): void
    {
        $message = 'LLM call ' . $metadataJson;
        if ($writeCliLine !== null) {
            $writeCliLine('[' . TimeHelper::getTimestampWithMs() . '] ' . $message);
        } elseif ($agentId !== null) {
            self::writeAgentLine(AgentLogStream::streamId($agentId), self::LEVEL_INFO, $message, false);
        } else {
            self::writeLine(self::LEVEL_INFO, $message);
        }
    }

    /**
     * Log info message.
     *
     * @param string $message Message to log
     * @param array<string, mixed> $context Optional context data
     */
    public static function info(string $message, array $context = []): void
    {
        self::log(self::LEVEL_INFO, $message, $context);
    }

    /**
     * Log error message.
     *
     * @param string $message Error message
     * @param array<string, mixed> $context Optional context data
     */
    public static function error(string $message, array $context = []): void
    {
        self::log(self::LEVEL_ERROR, $message, $context, true);
    }

    /**
     * Log warning message.
     *
     * A recoverable but noteworthy condition. Written to the main log with a
     * WARNING prefix, not to the error log or stderr.
     *
     * @param string $message Warning message
     * @param array<string, mixed> $context Optional context data
     */
    public static function warning(string $message, array $context = []): void
    {
        self::log(self::LEVEL_WARNING, $message, $context);
    }

    /**
     * Log debug message.
     *
     * Written only when the write level is set down to DEBUG, which is the whole of what
     * "debug logging is on" means now; there is no second switch beside the threshold.
     *
     * @param string $message Debug message
     * @param array<string, mixed> $context Optional context data
     */
    public static function debug(string $message, array $context = []): void
    {
        self::log(self::LEVEL_DEBUG, $message, $context);
    }

    /**
     * Log message, unless its level is below the write level.
     *
     * The threshold is asked first, before the timestamp is taken and before the context is
     * encoded: a dropped line has to cost as close to nothing as it can, otherwise raising the
     * level buys less than it costs.
     *
     * @param string $level Log level (INFO, ERROR, WARNING, DEBUG)
     * @param string $message Message
     * @param array<string, mixed> $context Optional context data
     * @param bool $useStderr If true, write to stderr instead of stdout
     */
    private static function log(string $level, string $message, array $context = [], bool $useStderr = false): void
    {
        if (self::isBelowWriteLevel($level)) {
            return;
        }

        self::writeLine($level, $message, $context, $useStderr);
    }

    /**
     * Whether a line of this level is below the threshold and is to be dropped.
     *
     * A name that is not a level at all passes: it can only come from outside the four
     * `LEVEL_*` constants, and dropping a line nobody can place is worse than writing it.
     *
     * @param string $level Log level of the line being considered
     * @return bool True when the line is not to be written
     */
    private static function isBelowWriteLevel(string $level): bool
    {
        $lineLevel = LogLevel::fromName($level);

        return $lineLevel !== null && $lineLevel->severity() < self::$writeLevel->severity();
    }

    /**
     * Write a line that has already passed the threshold, or that bypasses it.
     *
     * With no main log file the line is echoed to stdout; an ERROR is additionally
     * appended to the error log file when one is set, and only falls back to stderr
     * when it is not.
     *
     * @param string $level Log level (INFO, ERROR, WARNING, DEBUG)
     * @param string $message Message
     * @param array<string, mixed> $context Optional context data
     * @param bool $useStderr If true, write to stderr instead of stdout
     */
    private static function writeLine(string $level, string $message, array $context = [], bool $useStderr = false): void
    {
        $timestamp = TimeHelper::getTimestampWithMs();
        // external-boundary: the neutral element of the concatenation below — no context prints nothing
        $contextStr = !empty($context) ? ' ' . json_encode($context) : '';

        // Determine prefix for main log file:
        // - If showLogLevel: [INFO], [ERROR], [DEBUG] format for all levels
        // - If !showLogLevel: INFO has no prefix, DEBUG/ERROR have "LEVEL:" prefix
        if (self::$showLogLevel) {
            $mainLogPrefix = "[{$level}]";
        } else {
            $mainLogPrefix = ($level === self::LEVEL_INFO) ? '' : "{$level}:";
        }
        // external-boundary: the neutral element of this concatenation — an unprefixed level adds nothing
        $mainLogLine = "[{$timestamp}]" . ($mainLogPrefix !== '' ? " {$mainLogPrefix}" : '') . " {$message}{$contextStr}";

        // For error log file: no prefix (only errors there)
        $errorLogLine = "[{$timestamp}] {$message}{$contextStr}";

        if (self::$logFile !== null) {
            // Write to main log file
            file_put_contents(self::$logFile, $mainLogLine . "\n", FILE_APPEND | LOCK_EX);

            // If ERROR level, also write to error log file (without prefix)
            if ($level === self::LEVEL_ERROR && self::$errorLogFile !== null) {
                file_put_contents(self::$errorLogFile, $errorLogLine . "\n", FILE_APPEND | LOCK_EX);
            }
        } else {
            // Fallback to echo/error_log
            // For ERROR level: write to both stdout (with prefix) and the error log file
            // (without prefix), or stderr when no error log file is set
            if ($level === self::LEVEL_ERROR) {
                // Write to stdout (main log file) with ERROR: prefix
                echo $mainLogLine . "\n";
                if (self::$errorLogFile !== null) {
                    // Write straight to the file: the line already carries its
                    // timestamp, and errorLog() would stamp it a second time
                    file_put_contents(self::$errorLogFile, $errorLogLine . "\n", FILE_APPEND | LOCK_EX);
                } else {
                    // Write to stderr without prefix
                    self::errorLog($errorLogLine);
                }
            } elseif ($useStderr) {
                // For other levels going to stderr, write without prefix
                self::errorLog($errorLogLine);
            } else {
                // For other levels going to stdout, write with appropriate prefix
                echo $mainLogLine . "\n";
            }
        }
    }

    /**
     * Log error message using error_log (replacement for error_log function)
     *
     * This method replaces direct error_log() calls throughout the codebase.
     * If the main log file is set, writes there (and to the error log file when that is
     * set too); with no main log file it writes to the error log file alone, stamping the
     * line itself; with neither, it falls back to error_log().
     *
     * @param string $message Error message
     * @param int $messageType Optional message type (default: 0)
     * @param ?string $destination Optional destination file (if specified, uses error_log with 3rd param)
     */
    public static function errorLog(string $message, int $messageType = 0, ?string $destination = null): void
    {
        if ($destination !== null) {
            // Special case: write to specific file (used by DockerManager for error log file)
            error_log($message, 3, $destination);
            return;
        }

        if (self::$logFile !== null) {
            // Write to main log file with ERROR: prefix
            $timestamp = TimeHelper::getTimestampWithMs();
            $mainLogLine = "[{$timestamp}] " . self::LEVEL_ERROR . ": {$message}";
            file_put_contents(self::$logFile, $mainLogLine . "\n", FILE_APPEND | LOCK_EX);

            // Also write to error log file without prefix
            if (self::$errorLogFile !== null) {
                $errorLogLine = "[{$timestamp}] {$message}";
                file_put_contents(self::$errorLogFile, $errorLogLine . "\n", FILE_APPEND | LOCK_EX);
            }
        } elseif (self::$errorLogFile !== null) {
            // No main log, but the process declared an error log: write there in the
            // same "[timestamp] message" shape the daemon uses for that file
            $timestamp = TimeHelper::getTimestampWithMs();
            file_put_contents(self::$errorLogFile, "[{$timestamp}] {$message}\n", FILE_APPEND | LOCK_EX);
        } else {
            // Fallback to error_log
            error_log($message, $messageType);
        }
    }

    // Agent-specific logging methods (from AgentLogger)

    /**
     * Log agent start event
     *
     * @param string $agentId Agent ID
     * @param string $agentType Agent type
     */
    public static function logAgentStart(string $agentId, string $agentType): void
    {
        self::logAgent($agentId, self::LEVEL_INFO, "Agent started '{$agentType}'");
    }

    /**
     * Log agent stop event
     *
     * @param string $agentId Agent ID
     * @param string $agentType Agent type
     */
    public static function logAgentStop(string $agentId, string $agentType): void
    {
        self::logAgent($agentId, self::LEVEL_INFO, "Agent stopped '{$agentType}'");
    }

    /**
     * Log message from user
     *
     * @param string $agentId Agent ID
     * @param string $userId User ID
     * @param string $message User message (truncated if too long)
     */
    public static function logAgentUserMessage(string $agentId, string $userId, string $message): void
    {
        // Truncate message if too long for readability
        $truncatedMessage = mb_strlen($message) > self::AGENT_USER_MESSAGE_MAX_LENGTH
            ? mb_substr($message, 0, self::AGENT_USER_MESSAGE_MAX_LENGTH - mb_strlen(self::TRUNCATION_SUFFIX)) . self::TRUNCATION_SUFFIX
            : $message;

        self::logAgent($agentId, self::LEVEL_INFO, "User message [userId={$userId}] [message={$truncatedMessage}]");
    }

    /**
     * Log agent info message
     *
     * @param string $agentId Agent ID
     * @param string $message Message
     */
    public static function logAgentInfo(string $agentId, string $message): void
    {
        self::logAgent($agentId, self::LEVEL_INFO, $message);
    }

    /**
     * Log agent error message
     *
     * @param string $agentId Agent ID
     * @param string $message Error message
     */
    public static function logAgentError(string $agentId, string $message): void
    {
        self::logAgent($agentId, self::LEVEL_ERROR, $message, true);
    }

    /**
     * @internal Resolve the ordinary agent-error envelope and output for a portioned caller.
     * @param string $agentId Agent ID
     * @return PreparedAgentErrorLine Empty draft for this destination
     */
    public static function prepareAgentErrorLine(string $agentId): PreparedAgentErrorLine
    {
        if (self::$logFile !== null) {
            $path = AgentLogStream::pathFor(dirname(self::$logFile), $agentId, errorStream: true);
            return new PreparedAgentErrorLine(['[', null, '] '], "\n", static function (string $line) use ($path): void {
                if (!self::isBelowWriteLevel(self::LEVEL_ERROR)) {
                    AgentLogStream::appendPrepared($path, $line);
                }
            });
        }

        $pipe = [self::AGENT_LOG_MARKER, $agentId, self::AGENT_LOG_FIELD_SEPARATOR, self::LEVEL_ERROR, self::AGENT_LOG_FIELD_SEPARATOR];
        if (self::$errorLogFile !== null) {
            $path = self::$errorLogFile;
            return new PreparedAgentErrorLine(['[', null, '] ', ...$pipe, '[', null, '] '], "\n", static function (string $line) use ($path): void {
                if (!self::isBelowWriteLevel(self::LEVEL_ERROR)) {
                    file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
                }
            });
        }

        return new PreparedAgentErrorLine([...$pipe, '[', null, '] '], '', static function (string $line): void {
            if (!self::isBelowWriteLevel(self::LEVEL_ERROR)) {
                error_log($line);
            }
        });
    }

    /**
     * Log agent warning message
     *
     * @param string $agentId Agent ID
     * @param string $message Warning message
     */
    public static function logAgentWarning(string $agentId, string $message): void
    {
        self::logAgent($agentId, self::LEVEL_WARNING, $message);
    }

    /**
     * Log agent debug message
     *
     * Written only when the write level is set down to DEBUG, exactly as {@see debug()} is:
     * the agent format is a different shape of line, not a different switch.
     *
     * @param string $agentId Agent ID
     * @param string $message Debug message
     */
    public static function logAgentDebug(string $agentId, string $message): void
    {
        self::logAgent($agentId, self::LEVEL_DEBUG, $message);
    }

    /**
     * Log message in agent format, unless its level is below the write level.
     *
     * Same threshold as {@see log()}, asked in the same place - first, before the line is
     * built. The daemon that picks these lines out of the agent's output and files them does
     * not ask again: a line that got here has already passed.
     *
     * A process that declared a main log file is the master (the only caller of setLogFile()
     * outside tests is framework/backend/Core/Daemon/DaemonApplication.php:75), it has no reader
     * over its own output, and the line it writes is filed straight into the agent's stream
     * instead of being marked for a reader that is not there.
     *
     * @param string $agentId Agent ID
     * @param string $level Log level (INFO, ERROR, WARNING, DEBUG)
     * @param string $message Message
     * @param bool $useStderr If true, write to stderr instead of stdout
     */
    private static function logAgent(string $agentId, string $level, string $message, bool $useStderr = false): void
    {
        if (self::isBelowWriteLevel($level)) {
            return;
        }

        self::writeAgentLine($agentId, $level, $message, $useStderr);
    }

    /**
     * Write an agent line that already passed or bypasses the threshold.
     *
     * @param string $agentId Agent ID
     * @param string $level Journal level
     * @param string $message Line text
     * @param bool $useStderr Whether the line goes to the error stream
     */
    private static function writeAgentLine(string $agentId, string $level, string $message, bool $useStderr): void
    {
        $timestamp = TimeHelper::getTimestampWithMs();

        if (self::$logFile !== null) {
            AgentLogStream::append(dirname(self::$logFile), $agentId, $level, "[{$timestamp}] {$message}", $useStderr);

            return;
        }

        $logLine = self::AGENT_LOG_MARKER . "{$agentId}" . self::AGENT_LOG_FIELD_SEPARATOR
            . "{$level}" . self::AGENT_LOG_FIELD_SEPARATOR . "[{$timestamp}] {$message}";

        if ($useStderr) {
            self::errorLog($logLine);
        } else {
            echo $logLine . "\n";
        }
    }
}
