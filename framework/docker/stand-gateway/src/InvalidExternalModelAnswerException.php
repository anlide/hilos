<?php

declare(strict_types=1);

namespace Hilos\StandGateway;

use Hilos\Core\Exception\ValidationException;

/**
 * InvalidExternalModelAnswerException - the gateway refused what a spec dictated to the external model (HIL-263).
 *
 * It carries a code rather than only a sentence, for the same reason
 * {@see InvalidModelAnswerException} does: the test half of {@see ExternalModelRoutes} answers it
 * as a 400 with the code in `error`, and the spec helper fails on the spot with that reason. A
 * dictation taken silently would show up much later as a provider that refused to answer, which
 * reads as a product defect rather than as a typo in the test.
 */
final class InvalidExternalModelAnswerException extends ValidationException
{
    /** A key the dictation does not know - most often a misspelt field. */
    public const string FIELD_UNKNOWN = 'FIELD_UNKNOWN';

    /** The key is missing, not a string, or empty. */
    public const string KEY_REQUIRED = 'KEY_REQUIRED';

    /** The response is missing or not a string; an empty string is a legitimate answer. */
    public const string RESPONSE_REQUIRED = 'RESPONSE_REQUIRED';

    /** A token count is present but not an integer, or below zero. */
    public const string COUNT_INVALID = 'COUNT_INVALID';

    /** A stop reason is present but not a non-empty string. */
    public const string STOP_REASON_INVALID = 'STOP_REASON_INVALID';

    /** A dictated error status is not an integer between 400 and 599. */
    public const string STATUS_OUT_OF_RANGE = 'STATUS_OUT_OF_RANGE';

    /**
     * Refuses an external model dictation.
     *
     * @param string $error Refusal code the spec reads, one of the constants above
     */
    public function __construct(public readonly string $error)
    {
        parent::__construct('External model answer declaration refused: ' . $error);
    }
}
