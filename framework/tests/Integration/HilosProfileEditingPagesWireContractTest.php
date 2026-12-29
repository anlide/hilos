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
use Hilos\Pages\AbstractHilosProfilePage;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Pages\AbstractHilosProfileSecurityPage;
use Hilos\Pages\AbstractHilosProfileSignInPage;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Users\Agent\AbstractUserAgent;
use PHPUnit\Framework\Attributes\DataProvider;

/** Mounts the profile projection's framework tables before the rollback scope starts. */
abstract class ProfileEditingPagesWireEnvironment extends StubTablesRollbackEnvironment
{
    protected const string FIXTURE_WRITER = 'profile-editing-wire-test';

    private const array TABLES = [
        'hilos_user_merge',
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

    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousFacade = Hilos::appClass();
        $this->previousBrowser = Hilos::$browser;
        $this->previousSettings = Hilos::$setting;
        parent::prepareIntegrationEnvironment();

        $this->createStubTables(...self::TABLES);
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
final class HilosProfileEditingPagesWireContractTest extends ProfileEditingPagesWireEnvironment
{
    use ProfilePageWireAnswer;

    private const string ACCEPT_KEY = 'profile-editor';

    private int $userId;

    #[DataProvider('servingAgents')]
    public function testSendsTheProfilePageAnswer(bool $servedByThePersonsAgent): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: self::FIXTURE_WRITER), function (): void {
            Hilos::$db->accountDeletions->actions->request($this->userId, 2040681600000);
        });

        WireContract::read('page/hilos_profile.json')->prove([
            'scheduled-deletion' => fn (WireContractCase $case) => $this->assertPageAnswer(
                $case, ProfileEditingWirePage::class, $servedByThePersonsAgent,
            ),
        ]);
    }

    #[DataProvider('servingAgents')]
    public function testSendsTheProfileSecurityPageAnswer(bool $servedByThePersonsAgent): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: self::FIXTURE_WRITER), function (): void {
            Hilos::$db->secondFactors->actions->startEnrolment($this->userId, 'Phone', Totp::newSecret())->actions->confirm('Phone');
            Hilos::$db->secondFactorBackupCodes->actions->issueSet($this->userId, ['abcdefghjk']);
        });

        WireContract::read('page/hilos_profile_security.json')->prove([
            'enrolled-authenticator' => fn (WireContractCase $case) => $this->assertPageAnswer(
                $case, ProfileEditingSecurityWirePage::class, $servedByThePersonsAgent,
            ),
        ]);
    }

    #[DataProvider('servingAgents')]
    public function testSendsTheProfileSignInPageAnswer(bool $servedByThePersonsAgent): void
    {
        WireContract::read('page/hilos_profile_sign_in.json')->prove([
            'signed-in' => fn (WireContractCase $case) => $this->assertPageAnswer(
                $case, ProfileEditingSignInWirePage::class, $servedByThePersonsAgent,
            ),
        ]);
    }

    /** @return array<string, array{bool}> Whether the person's own agent serves the page */
    public static function servingAgents(): array
    {
        return ['a shared agent' => [false], 'the person\'s agent' => [true]];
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
     * @param bool $servedByThePersonsAgent Whether the page sits at the person's own agent rather than at a shared one
     */
    private function assertPageAnswer(WireContractCase $case, string $pageClass, bool $servedByThePersonsAgent = false): void
    {
        $this->assertProfilePageAnswer(
            $case,
            ProfileEditingPagesWireApp::class,
            $this->userId,
            self::ACCEPT_KEY,
            static fn (PageAgentInterface $agent) => new $pageClass($agent),
            $servedByThePersonsAgent ? new ProfileEditingWireUserAgent((string)$this->userId) : null,
        );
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
    public const array SUBSCRIPTION_AGENT_INDEX = [];
}

final class ProfileEditingSecurityWirePage extends AbstractHilosProfileSecurityPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
    public const array SUBSCRIPTION_AGENT_INDEX = [];
}

final class ProfileEditingSignInWirePage extends AbstractHilosProfileSignInPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
    public const array SUBSCRIPTION_AGENT_INDEX = [];
}

final class ProfileEditingWireUserAgent extends AbstractUserAgent
{
}
