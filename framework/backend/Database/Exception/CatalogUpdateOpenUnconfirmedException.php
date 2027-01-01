<?php

declare(strict_types=1);

namespace Hilos\Database\Exception;

use Hilos\Database\DatabaseException;

/** An external catalog attempt may have been stored although its opener could not accept it. */
final class CatalogUpdateOpenUnconfirmedException extends DatabaseException
{
}
