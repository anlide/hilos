<?php

declare(strict_types=1);

namespace Hilos\StandGateway;

use Hilos\Core\Exception\ValidationException;

/** Refusal of a CLDR test declaration, returned as a 400 with its code in `error`. */
final class InvalidCldrReleaseException extends ValidationException
{
    /** A field the test route does not accept. */
    public const string FIELD_UNKNOWN = 'FIELD_UNKNOWN';

    /** A missing or malformed test key. */
    public const string KEY_INVALID = 'KEY_INVALID';

    /** A missing or unsupported release version. */
    public const string VERSION_INVALID = 'VERSION_INVALID';

    /** A malformed package map, unknown package or unknown mode. */
    public const string PARTS_INVALID = 'PARTS_INVALID';

    /** A malformed omission list or a name absent from this release. */
    public const string OMIT_INVALID = 'OMIT_INVALID';

    /** @param string $error Refusal code the spec reads */
    public function __construct(public readonly string $error)
    {
        parent::__construct('CLDR release declaration refused: ' . $error);
    }
}
