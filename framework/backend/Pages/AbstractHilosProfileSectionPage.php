<?php

declare(strict_types=1);

namespace Hilos\Pages;

use Hilos\Auth\SecondFactor\DTO\SecondFactorStateSignalData;
use Hilos\Auth\SecondFactor\SecondFactorGroup;
use Hilos\Auth\SecondFactor\SecondFactorStateProjector;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\Config\PageAgentIndexKey;
use Hilos\Core\Page\Config\PageAgentIndexSource;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\Exception\PageConflictException;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Source\SourceChange;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Notification\DTO\NotificationPreferencesSectionData;
use Hilos\Notification\NotificationChannelPreferenceProjector;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;
use Hilos\Users\Agent\AbstractUserAgent;

/** Shared personal snapshot and live membership of every current-user profile section. */
abstract class AbstractHilosProfileSectionPage extends AbstractPage
{
    public const PageReach REACH = PageReach::ROUTE;
    public const PageAccessLevel ACCESS_LEVEL = PageAccessLevel::AUTHENTICATED;

    /**
     * Agent type of a section served by the agent of the person behind the connection (HIL-2701).
     *
     * A section takes it, with the index below, by naming both in its own SUBSCRIPTION_AGENT_TYPE and
     * SUBSCRIPTION_AGENT_INDEX. This class leaves those two empty: the agent of every other section is its project's choice.
     */
    public const string PERSON_SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_USER;

    /** Address of that agent: the person behind the connection, and the users library while nobody is signed in. */
    public const array PERSON_SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::SESSION_USER,
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => HilosAgentType::HILOS_USERS_LIBRARY,
    ];

    public const string PROFILE_PHOTO_SECTION = 'profilePhoto';
    public const string SECOND_FACTOR_SECTION = 'secondFactor';

    public const array REQUIRED_LISTS = [HilosProfileIdentitiesBrowserList::class];

    /** @var list<string> Second-factor sources; subclasses append their own reads. */
    public const array READS_DB = [
        HilosDbContext::secondFactors,
        HilosDbContext::secondFactorBackupCodes,
        HilosDbContext::secondFactorResets,
        HilosDbContext::secondFactorSettings,
    ];

    /**
     * Reports whether this section's own address names the person behind the connection.
     *
     * The address alone switches the section over: its live full answers, its second-factor membership and
     * the groups it stays out of all follow from this one answer.
     *
     * @return bool Whether the section is served by the agent of the person behind the connection
     */
    final public static function servedByPerson(): bool
    {
        return (static::SUBSCRIPTION_AGENT_INDEX[PageAgentIndexKey::SOURCE] ?? null) === PageAgentIndexSource::SESSION_USER;
    }

    /**
     * Reports whether a committed fact can change the section's full answer beyond what its lists and groups deliver.
     *
     * Asked only of a section served by its person; whose fact it is, the browser context settles.
     *
     * @param SourceChange $change Committed source fact
     * @return bool Whether to consider re-sending the affected person's page, never by default
     */
    public static function observesPersonChange(SourceChange $change): bool
    {
        return false;
    }

    /**
     * Keeps the common snapshot authoritative even when a project contributes its own body.
     *
     * A section that follows the person behind the connection is answered by that person's agent
     * alone: at any other agent it is refused before anything of the person is read.
     *
     * @param string $acceptKey Subscribing connection
     * @param PageRouteParams $params Parameters passed to the section's body hook
     * @return ?PagePayload Common snapshot with the section's own payload, or null for a guest
     * @throws PageConflictException When a section that follows the person is served by another agent than theirs
     * @throws HilosException When the person's own agent refuses the read, or the common snapshot or the section's body cannot be read
     */
    final protected function buildPagePayload(string $acceptKey, PageRouteParams $params): ?PagePayload
    {
        $userId = Hilos::$browser?->resolveActionUserId($acceptKey);
        if ($userId === null) {
            return null;
        }
        if (
            static::servedByPerson()
            && (!$this->agent instanceof AbstractUserAgent || $this->agent->getIndex() !== (string)$userId)
        ) {
            throw new PageConflictException('The profile owner is not available at this agent');
        }

        return new PagePayload(data: [
            self::PROFILE_PHOTO_SECTION => Hilos::hasFeature(HilosFeature::PROFILE_PHOTO),
            self::SECOND_FACTOR_SECTION => $this->secondFactorStateOf($userId)->toArray(),
        ])->over($this->buildProfilePagePayload($acceptKey, $params) ?? new PagePayload());
    }

    /**
     * @param string $acceptKey Subscribing connection
     * @param PageRouteParams $params Section route parameters
     * @return ?PagePayload Section contribution, absent by default
     * @throws HilosException When the section's own data cannot be read
     */
    protected function buildProfilePagePayload(string $acceptKey, PageRouteParams $params): ?PagePayload
    {
        return null;
    }

    /**
     * Joins the common live source before running the section's own after-response work.
     *
     * The socket master binds the second-factor group of a section served by its person to the page opening,
     * so the worker joins it only for a section at a shared agent. The section's own hook runs for both.
     *
     * @param string $acceptKey Subscribing connection
     * @param PageRouteParams $params Parameters passed to the section's after-response hook
     * @throws InvalidArgumentException When the group join cannot be named
     * @throws HilosException When the section's after-response work fails
     */
    final protected function onSubscribeAfterResponse(string $acceptKey, PageRouteParams $params): void
    {
        $userId = Hilos::$browser?->resolveActionUserId($acceptKey);
        if ($userId === null) {
            return;
        }

        if (!static::servedByPerson()) {
            SecondFactorGroup::join($acceptKey, $userId, $this->getAgentSignalSource());
        }
        $this->onProfileSubscribeAfterResponse($acceptKey, $params);
    }

    /**
     * @param string $acceptKey Subscribing connection
     * @param PageRouteParams $params Section route parameters
     * @throws HilosException When the section's after-response work fails
     */
    protected function onProfileSubscribeAfterResponse(string $acceptKey, PageRouteParams $params): void
    {
    }

    /**
     * Takes the notification section from the memory of the person's own agent when that agent serves
     * the page, and from the collections at a shared agent. A refusal of the person's agent is the
     * page's refusal: nothing is read around it.
     *
     * @param int $userId Person behind the subscribing connection
     * @return NotificationPreferencesSectionData The person's notification section
     * @throws PageConflictException When the serving personal agent does not own the person
     * @throws HilosException When admission is refused or a preference, address or setting cannot be read
     */
    protected function notificationPreferencesOf(int $userId): NotificationPreferencesSectionData
    {
        $preferences = $this->agent instanceof AbstractUserAgent
            ? $this->agent->profileNotificationPreferences($userId)
            : new NotificationChannelPreferenceProjector()->sectionData($userId);

        return $preferences ?? throw new PageConflictException('The profile owner is not available at this agent');
    }

    /**
     * Takes the section from the memory of the person's own agent when that agent serves the page,
     * and from the collections otherwise. A refusal of that agent is the page's refusal: nothing
     * is read around it.
     *
     * @param int $userId Person behind the subscribing connection
     * @return SecondFactorStateSignalData The person's second-factor section
     * @throws HilosException When the person's agent refuses the read, or the section cannot be read
     */
    private function secondFactorStateOf(int $userId): SecondFactorStateSignalData
    {
        $own = $this->agent instanceof AbstractUserAgent ? $this->agent->profileSecondFactorState($userId) : null;

        return $own ?? SecondFactorStateProjector::stateFor($userId);
    }
}
