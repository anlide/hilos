<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Generator;
use Hilos\Core\Group\GroupMembership;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Runtime\Snapshot\RtWork;

/** Replies produced for one handshake and its exact family operation. */
final class DeferredGroupSocketReplies
{
    /** @var list<SignalDTO> Replies in their original queue order */
    private array $replies = [];

    private ?bool $applied = null;

    /**
     * @param string $acceptKey Original socket
     * @param int $generation Membership generation captured by the handshake
     * @param SignalSourceInterface $source Agent issuing the handshake and its session replies
     */
    public function __construct(
        public readonly string $acceptKey,
        private readonly int $generation,
        public readonly SignalSourceInterface $source,
    ) {
    }

    /** @return bool Whether the socket still holds the handshake's generation */
    public function isCurrent(): bool
    {
        return GroupMembership::generation($this->acceptKey) === $this->generation;
    }

    /** @return bool Whether the original IPC still owes a result */
    public function isPending(): bool
    {
        return $this->applied === null;
    }

    /** @return bool Whether this receipt permits the original reply to leave */
    public function permitsReply(): bool
    {
        return $this->applied === true && $this->isCurrent();
    }

    /** @param SignalDTO $signal Original reply waiting for this receipt */
    public function hold(SignalDTO $signal): void
    {
        $this->replies[] = $signal;
    }

    /** @param bool $applied Whether the original IPC confirmed the family change */
    public function settle(bool $applied): void
    {
        $this->applied ??= $applied;
    }

    /** Drops only this attempt's replies when its original wait ends without a result. */
    public function retire(): void
    {
        $this->applied = false;
        $this->replies = [];
    }

    /** @return Generator<int, RtWork, int, void> Physical release of replies whose authority just ended */
    public function retireInPortions(): Generator
    {
        $this->applied = false;
        $release = self::release($this->replies);
        $this->replies = [];
        return $release;
    }

    /**
     * @param list<SignalDTO> $replies Detached original replies
     * @return Generator<int, RtWork, int, void> One envelope released per step
     */
    private static function release(array $replies): Generator
    {
        while ($replies !== []) {
            yield new RtWork();
            array_pop($replies);
        }
    }

    /** @return list<SignalDTO> Eligible held replies, consumed once */
    public function takeReplies(): array
    {
        $replies = $this->permitsReply() ? $this->replies : [];
        $this->replies = [];
        return $replies;
    }
}
