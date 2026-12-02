<?php

declare(strict_types=1);

namespace Hilos\Core\Page\DTO;

use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants as Signals;
use Hilos\Core\Group\DTO\GroupSubscriptionErrorSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\WebSocketSignalData as Packet;

class PageSubscriptionErrorSignalData
{
    public function __construct(public readonly string $page, int $httpCode, string $errorCode, string $title, string $message)
    {
    }

    public static function forStatus(string $page, int $httpCode, string $errorCode): static
    {
        return new static($page, $httpCode, $errorCode, 'Error', 'Page refused');
    }

    public static function fromArray(array $data): self
    {
        return new self(...$data);
    }
}

final class Page404FactoryLookAlikes
{
    public function send(object $router, object $source, object $type, string $page, int $status, string $key): void
    {
        $router->queueAddressedTableSignal(
            Signals::SUBSCRIPTION_PAGE_ERROR,
            PageSubscriptionErrorSignalData::forStatus($page, $status, 'refused'),
            $key,
        );
        $router->queueSignalEnvelope(new SignalDTO(
            $source,
            $type,
            new SignalName(Signals::SUBSCRIPTION_PAGE_ERROR),
            new Packet(PageSubscriptionErrorSignalData::forStatus($page, $status, 'refused'), targetAcceptKey: $key),
        ));
        $router->queueSignal(
            signalData: new Packet(data: PageSubscriptionErrorSignalData::forStatus($page, $status, 'refused')),
            signalName: new SignalName(name: Signals::SUBSCRIPTION_PAGE_ERROR),
            signalType: $type,
            signalSource: $source,
        );

        $error = new Packet(data: PageSubscriptionErrorSignalData::forStatus($page, $status, 'refused'));
        $router->queueSignalEnvelope(new SignalDTO(
            $source, $type, new SignalName(Signals::SUBSCRIPTION_PAGE_ERROR), $error, meta: ['page' => $error->data->page],
        ));
        $queue = static fn () => $router->queueSignal(
            signalSource: $source, signalType: $type, signalName: new SignalName(Signals::SUBSCRIPTION_PAGE_ERROR), signalData: $error,
        );
        $queue();

        $refusal = PageSubscriptionErrorSignalData::forStatus($page, $status, 'refused');
        $send = static function () use ($router, $key, $refusal): void {
            $router->queueAddressedTableSignal(data: $refusal, acceptKey: $key, signalName: Signals::SUBSCRIPTION_PAGE_ERROR);
        };
        $send();
    }

    /** SUBSCRIPTION_PAGE_ERROR and new PageSubscriptionErrorSignalData can also appear in documentation. */
    public function otherUses(object $result): array
    {
        return [
            'new PageSubscriptionErrorSignalData',
            'subscription_page_error',
            $result instanceof PageSubscriptionErrorSignalData,
            [HttpConstants::RESPONSE_KEY_STATUS => HttpConstants::HTTP_NOT_FOUND],
            [Signals::SUBSCRIPTION_GROUP_ERROR, new GroupSubscriptionErrorSignalData('room', HttpConstants::HTTP_NOT_FOUND, 'not_found', 'Missing')],
        ];
    }
}
