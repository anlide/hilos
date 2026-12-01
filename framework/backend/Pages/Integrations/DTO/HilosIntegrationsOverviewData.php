<?php

declare(strict_types=1);

namespace Hilos\Pages\Integrations\DTO;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalog;

/** Complete read-only integrations overview, counted from the service-key catalog. */
final readonly class HilosIntegrationsOverviewData
{
    public const string DATA = 'integrationsOverview';
    public const string SERVICE_KEYS = 'serviceKeys';
    public const string COUNT = 'count';
    public const string NOT_SET = 'notSet';

    /**
     * @param int $serviceKeyCount Declared service keys
     * @param int $serviceKeysNotSet Declared keys with no configured value
     */
    public function __construct(
        public int $serviceKeyCount,
        public int $serviceKeysNotSet,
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
        $rows = (new ServiceKeyCatalog())->rows();
        $notSet = 0;
        foreach ($rows as $row) {
            if (!$row->isSet()) {
                $notSet++;
            }
        }

        return new self(serviceKeyCount: count($rows), serviceKeysNotSet: $notSet);
    }

    /**
     * @return array{serviceKeys: array{count: int, notSet: int}} Browser overview without credential values
     */
    public function toArray(): array
    {
        return [
            self::SERVICE_KEYS => [
                self::COUNT => $this->serviceKeyCount,
                self::NOT_SET => $this->serviceKeysNotSet,
            ],
        ];
    }
}
