<?php

declare(strict_types=1);

namespace Hilos\Pages\Profile;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Source\SourceChange;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;
use Hilos\Legal\LegalAgreementsGroup;

/** How the two profile sections built on a person's legal acceptances, Agreements and Revision history, stay current. */
trait HilosProfileLegalAcceptancesTrait
{
    /**
     * Reports whether a committed fact changes somebody's legal acceptances.
     *
     * @param SourceChange $change Committed source fact
     * @return bool Whether to consider re-sending the affected person's page
     */
    public static function observesPersonChange(SourceChange $change): bool
    {
        return $change->isDb() && $change->sourceKey === HilosDbContext::legalAcceptances;
    }

    /**
     * Joins the staleness group at a shared agent only: a section served by its person receives
     * a complete answer on every acceptance fact instead.
     *
     * @param string $acceptKey Subscribing connection
     * @param PageRouteParams $params Route parameters, unused
     * @throws InvalidArgumentException When the group join cannot be named
     */
    protected function onProfileSubscribeAfterResponse(string $acceptKey, PageRouteParams $params): void
    {
        if (static::servedByPerson()) {
            return;
        }

        $userId = Hilos::$browser?->resolveActionUserId($acceptKey);
        if ($userId !== null) {
            LegalAgreementsGroup::join($acceptKey, $userId, $this->getAgentSignalSource());
        }
    }
}
