<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Cluster\NodeRole;
use stdClass;

/** Volatile assignment for one leader tenure and the exact working source of an occupied generation. */
final readonly class FreezeWindowProgressPath
{
    /** Opaque to the worker. The receiving master checks the recipient before exposing it. */
    public string $epoch;

    /**
     * @param stdClass $authority Local tenure, including withdrawal in the same term
     * @param int $term Current cluster term
     * @param string $generation Occupied freeze generation
     * @param FreezeWindowSource $source Placed initiator's exact route
     * @param string $nonce Unique value assigned to this working route by the leader
     */
    public function __construct(
        public stdClass $authority,
        public int $term,
        public string $generation,
        public FreezeWindowSource $source,
        string $nonce,
    ) {
        $this->epoch = self::recipientPrefix($source->nodeId, $source->start, $source->role, $source->session?->id) . $nonce;
    }

    /**
     * @param string $nodeId Recipient node
     * @param string $start Recipient master's run
     * @param ?NodeRole $role Recipient node role
     * @param ?string $sessionId Shared session id, absent for a local leader
     * @return string Prefix identifying who can expose the token to its workers
     */
    public static function recipientPrefix(string $nodeId, string $start, ?NodeRole $role, ?string $sessionId): string
    {
        return hash('sha256', serialize([$nodeId, $start, $role?->value, $sessionId])) . ':';
    }
}
