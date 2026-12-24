<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\Exception\NodePlacementModeUnreadableException;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Cluster\Placement\NodePlacementModeStore;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The placement mode a node leaves on disk so that a restart does not lift its block (HIL-2777).
 *
 * The store is the whole subject: what it writes, what it reads back, and what it refuses to guess.
 */
final class NodePlacementModeStoreTest extends TestCase
{
    /** Daemon log directory the store keeps its file in */
    private string $logDirectory = '';

    private ?EnvAccessor $previousEnv = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logDirectory = (string)tempnam(sys_get_temp_dir(), 'hilos-placement-mode');
        unlink($this->logDirectory);
        mkdir($this->logDirectory);

        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        Hilos::$env = new EnvAccessor();
        putenv(EnvConstants::DAEMON_LOG_FILE->name . '=' . $this->logDirectory . '/daemon.log');
    }

    protected function tearDown(): void
    {
        foreach ((array)glob($this->logDirectory . '/*') as $leftover) {
            unlink((string)$leftover);
        }
        rmdir($this->logDirectory);

        putenv(EnvConstants::DAEMON_LOG_FILE->name);
        Hilos::$env = $this->previousEnv;

        parent::tearDown();
    }

    public function testTheModeIsReadBackTheWayItWasLeft(): void
    {
        new NodePlacementModeStore()->save(new NodePlacementModeState(NodePlacementMode::Blocked, 7));

        $restored = new NodePlacementModeStore()->load();

        $this->assertNotNull($restored);
        $this->assertSame(NodePlacementMode::Blocked, $restored->mode);
        $this->assertSame(7, $restored->revision);
    }

    public function testTheFileCarriesTheFormatVersionTheModeAndTheRevision(): void
    {
        new NodePlacementModeStore()->save(new NodePlacementModeState(NodePlacementMode::Blocked, 7));

        $this->assertSame(
            '{"version":1,"mode":"blocked","revision":7}',
            file_get_contents($this->logDirectory . '/placement-mode.state.json'),
        );
    }

    public function testALiftedBlockStaysOnDiskAsOpenAtItsOwnRevision(): void
    {
        $store = new NodePlacementModeStore();
        $store->save(new NodePlacementModeState(NodePlacementMode::Blocked, 7));

        $store->save(new NodePlacementModeState(NodePlacementMode::Open, 8));

        $restored = $store->load();
        $this->assertNotNull($restored);
        $this->assertSame(NodePlacementMode::Open, $restored->mode);
        $this->assertSame(8, $restored->revision);
    }

    public function testANodeWhoseModeWasNeverChangedFindsNoState(): void
    {
        // The ordinary startup, and the one case that must not be read as trouble: no file at all.
        $this->assertNull(new NodePlacementModeStore()->load());
    }

    public function testTheWriteLeavesNoTempFileBesideIt(): void
    {
        new NodePlacementModeStore()->save(new NodePlacementModeState(NodePlacementMode::Blocked, 1));

        $this->assertSame([$this->stateFile()], glob($this->logDirectory . '/*'));
    }

    /**
     * @return iterable<string, array{string, string}> File contents and the words the refusal names them with
     */
    public static function filesThatSayNoMode(): iterable
    {
        yield 'cut off before its first byte' => ['', 'is not valid JSON'];
        yield 'not JSON' => ['blocked, honestly', 'is not valid JSON'];
        yield 'JSON that is no object' => ['1', 'is not a version 1 state file'];
        yield 'no version' => ['{"mode":"blocked","revision":3}', 'is not a version 1 state file'];
        yield 'a version of a later build' => ['{"version":2,"mode":"blocked","revision":3}', 'is not a version 1 state file'];
        yield 'no mode' => ['{"version":1,"revision":3}', 'names no mode this node knows'];
        yield 'a mode of a later build' => ['{"version":1,"mode":"draining","revision":3}', 'names no mode this node knows'];
        yield 'a mode that is no string' => ['{"version":1,"mode":1,"revision":3}', 'names no mode this node knows'];
        yield 'no revision' => ['{"version":1,"mode":"blocked"}', 'carries no revision of 0 or above'];
        yield 'a revision below zero' => ['{"version":1,"mode":"blocked","revision":-1}', 'carries no revision of 0 or above'];
        yield 'a revision that is no integer' => ['{"version":1,"mode":"blocked","revision":"3"}', 'carries no revision of 0 or above'];
    }

    /**
     * @param string $contents What the file holds
     * @param string $reason Words the refusal names it with
     */
    #[DataProvider('filesThatSayNoMode')]
    public function testAFileThatSaysNoModeRefusesTheStartup(string $contents, string $reason): void
    {
        file_put_contents($this->stateFile(), $contents);

        $this->expectException(NodePlacementModeUnreadableException::class);
        $this->expectExceptionMessage($reason);
        new NodePlacementModeStore()->load();
    }

    public function testTheLowestRevisionAFileMayCarryIsZero(): void
    {
        file_put_contents($this->stateFile(), '{"version":1,"mode":"open","revision":0}');

        $this->assertSame(0, new NodePlacementModeStore()->load()?->revision);
    }

    public function testAFileTheDaemonMayNotReadRefusesTheStartup(): void
    {
        new NodePlacementModeStore()->save(new NodePlacementModeState(NodePlacementMode::Blocked, 3));
        $this->assertTrue(chmod($this->stateFile(), 0000));

        // Root reads a file of any mode, so the case runs as somebody else, as in EnvAccessorTest.
        $originalUid = posix_geteuid();
        if ($originalUid === 0) {
            $nobody = posix_getpwnam('nobody');
            $this->assertIsArray($nobody);
            $this->assertTrue(posix_seteuid($nobody['uid']));
        }

        try {
            new NodePlacementModeStore()->load();
            $this->fail('A file the daemon may not read must refuse the startup');
        } catch (NodePlacementModeUnreadableException $refusal) {
            $this->assertStringContainsString('cannot be read', $refusal->getMessage());
        } finally {
            $this->assertTrue(posix_seteuid($originalUid));
        }
    }

    /**
     * @return string Absolute path of the state file
     */
    private function stateFile(): string
    {
        return $this->logDirectory . '/' . NodePlacementModeStore::FILE_NAME;
    }
}
