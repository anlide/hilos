<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Backup\Ship\BackupArchiveEncryptor;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the seam that turns the leaving copy into ciphertext.
 *
 * Asserted by argv and by fingerprint, with no key pair and no `age` binary anywhere: the seam
 * builds a command and never runs it, so this is where a wrong flag is caught. It is built from
 * the contents of a recipients file and reads neither the environment nor the disk, so neither
 * appears here; the reading and its three states are {@see BackupShipEncryptionTest}'s. What the
 * command actually does to an archive is proven once, by the integration run against a real
 * receiver.
 */
final class BackupArchiveEncryptorTest extends TestCase
{
    public function testTheCommandSpellsOutEveryArgumentAgeWillSee(): void
    {
        $command = $this->encryptor("age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpsw3xqq\n")
            ->encryptCommand('/var/backups/full/a.tar.gz', '/var/backups/full/.tmp-shipenc-a-7/a.tar.gz');

        $this->assertSame('age', $command->binary);
        $this->assertSame([
            '-r',
            'age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpsw3xqq',
            '-o',
            '/var/backups/full/.tmp-shipenc-a-7/a.tar.gz',
            '/var/backups/full/a.tar.gz',
        ], $command->args);
    }

    public function testEveryRecipientGetsItsOwnFlagInTheOrderTheFingerprintIsTakenOver(): void
    {
        // Written the way an operator might keep the file - newest key first, a note between the
        // two - and handed to age sorted, each value its own entry right after its own flag. The
        // file itself is never named, so age encrypts to exactly the set the copy is recorded as.
        $command = $this->encryptor("age1bbb\n# the old key, until the receiver is rotated\nage1aaa\n")
            ->encryptCommand('/var/backups/full/a.tar.gz', '/var/backups/full/.tmp-shipenc-a-7/a.tar.gz');

        $this->assertSame([
            '-r',
            'age1aaa',
            '-r',
            'age1bbb',
            '-o',
            '/var/backups/full/.tmp-shipenc-a-7/a.tar.gz',
            '/var/backups/full/a.tar.gz',
        ], $command->args);
    }

    public function testTheFingerprintNamesTheKeysAndNotTheLayoutOfTheFile(): void
    {
        // Reordering the lines, commenting them, or padding them changes nothing about who can
        // open the copy - and a fingerprint that moved would re-send the whole store for nothing.
        $plain = $this->encryptor("age1aaa\nage1bbb\n")->fingerprint();

        $this->assertSame($plain, $this->encryptor("age1bbb\nage1aaa\n")->fingerprint());
        $this->assertSame($plain, $this->encryptor("  age1bbb  \n\n# an operator's note\nage1aaa\n")->fingerprint());
        $this->assertSame($plain, $this->encryptor("age1aaa\r\nage1bbb\r\n")->fingerprint());
    }

    public function testTheFingerprintOfAKnownSetKeepsTheValueEveryStoredCopyCarries(): void
    {
        // Pinned by value, computed before the seam stopped reading the file itself: every copy
        // already across carries this mark, and a formula that moved would re-send the store.
        $this->assertSame('8227b8c6253e', $this->encryptor("age1aaa\nage1bbb\n")->fingerprint());
    }

    public function testAChangedRecipientSetChangesTheFingerprint(): void
    {
        // The other half of the same promise: adding or dropping a key is exactly the event that
        // has to re-send the store, because who can open the copy is now a different answer.
        $one = $this->encryptor("age1aaa\n")->fingerprint();

        $this->assertNotSame($one, $this->encryptor("age1aaa\nage1bbb\n")->fingerprint());
        $this->assertNotSame($one, $this->encryptor("age1ccc\n")->fingerprint());
    }

    public function testAFileNamingNoKeyBuildsNoEncryptor(): void
    {
        // The snapshot reads this null as "configured and unusable", never as "off".
        foreach (['', "\n", "# only a comment\n", '   '] as $contents) {
            $this->assertNull(BackupArchiveEncryptor::fromRecipientsFile($contents));
        }
    }

    public function testTheStagedCiphertextCarriesTheFinalNameInsideADirectoryOfItsOwn(): void
    {
        // The push names the file on the receiver by the basename of what it sends, so the
        // ciphertext has to be called what the archive is called - and a name has room for one
        // role, which is why the pid goes on the directory instead.
        $dir = BackupArchiveEncryptor::stageDir('/var/backups/full', '20260816-test-full', 4242);

        $this->assertSame('/var/backups/full/.tmp-shipenc-20260816-test-full-4242', $dir);
        $this->assertSame(
            $dir . '/20260816-test-full.tar.gz',
            BackupArchiveEncryptor::stagedArchivePath('/var/backups/full', '20260816-test-full', 4242),
        );
        // Invisible to the store scan, which globs '*' and so never sees a dotted name, and clear
        // of the create path's own `.tmp-<base>-` sweep.
        $this->assertStringStartsWith('/var/backups/full/.tmp-', $dir);
        $this->assertStringStartsWith(
            BackupArchiveEncryptor::stageDirPrefix('/var/backups/full', '20260816-test-full'),
            $dir,
        );
    }

    /**
     * Builds the encryptor over a recipients file's contents.
     *
     * @param string $contents Recipients file as an operator would write it
     * @return BackupArchiveEncryptor Encryptor over that set
     */
    private function encryptor(string $contents): BackupArchiveEncryptor
    {
        $encryptor = BackupArchiveEncryptor::fromRecipientsFile($contents);
        $this->assertNotNull($encryptor);

        return $encryptor;
    }
}
