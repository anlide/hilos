<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Hilos;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationKey;
use Hilos\Mcp\McpParameterType;
use Hilos\Mcp\McpServiceOperations;
use Hilos\Mcp\Site\McpToolCatalog;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureHilos;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** Service mounting, tool descriptions, and visibility of the Site MCP catalog. */
final class McpToolCatalogTest extends TestCase
{
    public function testTheServiceOperationsFollowTheActiveOrNamedFacade(): void
    {
        $serviceNames = ['find_operation', 'run_read', 'run_change', 'run_delete'];
        $previous = Hilos::appClass();
        $binding = new ReflectionProperty(Hilos::class, 'appClass');
        try {
            $binding->setValue(null, Hilos::class);
            self::assertSame([], iterator_to_array(Hilos::mcpOperations(), false));
            self::assertSame(
                $serviceNames,
                array_column(iterator_to_array(Hilos::mcpOperationsOf(SiteMcpFixtureHilos::class), false), 'name'),
            );
            self::assertSame(Hilos::class, Hilos::appClass());

            $binding->setValue(null, SiteMcpFixtureHilos::class);
            self::assertSame($serviceNames, array_column(iterator_to_array(Hilos::mcpOperations(), false), 'name'));
            self::assertSame([], iterator_to_array(Hilos::mcpOperationsOf(Hilos::class), false));
            self::assertSame(SiteMcpFixtureHilos::class, Hilos::appClass());
        } finally {
            $binding->setValue(null, $previous);
        }
    }

    public function testBothResultsUseTheSameInputSchemaInDeclarationOrder(): void
    {
        $catalog = McpTestOperations::catalog([
            McpTestOperations::operation('stock_count', McpAddress::SITE, McpAccess::GUEST, parameters: [
                McpTestOperations::parameter('label', McpParameterType::STRING),
                McpTestOperations::parameter('minimum', McpParameterType::INTEGER, required: false),
                McpTestOperations::parameter('weight', McpParameterType::NUMBER),
                McpTestOperations::parameter('available', McpParameterType::BOOLEAN, required: false),
                McpTestOperations::parameter('selection', McpParameterType::OBJECT),
            ]),
            McpTestOperations::operation('stock_status', McpAddress::SITE, McpAccess::GUEST),
            McpTestOperations::operation('stock_code', McpAddress::SITE, McpAccess::GUEST, parameters: [
                McpTestOperations::parameter('0', McpParameterType::STRING),
            ]),
        ]);
        $caller = McpCaller::guest(McpAddress::SITE);
        $tools = McpToolCatalog::listTools($catalog, $caller)['tools'];
        $operations = McpToolCatalog::findOperations($catalog, $caller, 'stock')['operations'];

        self::assertSame(['stock_count', 'stock_status', 'stock_code'], array_column($tools, 'name'));
        self::assertSame(array_column($tools, 'name'), array_column($operations, 'name'));
        $schemas = [
            '{"type":"object","properties":{"label":{"type":"string"},"minimum":{"type":"integer"},"weight":{"type":"number"},'
                . '"available":{"type":"boolean"},"selection":{"type":"object"}},"required":["label","weight","selection"],'
                . '"additionalProperties":false}',
            '{"type":"object","properties":{},"required":[],"additionalProperties":false}',
            '{"type":"object","properties":{"0":{"type":"string"}},"required":["0"],"additionalProperties":false}',
        ];
        foreach ($schemas as $index => $schema) {
            $tool = $tools[$index];
            self::assertSame(['name', 'title', 'description', 'inputSchema'], array_keys($tool));
            self::assertSame('Operation', $tool['title']);
            self::assertSame('Operation of a test catalog.', $tool['description']);
            self::assertSame($schema, json_encode($tool['inputSchema'], JSON_THROW_ON_ERROR));
            self::assertSame(
                json_encode($tool + ['level' => 'read', 'direct' => true], JSON_THROW_ON_ERROR),
                json_encode($operations[$index], JSON_THROW_ON_ERROR),
            );
        }
    }

    public function testBothResultsFollowTheAddressAndCurrentRights(): void
    {
        $personId = 8;
        $administratorId = 7;
        $catalog = McpTestOperations::catalog([
            McpTestOperations::operation('run_stock_count', McpAddress::SITE, McpAccess::GUEST),
            McpTestOperations::operation('run_stock_update', McpAddress::SITE, McpAccess::GUEST, McpLevel::CHANGE),
            McpTestOperations::operation('orders', McpAddress::SITE, McpAccess::USER, direct: false),
            McpTestOperations::operation('returns_delete', McpAddress::SITE, McpAccess::USER, McpLevel::DELETE, direct: false),
            McpTestOperations::operation('ledger', McpAddress::ADMIN, McpAccess::ADMIN, direct: false),
            McpTestOperations::operation('audit', McpAddress::ADMIN, McpAccess::ADMIN),
        ], McpServiceOperations::declarations());
        $siteGuest = McpCaller::guest(McpAddress::SITE);
        $admin = McpCaller::person(McpAddress::ADMIN, $administratorId);
        $services = [
            McpServiceOperations::FIND_OPERATION,
            McpServiceOperations::RUN_READ,
            McpServiceOperations::RUN_CHANGE,
            McpServiceOperations::RUN_DELETE,
        ];
        $browser = McpRightsBrowser::mount($administratorId);
        try {
            self::assertSame(
                [...$services, 'run_stock_count', 'run_stock_update'],
                array_column($catalog->visibleTo($siteGuest), 'name'),
            );
            $sitePersonMatches = [
                'run_stock_count' => 'read',
                'run_stock_update' => 'change',
                'orders' => 'read',
                'returns_delete' => 'delete',
            ];
            $cases = [
                'Site guest' => [$siteGuest, ['run_stock_count'], ['run_stock_count' => 'read']],
                'Site person' => [
                    McpCaller::person(McpAddress::SITE, $personId),
                    ['run_stock_count', 'run_stock_update'],
                    $sitePersonMatches,
                ],
                'Site administrator' => [
                    McpCaller::person(McpAddress::SITE, $administratorId),
                    ['run_stock_count', 'run_stock_update'],
                    $sitePersonMatches,
                ],
                'admin guest' => [McpCaller::guest(McpAddress::ADMIN), [], []],
                'admin person' => [McpCaller::person(McpAddress::ADMIN, $personId), [], []],
                'admin administrator' => [$admin, ['audit'], ['ledger' => 'read', 'audit' => 'read']],
            ];
            foreach ($cases as $case => [$caller, $direct, $searchable]) {
                $tools = McpToolCatalog::listTools($catalog, $caller)['tools'];
                $operations = McpToolCatalog::findOperations($catalog, $caller, 'operation')['operations'];
                self::assertTrue(array_is_list($tools), $case);
                self::assertTrue(array_is_list($operations), $case);
                self::assertSame([...$services, ...$direct], array_column($tools, 'name'), $case);
                self::assertSame(array_keys($searchable), array_column($operations, 'name'), $case);
                self::assertSame(
                    array_values($searchable),
                    array_column($operations, 'level'),
                    $case,
                );
            }

            $browser->administratorIds = [];
            $browser->askedUserIds = [];

            self::assertSame($services, array_column(McpToolCatalog::listTools($catalog, $admin)['tools'], 'name'));
            self::assertSame(['operations' => []], McpToolCatalog::findOperations($catalog, $admin, 'operation'));
            self::assertSame([$administratorId, $administratorId], $browser->askedUserIds);
        } finally {
            Hilos::resetBrowser();
        }
    }

    public function testSearchMatchesEveryUnicodeWordAcrossThePublicTextFields(): void
    {
        $deferred = [
            McpOperationKey::TITLE => 'Остаток партии',
            McpOperationKey::DESCRIPTION => 'Проверяет склады по коду.',
        ] + McpTestOperations::operation('stock_by_code', McpAddress::SITE, McpAccess::GUEST, direct: false);
        $frequent = [McpOperationKey::TITLE => 'Остаток на складе']
            + McpTestOperations::operation('aisle_stock', McpAddress::SITE, McpAccess::GUEST);
        $catalog = McpTestOperations::catalog([$deferred, $frequent, McpTestOperations::operation(
            'stock_status',
            McpAddress::SITE,
            McpAccess::GUEST,
        )]);
        $caller = McpCaller::guest(McpAddress::SITE);
        $query = "\t STOCK\u{00A0}СТАТО\u{2003}КЛАД сТаТо\n";

        $result = McpToolCatalog::findOperations($catalog, $caller, $query);

        self::assertSame(['operations'], array_keys($result));
        self::assertSame(['stock_by_code', 'aisle_stock'], array_column($result['operations'], 'name'));
        self::assertSame(['Остаток партии', 'Остаток на складе'], array_column($result['operations'], 'title'));
        self::assertSame('Проверяет склады по коду.', $result['operations'][0]['description']);
        self::assertSame([false, true], array_column($result['operations'], 'direct'));
        self::assertSame(['operations' => []], McpToolCatalog::findOperations($catalog, $caller, $query . ' unknown'));
        self::assertSame(['operations' => []], McpToolCatalog::findOperations($catalog, $caller, ''));
        self::assertSame(['operations' => []], McpToolCatalog::findOperations($catalog, $caller, " \t\u{00A0}\u{2003}\n"));
        self::assertSame(
            ['operations' => []],
            McpToolCatalog::findOperations(Hilos::mcpOperationsOf(SiteMcpFixtureHilos::class), $caller, 'operation'),
        );
    }
}
