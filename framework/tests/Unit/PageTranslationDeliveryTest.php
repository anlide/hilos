<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\BrowserDeliveryAdmission;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Page\DTO\PageMovedSignalData;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\Delivery\DeliveryFrame;
use PHPUnit\Framework\TestCase;

final class PageTranslationDeliveryTest extends TestCase
{
    public function testHandoffKeepsTheOpeningAndARevisitCannotTakeItsAnswer(): void
    {
        $previous = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        try {
            $socket = PageTranslationSocket::createSocketless();
            $socket->connectTab('tab');
            $page = 'product';
            $first = $socket->subscribe($page)->data;
            $handoff = $socket->beginPageHandoff($page, [], $first->deliveryId);
            self::assertNotNull($handoff);
            self::assertNotSame($first->deliveryId, $handoff->deliveryId);
            $json = '{"type":"page_response","data":{"page":"product","translationRevision":3,"payload":{"data":{"a":{},"b":[],"c":{"0":1.0}}}}}';
            $reply = DeliveryFrame::fromJson($json, pageDeliveryId: $handoff->deliveryId);
            self::assertTrue($reply->isEvent());
            self::assertSame(BrowserDeliveryAdmission::Accepted, $socket->admitDeliveryFrame($reply));
            $sent = $socket->drainPage($page, $handoff->deliveryId);
            $expected = json_decode($json, flags: JSON_THROW_ON_ERROR);
            $expected->data->translationOpening = 1;
            self::assertSame(json_encode($expected, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), $sent);
            self::assertSame($json, $reply->json);

            $socket->acceptJson('{"type":"page_unsubscribe","page":"product"}');
            PageTranslationSocket::take(SignalTypeConstants::PAGE_UNSUBSCRIBE, $page);
            self::assertNull($socket->pageOpeningId($page));
            self::assertSame(BrowserDeliveryAdmission::Ended, $socket->admitDeliveryFrame($reply));
            $next = $socket->subscribe($page)->data;
            self::assertSame(BrowserDeliveryAdmission::Ended, $socket->admitDeliveryFrame($reply->withPageScope($next->deliveryId)));
            self::assertSame(BrowserDeliveryAdmission::Ended, $socket->admitDeliveryFrame(DeliveryFrame::fromJson($json)));
            $current = DeliveryFrame::fromJson($json, pageDeliveryId: $next->deliveryId);
            self::assertSame(BrowserDeliveryAdmission::Accepted, $socket->admitDeliveryFrame($current));
            $sent = $socket->drainPage($page, $next->deliveryId);
            $expected->data->translationOpening = 2;
            self::assertSame(json_encode($expected, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), $sent);
        } finally {
            Hilos::$sr = $previous;
        }
    }

    public function testTheAddressedCopyRetainsThePreparedConditionsAndProof(): void
    {
        $proof = str_repeat('b', 64);
        $guard = static fn () => null;
        $frame = DeliveryFrame::fromEnvelope([
            'type' => SignalTypeConstants::PAGE_RESPONSE,
            'data' => ['page' => 'product', 'translationRevision' => 7, 'pageSubscriptionProof' => $proof],
        ], subscriptionResponse: true, urgent: true)->withRecoveryScope('opening', $guard, nodeUpdateRecovery: true);
        $numbered = $frame->withTranslationOpening(2);

        self::assertSame($proof, $numbered->pageSubscriptionProof());
        self::assertSame('opening', $numbered->pageDeliveryId);
        self::assertTrue($numbered->isUrgent());
        self::assertTrue($numbered->subscriptionResponse);
        self::assertTrue($numbered->recovery);
        self::assertSame($guard, $numbered->nodeRecovery);
        self::assertTrue($numbered->nodeUpdateRecovery);
        self::assertSame(2, $numbered->getEnvelope()->data->translationOpening);
        self::assertFalse(property_exists($frame->getEnvelope()->data, 'translationOpening'));
    }

    public function testPageOutcomesOnlyReadPositiveSafeRevisionsOrOmission(): void
    {
        foreach ([
            PageResponseSignalData::class => ['page' => 'product'],
            PageMovedSignalData::class => ['page' => 'product', 'params' => [], 'targetPage' => 'shop', 'targetParams' => []],
            PageSubscriptionErrorSignalData::class => [
                'page' => 'product', 'httpCode' => 401, 'errorCode' => 'unauthorized', 'title' => 'Unauthorized', 'message' => 'Sign in.',
            ],
        ] as $type => $data) {
            self::assertArrayNotHasKey('translationRevision', $type::fromArray($data)->toArray());
            $largest = $type::fromArray($data + ['translationRevision' => 9_007_199_254_740_991]);
            self::assertSame(9_007_199_254_740_991, $largest->toArray()['translationRevision']);
            foreach ([null, 0, 1.5, 9_007_199_254_740_992] as $revision) {
                try {
                    $type::fromArray($data + ['translationRevision' => $revision]);
                    self::fail("Expected a positive safe revision in {$type}");
                } catch (InvalidFormatException $failure) {
                    self::assertNotSame('', $failure->getMessage());
                }
            }
        }
    }
}
