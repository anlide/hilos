<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Composer\InstalledVersions;
use Demo\Chat\Hilos;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\TopologyAgentFactory;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\I18n\I18nTestCommandConstants;
use Hilos\I18n\Update\CatalogUpdateRequest;
use Hilos\I18n\Update\CatalogUpdateRun;
use Hilos\I18n\Update\I18nCatalogUpdateAgent;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Unit\I18n\Update\ScriptedCatalogUpdateWork;
use Hilos\Utils\Helpers\TimeHelper;

/** The catalog-due command moves only this agent's due moment, and only when it is still ahead. */
#[IntegrationTest]
final class I18nCatalogDueCommandTest extends I18nCatalogUpdateEnvironment
{
    private const int FUTURE_OFFSET_MS = 60_000;

    private const int OTHER_FUTURE_OFFSET_MS = 120_000;

    private const int PAST_OFFSET_MS = 60_000;

    private const string FOREIGN_COMMAND = 'test:i18n:catalog:unknown';

    private const string EXTRA_PAYLOAD_KEY = 'extra';

    /** An empty due moment moves to now, and the command starts no attempt. */
    public function testAnEmptyDueMomentMovesToNowWithoutStartingAnAttempt(): void
    {
        $this->withUpdater(function (I18nCatalogUpdateAgent $updater): void {
            self::assertNull($updater->nextDueAt());
            self::assertNull($updater->activeRun());

            $beforeMs = TimeHelper::nowMs();
            $reply = $this->askDue($updater, 'catalog-due-empty');
            $afterMs = TimeHelper::nowMs();

            self::assertTrue($reply->isOk());
            self::assertNull($reply->payload[I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT]);
            self::assertIsInt($reply->payload[I18nTestCommandConstants::FIELD_NEXT_DUE_AT]);
            self::assertGreaterThanOrEqual($beforeMs, $reply->payload[I18nTestCommandConstants::FIELD_NEXT_DUE_AT]);
            self::assertLessThanOrEqual($afterMs, $reply->payload[I18nTestCommandConstants::FIELD_NEXT_DUE_AT]);
            self::assertSame($reply->payload[I18nTestCommandConstants::FIELD_NEXT_DUE_AT], $updater->nextDueAt());
            self::assertNull($updater->activeRun());
        });
    }

    /** A future due moment moves to now while a manual attempt stays, and another instance keeps its own. */
    public function testAFutureDueMomentMovesToNowAndLeavesTheActiveAttemptAndAnotherInstanceAlone(): void
    {
        require_once InstalledVersions::getInstallPath('anlide/hilos')
            . '/framework/tests/Unit/I18n/Update/ScriptedCatalogUpdateWork.php';

        $this->withUpdater(function (I18nCatalogUpdateAgent $updater): void {
            $work = new ScriptedCatalogUpdateWork();
            $run = $this->underAgent(
                $updater,
                static fn () => $updater->startUpdate(CatalogUpdateRequest::manual(), $work),
            );
            self::assertInstanceOf(CatalogUpdateRun::class, $run);

            $futureDueAt = TimeHelper::nowMs() + self::FUTURE_OFFSET_MS;
            $updater->moveNextDueAt($futureDueAt);
            $isolated = new I18nCatalogUpdateAgent();
            $isolatedDueAt = TimeHelper::nowMs() + self::OTHER_FUTURE_OFFSET_MS;
            $isolated->moveNextDueAt($isolatedDueAt);

            $beforeMs = TimeHelper::nowMs();
            $reply = $this->askDue($updater, 'catalog-due-future');
            $afterMs = TimeHelper::nowMs();

            self::assertTrue($reply->isOk());
            self::assertSame($futureDueAt, $reply->payload[I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT]);
            self::assertIsInt($reply->payload[I18nTestCommandConstants::FIELD_NEXT_DUE_AT]);
            self::assertGreaterThanOrEqual($beforeMs, $reply->payload[I18nTestCommandConstants::FIELD_NEXT_DUE_AT]);
            self::assertLessThanOrEqual($afterMs, $reply->payload[I18nTestCommandConstants::FIELD_NEXT_DUE_AT]);
            self::assertSame($reply->payload[I18nTestCommandConstants::FIELD_NEXT_DUE_AT], $updater->nextDueAt());
            self::assertSame($run->runId, $updater->activeRun()?->runId);
            self::assertEquals(CatalogUpdateRequest::manual(), $updater->activeRun()?->request);
            self::assertSame([], $work->steps);
            self::assertSame(0, $work->closes);
            self::assertSame($isolatedDueAt, $isolated->nextDueAt());
        });
    }

    /** A due moment already in the past stays, and a second call leaves that same moment. */
    public function testAPastDueMomentStaysAndARepeatLeavesIt(): void
    {
        $this->withUpdater(function (I18nCatalogUpdateAgent $updater): void {
            $pastDueAt = TimeHelper::nowMs() - self::PAST_OFFSET_MS;
            $updater->moveNextDueAt($pastDueAt);

            $first = $this->askDue($updater, 'catalog-due-past');
            self::assertTrue($first->isOk());
            self::assertSame($pastDueAt, $first->payload[I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT]);
            self::assertSame($pastDueAt, $first->payload[I18nTestCommandConstants::FIELD_NEXT_DUE_AT]);
            self::assertSame($pastDueAt, $updater->nextDueAt());

            $repeat = $this->askDue($updater, 'catalog-due-past-repeat');
            self::assertTrue($repeat->isOk());
            self::assertSame($pastDueAt, $repeat->payload[I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT]);
            self::assertSame($pastDueAt, $repeat->payload[I18nTestCommandConstants::FIELD_NEXT_DUE_AT]);
            self::assertSame($pastDueAt, $updater->nextDueAt());
            self::assertNull($updater->activeRun());
        });
    }

    /** A foreign name and a non-empty request refuse without moving the due moment or the attempt. */
    public function testAForeignNameAndANonEmptyRequestRefuseWithoutChangingTheDueMomentOrTheAttempt(): void
    {
        require_once InstalledVersions::getInstallPath('anlide/hilos')
            . '/framework/tests/Unit/I18n/Update/ScriptedCatalogUpdateWork.php';

        $this->withUpdater(function (I18nCatalogUpdateAgent $updater): void {
            $work = new ScriptedCatalogUpdateWork();
            $run = $this->underAgent(
                $updater,
                static fn () => $updater->startUpdate(CatalogUpdateRequest::manual(), $work),
            );
            self::assertInstanceOf(CatalogUpdateRun::class, $run);

            $dueAt = TimeHelper::nowMs() + self::FUTURE_OFFSET_MS;
            $updater->moveNextDueAt($dueAt);

            $unknown = $this->ask(
                $updater,
                new CommandRequestDTO('catalog-due-unknown', self::FOREIGN_COMMAND, []),
            );
            self::assertFalse($unknown->isOk());
            self::assertSame('Unknown command: ' . self::FOREIGN_COMMAND, $unknown->payload[CommandConstants::FIELD_MESSAGE]);
            self::assertSame($dueAt, $updater->nextDueAt());
            self::assertSame($run->runId, $updater->activeRun()?->runId);
            self::assertSame([], $work->steps);
            self::assertSame(0, $work->closes);

            $extra = $this->ask(
                $updater,
                new CommandRequestDTO(
                    'catalog-due-extra',
                    CliCommands::I18N_TEST_CATALOG_DUE,
                    [self::EXTRA_PAYLOAD_KEY => true],
                ),
            );
            self::assertFalse($extra->isOk());
            self::assertSame(
                CliCommands::I18N_TEST_CATALOG_DUE . ' takes no arguments',
                $extra->payload[CommandConstants::FIELD_MESSAGE],
            );
            self::assertSame($dueAt, $updater->nextDueAt());
            self::assertSame($run->runId, $updater->activeRun()?->runId);
            self::assertSame([], $work->steps);
            self::assertSame(0, $work->closes);
        });
    }

    /** A registered updater needs its worker frame even before it takes its first claim. */
    public function testStartWithoutAnExecutingAgentLeavesDueAndHistoryUnchanged(): void
    {
        $updater = self::createUpdater();
        $dueAt = 1_798_000_000_123;
        $updater->moveNextDueAt($dueAt);
        $before = self::catalogSnapshot();
        self::assertSame([], array_filter($before['history'], static fn (array $row): bool => $row['finished_at'] === null));

        try {
            OwnershipDeclaration::claimAll($updater);
            try {
                ExecutionContext::run(new ExecutionFrame(), $updater->onStart(...));
                self::fail('The start hook must require its executing agent.');
            } catch (WriteNotAllowedException $failure) {
                self::assertSame('Catalog update history requires its active agent.', $failure->getMessage());
            }
            self::assertSame($dueAt, $updater->nextDueAt());
            self::assertNull($updater->activeRun());
            self::assertSame($before, self::catalogSnapshot());

            $this->underAgent($updater, $updater->onStart(...));
            $after = self::catalogSnapshot();
            self::assertSame($dueAt, $updater->nextDueAt());
            self::assertNull($updater->activeRun());
            self::assertSame($before['history'], $after['history']);
            self::assertSame($before['writes'], array_slice($after['writes'], 0, count($before['writes'])));
            $added = array_slice($after['writes'], count($before['writes']));
            self::assertSame(['claim'], array_column($added, 'kind'));
            self::assertNull($added[0]['history_id']);
            self::assertSame(Hilos::$db->i18nCatalogWrites->currentHolder(), $added[0]['holder_id']);
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $added[0]['holder_id']);
        } finally {
            $this->stopFixtureAgent($updater);
        }
    }

    /**
     * @param callable(I18nCatalogUpdateAgent): void $scenario Case body against the started catalog updater
     */
    private function withUpdater(callable $scenario): void
    {
        $updater = self::createUpdater();
        try {
            $this->startAgent($updater);
            $scenario($updater);
        } finally {
            $this->stopFixtureAgent($updater);
        }
    }

    /** @return I18nCatalogUpdateAgent The Chat worker addressed by the due command */
    private static function createUpdater(): I18nCatalogUpdateAgent
    {
        $agentType = Hilos::getCommandAgentRoutes()[CliCommands::I18N_TEST_CATALOG_DUE] ?? null;
        self::assertSame(HilosAgentType::HILOS_I18N_CATALOG_UPDATE, $agentType);
        $updater = TopologyAgentFactory::createWorker(Hilos::class, $agentType, null);
        self::assertInstanceOf(I18nCatalogUpdateAgent::class, $updater);

        return $updater;
    }

    /**
     * @param I18nCatalogUpdateAgent $updater Started catalog updater
     * @param string $correlationId Correlation id of this request
     * @return CommandReplyDTO The one reply queued for that request
     */
    private function askDue(I18nCatalogUpdateAgent $updater, string $correlationId): CommandReplyDTO
    {
        return $this->ask(
            $updater,
            new CommandRequestDTO($correlationId, CliCommands::I18N_TEST_CATALOG_DUE, []),
        );
    }

    /**
     * @param I18nCatalogUpdateAgent $updater Started catalog updater
     * @param CommandRequestDTO $request Command to hand to the updater
     * @return CommandReplyDTO The one reply queued for that request
     */
    private function ask(I18nCatalogUpdateAgent $updater, CommandRequestDTO $request): CommandReplyDTO
    {
        $this->underAgent($updater, function () use ($updater, $request): void {
            $updater->onSignalCommand($request, '', '');
        });

        return $this->drainSingleCommandReply($request->correlationId);
    }

    /**
     * @param string $correlationId Correlation id the reply must carry
     * @return CommandReplyDTO The one COMMAND_REPLY queued for that id
     */
    private function drainSingleCommandReply(string $correlationId): CommandReplyDTO
    {
        $replies = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->signalType->getType() !== SignalTypeConstants::COMMAND_REPLY) {
                continue;
            }
            $replies[] = $signal;
        }

        self::assertCount(1, $replies);
        self::assertSame($correlationId, $replies[0]->signalName->getName());
        self::assertInstanceOf(CommandReplyDTO::class, $replies[0]->data);
        self::assertSame($correlationId, $replies[0]->data->correlationId);

        return $replies[0]->data;
    }
}
