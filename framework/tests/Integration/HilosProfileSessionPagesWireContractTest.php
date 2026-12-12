<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\SecondFactor\Totp;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Pages\AbstractHilosProfileDevicesPage;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Pages\AbstractHilosProfileSessionsPage;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;

#[IntegrationTest]
final class HilosProfileSessionPagesWireContractTest extends ProfileSessionPagesWireEnvironment
{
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

    /** Stores two people, one with an enrolled authenticator and a backup code. */
    protected function setUpInTransaction(): void
    {
        $withoutFactor = Hilos::$db->users->actions->createWithName('Alex')->id;
        $withFactor = Hilos::$db->users->actions->createWithName('Sam')->id;
        self::assertNotNull($withoutFactor);
        self::assertNotNull($withFactor);
        $this->withoutFactor = $withoutFactor;
        $this->withFactor = $withFactor;

        ExecutionContext::run(new ExecutionFrame(agentId: self::FACTOR_WRITER), static function () use ($withFactor): void {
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
        Hilos::$sr = new class extends SignalRouter {
            /** @return class-string<Hilos> Test project serving the two profile tabs */
            protected function hilosClass(): string
            {
                return ProfileSessionPagesWireApp::class;
            }
        };
        ProfileSessionPagesWireApp::initBrowser(new IdentityTestBrowser($userId, false));
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('profile-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));
        (new $pageClass($agent))->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $signal->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
        $case->assertSent(WireContractServer::frame($signal));
    }
}

/** Mounts the profile projection's framework tables before the rollback scope starts. */
abstract class ProfileSessionPagesWireEnvironment extends FrameworkRollbackIntegrationTestCase
{
    protected const string FACTOR_WRITER = 'profile-factor-test';

    private const array TABLES = [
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
    /** @var list<string> Tables created before the rollback scope */
    private array $createdTables = [];

    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousFacade = Hilos::appClass();
        $this->previousBrowser = Hilos::$browser;
        $this->previousSettings = Hilos::$setting;
        parent::prepareIntegrationEnvironment();

        foreach (self::TABLES as $table) {
            self::runStub($table, down: false);
            $this->createdTables[] = $table;
        }
        Schema::reset();
        Schema::initialize();
        Hilos::$setting = null;
        foreach ([HilosDbContext::secondFactors, HilosDbContext::secondFactorBackupCodes] as $collection) {
            TruthSourceRegistry::register($collection, TruthSourceKeys::all(), self::FACTOR_WRITER);
        }
    }

    protected function releaseIntegrationEnvironment(): void
    {
        try {
            TruthSourceRegistry::unregisterAgent(self::FACTOR_WRITER);
            foreach (array_reverse($this->createdTables) as $table) {
                self::runStub($table, down: true);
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

    /**
     * @param string $table Framework table with a migration stub
     * @param bool $down Whether to execute the drop stub
     */
    private static function runStub(string $table, bool $down): void
    {
        $name = 'create_' . $table;
        if ($down) {
            $name .= '_down';
        }
        Database::sqlRun((string)file_get_contents(dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/{$name}.sql"));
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
}

final class ProfileSessionsWirePage extends AbstractHilosProfileSessionsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ProfileDevicesWirePage extends AbstractHilosProfileDevicesPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}
