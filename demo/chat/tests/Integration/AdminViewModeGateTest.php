<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Pages\Hilos\Maintenance\MaintenanceCirclePage;

use Demo\Chat\Agents\Hilos\DemoHilosLegalAgent;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\AdminBotsPage;
use Demo\Chat\Pages\Hilos\Logs\LogsKeysPage;
use Demo\Chat\Pages\Hilos\Users\UserPage;
use Demo\Chat\Pages\Hilos\Users\UserSessionsPage;
use Demo\Chat\Pages\Hilos\Users\UsersPage;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Hilos\Cluster\ClusterContext;
use Hilos\AdminViewMode\HiddenValue;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\Exception\ActionViewModeException;
use Hilos\Core\Page\Exception\PageForbiddenException;
use Hilos\Core\Page\Exception\PageUnauthorizedException;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessGate;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Object\Item\User;
use Hilos\Database\Settings\Library\DTO\SettingWriteSignalData;
use Hilos\Log\ClusterLogIndexMirror;
use Hilos\Log\ClusterLogNodeSlot;
use Hilos\Log\DTO\ClusterLogIndexPortionSignalData;
use Hilos\Log\LogKeySummary;
use Hilos\Log\NodeLogIndex;
use Hilos\Pages\Contacts\DTO\HilosContactsIntroLineUpdateActionDTO;
use Hilos\Pages\Logs\AbstractHilosLogsKeysPage;
use Hilos\Pages\Logs\DTO\HilosLogsKeysSignalData;
use Hilos\Runtime\State\Item\AdminViewModeRuntime;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\DTO\HilosUserUpdateFailSignalData;
use Throwable;

/**
 * The gate of the admin view mode on the chat demo's real pages, real router and real verdicts (HIL-1251).
 *
 * The mode is the node's own runtime row, turned on the way the lever turns it on, and who is behind a
 * connection is answered by the demo's own browser context from its live connections. Nothing is a
 * double. On trial: every action of an admin page is refused to a viewer - with or without an account -
 * but the reading ones, and the refusal carries a safe sentence authored by the server and changes
 * nothing; a viewer subscribes to an admin page of the framework and of the project; taking or giving
 * the admin flag switches an open page between viewing and full; the freeze closes a viewer as it
 * closes an admin; and a page with a subscriber set of its own stops sending to someone whose rights
 * were taken - hidden with the mode on. With the mode off everything is refused as before.
 */
final class AdminViewModeGateTest extends IntegrationTestCase
{
    private const string TEST_AGENT = 'admin-view-mode-gate-test';

    private const string ANONYMOUS_KEY = 'admin-view-mode-gate-anonymous';

    private const string VISITOR_KEY = 'admin-view-mode-gate-visitor';

    private const string ADMIN_KEY = 'admin-view-mode-gate-admin';

    /** A second admin on the log keys, whose frame proves the tick pushed at all */
    private const string WITNESS_KEY = 'admin-view-mode-gate-witness';

    /** Comfortably past the ~100ms throttle {@see AbstractHilosLogsKeysPage::onAgentTick()} keeps. */
    private const int PAST_THE_TICK_THROTTLE_MICROSECONDS = 150_000;

    /** Any fixed instant, so a timestamp in a fixture means something to read. */
    private const int T0 = 1_800_000_000;

    /** Weight of each fixture node's one stream */
    private const int STREAM_BYTES = 100;

    /**
     * Every action of an ADMIN page of the chat demo that a viewer is refused, sorted.
     *
     * Written out rather than derived, so an action that joins an admin page - or leaves the list by
     * being declared reading - is a decision somebody makes here, not a change nobody saw.
     *
     * @var list<string>
     */
    private const array REFUSED_ACTIONS = [
        'appearance_default_theme_set',
        'appearance_theme_switching_set',
        'backup_bulk_delete',
        'backup_create',
        'backup_delete',
        'backup_restore',
        'backup_set_keep',
        'bot_create',
        'bot_delete',
        'bot_update',
        'communications_channel_reset',
        'communications_channel_set',
        'communications_channel_test',
        'communications_delivery_retry',
        'hilos_change_log_batch_return',
        'hilos_change_log_batch_send_back',
        'hilos_change_log_retention_set',
        'hilos_contact_add',
        'hilos_contacts_block_add',
        'hilos_contacts_block_delete',
        'hilos_contacts_block_move',
        'hilos_contacts_block_update',
        'hilos_contacts_contact_delete',
        'hilos_contacts_contact_move',
        'hilos_contacts_contact_update',
        'hilos_contacts_contact_visibility_set',
        'hilos_contacts_intro_line_update',
        'hilos_daemon_agent_restart',
        'hilos_i18n_country_add',
        'hilos_i18n_country_delete',
        'hilos_i18n_country_name_add',
        'hilos_i18n_country_name_delete',
        'hilos_i18n_country_name_override_delete',
        'hilos_i18n_country_name_update',
        'hilos_i18n_country_row_delete',
        'hilos_i18n_country_row_update',
        'hilos_i18n_country_switch_off',
        'hilos_i18n_country_switch_on',
        'hilos_i18n_country_update',
        'hilos_i18n_language_add',
        'hilos_i18n_language_delete',
        'hilos_i18n_language_name_add',
        'hilos_i18n_language_name_delete',
        'hilos_i18n_language_name_override_delete',
        'hilos_i18n_language_name_update',
        'hilos_i18n_language_row_delete',
        'hilos_i18n_language_row_update',
        'hilos_i18n_language_switch_off',
        'hilos_i18n_language_switch_on',
        'hilos_i18n_language_update',
        'hilos_i18n_locale_add',
        'hilos_i18n_locale_delete',
        'hilos_i18n_locale_switch_off',
        'hilos_i18n_locale_switch_on',
        'hilos_i18n_locale_update',
        'hilos_impersonate_start',
        'hilos_moderation_rule_add',
        'hilos_moderation_rule_delete',
        'hilos_moderation_rule_update',
        'hilos_status_add_update',
        'hilos_status_cancel_publication',
        'hilos_status_publish_now',
        'hilos_status_subscriber_remove',
        'hilos_status_work_cancel',
        'hilos_status_work_change',
        'hilos_status_work_schedule',
        'hilos_user_admin_set',
        'hilos_user_block_set',
        'hilos_user_deletion_set',
        'hilos_user_merge',
        'hilos_user_merge_cancel',
        'hilos_user_session_end',
        'hilos_user_sessions_end_all',
        'hilos_user_update',
        'integrations_service_key_reset',
        'integrations_service_key_set',
        'legal_acceptances_export',
        'legal_setting_set',
        'logs_takeout_confirm',
        'logs_takeout_undo',
        'maintenance_circle_add',
        'maintenance_circle_remove',
        'maintenance_disable',
        'maintenance_enable',
        'maintenance_pass',
        'maintenance_restore_close',
        'maintenance_restore_open',
        'maintenance_restore_pass',
        'security_2fa_setting_set',
        'security_2fa_switch_set',
        'security_impersonation_scope_set',
        'security_impersonation_switch_set',
        'security_oauth_provider_reset',
        'security_oauth_provider_set',
        'security_oauth_redirect_reset',
        'security_oauth_redirect_set',
        'security_passkey_unproven_set',
        'security_sign_in_method_set',
        'security_step_up_operation_set',
        'setting_add',
        'setting_delete',
        'setting_preset_apply',
        'setting_reset',
        'setting_update',
        'superfan_agent_run_start',
        'superfan_agent_run_stop',
    ];

    private int $visitorId;

    private int $adminId;

    private ?ClusterContext $previousCluster = null;

    private string|false $previousClusterEnabled = false;

    /**
     * How many nodes the fixture picture holds; each one more moves the header of the log keys.
     *
     * Static because the page's memory of the header it sent last is static too: a picture repeating
     * one of an earlier case would be the header already sent, and no tick would push it.
     */
    private static int $reportedNodes = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousCluster = Hilos::$cluster;
        $this->previousClusterEnabled = getenv('CLUSTER_ENABLED');
        Hilos::initBrowser();
        Hilos::initSignalRouter(new ChatSignalRouter());
        RtTruthSourceRegistry::register(ChatRtContext::connections, TruthSourceKeys::all(), self::TEST_AGENT);
        Hilos::$rt->connections->actions->clear();
        RtTruthSourceRegistry::registerDaemon(AdminViewModeRuntime::RT_ITEM);
        $this->switchMode(true);

        $visitor = Hilos::$db->users->actions->createWithName('Visitor of the node');
        $this->visitorId = (int) $visitor->id;
        $admin = Hilos::$db->users->actions->createWithName('Admin of the node');
        $admin->actions->setAdmin(true);
        $this->adminId = (int) $admin->id;

        Hilos::$rt->connections->actions->register(self::ANONYMOUS_KEY, null);
        Hilos::$rt->connections->actions->register(self::VISITOR_KEY, $this->visitorId);
        Hilos::$rt->connections->actions->register(self::ADMIN_KEY, $this->adminId);
        $witness = Hilos::$db->users->actions->createWithName('Witness of the node');
        $witness->actions->setAdmin(true);
        Hilos::$rt->connections->actions->register(self::WITNESS_KEY, (int) $witness->id);
        $this->drainSignals();
    }

    protected function tearDown(): void
    {
        AbstractHilosLogsKeysPage::removeSubscriber(self::ADMIN_KEY);
        AbstractHilosLogsKeysPage::removeSubscriber(self::WITNESS_KEY);
        ClusterLogIndexMirror::forgetPicture();
        Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::create());
        $this->switchMode(false);
        RtTruthSourceRegistry::unregisterDaemon(AdminViewModeRuntime::RT_ITEM);
        Hilos::$rt->connections->actions->clear();
        RtTruthSourceRegistry::unregisterAgent(self::TEST_AGENT);
        Hilos::initBrowser();
        $this->drainSignals();
        Hilos::$sr = null;
        Hilos::$cluster = $this->previousCluster;
        if ($this->previousClusterEnabled === false) {
            putenv('CLUSTER_ENABLED');
        } else {
            putenv('CLUSTER_ENABLED=' . $this->previousClusterEnabled);
        }
        parent::tearDown();
    }

    public function testEveryActionOfAnAdminPageButTheReadingOnesIsRefusedToAViewer(): void
    {
        $actions = self::refusedActions();
        self::assertSame(self::REFUSED_ACTIONS, array_keys($actions));
        self::assertSame(MaintenanceCirclePage::class, $actions[HilosSignalConstants::MAINTENANCE_CIRCLE_ADD]);
        self::assertSame(MaintenanceCirclePage::class, $actions[HilosSignalConstants::MAINTENANCE_CIRCLE_REMOVE]);
        self::assertSame(UserSessionsPage::class, $actions[HilosSignalConstants::HILOS_USER_SESSION_END]);
        self::assertSame(UserSessionsPage::class, $actions[HilosSignalConstants::HILOS_USER_SESSIONS_END_ALL]);

        foreach ($actions as $action => $pageClass) {
            foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
                self::assertSame(
                    ActionViewModeException::class,
                    self::refusalOf($pageClass, $acceptKey, $action),
                    "{$action} from {$acceptKey}",
                );
            }
            self::assertNull(self::refusalOf($pageClass, self::ADMIN_KEY, $action), "{$action} from the admin");
        }

        $this->switchMode(false);
        foreach ($actions as $action => $pageClass) {
            self::assertSame(PageUnauthorizedException::class, self::refusalOf($pageClass, self::ANONYMOUS_KEY, $action), $action);
            self::assertSame(PageForbiddenException::class, self::refusalOf($pageClass, self::VISITOR_KEY, $action), $action);
        }
    }

    public function testAnAdminCanForwardAnIntroLineEditWhileViewModeIsOn(): void
    {
        $this->switchMode(true);
        $this->drainSignals();
        $action = HilosSignalConstants::HILOS_CONTACTS_INTRO_LINE_UPDATE;
        $requestId = 'contacts-intro-save';
        $introLine = 'Reach our team here.';
        self::assertSame(HilosPageConstants::HILOS_CONTACTS, Hilos::getPageActionRoutes()[$action]);
        $this->dispatch(
            HilosPageConstants::HILOS_CONTACTS,
            self::ADMIN_KEY,
            $action,
            [
                HilosContactsIntroLineUpdateActionDTO::introLine => $introLine,
                HilosContactsIntroLineUpdateActionDTO::expectedIntroLine => ContactsSettingsCatalog::DEFAULT_INTRO_LINE,
            ],
            $requestId,
        );

        $frames = [];
        while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($frame->data instanceof DbSyncSignalDataInterface && $frame->data->collectionKey === HilosDbContext::changeLogReceipts) {
                continue;
            }
            $frames[] = $frame;
        }
        self::assertCount(1, $frames, 'The settings writer owes the browser reply.');
        $frame = $frames[0];
        self::assertSame(HilosSignalConstants::HILOS_SETTING_WRITE, $frame->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $frame->data);
        $ask = $frame->data->data;
        self::assertInstanceOf(SettingWriteSignalData::class, $ask);
        self::assertSame(self::ADMIN_KEY, $ask->acceptKey);
        self::assertSame($requestId, $ask->requestId);
        self::assertSame($action, $ask->action);
        self::assertSame(ContactsSettingsCatalog::INTRO_LINE_KEY, $ask->key);
        self::assertSame($introLine, $ask->value);
        self::assertSame(ContactsSettingsCatalog::DEFAULT_INTRO_LINE, $ask->expectedString);
    }

    public function testSubscriberRemoveIsKnownAndRefusedBeforeTheWriter(): void
    {
        $pageClass = Hilos::PAGES[HilosPageConstants::HILOS_STATUS_SUBSCRIBERS];
        $action = HilosSignalConstants::HILOS_STATUS_SUBSCRIBER_REMOVE;
        self::assertArrayHasKey($action, $pageClass::ACTIONS);
        foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
            $this->drainSignals();
            $this->dispatch($pageClass::PAGE, $acceptKey, $action, ['subscriberId' => 1], 'subscriber-remove');
            $frames = [];
            while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
                $frames[] = $frame;
            }
            self::assertCount(1, $frames, 'Only a refusal; no internal writer ask');
            self::assertSame(SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
            self::assertSame('view_mode', $frames[0]->data->data->errorCode);
            self::assertSame('subscriber-remove', $frames[0]->data->data->requestId);
        }
    }

    public function testContactsContactDeleteIsKnownAndRefusedBeforeTheLibraryWriter(): void
    {
        $pageClass = Hilos::PAGES[HilosPageConstants::HILOS_CONTACTS];
        $action = HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE;
        self::assertArrayHasKey($action, $pageClass::ACTIONS);

        foreach ([true, false] as $viewMode) {
            $this->switchMode($viewMode);
            foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
                foreach ([null, 'contact-delete'] as $requestId) {
                    $this->drainSignals();
                    $this->dispatch($pageClass::PAGE, $acceptKey, $action, ['id' => 1], $requestId);
                    $frames = [];
                    while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
                        $frames[] = $frame;
                    }
                    self::assertCount(1, $frames, 'Only a refusal; no internal contacts_contact_delete ask');
                    self::assertSame(SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
                    self::assertSame($action, $frames[0]->data->data->action);
                    self::assertSame($requestId, $frames[0]->data->data->requestId);
                    $expectedCode = $viewMode
                        ? 'view_mode'
                        : ($acceptKey === self::ANONYMOUS_KEY ? 'unauthorized' : 'forbidden');
                    self::assertSame(
                        $requestId === null && $expectedCode === 'forbidden' ? null : $expectedCode,
                        $frames[0]->data->data->errorCode,
                    );
                    self::assertNull($frames[0]->data->data->errorType);
                    self::assertNull($frames[0]->data->data->errorDetail);
                }
            }
        }
    }

    public function testContactVisibilitySetFromAViewerIsRefusedBeforeTheLibraryWriter(): void
    {
        $this->switchMode(true);
        $this->drainSignals();
        $action = HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET;
        $requestId = 'contact-hide';

        $this->dispatch(
            HilosPageConstants::HILOS_CONTACTS,
            self::VISITOR_KEY,
            $action,
            ['id' => 1, 'visible' => false],
            $requestId,
        );

        $refusal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($refusal);
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'A viewer receives only a refusal');
        self::assertSame(SignalConstants::ACTION_ERROR, $refusal->signalName->getName());
        self::assertSame(self::VISITOR_KEY, $refusal->data->targetAcceptKey);
        self::assertSame($action, $refusal->data->data->action);
        self::assertSame($requestId, $refusal->data->data->requestId);
        self::assertSame('view_mode', $refusal->data->data->errorCode);
        self::assertNull($refusal->data->data->errorType);
        self::assertNull($refusal->data->data->errorDetail);
    }

    public function testContactsMovesAreKnownAndRefusedBeforeTheLibraryWriter(): void
    {
        $pageClass = Hilos::PAGES[HilosPageConstants::HILOS_CONTACTS];
        $moves = [
            HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE => ['id' => 1, 'direction' => 'down'],
            HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE => ['id' => 1, 'direction' => 'up'],
        ];

        foreach ($moves as $action => $payload) {
            self::assertArrayHasKey($action, $pageClass::ACTIONS);
            foreach ([true, false] as $viewMode) {
                $this->switchMode($viewMode);
                foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
                    foreach ([null, 'contacts-move'] as $requestId) {
                        $this->drainSignals();
                        $this->dispatch($pageClass::PAGE, $acceptKey, $action, $payload, $requestId);
                        $frames = [];
                        while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
                            $frames[] = $frame;
                        }
                        self::assertCount(1, $frames, "Only a refusal; no internal ask for {$action}");
                        self::assertSame(SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
                        self::assertSame($action, $frames[0]->data->data->action);
                        self::assertSame($requestId, $frames[0]->data->data->requestId);
                        $expectedCode = $viewMode
                            ? 'view_mode'
                            : ($acceptKey === self::ANONYMOUS_KEY ? 'unauthorized' : 'forbidden');
                        self::assertSame(
                            $requestId === null && $expectedCode === 'forbidden' ? null : $expectedCode,
                            $frames[0]->data->data->errorCode,
                        );
                        self::assertNull($frames[0]->data->data->errorType);
                        self::assertNull($frames[0]->data->data->errorDetail);
                    }
                }
            }
        }
    }

    public function testForgedWorkWritesNeverReachTheOwnerFromAViewerOrVisitor(): void
    {
        $fields = ['title' => 'Forged work', 'description' => null, 'componentKeys' => ['service'],
            'startsAt' => self::T0 * 1000, 'endsAt' => (self::T0 + 60) * 1000];
        $target = ['workId' => 1, 'publicId' => str_repeat('a', 32), 'expectedVersion' => 1];
        $payloads = [
            HilosSignalConstants::HILOS_STATUS_WORK_SCHEDULE => $fields,
            HilosSignalConstants::HILOS_STATUS_WORK_CHANGE => $target + $fields,
            HilosSignalConstants::HILOS_STATUS_WORK_CANCEL => $target,
        ];
        foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
            foreach ($payloads as $action => $payload) {
                foreach ([null, 'forged-work'] as $requestId) {
                    $this->drainSignals();
                    $this->dispatch(HilosPageConstants::HILOS_STATUS_WORKS, $acceptKey, $action, $payload, $requestId);
                    $frames = [];
                    while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
                        $frames[] = $frame;
                    }
                    self::assertCount(1, $frames, 'Only a refusal; no internal owner ask');
                    self::assertSame(SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
                    self::assertSame($action, $frames[0]->data->data->action);
                    self::assertSame($requestId, $frames[0]->data->data->requestId);
                    self::assertSame($acceptKey, $frames[0]->data->targetAcceptKey);
                    self::assertSame('view_mode', $frames[0]->data->data->errorCode);
                }
            }
        }
    }

    public function testForgedRuleAddsNeverReachTheWriterFromAViewerOrVisitor(): void
    {
        foreach ([true, false] as $viewMode) {
            $this->switchMode($viewMode);
            foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
                $this->drainSignals();
                $this->dispatch(HilosPageConstants::HILOS_MODERATION_KIND_RULES, $acceptKey,
                    HilosSignalConstants::HILOS_MODERATION_RULE_ADD,
                    ['kind' => 'hilos_profile_name', 'rule' => 'Forged rule'], 'forged-rule');
                $frames = [];
                while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
                    $frames[] = $frame;
                }
                self::assertCount(1, $frames, 'Only a refusal; no internal writer ask');
                self::assertSame(SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
                self::assertSame('forged-rule', $frames[0]->data->data->requestId);
                self::assertSame($viewMode ? 'view_mode' : ($acceptKey === self::ANONYMOUS_KEY ? 'unauthorized' : 'forbidden'),
                    $frames[0]->data->data->errorCode);
            }
        }
    }

    public function testContactAddFromViewerOrVisitorNeverReachesWriter(): void
    {
        foreach ([true, false] as $viewMode) {
            $this->switchMode($viewMode);
            foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
                $this->drainSignals();
                $this->dispatch(
                    HilosPageConstants::HILOS_CONTACTS,
                    $acceptKey,
                    HilosSignalConstants::HILOS_CONTACT_ADD,
                    ['blockId' => 1, 'type' => 'email', 'label' => 'Support', 'value' => 'support@example.com'],
                    'viewer-contact-add',
                );
                $frames = [];
                while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
                    $frames[] = $frame;
                }
                self::assertCount(1, $frames, 'Only a refusal; no internal writer ask');
                self::assertSame(SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
                self::assertSame('viewer-contact-add', $frames[0]->data->data->requestId);
                self::assertSame(
                    $viewMode ? 'view_mode' : ($acceptKey === self::ANONYMOUS_KEY ? 'unauthorized' : 'forbidden'),
                    $frames[0]->data->data->errorCode,
                );
            }
        }
    }

    public function testForgedContactBlockAddNeverReachesTheWriterFromAViewerOrVisitor(): void
    {
        foreach ([true, false] as $viewMode) {
            $this->switchMode($viewMode);
            foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
                $this->drainSignals();
                $this->dispatch(
                    HilosPageConstants::HILOS_CONTACTS,
                    $acceptKey,
                    HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD,
                    ['title' => 'Support', 'description' => null],
                    'forged-contact-block',
                );
                $frames = [];
                while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
                    $frames[] = $frame;
                }
                self::assertCount(1, $frames, 'Only a refusal; no internal writer ask');
                self::assertSame(SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
                self::assertSame('forged-contact-block', $frames[0]->data->data->requestId);
                self::assertSame(
                    $viewMode ? 'view_mode' : ($acceptKey === self::ANONYMOUS_KEY ? 'unauthorized' : 'forbidden'),
                    $frames[0]->data->data->errorCode,
                );
            }
        }
    }

    public function testForgedRuleDeletesNeverReachTheWriterFromAViewerOrVisitor(): void
    {
        foreach ([true, false] as $viewMode) {
            $this->switchMode($viewMode);
            foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
                foreach ([null, 'forged-delete'] as $requestId) {
                    $this->drainSignals();
                    $this->dispatch(HilosPageConstants::HILOS_MODERATION_KIND_RULES, $acceptKey,
                        HilosSignalConstants::HILOS_MODERATION_RULE_DELETE,
                        ['id' => 7, 'kind' => 'hilos_profile_name', 'expectedRule' => 'Captured rule'], $requestId);
                    $frames = [];
                    while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
                        $frames[] = $frame;
                    }
                    self::assertCount(1, $frames, 'Emit and forged submit both refuse without an internal writer ask');
                    self::assertSame(SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
                    self::assertSame($requestId, $frames[0]->data->data->requestId);
                    self::assertSame(HilosSignalConstants::HILOS_MODERATION_RULE_DELETE, $frames[0]->data->data->action);
                    $expectedCode = $viewMode ? 'view_mode' : ($acceptKey === self::ANONYMOUS_KEY ? 'unauthorized' : 'forbidden');
                    self::assertSame($requestId === null && $expectedCode === 'forbidden' ? null : $expectedCode,
                        $frames[0]->data->data->errorCode);
                    self::assertNull($frames[0]->data->data->errorType);
                    self::assertNull($frames[0]->data->data->errorDetail);
                }
            }
        }
    }

    public function testForgedRuleUpdatesNeverReachTheWriterFromAViewerOrVisitor(): void
    {
        foreach ([true, false] as $viewMode) {
            $this->switchMode($viewMode);
            foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
                foreach ([null, 'forged-update'] as $requestId) {
                    $this->drainSignals();
                    $this->dispatch(HilosPageConstants::HILOS_MODERATION_KIND_RULES, $acceptKey,
                        HilosSignalConstants::HILOS_MODERATION_RULE_UPDATE,
                        ['id' => 7, 'kind' => 'hilos_profile_name', 'rule' => 'Forged edit', 'expectedRule' => 'Captured rule'], $requestId);
                    $frames = [];
                    while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
                        $frames[] = $frame;
                    }
                    self::assertCount(1, $frames, 'Emit and forged submit both refuse without an internal writer ask');
                    self::assertSame(SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
                    self::assertSame($requestId, $frames[0]->data->data->requestId);
                    self::assertSame(HilosSignalConstants::HILOS_MODERATION_RULE_UPDATE, $frames[0]->data->data->action);
                    $expectedCode = $viewMode ? 'view_mode' : ($acceptKey === self::ANONYMOUS_KEY ? 'unauthorized' : 'forbidden');
                    self::assertSame($requestId === null && $expectedCode === 'forbidden' ? null : $expectedCode,
                        $frames[0]->data->data->errorCode);
                    self::assertNull($frames[0]->data->data->errorType);
                    self::assertNull($frames[0]->data->data->errorDetail);
                }
            }
        }
    }

    public function testContactsBlockDeleteIsRefusedBeforeTheWriterForGuestAndNonAdmin(): void
    {
        foreach ([true, false] as $viewMode) {
            $this->switchMode($viewMode);
            foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
                foreach ([null, 'contacts-block-delete'] as $requestId) {
                    $this->drainSignals();
                    $this->dispatch(
                        HilosPageConstants::HILOS_CONTACTS,
                        $acceptKey,
                        HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE,
                        ['id' => 1, 'expectedTitle' => 'General', 'expectedContactCount' => 2],
                        $requestId,
                    );
                    $frames = [];
                    while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
                        $frames[] = $frame;
                    }
                    self::assertCount(1, $frames, 'Only a gate refusal; no ask forwarded to ContactsLibraryAgent');
                    self::assertSame(SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
                    self::assertSame($requestId, $frames[0]->data->data->requestId);
                    self::assertSame(HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE, $frames[0]->data->data->action);
                    $expectedCode = $viewMode ? 'view_mode' : ($acceptKey === self::ANONYMOUS_KEY ? 'unauthorized' : 'forbidden');
                    self::assertSame(
                        $requestId === null && $expectedCode === 'forbidden' ? null : $expectedCode,
                        $frames[0]->data->data->errorCode,
                    );
                    self::assertNull($frames[0]->data->data->errorType);
                    self::assertNull($frames[0]->data->data->errorDetail);
                }
            }
        }
    }

    public function testContactsBlockUpdateIsRefusedBeforeTheWriterForGuestAndNonAdmin(): void
    {
        foreach ([true, false] as $viewMode) {
            $this->switchMode($viewMode);
            foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
                foreach ([null, 'contacts-block-update'] as $requestId) {
                    $this->drainSignals();
                    $this->dispatch(
                        HilosPageConstants::HILOS_CONTACTS,
                        $acceptKey,
                        HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE,
                        [
                            'id' => 1,
                            'title' => 'Support',
                            'description' => 'Direct lines for the team.',
                            'expectedTitle' => 'General',
                            'expectedDescription' => 'Main desk',
                        ],
                        $requestId,
                    );
                    $frames = [];
                    while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
                        $frames[] = $frame;
                    }
                    self::assertCount(1, $frames, 'Only a gate refusal; no ask forwarded to ContactsLibraryAgent');
                    self::assertSame(SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
                    self::assertSame($requestId, $frames[0]->data->data->requestId);
                    self::assertSame(HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE, $frames[0]->data->data->action);
                    $expectedCode = $viewMode ? 'view_mode' : ($acceptKey === self::ANONYMOUS_KEY ? 'unauthorized' : 'forbidden');
                    self::assertSame(
                        $requestId === null && $expectedCode === 'forbidden' ? null : $expectedCode,
                        $frames[0]->data->data->errorCode,
                    );
                    self::assertNull($frames[0]->data->data->errorType);
                    self::assertNull($frames[0]->data->data->errorDetail);
                }
            }
        }
    }

    public function testContactsContactUpdateIsRefusedBeforeTheWriterForGuestAndNonAdmin(): void
    {
        foreach ([true, false] as $viewMode) {
            $this->switchMode($viewMode);
            foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
                foreach ([null, 'contacts-contact-update'] as $requestId) {
                    $this->drainSignals();
                    $this->dispatch(
                        HilosPageConstants::HILOS_CONTACTS,
                        $acceptKey,
                        HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE,
                        [
                            'id' => 1,
                            'blockId' => 2,
                            'type' => 'email',
                            'value' => 'help@example.com',
                            'label' => 'Help desk',
                            'expectedBlockId' => 1,
                            'expectedType' => 'email',
                            'expectedValue' => 'support@example.com',
                            'expectedLabel' => 'Support',
                        ],
                        $requestId,
                    );
                    $frames = [];
                    while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
                        $frames[] = $frame;
                    }
                    self::assertCount(1, $frames, 'Only a gate refusal; no ask forwarded to ContactsLibraryAgent');
                    self::assertSame(SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
                    self::assertSame($requestId, $frames[0]->data->data->requestId);
                    self::assertSame(HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE, $frames[0]->data->data->action);
                    $expectedCode = $viewMode ? 'view_mode' : ($acceptKey === self::ANONYMOUS_KEY ? 'unauthorized' : 'forbidden');
                    self::assertSame(
                        $requestId === null && $expectedCode === 'forbidden' ? null : $expectedCode,
                        $frames[0]->data->data->errorCode,
                    );
                    self::assertNull($frames[0]->data->data->errorType);
                    self::assertNull($frames[0]->data->data->errorDetail);
                }
            }
        }
    }

    public function testAnUntrackedRenameFromAViewerIsAnsweredWithTheSafeSentenceAuthoredByTheServer(): void
    {
        $person = Hilos::$db->users->actions->createWithName('Olena Kovalenko');

        $this->dispatch(
            UserPage::PAGE,
            self::VISITOR_KEY,
            HilosSignalConstants::HILOS_USER_UPDATE,
            [User::id => (int) $person->id, User::name => 'Renamed by a viewer'],
        );

        $fail = $this->frameTo(self::VISITOR_KEY, HilosSignalConstants::HILOS_USER_UPDATE_FAIL);
        self::assertInstanceOf(HilosUserUpdateFailSignalData::class, $fail);
        self::assertSame('View mode: you can look around, but not change anything.', $fail->reason);
        self::assertSame('Olena Kovalenko', Hilos::$db->users[(int) $person->id]->name);
    }

    public function testAViewerSubscribesToAnAdminPageOfTheFrameworkAndOfTheProject(): void
    {
        foreach ([UsersPage::class, AdminBotsPage::class, MaintenanceCirclePage::class] as $pageClass) {
            foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
                self::assertAnsweredWithThePage($this->subscribe($pageClass, $acceptKey), "{$pageClass} for {$acceptKey}");
            }
        }
    }

    public function testWithTheModeOffAnAdminPageIsRefusedAsBefore(): void
    {
        $this->switchMode(false);

        foreach ([UsersPage::class, AdminBotsPage::class, MaintenanceCirclePage::class] as $pageClass) {
            self::assertSame(401, $this->subscriptionError($this->subscribe($pageClass, self::ANONYMOUS_KEY))->httpCode, $pageClass);
            self::assertSame(403, $this->subscriptionError($this->subscribe($pageClass, self::VISITOR_KEY))->httpCode, $pageClass);
        }
    }

    public function testTakingTheFlagSwitchesAnOpenPageToViewingAndGivingItBackToFull(): void
    {
        $page = $this->subscribe(UsersPage::class, self::ADMIN_KEY);
        self::assertStringNotContainsString(HiddenValue::KEY, self::wire($page));

        Hilos::$db->users[$this->adminId]->actions->setAdmin(false);
        $viewing = $this->reassess(UsersPage::class, self::ADMIN_KEY);
        self::assertAnsweredWithThePage($viewing, 'after the flag was taken');
        self::assertStringContainsString(HiddenValue::KEY, self::wire($viewing));

        Hilos::$db->users[$this->adminId]->actions->setAdmin(true);
        $full = $this->reassess(UsersPage::class, self::ADMIN_KEY);
        self::assertAnsweredWithThePage($full, 'after the flag was given back');
        self::assertStringNotContainsString(HiddenValue::KEY, self::wire($full));
    }

    public function testWithTheModeOffTakingTheFlagRefusesTheOpenPageAsBefore(): void
    {
        $this->switchMode(false);
        $this->subscribe(UsersPage::class, self::ADMIN_KEY);

        Hilos::$db->users[$this->adminId]->actions->setAdmin(false);

        self::assertSame(403, $this->subscriptionError($this->reassess(UsersPage::class, self::ADMIN_KEY))->httpCode);
    }

    public function testTheFreezeClosesAViewerAsItClosesAnAdmin(): void
    {
        Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::fromRow([
            ProtectedModeRuntime::phase => ProtectedModeRuntime::PHASE_ACTIVE,
            ProtectedModeRuntime::passHashes => [],
            ProtectedModeRuntime::admittedSessionTokenHashes => [],
            ProtectedModeRuntime::circleSessionTokenHashes => [],
            ProtectedModeRuntime::circleNamedCount => 0,
            ProtectedModeRuntime::circlePhotographed => false,
            ProtectedModeRuntime::enteredFromBrowser => false,
        ]));

        foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY, self::ADMIN_KEY] as $acceptKey) {
            self::assertSame(503, $this->subscriptionError($this->subscribe(UsersPage::class, $acceptKey))->httpCode, $acceptKey);
        }
    }

    public function testASubscriberOfTheLogKeysWhoseRightsWereTakenIsSentNothingWithTheModeOff(): void
    {
        $this->switchMode(false);
        $this->growTheClusterPicture();
        $this->subscribe(LogsKeysPage::class, self::ADMIN_KEY);
        $this->subscribe(LogsKeysPage::class, self::WITNESS_KEY);

        Hilos::$db->users[$this->adminId]->actions->setAdmin(false);
        $this->growTheClusterPicture();
        $this->tickPastTheThrottle();

        $headers = $this->framesNamed(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LOGS_KEYS);
        self::assertArrayHasKey(self::WITNESS_KEY, $headers, 'The tick pushed the header');
        self::assertArrayNotHasKey(self::ADMIN_KEY, $headers);
    }

    public function testASubscriberOfTheLogKeysWhoseRightsWereTakenIsSentTheHiddenFrameWithTheModeOn(): void
    {
        $this->growTheClusterPicture();
        $this->subscribe(LogsKeysPage::class, self::ADMIN_KEY);

        Hilos::$db->users[$this->adminId]->actions->setAdmin(false);
        $this->growTheClusterPicture();
        $this->tickPastTheThrottle();

        $frame = $this->frameTo(self::ADMIN_KEY, HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LOGS_KEYS);
        self::assertInstanceOf(SignalData::class, $frame);
        self::assertNotSame([], $frame->toArray());
        self::assertFalse(HiddenValue::isMark($frame->toArray()[HilosLogsKeysSignalData::available]));
        self::assertFalse(HiddenValue::isMark($frame->toArray()[HilosLogsKeysSignalData::nodes]));
    }

    /**
     * Collects every action of an ADMIN page of the demo that the page does not declare reading.
     *
     * @return array<string, class-string<AbstractPage>> Page class owning each action, sorted by action name
     */
    private static function refusedActions(): array
    {
        $actions = [];
        foreach (Hilos::PAGES as $pageClass) {
            if ($pageClass::ACCESS_LEVEL !== PageAccessLevel::ADMIN) {
                continue;
            }
            foreach (array_keys($pageClass::ACTIONS) as $action) {
                if (!in_array($action, $pageClass::READING_ACTIONS, true)) {
                    $actions[$action] = $pageClass;
                }
            }
        }
        ksort($actions);

        return $actions;
    }

    /**
     * Asks the gate about one action and names what it raised.
     *
     * @param class-string<AbstractPage> $pageClass Page owning the action
     * @param string $acceptKey Connection asking
     * @param string $action Action asked for
     * @return ?class-string<Throwable> Class of the refusal, or null when the action may run
     */
    private static function refusalOf(string $pageClass, string $acceptKey, string $action): ?string
    {
        try {
            PageAccessGate::assertAction($pageClass, $acceptKey, $action);
        } catch (Throwable $e) {
            return $e::class;
        }

        return null;
    }

    /**
     * Sends one action frame through the real page router of the demo.
     *
     * @param string $page Page key owning the action
     * @param string $acceptKey Acting connection
     * @param string $action Action name
     * @param array<string, mixed> $payload Action payload
     * @param ?string $requestId Client-minted request id, or null for an untracked action
     */
    private function dispatch(string $page, string $acceptKey, string $action, array $payload, ?string $requestId = null): void
    {
        $agent = new DemoHilosLegalAgent();
        $router = new PageSignalRouter(new HilosPageFactory($agent, Hilos::class), new ActionRouteConfig([$action => $page]));

        $this->underAgent(
            $agent,
            static fn () => $router->dispatchAction(new WebSocketActionSignalDTO($acceptKey, $action, $payload, $requestId), 'websocket'),
        );
    }

    /**
     * Subscribes one connection to a page through the real page router, as the master hands it over.
     *
     * @param class-string<AbstractPage> $pageClass Page being opened
     * @param string $acceptKey Connection opening it
     * @return list<array{name: string, target: ?string, data: SignalDataInterface}> Frames queued in delivery order
     */
    private function subscribe(string $pageClass, string $acceptKey): array
    {
        $this->drainSignals();
        $subscription = new WebSocketPageSubscribeSignalDTO($acceptKey, $pageClass::PAGE, []);
        Hilos::$sr->subscribeToPage($pageClass::PAGE, $subscription);
        $this->router()->dispatchPageSubscribe($subscription, 'websocket', $pageClass::PAGE);

        return $this->queuedFrames();
    }

    /**
     * Re-decides an open page the way the sweep after a change of rights does.
     *
     * @param class-string<AbstractPage> $pageClass Page open on the connection
     * @param string $acceptKey Connection it is open on
     * @return list<array{name: string, target: ?string, data: SignalDataInterface}> Frames queued in delivery order
     */
    private function reassess(string $pageClass, string $acceptKey): array
    {
        $this->drainSignals();
        $this->router()->dispatchPageAccessReassess(
            new WebSocketPageSubscribeSignalDTO($acceptKey, $pageClass::PAGE, []),
            'websocket',
            $pageClass::PAGE,
        );

        return $this->queuedFrames();
    }

    /**
     * @return PageSignalRouter Page router of the demo, serving its pages by its own registry
     */
    private function router(): PageSignalRouter
    {
        return new PageSignalRouter(new HilosPageFactory(new DemoHilosLegalAgent(), Hilos::class), new ActionRouteConfig());
    }

    /**
     * @return list<array{name: string, target: ?string, data: SignalDataInterface}> Browser frames left in the queue
     */
    private function queuedFrames(): array
    {
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof WebSocketSignalData) {
                $frames[] = [
                    'name' => $signal->signalName->getName(),
                    'target' => $signal->data->targetAcceptKey,
                    'data' => $signal->data->data,
                ];
            }
        }

        return $frames;
    }

    /**
     * Takes the queued frames of one name, dropping the rest of the queue.
     *
     * @param string $name Signal name of the frames
     * @return array<string, SignalDataInterface> The last such frame to each connection, keyed by it
     */
    private function framesNamed(string $name): array
    {
        $frames = [];
        foreach ($this->queuedFrames() as $frame) {
            if ($frame['name'] === $name && $frame['target'] !== null) {
                $frames[$frame['target']] = $frame['data'];
            }
        }

        return $frames;
    }

    /**
     * Takes the first queued frame of one name to one connection, dropping the rest of the queue.
     *
     * @param string $acceptKey Connection the frame goes to
     * @param string $name Signal name of the frame
     * @return ?SignalDataInterface The frame, or null when none was queued
     */
    private function frameTo(string $acceptKey, string $name): ?SignalDataInterface
    {
        foreach ($this->queuedFrames() as $frame) {
            if ($frame['name'] === $name && $frame['target'] === $acceptKey) {
                return $frame['data'];
            }
        }

        return null;
    }

    /**
     * Asserts a subscription was answered with the page and not refused.
     *
     * @param list<array{name: string, target: ?string, data: SignalDataInterface}> $frames Frames of one answer
     * @param string $message What was subscribed, for the failure
     */
    private static function assertAnsweredWithThePage(array $frames, string $message): void
    {
        $names = array_column($frames, 'name');
        self::assertContains(SignalTypeConstants::PAGE_RESPONSE, $names, $message);
        self::assertNotContains(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $names, $message);
    }

    /**
     * @param list<array{name: string, target: ?string, data: SignalDataInterface}> $frames Frames of one answer
     * @return PageSubscriptionErrorSignalData The refusal the answer carried
     */
    private function subscriptionError(array $frames): PageSubscriptionErrorSignalData
    {
        foreach ($frames as $frame) {
            if ($frame['name'] === SignalConstants::SUBSCRIPTION_PAGE_ERROR && $frame['data'] instanceof PageSubscriptionErrorSignalData) {
                self::assertNotContains(SignalTypeConstants::PAGE_RESPONSE, array_column($frames, 'name'));

                return $frame['data'];
            }
        }
        self::fail('The answer carried no subscription error');
    }

    /**
     * @param list<array{name: string, target: ?string, data: SignalDataInterface}> $frames Frames of one answer
     * @return string Every frame of the answer as it would travel
     */
    private static function wire(array $frames): string
    {
        return json_encode(array_map(static fn (array $frame): array => $frame['data']->toArray(), $frames), JSON_THROW_ON_ERROR);
    }

    /**
     * Turns the node's mode on or off the way the master does.
     *
     * @param bool $enabled Whether the mode is on
     */
    private function switchMode(bool $enabled): void
    {
        Hilos::$rt->hilosAdminViewModeRuntime?->actions->set($enabled);
    }

    /**
     * Files one more picture of the cluster, with one node more than the last, so the header of the
     * log keys differs from what was sent and a tick has a reason to push it.
     */
    private function growTheClusterPicture(): void
    {
        // This fixture models named cluster nodes; mode now comes from configuration, not the IDs.
        putenv('CLUSTER_ENABLED=true');
        Hilos::$cluster ??= new ClusterContext();
        self::$reportedNodes++;

        $slots = [];
        for ($node = 1; $node <= self::$reportedNodes; $node++) {
            $nodeId = 'node-' . $node;
            $slots[] = new ClusterLogNodeSlot(
                nodeId: $nodeId,
                index: new NodeLogIndex(
                    nodeId: $nodeId,
                    available: true,
                    sampledAt: self::T0,
                    batches: [],
                    keys: [new LogKeySummary('worker-0.log', LogKeySummary::CLASS_WORKER, true, [], self::STREAM_BYTES)],
                    workers: [],
                    growthBytesPerDay: [],
                ),
                receivedAt: self::T0,
            );
        }
        ClusterLogIndexMirror::applyPortion(ClusterLogIndexPortionSignalData::ofSlots($slots, true));
    }

    /**
     * Waits out the tick's throttle and runs one tick of the log keys.
     */
    private function tickPastTheThrottle(): void
    {
        $this->drainSignals();
        usleep(self::PAST_THE_TICK_THROTTLE_MICROSECONDS);
        AbstractHilosLogsKeysPage::onAgentTick(new DemoHilosLegalAgent());
    }
}
