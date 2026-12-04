<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Backup\Anonymization\AnonymizationSqlBuilder;
use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Backup\Anonymization\CatalogRestoreAnonymizer;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Backup\BackupConstants;
use Hilos\Backup\Exception\AnonymizationConfigException;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Entity\Item\ChangeLogChange;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Database\Entity\Item\ChangeLogReceipt;
use Hilos\Database\Entity\Item\ChangeLogValue;
use PHPUnit\Framework\TestCase;

final class JournalArchiveAnonymizationTest extends TestCase
{
    private const string MONTH = '2025-03';
    private const int CREATED_AT = 1740787200000;

    public function testRewritesJournalValuesAndPreservesRowLayoutAndReferences(): void
    {
        $transform = self::anonymizer(self::journalRegistry())->journalArchiveRowTransformer();
        $month = ChangeLogMonth::fromString(self::MONTH);

        $receipt = [
            ChangeLogReceipt::id => '9223372036854775808',
            ChangeLogReceipt::created_at => self::CREATED_AT,
            ChangeLogReceipt::actor_user_id => 42,
            ChangeLogReceipt::subject_user_id => 43,
            ChangeLogReceipt::session_id => 97,
            ChangeLogReceipt::channel => 'web',
            ChangeLogReceipt::action => 'update-profile',
            ChangeLogReceipt::agent => 'Profile agent',
            ChangeLogReceipt::source => 'session #97',
            ChangeLogReceipt::open_handovers => 0,
        ];
        $entry = [
            ChangeLogEntry::id => 51,
            ChangeLogEntry::created_at => self::CREATED_AT,
            ChangeLogEntry::receipt_id => $receipt[ChangeLogReceipt::id],
            ChangeLogEntry::table_id => 3,
            ChangeLogEntry::record_key => '42',
            ChangeLogEntry::record_key_hash => hash('sha256', '42', true),
            ChangeLogEntry::mutation_type => 'update',
        ];
        $change = [
            ChangeLogChange::id => 312,
            ChangeLogChange::created_at => self::CREATED_AT,
            ChangeLogChange::log_id => $entry[ChangeLogEntry::id],
            ChangeLogChange::field_id => 18,
            ChangeLogChange::kind => 'inline',
            ChangeLogChange::old_present => 1,
            ChangeLogChange::new_present => 1,
            ChangeLogChange::old_value => null,
            ChangeLogChange::new_value => '0',
        ];
        $longChange = array_replace($change, [
            ChangeLogChange::id => 313,
            ChangeLogChange::field_id => 19,
            ChangeLogChange::kind => 'long',
            ChangeLogChange::new_value => null,
        ]);
        $value = [
            ChangeLogValue::id => 43,
            ChangeLogValue::created_at => self::CREATED_AT,
            ChangeLogValue::change_id => $longChange[ChangeLogChange::id],
            ChangeLogValue::old_value => str_repeat('Previous profile text. ', 200),
            ChangeLogValue::new_value => null,
        ];

        $this->assertSame(
            array_replace($receipt, [
                ChangeLogReceipt::actor_user_id => null,
                ChangeLogReceipt::subject_user_id => null,
                ChangeLogReceipt::session_id => null,
                ChangeLogReceipt::agent => BackupConstants::ANONYMIZATION_MASK,
                ChangeLogReceipt::source => BackupConstants::ANONYMIZATION_MASK,
            ]),
            $transform($month, ChangeLogReceipt::_table, $receipt),
        );
        $this->assertSame(
            array_replace($entry, [
                ChangeLogEntry::record_key => BackupConstants::ANONYMIZATION_MASK,
                ChangeLogEntry::record_key_hash => null,
            ]),
            $transform($month, ChangeLogEntry::_table, $entry),
        );
        $processedChange = array_replace($change, [ChangeLogChange::new_value => BackupConstants::ANONYMIZATION_MASK]);
        $this->assertSame($processedChange, $transform($month, ChangeLogChange::_table, $change));

        $triggerName = [ChangeLogChange::custom_trigger_name => 'profile_updated'];
        $this->assertSame($processedChange + $triggerName, $transform($month, ChangeLogChange::_table, $change + $triggerName));
        $this->assertSame($longChange, $transform($month, ChangeLogChange::_table, $longChange));
        $this->assertSame(
            array_replace($value, [ChangeLogValue::old_value => BackupConstants::ANONYMIZATION_MASK]),
            $transform($month, ChangeLogValue::_table, $value),
        );
    }

    public function testAnArchiveColumnWithoutAVerdictIsRefusedWithoutItsValue(): void
    {
        $transform = self::anonymizer(self::journalRegistry())->journalArchiveRowTransformer();

        $this->expectException(AnonymizationConfigException::class);
        $this->expectExceptionMessageMatches('/\AJournal archive month 2025-03: hilos_change_log_receipt\.origin_note has no PII verdict\z/');

        $transform(ChangeLogMonth::fromString(self::MONTH), ChangeLogReceipt::_table, [
            ChangeLogReceipt::id => 21,
            'origin_note' => 'Imported from the support queue',
        ]);
    }

    public function testAStrategyOnlySupportedBySqlIsRefusedWithoutTheColumnValue(): void
    {
        $registry = PiiRegistry::fromDeclarations([ChangeLogDatabase::CONNECTION_INDEX => [
            ChangeLogReceipt::_table => [ChangeLogReceipt::agent => AnonymizationStrategy::HASH],
        ]]);
        $transform = self::anonymizer($registry)->journalArchiveRowTransformer();

        $this->expectException(AnonymizationConfigException::class);
        $this->expectExceptionMessageMatches('/\AJournal archive month 2025-03: hilos_change_log_receipt\.agent has no file equivalent for hash\z/');

        $transform(ChangeLogMonth::fromString(self::MONTH), ChangeLogReceipt::_table, [
            ChangeLogReceipt::agent => 'Profile agent',
        ]);
    }

    /**
     * @return PiiRegistry Registry over the journal Entities' verdicts
     */
    private static function journalRegistry(): PiiRegistry
    {
        return new PiiRegistry(
            [ChangeLogDatabase::CONNECTION_INDEX => [
                ChangeLogReceipt::_table => ChangeLogReceipt::_pii,
                ChangeLogEntry::_table => ChangeLogEntry::_pii,
                ChangeLogChange::_table => ChangeLogChange::_pii,
                ChangeLogValue::_table => ChangeLogValue::_pii,
            ]],
            [ChangeLogDatabase::CONNECTION_INDEX => [
                ChangeLogReceipt::_table => ChangeLogReceipt::_piiNotPersonal,
                ChangeLogEntry::_table => ChangeLogEntry::_piiNotPersonal,
                ChangeLogChange::_table => ChangeLogChange::_piiNotPersonal,
                ChangeLogValue::_table => ChangeLogValue::_piiNotPersonal,
            ]],
        );
    }

    /**
     * @param PiiRegistry $registry Verdicts to use
     * @return CatalogRestoreAnonymizer Anonymizer with a fixed test salt
     */
    private static function anonymizer(PiiRegistry $registry): CatalogRestoreAnonymizer
    {
        return new CatalogRestoreAnonymizer($registry, new AnonymizationSqlBuilder('deadbeef'));
    }
}
