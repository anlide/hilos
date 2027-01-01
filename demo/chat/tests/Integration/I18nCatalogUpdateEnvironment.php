<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Hilos;
use Demo\Chat\Tests\Fixtures\ChatDatabaseReader;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Database;
use Hilos\Testing\RollbackIntegrationTestCase;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\TruthSource\RtTruthSourceRegistry;

/** Supplies the Chat database before the runner opens a rollback scope. */
abstract class I18nCatalogUpdateEnvironment extends RollbackIntegrationTestCase
{
    private ?ChatDatabaseReader $databaseReader = null;

    private ?SignalRouter $previousRouter = null;

    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousRouter = Hilos::$sr;
        $this->databaseReader = new ChatDatabaseReader();
        $this->databaseReader->open();
        Hilos::$sr = new SignalRouter();
    }

    protected function releaseIntegrationEnvironment(): void
    {
        try {
            $this->databaseReader?->restore();
        } finally {
            Hilos::$sr = $this->previousRouter;
        }
    }

    /**
     * @template TReturn
     * @param AbstractAgent $agent Agent the dispatch is addressed to
     * @param callable(): TReturn $dispatch The handler call
     * @return TReturn Whatever the handler returned
     */
    protected function underAgent(AbstractAgent $agent, callable $dispatch): mixed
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
    protected function startAgent(AbstractAgent $agent): void
    {
        OwnershipDeclaration::claimAll($agent);
        $this->underAgent($agent, $agent->onStart(...));
    }

    /** @param AbstractAgent $agent Fixture agent whose start may have acquired claims before failing */
    protected function stopFixtureAgent(AbstractAgent $agent): void
    {
        FixtureCleanup::run(
            fn () => $this->underAgent($agent, $agent->onStop(...)),
            static fn () => self::releaseFixtureClaims($agent->getId()),
        );
    }

    /** @param string $id Owner id used by the fixture when it acquired its claims */
    protected static function releaseFixtureClaims(string $id): void
    {
        FixtureCleanup::run(
            static fn () => TruthSourceRegistry::unregisterAgent($id),
            static fn () => RtTruthSourceRegistry::unregisterAgent($id),
            static fn () => SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($id)),
        );
    }

    /** @return array{history: list<array<string, mixed>>, writes: list<array<string, mixed>>} Rows on the rollback connection */
    protected static function catalogSnapshot(): array
    {
        return [
            'history' => Database::sql('SELECT * FROM hilos_i18n_catalog_update ORDER BY id')->rows(),
            'writes' => Database::sql('SELECT * FROM hilos_i18n_catalog_write ORDER BY id')->rows(),
        ];
    }
}
