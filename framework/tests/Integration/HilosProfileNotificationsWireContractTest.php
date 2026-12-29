<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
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
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\Integrations\ServiceKey\ServiceKeyTestMailRegistry;

/** Adds the profile's notification, identity, and second-factor sources before rollback starts. */
abstract class ProfileNotificationsWireEnvironment extends StubTablesRollbackEnvironment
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

    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousFacade = Hilos::appClass();
        $this->previousBrowser = Hilos::$browser;
        $this->previousSettings = Hilos::$setting;
        parent::prepareIntegrationEnvironment();

        $this->createStubTables(...self::TABLES);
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

#[IntegrationTest]
final class HilosProfileNotificationsWireContractTest extends ProfileNotificationsWireEnvironment
{
    use ProfilePageWireAnswer;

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
        $this->assertProfilePageAnswer(
            $case,
            ProfileNotificationsWireApp::class,
            $userId,
            self::ACCEPT_KEY,
            static function (PageAgentInterface $agent): ProfileNotificationsWirePage {
                $page = new HilosPageFactory($agent, ProfileNotificationsWireApp::class)->getPage(ProfileNotificationsWirePage::PAGE);
                self::assertInstanceOf(ProfileNotificationsWirePage::class, $page);

                return $page;
            },
        );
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
    public const array SUBSCRIPTION_AGENT_INDEX = [];
}

final class ProfileNotificationsWireSignInPage extends AbstractHilosProfileSignInPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
    public const array SUBSCRIPTION_AGENT_INDEX = [];
}
