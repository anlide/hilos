<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Config\BrowserPageBindings;
use Hilos\Core\Browser\Config\BrowserPageConfig;
use Hilos\Core\Browser\Config\BrowserSourceConfig;
use Hilos\Core\Browser\Config\BrowserSourceKey;
use Hilos\Core\Browser\Config\BrowserSourceType;
use Hilos\Core\Browser\Config\BrowserTableConfigKey;
use Hilos\Core\Browser\Config\BrowserTableFieldKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\AbstractPageFactory;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\Exception\PageForbiddenException;
use Hilos\Core\Page\Exception\PageInternalErrorException;
use Hilos\Core\Page\Exception\PageNotFoundException;
use Hilos\Core\Page\Exception\PageResourceNotFoundException;
use Hilos\Core\Page\Exception\PageServiceUnavailableException;
use Hilos\Core\Page\Exception\PageSubscriptionException;
use Hilos\Core\Page\Exception\PageUnauthorizedException;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageErrorMessages;
use Hilos\Core\Page\PageResendOutcome;
use Hilos\Core\Page\PageResender;
use Hilos\Core\Page\PageResource;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\TableViewportSubscription;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\Table\Definition\SelfSnapshotTable;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\Core\Table\DTO\TableFacetCountDTO;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableRowMutationDTO;
use Hilos\Core\Table\DTO\TableSnapshotDTO;
use Hilos\Core\Table\Exception\TableRowKeyMissingException;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogProviderInterface;
use Hilos\Hilos;
use Hilos\Runtime\State\Collection\RtStates;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Collection\RtCollection;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\RtItem;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A live page whose row disappeared is refused before this flush's deltas, from the raw buffer.
 *
 * Grouping can fold a delete into a later create of the same id. The refusal looks first.
 * The author of the action is not sent the sentence; every other open card of that primary
 * id is, once. Pages that never named a row keep their own deltas.
 */
final class BrowserContextPageResourceTest extends TestCase
{
    private const string REQUEST_ID = 'req-delete';

    private string $logFile = '';

    private ?RtContext $previousRt = null;

    private PageResourceBrowser $context;

    private PageSignalRouter $router;

    private PageResourcePageFactory $pages;

    protected function setUp(): void
    {
        $this->previousRt = Hilos::$rt;
        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'hilos-page-resource');
        Logger::setLogFile($this->logFile);
        Hilos::$sr = new SignalRouter();
        $runtime = new PageResourceRtContext();
        $runtime->configure();
        $runtime->addRow(PageResourceNoteState::create('1', 'Ada'));
        Hilos::$rt = $runtime;
        Hilos::$table = new PageResourceTableContext();
        Hilos::$table->configure();
        $this->pages = new PageResourcePageFactory(new PageResourceAgent());
        $this->router = new PageSignalRouter($this->pages, new ActionRouteConfig());
        $this->context = new PageResourceBrowser();
        $this->context->bindPageResender(new PageResourceRouterPort($this->router));
        PageResourceHilos::initBrowser($this->context);
    }

    protected function tearDown(): void
    {
        Logger::resetLogFile();
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }
        Hilos::$sr = null;
        Hilos::$rt = $this->previousRt;
        Hilos::$table = null;
        Hilos::initBrowser();
        Hilos::resetBrowser();

        parent::tearDown();
    }

    public function testADeleteRefusesBothTabsAndTheOtherConnectionButNotTheAuthor(): void
    {
        $this->openCard('ak-overview', PageResourceBrowser::OVERVIEW, PageResourceBrowser::COUNTRY_ID, window: true);
        $this->openCard('ak-names', PageResourceBrowser::NAMES, PageResourceBrowser::COUNTRY_ID, window: true);
        $this->openCard('ak-same-user', PageResourceBrowser::OVERVIEW, PageResourceBrowser::COUNTRY_ID, window: true);
        $this->openCard('ak-initiator', PageResourceBrowser::OVERVIEW, PageResourceBrowser::COUNTRY_ID, window: true);
        $this->openCard('ak-foreign', PageResourceBrowser::OVERVIEW, PageResourceBrowser::OTHER_COUNTRY_ID);
        $this->openList('ak-list');
        $this->openWatch('ak-watch');
        $this->queueAck('ak-initiator');

        $this->context->record(SourceChange::dbDeleted(
            PageResourceBrowser::COUNTRIES,
            PageResourceBrowser::COUNTRY_ID,
            ['code' => 'se'],
            'ak-initiator',
            self::REQUEST_ID,
        ));
        $this->context->record(SourceChange::dbDeleted(
            PageResourceBrowser::COUNTRIES,
            PageResourceBrowser::COUNTRY_ID,
            ['code' => 'se'],
        ));
        $this->context->record(SourceChange::dbDeleted('pageResourceCountryNames', '70', ['countryId' => '7']));
        $this->context->record(SourceChange::rtUpdated(PageResourceBrowser::NOTES, '1', ['name' => 'Grace']));
        $this->context->recordSourceStaleness(PageResourceBrowser::NOTES, ['1']);
        $this->context->recordDatabaseBack();

        $this->assertSame([], $this->context->flushToSignalRouter());

        $signals = $this->signalsByAcceptKey();
        $this->assertDeletion($signals['ak-overview'] ?? [], PageResourceBrowser::OVERVIEW);
        $this->assertDeletion($signals['ak-names'] ?? [], PageResourceBrowser::NAMES);
        $this->assertDeletion($signals['ak-same-user'] ?? [], PageResourceBrowser::OVERVIEW);
        $this->assertSame([SignalConstants::ACTION_SUCCESS], $this->namesOf($signals['ak-initiator'] ?? []));
        $ack = $signals['ak-initiator'][0]->data;
        $this->assertInstanceOf(WebSocketSignalData::class, $ack);
        $this->assertInstanceOf(PageActionSuccessSignalData::class, $ack->data);
        $this->assertSame(self::REQUEST_ID, $ack->data->requestId);
        $this->assertSame([SignalTypeConstants::PAGE_RESPONSE], $this->namesOf($signals['ak-foreign'] ?? []));
        $this->assertSame([SignalTypeConstants::PAGE_RESPONSE], $this->namesOf($signals['ak-list'] ?? []));
        $watch = $this->namesOf($signals['ak-watch'] ?? []);
        $this->assertContains(SignalTypeConstants::TABLE_VIEWPORT_DELTA, $watch);
        $this->assertContains(SignalTypeConstants::TABLE_VIEWPORT_COUNT, $watch);
        $this->assertContains(SignalTypeConstants::TABLE_FACET_COUNTS, $watch);
        $this->assertNotContains(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $watch);
        $this->assertNull(Hilos::$sr?->pageResource('ak-overview'));
        $this->assertNull(Hilos::$sr?->pageResource('ak-names'));
        $this->assertNull(Hilos::$sr?->pageResource('ak-initiator'));
        $this->assertSame(
            PageResourceBrowser::OTHER_COUNTRY_ID,
            Hilos::$sr?->pageResource('ak-foreign')?->idString,
        );
        $this->assertTrue(Hilos::$sr?->hasPageDeliveryFailure('ak-overview'));
        $this->assertFalse(Hilos::$sr?->hasPageDeliveryFailure('ak-initiator'));
        $this->assertSame(PageResourceBrowser::OVERVIEW, Hilos::$sr?->pageSubscription('ak-overview')?->page);
        $this->assertSame(4, $this->context->userIdOf('ak-overview'));
        $this->assertSame(4, $this->context->userIdOf('ak-same-user'));
        $this->assertSame(4, $this->context->userIdOf('ak-initiator'));
    }

    public function testAClearRefusesEveryOpenCardOfThatCollection(): void
    {
        $this->openCard('ak-overview', PageResourceBrowser::OVERVIEW, PageResourceBrowser::COUNTRY_ID);
        $this->openCard('ak-foreign', PageResourceBrowser::OVERVIEW, PageResourceBrowser::OTHER_COUNTRY_ID);
        $this->openList('ak-list');
        $this->context->record(SourceChange::dbCleared(PageResourceBrowser::COUNTRIES));
        $this->context->record(SourceChange::rtUpdated(PageResourceBrowser::NOTES, '1', ['name' => 'Grace']));

        $this->context->flushToSignalRouter();

        $signals = $this->signalsByAcceptKey();
        $this->assertDeletion($signals['ak-overview'] ?? [], PageResourceBrowser::OVERVIEW);
        $this->assertDeletion($signals['ak-foreign'] ?? [], PageResourceBrowser::OVERVIEW);
        $this->assertSame([SignalTypeConstants::PAGE_RESPONSE], $this->namesOf($signals['ak-list'] ?? []));
    }

    public function testADifferentCountryAndAnRtDeleteDoNotRefuse(): void
    {
        $this->openCard('ak-overview', PageResourceBrowser::OVERVIEW, PageResourceBrowser::COUNTRY_ID);
        $this->context->record(SourceChange::dbDeleted(
            PageResourceBrowser::COUNTRIES,
            PageResourceBrowser::OTHER_COUNTRY_ID,
            ['code' => 'no'],
        ));
        $this->context->record(SourceChange::rtDeleted(PageResourceBrowser::COUNTRIES, PageResourceBrowser::COUNTRY_ID));

        $this->context->flushToSignalRouter();

        $this->assertSame([], $this->signalsByAcceptKey());
        $this->assertSame(
            PageResourceBrowser::COUNTRY_ID,
            Hilos::$sr?->pageResource('ak-overview')?->idString,
        );
    }

    public function testADeleteWithoutAnActionRequestRefusesItsOriginToo(): void
    {
        $this->openCard('ak-initiator', PageResourceBrowser::OVERVIEW, PageResourceBrowser::COUNTRY_ID);
        $this->openCard('ak-same-user', PageResourceBrowser::OVERVIEW, PageResourceBrowser::COUNTRY_ID);
        $this->context->record(SourceChange::dbDeleted(
            PageResourceBrowser::COUNTRIES,
            PageResourceBrowser::COUNTRY_ID,
            [],
            'ak-initiator',
            null,
        ));

        $this->context->flushToSignalRouter();

        $signals = $this->signalsByAcceptKey();
        $this->assertDeletion($signals['ak-initiator'] ?? [], PageResourceBrowser::OVERVIEW);
        $this->assertDeletion($signals['ak-same-user'] ?? [], PageResourceBrowser::OVERVIEW);
    }

    /** @return iterable<string, array{bool, bool}> Delete and clear, with and without a viewport */
    public static function resourceDeletions(): iterable
    {
        yield 'delete/no window' => [false, false];
        yield 'delete/window' => [false, true];
        yield 'clear/no window' => [true, false];
        yield 'clear/window' => [true, true];
    }

    /**
     * The resource is eligible even though countries are absent from the page's declared sources.
     *
     * @param bool $clear Whether the fact clears the whole resource collection
     * @param bool $window Whether the subscriber already holds a viewport
     */
    #[DataProvider('resourceDeletions')]
    public function testADeletionImmediatelyJudgesAnOwedPageThroughItsSubscribe(bool $clear, bool $window): void
    {
        $this->openCard('ak-overview', PageResourceBrowser::OVERVIEW, PageResourceBrowser::COUNTRY_ID, window: $window);
        $page = $this->fixturePage();
        $this->context->failDelivery = true;
        $this->context->record(SourceChange::rtUpdated(PageResourceBrowser::NOTES, '1', ['name' => 'Grace']));
        $this->assertCount(1, $this->context->flushToSignalRouter());
        $this->context->failDelivery = false;
        $this->assertDeliveryFailure($this->signalsByAcceptKey()['ak-overview'] ?? [], PageResourceBrowser::OVERVIEW);
        $this->assertNotNull(Hilos::$sr?->pageResource('ak-overview'));
        $this->assertTrue(Hilos::$sr?->hasPageDeliveryFailure('ak-overview'));
        $page->resourceExists = false;
        $logged = file_get_contents($this->logFile);
        $this->context->record($clear
            ? SourceChange::dbCleared(PageResourceBrowser::COUNTRIES)
            : SourceChange::dbDeleted(PageResourceBrowser::COUNTRIES, PageResourceBrowser::COUNTRY_ID));
        $this->context->record(SourceChange::dbDeleted(PageResourceBrowser::COUNTRIES, PageResourceBrowser::COUNTRY_ID));
        $this->context->record(SourceChange::rtUpdated(PageResourceBrowser::NOTES, '1', ['name' => 'Grace']));
        $this->context->recordSourceStaleness(PageResourceBrowser::NOTES, ['1']);
        $this->context->recordDatabaseBack();

        $this->assertSame([], $this->context->flushToSignalRouter());

        $signals = $this->signalsByAcceptKey()['ak-overview'] ?? [];
        $this->assertCount(1, $signals);
        $this->assertSame([SignalConstants::SUBSCRIPTION_PAGE_ERROR], $this->namesOf($signals));
        $this->assertInstanceOf(WebSocketSignalData::class, $signals[0]->data);
        $error = $signals[0]->data->data;
        $this->assertInstanceOf(PageSubscriptionErrorSignalData::class, $error);
        $this->assertSame(PageResourceBrowser::OVERVIEW, $error->page);
        $this->assertSame(404, $error->httpCode);
        $this->assertSame('not_found', $error->errorCode);
        $text = PageErrorMessages::forStatus(HttpConstants::HTTP_NOT_FOUND);
        $this->assertSame($text->title, $error->title);
        $this->assertSame($text->message, $error->message);
        $this->assertArrayNotHasKey(PageSubscriptionErrorSignalData::transitionMessage, $error->toArray());
        $this->assertNull(Hilos::$sr?->pageResource('ak-overview'));
        $this->assertTrue(Hilos::$sr?->hasPageDeliveryFailure('ak-overview'));
        $this->assertSame(1, $page->resourceAttempts);
        $this->assertSame($logged, file_get_contents($this->logFile));

        $this->context->flushToSignalRouter();
        $this->assertSame([], $this->signalsByAcceptKey());
        $this->assertSame(1, $page->resourceAttempts);
    }

    public function testRawDeletionSharesTheWholeAttemptAlreadyTakenByAPublisher(): void
    {
        $key = 'ak-overview';
        $page = PageResourceBrowser::OVERVIEW;
        $this->openCard($key, $page, PageResourceBrowser::COUNTRY_ID);
        $port = new PageResourceScriptedPort(new PageResourceRouterPort($this->router));
        $port->resendOutcome = PageResendOutcome::Unserved;
        $this->context->bindPageResender($port);
        Hilos::$sr->markPageDeliveryFailure($key);
        $this->context->resendPageWhole($page, $key);
        self::assertNotNull(Hilos::$sr->pageResource($key));

        $this->context->record(SourceChange::dbDeleted(PageResourceBrowser::COUNTRIES, PageResourceBrowser::COUNTRY_ID));
        self::assertSame([], $this->context->flushToSignalRouter());
        self::assertSame([[$page, $key, false]], $port->attempts);
        self::assertSame([], $this->signalsByAcceptKey());
        self::assertTrue(Hilos::$sr->hasPageDeliveryFailure($key));

        $this->context->resendPageWhole($page, $key);
        self::assertSame([[$page, $key, false], [$page, $key, false]], $port->attempts);
    }

    /** @return iterable<string, array{?class-string<PageSubscriptionException>}> Outcomes of the recreated page's after-response hook */
    public static function recreatedResourceAfterResponseFailures(): iterable
    {
        yield 'no failure' => [null];
        yield 'not found' => [PageResourceNotFoundException::class];
        yield 'unauthorized' => [PageUnauthorizedException::class];
        yield 'forbidden' => [PageForbiddenException::class];
        yield 'unavailable' => [PageServiceUnavailableException::class];
    }

    /** @param ?class-string<PageSubscriptionException> $failureClass Domain exception after the recreated page answers, or null */
    #[DataProvider('recreatedResourceAfterResponseFailures')]
    public function testARecreatedPrimaryKeyAnswersTheDebtWholeInTheDeletionFlush(?string $failureClass): void
    {
        $context = new PageResourceGroupingBrowser();
        $port = new PageResourceScriptedPort(new PageResourceRouterPort($this->router));
        $context->bindPageResender($port);
        Hilos::$browser = $context;
        $this->openCard('ak-overview', PageResourceBrowser::OVERVIEW, PageResourceBrowser::COUNTRY_ID, window: true);
        $oldResource = Hilos::$sr?->pageResource('ak-overview');
        Hilos::$sr?->markPageDeliveryFailure('ak-overview');
        $this->fixturePage()->ownLabel = 'Recreated country';
        $this->fixturePage()->afterResponseFailure = $failureClass !== null ? new $failureClass() : null;
        $context->record(SourceChange::dbDeleted(PageResourceBrowser::COUNTRIES, PageResourceBrowser::COUNTRY_ID));
        $context->record(SourceChange::dbCreated(
            PageResourceBrowser::COUNTRIES,
            PageResourceBrowser::COUNTRY_ID,
            ['id' => PageResourceBrowser::COUNTRY_ID, 'code' => 'se'],
        ));
        $context->record(SourceChange::rtUpdated(PageResourceBrowser::NOTES, '1', ['name' => 'Grace']));
        $context->recordSourceStaleness(PageResourceBrowser::NOTES, ['1']);
        $context->recordDatabaseBack();

        $this->assertSame([], $context->flushToSignalRouter());

        $this->assertSame([TableMutationType::Update, TableMutationType::Update], $context->groupedMutations);
        $this->assertSame([[PageResourceBrowser::OVERVIEW, 'ak-overview', true]], $port->attempts);
        $this->assertSame([null], $port->resourcesAtAttempt);
        $this->assertWholeCard($this->signalsByAcceptKey()['ak-overview'] ?? [], 'Recreated country');
        $this->assertSame(PageResourceBrowser::COUNTRY_ID, Hilos::$sr?->pageResource('ak-overview')?->idString);
        $this->assertNotSame($oldResource, Hilos::$sr?->pageResource('ak-overview'));
        $this->assertFalse(Hilos::$sr?->hasPageDeliveryFailure('ak-overview'));
        $context->flushToSignalRouter();
        $this->assertCount(1, $port->attempts);
        $this->assertSame([], $this->signalsByAcceptKey());
    }

    /** @return iterable<string, array{?PageResendOutcome, bool, bool}> Unsuccessful deletion attempts */
    public static function unsuccessfulDeletionAttempts(): iterable
    {
        yield 'failed builder' => [null, false, true];
        yield 'failed port' => [PageResendOutcome::Failed, false, false];
        yield 'unserved' => [PageResendOutcome::Unserved, false, false];
        yield 'throw' => [null, true, false];
    }

    /**
     * A failed attempt removes the old link, keeps the debt and lets the next ordinary fact try it.
     *
     * @param ?PageResendOutcome $outcome Result scripted at the port, or null for the real router
     * @param bool $throws Whether the port throws before entering the router
     * @param bool $failBuild Whether the real page builder fails
     */
    #[DataProvider('unsuccessfulDeletionAttempts')]
    public function testAnUnsuccessfulDeletionAttemptWaitsSilentlyForTheNextFact(
        ?PageResendOutcome $outcome,
        bool $throws,
        bool $failBuild,
    ): void {
        $port = new PageResourceScriptedPort(new PageResourceRouterPort($this->router));
        $port->resendOutcome = $outcome;
        $port->throwOnResend = $throws;
        $this->context->bindPageResender($port);
        $this->openCard('ak-overview', PageResourceBrowser::OVERVIEW, PageResourceBrowser::COUNTRY_ID, window: true);
        Hilos::$sr?->markPageDeliveryFailure('ak-overview');
        $this->fixturePage()->failBuild = $failBuild;
        $logged = file_get_contents($this->logFile);
        $this->context->record(SourceChange::dbDeleted(PageResourceBrowser::COUNTRIES, PageResourceBrowser::COUNTRY_ID));
        $this->context->record(SourceChange::dbDeleted(PageResourceBrowser::COUNTRIES, PageResourceBrowser::COUNTRY_ID));
        $this->context->record(SourceChange::rtUpdated(PageResourceBrowser::NOTES, '1', ['name' => 'Grace']));
        $this->context->recordSourceStaleness(PageResourceBrowser::NOTES, ['1']);
        $this->context->recordDatabaseBack();

        $this->assertSame([], $this->context->flushToSignalRouter());

        $this->assertSame([], $this->signalsByAcceptKey());
        $this->assertSame([[PageResourceBrowser::OVERVIEW, 'ak-overview', true]], $port->attempts);
        $this->assertSame([null], $port->resourcesAtAttempt);
        $this->assertNull(Hilos::$sr?->pageResource('ak-overview'));
        $this->assertTrue(Hilos::$sr?->hasPageDeliveryFailure('ak-overview'));
        $this->assertSame($logged, file_get_contents($this->logFile));
        $this->context->flushToSignalRouter();
        $this->assertCount(1, $port->attempts);
        $this->assertSame([], $this->signalsByAcceptKey());

        $port->resendOutcome = null;
        $port->throwOnResend = false;
        $this->fixturePage()->failBuild = false;
        $this->context->record(SourceChange::rtUpdated(PageResourceBrowser::NOTES, '1', ['name' => 'Lin']));
        $this->assertSame([], $this->context->flushToSignalRouter());

        $this->assertSame([
            [PageResourceBrowser::OVERVIEW, 'ak-overview', true],
            [PageResourceBrowser::OVERVIEW, 'ak-overview', false],
        ], $port->attempts);
        $this->assertWholeCard($this->signalsByAcceptKey()['ak-overview'] ?? [], PageResourceBrowser::OVERVIEW);
        $this->assertFalse(Hilos::$sr?->hasPageDeliveryFailure('ak-overview'));
        $this->assertSame(PageResourceBrowser::COUNTRY_ID, Hilos::$sr?->pageResource('ak-overview')?->idString);
        $this->assertSame($logged, file_get_contents($this->logFile));
    }

    public function testTheAuthorWithDebtKeepsItsAckWhileAnotherConnectionOfTheSamePersonTries(): void
    {
        $port = new PageResourceScriptedPort(new PageResourceRouterPort($this->router));
        $this->context->bindPageResender($port);
        foreach (['ak-initiator', 'ak-same-user'] as $acceptKey) {
            $this->openCard($acceptKey, PageResourceBrowser::OVERVIEW, PageResourceBrowser::COUNTRY_ID, window: true);
            Hilos::$sr?->markPageDeliveryFailure($acceptKey);
        }
        $this->queueAck('ak-initiator');
        $this->fixturePage()->resourceExists = false;
        $this->context->record(SourceChange::dbDeleted(
            PageResourceBrowser::COUNTRIES,
            PageResourceBrowser::COUNTRY_ID,
            [],
            'ak-initiator',
            self::REQUEST_ID,
        ));
        $this->context->record(SourceChange::rtUpdated(PageResourceBrowser::NOTES, '1', ['name' => 'Grace']));
        $this->context->recordDatabaseBack();

        $this->assertSame([], $this->context->flushToSignalRouter());

        $signals = $this->signalsByAcceptKey();
        $this->assertSame([[PageResourceBrowser::OVERVIEW, 'ak-same-user', true]], $port->attempts);
        $this->assertSame([SignalConstants::ACTION_SUCCESS], $this->namesOf($signals['ak-initiator'] ?? []));
        $ack = $signals['ak-initiator'][0]->data->data;
        $this->assertInstanceOf(PageActionSuccessSignalData::class, $ack);
        $this->assertSame(self::REQUEST_ID, $ack->requestId);
        $this->assertSame([SignalConstants::SUBSCRIPTION_PAGE_ERROR], $this->namesOf($signals['ak-same-user'] ?? []));
        $error = $signals['ak-same-user'][0]->data->data;
        $this->assertInstanceOf(PageSubscriptionErrorSignalData::class, $error);
        $this->assertSame(404, $error->httpCode);
        $this->assertNull($error->transitionMessage);
        foreach (['ak-initiator', 'ak-same-user'] as $acceptKey) {
            $this->assertNull(Hilos::$sr?->pageResource($acceptKey));
            $this->assertTrue(Hilos::$sr?->hasPageDeliveryFailure($acceptKey));
        }
    }

    public function testARecreatedRowWithTheSameCodeDoesNotReceiveTheOldDelete(): void
    {
        $this->openCard('ak-old', PageResourceBrowser::OVERVIEW, PageResourceBrowser::COUNTRY_ID);
        $this->openCard('ak-new', PageResourceBrowser::OVERVIEW, PageResourceBrowser::RECREATED_ID);
        $this->openWatch('ak-watch');
        $this->context->record(SourceChange::dbDeleted(
            PageResourceBrowser::COUNTRIES,
            PageResourceBrowser::COUNTRY_ID,
            ['code' => 'se'],
        ));

        $this->context->flushToSignalRouter();

        $signals = $this->signalsByAcceptKey();
        $this->assertDeletion($signals['ak-old'] ?? [], PageResourceBrowser::OVERVIEW);
        $this->assertSame([], $signals['ak-new'] ?? []);
        $this->assertNull(Hilos::$sr?->pageResource('ak-old'));
        $this->assertSame(PageResourceBrowser::RECREATED_ID, Hilos::$sr?->pageResource('ak-new')?->idString);
        $this->assertContains(SignalTypeConstants::TABLE_VIEWPORT_DELTA, $this->namesOf($signals['ak-watch'] ?? []));
    }

    public function testADeleteCollapsedByGroupingIsStillRefused(): void
    {
        $grouping = new PageResourceGroupingBrowser();
        $grouping->bindPageResender(new PageResourceRouterPort($this->router));
        Hilos::$browser = $grouping;
        $this->openCard('ak-overview', PageResourceBrowser::OVERVIEW, PageResourceBrowser::COUNTRY_ID);
        $grouping->record(SourceChange::dbDeleted(
            PageResourceBrowser::COUNTRIES,
            PageResourceBrowser::COUNTRY_ID,
            ['code' => 'se'],
        ));
        $grouping->record(SourceChange::dbCreated(
            PageResourceBrowser::COUNTRIES,
            PageResourceBrowser::COUNTRY_ID,
            ['id' => PageResourceBrowser::COUNTRY_ID, 'code' => 'se'],
        ));

        $grouping->flushToSignalRouter();

        $this->assertSame([TableMutationType::Update], $grouping->groupedMutations);
        $signals = $this->signalsByAcceptKey();
        $this->assertDeletion($signals['ak-overview'] ?? [], PageResourceBrowser::OVERVIEW);
    }

    public function testAnUnservedPageAndAThrowStayInsideOneSubscription(): void
    {
        $this->context->bindPageResender(new PageResourceScriptedPort(
            new PageResourceRouterPort($this->router),
            throwFor: 'ak-throw',
            unservedFor: 'ak-unserved',
        ));
        $this->openCard('ak-throw', PageResourceBrowser::OVERVIEW, PageResourceBrowser::COUNTRY_ID, window: true);
        $this->openCard('ak-unserved', PageResourceBrowser::NAMES, PageResourceBrowser::COUNTRY_ID, window: true);
        $this->openCard('ak-ok', PageResourceBrowser::OVERVIEW, PageResourceBrowser::COUNTRY_ID);
        $this->openList('ak-list');
        $this->context->record(SourceChange::dbDeleted(
            PageResourceBrowser::COUNTRIES,
            PageResourceBrowser::COUNTRY_ID,
        ));
        $this->context->record(SourceChange::rtUpdated(PageResourceBrowser::NOTES, '1', ['name' => 'Grace']));

        $contained = $this->context->flushToSignalRouter();

        $this->assertCount(2, $contained);
        $this->assertSame('deleted-page refusal failed', $contained[0]->failure->getMessage());
        $this->assertStringContainsString('ak-throw', $contained[0]->address);
        $this->assertStringContainsString('nobody serves here', $contained[1]->failure->getMessage());
        $this->assertStringContainsString('ak-unserved', $contained[1]->address);
        $signals = $this->signalsByAcceptKey();
        $this->assertDeliveryFailure($signals['ak-throw'] ?? [], PageResourceBrowser::OVERVIEW);
        $this->assertDeliveryFailure($signals['ak-unserved'] ?? [], PageResourceBrowser::NAMES);
        $this->assertDeletion($signals['ak-ok'] ?? [], PageResourceBrowser::OVERVIEW);
        $this->assertSame([SignalTypeConstants::PAGE_RESPONSE], $this->namesOf($signals['ak-list'] ?? []));
        $this->assertSame(
            PageResourceBrowser::COUNTRY_ID,
            Hilos::$sr?->pageResource('ak-throw')?->idString,
        );

        $this->context->record(SourceChange::rtUpdated(PageResourceBrowser::NOTES, '1', ['name' => 'Lin']));
        $this->assertSame([], $this->context->flushToSignalRouter());
        $again = $this->signalsByAcceptKey();
        $this->assertSame(SignalTypeConstants::PAGE_RESPONSE, $this->namesOf($again['ak-throw'] ?? [])[0] ?? null);
        $this->assertNotContains(SignalTypeConstants::TABLE_VIEWPORT_DELTA, $this->namesOf($again['ak-throw'] ?? []));
        $this->assertSame(SignalTypeConstants::PAGE_RESPONSE, $this->namesOf($again['ak-unserved'] ?? [])[0] ?? null);
        $this->assertSame([SignalTypeConstants::PAGE_RESPONSE], $this->namesOf($again['ak-list'] ?? []));
        $thrown = $again['ak-throw'][0]->data;
        $this->assertInstanceOf(WebSocketSignalData::class, $thrown);
        $this->assertInstanceOf(PageResponseSignalData::class, $thrown->data);
        $this->assertSame(PageResourceBrowser::OVERVIEW, $thrown->data->payload->data['own'] ?? null);
    }

    /**
     * @param list<SignalDTO> $signals Frames sent to the card's subscriber
     * @param string $ownLabel Current value the page's own part must carry
     */
    private function assertWholeCard(array $signals, string $ownLabel): void
    {
        $this->assertSame([SignalTypeConstants::PAGE_RESPONSE, SignalTypeConstants::TABLE_FACET_COUNTS], $this->namesOf($signals));
        $this->assertInstanceOf(WebSocketSignalData::class, $signals[0]->data);
        $response = $signals[0]->data->data;
        $this->assertInstanceOf(PageResponseSignalData::class, $response);
        $this->assertSame(PageResourceBrowser::OVERVIEW, $response->pageKey);
        $this->assertSame($ownLabel, $response->payload->data['own'] ?? null);
        $this->assertArrayHasKey(PageResourceBrowser::WINDOW, $response->payload->windows);
        $this->assertArrayHasKey(PageResourceBrowser::NOTE_TABLE, $response->payload->tables);
    }

    /** @return PageResourceFixturePage The card whose ordinary subscribe the tests exercise */
    private function fixturePage(): PageResourceFixturePage
    {
        $page = $this->pages->getPage(PageResourceBrowser::OVERVIEW);
        $this->assertInstanceOf(PageResourceFixturePage::class, $page);

        return $page;
    }

    /**
     * @param string $acceptKey Connection to subscribe
     * @param string $page Page key
     * @param string $countryId Primary id the page is about
     * @param bool $window Whether the connection holds the country window and its facets
     */
    private function openCard(string $acceptKey, string $page, string $countryId, bool $window = false): void
    {
        Hilos::$sr?->subscribeToPage(
            $page,
            new WebSocketPageSubscribeSignalDTO($acceptKey, $page, ['code' => 'se', 'id' => $countryId]),
        );
        Hilos::$sr?->bindPageResource($acceptKey, PageResource::db(PageResourceBrowser::COUNTRIES, $countryId));
        if ($window) {
            $this->holdWindow($acceptKey, $countryId);
        }
    }

    /**
     * @param string $acceptKey Connection subscribed to the list, which names no row
     */
    private function openList(string $acceptKey): void
    {
        Hilos::$sr?->subscribeToPage(
            PageResourceBrowser::LIST,
            new WebSocketPageSubscribeSignalDTO($acceptKey, PageResourceBrowser::LIST),
        );
    }

    /**
     * @param string $acceptKey Connection watching the country window without a page resource
     */
    private function openWatch(string $acceptKey): void
    {
        Hilos::$sr?->subscribeToPage(
            PageResourceBrowser::WATCH,
            new WebSocketPageSubscribeSignalDTO($acceptKey, PageResourceBrowser::WATCH),
        );
        $this->holdWindow($acceptKey, PageResourceBrowser::COUNTRY_ID);
    }

    /**
     * @param string $acceptKey Connection whose window holds the row
     * @param string $rowKey Row the window was given
     */
    private function holdWindow(string $acceptKey, string $rowKey): void
    {
        $viewport = new TableViewportSubscription(tableKey: PageResourceBrowser::WINDOW, limit: 10);
        $viewport->recordRow($rowKey, [
            PagePayload::rowKey => $rowKey,
            PagePayload::slots => [],
        ]);
        $viewport->recordTotal(1, true);
        Hilos::$sr?->setTableViewport($acceptKey, $viewport);
        Hilos::$sr?->setTableFacets($acceptKey, PageResourceBrowser::WINDOW, ['kind' => ['open']]);
    }

    /**
     * @param string $acceptKey Connection the acknowledgement is addressed to
     * @throws InvalidArgumentException When the action-success signal cannot be named
     */
    private function queueAck(string $acceptKey): void
    {
        Hilos::$sr?->queueSignal(
            signalSource: new SignalSource(SignalSource::AGENT, 'test'),
            signalType: new SignalType(SignalTypeConstants::WS_USER),
            signalName: new SignalName(SignalConstants::ACTION_SUCCESS),
            signalData: new WebSocketSignalData(
                data: new PageActionSuccessSignalData('country.delete', self::REQUEST_ID),
                targetAcceptKey: $acceptKey,
            ),
        );
    }

    /**
     * @return array<string, list<SignalDTO>> Queued signals grouped by accept key, oldest first
     */
    private function signalsByAcceptKey(): array
    {
        $grouped = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $this->assertInstanceOf(WebSocketSignalData::class, $signal->data);
            $grouped[$signal->data->targetAcceptKey][] = $signal;
        }

        return $grouped;
    }

    /**
     * @param list<SignalDTO> $signals Signals one connection was sent
     * @return list<string> Signal names, oldest first
     */
    private function namesOf(array $signals): array
    {
        return array_map(static fn (SignalDTO $signal): string => $signal->signalName->getName(), $signals);
    }

    /**
     * @param list<SignalDTO> $signals Signals one connection was sent
     * @param string $page Page the deletion sentence must name
     */
    private function assertDeletion(array $signals, string $page): void
    {
        $this->assertCount(1, $signals);
        $this->assertSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $signals[0]->signalName->getName());
        $this->assertInstanceOf(WebSocketSignalData::class, $signals[0]->data);
        $error = $signals[0]->data->data;
        $this->assertInstanceOf(PageSubscriptionErrorSignalData::class, $error);
        $this->assertSame($page, $error->page);
        $this->assertSame(404, $error->httpCode);
        $this->assertSame('not_found', $error->errorCode);
        $this->assertSame(PageErrorMessages::RESOURCE_DELETED_MESSAGE, $error->transitionMessage);
        $this->assertNotNull($error->pageBreadcrumb);
        $this->assertSame(
            PageSubscriptionErrorSignalData::forStatus($page, HttpConstants::HTTP_NOT_FOUND, 'not_found')->pageBreadcrumb,
            $error->pageBreadcrumb,
        );
    }

    /**
     * @param list<SignalDTO> $signals Signals one connection was sent
     * @param string $page Page the delivery failure must name
     */
    private function assertDeliveryFailure(array $signals, string $page): void
    {
        $this->assertCount(1, $signals);
        $this->assertInstanceOf(WebSocketSignalData::class, $signals[0]->data);
        $error = $signals[0]->data->data;
        $this->assertInstanceOf(PageSubscriptionErrorSignalData::class, $error);
        $this->assertSame($page, $error->page);
        $this->assertSame(500, $error->httpCode);
        $this->assertSame('internal_error', $error->errorCode);
        $this->assertNull($error->transitionMessage);
    }
}

/**
 * Browser context whose country cards name a row and whose list does not.
 *
 * The same user id sits behind several accept keys, so a refusal keyed by account
 * instead of by connection would hide the other tab.
 */
class PageResourceBrowser extends BrowserContext
{
    public const string COUNTRIES = 'pageResourceCountries';

    public const string NOTES = 'pageResourceNotes';

    public const string OVERVIEW = 'page_resource_country';

    public const string NAMES = 'page_resource_country_names';

    public const string LIST = 'page_resource_country_list';

    public const string WATCH = 'page_resource_country_watch';

    public const string WINDOW = 'pageResourceWindow';

    public const string NOTE_TABLE = 'pageResourceNotesTable';

    public const string COUNTRY_ID = '7';

    public const string OTHER_COUNTRY_ID = '9';

    public const string RECREATED_ID = '8';

    private const string SIGNAL = 'page_resource_signal';

    /** @var array<string, int> */
    public const array USERS = [
        'ak-overview' => 4,
        'ak-names' => 4,
        'ak-same-user' => 4,
        'ak-initiator' => 4,
        'ak-foreign' => 5,
        'ak-list' => 4,
        'ak-watch' => 6,
        'ak-old' => 4,
        'ak-new' => 4,
        'ak-throw' => 4,
        'ak-unserved' => 4,
        'ak-ok' => 4,
    ];

    public bool $failDelivery = false;

    /**
     * @param string $acceptKey Connection whose user is being read
     * @return ?int User id the fixture settled, or null for a guest
     */
    public function userIdOf(string $acceptKey): ?int
    {
        return $this->resolveConnectionIdentity($acceptKey)->userId;
    }

    /**
     * @param string $acceptKey Subscriber accept key
     * @return ConnectionIdentity Settled identity of the fixture's user map
     */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return ConnectionIdentity::resolved(self::USERS[$acceptKey] ?? null);
    }

    /**
     * @param string $page Page name from the subscription mirror
     * @return ?BrowserPageConfig Page metadata, or null when absent
     * @throws PageInternalErrorException When a page or source declaration is malformed
     */
    protected function resolveBrowserPageConfig(string $page): ?BrowserPageConfig
    {
        if ($this->failDelivery) {
            throw new LogicException('page resource delivery failed');
        }
        if (!in_array($page, [self::OVERVIEW, self::NAMES, self::LIST, self::WATCH], true)) {
            return null;
        }

        return BrowserPageConfig::fromArray([
            BrowserConfigKey::SIGNAL => self::SIGNAL,
        ]);
    }

    /**
     * @param string $page Page name from the subscription mirror
     * @return BrowserPageBindings Page table bindings
     */
    protected function resolveBrowserPageBindings(string $page): BrowserPageBindings
    {
        return match ($page) {
            self::OVERVIEW, self::NAMES => BrowserPageBindings::fromArray([
                self::WINDOW => [],
                self::NOTE_TABLE => [],
            ]),
            self::LIST => BrowserPageBindings::fromArray([self::NOTE_TABLE => []]),
            self::WATCH => BrowserPageBindings::fromArray([self::WINDOW => []]),
            default => BrowserPageBindings::empty(),
        };
    }

    /**
     * @param string $browserKey Browser table key
     * @return ?BrowserSourceConfig The notes list, or null for the viewport table
     */
    protected function resolveBrowserOnlyConfig(string $browserKey): ?BrowserSourceConfig
    {
        if ($browserKey !== self::NOTE_TABLE) {
            return null;
        }

        return BrowserSourceConfig::fromArray([
            BrowserTableConfigKey::ROWS => [[
                BrowserTableFieldKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::RT,
                    BrowserSourceKey::KEY => self::NOTES,
                ],
                BrowserTableFieldKey::ROW_KEY => 'id',
                BrowserTableFieldKey::FIELDS => ['id', 'name'],
            ]],
        ]);
    }
}

/**
 * Reads the mutation grouping left behind, so a delete folded into an update is still visible.
 */
final class PageResourceGroupingBrowser extends PageResourceBrowser
{
    /** @var list<TableMutationType> */
    public array $groupedMutations = [];

    /**
     * Records the mutation types grouping kept.
     */
    protected function groupSourceChanges(): void
    {
        parent::groupSourceChanges();
        foreach ($this->changes->all() as $change) {
            $this->groupedMutations[] = $change->mutationType;
        }
    }
}

/**
 * Country window: a delete or a clear of the country collection removes the held row.
 */
final class PageResourceWindowTable extends TableDefinition implements SelfSnapshotTable
{
    /**
     * @param SourceChange $change Source change to turn into a row mutation
     * @return ?TableRowMutationDTO A delete of the changed id, or of the held country when the collection was cleared
     */
    public function buildMutationForSourceEvent(SourceChange $change): ?TableRowMutationDTO
    {
        if (!$change->isDb() || $change->sourceKey !== PageResourceBrowser::COUNTRIES) {
            return null;
        }
        if ($change->mutationType !== TableMutationType::Delete && $change->mutationType !== TableMutationType::Clear) {
            return null;
        }

        $rowKey = $change->sourceId !== '' ? $change->sourceId : PageResourceBrowser::COUNTRY_ID;

        return new TableRowMutationDTO(TableMutationType::Delete, $rowKey);
    }

    /**
     * @param TableQueryDTO $query Window query parameters
     * @return TableSnapshotDTO Windowed snapshot of the held country
     */
    protected function query(TableQueryDTO $query): TableSnapshotDTO
    {
        return $this->filterInMemory([['id' => PageResourceBrowser::COUNTRY_ID]], $query);
    }

    /**
     * @param AbstractTableRow $row Self-snapshot row
     * @return array{rowKey: int|string, sources: array<string, mixed>} Internal browser-row envelope
     * @throws TableRowKeyMissingException When the row is a placeholder and carries no key
     */
    public function browserRow(AbstractTableRow $row): array
    {
        return [
            BrowserPageSignalData::rowKey => $row->requireRowKey(),
            BrowserPageSignalData::sources => [PageResourceBrowser::WINDOW => $row->toArray()],
        ];
    }

    /**
     * @param TableQueryDTO $query Window query the counts are beside
     * @param array<string, list<int|float|string|bool>> $wanted Options to count, by filter key
     * @return array<string, array{any: TableFacetCountDTO, options: array<array-key, TableFacetCountDTO>}> One exact count per asked option
     */
    public function facetCounts(TableQueryDTO $query, array $wanted): ?array
    {
        $counts = [];
        foreach ($wanted as $filter => $options) {
            $optionCounts = [];
            foreach ($options as $option) {
                $optionCounts[$option] = new TableFacetCountDTO(1, true);
            }
            $counts[$filter] = [
                'any' => new TableFacetCountDTO(1, true),
                'options' => $optionCounts,
            ];
        }

        return $counts;
    }
}

/**
 * Registers the country window.
 */
final class PageResourceTableContext extends TableContext
{
    public function configure(): void
    {
        $this->register(PageResourceBrowser::WINDOW, new PageResourceWindowTable());
    }
}

/**
 * Hands the browser context the page router's own re-send and deletion refusal.
 *
 * The router answers both, and it is not itself the {@see PageResender} the context binds.
 */
final class PageResourceRouterPort implements PageResender
{
    /**
     * @param PageSignalRouter $router Router that forms the refusal frame
     */
    public function __construct(private readonly PageSignalRouter $router)
    {
    }

    /**
     * @param string $page Page the subscription stands on
     * @param string $acceptKey Connection the page is owed to
     * @param array<string, mixed> $params Route params of the subscription
     * @param bool $reportRefusal Whether this deletion attempt may report its current domain refusal
     * @return PageResendOutcome What the router answered
     * @throws InvalidArgumentException When a frame of the answer cannot be named
     */
    public function resendPage(string $page, string $acceptKey, array $params, bool $reportRefusal = false): PageResendOutcome
    {
        return $this->router->resendPage($page, $acceptKey, $params, $reportRefusal);
    }

    /**
     * @param string $page Page the subscription stands on
     * @param string $acceptKey Connection the refusal is addressed to
     * @return PageResendOutcome What the router answered
     * @throws InvalidArgumentException When the subscription-error signal cannot be named
     */
    public function refuseDeletedResource(string $page, string $acceptKey): PageResendOutcome
    {
        return $this->router->refuseDeletedResource($page, $acceptKey);
    }

    /**
     * @param string $page Page the subscription stands on
     * @param string $acceptKey Connection the move is addressed to
     * @param array<string, string> $targetParams Every route param of the new address
     * @return PageResendOutcome What the router answered
     * @throws InvalidArgumentException When the page-moved signal cannot be named
     */
    public function moveRenamedResource(string $page, string $acceptKey, array $targetParams): PageResendOutcome
    {
        return $this->router->moveRenamedResource($page, $acceptKey, $targetParams);
    }
}

/**
 * The router port, with two connections scripted to miss.
 */
final class PageResourceScriptedPort implements PageResender
{
    /** @var list<array{string, string, bool}> Full attempts with their refusal permission */
    public array $attempts = [];

    /** @var list<?PageResource> Resource binding at the entrance of each attempt */
    public array $resourcesAtAttempt = [];

    public ?PageResendOutcome $resendOutcome = null;

    public bool $throwOnResend = false;

    /**
     * @param PageResender $inner Port that refuses every other connection
     * @param string $throwFor Accept key whose refusal throws
     * @param string $unservedFor Accept key whose refusal is unserved
     */
    public function __construct(
        private readonly PageResender $inner,
        private readonly string $throwFor = '',
        private readonly string $unservedFor = '',
    ) {
    }

    /**
     * @param string $page Page the subscription stands on
     * @param string $acceptKey Connection the page is owed to
     * @param array<string, mixed> $params Route params of the subscription
     * @param bool $reportRefusal Whether this deletion attempt may report its current domain refusal
     * @return PageResendOutcome What the inner port answered
     * @throws InvalidArgumentException When a frame of the answer cannot be named
     */
    public function resendPage(string $page, string $acceptKey, array $params, bool $reportRefusal = false): PageResendOutcome
    {
        $this->attempts[] = [$page, $acceptKey, $reportRefusal];
        $this->resourcesAtAttempt[] = Hilos::$sr?->pageResource($acceptKey);
        if ($this->throwOnResend) {
            throw new LogicException('page resource resend failed');
        }
        if ($this->resendOutcome !== null) {
            return $this->resendOutcome;
        }

        return $this->inner->resendPage($page, $acceptKey, $params, $reportRefusal);
    }

    /**
     * @param string $page Page the subscription stands on
     * @param string $acceptKey Connection the refusal is addressed to
     * @return PageResendOutcome What the inner port answered, or Unserved for the scripted connection
     * @throws LogicException When the scripted connection is the one whose refusal fails
     * @throws InvalidArgumentException When the subscription-error signal cannot be named
     */
    public function refuseDeletedResource(string $page, string $acceptKey): PageResendOutcome
    {
        if ($acceptKey === $this->throwFor) {
            throw new LogicException('deleted-page refusal failed');
        }
        if ($acceptKey === $this->unservedFor) {
            return PageResendOutcome::Unserved;
        }

        return $this->inner->refuseDeletedResource($page, $acceptKey);
    }

    /**
     * @param string $page Page the subscription stands on
     * @param string $acceptKey Connection the move is addressed to
     * @param array<string, string> $targetParams Every route param of the new address
     * @return PageResendOutcome What the inner port answered, or Unserved for the scripted connection
     * @throws LogicException When the scripted connection is the one whose move fails
     * @throws InvalidArgumentException When the page-moved signal cannot be named
     */
    public function moveRenamedResource(string $page, string $acceptKey, array $targetParams): PageResendOutcome
    {
        if ($acceptKey === $this->throwFor) {
            throw new LogicException('renamed-page move failed');
        }
        if ($acceptKey === $this->unservedFor) {
            return PageResendOutcome::Unserved;
        }

        return $this->inner->moveRenamedResource($page, $acceptKey, $targetParams);
    }
}

/**
 * One country card. The page key is the only thing the four fixtures differ by.
 */
class PageResourceFixturePage extends AbstractPage
{
    public const string PAGE = PageResourceBrowser::OVERVIEW;

    public bool $resourceExists = true;

    public bool $failBuild = false;

    public ?PageSubscriptionException $afterResponseFailure = null;

    public ?string $ownLabel = null;

    public int $resourceAttempts = 0;

    /**
     * @param string $acceptKey Subscribing connection
     * @param PageRouteParams $params Route parameters identifying the row
     * @return ?PageResource Current card resource, or null for a list or watch
     */
    protected function resolvePageResource(string $acceptKey, PageRouteParams $params): ?PageResource
    {
        $this->resourceAttempts++;
        if (!$this->resourceExists) {
            throw new PageResourceNotFoundException();
        }
        if (static::PAGE === PageResourceBrowser::LIST || static::PAGE === PageResourceBrowser::WATCH) {
            return null;
        }

        return PageResource::db(PageResourceBrowser::COUNTRIES, $params->getString('id') ?? PageResourceBrowser::COUNTRY_ID);
    }

    /**
     * @param string $acceptKey WebSocket accept key of the subscribing connection
     * @param PageRouteParams $params Route params from the page subscription
     * @return PagePayload The page's own part, so a full re-send is distinguishable from a delta
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): ?PagePayload
    {
        if ($this->failBuild) {
            throw new LogicException('page resource payload failed');
        }

        return new PagePayload(data: ['own' => $this->ownLabel ?? static::PAGE]);
    }

    /**
     * @param string $acceptKey Subscribing connection (unused)
     * @param PageRouteParams $params Route parameters (unused)
     */
    protected function onSubscribeAfterResponse(string $acceptKey, PageRouteParams $params): void
    {
        if ($this->afterResponseFailure !== null) {
            throw $this->afterResponseFailure;
        }
    }
}

/**
 * The names tab of the same country.
 */
final class PageResourceNamesPage extends PageResourceFixturePage
{
    public const string PAGE = PageResourceBrowser::NAMES;
}

/**
 * The country list, which names no row.
 */
final class PageResourceListPage extends PageResourceFixturePage
{
    public const string PAGE = PageResourceBrowser::LIST;
}

/**
 * A window with no page resource.
 */
final class PageResourceWatchPage extends PageResourceFixturePage
{
    public const string PAGE = PageResourceBrowser::WATCH;
}

/**
 * @extends AbstractPageFactory<PageResourceAgent>
 */
final class PageResourcePageFactory extends AbstractPageFactory
{
    /**
     * @param string $pageName Page name
     * @return AbstractPage Fixture page
     * @throws PageNotFoundException When an unexpected page is requested
     */
    protected function createPage(string $pageName): AbstractPage
    {
        return match ($pageName) {
            PageResourceBrowser::OVERVIEW => new PageResourceFixturePage($this->agent),
            PageResourceBrowser::NAMES => new PageResourceNamesPage($this->agent),
            PageResourceBrowser::LIST => new PageResourceListPage($this->agent),
            PageResourceBrowser::WATCH => new PageResourceWatchPage($this->agent),
            default => throw new PageNotFoundException($pageName),
        };
    }

    /**
     * @param string $pageName Page name
     * @return bool Whether this is one of the fixture pages
     */
    public function hasPage(string $pageName): bool
    {
        return in_array($pageName, [
            PageResourceBrowser::OVERVIEW,
            PageResourceBrowser::NAMES,
            PageResourceBrowser::LIST,
            PageResourceBrowser::WATCH,
        ], true);
    }
}

/**
 * Agent the fixture pages belong to.
 */
final class PageResourceAgent implements PageAgentInterface
{
    /**
     * @return string Agent id
     */
    public function getId(): string
    {
        return 'page-resource-test-agent';
    }

    /**
     * @return SignalSourceInterface Signal source for page helpers
     */
    public function getAgentSignalSource(): SignalSourceInterface
    {
        return new SignalSource(SignalSource::AGENT, 'test');
    }
}

/**
 * Runtime notes the list and the cards draw beside the country.
 */
final class PageResourceRtContext extends RtContext
{
    public function configure(): void
    {
        $this->_stateCollections[PageResourceBrowser::NOTES] = PageResourceNoteStates::init();
        $this->setRepresent(PageResourceBrowser::NOTES, PageResourceNoteCollection::class);
    }

    /**
     * @param PageResourceNoteState $row Row to add to the collection
     */
    public function addRow(PageResourceNoteState $row): void
    {
        $this->_stateCollections[PageResourceBrowser::NOTES]->add($row);
    }
}

final class PageResourceNoteStates extends RtStates
{
    public const string STATE_CLASS = PageResourceNoteState::class;
}

final class PageResourceNoteState extends RtState
{
    private function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {
        parent::__construct();
    }

    /**
     * @param string $id Row key
     * @param string $name Row label
     * @return self Row state
     */
    public static function create(string $id, string $name): self
    {
        return new self($id, $name);
    }

    /**
     * @return string Row key
     */
    public function getId(): string
    {
        return $this->id;
    }

    /**
     * @param array<string, mixed> $row Raw row
     * @return static Row state
     */
    public static function fromRow(array $row): static
    {
        return new static((string) $row['id'], (string) $row['name']);
    }

    /**
     * @return array<string, mixed> Row payload
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name];
    }
}

final class PageResourceNoteCollection extends RtCollection
{
    /**
     * @param RtState $state Backing state
     * @return RtItem View item over the state
     */
    protected function createRtItem(RtState $state): RtItem
    {
        return new PageResourceNoteItem($state);
    }
}

final class PageResourceNoteItem extends RtItem
{
    /**
     * @param string $name Field name
     * @return mixed Field value
     */
    public function __get(string $name): mixed
    {
        $data = $this->toArray();

        return $data[$name] ?? parent::__get($name);
    }

    /**
     * @return array<string, mixed> Row payload
     */
    public function toArray(): array
    {
        return $this->getState()->toArray();
    }
}

/**
 * Catalog fixture placing both country cards under a list of their own, the country an entity,
 * so a deletion refusal and an ordinary 404 of the same card have a trail to compare.
 */
final class PageResourceCatalog implements PageCatalogProviderInterface
{
    /**
     * @return array<string, array{
     *     label: string, lead: string, parent?: string,
     *     breadcrumb?: string, entity?: bool, pageHead?: bool
     * }> Pages of the fixture project
     */
    public static function pages(): array
    {
        return [
            PageResourceBrowser::LIST => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Countries',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Every country of the fixture.',
            ],
            PageResourceBrowser::OVERVIEW => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Country',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'One country.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => PageResourceBrowser::LIST,
                PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            ],
            PageResourceBrowser::NAMES => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Country names',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'How this country is named.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => PageResourceBrowser::OVERVIEW,
                PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Names',
            ],
        ];
    }

    /**
     * @return list<array{title: string, description: string, items: list<string>}> No dashboard sections
     */
    public static function dashboardSections(): array
    {
        return [];
    }
}

/** Facade binding the fixture catalog beside the page resource browser. */
abstract class PageResourceHilos extends Hilos
{
    protected const string PAGE_CATALOG = PageResourceCatalog::class;
}
