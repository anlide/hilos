<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Backup\Ship\BackupShipEncryption;
use Hilos\Backup\Ship\BackupShipEncryptionState;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Hilos;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the one reading of the recipients setting a shipping pass runs on.
 *
 * Every case is an operator's honest configuration - no value, a file that is empty, commented
 * out, or not where the value says, and a file naming a key - and the answer is one of three
 * states. The two that carry no fingerprint are asserted apart on purpose: reading one as the
 * other is either a clear copy leaving under a key, or an installation that never asked for
 * encryption shipping nothing.
 */
final class BackupShipEncryptionTest extends TestCase
{
    private string $recipientsPath = '';

    private ?EnvAccessor $previousEnv = null;

    protected function setUp(): void
    {
        $this->recipientsPath = sys_get_temp_dir() . '/hilos-age-' . getmypid() . '-' . uniqid() . '.txt';
        $this->previousEnv = Hilos::$env;
        Hilos::$env = new EnvAccessor(EnvCatalogStub::class);
    }

    protected function tearDown(): void
    {
        if (is_file($this->recipientsPath)) {
            unlink($this->recipientsPath);
        }
        Hilos::$env = $this->previousEnv;
    }

    public function testNoRecipientsAtAllIsTheAbsenceOfEncryptionRatherThanARefusal(): void
    {
        // An unset value must read as "ships in the clear, exactly as before", not as a refusal:
        // that is what keeps an installation that never configured a key working untouched.
        putenv(EnvConstants::BACKUP_SHIP_ENCRYPT_RECIPIENTS->name . '=');

        $encryption = BackupShipEncryption::fromEnv();

        $this->assertSame(BackupShipEncryptionState::OFF, $encryption->state);
        $this->assertNull($encryption->encryptor());
        $this->assertNull($encryption->fingerprint());
    }

    public function testAFileNamingNoKeyIsConfiguredAndUnusable(): void
    {
        // A file saved empty, left with only a comment, or padded with blanks: the operator asked
        // for encryption and named nobody to encrypt to, so nothing may leave.
        foreach (['', "\n", "# only a comment\n", '   '] as $contents) {
            file_put_contents($this->recipientsPath, $contents);
            putenv(EnvConstants::BACKUP_SHIP_ENCRYPT_RECIPIENTS->name . '=' . $this->recipientsPath);

            $encryption = BackupShipEncryption::fromEnv();

            $this->assertSame(BackupShipEncryptionState::UNUSABLE, $encryption->state);
            $this->assertNull($encryption->encryptor());
            $this->assertNull($encryption->fingerprint());
        }
    }

    public function testAFileThatIsNotThereIsConfiguredAndUnusable(): void
    {
        // A mistyped path or a file not yet copied onto the machine.
        putenv(EnvConstants::BACKUP_SHIP_ENCRYPT_RECIPIENTS->name . '=' . $this->recipientsPath . '-gone');

        $encryption = BackupShipEncryption::fromEnv();

        $this->assertSame(BackupShipEncryptionState::UNUSABLE, $encryption->state);
        $this->assertNull($encryption->encryptor());
        $this->assertNull($encryption->fingerprint());
    }

    public function testAFileNamingAKeyIsReadyWithItsEncryptorAndItsMark(): void
    {
        file_put_contents($this->recipientsPath, "# backups key\nage1bbb\nage1aaa\n");
        putenv(EnvConstants::BACKUP_SHIP_ENCRYPT_RECIPIENTS->name . '=' . $this->recipientsPath);

        $encryption = BackupShipEncryption::fromEnv();

        $this->assertSame(BackupShipEncryptionState::READY, $encryption->state);
        $encryptor = $encryption->encryptor();
        $this->assertNotNull($encryptor);
        // The snapshot's mark is its encryptor's: what the copy is recorded as and whom it is
        // encrypted to come from the one reading.
        $this->assertSame($encryptor->fingerprint(), $encryption->fingerprint());
        $this->assertSame(
            ['-r', 'age1aaa', '-r', 'age1bbb', '-o', '/staged/a.tar.gz', '/stored/a.tar.gz'],
            $encryptor->encryptCommand('/stored/a.tar.gz', '/staged/a.tar.gz')->args,
        );
    }

    public function testTheNamedConstructorsCarryTheirOwnState(): void
    {
        $this->assertSame(BackupShipEncryptionState::OFF, BackupShipEncryption::off()->state);
        $this->assertSame(BackupShipEncryptionState::UNUSABLE, BackupShipEncryption::unusable()->state);
        $this->assertNull(BackupShipEncryption::off()->encryptor());
        $this->assertNull(BackupShipEncryption::unusable()->encryptor());
    }
}
