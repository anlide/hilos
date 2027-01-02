<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsLossCount;
use Hilos\Core\Analytics\AnalyticsLossReason;
use Hilos\Core\Analytics\AnalyticsPageView;
use Hilos\Core\Analytics\AnalyticsPageViewKind;
use Hilos\Core\Analytics\AnalyticsSettingOperation;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalLoadedSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalPortionSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalProgressSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadySignalData;
use Hilos\Core\Exception\InvalidFormatException;
use PHPUnit\Framework\TestCase;

/** The record, loss-count and signal contracts used across analytics processes. */
final class AnalyticsJournalRecordTest extends TestCase
{
    private const string WATCH_KEY = '00112233445566778899aabbccddeeff';

    public function testEventEncodingReportsTheLossOfPayloadAndTheLossOfAWholeRecord(): void
    {
        $payload = ['body' => str_repeat('x', AnalyticsJournalRecord::MAX_LINE_BYTES)];
        $withPayload = AnalyticsJournalRecord::agentSystemSignal('agent', 'event', $payload, 1);
        $encoded = AnalyticsJournalRecord::encodeEvent($withPayload);
        self::assertTrue($encoded->payloadDropped);
        self::assertNotNull($encoded->line);
        self::assertNull(json_decode($encoded->line, true)[AnalyticsJournalRecord::KEY_PAYLOAD]);

        $tooLong = AnalyticsJournalRecord::workerSystemSignal('worker', str_repeat('x', AnalyticsJournalRecord::MAX_LINE_BYTES), null, 2);
        self::assertNull(AnalyticsJournalRecord::encodeEvent($tooLong)->line);
        self::assertFalse(AnalyticsJournalRecord::encodeEvent($tooLong)->payloadDropped);
    }

    public function testOnlyEventRecordsCountAsEvents(): void
    {
        foreach ([
            AnalyticsJournalRecord::TYPE_JOURNAL,
            AnalyticsJournalRecord::TYPE_JOURNAL_END,
            AnalyticsJournalRecord::TYPE_WORKER_SESSION,
            AnalyticsJournalRecord::TYPE_AGENT_SESSION,
            AnalyticsJournalRecord::TYPE_LOSS,
        ] as $type) {
            self::assertFalse(AnalyticsJournalRecord::isEvent($type), $type);
        }

        self::assertTrue(AnalyticsJournalRecord::isEvent(AnalyticsJournalRecord::TYPE_WORKER_SESSION_STOP));
        self::assertTrue(AnalyticsJournalRecord::isEvent(AnalyticsJournalRecord::TYPE_AGENT_SYSTEM_SIGNAL));
        self::assertTrue(AnalyticsJournalRecord::isEvent(AnalyticsJournalRecord::TYPE_WS_CONNECTION_OPEN));
        self::assertTrue(AnalyticsJournalRecord::isEvent(AnalyticsJournalRecord::TYPE_BROWSER_ENTRY));
        self::assertTrue(AnalyticsJournalRecord::isEvent(AnalyticsJournalRecord::TYPE_SETTING_CHANGE));
        self::assertTrue(AnalyticsJournalRecord::isEvent(AnalyticsJournalRecord::TYPE_ACTION_ACTOR));
        self::assertTrue(AnalyticsJournalRecord::isEvent(AnalyticsJournalRecord::TYPE_WS_RUN_END));
    }

    public function testActionActorEvidenceEncodesOnlyTheAttemptKeyActorAndMoment(): void
    {
        $key = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        foreach ([
            [AnalyticsActionActorKind::Guest, 'guest', null, null],
            [AnalyticsActionActorKind::Account, 'account', 42, null],
            [AnalyticsActionActorKind::Takeover, 'takeover', 42, 17],
        ] as [$kind, $wireKind, $userId, $subjectUserId]) {
            $record = AnalyticsJournalRecord::actionActor(new AnalyticsActionActor($key, $kind, $userId, $subjectUserId, -10));
            $line = AnalyticsJournalRecord::encode($record);
            self::assertNotNull($line);
            self::assertSame(
                [
                    't' => 'action_actor', 'actionKey' => $key, 'actorKind' => $wireKind,
                    'userId' => $userId, 'subjectUserId' => $subjectUserId, 'ts' => -10,
                ],
                json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            );
        }
    }

    public function testAnOpeningNamesTheLaunchOfItsMasterOnlyWhenItIsKnown(): void
    {
        $runKey = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

        self::assertSame(
            ['t' => 'ws_connection_open', 'acceptKey' => 'accept', 'ip' => null, 'ts' => 10, 'runKey' => $runKey],
            AnalyticsJournalRecord::wsConnectionOpen('accept', null, 10, $runKey),
        );
        self::assertSame(
            ['t' => 'ws_connection_open', 'acceptKey' => 'accept', 'ip' => '192.0.2.1', 'ts' => 10],
            AnalyticsJournalRecord::wsConnectionOpen('accept', '192.0.2.1', 10),
        );
    }

    public function testTheEndOfALaunchTravelsAsItsKeyAndMoment(): void
    {
        $runKey = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $line = AnalyticsJournalRecord::encode(AnalyticsJournalRecord::wsRunEnd($runKey, -20));
        self::assertNotNull($line);

        $received = AnalyticsJournalAppendSignalData::fromArray((new AnalyticsJournalAppendSignalData([$line], 1, []))->toArray());

        self::assertSame(
            [['t' => 'ws_run_end', 'runKey' => $runKey, 'ts' => -20]],
            array_map(static fn(string $sent): array => json_decode($sent, true, flags: JSON_THROW_ON_ERROR), $received->lines),
        );
    }

    public function testAPageOpeningAndItsUpdateNameTheirViewOnlyWhenItIsKnown(): void
    {
        $pageKey = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $openingKey = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
        $opening = ['t' => 'page_session_open', 'key' => $pageKey, 'acceptKey' => 'accept', 'page' => 'chat', 'params' => ['room' => 1], 'ts' => 10];
        $update = ['t' => 'page_session_update', 'key' => $pageKey, 'params' => null, 'ts' => 20];

        self::assertSame($opening, AnalyticsJournalRecord::pageSessionOpen($pageKey, 'accept', 'chat', ['room' => 1], 10));
        self::assertSame($update, AnalyticsJournalRecord::pageSessionUpdate($pageKey, null, 20));

        foreach ([
            [AnalyticsPageViewKind::Open, 'open'],
            [AnalyticsPageViewKind::Change, 'change'],
            [AnalyticsPageViewKind::Repeat, 'repeat'],
        ] as [$kind, $wireKind]) {
            self::assertSame(
                [...$opening, 'pageOpeningKey' => $openingKey, 'pageViewKind' => $wireKind, 'viewNo' => 0],
                AnalyticsJournalRecord::pageSessionOpen(
                    $pageKey, 'accept', 'chat', ['room' => 1], 10, new AnalyticsPageView($openingKey, $kind, 0),
                ),
            );
        }
        self::assertSame(
            [...$update, 'pageOpeningKey' => $openingKey, 'pageViewKind' => 'change', 'viewNo' => 3],
            AnalyticsJournalRecord::pageSessionUpdate($pageKey, null, 20, new AnalyticsPageView($openingKey, AnalyticsPageViewKind::Change, 3)),
        );
    }

    public function testASettingChangeIsWrittenAsFiveNamedFieldsAndNothingElse(): void
    {
        $key = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

        self::assertSame(
            ['t' => 'setting_change', 'key' => $key, 'setting' => 'site.title', 'operation' => 'update', 'ts' => 10],
            AnalyticsJournalRecord::settingChange($key, 'site.title', AnalyticsSettingOperation::Update, 10),
        );
    }

    public function testLossAndEndRecordsHaveTheNamedWireFields(): void
    {
        self::assertSame(
            ['t' => 'loss', 'reason' => 'restore', 'events' => 3, 'fromTs' => 10, 'toTs' => 20],
            AnalyticsJournalRecord::loss(AnalyticsLossReason::RESTORE, 3, 10, 20),
        );
        self::assertSame(['t' => 'journal_end', 'events' => 7, 'closedTs' => 30], AnalyticsJournalRecord::journalEnd(7, 30));
    }

    public function testLossCountsAndAppendFramesRoundTripAcrossTheSignalBoundary(): void
    {
        $count = new AnalyticsLossCount(AnalyticsLossReason::PAYLOAD_DROPPED, 2, 10, 20);
        self::assertEquals($count, AnalyticsLossCount::fromArray($count->toArray()));
        self::assertSame(AnalyticsJournalRecord::loss(AnalyticsLossReason::PAYLOAD_DROPPED, 2, 10, 20), json_decode($count->toLine(), true));

        $frame = new AnalyticsJournalAppendSignalData(['line'], 1, [$count]);
        self::assertEquals($frame, AnalyticsJournalAppendSignalData::fromArray($frame->toArray()));

        $portion = new AnalyticsJournalPortionSignalData('node', 'file', 0, 5, ['line'], true, false, 3);
        self::assertEquals($portion, AnalyticsJournalPortionSignalData::fromArray($portion->toArray()));
    }

    public function testLossCountsAcceptNegativeAndZeroMoments(): void
    {
        foreach ([
            [0, 0],
            [-1500, 0],
            [-2000, -1000],
            [0, 1000],
        ] as [$fromTs, $toTs]) {
            $count = AnalyticsLossCount::fromArray([
                AnalyticsJournalRecord::KEY_REASON => AnalyticsLossReason::RESTORE->value,
                AnalyticsJournalRecord::KEY_EVENTS => 3,
                AnalyticsJournalRecord::KEY_FROM_TS => $fromTs,
                AnalyticsJournalRecord::KEY_TO_TS => $toTs,
            ]);
            self::assertSame($fromTs, $count->fromTs);
            self::assertSame($toTs, $count->toTs);
            self::assertSame(AnalyticsLossReason::RESTORE, $count->reason);
            self::assertSame(3, $count->events);
        }
    }

    public function testUnknownLossReasonIsRefusedAtTheBoundary(): void
    {
        $this->expectException(InvalidFormatException::class);
        AnalyticsLossCount::fromArray(['reason' => 'other', 'events' => 1, 'fromTs' => 10, 'toTs' => 20]);
    }

    public function testTheFramesOfAnExchangeCarryItsKeyAndTheEarlierFormsStayReadable(): void
    {
        $file = '000000000001-0123456789abcdef.jsonl';
        foreach ([
            [
                new AnalyticsJournalProgressSignalData('node-2', self::WATCH_KEY, 1_800_000_000_123, true),
                ['nodeId' => 'node-2', 'watchKey' => self::WATCH_KEY, 'throughTs' => 1_800_000_000_123, 'quiet' => true],
            ],
            [
                new AnalyticsJournalProgressSignalData('node-2', self::WATCH_KEY, 0, false),
                ['nodeId' => 'node-2', 'watchKey' => self::WATCH_KEY, 'throughTs' => 0, 'quiet' => false],
            ],
            [
                new AnalyticsJournalReadSignalData('node-2', $file, 50, self::WATCH_KEY),
                ['nodeId' => 'node-2', 'file' => $file, 'offset' => 50, 'watchKey' => self::WATCH_KEY],
            ],
            [
                new AnalyticsJournalLoadedSignalData('node-2', $file, self::WATCH_KEY),
                ['nodeId' => 'node-2', 'file' => $file, 'watchKey' => self::WATCH_KEY],
            ],
            [new AnalyticsJournalReadSignalData('node-2', $file, 50), ['nodeId' => 'node-2', 'file' => $file, 'offset' => 50]],
            [new AnalyticsJournalLoadedSignalData('node-2', $file), ['nodeId' => 'node-2', 'file' => $file]],
        ] as [$frame, $wire]) {
            self::assertSame($wire, $frame->toArray());
            self::assertSame($wire, $frame::fromArray($wire)->toArray());
        }
    }

    public function testAFrameOfAnExchangeWithAWrongTypeOrAMalformedKeyIsRefused(): void
    {
        $progress = (new AnalyticsJournalProgressSignalData('node-2', self::WATCH_KEY, 10, true))->toArray();
        $refused = [
            [AnalyticsJournalProgressSignalData::class, [...$progress, 'watchKey' => null]],
            [AnalyticsJournalProgressSignalData::class, [...$progress, 'throughTs' => '10']],
            [AnalyticsJournalProgressSignalData::class, [...$progress, 'throughTs' => 10.0]],
            [AnalyticsJournalProgressSignalData::class, [...$progress, 'quiet' => 1]],
        ];
        foreach ([
            new AnalyticsJournalProgressSignalData('node-2', self::WATCH_KEY, 10, true),
            new AnalyticsJournalReadSignalData('node-2', 'file', 0, self::WATCH_KEY),
            new AnalyticsJournalLoadedSignalData('node-2', 'file', self::WATCH_KEY),
        ] as $frame) {
            foreach ([7, '', substr(self::WATCH_KEY, 1), strtoupper(self::WATCH_KEY)] as $key) {
                $refused[] = [$frame::class, [...$frame->toArray(), 'watchKey' => $key]];
            }
        }

        foreach ($refused as [$class, $payload]) {
            try {
                $class::fromArray($payload);
                self::fail($class . ' accepted ' . json_encode($payload));
            } catch (InvalidFormatException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testEveryJournalControlFrameRequiresANamedNodeOnTheWire(): void
    {
        foreach ([
            new AnalyticsJournalReadySignalData('standalone'),
            new AnalyticsJournalReadSignalData('standalone', 'file', 0),
            new AnalyticsJournalPortionSignalData('standalone', 'file', 0, 1, [], true, false),
            new AnalyticsJournalLoadedSignalData('standalone', 'file'),
            new AnalyticsJournalProgressSignalData('standalone', self::WATCH_KEY, 10, true),
        ] as $frame) {
            self::assertEquals($frame, $frame::fromArray($frame->toArray()));

            foreach (['', null] as $invalid) {
                $payload = $frame->toArray();
                $payload['nodeId'] = $invalid;
                try {
                    $frame::fromArray($payload);
                    self::fail($frame::class . ' accepted an absent or empty node id');
                } catch (InvalidFormatException) {
                    // This frame cannot be routed without a node address.
                }
            }
        }
    }
}
