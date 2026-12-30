<?php

declare(strict_types=1);

namespace Hilos\Pages;

use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\Exception\PageConflictException;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\PushSubscription as EntityPushSubscription;
use Hilos\Database\Object\Item\Identity;
use Hilos\Database\Object\Item\PushSubscription;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogResolver;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\Translation\TranslationReader;
use Hilos\Users\Agent\UserProfileMemory;

/**
 * The current user's notification channels, served by their agent or the project's shared agent.
 *
 * Full responses carry preferences and channel addresses. Toggle changes travel on the person's
 * notification group, which the application shell already subscribes to.
 */
abstract class AbstractHilosProfileNotificationsPage extends AbstractHilosProfileSectionPage
{
    public const string PAGE = HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS;

    /** Page-data section slot carrying the per-user notification preferences (HIL-485). */
    public const string NOTIFICATION_SECTION = 'notificationPreferences';

    /**
     * Page-data slot naming the profile section where the account adds an address - its catalog
     * card - or null when the project does not serve such a section (HIL-1166).
     */
    public const string ADDRESS_SECTION = 'addressSection';

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_PROFILE_NOTIFICATIONS,
    ];

    public const array READS_DB = [
        ...parent::READS_DB,
        HilosDbContext::identities,
        HilosDbContext::notificationPreferences,
        HilosDbContext::pushSubscriptions,
    ];

    /**
     * Reports whether a committed fact can change the addresses in a full notification snapshot.
     * Updates can carry a diff or an admitted snapshot with its previous values.
     *
     * @param SourceChange $change Committed source fact
     * @return bool Whether to consider re-sending the affected person's page
     */
    public static function observesPersonChange(SourceChange $change): bool
    {
        if (!$change->isDb()) {
            return false;
        }

        $fields = match ($change->sourceKey) {
            HilosDbContext::identities => [Identity::type, Identity::verified, Identity::identifier],
            HilosDbContext::pushSubscriptions => [EntityPushSubscription::gone_at, PushSubscription::goneAt],
            default => [],
        };
        if ($fields === []) {
            return false;
        }
        if ($change->mutationType !== TableMutationType::Update || $change->row === []) {
            return true;
        }

        $row = $change->row;
        $previous = $change->previous;
        foreach ([...$fields, UserProfileMemory::PERSON_COLUMN, Identity::userId] as $field) {
            if (array_key_exists($field, $row) && (!array_key_exists($field, $previous) || $row[$field] !== $previous[$field])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $acceptKey WebSocket accept key of the subscribing connection
     * @param PageRouteParams $params Route params (unused; the page has none)
     * @return ?PagePayload Notification preferences, or null outside a signed-in session
     * @throws PageConflictException When the serving personal agent does not own the signed-in person
     * @throws HilosException When admission is refused or a preference, address or setting cannot be read
     */
    protected function buildProfilePagePayload(string $acceptKey, PageRouteParams $params): ?PagePayload
    {
        $userId = Hilos::$browser?->resolveActionUserId($acceptKey);
        if ($userId === null) {
            return null;
        }

        return new PagePayload(data: [
            self::NOTIFICATION_SECTION => $this->notificationPreferencesOf($userId)->toArray(),
            self::ADDRESS_SECTION => self::addressSectionCard(),
        ]);
    }

    /**
     * @param array<string, mixed> $data Page data with an optional sign-in card
     * @param TranslationReader $reader Texts for this response
     * @return array<string, mixed> Page data with the sign-in card translated when present
     */
    protected function translatedPageCards(array $data, TranslationReader $reader): array
    {
        if (isset($data[self::ADDRESS_SECTION])) {
            $data[self::ADDRESS_SECTION] = array_replace(
                $data[self::ADDRESS_SECTION],
                PageCatalogResolver::identity(HilosPageConstants::HILOS_PROFILE_SIGN_IN, $reader),
            );
        }

        return $data;
    }

    /**
     * Returns the catalog card of the section where an address is added, the way the dashboard
     * draws its cards: only when the project serves that page.
     *
     * The browser cannot tell which pages a project serves, so a channel left without an address
     * learns from this card whether its hint may link to the section or stays plain text.
     *
     * @return ?array<string, string> Card of the sign-in section, or null when the project does not serve it
     */
    private static function addressSectionCard(): ?array
    {
        $page = HilosPageConstants::HILOS_PROFILE_SIGN_IN;
        $identity = PageCatalogResolver::identity($page);
        if ($identity === null) {
            return null;
        }

        $cards = static::servedPageCards(
            [[PageCatalogConstants::WIRE_CHILD_PAGE => $page] + $identity],
            PageCatalogConstants::WIRE_CHILD_PAGE,
        );

        return $cards[0] ?? null;
    }
}
