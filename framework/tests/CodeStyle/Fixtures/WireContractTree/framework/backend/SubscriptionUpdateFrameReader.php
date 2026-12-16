<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend;

/** The two update declarations used by the browser-proof fixture. */
final class SubscriptionUpdateFrameReader extends FrameReader
{
    public const string PAGE_UPDATE = 'page_update_subscription';

    public const string GROUP_UPDATE = 'group_update_subscription';

    /** @param string $type Type of the incoming frame */
    protected function onFrame(string $type): void
    {
        switch ($type) {
            case self::PAGE_UPDATE:
            case self::GROUP_UPDATE:
                break;
        }
    }
}
