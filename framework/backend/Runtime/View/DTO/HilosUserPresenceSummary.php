<?php

declare(strict_types=1);

namespace Hilos\Runtime\View\DTO;

use Hilos\Runtime\View\Collection\HilosPresenceSource;

/**
 * Runtime presence summary for one user.
 *
 * The framework presence contract the Hilos users table merges over a DB user:
 * a project's runtime connection source ({@see HilosPresenceSource}) returns this
 * for a user id, and the table projects it into the row's presence fields.
 */
final class HilosUserPresenceSummary
{
    public const string presence = 'presence';
    public const string onlineSessionCount = 'onlineSessionCount';
    public const string openSessionCount = 'openSessionCount';

    public const string PRESENCE_ONLINE = 'online';
    public const string PRESENCE_PROBABLY_OFFLINE = 'probably_offline';
    public const string PRESENCE_OFFLINE = 'offline';

    public readonly string $presence;

    /**
     * Creates a runtime summary for one user's active connections.
     *
     * The count still includes a node's last known connections after its session ends.
     * The separate freshness flag shows whether the count includes a stale copy (HIL-800),
     * including a copy marked stale after a refused RT write.
     *
     * The default is fresh, so a presence source that knows nothing of clusters keeps the
     * constructor it had and answers the truth for a single node.
     *
     * The doubt is a third question again (HIL-1566): sockets that are still open, and so still
     * counted, may all have gone silent, and the person is then probably gone without having
     * closed anything. It moves the presence only and leaves the count its meaning; with nothing
     * counted the person is offline whatever the doubt says. It is not the freshness either: a
     * replica can be fresh and doubted, or frozen and trusted. The default is no doubt, so a
     * presence source that knows nothing of liveness keeps the constructor it had.
     *
     * @param int $onlineSessionCount Number of registered runtime connections, including doubted and stale copies
     * @param bool $stale Whether any of those connections is a copy that stopped being updated
     * @param bool $probablyOffline Whether every one of those connections went silent and is doubted
     * @param ?int $openSessionCount Distinct non-null session ids of those connections, or null when unknown
     */
    public function __construct(
        public readonly int $onlineSessionCount,
        public readonly bool $stale = false,
        bool $probablyOffline = false,
        public readonly ?int $openSessionCount = null,
    ) {
        $this->presence = match (true) {
            $onlineSessionCount <= 0 => self::PRESENCE_OFFLINE,
            $probablyOffline => self::PRESENCE_PROBABLY_OFFLINE,
            default => self::PRESENCE_ONLINE,
        };
    }
}
