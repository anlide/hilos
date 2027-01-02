<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\CodeStyle;

use Hilos\Tests\CodeStyle\VendorCli\SourceLanguage;
use Hilos\Tests\CodeStyle\VendorCli\VendorCliLaunchRule;
use Hilos\Tests\CodeStyle\VendorCli\VendorCliSources;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Runs VENDOR-CLI-LAUNCH over a toy tree with every form seeded on purpose and pins
 * the exact report — what must be caught and what must stay silent.
 *
 * The guard test is green by design, so it proves nothing about whether the rule
 * still fires. This test does, and it fails on drift either way: a seeded launch
 * gone unreported, or a mention reported as a launch.
 *
 * The toy tree lives under `framework/tests/CodeStyle/Fixtures`, which the live walk
 * leaves out by exact path. The directories pruned by name cannot be seeded there —
 * git ignores `vendor/` and `node_modules/` — so they are built in a temporary tree.
 */
final class VendorCliLaunchFixtureTest extends TestCase
{
    private const string TREE = __DIR__ . '/../../CodeStyle/Fixtures/VendorCli';

    private const string SEE = ' (see docs/agents/code-style/vendor-cli-launch.md)';

    private ?string $temporaryTree = null;

    public function testRuleReportsExactlyTheSeededCases(): void
    {
        $launch = ' launches the vendor CLI ';
        $string = ' — a string reads as a command of the vendor CLI %s, in a file that launches processes';
        $shell = ' — the vendor CLI %s stands where the shell runs a command';
        $expected = [
            'broken/package.json — the manifest does not parse as JSON, so its scripts cannot be judged',
            'composer.json:4 — script "review"' . $launch . 'claude',
            'composer.json:6 — script "chain"' . $launch . 'codex',
            'js/playwright.config.ts:3 — a command entry names the vendor CLI @anthropic-ai/claude-code',
            'js/playwright.config.ts:9 — a command entry names the vendor CLI codex',
            'js/spawn.mjs:4' . sprintf($string, 'cursor-agent'),
            'js/spawn.mjs:5' . sprintf($string, 'grok'),
            'js/spawn.mjs:11 — spawn()' . $launch . 'claude',
            'js/spawn.mjs:12 — execSync()' . $launch . 'codex',
            'js/spawn.mjs:13 — execFile()' . $launch . 'gemini',
            'package.json:4 — script "ai"' . $launch . '@anthropic-ai/claude-code',
            'package.json:5 — script "review"' . $launch . 'grok',
            'php/command-entry.php:8 — a command entry names the vendor CLI claude',
            'php/command-entry.php:11 — a command entry names the vendor CLI gemini',
            'php/command-strings.php:8' . sprintf($string, 'claude'),
            'php/command-strings.php:9' . sprintf($string, 'codex'),
            'php/command-strings.php:10' . sprintf($string, 'gemini'),
            'php/command-strings.php:13' . sprintf($string, 'cursor-agent'),
            'php/command-strings.php:14' . sprintf($string, 'grok'),
            'php/launch-calls.php:8 — exec()' . $launch . 'claude',
            'php/launch-calls.php:9 — shell_exec()' . $launch . 'codex',
            'php/launch-calls.php:10 — system()' . $launch . 'gemini',
            'php/launch-calls.php:11 — passthru()' . $launch . 'agy',
            'php/launch-calls.php:12 — proc_open()' . $launch . 'cursor-agent',
            'php/launch-calls.php:13 — proc_open()' . $launch . 'grok',
            'php/launch-calls.php:14 — popen()' . $launch . '@anthropic-ai/claude-code',
            'php/launch-calls.php:15 — pcntl_exec()' . $launch . 'codex',
            'php/launch-calls.php:16 — a backtick command' . $launch . 'claude',
            'php/launch-calls.php:17 — new Process()' . $launch . 'gemini',
            'php/launch-calls.php:18 — exec()' . $launch . 'claude',
            'php/symfony-process.php:8 — new Process()' . $launch . 'agy',
            'php/symfony-process.php:9 — Process::fromShellCommandline()' . $launch . '@openai/codex',
            'python/harness.py:4' . sprintf($string, 'claude'),
            'python/harness.py:11 — subprocess.run()' . $launch . 'codex',
            'python/harness.py:12 — os.system()' . $launch . 'gemini',
            'python/harness.py:16 — a command entry names the vendor CLI cursor-agent',
            'python/harness.py:17 — a command entry names the vendor CLI grok',
            'shell/entry:2' . sprintf($shell, 'claude'),
            'shell/grok.sh:7' . sprintf($shell, 'grok'),
            'shell/run.sh:5' . sprintf($shell, 'claude'),
            'shell/run.sh:6' . sprintf($shell, 'codex'),
            'shell/run.sh:7' . sprintf($shell, 'gemini'),
            'shell/run.sh:8' . sprintf($shell, 'agy'),
            'shell/run.sh:9' . sprintf($shell, '@openai/codex'),
            'shell/run.sh:10' . sprintf($shell, 'cursor-agent'),
            'shell/run.sh:12' . sprintf($shell, 'claude'),
        ];

        $this->assertSame(
            array_map(static fn(string $line): string => 'VENDOR-CLI-LAUNCH ' . $line . self::SEE, $expected),
            iterator_to_array((new VendorCliLaunchRule(new VendorCliSources(self::TREE, [])))->check(), false),
            'Fixture report drifted: VENDOR-CLI-LAUNCH either stopped catching a seeded launch or started reporting'
                . ' a mention.',
        );
    }

    public function testPrunedAndExcludedDirectoriesAreNotRead(): void
    {
        $this->temporaryTree = sys_get_temp_dir() . '/vendor-cli-sources-' . bin2hex(random_bytes(8));
        foreach ([
            'node_modules/some-package/cli.sh',
            'vendor/bin/run.sh',
            '.claude/worktrees/copy/run.sh',
            'framework/tests/CodeStyle/Fixtures/run.sh',
            'demo/chat/data/run.sh',
            'demo/chat/frontend/dist/run.sh',
            'kept/run.sh',
        ] as $path) {
            mkdir(dirname($this->temporaryTree . '/' . $path), 0755, recursive: true);
            file_put_contents($this->temporaryTree . '/' . $path, "claude -p hi\n");
        }

        foreach ([
            'framework/frontend/stands/e2e/test-results/probe.js',
            'framework/frontend/stands/e2e/playwright-report/probe.js',
            'framework/frontend/stands/e2e/tests/probe.js',
            'framework/frontend/stands/e2e/tests/playwright-report/probe.js',
            'framework/frontend/stands/e2e/tests/test-results/probe.js',
        ] as $path) {
            mkdir(dirname($this->temporaryTree . '/' . $path), 0755, recursive: true);
            file_put_contents($this->temporaryTree . '/' . $path, "export const probe = true;\n");
        }

        $sources = VendorCliSources::forRepository($this->temporaryTree);
        $this->assertSame(
            [
                'framework/frontend/stands/e2e/tests/playwright-report/probe.js' => SourceLanguage::JavaScript,
                'framework/frontend/stands/e2e/tests/probe.js' => SourceLanguage::JavaScript,
                'framework/frontend/stands/e2e/tests/test-results/probe.js' => SourceLanguage::JavaScript,
                'kept/run.sh' => SourceLanguage::Shell,
            ],
            $sources->files(),
        );
        $this->assertSame(
            ['VENDOR-CLI-LAUNCH kept/run.sh:1 — the vendor CLI claude stands where the shell runs a command' . self::SEE],
            iterator_to_array((new VendorCliLaunchRule($sources))->check(), false),
        );
    }

    /** Removes the temporary tree of the test that built one. */
    protected function tearDown(): void
    {
        if ($this->temporaryTree === null) {
            return;
        }
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->temporaryTree, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if ($entry->isDir()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->temporaryTree);
    }
}
