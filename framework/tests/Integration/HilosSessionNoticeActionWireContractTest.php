<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Demo\OnlineTesting\Agents\Hilos\SessionsLibraryAgent;
use Demo\OnlineTesting\Agents\OnlineTestingAgent;
use Hilos\Auth\Session\DTO\DismissAccountBlockedActionDTO;
use Hilos\Auth\Session\DTO\DismissSessionAckActionDTO;
use Hilos\Auth\Session\SessionAck;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Database\Database;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;

/** The library clears the notice and its recipient answers the tab that dismissed it. */
final class HilosSessionNoticeActionWireContractTest extends HilosSessionIntegrationTestCase
{
    use SessionActionWireProof;

    private const string TAB = 'accept-notice';
    private const string SESSION_TOKEN = '0123456789abcdef0123456789ab2581';
    private const int BLOCKED_PERSON = 41;

    public function testDismissSessionAckWireContract(): void
    {
        $session = Hilos::$db->sessions->actions->createAnonymous(self::SESSION_TOKEN);
        $session->actions->holdPendingAck(SessionAck::SIGNED_IN);
        $this->withSessionWireTopology(function (?OnlineTestingAgent $recipient): void {
            $agent = new SessionsLibraryAgent();
            $action = HilosSignalConstants::HILOS_DISMISS_SESSION_ACK;
            $request = new WebSocketActionSignalDTO(self::TAB, $action, [], '1');
            $missing = new WebSocketActionSignalDTO('accept-closed', $action, [], '1');
            WireContract::read('action/hilos_dismiss_session_ack.json')->prove([
                'request' => fn (WireContractCase $case) => $this->assertSessionWireRequest(
                    $case,
                    $agent,
                    $request,
                    DismissSessionAckActionDTO::class,
                ),
                'dismissed' => fn (WireContractCase $case) => $case->assertSent($this->dispatchSessionWireAction($agent, $request, $recipient)),
                'no-session' => fn (WireContractCase $case) => $case->assertSent($this->dispatchSessionWireAction($agent, $missing)),
            ]);
        }, [self::TAB => self::SESSION_TOKEN]);
        self::assertNull($session->pendingAck);
    }

    public function testDismissAccountBlockedWireContract(): void
    {
        Database::sqlRun("INSERT INTO `hilos_user` (`id`, `name`) VALUES (?, 'Blocked person')", [self::BLOCKED_PERSON]);
        $session = Hilos::$db->sessions->actions->createAnonymous(self::SESSION_TOKEN);
        $session->actions->holdBlockedNotice(self::BLOCKED_PERSON, true);
        $this->withSessionWireTopology(function (?OnlineTestingAgent $recipient): void {
            $agent = new SessionsLibraryAgent();
            $action = HilosSignalConstants::HILOS_DISMISS_ACCOUNT_BLOCKED;
            $request = new WebSocketActionSignalDTO(self::TAB, $action, [], '1');
            $missing = new WebSocketActionSignalDTO('accept-closed', $action, [], '1');
            WireContract::read('action/hilos_dismiss_account_blocked.json')->prove([
                'request' => fn (WireContractCase $case) => $this->assertSessionWireRequest(
                    $case,
                    $agent,
                    $request,
                    DismissAccountBlockedActionDTO::class,
                ),
                'dismissed' => fn (WireContractCase $case) => $case->assertSent($this->dispatchSessionWireAction($agent, $request, $recipient)),
                'no-session' => fn (WireContractCase $case) => $case->assertSent($this->dispatchSessionWireAction($agent, $missing)),
            ]);
        }, [self::TAB => self::SESSION_TOKEN]);
        self::assertNull($session->blockedUserId);
    }
}
