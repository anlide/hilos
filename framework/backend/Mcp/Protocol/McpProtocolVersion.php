<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

/** Protocol revisions the server speaks. */
final class McpProtocolVersion
{
    public const string REVISION_2026_07_28 = '2026-07-28';

    /** @return non-empty-list<string> Revisions named in the discovery answer and in a version refusal */
    public static function supported(): array
    {
        return [self::REVISION_2026_07_28];
    }
}
