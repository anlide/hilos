<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Source\SourceMirrorSubscriberInterface;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\Setting;
use Hilos\Database\Settings\Preset\SettingPresetChangeSubscriber;
use Hilos\Hilos;
use Hilos\Log\LogWriteLevelSubscriber;
use Hilos\Utils\Logger;

/**
 * Hands analytics one fact for every committed change of a stored setting (HIL-2664).
 *
 * It listens to the store rather than to the doors that write it, so a screen, a preset, a console
 * command and the removal of an orphan key are recorded alike, one fact per row changed, and a door
 * added later needs nothing here.
 *
 * A reaction and not a mirror ({@see SourceMirrorSubscriberInterface}): a mirror hears the change at
 * the write, before the transaction around it is decided, and would record a setting that a rollback
 * then takes back.
 *
 * Provenance decides here, unlike in {@see LogWriteLevelSubscriber} and
 * {@see SettingPresetChangeSubscriber}. Those correct what this process remembers, which is equally
 * out of date whoever wrote the row. This one counts the change, and a change applied from another
 * process was already counted where it was written: recorded again, one edit would become as many
 * facts as the cluster has processes.
 */
final class AnalyticsSettingChangeSubscriber implements SourceChangeSubscriberInterface
{
    /**
     * Records the change when this process wrote a settings row and collection is on.
     *
     * Everything else is a silent no-op: this subscriber sits on a bus every mutation of every
     * collection passes through, so narrowing is its first job. Clearing the whole collection is
     * passed over as well - it names no setting.
     *
     * @param SourceChange $change Fact describing what happened to the source
     * @param SourceChangeProvenance $provenance Whether this process authored the write
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        if (
            Hilos::$ac === null
            || $provenance !== SourceChangeProvenance::LocalWrite
            || $change->isRt()
            || $change->sourceKey !== HilosDbContext::settings
        ) {
            return;
        }

        $operation = match ($change->mutationType) {
            TableMutationType::Create => AnalyticsSettingOperation::Create,
            TableMutationType::Update => AnalyticsSettingOperation::Update,
            TableMutationType::Delete => AnalyticsSettingOperation::Delete,
            TableMutationType::Clear => null,
        };
        if ($operation === null) {
            return;
        }

        $settingKey = $operation === AnalyticsSettingOperation::Update
            ? $this->storedKey((int)$change->sourceId)
            : ($change->row[Setting::key] ?? null);
        if ($settingKey === null) {
            return;
        }

        Hilos::$ac->logSettingChange($settingKey, $operation);
    }

    /**
     * Key of the setting an update touched, read from the collection by the id of its row.
     *
     * An update carries only the columns that changed, and editing a setting changes its value
     * alone, so the fact names no key. The setting is saved by the time this runs: a read that
     * fails costs analytics the fact and leaves a line in the journal, and never reaches the save.
     *
     * @param int $settingId Primary id of the updated settings row
     * @return ?string Setting key, or null when the row is gone or could not be read
     */
    private function storedKey(int $settingId): ?string
    {
        try {
            return isset(Hilos::$db->settings[$settingId]) ? Hilos::$db->settings[$settingId]->key : null;
        } catch (DatabaseException|InvalidArgumentException|LogicException $failure) {
            Logger::error("Analytics missed a change of setting row {$settingId}: {$failure->getMessage()}");

            return null;
        }
    }
}
