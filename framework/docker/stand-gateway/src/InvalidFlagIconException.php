<?php

declare(strict_types=1);

namespace Hilos\StandGateway;

use Hilos\Core\Exception\ValidationException;

/**
 * InvalidFlagIconException - the gateway refused how a spec prepared the flag-icons files (HIL-2948).
 *
 * It carries a code rather than only a sentence, for the same reason
 * {@see InvalidModelAnswerException} does: the test half of {@see FlagIconsRoutes} answers it as a
 * 400 with the code in `error`. The spec helper fails on the spot too, naming the route and the
 * status but not the code. A preparation taken silently would show up much later as a file that is
 * not there, which reads as a product defect rather than as a typo in the test.
 */
final class InvalidFlagIconException extends ValidationException
{
    /** A field the request does not know - most often a misspelt one. */
    public const string FIELD_UNKNOWN = 'FIELD_UNKNOWN';

    /** The key is missing, not a string, empty, or holds a character other than a letter, a digit, `_` or `-`. */
    public const string KEY_INVALID = 'KEY_INVALID';

    /** The version is missing or is not one of the two releases the resident has. */
    public const string VERSION_INVALID = 'VERSION_INVALID';

    /** The country code is missing or is not two lowercase letters. */
    public const string CODE_INVALID = 'CODE_INVALID';

    /** The mode is missing or is not one of `valid`, `missing` and `invalid`. */
    public const string MODE_INVALID = 'MODE_INVALID';

    /**
     * Refuses a preparation or a cleanup of the flag-icons files.
     *
     * @param string $error Refusal code the spec reads, one of the constants above
     */
    public function __construct(public readonly string $error)
    {
        parent::__construct('Flag icon declaration refused: ' . $error);
    }
}
