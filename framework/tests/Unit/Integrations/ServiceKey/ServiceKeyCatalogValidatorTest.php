<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Integrations\ServiceKey;

use Hilos\Auth\OAuth\OAuthProviderConfig;
use Hilos\Auth\OAuth\OAuthProviderDescriptor;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\Config\PageAgentIndexKey;
use Hilos\Core\Page\Config\PageAgentIndexSource;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Topology\Exception\InvalidTopologyException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogProviderInterface;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Hilos;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalogConstants;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalogStub;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalogValidator;
use Hilos\Integrations\ServiceKey\ServiceKeyUse;
use Hilos\Pages\AbstractHilosAnalyticsPage;
use Hilos\Pages\AbstractHilosProfilePage;
use Hilos\Pages\Communications\AbstractHilosCommunicationsChannelConfigurationPage;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Tests startup validation of service key declarations without mounting runtime state.
 */
final class ServiceKeyCatalogValidatorTest extends TestCase
{
    /** Accepts inherited service keys and an OAuth directory with optional env keys. */
    public function testAcceptsAValidProjectBeforeMounting(): void
    {
        self::assertSame([], new ServiceKeyCatalogValidator()->errors(ValidServiceKeyValidationHilos::class));
        ValidServiceKeyValidationHilos::validateTopology();
    }

    /** Refuses a service key catalog class that does not provide a catalog. */
    public function testRejectsACatalogClassWithoutTheProviderInterface(): void
    {
        $facade = new class extends ServiceKeyValidationHilos {
            protected const string SERVICE_KEY_CATALOG = stdClass::class;
        };

        self::assertSame(
            ['SERVICE_KEY_CATALOG class stdClass must implement CatalogProviderInterface'],
            new ServiceKeyCatalogValidator()->errors($facade::class),
        );
    }

    /** Collects declaration errors and uses the project's env override of a framework key. */
    public function testReportsServiceKeyDeclarationErrors(): void
    {
        self::assertSame([
            'SERVICE_KEY_CATALOG[UNDECLARED_SERVICE_KEY] must carry a non-empty label and service',
            'SERVICE_KEY_CATALOG[UNDECLARED_SERVICE_KEY] use must be a ServiceKeyUse case',
            'SERVICE_KEY_CATALOG[UNDECLARED_SERVICE_KEY]: env variable is not in ENV_CATALOG',
            'SERVICE_KEY_CATALOG[MAIL_SMTP_USERNAME] declares both use and page',
            'SERVICE_KEY_CATALOG[MAIL_SMTP_USERNAME] names page ' . HilosPageConstants::HILOS_SETTINGS . ' the project does not serve',
            'SERVICE_KEY_CATALOG[MAIL_SMTP_USERNAME]: env variable must be declared sensitive',
            'SERVICE_KEY_CATALOG[MAIL_SMTP_USERNAME]: env variable must carry no default value: '
                . 'a key to an outside service is kept in env or set in Integrations',
        ], new ServiceKeyCatalogValidator()->errors(InvalidServiceKeyValidationHilos::class));
    }

    /** Applies the same env requirements to the secret named by each OAuth provider. */
    public function testReportsOAuthSecretEnvErrors(): void
    {
        self::assertSame([
            'OAUTH_PROVIDER_DIRECTORY[oauth:github]: client secret env variable is not in ENV_CATALOG',
            'OAUTH_PROVIDER_DIRECTORY[oauth:google]: client secret env variable must be declared sensitive',
            'OAUTH_PROVIDER_DIRECTORY[oauth:google]: client secret env variable must carry no default value: '
                . 'a key to an outside service is kept in env or set in Integrations',
        ], new ServiceKeyCatalogValidator()->errors(InvalidOAuthEnvServiceKeyValidationHilos::class));
    }

    /** Rejects per-node declarations for both kinds of env-backed service keys. */
    public function testRejectsPerNodeServiceKeyAndOAuthSecret(): void
    {
        $facade = new class extends ServiceKeyValidationHilos {
            protected const string ENV_CATALOG = PerNodeServiceKeyValidationEnvCatalog::class;
            protected const string OAUTH_PROVIDER_DIRECTORY = ServiceKeyValidationDirectory::class;
        };

        self::assertSame([
            'SERVICE_KEY_CATALOG[MAIL_SMTP_PASSWORD]: env variable must not be per_node: service keys are shared across nodes',
            'OAUTH_PROVIDER_DIRECTORY[oauth:google]: client secret env variable must not be per_node: service keys are shared across nodes',
        ], new ServiceKeyCatalogValidator()->errors($facade::class));
    }

    public function testRejectsEnvMetadataThatPreventsOptionalStringReads(): void
    {
        self::assertSame([
            'SERVICE_KEY_CATALOG[MAIL_SMTP_PASSWORD]: env variable type must be string',
            'SERVICE_KEY_CATALOG[SMS_API_KEY]: env variable default_value must be omitted or an empty string',
            'SERVICE_KEY_CATALOG[WATCHDOG_ALERT_SMTP_PASSWORD]: env variable throw_if_missing must be false when default_value is omitted',
            'OAUTH_PROVIDER_DIRECTORY[oauth:google]: client secret env variable type must be string',
            'OAUTH_PROVIDER_DIRECTORY[oauth:google]: client secret env variable default_value must be omitted or an empty string',
        ], new ServiceKeyCatalogValidator()->errors(OptionalStringServiceKeyValidationHilos::class));
    }

    public function testRejectsAnSmsLabelOverrideThatDropsTheFrameworkConsumer(): void
    {
        $facade = new class extends ServiceKeyValidationHilos {
            protected const string SERVICE_KEY_CATALOG = SmsLabelServiceKeyValidationCatalog::class;
        };

        self::assertSame([
            'SERVICE_KEY_CATALOG[SMS_API_KEY] use must be a ServiceKeyUse case',
        ], new ServiceKeyCatalogValidator()->errors($facade::class));
    }

    /** Accepts pages with subscription context and reports the page without a catalog label. */
    public function testProjectSectionsRequireAPageCatalogLabel(): void
    {
        self::assertSame([
            'SERVICE_KEY_CATALOG[SUPPORT_API_TOKEN] names page ' . ServiceKeyValidationUncatalogedPage::PAGE
                . ' that has no label in PAGE_CATALOG',
        ], new ServiceKeyCatalogValidator()->errors(PageServiceKeyValidationHilos::class));
    }

    /** Refuses an action host even when the project gives it a page catalog label. */
    public function testProjectSectionsRejectActionHosts(): void
    {
        $facade = new class extends PageServiceKeyValidationHilos {
            public const array PAGES = [
                ...parent::PAGES,
                ServiceKeyValidationBillingActionHostPage::PAGE => ServiceKeyValidationBillingActionHostPage::class,
            ];
        };

        self::assertContains(
            'SERVICE_KEY_CATALOG[BILLING_API_TOKEN] names page ' . ServiceKeyValidationBillingActionHostPage::PAGE
                . ' that only hosts actions',
            new ServiceKeyCatalogValidator()->errors($facade::class),
        );
    }

    /** Reports a recipe mistake along with independent catalog and topology errors. */
    public function testReportsARecipeSecretWithOtherTopologyErrors(): void
    {
        try {
            InvalidRecipeServiceKeyValidationHilos::validateTopology();
            self::fail('Expected topology validation to reject the declarations');
        } catch (InvalidTopologyException $e) {
            self::assertStringContainsString('PAGE_CATALOG class stdClass must implement', $e->getMessage());
            self::assertStringContainsString(
                'SERVICE_KEY_CATALOG[UNDECLARED_SERVICE_KEY]: env variable is not in ENV_CATALOG',
                $e->getMessage(),
            );
            self::assertStringContainsString(
                "OAuth provider 'oauth:custom': a hand-built recipe carries no client secret; keep it in env or set it in Integrations",
                $e->getMessage(),
            );
            self::assertStringNotContainsString(InvalidRecipeServiceKeyValidationDirectory::CLIENT_SECRET, $e->getMessage());
            self::assertStringNotContainsString(InvalidServiceKeyValidationEnvCatalog::DEFAULT_VALUE, $e->getMessage());
        }
    }
}

abstract class ServiceKeyValidationHilos extends Hilos
{
    /** @return HilosDbContext Unused by declaration validation */
    protected static function createDb(): HilosDbContext
    {
        throw new LogicException('Topology validation must not create a database context');
    }
}

final class ValidServiceKeyValidationHilos extends ServiceKeyValidationHilos
{
    protected const string ENV_CATALOG = ValidServiceKeyValidationEnvCatalog::class;
    protected const string OAUTH_PROVIDER_DIRECTORY = ServiceKeyValidationDirectory::class;
}

class InvalidServiceKeyValidationHilos extends ServiceKeyValidationHilos
{
    protected const string ENV_CATALOG = InvalidServiceKeyValidationEnvCatalog::class;
    protected const string SERVICE_KEY_CATALOG = InvalidServiceKeyValidationCatalog::class;
}

final class InvalidOAuthEnvServiceKeyValidationHilos extends ServiceKeyValidationHilos
{
    protected const string ENV_CATALOG = InvalidOAuthServiceKeyValidationEnvCatalog::class;
    protected const string OAUTH_PROVIDER_DIRECTORY = InvalidOAuthServiceKeyValidationDirectory::class;
}

final class OptionalStringServiceKeyValidationHilos extends ServiceKeyValidationHilos
{
    protected const string ENV_CATALOG = OptionalStringServiceKeyValidationEnvCatalog::class;
    protected const string OAUTH_PROVIDER_DIRECTORY = ServiceKeyValidationDirectory::class;
}

class PageServiceKeyValidationHilos extends ServiceKeyValidationHilos
{
    public const array PAGES = [
        ServiceKeyValidationChannelPage::PAGE => ServiceKeyValidationChannelPage::class,
        ServiceKeyValidationProfilePage::PAGE => ServiceKeyValidationProfilePage::class,
        ServiceKeyValidationAnalyticsPage::PAGE => ServiceKeyValidationAnalyticsPage::class,
        ServiceKeyValidationUncatalogedPage::PAGE => ServiceKeyValidationUncatalogedPage::class,
        ServiceKeyValidationBillingPage::PAGE => ServiceKeyValidationBillingPage::class,
    ];

    protected const string ENV_CATALOG = PageServiceKeyValidationEnvCatalog::class;
    protected const string SERVICE_KEY_CATALOG = PageServiceKeyValidationCatalog::class;
    protected const string PAGE_CATALOG = ServiceKeyValidationPageCatalog::class;
}

final class ServiceKeyValidationChannelPage extends AbstractHilosCommunicationsChannelConfigurationPage
{
}

final class ServiceKeyValidationProfilePage extends AbstractHilosProfilePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = 'project';
}

final class ServiceKeyValidationAnalyticsPage extends AbstractHilosAnalyticsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_ANALYTICS;
}

final class ServiceKeyValidationUncatalogedPage extends AbstractPage
{
    public const string PAGE = 'support_configuration';
}

class ServiceKeyValidationBillingPage extends AbstractPage
{
    public const string PAGE = 'billing_configuration';

    public const PageReach REACH = PageReach::ROUTE;

    public const string SUBSCRIPTION_AGENT_TYPE = 'billing_account';

    public const array SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::PARAM,
        PageAgentIndexKey::PARAM => 'accountId',
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => 'project',
    ];
}

final class ServiceKeyValidationBillingActionHostPage extends ServiceKeyValidationBillingPage
{
    public const PageReach REACH = PageReach::ACTION_HOST;

    public const array SUBSCRIPTION_AGENT_INDEX = [];
}

final class ServiceKeyValidationPageCatalog implements PageCatalogProviderInterface
{
    /** @return array<string, array{label: string, lead: string}> Billing page identity */
    public static function pages(): array
    {
        return [
            ServiceKeyValidationBillingPage::PAGE => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Billing configuration',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Configure billing.',
            ],
        ];
    }

    /** @return list<array{title: string, description: string, items: list<string>}> No dashboard sections */
    public static function dashboardSections(): array
    {
        return [];
    }
}

final class InvalidRecipeServiceKeyValidationHilos extends InvalidServiceKeyValidationHilos
{
    protected const string PAGE_CATALOG = stdClass::class;
    protected const string OAUTH_PROVIDER_DIRECTORY = InvalidRecipeServiceKeyValidationDirectory::class;
}

final class InvalidServiceKeyValidationCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Incomplete and conflicting key declarations */
    public static function getCatalog(): array
    {
        return [
            'UNDECLARED_SERVICE_KEY' => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => '',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => 'Outside service',
                ServiceKeyCatalogConstants::ENTRY_USE => ServiceKeyUse::EMAIL->value,
            ],
            EnvConstants::MAIL_SMTP_USERNAME->name => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'SMTP username',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => 'Mail server',
                ServiceKeyCatalogConstants::ENTRY_USE => ServiceKeyUse::EMAIL,
                ServiceKeyCatalogConstants::ENTRY_PAGE => HilosPageConstants::HILOS_SETTINGS,
            ],
        ];
    }
}

final class ValidServiceKeyValidationEnvCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Inherited env plus a project OAuth credential */
    public static function getCatalog(): array
    {
        return array_replace(EnvCatalogStub::getCatalog(), [
            ServiceKeyValidationDirectory::GOOGLE_CLIENT_SECRET => [
                EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_STRING,
                EnvCatalogConstants::CATALOG_ENTRY_SENSITIVE => true,
            ],
            EnvConstants::MAIL_SMTP_PASSWORD->name => [
                EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_STRING,
                EnvCatalogConstants::CATALOG_ENTRY_SENSITIVE => true,
                EnvCatalogConstants::CATALOG_ENTRY_PER_NODE => false,
                EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => '',
                EnvCatalogConstants::CATALOG_ENTRY_THROW_IF_MISSING => true,
            ],
        ]);
    }
}

final class PerNodeServiceKeyValidationEnvCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Two valid service key declarations marked as per-node */
    public static function getCatalog(): array
    {
        $catalog = ValidServiceKeyValidationEnvCatalog::getCatalog();
        $catalog[EnvConstants::MAIL_SMTP_PASSWORD->name][EnvCatalogConstants::CATALOG_ENTRY_PER_NODE] = true;
        $catalog[ServiceKeyValidationDirectory::GOOGLE_CLIENT_SECRET][EnvCatalogConstants::CATALOG_ENTRY_PER_NODE] = true;

        return $catalog;
    }
}

final class OptionalStringServiceKeyValidationEnvCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Env declarations with incompatible types and missing-value rules */
    public static function getCatalog(): array
    {
        $catalog = EnvCatalogStub::getCatalog();
        $catalog[EnvConstants::MAIL_SMTP_PASSWORD->name][EnvCatalogConstants::CATALOG_ENTRY_TYPE] = EnvCatalogConstants::TYPE_INTEGER;
        $catalog[EnvConstants::SMS_API_KEY->name][EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE] = null;
        unset($catalog[EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name][EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE]);
        $catalog[EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name][EnvCatalogConstants::CATALOG_ENTRY_THROW_IF_MISSING] = true;
        $catalog[ServiceKeyValidationDirectory::GOOGLE_CLIENT_SECRET] = [
            EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_INTEGER,
            EnvCatalogConstants::CATALOG_ENTRY_SENSITIVE => true,
            EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => null,
        ];

        return $catalog;
    }
}

final class SmsLabelServiceKeyValidationCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> A project caption override that forgot to copy the consumer */
    public static function getCatalog(): array
    {
        return array_replace(ServiceKeyCatalogStub::getCatalog(), [
            EnvConstants::SMS_API_KEY->name => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'SMS provider API key',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => 'SMS gateway',
            ],
        ]);
    }
}

final class PageServiceKeyValidationCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Project keys pointing at three served pages */
    public static function getCatalog(): array
    {
        $catalog = [];
        foreach ([
            'CHANNEL_API_TOKEN' => ServiceKeyValidationChannelPage::PAGE,
            'PROFILE_API_TOKEN' => ServiceKeyValidationProfilePage::PAGE,
            'ANALYTICS_API_TOKEN' => ServiceKeyValidationAnalyticsPage::PAGE,
            'SUPPORT_API_TOKEN' => ServiceKeyValidationUncatalogedPage::PAGE,
            'BILLING_API_TOKEN' => ServiceKeyValidationBillingPage::PAGE,
        ] as $key => $page) {
            $catalog[$key] = [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'API token',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => 'Outside service',
                ServiceKeyCatalogConstants::ENTRY_PAGE => $page,
            ];
        }

        return $catalog;
    }
}

final class PageServiceKeyValidationEnvCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Env declarations for the project's section keys */
    public static function getCatalog(): array
    {
        return EnvCatalogStub::getCatalog() + array_fill_keys(array_keys(PageServiceKeyValidationCatalog::getCatalog()), [
            EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_STRING,
            EnvCatalogConstants::CATALOG_ENTRY_SENSITIVE => true,
        ]);
    }
}

final class InvalidServiceKeyValidationEnvCatalog implements CatalogProviderInterface
{
    public const string DEFAULT_VALUE = 'example-smtp-user';

    /** @return array<string, array<string, mixed>> Project override that leaves SMTP credentials visible and sets a default */
    public static function getCatalog(): array
    {
        return array_replace(EnvCatalogStub::getCatalog(), [
            EnvConstants::MAIL_SMTP_USERNAME->name => [
                EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_STRING,
                EnvCatalogConstants::CATALOG_ENTRY_SENSITIVE => false,
                EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => self::DEFAULT_VALUE,
            ],
        ]);
    }
}

final class InvalidOAuthServiceKeyValidationEnvCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Env with one missing and one misconfigured OAuth credential */
    public static function getCatalog(): array
    {
        $catalog = EnvCatalogStub::getCatalog();
        unset($catalog[EnvConstants::OAUTH_ENDPOINT_URL->name]);
        $catalog[ServiceKeyValidationDirectory::GOOGLE_CLIENT_SECRET] = [
            EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_STRING,
            EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => 'example-client-secret',
        ];

        return $catalog;
    }
}

class ServiceKeyValidationDirectory extends OAuthProviderDirectory
{
    public const string GOOGLE_CLIENT_SECRET = 'GOOGLE_CLIENT_SECRET';

    /** @return array<string, OAuthProviderDescriptor> OAuth presets with an optional project credential */
    protected static function providers(): array
    {
        return [
            OAuthProviderPreset::GITHUB->value => OAuthProviderDescriptor::fromPreset(OAuthProviderPreset::GITHUB, 'GitHub'),
            OAuthProviderPreset::GOOGLE->value => OAuthProviderDescriptor::fromPreset(
                OAuthProviderPreset::GOOGLE,
                'Google',
                envClientSecretKey: self::GOOGLE_CLIENT_SECRET,
            ),
        ];
    }
}

final class InvalidOAuthServiceKeyValidationDirectory extends ServiceKeyValidationDirectory
{
    /** @return array<string, OAuthProviderDescriptor> Presets with a mistaken GitHub env variable name */
    protected static function providers(): array
    {
        return array_replace(parent::providers(), [
            OAuthProviderPreset::GITHUB->value => OAuthProviderDescriptor::fromPreset(
                OAuthProviderPreset::GITHUB,
                'GitHub',
                envClientSecretKey: EnvConstants::OAUTH_ENDPOINT_URL,
            ),
        ]);
    }
}

final class InvalidRecipeServiceKeyValidationDirectory extends OAuthProviderDirectory
{
    public const string CLIENT_SECRET = 'example-recipe-secret';

    /** @return array<string, OAuthProviderDescriptor> Hand-built provider with a misplaced client secret */
    protected static function providers(): array
    {
        return [
            OAuthProviderDescriptor::fromRecipe(new OAuthProviderConfig(
                key: 'oauth:custom',
                clientId: 'example-client',
                clientSecret: self::CLIENT_SECRET,
                authorizeUrl: 'https://provider.example/authorize',
                tokenUrl: 'https://provider.example/token',
                userInfoUrl: 'https://provider.example/userinfo',
                scope: 'profile',
                redirectUri: '',
                subjectKey: 'sub',
                emailKey: 'email',
                nameKey: 'name',
            ), 'Custom provider'),
        ];
    }
}
