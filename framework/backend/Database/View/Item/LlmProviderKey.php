<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Database\Actions\Item\LlmProviderKeyActions;
use Hilos\Database\Entity\Item\LlmProviderKey as EntityLlmProviderKey;
use Hilos\Database\Object\Item\LlmProviderKey as ObjectLlmProviderKey;
use Hilos\HilosException;

/**
 * @extends DbItem<ObjectLlmProviderKey>
 * @property-read string $provider Remote provider code
 * @property-read LlmProviderKeyActions $actions Writes for the selected provider
 */
class LlmProviderKey extends DbItem
{
    /**
     * @param string $name View field or inherited property
     * @return mixed Provider code or inherited property
     * @throws HilosException When the property cannot be read
     */
    public function __get(string $name)
    {
        return match ($name) {
            EntityLlmProviderKey::provider => $this->_object->provider,
            default => parent::__get($name),
        };
    }
}
