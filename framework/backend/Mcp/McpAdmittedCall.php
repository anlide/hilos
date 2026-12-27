<?php

declare(strict_types=1);

namespace Hilos\Mcp;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\Site\McpToolCatalog;
use stdClass;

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
     * @param array<array-key, mixed> $arguments Declared arguments in the executor's PHP representation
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
     * @param array<array-key, mixed>|stdClass $arguments Internal PHP map or a JSON object with its nested types intact
     * @param bool $restrictSiteGuest Whether to apply the public Site guest rule at admission
     * @return self Admitted call of the named operation
     * @throws McpCallRefusedException When the call fails a check
     * @throws DatabaseException When reading the caller's rights fails
     * @throws InvalidArgumentException When a loaded user object does not match the collection
     * @throws LogicException When the user collection is not configured
     */
    public static function direct(
        McpOperationCatalog $catalog,
        McpCaller $caller,
        string $name,
        array|stdClass $arguments,
        bool $restrictSiteGuest = false,
    ): self {
        $operation = self::accessibleOperation($catalog, $caller, $name, $restrictSiteGuest);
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
     * @param array<array-key, mixed>|stdClass $arguments Internal PHP map or the target's JSON object with its nested types intact
     * @param bool $restrictSiteGuest Whether to apply the public Site guest rule at admission
     * @return self Admitted call of the target operation
     * @throws McpCallRefusedException When the call fails a check
     * @throws DatabaseException When reading the caller's rights fails
     * @throws InvalidArgumentException When a loaded user object does not match the collection
     * @throws LogicException When the user collection is not configured
     */
    public static function run(
        McpOperationCatalog $catalog,
        McpCaller $caller,
        McpLevel $level,
        string $target,
        array|stdClass $arguments,
        bool $restrictSiteGuest = false,
    ): self {
        $operation = self::accessibleOperation($catalog, $caller, $target, $restrictSiteGuest);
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
     * @throws DatabaseException When reading the caller's rights fails
     * @throws InvalidArgumentException When a loaded user object does not match the collection
     * @throws LogicException When the user collection is not configured
     */
    private static function accessibleOperation(
        McpOperationCatalog $catalog,
        McpCaller $caller,
        string $name,
        bool $restrictSiteGuest,
    ): McpOperationDefinition {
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
        if ($restrictSiteGuest && !McpToolCatalog::passesGuestRestriction($caller, $operation)) {
            throw new McpCallRefusedException(McpOutcome::SIGN_IN_REQUIRED, ["Operation \"{$name}\" requires sign-in."]);
        }

        return $operation;
    }

    /**
     * @param array<array-key, mixed>|stdClass $arguments Arguments as received
     * @throws McpCallRefusedException When the arguments do not match the declared parameters
     */
    private static function withCheckedArguments(McpOperationDefinition $operation, array|stdClass $arguments, McpCaller $caller): self
    {
        $fromJsonObject = $arguments instanceof stdClass;
        $values = (array)$arguments;
        $errors = self::argumentErrors($operation, $values, $fromJsonObject);
        if ($errors !== []) {
            throw new McpCallRefusedException(McpOutcome::INVALID_PARAMETERS, $errors);
        }

        return new self($operation, $fromJsonObject ? array_map(self::normalizeJsonValue(...), $values) : $values, $caller);
    }

    /**
     * Reports every mismatch at once, so the client can correct the call in one go.
     *
     * A decoded object whose names run 0, 1, 2 cannot be told from a list and is
     * refused as one.
     *
     * @param McpOperationDefinition $operation Operation declaring the parameters
     * @param array<array-key, mixed> $arguments Arguments as received
     * @param bool $fromJsonObject Whether nested JSON objects still have their original type
     * @return list<string> Mismatches in declaration order, then the undeclared names as received
     */
    private static function argumentErrors(McpOperationDefinition $operation, array $arguments, bool $fromJsonObject): array
    {
        if (!self::isMap($arguments)) {
            return ['Arguments must be an object with named values, not a list.'];
        }

        $errors = [];
        // PHP turns a numeric-string name into an integer key here and in the arguments alike.
        $declared = [];
        foreach ($operation->parameters as $parameter) {
            $declared[$parameter->name] = true;
            if (!array_key_exists($parameter->name, $arguments)) {
                if ($parameter->required) {
                    $errors[] = 'Parameter ' . self::quote($parameter->name) . ' is required.';
                }
                continue;
            }
            // The runner checks the JSON shape here. The target checks the named map after access and level.
            $matches = $fromJsonObject && $operation->isRunner() && $parameter->name === McpServiceOperations::RUNNER_PARAMS
                ? $arguments[$parameter->name] instanceof stdClass
                : self::matches($parameter->type, $arguments[$parameter->name], $fromJsonObject);
            if (!$matches) {
                $errors[] = 'Parameter ' . self::quote($parameter->name) . " must be of type {$parameter->type->value}.";
            }
        }
        foreach (array_keys(array_diff_key($arguments, $declared)) as $name) {
            $errors[] = 'Parameter ' . self::quote((string)$name) . ' is not declared.';
        }

        return $errors;
    }

    /** Checks a declared type in the representation the argument was received in. */
    private static function matches(McpParameterType $type, mixed $value, bool $fromJsonObject): bool
    {
        return match ($type) {
            McpParameterType::STRING => is_string($value),
            McpParameterType::INTEGER => is_int($value),
            McpParameterType::NUMBER => is_int($value) || is_float($value),
            McpParameterType::BOOLEAN => is_bool($value),
            McpParameterType::OBJECT => $fromJsonObject
                ? $value instanceof stdClass && self::isMap((array)$value)
                : is_array($value) && self::isMap($value),
        };
    }

    /** Converts an already checked JSON value to the executor's PHP representation. */
    private static function normalizeJsonValue(mixed $value): mixed
    {
        return $value instanceof stdClass || is_array($value)
            ? array_map(self::normalizeJsonValue(...), (array)$value)
            : $value;
    }

    /**
     * The PHP representation treats empty arrays as maps and rejects sequential names starting at 0.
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
