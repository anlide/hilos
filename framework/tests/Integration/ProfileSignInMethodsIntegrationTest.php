<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\Code\DTO\CodeSendReplyDTO;
use Hilos\Auth\Exception\PasswordTooCommonException;
use Hilos\Auth\Library\Command\AuthMessages;
use Hilos\Auth\Library\DTO\ProfileAddPasswordConfirmActionDTO;
use Hilos\Auth\Library\DTO\ProfileAddPasswordRequestActionDTO;
use Hilos\Auth\Library\DTO\ProfileAddSmsConfirmActionDTO;
use Hilos\Auth\Library\DTO\ProfileAddSmsRequestActionDTO;
use Hilos\Auth\Library\DTO\ProfilePasswordUpdatedSignalData;
use Hilos\Auth\Library\DTO\ProfileSetPasswordActionDTO;
use Hilos\Auth\Library\DTO\ProfileUnlinkIdentityActionDTO;
use Hilos\Auth\Session\DTO\ProfileFlowsSignalData;
use Hilos\Auth\StepUp\StepUpMessages;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Auth\StepUp\StepUpSettings;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\ValueTooShortException;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Database\Database;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\Verification\VerificationType;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Mail\Template\MailTemplateCatalogConstants;
use Hilos\Runtime\State\Item\HilosCodeSendAttempt;
use Hilos\Runtime\State\Item\HilosProfileFlow;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Utils\Helpers\TimeHelper;

/**
 * Profile sign-in methods: first password, code-proven additions and unlink (HIL-1137, HIL-300).
 * Existing passwords are refused here; PasswordChangeIntegrationTest covers their change.
 *
 * Every add is the operation 'add_sign_in_method' (HIL-1138): a case whose person has a proof to
 * be asked for seeds the confirmation the step would have written, and the cases at the end pin
 * what the gate does without it, without a proof, and switched off.
 */
final class ProfileSignInMethodsIntegrationTest extends ProfileIntegrationTestCase
{
    private const string EMAIL = 'profile@example.test';
    private const string OTHER_EMAIL = 'someone-else@example.test';
    private const string PASSWORD = 'correct horse battery';
    private const string NEW_PASSWORD = 'a-brand-new-secret';
    private const string PHONE = '+15551231137';
    private const string OTHER_PHONE = '+15551231138';
    private const string CODE = '424242';
    private const string WRONG_CODE = '000000';

    /**
     * The former change entrance cannot bypass operation confirmation or the address code.
     *
     * @throws HilosException When the seed or command fails
     */
    public function testSetPasswordOnAnAccountWithAPasswordIsRefused(): void
    {
        $this->seedPassword();
        $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD);
        $this->assertRefused(
            AuthMessages::ALREADY_HAS_PASSWORD,
            HilosSignalConstants::PROFILE_SET_PASSWORD,
            new ProfileSetPasswordActionDTO(self::NEW_PASSWORD),
        );

        self::assertTrue(Hilos::$db->identities->findPasswordByUser(self::USER_ID)?->verifyPassword(self::PASSWORD));
        self::assertSame([], $this->passwordUpdates());
    }

    /**
     * An account with a confirmed address and no password gets a confirmed one without a code.
     *
     * @throws HilosException When the seed or the command fails
     */
    public function testAddPasswordOnAConfirmedAddressCreatesAConfirmedIdentity(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD);

        $before = TimeHelper::nowMs();
        $this->submitStep(HilosSignalConstants::PROFILE_SET_PASSWORD, new ProfileSetPasswordActionDTO(self::NEW_PASSWORD));

        $identity = Hilos::$db->identities->findByIdentity(IdentityType::PASSWORD, self::EMAIL);
        self::assertSame(self::USER_ID, $identity?->userId);
        self::assertTrue($identity->verified);
        self::assertTrue($identity->verifyPassword(self::NEW_PASSWORD));
        self::assertGreaterThanOrEqual($before, $identity->passwordChangedAt);
        self::assertLessThanOrEqual(TimeHelper::nowMs(), $identity->passwordChangedAt);
        self::assertSame(
            $identity->passwordChangedAt,
            (int)Database::sql('SELECT `password_changed_at` FROM `hilos_identity` WHERE `id` = ?', [$identity->id])
                ->rows()[0]['password_changed_at'],
        );
        self::assertSame(
            [
                [self::ACCEPT_KEY, ProfilePasswordUpdatedSignalData::MODE_ADDED],
                [self::OTHER_ACCEPT_KEY, ProfilePasswordUpdatedSignalData::MODE_ADDED],
            ],
            $this->passwordUpdates(),
        );
    }

    /**
     * A confirmed address does not allow adding a common password (HIL-650).
     *
     * @throws HilosException When the seed or the command fails
     */
    public function testAddCommonPasswordOnAConfirmedAddressIsRefused(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD);

        try {
            $this->submit(HilosSignalConstants::PROFILE_SET_PASSWORD, new ProfileSetPasswordActionDTO('12345678'));
            self::fail('A common first password must be refused');
        } catch (PasswordTooCommonException) {
            // refused
        }

        self::assertNull(Hilos::$db->identities->findPasswordByUser(self::USER_ID));
        self::assertSame([], $this->passwordUpdates());
    }

    /**
     * An account without a confirmed address is sent to prove one first.
     *
     * @throws HilosException When the command fails for another reason
     */
    public function testAddPasswordWithoutAConfirmedAddressIsRefused(): void
    {
        $this->assertRefused(
            AuthMessages::CONFIRM_EMAIL_FIRST,
            HilosSignalConstants::PROFILE_SET_PASSWORD,
            new ProfileSetPasswordActionDTO(self::NEW_PASSWORD),
        );

        self::assertSame([], self::rowsOf(self::USER_ID));
        self::assertSame([], $this->passwordUpdates());
    }

    /**
     * A tab whose session lost its person is refused before anything is read.
     *
     * @throws HilosException When the command fails for another reason
     */
    public function testASignedOutTabIsRefused(): void
    {
        $this->expectException(ItemNotFoundForUpdateException::class);
        $this->expectExceptionMessage('User session not found');

        $this->submit(
            HilosSignalConstants::PROFILE_SET_PASSWORD,
            new ProfileSetPasswordActionDTO(self::NEW_PASSWORD),
            self::ANONYMOUS_ACCEPT_KEY,
        );
    }

    /**
     * A free address is issued an `email_add` code for the person, and mailed.
     *
     * @throws HilosException When the command fails
     */
    public function testAddPasswordRequestMailsACodeToAFreeAddress(): void
    {
        $reply = $this->submitStep(
            HilosSignalConstants::PROFILE_ADD_PASSWORD_REQUEST,
            new ProfileAddPasswordRequestActionDTO(strtoupper(self::EMAIL)),
        );
        self::assertInstanceOf(CodeSendReplyDTO::class, $reply);
        self::assertTrue($reply->sent);
        self::assertSame(StepUpOperationKey::ADD_SIGN_IN_METHOD, $this->codeSendLine()?->purpose);
        self::assertSame($reply->resendAt, $this->codeSendLine()?->resendAt);

        $challenge = $this->verifications()->findActive(VerificationType::EMAIL_ADD, self::EMAIL, self::MAX_ATTEMPTS);
        self::assertSame(self::USER_ID, $challenge?->userId);
        self::assertSame(
            [[self::EMAIL, MailTemplateCatalogConstants::AUTH_EMAIL_ADD]],
            $this->mailer->sentTo(MailTemplateCatalogConstants::AUTH_EMAIL_ADD),
        );
        $flow = $this->profileFlows()[HilosProfileFlow::idFor(
            ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN),
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
        )];
        self::assertSame(HilosProfileFlow::STEP_EMAIL_SENT, $flow?->step);
        self::assertSame(self::EMAIL, $flow?->address);
        self::assertSame(self::EMAIL, $flow?->target);
        self::assertSame($reply->expiresAt, $flow?->expiresAt);
        self::assertSame(
            [[
                HilosProfileFlow::operation => StepUpOperationKey::ADD_SIGN_IN_METHOD,
                HilosProfileFlow::step => HilosProfileFlow::STEP_EMAIL_SENT,
                HilosProfileFlow::address => self::EMAIL,
                HilosProfileFlow::target => self::EMAIL,
            ]],
            $this->profileFlowFrames()[0]->flows,
        );
    }

    /**
     * A malformed address, and one another account confirmed, are refused and mailed nothing.
     *
     * @throws HilosException When the seed fails
     */
    public function testAddPasswordRequestRefusesAnAddressItMayNotMail(): void
    {
        self::seedIdentity(self::OTHER_USER_ID, IdentityType::MAGIC_LINK, self::OTHER_EMAIL);

        $this->assertRefused(
            AuthMessages::INVALID_EMAIL,
            HilosSignalConstants::PROFILE_ADD_PASSWORD_REQUEST,
            new ProfileAddPasswordRequestActionDTO('not-an-address'),
        );
        $this->assertRefused(
            AuthMessages::EMAIL_IN_USE,
            HilosSignalConstants::PROFILE_ADD_PASSWORD_REQUEST,
            new ProfileAddPasswordRequestActionDTO(self::OTHER_EMAIL),
        );

        self::assertNull($this->verifications()->findActive(VerificationType::EMAIL_ADD, self::OTHER_EMAIL, self::MAX_ATTEMPTS));
        self::assertSame([], $this->mailer->sent);
    }

    /**
     * Confirming an email addition needs this session's matching step before spending the code.
     *
     * @throws HilosException When a seed or runtime write fails
     */
    public function testAddPasswordConfirmRefusesMissingForeignAndWrongStepsWithoutSpendingTheCode(): void
    {
        $this->seedCode(VerificationType::EMAIL_ADD, self::EMAIL, self::USER_ID, self::CODE);
        $dto = new ProfileAddPasswordConfirmActionDTO(self::CODE, self::NEW_PASSWORD);

        $this->assertRefused(AuthMessages::INVALID_CODE, HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM, $dto);
        $this->seedFlow(
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            HilosProfileFlow::STEP_EMAIL_SENT,
            VerificationType::EMAIL_ADD,
            self::EMAIL,
            self::EMAIL,
            self::OTHER_USER_ID,
        );
        $this->assertRefused(AuthMessages::INVALID_CODE, HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM, $dto);
        $this->seedFlow(
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            HilosProfileFlow::STEP_PHONE_SENT,
            VerificationType::EMAIL_ADD,
            self::EMAIL,
            self::EMAIL,
        );
        $this->assertRefused(AuthMessages::INVALID_CODE, HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM, $dto);

        self::assertNull(Hilos::$db->identities->findPasswordByUser(self::USER_ID));
        self::assertNotNull($this->verifications()->findActive(VerificationType::EMAIL_ADD, self::EMAIL, self::MAX_ATTEMPTS));
    }

    /**
     * The right code writes a confirmed password on the proven address and tells every tab.
     *
     * @throws HilosException When the seed or the command fails
     */
    public function testAddPasswordConfirmCreatesAConfirmedPasswordAndSignalsAdded(): void
    {
        $this->seedCode(VerificationType::EMAIL_ADD, self::EMAIL, self::USER_ID, self::CODE);
        $this->seedFlow(
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            HilosProfileFlow::STEP_EMAIL_SENT,
            VerificationType::EMAIL_ADD,
            self::EMAIL,
            self::EMAIL,
        );

        $this->submitStep(
            HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM,
            new ProfileAddPasswordConfirmActionDTO(self::CODE, self::NEW_PASSWORD),
        );

        $identity = Hilos::$db->identities->findByIdentity(IdentityType::PASSWORD, self::EMAIL);
        self::assertSame(self::USER_ID, $identity?->userId);
        self::assertTrue($identity->verified);
        self::assertTrue($identity->verifyPassword(self::NEW_PASSWORD));
        self::assertNull($this->flowStep(StepUpOperationKey::ADD_SIGN_IN_METHOD));
        $signals = $this->drainSignals();
        $updates = [];
        $frames = [];
        foreach ($signals as $signal) {
            if ($signal->signalName->getName() === HilosSignalConstants::PROFILE_PASSWORD_UPDATED) {
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                self::assertInstanceOf(ProfilePasswordUpdatedSignalData::class, $signal->data->data);
                $updates[] = [(string)$signal->data->targetAcceptKey, $signal->data->data->mode];
            }
            if ($signal->signalName->getName() === HilosSignalConstants::HILOS_PROFILE_FLOWS) {
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                self::assertInstanceOf(ProfileFlowsSignalData::class, $signal->data->data);
                $frames[] = $signal->data->data;
            }
        }
        self::assertSame([], $frames[0]->flows);
        self::assertSame(
            [
                [self::ACCEPT_KEY, ProfilePasswordUpdatedSignalData::MODE_ADDED],
                [self::OTHER_ACCEPT_KEY, ProfilePasswordUpdatedSignalData::MODE_ADDED],
            ],
            $updates,
        );
    }

    /**
     * An account that already has a password is refused a second one, and the code survives (HIL-692).
     *
     * @throws HilosException When the seed fails
     */
    public function testAddPasswordConfirmRefusesASecondPasswordWithoutSpendingTheCode(): void
    {
        $this->seedPassword();
        $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD);
        $this->seedCode(VerificationType::EMAIL_ADD, self::OTHER_EMAIL, self::USER_ID, self::CODE);
        $this->seedFlow(
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            HilosProfileFlow::STEP_EMAIL_SENT,
            VerificationType::EMAIL_ADD,
            self::OTHER_EMAIL,
            self::OTHER_EMAIL,
        );

        $this->assertRefused(
            AuthMessages::ALREADY_HAS_PASSWORD,
            HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM,
            new ProfileAddPasswordConfirmActionDTO(self::CODE, self::NEW_PASSWORD),
        );

        self::assertSame(self::EMAIL, Hilos::$db->identities->findPasswordByUser(self::USER_ID)?->identifier);
        self::assertNotNull(
            $this->verifications()->findActive(VerificationType::EMAIL_ADD, self::OTHER_EMAIL, self::MAX_ATTEMPTS),
            'A refusal the code could not have changed must not burn it',
        );
        self::assertSame([], $this->passwordUpdates());
    }

    /**
     * A weak password is refused before the code is looked at, so the code survives.
     *
     * @throws HilosException When the seed fails
     */
    public function testAddPasswordConfirmRefusesAWeakPasswordBeforeTheCode(): void
    {
        $this->seedCode(VerificationType::EMAIL_ADD, self::EMAIL, self::USER_ID, self::CODE);
        $this->seedFlow(
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            HilosProfileFlow::STEP_EMAIL_SENT,
            VerificationType::EMAIL_ADD,
            self::EMAIL,
            self::EMAIL,
        );

        try {
            $this->submit(
                HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM,
                new ProfileAddPasswordConfirmActionDTO(self::CODE, 'short'),
            );
            self::fail('A weak password must be refused');
        } catch (ValueTooShortException) {
            // refused
        }

        self::assertNull(Hilos::$db->identities->findByIdentity(IdentityType::PASSWORD, self::EMAIL));
        self::assertNotNull(
            $this->verifications()->findActive(VerificationType::EMAIL_ADD, self::EMAIL, self::MAX_ATTEMPTS),
            'A weak password must not burn the code',
        );
    }

    /**
     * A common password leaves the email code available for a second submit (HIL-650).
     *
     * @throws HilosException When the seed or the command fails
     */
    public function testAddPasswordConfirmRefusesACommonPasswordBeforeTheCode(): void
    {
        $this->seedCode(VerificationType::EMAIL_ADD, self::EMAIL, self::USER_ID, self::CODE);
        $this->seedFlow(
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            HilosProfileFlow::STEP_EMAIL_SENT,
            VerificationType::EMAIL_ADD,
            self::EMAIL,
            self::EMAIL,
        );

        try {
            $this->submitStep(
                HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM,
                new ProfileAddPasswordConfirmActionDTO(self::CODE, '12345678'),
            );
            self::fail('A common password must be refused before spending the code');
        } catch (PasswordTooCommonException) {
            // refused
        }

        self::assertNull(Hilos::$db->identities->findPasswordByUser(self::USER_ID));
        self::assertNotNull($this->verifications()->findActive(VerificationType::EMAIL_ADD, self::EMAIL, self::MAX_ATTEMPTS));
        self::assertSame([], $this->passwordUpdates());

        $this->submitStep(
            HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM,
            new ProfileAddPasswordConfirmActionDTO(self::CODE, self::NEW_PASSWORD),
        );
        self::assertTrue(Hilos::$db->identities->findPasswordByUser(self::USER_ID)?->verifyPassword(self::NEW_PASSWORD));
    }

    /**
     * A wrong code, and one minted for somebody else, are answered alike and write nothing.
     *
     * @throws HilosException When the seed fails
     */
    public function testAddPasswordConfirmRefusesAWrongOrForeignCode(): void
    {
        $this->seedCode(VerificationType::EMAIL_ADD, self::EMAIL, self::USER_ID, self::CODE);
        $this->seedCode(VerificationType::EMAIL_ADD, self::OTHER_EMAIL, self::OTHER_USER_ID, self::CODE);
        $this->seedFlow(
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            HilosProfileFlow::STEP_EMAIL_SENT,
            VerificationType::EMAIL_ADD,
            self::EMAIL,
            self::EMAIL,
        );

        $this->assertRefused(
            AuthMessages::INVALID_CODE,
            HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM,
            new ProfileAddPasswordConfirmActionDTO(self::WRONG_CODE, self::NEW_PASSWORD),
        );
        self::assertSame(HilosProfileFlow::STEP_EMAIL_SENT, $this->flowStep(StepUpOperationKey::ADD_SIGN_IN_METHOD));
        $this->seedFlow(
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            HilosProfileFlow::STEP_EMAIL_SENT,
            VerificationType::EMAIL_ADD,
            self::OTHER_EMAIL,
            self::OTHER_EMAIL,
        );
        $this->assertRefused(
            AuthMessages::INVALID_CODE,
            HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM,
            new ProfileAddPasswordConfirmActionDTO(self::CODE, self::NEW_PASSWORD),
        );

        self::assertSame([], self::rowsOf(self::USER_ID));
        self::assertSame([], $this->passwordUpdates());
    }

    /**
     * Step 1 of a phone issues an `sms_add` code for the person on the normalized number.
     *
     * @throws HilosException When the command fails
     */
    public function testAddSmsRequestIssuesACodeForTheNormalizedNumber(): void
    {
        $reply = $this->submitStep(
            HilosSignalConstants::PROFILE_ADD_SMS_REQUEST,
            new ProfileAddSmsRequestActionDTO('+1 555 123 1137'),
        );
        self::assertInstanceOf(CodeSendReplyDTO::class, $reply);
        self::assertTrue($reply->sent);
        self::assertSame(StepUpOperationKey::ADD_SIGN_IN_METHOD, $this->codeSendLine()?->purpose);
        self::assertSame($reply->resendAt, $this->codeSendLine()?->resendAt);

        self::assertSame(
            self::USER_ID,
            $this->verifications()->findActive(VerificationType::SMS_ADD, self::PHONE, self::MAX_ATTEMPTS)?->userId,
        );
        $flow = $this->profileFlows()[HilosProfileFlow::idFor(
            ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN),
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
        )];
        self::assertSame(HilosProfileFlow::STEP_PHONE_SENT, $flow?->step);
        self::assertSame(self::PHONE, $flow?->address);
        self::assertSame(self::PHONE, $flow?->target);
        self::assertSame($reply->expiresAt, $flow?->expiresAt);
        self::assertSame(
            [[
                HilosProfileFlow::operation => StepUpOperationKey::ADD_SIGN_IN_METHOD,
                HilosProfileFlow::step => HilosProfileFlow::STEP_PHONE_SENT,
                HilosProfileFlow::address => self::PHONE,
                HilosProfileFlow::target => self::PHONE,
            ]],
            $this->profileFlowFrames()[0]->flows,
        );
    }

    /**
     * A new send in this session moves the one add-method flow to the new number.
     *
     * @throws HilosException When either request or the holder fails
     */
    public function testAddSmsRequestToAnotherNumberReplacesTheSessionFlow(): void
    {
        $this->submitStep(HilosSignalConstants::PROFILE_ADD_SMS_REQUEST, new ProfileAddSmsRequestActionDTO(self::PHONE));
        $this->profileFlowFrames();
        $reply = $this->submitStep(
            HilosSignalConstants::PROFILE_ADD_SMS_REQUEST,
            new ProfileAddSmsRequestActionDTO(self::OTHER_PHONE),
        );

        $flow = $this->profileFlows()[HilosProfileFlow::idFor(
            ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN),
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
        )];
        self::assertSame(self::OTHER_PHONE, $flow?->address);
        self::assertSame(self::OTHER_PHONE, $flow?->target);
        self::assertSame($reply?->expiresAt, $flow?->expiresAt);
        self::assertSame(self::OTHER_PHONE, $this->profileFlowFrames()[0]->flows[0][HilosProfileFlow::target]);
    }

    /**
     * Confirming a phone addition needs this session's matching step before spending the code.
     *
     * @throws HilosException When a seed or runtime write fails
     */
    public function testAddSmsConfirmRefusesMissingForeignAndWrongStepsWithoutSpendingTheCode(): void
    {
        $this->seedCode(VerificationType::SMS_ADD, self::PHONE, self::USER_ID, self::CODE);
        $dto = new ProfileAddSmsConfirmActionDTO(self::CODE);

        $this->assertRefused(AuthMessages::INVALID_CODE, HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM, $dto);
        $this->seedFlow(
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            HilosProfileFlow::STEP_PHONE_SENT,
            VerificationType::SMS_ADD,
            self::PHONE,
            self::PHONE,
            self::OTHER_USER_ID,
        );
        $this->assertRefused(AuthMessages::INVALID_CODE, HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM, $dto);
        $this->seedFlow(
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            HilosProfileFlow::STEP_EMAIL_SENT,
            VerificationType::SMS_ADD,
            self::PHONE,
            self::PHONE,
        );
        $this->assertRefused(AuthMessages::INVALID_CODE, HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM, $dto);

        self::assertSame([], self::rowsOf(self::USER_ID));
        self::assertNotNull($this->verifications()->findActive(VerificationType::SMS_ADD, self::PHONE, self::MAX_ATTEMPTS));
    }

    /** @throws HilosException When the code or its pause history cannot be written */
    public function testAddSmsRequestRefusesTheSendCapAndClosesItsLine(): void
    {
        $key = EnvConstants::HILOS_VERIFICATION_SEND_CAP_SMS->name;
        $previous = getenv($key);
        putenv($key . '=1');
        try {
            $this->submit(HilosSignalConstants::PROFILE_ADD_SMS_REQUEST, new ProfileAddSmsRequestActionDTO(self::PHONE));
            $this->settleProfileFlows();
            $cooldown = Hilos::$env[EnvConstants::HILOS_VERIFICATION_RESEND_COOLDOWN_SEC]->int();
            $this->verifications()->backdateIdentifier(self::PHONE, TimeHelper::nowMs() - ($cooldown + 1) * TimeConstants::MS_PER_SECOND);

            $this->assertRefused(
                AuthMessages::SEND_CAP,
                HilosSignalConstants::PROFILE_ADD_SMS_REQUEST,
                new ProfileAddSmsRequestActionDTO(self::PHONE),
            );
            $this->settleProfileFlows();

            self::assertSame(HilosCodeSendAttempt::STATE_FAILED, $this->codeSendLine()?->state);
        } finally {
            putenv($previous === false ? $key : $key . '=' . $previous);
        }
    }

    /**
     * A number that is not one is refused before any code is issued.
     *
     * @throws HilosException When the command fails for another reason
     */
    public function testAddSmsRequestRefusesAMalformedNumber(): void
    {
        $this->assertRefused(
            AuthMessages::INVALID_PHONE,
            HilosSignalConstants::PROFILE_ADD_SMS_REQUEST,
            new ProfileAddSmsRequestActionDTO('not a number'),
        );
    }

    /**
     * The right code attaches the number as a confirmed way in.
     *
     * @throws HilosException When the seed or the command fails
     */
    public function testAddSmsConfirmAttachesTheNumber(): void
    {
        $this->seedCode(VerificationType::SMS_ADD, self::PHONE, self::USER_ID, self::CODE);
        $this->seedFlow(
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            HilosProfileFlow::STEP_PHONE_SENT,
            VerificationType::SMS_ADD,
            self::PHONE,
            self::PHONE,
        );

        $this->submitStep(HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM, new ProfileAddSmsConfirmActionDTO(self::CODE));

        self::assertSame([[IdentityType::SMS, self::PHONE, true]], self::rowsOf(self::USER_ID));
        self::assertNull($this->flowStep(StepUpOperationKey::ADD_SIGN_IN_METHOD));
        self::assertSame([], $this->profileFlowFrames()[0]->flows);
    }

    /**
     * A wrong code attaches nothing.
     *
     * @throws HilosException When the seed fails
     */
    public function testAddSmsConfirmRefusesAWrongCode(): void
    {
        $this->seedCode(VerificationType::SMS_ADD, self::PHONE, self::USER_ID, self::CODE);
        $this->seedFlow(
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            HilosProfileFlow::STEP_PHONE_SENT,
            VerificationType::SMS_ADD,
            self::PHONE,
            self::PHONE,
        );

        $this->assertRefused(
            AuthMessages::INVALID_CODE,
            HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM,
            new ProfileAddSmsConfirmActionDTO(self::WRONG_CODE),
        );

        self::assertSame([], self::rowsOf(self::USER_ID));
        self::assertSame(HilosProfileFlow::STEP_PHONE_SENT, $this->flowStep(StepUpOperationKey::ADD_SIGN_IN_METHOD));
    }

    /**
     * A number another account holds is refused after the code proved it, and never moved.
     *
     * @throws HilosException When the seed fails
     */
    public function testAddSmsConfirmRefusesANumberAnotherAccountHolds(): void
    {
        self::seedIdentity(self::OTHER_USER_ID, IdentityType::SMS, self::PHONE);
        $this->seedCode(VerificationType::SMS_ADD, self::PHONE, self::USER_ID, self::CODE);
        $this->seedFlow(
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            HilosProfileFlow::STEP_PHONE_SENT,
            VerificationType::SMS_ADD,
            self::PHONE,
            self::PHONE,
        );

        $this->submitStep(HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM, new ProfileAddSmsConfirmActionDTO(self::CODE));
        $failures = array_values(array_filter($this->drainSignals(), static fn ($signal): bool =>
            $signal->data instanceof WebSocketSignalData && $signal->data->data instanceof PageActionErrorSignalData));
        self::assertCount(1, $failures);
        self::assertSame(self::ACCEPT_KEY, $failures[0]->data->targetAcceptKey);
        self::assertSame(HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM, $failures[0]->data->data->action);
        self::assertSame(AuthMessages::PHONE_IN_USE, $failures[0]->data->data->reason);

        self::assertSame([], self::rowsOf(self::USER_ID));
        self::assertSame([[IdentityType::SMS, self::PHONE, true]], self::rowsOf(self::OTHER_USER_ID));
    }

    /**
     * An unlink that names no way in is refused before the command runs.
     *
     * @throws HilosException When the command fails for another reason
     */
    public function testUnlinkWithoutAnIdIsRefused(): void
    {
        $this->assertRefused(
            AuthMessages::IDENTITY_ID_REQUIRED,
            HilosSignalConstants::PROFILE_UNLINK_IDENTITY,
            new ProfileUnlinkIdentityActionDTO(0),
        );
    }

    /**
     * An unlink takes the named way in off and leaves the other, and asks no confirmation: the
     * person holds a proof here, and taking a way off is no operation (HIL-1138).
     *
     * @throws HilosException When the seed or the command fails
     */
    public function testUnlinkTakesTheNamedWayInOff(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        self::seedIdentity(self::USER_ID, IdentityType::SMS, self::PHONE);
        $phoneId = (int)Hilos::$db->identities->findByIdentity(IdentityType::SMS, self::PHONE)?->id;

        $this->submitStep(HilosSignalConstants::PROFILE_UNLINK_IDENTITY, new ProfileUnlinkIdentityActionDTO($phoneId));

        self::assertSame([[IdentityType::MAGIC_LINK, self::EMAIL, true]], self::rowsOf(self::USER_ID));
    }

    /** A first password answers after the person agent writes it, or asks for a confirmed address. */
    public function testSetPasswordWireContract(): void
    {
        $this->useProfileWireRouter();
        $action = HilosSignalConstants::PROFILE_SET_PASSWORD;
        $dto = new ProfileSetPasswordActionDTO(self::NEW_PASSWORD);
        $refused = $this->profileWireReply($action, $dto);

        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD);
        $added = $this->profileWireReply($action, $dto);
        self::assertTrue(Hilos::$db->identities->findPasswordByUser(self::USER_ID)?->verifyPassword(self::NEW_PASSWORD));

        $this->proveProfileWireAction(WireContract::read('action/profile_set_password.json'), $action, $dto, [
            'added' => $added,
            'confirm-email-first' => $refused,
        ]);
    }

    /** A tracked unlink answers after removal, or refuses when the method is the only one. */
    public function testUnlinkIdentityWireContract(): void
    {
        $this->useProfileWireRouter();
        $action = HilosSignalConstants::PROFILE_UNLINK_IDENTITY;
        self::seedIdentity(self::USER_ID, IdentityType::SMS, self::PHONE);
        $phone = Hilos::$db->identities->findByIdentity(IdentityType::SMS, self::PHONE);
        self::assertNotNull($phone);
        $dto = new ProfileUnlinkIdentityActionDTO((int)$phone->id);
        $refused = $this->profileWireReply($action, $dto);

        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $removed = $this->profileWireReply($action, $dto);
        self::assertSame([[IdentityType::MAGIC_LINK, self::EMAIL, true]], self::rowsOf(self::USER_ID));

        $this->proveProfileWireAction(WireContract::read('action/profile_unlink_identity.json'), $action, new ProfileUnlinkIdentityActionDTO(7), [
            'removed' => $removed,
            'only-sign-in-method' => $refused,
        ]);
    }

    /** The email code order relays the actual send or cooldown reply, or refuses a taken address. */
    public function testAddPasswordRequestWireContract(): void
    {
        $this->useProfileWireRouter();
        $action = HilosSignalConstants::PROFILE_ADD_PASSWORD_REQUEST;
        $dto = new ProfileAddPasswordRequestActionDTO(strtoupper(self::EMAIL));
        self::seedIdentity(self::OTHER_USER_ID, IdentityType::MAGIC_LINK, self::OTHER_EMAIL);
        $refused = $this->profileWireReply($action, new ProfileAddPasswordRequestActionDTO(self::OTHER_EMAIL));
        $sent = $this->profileWireReply($action, $dto);
        $cooldown = $this->profileWireReply($action, $dto);
        self::assertSame(
            [[self::EMAIL, MailTemplateCatalogConstants::AUTH_EMAIL_ADD]],
            $this->mailer->sentTo(MailTemplateCatalogConstants::AUTH_EMAIL_ADD),
        );

        $this->proveProfileWireAction(WireContract::read('action/profile_add_password_request.json'), $action, $dto, [
            'code-sent' => $sent,
            'cooldown' => $cooldown,
            'email-in-use' => $refused,
        ]);
    }

    /** Confirming the email code answers after the flow closes, or rejects a mistyped code. */
    public function testAddPasswordConfirmWireContract(): void
    {
        $this->useProfileWireRouter();
        $action = HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM;
        $dto = new ProfileAddPasswordConfirmActionDTO(self::CODE, self::NEW_PASSWORD);
        $this->seedCode(VerificationType::EMAIL_ADD, self::EMAIL, self::USER_ID, self::CODE);
        $this->seedFlow(
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            HilosProfileFlow::STEP_EMAIL_SENT,
            VerificationType::EMAIL_ADD,
            self::EMAIL,
            self::EMAIL,
        );
        $refused = $this->profileWireReply($action, new ProfileAddPasswordConfirmActionDTO(self::WRONG_CODE, self::NEW_PASSWORD));
        $added = $this->profileWireReply($action, $dto);
        self::assertTrue(Hilos::$db->identities->findPasswordByUser(self::USER_ID)?->verifyPassword(self::NEW_PASSWORD));

        $this->proveProfileWireAction(WireContract::read('action/profile_add_password_confirm.json'), $action, $dto, [
            'added' => $added,
            'invalid-code' => $refused,
        ]);
    }

    /** The SMS code order relays the actual send or cooldown reply, or refuses a malformed number. */
    public function testAddSmsRequestWireContract(): void
    {
        $this->useProfileWireRouter();
        $action = HilosSignalConstants::PROFILE_ADD_SMS_REQUEST;
        $dto = new ProfileAddSmsRequestActionDTO('+1 555 123 1137');
        $refused = $this->profileWireReply($action, new ProfileAddSmsRequestActionDTO('not a number'));
        $sent = $this->profileWireReply($action, $dto);
        $cooldown = $this->profileWireReply($action, $dto);
        self::assertSame(
            self::USER_ID,
            $this->verifications()->findActive(VerificationType::SMS_ADD, self::PHONE, self::MAX_ATTEMPTS)?->userId,
        );

        $this->proveProfileWireAction(WireContract::read('action/profile_add_sms_request.json'), $action, $dto, [
            'code-sent' => $sent,
            'cooldown' => $cooldown,
            'invalid-phone' => $refused,
        ]);
    }

    /** Confirming the SMS code answers after the flow closes, or rejects a mistyped code. */
    public function testAddSmsConfirmWireContract(): void
    {
        $this->useProfileWireRouter();
        $action = HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM;
        $dto = new ProfileAddSmsConfirmActionDTO(self::CODE);
        $this->seedCode(VerificationType::SMS_ADD, self::PHONE, self::USER_ID, self::CODE);
        $this->seedFlow(
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            HilosProfileFlow::STEP_PHONE_SENT,
            VerificationType::SMS_ADD,
            self::PHONE,
            self::PHONE,
        );
        $refused = $this->profileWireReply($action, new ProfileAddSmsConfirmActionDTO(self::WRONG_CODE));
        $added = $this->profileWireReply($action, $dto);
        self::assertSame([[IdentityType::SMS, self::PHONE, true]], self::rowsOf(self::USER_ID));

        $this->proveProfileWireAction(WireContract::read('action/profile_add_sms_confirm.json'), $action, $dto, [
            'added' => $added,
            'invalid-code' => $refused,
        ]);
    }

    /**
     * Every add refuses without a live confirmation, first thing, and writes nothing (HIL-1138): no
     * identity, no code issued, a seeded code not spent, no letter, no signal.
     *
     * @throws HilosException When the seed fails
     */
    public function testEveryAddWithoutAConfirmationIsRefusedAndWritesNothing(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $this->seedCode(VerificationType::SMS_ADD, self::PHONE, self::USER_ID, self::CODE);
        $this->seedCode(VerificationType::EMAIL_ADD, self::EMAIL, self::USER_ID, self::CODE);

        $this->assertRefused(
            StepUpMessages::EXPIRED,
            HilosSignalConstants::PROFILE_SET_PASSWORD,
            new ProfileSetPasswordActionDTO(self::NEW_PASSWORD),
        );
        $this->assertRefused(
            StepUpMessages::EXPIRED,
            HilosSignalConstants::PROFILE_ADD_SMS_REQUEST,
            new ProfileAddSmsRequestActionDTO('+1 555 123 1139'),
        );
        $this->assertRefused(
            StepUpMessages::EXPIRED,
            HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM,
            new ProfileAddSmsConfirmActionDTO(self::CODE),
        );
        $this->assertRefused(
            StepUpMessages::EXPIRED,
            HilosSignalConstants::PROFILE_ADD_PASSWORD_REQUEST,
            new ProfileAddPasswordRequestActionDTO(self::OTHER_EMAIL),
        );
        $this->assertRefused(
            StepUpMessages::EXPIRED,
            HilosSignalConstants::PROFILE_ADD_PASSWORD_CONFIRM,
            new ProfileAddPasswordConfirmActionDTO(self::CODE, self::NEW_PASSWORD),
        );

        self::assertSame([[IdentityType::MAGIC_LINK, self::EMAIL, true]], self::rowsOf(self::USER_ID));
        self::assertNull($this->verifications()->findActive(VerificationType::SMS_ADD, '+15551231139', self::MAX_ATTEMPTS));
        self::assertNull($this->verifications()->findActive(VerificationType::EMAIL_ADD, self::OTHER_EMAIL, self::MAX_ATTEMPTS));
        self::assertNotNull($this->verifications()->findActive(VerificationType::SMS_ADD, self::PHONE, self::MAX_ATTEMPTS));
        self::assertNotNull($this->verifications()->findActive(VerificationType::EMAIL_ADD, self::EMAIL, self::MAX_ATTEMPTS));
        self::assertSame([], $this->mailer->sent);
        self::assertSame([], $this->passwordUpdates());
    }

    /**
     * One confirmation opens every add in this browser for its lifetime, and none in another
     * browser of the same person (HIL-1138).
     *
     * @throws HilosException When the seed or a command fails
     */
    public function testOneConfirmationOpensSeveralAddsInThisBrowserOnly(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD);

        $this->submitStep(HilosSignalConstants::PROFILE_ADD_SMS_REQUEST, new ProfileAddSmsRequestActionDTO(self::PHONE));
        $this->seedCode(VerificationType::SMS_ADD, self::PHONE, self::USER_ID, self::CODE);
        $this->submitStep(HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM, new ProfileAddSmsConfirmActionDTO(self::CODE));
        $this->submitStep(HilosSignalConstants::PROFILE_SET_PASSWORD, new ProfileSetPasswordActionDTO(self::NEW_PASSWORD));

        self::assertSame(
            [
                [IdentityType::MAGIC_LINK, self::EMAIL, true],
                [IdentityType::SMS, self::PHONE, true],
                [IdentityType::PASSWORD, self::EMAIL, true],
            ],
            self::rowsOf(self::USER_ID),
        );
        $this->assertRefused(
            StepUpMessages::EXPIRED,
            HilosSignalConstants::PROFILE_ADD_SMS_REQUEST,
            new ProfileAddSmsRequestActionDTO('+1 555 123 1139'),
            self::OTHER_ACCEPT_KEY,
        );
    }

    /**
     * An account with nothing to confirm with adds without a step: refusing it would leave the
     * account unable to ever gain a proof (HIL-1138, decision (a)).
     *
     * @throws HilosException When a command fails
     */
    public function testAnAccountWithNothingToConfirmWithAddsWithoutAStep(): void
    {
        $this->submitStep(HilosSignalConstants::PROFILE_ADD_SMS_REQUEST, new ProfileAddSmsRequestActionDTO(self::PHONE));
        self::assertNotNull($this->verifications()->findActive(VerificationType::SMS_ADD, self::PHONE, self::MAX_ATTEMPTS));

        $this->seedCode(VerificationType::SMS_ADD, self::PHONE, self::USER_ID, self::CODE);
        $this->submitStep(HilosSignalConstants::PROFILE_ADD_SMS_CONFIRM, new ProfileAddSmsConfirmActionDTO(self::CODE));

        self::assertSame([[IdentityType::SMS, self::PHONE, true]], self::rowsOf(self::USER_ID));
    }

    /**
     * An administrator who switched the operation off takes the step away, not the add (HIL-1138).
     *
     * @throws HilosException When the seed or the command fails
     */
    public function testASwitchedOffAddOperationAsksNoConfirmation(): void
    {
        Hilos::$setting = new SettingsAccessor(ProfileSignInMethodsDisabledSettingsCatalog::class);
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);

        $this->submit(HilosSignalConstants::PROFILE_ADD_SMS_REQUEST, new ProfileAddSmsRequestActionDTO(self::PHONE));

        self::assertSame(
            self::USER_ID,
            $this->verifications()->findActive(VerificationType::SMS_ADD, self::PHONE, self::MAX_ATTEMPTS)?->userId,
        );
    }

    /**
     * @return list<ProfileFlowsSignalData> Session lists sent after the sign-in flow steps
     * @throws HilosException When a queued flow step cannot be settled
     */
    private function profileFlowFrames(): array
    {
        $frames = [];
        foreach ($this->drainSignals() as $signal) {
            if ($signal->signalName->getName() !== HilosSignalConstants::HILOS_PROFILE_FLOWS) {
                continue;
            }
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertSame(ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN), $signal->data->targetSessionTokenHash);
            self::assertInstanceOf(ProfileFlowsSignalData::class, $signal->data->data);
            $frames[] = $signal->data->data;
        }

        return $frames;
    }

    /**
     * @throws HilosException When the identity cannot be written
     */
    private function seedPassword(): void
    {
        Hilos::$db->identities->createPasswordIdentity(self::USER_ID, self::EMAIL, self::PASSWORD)->markVerified();
    }
}

/**
 * The profile catalog with adding a way in switched off by default.
 */
final class ProfileSignInMethodsDisabledSettingsCatalog implements CatalogProviderInterface
{
    /**
     * @return array<string, array<string, mixed>> Fixture settings catalog
     */
    public static function getCatalog(): array
    {
        $catalog = ProfileIntegrationSettingsCatalog::getCatalog();
        $catalog[StepUpSettings::DISABLED_KEY][SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE]
            = StepUpOperationKey::ADD_SIGN_IN_METHOD;

        return $catalog;
    }
}
