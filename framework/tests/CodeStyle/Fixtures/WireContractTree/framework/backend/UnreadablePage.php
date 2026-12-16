<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend;

/** Declares a PAGE that the reader cannot resolve, without its own BROWSER configuration. */
final class UnreadablePage extends PageBase
{
    public const string PAGE = WireNames::JOINED;
}
