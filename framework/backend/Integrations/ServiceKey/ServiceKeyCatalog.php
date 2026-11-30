<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Environment\Exception\EnvException;

/**
 * Reads the active project's service keys.
 */
final class ServiceKeyCatalog
{
    /**
     * @return list<ServiceKeyRow> Catalog order followed by OAuth provider order, with OAuth env keys represented once
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     */
    public function rows(): array
    {
        $oauthRows = (new OAuthServiceKeys())->rows();
        $oauthEnvKeys = [];
        foreach ($oauthRows as $row) {
            if ($row->envKey !== null) {
                $oauthEnvKeys[$row->envKey] = true;
            }
        }

        $rows = [];
        foreach ((new CatalogServiceKeys())->rows() as $row) {
            if (!isset($oauthEnvKeys[$row->code])) {
                $rows[] = $row;
            }
        }

        return [...$rows, ...$oauthRows];
    }

    /**
     * @param string $code Stable key code
     * @return ?ServiceKeyRow Current row, or null when the code is absent
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     */
    public function row(string $code): ?ServiceKeyRow
    {
        foreach ($this->rows() as $row) {
            if ($row->code === $code) {
                return $row;
            }
        }

        return null;
    }
}
