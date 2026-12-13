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
use Hilos\Pages\AbstractHilosProfilePage;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Pages\AbstractHilosProfileSecurityPage;
use Hilos\Pages\AbstractHilosProfileSignInPage;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;

#[IntegrationTest]
final class HilosProfileEditingPagesWireContractTest extends ProfileEditingPagesWireEnvironment
{
    private const string ACCEPT_KEY = 'profile-editor';

    private int $userId;

    public function testSendsTheProfilePageAnswer(): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: self::FIXTURE_WRITER), function (): void {
            Hilos::$db->accountDeletions->actions->request($this->userId, 2040681600000);
        });

        WireContract::read('page/hilos_profile.json')->prove([
            'scheduled-deletion' => fn (WireContractCase $case) => $this->assertPageAnswer($case, ProfileEditingWirePage::class),
        ]);
    }

    public function testSendsTheProfileSecurityPageAnswer(): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: self::FIXTURE_WRITER), function (): void {
            Hilos::$db->secondFactors->actions->startEnrolment($this->userId, 'Phone', Totp::newSecret())->actions->confirm('Phone');
            Hilos::$db->secondFactorBackupCodes->actions->issueSet($this->userId, ['abcdefghjk']);
        });

        WireContract::read('page/hilos_profile_security.json')->prove([
            'enrolled-authenticator' => fn (WireContractCase $case) => $this->assertPageAnswer($case, ProfileEditingSecurityWirePage::class),
        ]);
    }

    public function testSendsTheProfileSignInPageAnswer(): void
    {
        WireContract::read('page/hilos_profile_sign_in.json')->prove([
            'signed-in' => fn (WireContractCase $case) => $this->assertPageAnswer($case, ProfileEditingSignInWirePage::class),
        ]);
    }

    /** Creates the signed-in person for each subscription. */
    protected function setUpInTransaction(): void
    {
        $userId = Hilos::$db->users->actions->createWithName('Alex')->id;
        self::assertNotNull($userId);
        $this->userId = $userId;
    }

    /**
     * @param WireContractCase $case Expected frame
     * @param class-string<AbstractHilosProfileSectionPage> $pageClass Subscribed page
     */
    private function assertPageAnswer(WireContractCase $case, string $pageClass): void
    {
        Hilos::$sr = new class extends SignalRouter {
            /** @return class-string<Hilos> Test project serving the three profile pages */
            protected function hilosClass(): string
            {
                return ProfileEditingPagesWireApp::class;
            }
        };
        ProfileEditingPagesWireApp::initBrowser(new IdentityTestBrowser($this->userId, false));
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
abstract class ProfileEditingPagesWireEnvironment extends FrameworkRollbackIntegrationTestCase
{
    protected const string FIXTURE_WRITER = 'profile-editing-wire-test';

    private const array TABLES = [
        'hilos_account_merge_fence',
        'hilos_account_deletion',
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
        foreach ([HilosDbContext::accountDeletions, HilosDbContext::secondFactors, HilosDbContext::secondFactorBackupCodes] as $collection) {
            TruthSourceRegistry::register($collection, TruthSourceKeys::all(), self::FIXTURE_WRITER);
        }
    }

    protected function releaseIntegrationEnvironment(): void
    {
        try {
            TruthSourceRegistry::unregisterAgent(self::FIXTURE_WRITER);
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

/** Serves the framework pages without project-specific payloads or lists. */
abstract class ProfileEditingPagesWireApp extends Hilos
{
    public const array PAGES = [
        ProfileEditingWirePage::PAGE => ProfileEditingWirePage::class,
        ProfileEditingSecurityWirePage::PAGE => ProfileEditingSecurityWirePage::class,
        ProfileEditingSignInWirePage::PAGE => ProfileEditingSignInWirePage::class,
    ];

    protected const array FEATURES = [HilosFeature::PROFILE_PHOTO];
}

final class ProfileEditingWirePage extends AbstractHilosProfilePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ProfileEditingSecurityWirePage extends AbstractHilosProfileSecurityPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ProfileEditingSignInWirePage extends AbstractHilosProfileSignInPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}
