<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpAdmittedCall;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpOutcome;
use Hilos\Mcp\McpParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** How the arguments of a call are matched against the declared parameters. */
final class McpArgumentsTest extends TestCase
{
    /** @return iterable<string, array{McpParameterType, mixed}> Values that belong to the declared type */
    public static function acceptedValues(): iterable
    {
        yield 'text' => [McpParameterType::STRING, 'clay pot'];
        yield 'empty text' => [McpParameterType::STRING, ''];
        yield 'digits as text' => [McpParameterType::STRING, '42'];
        yield 'zero' => [McpParameterType::INTEGER, 0];
        yield 'negative integer' => [McpParameterType::INTEGER, -3];
        yield 'fraction' => [McpParameterType::NUMBER, 1.5];
        yield 'integer as a number' => [McpParameterType::NUMBER, 2];
        yield 'true' => [McpParameterType::BOOLEAN, true];
        yield 'false' => [McpParameterType::BOOLEAN, false];
        yield 'object' => [McpParameterType::OBJECT, ['color' => 'red']];
        yield 'object without fields' => [McpParameterType::OBJECT, []];
    }

    /**
     * @param McpParameterType $type Declared type
     * @param mixed $value Supplied value
     */
    #[DataProvider('acceptedValues')]
    public function testValueOfTheDeclaredTypeIsKeptAsReceived(McpParameterType $type, mixed $value): void
    {
        $call = self::call([McpTestOperations::parameter('value', $type)], ['value' => $value]);

        self::assertSame(['value' => $value], $call->arguments);
    }

    /** @return iterable<string, array{McpParameterType, mixed}> Values of another type, none of which is converted */
    public static function rejectedValues(): iterable
    {
        yield 'integer for a string' => [McpParameterType::STRING, 42];
        yield 'digits for an integer' => [McpParameterType::INTEGER, '42'];
        yield 'whole fraction for an integer' => [McpParameterType::INTEGER, 2.0];
        yield 'digits for a number' => [McpParameterType::NUMBER, '1.5'];
        yield 'boolean for a number' => [McpParameterType::NUMBER, true];
        yield 'one for a boolean' => [McpParameterType::BOOLEAN, 1];
        yield 'word for a boolean' => [McpParameterType::BOOLEAN, 'true'];
        yield 'list for an object' => [McpParameterType::OBJECT, ['red', 'blue']];
        yield 'text for an object' => [McpParameterType::OBJECT, 'red'];
        foreach (McpParameterType::cases() as $type) {
            yield "null for {$type->value}" => [$type, null];
        }
    }

    /**
     * @param McpParameterType $type Declared type
     * @param mixed $value Supplied value
     */
    #[DataProvider('rejectedValues')]
    public function testValueOfAnotherTypeIsRefused(McpParameterType $type, mixed $value): void
    {
        self::assertSame(
            ["Parameter \"value\" must be of type {$type->value}."],
            self::errors([McpTestOperations::parameter('value', $type)], ['value' => $value]),
        );
    }

    public function testForgottenRequiredParameterIsRefused(): void
    {
        self::assertSame(
            ['Parameter "url" is required.'],
            self::errors([McpTestOperations::parameter('url', McpParameterType::STRING)], []),
        );
    }

    public function testOptionalParameterMayBeOmittedButNotNull(): void
    {
        $parameters = [
            McpTestOperations::parameter('url', McpParameterType::STRING),
            McpTestOperations::parameter('limit', McpParameterType::INTEGER, required: false),
        ];

        self::assertSame(['url' => '/product/clay-pot'], self::call($parameters, ['url' => '/product/clay-pot'])->arguments);
        self::assertSame(
            ['Parameter "limit" must be of type integer.'],
            self::errors($parameters, ['url' => '/product/clay-pot', 'limit' => null]),
        );
    }

    public function testMisspelledParameterNameIsRefused(): void
    {
        self::assertSame(
            ['Parameter "lable" is not declared.'],
            self::errors([McpTestOperations::parameter('label', McpParameterType::STRING, required: false)], ['lable' => 'Clay pot']),
        );
    }

    public function testValuesWithoutNamesAreRefused(): void
    {
        self::assertSame(
            ['Arguments must be an object with named values, not a list.'],
            self::errors([McpTestOperations::parameter('url', McpParameterType::STRING)], ['/product/clay-pot']),
        );
    }

    public function testOperationWithoutParametersTakesNoArguments(): void
    {
        self::assertSame([], self::call([], [])->arguments);
        self::assertSame(['Parameter "limit" is not declared.'], self::errors([], ['limit' => 10]));
    }

    public function testDigitsAreAnOrdinaryParameterName(): void
    {
        $parameters = [McpTestOperations::parameter('7', McpParameterType::STRING)];

        self::assertSame(['7' => 'Sunday'], self::call($parameters, json_decode('{"7":"Sunday"}', true))->arguments);
        self::assertSame(
            ['Parameter "7" is required.', 'Parameter "8" is not declared.'],
            self::errors($parameters, json_decode('{"8":"Monday"}', true)),
        );
    }

    public function testEveryMismatchIsReportedInDeclarationOrderThenTheUndeclaredNames(): void
    {
        $refusal = self::refusal([
            McpTestOperations::parameter('url', McpParameterType::STRING),
            McpTestOperations::parameter('limit', McpParameterType::INTEGER, required: false),
            McpTestOperations::parameter('кол-во', McpParameterType::NUMBER),
            McpTestOperations::parameter('listed', McpParameterType::BOOLEAN),
        ], ['sort' => 'price', 'listed' => 'yes', 'lable' => 'Clay pot', 'limit' => '10', 'url' => '/product/clay-pot']);

        $errors = [
            'Parameter "limit" must be of type integer.',
            'Parameter "кол-во" is required.',
            'Parameter "listed" must be of type boolean.',
            'Parameter "sort" is not declared.',
            'Parameter "lable" is not declared.',
        ];
        self::assertSame($errors, $refusal->errors);
        self::assertSame(implode("\n", $errors), $refusal->getMessage());
    }

    /**
     * @param list<array<string, mixed>> $parameters Parameter declarations
     * @param array<array-key, mixed> $arguments Arguments of the call
     * @return list<string> Diagnostics of the refused call
     */
    private static function errors(array $parameters, array $arguments): array
    {
        return self::refusal($parameters, $arguments)->errors;
    }

    /**
     * @param list<array<string, mixed>> $parameters Parameter declarations
     * @param array<array-key, mixed> $arguments Arguments of the call
     * @return McpCallRefusedException Refusal over the arguments
     */
    private static function refusal(array $parameters, array $arguments): McpCallRefusedException
    {
        try {
            self::call($parameters, $arguments);
        } catch (McpCallRefusedException $refusal) {
            self::assertSame(McpOutcome::INVALID_PARAMETERS, $refusal->outcome);
            return $refusal;
        }
        self::fail('Expected the arguments to be refused.');
    }

    /**
     * @param list<array<string, mixed>> $parameters Parameter declarations
     * @param array<array-key, mixed> $arguments Arguments of the call
     * @return McpAdmittedCall Admitted call
     */
    private static function call(array $parameters, array $arguments): McpAdmittedCall
    {
        return McpAdmittedCall::direct(
            McpTestOperations::catalog([
                McpTestOperations::operation('find', McpAddress::SITE, McpAccess::GUEST, parameters: $parameters),
            ]),
            McpCaller::guest(McpAddress::SITE),
            'find',
            $arguments,
        );
    }
}
