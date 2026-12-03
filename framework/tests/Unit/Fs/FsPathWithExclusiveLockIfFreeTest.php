<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Fs;

use Hilos\Fs\Exception\FileWriteException;
use Hilos\Fs\FsPath;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

/**
 * Observe the one-attempt exclusive lock with a second descriptor, without another process or a pause.
 */
final class FsPathWithExclusiveLockIfFreeTest extends TestCase
{
    private string $directory;
    private string $lockPath;

    /** Prepare an empty directory; the lock file itself is created by the first attempt. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hilos-lock-if-free-' . uniqid('', true);
        $this->lockPath = $this->directory . DIRECTORY_SEPARATOR . '.hilos-framework.lock';
        FsPath::ensureDirectory($this->directory);
    }

    /** Remove the retained lock file and its temporary directory. */
    protected function tearDown(): void
    {
        if (is_file($this->lockPath)) {
            FsPath::delete($this->lockPath);
        }
        FsPath::removeDirectory($this->directory);

        parent::tearDown();
    }

    public function testAFreeLockRunsTheCallbackUnderAnExclusiveLockAndReleasesIt(): void
    {
        $value = new stdClass();
        $openStreams = count(get_resources('stream'));
        $observer = null;

        try {
            $returned = FsPath::withExclusiveLockIfFree($this->lockPath, function () use (&$observer, $value): stdClass {
                $this->assertSame(0, func_num_args());
                $observer = fopen($this->lockPath, 'c');
                $this->assertIsResource($observer);
                $this->assertFalse(flock($observer, LOCK_SH | LOCK_NB));

                return $value;
            }, 'held');

            $this->assertSame($value, $returned);
            $this->assertSame($openStreams + 1, count(get_resources('stream')));
            $this->assertTrue(flock($observer, LOCK_EX | LOCK_NB));
        } finally {
            if (is_resource($observer)) {
                fclose($observer);
            }
        }
    }

    public function testALockAnotherDescriptorHoldsAnswersHeldWithoutRunningTheCallback(): void
    {
        $holder = fopen($this->lockPath, 'c');
        $this->assertIsResource($holder);
        $this->assertTrue(flock($holder, LOCK_EX | LOCK_NB));
        $openStreams = count(get_resources('stream'));
        $held = new stdClass();

        try {
            $returned = FsPath::withExclusiveLockIfFree($this->lockPath, static fn (): never => self::fail('The callback must not run'), $held);

            $this->assertSame($held, $returned);
            $this->assertSame($openStreams, count(get_resources('stream')));
            $this->assertTrue(flock($holder, LOCK_UN));
            $this->assertSame('free', FsPath::withExclusiveLockIfFree($this->lockPath, static fn (): string => 'free', 'held'));
        } finally {
            fclose($holder);
        }
    }

    public function testACallbackFailureReleasesTheLockAndPassesThrough(): void
    {
        $failure = new RuntimeException('callback failed');

        try {
            FsPath::withExclusiveLockIfFree($this->lockPath, static fn (): never => throw $failure, 'held');
            $this->fail('The callback failure should pass through');
        } catch (RuntimeException $caught) {
            $this->assertSame($failure, $caught);
        }

        $this->assertSame('again', FsPath::withExclusiveLockIfFree($this->lockPath, static fn (): string => 'again', 'held'));
    }

    public function testAMissingDirectoryIsAWriteFailure(): void
    {
        $this->expectException(FileWriteException::class);

        FsPath::withExclusiveLockIfFree(
            $this->directory . DIRECTORY_SEPARATOR . 'absent' . DIRECTORY_SEPARATOR . 'file.lock',
            static fn (): never => self::fail('The callback must not run'),
            'held',
        );
    }
}
