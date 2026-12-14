<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Server\WebSocketServer;
use WeakReference;

/** Exact local transport and address incarnation found through the server index. */
final readonly class BrowserDeliveryTarget
{
    /**
     * @param WebSocketServer $server Original owning server
     * @param int $slot Original roster slot
     * @param WebSocketClient $client Original connection
     * @param int $generation Original key incarnation on that slot
     */
    public function __construct(
        private WebSocketServer $server,
        private int $slot,
        private WebSocketClient $client,
        private int $generation,
    ) {
    }

    /** @return ?WebSocketClient Original connection, absent after it leaves or starts closing */
    public function getClient(): ?WebSocketClient
    {
        return $this->server->isCurrentClientTarget($this->slot, $this->client, $this->generation) ? $this->client : null;
    }

    /**
     * @param ?string $sessionTokenHash Original session behind this tab, absent for a guest
     * @return Closure(): bool Exact tab check that can outlive the socket in a parked reassessment
     */
    public function sessionGuard(?string $sessionTokenHash): Closure
    {
        $server = WeakReference::create($this->server);
        $client = WeakReference::create($this->client);
        $slot = $this->slot;
        $generation = $this->generation;
        return static function () use ($server, $client, $slot, $generation, $sessionTokenHash): bool {
            $tab = $client->get();

            return $tab !== null && $tab->sessionTokenHash === $sessionTokenHash
                && $server->get()?->isCurrentClientTarget($slot, $tab, $generation) === true;
        };
    }
}
