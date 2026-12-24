<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsSettingChangeSubscriber;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\Setting;
use Hilos\Hilos;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The subscriber that turns a committed settings change into one analytics fact (HIL-2664).
 *
 * What is locked here is which facts of the source bus are counted. The key of an updated row is
 * read from the settings themselves, so that half is proven on a real table, in
 * AnalyticsSettingChangeIntegrationTest; here it only meets a table that cannot be read.
 *
 * Every case of "nothing" is followed by a change that is recorded, and both are read from one
 * queue: an empty queue alone would not show that the subscriber was listening.
 */
final class AnalyticsSettingChangeSubscriberTest extends TestCase
{
    private ?AnalyticsCollector $previousCollector = null;

    private ?HilosDbContext $previousDb = null;

    private ?RtContext $previousRuntime = null;

    private ?SignalRouter $previousRouter = null;

    private string $logFile = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousCollector = Hilos::$ac;
        $this->previousDb = Hilos::$db;
        $this->previousRuntime = Hilos::$rt;
        $this->previousRouter = Hilos::$sr;
        $this->logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-analytics-setting-change');
        Logger::setLogFile($this->logFile);
        Hilos::$rt = null;
        Hilos::$sr = new SignalRouter();
        Hilos::$ac = new AnalyticsCollector();
    }

    protected function tearDown(): void
    {
        Hilos::$ac = $this->previousCollector;
        Hilos::$db = $this->previousDb;
        Hilos::$rt = $this->previousRuntime;
        Hilos::$sr = $this->previousRouter;
        Logger::resetLogFile();
        unlink($this->logFile);

        parent::tearDown();
    }

    public function testACreatedAndADeletedSettingAreOneFactEach(): void
    {
        $this->announce($this->created('site.title'));
        $this->announce(SourceChange::dbDeleted(HilosDbContext::settings, '7', $this->row('mail.from')));

        $this->assertSame([['site.title', 'create'], ['mail.from', 'delete']], $this->facts());
    }

    public function testAChangeAppliedFromAnotherProcessIsCountedOnlyWhereItWasWritten(): void
    {
        $change = $this->created('site.title');

        $this->announce($change, SourceChangeProvenance::AppliedRemote);
        $this->announce($change);

        $this->assertSame([['site.title', 'create']], $this->facts());
    }

    /** @param SourceChange $change Fact that names no change of one stored setting */
    #[DataProvider('changesOfNoSetting')]
    public function testAChangeThatIsNotOfOneSettingIsPassedOver(SourceChange $change): void
    {
        $this->announce($change);
        $this->announce($this->created('site.title'));

        $this->assertSame([['site.title', 'create']], $this->facts());
    }

    /** @return iterable<string, array{SourceChange}> Facts of the bus that analytics does not count */
    public static function changesOfNoSetting(): iterable
    {
        $row = [Setting::key => 'mail.from', Setting::value => 'office'];

        yield 'a runtime row under the same collection key' => [SourceChange::rtCreated(HilosDbContext::settings, '7', $row)];
        yield 'a row of another collection' => [SourceChange::dbCreated(HilosDbContext::sessions, '7', $row)];
        yield 'the whole collection cleared' => [SourceChange::dbCleared(HilosDbContext::settings)];
        yield 'a deleted row the source could not provide' => [SourceChange::dbDeleted(HilosDbContext::settings, '7')];
    }

    public function testNothingIsRecordedWhileCollectionIsOff(): void
    {
        $collector = Hilos::$ac;
        $change = $this->created('site.title');

        Hilos::$ac = null;
        $this->announce($change);
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());

        Hilos::$ac = $collector;
        $this->announce($change);
        $this->assertSame([['site.title', 'create']], $this->facts());
    }

    /** The setting is saved by the time the key is read, so a failed read is a logged gap and not a failure of the save. */
    public function testAnUpdateWhoseKeyCannotBeReadIsLoggedAndCostsOnlyItsOwnFact(): void
    {
        Hilos::$db = new AnalyticsUnreadableSettingsDbContext();

        $this->announce(SourceChange::dbUpdated(HilosDbContext::settings, '7', [Setting::value => 'office']));
        $this->announce($this->created('site.title'));

        $this->assertSame([['site.title', 'create']], $this->facts());
        $this->assertStringContainsString(
            'Analytics missed a change of setting row 7: The settings table is away',
            (string)file_get_contents($this->logFile),
        );
    }

    /**
     * Hands one fact to the subscriber, as the bus would.
     *
     * @param SourceChange $change Fact to announce
     * @param SourceChangeProvenance $provenance Whether this process wrote the row
     */
    private function announce(SourceChange $change, SourceChangeProvenance $provenance = SourceChangeProvenance::LocalWrite): void
    {
        new AnalyticsSettingChangeSubscriber()->onSourceChange($change, $provenance);
    }

    /**
     * @param string $key Key of the new setting
     * @return SourceChange Fact of its row being written for the first time
     */
    private function created(string $key): SourceChange
    {
        return SourceChange::dbCreated(HilosDbContext::settings, '7', $this->row($key));
    }

    /**
     * @param string $key Setting key
     * @return array<string, int|string> Whole settings row, as a create and a delete carry it
     */
    private function row(string $key): array
    {
        return [Setting::id => 7, Setting::key => $key, Setting::type => 'string', Setting::value => 'office'];
    }

    /**
     * Sends what the collector gathered and takes every record off the queue.
     *
     * @return list<array{string, string}> Setting key and operation of each record, in order
     */
    private function facts(): array
    {
        Hilos::$ac?->flush();
        $facts = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $this->assertInstanceOf(AgentSignalData::class, $signal->data);
            $this->assertInstanceOf(AnalyticsJournalAppendSignalData::class, $signal->data->data);
            foreach ($signal->data->data->lines as $line) {
                $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame('setting_change', $record['t']);
                $facts[] = [$record['setting'], $record['operation']];
            }
        }

        return $facts;
    }
}

/** A database context whose tables cannot be read. */
final class AnalyticsUnreadableSettingsDbContext extends HilosDbContext
{
    /**
     * @param string $name Requested collection
     * @throws DatabaseException Always
     */
    public function __get(string $name)
    {
        throw new DatabaseException('The ' . $name . ' table is away');
    }
}
