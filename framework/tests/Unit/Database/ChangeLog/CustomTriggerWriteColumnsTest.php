<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database\ChangeLog;

use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\CustomTriggerFile;
use Hilos\Database\ChangeLog\CustomTriggerHeader;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumns;
use Hilos\Database\ChangeLog\JournalTriggerFile;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseNames;
use Hilos\Tests\Fixtures\TriggerSourceState;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class CustomTriggerWriteColumnsTest extends TestCase
{
    private const array CONFIGURATION_PROPERTIES = [
        'configurations', 'databaseBindings', 'connections', 'resultSets', 'lastSql', 'closedByHand', 'transactionIndex',
    ];

    /** @var array<string, mixed> Process configuration changed by Database::configure() */
    private array $previousConfiguration = [];

    private ?TriggerSourceState $triggerSource = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->triggerSource = new TriggerSourceState();
        foreach (self::CONFIGURATION_PROPERTIES as $property) {
            $this->previousConfiguration[$property] = new ReflectionProperty(Database::class, $property)->getValue();
        }
        Database::configure(database: 'fixture_primary');
    }

    protected function tearDown(): void
    {
        foreach ($this->previousConfiguration as $property => $value) {
            new ReflectionProperty(Database::class, $property)->setValue(null, $value);
        }
        $this->triggerSource?->restore();
        parent::tearDown();
    }

    public function testUnitesExactWriteTargetsAcrossFiles(): void
    {
        $columns = new CustomTriggerWriteColumns([
            self::customFile('invoice_totals', new CustomTriggerHeader(['Invoice' => ['netTotal', 'taxTotal']], [], [])),
            self::customFile('invoice_status', new CustomTriggerHeader(['Invoice' => ['netTotal', 'status']], [], [])),
        ]);
        $primary = Database::getDatabase(DatabaseNames::PRIMARY);

        self::assertSame(['netTotal' => true, 'taxTotal' => true, 'status' => true], $columns->forTable($primary, 'Invoice'));
        self::assertSame([], $columns->forTable($primary, 'invoice'));
        self::assertSame([], $columns->forTable($primary, 'invoice_line'));
    }

    public function testIgnoresServiceTombstoneAndFilesWithoutWrites(): void
    {
        $columns = new CustomTriggerWriteColumns([
            new JournalTriggerFile('hilos_cl_invoice_after_insert', 'BEGIN END', 0, false),
            self::customFile('retired_totals', new CustomTriggerHeader([], [], []), tombstone: true),
            self::customFile('archive_invoice', new CustomTriggerHeader([], ['invoice'], ['invoice'])),
        ]);
        $primary = Database::getDatabase(DatabaseNames::PRIMARY);

        self::assertSame([], $columns->forTable($primary, 'invoice'));
        self::assertSame([], $columns->forTable($primary, 'invoice_line'));
    }

    public function testUsesPhysicalSchemaEvenWhenBindingsShareARowConnection(): void
    {
        $primary = Database::getDatabase(DatabaseNames::PRIMARY);
        Database::configure(index: ChangeLogDatabase::CONNECTION_INDEX, database: ChangeLogDatabase::configuredName());
        Database::configure(index: 2, user: 'alias_user', database: $primary->getDatabaseName());
        Database::registerDatabase('primary_alias', schemaIndex: 2, connectionIndex: DatabaseConnectionDefaults::PRIMARY_INDEX);
        Database::configure(index: 3, host: 'remote.invalid', database: $primary->getDatabaseName());
        Database::registerDatabase('remote', schemaIndex: 3);

        $columns = new CustomTriggerWriteColumns([
            self::customFile('invoice_totals', new CustomTriggerHeader(['invoice' => ['total']], [], [])),
        ]);

        self::assertSame(['total' => true], $columns->forTable(Database::getDatabase('primary_alias'), 'invoice'));
        self::assertSame([], $columns->forTable(Database::getDatabase(DatabaseNames::CHANGE_LOG), 'invoice'));
        self::assertSame([], $columns->forTable(Database::getDatabase('remote'), 'invoice'));
    }

    public function testProjectsBeforeWritesBySubjectTableAndEvent(): void
    {
        $primary = Database::getDatabase(DatabaseNames::PRIMARY);
        Database::configure(index: 2, user: 'alias_user', database: $primary->getDatabaseName());
        Database::registerDatabase('primary_alias', schemaIndex: 2, connectionIndex: DatabaseConnectionDefaults::PRIMARY_INDEX);
        Database::configure(index: 3, database: 'secondary_fixture');
        Database::registerDatabase('secondary', schemaIndex: 3, connectionIndex: DatabaseConnectionDefaults::PRIMARY_INDEX);

        $columns = new CustomTriggerWriteColumns([
            self::customFile(
                'invoice_insert_totals',
                new CustomTriggerHeader(['invoice' => ['total'], 'invoice_line' => ['invoice_total']], [], []),
                table: 'invoice',
                timing: 'BEFORE',
            ),
            self::customFile(
                'invoice_update_tax',
                new CustomTriggerHeader(['invoice' => ['tax']], [], []),
                table: 'invoice',
                timing: 'BEFORE',
                event: 'UPDATE',
            ),
            self::customFile('invoice_line_status', new CustomTriggerHeader(['invoice' => ['line_status']], [], []), event: 'UPDATE'),
            self::customFile(
                'invoice_line_archive',
                new CustomTriggerHeader(['invoice' => ['archived_lines']], [], []),
                timing: 'BEFORE',
                event: 'DELETE',
            ),
            new JournalTriggerFile('hilos_cl_invoice_after_insert', 'BEGIN END', 0, false),
            self::customFile('retired_totals', new CustomTriggerHeader([], [], []), tombstone: true),
        ]);

        self::assertSame(['total' => true], $columns->forBeforeEvent($primary, 'invoice', 'INSERT'));
        self::assertSame(['tax' => true], $columns->forBeforeEvent($primary, 'invoice', 'UPDATE'));
        self::assertSame([], $columns->forBeforeEvent($primary, 'invoice', 'DELETE'));
        self::assertSame([], $columns->forBeforeEvent($primary, 'invoice_line', 'INSERT'));
        self::assertSame([], $columns->forBeforeEvent($primary, 'invoice_line', 'UPDATE'));
        self::assertSame([], $columns->forBeforeEvent($primary, 'invoice_line', 'DELETE'));
        self::assertSame([], $columns->forBeforeEvent($primary, 'Invoice', 'INSERT'));
        self::assertSame(['total' => true], $columns->forBeforeEvent(Database::getDatabase('primary_alias'), 'invoice', 'INSERT'));
        self::assertSame([], $columns->forBeforeEvent(Database::getDatabase('secondary'), 'invoice', 'INSERT'));

        self::assertSame(
            ['total' => true, 'tax' => true, 'line_status' => true, 'archived_lines' => true],
            $columns->forTable($primary, 'invoice'),
        );
        self::assertSame(['invoice_total' => true], $columns->forTable($primary, 'invoice_line'));
    }

    public function testIndexesTriggerTargetsAndKeepsWritesByTrigger(): void
    {
        $columns = new CustomTriggerWriteColumns([
            self::customFile(
                'invoice_totals',
                new CustomTriggerHeader(['invoice' => ['total']], ['invoice', 'invoice_audit'], ['invoice', 'invoice_draft']),
                timing: 'BEFORE',
                event: 'UPDATE',
            ),
            self::customFile('invoice_tax', new CustomTriggerHeader(['invoice' => ['tax']], [], []), event: 'UPDATE'),
            self::customFile('invoice_state', new CustomTriggerHeader(['invoice' => ['state']], [], [])),
            self::customFile(
                'retired_totals',
                new CustomTriggerHeader(['invoice' => ['retired']], [], []),
                tombstone: true,
                event: 'UPDATE',
            ),
        ]);
        $primary = Database::getDatabase(DatabaseNames::PRIMARY);
        Database::configure(index: 2, database: 'secondary_fixture');
        Database::registerDatabase('secondary', schemaIndex: 2, connectionIndex: DatabaseConnectionDefaults::PRIMARY_INDEX);
        $secondary = Database::getDatabase('secondary');

        self::assertSame([
            'invoice' => ['invoice_totals', 'invoice_tax'],
            'invoice_audit' => ['invoice_totals'],
            'invoice_draft' => ['invoice_totals'],
        ], $columns->touchedBy($primary, 'invoice_line', 'UPDATE'));
        self::assertSame(['invoice' => ['invoice_state']], $columns->touchedBy($primary, 'invoice_line', 'INSERT'));
        self::assertSame([], $columns->touchedBy($primary, 'invoice_line', 'DELETE'));
        self::assertSame([], $columns->touchedBy($primary, 'invoice', 'UPDATE'));
        self::assertSame([], $columns->touchedBy($secondary, 'invoice_line', 'UPDATE'));
        self::assertSame(['total'], $columns->writesByTrigger($primary, 'invoice_totals', 'invoice'));
        self::assertSame(['tax'], $columns->writesByTrigger($primary, 'invoice_tax', 'invoice'));
        self::assertSame([], $columns->writesByTrigger($primary, 'invoice_totals', 'invoice_audit'));
        self::assertSame([], $columns->writesByTrigger($primary, 'retired_totals', 'invoice'));
        self::assertSame([], $columns->writesByTrigger($secondary, 'invoice_totals', 'invoice'));
    }

    public function testSnapshotsCaptureTheirOwnFileSetAndPrimarySchema(): void
    {
        $firstFile = self::customFile('invoice_total', new CustomTriggerHeader(['invoice' => ['total']], [], []));
        $secondFile = self::customFile('invoice_tax', new CustomTriggerHeader(['invoice' => ['tax']], [], []));
        $primary = Database::getDatabase(DatabaseNames::PRIMARY);
        $first = new CustomTriggerWriteColumns([$firstFile]);
        $second = new CustomTriggerWriteColumns([$secondFile]);
        self::assertSame(['total' => true], $first->forTable($primary, 'invoice'));
        self::assertSame(['tax' => true], $second->forTable($primary, 'invoice'));

        Database::configure(database: 'replacement_primary');
        $replacement = new CustomTriggerWriteColumns([$firstFile, $secondFile]);
        self::assertSame([], $first->forTable($primary, 'invoice'));
        self::assertSame([], $second->forTable($primary, 'invoice'));
        self::assertSame(['total' => true, 'tax' => true], $replacement->forTable($primary, 'invoice'));
    }

    public function testAnEquivalentPathKeepsTheSnapshotButAPathRoundTripDiscardsIt(): void
    {
        $primary = Database::getDatabase(DatabaseNames::PRIMARY);
        JournalTriggerFiles::setPath('/project/Triggers');
        CustomTriggerWriteColumnSource::publish([]);
        $snapshot = CustomTriggerWriteColumnSource::forWrite($primary);
        self::assertInstanceOf(CustomTriggerWriteColumns::class, $snapshot);

        JournalTriggerFiles::setPath('/project/Triggers/');
        self::assertSame($snapshot, CustomTriggerWriteColumnSource::forWrite($primary));

        JournalTriggerFiles::setPath('/other/Triggers');
        JournalTriggerFiles::setPath('/project/Triggers');
        $this->expectException(WriteNotAllowedException::class);
        CustomTriggerWriteColumnSource::forWrite($primary);
    }

    public function testReturningToTheSamePhysicalPrimaryRequiresNewConfirmation(): void
    {
        $primary = Database::getDatabase(DatabaseNames::PRIMARY);
        $identity = $primary->getIdentity();
        JournalTriggerFiles::setPath('/project/Triggers');
        CustomTriggerWriteColumnSource::publish([]);
        self::assertInstanceOf(CustomTriggerWriteColumns::class, CustomTriggerWriteColumnSource::forWrite($primary));

        Database::configure(database: 'replacement_primary');
        Database::configure(database: 'fixture_primary');
        self::assertSame($identity, $primary->getIdentity());

        $this->expectException(WriteNotAllowedException::class);
        CustomTriggerWriteColumnSource::forWrite($primary);
    }

    public function testAnIndependentPhysicalSchemaDoesNotPrepareThePrimarySource(): void
    {
        Database::configure(index: 2, database: 'secondary_fixture');
        Database::registerDatabase('secondary', schemaIndex: 2, connectionIndex: DatabaseConnectionDefaults::PRIMARY_INDEX);
        $secondary = Database::getDatabase('secondary');
        JournalTriggerFiles::setPath('/project/Triggers');
        CustomTriggerWriteColumnSource::allowOfflinePreparation();

        CustomTriggerWriteColumnSource::prepareOfflineForWrite($secondary);
        self::assertNull(CustomTriggerWriteColumnSource::forWrite($secondary));

        $this->expectException(WriteNotAllowedException::class);
        CustomTriggerWriteColumnSource::forWrite(Database::getDatabase(DatabaseNames::PRIMARY));
    }

    private static function customFile(
        string $name,
        CustomTriggerHeader $header,
        bool $tombstone = false,
        string $table = 'invoice_line',
        string $timing = 'AFTER',
        string $event = 'INSERT',
    ): CustomTriggerFile {
        return new CustomTriggerFile(
            $name,
            0,
            $tombstone,
            'fixture statement',
            $tombstone ? null : $table,
            $tombstone ? null : $timing,
            $tombstone ? null : $event,
            $header,
        );
    }
}
