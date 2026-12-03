<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Backup\Agent\BackupJournalSnapshotOutcome;
use Hilos\Backup\Agent\DTO\BackupJournalSnapshotPreparedSignalData;
use Hilos\Backup\Agent\DTO\ChangeLogArchiverPrepareBackupSignalData;
use Hilos\Core\Exception\InvalidFormatException;
use JsonException;
use PHPUnit\Framework\TestCase;

/**
 * Round trips of the request and the answer a full backup exchanges with the archive owner (HIL-2393).
 *
 * Both cross the worker link, and the peer link when the owner runs on another node, so each is read
 * back from what the other side received. The answer is matched to its attempt by both ids, so an id
 * lost on the way would leave the backup waiting for an answer that came.
 */
final class BackupJournalSnapshotSignalDataTest extends TestCase
{
    private const string REQUEST = '4f2a9c1e';
    private const string BACKUP = '2026-12-02_031500_full';
    private const string MONTH = '2026-03';

    /**
     * @throws JsonException When a fixture payload cannot be encoded or decoded
     */
    public function testThePrepareRequestComesBackWhole(): void
    {
        $received = ChangeLogArchiverPrepareBackupSignalData::fromArray(
            self::overTheWire((new ChangeLogArchiverPrepareBackupSignalData(self::REQUEST, self::BACKUP))->toArray()),
        );

        self::assertSame(self::REQUEST, $received->requestId);
        self::assertSame(self::BACKUP, $received->backupId);
    }

    public function testAPrepareRequestWithoutItsAttemptIsRefused(): void
    {
        $this->expectException(InvalidFormatException::class);

        ChangeLogArchiverPrepareBackupSignalData::fromArray([ChangeLogArchiverPrepareBackupSignalData::backupId => self::BACKUP]);
    }

    /**
     * @throws JsonException When a fixture payload cannot be encoded or decoded
     */
    public function testAReadyAnswerComesBackWithoutAMonth(): void
    {
        $sent = new BackupJournalSnapshotPreparedSignalData(self::REQUEST, self::BACKUP, BackupJournalSnapshotOutcome::Ready, null);

        $received = BackupJournalSnapshotPreparedSignalData::fromArray(self::overTheWire($sent->toArray()));

        self::assertSame(self::REQUEST, $received->requestId);
        self::assertSame(self::BACKUP, $received->backupId);
        self::assertSame(BackupJournalSnapshotOutcome::Ready, $received->outcome);
        self::assertNull($received->month);
        self::assertSame('ready', $sent->toArray()[BackupJournalSnapshotPreparedSignalData::outcome]);
    }

    /**
     * @throws JsonException When a fixture payload cannot be encoded or decoded
     */
    public function testAStuckAnswerComesBackWithItsMonth(): void
    {
        $sent = new BackupJournalSnapshotPreparedSignalData(self::REQUEST, self::BACKUP, BackupJournalSnapshotOutcome::Stuck, self::MONTH);

        $received = BackupJournalSnapshotPreparedSignalData::fromArray(self::overTheWire($sent->toArray()));

        self::assertSame(self::REQUEST, $received->requestId);
        self::assertSame(self::BACKUP, $received->backupId);
        self::assertSame(BackupJournalSnapshotOutcome::Stuck, $received->outcome);
        self::assertSame(self::MONTH, $received->month);
        self::assertSame('stuck', $sent->toArray()[BackupJournalSnapshotPreparedSignalData::outcome]);
    }

    public function testAnAnswerWithAnOutcomeOutsideTheSetIsRefused(): void
    {
        $this->expectException(InvalidFormatException::class);

        BackupJournalSnapshotPreparedSignalData::fromArray([
            BackupJournalSnapshotPreparedSignalData::requestId => self::REQUEST,
            BackupJournalSnapshotPreparedSignalData::backupId => self::BACKUP,
            BackupJournalSnapshotPreparedSignalData::outcome => 'done',
            BackupJournalSnapshotPreparedSignalData::month => null,
        ]);
    }

    public function testAStuckAnswerThatForgotItsMonthIsRefused(): void
    {
        $this->expectException(InvalidFormatException::class);

        new BackupJournalSnapshotPreparedSignalData(self::REQUEST, self::BACKUP, BackupJournalSnapshotOutcome::Stuck, null);
    }

    public function testAStuckAnswerWithADayInsteadOfAMonthIsRefused(): void
    {
        $this->expectException(InvalidFormatException::class);

        new BackupJournalSnapshotPreparedSignalData(self::REQUEST, self::BACKUP, BackupJournalSnapshotOutcome::Stuck, '2026-03-01');
    }

    public function testAReadyAnswerThatNamesAMonthIsRefused(): void
    {
        $this->expectException(InvalidFormatException::class);

        new BackupJournalSnapshotPreparedSignalData(self::REQUEST, self::BACKUP, BackupJournalSnapshotOutcome::Ready, self::MONTH);
    }

    /**
     * @param array<string, mixed> $payload Payload as the sender wrote it
     * @return array<string, mixed> Payload as the receiver decodes it
     * @throws JsonException When the payload cannot be encoded or decoded
     */
    private static function overTheWire(array $payload): array
    {
        $decoded = json_decode(json_encode($payload, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
