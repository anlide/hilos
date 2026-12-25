<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\AccountDeletion;

use Hilos\Auth\AccountDeletion\AccountDeletionStateProjector;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionStateSignalData;
use Hilos\Database\Entity\Item\AccountDeletion as EntityAccountDeletion;
use Hilos\Database\Object\Item\AccountDeletion as ObjectAccountDeletion;
use Hilos\Database\View\Item\AccountDeletion;
use PHPUnit\Framework\TestCase;

/**
 * What the account deletion state says for given requests of one person.
 *
 * Everything is passed in. Nothing here reads storage or the clock.
 */
final class AccountDeletionStateProjectorTest extends TestCase
{
    /** Person the requests belong to. */
    private const int USER_ID = 41;

    /** A moment the cases count from (epoch milliseconds), with a remainder a whole second would drop. */
    private const int NOW_MS = 1_800_000_000_123;

    /** Without a stored request that stands there is no deletion: not from nothing, not from closed requests, not from an unsaved one. */
    public function testNothingStandingIsNoDeletion(): void
    {
        $canceled = $this->request(11, self::NOW_MS - 900, self::NOW_MS + 900, canceledAt: self::NOW_MS - 800);
        $completed = $this->request(12, self::NOW_MS - 700, self::NOW_MS - 600, completedAt: self::NOW_MS - 500);
        $unsaved = $this->request(null, self::NOW_MS - 400, self::NOW_MS + 400);

        self::assertSame(['deletion' => null], AccountDeletionStateProjector::fromDeletions([])->toArray());
        self::assertSame(['deletion' => null], AccountDeletionStateProjector::fromDeletions([$canceled])->toArray());
        self::assertSame(['deletion' => null], AccountDeletionStateProjector::fromDeletions([$completed])->toArray());
        self::assertSame(['deletion' => null], AccountDeletionStateProjector::fromDeletions([$canceled, $completed])->toArray());
        self::assertSame(['deletion' => null], AccountDeletionStateProjector::fromDeletions([$unsaved])->toArray());
    }

    /** Of the requests that stand the one with the highest id is shown, in whatever order they come and whatever closed ones follow it. */
    public function testTheStandingRequestWithTheHighestIdIsShownInAnyOrder(): void
    {
        $older = $this->request(9, self::NOW_MS - 100, self::NOW_MS + 100);
        $newest = $this->request(12, self::NOW_MS - 300, self::NOW_MS + 300);
        $canceled = $this->request(13, self::NOW_MS - 50, self::NOW_MS + 50, canceledAt: self::NOW_MS - 40);
        $completed = $this->request(14, self::NOW_MS - 30, self::NOW_MS - 20, completedAt: self::NOW_MS - 10);
        $expected = ['deletion' => ['requestedAt' => self::NOW_MS - 300, 'effectiveAt' => self::NOW_MS + 300]];

        foreach ([
            [$older, $newest, $canceled, $completed],
            [$completed, $canceled, $newest, $older],
            [$canceled, $newest, $older, $completed],
        ] as $deletions) {
            self::assertSame($expected, AccountDeletionStateProjector::fromDeletions($deletions)->toArray());
        }
    }

    /** The two moments are the request's own to the millisecond, one whose time has come and whose erasure has begun included. */
    public function testTheMomentsAreTheRequestsOwn(): void
    {
        $due = $this->request(12, self::NOW_MS - 300, self::NOW_MS - 1, startedAt: self::NOW_MS);

        $state = AccountDeletionStateProjector::fromDeletions([$due]);

        self::assertEquals(
            new AccountDeletionStateSignalData(['requestedAt' => 1_799_999_999_823, 'effectiveAt' => 1_800_000_000_122]),
            $state,
        );
        self::assertEquals($state, AccountDeletionStateSignalData::fromArray($state->toArray()));
    }

    /**
     * @param ?int $id Primary key, or null while the request is not stored
     * @param int $requestedAt Moment the deletion was asked for (epoch milliseconds)
     * @param int $effectiveAt Moment the deletion runs (epoch milliseconds)
     * @param ?int $startedAt Moment the erasure began (epoch milliseconds), or null before it
     * @param ?int $canceledAt Moment the request was canceled (epoch milliseconds), or null
     * @param ?int $completedAt Moment the erasure was finished (epoch milliseconds), or null
     * @return AccountDeletion Real View item
     */
    private function request(
        ?int $id,
        int $requestedAt,
        int $effectiveAt,
        ?int $startedAt = null,
        ?int $canceledAt = null,
        ?int $completedAt = null,
    ): AccountDeletion {
        $entity = new EntityAccountDeletion();
        $entity->id = $id;
        $entity->user_id = self::USER_ID;
        $entity->requested_at = $requestedAt;
        $entity->effective_at = $effectiveAt;
        $entity->started_at = $startedAt;
        $entity->canceled_at = $canceledAt;
        $entity->completed_at = $completedAt;

        return new AccountDeletion(ObjectAccountDeletion::fromEntity($entity));
    }
}
