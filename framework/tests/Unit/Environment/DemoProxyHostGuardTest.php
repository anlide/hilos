<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Environment;

use PHPUnit\Framework\TestCase;

/**
 * Holds every demo's proxies to handing the daemon the address the browser asked for.
 *
 * An installation declares its public addresses in HILOS_ORIGINS, and a request is matched
 * against them by its Host header, port included. So a proxy standing in front of the daemon has
 * to pass Host on as it came. Nginx has three near misses: `$host` drops the port,
 * `$server_port` is the port inside the container rather than the published one, and a proxied
 * location without the line at all sends the name of its upstream. A development proxy has one,
 * `changeOrigin`, which puts the address of the target in place of the browser's. Every page
 * still opens with any of them as long as nothing matches the address, which is why the files
 * are checked here.
 *
 * Read line by line on purpose, as the compose guard beside it is: neither the nginx blocks nor
 * the TypeScript are parsed. One spelling is accepted and everything else is answered with what
 * to write instead. The count of proxied locations stands in for the blocks: a file naming fewer
 * addresses than it has `proxy_pass` left one of them to the default of nginx.
 *
 * A demo arrives through the glob, and a demo without a `docker/` or a `frontend/` directory is
 * skipped in silence.
 */
final class DemoProxyHostGuardTest extends TestCase
{
    /** The one spelling in which an nginx file hands the browser's address on. */
    private const string HOST_LINE = 'proxy_set_header Host $http_host;';

    /** Nginx files of one demo, relative to its directory. */
    private const string NGINX_FILES = 'docker/nginx*.conf*';

    /** Development proxy configurations of one demo, relative to its directory: Vite's and Angular's. */
    private const array DEVELOPMENT_PROXY_FILES = ['frontend/vite.config.ts', 'frontend/proxy.conf.json'];

    /** The option by which a development proxy replaces Host with the address of its target. */
    private const string ADDRESS_REWRITE = 'changeOrigin';

    /**
     * Every line naming the address in an nginx file hands on the header as the browser sent it.
     *
     * @return void
     */
    public function testNginxHandsTheHostHeaderOnAsItCame(): void
    {
        $hostLines = 0;

        foreach ($this->demoFiles(self::NGINX_FILES) as $relativePath => $path) {
            foreach ($this->configurationLines($path) as $number => $line) {
                if (preg_match('/\bproxy_set_header\s+["\']?Host(?![\w-])/i', $line) !== 1) {
                    continue;
                }

                $hostLines++;
                $this->assertSame(
                    self::HOST_LINE,
                    $line,
                    "{$relativePath}:{$number}: write `" . self::HOST_LINE . '` here, on a line of its own. Only $http_host is the'
                    . ' header as the browser sent it: $host drops the port, and $server_port is the port inside the container'
                );
            }
        }

        $this->assertGreaterThan(
            0,
            $hostLines,
            'no Host line was found in demo/*/' . self::NGINX_FILES . ' - the reader stopped seeing them'
        );
    }

    /**
     * An nginx file names the address as many times as it proxies.
     *
     * @return void
     */
    public function testEveryProxiedLocationNamesTheHostHeader(): void
    {
        $proxied = 0;

        foreach ($this->demoFiles(self::NGINX_FILES) as $relativePath => $path) {
            $lines = $this->configurationLines($path);
            $passes = count(preg_grep('/\bproxy_pass\s/', $lines) ?: []);

            $proxied += $passes;
            $this->assertCount(
                $passes,
                array_keys($lines, self::HOST_LINE, true),
                "{$relativePath}: write `" . self::HOST_LINE . '` beside every `proxy_pass`, once for each. Without it nginx sends the'
                . ' daemon the name of the upstream instead of the address the browser asked for'
            );
        }

        $this->assertGreaterThan(
            0,
            $proxied,
            'no proxy_pass was found in demo/*/' . self::NGINX_FILES . ' - the reader stopped seeing them'
        );
    }

    /**
     * No development proxy puts the address of its target in place of the browser's.
     *
     * @return void
     */
    public function testDevelopmentProxiesKeepTheHostHeader(): void
    {
        foreach (self::DEVELOPMENT_PROXY_FILES as $pattern) {
            $files = $this->demoFiles($pattern);
            $this->assertNotSame([], $files, "no demo/*/{$pattern} was found - the reader stopped seeing them");

            foreach ($files as $relativePath => $path) {
                foreach (explode("\n", $this->textOf($path)) as $index => $line) {
                    $this->assertStringNotContainsString(
                        self::ADDRESS_REWRITE,
                        $line,
                        "{$relativePath}:" . ($index + 1) . ': remove ' . self::ADDRESS_REWRITE . ' and leave the entry with its target'
                        . ' alone. The option sends the daemon the address of the target instead of the one the browser asked for'
                    );
                }
            }
        }
    }

    /**
     * Files of every demo matching one pattern.
     *
     * @param string $pattern Glob pattern relative to a demo's directory
     * @return array<string, string> Repository-relative path => absolute path
     */
    private function demoFiles(string $pattern): array
    {
        $root = $this->repositoryRoot();
        $files = [];

        foreach (glob("{$root}/demo/*/{$pattern}") ?: [] as $path) {
            $files[substr($path, strlen($root) + 1)] = $path;
        }

        return $files;
    }

    /**
     * Trimmed lines of one nginx file, its comment lines left out.
     *
     * @param string $path Absolute path of the file
     * @return array<int, string> Line number, counted from one => the line without its indentation
     */
    private function configurationLines(string $path): array
    {
        $lines = [];

        foreach (explode("\n", $this->textOf($path)) as $index => $line) {
            $trimmed = trim($line);
            if (!str_starts_with($trimmed, '#')) {
                $lines[$index + 1] = $trimmed;
            }
        }

        return $lines;
    }

    /**
     * @param string $path Absolute path of the file
     * @return string Whole text of the file
     */
    private function textOf(string $path): string
    {
        $text = file_get_contents($path);
        $this->assertIsString($text, "{$path} is unreadable");

        return $text;
    }

    /**
     * @return string Absolute path of the repository root
     */
    private function repositoryRoot(): string
    {
        return dirname(__DIR__, 4);
    }
}
