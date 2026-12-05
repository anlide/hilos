<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\DaemonSection\DTO\IntegrationsEnvPortionSignalData;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;

/** Worker-local mirror of the collector's leased environment presence reports. */
final class ClusterServiceKeyPresence
{
    private const string PARTIAL = 'partial';
    private const string COMPLETE = 'complete';

    private static ?self $picture = null;

    /** @var array<string, bool> Viewers of either page, marked true when rostered before a restart */
    private static array $viewers = [];

    /**
     * @param bool $hasFullSnapshot Whether the collector sent a whole roster
     * @param array<string, ?list<string>> $nodes Presence reports keyed by node id, null for a missing report
     */
    private function __construct(
        public readonly bool $hasFullSnapshot,
        private readonly array $nodes,
    ) {
    }

    /**
     * @return ?self Current cluster picture, including pending, or null on standalone
     * @throws EnvException When the cluster mode flag is invalid
     */
    public static function current(): ?self
    {
        return Hilos::$cluster?->isEnabled() === true ? self::picture() : null;
    }

    /** @return self Last leased picture, or an empty picture before the first snapshot */
    public static function picture(): self
    {
        return self::$picture ?? new self(false, []);
    }

    /**
     * @param IntegrationsEnvPortionSignalData $portion Full roster or changed slots
     * @return self New picture after the frame is applied
     */
    public static function applyPortion(IntegrationsEnvPortionSignalData $portion): self
    {
        $nodes = $portion->snapshot ? [] : self::picture()->nodes;
        foreach ($portion->nodes as $node) {
            $nodes[$node->nodeId] = $node->nonEmptyStringKeys;
        }

        return self::$picture = new self($portion->snapshot || self::picture()->hasFullSnapshot, $nodes);
    }

    /** @param string $acceptKey Connection that received a complete Integrations page response */
    public static function addViewer(string $acceptKey): void
    {
        self::$viewers[$acceptKey] ??= false;
    }

    /** @param string $acceptKey Connection leaving the section or closing */
    public static function removeViewer(string $acceptKey): void
    {
        if (!isset(self::$viewers[$acceptKey])) {
            return;
        }

        unset(self::$viewers[$acceptKey]);
        if (self::$viewers === []) {
            self::forget();
        }
    }

    /** @return list<string> Accept keys available for roster reconciliation */
    public static function viewerKeys(): array
    {
        return array_keys(self::$viewers);
    }

    /**
     * Carries roster evidence with the existing viewer mirror through an Index restart.
     *
     * @param list<string> $acceptKeys Viewers observed by the stopping Index
     */
    public static function rememberRosteredViewers(array $acceptKeys): void
    {
        foreach ($acceptKeys as $acceptKey) {
            if (isset(self::$viewers[$acceptKey])) {
                self::$viewers[$acceptKey] = true;
            }
        }
    }

    /** @return list<string> Current viewers already observed before an Index restart */
    public static function rosteredViewerKeys(): array
    {
        return array_keys(array_filter(self::$viewers));
    }

    /** Drops the leased picture at the end of local interest. */
    public static function forget(): void
    {
        self::$picture = null;
    }

    /**
     * @param ServiceKeyRow $row Catalog row with its local source and environment fallback
     * @return ?ServiceKeyEnvPresence Cluster presence, null when the row uses its catalog source
     */
    public function presenceFor(ServiceKeyRow $row): ?ServiceKeyEnvPresence
    {
        if ($row->source === ServiceKeySource::HERE || $row->envKey === null) {
            return null;
        }
        if (!$this->hasFullSnapshot || $this->nodes === []) {
            return new ServiceKeyEnvPresence();
        }

        $set = 0;
        $unanswered = 0;
        foreach ($this->nodes as $keys) {
            if ($keys === null) {
                $unanswered++;
            } elseif (in_array($row->envKey, $keys, true)) {
                $set++;
            }
        }

        return new ServiceKeyEnvPresence($set, count($this->nodes), $unanswered);
    }

    /** @return 'pending'|'partial'|'complete' Coverage of the known cluster roster */
    public function coverage(): string
    {
        if (!$this->hasFullSnapshot || $this->nodes === []) {
            return ServiceKeyEnvPresence::PENDING;
        }

        return in_array(null, $this->nodes, true) ? self::PARTIAL : self::COMPLETE;
    }
}
