<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\SecondFactor\Totp;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Notification\Delivery\AbstractDeliveryChannel;
use Hilos\Notification\Delivery\ChannelSettingsCatalog;
use Hilos\Notification\Delivery\DeliveryChannelRegistry;
use Hilos\Notification\Delivery\DeliveryChannelSettings;
use Hilos\Pages\AbstractHilosProfileDevicesPage;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Pages\AbstractHilosProfileSessionsPage;
use Hilos\Push\Delivery\PushDeliveryChannel;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;

/** Mounts the profile projection's framework tables before the rollback scope starts. */
abstract class ProfileSessionPagesWireEnvironment extends StubTablesRollbackEnvironment
{
    protected const string PROFILE_WRITER = 'profile-wire-test';

    private const array TABLES = [
        'hilos_identity',
        'hilos_notification_preference',
        'hilos_push_subscription',
        'hilos_account_merge_fence',
        'hilos_second_factor',
        'hilos_second_factor_backup_code',
        'hilos_second_factor_reset',
        'hilos_second_factor_setting',
    ];

    /** @var class-string<Hilos> Project facade bound before the case */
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
        foreach ([HilosDbContext::secondFactors, HilosDbContext::secondFactorBackupCodes, HilosDbContext::pushSubscriptions] as $collection) {
            TruthSourceRegistry::register($collection, TruthSourceKeys::all(), self::PROFILE_WRITER);
        }
    }

    protected function releaseIntegrationEnvironment(): void
    {
        try {
            TruthSourceRegistry::unregisterAgent(self::PROFILE_WRITER);
        } finally {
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

}

#[IntegrationTest]
final class HilosProfileSessionPagesWireContractTest extends ProfileSessionPagesWireEnvironment
{
    use ProfilePageWireAnswer;

    private const string ACCEPT_KEY = 'profile-reader';

    private int $withoutFactor;
    private int $withFactor;

    public function testSendsTheProfileSessionsPageAnswer(): void
    {
        WireContract::read('page/hilos_profile_sessions.json')->prove([
            'without-factor' => fn (WireContractCase $case) => $this->assertPageAnswer($case, ProfileSessionsWirePage::class, $this->withoutFactor),
            'with-factor' => fn (WireContractCase $case) => $this->assertPageAnswer($case, ProfileSessionsWirePage::class, $this->withFactor),
        ]);
    }

    public function testSendsTheProfileDevicesPageAnswer(): void
    {
        WireContract::read('page/hilos_profile_devices.json')->prove([
            'without-factor' => fn (WireContractCase $case) => $this->assertPageAnswer($case, ProfileDevicesWirePage::class, $this->withoutFactor),
            'with-factor' => fn (WireContractCase $case) => $this->assertPageAnswer($case, ProfileDevicesWirePage::class, $this->withFactor),
        ]);
    }

    /**
     * Enables push with its public key and stores two people: one with a push device, the other with an
     * enrolled authenticator and a backup code.
     */
    protected function setUpInTransaction(): void
    {
        ProfileSessionPagesWireApp::initBrowser(new IdentityTestBrowser(null, false));
        Hilos::$db->settings->actions->add(new PushDeliveryChannel()->enabledSettingKey(), true, Hilos::$setting->catalog());
        Hilos::$db->settings->actions->add(
            DeliveryChannelSettings::fieldKey(PushDeliveryChannel::NAME, PushDeliveryChannel::FIELD_VAPID_PUBLIC),
            'profile-devices-vapid-public',
            Hilos::$setting->catalog(),
        );
        $withoutFactor = Hilos::$db->users->actions->createWithName('Alex')->id;
        $withFactor = Hilos::$db->users->actions->createWithName('Sam')->id;
        self::assertNotNull($withoutFactor);
        self::assertNotNull($withFactor);
        $this->withoutFactor = $withoutFactor;
        $this->withFactor = $withFactor;

        ExecutionContext::run(new ExecutionFrame(agentId: self::PROFILE_WRITER), static function () use ($withoutFactor, $withFactor): void {
            Hilos::$db->pushSubscriptions->actions->subscribe(
                $withoutFactor,
                'https://push.example.test/alex',
                'client-key',
                'client-auth',
                userAgent: null,
            );
            Hilos::$db->secondFactors->actions->startEnrolment($withFactor, 'Phone', Totp::newSecret())->actions->confirm('Phone');
            Hilos::$db->secondFactorBackupCodes->actions->issueSet($withFactor, ['abcdefghjk']);
        });
    }

    /**
     * @param WireContractCase $case Expected frame
     * @param class-string<AbstractHilosProfileSectionPage> $pageClass Subscribed page
     * @param int $userId User behind the subscribing connection
     */
    private function assertPageAnswer(WireContractCase $case, string $pageClass, int $userId): void
    {
        $this->assertProfilePageAnswer(
            $case,
            ProfileSessionPagesWireApp::class,
            $userId,
            self::ACCEPT_KEY,
            static fn (PageAgentInterface $agent) => new $pageClass($agent),
        );
    }
}

/** Serves the framework tabs with no project-specific page data or lists. */
abstract class ProfileSessionPagesWireApp extends Hilos
{
    public const array PAGES = [
        ProfileSessionsWirePage::PAGE => ProfileSessionsWirePage::class,
        ProfileDevicesWirePage::PAGE => ProfileDevicesWirePage::class,
    ];

    protected const array FEATURES = [HilosFeature::PROFILE_PHOTO];
    protected const string NOTIFICATION_CHANNEL_REGISTRY = ProfileSessionPagesWireChannels::class;
}

final class ProfileSessionPagesWireChannels extends DeliveryChannelRegistry
{
    /** @return array<string, AbstractDeliveryChannel> The push channel alone */
    protected static function channels(): array
    {
        return [PushDeliveryChannel::NAME => new PushDeliveryChannel()];
    }
}

final class ProfileSessionsWirePage extends AbstractHilosProfileSessionsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
    public const array SUBSCRIPTION_AGENT_INDEX = [];
}

final class ProfileDevicesWirePage extends AbstractHilosProfileDevicesPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
    public const array SUBSCRIPTION_AGENT_INDEX = [];
}
