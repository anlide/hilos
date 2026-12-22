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
    /** @var array<string, array<string, array<string, mixed>>> routes by method and path */
    private array $routes = [];

    /**
     * Registers a route.
     *
     * @param string $method HTTP method
     * @param string $path URL path
     * @param callable $handler Handler function
     * @param bool $exact Whether the path is matched literally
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
            'pattern' => $exact ? null : $this->compilePattern($path),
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
     * Converts route path like /user/{id} to regex pattern.
     *
     * @param string $path Route path
     * @return string Regex pattern
     */
    private function compilePattern(string $path): string
    {
        // Convert /user/{id} to /user/([^/]+)
        $pattern = preg_replace('/\{([a-zA-Z0-9_]+)}/', '([^/]+)', $path);

        // Escape slashes and add anchors
        $pattern = '#^' . $pattern . '$#';

        return $pattern;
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
