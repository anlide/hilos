<?php

declare(strict_types=1);

namespace Hilos\Mcp;

/** One argument in the declared parameter schema. */
final readonly class McpParameter
{
    /**
     * @param string $name Exact parameter name
     * @param McpParameterType $type Declared schema type
     * @param bool $required Whether the caller must supply the argument
     */
    public function __construct(public string $name, public McpParameterType $type, public bool $required)
    {
    }
}
