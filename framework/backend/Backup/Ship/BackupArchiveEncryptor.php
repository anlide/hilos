<?php

declare(strict_types=1);

namespace Hilos\Backup\Ship;

use Hilos\Backup\BackupCreator;

/**
 * BackupArchiveEncryptor - turns the copy that leaves this machine into ciphertext.
 *
 * A driver seam shaped like the shippers beside it: it BUILDS the command and never runs it, so
 * every argument `age` will see is asserted in a unit test without a key, a link or a receiver.
 * The binary is external for the same reason `mysqldump`, `tar` and `rsync` are - an archive of
 * gigabytes cannot travel through the memory of the monopoly agent that is also running the
 * schedule and the restore - and the format is `age`'s own, so whoever holds the private key
 * decrypts the copy with a stranger's binary on a day this installation no longer exists.
 *
 * Only the copy is encrypted; the stored archive never is. The private half of the key does not
 * live on this machine at all, which is what makes a break-in unable to read what has already
 * left - and, deliberately, what makes a framework-side restore from the remote copy impossible.
 *
 * It touches neither the environment nor the disk: it is built from the contents of the
 * recipients file, read once per pass by {@see BackupShipEncryption}, the snapshot that also
 * tells a configured-and-unusable file apart from none at all. The recipient list, its
 * fingerprint and the argv are all derived from that one value, so what the copy is recorded as
 * and whom `age` encrypts it to cannot come from two readings of the file.
 */
final class BackupArchiveEncryptor
{
    /** Encryption binary; the image requirement this seam adds to a deployment. */
    public const string BINARY = 'age';

    /**
     * Temp-name discriminator of the staged ciphertext, keeping it clear of the create path's own
     * `.tmp-<base>-<pid>` artifacts, which {@see BackupCreator} sweeps by that prefix alone.
     */
    public const string TEMP_KIND = 'shipenc';

    /**
     * How much of the recipient digest is kept. Enough that two deployed recipient sets do not
     * collide, short enough to sit in a sidecar and an index row as a readable mark; it names a
     * set this installation configured, not a secret, so nothing rests on its width.
     */
    private const int FINGERPRINT_LENGTH = 12;

    /**
     * @param list<string> $recipients Normalized recipient set, in the order its fingerprint is taken over
     * @param string $fingerprint Digest of that set
     */
    private function __construct(
        private readonly array $recipients,
        private readonly string $fingerprint,
    ) {
    }

    /**
     * Builds the encryptor over the set a recipients file names.
     *
     * Null when the file names no key once blank lines and comments are dropped: the snapshot
     * reads that as the unusable state ({@see BackupShipEncryptionState::UNUSABLE}) and ships
     * nothing, because a clear copy is the exposure the file was configured against.
     *
     * @param string $contents Raw recipients file
     * @return ?self Encryptor over the named set, or null when the file names none
     */
    public static function fromRecipientsFile(string $contents): ?self
    {
        $recipients = self::normalize($contents);
        if ($recipients === []) {
            return null;
        }

        return new self($recipients, substr(hash('sha256', implode("\n", $recipients)), 0, self::FINGERPRINT_LENGTH));
    }

    /**
     * Where the staged ciphertext of one archive is written.
     *
     * A DIRECTORY holding one file rather than a temp file with a suffix, because the push step
     * names the file on the receiver by the basename of what it sends: the ciphertext has to
     * carry the FINAL name already, and a name has room for only one of the two roles.
     *
     * @param string $scopeDir Absolute path of the local scope directory
     * @param string $base Archive base name, without the extension
     * @param int $pid Pid of the process staging it, keeping two runs apart
     * @return string Absolute path of the staging directory
     */
    public static function stageDir(string $scopeDir, string $base, int $pid): string
    {
        return self::stageDirPrefix($scopeDir, $base) . $pid;
    }

    /**
     * What every staging directory of one archive starts with, whichever process made it.
     *
     * The one spelling of the name, so the sweep that reclaims a dead pass's directory and the
     * call that creates a live one cannot drift apart: the pid is the only difference between
     * them, and a sweep looking for a prefix of its own would stop matching the day the name
     * changes.
     *
     * @param string $scopeDir Absolute path of the local scope directory
     * @param string $base Archive base name, without the extension
     * @return string Absolute path prefix the pid is appended to
     */
    public static function stageDirPrefix(string $scopeDir, string $base): string
    {
        return $scopeDir . '/' . BackupCreator::TEMP_PREFIX . self::TEMP_KIND . '-' . $base . '-';
    }

    /**
     * The staged ciphertext inside {@see self::stageDir()}, under the name the receiver will see.
     *
     * @param string $scopeDir Absolute path of the local scope directory
     * @param string $base Archive base name, without the extension
     * @param int $pid Pid of the process staging it
     * @return string Absolute path of the staged archive
     */
    public static function stagedArchivePath(string $scopeDir, string $base, int $pid): string
    {
        return self::stageDir($scopeDir, $base, $pid) . '/' . $base . BackupCreator::ARCHIVE_EXTENSION;
    }

    /**
     * The mark of the recipient set this copy is encrypted to.
     *
     * Recorded beside the shipping outcome, and compared with the mark a stored copy carries: that
     * comparison is the whole of what makes turning a key on, off, or over re-send the store,
     * without a migration command of its own.
     *
     * @return string Digest of the normalized recipient set
     */
    public function fingerprint(): string
    {
        return $this->fingerprint;
    }

    /**
     * Builds the command encrypting one stored archive into a staged ciphertext.
     *
     * Built and not run, exactly as {@see BackupShipperInterface} builds its transfers: argv
     * entries handed to the kernel with no shell in between, so nothing in a path or a recipient
     * can be read as syntax. Each recipient is its own entry right after its own `-r`, in the
     * order the fingerprint is taken over; the recipients file is not named at all, so `age`
     * cannot read a set other than the one this copy is recorded as encrypted to.
     *
     * @param string $sourcePath Absolute path of the stored archive, which is left untouched
     * @param string $targetPath Absolute path the ciphertext is written to
     * @return BackupShipCommand Ready-to-spawn encryption command
     */
    public function encryptCommand(string $sourcePath, string $targetPath): BackupShipCommand
    {
        $args = [];
        foreach ($this->recipients as $recipient) {
            $args[] = '-r';
            $args[] = $recipient;
        }

        return new BackupShipCommand(self::BINARY, [...$args, '-o', $targetPath, $sourcePath]);
    }

    /**
     * Reduces a recipients file to the set it names.
     *
     * Blank lines and `#` comments are dropped and the rest is sorted, so the fingerprint answers
     * "which keys" and not "how the file is laid out": reordering the lines or annotating them
     * would otherwise re-send the whole store for nothing.
     *
     * @param string $contents Raw recipients file
     * @return list<string> Recipients, trimmed, sorted, and without comments
     */
    private static function normalize(string $contents): array
    {
        $recipients = [];
        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $recipients[] = $trimmed;
        }
        sort($recipients);

        return $recipients;
    }
}
