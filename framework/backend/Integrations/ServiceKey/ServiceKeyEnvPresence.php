<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;

/** Confirmed counts for one environment key, or pending until the roster is known. */
final class ServiceKeyEnvPresence extends BaseDTO
{
    public const string PENDING = 'pending';
    public const string READY = 'ready';

    private const string state = 'state';
    private const string setNodes = 'setNodes';
    private const string totalNodes = 'totalNodes';
    private const string unansweredNodes = 'unansweredNodes';

    /**
     * @param int $setNodes Reporting nodes on which this key is set
     * @param int $totalNodes Known roster size, zero while pending
     * @param int $unansweredNodes Roster slots without a current report
     */
    public function __construct(
        public readonly int $setNodes = 0,
        public readonly int $totalNodes = 0,
        public readonly int $unansweredNodes = 0,
    ) {
    }

    /** @return ?ServiceKeySource Confirmed source, or null while presence is unknown */
    public function source(): ?ServiceKeySource
    {
        if ($this->setNodes > 0) {
            return ServiceKeySource::ENV;
        }

        return $this->totalNodes > 0 && $this->unansweredNodes === 0 ? ServiceKeySource::NONE : null;
    }

    /**
     * @param ?self $presence Cluster presence, or null when the row uses its local source
     * @param string $localSource Catalog source as carried by the row
     * @return ?string Known source, or null while cluster presence is incomplete
     */
    public static function knownSource(?self $presence, string $localSource): ?string
    {
        return $presence === null ? $localSource : $presence->source()?->value;
    }

    /** @return bool Whether reporting nodes disagree about presence */
    public function hasMismatch(): bool
    {
        return $this->setNodes > 0 && $this->setNodes < $this->totalNodes - $this->unansweredNodes;
    }

    /** @return array{state: 'pending'}|array{state: 'ready', setNodes: int, totalNodes: int, unansweredNodes: int} Browser presence */
    public function toArray(): array
    {
        return $this->totalNodes === 0 ? [self::state => self::PENDING] : [
            self::state => self::READY,
            self::setNodes => $this->setNodes,
            self::totalNodes => $this->totalNodes,
            self::unansweredNodes => $this->unansweredNodes,
        ];
    }

    /**
     * @param array<string, mixed> $data Browser presence
     * @return static Parsed presence
     * @throws InvalidFormatException When the state or counts are invalid
     */
    public static function fromArray(array $data): static
    {
        $state = self::requireString($data, self::state);
        if ($state === self::PENDING) {
            return new static();
        }
        if ($state !== self::READY) {
            throw new InvalidFormatException('Unknown service key environment presence state');
        }

        $set = self::requireInt($data, self::setNodes);
        $total = self::requireInt($data, self::totalNodes);
        $unanswered = self::requireInt($data, self::unansweredNodes);
        if ($total <= 0 || $unanswered < 0 || $unanswered > $total || $set < 0 || $set > $total - $unanswered) {
            throw new InvalidFormatException('Invalid service key environment presence counts');
        }

        return new static($set, $total, $unanswered);
    }
}
