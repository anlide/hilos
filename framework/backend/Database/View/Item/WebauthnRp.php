<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Database\Actions\Item\WebauthnRpActions;
use Hilos\Database\Exception\View\Item\PropertyNotFoundException;
use Hilos\Database\Object\Item\WebauthnRp as ObjectWebauthnRp;
use Hilos\HilosException;

/**
 * Read-facing record of the domain the installation registers passkeys under.
 *
 * @extends DbItem<ObjectWebauthnRp>
 * @property-read WebauthnRpActions $actions
 * @property-read int $id
 * @property-read string $rpId WebAuthn relying party id, a bare host without scheme or port
 * @property-read string $environment Environment the domain was recorded in
 */
class WebauthnRp extends DbItem
{
    /**
     * @param string $name Scalar property or actions name
     * @return mixed Field value or inherited item member
     * @throws PropertyNotFoundException When the property is unknown
     * @throws HilosException Whatever the inherited getter raises
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            ObjectWebauthnRp::id => $this->_object->id,
            ObjectWebauthnRp::rpId => $this->_object->rpId,
            ObjectWebauthnRp::environment => $this->_object->environment,
            default => parent::__get($name),
        };
    }
}
