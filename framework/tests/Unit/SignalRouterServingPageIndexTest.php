<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Agent\AgentId;
use Hilos\Core\Router\SignalRouter;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SignalRouterPerInstancePageRoutingTest.php';

/** The socket registry can visit the original openings for one effective agent address. */
final class SignalRouterServingPageIndexTest extends TestCase
{
    public function testTopologyOwnerAndBoundInstancesHaveSeparateCohorts(): void
    {
        $router = new PerInstanceTestRouter();
        $plainPage = PerInstancePlainPage::PAGE;
        $plainType = PerInstancePlainPage::SUBSCRIPTION_AGENT_TYPE;
        $chatPage = PerInstanceChatPage::PAGE;
        $chatType = PerInstanceChatPage::SUBSCRIPTION_AGENT_TYPE;
        $router->subscribeToPage($plainPage, new WebSocketPageSubscribeSignalDTO('plain', $plainPage, []));
        $router->subscribeToPage($chatPage, new WebSocketPageSubscribeSignalDTO('first', $chatPage, ['chatId' => '42']));
        $router->subscribeToPage($chatPage, new WebSocketPageSubscribeSignalDTO('second', $chatPage, ['chatId' => '43']));

        $unbound = $router->servingPageWatermark();
        self::assertEquals([new AgentId($plainType)], iterator_to_array($router->servingPageAddresses($unbound), false));
        self::assertNull($router->servingPageSlotAfter($chatType, null, null, $unbound));
        $plainSlot = $router->servingPageSlotAfter($plainType, null, null, $unbound);
        self::assertNotNull($plainSlot);
        self::assertSame('plain', $router->servingPageAcceptKey($plainSlot, $plainType, null));
        self::assertSame([], $router->acceptKeysServedBy($plainType, null));

        $router->bindPageAgent('first', $chatPage, $chatType, '42');
        $router->bindPageAgent('second', $chatPage, $chatType, '43');
        self::assertNull($router->servingPageSlotAfter($chatType, '42', null, $unbound));

        $through = $router->servingPageWatermark();
        self::assertEquals(
            [new AgentId($plainType), new AgentId($chatType, '42'), new AgentId($chatType, '43')],
            iterator_to_array($router->servingPageAddresses($through), false),
        );
        $chatSlot = $router->servingPageSlotAfter($chatType, '42', null, $through);
        self::assertNotNull($chatSlot);
        self::assertSame('first', $router->servingPageAcceptKey($chatSlot, $chatType, '42'));
        self::assertNull($router->servingPageAcceptKey($chatSlot, $chatType, '43'));
        self::assertNull($router->servingPageSlotAfter($chatType, '42', $chatSlot, $through));
        self::assertSame(['first'], $router->acceptKeysServedBy($chatType, '42'));
    }

    public function testProjectFallbackKeepsItsSlotWhenExplicitlyBoundAndMerged(): void
    {
        $router = new class extends SignalRouter {
            /** @return ?string Project fallback for pages without a topology owner */
            protected function getDefaultPageSubscriptionAgentType(): ?string
            {
                return PerInstanceFallbackAgent::AGENT_TYPE;
            }
        };
        $page = 'unregistered_page';
        $type = PerInstanceFallbackAgent::AGENT_TYPE;
        $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO('tab', $page, ['label' => 'original']));
        $through = $router->servingPageWatermark();
        $slot = $router->servingPageSlotAfter($type, null, null, $through);
        self::assertNotNull($slot);
        $router->bindPageAgent('tab', $page, $type, null);
        $revision = $router->pageSubscriptionWatermark();

        $router->updatePageSubscription($page, new WebSocketPageUpdateSubscriptionSignalDTO('tab', $page, ['label' => 'current']));

        self::assertSame($slot, $router->servingPageSlotAfter($type, null, null, $through));
        $acceptKey = $router->servingPageAcceptKey($slot, $type, null);
        self::assertSame('tab', $acceptKey);
        self::assertSame(['label' => 'current'], $router->pageSubscription($acceptKey)?->params);
        self::assertNull($router->pageSubscriptionThrough($acceptKey, $revision));
        self::assertSame(['tab'], $router->acceptKeysServedBy($type, null));
    }

    public function testCursorContinuesPastARetiredSlotAndExcludesLaterOpenings(): void
    {
        $router = new PerInstanceTestRouter();
        $page = PerInstancePlainPage::PAGE;
        $type = PerInstancePlainPage::SUBSCRIPTION_AGENT_TYPE;
        $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO('first', $page, []));
        $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO('second', $page, []));
        $through = $router->servingPageWatermark();
        $first = $router->servingPageSlotAfter($type, null, null, $through);
        self::assertNotNull($first);

        $router->unsubscribeFromPage($page, new WebSocketPageUnsubscribeSignalDTO('first'));
        $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO('later', $page, []));
        self::assertNull($router->servingPageAcceptKey($first, $type, null));
        $second = $router->servingPageSlotAfter($type, null, $first, $through);
        self::assertNotNull($second);
        self::assertSame('second', $router->servingPageAcceptKey($second, $type, null));
        self::assertNull($router->servingPageSlotAfter($type, null, $second, $through));

        $router->unsubscribeFromAll('second');
        self::assertNull($router->servingPageAcceptKey($second, $type, null));
        self::assertNull($router->servingPageSlotAfter($type, null, null, $through));
    }

    public function testAddressChangesAndSameUrlReopenRetireTheOriginalSlots(): void
    {
        $router = new PerInstanceTestRouter();
        $page = PerInstanceChatPage::PAGE;
        $type = PerInstanceChatPage::SUBSCRIPTION_AGENT_TYPE;
        $opening = new WebSocketPageSubscribeSignalDTO('tab', $page, ['chatId' => '42']);
        $router->subscribeToPage($page, $opening);
        $router->bindPageAgent('tab', $page, $type, '42');
        $through = $router->servingPageWatermark();
        $first = $router->servingPageSlotAfter($type, '42', null, $through);
        self::assertNotNull($first);

        $router->bindPageAgent('tab', $page, $type, '43');
        $router->bindPageAgent('tab', $page, $type, '42');
        self::assertNull($router->servingPageAcceptKey($first, $type, '42'));
        self::assertNull($router->servingPageSlotAfter($type, '42', null, $through));
        $current = $router->servingPageWatermark();
        $second = $router->servingPageSlotAfter($type, '42', null, $current);
        self::assertNotNull($second);

        $router->subscribeToPage($page, $opening);
        $router->bindPageAgent('tab', $page, $type, '42');
        self::assertNull($router->servingPageAcceptKey($second, $type, '42'));
        self::assertNull($router->servingPageSlotAfter($type, '42', null, $current));
        $reopened = $router->servingPageSlotAfter($type, '42', null, $router->servingPageWatermark());
        self::assertNotNull($reopened);
        self::assertSame('tab', $router->servingPageAcceptKey($reopened, $type, '42'));
    }

    public function testAddressCursorSurvivesALeaveButExcludesNewInterest(): void
    {
        $router = new PerInstanceTestRouter();
        $chatPage = PerInstanceChatPage::PAGE;
        $chatType = PerInstanceChatPage::SUBSCRIPTION_AGENT_TYPE;
        $plainPage = PerInstancePlainPage::PAGE;
        $router->subscribeToPage($plainPage, new WebSocketPageSubscribeSignalDTO('plain', $plainPage, []));
        $router->subscribeToPage($chatPage, new WebSocketPageSubscribeSignalDTO('first', $chatPage, ['chatId' => '42']));
        $router->subscribeToPage($chatPage, new WebSocketPageSubscribeSignalDTO('second', $chatPage, ['chatId' => '42']));
        $router->subscribeToPage($chatPage, new WebSocketPageSubscribeSignalDTO('moving', $chatPage, ['chatId' => '43']));
        $router->bindPageAgent('first', $chatPage, $chatType, '42');
        $router->bindPageAgent('second', $chatPage, $chatType, '42');
        $router->bindPageAgent('moving', $chatPage, $chatType, '43');

        $addresses = $router->servingPageAddresses($router->servingPageWatermark());
        self::assertEquals(new AgentId(PerInstancePlainPage::SUBSCRIPTION_AGENT_TYPE), $addresses->current());
        $router->unsubscribeFromAll('first');
        $router->bindPageAgent('moving', $chatPage, $chatType, '44');
        $router->bindPageAgent('moving', $chatPage, $chatType, '43');
        $addresses->next();
        self::assertEquals(new AgentId($chatType, '42'), $addresses->current());
        $addresses->next();
        self::assertFalse($addresses->valid());
    }
}
