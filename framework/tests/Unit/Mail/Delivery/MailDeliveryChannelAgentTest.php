<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mail\Delivery;

use Hilos\Auth\Code\DTO\CodeSendStepSignalData;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\NotificationDelivery as EntityNotificationDelivery;
use Hilos\Database\Object\Collection\NotificationDeliveries as ObjectNotificationDeliveries;
use Hilos\Database\Object\Item\Notification as ObjectNotification;
use Hilos\Database\Object\Item\Setting as ObjectSetting;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\View\Collection\Settings;
use Hilos\Database\View\Collection\NotificationDeliveries;
use Hilos\Database\View\Item\Setting;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Hilos;
use Hilos\Mail\Delivery\MailDeliveryChannelAgent;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Notification\Delivery\DeliveryChannelRegistry;
use Hilos\Notification\Delivery\NotificationDeliveryIdentity;
use Hilos\Mail\DTO\MailSendSignalData;
use Hilos\Mail\EmailContent;
use Hilos\Mail\EmailMessage;
use Hilos\Mail\Exception\MailBusyException;
use Hilos\Mail\Exception\MailResultUnavailableException;
use Hilos\Mail\FailedMailTransport;
use Hilos\Mail\Frame\MailLetterFrame;
use Hilos\Mail\Frame\MailLetterFrameSettings;
use Hilos\Mail\MailSendOutcome;
use Hilos\Mail\MailTransportInterface;
use Hilos\Mail\Template\MagicLinkMailTemplate;
use Hilos\Mail\Template\MailTemplateCatalogConstants;
use Hilos\Mail\Template\MailTemplateRegistry;
use Hilos\Notification\Delivery\DeliveryAttempt;
use Hilos\Notification\Delivery\DTO\NotificationDeliverSignalData;
use Hilos\Runtime\State\Item\HilosCodeSendAttempt;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests the raw-send pool of the mail agent — input B (HIL-197).
 *
 * A {@see MailSendSignalData} is sent with no delivery row: the agent renders it (inline
 * fields or a template), drives a pooled non-blocking transport, and drops it on success.
 * A permanent failure fails fast; a transient one retries with backoff up to the attempt
 * ceiling; an unknown template key is dropped. The pool honours its own concurrency
 * ceiling, and onStop abandons everything in flight. The notification-delivery intake
 * (input B's sibling) is left to the base pipeline, except for what a freeze does to it
 * (HIL-1060): with no database mounted any touch of the delivery journal throws, which is
 * how these cases see that the silenced pipeline writes nothing.
 */
final class MailDeliveryChannelAgentTest extends TestCase
{
    /** Name of the one send whose steps these cases watch; the line itself is HIL-826's. */
    private const string PROGRESS_TICKET = 'a1b2c3d4e5f60718';

    /** Sentence carried by the last step drained off the queue, or null when it carried none. */
    private ?string $lastDetail = null;

    private ?string $durablePreviousApp = null;
    private ?HilosDbContext $durablePreviousDb = null;
    private ?BrowserContext $durablePreviousBrowser = null;

    public function testHtmlIntakesUseTheRenderedLanguageAndPreserveOtherParts(): void
    {
        $transports = [
            new ScriptedMailTransport(1, MailSendOutcome::delivered()),
            new ScriptedMailTransport(1, MailSendOutcome::delivered()),
            new ScriptedMailTransport(1, MailSendOutcome::delivered()),
        ];
        $agent = new TestableMailAgent($transports);
        $agent->content = new EmailContent('Rendered subject', 'Fallback', '<b>[[:lang]]</b>', 'he-IL');
        $notification = ObjectNotification::create();
        $notification->title = 'Title';
        $notification->body = 'Body';
        $attempt = $agent->notificationAttempt($notification);
        $this->rawSend($agent, new MailSendSignalData(
            to: 'user@example.com', shardKey: 1, templateKey: 'project.html', locale: 'ar',
        ));
        $this->rawSend($agent, new MailSendSignalData(
            to: 'user@example.com', shardKey: 1, subject: 'Inline', text: 'Inline fallback', html: '', locale: 'AR_sa',
        ));
        $agent->onTick();

        foreach ([$transports[0], $transports[1]] as $transport) {
            self::assertSame('Rendered subject', $transport->started?->subject);
            self::assertSame('Fallback', $transport->started?->text);
            self::assertSame(
                MailLetterFrame::render(MailLetterFrame::DEFAULT_HTML, '<b>[[:lang]]</b>', 'he-IL'),
                $transport->started?->html,
            );
        }
        self::assertSame('Inline', $transports[2]->started?->subject);
        self::assertSame('Inline fallback', $transports[2]->started?->text);
        self::assertSame(MailLetterFrame::render(MailLetterFrame::DEFAULT_HTML, '', 'AR_sa'), $transports[2]->started?->html);
        $attempt->close();
        $agent->onStop();
    }

    public function testInlineWithoutLocaleUsesEnglishAndRawRetryKeepsTheBuiltMessage(): void
    {
        $first = new ScriptedMailTransport(1, MailSendOutcome::failed('temporary', false));
        $second = new ScriptedMailTransport(1, MailSendOutcome::delivered());
        $agent = new TestableMailAgent([$first, $second]);
        $this->rawSend($agent, new MailSendSignalData(
            to: 'user@example.com', shardKey: 1, subject: 'Hi', text: 'Fallback', html: '<p>Hello</p>',
        ));
        for ($tick = 0; $tick < 4; $tick++) {
            $agent->onTick();
        }
        self::assertSame(MailLetterFrame::render(MailLetterFrame::DEFAULT_HTML, '<p>Hello</p>', 'en'), $first->started?->html);
        self::assertSame($first->started, $second->started);
    }

    public function testTemplateWithoutLanguageUsesEnglishAndStillFramesEmptyHtml(): void
    {
        $transport = new ScriptedMailTransport(1, MailSendOutcome::delivered());
        $agent = new TestableMailAgent([$transport]);
        $agent->content = new EmailContent('Subject', 'Fallback', '');
        $this->rawSend($agent, new MailSendSignalData(
            to: 'user@example.com', shardKey: 1, templateKey: 'project.html', locale: 'ar',
        ));
        $agent->onTick();
        self::assertSame(MailLetterFrame::render(MailLetterFrame::DEFAULT_HTML, '', 'en'), $transport->started?->html);
        $agent->onStop();
    }

    public function testAgentKeepsItsNotificationInterestBesideSettings(): void
    {
        self::assertContains(HilosDbContext::settings, MailDeliveryChannelAgent::READS_DB);
        self::assertContains(HilosDbContext::notifications, MailDeliveryChannelAgent::READS_DB);
    }

    public function testTextOnlyIntakesNeverConsultSettings(): void
    {
        $previousSetting = Hilos::$setting;
        $previousDb = Hilos::$db;
        $db = $this->createMock(HilosDbContext::class);
        $db->expects(self::never())->method('__get');
        Hilos::$db = $db;
        $setting = $this->createMock(SettingsAccessor::class);
        $setting->expects(self::never())->method('offsetExists');
        $setting->expects(self::never())->method('offsetGet');
        Hilos::$setting = $setting;
        $transports = array_map(static fn (): ScriptedMailTransport => new ScriptedMailTransport(1, MailSendOutcome::delivered()), range(1, 3));
        $agent = new TestableMailAgent($transports);
        $agent->content = new EmailContent('Subject', 'Text');
        try {
            $notification = ObjectNotification::create();
            $notification->title = 'Title';
            $attempt = $agent->notificationAttempt($notification);
            $this->rawSend($agent, new MailSendSignalData(to: 'user@example.com', shardKey: 1, templateKey: 'project.text'));
            $this->rawSend($agent, new MailSendSignalData(to: 'user@example.com', shardKey: 1, subject: 'Subject', text: 'Text'));
            $agent->onTick();
            foreach ($transports as $transport) {
                self::assertNotNull($transport->started);
                self::assertNull($transport->started->html);
            }
            $attempt->close();
        } finally {
            $agent->onStop();
            Hilos::$setting = $previousSetting;
            Hilos::$db = $previousDb;
        }
    }

    public function testInvalidLegacyFrameFailsBothIntakesSafelyWithoutOpeningATransport(): void
    {
        $previous = [Hilos::$setting, Hilos::$db, Hilos::$sr];
        $object = ObjectSetting::create();
        $object->key = MailLetterFrameSettings::SETTING_KEY;
        $object->type = 'string';
        $object->value = '<private>246802</private>';
        $settings = $this->createMock(Settings::class);
        $settings->method('offsetExists')->willReturn(true);
        $settings->method('offsetGet')->willReturn(new Setting($object));
        $db = $this->createMock(HilosDbContext::class);
        $db->method('__get')->willReturn($settings);
        Hilos::$db = $db;
        Hilos::$setting = new class extends SettingsAccessor {
            protected function getCatalog(): array
            {
                return [MailLetterFrameSettings::SETTING_KEY => MailLetterFrameSettings::catalogEntry(null)];
            }
        };
        $agent = new TestableMailAgent([]);
        $agent->content = new EmailContent('Subject', 'Secret fallback', '<p>auth-secret</p>');
        try {
            $this->watchSignals();
            foreach ([null, 'project.html'] as $templateKey) {
                $this->rawSend($agent, new MailSendSignalData(
                    to: 'user@example.com', shardKey: 1, subject: 'Subject', text: 'Secret fallback',
                    html: '<p>auth-secret</p>', templateKey: $templateKey, params: ['code' => '246802'],
                    progressTicket: self::PROGRESS_TICKET,
                ));
            }
            self::assertSame([HilosCodeSendAttempt::STATE_FAILED, HilosCodeSendAttempt::STATE_FAILED], $this->reportedSteps());
            self::assertSame('Letter frame is invalid.', $this->lastReportedDetail());
            $notification = ObjectNotification::create();
            $notification->title = 'Title';
            $attempt = $agent->notificationAttempt($notification);
            $attempt->tick(0.0);
            self::assertTrue($attempt->isPermanentFailure());
            self::assertSame('Letter frame is invalid.', $attempt->errorDetail());
            $attempt->close();
            for ($tick = 0; $tick < 3; $tick++) {
                $agent->onTick();
            }
            self::assertSame(0, $agent->createdCount);
            $log = implode("\n", $agent->warnings);
            self::assertStringContainsString('Letter frame is invalid.', $log);
            foreach (['246802', 'auth-secret', '<private>', 'Secret fallback'] as $secret) {
                self::assertStringNotContainsString($secret, $log);
            }
        } finally {
            [Hilos::$setting, Hilos::$db, Hilos::$sr] = $previous;
        }
    }

    public function testUnavailableFrameSourceFailsSendingInsteadOfUsingADefault(): void
    {
        $previous = [Hilos::$setting, Hilos::$db, Hilos::$sr];
        $settings = $this->createMock(Settings::class);
        $settings->method('offsetExists')->willThrowException(new DatabaseException('private query details'));
        $db = $this->createMock(HilosDbContext::class);
        $db->method('__get')->willReturn($settings);
        Hilos::$db = $db;
        Hilos::$setting = new class extends SettingsAccessor {
            protected function getCatalog(): array
            {
                return [MailLetterFrameSettings::SETTING_KEY => MailLetterFrameSettings::catalogEntry(null)];
            }
        };
        $agent = new TestableMailAgent([]);
        $agent->content = new EmailContent('Subject', 'Fallback', '<p>Body</p>');
        try {
            $this->watchSignals();
            $this->rawSend($agent, new MailSendSignalData(
                to: 'user@example.com', shardKey: 1, subject: 'Subject', text: 'Fallback', html: '<p>Body</p>',
                progressTicket: self::PROGRESS_TICKET,
            ));
            self::assertSame([HilosCodeSendAttempt::STATE_FAILED], $this->reportedSteps());
            self::assertSame('Letter frame could not be read.', $this->lastReportedDetail());
            $notification = ObjectNotification::create();
            $notification->title = 'Title';
            $attempt = $agent->notificationAttempt($notification);
            $attempt->tick(0.0);
            self::assertSame('Letter frame could not be read.', $attempt->errorDetail());
            $attempt->close();
            $agent->onTick();
            self::assertSame(0, $agent->createdCount);
            self::assertSame(['Letter frame could not be read.'], $agent->warnings);
        } finally {
            [Hilos::$setting, Hilos::$db, Hilos::$sr] = $previous;
        }
    }

    protected function tearDown(): void
    {
        Hilos::$rt = null;
        if ($this->durablePreviousApp !== null) {
            $this->durablePreviousApp::initBrowser($this->durablePreviousBrowser);
            if ($this->durablePreviousBrowser === null) {
                Hilos::resetBrowser();
            }
            Hilos::$db = $this->durablePreviousDb;
        }
        parent::tearDown();
    }

    public function testRawSendDeliversInlineMessageThenDropsIt(): void
    {
        $transport = new ScriptedMailTransport(2, MailSendOutcome::delivered());
        $agent = new TestableMailAgent([$transport]);

        $this->rawSend($agent, new MailSendSignalData(to: 'user@example.com', shardKey: 1, subject: 'Hi', text: 'Body'));

        $agent->onTick();
        self::assertSame(1, $agent->createdCount);
        self::assertInstanceOf(EmailMessage::class, $transport->started);
        self::assertSame('user@example.com', $transport->started->to);
        self::assertSame('Hi', $transport->started->subject);
        self::assertSame('Body', $transport->started->text);
        self::assertNull($transport->started->html);

        $agent->onTick();
        $agent->onTick();
        self::assertTrue($transport->closed);

        // The op is dropped: no further transport is opened.
        $agent->onTick();
        self::assertSame(1, $agent->createdCount);
    }

    public function testFirstTickWithoutDatabaseStillDrivesTheRawPool(): void
    {
        $previousDb = Hilos::$db;
        Hilos::$db = null;
        try {
            $transport = new ScriptedMailTransport(1, MailSendOutcome::delivered());
            $agent = new TestableMailAgent([$transport]);
            $this->rawSend($agent, new MailSendSignalData(
                to: 'user@example.com',
                shardKey: 1,
                subject: 'Hi',
                text: 'Body',
            ));

            $agent->onTick();
            self::assertSame(1, $agent->createdCount);
            self::assertInstanceOf(EmailMessage::class, $transport->started);
        } finally {
            Hilos::$db = $previousDb;
        }
    }

    public function testMountedJournalWithoutItsTableStillDrivesTheRawPool(): void
    {
        $previousDb = Hilos::$db;
        $db = new MailWithoutJournalDbContext();
        $db->configure();
        Hilos::$db = $db;
        try {
            self::assertInstanceOf(
                ObjectNotificationDeliveries::class,
                $db->getObjectCollection(HilosDbContext::notificationDeliveries),
            );
            self::assertNull(Schema::getTable(EntityNotificationDelivery::_table));

            $transport = new ScriptedMailTransport(1, MailSendOutcome::delivered());
            $agent = new TestableMailAgent([$transport]);
            $this->rawSend($agent, new MailSendSignalData(
                to: 'user@example.com',
                shardKey: 1,
                subject: 'Hi',
                text: 'Body',
            ));

            $agent->onTick();
            self::assertSame(1, $agent->createdCount);
            self::assertInstanceOf(EmailMessage::class, $transport->started);
        } finally {
            Hilos::$db = $previousDb;
        }
    }

    public function testRawSendRendersFromTemplate(): void
    {
        $transport = new ScriptedMailTransport(1, MailSendOutcome::delivered());
        $agent = new TestableMailAgent([$transport]);

        $this->rawSend($agent, new MailSendSignalData(
            to: 'user@example.com',
            shardKey: 1,
            templateKey: MailTemplateCatalogConstants::AUTH_MAGIC_LINK,
            params: [
                MagicLinkMailTemplate::PARAM_LINK => 'https://app.example/x',
                MagicLinkMailTemplate::PARAM_CODE => '246802',
            ],
        ));

        $agent->onTick();

        self::assertInstanceOf(EmailMessage::class, $transport->started);
        self::assertSame('Your sign-in link', $transport->started->subject);
        self::assertStringContainsString('https://app.example/x', $transport->started->text);
    }

    public function testUnknownTemplateKeyIsDropped(): void
    {
        $agent = new TestableMailAgent([]);

        $this->rawSend($agent, new MailSendSignalData(
            to: 'user@example.com',
            shardKey: 1,
            templateKey: 'no.such.template',
            params: ['secret' => 'code-1234'],
        ));

        $agent->onTick();

        self::assertSame(0, $agent->createdCount);
    }

    public function testPermanentFailureIsNotRetried(): void
    {
        // Only one transport is scripted: a retry would ask for a second and blow up.
        $transport = new ScriptedMailTransport(1, MailSendOutcome::failed('recipient mailbox rejected the message', true));
        $agent = new TestableMailAgent([$transport]);

        $this->rawSend($agent, new MailSendSignalData(to: 'user@example.com', shardKey: 1, subject: 'Hi', text: 'Body'));

        $agent->onTick();
        $agent->onTick();
        $agent->onTick();

        self::assertSame(1, $agent->createdCount);
        self::assertTrue($transport->closed);
    }

    public function testTransientFailureRetriesUpToTheCeilingThenDrops(): void
    {
        $transports = [
            new ScriptedMailTransport(1, MailSendOutcome::failed('temporary graylist', false)),
            new ScriptedMailTransport(1, MailSendOutcome::failed('temporary graylist', false)),
            new ScriptedMailTransport(1, MailSendOutcome::failed('temporary graylist', false)),
        ];
        $agent = new TestableMailAgent($transports);

        $this->rawSend($agent, new MailSendSignalData(to: 'user@example.com', shardKey: 1, subject: 'Hi', text: 'Body'));

        // Zero backoff means the retry starts on the same tick the prior attempt fails.
        for ($i = 0; $i < 6; $i++) {
            $agent->onTick();
        }

        self::assertSame(3, $agent->createdCount);
        foreach ($transports as $transport) {
            self::assertTrue($transport->closed);
        }
    }

    public function testConcurrencyCeilingCapsInFlightRawSends(): void
    {
        $transports = [
            new ScriptedMailTransport(2, MailSendOutcome::delivered()),
            new ScriptedMailTransport(2, MailSendOutcome::delivered()),
            new ScriptedMailTransport(1, MailSendOutcome::delivered()),
        ];
        $agent = new TestableMailAgent($transports, maxConcurrent: 2);

        foreach ($transports as $i => $_) {
            $this->rawSend($agent, new MailSendSignalData(to: "user{$i}@example.com", shardKey: 1, subject: 'Hi', text: 'Body'));
        }

        $agent->onTick();
        self::assertSame(2, $agent->createdCount, 'the ceiling caps the first tick to two transports');

        // Drain the first two so the third gets its slot.
        $agent->onTick();
        $agent->onTick();
        self::assertSame(3, $agent->createdCount);
    }

    public function testOnStopClosesInFlightRawSends(): void
    {
        $transport = new ScriptedMailTransport(10, MailSendOutcome::delivered());
        $agent = new TestableMailAgent([$transport]);

        $this->rawSend($agent, new MailSendSignalData(to: 'user@example.com', shardKey: 1, subject: 'Hi', text: 'Body'));
        $agent->onTick();
        self::assertTrue($transport->isBusy());

        $agent->onStop();

        self::assertTrue($transport->closed);
        // The pool is cleared: a later tick opens nothing.
        $agent->onTick();
        self::assertSame(1, $agent->createdCount);
    }

    public function testDeliverSignalIsHandledByTheBasePipelineNotTheRawPool(): void
    {
        $agent = new TestableMailAgent([]);

        // A deliver signal for a foreign channel is dropped by the base intake (no DB touched);
        // the point is that it is not misrouted into the raw-send pool.
        $agent->onSignalAgent(
            new AgentSignalData(new NotificationDeliverSignalData(deliveryId: 91, notificationId: 7, channel: 'sms', shardKey: 1)),
            'src',
            HilosSignalConstants::HILOS_MAIL_DELIVER,
        );
        $agent->onTick();

        self::assertSame(0, $agent->createdCount);
    }

    public function testAQueuedDeliveryReachesTheJournalWithNoFreezeRow(): void
    {
        // The control for the cases below: a queued email delivery does reach for the journal.
        $agent = new TestableMailAgent([]);
        $this->deliver($agent, 7);

        $this->expectException(LogicException::class);
        $agent->onTick();
    }

    public function testAFreezeThatSilencesDropsTheQueuedDeliveries(): void
    {
        foreach ([StateProtectedModeRuntime::PHASE_ACTIVATING, StateProtectedModeRuntime::PHASE_ACTIVE] as $phase) {
            Hilos::$rt = null;
            $agent = new TestableMailAgent([]);
            $this->deliver($agent, 7);

            $this->freeze($phase);
            $agent->onTick();

            // The op was dropped, not kept: nothing reaches for the journal after the lift.
            $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE);
            $agent->onTick();
            self::assertSame(0, $agent->createdCount, $phase);
        }
    }

    public function testADeliverySignalledUnderTheFreezeIsRefused(): void
    {
        $agent = new TestableMailAgent([]);
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE);
        $this->deliver($agent, 7);

        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent->onTick();

        self::assertSame(0, $agent->createdCount);
    }

    public function testVerifyingAndDeactivatingDoNotSilence(): void
    {
        foreach ([StateProtectedModeRuntime::PHASE_VERIFYING, StateProtectedModeRuntime::PHASE_DEACTIVATING] as $phase) {
            $agent = new TestableMailAgent([]);
            $this->freeze($phase);
            $this->deliver($agent, 7);

            try {
                $agent->onTick();
                self::fail("a queued delivery under {$phase} must reach for the journal");
            } catch (LogicException $e) {
                self::assertSame('Notification deliveries object collection is not configured', $e->getMessage());
            }
        }
    }

    public function testTheRawHalfKeepsSendingUnderTheFreeze(): void
    {
        $transport = new ScriptedMailTransport(2, MailSendOutcome::delivered());
        $agent = new TestableMailAgent([$transport]);
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE);

        $this->rawSend($agent, new MailSendSignalData(to: 'user@example.com', shardKey: 1, subject: 'Hi', text: 'Body'));

        $agent->onTick();
        self::assertSame(1, $agent->createdCount);
        self::assertInstanceOf(EmailMessage::class, $transport->started);
        self::assertSame('user@example.com', $transport->started->to);

        $agent->onTick();
        $agent->onTick();
        self::assertTrue($transport->closed);
    }

    public function testInvalidMailConfigDropsRawSendInsteadOfCrashingTheTick(): void
    {
        $previousEnv = Hilos::$env;
        putenv('MAIL_SMTP_SECURITY=quantum');
        Hilos::$env = new EnvAccessor(EnvCatalogStub::class);

        try {
            $agent = new ConfigProbingMailAgent('1');
            // A bad MAIL_* value resolves to a permanently failing transport, not an exception.
            self::assertInstanceOf(FailedMailTransport::class, $agent->buildTransport());

            $agent->onSignalAgent(
                new AgentSignalData(new MailSendSignalData(to: 'user@example.com', shardKey: 1, subject: 'Hi', text: 'Body')),
                'src',
                HilosSignalConstants::HILOS_MAIL_SEND,
            );

            // Start the send, settle its permanent failure, and drop it — the misconfig never
            // escapes onTick to crash the worker, and the permanent failure is not retried.
            for ($i = 0; $i < 3; $i++) {
                $agent->onTick();
            }

            self::assertSame(2, $agent->transportsBuilt, 'the probe plus one attempt, no retry after a permanent failure');
        } finally {
            Hilos::$env = $previousEnv;
            putenv('MAIL_SMTP_SECURITY');
        }
    }

    /**
     * Enqueues a raw send through the agent's input-B intake.
     *
     * @param TestableMailAgent $agent Agent under test
     * @param MailSendSignalData $signal Raw-send payload
     */
    public function testAWatchedLetterReportsQueuedNothingSendingAndSent(): void
    {
        $transport = new ScriptedMailTransport(1, MailSendOutcome::delivered());
        $agent = new TestableMailAgent([$transport]);
        $this->watchSignals();

        $this->rawSend($agent, $this->watchedLetter());
        // Nothing is reported on intake: "queued" is the caller's own report, sent the moment
        // the code was ordered, so the line is already up before the letter reaches this pool.
        self::assertSame([], $this->reportedSteps());

        $agent->onTick();
        $agent->onTick();
        $agent->onTick();

        self::assertSame(
            [HilosCodeSendAttempt::STATE_SENDING, HilosCodeSendAttempt::STATE_SENT],
            $this->reportedSteps(),
        );
    }

    public function testALetterOnlyWrittenDownReportsNotSentAndIsDroppedAllTheSame(): void
    {
        $transport = new ScriptedMailTransport(1, MailSendOutcome::written());
        $agent = new TestableMailAgent([$transport]);
        $this->watchSignals();

        $this->rawSend($agent, $this->watchedLetter());
        $agent->onTick();
        $agent->onTick();
        $agent->onTick();

        self::assertSame(
            [HilosCodeSendAttempt::STATE_SENDING, HilosCodeSendAttempt::STATE_NOT_SENT],
            $this->reportedSteps(),
        );
        // The mark is a success, not a refusal (Flow F2): the send settles and leaves the pool
        // exactly as a delivered one does, so nothing is retried and no transport is opened again.
        self::assertTrue($transport->closed);
        $agent->onTick();
        self::assertSame(1, $agent->createdCount);
    }

    public function testARetryableRefusalPutsTheLineBackInTheQueue(): void
    {
        $transports = [
            new ScriptedMailTransport(1, MailSendOutcome::failed('temporary graylist', false)),
            new ScriptedMailTransport(1, MailSendOutcome::delivered()),
        ];
        $agent = new TestableMailAgent($transports);
        $this->watchSignals();

        $this->rawSend($agent, $this->watchedLetter());
        for ($tick = 0; $tick < 6; $tick++) {
            $agent->onTick();
        }

        // The whole of Flow F2: a refusal with retries left is not "could not send". Showing
        // that and then "sent" a second later is flicker, and failed has to keep meaning the
        // state a person can act on.
        self::assertSame(
            [
                HilosCodeSendAttempt::STATE_SENDING,
                HilosCodeSendAttempt::STATE_QUEUED,
                HilosCodeSendAttempt::STATE_SENDING,
                HilosCodeSendAttempt::STATE_SENT,
            ],
            $this->reportedSteps(),
        );
    }

    public function testAPermanentRefusalCarriesTheProvidersFirstLineAndNoMore(): void
    {
        $transport = new ScriptedMailTransport(
            1,
            MailSendOutcome::failed("mailbox unavailable (550)\n<<< 550 5.1.1 no such user\n>>> QUIT", true),
        );
        $agent = new TestableMailAgent([$transport]);
        $this->watchSignals();

        $this->rawSend($agent, $this->watchedLetter());
        $agent->onTick();
        $agent->onTick();
        $agent->onTick();

        self::assertSame(
            [HilosCodeSendAttempt::STATE_SENDING, HilosCodeSendAttempt::STATE_FAILED],
            $this->reportedSteps(),
        );
        // The sentence a person can act on travels; the dialogue behind it stays in the log.
        self::assertSame('mailbox unavailable (550)', $this->lastReportedDetail());
    }

    public function testALetterNobodyIsWatchingReportsNothing(): void
    {
        $transport = new ScriptedMailTransport(1, MailSendOutcome::delivered());
        $agent = new TestableMailAgent([$transport]);
        $this->watchSignals();

        $this->rawSend($agent, new MailSendSignalData(
            to: 'user@example.com',
            shardKey: 1,
            subject: 'Hi',
            text: 'Body',
        ));
        $agent->onTick();
        $agent->onTick();
        $agent->onTick();

        // Most letters are not codes: with no ticket there is no line, and a report with
        // nothing to name would be a frame the owner drops anyway.
        self::assertSame([], $this->reportedSteps());
    }

    private function rawSend(TestableMailAgent $agent, MailSendSignalData $signal): void
    {
        $agent->onSignalAgent(new AgentSignalData($signal), 'src', HilosSignalConstants::HILOS_MAIL_SEND);
    }

    /**
     * Hands the agent one durable email delivery, input A.
     *
     * @param TestableMailAgent $agent Agent under test
     * @param int $notificationId Notification the delivery is about
     */
    private function deliver(TestableMailAgent $agent, int $notificationId): void
    {
        if ($this->durablePreviousApp === null) {
            $this->durablePreviousApp = Hilos::appClass();
            $this->durablePreviousDb = Hilos::$db;
            $this->durablePreviousBrowser = Hilos::$browser;
        }
        MailDurableProbeHilos::initBrowser();
        Hilos::$db = new MailDurableProbeDbContext($notificationId);
        $agent->onSignalAgent(
            new AgentSignalData(new NotificationDeliverSignalData(
                deliveryId: 91, notificationId: $notificationId, channel: 'email', shardKey: 1,
            )),
            'src',
            HilosSignalConstants::HILOS_MAIL_DELIVER,
        );
    }

    /**
     * Mounts this node's freeze row in the phase the case needs.
     *
     * Built through the deserialization path an inbound RT sync uses, as the start gate's cases do.
     *
     * @param string $phase Freeze phase to mount
     */
    private function freeze(string $phase): void
    {
        Hilos::$rt = new MailFreezeTestRtContext();
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::fromRow([
            StateProtectedModeRuntime::phase => $phase,
            StateProtectedModeRuntime::passHashes => [],
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::enteredFromBrowser => false,
        ]));
    }

    /**
     * @return MailSendSignalData A letter carrying a code somebody is watching go
     */
    private function watchedLetter(): MailSendSignalData
    {
        return new MailSendSignalData(
            to: 'user@example.com',
            shardKey: 1,
            subject: 'Hi',
            text: 'Body',
            progressTicket: self::PROGRESS_TICKET,
        );
    }

    /**
     * Puts a fresh router under the agent so its reports can be read back off the queue.
     */
    private function watchSignals(): void
    {
        Hilos::$sr = new SignalRouter();
    }

    /**
     * Drains the queued frames and answers the states this send was reported to have reached.
     *
     * @return list<string> States reported for {@see self::PROGRESS_TICKET}, in order
     */
    private function reportedSteps(): array
    {
        $states = [];
        foreach ($this->drainReports() as $frame) {
            $states[] = $frame->state;
        }

        return $states;
    }

    /**
     * @return ?string Sentence carried by the last report drained, or null when it carried none
     */
    private function lastReportedDetail(): ?string
    {
        return $this->lastDetail;
    }

    /**
     * Takes every code-send step off the router queue, remembering the last sentence seen.
     *
     * The queue is drained rather than peeked because the assertions read it more than once
     * and a frame counted twice would look like a step that happened twice.
     *
     * @return list<CodeSendStepSignalData> Steps reported since the last drain
     */
    private function drainReports(): array
    {
        $frames = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $data = $signal->data;
            if (!$data instanceof AgentSignalData || !$data->data instanceof CodeSendStepSignalData) {
                continue;
            }
            if ($data->data->ticket !== self::PROGRESS_TICKET) {
                continue;
            }

            $frames[] = $data->data;
            $this->lastDetail = $data->data->detail;
        }

        return $frames;
    }
}

/**
 * Runtime context that registers no project state: the framework mount supplies the freeze row.
 */
final class MailFreezeTestRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

/** Mounts the framework journal collection without an activated delivery table. */
final class MailWithoutJournalDbContext extends HilosDbContext
{
}

/**
 * A mail agent using the real transport seam so a bad MAIL_* config is exercised end to end,
 * counting how many transports it builds and exposing the seam for a direct assertion.
 */
final class ConfigProbingMailAgent extends MailDeliveryChannelAgent
{
    public int $transportsBuilt = 0;

    /**
     * @return MailTransportInterface The transport the real seam builds from the MAIL_* config
     */
    public function buildTransport(): MailTransportInterface
    {
        return $this->createTransport();
    }

    protected function createTransport(): MailTransportInterface
    {
        $this->transportsBuilt++;

        return parent::createTransport();
    }
}

/**
 * A mail agent whose transport factory is scripted and whose retry backoff is disabled.
 */
final class TestableMailAgent extends MailDeliveryChannelAgent
{
    public int $createdCount = 0;
    public ?EmailContent $content = null;

    /** @var list<string> Sentences handed to the agent logger */
    public array $warnings = [];

    /** @var list<MailTransportInterface> Transports handed out one per createTransport() call. */
    private array $transports;

    /**
     * @param list<MailTransportInterface> $transports Transports to hand out in order
     * @param int $maxConcurrent Concurrency ceiling for the raw pool
     */
    public function __construct(array $transports, private readonly int $maxConcurrent = 4)
    {
        parent::__construct('1');
        $this->transports = $transports;
    }

    /**
     * @param ObjectNotification $notification Rendered through the real notification intake
     * @return DeliveryAttempt Started notification attempt
     */
    public function notificationAttempt(ObjectNotification $notification): DeliveryAttempt
    {
        return $this->createAttempt('user@example.com', $notification);
    }

    /** @return MailTemplateRegistry Registry that returns the case's rendered content */
    protected function templateRegistry(): MailTemplateRegistry
    {
        if ($this->content === null) {
            return parent::templateRegistry();
        }

        return new class ($this->content) extends MailTemplateRegistry {
            public function __construct(private readonly EmailContent $content)
            {
            }

            public function render(string $key, array $params, ?string $locale = null): EmailContent
            {
                return $this->content;
            }
        };
    }

    protected function createTransport(): MailTransportInterface
    {
        $this->createdCount++;
        $transport = array_shift($this->transports);
        if ($transport === null) {
            throw new RuntimeException('no scripted transport left');
        }

        return $transport;
    }

    protected function maxConcurrent(): int
    {
        return $this->maxConcurrent;
    }

    protected function rawBackoffMs(int $attempts): float
    {
        return 0.0;
    }

    /** @param string $message Domain sentence to capture at the logger boundary */
    protected function logAgentWarning(string $message): void
    {
        $this->warnings[] = $message;
    }
}

/**
 * A mail transport that settles after a fixed number of ticks with a scripted outcome.
 */
final class ScriptedMailTransport implements MailTransportInterface
{
    public ?EmailMessage $started = null;
    public bool $closed = false;

    private bool $busy = false;
    private bool $ready = false;
    private int $ticks = 0;

    /**
     * @param int $settleAfter Number of ticks before the send settles
     * @param MailSendOutcome $outcome Outcome reported once settled
     */
    public function __construct(
        private readonly int $settleAfter,
        private readonly MailSendOutcome $outcome,
    ) {
    }

    public function start(EmailMessage $message, float $nowMs): void
    {
        if ($this->busy) {
            throw new MailBusyException('transport already sending');
        }
        $this->started = $message;
        $this->busy = true;
        $this->ready = false;
        $this->ticks = 0;
    }

    public function tick(float $nowMs): void
    {
        if (!$this->busy) {
            return;
        }
        if (++$this->ticks >= $this->settleAfter) {
            $this->busy = false;
            $this->ready = true;
        }
    }

    public function isBusy(): bool
    {
        return $this->busy;
    }

    public function hasResult(): bool
    {
        return $this->ready;
    }

    public function consumeResult(): MailSendOutcome
    {
        if (!$this->ready) {
            throw new MailResultUnavailableException('no settled outcome');
        }
        $this->ready = false;

        return $this->outcome;
    }

    public function close(): void
    {
        $this->closed = true;
        $this->busy = false;
    }
}

/** Admission reads coordinates; any later journal access exposes a non-silenced tick. */
final class MailDurableProbeDeliveries extends NotificationDeliveries
{
    private bool $admitted = false;

    public function __construct(private readonly int $notificationId)
    {
    }

    public function readIdentity(int $deliveryId): ?NotificationDeliveryIdentity
    {
        if ($this->admitted) {
            throw new LogicException('Notification deliveries object collection is not configured');
        }
        $this->admitted = true;

        return new NotificationDeliveryIdentity($deliveryId, $this->notificationId, MailDeliveryChannel::NAME, 0);
    }
}

final class MailDurableProbeDbContext extends HilosDbContext
{
    private MailDurableProbeDeliveries $journal;

    public function __construct(int $notificationId)
    {
        $this->journal = new MailDurableProbeDeliveries($notificationId);
    }

    public function __get(string $name): mixed
    {
        return $name === self::notificationDeliveries ? $this->journal : parent::__get($name);
    }
}

final class MailDurableProbeChannels extends DeliveryChannelRegistry
{
    protected static function channels(): array
    {
        return [MailDeliveryChannel::NAME => new MailDeliveryChannel()];
    }
}

abstract class MailDurableProbeHilos extends Hilos
{
    public const array AGENTS = [MailDeliveryChannelAgent::AGENT_TYPE => [
        AgentRegistryKey::WORKER => MailDeliveryChannelAgent::class,
        AgentRegistryKey::INDEXED => true,
    ]];

    protected const string NOTIFICATION_CHANNEL_REGISTRY = MailDurableProbeChannels::class;
}
