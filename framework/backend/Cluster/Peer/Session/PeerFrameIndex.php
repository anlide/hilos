<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;

/**
 * Payload-independent positions. A uniform run needs only its type, including a prepared Stop prefix.
 * A slot may carry compact reply information in place of its bare type. Branches follow the bounded height of the payload spans.
 */
final readonly class PeerFrameIndex
{
    public bool $hasFreezeWork;

    /**
     * @param int $frames Positions covered
     * @param string|PeerFrameReply|null $uniformSlot Common slot of a uniform run, null for raw payloads without a peer DTO
     * @param list<string|PeerFrameReply|null> $slots Slots of a mixed leaf
     * @param ?self $left Earlier positions of a branch
     * @param ?self $right Later positions of a branch
     * @param bool $freezeTransport Uniform run with additional local freeze transport work
     */
    private function __construct(
        public int $frames,
        private string|PeerFrameReply|null $uniformSlot,
        private array $slots = [],
        public ?self $left = null,
        public ?self $right = null,
        private bool $freezeTransport = false,
    ) {
        $this->hasFreezeWork = $freezeTransport || $left?->hasFreezeWork === true || $right?->hasFreezeWork === true
            || self::isFreezeSlot($uniformSlot) || array_any($slots, self::isFreezeSlot(...));
    }

    /**
     * @param int $frames Number of consecutive positions
     * @param string|PeerFrameReply|null $uniformSlot Common slot, absent in a raw payload span
     * @param bool $freezeTransport Whether the same local freeze work applies to each position
     * @return self Compact run
     */
    public static function uniform(int $frames, string|PeerFrameReply|null $uniformSlot, bool $freezeTransport = false): self
    {
        return new self($frames, $uniformSlot, freezeTransport: $freezeTransport);
    }

    /**
     * @param non-empty-list<string|PeerFrameReply|null> $slots Slots collected alongside one payload block
     * @return self A uniform run or the individual slots of a mixed block
     */
    public static function block(array $slots): self
    {
        $first = $slots[0];
        return array_all($slots, static fn (string|PeerFrameReply|null $slot): bool => $slot === $first)
            ? self::uniform(count($slots), $first)
            : new self(count($slots), null, $slots);
    }

    /**
     * @param self $left Earlier positions
     * @param self $right Later positions
     * @return self Combined index with no reference to the packed bytes
     */
    public static function join(self $left, self $right): self
    {
        $frames = $left->frames + $right->frames;
        if ($left->isUniform() && $right->isUniform() && $left->uniformSlot === $right->uniformSlot
            && $left->freezeTransport === $right->freezeTransport) {
            return self::uniform($frames, $left->uniformSlot, $left->freezeTransport);
        }
        if ($frames <= PeerPayloadSpan::BLOCK_FRAMES && !$left->hasFreezeWork && !$right->hasFreezeWork) {
            return new self($frames, null, [...$left->leafSlots(), ...$right->leafSlots()]);
        }
        return new self($frames, null, left: $left, right: $right);
    }

    /** @return bool Whether a single slot describes the whole interval */
    private function isUniform(): bool
    {
        return $this->left === null && $this->slots === [];
    }

    /** @return list<string|PeerFrameReply|null> Slots of a leaf that fits in one block */
    private function leafSlots(): array
    {
        return $this->slots ?: array_fill(0, $this->frames, $this->uniformSlot);
    }

    /**
     * @param int $offset Zero-based position within this leaf
     * @return string|PeerFrameReply|null Bare type or reply record supplied by the packer
     */
    public function slot(int $offset): string|PeerFrameReply|null
    {
        return $this->slots[$offset] ?? $this->uniformSlot;
    }

    /**
     * @param int $offset Zero-based position within this leaf
     * @return bool Whether the position's physical transport uses the freeze budget
     */
    public function isFreezePosition(int $offset): bool
    {
        return $this->freezeTransport || self::isFreezeSlot($this->slot($offset));
    }

    /**
     * @param string|PeerFrameReply|null $slot Packed position type or its reply record
     * @return bool Whether the slot identifies a freeze part
     */
    private static function isFreezeSlot(string|PeerFrameReply|null $slot): bool
    {
        return ($slot instanceof PeerFrameReply ? $slot->frameType : $slot) === PeerFreezePartDTO::MESSAGE_TYPE;
    }

    /**
     * @param int $frames Prefix length strictly between the two ends of this index
     * @return array{self, self} Index cut at the payload boundary
     */
    public function split(int $frames): array
    {
        if ($this->left === null) {
            return [
                new self($frames, $this->uniformSlot, array_slice($this->slots, 0, $frames), freezeTransport: $this->freezeTransport),
                new self($this->frames - $frames, $this->uniformSlot, array_slice($this->slots, $frames), freezeTransport: $this->freezeTransport),
            ];
        }
        if ($frames === $this->left->frames) {
            return [$this->left, $this->right];
        }
        if ($frames < $this->left->frames) {
            [$prefix, $tail] = $this->left->split($frames);
            return [$prefix, self::join($tail, $this->right)];
        }
        [$head, $suffix] = $this->right->split($frames - $this->left->frames);
        return [self::join($this->left, $head), $suffix];
    }
}
