<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Generator;
use Hilos\Core\Daemon\PendingPageDelivery;
use Hilos\Core\Daemon\PendingPageEntry;
use Hilos\Core\Daemon\PendingPageIndex;
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use PHPUnit\Framework\TestCase;
use ReflectionFunction;
use ReflectionProperty;
use WeakReference;

/** Indexed selection must preserve original per-connection attempt order and exact address lifetimes. */
final class PendingPageIndexTest extends TestCase
{
    /** @var array<string, array<string, PendingPageDelivery>> Sole original payload ledger */
    private array $payloads = [];

    private PendingPageIndex $index;

    /** @var list<Generator<int, void>> Deferred retirement steps */
    private array $retirements = [];

    protected function setUp(): void
    {
        $this->index = new PendingPageIndex(
            fn(string $acceptKey, string $deliveryId): ?PendingPageDelivery => $this->payloads[$acceptKey][$deliveryId] ?? null,
            function (PendingPageEntry $entry): void {
                unset($this->payloads[$entry->acceptKey][$entry->deliveryId]);
            },
            new DeliveryCleanup(function (Generator $cleanup): void {
                $this->retirements[] = $cleanup;
            }),
        );
    }

    public function testRecoveryKeepsOriginalAttemptOrderAfterTheFirstTokenIsAddressedAgain(): void
    {
        $this->record('socket', 'p', 'first', 1);
        $this->record('socket', 'p', 'second', 2);
        $this->record('socket', 'p', 'first', 3);
        $tokens = [];
        foreach ($this->index->recoveryCandidates(['owner']) as $sourceId) {
            $pending = $sourceId === null ? null : $this->index->candidate($sourceId);
            if ($pending !== null) {
                $tokens[] = $pending->deliveryId;
            }
        }
        self::assertSame(['first', 'second'], $tokens);
        self::assertSame('second', $this->index->last('socket')->deliveryId);
        self::assertSame(['id' => 3], $this->index->get('socket', 'first')->params);
    }

    public function testLogicalPageCancellationRevealsAnotherPageWithoutDrainingTheRetiredPayloads(): void
    {
        $this->record('socket', 'p', 'first', 1);
        $this->record('socket', 'q', 'other-page', 2);
        $this->record('socket', 'p', 'last-p', 3);
        $reference = WeakReference::create($this->index->get('socket', 'last-p'));
        $cleanup = $this->index->cancelConnection('socket', 'p');
        self::assertNull($this->index->get('socket', 'first'));
        self::assertNull($this->index->get('socket', 'last-p'));
        self::assertSame('other-page', $this->index->last('socket')->deliveryId);
        self::assertNotNull($reference->get());
        self::assertFalse($this->index->hasPage('socket', 'p'));
        self::assertTrue($this->index->hasPage('socket', 'q'));
        $this->record('socket', 'p', 'future', 4);
        $this->record('socket', 'q', 'other-page', 22);
        self::assertSame('future', $this->index->last('socket')->deliveryId);
        iterator_to_array($cleanup);
        self::assertNull($reference->get());
        self::assertSame(['other-page', 'future'], array_keys($this->payloads['socket']));
        $this->index->remove('socket', 'future');
        self::assertSame('other-page', $this->index->last('socket')->deliveryId);
        self::assertSame(['id' => 22], $this->index->last('socket')->params);
        $this->index->remove('socket', 'other-page');
        self::assertNull($this->index->last('socket'));
    }

    public function testWholeConnectionCleanupCannotRemoveAReplacementWithTheSameToken(): void
    {
        $this->record('socket', 'p', 'same-token', 1);
        $cleanup = $this->index->cancelConnection('socket');
        self::assertNull($this->index->get('socket', 'same-token'));
        $this->record('socket', 'p', 'same-token', 2);
        iterator_to_array($cleanup);
        self::assertSame(['id' => 2], $this->index->get('socket', 'same-token')->params);
        self::assertSame('same-token', $this->index->last('socket')->deliveryId);
    }

    public function testCapturedAddressCohortsExcludeReaddressedAndFutureRecords(): void
    {
        $this->record('local', 'p', 'local', 1);
        $this->record('remote', 'p', 'remote', 2, 'node-B');
        $local = $this->index->recoveryCandidates(['owner']);
        $remote = $this->index->recoveryCandidates(nodeId: 'node-B');
        $page = $this->index->recoveryCandidates(acceptKey: 'local', page: 'p');
        $this->record('local', 'p', 'local', 3, 'node-B');
        $this->record('future', 'p', 'future', 4, 'node-B');
        foreach ([$local, $page] as $candidates) {
            foreach ($candidates as $sourceId) {
                self::assertNull($sourceId === null ? null : $this->index->candidate($sourceId));
            }
        }
        $tokens = [];
        foreach ($remote as $sourceId) {
            $pending = $sourceId === null ? null : $this->index->candidate($sourceId);
            if ($pending !== null) {
                $tokens[] = $pending->deliveryId;
            }
        }
        self::assertSame(['remote'], $tokens);
    }

    public function testMembershipCaptureKeepsOnlyARevisionWhileAnotherSocketCompletes(): void
    {
        for ($slot = 0; $slot < 96; ++$slot) {
            $this->record('other-' . $slot, 'p', 'first', $slot);
        }
        $this->record('viewer', 'p', 'update', 96, 'node-B');
        $through = $this->index->sourceWatermark();
        $capture = $this->index->captureRegistrationAddresses();
        self::assertSame(['capture'], array_keys(new ReflectionFunction($capture)->getStaticVariables()));

        $this->index->remove('other-95', 'first');
        self::assertNull($this->index->last('other-95'));
        $this->index->remove('viewer', 'update');
        $this->record('viewer', 'p', 'next', 97, 'node-C');
        $address = iterator_to_array($capture('viewer', 'p', $through))[0];
        self::assertSame('node-B', $address->nodeId);
        self::assertSame('update', $address->deliveryId);
        $latest = $this->index->captureRegistrationAddresses();
        self::assertSame([null, 'next'], array_map(
            static fn ($visit): ?string => $visit?->deliveryId,
            iterator_to_array($latest('viewer', 'p', $this->index->sourceWatermark())),
        ));

        $history = new ReflectionProperty(PendingPageIndex::class, 'capturedRetirements');
        self::assertCount(2, $history->getValue($this->index));
        unset($capture);
        self::assertCount(1, $this->retirements);
        $retirement = $this->retirements[0];
        self::assertTrue($retirement->valid());
        $retirement->next();
        self::assertCount(1, $history->getValue($this->index));
        $retirement->next();
        self::assertSame([], $history->getValue($this->index));
        self::assertSame('next', $this->index->last('viewer')->deliveryId);
    }

    public function testTheOriginalCaptureRemembersASelectionReplacedBeforeItsVisit(): void
    {
        $this->record('viewer', 'p', 'update', 1, 'node-B');
        $through = $this->index->sourceWatermark();
        $capture = $this->index->captureRegistrationAddresses();
        $this->record('viewer', 'p', 'update', 2, 'node-C');
        $this->index->remove('viewer', 'update');
        [$original] = iterator_to_array($capture('viewer', 'p', $through));
        self::assertSame('node-B', $original->nodeId);
        self::assertGreaterThan($through, $original->replacedAt);
        self::assertNull($this->index->get('viewer', 'update'));
    }

    /**
     * @param string $acceptKey Original connection
     * @param string $page Original page
     * @param string $deliveryId Exact attempt token
     * @param int $value Distinct original payload value
     * @param ?string $nodeId Selected remote node, absent for the local agent
     */
    private function record(string $acceptKey, string $page, string $deliveryId, int $value, ?string $nodeId = null): void
    {
        $delivery = new PendingPageDelivery($acceptKey, $page, $deliveryId, ['id' => $value], 'owner', $nodeId);
        $this->index->record($delivery);
        $this->payloads[$acceptKey][$deliveryId] = $delivery;
    }
}
