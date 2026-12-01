<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

/**
 * Lexical categories of a custom trigger body.
 *
 * @internal
 */
enum CustomTriggerTokenKind
{
    case Word;
    case QuotedIdentifier;
    case Literal;
    case Symbol;
    case Variable;
    case Parameter;
    case ExecutableComment;
    case Unrecognized;
}
