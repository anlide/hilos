<?php

declare(strict_types=1);

namespace Demo\Chat\CLI;

use Demo\Chat\CLI\Commands\BotTestAnswerNowCommand;
use Demo\Chat\CLI\Commands\InstallTestTriggersCommand;
use Demo\Chat\CLI\Commands\SendPauseTestEndCommand;
use Demo\Chat\CLI\Commands\SubmissionTestObserveCommand;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Core\CLI\CliManager;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;

/**
 * Chat CLI manager - the project's own test-only commands.
 *
 * General commands, including the feature-aware paired test database reset, come from the framework.
 */
final class ChatCliManager extends CliManager
{
    /**
     * Registers Chat's test commands, including offline preparation on the test stand.
     */
    protected function registerProjectCommands(): void
    {
        $this->addCommand(new SubmissionTestObserveCommand());
        $this->addCommand(new SendPauseTestEndCommand());
        $this->addCommand(new BotTestAnswerNowCommand());

        if (Hilos::$env === null) {
            return;
        }

        try {
            $appEnv = Hilos::$env[EnvConstants::APP_ENV]->string();
        } catch (EnvException) {
            return;
        }

        if ($appEnv === AppEnv::TEST->value) {
            $this->addCommand(new InstallTestTriggersCommand());
        }
    }
}
