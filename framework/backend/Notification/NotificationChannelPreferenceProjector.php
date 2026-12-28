<?php

declare(strict_types=1);

namespace Hilos\Notification;

use Closure;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\NotificationPreference as EntityNotificationPreference;
use Hilos\Database\Entity\Item\PushSubscription as EntityPushSubscription;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Object\Collection\NotificationPreferences as ObjectNotificationPreferences;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Notification\Delivery\AbstractDeliveryChannel;
use Hilos\Notification\DTO\NotificationChannelState;
use Hilos\Notification\DTO\NotificationPreferencesSectionData;
use Hilos\Push\Delivery\PushDeliveryChannel;
use Hilos\Sms\Delivery\SmsDeliveryChannel;
use Hilos\Users\Agent\UserProfileMemory;

/**
 * Projects the profile's notification section and the group's channel preference map.
 *
 * The section includes every enabled channel and marks which ones have an address.
 * The group map contains the enabled channels the person can be reached on.
 */
final class NotificationChannelPreferenceProjector
{
    /**
     * Builds a recipient's channel → allowed map over the channels they can toggle.
     *
     * @param int $userId Recipient user id
     * @return array<string, bool> Channel name → allowed (true) / muted (false), over globally-enabled channels the recipient has an address on
     * @throws DatabaseException When a preference or address lookup query fails
     * @throws SettingException When the settings accessor refuses a channel's enablement key
     * @throws DbCollectionNotReadableException When nothing here reads the preferences collection, or its readiness is on its way
     */
    public function channelPreferenceMap(int $userId): array
    {
        $muted = $this->mutedChannels($userId);

        $map = [];
        foreach (Hilos::notificationChannelRegistryClass()::all() as $name => $descriptor) {
            if (!$this->isGloballyEnabled($descriptor)) {
                continue;
            }
            if ($descriptor->resolveAddress($userId) === null) {
                continue;
            }
            $map[$name] = ObjectNotificationPreferences::channelAllowed($muted, $name);
        }

        return $map;
    }

    /**
     * Builds the profile "Notifications" section for a recipient (HIL-485).
     *
     * Unlike {@see channelPreferenceMap()} (togglable channels only, feeding the
     * multi-device sync signal), the section lists every globally enabled channel —
     * including channels the recipient has no address for, so the frontend can show
     * a disabled row with an "add an address" hint — carries each channel's public
     * frontend config ({@see AbstractDeliveryChannel::frontendSubscribeConfig()}, e.g.
     * push's VAPID public key), and carries the mandatory-note flag read from the
     * project's type registry.
     *
     * @param int $userId Recipient user id
     * @return NotificationPreferencesSectionData Section payload for the profile subscription scope
     * @throws DatabaseException When a preference or address lookup query fails
     * @throws SettingException When the settings accessor refuses a channel's enablement key
     * @throws DbCollectionNotReadableException When nothing here reads the preferences collection, or its readiness is on its way
     * @throws InvalidArgumentException When a channel's address lookup has an invalid query order
     */
    public function sectionData(int $userId): NotificationPreferencesSectionData
    {
        return $this->buildSectionData(
            $userId,
            $this->mutedChannels($userId),
            static fn (AbstractDeliveryChannel $descriptor): ?string => $descriptor->resolveAddress($userId),
        );
    }

    /**
     * Builds the same section using the personal agent's retained facts for the framework channels.
     *
     * @param UserProfileMemory $profile Profile memory of the admitted person
     * @return NotificationPreferencesSectionData Section payload for the profile subscription scope
     * @throws HilosException When a preference, address or setting cannot be read
     */
    public function fromProfile(UserProfileMemory $profile): NotificationPreferencesSectionData
    {
        $muted = [];
        if (Schema::getTable(EntityNotificationPreference::_table) !== null) {
            foreach ($profile->notificationPreferences() as $preference) {
                if (!$preference->enabled && $preference->channel !== '') {
                    $muted[] = $preference->channel;
                }
            }
        }

        return $this->buildSectionData(
            $profile->userId,
            $muted,
            fn (AbstractDeliveryChannel $descriptor): ?string => $this->addressFromProfile($descriptor, $profile),
        );
    }

    /**
     * @param positive-int $userId Recipient of the projection
     * @param list<string> $muted Channels the person has muted
     * @param Closure(AbstractDeliveryChannel): ?string $resolveAddress Address reader for the section's source
     * @return NotificationPreferencesSectionData All enabled channels and the mandatory-note flag
     * @throws HilosException When the address source cannot be read
     * @throws DatabaseException When a channel setting lookup fails
     * @throws SettingException When the settings accessor refuses a channel's enablement key
     */
    private function buildSectionData(int $userId, array $muted, Closure $resolveAddress): NotificationPreferencesSectionData
    {
        $channels = [];
        foreach (Hilos::notificationChannelRegistryClass()::all() as $name => $descriptor) {
            if (!$this->isGloballyEnabled($descriptor)) {
                continue;
            }
            $address = $resolveAddress($descriptor);
            $channels[] = new NotificationChannelState(
                channel: $name,
                label: $descriptor->label(),
                allowed: ObjectNotificationPreferences::channelAllowed($muted, $name),
                hasAddress: $address !== null,
                config: $descriptor->frontendSubscribeConfig(),
                address: $descriptor->displayAddress($address),
            );
        }

        return new NotificationPreferencesSectionData(
            $userId,
            $channels,
            Hilos::notificationTypeRegistryClass()::hasMandatory(),
        );
    }

    /**
     * Matches the stock descriptors by exact class so project overrides keep their own address source.
     *
     * @param AbstractDeliveryChannel $descriptor Enabled channel descriptor
     * @param UserProfileMemory $profile Profile memory of the admitted person
     * @return ?string Resolved address or presence marker, or null when the channel has no address
     * @throws HilosException When an address source cannot be read
     */
    private function addressFromProfile(AbstractDeliveryChannel $descriptor, UserProfileMemory $profile): ?string
    {
        return match ($descriptor::class) {
            MailDeliveryChannel::class => $this->verifiedAddress($profile, [IdentityType::PASSWORD, IdentityType::MAGIC_LINK]),
            SmsDeliveryChannel::class => $this->verifiedAddress($profile, [IdentityType::SMS]),
            PushDeliveryChannel::class => $this->pushPresence($profile),
            default => $descriptor->resolveAddress($profile->userId),
        };
    }

    /**
     * @param UserProfileMemory $profile Profile memory of the admitted person
     * @param list<string> $types Identity types that carry an address for the channel
     * @return ?string Identifier of the verified identity with the lowest id, or null when absent
     * @throws HilosException When the sign-in methods cannot be read
     */
    private function verifiedAddress(UserProfileMemory $profile, array $types): ?string
    {
        $first = null;
        foreach ($profile->identities() as $identity) {
            if ($identity->id === null || !$identity->verified || !in_array($identity->type, $types, true)) {
                continue;
            }
            if ($first === null || $identity->id < $first->id) {
                $first = $identity;
            }
        }

        return $first?->identifier;
    }

    /**
     * @param UserProfileMemory $profile Profile memory of the admitted person
     * @return ?string Presence marker when an active device exists, or null when unavailable
     * @throws HilosException When the device subscriptions cannot be read
     */
    private function pushPresence(UserProfileMemory $profile): ?string
    {
        if (Schema::getTable(EntityPushSubscription::_table) === null) {
            return null;
        }
        foreach ($profile->pushSubscriptions() as $subscription) {
            if ($subscription->goneAt === null) {
                return '1';
            }
        }

        return null;
    }

    /**
     * Reads a recipient's muted channels, or none when the preference table is not activated.
     *
     * A project may register delivery channels without activating the
     * hilos_notification_preference table; the sparse model then treats every
     * channel as allowed, so preferences stay strictly additive.
     *
     * @param int $userId Recipient user id
     * @return list<string> Muted channel names
     * @throws DatabaseException When the preference lookup query fails
     * @throws DbCollectionNotReadableException When nothing here reads the preferences collection, or its readiness is on its way
     */
    private function mutedChannels(int $userId): array
    {
        $preferences = Hilos::$db?->getObjectCollection(HilosDbContext::notificationPreferences);
        if (!$preferences instanceof ObjectNotificationPreferences) {
            return [];
        }

        return $preferences->mutedChannels($userId);
    }

    /**
     * Whether a channel is globally enabled by its settings switch (HIL-200).
     *
     * A channel whose enablement key is not in the settings catalog is treated as
     * disabled, so the recipient is never shown a toggle for a channel the system
     * does not offer.
     *
     * @param AbstractDeliveryChannel $descriptor Channel descriptor
     * @return bool True when the channel's enablement setting is present and true
     * @throws DatabaseException When the persisted setting cannot be read
     * @throws SettingException When the channel's enablement setting cannot be read
     */
    private function isGloballyEnabled(AbstractDeliveryChannel $descriptor): bool
    {
        $key = $descriptor->enabledSettingKey();
        if (Hilos::$setting === null || !isset(Hilos::$setting[$key])) {
            return false;
        }

        return Hilos::$setting[$key]->bool();
    }
}
