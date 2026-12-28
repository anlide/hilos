<?php

declare(strict_types=1);

namespace Hilos\Tables\Security;

use Hilos\AdminViewMode\WireField;
use Hilos\Auth\OAuth\OAuthConfigResolver;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Table\Definition\SelfSnapshotTable;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableSnapshotDTO;
use Hilos\Core\Table\Exception\TableRowKeyMissingException;
use Hilos\Core\Table\Exception\TableSearchFieldUnknownException;
use Hilos\Core\Table\Exception\TableSearchNotSupportedException;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;

/**
 * Framework OAuth return-address table: the one address every provider redirects back to (HIL-286).
 *
 * A self-snapshot table of exactly one row: the address and the layer it comes from, as
 * {@see OAuthConfigResolver::resolveRedirectUri()} resolves it. The row is read-only and
 * reacts to no source change: the address follows HILOS_ORIGINS, which a running process
 * does not change.
 *
 * A project activates the table by registering it under a table key and binding that key
 * to the OAuth providers page in {@see Hilos::PAGE_TABLES}.
 */
class HilosSecurityOAuthRedirectTable extends TableDefinition implements SelfSnapshotTable
{
    /** Canonical table key under which a project registers this table in its TableContext. */
    public const string TABLE = 'hilosSecurityOauthRedirect';

    /** Wire slot the row payload rides under; must match the frontend return-address slot. */
    private const string ROW_SLOT = 'redirect';

    /**
     * Declares how many rows the first window carries: the table has one.
     *
     * @return int Rows the first window carries
     */
    public function windowSize(): int
    {
        return 1;
    }

    /**
     * Serializes the row into its internal browser-row envelope.
     *
     * @param AbstractTableRow $row Return-address row from this table's snapshot or mutation
     * @return array{rowKey: int|string, sources: array<string, mixed>} Internal browser-row envelope
     * @throws TableRowKeyMissingException When the row is a placeholder and carries no key
     */
    public function browserRow(AbstractTableRow $row): array
    {
        return [
            BrowserPageSignalData::rowKey => $row->requireRowKey(),
            BrowserPageSignalData::sources => [
                self::ROW_SLOT => $row->toArray(),
            ],
        ];
    }

    /**
     * Declares where each field of the return-address row comes from, for a viewer of the admin view mode (HIL-1250).
     *
     * No field is personal: the address is the installation's own public one.
     *
     * @return array<string, WireField>
     */
    public function wireFields(): array
    {
        return [
            HilosSecurityOAuthRedirectTableRow::rowKey => WireField::notPersonal(),
            HilosSecurityOAuthRedirectTableRow::source => WireField::notPersonal(),
            HilosSecurityOAuthRedirectTableRow::setState => WireField::notPersonal(),
            HilosSecurityOAuthRedirectTableRow::value => WireField::notPersonal(),
        ];
    }

    /**
     * Queries the one row.
     *
     * @param TableQueryDTO $query Table query parameters
     * @return TableSnapshotDTO Return-address table snapshot
     * @throws EnvException When HILOS_ORIGINS or APP_ENV cannot be read, or HILOS_ORIGINS is invalid
     * @throws TableSearchNotSupportedException When a term arrives and this table declares no searchable fields
     * @throws TableSearchFieldUnknownException When a declared field is carried by no row of the set
     */
    protected function query(TableQueryDTO $query): TableSnapshotDTO
    {
        return $this->filterInMemory([$this->row()->toArray()], $query);
    }

    /**
     * Configures the row shape used by the return-address table.
     */
    protected function init(): void
    {
        $this->setRowClass(HilosSecurityOAuthRedirectTableRow::class);
    }

    /**
     * Resolves the return address into the table's one row.
     *
     * @return HilosSecurityOAuthRedirectTableRow The row
     * @throws EnvException When HILOS_ORIGINS or APP_ENV cannot be read, or HILOS_ORIGINS is invalid
     */
    private function row(): HilosSecurityOAuthRedirectTableRow
    {
        $resolved = new OAuthConfigResolver()->resolveRedirectUri();

        return new HilosSecurityOAuthRedirectTableRow(
            rowKey: $resolved->field,
            value: (string) $resolved->value,
            source: $resolved->source->value,
            setState: $resolved->isSet,
        );
    }
}
