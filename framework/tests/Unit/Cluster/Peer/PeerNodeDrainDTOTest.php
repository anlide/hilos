<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Placement\NodeDrainEntry;
use Hilos\Cluster\Placement\NodeDrainSource;
use Hilos\Cluster\Placement\NodeDrainState;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use PHPUnit\Framework\TestCase;

final class PeerNodeDrainDTOTest extends TestCase
{
    public function testOperationsRoundTripWithTheRequestNumberAndDeadline(): void
    {
        $entry = new NodeDrainEntry('job', '0', new PlacementId('a', 2, 1), NodeDrainEntry::REMAINING, 's', NodeDrainEntry::BUSY, 500);
        $put = new PeerNodeDrainDTO(3, 'source', 2, 'put', 4, entry: $entry);
        $wire = new PeerRequestWire(8, 900);
        self::assertSame([
            'type' => 'peer_node_drain', 'requestId' => 8, 'deadlineAtMs' => 900, 'authorityTerm' => 3,
            'start' => 'source', 'revision' => 2, 'action' => 'put', 'version' => 4, 'cursor' => 0,
            'entry' => [
                'agentType' => 'job', 'agentIndex' => '0', 'placementId' => ['leaderNodeId' => 'a', 'term' => 2, 'sequence' => 1],
                'state' => 'remaining', 'nodeId' => 's', 'reason' => 'busy', 'busyUntilMs' => 500,
            ],
        ], json_decode($wire->line($put), true));
        foreach ([
            $put, new PeerNodeDrainDTO(0, 'source', 2, 'begin'), new PeerNodeDrainDTO(3, 'source', 2, 'finish', 5),
            new PeerNodeDrainDTO(3, 'source', 2, 'read'), new PeerNodeDrainDTO(3, 'source', 2, 'read', 5, 1),
        ] as $request) {
            $line = $wire->line($request);
            self::assertEquals($request, PeerDTO::fromWire($line));
            self::assertEquals($wire, PeerRequestWire::envelopeOf(json_decode($line, true)));
            self::assertEquals(new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, true, [PeerOrderGroup::Placement]),
                $request->frameDelivery());
        }
    }

    public function testStatusIsANestedPlacementReplyForOneOperation(): void
    {
        $entry = new NodeDrainEntry('job', null, null, NodeDrainEntry::WITHDRAWN, null, NodeDrainEntry::CANCELED);
        $page = new PeerNodeDrainStatusDTO('source', 2, 5, 'partial', [$entry], 3);
        $done = new PeerRequestOutcomeDTO(9, DeliveryOutcome::Done, reply: $page);
        self::assertEquals($done, PeerDTO::fromWire($done->toJson()));
        self::assertSame('peer_node_drain_status', $page->getType());
        self::assertSame('canceled', $page->toArray()['entries'][0]['reason']);
        self::assertSame(3, $page->toArray()['nextCursor']);
        self::assertEquals(new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, false, [PeerOrderGroup::Placement]),
            $page->frameDelivery());
        self::assertEquals(new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, false, [PeerOrderGroup::Placement]),
            $done->frameDelivery());
        self::assertFalse(PeerRequestWire::isApplicationRequest($page->getType()));
        self::assertTrue($page->matchesRequest(new PeerNodeDrainDTO(3, 'source', 2, 'read', 5, 2)));
        self::assertFalse($page->matchesRequest(new PeerNodeDrainDTO(3, 'previous', 2, 'read', 5, 2)));
        self::assertFalse($page->matchesRequest(new PeerNodeDrainDTO(3, 'source', 1, 'read', 5, 2)));
        self::assertFalse($page->matchesRequest(new PeerNodeDrainDTO(3, 'source', 2, 'read', 4, 2)));
        self::assertFalse($page->matchesRequest(new PeerNodeDrainDTO(3, 'source', 2, 'read', 5, 1)));
        self::assertFalse($page->matchesRequest(new PeerNodeDrainDTO(3, 'source', 2, 'begin')));
        $finish = new PeerNodeDrainDTO(3, 'source', 2, 'finish', 4);
        self::assertFalse($page->matchesRequest($finish));
        self::assertTrue(new PeerNodeDrainStatusDTO('source', 2, 5, 'complete')->matchesRequest($finish));
        self::assertFalse(new PeerNodeDrainStatusDTO('source', 2, 6, 'complete')->matchesRequest($finish));
        $this->assertMalformed(static fn () => new PeerRequestOutcomeDTO(9, DeliveryOutcome::Unknown, reply: $page));
    }

    public function testMissingFieldsAndInconsistentOperationOrPageAreRefused(): void
    {
        $read = new PeerNodeDrainDTO(1, 'source', 1, 'read')->toArray();
        $withdrawn = new NodeDrainEntry('job', null, null, NodeDrainEntry::WITHDRAWN, null, NodeDrainEntry::CANCELED)->toArray();
        foreach ([
            ['action' => 'put', 'version' => 1], ['action' => 'finish'], ['action' => 'begin', 'version' => 1],
            ['action' => 'begin', 'cursor' => 1], ['cursor' => 1], ['version' => 1], ['start' => ' '], ['revision' => 0],
            ['version' => -1], ['cursor' => -1], ['action' => 'start'], ['authorityTerm' => -1], ['revision' => '1'],
            ['entry' => $withdrawn], ['action' => 'put', 'version' => 1, 'entry' => ['reason' => null] + $withdrawn],
            ['action' => 'put', 'version' => 1, 'entry' => ['agentIndex' => 1] + $withdrawn],
            ['action' => 'put', 'version' => 1, 'entry' => ['busyUntilMs' => 900] + $withdrawn],
        ] as $fields) {
            $this->assertMalformed(static fn () => PeerNodeDrainDTO::fromArray($fields + $read));
        }
        unset($read['entry']);
        $this->assertMalformed(static fn () => PeerNodeDrainDTO::fromArray($read));
        $absent = new PeerNodeDrainStatusDTO('source', 1, 0, 'none')->toArray();
        foreach ([
            ['status' => 'unknown'], ['version' => 1], ['status' => 'complete'], ['entries' => [$withdrawn]],
            ['nextCursor' => 1], ['nextCursor' => 0], ['status' => 'partial', 'version' => 4, 'entries' => ['job' => $withdrawn]],
            ['status' => 'partial', 'version' => 4, 'entries' => [null]], ['revision' => 1.0],
        ] as $fields) {
            $this->assertMalformed(static fn () => PeerNodeDrainStatusDTO::fromArray($fields + $absent));
        }
        $this->assertMalformed(static fn () => PeerDTO::fromWire(json_encode(['entries' => (object)[]] + $absent)));
        $pending = new NodeDrainEntry('job', '0', null, NodeDrainEntry::PENDING, 's');
        $moving = new NodeDrainEntry('job', '1', new PlacementId('a', 1, 1), NodeDrainEntry::MOVING, 's');
        foreach ([$pending, $moving] as $entry) {
            $this->assertMalformed(static fn () => new PeerNodeDrainStatusDTO('source', 1, 4, 'partial', [$entry]));
        }
    }

    public function testPageFitsTheNumberedOutcomeAndContinuationRequiresTheOriginalVersion(): void
    {
        $state = new NodeDrainState('s', ['job' => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY]]);
        $state->confirmLocalContext('source', new NodePlacementModeState(NodePlacementMode::Blocked, 2));
        $source = new NodeDrainSource('s', $state, NodeDrainSource::PAGE_BYTES, static fn (): int => 0);
        $read = new PeerNodeDrainDTO(3, 'source', 2, 'read');
        $begin = new PeerNodeDrainDTO(3, 'source', 2, 'begin');
        self::assertSame('none', $source->apply($read)->reply->status);
        self::assertSame(1, $source->apply($begin)->reply->version);
        $entries = [];
        for ($i = 0; $i <= NodeDrainSource::PAGE_ENTRIES; ++$i) {
            $entry = new NodeDrainEntry('job', (string)$i, null, NodeDrainEntry::PENDING, 's');
            $entries[] = $entry;
            $put = new PeerNodeDrainDTO(3, 'source', 2, 'put', $i + 1, entry: $entry);
            self::assertTrue($source->apply($put)->reply->matchesRequest($put));
        }
        $first = $source->apply($read)->reply;
        self::assertSame(NodeDrainSource::PAGE_ENTRIES, $first->nextCursor);
        self::assertSame(array_slice($entries, 0, $first->nextCursor), $first->entries);
        $next = new PeerNodeDrainDTO(3, 'source', 2, 'read', $first->version, $first->nextCursor);
        $last = $source->apply($next)->reply;
        self::assertSame([end($entries)], $last->entries);
        self::assertNull($last->nextCursor);
        self::assertSame($last->version, $source->apply($begin)->reply->version);
        $time = 0;
        $paced = new NodeDrainSource('s', $state, NodeDrainSource::PAGE_BYTES, static function () use (&$time): int {
            return $time += 10_000_000;
        });
        $single = $paced->apply($read)->reply;
        self::assertSame([$entries[0]], $single->entries);
        self::assertSame(1, $single->nextCursor);
        $short = new NodeDrainSource('s', $state, 600, static fn (): int => 0);
        $page = $short->apply($read)->reply;
        self::assertGreaterThan(0, $page->nextCursor);
        self::assertLessThan($first->nextCursor, $page->nextCursor);
        $frame = new PeerRequestOutcomeDTO(PHP_INT_MAX, DeliveryOutcome::Done, reply: $page);
        $line = PeerSessionWire::line(PeerSessionEnvelope::numbered(PHP_INT_MAX, PHP_INT_MAX, $frame->toJson()));
        self::assertLessThanOrEqual(600, strlen($line . "\n"));
        self::assertSame(count($page->entries), $page->nextCursor);

        $replacement = new NodeDrainEntry('job', '0', null, NodeDrainEntry::MOVED, 'destination');
        $put = new PeerNodeDrainDTO(3, 'source', 2, 'put', $last->version, entry: $replacement);
        $version = $source->apply($put)->reply->version;
        self::assertSame(DeliveryOutcome::Refused, $source->apply($next)->outcome);
        self::assertSame(DeliveryOutcome::Refused, $source->apply($put)->outcome);
        self::assertFalse($source->stillCurrent($first));
        $finish = new PeerNodeDrainDTO(3, 'source', 2, 'finish', $version);
        self::assertSame(DeliveryOutcome::Refused, $source->apply($finish)->outcome);
        $state->confirmPass('source', 2, $version, true, true);
        self::assertSame(DeliveryOutcome::Refused, $source->apply($finish)->outcome);
        $state->confirmPass('source', 2, $version, true, false);
        self::assertSame(DeliveryOutcome::Refused, $source->apply($finish)->outcome);
        self::assertSame($version, $state->version);
        self::assertSame('in_progress', $state->status);

        foreach (array_slice($entries, 1) as $pending) {
            $remaining = new NodeDrainEntry('job', $pending->agentIndex, null, NodeDrainEntry::REMAINING, 's', NodeDrainEntry::PINNED);
            $put = new PeerNodeDrainDTO(3, 'source', 2, 'put', $version, entry: $remaining);
            $version = $source->apply($put)->reply->version;
        }
        $state->confirmPass('source', 2, $version, true, false);
        $finish = new PeerNodeDrainDTO(3, 'source', 2, 'finish', $version);
        $finished = $source->apply($finish)->reply;
        self::assertTrue($finished->matchesRequest($finish));
        self::assertSame('partial', $finished->status);
        $partialPage = $source->apply($read)->reply;
        self::assertSame($finished->version, $partialPage->version);
        self::assertSame('partial', $partialPage->status);
        self::assertSame(['moved', ...array_fill(0, $partialPage->nextCursor - 1, 'remaining')], array_column($partialPage->entries, 'state'));

        $tiny = new NodeDrainSource('s', $state, 360);
        $oversized = new PeerNodeDrainDTO(3, 'source', 2, 'put', $version + 1, entry: $replacement);
        self::assertSame(DeliveryOutcome::Unknown, $tiny->apply($oversized)->outcome);
        self::assertSame(DeliveryRefusalReason::TooLarge, $tiny->apply($read)->reason);
        self::assertSame([$replacement], $state->entries('s', 'source', 2, $version + 2, 0, 1));
        $state->confirmPass('source', 2, $version + 2, true, false);
        self::assertSame(DeliveryOutcome::Refused, $tiny->apply(new PeerNodeDrainDTO(3, 'source', 2, 'finish', $version + 2))->outcome);
        self::assertSame('in_progress', $state->status);

        $state->confirmLocalContext('source', new NodePlacementModeState(NodePlacementMode::Blocked, 3));
        self::assertSame(DeliveryOutcome::Refused, $source->apply($begin)->outcome);
        $source->apply(new PeerNodeDrainDTO(3, 'source', 3, 'begin'));
        $emptyFinish = new PeerNodeDrainDTO(3, 'source', 3, 'finish', 1);
        self::assertSame(DeliveryOutcome::Refused, $source->apply($emptyFinish)->outcome);
        $state->confirmPass('source', 3, 1, true, false);
        self::assertSame('complete', $source->apply($emptyFinish)->reply->status);
        self::assertSame('complete', $source->apply(new PeerNodeDrainDTO(3, 'source', 3, 'begin'))->reply->status);
    }

    private function assertMalformed(Closure $operation): void
    {
        try {
            $operation();
        } catch (PeerTransportException $failure) {
            self::assertNotSame('', $failure->getMessage());
            return;
        }
        self::fail('Expected an invalid peer drain frame to be refused');
    }
}
