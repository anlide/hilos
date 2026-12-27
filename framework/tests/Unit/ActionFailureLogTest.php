<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Error;
use Hilos\Constants\ErrorConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Action\ActionFailureLog;
use Hilos\Core\Exception\DuplicateValueException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\PersonFacingFailure;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Page\Exception\ActionAccountFrozenException;
use Hilos\Core\Page\Exception\ActionForbiddenException;
use Hilos\Core\Page\Exception\ActionImpersonationException;
use Hilos\Core\Page\Exception\ActionRateLimitedException;
use Hilos\Core\Page\Exception\ActionUnauthorizedException;
use Hilos\Core\Page\Exception\ActionViewModeException;
use Hilos\Core\Page\Exception\PageForbiddenException;
use Hilos\Core\Page\Exception\PageInternalErrorException;
use Hilos\Core\Page\Exception\PageUnauthorizedException;
use Hilos\Core\Router\Exception\InvalidActionPayloadException;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\Database\DatabaseException;
use Hilos\Files\Upload\DTO\UploadCancelActionDTO;
use Hilos\Files\Upload\DTO\UploadInitActionDTO;
use Hilos\Log\LogLineReader;
use Hilos\Log\LogRecentTailReader;
use Hilos\Utils\LogLevel;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Throwable;

final class ActionFailureLogTest extends TestCase
{
    private const string MAIN_STREAM = 'worker-regular-1.log';

    private const string ERROR_STREAM = 'worker-regular-1.error.log';

    private string $root;

    /** @var array<string, string|bool|LogLevel|null> Logger settings restored after each case */
    private array $previousLogger = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['logFile', 'errorLogFile', 'showLogLevel', 'writeLevel'] as $setting) {
            $this->previousLogger[$setting] = new ReflectionProperty(Logger::class, $setting)->getValue();
        }

        $this->root = sys_get_temp_dir() . '/' . uniqid('hilos-action-failure-', true);
        mkdir($this->root);
        touch($this->root . '/' . self::MAIN_STREAM);
        touch($this->root . '/' . self::ERROR_STREAM);
        Logger::setLogFile($this->root . '/' . self::MAIN_STREAM);
        Logger::setErrorLogFile($this->root . '/' . self::ERROR_STREAM);
        Logger::setShowLogLevel(true);
        Logger::setWriteLevel(LogLevel::Info);
    }

    protected function tearDown(): void
    {
        foreach ($this->previousLogger as $setting => $value) {
            new ReflectionProperty(Logger::class, $setting)->setValue(null, $value);
        }

        unlink($this->root . '/' . self::MAIN_STREAM);
        unlink($this->root . '/' . self::ERROR_STREAM);
        rmdir($this->root);

        parent::tearDown();
    }

    /**
     * @param Throwable $failure Action refusal to record
     * @param string $message Expected text of the ordinary log entry
     */
    #[DataProvider('routineRefusals')]
    public function testRoutineRefusalWritesOneInfoLineWithoutContext(Throwable $failure, string $message): void
    {
        ActionFailureLog::write('editor', 'save', 'connection', $failure);

        $this->assertStreamLine(self::MAIN_STREAM, '[INFO] ' . $message);
        self::assertSame('', file_get_contents($this->root . '/' . self::ERROR_STREAM));
    }

    /** @return array<string, array{Throwable, string}> Expected refusal log per exception type */
    public static function routineRefusals(): array
    {
        $prefix = 'Action refused: host=editor, action=save, exception=';

        return [
            'validation with a cause and a line break' => [
                new ValidationException("Enter a name.\r\nIt must be unique.", previous: new DatabaseException('lookup failed')),
                $prefix . 'ValidationException, reason=Enter a name.\r\nIt must be unique.',
            ],
            'table validation' => [
                new TableActionException('Select a row.'),
                $prefix . 'TableActionException, reason=Select a row.',
            ],
            'duplicate' => [
                new DuplicateValueException('That name is already taken.'),
                $prefix . 'DuplicateValueException, reason=That name is already taken.',
            ],
            'invalid format' => [
                new InvalidFormatException('Enter a valid email address.'),
                $prefix . 'InvalidFormatException, reason=Enter a valid email address.',
            ],
            'action requires authentication' => [
                new ActionUnauthorizedException(),
                $prefix . 'ActionUnauthorizedException, reason=unauthorized',
            ],
            'action forbids access' => [
                new ActionForbiddenException(),
                $prefix . 'ActionForbiddenException, reason=forbidden',
            ],
            'page requires authentication' => [
                new PageUnauthorizedException(),
                $prefix . 'PageUnauthorizedException, reason=unauthorized',
            ],
            'page forbids access' => [
                new PageForbiddenException(),
                $prefix . 'PageForbiddenException, reason=forbidden',
            ],
            'rate limit' => [
                new ActionRateLimitedException(retryAfter: 10, message: 'Please try again in a moment.'),
                $prefix . 'ActionRateLimitedException, reason=Please try again in a moment.',
            ],
            'view mode' => [
                new ActionViewModeException(),
                'Action refused in the admin view mode: host=editor, action=save, acceptKey=connection',
            ],
            'impersonation in view mode' => [
                new ActionImpersonationException(ActionImpersonationException::CODE_VIEW_ONLY),
                'Action refused inside an impersonation: host=editor, action=save, code=impersonation_view_only, acceptKey=connection',
            ],
            'impersonation without account access' => [
                new ActionImpersonationException(ActionImpersonationException::CODE_ACCOUNT_ACCESS),
                'Action refused inside an impersonation: host=editor, action=save, code=impersonated, acceptKey=connection',
            ],
            'frozen account' => [
                new ActionAccountFrozenException(),
                'Action refused to a frozen person: host=editor, action=save, acceptKey=connection',
            ],
        ];
    }

    /** @param Throwable $failure Server failure to record */
    #[DataProvider('serverFailures')]
    public function testServerFailureWritesOneErrorWithItsFullContext(Throwable $failure): void
    {
        ActionFailureLog::write('editor', 'save', 'connection', $failure);

        $trace = $failure->getTraceAsString();
        self::assertNotSame('', $trace);
        $context = json_encode([
            ErrorConstants::CONTEXT_KEY_FILE => $failure->getFile(),
            ErrorConstants::CONTEXT_KEY_LINE => $failure->getLine(),
            ErrorConstants::CONTEXT_KEY_TRACE => $trace,
        ], JSON_THROW_ON_ERROR);
        $message = 'Action failed: host=editor, action=save, exception=' . $failure::class . ', message=' . $failure->getMessage();
        $this->assertStreamLine(self::MAIN_STREAM, "[ERROR] {$message} {$context}");
        $this->assertStreamLine(self::ERROR_STREAM, "{$message} {$context}");
    }

    /** @return array<string, array{Throwable}> Server failures that still need diagnostics */
    public static function serverFailures(): array
    {
        $wrongDto = new UploadCancelActionDTO('2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a');

        return [
            'dispatcher passed the wrong DTO' => [
                new InvalidActionPayloadException(HilosSignalConstants::HILOS_UPLOAD_INIT, UploadInitActionDTO::class, $wrongDto),
            ],
            'database' => [new DatabaseException('The query failed.')],
            'runtime' => [new Error('The handler failed.')],
            'page subscription failure' => [new PageInternalErrorException()],
            'unknown type with forbidden status and validation cause' => [
                new RuntimeException('Unexpected handler stop.', HttpConstants::HTTP_FORBIDDEN, new ValidationException('Enter a name.')),
            ],
            'unknown person-facing type' => [
                new class ('Saving is unavailable.') extends RuntimeException implements PersonFacingFailure {},
            ],
        ];
    }

    public function testWarningThresholdSuppressesRefusalAndKeepsError(): void
    {
        Logger::setWriteLevel(LogLevel::Warning);

        ActionFailureLog::write('editor', 'save', 'connection', new ValidationException('Select a row.'));
        self::assertSame('', file_get_contents($this->root . '/' . self::MAIN_STREAM));
        self::assertSame('', file_get_contents($this->root . '/' . self::ERROR_STREAM));

        ActionFailureLog::write('editor', 'save', 'connection', new RuntimeException('The handler failed.'));
        self::assertStringContainsString('[ERROR] Action failed:', file_get_contents($this->root . '/' . self::MAIN_STREAM));
        self::assertStringContainsString('Action failed:', file_get_contents($this->root . '/' . self::ERROR_STREAM));
    }

    public function testRefusalLeavesBothRecentFailureTailsAsTheyWere(): void
    {
        $reader = new LogRecentTailReader(new LogLineReader($this->root), 300);
        ActionFailureLog::write('editor', 'save', 'connection', new RuntimeException('The handler failed.'));
        Logger::warning('A dependency is slow.');

        $errors = $reader->readStream(self::ERROR_STREAM, 10);
        $warnings = $reader->readStream(self::MAIN_STREAM, 10, Logger::LEVEL_WARNING);
        self::assertCount(1, $errors);
        self::assertSame('Action failed: host=editor, action=save, exception=RuntimeException, message=The handler failed.', $errors[0]->message);
        self::assertGreaterThan(0, $errors[0]->traceFrames);
        self::assertCount(1, $warnings);
        self::assertSame('A dependency is slow.', $warnings[0]->message);

        ActionFailureLog::write('editor', 'save', 'connection', new ValidationException('Select a row.'));

        self::assertEquals($errors, $reader->readStream(self::ERROR_STREAM, 10));
        self::assertEquals($warnings, $reader->readStream(self::MAIN_STREAM, 10, Logger::LEVEL_WARNING));
    }

    /**
     * @param string $stream Log file basename
     * @param string $message Full expected entry after the timestamp
     */
    private function assertStreamLine(string $stream, string $message): void
    {
        $contents = file_get_contents($this->root . '/' . $stream);
        self::assertSame($message . "\n", preg_replace(LogLineReader::TIMESTAMP_PREFIX_PATTERN, '', $contents, 1));
    }
}
