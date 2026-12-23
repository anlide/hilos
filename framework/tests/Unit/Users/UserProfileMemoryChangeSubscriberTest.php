<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Users;

use Closure;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\AccountDeletion as EntityAccountDeletion;
use Hilos\Database\Entity\Item\Identity as EntityIdentity;
use Hilos\Database\Object\Item\Identity as ObjectIdentity;
use Hilos\Database\View\Collection\AccountDeletions;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Database\View\Collection\Identities;
use Hilos\Database\View\Collection\UserMerges;
use Hilos\Database\View\Collection\Users;
use Hilos\Database\View\Item\Identity;
use Hilos\Database\View\Item\User;
use Hilos\Hilos;
use Hilos\Users\Agent\UserProfileMemory;
use Hilos\Users\Agent\UserProfileMemoryChangeSubscriber;
use PHPUnit\Framework\TestCase;
use WeakReference;

/** Which living memories hear a fact of the source bus; what they make of it is the memory's own rule. */
final class UserProfileMemoryChangeSubscriberTest extends TestCase
{
    private ?HilosDbContext $previousDb;

    /** Sign-in method reads made so far by every memory of the case. */
    private int $reads = 0;

    /** Every person owns one sign-in method, numbered after them: 41 owns 410. */
    protected function setUp(): void
    {
        $this->previousDb = Hilos::$db;
        $identities = $this->createPartialMock(Identities::class, ['whereColumnIs']);
        $identities->method('whereColumnIs')->willReturnCallback(function (string $column, int $userId) use ($identities): Identities {
            $this->reads++;
            $row = $this->createStub(Identity::class);
            $row->method('getIdString')->willReturn((string)($userId * 10));
            $row->method('__get')->willReturnMap([['id', $userId * 10], ['userId', $userId]]);

            return $identities::fromSingleItem($row);
        });
        $collections = [
            HilosDbContext::users => $this->createStub(Users::class),
            HilosDbContext::userMerges => $this->createStub(UserMerges::class),
            HilosDbContext::accountDeletions => $this->createStub(AccountDeletions::class),
            HilosDbContext::identities => $identities,
        ];
        $db = $this->getMockBuilder(HilosDbContext::class)->onlyMethods(['__get'])->getMock();
        $db->method('__get')->willReturnCallback(static fn (string $key): DbCollection => $collections[$key]);
        Hilos::$db = $db;
    }

    protected function tearDown(): void
    {
        Hilos::$db = $this->previousDb;
    }

    /** The row ids name rows of another person's set on purpose: a memory told by mistake would read again. */
    public function testAFactReachesOnlyTheMemoriesOfThePeopleItNames(): void
    {
        $memories = [
            'first of 41' => $this->watched(41),
            'second of 41' => $this->watched(41),
            '42' => $this->watched(42),
            '43' => $this->watched(43),
        ];

        foreach (SourceChangeProvenance::cases() as $provenance) {
            $this->hear(SourceChange::dbDeleted(HilosDbContext::identities, '410', [EntityIdentity::user_id => 41]), $provenance);
            self::assertSame(['first of 41', 'second of 41'], $this->rereading($memories));
        }

        $this->hear(SourceChange::dbDeleted(HilosDbContext::identities, '430', [EntityIdentity::user_id => 42]));
        self::assertSame([], $this->rereading($memories), 'Person 43 is not told what the fact says about person 42');

        $this->hear(SourceChange::dbCreated(HilosDbContext::identities, '411', [ObjectIdentity::userId => 41]));
        self::assertSame(['first of 41', 'second of 41'], $this->rereading($memories), 'A collection announces a new row by its Object fields');

        $moved = SourceChange::dbUpdated(
            HilosDbContext::identities, '410', [EntityIdentity::user_id => 42], previous: [EntityIdentity::user_id => 41],
        );
        $this->hear($moved);
        self::assertSame(['first of 41', 'second of 41', '42'], $this->rereading($memories), 'A move concerns the old owner and the new one');

        $this->hear(SourceChange::dbDeleted(HilosDbContext::users, '42'));
        self::assertSame(
            ['first of 41' => true, 'second of 41' => true, '42' => false, '43' => true],
            array_map(static fn (UserProfileMemory $memory): bool => $memory->isAdmitted(), $memories),
        );
    }

    public function testAFactThatNamesNobodyAndAClearReachEveryMemory(): void
    {
        $memories = ['41' => $this->watched(41), '42' => $this->watched(42)];

        $this->hear(SourceChange::dbDeleted(HilosDbContext::identities, '420'));
        self::assertSame(['42'], $this->rereading($memories), 'The holder of the row is found without a name');

        $this->hear(SourceChange::dbUpdated(HilosDbContext::identities, '420', [EntityIdentity::user_id => 41]));
        self::assertSame(['41', '42'], $this->rereading($memories), 'A move that hides its previous owner still finds them');

        $this->hear(SourceChange::dbCleared(HilosDbContext::identities));
        self::assertSame(['41', '42'], $this->rereading($memories));

        $this->hear(SourceChange::dbUpdated(HilosDbContext::accountDeletions, '7', [EntityAccountDeletion::started_at => 1735689600000]));
        foreach ($memories as $memory) {
            self::assertFalse($memory->isAdmitted());
            $memory->admit(UserProfileMemory::admissionEpochs());
        }

        $this->hear(SourceChange::dbCleared(HilosDbContext::users));
        foreach ($memories as $memory) {
            self::assertFalse($memory->isAdmitted(), 'A cleared people table names nobody either');
        }
    }

    public function testRuntimeFactsAndOtherCollectionsChangeNothing(): void
    {
        $memories = ['41' => $this->watched(41)];

        $this->hear(SourceChange::rtDeleted(HilosDbContext::identities, '410', [EntityIdentity::user_id => 41]));
        $this->hear(SourceChange::rtDeleted(HilosDbContext::users, '41'));
        $this->hear(SourceChange::dbDeleted(HilosDbContext::sessions, '410', [EntityIdentity::user_id => 41]));
        $this->hear(SourceChange::dbCleared(HilosDbContext::sessions));

        self::assertSame([], $this->rereading($memories));
        self::assertTrue($memories['41']->isAdmitted());

        $this->hear(SourceChange::dbDeleted(HilosDbContext::identities, '410', [EntityIdentity::user_id => 41]));
        self::assertSame(['41'], $this->rereading($memories), 'The same row as a database fact is heard');
    }

    public function testTheMemoryOfAnInstanceThatIsGoneLeavesTheBook(): void
    {
        $gone = $this->watched(41);
        $replaced = $this->watched(42);
        $staying = $this->watched(43);
        $goneReference = WeakReference::create($gone);
        $entries = Closure::bind(
            static fn (int $userId): ?int => isset(self::$memories[$userId]) ? count(self::$memories[$userId]) : null,
            null,
            UserProfileMemoryChangeSubscriber::class,
        );
        self::assertSame([1, 1, 1], array_map($entries, [41, 42, 43]));

        unset($gone, $replaced);
        self::assertNull($goneReference->get(), 'The book keeps no memory alive');

        $replacement = $this->watched(42);
        self::assertSame(1, $entries(42), 'A new instance takes the place of the one that is gone');

        $this->hear(SourceChange::dbCleared(HilosDbContext::identities));
        self::assertSame([null, 1, 1], array_map($entries, [41, 42, 43]), 'A person without memories leaves no empty entry');
        self::assertSame(['42', '43'], $this->rereading(['42' => $replacement, '43' => $staying]));
    }

    /**
     * @param int $userId Person of the memory
     * @return UserProfileMemory Memory in the book, admitted and with its sign-in methods read
     */
    private function watched(int $userId): UserProfileMemory
    {
        $memory = new UserProfileMemory($userId, $this->createStub(User::class), 0);
        UserProfileMemoryChangeSubscriber::watch($memory);
        $memory->admit(UserProfileMemory::admissionEpochs());
        $memory->identities();

        return $memory;
    }

    /**
     * @param SourceChange $change Fact the bus hands over
     * @param SourceChangeProvenance $provenance Where the fact came from
     */
    private function hear(SourceChange $change, SourceChangeProvenance $provenance = SourceChangeProvenance::LocalWrite): void
    {
        $before = $this->reads;
        new UserProfileMemoryChangeSubscriber()->onSourceChange($change, $provenance);
        self::assertSame($before, $this->reads, 'A fact is only noted: the write that caused it may still be open');
    }

    /**
     * @param array<array-key, UserProfileMemory> $memories Memories by name
     * @return list<string> Names of the memories that read their sign-in methods again
     */
    private function rereading(array $memories): array
    {
        $names = [];
        foreach ($memories as $name => $memory) {
            $before = $this->reads;
            $memory->identities();
            if ($this->reads > $before) {
                $names[] = (string)$name;
            }
        }

        return $names;
    }
}
