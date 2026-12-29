<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Auth\AccountOperation\AccountErasurePart;
use Hilos\Auth\AccountOperation\AccountErasureProjectOwner;
use Hilos\Auth\AccountOperation\DTO\AccountOperationAskSignalData;
use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Topology\AgentSignalRouteRegistry;
use Hilos\Core\Topology\TopologyValidator;
use Hilos\Core\TruthSource\DbWriterPartition;
use Hilos\Core\TruthSource\DbWriterClaimWidth;
use Hilos\Core\TruthSource\DbWriterTransitionCatalog;
use Hilos\Core\TruthSource\DbWriterTransitionState;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Mail\Delivery\MailDeliveryChannelAgent;
use Hilos\Sms\Delivery\SmsDeliveryChannel;
use Hilos\Sms\Delivery\SmsDeliveryChannelAgent;
use Hilos\Sms\Delivery\SmsRawSendAgent;
use Hilos\Notification\Delivery\AbstractDeliveryChannel;
use Hilos\Notification\Delivery\DeliveryChannelRegistry;
use Hilos\Notification\Library\AbstractNotificationsLibraryAgent;
use Hilos\Users\AccountErasure;
use PHPUnit\Framework\Attributes\DataProvider;
use Hilos\Auth\Throttle\DTO\ThrottleVerdictSignalData;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentCommandConfigKey;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Config\AgentSignalConfigKey;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Config\BrowserGuardKey;
use Hilos\Core\Browser\Config\BrowserGuardType;
use Hilos\Core\Browser\Config\BrowserListConfigKey;
use Hilos\Core\Browser\Config\BrowserListFieldKey;
use Hilos\Core\Browser\Config\BrowserParamKey;
use Hilos\Core\Browser\Config\BrowserParamType;
use Hilos\Core\Browser\Config\BrowserRefKey;
use Hilos\Core\Browser\Config\BrowserRefType;
use Hilos\Core\Browser\Config\BrowserSourceKey;
use Hilos\Core\Browser\Config\BrowserSourceType;
use Hilos\Core\Browser\Config\BrowserSubscriptionError;
use Hilos\Core\Browser\Config\BrowserTableConfigKey;
use Hilos\Core\Browser\Config\BrowserTableFieldKey;
use Hilos\Core\Group\AbstractGroup;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Pages\AbstractHilosProfileDataPage;
use Hilos\Pages\AbstractHilosTermsPage;
use Hilos\Pages\AbstractHilosPrivacyPage;
use Hilos\Pages\AbstractHilosTermsHistoryPage;
use Hilos\Pages\AbstractHilosPrivacyHistoryPage;
use Hilos\Tables\Legal\HilosTermsHistoryTable;
use Hilos\Tables\Legal\HilosPrivacyHistoryTable;
use Hilos\Core\Page\Config\PageAgentIndexKey;
use Hilos\Core\Page\Config\PageAgentIndexSource;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableSnapshotDTO;
use Hilos\Core\Topology\Exception\InvalidTopologyException;
use Hilos\Core\TruthSource\SharedOwnersKey;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceOperations;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogProviderInterface;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Object\Item\Object_;
use Hilos\Database\Object\Objects;
use Hilos\Database\SqlIndexType;
use Hilos\Environment\EnvAccessor;
use Hilos\Runtime\State\Collection\RtStates;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Hilos as HilosFacade;
use Hilos\ProtectedMode\ProtectedModeStubConstants;
use Hilos\ProtectedMode\ProtectedModeStubCopy;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * Unit tests for project topology validation.
 */
final class TopologyValidatorTest extends TestCase
{
    private ?EnvAccessor $previousEnv = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = HilosFacade::$env;
    }

    protected function tearDown(): void
    {
        HilosFacade::$env = $this->previousEnv;
        HilosFacade::$db = null;
        HilosFacade::$setting = null;
        HilosFacade::$rt = null;
        HilosFacade::$table = null;
        HilosFacade::$browser = null;
        HilosFacade::$fs = null;
        HilosFacade::$sr = null;
        HilosFacade::$ac = null;

        parent::tearDown();
    }

    public function testPublicHistoryBindingsAreAdditiveAndDoNotDuplicateReadOwners(): void
    {
        TopologyPublicHistoryHilos::validateTopology();
        self::assertSame([
            HilosPageConstants::HILOS_TERMS => TopologyPublicTermsPage::class,
            HilosPageConstants::HILOS_PRIVACY => TopologyPublicPrivacyPage::class,
            HilosPageConstants::HILOS_TERMS_HISTORY => TopologyPublicTermsHistoryPage::class,
            HilosPageConstants::HILOS_PRIVACY_HISTORY => TopologyPublicPrivacyHistoryPage::class,
        ], TopologyPublicHistoryHilos::PAGES);
        self::assertSame([
            HilosTermsHistoryTable::TABLE => HilosTermsHistoryTable::class,
            HilosPrivacyHistoryTable::TABLE => HilosPrivacyHistoryTable::class,
        ], TopologyPublicHistoryHilos::TABLES);
        self::assertSame([
            HilosSignalConstants::HILOS_TERMS_REVISION_TEXT => HilosPageConstants::HILOS_TERMS,
            HilosSignalConstants::HILOS_PRIVACY_REVISION_TEXT => HilosPageConstants::HILOS_PRIVACY,
        ], TopologyPublicHistoryHilos::getPageActionRoutes());
        foreach ([TopologyPublicTermsHistoryPage::class, TopologyPublicPrivacyHistoryPage::class] as $page) {
            self::assertSame(PageAccessLevel::PUBLIC, $page::ACCESS_LEVEL);
            self::assertSame([], $page::ACTIONS);
            self::assertSame([], $page::READING_ACTIONS);
        }
        $factory = new HilosPageFactory(new TopologyValidAgent(), HilosFacade::class);
        self::assertTrue($factory->hasPage(HilosPageConstants::HILOS_TERMS_HISTORY));
        self::assertTrue($factory->hasPage(HilosPageConstants::HILOS_PRIVACY_HISTORY));
    }

    public function testValidTopologyPasses(): void
    {
        TopologyValidHilos::validateTopology();

        $this->addToAssertionCount(1);
    }

    public function testPageRequiredListMustBeRegistered(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(
            'PAGES[required_list_page] ' . TopologyRequiredListPage::class
            . ' reads the framework list ' . TopologyRequiredList::class
            . ", which BROWSER_LISTS does not register under 'required_list'",
        );

        TopologyRequiredListMissingHilos::validateTopology();
    }

    public function testPageRequiredListMustBeBound(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(
            "PAGE_LISTS[required_list_page] does not bind 'required_list', which "
            . TopologyRequiredListPage::class . ' reads (REQUIRED_LISTS)',
        );

        TopologyRequiredListUnboundHilos::validateTopology();
    }

    public function testPageRequiredListRegistrationAndBindingPasses(): void
    {
        TopologyRequiredListBoundHilos::validateTopology();

        $this->addToAssertionCount(1);
    }

    public function testComputedPageRoutesComeFromRegisteredPageClasses(): void
    {
        $this->assertSame(
            [TopologyValidPage::PAGE => TopologyValidPage::SUBSCRIPTION_AGENT_TYPE],
            TopologyValidHilos::getPageRoutes(),
        );
    }

    public function testComputedActionRoutesComeFromRegisteredPageClasses(): void
    {
        $this->assertSame(
            [TopologyValidPage::VALID_ACTION => TopologyValidPage::PAGE],
            TopologyValidHilos::getPageActionRoutes(),
        );
        $this->assertSame(
            [TopologyValidPage::VALID_ACTION => TopologyTestActionPayloadDTO::class],
            TopologyValidHilos::getActionDtoRoutes(),
        );
        $this->assertSame(
            [TopologyValidPage::VALID_ACTION => TopologyValidPage::SUBSCRIPTION_AGENT_TYPE],
            TopologyValidHilos::getActionAgentRoutes(),
        );
    }

    public function testComputedPageSignalRoutesComeFromRegisteredPageClasses(): void
    {
        $this->assertSame(
            [
                SignalTypeConstants::FRAME_BINARY => TopologyValidPage::PAGE,
                SignalTypeConstants::AGENT_SIGNAL => [
                    TopologyValidPage::VALID_PAGE_SIGNAL => TopologyValidPage::PAGE,
                ],
            ],
            TopologyValidHilos::getPageSignalRoutes(),
        );
        $this->assertSame(
            [
                SignalTypeConstants::FRAME_BINARY => TopologyValidPage::SUBSCRIPTION_AGENT_TYPE,
                SignalTypeConstants::AGENT_SIGNAL => [
                    TopologyValidPage::VALID_PAGE_SIGNAL => TopologyValidPage::SUBSCRIPTION_AGENT_TYPE,
                ],
            ],
            TopologyValidHilos::getPageSignalAgentRoutes(),
        );
        $this->assertSame([], TopologyValidHilos::getPageSignalDtoRoutes());
    }

    public function testComputedPageSignalDtoRoutesComeFromRegisteredPageClasses(): void
    {
        $this->assertSame(
            [
                SignalTypeConstants::AGENT_SIGNAL => [
                    TopologyPageSignalDtoPage::VALID_PAGE_SIGNAL => TopologyTestPageSignalData::class,
                ],
            ],
            TopologyPageSignalDtoHilos::getPageSignalDtoRoutes(),
        );
        $this->assertSame(
            [
                SignalTypeConstants::AGENT_SIGNAL => [
                    TopologyPageSignalDtoPage::VALID_PAGE_SIGNAL => TopologyPageSignalDtoPage::PAGE,
                ],
            ],
            TopologyPageSignalDtoHilos::getPageSignalRoutes(),
        );

        TopologyPageSignalDtoHilos::validateTopology();
    }

    public function testPageSignalDtoMustImplementSignalDataInterface(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(SignalDataInterface::class);

        TopologyInvalidPageSignalDtoHilos::validateTopology();
    }

    public function testComputedAgentSignalRoutesComeFromRegisteredAgentClasses(): void
    {
        $this->assertSame(
            [TopologyValidAgent::VALID_AGENT_SIGNAL => TopologyValidAgent::AGENT_TYPE],
            TopologyValidHilos::getAgentSignalRoutes(),
        );
        $this->assertSame([], TopologyValidHilos::getAgentSignalDtoRoutes());
    }

    public function testComputedAgentSignalDtoRoutesComeFromRegisteredAgentClasses(): void
    {
        $this->assertSame(
            [
                TopologyAgentSignalDtoAgent::SINGLETON_SIGNAL => TopologyTestAgentSignalData::class,
                TopologyAgentSignalDtoAgent::INDEXED_SIGNAL => TopologyTestIndexedAgentSignalData::class,
            ],
            TopologyAgentSignalDtoHilos::getAgentSignalDtoRoutes(),
        );
        $this->assertSame(
            [
                TopologyAgentSignalDtoAgent::SINGLETON_SIGNAL => TopologyAgentSignalDtoAgent::AGENT_TYPE,
                TopologyAgentSignalDtoAgent::INDEXED_SIGNAL => TopologyAgentSignalDtoAgent::AGENT_TYPE,
            ],
            TopologyAgentSignalDtoHilos::getAgentSignalRoutes(),
        );

        TopologyAgentSignalDtoHilos::validateTopology();
    }

    public function testAgentSignalDtoMustImplementSignalDataInterface(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(SignalDataInterface::class);

        TopologyInvalidAgentSignalDtoHilos::validateTopology();
    }

    public function testPageRegistryRejectsBrokenPageClasses(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyInvalidPagesHilos::validateTopology();
            },
            [
                'PAGES[wrong_page] key must match',
                'PAGES[legacy_tables_page] class',
                "BROWSER['tables']",
                'PAGES[not_page] class',
                'must extend ' . AbstractPage::class,
            ],
        );
    }

    public function testPageSubscriptionOwnersMustBeNonEmpty(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('PAGES[missing_owner_page] class');
        $this->expectExceptionMessage('must declare a non-empty SUBSCRIPTION_AGENT_TYPE');

        TopologyMissingSubscriptionOwnerHilos::validateTopology();
    }

    public function testPageActionsMustUseNonEmptyActionNameKeys(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('PAGES[invalid_action_page] class');
        $this->expectExceptionMessage('ACTIONS must use non-empty action name keys');

        TopologyInvalidActionHilos::validateTopology();
    }

    public function testPageActionsMustHaveSingleOwner(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('Action shared_action is declared by multiple pages');
        $this->expectExceptionMessage(TopologyFirstActionPage::PAGE);
        $this->expectExceptionMessage(TopologySecondActionPage::PAGE);

        TopologyDuplicateActionHilos::validateTopology();
    }

    public function testPageSignalsMustBeNonEmptyStrings(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('PAGES[invalid_signal_page] class');
        $this->expectExceptionMessage('SIGNALS[agent_signal] must contain only non-empty signal names or valid signal DTO map entries');

        TopologyInvalidPageSignalHilos::validateTopology();
    }

    public function testPageSignalsMustHaveSingleOwner(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('Page signal agent_signal/shared_signal is declared by multiple pages');
        $this->expectExceptionMessage(TopologyFirstSignalPage::PAGE);
        $this->expectExceptionMessage(TopologySecondSignalPage::PAGE);

        TopologyDuplicatePageSignalHilos::validateTopology();
    }

    public function testAgentRegistryRejectsBrokenAgentClasses(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyInvalidAgentsHilos::validateTopology();
            },
            [
                'AGENTS[wrong_agent] key must match',
                'AGENTS[not_agent][worker] class',
                'must extend ' . AbstractAgent::class,
            ],
        );
    }

    public function testAgentSignalsMustBeNonEmptyStrings(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('AGENTS[invalid_agent_signal_agent] class');
        $this->expectExceptionMessage('AGENT_SIGNALS must contain only non-empty signal names');

        TopologyInvalidAgentSignalHilos::validateTopology();
    }

    public function testAgentSignalsMustHaveSingleOwner(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('Agent signal shared_agent_signal is declared by multiple agents');
        $this->expectExceptionMessage(TopologyFirstAgentSignalAgent::AGENT_TYPE);
        $this->expectExceptionMessage(TopologySecondAgentSignalAgent::AGENT_TYPE);

        TopologyDuplicateAgentSignalHilos::validateTopology();
    }

    public function testPageAndAgentSignalsMustNotShareAgentSignalName(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('Agent signal valid_page_signal is declared by both page-owned and agent-owned routes');

        TopologyPageAgentSignalConflictHilos::validateTopology();
    }

    public function testComputedCommandRoutesComeFromRegisteredAgentClasses(): void
    {
        $this->assertSame(
            [
                TopologyValidAgent::VALID_COMMAND => TopologyValidAgent::AGENT_TYPE,
                TopologyValidAgent::VALID_DTO_COMMAND => TopologyValidAgent::AGENT_TYPE,
            ],
            TopologyValidHilos::getCommandAgentRoutes(),
        );
        $this->assertSame(
            [TopologyValidAgent::VALID_DTO_COMMAND => CommandRequestDTO::class],
            TopologyValidHilos::getCommandDtoRoutes(),
        );
    }

    public function testAgentCommandsMustBeNonEmptyStrings(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('AGENTS[invalid_agent_command_agent] class');
        $this->expectExceptionMessage('AGENT_COMMANDS must contain only non-empty command names');

        TopologyInvalidAgentCommandHilos::validateTopology();
    }

    public function testAgentCommandsMustHaveSingleOwner(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('Command shared_agent_command is declared by multiple agents');
        $this->expectExceptionMessage(TopologyFirstAgentCommandAgent::AGENT_TYPE);
        $this->expectExceptionMessage(TopologySecondAgentCommandAgent::AGENT_TYPE);

        TopologyDuplicateAgentCommandHilos::validateTopology();
    }

    public function testAgentCommandDtoMustImplementSignalDataInterface(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('AGENT_COMMANDS[bad_dto_command] class');
        $this->expectExceptionMessage('must implement ' . SignalDataInterface::class);

        TopologyBadCommandDtoHilos::validateTopology();
    }

    /**
     * The command config array knows one key, so anything else in it is a typo or a leftover -
     * `testOnly` above all, which was a key until HIL-742 made the name the whole declaration.
     * Left unchecked it would read as a working flag and gate nothing.
     */
    public function testAgentCommandConfigRefusesAKeyItDoesNotKnow(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('AGENT_COMMANDS[configured_command]');
        $this->expectExceptionMessage('unknown config keys: testOnly');

        TopologyUnknownCommandConfigKeyHilos::validateTopology();
    }

    public function testAgentCommandAddressConfigAcceptsNonEmptyListOfFieldNames(): void
    {
        TopologyValidCommandAddressHilos::validateTopology();

        $this->assertSame(
            ['addressed_command' => ['settingKey', 'contextId']],
            TopologyValidCommandAddressHilos::getCommandAddressRoutes(),
        );
    }

    public function testAgentCommandAddressMustBeNonEmptyListOfFieldNames(): void
    {
        $cases = [
            TopologyEmptyCommandAddressHilos::class => 'empty_address_command',
            TopologyNonStringCommandAddressHilos::class => 'non_string_address_command',
            TopologyEmptyStringCommandAddressHilos::class => 'empty_string_address_command',
            TopologyDuplicateCommandAddressHilos::class => 'duplicate_address_command',
            TopologyAssocCommandAddressHilos::class => 'assoc_address_command',
        ];

        foreach ($cases as $facadeClass => $command) {
            try {
                $facadeClass::validateTopology();
                $this->fail("Expected InvalidTopologyException for {$command}");
            } catch (InvalidTopologyException $e) {
                $this->assertStringContainsString(
                    "AGENT_COMMANDS[{$command}][address] must be a non-empty list of payload field names",
                    $e->getMessage(),
                );
            }
        }
    }

    public function testAgentHttpRoutesRefuseUnsupportedMethodsAndAPostPathList(): void
    {
        try {
            TopologyInvalidAgentHttpRouteHilos::validateTopology();
            $this->fail('Expected topology validation to reject the HTTP declarations');
        } catch (InvalidTopologyException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('AGENTS[invalid_agent_http_route_agent] class', $message);
            $this->assertStringContainsString('AGENT_HTTP_ROUTES[GET] path /_test/list must be a list of paths', $message);
            $this->assertStringContainsString('AGENT_HTTP_ROUTES[POST] path /_test/file must be a map of exact paths to header lists', $message);
            $this->assertStringContainsString('AGENT_HTTP_ROUTES[PUT] path /_test/replacement declares an unsupported HTTP method', $message);
            $this->assertStringContainsString('AGENT_HTTP_ROUTES[DELETE] path /_test/removal declares an unsupported HTTP method', $message);
            $this->assertStringContainsString('AGENT_HTTP_ROUTES[FETCH] path /_test/read declares an unsupported HTTP method', $message);
            $this->assertSame(3, substr_count($message, 'declares an unsupported HTTP method'));
        }
    }

    /**
     * Each of the four paths is refused on its own: a relative one, one carrying a query string,
     * one carrying a placeholder the router would hand the agent without a name, and one carrying
     * characters the route registry would compile into its pattern.
     */
    public function testAgentHttpRoutePathMustBeAnExactAbsolutePath(): void
    {
        try {
            TopologyInvalidAgentHttpPathHilos::validateTopology();
            $this->fail('A malformed agent HTTP path must refuse the topology');
        } catch (InvalidTopologyException $e) {
            $this->assertSame(4, substr_count(
                $e->getMessage(),
                'AGENT_HTTP_ROUTES[GET] must contain only paths that start with',
            ));
        }
    }

    public function testAgentHttpRouteMustHaveSingleOwner(): void
    {
        try {
            TopologyDuplicateAgentHttpRouteHilos::validateTopology();
            $this->fail('Expected topology validation to reject both conflicting addresses');
        } catch (InvalidTopologyException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('AGENTS[second_agent_http_route_agent] class', $message);
            $this->assertStringContainsString(
                'AGENT_HTTP_ROUTES[GET] path /_test/file is already declared by first_agent_http_route_agent',
                $message,
            );
            $this->assertStringContainsString(
                'AGENT_HTTP_ROUTES[POST] path /_test/file is already declared by first_agent_http_route_agent',
                $message,
            );
        }
    }

    public function testAgentPostRoutesRefuseInexactPathsAndInvalidHeaderLists(): void
    {
        try {
            TopologyInvalidAgentHttpPathHilos::validateTopology();
            $this->fail('Expected topology validation to reject the POST declarations');
        } catch (InvalidTopologyException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('AGENTS[invalid_agent_http_path_agent] class', $message);
            $this->assertSame(2, substr_count($message, 'AGENT_HTTP_ROUTES[POST] must contain only paths that start with'));
            $this->assertStringContainsString('AGENT_HTTP_ROUTES[POST] path /_test/scalar must declare a list of header names', $message);
            $this->assertStringContainsString('AGENT_HTTP_ROUTES[POST] path /_test/map must declare a list of header names', $message);
            $this->assertStringContainsString('AGENT_HTTP_ROUTES[POST] path /_test/field must contain only exact HTTP header names', $message);
            $this->assertStringContainsString('AGENT_HTTP_ROUTES[POST] path /_test/wildcard must contain only exact HTTP header names', $message);
            $this->assertStringContainsString('AGENT_HTTP_ROUTES[POST] path /_test/cookie must not select a browser session header', $message);
            $this->assertStringContainsString('AGENT_HTTP_ROUTES[POST] path /_test/session must not select a browser session header', $message);
            $this->assertStringContainsString(
                'AGENT_HTTP_ROUTES[POST] path /_test/repeated must not repeat a header name after lowercasing',
                $message,
            );
        }
    }

    public function testAgentMcpHttpRoutesAcceptValidGetAndPostSubset(): void
    {
        TopologyValidMcpHttpRouteHilos::validateTopology();

        $this->assertSame([
            HttpConstants::METHOD_GET => [
                '/_test/mcp-stream' => TopologyValidMcpHttpRouteAgent::AGENT_TYPE,
            ],
            HttpConstants::METHOD_POST => [
                '/_test/mcp' => TopologyValidMcpHttpRouteAgent::AGENT_TYPE,
            ],
        ], TopologyValidMcpHttpRouteHilos::getMcpHttpAgentRoutes());
    }

    public function testAgentMcpHttpRoutesRefuseMalformedShapesAndDuplicates(): void
    {
        try {
            TopologyInvalidMcpHttpRouteShapeHilos::validateTopology();
            $this->fail('Expected topology validation to reject malformed and duplicate MCP_HTTP_ROUTES');
        } catch (InvalidTopologyException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString(
                'AGENTS[invalid_mcp_method_and_list_agent] class ' . TopologyInvalidMcpMethodAndListAgent::class
                . ' MCP_HTTP_ROUTES[0] path /_test/mcp-get must use a non-empty string HTTP method key (got int)',
                $message,
            );
            $this->assertStringContainsString(
                'AGENTS[invalid_mcp_method_and_list_agent] class ' . TopologyInvalidMcpMethodAndListAgent::class
                . " MCP_HTTP_ROUTES[] path /_test/mcp-get must use a non-empty string HTTP method key (got '')",
                $message,
            );
            $this->assertStringContainsString(
                'AGENTS[invalid_mcp_method_and_list_agent] class ' . TopologyInvalidMcpMethodAndListAgent::class
                . ' MCP_HTTP_ROUTES[GET] path /_test/mcp-get must be a list of paths',
                $message,
            );
            $this->assertStringContainsString(
                'AGENTS[invalid_mcp_method_and_list_agent] class ' . TopologyInvalidMcpMethodAndListAgent::class
                . ' MCP_HTTP_ROUTES[POST] path /_test/mcp-post must be a list of paths',
                $message,
            );
            $this->assertStringContainsString(
                'AGENTS[invalid_mcp_path_and_duplicate_agent] class ' . TopologyInvalidMcpPathAndDuplicateAgent::class
                . " MCP_HTTP_ROUTES[GET] must contain only non-empty string paths (got '')",
                $message,
            );
            $this->assertStringContainsString(
                'AGENTS[invalid_mcp_path_and_duplicate_agent] class ' . TopologyInvalidMcpPathAndDuplicateAgent::class
                . ' MCP_HTTP_ROUTES[GET] must contain only non-empty string paths (got int)',
                $message,
            );
            $this->assertStringContainsString(
                'AGENTS[invalid_mcp_path_and_duplicate_agent] class ' . TopologyInvalidMcpPathAndDuplicateAgent::class
                . ' MCP_HTTP_ROUTES[GET] path /_test/mcp-get-dup is duplicated',
                $message,
            );
            $this->assertStringContainsString(
                'AGENTS[invalid_mcp_path_and_duplicate_agent] class ' . TopologyInvalidMcpPathAndDuplicateAgent::class
                . ' MCP_HTTP_ROUTES[POST] path /_test/mcp-post-dup is duplicated',
                $message,
            );
            $this->assertSame(2, substr_count($message, 'must use a non-empty string HTTP method key'));
            $this->assertSame(2, substr_count($message, 'must be a list of paths'));
            $this->assertSame(2, substr_count($message, 'must contain only non-empty string paths'));
            $this->assertSame(2, substr_count($message, 'is duplicated'));
        }
    }

    public function testAgentMcpHttpRoutesRefuseRoutesOutsideOwnAgentHttpRoutes(): void
    {
        try {
            TopologyUndeclaredMcpHttpRouteHilos::validateTopology();
            $this->fail('Expected topology validation to reject MCP_HTTP_ROUTES outside the declaring agent');
        } catch (InvalidTopologyException $e) {
            $message = $e->getMessage();
            $prefix = 'AGENTS[mcp_route_borrower_agent] class ' . TopologyMcpRouteBorrowerAgent::class;
            $this->assertStringContainsString(
                "{$prefix} MCP_HTTP_ROUTES[GET] path /_test/missing-get is not declared in this agent's AGENT_HTTP_ROUTES",
                $message,
            );
            $this->assertStringContainsString(
                "{$prefix} MCP_HTTP_ROUTES[GET] path /_test/owner-get is not declared in this agent's AGENT_HTTP_ROUTES",
                $message,
            );
            $this->assertStringContainsString(
                "{$prefix} MCP_HTTP_ROUTES[GET] path /_test/own-post-only is not declared in this agent's AGENT_HTTP_ROUTES",
                $message,
            );
            $this->assertStringContainsString(
                "{$prefix} MCP_HTTP_ROUTES[POST] path /_test/missing-post is not declared in this agent's AGENT_HTTP_ROUTES",
                $message,
            );
            $this->assertStringContainsString(
                "{$prefix} MCP_HTTP_ROUTES[POST] path /_test/owner-post is not declared in this agent's AGENT_HTTP_ROUTES",
                $message,
            );
            $this->assertStringContainsString(
                "{$prefix} MCP_HTTP_ROUTES[POST] path /_test/own-get-only is not declared in this agent's AGENT_HTTP_ROUTES",
                $message,
            );
            $this->assertSame(6, substr_count($message, "is not declared in this agent's AGENT_HTTP_ROUTES"));
        }
    }

    public function testIndexedAgentSignalPassesValidation(): void
    {
        TopologyIndexedAgentSignalHilos::validateTopology();

        $this->assertSame(
            [
                TopologyIndexedAgent::SINGLETON_SIGNAL => TopologyIndexedAgent::AGENT_TYPE,
                TopologyIndexedAgent::INDEXED_SIGNAL => TopologyIndexedAgent::AGENT_TYPE,
            ],
            TopologyIndexedAgentSignalHilos::getAgentSignalRoutes(),
        );
        $this->assertSame(
            [TopologyIndexedAgent::INDEXED_SIGNAL => 'entityId'],
            TopologyIndexedAgentSignalHilos::getAgentSignalIndexFields(),
        );
    }

    /**
     * A node-addressed signal declares no index: it names WHICH node runs the replica, not which
     * of many instances, so the config array is complete without an index field.
     */
    public function testNodeAddressedAgentSignalIsAcceptedWithoutAnIndexField(): void
    {
        TopologyNodeAddressedAgentSignalHilos::validateTopology();

        $this->assertSame(
            [TopologyNodeAddressedAgent::NODE_SIGNAL => 'nodeId'],
            TopologyNodeAddressedAgentSignalHilos::getAgentSignalNodeFields(),
        );
        $this->assertSame([], TopologyNodeAddressedAgentSignalHilos::getAgentSignalIndexFields());
    }

    public function testNodeAddressedAgentSignalEmptyNodeFieldFails(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(AgentSignalConfigKey::NODE_FIELD);

        TopologyNodeAddressedAgentEmptyNodeFieldHilos::validateTopology();
    }

    public function testIndexedAgentSignalMissingIndexFieldFails(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(AgentSignalConfigKey::INDEX_FIELD);

        TopologyIndexedAgentMissingIndexFieldHilos::validateTopology();
    }

    public function testIndexedAgentSignalEmptyIndexFieldFails(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(AgentSignalConfigKey::INDEX_FIELD);

        TopologyIndexedAgentEmptyIndexFieldHilos::validateTopology();
    }

    public function testIndexedAgentSignalUnknownConfigKeyFails(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('unknown_key');

        TopologyIndexedAgentUnknownConfigKeyHilos::validateTopology();
    }

    public function testPerInstancePageRoutesComeFromRegisteredPageClasses(): void
    {
        TopologyPerInstancePageHilos::validateTopology();

        $routes = TopologyPerInstancePageHilos::getPageAgentIndexRoutes();
        $this->assertSame([TopologyPerInstancePage::PAGE], array_keys($routes));
        $this->assertSame(PageAgentIndexSource::PARAM, $routes[TopologyPerInstancePage::PAGE]->source);
        $this->assertSame('entityId', $routes[TopologyPerInstancePage::PAGE]->param);
        $this->assertSame(
            TopologyValidAgent::AGENT_TYPE,
            $routes[TopologyPerInstancePage::PAGE]->fallbackAgentType,
        );
    }

    /**
     * An indexed owner that inherits the empty index is refused, and that refusal is the fixture's only error.
     */
    public function testIndexedOwnerWithInheritedEmptyIndexIsRefused(): void
    {
        $this->assertTopologyErrors(
            static fn(): mixed => TopologyIndexedOwnerEmptyIndexHilos::validateTopology(),
            [
                'PAGES[' . TopologyIndexedOwnerEmptyIndexPage::PAGE . ']',
                'class ' . TopologyIndexedOwnerEmptyIndexPage::class,
                'SUBSCRIPTION_AGENT_INDEX',
                'is required for indexed SUBSCRIPTION_AGENT_TYPE ' . TopologyIndexedFactoryAgent::AGENT_TYPE,
            ],
        );

        try {
            TopologyIndexedOwnerEmptyIndexHilos::validateTopology();
            $this->fail('Expected topology validation to fail');
        } catch (InvalidTopologyException $exception) {
            $this->assertSame(1, substr_count($exception->getMessage(), "\n- "));
        }
    }

    /**
     * A singleton owner and a page that inherits the empty index stay valid.
     */
    public function testSingletonPageWithEmptyIndexPasses(): void
    {
        TopologySingletonEmptyIndexHilos::validateTopology();

        $this->assertSame([], TopologySingletonEmptyIndexHilos::getPageAgentIndexRoutes());
    }

    /**
     * An indexed owner with a param index, a non-empty param, and a registered non-indexed fallback passes.
     */
    public function testIndexedOwnerWithParamIndexPasses(): void
    {
        TopologyIndexedOwnerParamHilos::validateTopology();

        $route = TopologyIndexedOwnerParamHilos::getPageAgentIndexRoutes()[TopologyIndexedOwnerParamPage::PAGE];
        $this->assertSame(PageAgentIndexSource::PARAM, $route->source);
        $this->assertSame('entityId', $route->param);
        $this->assertSame(TopologyValidAgent::AGENT_TYPE, $route->fallbackAgentType);
    }

    /**
     * The indexed-owner refusal is collected with an older page error instead of replacing it.
     */
    public function testIndexedEmptyIndexErrorIsAggregatedWithOtherPageErrors(): void
    {
        $this->assertTopologyErrors(
            static fn(): mixed => TopologyIndexedIndexAggregatedHilos::validateTopology(),
            [
                'PAGES[' . TopologyIndexedOwnerEmptyIndexPage::PAGE . '] class '
                    . TopologyIndexedOwnerEmptyIndexPage::class
                    . ' SUBSCRIPTION_AGENT_INDEX is required for indexed SUBSCRIPTION_AGENT_TYPE '
                    . TopologyIndexedFactoryAgent::AGENT_TYPE,
                'PAGES[' . TopologyPerInstanceUnknownFallbackPage::PAGE . ']',
                'unregistered_agent',
                'missing from AGENTS',
            ],
        );
    }

    /**
     * An indexed owner of a group is refused, and that refusal is the fixture's only error.
     */
    public function testIndexedOwnerGroupIsRefused(): void
    {
        $this->assertTopologyErrors(
            static fn(): mixed => TopologyIndexedOwnerGroupHilos::validateTopology(),
            [
                'GROUPS[' . TopologyIndexedOwnerGroup::GROUP . ']',
                'class ' . TopologyIndexedOwnerGroup::class,
                'SUBSCRIPTION_AGENT_TYPE ' . TopologyIndexedFactoryAgent::AGENT_TYPE,
                'no agentIndex',
            ],
        );

        try {
            TopologyIndexedOwnerGroupHilos::validateTopology();
            $this->fail('Expected topology validation to fail');
        } catch (InvalidTopologyException $exception) {
            $this->assertSame(1, substr_count($exception->getMessage(), "\n- "));
        }
    }

    /**
     * A singleton group with a non-indexed owner stays valid.
     */
    public function testSingletonGroupPasses(): void
    {
        TopologySingletonGroupHilos::validateTopology();

        $this->assertSame(
            [TopologySingletonGroup::GROUP => TopologyValidAgent::AGENT_TYPE],
            TopologySingletonGroupHilos::getGroupRoutes(),
        );
    }

    /**
     * The indexed-owner refusal is collected with an older group error instead of replacing it.
     */
    public function testIndexedGroupErrorIsAggregatedWithOtherGroupErrors(): void
    {
        $this->assertTopologyErrors(
            static fn(): mixed => TopologyIndexedGroupAggregatedHilos::validateTopology(),
            [
                'GROUPS[' . TopologyIndexedOwnerGroup::GROUP . '] class '
                    . TopologyIndexedOwnerGroup::class
                    . ' SUBSCRIPTION_AGENT_TYPE ' . TopologyIndexedFactoryAgent::AGENT_TYPE
                    . ' cannot use an indexed agent: group subscriptions carry no agentIndex',
                'GROUPS[' . TopologyEmptyOwnerGroup::GROUP . '] class '
                    . TopologyEmptyOwnerGroup::class
                    . ' must declare a non-empty SUBSCRIPTION_AGENT_TYPE',
            ],
        );
    }

    /**
     * A non-group class and a missing class stay topology errors rather than a type error.
     */
    public function testMalformedGroupClassStaysInvalidTopology(): void
    {
        try {
            TopologyMalformedGroupHilos::validateTopology();
            $this->fail('Expected topology validation to fail');
        } catch (InvalidTopologyException $exception) {
            $message = $exception->getMessage();
        }

        $this->assertStringContainsString(
            'GROUPS[not_group] class ' . TopologyTestDbContext::class . ' must extend ' . AbstractGroup::class,
            $message,
        );
        $this->assertStringContainsString(
            'GROUPS[missing_group] class ' . TopologyMalformedGroupHilos::MISSING_GROUP_CLASS . ' does not exist',
            $message,
        );
        $this->assertStringNotContainsString('no agentIndex', $message);
    }

    /**
     * A non-array agent entry keeps its registry diagnostic and is not reread as an indexed owner.
     */
    public function testBrokenAgentRegistryEntryIsNotReportedAsIndexed(): void
    {
        try {
            TopologyBrokenRegistryGroupHilos::validateTopology();
            $this->fail('Expected topology validation to fail');
        } catch (InvalidTopologyException $exception) {
            $message = $exception->getMessage();
        }

        $this->assertStringContainsString(
            'AGENTS[' . TopologyBrokenRegistryGroup::SUBSCRIPTION_AGENT_TYPE
                . '] must be an array declaring worker and daemon classes',
            $message,
        );
        $this->assertStringNotContainsString('no agentIndex', $message);
    }

    /**
     * A group whose owner is absent from AGENTS is not refused as an indexed owner.
     */
    public function testMissingAgentRegistryEntryIsNotReportedAsIndexed(): void
    {
        TopologyMissingRegistryGroupHilos::validateTopology();

        $this->assertSame(
            [TopologyMissingRegistryGroup::GROUP => TopologyMissingRegistryGroup::SUBSCRIPTION_AGENT_TYPE],
            TopologyMissingRegistryGroupHilos::getGroupRoutes(),
        );
    }

    /**
     * A non-page class and a non-array agent entry stay topology errors rather than a type error.
     */
    public function testMalformedPageClassAndAgentEntryStayInvalidTopology(): void
    {
        $this->assertTopologyErrors(
            static fn(): mixed => TopologyMalformedPageAndAgentHilos::validateTopology(),
            [
                'PAGES[not_page] class ' . TopologyTestDbContext::class . ' must extend ' . AbstractPage::class,
                'AGENTS[broken_agent] must be an array',
            ],
        );
    }

    public function testPerInstanceParamSourceWithoutParamFails(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('SUBSCRIPTION_AGENT_INDEX');
        $this->expectExceptionMessage(PageAgentIndexKey::PARAM);

        TopologyPerInstanceMissingParamHilos::validateTopology();
    }

    public function testNodeParamRouteRequiresNodeScopedOwnerAndClusterFallback(): void
    {
        TopologyNodeAddressedPageHilos::validateTopology();
        $this->assertSame(
            PageAgentIndexSource::NODE_PARAM,
            TopologyNodeAddressedPageHilos::getPageAgentIndexRoutes()[TopologyNodeAddressedPage::PAGE]->source,
        );

        $this->assertTopologyErrors(
            static fn(): mixed => TopologyNodeAddressedWrongOwnerHilos::validateTopology(),
            ['requires a registered NODE-scoped SUBSCRIPTION_AGENT_TYPE'],
        );
        $this->assertTopologyErrors(
            static fn(): mixed => TopologyNodeAddressedWrongFallbackHilos::validateTopology(),
            ['requires a non-NODE fallback agent'],
        );
        $this->assertTopologyErrors(
            static fn(): mixed => TopologyNodeAddressedMissingParamHilos::validateTopology(),
            ['must declare a non-empty'],
        );
    }

    /**
     * PARAM cannot address a registered NODE-scoped page owner.
     */
    public function testParamSourceOnNodeScopedOwnerFails(): void
    {
        $this->assertTopologyErrors(
            static fn(): mixed => TopologyNodeAddressedParamHilos::validateTopology(),
            [
                'PAGES[' . TopologyNodeAddressedParamPage::PAGE . ']',
                'with source ' . PageAgentIndexSource::PARAM->value,
                'NODE-scoped SUBSCRIPTION_AGENT_TYPE ' . TopologyPageNodeAgent::AGENT_TYPE,
                'use source ' . PageAgentIndexSource::NODE_PARAM->value,
            ],
        );
    }

    /**
     * SESSION_USER cannot address a registered NODE-scoped page owner.
     *
     * The page is authenticated, so the older public-page refusal cannot satisfy this assertion.
     */
    public function testSessionUserSourceOnNodeScopedOwnerFails(): void
    {
        $this->assertTopologyErrors(
            static fn(): mixed => TopologyNodeAddressedSessionUserHilos::validateTopology(),
            [
                'PAGES[' . TopologyNodeAddressedSessionUserPage::PAGE . ']',
                'with source ' . PageAgentIndexSource::SESSION_USER->value,
                'NODE-scoped SUBSCRIPTION_AGENT_TYPE ' . TopologyPageNodeAgent::AGENT_TYPE,
                'use source ' . PageAgentIndexSource::NODE_PARAM->value,
            ],
        );
    }

    /**
     * An authenticated SESSION_USER page with a non-NODE owner stays valid.
     */
    public function testAuthenticatedSessionUserOnNonNodeOwnerPasses(): void
    {
        TopologyPerInstanceSessionUserHilos::validateTopology();

        $routes = TopologyPerInstanceSessionUserHilos::getPageAgentIndexRoutes();
        $this->assertSame(
            PageAgentIndexSource::SESSION_USER,
            $routes[TopologyPerInstanceSessionUserPage::PAGE]->source,
        );
        $this->assertSame(
            TopologyValidAgent::AGENT_TYPE,
            $routes[TopologyPerInstanceSessionUserPage::PAGE]->fallbackAgentType,
        );
    }

    public function testAuthenticatedSessionUserWithEmptyOwnerTypeReportsOneError(): void
    {
        $pageClass = TopologyPerInstanceSessionUserWithoutOwnerPage::class;
        $hilosClass = TopologyPerInstanceSessionUserWithoutOwnerHilos::class;

        try {
            $hilosClass::validateTopology();
        } catch (InvalidTopologyException $exception) {
            $this->assertSame(
                InvalidTopologyException::forErrors($hilosClass, [
                    'PAGES[' . $pageClass::PAGE . "] class {$pageClass} must declare a non-empty SUBSCRIPTION_AGENT_TYPE",
                ])->getMessage(),
                $exception->getMessage(),
            );
            return;
        }

        $this->fail('Expected topology validation to fail');
    }

    /** A profile page that names only its project's shared agent keeps the inherited index, and startup refuses the pair. */
    public function testProfilePageNamingOnlyItsSharedAgentFails(): void
    {
        $this->assertTopologyErrors(
            static fn(): mixed => TopologySharedAgentProfileHilos::validateTopology(),
            [
                'PAGES[' . TopologySharedAgentProfilePage::PAGE . '] class ' . TopologySharedAgentProfilePage::class
                    . ' SUBSCRIPTION_AGENT_INDEX with source ' . PageAgentIndexSource::SESSION_USER->value
                    . ' requires a registered indexed non-NODE SUBSCRIPTION_AGENT_TYPE',
            ],
        );
    }

    public function testPerInstanceFallbackAgentTypeMissingFromAgentsFails(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('SUBSCRIPTION_AGENT_INDEX');
        $this->expectExceptionMessage('unregistered_agent');
        $this->expectExceptionMessage('missing from AGENTS');

        TopologyPerInstanceUnknownFallbackHilos::validateTopology();
    }

    public function testPerInstanceSessionUserSourceOnPublicPageFails(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('SUBSCRIPTION_AGENT_INDEX');
        $this->expectExceptionMessage(PageAgentIndexSource::SESSION_USER->value);
        $this->expectExceptionMessage(PageAccessLevel::PUBLIC->value);

        TopologyPerInstancePublicSessionUserHilos::validateTopology();
    }

    public function testPublicIdentityRoutePassesTopologyValidation(): void
    {
        TopologyPublicIdentityHilos::validateTopology();
        $this->assertSame(
            PageAgentIndexSource::SESSION_USER_OR_GUEST,
            TopologyPublicIdentityHilos::getPageAgentIndexRoutes()[TopologyPublicIdentityPage::PAGE]->source,
        );
    }

    /** @return iterable<string, array{class-string<AbstractPage>, array, string}> Invalid route declarations */
    public static function invalidPublicIdentityRoutes(): iterable
    {
        $agents = TopologyPublicIdentityHilos::AGENTS;
        $owner = TopologyPublicIdentityPage::SUBSCRIPTION_AGENT_TYPE;
        $fallback = TopologyValidAgent::AGENT_TYPE;
        yield 'private page' => [TopologyPrivateIdentityPage::class, $agents, 'requires ACCESS_LEVEL public'];
        yield 'missing owner' => [TopologyPublicIdentityPage::class, [$fallback => $agents[$fallback]], 'indexed non-NODE SUBSCRIPTION_AGENT_TYPE'];
        yield 'missing fallback' => [TopologyPublicIdentityPage::class, [$owner => $agents[$owner]], 'missing from AGENTS'];

        $invalid = $agents;
        $invalid[$owner][AgentRegistryKey::INDEXED] = false;
        yield 'unindexed owner' => [TopologyPublicIdentityPage::class, $invalid, 'indexed non-NODE SUBSCRIPTION_AGENT_TYPE'];
        $invalid = $agents;
        $invalid[$owner][AgentRegistryKey::SCOPE] = AgentScope::NODE;
        yield 'node owner' => [TopologyPublicIdentityPage::class, $invalid, 'indexed non-NODE SUBSCRIPTION_AGENT_TYPE'];
        $invalid = $agents;
        $invalid[$fallback][AgentRegistryKey::INDEXED] = true;
        yield 'indexed fallback' => [TopologyPublicIdentityPage::class, $invalid, 'unindexed non-NODE fallback agent'];
        $invalid = $agents;
        $invalid[$fallback][AgentRegistryKey::SCOPE] = AgentScope::NODE;
        yield 'node fallback' => [TopologyPublicIdentityPage::class, $invalid, 'unindexed non-NODE fallback agent'];
    }

    /** @return iterable<string, array{class-string<AbstractPage>, array, string}> Invalid authenticated identity routes */
    public static function invalidSessionUserRoutes(): iterable
    {
        $agents = TopologyPerInstanceSessionUserHilos::AGENTS;
        $page = TopologyPerInstanceSessionUserPage::class;
        $owner = $page::SUBSCRIPTION_AGENT_TYPE;
        $fallback = TopologyValidAgent::AGENT_TYPE;
        yield 'session user on a public page' => [
            TopologyPerInstancePublicSessionUserPage::class, $agents, 'requires ACCESS_LEVEL other than public',
        ];
        yield 'session user with node owner' => [
            TopologyNodeAddressedSessionUserPage::class, TopologyNodeAddressedSessionUserHilos::AGENTS, 'use source node_param',
        ];
        yield 'session user with unregistered fallback' => [$page, [$owner => $agents[$owner]], 'missing from AGENTS'];

        $invalid = $agents;
        $invalid[$owner][AgentRegistryKey::INDEXED] = false;
        yield 'session user with unindexed owner' => [$page, $invalid, 'requires a registered indexed non-NODE SUBSCRIPTION_AGENT_TYPE'];
        $invalid = $agents;
        $invalid[$fallback][AgentRegistryKey::INDEXED] = true;
        yield 'session user with indexed fallback' => [$page, $invalid, 'requires an unindexed non-NODE fallback agent'];
        $invalid = $agents;
        $invalid[$fallback][AgentRegistryKey::SCOPE] = AgentScope::NODE;
        yield 'session user with node fallback' => [$page, $invalid, 'requires an unindexed non-NODE fallback agent'];
    }

    #[DataProvider('invalidPublicIdentityRoutes')]
    #[DataProvider('invalidSessionUserRoutes')]
    public function testIdentityRouteRefusesAnInvalidDeclaration(string $pageClass, array $agents, string $expected): void
    {
        $errors = [];
        new ReflectionMethod(TopologyValidator::class, 'validatePageAgentIndexRoutes')->invokeArgs(
            new TopologyValidator(),
            [[$pageClass::PAGE => $pageClass], $agents, &$errors],
        );

        $this->assertCount(1, $errors);
        $this->assertStringContainsString($expected, $errors[0]);
    }

    public function testPerNodeAgentPassesValidation(): void
    {
        TopologyPerNodeAgentHilos::validateTopology();

        $this->assertTrue(
            AgentRegistry::startsOnEveryNode(TopologyPerNodeAgentHilos::AGENTS[TopologyValidAgent::AGENT_TYPE]),
        );
    }

    public function testPolicyPlacedAgentPassesValidation(): void
    {
        TopologyPolicyPlacedAgentHilos::validateTopology();

        $this->assertSame(
            AgentPlacement::POLICY,
            AgentRegistry::placement(TopologyPolicyPlacedAgentHilos::AGENTS[TopologyValidAgent::AGENT_TYPE]),
        );
    }

    public function testScopeMustBeAnEnumCase(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(AgentRegistryKey::SCOPE . '] must be a ' . AgentScope::class . ' case');

        TopologyScopeNotACaseHilos::validateTopology();
    }

    public function testPlacementMustBeAnEnumCase(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(AgentRegistryKey::PLACEMENT . '] must be a ' . AgentPlacement::class . ' case');

        TopologyPlacementNotACaseHilos::validateTopology();
    }

    public function testNodeScopeCannotCombineWithIndexed(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('cannot combine scope ' . AgentScope::NODE->name . ' with ' . AgentRegistryKey::INDEXED);

        TopologyPerNodeIndexedHilos::validateTopology();
    }

    public function testProtectedModeOpenOwnerCannotHaveNodeScope(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(
            'AGENTS[protected_mode_open_agent] owns ' . CliCommands::PROTECTED_MODE_OPEN
            . ', so it initiates protected mode, and cannot set scope ' . AgentScope::NODE->name,
        );

        TopologyProtectedModeNodeInitiatorHilos::validateTopology();
    }

    public function testMaintenanceDisableOwnerCannotHaveNodeScope(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(
            'AGENTS[maintenance_disable_agent] owns ' . CliCommands::MAINTENANCE_DISABLE
            . ', so it initiates protected mode, and cannot set scope ' . AgentScope::NODE->name,
        );

        TopologyMaintenanceDisableNodeInitiatorHilos::validateTopology();
    }

    public function testProtectedModeTestOpenOwnerCannotBeIndexed(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(
            'AGENTS[protected_mode_test_open_agent] owns ' . CliCommands::PROTECTED_MODE_TEST_OPEN
            . ', so it initiates protected mode, and cannot be ' . AgentRegistryKey::INDEXED,
        );

        TopologyProtectedModeIndexedInitiatorHilos::validateTopology();
    }

    public function testBackupFreezeOpenOwnerCannotHaveNodeScope(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(
            'AGENTS[backup_freeze_open_agent] owns ' . CliCommands::BACKUP_TEST_FREEZE_OPEN
            . ', so it initiates protected mode, and cannot set scope ' . AgentScope::NODE->name,
        );

        TopologyBackupFreezeNodeInitiatorHilos::validateTopology();
    }

    public function testBackupFreezeOpenOwnerCannotBeIndexed(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(
            'AGENTS[backup_freeze_open_agent] owns ' . CliCommands::BACKUP_TEST_FREEZE_OPEN
            . ', so it initiates protected mode, and cannot be ' . AgentRegistryKey::INDEXED,
        );

        TopologyBackupFreezeIndexedInitiatorHilos::validateTopology();
    }

    public function testProtectedModeOpenOwnerAsClusterSingletonPasses(): void
    {
        TopologyProtectedModeClusterInitiatorHilos::validateTopology();

        $this->addToAssertionCount(1);
    }

    public function testNodeScopeCannotCarryPlacement(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(
            'cannot set ' . AgentRegistryKey::PLACEMENT . ' with scope ' . AgentScope::NODE->name,
        );

        TopologyPerNodePlacedHilos::validateTopology();
    }

    public function testPinnedPolicyPlacedAgentPassesValidation(): void
    {
        TopologyPinnedPolicyAgentHilos::validateTopology();

        $this->assertTrue(
            AgentRegistry::pinned(TopologyPinnedPolicyAgentHilos::AGENTS[TopologyValidAgent::AGENT_TYPE]),
        );
    }

    public function testNodeScopeCannotBePinned(): void
    {
        // The entry names POLICY too, so the scope alone is what refuses the mark here.
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(
            'cannot set ' . AgentRegistryKey::PINNED . ' without ' . AgentRegistryKey::PLACEMENT . ' '
            . AgentPlacement::POLICY->name . ': only a policy-placed agent can be moved',
        );

        TopologyPinnedPerNodeHilos::validateTopology();
    }

    public function testLeaderHostedAgentCannotBePinned(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(
            'cannot set ' . AgentRegistryKey::PINNED . ' without ' . AgentRegistryKey::PLACEMENT . ' '
            . AgentPlacement::POLICY->name . ': only a policy-placed agent can be moved',
        );

        TopologyPinnedWithoutPlacementHilos::validateTopology();
    }

    public function testPinnedMustBeABoolean(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(AgentRegistryKey::PINNED . '] must be a boolean');

        TopologyPinnedNotABooleanHilos::validateTopology();
    }

    public function testIdleWindowedInstanceAgentPassesValidation(): void
    {
        TopologyIdleWindowedAgentHilos::validateTopology();

        $this->assertSame(
            AgentRegistry::DEFAULT_IDLE_TIMEOUT_SEC,
            AgentRegistry::idleTimeout(TopologyIdleWindowedAgentHilos::AGENTS[TopologyIndexedFactoryAgent::AGENT_TYPE]),
        );
    }

    /** @return iterable<string, array{class-string<HilosFacade>}> Idle key declarations on a channel owner */
    public static function deliveryOwnerIdleDeclarations(): iterable
    {
        yield 'positive window' => [TopologyIdleDeliveryOwnerHilos::class];
        yield 'explicit null' => [TopologyNullIdleDeliveryOwnerHilos::class];
    }

    /** @param class-string<HilosFacade> $facade Inspected project, independent of the active application */
    #[DataProvider('deliveryOwnerIdleDeclarations')]
    public function testDeliveryChannelOwnerCannotDeclareIdleTimeout(string $facade): void
    {
        $activeFacade = HilosFacade::appClass();
        $this->assertTopologyErrors(static fn (): mixed => $facade::validateTopology(), [
            'AGENTS[' . HilosAgentType::HILOS_MAIL . '] owns delivery channel ' . MailDeliveryChannel::NAME
                . ' and cannot set ' . AgentRegistryKey::IDLE_TIMEOUT . ': no new traffic brings it back',
        ]);
        $this->assertSame($activeFacade, HilosFacade::appClass());
    }

    /** A registered channel does not remove the idle policy of an unrelated indexed instance. */
    public function testDeliveryChannelsStillAllowAnUnrelatedIndexedAgentsIdleTimeout(): void
    {
        TopologyDeliveryAndIdleInstanceHilos::validateTopology();

        $this->assertSame(
            AgentRegistry::DEFAULT_IDLE_TIMEOUT_SEC,
            AgentRegistry::idleTimeout(TopologyDeliveryAndIdleInstanceHilos::AGENTS[TopologyIndexedFactoryAgent::AGENT_TYPE]),
        );
    }

    public function testIdleWindowIsRefusedOnANonIndexedAgent(): void
    {
        // A node replica and a set-wide library come up from the bootstrap, and nothing addresses
        // them back into existence - so a window on one reads as an agent that never returns.
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(
            'cannot set ' . AgentRegistryKey::IDLE_TIMEOUT . ' without ' . AgentRegistryKey::INDEXED,
        );

        TopologyIdleTimeoutWithoutIndexHilos::validateTopology();
    }

    public function testIdleWindowMustBeAPositiveIntegerNumberOfSeconds(): void
    {
        // Refused rather than quietly ignored: a project that wrote '240' meant to declare the
        // policy, and an ignored key would leave the agent living forever with no word said.
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(
            AgentRegistryKey::IDLE_TIMEOUT . '] must be a positive integer number of seconds',
        );

        TopologyIdleTimeoutNotAnIntHilos::validateTopology();
    }

    public function testIdleWindowOfZeroSecondsIsRefused(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(
            AgentRegistryKey::IDLE_TIMEOUT . '] must be a positive integer number of seconds',
        );

        TopologyIdleTimeoutNotPositiveHilos::validateTopology();
    }

    public function testPageTablesRejectUnknownPages(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyUnknownPageTableReferenceHilos::validateTopology();
            },
            [
                'PAGE_TABLES[missing_page] references a page missing from PAGES',
            ],
        );
    }

    public function testPageTablesRejectUnknownTables(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('PAGE_TABLES[valid_page][missing_table] references a source missing'
            . ' from TABLES, BROWSER_LISTS, BROWSER_TABLES, and BROWSER_DATA');

        TopologyUnknownTableReferenceHilos::validateTopology();
    }

    public function testRegisteredTablesMustExtendTableDefinition(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('TABLES[bad_table] class');
        $this->expectExceptionMessage('must extend ' . TableDefinition::class);

        TopologyInvalidRegisteredTableHilos::validateTopology();
    }

    public function testBrowserTableKeysMustMatchTableConstants(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('BROWSER_TABLES[wrong_browser_table] key must match');

        TopologyInvalidBrowserTableHilos::validateTopology();
    }

    public function testInitRunsTopologyValidationBeforeLayerInitialization(): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('PAGES[wrong_page] key must match');

        TopologyInitInvalidHilos::init();
    }

    /**
     * A project that replaces the stub registry wholesale passes validation, and the registry the
     * validator let through resolves to that project's words.
     *
     * The refusal cases after this one pin what the rule rejects; this one pins what it must let
     * through, which {@see testValidTopologyPasses()} does not cover: that facade leaves
     * PROTECTED_MODE_STUB alone, so the registry it validates green is the framework's own
     * entries, and a rule that refused every override would look just as green.
     *
     * Resolution is asserted next to validation because shape and words are separate questions:
     * the rule only judges that the entries are well formed, while the case worth pinning is that
     * an operation nobody registered falls back to the PROJECT's default and not to the
     * framework's. Both steps take the registry through {@see HilosFacade::catalogConstantOf()},
     * the seam the validator reads it with. What this test does NOT reach is
     * {@see HilosFacade::protectedModeStubRegistry()}, the seam a live maintenance surface
     * resolves through: that one answers off the mounted app class, and this fixture is a facade
     * class the test never mounts.
     */
    public function testProtectedModeStubOverridePassesValidation(): void
    {
        TopologyProtectedModeStubOverrideHilos::validateTopology();

        $registry = HilosFacade::catalogConstantOf(
            TopologyProtectedModeStubOverrideHilos::class,
            'PROTECTED_MODE_STUB',
        );
        $this->assertIsArray($registry);

        $copy = ProtectedModeStubCopy::fromRegistry($registry, 'restore');
        $this->assertSame('Restoring a backup', $copy->title);
        $this->assertSame('The data is being restored.', $copy->message);

        $copy = ProtectedModeStubCopy::fromRegistry($registry, 'reindex');
        $this->assertSame('Project maintenance', $copy->title);
        $this->assertSame('This project is briefly unavailable.', $copy->message);
    }

    public function testProtectedModeStubMissingDefaultEntryFails(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyProtectedModeStubMissingDefaultHilos::validateTopology();
            },
            [
                'PROTECTED_MODE_STUB is missing the ' . ProtectedModeStubConstants::DEFAULT_OPERATION . ' entry',
            ],
        );
    }

    public function testProtectedModeStubMissingManualMaintenanceEntryFails(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyProtectedModeStubMissingManualMaintenanceHilos::validateTopology();
            },
            [
                'PROTECTED_MODE_STUB is missing the '
                    . StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE . ' entry',
            ],
        );
    }

    public function testProtectedModeStubBrokenEntriesFail(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyProtectedModeStubBrokenEntryHilos::validateTopology();
            },
            [
                'PROTECTED_MODE_STUB[' . ProtectedModeStubConstants::DEFAULT_OPERATION . ']['
                    . ProtectedModeStubConstants::TITLE . '] must be a non-empty string',
                'PROTECTED_MODE_STUB[' . ProtectedModeStubConstants::DEFAULT_OPERATION . ']['
                    . ProtectedModeStubConstants::MESSAGE . '] must be a non-empty string',
                'PROTECTED_MODE_STUB[' . ProtectedModeStubConstants::DEFAULT_OPERATION . ']['
                    . ProtectedModeStubConstants::BANNER_MESSAGE . '] must be a non-empty string',
                'PROTECTED_MODE_STUB[broken_entry_operation] must be an array carrying '
                    . ProtectedModeStubConstants::TITLE . ' and ' . ProtectedModeStubConstants::MESSAGE
                    . ' and ' . ProtectedModeStubConstants::BANNER_MESSAGE,
            ],
        );
    }

    /**
     * An entry that words the maintenance surface but not the banner is refused.
     *
     * The case a project written before HIL-736 lands in: two fields used to be the whole entry,
     * and the registry that carried them was legal. It stops being legal the moment the banner
     * has words of its own, and it has to stop loudly - a registry silently short one field
     * leaves an admitted operator reading the frontend's last-resort sentence in a project that
     * speaks in its own voice everywhere else.
     */
    public function testProtectedModeStubEntryWithoutTheBannerSentenceFails(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyProtectedModeStubNoBannerHilos::validateTopology();
            },
            [
                'PROTECTED_MODE_STUB[' . ProtectedModeStubConstants::DEFAULT_OPERATION . ']['
                    . ProtectedModeStubConstants::BANNER_MESSAGE . '] must be a non-empty string',
            ],
        );
    }

    public function testProtectedModeStubUnknownEntryFieldFails(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyProtectedModeStubUnknownFieldHilos::validateTopology();
            },
            [
                'PROTECTED_MODE_STUB[' . ProtectedModeStubConstants::DEFAULT_OPERATION
                    . '] contains unknown entry fields: mesage',
            ],
        );
    }

    public function testProtectedModeStubNonStringOperationKeyFails(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyProtectedModeStubNumericKeyHilos::validateTopology();
            },
            [
                'PROTECTED_MODE_STUB contains a non-string or empty operation key',
            ],
        );
    }

    public function testPageCatalogEntryMissingATextOrNamingAnUnknownParentFails(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyPageCatalogBrokenHilos::validateTopology();
            },
            [
                'PAGE_CATALOG[' . TopologyPageCatalogBrokenCatalog::NO_LABEL . ']['
                    . PageCatalogConstants::CATALOG_ENTRY_LABEL . '] must be a non-empty string',
                'PAGE_CATALOG[' . TopologyPageCatalogBrokenCatalog::LOST_PARENT . ']['
                    . PageCatalogConstants::CATALOG_ENTRY_PARENT . '] names no catalog entry',
                'PAGE_CATALOG[' . TopologyPageCatalogBrokenCatalog::NO_LEAD . ']['
                    . PageCatalogConstants::CATALOG_ENTRY_LEAD . '] must be a non-empty string',
            ],
        );
    }

    public function testPageCatalogCycleFails(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyPageCatalogCycleHilos::validateTopology();
            },
            [
                'PAGE_CATALOG[' . TopologyPageCatalogCycleCatalog::LEFT
                    . '] sits in a parent cycle and never reaches the tree root',
                'PAGE_CATALOG[' . TopologyPageCatalogCycleCatalog::RIGHT
                    . '] sits in a parent cycle and never reaches the tree root',
            ],
        );
    }

    /**
     * The index names the position in the merged list, where project sections precede framework
     * sections.
     */
    public function testPageCatalogSectionItemWithoutAnEntryFails(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyPageCatalogSectionHilos::validateTopology();
            },
            ['PAGE_CATALOG dashboard section 0 lists an item with no catalog entry'],
        );
    }

    /**
     * The dashboard reads a section's texts unconditionally when it builds its cards, so an
     * untitled section is refused at startup rather than drawn with a blank heading.
     */
    public function testPageCatalogSectionWithoutTextsFails(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyPageCatalogSectionHilos::validateTopology();
            },
            [
                'PAGE_CATALOG dashboard section 1[' . PageCatalogConstants::SECTION_TITLE
                    . '] must be a non-empty string',
                'PAGE_CATALOG dashboard section 1[' . PageCatalogConstants::SECTION_DESCRIPTION
                    . '] must be a non-empty string',
            ],
        );
    }

    public function testPageCatalogNamingANonProviderFails(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyPageCatalogNotAProviderHilos::validateTopology();
            },
            ['PAGE_CATALOG class ' . TopologyTestDbContext::class . ' must implement '
                . PageCatalogProviderInterface::class],
        );
    }

    /**
     * Explicit nulls and coercible values do not satisfy the optional metadata types.
     */
    public function testPageCatalogHeadMetadataRequiresExactTypes(): void
    {
        $this->assertPageCatalogErrors(TopologyPageCatalogHeadTypesHilos::class, [
            'PAGE_CATALOG[breadcrumb_null][breadcrumb] must be a string',
            'PAGE_CATALOG[breadcrumb_bool][breadcrumb] must be a string',
            'PAGE_CATALOG[breadcrumb_int][breadcrumb] must be a string',
            'PAGE_CATALOG[breadcrumb_array][breadcrumb] must be a string',
            'PAGE_CATALOG[entity_null][entity] must be a bool',
            'PAGE_CATALOG[entity_zero][entity] must be a bool',
            'PAGE_CATALOG[entity_one][entity] must be a bool',
            'PAGE_CATALOG[entity_float][entity] must be a bool',
            'PAGE_CATALOG[entity_string][entity] must be a bool',
            'PAGE_CATALOG[entity_array][entity] must be a bool',
            'PAGE_CATALOG[head_null][pageHead] must be a bool',
            'PAGE_CATALOG[head_zero][pageHead] must be a bool',
            'PAGE_CATALOG[head_one][pageHead] must be a bool',
            'PAGE_CATALOG[head_float][pageHead] must be a bool',
            'PAGE_CATALOG[head_string][pageHead] must be a bool',
            'PAGE_CATALOG[head_array][pageHead] must be a bool',
        ]);
    }

    /**
     * Adoption cannot create an owner on a tab or outside the admin/profile branches, even on an entity.
     */
    public function testPageCatalogHeadCanBeEnabledOnlyOnARowOwner(): void
    {
        $this->assertPageCatalogErrors(TopologyPageCatalogHeadPlacementHilos::class, [
            'PAGE_CATALOG[' . HilosPageConstants::HILOS_DASHBOARD . '][pageHead] may be true only on a row owner',
            'PAGE_CATALOG[' . HilosPageConstants::HILOS_PROFILE_SIGN_IN . '][pageHead] may be true only on a row owner',
            'PAGE_CATALOG[outside_entity][pageHead] may be true only on a row owner',
            'PAGE_CATALOG[outside_child][pageHead] may be true only on a row owner',
            'PAGE_CATALOG[ordinary_tab][pageHead] may be true only on a row owner',
            'PAGE_CATALOG[ordinary_nested_tab][pageHead] may be true only on a row owner',
            'PAGE_CATALOG[adopted_tab][pageHead] may be true only on a row owner',
        ]);
    }

    /** A profile owner and its entity descendants are valid without registering a profile root page. */
    public function testProfileHeadOwnersPassWithoutRuntimeOrRegisteredPages(): void
    {
        HilosFacade::$db = null;
        HilosFacade::$rt = null;
        HilosFacade::$sr = null;

        self::assertSame([], TopologyProfilePageHeadHilos::PAGES);
        TopologyProfilePageHeadHilos::validateTopology();
        self::assertNull(HilosFacade::$db);
        self::assertNull(HilosFacade::$rt);
        self::assertNull(HilosFacade::$sr);
    }

    /**
     * Every non-entity descendant in an adopted row needs a caption, including a tab's child.
     */
    public function testPageCatalogAdoptedTabsCannotHaveEmptyBreadcrumbCaptions(): void
    {
        $this->assertPageCatalogErrors(TopologyPageCatalogHeadBlankTabsHilos::class, [
            'PAGE_CATALOG[empty_tab][breadcrumb] must be non-empty for a tab of page head owner enabled_section',
            'PAGE_CATALOG[empty_grandchild][breadcrumb] must be non-empty for a tab of page head owner enabled_section',
            'PAGE_CATALOG[empty_entity_tab][breadcrumb] must be non-empty for a tab of page head owner enabled_entity',
            'PAGE_CATALOG[empty_profile_tab][breadcrumb] must be non-empty for a tab of page head owner hilos_profile',
            'PAGE_CATALOG[empty_profile_grandchild][breadcrumb] must be non-empty for a tab of page head owner hilos_profile',
            'PAGE_CATALOG[empty_profile_entity_tab][breadcrumb] must be non-empty for a tab of page head owner profile_entity',
        ]);
    }

    /**
     * Empty ancestor and owner captions are legal; a disabled entity cuts off the adopted row.
     */
    public function testPageCatalogHeadBoundariesAndOptionalDefaultsPassWithoutRuntimeOrRegisteredPages(): void
    {
        HilosFacade::$db = null;
        HilosFacade::$rt = null;
        HilosFacade::$sr = null;

        $this->assertSame([], TopologyPageCatalogHeadValidHilos::PAGES);
        TopologyPageCatalogHeadValidHilos::validateTopology();
        $this->assertNull(HilosFacade::$db);
        $this->assertNull(HilosFacade::$rt);
        $this->assertNull(HilosFacade::$sr);
    }

    /**
     * The framework country's adopted entity row is valid without activating its pages.
     */
    public function testPageCatalogCountryHeadPassesWithoutCountryPageRegistration(): void
    {
        $this->assertArrayNotHasKey(HilosPageConstants::HILOS_I18N_COUNTRY, TopologyValidHilos::PAGES);
        $this->assertArrayNotHasKey(HilosPageConstants::HILOS_I18N_COUNTRY_NAMES, TopologyValidHilos::PAGES);
        TopologyValidHilos::validateTopology();
    }

    /**
     * A head declared before a malformed ancestor must wait for the whole catalog's validation.
     */
    public function testPageCatalogMalformedEntriesAndParentsFailBeforeHeadTraversal(): void
    {
        $this->assertPageCatalogErrors(TopologyPageCatalogHeadMalformedHilos::class, [
            'PAGE_CATALOG[malformed_entry] must be an array carrying label and lead',
            'PAGE_CATALOG[malformed_parent][parent] names no catalog entry',
            'PAGE_CATALOG[malformed_type][entity] must be a bool',
        ]);
    }

    public function testWellFormedBrowserDeclarationsPass(): void
    {
        TopologyBrowserValidHilos::validateTopology();

        $this->addToAssertionCount(1);
    }

    public function testPageBrowserDeclarationShapeIsJudged(): void
    {
        $path = 'PAGES[' . TopologyBrowserBrokenPage::PAGE . '] class ' . TopologyBrowserBrokenPage::class
            . '::BROWSER';

        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserBrokenPageHilos::validateTopology();
            },
            [
                "{$path} declares an unknown key unknown_browser_key",
                "{$path} signal must be a non-empty string",
                "{$path} params[untyped_param] must declare type string or positive_int",
                "{$path} params[unbooled_param] required must be a bool",
                "{$path} guards[0] must declare a known type (db_exists, access, authenticated)",
                "{$path} guards[1] of type access must declare a non-empty field",
                "{$path} guards[2] source must declare type and key",
                "{$path} guards[2] key ref must declare a known type (accept_key, page_param, table_param)",
                "{$path} guards[2] error must be one of 404, 403",
                "{$path} guards[3] of type authenticated must declare neither source nor field",
            ],
        );
    }

    public function testPageGuardKeyMustNameARequiredPageParam(): void
    {
        $path = 'PAGES[' . TopologyBrowserGuardKeyPage::PAGE . '] class ' . TopologyBrowserGuardKeyPage::class
            . '::BROWSER';

        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserGuardKeyHilos::validateTopology();
            },
            [
                "{$path} guards[0] key page_param botId is not declared in params",
                "{$path} guards[0] key page_param botId must be declared required in params",
                "{$path} guards[1] key page_param tab must be declared required in params",
            ],
        );
    }

    public function testBrowserSourceDeclarationShapeIsJudged(): void
    {
        $path = 'BROWSER_LISTS[' . TopologyBrowserBrokenList::LIST . '] class ' . TopologyBrowserBrokenList::class
            . '::BROWSER';

        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserBrokenListHilos::validateTopology();
            },
            [
                "{$path} declares an unknown key unknown_source_key",
                "{$path} items[0] source must declare type db or rt",
                "{$path} items[0] must declare a non-empty itemKey",
                "{$path} items[0] where[ownerId] ref must declare a known type"
                    . ' (accept_key, page_param, table_param)',
                "{$path} items[0] where[draftId] table_param missing_param is not declared in params",
                "{$path} sources must list exactly the sources items reference"
                    . ' (missing: memcache:drafts; unused: db:unused_collection)',
            ],
        );
    }

    public function testBrowserDeclarationContainersMustBeArrays(): void
    {
        $pagePath = 'PAGES[' . TopologyBrowserNonArrayPage::PAGE . '] class ' . TopologyBrowserNonArrayPage::class
            . '::BROWSER';
        $tablePath = 'BROWSER_TABLES[' . TopologyBrowserNonArrayTable::TABLE . '] class '
            . TopologyBrowserNonArrayTable::class . '::BROWSER';

        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserNonArrayHilos::validateTopology();
            },
            [
                "{$pagePath} params must be a map of param declarations",
                "{$pagePath} guards must be a list of guard declarations",
                "{$tablePath} rows[0] fields must be an array",
                "{$tablePath} rows[0] where must be an array",
                "{$tablePath} rows[1] must be an array",
                "{$tablePath} sources must be a list of source declarations",
            ],
        );
    }

    public function testANotPersonalDeclarationOpensOnlyRuntimeAndComputedFieldsOfItsRow(): void
    {
        $path = 'BROWSER_TABLES[' . TopologyBrowserNotPersonalTable::TABLE . '] class '
            . TopologyBrowserNotPersonalTable::class . '::BROWSER';

        // Row 2 is the valid case: a runtime field opened, and nothing reported for it. Row 0 opens 'label', a
        // field its database source projects: whether that is a column is asked in the second moment (P-443).
        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserNotPersonalHilos::validateTopology();
            },
            [
                "{$path} rows[0] notPersonal names ghost, which is not a field of this row",
                "{$path} rows[1] notPersonal must be a list of field names",
            ],
        );
    }

    public function testBrowserBindingParamNamesAreCrossChecked(): void
    {
        $path = 'PAGE_LISTS[' . TopologyBrowserBindingPage::PAGE . '][' . TopologyBrowserBindingList::LIST . ']';
        $otherPath = 'PAGE_LISTS[' . TopologyBrowserBindingPage::PAGE . ']['
            . TopologyBrowserBindingOtherList::LIST . ']';

        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserBrokenBindingHilos::validateTopology();
            },
            [
                "{$path} params[unknown_param] is not declared by " . TopologyBrowserBindingList::class
                    . '::BROWSER params',
                "{$path} params[ownerId] page_param missing_page_param is not declared in params",
                "{$path} does not fill required param viewerId of " . TopologyBrowserBindingList::class . '::BROWSER',
                "{$otherPath} params must be a map of param references",
            ],
        );
    }

    public function testTopologyReferencesRejectSourcesNoLayerMounts(): void
    {
        HilosFacade::$db = new TopologyTestDbContext();
        HilosFacade::$rt = null;
        $tablePath = 'BROWSER_TABLES[' . TopologyBrowserUnmountedTable::TABLE . '] class '
            . TopologyBrowserUnmountedTable::class . '::BROWSER';
        $pagePath = 'PAGES[' . TopologyBrowserUnmountedPage::PAGE . '] class '
            . TopologyBrowserUnmountedPage::class . '::BROWSER';

        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserUnmountedHilos::validateTopologyReferences();
            },
            [
                "{$tablePath} rows[0] source key owners is not a mounted db collection",
                "{$tablePath} rows[1] names an rt source, but this project mounts no runtime",
                "{$pagePath} guards[0] source key guardians is not a mounted db collection",
            ],
        );
    }

    public function testTopologyReferencesRejectSourcesTheRuntimeDoesNotMount(): void
    {
        HilosFacade::$db = new TopologyTestDbContext();
        $runtime = new TopologyEmptyRtContext();
        $runtime->configure();
        HilosFacade::$rt = $runtime;
        $tablePath = 'BROWSER_TABLES[' . TopologyBrowserUnmountedTable::TABLE . '] class '
            . TopologyBrowserUnmountedTable::class . '::BROWSER';

        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserUnmountedHilos::validateTopologyReferences();
            },
            [
                "{$tablePath} rows[1] source key presences is not a mounted rt source",
            ],
        );
    }

    public function testTopologyReferencesAcceptMountedSources(): void
    {
        $db = new TopologyMountedDbContext();
        $db->configure();
        HilosFacade::$db = $db;
        $runtime = new TopologyMountedRtContext();
        $runtime->configure();
        HilosFacade::$rt = $runtime;

        $this->assertFalse(isset($runtime->presences));
        $this->assertTrue($runtime->hasSource('presences'));

        TopologyBrowserMountedHilos::validateTopologyReferences();

        $this->addToAssertionCount(1);
    }

    public function testABrowserJoinByAnUnindexedColumnIsRefused(): void
    {
        $db = new TopologyMountedDbContext();
        $db->configure();
        HilosFacade::$db = $db;
        $runtime = new TopologyMountedRtContext();
        $runtime->configure();
        HilosFacade::$rt = $runtime;

        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserUnindexedJoinHilos::validateTopologyReferences();
            },
            [
                "BROWSER_TABLES[browser_unindexed_join_table]: join column 'nickname' of source 'owners'"
                . ' is neither the primary key nor the leftmost column of an index that can answer a lookup by value',
            ],
        );
    }

    public function testANotPersonalDeclarationOnADatabaseColumnIsRefusedOnceTheCollectionIsMounted(): void
    {
        $db = new TopologyMountedDbContext();
        $db->configure();
        HilosFacade::$db = $db;
        $runtime = new TopologyMountedRtContext();
        $runtime->configure();
        HilosFacade::$rt = $runtime;
        $path = 'BROWSER_TABLES[' . TopologyBrowserNotPersonalColumnTable::TABLE . '] class '
            . TopologyBrowserNotPersonalColumnTable::class . '::BROWSER';

        // 'label' is read from 'name', which the entity has no column for, so opening it is allowed.
        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserNotPersonalColumnHilos::validateTopologyReferences();
            },
            [
                "{$path} rows[0] notPersonal names owner, which is the column owner_id of owners;"
                    . " the entity's verdict (_pii / _piiNotPersonal) decides whether it is personal",
            ],
        );
    }

    public function testABrowserJoinByTheLeftmostColumnOfAnIndexIsAccepted(): void
    {
        $db = new TopologyMountedDbContext();
        $db->configure();
        HilosFacade::$db = $db;
        $runtime = new TopologyMountedRtContext();
        $runtime->configure();
        HilosFacade::$rt = $runtime;

        TopologyBrowserIndexedJoinHilos::validateTopologyReferences();

        $this->addToAssertionCount(1);
    }

    public function testABrowserJoinByAColumnWithOnlyFulltextIndexIsRefused(): void
    {
        $db = new TopologyMountedFulltextDbContext();
        $db->configure();
        HilosFacade::$db = $db;
        $runtime = new TopologyMountedRtContext();
        $runtime->configure();
        HilosFacade::$rt = $runtime;

        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserFulltextIndexedJoinHilos::validateTopologyReferences();
            },
            [
                "BROWSER_TABLES[browser_fulltext_indexed_join_table]: join column 'owner_id' of source 'owners_fulltext'"
                . ' is neither the primary key nor the leftmost column of an index that can answer a lookup by value',
            ],
        );
    }

    /** A list item joined by a field of its anchor declares no key of its own, and both moments accept it (HIL-1662). */
    public function testAListItemJoinedByAnIndexedFieldOfItsAnchorIsAccepted(): void
    {
        $this->mountReferenceLayers(new TopologyMountedDbContext());

        TopologyBrowserAnchorFieldHilos::validateTopology();
        TopologyBrowserAnchorFieldHilos::validateTopologyReferences();

        $this->addToAssertionCount(1);
    }

    /** A MANY item is a set, not a joined row: without a key it is refused as before. */
    public function testAManyListItemWithoutAKeyIsRefused(): void
    {
        $path = 'BROWSER_LISTS[' . TopologyBrowserAnchorFieldManyList::LIST . '] class '
            . TopologyBrowserAnchorFieldManyList::class . '::BROWSER';

        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserAnchorFieldManyHilos::validateTopology();
            },
            ["{$path} items[1] must declare a non-empty itemKey"],
        );
    }

    /** VIA on an indexed column that is not the source's primary key: the joined row would have no key to be read by. */
    public function testAJoinByAnAnchorFieldIsRefusedWhenViaNamesNoPrimaryKey(): void
    {
        $this->mountReferenceLayers(new TopologyMountedDbContext());
        $path = 'BROWSER_LISTS[' . TopologyBrowserAnchorFieldForeignViaList::LIST . '] class '
            . TopologyBrowserAnchorFieldForeignViaList::class . '::BROWSER';

        TopologyBrowserAnchorFieldForeignViaHilos::validateTopology();
        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserAnchorFieldForeignViaHilos::validateTopologyReferences();
            },
            [
                "{$path} items[1]: via column 'ownerId' of source 'guardians'"
                    . ' is not its primary key, and an item joined by an anchor field is read by that key',
            ],
        );
    }

    /** The way back asks the anchor table by the anchor field, so a column with no equality index is refused. */
    public function testAJoinByAnAnchorFieldIsRefusedWhenTheAnchorTableHasNoIndexForIt(): void
    {
        $this->mountReferenceLayers(new TopologyMountedFulltextDbContext());
        $path = 'BROWSER_LISTS[' . TopologyBrowserAnchorFieldUnindexedList::LIST . '] class '
            . TopologyBrowserAnchorFieldUnindexedList::class . '::BROWSER';

        TopologyBrowserAnchorFieldUnindexedHilos::validateTopology();
        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserAnchorFieldUnindexedHilos::validateTopologyReferences();
            },
            [
                "{$path} items[1]: anchor field 'ownerId' of source 'owners_fulltext'"
                    . ' is neither the primary key nor the leftmost column of an index that can answer a lookup by value',
            ],
        );
    }

    /** A runtime anchor has no table to ask the way back, and nothing needs one today: refused out loud. */
    public function testAJoinByAnAnchorFieldIsRefusedWhenTheAnchorIsNotADatabaseSource(): void
    {
        $this->mountReferenceLayers(new TopologyMountedDbContext());
        $path = 'BROWSER_LISTS[' . TopologyBrowserAnchorFieldRuntimeAnchorList::LIST . '] class '
            . TopologyBrowserAnchorFieldRuntimeAnchorList::class . '::BROWSER';

        TopologyBrowserAnchorFieldRuntimeAnchorHilos::validateTopology();
        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserAnchorFieldRuntimeAnchorHilos::validateTopologyReferences();
            },
            [
                "{$path} items[1]: joins by anchor field 'ownerId' of an anchor that is not"
                    . ' a db source, and a change of the joined source is delivered by asking the anchor table',
            ],
        );
    }

    /** An anchor field the anchor does not project names no column to ask the way back by: refused, not read as null. */
    public function testAJoinByAnAnchorFieldIsRefusedWhenTheAnchorDoesNotProjectIt(): void
    {
        $this->mountReferenceLayers(new TopologyMountedDbContext());
        $path = 'BROWSER_LISTS[' . TopologyBrowserAnchorFieldUnprojectedList::LIST . '] class '
            . TopologyBrowserAnchorFieldUnprojectedList::class . '::BROWSER';

        TopologyBrowserAnchorFieldUnprojectedHilos::validateTopology();
        $this->assertTopologyErrors(
            static function (): void {
                TopologyBrowserAnchorFieldUnprojectedHilos::validateTopologyReferences();
            },
            [
                "{$path} items[1]: joins by anchor field 'ownerId',"
                    . " which the fields of anchor source 'owners' do not project",
            ],
        );
    }

    public function testInitRunsTopologyReferenceValidationAfterLayerInitialization(): void
    {
        try {
            TopologyBrowserUnmountedHilos::init();
        } catch (InvalidTopologyException $exception) {
            $this->assertStringContainsString(
                'source key owners is not a mounted db collection',
                $exception->getMessage(),
            );
            $this->assertInstanceOf(TopologyTestDbContext::class, HilosFacade::$db);

            return;
        }

        $this->fail('Expected topology reference validation to run once the layers were up');
    }

    public function testAnAgentParkingThrottledActionsIsRefusedWhenNobodyTakesTheVerdict(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyThrottleNoVerdictHilos::validateTopology();
            },
            [
                'AGENTS[' . TopologyThrottleParkingAgent::AGENT_TYPE . '] class ' . TopologyThrottleParkingAgent::class
                    . ' parks throttled actions (its own THROTTLED_ACTIONS) but no agent declares '
                    . HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT . ' in AGENT_SIGNALS',
                'Declare it with ' . ThrottleVerdictSignalData::class,
            ],
        );
    }

    public function testAPageParkingThrottledActionsIsNamedInTheRefusalOfItsAgent(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyThrottlePageHilos::validateTopology();
            },
            [
                'AGENTS[' . TopologyValidAgent::AGENT_TYPE . '] class ' . TopologyValidAgent::class
                    . ' parks throttled actions (PAGES[' . TopologyThrottlePage::PAGE . ']) but no agent declares '
                    . HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT . ' in AGENT_SIGNALS',
            ],
        );
    }

    public function testAParkingAgentIsRefusedWhenAnotherAgentHoldsTheVerdict(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyThrottleVerdictElsewhereHilos::validateTopology();
            },
            [
                'AGENTS[' . TopologyThrottleParkingAgent::AGENT_TYPE . '] class ' . TopologyThrottleParkingAgent::class
                    . ' parks throttled actions (its own THROTTLED_ACTIONS) but '
                    . HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT . ' is declared by AGENTS['
                    . TopologyThrottleVerdictAgent::AGENT_TYPE . ']',
                'Each parking agent must own its THROTTLE_VERDICT_SIGNAL',
            ],
        );
    }

    public function testAParkingAgentIsRefusedWhenItTakesTheVerdictUntyped(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyThrottleUntypedVerdictHilos::validateTopology();
            },
            [
                'AGENTS[' . TopologyThrottleUntypedVerdictAgent::AGENT_TYPE . '] class '
                    . TopologyThrottleUntypedVerdictAgent::class
                    . ' parks throttled actions (its own THROTTLED_ACTIONS) and declares '
                    . HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT . ' without '
                    . ThrottleVerdictSignalData::class,
                'the verdict arrives untyped',
            ],
        );
    }

    public function testAnIndexedParkingAgentIsRefusedWhenTheVerdictNamesNoIndexField(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyThrottleIndexedHilos::validateTopology();
            },
            [
                'AGENTS[' . TopologyThrottleIndexedAgent::AGENT_TYPE . '] class '
                    . TopologyThrottleIndexedAgent::class
                    . ' is indexed and parks throttled actions (its own THROTTLED_ACTIONS), but declares '
                    . HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT . " without an '"
                    . AgentSignalConfigKey::INDEX_FIELD . "'",
                "Declare AgentSignalConfigKey::INDEX_FIELD => '" . ThrottleVerdictSignalData::agentIndex . "'",
            ],
        );
    }

    public function testAnAccountOperationStepMustBeDeclaredByItsOwnAgentType(): void
    {
        $missing = $this->accountOperationRouteErrors([
            'participant' => [AgentRegistryKey::WORKER => TopologyAccountOperationMissingAgent::class],
        ]);
        self::assertCount(1, $missing);
        self::assertStringContainsString('account operation step account_operation_step but no agent declares it in AGENT_SIGNALS', $missing[0]);

        $elsewhere = $this->accountOperationRouteErrors([
            'participant' => [AgentRegistryKey::WORKER => TopologyAccountOperationMissingAgent::class],
            'other' => [AgentRegistryKey::WORKER => TopologyAccountOperationAgent::class],
        ]);
        self::assertCount(1, $elsewhere);
        self::assertStringContainsString('account operation step account_operation_step but it is declared by AGENTS[other]', $elsewhere[0]);
    }

    public function testAnAccountOperationStepRequiresTheExactAskDto(): void
    {
        foreach ([TopologyAccountOperationUntypedAgent::class, TopologyAccountOperationWrongDtoAgent::class] as $class) {
            $errors = $this->accountOperationRouteErrors(['participant' => [AgentRegistryKey::WORKER => $class]]);
            self::assertCount(1, $errors);
            self::assertStringContainsString(
                'account operation step account_operation_step without ' . AccountOperationAskSignalData::class,
                $errors[0],
            );
        }
    }

    public function testAnIndexedAccountOperationStepUsesTheSavedOwnerIndex(): void
    {
        foreach ([TopologyAccountOperationAgent::class, TopologyAccountOperationWrongIndexAgent::class] as $class) {
            $errors = $this->accountOperationRouteErrors([
                'participant' => [AgentRegistryKey::WORKER => $class, AgentRegistryKey::INDEXED => true],
            ]);
            self::assertCount(1, $errors);
            self::assertStringContainsString('is indexed but declares account operation step', $errors[0]);
            self::assertStringContainsString("Declare AgentSignalConfigKey::INDEX_FIELD => 'ownerIndex'", $errors[0]);
        }
        self::assertSame([], $this->accountOperationRouteErrors([
            'participant' => [AgentRegistryKey::WORKER => TopologyAccountOperationIndexedAgent::class, AgentRegistryKey::INDEXED => true],
            'singleton' => [AgentRegistryKey::WORKER => TopologyAccountOperationAgent::class],
        ]));
    }

    public function testARegisteredProjectErasureOwnerMustNameItsAccountOperationStep(): void
    {
        $errors = $this->accountOperationRouteErrors([
            'project_owner' => [AgentRegistryKey::WORKER => TopologyAccountOperationEmptyProjectAgent::class],
        ]);
        self::assertCount(1, $errors);
        self::assertStringContainsString('is an account erasure project owner but ACCOUNT_OPERATION_SIGNAL must be a non-empty', $errors[0]);
        self::assertStringContainsString('account operation step signal name', $errors[0]);
        $this->assertTopologyErrors(
            static fn (): mixed => TopologyAccountOperationEmptyProjectHilos::validateTopology(),
            ['ACCOUNT_OPERATION_SIGNAL must be a non-empty account operation step signal name'],
        );
        self::assertSame([], $this->accountOperationRouteErrors([
            'unrelated' => [AgentRegistryKey::WORKER => TopologyTestAgent::class],
        ]));
    }

    /**
     * Uses the declaration judge alone; real demo startup tests cover its public validation entry.
     *
     * @param array $agents Registered worker classes
     * @return list<string> Account operation route refusals
     */
    private function accountOperationRouteErrors(array $agents): array
    {
        return (function () use ($agents): array {
            $errors = [];
            $this->validateAccountOperationRoutes(
                $agents,
                AgentSignalRouteRegistry::routes($agents),
                AgentSignalRouteRegistry::dtoRoutes($agents),
                AgentSignalRouteRegistry::indexFields($agents),
                $errors,
            );

            return $errors;
        })->call(new TopologyValidator());
    }

    public function testAnAgentTakingTheVerdictWithItsDtoMayParkThrottledActions(): void
    {
        TopologyThrottleVerdictHilos::validateTopology();

        $this->addToAssertionCount(1);
    }

    public function testTwoParkingAgentsMayOwnDifferentTypedVerdictNames(): void
    {
        TopologyThrottleTwoHostsHilos::validateTopology();
        $this->assertSame([
            HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT => TopologyThrottleVerdictAgent::AGENT_TYPE,
            HilosSignalConstants::STATUS_THROTTLE_VERDICT => TopologyThrottleSecondHostAgent::AGENT_TYPE,
        ], TopologyThrottleTwoHostsHilos::getAgentSignalRoutes());
    }

    public function testAParkingAgentIsRefusedForEmptyVerdictName(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyThrottleEmptyNameHilos::validateTopology();
            },
            [
                'THROTTLE_VERDICT_SIGNAL must be a non-empty signal name',
            ],
        );
    }

    public function testAParkingAgentIsRefusedForMissingOwnVerdictRoute(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyThrottleMissingOwnHilos::validateTopology();
            },
            [
                'no agent declares status_throttle_verdict in AGENT_SIGNALS',
            ],
        );
    }

    public function testAParkingAgentIsRefusedForWrongVerdictDto(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyThrottleWrongDtoHilos::validateTopology();
            },
            [
                'declares status_throttle_verdict without',
                'the verdict arrives untyped',
            ],
        );
    }

    public function testAParkingAgentIsRefusedForWrongVerdictIndex(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyThrottleWrongIndexHilos::validateTopology();
            },
            [
                'is indexed and parks throttled actions',
                "Declare AgentSignalConfigKey::INDEX_FIELD => 'agentIndex'",
            ],
        );
    }

    public function testAParkingAgentIsRefusedForDuplicateVerdictOwnership(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyThrottleDuplicateHilos::validateTopology();
            },
            [
                'Agent signal hilos_auth_throttle_verdict is declared by multiple agents',
            ],
        );
    }

    public function testReadingActionsThatAreEmptyOrNotOwnedByThePageAreRefused(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyReadingActionsForeignHilos::validateTopology();
            },
            [
                'PAGES[' . TopologyReadingActionsForeignPage::PAGE . '] class ' . TopologyReadingActionsForeignPage::class
                    . ' READING_ACTIONS must list non-empty action names',
                'PAGES[' . TopologyReadingActionsForeignPage::PAGE . '] class ' . TopologyReadingActionsForeignPage::class
                    . ' READING_ACTIONS names ' . TopologyReadingActionsForeignPage::FOREIGN_ACTION
                    . ', which it does not own through ACTIONS',
            ],
        );
    }

    public function testAPageOfAnyLevelMayDeclareItsOwnActionsReading(): void
    {
        TopologyReadingActionsNotAdminHilos::validateTopology();

        $this->addToAssertionCount(1);
    }

    public function testAnAgentsReadingAndExitListsNameOnlyItsOwnActions(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyReadingActionsAgentHilos::validateTopology();
            },
            [
                'AGENTS[' . TopologyReadingActionsAgent::AGENT_TYPE . '] class ' . TopologyReadingActionsAgent::class
                    . ' READING_ACTIONS must list non-empty action names',
                'AGENTS[' . TopologyReadingActionsAgent::AGENT_TYPE . '] class ' . TopologyReadingActionsAgent::class
                    . ' READING_ACTIONS names ' . TopologyReadingActionsAgent::FOREIGN_ACTION
                    . ', which it does not own through AGENT_ACTIONS',
                'AGENTS[' . TopologyReadingActionsAgent::AGENT_TYPE . '] class ' . TopologyReadingActionsAgent::class
                    . ' FROZEN_EXIT_ACTIONS must list non-empty action names',
                'AGENTS[' . TopologyReadingActionsAgent::AGENT_TYPE . '] class ' . TopologyReadingActionsAgent::class
                    . ' FROZEN_EXIT_ACTIONS names ' . TopologyReadingActionsAgent::FOREIGN_ACTION
                    . ', which it does not own through AGENT_ACTIONS',
            ],
        );
    }

    public function testAnAdminPageMayDeclareItsOwnActionsReading(): void
    {
        TopologyReadingActionsHilos::validateTopology();

        $this->addToAssertionCount(1);
    }

    public function testPageActionDtoThatDoesNotDeclareItsSecretFieldsIsRefused(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyUndeclaredSecretsPageHilos::validateTopology();
            },
            [
                'Action DTO route ' . TopologyUndeclaredSecretsPage::UNDECLARED_ACTION
                    . ' class ' . TopologyUndeclaredSecretsActionDTO::class
                    . ' must declare SECRET_FIELDS: the payload keys analytics writes masked, [] when there are none',
            ],
        );
    }

    public function testAgentActionDtoThatDoesNotDeclareItsSecretFieldsIsRefused(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyUndeclaredSecretsAgentHilos::validateTopology();
            },
            [
                'AGENTS[' . TopologyUndeclaredSecretsAgent::AGENT_TYPE . '] class ' . TopologyUndeclaredSecretsAgent::class
                    . ' AGENT_ACTIONS[' . TopologyUndeclaredSecretsAgent::UNDECLARED_ACTION . '] class '
                    . TopologyUndeclaredSecretsActionDTO::class
                    . ' must declare SECRET_FIELDS: the payload keys analytics writes masked, [] when there are none',
            ],
        );
    }

    public function testSecretFieldsThatAreNotAListOfPayloadKeysAreRefused(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyMalformedSecretsPageHilos::validateTopology();
            },
            [
                'Action DTO route ' . TopologyMalformedSecretsPage::MALFORMED_ACTION
                    . ' class ' . TopologyMalformedSecretsActionDTO::class . ' must declare SECRET_FIELDS',
                'Action DTO route ' . TopologyMalformedSecretsPage::EMPTY_KEY_ACTION
                    . ' class ' . TopologyEmptyKeySecretsActionDTO::class . ' must declare SECRET_FIELDS',
            ],
        );
    }

    /**
     * Asserts topology validation fails with every expected message fragment.
     *
     * @param callable(): void $callback Validation call expected to fail
     * @param list<string> $expectedFragments Message fragments that must be present
     */
    public function testTwoFullOwnersOfOneDbCollectionAreRefused(): void
    {
        $this->assertTopologyErrors(
            static fn (): mixed => TopologyUnrecordedSharedDbOwnersHilos::validateTopology(),
            [
                'DB collection \'shared_users\'',
                'TopologyFullDbOwnerAgent whole [add, update, remove]',
                'TopologySecondFullDbOwnerAgent whole [add, update, remove]',
                'hand the write to its owner / retire the prescribed transition',
            ],
        );
    }

    public function testAFullOwnerAndARowOwnerOfOneRtCollectionAreRefused(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyUnrecordedSharedRtOwnersHilos::validateTopology();
            },
            [
                TopologyFullRtOwnerAgent::class . " owns rt collection 'worker_statuses' in full while "
                    . TopologyRtRowOwnerAgent::class . ' owns rows of it',
                'narrow the operations of one claim, or list the pair in SHARED_RT_OWNERS with the leaf that parts them',
            ],
        );
    }

    public function testTwoRowOwnersOfOneRtCollectionPass(): void
    {
        TopologyRtRowOwnersHilos::validateTopology();

        $this->addToAssertionCount(1);
    }

    public function testACoOwnerShortOfAnOperationIsRefused(): void
    {
        $this->assertTopologyErrors(
            static fn (): mixed => TopologyNarrowDbCoOwnerHilos::validateTopology(),
            [
                'DB collection \'shared_users\'',
                'TopologyNarrowDbCoOwnerAgent whole [add, update]',
            ],
        );
    }

    public function testARecordedPairOfFullOwnersIsRefused(): void
    {
        $this->assertTopologyErrors(
            static fn (): mixed => TopologyRecordedSharedDbOwnersHilos::validateTopology(),
            [
                'owners/debt is RT-only',
            ],
        );
    }

    public function testARecordWhosePairNoLongerCollidesIsRefused(): void
    {
        $this->assertTopologyErrors(
            static fn (): mixed => TopologyStaleSharedOwnersHilos::validateTopology(),
            [
                'owners/debt is RT-only',
            ],
        );
    }

    public function testARecordNamingAnOwnerThatCollidesWithNobodyIsRefused(): void
    {
        $this->assertTopologyErrors(
            static fn (): mixed => TopologyUninvolvedOwnerRecordHilos::validateTopology(),
            [
                'owners/debt is RT-only',
            ],
        );
    }

    public function testARecordNamingOneOwnerIsRefused(): void
    {
        $this->assertTopologyErrors(
            static fn (): mixed => TopologyLoneOwnerRecordHilos::validateTopology(),
            [
                'owners/debt is RT-only',
            ],
        );
    }

    public function testARecordNamingAnUnregisteredClassIsRefused(): void
    {
        $this->assertTopologyErrors(
            static fn (): mixed => TopologyUnregisteredOwnerRecordHilos::validateTopology(),
            [
                'owners/debt is RT-only',
            ],
        );
    }

    public function testARecordWithoutADebtIsRefused(): void
    {
        $this->assertTopologyErrors(
            static fn (): mixed => TopologyDebtlessRecordHilos::validateTopology(),
            [
                'owners/debt is RT-only',
            ],
        );
    }

    public function testTwoClassesHoldingSetsOfOneDbCollectionInFullAreRefused(): void
    {
        $this->assertTopologyErrors(
            static fn (): mixed => TopologyUnrecordedSharedSetOwnersHilos::validateTopology(),
            [
                'DB collection \'shared_users\'',
                'TopologyFullSetOwnerAgent set [add, update, remove]',
                'TopologySecondFullSetOwnerAgent set [add, update, remove]',
            ],
        );
    }

    public function testAFullOwnerAndAFullSetOwnerOfOneDbCollectionAreRefused(): void
    {
        $this->assertTopologyErrors(
            static fn (): mixed => TopologyWholeAndSetOwnersHilos::validateTopology(),
            [
                'TopologyFullDbOwnerAgent whole [add, update, remove]',
                'TopologyFullSetOwnerAgent set [add, update, remove]',
            ],
        );
    }

    public function testASetOwnerShortOfAnOperationBesideAFullOwnerIsRefused(): void
    {
        $this->assertTopologyErrors(
            static fn (): mixed => TopologyBorrowedSetBesideFullOwnerHilos::validateTopology(),
            [
                'TopologyBorrowedSetOwnerAgent set [update, remove]',
            ],
        );
    }

    public function testASetOwnerAndARowOwnerOfOneDbCollectionAreRefused(): void
    {
        $this->assertTopologyErrors(
            static fn (): mixed => TopologySetAndRowOwnersHilos::validateTopology(),
            [
                'TopologyFullSetOwnerAgent set [add, update, remove]',
                'TopologyDbRowOwnerAgent rows [add, update, remove]',
            ],
        );
    }

    public function testARecordedPairOfFullSetOwnersIsRefused(): void
    {
        $this->assertTopologyErrors(
            static fn (): mixed => TopologyRecordedSharedSetOwnersHilos::validateTopology(),
            [
                'owners/debt is RT-only',
            ],
        );
    }

    public function testARecordWhoseSetOwnersNoLongerCollideIsRefused(): void
    {
        $this->assertTopologyErrors(
            static fn (): mixed => TopologyStaleSharedSetOwnersHilos::validateTopology(),
            [
                'owners/debt is RT-only',
            ],
        );
    }

    public function testAnAgentReadingItsOwnClaimIsRefused(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyReadingItsOwnClaimHilos::validateTopology();
            },
            [
                TopologyReadingItsOwnClaimAgent::class
                    . " names db collection 'shared_users' in both READS_DB and OWNS_DB;"
                    . ' a claim is the reader interest already',
            ],
        );
    }

    public function testAComputedDbReadOfTheAgentsOwnClaimIsRefused(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyComputedReadingItsOwnClaimHilos::validateTopology();
            },
            [
                TopologyComputedReadingItsOwnClaimAgent::class
                    . " names db collection 'shared_users' in both READS_DB and OWNS_DB;"
                    . ' a claim is the reader interest already',
            ],
        );
    }

    public function testAnAgentReadingTheRowsItOwnsIsRefused(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyReadingItsOwnRowsHilos::validateTopology();
            },
            [
                TopologyReadingItsOwnRowsAgent::class
                    . " names rt collection 'worker_statuses' in both READS_RT and OWNS_RT_ROWS;"
                    . ' a claim is the reader interest already',
            ],
        );
    }

    public function testAnAgentReadingTheSetItOwnsIsRefused(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyReadingItsOwnSetHilos::validateTopology();
            },
            [
                TopologyReadingItsOwnSetAgent::class
                    . " names db collection 'set_cut_rows' in both READS_DB and OWNS_DB_SET;"
                    . ' a claim is the reader interest already',
            ],
        );
    }

    public function testAComputedDbReadOfTheAgentsOwnSetIsRefused(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyComputedReadingItsOwnSetHilos::validateTopology();
            },
            [
                TopologyComputedReadingItsOwnSetAgent::class
                    . " names db collection 'set_cut_rows' in both READS_DB and OWNS_DB_SET;"
                    . ' a claim is the reader interest already',
            ],
        );
    }

    public function testASetClaimOnATableCutByNoColumnIsRefused(): void
    {
        $db = new TopologySetClaimDbContext();
        $db->configure();
        HilosFacade::$db = $db;

        $this->assertTopologyErrors(
            static function (): void {
                TopologySetStandaloneClaimHilos::validateTopologyReferences();
            },
            [
                TopologySetStandaloneClaimAgent::class . " claims db collection 'standalone_rows' by a set,"
                    . ' but its Entity ' . TopologySetStandaloneEntity::class
                    . ' declares _setVia Entity::SET_STANDALONE: a table cut by no column has no set to claim',
            ],
        );
    }

    public function testASetClaimOnATableCutByAColumnIsAccepted(): void
    {
        $db = new TopologySetClaimDbContext();
        $db->configure();
        HilosFacade::$db = $db;

        TopologySetCutClaimHilos::validateTopologyReferences();

        $this->addToAssertionCount(1);
    }

    public function testASetClaimOnARuntimeCollectionCutByNoFieldIsRefused(): void
    {
        $rt = new TopologySetClaimRtContext();
        $rt->configure();
        HilosFacade::$rt = $rt;

        $this->assertTopologyErrors(
            static function (): void {
                TopologyRtUncutClaimHilos::validateTopologyReferences();
            },
            [
                TopologyRtUncutClaimAgent::class . " claims rt collection 'rt_uncut_states' by a set,"
                    . ' but its row class ' . TopologyRtUncutState::class
                    . ' names no SET_VIA field: a runtime collection cut by no field has no set to claim',
            ],
        );
    }

    public function testASetClaimOnARuntimeCollectionCutByAFieldIsAccepted(): void
    {
        $rt = new TopologySetClaimRtContext();
        $rt->configure();
        HilosFacade::$rt = $rt;

        TopologyRtSetCutClaimHilos::validateTopologyReferences();

        $this->addToAssertionCount(1);
    }

    public function testAnAgentReadingTheRuntimeSetItOwnsIsRefused(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyReadingItsOwnRtSetHilos::validateTopology();
            },
            [
                TopologyReadingItsOwnRtSetAgent::class
                    . " names rt collection 'rt_set_cut_states' in both READS_RT and OWNS_RT_SET;"
                    . ' a claim is the reader interest already',
            ],
        );
    }

    public function testTwoClassesHoldingSetsOfOneRtCollectionInFullAreRefused(): void
    {
        $this->assertTopologyErrors(
            static function (): void {
                TopologyUnrecordedSharedRtSetOwnersHilos::validateTopology();
            },
            [
                TopologyFullRtSetOwnerAgent::class . ' and ' . TopologySecondFullRtSetOwnerAgent::class
                    . " both own sets of rt collection 'shared_rt_states' in full: one field cuts the collection,"
                    . ' so they meet on every instance both answer for',
                'narrow the operations of one claim, or list the pair in SHARED_RT_OWNERS with the leaf that parts them',
            ],
        );
    }

    public function testASetClaimClimbingThroughATableTheAgentCannotReachIsRefused(): void
    {
        $db = new TopologySetTreeDbContext();
        $db->configure();
        HilosFacade::$db = $db;

        $this->assertTopologyErrors(
            static function (): void {
                TopologySetTreeRefusedHilos::validateTopologyReferences();
            },
            [
                TopologySetTreeBlindAgent::class . " claims db collection 'set_tree_children' by a set, and the set tree of "
                    . TopologySetTreeChildEntity::class
                    . " climbs through db collection 'set_tree_parents', which it neither reads nor claims",
                TopologySetTreeStrayAgent::class . " claims db collection 'set_tree_strays' by a set, and the set tree of "
                    . TopologySetTreeStrayEntity::class
                    . " climbs through table 'topology_set_tree_elsewhere', which is not mounted: no row of it can be"
                    . ' walked to the top',
            ],
        );
    }

    public function testASetClaimClimbingThroughATableTheAgentReadsOrHoldsIsAccepted(): void
    {
        $db = new TopologySetTreeDbContext();
        $db->configure();
        HilosFacade::$db = $db;

        TopologySetTreeReadingHilos::validateTopologyReferences();
        TopologySetTreeHoldingHilos::validateTopologyReferences();

        $this->addToAssertionCount(2);
    }

    public function testASetClaimClimbingThroughAComputedDbReadIsAccepted(): void
    {
        $db = new TopologySetTreeDbContext();
        $db->configure();
        HilosFacade::$db = $db;

        TopologySetTreeComputedReadingHilos::validateTopologyReferences();

        $this->addToAssertionCount(1);
    }

    /**
     * Mounts the database fixture the reference moment judges, and the runtime the browser fixtures name.
     *
     * @param HilosDbContext $db Database context mounting the fixture collections
     */
    private function mountReferenceLayers(HilosDbContext $db): void
    {
        $db->configure();
        HilosFacade::$db = $db;
        $runtime = new TopologyMountedRtContext();
        $runtime->configure();
        HilosFacade::$rt = $runtime;
    }

    /**
     * @return iterable<string, array{string, string}> Independent expanded signatures of every changing pair
     */
    public static function changingDbPairs(): iterable
    {
        $declarations = [
            TopologyDbUpdateAgent::class => 'whole [update]',
            TopologyDbRemoveAgent::class => 'whole [remove]',
            TopologyDbAddRemoveAgent::class => 'whole [add, remove]',
            TopologyDbRowsUpdateAgent::class => 'rows [update]',
            TopologyDbRowsRemoveAgent::class => 'rows [remove]',
            TopologyDbRowsAddRemoveAgent::class => 'rows [add, remove]',
            TopologyDbSetUpdateAgent::class => 'set [update]',
            TopologyDbSetRemoveAgent::class => 'set [remove]',
            TopologyDbSetAddRemoveAgent::class => 'set [add, remove]',
            TopologyDbInheritedAgent::class => 'whole [add, update, remove]',
            TopologyDbInheritedPartialAgent::class => 'whole [add, remove]',
        ];
        $classes = array_keys($declarations);
        foreach ($classes as $index => $left) {
            foreach (array_slice($classes, $index + 1) as $right) {
                yield $left . '/' . $right => [
                    $left . ' ' . $declarations[$left], $right . ' ' . $declarations[$right],
                ];
            }
        }
    }

    /**
     * @param string $left Independent class, width and operations of the first writer
     * @param string $right Independent class, width and operations of the second writer
     */
    #[DataProvider('changingDbPairs')]
    public function testEveryChangingDbPairIsRefused(string $left, string $right): void
    {
        try {
            TopologyPublicDbWritersHilos::validateTopology();
        } catch (InvalidTopologyException $exception) {
            $message = $exception->getMessage();
            self::assertStringContainsString("DB collection 'writer_test': " . $left . ' conflicts with ' . $right, $message);
            self::assertStringContainsString('exact closed DB writer state', $message);
            self::assertStringContainsString('hand the write to its owner / retire the prescribed transition', $message);
            self::assertStringNotContainsString('narrow the operations', $message);
            self::assertStringNotContainsString('with the leaf that parts them', $message);
            return;
        }
        self::fail('Every changing pair must be refused without a catalog state');
    }

    public function testAddOnlyAndEmptyDbClaimsDoNotCreateChangingPairs(): void
    {
        self::assertSame([], $this->declaredOwnershipErrors([
            TopologyDbUpdateAgent::class, TopologyDbAddAgent::class, TopologyDbEmptyAgent::class,
        ]));
        TopologyPublicCreatorAndWriterHilos::validateTopology();
        $this->addToAssertionCount(1);
    }

    public function testDuplicateRegistrationsOfOneDbWorkerDoNotCreateAPair(): void
    {
        self::assertSame([], $this->declaredOwnershipErrors([TopologyDbUpdateAgent::class, TopologyDbUpdateAgent::class]));
    }

    public function testExactRegisteredLegacyDbDebtPasses(): void
    {
        self::assertSame([], $this->declaredOwnershipErrors([], TopologyLegacyDbHilos::class));
    }

    /** @return iterable<string, array{class-string<HilosFacade>, string}> Malformed, unknown and stale active receipts */
    public static function invalidDbDebts(): iterable
    {
        yield 'unknown collection' => [TopologyUnknownDbDebtHilos::class, 'unknown DB writer collection'];
        yield 'unknown leaf' => [TopologyUnknownDbLeafHilos::class, 'exact closed DB writer state'];
        yield 'empty' => [TopologyEmptyDbDebtHilos::class, 'nonempty dense list'];
        yield 'sparse' => [TopologySparseDbDebtHilos::class, 'nonempty dense list'];
        yield 'malformed' => [TopologyMalformedDbDebtHilos::class, 'nonempty dense list'];
        yield 'duplicate' => [TopologyDuplicateDbDebtHilos::class, 'unique sorted implementing keys'];
        yield 'noncanonical' => [TopologyUnsortedDbDebtHilos::class, 'unique sorted implementing keys'];
        yield 'stale' => [TopologyStaleActiveDbHilos::class, 'is stale'];
        yield 'extra class' => [TopologyExtraDbWriterHilos::class, 'exact closed DB writer state'];
        yield 'wrong operations' => [TopologyWrongDbOperationsHilos::class, 'expected declarations'];
        yield 'wrong width' => [TopologyWrongDbWidthHilos::class, 'expected declarations'];
        yield 'missing operation' => [TopologyMissingDbOperationHilos::class, 'expected declarations'];
        yield 'string receipt' => [TopologyStringDbDebtHilos::class, 'nonempty dense list'];
        yield 'null receipt' => [TopologyNullDbDebtHilos::class, 'nonempty dense list'];
        yield 'non-string leaf' => [TopologyNumericDbLeafHilos::class, 'nonempty dense list'];
        yield 'nested leaf' => [TopologyNestedDbLeafHilos::class, 'nonempty dense list'];
        yield 'invalid collection key' => [TopologyInvalidDbCollectionHilos::class, 'invalid collection key'];
        yield 'extra known leaf' => [TopologyExtraKnownDbLeafHilos::class, 'exact closed DB writer state'];
        yield 'availability is not a vertex' => [TopologyAvailabilityDbLeafHilos::class, 'exact closed DB writer state'];
        yield 'policy is not a vertex' => [TopologyPolicyDbLeafHilos::class, 'exact closed DB writer state'];
        yield 'recovery is not a vertex' => [TopologyRecoveryDbLeafHilos::class, 'exact closed DB writer state'];
    }

    /**
     * @param class-string<HilosFacade> $facade Fixed fixture registry
     * @param string $fragment Required refusal
     */
    #[DataProvider('invalidDbDebts')]
    public function testActiveDbDebtMustMatchBothDirections(string $facade, string $fragment): void
    {
        $this->assertTopologyErrors(static fn (): mixed => $facade::validateTopology(), [$fragment]);
    }

    public function testChannelPartitionSeparatesOnlyRegisteredDeliveryAddresses(): void
    {
        TopologyPartitionedChannelsHilos::validateTopology();
        $this->addToAssertionCount(1);
        foreach ([TopologyMissingChannelDescriptorHilos::class, TopologyDuplicateChannelDescriptorHilos::class] as $facade) {
            $this->assertTopologyErrors(static fn (): mixed => $facade::validateTopology(), ['requires one unique descriptor']);
        }
        foreach ([TopologyWrongChannelIndexHilos::class, TopologyMiskeyedChannelDescriptorHilos::class,
            TopologyDuplicateChannelRouteHilos::class] as $facade) {
            $this->assertTopologyErrors(static fn (): mixed => $facade::validateTopology(), ['no unique registered channel/shard address']);
        }
        $this->assertTopologyErrors(static fn (): mixed => TopologyInvalidChannelRegistryHilos::validateTopology(), [
            'DB partition proof requires a delivery channel registry',
        ]);
        self::assertStringContainsString('requires a registered delivery subclass', implode("\n",
            $this->declaredOwnershipErrors([TopologyForgedPartitionAgent::class])));
        $this->assertTopologyErrors(static fn (): mixed => TopologyPartitionedOtherCollectionHilos::validateTopology(), [
            "DB collection 'writer_test'", 'exact closed DB writer state',
        ]);
    }

    public function testEmailAndRawSmsTopologyHasNoDurableSmsClaim(): void
    {
        TopologyRawSmsHilos::validateTopology();
        self::assertArrayNotHasKey(HilosDbContext::notificationDeliveries, OwnershipDeclaration::dbCollectionsOf(SmsRawSendAgent::class));
    }

    public function testForgedRawSmsClaimAndPartitionCannotBorrowADeliveryRole(): void
    {
        foreach ([TopologyRawSmsGrantHilos::class, TopologyRawSmsPartitionHilos::class] as $facade) {
            $this->assertTopologyErrors(static fn (): mixed => $facade::validateTopology(), ['exact closed DB writer state']);
        }
    }

    /**
     * Once erasure has retired, an old delivery receipt names no remaining shared transition.
     *
     * @param class-string<HilosFacade> $facade Topology carrying a debt the guard transitions retired
     */
    #[DataProvider('retiredDeliveryGuardDebts')]
    public function testRetiredDeliveryGuardDebtCannotReturn(string $facade): void
    {
        try {
            $facade::validateTopology();
        } catch (InvalidTopologyException $exception) {
            self::assertStringContainsString("SHARED_DB_OWNERS['notificationDeliveries']", $exception->getMessage());
            self::assertStringContainsString('names an unknown DB writer collection', $exception->getMessage());
            self::assertStringNotContainsString('exact closed DB writer state', $exception->getMessage());
            self::assertStringNotContainsString('is stale', $exception->getMessage());
            return;
        }

        $this->fail('Expected topology validation to fail');
    }

    /** @return array<string, array{class-string<HilosFacade>}> Topology carrying the retired debt */
    public static function retiredDeliveryGuardDebts(): array
    {
        return [
            'the earlier guard key' => [TopologyResurrectedDeliveryDebtHilos::class],
            'the retired retry key' => [TopologyResurrectedRetryDebtHilos::class],
        ];
    }

    /** The partition proves only a channel's own rows: a whole holder beside it conflicts, an adding library does not. */
    public function testChannelPartitionDoesNotCoverALibraryOrSessionHolder(): void
    {
        self::assertStringNotContainsString(AbstractSessionsLibraryAgent::class, implode("\n", $this->declaredOwnershipErrors(
            [AbstractSessionsLibraryAgent::class], TopologyPartitionedChannelsHilos::class,
        )));
        self::assertStringContainsString(TopologyForeignDeliveryWriter::class, implode("\n", $this->declaredOwnershipErrors(
            [TopologyForeignDeliveryWriter::class], TopologyPartitionedChannelsHilos::class,
        )));
        self::assertStringNotContainsString(AbstractNotificationsLibraryAgent::class, implode("\n", $this->declaredOwnershipErrors(
            [AbstractNotificationsLibraryAgent::class], TopologyPartitionedChannelsHilos::class,
        )));
        self::assertStringContainsString('conflicts with', implode("\n", $this->declaredOwnershipErrors(
            [], TopologyPartlyPartitionedChannelsHilos::class,
        )));
    }

    /**
     * Aliases and indexed pools share a class declaration. This cannot prove a live shard guard,
     * two equal live indices, or split-brain exclusion; those require their own runtime evidence.
     */
    public function testAliasDeduplicationDoesNotMaskPublicRegistryErrors(): void
    {
        try {
            TopologyPublicDbAliasesHilos::validateTopology();
        } catch (InvalidTopologyException $exception) {
            self::assertStringContainsString('AGENTS[alias] key must match', $exception->getMessage());
            self::assertStringNotContainsString("DB collection 'writer_test'", $exception->getMessage());
            return;
        }
        self::fail('The alias still owes the registry its matching agent type');
    }

    public function testDbOwnershipRefusalKeepsInvalidWorkerErrors(): void
    {
        $this->assertTopologyErrors(static fn (): mixed => TopologyPublicInvalidDbWorkerHilos::validateTopology(), [
            'AGENTS[invalid][worker] class ' . TopologyNotAgent::class . ' must extend',
            "DB collection 'writer_test'",
        ]);
    }

    public function testDbRowClaimAlreadyCarriesItsReadInterest(): void
    {
        $this->assertTopologyErrors(static fn (): mixed => TopologyPublicDbRowReadHilos::validateTopology(), [
            "names db collection 'writer_test' in both READS_DB and OWNS_DB_ROWS",
            'a claim is the reader interest already',
        ]);
    }

    public function testPublicStartupAcceptsExactRenamePairsBeforeAndAfterTheMove(): void
    {
        TopologyRenameInitialHilos::validateTopology();
        TopologyRenameMovedHilos::validateTopology();
        TopologyRenameFinalHilos::validateTopology();
        $this->addToAssertionCount(3);
    }

    public function testPublicStartupAcceptsAnEmptyClaimBesideTheExactRenamePair(): void
    {
        TopologyRenameWithEmptyClaimHilos::validateTopology();
        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{class-string<HilosFacade>, string}> Rights and pending leaf must move together */
    public static function invalidRenameMoves(): iterable
    {
        yield 'changed pair with old receipt' => [TopologyRenamePairWithoutPaymentHilos::class, 'expected declarations'];
        yield 'paid leaf with old pair' => [TopologyRenamePaymentWithoutPairHilos::class, 'expected declarations'];
        yield 'paid leaf without personal Update' => [TopologyRenameMissingPersonalGrantHilos::class, 'is stale'];
        yield 'terminal state with stale receipt' => [TopologyRenameStaleFinalHilos::class, 'is stale'];
        yield 'missing receipt' => [TopologyRenameMissingDebtHilos::class, 'pending [missing]'];
        yield 'extra creator' => [TopologyRenameWithExtraCreatorHilos::class, 'expected declarations'];
        yield 'extra Update' => [TopologyRenameWithExtraUpdateHilos::class, 'expected declarations'];
        yield 'extra Remove' => [TopologyRenameWithExtraRemoveHilos::class, 'expected declarations'];
        yield 'empty claim repeats read' => [
            TopologyRenameWithEmptyClaimReadHilos::class,
            "names db collection 'userRenames' in both READS_DB and OWNS_DB",
        ];
    }

    /**
     * @param class-string<HilosFacade> $facade Public topology with a deliberately mismatched handover
     * @param string $fragment Required refusal
     */
    #[DataProvider('invalidRenameMoves')]
    public function testOnlyTheExactRenameStateAllowsItsNewPair(string $facade, string $fragment): void
    {
        $this->assertTopologyErrors(static fn (): mixed => $facade::validateTopology(), [$fragment]);
    }

    public function testPartialRtClaimsAndLegacyRtReceiptRetainTheirOriginalMeaning(): void
    {
        TopologyPartialRtWritersHilos::validateTopology();
        TopologyRecordedSharedRtHilos::validateTopology();
        $this->addToAssertionCount(2);
    }

    /**
     * Exercises the declaration judge without constructing agents or mounting DB/RT singletons.
     * The public startup path is also covered by the six real project topology tests.
     *
     * @param list<class-string<AbstractAgent>> $classes Additional registered worker classes, including alias duplicates
     * @param class-string<HilosFacade> $facade Fixed debt, catalog and channel registry declarations
     * @return list<string> Accumulated startup ownership refusals
     */
    private function declaredOwnershipErrors(array $classes, string $facade = HilosFacade::class): array
    {
        $agents = $facade::AGENTS;
        foreach ($classes as $class) {
            $agents[] = [AgentRegistryKey::WORKER => $class];
        }

        return (function () use ($agents, $facade): array {
            $errors = [];
            $this->validateDeclaredOwnership($agents, $facade, $errors);

            return $errors;
        })->call(new TopologyValidator());
    }

    /**
     * @param class-string<HilosFacade> $hilosClass Facade carrying the catalog fixture
     * @param list<string> $expectedErrors Complete catalog errors in declaration order
     */
    private function assertPageCatalogErrors(string $hilosClass, array $expectedErrors): void
    {
        try {
            $hilosClass::validateTopology();
        } catch (InvalidTopologyException $exception) {
            $this->assertSame(
                InvalidTopologyException::forErrors($hilosClass, $expectedErrors)->getMessage(),
                $exception->getMessage(),
            );
            return;
        }

        $this->fail('Expected page catalog validation to fail');
    }

    private function assertTopologyErrors(callable $callback, array $expectedFragments): void
    {
        try {
            $callback();
        } catch (InvalidTopologyException $exception) {
            foreach ($expectedFragments as $fragment) {
                $this->assertStringContainsString($fragment, $exception->getMessage());
            }
            return;
        }

        $this->fail('Expected topology validation to fail');
    }
}

final class TopologyTestDbContext extends HilosDbContext
{
    /**
     * No-op DB configuration for topology tests.
     */
    public function configure(): void
    {
    }
}

final class TopologyPageSignalDtoPage extends AbstractPage
{
    public const string PAGE = 'page_signal_dto_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const string VALID_PAGE_SIGNAL = 'valid_page_signal_with_dto';

    public const array SIGNALS = [
        SignalTypeConstants::AGENT_SIGNAL => [
            self::VALID_PAGE_SIGNAL => TopologyTestPageSignalData::class,
        ],
    ];
}

final class TopologyInvalidPageSignalDtoPage extends AbstractPage
{
    public const string PAGE = 'invalid_page_signal_dto_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array SIGNALS = [
        SignalTypeConstants::AGENT_SIGNAL => [
            'invalid_page_signal_dto' => TopologyTestActionPayloadDTO::class,
        ],
    ];
}

final class TopologyValidPage extends AbstractPage
{
    public const string PAGE = 'valid_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const string VALID_ACTION = 'valid_action';

    public const string VALID_PAGE_SIGNAL = 'valid_page_signal';

    public const array ACTIONS = [
        self::VALID_ACTION => TopologyTestActionPayloadDTO::class,
    ];

    public const array SIGNALS = [
        SignalTypeConstants::FRAME_BINARY => [],
        SignalTypeConstants::AGENT_SIGNAL => [
            self::VALID_PAGE_SIGNAL,
        ],
    ];

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => 'valid_signal',
    ];
}

abstract class TopologyTestAgent extends AbstractAgent
{
    /**
     * No-op stop hook for topology test agents.
     */
    public function onStop(): void
    {
    }
}

final class TopologyValidAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'valid_agent';

    public const string VALID_AGENT_SIGNAL = 'valid_agent_signal';

    public const string VALID_COMMAND = 'valid_command';

    public const string VALID_DTO_COMMAND = 'valid_dto_command';

    public const array AGENT_SIGNALS = [
        self::VALID_AGENT_SIGNAL,
    ];

    public const array AGENT_COMMANDS = [
        self::VALID_COMMAND,
        self::VALID_DTO_COMMAND => CommandRequestDTO::class,
    ];
}

final class TopologyMissingSubscriptionOwnerPage extends AbstractPage
{
    public const string PAGE = 'missing_owner_page';
}

final class TopologyMismatchedPage extends AbstractPage
{
    public const string PAGE = 'actual_page';
}

final class TopologyInvalidActionPage extends AbstractPage
{
    public const string PAGE = 'invalid_action_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array ACTIONS = [
        '' => TopologyTestActionPayloadDTO::class,
        'invalid_dto_action' => 42,
    ];
}

final class TopologyFirstActionPage extends AbstractPage
{
    public const string PAGE = 'first_action_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array ACTIONS = [
        'shared_action' => TopologyTestActionPayloadDTO::class,
    ];
}

final class TopologySecondActionPage extends AbstractPage
{
    public const string PAGE = 'second_action_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array ACTIONS = [
        'shared_action' => TopologyTestActionPayloadDTO::class,
    ];
}

final class TopologyInvalidPageSignalPage extends AbstractPage
{
    public const string PAGE = 'invalid_signal_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array SIGNALS = [
        SignalTypeConstants::AGENT_SIGNAL => [
            '',
            42,
        ],
    ];
}

final class TopologyFirstSignalPage extends AbstractPage
{
    public const string PAGE = 'first_signal_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array SIGNALS = [
        SignalTypeConstants::AGENT_SIGNAL => [
            'shared_signal',
        ],
    ];
}

final class TopologySecondSignalPage extends AbstractPage
{
    public const string PAGE = 'second_signal_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array SIGNALS = [
        SignalTypeConstants::AGENT_SIGNAL => [
            'shared_signal',
        ],
    ];
}

final class TopologyLegacyTablesPage extends AbstractPage
{
    public const string PAGE = 'legacy_tables_page';

    public const array BROWSER = [
        BrowserConfigKey::TABLES => [],
    ];
}

final class TopologyNotPage
{
}

final class TopologyMismatchedAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'actual_agent';
}

final class TopologyNotAgent
{
}

final class TopologyInvalidAgentSignalAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'invalid_agent_signal_agent';

    public const array AGENT_SIGNALS = [
        '',
        42,
    ];
}

final class TopologyFirstAgentSignalAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'first_agent_signal_agent';

    public const array AGENT_SIGNALS = [
        'shared_agent_signal',
    ];
}

final class TopologySecondAgentSignalAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'second_agent_signal_agent';

    public const array AGENT_SIGNALS = [
        'shared_agent_signal',
    ];
}

final class TopologyConflictingAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'conflicting_agent';

    public const array AGENT_SIGNALS = [
        TopologyValidPage::VALID_PAGE_SIGNAL,
    ];
}

final class TopologyInvalidAgentCommandAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'invalid_agent_command_agent';

    public const array AGENT_COMMANDS = [
        '',
        42,
    ];
}

final class TopologyFirstAgentCommandAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'first_agent_command_agent';

    public const array AGENT_COMMANDS = [
        'shared_agent_command',
    ];
}

final class TopologySecondAgentCommandAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'second_agent_command_agent';

    public const array AGENT_COMMANDS = [
        'shared_agent_command',
    ];
}

final class TopologyBadCommandDtoAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'bad_command_dto_agent';

    public const array AGENT_COMMANDS = [
        'bad_dto_command' => TopologyNotAgent::class,
    ];
}

final class TopologyUnknownCommandConfigKeyAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'unknown_command_config_key_agent';

    public const array AGENT_COMMANDS = [
        'configured_command' => ['testOnly' => true],
    ];
}

final class TopologyValidCommandAddressAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'valid_command_address_agent';

    public const array AGENT_COMMANDS = [
        'addressed_command' => [
            AgentCommandConfigKey::ADDRESS => ['settingKey', 'contextId'],
        ],
    ];
}

final class TopologyEmptyCommandAddressAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'empty_command_address_agent';

    public const array AGENT_COMMANDS = [
        'empty_address_command' => [
            AgentCommandConfigKey::ADDRESS => [],
        ],
    ];
}

final class TopologyNonStringCommandAddressAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'non_string_command_address_agent';

    public const array AGENT_COMMANDS = [
        'non_string_address_command' => [
            AgentCommandConfigKey::ADDRESS => [42],
        ],
    ];
}

final class TopologyEmptyStringCommandAddressAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'empty_string_command_address_agent';

    public const array AGENT_COMMANDS = [
        'empty_string_address_command' => [
            AgentCommandConfigKey::ADDRESS => [''],
        ],
    ];
}

final class TopologyDuplicateCommandAddressAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'duplicate_command_address_agent';

    public const array AGENT_COMMANDS = [
        'duplicate_address_command' => [
            AgentCommandConfigKey::ADDRESS => ['fieldName', 'fieldName'],
        ],
    ];
}

final class TopologyAssocCommandAddressAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'assoc_command_address_agent';

    public const array AGENT_COMMANDS = [
        'assoc_address_command' => [
            AgentCommandConfigKey::ADDRESS => ['key' => 'fieldName'],
        ],
    ];
}

final class TopologyValidCommandAddressAgentDaemon extends TopologyTestAgentDaemon
{
    public const string AGENT_TYPE = 'valid_command_address_agent';
}

final class TopologyEmptyCommandAddressAgentDaemon extends TopologyTestAgentDaemon
{
    public const string AGENT_TYPE = 'empty_command_address_agent';
}

final class TopologyNonStringCommandAddressAgentDaemon extends TopologyTestAgentDaemon
{
    public const string AGENT_TYPE = 'non_string_command_address_agent';
}

final class TopologyEmptyStringCommandAddressAgentDaemon extends TopologyTestAgentDaemon
{
    public const string AGENT_TYPE = 'empty_string_command_address_agent';
}

final class TopologyDuplicateCommandAddressAgentDaemon extends TopologyTestAgentDaemon
{
    public const string AGENT_TYPE = 'duplicate_command_address_agent';
}

final class TopologyAssocCommandAddressAgentDaemon extends TopologyTestAgentDaemon
{
    public const string AGENT_TYPE = 'assoc_command_address_agent';
}

final class TopologyInvalidAgentHttpRouteAgent extends TopologyTestAgent

{
    public const string AGENT_TYPE = 'invalid_agent_http_route_agent';

    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['list' => '/_test/list'],
        HttpConstants::METHOD_POST => ['/_test/file'],
        HttpConstants::METHOD_PUT => ['/_test/replacement' => []],
        HttpConstants::METHOD_DELETE => ['/_test/removal'],
        'FETCH' => '/_test/read',
    ];
}

final class TopologyInvalidAgentHttpPathAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'invalid_agent_http_path_agent';

    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['_test/file', '/_test/file?id=1', '/_test/file/{id}', '/_test/(file)#'],
        HttpConstants::METHOD_POST => [
            '/_test/file/{id}' => [],
            "/_test/file\n" => [],
            '/_test/scalar' => 'X-Label',
            '/_test/map' => ['alias' => 'X-Label'],
            '/_test/field' => ['X Label'],
            '/_test/wildcard' => ['X-*'],
            '/_test/cookie' => ['cOoKiE'],
            '/_test/session' => ['hilos-session-token'],
            '/_test/repeated' => ['X-Label', 'x-label'],
        ],
    ];
}

final class TopologyFirstAgentHttpRouteAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'first_agent_http_route_agent';

    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/file'],
        HttpConstants::METHOD_POST => ['/_test/file' => []],
    ];
}

final class TopologySecondAgentHttpRouteAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'second_agent_http_route_agent';

    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/file'],
        HttpConstants::METHOD_POST => ['/_test/file' => []],
    ];
}

final class TopologyMcpHttpRouteAgentDaemon extends TopologyTestAgentDaemon
{
}

final class TopologyValidMcpHttpRouteAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'valid_mcp_http_route_agent';

    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/mcp-stream', '/_test/ordinary-get'],
        HttpConstants::METHOD_POST => [
            '/_test/mcp' => ['MCP-Protocol-Version'],
            '/_test/ordinary-post' => [],
        ],
    ];

    public const array MCP_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/mcp-stream'],
        HttpConstants::METHOD_POST => ['/_test/mcp'],
    ];
}

final class TopologyInvalidMcpMethodAndListAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'invalid_mcp_method_and_list_agent';

    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/mcp-get'],
        HttpConstants::METHOD_POST => ['/_test/mcp-post' => []],
    ];

    public const array MCP_HTTP_ROUTES = [
        0 => ['/_test/mcp-get'],
        '' => ['/_test/mcp-get'],
        HttpConstants::METHOD_GET => '/_test/mcp-get',
        HttpConstants::METHOD_POST => ['/_test/mcp-post' => []],
    ];
}

final class TopologyInvalidMcpPathAndDuplicateAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'invalid_mcp_path_and_duplicate_agent';

    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/mcp-get-dup'],
        HttpConstants::METHOD_POST => ['/_test/mcp-post-dup' => []],
    ];

    public const array MCP_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['', 123, '/_test/mcp-get-dup', '/_test/mcp-get-dup'],
        HttpConstants::METHOD_POST => ['/_test/mcp-post-dup', '/_test/mcp-post-dup'],
    ];
}

final class TopologyMcpRouteOwnerAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'mcp_route_owner_agent';

    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/owner-get'],
        HttpConstants::METHOD_POST => ['/_test/owner-post' => []],
    ];
}

final class TopologyMcpRouteBorrowerAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'mcp_route_borrower_agent';

    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/own-get-only'],
        HttpConstants::METHOD_POST => ['/_test/own-post-only' => []],
    ];

    public const array MCP_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/missing-get', '/_test/owner-get', '/_test/own-post-only'],
        HttpConstants::METHOD_POST => ['/_test/missing-post', '/_test/owner-post', '/_test/own-get-only'],
    ];
}

final class TopologyValidTable extends TableDefinition
{
    /**
     * Returns an empty table snapshot for tests.
     *
     * @param TableQueryDTO $query Query parameters
     * @return TableSnapshotDTO Empty table snapshot
     */
    protected function query(TableQueryDTO $query): TableSnapshotDTO
    {
        return new TableSnapshotDTO();
    }
}

final class TopologyNotTable
{
}

final class TopologyValidBrowserTable
{
    public const string TABLE = 'valid_browser_table';

    public const array BROWSER = [];
}

final class TopologyBadBrowserTable
{
    public const string TABLE = 'actual_browser_table';

    public const array BROWSER = [];
}

final class TopologyPageSignalDtoHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyPageSignalDtoPage::PAGE => TopologyPageSignalDtoPage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyInvalidPageSignalDtoHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyInvalidPageSignalDtoPage::PAGE => TopologyInvalidPageSignalDtoPage::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyValidHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyValidPage::PAGE => TopologyValidPage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    public const array TABLES = [
        'valid_table' => TopologyValidTable::class,
    ];

    public const array BROWSER_TABLES = [
        TopologyValidBrowserTable::TABLE => TopologyValidBrowserTable::class,
    ];

    public const array PAGE_TABLES = [
        TopologyValidPage::PAGE => [
            'valid_table' => [],
            TopologyValidBrowserTable::TABLE => [],
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyRequiredList
{
    public const string LIST = 'required_list';

    public const array BINDING = [];

    public const array BROWSER = [];
}

final class TopologyRequiredListPage extends AbstractPage
{
    public const string PAGE = 'required_list_page';

    public const string SUBSCRIPTION_AGENT_TYPE = TopologyValidAgent::AGENT_TYPE;

    public const array REQUIRED_LISTS = [TopologyRequiredList::class];
}

abstract class TopologyRequiredListHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyRequiredListPage::PAGE => TopologyRequiredListPage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyRequiredListMissingHilos extends TopologyRequiredListHilos
{
}

class TopologyRequiredListUnboundHilos extends TopologyRequiredListHilos
{
    public const array BROWSER_LISTS = [
        TopologyRequiredList::LIST => TopologyRequiredList::class,
    ];
}

final class TopologyRequiredListBoundHilos extends TopologyRequiredListUnboundHilos
{
    public const array PAGE_LISTS = [
        TopologyRequiredListPage::PAGE => [
            TopologyRequiredList::LIST => TopologyRequiredList::BINDING,
        ],
    ];
}

final class TopologyProtectedModeOpenAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'protected_mode_open_agent';

    public const array AGENT_COMMANDS = [CliCommands::PROTECTED_MODE_OPEN];
}

final class TopologyProtectedModeOpenAgentDaemon extends TopologyTestAgentDaemon
{
    public const string AGENT_TYPE = TopologyProtectedModeOpenAgent::AGENT_TYPE;
}

final class TopologyProtectedModeTestOpenAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'protected_mode_test_open_agent';

    public const array AGENT_COMMANDS = [CliCommands::PROTECTED_MODE_TEST_OPEN];
}

final class TopologyProtectedModeTestOpenAgentDaemon extends TopologyTestAgentDaemon
{
    public const string AGENT_TYPE = TopologyProtectedModeTestOpenAgent::AGENT_TYPE;
}

final class TopologyBackupFreezeOpenAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'backup_freeze_open_agent';

    public const array AGENT_COMMANDS = [CliCommands::BACKUP_TEST_FREEZE_OPEN];
}

final class TopologyBackupFreezeOpenAgentDaemon extends TopologyTestAgentDaemon
{
    public const string AGENT_TYPE = TopologyBackupFreezeOpenAgent::AGENT_TYPE;
}

final class TopologyMaintenanceDisableAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'maintenance_disable_agent';

    public const array AGENT_COMMANDS = [CliCommands::MAINTENANCE_DISABLE];
}

final class TopologyMaintenanceDisableAgentDaemon extends TopologyTestAgentDaemon
{
    public const string AGENT_TYPE = TopologyMaintenanceDisableAgent::AGENT_TYPE;
}

abstract class TopologyProtectedModeInitiatorHilos extends HilosFacade
{
    /**
     * Creates a no-op DB context for topology validation.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyProtectedModeNodeInitiatorHilos extends TopologyProtectedModeInitiatorHilos
{
    public const array AGENTS = [
        TopologyProtectedModeOpenAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyProtectedModeOpenAgent::class,
            AgentRegistryKey::DAEMON => TopologyProtectedModeOpenAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
        ],
    ];
}

final class TopologyProtectedModeIndexedInitiatorHilos extends TopologyProtectedModeInitiatorHilos
{
    public const array AGENTS = [
        TopologyProtectedModeTestOpenAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyProtectedModeTestOpenAgent::class,
            AgentRegistryKey::DAEMON => TopologyProtectedModeTestOpenAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];
}

final class TopologyProtectedModeClusterInitiatorHilos extends TopologyProtectedModeInitiatorHilos
{
    public const array AGENTS = [
        TopologyProtectedModeOpenAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyProtectedModeOpenAgent::class,
            AgentRegistryKey::DAEMON => TopologyProtectedModeOpenAgentDaemon::class,
        ],
    ];
}

final class TopologyBackupFreezeNodeInitiatorHilos extends TopologyProtectedModeInitiatorHilos
{
    public const array AGENTS = [
        TopologyBackupFreezeOpenAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyBackupFreezeOpenAgent::class,
            AgentRegistryKey::DAEMON => TopologyBackupFreezeOpenAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
        ],
    ];
}

final class TopologyBackupFreezeIndexedInitiatorHilos extends TopologyProtectedModeInitiatorHilos
{
    public const array AGENTS = [
        TopologyBackupFreezeOpenAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyBackupFreezeOpenAgent::class,
            AgentRegistryKey::DAEMON => TopologyBackupFreezeOpenAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];
}

final class TopologyMaintenanceDisableNodeInitiatorHilos extends TopologyProtectedModeInitiatorHilos
{
    public const array AGENTS = [
        TopologyMaintenanceDisableAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyMaintenanceDisableAgent::class,
            AgentRegistryKey::DAEMON => TopologyMaintenanceDisableAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
        ],
    ];
}

final class TopologyPerNodeAgentHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPolicyPlacedAgentHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyScopeNotACaseHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
            AgentRegistryKey::SCOPE => 'node',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPlacementNotACaseHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => 'policy',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyIdleWindowedAgentHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyIndexedFactoryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyIndexedFactoryAgent::class,
            AgentRegistryKey::DAEMON => TopologyIndexedFactoryAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
            AgentRegistryKey::IDLE_TIMEOUT => AgentRegistry::DEFAULT_IDLE_TIMEOUT_SEC,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyIdleTimeoutWithoutIndexHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
            AgentRegistryKey::IDLE_TIMEOUT => 240,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyIdleTimeoutNotAnIntHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyIndexedFactoryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyIndexedFactoryAgent::class,
            AgentRegistryKey::DAEMON => TopologyIndexedFactoryAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
            AgentRegistryKey::IDLE_TIMEOUT => '240',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyIdleTimeoutNotPositiveHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyIndexedFactoryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyIndexedFactoryAgent::class,
            AgentRegistryKey::DAEMON => TopologyIndexedFactoryAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
            AgentRegistryKey::IDLE_TIMEOUT => 0,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPerNodeIndexedHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
            AgentRegistryKey::INDEXED => true,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPerNodePlacedHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPinnedPolicyAgentHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
            AgentRegistryKey::PINNED => true,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPinnedPerNodeHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
            AgentRegistryKey::PINNED => true,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPinnedWithoutPlacementHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
            AgentRegistryKey::PINNED => true,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPinnedNotABooleanHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
            AgentRegistryKey::PINNED => 'true',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyInvalidPagesHilos extends HilosFacade
{
    public const array PAGES = [
        'wrong_page' => TopologyMismatchedPage::class,
        TopologyLegacyTablesPage::PAGE => TopologyLegacyTablesPage::class,
        'not_page' => TopologyNotPage::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyMissingSubscriptionOwnerHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyMissingSubscriptionOwnerPage::PAGE => TopologyMissingSubscriptionOwnerPage::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyInvalidActionHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyInvalidActionPage::PAGE => TopologyInvalidActionPage::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyDuplicateActionHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyFirstActionPage::PAGE => TopologyFirstActionPage::class,
        TopologySecondActionPage::PAGE => TopologySecondActionPage::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyInvalidPageSignalHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyInvalidPageSignalPage::PAGE => TopologyInvalidPageSignalPage::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyDuplicatePageSignalHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyFirstSignalPage::PAGE => TopologyFirstSignalPage::class,
        TopologySecondSignalPage::PAGE => TopologySecondSignalPage::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyInvalidAgentsHilos extends HilosFacade
{
    public const array AGENTS = [
        'wrong_agent' => [
            AgentRegistryKey::WORKER => TopologyMismatchedAgent::class,
            AgentRegistryKey::DAEMON => TopologyMismatchedAgentDaemon::class,
        ],
        'not_agent' => [
            AgentRegistryKey::WORKER => TopologyNotAgent::class,
            AgentRegistryKey::DAEMON => TopologyNotAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyInvalidAgentSignalHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyInvalidAgentSignalAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyInvalidAgentSignalAgent::class,
            AgentRegistryKey::DAEMON => TopologyInvalidAgentSignalAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyDuplicateAgentSignalHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFirstAgentSignalAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFirstAgentSignalAgent::class,
            AgentRegistryKey::DAEMON => TopologyFirstAgentSignalAgentDaemon::class,
        ],
        TopologySecondAgentSignalAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySecondAgentSignalAgent::class,
            AgentRegistryKey::DAEMON => TopologySecondAgentSignalAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyInvalidAgentCommandHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyInvalidAgentCommandAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyInvalidAgentCommandAgent::class,
            AgentRegistryKey::DAEMON => TopologyInvalidAgentCommandAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyInvalidAgentHttpRouteHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyInvalidAgentHttpRouteAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyInvalidAgentHttpRouteAgent::class,
            AgentRegistryKey::DAEMON => TopologyInvalidAgentHttpRouteAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyInvalidAgentHttpPathHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyInvalidAgentHttpPathAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyInvalidAgentHttpPathAgent::class,
            AgentRegistryKey::DAEMON => TopologyInvalidAgentHttpPathAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyDuplicateAgentHttpRouteHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFirstAgentHttpRouteAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFirstAgentHttpRouteAgent::class,
            AgentRegistryKey::DAEMON => TopologyFirstAgentHttpRouteAgentDaemon::class,
        ],
        TopologySecondAgentHttpRouteAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySecondAgentHttpRouteAgent::class,
            AgentRegistryKey::DAEMON => TopologySecondAgentHttpRouteAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyValidMcpHttpRouteHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyValidMcpHttpRouteAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidMcpHttpRouteAgent::class,
            AgentRegistryKey::DAEMON => TopologyMcpHttpRouteAgentDaemon::class,
        ],
        TopologyMcpRouteOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyMcpRouteOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyMcpHttpRouteAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyInvalidMcpHttpRouteShapeHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyInvalidMcpMethodAndListAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyInvalidMcpMethodAndListAgent::class,
            AgentRegistryKey::DAEMON => TopologyMcpHttpRouteAgentDaemon::class,
        ],
        TopologyInvalidMcpPathAndDuplicateAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyInvalidMcpPathAndDuplicateAgent::class,
            AgentRegistryKey::DAEMON => TopologyMcpHttpRouteAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyUndeclaredMcpHttpRouteHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyMcpRouteOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyMcpRouteOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyMcpHttpRouteAgentDaemon::class,
        ],
        TopologyMcpRouteBorrowerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyMcpRouteBorrowerAgent::class,
            AgentRegistryKey::DAEMON => TopologyMcpHttpRouteAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyDuplicateAgentCommandHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFirstAgentCommandAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFirstAgentCommandAgent::class,
            AgentRegistryKey::DAEMON => TopologyFirstAgentCommandAgentDaemon::class,
        ],
        TopologySecondAgentCommandAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySecondAgentCommandAgent::class,
            AgentRegistryKey::DAEMON => TopologySecondAgentCommandAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyBadCommandDtoHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyBadCommandDtoAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyBadCommandDtoAgent::class,
            AgentRegistryKey::DAEMON => TopologyBadCommandDtoAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyUnknownCommandConfigKeyHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyUnknownCommandConfigKeyAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyUnknownCommandConfigKeyAgent::class,
            AgentRegistryKey::DAEMON => TopologyBadCommandDtoAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyValidCommandAddressHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyValidCommandAddressAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidCommandAddressAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidCommandAddressAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyEmptyCommandAddressHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyEmptyCommandAddressAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyEmptyCommandAddressAgent::class,
            AgentRegistryKey::DAEMON => TopologyEmptyCommandAddressAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyNonStringCommandAddressHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyNonStringCommandAddressAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyNonStringCommandAddressAgent::class,
            AgentRegistryKey::DAEMON => TopologyNonStringCommandAddressAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyEmptyStringCommandAddressHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyEmptyStringCommandAddressAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyEmptyStringCommandAddressAgent::class,
            AgentRegistryKey::DAEMON => TopologyEmptyStringCommandAddressAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyDuplicateCommandAddressHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyDuplicateCommandAddressAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDuplicateCommandAddressAgent::class,
            AgentRegistryKey::DAEMON => TopologyDuplicateCommandAddressAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyAssocCommandAddressHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyAssocCommandAddressAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyAssocCommandAddressAgent::class,
            AgentRegistryKey::DAEMON => TopologyAssocCommandAddressAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPageAgentSignalConflictHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyValidPage::PAGE => TopologyValidPage::class,
    ];

    public const array AGENTS = [
        TopologyConflictingAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyConflictingAgent::class,
            AgentRegistryKey::DAEMON => TopologyConflictingAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyUnknownPageTableReferenceHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyValidPage::PAGE => TopologyValidPage::class,
    ];

    public const array PAGE_TABLES = [
        'missing_page' => [],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyUnknownTableReferenceHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyValidPage::PAGE => TopologyValidPage::class,
    ];

    public const array PAGE_TABLES = [
        TopologyValidPage::PAGE => [
            'missing_table' => [],
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyInvalidRegisteredTableHilos extends HilosFacade
{
    public const array TABLES = [
        'bad_table' => TopologyNotTable::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyInvalidBrowserTableHilos extends HilosFacade
{
    public const array BROWSER_TABLES = [
        'wrong_browser_table' => TopologyBadBrowserTable::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyInitInvalidHilos extends HilosFacade
{
    public const array PAGES = [
        'wrong_page' => TopologyMismatchedPage::class,
    ];

    /**
     * This must not run before topology validation.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        throw new RuntimeException('Topology validation did not run before DB initialization');
    }
}

final class TopologyIndexedAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'indexed_agent';

    public const string SINGLETON_SIGNAL = 'indexed_singleton_signal';

    public const string INDEXED_SIGNAL = 'indexed_indexed_signal';

    public const array AGENT_SIGNALS = [
        self::SINGLETON_SIGNAL,
        self::INDEXED_SIGNAL => [
            AgentSignalConfigKey::INDEX_FIELD => 'entityId',
        ],
    ];
}

final class TopologyIndexedAgentSignalHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyIndexedAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyIndexedAgent::class,
            AgentRegistryKey::DAEMON => TopologyIndexedAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyNodeAddressedAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'node_addressed_agent';

    public const string NODE_SIGNAL = 'node_addressed_signal';

    public const array AGENT_SIGNALS = [
        self::NODE_SIGNAL => [
            AgentSignalConfigKey::NODE_FIELD => 'nodeId',
        ],
    ];
}

final class TopologyNodeAddressedAgentSignalHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyNodeAddressedAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyNodeAddressedAgent::class,
            AgentRegistryKey::DAEMON => TopologyNodeAddressedAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyNodeAddressedAgentEmptyNodeField extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'node_addressed_empty_field_agent';

    public const array AGENT_SIGNALS = [
        'some_node_addressed_signal' => [
            AgentSignalConfigKey::NODE_FIELD => '',
        ],
    ];
}

final class TopologyNodeAddressedAgentEmptyNodeFieldHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyNodeAddressedAgentEmptyNodeField::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyNodeAddressedAgentEmptyNodeField::class,
            AgentRegistryKey::DAEMON => TopologyNodeAddressedAgentEmptyNodeFieldDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyIndexedAgentMissingIndexField extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'indexed_missing_field_agent';

    public const array AGENT_SIGNALS = [
        'some_indexed_signal' => [],
    ];
}

final class TopologyIndexedAgentMissingIndexFieldHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyIndexedAgentMissingIndexField::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyIndexedAgentMissingIndexField::class,
            AgentRegistryKey::DAEMON => TopologyIndexedAgentMissingIndexFieldDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyIndexedAgentEmptyIndexField extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'indexed_empty_field_agent';

    public const array AGENT_SIGNALS = [
        'some_indexed_signal' => [
            AgentSignalConfigKey::INDEX_FIELD => '',
        ],
    ];
}

final class TopologyIndexedAgentEmptyIndexFieldHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyIndexedAgentEmptyIndexField::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyIndexedAgentEmptyIndexField::class,
            AgentRegistryKey::DAEMON => TopologyIndexedAgentEmptyIndexFieldDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyIndexedAgentUnknownConfigKey extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'indexed_unknown_key_agent';

    public const array AGENT_SIGNALS = [
        'some_indexed_signal' => [
            AgentSignalConfigKey::INDEX_FIELD => 'entityId',
            'unknown_key' => 'value',
        ],
    ];
}

final class TopologyIndexedAgentUnknownConfigKeyHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyIndexedAgentUnknownConfigKey::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyIndexedAgentUnknownConfigKey::class,
            AgentRegistryKey::DAEMON => TopologyIndexedAgentUnknownConfigKeyDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyAgentSignalDtoAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'agent_signal_dto_agent';

    public const string SINGLETON_SIGNAL = 'agent_signal_with_dto';

    public const string INDEXED_SIGNAL = 'indexed_agent_signal_with_dto';

    public const array AGENT_SIGNALS = [
        self::SINGLETON_SIGNAL => TopologyTestAgentSignalData::class,
        self::INDEXED_SIGNAL => [
            AgentSignalConfigKey::INDEX_FIELD => 'entityId',
            AgentSignalConfigKey::DTO => TopologyTestIndexedAgentSignalData::class,
        ],
    ];
}

final class TopologyInvalidAgentSignalDtoAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'invalid_agent_signal_dto_agent';

    public const array AGENT_SIGNALS = [
        'invalid_agent_signal_dto' => TopologyTestActionPayloadDTO::class,
    ];
}

final class TopologyAgentSignalDtoHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyAgentSignalDtoAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyAgentSignalDtoAgent::class,
            AgentRegistryKey::DAEMON => TopologyAgentSignalDtoAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyInvalidAgentSignalDtoHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyInvalidAgentSignalDtoAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyInvalidAgentSignalDtoAgent::class,
            AgentRegistryKey::DAEMON => TopologyInvalidAgentSignalDtoAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyTestPageSignalData implements SignalDataInterface
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): static
    {
        return new static();
    }
}

final class TopologyTestAgentSignalData implements SignalDataInterface
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): static
    {
        return new static();
    }
}

final class TopologyTestIndexedAgentSignalData implements SignalDataInterface
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): static
    {
        return new static();
    }
}

final class TopologyTestActionPayloadDTO extends ActionPayloadDTO
{
    public const array SECRET_FIELDS = [];

    /**
     * Creates a no-op topology test action payload DTO.
     *
     * @param array<string, mixed> $data Payload data
     * @return static DTO instance
     */
    public static function fromArray(array $data): static
    {
        return new static();
    }

    /**
     * Returns the topology test action name.
     *
     * @return string Action name
     */
    public function getAction(): string
    {
        return 'topology_test_action';
    }

    /**
     * Converts the DTO to array.
     *
     * @return array<string, mixed> Empty payload
     */
    public function toArray(): array
    {
        return [];
    }
}

/**
 * Facade whose stub registry names an operation but drops the default entry.
 *
 * The registry is a protected constant, so every stub case is stated by a facade subclass rather
 * than by handing an array to the validator: a subclass is the only shape in which the validator
 * sees what a project actually declares, and a read taken from the wrong scope sees an empty
 * array instead - which is what these tests turn red on.
 */
final class TopologyProtectedModeStubMissingDefaultHilos extends HilosFacade
{
    protected const array PROTECTED_MODE_STUB = [
        'restore' => [
            ProtectedModeStubConstants::TITLE => 'Restore in progress',
            ProtectedModeStubConstants::MESSAGE => 'The application is briefly unavailable.',
            ProtectedModeStubConstants::BANNER_MESSAGE => 'The restore is being verified.',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

/**
 * Facade whose stub registry drops the manual-maintenance entry.
 */
final class TopologyProtectedModeStubMissingManualMaintenanceHilos extends HilosFacade
{
    protected const array PROTECTED_MODE_STUB = [
        ProtectedModeStubConstants::DEFAULT_OPERATION => [
            ProtectedModeStubConstants::TITLE => 'Maintenance in progress',
            ProtectedModeStubConstants::MESSAGE => 'The application is briefly unavailable.',
            ProtectedModeStubConstants::BANNER_MESSAGE => 'The work is being verified.',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyProtectedModeStubBrokenEntryHilos extends HilosFacade
{
    protected const array PROTECTED_MODE_STUB = [
        ProtectedModeStubConstants::DEFAULT_OPERATION => [
            ProtectedModeStubConstants::TITLE => '',
            ProtectedModeStubConstants::BANNER_MESSAGE => '',
        ],
        'broken_entry_operation' => 'Maintenance in progress',
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

/**
 * Facade whose stub registry words the maintenance surface and stops there.
 */
final class TopologyProtectedModeStubNoBannerHilos extends HilosFacade
{
    protected const array PROTECTED_MODE_STUB = [
        ProtectedModeStubConstants::DEFAULT_OPERATION => [
            ProtectedModeStubConstants::TITLE => 'Maintenance in progress',
            ProtectedModeStubConstants::MESSAGE => 'The application is briefly unavailable.',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyProtectedModeStubUnknownFieldHilos extends HilosFacade
{
    protected const array PROTECTED_MODE_STUB = [
        ProtectedModeStubConstants::DEFAULT_OPERATION => [
            ProtectedModeStubConstants::TITLE => 'Maintenance in progress',
            ProtectedModeStubConstants::MESSAGE => 'The application is briefly unavailable.',
            ProtectedModeStubConstants::BANNER_MESSAGE => 'The work is being verified.',
            'mesage' => 'The application is briefly unavailable.',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyProtectedModeStubNumericKeyHilos extends HilosFacade
{
    protected const array PROTECTED_MODE_STUB = [
        ProtectedModeStubConstants::DEFAULT_OPERATION => [
            ProtectedModeStubConstants::TITLE => 'Maintenance in progress',
            ProtectedModeStubConstants::MESSAGE => 'The application is briefly unavailable.',
            ProtectedModeStubConstants::BANNER_MESSAGE => 'The work is being verified.',
        ],
        7 => [
            ProtectedModeStubConstants::TITLE => 'Maintenance in progress',
            ProtectedModeStubConstants::MESSAGE => 'The application is briefly unavailable.',
            ProtectedModeStubConstants::BANNER_MESSAGE => 'The work is being verified.',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

/**
 * Facade whose stub registry is replaced wholesale: the project's own default, manual entry, and operation.
 *
 * The words differ from the framework's default ({@see HilosFacade::PROTECTED_MODE_STUB}) on
 * purpose - an override that never took effect would still resolve to sentences, and only
 * different ones tell the two apart.
 */
final class TopologyProtectedModeStubOverrideHilos extends HilosFacade
{
    protected const array PROTECTED_MODE_STUB = [
        ProtectedModeStubConstants::DEFAULT_OPERATION => [
            ProtectedModeStubConstants::TITLE => 'Project maintenance',
            ProtectedModeStubConstants::MESSAGE => 'This project is briefly unavailable.',
            ProtectedModeStubConstants::BANNER_MESSAGE => 'This project is being verified.',
        ],
        StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE => [
            ProtectedModeStubConstants::TITLE => 'Project manual maintenance',
            ProtectedModeStubConstants::MESSAGE => 'This project is closed for maintenance.',
            ProtectedModeStubConstants::BANNER_MESSAGE => 'Manual maintenance is active.',
        ],
        'restore' => [
            ProtectedModeStubConstants::TITLE => 'Restoring a backup',
            ProtectedModeStubConstants::MESSAGE => 'The data is being restored.',
            ProtectedModeStubConstants::BANNER_MESSAGE => 'The restore is being verified.',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyBrowserValidPage extends AbstractPage
{
    public const string PAGE = 'browser_valid_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => 'browser_valid_signal',
        BrowserConfigKey::PARAMS => [
            'ownerId' => [
                BrowserParamKey::TYPE => BrowserParamType::POSITIVE_INT,
                BrowserParamKey::REQUIRED => true,
            ],
        ],
        BrowserConfigKey::GUARDS => [
            [
                BrowserGuardKey::TYPE => BrowserGuardType::DB_EXISTS,
                BrowserGuardKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::DB,
                    BrowserSourceKey::KEY => 'owners',
                ],
                BrowserGuardKey::KEY => [
                    BrowserRefKey::TYPE => BrowserRefType::PAGE_PARAM,
                    BrowserRefKey::KEY => 'ownerId',
                ],
                BrowserGuardKey::ERROR => BrowserSubscriptionError::NOT_FOUND,
            ],
            [
                BrowserGuardKey::TYPE => BrowserGuardType::AUTHENTICATED,
            ],
        ],
    ];
}

final class TopologyBrowserValidSourceTable
{
    public const string TABLE = 'browser_valid_source_table';

    public const array BROWSER = [
        BrowserTableConfigKey::PARAMS => [
            'ownerId' => [
                BrowserParamKey::TYPE => BrowserParamType::POSITIVE_INT,
                BrowserParamKey::REQUIRED => true,
            ],
        ],
        BrowserTableConfigKey::SOURCES => [
            [
                BrowserSourceKey::TYPE => BrowserSourceType::DB,
                BrowserSourceKey::KEY => 'owners',
            ],
        ],
        BrowserTableConfigKey::ROWS => [
            [
                BrowserTableFieldKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::DB,
                    BrowserSourceKey::KEY => 'owners',
                ],
                BrowserTableFieldKey::ROW_KEY => 'id',
                BrowserTableFieldKey::WHERE => [
                    'id' => [
                        BrowserRefKey::TYPE => BrowserRefType::TABLE_PARAM,
                        BrowserRefKey::KEY => 'ownerId',
                    ],
                ],
                BrowserTableFieldKey::FIELDS => [
                    'id',
                ],
            ],
        ],
    ];
}

final class TopologyBrowserBrokenPage extends AbstractPage
{
    public const string PAGE = 'browser_broken_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => '',
        'unknown_browser_key' => true,
        BrowserConfigKey::PARAMS => [
            'untyped_param' => [
                BrowserParamKey::REQUIRED => true,
            ],
            'unbooled_param' => [
                BrowserParamKey::TYPE => BrowserParamType::STRING,
                BrowserParamKey::REQUIRED => 'yes',
            ],
        ],
        BrowserConfigKey::GUARDS => [
            [
                BrowserGuardKey::TYPE => 'sudo',
            ],
            [
                BrowserGuardKey::TYPE => BrowserGuardType::ACCESS,
                BrowserGuardKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::DB,
                    BrowserSourceKey::KEY => 'owners',
                ],
            ],
            [
                BrowserGuardKey::TYPE => BrowserGuardType::DB_EXISTS,
                BrowserGuardKey::KEY => [
                    BrowserRefKey::TYPE => 'route_param',
                ],
                BrowserGuardKey::ERROR => 500,
            ],
            [
                BrowserGuardKey::TYPE => BrowserGuardType::AUTHENTICATED,
                BrowserGuardKey::FIELD => 'admin',
            ],
        ],
    ];
}

final class TopologyBrowserGuardKeyPage extends AbstractPage
{
    public const string PAGE = 'browser_guard_key_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array BROWSER = [
        BrowserConfigKey::PARAMS => [
            'tab' => [
                BrowserParamKey::TYPE => BrowserParamType::STRING,
                BrowserParamKey::REQUIRED => false,
            ],
        ],
        BrowserConfigKey::GUARDS => [
            [
                BrowserGuardKey::TYPE => BrowserGuardType::DB_EXISTS,
                BrowserGuardKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::DB,
                    BrowserSourceKey::KEY => 'owners',
                ],
                BrowserGuardKey::KEY => [
                    BrowserRefKey::TYPE => BrowserRefType::PAGE_PARAM,
                    BrowserRefKey::KEY => 'botId',
                ],
            ],
            [
                BrowserGuardKey::TYPE => BrowserGuardType::DB_EXISTS,
                BrowserGuardKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::DB,
                    BrowserSourceKey::KEY => 'owners',
                ],
                BrowserGuardKey::KEY => [
                    BrowserRefKey::TYPE => BrowserRefType::PAGE_PARAM,
                    BrowserRefKey::KEY => 'tab',
                ],
            ],
        ],
    ];
}

final class TopologyBrowserBrokenList
{
    public const string LIST = 'browser_broken_list';

    public const array BROWSER = [
        'unknown_source_key' => true,
        BrowserListConfigKey::PARAMS => [
            'declared_param' => [
                BrowserParamKey::TYPE => BrowserParamType::STRING,
                BrowserParamKey::REQUIRED => true,
            ],
        ],
        BrowserListConfigKey::SOURCES => [
            [
                BrowserSourceKey::TYPE => BrowserSourceType::DB,
                BrowserSourceKey::KEY => 'unused_collection',
            ],
        ],
        BrowserListConfigKey::ITEMS => [
            [
                BrowserListFieldKey::SOURCE => [
                    BrowserSourceKey::TYPE => 'memcache',
                    BrowserSourceKey::KEY => 'drafts',
                ],
                BrowserListFieldKey::ITEM_KEY => '',
                BrowserListFieldKey::WHERE => [
                    'ownerId' => [
                        BrowserRefKey::TYPE => 'route_param',
                    ],
                    'draftId' => [
                        BrowserRefKey::TYPE => BrowserRefType::TABLE_PARAM,
                        BrowserRefKey::KEY => 'missing_param',
                    ],
                ],
            ],
        ],
    ];
}

final class TopologyBrowserNonArrayPage extends AbstractPage
{
    public const string PAGE = 'browser_non_array_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array BROWSER = [
        BrowserConfigKey::PARAMS => 'nope',
        BrowserConfigKey::GUARDS => 'nope',
    ];
}

final class TopologyBrowserNonArrayTable
{
    public const string TABLE = 'browser_non_array_table';

    public const array BROWSER = [
        BrowserTableConfigKey::SOURCES => 'nope',
        BrowserTableConfigKey::ROWS => [
            [
                BrowserTableFieldKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::DB,
                    BrowserSourceKey::KEY => 'owners',
                ],
                BrowserTableFieldKey::ROW_KEY => 'id',
                BrowserTableFieldKey::FIELDS => 'nope',
                BrowserTableFieldKey::WHERE => 'nope',
            ],
            'not an array',
        ],
    ];
}

final class TopologyBrowserValidHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyBrowserValidPage::PAGE => TopologyBrowserValidPage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    public const array BROWSER_TABLES = [
        TopologyBrowserValidSourceTable::TABLE => TopologyBrowserValidSourceTable::class,
    ];

    public const array PAGE_TABLES = [
        TopologyBrowserValidPage::PAGE => [
            TopologyBrowserValidSourceTable::TABLE => [
                BrowserParamKey::PARAMS => [
                    'ownerId' => [
                        BrowserRefKey::TYPE => BrowserRefType::PAGE_PARAM,
                        BrowserRefKey::KEY => 'ownerId',
                    ],
                ],
            ],
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyBrowserBrokenPageHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyBrowserBrokenPage::PAGE => TopologyBrowserBrokenPage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyBrowserGuardKeyHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyBrowserGuardKeyPage::PAGE => TopologyBrowserGuardKeyPage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyBrowserBrokenListHilos extends HilosFacade
{
    public const array BROWSER_LISTS = [
        TopologyBrowserBrokenList::LIST => TopologyBrowserBrokenList::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyBrowserNotPersonalTable
{
    public const string TABLE = 'browser_not_personal_table';

    public const array BROWSER = [
        BrowserTableConfigKey::SOURCES => [
            [
                BrowserSourceKey::TYPE => BrowserSourceType::DB,
                BrowserSourceKey::KEY => 'owners',
            ],
            [
                BrowserSourceKey::TYPE => BrowserSourceType::RT,
                BrowserSourceKey::KEY => 'presence',
            ],
        ],
        BrowserTableConfigKey::ROWS => [
            [
                BrowserTableFieldKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::DB,
                    BrowserSourceKey::KEY => 'owners',
                ],
                BrowserTableFieldKey::ROW_KEY => 'id',
                BrowserTableFieldKey::FIELDS => ['id', 'name' => 'label'],
                BrowserTableFieldKey::COMPUTED => ['score'],
                BrowserTableFieldKey::NOT_PERSONAL => ['label', 'score', 'ghost'],
            ],
            [
                BrowserTableFieldKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::RT,
                    BrowserSourceKey::KEY => 'presence',
                ],
                BrowserTableFieldKey::ROW_KEY => 'id',
                BrowserTableFieldKey::FIELDS => ['online'],
                BrowserTableFieldKey::NOT_PERSONAL => 'online',
            ],
            [
                BrowserTableFieldKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::RT,
                    BrowserSourceKey::KEY => 'presence',
                ],
                BrowserTableFieldKey::ROW_KEY => 'id',
                BrowserTableFieldKey::FIELDS => ['online'],
                BrowserTableFieldKey::NOT_PERSONAL => ['online'],
            ],
        ],
    ];
}

final class TopologyBrowserNotPersonalHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    public const array BROWSER_TABLES = [
        TopologyBrowserNotPersonalTable::TABLE => TopologyBrowserNotPersonalTable::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyBrowserNonArrayHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyBrowserNonArrayPage::PAGE => TopologyBrowserNonArrayPage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    public const array BROWSER_TABLES = [
        TopologyBrowserNonArrayTable::TABLE => TopologyBrowserNonArrayTable::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyBrowserBindingPage extends AbstractPage
{
    public const string PAGE = 'browser_binding_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => 'browser_binding_signal',
        BrowserConfigKey::PARAMS => [
            'ownerId' => [
                BrowserParamKey::TYPE => BrowserParamType::POSITIVE_INT,
                BrowserParamKey::REQUIRED => true,
            ],
        ],
    ];
}

final class TopologyBrowserBindingList
{
    public const string LIST = 'browser_binding_list';

    public const array BROWSER = [
        BrowserListConfigKey::PARAMS => [
            'ownerId' => [
                BrowserParamKey::TYPE => BrowserParamType::POSITIVE_INT,
                BrowserParamKey::REQUIRED => true,
            ],
            'viewerId' => [
                BrowserParamKey::TYPE => BrowserParamType::POSITIVE_INT,
                BrowserParamKey::REQUIRED => true,
            ],
        ],
        BrowserListConfigKey::SOURCES => [
            [
                BrowserSourceKey::TYPE => BrowserSourceType::DB,
                BrowserSourceKey::KEY => 'owners',
            ],
        ],
        BrowserListConfigKey::ITEMS => [
            [
                BrowserListFieldKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::DB,
                    BrowserSourceKey::KEY => 'owners',
                ],
                BrowserListFieldKey::ITEM_KEY => 'id',
            ],
        ],
    ];
}

final class TopologyBrowserBindingOtherList
{
    public const string LIST = 'browser_binding_other_list';

    public const array BROWSER = [];
}

final class TopologyBrowserBrokenBindingHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyBrowserBindingPage::PAGE => TopologyBrowserBindingPage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    public const array BROWSER_LISTS = [
        TopologyBrowserBindingList::LIST => TopologyBrowserBindingList::class,
        TopologyBrowserBindingOtherList::LIST => TopologyBrowserBindingOtherList::class,
    ];

    public const array PAGE_LISTS = [
        TopologyBrowserBindingPage::PAGE => [
            TopologyBrowserBindingList::LIST => [
                BrowserParamKey::PARAMS => [
                    'unknown_param' => [
                        BrowserRefKey::TYPE => BrowserRefType::PAGE_PARAM,
                        BrowserRefKey::KEY => 'ownerId',
                    ],
                    'ownerId' => [
                        BrowserRefKey::TYPE => BrowserRefType::PAGE_PARAM,
                        BrowserRefKey::KEY => 'missing_page_param',
                    ],
                ],
            ],
            TopologyBrowserBindingOtherList::LIST => [
                BrowserParamKey::PARAMS => 'nope',
            ],
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

/**
 * Minimal entity fixture behind the mounted collections, so the join rule has a table to hold a
 * declared column against.
 */
final class TopologyTestEntity extends Entity
{
    public const string _table = 'topology_test';
    public const string _primary = 'id';
    public const array _columns = ['id', 'owner_id'];
    public const array _types = ['id' => 'integer', 'owner_id' => 'integer'];
    public const array _indexes = ['idx_topology_test_owner' => [Entity::INDEX_COLUMNS => ['owner_id']]];

    public ?int $id = null;
    public ?int $owner_id = null;
}

/**
 * Minimal object fixture wrapping the topology entity.
 */
final class TopologyTestObject extends Object_
{
    public const string ENTITY_CLASS = TopologyTestEntity::class;
}

final class TopologyTestObjects extends Objects
{
    public const string OBJECT_CLASS = TopologyTestObject::class;
}

final class TopologyMountedDbContext extends HilosDbContext
{
    /**
     * Mounts the two empty object collections the reference fixtures name.
     */
    public function configure(): void
    {
        $this->_objectCollections['owners'] = TopologyTestObjects::initEmpty();
        $this->_objectCollections['guardians'] = TopologyTestObjects::initEmpty();
    }
}

/**
 * Entity fixture of a table cut into sets by the column naming the row's owner.
 */
final class TopologySetCutEntity extends Entity
{
    public const string _table = 'topology_set_cut';
    public const string _primary = 'id';
    public const array _columns = ['id', 'owner_id'];
    public const array _types = ['id' => 'integer', 'owner_id' => 'integer'];
    public const string _setVia = 'owner_id';
    public const bool _setRoot = false;

    public ?int $id = null;
    public ?int $owner_id = null;
}

final class TopologySetCutObject extends Object_
{
    public const string ENTITY_CLASS = TopologySetCutEntity::class;
}

final class TopologySetCutObjects extends Objects
{
    public const string OBJECT_CLASS = TopologySetCutObject::class;
}

/**
 * Entity fixture of a table whose rows belong to nobody's set.
 */
final class TopologySetStandaloneEntity extends Entity
{
    public const string _table = 'topology_set_standalone';
    public const string _primary = 'id';
    public const array _columns = ['id'];
    public const array _types = ['id' => 'integer'];
    public const string _setVia = Entity::SET_STANDALONE;
    public const bool _setRoot = false;

    public ?int $id = null;
}

final class TopologySetStandaloneObject extends Object_
{
    public const string ENTITY_CLASS = TopologySetStandaloneEntity::class;
}

final class TopologySetStandaloneObjects extends Objects
{
    public const string OBJECT_CLASS = TopologySetStandaloneObject::class;
}

final class TopologySetClaimDbContext extends HilosDbContext
{
    /**
     * Mounts one table cut into sets and one cut by no column, for the set claims to be held against.
     */
    public function configure(): void
    {
        $this->_objectCollections['set_cut_rows'] = TopologySetCutObjects::initEmpty();
        $this->_objectCollections['standalone_rows'] = TopologySetStandaloneObjects::initEmpty();
    }
}

final class TopologyEmptyRtContext extends RtContext
{
    /**
     * Mounts no runtime source at all, the state a project has before it declares any.
     */
    public function configure(): void
    {
    }
}

/**
 * Mounts one runtime store whose rows are cut by a field and one whose rows are cut by none.
 *
 * Only the stores: the topology check reads the row class a store declares and nothing else.
 */
final class TopologySetClaimRtContext extends RtContext
{
    /**
     * Mounts the two stores the runtime set claims are held against.
     */
    public function configure(): void
    {
        $this->_stateCollections['rt_set_cut_states'] = TopologyRtSetCutStates::init();
        $this->_stateCollections['rt_uncut_states'] = TopologyRtUncutStates::init();
    }
}

/**
 * Runtime row cut into sets by the owner it carries.
 */
final class TopologyRtSetCutState extends RtState
{
    public const string id = 'id';
    public const string ownerId = 'ownerId';

    public const string SET_VIA = self::ownerId;

    public private(set) string $id = '';

    public ?string $ownerId = null;

    public static function fromRow(array $row): static
    {
        $state = new self();
        $state->id = self::requireString($row, self::id);
        $state->ownerId = self::optionalString($row, self::ownerId);

        return $state;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function toArray(): array
    {
        return [self::id => $this->id, self::ownerId => $this->ownerId];
    }
}

/**
 * @extends RtStates<TopologyRtSetCutState>
 */
final class TopologyRtSetCutStates extends RtStates
{
    public const string STATE_CLASS = TopologyRtSetCutState::class;
}

/**
 * Runtime row whose class names no field to cut it by.
 */
final class TopologyRtUncutState extends RtState
{
    public const string id = 'id';

    public private(set) string $id = '';

    public static function fromRow(array $row): static
    {
        $state = new self();
        $state->id = self::requireString($row, self::id);

        return $state;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function toArray(): array
    {
        return [self::id => $this->id];
    }
}

/**
 * @extends RtStates<TopologyRtUncutState>
 */
final class TopologyRtUncutStates extends RtStates
{
    public const string STATE_CLASS = TopologyRtUncutState::class;
}

final class TopologyMountedRtContext extends RtContext
{
    /**
     * Declares one item alias and nothing behind it, the state a browser source is judged in:
     * the alias is mounted by the project but resolves to nothing outside a subscription.
     */
    public function configure(): void
    {
        $this->_rtItems['presences'] = [
            'itemClass' => TopologyMountedRtContext::class,
            'itemActionsClass' => null,
        ];
    }
}

final class TopologyBrowserUnmountedPage extends AbstractPage
{
    public const string PAGE = 'browser_unmounted_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => 'browser_unmounted_signal',
        BrowserConfigKey::PARAMS => [
            'ownerId' => [
                BrowserParamKey::TYPE => BrowserParamType::POSITIVE_INT,
                BrowserParamKey::REQUIRED => true,
            ],
        ],
        BrowserConfigKey::GUARDS => [
            [
                BrowserGuardKey::TYPE => BrowserGuardType::DB_EXISTS,
                BrowserGuardKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::DB,
                    BrowserSourceKey::KEY => 'guardians',
                ],
                BrowserGuardKey::KEY => [
                    BrowserRefKey::TYPE => BrowserRefType::PAGE_PARAM,
                    BrowserRefKey::KEY => 'ownerId',
                ],
                BrowserGuardKey::ERROR => BrowserSubscriptionError::NOT_FOUND,
            ],
        ],
    ];
}

final class TopologyBrowserUnmountedTable
{
    public const string TABLE = 'browser_unmounted_table';

    public const array BROWSER = [
        BrowserTableConfigKey::SOURCES => [
            [
                BrowserSourceKey::TYPE => BrowserSourceType::DB,
                BrowserSourceKey::KEY => 'owners',
            ],
            [
                BrowserSourceKey::TYPE => BrowserSourceType::RT,
                BrowserSourceKey::KEY => 'presences',
            ],
        ],
        BrowserTableConfigKey::ROWS => [
            [
                BrowserTableFieldKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::DB,
                    BrowserSourceKey::KEY => 'owners',
                ],
                BrowserTableFieldKey::ROW_KEY => 'id',
            ],
            [
                BrowserTableFieldKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::RT,
                    BrowserSourceKey::KEY => 'presences',
                ],
                BrowserTableFieldKey::ROW_KEY => 'ownerId',
            ],
        ],
    ];
}

final class TopologyBrowserUnmountedHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyBrowserUnmountedPage::PAGE => TopologyBrowserUnmountedPage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    public const array BROWSER_TABLES = [
        TopologyBrowserUnmountedTable::TABLE => TopologyBrowserUnmountedTable::class,
    ];

    /**
     * Creates a DB context that mounts nothing, so a source key names no collection.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

/**
 * Browser table opening two fields of a mounted collection to a viewer: one read from a column, which
 * its verdict decides and the declaration may not, and one read from a field the entity has no column
 * for, which only the declaration can open (P-443).
 */
final class TopologyBrowserNotPersonalColumnTable
{
    public const string TABLE = 'browser_not_personal_column_table';

    public const array BROWSER = [
        BrowserTableConfigKey::SOURCES => [
            [
                BrowserSourceKey::TYPE => BrowserSourceType::DB,
                BrowserSourceKey::KEY => 'owners',
            ],
        ],
        BrowserTableConfigKey::ROWS => [
            [
                BrowserTableFieldKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::DB,
                    BrowserSourceKey::KEY => 'owners',
                ],
                BrowserTableFieldKey::ROW_KEY => 'id',
                BrowserTableFieldKey::FIELDS => ['id', 'ownerId' => 'owner', 'name' => 'label'],
                BrowserTableFieldKey::NOT_PERSONAL => ['owner', 'label'],
            ],
        ],
    ];
}

final class TopologyBrowserNotPersonalColumnHilos extends HilosFacade
{
    public const array BROWSER_TABLES = [
        TopologyBrowserNotPersonalColumnTable::TABLE => TopologyBrowserNotPersonalColumnTable::class,
    ];

    /**
     * Creates a DB context mounting the collections the fixtures name.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyMountedDbContext();
    }
}

/**
 * Browser table joining a mounted collection by a column the child table has no index for: the
 * declaration the rule exists to refuse, because such a join reads by a full scan.
 */
final class TopologyBrowserUnindexedJoinTable
{
    public const string TABLE = 'browser_unindexed_join_table';

    public const array BROWSER = [
        BrowserTableConfigKey::SOURCES => [
            [
                BrowserSourceKey::TYPE => BrowserSourceType::DB,
                BrowserSourceKey::KEY => 'owners',
            ],
        ],
        BrowserTableConfigKey::ROWS => [
            [
                BrowserTableFieldKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::DB,
                    BrowserSourceKey::KEY => 'owners',
                ],
                BrowserTableFieldKey::ROW_KEY => 'nickname',
            ],
        ],
    ];
}

final class TopologyBrowserUnindexedJoinHilos extends HilosFacade
{
    public const array BROWSER_TABLES = [
        TopologyBrowserUnindexedJoinTable::TABLE => TopologyBrowserUnindexedJoinTable::class,
    ];

    /**
     * Creates a DB context mounting the collections the fixtures name.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyMountedDbContext();
    }
}

/**
 * The same join spelled by VIA, on the column an index of the child table begins with.
 */
final class TopologyBrowserIndexedJoinTable
{
    public const string TABLE = 'browser_indexed_join_table';

    public const array BROWSER = [
        BrowserTableConfigKey::SOURCES => [
            [
                BrowserSourceKey::TYPE => BrowserSourceType::DB,
                BrowserSourceKey::KEY => 'owners',
            ],
        ],
        BrowserTableConfigKey::ROWS => [
            [
                BrowserTableFieldKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::DB,
                    BrowserSourceKey::KEY => 'owners',
                ],
                BrowserTableFieldKey::ROW_KEY => 'id',
                BrowserTableFieldKey::VIA => [
                    'ownerId' => 'id',
                ],
            ],
        ],
    ];
}

final class TopologyBrowserIndexedJoinHilos extends HilosFacade
{
    public const array BROWSER_TABLES = [
        TopologyBrowserIndexedJoinTable::TABLE => TopologyBrowserIndexedJoinTable::class,
    ];

    /**
     * Creates a DB context mounting the collections the fixtures name.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyMountedDbContext();
    }
}

/**
 * Minimal entity fixture whose only index is declared FULLTEXT on the join column.
 */
final class TopologyTestFulltextEntity extends Entity
{
    public const string _table = 'topology_test_fulltext';
    public const string _primary = 'id';
    public const array _columns = ['id', 'owner_id'];
    public const array _types = ['id' => 'integer', 'owner_id' => 'integer'];
    public const array _indexes = [
        'ft_topology_test_owner' => [
            Entity::INDEX_COLUMNS => ['owner_id'],
            Entity::INDEX_TYPE => SqlIndexType::FULLTEXT,
        ],
    ];

    public ?int $id = null;
    public ?int $owner_id = null;
}

final class TopologyTestFulltextObject extends Object_
{
    public const string ENTITY_CLASS = TopologyTestFulltextEntity::class;
}

final class TopologyTestFulltextObjects extends Objects
{
    public const string OBJECT_CLASS = TopologyTestFulltextObject::class;
}

final class TopologyMountedFulltextDbContext extends HilosDbContext
{
    public function configure(): void
    {
        $this->_objectCollections['owners_fulltext'] = TopologyTestFulltextObjects::initEmpty();
    }
}

final class TopologyBrowserFulltextIndexedJoinTable
{
    public const string TABLE = 'browser_fulltext_indexed_join_table';

    public const array BROWSER = [
        BrowserTableConfigKey::SOURCES => [
            [
                BrowserSourceKey::TYPE => BrowserSourceType::DB,
                BrowserSourceKey::KEY => 'owners_fulltext',
            ],
        ],
        BrowserTableConfigKey::ROWS => [
            [
                BrowserTableFieldKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::DB,
                    BrowserSourceKey::KEY => 'owners_fulltext',
                ],
                BrowserTableFieldKey::ROW_KEY => 'owner_id',
            ],
        ],
    ];
}

final class TopologyBrowserFulltextIndexedJoinHilos extends HilosFacade
{
    public const array BROWSER_TABLES = [
        TopologyBrowserFulltextIndexedJoinTable::TABLE => TopologyBrowserFulltextIndexedJoinTable::class,
    ];

    protected static function createDb(): HilosDbContext
    {
        return new TopologyMountedFulltextDbContext();
    }
}

/**
 * A list whose second item is joined by a field of the anchor (HIL-1662): no key of its own, VIA from the
 * source's primary key to an anchor field read out of an indexed column.
 */
final class TopologyBrowserAnchorFieldList
{
    public const string LIST = 'browser_anchor_field_list';

    public const array BROWSER = [
        BrowserListConfigKey::SOURCES => [self::OWNERS, self::GUARDIANS],
        BrowserListConfigKey::ITEMS => [
            [
                BrowserListFieldKey::SOURCE => self::OWNERS,
                BrowserListFieldKey::ITEM_KEY => 'id',
                BrowserListFieldKey::FIELDS => ['id', 'ownerId'],
            ],
            [
                BrowserListFieldKey::SOURCE => self::GUARDIANS,
                BrowserListFieldKey::VIA => ['id' => 'ownerId'],
                BrowserListFieldKey::FIELDS => ['id'],
            ],
        ],
    ];

    private const array OWNERS = [BrowserSourceKey::TYPE => BrowserSourceType::DB, BrowserSourceKey::KEY => 'owners'];

    private const array GUARDIANS = [BrowserSourceKey::TYPE => BrowserSourceType::DB, BrowserSourceKey::KEY => 'guardians'];
}

abstract class TopologyBrowserAnchorFieldHilos extends HilosFacade
{
    public const array BROWSER_LISTS = [TopologyBrowserAnchorFieldList::LIST => TopologyBrowserAnchorFieldList::class];
}

/** The same join declared MANY: a set of rows, which a list item without a key cannot be. */
final class TopologyBrowserAnchorFieldManyList
{
    public const string LIST = 'browser_anchor_field_many_list';

    public const array BROWSER = [
        BrowserListConfigKey::SOURCES => [self::OWNERS, self::GUARDIANS],
        BrowserListConfigKey::ITEMS => [
            [
                BrowserListFieldKey::SOURCE => self::OWNERS,
                BrowserListFieldKey::ITEM_KEY => 'id',
                BrowserListFieldKey::FIELDS => ['id', 'ownerId'],
            ],
            [
                BrowserListFieldKey::SOURCE => self::GUARDIANS,
                BrowserListFieldKey::MANY => true,
                BrowserListFieldKey::VIA => ['id' => 'ownerId'],
                BrowserListFieldKey::FIELDS => ['id'],
            ],
        ],
    ];

    private const array OWNERS = [BrowserSourceKey::TYPE => BrowserSourceType::DB, BrowserSourceKey::KEY => 'owners'];

    private const array GUARDIANS = [BrowserSourceKey::TYPE => BrowserSourceType::DB, BrowserSourceKey::KEY => 'guardians'];
}

abstract class TopologyBrowserAnchorFieldManyHilos extends HilosFacade
{
    public const array BROWSER_LISTS = [TopologyBrowserAnchorFieldManyList::LIST => TopologyBrowserAnchorFieldManyList::class];
}

/** VIA names the source's indexed foreign column instead of its primary key. */
final class TopologyBrowserAnchorFieldForeignViaList
{
    public const string LIST = 'browser_anchor_field_foreign_via_list';

    public const array BROWSER = [
        BrowserListConfigKey::SOURCES => [self::OWNERS, self::GUARDIANS],
        BrowserListConfigKey::ITEMS => [
            [
                BrowserListFieldKey::SOURCE => self::OWNERS,
                BrowserListFieldKey::ITEM_KEY => 'id',
                BrowserListFieldKey::FIELDS => ['id', 'ownerId'],
            ],
            [
                BrowserListFieldKey::SOURCE => self::GUARDIANS,
                BrowserListFieldKey::VIA => ['ownerId' => 'ownerId'],
                BrowserListFieldKey::FIELDS => ['id'],
            ],
        ],
    ];

    private const array OWNERS = [BrowserSourceKey::TYPE => BrowserSourceType::DB, BrowserSourceKey::KEY => 'owners'];

    private const array GUARDIANS = [BrowserSourceKey::TYPE => BrowserSourceType::DB, BrowserSourceKey::KEY => 'guardians'];
}

abstract class TopologyBrowserAnchorFieldForeignViaHilos extends HilosFacade
{
    public const array BROWSER_LISTS = [
        TopologyBrowserAnchorFieldForeignViaList::LIST => TopologyBrowserAnchorFieldForeignViaList::class,
    ];
}

/** The anchor field is a real column whose only index is FULLTEXT, which cannot answer a lookup by value. */
final class TopologyBrowserAnchorFieldUnindexedList
{
    public const string LIST = 'browser_anchor_field_unindexed_list';

    public const array BROWSER = [
        BrowserListConfigKey::SOURCES => [self::OWNERS],
        BrowserListConfigKey::ITEMS => [
            [
                BrowserListFieldKey::SOURCE => self::OWNERS,
                BrowserListFieldKey::ITEM_KEY => 'id',
                BrowserListFieldKey::FIELDS => ['id', 'ownerId'],
            ],
            [
                BrowserListFieldKey::SOURCE => self::OWNERS,
                BrowserListFieldKey::VIA => ['id' => 'ownerId'],
                BrowserListFieldKey::FIELDS => ['id'],
            ],
        ],
    ];

    private const array OWNERS = [BrowserSourceKey::TYPE => BrowserSourceType::DB, BrowserSourceKey::KEY => 'owners_fulltext'];
}

abstract class TopologyBrowserAnchorFieldUnindexedHilos extends HilosFacade
{
    public const array BROWSER_LISTS = [
        TopologyBrowserAnchorFieldUnindexedList::LIST => TopologyBrowserAnchorFieldUnindexedList::class,
    ];
}

/** The anchor is a runtime source, which has no table to ask for the items pointing at a changed row. */
final class TopologyBrowserAnchorFieldRuntimeAnchorList
{
    public const string LIST = 'browser_anchor_field_runtime_anchor_list';

    public const array BROWSER = [
        BrowserListConfigKey::SOURCES => [self::PRESENCES, self::GUARDIANS],
        BrowserListConfigKey::ITEMS => [
            [
                BrowserListFieldKey::SOURCE => self::PRESENCES,
                BrowserListFieldKey::ITEM_KEY => 'id',
                BrowserListFieldKey::FIELDS => ['id', 'ownerId'],
            ],
            [
                BrowserListFieldKey::SOURCE => self::GUARDIANS,
                BrowserListFieldKey::VIA => ['id' => 'ownerId'],
                BrowserListFieldKey::FIELDS => ['id'],
            ],
        ],
    ];

    private const array PRESENCES = [BrowserSourceKey::TYPE => BrowserSourceType::RT, BrowserSourceKey::KEY => 'presences'];

    private const array GUARDIANS = [BrowserSourceKey::TYPE => BrowserSourceType::DB, BrowserSourceKey::KEY => 'guardians'];
}

abstract class TopologyBrowserAnchorFieldRuntimeAnchorHilos extends HilosFacade
{
    public const array BROWSER_LISTS = [
        TopologyBrowserAnchorFieldRuntimeAnchorList::LIST => TopologyBrowserAnchorFieldRuntimeAnchorList::class,
    ];
}

/** VIA reads an anchor field the anchor's FIELDS leave out, so the anchor fragment never holds it. */
final class TopologyBrowserAnchorFieldUnprojectedList
{
    public const string LIST = 'browser_anchor_field_unprojected_list';

    public const array BROWSER = [
        BrowserListConfigKey::SOURCES => [self::OWNERS, self::GUARDIANS],
        BrowserListConfigKey::ITEMS => [
            [
                BrowserListFieldKey::SOURCE => self::OWNERS,
                BrowserListFieldKey::ITEM_KEY => 'id',
                BrowserListFieldKey::FIELDS => ['id'],
            ],
            [
                BrowserListFieldKey::SOURCE => self::GUARDIANS,
                BrowserListFieldKey::VIA => ['id' => 'ownerId'],
                BrowserListFieldKey::FIELDS => ['id'],
            ],
        ],
    ];

    private const array OWNERS = [BrowserSourceKey::TYPE => BrowserSourceType::DB, BrowserSourceKey::KEY => 'owners'];

    private const array GUARDIANS = [BrowserSourceKey::TYPE => BrowserSourceType::DB, BrowserSourceKey::KEY => 'guardians'];
}

abstract class TopologyBrowserAnchorFieldUnprojectedHilos extends HilosFacade
{
    public const array BROWSER_LISTS = [
        TopologyBrowserAnchorFieldUnprojectedList::LIST => TopologyBrowserAnchorFieldUnprojectedList::class,
    ];
}

final class TopologyBrowserMountedHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyBrowserUnmountedPage::PAGE => TopologyBrowserUnmountedPage::class,
    ];

    public const array BROWSER_TABLES = [
        TopologyBrowserUnmountedTable::TABLE => TopologyBrowserUnmountedTable::class,
    ];

    /**
     * Creates a DB context mounting the collections the fixtures name.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyMountedDbContext();
    }
}

/**
 * Page catalog fixture with two defects: an entry with no caption, and one whose parent is a key
 * the merged catalog does not carry.
 */
final class TopologyPageCatalogBrokenCatalog implements PageCatalogProviderInterface
{
    public const string NO_LABEL = 'broken_no_label';

    public const string LOST_PARENT = 'broken_lost_parent';

    public const string NO_LEAD = 'broken_no_lead';

    /**
     * @return array<string, array<string, mixed>> Pages of the broken fixture
     */
    public static function pages(): array
    {
        return [
            self::NO_LABEL => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => '',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'An entry nobody can name.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            ],
            self::LOST_PARENT => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Orphan',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'An entry hanging off nothing.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => 'no_such_page',
            ],
            self::NO_LEAD => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Mute',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            ],
        ];
    }

    /**
     * @return list<array{title: string, description: string, items: list<string>}> No sections
     */
    public static function dashboardSections(): array
    {
        return [];
    }
}

final class TopologyPageCatalogBrokenHilos extends HilosFacade
{
    protected const string PAGE_CATALOG = TopologyPageCatalogBrokenCatalog::class;

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

/**
 * Page catalog fixture whose two entries name each other as parent, so neither reaches the root.
 */
final class TopologyPageCatalogCycleCatalog implements PageCatalogProviderInterface
{
    public const string LEFT = 'cycle_left';

    public const string RIGHT = 'cycle_right';

    /**
     * @return array<string, array<string, mixed>> Pages of the cyclic fixture
     */
    public static function pages(): array
    {
        return [
            self::LEFT => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Left',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Parent of the right one.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => self::RIGHT,
            ],
            self::RIGHT => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Right',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Parent of the left one.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => self::LEFT,
            ],
        ];
    }

    /**
     * @return list<array{title: string, description: string, items: list<string>}> No sections
     */
    public static function dashboardSections(): array
    {
        return [];
    }
}

final class TopologyPageCatalogCycleHilos extends HilosFacade
{
    protected const string PAGE_CATALOG = TopologyPageCatalogCycleCatalog::class;

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

/**
 * Supplies ordinary identity defaults while preserving each fixture's malformed values.
 */
abstract class TopologyPageCatalogHeadCatalog implements PageCatalogProviderInterface
{
    protected const array ENTRIES = [];

    /**
     * @return array<string, mixed> Immutable fixture entries with default identity fields
     */
    public static function pages(): array
    {
        $pages = static::ENTRIES;
        foreach ($pages as $page => $entry) {
            if (is_array($entry)) {
                $pages[$page] = $entry + [
                    PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Fixture page',
                    PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A catalog validation fixture.',
                    PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
                ];
            }
        }

        return $pages;
    }

    /**
     * @return list<array{title: string, description: string, items: list<string>}> No additional dashboard sections
     */
    public static function dashboardSections(): array
    {
        return [];
    }
}

final class TopologyPageCatalogHeadTypesCatalog extends TopologyPageCatalogHeadCatalog
{
    protected const array ENTRIES = [
        'breadcrumb_null' => [PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => null],
        'breadcrumb_bool' => [PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => false],
        'breadcrumb_int' => [PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 1],
        'breadcrumb_array' => [PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => []],
        'entity_null' => [PageCatalogConstants::CATALOG_ENTRY_ENTITY => null],
        'entity_zero' => [PageCatalogConstants::CATALOG_ENTRY_ENTITY => 0],
        'entity_one' => [PageCatalogConstants::CATALOG_ENTRY_ENTITY => 1],
        'entity_float' => [PageCatalogConstants::CATALOG_ENTRY_ENTITY => 0.0],
        'entity_string' => [PageCatalogConstants::CATALOG_ENTRY_ENTITY => 'true'],
        'entity_array' => [PageCatalogConstants::CATALOG_ENTRY_ENTITY => []],
        'head_null' => [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => null],
        'head_zero' => [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => 0],
        'head_one' => [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => 1],
        'head_float' => [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => 0.0],
        'head_string' => [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => 'false'],
        'head_array' => [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => []],
    ];
}

final class TopologyPageCatalogHeadPlacementCatalog extends TopologyPageCatalogHeadCatalog
{
    protected const array ENTRIES = [
        HilosPageConstants::HILOS_DASHBOARD => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => null,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_PROFILE => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => null,
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_PROFILE_SIGN_IN => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_PROFILE,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        HilosPageConstants::HILOS_LOGS => [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
        'outside_entity' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => null,
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        'outside_child' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'outside_entity',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        'ordinary_tab' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_I18N,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        'ordinary_nested_tab' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'ordinary_tab',
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        'adopted_tab' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_LOGS,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
    ];
}

final class TopologyPageCatalogHeadBlankTabsCatalog extends TopologyPageCatalogHeadCatalog
{
    protected const array ENTRIES = [
        'enabled_section' => [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
        'empty_tab' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'enabled_section',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
        ],
        'empty_grandchild' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'empty_tab',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
        ],
        'enabled_entity' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'empty_tab',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        'empty_entity_tab' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'enabled_entity',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
        ],
        HilosPageConstants::HILOS_PROFILE => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => null,
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        'empty_profile_tab' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_PROFILE,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
        ],
        'empty_profile_grandchild' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'empty_profile_tab',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
        ],
        'profile_entity' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'empty_profile_tab',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        'empty_profile_entity_tab' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'profile_entity',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
        ],
    ];
}

/** Valid profile owners, project extension and a disabled nested entity boundary. */
final class TopologyProfilePageHeadCatalog extends TopologyPageCatalogHeadCatalog
{
    protected const array ENTRIES = [
        HilosPageConstants::HILOS_PROFILE => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => null,
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Profile',
        ],
        'project_profile_example' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_PROFILE,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Project section',
        ],
        'profile_entity' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'project_profile_example',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        'profile_entity_tab' => [PageCatalogConstants::CATALOG_ENTRY_PARENT => 'profile_entity'],
        'profile_disabled_entity' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'profile_entity_tab',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => false,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
        ],
        'profile_disabled_entity_tab' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'profile_disabled_entity',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
        ],
    ];
}

final class TopologyPageCatalogHeadValidCatalog extends TopologyPageCatalogHeadCatalog
{
    protected const array ENTRIES = [
        HilosPageConstants::HILOS_DASHBOARD => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => null,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
        ],
        'enabled_section' => [
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => false,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        'ordinary_tab' => [PageCatalogConstants::CATALOG_ENTRY_PARENT => 'enabled_section'],
        'nested_tab' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'ordinary_tab',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Nested tab',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => false,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => false,
        ],
        'disabled_entity' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'ordinary_tab',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => false,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
        ],
        'disabled_entity_tab' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'disabled_entity',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
        ],
        'disabled_nested_tab' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'disabled_entity_tab',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
        ],
        'plain_section' => [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => false],
        'plain_tab' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'plain_section',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
        ],
        'enabled_entity' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'nested_tab',
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
        ],
        'enabled_entity_tab' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'enabled_entity',
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Names',
        ],
    ];
}

final class TopologyPageCatalogHeadMalformedCatalog extends TopologyPageCatalogHeadCatalog
{
    protected const array ENTRIES = [
        'head_before_malformed' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'malformed_entry',
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        'malformed_entry' => 17,
        'head_before_parent' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'malformed_parent',
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        'malformed_parent' => [PageCatalogConstants::CATALOG_ENTRY_PARENT => [HilosPageConstants::HILOS_DASHBOARD]],
        'head_before_type' => [
            PageCatalogConstants::CATALOG_ENTRY_PARENT => 'malformed_type',
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ],
        'malformed_type' => [PageCatalogConstants::CATALOG_ENTRY_ENTITY => []],
    ];
}

abstract class TopologyPageCatalogHeadHilos extends HilosFacade
{
    /**
     * @return HilosDbContext No-op context for catalog fixtures
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPageCatalogHeadTypesHilos extends TopologyPageCatalogHeadHilos
{
    protected const string PAGE_CATALOG = TopologyPageCatalogHeadTypesCatalog::class;
}

final class TopologyPageCatalogHeadPlacementHilos extends TopologyPageCatalogHeadHilos
{
    protected const string PAGE_CATALOG = TopologyPageCatalogHeadPlacementCatalog::class;
}

final class TopologyPageCatalogHeadBlankTabsHilos extends TopologyPageCatalogHeadHilos
{
    protected const string PAGE_CATALOG = TopologyPageCatalogHeadBlankTabsCatalog::class;
}

final class TopologyPageCatalogHeadValidHilos extends TopologyPageCatalogHeadHilos
{
    protected const string PAGE_CATALOG = TopologyPageCatalogHeadValidCatalog::class;
}

final class TopologyProfilePageHeadHilos extends TopologyPageCatalogHeadHilos
{
    protected const string PAGE_CATALOG = TopologyProfilePageHeadCatalog::class;
}

final class TopologyPageCatalogHeadMalformedHilos extends TopologyPageCatalogHeadHilos
{
    protected const string PAGE_CATALOG = TopologyPageCatalogHeadMalformedCatalog::class;
}

/**
 * Page catalog fixture whose dashboard section lists a page that carries no entry.
 */
final class TopologyPageCatalogSectionCatalog implements PageCatalogProviderInterface
{
    /**
     * @return array<string, array<string, mixed>> No pages
     */
    public static function pages(): array
    {
        return [];
    }

    /**
     * @return list<array{title: string, description: string, items: list<string>}> One broken section
     */
    public static function dashboardSections(): array
    {
        return [
            [
                PageCatalogConstants::SECTION_TITLE => 'Nowhere',
                PageCatalogConstants::SECTION_DESCRIPTION => 'A card pointing at a page nobody declared.',
                PageCatalogConstants::SECTION_ITEMS => ['no_such_page'],
            ],
            [
                PageCatalogConstants::SECTION_TITLE => '',
                PageCatalogConstants::SECTION_DESCRIPTION => '',
                PageCatalogConstants::SECTION_ITEMS => [HilosPageConstants::HILOS_USERS],
            ],
        ];
    }
}

final class TopologyPageCatalogSectionHilos extends HilosFacade
{
    protected const string PAGE_CATALOG = TopologyPageCatalogSectionCatalog::class;

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPageCatalogNotAProviderHilos extends HilosFacade
{
    protected const string PAGE_CATALOG = TopologyTestDbContext::class;

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPerInstancePage extends AbstractPage
{
    public const string PAGE = 'per_instance_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::PARAM,
        PageAgentIndexKey::PARAM => 'entityId',
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => 'valid_agent',
    ];
}

final class TopologyPageNodeAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'topology_page_node_agent';
}

final class TopologyPageNodeAgentDaemon extends TopologyTestAgentDaemon
{
    public const string AGENT_TYPE = TopologyPageNodeAgent::AGENT_TYPE;
}

class TopologyNodeAddressedPage extends AbstractPage
{
    public const string PAGE = 'topology_node_addressed_page';

    public const string SUBSCRIPTION_AGENT_TYPE = TopologyPageNodeAgent::AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::NODE_PARAM,
        PageAgentIndexKey::PARAM => 'nodeId',
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => TopologyValidAgent::AGENT_TYPE,
    ];
}

final class TopologyNodeAddressedWrongOwnerPage extends TopologyNodeAddressedPage
{
    public const string PAGE = 'topology_node_addressed_wrong_owner_page';

    public const string SUBSCRIPTION_AGENT_TYPE = TopologyValidAgent::AGENT_TYPE;
}

final class TopologyNodeAddressedWrongFallbackPage extends TopologyNodeAddressedPage
{
    public const string PAGE = 'topology_node_addressed_wrong_fallback_page';

    public const array SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::NODE_PARAM,
        PageAgentIndexKey::PARAM => 'nodeId',
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => TopologyPageNodeAgent::AGENT_TYPE,
    ];
}

final class TopologyNodeAddressedMissingParamPage extends TopologyNodeAddressedPage
{
    public const string PAGE = 'topology_node_addressed_missing_param_page';

    public const array SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::NODE_PARAM,
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => TopologyValidAgent::AGENT_TYPE,
    ];
}

final class TopologyNodeAddressedParamPage extends TopologyNodeAddressedPage
{
    public const string PAGE = 'topology_node_addressed_param_page';

    public const array SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::PARAM,
        PageAgentIndexKey::PARAM => 'nodeId',
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => TopologyValidAgent::AGENT_TYPE,
    ];
}

final class TopologyNodeAddressedSessionUserPage extends TopologyNodeAddressedPage
{
    public const string PAGE = 'topology_node_addressed_session_user_page';

    public const PageAccessLevel ACCESS_LEVEL = PageAccessLevel::AUTHENTICATED;

    public const array SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::SESSION_USER,
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => TopologyValidAgent::AGENT_TYPE,
    ];
}

class TopologyNodeAddressedPageHilos extends HilosFacade
{
    public const array PAGES = [TopologyNodeAddressedPage::PAGE => TopologyNodeAddressedPage::class];

    public const array AGENTS = [
        TopologyPageNodeAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyPageNodeAgent::class,
            AgentRegistryKey::DAEMON => TopologyPageNodeAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
        ],
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyNodeAddressedWrongOwnerHilos extends TopologyNodeAddressedPageHilos
{
    public const array PAGES = [TopologyNodeAddressedWrongOwnerPage::PAGE => TopologyNodeAddressedWrongOwnerPage::class];
}

final class TopologyNodeAddressedWrongFallbackHilos extends TopologyNodeAddressedPageHilos
{
    public const array PAGES = [TopologyNodeAddressedWrongFallbackPage::PAGE => TopologyNodeAddressedWrongFallbackPage::class];
}

final class TopologyNodeAddressedMissingParamHilos extends TopologyNodeAddressedPageHilos
{
    public const array PAGES = [TopologyNodeAddressedMissingParamPage::PAGE => TopologyNodeAddressedMissingParamPage::class];
}

final class TopologyNodeAddressedParamHilos extends TopologyNodeAddressedPageHilos
{
    public const array PAGES = [TopologyNodeAddressedParamPage::PAGE => TopologyNodeAddressedParamPage::class];
}

final class TopologyNodeAddressedSessionUserHilos extends TopologyNodeAddressedPageHilos
{
    public const array PAGES = [
        TopologyNodeAddressedSessionUserPage::PAGE => TopologyNodeAddressedSessionUserPage::class,
    ];
}

class TopologyPublicIdentityPage extends AbstractPage
{
    public const string PAGE = 'topology_public_identity_page';

    public const string SUBSCRIPTION_AGENT_TYPE = TopologyPageNodeAgent::AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::SESSION_USER_OR_GUEST,
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => TopologyValidAgent::AGENT_TYPE,
    ];
}

final class TopologyPrivateIdentityPage extends TopologyPublicIdentityPage
{
    public const PageAccessLevel ACCESS_LEVEL = PageAccessLevel::AUTHENTICATED;
}

final class TopologyPublicIdentityHilos extends TopologyNodeAddressedPageHilos
{
    public const array PAGES = [TopologyPublicIdentityPage::PAGE => TopologyPublicIdentityPage::class];

    public const array AGENTS = [
        TopologyPageNodeAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyPageNodeAgent::class,
            AgentRegistryKey::DAEMON => TopologyPageNodeAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        TopologyValidAgent::AGENT_TYPE => parent::AGENTS[TopologyValidAgent::AGENT_TYPE],
    ];
}

final class TopologyPerInstanceMissingParamPage extends AbstractPage
{
    public const string PAGE = 'per_instance_missing_param_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::PARAM,
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => 'valid_agent',
    ];
}

final class TopologyPerInstanceUnknownFallbackPage extends AbstractPage
{
    public const string PAGE = 'per_instance_unknown_fallback_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const array SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::PARAM,
        PageAgentIndexKey::PARAM => 'entityId',
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => 'unregistered_agent',
    ];
}

final class TopologyPerInstancePublicSessionUserPage extends AbstractPage
{
    public const string PAGE = 'per_instance_public_session_user_page';

    public const string SUBSCRIPTION_AGENT_TYPE = TopologyPageNodeAgent::AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::SESSION_USER,
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => TopologyValidAgent::AGENT_TYPE,
    ];
}

final class TopologyPerInstanceSessionUserPage extends AbstractPage
{
    public const string PAGE = 'per_instance_session_user_page';

    public const string SUBSCRIPTION_AGENT_TYPE = TopologyPageNodeAgent::AGENT_TYPE;

    public const PageAccessLevel ACCESS_LEVEL = PageAccessLevel::AUTHENTICATED;

    public const array SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::SESSION_USER,
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => TopologyValidAgent::AGENT_TYPE,
    ];
}

final class TopologyPerInstanceSessionUserWithoutOwnerPage extends AbstractPage
{
    public const string PAGE = TopologyPerInstanceSessionUserPage::PAGE;

    public const string SUBSCRIPTION_AGENT_TYPE = '';

    public const PageAccessLevel ACCESS_LEVEL = TopologyPerInstanceSessionUserPage::ACCESS_LEVEL;

    public const array SUBSCRIPTION_AGENT_INDEX = TopologyPerInstanceSessionUserPage::SUBSCRIPTION_AGENT_INDEX;
}

final class TopologySharedAgentProfilePage extends AbstractHilosProfileDataPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = TopologyValidAgent::AGENT_TYPE;
}

final class TopologySharedAgentProfileHilos extends TopologyNodeAddressedPageHilos
{
    public const array PAGES = [TopologySharedAgentProfilePage::PAGE => TopologySharedAgentProfilePage::class];

    public const array AGENTS = [TopologyValidAgent::AGENT_TYPE => parent::AGENTS[TopologyValidAgent::AGENT_TYPE]];
}

final class TopologyPerInstancePageHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyPerInstancePage::PAGE => TopologyPerInstancePage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPerInstanceSessionUserHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyPerInstanceSessionUserPage::PAGE => TopologyPerInstanceSessionUserPage::class,
    ];

    public const array AGENTS = TopologyPublicIdentityHilos::AGENTS;

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPerInstanceSessionUserWithoutOwnerHilos extends TopologyNodeAddressedPageHilos
{
    public const array PAGES = [
        TopologyPerInstanceSessionUserWithoutOwnerPage::PAGE => TopologyPerInstanceSessionUserWithoutOwnerPage::class,
    ];

    public const array AGENTS = TopologyPerInstanceSessionUserHilos::AGENTS;
}

final class TopologyPerInstanceMissingParamHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyPerInstanceMissingParamPage::PAGE => TopologyPerInstanceMissingParamPage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPerInstanceUnknownFallbackHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyPerInstanceUnknownFallbackPage::PAGE => TopologyPerInstanceUnknownFallbackPage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyPerInstancePublicSessionUserHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyPerInstancePublicSessionUserPage::PAGE => TopologyPerInstancePublicSessionUserPage::class,
    ];

    public const array AGENTS = TopologyPerInstanceSessionUserHilos::AGENTS;

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyIndexedOwnerEmptyIndexPage extends AbstractPage
{
    public const string PAGE = 'indexed_owner_empty_index_page';

    public const string SUBSCRIPTION_AGENT_TYPE = TopologyIndexedFactoryAgent::AGENT_TYPE;
}

final class TopologyIndexedOwnerParamPage extends AbstractPage
{
    public const string PAGE = 'indexed_owner_param_page';

    public const string SUBSCRIPTION_AGENT_TYPE = TopologyIndexedFactoryAgent::AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::PARAM,
        PageAgentIndexKey::PARAM => 'entityId',
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => TopologyValidAgent::AGENT_TYPE,
    ];
}

final class TopologySingletonEmptyIndexPage extends AbstractPage
{
    public const string PAGE = 'singleton_empty_index_page';

    public const string SUBSCRIPTION_AGENT_TYPE = TopologyValidAgent::AGENT_TYPE;
}

final class TopologyBrokenAgentEntryPage extends AbstractPage
{
    public const string PAGE = 'broken_agent_entry_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'broken_agent';
}

class TopologyIndexedOwnerPageHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyIndexedFactoryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyIndexedFactoryAgent::class,
            AgentRegistryKey::DAEMON => TopologyIndexedFactoryAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyIndexedOwnerEmptyIndexHilos extends TopologyIndexedOwnerPageHilos
{
    public const array PAGES = [
        TopologyIndexedOwnerEmptyIndexPage::PAGE => TopologyIndexedOwnerEmptyIndexPage::class,
    ];
}

final class TopologyIndexedOwnerParamHilos extends TopologyIndexedOwnerPageHilos
{
    public const array PAGES = [
        TopologyIndexedOwnerParamPage::PAGE => TopologyIndexedOwnerParamPage::class,
    ];
}

final class TopologyIndexedIndexAggregatedHilos extends TopologyIndexedOwnerPageHilos
{
    public const array PAGES = [
        TopologyIndexedOwnerEmptyIndexPage::PAGE => TopologyIndexedOwnerEmptyIndexPage::class,
        TopologyPerInstanceUnknownFallbackPage::PAGE => TopologyPerInstanceUnknownFallbackPage::class,
    ];
}

final class TopologySingletonEmptyIndexHilos extends HilosFacade
{
    public const array PAGES = [
        TopologySingletonEmptyIndexPage::PAGE => TopologySingletonEmptyIndexPage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyMalformedPageAndAgentHilos extends HilosFacade
{
    public const array PAGES = [
        'not_page' => TopologyTestDbContext::class,
        TopologyBrokenAgentEntryPage::PAGE => TopologyBrokenAgentEntryPage::class,
    ];

    public const array AGENTS = [
        'broken_agent' => 'not-an-array',
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyIndexedOwnerGroup extends AbstractGroup
{
    public const string GROUP = 'indexed_owner_group';

    public const string SUBSCRIPTION_AGENT_TYPE = TopologyIndexedFactoryAgent::AGENT_TYPE;
}

final class TopologyIndexedOwnerGroupHilos extends HilosFacade
{
    public const array GROUPS = [
        TopologyIndexedOwnerGroup::GROUP => TopologyIndexedOwnerGroup::class,
    ];

    public const array AGENTS = [
        TopologyIndexedFactoryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyIndexedFactoryAgent::class,
            AgentRegistryKey::DAEMON => TopologyIndexedFactoryAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologySingletonGroup extends AbstractGroup
{
    public const string GROUP = 'singleton_group';

    public const string SUBSCRIPTION_AGENT_TYPE = TopologyValidAgent::AGENT_TYPE;
}

final class TopologyEmptyOwnerGroup extends AbstractGroup
{
    public const string GROUP = 'empty_owner_group';
}

final class TopologyBrokenRegistryGroup extends AbstractGroup
{
    public const string GROUP = 'broken_registry_group';

    public const string SUBSCRIPTION_AGENT_TYPE = 'broken_agent';
}

final class TopologyMissingRegistryGroup extends AbstractGroup
{
    public const string GROUP = 'missing_registry_group';

    public const string SUBSCRIPTION_AGENT_TYPE = 'missing_agent';
}

final class TopologySingletonGroupHilos extends HilosFacade
{
    public const array GROUPS = [
        TopologySingletonGroup::GROUP => TopologySingletonGroup::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyIndexedGroupAggregatedHilos extends HilosFacade
{
    public const array GROUPS = [
        TopologyIndexedOwnerGroup::GROUP => TopologyIndexedOwnerGroup::class,
        TopologyEmptyOwnerGroup::GROUP => TopologyEmptyOwnerGroup::class,
    ];

    public const array AGENTS = [
        TopologyIndexedFactoryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyIndexedFactoryAgent::class,
            AgentRegistryKey::DAEMON => TopologyIndexedFactoryAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyMalformedGroupHilos extends HilosFacade
{
    public const string MISSING_GROUP_CLASS = 'Hilos\\Tests\\Unit\\TopologyGroupClassThatDoesNotExist';

    public const array GROUPS = [
        'not_group' => TopologyTestDbContext::class,
        'missing_group' => self::MISSING_GROUP_CLASS,
    ];

    public const array AGENTS = [
        TopologyIndexedFactoryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyIndexedFactoryAgent::class,
            AgentRegistryKey::DAEMON => TopologyIndexedFactoryAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyBrokenRegistryGroupHilos extends HilosFacade
{
    public const array GROUPS = [
        TopologyBrokenRegistryGroup::GROUP => TopologyBrokenRegistryGroup::class,
    ];

    public const array AGENTS = [
        TopologyBrokenRegistryGroup::SUBSCRIPTION_AGENT_TYPE => 'not-an-array',
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyMissingRegistryGroupHilos extends HilosFacade
{
    public const array GROUPS = [
        TopologyMissingRegistryGroup::GROUP => TopologyMissingRegistryGroup::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyThrottleParkingAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'throttle_parking_agent';

    public const string PARKED_ACTION = 'throttle_parked_action';

    public const array AGENT_ACTIONS = [
        self::PARKED_ACTION => TopologyTestActionPayloadDTO::class,
    ];

    public const array THROTTLED_ACTIONS = [
        self::PARKED_ACTION,
    ];
}

final class TopologyThrottleVerdictAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'throttle_verdict_agent';

    public const string PARKED_ACTION = 'throttle_verdict_parked_action';

    public const array AGENT_ACTIONS = [
        self::PARKED_ACTION => TopologyTestActionPayloadDTO::class,
    ];

    public const array THROTTLED_ACTIONS = [
        self::PARKED_ACTION,
    ];

    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT => ThrottleVerdictSignalData::class,
    ];
}

final class TopologyThrottleUntypedVerdictAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'throttle_untyped_verdict_agent';

    public const string PARKED_ACTION = 'throttle_untyped_parked_action';

    public const array AGENT_ACTIONS = [
        self::PARKED_ACTION => TopologyTestActionPayloadDTO::class,
    ];

    public const array THROTTLED_ACTIONS = [
        self::PARKED_ACTION,
    ];

    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT,
    ];
}

final class TopologyThrottleIndexedAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'throttle_indexed_agent';

    public const string PARKED_ACTION = 'throttle_indexed_parked_action';

    public const array AGENT_ACTIONS = [
        self::PARKED_ACTION => TopologyTestActionPayloadDTO::class,
    ];

    public const array THROTTLED_ACTIONS = [
        self::PARKED_ACTION,
    ];

    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT => [
            AgentSignalConfigKey::DTO => ThrottleVerdictSignalData::class,
        ],
    ];
}

final class TopologyThrottlePage extends AbstractPage
{
    public const string PAGE = 'throttle_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const string PARKED_ACTION = 'throttle_page_parked_action';

    public const array ACTIONS = [
        self::PARKED_ACTION => TopologyTestActionPayloadDTO::class,
    ];

    public const array THROTTLED_ACTIONS = [
        self::PARKED_ACTION,
    ];
}

final class TopologyThrottleNoVerdictHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyThrottleParkingAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleParkingAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleParkingAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyThrottlePageHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyThrottlePage::PAGE => TopologyThrottlePage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyThrottleVerdictElsewhereHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyThrottleParkingAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleParkingAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleParkingAgentDaemon::class,
        ],
        TopologyThrottleVerdictAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleVerdictAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleVerdictAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyThrottleUntypedVerdictHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyThrottleUntypedVerdictAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleUntypedVerdictAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleUntypedVerdictAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyThrottleIndexedHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyThrottleIndexedAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleIndexedAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleIndexedAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyThrottleVerdictHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyThrottleVerdictAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleVerdictAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleVerdictAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyFullDbOwnerAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'full_db_owner_agent';

    public const array OWNS_DB = [
        'shared_users' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologySecondFullDbOwnerAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'second_full_db_owner_agent';

    public const array OWNS_DB = [
        'shared_users' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologyNarrowDbCoOwnerAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'narrow_db_co_owner_agent';

    public const array OWNS_DB = [
        'shared_users' => [TruthSourceOperation::Add, TruthSourceOperation::Update],
    ];
}

final class TopologyFullRtOwnerAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'full_rt_owner_agent';

    public const array OWNS_RT = [
        'worker_statuses' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologyRtRowOwnerAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'rt_row_owner_agent';

    public const array OWNS_RT_ROWS = [
        'worker_statuses' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologySecondRtRowOwnerAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'second_rt_row_owner_agent';

    public const array OWNS_RT_ROWS = [
        'worker_statuses' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologyReadingItsOwnClaimAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'reading_its_own_claim_agent';

    public const array OWNS_DB = [
        'shared_users' => TruthSourceOperation::BY_KIND,
    ];

    public const array READS_DB = [
        'shared_users',
    ];
}

final class TopologyComputedReadingItsOwnClaimAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = TopologyReadingItsOwnClaimAgent::AGENT_TYPE;
    public const array OWNS_DB = TopologyReadingItsOwnClaimAgent::OWNS_DB;

    /** @return list<string> Computed read colliding with the whole-collection claim */
    public static function readDbCollections(): array
    {
        return ['shared_users'];
    }
}

final class TopologyReadingItsOwnRowsAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'reading_its_own_rows_agent';

    public const array OWNS_RT_ROWS = [
        'worker_statuses' => TruthSourceOperation::BY_KIND,
    ];

    public const array READS_RT = [
        'worker_statuses',
    ];
}

final class TopologyReadingItsOwnSetAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'reading_its_own_set_agent';

    public const array OWNS_DB_SET = [
        'set_cut_rows' => TruthSourceOperation::BY_KIND,
    ];

    public const array READS_DB = [
        'set_cut_rows',
    ];
}

final class TopologyComputedReadingItsOwnSetAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = TopologyReadingItsOwnSetAgent::AGENT_TYPE;
    public const array OWNS_DB_SET = TopologyReadingItsOwnSetAgent::OWNS_DB_SET;

    /** @return list<string> Computed read colliding with the set claim */
    public static function readDbCollections(): array
    {
        return ['set_cut_rows'];
    }
}

final class TopologySetCutClaimAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'set_cut_claim_agent';

    public const array OWNS_DB_SET = [
        'set_cut_rows' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologyRtSetCutClaimAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'rt_set_cut_claim_agent';

    public const array OWNS_RT_SET = [
        'rt_set_cut_states' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologyRtUncutClaimAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'rt_uncut_claim_agent';

    public const array OWNS_RT_SET = [
        'rt_uncut_states' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologyReadingItsOwnRtSetAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'reading_its_own_rt_set_agent';

    public const array OWNS_RT_SET = [
        'rt_set_cut_states' => TruthSourceOperation::BY_KIND,
    ];

    public const array READS_RT = [
        'rt_set_cut_states',
    ];
}

final class TopologyFullRtSetOwnerAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'full_rt_set_owner_agent';

    public const array OWNS_RT_SET = [
        'shared_rt_states' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologySecondFullRtSetOwnerAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'second_full_rt_set_owner_agent';

    public const array OWNS_RT_SET = [
        'shared_rt_states' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologySetStandaloneClaimAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'set_standalone_claim_agent';

    public const array OWNS_DB_SET = [
        'standalone_rows' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologyOwningNothingAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'owning_nothing_agent';
}

final class TopologyFullSetOwnerAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'full_set_owner_agent';

    public const array OWNS_DB_SET = [
        'shared_users' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologySecondFullSetOwnerAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'second_full_set_owner_agent';

    public const array OWNS_DB_SET = [
        'shared_users' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologyBorrowedSetOwnerAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'borrowed_set_owner_agent';

    public const array OWNS_DB_SET = [
        'shared_users' => [TruthSourceOperation::Update, TruthSourceOperation::Remove],
    ];
}

final class TopologyDbRowOwnerAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'db_row_owner_agent';

    public const array OWNS_DB_ROWS = [
        'shared_users' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologyUnrecordedSharedDbOwnersHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullDbOwnerAgentDaemon::class,
        ],
        TopologySecondFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySecondFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologySecondFullDbOwnerAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyRecordedSharedDbOwnersHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullDbOwnerAgentDaemon::class,
        ],
        TopologySecondFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySecondFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologySecondFullDbOwnerAgentDaemon::class,
        ],
    ];

    public const array SHARED_DB_OWNERS = [
        'shared_users' => [
            SharedOwnersKey::OWNERS => [TopologyFullDbOwnerAgent::class, TopologySecondFullDbOwnerAgent::class],
            SharedOwnersKey::DEBT => 'intentional: a fixture pair that no leaf parts',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyUnrecordedSharedRtOwnersHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullRtOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullRtOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullRtOwnerAgentDaemon::class,
        ],
        TopologyRtRowOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRtRowOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyRtRowOwnerAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyRtRowOwnersHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyRtRowOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRtRowOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyRtRowOwnerAgentDaemon::class,
        ],
        TopologySecondRtRowOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySecondRtRowOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologySecondRtRowOwnerAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyNarrowDbCoOwnerHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullDbOwnerAgentDaemon::class,
        ],
        TopologyNarrowDbCoOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyNarrowDbCoOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyNarrowDbCoOwnerAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyStaleSharedOwnersHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullDbOwnerAgentDaemon::class,
        ],
        TopologyNarrowDbCoOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyNarrowDbCoOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyNarrowDbCoOwnerAgentDaemon::class,
        ],
    ];

    public const array SHARED_DB_OWNERS = [
        'shared_users' => [
            SharedOwnersKey::OWNERS => [TopologyFullDbOwnerAgent::class, TopologyNarrowDbCoOwnerAgent::class],
            SharedOwnersKey::DEBT => 'intentional: a fixture pair that no leaf parts',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyUnrecordedSharedSetOwnersHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullSetOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullSetOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullSetOwnerAgentDaemon::class,
        ],
        TopologySecondFullSetOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySecondFullSetOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologySecondFullSetOwnerAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyWholeAndSetOwnersHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullDbOwnerAgentDaemon::class,
        ],
        TopologyFullSetOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullSetOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullSetOwnerAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyBorrowedSetBesideFullOwnerHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullDbOwnerAgentDaemon::class,
        ],
        TopologyBorrowedSetOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyBorrowedSetOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyBorrowedSetOwnerAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologySetAndRowOwnersHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullSetOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullSetOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullSetOwnerAgentDaemon::class,
        ],
        TopologyDbRowOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDbRowOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbRowOwnerAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyRecordedSharedSetOwnersHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullSetOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullSetOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullSetOwnerAgentDaemon::class,
        ],
        TopologySecondFullSetOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySecondFullSetOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologySecondFullSetOwnerAgentDaemon::class,
        ],
    ];

    public const array SHARED_DB_OWNERS = [
        'shared_users' => [
            SharedOwnersKey::OWNERS => [TopologyFullSetOwnerAgent::class, TopologySecondFullSetOwnerAgent::class],
            SharedOwnersKey::DEBT => 'intentional: a fixture pair that no leaf parts',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyStaleSharedSetOwnersHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullSetOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullSetOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullSetOwnerAgentDaemon::class,
        ],
        TopologyBorrowedSetOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyBorrowedSetOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyBorrowedSetOwnerAgentDaemon::class,
        ],
    ];

    public const array SHARED_DB_OWNERS = [
        'shared_users' => [
            SharedOwnersKey::OWNERS => [TopologyFullSetOwnerAgent::class, TopologyBorrowedSetOwnerAgent::class],
            SharedOwnersKey::DEBT => 'intentional: a fixture pair that no leaf parts',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyUninvolvedOwnerRecordHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullDbOwnerAgentDaemon::class,
        ],
        TopologySecondFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySecondFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologySecondFullDbOwnerAgentDaemon::class,
        ],
        TopologyOwningNothingAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyOwningNothingAgent::class,
            AgentRegistryKey::DAEMON => TopologyOwningNothingAgentDaemon::class,
        ],
    ];

    public const array SHARED_DB_OWNERS = [
        'shared_users' => [
            SharedOwnersKey::OWNERS => [
                TopologyFullDbOwnerAgent::class,
                TopologySecondFullDbOwnerAgent::class,
                TopologyOwningNothingAgent::class,
            ],
            SharedOwnersKey::DEBT => 'intentional: a fixture pair that no leaf parts',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyLoneOwnerRecordHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullDbOwnerAgentDaemon::class,
        ],
        TopologySecondFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySecondFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologySecondFullDbOwnerAgentDaemon::class,
        ],
    ];

    public const array SHARED_DB_OWNERS = [
        'shared_users' => [
            SharedOwnersKey::OWNERS => [TopologyFullDbOwnerAgent::class],
            SharedOwnersKey::DEBT => 'intentional: a fixture pair that no leaf parts',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyUnregisteredOwnerRecordHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullDbOwnerAgentDaemon::class,
        ],
        TopologySecondFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySecondFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologySecondFullDbOwnerAgentDaemon::class,
        ],
    ];

    public const array SHARED_DB_OWNERS = [
        'shared_users' => [
            SharedOwnersKey::OWNERS => [
                TopologyFullDbOwnerAgent::class,
                TopologySecondFullDbOwnerAgent::class,
                TopologyOwningNothingAgent::class,
            ],
            SharedOwnersKey::DEBT => 'intentional: a fixture pair that no leaf parts',
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyDebtlessRecordHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullDbOwnerAgentDaemon::class,
        ],
        TopologySecondFullDbOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySecondFullDbOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologySecondFullDbOwnerAgentDaemon::class,
        ],
    ];

    public const array SHARED_DB_OWNERS = [
        'shared_users' => [
            SharedOwnersKey::OWNERS => [TopologyFullDbOwnerAgent::class, TopologySecondFullDbOwnerAgent::class],
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyReadingItsOwnClaimHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyReadingItsOwnClaimAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyReadingItsOwnClaimAgent::class,
            AgentRegistryKey::DAEMON => TopologyReadingItsOwnClaimAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

abstract class TopologyComputedReadingItsOwnClaimHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyComputedReadingItsOwnClaimAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyComputedReadingItsOwnClaimAgent::class,
            AgentRegistryKey::DAEMON => TopologyReadingItsOwnClaimAgentDaemon::class,
        ],
    ];
}

final class TopologyReadingItsOwnRowsHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyReadingItsOwnRowsAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyReadingItsOwnRowsAgent::class,
            AgentRegistryKey::DAEMON => TopologyReadingItsOwnRowsAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyReadingItsOwnSetHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyReadingItsOwnSetAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyReadingItsOwnSetAgent::class,
            AgentRegistryKey::DAEMON => TopologyReadingItsOwnSetAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

abstract class TopologyComputedReadingItsOwnSetHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyComputedReadingItsOwnSetAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyComputedReadingItsOwnSetAgent::class,
            AgentRegistryKey::DAEMON => TopologyReadingItsOwnSetAgentDaemon::class,
        ],
    ];
}

final class TopologySetCutClaimHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologySetCutClaimAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySetCutClaimAgent::class,
            AgentRegistryKey::DAEMON => TopologySetCutClaimAgentDaemon::class,
        ],
    ];

    /**
     * Creates a DB context mounting the tables the set claims are held against.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologySetClaimDbContext();
    }
}

final class TopologyRtSetCutClaimHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyRtSetCutClaimAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRtSetCutClaimAgent::class,
            AgentRegistryKey::DAEMON => TopologyRtSetCutClaimAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyRtUncutClaimHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyRtUncutClaimAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRtUncutClaimAgent::class,
            AgentRegistryKey::DAEMON => TopologyRtUncutClaimAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyReadingItsOwnRtSetHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyReadingItsOwnRtSetAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyReadingItsOwnRtSetAgent::class,
            AgentRegistryKey::DAEMON => TopologyReadingItsOwnRtSetAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyUnrecordedSharedRtSetOwnersHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyFullRtSetOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyFullRtSetOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologyFullRtSetOwnerAgentDaemon::class,
        ],
        TopologySecondFullRtSetOwnerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySecondFullRtSetOwnerAgent::class,
            AgentRegistryKey::DAEMON => TopologySecondFullRtSetOwnerAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologySetStandaloneClaimHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologySetStandaloneClaimAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySetStandaloneClaimAgent::class,
            AgentRegistryKey::DAEMON => TopologySetStandaloneClaimAgentDaemon::class,
        ],
    ];

    /**
     * Creates a DB context mounting the tables the set claims are held against.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologySetClaimDbContext();
    }
}

/**
 * Entity fixture of a parent floor: its own set hangs on the owner by a soft reference.
 */
final class TopologySetTreeParentEntity extends Entity
{
    public const string _table = 'topology_set_tree_parent';
    public const string _primary = 'id';
    public const array _columns = ['id', 'owner_id'];
    public const array _types = ['id' => 'integer', 'owner_id' => 'integer'];
    public const string _setVia = 'owner_id';
    public const bool _setRoot = true;

    public ?int $id = null;
    public ?int $owner_id = null;
}

final class TopologySetTreeParentObject extends Object_
{
    public const string ENTITY_CLASS = TopologySetTreeParentEntity::class;
}

final class TopologySetTreeParentObjects extends Objects
{
    public const string OBJECT_CLASS = TopologySetTreeParentObject::class;
    public const string COLLECTION_KEY = 'set_tree_parents';
}

/**
 * Entity fixture of a child floor hung on the parent by a foreign key: its set climbs through the parent.
 */
final class TopologySetTreeChildEntity extends Entity
{
    public const string _table = 'topology_set_tree_child';
    public const string _primary = 'id';
    public const array _columns = ['id', 'parent_id'];
    public const array _types = ['id' => 'integer', 'parent_id' => 'integer'];
    public const array _foreign = ['parent_id' => TopologySetTreeParentEntity::_table];
    public const string _setVia = 'parent_id';
    public const bool _setRoot = false;

    public ?int $id = null;
    public ?int $parent_id = null;
}

final class TopologySetTreeChildObject extends Object_
{
    public const string ENTITY_CLASS = TopologySetTreeChildEntity::class;
}

final class TopologySetTreeChildObjects extends Objects
{
    public const string OBJECT_CLASS = TopologySetTreeChildObject::class;
    public const string COLLECTION_KEY = 'set_tree_children';
}

/**
 * Entity fixture hung by a foreign key on a table the installation did not mount.
 */
final class TopologySetTreeStrayEntity extends Entity
{
    public const string _table = 'topology_set_tree_stray';
    public const string _primary = 'id';
    public const array _columns = ['id', 'elsewhere_id'];
    public const array _types = ['id' => 'integer', 'elsewhere_id' => 'integer'];
    public const array _foreign = ['elsewhere_id' => 'topology_set_tree_elsewhere'];
    public const string _setVia = 'elsewhere_id';
    public const bool _setRoot = false;

    public ?int $id = null;
    public ?int $elsewhere_id = null;
}

final class TopologySetTreeStrayObject extends Object_
{
    public const string ENTITY_CLASS = TopologySetTreeStrayEntity::class;
}

final class TopologySetTreeStrayObjects extends Objects
{
    public const string OBJECT_CLASS = TopologySetTreeStrayObject::class;
    public const string COLLECTION_KEY = 'set_tree_strays';
}

final class TopologySetTreeDbContext extends HilosDbContext
{
    /**
     * Mounts a two-floor set tree and a table hung on one that is not mounted.
     */
    public function configure(): void
    {
        $this->_objectCollections['set_tree_parents'] = TopologySetTreeParentObjects::initEmpty();
        $this->_objectCollections['set_tree_children'] = TopologySetTreeChildObjects::initEmpty();
        $this->_objectCollections['set_tree_strays'] = TopologySetTreeStrayObjects::initEmpty();
    }
}

final class TopologySetTreeBlindAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'set_tree_blind_agent';

    public const array OWNS_DB_SET = [
        'set_tree_children' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologySetTreeStrayAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'set_tree_stray_agent';

    public const array OWNS_DB_SET = [
        'set_tree_strays' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologySetTreeReadingAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'set_tree_reading_agent';

    public const array OWNS_DB_SET = [
        'set_tree_children' => TruthSourceOperation::BY_KIND,
    ];

    public const array READS_DB = [
        'set_tree_parents',
    ];
}

final class TopologySetTreeComputedReadingAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = TopologySetTreeReadingAgent::AGENT_TYPE;
    public const array OWNS_DB_SET = TopologySetTreeReadingAgent::OWNS_DB_SET;

    /** @return list<string> Computed parent read needed for the set-tree climb */
    public static function readDbCollections(): array
    {
        return ['set_tree_parents'];
    }
}

final class TopologySetTreeHoldingAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'set_tree_holding_agent';

    public const array OWNS_DB_SET = [
        'set_tree_children' => TruthSourceOperation::BY_KIND,
        'set_tree_parents' => TruthSourceOperation::BY_KIND,
    ];
}

final class TopologySetTreeRefusedHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologySetTreeBlindAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySetTreeBlindAgent::class,
            AgentRegistryKey::DAEMON => TopologySetTreeBlindAgentDaemon::class,
        ],
        TopologySetTreeStrayAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySetTreeStrayAgent::class,
            AgentRegistryKey::DAEMON => TopologySetTreeStrayAgentDaemon::class,
        ],
    ];

    /**
     * Creates a DB context mounting the set tree the claims are held against.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologySetTreeDbContext();
    }
}

final class TopologySetTreeReadingHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologySetTreeReadingAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySetTreeReadingAgent::class,
            AgentRegistryKey::DAEMON => TopologySetTreeReadingAgentDaemon::class,
        ],
    ];

    /**
     * Creates a DB context mounting the set tree the claim is held against.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologySetTreeDbContext();
    }
}

abstract class TopologySetTreeComputedReadingHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologySetTreeComputedReadingAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySetTreeComputedReadingAgent::class,
            AgentRegistryKey::DAEMON => TopologySetTreeReadingAgentDaemon::class,
        ],
    ];
}

final class TopologySetTreeHoldingHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologySetTreeHoldingAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologySetTreeHoldingAgent::class,
            AgentRegistryKey::DAEMON => TopologySetTreeHoldingAgentDaemon::class,
        ],
    ];

    /**
     * Creates a DB context mounting the set tree the claim is held against.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologySetTreeDbContext();
    }
}

/**
 * Action DTO fixture base for the secret-fields refusals: the payload plays no part in them.
 */
abstract class TopologySecretsTestActionDTO extends ActionPayloadDTO
{
    /**
     * Creates a no-op secret-fields fixture DTO.
     *
     * @param array<string, mixed> $data Payload data
     * @return static DTO instance
     */
    public static function fromArray(array $data): static
    {
        return new static();
    }

    /**
     * Returns the fixture action name.
     *
     * @return string Action name
     */
    public function getAction(): string
    {
        return static::class;
    }

    /**
     * Converts the DTO to array.
     *
     * @return array<string, mixed> Empty payload
     */
    public function toArray(): array
    {
        return [];
    }
}

/**
 * An action DTO that says nothing about which of its payload keys are secret.
 */
final class TopologyUndeclaredSecretsActionDTO extends TopologySecretsTestActionDTO
{
}

/**
 * An action DTO that maps its secret keys instead of listing them.
 */
final class TopologyMalformedSecretsActionDTO extends TopologySecretsTestActionDTO
{
    public const array SECRET_FIELDS = ['password' => 'password'];
}

/**
 * An action DTO that lists an empty payload key among its secrets.
 */
final class TopologyEmptyKeySecretsActionDTO extends TopologySecretsTestActionDTO
{
    public const array SECRET_FIELDS = ['code', ''];
}

final class TopologyUndeclaredSecretsPage extends AbstractPage
{
    public const string PAGE = 'undeclared_secrets_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const string UNDECLARED_ACTION = 'undeclared_secrets_action';

    public const array ACTIONS = [
        self::UNDECLARED_ACTION => TopologyUndeclaredSecretsActionDTO::class,
    ];
}

final class TopologyMalformedSecretsPage extends AbstractPage
{
    public const string PAGE = 'malformed_secrets_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const string MALFORMED_ACTION = 'malformed_secrets_action';

    public const string EMPTY_KEY_ACTION = 'empty_key_secrets_action';

    public const array ACTIONS = [
        self::MALFORMED_ACTION => TopologyMalformedSecretsActionDTO::class,
        self::EMPTY_KEY_ACTION => TopologyEmptyKeySecretsActionDTO::class,
    ];
}

final class TopologyUndeclaredSecretsAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'undeclared_secrets_agent';

    public const string UNDECLARED_ACTION = 'undeclared_secrets_agent_action';

    public const array AGENT_ACTIONS = [
        self::UNDECLARED_ACTION => TopologyUndeclaredSecretsActionDTO::class,
    ];
}

final class TopologyUndeclaredSecretsPageHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyUndeclaredSecretsPage::PAGE => TopologyUndeclaredSecretsPage::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyMalformedSecretsPageHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyMalformedSecretsPage::PAGE => TopologyMalformedSecretsPage::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyUndeclaredSecretsAgentHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyUndeclaredSecretsAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyUndeclaredSecretsAgent::class,
            AgentRegistryKey::DAEMON => TopologyUndeclaredSecretsAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyReadingActionsAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'reading_actions_agent';

    public const string OWN_ACTION = 'reading_actions_agent_own';

    public const string FOREIGN_ACTION = 'reading_actions_agent_elsewhere';

    public const array AGENT_ACTIONS = [
        self::OWN_ACTION => TopologyTestActionPayloadDTO::class,
    ];

    public const array READING_ACTIONS = ['', self::FOREIGN_ACTION];

    public const array FROZEN_EXIT_ACTIONS = ['', self::FOREIGN_ACTION];
}

final class TopologyReadingActionsAgentDaemon extends TopologyTestAgentDaemon
{
    public const string AGENT_TYPE = TopologyReadingActionsAgent::AGENT_TYPE;
}

final class TopologyReadingActionsAgentHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyReadingActionsAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyReadingActionsAgent::class,
            AgentRegistryKey::DAEMON => TopologyReadingActionsAgentDaemon::class,
        ],
    ];

    /**
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyReadingActionsPage extends AbstractPage
{
    public const string PAGE = 'reading_actions_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const string READ_ACTION = 'reading_actions_page_read';

    public const string WRITE_ACTION = 'reading_actions_page_write';

    public const PageAccessLevel ACCESS_LEVEL = PageAccessLevel::ADMIN;

    public const array ACTIONS = [
        self::READ_ACTION => TopologyTestActionPayloadDTO::class,
        self::WRITE_ACTION => TopologyTestActionPayloadDTO::class,
    ];

    public const array READING_ACTIONS = [
        self::READ_ACTION,
    ];
}

final class TopologyReadingActionsForeignPage extends AbstractPage
{
    public const string PAGE = 'reading_actions_foreign_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const string OWN_ACTION = 'reading_actions_foreign_page_own';

    public const string FOREIGN_ACTION = 'reading_actions_foreign_page_elsewhere';

    public const PageAccessLevel ACCESS_LEVEL = PageAccessLevel::ADMIN;

    public const array ACTIONS = [
        self::OWN_ACTION => TopologyTestActionPayloadDTO::class,
    ];

    public const array READING_ACTIONS = [
        '',
        self::FOREIGN_ACTION,
    ];
}

final class TopologyReadingActionsNotAdminPage extends AbstractPage
{
    public const string PAGE = 'reading_actions_not_admin_page';

    public const string SUBSCRIPTION_AGENT_TYPE = 'valid_agent';

    public const string READ_ACTION = 'reading_actions_not_admin_page_read';

    public const PageAccessLevel ACCESS_LEVEL = PageAccessLevel::AUTHENTICATED;

    public const array ACTIONS = [
        self::READ_ACTION => TopologyTestActionPayloadDTO::class,
    ];

    public const array READING_ACTIONS = [
        self::READ_ACTION,
    ];
}

final class TopologyReadingActionsHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyReadingActionsPage::PAGE => TopologyReadingActionsPage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyReadingActionsForeignHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyReadingActionsForeignPage::PAGE => TopologyReadingActionsForeignPage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyReadingActionsNotAdminHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyReadingActionsNotAdminPage::PAGE => TopologyReadingActionsNotAdminPage::class,
    ];

    public const array AGENTS = [
        TopologyValidAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyValidAgent::class,
            AgentRegistryKey::DAEMON => TopologyValidAgentDaemon::class,
        ],
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

class TopologyThrottleSecondHostAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'throttle_parking_agent';
    public const string THROTTLE_VERDICT_SIGNAL = HilosSignalConstants::STATUS_THROTTLE_VERDICT;
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::STATUS_THROTTLE_VERDICT => [
            AgentSignalConfigKey::DTO => ThrottleVerdictSignalData::class,
            AgentSignalConfigKey::INDEX_FIELD => ThrottleVerdictSignalData::agentIndex,
        ],
    ];
}

final class TopologyThrottleSecondHostPage extends AbstractPage
{
    public const string PAGE = 'second_throttle_host';
    public const string SUBSCRIPTION_AGENT_TYPE = TopologyThrottleSecondHostAgent::AGENT_TYPE;
    public const array SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::PARAM,
        PageAgentIndexKey::PARAM => 'id',
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => TopologyThrottleVerdictAgent::AGENT_TYPE,
    ];
    public const array ACTIONS = ['second_host_action' => TopologyTestActionPayloadDTO::class];
    public const array THROTTLED_ACTIONS = ['second_host_action'];
}

class TopologyThrottleTwoHostsHilos extends HilosFacade
{
    public const array PAGES = [TopologyThrottleSecondHostPage::PAGE => TopologyThrottleSecondHostPage::class];
    public const array AGENTS = [
        TopologyThrottleVerdictAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleVerdictAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleVerdictAgentDaemon::class,
        ],
        TopologyThrottleSecondHostAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleSecondHostAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleParkingAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];

    /** @return HilosDbContext Unconfigured context for metadata validation */
    protected static function createDb(): HilosDbContext
    {
        return new TopologyTestDbContext();
    }
}

final class TopologyThrottleEmptyNameAgent extends TopologyThrottleSecondHostAgent
{
    public const string THROTTLE_VERDICT_SIGNAL = '';
}

final class TopologyThrottleEmptyNameHilos extends TopologyThrottleTwoHostsHilos
{
    public const array AGENTS = [
        TopologyThrottleVerdictAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleVerdictAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleVerdictAgentDaemon::class,
        ],
        TopologyThrottleSecondHostAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleEmptyNameAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleParkingAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];
}

final class TopologyThrottleMissingOwnAgent extends TopologyThrottleSecondHostAgent
{
    public const array AGENT_SIGNALS = [];
}

final class TopologyThrottleMissingOwnHilos extends TopologyThrottleTwoHostsHilos
{
    public const array AGENTS = [
        TopologyThrottleVerdictAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleVerdictAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleVerdictAgentDaemon::class,
        ],
        TopologyThrottleSecondHostAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleMissingOwnAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleParkingAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];
}

final class TopologyThrottleWrongDtoAgent extends TopologyThrottleSecondHostAgent
{
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::STATUS_THROTTLE_VERDICT => TopologyTestAgentSignalData::class,
    ];
}

final class TopologyThrottleWrongDtoHilos extends TopologyThrottleTwoHostsHilos
{
    public const array AGENTS = [
        TopologyThrottleVerdictAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleVerdictAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleVerdictAgentDaemon::class,
        ],
        TopologyThrottleSecondHostAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleWrongDtoAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleParkingAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];
}

final class TopologyThrottleWrongIndexAgent extends TopologyThrottleSecondHostAgent
{
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::STATUS_THROTTLE_VERDICT => [
            AgentSignalConfigKey::DTO => ThrottleVerdictSignalData::class,
            AgentSignalConfigKey::INDEX_FIELD => 'requestKey',
        ],
    ];
}

final class TopologyThrottleWrongIndexHilos extends TopologyThrottleTwoHostsHilos
{
    public const array AGENTS = [
        TopologyThrottleVerdictAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleVerdictAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleVerdictAgentDaemon::class,
        ],
        TopologyThrottleSecondHostAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleWrongIndexAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleParkingAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];
}

final class TopologyThrottleDuplicateAgent extends TopologyThrottleSecondHostAgent
{
    public const string THROTTLE_VERDICT_SIGNAL = HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT;
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT => ThrottleVerdictSignalData::class,
    ];
}

final class TopologyThrottleDuplicateHilos extends TopologyThrottleTwoHostsHilos
{
    public const array AGENTS = [
        TopologyThrottleVerdictAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleVerdictAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleVerdictAgentDaemon::class,
        ],
        TopologyThrottleSecondHostAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyThrottleDuplicateAgent::class,
            AgentRegistryKey::DAEMON => TopologyThrottleParkingAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];
}

/** Public readers use the normal registry and keep their read actions on their original hosts. */
final class TopologyPublicTermsPage extends AbstractHilosTermsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = TopologyValidAgent::AGENT_TYPE;
}

final class TopologyPublicPrivacyPage extends AbstractHilosPrivacyPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = TopologyValidAgent::AGENT_TYPE;
}

final class TopologyPublicTermsHistoryPage extends AbstractHilosTermsHistoryPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = TopologyValidAgent::AGENT_TYPE;
}

final class TopologyPublicPrivacyHistoryPage extends AbstractHilosPrivacyHistoryPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = TopologyValidAgent::AGENT_TYPE;
}

abstract class TopologyPublicHistoryHilos extends HilosFacade
{
    public const array PAGES = [
        TopologyPublicTermsPage::PAGE => TopologyPublicTermsPage::class,
        TopologyPublicPrivacyPage::PAGE => TopologyPublicPrivacyPage::class,
        TopologyPublicTermsHistoryPage::PAGE => TopologyPublicTermsHistoryPage::class,
        TopologyPublicPrivacyHistoryPage::PAGE => TopologyPublicPrivacyHistoryPage::class,
    ];

    public const array AGENTS = TopologyValidHilos::AGENTS;

    public const array TABLES = [
        HilosTermsHistoryTable::TABLE => HilosTermsHistoryTable::class,
        HilosPrivacyHistoryTable::TABLE => HilosPrivacyHistoryTable::class,
    ];

    public const array PAGE_TABLES = [
        TopologyPublicTermsHistoryPage::PAGE => [HilosTermsHistoryTable::TABLE => []],
        TopologyPublicPrivacyHistoryPage::PAGE => [HilosPrivacyHistoryTable::TABLE => []],
    ];
}

/** The declaration judge uses its own unpaid transition after production erasure has retired. */
final class TopologyLegacyTransitionCatalog extends DbWriterTransitionCatalog
{
    public const string TEST_HANDOVER = 'HIL-999997';

    /**
     * @param class-string<HilosFacade> $hilosClass Synthetic two-writer topology
     * @return array<string, list<DbWriterTransitionState>> Exact synthetic verification handover
     */
    protected function buildDefinitions(string $hilosClass): array
    {
        return [HilosDbContext::verifications => $this->states(
            $this->claim($this->role($hilosClass, HilosAgentType::HILOS_USERS_LIBRARY),
                DbWriterClaimWidth::Whole, ...TruthSourceOperation::ALL),
            [self::TEST_HANDOVER => $this->claim($this->role($hilosClass, HilosAgentType::HILOS_SESSIONS_LIBRARY),
                DbWriterClaimWidth::Whole, TruthSourceOperation::Remove)],
        )];
    }
}

final class TopologyLegacyVerificationHolder extends TopologyTestAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_SESSIONS_LIBRARY;
    public const array OWNS_DB = [HilosDbContext::verifications => [TruthSourceOperation::Remove]];
}

abstract class TopologyLegacyDbHilos extends HilosFacade
{
    protected const string DB_WRITER_TRANSITION_CATALOG = TopologyLegacyTransitionCatalog::class;

    public const array AGENTS = [
        HilosAgentType::HILOS_USERS_LIBRARY => [AgentRegistryKey::WORKER => AbstractUsersLibraryAgent::class],
        HilosAgentType::HILOS_SESSIONS_LIBRARY => [AgentRegistryKey::WORKER => TopologyLegacyVerificationHolder::class],
    ];

    public const array SHARED_DB_OWNERS = [
        'verifications' => [TopologyLegacyTransitionCatalog::TEST_HANDOVER],
    ];
}

class TopologyPartitionedMailAgent extends MailDeliveryChannelAgent
{
    public const ?DbWriterPartition DB_WRITER_PARTITION = DbWriterPartition::NotificationChannelShard;
}

class TopologyPartitionedSmsAgent extends SmsDeliveryChannelAgent
{
    public const ?DbWriterPartition DB_WRITER_PARTITION = DbWriterPartition::NotificationChannelShard;
}

abstract class TopologyChannelRegistryHilos extends HilosFacade
{
    protected const string NOTIFICATION_CHANNEL_REGISTRY = TopologyWriterChannelRegistry::class;
}

abstract class TopologyPartitionedChannelsHilos extends TopologyChannelRegistryHilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_MAIL => [
            AgentRegistryKey::WORKER => TopologyPartitionedMailAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        HilosAgentType::HILOS_SMS => [
            AgentRegistryKey::WORKER => TopologyPartitionedSmsAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];
}

abstract class TopologyMissingChannelDescriptorHilos extends TopologyPartitionedChannelsHilos
{
    protected const string NOTIFICATION_CHANNEL_REGISTRY = TopologyEmptyChannelRegistry::class;
}

abstract class TopologyIdleDeliveryOwnerHilos extends TopologyPartitionedChannelsHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        HilosAgentType::HILOS_MAIL => [
            ...parent::AGENTS[HilosAgentType::HILOS_MAIL],
            AgentRegistryKey::IDLE_TIMEOUT => AgentRegistry::DEFAULT_IDLE_TIMEOUT_SEC,
        ],
    ];
}

abstract class TopologyNullIdleDeliveryOwnerHilos extends TopologyPartitionedChannelsHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        HilosAgentType::HILOS_MAIL => [...parent::AGENTS[HilosAgentType::HILOS_MAIL], AgentRegistryKey::IDLE_TIMEOUT => null],
    ];
}

abstract class TopologyDeliveryAndIdleInstanceHilos extends TopologyPartitionedChannelsHilos
{
    public const array AGENTS = [...parent::AGENTS, ...TopologyIdleWindowedAgentHilos::AGENTS];
}

abstract class TopologyDuplicateChannelDescriptorHilos extends TopologyPartitionedChannelsHilos
{
    protected const string NOTIFICATION_CHANNEL_REGISTRY = TopologyDuplicateWriterChannelRegistry::class;
}

abstract class TopologyWrongChannelIndexHilos extends TopologyPartitionedChannelsHilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_MAIL => [AgentRegistryKey::WORKER => TopologyPartitionedMailAgent::class],
        HilosAgentType::HILOS_SMS => [AgentRegistryKey::WORKER => TopologyPartitionedSmsAgent::class],
    ];
}

final class TopologyWriterChannelRegistry extends DeliveryChannelRegistry
{
    /** @return array<string, AbstractDeliveryChannel> Fixed registered delivery descriptors */
    protected static function channels(): array
    {
        return [MailDeliveryChannel::NAME => new MailDeliveryChannel(), SmsDeliveryChannel::NAME => new SmsDeliveryChannel()];
    }
}

final class TopologyEmptyChannelRegistry extends DeliveryChannelRegistry
{
}

final class TopologyDuplicateWriterChannelRegistry extends DeliveryChannelRegistry
{
    /** @return array<string, AbstractDeliveryChannel> Deliberately duplicated channel address */
    protected static function channels(): array
    {
        return [MailDeliveryChannel::NAME => new MailDeliveryChannel(), 'duplicate' => new MailDeliveryChannel()];
    }
}

class TopologyDbUpdateAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'writer_update';
    public const array OWNS_DB = ['writer_test' => [TruthSourceOperation::Update]];
}

class TopologyDbRemoveAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'writer_remove';
    public const array OWNS_DB = ['writer_test' => [TruthSourceOperation::Remove]];
}

class TopologyDbAddRemoveAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'writer_add_remove';
    public const array OWNS_DB = ['writer_test' => [TruthSourceOperation::Add, TruthSourceOperation::Remove]];
}

class TopologyDbRowsUpdateAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'writer_rows_update';
    public const array OWNS_DB_ROWS = ['writer_test' => [TruthSourceOperation::Update]];
}

class TopologyDbRowsRemoveAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'writer_rows_remove';
    public const array OWNS_DB_ROWS = ['writer_test' => [TruthSourceOperation::Remove]];
}

class TopologyDbSetUpdateAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'writer_set_update';
    public const array OWNS_DB_SET = ['writer_test' => [TruthSourceOperation::Update]];
}

class TopologyDbSetRemoveAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'writer_set_remove';
    public const array OWNS_DB_SET = ['writer_test' => [TruthSourceOperation::Remove]];
}

class TopologyDbByKindAgent extends TopologyTestAgent
{
    public const array OWNS_DB = ['writer_test' => TruthSourceOperation::BY_KIND];
}

class TopologyDbAddAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'writer_add';
    public const array OWNS_DB = ['writer_test' => [TruthSourceOperation::Add]];
}

class TopologyDbEmptyAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'writer_empty';
    public const array OWNS_DB = ['writer_test' => TruthSourceOperation::BY_KIND];

    /** @return TruthSourceOperations Empty by-kind grant, rather than the ordinary full default */
    public static function defaultTruthSourceOperations(): TruthSourceOperations
    {
        return TruthSourceOperations::of();
    }
}

final class TopologyDbInheritedAgent extends TopologyDbByKindAgent
{
    public const string AGENT_TYPE = 'writer_inherited_full';
}

final class TopologyForgedPartitionAgent extends TopologyDbUpdateAgent
{
    public const ?DbWriterPartition DB_WRITER_PARTITION = DbWriterPartition::NotificationChannelShard;
}

abstract class TopologyUnknownDbDebtHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = ['unknown' => [TopologyLegacyTransitionCatalog::TEST_HANDOVER]];
}

abstract class TopologyUnknownDbLeafHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = [...parent::SHARED_DB_OWNERS, 'verifications' => ['HIL-999999']];
}

abstract class TopologyEmptyDbDebtHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = [...parent::SHARED_DB_OWNERS, 'verifications' => []];
}

abstract class TopologySparseDbDebtHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = [...parent::SHARED_DB_OWNERS, 'verifications' => [1 => TopologyLegacyTransitionCatalog::TEST_HANDOVER]];
}

abstract class TopologyMalformedDbDebtHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = [...parent::SHARED_DB_OWNERS, 'verifications' => ['invalid']];
}

abstract class TopologyDuplicateDbDebtHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = [
        ...parent::SHARED_DB_OWNERS,
        'verifications' => [TopologyLegacyTransitionCatalog::TEST_HANDOVER, TopologyLegacyTransitionCatalog::TEST_HANDOVER],
    ];
}

abstract class TopologyUnsortedDbDebtHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = [
        ...parent::SHARED_DB_OWNERS, 'secondFactorBackupCodes' => [TopologyLegacyTransitionCatalog::TEST_HANDOVER, 'HIL-9999'],
    ];
}

abstract class TopologyStaleActiveDbHilos extends TopologyLegacyDbHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        HilosAgentType::HILOS_USERS_LIBRARY => [AgentRegistryKey::WORKER => TopologyCreatorOnlyLibrary::class],
    ];
}

final class TopologyCreatorOnlyLibrary extends TopologyTestAgent
{
    public const array OWNS_DB = ['verifications' => [TruthSourceOperation::Add]];
}

final class TopologyUnexpectedVerificationWriter extends TopologyTestAgent
{
    public const array OWNS_DB = ['verifications' => [TruthSourceOperation::Remove]];
}

abstract class TopologyExtraDbWriterHilos extends TopologyLegacyDbHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        'unexpected' => [AgentRegistryKey::WORKER => TopologyUnexpectedVerificationWriter::class],
    ];
}

abstract class TopologyWrongOperationsLibrary extends TopologyTestAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_USERS_LIBRARY;
    public const array OWNS_DB = [
        ...AbstractUsersLibraryAgent::OWNS_DB,
        HilosDbContext::verifications => [TruthSourceOperation::Add, TruthSourceOperation::Update],
    ];
}

abstract class TopologyWrongWidthLibrary extends TopologyTestAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_USERS_LIBRARY;
    public const array OWNS_DB = [
        HilosDbContext::secondFactors => [TruthSourceOperation::Add],
        HilosDbContext::secondFactorBackupCodes => [TruthSourceOperation::Add],
    ];
    public const array OWNS_DB_ROWS = [HilosDbContext::verifications => TruthSourceOperation::ALL];
}

abstract class TopologyWrongDbOperationsHilos extends TopologyLegacyDbHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        HilosAgentType::HILOS_USERS_LIBRARY => [AgentRegistryKey::WORKER => TopologyWrongOperationsLibrary::class],
    ];
}

abstract class TopologyWrongDbWidthHilos extends TopologyLegacyDbHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        HilosAgentType::HILOS_USERS_LIBRARY => [AgentRegistryKey::WORKER => TopologyWrongWidthLibrary::class],
    ];
}

abstract class TopologyPartlyPartitionedChannelsHilos extends TopologyPartitionedChannelsHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        HilosAgentType::HILOS_MAIL => [
            AgentRegistryKey::WORKER => TopologyUnguardedMailAgent::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];
}

final class TopologyUnguardedMailAgent extends MailDeliveryChannelAgent
{
    public const ?DbWriterPartition DB_WRITER_PARTITION = null;
}

final class TopologyDbRowsAddRemoveAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'writer_rows_add_remove';
    public const array OWNS_DB_ROWS = ['writer_test' => [TruthSourceOperation::Add, TruthSourceOperation::Remove]];
}

final class TopologyDbSetAddRemoveAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'writer_set_add_remove';
    public const array OWNS_DB_SET = ['writer_test' => [TruthSourceOperation::Add, TruthSourceOperation::Remove]];
}

final class TopologyDbInheritedPartialAgent extends TopologyDbByKindAgent
{
    public const string AGENT_TYPE = 'writer_inherited_partial';

    /** @return TruthSourceOperations The inherited BY_KIND resolves on the concrete partial owner */
    public static function defaultTruthSourceOperations(): TruthSourceOperations
    {
        return TruthSourceOperations::of(TruthSourceOperation::Add, TruthSourceOperation::Remove);
    }
}

final class TopologyMissingOperationLibrary extends TopologyTestAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_USERS_LIBRARY;
    public const array OWNS_DB = [
        ...AbstractUsersLibraryAgent::OWNS_DB,
        HilosDbContext::verifications => [TruthSourceOperation::Add, TruthSourceOperation::Update],
    ];
}

abstract class TopologyMissingDbOperationHilos extends TopologyLegacyDbHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        HilosAgentType::HILOS_USERS_LIBRARY => [AgentRegistryKey::WORKER => TopologyMissingOperationLibrary::class],
    ];
}

abstract class TopologyStringDbDebtHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = [...parent::SHARED_DB_OWNERS, 'verifications' => TopologyLegacyTransitionCatalog::TEST_HANDOVER];
}

abstract class TopologyNullDbDebtHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = [...parent::SHARED_DB_OWNERS, 'verifications' => null];
}

abstract class TopologyNumericDbLeafHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = [...parent::SHARED_DB_OWNERS, 'verifications' => [1952]];
}

abstract class TopologyNestedDbLeafHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = [...parent::SHARED_DB_OWNERS, 'verifications' => [[TopologyLegacyTransitionCatalog::TEST_HANDOVER]]];
}

abstract class TopologyInvalidDbCollectionHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = [...parent::SHARED_DB_OWNERS, '' => [TopologyLegacyTransitionCatalog::TEST_HANDOVER]];
}

abstract class TopologyExtraKnownDbLeafHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = [
        ...parent::SHARED_DB_OWNERS, 'verifications' => ['HIL-9999', TopologyLegacyTransitionCatalog::TEST_HANDOVER],
    ];
}

abstract class TopologyAvailabilityDbLeafHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = [
        ...parent::SHARED_DB_OWNERS, 'verifications' => ['HIL-1894', TopologyLegacyTransitionCatalog::TEST_HANDOVER],
    ];
}

abstract class TopologyPolicyDbLeafHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = [
        ...parent::SHARED_DB_OWNERS, 'verifications' => ['HIL-1900', TopologyLegacyTransitionCatalog::TEST_HANDOVER],
    ];
}

abstract class TopologyRecoveryDbLeafHilos extends TopologyLegacyDbHilos
{
    public const array SHARED_DB_OWNERS = [
        ...parent::SHARED_DB_OWNERS, 'verifications' => ['HIL-1901', TopologyLegacyTransitionCatalog::TEST_HANDOVER],
    ];
}

final class TopologyDbDeclarationDaemon extends TopologyTestAgentDaemon
{
}

abstract class TopologyPublicCreatorAndWriterHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyDbUpdateAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDbUpdateAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        TopologyDbAddAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDbAddAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
        TopologyDbEmptyAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDbEmptyAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
    ];
}

abstract class TopologyPublicDbWritersHilos extends TopologyPublicCreatorAndWriterHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        TopologyDbRemoveAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDbRemoveAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
        TopologyDbAddRemoveAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDbAddRemoveAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
        TopologyDbRowsUpdateAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDbRowsUpdateAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        TopologyDbRowsRemoveAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDbRowsRemoveAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        TopologyDbRowsAddRemoveAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDbRowsAddRemoveAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        TopologyDbSetUpdateAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDbSetUpdateAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        TopologyDbSetRemoveAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDbSetRemoveAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        TopologyDbSetAddRemoveAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDbSetAddRemoveAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        TopologyDbInheritedAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDbInheritedAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
        TopologyDbInheritedPartialAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDbInheritedPartialAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
    ];
}

abstract class TopologyPublicDbAliasesHilos extends TopologyPublicCreatorAndWriterHilos
{
    public const array AGENTS = [...parent::AGENTS, 'alias' => parent::AGENTS[TopologyDbUpdateAgent::AGENT_TYPE]];
}

abstract class TopologyPublicInvalidDbWorkerHilos extends TopologyPublicDbWritersHilos
{
    public const array AGENTS = [...parent::AGENTS, 'invalid' => [
        AgentRegistryKey::WORKER => TopologyNotAgent::class,
        AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
    ]];
}

final class TopologyDbReadOwnRowsAgent extends TopologyDbRowsUpdateAgent
{
    public const array READS_DB = ['writer_test'];
}

abstract class TopologyPublicDbRowReadHilos extends HilosFacade
{
    public const array AGENTS = [TopologyDbReadOwnRowsAgent::AGENT_TYPE => [
        AgentRegistryKey::WORKER => TopologyDbReadOwnRowsAgent::class,
        AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        AgentRegistryKey::INDEXED => true,
    ]];
}

final class TopologyRenameTransitionCatalog extends DbWriterTransitionCatalog
{
    public const string TEST_TERMINAL = 'HIL-999997';
    public const string TEST_UNLINK = 'HIL-999998';

    /**
     * @param class-string<HilosFacade> $hilosClass Inspected history-cleanup fixture
     * @return array<string, list<DbWriterTransitionState>> Synthetic unlink and terminal states
     */
    protected function buildDefinitions(string $hilosClass): array
    {
        return [
            ...parent::buildDefinitions($hilosClass),
            HilosDbContext::userRenames => $this->states(
                $this->claim($this->role($hilosClass, HilosAgentType::HILOS_USER),
                    DbWriterClaimWidth::Set, TruthSourceOperation::Add, TruthSourceOperation::Update),
                [self::TEST_TERMINAL => $this->claim($this->role($hilosClass, HilosAgentType::HILOS_SESSIONS_LIBRARY),
                    DbWriterClaimWidth::Whole, TruthSourceOperation::Remove),
                    self::TEST_UNLINK => $this->claim($this->role($hilosClass, TopologyRenameHistoryAgent::AGENT_TYPE),
                        DbWriterClaimWidth::Whole, TruthSourceOperation::Update)],
                [self::TEST_TERMINAL => $this->claim($this->role($hilosClass, HilosAgentType::HILOS_USER),
                    DbWriterClaimWidth::Set, TruthSourceOperation::Remove)],
                [self::TEST_TERMINAL => [self::TEST_UNLINK]],
            ),
        ];
    }
}

final class TopologyRenameHistoryAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'rename_history';
    public const array OWNS_DB = [HilosDbContext::userRenames => [TruthSourceOperation::Update]];
}

final class TopologyRenameEmptyHistoryAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'rename_history';
}

class TopologyRenamePerson extends TopologyTestAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_USER;
    public const array OWNS_DB_SET = [HilosDbContext::userRenames => [TruthSourceOperation::Add]];
}

class TopologyRenameChangingPerson extends TopologyRenamePerson
{
    public const array OWNS_DB_SET = [HilosDbContext::userRenames => [TruthSourceOperation::Update]];
}

final class TopologyRenameFinalPerson extends TopologyRenameChangingPerson
{
    public const array OWNS_DB_SET = [HilosDbContext::userRenames => [TruthSourceOperation::Remove]];
}

final class TopologyRenameHolder extends TopologyTestAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_SESSIONS_LIBRARY;
    public const array OWNS_DB = [HilosDbContext::userRenames => [TruthSourceOperation::Remove]];
}

final class TopologyRenameEmptyHolder extends TopologyTestAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_SESSIONS_LIBRARY;
}

abstract class TopologyRenameInitialHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyRenameHistoryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRenameHistoryAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
        TopologyRenamePerson::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRenameChangingPerson::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        TopologyRenameHolder::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRenameHolder::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
    ];
    public const array SHARED_DB_OWNERS = [
        'userRenames' => [TopologyRenameTransitionCatalog::TEST_TERMINAL, TopologyRenameTransitionCatalog::TEST_UNLINK],
    ];

    protected const string DB_WRITER_TRANSITION_CATALOG = TopologyRenameTransitionCatalog::class;
}

class TopologyRenameEmptyAgent extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'rename_extra';
    public const array OWNS_DB = [HilosDbContext::userRenames => TruthSourceOperation::BY_KIND];

    /** @return TruthSourceOperations Empty claim beside the existing creator and changing writers */
    public static function defaultTruthSourceOperations(): TruthSourceOperations
    {
        return TruthSourceOperations::of();
    }
}

final class TopologyRenameExtraCreator extends TopologyRenameEmptyAgent
{
    public const array OWNS_DB = [HilosDbContext::userRenames => [TruthSourceOperation::Add]];
}

final class TopologyRenameExtraUpdate extends TopologyRenameEmptyAgent
{
    public const array OWNS_DB = [HilosDbContext::userRenames => [TruthSourceOperation::Update]];
}

final class TopologyRenameExtraRemove extends TopologyRenameEmptyAgent
{
    public const array OWNS_DB = [HilosDbContext::userRenames => [TruthSourceOperation::Remove]];
}

final class TopologyRenameEmptyClaimRead extends TopologyRenameEmptyAgent
{
    public const array READS_DB = [HilosDbContext::userRenames];
}

abstract class TopologyRenameWithEmptyClaimHilos extends TopologyRenameInitialHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        TopologyRenameEmptyAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRenameEmptyAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
    ];
}

abstract class TopologyRenameWithExtraCreatorHilos extends TopologyRenameWithEmptyClaimHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        TopologyRenameEmptyAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRenameExtraCreator::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
    ];
}

abstract class TopologyRenameWithExtraUpdateHilos extends TopologyRenameWithEmptyClaimHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        TopologyRenameEmptyAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRenameExtraUpdate::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
    ];
}

abstract class TopologyRenameWithExtraRemoveHilos extends TopologyRenameWithEmptyClaimHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        TopologyRenameEmptyAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRenameExtraRemove::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
    ];
}

abstract class TopologyRenameWithEmptyClaimReadHilos extends TopologyRenameWithEmptyClaimHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        TopologyRenameEmptyAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRenameEmptyClaimRead::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
    ];
}

abstract class TopologyRenameMovedHilos extends TopologyRenameInitialHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        TopologyRenameHistoryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRenameEmptyHistoryAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
        TopologyRenamePerson::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRenameChangingPerson::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];
    public const array SHARED_DB_OWNERS = ['userRenames' => [TopologyRenameTransitionCatalog::TEST_TERMINAL]];
}

abstract class TopologyRenameFinalHilos extends TopologyRenameMovedHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        TopologyRenamePerson::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRenameFinalPerson::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        TopologyRenameHolder::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRenameEmptyHolder::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
    ];
    public const array SHARED_DB_OWNERS = [];
}

abstract class TopologyRenamePairWithoutPaymentHilos extends TopologyRenameMovedHilos
{
    public const array SHARED_DB_OWNERS = TopologyRenameInitialHilos::SHARED_DB_OWNERS;
}

abstract class TopologyRenamePaymentWithoutPairHilos extends TopologyRenameInitialHilos
{
    public const array SHARED_DB_OWNERS = TopologyRenameMovedHilos::SHARED_DB_OWNERS;
}

abstract class TopologyRenameMissingPersonalGrantHilos extends TopologyRenameMovedHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        TopologyRenamePerson::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyRenamePerson::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];
}

abstract class TopologyRenameStaleFinalHilos extends TopologyRenameFinalHilos
{
    public const array SHARED_DB_OWNERS = TopologyRenameMovedHilos::SHARED_DB_OWNERS;
}

abstract class TopologyRenameMissingDebtHilos extends TopologyRenameInitialHilos
{
    public const array SHARED_DB_OWNERS = [];
}

final class TopologyPartialRtWholeUpdate extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'rt_whole_update';
    public const array OWNS_RT = ['writer_rt_test' => [TruthSourceOperation::Update]];
}

final class TopologyPartialRtWholeRemove extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'rt_whole_remove';
    public const array OWNS_RT = ['writer_rt_test' => [TruthSourceOperation::Add, TruthSourceOperation::Remove]];
}

final class TopologyPartialRtRows extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'rt_rows';
    public const array OWNS_RT_ROWS = ['writer_rt_test' => [TruthSourceOperation::Remove]];
}

final class TopologyPartialRtSetUpdate extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'rt_set_update';
    public const array OWNS_RT_SET = ['writer_rt_test' => [TruthSourceOperation::Update]];
}

final class TopologyPartialRtSetRemove extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'rt_set_remove';
    public const array OWNS_RT_SET = ['writer_rt_test' => [TruthSourceOperation::Add, TruthSourceOperation::Remove]];
}

final class TopologyCompleteRtWriter extends TopologyTestAgent
{
    public const string AGENT_TYPE = 'rt_complete';
    public const array OWNS_RT = ['writer_rt_test' => TruthSourceOperation::ALL];
}

abstract class TopologyPartialRtWritersHilos extends HilosFacade
{
    public const array AGENTS = [
        TopologyCompleteRtWriter::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyCompleteRtWriter::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
        TopologyPartialRtWholeUpdate::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyPartialRtWholeUpdate::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
        TopologyPartialRtWholeRemove::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyPartialRtWholeRemove::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
        TopologyPartialRtRows::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyPartialRtRows::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        TopologyPartialRtSetUpdate::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyPartialRtSetUpdate::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        TopologyPartialRtSetRemove::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyPartialRtSetRemove::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];
}

abstract class TopologyRecordedSharedRtHilos extends HilosFacade
{
    public const array AGENTS = TopologyUnrecordedSharedRtOwnersHilos::AGENTS;
    public const array SHARED_RT_OWNERS = ['worker_statuses' => [
        SharedOwnersKey::OWNERS => [TopologyFullRtOwnerAgent::class, TopologyRtRowOwnerAgent::class],
        SharedOwnersKey::DEBT => 'HIL-999999',
    ]];
}

final class TopologyMiskeyedWriterChannelRegistry extends DeliveryChannelRegistry
{
    /** @return array<string, AbstractDeliveryChannel> Unique descriptors with an incorrect channel key */
    protected static function channels(): array
    {
        return ['wrong' => new MailDeliveryChannel(), SmsDeliveryChannel::NAME => new SmsDeliveryChannel()];
    }
}

abstract class TopologyMiskeyedChannelDescriptorHilos extends TopologyPartitionedChannelsHilos
{
    protected const string NOTIFICATION_CHANNEL_REGISTRY = TopologyMiskeyedWriterChannelRegistry::class;
}

abstract class TopologyInvalidChannelRegistryHilos extends TopologyPartitionedChannelsHilos
{
    protected const string NOTIFICATION_CHANNEL_REGISTRY = TopologyNotAgent::class;
}

final class TopologySecondPartitionedMailAgent extends TopologyPartitionedMailAgent
{
    public const string AGENT_TYPE = 'second_partitioned_mail';
}

abstract class TopologyDuplicateChannelRouteHilos extends TopologyPartitionedChannelsHilos
{
    public const array AGENTS = [...parent::AGENTS, TopologySecondPartitionedMailAgent::AGENT_TYPE => [
        AgentRegistryKey::WORKER => TopologySecondPartitionedMailAgent::class,
        AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        AgentRegistryKey::INDEXED => true,
    ]];
}

final class TopologyPartitionedMailOtherCollection extends TopologyPartitionedMailAgent
{
    public const array OWNS_DB = ['writer_test' => [TruthSourceOperation::Update]];
}

abstract class TopologyPartitionedOtherCollectionHilos extends TopologyPartitionedChannelsHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        HilosAgentType::HILOS_MAIL => [
            AgentRegistryKey::WORKER => TopologyPartitionedMailOtherCollection::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        TopologyDbRemoveAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => TopologyDbRemoveAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
    ];
}

abstract class TopologyRawSmsHilos extends TopologyPartitionedChannelsHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        HilosAgentType::HILOS_SMS => [
            AgentRegistryKey::WORKER => SmsRawSendAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];
}

class TopologyRawSmsGrant extends SmsRawSendAgent
{
    public const array OWNS_DB = [HilosDbContext::notificationDeliveries => [TruthSourceOperation::Update]];
}

final class TopologyRawSmsPartition extends TopologyRawSmsGrant
{
    public const ?DbWriterPartition DB_WRITER_PARTITION = DbWriterPartition::NotificationChannelShard;
}

abstract class TopologyRawSmsGrantHilos extends TopologyRawSmsHilos
{
    public const array AGENTS = [...parent::AGENTS, HilosAgentType::HILOS_SMS => [
        AgentRegistryKey::WORKER => TopologyRawSmsGrant::class,
        AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        AgentRegistryKey::INDEXED => true,
    ]];
}

abstract class TopologyRawSmsPartitionHilos extends TopologyRawSmsHilos
{
    public const array AGENTS = [...parent::AGENTS, HilosAgentType::HILOS_SMS => [
        AgentRegistryKey::WORKER => TopologyRawSmsPartition::class,
        AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        AgentRegistryKey::INDEXED => true,
    ]];
}

abstract class TopologyResurrectedDeliveryDebtHilos extends TopologyRawSmsHilos
{
    public const array AGENTS = [
        ...parent::AGENTS,
        HilosAgentType::HILOS_NOTIFICATIONS_LIBRARY => [
            AgentRegistryKey::WORKER => AbstractNotificationsLibraryAgent::class,
            AgentRegistryKey::DAEMON => TopologyDbDeclarationDaemon::class,
        ],
        HilosAgentType::HILOS_SESSIONS_LIBRARY => [AgentRegistryKey::WORKER => AbstractSessionsLibraryAgent::class],
    ];

    public const array SHARED_DB_OWNERS = [HilosDbContext::notificationDeliveries => ['HIL-1893']];
}

abstract class TopologyResurrectedRetryDebtHilos extends TopologyResurrectedDeliveryDebtHilos
{
    public const array SHARED_DB_OWNERS = [HilosDbContext::notificationDeliveries => ['HIL-1910']];
}

/** Account operation participants with deliberately broken declarations. */
class TopologyAccountOperationAgent extends TopologyTestAgent
{
    public const string ACCOUNT_OPERATION_SIGNAL = 'account_operation_step';
    public const array AGENT_SIGNALS = [self::ACCOUNT_OPERATION_SIGNAL => AccountOperationAskSignalData::class];
}

final class TopologyAccountOperationMissingAgent extends TopologyAccountOperationAgent
{
    public const array AGENT_SIGNALS = [];
}

final class TopologyAccountOperationUntypedAgent extends TopologyAccountOperationAgent
{
    public const array AGENT_SIGNALS = [self::ACCOUNT_OPERATION_SIGNAL];
}

final class TopologyAccountOperationWrongDtoAgent extends TopologyAccountOperationAgent
{
    public const array AGENT_SIGNALS = [self::ACCOUNT_OPERATION_SIGNAL => TopologyTestAgentSignalData::class];
}

final class TopologyAccountOperationWrongIndexAgent extends TopologyAccountOperationAgent
{
    public const array AGENT_SIGNALS = [self::ACCOUNT_OPERATION_SIGNAL => [
        AgentSignalConfigKey::DTO => AccountOperationAskSignalData::class,
        AgentSignalConfigKey::INDEX_FIELD => 'userId',
    ]];
}

final class TopologyAccountOperationIndexedAgent extends TopologyAccountOperationAgent
{
    public const string ACCOUNT_OPERATION_SIGNAL = 'indexed_account_operation_step';
    public const array AGENT_SIGNALS = [self::ACCOUNT_OPERATION_SIGNAL => [
        AgentSignalConfigKey::DTO => AccountOperationAskSignalData::class,
        AgentSignalConfigKey::INDEX_FIELD => 'ownerIndex',
    ]];
}

/** A project owner with no step address must fail startup even with no rows yet. */
final class TopologyAccountOperationEmptyProjectAgent extends TopologyTestAgent implements AccountErasureProjectOwner
{
    /**
     * @param AccountErasurePart $part Unused account erasure address
     * @return AccountErasure Empty fixture part
     */
    public function eraseAccountPart(AccountErasurePart $part): AccountErasure
    {
        return new AccountErasure([], []);
    }
}

abstract class TopologyAccountOperationEmptyProjectHilos extends HilosFacade
{
    public const array AGENTS = [
        'project_owner' => [AgentRegistryKey::WORKER => TopologyAccountOperationEmptyProjectAgent::class],
    ];
}

/** A deliberately foreign whole writer cannot use a delivery channel's partition proof. */
final class TopologyForeignDeliveryWriter extends TopologyTestAgent
{
    public const array OWNS_DB = [HilosDbContext::notificationDeliveries => [TruthSourceOperation::Remove]];
}
