<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Server\CommandServer;
use Hilos\Socket\Server\HttpServer;
use WeakReference;

/** Process-local return address of one parked socket across master FIFO assignments. */
final class LocalRequestSource extends SignalSource
{
    /** @var WeakReference<CommandServer|HttpServer> Server holding the original socket */
    private readonly WeakReference $server;

    /** @var array<string, WeakReference<self>> Native socket waits shared by FIFO readers in this process */
    private static array $parked = [];

    /** @var ?WeakReference<SignalRouter> FIFO that accepted the parked request */
    private readonly ?WeakReference $input;

    private ?int $canceledThrough = null;

    /** @var ?WeakReference<AbandonedCommandSink> Master that actually took this request from the shared FIFO */
    private ?WeakReference $reader = null;

    /**
     * @param CommandServer|HttpServer $server Transport accepting this parked request
     * @param ?string $key Original parking key on the server and its FIFO
     */
    public function __construct(CommandServer|HttpServer $server, private readonly ?string $key = null)
    {
        parent::__construct(self::DAEMON);
        $this->server = WeakReference::create($server);
        $this->input = $key !== null && Hilos::$sr !== null ? WeakReference::create(Hilos::$sr) : null;
        if ($key !== null) {
            self::$parked[$key] = WeakReference::create($this);
        }
    }

    /**
     * @param string $key Master-issued command attempt or server-issued HTTP id
     * @return ?self Original socket address while its hold is live
     */
    public static function parked(string $key): ?self
    {
        return (self::$parked[$key] ?? null)?->get();
    }

    /** @param AbandonedCommandSink $reader Master taking the request into its own dispatch and hold indexes */
    public function admit(AbandonedCommandSink $reader): void
    {
        $this->reader = WeakReference::create($reader);
    }

    /**
     * @param ?AbandonedCommandSink $acceptor Master that registered the listening server
     * @return ?AbandonedCommandSink Reader owning this request, or its acceptor before admission
     */
    public function abandon(?AbandonedCommandSink $acceptor): ?AbandonedCommandSink
    {
        $this->canceledThrough = $this->input?->get()?->dispatchTail;
        return $this->reader?->get() ?? $acceptor;
    }

    /**
     * @param SignalRouter $router FIFO about to admit the request
     * @param int $position Physical input position
     * @return bool Whether the socket left after this position was accepted
     */
    public function canceledAt(SignalRouter $router, int $position): bool
    {
        return $this->canceledThrough !== null && $position <= $this->canceledThrough && $this->input?->get() === $router;
    }

    /** Retires the exact address even when another router is now published. */
    public function forget(): void
    {
        if ($this->key !== null) {
            $current = self::parked($this->key);
            if ($current === null || $current === $this) {
                unset(self::$parked[$this->key]);
            }
        }
    }

    /** Releases a slot whose server left with its connections. */
    public function __destruct()
    {
        $this->forget();
    }

    /**
     * @param CommandReplyDTO|HttpReplyDTO $reply Refusal of the request that supplied this return address
     * @throws EventLoopException When the command client cannot cancel its held deadline
     */
    public function deliver(CommandReplyDTO|HttpReplyDTO $reply): void
    {
        $server = $this->server->get();
        if ($server instanceof CommandServer && $this->key !== null && $reply instanceof CommandReplyDTO) {
            $server->deliverAttempt($this->key, $reply);
            return;
        }
        if ($server?->heldRequestSource($reply->correlationId) === $this) {
            $server->deliver($reply->correlationId, $reply);
        }
    }
}
