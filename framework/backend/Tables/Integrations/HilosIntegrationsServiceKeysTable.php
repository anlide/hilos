<?php

declare(strict_types=1);

namespace Hilos\Tables\Integrations;

use Hilos\AdminViewMode\WireField;
use Hilos\Constants\HilosPageConstants;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\Definition\SelfSnapshotTable;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\Core\Table\DTO\TableFacetCountDTO;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableRowMutationDTO;
use Hilos\Core\Table\DTO\TableSnapshotDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\Exception\TableRowKeyMissingException;
use Hilos\Core\Table\Exception\TableSearchFieldUnknownException;
use Hilos\Core\Table\Exception\TableSearchNotSupportedException;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Core\Table\TableFacetTally;
use Hilos\Database\DatabaseException;
use Hilos\Database\Pages\PageCatalogResolver;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Integrations\ServiceKey\ClusterServiceKeyPresence;
use Hilos\Integrations\ServiceKey\ModelProviderServiceKeys;
use Hilos\Integrations\ServiceKey\OAuthServiceKeys;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalog;
use Hilos\Integrations\ServiceKey\ServiceKeyEnvPresence;
use Hilos\Integrations\ServiceKey\ServiceKeyRow;
use Hilos\Tables\Security\HilosSecurityOAuthProvidersTable;

/**
 * Service key catalog with in-memory search, filters and facet counts.
 */
final class HilosIntegrationsServiceKeysTable extends TableDefinition implements SelfSnapshotTable
{
    public const string TABLE = 'hilosIntegrationsServiceKeys';
    public const string FILTER_SOURCE = 'source';
    public const string FILTER_SECTION = 'section';
    public const string SECTION_NONE = 'none';
    public const string ROW_SLOT = 'key';

    private const array FACETED_FILTERS = [self::FILTER_SOURCE, self::FILTER_SECTION];

    /** @return int Rows in the first window */
    public function windowSize(): int
    {
        return 25;
    }

    /** @return TableSortOrderDTO Opening order by ascending key label */
    public function defaultSort(): TableSortOrderDTO
    {
        return TableSortOrderDTO::of(new TableSortDTO(HilosIntegrationsServiceKeysTableRow::label));
    }

    /**
     * @param SourceChange $change Committed source change
     * @return ?TableRowMutationDTO Updated key row for a declared provider
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     */
    public function buildMutationForSourceEvent(SourceChange $change): ?TableRowMutationDTO
    {
        $key = in_array($change->sourceKey, OAuthServiceKeys::READS_DB, true)
            ? HilosSecurityOAuthProvidersTable::providerKeyFromSourceChange($change)
            : ModelProviderServiceKeys::codeForChange($change);
        $row = $key === null ? null : (new ServiceKeyCatalog())->row($key);

        return $row === null ? null : $this->mutation(
            TableMutationType::Update,
            $row->code,
            self::rowFor($row, ClusterServiceKeyPresence::current()),
        );
    }

    /**
     * @param ClusterServiceKeyPresence $before Leased picture before the frame
     * @param ClusterServiceKeyPresence $after Leased picture after the frame
     * @return list<TableRowMutationDTO> Updated rows from the whole catalog
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     */
    public static function pictureMutations(ClusterServiceKeyPresence $before, ClusterServiceKeyPresence $after): array
    {
        $mutations = [];
        foreach ((new ServiceKeyCatalog())->rows() as $row) {
            $previous = self::rowFor($row, $before);
            $current = self::rowFor($row, $after);
            if ($current->source !== $previous->source
                || $current->envPresence?->toArray() !== $previous->envPresence?->toArray()
                || $current->daemonMismatchPage !== $previous->daemonMismatchPage
            ) {
                $mutations[] = new TableRowMutationDTO(TableMutationType::Update, $row->code, $current);
            }
        }

        return $mutations;
    }

    /**
     * @param AbstractTableRow $row Service key table row
     * @return array{rowKey: int|string, sources: array<string, mixed>} Internal browser-row envelope
     * @throws TableRowKeyMissingException When the row carries no key
     */
    public function browserRow(AbstractTableRow $row): array
    {
        return [
            BrowserPageSignalData::rowKey => $row->requireRowKey(),
            BrowserPageSignalData::sources => [self::ROW_SLOT => $row->toArray()],
        ];
    }

    /** @return array<string, WireField> Service key fields visible to an admin-view-mode viewer */
    public function wireFields(): array
    {
        return [
            HilosIntegrationsServiceKeysTableRow::code => WireField::notPersonal(),
            HilosIntegrationsServiceKeysTableRow::label => WireField::notPersonal(),
            HilosIntegrationsServiceKeysTableRow::service => WireField::notPersonal(),
            HilosIntegrationsServiceKeysTableRow::sectionPage => WireField::notPersonal(),
            HilosIntegrationsServiceKeysTableRow::sectionParams => WireField::notPersonal(),
            HilosIntegrationsServiceKeysTableRow::sectionLabel => WireField::notPersonal(),
            HilosIntegrationsServiceKeysTableRow::section => WireField::notPersonal(),
            HilosIntegrationsServiceKeysTableRow::source => WireField::notPersonal(),
            HilosIntegrationsServiceKeysTableRow::settable => WireField::notPersonal(),
            HilosIntegrationsServiceKeysTableRow::envPresence => WireField::notPersonal(),
            HilosIntegrationsServiceKeysTableRow::daemonMismatchPage => WireField::notPersonal(),
        ];
    }

    /**
     * @param TableQueryDTO $query Window query with its search scope
     * @param array<string, list<int|float|string|bool>> $wanted Options to count by filter key
     * @return array<string, array{any: TableFacetCountDTO, options: array<array-key, TableFacetCountDTO>}> Source and section counts
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     * @throws TableSearchNotSupportedException When search has no supported fields
     * @throws TableSearchFieldUnknownException When a search field is absent from the rows
     */
    public function facetCounts(TableQueryDTO $query, array $wanted): array
    {
        $rows = $this->rows();

        return TableFacetTally::forFilters(
            $query,
            array_intersect_key($wanted, array_flip(self::FACETED_FILTERS)),
            fn(TableQueryDTO $set): TableFacetCountDTO => new TableFacetCountDTO(
                $this->filterInMemory($this->narrow($rows, $set), $set)->totalCount,
                true,
            ),
        );
    }

    /**
     * @param string|int $rowKey Stable key to look for
     * @param TableQueryDTO $query Window query with its search scope
     * @return bool Whether the key is in the searched and filtered set
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     * @throws TableSearchNotSupportedException When search has no supported fields
     * @throws TableSearchFieldUnknownException When a search field is absent from the rows
     */
    public function containsRow(string|int $rowKey, TableQueryDTO $query): bool
    {
        return $this->containsRowInMemory($this->narrow($this->rows(), $query), $rowKey, $query);
    }

    /**
     * @param ServiceKeyRow $row Catalog row to project
     * @param ?ClusterServiceKeyPresence $picture Current leased picture, or null on standalone
     * @return HilosIntegrationsServiceKeysTableRow Browser payload for the catalog row
     */
    public static function rowFor(ServiceKeyRow $row, ?ClusterServiceKeyPresence $picture = null): HilosIntegrationsServiceKeysTableRow
    {
        $presence = $picture?->presenceFor($row);
        $mismatch = $presence?->hasMismatch() === true
            && Hilos::$sr->servesPage(HilosPageConstants::HILOS_DAEMON_ENV_MISMATCH);

        return new HilosIntegrationsServiceKeysTableRow(
            code: $row->code,
            label: $row->label,
            service: $row->service,
            sectionPage: $row->section?->page,
            sectionParams: $row->section?->params ?? [],
            sectionLabel: $row->section?->label,
            section: self::sectionOf($row),
            source: ServiceKeyEnvPresence::knownSource($presence, $row->source->value) ?? $row->source->value,
            settable: $row->settable,
            envPresence: $presence,
            daemonMismatchPage: $mismatch ? HilosPageConstants::HILOS_DAEMON_ENV_MISMATCH : null,
        );
    }

    /**
     * @param ServiceKeyRow $row Catalog row with its optional link target
     * @return string Top-level admin section key or the outside-sections filter value
     */
    public static function sectionOf(ServiceKeyRow $row): string
    {
        return $row->section === null
            ? self::SECTION_NONE
            : PageCatalogResolver::topSection($row->section->page) ?? self::SECTION_NONE;
    }

    /**
     * @param TableQueryDTO $query Window filters, search and order
     * @return TableSnapshotDTO Service keys in catalog order unless a sort was requested
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     * @throws TableSearchNotSupportedException When search has no supported fields
     * @throws TableSearchFieldUnknownException When a search field is absent from the rows
     */
    protected function query(TableQueryDTO $query): TableSnapshotDTO
    {
        return $this->filterInMemory($this->narrow($this->rows(), $query), $query);
    }

    /** @return array<string, string> Sortable label mapped to its payload field */
    protected function sortableFields(): array
    {
        return [HilosIntegrationsServiceKeysTableRow::label => HilosIntegrationsServiceKeysTableRow::label];
    }

    /** @return array<string, string> Search fields mapped to themselves for in-memory matching */
    protected function searchableFields(): array
    {
        return [
            HilosIntegrationsServiceKeysTableRow::label => HilosIntegrationsServiceKeysTableRow::label,
            HilosIntegrationsServiceKeysTableRow::code => HilosIntegrationsServiceKeysTableRow::code,
            HilosIntegrationsServiceKeysTableRow::service => HilosIntegrationsServiceKeysTableRow::service,
        ];
    }

    /** Registers the table's row type. */
    protected function init(): void
    {
        $this->setRowClass(HilosIntegrationsServiceKeysTableRow::class);
    }

    /**
     * @return list<HilosIntegrationsServiceKeysTableRow> Service key rows in catalog order
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     */
    private function rows(): array
    {
        $picture = ClusterServiceKeyPresence::current();

        return array_map(
            static fn(ServiceKeyRow $row): HilosIntegrationsServiceKeysTableRow => self::rowFor($row, $picture),
            (new ServiceKeyCatalog())->rows(),
        );
    }

    /**
     * @param list<HilosIntegrationsServiceKeysTableRow> $rows Service key rows in catalog order
     * @param TableQueryDTO $query Source and section filters
     * @return list<array<string, mixed>> Payloads that satisfy both filters
     */
    private function narrow(array $rows, TableQueryDTO $query): array
    {
        $source = HilosSecurityOAuthProvidersTable::filterString($query, self::FILTER_SOURCE);
        $section = HilosSecurityOAuthProvidersTable::filterString($query, self::FILTER_SECTION);

        $matches = [];
        foreach ($rows as $row) {
            if (($source === null || $row->knownSource() === $source) && ($section === null || $row->section === $section)) {
                $matches[] = $row->toArray();
            }
        }

        return $matches;
    }
}
