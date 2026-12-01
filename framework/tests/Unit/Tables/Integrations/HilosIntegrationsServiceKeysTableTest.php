<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Tables\Integrations;

use Hilos\AdminViewMode\WireField;
use Hilos\Auth\AuthMethodKey;
use Hilos\Auth\OAuth\OAuthProviderDescriptor;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosPageConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\OAuthProvider as EntityOAuthProvider;
use Hilos\Database\Object\Item\OAuthProvider as ObjectOAuthProvider;
use Hilos\Database\View\Collection\OAuthProviders;
use Hilos\Database\View\Item\OAuthProvider;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalog;
use Hilos\Integrations\ServiceKey\ServiceKeyRow;
use Hilos\Integrations\ServiceKey\ServiceKeySource;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Notification\Delivery\AbstractDeliveryChannel;
use Hilos\Notification\Delivery\DeliveryChannelRegistry;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsSecretsPage;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;
use PHPUnit\Framework\TestCase;
use stdClass;

final class HilosIntegrationsServiceKeysTableTest extends TestCase
{
    private const int GOOGLE_ROW_ID = 1;
    private const string ENV_VALUE = 'configured-mail-user';
    private const string PROVIDER_SECRET = 'configured-google-secret';

    private ?HilosDbContext $previousDb;
    private ?EnvAccessor $previousEnv;
    private ?BrowserContext $previousBrowser;
    /** @var class-string<Hilos> Facade bound before the test */
    private string $previousFacade;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousEnv = Hilos::$env;
        $this->previousBrowser = Hilos::$browser;
        $this->previousFacade = Hilos::appClass();
        ServiceKeysTableTestHilos::initBrowser();

        $env = $this->getMockBuilder(EnvAccessor::class)->onlyMethods(['effectiveValueFor'])->getMock();
        $env->method('effectiveValueFor')->willReturnCallback(
            // external-boundary: the env accessor returns an empty string for an unset optional key
            static fn(string $key): string => $key === EnvConstants::MAIL_SMTP_USERNAME->name ? self::ENV_VALUE : '',
        );
        Hilos::$env = $env;
        $this->mountGoogleRow(true);
    }

    protected function tearDown(): void
    {
        Hilos::$db = $this->previousDb;
        Hilos::$env = $this->previousEnv;
        $this->previousFacade::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        parent::tearDown();
    }

    public function testTheOpeningWindowProjectsEveryCatalogRowInAscendingLabelOrder(): void
    {
        $table = new HilosIntegrationsServiceKeysTable();
        $catalog = (new ServiceKeyCatalog())->rows();
        usort($catalog, static fn(ServiceKeyRow $a, ServiceKeyRow $b): int => strnatcasecmp($a->label, $b->label));
        $openingSort = $table->defaultSort();
        $snapshot = $table->getPage(new TableQueryDTO(limit: $table->windowSize(), sort: $openingSort));

        self::assertSame(25, $table->windowSize());
        self::assertEquals(TableSortOrderDTO::of(new TableSortDTO('label', TableConstants::ORDER_ASC)), $openingSort);
        self::assertCount(count($catalog), $snapshot->rows);
        foreach ($snapshot->rows as $index => $row) {
            $key = $catalog[$index];
            self::assertSame($key->code, $row->getRowKey());
            self::assertEquals([
                BrowserPageSignalData::rowKey => $key->code,
                BrowserPageSignalData::sources => ['key' => [
                    'code' => $key->code,
                    'label' => $key->label,
                    'service' => $key->service,
                    'sectionPage' => $key->section?->page,
                    'sectionParams' => (object) ($key->section?->params ?? []),
                    'sectionLabel' => $key->section?->label,
                    'section' => match ($key->section?->page) {
                        HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION => HilosPageConstants::HILOS_COMMUNICATIONS,
                        HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER => HilosPageConstants::HILOS_SECURITY,
                        default => 'none',
                    },
                    'source' => $key->source->value,
                    'settable' => $key->settable,
                ]],
            ], $table->browserRow($row));
        }
    }

    public function testSectionParamsIsAJsonObjectAndConfiguredValuesAreAbsent(): void
    {
        $table = new HilosIntegrationsServiceKeysTable();

        foreach ($table->getFullSnapshot()->rows as $row) {
            $json = json_encode($table->browserRow($row), JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString(self::ENV_VALUE, $json);
            self::assertStringNotContainsString(self::PROVIDER_SECRET, $json);

            $fields = json_decode($json, flags: JSON_THROW_ON_ERROR)->sources->key;
            self::assertInstanceOf(stdClass::class, $fields->sectionParams);
            if ($row->getRowKey() === OAuthProviderPreset::GOOGLE->value) {
                self::assertSame(['providerId' => 'google'], (array) $fields->sectionParams);
                self::assertTrue($fields->settable);
            }
            if ($row->getRowKey() === EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name) {
                self::assertSame([], (array) $fields->sectionParams);
                self::assertNull($fields->sectionPage);
                self::assertNull($fields->sectionLabel);
                self::assertSame('none', $fields->section);
                self::assertFalse($fields->settable);
            }
        }
    }

    public function testFilterValuesAreExactAndEmptyFiltersLeaveTheRows(): void
    {
        self::assertSame(
            [EnvConstants::MAIL_SMTP_USERNAME->name],
            $this->keys(new TableQueryDTO(filter: [
                'source' => 'env',
                'section' => HilosPageConstants::HILOS_COMMUNICATIONS,
            ])),
        );
        self::assertSame(
            [OAuthProviderPreset::GOOGLE->value, OAuthProviderPreset::GITHUB->value],
            $this->keys(new TableQueryDTO(filter: ['source' => '', 'section' => HilosPageConstants::HILOS_SECURITY])),
        );
        self::assertSame([], $this->keys(new TableQueryDTO(filter: ['source' => 'en'])));
        self::assertSame(
            $this->keys(new TableQueryDTO()),
            $this->keys(new TableQueryDTO(filter: ['source' => '', 'section' => ''])),
        );
    }

    public function testSearchFindsTheLabelCodeAndServiceAndKeyCanBeSorted(): void
    {
        self::assertSame([EnvConstants::MAIL_SMTP_USERNAME->name], $this->keys(new TableQueryDTO(search: 'smtp user name', filter: [
            'section' => HilosPageConstants::HILOS_COMMUNICATIONS,
        ])));
        self::assertSame([EnvConstants::LLM_EXTERNAL_API_KEY->name], $this->keys(new TableQueryDTO(search: 'llm_external')));
        self::assertSame([OAuthProviderPreset::GOOGLE->value], $this->keys(new TableQueryDTO(search: 'sign-in with google')));

        self::assertSame(
            [EnvConstants::MAIL_SMTP_PASSWORD->name, EnvConstants::MAIL_SMTP_USERNAME->name],
            $this->keys(new TableQueryDTO(
                sort: TableSortOrderDTO::of(new TableSortDTO('label')),
                filter: ['section' => HilosPageConstants::HILOS_COMMUNICATIONS],
            )),
        );
        self::assertSame(
            [EnvConstants::MAIL_SMTP_USERNAME->name, EnvConstants::MAIL_SMTP_PASSWORD->name],
            $this->keys(new TableQueryDTO(
                sort: TableSortOrderDTO::of(new TableSortDTO('label', TableConstants::ORDER_DESC)),
                filter: ['section' => HilosPageConstants::HILOS_COMMUNICATIONS],
            )),
        );
    }

    public function testFacetsCountSearchAndOtherFilters(): void
    {
        $table = new HilosIntegrationsServiceKeysTable();
        $counts = $table->facetCounts($table->scopeSearch(new TableQueryDTO(search: 'smtp', filter: [
            'source' => ServiceKeySource::ENV->value,
            'section' => HilosPageConstants::HILOS_COMMUNICATIONS,
        ])), [
            'source' => array_column(ServiceKeySource::cases(), 'value'),
            'section' => [HilosPageConstants::HILOS_COMMUNICATIONS, HilosPageConstants::HILOS_SECURITY, 'none'],
            'label' => ['SMTP user name'],
        ]);

        self::assertSame(['source', 'section'], array_keys($counts));
        self::assertSame(2, $counts['source'][TableConstants::FACET_KEY_ANY]->count);
        self::assertTrue($counts['source'][TableConstants::FACET_KEY_ANY]->exact);
        self::assertSame([0, 1, 1], array_column($counts['source'][TableConstants::FACET_KEY_OPTIONS], 'count'));
        self::assertSame(1, $counts['section'][TableConstants::FACET_KEY_ANY]->count);
        self::assertSame([1, 0, 0], array_column($counts['section'][TableConstants::FACET_KEY_OPTIONS], 'count'));
    }

    public function testContainsRowUsesTheWindowFiltersAndSearch(): void
    {
        $table = new HilosIntegrationsServiceKeysTable();
        $query = $table->scopeSearch(new TableQueryDTO(search: 'sign-in with google', filter: [
            'source' => ServiceKeySource::HERE->value,
            'section' => HilosPageConstants::HILOS_SECURITY,
        ]));

        self::assertTrue($table->containsRow(OAuthProviderPreset::GOOGLE->value, $query));
        self::assertFalse($table->containsRow(OAuthProviderPreset::GITHUB->value, $query));
        self::assertFalse($table->containsRow(OAuthProviderPreset::GOOGLE->value, $query->withFilter('source', ServiceKeySource::ENV->value)));
    }

    public function testOAuthFactsRebuildTheDeclaredProviderFromItsCurrentSource(): void
    {
        $table = new HilosIntegrationsServiceKeysTable();
        $change = SourceChange::dbUpdated(HilosDbContext::oauthProviders, (string) self::GOOGLE_ROW_ID, []);

        foreach ([[false, 'none'], [true, 'here']] as [$secretSet, $source]) {
            $this->mountGoogleRow($secretSet);
            $mutation = $table->buildMutationForSourceEvent($change);

            self::assertNotNull($mutation);
            self::assertSame(TableMutationType::Update, $mutation->type);
            self::assertSame(OAuthProviderPreset::GOOGLE->value, $mutation->rowKey);
            self::assertSame($source, $mutation->row->toArray()['source']);
            self::assertTrue($mutation->row->toArray()['settable']);
        }

        self::assertNull($table->buildMutationForSourceEvent(SourceChange::dbUpdated(HilosDbContext::oauthProviders, '2', [
            EntityOAuthProvider::provider_key => AuthMethodKey::OAUTH_PREFIX . 'undeclared',
        ])));
        self::assertNull($table->buildMutationForSourceEvent(SourceChange::dbUpdated(HilosDbContext::oauthProviders, '2', [])));
        self::assertNull($table->buildMutationForSourceEvent(SourceChange::dbUpdated(HilosDbContext::settings, '1', [])));
    }

    public function testEveryWireFieldIsVisibleToAViewer(): void
    {
        self::assertEquals(
            array_fill_keys(
                ['code', 'label', 'service', 'sectionPage', 'sectionParams', 'sectionLabel', 'section', 'source', 'settable'],
                WireField::notPersonal(),
            ),
            (new HilosIntegrationsServiceKeysTable())->wireFields(),
        );
    }

    /**
     * @param TableQueryDTO $query Requested window
     * @return list<string|int|null> Keys in window order
     */
    private function keys(TableQueryDTO $query): array
    {
        return array_map(
            static fn($row): string|int|null => $row->getRowKey(),
            (new HilosIntegrationsServiceKeysTable())->getPage($query)->rows,
        );
    }

    private function mountGoogleRow(bool $secretSet): void
    {
        $key = OAuthProviderPreset::GOOGLE->value;
        $row = $this->createMock(OAuthProvider::class);
        $row->method('__get')->with(ObjectOAuthProvider::providerKey)->willReturn($key);
        $row->method('hasClientSecret')->willReturn($secretSet);
        $row->expects(self::never())->method('readClientSecret')->willReturn(self::PROVIDER_SECRET);

        $providers = $this->createStub(OAuthProviders::class);
        $providers->method('offsetExists')->willReturnCallback(static fn(mixed $id): bool => $id === $key || $id === self::GOOGLE_ROW_ID);
        $providers->method('offsetGet')->willReturnMap([[$key, $row], [self::GOOGLE_ROW_ID, $row]]);
        $db = $this->createStub(HilosDbContext::class);
        $db->method('__get')->willReturnMap([[HilosDbContext::oauthProviders, $providers]]);
        Hilos::$db = $db;
    }
}

abstract class ServiceKeysTableTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION => AbstractHilosIntegrationsSecretsPage::class,
        HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER => AbstractHilosIntegrationsSecretsPage::class,
    ];

    protected const string NOTIFICATION_CHANNEL_REGISTRY = ServiceKeysTableTestMailRegistry::class;
    protected const string OAUTH_PROVIDER_DIRECTORY = ServiceKeysTableTestProviders::class;
}

final class ServiceKeysTableTestMailRegistry extends DeliveryChannelRegistry
{
    /** @return array<string, AbstractDeliveryChannel> Mail delivery fixture */
    protected static function channels(): array
    {
        return [MailDeliveryChannel::NAME => new MailDeliveryChannel()];
    }
}

final class ServiceKeysTableTestProviders extends OAuthProviderDirectory
{
    /** @return array<string, OAuthProviderDescriptor> Providers in declaration order */
    protected static function providers(): array
    {
        return [
            OAuthProviderPreset::GOOGLE->value => OAuthProviderDescriptor::fromPreset(OAuthProviderPreset::GOOGLE, 'Google'),
            OAuthProviderPreset::GITHUB->value => OAuthProviderDescriptor::fromPreset(OAuthProviderPreset::GITHUB, 'GitHub'),
        ];
    }
}
