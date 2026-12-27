<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Integration;

use Demo\EcommerceShop\Agents\ProductsLibraryAgent;
use Demo\EcommerceShop\Database\Database;
use Demo\EcommerceShop\Hilos;
use Demo\EcommerceShop\Tests\Fixtures\ProjectTriggers;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Testing\RollbackIntegrationTestCase;

/** Mounts the shop before the managed rollback scope and starts the products library the way its worker does. */
abstract class ProductsLibraryEnvironment extends RollbackIntegrationTestCase
{
    use EmptyCatalog;
    use ProjectTriggers;

    private ?ProductsLibraryAgent $library = null;
    private ?int $executionToken = null;

    /**
     * Uses the migrated test database without taking over an already mounted project context.
     *
     * What the ORM loaded earlier in the process holds the seeded catalog, so it is forgotten here,
     * before the scope: forgetting refuses inside an open transaction. Then the library claims what
     * it owns and pushes its own frame.
     */
    protected function prepareIntegrationEnvironment(): void
    {
        Database::initialize(initHilos: Hilos::$db === null);
        $this->installProjectTriggers();
        Hilos::$db->forgetLoadedDataForTest();
        $this->library = new ProductsLibraryAgent();
        OwnershipDeclaration::claimAll($this->library);
        $this->executionToken = ExecutionContext::push(new ExecutionFrame(agentId: $this->library->getId()));
    }

    /**
     * Starts the case from an empty catalog, then runs the library's start under its frame, so the
     * products and their addresses are declared complete before the case writes one; the rollback
     * brings the seed back and forgets that read with the rows.
     */
    protected function setUpInTransaction(): void
    {
        self::emptyCatalog();
        $this->productsLibrary()->onStart();
    }

    /** @return ProductsLibraryAgent Library whose claim and execution frame are active for this case */
    protected function productsLibrary(): ProductsLibraryAgent
    {
        self::assertNotNull($this->library);

        return $this->library;
    }

    /** Releases the library's claim and restores the caller after the harness rolls back. */
    protected function releaseIntegrationEnvironment(): void
    {
        try {
            if ($this->library !== null) {
                TruthSourceRegistry::unregisterAgent($this->library->getId());
                SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->library->getId()));
                $this->library = null;
            }
            if ($this->executionToken !== null) {
                ExecutionContext::pop($this->executionToken);
                $this->executionToken = null;
            }
        } finally {
            $this->releaseProjectTriggers();
        }
    }
}
