<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Database\Actions\Collection\WebauthnRpsActions;
use Hilos\Database\Object\Item\WebauthnRp as ObjectWebauthnRp;
use Hilos\Database\View\Item\WebauthnRp;

/**
 * Write operations for the one row of the passkey domain record (HIL-2819).
 *
 * Empty on purpose: the row is written by {@see WebauthnRpsActions::record()} alone. The layer
 * is the door through which a project that extended the record with a column of its own would
 * write that column; a subclass does not invent an action layer the base never had
 * (docs/agents/orm/inheritance.md, *The Whole Chain*).
 *
 * @extends DbActions<WebauthnRp, ObjectWebauthnRp>
 * @property-read ObjectWebauthnRp $object
 */
class WebauthnRpActions extends DbActions
{
}
