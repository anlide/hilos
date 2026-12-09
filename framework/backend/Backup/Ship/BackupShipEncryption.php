<?php

declare(strict_types=1);

namespace Hilos\Backup\Ship;

use Hilos\Constants\EnvConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\FsException;
use Hilos\Fs\FsPath;
use Hilos\Hilos;

/**
 * BackupShipEncryption - the encryption permission one shipping pass runs under, read once.
 *
 * The recipients file is read once per pass, and everything the pass decides comes from that one
 * reading: whether a driver exists at all, which step the planner starts with, which archive the
 * push step sends, and the mark the copy is recorded with. Read again per question, a file
 * rewritten in between - an operator's non-atomic save, a permission change - answers two
 * questions of one pass differently, and the worst of those mixtures ships the stored archive in
 * the clear under a setting that exists to prevent exactly that.
 *
 * A null {@see self::fingerprint()} does NOT mean "off": it is null in {@see BackupShipEncryptionState::OFF}
 * and in {@see BackupShipEncryptionState::UNUSABLE} alike, and the two lead to opposite copies.
 * Whoever decides the shape of a copy reads {@see self::$state}.
 *
 * A pass that started in {@see BackupShipEncryptionState::READY} goes to its end on this snapshot:
 * a recipients file spoiled mid-pass does not cut a copy already under way, and the next pass
 * reads the file afresh and refuses.
 */
final class BackupShipEncryption
{
    /**
     * @param BackupShipEncryptionState $state What the recipients setting allows the copy to be
     * @param ?BackupArchiveEncryptor $encryptor Encryptor over the read set; non-null only when ready
     */
    private function __construct(
        public readonly BackupShipEncryptionState $state,
        private readonly ?BackupArchiveEncryptor $encryptor,
    ) {
    }

    /**
     * Reads the recipients setting and its file - the one place in the tree that does either.
     *
     * An empty path is the absence of encryption; a file that is configured and cannot be read,
     * or names no key once comments and blank lines are dropped, is the unusable state rather than
     * a crash, the way an unpinned ssh receiver already is.
     *
     * @return self Snapshot of the setting as it stands now
     * @throws EnvException When the recipients path is malformed, uncataloged, or unreadable as a string
     */
    public static function fromEnv(): self
    {
        $path = trim(Hilos::$env[EnvConstants::BACKUP_SHIP_ENCRYPT_RECIPIENTS]->string());
        if ($path === '') {
            return self::off();
        }

        try {
            $contents = FsPath::read($path);
        } catch (FsException) {
            return self::unusable();
        }

        $encryptor = BackupArchiveEncryptor::fromRecipientsFile($contents);
        if ($encryptor === null) {
            return self::unusable();
        }

        return self::ready($encryptor);
    }

    /**
     * No recipients file is configured.
     *
     * @return self Snapshot of an installation that ships in the clear
     */
    public static function off(): self
    {
        return new self(BackupShipEncryptionState::OFF, null);
    }

    /**
     * A recipients file is configured and names no usable key.
     *
     * @return self Snapshot of an installation that ships nothing
     */
    public static function unusable(): self
    {
        return new self(BackupShipEncryptionState::UNUSABLE, null);
    }

    /**
     * A recipients file names a usable set.
     *
     * @param BackupArchiveEncryptor $encryptor Encryptor over that set
     * @return self Snapshot of an installation that ships ciphertext
     */
    public static function ready(BackupArchiveEncryptor $encryptor): self
    {
        return new self(BackupShipEncryptionState::READY, $encryptor);
    }

    /**
     * The encryptor of this pass.
     *
     * @return ?BackupArchiveEncryptor Encryptor when ready, null in the other two states
     */
    public function encryptor(): ?BackupArchiveEncryptor
    {
        return $this->encryptor;
    }

    /**
     * The mark of the recipient set this pass encrypts to.
     *
     * Null in both other states, so it is a value to record and compare, never a test of whether
     * the copy is encrypted: that is {@see self::$state}.
     *
     * @return ?string Digest of the recipient set when ready, null otherwise
     */
    public function fingerprint(): ?string
    {
        return $this->encryptor?->fingerprint();
    }
}
