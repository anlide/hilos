<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\CodeStyle;

use Hilos\Tests\CodeStyle\VendorCli\SourceLanguage;
use Hilos\Tests\CodeStyle\VendorCli\VendorCliLaunchRule;
use Hilos\Tests\CodeStyle\VendorCli\VendorCliSources;
use PHPUnit\Framework\TestCase;

/**
 * Runs VENDOR-CLI-LAUNCH over the whole repository and fails on any launch of a
 * vendor's AI CLI from code that automation runs.
 *
 * There is no baseline behind this guard and no allow-list: the tree is clean, and the
 * rule has no case where a launch is owed. The second test keeps the first honest — a
 * walk that silently stopped reaching a kind of file would leave the first one green.
 */
final class VendorCliLaunchGuardTest extends TestCase
{
    public function testRepositoryCodeStartsNoVendorCli(): void
    {
        $rule = new VendorCliLaunchRule(VendorCliSources::forRepository($this->repositoryRoot()));

        $this->assertSame(
            [],
            iterator_to_array($rule->check(), false),
            'Code in this repository is run by automation on branches nobody has read yet, and a vendor session'
                . ' is legitimate only when a person starts it. Take the launch out; the rule and its blind spots are in '
                . $rule->doc() . ':',
        );
    }

    public function testTheWalkReachesEveryLanguageItReads(): void
    {
        $files = VendorCliSources::forRepository($this->repositoryRoot())->files();

        foreach ([
            'composer.json' => SourceLanguage::Manifest,
            'framework/frontend/package.json' => SourceLanguage::Manifest,
            'scripts/run-test-suite.php' => SourceLanguage::Php,
            'scripts/install-ai-tooling.php' => SourceLanguage::Php,
            'framework/tests/Unit/AiToolingInstallerTest.php' => SourceLanguage::Php,
            'framework/frontend/scripts/lint-with-timeout.mjs' => SourceLanguage::JavaScript,
            'framework/frontend/e2e/daemonRestart.ts' => SourceLanguage::JavaScript,
            'framework/docker/cluster/control.py' => SourceLanguage::Python,
            'framework/docker/galera/agent.sh' => SourceLanguage::Shell,
            'framework/docker/cluster/run' => SourceLanguage::Shell,
        ] as $path => $language) {
            $this->assertSame($language, $files[$path] ?? null, $path . ' is not read as ' . $language->name);
        }
        $this->assertSame([], preg_grep('~(^|/)(vendor|node_modules|\.[^/]+)/~', array_keys($files)));
    }

    /**
     * @return string Absolute path of the repository root
     */
    private function repositoryRoot(): string
    {
        return dirname(__DIR__, 4);
    }
}
