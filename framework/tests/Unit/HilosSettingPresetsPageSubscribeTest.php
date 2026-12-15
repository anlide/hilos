<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\AdminViewMode\HiddenValue;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Settings\Exception\SettingAccessorUnavailableException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Database\Settings\Preset\SettingPresetChangeSubscriber;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Hilos;
use Hilos\Log\LogSettingsCatalog;
use Hilos\Log\LogSettingsPresets;
use Hilos\Pages\DTO\HilosSettingPresetsSignalData;
use Hilos\Pages\Logs\AbstractHilosLogsSettingsPage;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the screen the logging modes are chosen on (HIL-762).
 *
 * The subject is the arrangement rather than the recipe: a subscription is answered with the
 * state of the group, and after that the state travels on the EVENT of a settings write rather
 * than on a clock. Two of these cases are here because the first cut of that arrangement got
 * them wrong.
 *
 * A browser arriving must not cancel an update owed to the browsers already on the page. The
 * newcomer is answered personally, so writing the broadcast's own bookkeeping — the fingerprint
 * and the debt — while answering it would silence the very push it was about to be part of.
 *
 * A rebuild that fails leaves the debt standing. Forgiven up front, a settings read that failed
 * once would leave the page marked fresh while showing what it showed before, until some later
 * write happened to mark it again.
 */
final class HilosSettingPresetsPageSubscribeTest extends TestCase
{
    private const string ACCEPT_KEY = 'ak-presets-1';

    /** A second connection, for the case where one admin's arrival must not silence another's push. */
    private const string SECOND_ACCEPT_KEY = 'ak-presets-2';

    private ?SettingsAccessor $previousSetting = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousSetting = Hilos::$setting;
        SettingPresetsPageTestAccessor::$values = [];
        Hilos::$setting = new SettingPresetsPageTestAccessor(LogSettingsCatalog::class);

        Hilos::$sr = new SignalRouter();
        Hilos::initBrowser();
        // A frame of an admin page leaves only for a connection that proves an admin (HIL-1251).
        Hilos::$browser = new IdentityTestBrowser(userId: 1, admin: true);
    }

    protected function tearDown(): void
    {
        // The subscriber set is static and outlives the test; a key left in it would push at
        // nobody for the rest of the suite.
        SettingPresetsPageTestPage::removeSubscriber(self::ACCEPT_KEY);
        SettingPresetsPageTestPage::removeSubscriber(self::SECOND_ACCEPT_KEY);

        Hilos::$setting = $this->previousSetting;
        SettingPresetsPageTestAccessor::$values = [];
        Hilos::$sr = null;
        Hilos::$browser = null;

        parent::tearDown();
    }

    /**
     * Two answers, in this order and no other: the state of the group first, because the frame
     * behind it means the subscription is answered in full.
     */
    public function testTheSubscriptionAnswersWithTheGroupStateAndThenTheFrame(): void
    {
        $this->page()->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));

        $this->assertSame(
            [
                HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LOGS_SETTINGS,
                SignalTypeConstants::PAGE_RESPONSE,
            ],
            $this->queuedSignalNames(),
        );
    }

    public function testTheStateCarriesTheAppliedModeAndTheOneMemberThatDrifted(): void
    {
        $this->applyNormalWithOneDrift();

        $this->page()->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));
        $state = $this->groupState();

        $this->assertSame(LogSettingsPresets::GROUP, $state->group);
        $this->assertSame(LogSettingsPresets::NORMAL, $state->selected);
        $this->assertCount(3, $state->presets);
        $this->assertCount(1, $state->differences);
        $this->assertSame(LogSettingsCatalog::WRITE_LEVEL, $state->differences[0]->key);
    }

    public function testViewerFramesKeepOpenPresetValuesAndOmitClosedDriftOnSubscribeAndPush(): void
    {
        Hilos::$setting = new SettingPresetsPageTestAccessor(MixedVisibilityPresetCatalog::class);
        Hilos::$browser = new SettingPresetsPageViewerBrowser();
        $preset = LogSettingsPresets::presetGroup()->presetByName(LogSettingsPresets::NORMAL);
        $this->assertNotNull($preset);
        SettingPresetsPageTestAccessor::$values = [
            ...$preset->values,
            LogSettingsCatalog::PRESET => LogSettingsPresets::NORMAL,
            LogSettingsCatalog::WRITE_LEVEL => 'DEBUG',
            LogSettingsCatalog::ROTATION_CRON => '0 5 * * *',
        ];

        $this->page()->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));
        $initial = Hilos::$sr?->getNextQueuedSignal();
        $this->assertNotNull($initial);
        $this->assertInstanceOf(WebSocketSignalData::class, $initial->data);
        $this->assertNotNull($initial->data->data);
        $this->assertViewerMixedPresetFrame($initial->data->data->toArray());
        $this->queuedSignalNames();

        $this->announceASettingsWrite();
        SettingPresetsPageTestPage::onAgentTick(new SettingPresetsPageTestAgent());
        $live = Hilos::$sr?->getNextQueuedSignal();
        $this->assertNotNull($live);
        $this->assertInstanceOf(WebSocketSignalData::class, $live->data);
        $this->assertNotNull($live->data->data);
        $this->assertViewerMixedPresetFrame($live->data->data->toArray());
    }

    public function testClosedSelectionHidesTheAppliedNameAndAllDrift(): void
    {
        Hilos::$setting = new SettingPresetsPageTestAccessor(ClosedSelectionPresetCatalog::class);
        Hilos::$browser = new SettingPresetsPageViewerBrowser();
        $this->applyNormalWithOneDrift();

        $this->page()->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));
        $frame = Hilos::$sr?->getNextQueuedSignal();
        $this->assertNotNull($frame);
        $this->assertInstanceOf(WebSocketSignalData::class, $frame->data);
        $this->assertNotNull($frame->data->data);
        $wire = $frame->data->data->toArray();

        $this->assertSame(HiddenValue::mark(), $wire[HilosSettingPresetsSignalData::selected]);
        $this->assertSame(HiddenValue::mark(), $wire[HilosSettingPresetsSignalData::differences]);
    }

    public function testAdminFrameKeepsClosedCatalogValuesAndDifferences(): void
    {
        Hilos::$setting = new SettingPresetsPageTestAccessor(MixedVisibilityPresetCatalog::class);
        $this->applyNormalWithOneDrift();

        $this->page()->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));
        $state = $this->groupState();

        $this->assertSame('DEBUG', $state->differences[0]->currentValue);
        $this->assertSame(LogSettingsCatalog::WRITE_LEVEL, $state->differences[0]->key);
        $this->assertSame('INFO', $state->presets[1]->values[LogSettingsCatalog::WRITE_LEVEL]);
    }

    public function testSettingsThatMoveWithoutAnAnnouncedWritePushNothing(): void
    {
        $this->subscribeAndDrain(self::ACCEPT_KEY);
        // Nothing was broadcast on a page nobody watched, so no mark matches what the newcomer was
        // shown: the nearest tick sends it the current state once.
        $this->assertSame([self::ACCEPT_KEY], $this->tickTargets());

        // The values move under the mark that first tick left, and no write says so: a tick that
        // rebuilt anyway would find a new state and push it.
        $this->applyNormalWithOneDrift();

        $this->assertSame([], $this->tickTargets());
    }

    public function testASettingsWriteReachesEverySubscriberOnTheNextTick(): void
    {
        $this->subscribeAndDrain(self::ACCEPT_KEY);
        $this->subscribeAndDrain(self::SECOND_ACCEPT_KEY);

        $this->announceASettingsWrite();

        $this->assertSame([self::ACCEPT_KEY, self::SECOND_ACCEPT_KEY], $this->tickTargets());
    }

    /**
     * The regression the arrangement was rewritten for: the newcomer is answered personally, and
     * the push owed to the admin already on the page happens all the same.
     */
    public function testASecondAdminArrivingDoesNotSilenceTheUpdateOwedToTheFirst(): void
    {
        $this->subscribeAndDrain(self::ACCEPT_KEY);
        $this->announceASettingsWrite();
        $this->applyNormalWithOneDrift();

        $this->subscribeAndDrain(self::SECOND_ACCEPT_KEY);

        $this->assertContains(self::ACCEPT_KEY, $this->tickTargets());
    }

    /**
     * The other regression: a rebuild that could not read the settings owes the same push next
     * tick, rather than counting itself done.
     */
    public function testARebuildThatFailedStillOwesThePushOnTheNextTick(): void
    {
        $this->subscribeAndDrain(self::ACCEPT_KEY);
        $this->announceASettingsWrite();
        $this->applyNormalWithOneDrift();

        $accessor = Hilos::$setting;
        Hilos::$setting = null;
        try {
            SettingPresetsPageTestPage::onAgentTick(new SettingPresetsPageTestAgent());
            $this->fail('A tick with no settings accessor cannot rebuild the state');
        } catch (SettingAccessorUnavailableException) {
            Hilos::$setting = $accessor;
        }

        $this->assertSame([self::ACCEPT_KEY], $this->tickTargets());
    }

    /**
     * A tick between building a newcomer's answer and its exit pushes a write to everybody but the
     * newcomer, who is not on the push list yet. The record sees the newcomer was shown an older state
     * than the one last broadcast and forgets the fingerprint, so the nearest tick sends the current
     * state again - to the newcomer too.
     */
    public function testAWriteBroadcastInTheGapReachesTheNewcomerOnTheNextTick(): void
    {
        $this->subscribeAndDrain(self::SECOND_ACCEPT_KEY);
        $this->assertSame([self::SECOND_ACCEPT_KEY], $this->tickTargets());

        $this->page()->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));
        $this->applyNormalWithOneDrift();
        $this->announceASettingsWrite();
        SettingPresetsPageTestPage::onAgentTick(new SettingPresetsPageTestAgent());
        // The newcomer's answer leaves only now, behind the push the tick made to the admin already
        // on the page.
        $this->assertSame(
            [
                HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LOGS_SETTINGS,
                SignalTypeConstants::PAGE_RESPONSE,
                HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LOGS_SETTINGS,
            ],
            $this->queuedSignalNames(),
        );

        $this->assertSame([self::SECOND_ACCEPT_KEY, self::ACCEPT_KEY], $this->tickTargets());
    }

    /**
     * A newcomer shown the state that was last broadcast leaves the fingerprint alone: the nearest
     * tick rebuilds, finds nothing new and sends nothing to anybody.
     */
    public function testANewcomerShownTheLastBroadcastCostsNoExtraFrame(): void
    {
        $this->subscribeAndDrain(self::SECOND_ACCEPT_KEY);
        $this->assertSame([self::SECOND_ACCEPT_KEY], $this->tickTargets());

        $this->subscribeAndDrain(self::ACCEPT_KEY);

        $this->assertSame([], $this->tickTargets());
    }

    /**
     * A write while the newcomer is the page's only viewer, and not yet a recorded one, marks
     * nothing: a page nobody watches is never marked. The record marks the page itself, so the
     * nearest tick after the exit sends what the write changed.
     */
    public function testAWriteBeforeTheOnlyNewcomerLeavesReachesItOnTheNextTick(): void
    {
        $this->page()->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));
        $this->applyNormalWithOneDrift();
        $this->announceASettingsWrite();
        $this->queuedSignalNames();

        SettingPresetsPageTestPage::onAgentTick(new SettingPresetsPageTestAgent());
        $signal = Hilos::$sr?->getNextQueuedSignal();

        $this->assertNotNull($signal);
        $this->assertInstanceOf(WebSocketSignalData::class, $signal->data);
        $this->assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
        $state = $signal->data->data;
        $this->assertInstanceOf(HilosSettingPresetsSignalData::class, $state);
        $this->assertSame(LogSettingsPresets::NORMAL, $state->selected);
        $this->assertCount(1, $state->differences);
        $this->assertSame(LogSettingsCatalog::WRITE_LEVEL, $state->differences[0]->key);
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
    }

    public function testAViewerWhoLeftIsNotPushedAt(): void
    {
        $this->subscribeAndDrain(self::ACCEPT_KEY);
        $this->page()->onUnsubscribe(self::ACCEPT_KEY);

        $this->announceASettingsWrite();

        $this->assertSame([], $this->tickTargets());
    }

    public function testAWriteToAnotherCollectionOwesNothing(): void
    {
        $this->subscribeAndDrain(self::ACCEPT_KEY);
        // The newcomer's first tick, as in the case above, so the one after it is the write's own.
        $this->assertSame([self::ACCEPT_KEY], $this->tickTargets());
        // The values move unannounced, so a rebuild the foreign write owed by mistake would push.
        $this->applyNormalWithOneDrift();

        new SettingPresetChangeSubscriber()->onSourceChange(
            SourceChange::dbUpdated('users', '1', []),
            SourceChangeProvenance::LocalWrite,
        );

        $this->assertSame([], $this->tickTargets());
    }

    /**
     * Builds the page under test, a project's own stand-in adding nothing of its own.
     *
     * @return SettingPresetsPageTestPage Page bound to a test agent
     */
    private function page(): SettingPresetsPageTestPage
    {
        return new SettingPresetsPageTestPage(new SettingPresetsPageTestAgent());
    }

    /**
     * Puts the installation on the middle mode with one member edited away from it.
     *
     * Every other member is scripted to what the mode declares, because an unscripted one reads
     * the environment of the process the test runs in, and a case must not depend on that - a
     * value set there would show up as a difference of its own, one too many to read a case by.
     */
    private function applyNormalWithOneDrift(): void
    {
        $preset = LogSettingsPresets::presetGroup()->presetByName(LogSettingsPresets::NORMAL);
        $this->assertNotNull($preset, 'The recipe declares the middle mode');

        SettingPresetsPageTestAccessor::$values = [
            ...$preset->values,
            LogSettingsCatalog::PRESET => LogSettingsPresets::NORMAL,
            LogSettingsCatalog::WRITE_LEVEL => 'DEBUG',
        ];
    }

    /**
     * Announces a settings write the way the source bus does, through the subscriber itself.
     */
    private function announceASettingsWrite(): void
    {
        new SettingPresetChangeSubscriber()->onSourceChange(
            SourceChange::dbUpdated(HilosDbContext::settings, '1', []),
            SourceChangeProvenance::LocalWrite,
        );
    }

    /**
     * Subscribes a connection and throws away what it was answered with.
     *
     * @param string $acceptKey Connection accept key
     */
    private function subscribeAndDrain(string $acceptKey): void
    {
        $this->page()->onSubscribe($acceptKey, new PageRouteParams([]));
        $this->queuedSignalNames();
    }

    /**
     * Runs one tick and reports which connections it pushed the state to.
     *
     * @return list<string> Accept keys the tick addressed, in the order it addressed them
     */
    private function tickTargets(): array
    {
        SettingPresetsPageTestPage::onAgentTick(new SettingPresetsPageTestAgent());

        $targets = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $this->assertInstanceOf(WebSocketSignalData::class, $signal->data);
            $this->assertSame(
                HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LOGS_SETTINGS,
                $signal->signalName->getName(),
            );
            $targets[] = (string)$signal->data->targetAcceptKey;
        }

        return $targets;
    }

    /**
     * Takes the group state the page answered a subscription with.
     *
     * @return HilosSettingPresetsSignalData Payload of the first queued signal
     */
    private function groupState(): HilosSettingPresetsSignalData
    {
        $signal = Hilos::$sr?->getNextQueuedSignal();

        $this->assertNotNull($signal, 'The subscription answers with the state of the group');
        $this->assertInstanceOf(WebSocketSignalData::class, $signal->data);
        $this->assertInstanceOf(HilosSettingPresetsSignalData::class, $signal->data->data);

        return $signal->data->data;
    }

    /**
     * Drains the queue into the signal names it holds.
     *
     * @return list<string> Queued signal names, oldest first
     */
    private function queuedSignalNames(): array
    {
        $names = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $names[] = $signal->signalName->getName();
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $wire A viewer's initial or live preset frame
     */
    private function assertViewerMixedPresetFrame(array $wire): void
    {
        $this->assertSame(LogSettingsPresets::NORMAL, $wire[HilosSettingPresetsSignalData::selected]);
        $normal = $wire[HilosSettingPresetsSignalData::presets][1][HilosSettingPresetsSignalData::values];
        $this->assertSame(HiddenValue::mark(), $normal[LogSettingsCatalog::WRITE_LEVEL]);
        $this->assertSame('0 3 * * *', $normal[LogSettingsCatalog::ROTATION_CRON]);
        $this->assertSame(
            [LogSettingsCatalog::ROTATION_CRON],
            array_column($wire[HilosSettingPresetsSignalData::differences], HilosSettingPresetsSignalData::key),
        );
    }
}

/**
 * Concrete stand-in for a project's logging-modes page, which adds nothing of its own.
 */
final class SettingPresetsPageTestPage extends AbstractHilosLogsSettingsPage
{
}

/**
 * Minimal page agent providing a signal source for sendToUser and for the tick push.
 */
final class SettingPresetsPageTestAgent implements PageAgentInterface
{
    public function getId(): string
    {
        return 'hilos_logs';
    }

    public function getAgentSignalSource(): SignalSourceInterface
    {
        return new SignalSource(SignalSource::AGENT, 'hilos_logs');
    }
}

/**
 * Settings accessor answering with scripted persisted values instead of reading a database.
 */
final class SettingPresetsPageTestAccessor extends SettingsAccessor
{
    /** @var array<string, mixed> Persisted value by key; a key without one falls back to the catalog default */
    public static array $values = [];

    /**
     * Returns the scripted value for a key, or the catalog default when none is scripted.
     *
     * @param string $key Setting key
     * @return mixed Scripted persisted value, or the resolved catalog default
     * @throws DatabaseException When the persisted setting lookup of the parent accessor fails
     * @throws SettingException When the key or its default reference is invalid
     */
    public function effectiveValueFor(string $key): mixed
    {
        return self::$values[$key] ?? parent::effectiveValueFor($key);
    }
}

/** One closed member in an otherwise open preset group. */
final class MixedVisibilityPresetCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Test catalog */
    public static function getCatalog(): array
    {
        $catalog = LogSettingsCatalog::getCatalog();
        $catalog[LogSettingsCatalog::WRITE_LEVEL][SettingsCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE] = false;

        return $catalog;
    }
}

/** Selection itself closed while the members stay open. */
final class ClosedSelectionPresetCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Test catalog */
    public static function getCatalog(): array
    {
        $catalog = LogSettingsCatalog::getCatalog();
        $catalog[LogSettingsCatalog::PRESET][SettingsCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE] = false;

        return $catalog;
    }
}

/** Page gate double whose connection views the admin section. */
final class SettingPresetsPageViewerBrowser extends IdentityTestBrowser
{
    public function __construct()
    {
        parent::__construct(null, false);
    }

    public function isAdminViewModeViewer(PageAccessLevel $level, string $acceptKey): bool
    {
        return true;
    }
}
