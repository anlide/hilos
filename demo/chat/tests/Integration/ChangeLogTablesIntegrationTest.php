<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Demo\Chat\Database\Database;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Migration;
use Hilos\Database\Schema\EntitySchemaAudit;
use Hilos\Database\Schema\JournalColumnMode;
use Hilos\Database\Schema\JournalColumnPolicy;
use Hilos\Database\Schema\JournaledTables;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTableRow;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTableRow;
use Hilos\Tables\ChangeLog\HilosChangeLogTablesTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTablesTableRow;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerCatalog;
use Hilos\Utils\Helpers\TimeHelper;

/** The three registered viewport tables read real journal data through the section reader. */
final class ChangeLogTablesIntegrationTest extends IntegrationTestCase
{
    private const string KEY_PREFIX = 'journal.tables.hil1457.';

    private const array JOURNAL_CLEANUP_ORDER = [
        'hilos_change_log_value', 'hilos_change_log_change', 'hilos_change_log',
        'hilos_change_log_receipt', 'hilos_change_log_field', 'hilos_change_log_table',
    ];

    /** @var array<string, int> Journal row high-water marks before each case */
    private array $baseline = [];

    private ?TriggerFixtureState $triggerFixture = null;

    private bool $triggerInstallationStarted = false;

    /** @var list<array<string, mixed>> Triggers present before each case */
    private array $originalTriggers = [];

    /** @var ?int Fixture person to remove after triggers are dropped */
    private ?int $actorId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->triggerFixture = new TriggerFixtureState();
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Migration::setMigrationListPath(dirname(__DIR__, 2) . '/backend/Database/Migration');
        Migration::setMigrationName('Schema');
        JournalTriggerFiles::setPath(dirname(__DIR__, 2) . '/backend/Database/Migration/Triggers');
        $this->originalTriggers = TriggerCatalog::read();
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (self::JOURNAL_CLEANUP_ORDER as $table) {
            Database::sql("SELECT COALESCE(MAX(`id`), 0) AS `id` FROM {$database}.`{$table}`");
            $this->baseline[$table] = (int)Database::field('id');
        }
        $this->triggerInstallationStarted = true;
        JournalTriggerInstaller::apply();
    }

    protected function tearDown(): void
    {
        FixtureCleanup::run(
            function (): void {
                if (!$this->triggerInstallationStarted) {
                    return;
                }
                $rows = [];
                $rows[] = static fn () => Database::sqlRun('DELETE FROM `hilos_setting` WHERE `key` LIKE ?', [self::KEY_PREFIX . '%']);
                if ($this->actorId !== null) {
                    $rows[] = fn () => Database::sqlRun('DELETE FROM `hilos_user` WHERE `id` = ?', [$this->actorId]);
                }
                TriggerFixtureState::cleanUpJournal($this->baseline, ...$rows);
            },
            fn () => $this->triggerFixture?->restoreAfter($this->triggerInstallationStarted
                ? fn () => TriggerCatalog::replace($this->originalTriggers)
                : null),
            fn () => parent::tearDown(),
        );
    }

    public function testTableDeclarationsServeLiveSchemaModesAndJournalActivity(): void
    {
        JournalReceiptScope::run(
            JournalReceiptData::web(null, null, 31, 'setting.create', 'table-summary-test'),
            static function (): void {
                Database::sqlRun('INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?)',
                    [self::KEY_PREFIX . 'summary', 'string', 'first']);
            },
        );

        $table = new HilosChangeLogTablesTable();
        $window = $table->getPage(new TableQueryDTO());
        $live = EntitySchemaAudit::liveTables(DatabaseConnectionDefaults::PRIMARY_INDEX);
        self::assertSame(count($live), $window->totalCount);
        self::assertTrue($window->totalExact);
        $rows = [];
        foreach ($window->rows as $row) {
            self::assertInstanceOf(HilosChangeLogTablesTableRow::class, $row);
            $rows[$row->name] = $row;
        }
        self::assertEqualsCanonicalizing($live, array_keys($rows));
        self::assertTrue($rows['hilos_setting']->journaled);
        self::assertSame('framework', $rows['hilos_setting']->owner);
        self::assertGreaterThanOrEqual(1, $rows['hilos_setting']->changesLast24h);
        self::assertNotNull($rows['hilos_setting']->lastChangeAt);
        self::assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\z/', $rows['hilos_setting']->lastChangeAt);

        $mounted = JournaledTables::mounted();
        $schemas = LiveSchemaReader::read(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $expectedColumns = array_fill_keys([
            HilosChangeLogTablesTableRow::columnsValue,
            HilosChangeLogTablesTableRow::columnsPersonal,
            HilosChangeLogTablesTableRow::columnsBinary,
            HilosChangeLogTablesTableRow::columnsSecret,
            HilosChangeLogTablesTableRow::columnsNoise,
            HilosChangeLogTablesTableRow::columnsTrig,
        ], 0);
        foreach (JournalColumnPolicy::forTable($mounted[HilosDbContext::settings], $schemas['hilos_setting'], PiiRegistry::collect()) as $placement) {
            if ($placement->mode !== JournalColumnMode::RECORD_KEY) {
                $expectedColumns[$placement->mode->value]++;
            }
        }
        self::assertSame($expectedColumns, $rows['hilos_setting']->columns);
        self::assertFalse($rows['hilos_session']->journaled);
        self::assertNull($rows['hilos_session']->columns);
        self::assertNull($rows['hilos_session']->changesLast24h);
        self::assertNull($rows['hilos_session']->lastChangeAt);

        $tracked = $table->getPage(new TableQueryDTO(filter: [
            HilosChangeLogTablesTable::FILTER_JOURNAL => HilosChangeLogTablesTable::JOURNAL_TRACKED,
        ]));
        $expectedTracked = array_values(array_intersect(
            array_map(static fn(string $entityClass): string => $entityClass::_table, $mounted), $live,
        ));
        self::assertSame(count($expectedTracked), $tracked->totalCount);
        self::assertTrue($tracked->totalExact);
        self::assertEqualsCanonicalizing($expectedTracked, array_map(
            static fn(HilosChangeLogTablesTableRow $row): string => $row->name, $tracked->rows,
        ));
        foreach ($tracked->rows as $row) {
            self::assertTrue($row->journaled);
        }
    }

    public function testFeedAndHistoryServeRealWindowsFiltersAndSorts(): void
    {
        Database::sqlRun('INSERT INTO `hilos_user` (`name`, `admin`, `block`) VALUES (?, 0, 0)', ['Table Actor 1457']);
        $this->actorId = Database::lastInsertId();
        $key = self::KEY_PREFIX . 'record';
        Database::sqlRun('INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?)', [$key, 'string', 'first']);
        Database::sql('SELECT `id` FROM `hilos_setting` WHERE `key` = ?', [$key]);
        $recordId = (int)Database::field('id');
        $receiptIds = [];
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $moment = TimeHelper::nowMs() - TimeConstants::MS_PER_SECOND;
        foreach (['second' => $moment - 2, 'third' => $moment - 1, 'fourth' => $moment, 'fifth' => $moment] as $value => $createdAt) {
            $receiptIds[] = JournalReceiptScope::run(
                JournalReceiptData::web($this->actorId, null, 31, 'setting.update', 'table-test'),
                static function () use ($key, $value): ?int {
                    Database::sqlRun('UPDATE `hilos_setting` SET `value` = ? WHERE `key` = ?', [$value, $key]);
                    return JournalReceiptScope::currentId();
                },
            );
            Database::sqlRun("UPDATE {$journal}.`hilos_change_log_receipt` SET `created_at` = ? WHERE `id` = ?",
                [$createdAt, $receiptIds[array_key_last($receiptIds)]]);
        }
        Database::sqlRun('INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?)',
            [self::KEY_PREFIX . 'bare', 'string', 'outside']);

        $feed = new HilosChangeLogFeedTable();
        $filter = [
            HilosChangeLogFeedTable::FILTER_TABLE => 'hilos_setting',
            HilosChangeLogFeedTable::FILTER_PERIOD => 'hour',
        ];
        $query = new TableQueryDTO(search: '#' . $this->actorId, filter: $filter, limit: 2);
        $first = $feed->getPage($query);
        self::assertSame(4, $first->totalCount);
        self::assertTrue($first->totalExact);
        self::assertSame(0, $first->rowsBefore);
        self::assertSame(['receipt:' . $receiptIds[3], 'receipt:' . $receiptIds[2]], self::feedKeys($first->rows));
        self::assertSame(['createdAt', 'kind', 'id'], array_keys($first->lastAnchor->values));
        self::assertSame($moment, $first->firstAnchor->values['createdAt']);
        self::assertSame($moment, $first->lastAnchor->values['createdAt']);
        $newestFirst = [['field' => 'createdAt', 'direction' => 'desc']];
        self::assertSame($newestFirst, $first->appliedQuery?->sort?->toArray());
        $ascending = TableSortOrderDTO::of(new TableSortDTO(HilosChangeLogFeedTableRow::createdAt, TableConstants::ORDER_ASC));
        $askedAscending = $feed->getPage(new TableQueryDTO(search: $query->search, sort: $ascending, filter: $filter, limit: 2));
        self::assertSame($newestFirst, $askedAscending->appliedQuery?->sort?->toArray());
        self::assertSame(self::feedKeys($first->rows), self::feedKeys($askedAscending->rows));
        self::assertSame($first->lastAnchor->values, $askedAscending->lastAnchor->values);
        $next = $feed->getPage(new TableQueryDTO(
            search: '#' . $this->actorId, filter: $filter, limit: 2, anchor: $first->lastAnchor,
        ));
        self::assertSame(['receipt:' . $receiptIds[1], 'receipt:' . $receiptIds[0]], self::feedKeys($next->rows));
        self::assertSame(2, $next->rowsBefore);
        $previous = $feed->getPage(new TableQueryDTO(
            search: '#' . $this->actorId, filter: $filter, limit: 2,
            anchor: $next->firstAnchor, anchorDirection: TableAnchorDirection::Before,
        ));
        self::assertSame(self::feedKeys($first->rows), self::feedKeys($previous->rows));
        self::assertSame($newestFirst, $previous->appliedQuery?->sort?->toArray());
        $numbered = $feed->getPage(new TableQueryDTO(search: '#' . $this->actorId, filter: $filter, limit: 2, pageIndex: 1));
        self::assertSame(self::feedKeys($next->rows), self::feedKeys($numbered->rows));
        self::assertSame(2, $numbered->rowsBefore);
        self::assertSame([], $feed->getPage(new TableQueryDTO(
            search: '#' . $this->actorId, filter: $filter, limit: 2, pageIndex: 3,
        ))->rows);
        self::assertSame(4, $feed->getPage(new TableQueryDTO(
            search: '#' . $this->actorId,
            filter: $filter + [HilosChangeLogFeedTable::FILTER_CHANNEL => 'web'],
        ))->totalCount);
        $unfiltered = $feed->getPage(new TableQueryDTO(filter: $filter, limit: 50));
        self::assertContains('entry', array_map(static fn($row): string => $row->kind, $unfiltered->rows));

        $history = new HilosChangeLogHistoryTable();
        $historyFilter = [
            HilosChangeLogHistoryTable::FILTER_TABLE => 'hilos_setting',
            HilosChangeLogHistoryTable::FILTER_RECORD => [$recordId],
            HilosChangeLogHistoryTable::FILTER_PERIOD => 'hour',
        ];
        $newest = $history->getPage(new TableQueryDTO(filter: $historyFilter, limit: 2));
        self::assertSame(5, $newest->totalCount);
        self::assertSame(0, $newest->rowsBefore);
        self::assertSame('update', $newest->rows[0]->mutation);
        $historyPage = $history->getPage(new TableQueryDTO(filter: $historyFilter, limit: 2, pageIndex: 2));
        self::assertCount(1, $historyPage->rows);
        self::assertSame(4, $historyPage->rowsBefore);
        self::assertSame('create', $historyPage->rows[0]->mutation);
        self::assertSame(5, $history->getPage(new TableQueryDTO(filter: [
            HilosChangeLogHistoryTable::FILTER_TABLE => 'hilos_setting',
            HilosChangeLogHistoryTable::FILTER_RECORD => [(string)$recordId],
        ]))->totalCount);
        self::assertSame(4, $history->getPage(new TableQueryDTO(filter: $historyFilter + [
            HilosChangeLogHistoryTable::FILTER_FIELD => 'value',
        ]))->totalCount);
        $oldest = $history->getPage(new TableQueryDTO(
            filter: $historyFilter,
            sort: TableSortOrderDTO::of(new TableSortDTO(HilosChangeLogHistoryTableRow::createdAt, TableConstants::ORDER_ASC)),
            limit: 2,
        ));
        self::assertSame('create', $oldest->rows[0]->mutation);
        self::assertSame(5, $oldest->totalCount);
        self::assertSame($ascending->toArray(), $oldest->appliedQuery?->sort?->toArray());
    }

    public function testInvalidRecordLengthRefusesHistoryWindow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HilosChangeLogHistoryTable()->getPage(new TableQueryDTO(filter: [
            HilosChangeLogHistoryTable::FILTER_TABLE => 'hilos_setting',
            HilosChangeLogHistoryTable::FILTER_RECORD => [],
        ]));
    }

    /**
     * @param list<HilosChangeLogFeedTableRow> $rows Feed rows
     * @return list<string> Browser row keys in window order
     */
    private static function feedKeys(array $rows): array
    {
        return array_map(static fn(HilosChangeLogFeedTableRow $row): string => $row->rowKey, $rows);
    }

}
