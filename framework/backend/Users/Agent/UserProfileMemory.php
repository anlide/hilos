<?php

declare(strict_types=1);

namespace Hilos\Users\Agent;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Database\Exception\View\CollectionNotManualException;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\Object\Item\AccountDeletion as ObjectAccountDeletion;
use Hilos\Database\Object\Item\Identity as ObjectIdentity;
use Hilos\Database\Object\Item\NotificationPreference as ObjectNotificationPreference;
use Hilos\Database\Object\Item\PasskeyCredential as ObjectPasskeyCredential;
use Hilos\Database\Object\Item\PushSubscription as ObjectPushSubscription;
use Hilos\Database\Object\Item\SecondFactorReset as ObjectSecondFactorReset;
use Hilos\Database\View\Item\AccountDeletion;
use Hilos\Database\View\Item\Identity;
use Hilos\Database\View\Item\LegalAcceptance;
use Hilos\Database\View\Item\NotificationPreference;
use Hilos\Database\View\Item\PasskeyCredential;
use Hilos\Database\View\Item\PushSubscription;
use Hilos\Database\View\Item\SecondFactor;
use Hilos\Database\View\Item\SecondFactorBackupCode;
use Hilos\Database\View\Item\SecondFactorReset;
use Hilos\Database\View\Item\SecondFactorSetting;
use Hilos\Database\View\Item\User;
use Hilos\Hilos;

/** Profile reads retained by one person's agent instance. */
final class UserProfileMemory
{
    /** @var ?list<Identity> Complete sign-in methods, or null until read */
    private ?array $identities = null;

    /** @var ?list<PasskeyCredential> Complete passkey credentials, or null until read */
    private ?array $passkeyCredentials = null;

    /** @var ?list<SecondFactor> Complete authenticator enrolments, or null until read */
    private ?array $secondFactors = null;

    /** @var ?list<SecondFactorBackupCode> Complete backup code rows, or null until read */
    private ?array $secondFactorBackupCodes = null;

    private ?SecondFactorSetting $secondFactorSettings = null;
    private bool $secondFactorSettingsLoaded = false;

    /** @var ?list<SecondFactorReset> Complete second-factor reset history, or null until read */
    private ?array $secondFactorResets = null;

    /** @var ?list<AccountDeletion> Complete account deletion history, or null until read */
    private ?array $accountDeletions = null;

    /** @var ?list<NotificationPreference> Complete notification preferences, or null until read */
    private ?array $notificationPreferences = null;

    /** @var ?list<PushSubscription> Complete push subscriptions, or null until read */
    private ?array $pushSubscriptions = null;

    /** @var ?list<LegalAcceptance> Complete legal acceptance history, or null until read */
    private ?array $legalAcceptances = null;

    /**
     * @param int $userId Validated positive person id from the agent's address
     * @param User $user Required row loaded by that id
     */
    public function __construct(private readonly int $userId, private readonly User $user)
    {
    }

    /** @return User The retained person row */
    public function user(): User
    {
        return $this->user;
    }

    /**
     * @return list<Identity> The person's complete set of sign-in methods, retained after a successful read
     * @throws InvalidFormatException When a returned row belongs to a different person or has no owner
     * @throws LogicException When the collection's class links are missing
     * @throws InvalidArgumentException When the column or loaded object type is invalid
     * @throws DatabaseException When the lookup query fails
     * @throws ObjectGetIdStringNotImplementedException When a matched object cannot supply its key
     * @throws CollectionNotManualException When the selection refuses to add a matched row
     */
    public function identities(): array
    {
        if ($this->identities !== null) {
            return $this->identities;
        }

        $identities = [];
        foreach (Hilos::$db->identities->whereColumnIs(ObjectIdentity::userId, $this->userId) as $identity) {
            if ($identity->userId !== $this->userId) {
                throw new InvalidFormatException('The sign-in method selection contains a row outside the profile owner.');
            }
            $identities[] = $identity;
        }

        return $this->identities = $identities;
    }

    /**
     * @return list<PasskeyCredential> The person's complete set of passkey credentials, retained after a successful read
     * @throws InvalidFormatException When a returned credential belongs to a different person
     * @throws LogicException When the collection's class links are missing
     * @throws InvalidArgumentException When the column or loaded object type is invalid
     * @throws DatabaseException When the lookup query fails
     * @throws ObjectGetIdStringNotImplementedException When a matched object cannot supply its key
     * @throws CollectionNotManualException When the selection refuses to add a matched row
     */
    public function passkeyCredentials(): array
    {
        if ($this->passkeyCredentials !== null) {
            return $this->passkeyCredentials;
        }

        $credentials = [];
        foreach (Hilos::$db->passkeyCredentials->whereColumnIs(ObjectPasskeyCredential::userId, $this->userId) as $credential) {
            if ($credential->userId !== $this->userId) {
                throw new InvalidFormatException('The passkey selection contains a credential outside the profile owner.');
            }
            $credentials[] = $credential;
        }

        return $this->passkeyCredentials = $credentials;
    }

    /**
     * @return list<SecondFactor> The person's complete authenticator list in enrolment order
     * @throws InvalidFormatException When a returned authenticator belongs to a different person
     * @throws DatabaseException When the lookup query fails
     * @throws InvalidArgumentException When the query order or loaded object type is invalid
     * @throws LogicException When the collection's class links are missing
     */
    public function secondFactors(): array
    {
        if ($this->secondFactors !== null) {
            return $this->secondFactors;
        }

        $factors = Hilos::$db->secondFactors->listByUser($this->userId);
        foreach ($factors as $factor) {
            if ($factor->userId !== $this->userId) {
                throw new InvalidFormatException('The authenticator selection contains a row outside the profile owner.');
            }
        }

        return $this->secondFactors = $factors;
    }

    /**
     * @return list<SecondFactorBackupCode> The person's complete backup code rows in issue order
     * @throws InvalidFormatException When a returned backup code row belongs to a different person
     * @throws DatabaseException When the lookup query fails
     * @throws InvalidArgumentException When the query order or loaded object type is invalid
     * @throws LogicException When the collection's class links are missing
     */
    public function secondFactorBackupCodes(): array
    {
        if ($this->secondFactorBackupCodes !== null) {
            return $this->secondFactorBackupCodes;
        }

        $codes = Hilos::$db->secondFactorBackupCodes->listByUser($this->userId);
        foreach ($codes as $code) {
            if ($code->userId !== $this->userId) {
                throw new InvalidFormatException('The backup code selection contains a row outside the profile owner.');
            }
        }

        return $this->secondFactorBackupCodes = $codes;
    }

    /**
     * @return ?SecondFactorSetting The person's settings row, or null when absent
     * @throws InvalidFormatException When the returned settings row belongs to a different person
     * @throws ItemNotFoundException When a row found by the existence check cannot be retrieved
     * @throws DatabaseException When the lookup query fails
     * @throws InvalidArgumentException When the loaded object type is invalid
     * @throws LogicException When the collection's class links are missing
     */
    public function secondFactorSettings(): ?SecondFactorSetting
    {
        if ($this->secondFactorSettingsLoaded) {
            return $this->secondFactorSettings;
        }

        $settings = Hilos::$db->secondFactorSettings[$this->userId] ?? null;
        if ($settings !== null && $settings->userId !== $this->userId) {
            throw new InvalidFormatException('The second-factor settings row is outside the profile owner.');
        }

        $this->secondFactorSettings = $settings;
        $this->secondFactorSettingsLoaded = true;

        return $settings;
    }

    /**
     * @return list<SecondFactorReset> All of the person's reset requests, including closed ones
     * @throws InvalidFormatException When a returned reset request belongs to a different person
     * @throws LogicException When the collection's class links are missing
     * @throws InvalidArgumentException When the column or loaded object type is invalid
     * @throws DatabaseException When the lookup query fails
     * @throws ObjectGetIdStringNotImplementedException When a matched object cannot supply its key
     * @throws CollectionNotManualException When the selection refuses to add a matched row
     */
    public function secondFactorResets(): array
    {
        if ($this->secondFactorResets !== null) {
            return $this->secondFactorResets;
        }

        $resets = [];
        foreach (Hilos::$db->secondFactorResets->whereColumnIs(ObjectSecondFactorReset::userId, $this->userId) as $reset) {
            if ($reset->userId !== $this->userId) {
                throw new InvalidFormatException('The reset request selection contains a row outside the profile owner.');
            }
            $resets[] = $reset;
        }

        return $this->secondFactorResets = $resets;
    }

    /**
     * @return list<AccountDeletion> All of the person's deletion requests, including closed ones
     * @throws InvalidFormatException When a returned deletion request belongs to a different person
     * @throws LogicException When the collection's class links are missing
     * @throws InvalidArgumentException When the column or loaded object type is invalid
     * @throws DatabaseException When the lookup query fails
     * @throws ObjectGetIdStringNotImplementedException When a matched object cannot supply its key
     * @throws CollectionNotManualException When the selection refuses to add a matched row
     */
    public function accountDeletions(): array
    {
        if ($this->accountDeletions !== null) {
            return $this->accountDeletions;
        }

        $deletions = [];
        foreach (Hilos::$db->accountDeletions->whereColumnIs(ObjectAccountDeletion::userId, $this->userId) as $deletion) {
            if ($deletion->userId !== $this->userId) {
                throw new InvalidFormatException('The deletion request selection contains a row outside the profile owner.');
            }
            $deletions[] = $deletion;
        }

        return $this->accountDeletions = $deletions;
    }

    /**
     * @return list<NotificationPreference> All stored notification preferences for the person
     * @throws InvalidFormatException When a returned preference belongs to a different person
     * @throws LogicException When the collection's class links are missing
     * @throws InvalidArgumentException When the column or loaded object type is invalid
     * @throws DatabaseException When the lookup query fails
     * @throws ObjectGetIdStringNotImplementedException When a matched object cannot supply its key
     * @throws CollectionNotManualException When the selection refuses to add a matched row
     */
    public function notificationPreferences(): array
    {
        if ($this->notificationPreferences !== null) {
            return $this->notificationPreferences;
        }

        $preferences = [];
        foreach (Hilos::$db->notificationPreferences->whereColumnIs(ObjectNotificationPreference::userId, $this->userId) as $preference) {
            if ($preference->userId !== $this->userId) {
                throw new InvalidFormatException('The notification preference selection contains a row outside the profile owner.');
            }
            $preferences[] = $preference;
        }

        return $this->notificationPreferences = $preferences;
    }

    /**
     * @return list<PushSubscription> All of the person's push subscriptions, including expired devices
     * @throws InvalidFormatException When a returned subscription belongs to a different person
     * @throws LogicException When the collection's class links are missing
     * @throws InvalidArgumentException When the column or loaded object type is invalid
     * @throws DatabaseException When the lookup query fails
     * @throws ObjectGetIdStringNotImplementedException When a matched object cannot supply its key
     * @throws CollectionNotManualException When the selection refuses to add a matched row
     */
    public function pushSubscriptions(): array
    {
        if ($this->pushSubscriptions !== null) {
            return $this->pushSubscriptions;
        }

        $subscriptions = [];
        foreach (Hilos::$db->pushSubscriptions->whereColumnIs(ObjectPushSubscription::userId, $this->userId) as $subscription) {
            if ($subscription->userId !== $this->userId) {
                throw new InvalidFormatException('The push subscription selection contains a row outside the profile owner.');
            }
            $subscriptions[] = $subscription;
        }

        return $this->pushSubscriptions = $subscriptions;
    }

    /**
     * @return list<LegalAcceptance> All of the person's legal acceptances ordered by acceptance time, then id
     * @throws InvalidFormatException When a returned acceptance belongs to a different person
     * @throws DatabaseException When the lookup query fails
     * @throws InvalidArgumentException When the query or loaded object type is invalid
     * @throws ObjectGetIdStringNotImplementedException When a matched object cannot supply its key
     * @throws LogicException When the collection's class links are missing
     * @throws CollectionNotManualException When the selection refuses to add a matched row
     */
    public function legalAcceptances(): array
    {
        if ($this->legalAcceptances !== null) {
            return $this->legalAcceptances;
        }

        $acceptances = [];
        foreach (Hilos::$db->legalAcceptances->ofUser($this->userId) as $acceptance) {
            if ($acceptance->userId !== $this->userId) {
                throw new InvalidFormatException('The legal acceptance selection contains a row outside the profile owner.');
            }
            $acceptances[] = $acceptance;
        }

        return $this->legalAcceptances = $acceptances;
    }
}
