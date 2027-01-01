<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n;

use Generator;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\TranslatedGroupFrames;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Group\DTO\TranslatedGroupEdition;
use Hilos\Core\Group\DTO\TranslatedGroupSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\View\Collection\Languages;
use Hilos\Groups\AbstractHilosLanguagesGroup;
use Hilos\Hilos;
use Hilos\I18n\AvailableLanguagesAudience;
use Hilos\I18n\DTO\AvailableLanguageRow;
use Hilos\I18n\DTO\AvailableLanguagesSignalData;
use Hilos\I18n\DTO\AvailableLocaleRow;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\Translation\TabTranslationDecision;
use Hilos\I18n\Translation\TranslationPair;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** Exercises the process-local reaction, the queued update and the frame of one of its editions without a database. */
final class AvailableLanguagesAudienceTest extends TestCase
{
    private ?HilosDbContext $previousDb;
    private ?SignalRouter $previousRouter;
    private I18nLibraryAgent $agent;
    private TranslatedGroupSignalData $update;
    private string $previousApp;

    protected function setUp(): void
    {
        $this->previousDb = Hilos::$db;
        $this->previousRouter = Hilos::$sr;
        $this->previousApp = Hilos::appClass();
        AvailableLanguagesAudience::reset();
        $this->agent = new I18nLibraryAgent();
        $this->update = new TranslatedGroupSignalData([
            new TranslatedGroupEdition([new TranslationPair(7, null)], self::content('Reino Unido')),
            new TranslatedGroupEdition([new TranslationPair(null, null), new TranslationPair(1, 3)], self::content('United Kingdom')),
        ]);

        $languages = $this->createStub(Languages::class);
        $languages->method('availableByReaders')->willReturn($this->update);
        Hilos::$db = $this->createStub(HilosDbContext::class);
        Hilos::$db->method('__get')->willReturnMap([[HilosDbContext::languages, $languages]]);
        Hilos::$sr = new SignalRouter();
    }

    protected function tearDown(): void
    {
        AvailableLanguagesAudience::reset();
        Hilos::$sr = $this->previousRouter;
        Hilos::$db = $this->previousDb;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
    }

    #[DataProvider('sourceChanges')]
    public function testOnlyLocalCatalogWritesQueueOneUpdateWithEveryEdition(
        SourceChange $change,
        SourceChangeProvenance $provenance,
        bool $shouldSend,
    ): void {
        $audience = new AvailableLanguagesAudience();
        $audience->onSourceChange($change, $provenance);
        $audience->onSourceChange($change, $provenance);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        AvailableLanguagesAudience::onAgentTick($this->agent);
        $signal = Hilos::$sr->getNextQueuedSignal();

        if ($shouldSend) {
            self::assertNotNull($signal);
            $signal = SignalDTO::fromArray($signal->toArray());
            self::assertSame('hilos_languages_state', $signal->signalName->getName());
            self::assertSame(SignalTypeConstants::WS_GROUP, $signal->signalType->getType());
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertSame(AbstractHilosLanguagesGroup::GROUP, $signal->data->targetGroup);
            self::assertEquals($this->update, $signal->data->data);
        } else {
            self::assertNull($signal);
        }

        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        AvailableLanguagesAudience::onAgentTick($this->agent);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testAvailableLanguagesWireContract(): void
    {
        new AvailableLanguagesAudience()->onSourceChange(
            SourceChange::dbUpdated(HilosDbContext::languages, '1', []),
            SourceChangeProvenance::LocalWrite,
        );
        AvailableLanguagesAudience::onAgentTick($this->agent);
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(AbstractHilosLanguagesGroup::GROUP, $signal->data->targetGroup);

        self::assertInstanceOf(TranslatedGroupSignalData::class, $signal->data->data);
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, AvailableLanguagesAudienceTestHilos::class);
        $undecided = TabTranslationDecision::capture('tab');
        self::assertNotNull($undecided);
        $frame = new TranslatedGroupFrames($signal, AbstractHilosLanguagesGroup::GROUP, $signal->data->data)
            ->frame($undecided, false, new WireContractServer()->prepareSignalFrame(...));
        self::assertNotNull($frame);

        WireContract::read('frame/hilos_languages_state.json')->prove([
            'catalog' => static fn (WireContractCase $case) => $case->assertSent($frame->json),
        ]);
    }

    /** A failed build sends no edition at all and leaves the committed change pending for the next tick. */
    public function testAFailedBuildIsRetriedWholeWithoutAnotherWrite(): void
    {
        $failure = new DatabaseException('Catalog read failed');
        $workingDb = Hilos::$db;
        $languages = $this->createStub(Languages::class);
        $languages->method('availableByReaders')->willThrowException($failure);
        Hilos::$db = $this->createStub(HilosDbContext::class);
        Hilos::$db->method('__get')->willReturnMap([[HilosDbContext::languages, $languages]]);

        new AvailableLanguagesAudience()->onSourceChange(
            SourceChange::dbUpdated(HilosDbContext::languages, '1', []),
            SourceChangeProvenance::LocalWrite,
        );

        try {
            AvailableLanguagesAudience::onAgentTick($this->agent);
            self::fail('The catalog read failure must escape the tick');
        } catch (DatabaseException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        Hilos::$db = $workingDb;
        AvailableLanguagesAudience::onAgentTick($this->agent);
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame('hilos_languages_state', $signal->signalName->getName());
        self::assertSame(SignalTypeConstants::WS_GROUP, $signal->signalType->getType());
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(AbstractHilosLanguagesGroup::GROUP, $signal->data->targetGroup);
        self::assertSame($this->update, $signal->data->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        AvailableLanguagesAudience::onAgentTick($this->agent);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** @return Generator<string, array{SourceChange, SourceChangeProvenance, bool}> Changes and their delivery verdict */
    public static function sourceChanges(): Generator
    {
        foreach ([
            HilosDbContext::languages,
            HilosDbContext::locales,
            HilosDbContext::countries,
            HilosDbContext::countryNames,
        ] as $source) {
            yield "local $source" => [SourceChange::dbUpdated($source, '1', []), SourceChangeProvenance::LocalWrite, true];
            yield "remote $source" => [SourceChange::dbUpdated($source, '1', []), SourceChangeProvenance::AppliedRemote, false];
        }

        yield 'language name' => [SourceChange::dbUpdated(HilosDbContext::languageNames, '1', []), SourceChangeProvenance::LocalWrite, false];
        yield 'reflow' => [SourceChange::dbUpdated(HilosDbContext::i18nReflows, '1', []), SourceChangeProvenance::LocalWrite, false];
        yield 'runtime' => [SourceChange::rtUpdated(HilosDbContext::languages, '1', []), SourceChangeProvenance::LocalWrite, false];
    }

    public function testResetDiscardsPendingUpdate(): void
    {
        new AvailableLanguagesAudience()->onSourceChange(
            SourceChange::dbUpdated(HilosDbContext::languages, '1', []),
            SourceChangeProvenance::LocalWrite,
        );
        AvailableLanguagesAudience::reset();
        AvailableLanguagesAudience::onAgentTick($this->agent);

        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /**
     * @param string $countryName Country name as this edition's readers see it
     * @return AvailableLanguagesSignalData One language with its base and its named variant
     */
    private static function content(string $countryName): AvailableLanguagesSignalData
    {
        return new AvailableLanguagesSignalData([
            new AvailableLanguageRow(1, 'en', 'English', [
                new AvailableLocaleRow(2, 'en', null, null),
                new AvailableLocaleRow(3, 'en-GB', 'gb', $countryName),
            ]),
        ]);
    }
}

/** Application with interface translations, where a tab without a decision is a known state. */
abstract class AvailableLanguagesAudienceTestHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::I18N];
}
