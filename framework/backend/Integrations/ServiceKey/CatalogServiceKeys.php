<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogResolver;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;

/**
 * Reads environment-backed keys declared in the project's service key catalog.
 */
final class CatalogServiceKeys implements ServiceKeyOwnerInterface
{
    /**
     * @param ?list<string> $codes Read only these declarations, or null for the full catalog
     */
    public function __construct(private readonly ?array $codes = null)
    {
    }

    /**
     * @return list<ServiceKeyRow> Declared keys whose consumers are present
     * @throws EnvException When a declared key cannot be read as a string from the env catalog
     */
    public function rows(): array
    {
        $rows = [];
        foreach (Hilos::serviceKeyCatalogClass()::getCatalog() as $code => $entry) {
            if ($this->codes !== null && !in_array($code, $this->codes, true)) {
                continue;
            }

            $use = $entry[ServiceKeyCatalogConstants::ENTRY_USE] ?? null;
            if ($use !== null && !$use->isPresent()) {
                continue;
            }

            $rows[] = new ServiceKeyRow(
                $code,
                $entry[ServiceKeyCatalogConstants::ENTRY_LABEL],
                $entry[ServiceKeyCatalogConstants::ENTRY_SERVICE],
                $use === null ? self::projectSection($entry[ServiceKeyCatalogConstants::ENTRY_PAGE] ?? null) : $use->section(),
                Hilos::$env !== null && Hilos::$env[$code]->string() !== '' ? ServiceKeySource::ENV : ServiceKeySource::NONE,
                $code,
            );
        }

        return $rows;
    }

    /**
     * @param ?string $page Declared page key, or null
     * @return ?ServiceKeySection Served page with a catalog label, or null
     */
    private static function projectSection(?string $page): ?ServiceKeySection
    {
        if ($page === null || !Hilos::$sr->servesPage($page)) {
            return null;
        }

        $identity = PageCatalogResolver::identity($page);

        return $identity === null ? null : new ServiceKeySection($page, [], $identity[PageCatalogConstants::CATALOG_ENTRY_LABEL]);
    }
}
