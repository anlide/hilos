<?php

declare(strict_types=1);

namespace Hilos\StandGateway;

use Closure;
use Hilos\API\Router\HttpRouter;
use Hilos\Constants\HttpConstants;
use stdClass;

/**
 * GatewayRoutes - the routes of one gateway connection, and the behavior levers on its provider routes.
 *
 * One per connection, built when the gateway accepts it. A behavior a spec declared is played
 * out on the connection that carries the call - a delay, a cut, a hold and the wait for a
 * release are about THAT connection's bytes - and a route learns which connection that is from
 * the routes it was registered through. Neither a static "current client", which would hide the
 * link, nor a hook in the framework's HTTP client, which has no consumer for stretching an
 * answer, is needed. The connection is told the route and the key the behavior was taken by
 * too: an answer that awaits a release leaves on a release of that very pair.
 *
 * Every route is wrapped in the one decoding the gateway does: the core hands a route the
 * body as a raw string, and a handler here takes fields. A provider route whose call says what
 * it asks for in its ADDRESS names the fields of its path instead, and those are the only fields
 * its handler gets. Every provider route also names which value of its call a declaration is
 * keyed by - only the resident knows which value of its call a spec coined. A third kind,
 * {@see page()}, is opened by a browser rather than called by the product or by a spec, and
 * carries neither a key nor a lever.
 */
final class GatewayRoutes
{
    /** Refusal a provider route answers with when a spec dictated its status. */
    private const string ERROR_STATUS_DICTATED = 'STATUS_DICTATED';

    /** @var array<string, true> Paths registered as provider routes */
    private array $providerPaths = [];

    /**
     * Creates the routes of one connection.
     *
     * @param HttpRouter $router Router the connection dispatches through
     * @param StandGatewayHttpClient $client Connection a declared behavior is played out on
     */
    public function __construct(
        private readonly HttpRouter $router,
        private readonly StandGatewayHttpClient $client,
    ) {
    }

    /**
     * Registers a route a spec calls - a resident's test half or the gateway's own.
     *
     * @param string $method HTTP method
     * @param string $path Route path
     * @param callable(array<string, mixed>, array<string, string>): array<string, mixed> $handler Gateway handler
     * @param bool $preserveJsonObjects Preserve nested JSON objects as stdClass in the field array
     */
    public function test(string $method, string $path, callable $handler, bool $preserveJsonObjects = false): void
    {
        $this->router->addRoute($method, $path, self::handler($handler, preserveJsonObjects: $preserveJsonObjects));
    }

    /**
     * Registers a route a BROWSER opens in the course of the product's work.
     *
     * The third kind of half, and it is neither of the other two. Not a provider route: the call
     * carries no value a spec coined, so there is nothing to key a declaration by - which also
     * means no levers, and a declaration naming this path is refused as `PATH_NOT_PROVIDER`. Not a
     * test route either: a spec does not call it, a person's browser does, arriving at the address
     * the product sent it to.
     *
     * @param string $method HTTP method
     * @param string $path Route path
     * @param callable(array<string, mixed>, array<string, string>): array<string, mixed> $handler Gateway handler
     */
    public function page(string $method, string $path, callable $handler): void
    {
        $this->router->addRoute($method, $path, self::handler($handler));
    }

    /**
     * Registers a route the product calls, with the behavior levers a spec may dictate on it.
     *
     * On every call the behavior declared next for this path and the call's key is taken. None -
     * the resident answers as it always did. A dictated status answers the refusal without asking
     * the resident; otherwise the resident answers, and either answer then leaves the way the
     * connection was told to send it.
     *
     * A path with `{param}` placeholders is declared by the path as registered, placeholders
     * included, and the values a call put in their places reach the key and the handler under the
     * names given here, in the order of the placeholders.
     *
     * @param string $method HTTP method
     * @param string $path Route path, which is also the path a declaration names
     * @param callable(array<string, mixed>, array<string, string>): array<string, mixed> $handler Resident handler
     * @param Closure(array<string, mixed>, array<string, string>): string $key Value of the call a declaration is keyed by
     * @param list<string> $pathFields Names of the path's placeholders, empty when the call is read from its body and query
     */
    public function provider(string $method, string $path, callable $handler, Closure $key, array $pathFields = []): void
    {
        $this->providerPaths[$path] = true;

        $this->router->addRoute($method, $path, self::handler(function (array $fields, array $headers) use ($path, $handler, $key): array {
            $announcedKey = $key($fields, $headers);
            $behavior = Store::takeBehavior($path, $announcedKey);
            if ($behavior === null) {
                return $handler($fields, $headers);
            }

            // Told before the answer exists: the router hands it to the connection right after this returns.
            $this->client->dictate($behavior, $path, $announcedKey);

            if ($behavior->status !== null) {
                return StandGatewayTlsServer::json(['ok' => false, 'error' => self::ERROR_STATUS_DICTATED], $behavior->status);
            }

            return $handler($fields, $headers);
        }, $pathFields));
    }

    /**
     * Whether a path is a provider route of a resident, and so a path a behavior can be declared for.
     *
     * @param string $path Route path
     * @return bool True when a resident registered the path as a provider route
     */
    public function isProvider(string $path): bool
    {
        return isset($this->providerPaths[$path]);
    }

    /**
     * Wraps a gateway handler into the shape the router calls.
     *
     * Bodies are decoded as JSON fields or parsed as form data, with query fields merged
     * in beneath the body. The default JSON mode uses arrays for objects. A test route
     * that opts in keeps nested JSON objects as stdClass and still receives a field array.
     *
     * The handler gets the request headers as its second argument; one that does not
     * read them may leave the parameter out. The router sends a payload as JSON with 200
     * and passes through a formatted status, headers and body, including raw binary bytes.
     *
     * A route that names the fields of its path takes them from there alone, and neither the body
     * nor the query string adds to them. A call that spelled the registered path literally matched
     * without filling the placeholders, so its handler gets no fields at all.
     *
     * @param callable(array<string, mixed>, array<string, string>): array<string, mixed> $handler Gateway handler
     * @param list<string> $pathFields Names of the path's placeholders in order, empty when the path has none to read
     * @param bool $preserveJsonObjects Preserve nested JSON objects as stdClass in the field array
     * @return Closure(array{request: array<string, mixed>, params: array<int, string>}): array<string, mixed> Route handler
     */
    private static function handler(callable $handler, array $pathFields = [], bool $preserveJsonObjects = false): Closure
    {
        return static function (array $args) use ($handler, $pathFields, $preserveJsonObjects): array {
            $request = $args['request'];
            $fields = [];

            if ($pathFields !== []) {
                foreach ($pathFields as $index => $name) {
                    // The first capture is the whole path; the placeholders follow it.
                    if (isset($args['params'][$index + 1])) {
                        $fields[$name] = $args['params'][$index + 1];
                    }
                }

                return $handler($fields, $request[HttpConstants::REQUEST_KEY_HEADERS]);
            }

            $raw = $request[HttpConstants::REQUEST_KEY_BODY];

            if ($raw !== '') {
                $decoded = json_decode($raw, associative: !$preserveJsonObjects);
                if (is_array($decoded) || $decoded instanceof stdClass) {
                    $fields = (array)$decoded;
                } else {
                    parse_str($raw, $fields);
                }
            }

            parse_str($request[HttpConstants::REQUEST_KEY_QUERY], $query);

            return $handler($fields + $query, $request[HttpConstants::REQUEST_KEY_HEADERS]);
        };
    }
}
