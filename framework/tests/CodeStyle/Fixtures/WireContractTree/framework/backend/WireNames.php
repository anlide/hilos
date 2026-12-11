<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend;

/**
 * Names on the wire, kept apart from the classes that declare them, as production keeps them.
 * PONG reaches its literal through a second constant; JOINED never reaches one, and BLANK reaches
 * an empty one.
 */
final class WireNames
{
    public const string COVERED = 'covered';

    public const string UNSAMPLED = 'unsampled';

    public const string PHP_ONLY = 'php_only';

    public const string READER_ONLY = 'reader_only';

    public const string JOINED = 'join' . 'ed';

    public const string BLANK = '';

    public const string AGENT_RUN = 'agent_run';

    public const string USERS = 'users';

    public const string PING = 'ping';

    public const string PONG = self::PONG_TYPE;

    private const string PONG_TYPE = 'pong';
}
