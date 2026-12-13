<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\AccountDeletion\AccountDeletionSettingsCatalog;
use Hilos\Auth\Library\Command\AuthMessages;
use Hilos\Auth\Library\DTO\LegalAcceptActionDTO;
use Hilos\Auth\Library\DTO\LegalReconsentActionDTO;
use Hilos\Auth\Library\DTO\LegalReconsentPreviewActionDTO;
use Hilos\Auth\Library\DTO\LegalReconsentPreviewReplyDTO;
use Hilos\Auth\Library\DTO\LegalReconsentReplyDTO;
use Hilos\Auth\SecondFactor\SecondFactorSettingsCatalog;
use Hilos\Auth\StepUp\StepUpMessages;
use Hilos\Auth\StepUp\StepUpSettingsCatalog;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Database\Database;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Legal\DTO\LegalAgreementsStateSignalData;
use Hilos\Legal\LegalAgreementsGroup;
use Hilos\Legal\LegalCatalogProviderInterface;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalRevision;
use Hilos\Legal\LegalSettings;
use Hilos\Legal\LegalSettingsCatalog;
use Hilos\Legal\LegalSignificance;
use Hilos\Pages\AbstractHilosProfileAgreementsHistoryPage;
use Hilos\Pages\AbstractHilosProfileAgreementsPage;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use Hilos\Users\AccountStandingChangeSubscriber;
use Hilos\Users\AccountStandingResolver;

/**
 * The "the terms have changed" screen against the real tables: what it shows, the acceptance that
 * lifts a freeze, and the administrator's preview (HIL-500).
 *
 * The catalog carries two substantial revisions of each document: the second terms have been in
 * force since March, the second privacy policy takes effect in 2999. A person who accepted only the
 * first of each is past the terms' deadline and inside the privacy policy's window.
 */
final class LegalReconsentIntegrationTest extends ProfileIntegrationTestCase
{
    /** The deadline the second revision of the terms set, long passed. */
    private const string TERMS_DEADLINE = '2026-03-01';

    /** The deadline the second revision of the privacy policy sets, far ahead. */
    private const string PRIVACY_DEADLINE = '2999-01-01';

    private string $previousAppClass;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousAppClass = Hilos::appClass();
        ReconsentIntegrationHilos::initBrowser();
        Hilos::$setting = new SettingsAccessor(ReconsentIntegrationSettingsCatalog::class);
        SourceChangeBus::subscribe(new AccountStandingChangeSubscriber());
        AccountStandingResolver::forgetAll();
    }

    protected function tearDown(): void
    {
        AccountStandingResolver::forgetAll();
        $this->previousAppClass::initBrowser();
        parent::tearDown();
    }

    public function testTheScreenShowsTheLapsedAndTheWindowDocumentsInDeclarationOrder(): void
    {
        self::accept(self::USER_ID, 'terms', 'terms-1');
        self::accept(self::USER_ID, 'privacy', 'privacy-1');

        $reply = $this->library->onAgentAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LEGAL_RECONSENT, new LegalReconsentActionDTO());

        self::assertInstanceOf(LegalReconsentReplyDTO::class, $reply);
        self::assertSame(LegalSettings::REFUSAL_FREEZE, $reply->refusal);
        self::assertSame(
            [
                ['terms', 'lapsed', self::TERMS_DEADLINE, 'terms-1', 'terms-2'],
                ['privacy', 'window', self::PRIVACY_DEADLINE, 'privacy-1', 'privacy-2'],
            ],
            array_map(
                static fn (array $document): array => [
                    $document['document'],
                    $document['standing'],
                    $document['deadline'],
                    $document['held']['revisionId'],
                    $document['current']['revisionId'],
                ],
                $reply->documents,
            ),
        );
        self::assertSame([], $reply->documents[0]['changes']);
        self::assertNotSame([], $reply->documents[0]['clauses']);
        self::assertArrayHasKey('identifier', $reply->toArray());
    }

    public function testTheScreenNamesAConfirmedEmail(): void
    {
        self::accept(self::USER_ID, 'terms', 'terms-1');
        Database::sqlRun(
            "INSERT INTO `hilos_identity` (`created_at`, `updated_at`, `user_id`, `type`, `identifier`, `verified`) "
            . "VALUES (1735689600000, 1735689600000, ?, 'password', ?, 1)",
            [self::USER_ID, 'confirmed@example.test'],
        );

        $reply = $this->library->onAgentAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LEGAL_RECONSENT, new LegalReconsentActionDTO());

        self::assertInstanceOf(LegalReconsentReplyDTO::class, $reply);
        self::assertSame('confirmed@example.test', $reply->identifier);
    }

    public function testAnUnconfirmedEmailDefersToAConfirmedPhoneNumber(): void
    {
        self::accept(self::USER_ID, 'terms', 'terms-1');
        Database::sqlRun(
            "INSERT INTO `hilos_identity` (`created_at`, `updated_at`, `user_id`, `type`, `identifier`, `verified`) "
            . "VALUES (1735689600000, 1735689600000, ?, 'password', ?, 0)",
            [self::USER_ID, 'unconfirmed@example.test'],
        );
        Database::sqlRun(
            "INSERT INTO `hilos_identity` (`created_at`, `updated_at`, `user_id`, `type`, `identifier`, `verified`) "
            . "VALUES (1735689600000, 1735689600000, ?, 'sms', ?, 1)",
            [self::USER_ID, '+12025550199'],
        );

        $reply = $this->library->onAgentAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LEGAL_RECONSENT, new LegalReconsentActionDTO());

        self::assertInstanceOf(LegalReconsentReplyDTO::class, $reply);
        self::assertSame('+12025550199', $reply->identifier);
    }

    public function testAPersonWithoutConfirmedAddressesHasNullIdentifier(): void
    {
        self::accept(self::USER_ID, 'terms', 'terms-1');

        $reply = $this->library->onAgentAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LEGAL_RECONSENT, new LegalReconsentActionDTO());

        self::assertInstanceOf(LegalReconsentReplyDTO::class, $reply);
        self::assertNull($reply->identifier);
    }

    public function testAnImpersonatedSessionHidesTheAddressWhileStillReturningDocuments(): void
    {
        self::accept(self::USER_ID, 'terms', 'terms-1');
        Database::sqlRun(
            "INSERT INTO `hilos_identity` (`created_at`, `updated_at`, `user_id`, `type`, `identifier`, `verified`) "
            . "VALUES (1735689600000, 1735689600000, ?, 'password', ?, 1)",
            [self::USER_ID, 'person@example.test'],
        );
        Database::sqlRun(
            'UPDATE `hilos_session` SET `impersonator_user_id` = ? WHERE `token` = ?',
            [self::OTHER_USER_ID, self::SESSION_TOKEN],
        );

        $reply = $this->library->onAgentAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LEGAL_RECONSENT, new LegalReconsentActionDTO());

        self::assertInstanceOf(LegalReconsentReplyDTO::class, $reply);
        self::assertNull($reply->identifier);
        self::assertNotSame([], $reply->documents);
    }

    public function testNothingIsShownForACoveredDocumentOrOneNeverAccepted(): void
    {
        self::accept(self::USER_ID, 'terms', 'terms-2');

        $reply = $this->library->onAgentAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LEGAL_RECONSENT, new LegalReconsentActionDTO());

        self::assertInstanceOf(LegalReconsentReplyDTO::class, $reply);
        self::assertSame([], $reply->documents);
    }

    public function testTheScreenNamesTheRemindSetting(): void
    {
        self::accept(self::USER_ID, 'terms', 'terms-1');
        ReconsentIntegrationSettings::$refusal = LegalSettings::REFUSAL_REMIND;
        Hilos::$setting = new ReconsentIntegrationSettings(ReconsentIntegrationSettingsCatalog::class);
        try {
            $reply = $this->library->onAgentAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LEGAL_RECONSENT, new LegalReconsentActionDTO());
        } finally {
            ReconsentIntegrationSettings::$refusal = LegalSettings::REFUSAL_FREEZE;
        }

        self::assertInstanceOf(LegalReconsentReplyDTO::class, $reply);
        self::assertSame(LegalSettings::REFUSAL_REMIND, $reply->refusal);
        self::assertCount(1, $reply->documents);
    }

    public function testAcceptingTheRevisionsInForceLiftsTheFreeze(): void
    {
        self::accept(self::USER_ID, 'terms', 'terms-1');
        self::accept(self::USER_ID, 'privacy', 'privacy-1');
        self::assertTrue(AccountStandingResolver::isFrozen(self::USER_ID));
        $this->drain();

        $this->submit(
            HilosSignalConstants::HILOS_LEGAL_ACCEPT,
            new LegalAcceptActionDTO(['terms' => 'terms-2', 'privacy' => 'privacy-2']),
        );

        self::assertSame(
            ['privacy' => ['privacy-1', 'privacy-2'], 'terms' => ['terms-1', 'terms-2']],
            self::acceptedBy(self::USER_ID),
        );
        $standing = AccountStandingResolver::of(self::USER_ID);
        self::assertFalse($standing->frozen);
        self::assertSame([], $standing->lapsed);
        self::assertSame([], $standing->window);
        self::assertContains(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $this->drain());
    }

    public function testAcceptingAgainWritesNoSecondRecord(): void
    {
        self::accept(self::USER_ID, 'terms', 'terms-1');
        $accept = new LegalAcceptActionDTO(['terms' => 'terms-2']);

        $this->submit(HilosSignalConstants::HILOS_LEGAL_ACCEPT, $accept);
        $this->submit(HilosSignalConstants::HILOS_LEGAL_ACCEPT, $accept);

        self::assertSame(['terms' => ['terms-1', 'terms-2']], self::acceptedBy(self::USER_ID));
    }

    public function testARevisionNoLongerInForceIsRefusedWithoutARecord(): void
    {
        self::accept(self::USER_ID, 'terms', 'terms-1');

        $this->assertRefused(
            AuthMessages::CONSENT_REVISED,
            HilosSignalConstants::HILOS_LEGAL_ACCEPT,
            new LegalAcceptActionDTO(['terms' => 'terms-1', 'privacy' => 'privacy-2']),
        );

        self::assertSame(['terms' => ['terms-1']], self::acceptedBy(self::USER_ID));
    }

    public function testAnEmptySetIsRefused(): void
    {
        $this->assertRefused(
            'Name at least one document to accept',
            HilosSignalConstants::HILOS_LEGAL_ACCEPT,
            new LegalAcceptActionDTO([]),
        );

        self::assertSame([], self::acceptedBy(self::USER_ID));
    }

    public function testAnUndeclaredDocumentIsRefused(): void
    {
        $this->assertRefused(
            'Legal document cookies is not declared in this installation',
            HilosSignalConstants::HILOS_LEGAL_ACCEPT,
            new LegalAcceptActionDTO(['cookies' => 'cookies-1']),
        );

        self::assertSame([], self::acceptedBy(self::USER_ID));
    }

    public function testNobodyAcceptsOnSomebodyElsesBehalf(): void
    {
        self::accept(self::USER_ID, 'terms', 'terms-1');
        Database::sqlRun(
            'UPDATE `hilos_session` SET `impersonator_user_id` = ? WHERE `token` = ?',
            [self::OTHER_USER_ID, self::SESSION_TOKEN],
        );

        $this->assertRefused(
            StepUpMessages::IMPERSONATED,
            HilosSignalConstants::HILOS_LEGAL_ACCEPT,
            new LegalAcceptActionDTO(['terms' => 'terms-2']),
        );

        self::assertSame(['terms' => ['terms-1']], self::acceptedBy(self::USER_ID));
        self::assertTrue(AccountStandingResolver::isFrozen(self::USER_ID));
    }

    public function testThePreviewShowsALapsedAndAWindowRevisionThroughThePreviousHoldersEyes(): void
    {
        $terms = $this->preview('terms');
        $privacy = $this->preview('privacy');

        self::assertSame(['lapsed', self::TERMS_DEADLINE, 'terms-1', 'terms-2'], [
            $terms->standing,
            $terms->deadline,
            $terms->held['revisionId'] ?? null,
            $terms->current['revisionId'],
        ]);
        self::assertSame(['window', self::PRIVACY_DEADLINE, 'privacy-1', 'privacy-2'], [
            $privacy->standing,
            $privacy->deadline,
            $privacy->held['revisionId'] ?? null,
            $privacy->current['revisionId'],
        ]);
        self::assertNotSame([], $terms->clauses);
    }

    public function testThePreviewOfAFirstRevisionHasNothingToCompareAndAnEditorialOneAsksNobody(): void
    {
        ReconsentFirstRevisionHilos::initBrowser();

        $terms = $this->preview('terms');
        $privacy = $this->preview('privacy');

        self::assertNull($terms->standing);
        self::assertNull($terms->deadline);
        self::assertNull($terms->held);
        self::assertSame([], $terms->changes);
        self::assertSame('terms-1', $terms->current['revisionId']);
        self::assertNotSame([], $terms->clauses);
        self::assertSame('covered', $privacy->standing);
        self::assertNull($privacy->deadline);
        self::assertSame('privacy-1', $privacy->held['revisionId'] ?? null);
        self::assertSame('privacy-2', $privacy->current['revisionId']);
    }

    public function testThePreviewRefusesAnUnknownDocument(): void
    {
        $this->expectException(HilosException::class);

        $this->library->onAgentAction(
            self::ANONYMOUS_ACCEPT_KEY,
            HilosSignalConstants::HILOS_LEGAL_RECONSENT_PREVIEW,
            new LegalReconsentPreviewActionDTO('cookies'),
        );
    }

    public function testConsentWireContract(): void
    {
        $this->proveLegalAction(
            WireContract::read('action/hilos_legal_consent.json'),
            self::ANONYMOUS_ACCEPT_KEY,
            self::ANONYMOUS_ACCEPT_KEY,
            prepareRefusal: static fn () => ReconsentUnpublishedWireHilos::initBrowser(new IdentityTestBrowser(null, false)),
        );
    }

    public function testReconsentWireContract(): void
    {
        self::accept(self::USER_ID, 'terms', 'terms-1');
        self::accept(self::USER_ID, 'privacy', 'privacy-1');

        $this->proveLegalAction(
            WireContract::read('action/hilos_legal_reconsent.json'),
            self::ACCEPT_KEY,
            self::ANONYMOUS_ACCEPT_KEY,
        );
    }

    public function testAcceptWireContract(): void
    {
        self::accept(self::USER_ID, 'terms', 'terms-1');
        self::accept(self::USER_ID, 'privacy', 'privacy-1');

        $this->proveLegalAction(
            WireContract::read('action/hilos_legal_accept.json'),
            self::ACCEPT_KEY,
            self::ACCEPT_KEY,
            prepareRefusal: static function (): void {
                self::assertSame(
                    ['privacy' => ['privacy-1', 'privacy-2'], 'terms' => ['terms-1', 'terms-2']],
                    self::acceptedBy(self::USER_ID),
                );
                // A new terms revision was published while the previous terms were on screen.
                ReconsentNewTermsWireHilos::initBrowser(new IdentityTestBrowser(self::USER_ID, false));
            },
        );
        self::assertSame(
            ['privacy' => ['privacy-1', 'privacy-2'], 'terms' => ['terms-1', 'terms-2']],
            self::acceptedBy(self::USER_ID),
        );
    }

    public function testReconsentPreviewWireContract(): void
    {
        $this->proveLegalAction(
            WireContract::read('action/hilos_legal_reconsent_preview.json'),
            self::ANONYMOUS_ACCEPT_KEY,
            self::ANONYMOUS_ACCEPT_KEY,
            prepareRefusal: static fn () => Hilos::initBrowser(new IdentityTestBrowser(null, false)),
        );
    }

    public function testProfileAgreementsWireContract(): void
    {
        $this->prepareAgreementSubscriptions();

        WireContract::read('page/hilos_profile_agreements.json')->prove([
            'held' => fn (WireContractCase $case) => $this->assertAgreementSubscription($case, new ReconsentWirePage($this->library)),
        ]);
    }

    public function testProfileAgreementsHistoryWireContract(): void
    {
        $this->prepareAgreementSubscriptions();

        WireContract::read('page/hilos_profile_agreements_history.json')->prove([
            'held' => fn (WireContractCase $case) => $this->assertAgreementSubscription($case, new ReconsentWireHistoryPage($this->library)),
        ]);
    }

    public function testPublishesAgreementsStateWireContract(): void
    {
        self::accept(self::USER_ID, 'terms', 'terms-1');
        self::accept(self::USER_ID, 'privacy', 'privacy-1');

        WireContract::read('frame/hilos_legal_agreements_state.json')->prove([
            'accepted' => function (WireContractCase $case): void {
                $this->library->legalAcceptanceCommands()->acceptCurrent(self::ACCEPT_KEY, ['terms' => 'terms-2']);

                $signal = $this->takeLegalWireSignal(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE);
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                self::assertSame(LegalAgreementsGroup::forUser(self::USER_ID), $signal->data->targetGroup);
                self::assertInstanceOf(LegalAgreementsStateSignalData::class, $signal->data->data);
                $record = Hilos::$db->legalAcceptances->findOne(self::USER_ID, LegalDocument::TERMS, 'terms-2');
                self::assertNotNull($record);
                self::assertSame($record->acceptedAt, $signal->data->data->documents[0]['acceptedAt']);
                self::assertSame($record->acceptedAt, $signal->data->data->documents[0]['accepted'][1]['acceptedAt']);
                $case->assertSent(WireContractServer::frame($signal));
            },
        ]);
    }

    /**
     * @param WireContract $contract Action request and its two replies
     * @param string $acceptKey Connection that completes the action
     * @param string $refusedAcceptKey Connection that receives the refusal
     * @param ?callable(): void $prepareRefusal Install the state that refuses the same request
     */
    private function proveLegalAction(
        WireContract $contract,
        string $acceptKey,
        string $refusedAcceptKey,
        ?callable $prepareRefusal = null,
    ): void {
        Hilos::$sr = new ReconsentWireRouter();
        ReconsentWireHilos::initBrowser(new IdentityTestBrowser($acceptKey === self::ACCEPT_KEY ? self::USER_ID : null, false));
        $router = new PageSignalRouter(new HilosPageFactory($this->library, ReconsentWireHilos::class), new ActionRouteConfig());
        $request = null;
        $contract->prove([
            'request' => function (WireContractCase $case) use ($router, $acceptKey, &$request): void {
                $request = $case;
                $this->routeLegalWireAction($router, $case, $acceptKey);
            },
            'success' => fn (WireContractCase $case) => $this->assertLegalWireReply($case, $acceptKey, SignalConstants::ACTION_SUCCESS),
            'refused' => function (WireContractCase $case) use ($router, $acceptKey, $refusedAcceptKey, $prepareRefusal, &$request): void {
                self::assertInstanceOf(WireContractCase::class, $request);
                if ($acceptKey !== $refusedAcceptKey) {
                    ReconsentWireHilos::initBrowser(new IdentityTestBrowser(null, false));
                }
                if ($prepareRefusal !== null) {
                    $prepareRefusal();
                }
                $this->routeLegalWireAction($router, $request, $refusedAcceptKey);
                $this->assertLegalWireReply($case, $refusedAcceptKey, SignalConstants::ACTION_ERROR);
            },
        ]);
    }

    /**
     * @param PageSignalRouter $router Production dispatcher at the users library
     * @param WireContractCase $case Raw browser request
     * @param string $acceptKey Connection that sent the request
     */
    private function routeLegalWireAction(PageSignalRouter $router, WireContractCase $case, string $acceptKey): void
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = $acceptKey;
        $client->acceptedActions = array_keys($this->library::AGENT_ACTIONS);
        $client->acceptJson($case->json());

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
        self::assertSame($acceptKey, $signal->data->acceptKey);
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_ACTION], $signal->data->action);
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_REQUEST_ID], $signal->data->requestId);

        $destinations = Hilos::$sr->getDestinations($signal);
        self::assertCount(1, $destinations);
        self::assertInstanceOf(AgentDestination::class, $destinations[0]);
        self::assertSame($this->library->getType(), $destinations[0]->agentType);
        $dto = Hilos::$sr->createAgentActionPayloadDTO($signal->data->action, $signal->data->data, $destinations[0]->agentType);
        self::assertInstanceOf($this->library::AGENT_ACTIONS[$signal->data->action], $dto);
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_DATA], $dto->toArray());
        $router->dispatchAction($signal->data, SignalSource::describe($signal->signalSource));
    }

    /**
     * @param WireContractCase $case Expected acknowledgement
     * @param string $acceptKey Tab that receives the acknowledgement
     * @param string $name Success or error signal
     */
    private function assertLegalWireReply(WireContractCase $case, string $acceptKey, string $name): void
    {
        $signal = $this->takeLegalWireSignal(SignalConstants::ACTION_SUCCESS, SignalConstants::ACTION_ERROR);
        self::assertSame($name, $signal->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame($acceptKey, $signal->data->targetAcceptKey);
        $case->assertSent(WireContractServer::frame($signal));
    }

    private function prepareAgreementSubscriptions(): void
    {
        self::accept(self::USER_ID, 'terms', 'terms-1');
        self::accept(self::USER_ID, 'privacy', 'privacy-2', 1770206400000);
        ReconsentWireHilos::initBrowser(new IdentityTestBrowser(self::USER_ID, false));
        Hilos::$sr = new ReconsentWireRouter();
    }

    /**
     * @param WireContractCase $case Full initial reply, including the profile head
     * @param AbstractPage $page Framework page answering the subscription
     */
    private function assertAgreementSubscription(WireContractCase $case, AbstractPage $page): void
    {
        Hilos::$sr->subscribeToPage($page::PAGE, new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, $page::PAGE));
        ExecutionContext::run(
            new ExecutionFrame(acceptKey: self::ACCEPT_KEY),
            fn () => $page->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([])),
        );

        $signal = $this->takeLegalWireSignal(SignalTypeConstants::PAGE_RESPONSE);
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
        self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
        $case->assertSent(WireContractServer::frame($signal));
    }

    /**
     * @param string ...$names Signals that may answer this request
     * @return SignalDTO The only matching queued signal
     */
    private function takeLegalWireSignal(string ...$names): SignalDTO
    {
        $signals = array_values(array_filter(
            $this->drainSignals(),
            static fn (SignalDTO $signal): bool => in_array($signal->signalName->getName(), $names, true),
        ));
        self::assertCount(1, $signals);

        return $signals[0];
    }

    /**
     * Asks the preview of one document the way the admin page does - from any tab, signed in or not.
     *
     * @param string $document Document previewed
     * @return LegalReconsentPreviewReplyDTO The reply
     * @throws HilosException When the preview is refused
     */
    private function preview(string $document): LegalReconsentPreviewReplyDTO
    {
        $reply = $this->library->onAgentAction(
            self::ANONYMOUS_ACCEPT_KEY,
            HilosSignalConstants::HILOS_LEGAL_RECONSENT_PREVIEW,
            new LegalReconsentPreviewActionDTO($document),
        );
        self::assertInstanceOf(LegalReconsentPreviewReplyDTO::class, $reply);

        return $reply;
    }

    /**
     * Drains the queue and names the signals it held.
     *
     * @return list<string> Signal names in queue order
     */
    private function drain(): array
    {
        $names = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) instanceof SignalDTO) {
            if ($signal->data instanceof WebSocketSignalData) {
                $names[] = $signal->signalName->getName();
            }
        }

        return $names;
    }

    /**
     * @param int $userId Person whose records to read
     * @return array<string, list<string>> Accepted revisions by document, both sorted
     * @throws HilosException When the records cannot be read
     */
    private static function acceptedBy(int $userId): array
    {
        $accepted = [];
        foreach (Hilos::$db->legalAcceptances->ofUser($userId) as $acceptance) {
            $accepted[$acceptance->document][] = $acceptance->revisionId;
        }
        ksort($accepted);
        foreach ($accepted as &$revisionIds) {
            sort($revisionIds);
        }

        return $accepted;
    }

    /**
     * @param int $userId Person accepting
     * @param string $document Document key
     * @param string $revisionId Revision accepted
     * @param int $acceptedAt Acceptance moment in epoch milliseconds
     * @throws HilosException When the insert fails
     */
    private static function accept(int $userId, string $document, string $revisionId, int $acceptedAt = 1767312000000): void
    {
        Database::sqlRun(
            'INSERT INTO `hilos_legal_acceptance` (`user_id`, `document`, `revision_id`, `accepted_at`) VALUES (?, ?, ?, ?)',
            [$userId, $document, $revisionId, $acceptedAt],
        );
    }
}

/** Terms whose second revision has been in force since March; privacy whose second takes effect in 2999. */
final class ReconsentIntegrationCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Fixture declarations */
    public static function revisions(): array
    {
        return [
            'terms' => [
                new LegalRevision(LegalDocument::TERMS, 'terms-1', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
                new LegalRevision(LegalDocument::TERMS, 'terms-2', '2026-02-01', 1, LegalSignificance::SUBSTANTIAL, '2026-03-01', []),
            ],
            'privacy' => [
                new LegalRevision(LegalDocument::PRIVACY, 'privacy-1', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
                new LegalRevision(LegalDocument::PRIVACY, 'privacy-2', '2026-02-01', 1, LegalSignificance::SUBSTANTIAL, '2999-01-01', []),
            ],
        ];
    }
}

/** Terms in their first revision; privacy whose second revision is editorial. */
final class ReconsentFirstRevisionCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Fixture declarations */
    public static function revisions(): array
    {
        return [
            'terms' => [
                new LegalRevision(LegalDocument::TERMS, 'terms-1', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
            ],
            'privacy' => [
                new LegalRevision(LegalDocument::PRIVACY, 'privacy-1', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
                new LegalRevision(LegalDocument::PRIVACY, 'privacy-2', '2026-02-01', 1, LegalSignificance::EDITORIAL, '2026-02-01', []),
            ],
        ];
    }
}

/** Binds the catalog with a lapsed and a window revision. */
abstract class ReconsentIntegrationHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = ReconsentIntegrationCatalog::class;
}

/** Mounts the profile test library and the two real agreement pages. */
abstract class ReconsentWireHilos extends ReconsentIntegrationHilos
{
    public const array AGENTS = [ProfileIntegrationLibrary::AGENT_TYPE => [AgentRegistryKey::WORKER => ProfileIntegrationLibrary::class]];
    public const array PAGES = [
        ReconsentWirePage::PAGE => ReconsentWirePage::class,
        ReconsentWireHistoryPage::PAGE => ReconsentWireHistoryPage::class,
    ];
}

/** Keeps the fixture topology while the active legal catalog changes between requests. */
final class ReconsentWireRouter extends SignalRouter
{
    /** @return class-string<Hilos> Fixture project that serves the agreements contracts */
    protected function hilosClass(): string
    {
        return ReconsentWireHilos::class;
    }
}

final class ReconsentWirePage extends AbstractHilosProfileAgreementsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = ProfileIntegrationLibrary::AGENT_TYPE;
}

final class ReconsentWireHistoryPage extends AbstractHilosProfileAgreementsHistoryPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = ProfileIntegrationLibrary::AGENT_TYPE;
}

/** The registration form cannot read a partially published catalog. */
abstract class ReconsentUnpublishedWireHilos extends ReconsentWireHilos
{
    protected const ?string LEGAL_CATALOG = ReconsentUnpublishedWireCatalog::class;
}

final class ReconsentUnpublishedWireCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Declared terms awaiting their first revision */
    public static function revisions(): array
    {
        return ['terms' => []];
    }
}

abstract class ReconsentNewTermsWireHilos extends ReconsentWireHilos
{
    protected const ?string LEGAL_CATALOG = ReconsentNewTermsWireCatalog::class;
}

final class ReconsentNewTermsWireCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> The same catalog with a newly published terms revision */
    public static function revisions(): array
    {
        $revisions = ReconsentIntegrationCatalog::revisions();
        $revisions['terms'][] = new LegalRevision(
            LegalDocument::TERMS, 'terms-3', '2026-03-01', 1, LegalSignificance::SUBSTANTIAL, '2026-04-01', [],
        );

        return $revisions;
    }
}

/** Binds the catalog with a first and an editorial revision. */
abstract class ReconsentFirstRevisionHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = ReconsentFirstRevisionCatalog::class;
}

/** The profile's settings with the legal ones. */
final class ReconsentIntegrationSettingsCatalog implements CatalogProviderInterface
{
    /**
     * @return array<string, array<string, mixed>> Fixture settings catalog
     */
    public static function getCatalog(): array
    {
        return array_replace(
            StepUpSettingsCatalog::getCatalog(),
            SecondFactorSettingsCatalog::getCatalog(),
            AccountDeletionSettingsCatalog::getCatalog(),
            LegalSettingsCatalog::getCatalog(),
        );
    }
}

/** Settings whose refusal treatment a case switches at the persistence seam. */
final class ReconsentIntegrationSettings extends SettingsAccessor
{
    /** Treatment of a refusal after the deadline the case has set. */
    public static string $refusal = LegalSettings::REFUSAL_FREEZE;

    /**
     * @param string $key Setting key
     * @return mixed The scripted refusal treatment, or the stored value of any other key
     * @throws HilosException When another key cannot be read
     */
    public function effectiveValueFor(string $key): mixed
    {
        return $key === LegalSettings::REFUSAL_KEY ? self::$refusal : parent::effectiveValueFor($key);
    }
}
