<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Hilos;
use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\ContactType;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Validation\ContactsIntroLineRule;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\ChangeLog\Section\ChangeLogHistoryFilter;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Entity\Item\Contact as EntityContact;
use Hilos\Database\Entity\Item\ContactBlock as EntityContactBlock;
use Hilos\Database\Migration;
use Hilos\Database\Settings\Exception\SettingValueRefusedException;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\View\Collection\ContactBlocks;
use Hilos\Database\View\Collection\Contacts;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerCatalog;

/**
 * Integration tests for HilosFeature::CONTACTS activation in demo/chat:
 * mounted empty collections, intro-line setting rule, library CRUD, and Change Log journaling.
 */
final class ContactsActivationIntegrationTest extends IntegrationTestCase
{
    /** Journal tables in the order their rows are removed, children before parents. */
    private const array JOURNAL_CLEANUP_ORDER = [
        'hilos_change_log_value', 'hilos_change_log_change', 'hilos_change_log',
        'hilos_change_log_receipt', 'hilos_change_log_field', 'hilos_change_log_table',
    ];

    /** @var ?ContactsLibraryAgent Contacts library started for a case */
    private ?ContactsLibraryAgent $contactsLibrary = null;

    /** @var ?SettingsLibraryAgent Settings library started for a case */
    private ?SettingsLibraryAgent $settingsLibrary = null;

    /** @var ?TriggerFixtureState Saved trigger state when journal triggers are installed */
    private ?TriggerFixtureState $triggerFixture = null;

    /** @var list<array<string, mixed>> Triggers present before a journaled case */
    private array $originalTriggers = [];

    /** @var array<string, int> Highest journal row ids before a journaled case */
    private array $journalBaseline = [];

    /** @var bool Whether this case installed live journal triggers */
    private bool $triggersInstalled = false;

    /** @var list<int> Contact ids created by the case, removed on teardown if still present */
    private array $createdContactIds = [];

    /** @var list<int> Block ids created by the case, removed on teardown if still present */
    private array $createdBlockIds = [];

    /** @var bool Whether the case persisted an intro-line setting row */
    private bool $wroteIntroLineSetting = false;

    protected function tearDown(): void
    {
        FixtureCleanup::run(
            function (): void {
                $removeRows = function (): void {
                    FixtureCleanup::run(
                        function (): void {
                            if ($this->contactsLibrary === null) {
                                return;
                            }
                            $this->underAgent($this->contactsLibrary, function (): void {
                                foreach ($this->createdContactIds as $contactId) {
                                    if (isset(Hilos::$db->contacts[$contactId])) {
                                        Hilos::$db->contacts[$contactId]->actions->delete();
                                    }
                                }
                                foreach ($this->createdBlockIds as $blockId) {
                                    if (isset(Hilos::$db->contactBlocks[$blockId])) {
                                        Hilos::$db->contactBlocks[$blockId]->actions->delete();
                                    }
                                }
                            });
                        },
                        function (): void {
                            if (!$this->wroteIntroLineSetting || $this->settingsLibrary === null) {
                                return;
                            }
                            $this->underAgent($this->settingsLibrary, static function (): void {
                                if (isset(Hilos::$db->settings[ContactsSettingsCatalog::INTRO_LINE_KEY])) {
                                    Hilos::$db->settings[ContactsSettingsCatalog::INTRO_LINE_KEY]->actions->delete();
                                }
                            });
                        },
                    );
                };

                if ($this->triggersInstalled) {
                    TriggerFixtureState::cleanUpJournal(
                        $this->journalBaseline,
                        static fn () => TriggerCatalog::replace([]),
                        $removeRows,
                    );
                } else {
                    $removeRows();
                }
            },
            fn () => $this->triggerFixture?->restoreAfter(
                $this->triggersInstalled ? fn () => TriggerCatalog::replace($this->originalTriggers) : null,
            ),
            function (): void {
                if ($this->contactsLibrary !== null) {
                    $this->stopFixtureAgent($this->contactsLibrary);
                }
            },
            function (): void {
                if ($this->settingsLibrary !== null) {
                    $this->stopFixtureAgent($this->settingsLibrary);
                }
            },
            fn () => parent::tearDown(),
        );
    }

    public function testFeatureMountsEmptyContactsCollectionsWithoutSeeds(): void
    {
        self::assertTrue(Hilos::hasFeature(HilosFeature::CONTACTS));
        self::assertInstanceOf(ContactBlocks::class, Hilos::$db->contactBlocks);
        self::assertInstanceOf(Contacts::class, Hilos::$db->contacts);
        self::assertSame([], iterator_to_array(Hilos::$db->contactBlocks->ordered(), false));
        self::assertSame([], iterator_to_array(Hilos::$db->contacts->ordered(), false));

        Database::sql('SELECT COUNT(*) AS `cnt` FROM `' . EntityContactBlock::_table . '`');
        self::assertSame(0, (int)Database::field('cnt'));
        Database::sql('SELECT COUNT(*) AS `cnt` FROM `' . EntityContact::_table . '`');
        self::assertSame(0, (int)Database::field('cnt'));
    }

    public function testIntroLineSettingReadsDefaultAcceptsValidWriteAndRefusesInvalidValues(): void
    {
        self::assertSame(
            ContactsSettingsCatalog::DEFAULT_INTRO_LINE,
            Hilos::$setting[ContactsSettingsCatalog::INTRO_LINE_KEY]->string(),
        );
        self::assertSame(
            ContactsIntroLineRule::class,
            Hilos::$setting->ruleFor(ContactsSettingsCatalog::INTRO_LINE_KEY),
        );

        $settingsLibrary = $this->startSettingsLibrary();
        $this->underAgent($settingsLibrary, function (): void {
            $setting = Hilos::$db->settings->actions->add(
                ContactsSettingsCatalog::INTRO_LINE_KEY,
                'Reach our team anytime.',
                Hilos::$setting->catalog(),
            );
            $this->wroteIntroLineSetting = true;
            self::assertSame('Reach our team anytime.', Hilos::$setting[ContactsSettingsCatalog::INTRO_LINE_KEY]->string());

            $setting->actions->updateValue('Support hours: 09:00-18:00 UTC.');
            self::assertSame(
                'Support hours: 09:00-18:00 UTC.',
                Hilos::$setting[ContactsSettingsCatalog::INTRO_LINE_KEY]->string(),
            );

            try {
                $setting->actions->updateValue("Line one\nLine two");
                self::fail('A multi-line intro line must be refused by ContactsIntroLineRule.');
            } catch (SettingValueRefusedException $exception) {
                self::assertStringContainsString('single line', $exception->getMessage());
            }

            try {
                $setting->actions->updateValue(str_repeat('a', ContactsSettingsCatalog::MAX_INTRO_LINE_CHARS + 1));
                self::fail('An over-length intro line must be refused by ContactsIntroLineRule.');
            } catch (SettingValueRefusedException $exception) {
                self::assertStringContainsString((string)ContactsSettingsCatalog::MAX_INTRO_LINE_CHARS, $exception->getMessage());
            }

            self::assertSame(
                'Support hours: 09:00-18:00 UTC.',
                Hilos::$setting[ContactsSettingsCatalog::INTRO_LINE_KEY]->string(),
            );
        });
    }

    public function testContactsCrudUnderLibraryAgentJournalsEveryValueColumnForBothTables(): void
    {
        $library = $this->startContactsLibrary();
        $this->installJournalTriggers();

        $blockId = null;
        $contactId = null;
        $receiptId = $this->underAgent($library, function () use ($library, &$blockId, &$contactId): ?int {
            return JournalReceiptScope::run(
                JournalReceiptData::web(2488, null, 2488, 'contacts.crud', $library->getId()),
                function () use (&$blockId, &$contactId): ?int {
                    $block = Hilos::$db->contactBlocks->actions->create('Support', 'Direct lines');
                    $blockId = (int)$block->id;
                    $this->createdBlockIds[] = $blockId;
                    $block->actions->update('Help Desk', 'Support team');

                    $contact = Hilos::$db->contacts->actions->create(
                        $blockId,
                        ContactType::EMAIL,
                        'help@example.com',
                        'Main email',
                    );
                    $contactId = (int)$contact->id;
                    $this->createdContactIds[] = $contactId;
                    $contact->actions->update($blockId, ContactType::TELEGRAM, '@help_desk', 'Telegram chat');

                    $contact->actions->delete();
                    $block->actions->delete();

                    return JournalReceiptScope::currentId();
                },
            );
        });

        self::assertNotNull($receiptId);
        self::assertNotNull($blockId);
        self::assertNotNull($contactId);

        $blockHistory = Hilos::$db->changeLogEntries->historyWindow(
            EntityContactBlock::_table,
            new ChangeLogHistoryFilter(recordKey: [$blockId]),
            false,
            null,
            TableAnchorDirection::After,
            10,
        );
        self::assertCount(3, $blockHistory);
        self::assertSame(
            ['create', 'update', 'delete'],
            array_map(static fn ($row): string => $row->entry->mutation, $blockHistory->toArray()),
        );
        foreach ($blockHistory as $row) {
            self::assertSame($receiptId, $row->entry->receiptId);
            self::assertSame($library->getId(), $row->receipt?->agent);
            self::assertSame('contacts.crud', $row->receipt?->action);
            self::assertSame([$blockId], $row->entry->recordKey);
        }
        self::assertSame([], $blockHistory->get(0)->entry->changes);

        $blockUpdate = Hilos::$db->changeLogEntries->sectionEntry($blockHistory->get(1)->entry->id);
        self::assertNotNull($blockUpdate);
        $blockUpdateFields = [];
        foreach ($blockUpdate->changes as $change) {
            $blockUpdateFields[$change->field] = $change;
            self::assertNotSame('fact', $change->kind);
            self::assertTrue($change->oldPresent);
            self::assertTrue($change->newPresent);
        }
        self::assertSame([EntityContactBlock::title, EntityContactBlock::description], array_keys($blockUpdateFields));
        self::assertSame('Support', $blockUpdateFields[EntityContactBlock::title]->oldValue);
        self::assertSame('Help Desk', $blockUpdateFields[EntityContactBlock::title]->newValue);
        self::assertSame('Direct lines', $blockUpdateFields[EntityContactBlock::description]->oldValue);
        self::assertSame('Support team', $blockUpdateFields[EntityContactBlock::description]->newValue);

        $blockDelete = Hilos::$db->changeLogEntries->sectionEntry($blockHistory->get(2)->entry->id);
        self::assertNotNull($blockDelete);
        $blockSnapshot = [];
        foreach ($blockDelete->changes as $change) {
            $blockSnapshot[$change->field] = $change;
            self::assertNotSame('fact', $change->kind);
            self::assertTrue($change->oldPresent);
            self::assertFalse($change->newPresent);
            self::assertNull($change->newValue);
        }
        self::assertSame(
            array_values(array_diff(EntityContactBlock::_columns, [EntityContactBlock::id])),
            array_keys($blockSnapshot),
        );
        self::assertSame('Help Desk', $blockSnapshot[EntityContactBlock::title]->oldValue);
        self::assertSame('Support team', $blockSnapshot[EntityContactBlock::description]->oldValue);
        self::assertSame('1', $blockSnapshot[EntityContactBlock::position]->oldValue);

        $contactHistory = Hilos::$db->changeLogEntries->historyWindow(
            EntityContact::_table,
            new ChangeLogHistoryFilter(recordKey: [$contactId]),
            false,
            null,
            TableAnchorDirection::After,
            10,
        );
        self::assertCount(3, $contactHistory);
        self::assertSame(
            ['create', 'update', 'delete'],
            array_map(static fn ($row): string => $row->entry->mutation, $contactHistory->toArray()),
        );
        foreach ($contactHistory as $row) {
            self::assertSame($receiptId, $row->entry->receiptId);
            self::assertSame($library->getId(), $row->receipt?->agent);
            self::assertSame('contacts.crud', $row->receipt?->action);
            self::assertSame([$contactId], $row->entry->recordKey);
        }
        self::assertSame([], $contactHistory->get(0)->entry->changes);

        $contactUpdate = Hilos::$db->changeLogEntries->sectionEntry($contactHistory->get(1)->entry->id);
        self::assertNotNull($contactUpdate);
        $contactUpdateFields = [];
        foreach ($contactUpdate->changes as $change) {
            $contactUpdateFields[$change->field] = $change;
            self::assertNotSame('fact', $change->kind);
            self::assertTrue($change->oldPresent);
            self::assertTrue($change->newPresent);
        }
        self::assertSame(
            [EntityContact::type, EntityContact::label, EntityContact::value],
            array_keys($contactUpdateFields),
        );
        self::assertSame(ContactType::EMAIL->value, $contactUpdateFields[EntityContact::type]->oldValue);
        self::assertSame(ContactType::TELEGRAM->value, $contactUpdateFields[EntityContact::type]->newValue);
        self::assertSame('Main email', $contactUpdateFields[EntityContact::label]->oldValue);
        self::assertSame('Telegram chat', $contactUpdateFields[EntityContact::label]->newValue);
        self::assertSame('help@example.com', $contactUpdateFields[EntityContact::value]->oldValue);
        self::assertSame('@help_desk', $contactUpdateFields[EntityContact::value]->newValue);

        $contactDelete = Hilos::$db->changeLogEntries->sectionEntry($contactHistory->get(2)->entry->id);
        self::assertNotNull($contactDelete);
        $contactSnapshot = [];
        foreach ($contactDelete->changes as $change) {
            $contactSnapshot[$change->field] = $change;
            self::assertNotSame('fact', $change->kind);
            self::assertTrue($change->oldPresent);
            self::assertFalse($change->newPresent);
            self::assertNull($change->newValue);
        }
        self::assertSame(
            array_values(array_diff(EntityContact::_columns, [EntityContact::id])),
            array_keys($contactSnapshot),
        );
        self::assertSame((string)$blockId, $contactSnapshot[EntityContact::block_id]->oldValue);
        self::assertSame(ContactType::TELEGRAM->value, $contactSnapshot[EntityContact::type]->oldValue);
        self::assertSame('Telegram chat', $contactSnapshot[EntityContact::label]->oldValue);
        self::assertSame('@help_desk', $contactSnapshot[EntityContact::value]->oldValue);
        self::assertSame('1', $contactSnapshot[EntityContact::position]->oldValue);
        self::assertSame('1', $contactSnapshot[EntityContact::visible]->oldValue);
    }

    public function testDeletingBlockWithContactsJournalsEveryContactAndBlockUnderOneReceipt(): void
    {
        $library = $this->startContactsLibrary();
        $this->installJournalTriggers();

        $block = null;
        $firstId = null;
        $secondId = null;
        $this->underAgent($library, function () use ($library, &$block, &$firstId, &$secondId): void {
            JournalReceiptScope::run(
                JournalReceiptData::web(2488, null, 2488, 'contacts.setup', $library->getId()),
                function () use (&$block, &$firstId, &$secondId): void {
                    $block = Hilos::$db->contactBlocks->actions->create('Community', 'Public channels');
                    $this->createdBlockIds[] = (int)$block->id;

                    $first = Hilos::$db->contacts->actions->create(
                        (int)$block->id,
                        ContactType::EMAIL,
                        'community@example.com',
                        'Email',
                    );
                    $firstId = (int)$first->id;
                    $this->createdContactIds[] = $firstId;

                    $second = Hilos::$db->contacts->actions->create(
                        (int)$block->id,
                        ContactType::GITHUB,
                        'hilos/chat',
                        'GitHub',
                    );
                    $secondId = (int)$second->id;
                    $this->createdContactIds[] = $secondId;
                },
            );
        });

        self::assertNotNull($block);
        self::assertNotNull($firstId);
        self::assertNotNull($secondId);
        $blockId = (int)$block->id;

        $deleteReceiptId = $this->underAgent($library, static function () use ($library, $block): ?int {
            return JournalReceiptScope::run(
                JournalReceiptData::web(2488, null, 2488, 'contacts.block.delete', $library->getId()),
                static function () use ($block): ?int {
                    $block->actions->delete();

                    return JournalReceiptScope::currentId();
                },
            );
        });

        self::assertNotNull($deleteReceiptId);
        self::assertArrayNotHasKey($blockId, Hilos::$db->contactBlocks);
        self::assertArrayNotHasKey($firstId, Hilos::$db->contacts);
        self::assertArrayNotHasKey($secondId, Hilos::$db->contacts);

        foreach ([$firstId, $secondId] as $contactId) {
            $history = Hilos::$db->changeLogEntries->historyWindow(
                EntityContact::_table,
                new ChangeLogHistoryFilter(recordKey: [$contactId]),
                false,
                null,
                TableAnchorDirection::After,
                10,
            );
            self::assertCount(2, $history);
            $deleteRow = $history->get(1);
            self::assertSame('delete', $deleteRow->entry->mutation);
            self::assertSame($deleteReceiptId, $deleteRow->entry->receiptId);
            self::assertSame('contacts.block.delete', $deleteRow->receipt?->action);
            self::assertSame($library->getId(), $deleteRow->receipt?->agent);
        }

        $blockHistory = Hilos::$db->changeLogEntries->historyWindow(
            EntityContactBlock::_table,
            new ChangeLogHistoryFilter(recordKey: [$blockId]),
            false,
            null,
            TableAnchorDirection::After,
            10,
        );
        self::assertCount(2, $blockHistory);
        $blockDeleteRow = $blockHistory->get(1);
        self::assertSame('delete', $blockDeleteRow->entry->mutation);
        self::assertSame($deleteReceiptId, $blockDeleteRow->entry->receiptId);
        self::assertSame('contacts.block.delete', $blockDeleteRow->receipt?->action);
        self::assertSame($library->getId(), $blockDeleteRow->receipt?->agent);

        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql(
            "SELECT t.`name` AS `table_name`, l.`record_key`, l.`mutation_type` "
            . "FROM {$journal}.`hilos_change_log` l "
            . "JOIN {$journal}.`hilos_change_log_table` t ON t.`id` = l.`table_id` "
            . "WHERE l.`receipt_id` = ? ORDER BY l.`id`",
            [$deleteReceiptId],
        );
        $receiptEntries = Database::rows();
        self::assertSame([
            [
                'table_name' => EntityContact::_table,
                'record_key' => json_encode([$firstId], JSON_THROW_ON_ERROR),
                'mutation_type' => 'delete',
            ],
            [
                'table_name' => EntityContact::_table,
                'record_key' => json_encode([$secondId], JSON_THROW_ON_ERROR),
                'mutation_type' => 'delete',
            ],
            [
                'table_name' => EntityContactBlock::_table,
                'record_key' => json_encode([$blockId], JSON_THROW_ON_ERROR),
                'mutation_type' => 'delete',
            ],
        ], $receiptEntries);
    }

    /** @return ContactsLibraryAgent Started contacts library owning both tables */
    private function startContactsLibrary(): ContactsLibraryAgent
    {
        if ($this->contactsLibrary === null) {
            $this->contactsLibrary = new ContactsLibraryAgent();
            $this->startAgent($this->contactsLibrary);
        }

        return $this->contactsLibrary;
    }

    /** @return SettingsLibraryAgent Started settings library owning hilos_setting */
    private function startSettingsLibrary(): SettingsLibraryAgent
    {
        if ($this->settingsLibrary === null) {
            $this->settingsLibrary = new SettingsLibraryAgent();
            $this->startAgent($this->settingsLibrary);
        }

        return $this->settingsLibrary;
    }

    /** Snapshots triggers and journal high-water marks, then installs live journal triggers. */
    private function installJournalTriggers(): void
    {
        $this->triggerFixture = new TriggerFixtureState();
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Migration::setMigrationListPath(dirname(__DIR__, 2) . '/backend/Database/Migration');
        Migration::setMigrationName('Schema');
        JournalTriggerFiles::setPath(dirname(__DIR__, 2) . '/backend/Database/Migration/Triggers');
        $this->originalTriggers = TriggerCatalog::read();
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (self::JOURNAL_CLEANUP_ORDER as $table) {
            Database::sql("SELECT COALESCE(MAX(`id`), 0) AS `id` FROM {$journal}.`{$table}`");
            $this->journalBaseline[$table] = (int)Database::field('id');
        }
        $this->triggersInstalled = true;
        JournalTriggerInstaller::apply();
    }
}
