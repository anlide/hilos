<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Commands\DatabaseFreeCommand;
use Hilos\Core\CLI\Commands\I18nTestCountrySetCommand;
use Hilos\Core\CLI\Commands\TestOnlyCommand;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use PHPUnit\Framework\TestCase;

/** The country-set command refuses malformed arguments before opening the channel. */
final class I18nTestCountrySetCommandTest extends TestCase
{
    private ?EnvAccessor $previousEnv = null;
    private string|false $previousAppEnv = false;

    protected function setUp(): void
    {
        $this->previousAppEnv = getenv('APP_ENV');
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        putenv('APP_ENV=test');
        Hilos::$env = new EnvAccessor();
    }

    protected function tearDown(): void
    {
        if ($this->previousEnv !== null) {
            Hilos::$env = $this->previousEnv;
        }
        $this->previousAppEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $this->previousAppEnv);
    }

    public function testDeclaresItsNameAndExecutionBoundary(): void
    {
        $command = new I18nTestCountrySetCommand();
        self::assertSame(CliCommands::I18N_TEST_COUNTRY_SET, $command->getName());
        self::assertInstanceOf(TestOnlyCommand::class, $command);
        self::assertInstanceOf(DatabaseFreeCommand::class, $command);
        self::assertStringContainsString('php cli.php test:i18n:country:set at on de-AT', $command->getHelp());
        self::assertStringContainsString('php cli.php test:i18n:country:set at off none', $command->getHelp());
    }

    public function testRejectsMissingAndMalformedArguments(): void
    {
        foreach ([
            [],
            ['AT', 'on', 'none'],
            ['a', 'on', 'none'],
            ['ata', 'on', 'none'],
            ['at'],
            ['at', 'on'],
            ['at', 'on', 'de-AT', 'extra'],
            ['at', 'yes', 'de-AT'],
            ['at', 'ON', 'de-AT'],
            ['at', 'on', 'DE-AT'],
            ['at', 'on', 'de-at'],
            ['at', 'on', 'None'],
            ['at', 'off', ''],
            ['', 'on', 'none'],
            ['at', 'on', 'de-AUT'],
            ['at', 'on', 'de-A'],
        ] as $arguments) {
            ob_start();
            $exit = new I18nTestCountrySetCommand()->execute([], $arguments);
            $output = ob_get_clean();
            self::assertSame(ExitCode::INVALID_ARGUMENT, $exit);
            self::assertStringContainsString('Usage:', $output);
        }
    }
}
