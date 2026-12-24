<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

/** Protocol revisions the server speaks. */
final class McpProtocolVersion
{
    /** Named by every request on its own: a client starts with any method and negotiates nothing. */
    public const string REVISION_2026_07_28 = '2026-07-28';

    /** Selected by the answer to initialize and repeated by the client in the version header afterwards. */
    public const string REVISION_2025_11_25 = '2025-11-25';

    /** @return non-empty-list<string> Revisions named in the discovery answer and in a version refusal, the newest first */
    public static function supported(): array
    {
        return [self::REVISION_2026_07_28, self::REVISION_2025_11_25];
    }
}
