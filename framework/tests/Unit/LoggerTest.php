<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Utils\LogLevel;
use Hilos\Utils\Logger;
use Hilos\Log\AgentLogStream;
use Hilos\Log\LogLineReader;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Unit tests for Logger (log line formatting and agent log output).
 */
final class LoggerTest extends TestCase
{
    private const string TIMESTAMP_PATTERN = '/^\[\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\]/';

    /** Same stamp without the start anchor, to count how many a line carries */
    private const string TIMESTAMP_ANYWHERE_PATTERN = '/\[\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\]/';

    protected function tearDown(): void
    {
        $reflection = new ReflectionClass(Logger::class);

        foreach (['logFile', 'errorLogFile'] as $propertyName) {
            $property = $reflection->getProperty($propertyName);
            $property->setValue(null, null);
        }

        $showLogLevel = $reflection->getProperty('showLogLevel');
        $showLogLevel->setValue(null, false);

        Logger::setWriteLevel(LogLevel::Info);

        parent::tearDown();
    }

    public function testEveryWriterUsesUtcWithMillisecondsInADifferentProcessZone(): void
    {
        $previousZone = date_default_timezone_get();
        $logFile = $this->createTempLogFile();
        $errorLogFile = $this->createTempLogFile();
        Logger::setLogFile($logFile);
        Logger::setErrorLogFile($errorLogFile);
        date_default_timezone_set('Pacific/Kiritimati');
        try {
            $beforeMs = (int)floor(microtime(true) * 1000);
            Logger::info('ordinary');
            Logger::error('failure');
            Logger::errorLog('raw failure');
            Logger::resetLogFile();
            ob_start();
            try {
                Logger::logAgentInfo('agent-utc', 'agent line');
            } finally {
                $agentOutput = ob_get_clean();
            }
            $afterMs = (int)floor(microtime(true) * 1000);

            $this->assertIsString($agentOutput);
            $this->assertSame(1, preg_match('/\[AGENT_LOG\]agent-utc\|INFO\|(.*)/', $agentOutput, $agentMatch));
            $lines = [
                ...explode("\n", trim((string)file_get_contents($logFile))),
                ...explode("\n", trim((string)file_get_contents($errorLogFile))),
                $agentMatch[1],
            ];
            $this->assertCount(6, $lines);
            foreach ($lines as $line) {
                $this->assertMatchesRegularExpression(self::TIMESTAMP_PATTERN, $line);
                $stampMs = LogLineReader::stampMilliseconds($line);
                $this->assertNotNull($stampMs);
                $this->assertGreaterThanOrEqual($beforeMs, $stampMs);
                $this->assertLessThanOrEqual($afterMs, $stampMs);
            }
        } finally {
            date_default_timezone_set($previousZone);
        }
    }

    /**
     * info() without showLogLevel writes timestamp and message without INFO prefix.
     */
    public function testInfoWithoutShowLogLevelHasNoLevelPrefix(): void
    {
        $logFile = $this->createTempLogFile();
        Logger::setLogFile($logFile);

        Logger::info('hello');

        $line = $this->readLogLine($logFile);
        $this->assertMatchesRegularExpression(self::TIMESTAMP_PATTERN, $line);
        $this->assertSame('[', $line[0]);
        $this->assertStringContainsString(' hello', $line);
        $this->assertStringNotContainsString('[INFO]', $line);
        $this->assertStringNotContainsString('INFO:', $line);
    }

    /**
     * info() with showLogLevel includes [INFO] prefix.
     */
    public function testInfoWithShowLogLevelIncludesBracketedLevel(): void
    {
        $logFile = $this->createTempLogFile();
        Logger::setLogFile($logFile);
        Logger::setShowLogLevel(true);

        Logger::info('hello');

        $line = $this->readLogLine($logFile);
        $this->assertStringContainsString('[INFO]', $line);
        $this->assertStringContainsString(' hello', $line);
    }

    /**
     * error() writes ERROR prefix to main log and plain message to error log.
     */
    public function testErrorWritesToMainAndErrorLogFiles(): void
    {
        $logFile = $this->createTempLogFile();
        $errorLogFile = $this->createTempLogFile();
        Logger::setLogFile($logFile);
        Logger::setErrorLogFile($errorLogFile);

        Logger::error('failure');

        $mainLine = $this->readLogLine($logFile);
        $errorLine = $this->readLogLine($errorLogFile);

        $this->assertStringContainsString('ERROR:', $mainLine);
        $this->assertStringContainsString(' failure', $mainLine);
        $this->assertStringNotContainsString('ERROR:', $errorLine);
        $this->assertStringContainsString(' failure', $errorLine);
    }

    /**
     * error() with only the error log file set writes one stamped line there and keeps
     * echoing to stdout (the docker watchdog setup).
     */
    public function testErrorWritesToErrorLogFileWithoutMainLogFile(): void
    {
        $errorLogFile = $this->createTempLogFile();
        Logger::setErrorLogFile($errorLogFile);

        ob_start();
        Logger::error('failure');
        $stdout = ob_get_clean();

        $content = file_get_contents($errorLogFile);
        $this->assertNotFalse($content);
        $this->assertSame(1, substr_count($content, "\n"));

        $line = rtrim($content, "\n");
        $this->assertMatchesRegularExpression(self::TIMESTAMP_PATTERN, $line);
        $this->assertSame(1, preg_match_all(self::TIMESTAMP_ANYWHERE_PATTERN, $line));
        $this->assertStringNotContainsString('ERROR:', $line);
        $this->assertStringContainsString(' failure', $line);

        $this->assertNotFalse($stdout);
        $this->assertStringContainsString('ERROR:', $stdout);
    }

    /**
     * warning() with no main log file echoes to stdout and stays out of the error log file.
     *
     * This is why the container watchdog says its missing log addresses at warning level
     * (HIL-843): the line has to reach docker logs, and it must not be written into an error
     * file the environment may not have named either.
     */
    public function testWarningWithoutMainLogFileGoesToStdoutOnly(): void
    {
        $errorLogFile = $this->createTempLogFile();
        Logger::setErrorLogFile($errorLogFile);

        ob_start();
        Logger::warning('missing address');
        $stdout = ob_get_clean();

        $this->assertNotFalse($stdout);
        $this->assertStringContainsString('missing address', $stdout);

        $this->assertSame('', $this->readLogLine($errorLogFile));
    }

    /**
     * errorLog() with only the error log file set stamps the message and writes it there
     * instead of falling through to error_log(). This is the branch that reaches the error
     * file alone, and it is why the watchdog's rotation complaint had to move off errorLog()
     * onto error() (HIL-1016).
     */
    public function testErrorLogWithoutMainLogFileWritesOnlyToTheErrorLogFile(): void
    {
        $errorLogFile = $this->createTempLogFile();
        Logger::setErrorLogFile($errorLogFile);

        ob_start();
        Logger::errorLog('raw failure');
        $stdout = ob_get_clean();

        $this->assertSame('', $stdout);

        $line = $this->readLogLine($errorLogFile);
        $this->assertMatchesRegularExpression(self::TIMESTAMP_PATTERN, $line);
        $this->assertSame(1, preg_match_all(self::TIMESTAMP_ANYWHERE_PATTERN, $line));
        $this->assertStringContainsString(' raw failure', $line);
    }

    /**
     * debug() does not write at the default INFO write level.
     */
    public function testDebugDoesNotWriteAtTheDefaultWriteLevel(): void
    {
        $logFile = $this->createTempLogFile();
        Logger::setLogFile($logFile);

        Logger::debug('secret');

        $this->assertSame('', file_get_contents($logFile));
    }

    /**
     * debug() writes DEBUG prefix when the write level is lowered to DEBUG.
     */
    public function testDebugWritesWhenWriteLevelIsDebug(): void
    {
        $logFile = $this->createTempLogFile();
        Logger::setLogFile($logFile);
        Logger::setWriteLevel(LogLevel::Debug);

        Logger::debug('secret');

        $line = $this->readLogLine($logFile);
        $this->assertStringContainsString('DEBUG:', $line);
        $this->assertStringContainsString(' secret', $line);
    }

    /**
     * info() appends JSON-encoded context to the log line.
     */
    public function testInfoAppendsJsonContext(): void
    {
        $logFile = $this->createTempLogFile();
        Logger::setLogFile($logFile);

        Logger::info('with context', ['key' => 'value']);

        $line = $this->readLogLine($logFile);
        $this->assertStringContainsString('with context', $line);
        $this->assertStringContainsString('{"key":"value"}', $line);
    }

    /**
     * logAgentUserMessage() truncates long messages with TRUNCATION_SUFFIX.
     */
    public function testLogAgentUserMessageTruncatesLongMessage(): void
    {
        ob_start();
        $longMessage = str_repeat('a', 250);

        Logger::logAgentUserMessage('agent-1', 'user-1', $longMessage);

        $line = ob_get_clean();
        $this->assertNotFalse($line);
        $this->assertStringContainsString('...', $line);
        $this->assertSame(1, preg_match('/\[message=(.+)\]$/', trim($line), $matches));
        $this->assertLessThanOrEqual(200, mb_strlen($matches[1]));
    }

    /**
     * logAgentInfo() writes agent log marker, agent id, and level to stdout.
     */
    public function testLogAgentInfoWritesAgentLogFormatToStdout(): void
    {
        ob_start();

        Logger::logAgentInfo('agent-42', 'agent message');

        $line = ob_get_clean();
        $this->assertNotFalse($line);
        $this->assertStringStartsWith(Logger::AGENT_LOG_MARKER, $line);
        $this->assertStringContainsString('agent-42|' . Logger::LEVEL_INFO . '|', $line);
        $this->assertStringContainsString('agent message', $line);
    }

    /**
     * logAgentInfo() with a log file set writes to agent-<id>.log and leaves no marker anywhere.
     */
    public function testLogAgentInfoWithLogFileWritesAgentStreamAndNoMarker(): void
    {
        $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'hilos-logger-test-dir-' . mt_rand();
        mkdir($dir, 0777, true);
        $mainLogFile = $dir . DIRECTORY_SEPARATOR . 'daemon.log';
        $errorLogFile = $dir . DIRECTORY_SEPARATOR . 'daemon-error.log';
        file_put_contents($mainLogFile, '');
        file_put_contents($errorLogFile, '');

        Logger::setLogFile($mainLogFile);
        Logger::setErrorLogFile($errorLogFile);

        try {
            ob_start();
            Logger::logAgentInfo('agent-42', 'agent message');
            $stdout = ob_get_clean();

            $agentLogFile = $dir . DIRECTORY_SEPARATOR . 'agent-agent-42.log';
            $this->assertFileExists($agentLogFile);
            $agentContent = file_get_contents($agentLogFile);
            $this->assertNotFalse($agentContent);
            $this->assertStringContainsString('agent message', $agentContent);

            $mainContent = file_get_contents($mainLogFile);
            $this->assertNotFalse($mainContent);
            $errorContent = file_get_contents($errorLogFile);
            $this->assertNotFalse($errorContent);

            $this->assertStringNotContainsString(Logger::AGENT_LOG_MARKER, $mainContent);
            $this->assertStringNotContainsString(Logger::AGENT_LOG_MARKER, $errorContent);
            $this->assertNotFalse($stdout);
            $this->assertStringNotContainsString(Logger::AGENT_LOG_MARKER, $stdout);
            $this->assertSame('', $stdout);
            $this->assertSame('', $mainContent);
            $this->assertSame('', $errorContent);
        } finally {
            $this->removeDirectory($dir);
        }
    }

    /**
     * logAgentError() with a log file set writes to agent-<id>.error.log and leaves no marker anywhere.
     */
    public function testLogAgentErrorWithLogFileWritesErrorStreamAndNoMarker(): void
    {
        $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'hilos-logger-test-dir-' . mt_rand();
        mkdir($dir, 0777, true);
        $mainLogFile = $dir . DIRECTORY_SEPARATOR . 'daemon.log';
        $errorLogFile = $dir . DIRECTORY_SEPARATOR . 'daemon-error.log';
        file_put_contents($mainLogFile, '');
        file_put_contents($errorLogFile, '');

        Logger::setLogFile($mainLogFile);
        Logger::setErrorLogFile($errorLogFile);

        try {
            Logger::logAgentError('agent-42', 'agent error message');

            $agentErrorLogFile = $dir . DIRECTORY_SEPARATOR . 'agent-agent-42.error.log';
            $this->assertFileExists($agentErrorLogFile);
            $agentContent = file_get_contents($agentErrorLogFile);
            $this->assertNotFalse($agentContent);
            $this->assertStringContainsString('agent error message', $agentContent);

            $mainContent = file_get_contents($mainLogFile);
            $this->assertNotFalse($mainContent);
            $errorContent = file_get_contents($errorLogFile);
            $this->assertNotFalse($errorContent);

            $this->assertSame('', $mainContent);
            $this->assertSame('', $errorContent);
        } finally {
            $this->removeDirectory($dir);
        }
    }

    #[TestWith(['agent'])]
    #[TestWith(['error file'])]
    #[TestWith(['pipe'])]
    public function testPreparedAgentErrorUsesTheOrdinaryEnvelopeAndAppend(string $output): void
    {
        $previousErrorLog = ini_get('error_log');
        $directory = $this->createTempLogFile();
        unlink($directory);
        mkdir($directory);
        $agentId = 'agent-42';
        $logFile = $directory . DIRECTORY_SEPARATOR . 'daemon.log';
        try {
            if ($output === 'agent') {
                Logger::setLogFile($logFile);
                $logFile = AgentLogStream::pathFor($directory, $agentId, errorStream: true);
            } elseif ($output === 'error file') {
                Logger::setErrorLogFile($logFile);
            } else {
                ini_set('error_log', $logFile);
            }

            $message = 'agent error message';
            Logger::logAgentError($agentId, $message);
            $draft = Logger::prepareAgentErrorLine($agentId);
            $prefixBytes = array_sum(iterator_to_array($draft->start(), preserve_keys: false));
            self::assertSame(strlen($draft->bytes), $prefixBytes);
            $draft->bytes .= $message;
            $finishingBytes = array_sum(iterator_to_array($draft->finish(), preserve_keys: false));
            $lineEndingBytes = $output === 'pipe' ? 0 : strlen("\n");
            $stampBytes = strlen('2000-01-01T00:00:00.000Z');
            $stampCount = $output === 'error file' ? 2 : 1;
            self::assertSame($lineEndingBytes + 2 * $stampBytes * $stampCount, $finishingBytes);
            $draft->publish();

            [$ordinary, $prepared] = file($logFile);
            // The pipe case has PHP's own error_log timestamp before the marker.
            if ($output === 'pipe') {
                $ordinary = strstr($ordinary, Logger::AGENT_LOG_MARKER);
                $prepared = strstr($prepared, Logger::AGENT_LOG_MARKER);
            }
            self::assertSame(
                preg_replace(self::TIMESTAMP_ANYWHERE_PATTERN, '[stamp]', $ordinary),
                preg_replace(self::TIMESTAMP_ANYWHERE_PATTERN, '[stamp]', $prepared),
            );
            self::assertSame($stampCount, preg_match_all(self::TIMESTAMP_ANYWHERE_PATTERN, $prepared));
            self::assertStringEndsWith("{$message}\n", $prepared);
            self::assertCount(2, file($logFile));
        } finally {
            ini_set('error_log', (string)$previousErrorLog);
            $this->removeDirectory($directory);
        }
    }

    private function createTempLogFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'hilos-logger-test-');
        $this->assertNotFalse($path);
        file_put_contents($path, '');

        return $path;
    }

    private function readLogLine(string $logFile): string
    {
        $content = file_get_contents($logFile);
        $this->assertNotFalse($content);

        return rtrim($content, "\n");
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
