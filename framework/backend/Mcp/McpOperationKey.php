<?php

declare(strict_types=1);

namespace Hilos\Mcp;

/** Fields of an operation declaration and its parameter entries. */
final class McpOperationKey
{
    public const string NAME = 'name';
    public const string TITLE = 'title';
    public const string DESCRIPTION = 'description';
    public const string ADDRESS = 'address';
    public const string ACCESS = 'access';
    public const string LEVEL = 'level';
    public const string PARAMETERS = 'parameters';
    public const string DIRECT = 'direct';
    public const string AGENT_TYPE = 'agentType';
    public const string WIDGETS = 'widgets';
    public const string TYPE = 'type';
    public const string REQUIRED = 'required';
}
