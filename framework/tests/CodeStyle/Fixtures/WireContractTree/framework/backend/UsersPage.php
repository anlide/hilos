<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend;

/**
 * A framework base naming a page whose subscription only the demos declare: the reply is the framework's.
 */
abstract class UsersPage extends PageBase
{
    public const string PAGE = WireNames::USERS;
}
