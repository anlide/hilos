<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Tests\Integration;

use Demo\HilosWebsite\Core\Daemon\HilosWebsiteWorkerManager;
use Demo\HilosWebsite\Database\Database;
use Demo\HilosWebsite\Hilos;
use Demo\HilosWebsite\Pages\Hilos\ProfileDataPage;
use Demo\HilosWebsite\Pages\Hilos\ProfilePage;
use Demo\HilosWebsite\Pages\Hilos\ProfileSignInPage;
use Hilos\Auth\Library\Command\AuthMessages;
use Hilos\Auth\Library\DTO\LinkOAuthStartActionDTO;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Environment\InstallationOrigins;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\ProfilePersonPagesCase;
use Hilos\Utils\Helpers\TimeHelper;

/** The own-profile pages of Hilos Website are answered by the agent of the person behind the tab, and refused to a guest. */
#[IntegrationTest]
final class ProfilePersonPagesTest extends ProfilePersonPagesCase
{
    /** @return iterable<string, array{class-string<AbstractHilosProfileSectionPage>}> Every profile page this demo serves */
    public static function pages(): iterable
    {
        yield 'root' => [ProfilePage::class];
        yield 'sign in' => [ProfileSignInPage::class];
        yield 'data' => [ProfileDataPage::class];
    }

    /**
     * The site has no sign-in provider: a link start of a person who confirmed the addition reaches their agent, and it refuses the tab
     * that pressed. That one refusal is everything sent, and the stored sign-in methods stay as they were.
     */
    public function testALinkStartWithoutAProviderIsRefusedToTheTabThatPressed(): void
    {
        $this->connect(self::SECOND_TAB, $this->ownId, 'Own second browser');
        $this->open(self::OWN_TAB, $this->ownId, ProfileSignInPage::class);
        self::assertSame([self::OWN_TAB], array_keys($this->takeFrames()));
        $this->open(self::SECOND_TAB, $this->ownId, ProfileSignInPage::class);
        self::assertSame([self::SECOND_TAB], array_keys($this->takeFrames()));
        $this->confirmSignInAddition();
        $stored = self::storedSignInMethods();

        $start = new LinkOAuthStartActionDTO(OAuthProviderPreset::GITHUB->value, 'link-trip', InstallationOrigins::fromEnv()->primaryOrigin());
        $request = new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::ACTION),
            new SignalName($start->getAction()),
            new WebSocketActionSignalDTO(self::OWN_TAB, $start->getAction(), $start->toArray(), 'link-request'),
        );
        $destinations = Hilos::$sr->getDestinations($request);
        self::assertCount(1, $destinations);
        [$destination] = $destinations;
        self::assertInstanceOf(AgentDestination::class, $destination);
        self::assertSame([HilosAgentType::HILOS_USER, (string)$this->ownId], [$destination->agentType, $destination->agentIndex]);
        $agentId = $this->agents->buildAgentId($destination->agentType, $destination->agentIndex);
        self::assertNotNull($agentId);
        $this->receive(new DaemonAgentMessageDTO($agentId, $request));
        $this->endTick();

        $refusal = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(SignalDTO::class, $refusal);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame(
            [SignalTypeConstants::WS_USER, SignalConstants::ACTION_ERROR],
            [$refusal->signalType->getType(), $refusal->signalName->getName()],
        );
        self::assertInstanceOf(WebSocketSignalData::class, $refusal->data);
        self::assertSame(self::OWN_TAB, $refusal->data->targetAcceptKey);
        self::assertInstanceOf(PageActionErrorSignalData::class, $refusal->data->data);
        self::assertSame([
            'action' => $start->getAction(),
            'reason' => AuthMessages::UNKNOWN_PROVIDER,
            'requestId' => 'link-request',
        ], $refusal->data->data->toArray());
        self::assertSame($stored, self::storedSignInMethods());
    }

    /** @param bool $initHilos Whether the project facade is still to be initialized in this process */
    protected function initializeDatabase(bool $initHilos): void
    {
        Database::initialize(initHilos: $initHilos);
    }

    /** @return WorkerManager This demo's production worker */
    protected function createWorker(): WorkerManager
    {
        return new HilosWebsiteWorkerManager(1);
    }

    /** Stores the person's confirmation of adding a sign-in method in the browser of their first tab, as their agent does. */
    private function confirmSignInAddition(): void
    {
        $token = Hilos::$rt->connections[self::OWN_TAB]->sessionToken;
        self::assertNotNull($token);
        $now = TimeHelper::nowMs();
        Database::sql(
            'INSERT INTO hilos_step_up (session_token_hash, user_id, operation, confirmed_until, created_at) VALUES (?, ?, ?, ?, ?)',
            [
                ProtectedModeRuntime::hashSessionToken($token),
                $this->ownId,
                StepUpOperationKey::ADD_SIGN_IN_METHOD,
                $now + TimeConstants::SECONDS_PER_HOUR * TimeConstants::MS_PER_SECOND,
                $now,
            ],
        );
    }

    /** @return list<array<string, mixed>> Stored sign-in methods of everybody in primary key order, read past the ORM */
    private static function storedSignInMethods(): array
    {
        return Database::sql('SELECT * FROM hilos_identity ORDER BY id')->rows();
    }
}
