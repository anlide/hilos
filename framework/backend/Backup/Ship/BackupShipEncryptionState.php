<?php

declare(strict_types=1);

namespace Hilos\Backup\Ship;

/**
 * BackupShipEncryptionState - what the recipients setting allows the leaving copy to be.
 *
 * Three answers and not two, because "no fingerprint" covers two opposite installations: one that
 * was never told to encrypt and ships in the clear exactly as before, and one that was told to and
 * cannot. Read as one, the second would ship the very clear copy it was configured against. The
 * value lives inside one pass ({@see BackupShipEncryption}) and never reaches the wire or a file.
 */
enum BackupShipEncryptionState
{
    /** No recipients file is configured: the copy leaves in the clear, as it always did. */
    case OFF;

    /**
     * A recipients file is configured and names no usable key - unreadable, missing, or empty once
     * comments and blank lines are dropped. Nothing leaves at all.
     */
    case UNUSABLE;

    /** A recipients file names at least one key: the copy leaves as ciphertext to that set. */
    case READY;
}
