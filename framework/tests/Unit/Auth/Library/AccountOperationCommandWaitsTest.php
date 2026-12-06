<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\Library;

use Hilos\Auth\AccountOperation\AccountOperationOutcome;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\AccountMergeCommandWaits;
use Hilos\Auth\Library\ForcePurgeWaits;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\CommandConstants;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\View\Collection\AccountOperations;
use Hilos\Database\View\Item\AccountOperation;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Users\AccountErasureProgressResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class AccountOperationCommandWaitsTest extends TestCase
{
    /** @param AccountMergeCommandWaits|ForcePurgeWaits $waits Process-local command waits under test */
    #[DataProvider('operationWaits')]
    public function testEqualCorrelationsKeepSeparateOperationsAndDeadlines(AccountMergeCommandWaits|ForcePurgeWaits $waits): void
    {
        $waits->park('same', 12, 100.0, 'first');
        $waits->park('same', 34, 101.0, 'second');
        $waits->park('same', 34, 102.0, 'third');

        $deadline = 100.0 + CommandChannelWindows::AGENT_WAIT_SECONDS;
        self::assertSame([], $waits->expired($deadline - 0.001));
        self::assertSame([['same', 12, 'first']], $waits->expired($deadline));
        self::assertSame([], $waits->settle(12));
        self::assertTrue($waits->isWaitingOn(34));
        self::assertSame([['same', 'second'], ['same', 'third']], $waits->settle(34));
        self::assertFalse($waits->isWaitingOn(34));
        self::assertSame([], $waits->settle(34));
        self::assertSame([], $waits->expired($deadline + 2.0));
    }

    /** @return iterable<string, array{AccountMergeCommandWaits|ForcePurgeWaits}> Holders of durable operation waits */
    public static function operationWaits(): iterable
    {
        yield 'merge' => [new AccountMergeCommandWaits()];
        yield 'force purge' => [new ForcePurgeWaits()];
    }

    /** @param bool $readFails Whether the second operation can be read when its wait expires */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testDeferredErasureEndAndDeadlineCarryTheirOriginalAttempts(bool $readFails): void
    {
        $previousDb = Hilos::$db;
        $previousRouter = Hilos::$sr;
        $operation = $this->createStub(AccountOperation::class);
        $finishedAt = null;
        $operation->method('__get')->willReturnCallback(static function (string $key) use (&$finishedAt): mixed {
            return match ($key) {
                'id' => 12,
                'rootUserId' => 7,
                'finishedAt' => $finishedAt,
                'outcome' => AccountOperationOutcome::NotStarted->value,
            };
        });
        $other = $this->createStub(AccountOperation::class);
        $other->method('__get')->willReturnMap([['id', 34], ['rootUserId', 8], ['finishedAt', null]]);
        $operations = $this->createStub(AccountOperations::class);
        $operations->method('offsetGet')->willReturnMap([[12, $operation], [34, $other]]);
        if ($readFails) {
            $operations->method('offsetExists')->willThrowException(new RuntimeException('Operation reader unavailable'));
        } else {
            $operations->method('offsetExists')->willReturn(true);
            $operations->method('openErasureCovering')->willReturn(null);
        }
        $db = $this->createStub(HilosDbContext::class);
        $db->method('__get')->willReturnMap([[HilosDbContext::accountOperations, $operations]]);
        $holder = new class extends AbstractSessionsLibraryAgent {
            public function onStop(): void
            {
            }

            protected function driveAccountErasure(AccountOperation $operation): void
            {
            }
        };
        try {
            Hilos::$db = $db;
            Hilos::$sr = new SignalRouter();
            AccountErasureProgressResolver::forgetAll();
            $command = new CommandRequestDTO('same', CliCommands::ACCOUNT_TEST_FORCE_PURGE);
            $park = new ReflectionMethod($holder, 'answerForcePurge');
            $park->invoke($holder, $command->forAttempt('first'), $operation);
            $park->invoke($holder, $command->forAttempt('second'), $other);
            $park->invoke($holder, $command, $operation);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());

            $holder->exchangeActiveCommand($command->forAttempt('current'));
            $finishedAt = 123;
            $settle = new ReflectionMethod($holder, 'settleForcePurges');
            $settle->invoke($holder, 12);
            $settle->invoke($holder, 12);
            $deadline = microtime(true) + CommandChannelWindows::AGENT_WAIT_SECONDS;
            $sweep = new ReflectionMethod($holder, 'sweepForcePurges');
            $sweep->invoke($holder, $deadline);
            $sweep->invoke($holder, $deadline);
            $holder->replyToCommand(CommandReplyDTO::ok($command->correlationId));

            $terminal = Hilos::$sr->getNextQueuedSignal();
            self::assertSame('first', $terminal->meta[SignalDTO::COMMAND_ATTEMPT_ID]);
            self::assertSame('same', $terminal->data->correlationId);
            self::assertSame('The deletion of user 7 was canceled before it could be carried out',
                $terminal->data->payload[CommandConstants::FIELD_MESSAGE]);
            $direct = Hilos::$sr->getNextQueuedSignal();
            self::assertArrayNotHasKey(SignalDTO::COMMAND_ATTEMPT_ID, $direct->meta);
            self::assertSame($terminal->data->toArray(), $direct->data->toArray());
            $expired = Hilos::$sr->getNextQueuedSignal();
            self::assertSame('second', $expired->meta[SignalDTO::COMMAND_ATTEMPT_ID]);
            self::assertSame('same', $expired->data->correlationId);
            self::assertSame(!$readFails, $expired->data->isOk());
            $expected = $readFails
                ? [CommandConstants::FIELD_MESSAGE => 'Operation reader unavailable']
                : ['userId' => 8, 'outcome' => 'starting'];
            self::assertSame($expected, $expired->data->payload);
            $current = Hilos::$sr->getNextQueuedSignal();
            self::assertSame('current', $current->meta[SignalDTO::COMMAND_ATTEMPT_ID]);
            self::assertSame('same', $current->data->correlationId);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            AccountErasureProgressResolver::forgetAll();
            Hilos::$db = $previousDb;
            Hilos::$sr = $previousRouter;
        }
    }
}
