<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend;

/**
 * An abstract framework page: one action proven on both sides, three each missing a piece,
 * one whose name never reaches a literal and one whose name is an empty one.
 */
abstract class SettingsPage extends PageBase
{
    public const array ACTIONS = [
        WireNames::COVERED => self::class,
        WireNames::UNSAMPLED => self::class,
        WireNames::PHP_ONLY => self::class,
        WireNames::READER_ONLY => self::class,
        WireNames::JOINED => self::class,
        WireNames::BLANK => self::class,
    ];
}
