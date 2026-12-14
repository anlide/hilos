<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Constants\HilosPageRouteParams;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\JournalTriggerColumnTypes;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerRenderer;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Entity\Item\User;
use Hilos\Database\Schema\JournalColumnPolicy;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogTableContextPage;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTableRow;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/ChangeLogSectionPagesIntegrationTest.php';

#[IntegrationTest]
final class HilosChangeLogTablePagesWireContractTest extends ChangeLogSectionPagesEnvironment
{
    /** @return iterable<string, array{string, string, class-string<AbstractHilosChangeLogTableContextPage>}> Live-table page contracts */
    public static function tablePageContracts(): iterable
    {
        yield 'overview' => ['page/hilos_change_log_table.json', 'live-table', ChangeLogSectionWireTablePage::class];
        yield 'columns' => ['page/hilos_change_log_table_columns.json', 'table-columns', ChangeLogSectionWireTableColumnsPage::class];
        yield 'history' => ['page/hilos_change_log_table_history.json', 'table-history', ChangeLogSectionWireTableHistoryPage::class];
        yield 'triggers' => ['page/hilos_change_log_table_triggers.json', 'table-triggers', ChangeLogSectionWireTableTriggersPage::class];
    }

    /**
     * @param string $address Contract address
     * @param string $caseName Case within the contract
     * @param class-string<AbstractHilosChangeLogTableContextPage> $pageClass Subscribed table page
     */
    #[DataProvider('tablePageContracts')]
    public function testSendsTablePageAnswer(string $address, string $caseName, string $pageClass): void
    {
        $params = new PageRouteParams([HilosPageRouteParams::HILOS_CHANGE_LOG_TABLE_ID => User::_table]);
        // The reconnected History tab reports the table filter and numbered window it held.
        $windows = $pageClass === ChangeLogSectionWireTableHistoryPage::class ? [
            HilosChangeLogHistoryTable::TABLE => new TableWindowDescriptorDTO(
                filter: [HilosChangeLogHistoryTable::FILTER_TABLE => User::_table],
                sort: TableSortOrderDTO::of(new TableSortDTO(HilosChangeLogHistoryTableRow::createdAt, TableConstants::ORDER_DESC)),
                limit: 25,
                pageIndex: 0,
                rendered: [
                    HilosChangeLogHistoryTableRow::createdAt,
                    HilosChangeLogHistoryTableRow::recordKey,
                    HilosChangeLogHistoryTableRow::mutation,
                    HilosChangeLogHistoryTableRow::changes,
                    HilosChangeLogHistoryTableRow::actorLabel,
                    HilosChangeLogHistoryTableRow::actorId,
                    HilosChangeLogHistoryTableRow::actorDeleted,
                    HilosChangeLogHistoryTableRow::subjectId,
                    HilosChangeLogHistoryTableRow::subjectLabel,
                    HilosChangeLogHistoryTableRow::subjectDeleted,
                    HilosChangeLogHistoryTableRow::channel,
                    HilosChangeLogHistoryTableRow::receiptId,
                ],
            ),
        ] : [];

        WireContract::read($address)->prove([
            $caseName => fn (WireContractCase $case) => $case->assertSent($this->pageAnswer($pageClass, $params, $windows)),
        ]);
    }

    /** Publishes the service trigger definitions the live table catalog reads. */
    protected function setUpInTransaction(): void
    {
        parent::setUpInTransaction();
        $connection = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $schema = LiveSchemaReader::read($connection)[User::_table];
        JournalTriggerFiles::write(JournalTriggerRenderer::render(
            $schema,
            JournalColumnPolicy::forTable(User::class, $schema, PiiRegistry::collect()),
            JournalTriggerColumnTypes::read($connection),
            1,
        ));
    }
}
