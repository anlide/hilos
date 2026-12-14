<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Hilos;
use Hilos\Pages\I18n\Details\AbstractHilosI18nActionPage;
use Hilos\Pages\I18n\Details\AbstractHilosI18nGroupPage;
use Hilos\Pages\I18n\Details\AbstractHilosI18nUiPagePage;
use Hilos\Pages\I18n\Lists\AbstractHilosI18nActionsListPage;
use Hilos\Pages\I18n\Lists\AbstractHilosI18nEmailsListPage;
use Hilos\Pages\I18n\Lists\AbstractHilosI18nEntitiesListPage;
use Hilos\Pages\I18n\Lists\AbstractHilosI18nGroupsListPage;
use Hilos\Pages\I18n\Lists\AbstractHilosI18nUiPagesListPage;
use Hilos\Pages\I18n\Translate\AbstractHilosI18nTranslateActionErrorPage;
use Hilos\Pages\I18n\Translate\AbstractHilosI18nTranslateEmailPage;
use Hilos\Pages\I18n\Translate\AbstractHilosI18nTranslateEntityPage;
use Hilos\Pages\I18n\Translate\AbstractHilosI18nTranslateGroupItemPage;
use Hilos\Pages\I18n\Translate\AbstractHilosI18nTranslateGroupScreenPage;
use Hilos\Pages\I18n\Translate\AbstractHilosI18nTranslateUiPageItemPage;
use Hilos\Pages\I18n\Translate\AbstractHilosI18nTranslateUiPageScreenPage;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HilosI18nCatalogPagesWireContractTest extends TestCase
{
    private ?SignalRouter $previousRouter;
    private ?BrowserContext $previousBrowser;
    private ?RtContext $previousRt;

    /** @var class-string<Hilos> Facade bound before the test */
    private string $previousFacade;

    /** @return iterable<string, array{string, string, array<string, string>}> Sample, page key and subscription params */
    public static function pages(): iterable
    {
        yield 'actions' => ['page/hilos_i18n_actions.json', CatalogWireActionsListPage::PAGE, []];
        yield 'emails' => ['page/hilos_i18n_emails.json', CatalogWireEmailsListPage::PAGE, []];
        yield 'entities' => ['page/hilos_i18n_entities.json', CatalogWireEntitiesListPage::PAGE, []];
        yield 'groups' => ['page/hilos_i18n_groups.json', CatalogWireGroupsListPage::PAGE, []];
        yield 'ui_pages' => ['page/hilos_i18n_ui_pages.json', CatalogWireUiPagesListPage::PAGE, []];
        yield 'action' => [
            'page/hilos_i18n_action.json',
            CatalogWireActionPage::PAGE,
            ['actionId' => 'publish'],
        ];
        yield 'group' => [
            'page/hilos_i18n_group.json',
            CatalogWireGroupPage::PAGE,
            ['groupId' => 'navigation'],
        ];
        yield 'ui_page' => [
            'page/hilos_i18n_ui_page.json',
            CatalogWireUiPagePage::PAGE,
            ['uiPageId' => 'profile'],
        ];
        yield 'translate_action_error' => [
            'page/hilos_i18n_translate_action_error.json',
            CatalogWireTranslateActionErrorPage::PAGE,
            ['actionId' => 'publish', 'errorId' => 'missing-title'],
        ];
        yield 'translate_email' => [
            'page/hilos_i18n_translate_email.json',
            CatalogWireTranslateEmailPage::PAGE,
            ['emailId' => 'welcome'],
        ];
        yield 'translate_entity' => [
            'page/hilos_i18n_translate_entity.json',
            CatalogWireTranslateEntityPage::PAGE,
            ['entityId' => 'article'],
        ];
        yield 'translate_group' => [
            'page/hilos_i18n_translate_group.json',
            CatalogWireTranslateGroupScreenPage::PAGE,
            ['groupId' => 'navigation'],
        ];
        yield 'translate_group_item' => [
            'page/hilos_i18n_translate_group_item.json',
            CatalogWireTranslateGroupItemPage::PAGE,
            ['groupId' => 'navigation', 'itemId' => 'back'],
        ];
        yield 'translate_ui_page' => [
            'page/hilos_i18n_translate_ui_page.json',
            CatalogWireTranslateUiPageScreenPage::PAGE,
            ['uiPageId' => 'profile'],
        ];
        yield 'translate_ui_page_item' => [
            'page/hilos_i18n_translate_ui_page_item.json',
            CatalogWireTranslateUiPageItemPage::PAGE,
            ['uiPageId' => 'profile', 'itemId' => 'title'],
        ];
    }

    /**
     * @param string $sample Sample address of the page's full response
     * @param string $page Page registered in the fixture facade
     * @param array<string, string> $params Route params of the admin subscription
     */
    #[DataProvider('pages')]
    public function testSendsThePageAnswerOfItsWireContractSample(string $sample, string $page, array $params): void
    {
        WireContract::read($sample)->prove([
            'admin' => function (WireContractCase $case) use ($page, $params): void {
                $case->assertSent(WireContractServer::frame($this->pageAnswerFrame($page, new PageRouteParams($params))));
            },
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousRt = Hilos::$rt;
        $this->previousFacade = Hilos::appClass();
        Hilos::$sr = new CatalogWirePageRouter();
        Hilos::$rt = null;
        CatalogWirePageHilos::initBrowser(new IdentityTestBrowser(1, true));
    }

    protected function tearDown(): void
    {
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt = $this->previousRt;
        $this->previousFacade::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }

        parent::tearDown();
    }

    /**
     * @param string $page Page registered in the fixture facade
     * @param PageRouteParams $params Route params of the admin subscription
     * @return SignalDTO The queued response addressed to the subscriber
     */
    private function pageAnswerFrame(string $page, PageRouteParams $params): SignalDTO
    {
        $acceptKey = 'catalog-page-reader';
        $pageClass = CatalogWirePageHilos::PAGES[$page];
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('catalog-page-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, $pageClass::SUBSCRIPTION_AGENT_TYPE));

        new $pageClass($agent)->onSubscribe($acceptKey, $params);

        $answer = null;
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() !== SignalTypeConstants::PAGE_RESPONSE) {
                continue;
            }

            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertSame($acceptKey, $signal->data->targetAcceptKey);
            self::assertNull($answer, 'The subscription must answer with a single page response.');
            $answer = $signal;
        }

        self::assertNotNull($answer);

        return $answer;
    }
}

/** Test-only registrations over the framework's built-in page catalog. */
abstract class CatalogWirePageHilos extends Hilos
{
    public const array PAGES = [
        CatalogWireActionsListPage::PAGE => CatalogWireActionsListPage::class,
        CatalogWireEmailsListPage::PAGE => CatalogWireEmailsListPage::class,
        CatalogWireEntitiesListPage::PAGE => CatalogWireEntitiesListPage::class,
        CatalogWireGroupsListPage::PAGE => CatalogWireGroupsListPage::class,
        CatalogWireUiPagesListPage::PAGE => CatalogWireUiPagesListPage::class,
        CatalogWireActionPage::PAGE => CatalogWireActionPage::class,
        CatalogWireGroupPage::PAGE => CatalogWireGroupPage::class,
        CatalogWireUiPagePage::PAGE => CatalogWireUiPagePage::class,
        CatalogWireTranslateActionErrorPage::PAGE => CatalogWireTranslateActionErrorPage::class,
        CatalogWireTranslateEmailPage::PAGE => CatalogWireTranslateEmailPage::class,
        CatalogWireTranslateEntityPage::PAGE => CatalogWireTranslateEntityPage::class,
        CatalogWireTranslateGroupScreenPage::PAGE => CatalogWireTranslateGroupScreenPage::class,
        CatalogWireTranslateGroupItemPage::PAGE => CatalogWireTranslateGroupItemPage::class,
        CatalogWireTranslateUiPageScreenPage::PAGE => CatalogWireTranslateUiPageScreenPage::class,
        CatalogWireTranslateUiPageItemPage::PAGE => CatalogWireTranslateUiPageItemPage::class,
    ];
}

final class CatalogWirePageRouter extends SignalRouter
{
    /** @return class-string<Hilos> Facade supplying the fixture's served page routes */
    protected function hilosClass(): string
    {
        return CatalogWirePageHilos::class;
    }
}

final class CatalogWireActionsListPage extends AbstractHilosI18nActionsListPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class CatalogWireEmailsListPage extends AbstractHilosI18nEmailsListPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class CatalogWireEntitiesListPage extends AbstractHilosI18nEntitiesListPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class CatalogWireGroupsListPage extends AbstractHilosI18nGroupsListPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class CatalogWireUiPagesListPage extends AbstractHilosI18nUiPagesListPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class CatalogWireActionPage extends AbstractHilosI18nActionPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class CatalogWireGroupPage extends AbstractHilosI18nGroupPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class CatalogWireUiPagePage extends AbstractHilosI18nUiPagePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class CatalogWireTranslateActionErrorPage extends AbstractHilosI18nTranslateActionErrorPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class CatalogWireTranslateEmailPage extends AbstractHilosI18nTranslateEmailPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class CatalogWireTranslateEntityPage extends AbstractHilosI18nTranslateEntityPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class CatalogWireTranslateGroupScreenPage extends AbstractHilosI18nTranslateGroupScreenPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class CatalogWireTranslateGroupItemPage extends AbstractHilosI18nTranslateGroupItemPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class CatalogWireTranslateUiPageScreenPage extends AbstractHilosI18nTranslateUiPageScreenPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class CatalogWireTranslateUiPageItemPage extends AbstractHilosI18nTranslateUiPageItemPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}
