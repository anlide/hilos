<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Database\Database;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Notification\Delivery\ChannelSettingsCatalog;
use Hilos\Pages\AbstractHilosProfileNotificationsPage;
use Hilos\Pages\AbstractHilosProfileSignInPage;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\Integrations\ServiceKey\ServiceKeyTestMailRegistry;

#[IntegrationTest]
final class HilosProfileNotificationsWireContractTest extends ProfileNotificationsWireEnvironment
{
    private const string ACCEPT_KEY = 'profile-notifications-reader';

    public function testProfileNotificationsWireContract(): void
    {
        $addressed = Hilos::$db->users->actions->createWithName('Alex')->id;
        $unaddressed = Hilos::$db->users->actions->createWithName('Sam')->id;
        self::assertNotNull($addressed);
        self::assertNotNull($unaddressed);
        Database::sql(
            'INSERT INTO hilos_identity (user_id, type, identifier, verified, created_at, updated_at) VALUES (?, ?, ?, 1, 0, 0)',
            [$addressed, IdentityType::MAGIC_LINK, 'person@example.test'],
        );

        WireContract::read('page/hilos_profile_notifications.json')->prove([
            'with-email' => fn (WireContractCase $case) => $this->assertPageAnswer($case, $addressed),
            'without-email' => fn (WireContractCase $case) => $this->assertPageAnswer($case, $unaddressed),
        ]);
    }

    /**
     * @param WireContractCase $case Expected page response
     * @param int $userId Person behind the subscribing connection
     */
    private function assertPageAnswer(WireContractCase $case, int $userId): void
    {
        Hilos::$sr = new class extends SignalRouter {
            /** @return class-string<Hilos> Project serving notifications and sign-in */
            protected function hilosClass(): string
            {
                return ProfileNotificationsWireApp::class;
            }
        };
        ProfileNotificationsWireApp::initBrowser(new IdentityTestBrowser($userId, false));
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('profile-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));
        $page = new HilosPageFactory($agent, ProfileNotificationsWireApp::class)->getPage(ProfileNotificationsWirePage::PAGE);
        self::assertInstanceOf(ProfileNotificationsWirePage::class, $page);
        $page->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $signal->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
        $case->assertSent(WireContractServer::frame($signal));
    }
}

/** Adds the profile's notification, identity, and second-factor sources before rollback starts. */
abstract class ProfileNotificationsWireEnvironment extends FrameworkRollbackIntegrationTestCase
{
    private const array TABLES = [
        'hilos_identity',
        'hilos_notification_preference',
        'hilos_account_merge_fence',
        'hilos_second_factor',
        'hilos_second_factor_backup_code',
        'hilos_second_factor_reset',
        'hilos_second_factor_setting',
    ];

    /** @var class-string<Hilos> Facade bound before the case */
    private string $previousFacade = Hilos::class;
    private ?BrowserContext $previousBrowser = null;
    private ?SettingsAccessor $previousSettings = null;
    /** @var list<string> Tables created outside the rollback scope */
    private array $createdTables = [];

    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousFacade = Hilos::appClass();
        $this->previousBrowser = Hilos::$browser;
        $this->previousSettings = Hilos::$setting;
        parent::prepareIntegrationEnvironment();

        foreach (self::TABLES as $table) {
            self::runStub("create_{$table}");
            $this->createdTables[] = $table;
        }
        Schema::reset();
        Schema::initialize();
        Hilos::$setting = new SettingsAccessor(ChannelSettingsCatalog::class);
    }

    protected function setUpInTransaction(): void
    {
        ProfileNotificationsWireApp::initBrowser(new IdentityTestBrowser(null, false));
        Hilos::$db->settings->actions->add(new MailDeliveryChannel()->enabledSettingKey(), true, Hilos::$setting->catalog());
    }

    protected function releaseIntegrationEnvironment(): void
    {
        try {
            foreach (array_reverse($this->createdTables) as $table) {
                self::runStub("create_{$table}_down");
            }
        } finally {
            $this->createdTables = [];
            try {
                parent::releaseIntegrationEnvironment();
            } finally {
                Hilos::$setting = $this->previousSettings;
                $this->previousFacade::initBrowser($this->previousBrowser);
                if ($this->previousBrowser === null) {
                    Hilos::resetBrowser();
                }
            }
        }
    }

    /** @param string $name Migration stub, without the file extension */
    private static function runStub(string $name): void
    {
        Database::sqlRun((string)file_get_contents(dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/{$name}.sql"));
    }
}

abstract class ProfileNotificationsWireApp extends Hilos
{
    public const array PAGES = [
        ProfileNotificationsWirePage::PAGE => ProfileNotificationsWirePage::class,
        ProfileNotificationsWireSignInPage::PAGE => ProfileNotificationsWireSignInPage::class,
    ];

    protected const string NOTIFICATION_CHANNEL_REGISTRY = ServiceKeyTestMailRegistry::class;
}

final class ProfileNotificationsWirePage extends AbstractHilosProfileNotificationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ProfileNotificationsWireSignInPage extends AbstractHilosProfileSignInPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}
