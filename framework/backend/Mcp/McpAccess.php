<?php

declare(strict_types=1);

namespace Hilos\Mcp;

/** Access an operation requires, and the access a caller has at the moment of a call. */
enum McpAccess: string
{
    case GUEST = 'guest';
    case USER = 'user';
    case ADMIN = 'admin';

    /**
     * @param self $required Access declared by an operation
     * @return bool Whether this access is the required one or a higher one
     */
    public function covers(self $required): bool
    {
        return match ($this) {
            self::GUEST => $required === self::GUEST,
            self::USER => $required !== self::ADMIN,
            self::ADMIN => true,
        };
    }
}
