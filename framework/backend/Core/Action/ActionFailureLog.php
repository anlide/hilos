<?php

declare(strict_types=1);

namespace Hilos\Core\Action;

use Hilos\Constants\ErrorConstants;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Page\Exception\ActionAccountFrozenException;
use Hilos\Core\Page\Exception\ActionForbiddenException;
use Hilos\Core\Page\Exception\ActionImpersonationException;
use Hilos\Core\Page\Exception\ActionRateLimitedException;
use Hilos\Core\Page\Exception\ActionUnauthorizedException;
use Hilos\Core\Page\Exception\ActionViewModeException;
use Hilos\Core\Page\Exception\PageForbiddenException;
use Hilos\Core\Page\Exception\PageUnauthorizedException;
use Hilos\Core\Router\Exception\InvalidActionPayloadException;
use Hilos\Utils\Logger;
use Throwable;

/** Records an action exception at the dispatcher boundary. */
final class ActionFailureLog
{
    /**
     * The exception type determines the log level independently of the words sent to the client.
     *
     * @param string $host Name of the action owner
     * @param string $action Action name
     * @param string $acceptKey Acting connection key for the existing access verdict lines
     * @param Throwable $e Exception caught by the dispatcher
     */
    public static function write(string $host, string $action, string $acceptKey, Throwable $e): void
    {
        $refusal = match (true) {
            $e instanceof ActionViewModeException => "Action refused in the admin view mode: host={$host}, action={$action}, acceptKey={$acceptKey}",
            $e instanceof ActionImpersonationException => "Action refused inside an impersonation: host={$host}, action={$action}, "
                . "code={$e->errorCode}, acceptKey={$acceptKey}",
            $e instanceof ActionAccountFrozenException => "Action refused to a frozen person: host={$host}, action={$action}, acceptKey={$acceptKey}",
            default => self::refusalMessage($host, $action, $e),
        };
        if ($refusal !== null) {
            Logger::info(strtr($refusal, ["\r" => '\r', "\n" => '\n']));

            return;
        }

        Logger::error(
            "Action failed: host={$host}, action={$action}, "
                . 'exception=' . $e::class . ', message=' . $e->getMessage(),
            [
                ErrorConstants::CONTEXT_KEY_FILE => $e->getFile(),
                ErrorConstants::CONTEXT_KEY_LINE => $e->getLine(),
                ErrorConstants::CONTEXT_KEY_TRACE => $e->getTraceAsString(),
            ],
        );
    }

    /**
     * @param string $host Name of the action owner
     * @param string $action Action name
     * @param Throwable $e Exception caught by the dispatcher
     * @return ?string Log message for a routine refusal, or null for a server failure
     */
    private static function refusalMessage(string $host, string $action, Throwable $e): ?string
    {
        $reason = match (true) {
            // A mismatched DTO signals a broken routing or handler contract.
            $e instanceof InvalidActionPayloadException => null,
            $e instanceof ValidationException, $e instanceof ActionRateLimitedException => $e->getMessage(),
            $e instanceof ActionUnauthorizedException,
            $e instanceof ActionForbiddenException,
            $e instanceof PageUnauthorizedException,
            $e instanceof PageForbiddenException => $e->errorCode,
            default => null,
        };
        if ($reason === null) {
            return null;
        }

        return "Action refused: host={$host}, action={$action}, exception=" . ActionFailureReason::typeOf($e) . ", reason={$reason}";
    }
}
