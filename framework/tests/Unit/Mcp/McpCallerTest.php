<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Closure;
use Hilos\Core\Exception\LogicException;
use Hilos\Hilos;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpCaller;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Who a caller is and what access that caller has at the moment of asking. */
final class McpCallerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Hilos::resetBrowser();
    }

    protected function tearDown(): void
    {
        Hilos::resetBrowser();
        parent::tearDown();
    }

    public function testGuestHasGuestAccessAndCostsNoRead(): void
    {
        $browser = McpRightsBrowser::mount(7);
        $caller = McpCaller::guest(McpAddress::ADMIN);

        self::assertSame(McpAddress::ADMIN, $caller->address);
        self::assertNull($caller->userId);
        self::assertSame(McpAccess::GUEST, $caller->access());
        self::assertSame([], $browser->askedUserIds);
    }

    public function testPersonWithoutTheRightHasUserAccess(): void
    {
        $browser = McpRightsBrowser::mount(8);
        $caller = McpCaller::person(McpAddress::SITE, 7);

        self::assertSame(McpAddress::SITE, $caller->address);
        self::assertSame(7, $caller->userId);
        self::assertSame(McpAccess::USER, $caller->access());
        self::assertSame([7], $browser->askedUserIds);
    }

    public function testAdministratorHasAdminAccess(): void
    {
        McpRightsBrowser::mount(7);

        self::assertSame(McpAccess::ADMIN, McpCaller::person(McpAddress::ADMIN, 7)->access());
    }

    public function testWithoutABrowserContextAPersonIsNotAnAdministrator(): void
    {
        self::assertNull(Hilos::$browser);
        self::assertSame(McpAccess::USER, McpCaller::person(McpAddress::ADMIN, 7)->access());
    }

    public function testEveryQuestionReadsTheRightsAnew(): void
    {
        $browser = McpRightsBrowser::mount();
        $caller = McpCaller::person(McpAddress::ADMIN, 7);
        self::assertSame(McpAccess::USER, $caller->access());

        $browser->administratorIds = [7];
        self::assertSame(McpAccess::ADMIN, $caller->access());

        $browser->administratorIds = [];
        self::assertSame(McpAccess::USER, $caller->access());
        self::assertSame([7, 7, 7], $browser->askedUserIds);
    }

    /** @return iterable<string, array{Closure(): McpCaller}> Callers built with both addresses at once */
    public static function callersWithoutASingleAddress(): iterable
    {
        yield 'guest' => [static fn (): McpCaller => McpCaller::guest(McpAddress::BOTH)];
        yield 'person' => [static fn (): McpCaller => McpCaller::person(McpAddress::BOTH, 7)];
    }

    /** @param Closure(): McpCaller $build Builds the caller */
    #[DataProvider('callersWithoutASingleAddress')]
    public function testCallerComesThroughASingleAddress(Closure $build): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('An MCP caller comes through a single address: site or admin.');

        $build();
    }
}
