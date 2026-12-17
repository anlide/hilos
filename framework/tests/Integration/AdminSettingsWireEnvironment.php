<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Tests\Fixtures\TestProjectSignalRouter;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Users\AccountStandingResolver;

/**
 * An administrator's settings section over its test project: the project's router, its settings
 * catalog and its browser tables, the administrator signed in, and the tables the account standing
 * reads. The facades bound before the case come back even when the release fails.
 */
abstract class AdminSettingsWireEnvironment extends StubTablesRollbackEnvironment
{
    /** Tables created from their stubs beside the base's, in creation order. */
    protected const array STUB_TABLES = ['hilos_user_merge', 'hilos_account_deletion'];

    /** @var class-string<Hilos> Previous facade */
    private string $previousApp = Hilos::class;
    private ?BrowserContext $previousBrowser = null;
    private ?SettingsAccessor $previousSettings = null;
    private ?TableContext $previousTables = null;

    /** Mounts the project, its settings catalog and tables, and the signed-in administrator. */
    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousApp = Hilos::appClass();
        $this->previousBrowser = Hilos::$browser;
        $this->previousSettings = Hilos::$setting;
        $this->previousTables = Hilos::$table;
        parent::prepareIntegrationEnvironment();

        $this->createStubTables(...static::STUB_TABLES);
        Schema::reset();
        Schema::initialize();
        AccountStandingResolver::forgetAll();
        $this->app()::initBrowser(new IdentityTestBrowser(1, true));
        Hilos::$sr = new TestProjectSignalRouter($this->app());
        Hilos::$setting = new SettingsAccessor($this->settingsCatalog());
        Hilos::$table = $this->tables();
        Hilos::$table->configure();
    }

    /** Drops the additional schema after rollback and restores the original facades. */
    protected function releaseIntegrationEnvironment(): void
    {
        try {
            AccountStandingResolver::forgetAll();
        } finally {
            try {
                parent::releaseIntegrationEnvironment();
            } finally {
                $this->previousApp::initBrowser($this->previousBrowser);
                if ($this->previousBrowser === null) {
                    Hilos::resetBrowser();
                }
                Hilos::$setting = $this->previousSettings;
                Hilos::$table = $this->previousTables;
            }
        }
    }

    /** @return class-string<Hilos> Test project mounting the section */
    abstract protected function app(): string;

    /** @return class-string<CatalogProviderInterface> Settings catalog of the section */
    abstract protected function settingsCatalog(): string;

    /** @return TableContext The section's browser tables, not yet configured */
    abstract protected function tables(): TableContext;
}
