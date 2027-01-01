<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Composer\InstalledVersions;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\I18n\Lists\LanguagesListPage;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\TopologyAgentFactory;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Database\Database;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\Update\CatalogUpdateOutcome;
use Hilos\I18n\Update\CatalogUpdateRequest;
use Hilos\I18n\Update\CatalogUpdateRun;
use Hilos\I18n\Update\CatalogUpdateStep;
use Hilos\I18n\Update\I18nCatalogUpdateAgent;
use Hilos\Pages\I18n\Lists\DTO\HilosI18nLanguageRowUpdateActionDTO;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Unit\I18n\Update\ScriptedCatalogUpdateWork;

/** A Chat language edit goes through the library while the catalog updater waits for its next step. */
#[IntegrationTest]
final class I18nLanguageDuringCatalogUpdateTest extends I18nCatalogUpdateEnvironment
{
    /** A waiting attempt survives a row edit and releases its work once when the source completes. */
    public function testARowIsEditedWhileACatalogUpdateWaitsAndTheAttemptStaysActive(): void
    {
        require_once InstalledVersions::getInstallPath('anlide/hilos') . '/framework/tests/Unit/I18n/Update/ScriptedCatalogUpdateWork.php';

        $library = TopologyAgentFactory::createWorker(Hilos::class, HilosAgentType::HILOS_I18N_LIBRARY, null);
        $updater = TopologyAgentFactory::createWorker(Hilos::class, HilosAgentType::HILOS_I18N_CATALOG_UPDATE, null);
        self::assertInstanceOf(I18nLibraryAgent::class, $library);
        self::assertInstanceOf(I18nCatalogUpdateAgent::class, $updater);

        try {
            OwnershipDeclaration::claimAll($library);
            $prefix = self::catalogSnapshot();
            self::assertSame([], array_filter($prefix['history'], static fn (array $row): bool => $row['finished_at'] === null));
            $this->startAgent($updater);
            $claimed = self::catalogSnapshot();
            self::assertSame($prefix['history'], $claimed['history']);
            $holder = Hilos::$db->i18nCatalogWrites->currentHolder();
            self::assertNotNull($holder);
            self::assertWitnesses($prefix['writes'], $claimed['writes'], $holder, ['claim'], [null]);
            $this->editWhileWaiting($library, $updater, $holder, $claimed);
        } finally {
            FixtureCleanup::run(
                fn () => $this->stopFixtureAgent($updater),
                static fn () => self::releaseFixtureClaims($library->getId()),
            );
        }
    }

    /**
     * @param I18nLibraryAgent $library Registered owner of the language rows
     * @param I18nCatalogUpdateAgent $updater Started catalog updater
     * @param string $holder Holder that claimed before the first run
     * @param array{history: list<array<string, mixed>>, writes: list<array<string, mixed>>} $claimed Snapshot after that claim
     */
    private function editWhileWaiting(I18nLibraryAgent $library, I18nCatalogUpdateAgent $updater, string $holder, array $claimed): void
    {
        $code = 'qg';
        self::assertArrayNotHasKey($code, Hilos::$db->languages);
        $language = $this->underAgent($library, static fn () => Hilos::$db->languages->actions->create($code, 'Before edit', false));
        $work = new ScriptedCatalogUpdateWork();
        $busyWork = new ScriptedCatalogUpdateWork();
        $run = $this->underAgent($updater, static fn () => $updater->startUpdate(CatalogUpdateRequest::manual(), $work));
        self::assertInstanceOf(CatalogUpdateRun::class, $run);
        $opened = self::catalogSnapshot();
        $first = self::assertOpenedRow($claimed['history'], $opened['history'], $run);
        self::assertWitnesses($claimed['writes'], $opened['writes'], $holder, ['open'], [(int)$first['id']]);

        $this->underAgent($updater, $updater->onTick(...));
        self::assertSame([$run], $work->steps);
        self::assertSame($run->runId, $updater->activeRun()?->runId);
        self::assertNull($this->underAgent(
            $updater,
            static fn () => $updater->startUpdate(CatalogUpdateRequest::scheduled(), $busyWork),
        ));
        self::assertSame($opened, self::catalogSnapshot());

        $page = new LanguagesListPage($library);
        $dto = new HilosI18nLanguageRowUpdateActionDTO($language->id, 'Edited while waiting', true);
        $this->underAgent($library, static function () use ($page, $dto): void {
            self::assertNull($page->onAction('language-edit-ak', $dto->getAction(), $dto));
        });

        $stored = Database::sql('SELECT native_name FROM hilos_language WHERE id = ?', [$language->id])->rows();
        self::assertSame([['native_name' => 'Edited while waiting']], $stored);
        self::assertSame('Edited while waiting', Hilos::$db->languages[$code]->nativeName);
        self::assertTrue(Hilos::$db->languages[$code]->rtl);
        self::assertSame($run->runId, $updater->activeRun()?->runId);
        self::assertSame([$run], $work->steps);
        self::assertSame(0, $work->closes);
        self::assertSame($opened, self::catalogSnapshot());

        $work->answer = CatalogUpdateStep::Succeeded;
        $this->underAgent($updater, $updater->onTick(...));
        self::assertSame([$run, $run], $work->steps);
        self::assertSame(1, $work->closes);
        self::assertNull($updater->activeRun());
        $finished = self::catalogSnapshot();
        self::assertFinishedRow($claimed['history'], $finished['history'], $first, CatalogUpdateOutcome::Succeeded);
        self::assertWitnesses($opened['writes'], $finished['writes'], $holder, ['finish'], [(int)$first['id']]);
        self::assertSame([], $busyWork->steps);
        self::assertSame(0, $busyWork->closes);

        $nextWork = new ScriptedCatalogUpdateWork();
        $next = $this->underAgent(
            $updater,
            static fn () => $updater->startUpdate(CatalogUpdateRequest::manual(), $nextWork),
        );
        self::assertInstanceOf(CatalogUpdateRun::class, $next);
        self::assertNotSame($run->runId, $next->runId);
        self::assertSame($next->runId, $updater->activeRun()?->runId);
        $nextOpen = self::catalogSnapshot();
        $second = self::assertOpenedRow($finished['history'], $nextOpen['history'], $next);
        self::assertNotSame($first['id'], $second['id']);
        self::assertWitnesses($finished['writes'], $nextOpen['writes'], $holder, ['open'], [(int)$second['id']]);

        $this->underAgent($updater, $updater->onStop(...));
        $stopped = self::catalogSnapshot();
        self::assertFinishedRow($finished['history'], $stopped['history'], $second, CatalogUpdateOutcome::Interrupted);
        self::assertWitnesses($nextOpen['writes'], $stopped['writes'], $holder, ['finish'], [(int)$second['id']]);
        self::assertSame([], $nextWork->steps);
        self::assertSame(1, $nextWork->closes);
        self::assertNull($updater->activeRun());
    }

    /**
     * @param list<array<string, mixed>> $prefix History before acceptance
     * @param list<array<string, mixed>> $rows History after acceptance
     * @param CatalogUpdateRun $run Accepted external run
     * @return array<string, mixed> The new open row
     */
    private static function assertOpenedRow(array $prefix, array $rows, CatalogUpdateRun $run): array
    {
        self::assertSame($prefix, array_slice($rows, 0, count($prefix)));
        self::assertCount(count($prefix) + 1, $rows);
        $row = $rows[count($prefix)];
        self::assertSame('external', $row['kind']);
        self::assertSame($run->runId, $row['run_id']);
        self::assertSame('manual', $row['trigger']);
        foreach (['names', 'countries', 'flags'] as $group) {
            self::assertSame(1, (int)$row[$group]);
        }
        foreach (['finished_at', 'outcome', 'exit_code', 'cldr_version', 'flag_icons_version', 'catalog_fingerprint'] as $column) {
            self::assertNull($row[$column]);
        }

        return $row;
    }

    /**
     * @param list<array<string, mixed>> $prefix Other history rows
     * @param list<array<string, mixed>> $rows History after closing the last attempt
     * @param array<string, mixed> $open The last attempt before finish
     * @param CatalogUpdateOutcome $outcome Expected finish of that attempt
     */
    private static function assertFinishedRow(array $prefix, array $rows, array $open, CatalogUpdateOutcome $outcome): void
    {
        self::assertCount(count($prefix) + 1, $rows);
        $row = $rows[count($prefix)];
        self::assertNotNull($row['finished_at']);
        self::assertSame($outcome->exitCode(), (int)$row['exit_code']);
        self::assertSame([...$prefix, array_replace($open, [
            'finished_at' => $row['finished_at'],
            'outcome' => $outcome->value,
            'exit_code' => $row['exit_code'],
        ])], $rows);
    }

    /**
     * @param list<array<string, mixed>> $prefix Witnesses before the operation
     * @param list<array<string, mixed>> $rows Witnesses after the operation
     * @param string $holder Claim shared by these operations
     * @param list<string> $kinds Expected witness kinds in order
     * @param list<?int> $historyIds Expected subject ids in order
     */
    private static function assertWitnesses(array $prefix, array $rows, string $holder, array $kinds, array $historyIds): void
    {
        self::assertSame($prefix, array_slice($rows, 0, count($prefix)));
        $added = array_slice($rows, count($prefix));
        self::assertSame($kinds, array_column($added, 'kind'));
        self::assertSame(array_fill(0, count($kinds), $holder), array_column($added, 'holder_id'));
        self::assertSame($historyIds, array_map(
            static fn (mixed $id): ?int => $id === null ? null : (int)$id,
            array_column($added, 'history_id'),
        ));
        $position = $prefix === [] ? 0 : (int)$prefix[array_key_last($prefix)]['id'];
        foreach ($added as $write) {
            self::assertSame(++$position, (int)$write['id']);
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $write['operation_id']);
        }
        self::assertCount(count($rows), array_unique(array_column($rows, 'operation_id')));
    }
}
