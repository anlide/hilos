<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Commands\DatabaseFreeCommand;
use Hilos\Core\CLI\Commands\I18nTestConnectionCountryCommand;
use Hilos\Core\CLI\Commands\TestOnlyCommand;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use PHPUnit\Framework\TestCase;

/** The connection-country command refuses a country that is not two uppercase letters or none. */
final class I18nTestConnectionCountryCommandTest extends TestCase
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
        $command = new I18nTestConnectionCountryCommand();
        self::assertSame(CliCommands::I18N_TEST_CONNECTION_COUNTRY, $command->getName());
        self::assertInstanceOf(TestOnlyCommand::class, $command);
        self::assertInstanceOf(DatabaseFreeCommand::class, $command);
        self::assertStringContainsString('php cli.php test:i18n:connection-country AT', $command->getHelp());
        self::assertStringContainsString('php cli.php test:i18n:connection-country none', $command->getHelp());
    }

    public function testRejectsMissingAndMalformedCountries(): void
    {
        foreach ([[], ['at'], ['AUT'], [''], ['A'], ['AT', 'DE'], ['none', 'AT'], ['None']] as $arguments) {
            ob_start();
            $exit = new I18nTestConnectionCountryCommand()->execute([], $arguments);
            $output = ob_get_clean();
            self::assertSame(ExitCode::INVALID_ARGUMENT, $exit);
            self::assertStringContainsString('Usage:', $output);
        }
    }
}
