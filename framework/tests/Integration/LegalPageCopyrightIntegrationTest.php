<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\SignalTypeConstants;
use Hilos\Copyright\CopyrightSettingsCatalog;
use Hilos\Copyright\PageCopyright;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Legal\Deviation;
use Hilos\Legal\DeviationDirection;
use Hilos\Legal\LegalAgreementsProjector;
use Hilos\Legal\LegalCatalogProviderInterface;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalRevision;
use Hilos\Legal\LegalSignificance;
use Hilos\Legal\StandardSetCatalog;
use Hilos\Pages\AbstractHilosPrivacyPage;
use Hilos\Pages\AbstractHilosTermsPage;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Testing\IntegrationTest;
use PHPUnit\Framework\Attributes\DataProvider;

/** The legal pages clear their copyright in a complete answer when they lose the revision text. */
#[IntegrationTest]
final class LegalPageCopyrightIntegrationTest extends FrameworkRollbackIntegrationTestCase
{
    private const string ACCEPT_KEY = 'legal-copyright-reader';
    private const string TEXT = 'The current revision has project wording.';

    /** @return iterable<string, array{class-string<AbstractPage>, string}> Public page and its legal data section */
    public static function legalPages(): iterable
    {
        yield 'Terms' => [LegalCopyrightTermsPage::class, LegalAgreementsProjector::TERMS_SECTION];
        yield 'Privacy' => [LegalCopyrightPrivacyPage::class, LegalAgreementsProjector::PRIVACY_SECTION];
    }

    /**
     * @param class-string<AbstractPage> $pageClass Real framework page with its test binding
     * @param string $section Data section that carries the current revision text
     */
    #[DataProvider('legalPages')]
    public function testCompleteAnswersClearAndRestoreCopyrightOnTheSameSubscription(string $pageClass, string $section): void
    {
        $previousApp = Hilos::appClass();
        $previousBrowser = Hilos::$browser;
        $previousSetting = Hilos::$setting;
        $directory = LegalCopyrightCatalog::textDirectory();
        $textFile = LegalCopyrightCatalog::textFile();
        FsPath::ensureDirectory($directory);
        try {
            FsPath::write($textFile, self::TEXT);
            LegalCopyrightHilos::initBrowser();
            Hilos::$setting = new SettingsAccessor(LegalCopyrightSettingsCatalog::class);
            Hilos::$sr = new SignalRouter();
            Hilos::$sr->subscribeToPage($pageClass::PAGE, new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, $pageClass::PAGE));
            $page = new $pageClass($this->createStub(PageAgentInterface::class));

            $first = $this->answerData($page);
            self::assertContains(self::TEXT, array_column($first[$section]['clauses'], 'text'));
            self::assertSame([
                'holder' => 'Legal Copyright Project',
                'notice' => 'year',
                'createdOn' => '2020-01-01',
                'modifiedOn' => '2020-02-01',
            ], $first[PageCopyright::WIRE_KEY]);

            FsPath::delete($textFile);
            $missing = $this->answerData($page);
            self::assertArrayHasKey($section, $missing);
            self::assertNull($missing[$section]);
            self::assertArrayHasKey(PageCopyright::WIRE_KEY, $missing);
            self::assertNull($missing[PageCopyright::WIRE_KEY]);

            FsPath::write($textFile, self::TEXT);
            $restored = $this->answerData($page);
            self::assertSame($first[$section], $restored[$section]);
            self::assertSame($first[PageCopyright::WIRE_KEY], $restored[PageCopyright::WIRE_KEY]);
        } finally {
            Hilos::$setting = $previousSetting;
            $previousApp::initBrowser($previousBrowser);
            if ($previousBrowser === null) {
                Hilos::resetBrowser();
            }
            FsPath::delete($textFile);
            FsPath::removeDirectory($directory);
        }
    }

    /**
     * @param AbstractPage $page Page answering the existing subscription
     * @return array<string, mixed> Wire data carried by its only queued frame
     */
    private function answerData(AbstractPage $page): array
    {
        ExecutionContext::run(new ExecutionFrame(acceptKey: self::ACCEPT_KEY), static function () use ($page): void {
            $page->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));
        });
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $signal->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
        self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        $answer = $signal->data->data->toArray();
        self::assertSame($page::PAGE, $answer[PageResponseSignalData::page]);

        return $answer[PageResponseSignalData::payload][PagePayload::data];
    }
}

/** Both current revisions read a deviation from the process's temporary fixture directory. */
final class LegalCopyrightCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Published revisions for the two public pages */
    public static function revisions(): array
    {
        $revisions = [];
        foreach ([
            LegalDocument::TERMS->value => StandardSetCatalog::CLAUSE_RETENTION,
            LegalDocument::PRIVACY->value => StandardSetCatalog::CLAUSE_ACCESS_LOG,
        ] as $name => $clause) {
            $document = LegalDocument::from($name);
            $revisions[$name] = [
                new LegalRevision($document, '2020-01-01', '2020-01-01', 1, LegalSignificance::SUBSTANTIAL, '2020-01-01', []),
                new LegalRevision($document, '2020-02-01', '2020-02-01', 1, LegalSignificance::SUBSTANTIAL, '2020-02-01', [
                    new Deviation($clause, DeviationDirection::LOOSER, 'Project wording', self::textFile()),
                ]),
            ];
        }

        return $revisions;
    }

    /** @return string Process-local directory, stable across cases because validated declarations are cached */
    public static function textDirectory(): string
    {
        return sys_get_temp_dir() . '/hilos-legal-copyright-' . getmypid();
    }

    /** @return string Path of the text referenced by the deviations */
    public static function textFile(): string
    {
        return self::textDirectory() . '/revision.txt';
    }
}

/** The project mounts the normal copyright settings fragment. */
final class LegalCopyrightSettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Types and defaults for the copyright settings */
    public static function getCatalog(): array
    {
        return CopyrightSettingsCatalog::entriesFor('Legal Copyright Project');
    }
}

/** Test facade publishing the two legal documents. */
abstract class LegalCopyrightHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = LegalCopyrightCatalog::class;
}

final class LegalCopyrightTermsPage extends AbstractHilosTermsPage
{
}

final class LegalCopyrightPrivacyPage extends AbstractHilosPrivacyPage
{
}
