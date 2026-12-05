<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Integrations\ServiceKey;

use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Notification\Delivery\AbstractDeliveryChannel;
use Hilos\Notification\Delivery\DeliveryChannelRegistry;

class ServiceKeyTestMailRegistry extends DeliveryChannelRegistry
{
    /**
     * @return array<string, AbstractDeliveryChannel> Email delivery fixture
     */
    protected static function channels(): array
    {
        return [MailDeliveryChannel::NAME => new MailDeliveryChannel()];
    }
}
