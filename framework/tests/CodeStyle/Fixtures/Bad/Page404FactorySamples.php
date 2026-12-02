<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\Bad;

use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants as Signals;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData as Refusal;

final class Page404FactorySamples
{
    public function forStatus(string $page): Refusal
    {
        return new Refusal($page, HttpConstants::HTTP_FORBIDDEN, 'forbidden', 'Forbidden', 'Page refused');
    }

    public function send(object $router, string $page, string $key, string $constant): void
    {
        $router->queueAddressedTableSignal(Signals::SUBSCRIPTION_PAGE_ERROR, ['httpCode' => HttpConstants::HTTP_NOT_FOUND], $key);

        $data = Refusal::forStatus($page, HttpConstants::HTTP_NOT_FOUND, 'not_found');
        $data = Refusal::forStatus($page, HttpConstants::HTTP_FORBIDDEN, 'forbidden');
        $router->queueAddressedTableSignal(Signals::SUBSCRIPTION_PAGE_ERROR, $data, $key);

        $name = Signals::SUBSCRIPTION_PAGE_ERROR;
        $router->queueAddressedTableSignal($name, Refusal::forStatus($page, HttpConstants::HTTP_NOT_FOUND, 'not_found'), $key);

        $router->queueAddressedTableSignal(Signals::{$constant}, Refusal::forStatus($page, HttpConstants::HTTP_NOT_FOUND, 'not_found'), $key);
    }
}
