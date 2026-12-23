<?php

declare(strict_types=1);

namespace Hilos\Mcp;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;

/**
 * Who calls an operation and through which address.
 *
 * Built by the code that established the caller, never from a request body or
 * from tool arguments.
 */
final readonly class McpCaller
{
    /**
     * @param McpAddress $address Address the call came through
     * @param int|null $userId Durable user id, or null for a guest
     * @throws LogicException When the address is not a single one
     */
    private function __construct(public McpAddress $address, public ?int $userId)
    {
        if ($address === McpAddress::BOTH) {
            throw new LogicException('An MCP caller comes through a single address: site or admin.');
        }
    }

    /**
     * @param McpAddress $address Address the call came through
     * @return self Caller without an account
     * @throws LogicException When the address is not a single one
     */
    public static function guest(McpAddress $address): self
    {
        return new self($address, null);
    }

    /**
     * @param McpAddress $address Address the call came through
     * @param int $userId Durable id of the established person
     * @return self Caller acting as that person
     * @throws LogicException When the address is not a single one
     */
    public static function person(McpAddress $address, int $userId): self
    {
        return new self($address, $userId);
    }

    /**
     * Reads the caller's rights anew on every call, so a right granted or
     * withdrawn in between counts from the next one.
     *
     * A guest costs no read. Without a browser context the process knows no
     * administrators. A failed read is neither a right nor the lack of one and
     * passes through.
     *
     * @return McpAccess Access the caller has now
     * @throws DatabaseException When reading the user collection fails
     * @throws InvalidArgumentException When a loaded user object does not match the collection
     * @throws LogicException When the user collection is not configured
     */
    public function access(): McpAccess
    {
        if ($this->userId === null) {
            return McpAccess::GUEST;
        }

        return Hilos::$browser?->isAdmin($this->userId) === true ? McpAccess::ADMIN : McpAccess::USER;
    }
}
