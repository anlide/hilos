<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Integrations\ServiceKey;

use Hilos\Auth\CodeChannel\CodeChannel;
use Hilos\Auth\CodeChannel\CodeChannelRegistry;
use Hilos\Auth\CodeChannel\SmsCodeChannel;
use Hilos\Auth\CodeChannel\TelegramCodeChannel;
use Hilos\Auth\OAuth\OAuthProviderDescriptor;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosPageRouteParams;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogProviderInterface;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Hilos;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalog;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalogConstants;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalogStub;
use Hilos\Integrations\ServiceKey\ServiceKeyRow;
use Hilos\Integrations\ServiceKey\ServiceKeySection;
use Hilos\Integrations\ServiceKey\ServiceKeySource;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Notification\Delivery\AbstractDeliveryChannel;
use Hilos\Push\Delivery\PushDeliveryChannel;
use Hilos\Sms\Delivery\SmsDeliveryChannel;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * The catalog follows the active project's declarations and reports only metadata and presence.
 */
final class ServiceKeyCatalogTest extends TestCase
{
    private ?EnvAccessor $previousEnv;
    private ?DbContext $previousDb;
    private ?SignalRouter $previousRouter;

    private ?BrowserContext $previousBrowser;
    /** @var class-string<Hilos> Facade bound before the test */
    private string $previousHilosClass;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        $this->previousDb = Hilos::$db;
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousHilosClass = Hilos::appClass();
        Hilos::$env = null;
        Hilos::$db = null;
        Hilos::$sr = new ServiceKeyTestRouter();
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        Hilos::$db = $this->previousDb;
        Hilos::$sr = $this->previousRouter;
        $this->previousHilosClass::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        parent::tearDown();
    }

    public function testDeliveryChannelSecretLabelsMatchTheServiceKeyCatalog(): void
    {
        $catalog = ServiceKeyCatalogStub::getCatalog();
        foreach (ServiceKeyTestFullDeliveryRegistry::all() as $channel) {
            foreach ($channel->configFields() as $field) {
                if (!$field->secret || $field->envKey === null) {
                    continue;
                }

                $envKey = $field->envKey instanceof EnvConstants ? $field->envKey->name : $field->envKey;
                self::assertArrayHasKey($envKey, $catalog);
                self::assertSame($field->label, $catalog[$envKey][ServiceKeyCatalogConstants::ENTRY_LABEL], $envKey);
            }
        }
    }

    public function testFrameworkRowsFollowDeclarationOrderWithLabelsAndSections(): void
    {
        FullServiceKeyTestHilos::mount();
        $email = new ServiceKeySection(
            HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION,
            [HilosPageRouteParams::HILOS_COMMUNICATIONS_CHANNEL_ID => MailDeliveryChannel::NAME],
            'Communications · Email',
        );
        $sms = new ServiceKeySection(
            HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION,
            [HilosPageRouteParams::HILOS_COMMUNICATIONS_CHANNEL_ID => SmsDeliveryChannel::NAME],
            'Communications · Sms',
        );
        $push = new ServiceKeySection(
            HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION,
            [HilosPageRouteParams::HILOS_COMMUNICATIONS_CHANNEL_ID => PushDeliveryChannel::NAME],
            'Communications · Push',
        );
        $settings = new ServiceKeySection(HilosPageConstants::HILOS_SETTINGS, [], 'Settings');
        $backups = new ServiceKeySection(HilosPageConstants::HILOS_BACKUP, [], 'Backups');

        $rows = (new ServiceKeyCatalog())->rows();
        self::assertEquals([
            [EnvConstants::MAIL_SMTP_USERNAME->name, 'SMTP username', 'Mail server', $email],
            [EnvConstants::MAIL_SMTP_PASSWORD->name, 'SMTP password', 'Mail server', $email],
            [EnvConstants::SMS_API_KEY->name, 'Gateway API key', 'SMS gateway', $sms],
            [EnvConstants::SMS_API_PASSWORD->name, 'Gateway API password', 'SMS gateway', $sms],
            [EnvConstants::VAPID_PRIVATE->name, 'VAPID private key', 'Browser push', $push],
            [EnvConstants::TELEGRAM_GATEWAY_TOKEN->name, 'Telegram Gateway token', 'Codes through Telegram', null],
            [EnvConstants::LLM_EXTERNAL_API_KEY->name, 'API key · OpenAI-compatible service', 'OpenAI-compatible service', $settings],
            [EnvConstants::LLM_OPENAI_API_KEY->name, 'API key · OpenAI', 'OpenAI', $settings],
            [EnvConstants::LLM_CLAUDE_API_KEY->name, 'API key · Claude', 'Claude', $settings],
            [EnvConstants::BACKUP_SHIP_SSH_KEY->name, 'Off-site copy SSH key', 'Backup server', $backups],
            [EnvConstants::WATCHDOG_ALERT_SMTP_USERNAME->name, 'Watchdog SMTP username', 'Watchdog alert mail', null],
            [EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name, 'Watchdog SMTP password', 'Watchdog alert mail', null],
        ], array_map(static fn (ServiceKeyRow $row): array => [$row->code, $row->label, $row->service, $row->section], $rows));

        foreach ($rows as $row) {
            self::assertSame($row->code, $row->envKey);
            self::assertSame(ServiceKeySource::NONE, $row->source);
        }
    }

    public function testRowsRequireTheirOptionalConsumers(): void
    {
        ServiceKeyTestHilos::mount();
        $catalog = new ServiceKeyCatalog();
        self::assertSame([
            EnvConstants::MAIL_SMTP_USERNAME->name,
            EnvConstants::MAIL_SMTP_PASSWORD->name,
            EnvConstants::LLM_EXTERNAL_API_KEY->name,
            EnvConstants::LLM_OPENAI_API_KEY->name,
            EnvConstants::LLM_CLAUDE_API_KEY->name,
            EnvConstants::WATCHDOG_ALERT_SMTP_USERNAME->name,
            EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name,
        ], array_column($catalog->rows(), 'code'));
        self::assertNull($catalog->row(EnvConstants::MAIL_SMTP_USERNAME->name)?->section);

        ServiceKeyTestHilos::unmount();
        self::assertSame([
            EnvConstants::LLM_EXTERNAL_API_KEY->name,
            EnvConstants::LLM_OPENAI_API_KEY->name,
            EnvConstants::LLM_CLAUDE_API_KEY->name,
            EnvConstants::WATCHDOG_ALERT_SMTP_USERNAME->name,
            EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name,
        ], array_column($catalog->rows(), 'code'));
    }

    public function testSmsCodeChannelAddsRowsWithoutLinkingToDeliveryConfiguration(): void
    {
        SmsCodeServiceKeyTestHilos::mount();
        $catalog = new ServiceKeyCatalog();

        foreach ([EnvConstants::SMS_API_KEY, EnvConstants::SMS_API_PASSWORD] as $key) {
            $row = $catalog->row($key->name);
            self::assertNotNull($row);
            self::assertNull($row->section);
        }
    }

    public function testProjectKeysUseTheActivePageCatalogAndCanOmitASection(): void
    {
        ProjectServiceKeyTestHilos::mount();
        Hilos::$env = new EnvAccessor(ServiceKeyTestEnvCatalog::class);
        $catalog = new ServiceKeyCatalog();

        $row = $catalog->row(ServiceKeyTestProjectCatalog::WITH_SECTION);
        self::assertNotNull($row);
        self::assertSame('Billing token', $row->label);
        self::assertSame('Billing', $row->service);
        self::assertSame(ServiceKeyTestProjectCatalog::WITH_SECTION, $row->envKey);
        self::assertEquals(new ServiceKeySection(ServiceKeyTestPage::PAGE, [], 'Billing configuration'), $row->section);

        $row = $catalog->row(ServiceKeyTestProjectCatalog::WITHOUT_SECTION);
        self::assertNotNull($row);
        self::assertNull($row->section);
    }

    public function testPresetsAllowCatalogReadsBeforeEnvIsMounted(): void
    {
        ProjectServiceKeyTestHilos::mount();
        $catalog = new ServiceKeyCatalog();

        foreach ([
            OAuthProviderPreset::GITHUB->value,
            EnvConstants::LLM_EXTERNAL_API_KEY->name,
            EnvConstants::LLM_OPENAI_API_KEY->name,
            EnvConstants::LLM_CLAUDE_API_KEY->name,
        ] as $code) {
            $row = $catalog->row($code);
            self::assertNotNull($row);
            self::assertSame(ServiceKeySource::NONE, $row->source);
        }
    }

    public function testOAuthProviderRowsFollowDirectoryOrderAndReplaceTheirEnvRows(): void
    {
        ProjectServiceKeyTestHilos::mount();
        Hilos::$env = new ServiceKeyTestEnv(EnvConstants::MAIL_SMTP_PASSWORD->name, 'configured-provider-secret');
        $catalog = new ServiceKeyCatalog();

        self::assertSame([
            EnvConstants::MAIL_SMTP_USERNAME->name,
            EnvConstants::LLM_EXTERNAL_API_KEY->name,
            EnvConstants::LLM_OPENAI_API_KEY->name,
            EnvConstants::LLM_CLAUDE_API_KEY->name,
            EnvConstants::WATCHDOG_ALERT_SMTP_USERNAME->name,
            EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name,
            ServiceKeyTestProjectCatalog::WITH_SECTION,
            ServiceKeyTestProjectCatalog::WITHOUT_SECTION,
            'oauth:google',
            'oauth:github',
        ], array_column($catalog->rows(), 'code'));
        self::assertNull($catalog->row(EnvConstants::MAIL_SMTP_PASSWORD->name));
        self::assertEquals(new ServiceKeyRow(
            'oauth:google',
            'Client secret · Google',
            'Sign-in with Google',
            new ServiceKeySection(HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER, ['providerId' => 'google'], 'Security · OAuth providers'),
            ServiceKeySource::NONE,
            null,
            settable: true,
        ), $catalog->row(OAuthProviderPreset::GOOGLE->value));
        $github = $catalog->row(OAuthProviderPreset::GITHUB->value);
        self::assertEquals(new ServiceKeyRow(
            'oauth:github',
            'Client secret · GitHub',
            'Sign-in with GitHub',
            new ServiceKeySection(HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER, ['providerId' => 'github'], 'Security · OAuth providers'),
            ServiceKeySource::ENV,
            EnvConstants::MAIL_SMTP_PASSWORD->name,
            settable: true,
        ), $github);
    }

    public function testFrameworkInternalSecretsAreAbsent(): void
    {
        FullServiceKeyTestHilos::mount();
        $catalog = new ServiceKeyCatalog();

        foreach ([
            EnvConstants::DB_PASSWORD->name,
            EnvConstants::DB_ROOT_PASSWORD->name,
            EnvConstants::DB_SECONDARY_PASSWORD->name,
            EnvConstants::HILOS_WEBAUTHN_CHALLENGE_SECRET->name,
            'OAUTH_STATE_SECRET',
        ] as $key) {
            self::assertNull($catalog->row($key));
        }
    }

    public function testEnvSourceFollowsTheCurrentNonEmptyValue(): void
    {
        ServiceKeyTestHilos::mount();
        $code = EnvConstants::MAIL_SMTP_USERNAME->name;
        $catalog = new ServiceKeyCatalog();
        Hilos::$env = new ServiceKeyTestEnv($code, '0');
        $row = $catalog->row($code);
        self::assertNotNull($row);
        self::assertSame(ServiceKeySource::ENV, $row->source);

        Hilos::$env = new ServiceKeyTestEnv($code, '');
        $row = $catalog->row($code);
        self::assertNotNull($row);
        self::assertSame(ServiceKeySource::NONE, $row->source);
    }

    public function testModelProviderSourcesFollowTheirOwnEnvironmentVariables(): void
    {
        FullServiceKeyTestHilos::mount();
        $catalog = new ServiceKeyCatalog();
        $codes = [
            EnvConstants::LLM_EXTERNAL_API_KEY->name,
            EnvConstants::LLM_OPENAI_API_KEY->name,
            EnvConstants::LLM_CLAUDE_API_KEY->name,
        ];

        foreach ($codes as $configuredCode) {
            Hilos::$env = new ServiceKeyTestEnv($configuredCode, 'configured-model-key');

            foreach ($codes as $code) {
                $row = $catalog->row($code);
                self::assertNotNull($row);
                self::assertSame($code === $configuredCode ? ServiceKeySource::ENV : ServiceKeySource::NONE, $row->source, $code);
            }
        }
    }

    public function testUnservedPagesAreOmittedFromEveryRowFamily(): void
    {
        ProjectWithoutPagesServiceKeyTestHilos::mount();
        Hilos::$env = new EnvAccessor(ServiceKeyTestEnvCatalog::class);
        $catalog = new ServiceKeyCatalog();

        foreach ([
            EnvConstants::MAIL_SMTP_PASSWORD->name,
            EnvConstants::LLM_EXTERNAL_API_KEY->name,
            EnvConstants::LLM_OPENAI_API_KEY->name,
            EnvConstants::LLM_CLAUDE_API_KEY->name,
            ServiceKeyTestProjectCatalog::WITH_SECTION,
            OAuthProviderPreset::GITHUB->value,
        ] as $code) {
            $row = $catalog->row($code);
            self::assertNotNull($row);
            self::assertNull($row->section);
        }
        self::assertSame(EnvConstants::MAIL_SMTP_USERNAME->name, $catalog->row(OAuthProviderPreset::GITHUB->value)?->envKey);
    }
}

class ServiceKeyTestHilos extends Hilos
{
    protected const string NOTIFICATION_CHANNEL_REGISTRY = ServiceKeyTestMailRegistry::class;

    /** Captures the fixture facade for framework catalog reads. */
    public static function mount(): void
    {
        static::initBrowser();
    }

    /** Restores the base facade and clears the fixture's browser context. */
    public static function unmount(): void
    {
        Hilos::initBrowser();
        Hilos::resetBrowser();
    }

    /**
     * @return HilosDbContext Unused by this fixture
     */
    protected static function createDb(): HilosDbContext
    {
        throw new LogicException('The service key fixture does not use a database.');
    }
}

final class FullServiceKeyTestHilos extends ServiceKeyTestHilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION => ServiceKeyTestPage::class,
        HilosPageConstants::HILOS_SETTINGS => ServiceKeyTestPage::class,
        HilosPageConstants::HILOS_BACKUP => ServiceKeyTestPage::class,
    ];

    protected const string NOTIFICATION_CHANNEL_REGISTRY = ServiceKeyTestFullDeliveryRegistry::class;
    protected const string CODE_CHANNEL_REGISTRY = ServiceKeyTestTelegramRegistry::class;
    protected const array FEATURES = [HilosFeature::BACKUP];
}

final class SmsCodeServiceKeyTestHilos extends ServiceKeyTestHilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION => ServiceKeyTestPage::class,
    ];

    protected const string CODE_CHANNEL_REGISTRY = ServiceKeyTestSmsCodeRegistry::class;
}

class ProjectServiceKeyTestHilos extends ServiceKeyTestHilos
{
    public const array PAGES = [
        ServiceKeyTestPage::PAGE => ServiceKeyTestPage::class,
        HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER => ServiceKeyTestPage::class,
    ];

    protected const string SERVICE_KEY_CATALOG = ServiceKeyTestProjectCatalog::class;
    protected const string PAGE_CATALOG = ServiceKeyTestPageCatalog::class;
    protected const string OAUTH_PROVIDER_DIRECTORY = ServiceKeyTestProviderDirectory::class;
}

final class ProjectWithoutPagesServiceKeyTestHilos extends ProjectServiceKeyTestHilos
{
    public const array PAGES = [];

    protected const string OAUTH_PROVIDER_DIRECTORY = ServiceKeyTestStringEnvProviderDirectory::class;
}

final class ServiceKeyTestPage extends AbstractPage
{
    public const string PAGE = 'billing_configuration';

    /**
     * @param string $acceptKey Unused browser connection key
     * @param PageRouteParams $params Unused route parameters
     * @return ?PagePayload This route fixture supplies no payload
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): ?PagePayload
    {
        return null;
    }
}

final class ServiceKeyTestFullDeliveryRegistry extends ServiceKeyTestMailRegistry
{
    /**
     * @return array<string, AbstractDeliveryChannel> All optional delivery channels
     */
    protected static function channels(): array
    {
        return parent::channels() + [
            SmsDeliveryChannel::NAME => new SmsDeliveryChannel(),
            PushDeliveryChannel::NAME => new PushDeliveryChannel(),
        ];
    }
}

final class ServiceKeyTestTelegramRegistry extends CodeChannelRegistry
{
    /**
     * @return array<string, CodeChannel> Telegram code fixture
     */
    protected static function channels(): array
    {
        return [TelegramCodeChannel::NAME => new TelegramCodeChannel()];
    }
}

final class ServiceKeyTestSmsCodeRegistry extends CodeChannelRegistry
{
    /**
     * @return array<string, CodeChannel> SMS code fixture
     */
    protected static function channels(): array
    {
        return [SmsCodeChannel::NAME => new SmsCodeChannel()];
    }
}

final class ServiceKeyTestProjectCatalog implements CatalogProviderInterface
{
    public const string WITH_SECTION = 'BILLING_API_TOKEN';
    public const string WITHOUT_SECTION = 'BILLING_WEBHOOK_TOKEN';

    /**
     * @return array<string, array<string, mixed>> Framework entries and two billing keys
     */
    public static function getCatalog(): array
    {
        return array_replace(ServiceKeyCatalogStub::getCatalog(), [
            self::WITH_SECTION => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'Billing token',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => 'Billing',
                ServiceKeyCatalogConstants::ENTRY_PAGE => ServiceKeyTestPage::PAGE,
            ],
            self::WITHOUT_SECTION => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'Billing webhook token',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => 'Billing',
            ],
        ]);
    }
}

final class ServiceKeyTestPageCatalog implements PageCatalogProviderInterface
{
    /**
     * @return array<string, array{label: string, lead: string}> Billing page identity
     */
    public static function pages(): array
    {
        return [
            ServiceKeyTestPage::PAGE => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Billing configuration',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Configure billing.',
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

final class ServiceKeyTestStringEnvProviderDirectory extends OAuthProviderDirectory
{
    /**
     * @return array<string, OAuthProviderDescriptor> A provider naming its secret with a string
     */
    protected static function providers(): array
    {
        return [
            OAuthProviderPreset::GITHUB->value => OAuthProviderDescriptor::fromPreset(
                OAuthProviderPreset::GITHUB,
                'GitHub',
                envClientSecretKey: EnvConstants::MAIL_SMTP_USERNAME->name,
            ),
        ];
    }
}

final class ServiceKeyTestEnv extends EnvAccessor
{
    /**
     * @param string $key Environment variable set by the fixture
     * @param string $value Effective value of that variable
     */
    public function __construct(
        private readonly string $key,
        private readonly string $value,
    ) {
        parent::__construct(ServiceKeyTestEnvCatalog::class);
    }

    /**
     * @param string $key Environment variable being read
     * @return mixed Fixture value or catalog default
     */
    public function effectiveValueFor(string $key): mixed
    {
        return $key === $this->key ? $this->value : parent::effectiveValueFor($key);
    }
}

final class ServiceKeyTestEnvCatalog implements CatalogProviderInterface
{
    /**
     * @return array<string, array<string, mixed>> Environment metadata for framework and billing keys
     */
    public static function getCatalog(): array
    {
        $billingKey = [
            EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_STRING,
            EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => '',
            EnvCatalogConstants::CATALOG_ENTRY_SENSITIVE => true,
        ];

        $catalog = EnvCatalogStub::getCatalog();
        unset($catalog[EnvConstants::OAUTH_ENDPOINT_URL->name]);

        return $catalog + [
            ServiceKeyTestProjectCatalog::WITH_SECTION => $billingKey,
            ServiceKeyTestProjectCatalog::WITHOUT_SECTION => $billingKey,
        ];
    }
}
