<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\Exception\InvalidFrameException;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use PHPUnit\Framework\TestCase;

final class WebSocketClientAnalyticsEntryTest extends TestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** Socket address first, so an upgrade arrives there, then the addresses of the pages */
    private const string ORIGINS = 'https://ws.example,https://app.example,https://app.example:8443';

    private ?AnalyticsCollector $previousCollector;
    private ?SignalRouter $previousRouter;
    private ?RtContext $previousRt;
    private ?EnvAccessor $previousEnv;
    private string|false $previousOrigins;

    protected function setUp(): void
    {
        $this->previousCollector = Hilos::$ac;
        $this->previousRouter = Hilos::$sr;
        $this->previousRt = Hilos::$rt;
        $this->previousEnv = Hilos::$env;
        Hilos::$ac = new AnalyticsCollector();
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = null;
        Hilos::$env = new EnvAccessor();
        $this->previousOrigins = getenv(EnvConstants::HILOS_ORIGINS->name);
        putenv(EnvConstants::HILOS_ORIGINS->name . '=' . self::ORIGINS);
    }

    protected function tearDown(): void
    {
        Hilos::$ac = $this->previousCollector;
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt = $this->previousRt;
        Hilos::$env = $this->previousEnv;
        $this->previousOrigins === false
            ? putenv(EnvConstants::HILOS_ORIGINS->name)
            : putenv(EnvConstants::HILOS_ORIGINS->name . '=' . $this->previousOrigins);
    }

    public function testTheSocketReadsBothBrowserArrivalSamples(): void
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->feedBrowserUpgrade('https://app.example:8443');
        self::assertSame(SignalTypeConstants::HANDSHAKE, Hilos::$sr->getNextQueuedSignal()?->signalType->getType());
        self::assertSame([AnalyticsJournalRecord::TYPE_WS_CONNECTION_OPEN], array_column($this->records(), 't'));
        $welcome = $client->outboundBytes();

        $accept = function (WireContractCase $case) use ($client, $welcome): void {
            $before = (int)floor(microtime(true) * TimeConstants::MS_PER_SECOND);
            $client->acceptJson($case->json());
            $after = (int)floor(microtime(true) * TimeConstants::MS_PER_SECOND);
            self::assertFalse(Hilos::$sr->hasQueuedSignals());
            self::assertSame($welcome, $client->outboundBytes());

            $records = $this->records();
            self::assertCount(1, $records);
            $record = $records[0];
            self::assertIsInt($record['ts']);
            self::assertGreaterThanOrEqual($before, $record['ts']);
            self::assertLessThanOrEqual($after, $record['ts']);
            $fields = $case->frame;
            unset($fields['type'], $fields['entryKey']);
            self::assertSame([
                't' => 'browser_entry',
                'entryKey' => $case->frame['entryKey'],
                'acceptKey' => $client->acceptKey,
                'ts' => $record['ts'],
                ...$fields,
            ], $record);
        };
        WireContract::read('frame/analytics_entry.json')->prove(['all-fields' => $accept, 'unknown' => $accept]);
    }

    public function testTheUpgradeOriginAppliesToTheFirstFrameAndOnlyToItsSocket(): void
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $firstArrival = self::arrival(['referrerDomain' => 'APP.EXAMPLE.', 'utmSource' => 'Newsletter']);
        $client->feedBrowserUpgrade('https://App.Example:8443', $client::browserTextFrame($firstArrival));

        $other = WebSocketClientTestProbe::createSocketless();
        $other->feedBrowserUpgrade(null, $other::browserTextFrame(self::arrival([
            'referrerDomain' => 'news.example', 'utmSource' => 'Email',
        ])));
        $client->feed($client::browserTextFrame(self::arrival([
            'referrerDomain' => 'WS.EXAMPLE.',
            'utmSource' => '  Summer ',
            'utmMedium' => ['incorrect list'],
            'utmTerm' => str_repeat('界', 255),
            'utmContent' => str_repeat('界', 256),
            'page' => '/preview',
        ])));

        $entries = array_values(array_filter($this->records(), static fn(array $record): bool => $record['t'] === 'browser_entry'));
        self::assertSame([$client->acceptKey, $other->acceptKey, $client->acceptKey], array_column($entries, 'acceptKey'));
        self::assertSame([null, null, 'ws.example'], array_column($entries, 'referrerDomain'));
        self::assertSame(['Newsletter', 'Email', 'Summer'], array_column($entries, 'utmSource'));
        self::assertNull($entries[2]['utmMedium']);
        self::assertSame(str_repeat('界', 255), $entries[2]['utmTerm']);
        self::assertNull($entries[2]['utmContent']);
        self::assertArrayNotHasKey('page', $entries[2]);
    }

    public function testAFrameWithAnUnfinishedKeyLeavesTheSocketAvailable(): void
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->feedBrowserUpgrade('https://app.example');
        $this->records();

        $client->acceptJson(self::arrival(['entryKey' => 'draft']));
        self::assertSame([], $this->records());
        $client->feed($client::browserTextFrame(self::arrival()));
        self::assertSame([self::KEY], array_column($this->records(), 'entryKey'));
    }

    public function testTheLiveVerificationWindowChecksAdmissionOnAnExistingSocket(): void
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->feedBrowserUpgrade('https://app.example');
        $this->records();
        $arrival = $client::browserTextFrame(self::arrival());

        Hilos::$rt = new class extends RtContext {
            public function configure(): void
            {
            }
        };
        Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::fromRow([
            ProtectedModeRuntime::phase => ProtectedModeRuntime::PHASE_VERIFYING,
            ProtectedModeRuntime::operation => 'restore',
            ProtectedModeRuntime::passHashes => [],
            ProtectedModeRuntime::admittedSessionTokenHashes => [],
            ProtectedModeRuntime::circleSessionTokenHashes => [],
            ProtectedModeRuntime::circleNamedCount => 0,
            ProtectedModeRuntime::circlePhotographed => false,
            ProtectedModeRuntime::enteredFromBrowser => false,
        ]));
        $client->feed($arrival);
        self::assertSame([], $this->records());

        Hilos::$rt = null;
        $client->feed($arrival);
        self::assertSame([self::KEY], array_column($this->records(), 'entryKey'));
    }

    public function testAnArrivalIsIgnoredWithoutACollector(): void
    {
        Hilos::$ac = null;
        $client = WebSocketClientTestProbe::createSocketless();
        $client->feedBrowserUpgrade('https://app.example');
        Hilos::$sr->getNextQueuedSignal();
        $welcome = $client->outboundBytes();

        $client->acceptJson(self::arrival());
        self::assertFalse(Hilos::$sr->hasQueuedSignals());
        self::assertSame($welcome, $client->outboundBytes());
    }

    public function testActionLimitOverridesDoNotExtendTheArrivalLimit(): void
    {
        $client = AnalyticsEntryActionLimitProbe::createSocketless();
        $client->feedBrowserUpgrade('https://app.example');
        $welcome = $client->outboundBytes();
        $this->records();

        $client->feed($client::browserTextFrame(str_pad(self::arrival(), 128)));
        self::assertSame([self::KEY], array_column($this->records(), 'entryKey'));
        self::assertSame($welcome, $client->outboundBytes());
        $client->feed($client::browserTextFrame(str_pad(self::arrival(), 129)));
        self::assertSame($welcome . "\x88\x02\x03\xf1", $client->outboundBytes());
        self::assertSame([], $this->records());
    }

    public function testAnArrivalWithTooMuchJsonNestingIsAnInvalidFrame(): void
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->feedBrowserUpgrade('https://app.example');
        $extra = null;
        for ($depth = 0; $depth < 98; ++$depth) {
            $extra = [$extra];
        }

        $this->expectException(InvalidFrameException::class);
        $client->feed($client::browserTextFrame(self::arrival(['extra' => $extra])));
    }

    /**
     * @param array<string, mixed> $fields Browser-provided fields for this arrival
     * @return string Complete browser message
     */
    private static function arrival(array $fields = []): string
    {
        return json_encode(['type' => 'analytics_entry', 'entryKey' => self::KEY, ...$fields], JSON_THROW_ON_ERROR);
    }

    /** @return list<array<string, mixed>> Flushed journal records */
    private function records(): array
    {
        Hilos::$ac->flush();
        $records = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalType->getType() === SignalTypeConstants::HANDSHAKE) {
                continue;
            }
            self::assertSame(HilosSignalConstants::ANALYTICS_JOURNAL_APPEND, $signal->signalName->getName());
            self::assertInstanceOf(AgentSignalData::class, $signal->data);
            self::assertInstanceOf(AnalyticsJournalAppendSignalData::class, $signal->data->data);
            self::assertSame([], $signal->data->data->losses);
            foreach ($signal->data->data->lines as $line) {
                $records[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $records;
    }
}

/** Allows a project's large action to fit above the ordinary text limit. */
final class AnalyticsEntryActionLimitProbe extends WebSocketClientTestProbe
{
    protected const int MAX_INBOUND_MESSAGE_BYTES = 128;
    protected const array INBOUND_ACTION_MESSAGE_BYTES = ['import' => 256];
}
