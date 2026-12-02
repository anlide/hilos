<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database\ChangeLog;

use Hilos\Database\ChangeLog\CustomTriggerFile;
use Hilos\Database\ChangeLog\CustomTriggerHeader;
use Hilos\Database\ChangeLog\CustomTriggerJournal;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Schema\JournalColumnMode;
use Hilos\Database\Schema\JournalColumnPlacement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CustomTriggerJournalTest extends TestCase
{
    /** The trigger can hang on a live table outside the journal. */
    public function testPlacesWrittenColumnsAndPreservesTheRest(): void
    {
        $file = $this->trigger('item_summary', new CustomTriggerHeader(
            ['item' => ['title', 'email', 'thumbnail']],
            ['item_history'],
            ['item_history'],
        ));
        $placements = [
            'item' => [
                'title' => new JournalColumnPlacement(JournalColumnMode::VALUE),
                'email' => new JournalColumnPlacement(JournalColumnMode::PERSONAL),
                'thumbnail' => new JournalColumnPlacement(JournalColumnMode::BINARY),
                'id' => new JournalColumnPlacement(JournalColumnMode::RECORD_KEY),
            ],
            'item_history' => ['title' => new JournalColumnPlacement(JournalColumnMode::VALUE)],
        ];

        $placed = CustomTriggerJournal::place(
            [$file],
            $placements,
            ['source_rows' => true, 'item' => true, 'item_history' => true],
            ['item' => JournalPlacementItem::class],
        );

        $this->assertSame(JournalColumnMode::TRIG, $placed['item']['title']->mode);
        $this->assertSame(JournalColumnMode::VALUE, $placed['item']['title']->storedAs);
        $this->assertSame(JournalColumnMode::TRIG, $placed['item']['email']->mode);
        $this->assertSame(JournalColumnMode::PERSONAL, $placed['item']['email']->storedAs);
        $this->assertSame(JournalColumnMode::TRIG, $placed['item']['thumbnail']->mode);
        $this->assertSame(JournalColumnMode::BINARY, $placed['item']['thumbnail']->storedAs);
        $this->assertSame($placements['item']['id'], $placed['item']['id']);
        $this->assertSame($placements['item_history'], $placed['item_history']);
    }

    /** Two files declaring the same column retain its original storage mode. */
    public function testMultipleFilesCanWriteTheSameColumn(): void
    {
        $header = new CustomTriggerHeader(['item' => ['title']], [], []);
        $files = [$this->trigger('item_title_on_insert', $header), $this->trigger('item_title_on_update', $header, event: 'UPDATE')];

        $placed = CustomTriggerJournal::place(
            $files,
            ['item' => ['title' => new JournalColumnPlacement(JournalColumnMode::VALUE)]],
            ['item' => true],
            ['item' => JournalPlacementItem::class],
        );

        $this->assertSame(JournalColumnMode::TRIG, $placed['item']['title']->mode);
        $this->assertSame(JournalColumnMode::VALUE, $placed['item']['title']->storedAs);
    }

    /** A tombstone and a live file with an empty header leave placements alone. */
    public function testIgnoresTombstoneAndEmptyHeader(): void
    {
        $tombstone = new CustomTriggerFile(
            'old_item_title',
            1,
            true,
            'DROP TRIGGER IF EXISTS old_item_title;',
            null,
            null,
            null,
            new CustomTriggerHeader(['item' => ['title']], [], []),
        );
        $empty = $this->trigger('source_stamp', new CustomTriggerHeader([], [], []));
        $placements = ['item' => ['title' => new JournalColumnPlacement(JournalColumnMode::VALUE)]];

        $this->assertSame($placements, CustomTriggerJournal::place(
            [$tombstone, $empty],
            $placements,
            ['item' => true],
            ['item' => JournalPlacementItem::class],
        ));
    }

    /** Every verb checks both primary-schema membership and journal coverage. */
    public function testRefusesMissingAndUnjournaledTables(): void
    {
        $file = $this->trigger('item_history', new CustomTriggerHeader(
            ['missing_item' => ['title'], 'legacy_item' => ['title']],
            ['missing_history', 'legacy_history'],
            ['missing_queue', 'legacy_queue'],
        ));

        $this->expectRefusal(
            'item_history.sql: writes missing_item, which is not a table of the primary schema; '
            . 'item_history.sql: writes legacy_item, which is not under the change log; '
            . 'a table a custom trigger writes needs an Entity with _journaled; '
            . 'item_history.sql: inserts into missing_history, which is not a table of the primary schema; '
            . 'item_history.sql: inserts into legacy_history, which is not under the change log; '
            . 'a table a custom trigger writes needs an Entity with _journaled; '
            . 'item_history.sql: deletes from missing_queue, which is not a table of the primary schema; '
            . 'item_history.sql: deletes from legacy_queue, which is not under the change log; '
            . 'a table a custom trigger writes needs an Entity with _journaled',
        );

        CustomTriggerJournal::place([$file], [], ['legacy_item' => true, 'legacy_history' => true, 'legacy_queue' => true], []);
    }

    /**
     * @param string $column Declared target column
     * @param string $problem Expected reason for refusing this write
     */
    #[DataProvider('invalidColumns')]
    public function testRefusesInvalidColumns(string $column, string $problem): void
    {
        $file = $this->trigger('item_summary', new CustomTriggerHeader(['item' => [$column]], [], []));
        $placements = ['item' => [
            'title' => new JournalColumnPlacement(JournalColumnMode::VALUE),
            'hits' => new JournalColumnPlacement(JournalColumnMode::NOISE, 'Cached count'),
            'token' => new JournalColumnPlacement(JournalColumnMode::SECRET),
            'id' => new JournalColumnPlacement(JournalColumnMode::RECORD_KEY),
            'folder_id' => new JournalColumnPlacement(JournalColumnMode::VALUE),
            'workspace_id' => new JournalColumnPlacement(JournalColumnMode::VALUE),
        ]];

        $this->expectRefusal("item_summary.sql: writes item.{$column}, {$problem}");

        CustomTriggerJournal::place([$file], $placements, ['item' => true], ['item' => JournalPlacementItem::class]);
    }

    /** @return array<string, array{string, string}> Declared columns and expected refusal reasons */
    public static function invalidColumns(): array
    {
        return [
            'removed column' => ['summary', 'which item does not have; spell the column as the schema does'],
            'differently cased column' => ['Title', 'which item does not have; spell the column as the schema does'],
            'noise' => ['hits', 'which _journalNoise excludes from the change log; a column a custom trigger writes cannot be excluded'],
            'secret' => ['token', 'which _journalSecrets excludes from the change log; a column a custom trigger writes cannot be excluded'],
            'record key' => ['id', 'the record key of item; a custom trigger cannot write a record key'],
            'set column' => ['folder_id', 'which _setVia uses for row ownership; a custom trigger cannot write a row ownership column'],
            'short path' => ['workspace_id', 'which _setShortPath uses for row ownership; a custom trigger cannot write a row ownership column'],
        ];
    }

    /** Each file's declarations are checked before advancing to the next file. */
    public function testAccumulatesProblemsInFileAndHeaderOrder(): void
    {
        $files = [
            $this->trigger('rename_item', new CustomTriggerHeader(
                ['item' => ['title', 'description'], 'archive' => ['reason']],
                ['history', 'audit'],
                ['queue', 'pending'],
            )),
            $this->trigger('archive_item', new CustomTriggerHeader(['item' => ['summary']], [], [])),
        ];

        $this->expectRefusal(
            'rename_item.sql: writes item.title, which item does not have; spell the column as the schema does; '
            . 'rename_item.sql: writes item.description, which item does not have; spell the column as the schema does; '
            . 'rename_item.sql: writes archive, which is not a table of the primary schema; '
            . 'rename_item.sql: inserts into history, which is not a table of the primary schema; '
            . 'rename_item.sql: inserts into audit, which is not a table of the primary schema; '
            . 'rename_item.sql: deletes from queue, which is not a table of the primary schema; '
            . 'rename_item.sql: deletes from pending, which is not a table of the primary schema; '
            . 'archive_item.sql: writes item.summary, which item does not have; spell the column as the schema does',
        );

        CustomTriggerJournal::place(
            $files,
            ['item' => ['id' => new JournalColumnPlacement(JournalColumnMode::RECORD_KEY)]],
            ['item' => true],
            ['item' => JournalPlacementItem::class],
        );
    }

    /**
     * @param string $name Trigger and file stem
     * @param CustomTriggerHeader $header Declared writes
     * @param string $event Subject table event
     * @return CustomTriggerFile Active trigger fixture
     */
    private function trigger(string $name, CustomTriggerHeader $header, string $event = 'INSERT'): CustomTriggerFile
    {
        return new CustomTriggerFile(
            $name,
            1,
            false,
            "CREATE TRIGGER {$name} AFTER {$event} ON source_rows FOR EACH ROW BEGIN SET @seen = 1; END;",
            'source_rows',
            'AFTER',
            $event,
            $header,
        );
    }

    /** @param string $problems All diagnostics in reporting order */
    private function expectRefusal(string $problems): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessageMatches('/\A' . preg_quote('Custom trigger writes refused: ' . $problems, '/') . '\z/');
    }
}

final class JournalPlacementItem extends Entity
{
    public const string _setVia = 'folder_id';
    public const string _setShortPath = 'workspace_id';
}
