<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Topology\AgentActionRouteRegistry;
use Hilos\Core\Topology\AgentCommandRouteRegistry;
use Hilos\Core\Topology\AgentHttpRouteRegistry;
use Hilos\Core\Topology\AgentSignalRouteRegistry;
use Hilos\Hilos;
use PHPUnit\Framework\Assert;

/** Compares project-owned route declarations and their effective facade wiring. */
final class ProjectAgentRoutes
{
    /**
     * Signals use [owner, DTO, index field, node field], actions [owner, DTO], and
     * commands [owner, DTO, ordered address fields]. Omit trailing nulls.
     * HTTP uses [owner] keyed by "METHOD /path".
     *
     * @param class-string<Hilos> $facade Project facade
     * @param string $namespacePrefix Project namespace including the trailing backslash
     * @param array<string, array<string, list<string|list<string>|null>>> $expected Route tuples by family and name
     */
    public static function assertMatches(string $facade, string $namespacePrefix, array $expected): void
    {
        $effective = [
            'signals' => self::routeTuples(
                $facade::getAgentSignalRoutes(),
                $facade::getAgentSignalDtoRoutes(),
                $facade::getAgentSignalIndexFields(),
                $facade::getAgentSignalNodeFields(),
            ),
            'actions' => self::routeTuples($facade::getAgentActionRoutes(), $facade::getAgentActionDtoRoutes()),
            'commands' => self::routeTuples(
                $facade::getCommandAgentRoutes(),
                $facade::getCommandDtoRoutes(),
                $facade::getCommandAddressRoutes(),
            ),
            'http' => self::httpRouteTuples($facade::getHttpAgentRoutes()),
        ];
        $actual = array_fill_keys(array_keys($effective), []);
        foreach ($facade::AGENTS as $agentType => $entry) {
            $worker = AgentRegistry::workerClass($entry);
            if ($worker === null || !str_starts_with($worker, $namespacePrefix)) {
                continue;
            }

            $ancestor = self::frameworkAncestor($worker);
            $inherited = $ancestor === null ? [] : self::declaredRoutes([$agentType => [AgentRegistryKey::WORKER => $ancestor]]);
            foreach (self::declaredRoutes([$agentType => $entry]) as $family => $routes) {
                foreach ($routes as $name => $route) {
                    if ($route === ($inherited[$family][$name] ?? null)) {
                        continue;
                    }

                    Assert::assertArrayNotHasKey($name, $actual[$family], "Duplicate project $family route $name");
                    $actual[$family][$name] = $route;
                }
            }
        }

        Assert::assertSame(array_keys($actual), array_keys($expected), 'Project agent route families');
        foreach ($actual as $family => $routes) {
            $expectedRoutes = $expected[$family];
            ksort($expectedRoutes, SORT_STRING);
            ksort($routes, SORT_STRING);
            Assert::assertSame($expectedRoutes, $routes, "Project agent $family declarations");

            $published = array_intersect_key($effective[$family], $routes);
            ksort($published, SORT_STRING);
            Assert::assertSame($routes, $published, "Effective project agent $family routes");
        }
    }

    /**
     * @param class-string<AbstractAgent> $worker Registered project worker
     * @return ?class-string<AbstractAgent> Closest framework parent
     */
    private static function frameworkAncestor(string $worker): ?string
    {
        while (($parent = get_parent_class($worker)) !== false) {
            if (str_starts_with($parent, 'Hilos\\')) {
                return $parent;
            }

            $worker = $parent;
        }

        return null;
    }

    /**
     * @param array $agents Isolated worker registry
     * @return array<string, array<string, list<string|list<string>|null>>> Route tuples by family and name
     */
    private static function declaredRoutes(array $agents): array
    {
        return [
            'signals' => self::routeTuples(
                AgentSignalRouteRegistry::routes($agents),
                AgentSignalRouteRegistry::dtoRoutes($agents),
                AgentSignalRouteRegistry::indexFields($agents),
                AgentSignalRouteRegistry::nodeFields($agents),
            ),
            'actions' => self::routeTuples(AgentActionRouteRegistry::routes($agents), AgentActionRouteRegistry::dtoRoutes($agents)),
            'commands' => self::routeTuples(
                AgentCommandRouteRegistry::routes($agents),
                AgentCommandRouteRegistry::dtoRoutes($agents),
                AgentCommandRouteRegistry::addressRoutes($agents),
            ),
            'http' => self::httpRouteTuples(AgentHttpRouteRegistry::routes($agents)),
        ];
    }

    /**
     * @param array<string, string> $owners Agent types by route name
     * @param array<string, string|list<string>> ...$metadataMaps Metadata by route name in tuple order
     * @return array<string, list<string|list<string>|null>> Complete route tuples keyed by name
     */
    private static function routeTuples(array $owners, array ...$metadataMaps): array
    {
        $routes = [];
        foreach ($owners as $name => $owner) {
            $route = [$owner];
            foreach ($metadataMaps as $metadata) {
                $route[] = $metadata[$name] ?? null;
            }
            while (end($route) === null) {
                array_pop($route);
            }
            $routes[$name] = $route;
        }

        return $routes;
    }

    /**
     * @param array<string, array<string, string>> $routes Agent types by method and path
     * @return array<string, list<string>> Route tuples keyed by method and path together
     */
    private static function httpRouteTuples(array $routes): array
    {
        $tuples = [];
        foreach ($routes as $method => $paths) {
            foreach ($paths as $path => $owner) {
                $tuples["$method $path"] = [$owner];
            }
        }

        return $tuples;
    }
}
