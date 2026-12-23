<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Closure;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpAdmittedCall;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationCatalog;
use Hilos\Mcp\McpOutcome;
use Hilos\Mcp\McpParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which calls are admitted, and the outcome of each refusal. */
final class McpAdmittedCallTest extends TestCase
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

    public function testOutcomesHaveTheAgreedValues(): void
    {
        self::assertSame(
            ['sign_in_required', 'forbidden', 'wrong_level', 'invalid_parameters', 'not_found'],
            array_column(McpOutcome::cases(), 'value'),
        );
    }

    /** @return iterable<string, array{McpCaller, string, array<array-key, mixed>, McpOutcome, string}> Refused direct calls */
    public static function refusedDirectCalls(): iterable
    {
        $siteGuest = McpCaller::guest(McpAddress::SITE);
        $adminGuest = McpCaller::guest(McpAddress::ADMIN);
        $sitePerson = McpCaller::person(McpAddress::SITE, self::PERSON_ID);
        $adminPerson = McpCaller::person(McpAddress::ADMIN, self::PERSON_ID);
        $siteAdministrator = McpCaller::person(McpAddress::SITE, self::ADMINISTRATOR_ID);
        $administrator = McpCaller::person(McpAddress::ADMIN, self::ADMINISTRATOR_ID);

        yield 'no such name' => [$sitePerson, 'stok', [], McpOutcome::NOT_FOUND, 'Operation "stok" was not found.'];
        yield 'name typed in another encoding' => [
            $sitePerson, "\xf1\xea\xeb\xe0\xe4", [], McpOutcome::NOT_FOUND, 'Operation "' . str_repeat("\u{fffd}", 5) . '" was not found.',
        ];
        yield 'admin operation on the site' => [$siteAdministrator, 'audit', [], McpOutcome::NOT_FOUND, 'Operation "audit" was not found.'];
        yield 'site operation in the admin' => [$administrator, 'stock', [], McpOutcome::NOT_FOUND, 'Operation "stock" was not found.'];
        yield 'operation of the other address comes before sign-in' => [
            $siteGuest, 'audit', [], McpOutcome::NOT_FOUND, 'Operation "audit" was not found.',
        ];
        yield 'guest asks for a user operation' => [
            $siteGuest, 'order', ['id' => 5], McpOutcome::SIGN_IN_REQUIRED, 'Operation "order" requires sign-in.',
        ];
        yield 'guest asks for an admin operation' => [
            $adminGuest, 'audit', [], McpOutcome::SIGN_IN_REQUIRED, 'Operation "audit" requires sign-in.',
        ];
        yield 'person without the right' => [$adminPerson, 'audit', [], McpOutcome::FORBIDDEN, 'Operation "audit" requires admin access.'];
        yield 'operation is not offered directly' => [
            $sitePerson, 'order_cancel', ['id' => 5], McpOutcome::WRONG_LEVEL,
            'Operation "order_cancel" cannot be called directly. Run it at the change level.',
        ];
        yield 'required argument forgotten' => [
            $sitePerson, 'order', [], McpOutcome::INVALID_PARAMETERS, 'Parameter "id" is required.',
        ];
        yield 'sign-in comes before the arguments' => [
            $siteGuest, 'order', ['id' => 'five'], McpOutcome::SIGN_IN_REQUIRED, 'Operation "order" requires sign-in.',
        ];
        yield 'sign-in comes before the level' => [
            $siteGuest, 'order_cancel', ['id' => 5], McpOutcome::SIGN_IN_REQUIRED, 'Operation "order_cancel" requires sign-in.',
        ];
        yield 'the right comes before the level' => [
            $adminPerson, 'account_delete', [], McpOutcome::FORBIDDEN, 'Operation "account_delete" requires admin access.',
        ];
        yield 'the level comes before the arguments' => [
            $sitePerson, 'order_cancel', ['id' => 'five'], McpOutcome::WRONG_LEVEL,
            'Operation "order_cancel" cannot be called directly. Run it at the change level.',
        ];
    }

    /**
     * @param McpCaller $caller Who calls
     * @param string $name Called operation
     * @param array<array-key, mixed> $arguments Arguments of the call
     * @param McpOutcome $outcome Expected outcome
     * @param string $error Expected only diagnostic
     */
    #[DataProvider('refusedDirectCalls')]
    public function testDirectCallIsRefused(McpCaller $caller, string $name, array $arguments, McpOutcome $outcome, string $error): void
    {
        McpRightsBrowser::mount(self::ADMINISTRATOR_ID);

        self::assertRefused($outcome, $error, static fn () => McpAdmittedCall::direct(self::catalog(), $caller, $name, $arguments));
    }

    /** @return iterable<string, array{McpCaller, McpLevel, string, array<array-key, mixed>, McpOutcome, string}> Refused runs */
    public static function refusedRuns(): iterable
    {
        $siteGuest = McpCaller::guest(McpAddress::SITE);
        $sitePerson = McpCaller::person(McpAddress::SITE, self::PERSON_ID);
        $adminPerson = McpCaller::person(McpAddress::ADMIN, self::PERSON_ID);

        yield 'no such target' => [
            $sitePerson, McpLevel::READ, 'orders/stock', [], McpOutcome::NOT_FOUND, 'Operation "orders/stock" was not found.',
        ];
        yield 'target of the other address' => [
            McpCaller::person(McpAddress::SITE, self::ADMINISTRATOR_ID), McpLevel::READ, 'audit', [],
            McpOutcome::NOT_FOUND, 'Operation "audit" was not found.',
        ];
        yield 'guest runs a user operation' => [
            $siteGuest, McpLevel::CHANGE, 'order_cancel', ['id' => 5], McpOutcome::SIGN_IN_REQUIRED, 'Operation "order_cancel" requires sign-in.',
        ];
        yield 'guest runs an admin operation' => [
            McpCaller::guest(McpAddress::ADMIN), McpLevel::DELETE, 'account_delete', [],
            McpOutcome::SIGN_IN_REQUIRED, 'Operation "account_delete" requires sign-in.',
        ];
        yield 'person without the right' => [
            $adminPerson, McpLevel::DELETE, 'account_delete', [], McpOutcome::FORBIDDEN, 'Operation "account_delete" requires admin access.',
        ];
        yield 'target is a service operation of the same level' => [
            $siteGuest, McpLevel::READ, 'find_operation', [], McpOutcome::WRONG_LEVEL,
            'Operation "find_operation" is a service operation and can only be called directly.',
        ];
        yield 'argument of another type' => [
            $sitePerson, McpLevel::CHANGE, 'order_cancel', ['id' => 'five'], McpOutcome::INVALID_PARAMETERS,
            'Parameter "id" must be of type integer.',
        ];
        yield 'sign-in comes before the level' => [
            $siteGuest, McpLevel::DELETE, 'order_cancel', ['id' => 5], McpOutcome::SIGN_IN_REQUIRED, 'Operation "order_cancel" requires sign-in.',
        ];
        yield 'the level comes before the arguments' => [
            $sitePerson, McpLevel::READ, 'order_cancel', ['id' => 'five'], McpOutcome::WRONG_LEVEL,
            'Operation "order_cancel" has the change level and cannot run at the read level.',
        ];
    }

    /**
     * @param McpCaller $caller Who calls
     * @param McpLevel $level Level of the runner
     * @param string $target Target operation
     * @param array<array-key, mixed> $arguments Arguments of the target
     * @param McpOutcome $outcome Expected outcome
     * @param string $error Expected only diagnostic
     */
    #[DataProvider('refusedRuns')]
    public function testRunIsRefused(
        McpCaller $caller,
        McpLevel $level,
        string $target,
        array $arguments,
        McpOutcome $outcome,
        string $error,
    ): void {
        McpRightsBrowser::mount(self::ADMINISTRATOR_ID);

        self::assertRefused($outcome, $error, static fn () => McpAdmittedCall::run(self::catalog(), $caller, $level, $target, $arguments));
    }

    /** @return iterable<string, array{McpLevel, McpLevel}> Every level of a runner against every level of a target */
    public static function levelPairs(): iterable
    {
        foreach (McpLevel::cases() as $run) {
            foreach (McpLevel::cases() as $target) {
                yield "{$run->value} runs {$target->value}" => [$run, $target];
            }
        }
    }

    /**
     * @param McpLevel $run Level of the runner
     * @param McpLevel $target Level of the target
     */
    #[DataProvider('levelPairs')]
    public function testRunAdmitsOnlyATargetOfItsOwnLevel(McpLevel $run, McpLevel $target): void
    {
        $catalog = McpTestOperations::catalog([
            McpTestOperations::operation('target', McpAddress::SITE, McpAccess::GUEST, $target, direct: false),
        ]);
        $call = static fn (): McpAdmittedCall => McpAdmittedCall::run($catalog, McpCaller::guest(McpAddress::SITE), $run, 'target', []);

        if ($run === $target) {
            self::assertSame($catalog->find('target'), $call()->operation);
            return;
        }
        self::assertRefused(
            McpOutcome::WRONG_LEVEL,
            "Operation \"target\" has the {$target->value} level and cannot run at the {$run->value} level.",
            $call,
        );
    }

    public function testDirectCallCarriesTheOperationTheArgumentsAndTheCaller(): void
    {
        McpRightsBrowser::mount();
        $catalog = self::catalog();
        $caller = McpCaller::person(McpAddress::SITE, self::PERSON_ID);

        $call = McpAdmittedCall::direct($catalog, $caller, 'order', ['id' => 5]);

        self::assertSame($catalog->find('order'), $call->operation);
        self::assertSame(['id' => 5], $call->arguments);
        self::assertSame($caller, $call->caller);
    }

    public function testRunCarriesTheTargetItsArgumentsAndTheCaller(): void
    {
        McpRightsBrowser::mount(self::ADMINISTRATOR_ID);
        $catalog = self::catalog();
        $caller = McpCaller::person(McpAddress::SITE, self::PERSON_ID);

        $call = McpAdmittedCall::run($catalog, $caller, McpLevel::CHANGE, 'order_cancel', ['id' => 5]);

        self::assertSame('order_cancel', $call->operation->name);
        self::assertSame($catalog->find('order_cancel'), $call->operation);
        self::assertSame(['id' => 5], $call->arguments);
        self::assertSame($caller, $call->caller);
    }

    public function testServiceOperationsAreCalledDirectlyAtBothAddressesWithoutReadingRights(): void
    {
        $browser = McpRightsBrowser::mount(self::ADMINISTRATOR_ID);
        $catalog = self::catalog();

        foreach ([McpAddress::SITE, McpAddress::ADMIN] as $address) {
            $call = McpAdmittedCall::direct($catalog, McpCaller::person($address, self::PERSON_ID), 'find_operation', []);
            self::assertSame('find_operation', $call->operation->name);
        }
        self::assertSame([], $browser->askedUserIds);
    }

    public function testTheNextCallIsCheckedAgainAfterTheRightWasWithdrawn(): void
    {
        $browser = McpRightsBrowser::mount(self::ADMINISTRATOR_ID);
        $catalog = self::catalog();
        $caller = McpCaller::person(McpAddress::ADMIN, self::ADMINISTRATOR_ID);
        self::assertSame('audit', McpAdmittedCall::direct($catalog, $caller, 'audit', [])->operation->name);

        $browser->administratorIds = [];

        self::assertRefused(
            McpOutcome::FORBIDDEN,
            'Operation "audit" requires admin access.',
            static fn () => McpAdmittedCall::direct($catalog, $caller, 'audit', []),
        );
    }

    public function testAFailedReadOfTheRightsIsNotARefusal(): void
    {
        $browser = McpRightsBrowser::mount(self::ADMINISTRATOR_ID);
        $browser->failure = new DatabaseException('The person table did not answer.');

        $this->expectExceptionObject($browser->failure);

        McpAdmittedCall::direct(self::catalog(), McpCaller::person(McpAddress::ADMIN, self::ADMINISTRATOR_ID), 'audit', []);
    }

    /** @return McpOperationCatalog Two service operations and a small shop with an admin side */
    private static function catalog(): McpOperationCatalog
    {
        $id = McpTestOperations::parameter('id', McpParameterType::INTEGER);

        return McpTestOperations::catalog([
            McpTestOperations::operation('stock', McpAddress::SITE, McpAccess::GUEST),
            McpTestOperations::operation('order', McpAddress::SITE, McpAccess::USER, parameters: [$id]),
            McpTestOperations::operation('order_cancel', McpAddress::SITE, McpAccess::USER, McpLevel::CHANGE, false, [$id]),
            McpTestOperations::operation('audit', McpAddress::ADMIN, McpAccess::ADMIN),
            McpTestOperations::operation('account_delete', McpAddress::ADMIN, McpAccess::ADMIN, McpLevel::DELETE, false),
        ], [
            McpTestOperations::service('find_operation', McpLevel::READ),
            McpTestOperations::service('run_read', McpLevel::READ),
        ]);
    }

    /**
     * @param McpOutcome $outcome Expected outcome
     * @param string $error Expected only diagnostic
     * @param Closure(): McpAdmittedCall $call Call under test
     */
    private static function assertRefused(McpOutcome $outcome, string $error, Closure $call): void
    {
        try {
            $call();
            self::fail('Expected the call to be refused.');
        } catch (McpCallRefusedException $refusal) {
            self::assertSame($outcome, $refusal->outcome);
            self::assertSame([$error], $refusal->errors);
        }
    }
}
