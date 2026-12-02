<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

use Hilos\Core\Exception\LogicException;
use Throwable;

/** An assigned signal could not be packed before admission to its worker connection. */
final class WorkerDeliveryPackingException extends LogicException
{
    /**
     * @param int $deliveryId Original master delivery identity
     * @param ?Throwable $previous Failure from serializing the application payload
     */
    public function __construct(int $deliveryId, ?Throwable $previous = null)
    {
        parent::__construct("Cannot encode worker delivery {$deliveryId}.", previous: $previous);
    }
}
