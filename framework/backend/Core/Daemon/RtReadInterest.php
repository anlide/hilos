<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

/** Identity of the uninterrupted readings added by one local publication, compared by collection. */
final class RtReadInterest
{
    public private(set) bool $addressing = false;
    public private(set) int $publishedRevision = 0;

    /** @param ?int $version Topic version that added the collection, absent without a publication */
    public function __construct(public private(set) ?int $version = null)
    {
    }

    /**
     * @param ?int $version Version assigned to these readings
     * @param bool $hasRecipients Whether the publication owes any existing subscriber
     * @param int $revision Master reader revision at publication
     */
    public function publish(?int $version, bool $hasRecipients, int $revision): void
    {
        $this->version = $version;
        $this->addressing = $version !== null && $hasRecipients;
        $this->publishedRevision = $revision;
    }
}
