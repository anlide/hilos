<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerVoterRecordDTO;
use Hilos\Cluster\Peer\DTO\PeerVoterRecordStatusDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The leader's request to save its voter record and the master's answer to it. */
final class PeerVoterRecordDTOTest extends TestCase
{
    private const string FILE_A = '0123456789abcdef0123456789abcdef';
    private const string FILE_B = 'fedcba9876543210fedcba9876543210';

    public function testRequestTravelsInItsEnvelopeAndWaitsForNoOtherFrame(): void
    {
        $request = new PeerVoterRecordDTO(self::record(7));
        $coordinates = new PeerRequestWire(17, 1_764_600_030_000);
        $line = $coordinates->line($request);

        $fields = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'type' => 'peer_voter_record', 'requestId' => 17, 'deadlineAtMs' => 1_764_600_030_000,
            'record' => [
                'term' => 7, 'number' => 2,
                'voters' => [['nodeId' => 'a', 'fileId' => self::FILE_A], ['nodeId' => 'b', 'fileId' => self::FILE_B]],
                'changeId' => 'remove c',
            ],
        ], $fields);
        self::assertEquals($request, PeerDTO::fromWire($line));
        self::assertEquals($coordinates, PeerRequestWire::envelopeOf($fields));
        self::assertEquals(
            new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: []), $request->frameDelivery(),
        );
    }

    public function testStatusIsTheReplyOfACompletedRequestAndAddsNoOrderToIt(): void
    {
        $status = new PeerVoterRecordStatusDTO(self::FILE_B, 9, 7, 2, ['a', 'c']);
        $outcome = new PeerRequestOutcomeDTO(17, DeliveryOutcome::Done, reply: $status);

        self::assertSame([
            'type' => 'peer_request_outcome', 'requestId' => 17, 'outcome' => 'done',
            'reply' => [
                'type' => 'peer_voter_record_status', 'fileId' => self::FILE_B, 'term' => 9, 'recordTerm' => 7, 'recordNumber' => 2,
                'linkedMasters' => ['a', 'c'],
            ],
        ], json_decode($outcome->toJson(), true, flags: JSON_THROW_ON_ERROR));
        self::assertEquals($status, PeerDTO::fromWire($outcome->toJson())->reply);
        self::assertEquals(PeerRequestOutcomeDTO::delivery(), $outcome->frameDelivery());

        $alone = PeerVoterRecordStatusDTO::of(self::FILE_B, 3, null, []);
        self::assertEquals(new PeerVoterRecordStatusDTO(self::FILE_B, 3, 0, 0, []), $alone);
        self::assertEquals($alone, PeerDTO::fromWire($alone->toJson()));
    }

    public function testStatusConfirmsOnlyTheSavedRecordInTheTermThatWroteIt(): void
    {
        $record = self::record(7);
        self::assertTrue(PeerVoterRecordStatusDTO::of(self::FILE_B, 7, $record, [])->confirms($record));
        self::assertFalse(PeerVoterRecordStatusDTO::of(self::FILE_B, 8, $record, [])->confirms($record), 'The master moved to a later term');
        self::assertFalse(PeerVoterRecordStatusDTO::of(self::FILE_B, 7, self::record(6), [])->confirms($record));
        self::assertFalse(new PeerVoterRecordStatusDTO(self::FILE_B, 7, 7, 1, [])->confirms($record));
        self::assertFalse(PeerVoterRecordStatusDTO::of(self::FILE_B, 7, null, [])->confirms($record));
    }

    /** @param array<string, mixed> $frame Request or status as received */
    #[DataProvider('malformedFrames')]
    public function testMalformedFrameIsRefused(array $frame): void
    {
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode($frame, JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedFrames(): iterable
    {
        $request = ['type' => 'peer_voter_record'];
        $record = self::record(7)->toArray();
        yield 'no record' => [$request];
        yield 'record without voters' => [$request + ['record' => ['voters' => []] + $record]];
        yield 'record of the first assembly' => [$request + ['record' => ['term' => 0, 'number' => 1, 'changeId' => null] + $record]];

        $status = new PeerVoterRecordStatusDTO(self::FILE_B, 9, 7, 2, ['a', 'c'])->toArray();
        foreach (['fileId', 'term', 'recordTerm', 'recordNumber', 'linkedMasters'] as $field) {
            yield "status without {$field}" => [array_diff_key($status, [$field => true])];
        }
        yield 'status with a short file id' => [['fileId' => 'fe'] + $status];
        yield 'record of a term the master does not know' => [['term' => 6] + $status];
        yield 'negative record term' => [['recordTerm' => -1] + $status];
        yield 'negative record number' => [['recordNumber' => -1] + $status];
        yield 'author term without a record' => [['recordNumber' => 0] + $status];
        yield 'linked master without an id' => [['linkedMasters' => ['']] + $status];
        yield 'linked masters out of order' => [['linkedMasters' => ['c', 'a']] + $status];
        yield 'linked master named twice' => [['linkedMasters' => ['a', 'a']] + $status];
        yield 'linked masters by key' => [['linkedMasters' => ['first' => 'a']] + $status];
    }

    private static function record(int $term): VoterSetRecord
    {
        return new VoterSetRecord($term, 2, [new VoterPair('a', self::FILE_A), new VoterPair('b', self::FILE_B)], 'remove c');
    }
}
