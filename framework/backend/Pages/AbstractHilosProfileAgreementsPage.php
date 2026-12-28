<?php

declare(strict_types=1);

namespace Hilos\Pages;

use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Source\SourceChange;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Legal\LegalAgreementsGroup;
use Hilos\Legal\LegalAgreementsProjector;
use Hilos\Legal\LegalStandingResolver;
use Hilos\Users\Agent\AbstractUserAgent;

/**
 * Authenticated personal legal acceptance state (HIL-498), served by the person's own agent or by the project's shared one.
 *
 * The person's agent supplies one full acceptance list from its memory for both state and texts
 * (HIL-2707); a shared agent reads them through the projector wrappers.
 */
abstract class AbstractHilosProfileAgreementsPage extends AbstractHilosProfileSectionPage
{
    public const string PAGE = HilosPageConstants::HILOS_PROFILE_AGREEMENTS;
    /** An exit of a freeze (HIL-945): what the person agreed to is read before accepting the new terms. */
    public const bool OPEN_WHILE_FROZEN = true;

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_PROFILE_AGREEMENTS,
    ];

    public const array READS_DB = [...parent::READS_DB, HilosDbContext::legalAcceptances];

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
     * Answers the subscription with both legal sections of the person behind the connection.
     *
     * A refusal of the person's agent is the page's refusal: the acceptances are not read around it.
     *
     * @param string $acceptKey Subscribing connection
     * @param PageRouteParams $params Route parameters, unused
     * @return ?PagePayload Personal state and the page's legal section
     * @throws HilosException When the person's agent refuses the read, or the catalog, text or acceptance read fails
     */
    protected function buildProfilePagePayload(string $acceptKey, PageRouteParams $params): ?PagePayload
    {
        $userId = Hilos::$browser?->resolveActionUserId($acceptKey);
        if ($userId === null) {
            return null;
        }
        $today = LegalStandingResolver::today();
        $acceptances = $this->agent instanceof AbstractUserAgent ? $this->agent->profileLegalAcceptances($userId) : null;
        if ($acceptances !== null) {
            return new PagePayload(data: [
                LegalAgreementsProjector::SECTION => LegalAgreementsProjector::stateFromAcceptances($acceptances, $today)->toArray(),
                LegalAgreementsProjector::TEXTS_SECTION => LegalAgreementsProjector::textsFromAcceptances($acceptances, $today),
            ]);
        }

        return new PagePayload(data: [
            LegalAgreementsProjector::SECTION => LegalAgreementsProjector::stateFor($userId, $today)->toArray(),
            LegalAgreementsProjector::TEXTS_SECTION => LegalAgreementsProjector::textsFor($userId, $today),
        ]);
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
