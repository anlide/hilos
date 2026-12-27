<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Keeps the shop's exact Site MCP path connected to the HTTP daemon at each entry point.
 */
final class ShopMcpProxyTest extends TestCase
{
    public function testViteSendsOnlyTheExactMcpPathToTheDataExportHttpTarget(): void
    {
        $vite = $this->projectFile('frontend/vite.config.ts');
        $dataExportTarget = $this->viteProxyBody($vite, "'/_hilos/data-export'");
        $mcpTarget = $this->viteProxyBody($vite, "'^/mcp(?:[?]|$)'");

        self::assertSame($dataExportTarget, $mcpTarget);
        self::assertStringContainsString('env.VITE_DATA_EXPORT_TARGET ||', $mcpTarget);
        self::assertStringContainsString('http://ecommerce-shop-daemon-local:8090', $mcpTarget);
    }

    public function testOrdinaryNginxSendsTheExactMcpPathToTheDaemon(): void
    {
        $nginx = $this->projectFile('docker/nginx.conf.template');
        $mcpLocation = $this->mcpNginxLocation($nginx);

        self::assertSame(1, substr_count($nginx, 'location = /mcp {'));
        self::assertStringContainsString(
            'proxy_pass http://${FRONTEND_HTML_UPSTREAM}:8090;',
            $mcpLocation,
        );
    }

    public function testClusterNginxSendsTheExactMcpPathToItsSelectedHttpDaemon(): void
    {
        $nginx = $this->projectFile('docker/nginx.cluster.conf.template');
        $mcpLocation = $this->mcpNginxLocation($nginx);

        self::assertSame(1, substr_count($nginx, 'location = /mcp {'));
        self::assertStringContainsString('map $cookie_hilos_stand_master $hilos_stand_http {', $nginx);
        self::assertStringContainsString("if (\$hilos_stand_http = '') { return 421; }", $mcpLocation);
        self::assertStringContainsString('proxy_pass http://$hilos_stand_http;', $mcpLocation);
        self::assertStringContainsString(
            'add_header X-Hilos-Stand-Master $upstream_addr always;',
            $mcpLocation,
        );
    }

    private function projectFile(string $relativePath): string
    {
        $contents = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
        self::assertIsString($contents, "{$relativePath} must be readable");

        return $contents;
    }

    private function viteProxyBody(string $source, string $key): string
    {
        $found = preg_match(
            '/^[ \t]*' . preg_quote($key, '/') . '[ \t]*:[ \t]*\{(?<body>.*?)^[ \t]*\},/ms',
            $source,
            $matches,
        );
        self::assertSame(1, $found, "Vite proxy entry {$key} must exist");

        return $matches['body'];
    }

    private function mcpNginxLocation(string $source): string
    {
        $found = preg_match(
            '/location = \/mcp\s*\{(?<body>.*?)^\s*\}\s*location /ms',
            $source,
            $matches,
        );
        self::assertSame(1, $found, 'The exact /mcp nginx location must exist');

        return $matches[0];
    }
}
