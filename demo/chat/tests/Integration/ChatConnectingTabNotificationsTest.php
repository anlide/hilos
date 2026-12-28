<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Constants\ChatSignalConstants;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\ProfileNotificationsPage;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\ConnectingTabs;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Session\SessionToken;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Database\Database;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Tests\Fixtures\FixtureCleanup;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

require_once __DIR__ . '/ChatProfileSecurityOwnerIntegrationTest.php';

/** Uses real commits because the sessions library publishes handshake state after commit. */
final class ChatConnectingTabNotificationsTest extends TestCase
{
    use ChatProfileSocketBridge;

    /** A tab finishing its guest handshake gets the library's refusal, then its own page after reconnecting. */
    public function testNotificationsOpensAfterTheGuestHandshakeAndAgainAfterSignIn(): void
    {
        $token = SessionToken::mint();
        $userId = null;
        $sessionId = null;
        try {
            $this->openSocketBridge();
            $this->startChatAndUsersLibrary();
            $sessionsLibraryId = $this->startAgent(HilosAgentType::HILOS_SESSIONS_LIBRARY);
            $this->startAgent(HilosAgentType::HILOS_NOTIFICATIONS_LIBRARY);

            $userId = self::createPerson('Connecting tab Notifications');
            $email = $token . '@example.test';
            $password = 'test guest transition password';
            Hilos::$db->identities->createPasswordIdentity($userId, $email, $password, verified: true);
            $this->startAgent(HilosAgentType::HILOS_USER, (string)$userId);

            $this->handshakeBrowser(self::NEIGHBOR_TAB, $token, hasCookie: false);
            $this->pump();
            $sessionId = Hilos::$rt->connections[self::NEIGHBOR_TAB]?->sessionId;
            self::assertIsInt($sessionId);
            self::assertSame($token, Hilos::$rt->connections[self::NEIGHBOR_TAB]->sessionToken);
            $this->takeBrowserFrames(self::NEIGHBOR_TAB);

            $firstState = null;
            $this->handshakeBrowser(self::TAB_ONE, $token);
            $this->pump(static function (array $requests) use (&$firstState): array {
                return array_values(array_filter($requests, static function (DaemonAgentMessageDTO $request) use (&$firstState): bool {
                    $data = $request->signal->data;
                    if ($data instanceof AgentSignalData && $data->data instanceof SessionStateSignalData
                        && $data->data->acceptKeys === [self::TAB_ONE]) {
                        self::assertNull($firstState);
                        $firstState = $request;

                        return false;
                    }

                    return true;
                }));
            });
            self::assertInstanceOf(DaemonAgentMessageDTO::class, $firstState);
            self::assertNull(Hilos::$rt->connections[self::TAB_ONE]);

            $library = $this->agents->getAgent($sessionsLibraryId);
            self::assertInstanceOf(AbstractSessionsLibraryAgent::class, $library);
            $connectingTabs = new ReflectionProperty(AbstractSessionsLibraryAgent::class, 'connectingTabs')->getValue($library);
            self::assertInstanceOf(ConnectingTabs::class, $connectingTabs);
            self::assertSame(
                [self::TAB_ONE],
                $connectingTabs->acceptKeysOf($token, microtime(true)),
                'The sessions library already knows the neighbor has a row before sign-in',
            );

            $this->queueBrowserAction(self::NEIGHBOR_TAB, HilosSignalConstants::HILOS_LOGIN, [
                'email' => $email,
                'password' => $password,
            ], 'notifications-login');
            $this->pump(static function (array $requests) use (&$firstState): array {
                foreach ($requests as $index => $request) {
                    $data = $request->signal->data;
                    if ($firstState !== null && $data instanceof AgentSignalData && $data->data instanceof SessionStateSignalData
                        && $data->data->acceptKeys === [self::NEIGHBOR_TAB] && $data->data->userId !== null) {
                        array_splice($requests, $index, 0, [$firstState]);
                        $firstState = null;

                        break;
                    }
                }

                return $requests;
            });
            self::assertNull($firstState, 'The successful sign-in releases the first handshake frame');
            self::assertSame($userId, Hilos::$rt->connections[self::NEIGHBOR_TAB]?->userId);
            $guest = Hilos::$rt->connections[self::TAB_ONE];
            self::assertNotNull($guest);
            self::assertSame($token, $guest->sessionToken);
            self::assertNull($guest->sessionId);
            self::assertNull($guest->userId);
            $guestHandshake = self::framesOfType($this->takeBrowserFrames(self::TAB_ONE), ChatSignalConstants::HANDSHAKE_RESPONSE);
            self::assertCount(1, $guestHandshake);
            self::assertNull($guestHandshake[0]['data']['entities']['currentUser']);

            $page = ProfileNotificationsPage::PAGE;
            $this->subscribeBrowser(self::TAB_ONE, $page);
            $guestFrames = $this->takeBrowserFrames(self::TAB_ONE);
            $errors = self::framesOfType($guestFrames, SignalConstants::SUBSCRIPTION_PAGE_ERROR);
            self::assertCount(1, $errors, 'A confirmed guest gets the library refusal before the socket closes');
            self::assertSame($page, $errors[0]['data']['page']);
            self::assertSame(HttpConstants::HTTP_UNAUTHORIZED, $errors[0]['data']['httpCode']);
            self::assertSame('unauthorized', $errors[0]['data']['errorCode']);
            self::assertSame([$page, HilosAgentType::HILOS_USERS_LIBRARY, null], $this->masterPageBinding(self::TAB_ONE));
            self::assertSame([], self::framesOfType($guestFrames, SignalTypeConstants::PAGE_RESPONSE));

            $nextToken = Hilos::$rt->connections[self::NEIGHBOR_TAB]->sessionToken;
            self::assertNotSame($token, $nextToken);
            $this->closeBrowser(self::TAB_ONE);
            $this->handshakeBrowser(self::TAB_TWO, $nextToken);
            $this->pump();
            self::assertSame($sessionId, Hilos::$rt->connections[self::TAB_TWO]?->sessionId);
            self::assertSame($userId, Hilos::$rt->connections[self::TAB_TWO]?->userId);

            $this->subscribeBrowser(self::TAB_TWO, $page);
            $personFrames = $this->takeBrowserFrames(self::TAB_TWO);
            $responses = self::framesOfType($personFrames, SignalTypeConstants::PAGE_RESPONSE);
            self::assertCount(1, $responses);
            self::assertSame([], self::framesOfType($personFrames, SignalConstants::SUBSCRIPTION_PAGE_ERROR));
            self::assertSame($page, $responses[0]['data']['page']);
            $data = $responses[0]['data']['payload']['data'];
            self::assertArrayHasKey(ProfileNotificationsPage::PROFILE_PHOTO_SECTION, $data);
            self::assertArrayHasKey(ProfileNotificationsPage::SECOND_FACTOR_SECTION, $data);
            self::assertArrayHasKey(ProfileNotificationsPage::ADDRESS_SECTION, $data);
            $preferences = $data[ProfileNotificationsPage::NOTIFICATION_SECTION];
            self::assertSame($userId, $preferences['userId']);
            self::assertSame([$page, HilosAgentType::HILOS_USER, (string)$userId], $this->masterPageBinding(self::TAB_TWO));
        } finally {
            FixtureCleanup::run(
                static function () use ($sessionId, $token): void {
                    if ($sessionId === null) {
                        Database::sql('DELETE FROM hilos_session WHERE token = ?', [$token]);
                    } else {
                        Database::sql('DELETE FROM hilos_session WHERE id = ?', [$sessionId]);
                    }
                },
                static function () use ($userId): void {
                    if ($userId !== null) {
                        Database::sql('DELETE FROM hilos_notification WHERE user_id = ?', [$userId]);
                        Database::sql('DELETE FROM hilos_access_log WHERE user_id = ?', [$userId]);
                        Database::sql('DELETE FROM hilos_identity WHERE user_id = ?', [$userId]);
                        Database::sql('DELETE FROM hilos_user WHERE id = ?', [$userId]);
                    }
                },
                static fn () => Hilos::$db?->forgetLoadedDataForTest(),
                $this->closeSocketBridge(...),
            );
        }
    }
}
