<?php

declare(strict_types=1);

namespace Hilos\Core\Feature\Definition;

use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Feature\FeatureDefinition;
use Hilos\Core\Feature\FeatureRequirements;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\Entity\Item\AccessLogEntry;
use Hilos\Database\Entity\Item\AccountDeletion;
use Hilos\Database\Entity\Item\LegalAcceptance;
use Hilos\Database\Entity\Item\AccountOperation;
use Hilos\Database\Entity\Item\AccountOperationAssignment;
use Hilos\Database\Entity\Item\AccountOperationResult;
use Hilos\Database\Entity\Item\AccountMergeCopy;
use Hilos\Database\Entity\Item\AccountMergeFence;
use Hilos\Database\Entity\Item\LegalAcceptanceExport;
use Hilos\Database\Entity\Item\DataExport;
use Hilos\Database\Entity\Item\Identity;
use Hilos\Database\Entity\Item\OAuthProvider;
use Hilos\Database\Entity\Item\PasskeyCredential;
use Hilos\Database\Entity\Item\RegistrationReservation;
use Hilos\Database\Entity\Item\SecondFactor;
use Hilos\Database\Entity\Item\SecondFactorBackupCode;
use Hilos\Database\Entity\Item\SecondFactorReset;
use Hilos\Database\Entity\Item\SecondFactorSetting;
use Hilos\Database\Entity\Item\SecondFactorTrust;
use Hilos\Database\Entity\Item\SecondFactorTrustRestriction;
use Hilos\Database\Entity\Item\StepUp;
use Hilos\Database\Entity\Item\UserMerge;
use Hilos\Database\Entity\Item\UserRename;
use Hilos\Database\Entity\Item\UserVerification;
use Hilos\Database\Entity\Item\WebauthnRp;
use Hilos\Pages\AbstractHilosProfileDataPage;
use Hilos\Pages\AbstractHilosProfilePage;
use Hilos\Runtime\Exception\Rt\StateCollectionNotFoundException;
use Hilos\Runtime\State\Collection\HilosCodeSendAttempts as StateHilosCodeSendAttempts;
use Hilos\Runtime\State\Collection\HilosOAuthTrips as StateHilosOAuthTrips;
use Hilos\Runtime\State\Collection\HilosProfileFlows as StateHilosProfileFlows;
use Hilos\Runtime\State\Collection\HilosProfileNameChanges as StateHilosProfileNameChanges;
use Hilos\Runtime\State\Collection\RecoveryWaiters as StateRecoveryWaiters;
use Hilos\Runtime\State\Collection\RegistrationWaiters as StateRegistrationWaiters;
use Hilos\Runtime\State\Item\HilosCodeSendAttempt as StateHilosCodeSendAttempt;
use Hilos\Runtime\State\Item\HilosOAuthTrip as StateHilosOAuthTrip;
use Hilos\Runtime\State\Item\HilosProfileFlow as StateHilosProfileFlow;
use Hilos\Runtime\State\Item\HilosProfileNameChange as StateHilosProfileNameChange;
use Hilos\Runtime\State\Item\RecoveryWaiter as StateRecoveryWaiter;
use Hilos\Runtime\State\Item\RegistrationWaiter as StateRegistrationWaiter;
use Hilos\Runtime\View\Actions\Collection\HilosCodeSendAttemptsActions;
use Hilos\Runtime\View\Actions\Collection\HilosOAuthTripsActions;
use Hilos\Runtime\View\Actions\Collection\HilosProfileFlowsActions;
use Hilos\Runtime\View\Actions\Collection\HilosProfileNameChangesActions;
use Hilos\Runtime\View\Actions\Collection\RecoveryWaitersActions;
use Hilos\Runtime\View\Actions\Collection\RegistrationWaitersActions;
use Hilos\Runtime\View\Actions\Item\HilosOAuthTripActions;
use Hilos\Runtime\View\Actions\Item\HilosProfileNameChangeActions;
use Hilos\Runtime\View\Collection\HilosCodeSendAttempts;
use Hilos\Runtime\View\Collection\HilosOAuthTrips;
use Hilos\Runtime\View\Collection\HilosProfileFlows;
use Hilos\Runtime\View\Collection\HilosProfileNameChanges;
use Hilos\Runtime\View\Collection\RecoveryWaiters;
use Hilos\Runtime\View\Collection\RegistrationWaiters;
use Hilos\Runtime\View\Context\RtContext;

/**
 * The sign-in surface: its commands, the library that owns them, and the tables they write.
 *
 * The project owes this feature two library agent pairs and a data-export agent. One library is
 * {@see AbstractUsersLibraryAgent}, which owns the user set and executes every command of
 * the surface; the other is {@see AbstractSessionsLibraryAgent}, which owns the sessions
 * those commands end in. Both are named by agent type like every other obligation in the
 * registry - until HIL-710 the session holder was FOUND instead, by looking for a class
 * that mixed a trait in, and that was the last requirement in the framework answered by
 * inspecting classes rather than by reading a declaration.
 *
 * The sign-in form itself remains a protocol surface drawn by the frontend over action names,
 * but AUTH now requires the project to register both the profile root page and its
 * data-export copy page.
 *
 * `requires` is deliberately EMPTY. Signing in with a password, with no SMS channel and no
 * anti-abuse layer, is a legitimate delivery; AUTH_THROTTLE and CODE_CHANNELS add to the
 * surface and are declared on their own.
 *
 * The two parked-surface collections are mounted here rather than by the project for the
 * reason the registry exists: they are the sign-in flow's own rows, read wherever a waiting
 * tab is converged, and a project that mounted them by hand would be declaring the feature
 * twice - with the second declaration free to drift. The send-progress line stands with them
 * for the same reason and one of its own (HIL-826): a project with no sign-in surface has no
 * codes to send, so there is nothing for the line to describe. The provider sign-ins tabs are
 * waiting on stand with them for the same two reasons (HIL-1044).
 */
final class AuthFeature extends FeatureDefinition
{
    /**
     * @return HilosFeature Sign-in feature case
     */
    public function feature(): HilosFeature
    {
        return HilosFeature::AUTH;
    }

    /**
     * @return FeatureRequirements The profile and data-export pages, library and export agents, and the tables they use
     */
    public function requirements(): FeatureRequirements
    {
        return new FeatureRequirements(
            requiredPages: [AbstractHilosProfilePage::class, AbstractHilosProfileDataPage::class],
            requiredAgents: [HilosAgentType::HILOS_USERS_LIBRARY, HilosAgentType::HILOS_DATA_EXPORT],
            // Required as strictly, owned less so: a session is not a sign-in, and the two
            // demos with no login carry sessions without ever declaring this feature.
            requiredSharedAgents: [HilosAgentType::HILOS_SESSIONS_LIBRARY],
            requiredDbTables: [
                Identity::_table,
                UserVerification::_table,
                PasskeyCredential::_table,
                WebauthnRp::_table,
                RegistrationReservation::_table,
                SecondFactor::_table,
                SecondFactorBackupCode::_table,
                SecondFactorTrust::_table,
                SecondFactorTrustRestriction::_table,
                SecondFactorReset::_table,
                SecondFactorSetting::_table,
                StepUp::_table,
                AccessLogEntry::_table,
                AccountDeletion::_table,
                AccountOperation::_table,
                AccountOperationAssignment::_table,
                AccountOperationResult::_table,
                AccountMergeCopy::_table,
                AccountMergeFence::_table,
                LegalAcceptance::_table,
                DataExport::_table,
                UserRename::_table,
                UserMerge::_table,
                OAuthProvider::_table,
                LegalAcceptanceExport::_table,
            ],
        );
    }

    /**
     * Carries the parked sign-in surfaces, the send-progress line, the provider sign-ins in
     * flight and the profile windows half-way through, declared beside the mount it describes.
     *
     * @return bool Always true
     */
    public function mountsRuntime(): bool
    {
        return true;
    }

    /**
     * Mounts the registration and recovery waits, the send-progress line, the provider sign-ins
     * in flight and the profile windows' flows (HIL-1182) with their framework representation.
     *
     * The representation is not optional decoration: the actions class is the only write
     * path that queues an RT sync, so a collection mounted without it would change in the
     * holder's worker and nowhere else.
     *
     * @param RtContext $context Runtime context being built
     * @throws StateCollectionNotFoundException When a collection is represented before it is mounted
     */
    public function mount(RtContext $context): void
    {
        $context->mountFeatureCollection(StateRegistrationWaiter::RT_COLLECTION, StateRegistrationWaiters::init());
        $context->setRepresent(
            StateRegistrationWaiter::RT_COLLECTION,
            RegistrationWaiters::class,
            RegistrationWaitersActions::class,
        );
        $context->mountFeatureCollection(StateRecoveryWaiter::RT_COLLECTION, StateRecoveryWaiters::init());
        $context->setRepresent(
            StateRecoveryWaiter::RT_COLLECTION,
            RecoveryWaiters::class,
            RecoveryWaitersActions::class,
        );
        $context->mountFeatureCollection(
            StateHilosCodeSendAttempt::RT_COLLECTION,
            StateHilosCodeSendAttempts::init(),
        );
        $context->setRepresent(
            StateHilosCodeSendAttempt::RT_COLLECTION,
            HilosCodeSendAttempts::class,
            HilosCodeSendAttemptsActions::class,
        );
        $context->mountFeatureCollection(StateHilosOAuthTrip::RT_COLLECTION, StateHilosOAuthTrips::init());
        $context->setRepresent(
            StateHilosOAuthTrip::RT_COLLECTION,
            HilosOAuthTrips::class,
            HilosOAuthTripsActions::class,
            HilosOAuthTripActions::class,
        );
        $context->mountFeatureCollection(StateHilosProfileFlow::RT_COLLECTION, StateHilosProfileFlows::init());
        $context->setRepresent(
            StateHilosProfileFlow::RT_COLLECTION,
            HilosProfileFlows::class,
            HilosProfileFlowsActions::class,
        );
        $context->mountFeatureCollection(StateHilosProfileNameChange::RT_COLLECTION, StateHilosProfileNameChanges::init());
        $context->setRepresent(
            StateHilosProfileNameChange::RT_COLLECTION,
            HilosProfileNameChanges::class,
            HilosProfileNameChangesActions::class,
            HilosProfileNameChangeActions::class,
        );
    }
}
