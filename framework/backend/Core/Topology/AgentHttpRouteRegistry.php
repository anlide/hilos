<?php

declare(strict_types=1);

namespace Hilos\Core\Topology;

use Hilos\Constants\HilosHttpHeaders;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Socket\Http\DTO\HttpRequestDTO;

/**
 * Computes the HTTP addresses agents answer from registered agent classes.
 *
 * The HTTP twin of {@see AgentCommandRouteRegistry}: an address routes to an agent type,
 * never to a specific multi-instance agent. Entries of the wrong shape are skipped here and
 * refused by {@see TopologyValidator}, which also refuses one address declared by two agents.
 */
final class AgentHttpRouteRegistry
{
    /** @var string Absolute agent path with only unreserved URL characters and slashes */
    private const string EXACT_PATH_PATTERN = '#\A/[A-Za-z0-9._~/-]*\z#';

    /**
     * Returns agent-answered HTTP addresses declared by agent classes.
     *
     * @param array $agents Agent registry
     * @return array<string, array<string, string>> Agent type keyed by method, then by path
     */
    public static function routes(array $agents): array
    {
        $httpRoutes = [];
        foreach ($agents as $agentType => $registryEntry) {
            $agentClass = AgentRegistry::workerClass($registryEntry);
            if (!is_string($agentType) || $agentClass === null || !is_subclass_of($agentClass, AbstractAgent::class)) {
                continue;
            }

            foreach ($agentClass::AGENT_HTTP_ROUTES as $method => $declaration) {
                if (!is_array($declaration)) {
                    continue;
                }

                $paths = match ($method) {
                    HttpConstants::METHOD_GET => $declaration,
                    HttpConstants::METHOD_POST => array_keys($declaration),
                    default => [],
                };
                foreach ($paths as $path) {
                    if (is_string($path) && $path !== '') {
                        $httpRoutes[$method][$path] = $agentType;
                    }
                }
            }
        }

        return $httpRoutes;
    }

    /**
     * Returns agent-answered HTTP addresses declared as MCP endpoints by agent classes.
     *
     * @param array $agents Agent registry
     * @return array<string, array<string, string>> Agent type keyed by method, then by path
     */
    public static function mcpRoutes(array $agents): array
    {
        $mcpRoutes = [];
        foreach ($agents as $agentType => $registryEntry) {
            $agentClass = AgentRegistry::workerClass($registryEntry);
            if (!is_string($agentType) || $agentClass === null || !is_subclass_of($agentClass, AbstractAgent::class)) {
                continue;
            }

            if ($agentClass::MCP_HTTP_ROUTES === []) {
                continue;
            }

            $ownRoutes = self::routes([$agentType => $registryEntry]);
            foreach ($agentClass::MCP_HTTP_ROUTES as $method => $paths) {
                if (!is_string($method) || $method === '' || !is_array($paths) || !array_is_list($paths)) {
                    continue;
                }

                foreach ($paths as $path) {
                    if (is_string($path) && $path !== '' && isset($ownRoutes[$method][$path])) {
                        $mcpRoutes[$method][$path] = $agentType;
                    }
                }
            }
        }

        return $mcpRoutes;
    }

    /**
     * Reads the selected header names from the registered owner of a validated POST route.
     *
     * @internal For mounting agent routes at daemon boot.
     * @param array $agents Agent registry
     * @param string $agentType Declaring agent type from the route map
     * @param string $path Exact registered POST path
     * @return list<string> Header names selected at that path
     */
    public static function postHeaders(array $agents, string $agentType, string $path): array
    {
        $agentClass = AgentRegistry::workerClass($agents[$agentType] ?? null);

        return $agentClass === null ? [] : ($agentClass::AGENT_HTTP_ROUTES[HttpConstants::METHOD_POST][$path] ?? []);
    }

    /**
     * @internal Shared by topology validation and manual registration.
     * @param mixed $path Declared agent path
     * @return bool Whether the path is absolute and contains only literal path characters
     */
    public static function isExactPath(mixed $path): bool
    {
        return is_string($path) && preg_match(self::EXACT_PATH_PATTERN, $path) === 1;
    }

    /**
     * Validates a POST header list and builds the case-insensitive lookup used by the router.
     *
     * @internal Shared by topology validation and manual registration.
     * @param mixed $headers Raw declaration for one POST path
     * @return array<int|string, true> Set of lowercase field names
     * @throws InvalidArgumentException When the header list, a name or its uniqueness is invalid
     */
    public static function normalizePostHeaders(mixed $headers): array
    {
        if (!is_array($headers) || !array_is_list($headers)) {
            throw new InvalidArgumentException('must declare a list of header names');
        }

        $selected = [];
        foreach ($headers as $name) {
            $lowerName = is_string($name) ? strtolower($name) : null;
            if ($lowerName === null || preg_match(HttpRequestDTO::LOWERCASE_HEADER_NAME_PATTERN, $lowerName) !== 1
                || str_contains($lowerName, '*')) {
                throw new InvalidArgumentException('must contain only exact HTTP header names');
            }
            if ($lowerName === strtolower(HttpConstants::HEADER_COOKIE) || $lowerName === strtolower(HilosHttpHeaders::HILOS_SESSION_TOKEN)) {
                throw new InvalidArgumentException('must not select a browser session header');
            }
            if (isset($selected[$lowerName])) {
                throw new InvalidArgumentException('must not repeat a header name after lowercasing');
            }
            $selected[$lowerName] = true;
        }

        return $selected;
    }
}
