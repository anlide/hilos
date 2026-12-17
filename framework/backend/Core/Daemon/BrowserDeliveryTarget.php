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
    /** @var WeakReference<WebSocketServer> Server whose roster contains this address */
    private WeakReference $server;

    /** @var WeakReference<WebSocketClient> Transport whose address this was */
    private WeakReference $client;

    public string $acceptKey;

    /**
     * @param WebSocketServer $server Original owning server
     * @param int $slot Original roster slot
     * @param WebSocketClient $client Original connection
     * @param int $keyGeneration Original index incarnation on that slot
     */
    public function __construct(WebSocketServer $server, private int $slot, WebSocketClient $client, public int $keyGeneration)
    {
        $this->server = WeakReference::create($server);
        $this->client = WeakReference::create($client);
        $this->acceptKey = $client->acceptKey;
    }

    /** @return ?WebSocketClient Original connection, absent after it leaves or starts closing */
    public function getClient(): ?WebSocketClient
    {
        $client = $this->client->get();
        return $client !== null && $this->server->get()?->isCurrentClientTarget($this->slot, $client, $this->keyGeneration)
            ? $client : null;
    }

    /**
     * @param ?string $sessionTokenHash Original session behind this tab, absent for a guest
     * @return Closure(): bool Exact tab check that can outlive the socket in a parked reassessment
     */
    public function sessionGuard(?string $sessionTokenHash): Closure
    {
        return function () use ($sessionTokenHash): bool {
            $tab = $this->getClient();
            return $tab !== null && $tab->sessionTokenHash === $sessionTokenHash;
        };
    }
}
