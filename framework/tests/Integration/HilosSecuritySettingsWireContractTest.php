<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\AuthMethodKey;
use Hilos\Auth\Impersonation\ImpersonationSettings;
use Hilos\Auth\Impersonation\ImpersonationSettingsCatalog;
use Hilos\Auth\Method\AuthMethodDirectory;
use Hilos\Auth\Method\AuthMethodSettings;
use Hilos\Auth\Method\AuthMethodSettingsCatalog;
use Hilos\Auth\SecondFactor\SecondFactorSettings;
use Hilos\Auth\SecondFactor\SecondFactorSettingsCatalog;
use Hilos\Auth\StepUp\StepUpOperation;
use Hilos\Auth\StepUp\StepUpOperationDirectory;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Auth\StepUp\StepUpSettings;
use Hilos\Auth\StepUp\StepUpSettingsCatalog;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Database\Database;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Pages\Security\AbstractHilosSecurityImpersonationPage;
use Hilos\Pages\Security\AbstractHilosSecuritySignInMethodsPage;
use Hilos\Pages\Security\AbstractHilosSecurityStepUpPage;
use Hilos\Pages\Security\AbstractHilosSecurityTwoFactorPage;
use Hilos\Pages\Security\DTO\HilosImpersonationScopeSetActionDTO;
use Hilos\Pages\Security\DTO\HilosImpersonationSwitchSetActionDTO;
use Hilos\Pages\Security\DTO\HilosPasskeyUnprovenSetActionDTO;
use Hilos\Pages\Security\DTO\HilosSecondFactorSettingSetActionDTO;
use Hilos\Pages\Security\DTO\HilosSecondFactorSwitchSetActionDTO;
use Hilos\Pages\Security\DTO\HilosSignInMethodSetActionDTO;
use Hilos\Pages\Security\DTO\HilosStepUpOperationSetActionDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tables\Security\HilosSecurityImpersonationTable;
use Hilos\Tables\Security\HilosSecuritySignInMethodsTable;
use Hilos\Tables\Security\HilosSecurityStepUpTable;
use Hilos\Tables\Security\HilosSecurityTwoFactorTable;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use Hilos\Users\AccountStandingResolver;

#[IntegrationTest]
final class HilosSecuritySettingsWireContractTest extends SecuritySettingsWireEnvironment
{
    private const string ACCEPT_KEY = 'security-wire-admin';
    private const string REQUEST_ID = '1';
    private const string AGENT_ID = 'security-wire-index';

    /** Checks a trust-duration write and the library's range refusal. */
    public function testTwoFactorSettingWireContract(): void
    {
        $action = HilosSignalConstants::SECURITY_2FA_SETTING_SET;
        $payload = ['key' => SecondFactorSettings::TRUST_DAYS_KEY, 'value' => '45'];
        WireContract::read('action/security_2fa_setting_set.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertRequest($case, $action, HilosSecondFactorSettingSetActionDTO::class, $payload),
            'saved' => fn (WireContractCase $case) => $case->assertSent($this->actionAnswer($action, $payload)),
            'refused' => fn (WireContractCase $case) => $case->assertSent(
                $this->actionAnswer($action, array_replace($payload, ['value' => '366'])),
            ),
        ]);
    }

    /** Checks the trust switch and the refusal for an outdated setting key. */
    public function testTwoFactorSwitchWireContract(): void
    {
        $action = HilosSignalConstants::SECURITY_2FA_SWITCH_SET;
        $payload = ['key' => SecondFactorSettings::FORGET_TRUSTS_ON_DISABLE_KEY, 'enabled' => false];
        WireContract::read('action/security_2fa_switch_set.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertRequest($case, $action, HilosSecondFactorSwitchSetActionDTO::class, $payload),
            'saved' => fn (WireContractCase $case) => $case->assertSent($this->actionAnswer($action, $payload)),
            'refused' => fn (WireContractCase $case) => $case->assertSent(
                $this->actionAnswer($action, array_replace($payload, ['key' => 'auth.second_factor.remember_browser']), deferred: false),
            ),
        ]);
    }

    /** Checks that the library will leave at least one sign-in method enabled. */
    public function testSignInMethodWireContract(): void
    {
        $action = HilosSignalConstants::SECURITY_SIGN_IN_METHOD_SET;
        $payload = ['methodKey' => AuthMethodKey::PASSKEY, 'enabled' => false];
        WireContract::read('action/security_sign_in_method_set.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertRequest($case, $action, HilosSignInMethodSetActionDTO::class, $payload),
            'saved' => fn (WireContractCase $case) => $case->assertSent($this->actionAnswer($action, $payload)),
            'refused' => function (WireContractCase $case) use ($action, $payload): void {
                Hilos::$table->get(HilosSettingsTable::TABLE)->actions->add(AuthMethodSettings::DISABLED_KEY, AuthMethodKey::PASSKEY);
                $case->assertSent($this->actionAnswer($action, array_replace($payload, ['methodKey' => AuthMethodKey::PASSWORD])));
            },
        ]);
    }

    /** Checks the passkey policy with and without a passkey wired into the project. */
    public function testPasskeyPolicyWireContract(): void
    {
        $action = HilosSignalConstants::SECURITY_PASSKEY_UNPROVEN_SET;
        $payload = ['allowed' => true];
        WireContract::read('action/security_passkey_unproven_set.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertRequest($case, $action, HilosPasskeyUnprovenSetActionDTO::class, $payload),
            'saved' => fn (WireContractCase $case) => $case->assertSent($this->actionAnswer($action, $payload)),
            'refused' => function (WireContractCase $case) use ($action, $payload): void {
                SecuritySettingsWirePasswordApp::initBrowser(Hilos::$browser);
                $case->assertSent($this->actionAnswer($action, $payload, deferred: false));
            },
        ]);
    }

    /** Checks the reply for a current operation and one removed from the directory. */
    public function testStepUpOperationWireContract(): void
    {
        $action = HilosSignalConstants::SECURITY_STEP_UP_OPERATION_SET;
        $payload = ['operationKey' => StepUpOperationKey::CHANGE_NAME, 'enabled' => true];
        WireContract::read('action/security_step_up_operation_set.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertRequest($case, $action, HilosStepUpOperationSetActionDTO::class, $payload),
            'saved' => fn (WireContractCase $case) => $case->assertSent($this->actionAnswer($action, $payload)),
            'refused' => fn (WireContractCase $case) => $case->assertSent(
                $this->actionAnswer($action, array_replace($payload, ['operationKey' => 'retired_operation']), deferred: false),
            ),
        ]);
    }

    /** Checks the scope write and the library's refusal for an unavailable choice. */
    public function testImpersonationScopeWireContract(): void
    {
        $action = HilosSignalConstants::SECURITY_IMPERSONATION_SCOPE_SET;
        $payload = ['scope' => ImpersonationSettings::SCOPE_VIEW];
        WireContract::read('action/security_impersonation_scope_set.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertRequest($case, $action, HilosImpersonationScopeSetActionDTO::class, $payload),
            'saved' => fn (WireContractCase $case) => $case->assertSent($this->actionAnswer($action, $payload)),
            'refused' => fn (WireContractCase $case) => $case->assertSent($this->actionAnswer($action, ['scope' => 'read'])),
        ]);
    }

    /** Checks the switch reply and the refusal for an outdated setting key. */
    public function testImpersonationSwitchWireContract(): void
    {
        $action = HilosSignalConstants::SECURITY_IMPERSONATION_SWITCH_SET;
        $payload = ['key' => ImpersonationSettings::BLOCKED_KEY, 'enabled' => false];
        WireContract::read('action/security_impersonation_switch_set.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertRequest($case, $action, HilosImpersonationSwitchSetActionDTO::class, $payload),
            'saved' => fn (WireContractCase $case) => $case->assertSent($this->actionAnswer($action, $payload)),
            'refused' => fn (WireContractCase $case) => $case->assertSent(
                $this->actionAnswer($action, array_replace($payload, ['key' => 'auth.impersonation.enabled']), deferred: false),
            ),
        ]);
    }

    /** Checks the first frame with the stored trust duration and the standard window. */
    public function testTwoFactorPageWireContract(): void
    {
        Hilos::$table->get(HilosSettingsTable::TABLE)->actions->add(SecondFactorSettings::TRUST_DAYS_KEY, 45);
        WireContract::read('page/hilos_security_2fa.json')->prove([
            'subscribed' => fn (WireContractCase $case) => $case->assertSent($this->pageAnswer(SecuritySettingsWireTwoFactorPage::PAGE)),
        ]);
    }

    /** Checks that the first frame distinguishes enabled and disabled sign-in methods. */
    public function testSignInMethodsPageWireContract(): void
    {
        Hilos::$table->get(HilosSettingsTable::TABLE)->actions->add(AuthMethodSettings::DISABLED_KEY, AuthMethodKey::PASSKEY);
        WireContract::read('page/hilos_security_sign_in_methods.json')->prove([
            'subscribed' => fn (WireContractCase $case) => $case->assertSent($this->pageAnswer(SecuritySettingsWireSignInMethodsPage::PAGE)),
        ]);
    }

    /** Checks the operation rows after enabling an operation that defaults to off. */
    public function testStepUpPageWireContract(): void
    {
        Hilos::$table->get(HilosSettingsTable::TABLE)->actions->add(StepUpSettings::ENABLED_KEY, StepUpOperationKey::CHANGE_NAME);
        WireContract::read('page/hilos_security_step_up.json')->prove([
            'subscribed' => fn (WireContractCase $case) => $case->assertSent($this->pageAnswer(SecuritySettingsWireStepUpPage::PAGE)),
        ]);
    }

    /** Checks the standard window and its saved impersonation scope. */
    public function testImpersonationPageWireContract(): void
    {
        Hilos::$table->get(HilosSettingsTable::TABLE)->actions->add(ImpersonationSettings::SCOPE_KEY, ImpersonationSettings::SCOPE_VIEW);
        WireContract::read('page/hilos_security_impersonation.json')->prove([
            'subscribed' => fn (WireContractCase $case) => $case->assertSent($this->pageAnswer(SecuritySettingsWireImpersonationPage::PAGE)),
        ]);
    }

    /**
     * @param WireContractCase $case Tracked browser request sample
     * @param string $action Action declared on the page
     * @param class-string<ActionPayloadDTO> $dtoClass Expected registered DTO
     * @param array<string, string|bool> $payload Expected action data
     */
    private function assertRequest(WireContractCase $case, string $action, string $dtoClass, array $payload): void
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = self::ACCEPT_KEY;
        $client->acceptedActions = [$action];
        $client->acceptJson($case->json());

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
        self::assertSame(self::ACCEPT_KEY, $signal->data->acceptKey);
        self::assertSame($action, $signal->data->action);
        self::assertSame($payload, $signal->data->data);
        self::assertSame(self::REQUEST_ID, $signal->data->requestId);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        $dto = $this->pageFactory()->createActionPayloadDTO($signal->data->action, $signal->data->data);
        self::assertInstanceOf($dtoClass, $dto);
        self::assertSame($payload, $dto->toArray());
    }

    /**
     * @param string $action Action sent as the first tracked request
     * @param array<string, string|bool> $payload Data sent by the administrator
     * @param bool $deferred Whether the page forwards the write to the settings owner
     * @return string Encoded action answer addressed to that administrator
     */
    private function actionAnswer(string $action, array $payload, bool $deferred = true): string
    {
        $actions = [];
        $replies = [];
        foreach (SecuritySettingsWireApp::PAGES as $key => $page) {
            $actions += array_fill_keys(array_keys($page::ACTIONS), $key);
            $replies += array_fill_keys(array_keys($page::SIGNALS[SignalTypeConstants::AGENT_SIGNAL]), $key);
        }
        $router = new PageSignalRouter(
            $this->pageFactory(),
            new ActionRouteConfig($actions),
            new SignalRouteConfig([SignalTypeConstants::AGENT_SIGNAL => $replies]),
        );
        $router->dispatchAction(new WebSocketActionSignalDTO(self::ACCEPT_KEY, $action, $payload, self::REQUEST_ID), 'websocket');

        $libraryAnswered = false;
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            if ($name === HilosSignalConstants::HILOS_SETTING_WRITE) {
                self::assertTrue($deferred);
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                new SettingsLibraryAgent()->onSignalAgent($signal->data, self::AGENT_ID, $name);
            } elseif (isset($replies[$name])) {
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                $router->dispatchAgentSignal($signal->data, HilosAgentType::HILOS_SETTINGS_LIBRARY, $name);
                $libraryAnswered = true;
            } elseif ($name === SignalConstants::ACTION_SUCCESS || $name === SignalConstants::ACTION_ERROR) {
                self::assertSame($deferred, $libraryAnswered);
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);

                return WireContractServer::frame($signal);
            }
        }

        self::fail("No browser answer for {$action}");
    }

    /**
     * @param string $page Subscribed page
     * @return string Encoded first answer including the browser snapshot
     */
    private function pageAnswer(string $page): string
    {
        Hilos::$sr->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, $page, []));
        $this->pageFactory()->getPage($page)->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));
        $responses = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === SignalTypeConstants::PAGE_RESPONSE) {
                $responses[] = $signal;
            }
        }
        self::assertCount(1, $responses);
        $response = $responses[0];
        self::assertInstanceOf(WebSocketSignalData::class, $response->data);
        self::assertSame(self::ACCEPT_KEY, $response->data->targetAcceptKey);
        self::assertInstanceOf(PageResponseSignalData::class, $response->data->data);
        self::assertSame($page, $response->data->data->pageKey);
        self::assertSame([], $response->data->data->payload->refusedWindows);

        return WireContractServer::frame($response);
    }

    /** @return HilosPageFactory Factory resolving the concrete pages and inherited DTO registrations */
    private function pageFactory(): HilosPageFactory
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn(self::AGENT_ID);
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));

        return new HilosPageFactory($agent, SecuritySettingsWireApp::class);
    }
}

/** Mounts the schema and settings browser tables before the rollback scope opens. */
abstract class SecuritySettingsWireEnvironment extends FrameworkRollbackIntegrationTestCase
{
    private const array TABLES = ['hilos_user_merge', 'hilos_account_deletion'];

    /** @var class-string<Hilos> Previous facade */
    private string $previousApp = Hilos::class;

    private ?BrowserContext $previousBrowser = null;
    private ?SettingsAccessor $previousSettings = null;
    private ?TableContext $previousTables = null;

    /** @var list<string> Tables created during setup */
    private array $createdTables = [];

    /** Mounts the real settings catalog and the four standard browser tables. */
    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousApp = Hilos::appClass();
        $this->previousBrowser = Hilos::$browser;
        $this->previousSettings = Hilos::$setting;
        $this->previousTables = Hilos::$table;
        parent::prepareIntegrationEnvironment();

        foreach (self::TABLES as $table) {
            self::runStub($table, down: false);
            $this->createdTables[] = $table;
        }
        Schema::reset();
        Schema::initialize();
        AccountStandingResolver::forgetAll();
        SecuritySettingsWireApp::initBrowser(new IdentityTestBrowser(1, true));
        Hilos::$sr = new SecuritySettingsWireRouter();
        Hilos::$setting = new SettingsAccessor(SecuritySettingsWireCatalog::class);
        Hilos::$table = new SecuritySettingsWireTables();
        Hilos::$table->configure();
    }

    /** Drops additional schema after rollback and restores the original facade. */
    protected function releaseIntegrationEnvironment(): void
    {
        try {
            AccountStandingResolver::forgetAll();
            foreach (array_reverse($this->createdTables) as $table) {
                self::runStub($table, down: true);
            }
        } finally {
            try {
                parent::releaseIntegrationEnvironment();
            } finally {
                $this->previousApp::initBrowser($this->previousBrowser);
                if ($this->previousBrowser === null) {
                    Hilos::resetBrowser();
                }
                Hilos::$setting = $this->previousSettings;
                Hilos::$table = $this->previousTables;
            }
        }
    }

    /**
     * @param string $table Name of an existing framework migration stub
     * @param bool $down Whether to run its drop statement
     */
    private static function runStub(string $table, bool $down): void
    {
        $name = 'create_' . $table;
        if ($down) {
            $name .= '_down';
        }
        Database::sqlRun((string)file_get_contents(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/' . $name . '.sql'));
    }
}

abstract class SecuritySettingsWireApp extends Hilos
{
    public const array PAGES = [
        SecuritySettingsWireTwoFactorPage::PAGE => SecuritySettingsWireTwoFactorPage::class,
        SecuritySettingsWireSignInMethodsPage::PAGE => SecuritySettingsWireSignInMethodsPage::class,
        SecuritySettingsWireStepUpPage::PAGE => SecuritySettingsWireStepUpPage::class,
        SecuritySettingsWireImpersonationPage::PAGE => SecuritySettingsWireImpersonationPage::class,
    ];

    public const array BROWSER_TABLES = [
        HilosSecurityTwoFactorTable::TABLE => HilosSecurityTwoFactorTable::class,
        HilosSecuritySignInMethodsTable::TABLE => HilosSecuritySignInMethodsTable::class,
        HilosSecurityStepUpTable::TABLE => HilosSecurityStepUpTable::class,
        HilosSecurityImpersonationTable::TABLE => HilosSecurityImpersonationTable::class,
    ];

    public const array PAGE_TABLES = [
        SecuritySettingsWireTwoFactorPage::PAGE => [HilosSecurityTwoFactorTable::TABLE => []],
        SecuritySettingsWireSignInMethodsPage::PAGE => [HilosSecuritySignInMethodsTable::TABLE => []],
        SecuritySettingsWireStepUpPage::PAGE => [HilosSecurityStepUpTable::TABLE => []],
        SecuritySettingsWireImpersonationPage::PAGE => [HilosSecurityImpersonationTable::TABLE => []],
    ];

    protected const string AUTH_METHOD_DIRECTORY = SecuritySettingsWireAuthMethods::class;
    protected const string STEP_UP_OPERATION_DIRECTORY = SecuritySettingsWireOperations::class;
}

abstract class SecuritySettingsWirePasswordApp extends SecuritySettingsWireApp
{
    protected const string AUTH_METHOD_DIRECTORY = SecuritySettingsWirePasswordMethod::class;
}

final class SecuritySettingsWireTwoFactorPage extends AbstractHilosSecurityTwoFactorPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class SecuritySettingsWireSignInMethodsPage extends AbstractHilosSecuritySignInMethodsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class SecuritySettingsWireStepUpPage extends AbstractHilosSecurityStepUpPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class SecuritySettingsWireImpersonationPage extends AbstractHilosSecurityImpersonationPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

class SecuritySettingsWirePasswordMethod extends AuthMethodDirectory
{
    /** @return list<string> A project that uses only passwords */
    protected static function methods(): array
    {
        return [AuthMethodKey::PASSWORD];
    }
}

final class SecuritySettingsWireAuthMethods extends SecuritySettingsWirePasswordMethod
{
    /** @return list<string> Password and passkey in display order */
    protected static function methods(): array
    {
        return [...parent::methods(), AuthMethodKey::PASSKEY];
    }
}

final class SecuritySettingsWireOperations extends StepUpOperationDirectory
{
    /** @return array<string, StepUpOperation> One operation of each declared position */
    protected static function operations(): array
    {
        return array_intersect_key(parent::operations(), array_fill_keys([StepUpOperationKey::CHANGE_EMAIL, StepUpOperationKey::CHANGE_NAME], true));
    }
}

final class SecuritySettingsWireCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Framework setting entries used by the pages */
    public static function getCatalog(): array
    {
        return array_replace(
            SecondFactorSettingsCatalog::getCatalog(),
            StepUpSettingsCatalog::getCatalog(),
            AuthMethodSettingsCatalog::getCatalog(),
            ImpersonationSettingsCatalog::getCatalog(),
        );
    }
}

final class SecuritySettingsWireTables extends TableContext
{
    /** Registers the settings write table and the standard browser read tables. */
    public function configure(): void
    {
        $this->register(HilosSettingsTable::TABLE, new HilosSettingsTable());
        foreach (SecuritySettingsWireApp::BROWSER_TABLES as $name => $table) {
            $this->register($name, new $table());
        }
    }
}

final class SecuritySettingsWireRouter extends SignalRouter
{
    /** @return class-string<Hilos> Project mounting the security settings pages */
    protected function hilosClass(): string
    {
        return SecuritySettingsWireApp::class;
    }
}
