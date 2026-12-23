<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Hilos;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which operations of the catalog a caller sees at an address. */
final class McpOperationVisibilityTest extends TestCase
{
    private const int ADMINISTRATOR_ID = 7;
    private const int PERSON_ID = 8;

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

    /** @return iterable<string, array{McpAddress, int|null, list<string>, list<int>}> Address, caller, visible names and rights read */
    public static function callers(): iterable
    {
        yield 'guest on the site' => [McpAddress::SITE, null, ['run_change', 'find_operation', 'stock'], []];
        yield 'person on the site' => [
            McpAddress::SITE, self::PERSON_ID, ['run_change', 'find_operation', 'orders', 'stock', 'returns'], [self::PERSON_ID],
        ];
        yield 'administrator on the site' => [
            McpAddress::SITE, self::ADMINISTRATOR_ID, ['run_change', 'find_operation', 'orders', 'stock', 'returns'], [self::ADMINISTRATOR_ID],
        ];
        yield 'guest in the admin' => [McpAddress::ADMIN, null, ['run_change', 'find_operation'], []];
        yield 'person in the admin' => [McpAddress::ADMIN, self::PERSON_ID, ['run_change', 'find_operation'], [self::PERSON_ID]];
        yield 'administrator in the admin' => [
            McpAddress::ADMIN, self::ADMINISTRATOR_ID, ['run_change', 'nodes', 'find_operation', 'audit'], [self::ADMINISTRATOR_ID],
        ];
    }

    /**
     * @param McpAddress $address Address the caller came through
     * @param int|null $userId Person, or null for a guest
     * @param list<string> $names Visible names in declaration order
     * @param list<int> $askedUserIds Rights read to answer
     */
    #[DataProvider('callers')]
    public function testCallerSeesTheOperationsOfTheAddressWithinTheirAccess(
        McpAddress $address,
        ?int $userId,
        array $names,
        array $askedUserIds,
    ): void {
        $browser = McpRightsBrowser::mount(self::ADMINISTRATOR_ID);
        $visible = self::catalog()->visibleTo($userId === null ? McpCaller::guest($address) : McpCaller::person($address, $userId));

        self::assertTrue(array_is_list($visible));
        self::assertSame($names, array_column($visible, 'name'));
        self::assertSame($askedUserIds, $browser->askedUserIds);
    }

    public function testRightsAreNotReadWhenTheAddressOffersOnlyGuestOperations(): void
    {
        $browser = McpRightsBrowser::mount(self::ADMINISTRATOR_ID);
        $catalog = McpTestOperations::catalog([
            McpTestOperations::operation('audit', McpAddress::ADMIN, McpAccess::ADMIN),
            McpTestOperations::operation('stock', McpAddress::SITE, McpAccess::GUEST),
        ]);

        $visible = $catalog->visibleTo(McpCaller::person(McpAddress::SITE, self::PERSON_ID));

        self::assertSame(['stock'], array_column($visible, 'name'));
        self::assertSame([], $browser->askedUserIds);
    }

    public function testTheNextListFollowsAChangedRight(): void
    {
        $browser = McpRightsBrowser::mount(self::ADMINISTRATOR_ID);
        $catalog = self::catalog();
        $caller = McpCaller::person(McpAddress::ADMIN, self::ADMINISTRATOR_ID);
        self::assertSame(['run_change', 'nodes', 'find_operation', 'audit'], array_column($catalog->visibleTo($caller), 'name'));

        $browser->administratorIds = [];

        self::assertSame(['run_change', 'find_operation'], array_column($catalog->visibleTo($caller), 'name'));
    }

    /** @return McpOperationCatalog Operations of every address and access, mixed in declaration order */
    private static function catalog(): McpOperationCatalog
    {
        return McpTestOperations::catalog([
            McpTestOperations::operation('orders', McpAddress::SITE, McpAccess::USER),
            McpTestOperations::operation('audit', McpAddress::ADMIN, McpAccess::ADMIN),
            McpTestOperations::operation('stock', McpAddress::SITE, McpAccess::GUEST),
            McpTestOperations::operation('returns', McpAddress::SITE, McpAccess::USER),
        ], [
            McpTestOperations::service('run_change', McpLevel::CHANGE),
            McpTestOperations::operation('nodes', McpAddress::ADMIN, McpAccess::ADMIN),
            McpTestOperations::service('find_operation', McpLevel::READ),
        ]);
    }
}
