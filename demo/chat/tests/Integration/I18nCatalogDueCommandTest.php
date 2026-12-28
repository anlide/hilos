<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Composer\InstalledVersions;
use Demo\Chat\Hilos;
use Demo\Chat\Tests\Fixtures\ChatDatabaseReader;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\TopologyAgentFactory;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\I18n\I18nTestCommandConstants;
use Hilos\I18n\Update\CatalogUpdateRequest;
use Hilos\I18n\Update\CatalogUpdateRun;
use Hilos\I18n\Update\I18nCatalogUpdateAgent;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Testing\IntegrationTest;
use Hilos\Testing\RollbackIntegrationTestCase;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Unit\I18n\Update\ScriptedCatalogUpdateWork;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Helpers\TimeHelper;

/** Supplies the Chat database before the runner opens a rollback scope. */
abstract class I18nCatalogDueCommandEnvironment extends RollbackIntegrationTestCase
{
    private ?ChatDatabaseReader $databaseReader = null;

    protected function prepareIntegrationEnvironment(): void
    {
        $this->databaseReader = new ChatDatabaseReader();
        $this->databaseReader->open();
    }

    protected function releaseIntegrationEnvironment(): void
    {
        $this->databaseReader?->restore();
    }
}

/** The catalog-due command moves only this agent's due moment, and only when it is still ahead. */
#[IntegrationTest]
final class I18nCatalogDueCommandTest extends I18nCatalogDueCommandEnvironment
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

    /**
     * @param callable(I18nCatalogUpdateAgent): void $scenario Case body against the started catalog updater
     */
    private function withUpdater(callable $scenario): void
    {
        $previousRouter = Hilos::$sr;
        $router = new SignalRouter();
        Hilos::$sr = $router;
        $agentType = Hilos::getCommandAgentRoutes()[CliCommands::I18N_TEST_CATALOG_DUE] ?? null;
        self::assertSame(HilosAgentType::HILOS_I18N_CATALOG_UPDATE, $agentType);
        $updater = TopologyAgentFactory::createWorker(Hilos::class, $agentType, null);
        self::assertInstanceOf(I18nCatalogUpdateAgent::class, $updater);
        try {
            $this->startAgent($updater);
            $scenario($updater);
        } finally {
            $this->stopFixtureAgent($updater);
            Hilos::$sr = $previousRouter;
        }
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

    /**
     * @template TReturn
     * @param AbstractAgent $agent Agent the dispatch is addressed to
     * @param callable(): TReturn $dispatch The handler call
     * @return TReturn Whatever the handler returned
     */
    private function underAgent(AbstractAgent $agent, callable $dispatch): mixed
    {
        $previous = ExecutionContext::currentAgentId();
        ExecutionContext::setCurrentAgentId($agent->getId());
        try {
            return $dispatch();
        } finally {
            ExecutionContext::setCurrentAgentId($previous);
        }
    }

    /** @param AbstractAgent $agent Agent to claim for and start */
    private function startAgent(AbstractAgent $agent): void
    {
        OwnershipDeclaration::claimAll($agent);
        $agent->onStart();
    }

    /** @param AbstractAgent $agent Fixture agent whose start may have acquired claims before failing */
    private function stopFixtureAgent(AbstractAgent $agent): void
    {
        FixtureCleanup::run(
            fn () => $this->underAgent($agent, $agent->onStop(...)),
            static fn () => self::releaseFixtureClaims($agent->getId()),
        );
    }

    /** @param string $id Owner id used by the fixture when it acquired its claims */
    private static function releaseFixtureClaims(string $id): void
    {
        FixtureCleanup::run(
            static fn () => TruthSourceRegistry::unregisterAgent($id),
            static fn () => RtTruthSourceRegistry::unregisterAgent($id),
            static fn () => SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($id)),
        );
    }
}
