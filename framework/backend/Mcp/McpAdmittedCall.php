<?php

declare(strict_types=1);

namespace Hilos\Mcp;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Mcp\Exception\McpCallRefusedException;

/**
 * A call that passed every check and may be handed to its executor.
 *
 * Holding one is the proof of admission: only the two checked entries build it.
 * It stands for one call. The next call is checked again, so a withdrawn right
 * refuses it.
 *
 * Both entries check in the same order and stop at the first refusal: the
 * operation at the caller's address, the access, the level, the arguments.
 */
final readonly class McpAdmittedCall
{
    /**
     * @param McpOperationDefinition $operation Operation to execute, the target when it was called through a runner
     * @param array<array-key, mixed> $arguments Declared arguments with their values as received
     * @param McpCaller $caller Who calls
     */
    private function __construct(
        public McpOperationDefinition $operation,
        public array $arguments,
        public McpCaller $caller,
    ) {
    }

    /**
     * Admits a call that names the operation itself.
     *
     * @param McpOperationCatalog $catalog Operations of the installation
     * @param McpCaller $caller Who calls
     * @param string $name Exact operation name
     * @param array<array-key, mixed> $arguments Map of argument names to values, as decoded from JSON
     * @return self Admitted call of the named operation
     * @throws McpCallRefusedException When the call fails a check
     * @throws DatabaseException When reading the caller's rights fails
     * @throws InvalidArgumentException When a loaded user object does not match the collection
     * @throws LogicException When the user collection is not configured
     */
    public static function direct(McpOperationCatalog $catalog, McpCaller $caller, string $name, array $arguments): self
    {
        $operation = self::accessibleOperation($catalog, $caller, $name);
        if (!$operation->direct) {
            throw new McpCallRefusedException(McpOutcome::WRONG_LEVEL, [
                "Operation \"{$name}\" cannot be called directly. Run it at the {$operation->level->value} level.",
            ]);
        }

        return self::withCheckedArguments($operation, $arguments, $caller);
    }

    /**
     * Admits a call that names its target through a runner of one level.
     *
     * @param McpOperationCatalog $catalog Operations of the installation
     * @param McpCaller $caller Who calls
     * @param McpLevel $level Level of the runner
     * @param string $target Exact name of the target operation
     * @param array<array-key, mixed> $arguments Map of the target's argument names to values, as decoded from JSON
     * @return self Admitted call of the target operation
     * @throws McpCallRefusedException When the call fails a check
     * @throws DatabaseException When reading the caller's rights fails
     * @throws InvalidArgumentException When a loaded user object does not match the collection
     * @throws LogicException When the user collection is not configured
     */
    public static function run(McpOperationCatalog $catalog, McpCaller $caller, McpLevel $level, string $target, array $arguments): self
    {
        $operation = self::accessibleOperation($catalog, $caller, $target);
        if ($operation->isService()) {
            throw new McpCallRefusedException(McpOutcome::WRONG_LEVEL, [
                "Operation \"{$target}\" is a service operation and can only be called directly.",
            ]);
        }
        if ($operation->level !== $level) {
            throw new McpCallRefusedException(McpOutcome::WRONG_LEVEL, [
                "Operation \"{$target}\" has the {$operation->level->value} level and cannot run at the {$level->value} level.",
            ]);
        }

        return self::withCheckedArguments($operation, $arguments, $caller);
    }

    /**
     * An operation of the other address is answered exactly like a missing one.
     *
     * @throws McpCallRefusedException When the operation is absent at the caller's address or requires a higher access
     */
    private static function accessibleOperation(McpOperationCatalog $catalog, McpCaller $caller, string $name): McpOperationDefinition
    {
        $operation = $catalog->find($name);
        if ($operation === null || !$operation->isOfferedAt($caller->address)) {
            throw new McpCallRefusedException(McpOutcome::NOT_FOUND, ['Operation ' . self::quote($name) . ' was not found.']);
        }
        if ($operation->access !== McpAccess::GUEST && !$caller->access()->covers($operation->access)) {
            throw $caller->userId === null
                ? new McpCallRefusedException(McpOutcome::SIGN_IN_REQUIRED, ["Operation \"{$name}\" requires sign-in."])
                : new McpCallRefusedException(McpOutcome::FORBIDDEN, [
                    "Operation \"{$name}\" requires {$operation->access->value} access.",
                ]);
        }

        return $operation;
    }

    /**
     * @param array<array-key, mixed> $arguments Arguments as received
     * @throws McpCallRefusedException When the arguments do not match the declared parameters
     */
    private static function withCheckedArguments(McpOperationDefinition $operation, array $arguments, McpCaller $caller): self
    {
        $errors = self::argumentErrors($operation->parameters, $arguments);
        if ($errors !== []) {
            throw new McpCallRefusedException(McpOutcome::INVALID_PARAMETERS, $errors);
        }

        return new self($operation, $arguments, $caller);
    }

    /**
     * Reports every mismatch at once, so the client can correct the call in one go.
     *
     * A decoded object whose names run 0, 1, 2 cannot be told from a list and is
     * refused as one.
     *
     * @param list<McpParameter> $parameters Declared parameters
     * @param array<array-key, mixed> $arguments Arguments as received
     * @return list<string> Mismatches in declaration order, then the undeclared names as received
     */
    private static function argumentErrors(array $parameters, array $arguments): array
    {
        if (!self::isMap($arguments)) {
            return ['Arguments must be an object with named values, not a list.'];
        }

        $errors = [];
        // PHP turns a numeric-string name into an integer key here and in the arguments alike.
        $declared = [];
        foreach ($parameters as $parameter) {
            $declared[$parameter->name] = true;
            if (!array_key_exists($parameter->name, $arguments)) {
                if ($parameter->required) {
                    $errors[] = 'Parameter ' . self::quote($parameter->name) . ' is required.';
                }
                continue;
            }
            if (!self::matches($parameter->type, $arguments[$parameter->name])) {
                $errors[] = 'Parameter ' . self::quote($parameter->name) . " must be of type {$parameter->type->value}.";
            }
        }
        foreach (array_keys(array_diff_key($arguments, $declared)) as $name) {
            $errors[] = 'Parameter ' . self::quote((string)$name) . ' is not declared.';
        }

        return $errors;
    }

    private static function matches(McpParameterType $type, mixed $value): bool
    {
        return match ($type) {
            McpParameterType::STRING => is_string($value),
            McpParameterType::INTEGER => is_int($value),
            McpParameterType::NUMBER => is_int($value) || is_float($value),
            McpParameterType::BOOLEAN => is_bool($value),
            McpParameterType::OBJECT => is_array($value) && self::isMap($value),
        };
    }

    /**
     * A decoded JSON object and a decoded JSON list are both arrays, and the empty ones are the same.
     *
     * @param array<array-key, mixed> $value Decoded JSON object or list
     */
    private static function isMap(array $value): bool
    {
        return $value === [] || !array_is_list($value);
    }

    private static function quote(string $name): string
    {
        return json_encode($name, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
