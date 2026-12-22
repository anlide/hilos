<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Mcp\Exception\McpDeclarationException;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationCatalog;
use Hilos\Mcp\McpOperationDefinition;
use Hilos\Mcp\McpOperationKey;
use Hilos\Mcp\McpParameter;
use Hilos\Mcp\McpParameterType;
use Hilos\Mcp\McpSource;
use Hilos\Mcp\McpWidget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Catalog assembly and declaration validation without DB or runtime. */
final class McpOperationCatalogTest extends TestCase
{
    private const array STORE_AGENT = [
        AgentRegistryKey::WORKER => McpCatalogStoreAgent::class,
        AgentRegistryKey::DAEMON => McpCatalogStoreAgentDaemon::class,
    ];

    private const array AGENTS = [McpCatalogStoreAgent::AGENT_TYPE => self::STORE_AGENT];

    private const array DECLARATION = [
        McpOperationKey::NAME => 'Store.Item-1',
        McpOperationKey::TITLE => '  Товар  ',
        McpOperationKey::DESCRIPTION => 'Описание товара',
        McpOperationKey::ADDRESS => McpAddress::SITE->value,
        McpOperationKey::ACCESS => McpAccess::USER->value,
        McpOperationKey::LEVEL => McpLevel::CHANGE->value,
        McpOperationKey::PARAMETERS => [],
        McpOperationKey::DIRECT => false,
        McpOperationKey::AGENT_TYPE => McpCatalogStoreAgent::AGENT_TYPE,
    ];

    public function testCatalogPreservesBothSourcesInOrderAndFindsTypedDefinitionsByExactName(): void
    {
        $projectEntry = array_replace(self::DECLARATION, [
            McpOperationKey::PARAMETERS => [
                self::parameter('物 品', 'string', true),
                self::parameter('Count', 'integer', true),
                self::parameter('count', 'number', false),
                self::parameter('listed', 'boolean', false),
                self::parameter('details', 'object', false),
            ],
            McpOperationKey::WIDGETS => ['confirm', 'status', 'table', 'cards'],
        ]);
        $catalog = McpOperationCatalog::fromDeclarations([
            array_replace(self::DECLARATION, [McpOperationKey::NAME => '0', McpOperationKey::DIRECT => true]),
            array_replace(self::DECLARATION, [McpOperationKey::NAME => 'store.item-1']),
        ], [
            $projectEntry,
            array_replace(self::DECLARATION, [McpOperationKey::NAME => '00']),
        ], self::AGENTS);
        $operations = iterator_to_array($catalog);
        self::assertTrue(array_is_list($operations));
        self::assertContainsOnlyInstancesOf(McpOperationDefinition::class, $operations);
        self::assertSame(['0', 'store.item-1', 'Store.Item-1', '00'], array_column($operations, 'name'));
        self::assertSame([McpSource::HILOS, McpSource::HILOS, McpSource::PROJECT, McpSource::PROJECT], array_column($operations, 'source'));
        self::assertSame($operations[0], $catalog->find('0'));
        self::assertTrue($operations[0]->direct);
        self::assertSame($operations[1], $catalog->find('store.item-1'));
        self::assertSame($operations[3], $catalog->find('00'));
        self::assertNull($catalog->find('STORE.ITEM-1'));
        self::assertNull($catalog->find('Store.Item-1 '));
        self::assertNull($catalog->find('missing'));

        $operation = $operations[2];
        self::assertSame($operation, $catalog->find('Store.Item-1'));
        self::assertSame('Store.Item-1', $operation->name);
        self::assertSame('  Товар  ', $operation->title);
        self::assertSame('Описание товара', $operation->description);
        self::assertSame(McpAddress::SITE, $operation->address);
        self::assertSame(McpAccess::USER, $operation->access);
        self::assertSame(McpLevel::CHANGE, $operation->level);
        self::assertFalse($operation->direct);
        self::assertSame('store', $operation->agentType);
        self::assertSame(McpSource::PROJECT, $operation->source);
        self::assertContainsOnlyInstancesOf(McpParameter::class, $operation->parameters);
        self::assertSame(['物 品', 'Count', 'count', 'listed', 'details'], array_column($operation->parameters, 'name'));
        self::assertSame([
            McpParameterType::STRING, McpParameterType::INTEGER, McpParameterType::NUMBER, McpParameterType::BOOLEAN, McpParameterType::OBJECT,
        ], array_column($operation->parameters, 'type'));
        self::assertSame([true, true, false, false, false], array_column($operation->parameters, 'required'));
        self::assertSame([McpWidget::CONFIRM, McpWidget::STATUS, McpWidget::TABLE, McpWidget::CARDS], $operation->widgets);
    }

    public function testEmptyCatalogHasNoDefinitions(): void
    {
        $catalog = McpOperationCatalog::fromDeclarations([], [], []);

        self::assertSame([], iterator_to_array($catalog));
        self::assertNull($catalog->find('find_operation'));
    }

    /** @return iterable<string, array{array<mixed>, array<mixed>, list<string>}> Duplicates across or within the two sources */
    public static function duplicateOperations(): iterable
    {
        $adminEntry = array_replace(self::DECLARATION, [
            McpOperationKey::ADDRESS => McpAddress::ADMIN->value,
            McpOperationKey::ACCESS => McpAccess::ADMIN->value,
        ]);
        yield 'within Hilos' => [
            [self::DECLARATION, $adminEntry], [],
            ['hilos[1]: name "Store.Item-1" duplicates hilos[0].'],
        ];
        yield 'within project' => [
            [], [self::DECLARATION, $adminEntry, self::DECLARATION],
            [
                'project[1]: name "Store.Item-1" duplicates project[0].',
                'project[2]: name "Store.Item-1" duplicates project[0].',
            ],
        ];
        yield 'across sources' => [
            [self::DECLARATION], [$adminEntry],
            ['project[0]: name "Store.Item-1" duplicates hilos[0].'],
        ];

        $invalidParameter = array_replace(self::DECLARATION, [
            McpOperationKey::PARAMETERS => [self::parameter('since', 'date', false)],
        ]);
        $invalidWidget = array_replace($adminEntry, [
            McpOperationKey::WIDGETS => ['form'],
        ]);
        yield 'within Hilos with an invalid first entry' => [
            [$invalidParameter, $adminEntry], [],
            [
                'hilos[0] ("Store.Item-1"): parameters[0].type must be string, integer, number, boolean or object.',
                'hilos[1]: name "Store.Item-1" duplicates hilos[0].',
            ],
        ];
        yield 'within project with an invalid duplicate' => [
            [], [self::DECLARATION, $invalidWidget],
            [
                'project[1] ("Store.Item-1"): widgets[0] must be confirm, status, cards or table.',
                'project[1]: name "Store.Item-1" duplicates project[0].',
            ],
        ];
        yield 'across sources with an invalid first entry' => [
            [$invalidParameter], [$adminEntry],
            [
                'hilos[0] ("Store.Item-1"): parameters[0].type must be string, integer, number, boolean or object.',
                'project[0]: name "Store.Item-1" duplicates hilos[0].',
            ],
        ];
        yield 'across sources with an invalid duplicate' => [
            [self::DECLARATION], [$invalidWidget],
            [
                'project[0] ("Store.Item-1"): widgets[0] must be confirm, status, cards or table.',
                'project[0]: name "Store.Item-1" duplicates hilos[0].',
            ],
        ];
    }

    /**
     * @param array<mixed> $framework Hilos declarations
     * @param array<mixed> $project Project declarations
     * @param list<string> $errors Ordered duplicate and entry diagnostics
     */
    #[DataProvider('duplicateOperations')]
    public function testDuplicateNamesReportBothLocations(array $framework, array $project, array $errors): void
    {
        self::assertCatalogErrors($framework, $project, $errors);
    }

    /** @return iterable<string, array{array<mixed>, array<mixed>, list<string>}> Malformed lists and independent errors in the other source */
    public static function invalidLists(): iterable
    {
        yield 'Hilos gap and project entry error' => [
            [1 => self::DECLARATION], [false],
            ['hilos must be a list.', 'project[0]: entry must be an array.'],
        ];
        yield 'Hilos entry error and keyed project list' => [
            [false], ['store' => self::DECLARATION],
            ['hilos[0]: entry must be an array.', 'project must be a list.'],
        ];
        yield 'both lists malformed' => [
            ['store' => self::DECLARATION], [1 => self::DECLARATION],
            ['hilos must be a list.', 'project must be a list.'],
        ];
    }

    /**
     * @param array<mixed> $framework Hilos declarations
     * @param array<mixed> $project Project declarations
     * @param list<string> $errors Ordered source and entry diagnostics
     */
    #[DataProvider('invalidLists')]
    public function testRejectsMalformedListsAndStillChecksBothSources(array $framework, array $project, array $errors): void
    {
        self::assertCatalogErrors($framework, $project, $errors);
    }

    public function testCollectsIndependentEntryErrorsAndBuildsAfterCorrection(): void
    {
        $unregisteredExecutor = array_replace(self::DECLARATION, [McpOperationKey::AGENT_TYPE => 'old_store']);
        $invalidParameter = array_replace(self::DECLARATION, [
            McpOperationKey::NAME => 'stock_count',
            McpOperationKey::PARAMETERS => [
                self::parameter('item', McpParameterType::STRING->value, true),
                self::parameter('since', 'date', false),
            ],
        ]);
        $invalidWidget = array_replace(self::DECLARATION, [
            McpOperationKey::NAME => 'stock_count',
            McpOperationKey::WIDGETS => [McpWidget::CARDS->value, McpWidget::CARDS->value],
        ]);
        self::assertCatalogErrors([$unregisteredExecutor, $invalidParameter], [$unregisteredExecutor, $invalidWidget], [
            'hilos[0] ("Store.Item-1"): agentType "old_store" is not registered in AGENTS.',
            'hilos[1] ("stock_count"): parameters[1].type must be string, integer, number, boolean or object.',
            'project[0] ("Store.Item-1"): agentType "old_store" is not registered in AGENTS.',
            'project[0]: name "Store.Item-1" duplicates hilos[0].',
            'project[1] ("stock_count"): widgets[1] duplicates an earlier widget.',
            'project[1]: name "stock_count" duplicates hilos[1].',
        ]);

        $catalog = McpOperationCatalog::fromDeclarations([], [self::DECLARATION], [
            McpCatalogStoreAgent::AGENT_TYPE => self::STORE_AGENT + [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
        ]);
        self::assertSame(['Store.Item-1'], array_column(iterator_to_array($catalog), 'name'));
        self::assertSame(McpSource::PROJECT, $catalog->find('Store.Item-1')?->source);
    }

    public function testRepeatedInvalidNamesOnlyReportNameFieldErrors(): void
    {
        $invalidStringName = array_replace(self::DECLARATION, [McpOperationKey::NAME => 'stock count']);
        $invalidNumericName = array_replace(self::DECLARATION, [McpOperationKey::NAME => 10]);
        self::assertCatalogErrors([$invalidStringName, $invalidNumericName], [$invalidStringName, $invalidNumericName], [
            'hilos[0] ("stock count"): name must have 1–128 characters from [A-Za-z0-9_.-].',
            'hilos[1]: name must have 1–128 characters from [A-Za-z0-9_.-].',
            'project[0] ("stock count"): name must have 1–128 characters from [A-Za-z0-9_.-].',
            'project[1]: name must have 1–128 characters from [A-Za-z0-9_.-].',
        ]);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> Unusable registries and their diagnostics */
    public static function invalidExecutorRegistrations(): iterable
    {
        yield 'agent type absent' => [
            [], 'is not registered in AGENTS.',
        ];
        yield 'null registration' => [
            [McpCatalogStoreAgent::AGENT_TYPE => null], 'must reference an AGENTS entry with a worker class.',
        ];
        yield 'worker class omitted' => [
            [McpCatalogStoreAgent::AGENT_TYPE => [AgentRegistryKey::DAEMON => McpCatalogStoreAgentDaemon::class]],
            'must reference an AGENTS entry with a worker class.',
        ];
        yield 'daemon class omitted' => [
            [McpCatalogStoreAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => McpCatalogStoreAgent::class]],
            'must reference an AGENTS entry with a daemon class.',
        ];
        yield 'indexed agent' => [
            [McpCatalogStoreAgent::AGENT_TYPE => self::STORE_AGENT + [AgentRegistryKey::INDEXED => true]],
            'requires an index to select an agent instance.',
        ];
        yield 'node replica' => [
            [McpCatalogStoreAgent::AGENT_TYPE => self::STORE_AGENT + [AgentRegistryKey::SCOPE => AgentScope::NODE]],
            'requires a node to select an agent instance.',
        ];
    }

    /** @param array<string, mixed> $agents Supplied project registry */
    #[DataProvider('invalidExecutorRegistrations')]
    public function testInvalidExecutorRegistrationNamesTheAgentType(array $agents, string $reason): void
    {
        self::assertCatalogErrors([], [self::DECLARATION], [
            "project[0] (\"Store.Item-1\"): agentType \"store\" {$reason}",
        ], $agents);
    }

    /** @return iterable<string, array{string, McpAddress, McpAccess, McpLevel, McpSource}> Valid names and placement */
    public static function validOperations(): iterable
    {
        yield 'one numeric character' => ['0', McpAddress::SITE, McpAccess::GUEST, McpLevel::READ, McpSource::PROJECT];
        yield '128 characters' => [str_repeat('A', 128), McpAddress::ADMIN, McpAccess::ADMIN, McpLevel::DELETE, McpSource::HILOS];
        yield 'ordinary framework name' => ['hilos_store', McpAddress::SITE, McpAccess::USER, McpLevel::CHANGE, McpSource::HILOS];
        yield 'project admin' => ['store_audit', McpAddress::ADMIN, McpAccess::ADMIN, McpLevel::READ, McpSource::PROJECT];
        yield 'case-sensitive reservation' => ['Run_read', McpAddress::SITE, McpAccess::GUEST, McpLevel::READ, McpSource::PROJECT];
        yield 'ordinary runner prefix' => ['run_inventory', McpAddress::SITE, McpAccess::GUEST, McpLevel::READ, McpSource::PROJECT];
        yield 'find' => ['find_operation', McpAddress::BOTH, McpAccess::GUEST, McpLevel::READ, McpSource::HILOS];
        yield 'read' => ['run_read', McpAddress::BOTH, McpAccess::GUEST, McpLevel::READ, McpSource::HILOS];
        yield 'change' => ['run_change', McpAddress::BOTH, McpAccess::GUEST, McpLevel::CHANGE, McpSource::HILOS];
        yield 'delete' => ['run_delete', McpAddress::BOTH, McpAccess::GUEST, McpLevel::DELETE, McpSource::HILOS];
    }

    /**
     * @param string $name Exact operation identifier
     * @param McpAddress $address Catalog address
     * @param McpAccess $access Minimum declared access
     * @param McpLevel $level Declared effect
     * @param McpSource $source Declaration source
     */
    #[DataProvider('validOperations')]
    public function testValidPlacementPreservesNamesAndAllowsEmptyMetadata(
        string $name,
        McpAddress $address,
        McpAccess $access,
        McpLevel $level,
        McpSource $source,
    ): void {
        $catalog = self::catalogWithEntry(array_replace(self::DECLARATION, [
            McpOperationKey::NAME => $name,
            McpOperationKey::ADDRESS => $address->value,
            McpOperationKey::ACCESS => $access->value,
            McpOperationKey::LEVEL => $level->value,
            McpOperationKey::DIRECT => true,
        ]), $source);
        $operation = $catalog->find($name);

        self::assertInstanceOf(McpOperationDefinition::class, $operation);
        self::assertSame($name, $operation->name);
        self::assertSame($address, $operation->address);
        self::assertSame($access, $operation->access);
        self::assertSame($level, $operation->level);
        self::assertSame($source, $operation->source);
        self::assertTrue($operation->direct);
        self::assertSame([], $operation->parameters);
        self::assertSame([], $operation->widgets);
    }

    /** @return iterable<string, array{mixed, string}> Invalid entries and their diagnostic paths */
    public static function invalidDeclarations(): iterable
    {
        yield 'entry string' => ['operation', 'entry'];
        yield 'entry object' => [(object)self::DECLARATION, 'entry'];
        foreach (array_keys(self::DECLARATION) as $key) {
            $missing = self::DECLARATION;
            unset($missing[$key]);
            yield "missing {$key}" => [$missing, $key];
        }
        yield 'source is supplied separately' => [self::DECLARATION + ['source' => McpSource::HILOS->value], 'source'];
        yield 'unknown key' => [self::DECLARATION + ['summary' => 'Item'], 'summary'];
        yield 'numeric key' => [self::DECLARATION + [0 => 'Item'], '0'];
        foreach (['', 'a ', 'two words', 'товар', "name\n", str_repeat('a', 129), 10] as $index => $name) {
            yield "invalid name {$index}" => [array_replace(self::DECLARATION, [McpOperationKey::NAME => $name]), 'name'];
        }
        foreach ([McpOperationKey::TITLE, McpOperationKey::DESCRIPTION] as $field) {
            foreach ([" \t\n", "\xff", null, 2] as $index => $text) {
                yield "invalid {$field} {$index}" => [array_replace(self::DECLARATION, [$field => $text]), $field];
            }
        }
        foreach ([McpOperationKey::ADDRESS, McpOperationKey::ACCESS, McpOperationKey::LEVEL] as $field) {
            foreach (['other', 1] as $index => $value) {
                yield "invalid {$field} {$index}" => [array_replace(self::DECLARATION, [$field => $value]), $field];
            }
        }
        foreach (['false', 0, 1, null] as $index => $value) {
            yield "invalid direct {$index}" => [array_replace(self::DECLARATION, [McpOperationKey::DIRECT => $value]), 'direct'];
        }
        foreach (['', 1] as $index => $value) {
            yield "invalid agentType {$index}" => [array_replace(self::DECLARATION, [McpOperationKey::AGENT_TYPE => $value]), 'agentType'];
        }
    }

    /**
     * @param mixed $entry Invalid entry
     * @param string $field Expected diagnostic path
     */
    #[DataProvider('invalidDeclarations')]
    public function testInvalidDeclarationNamesTheField(mixed $entry, string $field): void
    {
        self::assertDeclarationError($entry, McpSource::PROJECT, $field);
    }

    /** @return iterable<string, array{array<string, mixed>, McpSource, string}> Invalid combinations and their diagnostic paths */
    public static function invalidPlacements(): iterable
    {
        $service = [
            McpOperationKey::NAME => 'run_read',
            McpOperationKey::ADDRESS => McpAddress::BOTH->value,
            McpOperationKey::ACCESS => McpAccess::GUEST->value,
            McpOperationKey::LEVEL => McpLevel::READ->value,
            McpOperationKey::DIRECT => true,
        ];
        yield 'site with admin access' => [[McpOperationKey::ACCESS => McpAccess::ADMIN->value], McpSource::PROJECT, 'access'];
        yield 'admin with user access' => [[McpOperationKey::ADDRESS => McpAddress::ADMIN->value], McpSource::PROJECT, 'access'];
        yield 'ordinary Hilos name on both' => [
            array_replace($service, [McpOperationKey::NAME => 'stock']), McpSource::HILOS, 'address',
        ];
        yield 'project uses reserved name' => [$service, McpSource::PROJECT, 'name'];
        yield 'reserved name on a single address' => [
            array_replace($service, [McpOperationKey::ADDRESS => McpAddress::SITE->value]), McpSource::HILOS, 'address',
        ];
        yield 'reserved name for users' => [
            array_replace($service, [McpOperationKey::ACCESS => McpAccess::USER->value]), McpSource::HILOS, 'access',
        ];
        yield 'reserved name is indirect' => [
            array_replace($service, [McpOperationKey::DIRECT => false]), McpSource::HILOS, 'direct',
        ];
        yield 'reserved name has wrong level' => [
            array_replace($service, [McpOperationKey::LEVEL => McpLevel::CHANGE->value]), McpSource::HILOS, 'level',
        ];
    }

    /**
     * @param array<string, mixed> $overrides Invalid combination
     * @param McpSource $source Declaration source
     * @param string $field Expected diagnostic path
     */
    #[DataProvider('invalidPlacements')]
    public function testInvalidPlacementNamesTheField(array $overrides, McpSource $source, string $field): void
    {
        self::assertDeclarationError(array_replace(self::DECLARATION, $overrides), $source, $field);
    }

    /** @return iterable<string, array{mixed, string}> Invalid parameter lists and their diagnostic paths */
    public static function invalidParameters(): iterable
    {
        $first = self::parameter('item', McpParameterType::STRING->value, true);
        yield 'null list' => [null, 'parameters'];
        yield 'named keys' => [['item' => $first], 'parameters'];
        yield 'list gap' => [[1 => $first], 'parameters'];
        yield 'not a parameter entry' => [[$first, false], 'parameters[1]'];
        foreach (array_keys($first) as $key) {
            $missing = $first;
            unset($missing[$key]);
            yield "missing {$key}" => [[$first, $missing], "parameters[1].{$key}"];
        }
        yield 'extra field' => [[$first + ['default' => 'item']], 'parameters[0].default'];
        foreach (['', ' title', "title\t", "title\u{00a0}", "\xff", 2] as $index => $name) {
            yield "invalid name {$index}" => [
                [self::parameter($name, McpParameterType::STRING->value, true)], 'parameters[0].name',
            ];
        }
        yield 'repeated name' => [[$first, $first], 'parameters[1].name'];
        yield 'unknown type' => [[$first, self::parameter('since', 'date', false)], 'parameters[1].type'];
        yield 'wrong type value' => [[self::parameter('count', 1, true)], 'parameters[0].type'];
        yield 'required string' => [[self::parameter('count', McpParameterType::INTEGER->value, 'true')], 'parameters[0].required'];
        yield 'required number' => [[self::parameter('count', McpParameterType::INTEGER->value, 1)], 'parameters[0].required'];
    }

    /**
     * @param mixed $parameters Invalid parameter list
     * @param string $field Expected diagnostic path
     */
    #[DataProvider('invalidParameters')]
    public function testInvalidParameterNamesTheIndexedField(mixed $parameters, string $field): void
    {
        self::assertDeclarationError(array_replace(self::DECLARATION, [
            McpOperationKey::PARAMETERS => $parameters,
        ]), McpSource::PROJECT, $field);
    }

    /** @return iterable<string, array{mixed, McpLevel, string}> Invalid widget lists and their diagnostic paths */
    public static function invalidWidgets(): iterable
    {
        yield 'explicit null' => [null, McpLevel::READ, 'widgets'];
        yield 'list gap' => [[1 => McpWidget::CARDS->value], McpLevel::READ, 'widgets'];
        yield 'unknown widget' => [[McpWidget::STATUS->value, 'form'], McpLevel::CHANGE, 'widgets[1]'];
        yield 'wrong widget type' => [[false], McpLevel::CHANGE, 'widgets[0]'];
        yield 'widget repeated' => [[McpWidget::STATUS->value, McpWidget::STATUS->value], McpLevel::CHANGE, 'widgets[1]'];
        yield 'confirmation on a read' => [[McpWidget::CONFIRM->value], McpLevel::READ, 'widgets[0]'];
    }

    /**
     * @param mixed $widgets Invalid widget list
     * @param McpLevel $level Declared effect
     * @param string $field Expected diagnostic path
     */
    #[DataProvider('invalidWidgets')]
    public function testInvalidWidgetNamesTheIndexedField(mixed $widgets, McpLevel $level, string $field): void
    {
        self::assertDeclarationError(array_replace(self::DECLARATION, [
            McpOperationKey::LEVEL => $level->value,
            McpOperationKey::WIDGETS => $widgets,
        ]), McpSource::PROJECT, $field);
    }

    /**
     * @param mixed $name Raw parameter name
     * @param mixed $type Raw parameter type
     * @param mixed $required Raw required flag
     * @return array<string, mixed> Parameter declaration
     */
    private static function parameter(mixed $name, mixed $type, mixed $required): array
    {
        return [
            McpOperationKey::NAME => $name,
            McpOperationKey::TYPE => $type,
            McpOperationKey::REQUIRED => $required,
        ];
    }

    private static function assertDeclarationError(mixed $entry, McpSource $source, string $field): void
    {
        try {
            self::catalogWithEntry($entry, $source);
            self::fail('Expected a declaration error.');
        } catch (McpDeclarationException $exception) {
            self::assertCount(1, $exception->errors);
            self::assertStringStartsWith("{$source->value}[0]", $exception->errors[0]);
            self::assertStringContainsString(": {$field} ", $exception->errors[0]);
        }
    }

    private static function catalogWithEntry(mixed $entry, McpSource $source): McpOperationCatalog
    {
        return match ($source) {
            McpSource::HILOS => McpOperationCatalog::fromDeclarations([$entry], [], self::AGENTS),
            McpSource::PROJECT => McpOperationCatalog::fromDeclarations([], [$entry], self::AGENTS),
        };
    }

    /**
     * @param array<mixed> $framework Hilos declarations
     * @param array<mixed> $project Project declarations
     * @param list<string> $errors Expected diagnostics in check order
     * @param array<string, mixed> $agents Supplied project registry
     */
    private static function assertCatalogErrors(array $framework, array $project, array $errors, array $agents = self::AGENTS): void
    {
        try {
            McpOperationCatalog::fromDeclarations($framework, $project, $agents);
            self::fail('Expected a declaration error.');
        } catch (McpDeclarationException $exception) {
            self::assertSame($errors, $exception->errors);
        }
    }
}

final class McpCatalogStoreAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'store';

    public function onStop(): void
    {
    }
}

final class McpCatalogStoreAgentDaemon extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = McpCatalogStoreAgent::AGENT_TYPE;

    public function requiresMonopolisticProcess(): bool
    {
        return false;
    }
}
