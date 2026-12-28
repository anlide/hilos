<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;


use Demo\Chat\Agents\Hilos\DemoHilosAgent;
use Demo\Chat\Agents\Hilos\UsersLibraryAgent;
use Demo\Chat\Auth\ChatOAuthConfig;
use Demo\Chat\Browser\Data\SelfConnectionBrowserData;
use Demo\Chat\Browser\List\ProfileDevicesBrowserList;
use Demo\Chat\Browser\List\ProfileSessionsBrowserList;
use Demo\Chat\Constants\ChatEnvConstants;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Core\Router\DTO\SelfConnectionSignalData;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\ProfileAgreementsHistoryPage;
use Demo\Chat\Pages\Hilos\ProfileAgreementsPage;
use Demo\Chat\Pages\Hilos\ProfileDataPage;
use Demo\Chat\Pages\Hilos\ProfileDevicesPage;
use Demo\Chat\Pages\Hilos\ProfileNotificationsPage;
use Demo\Chat\Pages\Hilos\ProfilePage;
use Demo\Chat\Pages\Hilos\ProfileSessionsPage;
use Demo\Chat\Pages\Hilos\ProfileSignInPage;
use Demo\Chat\Runtime\State\Item\Connection;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Hilos\Auth\AccountDeletion\AccountDeletionGroup;
use Hilos\Auth\Impersonation\Takeover;
use Hilos\Auth\Library\Command\AuthMessages;
use Hilos\Auth\Library\DTO\LegalAcceptActionDTO;
use Hilos\Auth\Library\DTO\LinkOAuthStartActionDTO;
use Hilos\Auth\Method\AuthMethodSettings;
use Hilos\Auth\Method\EnabledAuthMethods;
use Hilos\Auth\OAuth\DTO\OAuthAuthorizeSignalData;
use Hilos\Auth\OAuth\Exception\OAuthStateException;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Auth\OAuth\OAuthStateSigner;
use Hilos\Auth\SecondFactor\SecondFactorGroup;
use Hilos\Auth\SecondFactor\SecondFactorStateProjector;
use Hilos\Auth\StepUp\StepUpMessages;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Auth\StepUp\StepUpSettings;
use Hilos\Auth\WebAuthn\PasskeyAlgorithm;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\PageAccessGate;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\Destination\Destination;
use Hilos\Core\Router\Destination\WebSocketDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceOperations;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DbSyncAdmission;
use Hilos\Database\Entity\Item\Identity as EntityIdentity;
use Hilos\Database\Entity\Item\PushSubscription as EntityPushSubscription;
use Hilos\Database\Entity\Item\Session as EntitySession;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Object\Item\Identity;
use Hilos\Database\Object\Item\NotificationPreference;
use Hilos\Database\Object\Item\PasskeyCredential;
use Hilos\Database\Object\Item\PushSubscription;
use Hilos\Database\Object\Item\Session;
use Hilos\Database\Object\Item\User;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\View\Item\Identity as IdentityItem;
use Hilos\DataExport\DataExportGroup;
use Hilos\DataExport\DataExportState;
use Hilos\DataExport\DataExportStateProjector;
use Hilos\DataExport\DTO\DataExportStateSignalData;
use Hilos\Environment\InstallationOrigins;
use Hilos\Legal\LegalAgreementsProjector;
use Hilos\Legal\LegalCatalogResolver;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalSettings;
use Hilos\Legal\LegalStandingResolver;
use Hilos\Legal\LegalWire;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Notification\DTO\NotificationChannelPreferenceActionDTO;
use Hilos\Notification\DTO\NotificationChannelState;
use Hilos\Notification\DTO\NotificationPreferencesChangedSignalData;
use Hilos\Notification\NotificationChannelPreferenceProjector;
use Hilos\Notification\NotificationGroup;
use Hilos\Notification\NotificationSignalName;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;
use Hilos\Push\Delivery\PushDeliveryChannel;
use Hilos\Runtime\State\Item\HilosUpload;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncCreatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncDeletedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncUpdatedMessageDTO;
use Hilos\Testing\IntegrationTest;
use Hilos\Testing\RollbackIntegrationTestCase;
use Hilos\Tests\Fixtures\GroupSocketFixture;
use Hilos\Users\AccountStandingResolver;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Utils\Helpers\TimeHelper;
use SensitiveParameter;

/** Mounts the profile worker around the cases managed by the rollback harness. */
abstract class ChatProfilePageOwnerEnvironment extends RollbackIntegrationTestCase
{
    use ChatProfilePageOwnerFixture;
}

/**
 * The migrated profile pages of chat are served by the agent of the person behind the tab, and by
 * the users library for a guest (HIL-2701, HIL-2704, HIL-2705, HIL-2706, HIL-2709).
 *
 * Every frame goes through the production chat worker, and the agents are the ones each page's route names.
 */
#[IntegrationTest]
final class ChatProfilePageOwnerIntegrationTest extends ChatProfilePageOwnerEnvironment
{
    /** 2026-09-27T10:00:00Z in epoch milliseconds. */
    private const int EXPORT_ORDERED_AT = 1790503200000;
    /** 2026-09-27T10:01:00Z in epoch milliseconds. */
    private const int EXPORT_FINISHED_AT = 1790503260000;
    /** 2026-10-04T10:01:00Z in epoch milliseconds. */
    private const int EXPORT_EXPIRES_AT = 1791108060000;
    /** 2026-09-28T10:00:00Z in epoch milliseconds. */
    private const int DEVICE_EXPIRED_AT = 1790589600000;
    /** 2026-09-29T10:00:00Z in epoch milliseconds. */
    private const int DEVICE_EXPIRED_LATER_AT = 1790676000000;

    /** A guest is refused at the users library: nobody's agent is started for the page, and the tab joins no group. */
    public function testAGuestIsRefusedAtTheUsersLibrary(): void
    {
        $this->connect(self::FIRST, null);
        $library = $this->startOwner(null);
        self::assertSame(HilosAgentType::HILOS_USERS_LIBRARY, $library);
        $this->takeFrames();

        $this->subscribe($library, self::FIRST);

        $this->assertRefusedGuest();
        self::assertSame([$library], array_keys($this->agents->getAgents()));
    }

    /**
     * Signing in, changing the account and signing out hand the open page to the next owner. The owner before is
     * released with the sources of the page, and a later change of its person reaches the tab no more.
     */
    public function testTheOpenPageFollowsThePersonOfItsTab(): void
    {
        $alex = self::person('Alex');
        $robin = self::person('Robin');
        $this->connect(self::FIRST, null);
        $library = $this->startOwner(null);
        $ofAlex = $this->startOwner($alex);
        $ofRobin = $this->startOwner($robin);
        $this->takeFrames();
        $this->subscribe($library, self::FIRST);
        $this->assertRefusedGuest();

        $this->bindFirst($alex);
        $this->handoff($library, $ofAlex);
        $this->assertAnsweredBy($alex, 'Alex');
        $this->rename($alex, 'Alexis');
        self::assertSame([$alex, 'Alexis'], self::personIn($this->takeFrames()[self::FIRST]));

        $this->bindFirst($robin);
        $this->handoff($ofAlex, $ofRobin);
        $this->assertAnsweredBy($robin, 'Robin');
        $this->rename($alex, 'Alexandra');
        self::assertSame([], $this->takeFrames(), 'The person before is heard no more');
        $this->rename($robin, 'Robyn');
        self::assertSame([$robin, 'Robyn'], self::personIn($this->takeFrames()[self::FIRST]));

        $this->bindFirst(null);
        $this->handoff($ofRobin, $library);
        $this->assertRefusedGuest();
        $this->rename($robin, 'Robert');
        self::assertSame([], $this->takeFrames(), 'Nobody is heard after the sign-out');
    }

    /**
     * Both tabs of a person hear a rename without one statement to the database, and each keeps the fields of its own
     * connection. The file name of its refused picture is read from the uploads, so the page waits for their copy.
     */
    public function testARenameReachesBothTabsWithoutAReadAndKeepsWhatIsTheirOwn(): void
    {
        $userId = self::person('Alex');
        $sessions = [self::FIRST => $this->connect(self::FIRST, $userId), self::SECOND => $this->connect(self::SECOND, $userId)];
        self::refuseLastPicture(self::FIRST, $userId, 'The harbor', 'harbor.png');
        self::refuseLastPicture(self::SECOND, $userId, 'Two of them', 'street.png', 'square.png');
        $owner = $this->startOwner($userId);
        $this->takeFrames();
        $master = $this->connectToMaster(HilosUpload::RT_COLLECTION);

        $this->subscribe($owner, self::FIRST);
        $this->subscribe($owner, self::SECOND);
        $this->answerReport($master->lastReport(), HilosUpload::RT_COLLECTION);
        self::assertSame([], $this->takeFrames(), 'Both tabs wait for the copy of the uploads');
        $this->answerReport($master->lastReport());

        $opened = array_map(self::selfConnection(...), $this->takeFrames());
        self::assertSame([self::FIRST, self::SECOND], array_keys($opened));
        foreach ([
            self::FIRST => ['The harbor', 'Message rejected: attachment 1 (harbor.png) looks violent.'],
            self::SECOND => ['Two of them', 'Message rejected: attachment 2 (square.png) looks violent.'],
        ] as $tab => [$text, $reason]) {
            self::assertSame($tab, $opened[$tab][SelfConnectionSignalData::acceptKey]);
            self::assertSame($sessions[$tab], $opened[$tab][SelfConnectionSignalData::sessionId]);
            self::assertSame('Alex', $opened[$tab][User::name]);
            self::assertSame($text, $opened[$tab][SelfConnectionSignalData::outboundModerationState]['text']);
            self::assertSame($reason, $opened[$tab][SelfConnectionSignalData::outboundModerationState]['reason']);
        }

        self::storeName($userId, 'Sasha');
        self::assertSame(0, self::selectsOf(fn () => $this->hearRename($userId, 'Sasha')), 'The fact reads nothing');
        // A rename drops the standing the access gate judges a person by. Those reads are the gate's, not the page's, so they are made here.
        self::assertGreaterThan(0, self::selectsOf(static fn () => AccountStandingResolver::of($userId)));
        self::assertSame(0, self::selectsOf(fn () => $this->endTick()), 'The answers read nothing');

        self::assertSame(
            array_map(static fn (array $connection): array => array_replace($connection, [User::name => 'Sasha']), $opened),
            array_map(self::selfConnection(...), $this->takeFrames()),
        );
    }

    /** Two sign-in tabs get the changed label from their warm owner on live delivery, reopening, and full resend. */
    public function testSignInMethodsFollowTheOwnerAcrossLiveAndFullAnswers(): void
    {
        $userId = self::person('Alex');
        $page = ProfileSignInPage::PAGE;
        $tabs = [self::FIRST, self::SECOND];
        $now = TimeHelper::nowMs();
        Database::sql(
            'INSERT INTO hilos_identity (user_id, type, identifier, verified, created_at, updated_at) VALUES (?, ?, ?, 1, ?, ?)',
            [$userId, IdentityType::MAGIC_LINK, 'alex@example.test', $now, $now],
        );
        $methodId = Database::lastInsertId();
        $credentialId = 'desk-key';
        Database::sql(
            'INSERT INTO hilos_identity (user_id, type, identifier, verified, created_at, updated_at) VALUES (?, ?, ?, 1, ?, ?)',
            [$userId, IdentityType::PASSKEY, $credentialId, $now, $now],
        );
        $identityId = Database::lastInsertId();
        Database::sql(
            'INSERT INTO hilos_passkey_credential'
            . ' (identity_id, user_id, credential_id, public_key, algorithm, user_handle, label, created_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$identityId, $userId, $credentialId, 'PUBLIC_KEY', PasskeyAlgorithm::Es256->value, 'alex-handle', 'Desk key', $now],
        );
        $keyId = Database::lastInsertId();
        foreach ($tabs as $tab) {
            $this->connect($tab, $userId);
        }
        $owner = $this->startOwner($userId, $page);
        foreach ($tabs as $tab) {
            $this->subscribe($owner, $tab, $page);
        }

        $opened = $this->takeFrames();
        self::assertSame($tabs, array_keys($opened));
        $commonData = [
            ProfileSignInPage::PROFILE_PHOTO_SECTION => Hilos::hasFeature(HilosFeature::PROFILE_PHOTO),
            ProfileSignInPage::SECOND_FACTOR_SECTION => SecondFactorStateProjector::stateFor($userId)->toArray(),
        ];
        $openedSlots = array_map(static fn ($frame): array => self::signInSlots($frame, $userId, $commonData), $opened);
        foreach ($openedSlots as $slots) {
            self::assertSame([$methodId, $identityId], array_column($slots[HilosDbContext::identities], Identity::id));
            self::assertSame([$identityId], array_column($slots[HilosDbContext::passkeyCredentials], PasskeyCredential::identityId));
            self::assertSame(
                [$keyId => 'Desk key'],
                array_column($slots[HilosDbContext::passkeyCredentials], PasskeyCredential::label, PasskeyCredential::id),
            );
        }

        Database::sql('UPDATE hilos_passkey_credential SET label = ? WHERE id = ?', ['Travel key', $keyId]);
        $fact = new DbSyncUpdatedSignalData(
            HilosDbContext::passkeyCredentials, (string)$keyId, [PasskeyCredential::label => 'Travel key'],
            previous: [PasskeyCredential::label => 'Desk key'],
        );
        $liveReads = self::selectsOf(function () use ($fact): void {
            $this->receive(new WorkerDbSyncUpdatedMessageDTO($fact));
            $this->endTick();
        });
        // Admitting this unstamped fact always looks up its merge fence. Measure that lookup on the same fact.
        $syncAdmissionReads = self::selectsOf(static fn () => self::assertTrue(DbSyncAdmission::check($fact)->accepted));
        self::assertSame($syncAdmissionReads, $liveReads, 'The live path reads only the sync admission data');

        $changed = $this->takeFrames();
        self::assertSame($tabs, array_keys($changed));
        foreach ($tabs as $tab) {
            $slots = self::signInSlots($changed[$tab], $userId);
            $expected = $openedSlots[$tab];
            $expected[HilosDbContext::passkeyCredentials][0][PasskeyCredential::label] = 'Travel key';
            self::assertSame($expected, $slots);
            self::assertSame(0, self::selectsOf(function () use ($owner, $tab, $page): void {
                $this->unsubscribe($owner, $tab, $page);
                $this->subscribe($owner, $tab, $page);
            }), 'Reopening on the warm admission and second-factor data adds no reads');
            $reopened = $this->takeFrames();
            self::assertSame([$tab], array_keys($reopened));
            self::assertSame($slots, self::signInSlots($reopened[$tab], $userId, $commonData));

            self::assertSame(0, self::selectsOf(
                static fn () => Hilos::$browser->resendPageWhole($page, $tab),
            ), 'Full resend on the warm admission and second-factor data adds no reads');
            $resent = $this->takeFrames();
            self::assertSame([$tab], array_keys($resent));
            self::assertSame($slots, self::signInSlots($resent[$tab], $userId, $commonData));
        }

        // The first replies warmed these paths. Check them after delivery so the probes cannot prime either path.
        foreach ($tabs as $tab) {
            self::assertSame(0, self::selectsOf(static function () use ($page, $tab): void {
                PageAccessGate::assert(ProfileSignInPage::class, $tab);
                Hilos::$browser->assertSubscriptionAccess($page, $tab, new PageRouteParams([]));
            }), 'The warm page admission is served from memory');
        }
        $agent = $this->agents->getAgent($owner);
        self::assertInstanceOf(AbstractUserAgent::class, $agent);
        self::assertSame(0, self::selectsOf(static fn () => ExecutionContext::run(
            new ExecutionFrame(agentId: $owner, acceptKey: self::FIRST),
            static fn () => $agent->profileSecondFactorState($userId),
        )), 'The warm owner admission and second-factor projection are served from memory');

        foreach ([
            HilosDbContext::identities => static fn () => Hilos::$db->identities->whereColumnIs(Identity::userId, $userId),
            HilosDbContext::passkeyCredentials => static fn () => Hilos::$db->passkeyCredentials->whereColumnIs(PasskeyCredential::userId, $userId),
        ] as $source => $read) {
            // Each subscription gets one whole resend per browser flush.
            $this->endTick();
            self::assertSame(2, self::selectsOf(static function () use ($page, $read): void {
                $read();
                Hilos::$browser->resendPageWhole($page, self::FIRST);
            }), "An extra {$source} SELECT and its SQL mode probe are visible during a full resend");
            $resent = $this->takeFrames();
            self::assertSame([self::FIRST], array_keys($resent));
            self::assertSame(self::signInSlots($changed[self::FIRST], $userId), self::signInSlots($resent[self::FIRST], $userId, $commonData));
        }
    }

    /** A link start follows the open page to the new session and asks for that session's own confirmation. */
    public function testOAuthLinkStartReachesTheNewOwnerAndOnlyRepliesToTheRequestingTab(): void
    {
        $alex = self::person('Alex');
        $robin = self::person('Robin');
        $this->createSignInProofIdentity($robin);
        self::setSignInSetting(StepUpSettings::ENABLED_KEY, StepUpOperationKey::ADD_SIGN_IN_METHOD);
        $provider = OAuthProviderPreset::GITHUB->value;
        self::assertTrue(ChatOAuthConfig::buildProviderRegistry()->has($provider), 'GitHub is configured for the link start');

        [$alexSession, $alexToken, $ofAlex] = $this->openSignInTab(self::FIRST, $alex);
        [$robinSession, $robinToken, $ofRobin] = $this->openSignInTab(self::SECOND, $robin);
        self::assertNotSame($alexSession, $robinSession);
        self::assertTrue($alexToken !== $robinToken, 'The tabs start on different tokens');
        self::confirmSignInAddition($ofAlex, $alex, $alexToken);

        $refused = self::linkStartRequest($provider, 'link-request-before-proof', 'link-trip-before-proof');
        self::assertSame($ofAlex, $this->linkStartDestination($refused));
        $this->handoffSignInTab($ofAlex, $ofRobin, $robinSession, $robin, $robinToken);
        $this->assertLinkStartRefused($refused, $ofRobin, StepUpMessages::EXPIRED);

        self::confirmSignInAddition($ofRobin, $robin, $robinToken);
        $accepted = self::linkStartRequest($provider, 'link-request-after-proof', 'link-trip-after-proof');
        $identitiesBefore = self::storedIdentities();
        $frames = $this->sendLinkStart($accepted, $ofRobin);
        self::assertTrue($identitiesBefore === self::storedIdentities(), 'A successful link start preserves stored sign-in identities');
        self::assertSame([
            SignalConstants::ACTION_ERROR => 0,
            SignalConstants::ACTION_SUCCESS => 1,
            HilosSignalConstants::HILOS_OAUTH_AUTHORIZE => 1,
        ], array_map(count(...), $frames));
        [$ack] = $frames[SignalConstants::ACTION_SUCCESS];
        self::assertTrue($ack instanceof PageActionSuccessSignalData && $ack->toArray() === [
            'action' => HilosSignalConstants::HILOS_LINK_OAUTH_START,
            'requestId' => 'link-request-after-proof',
        ], 'The success echoes the action and request id without a link payload');
        [$authorize] = $frames[HilosSignalConstants::HILOS_OAUTH_AUTHORIZE];
        self::assertTrue($authorize instanceof OAuthAuthorizeSignalData, 'The authorize frame contains the OAuth payload');
        self::assertTrue($authorize->acceptKey === self::FIRST, 'The link payload names the requesting tab');
        self::assertTrue($authorize->tripId === 'link-trip-after-proof', 'The link echoes the trip id');
        self::assertTrue($authorize->provider === $provider, 'The link names the requested provider');
        self::assertLinkState($authorize, $robinToken, $provider, $robin);
    }

    /** After the handoff and confirmation, each provider refusal goes to the requesting tab. */
    public function testOAuthLinkStartRefusesUnconfiguredAndDisabledProvidersAfterSessionHandoff(): void
    {
        $alex = self::person('Alex');
        $robin = self::person('Robin');
        $this->createSignInProofIdentity($robin);
        self::setSignInSetting(StepUpSettings::ENABLED_KEY, StepUpOperationKey::ADD_SIGN_IN_METHOD);

        [$alexSession, $alexToken, $ofAlex] = $this->openSignInTab(self::FIRST, $alex);
        [$robinSession, $robinToken, $ofRobin] = $this->openSignInTab(self::SECOND, $robin);
        self::assertNotSame($alexSession, $robinSession);
        self::assertTrue($alexToken !== $robinToken, 'The tabs start on different tokens');
        $this->handoffSignInTab($ofAlex, $ofRobin, $robinSession, $robin, $robinToken);
        self::confirmSignInAddition($ofRobin, $robin, $robinToken);

        $github = OAuthProviderPreset::GITHUB->value;
        $google = OAuthProviderPreset::GOOGLE->value;
        $previousEnvironment = [];
        try {
            foreach ([
                ChatEnvConstants::OAUTH_GITHUB_CLIENT_ID, ChatEnvConstants::OAUTH_GITHUB_CLIENT_SECRET,
                ChatEnvConstants::OAUTH_GOOGLE_CLIENT_ID, ChatEnvConstants::OAUTH_GOOGLE_CLIENT_SECRET,
            ] as $key) {
                $previousEnvironment[$key] = getenv($key);
                self::assertTrue(putenv($key . '='), "Cleared OAuth environment key {$key}");
            }
            self::configureLinkStartProviders();
            self::setSignInSetting(AuthMethodSettings::DISABLED_KEY, AuthMethodSettings::format([$github]));

            $providers = ChatOAuthConfig::buildProviderRegistry();
            self::assertTrue(EnabledAuthMethods::isEnabled($google), 'Google is enabled');
            self::assertFalse($providers->has($google), 'Google has no configured provider');
            $this->assertLinkStartRefused(
                self::linkStartRequest($google, 'link-request-unconfigured', 'link-trip-unconfigured'),
                $ofRobin,
                AuthMessages::UNKNOWN_PROVIDER,
            );

            self::assertContains($github, EnabledAuthMethods::disabledKeys(), 'GitHub is switched off');
            self::assertTrue(Hilos::authMethodDirectoryClass()::has($github), 'GitHub is a declared sign-in method');
            self::assertTrue($providers->has($github), 'GitHub has a configured provider');
            $this->assertLinkStartRefused(
                self::linkStartRequest($github, 'link-request-disabled', 'link-trip-disabled'),
                $ofRobin,
                AuthMessages::METHOD_TURNED_OFF,
            );
        } finally {
            foreach ($previousEnvironment as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    /** A tab that leaves the page is released alone: the other tab of the same person stays subscribed and hears the next change. */
    public function testATabThatLeavesReleasesItsOwnSubscriptionOnly(): void
    {
        $userId = self::person('Alex');
        $this->connect(self::FIRST, $userId);
        $this->connect(self::SECOND, $userId);
        $owner = $this->startOwner($userId);
        $this->subscribe($owner, self::FIRST);
        $this->subscribe($owner, self::SECOND);
        $this->takeFrames();
        $this->rename($userId, 'Alexis');
        self::assertSame([self::FIRST, self::SECOND], array_keys($this->takeFrames()));
        $kept = Hilos::$sr->pageSubscription(self::SECOND);
        self::assertNotNull($kept);
        $reads = SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page(self::SECOND), SourceChange::KIND_RT);
        self::assertContains(HilosUpload::RT_COLLECTION, $reads);

        $this->unsubscribe($owner, self::FIRST);

        self::assertSame($kept, Hilos::$sr->pageSubscription(self::SECOND));
        self::assertSame($reads, SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page(self::SECOND), SourceChange::KIND_RT));
        $this->rename($userId, 'Sasha');
        $frames = $this->takeFrames();
        self::assertSame([self::SECOND], array_keys($frames));
        self::assertSame([$userId, 'Sasha'], self::personIn($frames[self::SECOND]));
    }

    /** A guest on Sessions is refused at the users library: nobody's agent is started, and the tab joins no group. */
    public function testSessionsGuestIsRefusedAtTheUsersLibrary(): void
    {
        $this->connect(self::FIRST, null);
        $library = $this->startOwner(null, ProfileSessionsPage::PAGE);
        self::assertSame(HilosAgentType::HILOS_USERS_LIBRARY, $library);
        $this->takeFrames();

        $this->subscribe($library, self::FIRST, ProfileSessionsPage::PAGE);

        $this->assertRefusedGuest(ProfileSessionsPage::PAGE);
        self::assertSame([$library], array_keys($this->agents->getAgents()));
    }

    /** A Sessions subscription routed to the wrong agent is refused with 409 before reading data or joining groups. */
    public function testSessionsMismatchedAgentIsRefusedWithConflictBeforeReadingOrJoining(): void
    {
        $alex = self::person('Alex');
        $robin = self::person('Robin');
        self::seedProfileFacts($alex, 'Alex app');
        $this->connect(self::FIRST, $alex);
        $ofRobin = $this->startOwner($robin, ProfileSessionsPage::PAGE);
        $library = $this->startOwner(null, ProfileSessionsPage::PAGE);
        // Warm the standing gate so the refusal count measures only what the page itself would read.
        AccountStandingResolver::of($alex);
        $this->takeFrames();

        foreach ([$ofRobin, $library] as $wrongAgent) {
            self::assertSame(
                0,
                self::selectsOf(fn () => $this->subscribe($wrongAgent, self::FIRST, ProfileSessionsPage::PAGE)),
                'A mismatched agent refuses before reading any personal data or sessions',
            );
            $frames = $this->takeFrames();
            self::assertSame([self::FIRST], array_keys($frames));
            $refusal = $frames[self::FIRST];
            self::assertInstanceOf(PageSubscriptionErrorSignalData::class, $refusal);
            self::assertSame(
                [ProfileSessionsPage::PAGE, HttpConstants::HTTP_CONFLICT, 'conflict'],
                [$refusal->page, $refusal->httpCode, $refusal->errorCode],
            );
            self::assertSame([], $this->joins);
        }
    }

    /**
     * Two durable sessions of one person, a live second tab on the first session, live session changes, foreign
     * isolation, and waiting for the RT uploads copy on Sessions served by the person's agent.
     */
    public function testSessionsTwoSessionsAndLiveSecondTabMatchSelfConnectionAndWaitForUploads(): void
    {
        $userId = self::person('Alex');
        $foreignUserId = self::person('Foreign');
        [$oauthId, $passkeyIdentityId, $credentialId] = self::seedProfileFacts($userId, 'Alex app');
        self::seedProfileFacts($foreignUserId, 'Foreign app');
        [$firstSessionId, $firstToken] = $this->connectWithSession(
            self::FIRST, $userId, 'First browser', 'Europe/Berlin', 1767225600000, 1767227400000, 1767312000000,
        );
        [$secondSessionId] = $this->connectWithSession(
            self::SECOND, $userId, 'Second browser', null, 1767226000000, 1767228000000, null,
        );
        [$foreignSessionId] = $this->connectWithSession(
            self::FOREIGN_TAB, $foreignUserId, 'Foreign browser', 'UTC', 1767225000000, 1767225500000, null,
        );
        self::refuseLastPicture(self::FIRST, $userId, 'The harbor', 'harbor.png');
        self::refuseLastPicture(self::SECOND, $userId, 'Two of them', 'street.png', 'square.png');
        $owner = $this->startOwner($userId, ProfileSessionsPage::PAGE);
        $this->takeFrames();
        $master = $this->connectToMaster(HilosUpload::RT_COLLECTION);

        $this->subscribe($owner, self::FIRST, ProfileSessionsPage::PAGE);
        $this->subscribe($owner, self::SECOND, ProfileSessionsPage::PAGE);
        $this->answerReport($master->lastReport(), HilosUpload::RT_COLLECTION);
        self::assertSame([], $this->takeFrames(), 'Both tabs wait for the copy of the uploads');
        $this->answerReport($master->lastReport());

        $initialFrames = $this->takeFrames();
        self::assertSame([self::FIRST, self::SECOND], array_keys($initialFrames));
        self::assertSame([], $this->joins);
        $expectedSecondFactor = SecondFactorStateProjector::stateFor($userId)->toArray();

        $expectedSelf = [
            self::FIRST => [$firstSessionId, 'The harbor', 'Message rejected: attachment 1 (harbor.png) looks violent.'],
            self::SECOND => [$secondSessionId, 'Two of them', 'Message rejected: attachment 2 (square.png) looks violent.'],
        ];
        foreach ($expectedSelf as $tab => [$sessionId, $text, $reason]) {
            $payload = self::sessionsPayload($initialFrames[$tab]);
            self::assertSame(Hilos::hasFeature(HilosFeature::PROFILE_PHOTO), $payload->data[ProfileSessionsPage::PROFILE_PHOTO_SECTION]);
            self::assertSame($expectedSecondFactor, $payload->data[ProfileSessionsPage::SECOND_FACTOR_SECTION]);
            $identityItem = $payload->lists[HilosProfileIdentitiesBrowserList::LIST][PagePayload::items][0];
            self::assertSame($userId, $identityItem[PagePayload::itemKey]);
            self::assertEqualsCanonicalizing(
                [$oauthId, $passkeyIdentityId],
                array_column($identityItem[PagePayload::slots][HilosDbContext::identities], Identity::id),
            );
            self::assertSame(
                [$credentialId],
                array_column($identityItem[PagePayload::slots][HilosDbContext::passkeyCredentials], PasskeyCredential::id),
            );

            $selfConnection = $payload->data[SelfConnectionBrowserData::DATA];
            self::assertSame($tab, $selfConnection[SelfConnectionSignalData::acceptKey]);
            self::assertSame($userId, $selfConnection[SelfConnectionSignalData::userId]);
            self::assertSame($sessionId, $selfConnection[SelfConnectionSignalData::sessionId]);
            self::assertSame(Hilos::$rt->connections[$tab]->connectedAt, $selfConnection[SelfConnectionSignalData::connectedAt]);
            self::assertSame('Alex', $selfConnection[User::name]);
            self::assertSame($text, $selfConnection[SelfConnectionSignalData::outboundModerationState]['text']);
            self::assertSame($reason, $selfConnection[SelfConnectionSignalData::outboundModerationState]['reason']);

            $sessionsItem = $payload->lists[ProfileSessionsBrowserList::LIST][PagePayload::items][0];
            self::assertSame($userId, $sessionsItem[PagePayload::itemKey]);
            $sessionsById = array_column($sessionsItem[PagePayload::slots][ChatDbContext::sessions], null, Session::id);
            self::assertEqualsCanonicalizing([$firstSessionId, $secondSessionId], array_keys($sessionsById));
            self::assertArrayNotHasKey($foreignSessionId, $sessionsById);
            self::assertSame([
                Session::id => $firstSessionId,
                Session::userId => $userId,
                Session::deviceName => 'First browser',
                Session::browserTimeZone => 'Europe/Berlin',
                Session::createdAt => 1767225600000,
                Session::lastSeenAt => 1767227400000,
                Session::expiresAt => 1767312000000,
                Session::impersonatorUserId => null,
            ], $sessionsById[$firstSessionId]);
            self::assertSame([
                Session::id => $secondSessionId,
                Session::userId => $userId,
                Session::deviceName => 'Second browser',
                Session::browserTimeZone => null,
                Session::createdAt => 1767226000000,
                Session::lastSeenAt => 1767228000000,
                Session::expiresAt => null,
                Session::impersonatorUserId => null,
            ], $sessionsById[$secondSessionId]);

            $connectionsByKey = array_column(
                $sessionsItem[PagePayload::slots][ChatRtContext::connections],
                null,
                SelfConnectionSignalData::acceptKey,
            );
            self::assertEqualsCanonicalizing([self::FIRST, self::SECOND], array_keys($connectionsByKey));
            self::assertArrayNotHasKey(self::FOREIGN_TAB, $connectionsByKey);
            self::assertSame($firstSessionId, $connectionsByKey[self::FIRST][SelfConnectionSignalData::sessionId]);
            self::assertSame(
                Hilos::$rt->connections[self::FIRST]->connectedAt,
                $connectionsByKey[self::FIRST][SelfConnectionSignalData::connectedAt],
            );
            self::assertSame($secondSessionId, $connectionsByKey[self::SECOND][SelfConnectionSignalData::sessionId]);
            self::assertSame(
                Hilos::$rt->connections[self::SECOND]->connectedAt,
                $connectionsByKey[self::SECOND][SelfConnectionSignalData::connectedAt],
            );
            self::assertSame($selfConnection[SelfConnectionSignalData::sessionId], $connectionsByKey[$tab][SelfConnectionSignalData::sessionId]);
        }

        $extraRow = $this->openLiveTab(self::EXTRA_TAB, $userId, $firstToken, $firstSessionId);
        $openedExtra = $this->takeFrames();
        self::assertSame([self::FIRST, self::SECOND], array_keys($openedExtra));
        foreach ([self::FIRST, self::SECOND] as $tab) {
            $connectionsByKey = self::sessionConnectionsByKey($openedExtra[$tab]);
            self::assertEqualsCanonicalizing([self::FIRST, self::EXTRA_TAB, self::SECOND], array_keys($connectionsByKey));
            self::assertSame($firstSessionId, $connectionsByKey[self::EXTRA_TAB][SelfConnectionSignalData::sessionId]);
            self::assertSame($extraRow[Connection::connectedAt], $connectionsByKey[self::EXTRA_TAB][SelfConnectionSignalData::connectedAt]);
        }

        $this->closeLiveTab(self::EXTRA_TAB, $extraRow);
        $closedExtra = $this->takeFrames();
        self::assertSame([self::FIRST, self::SECOND], array_keys($closedExtra));
        foreach ([self::FIRST, self::SECOND] as $tab) {
            $connectionsByKey = self::sessionConnectionsByKey($closedExtra[$tab]);
            self::assertEqualsCanonicalizing([self::FIRST, self::SECOND], array_keys($connectionsByKey));
        }

        Database::sql(
            'UPDATE hilos_session SET browser_time_zone = ?, last_seen_at = ? WHERE id = ?',
            ['Asia/Tokyo', 1767231000000, $secondSessionId],
        );
        $this->hearSessionUpdate(
            $secondSessionId,
            [EntitySession::browser_time_zone => 'Asia/Tokyo', EntitySession::last_seen_at => 1767231000000],
            [EntitySession::browser_time_zone => null, EntitySession::last_seen_at => 1767228000000],
        );
        $updatedSessions = $this->takeFrames();
        self::assertSame([self::FIRST, self::SECOND], array_keys($updatedSessions));
        foreach ([self::FIRST, self::SECOND] as $tab) {
            $sessionsById = self::durableSessionsById($updatedSessions[$tab]);
            self::assertSame('Asia/Tokyo', $sessionsById[$secondSessionId][Session::browserTimeZone]);
            self::assertSame(1767231000000, $sessionsById[$secondSessionId][Session::lastSeenAt]);
        }

        Database::sql('UPDATE hilos_session SET device_name = ? WHERE id = ?', ['Updated foreign', $foreignSessionId]);
        $this->hearSessionUpdate(
            $foreignSessionId,
            [EntitySession::device_name => 'Updated foreign'],
            [EntitySession::device_name => 'Foreign browser'],
        );
        self::assertSame([], $this->takeFrames(), 'Another person\'s session update never reaches open tabs');

        Database::sql('UPDATE hilos_session SET user_id = NULL WHERE id = ?', [$secondSessionId]);
        $this->hearSessionUpdate($secondSessionId, [EntitySession::user_id => null], [EntitySession::user_id => $userId]);
        $afterEnd = $this->takeFrames();
        self::assertSame([self::FIRST, self::SECOND], array_keys($afterEnd));
        foreach ([self::FIRST, self::SECOND] as $tab) {
            self::assertSame([$firstSessionId], array_keys(self::durableSessionsById($afterEnd[$tab])));
        }
    }

    /**
     * A repeat full Sessions answer on a warm owner reads only the sessions collection (zero reads of the warmed
     * profile memory sets), a rename updates both tabs without a SELECT, and leaving releases only the leaving tab.
     */
    public function testSessionsRenameAndWarmRepeatAvoidMemoryReadsAndReleaseOnlyLeavingTab(): void
    {
        $userId = self::person('Alex');
        [$oauthId, $passkeyIdentityId, $credentialId] = self::seedProfileFacts($userId, 'Alex app');
        [$firstSessionId] = $this->connectWithSession(self::FIRST, $userId, 'First browser');
        [$secondSessionId] = $this->connectWithSession(self::SECOND, $userId, 'Second browser');
        $owner = $this->startOwner($userId, ProfileSessionsPage::PAGE);
        $this->subscribe($owner, self::FIRST, ProfileSessionsPage::PAGE);
        $firstInitial = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($firstInitial));

        // The sessions collection is read per subscription because ownedSourceItems() answers null for it;
        // every warmed profile memory set (users, identities, passkeyCredentials, second-factor tables) stays at 0 SELECTs.
        $sessionsOnlySelects = self::selectsOf(static fn () => Hilos::$db->sessions->whereColumnIs(Session::userId, $userId));
        self::assertGreaterThan(0, $sessionsOnlySelects);
        $repeatSelects = self::selectsOf(fn () => $this->subscribe($owner, self::SECOND, ProfileSessionsPage::PAGE));
        self::assertSame($sessionsOnlySelects, $repeatSelects, 'Warm repeat reads only sessions, never warmed profile memory sets');

        $secondInitial = $this->takeFrames();
        self::assertSame([self::SECOND], array_keys($secondInitial));
        $secondPayload = self::sessionsPayload($secondInitial[self::SECOND]);
        self::assertSame('Alex', $secondPayload->data[SelfConnectionBrowserData::DATA][User::name]);
        self::assertSame($secondSessionId, $secondPayload->data[SelfConnectionBrowserData::DATA][SelfConnectionSignalData::sessionId]);
        $secondIdentitySlots = $secondPayload->lists[HilosProfileIdentitiesBrowserList::LIST][PagePayload::items][0][PagePayload::slots];
        self::assertEqualsCanonicalizing(
            [$oauthId, $passkeyIdentityId],
            array_column($secondIdentitySlots[HilosDbContext::identities], Identity::id),
        );
        self::assertSame(
            [$credentialId],
            array_column($secondIdentitySlots[HilosDbContext::passkeyCredentials], PasskeyCredential::id),
        );
        self::assertSame(['Alex app'], array_column($secondPayload->data[ProfileSessionsPage::SECOND_FACTOR_SECTION]['authenticators'], 'label'));
        self::assertEqualsCanonicalizing([$firstSessionId, $secondSessionId], array_keys(self::durableSessionsById($secondInitial[self::SECOND])));

        self::storeName($userId, 'Sasha');
        self::assertSame(0, self::selectsOf(fn () => $this->hearRename($userId, 'Sasha')), 'The fact reads nothing');
        // A rename drops the standing the access gate judges a person by. Those reads are the gate's, not the page's, so they are made here.
        self::assertGreaterThan(0, self::selectsOf(static fn () => AccountStandingResolver::of($userId)));
        self::assertSame(0, self::selectsOf(fn () => $this->endTick()), 'The answers read nothing');

        $renamed = $this->takeFrames();
        self::assertSame([self::FIRST, self::SECOND], array_keys($renamed));
        self::assertSame([$firstSessionId, 'Sasha'], [
            self::selfConnection($renamed[self::FIRST], ProfileSessionsPage::PAGE)[SelfConnectionSignalData::sessionId],
            self::selfConnection($renamed[self::FIRST], ProfileSessionsPage::PAGE)[User::name],
        ]);
        self::assertSame([$secondSessionId, 'Sasha'], [
            self::selfConnection($renamed[self::SECOND], ProfileSessionsPage::PAGE)[SelfConnectionSignalData::sessionId],
            self::selfConnection($renamed[self::SECOND], ProfileSessionsPage::PAGE)[User::name],
        ]);

        $kept = Hilos::$sr->pageSubscription(self::SECOND);
        self::assertNotNull($kept);
        $reads = SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page(self::SECOND), SourceChange::KIND_RT);
        self::assertContains(HilosUpload::RT_COLLECTION, $reads);

        $this->unsubscribe($owner, self::FIRST, ProfileSessionsPage::PAGE);

        self::assertSame($kept, Hilos::$sr->pageSubscription(self::SECOND));
        self::assertSame($reads, SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page(self::SECOND), SourceChange::KIND_RT));
        $this->rename($userId, 'Masha');
        $afterLeave = $this->takeFrames();
        self::assertSame([self::SECOND], array_keys($afterLeave));
        self::assertSame([$userId, 'Masha'], self::personIn($afterLeave[self::SECOND], ProfileSessionsPage::PAGE));
    }

    /** Signing in, changing the account and signing out hand an open Sessions page between owners and release the previous one. */
    public function testSessionsOpenPageFollowsThePersonOfItsTab(): void
    {
        $alex = self::person('Alex');
        $robin = self::person('Robin');
        $sessionId = $this->connect(self::FIRST, null);
        $library = $this->startOwner(null, ProfileSessionsPage::PAGE);
        $ofAlex = $this->startOwner($alex, ProfileSessionsPage::PAGE);
        $ofRobin = $this->startOwner($robin, ProfileSessionsPage::PAGE);
        $this->takeFrames();
        $this->subscribe($library, self::FIRST, ProfileSessionsPage::PAGE);
        $this->assertRefusedGuest(ProfileSessionsPage::PAGE);

        $this->bindFirst($alex);
        $this->handoff($library, $ofAlex, ProfileSessionsPage::PAGE);
        $this->assertSessionsAnsweredBy($alex, 'Alex', $sessionId);
        $this->rename($alex, 'Alexis');
        self::assertSame([$alex, 'Alexis'], self::personIn($this->takeFrames()[self::FIRST], ProfileSessionsPage::PAGE));

        $this->bindFirst($robin);
        $this->handoff($ofAlex, $ofRobin, ProfileSessionsPage::PAGE);
        $this->assertSessionsAnsweredBy($robin, 'Robin', $sessionId);
        $this->rename($alex, 'Alexandra');
        self::assertSame([], $this->takeFrames(), 'The person before is heard no more');
        $this->rename($robin, 'Robyn');
        self::assertSame([$robin, 'Robyn'], self::personIn($this->takeFrames()[self::FIRST], ProfileSessionsPage::PAGE));

        $this->bindFirst(null);
        $this->handoff($ofRobin, $library, ProfileSessionsPage::PAGE);
        $this->assertRefusedGuest(ProfileSessionsPage::PAGE);
        $this->rename($robin, 'Robert');
        self::assertSame([], $this->takeFrames(), 'Nobody is heard after the sign-out');
    }

    /** A folded account's memory refusal fails the entire Sessions response with no DB fallback and no group join. */
    public function testSessionsOwnerMemoryRefusalFailsWholeResponseWithoutDbFallback(): void
    {
        $folded = self::person('Folded');
        $survivor = self::person('Survivor');
        $this->connect(self::FIRST, $folded);
        Database::sql(
            'INSERT INTO hilos_user_merge (user_id, survivor_user_id, merged_at) VALUES (?, ?, ?)',
            [$folded, $survivor, TimeHelper::nowMs()],
        );
        $owner = $this->startOwner($folded, ProfileSessionsPage::PAGE);
        $this->takeFrames();

        $this->subscribe($owner, self::FIRST, ProfileSessionsPage::PAGE);

        $frames = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($frames));
        $refusal = $frames[self::FIRST];
        self::assertInstanceOf(PageSubscriptionErrorSignalData::class, $refusal);
        self::assertSame(
            [ProfileSessionsPage::PAGE, HttpConstants::HTTP_INTERNAL_ERROR, 'internal_error'],
            [$refusal->page, $refusal->httpCode, $refusal->errorCode],
        );
        self::assertSame([], $this->joins);
    }

    /**
     * On Personal Data, a guest is refused at the users library without starting a person agent; a mismatched
     * owner or a closed account (begun erasure or merge) is refused before reading exports or joining groups.
     */
    public function testProfileDataGuestAndClosedOwnersAreRefusedBeforeReadingExportsOrJoiningGroups(): void
    {
        $alex = self::person('Alex');
        $robin = self::person('Robin');
        $erasing = self::person('Erasing');
        $merged = self::person('Merged');
        self::storeReadyExport($alex, self::EXPORT_ORDERED_AT, self::EXPORT_FINISHED_AT, self::EXPORT_EXPIRES_AT, 'alex.zip', 128);
        self::storeReadyExport($erasing, self::EXPORT_ORDERED_AT, self::EXPORT_FINISHED_AT, self::EXPORT_EXPIRES_AT, 'erasing.zip', 256);
        self::storeReadyExport($merged, self::EXPORT_ORDERED_AT, self::EXPORT_FINISHED_AT, self::EXPORT_EXPIRES_AT, 'merged.zip', 512);
        self::startAccountErasure($erasing, self::EXPORT_ORDERED_AT);
        self::markAccountMerged($merged, $alex, self::EXPORT_ORDERED_AT);

        $this->connect(self::FIRST, null);
        $library = $this->startOwner(null, ProfileDataPage::PAGE);
        self::assertSame(HilosAgentType::HILOS_USERS_LIBRARY, $library);
        $this->takeFrames();

        $this->subscribe($library, self::FIRST, ProfileDataPage::PAGE);
        $this->assertRefusedGuest(ProfileDataPage::PAGE);
        self::assertSame([$library], array_keys($this->agents->getAgents()));
        $this->unsubscribe($library, self::FIRST, ProfileDataPage::PAGE);

        $this->bindFirst($alex);
        $ofRobin = $this->startOwner($robin, ProfileDataPage::PAGE);
        $this->takeFrames();
        self::assertSame([], self::cachedDataExportIds());

        $this->subscribe($ofRobin, self::FIRST, ProfileDataPage::PAGE);
        $this->assertRefused(self::FIRST, ProfileDataPage::PAGE, HttpConstants::HTTP_CONFLICT, 'conflict');
        self::assertSame([], self::cachedDataExportIds());
        $this->unsubscribe($ofRobin, self::FIRST, ProfileDataPage::PAGE);

        self::assertTrue(isset(Hilos::$db->users[$erasing]));
        self::assertNotNull(Hilos::$db->accountDeletions->startedOf($erasing));
        $this->bindFirst($erasing);
        $ofErasing = $this->startOwner($erasing, ProfileDataPage::PAGE);
        $this->takeFrames();

        $this->subscribe($ofErasing, self::FIRST, ProfileDataPage::PAGE);
        $this->assertRefused(self::FIRST, ProfileDataPage::PAGE, HttpConstants::HTTP_INTERNAL_ERROR, 'internal_error');
        self::assertSame([], self::cachedDataExportIds());
        $this->unsubscribe($ofErasing, self::FIRST, ProfileDataPage::PAGE);

        self::assertTrue(isset(Hilos::$db->users[$merged]));
        self::assertTrue(isset(Hilos::$db->userMerges[$merged]));
        $this->connect(self::SECOND, $merged);
        $ofMerged = $this->startOwner($merged, ProfileDataPage::PAGE);
        $this->takeFrames();

        $this->subscribe($ofMerged, self::SECOND, ProfileDataPage::PAGE);
        $this->assertRefused(self::SECOND, ProfileDataPage::PAGE, HttpConstants::HTTP_INTERNAL_ERROR, 'internal_error');
        self::assertSame([], self::cachedDataExportIds());
    }

    /**
     * Personal Data answers with common profile sections and only the current person's export state, joins
     * their live export group, fans readiness without reload, and reuses warmed profile memory on re-delivery.
     */
    public function testProfileDataDeliversLiveReadyExportAndReusesWarmedProfileMemory(): void
    {
        $alex = self::person('Alex');
        $robin = self::person('Robin');
        $alexIdentity = self::seedProfileMethods($alex, 'alex-data-id', 'Alex app', 'ALEXCODE', self::EXPORT_ORDERED_AT);
        $robinIdentity = self::seedProfileMethods($robin, 'robin-data-id', 'Robin app', 'ROBINCODE', self::EXPORT_ORDERED_AT);
        self::storeReadyExport($robin, self::EXPORT_ORDERED_AT, self::EXPORT_FINISHED_AT, self::EXPORT_EXPIRES_AT, 'robin.zip', 999);
        $this->connect(self::FIRST, $alex);
        $this->connect(self::SECOND, $robin);
        $ofAlex = $this->startOwner($alex, ProfileDataPage::PAGE);
        $ofRobin = $this->startOwner($robin, ProfileDataPage::PAGE);
        $this->takeFrames();

        $socket = new GroupSocketFixture();
        try {
            $socket->open(self::FIRST);
            $socket->open(self::SECOND);

            $this->subscribe($ofAlex, self::FIRST, ProfileDataPage::PAGE);
            $this->subscribe($ofRobin, self::SECOND, ProfileDataPage::PAGE);
            $frames = $this->takeFrames($socket);
            self::assertSame([self::FIRST, self::SECOND], array_keys($frames));

            $alexPayload = self::profileDataPayload($frames[self::FIRST]);
            self::assertArrayHasKey(DataExportStateProjector::SECTION, $alexPayload->data);
            self::assertNull($alexPayload->data[DataExportStateProjector::SECTION]);
            self::assertSame(Hilos::hasFeature(HilosFeature::PROFILE_PHOTO), $alexPayload->data[ProfileDataPage::PROFILE_PHOTO_SECTION]);
            self::assertSame(['Alex app'], array_column($alexPayload->data[ProfileDataPage::SECOND_FACTOR_SECTION]['authenticators'], 'label'));
            self::assertSame(1, $alexPayload->data[ProfileDataPage::SECOND_FACTOR_SECTION]['backupCodesLeft']);
            self::assertSame([$alexIdentity], self::identityIdsIn($alexPayload));
            self::assertSame([DataExportGroup::forUser($alex)], $this->joins[self::FIRST]);
            self::assertNull($socket->router->groupSubscriptionName(self::FIRST, SecondFactorGroup::NAME));
            self::assertSame(DataExportGroup::forUser($alex), $socket->router->groupSubscriptionName(self::FIRST, DataExportGroup::NAME));
            $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$alex, ProfileDataPage::PAGE, self::FIRST);

            $robinPayload = self::profileDataPayload($frames[self::SECOND]);
            self::assertSame(DataExportState::READY, $robinPayload->data[DataExportStateProjector::SECTION][DataExportStateSignalData::state]);
            self::assertSame(999, $robinPayload->data[DataExportStateProjector::SECTION][DataExportStateSignalData::sizeBytes]);
            self::assertSame([$robinIdentity], self::identityIdsIn($robinPayload));
            self::assertSame(DataExportGroup::forUser($robin), $socket->router->groupSubscriptionName(self::SECOND, DataExportGroup::NAME));

            $alexExportId = self::storePreparingExport($alex, self::EXPORT_ORDERED_AT);
            $this->hearDataExportCreated($alexExportId, $alex, self::EXPORT_ORDERED_AT);
            self::assertSame(DataExportState::PREPARING, Hilos::$db->dataExports->ofUser($alex)?->state);

            self::finishExportInDatabase($alexExportId, self::EXPORT_FINISHED_AT, self::EXPORT_EXPIRES_AT, 'alex.zip', 4321);
            $this->hearDataExportReady($alexExportId, self::EXPORT_FINISHED_AT, self::EXPORT_EXPIRES_AT, 'alex.zip', 4321);

            $expectedReady = [
                DataExportStateSignalData::state => DataExportState::READY,
                DataExportStateSignalData::requestedAt => self::EXPORT_ORDERED_AT,
                DataExportStateSignalData::finishedAt => self::EXPORT_FINISHED_AT,
                DataExportStateSignalData::expiresAt => self::EXPORT_EXPIRES_AT,
                DataExportStateSignalData::sizeBytes => 4321,
            ];
            $published = new SignalDTO(
                new SignalSource(HilosAgentType::HILOS_DATA_EXPORT),
                new SignalType(SignalTypeConstants::WS_GROUP),
                new SignalName(HilosSignalConstants::HILOS_DATA_EXPORT_STATE),
                new WebSocketSignalData(data: DataExportStateProjector::stateFor($alex), targetGroup: DataExportGroup::forUser($alex)),
            );
            self::assertSame(
                [self::FIRST],
                array_map(static function (Destination $destination): string {
                    self::assertInstanceOf(WebSocketDestination::class, $destination);

                    return $destination->acceptKey;
                }, $socket->router->localClientDestinations($published)),
            );
            self::assertSame(
                $expectedReady,
                DataExportStateSignalData::fromArray($published->data->data->toArray())->dataExport,
            );

            $oneExportRead = self::selectsOf(static fn () => Hilos::$db->dataExports->ofUser($alex));
            self::assertGreaterThan(0, $oneExportRead);
            $warmSelects = self::selectsOf(fn () => $this->subscribe($ofAlex, self::FIRST, ProfileDataPage::PAGE));
            self::assertSame(
                $oneExportRead,
                $warmSelects,
                'Only the export lookup hits the database; profile sets come from warmed owner memory',
            );
            $warmFrames = $this->takeFrames();
            self::assertSame([self::FIRST], array_keys($warmFrames));
            $warmPayload = self::profileDataPayload($warmFrames[self::FIRST]);
            self::assertSame($expectedReady, $warmPayload->data[DataExportStateProjector::SECTION]);
            self::assertSame(['Alex app'], array_column($warmPayload->data[ProfileDataPage::SECOND_FACTOR_SECTION]['authenticators'], 'label'));
            self::assertSame([$alexIdentity], self::identityIdsIn($warmPayload));
        } finally {
            $socket->close();
        }
    }

    /**
     * Leaving one tab keeps the other's subscription and export interest alive; leaving the last tab drops the
     * worker's export cache before the next open, and changing the session person hands the page to the new owner.
     */
    public function testProfileDataTabReleaseDropsLastCacheAndHandoffFollowsThePerson(): void
    {
        $alex = self::person('Alex');
        $robin = self::person('Robin');
        $alexExportId = self::storePreparingExport($alex, self::EXPORT_ORDERED_AT);
        self::storeReadyExport($robin, self::EXPORT_ORDERED_AT, self::EXPORT_FINISHED_AT, self::EXPORT_EXPIRES_AT, 'robin.zip', 777);
        $this->connect(self::FIRST, $alex);
        $this->connect(self::SECOND, $alex);
        $ofAlex = $this->startOwner($alex, ProfileDataPage::PAGE);
        $ofRobin = $this->startOwner($robin, ProfileDataPage::PAGE);
        $library = $this->startOwner(null, ProfileDataPage::PAGE);
        $this->takeFrames();

        $this->subscribe($ofAlex, self::FIRST, ProfileDataPage::PAGE);
        $this->subscribe($ofAlex, self::SECOND, ProfileDataPage::PAGE);
        $opened = $this->takeFrames();
        self::assertSame([self::FIRST, self::SECOND], array_keys($opened));
        foreach ($opened as $frame) {
            self::assertSame(
                DataExportState::PREPARING,
                self::profileDataPayload($frame)->data[DataExportStateProjector::SECTION][DataExportStateSignalData::state],
            );
        }
        $kept = Hilos::$sr->pageSubscription(self::SECOND);
        self::assertNotNull($kept);
        $secondDbReads = SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page(self::SECOND), SourceChange::KIND_DB);
        self::assertContains(HilosDbContext::dataExports, $secondDbReads);

        $this->unsubscribe($ofAlex, self::FIRST, ProfileDataPage::PAGE);
        self::assertSame($kept, Hilos::$sr->pageSubscription(self::SECOND));
        self::assertSame($secondDbReads, SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page(self::SECOND), SourceChange::KIND_DB));
        self::assertTrue(SourceInterestRegistry::hasConsumers(SourceChange::KIND_DB, HilosDbContext::dataExports));
        self::assertSame([$alexExportId], self::cachedDataExportIds());

        $this->unsubscribe($ofAlex, self::SECOND, ProfileDataPage::PAGE);
        self::assertFalse(SourceInterestRegistry::hasConsumers(SourceChange::KIND_DB, HilosDbContext::dataExports));
        self::assertSame([], self::cachedDataExportIds());

        // Without any subscriber here, another worker finishes the export and no DB_SYNC arrives.
        self::finishExportInDatabase($alexExportId, self::EXPORT_FINISHED_AT, self::EXPORT_EXPIRES_AT, 'alex-fresh.zip', 2048);

        $this->subscribe($ofAlex, self::FIRST, ProfileDataPage::PAGE);
        $reopened = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($reopened));
        self::assertSame(
            DataExportState::READY,
            self::profileDataPayload($reopened[self::FIRST])->data[DataExportStateProjector::SECTION][DataExportStateSignalData::state],
        );
        self::assertSame(
            2048,
            self::profileDataPayload($reopened[self::FIRST])->data[DataExportStateProjector::SECTION][DataExportStateSignalData::sizeBytes],
        );

        $this->bindFirst($robin);
        $this->handoff($ofAlex, $ofRobin, ProfileDataPage::PAGE);
        $handed = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($handed));
        self::assertSame(
            777,
            self::profileDataPayload($handed[self::FIRST])->data[DataExportStateProjector::SECTION][DataExportStateSignalData::sizeBytes],
        );
        self::assertSame([self::FIRST => [DataExportGroup::forUser($robin)]], $this->joins);
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$robin, ProfileDataPage::PAGE, self::FIRST);

        $this->bindFirst(null);
        $this->handoff($ofRobin, $library, ProfileDataPage::PAGE);
        $this->assertRefusedGuest(ProfileDataPage::PAGE);
    }

    /** A frozen person still opens Personal Data at their own agent while ordinary profile pages refuse them. */
    public function testProfileDataStaysOpenWhileFrozen(): void
    {
        $frozen = self::person('Frozen');
        self::storeReadyExport($frozen, self::EXPORT_ORDERED_AT, self::EXPORT_FINISHED_AT, self::EXPORT_EXPIRES_AT, 'frozen.zip', 321);
        self::freezeOnPreviousTerms($frozen, self::EXPORT_ORDERED_AT);
        self::assertTrue(AccountStandingResolver::isFrozen($frozen));
        $this->connect(self::FIRST, $frozen);
        $ofFrozen = $this->startOwner($frozen, ProfileDataPage::PAGE);
        $this->takeFrames();

        $this->subscribe($ofFrozen, self::FIRST, ProfilePage::PAGE);
        $this->assertRefused(self::FIRST, ProfilePage::PAGE, HttpConstants::HTTP_FORBIDDEN, 'account_frozen');
        $this->unsubscribe($ofFrozen, self::FIRST, ProfilePage::PAGE);

        $this->subscribe($ofFrozen, self::FIRST, ProfileDataPage::PAGE);
        $frozenFrames = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($frozenFrames));
        self::assertSame(
            321,
            self::profileDataPayload($frozenFrames[self::FIRST])->data[DataExportStateProjector::SECTION][DataExportStateSignalData::sizeBytes],
        );
        self::assertSame([self::FIRST => [DataExportGroup::forUser($frozen)]], $this->joins);
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$frozen, ProfileDataPage::PAGE, self::FIRST);
    }

    /** Under impersonation, Personal Data answers at the represented person's agent with the represented person's export. */
    public function testProfileDataAnswersForRepresentedPersonUnderImpersonation(): void
    {
        $admin = self::person('Administrator', admin: true);
        $represented = self::person('Represented');
        self::storeReadyExport($admin, self::EXPORT_ORDERED_AT, self::EXPORT_FINISHED_AT, self::EXPORT_EXPIRES_AT, 'admin.zip', 111);
        self::storeReadyExport($represented, self::EXPORT_ORDERED_AT, self::EXPORT_FINISHED_AT, self::EXPORT_EXPIRES_AT, 'represented.zip', 222);
        $this->connect(self::SECOND, $represented, impersonatorUserId: $admin);
        self::assertSame($admin, Takeover::administratorBehind(self::SECOND));
        self::assertSame($represented, Hilos::$browser->resolveActionUserId(self::SECOND));
        $ofAdmin = $this->startOwner($admin, ProfileDataPage::PAGE);
        $ofRepresented = $this->startOwner($represented, ProfileDataPage::PAGE);
        $this->takeFrames();

        $this->subscribe($ofAdmin, self::SECOND, ProfileDataPage::PAGE);
        $this->assertRefused(self::SECOND, ProfileDataPage::PAGE, HttpConstants::HTTP_CONFLICT, 'conflict');
        $this->unsubscribe($ofAdmin, self::SECOND, ProfileDataPage::PAGE);

        $this->subscribe($ofRepresented, self::SECOND, ProfileDataPage::PAGE);
        $representedFrames = $this->takeFrames();
        self::assertSame([self::SECOND], array_keys($representedFrames));
        self::assertSame(
            222,
            self::profileDataPayload($representedFrames[self::SECOND])->data[DataExportStateProjector::SECTION][DataExportStateSignalData::sizeBytes],
        );
        self::assertSame([self::SECOND => [DataExportGroup::forUser($represented)]], $this->joins);
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$represented, ProfileDataPage::PAGE, self::SECOND);
    }

    /**
     * Two active tabs of one owner receive one consistent full Agreements answer after an ordinary
     * acceptance command and its committed DB-sync fact; a leaving subscription and a foreign tab
     * receive nothing, and warm repeats before and after the change read no legal_acceptances rows.
     */
    public function testAgreementsLiveAcceptanceUpdatesActiveTabsAndRebuildsMemoryWithoutRereads(): void
    {
        $userId = self::person('Alex');
        $foreignUserId = self::person('Foreign');
        self::seedLegalAcceptance($userId, LegalDocument::TERMS, '2026-09-27', 1767312000000);
        self::seedLegalAcceptance($userId, LegalDocument::PRIVACY, '2026-09-17', 1767312000000);
        self::seedLegalAcceptance($foreignUserId, LegalDocument::TERMS, '2026-09-17', 1767225600000);

        $this->connect(self::FIRST, $userId);
        $this->connect(self::SECOND, $userId);
        $this->connect(self::EXTRA_TAB, $userId);
        $this->connect(self::FOREIGN_TAB, $foreignUserId);

        $owner = $this->startOwner($userId, ProfileAgreementsPage::PAGE);
        $foreignOwner = $this->startOwner($foreignUserId, ProfileAgreementsPage::PAGE);
        $library = $this->startOwner(null, ProfileAgreementsPage::PAGE);
        $this->takeFrames();

        $this->subscribe($owner, self::FIRST, ProfileAgreementsPage::PAGE);
        $firstInitial = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($firstInitial));
        self::assertSame([], $this->joins);
        $firstPayload = self::agreementsPayload($firstInitial[self::FIRST]);
        $today = LegalStandingResolver::today();
        self::assertSame(
            LegalAgreementsProjector::stateFor($userId, $today)->toArray(),
            $firstPayload->data[LegalAgreementsProjector::SECTION],
        );
        self::assertSame(
            LegalAgreementsProjector::textsFor($userId, $today),
            $firstPayload->data[LegalAgreementsProjector::TEXTS_SECTION],
        );
        self::assertSame('2026-09-27', $firstPayload->data[LegalAgreementsProjector::SECTION]['documents'][0]['held']['revisionId']);
        self::assertSame('2026-10-01', $firstPayload->data[LegalAgreementsProjector::SECTION]['documents'][0]['current']['revisionId']);
        self::assertNotNull($firstPayload->data[LegalAgreementsProjector::TEXTS_SECTION]['documents'][0]['held']);
        self::assertNotEmpty($firstPayload->data[LegalAgreementsProjector::TEXTS_SECTION]['documents'][0]['changes']);

        // Warm owner memory answers a second tab of the same owner with zero database reads.
        self::assertSame(
            0,
            self::selectsOf(fn () => $this->subscribe($owner, self::SECOND, ProfileAgreementsPage::PAGE)),
            'Warm owner serves a second agreements tab without querying legal_acceptances',
        );
        $secondInitial = $this->takeFrames();
        self::assertSame([self::SECOND], array_keys($secondInitial));
        self::assertSame([], $this->joins);
        self::assertSame(
            $firstPayload->data[LegalAgreementsProjector::SECTION],
            self::agreementsPayload($secondInitial[self::SECOND])->data[LegalAgreementsProjector::SECTION],
        );
        self::assertSame(
            $firstPayload->data[LegalAgreementsProjector::TEXTS_SECTION],
            self::agreementsPayload($secondInitial[self::SECOND])->data[LegalAgreementsProjector::TEXTS_SECTION],
        );

        // Subscribe a third tab of the same owner and release it, plus a foreign owner's active tab.
        $this->subscribe($owner, self::EXTRA_TAB, ProfileAgreementsPage::PAGE);
        self::assertSame([self::EXTRA_TAB], array_keys($this->takeFrames()));
        $this->unsubscribe($owner, self::EXTRA_TAB, ProfileAgreementsPage::PAGE);

        $this->subscribe($foreignOwner, self::FOREIGN_TAB, ProfileAgreementsPage::PAGE);
        $foreignInitial = $this->takeFrames();
        self::assertSame([self::FOREIGN_TAB], array_keys($foreignInitial));
        $foreignTerms = self::agreementsPayload($foreignInitial[self::FOREIGN_TAB])
            ->data[LegalAgreementsProjector::SECTION]['documents'][0];
        self::assertSame('2026-09-17', $foreignTerms['held']['revisionId']);

        // Accept the current Terms revision through the ordinary UsersLibraryAgent action.
        $libraryAgent = $this->agents->getAgent($library);
        self::assertInstanceOf(UsersLibraryAgent::class, $libraryAgent);
        ExecutionContext::run(
            new ExecutionFrame(agentId: $library, acceptKey: self::FIRST),
            static fn () => $libraryAgent->onAgentAction(
                self::FIRST,
                HilosSignalConstants::HILOS_LEGAL_ACCEPT,
                new LegalAcceptActionDTO([LegalDocument::TERMS->value => '2026-10-01']),
            ),
        );
        self::assertSame([], $this->takeFrames(), 'Group publication alone emits no page_response on the owner-backed page');

        $accepted = Hilos::$db->legalAcceptances->findOne($userId, LegalDocument::TERMS, '2026-10-01');
        self::assertNotNull($accepted);
        self::assertNotNull($accepted->id);

        // Deliver the committed DB-sync fact to the worker and flush open pages.
        $this->hearLegalAcceptanceCreated(
            $accepted->id,
            $userId,
            LegalDocument::TERMS->value,
            '2026-10-01',
            $accepted->acceptedAt,
        );

        $updated = $this->takeFrames();
        self::assertSame([self::FIRST, self::SECOND], array_keys($updated));
        self::assertSame([], $this->joins);

        $afterToday = LegalStandingResolver::today();
        $expectedState = LegalAgreementsProjector::stateFor($userId, $afterToday)->toArray();
        $expectedTexts = LegalAgreementsProjector::textsFor($userId, $afterToday);
        foreach ([self::FIRST, self::SECOND] as $tab) {
            $payload = self::agreementsPayload($updated[$tab]);
            self::assertSame($expectedState, $payload->data[LegalAgreementsProjector::SECTION]);
            self::assertSame($expectedTexts, $payload->data[LegalAgreementsProjector::TEXTS_SECTION]);
            $termsState = $payload->data[LegalAgreementsProjector::SECTION]['documents'][0];
            $termsTexts = $payload->data[LegalAgreementsProjector::TEXTS_SECTION]['documents'][0];
            self::assertSame('covered', $termsState['standing']);
            self::assertNull($termsState['deadline']);
            self::assertSame('2026-10-01', $termsState['held']['revisionId']);
            self::assertSame($accepted->acceptedAt, $termsState['acceptedAt']);
            self::assertSame(['2026-09-27', '2026-10-01'], array_column($termsState['accepted'], 'revisionId'));
            self::assertNull($termsTexts['held']);
            self::assertSame([], $termsTexts['changes']);
        }

        // After rebuilding owner memory during the live resend, a new answer reads no legal_acceptances rows.
        self::assertSame(
            0,
            self::selectsOf(fn () => $this->subscribe($owner, self::EXTRA_TAB, ProfileAgreementsPage::PAGE)),
            'Rebuilt owner memory answers a follow-up agreements subscription without reading legal_acceptances',
        );
        $followUp = $this->takeFrames();
        self::assertSame([self::EXTRA_TAB], array_keys($followUp));
        self::assertSame($expectedState, self::agreementsPayload($followUp[self::EXTRA_TAB])->data[LegalAgreementsProjector::SECTION]);
        self::assertSame($expectedTexts, self::agreementsPayload($followUp[self::EXTRA_TAB])->data[LegalAgreementsProjector::TEXTS_SECTION]);
        self::assertSame(HilosAgentType::HILOS_USER, Hilos::$sr->pageSubscription(self::FOREIGN_TAB)?->agentType);
        self::assertSame((string)$foreignUserId, Hilos::$sr->pageSubscription(self::FOREIGN_TAB)?->agentIndex);
    }

    /**
     * A guest on Agreements is refused with 401 at the users library, a frozen owner still sees their
     * own agreements (OPEN_WHILE_FROZEN), and switching the tab's account hands over to the next owner's set.
     */
    public function testAgreementsRefusesGuestServesFrozenOwnerAndSwitchesAccountSetOnHandoff(): void
    {
        $frozenUser = self::person('Alex');
        $otherUser = self::person('Robin');
        self::seedLegalAcceptance($frozenUser, LegalDocument::TERMS, '2026-09-17', 1767225600000);
        self::seedLegalAcceptance($otherUser, LegalDocument::TERMS, '2026-10-01', 1767398400000);
        self::seedLegalAcceptance($otherUser, LegalDocument::PRIVACY, '2026-12-22', 1767398400000);

        self::assertSame(LegalSettings::REFUSAL_FREEZE, LegalSettings::refusal());
        self::assertTrue(AccountStandingResolver::isFrozen($frozenUser));
        self::assertFalse(AccountStandingResolver::isFrozen($otherUser));

        $this->connect(self::FIRST, null);
        $library = $this->startOwner(null, ProfileAgreementsPage::PAGE);
        self::assertSame(HilosAgentType::HILOS_USERS_LIBRARY, $library);
        $this->takeFrames();

        $this->subscribe($library, self::FIRST, ProfileAgreementsPage::PAGE);
        $this->assertRefusedGuest(ProfileAgreementsPage::PAGE);
        self::assertSame([$library], array_keys($this->agents->getAgents()));

        $ofFrozen = $this->startOwner($frozenUser, ProfileAgreementsPage::PAGE);
        $ofOther = $this->startOwner($otherUser, ProfileAgreementsPage::PAGE);
        $this->takeFrames();

        // Signing in as a frozen person hands Agreements to their own agent and serves their set.
        $this->bindFirst($frozenUser);
        $this->handoff($library, $ofFrozen, ProfileAgreementsPage::PAGE);
        $frozenFrames = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($frozenFrames));
        self::assertSame([], $this->joins);
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$frozenUser, ProfileAgreementsPage::PAGE);

        $frozenPayload = self::agreementsPayload($frozenFrames[self::FIRST]);
        $frozenDocs = $frozenPayload->data[LegalAgreementsProjector::SECTION]['documents'];
        self::assertSame('lapsed', $frozenDocs[0]['standing']);
        self::assertSame('2026-09-17', $frozenDocs[0]['held']['revisionId']);
        self::assertSame('none', $frozenDocs[1]['standing']);
        self::assertNull($frozenDocs[1]['held']);
        self::assertNotNull($frozenPayload->data[LegalAgreementsProjector::TEXTS_SECTION]['documents'][0]['held']);
        self::assertNotEmpty($frozenPayload->data[LegalAgreementsProjector::TEXTS_SECTION]['documents'][0]['changes']);

        // Switching the same tab to another account hands over to the new owner and isolates the previous set.
        $this->bindFirst($otherUser);
        $this->handoff($ofFrozen, $ofOther, ProfileAgreementsPage::PAGE);
        $otherFrames = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($otherFrames));
        self::assertSame([], $this->joins);
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$otherUser, ProfileAgreementsPage::PAGE);

        $otherPayload = self::agreementsPayload($otherFrames[self::FIRST]);
        $otherDocs = $otherPayload->data[LegalAgreementsProjector::SECTION]['documents'];
        self::assertSame('covered', $otherDocs[0]['standing']);
        self::assertSame('2026-10-01', $otherDocs[0]['held']['revisionId']);
        self::assertSame('covered', $otherDocs[1]['standing']);
        self::assertSame('2026-12-22', $otherDocs[1]['held']['revisionId']);
        self::assertNull($otherPayload->data[LegalAgreementsProjector::TEXTS_SECTION]['documents'][0]['held']);
        self::assertSame([], $otherPayload->data[LegalAgreementsProjector::TEXTS_SECTION]['documents'][0]['changes']);
        self::assertNull($otherPayload->data[LegalAgreementsProjector::TEXTS_SECTION]['documents'][1]['held']);
        self::assertSame([], $otherPayload->data[LegalAgreementsProjector::TEXTS_SECTION]['documents'][1]['changes']);

        // A later acceptance fact for the previous account never reaches the switched tab.
        $this->hearLegalAcceptanceCreated(999999, $frozenUser, LegalDocument::TERMS->value, '2026-10-01', 1767484800000);
        self::assertSame([], $this->takeFrames(), 'The previous account is heard no more after handoff');

        // Signing out hands the page back to the users library and refuses the guest with 401.
        $this->bindFirst(null);
        $this->handoff($ofOther, $library, ProfileAgreementsPage::PAGE);
        $this->assertRefusedGuest(ProfileAgreementsPage::PAGE);
    }

    /** Open notification tabs receive full answers after address and device facts are applied by the worker. */
    public function testNotificationsRefreshAddressesAndPushOnActiveTabsAndReuseWarmMemory(): void
    {
        $page = ProfileNotificationsPage::PAGE;
        $userId = self::person('Alex');
        $foreignUserId = self::person('Robin');
        $this->connect(self::FIRST, $userId);
        $this->connect(self::SECOND, $userId);
        $this->connect(self::FOREIGN_TAB, $foreignUserId);
        $owner = $this->startOwner($userId, $page);
        $foreignOwner = $this->startOwner($foreignUserId, $page);
        $notifications = $this->startAgent(HilosAgentType::HILOS_NOTIFICATIONS_LIBRARY);
        $this->enablePushChannel();

        $unverified = 'unconfirmed@example.test';
        $address = 'alex@example.test';
        $controlAddress = 'robin@example.test';
        $identity = ExecutionContext::run(new ExecutionFrame(agentId: $owner), static function () use ($userId, $unverified): IdentityItem {
            Hilos::$db->identities->createSmsIdentity($userId, '+12025550123');

            return Hilos::$db->identities->createPasswordIdentity($userId, $unverified, 'Local test password');
        });
        $identityId = $identity->id;
        self::assertNotNull($identityId);
        ExecutionContext::run(
            new ExecutionFrame(agentId: $foreignOwner),
            static fn () => Hilos::$db->identities->createMagicLinkIdentity($foreignUserId, $controlAddress),
        );
        $expiredDevice = self::createPushDevice($notifications, $userId, 'https://push.example.test/expired');
        self::assertTrue(ExecutionContext::run(
            new ExecutionFrame(agentId: $owner),
            static fn () => Hilos::$db->pushSubscriptions->actions->markGoneOwned($userId, $expiredDevice, EntityPushSubscription::INITIAL_REVISION),
        ));
        $this->takeFrames();

        $this->subscribe($owner, self::FIRST, $page);
        $first = $this->notificationAnswers(self::FIRST)[self::FIRST];
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$userId, $page);
        self::assertSame(
            new NotificationChannelPreferenceProjector()->sectionData($userId)->toArray(),
            $first->data[ProfileNotificationsPage::NOTIFICATION_SECTION],
        );
        self::assertSame(ProfileSignInPage::PAGE, $first->data[ProfileNotificationsPage::ADDRESS_SECTION][PageCatalogConstants::WIRE_CHILD_PAGE]);
        self::assertArrayHasKey(ProfileNotificationsPage::SECOND_FACTOR_SECTION, $first->data);
        self::assertArrayHasKey(ProfileNotificationsPage::PROFILE_PHOTO_SECTION, $first->data);
        self::assertNotificationAddress($first, MailDeliveryChannel::NAME, false);
        self::assertNotificationAddress($first, PushDeliveryChannel::NAME, false);

        self::assertSame(0, self::selectsOf(fn () => $this->subscribe($owner, self::SECOND, $page)));
        self::assertSame($first->data, $this->notificationAnswers(self::SECOND)[self::SECOND]->data);

        $this->subscribe($foreignOwner, self::FOREIGN_TAB, $page);
        $foreign = $this->notificationAnswers(self::FOREIGN_TAB)[self::FOREIGN_TAB];
        self::assertNotificationAddress($foreign, MailDeliveryChannel::NAME, true, $controlAddress);

        // The rollback fixture feeds the committed facts through the same worker entry as a remote write.
        ExecutionContext::run(new ExecutionFrame(agentId: $owner), static fn () => $identity->markVerified());
        $this->receive(new WorkerDbSyncUpdatedMessageDTO(new DbSyncUpdatedSignalData(
            HilosDbContext::identities,
            (string)$identityId,
            [EntityIdentity::verified => true],
            previous: [EntityIdentity::verified => false],
        )));
        $this->endTick();
        foreach ($this->notificationAnswers(self::FIRST, self::SECOND) as $answer) {
            self::assertNotificationAddress($answer, MailDeliveryChannel::NAME, true, $unverified);
        }

        self::assertSame(1, ExecutionContext::run(
            new ExecutionFrame(agentId: $owner),
            static fn () => Hilos::$db->identities->changeEmail($userId, $unverified, $address),
        ));
        $this->receive(new WorkerDbSyncUpdatedMessageDTO(new DbSyncUpdatedSignalData(
            HilosDbContext::identities,
            (string)$identityId,
            [EntityIdentity::identifier => $address],
            previous: [EntityIdentity::identifier => $unverified],
        )));
        $this->endTick();
        foreach ($this->notificationAnswers(self::FIRST, self::SECOND) as $answer) {
            self::assertNotificationAddress($answer, MailDeliveryChannel::NAME, true, $address);
        }

        $endpoint = 'https://push.example.test/active';
        $device = self::createPushDevice($notifications, $userId, $endpoint);
        $this->receive(new WorkerDbSyncCreatedMessageDTO(new DbSyncCreatedSignalData(
            HilosDbContext::pushSubscriptions, (string)$device, Hilos::$db->pushSubscriptions[$device]->toArray(),
        )));
        $this->endTick();
        foreach ($this->notificationAnswers(self::FIRST, self::SECOND) as $answer) {
            self::assertNotificationAddress($answer, PushDeliveryChannel::NAME, true);
        }

        $subscription = Hilos::$db->pushSubscriptions[$device];
        self::assertTrue(ExecutionContext::run(
            new ExecutionFrame(agentId: $owner),
            static fn () => $subscription->actions->renewOwned($userId, $endpoint, $subscription->p256dh, $subscription->auth, 'Test browser'),
        ));
        $this->receive(new WorkerDbSyncUpdatedMessageDTO(new DbSyncUpdatedSignalData(
            HilosDbContext::pushSubscriptions, (string)$device, [EntityPushSubscription::user_agent => $subscription->userAgent],
        )));
        $this->endTick();
        self::assertSame([], $this->takeFrames(), 'Device metadata leaves the notification address unchanged');

        self::assertTrue(ExecutionContext::run(
            new ExecutionFrame(agentId: $owner),
            static fn () => Hilos::$db->pushSubscriptions->actions->markGoneOwned($userId, $device, $subscription->revision),
        ));
        $this->receive(new WorkerDbSyncUpdatedMessageDTO(new DbSyncUpdatedSignalData(
            HilosDbContext::pushSubscriptions,
            (string)$device,
            [EntityPushSubscription::gone_at => $subscription->goneAt],
            previous: [EntityPushSubscription::gone_at => null],
        )));
        $this->endTick();
        foreach ($this->notificationAnswers(self::FIRST, self::SECOND) as $answer) {
            self::assertNotificationAddress($answer, PushDeliveryChannel::NAME, false);
        }

        $this->unsubscribe($owner, self::SECOND, $page);

        // Both deletions name their owner. Only the remaining tab of that owner gets a full answer for the pass.
        $deletedIdentity = $identity->toArray();
        $deletedDevice = Hilos::$db->pushSubscriptions[$device]->toArray();
        ExecutionContext::run(new ExecutionFrame(agentId: $owner), static function () use ($userId, $identityId, $device): void {
            Hilos::$db->identities->deleteIdentity($userId, $identityId);
            self::assertTrue(Hilos::$db->pushSubscriptions->actions->removeOwned($userId, $device));
        });
        $this->receive(new WorkerDbSyncDeletedMessageDTO(new DbSyncDeletedSignalData(
            HilosDbContext::identities, (string)$identityId, $deletedIdentity,
        )));
        $this->receive(new WorkerDbSyncDeletedMessageDTO(new DbSyncDeletedSignalData(
            HilosDbContext::pushSubscriptions, (string)$device, $deletedDevice,
        )));
        $this->endTick();
        $updated = $this->notificationAnswers(self::FIRST)[self::FIRST];
        self::assertNotificationAddress($updated, MailDeliveryChannel::NAME, false);
        self::assertNotificationAddress($updated, PushDeliveryChannel::NAME, false);

        self::assertSame(0, self::selectsOf(static fn () => Hilos::$browser->resendPageWhole($page, self::FIRST)));
        self::assertSame($updated->data, $this->notificationAnswers(self::FIRST)[self::FIRST]->data);
        self::assertSame(0, self::selectsOf(fn () => $this->subscribe($owner, self::SECOND, $page)));
        self::assertSame($updated->data, $this->notificationAnswers(self::SECOND)[self::SECOND]->data);
    }

    /** The regular channel action answers its caller once, updates both tabs, and leaves a matching full snapshot. */
    public function testNotificationsToggleCorrelatesTheReplyAndUpdatesBothTabsAndTheFullSnapshot(): void
    {
        $page = ProfileNotificationsPage::PAGE;
        $userId = self::person('Alex');
        $this->connect(self::FIRST, $userId);
        $this->connect(self::SECOND, $userId);
        $owner = $this->startOwner($userId, $page);
        $library = $this->startAgent(HilosAgentType::HILOS_NOTIFICATIONS_LIBRARY);
        ExecutionContext::run(
            new ExecutionFrame(agentId: $owner),
            static fn () => Hilos::$db->identities->createMagicLinkIdentity($userId, 'alex@example.test'),
        );
        $this->takeFrames();

        $group = NotificationGroup::forUser($userId);
        foreach ([self::FIRST, self::SECOND] as $tab) {
            $this->subscribe($owner, $tab, $page);
            $first = $this->notificationAnswers($tab)[$tab];
            self::assertTrue(self::notificationChannel($first, MailDeliveryChannel::NAME)[NotificationChannelState::allowed]);
            Hilos::$sr->subscribeToGroup(
                $group, new WebSocketGroupSubscribeSignalDTO($tab, $group), membershipGeneration: Hilos::$rt->connections[$tab]->membershipGeneration,
            );
        }

        $requestId = 'mute-email';
        $toggle = new NotificationChannelPreferenceActionDTO(MailDeliveryChannel::NAME, false);
        $this->deliverNotificationSignal(new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::ACTION),
            new SignalName($toggle->getAction()),
            new WebSocketActionSignalDTO(self::FIRST, $toggle->getAction(), $toggle->toArray(), $requestId),
        ), $library);
        $ask = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(SignalDTO::class, $ask);
        self::assertSame(HilosSignalConstants::HILOS_USER_NOTIFICATION_CHANNEL_SET, $ask->signalName->getName());
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'The library waits for the personal owner');
        $this->deliverNotificationSignal($ask, $owner);

        $changed = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(SignalDTO::class, $changed);
        self::assertSame(NotificationSignalName::PREFERENCES_CHANGED, $changed->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $changed->data);
        self::assertInstanceOf(NotificationPreferencesChangedSignalData::class, $changed->data->data);
        self::assertSame([MailDeliveryChannel::NAME => false], $changed->data->data->channels);
        $recipients = [];
        foreach (Hilos::$sr->localClientCandidates($changed) as $destination) {
            self::assertInstanceOf(WebSocketDestination::class, $destination);
            self::assertSame($group, $destination->group);
            $recipients[] = $destination->acceptKey;
        }
        self::assertSame([self::FIRST, self::SECOND], $recipients);

        $handover = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(SignalDTO::class, $handover);
        self::assertSame(HilosSignalConstants::HILOS_USER_NOTIFICATION_WRITE_DONE, $handover->signalName->getName());
        $this->deliverNotificationSignal($handover, $library);
        $preference = Hilos::$db->notificationPreferences->whereColumnIs(NotificationPreference::userId, $userId)->first();
        self::assertNotNull($preference?->id);
        $this->receive(new WorkerDbSyncCreatedMessageDTO(new DbSyncCreatedSignalData(
            HilosDbContext::notificationPreferences, (string)$preference->id, $preference->toArray(),
        )));
        $this->endTick();
        $reply = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(SignalDTO::class, $reply);
        self::assertSame(SignalConstants::ACTION_SUCCESS, $reply->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $reply->data);
        self::assertSame(self::FIRST, $reply->data->targetAcceptKey);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $reply->data->data);
        self::assertSame([$toggle->getAction(), $requestId], [$reply->data->data->action, $reply->data->data->requestId]);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        Hilos::$browser->resendPageWhole($page, self::SECOND);
        $updated = $this->notificationAnswers(self::SECOND)[self::SECOND];
        self::assertFalse(self::notificationChannel($updated, MailDeliveryChannel::NAME)[NotificationChannelState::allowed]);
    }

    /**
     * Both Devices tabs of a person get each device change as the device list alone, and another person's tab gets none.
     * The channel state travels with a complete answer, so the push address is judged on those.
     */
    public function testDevicesFollowTheOwnerAsListsAndKeepTheChannelStateForFullAnswers(): void
    {
        $page = ProfileDevicesPage::PAGE;
        $userId = self::person('Alex');
        $foreignUserId = self::person('Robin');
        $this->connect(self::FIRST, $userId);
        $this->connect(self::SECOND, $userId);
        $this->connect(self::FOREIGN_TAB, $foreignUserId);
        $owner = $this->startOwner($userId, $page);
        $foreignOwner = $this->startOwner($foreignUserId, $page);
        $notifications = $this->startAgent(HilosAgentType::HILOS_NOTIFICATIONS_LIBRARY);
        $this->enablePushChannel();
        $active = self::createPushDevice($notifications, $userId, 'https://push.example.test/active');
        $expired = self::createPushDevice($notifications, $userId, 'https://push.example.test/expired');
        $foreign = self::createPushDevice($notifications, $foreignUserId, 'https://push.example.test/foreign');
        self::storeDeviceExpiry($expired, self::DEVICE_EXPIRED_AT);
        $this->hearDeviceExpiry($expired, self::DEVICE_EXPIRED_AT);
        $this->takeFrames();

        $this->subscribe($owner, self::FIRST, $page);
        $opened = $this->notificationSectionAnswers($page, self::FIRST)[self::FIRST];
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$userId, $page);
        self::assertSame([$active => null, $expired => self::DEVICE_EXPIRED_AT], self::goneAtByDevice($opened));
        self::assertNotificationAddress($opened, PushDeliveryChannel::NAME, true);

        self::assertSame(0, self::selectsOf(fn () => $this->subscribe($owner, self::SECOND, $page)), 'The second tab is answered from memory');
        $second = $this->notificationSectionAnswers($page, self::SECOND)[self::SECOND];
        self::assertSame([$opened->data, $opened->lists], [$second->data, $second->lists]);

        $this->subscribe($foreignOwner, self::FOREIGN_TAB, $page);
        self::assertSame(
            [$foreign => null],
            self::goneAtByDevice($this->notificationSectionAnswers($page, self::FOREIGN_TAB)[self::FOREIGN_TAB]),
        );

        $deviceSetReads = self::selectsOf(static fn () => Hilos::$db->pushSubscriptions->whereColumnIs(PushSubscription::userId, $userId));
        self::assertGreaterThan(0, $deviceSetReads);

        $added = self::createPushDevice($notifications, $userId, 'https://push.example.test/added');
        self::assertSame($deviceSetReads, self::selectsOf(fn () => $this->hearDeviceCreated($added)), 'A new device rereads the device set alone');
        $this->assertDeviceLists(
            [$active => null, $expired => self::DEVICE_EXPIRED_AT, $added => null],
            self::FIRST, self::SECOND,
        );

        // The fact carries the gone moment and no owner: the worker finds the person by the device row it holds.
        self::storeDeviceExpiry($active, self::DEVICE_EXPIRED_LATER_AT);
        self::assertSame(0, self::selectsOf(
            fn () => $this->hearDeviceExpiry($active, self::DEVICE_EXPIRED_LATER_AT),
        ), 'An expired device rereads nothing');
        $this->assertDeviceLists(
            [$active => self::DEVICE_EXPIRED_LATER_AT, $expired => self::DEVICE_EXPIRED_AT, $added => null],
            self::FIRST, self::SECOND,
        );

        $this->renewDevice($owner, $userId, $expired);
        $this->assertDeviceLists(
            [$active => self::DEVICE_EXPIRED_LATER_AT, $expired => null, $added => null],
            self::FIRST, self::SECOND,
        );

        $removed = self::removeDevice($owner, $userId, $added);
        self::assertSame($deviceSetReads, self::selectsOf(
            fn () => $this->hearDeviceDeleted($added, $removed),
        ), 'A removed device rereads the device set alone');
        $this->assertDeviceLists([$active => self::DEVICE_EXPIRED_LATER_AT, $expired => null], self::FIRST, self::SECOND);
        $this->hearDeviceDeleted($expired, self::removeDevice($owner, $userId, $expired));
        $onlyExpired = [$active => self::DEVICE_EXPIRED_LATER_AT];
        $this->assertDeviceLists($onlyExpired, self::FIRST, self::SECOND);

        self::assertSame(0, self::selectsOf(static fn () => Hilos::$browser->resendPageWhole($page, self::FIRST)), 'A full resend is warm');
        $resent = $this->notificationSectionAnswers($page, self::FIRST)[self::FIRST];
        self::assertSame($onlyExpired, self::goneAtByDevice($resent));
        self::assertNotificationAddress($resent, PushDeliveryChannel::NAME, false);

        $this->unsubscribe($owner, self::SECOND, $page);
        $this->subscribe($owner, self::SECOND, $page);
        $reopened = $this->notificationSectionAnswers($page, self::SECOND)[self::SECOND];
        self::assertSame([$resent->data, $resent->lists], [$reopened->data, $reopened->lists]);

        $this->unsubscribe($owner, self::FIRST, $page);
        $this->renewDevice($owner, $userId, $active);
        $this->assertDeviceLists([$active => null], self::SECOND);

        // The other person's tab stayed silent above while it was listening: a device of its own reaches it, and it alone.
        $foreignAdded = self::createPushDevice($notifications, $foreignUserId, 'https://push.example.test/foreign-added');
        $this->hearDeviceCreated($foreignAdded);
        $this->assertDeviceLists([$foreign => null, $foreignAdded => null], self::FOREIGN_TAB);
    }

    /**
     * Devices refuses a guest at the users library. Signing in, changing the account and signing out hand the open page
     * to the next owner with that person's devices, and a device of the person before reaches the tab no more.
     */
    public function testDevicesOpenPageFollowsThePersonOfItsTab(): void
    {
        $page = ProfileDevicesPage::PAGE;
        $alex = self::person('Alex');
        $robin = self::person('Robin');
        $this->connect(self::FIRST, null);
        $library = $this->startOwner(null, $page);
        self::assertSame(HilosAgentType::HILOS_USERS_LIBRARY, $library);
        $this->takeFrames();
        $this->subscribe($library, self::FIRST, $page);
        $this->assertRefusedGuest($page);
        self::assertSame([$library], array_keys($this->agents->getAgents()));

        $ofAlex = $this->startOwner($alex, $page);
        $ofRobin = $this->startOwner($robin, $page);
        $notifications = $this->startAgent(HilosAgentType::HILOS_NOTIFICATIONS_LIBRARY);
        $alexDevice = self::createPushDevice($notifications, $alex, 'https://push.example.test/alex');
        $robinDevice = self::createPushDevice($notifications, $robin, 'https://push.example.test/robin');

        $this->bindFirst($alex);
        $this->handoff($library, $ofAlex, $page);
        self::assertSame([$alexDevice => null], self::goneAtByDevice($this->notificationSectionAnswers($page, self::FIRST)[self::FIRST]));
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$alex, $page);
        self::storeDeviceExpiry($alexDevice, self::DEVICE_EXPIRED_AT);
        $this->hearDeviceExpiry($alexDevice, self::DEVICE_EXPIRED_AT);
        $this->assertDeviceLists([$alexDevice => self::DEVICE_EXPIRED_AT], self::FIRST);

        $this->bindFirst($robin);
        $this->handoff($ofAlex, $ofRobin, $page);
        self::assertSame([$robinDevice => null], self::goneAtByDevice($this->notificationSectionAnswers($page, self::FIRST)[self::FIRST]));
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$robin, $page);
        $this->renewDevice($ofAlex, $alex, $alexDevice);
        self::assertSame([], $this->takeFrames(), 'The person before is heard no more');
        self::storeDeviceExpiry($robinDevice, self::DEVICE_EXPIRED_LATER_AT);
        $this->hearDeviceExpiry($robinDevice, self::DEVICE_EXPIRED_LATER_AT);
        $this->assertDeviceLists([$robinDevice => self::DEVICE_EXPIRED_LATER_AT], self::FIRST);

        $this->bindFirst(null);
        $this->handoff($ofRobin, $library, $page);
        $this->assertRefusedGuest($page);
        $this->renewDevice($ofRobin, $robin, $robinDevice);
        self::assertSame([], $this->takeFrames(), 'Nobody is heard after the sign-out');
    }

    /** Switches the push channel of the installation on through the settings library. */
    private function enablePushChannel(): void
    {
        $settings = $this->startAgent(HilosAgentType::HILOS_SETTINGS_LIBRARY);
        ExecutionContext::run(new ExecutionFrame(agentId: $settings), static function (): void {
            $key = new PushDeliveryChannel()->enabledSettingKey();
            $setting = Hilos::$db->settings[$key] ?? null;
            if ($setting === null) {
                Hilos::$db->settings->actions->add($key, true, Hilos::$setting->catalog());
            } else {
                $setting->actions->updateValue(true);
            }
        });
    }

    /**
     * @param string $library Notifications library allowed to create the device
     * @param int $userId Owner of the new device
     * @param string $endpoint Device endpoint
     * @return int Persisted device id
     */
    private static function createPushDevice(string $library, int $userId, string $endpoint): int
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: $library),
            static fn () => Hilos::$db->pushSubscriptions->actions->subscribe($userId, $endpoint, 'browser-key', 'browser-auth', null),
        );
        $device = Hilos::$db->pushSubscriptions->readIdentityByEndpoint($endpoint);
        self::assertNotNull($device);

        return $device->subscriptionId;
    }

    /**
     * Delivers the creation of a stored device to the worker and ends its tick.
     *
     * @param int $device Created device id
     */
    private function hearDeviceCreated(int $device): void
    {
        $this->receive(new WorkerDbSyncCreatedMessageDTO(new DbSyncCreatedSignalData(
            HilosDbContext::pushSubscriptions, (string)$device, Hilos::$db->pushSubscriptions[$device]->toArray(),
        )));
        $this->endTick();
    }

    /**
     * @param int $device Device another worker's delivery found gone
     * @param int $goneAt Gone moment in epoch milliseconds
     */
    private static function storeDeviceExpiry(int $device, int $goneAt): void
    {
        Database::sql('UPDATE hilos_push_subscription SET gone_at = ? WHERE id = ?', [$goneAt, $device]);
    }

    /**
     * Delivers the expiry of a device as its writer sends it, with the changed column alone, and ends the worker's tick.
     *
     * @param int $device Expired device id
     * @param int $goneAt Stored gone moment in epoch milliseconds
     */
    private function hearDeviceExpiry(int $device, int $goneAt): void
    {
        $this->receive(new WorkerDbSyncUpdatedMessageDTO(new DbSyncUpdatedSignalData(
            HilosDbContext::pushSubscriptions,
            (string)$device,
            [EntityPushSubscription::gone_at => $goneAt],
            previous: [EntityPushSubscription::gone_at => null],
        )));
        $this->endTick();
    }

    /**
     * Renews an expired device through its owner, delivers the fact to the worker and ends its tick.
     *
     * @param string $owner Personal agent of the device's person
     * @param int $userId Person holding the device
     * @param int $device Expired device id
     */
    private function renewDevice(string $owner, int $userId, int $device): void
    {
        $subscription = Hilos::$db->pushSubscriptions[$device];
        $goneAt = $subscription->goneAt;
        self::assertNotNull($goneAt);
        self::assertTrue(ExecutionContext::run(new ExecutionFrame(agentId: $owner), static fn () => $subscription->actions->renewOwned(
            $userId, $subscription->endpoint, $subscription->p256dh, $subscription->auth, $subscription->userAgent,
        )));
        $this->receive(new WorkerDbSyncUpdatedMessageDTO(new DbSyncUpdatedSignalData(
            HilosDbContext::pushSubscriptions,
            (string)$device,
            [EntityPushSubscription::gone_at => null, EntityPushSubscription::revision => $subscription->revision],
            previous: [EntityPushSubscription::gone_at => $goneAt],
        )));
        $this->endTick();
    }

    /**
     * @param string $owner Personal agent of the device's person
     * @param int $userId Person holding the device
     * @param int $device Device to remove from storage
     * @return array<string, mixed> Its last row, as the deletion fact carries it
     */
    private static function removeDevice(string $owner, int $userId, int $device): array
    {
        $row = Hilos::$db->pushSubscriptions[$device]->toArray();
        self::assertTrue(ExecutionContext::run(
            new ExecutionFrame(agentId: $owner),
            static fn () => Hilos::$db->pushSubscriptions->actions->removeOwned($userId, $device),
        ));

        return $row;
    }

    /**
     * Delivers the deletion of a device to the worker and ends its tick.
     *
     * @param int $device Removed device id
     * @param array<string, mixed> $row Its last row
     */
    private function hearDeviceDeleted(int $device, array $row): void
    {
        $this->receive(new WorkerDbSyncDeletedMessageDTO(new DbSyncDeletedSignalData(HilosDbContext::pushSubscriptions, (string)$device, $row)));
        $this->endTick();
    }

    /**
     * Each named tab, and no other, was sent one frame of the Devices page holding the device list and nothing else of the page.
     *
     * @param array<int, ?int> $goneAt Expected gone moment by device id, in list order
     * @param string ...$tabs Tabs expecting the list, in the order of sending
     */
    private function assertDeviceLists(array $goneAt, string ...$tabs): void
    {
        $frames = $this->takeFrames();
        self::assertSame($tabs, array_keys($frames));
        foreach ($frames as $frame) {
            self::assertInstanceOf(PageResponseSignalData::class, $frame);
            self::assertSame(ProfileDevicesPage::PAGE, $frame->pageKey);
            $payload = PageResponseSignalData::fromArray($frame->toArray())->payload;
            self::assertSame([], $payload->data, 'A device fact re-sends no full answer');
            self::assertSame([ProfileDevicesBrowserList::LIST], array_keys($payload->lists));
            self::assertSame($goneAt, self::goneAtByDevice($payload));
        }
    }

    /**
     * @param PagePayload $payload Restored Devices payload, a full answer or a list update
     * @return array<int, ?int> Gone moment by device id, in list order
     */
    private static function goneAtByDevice(PagePayload $payload): array
    {
        $items = $payload->lists[ProfileDevicesBrowserList::LIST][PagePayload::items];
        self::assertCount(1, $items);
        $devices = $items[0][PagePayload::slots][HilosDbContext::pushSubscriptions];
        foreach ($devices as $device) {
            self::assertSame([
                PushSubscription::id,
                PushSubscription::deviceName,
                PushSubscription::endpointHash,
                PushSubscription::createdAt,
                PushSubscription::goneAt,
            ], array_keys($device));
        }

        return array_column($devices, PushSubscription::goneAt, PushSubscription::id);
    }

    /**
     * @param SignalDTO $signal Browser action or agent handover to route through the worker
     * @param string $expectedAgent Worker agent the ordinary route should name
     */
    private function deliverNotificationSignal(SignalDTO $signal, string $expectedAgent): void
    {
        $destinations = new ChatSignalRouter()->getDestinations($signal);
        self::assertCount(1, $destinations);
        self::assertInstanceOf(AgentDestination::class, $destinations[0]);
        $agentId = $this->agents->buildAgentId($destinations[0]->agentType, $destinations[0]->agentIndex);
        self::assertSame($expectedAgent, $agentId);
        $this->receive(new DaemonAgentMessageDTO($agentId, $signal));
    }

    public function testRevisionHistoryResendsToActiveOwnerTabsAndReusesRebuiltMemory(): void
    {
        $page = ProfileAgreementsHistoryPage::PAGE;
        $userId = self::person('Alex');
        $otherUserId = self::person('Robin');
        $oldMark = ['revisionId' => '2026-09-27', 'acceptedAt' => 1767312000000];
        $otherMark = ['revisionId' => '2026-09-17', 'acceptedAt' => 1767225600000];
        self::seedLegalAcceptance($userId, LegalDocument::TERMS, $oldMark['revisionId'], $oldMark['acceptedAt']);
        self::seedLegalAcceptance($otherUserId, LegalDocument::TERMS, $otherMark['revisionId'], $otherMark['acceptedAt']);

        $this->connect(self::FIRST, $userId);
        $this->connect(self::SECOND, $userId);
        $this->connect(self::EXTRA_TAB, $userId);
        $this->connect(self::FOREIGN_TAB, $otherUserId);
        $owner = $this->startOwner($userId, $page);
        $otherOwner = $this->startOwner($otherUserId, $page);
        $library = $this->startOwner(null, $page);
        $this->takeFrames();

        $this->subscribe($owner, self::FIRST, $page);
        $initial = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($initial));
        self::assertSame([], $this->joins);
        $history = self::revisionHistory($initial[self::FIRST]);
        $catalog = $history[LegalAgreementsProjector::REVISIONS_SECTION];
        self::assertSame(LegalAgreementsProjector::revisions(), $catalog);
        self::assertSame([[$oldMark], []], array_column($history[LegalAgreementsProjector::SECTION]['documents'], 'accepted'));

        self::assertSame(0, self::selectsOf(fn () => $this->subscribe($owner, self::SECOND, $page)));
        $repeat = $this->takeFrames();
        self::assertSame([self::SECOND], array_keys($repeat));
        self::assertSame($history, self::revisionHistory($repeat[self::SECOND]));

        $this->subscribe($owner, self::EXTRA_TAB, $page);
        self::assertSame([self::EXTRA_TAB], array_keys($this->takeFrames()));
        $this->unsubscribe($owner, self::EXTRA_TAB, $page);
        self::assertNull(Hilos::$sr->pageSubscription(self::EXTRA_TAB));
        $this->subscribe($otherOwner, self::FOREIGN_TAB, $page);
        $other = $this->takeFrames();
        self::assertSame([self::FOREIGN_TAB], array_keys($other));
        $otherHistory = self::revisionHistory($other[self::FOREIGN_TAB]);
        self::assertSame($catalog, $otherHistory[LegalAgreementsProjector::REVISIONS_SECTION]);
        self::assertSame([[$otherMark], []], array_column($otherHistory[LegalAgreementsProjector::SECTION]['documents'], 'accepted'));

        $libraryAgent = $this->agents->getAgent($library);
        self::assertInstanceOf(UsersLibraryAgent::class, $libraryAgent);
        ExecutionContext::run(
            new ExecutionFrame(agentId: $library, acceptKey: self::FIRST),
            static fn () => $libraryAgent->onAgentAction(
                self::FIRST,
                HilosSignalConstants::HILOS_LEGAL_ACCEPT,
                new LegalAcceptActionDTO([LegalDocument::TERMS->value => '2026-10-01']),
            ),
        );
        self::assertSame([], $this->takeFrames());
        $accepted = Hilos::$db->legalAcceptances->findOne($userId, LegalDocument::TERMS, '2026-10-01');
        self::assertNotNull($accepted);
        self::assertNotNull($accepted->id);
        $newMark = ['revisionId' => '2026-10-01', 'acceptedAt' => $accepted->acceptedAt];

        // Deliver the committed acceptance to this worker and flush its open pages.
        $this->hearLegalAcceptanceCreated($accepted->id, $userId, LegalDocument::TERMS->value, '2026-10-01', $accepted->acceptedAt);
        $updated = $this->takeFrames();
        self::assertSame([self::FIRST, self::SECOND], array_keys($updated));
        foreach ($updated as $frame) {
            $updatedHistory = self::revisionHistory($frame);
            $documents = $updatedHistory[LegalAgreementsProjector::SECTION]['documents'];
            self::assertSame($catalog, $updatedHistory[LegalAgreementsProjector::REVISIONS_SECTION]);
            self::assertSame([[$oldMark, $newMark], []], array_column($documents, 'accepted'));
            self::assertSame('2026-10-01', $documents[0]['held']['revisionId']);
        }

        self::assertSame(0, self::selectsOf(fn () => $this->subscribe($owner, self::EXTRA_TAB, $page)));
        $reopened = $this->takeFrames();
        self::assertSame([self::EXTRA_TAB], array_keys($reopened));
        self::assertSame(self::revisionHistory($updated[self::FIRST]), self::revisionHistory($reopened[self::EXTRA_TAB]));
    }

    public function testRevisionHistoryFollowsTheSignedInPersonAndStaysOpenWhileFrozen(): void
    {
        $page = ProfileAgreementsHistoryPage::PAGE;
        $frozenUser = self::person('Alex');
        $otherUser = self::person('Robin');
        $frozenMark = ['revisionId' => '2026-09-17', 'acceptedAt' => 1767225600000];
        $termsMark = ['revisionId' => '2026-10-01', 'acceptedAt' => 1767398400000];
        $privacyMark = ['revisionId' => '2026-12-22', 'acceptedAt' => 1767398400000];
        self::seedLegalAcceptance($frozenUser, LegalDocument::TERMS, $frozenMark['revisionId'], $frozenMark['acceptedAt']);
        self::seedLegalAcceptance($otherUser, LegalDocument::TERMS, $termsMark['revisionId'], $termsMark['acceptedAt']);
        self::seedLegalAcceptance($otherUser, LegalDocument::PRIVACY, $privacyMark['revisionId'], $privacyMark['acceptedAt']);
        self::assertTrue(AccountStandingResolver::isFrozen($frozenUser));
        self::assertFalse(AccountStandingResolver::isFrozen($otherUser));

        $this->connect(self::FIRST, null);
        $library = $this->startOwner(null, $page);
        $this->takeFrames();
        $this->subscribe($library, self::FIRST, $page);
        $this->assertRefusedGuest($page);

        $ofFrozen = $this->startOwner($frozenUser, $page);
        $ofOther = $this->startOwner($otherUser, $page);
        $this->takeFrames();
        $this->bindFirst($frozenUser);
        $this->handoff($library, $ofFrozen, $page);
        $frozen = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($frozen));
        self::assertSame([], $this->joins);
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$frozenUser, $page);
        $frozenHistory = self::revisionHistory($frozen[self::FIRST]);
        $frozenDocuments = $frozenHistory[LegalAgreementsProjector::SECTION]['documents'];
        self::assertSame(['lapsed', 'none'], array_column($frozenDocuments, 'standing'));
        self::assertSame([[$frozenMark], []], array_column($frozenDocuments, 'accepted'));

        $this->bindFirst($otherUser);
        $this->handoff($ofFrozen, $ofOther, $page);
        $other = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($other));
        self::assertSame([], $this->joins);
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$otherUser, $page);
        $otherHistory = self::revisionHistory($other[self::FIRST]);
        $otherDocuments = $otherHistory[LegalAgreementsProjector::SECTION]['documents'];
        self::assertSame([[$termsMark], [$privacyMark]], array_column($otherDocuments, 'accepted'));
        self::assertSame($frozenHistory[LegalAgreementsProjector::REVISIONS_SECTION], $otherHistory[LegalAgreementsProjector::REVISIONS_SECTION]);

        $this->bindFirst(null);
        $this->handoff($ofOther, $library, $page);
        $this->assertRefusedGuest($page);
    }

    /** A revision opens through the new owner even while frozen, with the reply addressed to its requesting tab. */
    public function testRevisionTextFollowsTheNewSessionAndRepliesOnlyToTheRequestingTab(): void
    {
        $request = self::revisionTextRequest(self::FIRST, LegalDocument::TERMS->value, '2026-09-27', 'open-terms-wording');
        [$otherUser, $frozenUser] = $this->handoffRevisionHistory($request);

        $otherAcceptances = self::legalAcceptanceSnapshot($otherUser);
        $this->assertRevisionTextRead($request, $frozenUser, LegalDocument::TERMS, '2026-09-27');
        $this->assertRevisionTextRead(
            self::revisionTextRequest(self::FIRST, LegalDocument::TERMS->value, '2026-09-17', 'open-first-terms'),
            $frozenUser,
            LegalDocument::TERMS,
            '2026-09-17',
        );
        $this->assertRevisionTextRead(
            self::revisionTextRequest(self::SECOND, LegalDocument::PRIVACY->value, '2026-09-17', 'open-first-privacy'),
            $frozenUser,
            LegalDocument::PRIVACY,
            '2026-09-17',
        );
        self::assertSame($otherAcceptances, self::legalAcceptanceSnapshot($otherUser), 'Opening revisions preserves the records of the former owner');
    }

    /** Each refusal goes to its requesting tab, and leaving History releases only that tab's action route. */
    public function testRevisionTextRefusalsFollowTheRequestingTabUntilItLeavesHistory(): void
    {
        $revisionId = '2026-09-27';
        $request = self::revisionTextRequest(self::FIRST, LegalDocument::TERMS->value, $revisionId, 'open-published-terms');
        [$otherUser, $frozenUser, $ofFrozen] = $this->handoffRevisionHistory($request);
        $otherAcceptances = self::legalAcceptanceSnapshot($otherUser);
        $frozenAcceptances = self::legalAcceptanceSnapshot($frozenUser);

        $this->assertRevisionTextRead($request, $frozenUser, LegalDocument::TERMS, $revisionId);
        $this->assertRevisionTextRefused(
            self::revisionTextRequest(self::FIRST, 'unknown-document', $revisionId, 'open-unknown-document'),
            $frozenUser,
            'Unknown legal document',
        );
        $unknownRevision = self::revisionTextRequest(self::SECOND, LegalDocument::PRIVACY->value, $revisionId, 'open-unknown-revision');
        $this->assertRevisionTextRefused($unknownRevision, $frozenUser, 'Unknown legal revision');

        $secondSubscription = Hilos::$sr->pageSubscription(self::SECOND);
        $this->unsubscribe($ofFrozen, self::FIRST, ProfileAgreementsHistoryPage::PAGE);
        self::assertSame([], Hilos::$sr->getDestinations($request));
        self::assertSame($secondSubscription, Hilos::$sr->pageSubscription(self::SECOND));
        self::assertSame($ofFrozen, $this->revisionActionDestination($unknownRevision, $frozenUser));
        self::assertSame($otherAcceptances, self::legalAcceptanceSnapshot($otherUser));
        self::assertSame($frozenAcceptances, self::legalAcceptanceSnapshot($frozenUser));
    }

    /**
     * Opens History on two tabs and transfers the first tab to the frozen person's session.
     *
     * @param SignalDTO $request First tab's action used to check its route before the transfer
     * @return array{int, int, string} Former person, frozen person, and the frozen person's agent id
     */
    private function handoffRevisionHistory(SignalDTO $request): array
    {
        $page = ProfileAgreementsHistoryPage::PAGE;
        $otherUser = self::person('Alex');
        $frozenUser = self::person('Robin');
        $frozenMark = ['revisionId' => '2026-09-17', 'acceptedAt' => 1767225600000];
        self::seedLegalAcceptance($otherUser, LegalDocument::TERMS, '2026-10-01', 1767398400000);
        self::seedLegalAcceptance($otherUser, LegalDocument::PRIVACY, '2026-12-22', 1767398400000);
        self::seedLegalAcceptance($frozenUser, LegalDocument::TERMS, $frozenMark['revisionId'], $frozenMark['acceptedAt']);

        [$otherSession, $otherToken] = $this->connectWithSession(self::FIRST, $otherUser);
        [$frozenSession, $frozenToken] = $this->connectWithSession(self::SECOND, $frozenUser);
        self::assertNotSame($otherSession, $frozenSession);
        self::assertTrue($otherToken !== $frozenToken, 'The tabs start on different session tokens');
        $ofOther = $this->startOwner($otherUser, $page);
        $ofFrozen = $this->startOwner($frozenUser, $page);
        $this->takeFrames();

        $this->subscribe($ofOther, self::FIRST, $page);
        $first = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($first));
        $firstHistory = self::revisionHistory($first[self::FIRST]);
        $this->subscribe($ofFrozen, self::SECOND, $page);
        $second = $this->takeFrames();
        self::assertSame([self::SECOND], array_keys($second));
        $secondHistory = self::revisionHistory($second[self::SECOND]);
        self::assertSame(LegalAgreementsProjector::revisions(), $secondHistory[LegalAgreementsProjector::REVISIONS_SECTION]);
        self::assertSame([[$frozenMark], []], array_column($secondHistory[LegalAgreementsProjector::SECTION]['documents'], 'accepted'));
        self::assertNotSame($firstHistory[LegalAgreementsProjector::SECTION], $secondHistory[LegalAgreementsProjector::SECTION]);
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$frozenUser, $page, self::SECOND);

        self::assertSame($ofOther, $this->revisionActionDestination($request, $otherUser));
        $secondSubscription = Hilos::$sr->pageSubscription(self::SECOND);
        $this->switchFirstSession($frozenSession, $frozenUser, $frozenToken);
        $this->handoff($ofOther, $ofFrozen, $page);
        $handedOff = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($handedOff));
        self::assertSame($secondHistory, self::revisionHistory($handedOff[self::FIRST]));
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$frozenUser, $page);
        self::assertSame($secondSubscription, Hilos::$sr->pageSubscription(self::SECOND));
        foreach ([self::FIRST, self::SECOND] as $tab) {
            self::assertSame($frozenUser, Hilos::$rt->connections[$tab]->userId);
            self::assertSame($frozenSession, Hilos::$rt->connections[$tab]->sessionId);
            self::assertTrue($frozenToken === Hilos::$rt->connections[$tab]->sessionToken, 'Both tabs use the new session token');
        }
        self::assertTrue(AccountStandingResolver::isFrozen($frozenUser));

        return [$otherUser, $frozenUser, $ofFrozen];
    }

    /**
     * @param string $tab Connection opening a revision
     * @param string $document Requested document key
     * @param string $revisionId Requested revision id
     * @param string $requestId Id for the action outcome
     * @return SignalDTO Action as received from the requesting tab
     */
    private static function revisionTextRequest(string $tab, string $document, string $revisionId, string $requestId): SignalDTO
    {
        $action = HilosSignalConstants::HILOS_LEGAL_REVISION_TEXT;

        return new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::ACTION),
            new SignalName($action),
            new WebSocketActionSignalDTO($tab, $action, ['document' => $document, 'revisionId' => $revisionId], $requestId),
        );
    }

    /**
     * @param SignalDTO $request Revision action received from the requesting tab
     * @param int $userId Person whose agent should receive the action
     * @return string Local agent id built from the project router's destination
     */
    private function revisionActionDestination(SignalDTO $request, int $userId): string
    {
        $destinations = Hilos::$sr->getDestinations($request);
        self::assertCount(1, $destinations);
        [$destination] = $destinations;
        self::assertInstanceOf(AgentDestination::class, $destination);
        self::assertSame(HilosAgentType::HILOS_USER, $destination->agentType);
        self::assertSame((string)$userId, $destination->agentIndex);
        $agentId = $this->agents->buildAgentId($destination->agentType, $destination->agentIndex);
        self::assertNotNull($agentId);

        return $agentId;
    }

    /**
     * @param SignalDTO $request Revision text action received from the requesting tab
     * @param int $userId Person whose agent should receive the action
     * @return array<string, list<SignalDTO>> Action outcomes and page responses from the whole queue, by signal name
     */
    private function sendRevisionText(SignalDTO $request, int $userId): array
    {
        $this->receive(new DaemonAgentMessageDTO($this->revisionActionDestination($request, $userId), $request));
        $this->endTick();

        $frames = [
            SignalConstants::ACTION_SUCCESS => [],
            SignalConstants::ACTION_ERROR => [],
            SignalTypeConstants::PAGE_RESPONSE => [],
        ];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            if (array_key_exists($name, $frames)) {
                $frames[$name][] = $signal;
            }
        }

        return $frames;
    }

    /**
     * @param SignalDTO $request Revision text action expected to succeed
     * @param int $userId Person whose history is open
     * @param LegalDocument $document Document whose published text should be returned
     * @param string $revisionId Revision whose published text should be returned
     */
    private function assertRevisionTextRead(SignalDTO $request, int $userId, LegalDocument $document, string $revisionId): void
    {
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $request->data);
        $acceptances = self::legalAcceptanceSnapshot($userId);
        $frames = $this->sendRevisionText($request, $userId);
        self::assertSame([
            SignalConstants::ACTION_SUCCESS => 1,
            SignalConstants::ACTION_ERROR => 0,
            SignalTypeConstants::PAGE_RESPONSE => 0,
        ], array_map(count(...), $frames), 'Opening a revision sends one reply across both tabs');
        self::assertSame($acceptances, self::legalAcceptanceSnapshot($userId), 'Opening a revision preserves the acceptance records');

        [$success] = $frames[SignalConstants::ACTION_SUCCESS];
        $expected = [
            SignalPayloadConstants::FIELD_ACTION => HilosSignalConstants::HILOS_LEGAL_REVISION_TEXT,
            SignalPayloadConstants::FIELD_REQUEST_ID => $request->data->requestId,
            SignalPayloadConstants::FIELD_REPLY => [
                'document' => $document->value,
                'revisionId' => $revisionId,
                'clauses' => LegalWire::clauses(LegalCatalogResolver::compose($document, $revisionId)),
            ],
        ];
        foreach ([$success, SignalDTO::fromArray($success->toArray())] as $frame) {
            self::assertSame(SignalConstants::ACTION_SUCCESS, $frame->signalName->getName());
            self::assertSame(SignalTypeConstants::WS_USER, $frame->signalType->getType());
            self::assertInstanceOf(WebSocketSignalData::class, $frame->data);
            self::assertSame($request->data->acceptKey, $frame->data->targetAcceptKey);
            self::assertNull($frame->data->targetGroup);
            self::assertTrue($frame->data->targetSessionTokenHash === null, 'The reply has no session address');
            self::assertInstanceOf(PageActionSuccessSignalData::class, $frame->data->data);
            self::assertSame($expected, $frame->data->data->toArray());
        }
    }

    /**
     * @param SignalDTO $request Revision text action expected to be refused
     * @param int $userId Person whose history is open
     * @param string $reason Person-facing refusal reason
     */
    private function assertRevisionTextRefused(SignalDTO $request, int $userId, string $reason): void
    {
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $request->data);
        $frames = $this->sendRevisionText($request, $userId);
        self::assertSame([
            SignalConstants::ACTION_SUCCESS => 0,
            SignalConstants::ACTION_ERROR => 1,
            SignalTypeConstants::PAGE_RESPONSE => 0,
        ], array_map(count(...), $frames), 'A refused revision sends one error across both tabs');

        [$error] = $frames[SignalConstants::ACTION_ERROR];
        $expected = [
            SignalPayloadConstants::FIELD_ACTION => $request->data->action,
            'reason' => $reason,
            SignalPayloadConstants::FIELD_REQUEST_ID => $request->data->requestId,
        ];
        foreach ([$error, SignalDTO::fromArray($error->toArray())] as $frame) {
            self::assertSame(SignalConstants::ACTION_ERROR, $frame->signalName->getName());
            self::assertSame(SignalTypeConstants::WS_USER, $frame->signalType->getType());
            self::assertInstanceOf(WebSocketSignalData::class, $frame->data);
            self::assertSame($request->data->acceptKey, $frame->data->targetAcceptKey);
            self::assertNull($frame->data->targetGroup);
            self::assertTrue($frame->data->targetSessionTokenHash === null, 'The refusal has no session address');
            self::assertInstanceOf(PageActionErrorSignalData::class, $frame->data->data);
            self::assertSame($expected, $frame->data->data->toArray());
        }
    }

    /**
     * @param int $userId Person whose acceptances are read
     * @return list<array{?int, string, string, int}> Acceptance rows in projection order
     */
    private static function legalAcceptanceSnapshot(int $userId): array
    {
        $rows = [];
        foreach (Hilos::$db->legalAcceptances->ofUser($userId) as $acceptance) {
            $rows[] = [$acceptance->id, $acceptance->document, $acceptance->revisionId, $acceptance->acceptedAt];
        }

        return $rows;
    }

    /** Compare follows the live history subscription and answers only the tab that chose the revision. */
    public function testRevisionComparisonFollowsTheHistorySubscriptionAcrossSessionHandoff(): void
    {
        $page = ProfileAgreementsHistoryPage::PAGE;
        $alex = self::person('Alex');
        $robin = self::person('Robin');
        $alexMark = ['revisionId' => '2026-10-01', 'acceptedAt' => 1767398400000];
        $robinMark = ['revisionId' => '2026-09-17', 'acceptedAt' => 1767225600000];
        self::seedLegalAcceptance($alex, LegalDocument::TERMS, $alexMark['revisionId'], $alexMark['acceptedAt']);
        self::seedLegalAcceptance($robin, LegalDocument::TERMS, $robinMark['revisionId'], $robinMark['acceptedAt']);
        self::assertTrue(AccountStandingResolver::isFrozen($robin));
        $acceptancesBefore = self::storedRevisionAcceptances($alex, $robin);

        [$alexSession, $alexToken] = $this->connectWithSession(self::FIRST, $alex);
        [$robinSession, $robinToken] = $this->connectWithSession(self::SECOND, $robin);
        self::assertNotSame($alexSession, $robinSession);
        self::assertTrue($alexToken !== $robinToken, 'The tabs start on different session tokens');
        $ofAlex = $this->startOwner($alex, $page);
        $ofRobin = $this->startOwner($robin, $page);
        $this->takeFrames();

        $this->subscribe($ofAlex, self::FIRST, $page);
        $alexHistory = $this->takeRevisionHistory(self::FIRST, $alex);
        $this->subscribe($ofRobin, self::SECOND, $page);
        $robinHistory = $this->takeRevisionHistory(self::SECOND, $robin);
        self::assertSame([[$alexMark], []], array_column($alexHistory[LegalAgreementsProjector::SECTION]['documents'], 'accepted'));
        self::assertSame([[$robinMark], []], array_column($robinHistory[LegalAgreementsProjector::SECTION]['documents'], 'accepted'));
        $catalog = $alexHistory[LegalAgreementsProjector::REVISIONS_SECTION];
        self::assertSame($catalog, $robinHistory[LegalAgreementsProjector::REVISIONS_SECTION]);
        $revisions = array_column($catalog['documents'], 'revisions', 'document');
        self::assertSame(
            ['2026-09-17', '2026-09-27', '2026-10-01'],
            array_slice(array_column($revisions[LegalDocument::TERMS->value], 'revisionId'), 0, 3),
        );
        self::assertSame(
            ['2026-09-17', '2026-10-05'],
            array_slice(array_column($revisions[LegalDocument::PRIVACY->value], 'revisionId'), 0, 2),
        );

        $latestTerms = self::expectedRevisionComparison(LegalDocument::TERMS, '2026-09-27', '2026-10-01', ['standard.availability']);
        $this->assertRevisionComparisonSucceeds(
            self::revisionComparisonRequest(self::FIRST, LegalDocument::TERMS->value, '2026-10-01', 'terms-before-handoff'),
            $alex, $ofAlex, $latestTerms,
        );

        self::assertSame($robinHistory, $this->handoffHistoryForRevisionComparison($ofAlex, $ofRobin, $robinSession, $robin, $robinToken));

        $this->assertRevisionComparisonSucceeds(
            self::revisionComparisonRequest(self::FIRST, LegalDocument::TERMS->value, '2026-10-01', 'terms-after-handoff'),
            $robin, $ofRobin, $latestTerms,
        );
        $this->assertRevisionComparisonSucceeds(
            self::revisionComparisonRequest(self::FIRST, LegalDocument::TERMS->value, '2026-09-27', 'terms-wording'),
            $robin, $ofRobin,
            self::expectedRevisionComparison(LegalDocument::TERMS, '2026-09-17', '2026-09-27', ['standard.retention']),
        );
        $this->assertRevisionComparisonSucceeds(
            self::revisionComparisonRequest(self::SECOND, LegalDocument::PRIVACY->value, '2026-10-05', 'privacy-analytics'),
            $robin, $ofRobin,
            self::expectedRevisionComparison(LegalDocument::PRIVACY, '2026-09-17', '2026-10-05', ['standard.deletion', 'standard.access_log']),
        );

        self::assertSame($acceptancesBefore, self::storedRevisionAcceptances($alex, $robin));
    }

    /** Compare refusals follow the requesting tab, and leaving History releases just that tab's route. */
    public function testRevisionComparisonRefusalsFollowTheTabAndLeavingKeepsTheOtherSubscribed(): void
    {
        $page = ProfileAgreementsHistoryPage::PAGE;
        $alex = self::person('Alex');
        $robin = self::person('Robin');
        $alexMark = ['revisionId' => '2026-10-01', 'acceptedAt' => 1767398400000];
        $robinMark = ['revisionId' => '2026-09-17', 'acceptedAt' => 1767225600000];
        self::seedLegalAcceptance($alex, LegalDocument::TERMS, $alexMark['revisionId'], $alexMark['acceptedAt']);
        self::seedLegalAcceptance($robin, LegalDocument::TERMS, $robinMark['revisionId'], $robinMark['acceptedAt']);
        self::assertTrue(AccountStandingResolver::isFrozen($robin));
        $acceptancesBefore = self::storedRevisionAcceptances($alex, $robin);

        [$alexSession, $alexToken] = $this->connectWithSession(self::FIRST, $alex);
        [$robinSession, $robinToken] = $this->connectWithSession(self::SECOND, $robin);
        self::assertNotSame($alexSession, $robinSession);
        self::assertTrue($alexToken !== $robinToken, 'The tabs start on different session tokens');
        $ofAlex = $this->startOwner($alex, $page);
        $ofRobin = $this->startOwner($robin, $page);
        $this->takeFrames();

        $this->subscribe($ofAlex, self::FIRST, $page);
        $alexHistory = $this->takeRevisionHistory(self::FIRST, $alex);
        $this->subscribe($ofRobin, self::SECOND, $page);
        $robinHistory = $this->takeRevisionHistory(self::SECOND, $robin);
        self::assertSame([[$alexMark], []], array_column($alexHistory[LegalAgreementsProjector::SECTION]['documents'], 'accepted'));
        self::assertSame([[$robinMark], []], array_column($robinHistory[LegalAgreementsProjector::SECTION]['documents'], 'accepted'));
        $catalog = $robinHistory[LegalAgreementsProjector::REVISIONS_SECTION];
        self::assertSame($catalog, $alexHistory[LegalAgreementsProjector::REVISIONS_SECTION]);
        $revisions = array_column($catalog['documents'], 'revisions', 'document');
        self::assertSame(
            ['2026-09-17', '2026-09-27', '2026-10-01'],
            array_slice(array_column($revisions[LegalDocument::TERMS->value], 'revisionId'), 0, 3),
        );
        $privacyRevisions = array_column($revisions[LegalDocument::PRIVACY->value], 'revisionId');
        self::assertSame(['2026-09-17', '2026-10-05'], array_slice($privacyRevisions, 0, 2));
        self::assertNotContains('2026-09-27', $privacyRevisions);

        $this->assertRevisionComparisonSucceeds(
            self::revisionComparisonRequest(self::FIRST, LegalDocument::TERMS->value, '2026-10-01', 'terms-before-leave-handoff'),
            $alex, $ofAlex,
            self::expectedRevisionComparison(LegalDocument::TERMS, '2026-09-27', '2026-10-01', ['standard.availability']),
        );

        self::assertSame($robinHistory, $this->handoffHistoryForRevisionComparison($ofAlex, $ofRobin, $robinSession, $robin, $robinToken));

        $this->assertRevisionComparisonRefused(
            self::revisionComparisonRequest(self::FIRST, LegalDocument::TERMS->value, '2026-09-17', 'terms-first-revision'),
            $robin, $ofRobin, 'The first revision has nothing to compare with',
        );
        $this->assertRevisionComparisonRefused(
            self::revisionComparisonRequest(self::SECOND, LegalDocument::PRIVACY->value, '2026-09-27', 'privacy-unknown-revision'),
            $robin, $ofRobin, 'Unknown legal revision',
        );
        $this->assertRevisionComparisonRefused(
            self::revisionComparisonRequest(self::FIRST, 'unknown', '2026-09-17', 'unknown-document'),
            $robin, $ofRobin, 'Unknown legal document',
        );

        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$robin, $page, self::FIRST);
        $kept = Hilos::$sr->pageSubscription(self::SECOND);
        self::assertNotNull($kept);
        $this->unsubscribe($ofRobin, self::FIRST, $page);
        $this->endTick();
        self::assertSame([], $this->takeFrames());
        self::assertTrue($kept === Hilos::$sr->pageSubscription(self::SECOND), 'The second tab kept its subscription');

        $afterLeaving = self::revisionComparisonRequest(self::FIRST, LegalDocument::TERMS->value, '2026-10-01', 'terms-after-leaving');
        self::assertSame([], Hilos::$sr->getDestinations($afterLeaving));
        self::assertTrue(Hilos::$sr->getNextQueuedSignal() === null, 'Resolving a comparison without a subscription queues no reply');

        $this->assertRevisionComparisonSucceeds(
            self::revisionComparisonRequest(self::SECOND, LegalDocument::PRIVACY->value, '2026-10-05', 'privacy-after-first-leaves'),
            $robin, $ofRobin,
            self::expectedRevisionComparison(LegalDocument::PRIVACY, '2026-09-17', '2026-10-05', ['standard.deletion', 'standard.access_log']),
        );

        self::assertSame($acceptancesBefore, self::storedRevisionAcceptances($alex, $robin));
    }

    /**
     * @param int $firstUserId Person originally signed in on the first tab
     * @param int $secondUserId Person signed in on the second tab
     * @return list<array<string, mixed>> Both people's persisted legal marks in primary key order
     */
    private static function storedRevisionAcceptances(int $firstUserId, int $secondUserId): array
    {
        return Database::sql('SELECT * FROM hilos_legal_acceptance WHERE user_id IN (?, ?) ORDER BY id', [$firstUserId, $secondUserId])->rows();
    }

    /**
     * @param string $tab Connection choosing a revision
     * @param string $document Document key sent by the browser
     * @param string $revisionId Revision selected in the tab
     * @param string $requestId Id for the action outcome
     * @return SignalDTO Action as received from the requesting tab
     */
    private static function revisionComparisonRequest(string $tab, string $document, string $revisionId, string $requestId): SignalDTO
    {
        $action = HilosSignalConstants::HILOS_LEGAL_REVISION_CHANGES;

        return new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::ACTION),
            new SignalName($action),
            new WebSocketActionSignalDTO($tab, $action, ['document' => $document, 'revisionId' => $revisionId], $requestId),
        );
    }

    /**
     * @param LegalDocument $document Document owning the two declared revisions
     * @param string $fromRevisionId Expected predecessor id
     * @param string $toRevisionId Expected selected revision id
     * @param list<string> $clauseKeys Expected changed clauses in wire order
     * @return array<string, mixed> Expected reply drawn from the two declarations and the given clause keys
     */
    private static function expectedRevisionComparison(
        LegalDocument $document, string $fromRevisionId, string $toRevisionId, array $clauseKeys,
    ): array {
        $before = array_column(LegalWire::clauses(LegalCatalogResolver::compose($document, $fromRevisionId)), null, 'clauseKey');
        $after = array_column(LegalWire::clauses(LegalCatalogResolver::compose($document, $toRevisionId)), null, 'clauseKey');
        $sideFields = array_fill_keys(['source', 'statement', 'text', 'direction'], true);
        $changes = [];
        foreach ($clauseKeys as $clauseKey) {
            $changes[] = [
                'clauseKey' => $clauseKey,
                'title' => $after[$clauseKey]['standardStatement'],
                'kind' => 'changed',
                'before' => array_intersect_key($before[$clauseKey], $sideFields),
                'after' => array_intersect_key($after[$clauseKey], $sideFields),
            ];
        }

        return ['document' => $document->value, 'fromRevisionId' => $fromRevisionId, 'toRevisionId' => $toRevisionId, 'changes' => $changes];
    }

    /**
     * @param string $tab Connection awaiting its full History response
     * @param int $userId Person whose agent should hold the subscription
     * @return array<string, mixed> Agreement state and revision catalog from the response
     */
    private function takeRevisionHistory(string $tab, int $userId): array
    {
        $frames = $this->takeFrames();
        self::assertSame([$tab], array_keys($frames));
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$userId, ProfileAgreementsHistoryPage::PAGE, $tab);

        return self::revisionHistory($frames[$tab]);
    }

    /**
     * @param string $previous Agent serving the first tab before the switch
     * @param string $next Agent serving the second tab and taking over the first
     * @param int $sessionId Session both tabs will share
     * @param int $userId Person of that session
     * @param string $token Token of that session
     * @return array<string, mixed> Agreement state and revision catalog from the first tab's new response
     */
    private function handoffHistoryForRevisionComparison(
        string $previous, string $next, int $sessionId, int $userId, #[SensitiveParameter] string $token,
    ): array {
        $secondSubscription = Hilos::$sr->pageSubscription(self::SECOND);
        self::assertNotNull($secondSubscription);
        $this->switchFirstSession($sessionId, $userId, $token);
        $this->handoff($previous, $next, ProfileAgreementsHistoryPage::PAGE);
        $this->endTick();
        $history = $this->takeRevisionHistory(self::FIRST, $userId);
        self::assertTrue($secondSubscription === Hilos::$sr->pageSubscription(self::SECOND), 'The second tab kept its subscription');
        foreach ([self::FIRST, self::SECOND] as $tab) {
            self::assertSame($userId, Hilos::$rt->connections[$tab]->userId);
            self::assertSame($sessionId, Hilos::$rt->connections[$tab]->sessionId);
            self::assertTrue($token === Hilos::$rt->connections[$tab]->sessionToken, 'Both tabs use the new session token');
        }

        return $history;
    }

    /**
     * @param SignalDTO $request Compare action as received from the requesting tab
     * @param int $userId Person whose agent the router must address
     * @param string $owner Id of the expected serving agent
     * @param string $outcomeSignal Name expected for the sole queued reply
     * @return SignalDataInterface Payload restored through the worker-to-daemon wire format
     */
    private function revisionComparisonOutcome(SignalDTO $request, int $userId, string $owner, string $outcomeSignal): SignalDataInterface
    {
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $request->data);
        self::assertSame([], $this->takeFrames(), 'The history answers have already been read');
        $agentId = $this->revisionActionDestination($request, $userId);
        self::assertSame($owner, $agentId);
        $this->receive(new DaemonAgentMessageDTO($agentId, $request));
        $this->endTick();

        $queued = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $queued[] = $signal;
        }
        self::assertSame(
            [$outcomeSignal => 1],
            array_count_values(array_map(static fn (SignalDTO $signal): string => $signal->signalName->getName(), $queued)),
            'The comparison queues a single outcome and no page frame',
        );
        $reply = SignalDTO::fromArray($queued[0]->toArray());
        self::assertSame(SignalTypeConstants::WS_USER, $reply->signalType->getType());
        self::assertSame($outcomeSignal, $reply->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $reply->data);
        self::assertSame($request->data->acceptKey, $reply->data->targetAcceptKey);
        self::assertNull($reply->data->targetGroup);
        self::assertNull($reply->data->targetSessionTokenHash);

        return $reply->data->data;
    }

    /**
     * @param SignalDTO $request Compare action as received from the requesting tab
     * @param int $userId Person whose agent the router must address
     * @param string $owner Id of the expected serving agent
     * @param array<string, mixed> $expectedReply Full expected comparison
     */
    private function assertRevisionComparisonSucceeds(SignalDTO $request, int $userId, string $owner, array $expectedReply): void
    {
        $success = $this->revisionComparisonOutcome($request, $userId, $owner, SignalConstants::ACTION_SUCCESS);
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $request->data);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $success);
        self::assertSame('success', $success->getEnvelopeOutcome());
        self::assertSame($request->data->requestId, $success->getEnvelopeRequestId());
        self::assertSame([
            'action' => HilosSignalConstants::HILOS_LEGAL_REVISION_CHANGES,
            'requestId' => $request->data->requestId,
            'reply' => $expectedReply,
        ], $success->toArray());
    }

    /**
     * @param SignalDTO $request Compare action as received from the requesting tab
     * @param int $userId Person whose agent the router must address
     * @param string $owner Id of the expected serving agent
     * @param string $reason Person-facing refusal reason
     */
    private function assertRevisionComparisonRefused(SignalDTO $request, int $userId, string $owner, string $reason): void
    {
        $error = $this->revisionComparisonOutcome($request, $userId, $owner, SignalConstants::ACTION_ERROR);
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $request->data);
        self::assertInstanceOf(PageActionErrorSignalData::class, $error);
        self::assertSame('fail', $error->getEnvelopeOutcome());
        self::assertSame($request->data->requestId, $error->getEnvelopeRequestId());
        self::assertSame([
            'action' => HilosSignalConstants::HILOS_LEGAL_REVISION_CHANGES,
            'reason' => $reason,
            'requestId' => $request->data->requestId,
        ], $error->toArray());
    }

    /** @param int $userId Person whose confirmed email supplies a sign-in proof method */
    private function createSignInProofIdentity(int $userId): void
    {
        $library = $this->startOwner(null, ProfileSignInPage::PAGE);
        ExecutionContext::run(
            new ExecutionFrame(agentId: $library),
            static fn () => Hilos::$db->identities->createMagicLinkIdentity($userId, 'robin-link@example.test'),
        );
    }

    /** Arranges the stored provider fields under their owner inside the test's rollback scope. */
    private static function configureLinkStartProviders(): void
    {
        $owner = new DemoHilosAgent()->getId();
        TruthSourceRegistry::register(
            HilosDbContext::oauthProviders,
            TruthSourceKeys::all(),
            $owner,
            TruthSourceOperations::of(TruthSourceOperation::Add, TruthSourceOperation::Update),
        );
        ExecutionContext::run(new ExecutionFrame(agentId: $owner), static function (): void {
            foreach ([OAuthProviderPreset::GITHUB->value => true, OAuthProviderPreset::GOOGLE->value => false] as $key => $complete) {
                $provider = Hilos::$db->oauthProviders[$key] ?? Hilos::$db->oauthProviders->actions->add($key);
                $provider->actions->updateClientId('link-start-test-client');
                $provider->actions->writeClientSecret($complete ? 'link-start-test-secret' : null);
            }
        });
    }

    /**
     * @param string $tab Connection subscribing to the sign-in methods page
     * @param int $userId Person signed in on the tab
     * @return array{int, string, string} Session id, token and serving agent id
     */
    private function openSignInTab(string $tab, int $userId): array
    {
        [$sessionId, $token] = $this->connectWithSession($tab, $userId);
        $owner = $this->startOwner($userId, ProfileSignInPage::PAGE);
        $this->subscribe($owner, $tab, ProfileSignInPage::PAGE);
        $frames = $this->takeFrames();
        self::assertSame([$tab], array_keys($frames));
        self::assertTrue($frames[$tab] instanceof PageResponseSignalData, 'The sign-in methods page opened');

        return [$sessionId, $token, $owner];
    }

    /**
     * @param string $previous Agent serving the first tab before the switch
     * @param string $next Agent serving the second tab and taking over the first
     * @param int $sessionId Session both tabs will share
     * @param int $userId Person of that session
     * @param string $token Token of that session
     */
    private function handoffSignInTab(
        string $previous,
        string $next,
        int $sessionId,
        int $userId,
        #[SensitiveParameter] string $token,
    ): void {
        $secondSubscription = Hilos::$sr->pageSubscription(self::SECOND);
        self::assertNotNull($secondSubscription);
        self::assertSame((string)$userId, $secondSubscription->agentIndex);
        $this->switchFirstSession($sessionId, $userId, $token);
        $this->handoff($previous, $next, ProfileSignInPage::PAGE);
        $frames = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($frames));
        self::assertTrue($frames[self::FIRST] instanceof PageResponseSignalData, 'The new owner answered the open page');
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$userId, ProfileSignInPage::PAGE);
        self::assertTrue($secondSubscription === Hilos::$sr->pageSubscription(self::SECOND), 'The second tab kept its subscription');
        foreach ([self::FIRST, self::SECOND] as $tab) {
            $connection = Hilos::$rt->connections[$tab];
            self::assertSame($userId, $connection->userId);
            self::assertSame($sessionId, $connection->sessionId);
            self::assertTrue($token === $connection->sessionToken, 'Both tabs use the new session token');
        }
    }

    /**
     * @param string $owner Agent allowed to record the person's confirmation
     * @param int $userId Person confirming the addition
     * @param string $token Confirmed browser session token
     */
    private static function confirmSignInAddition(string $owner, int $userId, #[SensitiveParameter] string $token): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: $owner), static fn () => Hilos::$db->stepUps->actions->confirm(
            ProtectedModeRuntime::hashSessionToken($token),
            $userId,
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_HOUR * TimeConstants::MS_PER_SECOND,
        ));
    }

    /**
     * @param string $provider Requested OAuth provider
     * @param string $requestId Id for the action outcome
     * @param string $tripId Id for the OAuth authorize frame
     * @return SignalDTO Action as received from the requesting tab
     */
    private static function linkStartRequest(string $provider, string $requestId, string $tripId): SignalDTO
    {
        $action = HilosSignalConstants::HILOS_LINK_OAUTH_START;
        $start = new LinkOAuthStartActionDTO($provider, $tripId, InstallationOrigins::fromEnv()->primaryOrigin());

        return new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::ACTION),
            new SignalName($action),
            new WebSocketActionSignalDTO(self::FIRST, $action, $start->toArray(), $requestId),
        );
    }

    /**
     * @param SignalDTO $request Action received from the requesting tab
     * @return string The only local agent address resolved by the project router
     */
    private function linkStartDestination(SignalDTO $request): string
    {
        $destinations = Hilos::$sr->getDestinations($request);
        self::assertCount(1, $destinations);
        [$destination] = $destinations;
        self::assertInstanceOf(AgentDestination::class, $destination);
        $agentId = $this->agents->buildAgentId($destination->agentType, $destination->agentIndex);
        self::assertNotNull($agentId);

        return $agentId;
    }

    /**
     * @param SignalDTO $request Link-start action received from the requesting tab
     * @param string $owner Agent expected to receive the action
     * @return array<string, list<SignalDataInterface>> All action outcomes and authorize payloads by signal name
     */
    private function sendLinkStart(SignalDTO $request, string $owner): array
    {
        $this->takeFrames();
        $destination = $this->linkStartDestination($request);
        self::assertSame($owner, $destination);
        $this->receive(new DaemonAgentMessageDTO($destination, $request));
        $this->endTick();

        $frames = [
            SignalConstants::ACTION_ERROR => [],
            SignalConstants::ACTION_SUCCESS => [],
            HilosSignalConstants::HILOS_OAUTH_AUTHORIZE => [],
        ];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            if (!array_key_exists($name, $frames)) {
                continue;
            }
            self::assertSame(SignalTypeConstants::WS_USER, $signal->signalType->getType());
            self::assertTrue($signal->data instanceof WebSocketSignalData, 'The reply has a browser envelope');
            self::assertTrue($signal->data->targetAcceptKey === self::FIRST, 'The reply goes only to the requesting tab');
            $frames[$name][] = $signal->data->data;
        }

        return $frames;
    }

    /**
     * @param SignalDTO $request Link-start action expected to be refused
     * @param string $owner Agent expected to receive the action
     * @param string $reason Person-facing refusal reason
     */
    private function assertLinkStartRefused(SignalDTO $request, string $owner, string $reason): void
    {
        $identitiesBefore = self::storedIdentities();
        $frames = $this->sendLinkStart($request, $owner);
        self::assertTrue($identitiesBefore === self::storedIdentities(), "Link start refused with {$reason} preserves stored sign-in identities");
        self::assertSame([
            SignalConstants::ACTION_ERROR => 1,
            SignalConstants::ACTION_SUCCESS => 0,
            HilosSignalConstants::HILOS_OAUTH_AUTHORIZE => 0,
        ], array_map(count(...), $frames));
        [$error] = $frames[SignalConstants::ACTION_ERROR];
        self::assertTrue($request->data instanceof WebSocketActionSignalDTO);
        self::assertTrue($error instanceof PageActionErrorSignalData, 'The refusal has an action error payload');
        self::assertTrue($error->reason === $reason, "Expected link-start refusal: {$reason}");
        self::assertTrue($error->toArray() === [
            'action' => $request->data->action,
            'reason' => $reason,
            'requestId' => $request->data->requestId,
        ], 'The refusal echoes the action and request id');
    }

    /**
     * @param OAuthAuthorizeSignalData $authorize Redirect yielded by the page
     * @param string $token Token of the session the state must open on return
     * @param string $providerKey Provider requested for linking
     * @param int $userId Person who confirmed the link after the handoff
     */
    private static function assertLinkState(
        #[SensitiveParameter] OAuthAuthorizeSignalData $authorize,
        #[SensitiveParameter] string $token,
        string $providerKey,
        int $userId,
    ): void {
        $query = parse_url($authorize->authorizeUrl, PHP_URL_QUERY);
        self::assertTrue(is_string($query), 'The provider link has a query');
        parse_str($query, $params);
        self::assertTrue(is_string($params['state'] ?? null), 'The provider link carries state');
        try {
            $service = ChatOAuthConfig::buildService();
            $mode = $service->verifyState($params['state'], $token, $providerKey, $userId);
            self::assertSame(InstallationOrigins::fromEnv()->primaryOrigin(), $service->readState($params['state'])->openerOrigin);
        } catch (OAuthStateException) {
            self::fail('The provider link state must verify for the new session');
        }
        self::assertTrue($mode === OAuthStateSigner::MODE_LINK, 'The verified state is for linking');
    }

    /** @return list<array<string, mixed>> Persisted identity rows in primary key order, read independently of the ORM */
    private static function storedIdentities(): array
    {
        return Database::sql('SELECT * FROM hilos_identity ORDER BY id')->rows();
    }

    /**
     * The first tab was sent the refusal of a guest and nothing else, and its subscription stays with the users library.
     *
     * @param string $page Page key the guest attempted to open
     */
    private function assertRefusedGuest(string $page = ProfilePage::PAGE): void
    {
        $this->assertRefused(self::FIRST, $page, HttpConstants::HTTP_UNAUTHORIZED, 'unauthorized');
        $this->assertServedBy(HilosAgentType::HILOS_USERS_LIBRARY, null, $page);
    }

    /**
     * @param string $tab Tab that received the refusal
     * @param string $page Page key named by the refusal
     * @param int $httpCode Expected HTTP status code
     * @param string $errorCode Expected wire error code
     */
    private function assertRefused(string $tab, string $page, int $httpCode, string $errorCode): void
    {
        $frames = $this->takeFrames();
        self::assertSame([$tab], array_keys($frames));
        $refusal = $frames[$tab];
        self::assertInstanceOf(PageSubscriptionErrorSignalData::class, $refusal);
        self::assertSame([$page, $httpCode, $errorCode], [$refusal->page, $refusal->httpCode, $refusal->errorCode]);
        self::assertSame([], $this->joins);
    }

    /**
     * The first tab was answered as this person by their own agent, and joined to this person's account-deletion group alone.
     *
     * @param int $userId Person the tab is signed in as
     * @param string $name Their name
     */
    private function assertAnsweredBy(int $userId, string $name): void
    {
        $frames = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($frames));
        self::assertSame([$userId, $name], self::personIn($frames[self::FIRST]));
        self::assertSame([self::FIRST => [AccountDeletionGroup::forUser($userId)]], $this->joins);
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$userId);
    }

    /**
     * The first tab was answered on Sessions by this person's agent without emitting a worker-side group join.
     *
     * @param int $userId Person the tab is signed in as
     * @param string $name Their name
     * @param int $sessionId The tab's current durable session id
     */
    private function assertSessionsAnsweredBy(int $userId, string $name, int $sessionId): void
    {
        $frames = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($frames));
        self::assertSame([$userId, $name], self::personIn($frames[self::FIRST], ProfileSessionsPage::PAGE));
        self::assertSame([$sessionId], array_keys(self::durableSessionsById($frames[self::FIRST])));
        self::assertSame([], $this->joins);
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$userId, ProfileSessionsPage::PAGE);
    }

    /**
     * @param string $agentType Type of the agent the tab's subscription must name
     * @param ?string $agentIndex Its instance, or null for the users library
     * @param string $page Page key the subscription must name
     * @param string $tab Connection whose subscription is checked
     */
    private function assertServedBy(
        string $agentType,
        ?string $agentIndex,
        string $page = ProfilePage::PAGE,
        string $tab = self::FIRST,
    ): void {
        $subscription = Hilos::$sr->pageSubscription($tab);
        self::assertSame(
            [$page, $agentType, $agentIndex],
            [$subscription?->page, $subscription?->agentType, $subscription?->agentIndex],
        );
    }

    /**
     * @param PageResponseSignalData|PageSubscriptionErrorSignalData $frame Frame a tab was sent
     * @return PagePayload Restored payload of a personal-data page answer
     */
    private static function profileDataPayload(PageResponseSignalData|PageSubscriptionErrorSignalData $frame): PagePayload
    {
        self::assertInstanceOf(PageResponseSignalData::class, $frame);
        self::assertSame(ProfileDataPage::PAGE, $frame->pageKey);

        return PageResponseSignalData::fromArray($frame->toArray())->payload;
    }

    /**
     * @param PagePayload $payload Restored page payload carrying the profile identities browser list
     * @return list<int> Identity ids projected for the tab's person
     */
    private static function identityIdsIn(PagePayload $payload): array
    {
        $items = $payload->lists[HilosProfileIdentitiesBrowserList::LIST][PagePayload::items];
        self::assertCount(1, $items);

        return array_map(
            static fn (array $identity): int => (int)$identity[Identity::id],
            $items[0][PagePayload::slots][HilosDbContext::identities],
        );
    }

    /**
     * @param PageResponseSignalData|PageSubscriptionErrorSignalData $frame Frame a tab was sent
     * @param string $page Expected page key
     * @return array{int, string} Person the tab is shown as its own, and their name
     */
    private static function personIn(
        PageResponseSignalData|PageSubscriptionErrorSignalData $frame,
        string $page = ProfilePage::PAGE,
    ): array {
        $connection = self::selfConnection($frame, $page);

        return [$connection[SelfConnectionSignalData::userId], $connection[User::name]];
    }

    /**
     * @param PageResponseSignalData|PageSubscriptionErrorSignalData $frame Frame a tab was sent
     * @param string $page Expected page key
     * @return array<string, mixed> The tab's own connection as the wire carries it
     */
    private static function selfConnection(
        PageResponseSignalData|PageSubscriptionErrorSignalData $frame,
        string $page = ProfilePage::PAGE,
    ): array {
        self::assertInstanceOf(PageResponseSignalData::class, $frame);
        self::assertSame($page, $frame->pageKey);

        return PageResponseSignalData::fromArray($frame->toArray())->payload->data[SelfConnectionBrowserData::DATA];
    }

    /**
     * @param PageResponseSignalData|PageSubscriptionErrorSignalData $frame Frame a tab was sent
     * @return PagePayload Wire-roundtripped payload of a Sessions page response
     */
    private static function sessionsPayload(PageResponseSignalData|PageSubscriptionErrorSignalData $frame): PagePayload
    {
        self::assertInstanceOf(PageResponseSignalData::class, $frame);
        self::assertSame(ProfileSessionsPage::PAGE, $frame->pageKey);

        return PageResponseSignalData::fromArray($frame->toArray())->payload;
    }

    /**
     * @param PageResponseSignalData|PageSubscriptionErrorSignalData $frame Frame a tab was sent
     * @return PagePayload Wire-roundtripped payload of an Agreements page response
     */
    private static function agreementsPayload(PageResponseSignalData|PageSubscriptionErrorSignalData $frame): PagePayload
    {
        self::assertInstanceOf(PageResponseSignalData::class, $frame);
        self::assertSame(ProfileAgreementsPage::PAGE, $frame->pageKey);

        return PageResponseSignalData::fromArray($frame->toArray())->payload;
    }

    /**
     * @param PageResponseSignalData|PageSubscriptionErrorSignalData $frame Frame a tab was sent
     * @return array<string, mixed> Agreement state and revision catalog from a complete History answer
     */
    private static function revisionHistory(PageResponseSignalData|PageSubscriptionErrorSignalData $frame): array
    {
        self::assertInstanceOf(PageResponseSignalData::class, $frame);
        self::assertSame(ProfileAgreementsHistoryPage::PAGE, $frame->pageKey);
        $payload = PageResponseSignalData::fromArray($frame->toArray())->payload;
        self::assertArrayHasKey(PageCatalogConstants::WIRE_PAGE_HEAD_OWNER, $payload->data);
        self::assertArrayHasKey(ProfileAgreementsHistoryPage::SECOND_FACTOR_SECTION, $payload->data);
        self::assertArrayHasKey(HilosProfileIdentitiesBrowserList::LIST, $payload->lists);
        self::assertArrayNotHasKey(LegalAgreementsProjector::TEXTS_SECTION, $payload->data);

        return [
            LegalAgreementsProjector::SECTION => $payload->data[LegalAgreementsProjector::SECTION],
            LegalAgreementsProjector::REVISIONS_SECTION => $payload->data[LegalAgreementsProjector::REVISIONS_SECTION],
        ];
    }

    /**
     * @param PageResponseSignalData|PageSubscriptionErrorSignalData $frame Frame addressed to one tab
     * @param int $userId Person whose sign-in methods the frame carries
     * @param ?array<string, mixed> $commonData Common profile data expected in a full answer
     * @return array<string, mixed> Slots in the person's projected sign-in list item
     */
    private static function signInSlots(
        PageResponseSignalData|PageSubscriptionErrorSignalData $frame,
        int $userId,
        ?array $commonData = null,
    ): array {
        self::assertInstanceOf(PageResponseSignalData::class, $frame);
        self::assertSame(ProfileSignInPage::PAGE, $frame->pageKey);
        $payload = PageResponseSignalData::fromArray($frame->toArray())->payload;
        if ($commonData !== null) {
            self::assertSame($commonData, array_intersect_key($payload->data, $commonData));
            self::assertSame(ProfilePage::PAGE, $payload->data[PageCatalogConstants::WIRE_PAGE_HEAD_OWNER]['page'] ?? null);
        } else {
            self::assertSame([], array_intersect(array_keys($payload->data), [
                ProfileSignInPage::PROFILE_PHOTO_SECTION,
                ProfileSignInPage::SECOND_FACTOR_SECTION,
                PageCatalogConstants::WIRE_PAGE_HEAD_OWNER,
            ]), 'Live list delivery does not include the full profile data');
        }
        $items = $payload->lists[HilosProfileIdentitiesBrowserList::LIST][PagePayload::items];
        self::assertCount(1, $items);
        self::assertSame($userId, $items[0][PagePayload::itemKey]);

        return $items[0][PagePayload::slots];
    }

    /**
     * @param PageResponseSignalData|PageSubscriptionErrorSignalData $frame Frame a tab was sent
     * @return array<int, array<string, mixed>> Durable sessions slot indexed by session id
     */
    private static function durableSessionsById(PageResponseSignalData|PageSubscriptionErrorSignalData $frame): array
    {
        $item = self::sessionsPayload($frame)->lists[ProfileSessionsBrowserList::LIST][PagePayload::items][0];

        return array_column($item[PagePayload::slots][ChatDbContext::sessions], null, Session::id);
    }

    /**
     * @param PageResponseSignalData|PageSubscriptionErrorSignalData $frame Frame a tab was sent
     * @return array<string, array<string, mixed>> Live tabs slot indexed by accept key
     */
    private static function sessionConnectionsByKey(PageResponseSignalData|PageSubscriptionErrorSignalData $frame): array
    {
        $item = self::sessionsPayload($frame)->lists[ProfileSessionsBrowserList::LIST][PagePayload::items][0];

        return array_column($item[PagePayload::slots][ChatRtContext::connections], null, SelfConnectionSignalData::acceptKey);
    }
}
