<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Utils\LogLevel;
use Hilos\Utils\Logger;
use Hilos\Log\LogLineReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Unit tests for the logger write level: which lines the threshold lets through and which
 * it drops, in both line shapes, and the records that bypass it.
 */
final class LoggerWriteLevelTest extends TestCase
{
    protected function tearDown(): void
    {
        $reflection = new ReflectionClass(Logger::class);

        foreach (['logFile', 'errorLogFile'] as $propertyName) {
            $property = $reflection->getProperty($propertyName);
            $property->setValue(null, null);
        }

        Logger::setShowLogLevel(false);
        Logger::setWriteLevel(LogLevel::Info);

        parent::tearDown();
    }

    public function testBypassStampIsUtcEvenWhenTheProcessIsNot(): void
    {
        $previousZone = date_default_timezone_get();
        $logFile = $this->createTempLogFile();
        Logger::setLogFile($logFile);
        Logger::setWriteLevel(LogLevel::Error);
        date_default_timezone_set('America/Los_Angeles');
        try {
            $beforeMs = (int)floor(microtime(true) * 1000);
            Logger::logWriteLevelChange('Log write level set to ERROR');
            $afterMs = (int)floor(microtime(true) * 1000);
            $line = (string)file_get_contents($logFile);

            $this->assertMatchesRegularExpression('/^\[\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\] /', $line);
            $stampMs = LogLineReader::stampMilliseconds($line);
            $this->assertNotNull($stampMs);
            $this->assertGreaterThanOrEqual($beforeMs, $stampMs);
            $this->assertLessThanOrEqual($afterMs, $stampMs);
        } finally {
            date_default_timezone_set($previousZone);
        }
    }

    /**
     * Every threshold writes its own level and everything above it, and drops everything below.
     *
     * @param LogLevel $threshold Level the writer is set to
     * @param array<int, LogLevel> $expectedWritten Levels expected to reach the file, in scale order
     */
    #[DataProvider('writeLevelMatrixProvider')]
    public function testThresholdPassesItsOwnLevelAndEverythingAbove(LogLevel $threshold, array $expectedWritten): void
    {
        $logFile = $this->createTempLogFile();
        Logger::setLogFile($logFile);
        Logger::setWriteLevel($threshold);

        Logger::debug('line-DEBUG');
        Logger::info('line-INFO');
        Logger::warning('line-WARNING');
        Logger::error('line-ERROR');

        $content = file_get_contents($logFile);
        $this->assertNotFalse($content);

        foreach (LogLevel::cases() as $level) {
            $marker = 'line-' . $level->value;
            if (in_array($level, $expectedWritten, true)) {
                $this->assertStringContainsString($marker, $content, "{$level->value} should pass {$threshold->value}");
            } else {
                $this->assertStringNotContainsString($marker, $content, "{$level->value} should not pass {$threshold->value}");
            }
        }
    }

    /**
     * @return array<string, array{LogLevel, array<int, LogLevel>}>
     */
    public static function writeLevelMatrixProvider(): array
    {
        return [
            'DEBUG writes everything' => [
                LogLevel::Debug,
                [LogLevel::Debug, LogLevel::Info, LogLevel::Warning, LogLevel::Error],
            ],
            'INFO drops debug' => [
                LogLevel::Info,
                [LogLevel::Info, LogLevel::Warning, LogLevel::Error],
            ],
            'WARNING keeps warnings and errors' => [
                LogLevel::Warning,
                [LogLevel::Warning, LogLevel::Error],
            ],
            'ERROR keeps errors alone' => [
                LogLevel::Error,
                [LogLevel::Error],
            ],
        ];
    }

    /**
     * An error is written at every threshold: the scale has no step that silences it.
     */
    public function testErrorPassesEveryThreshold(): void
    {
        foreach (LogLevel::cases() as $threshold) {
            $logFile = $this->createTempLogFile();
            Logger::setLogFile($logFile);
            Logger::setWriteLevel($threshold);

            Logger::error('failure');

            $content = file_get_contents($logFile);
            $this->assertNotFalse($content);
            $this->assertStringContainsString('failure', $content, "error dropped at {$threshold->value}");
        }
    }

    /**
     * The agent line shape answers to the same threshold as the plain one.
     */
    public function testAgentLineIsCutByTheSameThreshold(): void
    {
        Logger::setWriteLevel(LogLevel::Warning);

        ob_start();
        Logger::logAgentDebug('agent-1', 'agent-debug');
        Logger::logAgentInfo('agent-1', 'agent-info');
        Logger::logAgentWarning('agent-1', 'agent-warning');
        $output = ob_get_clean();

        $this->assertNotFalse($output);
        $this->assertStringNotContainsString('agent-debug', $output);
        $this->assertStringNotContainsString('agent-info', $output);
        $this->assertStringContainsString('agent-warning', $output);
    }

    /**
     * An agent debug line is written once the threshold is lowered to DEBUG.
     */
    public function testAgentDebugLineIsWrittenAtDebugThreshold(): void
    {
        Logger::setWriteLevel(LogLevel::Debug);

        ob_start();
        Logger::logAgentDebug('agent-1', 'agent-debug');
        $output = ob_get_clean();

        $this->assertNotFalse($output);
        $this->assertStringContainsString('agent-debug', $output);
        $this->assertStringContainsString('agent-1|' . Logger::LEVEL_DEBUG . '|', $output);
    }

    /**
     * The write level change line is written even at a threshold that would drop its own level.
     *
     * This is the point of the whole exception: raising the level to ERROR makes the log go
     * quiet, and the line explaining why is itself an INFO one.
     */
    public function testWriteLevelChangeLineBypassesTheThreshold(): void
    {
        $logFile = $this->createTempLogFile();
        Logger::setLogFile($logFile);
        Logger::setWriteLevel(LogLevel::Error);

        Logger::info('ordinary');
        Logger::logWriteLevelChange('Log write level set to ERROR (source: setting)');

        $content = file_get_contents($logFile);
        $this->assertNotFalse($content);
        $this->assertStringNotContainsString('ordinary', $content);
        $this->assertStringContainsString('Log write level set to ERROR (source: setting)', $content);
    }

    public function testLlmCallBypassesWarningAndErrorThresholds(): void
    {
        Logger::setShowLogLevel(true);
        foreach ([LogLevel::Warning, LogLevel::Error] as $threshold) {
            $logFile = $this->createTempLogFile();
            $errorFile = $this->createTempLogFile();
            Logger::setLogFile($logFile);
            Logger::setErrorLogFile($errorFile);
            Logger::setWriteLevel($threshold);

            Logger::info('ordinary info');
            Logger::logLlmCall('{"outcome":"ok"}');

            $this->assertMatchesRegularExpression('/^\[[^\n]+\] \[INFO\] LLM call \{"outcome":"ok"\}\n\z/', file_get_contents($logFile));
            $this->assertSame('', file_get_contents($errorFile));
            unlink($logFile);
            unlink($errorFile);
        }
    }

    public function testLlmCallUsesTheKnownAgentsOrdinaryStream(): void
    {
        Logger::setWriteLevel(LogLevel::Error);

        ob_start();
        try {
            Logger::logAgentInfo('chat-agent', 'ordinary info');
            Logger::logLlmCall('{"outcome":"canceled"}', 'chat.agent');
        } finally {
            $output = ob_get_clean();
        }

        $this->assertMatchesRegularExpression('/^\[AGENT_LOG\]chat_agent\|INFO\|\[[^\n]+\] LLM call \{"outcome":"canceled"\}\n\z/', $output);
    }

    /**
     * writeLevel() reports back what setWriteLevel() was last given, and starts at INFO.
     */
    public function testWriteLevelReportsWhatWasSet(): void
    {
        $this->assertSame(LogLevel::Info, Logger::writeLevel());

        Logger::setWriteLevel(LogLevel::Warning);

        $this->assertSame(LogLevel::Warning, Logger::writeLevel());
    }

    private function createTempLogFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'hilos-write-level-test-');
        $this->assertNotFalse($path);
        file_put_contents($path, '');

        return $path;
    }
}
