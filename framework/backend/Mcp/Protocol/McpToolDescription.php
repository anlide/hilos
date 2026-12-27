<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

use Hilos\Mcp\McpOperationDefinition;
use Hilos\Mcp\McpParameterType;
use stdClass;

/** Projects the public tool fields from a validated declaration. */
final class McpToolDescription
{
    /**
     * @param McpOperationDefinition $operation Operation being described
     * @return array{name: string, title: string, description: string, inputSchema: array<string, mixed>} Tool description for JSON
     */
    public static function describe(McpOperationDefinition $operation): array
    {
        return [
            'name' => $operation->name,
            'title' => $operation->title,
            'description' => $operation->description,
            'inputSchema' => self::inputSchema($operation),
        ];
    }

    /**
     * @param McpOperationDefinition $operation Source of the parameter names, types and required flags
     * @return array{type: string, properties: array<array-key, array{type: string}>|stdClass, required: list<string>,
     *     additionalProperties: false} Input schema for JSON
     */
    private static function inputSchema(McpOperationDefinition $operation): array
    {
        $properties = [];
        $required = [];
        foreach ($operation->parameters as $parameter) {
            $properties[$parameter->name] = ['type' => $parameter->type->value];
            if ($parameter->required) {
                $required[] = $parameter->name;
            }
        }

        return [
            'type' => McpParameterType::OBJECT->value,
            // An empty map or one indexed from zero would otherwise encode as a JSON list.
            'properties' => array_is_list($properties) ? (object)$properties : $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }
}
