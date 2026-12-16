<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Tests\Integration;

use Demo\HilosWebsite\Hilos;
use Hilos\Contacts\ContactType;
use Hilos\Database\Database;
use Hilos\Database\MigrationSqlReader;
use Hilos\Fs\FsPath;

/**
 * The site's own migration brings the author's contacts into Contacts, once (HIL-2505).
 *
 * The stand database has run every migration, so the first case reads what the population left
 * there; the second plays the file again, statement by statement as the runner cuts it, over a
 * table that already holds blocks.
 */
final class ContactsPopulationIntegrationTest extends IntegrationTestCase
{
    private const string MIGRATION_FILE = '/backend/Database/Migration/Schema/006_populate_site_contacts.sql';

    /**
     * Each stored value is already in its type's own form, and the link built from it is the one
     * the site showed before.
     */
    public function testMigrationsLeaveTheAuthorAndProjectBlocksWithTheSiteLinks(): void
    {
        $blocks = [];
        foreach (Hilos::$db->contactBlocks->ordered() as $block) {
            $contacts = [];
            foreach (Hilos::$db->contacts->forBlock((int)$block->id) as $contact) {
                $type = ContactType::fromKey($contact->type);
                self::assertSame($type->normalizeValue($contact->value), $contact->value);
                $contacts[] = [$contact->position, $contact->type, $contact->label, $contact->visible, $type->buildHref($contact->value)];
            }
            $blocks[] = [$block->position, $block->title, $block->description, $contacts];
        }

        self::assertSame([
            [1, 'Author', 'Oleksandr Baranov', [
                [1, ContactType::LINKEDIN->value, 'LinkedIn', true, 'https://www.linkedin.com/in/anlide'],
                [2, ContactType::EMAIL->value, null, true, 'mailto:elfanlide@gmail.com'],
                [3, ContactType::TELEGRAM->value, 'Telegram', true, 'https://t.me/alexander_baranov_kharkiv'],
                [4, ContactType::GITHUB->value, 'GitHub', true, 'https://github.com/anlide'],
            ]],
            [2, 'Project', null, [
                [1, ContactType::GITHUB->value, 'Source code', true, 'https://github.com/anlide/hilos'],
            ]],
        ], $blocks);
    }

    public function testSecondRunOfThePopulationWritesNothing(): void
    {
        $before = $this->contactRows();
        self::assertCount(2, $before[0]);
        self::assertCount(5, $before[1]);

        foreach (MigrationSqlReader::statements(FsPath::read(dirname(__DIR__, 2) . self::MIGRATION_FILE)) as $statement) {
            Database::sql($statement);
        }

        self::assertSame($before, $this->contactRows());
    }

    /**
     * Reads both Contacts tables whole, past the ORM: the file under test writes past it too.
     *
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>} Block rows and contact rows, each by id
     */
    private function contactRows(): array
    {
        Database::sql('SELECT * FROM `hilos_contact_block` ORDER BY `id`');
        $blocks = Database::rows();
        Database::sql('SELECT * FROM `hilos_contact` ORDER BY `id`');

        return [$blocks, Database::rows()];
    }
}
