<?php

declare(strict_types=1);

namespace Hilos\Pages\Integrations\DTO;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Integrations\ServiceKey\ClusterServiceKeyPresence;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalog;
use Hilos\Integrations\ServiceKey\ServiceKeyEnvPresence;
use Hilos\Integrations\ServiceKey\ServiceKeyRow;
use Hilos\Integrations\ServiceKey\ServiceKeySource;

/** Complete read-only integrations overview, counted from the service-key catalog. */
final readonly class HilosIntegrationsOverviewData
{
    public const string DATA = 'integrationsOverview';
    public const string SERVICE_KEYS = 'serviceKeys';
    public const string COUNT = 'count';
    public const string NOT_SET = 'notSet';
    public const string NOT_ON_ALL_NODES = 'notOnAllNodes';
    public const string ENV_COVERAGE = 'envCoverage';

    /**
     * @param int $serviceKeyCount Declared service keys
     * @param int $serviceKeysNotSet Declared keys confirmed absent
     * @param ?int $notOnAllNodes Keys with different presence on reporting nodes
     * @param 'pending'|'partial'|'complete'|null $envCoverage Coverage of the cluster roster, null on standalone
     */
    public function __construct(
        public int $serviceKeyCount,
        public int $serviceKeysNotSet,
        public ?int $notOnAllNodes = null,
        public ?string $envCoverage = null,
    ) {
    }

    /**
     * @return self Current counts from the service-key catalog
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     */
    public static function fromCatalog(): self
    {
        return self::fromRows((new ServiceKeyCatalog())->rows(), ClusterServiceKeyPresence::current());
    }

    /**
     * @param list<ServiceKeyRow> $rows Whole service key catalog
     * @param ?ClusterServiceKeyPresence $picture Leased picture, or null on standalone
     * @return self Overview counts for the supplied picture
     */
    public static function fromRows(array $rows, ?ClusterServiceKeyPresence $picture): self
    {
        $notSet = 0;
        $mixed = 0;
        foreach ($rows as $row) {
            $presence = $picture?->presenceFor($row);
            if (ServiceKeyEnvPresence::knownSource($presence, $row->source->value) === ServiceKeySource::NONE->value) {
                $notSet++;
            }
            if ($presence?->hasMismatch() === true) {
                $mixed++;
            }
        }

        return new self(count($rows), $notSet, $picture === null ? null : $mixed, $picture?->coverage());
    }

    /**
     * @return array{serviceKeys: array{count: int, notSet: int, notOnAllNodes?: int, envCoverage?: string}} Browser overview
     */
    public function toArray(): array
    {
        return [
            self::SERVICE_KEYS => [
                self::COUNT => $this->serviceKeyCount,
                self::NOT_SET => $this->serviceKeysNotSet,
                ...($this->notOnAllNodes === null ? [] : [self::NOT_ON_ALL_NODES => $this->notOnAllNodes]),
                ...($this->envCoverage === null ? [] : [self::ENV_COVERAGE => $this->envCoverage]),
            ],
        ];
    }
}
