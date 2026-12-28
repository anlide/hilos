<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\ProfileNotificationsPage;
use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Entity\Item\Identity;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Notification\DTO\NotificationPreferencesSectionData;
use Hilos\Socket\Worker\DTO\WorkerDbSyncUpdatedMessageDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Users\Agent\UserProfileMemory;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/** A real commit releases its DB-sync announcement to the worker's outgoing queue. */
final class ChatProfileNotificationsCommitIntegrationTest extends TestCase
{
    use ChatProfilePageOwnerFixture;

    /** A local email change refreshes only its current owner's tabs, including after an account handoff. */
    public function testCommittedEmailChangeRefreshesOnlyCurrentOwnerTabsAcrossHandoff(): void
    {
        $people = [];
        $journal = [];
        try {
            $this->prepareIntegrationEnvironment();
            $journal = TriggerFixtureState::journalBaseline();
            $people[] = $userId = self::person('Alex');
            $people[] = $otherId = self::person('Robin');
            $address = 'notifications-local-alex@example.test';
            $controlAddress = 'notifications-local-robin@example.test';
            $page = ProfileNotificationsPage::PAGE;

            $this->connect(self::FIRST, $userId);
            $this->connect(self::SECOND, $userId);
            $this->connect(self::FOREIGN_TAB, $otherId);
            $owner = $this->startOwner($userId, $page);
            $otherOwner = $this->startOwner($otherId, $page);
            $identity = ExecutionContext::run(
                new ExecutionFrame(agentId: $owner),
                static fn () => Hilos::$db->identities->createMagicLinkIdentity($userId, $address),
            );
            self::assertNotNull($identity->id);
            ExecutionContext::run(
                new ExecutionFrame(agentId: $otherOwner),
                static fn () => Hilos::$db->identities->createMagicLinkIdentity($otherId, $controlAddress),
            );
            $this->takeFrames();

            $this->subscribe($owner, self::FIRST, $page);
            $this->subscribe($owner, self::SECOND, $page);
            $this->subscribe($otherOwner, self::FOREIGN_TAB, $page);
            $initial = $this->notificationAnswers(self::FIRST, self::SECOND, self::FOREIGN_TAB);
            self::assertNotificationAddress($initial[self::FIRST], MailDeliveryChannel::NAME, true, $address);
            self::assertNotificationAddress($initial[self::SECOND], MailDeliveryChannel::NAME, true, $address);
            self::assertNotificationAddress($initial[self::FOREIGN_TAB], MailDeliveryChannel::NAME, true, $controlAddress);

            $updated = 'notifications-local-updated@example.test';
            $this->commitEmailChange($owner, $userId, $identity->id, $address, $updated);
            foreach ($this->notificationAnswers(self::FIRST, self::SECOND) as $tab => $answer) {
                self::assertSame(array_keys($initial[$tab]->data), array_keys($answer->data));
                self::assertNotificationAddress($answer, MailDeliveryChannel::NAME, true, $updated);
            }

            $this->bindFirst($otherId);
            $this->handoff($owner, $otherOwner, $page);
            self::assertSame((string)$otherId, Hilos::$sr->pageSubscription(self::FIRST)?->agentIndex);
            $switched = $this->notificationAnswers(self::FIRST)[self::FIRST];
            self::assertSame($otherId, $switched->data[ProfileNotificationsPage::NOTIFICATION_SECTION][NotificationPreferencesSectionData::userId]);
            self::assertNotificationAddress($switched, MailDeliveryChannel::NAME, true, $controlAddress);

            $latest = 'notifications-local-latest@example.test';
            $this->commitEmailChange($owner, $userId, $identity->id, $updated, $latest);
            $remaining = $this->notificationAnswers(self::SECOND)[self::SECOND];
            self::assertSame(array_keys($initial[self::SECOND]->data), array_keys($remaining->data));
            self::assertNotificationAddress($remaining, MailDeliveryChannel::NAME, true, $latest);
        } finally {
            FixtureCleanup::run(
                static function () use ($people, $journal): void {
                    $rows = [];
                    foreach ($people as $person) {
                        $rows[] = static fn () => Database::sql('DELETE FROM hilos_identity WHERE user_id = ?', [$person]);
                        $rows[] = static fn () => Database::sql('DELETE FROM hilos_session WHERE user_id = ?', [$person]);
                        $rows[] = static fn () => Database::sql('DELETE FROM hilos_user WHERE id = ?', [$person]);
                    }
                    TriggerFixtureState::cleanUpJournal($journal, ...$rows);
                },
                static fn () => Hilos::$db?->forgetLoadedDataForTest(),
                $this->releaseIntegrationEnvironment(...),
            );
        }
    }

    /**
     * @param string $owner Agent holding the address
     * @param int $userId Person changing their verified email
     * @param int $identityId Durable row the change must announce
     * @param string $from Current confirmed address
     * @param string $to New confirmed address
     */
    private function commitEmailChange(string $owner, int $userId, int $identityId, string $from, string $to): void
    {
        self::assertSame(1, ExecutionContext::run(
            new ExecutionFrame(agentId: $owner),
            static fn () => Database::transaction(
                Identity::getDatabaseName(),
                static fn () => Hilos::$db->identities->changeEmail($userId, $from, $to),
            ),
        ));

        $master = new class extends WorkerDaemonClient {
            /** @var list<WorkerDbSyncUpdatedMessageDTO> Updates the worker sends to its master */
            public array $updates = [];

            /** @param WorkerDTO|array<string, mixed> $data Frame of the worker */
            public function send(WorkerDTO|array $data): void
            {
                if ($data instanceof WorkerDbSyncUpdatedMessageDTO) {
                    $this->updates[] = $data;
                }
            }

            /** @return bool Whether the worker can drain the outgoing queue */
            public function isConnected(): bool
            {
                return true;
            }
        };
        $client = new ReflectionProperty(WorkerManager::class, 'daemonClient');
        $client->setValue($this->worker, $master);
        try {
            // The outgoing worker turn records the original diff and dispatches it to the local agents.
            $dispatch = new ReflectionMethod(WorkerManager::class, 'dispatchQueuedSignalsToDaemon');
            ExecutionContext::run(new ExecutionFrame(), fn () => $dispatch->invoke($this->worker));
        } finally {
            $client->setValue($this->worker, null);
        }

        self::assertCount(1, $master->updates);
        $fact = $master->updates[0]->signalData;
        self::assertSame(HilosDbContext::identities, $fact->collectionKey);
        self::assertSame((string)$identityId, $fact->idString);
        self::assertSame($to, $fact->row[Identity::identifier]);
        self::assertSame($from, $fact->previous[Identity::identifier]);
        self::assertSame([], UserProfileMemory::peopleNamed($fact->row, $fact->previous));
        self::assertSame(0, self::selectsOf($this->endTick(...)));
    }
}
