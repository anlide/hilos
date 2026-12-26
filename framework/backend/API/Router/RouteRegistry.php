<?php

declare(strict_types=1);

namespace Hilos\API\Router;

/**
 * RouteRegistry - Stores and matches routes.
 *
 * Maintains a registry of all registered routes and provides matching
 * functionality to find the appropriate route for a given request.
 */
class RouteRegistry
{
    /** @var string Pattern of one {param} token, captured so that a split keeps it */
    private const string PARAM_TOKEN_PATTERN = '/(\{[a-zA-Z0-9_]+})/';

    /** @var array<string, array<string, array<string, mixed>>> routes by method and path */
    private array $routes = [];

    /**
     * Registers a route.
     *
     * A path without {param} tokens matches only itself.
     *
     * @param string $method HTTP method
     * @param string $path URL path
     * @param callable $handler Handler function
     * @param bool $exact Whether the path is matched literally even with {param} tokens in it
     */
    public function register(string $method, string $path, callable $handler, bool $exact = false): void
    {
        $method = strtoupper($method);

        if (!isset($this->routes[$method])) {
            $this->routes[$method] = [];
        }

        $this->routes[$method][$path] = [
            'method' => $method,
            'path' => $path,
            'handler' => $handler,
            'pattern' => $exact || preg_match(self::PARAM_TOKEN_PATTERN, $path) !== 1
                ? null
                : $this->compilePattern($path),
        ];
    }

    /**
     * Match a route for given method and path.
     *
     * @param string $method HTTP method
     * @param string $path URL path
     * @return ?array<string, mixed> Route data (method, path, handler, pattern, params) or null if not found
     */
    public function match(string $method, string $path): ?array
    {
        $method = strtoupper($method);

        if (!isset($this->routes[$method])) {
            return null;
        }

        // Try exact match first
        if (isset($this->routes[$method][$path])) {
            return $this->routes[$method][$path];
        }

        // Try pattern matching
        foreach ($this->routes[$method] as $route) {
            if ($route['pattern'] !== null && preg_match($route['pattern'], $path, $matches)) {
                $route['params'] = $matches;
                return $route;
            }
        }

        return null;
    }

    /**
     * Compiles path pattern to regex.
     *
     * Each {param} token of a path like /user/{id} takes one path segment or a part of it;
     * everything between the tokens matches literally.
     *
     * @param string $path Route path
     * @return string Regex pattern
     */
    private function compilePattern(string $path): string
    {
        $compiled = '';
        foreach (preg_split(self::PARAM_TOKEN_PATTERN, $path, -1, PREG_SPLIT_DELIM_CAPTURE) as $part) {
            $compiled .= preg_match(self::PARAM_TOKEN_PATTERN, $part) === 1 ? '([^/]+)' : preg_quote($part, '#');
        }

        return '#^' . $compiled . '$#D';
    }

    /**
     * Returns all registered routes.
     *
     * @return array<string, array<string, array<string, mixed>>> Routes by method and path
     */
    public function getRoutes(): array
    {
        return $this->routes;
    }
}
