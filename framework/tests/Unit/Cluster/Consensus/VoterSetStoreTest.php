<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Consensus;

use Closure;
use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Consensus\VoterSetState;
use Hilos\Cluster\Consensus\VoterSetStore;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Fs\Exception\DirectoryNotFoundException;
use Hilos\Fs\Exception\FileMoveException;
use Hilos\Fs\Exception\FileNotFoundException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The published voter set file is the only local restart source.
 */
final class VoterSetStoreTest extends TestCase
{
    private const string FILE_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string FILE_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string FILE_C = 'cccccccccccccccccccccccccccccccc';
    private const string LOCAL_FILE = 'dddddddddddddddddddddddddddddddd';

    private string $directory;
    private ?EnvAccessor $previousEnv;
    private string|false $previousLogPath;

    /**
     * @return iterable<string, array{string}> One damaged snapshot per case
     */
    public static function invalidSnapshots(): iterable
    {
        yield 'truncated JSON' => ['{"version":1'];
        yield 'top-level list' => ['[]'];

        $first = self::firstState()->toArray();
        $record = $first[VoterSetState::FIELD_RECORD];
        $pair = $record[VoterSetRecord::FIELD_VOTERS][0];

        foreach ([
            'unknown file version' => [VoterSetState::FIELD_VERSION => 2],
            'string file version' => [VoterSetState::FIELD_VERSION => '1'],
            'uppercase file ID' => [VoterPair::FIELD_FILE_ID => strtoupper(self::FILE_B)],
            'extra state field' => ['description' => 'voter set'],
            'floating current term' => [VoterSetState::FIELD_CURRENT_TERM => 0.5],
            'negative current term' => [VoterSetState::FIELD_CURRENT_TERM => -1],
            'vote in term zero' => [VoterSetState::FIELD_VOTED_FOR => $pair],
            'list standing for record' => [VoterSetState::FIELD_RECORD => array_values($record)],
        ] as $case => $changes) {
            yield $case => [json_encode(array_replace($first, $changes), JSON_THROW_ON_ERROR)];
        }

        $missingVote = $first;
        unset($missingVote[VoterSetState::FIELD_VOTED_FOR]);
        $missingVote['vote'] = null;
        yield 'misspelled nullable votedFor' => [json_encode($missingVote, JSON_THROW_ON_ERROR)];

        foreach ([
            'extra record field' => ['comment' => 'first set'],
            'negative record term' => [VoterSetRecord::FIELD_TERM => -1],
            'string record term' => [VoterSetRecord::FIELD_TERM => '0'],
            'record term ahead of current term' => [VoterSetRecord::FIELD_TERM => 1],
            'record number below one' => [VoterSetRecord::FIELD_NUMBER => 0],
            'string record number' => [VoterSetRecord::FIELD_NUMBER => '1'],
            'first record with a change' => [VoterSetRecord::FIELD_CHANGE_ID => 'change-1'],
            'empty list of voters' => [VoterSetRecord::FIELD_VOTERS => []],
            'numbered object standing for list' => [VoterSetRecord::FIELD_VOTERS => (object)[$pair]],
            'string standing for voter pair' => [VoterSetRecord::FIELD_VOTERS => ['node-a']],
            'pair has an extra field' => [VoterSetRecord::FIELD_VOTERS => [$pair + ['comment' => 'first voter']]],
            'pair has an empty name' => [VoterSetRecord::FIELD_VOTERS => [array_replace($pair, [VoterPair::FIELD_NODE_ID => ''])]],
            'pair has a numeric name' => [VoterSetRecord::FIELD_VOTERS => [array_replace($pair, [VoterPair::FIELD_NODE_ID => 42])]],
            'pair has a short file ID' => [VoterSetRecord::FIELD_VOTERS => [array_replace($pair, [VoterPair::FIELD_FILE_ID => 'aaaa'])]],
            'repeated voter name' => [
                VoterSetRecord::FIELD_VOTERS => [$pair, array_replace($pair, [VoterPair::FIELD_FILE_ID => self::FILE_C])],
            ],
            'repeated voter file ID' => [
                VoterSetRecord::FIELD_VOTERS => [$pair, array_replace($pair, [VoterPair::FIELD_NODE_ID => 'node-c'])],
            ],
            'unordered voter names' => [
                VoterSetRecord::FIELD_VOTERS => [new VoterPair('node-c', self::FILE_C)->toArray(), $pair],
            ],
        ] as $case => $changes) {
            $snapshot = array_replace($first, [VoterSetState::FIELD_RECORD => array_replace($record, $changes)]);
            yield $case => [json_encode($snapshot, JSON_THROW_ON_ERROR)];
        }

        $missingChange = $record;
        unset($missingChange[VoterSetRecord::FIELD_CHANGE_ID]);
        $missingChange['change'] = null;
        yield 'misspelled nullable changeId' => [
            json_encode(array_replace($first, [VoterSetState::FIELD_RECORD => $missingChange]), JSON_THROW_ON_ERROR),
        ];

        $later = self::laterState()->toArray();
        $record = $later[VoterSetState::FIELD_RECORD];
        foreach ([
            'later record in term zero' => [VoterSetRecord::FIELD_TERM => 0],
            'later record without a change' => [VoterSetRecord::FIELD_CHANGE_ID => null],
            'later record with an empty change' => [VoterSetRecord::FIELD_CHANGE_ID => ''],
            'later record with a numeric change' => [VoterSetRecord::FIELD_CHANGE_ID => 7],
        ] as $case => $changes) {
            $snapshot = array_replace($later, [VoterSetState::FIELD_RECORD => array_replace($record, $changes)]);
            yield $case => [json_encode($snapshot, JSON_THROW_ON_ERROR)];
        }

        $later[VoterSetState::FIELD_VOTED_FOR] = 'node-b';
        yield 'invalid saved vote shape' => [json_encode($later, JSON_THROW_ON_ERROR)];
    }

    /**
     * @return iterable<string, array{string, string, string, bool}> Operation, file role, error fragment and whether the replacement is visible
     */
    public static function publicationFailures(): iterable
    {
        yield 'temporary open' => ['open', 'temporary', 'Cannot open temporary file', false];
        yield 'short write' => ['write', 'temporary', 'Cannot write the whole temporary file', false];
        yield 'file flush' => ['flush', 'temporary', 'Cannot flush temporary file', false];
        yield 'file sync' => ['sync', 'temporary', 'Cannot synchronize', false];
        yield 'file close' => ['close', 'temporary', 'Cannot close', false];
        yield 'rename' => ['rename', 'final', 'Cannot move', false];
        yield 'directory open' => ['open', 'directory', 'Cannot open directory', true];
        yield 'directory sync' => ['sync', 'directory', 'Cannot synchronize', true];
        yield 'directory close' => ['close', 'directory', 'Cannot close', true];
    }

    /**
     * @return iterable<string, array{string, class-string}> Filesystem condition and underlying refusal
     */
    public static function unreadablePaths(): iterable
    {
        yield 'parent is a regular file' => ['parent', DirectoryNotFoundException::class];
        yield 'final name is a directory' => ['directory', FileNotFoundException::class];
        yield 'final file read fails' => ['read', FileReadException::class];
        yield 'final name links to the unpublished file' => ['link', FileReadException::class];
    }

    public function testTheWholeSnapshotIsReadBackAndSavedAgain(): void
    {
        $store = new VoterSetStore();
        $store->save(self::firstState());
        $this->assertEquals(self::firstState(), $store->load());

        $store->save(self::laterState());
        $restored = new VoterSetStore()->load();
        $this->assertNotNull($restored);
        $this->assertEquals(self::laterState(), $restored);

        new VoterSetStore()->save($restored);
        $expected = '{"version":1,"fileId":"dddddddddddddddddddddddddddddddd","currentTerm":5,'
            . '"votedFor":{"nodeId":"node-b","fileId":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"},'
            . '"record":{"term":4,"number":2,"voters":[{"nodeId":"node-a","fileId":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"},'
            . '{"nodeId":"node-c","fileId":"cccccccccccccccccccccccccccccccc"}],"changeId":"change-2"}}';
        $this->assertSame($expected, file_get_contents($this->stateFile()));
        $this->assertSame([VoterSetStore::FILE_NAME], FsPath::entries($this->directory));
    }

    public function testMissingStateAndAStaleTemporaryFileAreTreatedAsAbsence(): void
    {
        $store = new VoterSetStore();
        $this->assertNull($store->load());

        file_put_contents($this->stateFile() . '.tmp', json_encode(self::laterState()->toArray(), JSON_THROW_ON_ERROR));
        $this->assertNull($store->load());

        $store->save(self::firstState());
        $this->assertEquals(self::firstState(), new VoterSetStore()->load());
        $this->assertFileDoesNotExist($this->stateFile() . '.tmp');
    }

    /**
     * @param string $fileContents The damaged snapshot
     */
    #[DataProvider('invalidSnapshots')]
    public function testAnInvalidSnapshotRefusesToLoad(string $fileContents): void
    {
        file_put_contents($this->stateFile(), $fileContents);

        $this->expectException(FileReadException::class);
        $this->expectExceptionMessage('Invalid voter set state');
        new VoterSetStore()->load();
    }

    /**
     * @param string $condition The filesystem condition to arrange
     * @param class-string $cause The underlying refusal type
     */
    #[DataProvider('unreadablePaths')]
    public function testAnUnreadablePathDoesNotCountAsAbsence(string $condition, string $cause): void
    {
        $read = null;
        if ($condition === 'parent') {
            $parent = $this->directory . '/ordinary-file';
            file_put_contents($parent, 'log directory was not created');
            putenv(EnvConstants::DAEMON_LOG_FILE->name . '=' . $parent . '/daemon.log');
        } elseif ($condition === 'directory') {
            mkdir($this->stateFile());
        } elseif ($condition === 'link') {
            $temporary = $this->stateFile() . '.tmp';
            file_put_contents($temporary, json_encode(self::laterState()->toArray(), JSON_THROW_ON_ERROR));
            symlink($temporary, $this->stateFile());
        } else {
            new VoterSetStore()->save(self::firstState());
            $read = static fn(string $path): string => throw new FileReadException("Cannot read file: {$path}");
        }

        try {
            new VoterSetStore()->load($read);
            $this->fail('The store must refuse to load');
        } catch (FileReadException $e) {
            $this->assertInstanceOf($cause, $e->getPrevious() ?? $e);
        }
    }

    /**
     * @param string $operation The operation that fails
     * @param string $file Which of the two files or the directory is affected
     * @param string $message Error fragment identifying the failed step
     * @param bool $replaced Whether rename already happened
     */
    #[DataProvider('publicationFailures')]
    public function testEveryPublicationFailureIsReported(string $operation, string $file, string $message, bool $replaced): void
    {
        $store = new VoterSetStore();
        $store->save(self::firstState());
        $failedPath = match ($file) {
            'temporary' => $this->stateFile() . '.tmp',
            'final' => $this->stateFile(),
            'directory' => $this->directory,
        };

        $run = static function (string $step, string $path, Closure $perform) use ($operation, $failedPath): mixed {
            if ($step === 'rename' && $operation === $step && $path === $failedPath) {
                FsPath::move($path . '.absent', $path);
            }
            if ($path === $failedPath && ($operation === $step || ($operation === 'write' && $step === 'close'))) {
                if ($step === 'close') {
                    $perform();
                }

                return $step === 'write' ? 1 : false;
            }

            return $perform();
        };

        try {
            $store->save(self::laterState(), $run);
            $this->fail('The store must report the failed step');
        } catch (FileWriteException | FileMoveException $e) {
            $this->assertInstanceOf($operation === 'rename' ? FileMoveException::class : FileWriteException::class, $e);
            $this->assertStringContainsString($message, $e->getMessage());
        }

        $this->assertEquals($replaced ? self::laterState() : self::firstState(), new VoterSetStore()->load());
    }

    public function testAFormerDirectorySyncFailureCanBeRepairedByResavingTheReadState(): void
    {
        $directory = $this->directory;
        $run = static fn(string $step, string $path, Closure $perform): mixed =>
            $step === 'sync' && $path === $directory ? false : $perform();

        $state = self::laterState();
        try {
            new VoterSetStore()->save($state, $run);
            $this->fail('Rename alone must not confirm durability');
        } catch (FileWriteException $e) {
            $this->assertStringContainsString('Cannot synchronize', $e->getMessage());
        }

        $restarted = new VoterSetStore();
        $restored = $restarted->load();
        $this->assertEquals($state, $restored);
        $this->assertNotNull($restored);
        $restarted->save($restored);
        $this->assertEquals($state, new VoterSetStore()->load());
        $this->assertFileDoesNotExist($this->stateFile() . '.tmp');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = (string)tempnam(sys_get_temp_dir(), 'hilos-voter-set-');
        unlink($this->directory);
        mkdir($this->directory);
        $this->previousEnv = Hilos::$env ?? null;
        $this->previousLogPath = getenv(EnvConstants::DAEMON_LOG_FILE->name);
        Hilos::$env = new EnvAccessor();
        putenv(EnvConstants::DAEMON_LOG_FILE->name . '=' . $this->directory . '/daemon.log');
    }

    protected function tearDown(): void
    {
        foreach (FsPath::entries($this->directory) as $entry) {
            $path = $this->directory . '/' . $entry;
            if (is_dir($path)) {
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($this->directory);

        $variable = EnvConstants::DAEMON_LOG_FILE->name;
        putenv($this->previousLogPath === false ? $variable : $variable . '=' . $this->previousLogPath);
        Hilos::$env = $this->previousEnv;

        parent::tearDown();
    }

    /**
     * @return VoterSetState First assembly, with neither an election nor a change
     */
    private static function firstState(): VoterSetState
    {
        return new VoterSetState(self::FILE_A, 0, null, new VoterSetRecord(0, 1, [new VoterPair('node-a', self::FILE_A)], null));
    }

    /**
     * @return VoterSetState Changed roster, with the local file and the previous candidate outside the set
     */
    private static function laterState(): VoterSetState
    {
        $voters = [new VoterPair('node-a', self::FILE_A), new VoterPair('node-c', self::FILE_C)];

        return new VoterSetState(
            self::LOCAL_FILE,
            5,
            new VoterPair('node-b', self::FILE_B),
            new VoterSetRecord(4, 2, $voters, 'change-2'),
        );
    }

    /**
     * @return string Absolute path of the published snapshot
     */
    private function stateFile(): string
    {
        return $this->directory . '/' . VoterSetStore::FILE_NAME;
    }
}
