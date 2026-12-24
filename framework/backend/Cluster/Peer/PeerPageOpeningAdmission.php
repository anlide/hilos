<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Closure;
use Hilos\Core\Daemon\PeerPageOpening;
use WeakMap;

/** Pre-write authority shared by the openings of one socket at one publisher start. */
final class PeerPageOpeningAdmission
{
    public bool $closed = false;

    /** @var array<string, WeakMap<PeerPageOpening, true>> Attempts by exact release coordinates */
    private array $openings = [];

    /** @param Closure(self): void $forget Releases the socket index when its last opening leaves */
    public function __construct(private readonly Closure $forget)
    {
    }

    /** @param PeerPageOpening $opening Admission still waiting for its first physical handoff */
    public function remember(PeerPageOpening $opening): void
    {
        $key = self::key($opening->agentId, $opening->page, $opening->deliveryId);
        $attempts = $this->openings[$key] ??= new WeakMap();
        $attempts[$opening] = true;
    }

    /** @param PeerPageOpening $opening Admission departing at handoff or on disposal */
    public function forget(PeerPageOpening $opening): void
    {
        $key = self::key($opening->agentId, $opening->page, $opening->deliveryId);
        $attempts = $this->openings[$key] ?? null;
        if ($attempts === null) {
            return;
        }
        unset($attempts[$opening]);
        if (count($attempts) === 0) {
            unset($this->openings[$key]);
        }
    }

    /**
     * @param string $agentId Exact release agent
     * @param string $page Exact release page
     * @param string $deliveryId Original socket-issued token
     */
    public function revoke(string $agentId, string $page, string $deliveryId): void
    {
        $key = self::key($agentId, $page, $deliveryId);
        $attempts = $this->openings[$key] ?? [];
        unset($this->openings[$key]);
        foreach ($attempts as $opening => $_) {
            $opening->release();
        }
    }

    /** A confirmed close also ends any outstanding direct questions for this socket. */
    public function close(): void
    {
        $this->closed = true;
        foreach ($this->openings as $attempts) {
            foreach ($attempts as $opening => $_) {
                if ($opening->relay !== null) {
                    $opening->release();
                }
            }
        }
    }

    /** Release the weak socket index once the last opening lets go. */
    public function __destruct()
    {
        ($this->forget)($this);
    }

    private static function key(string $agentId, string $page, string $deliveryId): string
    {
        return serialize([$agentId, $page, $deliveryId]);
    }
}
