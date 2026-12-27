<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Protocol\McpServerInfo;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureAgent;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a client learns from server/discover. */
final class SiteMcpDiscoverTest extends TestCase
{
    public function testDescribesTheServer(): void
    {
        $reply = SiteMcpFixtureRequest::modern(McpRpcMethod::SERVER_DISCOVER)->answerFrom(new SiteMcpFixtureAgent());

        self::assertSame(
            '{"jsonrpc":"2.0","id":1,"result":{"resultType":"complete","supportedVersions":["2026-07-28","2025-11-25"],"capabilities":{"tools":{}},'
            . '"ttlMs":3600000,"cacheScope":"public","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"hilos","version":"'
            . self::packageVersion() . '"}}}}',
            $reply->body,
        );
    }

    public function testAnswersWithUncachedJson(): void
    {
        $reply = SiteMcpFixtureRequest::modern(McpRpcMethod::SERVER_DISCOVER)->answerFrom(new SiteMcpFixtureAgent());

        self::assertSame(200, $reply->status);
        self::assertSame(['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], $reply->headers);
    }

    /** @return iterable<string, array{string|int, string}> Request id and the same id in the answer's bytes */
    public static function requestIds(): iterable
    {
        yield 'number' => [7, '"id":7,'];
        yield 'zero' => [0, '"id":0,'];
        yield 'text' => ['discover-7', '"id":"discover-7",'];
        yield 'text of digits' => ['7', '"id":"7",'];
    }

    #[DataProvider('requestIds')]
    public function testReturnsTheIdInTheTypeItCameIn(string|int $id, string $member): void
    {
        $reply = SiteMcpFixtureRequest::modern(McpRpcMethod::SERVER_DISCOVER, id: $id)->answerFrom(new SiteMcpFixtureAgent());

        self::assertStringContainsString($member, $reply->body);
    }

    public function testCapabilitiesAreAnObjectWhileTheServerHasNone(): void
    {
        $reply = SiteMcpFixtureRequest::modern(McpRpcMethod::SERVER_DISCOVER)->answerFrom(new SiteMcpFixtureAgent());

        self::assertStringContainsString('"capabilities":{"tools":{}}', $reply->body);
    }

    public function testVersionIsTheOneOfTheFrameworkPackage(): void
    {
        self::assertSame(['name' => 'hilos', 'version' => self::packageVersion()], McpServerInfo::describe());
    }

    /** @return string Version declared by the framework's own composer.json */
    private static function packageVersion(): string
    {
        $package = json_decode((string)file_get_contents(dirname(__DIR__, 4) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);

        return $package['version'];
    }
}
