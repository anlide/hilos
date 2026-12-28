<?php

declare(strict_types=1);

namespace Hilos\API\Router;

use Hilos\Auth\Session\SessionCookieName;
use Hilos\Auth\Session\SessionToken;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\HilosHttpHeaders;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Core\Topology\AgentHttpRouteRegistry;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\InstallationOrigins;
use Hilos\Hilos;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Utils\Helpers\HttpHeaderHelper;
use Hilos\Utils\Helpers\RandomHelper;
use Throwable;

/**
 * HttpRouter - Routes HTTP requests to handlers.
 *
 * Main router for HTTP requests. Uses RouteRegistry to find matching routes
 * and RouteResolver to execute handlers.
 *
 * An address an agent declares ({@see AbstractAgent::AGENT_HTTP_ROUTES}) has no handler to
 * execute: its answer needs the database or the files, which the master process this router runs
 * in may not touch. The router answers it with a {@see ParkedHttpRequest} instead of a response,
 * and the connection parks until the agent's reply arrives
 * (docs/agents/architecture/agent-http-routes.md).
 *
 * The daemon's router answers only what was sent to an address of this installation: it refuses the
 * rest itself, before any handler, agent or "not found" answer. A router built without that
 * requirement checks the address at a mounted MCP route alone, and for a GET or DELETE to the
 * mounted Site MCP address that no route answers.
 */
class HttpRouter
{
    /**
     * @var int Random bytes in the correlation id a parked request is held under. Drawn from the
     *     tolerant axis of RandomHelper: the id never leaves the daemon and only has to not collide
     *     with another parked request (docs/agents/code-style/random-source.md).
     */
    private const int CORRELATION_ID_BYTES = 16;

    /** @var RouteRegistry Route registry */
    private RouteRegistry $registry;

    /** @var HttpRouteTraffic Hourly request counts for registered routes and unrouted requests */
    private HttpRouteTraffic $traffic;

    /** @var array<string, array<string, array{agentType: string, headers: array<int|string, true>}>> Agent addresses by method and path */
    private array $agentRoutes = [];

    /** @var array<string, array<string, true>> Mounted MCP routes by method and exact path */
    private array $mcpRoutes = [];

    /** @var RouteResolver Route resolver */
    private RouteResolver $resolver;

    /** @var string Name of the cookie the daemon issues the session token in */
    private string $sessionCookieName;

    /**
     * Creates HTTP router with default registry and resolver.
     *
     * The session cookie's name is read once here rather than per request: it is a boot-time
     * setting, and a router that reached for env on every request would owe that failure to
     * everything routing through it, down to the socket read that started the request.
     * HILOS_ORIGINS is read per request all the same, by the address check alone: the daemon refuses
     * to start on a list it cannot read.
     *
     * @param bool $installationAddressRequired Whether every request has to name an address listed in
     *     HILOS_ORIGINS. False is for a server that stands in for somebody else's service and has no such list
     * @throws EnvException When the session cookie name cannot be read
     */
    public function __construct(private readonly bool $installationAddressRequired = false)
    {
        $this->registry = new RouteRegistry();
        $this->traffic = new HttpRouteTraffic(time());
        $this->resolver = new RouteResolver();
        $this->sessionCookieName = SessionCookieName::resolve();
    }

    /**
     * Registers HTTP route with method, path and handler.
     *
     * A route on the method and path of an agent-declared address replaces it and clears any MCP
     * mark on that address, the way any later route replaces an earlier one: the handler answers
     * from now on, not the agent.
     *
     * @param string $method HTTP method (GET, POST, etc.)
     * @param string $path URL path
     * @param callable $handler Handler function
     */
    public function addRoute(string $method, string $path, callable $handler): void
    {
        $method = strtoupper($method);
        $this->registry->register($method, $path, $handler);
        unset($this->agentRoutes[$method][$path], $this->mcpRoutes[$method][$path]);
    }

    /**
     * Registers an address the given agent answers instead of a handler.
     *
     * The registry gets a marker in place of a handler. An agent's POST address matches literally,
     * and a later route or re-registration on the same address replaces it and clears any MCP mark.
     *
     * @param string $method HTTP method
     * @param string $path Exact URL path, without placeholders
     * @param string $agentType Agent type that declares the address
     * @param list<string> $headers Request header names the agent receives on POST
     * @throws InvalidArgumentException When a POST path or header list is invalid or another method supplies headers
     */
    public function addAgentRoute(string $method, string $path, string $agentType, array $headers = []): void
    {
        $method = strtoupper($method);
        $post = $method === HttpConstants::METHOD_POST;
        if (!$post && $headers !== []) {
            throw new InvalidArgumentException("Invalid HTTP header list for {$method} {$path} ({$agentType})");
        }
        if ($post && !AgentHttpRouteRegistry::isExactPath($path)) {
            throw new InvalidArgumentException("HTTP route {$method} {$path} ({$agentType}) must be an exact absolute path");
        }

        try {
            $allowedHeaders = $post ? AgentHttpRouteRegistry::normalizePostHeaders($headers) : [];
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException("HTTP route {$method} {$path} ({$agentType}) " . $exception->getMessage());
        }

        $this->registry->register($method, $path, self::agentRouteMarker(...), exact: $post);
        $this->agentRoutes[$method][$path] = ['agentType' => $agentType, 'headers' => $allowedHeaders];
        unset($this->mcpRoutes[$method][$path]);
    }

    /** @return HttpRouteTraffic Counts owned by this router */
    public function traffic(): HttpRouteTraffic
    {
        return $this->traffic;
    }

    /**
     * @param string $method Registered HTTP method
     * @param string $path Registered path
     * @return ?string Agent type answering the address, or null for a handler
     */
    public function agentTypeAt(string $method, string $path): ?string
    {
        return $this->agentRoutes[strtoupper($method)][$path]['agentType'] ?? null;
    }

    /**
     * Marks an already registered exact route as a mounted MCP endpoint.
     *
     * @param string $method Registered HTTP method
     * @param string $path Registered exact URL path
     * @throws LogicException When the method and path are not registered in the route registry
     */
    public function markMcpRoute(string $method, string $path): void
    {
        $method = strtoupper($method);
        if (!isset($this->registry->getRoutes()[$method][$path])) {
            throw new LogicException("Cannot mark unregistered HTTP route {$method} {$path} as an MCP route");
        }

        $this->mcpRoutes[$method][$path] = true;
    }

    /**
     * @param string $method Registered HTTP method
     * @param string $path Registered exact URL path
     * @return bool True when the route is currently marked as a mounted MCP endpoint
     */
    public function isMcpRoute(string $method, string $path): bool
    {
        return isset($this->mcpRoutes[strtoupper($method)][$path]);
    }

    /**
     * Routes HTTP request to matching handler, or parks it for the agent that answers its address.
     *
     * Analytics keeps a request description here and writes one journal record at its end;
     * a parked request is recorded by whoever writes the agent's reply.
     *
     * The request is checked against HILOS_ORIGINS before anything answers it, a missing route
     * included: a Host that is absent or outside the list is refused with 421, a listed Host with an
     * Origin outside the list with 421 too, or with 403 at a mounted MCP route ({@see markMcpRoute()}).
     * Neither a handler nor an agent sees a refused request, and its analytics record names no session.
     * The list is parsed from the environment in memory.
     *
     * A request without a route is answered 404, except a GET or DELETE to the mounted Site MCP
     * address: it is checked as a mounted MCP route is, and one that passes is answered 405 with the
     * methods the address does serve.
     *
     * A router that does not require an installation address checks those two alone: a mounted MCP
     * route, and a GET or DELETE to the mounted Site MCP address.
     *
     * @param array<string, mixed> $request Request data (method, path, etc.)
     * @param ?string $clientIp Address the request came from, for its analytics record alone; null when unknown or not recorded
     * @return array{status: int, headers: array<string, string>, body: string}|ParkedHttpRequest HTTP
     *     response payload, or the request to hand to the agent that declares the address
     * @throws InvalidFormatException When the request carries a query-string map it cannot read
     * @throws EnvException When the address check cannot read HILOS_ORIGINS or APP_ENV, or a parked request
     *     reads whether the cluster is on and the flag is invalid
     * @throws ClusterConfigurationException When a parked request reads this node's id and its config is invalid
     * @throws ClusterDisabledException When the cluster reports itself on and then refuses its identity
     */
    public function route(array $request, ?string $clientIp = null): array|ParkedHttpRequest
    {
        $method = $request[HttpConstants::REQUEST_KEY_METHOD] ?? HttpConstants::METHOD_GET;
        $path = $request[HttpConstants::REQUEST_KEY_PATH] ?? HttpConstants::PATH_ROOT;
        $headers = is_array($request[HttpConstants::REQUEST_KEY_HEADERS] ?? null)
            ? $request[HttpConstants::REQUEST_KEY_HEADERS]
            : [];
        $queryParams = $this->queryParamsFromRequest($request);
        $request[HttpConstants::REQUEST_KEY_QUERY_PARAMS] = $queryParams;
        $sessionToken = $this->sessionTokenFromRequest($headers);
        $userAgent = HttpHeaderHelper::get($headers, HttpConstants::HEADER_USER_AGENT);
        $acceptLanguage = HttpHeaderHelper::get($headers, HttpConstants::HEADER_ACCEPT_LANGUAGE);

        // Find matching route
        $route = $this->registry->match($method, $path);
        $refusal = $this->addressRefusal($method, $path, $route, $headers);
        // A refused request opens no browser session: the journal's loader opens one for every token it reads.
        $analytics = Hilos::$ac?->startApiRequest(
            $refusal === null ? $sessionToken : null,
            (string)$method,
            (string)$path,
            null,
            $userAgent,
            $acceptLanguage,
            $clientIp,
        );

        if ($refusal !== null) {
            Hilos::$ac?->finishApiRequest($analytics, $refusal[HttpConstants::RESPONSE_KEY_STATUS], 0);
            if ($route === null) {
                $this->traffic->recordUnrouted($refusal[HttpConstants::RESPONSE_KEY_STATUS], 0, time());
            } else {
                $this->traffic->record($route['method'], $route['path'], $refusal[HttpConstants::RESPONSE_KEY_STATUS], 0, time());
            }
            return $refusal;
        }

        if ($route === null) {
            $response = $this->siteMcpMethodRefusal($method, $path) ?? [
                HttpConstants::RESPONSE_KEY_STATUS => HttpConstants::HTTP_NOT_FOUND,
                HttpConstants::RESPONSE_KEY_HEADERS => [HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON],
                HttpConstants::RESPONSE_KEY_BODY => json_encode(['error' => 'Not Found']),
            ];
            Hilos::$ac?->finishApiRequest($analytics, $response[HttpConstants::RESPONSE_KEY_STATUS], 0);
            $this->traffic->recordUnrouted($response[HttpConstants::RESPONSE_KEY_STATUS], 0, time());
            return $response;
        }

        $agentRoute = $this->agentRoutes[$route['method']][$route['path']] ?? null;
        if ($agentRoute !== null) {
            $post = $route['method'] === HttpConstants::METHOD_POST;
            $selectedHeaders = [];
            if ($post) {
                foreach ($headers as $name => $value) {
                    $lowerName = strtolower((string)$name);
                    if (isset($agentRoute['headers'][$lowerName]) && is_string($value)) {
                        $selectedHeaders[$lowerName] = $value;
                    }
                }
            }

            return new ParkedHttpRequest(
                new HttpRequestDTO(
                    correlationId: RandomHelper::hex(self::CORRELATION_ID_BYTES),
                    method: $route['method'],
                    path: $route['path'],
                    query: $queryParams->toArray(),
                    sessionToken: $post ? null : $sessionToken,
                    originNodeId: Hilos::$cluster?->isEnabled() === true ? Hilos::$cluster->localNodeId() : null,
                    // external-boundary: a direct request without a body has zero bytes
                    body: $post ? ($request[HttpConstants::REQUEST_KEY_BODY] ?? '') : '',
                    headers: $selectedHeaders,
                ),
                $analytics,
                hrtime(true),
            );
        }

        // Resolve and execute handler
        $startedAt = hrtime(true);
        Hilos::$ac?->startApiRequestCapture($analytics);
        try {
            $response = $this->resolver->resolve($route, $request);
            $durationMs = (int)round((hrtime(true) - $startedAt) / TimeConstants::NS_PER_MILLISECOND);
            $statusCode = isset($response[HttpConstants::RESPONSE_KEY_STATUS])
                ? (int)$response[HttpConstants::RESPONSE_KEY_STATUS]
                : HttpConstants::HTTP_OK;
            Hilos::$ac?->finishApiRequest($analytics, $statusCode, $durationMs);
            $this->traffic->record($route['method'], $route['path'], $statusCode, $durationMs, time());
            return $response;
        } catch (Throwable $e) {
            $durationMs = (int)round((hrtime(true) - $startedAt) / TimeConstants::NS_PER_MILLISECOND);
            Hilos::$ac?->finishApiRequest($analytics, HttpConstants::HTTP_INTERNAL_ERROR, $durationMs);
            $this->traffic->record($route['method'], $route['path'], HttpConstants::HTTP_INTERNAL_ERROR, $durationMs, time());
            return [
                HttpConstants::RESPONSE_KEY_STATUS => HttpConstants::HTTP_INTERNAL_ERROR,
                HttpConstants::RESPONSE_KEY_HEADERS => [HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON],
                HttpConstants::RESPONSE_KEY_BODY => json_encode(['error' => 'Internal Server Error', 'message' => $e->getMessage()]),
            ];
        } finally {
            Hilos::$ac?->clearApiRequestCapture();
        }
    }

    /**
     * Answers a GET or DELETE that no route claims at the address where the Site MCP server is mounted.
     *
     * The server speaks only in answers to POST: it opens no event stream and issues no session to end.
     *
     * @param string $method Request method
     * @param string $path Request path
     * @return array{status: int, headers: array<string, string>, body: string}|null Refusal of the method, or null
     *     when the request is not a GET or DELETE to that server
     */
    private function siteMcpMethodRefusal(string $method, string $path): ?array
    {
        if (!$this->isGetOrDeleteToSiteMcp($method, $path)) {
            return null;
        }

        return [
            HttpConstants::RESPONSE_KEY_STATUS => HttpConstants::HTTP_METHOD_NOT_ALLOWED,
            HttpConstants::RESPONSE_KEY_HEADERS => [
                HttpConstants::HEADER_ALLOW => implode(', ', $this->methodsAt($path)),
                HttpConstants::HEADER_CACHE_CONTROL => HttpConstants::CACHE_CONTROL_NO_STORE,
            ],
            HttpConstants::RESPONSE_KEY_BODY => '',
        ];
    }

    /**
     * @param string $method Request method
     * @param string $path Request path
     * @return bool True for a GET or DELETE to the address where the Site MCP server is mounted
     */
    private function isGetOrDeleteToSiteMcp(string $method, string $path): bool
    {
        return in_array(strtoupper($method), [HttpConstants::METHOD_GET, HttpConstants::METHOD_DELETE], true)
            && $this->isMcpRoute(HttpConstants::METHOD_POST, $path)
            && $this->agentTypeAt(HttpConstants::METHOD_POST, $path) === HilosAgentType::HILOS_SITE_MCP;
    }

    /**
     * Refuses a request that names no address of this installation; the only place the router checks it.
     *
     * @param string $method Request method
     * @param string $path Request path
     * @param ?array<string, mixed> $route Matched route, or null when the request has none
     * @param array<string, mixed> $headers Request headers
     * @return array{status: int, headers: array<string, string>, body: string}|null Refusal of a Host or Origin outside
     *     HILOS_ORIGINS, or null when the request names this installation or this router does not check it
     * @throws EnvException When HILOS_ORIGINS or APP_ENV cannot be read
     */
    private function addressRefusal(string $method, string $path, ?array $route, array $headers): ?array
    {
        $isMountedMcp = $route === null
            ? $this->isGetOrDeleteToSiteMcp($method, $path)
            : $this->isMcpRoute($route['method'], $route['path']);
        if (!$isMountedMcp && !$this->installationAddressRequired) {
            return null;
        }

        $status = InstallationOrigins::fromEnv()->httpRefusalStatus(
            HttpHeaderHelper::get($headers, HttpConstants::HEADER_HOST),
            HttpHeaderHelper::get($headers, HttpConstants::HEADER_ORIGIN),
            $isMountedMcp,
        );

        return $status === null ? null : [
            HttpConstants::RESPONSE_KEY_STATUS => $status,
            HttpConstants::RESPONSE_KEY_HEADERS => [
                HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON,
                HttpConstants::HEADER_CACHE_CONTROL => HttpConstants::CACHE_CONTROL_NO_STORE,
            ],
            HttpConstants::RESPONSE_KEY_BODY => json_encode(['error' => HttpConstants::HTTP_STATUS_TEXTS[$status]]),
        ];
    }

    /**
     * @param string $path Request path
     * @return list<string> Methods with a route that matches the path, a template included, in alphabetical order
     */
    private function methodsAt(string $path): array
    {
        $methods = array_filter(
            array_keys($this->registry->getRoutes()),
            fn (string $method): bool => $this->registry->match($method, $path) !== null,
        );
        sort($methods);

        return $methods;
    }

    /**
     * Stands in the registry for the handler of an agent-declared address, and is never meant to run.
     *
     * {@see route()} parks such a request before any handler is resolved, so reaching this means
     * something resolved the registry entry on its own - which is a bug of that caller, not a
     * request to answer.
     *
     * @return never
     * @throws LogicException Always
     */
    private static function agentRouteMarker(): never
    {
        throw new LogicException('An agent-declared HTTP address is answered by its agent, not by a handler');
    }

    /**
     * Returns route registry instance.
     *
     * @return RouteRegistry Registry instance
     */
    public function getRegistry(): RouteRegistry
    {
        return $this->registry;
    }

    /**
     * Reads the session token a request presents, or null when it presents none.
     *
     * There are two legitimate carriers and no third. A non-browser API client sets the
     * header itself; a browser cannot, and presents instead the cookie the daemon set on its
     * WebSocket handshake. The url is not a carrier: a secret written into a query string
     * settles in proxy and server logs, stays in browser history and leaves in the Referer
     * of the next request (docs/agents/antipatterns/secret-in-query.md).
     *
     * A value that could not have been issued here is not treated as a token at all - it
     * would otherwise let any caller name a browser session that never existed, and every
     * distinct string invented would open one.
     *
     * A request carrying neither is simply anonymous. That is the ordinary state of a
     * browser that has not opened a socket yet: this path mints nothing, because it has no
     * Set-Cookie to answer with.
     *
     * @param array<string, mixed> $headers Request headers
     * @return ?string Session token presented by the request, or null when it presents none
     */
    private function sessionTokenFromRequest(array $headers): ?string
    {
        $presented = HttpHeaderHelper::get($headers, HilosHttpHeaders::HILOS_SESSION_TOKEN)
            ?? HttpHeaderHelper::parseCookies($headers)[$this->sessionCookieName]
            ?? null;

        return $presented !== null && SessionToken::isValid($presented) ? $presented : null;
    }

    /**
     * Returns typed query params from a request payload.
     *
     * @param array<string, mixed> $request Request data
     */
    private function queryParamsFromRequest(array $request): RequestQueryParams
    {
        $queryParams = $request[HttpConstants::REQUEST_KEY_QUERY_PARAMS] ?? null;
        if ($queryParams instanceof RequestQueryParams) {
            return $queryParams;
        }

        return is_array($queryParams)
            ? RequestQueryParams::fromStringMap($queryParams)
            : RequestQueryParams::empty();
    }
}
