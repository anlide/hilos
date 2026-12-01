<?php

declare(strict_types=1);

namespace Hilos\Pages\Integrations\DTO;

use Hilos\AdminViewMode\WireField;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogResolver;
use Hilos\Environment\Exception\EnvException;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalog;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;

/**
 * Section options for the Service keys table filter.
 */
final readonly class HilosIntegrationsServiceKeysData
{
    public const string DATA = 'integrationsServiceKeys';
    public const string SECTIONS = 'sections';
    public const string VALUE = 'value';
    public const string LABEL = 'label';

    /**
     * @param list<array{value: string, label: string}> $sections Section filter options in catalog order
     */
    private function __construct(private array $sections)
    {
    }

    /**
     * @return self Sections in order of first use, with the outside-sections option last when present
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     */
    public static function fromCatalog(): self
    {
        $sections = [];
        $hasOutsideSection = false;
        foreach ((new ServiceKeyCatalog())->rows() as $row) {
            $section = HilosIntegrationsServiceKeysTable::sectionOf($row);
            if ($section === HilosIntegrationsServiceKeysTable::SECTION_NONE) {
                $hasOutsideSection = true;
                continue;
            }

            $sections[$section] ??= [
                self::VALUE => $section,
                self::LABEL => PageCatalogResolver::identity($section)[PageCatalogConstants::CATALOG_ENTRY_LABEL],
            ];
        }

        if ($hasOutsideSection) {
            $sections[] = [self::VALUE => HilosIntegrationsServiceKeysTable::SECTION_NONE, self::LABEL => 'Outside sections'];
        }

        return new self(array_values($sections));
    }

    /** @return array{sections: list<array{value: string, label: string}>} Page data for the filter */
    public function toArray(): array
    {
        return [self::SECTIONS => $this->sections];
    }

    /** @return array<string, WireField> Section options visible to an admin-view-mode viewer */
    public static function wireFields(): array
    {
        return [self::SECTIONS => WireField::each([
            self::VALUE => WireField::notPersonal(),
            self::LABEL => WireField::notPersonal(),
        ])];
    }
}
