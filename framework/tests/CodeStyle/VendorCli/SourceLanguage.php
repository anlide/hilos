<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\VendorCli;

/**
 * What a runnable file of the repository is written in, and therefore which launch
 * forms of {@see VendorCliLaunchRule} are read in it.
 */
enum SourceLanguage
{
    case Php;

    /** TypeScript and JavaScript alike: one lexer and one set of `child_process` forms. */
    case JavaScript;

    case Python;

    /** A shell script, read as command lines rather than as calls. */
    case Shell;

    /** A `composer.json` or `package.json`, of which only `scripts` is read. */
    case Manifest;
}
