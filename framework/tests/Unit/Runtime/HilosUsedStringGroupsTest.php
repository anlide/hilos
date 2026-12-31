<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Runtime;

use Hilos\Constants\SignalConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\Definition\I18nFeature;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\OutboundRtSyncSubscriber;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Hilos;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\Row\RtRowRole;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWorkDriver;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Runtime\State\Item\HilosSessionRotation;
use Hilos\Runtime\State\Item\HilosSessionToastStack;
use Hilos\Runtime\State\Item\HilosUsedStringGroup;
use Hilos\Runtime\View\Collection\HilosUsedStringGroups;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\TruthSource\RtTruthSourceRegistry;
use LogicException;
use PHPUnit\Framework\TestCase;

/** First use belongs to the project runtime, independently of any current group members. */
final class HilosUsedStringGroupsTest extends TestCase
{
    private ?RtContext $previousRuntime;
    private ?SignalRouter $previousRouter;
    private int $frame;

    /** @var list<string> Feature readers introduced by the test mount */
    private array $newConsumers = [];

    /** Isolates the owner, the view cache and the outgoing RT queue. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousRuntime = Hilos::$rt;
        $this->previousRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe(new OutboundRtSyncSubscriber());
        RtTruthSourceRegistry::register(HilosUsedStringGroup::RT_COLLECTION, TruthSourceKeys::all(), I18nLibraryAgent::AGENT_TYPE);
        $this->frame = ExecutionContext::push(new ExecutionFrame(I18nLibraryAgent::AGENT_TYPE));

        foreach ([
            HilosSessionRotation::RT_COLLECTION,
            HilosSessionToastStack::RT_COLLECTION,
            HilosClusterNode::RT_COLLECTION,
            HilosFeature::I18N->value,
        ] as $name) {
            $consumer = SourceConsumer::feature($name);
            if (SourceInterestRegistry::collectionsOfConsumer($consumer, SourceChange::KIND_RT) === []) {
                $this->newConsumers[] = $consumer;
            }
        }
    }

    /** Releases the test's claim and readers and restores the previous process context. */
    protected function tearDown(): void
    {
        ExecutionContext::pop($this->frame);
        RtTruthSourceRegistry::unregister(HilosUsedStringGroup::RT_COLLECTION, I18nLibraryAgent::AGENT_TYPE);
        foreach ($this->newConsumers as $consumer) {
            SourceInterestRegistry::releaseConsumer($consumer);
        }
        SourceChangeBus::reset();
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt = $this->previousRuntime;
        parent::tearDown();
    }

    /** A clean start has no history even when an earlier context still holds a mark. */
    public function testOnlyI18nMountsTheCollectionAndEachRunStartsEmpty(): void
    {
        $this->assertNotContains('hilosUsedStringGroups', $this->mountRuntime(i18n: false)->collectionKeys());

        $first = $this->mountRuntime()->hilosUsedStringGroups;
        $this->assertInstanceOf(HilosUsedStringGroups::class, $first);
        $this->assertCount(0, $first);
        $first->actions->markUsed('layout');
        $this->assertTrue(isset($first['layout']));

        $next = $this->mountRuntime()->hilosUsedStringGroups;
        $this->assertCount(0, $next);
        $this->assertFalse(isset($next['layout']));
        $this->assertTrue(isset($first['layout']));
    }

    /** A second add under the same id would keep the count but replace the row and announce it again. */
    public function testTheLibraryPublishesOneCreationPerDistinctGroup(): void
    {
        $this->assertSame(TruthSourceOperation::ALL, I18nLibraryAgent::OWNS_RT[HilosUsedStringGroup::RT_COLLECTION]);
        $groups = $this->mountRuntime()->hilosUsedStringGroups;
        $groups->actions->markUsed('layout');
        $this->assertSingleCreation('layout');
        $this->assertCount(1, $groups);
        $this->assertSame('layout', $groups['layout']->groupKey);
        $first = $groups->getStateCollection()['layout'];

        $groups->actions->markUsed('layout');
        $this->assertSame(0, Hilos::$sr->getQueuedSignalCount());
        $this->assertSame($first, $groups->getStateCollection()['layout']);
        $this->assertNull($groups['profile']);

        $groups->actions->markUsed('profile');
        $this->assertSingleCreation('profile');
        $this->assertSame([
            'layout' => ['groupKey' => 'layout'],
            'profile' => ['groupKey' => 'profile'],
        ], $groups->toArray());
    }

    /** Ownership is checked before the repeat can return early. */
    public function testAnotherAgentCannotMarkEitherANewOrAnExistingGroup(): void
    {
        $groups = $this->mountRuntime()->hilosUsedStringGroups;
        $groups->actions->markUsed('layout');
        $this->assertSingleCreation('layout');

        ExecutionContext::setCurrentAgentId('unit-other-agent');
        foreach (['profile', 'layout'] as $key) {
            try {
                $groups->actions->markUsed($key);
                $this->fail('A different agent cannot mark ' . $key);
            } catch (RtTruthSourceWriteNotAllowedException) {
                $this->assertSame(['layout' => ['groupKey' => 'layout']], $groups->toArray());
                $this->assertSame(0, Hilos::$sr->getQueuedSignalCount());
            }
        }
    }

    /** Both the ordinary sync reader and a snapshot arriving at an empty collection need the exact key. */
    public function testBothReadersRequireAndPreserveTheImmutableGroupKey(): void
    {
        $context = $this->mountRuntime();
        $rowClass = $context->stateClassOf('hilosUsedStringGroups');
        $this->assertSame(HilosUsedStringGroup::class, $rowClass);
        $this->assertSame('hilosUsedStringGroups', $rowClass::getRtCollectionKey());
        $codec = $rowClass::rowCodecOfClass();

        $expected = ['groupKey' => 'layout'];
        $created = HilosUsedStringGroup::create('layout');
        $native = HilosUsedStringGroup::fromRow($created->toArray());
        $this->assertSame('layout', $native->getId());
        $this->assertSame($expected, $native->toArray());
        foreach ([$created, $native] as $row) {
            $baseline = new RtRowWriter(RtRowArena::process());
            RtWorkDriver::runSynchronously($row->freezeRow()->exportBaseline($baseline));
            $this->assertSame($expected, RtWorkDriver::runSynchronously($baseline->finish())->toNative());
        }

        $out = new RtRowWriter(RtRowArena::process(), RtRowRole::Snapshot);
        RtWorkDriver::runSynchronously($codec->export($created, $out));
        $export = RtWorkDriver::runSynchronously($out->finish());
        $this->assertSame($expected, $export->toNative());
        $restored = RtWorkDriver::runSynchronously($codec->restore($export->reader()));
        $this->assertInstanceOf(HilosUsedStringGroup::class, $restored);
        $this->assertSame('layout', $restored->getId());
        $this->assertSame($expected, $restored->toArray());

        $diff = ['groupKey' => 'profile'];
        $native->applyDiff($diff);
        $draft = $restored->draftRow();
        RtWorkDriver::runSynchronously($codec->patch($draft, RtRowValues::fromNative($diff)->reader()));
        foreach ([$native, $draft] as $patched) {
            $this->assertSame('layout', $patched->getId());
            $this->assertSame($expected, $patched->toArray());
        }

        foreach ([[], ['groupKey' => null], ['groupKey' => 7]] as $invalid) {
            try {
                HilosUsedStringGroup::fromRow($invalid);
                $this->fail('Ordinary sync requires a string group key');
            } catch (InvalidFormatException $exception) {
                $this->assertStringContainsString('groupKey', $exception->getMessage());
            }
            try {
                RtWorkDriver::runSynchronously($codec->restore(RtRowValues::fromNative($invalid)->reader()));
                $this->fail('Snapshot restore requires a string group key');
            } catch (InvalidFormatException $exception) {
                $this->assertStringContainsString('groupKey', $exception->getMessage());
            }
        }

        $other = HilosSessionToastStack::create('session', []);
        foreach ([
            $codec->export($other, new RtRowWriter(RtRowArena::process())),
            $codec->patch($other->draftRow(), $export->reader()),
        ] as $operation) {
            try {
                RtWorkDriver::runSynchronously($operation);
                $this->fail('The group codec must refuse a row from another collection');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('HilosUsedStringGroup', $exception->getMessage());
            }
        }
    }

    /**
     * @param bool $i18n Whether the project declares I18N
     * @return RtContext New context with named stores ready to publish
     */
    private function mountRuntime(bool $i18n = true): RtContext
    {
        $context = new EmptyTestRtContext();
        Hilos::$rt = $context;
        $context->mountFeatureRuntime($i18n ? [new I18nFeature()] : []);
        $context->configure();
        $context->assertFeatureRuntimeIntact();
        $context->bindStateCollectionNames();

        return $context;
    }

    /** @param string $groupKey Key expected in both the address and the full row */
    private function assertSingleCreation(string $groupKey): void
    {
        $this->assertSame(1, Hilos::$sr->getQueuedSignalCount());
        $signal = Hilos::$sr->takeNextQueuedSignal();
        $this->assertSame(SignalConstants::RT_SYNC_CREATED, $signal->signalType->getType());
        $this->assertInstanceOf(RtSyncCreatedSignalData::class, $signal->data);
        $this->assertSame('hilosUsedStringGroups', $signal->data->collectionKey);
        $this->assertSame($groupKey, $signal->data->stateId);
        $this->assertSame(['groupKey' => $groupKey], $signal->data->row);
    }
}
