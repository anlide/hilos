<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\Database;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureEnvironment;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureHilos;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureRecordEntity;

/** The fixture's executor changes and deletes its record, and the stored rows and the journal say so. */
#[IntegrationTest]
final class McpWriteFixtureIntegrationTest extends McpWriteFixtureEnvironment
{
    public function testChangeStoresTheNewLabelAndIsJournaledUnderItsReceipt(): void
    {
        self::assertSame([['id' => $this->recordId, 'label' => self::INITIAL_LABEL]], $this->storedRecord($this->recordId));

        $receiptId = $this->underReceipt(McpWriteFixtureHilos::CHANGE, fn () => $this->agent->change($this->recordId, 'Changed label'));

        self::assertSame([['id' => $this->recordId, 'label' => 'Changed label']], $this->storedRecord($this->recordId));
        $this->assertJournaled('update', $receiptId);
    }

    public function testDeleteRemovesTheRowAndIsJournaledUnderItsReceipt(): void
    {
        self::assertSame([['id' => $this->recordId, 'label' => self::INITIAL_LABEL]], $this->storedRecord($this->recordId));

        $receiptId = $this->underReceipt(McpWriteFixtureHilos::DELETE, fn () => $this->agent->delete($this->recordId));

        self::assertSame([], $this->storedRecord($this->recordId));
        $this->assertJournaled('delete', $receiptId);
    }

    public function testASignedInPersonAndAnAdministratorStandBesideTheRecord(): void
    {
        self::assertSame(
            [[self::USER_ID, 0], [self::ADMIN_USER_ID, 1]],
            array_map(
                static fn (array $row): array => [(int)$row['id'], (int)$row['admin']],
                Database::sql('SELECT id, admin FROM hilos_user ORDER BY id')->rows(),
            ),
        );
    }

    /**
     * Has the executor work under its own frame and a receipt of the agent channel.
     *
     * @param string $action Operation the receipt names
     * @param callable(): void $work Write the receipt covers
     * @return int Id of that receipt
     */
    private function underReceipt(string $action, callable $work): int
    {
        $receiptId = $this->asAgent(fn (): ?int => JournalReceiptScope::run(
            JournalReceiptData::agent($action, $this->agent->getId()),
            static function () use ($work): ?int {
                $work();

                return JournalReceiptScope::currentId();
            },
        ));
        self::assertIsInt($receiptId, 'The journal is configured, so the write has a receipt');

        return $receiptId;
    }

    /**
     * Holds the record's whole journal: its creation, then the one write of the case.
     *
     * @param string $mutation Mutation the case performed
     * @param int $receiptId Receipt that mutation ran under
     */
    private function assertJournaled(string $mutation, int $receiptId): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $entries = Database::sql(
            'SELECT entry.mutation_type, entry.record_key, entry.receipt_id, receipt.channel'
            . " FROM {$journal}.hilos_change_log entry"
            . " JOIN {$journal}.hilos_change_log_table source ON source.id = entry.table_id"
            . " LEFT JOIN {$journal}.hilos_change_log_receipt receipt ON receipt.id = entry.receipt_id"
            . ' WHERE source.name = ? ORDER BY entry.id',
            [McpWriteFixtureRecordEntity::_table],
        )->rows();

        $recordKey = "[{$this->recordId}]";
        self::assertSame(
            [['create', $recordKey, 'agent'], [$mutation, $recordKey, 'agent']],
            array_map(static fn (array $entry): array => [$entry['mutation_type'], $entry['record_key'], $entry['channel']], $entries),
        );
        self::assertSame($receiptId, (int)$entries[1]['receipt_id']);
    }
}
